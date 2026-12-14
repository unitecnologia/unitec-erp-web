<?php

namespace App\Support\TikTokShop;

use App\Support\Erp\License\LicencaHttpClient;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;

/**
 * HTTP de baixo nível com a TikTok Shop (autorização e Open API), com as credenciais do app da
 * própria loja (App Key/Secret informados no cadastro). Sem estado, sem banco.
 *
 * Todo retorno: ['ok', 'http', 'codigo', 'message', 'data', 'transitorio'].
 * `transitorio` = vale tentar de novo depois (rede, 5xx, 429, limite de taxa); falso = a TikTok recusou.
 * Os endpoints de token levam o app_secret na query (exigência da TikTok): nenhuma mensagem, log ou
 * exceção sai daqui sem passar por sanitizar().
 */
final class TiktokOpenApiClient
{
    /** Códigos de erro da TikTok que indicam limite de taxa/instabilidade (não são recusa do token). */
    private const CODIGOS_TRANSITORIOS = [36009002];

    /** 2037-12-31 00:00 UTC: abaixo do limite do TIMESTAMP do MySQL (2038-01-19). */
    private const LIMITE_TIMESTAMP_MYSQL = 2145830400;

    /** "Invalid credentials. The 'sign' query parameter is invalid." */
    private const CODIGO_ASSINATURA_INVALIDA = 106001;

    /**
     * Troca o código de autorização (uso único, 30 min) pelos tokens.
     *
     * @return array{ok: bool, http: int, codigo: int, message: string, data: array<string, mixed>, transitorio: bool}
     */
    public function trocarCodigo(string $appKey, string $appSecret, string $codigo): array
    {
        return $this->token($appKey, $appSecret, '/api/v2/token/get', [
            'auth_code' => $codigo,
            'grant_type' => 'authorized_code',
        ], 'A TikTok Shop recusou o código de autorização.');
    }

    /**
     * @return array{ok: bool, http: int, codigo: int, message: string, data: array<string, mixed>, transitorio: bool}
     */
    public function renovarToken(string $appKey, string $appSecret, string $refreshToken): array
    {
        return $this->token($appKey, $appSecret, '/api/v2/token/refresh', [
            'refresh_token' => $refreshToken,
            'grant_type' => 'refresh_token',
        ], 'A TikTok Shop recusou a renovação do token.');
    }

    /**
     * Chamada assinada à Open API. O corpo (string JSON) é enviado byte a byte como foi assinado.
     *
     * @param  array<string, string>  $query  sem app_key/timestamp/sign (são acrescentados aqui)
     * @return array{ok: bool, http: int, codigo: int, message: string, data: array<string, mixed>, transitorio: bool}
     */
    public function requisitar(string $appKey, string $appSecret, string $accessToken, string $metodo, string $caminho, array $query = [], string $corpo = ''): array
    {
        $query += ['app_key' => $appKey, 'timestamp' => (string) time()];
        $query['sign'] = TiktokSigner::assinar($caminho, $query, $appSecret, $corpo);

        $url = rtrim((string) config('tiktok.open_api_url'), '/').$caminho.'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);

        try {
            $pendente = $this->http()->withHeaders(['x-tts-access-token' => $accessToken]);

            $resposta = $corpo !== ''
                ? $pendente->withBody($corpo, 'application/json')->send(strtoupper($metodo), $url)
                : $pendente->withHeaders(['Content-Type' => 'application/json'])->send(strtoupper($metodo), $url);
        } catch (ConnectionException $e) {
            return $this->falhaDeRede($e, [$appSecret, $accessToken]);
        }

        return $this->interpretar($resposta, 'A TikTok Shop recusou a operação.', [$appSecret, $accessToken]);
    }

    /**
     * Envio de arquivo (multipart/form-data), p.ex. Upload Product Image. Na assinatura o corpo
     * multipart NÃO entra (documentação oficial): só path + query.
     *
     * @param  array<string, string>  $query  sem app_key/timestamp/sign
     * @param  array<string, string>  $campos  campos de texto do formulário (ex.: use_case)
     * @return array{ok: bool, http: int, codigo: int, message: string, data: array<string, mixed>, transitorio: bool}
     */
    public function enviarArquivo(string $appKey, string $appSecret, string $accessToken, string $caminho, array $query, string $campo, mixed $conteudo, string $nomeArquivo, array $campos = [], ?int $timeout = null): array
    {
        $query += ['app_key' => $appKey, 'timestamp' => (string) time()];
        $query['sign'] = TiktokSigner::assinar($caminho, $query, $appSecret, '');

        $url = rtrim((string) config('tiktok.open_api_url'), '/').$caminho.'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);

        try {
            $resposta = $this->http()
                ->withHeaders(['x-tts-access-token' => $accessToken])
                ->timeout($timeout ?? (int) config('tiktok.upload_timeout', 60))
                ->attach($campo, $conteudo, $nomeArquivo)
                ->post($url, $campos);
        } catch (ConnectionException $e) {
            return $this->falhaDeRede($e, [$appSecret, $accessToken]);
        }

        return $this->interpretar($resposta, 'A TikTok Shop recusou o arquivo.', [$appSecret, $accessToken]);
    }

    /**
     * Get Authorized Shops (202309) — escopo seller.authorization.info.
     *
     * @return array{ok: bool, http: int, codigo: int, message: string, data: array<string, mixed>, transitorio: bool}
     */
    public function lojasAutorizadas(string $appKey, string $appSecret, string $accessToken): array
    {
        $resultado = $this->requisitar($appKey, $appSecret, $accessToken, 'GET', '/authorization/202309/shops');

        if ($resultado['ok']) {
            $resultado['data'] = ['shops' => self::normalizarLojas((array) ($resultado['data']['shops'] ?? []))];
        }

        return $resultado;
    }

    /**
     * Reduz a lista de lojas da TikTok aos campos usados pelo Unitec.
     *
     * @param  array<array-key, mixed>  $lojas
     * @return list<array<string, string>>
     */
    public static function normalizarLojas(array $lojas): array
    {
        $shops = [];

        foreach ($lojas as $shop) {
            if (! is_array($shop) || ! filled($shop['id'] ?? null)) {
                continue;
            }

            $shops[] = [
                'id' => (string) $shop['id'],
                'name' => trim((string) ($shop['name'] ?? '')),
                'region' => strtoupper(trim((string) ($shop['region'] ?? ''))),
                'code' => trim((string) ($shop['code'] ?? '')),
                'cipher' => (string) ($shop['cipher'] ?? ''),
                'seller_type' => strtoupper(trim((string) ($shop['seller_type'] ?? ''))),
            ];
        }

        return $shops;
    }

    /**
     * @param  array<string, string>  $extra
     * @return array{ok: bool, http: int, codigo: int, message: string, data: array<string, mixed>, transitorio: bool}
     */
    private function token(string $appKey, string $appSecret, string $path, array $extra, string $mensagemPadrao): array
    {
        try {
            $response = $this->http()->get(
                rtrim((string) config('tiktok.auth_api_url'), '/').$path,
                $extra + ['app_key' => $appKey, 'app_secret' => $appSecret],
            );
        } catch (ConnectionException $e) {
            return $this->falhaDeRede($e, [$appSecret]);
        }

        $resultado = $this->interpretar($response, $mensagemPadrao, [$appSecret]);

        if (! $resultado['ok']) {
            return $resultado;
        }

        $dados = $resultado['data'];

        if (trim((string) ($dados['access_token'] ?? '')) === '') {
            return $this->resultado(false, $resultado['http'], -1, 'A TikTok Shop não retornou access token.', [], false);
        }

        // Os campos *_expire_in vêm como timestamp Unix (não duração).
        $dados['access_expira_em'] = $this->timestamp($dados['access_token_expire_in'] ?? null);
        $dados['refresh_expira_em'] = $this->timestamp($dados['refresh_token_expire_in'] ?? null);

        return $this->resultado(true, $resultado['http'], 0, 'OK', $dados, false);
    }

    private function http(): PendingRequest
    {
        return LicencaHttpClient::make()
            ->acceptJson()
            ->timeout((int) config('tiktok.http_timeout', 20));
    }

    /**
     * @param  list<string>  $segredos
     * @return array{ok: bool, http: int, codigo: int, message: string, data: array<string, mixed>, transitorio: bool}
     */
    private function interpretar(Response $response, string $mensagemPadrao, array $segredos): array
    {
        $http = $response->status();

        if ($response->serverError() || $http === 429) {
            return $this->resultado(false, $http, -1, 'TikTok Shop indisponível no momento (HTTP '.$http.').', [], true);
        }

        $json = $response->json();

        if (! is_array($json)) {
            return $this->resultado(false, $http, -1, $mensagemPadrao, [], false);
        }

        $codigo = (int) ($json['code'] ?? -1);

        if ($codigo !== 0) {
            $mensagem = $this->sanitizar(trim((string) ($json['message'] ?? '')) ?: $mensagemPadrao, $segredos);

            // 106001: a assinatura segue a documentação; a causa prática é Segredo que não pertence à Chave informada.
            if ($codigo === self::CODIGO_ASSINATURA_INVALIDA) {
                $mensagem = 'A TikTok Shop recusou a assinatura. Confira se o Segredo do aplicativo pertence à Chave do aplicativo informada (Partner Center > seu app > Gerenciar app), salve as credenciais novamente e reconecte.';
            }

            return $this->resultado(false, $http, $codigo, $mensagem.' (código '.$codigo.')', [], in_array($codigo, self::CODIGOS_TRANSITORIOS, true));
        }

        return $this->resultado(true, $http, 0, 'OK', is_array($json['data'] ?? null) ? $json['data'] : [], false);
    }

    /**
     * @param  list<string>  $segredos
     * @return array{ok: bool, http: int, codigo: int, message: string, data: array<string, mixed>, transitorio: bool}
     */
    private function falhaDeRede(ConnectionException $e, array $segredos): array
    {
        // A mensagem do cURL repete a URL completa (com app_secret na query): nunca propagar.
        Log::warning('tiktok.api.conexao_falhou', ['erro' => $this->sanitizar($e->getMessage(), $segredos)]);

        return $this->resultado(false, 0, -1, 'Não foi possível contatar a TikTok Shop. Tente novamente em instantes.', [], true);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{ok: bool, http: int, codigo: int, message: string, data: array<string, mixed>, transitorio: bool}
     */
    private function resultado(bool $ok, int $http, int $codigo, string $mensagem, array $data, bool $transitorio): array
    {
        return ['ok' => $ok, 'http' => $http, 'codigo' => $codigo, 'message' => $mensagem, 'data' => $data, 'transitorio' => $transitorio];
    }

    private function timestamp(mixed $valor): ?Carbon
    {
        $segundos = (int) $valor;

        // O refresh token pode vir com validade de ~100 anos; as colunas são TIMESTAMP do MySQL (limite 2038).
        return $segundos > 0 ? Carbon::createFromTimestamp(min($segundos, self::LIMITE_TIMESTAMP_MYSQL)) : null;
    }

    /**
     * @param  list<string>  $segredos
     */
    private function sanitizar(string $texto, array $segredos): string
    {
        foreach ($segredos as $segredo) {
            if ($segredo !== '') {
                $texto = str_replace($segredo, '***', $texto);
            }
        }

        return mb_substr(preg_replace('/(app_secret|refresh_token|access_token|auth_code)=[^&\s]+/i', '$1=***', $texto) ?? '', 0, 240);
    }
}

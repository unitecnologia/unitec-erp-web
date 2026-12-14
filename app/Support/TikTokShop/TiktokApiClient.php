<?php

namespace App\Support\TikTokShop;

use App\Models\LojaVirtualTiktok;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Chamadas do ERP à TikTok Shop Open API com o app da própria loja. Garante access token válido
 * (renovando SOMENTE quando falta pouco para vencer), assina e envia. Produtos, estoque e pedidos
 * seguem no banco local; este cliente só transporta.
 *
 * Retorno de executar(): ['ok', 'http', 'codigo', 'message', 'data', 'transitorio'] (mesmo formato de
 * TiktokOpenApiClient). Falhas locais (loja não conectada etc.) vêm com http 0.
 */
final class TiktokApiClient
{
    public function __construct(
        private readonly TiktokOpenApiClient $api,
    ) {}

    /**
     * @param  array<string, scalar>  $query
     * @param  array<array-key, mixed>|string|null  $corpo  array vira JSON; string é enviada como está
     * @return array{ok: bool, http: int, codigo: int, message: string, data: array<string, mixed>, transitorio: bool}
     */
    public function executar(LojaVirtualTiktok $vinculo, string $metodo, string $caminho, array $query = [], array|string|null $corpo = null): array
    {
        if (! $vinculo->estaConectada() || ! $vinculo->temCredenciais()) {
            return $this->falha('Loja não conectada à TikTok Shop.');
        }

        if ($vinculo->status === LojaVirtualTiktok::STATUS_REAUTORIZAR) {
            return $this->falha('Autorização expirada ou revogada. Conecte novamente a conta TikTok Shop.');
        }

        // Rotas de loja exigem a loja vinculada e usam sempre o shop_cipher dela.
        if (! str_starts_with($caminho, '/authorization/')) {
            $cipher = $vinculo->shopCipher();

            if ($cipher === '') {
                return $this->falha('Selecione a loja TikTok vinculada antes de usar esta operação.');
            }

            $query['shop_cipher'] = $cipher;
        }

        $token = $this->tokenValido($vinculo);

        if (! $token['ok']) {
            return $this->falha($token['message'], $token['transitorio']);
        }

        $json = is_array($corpo)
            ? (string) json_encode($corpo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : (string) ($corpo ?? '');

        return $this->api->requisitar(
            (string) $vinculo->app_key,
            (string) $vinculo->app_secret,
            $token['token'],
            $metodo,
            $caminho,
            array_map('strval', $query),
            $json,
        );
    }

    /**
     * Envio de arquivo (multipart) com o mesmo tratamento de loja/token de executar(), mas SEM shop_cipher:
     * Upload Product Image e Upload Product File (202309) recusam esse parâmetro (36009004). A loja
     * vinculada continua sendo exigida antes de enviar.
     *
     * @param  array<string, string>  $campos
     * @return array{ok: bool, http: int, codigo: int, message: string, data: array<string, mixed>, transitorio: bool}
     */
    public function enviarArquivo(LojaVirtualTiktok $vinculo, string $caminho, string $campo, mixed $conteudo, string $nomeArquivo, array $campos = [], ?int $timeout = null): array
    {
        if (! $vinculo->estaConectada() || ! $vinculo->temCredenciais()) {
            return $this->falha('Loja não conectada à TikTok Shop.');
        }

        if ($vinculo->status === LojaVirtualTiktok::STATUS_REAUTORIZAR) {
            return $this->falha('Autorização expirada ou revogada. Conecte novamente a conta TikTok Shop.');
        }

        $cipher = $vinculo->shopCipher();

        if ($cipher === '') {
            return $this->falha('Selecione a loja TikTok vinculada antes de usar esta operação.');
        }

        $token = $this->tokenValido($vinculo);

        if (! $token['ok']) {
            return $this->falha($token['message'], $token['transitorio']);
        }

        return $this->api->enviarArquivo(
            (string) $vinculo->app_key,
            (string) $vinculo->app_secret,
            $token['token'],
            $caminho,
            [], // Upload de imagem/arquivo NÃO aceita shop_cipher (erro 36009004); só app_key, timestamp e sign.
            $campo,
            $conteudo,
            $nomeArquivo,
            $campos,
            $timeout,
        );
    }

    /**
     * Access token utilizável. Renova sob trava por loja: a TikTok rotaciona o refresh token a cada
     * renovação, então duas renovações simultâneas invalidariam uma delas (por isso trava + releitura).
     *
     * @return array{ok: bool, message: string, token: string, transitorio: bool}
     */
    public function tokenValido(LojaVirtualTiktok $vinculo): array
    {
        if ($this->vigente($vinculo)) {
            return ['ok' => true, 'message' => 'OK', 'token' => (string) $vinculo->access_token, 'transitorio' => false];
        }

        $trava = Cache::lock('tiktok:token:'.$vinculo->getKey(), 60);

        try {
            $trava->block(10);
        } catch (LockTimeoutException) {
            return ['ok' => false, 'message' => 'Renovação do token em andamento. Tente novamente em instantes.', 'token' => '', 'transitorio' => true];
        }

        try {
            $vinculo->refresh();

            if ($this->vigente($vinculo)) { // outro processo renovou enquanto esperávamos
                return ['ok' => true, 'message' => 'OK', 'token' => (string) $vinculo->access_token, 'transitorio' => false];
            }

            return $this->renovar($vinculo);
        } finally {
            $trava->release();
        }
    }

    private function vigente(LojaVirtualTiktok $vinculo): bool
    {
        $margem = max(1, (int) config('tiktok.token_margem_minutos', 10));

        return filled($vinculo->access_token)
            && $vinculo->access_expira_em !== null
            && $vinculo->access_expira_em->gt(now()->addMinutes($margem));
    }

    /**
     * @return array{ok: bool, message: string, token: string, transitorio: bool}
     */
    private function renovar(LojaVirtualTiktok $vinculo): array
    {
        $refresh = (string) $vinculo->refresh_token;

        if ($refresh === '') {
            return $this->reautorizar($vinculo, 'Refresh token indisponível.');
        }

        $resposta = $this->api->renovarToken((string) $vinculo->app_key, (string) $vinculo->app_secret, $refresh);

        if (! $resposta['ok']) {
            if ($resposta['transitorio']) {
                $vinculo->forceFill(['ultimo_erro' => mb_substr($resposta['message'], 0, 255)])->save();

                return ['ok' => false, 'message' => $resposta['message'], 'token' => '', 'transitorio' => true];
            }

            return $this->reautorizar($vinculo, $resposta['message']);
        }

        $dados = $resposta['data'];

        $vinculo->forceFill([
            'access_token' => (string) $dados['access_token'],
            'refresh_token' => (string) ($dados['refresh_token'] ?? $refresh),
            'access_expira_em' => $dados['access_expira_em'] ?? null,
            'refresh_expira_em' => $dados['refresh_expira_em'] ?? $vinculo->refresh_expira_em,
            'granted_scopes' => array_values(array_map('strval', (array) ($dados['granted_scopes'] ?? $vinculo->granted_scopes ?? []))),
            'ultimo_erro' => null,
        ])->save();

        return ['ok' => true, 'message' => 'Token renovado.', 'token' => (string) $vinculo->access_token, 'transitorio' => false];
    }

    /**
     * @return array{ok: bool, message: string, token: string, transitorio: bool}
     */
    private function reautorizar(LojaVirtualTiktok $vinculo, string $motivo): array
    {
        $vinculo->forceFill([
            'status' => LojaVirtualTiktok::STATUS_REAUTORIZAR,
            'ultimo_erro' => mb_substr($motivo, 0, 255),
        ])->save();

        Log::warning('tiktok.reautorizar', ['loja_virtual_id' => $vinculo->loja_virtual_id]);

        return ['ok' => false, 'message' => 'Autorização expirada ou revogada. Conecte novamente a conta TikTok Shop.', 'token' => '', 'transitorio' => false];
    }

    /**
     * @return array{ok: bool, http: int, codigo: int, message: string, data: array<string, mixed>, transitorio: bool}
     */
    private function falha(string $mensagem, bool $transitorio = false): array
    {
        return ['ok' => false, 'http' => 0, 'codigo' => -1, 'message' => $mensagem, 'data' => [], 'transitorio' => $transitorio];
    }
}

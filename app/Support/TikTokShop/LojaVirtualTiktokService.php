<?php

namespace App\Support\TikTokShop;

use App\Models\LojaVirtual;
use App\Models\LojaVirtualTiktok;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Regras do ERP para ligar uma Loja Virtual (plataforma TikTok Shop) à conta do vendedor, direto na
 * API oficial e com o app do próprio cliente. Credenciais e tokens ficam criptografados no banco local.
 *
 * Retornos: ['ok' => bool, 'message' => string, 'data' => array].
 */
final class LojaVirtualTiktokService
{
    public function __construct(
        private readonly TiktokOpenApiClient $api,
        private readonly TiktokApiClient $cliente,
    ) {}

    /**
     * Grava as credenciais do app do cliente. App Secret em branco mantém o já salvo.
     *
     * @return array{ok: bool, message: string, data: array<string, mixed>}
     */
    public function salvarCredenciais(LojaVirtual $loja, string $appKey, string $appSecret, string $serviceId): array
    {
        if (! $loja->ehTiktokShop()) {
            return $this->falha('Esta loja não é do tipo TikTok Shop.');
        }

        $vinculo = $loja->tiktok;

        // Conta já autorizada: altera só as credenciais e preserva loja, produtos, pedidos e cursor.
        if ($vinculo?->estaConectada()) {
            return $this->alterarCredenciais($loja, $appKey, $appSecret, $serviceId);
        }

        $appKey = trim($appKey);
        $serviceId = trim($serviceId);
        $appSecret = trim($appSecret);

        if ($erro = $this->validarCredenciais($vinculo, $appKey, $appSecret, $serviceId)) {
            return $this->falha($erro);
        }

        $dados = [
            'status' => LojaVirtualTiktok::STATUS_NAO_CONECTADA,
            'app_key' => $appKey,
            'service_id' => $serviceId,
            'oauth_state_hash' => null,
            'oauth_state_expira_em' => null,
            'ultimo_erro' => null,
        ];

        if ($appSecret !== '') {
            $dados['app_secret'] = $appSecret;
        }

        $loja->tiktok()->updateOrCreate(['loja_virtual_id' => $loja->getKey()], $dados);

        return $this->sucesso('Credenciais salvas.');
    }

    /**
     * Altera Chave/Segredo/ID do serviço com a conta já autorizada, SEM desvincular: tokens, loja TikTok
     * (shop_id/shops), produtos vinculados, pedidos importados e cursor de sincronização são mantidos.
     * Se a Chave do aplicativo mudar, os tokens (emitidos para o app antigo) deixam de valer: o status
     * vira "reautorizar" e a sincronização pausa até a conta ser autorizada de novo (mesma loja).
     * Só o Segredo ou o ID do serviço: a conexão continua e basta testar.
     *
     * @return array{ok: bool, message: string, data: array<string, mixed>}
     */
    public function alterarCredenciais(LojaVirtual $loja, string $appKey, string $appSecret, string $serviceId): array
    {
        if (! $loja->ehTiktokShop()) {
            return $this->falha('Esta loja não é do tipo TikTok Shop.');
        }

        $vinculo = $loja->tiktok;

        if (! $vinculo?->estaConectada()) {
            return $this->salvarCredenciais($loja, $appKey, $appSecret, $serviceId);
        }

        $appKey = trim($appKey);
        $serviceId = trim($serviceId);
        $appSecret = trim($appSecret);

        if ($erro = $this->validarCredenciais($vinculo, $appKey, $appSecret, $serviceId)) {
            return $this->falha($erro);
        }

        $chaveMudou = ! hash_equals((string) $vinculo->app_key, $appKey);
        $segredoMudou = $appSecret !== '' && ! hash_equals((string) $vinculo->app_secret, $appSecret);
        $servicoMudou = ! hash_equals((string) $vinculo->service_id, $serviceId);

        if (! $chaveMudou && ! $segredoMudou && ! $servicoMudou) {
            return $this->sucesso('Nenhuma alteração nas credenciais.');
        }

        $dados = ['app_key' => $appKey, 'service_id' => $serviceId, 'ultimo_erro' => null];

        if ($segredoMudou) {
            $dados['app_secret'] = $appSecret;
        }

        if ($chaveMudou) {
            $dados['status'] = LojaVirtualTiktok::STATUS_REAUTORIZAR;
            $dados['ultimo_erro'] = 'Chave do aplicativo alterada. Reautorize a conta para continuar.';
        }

        $vinculo->forceFill($dados)->save();

        // A falha de assinatura anterior não vale para as novas credenciais: libera a próxima rodada.
        Cache::forget('tiktok:pedidos:espera:'.$loja->getKey());

        return $chaveMudou
            ? $this->sucesso('Credenciais alteradas. Como a Chave do aplicativo mudou, reautorize a conta; a loja TikTok, os produtos vinculados e os pedidos são mantidos.', ['reautorizar' => true])
            : $this->sucesso('Credenciais alteradas. Use "Testar conexão" para validar.');
    }

    private function validarCredenciais(?LojaVirtualTiktok $vinculo, string $appKey, string $appSecret, string $serviceId): ?string
    {
        if (preg_match('/^[A-Za-z0-9_\-]{4,80}$/', $appKey) !== 1) {
            return 'Chave do aplicativo inválida.';
        }

        if (preg_match('/^[A-Za-z0-9_\-]{4,80}$/', $serviceId) !== 1) {
            return 'ID do serviço inválido.';
        }

        if ($appSecret === '' && blank($vinculo?->app_secret)) {
            return 'Informe o segredo do aplicativo.';
        }

        if ($appSecret !== '' && preg_match('/^\S{8,200}$/', $appSecret) !== 1) {
            return 'Segredo do aplicativo inválido.';
        }

        return null;
    }

    /**
     * Gera o link oficial de autorização (state de uso único, 30 min).
     *
     * @return array{ok: bool, message: string, data: array<string, mixed>}
     */
    public function conectar(LojaVirtual $loja, bool $reautorizar = false): array
    {
        if (! $loja->ehTiktokShop()) {
            return $this->falha('Esta loja não é do tipo TikTok Shop.');
        }

        $vinculo = $loja->tiktok;

        if (! $vinculo || ! $vinculo->temCredenciais()) {
            return $this->falha('Salve as credenciais do app TikTok (chave do aplicativo, segredo do aplicativo e ID do serviço) antes de conectar.');
        }

        if ($vinculo->status === LojaVirtualTiktok::STATUS_CONECTADA && ! $reautorizar) {
            return $this->falha('Esta loja já está conectada. Desvincule antes de conectar outra conta.');
        }

        $state = Str::random(48);

        $vinculo->forceFill([
            'status' => LojaVirtualTiktok::STATUS_PENDENTE,
            'oauth_state_hash' => hash('sha256', $state),
            'oauth_state_expira_em' => now()->addMinutes((int) config('tiktok.oauth_state_ttl_minutes', 30)),
            'ultimo_erro' => null,
        ])->save();

        $url = rtrim((string) config('tiktok.authorize_url'), '?').'?'.http_build_query([
            'service_id' => (string) $vinculo->service_id,
            'state' => $state,
        ]);

        return $this->sucesso('Autorize a conta no navegador. O ERP conclui sozinho.', ['authorize_url' => $url]);
    }

    /**
     * Conclui a autorização (callback ou URL colada): valida o state, troca o código, grava tokens e lojas.
     *
     * @param  int|null  $lojaId  quando informado, o state precisa pertencer a esta loja virtual
     * @param  string|null  $appKey  app_key do retorno da TikTok; quando informado, precisa ser a chave desta loja
     * @return array{ok: bool, message: string, data: array<string, mixed>}
     */
    public function concluirAutorizacao(string $codigo, string $state, ?int $lojaId = null, ?string $appKey = null): array
    {
        $codigo = trim($codigo);
        $state = trim($state);

        if ($codigo === '' || $state === '' || strtolower($codigo) === 'null') {
            return $this->falha('Retorno inválido da TikTok Shop.');
        }

        $hash = hash('sha256', $state);

        $vinculo = LojaVirtualTiktok::query()
            ->where('oauth_state_hash', $hash)
            ->where('status', LojaVirtualTiktok::STATUS_PENDENTE)
            ->first();

        if (! $vinculo || ($lojaId !== null && (int) $vinculo->loja_virtual_id !== $lojaId)) {
            return $this->falha('Sessão de autorização expirada. Clique em Conectar novamente.');
        }

        // O app_key do retorno (quando vier) precisa ser o do app desta loja; o state NÃO é consumido se divergir.
        $appKey = trim((string) $appKey);

        if ($appKey !== '' && ! hash_equals((string) $vinculo->app_key, $appKey)) {
            return $this->falha('O retorno é de outro aplicativo da TikTok Shop (chave do aplicativo diferente da cadastrada).');
        }

        if ($vinculo->oauth_state_expira_em !== null && $vinculo->oauth_state_expira_em->isPast()) {
            return $this->registrarErro($vinculo, 'Autorização expirada. Clique em Conectar para tentar novamente.');
        }

        // O state só vale uma vez: reivindicação atômica.
        $reivindicado = LojaVirtualTiktok::query()
            ->whereKey($vinculo->getKey())
            ->where('oauth_state_hash', $hash)
            ->update(['oauth_state_hash' => null, 'oauth_state_expira_em' => null]);

        if ($reivindicado !== 1) {
            return $this->falha('Esta autorização já foi utilizada.');
        }

        $vinculo->refresh();
        $chave = (string) $vinculo->app_key;
        $segredo = (string) $vinculo->app_secret;

        $token = $this->api->trocarCodigo($chave, $segredo, $codigo);

        if (! $token['ok']) {
            return $this->registrarErro($vinculo, $token['message']);
        }

        $dados = $token['data'];

        // 0 = vendedor (TTS). Outros tipos (criador, parceiro) não servem a este ERP.
        if ((int) ($dados['user_type'] ?? -1) !== 0) {
            return $this->registrarErro($vinculo, 'A autorização precisa ser feita por um vendedor (Seller) da TikTok Shop.');
        }

        $lojas = $this->api->lojasAutorizadas($chave, $segredo, (string) $dados['access_token']);

        if (! $lojas['ok']) {
            return $this->registrarErro($vinculo, $lojas['message']);
        }

        $shops = array_values((array) ($lojas['data']['shops'] ?? []));

        try {
            $vinculo->forceFill([
                'status' => LojaVirtualTiktok::STATUS_CONECTADA,
                'open_id' => trim((string) ($dados['open_id'] ?? '')),
                'seller_name' => trim((string) ($dados['seller_name'] ?? '')),
                'access_token' => (string) $dados['access_token'],
                'refresh_token' => (string) ($dados['refresh_token'] ?? ''),
                'access_expira_em' => $dados['access_expira_em'] ?? null,
                'refresh_expira_em' => $dados['refresh_expira_em'] ?? null,
                'granted_scopes' => array_values(array_map('strval', (array) ($dados['granted_scopes'] ?? []))),
                'shops' => $shops,
                'vinculado_em' => now(),
                'ultimo_erro' => null,
            ])->save();
        } catch (QueryException $e) {
            // A mensagem do banco traz o SQL com os valores (tokens): registra só a classe e o SQLSTATE.
            Log::warning('tiktok.conexao.gravacao_falhou', ['sqlstate' => (string) $e->getCode()]);

            return $this->registrarErro($vinculo, 'Não foi possível gravar a conexão com a TikTok Shop. Clique em Conectar para autorizar novamente.');
        }

        $ajuste = $this->ajustarLojaVinculada($vinculo, $shops);

        if (! $ajuste['ok']) {
            return $ajuste;
        }

        return $this->sucesso('Conta TikTok Shop conectada.', ['seller_name' => (string) $vinculo->seller_name]);
    }

    /**
     * Alternativa quando a Redirect URL não chega ao ERP: o usuário cola a URL de retorno da TikTok.
     *
     * @return array{ok: bool, message: string, data: array<string, mixed>}
     */
    public function concluirPorUrl(LojaVirtual $loja, string $urlRetorno): array
    {
        $query = $this->extrairParametrosRetorno($urlRetorno);

        // Nomes dos parâmetros não diferenciam maiúsculas; os VALORES são usados exatamente como vieram.
        return $this->concluirAutorizacao(
            (string) ($query['code'] ?? ''),
            (string) ($query['state'] ?? ''),
            (int) $loja->getKey(),
            isset($query['app_key']) ? (string) $query['app_key'] : null,
        );
    }

    /**
     * Extrai os parâmetros da URL (ou só da query) colada pelo usuário, sem alterar nenhum valor.
     *
     * @return array<string, string> chaves em minúsculas
     */
    private function extrairParametrosRetorno(string $urlRetorno): array
    {
        $texto = trim(html_entity_decode($urlRetorno, ENT_QUOTES | ENT_HTML5), " \t\n\r\0\x0B\"'<>");

        $posicao = strpos($texto, '?');
        $query = $posicao !== false
            ? substr($texto, $posicao + 1)
            : (str_contains($texto, '=') ? $texto : '');

        // O fragmento (#...) nunca faz parte da query.
        $query = explode('#', $query, 2)[0];

        parse_str($query, $bruto);

        $parametros = [];

        foreach ($bruto as $chave => $valor) {
            if (is_string($valor)) {
                $parametros[strtolower((string) $chave)] = $valor;
            }
        }

        return $parametros;
    }

    /**
     * Consulta local (polling da tela): expira o pendente esquecido.
     *
     * @return array{ok: bool, message: string, data: array<string, mixed>}
     */
    public function statusPendente(LojaVirtual $loja): array
    {
        $vinculo = $loja->tiktok;

        if ($vinculo && $vinculo->status === LojaVirtualTiktok::STATUS_PENDENTE
            && $vinculo->oauth_state_expira_em !== null && $vinculo->oauth_state_expira_em->isPast()) {
            return $this->registrarErro($vinculo, 'Autorização expirada. Clique em Conectar para tentar novamente.');
        }

        return $this->sucesso('OK', ['status' => $vinculo?->status ?? LojaVirtualTiktok::STATUS_NAO_CONECTADA]);
    }

    /**
     * Testa ponta a ponta (token + assinatura + API) e atualiza as lojas autorizadas.
     *
     * @return array{ok: bool, message: string, data: array<string, mixed>}
     */
    public function testar(LojaVirtual $loja): array
    {
        $vinculo = $loja->tiktok;

        if (! $vinculo || ! $vinculo->estaConectada()) {
            return $this->falha('Loja não conectada à TikTok Shop.');
        }

        $resposta = $this->cliente->executar($vinculo, 'GET', '/authorization/202309/shops');

        if (! $resposta['ok']) {
            if ($vinculo->fresh()?->status !== LojaVirtualTiktok::STATUS_REAUTORIZAR) {
                $vinculo->forceFill(['ultimo_erro' => mb_substr($resposta['message'], 0, 255)])->save();
            }

            return $this->falha($resposta['message']);
        }

        $shops = TiktokOpenApiClient::normalizarLojas((array) ($resposta['data']['shops'] ?? []));

        $vinculo->forceFill(['shops' => $shops, 'ultimo_erro' => null, 'testado_em' => now()])->save();

        $ajuste = $this->ajustarLojaVinculada($vinculo, $shops);

        return $ajuste['ok'] ? $this->sucesso('Conexão OK.', ['lojas' => count($shops)]) : $ajuste;
    }

    /**
     * Escolhe qual loja TikTok (entre as autorizadas) esta Loja Virtual representa.
     *
     * @return array{ok: bool, message: string, data: array<string, mixed>}
     */
    public function selecionarLoja(LojaVirtual $loja, string $shopId): array
    {
        $vinculo = $loja->tiktok;

        if (! $vinculo || ! $vinculo->estaConectada()) {
            return $this->falha('Loja não conectada à TikTok Shop.');
        }

        $shop = collect((array) $vinculo->shops)->first(fn ($s): bool => is_array($s) && (string) ($s['id'] ?? '') === $shopId);

        if (! is_array($shop)) {
            return $this->falha('Loja TikTok inválida para esta conexão.');
        }

        return $this->vincularShop($vinculo, $shop);
    }

    /**
     * Remove a conexão (tokens, lojas, identidade do vendedor) e mantém as credenciais do app.
     *
     * @return array{ok: bool, message: string, data: array<string, mixed>}
     */
    public function desvincular(LojaVirtual $loja): array
    {
        $vinculo = $loja->tiktok;

        if (! $vinculo) {
            return $this->sucesso('Loja já estava sem vínculo.');
        }

        $vinculo->forceFill([
            'status' => LojaVirtualTiktok::STATUS_NAO_CONECTADA,
            'oauth_state_hash' => null,
            'oauth_state_expira_em' => null,
            'open_id' => null,
            'access_token' => null,
            'refresh_token' => null,
            'access_expira_em' => null,
            'refresh_expira_em' => null,
            'shop_id' => null,
            'shop_code' => null,
            'shop_name' => null,
            'shop_region' => null,
            'seller_type' => null,
            'seller_name' => null,
            'shops' => null,
            'granted_scopes' => null,
            'vinculado_em' => null,
            'testado_em' => null,
            'ultimo_erro' => null,
        ])->save();

        return $this->sucesso('Loja TikTok Shop desvinculada.');
    }

    /**
     * @return array<string, mixed>|null Resumo seguro para a tela (sem App Secret nem tokens).
     */
    public function resumo(LojaVirtual $loja): ?array
    {
        $vinculo = $loja->tiktok;

        if (! $vinculo) {
            return null;
        }

        $concedidos = array_values(array_map('strval', (array) $vinculo->granted_scopes));

        return [
            'status' => (string) $vinculo->status,
            'conectada' => $vinculo->status === LojaVirtualTiktok::STATUS_CONECTADA,
            'pendente' => $vinculo->status === LojaVirtualTiktok::STATUS_PENDENTE,
            'credenciais' => $vinculo->temCredenciais(),
            'app_key' => (string) $vinculo->app_key,
            'service_id' => (string) $vinculo->service_id,
            'seller_name' => (string) $vinculo->seller_name,
            'shop_id' => (string) $vinculo->shop_id,
            'shop_name' => (string) $vinculo->shop_name,
            'shop_code' => (string) $vinculo->shop_code,
            'shop_region' => (string) $vinculo->shop_region,
            'shops' => array_map(
                fn (array $s): array => ['id' => (string) ($s['id'] ?? ''), 'name' => (string) ($s['name'] ?? ''), 'region' => (string) ($s['region'] ?? '')],
                array_values(array_filter((array) $vinculo->shops, 'is_array')),
            ),
            'escopos_faltando' => $vinculo->estaConectada() ? TiktokConfig::escoposFaltando($concedidos) : [],
            'vinculado_em' => $vinculo->vinculado_em?->format('d/m/Y H:i'),
            'testado_em' => $vinculo->testado_em?->format('d/m/Y H:i'),
            'ultimo_erro' => (string) $vinculo->ultimo_erro,
        ];
    }

    /**
     * Mantém a loja TikTok vinculada coerente com as autorizadas: seleciona a única, exige escolha
     * quando há várias e acusa quando a vinculada deixou de constar.
     *
     * @param  list<array<string, string>>  $shops
     * @return array{ok: bool, message: string, data: array<string, mixed>}
     */
    private function ajustarLojaVinculada(LojaVirtualTiktok $vinculo, array $shops): array
    {
        if (blank($vinculo->shop_id)) {
            return count($shops) === 1 ? $this->vincularShop($vinculo, $shops[0]) : $this->sucesso('OK');
        }

        if (! collect($shops)->contains(fn (array $s): bool => (string) ($s['id'] ?? '') === (string) $vinculo->shop_id)) {
            return $this->registrarErro($vinculo, 'A loja TikTok vinculada não consta mais entre as autorizadas. Conecte novamente.');
        }

        return $this->sucesso('OK');
    }

    /**
     * @param  array<string, mixed>  $shop
     * @return array{ok: bool, message: string, data: array<string, mixed>}
     */
    private function vincularShop(LojaVirtualTiktok $vinculo, array $shop): array
    {
        $shopId = (string) ($shop['id'] ?? '');

        $emUso = LojaVirtualTiktok::query()
            ->where('shop_id', $shopId)
            ->whereKeyNot($vinculo->getKey())
            ->exists();

        if ($emUso) {
            return $this->registrarErro($vinculo, 'Esta loja TikTok já está vinculada a outra loja virtual do ERP.');
        }

        $vinculo->forceFill([
            'shop_id' => $shopId,
            'shop_code' => (string) ($shop['code'] ?? ''),
            'shop_name' => (string) ($shop['name'] ?? ''),
            'shop_region' => (string) ($shop['region'] ?? ''),
            'seller_type' => (string) ($shop['seller_type'] ?? ''),
        ])->save();

        return $this->sucesso('Loja TikTok selecionada.', ['shop_id' => $shopId]);
    }

    /**
     * @return array{ok: bool, message: string, data: array<string, mixed>}
     */
    private function registrarErro(LojaVirtualTiktok $vinculo, string $mensagem): array
    {
        $vinculo->forceFill([
            'status' => LojaVirtualTiktok::STATUS_ERRO,
            'oauth_state_hash' => null,
            'oauth_state_expira_em' => null,
            'ultimo_erro' => mb_substr($mensagem, 0, 255),
        ])->save();

        return $this->falha($mensagem);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{ok: bool, message: string, data: array<string, mixed>}
     */
    private function sucesso(string $mensagem, array $data = []): array
    {
        return ['ok' => true, 'message' => $mensagem, 'data' => $data];
    }

    /**
     * @return array{ok: bool, message: string, data: array<string, mixed>}
     */
    private function falha(string $mensagem): array
    {
        return ['ok' => false, 'message' => $mensagem, 'data' => []];
    }
}

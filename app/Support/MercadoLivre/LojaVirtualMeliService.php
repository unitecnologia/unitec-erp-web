<?php

namespace App\Support\MercadoLivre;

use App\Models\LojaVirtual;
use App\Models\LojaVirtualMeli;
use App\Models\MeliHubPair;

/**
 * Regras do ERP para ligar uma Loja Virtual (plataforma Mercado Livre) à conta do vendedor.
 * Conexão via hub Unitec (padrão) ou, no próprio servidor hub, OAuth direto. Credenciais e tokens
 * ficam criptografados no banco local (LojaVirtualMeli).
 *
 * Retornos: ['ok' => bool, 'message' => string, 'data' => array].
 */
final class LojaVirtualMeliService
{
    public function __construct(
        private readonly MeliHubService $hub,
        private readonly MeliOAuthService $oauth,
        private readonly MeliApiClient $api,
    ) {}

    /** Garante a linha de configuração da loja (com os mesmos padrões de URL usados antes na empresa). */
    public function garantirConfig(LojaVirtual $loja): LojaVirtualMeli
    {
        $meli = $loja->meli;

        if (! $meli) {
            $meli = $loja->meli()->create([
                'app_url' => MeliConfig::appUrl(null) ?: null,
                'hub_url' => MeliConfig::hubUrl(null),
            ]);
            $loja->setRelation('meli', $meli);
        }

        return $meli;
    }

    /**
     * Grava a configuração avançada. Client Secret em branco mantém o já salvo.
     *
     * @param  array<string, mixed>  $cfg  is_hub, app_url, hub_url, client_id, client_secret, redirect_uri
     * @return array{ok: bool, message: string, data: array<string, mixed>}
     */
    public function salvarConfig(LojaVirtual $loja, array $cfg): array
    {
        if (! $loja->ehMercadoLivre()) {
            return $this->falha('Esta loja não é do tipo Mercado Livre.');
        }

        $clientId = trim((string) ($cfg['client_id'] ?? ''));
        $secret = trim((string) ($cfg['client_secret'] ?? ''));
        $appUrl = rtrim(trim((string) ($cfg['app_url'] ?? '')), '/');
        $hubUrl = rtrim(trim((string) ($cfg['hub_url'] ?? '')), '/');
        $redirect = trim((string) ($cfg['redirect_uri'] ?? ''));

        if (preg_match('/^\S{0,120}$/', $clientId) !== 1) {
            return $this->falha('Client ID inválido.');
        }

        if ($secret !== '' && preg_match('/^\S{8,200}$/', $secret) !== 1) {
            return $this->falha('Client Secret inválido.');
        }

        foreach (['APP URL' => $appUrl, 'Hub URL' => $hubUrl, 'URI de redirect' => $redirect] as $rotulo => $url) {
            if ($url !== '' && ! $this->urlHttpValida($url)) {
                return $this->falha($rotulo.' inválida (use http:// ou https://).');
            }
        }

        $meli = $this->garantirConfig($loja);

        $dados = [
            'is_hub' => (bool) ($cfg['is_hub'] ?? false),
            'app_url' => $appUrl !== '' ? $appUrl : null,
            'hub_url' => $hubUrl !== '' ? $hubUrl : null,
            'client_id' => $clientId !== '' ? $clientId : null,
            'redirect_uri' => $redirect !== '' ? $redirect : null,
        ];

        if ($secret !== '') {
            $dados['client_secret'] = $secret;
        }

        $meli->fill($dados);
        $meli->redirect_uri = $this->redirectSemLocalhost($meli);
        $meli->save();

        return $this->sucesso('Configuração do Mercado Livre salva.');
    }

    /**
     * Inicia a conexão: no servidor hub redireciona direto ao Mercado Livre (OAuth); nos demais cria
     * um pareamento no hub Unitec e devolve a URL para o navegador.
     *
     * @return array{ok: bool, message: string, data: array<string, mixed>}  data: tipo=redirect|pareamento, url, uuid?
     */
    public function iniciar(LojaVirtual $loja, int $userId): array
    {
        if (! $loja->ehMercadoLivre()) {
            return $this->falha('Esta loja não é do tipo Mercado Livre.');
        }

        $meli = $this->garantirConfig($loja);

        if ($this->hub->isSelfHub($meli)) {
            $hub = MeliConfig::forMeli(MeliConfig::hubMeli($meli));

            if (trim((string) $meli->client_id) === '') {
                $meli->client_id = $hub['client_id'] !== '' ? $hub['client_id'] : null;
            }

            if (trim((string) $meli->client_secret) === '') {
                $meli->client_secret = $hub['client_secret'] !== '' ? $hub['client_secret'] : null;
            }

            $redirect = MeliConfig::redirectUri($meli);
            $meli->redirect_uri = $redirect !== '' ? $redirect : rtrim($this->hub->hubBaseUrl($meli), '/').'/admin/meli/oauth/callback';
            $meli->save();

            $resultado = $this->oauth->beginAuthorization($loja->load('meli'), $userId);

            if (! $resultado['ok'] || ! is_array($resultado['data'] ?? null)) {
                return $this->falha($resultado['message']);
            }

            return $this->sucesso($resultado['message'], ['tipo' => 'redirect', 'url' => (string) $resultado['data']['authorize_url']]);
        }

        if ($this->hub->isLocalBrowser()) {
            return $this->falha('Não dá para autorizar pelo localhost. Abra o ERP em https://unitecnologiasc.com.br (com a atualização publicada) e clique em Conectar.');
        }

        $resultado = $this->hub->createRemotePair($loja);

        if (! $resultado['ok'] || ! is_array($resultado['data'] ?? null)) {
            return $this->falha($resultado['message']);
        }

        $uuid = (string) ($resultado['data']['uuid'] ?? '');
        $url = trim((string) ($resultado['data']['connect_url'] ?? ''));

        if ($uuid === '' || $url === '') {
            return $this->falha('Hub Unitec não retornou URL de conexão.');
        }

        return $this->sucesso('Autorize no navegador. Esta tela conclui sozinha após a autorização.', [
            'tipo' => 'pareamento',
            'url' => $url,
            'uuid' => $uuid,
        ]);
    }

    /**
     * Consulta o pareamento no hub e, se autorizado, grava a conexão. data.status = status do pareamento.
     *
     * @return array{ok: bool, message: string, data: array<string, mixed>}
     */
    public function consultarPareamento(LojaVirtual $loja, string $uuid): array
    {
        if (! $loja->ehMercadoLivre() || $uuid === '') {
            return $this->falha('Pareamento inválido.');
        }

        $resultado = $this->hub->fetchRemotePairStatus($uuid, $loja->meli);

        if (! $resultado['ok'] || ! is_array($resultado['data'] ?? null)) {
            return $this->sucesso('Aguardando.', ['status' => MeliHubPair::STATUS_PENDING]);
        }

        $dados = $resultado['data'];
        $status = (string) ($dados['status'] ?? '');

        if ($status === MeliHubPair::STATUS_AUTHORIZED) {
            $conexao = $this->registrarConexao($loja, [
                'user_id' => (string) ($dados['meli_user_id'] ?? ''),
                'nickname' => (string) ($dados['nickname'] ?? ''),
                'access_token' => (string) ($dados['access_token'] ?? ''),
                'refresh_token' => (string) ($dados['refresh_token'] ?? ''),
                'expires_at' => filled($dados['token_expires_at'] ?? null) ? $dados['token_expires_at'] : null,
            ]);

            $conexao['data']['status'] = $conexao['ok'] ? $status : MeliHubPair::STATUS_ERROR;

            return $conexao;
        }

        if (in_array($status, [MeliHubPair::STATUS_EXPIRED, MeliHubPair::STATUS_ERROR], true)) {
            return $this->falha((string) ($dados['erro'] ?? 'Falha ou expiração no pareamento. Tente novamente.'), ['status' => $status]);
        }

        return $this->sucesso('Aguardando.', ['status' => $status !== '' ? $status : MeliHubPair::STATUS_PENDING]);
    }

    /**
     * Grava a conexão (callback OAuth direto ou pareamento do hub) e habilita a loja.
     *
     * @param  array{user_id?: string, nickname?: string, access_token?: string, refresh_token?: string, expires_at?: mixed}  $dados
     * @return array{ok: bool, message: string, data: array<string, mixed>}
     */
    public function registrarConexao(LojaVirtual $loja, array $dados): array
    {
        if (! $loja->ehMercadoLivre()) {
            return $this->falha('Esta loja não é do tipo Mercado Livre.');
        }

        $token = trim((string) ($dados['access_token'] ?? ''));
        $userId = trim((string) ($dados['user_id'] ?? ''));

        if ($token === '') {
            return $this->falha('Mercado Livre não retornou access token.');
        }

        if ($userId !== '') {
            // Um vendedor ML só pode estar ligado a UMA loja (o webhook identifica a loja pela conta).
            $outraConectada = LojaVirtualMeli::query()
                ->where('user_id', $userId)
                ->whereNotNull('access_token')
                ->where('loja_virtual_id', '!=', $loja->getKey())
                ->exists();

            if ($outraConectada) {
                return $this->falha('Esta conta Mercado Livre já está conectada a outra loja virtual. Desvincule-a antes de conectar aqui.');
            }
        }

        $meli = $this->garantirConfig($loja);
        $meli->forceFill([
            'user_id' => $userId !== '' ? $userId : null,
            'nickname' => trim((string) ($dados['nickname'] ?? '')) ?: null,
            'access_token' => $token,
            'refresh_token' => trim((string) ($dados['refresh_token'] ?? '')) ?: null,
            'token_expires_at' => $dados['expires_at'] ?? null,
            'vinculado_em' => now(),
        ])->save();

        $loja->forceFill(['ativo' => true])->save();

        return $this->sucesso('Conta Mercado Livre conectada com sucesso.');
    }

    /**
     * @return array{ok: bool, message: string, data: array<string, mixed>}
     */
    public function testar(LojaVirtual $loja): array
    {
        $meli = $loja->ehMercadoLivre() ? $loja->meli : null;
        $token = $meli ? $this->api->accessTokenFor($meli) : null;

        if ($token === null) {
            return $this->falha('Conta não conectada ou token inválido.');
        }

        $resultado = $this->api->getMe($token);

        if (! $resultado['ok']) {
            return $this->falha($resultado['message']);
        }

        $nickname = trim((string) ($resultado['data']['nickname'] ?? $meli->nickname ?? ''));

        return $this->sucesso($nickname !== '' ? 'Conexão OK — conta '.$nickname : 'Conexão OK.');
    }

    /**
     * @return array{ok: bool, message: string, data: array<string, mixed>}
     */
    public function desvincular(LojaVirtual $loja): array
    {
        if (! $loja->ehMercadoLivre()) {
            return $this->falha('Esta loja não é do tipo Mercado Livre.');
        }

        $loja->meli?->forceFill([
            'user_id' => null,
            'nickname' => null,
            'access_token' => null,
            'refresh_token' => null,
            'token_expires_at' => null,
            'vinculado_em' => null,
        ])->save();

        $loja->forceFill(['ativo' => false])->save();

        return $this->sucesso('Conta desvinculada. Conecte novamente para receber pedidos.');
    }

    /**
     * Resumo seguro para a tela (nunca inclui Client Secret nem tokens).
     *
     * @return array<string, mixed>
     */
    public function resumo(LojaVirtual $loja): array
    {
        $meli = $loja->ehMercadoLivre() ? $loja->meli : null;
        $cfg = MeliConfig::forMeli($meli);

        return [
            'conectada' => (bool) $meli?->estaConectada(),
            'nickname' => (string) ($meli?->nickname ?? ''),
            'user_id' => (string) ($meli?->user_id ?? ''),
            'vinculado_em' => $meli?->vinculado_em?->format('d/m/Y H:i'),
            'is_hub' => $cfg['is_hub'],
            'client_id' => $cfg['client_id'],
            'tem_secret' => $cfg['client_secret'] !== '',
            'app_url' => $cfg['app_url'] !== '' ? $cfg['app_url'] : MeliConfig::HUB_URL_PADRAO,
            'hub_url' => $cfg['hub_url'],
            'redirect_uri' => $cfg['redirect_uri'],
            'webhook_url' => MeliConfig::webhookUrl($meli),
        ];
    }

    /** redirect_uri apontando para localhost não serve ao Mercado Livre: troca pelo calculado (ou limpa). */
    private function redirectSemLocalhost(LojaVirtualMeli $meli): ?string
    {
        $atual = trim((string) $meli->redirect_uri);

        if ($atual === '') {
            return null;
        }

        $host = strtolower((string) (parse_url($atual, PHP_URL_HOST) ?: ''));

        if (! in_array($host, ['127.0.0.1', 'localhost', '::1'], true)) {
            return $atual;
        }

        $meli->redirect_uri = null;
        $calculado = MeliConfig::redirectUri($meli);
        $hostCalculado = strtolower((string) (parse_url($calculado, PHP_URL_HOST) ?: ''));

        return $calculado !== '' && ! in_array($hostCalculado, ['127.0.0.1', 'localhost', '::1'], true) ? $calculado : null;
    }

    private function urlHttpValida(string $url): bool
    {
        return filter_var($url, FILTER_VALIDATE_URL) !== false
            && in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{ok: bool, message: string, data: array<string, mixed>}
     */
    private function sucesso(string $message, array $data = []): array
    {
        return ['ok' => true, 'message' => $message, 'data' => $data];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{ok: bool, message: string, data: array<string, mixed>}
     */
    private function falha(string $message, array $data = []): array
    {
        return ['ok' => false, 'message' => $message, 'data' => $data];
    }
}

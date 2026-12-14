<?php

namespace App\Filament\Resources\LojaVirtualResource\Pages\Concerns;

use App\Models\LojaVirtual;
use App\Models\LojaVirtualProduto;
use App\Models\LojaVirtualTiktok;
use App\Support\Erp\ErpAccess;
use App\Support\TikTokShop\LojaVirtualTiktokProdutosService;
use App\Support\TikTokShop\LojaVirtualTiktokPublicacaoService;
use App\Support\TikTokShop\LojaVirtualTiktokService;
use Filament\Notifications\Notification;

/**
 * Credenciais / Conectar / Testar / Desvincular TikTok Shop dentro do modal de Lojas Virtuais.
 * Toda ação relê a loja pelo escopo de empresas do usuário (nunca confia em formId vindo do navegador).
 * O App Secret só trafega do navegador para o servidor ao salvar. O valor salvo só volta para a tela
 * quando um usuário autorizado clica no olho (alternarSegredoTiktok) e é descarregado ao ocultar/salvar/fechar.
 */
trait ManagesLojaVirtualTiktok
{
    /** @var array{app_key: string, app_secret: string, service_id: string} */
    public array $tiktokCred = ['app_key' => '', 'app_secret' => '', 'service_id' => ''];

    public string $tiktokUrlRetorno = '';

    /** Segredo salvo só é carregado na tela quando um usuário autorizado clica no olho. */
    public bool $tiktokSegredoVisivel = false;

    /** Olho do Segredo do aplicativo: mostra (carregando o valor salvo) ou oculta (descarrega). */
    public function alternarSegredoTiktok(): void
    {
        $loja = $this->lojaTiktokAutorizada(notificar: false);

        if ($this->tiktokSegredoVisivel) {
            $atual = (string) ($this->tiktokCred['app_secret'] ?? '');
            $salvo = $loja ? (string) ($loja->tiktok?->app_secret ?? '') : '';

            // Descarrega o valor salvo da tela; um valor novo digitado pelo usuário é mantido.
            if ($atual !== '' && ($salvo === '' || hash_equals($salvo, $atual))) {
                $this->tiktokCred['app_secret'] = '';
            }

            $this->tiktokSegredoVisivel = false;

            return;
        }

        if (! $loja) {
            Notification::make()->title('TikTok Shop')->body('Sem permissão para visualizar o segredo do aplicativo.')->warning()->send();

            return;
        }

        if (blank($this->tiktokCred['app_secret'] ?? '')) {
            $this->tiktokCred['app_secret'] = (string) ($loja->tiktok?->app_secret ?? '');
        }

        $this->tiktokSegredoVisivel = true;
    }

    /** "Alterar credenciais" com a conta conectada: mostra os campos na mesma tela. */
    public bool $tiktokEditandoCred = false;

    public function editarCredenciaisTiktok(): void
    {
        if (! $loja = $this->lojaTiktokAutorizada()) {
            return;
        }

        $this->tiktokCred = [
            'app_key' => (string) ($loja->tiktok?->app_key ?? ''),
            'app_secret' => '',
            'service_id' => (string) ($loja->tiktok?->service_id ?? ''),
        ];
        $this->tiktokSegredoVisivel = false;
        $this->tiktokEditandoCred = true;
    }

    public function cancelarEdicaoCredenciaisTiktok(): void
    {
        $loja = $this->lojaTiktokAutorizada(notificar: false);

        $this->tiktokCred = [
            'app_key' => (string) ($loja?->tiktok?->app_key ?? ''),
            'app_secret' => '',
            'service_id' => (string) ($loja?->tiktok?->service_id ?? ''),
        ];
        $this->tiktokSegredoVisivel = false;
        $this->tiktokEditandoCred = false;
    }

    /** Autoriza a conta de novo sem desvincular (mesma loja TikTok, produtos e pedidos mantidos). */
    public function reautorizarTiktok(): void
    {
        if (! $loja = $this->lojaTiktokAutorizada()) {
            return;
        }

        $resultado = app(LojaVirtualTiktokService::class)->conectar($loja, reautorizar: true);

        if (! $resultado['ok']) {
            $this->notificarTiktok($resultado);

            return;
        }

        $this->tiktokUrlRetorno = '';
        $this->tiktokEditandoCred = false;
        $this->tiktokCred['app_secret'] = '';
        $this->tiktokSegredoVisivel = false;
        $this->notificarTiktok($resultado);

        $this->js('window.open('.json_encode((string) $resultado['data']['authorize_url']).', "_blank", "noopener")');
    }

    protected function limparTiktokCred(array $dados = []): void
    {
        $this->tiktokCred = $dados + ['app_key' => '', 'app_secret' => '', 'service_id' => ''];
        $this->tiktokSegredoVisivel = false;
        $this->tiktokEditandoCred = false;
        $this->tiktokProdutosInfo = [];

        if (method_exists($this, 'limparTiktokPub')) {
            $this->limparTiktokPub();
        }
    }

    public function salvarCredenciaisTiktok(): void
    {
        if (! $loja = $this->lojaTiktokAutorizada()) {
            return;
        }

        $resultado = app(LojaVirtualTiktokService::class)->salvarCredenciais(
            $loja,
            (string) ($this->tiktokCred['app_key'] ?? ''),
            (string) ($this->tiktokCred['app_secret'] ?? ''),
            (string) ($this->tiktokCred['service_id'] ?? ''),
        );

        if ($resultado['ok']) {
            $this->tiktokCred['app_secret'] = '';
            $this->tiktokSegredoVisivel = false;
            $this->tiktokEditandoCred = false;
        }

        $this->notificarTiktok($resultado);
    }

    public function conectarTiktok(): void
    {
        if (! $loja = $this->lojaTiktokAutorizada()) {
            return;
        }

        $resultado = app(LojaVirtualTiktokService::class)->conectar($loja);

        if (! $resultado['ok']) {
            $this->notificarTiktok($resultado);

            return;
        }

        $this->tiktokUrlRetorno = '';
        $this->notificarTiktok($resultado);

        $this->js('window.open('.json_encode((string) $resultado['data']['authorize_url']).', "_blank", "noopener")');
    }

    /** Leitura local e barata: só existe na tela enquanto a autorização está pendente. */
    public function pollTiktokPareamento(): void
    {
        if (! $loja = $this->lojaTiktokAutorizada(notificar: false)) {
            return;
        }

        $resultado = app(LojaVirtualTiktokService::class)->statusPendente($loja);

        if (! $resultado['ok']) {
            $this->notificarTiktok($resultado);

            return;
        }

        if (($resultado['data']['status'] ?? '') === LojaVirtualTiktok::STATUS_CONECTADA) {
            Notification::make()->title('TikTok Shop')->body('Conta TikTok Shop conectada.')->success()->send();
        }
    }

    /** Alternativa quando a Redirect URL não alcança o ERP: cola a URL de retorno da TikTok. */
    public function concluirTiktokPorUrl(): void
    {
        if (! $loja = $this->lojaTiktokAutorizada()) {
            return;
        }

        $resultado = app(LojaVirtualTiktokService::class)->concluirPorUrl($loja, $this->tiktokUrlRetorno);

        if ($resultado['ok']) {
            $this->tiktokUrlRetorno = '';
        }

        $this->notificarTiktok($resultado);
    }

    /** Último resultado do "Vincular por SKU" (texto + exemplos de SKUs da TikTok sem vínculo). */
    public array $tiktokProdutosInfo = [];

    /** Vincula pelo SKU os produtos da loja que ainda não têm vínculo com a TikTok. */
    public function vincularProdutosTiktok(): void
    {
        if (! $loja = $this->lojaTiktokAutorizada()) {
            return;
        }

        $resultado = app(LojaVirtualTiktokProdutosService::class)->vincularAutomatico($loja);

        $this->tiktokProdutosInfo = $resultado['ok'] ? [
            'texto' => $resultado['message'].' Na TikTok: '.($resultado['data']['tiktok_total'] ?? 0).' SKU(s), '.($resultado['data']['tiktok_sem_vinculo'] ?? 0).' sem vínculo.'
                .(! empty($resultado['data']['truncado']) ? ' (consulta limitada às primeiras páginas)' : ''),
            'exemplos' => (array) ($resultado['data']['tiktok_sem_vinculo_exemplos'] ?? []),
        ] : [];

        $this->notificarTiktok($resultado);
    }

    /** Vínculo manual: SKU do vendedor cadastrado na TikTok Shop. */
    public function vincularSkuTiktok(int $productId, string $sku): void
    {
        if (! $loja = $this->lojaTiktokAutorizada()) {
            return;
        }

        $this->notificarTiktok(app(LojaVirtualTiktokProdutosService::class)->vincularManual($loja, $productId, $sku));
    }

    public function desvincularSkuTiktok(int $productId): void
    {
        if (! $loja = $this->lojaTiktokAutorizada()) {
            return;
        }

        $this->notificarTiktok(app(LojaVirtualTiktokProdutosService::class)->desvincular($loja, $productId));
    }

    /** Envia preço e estoque (só o que mudou). Pelo botão, também retenta SKUs com erro recente. */
    public function sincronizarProdutosTiktok(): void
    {
        if (! $loja = $this->lojaTiktokAutorizada()) {
            return;
        }

        $this->notificarTiktok(app(LojaVirtualTiktokProdutosService::class)->sincronizar($loja, forcar: true));
    }

    /**
     * Vínculo de cada produto da loja com o SKU da TikTok (uma consulta curta, só para o grid).
     *
     * @return array<int, array{vinculado: bool, sku: string, erro: string, enviado_em: string|null, situacao: string, situacao_rotulo: string, situacao_erro: string}>
     */
    public function tiktokVinculos(): array
    {
        $loja = $this->formId ? $this->findLojaVirtualAcessivel((int) $this->formId) : null;

        if (! $loja) {
            return [];
        }

        // Situação da publicação (Não publicado / Em análise / Publicado / Erro): uma consulta curta.
        $situacoes = app(LojaVirtualTiktokPublicacaoService::class)->situacoes($loja);

        return LojaVirtualProduto::query()
            ->where('loja_virtual_id', (int) $this->formId)
            ->get(['product_id', 'externo_produto_id', 'externo_sku_id', 'externo_sku', 'sync_erro', 'sync_em'])
            ->mapWithKeys(fn (LojaVirtualProduto $l): array => [(int) $l->product_id => [
                'vinculado' => $l->estaVinculadoExterno(),
                'sku' => (string) $l->externo_sku,
                'erro' => (string) $l->sync_erro,
                'enviado_em' => $l->sync_em?->format('d/m/Y H:i'),
                'situacao' => $situacoes[(int) $l->product_id]['situacao'] ?? '',
                'situacao_rotulo' => $situacoes[(int) $l->product_id]['rotulo'] ?? '',
                'situacao_erro' => $situacoes[(int) $l->product_id]['erro'] ?? '',
            ]])
            ->all();
    }

    /** @return array{vinculados: int, total: int, com_erro: int, ultimo_envio: string|null} */
    public function tiktokProdutosResumo(): array
    {
        $loja = $this->formId ? $this->findLojaVirtualAcessivel((int) $this->formId) : null;

        return $loja
            ? app(LojaVirtualTiktokProdutosService::class)->resumo($loja)
            : ['vinculados' => 0, 'total' => 0, 'com_erro' => 0, 'ultimo_envio' => null];
    }

    public function testarTiktok(): void
    {
        if (! $loja = $this->lojaTiktokAutorizada()) {
            return;
        }

        $this->notificarTiktok(app(LojaVirtualTiktokService::class)->testar($loja));
    }

    public function desvincularTiktok(): void
    {
        if (! $loja = $this->lojaTiktokAutorizada()) {
            return;
        }

        $this->notificarTiktok(app(LojaVirtualTiktokService::class)->desvincular($loja));
    }

    public function selecionarLojaTiktok(string $shopId): void
    {
        if (! $loja = $this->lojaTiktokAutorizada()) {
            return;
        }

        $this->notificarTiktok(app(LojaVirtualTiktokService::class)->selecionarLoja($loja, trim($shopId)));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function tiktokResumo(): ?array
    {
        if (! $this->formId) {
            return null;
        }

        $loja = $this->findLojaVirtualAcessivel((int) $this->formId);

        if (! $loja || ! $loja->ehTiktokShop()) {
            return null;
        }

        $resumo = app(LojaVirtualTiktokService::class)->resumo($loja) ?? [
            'status' => LojaVirtualTiktok::STATUS_NAO_CONECTADA, 'conectada' => false, 'pendente' => false, 'credenciais' => false,
            'app_key' => '', 'service_id' => '', 'shops' => [], 'escopos_faltando' => [],
        ];

        $resumo['redirect_uri'] = url('/integracoes/tiktok/callback');

        return $resumo;
    }

    public function tiktokPodeConectar(): bool
    {
        return ErpAccess::currentCan('lojas_virtuais.tiktok') || ErpAccess::currentCan('lojas_virtuais.update');
    }

    /**
     * @param  array{ok: bool, message: string, data: array<string, mixed>}  $resultado
     */
    private function notificarTiktok(array $resultado): void
    {
        $notificacao = Notification::make()->title('TikTok Shop')->body($resultado['message']);
        $resultado['ok'] ? $notificacao->success() : $notificacao->warning();
        $notificacao->send();
    }

    protected function lojaTiktokAutorizada(bool $notificar = true): ?LojaVirtual
    {
        if (! $this->tiktokPodeConectar()) {
            if ($notificar) {
                Notification::make()->title('TikTok Shop')->body('Sem permissão para conectar a TikTok Shop.')->warning()->send();
            }

            return null;
        }

        $loja = $this->formId ? $this->findLojaVirtualAcessivel((int) $this->formId) : null;

        if (! $loja || ! $loja->ehTiktokShop()) {
            if ($notificar) {
                Notification::make()->title('TikTok Shop')->body('Salve a loja (plataforma TikTok Shop) antes de conectar.')->warning()->send();
            }

            return null;
        }

        return $loja;
    }
}

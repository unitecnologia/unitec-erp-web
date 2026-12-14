<?php

namespace App\Filament\Resources\LojaVirtualResource\Pages\Concerns;

use App\Models\LojaVirtual;
use App\Models\MeliHubPair;
use App\Support\Erp\ErpAccess;
use App\Support\MercadoLivre\LojaVirtualMeliService;
use Filament\Notifications\Notification;

/**
 * Configuração / Conectar / Testar / Desvincular Mercado Livre dentro do modal de Lojas Virtuais.
 * Toda ação relê a loja pelo escopo de empresas do usuário (nunca confia em formId vindo do navegador).
 * O Client Secret só trafega do navegador para o servidor ao salvar. O valor salvo só volta para a tela
 * quando um usuário autorizado clica no olho (alternarSegredoMeli) e é descarregado ao ocultar/salvar/fechar.
 */
trait ManagesLojaVirtualMercadoLivre
{
    /** @var array{is_hub: bool, app_url: string, hub_url: string, client_id: string, client_secret: string, redirect_uri: string} */
    public array $meliCfg = ['is_hub' => false, 'app_url' => '', 'hub_url' => '', 'client_id' => '', 'client_secret' => '', 'redirect_uri' => ''];

    public ?string $meliHubPairId = null;

    public string $meliHubPairStatus = '';

    /** Segredo salvo só é carregado na tela quando um usuário autorizado clica no olho. */
    public bool $meliSegredoVisivel = false;

    /** Olho do Client Secret: mostra (carregando o valor salvo) ou oculta (descarrega). */
    public function alternarSegredoMeli(): void
    {
        $loja = $this->lojaMeliAutorizada(notificar: false);

        if ($this->meliSegredoVisivel) {
            $atual = (string) ($this->meliCfg['client_secret'] ?? '');
            $salvo = $loja ? (string) ($loja->meli?->client_secret ?? '') : '';

            // Descarrega o valor salvo da tela; um valor novo digitado pelo usuário é mantido.
            if ($atual !== '' && ($salvo === '' || hash_equals($salvo, $atual))) {
                $this->meliCfg['client_secret'] = '';
            }

            $this->meliSegredoVisivel = false;

            return;
        }

        if (! $loja) {
            Notification::make()->title('Mercado Livre')->body('Sem permissão para visualizar o Client Secret.')->warning()->send();

            return;
        }

        if (blank($this->meliCfg['client_secret'] ?? '')) {
            $this->meliCfg['client_secret'] = (string) ($loja->meli?->client_secret ?? '');
        }

        $this->meliSegredoVisivel = true;
    }

    public function salvarConfigMeli(): void
    {
        if (! $loja = $this->lojaMeliAutorizada()) {
            return;
        }

        $resultado = app(LojaVirtualMeliService::class)->salvarConfig($loja, $this->meliCfg);

        if ($resultado['ok']) {
            $this->preencherMeliCfg($loja->fresh('meli'));
        }

        $this->notificarMeli($resultado);
    }

    public function conectarMeli(): void
    {
        if (! $loja = $this->lojaMeliAutorizada()) {
            return;
        }

        $servico = app(LojaVirtualMeliService::class);

        $config = $servico->salvarConfig($loja, $this->meliCfg);

        if (! $config['ok']) {
            $this->notificarMeli($config);

            return;
        }

        $this->meliCfg['client_secret'] = '';
        $this->meliSegredoVisivel = false;

        $resultado = $servico->iniciar($loja->fresh('meli'), (int) auth()->id());

        if (! $resultado['ok']) {
            $this->notificarMeli($resultado);

            return;
        }

        $this->preencherMeliCfg($loja->fresh('meli'));

        if (($resultado['data']['tipo'] ?? '') === 'redirect') {
            $this->redirect((string) $resultado['data']['url'], navigate: false);

            return;
        }

        $this->meliHubPairId = (string) $resultado['data']['uuid'];
        $this->meliHubPairStatus = MeliHubPair::STATUS_PENDING;

        $this->notificarMeli($resultado);
        $this->js('window.open('.json_encode((string) $resultado['data']['url']).', "_blank", "noopener")');
    }

    /** Só existe na tela enquanto o pareamento está pendente (wire:poll condicional no modal). */
    public function pollMeliPareamento(): void
    {
        if ($this->meliHubPairId === null || $this->meliHubPairId === ''
            || $this->meliHubPairStatus === MeliHubPair::STATUS_AUTHORIZED) {
            return;
        }

        if (! $loja = $this->lojaMeliAutorizada(notificar: false)) {
            return;
        }

        $resultado = app(LojaVirtualMeliService::class)->consultarPareamento($loja, $this->meliHubPairId);
        $status = (string) ($resultado['data']['status'] ?? '');
        $this->meliHubPairStatus = $status;

        if (! $resultado['ok']) {
            $this->meliHubPairId = null;
            $this->notificarMeli($resultado);

            return;
        }

        if ($status === MeliHubPair::STATUS_AUTHORIZED) {
            $this->meliHubPairId = null;
            $this->meliHubPairStatus = '';
            $this->form['ativo'] = true; // a conexão habilita a loja; evita o F2 regravar o valor antigo
            Notification::make()->title('Mercado Livre')->body('Conta conectada via hub Unitec.')->success()->send();
        }
    }

    public function testarMeli(): void
    {
        if (! $loja = $this->lojaMeliAutorizada()) {
            return;
        }

        $this->notificarMeli(app(LojaVirtualMeliService::class)->testar($loja));
    }

    public function desvincularMeli(): void
    {
        if (! $loja = $this->lojaMeliAutorizada()) {
            return;
        }

        $resultado = app(LojaVirtualMeliService::class)->desvincular($loja);

        if ($resultado['ok']) {
            $this->meliHubPairId = null;
            $this->meliHubPairStatus = '';
            $this->form['ativo'] = false;
        }

        $this->notificarMeli($resultado);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function meliResumo(): ?array
    {
        if (! $this->formId) {
            return null;
        }

        $loja = $this->findLojaVirtualAcessivel((int) $this->formId);

        if (! $loja || ! $loja->ehMercadoLivre()) {
            return null;
        }

        return app(LojaVirtualMeliService::class)->resumo($loja);
    }

    public function meliPodeConectar(): bool
    {
        return ErpAccess::currentCan('mercado_livre.config') || ErpAccess::currentCan('lojas_virtuais.update');
    }

    /** Carrega a configuração avançada no formulário (sem o Client Secret). */
    protected function preencherMeliCfg(?LojaVirtual $loja): void
    {
        $resumo = $loja && $loja->ehMercadoLivre() ? app(LojaVirtualMeliService::class)->resumo($loja) : null;

        $this->meliCfg = [
            'is_hub' => (bool) ($resumo['is_hub'] ?? false),
            'app_url' => (string) ($resumo['app_url'] ?? ''),
            'hub_url' => (string) ($resumo['hub_url'] ?? ''),
            'client_id' => (string) ($resumo['client_id'] ?? ''),
            'client_secret' => '',
            'redirect_uri' => (string) ($resumo['redirect_uri'] ?? ''),
        ];
        $this->meliHubPairId = null;
        $this->meliHubPairStatus = '';
        $this->meliSegredoVisivel = false;
    }

    /**
     * @param  array{ok: bool, message: string, data: array<string, mixed>}  $resultado
     */
    private function notificarMeli(array $resultado): void
    {
        $notificacao = Notification::make()->title('Mercado Livre')->body($resultado['message']);
        $resultado['ok'] ? $notificacao->success() : $notificacao->warning();
        $notificacao->send();
    }

    protected function lojaMeliAutorizada(bool $notificar = true): ?LojaVirtual
    {
        if (! $this->meliPodeConectar()) {
            if ($notificar) {
                Notification::make()->title('Mercado Livre')->body('Sem permissão para conectar conta Mercado Livre.')->warning()->send();
            }

            return null;
        }

        $loja = $this->formId ? $this->findLojaVirtualAcessivel((int) $this->formId) : null;

        if (! $loja || ! $loja->ehMercadoLivre()) {
            if ($notificar) {
                Notification::make()->title('Mercado Livre')->body('Salve a loja (plataforma Mercado Livre) antes de conectar.')->warning()->send();
            }

            return null;
        }

        return $loja;
    }

    /** Mostra, ao voltar do OAuth, o resultado e reabre a loja que acabou de conectar. */
    protected function notificarRetornoOAuthMeli(): void
    {
        if ($mensagem = session()->pull('meli_oauth_success')) {
            Notification::make()->title('Mercado Livre')->body((string) $mensagem)->success()->send();
        }

        if ($mensagem = session()->pull('meli_oauth_error')) {
            Notification::make()->title('Mercado Livre')->body((string) $mensagem)->warning()->send();
        }

        if ($lojaId = (int) session()->pull('meli_oauth_loja', 0)) {
            $this->openLojaVirtualForm($lojaId);
        }
    }
}

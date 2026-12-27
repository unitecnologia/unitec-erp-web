<?php

namespace App\Filament\Pages\Concerns;

use App\Filament\Pages\Dashboard;
use App\Filament\Resources\PersonResource;
use App\Filament\Resources\ProductResource;
use App\Models\CaixaConta;
use App\Models\Vendedor;
use App\Support\Erp\CloudflaredStatus;
use App\Support\Erp\ErpContext;
use App\Support\Erp\ErpMoney;
use App\Support\Erp\ErpScreen;
use App\Support\Erp\Pdv\PdvMesaService;
use App\Support\Erp\Pdv\PdvMesaSessao;
use App\Support\Erp\VendedorAtivoEmpresa;
use App\Support\Erp\VendedorEstoque;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;

trait ManagesPdvUi
{
    use ManagesBoletoPosDocumentoPrompt;
    use ManagesPdvAutorizacao;
    use ManagesPdvBloqueio;
    use ManagesPdvBuscaAvancada;
    use ManagesPdvBuscaPreco;
    use ManagesPdvCaixa;
    use ManagesPdvClienteLimite;
    use ManagesPdvClienteCredito;
    use ManagesPdvConfig;
    use ManagesPdvConsultaVenda;
    use ManagesPdvDesconto;
    use ManagesPdvGaveta;
    use ManagesPdvGrade;
    use ManagesPdvImportar;
    use ManagesPdvMenuFiscal;
    use ManagesPdvMesas;
    use ManagesPdvAcessoRapido;
    use ManagesPdvReceber;
    use ManagesPdvRemoverItens;
    use ManagesPdvSerial;
    use ManagesPdvStatusBarSelects;
    use ManagesPdvTabelaPreco;
    use ManagesPdvTerminalHabilitado;
    use ManagesPdvVenda {
        ManagesPdvVenda::afterBoletoPosDocumentoFluxo insteadof ManagesBoletoPosDocumentoPrompt;
        ManagesPdvVenda::resolverPdvFinalizarOperacaoBotoes insteadof ManagesPdvConfig;
        ManagesPdvVenda::resolverPdvFinalizarOperacaoUnica insteadof ManagesPdvConfig;
    }
    use ManagesPdvVendaEspera;
    use ManagesPdvVendedor;

    public bool $caixaAberto = false;

    public string $pdvSearch = '';

    /** Tipo de pesquisa exclusivo do campo de código: 'barras' | 'referencia' | 'interno'. Sempre inicia em 'barras'. */
    public string $pdvTipoCodigo = 'barras';

    /** Enviado pelo browser sem round-trip próprio (vai junto da próxima requisição). */
    public function updatedPdvTipoCodigo(string $value): void
    {
        $this->pdvTipoCodigo = \App\Support\Erp\Pdv\PdvCaixaRapidoBipService::normalizarTipoCodigo($value);
    }

    public function updatedPdvSearch(string $value): void
    {
        $upper = mb_strtoupper($value, 'UTF-8');

        if ($this->pdvSearch !== $upper) {
            $this->pdvSearch = $upper;
        }

        $this->refreshPdvSearchResults();
    }

    public ?string $activeModal = null;

    public bool $overlayPersonOpen = false;

    public bool $overlayProductOpen = false;

    public bool $overlayNfeOpen = false;

    public ?int $nfeOverlayPdvVendaId = null;

    /** @var array<string, string> */
    public array $sangriaForm = [
        'historico' => '',
        'valor' => '0,00',
        'tipo_conta' => '',
    ];

    /** @var array<string, string> */
    public array $suprimentoForm = [
        'historico' => 'SUPRIMENTO DE CAIXA',
        'valor' => '0,00',
        'tipo_conta' => '',
    ];

    public string $vendedor = '';

    public string $pdvAcessoNegadoTitle = '';

    /** @var list<string> */
    public array $pdvAcessoNegadoLines = [];

    public ?string $pdvAcessoNegadoHint = null;

    public bool $pdvAcessoNegadoVoltarDashboard = true;

    /**
     * @param  list<string>  $lines
     */
    public function openPdvAcessoNegado(
        string $title,
        array $lines,
        bool $voltarDashboard = true,
        ?string $hint = null,
    ): void {
        $this->pdvAcessoNegadoTitle = $title;
        $this->pdvAcessoNegadoLines = array_values($lines);
        $this->pdvAcessoNegadoHint = $hint;
        $this->pdvAcessoNegadoVoltarDashboard = $voltarDashboard;
        // Modal nativo do PDV (visível); substitui Options / qualquer outro modal.
        $this->activeModal = 'acesso_negado';
    }

    public function dismissPdvAcessoNegado(): void
    {
        $voltar = $this->pdvAcessoNegadoVoltarDashboard;

        $this->activeModal = null;
        $this->pdvAcessoNegadoTitle = '';
        $this->pdvAcessoNegadoLines = [];
        $this->pdvAcessoNegadoHint = null;
        $this->pdvAcessoNegadoVoltarDashboard = true;

        if ($voltar) {
            ErpScreen::set('Principal');
            $this->redirect(Dashboard::getUrl(), navigate: false);
        }
    }

    /**
     * @return list<string>
     */
    public function getTipoContaOptionsProperty(): array
    {
        return [
            'DINHEIRO',
            'CARTÃO CRÉDITO',
            'CARTÃO DÉBITO',
            'PIX',
            'CHEQUE',
        ];
    }

    /**
     * Formas permitidas na sangria com saldo disponível na sessão.
     *
     * @return array<string, string> value => label com saldo
     */
    public function getSangriaTipoContaOptionsProperty(): array
    {
        $sessao = $this->caixaSessaoAtual();

        if (! $sessao) {
            return [];
        }

        $options = [];

        foreach (['DINHEIRO', 'CHEQUE'] as $forma) {
            $saldo = $sessao->saldoPorForma($forma);

            if ($saldo <= 0) {
                continue;
            }

            $options[$forma] = $forma.' — R$ '.ErpMoney::formatBr($saldo);
        }

        return $options;
    }

    protected function prepareSangriaFormOnOpen(): void
    {
        $formas = $this->sangriaTipoContaOptions;

        if ($formas === []) {
            Notification::make()
                ->title('Sem saldo para sangria.')
                ->body('Não há saldo em DINHEIRO ou CHEQUE nesta sessão.')
                ->warning()
                ->send();
            $this->sangriaForm['tipo_conta'] = '';
        } else {
            $atual = (string) ($this->sangriaForm['tipo_conta'] ?? '');

            if ($atual === '' || ! isset($formas[$atual])) {
                $this->sangriaForm['tipo_conta'] = isset($formas['DINHEIRO'])
                    ? 'DINHEIRO'
                    : (string) array_key_first($formas);
            }
        }

        if ($this->sangriaForm['valor'] === '' || $this->sangriaForm['valor'] === null) {
            $this->sangriaForm['valor'] = '0,00';
        }
    }

    /** list = consulta no índice; create = cadastro rápido (+ Cadastrar Cliente). */
    public string $personOverlayMode = 'list';

    /** CPF/CNPJ (só dígitos) para preencher o cadastro aberto a partir do F7. */
    public ?string $personOverlayPrefillCpfCnpj = null;

    public function getPersonOverlayUrlProperty(): string
    {
        if ($this->personOverlayMode === 'create') {
            $url = PersonResource::getUrl('create') . '?tipo=clientes&orcamento=1&os_embed=1';
            $digits = preg_replace('/\D/', '', (string) ($this->personOverlayPrefillCpfCnpj ?? '')) ?? '';

            if (in_array(strlen($digits), [11, 14], true)) {
                $url .= '&cpf_cnpj=' . $digits;
            }

            return $url;
        }

        return PersonResource::getUrl('index') . '?pdv=1';
    }

    public function getNfeOverlayUrlProperty(): string
    {
        $pdvVendaId = (int) ($this->nfeOverlayPdvVendaId ?? 0);

        if ($pdvVendaId <= 0) {
            return '';
        }

        return \App\Support\Erp\Pdv\PdvNfeModelo55::urlOverlay($pdvVendaId);
    }

    public function abrirOverlayNfePdv(int $pdvVendaId): void
    {
        if ($pdvVendaId <= 0) {
            return;
        }

        $this->overlayPersonOpen = false;
        $this->overlayProductOpen = false;
        $this->nfeOverlayPdvVendaId = $pdvVendaId;
        $this->overlayNfeOpen = true;
        $this->dispatch('erp-pdv-overlay-opened', type: 'nfe');
    }

    public function closeNfeOverlay(): void
    {
        if (! $this->overlayNfeOpen) {
            return;
        }

        $pdvVendaId = (int) ($this->nfeOverlayPdvVendaId ?? 0);

        $this->overlayNfeOpen = false;
        $this->nfeOverlayPdvVendaId = null;
        $this->dispatch('erp-pdv-overlay-closed');

        if (method_exists($this, 'resolverRetornoNfePdv')) {
            $this->resolverRetornoNfePdv($pdvVendaId);

            return;
        }

        $this->dispatch('erp-pdv-focus-search');
        $this->dispatch('erp-pdv-caixa-opened');
    }

    public function openPessoasCadastro(): void
    {
        if (! $this->caixaAberto) {
            Notification::make()
                ->title('Caixa fechado.')
                ->body('Abra o caixa com F2 antes de continuar.')
                ->warning()
                ->send();

            return;
        }

        $this->personOverlayMode = 'create';
        $this->personOverlayPrefillCpfCnpj = null;
        $this->overlayProductOpen = false;
        $this->overlayPersonOpen = true;
        $this->dispatch('erp-pdv-overlay-opened', type: 'person');
    }

    public function applyOverlayPersonSaved(int $clienteId): void
    {
        $this->overlayPersonOpen = false;
        $this->personOverlayMode = 'list';
        $this->personOverlayPrefillCpfCnpj = null;
        $this->finalizarClienteDocumentoPendente = '';
        $this->dispatch('erp-pdv-overlay-closed');

        if ($clienteId <= 0 || ! method_exists($this, 'aplicarClienteFinalizarPorId')) {
            if (($this->activeModal ?? null) === 'finalizar') {
                $this->dispatch('erp-pdv-focus-finalizar-cliente');
            }

            return;
        }

        $this->aplicarClienteFinalizarPorId($clienteId);
    }

    public function getProductOverlayUrlProperty(): string
    {
        return ProductResource::getUrl('index') . '?pdv=1&campos=codigo_barras,descricao';
    }

    protected function loadPdvSessionState(): void
    {
        $this->loadVendedorFromSession();
        $this->loadPdvPriceTableFromSession();
        $this->loadPdvEstoqueFromSession();
        $this->loadCaixaFromDatabase();
    }

    /**
     * Atalhos da tela principal (F4/F5/F6, importar, cancelar cupom…) não
     * executam enquanto um modal ou overlay estiver na frente.
     */
    protected function pdvAtalhosTelaPrincipalBloqueados(): bool
    {
        if (($this->activeModal ?? null) !== null) {
            return true;
        }

        if ($this->overlayProductOpen ?? false) {
            return true;
        }

        if ($this->overlayPersonOpen ?? false) {
            return true;
        }

        if ($this->overlayNfeOpen ?? false) {
            return true;
        }

        if ($this->pdvConfirmCancelarVenda ?? false) {
            return true;
        }

        if ($this->fechamentoMoedasModalOpen ?? false) {
            return true;
        }

        return false;
    }

    public function openPdvModal(string $modal): void
    {
        if (in_array($modal, ['resumo', 'sangria', 'suprimento', 'finalizar', 'acesso_rapido'], true)) {
            if (! $this->caixaAberto) {
                Notification::make()
                    ->title('Caixa fechado.')
                    ->body('Abra o caixa com F2 antes de continuar.')
                    ->warning()
                    ->send();

                return;
            }
        }

        if ($modal === 'finalizar' && ! $this->cupomTemItens()) {
            Notification::make()
                ->title('Informe os produtos da venda.')
                ->warning()
                ->send();

            return;
        }

        if ($modal === 'sangria') {
            $this->prepareSangriaFormOnOpen();
        }

        // Acesso Rápido (F3): Livewire isolado — não remorpha o PDV.
        if ($modal === 'acesso_rapido') {
            $this->openAcessoRapidoModalIsolado();

            return;
        }

        $this->activeModal = $modal;

        // Sair: modal já está no DOM; skipRender evita remontar o PDV inteiro.
        if ($modal === 'sair') {
            $this->skipRender();
        }

        $this->dispatch('erp-pdv-modal-opened', modal: $modal);
    }

    public function closePdvModal(): void
    {
        if ($this->activeModal === 'acesso_rapido') {
            $this->pdvAcessoRapidoCodigoCampo = null;
            \App\Support\Erp\Pdv\PdvAcessoRapidoOpenGuard::rejectUntil();
            $this->js('window.__erpPdvArPendingOpen = false');
            $this->dispatch('erp-pdv-acesso-rapido-close')->to(\App\Livewire\Erp\PdvAcessoRapidoModal::class);
        }

        $wasSair = $this->activeModal === 'sair';
        $wasFinalizar = $this->activeModal === 'finalizar';
        $wasAcessoRapido = $this->activeModal === 'acesso_rapido';

        if ($this->fechamentoMoedasModalOpen ?? false) {
            $this->fechamentoMoedasModalOpen = false;
        }

        if ($this->activeModal === 'finalizar') {
            $this->finalizarConfirmSair = false;
            $this->cancelFinalizarImprimir();
            $this->finalizarAba = 'totais';
            $this->limparFinalizarAlerta();
            $this->finalizarSessaoId = '';
            $this->dispatch('erp-pdv-finalizar-fechado');
        }

        $this->activeModal = null;

        if ($wasSair) {
            $this->skipRender();
            $this->dispatch('erp-pdv-sair-closed');
            $this->dispatch('erp-pdv-focus-search');

            return;
        }

        if ($wasAcessoRapido) {
            $this->skipRender();
            $this->dispatch('erp-pdv-focus-search');

            return;
        }

        // Não rouba o foco se a confirmação Sim/Não de impressão vai abrir em seguida.
        if ($wasFinalizar
            && ! ($this->pdvConfirmImprimirPosVenda ?? false)
            && blank($this->pdvImprimirPosVendaId ?? null)
        ) {
            $this->dispatch('erp-pdv-focus-search');
        }
    }

    public function handlePdvEscape(): void
    {
        if ($this->fechamentoMoedasModalOpen ?? false) {
            $this->fecharContarMoedas();

            return;
        }

        if ($this->activeModal === 'acesso_negado') {
            $this->dismissPdvAcessoNegado();

            return;
        }

        if ($this->overlayProductOpen) {
            $this->closeProductOverlay();

            return;
        }

        if ($this->overlayPersonOpen) {
            $this->closePersonOverlay();

            return;
        }

        if ($this->overlayNfeOpen) {
            $this->dispatch('erp-pdv-nfe-request-close');

            return;
        }

        if ($this->pdvConfirmCancelarVenda) {
            $this->cancelCancelarCupom();

            return;
        }

        if ($this->pdvConfirmImprimirMovimentoCaixa ?? false) {
            $this->confirmImprimirMovimentoCaixa(false);

            return;
        }

        if ($this->pdvConfirmImprimirResumoCaixa ?? false) {
            $this->confirmImprimirResumoCaixa(false);

            return;
        }

        if ($this->activeModal !== null) {
            if ($this->activeModal === 'bloqueio' || $this->pdvBloqueado) {
                return;
            }

            if ($this->activeModal === 'acesso_negado') {
                $this->dismissPdvAcessoNegado();

                return;
            }

            if ($this->activeModal === 'excluir_item') {
                $this->cancelExcluirItemCupom();

                return;
            }

            if ($this->activeModal === 'status_vendedor') {
                $this->cancelStatusVendedor();

                return;
            }

            if ($this->activeModal === 'status_estoque') {
                $this->cancelStatusEstoque();

                return;
            }

            if ($this->activeModal === 'finalizar') {
                if ($this->finalizarConfirmImprimir) {
                    $this->cancelFinalizarImprimir();

                    return;
                }

                if ($this->finalizarConfirmSair) {
                    $this->cancelCloseFinalizar();

                    return;
                }

                if ($this->finalizarConfirmCadastrarCliente ?? false) {
                    $this->cancelarCadastrarClienteFinalizar();

                    return;
                }

                if ($this->finalizarClienteConsulta) {
                    $this->cancelFinalizarClienteConsulta();

                    return;
                }

                if ($this->finalizarCarneImpressaoAberta) {
                    $this->fecharCarneImpressao();

                    return;
                }

                if ($this->finalizarTabelaPrazoConsulta) {
                    $this->cancelFinalizarTabelaPrazoConsulta();

                    return;
                }

                if ($this->finalizarCartaoCanhotoAberta) {
                    $this->cancelFinalizarCartaoCanhoto();

                    return;
                }

                if ($this->finalizarPixQrAberta) {
                    $this->cancelFinalizarPixQrcode();

                    return;
                }

                $this->requestCloseFinalizar();

                return;
            }

            match ($this->activeModal) {
                'grade' => $this->cancelPdvGrade(),
                'serial' => $this->cancelPdvSerial(),
                'busca_avancada' => $this->cancelBuscaAvancada(),
                'busca_preco' => $this->cancelBuscaPreco(),
                'importar_menu' => $this->cancelImportarMenu(),
                'importar_pedido' => $this->cancelImportar(),
                'importar' => $this->cancelImportar(),
                'receber' => $this->cancelReceber(),
                'consulta_venda' => $this->cancelConsultaVenda(),
                'estorno_venda' => $this->cancelEstornoVenda(),
                'vendas_espera' => $this->cancelVendaEmEspera(),
                'suspender_venda' => $this->cancelSuspenderVenda(),
                'fiscal_aviso' => $this->sairPdvFiscalOverlay(),
                'tabela_preco' => $this->cancelTabelaPreco(),
                'vendedor_venda' => $this->cancelarVendedorDaVenda(),
                'remover_itens' => $this->cancelRemoverItens(),
                'autorizacao' => $this->cancelPdvAutorizacao(),
                'bloqueio' => $this->cancelUnlockPdv(),
                'acesso_rapido' => $this->fecharAcessoRapido(),
                'menu_fiscal_identificacao' => $this->closeMenuFiscalIdentificacao(),
                'menu_fiscal_exportacao_xml' => $this->closeMenuFiscalExportacaoXml(),
                'menu_fiscal_registros' => $this->closeMenuFiscalRegistros(),
                'menu_fiscal_dav' => $this->closeMenuFiscalDav(),
                'mesa_transferir' => $this->cancelTransferirMesa(),
                'mesa_parcial_confirmar' => $this->cancelarParcialMesa(),
                'mesa_reabrir' => $this->cancelReabrirMesa(),
                default => $this->closePdvModal(),
            };

            return;
        }

        // Fluxo normal (sem Caixa Rápido): Esc volta preço → qtd → código,
        // mesmo se o termo de busca já estiver vazio (não depende de pdvEmConsulta).
        if ($this->pdvLaunchStep === 'preco') {
            $this->pdvLaunchStep = 'qtd';
            $this->dispatch('erp-pdv-focus-launch', field: 'qtd');

            return;
        }

        if ($this->pdvLaunchStep === 'qtd') {
            $this->pdvLaunchStep = 'search';
            $this->dispatch('erp-pdv-focus-search');

            return;
        }

        if ($this->pdvEmConsulta) {
            $this->clearPdvSearch();

            return;
        }

        $this->openPdvModal('sair');
    }

    public function confirmSairPdv(): void
    {
        // Saída imediata: sem re-render do PDV. Com mesa, só libera reserva/sessão
        // (itens continuam na mesa); sem limparCupom (UI/hot-path desnecessários).
        $this->prepararSaidaRapidaDoPdv();

        ErpScreen::set('Principal');
        $this->skipRender();
        $this->redirect(Dashboard::getUrl(), navigate: false);
    }

    /**
     * Cleanup mínimo ao sair do PDV. Preserva venda de balcão em sessão;
     * com mesa aberta, libera a reserva e limpa o cupom local (itens ficam na mesa).
     */
    protected function prepararSaidaRapidaDoPdv(): void
    {
        $mesa = PdvMesaSessao::atual();

        if ($mesa === null) {
            return;
        }

        PdvMesaService::make()->liberar($mesa['id'], $mesa['token']);
        PdvMesaSessao::esquecer();
        session()->forget('erp.pdv.cupom');
        $this->forgetCupomIniciadoEm();
        $this->clearImportSession(true);
    }

    public function toggleCaixa(): void
    {
        if ($this->caixaAberto) {
            $this->resetFechamentoForm();
            $this->openPdvModal('fechar_caixa');

            return;
        }

        if (! $this->garantirOperadorDoUsuarioLogado()) {
            return;
        }

        $this->iniciarAberturaCaixaForm();
        $this->openPdvModal('abrir_caixa');
        $this->dispatch('erp-pdv-focus-abertura-senha');
    }

    public function openPersonOverlay(): void
    {
        if (! $this->caixaAberto) {
            Notification::make()
                ->title('Caixa fechado.')
                ->body('Abra o caixa com F2 antes de continuar.')
                ->warning()
                ->send();

            return;
        }

        $this->personOverlayMode = 'list';
        $this->overlayProductOpen = false;
        $this->overlayPersonOpen = true;
        $this->dispatch('erp-pdv-overlay-opened', type: 'person');
    }

    public function closePersonOverlay(): void
    {
        if (! $this->overlayPersonOpen) {
            return;
        }

        $this->overlayPersonOpen = false;
        $this->personOverlayMode = 'list';
        $this->personOverlayPrefillCpfCnpj = null;
        $this->dispatch('erp-pdv-overlay-closed');

        if (($this->activeModal ?? null) === 'finalizar') {
            $this->dispatch('erp-pdv-focus-finalizar-cliente');
        }
    }

    public function openProductOverlay(): void
    {
        if (! $this->caixaAberto) {
            Notification::make()
                ->title('Caixa fechado.')
                ->body('Abra o caixa com F2 antes de continuar.')
                ->warning()
                ->send();

            return;
        }

        $this->overlayPersonOpen = false;
        $this->overlayProductOpen = true;
        $this->dispatch('erp-pdv-overlay-opened', type: 'product');
    }

    public function closeProductOverlay(): void
    {
        if (! $this->overlayProductOpen) {
            return;
        }

        $this->overlayProductOpen = false;
        $this->dispatch('erp-pdv-overlay-closed');
    }

    public function modulePending(string $module): void
    {
        Notification::make()
            ->title($module)
            ->body('Em implementação.')
            ->info()
            ->send();
    }

    public function moduleStubTef(): void
    {
        Notification::make()
            ->title('TEF')
            ->body('Integração TEF disponível apenas no PDV desktop. Em implementação no web.')
            ->info()
            ->send();
    }

    /**
     * Logo da empresa ativa no espaço da foto (ocioso / produto sem foto).
     * Usa o memo do request já carregado pela barra inferior: sem consulta extra.
     */
    public function pdvLogoEmpresaUrl(): ?string
    {
        return ErpContext::currentEmpresa()?->logoUrl();
    }

    /**
     * Barra inferior do PDV: Empresa + Vendedor/Caixa/Estoque/Tabela + Usuário/Data/Hora.
     *
     * @return array<string, mixed>
     */
    public function getPdvStatusBarProperty(): array
    {
        $user = Auth::user();
        $empresaNome = trim((string) (ErpContext::currentEmpresa()?->nome ?? ''));
        $ctx = $this->caixaModalContexto;
        $caixa = trim((string) ($ctx['caixa'] ?? ''));

        if ($caixa === '' || $caixa === 'SEM CAIXA PDV VINCULADO') {
            $fallback = trim((string) ($user?->defaultCaixaContaNome(ErpContext::currentEmpresaId()) ?? ''));
            $caixa = $fallback !== '' ? mb_strtoupper($fallback, 'UTF-8') : CaixaConta::NOME_CAIXA_GERAL;
        }

        $vendedorLabel = trim($this->statusBarVendedorLabel());

        if ($vendedorLabel === '') {
            $vendedorId = (int) ($this->vendedorId ?? 0);
            $vendedorLabel = trim((string) ($this->vendedor ?? ''));

            if ($vendedorId > 0) {
                $vendedor = Vendedor::query()->with('rhFuncionario')->find($vendedorId);

                if ($vendedor) {
                    $vendedorLabel = VendedorAtivoEmpresa::rotulo($vendedor);
                }
            }
        }

        $estoqueLabel = trim((string) ($this->pdvEstoqueLabel ?? ''));

        if ($estoqueLabel === '') {
            $estoque = VendedorEstoque::fromVendedorId((int) ($this->vendedorId ?? 0) ?: null);
            $estoqueLabel = trim((string) ($estoque['label'] ?? ''));
        }

        return [
            'empresa' => $empresaNome !== ''
                ? mb_strtoupper($empresaNome, 'UTF-8')
                : '—',
            'caixa' => $caixa !== '' ? $caixa : '—',
            'conta' => $caixa !== '' ? $caixa : '—',
            'usuario' => $user?->name ?? 'USUARIO',
            'vendedor' => $vendedorLabel !== '' ? mb_strtoupper($vendedorLabel, 'UTF-8') : '—',
            'estoque' => $estoqueLabel !== '' ? mb_strtoupper($estoqueLabel, 'UTF-8') : '—',
            'tabela_preco' => $this->pdvTabelaPrecoLabel,
            'data_hora' => now()->format('d/m/Y H:i:s'),
            'vendedor_editavel' => $this->caixaAberto,
            'estoque_editavel' => $this->pdvPodeAlterarEstoque(),
            'tabela_editavel' => $this->pdvHabilitarTabelaPreco && $this->caixaAberto,
            'tunel' => \App\Support\Erp\ErpSystemConfig::acessoRemotoHabilitado()
                ? CloudflaredStatus::forUi()
                : null,
        ];
    }
}

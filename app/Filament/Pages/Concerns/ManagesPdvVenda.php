<?php

namespace App\Filament\Pages\Concerns;

use App\Livewire\Erp\PdvHotPath;
use App\Models\CartaoBandeira;
use App\Models\CartaoMaquininha;
use App\Models\CartaoTaxa;
use App\Models\Orcamento;
use App\Models\Nfe;
use App\Models\PdvVenda;
use App\Models\PdvVendaNfce;
use App\Models\PdvVendaItem;
use App\Models\PdvVendaPagamento;
use App\Models\Person;
use App\Models\Product;
use App\Models\ClienteCreditoMovimentacao;
use App\Models\VendasParametro;
use App\Support\Erp\Balanca\BalancaEtiquetaLayout;
use App\Support\Erp\ConsumidorFinalGuard;
use App\Support\Erp\DocumentoBrasileiroValidator;
use App\Support\Erp\EmpresaParametros;
use App\Support\Erp\ErpMoney;
use App\Support\Erp\PersonCpfCnpjUnicidade;
use App\Support\Erp\Pdv\FormaPagamentoDescontoAutomatico;
use App\Support\Erp\Nfe\NfeClienteCadastro;
use App\Support\Erp\Nfe\NfeVendaMercadoriaService;
use App\Support\Erp\Pdv\PdvFinalizarOperacao;
use App\Support\Erp\Pdv\PdvFinalizarPagamentosHelper;
use App\Support\Erp\Pdv\PdvNfeModelo55;
use App\Support\Erp\Pdv\PdvMesaSessao;
use App\Support\Erp\Pdv\PdvNotaClienteService;
use App\Support\Erp\Pdv\PdvProductSearchRanking;
use App\Support\Erp\Nfce\NfceImpressaoFiscal;
use App\Support\Erp\Pdv\PdvNfceFiscalMensagens;
use App\Support\Erp\Pdv\PdvVendaNfceService;
use App\Support\Erp\Pdv\TerminalResolver;
use App\Support\Erp\ProductExactLookupService;
use App\Support\Fiscal\NfceTerminalSequencia;
use Unitec\FiscalEngine\Exception\FiscalEngineException;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Livewire\Attributes\On;

trait ManagesPdvVenda
{
    use ManagesPdvFinalizarTotais;
    use ManagesPdvFinalizarTabelaPrazo;
    use ManagesPdvFinalizarCartaoCanhoto {
        recalcularTaxaCartaoCanhotoPos as protected recalcularTaxaCartaoCanhotoPosCompartilhado;
        abrirCartaoCanhoto as protected abrirCartaoCanhotoCompartilhado;
        aplicarConsultaTaxaCartaoCanhoto as aplicarConsultaTaxaCartaoCanhotoCompartilhado;
    }
    use ManagesPdvPixQrcode;
    use ManagesPdvSuperTef;

    /** @var array<string, string> */
    public array $cartaoMaquininhaOptions = [];

    /** @var array<string, string> */
    public array $cartaoBandeiraOptions = [];

    /** Recálculo aninhado do mesmo pedido (repasse gerando parcelas de novo). */
    protected bool $pdvCartaoPularRecalculoTaxa = false;

    /** Assinatura do último recálculo deste pedido, para não repetir a mesma leitura. */
    protected ?string $pdvCartaoTaxaRecalcAssinatura = null;

    /** @var array<string, bool> */
    protected array $pdvExisteTaxaMemo = [];

    /** Cronômetro do fechamento com NFC-e (só durante o request; não vai para o snapshot). */
    protected ?\App\Support\Fiscal\NfceTransmissaoTempos $pdvNfceTempos = null;

    protected string $pdvNfceTemposEtapaFinal = 'validacoes_pdv';

    /** @var array<string, int|string|bool|null> */
    protected array $pdvNfceTemposContexto = [];

    /** @var array<int, array<string, mixed>> */
    public array $cupomItens = [];

    /** @var array<int, array<string, mixed>> */
    public array $pdvSearchResults = [];

    public ?int $selectedCupomIndex = null;

    /** Índice do último item lançado (destaque visual na grade). */
    public ?int $lastLancadoCupomIndex = null;

    /** Painel Qtde/Preço/Subtotal só após clique manual no grid. */
    public bool $pdvMostrarDetalheItem = false;

    /** Flash breve do último lançamento (some sozinho). */
    public ?string $pdvFlashQtd = null;

    public ?string $pdvFlashPreco = null;

    public ?string $pdvFlashTotal = null;

    /** Resumo da última venda finalizada (painel direito até a próxima finalização). */
    public string $pdvUltimoVendaTotal = '0,00';

    public string $pdvUltimoRecebido = '0,00';

    public string $pdvUltimoTroco = '0,00';

    public ?int $selectedSearchIndex = null;

    public string $pdvLaunchStep = 'search';

    public string $pdvLaunchQtd = '1';

    public string $pdvLaunchPreco = '0,00';

    public ?int $pdvPendingLaunchProductId = null;

    /** Grade já escolhida quando o preço de venda aplicável é zero. */
    public ?int $pdvLaunchGradeId = null;

    public ?string $pdvLaunchGradeDescricao = null;

    /** Momento do Ãºltimo item lanÃ§ado (evita Enter vazio do leitor abrir fechamento). */
    public ?float $pdvItemAddedAt = null;

    /** @var array<string, string> */
    public array $finalizarForm = [
        'cliente' => 'CONSUMIDOR FINAL',
        'dividir_por' => '1',
        'cpf_nota' => '',
        'informacoes_adicionais' => '',
        'desconto_venda' => '0,00',
        'desconto_venda_pct' => '0,00',
        'acrescimo_venda' => '0,00',
        'acrescimo_venda_pct' => '0,00',
    ];

    public string $finalizarAba = 'totais';

    /** Identificador da abertura atual do F7; isola o estado JS e rejeita chamadas de fechamentos anteriores. */
    public string $finalizarSessaoId = '';

    /** @var \Illuminate\Contracts\Cache\Lock|null */
    protected $finalizarTravaPdv = null;

    public bool $finalizarConfirmSair = false;

    /** CPF/CNPJ válido não encontrado no F7: oferece abrir o cadastro. */
    public bool $finalizarConfirmCadastrarCliente = false;

    public string $finalizarClienteDocumentoPendente = '';

    public bool $pdvConfirmCancelarVenda = false;

    public bool $finalizarConfirmImprimir = false;

    public ?string $finalizarOperacaoPendente = null;

    public ?string $finalizarAlertaTitulo = null;

    public ?string $finalizarAlertaDetalhe = null;

    /** Após OK do alerta: cliente | pagamento */
    public ?string $finalizarAlertaFoco = null;

    public bool $pdvConfirmImprimirPosVenda = false;

    public ?int $pdvImprimirPosVendaId = null;

    /** Volta do overlay de NF-e sem transmitir: F7 reabre com os mesmos pagamentos. */
    public bool $nfe55PreservarFinalizar = false;

    /** @var array<int, array{forma: string, atalho: string, valor: string, tipo?: string}> */
    public array $finalizarPagamentos = [];

    public int $selectedPagamentoIndex = 0;

    public string $finalizarClienteSearch = 'CONSUMIDOR FINAL';

    public bool $finalizarClienteConsulta = false;

    public ?int $selectedFinalizarClienteIndex = null;

    /** @var array<int, array<string, mixed>> */
    public array $finalizarClienteResults = [];

    public ?int $finalizarClienteId = null;

    public ?string $pdvPreviewFotoUrl = null;

    public ?string $pdvPreviewProductName = null;

    protected string $finalizarClienteSnapshot = 'CONSUMIDOR FINAL';

    /**
     * @return array<int, array{forma: string, atalho: string, valor: string, tipo?: string, aparece_contas_receber?: bool, max_parcelas?: int, prazo_cartao?: int, intervalo_parcelas?: int, gerar_qrcode_pdv?: bool}>
     */
    protected function defaultFinalizarPagamentos(): array
    {
        $formas = \App\Models\FormaPagamento::query()
            ->where('ativo', true)
            ->where('aparece_venda', true)
            ->with(['tabelasPrazo' => static fn ($q) => $q->orderBy('ordem')->select(['id', 'forma_pagamento_id', 'dias', 'ordem'])])
            ->orderBy('codigo')
            ->get($this->colunasFormaPagamentoFinalizar());

        if ($formas->isEmpty()) {
            return $this->fallbackFinalizarPagamentos();
        }


        $superTefOk = $this->pdvConfig()->usaSuperTefDebito();
        $usados = [];
        $pagamentos = [];

        foreach ($formas as $forma) {
            $descricao = mb_strtoupper(trim((string) $forma->descricao), 'UTF-8');

            if ($descricao === '') {
                continue;
            }

            $usaSuperTef = (bool) ($forma->usa_super_tef ?? false);
            // Cliente / produção: forma SuperTEF some se o gate/terminal não estiver pronto.
            if ($usaSuperTef && ! $superTefOk) {
                continue;
            }

            $atalho = $this->resolveAtalhoForma((string) $forma->atalho, $descricao, $usados);

            $row = [
                'forma_pagamento_id' => (int) $forma->id,
                'forma' => $descricao,
                'atalho' => $atalho,
                'tipo' => (string) ($forma->tipo ?? ''),
                'tipo_movimento' => (string) ($forma->tipo_movimento ?? ''),
                'aparece_contas_receber' => (bool) $forma->aparece_contas_receber,
                'max_parcelas' => max(1, (int) ($forma->max_parcelas ?: 1)),
                'prazo_cartao' => max(0, (int) ($forma->prazo_cartao ?: 0)),
                'intervalo_parcelas' => max(0, (int) ($forma->intervalo_parcelas ?: 30)),
                'modo_prazo' => \App\Models\FormaPagamento::normalizeModoPrazo($forma->modo_prazo ?? null),
                'gerar_qrcode_pdv' => (bool) ($forma->gerar_qrcode_pdv ?? false),
                'usa_super_tef' => $usaSuperTef,
                'usa_pos' => (bool) ($forma->usa_pos ?? false),
                'considerar_a_vista' => (bool) ($forma->considerar_a_vista ?? false),
                'nfce' => (bool) ($forma->nfce ?? false),
                'taxa_cartao' => (float) ($forma->taxa_cartao ?? 0),
                'controle_taxas_cartao' => (bool) ($forma->controle_taxas_cartao ?? false),
                'repasse_taxa_cartao' => \App\Models\FormaPagamento::normalizeRepasseTaxaCartao($forma->repasse_taxa_cartao ?? null),
                'desconto_automatico' => (bool) ($forma->desconto_automatico ?? false),
                'desconto_automatico_percentual' => (float) ($forma->desconto_automatico_percentual ?? 0),
                'valor' => '0,00',
                'credito_cliente_linha' => (string) ($forma->tipo_movimento ?? '') === 'credito_cliente',
            ];

            // SuperTEF Crédito: modo/tabelas da forma alimentam o overlay de parcelas (canhoto).
            if ($usaSuperTef && PdvFinalizarPagamentosHelper::isFormaSuperTefCredito($row)) {
                $tabelas = [];
                foreach ($forma->tabelasPrazo ?? [] as $tab) {
                    $tabelas[] = [
                        'id' => (int) $tab->id,
                        'dias' => (string) $tab->dias,
                        'ordem' => (int) ($tab->ordem ?? 0),
                    ];
                }
                $row['tabelas_prazo'] = $tabelas;
                $row['supertef_parcelas'] = '1';
                $row['supertef_condicao'] = 'fin:1';
            }

            $pagamentos[] = $row;
        }

        return $pagamentos !== [] ? $pagamentos : $this->fallbackFinalizarPagamentos();
    }

    /**
     * Define um atalho único para a forma de pagamento (letra ou tecla F cadastrada).
     *
     * @param  array<int, string>  $usados
     */
    protected function resolveAtalhoForma(string $atalho, string $descricao, array &$usados): string
    {
        $cadastrado = \App\Support\Erp\FormaPagamentoAtalho::cadastradoUtilizavel($atalho, $usados);

        if ($cadastrado !== null) {
            $usados[] = $cadastrado;

            return $cadastrado;
        }

        // Fallback: letra da descrição / alfabeto (não grava no cadastro).
        $candidatos = preg_split('//u', $descricao, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $candidatos = array_merge($candidatos, str_split('ABCDEFGHIJKLMNOPQRSTUVWXYZ'));

        foreach ($candidatos as $letra) {
            $letra = mb_strtoupper($letra, 'UTF-8');

            if (preg_match('/^[A-Z]$/', $letra) && ! in_array($letra, $usados, true)) {
                $usados[] = $letra;

                return $letra;
            }
        }

        return '';
    }

    /**
     * Colunas do select de formas no F7 (cache de Schema::hasColumn por processo).
     *
     * @return list<string>
     */
    protected function colunasFormaPagamentoFinalizar(): array
    {
        static $colunas = null;

        if (is_array($colunas)) {
            return $colunas;
        }

        $base = [
            'id',
            'descricao',
            'atalho',
            'tipo',
            'tipo_movimento',
            'aparece_contas_receber',
            'max_parcelas',
            'prazo_cartao',
            'intervalo_parcelas',
            'modo_prazo',
            'gerar_qrcode_pdv',
            'usa_super_tef',
            'usa_pos',
            'considerar_a_vista',
            'nfce',
        ];

        foreach ([
            'taxa_cartao',
            'controle_taxas_cartao',
            'repasse_taxa_cartao',
            'desconto_automatico',
            'desconto_automatico_percentual',
        ] as $coluna) {
            if (\Illuminate\Support\Facades\Schema::hasColumn('formas_pagamento', $coluna)) {
                $base[] = $coluna;
            }
        }

        return $colunas = $base;
    }

    /**
     * Lista mÃ­nima usada caso o cadastro de formas de pagamento esteja vazio.
     *
     * @return array<int, array{forma: string, atalho: string, valor: string}>
     */
    protected function fallbackFinalizarPagamentos(): array
    {
        return [
            ['forma' => 'DINHEIRO', 'atalho' => 'A', 'valor' => '0,00'],
            ['forma' => 'PIX', 'atalho' => 'P', 'valor' => '0,00'],
            ['forma' => 'CARTÃO DÉBITO', 'atalho' => 'D', 'valor' => '0,00'],
            ['forma' => 'CARTÃO CRÉDITO', 'atalho' => 'C', 'valor' => '0,00'],
        ];
    }

    public function updatedFinalizarPagamentos(): void
    {
        // Troca/zeragem da finalizadora do cartão: tira só o Δ da taxa, sem remorph.
        $this->reconciliarRepasseCartaoSeFinalizadoraMudou();

        // Não limpar aviso de "informe o cliente": o sync do valor (máscara/debounce)
        // dispara este hook e apagava a mensagem assim que ela aparecia.
        if (($this->finalizarAlertaFoco ?? '') === 'cliente') {
            return;
        }

        $this->limparFinalizarAlerta();
        // Sem remorph: evita apagar digitação em outra finalizadora (pagamento misto / troco).
        $this->skipRender();
    }

    /**
     * Qtd digitada no canhoto POS passa a valer na hora (taxa, repasse e parcelas).
     * SuperTEF continua no F2. Não rouba o foco do campo.
     */
    public function updatedFinalizarCartaoParcelasQtd(mixed $value): void
    {
        if ($this->finalizarCartaoModoSuperTef || $this->finalizarCartaoRepasseEmSync || $this->finalizarCartaoGerandoParcelas) {
            return;
        }

        $this->finalizarCartaoGerandoParcelas = true;
        try {
            $this->montarParcelasCartaoCanhoto(false);
        } finally {
            $this->finalizarCartaoGerandoParcelas = false;
        }
    }

    /**
     * Repasse regenera parcelas sem jogar o foco no NSU (o operador pode estar na qtd).
     * A taxa deste pedido já foi lida; não consulta de novo só para redesenhar as parcelas.
     */
    protected function regenerarParcelasAposRepasseCartao(): void
    {
        $wasSyncing = $this->finalizarCartaoRepasseEmSync;
        $this->finalizarCartaoRepasseEmSync = true;
        $this->pdvCartaoPularRecalculoTaxa = true;
        try {
            $this->montarParcelasCartaoCanhoto(false);
        } finally {
            $this->pdvCartaoPularRecalculoTaxa = false;
            $this->finalizarCartaoRepasseEmSync = $wasSyncing;
        }
    }

    protected function abrirCartaoCanhoto(bool $superTef = false): bool
    {
        $resultado = $this->abrirCartaoCanhotoCompartilhado($superTef);

        if (! $superTef) {
            $this->cartaoMaquininhaOptions = CartaoMaquininha::optionsAtivas();
            $this->cartaoBandeiraOptions = CartaoBandeira::optionsAtivas();
        }

        return $resultado;
    }

    protected function recalcularTaxaCartaoCanhotoPos(): void
    {
        if ($this->pdvCartaoPularRecalculoTaxa) {
            return;
        }

        $assinatura = $this->pdvAssinaturaRecalculoTaxaCanhoto();
        if ($this->pdvCartaoTaxaRecalcAssinatura !== null && $this->pdvCartaoTaxaRecalcAssinatura === $assinatura) {
            return;
        }

        $this->recalcularTaxaCartaoCanhotoPosCompartilhado();
        $this->pdvCartaoTaxaRecalcAssinatura = $this->pdvAssinaturaRecalculoTaxaCanhoto();
    }

    protected function atualizarConsultarTaxasDisponivel(): void
    {
        $this->finalizarCartaoConsultarTaxasDisponivel = false;

        if ($this->finalizarCartaoModoSuperTef) {
            return;
        }

        $pagamento = $this->resolvePagamentoCartaoContasReceber();
        if ($pagamento === null || ! $this->canhotoPosMaquininhaBandeiraInformados()) {
            return;
        }

        if (! app(\App\Support\Erp\Pdv\CartaoTaxaCalculoService::class)->formaTemControleAtivo($pagamento)) {
            return;
        }

        $maxParcelas = (int) ($pagamento['max_parcelas'] ?? 0);
        $this->finalizarCartaoConsultarTaxasDisponivel = $this->pdvExisteTaxaCadastradaCanhoto(
            (int) ($pagamento['forma_pagamento_id'] ?? 0) ?: null,
            $this->finalizarCartaoMaquininha,
            $this->finalizarCartaoBandeira,
            $maxParcelas > 0 ? $maxParcelas : null,
        );
    }

    public function aplicarConsultaTaxaCartaoCanhoto(mixed $index = null): void
    {
        if ($index !== null && $index !== '') {
            $i = (int) $index;
            if (isset($this->finalizarCartaoConsultaTaxasRows[$i])) {
                $this->selectedFinalizarCartaoConsultaTaxaIndex = $i;
            }
        }

        $this->aplicarConsultaTaxaCartaoCanhotoCompartilhado();
    }

    protected function pdvAssinaturaRecalculoTaxaCanhoto(): string
    {
        $qtd = count($this->finalizarCartaoParcelasRows);
        if ($qtd <= 0) {
            $qtd = max(1, (int) preg_replace('/\D/', '', $this->finalizarCartaoParcelasQtd) ?: 1);
        }

        $base = $this->finalizarCartaoRepasseValorAplicado > 0
            ? (float) $this->finalizarCartaoRepasseBaseValor
            : (float) $this->finalizarCartaoTotalValor;
        $pagamento = $this->resolvePagamentoCartaoContasReceber();

        return implode('|', [
            $this->finalizarCartaoModoSuperTef ? '1' : '0',
            (string) $qtd,
            mb_strtoupper(trim($this->finalizarCartaoMaquininha), 'UTF-8'),
            mb_strtoupper(trim($this->finalizarCartaoBandeira), 'UTF-8'),
            number_format(round($base, 2), 2, '.', ''),
            $this->finalizarCartaoRepasseMarcado ? '1' : '0',
            number_format(round((float) $this->finalizarCartaoRepasseValorAplicado, 2), 2, '.', ''),
            number_format(round((float) $this->finalizarCartaoRepasseBaseValor, 2), 2, '.', ''),
            (string) (int) ($pagamento['forma_pagamento_id'] ?? 0),
        ]);
    }

    /**
     * Mesmo critério da listagem (forma, maquininha, bandeira e teto de parcelas), em um EXISTS.
     */
    protected function pdvExisteTaxaCadastradaCanhoto(?int $formaId, string $maquininha, string $bandeira, ?int $maxParcelas): bool
    {
        if ($formaId === null || $formaId <= 0) {
            return false;
        }

        $maq = mb_strtoupper(trim($maquininha), 'UTF-8');
        $band = mb_strtoupper(trim($bandeira), 'UTF-8');
        if ($maq === '' || $band === '') {
            return false;
        }

        $teto = $maxParcelas !== null && $maxParcelas > 0
            ? max(1, min(CartaoTaxa::QTD_PARCELAS_MAX, $maxParcelas))
            : CartaoTaxa::QTD_PARCELAS_MAX;
        $chave = $formaId.'|'.$maq.'|'.$band.'|'.$teto;

        if (array_key_exists($chave, $this->pdvExisteTaxaMemo)) {
            return $this->pdvExisteTaxaMemo[$chave];
        }

        if (! Schema::hasTable('cartao_taxas')) {
            return $this->pdvExisteTaxaMemo[$chave] = false;
        }

        $maqTable = (new CartaoMaquininha())->getTable();
        $bandTable = (new CartaoBandeira())->getTable();
        $taxaTable = (new CartaoTaxa())->getTable();
        $prefix = CartaoTaxa::query()->getConnection()->getTablePrefix();
        $maqFisica = $prefix.$maqTable;
        $bandFisica = $prefix.$bandTable;

        $existe = CartaoTaxa::query()
            ->where('forma_pagamento_id', $formaId)
            ->whereBetween('qtd_parcelas', [CartaoTaxa::QTD_PARCELAS_MIN, $teto])
            ->whereExists(function ($query) use ($maqTable, $taxaTable, $maqFisica, $maq): void {
                $query->selectRaw('1')
                    ->from($maqTable)
                    ->whereColumn($maqTable.'.id', $taxaTable.'.cartao_maquininha_id')
                    ->whereRaw('UPPER(TRIM('.$maqFisica.'.nome)) = ?', [$maq]);
            })
            ->whereExists(function ($query) use ($bandTable, $taxaTable, $bandFisica, $band): void {
                $query->selectRaw('1')
                    ->from($bandTable)
                    ->whereColumn($bandTable.'.id', $taxaTable.'.cartao_bandeira_id')
                    ->whereRaw('UPPER(TRIM('.$bandFisica.'.nome)) = ?', [$band]);
            })
            ->exists();

        return $this->pdvExisteTaxaMemo[$chave] = $existe;
    }

    public function fecharFinalizarAlerta(): void
    {
        $foco = $this->finalizarAlertaFoco ?: 'pagamento';
        $this->limparFinalizarAlerta();

        if ($foco === 'cliente') {
            $this->dispatch('erp-pdv-focus-finalizar-cliente');

            return;
        }

        $this->dispatch('erp-pdv-focus-finalizar-pagamento', index: $this->selectedPagamentoIndex ?? 0);
    }

    protected function limparFinalizarAlerta(): void
    {
        $this->finalizarAlertaTitulo = null;
        $this->finalizarAlertaDetalhe = null;
        $this->finalizarAlertaFoco = null;
    }

    protected function resetFinalizarForm(): void
    {
        $descontoImport = $this->importDescontoVenda();
        $acrescimoImport = $this->importAcrescimoVenda();
        $subtotal = $this->finalizarSubtotalValor();
        $descontoPct = ($subtotal > 0 && $descontoImport > 0)
            ? ErpMoney::formatBr(($descontoImport / $subtotal) * 100)
            : '0,00';
        $acrescimoPct = ($subtotal > 0 && $acrescimoImport > 0)
            ? ErpMoney::formatBr(($acrescimoImport / $subtotal) * 100)
            : '0,00';

        $this->finalizarForm = [
            'cliente' => 'CONSUMIDOR FINAL',
            'dividir_por' => '1',
            'cpf_nota' => '',
            'informacoes_adicionais' => '',
            'desconto_venda' => ErpMoney::formatBr($descontoImport),
            'desconto_venda_pct' => $descontoPct,
            'acrescimo_venda' => ErpMoney::formatBr($acrescimoImport),
            'acrescimo_venda_pct' => $acrescimoPct,
        ];
        $this->finalizarSessaoId = bin2hex(random_bytes(8));
        $this->finalizarAba = 'totais';
        $this->finalizarConfirmSair = false;
        $this->finalizarConfirmCadastrarCliente = false;
        $this->finalizarClienteDocumentoPendente = '';
        $this->pdvConfirmCancelarVenda = false;
        $this->cancelFinalizarImprimir();
        $this->limparFinalizarAlerta();
        $this->finalizarPagamentos = $this->defaultFinalizarPagamentos();
        $this->selectedPagamentoIndex = 0;
        $this->finalizarDescontoAutomaticoAtivo = false;
        $this->finalizarDescontoCabecalhoTravado = $descontoImport > 0.004;

        if ($this->pdvConfig()->pagamentoPadraoDinheiro()) {
            $idxDinheiro = FormaPagamentoDescontoAutomatico::indexDinheiro($this->finalizarPagamentos);
            if ($idxDinheiro !== null && isset($this->finalizarPagamentos[$idxDinheiro])) {
                $this->selectedPagamentoIndex = $idxDinheiro;
                $this->aplicarDescontoAutomaticoDaForma($idxDinheiro, false);
                $total = ErpMoney::formatBr($this->finalizarTotalVendaValor());
                $pagamentos = $this->finalizarPagamentos;
                $pagamentos[$idxDinheiro]['valor'] = $total;
                $this->finalizarPagamentos = $pagamentos;
                $this->syncDescontoFinalizarNoDom($idxDinheiro, $total);
            }
        }

        $clienteNome = session('erp.pdv.import_cliente_nome');
        $clienteId = session('erp.pdv.import_cliente_id');

        if (filled($clienteNome)) {
            $this->finalizarForm['cliente'] = (string) $clienteNome;
            $this->finalizarClienteSearch = (string) $clienteNome;
            $this->finalizarClienteId = filled($clienteId) ? (int) $clienteId : null;
            $this->finalizarClienteSnapshot = (string) $clienteNome;
            $this->sincronizarLinhaCreditoCliente();
        } else {
            $this->finalizarClienteSearch = 'CONSUMIDOR FINAL';
            $this->finalizarClienteId = null;
            $this->finalizarClienteSnapshot = 'CONSUMIDOR FINAL';
        }

        $this->finalizarClienteConsulta = false;
        $this->finalizarClienteResults = [];
        $this->selectedFinalizarClienteIndex = null;
        $this->resetFinalizarTabelaPrazo();
        $this->resetFinalizarCartaoCanhoto();
        $this->resetFinalizarPixQrcode();
        $this->resetFinalizarSuperTef();
        $this->sincronizarTabelaPrazoComCliente();
    }

    public function getFinalizarClienteEmConsultaProperty(): bool
    {
        return $this->finalizarClienteConsulta;
    }

    public function updatedFinalizarClienteSearch(string $value): void
    {
        $upper = mb_strtoupper($value, 'UTF-8');

        if ($this->finalizarClienteSearch !== $upper) {
            $this->finalizarClienteSearch = $upper;
        }

        if (! $this->finalizarClienteConsulta) {
            $this->finalizarClienteConsulta = true;
            $this->finalizarClienteSnapshot = $this->finalizarForm['cliente'];
        }

        $this->refreshFinalizarClienteResults();
    }

    public function openFinalizarClienteConsulta(): void
    {
        // Pesquisa flutuante (GET+DOM via erp-fin-cliente-lookup.js) — sem lista Livewire.
        $this->finalizarClienteConsulta = false;
        $this->finalizarClienteResults = [];
        $this->selectedFinalizarClienteIndex = null;
        $this->dispatch('erp-pdv-focus-finalizar-cliente');
    }

    /**
     * Seleção da sugestão flutuante no fechamento (mesmo lookup da Tela de Vendas).
     */
    public function selecionarClienteFinalizarPorId(int $clienteId): void
    {
        $this->aplicarClienteFinalizarPorId($clienteId);
    }

    public function refreshFinalizarClienteResults(): void
    {
        $term = trim($this->finalizarClienteSearch);
        $this->finalizarClienteResults = $this->queryClientesForPdv($term);
        $this->selectedFinalizarClienteIndex = $this->finalizarClienteResults === [] ? null : 0;
    }

    public function selectFinalizarClienteResult(int $index): void
    {
        if (! isset($this->finalizarClienteResults[$index])) {
            return;
        }

        $this->selectedFinalizarClienteIndex = $index;
    }

    public function moveFinalizarClienteSelection(int $delta): void
    {
        if (! $this->finalizarClienteConsulta || $this->finalizarClienteResults === []) {
            return;
        }

        $count = count($this->finalizarClienteResults);
        $index = ($this->selectedFinalizarClienteIndex ?? 0) + $delta;
        $index = max(0, min($count - 1, $index));
        $this->selectedFinalizarClienteIndex = $index;
    }

    public function confirmFinalizarCliente(): void
    {
        if (! $this->finalizarClienteConsulta) {
            return;
        }

        $index = $this->selectedFinalizarClienteIndex;

        if ($index !== null && isset($this->finalizarClienteResults[$index])) {
            $row = $this->finalizarClienteResults[$index];
            $this->finalizarForm['cliente'] = $row['nome'];
            $this->finalizarClienteId = $row['person_id'] ?? null;
            $this->syncCpfNotaFromClienteSelecionado($row);
        } else {
            $nome = trim($this->finalizarClienteSearch);

            $this->finalizarForm['cliente'] = $nome !== '' ? $nome : 'CONSUMIDOR FINAL';
            $this->finalizarClienteId = null;
        }

        $this->finalizarClienteSearch = $this->finalizarForm['cliente'];
        $this->finalizarClienteConsulta = false;
        $this->finalizarClienteResults = [];
        $this->selectedFinalizarClienteIndex = null;
        $this->sincronizarTabelaPrazoComCliente();
        $this->sincronizarLinhaCreditoCliente();
        $this->dispatch('erp-pdv-focus-finalizar-pagamento', index: 0);
    }

    /**
     * Após cadastro rápido (+ Cadastrar Cliente) no finalizar — preserva meios/valores.
     */
    public function aplicarClienteFinalizarPorId(int $clienteId): void
    {
        $person = Person::query()
            ->whereKey($clienteId)
            ->where('is_cliente', true)
            ->where('ativo', true)
            ->first();

        if (! $person) {
            Notification::make()->title('Cliente não encontrado.')->warning()->send();

            return;
        }

        $nome = mb_strtoupper(trim((string) ($person->nome_razao ?? '')), 'UTF-8');
        $this->finalizarForm['cliente'] = $nome !== '' ? $nome : 'CONSUMIDOR FINAL';
        $this->finalizarClienteId = (int) $person->id;
        $this->finalizarClienteSearch = $this->finalizarForm['cliente'];
        $this->finalizarClienteSnapshot = $this->finalizarForm['cliente'];
        $this->finalizarClienteConsulta = false;
        $this->finalizarClienteResults = [];
        $this->selectedFinalizarClienteIndex = null;
        $this->syncCpfNotaFromClienteSelecionado([
            'person_id' => (int) $person->id,
            'nome' => $nome,
            'cpf_cnpj' => (string) ($person->cpf_cnpj ?? ''),
            'pessoa_tipo' => (string) ($person->pessoa_tipo ?? ''),
        ]);
        $this->sincronizarTabelaPrazoComCliente();
        $this->sincronizarLinhaCreditoCliente();
        $this->dispatch('erp-pdv-fin-cliente-synced', value: $this->finalizarClienteSearch);
        $this->dispatch('erp-pdv-focus-finalizar-pagamento', index: 0);
    }

    /**
     * Enter no F7 com CPF/CNPJ: seleciona se existir; senão valida e oferece cadastro.
     */
    public function pesquisarClienteFinalizarPorDocumento(string $termo): void
    {
        if (($this->activeModal ?? null) !== 'finalizar') {
            return;
        }

        $digits = DocumentoBrasileiroValidator::digits($termo);

        if (! in_array(strlen($digits), [11, 14], true)) {
            $this->dispatch('erp-pdv-focus-finalizar-cliente');

            return;
        }

        $cliente = Person::query()
            ->where('cpf_cnpj_digits', $digits)
            ->where('is_cliente', true)
            ->where('ativo', true)
            ->first();

        if ($cliente) {
            $this->aplicarClienteFinalizarPorId((int) $cliente->id);

            return;
        }

        $this->finalizarClienteSearch = $digits;
        $this->dispatch('erp-pdv-fin-cliente-synced', value: $digits);

        $existente = app(PersonCpfCnpjUnicidade::class)->encontrar($digits);

        if ($existente) {
            Notification::make()
                ->title('Documento já cadastrado.')
                ->body('Este CPF/CNPJ já existe, mas não está disponível como cliente ativo.')
                ->warning()
                ->send();
            $this->dispatch('erp-pdv-focus-finalizar-cliente');

            return;
        }

        $invalido = DocumentoBrasileiroValidator::mensagemCpfCnpj($digits);

        if ($invalido !== null) {
            $this->finalizarAlertaTitulo = $invalido;
            $this->finalizarAlertaDetalhe = $digits;
            $this->finalizarAlertaFoco = 'cliente';

            return;
        }

        $this->finalizarClienteDocumentoPendente = $digits;
        $this->finalizarConfirmCadastrarCliente = true;
        $this->dispatch('erp-pdv-finalizar-cadastro-cliente-opened');
    }

    public function confirmarCadastrarClienteFinalizar(): void
    {
        if (! $this->finalizarConfirmCadastrarCliente) {
            return;
        }

        $digits = DocumentoBrasileiroValidator::digits($this->finalizarClienteDocumentoPendente);
        $this->finalizarConfirmCadastrarCliente = false;

        if (! in_array(strlen($digits), [11, 14], true) || ! method_exists($this, 'openPessoasCadastro')) {
            $this->finalizarClienteDocumentoPendente = '';
            $this->dispatch('erp-pdv-focus-finalizar-cliente');

            return;
        }

        $this->openPessoasCadastro();

        if (property_exists($this, 'personOverlayPrefillCpfCnpj')) {
            $this->personOverlayPrefillCpfCnpj = $digits;
        }
    }

    public function cancelarCadastrarClienteFinalizar(): void
    {
        if (! $this->finalizarConfirmCadastrarCliente) {
            return;
        }

        $this->finalizarConfirmCadastrarCliente = false;
        $this->finalizarClienteDocumentoPendente = '';
        $this->dispatch('erp-pdv-focus-finalizar-cliente');
    }

    public function cancelFinalizarClienteConsulta(): void
    {
        if (! $this->finalizarClienteConsulta) {
            return;
        }

        $this->finalizarForm['cliente'] = $this->finalizarClienteSnapshot;
        $this->finalizarClienteSearch = $this->finalizarClienteSnapshot;
        $this->finalizarClienteConsulta = false;
        $this->finalizarClienteResults = [];
        $this->selectedFinalizarClienteIndex = null;
        $this->dispatch('erp-pdv-focus-finalizar-cliente');
    }

    /**
     * Preenche o CPF na nota apenas para pessoa fÃ­sica. PJ/CNPJ nÃ£o pode ir para NFC-e (SC).
     *
     * @param  array<string, mixed>  $row
     */
    protected function syncCpfNotaFromClienteSelecionado(array $row): void
    {
        $pessoaTipo = (string) ($row['pessoa_tipo'] ?? Person::PESSOA_FISICA);
        $cpfCnpj = (string) ($row['cpf_cnpj'] ?? '');
        $clienteDigits = preg_replace('/\D/', '', $cpfCnpj) ?? '';
        $cpfNotaDigits = preg_replace('/\D/', '', $this->finalizarForm['cpf_nota'] ?? '') ?? '';
        $clienteEhPj = $pessoaTipo === Person::PESSOA_JURIDICA || strlen($clienteDigits) === 14;

        if ($clienteEhPj) {
            if (strlen($cpfNotaDigits) === 14) {
                $this->finalizarForm['cpf_nota'] = '';
            }

            return;
        }

        $cpfParaNota = PdvNotaClienteService::extrairCpfParaNota($cpfCnpj, $pessoaTipo);

        if ($cpfParaNota !== null && blank($this->finalizarForm['cpf_nota'])) {
            $this->finalizarForm['cpf_nota'] = $cpfParaNota;
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function queryClientesForPdv(string $term, int $limit = 100): array
    {
        $results = [];
        $consumidor = 'CONSUMIDOR FINAL';

        if ($term === '' || mb_stripos($consumidor, $term, 0, 'UTF-8') !== false) {
            $results[] = [
                'person_id' => null,
                'nome' => $consumidor,
                'cpf_cnpj' => '',
                'pessoa_tipo' => Person::PESSOA_FISICA,
            ];
        }

        if ($term === '') {
            $people = Person::query()
                ->where('ativo', true)
                ->where('is_cliente', true)
                ->orderBy('nome_razao')
                ->limit($limit)
                ->get();
        } else {
            $like = '%' . $term . '%';

            $people = Person::query()
                ->where('ativo', true)
                ->where('is_cliente', true)
                ->where(function ($query) use ($like): void {
                    $query->where('nome_razao', 'like', $like)
                        ->orWhere('apelido_fantasia', 'like', $like)
                        ->orWhere('cpf_cnpj', 'like', $like);
                })
                ->orderBy('nome_razao')
                ->limit($limit)
                ->get();
        }

        foreach ($people as $person) {
            $results[] = [
                'person_id' => $person->id,
                'nome' => mb_strtoupper($person->nome_razao, 'UTF-8'),
                'cpf_cnpj' => $person->cpf_cnpj ?? '',
                'pessoa_tipo' => $person->pessoa_tipo ?: Person::PESSOA_FISICA,
            ];
        }

        return $results;
    }

    public function selectPagamentoRow(int $index): void
    {
        if (! isset($this->finalizarPagamentos[$index])) {
            return;
        }

        $this->selectedPagamentoIndex = $index;
        // Só seleção: sem remorph — evita apagar valor digitado (troco / parcial) no meio da edição.
        $this->skipRender();
    }

    public function movePagamentoSelection(int $delta): void
    {
        $count = count($this->finalizarPagamentos);

        if ($count === 0) {
            return;
        }

        $index = $this->selectedPagamentoIndex + $delta;
        $index = max(0, min($count - 1, $index));
        $this->selectedPagamentoIndex = $index;
        $this->dispatch('erp-pdv-focus-finalizar-pagamento', index: $index);
    }

    /**
     * @param  int|null  $transferirDe  Finalizadora que o browser identificou como única e preenchida
     *                                  automaticamente (sem digitação); null = comportamento normal.
     */
    public function selectPagamentoByAtalho(string $atalho, ?int $transferirDe = null, ?string $sessao = null): void
    {
        // Tecla/clique de um F7 já fechado não mexe nos pagamentos do fechamento atual.
        if ($sessao !== null && ! $this->finalizarSessaoValida($sessao)) {
            $this->skipRender();

            return;
        }

        // Enquanto busca cliente (F2), teclas do nome não podem virar atalho (ex.: D = Dinheiro).
        if ($this->finalizarClienteConsulta) {
            return;
        }

        $atalho = strtoupper(trim($atalho));

        foreach ($this->finalizarPagamentos as $index => $pagamento) {
            if (strtoupper($pagamento['atalho']) === $atalho) {
                if ($transferirDe !== null) {
                    $this->transferirPagamentoAutomaticoSePermitido($transferirDe, (int) $index);
                }

                $this->aplicarValorRestanteNaFormaPagamento($index);

                return;
            }
        }
    }

    /**
     * Troca de forma com uma tecla: zera a única finalizadora automática para a nova receber o total.
     * Pagamento manual, misto, crédito do cliente ou transação PIX/TEF/canhoto iniciada: não mexe.
     */
    protected function transferirPagamentoAutomaticoSePermitido(int $de, int $para): void
    {
        if ($de === $para
            || ! isset($this->finalizarPagamentos[$de], $this->finalizarPagamentos[$para])
            || $this->isLinhaCreditoCliente($this->finalizarPagamentos[$para])
            || $this->isLinhaCreditoCliente($this->finalizarPagamentos[$de])
            || $this->finalizarTransacaoPagamentoIniciada()
        ) {
            return;
        }

        foreach ($this->finalizarPagamentos as $i => $pagamento) {
            $temValor = ErpMoney::parseBr($pagamento['valor'] ?? '0') > 0.009;
            if ($temValor !== ((int) $i === $de)) {
                return;
            }
        }

        $pagamentos = $this->finalizarPagamentos;
        $pagamentos[$de]['valor'] = ErpMoney::formatBr(0);
        $this->finalizarPagamentos = $pagamentos;

        // Taxa repassada do cartão de origem sai junto (total volta à base antes de ir para a nova forma).
        if (method_exists($this, 'reconciliarRepasseCartaoSeFinalizadoraMudou')) {
            $this->reconciliarRepasseCartaoSeFinalizadoraMudou();
        }

        $sessaoJs = json_encode($this->finalizarSessaoId, JSON_UNESCAPED_UNICODE);
        $this->js('window.erpPdvZerarPagamentoAuto && window.erpPdvZerarPagamentoAuto('.$de.', '.$sessaoJs.');');
    }

    protected function finalizarTransacaoPagamentoIniciada(): bool
    {
        return $this->finalizarPixCobrancaId !== null
            || $this->finalizarPixQrConfirmado
            || $this->finalizarPixQrAberta
            || $this->finalizarPixQrGerando
            || $this->finalizarSuperTefIntencaoId !== null
            || $this->finalizarSuperTefConfirmado
            || $this->finalizarSuperTefEnviando
            || $this->finalizarSuperTefAguardandoConclusao
            || $this->finalizarSuperTefAberta
            || $this->finalizarSuperTefFromImport
            || $this->finalizarSuperTefResolverAberta
            || $this->finalizarCartaoCanhotoConfirmado
            || $this->finalizarCartaoCanhotoAberta;
    }

    protected function aplicarValorRestanteNaFormaPagamento(int $index): void
    {
        if (! isset($this->finalizarPagamentos[$index])) {
            return;
        }

        if (
            ! empty($this->finalizarPagamentos[$index]['credito_cliente_linha'])
            || ClienteCreditoMovimentacao::isFormaPdv((string) ($this->finalizarPagamentos[$index]['forma'] ?? ''))
        ) {
            $this->aplicarCreditoClienteNaLinha($index);

            return;
        }

        $outros = 0.0;
        $outrosComValor = 0;

        foreach ($this->finalizarPagamentos as $i => $pagamento) {
            if ($i === $index) {
                continue;
            }

            $valorOutro = ErpMoney::parseBr($pagamento['valor'] ?? '0');
            $outros += $valorOutro;

            if ($valorOutro > 0.009) {
                $outrosComValor++;
            }
        }

        // Integral (só esta forma): aplica/substitui % automático. Misto: remove automático.
        // Sync DOM só depois, junto com o valor líquido (evita troco indevido).
        if ($outrosComValor > 0) {
            $this->limparDescontoAutomaticoFinalizarSeAtivo(false);
        } else {
            $this->aplicarDescontoAutomaticoDaForma($index, false);
        }

        $restante = max(0, round($this->finalizarTotalVendaValor() - $outros, 2));
        $valorFormatado = ErpMoney::formatBr($restante);
        $pagamentos = $this->finalizarPagamentos;
        $pagamentos[$index]['valor'] = $valorFormatado;

        if (PdvFinalizarPagamentosHelper::isFormaAPrazoPagamento($pagamentos[$index])) {
            $pagamentos = PdvFinalizarPagamentosHelper::aplicarFormaPrazoExclusiva(
                $pagamentos,
                $index,
                $this->finalizarTotalVendaValor(),
            );
        }

        $this->finalizarPagamentos = $pagamentos;
        $this->selectedPagamentoIndex = $index;
        $valorFinal = $pagamentos[$index]['valor'] ?? $valorFormatado;
        $this->syncDescontoFinalizarNoDom($index, $valorFinal);
        $this->dispatch('erp-pdv-focus-finalizar-pagamento', index: $index, valor: $valorFinal);

        if (PdvFinalizarPagamentosHelper::precisaParcelasCarne($pagamentos[$index])) {
            $this->finalizarTabelaPrazoDias = null;
            $this->ensureTabelaPrazoCrediario();

            return;
        }

        if (PdvFinalizarPagamentosHelper::isFormaSuperTefCredito($pagamentos[$index])) {
            $this->finalizarCartaoCanhotoConfirmado = false;
            $this->finalizarCartaoParcelasRows = [];
            if (ErpMoney::parseBr($pagamentos[$index]['valor'] ?? '0') > 0) {
                $this->ensureSuperTefCreditoParcelas();
            }

            return;
        }

        if (PdvFinalizarPagamentosHelper::precisaCanhotoPosManual($pagamentos[$index])) {
            $this->finalizarCartaoCanhotoConfirmado = false;
            $this->finalizarCartaoParcelasRows = [];
            $this->ensureCartaoCanhoto();

            return;
        }

        if (PdvFinalizarPagamentosHelper::isFormaPixGerarQrcodePdv($pagamentos[$index])) {
            $this->finalizarPixQrConfirmado = false;
        }
    }

    public function handlePdvFinalizarValorEnter(?string $valorDigitado = null): void
    {
        $index = $this->selectedPagamentoIndex;

        if ($valorDigitado !== null && isset($this->finalizarPagamentos[$index])) {
            $pagamentos = $this->finalizarPagamentos;
            $pagamentos[$index]['valor'] = ErpMoney::formatBr(ErpMoney::parseBr($valorDigitado));
            $this->finalizarPagamentos = $pagamentos;
        }

        $pagamento = $this->finalizarPagamentos[$index] ?? [];
        $valor = ErpMoney::parseBr($pagamento['valor'] ?? '0');
        $this->aplicarDescontoAutomaticoNaDigitacaoFinalizadora($index, $valor);

        $pagamento = $this->finalizarPagamentos[$index] ?? [];
        $valor = ErpMoney::parseBr($pagamento['valor'] ?? '0');

        if ($valor > 0 && PdvFinalizarPagamentosHelper::precisaParcelasCarne($pagamento)) {
            $this->finalizarTabelaPrazoDias = null;

            if (! $this->ensureTabelaPrazoCrediario()) {
                return;
            }
        }

        if ($valor > 0 && PdvFinalizarPagamentosHelper::isFormaSuperTefCredito($pagamento)) {
            $this->finalizarCartaoCanhotoConfirmado = false;

            if (! $this->ensureSuperTefCreditoParcelas()) {
                return;
            }
        }

        if ($valor > 0 && PdvFinalizarPagamentosHelper::precisaCanhotoPosManual($pagamento)) {
            $this->finalizarCartaoCanhotoConfirmado = false;

            if (! $this->ensureCartaoCanhoto()) {
                return;
            }
        }

        if ($valor > 0 && PdvFinalizarPagamentosHelper::isFormaTef($pagamento)) {
            $count = count($this->finalizarPagamentos);

            if ($this->selectedPagamentoIndex < $count - 1) {
                $this->movePagamentoSelection(1);
            }

            return;
        }

        if ($this->finalizarValorRestanteValor() <= 0) {
            $this->dispatch('erp-pdv-focus-finalizar-ok');

            return;
        }

        $count = count($this->finalizarPagamentos);

        if ($this->selectedPagamentoIndex < $count - 1) {
            $this->movePagamentoSelection(1);
        }
    }

    public function finalizarTotalPagoValor(): float
    {
        return round(collect($this->finalizarPagamentos)->sum(
            fn (array $pagamento): float => ErpMoney::parseBr($pagamento['valor'] ?? '0')
        ), 2);
    }

    public function finalizarValorRestanteValor(): float
    {
        return max(0, round($this->finalizarTotalVendaValor() - $this->finalizarTotalPagoValor(), 2));
    }

    public function finalizarTrocoValor(): float
    {
        return max(0, round($this->finalizarTotalPagoValor() - $this->finalizarTotalVendaValor(), 2));
    }

    protected function resolveFormaPagamentoPrincipal(): string
    {
        $maior = 0.0;
        $forma = 'DINHEIRO';

        foreach ($this->finalizarPagamentos as $pagamento) {
            $valor = ErpMoney::parseBr($pagamento['valor'] ?? '0');

            if ($valor > $maior) {
                $maior = $valor;
                $forma = $pagamento['forma'];
            }
        }

        $comValor = collect($this->finalizarPagamentos)
            ->filter(fn (array $pagamento): bool => ErpMoney::parseBr($pagamento['valor'] ?? '0') > 0)
            ->count();

        return $comValor > 1 ? 'MISTO' : $forma;
    }

    protected function validaPagamentosFinalizar(): ?string
    {
        foreach ($this->finalizarPagamentos as $pagamento) {
            $valor = ErpMoney::parseBr($pagamento['valor'] ?? '0');

            if ($valor <= 0) {
                continue;
            }

            // Cartão → Contas a Receber usa CONSUMIDOR FINAL quando não houver cliente.
            if (PdvFinalizarPagamentosHelper::isFormaCartaoContasReceber($pagamento)) {
                continue;
            }

            if (PdvFinalizarPagamentosHelper::isFormaAPrazoPagamento($pagamento) && ! $this->finalizarClienteId) {
                return 'Informe o cliente para pagamento ' . ($pagamento['forma'] ?? 'a prazo') . '.';
            }
        }

        return $this->validaCreditoClienteFinalizar();
    }

    public function getFinalizarTotalAPagarProperty(): string
    {
        return ErpMoney::formatBr($this->finalizarTotalVendaValor());
    }

    public function getFinalizarValorPorPessoaProperty(): string
    {
        $divisor = max(1, (int) ErpMoney::parseBr($this->finalizarForm['dividir_por'] ?? '1', 0));

        return ErpMoney::formatBr(round($this->finalizarTotalVendaValor() / $divisor, 2));
    }

    public function getFinalizarValorRestanteProperty(): string
    {
        return ErpMoney::formatBr($this->finalizarValorRestanteValor());
    }

    public function getFinalizarTrocoProperty(): string
    {
        return ErpMoney::formatBr($this->finalizarTrocoValor());
    }

    protected function loadCupomFromSession(): void
    {
        $stored = session('erp.pdv.cupom', []);

        $this->cupomItens = is_array($stored) ? $stored : [];
        $this->selectedCupomIndex = null;
        $this->lastLancadoCupomIndex = null;
        $this->pdvMostrarDetalheItem = false;
        $this->syncPdvPreviewFotoFromCupomSelection();
        $this->loadPdvUltimoResumoVendaFromSession();
    }

    /**
     * Hot path (bip/código) grava o cupom só na session; o PdvPage pode ficar stale.
     * Alinha $cupomItens antes de incluir/alterar/persistir no page (pesquisa, desconto, etc.).
     */
    protected function syncCupomFromHotPathSession(): void
    {
        if (! ($this->pdvHotPathEnabled ?? false)) {
            return;
        }

        $stored = session('erp.pdv.cupom', []);
        $this->cupomItens = is_array($stored) ? $stored : [];
    }

    protected function loadPdvUltimoResumoVendaFromSession(): void
    {
        $stored = session('erp.pdv.ultimo_venda_resumo');

        if (is_array($stored)) {
            $this->pdvUltimoVendaTotal = $this->formatPdvUltimoResumoValor($stored['venda'] ?? null);
            $this->pdvUltimoRecebido = $this->formatPdvUltimoResumoValor($stored['recebido'] ?? null);
            $this->pdvUltimoTroco = $this->formatPdvUltimoResumoValor($stored['troco'] ?? null);

            return;
        }

        $trocoLegado = session('erp.pdv.ultimo_troco', '0,00');
        $this->pdvUltimoVendaTotal = '0,00';
        $this->pdvUltimoRecebido = '0,00';
        $this->pdvUltimoTroco = $this->formatPdvUltimoResumoValor($trocoLegado);
    }

    protected function formatPdvUltimoResumoValor(mixed $valor): string
    {
        return is_string($valor) && $valor !== '' ? $valor : '0,00';
    }

    protected function persistirPdvUltimoResumoVenda(float $totalVenda, float $recebido, float $troco): void
    {
        $this->pdvUltimoVendaTotal = ErpMoney::formatBr($totalVenda);
        $this->pdvUltimoRecebido = ErpMoney::formatBr($recebido);
        $this->pdvUltimoTroco = ErpMoney::formatBr($troco);

        session([
            'erp.pdv.ultimo_venda_resumo' => [
                'venda' => $this->pdvUltimoVendaTotal,
                'recebido' => $this->pdvUltimoRecebido,
                'troco' => $this->pdvUltimoTroco,
            ],
        ]);
        session()->forget('erp.pdv.ultimo_troco');
    }

    protected function persistCupomToSession(): void
    {
        if ($this->descartarAlteracaoMesaAguardando()) {
            return;
        }

        session(['erp.pdv.cupom' => $this->cupomItens]);
        $this->sincronizarMesaComCupom();
    }

    /**
     * Com mesa aberta, apenas solta a mesa desta estação: os itens gravados nela permanecem.
     *
     * @param  bool  $liberarImportacao  false ao suspender em espera (documento importado segue reservado).
     */
    protected function limparCupom(bool $liberarImportacao = true): void
    {
        // Sem espera ativa (F6 já descartou / F7 já encerrou) isto é no-op; demais limpezas devolvem à lista.
        $this->devolverEsperaAtivaSeAbandonada();
        $this->desvincularMesaAtual();
        $this->cupomItens = [];
        $this->selectedCupomIndex = null;
        $this->lastLancadoCupomIndex = null;
        $this->pdvMostrarDetalheItem = false;
        $this->pdvFlashQtd = null;
        $this->pdvFlashPreco = null;
        $this->pdvFlashTotal = null;
        $this->clearPdvSearch();
        $this->pdvPreviewFotoUrl = null;
        $this->pdvPreviewProductName = null;
        session()->forget('erp.pdv.cupom');
        $this->forgetCupomIniciadoEm();
        $this->sincronizarVendedorDaVendaAposLimparCupom();
        $this->clearImportSession($liberarImportacao);
        // Novo cupom sempre em VAREJO (suspender já gravou a tabela da venda no snapshot).
        $this->resetPdvPriceTableToVarejo();

        if ($this->pdvHotPathEnabled ?? false) {
            $this->dispatch('erp-pdv-hot-reload-cupom')->to(PdvHotPath::class);
        }
    }

    protected function marcarCupomIniciadoSeNecessario(): void
    {
        if (session()->has('erp.pdv.cupom_iniciado_em')) {
            return;
        }

        session(['erp.pdv.cupom_iniciado_em' => now()->toIso8601String()]);
    }

    protected function forgetCupomIniciadoEm(): void
    {
        session()->forget('erp.pdv.cupom_iniciado_em');
    }

    protected function resolveCupomIniciadoEm(): \Illuminate\Support\Carbon
    {
        $raw = session('erp.pdv.cupom_iniciado_em');

        if (is_string($raw) && $raw !== '') {
            try {
                return \Illuminate\Support\Carbon::parse($raw);
            } catch (\Throwable) {
                // fallback below
            }
        }

        return now();
    }

    /**
     * @param  list<array<string, mixed>|mixed>  $itens
     */
    protected function registrarItensCanceladosCupom(array $itens): void
    {
        $itens = array_values(array_filter($itens, static fn ($row): bool => is_array($row) && $row !== []));

        if ($itens === [] || ! $this->caixaSessaoId) {
            return;
        }

        $sessao = $this->caixaSessaoAtual();

        if (! $sessao || $sessao->fechado_em !== null) {
            return;
        }

        (new \App\Support\Erp\Pdv\PdvCaixaCancelamentoLog())->registrarItens($sessao, $itens);
    }

    public function clearPdvSearch(): void
    {
        $this->pdvSearch = '';
        $this->pdvSearchResults = [];
        $this->selectedSearchIndex = null;
        $this->pdvEscolhaAmbiguaPendente = false;
        $this->resetLaunchFlow();
        $this->syncPdvPreviewFotoFromCupomSelection();
    }

    public ?string $produtoNaoEncontradoCodigo = null;

    public int $produtoNaoEncontradoCount = 0;

    /** Match exato ambíguo (mesmo nível de prioridade) — não lança automaticamente. */
    public bool $pdvExactLookupAmbiguous = false;

    /** Lista de candidatos de um código ambíguo aguardando o operador escolher (setas + Enter, clique duplo). */
    public bool $pdvEscolhaAmbiguaPendente = false;

    /**
     * Novo código digitado/bipado: seleção, lista e produto pendente da pesquisa anterior não podem ser lançados.
     */
    protected function descartarSelecaoPesquisaAnterior(): void
    {
        $this->pdvSearchResults = [];
        $this->selectedSearchIndex = null;
        $this->pdvPendingLaunchProductId = null;
        $this->pdvEscolhaAmbiguaPendente = false;
    }

    protected function sinalizarProdutoNaoEncontrado(?string $codigo): void
    {
        $codigo = trim((string) $codigo);
        $this->produtoNaoEncontradoCodigo = $codigo !== '' ? mb_strtoupper($codigo, 'UTF-8') : '—';
        $this->produtoNaoEncontradoCount++;

        // Aviso central permanente + bip de erro (nÃ£o bloqueia o scan).
        $this->dispatch('erp-pdv-erro-beep');
        $this->dispatch('erp-pdv-focus-search');
    }

    public function fecharProdutoNaoEncontrado(): void
    {
        $this->produtoNaoEncontradoCodigo = null;
        $this->produtoNaoEncontradoCount = 0;
        $this->dispatch('erp-pdv-focus-search');
    }

    protected function resetLaunchFlow(): void
    {
        $this->pdvLaunchStep = 'search';
        $this->pdvPendingLaunchProductId = null;
        $this->pdvLaunchGradeId = null;
        $this->pdvLaunchGradeDescricao = null;
        $this->pdvLaunchTabelaNivel = null;
        $this->pdvLaunchPriceTableId = null;

        if ($this->pdvCaixaRapido) {
            $this->pdvLaunchQtd = '0';
            $this->pdvLaunchPreco = '0,00';

            return;
        }

        $this->pdvLaunchQtd = '1';
        $this->pdvLaunchPreco = '0,00';
    }

    protected function syncLaunchFieldsFromSelection(): void
    {
        if ($this->pdvCaixaRapido) {
            return;
        }

        if ($this->pdvLaunchStep === 'preco') {
            return;
        }

        if ($this->selectedSearchResult === null) {
            return;
        }

        $productId = $this->selectedSearchResult['product_id'] ?? null;
        $quantidade = ErpMoney::parseBr($this->pdvLaunchQtd, 3);

        if ($quantidade <= 0) {
            $this->pdvLaunchQtd = '1';
            $quantidade = 1;
        }

        $preco = (float) ($this->selectedSearchResult['preco'] ?? 0);

        if ($productId) {
            $product = Product::query()->find($productId);

            if ($product) {
                if ($this->pdvLaunchTabelaNivel) {
                    $preco = app(\App\Support\Erp\ProductTabelaPrecoService::class)
                        ->resolvePrecoNivel($product, (string) $this->pdvLaunchTabelaNivel, $quantidade);
                } else {
                    $preco = $this->pdvPriceService()->resolvePrecoVenda($product, $quantidade);
                }
            }
        }

        $this->pdvLaunchPreco = ErpMoney::formatBr($preco);
    }

    protected function findProductForLaunch(): ?Product
    {
        $parsed = $this->parsePdvSearchTerm($this->pdvSearch);
        $term = $parsed['term'];

        // Qtde/Preço: o produto já foi escolhido (bip único, lista ou Acesso Rápido); não reconsultar pelo texto.
        if ($this->pdvPendingLaunchProductId && in_array($this->pdvLaunchStep, ['qtd', 'preco'], true)) {
            $pendente = Product::query()->find($this->pdvPendingLaunchProductId);

            if ($pendente) {
                return $pendente;
            }
        }

        // Acesso Rápido / balança / clique: pending id vale mesmo com Código vazio.
        if ($term === '') {
            if ($this->pdvPendingLaunchProductId) {
                return Product::query()->find($this->pdvPendingLaunchProductId);
            }

            return null;
        }

        $product = $this->findExactProductForPdv($term);

        // Código ambíguo: nunca cair na seleção/primeira linha; o operador escolhe na lista.
        if ($this->pdvExactLookupAmbiguous) {
            return null;
        }

        // Preferir o id da seleção (clique/setas) antes do índice da lista:
        // Enter sincroniza pdvSearch e pode reordenar/refresh a grade.
        if (! $product && $this->pdvPendingLaunchProductId) {
            $product = Product::query()->find($this->pdvPendingLaunchProductId);
        }

        if (! $product && $this->selectedSearchIndex !== null) {
            $productId = $this->pdvSearchResults[$this->selectedSearchIndex]['product_id'] ?? null;
            $product = filled($productId) ? Product::query()->find($productId) : null;
        }

        return $product;
    }

    protected function applyLaunchFieldsFromSearchTerm(): void
    {
        if ($this->pdvLaunchStep === 'preco') {
            return;
        }

        $parsed = $this->parsePdvSearchTerm($this->pdvSearch);
        $term = $parsed['term'];

        if ($term === '') {
            return;
        }

        if ($parsed['quantidade'] !== null) {
            $this->pdvLaunchQtd = ErpMoney::formatBr($parsed['quantidade'], 3);
        }

        $product = $this->findProductForLaunch();

        if (! $product || ! $this->isNumericPdvTerm($term) || ! $this->pdvConfig()->buscaBalancaBarras()) {
            return;
        }

        $scale = $this->pdvScaleService()->parse($product, $term);

        if ($scale !== null) {
            $this->pdvLaunchQtd = ErpMoney::formatBr($scale['quantidade'], 3);
            $this->pdvLaunchPreco = ErpMoney::formatBr($scale['preco']);

            return;
        }

        $qtd = ErpMoney::parseBr($this->pdvLaunchQtd, 3);
        $preco = $this->pdvPriceService()->resolvePrecoVenda($product, max(1, $qtd));
        $this->pdvLaunchPreco = ErpMoney::formatBr($preco);
    }

    protected function resolveProductForLaunch(): ?Product
    {
        $this->applyLaunchFieldsFromSearchTerm();

        return $this->findProductForLaunch();
    }

    protected function ensureSelectedSearchIndexForProduct(Product $product): void
    {
        if ($this->selectedSearchIndex !== null) {
            $selectedId = $this->pdvSearchResults[$this->selectedSearchIndex]['product_id'] ?? null;

            if ((int) $selectedId === (int) $product->id) {
                return;
            }
        }

        foreach ($this->pdvSearchResults as $index => $row) {
            if ((int) ($row['product_id'] ?? 0) === (int) $product->id) {
                $this->selectedSearchIndex = $index;

                return;
            }
        }
    }

    protected function beginPdvLaunchPriceConfirmation(Product $product): void
    {
        $this->pdvPendingLaunchProductId = $product->id;
        $quantidade = $this->parsePdvLaunchQtd();

        if ($quantidade <= 0) {
            $quantidade = 1.0;
            $this->pdvLaunchQtd = ErpMoney::formatBr(1, 3);
        }

        $preco = ErpMoney::parseBr($this->pdvLaunchPreco, 2);
        $resolvido = $this->pdvPriceService()->resolvePrecoVenda($product, $quantidade);

        if ($resolvido <= 0) {
            $this->pdvLaunchPreco = '0,00';
        } elseif ($preco <= 0) {
            $this->pdvLaunchPreco = ErpMoney::formatBr($resolvido);
        }

        // Produto com preço variável: pede quantidade primeiro, depois preço.
        // No Caixa Rápido o step padrão era 'preco', pulando a qtd.
        if ($this->pdvCaixaRapido && $this->pdvLaunchStep !== 'qtd') {
            $this->pdvLaunchStep = 'qtd';
            $this->dispatch('erp-pdv-focus-launch', field: 'qtd');

            return;
        }

        $this->pdvLaunchStep = 'preco';
        $this->dispatch('erp-pdv-focus-launch', field: 'preco');
    }

    public function getPdvShowLaunchFieldsProperty(): bool
    {
        if (in_array($this->pdvLaunchStep, ['qtd', 'preco'], true)) {
            return true;
        }

        return $this->pdvEmConsulta && $this->pdvSearchResults !== [];
    }

    /**
     * Enter na Qtde pode ir ao Preço no navegador, sem esperar o servidor:
     * só quando a quantidade digitada não muda o preço (sem atacado, Tab. Preço ou "qtd*código").
     */
    public function getPdvLaunchQtdFocoLocalProperty(): bool
    {
        if (
            $this->pdvLaunchStep !== 'qtd'
            || ! $this->pdvPendingLaunchProductId
            || filled($this->pdvLaunchTabelaNivel)
            || str_contains($this->pdvSearch, '*')
        ) {
            return false;
        }

        $product = Product::query()
            ->select(['id', 'qtd_atacado', 'usa_tab_preco'])
            ->find($this->pdvPendingLaunchProductId);

        return $product !== null
            && (float) ($product->qtd_atacado ?? 0) <= 0
            && ! ($product->usa_tab_preco ?? false);
    }

    public function refreshPdvSearchResults(): void
    {
        $parsed = $this->parsePdvSearchTerm($this->pdvSearch);
        $term = $parsed['term'];
        $this->pdvEscolhaAmbiguaPendente = false;

        if ($term === '') {
            $this->pdvSearchResults = [];
            $this->selectedSearchIndex = null;
            if ($this->pdvLaunchStep === 'search') {
                $this->pdvPendingLaunchProductId = null;
            }
            $this->syncPdvPreviewFotoFromCupomSelection();

            return;
        }

        // Prefixo "=": só referência exata (lista restrita). Numérico puro não abre pesquisa ampla.
        $referenciaExclusiva = $this->extractPdvReferenciaPrefix($term);

        if ($referenciaExclusiva !== null) {
            $this->aplicarResultadosPesquisaReferenciaExata($referenciaExclusiva);

            return;
        }

        if ($this->isNumericPdvTerm($term)) {
            $this->pdvSearchResults = [];
            $this->selectedSearchIndex = null;
            if ($this->pdvLaunchStep === 'search') {
                $this->pdvPendingLaunchProductId = null;
            }

            return;
        }

        $previousProductId = 0;
        if ($this->selectedSearchIndex !== null) {
            $previousProductId = (int) ($this->pdvSearchResults[$this->selectedSearchIndex]['product_id'] ?? 0);
        }
        if ($previousProductId <= 0 && $this->pdvPendingLaunchProductId) {
            $previousProductId = (int) $this->pdvPendingLaunchProductId;
        }

        $this->pdvSearchResults = $this->queryProductsForPdv($term);
        $this->selectedSearchIndex = null;

        if ($previousProductId > 0) {
            foreach ($this->pdvSearchResults as $index => $row) {
                if ((int) ($row['product_id'] ?? 0) === $previousProductId) {
                    $this->selectedSearchIndex = $index;
                    break;
                }
            }
        }

        if ($this->selectedSearchIndex === null) {
            $this->selectedSearchIndex = $this->pdvSearchResults === [] ? null : 0;
        }

        if ($this->selectedSearchIndex !== null) {
            $this->pdvPendingLaunchProductId = (int) ($this->pdvSearchResults[$this->selectedSearchIndex]['product_id'] ?? 0) ?: null;
        } else {
            $this->pdvPendingLaunchProductId = null;
        }

        $this->pdvLaunchStep = 'search';

        if ($parsed['quantidade'] !== null) {
            $this->pdvLaunchQtd = ErpMoney::formatBr($parsed['quantidade'], 3);
        }

        $this->syncLaunchFieldsFromSelection();
        $this->syncPdvPreviewFotoFromSearchSelection();
    }

    public function getPdvEmConsultaProperty(): bool
    {
        return trim($this->pdvSearch) !== '';
    }

    public function selectSearchResult(int $index): void
    {
        if (! isset($this->pdvSearchResults[$index])) {
            return;
        }

        $this->selectedSearchIndex = $index;
        $this->pdvPendingLaunchProductId = (int) ($this->pdvSearchResults[$index]['product_id'] ?? 0) ?: null;
        $this->pdvLaunchStep = 'search';
        $this->syncLaunchFieldsFromSelection();
        $this->syncPdvPreviewFotoFromSearchSelection();
    }

    public function moveSearchSelection(int $delta): void
    {
        if (! $this->pdvEmConsulta || $this->pdvSearchResults === []) {
            return;
        }

        $count = count($this->pdvSearchResults);
        $index = ($this->selectedSearchIndex ?? 0) + $delta;
        $index = max(0, min($count - 1, $index));
        $this->selectedSearchIndex = $index;
        $this->pdvPendingLaunchProductId = (int) ($this->pdvSearchResults[$index]['product_id'] ?? 0) ?: null;
        $this->pdvLaunchStep = 'search';
        $this->syncLaunchFieldsFromSelection();
        $this->syncPdvPreviewFotoFromSearchSelection();
    }

    /**
     * Sync leve do índice após setas no JS (highlight já pintado no cliente).
     * Sem Product::find / resolvePreco — preço só no clique ou no Enter/lançamento.
     */
    public function setSearchSelectionIndex(int $index): void
    {
        if (! isset($this->pdvSearchResults[$index])) {
            $this->skipRender();

            return;
        }

        $row = $this->pdvSearchResults[$index];
        $this->selectedSearchIndex = $index;
        $this->pdvPendingLaunchProductId = (int) ($row['product_id'] ?? 0) ?: null;
        $this->pdvLaunchStep = 'search';

        $descricao = trim((string) ($row['descricao'] ?? ''));
        $this->pdvPreviewProductName = $descricao !== '' ? $descricao : null;

        $fotoUrl = trim((string) ($row['foto_url'] ?? ''));
        $this->pdvPreviewFotoUrl = $fotoUrl !== '' ? $fotoUrl : null;

        $this->skipRender();
    }

    public function cupomTemItens(): bool
    {
        if ($this->cupomItens !== []) {
            return true;
        }

        // Hot path grava só na session; pai recarrega sob demanda.
        if ($this->pdvHotPathEnabled ?? false) {
            $stored = session('erp.pdv.cupom', []);

            return is_array($stored) && $stored !== [];
        }

        return false;
    }

    public function selectCupomItem(int $index): void
    {
        if ($this->pdvHotPathEnabled ?? false) {
            $this->loadCupomFromSession();
        }

        if (! isset($this->cupomItens[$index])) {
            return;
        }

        $this->selectedCupomIndex = $index;
        $this->pdvMostrarDetalheItem = true;
        $this->syncPdvPreviewFotoFromCupomSelection();
    }

    public function requestExcluirCupomItem(int $index): void
    {
        if ($this->pdvHotPathEnabled ?? false) {
            $this->loadCupomFromSession();
        }

        if (! isset($this->cupomItens[$index])) {
            return;
        }

        $this->selectedCupomIndex = $index;
        $this->pdvMostrarDetalheItem = true;
        $this->syncPdvPreviewFotoFromCupomSelection();
        $this->deletarItemCupom();
    }

    public function moveCupomSelection(int $delta): void
    {
        if ($this->pdvEmConsulta || $this->cupomItens === [] || ! $this->pdvMostrarDetalheItem || $this->selectedCupomIndex === null) {
            return;
        }

        $count = count($this->cupomItens);
        $index = $this->selectedCupomIndex + $delta;
        $index = max(0, min($count - 1, $index));
        $this->selectedCupomIndex = $index;
        $this->pdvMostrarDetalheItem = true;
        $this->syncPdvPreviewFotoFromCupomSelection();
    }

    public function deletarItemCupom(): void
    {
        if (! $this->caixaAberto) {
            Notification::make()
                ->title('Caixa fechado.')
                ->warning()
                ->send();

            return;
        }

        if ($this->pdvEmConsulta) {
            return;
        }

        if ($this->mesaBloqueiaAlteracao()) {
            return;
        }

        // Delete / lixeira: sem item selecionado, não exclui nada.
        if (! $this->pdvMostrarDetalheItem
            || $this->selectedCupomIndex === null
            || ! isset($this->cupomItens[$this->selectedCupomIndex])) {
            return;
        }

        if (! $this->requirePdvAutorizacao('excluir_item')) {
            return;
        }

        $this->openPdvModal('excluir_item');
    }

    public function confirmExcluirItemCupom(): void
    {
        if ($this->mesaBloqueiaAlteracao()) {
            $this->closePdvModal();
            $this->dispatch('erp-pdv-focus-search');

            return;
        }

        if ($this->selectedCupomIndex === null || ! isset($this->cupomItens[$this->selectedCupomIndex])) {
            $this->closePdvModal();
            $this->dispatch('erp-pdv-focus-search');

            return;
        }

        $index = $this->selectedCupomIndex;
        $item = $this->cupomItens[$index];
        $this->registrarItensCanceladosCupom([is_array($item) ? $item : []]);

        unset($this->cupomItens[$index]);
        $this->cupomItens = array_values($this->cupomItens);

        $count = count($this->cupomItens);
        if ($count === 0) {
            $this->selectedCupomIndex = null;
            $this->lastLancadoCupomIndex = null;
            $this->pdvMostrarDetalheItem = false;
        } else {
            // Preferir a próxima (agora no mesmo índice); senão a anterior.
            $this->selectedCupomIndex = $index < $count ? $index : $count - 1;
            $this->pdvMostrarDetalheItem = true;
            if ($this->lastLancadoCupomIndex !== null) {
                if ($this->lastLancadoCupomIndex === $index) {
                    $this->lastLancadoCupomIndex = $this->selectedCupomIndex;
                } elseif ($this->lastLancadoCupomIndex > $index) {
                    $this->lastLancadoCupomIndex--;
                }
            }
        }

        $this->persistCupomToSession();
        if ($this->pdvHotPathEnabled ?? false) {
            $this->dispatch(
                'erp-pdv-hot-reload-cupom',
                ultimoIndex: $this->lastLancadoCupomIndex,
            )->to(PdvHotPath::class);
        }
        $this->dispatch('erp-pdv-hot-set-selection', index: $this->selectedCupomIndex)->to(PdvHotPath::class);
        $this->closePdvModal();
        $this->clearPdvAutorizacao();
        $this->syncPdvPreviewFotoFromCupomSelection();
        $this->dispatch('erp-pdv-item-added');
        $this->dispatch('erp-pdv-focus-search');
    }

    public function cancelExcluirItemCupom(): void
    {
        $this->closePdvModal();
        $this->dispatch('erp-pdv-focus-search');
    }

    public function handlePdvSearchEnter(?string $codigo = null, ?string $tipoCodigo = null): void
    {
        if (! $this->pdvTerminalPermiteNovaVenda()) {
            return;
        }

        if (is_string($tipoCodigo)) {
            $this->pdvTipoCodigo = \App\Support\Erp\Pdv\PdvCaixaRapidoBipService::normalizarTipoCodigo($tipoCodigo);
        }

        if (is_string($codigo)) {
            $novoTermo = mb_strtoupper(trim($codigo), 'UTF-8');

            // Enter vazio com a lista de um código ambíguo: lança só a linha marcada pelo operador (nunca abre o fechamento).
            if ($novoTermo === '' && $this->pdvEscolhaAmbiguaPendente) {
                if (
                    $this->caixaAberto
                    && $this->selectedSearchIndex !== null
                    && isset($this->pdvSearchResults[$this->selectedSearchIndex])
                ) {
                    $this->pdvEscolhaAmbiguaPendente = false;
                    $this->beginLaunchFromSearch((int) $this->selectedSearchIndex);
                } else {
                    $this->dispatch('erp-pdv-focus-search');
                }

                return;
            }

            if ($novoTermo !== '' && $this->pdvLaunchStep === 'search' && $this->termoPdvEhCodigo($novoTermo)) {
                $this->descartarSelecaoPesquisaAnterior();
            }

            $this->pdvSearch = $novoTermo;
        }

        if (! $this->caixaAberto) {
            Notification::make()
                ->title('Caixa fechado.')
                ->body('Abra o caixa com F2 antes de vender.')
                ->warning()
                ->send();

            return;
        }

        if (trim($this->pdvSearch) !== '' && $this->mesaBloqueiaAlteracao()) {
            $this->clearPdvSearch();
            $this->dispatch('erp-pdv-focus-search');

            return;
        }

        if (trim($this->pdvSearch) === '') {
            // Com aviso de "não encontrado" aberto, Enter não fecha o aviso
            // (só some no clique do OK) e também não abre o fechamento.
            if ($this->produtoNaoEncontradoCodigo !== null) {
                $this->dispatch('erp-pdv-focus-search');

                return;
            }

            if ($this->shouldIgnoreEmptySearchEnterAfterItemAdded()) {
                $this->pdvItemAddedAt = null;

                return;
            }

            $this->pdvItemAddedAt = null;
            $this->openFinalizarVenda();

            return;
        }

        $referenciaExclusiva = $this->extractPdvReferenciaPrefix($this->pdvSearch);

        if ($referenciaExclusiva !== null) {
            $this->handlePdvReferenciaExclusivaEnter($referenciaExclusiva);

            return;
        }

        // Grade de descrição já carregada: Enter usa o product_id selecionado
        // (sem ProductExactLookup / sem passar pelo HotPath).
        // Em modo REFERÊNCIA, letras fazem parte da referência e vão direto ao lookup exato.
        $termoEnter = trim($this->pdvSearch);
        if (
            $this->pdvTipoCodigo !== \App\Support\Erp\Pdv\PdvCaixaRapidoBipService::TIPO_REFERENCIA
            && $this->pdvSearchResults !== []
            && $this->selectedSearchIndex !== null
            && isset($this->pdvSearchResults[$this->selectedSearchIndex])
            && ! str_contains($termoEnter, '*')
            && preg_match('/[A-Za-zÀ-ÿ]/u', $termoEnter) === 1
        ) {
            $this->beginLaunchFromSearch((int) $this->selectedSearchIndex);

            return;
        }

        $product = $this->resolveProductForLaunch();

        if (! $product) {
            $termo = trim($this->pdvSearch);

            if ($this->pdvExactLookupAmbiguous) {
                $this->pdvExactLookupAmbiguous = false;
                Notification::make()
                    ->title('Código ambíguo.')
                    ->body('Há mais de um produto neste código. Selecione na lista ou refine a busca.')
                    ->warning()
                    ->send();
                $this->dispatch('erp-pdv-focus-search');

                return;
            }

            $this->clearPdvSearch();
            $this->sinalizarProdutoNaoEncontrado($termo);

            return;
        }

        if ($product->is_composicao) {
            $stockService = new \App\Support\Erp\Pdv\PdvStockService();
            $quantidadeEstoque = $this->pdvCaixaRapido
                ? $this->resolveCaixaRapidoLaunchQuantidade()
                : $this->parsePdvLaunchQtd();
            $msg = $stockService->validaEstoqueComposicao($product, $quantidadeEstoque);

            if ($msg) {
                $this->notifyPdvError($msg);
                $this->clearPdvSearch();

                return;
            }
        }

        $this->proceedAfterProductSelected($product);
    }

    /**
     * Código/barras/=referência (ou qualquer texto no modo REFERÊNCIA). Descrição com letras segue a lista já carregada.
     */
    protected function termoPdvEhCodigo(string $termo): bool
    {
        $termo = trim($termo);

        if (str_starts_with($termo, '=')
            || $this->pdvTipoCodigo === \App\Support\Erp\Pdv\PdvCaixaRapidoBipService::TIPO_REFERENCIA) {
            return true;
        }

        return preg_match('/[A-Za-zÀ-ÿ]/u', $termo) !== 1;
    }

    #[On('erp-pdv-hot-delegate')]
    public function handlePdvHotDelegate(
        string $codigo = '',
        string $tipoCodigo = \App\Support\Erp\Pdv\PdvCaixaRapidoBipService::TIPO_BARRAS,
    ): void {
        // O hot path (PdvHotPath) grava o cupom na session; ao delegar (ex.: preco_variavel/DIVERSOS),
        // o PdvPage pode estar com estado antigo e sobrescrever a sessão ao persistir.
        $this->syncCupomFromHotPathSession();

        $this->handlePdvSearchEnter($codigo, $tipoCodigo);
        // Não disparar reload aqui: o cupom ainda não foi alterado (produto com preco_variavel
        // abre o passo qtd/preco; o reload é feito ao confirmar o item em confirmAddProduct).
    }

    #[On('erp-pdv-hot-empty-enter')]
    public function handlePdvHotEmptyEnter(): void
    {
        $this->handlePdvSearchEnter('');
    }

    #[On('erp-pdv-hot-select-cupom')]
    public function handlePdvHotSelectCupom(int $index): void
    {
        $this->selectCupomItem($index);
    }

    #[On('erp-pdv-hot-excluir-cupom')]
    public function handlePdvHotExcluirCupom(int $index): void
    {
        $this->requestExcluirCupomItem($index);
    }

    #[On('erp-pdv-hot-desconto-item')]
    public function openDescontoDoItemNaGrade(int $index): void
    {
        $this->syncCupomFromHotPathSession();

        if (! isset($this->cupomItens[$index])) {
            return;
        }

        $this->selectedCupomIndex = $index;
        $this->pdvMostrarDetalheItem = true;
        $this->openDescontoItemModal();
    }

    protected function proceedAfterProductSelected(Product $product): void
    {
        $this->ensureSelectedSearchIndexForProduct($product);
        $this->syncLaunchFieldsFromSelection();
        $this->syncPdvPreviewFotoForProduct($product);

        if ($this->shouldReadLiveScale($product)) {
            $this->pdvPendingLaunchProductId = (int) $product->id;
            $settings = $this->pdvConfig()->balancaSerialSettings();
            $this->dispatch('erp-pdv-read-scale', settings: $settings);
            // Disparo direto com settings do PHP (não depender do data-* no DOM).
            $settingsJson = json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $this->js('window.readPdvScaleWeightAndConfirm && window.readPdvScaleWeightAndConfirm('.$settingsJson.')');

            return;
        }

        // Caixa Rápido: Enter no código já registra (sem passar por qtd/preço).
        if ($this->pdvCaixaRapido) {
            if ($product->is_grade) {
                $quantidade = $this->resolveCaixaRapidoLaunchQuantidade();
                $preco = $this->resolveCaixaRapidoLaunchPreco($product, $quantidade);
                $this->openPdvGradeModal($product, $quantidade, $preco);

                return;
            }

            $quantidade = $this->resolveCaixaRapidoLaunchQuantidade();

            if ($product->preco_variavel || $this->pdvPriceService()->precoDeVendaZerado($product, $quantidade)) {
                $this->beginPdvLaunchPriceConfirmation($product);

                return;
            }

            $preco = $this->resolveCaixaRapidoLaunchPreco($product, $quantidade);

            if ($product->usa_imei) {
                $this->openPdvSerialModal($product, 1, $preco);

                return;
            }

            if ($this->maybeRequireTabelaPrecoForProduct($product, $quantidade, $preco)) {
                return;
            }

            $this->confirmAddProduct($product, $quantidade, $preco);

            return;
        }

        // Tab. Preço: exige escolha (mesmo com 1 tabela) antes de qtd/preço.
        if ($this->maybeRequireTabelaPrecoForProduct(
            $product,
            $this->resolveCaixaRapidoLaunchQuantidade(),
            null,
            continuarLaunch: true,
        )) {
            return;
        }

        // Sem Caixa Rápido: código → quantidade → preço → registra.
        $this->beginPdvLaunchQuantityConfirmation($product);
    }

    /**
     * Hortifruti: terminal com ler_peso + produto de balança → Device Service lê a COM.
     * Etiqueta impressa / qtd digitada (2*207) seguem o fluxo normal.
     */
    protected function shouldReadLiveScale(Product $product): bool
    {
        if (! $this->pdvConfig()->lerPesoBalanca()) {
            return false;
        }

        if (! (bool) $product->produto_pesado) {
            return false;
        }

        $parsed = $this->parsePdvSearchTerm($this->pdvSearch);

        if ($this->parsePdvQuantidadePrefix($this->pdvSearch) !== null) {
            return false;
        }

        $settings = $this->pdvConfig()->balancaSerialSettings();

        if (($settings['port'] ?? '') === '') {
            return false;
        }

        $term = $parsed['term'];

        if ($term !== '' && $this->pdvScaleService()->parse($product, $term) !== null) {
            return false;
        }

        return true;
    }

    /**
     * Peso lido no Device Service → registra item (qtd em kg × preço/kg).
     */
    public function applyScaleWeightAndConfirm(float|string $weightKg): void
    {
        if (! $this->caixaAberto) {
            Notification::make()
                ->title('Caixa fechado.')
                ->body('Abra o caixa com F2 antes de vender.')
                ->warning()
                ->send();

            return;
        }

        $weight = is_numeric($weightKg) ? (float) $weightKg : ErpMoney::parseBr((string) $weightKg, 3);
        $product = $this->resolvePendingOrLaunchProduct();

        if (! $product || ! (bool) $product->produto_pesado) {
            $this->notifyPdvError('Produto de balança não encontrado para o peso lido.');
            $this->dispatch('erp-pdv-focus-search');

            return;
        }

        if ($weight <= 0) {
            $this->notifyPdvError('Peso inválido.', 'Informe a quantidade manualmente.');
            $this->beginPdvLaunchQuantityConfirmation($product);

            return;
        }

        $this->pdvLaunchQtd = ErpMoney::formatBr($weight, 3);
        $preco = $this->pdvPriceService()->resolvePrecoVenda($product, $weight);
        $this->pdvLaunchPreco = ErpMoney::formatBr($preco);

        $this->ensureSelectedSearchIndexForProduct($product);
        $this->syncPdvPreviewFotoForProduct($product);

        if ($product->is_grade) {
            $this->openPdvGradeModal($product, $weight, $preco);

            return;
        }

        if ($product->preco_variavel || $preco <= 0) {
            $this->beginPdvLaunchPriceConfirmation($product);

            return;
        }

        if ($product->usa_imei) {
            $this->openPdvSerialModal($product, 1, $preco);

            return;
        }

        $this->confirmAddProduct($product, $weight, $preco);
    }

    /**
     * Falha na leitura serial: aviso e foco na quantidade para digitação manual.
     */
    public function beginScaleWeightFallback(?string $message = null): void
    {
        $product = $this->resolvePendingOrLaunchProduct();

        if (! $product) {
            if (filled($message)) {
                $this->notifyPdvError('Não foi possível ler a balança.', $message);
            }
            $this->dispatch('erp-pdv-focus-search');

            return;
        }

        $this->notifyPdvError(
            'Não foi possível ler a balança.',
            filled($message) ? $message : 'Informe a quantidade em kg manualmente.'
        );
        $this->beginPdvLaunchQuantityConfirmation($product);
    }

    protected function resolvePendingOrLaunchProduct(): ?Product
    {
        if ($this->pdvPendingLaunchProductId) {
            $product = Product::query()->find($this->pdvPendingLaunchProductId);

            if ($product) {
                return $product;
            }
        }

        return $this->findProductForLaunch();
    }

    /**
     * Fluxo normal (Caixa Rápido desmarcado): foca quantidade para o operador editar.
     */
    protected function beginPdvLaunchQuantityConfirmation(Product $product): void
    {
        $this->pdvPendingLaunchProductId = (int) $product->id;

        $quantidade = $this->parsePdvLaunchQtd();

        if ($quantidade <= 0) {
            $quantidade = 1.0;
            $this->pdvLaunchQtd = '1';
        }

        $preco = ErpMoney::parseBr($this->pdvLaunchPreco, 2);

        if ($preco <= 0) {
            $preco = $this->pdvPriceService()->resolvePrecoVenda($product, $quantidade);
            $this->pdvLaunchPreco = ErpMoney::formatBr($preco);
        }

        $this->pdvLaunchStep = 'qtd';
        $this->dispatch('erp-pdv-focus-launch', field: 'qtd');
    }

    /**
     * @param  bool  $focoLocal  O navegador já passou destaque e foco para o Preço (ver pdvLaunchQtdFocoLocal).
     */
    public function handlePdvLaunchQtdEnter(bool $focoLocal = false): void
    {
        if ($this->parsePdvLaunchQtd() <= 0) {
            Notification::make()
                ->title('Quantidade inválida.')
                ->warning()
                ->send();

            if ($focoLocal) {
                $this->dispatch('erp-pdv-focus-launch', field: 'qtd');
            }

            return;
        }

        $qtdAntes = $this->pdvLaunchQtd;
        $precoAntes = $this->pdvLaunchPreco;
        $product = $this->resolveProductForLaunch();

        if ($product) {
            $quantidade = $this->parsePdvLaunchQtd();

            if ($this->pdvLaunchTabelaNivel) {
                $this->pdvLaunchPreco = ErpMoney::formatBr(
                    app(\App\Support\Erp\ProductTabelaPrecoService::class)
                        ->resolvePrecoNivel($product, (string) $this->pdvLaunchTabelaNivel, $quantidade),
                );
            } else {
                $preco = ErpMoney::parseBr($this->pdvLaunchPreco, 2);

                if ($preco <= 0) {
                    $this->pdvLaunchPreco = ErpMoney::formatBr(
                        $this->pdvPriceService()->resolvePrecoVenda($product, $quantidade),
                    );
                }
            }
        }

        $this->pdvLaunchStep = 'preco';

        // A tela já está no Preço; redesenhar só se o servidor mudou qtd/preço.
        if ($focoLocal && $this->pdvLaunchQtd === $qtdAntes && $this->pdvLaunchPreco === $precoAntes) {
            $this->skipRender();

            return;
        }

        $this->dispatch('erp-pdv-focus-launch', field: 'preco');
    }

    /**
     * Volta o passo do lançamento (clique em Qtde/Código).
     * Aceita: "qtd" | "search".
     */
    public function voltarPdvLaunchPara(string $destino): void
    {
        if ($this->pdvCaixaRapido) {
            return;
        }

        $destino = strtolower(trim($destino));

        if ($destino === 'qtd') {
            if ($this->pdvLaunchStep !== 'preco') {
                return;
            }

            $this->pdvLaunchStep = 'qtd';
            $this->dispatch('erp-pdv-focus-launch', field: 'qtd');

            return;
        }

        if ($destino === 'search') {
            if (! in_array($this->pdvLaunchStep, ['qtd', 'preco'], true)) {
                return;
            }

            $this->resetLaunchFlow();
            $this->dispatch('erp-pdv-focus-search');
        }
    }

    public function handlePdvLaunchPrecoEnter(?string $precoInformado = null): void
    {
        if (! $this->caixaAberto) {
            return;
        }

        if (filled($precoInformado)) {
            $this->pdvLaunchPreco = trim($precoInformado);
        }

        $quantidade = $this->parsePdvLaunchQtd();
        $preco = ErpMoney::parseBr($this->pdvLaunchPreco, 2);

        if ($quantidade <= 0) {
            Notification::make()
                ->title('Quantidade inválida.')
                ->warning()
                ->send();

            return;
        }

        if ($preco <= 0) {
            Notification::make()
                ->title('Preço inválido.')
                ->warning()
                ->send();

            return;
        }

        $product = $this->resolveProductForLaunch();

        if (! $product) {
            $termo = trim($this->pdvSearch);

            if ($this->pdvExactLookupAmbiguous) {
                $this->pdvExactLookupAmbiguous = false;
                Notification::make()
                    ->title('Código ambíguo.')
                    ->body('Há mais de um produto neste código. Selecione na lista ou refine a busca.')
                    ->warning()
                    ->send();
                $this->dispatch('erp-pdv-focus-search');

                return;
            }

            $this->clearPdvSearch();
            $this->sinalizarProdutoNaoEncontrado($termo);

            return;
        }

        if ($this->pdvLaunchGradeId) {
            $gradeId = $this->pdvLaunchGradeId;
            $descricao = $this->pdvLaunchGradeDescricao;

            if ($product->usa_imei) {
                $this->pdvLaunchGradeId = null;
                $this->pdvLaunchGradeDescricao = null;
                $this->openPdvSerialModal($product, $quantidade, $preco, $gradeId, $descricao);

                return;
            }

            $this->confirmAddProduct($product, $quantidade, $preco, $gradeId, null, $descricao);

            return;
        }

        if ($product->is_grade) {
            $this->openPdvGradeModal($product, $quantidade, $preco);

            return;
        }

        if ($product->usa_imei) {
            $this->openPdvSerialModal($product, 1, $preco);

            return;
        }

        $this->confirmAddProduct($product, $quantidade, $preco);
    }

    public function beginLaunchFromSearch(int $index): void
    {
        if (! $this->caixaAberto || ! isset($this->pdvSearchResults[$index])) {
            return;
        }

        // Cupom pode estar só na session (bip HotPath); alinhar antes de incluir.
        $this->syncCupomFromHotPathSession();

        if ($this->mesaBloqueiaAlteracao()) {
            $this->clearPdvSearch();
            $this->dispatch('erp-pdv-focus-search');

            return;
        }

        $this->selectedSearchIndex = $index;
        $productId = (int) ($this->pdvSearchResults[$index]['product_id'] ?? 0);
        $product = $productId > 0 ? Product::query()->find($productId) : null;

        if (! $product) {
            return;
        }

        // Inclusão pela grade: product_id já conhecido — não reconsultar por código/descrição.
        $this->pdvPendingLaunchProductId = (int) $product->id;
        $this->syncLaunchFieldsFromSelection();
        $this->syncPdvPreviewFotoForProduct($product);

        if ($this->pdvCaixaRapido) {
            // Mesma rotina de Caixa Rápido (estoque, tab. preço, grade, IMEI, etc.).
            $this->proceedAfterProductSelected($product);

            return;
        }

        $this->beginPdvLaunchQuantityConfirmation($product);
    }

    public function addProductFromSearch(): void
    {
        $this->handlePdvSearchEnter();
    }

    public function addSearchResultToCupom(int $index): void
    {
        $this->beginLaunchFromSearch($index);
    }

    protected function confirmAddProduct(
        Product $product,
        ?float $quantidade = null,
        ?float $preco = null,
        ?int $productGradeId = null,
        ?int $productSerialId = null,
        ?string $descricaoOverride = null,
        ?int $priceTableId = null,
        ?string $tabelaNivel = null,
        bool $skipTabelaPrecoCheck = false,
    ): void {
        if (! $this->pdvTerminalPermiteNovaVenda()) {
            return;
        }

        // Código/barras no HotPath e pesquisa no page compartilham a session.
        // Sem sync, incluir pela pesquisa sobrescrevia o cupom com só o item novo.
        $this->syncCupomFromHotPathSession();

        if ($this->mesaBloqueiaAlteracao()) {
            $this->clearPdvSearch();

            return;
        }

        if (! $product->ativo) {
            Notification::make()
                ->title('Produto inativo.')
                ->warning()
                ->send();

            return;
        }

        $quantidade = $quantidade ?? $this->parsePdvLaunchQtd();
        $preco = $preco ?? ErpMoney::parseBr($this->pdvLaunchPreco, 2);

        if (! $skipTabelaPrecoCheck && ($product->usa_tab_preco ?? false)) {
            if ($this->pdvLaunchTabelaNivel) {
                $tabelaNivel = $tabelaNivel ?? $this->pdvLaunchTabelaNivel;
                $priceTableId = $priceTableId ?? $this->pdvLaunchPriceTableId;
                $precoNivel = app(\App\Support\Erp\ProductTabelaPrecoService::class)
                    ->resolvePrecoNivel($product, (string) $tabelaNivel, $quantidade);
                if ($precoNivel > 0) {
                    $preco = $precoNivel;
                }
            } elseif ($this->maybeRequireTabelaPrecoForProduct(
                $product,
                $quantidade,
                $preco,
                $productGradeId,
                $productSerialId,
                $descricaoOverride,
            )) {
                return;
            }
        }

        $validator = $this->pdvItemValidator();

        if ($msg = $validator->validaQuantidade($quantidade)) {
            $this->notifyPdvError($msg);

            return;
        }

        if ($msg = $validator->validaPreco($product, $preco, $quantidade)) {
            $this->notifyPdvError($msg);

            return;
        }

        if ($msg = $validator->validaEstoque(
            $product,
            $quantidade,
            $productGradeId,
            $this->pdvEstoqueId ? (int) $this->pdvEstoqueId : null,
        )) {
            $this->notifyPdvError($msg);
            $this->clearPdvSearch();

            return;
        }


        $lancadoIndex = $this->addProductToCupom(
            $product,
            $quantidade,
            $preco,
            $productGradeId,
            $productSerialId,
            $descricaoOverride,
            $priceTableId,
            $tabelaNivel,
        );
        $this->recheckAtacadoPrices((int) $product->id);
        $this->lastLancadoCupomIndex = $lancadoIndex;

        $qtdFlash = fmod($quantidade, 1.0) === 0.0
            ? (string) (int) $quantidade
            : ErpMoney::formatBr($quantidade, 3);
        $this->pdvFlashQtd = $qtdFlash;
        $this->pdvFlashPreco = ErpMoney::formatBr($preco);
        $this->pdvFlashTotal = ErpMoney::formatBr(round($quantidade * $preco, 2));

        $this->limparPainelAposLancamento();
        // Mantém foto/nome do último produto lançado (não depende de seleção no grid).
        $this->syncPdvPreviewFotoForProduct($product);
        $this->pdvItemAddedAt = microtime(true);
        $this->persistCupomToSession();
        if ($this->pdvHotPathEnabled ?? false) {
            $this->dispatch('erp-pdv-hot-reload-cupom', ultimoIndex: $lancadoIndex)->to(PdvHotPath::class);
        }
        $this->dispatch('erp-pdv-item-added');
        $this->dispatch('erp-pdv-beep');
        $this->dispatch('erp-pdv-produto-confirmado', nome: mb_strtoupper(
            (string) ($descricaoOverride ?? $product->descricao),
            'UTF-8',
        ));
        $this->dispatch('erp-pdv-focus-search');
        $this->js(<<<'JS'
            window.__erpPdvForceSearchFocusUntil = Date.now() + 4500;
            const focusCodigo = () => {
                window.dispatchEvent(new CustomEvent('erp-pdv-refocus-search'));
                const input = document.getElementById('erp-pdv-search');
                if (!input || input.disabled) {
                    return;
                }
                try { input.focus({ preventScroll: true }); } catch (e) { input.focus(); }
                try {
                    const n = input.value.length;
                    input.setSelectionRange(n, n);
                } catch (e) {}
            };
            focusCodigo();
            queueMicrotask(focusCodigo);
            requestAnimationFrame(focusCodigo);
            [30, 80, 160, 320, 600, 1000, 1800].forEach((ms) => setTimeout(focusCodigo, ms));
        JS);
    }

    /**
     * Limpa só o flash visual (qtd/preço/subtotal do lançamento).
     * Preferir clear no browser (sem round-trip); mantido para compatibilidade.
     */
    public function clearPdvFlashLancamento(): void
    {
        $this->pdvFlashQtd = null;
        $this->pdvFlashPreco = null;
        $this->pdvFlashTotal = null;
    }

    protected function shouldIgnoreEmptySearchEnterAfterItemAdded(): bool
    {
        if ($this->pdvItemAddedAt === null) {
            return false;
        }

        return (microtime(true) - $this->pdvItemAddedAt) < 0.75;
    }

    protected function recheckAtacadoPrices(int $productId): void
    {
        $product = Product::query()->find($productId);

        if (! $product || (float) ($product->qtd_atacado ?? 0) <= 0) {
            return;
        }

        $totalQty = round(collect($this->cupomItens)
            ->where('product_id', $productId)
            ->sum(fn (array $item): float => (float) ($item['quantidade'] ?? 0)), 3);

        if ($totalQty < (float) $product->qtd_atacado) {
            return;
        }

        $preco = $this->pdvPriceService()->resolvePrecoVenda($product, $totalQty);

        foreach ($this->cupomItens as $index => $item) {
            if ((int) ($item['product_id'] ?? 0) !== $productId) {
                continue;
            }

            $qtd = (float) ($item['quantidade'] ?? 0);
            $this->cupomItens[$index]['preco'] = $preco;
            $this->cupomItens[$index]['total'] = round($qtd * $preco, 2);
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function queryProductsForPdv(string $term, int $limit = 100): array
    {
        $config = $this->pdvConfig();
        $empresaId = $config->empresa()?->id ? (int) $config->empresa()->id : null;

        $candidates = PdvProductSearchRanking::fetchCandidates($term);

        $ranked = PdvProductSearchRanking::rankProducts(
            $candidates,
            $term,
            ['codigo', 'codigo_barras', 'codigo_barras_caixa', 'referencia', 'descricao'],
            $empresaId,
            $limit,
        );

        $priceService = $this->pdvPriceService();

        return $ranked
            ->map(function (Product $product) use ($priceService): array {
                $preco = $priceService->resolvePrecoVenda($product, 1);

                return [
                    'product_id' => $product->id,
                    'codigo' => filled($product->codigo_barras) ? $product->codigo_barras : $product->codigo,
                    'descricao' => mb_strtoupper($product->descricao, 'UTF-8'),
                    'preco' => $preco,
                    'estoque' => (float) $product->estoque,
                    'unidade' => $product->unidade ?: 'UN',
                    'localizacao' => filled($product->localizacao)
                        ? mb_strtoupper((string) $product->localizacao, 'UTF-8')
                        : '',
                    'preco_variavel' => (bool) $product->preco_variavel,
                    'produto_pesado' => (bool) $product->produto_pesado,
                    'foto_url' => $product->fotoUrl(),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Prefixo "=" = pesquisa exclusiva por referência (ex.: =53).
     * null = não é esse modo; string (pode ser vazia) = valor após o "=".
     */
    protected function extractPdvReferenciaPrefix(string $raw): ?string
    {
        $raw = trim($raw);

        if ($raw === '' || ! str_starts_with($raw, '=')) {
            return null;
        }

        // Preserva zeros à esquerda; só trim nas pontas do valor.
        return trim(substr($raw, 1));
    }

    /**
     * Enter com =REFERENCIA: única → lança; várias → lista só essa referência; nenhuma → não encontrado.
     */
    protected function handlePdvReferenciaExclusivaEnter(string $referencia): void
    {
        $termoExibido = '='.$referencia;

        if ($referencia === '') {
            $this->clearPdvSearch();
            $this->sinalizarProdutoNaoEncontrado($termoExibido);

            return;
        }

        $hits = $this->queryProdutosPorReferenciaExata($referencia);

        if ($hits->count() === 1) {
            $this->proceedAfterProductSelected($hits->first());

            return;
        }

        if ($hits->count() > 1) {
            $this->pdvSearch = $termoExibido;
            $this->preencherPdvSearchResultsFromProducts($hits);
            $this->pdvEscolhaAmbiguaPendente = true;
            Notification::make()
                ->title('Referência ambígua.')
                ->body('Há mais de um produto com esta referência. Selecione na lista.')
                ->warning()
                ->send();
            $this->dispatch('erp-pdv-focus-search');

            return;
        }

        $this->clearPdvSearch();
        $this->sinalizarProdutoNaoEncontrado($termoExibido);
    }

    /**
     * Digitação com "=": preenche a grade só com referência exata (sem OR em outros campos).
     */
    protected function aplicarResultadosPesquisaReferenciaExata(string $referencia): void
    {
        if ($referencia === '') {
            $this->pdvSearchResults = [];
            $this->selectedSearchIndex = null;
            $this->pdvPendingLaunchProductId = null;
            $this->syncPdvPreviewFotoFromCupomSelection();

            return;
        }

        $hits = $this->queryProdutosPorReferenciaExata($referencia);
        $this->preencherPdvSearchResultsFromProducts($hits);
        $this->pdvLaunchStep = 'search';

        if ($hits->isEmpty()) {
            $this->pdvPendingLaunchProductId = null;
            $this->syncPdvPreviewFotoFromCupomSelection();

            return;
        }

        $this->pdvPendingLaunchProductId = (int) ($this->pdvSearchResults[0]['product_id'] ?? 0) ?: null;
        $this->syncLaunchFieldsFromSelection();
        $this->syncPdvPreviewFotoFromSearchSelection();
    }

    /**
     * @return \Illuminate\Support\Collection<int, Product>
     */
    protected function queryProdutosPorReferenciaExata(string $referencia)
    {
        // Sem Schema::hasColumn no hot path / Enter: coluna + índice existem
        // (migration products_referencia_index).
        return Product::query()
            ->where('ativo', true)
            ->where('referencia', $referencia)
            ->orderBy('id')
            ->limit(50)
            ->get();
    }

    protected function findExactProductForPdv(string $term): ?Product
    {
        $this->pdvExactLookupAmbiguous = false;

        // Não misturar "=" com o lookup prioritário (código/barras/…).
        if ($this->extractPdvReferenciaPrefix($term) !== null) {
            return null;
        }

        $tipo = \App\Support\Erp\Pdv\PdvCaixaRapidoBipService::normalizarTipoCodigo($this->pdvTipoCodigo);
        $lookup = app(ProductExactLookupService::class)->lookupMesmoNivel(
            $term,
            \App\Support\Erp\Pdv\PdvCaixaRapidoBipService::camposParaTipoCodigo($tipo),
        );

        if ($lookup->isUnique()) {
            return $lookup->product;
        }

        if ($lookup->isAmbiguous()) {
            $this->pdvExactLookupAmbiguous = true;
            $this->preencherPdvSearchResultsFromProducts($lookup->candidates);
            $this->pdvEscolhaAmbiguaPendente = true;

            return null;
        }

        if ($tipo !== \App\Support\Erp\Pdv\PdvCaixaRapidoBipService::TIPO_BARRAS) {
            return null;
        }

        if (! $this->isNumericPdvTerm($term)) {
            return null;
        }

        if (! $this->pdvConfig()->buscaBalancaBarras()) {
            return null;
        }

        $prefixoBarra = $this->pdvConfig()->prefixoCodBarraBalanca();
        $digitos = $this->pdvConfig()->digitosBalanca();
        $modelo = $this->pdvConfig()->modeloBalanca();

        $prefixLen = BalancaEtiquetaLayout::productKeyLength($prefixoBarra, $digitos);
        $prefixLen = max(4, min(12, $prefixLen));
        $prefix = substr($term, 0, min($prefixLen, strlen($term)));
        $codePart = BalancaEtiquetaLayout::productCodeFromBarcode($term, $prefixoBarra, $digitos, $modelo);
        $codeShort = ltrim($codePart, '0');
        if ($codeShort === '') {
            $codeShort = '0';
        }

        $candidates = array_values(array_unique(array_filter([
            $prefix,
            $codePart,
            $codeShort,
            $prefixoBarra.$codePart,
            $prefixoBarra.$codeShort,
        ], fn (string $value): bool => $value !== '')));

        // PLU da etiqueta = código do produto (nunca o id). Só lança se for único.
        $pesados = Product::query()
            ->where('ativo', true)
            ->where('produto_pesado', true)
            ->whereIn('codigo', $candidates)
            ->limit(3)
            ->get();

        if ($pesados->count() === 1) {
            return $pesados->first();
        }

        if ($pesados->count() > 1) {
            $this->pdvExactLookupAmbiguous = true;
            $this->preencherPdvSearchResultsFromProducts($pesados);
            $this->pdvEscolhaAmbiguaPendente = true;

            return null;
        }

        return null;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Product>|iterable<int, Product>  $products
     */
    protected function preencherPdvSearchResultsFromProducts(iterable $products): void
    {
        $priceService = $this->pdvPriceService();
        $rows = [];

        foreach ($products as $product) {
            if (! $product instanceof Product) {
                continue;
            }

            $preco = $priceService->resolvePrecoVenda($product, 1);
            $rows[] = [
                'product_id' => $product->id,
                'codigo' => filled($product->codigo_barras) ? $product->codigo_barras : $product->codigo,
                'descricao' => mb_strtoupper((string) $product->descricao, 'UTF-8'),
                'preco' => $preco,
                'estoque' => (float) $product->estoque,
                'unidade' => $product->unidade ?: 'UN',
                'localizacao' => filled($product->localizacao)
                    ? mb_strtoupper((string) $product->localizacao, 'UTF-8')
                    : '',
                'preco_variavel' => (bool) $product->preco_variavel,
                'produto_pesado' => (bool) $product->produto_pesado,
                'foto_url' => $product->fotoUrl(),
            ];
        }

        $this->pdvSearchResults = $rows;
        $this->selectedSearchIndex = $rows === [] ? null : 0;
    }

    protected function parsePdvLaunchQtd(): float
    {
        return max(0, ErpMoney::parseBr($this->pdvLaunchQtd, 3));
    }

    protected function resolveCaixaRapidoLaunchQuantidade(): float
    {
        $quantidade = $this->parsePdvLaunchQtd();

        return $quantidade > 0 ? $quantidade : 1.0;
    }

    protected function resolveCaixaRapidoLaunchPreco(Product $product, float $quantidade): float
    {
        $preco = ErpMoney::parseBr($this->pdvLaunchPreco, 2);

        if ($preco > 0) {
            return $preco;
        }

        return $this->pdvPriceService()->resolvePrecoVenda($product, $quantidade);
    }

    protected function addProductToCupom(
        Product $product,
        ?float $quantidade = null,
        ?float $preco = null,
        ?int $productGradeId = null,
        ?int $productSerialId = null,
        ?string $descricaoOverride = null,
        ?int $priceTableId = null,
        ?string $tabelaNivel = null,
    ): int {
        $quantidade = max(0.001, $quantidade ?? 1);
        $tabSvc = app(\App\Support\Erp\ProductTabelaPrecoService::class);
        $nivel = $tabSvc->normalizarNivel($tabelaNivel)
            ?? $tabSvc->nivelDaTabelaId($priceTableId)
            ?? $tabSvc->nivelDaTabelaId($this->pdvPriceTableId);

        if (($product->usa_tab_preco ?? false) && $nivel && $tabSvc->habilitaNivel($product, $nivel)) {
            $preco = $preco ?? $tabSvc->resolvePrecoNivel($product, $nivel, $quantidade);
            $priceTableId = $priceTableId ?? $tabSvc->tabelaIdDoNivel($nivel);
        } else {
            $preco = $preco ?? $this->pdvPriceService()->resolvePrecoVenda($product, $quantidade);
            if (! ($product->usa_tab_preco ?? false)) {
                $priceTableId = null;
                $nivel = null;
            }
        }

        if (! $productSerialId) {
            foreach ($this->cupomItens as $index => $item) {
                // Desconto/acréscimo "total da linha" não deve ser reescalado por agrupamento.
                if (! empty($item['desconto_linha_fixo']) || ! empty($item['acrescimo_linha_fixo'])) {
                    continue;
                }

                if ((int) ($item['product_id'] ?? 0) === (int) $product->id
                    && (int) ($item['product_grade_id'] ?? 0) === (int) ($productGradeId ?? 0)
                    && empty($item['product_serial_id'])
                    && round((float) ($item['preco'] ?? 0), 2) === round($preco, 2)
                    && (int) ($item['price_table_id'] ?? 0) === (int) ($priceTableId ?? 0)) {
                    $novaQuantidade = round((float) ($item['quantidade'] ?? 0) + $quantidade, 3);
                    $this->cupomItens[$index] = $this->pdvRecalcularItemPorQuantidade($item, $novaQuantidade);

                    return (int) $index;
                }
            }
        }

        $descricao = $descricaoOverride
            ? mb_strtoupper($descricaoOverride, 'UTF-8')
            : mb_strtoupper($product->descricao, 'UTF-8');

        $this->cupomItens[] = [
            'product_id' => $product->id,
            'product_grade_id' => $productGradeId,
            'product_serial_id' => $productSerialId,
            'codigo' => $product->codigo,
            'codigo_barras' => $product->codigo_barras ?? '',
            'descricao' => $descricao,
            'unidade' => $product->unidade ?: 'UN',
            'quantidade' => $quantidade,
            'preco' => $preco,
            'preco_base' => $preco,
            'price_table_id' => $priceTableId,
            'tabela_nivel' => $nivel,
            'desconto' => 0.0,
            'acrescimo' => 0.0,
            'desconto_linha_fixo' => false,
            'acrescimo_linha_fixo' => false,
            'ajuste_linha_fixo' => 0.0,
            'total' => round($quantidade * $preco, 2),
        ];

        $this->marcarCupomIniciadoSeNecessario();

        return (int) array_key_last($this->cupomItens);
    }

    /**
     * Após lançar: limpa código/qtde/preço e não deixa item selecionado no grid.
     * Foto/nome do último produto ficam para o operador ver o que acabou de registrar.
     */
    protected function limparPainelAposLancamento(): void
    {
        $this->selectedCupomIndex = null;
        $this->pdvMostrarDetalheItem = false;
        // Mantém lastLancadoCupomIndex para o destaque visual na grade.
        $this->pdvSearch = '';
        $this->pdvSearchResults = [];
        $this->selectedSearchIndex = null;
        $this->pdvLaunchStep = 'search';
        $this->pdvPendingLaunchProductId = null;
        $this->pdvLaunchQtd = '0';
        $this->pdvLaunchPreco = '0,00';
        $this->pdvLaunchTabelaNivel = null;
        $this->pdvLaunchPriceTableId = null;
        $this->pdvLaunchGradeId = null;
        $this->pdvLaunchGradeDescricao = null;
    }

    public function getPdvRateioPessoaProperty(): bool
    {
        return $this->pdvConfig()->rateioPessoaPdv();
    }

    public function cancelarCupom(): void
    {
        if ($this->pdvAtalhosTelaPrincipalBloqueados()) {
            return;
        }

        if (! $this->caixaAberto) {
            $this->notifyPdvError('Caixa fechado.');

            return;
        }

        if ($this->mesaBloqueiaAlteracao()) {
            return;
        }

        if ($this->pdvHotPathEnabled ?? false) {
            $this->loadCupomFromSession();
        }

        if (! $this->cupomTemItens()) {
            Notification::make()
                ->title('Nenhum item no cupom.')
                ->info()
                ->send();

            return;
        }

        if ($this->bloquearOperacaoPdvComNfe55Indefinida('cancelar')) {
            return;
        }

        $this->pdvConfirmCancelarVenda = true;
        $this->dispatch('erp-pdv-cancelar-venda-opened');
    }

    public function confirmCancelarCupom(): void
    {
        if ($this->mesaBloqueiaAlteracao()) {
            $this->pdvConfirmCancelarVenda = false;
            $this->dispatch('erp-pdv-focus-search');

            return;
        }

        if ($this->pdvHotPathEnabled ?? false) {
            $this->loadCupomFromSession();
        }

        $this->pdvConfirmCancelarVenda = false;

        if ($this->bloquearOperacaoPdvComNfe55Indefinida('cancelar')) {
            $this->dispatch('erp-pdv-focus-search');

            return;
        }

        $this->descartarVendaPdvAguardandoNfe55();

        if ($this->vendaPdvAguardandoNfe55Atual() !== null) {
            $this->notifyPdvError(
                'Não é possível cancelar esta venda.',
                'A NF-e ainda tem situação fiscal indefinida. Regularize a nota antes de cancelar o cupom.',
            );
            $this->dispatch('erp-pdv-focus-search');

            return;
        }

        $this->registrarItensCanceladosCupom($this->cupomItens);
        $this->zerarItensMesaAtual();
        // Venda recuperada da espera: F6 descarta o registro (não devolve à lista).
        $this->descartarEsperaAtivaAposCancelamentoCupom();
        $this->limparCupom();

        Notification::make()
            ->title('Venda cancelada.')
            ->success()
            ->send();

        $this->dispatch('erp-pdv-caixa-opened');
        $this->dispatch('erp-pdv-focus-search');
    }

    public function cancelCancelarCupom(): void
    {
        $this->pdvConfirmCancelarVenda = false;
        $this->dispatch('erp-pdv-focus-search');
    }

    public function openFinalizarVenda(): void
    {
        if (! $this->pdvTerminalPermiteNovaVenda()) {
            return;
        }

        if (! $this->caixaAberto) {
            Notification::make()
                ->title('Caixa fechado.')
                ->warning()
                ->send();

            return;
        }

        if ($this->pdvHotPathEnabled ?? false) {
            $this->loadCupomFromSession();
        }

        if (! $this->cupomTemItens()) {
            Notification::make()
                ->title('Informe os produtos da venda.')
                ->warning()
                ->send();

            return;
        }

        // Vendedor fica no próprio fechamento (ao lado do cliente), reusando o parâmetro
        // "Solicitar vendedor a cada venda" para permitir troca. Operador de caixa não muda.
        if ($this->nfe55PreservarFinalizar) {
            $this->nfe55PreservarFinalizar = false;
        } else {
            $this->resetFinalizarForm();
        }
        $this->prepararVendedorNoFinalizar();
        $this->openPdvModal('finalizar');
        $this->dispatch('erp-pdv-focus-finalizar');
    }

    public function selectFinalizarAba(string $aba): void
    {
        if (! in_array($aba, ['totais', 'informacoes'], true)) {
            return;
        }

        $this->finalizarAba = $aba;

        if ($aba === 'informacoes') {
            $this->dispatch('erp-pdv-focus-finalizar-informacoes');
        }
    }

    public function validarCpfNotaFinalizar(?string $valor = null): void
    {
        if ($valor !== null) {
            $this->finalizarForm['cpf_nota'] = $valor;
        }

        $cpfNota = trim((string) ($this->finalizarForm['cpf_nota'] ?? ''));

        if ($msg = (new PdvNotaClienteService())->validaDocumentoCpfNota($cpfNota)) {
            $this->notifyPdvError($msg);
            $this->dispatch('erp-pdv-focus-finalizar-cpf');
        }
    }

    public function requestCloseFinalizar(): void
    {
        if ($this->finalizarConfirmImprimir) {
            $this->cancelFinalizarImprimir();

            return;
        }

        if ($this->finalizarConfirmCadastrarCliente) {
            $this->cancelarCadastrarClienteFinalizar();

            return;
        }

        if ($this->finalizarClienteConsulta) {
            $this->cancelFinalizarClienteConsulta();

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

        if ($this->finalizarSuperTefConfirmNovaCobranca) {
            $this->voltarConfirmacaoNovaCobrancaSuperTef();

            return;
        }

        if ($this->finalizarSuperTefResolverAberta) {
            $this->voltarResolverPagamentoAnteriorSuperTef();

            return;
        }

        if ($this->finalizarSuperTefAberta) {
            $this->cancelFinalizarSuperTef();

            return;
        }

        $this->finalizarConfirmSair = true;
        $this->dispatch('erp-pdv-finalizar-sair-opened');
    }

    public function confirmCloseFinalizar(): void
    {
        $this->finalizarConfirmSair = false;
        $this->closePdvModal();
        $this->dispatch('erp-pdv-focus-search');
    }

    public function cancelCloseFinalizar(): void
    {
        $this->finalizarConfirmSair = false;
    }

    /**
     * Chamada do browser pertence ao F7 aberto agora (não a um fechamento anterior)?
     */
    protected function finalizarSessaoValida(string $sessao): bool
    {
        return ($this->activeModal ?? null) === 'finalizar'
            && $this->finalizarSessaoId !== ''
            && hash_equals($this->finalizarSessaoId, $sessao);
    }

    /** Ignora a confirmação sem tocar no F7 atual; o browser só destrava se ela for do F7 em tela. */
    protected function rejeitarConfirmacaoSessaoFinalizar(string $sessao): void
    {
        $this->dispatch('erp-pdv-finalizar-sessao-rejeitada', sessao: $sessao);
        $this->skipRender();
    }

    public function confirmFinalizarVenda(?string $sessao = null): void
    {
        if ($sessao !== null && ! $this->finalizarSessaoValida($sessao)) {
            $this->rejeitarConfirmacaoSessaoFinalizar($sessao);

            return;
        }

        $unica = $this->pdvFinalizarOperacaoUnica;

        if ($unica !== null) {
            $this->confirmFinalizarComOperacao($unica);

            return;
        }

        $this->notifyPdvError('Selecione o tipo de fechamento (NFC-e ou Pedido).');
    }

    public function confirmFinalizarComOperacao(string $operacao, ?string $sessao = null): void
    {
        if ($sessao !== null && ! $this->finalizarSessaoValida($sessao)) {
            $this->rejeitarConfirmacaoSessaoFinalizar($sessao);

            return;
        }

        if (! $this->adquirirTravaFinalizarPdv()) {
            return;
        }

        try {
            $operacao = $this->resolverOperacaoFinalizarPdv($operacao);

            if ($msg = $this->bloquearNfceParaClienteNfe55($operacao)) {
                $this->notifyPdvError($msg);

                return;
            }

            if (! $this->operacaoFinalizarPermitidaPdv($operacao)) {
                $this->notifyPdvError('Operação não permitida para este terminal.');

                return;
            }

            $this->finalizarPixPendingOperacao = $operacao;
            $this->finalizarSuperTefPendingOperacao = $operacao;

            if (! $this->validarPreCondicoesFinalizarVenda()) {
                return;
            }

            $this->finalizarPixPendingOperacao = null;
            $this->finalizarSuperTefPendingOperacao = null;

            // Sempre grava a venda primeiro; Sim/Não de impressão abre depois (pdvConfirmImprimirPosVenda).
            $this->executarFinalizarComOperacao($operacao, true);

            if (! $this->cupomTemItens()) {
                $this->marcarFinalizarPdvConcluido();
            }
        } finally {
            $this->liberarTravaFinalizarPdv();
        }
    }

    /**
     * Serializa F4/clique concorrente do mesmo F7. O segundo request vê o cupom ainda
     * preenchido no snapshot Livewire; a trava e a marca de concluído impedem a segunda venda.
     */
    protected function chaveFinalizarPdv(): string
    {
        $caixa = (int) ($this->caixaSessaoId ?? 0);
        $sessao = $this->finalizarSessaoId !== '' ? $this->finalizarSessaoId : 'sem-sessao';

        return 'pdv-finalizar:'.$caixa.':'.$sessao;
    }

    protected function adquirirTravaFinalizarPdv(): bool
    {
        if (Cache::get($this->chaveFinalizarPdv().':ok')) {
            $this->notifyPdvError('Esta venda já foi finalizada.');

            return false;
        }

        $lock = Cache::lock($this->chaveFinalizarPdv(), 180);

        if (! $lock->get()) {
            $this->notifyPdvError('A finalização desta venda já está em andamento.');

            return false;
        }

        $this->finalizarTravaPdv = $lock;

        if (Cache::get($this->chaveFinalizarPdv().':ok')) {
            $this->liberarTravaFinalizarPdv();
            $this->notifyPdvError('Esta venda já foi finalizada.');

            return false;
        }

        return true;
    }

    protected function marcarFinalizarPdvConcluido(): void
    {
        Cache::put($this->chaveFinalizarPdv().':ok', 1, now()->addMinutes(15));
    }

    protected function liberarTravaFinalizarPdv(): void
    {
        $lock = $this->finalizarTravaPdv;
        $this->finalizarTravaPdv = null;

        if ($lock !== null) {
            $lock->release();
        }
    }

    /**
     * Forma marcada "NFC-e (PDV)" com valor: transmite NFC-e sem perguntar Pedido vs NFC-e.
     */
    protected function exigeNfceAutomaticaPdv(): bool
    {
        return PdvFinalizarPagamentosHelper::exigeNfceAutomatica($this->finalizarPagamentos);
    }

    protected function resolverOperacaoFinalizarPdv(string $operacao): string
    {
        if ($this->nfe55F4DisponivelPdv()) {
            if ($this->exigeNfceAutomaticaPdv()
                || $operacao === PdvFinalizarOperacao::NFCE_TRANSMITIR
                || PdvFinalizarOperacao::isNfe55($operacao)) {
                return PdvFinalizarOperacao::NFE_55;
            }

            return $operacao;
        }

        if ($this->exigeNfceAutomaticaPdv()) {
            return PdvFinalizarOperacao::NFCE_TRANSMITIR;
        }

        return $operacao;
    }

    protected function operacaoFinalizarPermitidaPdv(string $operacao): bool
    {
        if (PdvFinalizarOperacao::operacaoPermitida($this->pdvConfig()->terminal(), $operacao)) {
            return true;
        }

        if (PdvFinalizarOperacao::isNfe55($operacao) && $this->nfe55F4DisponivelPdv()) {
            return true;
        }

        // Auto NFC-e pode transmitir mesmo sem botão F4 no terminal.
        return $operacao === PdvFinalizarOperacao::NFCE_TRANSMITIR
            && $this->exigeNfceAutomaticaPdv();
    }

    /**
     * @param  list<array{key: string, atalho: string, label: string, fiscal: bool, primary: bool}>  $botoes
     * @return list<array{key: string, atalho: string, label: string, fiscal: bool, primary: bool}>
     */
    protected function resolverPdvFinalizarOperacaoBotoes(array $botoes): array
    {
        if ($this->clienteFinalizarExigeNfe55()) {
            if ($this->terminalExibeF4Pdv()) {
                return $this->botoesFinalizarParaNfe55($botoes);
            }

            return $botoes;
        }

        if (! $this->exigeNfceAutomaticaPdv()) {
            return $botoes;
        }

        $atalho = EmpresaParametros::atalhoConcluirVenda();

        return [[
            'key' => PdvFinalizarOperacao::NFCE_TRANSMITIR,
            'atalho' => $atalho !== '' ? $atalho : 'F4',
            'label' => 'NFC-e',
            'fiscal' => true,
            'primary' => true,
        ]];
    }

    protected function resolverPdvFinalizarOperacaoUnica(?string $unica): ?string
    {
        if ($this->nfe55F4DisponivelPdv()) {
            if ($this->exigeNfceAutomaticaPdv() || $unica === null || PdvFinalizarOperacao::isFiscal((string) $unica)) {
                return PdvFinalizarOperacao::NFE_55;
            }

            return $unica;
        }

        if ($this->exigeNfceAutomaticaPdv()) {
            return PdvFinalizarOperacao::NFCE_TRANSMITIR;
        }

        return $unica;
    }

    protected function clienteFinalizarExigeNfe55(): bool
    {
        return PdvNfeModelo55::clienteExigeNfe55PorId(
            $this->finalizarClienteId ? (int) $this->finalizarClienteId : null
        );
    }

    protected function terminalExibeF4Pdv(): bool
    {
        return (bool) ($this->pdvConfig()->terminal()?->exibe_f4);
    }

    protected function nfe55F4DisponivelPdv(): bool
    {
        return $this->clienteFinalizarExigeNfe55() && $this->terminalExibeF4Pdv();
    }

    /**
     * @param  list<array{key: string, atalho: string, label: string, fiscal: bool, primary: bool}>  $botoes
     * @return list<array{key: string, atalho: string, label: string, fiscal: bool, primary: bool}>
     */
    protected function botoesFinalizarParaNfe55(array $botoes): array
    {
        if ($this->exigeNfceAutomaticaPdv()) {
            $atalho = EmpresaParametros::atalhoConcluirVenda();

            return [[
                'key' => PdvFinalizarOperacao::NFE_55,
                'atalho' => $atalho !== '' ? $atalho : 'F4',
                'label' => PdvNfeModelo55::LABEL_F4,
                'fiscal' => true,
                'primary' => true,
            ]];
        }

        $ajustados = [];

        foreach ($botoes as $botao) {
            if (($botao['key'] ?? '') === PdvFinalizarOperacao::NFCE_CONTINGENCIA
                || ($botao['key'] ?? '') === PdvFinalizarOperacao::FINALIZAR) {
                continue;
            }

            if (($botao['key'] ?? '') === PdvFinalizarOperacao::NFCE_TRANSMITIR) {
                $botao['key'] = PdvFinalizarOperacao::NFE_55;
                $botao['label'] = PdvNfeModelo55::LABEL_F4;
            }

            $ajustados[] = $botao;
        }

        return $ajustados;
    }

    protected function bloquearNfceParaClienteNfe55(string $operacao): ?string
    {
        if (! $this->clienteFinalizarExigeNfe55()) {
            return null;
        }

        if (PdvFinalizarOperacao::isFiscal($operacao)) {
            return PdvNfeModelo55::mensagemBloqueioNfce();
        }

        return null;
    }

    protected function validarClienteParaNfe55(): bool
    {
        $clienteId = (int) ($this->finalizarClienteId ?? 0);
        $cliente = $clienteId > 0 ? Person::query()->find($clienteId) : null;

        if (! PdvNfeModelo55::clienteExigeNfe55($cliente)) {
            $this->notifyPdvError('Selecione o cliente com CNPJ ou produtor rural com IE para emitir NF-e.');

            return false;
        }

        $faltando = NfeClienteCadastro::camposFaltantesDoCliente($cliente);

        if ($faltando !== []) {
            $this->notifyPdvError(
                'Cliente incompleto para NF-e.',
                implode(', ', $faltando).'. Complete o cadastro (F2 / +) antes de emitir.',
            );

            return false;
        }

        try {
            $empresa = $this->pdvConfig()->empresa();

            if ($empresa === null) {
                throw new \RuntimeException('Empresa não configurada.');
            }

            app(NfeVendaMercadoriaService::class)->cfopVendaParaCliente($empresa, $cliente);
        } catch (\Throwable $e) {
            $this->notifyPdvError('Não foi possível preparar a NF-e.', $e->getMessage());

            return false;
        }

        return true;
    }

    public function cancelFinalizarImprimir(): void
    {
        $this->finalizarConfirmImprimir = false;
        $this->finalizarOperacaoPendente = null;
        $this->dispatch('erp-pdv-hide-fiscal-progress');
    }

    public function confirmFinalizarImprimir(bool $imprimir): void
    {
        $operacao = $this->finalizarOperacaoPendente;

        $this->cancelFinalizarImprimir();

        if ($operacao === null) {
            return;
        }

        $this->executarFinalizarComOperacao($operacao, $imprimir);
    }

    public function confirmImprimirPosVenda(bool $imprimir): void
    {
        $vendaId = $this->pdvImprimirPosVendaId;

        $this->pdvConfirmImprimirPosVenda = false;
        $this->pdvImprimirPosVendaId = null;

        if ($imprimir && $vendaId) {
            // Pedido ou NFC-e: decide o cupom certo (fiscal vs não fiscal).
            $this->imprimirCupomPosVenda((int) $vendaId);
        }

        $this->dispatch('erp-pdv-focus-search');
        $this->dispatch('erp-pdv-caixa-opened');
    }

    protected function afterBoletoPosDocumentoFluxo(): void
    {
        if ($this->pdvImprimirPosVendaId) {
            $this->pdvConfirmImprimirPosVenda = true;
            $this->dispatch('erp-pdv-imprimir-pos-venda-opened');

            return;
        }

        $this->dispatch('erp-pdv-focus-search');
        $this->dispatch('erp-pdv-caixa-opened');
    }

    protected function executarFinalizarComOperacao(string $operacao, bool $imprimir): void
    {
        $operacao = $this->resolverOperacaoFinalizarPdv($operacao);

        if (! PdvFinalizarOperacao::isNfe55($operacao)
            && $this->bloquearOperacaoPdvComNfe55Indefinida('emitir')) {
            return;
        }

        if (! PdvFinalizarOperacao::isNfe55($operacao)
            && $this->vendaPdvAguardandoNfe55Atual() !== null) {
            $this->descartarVendaPdvAguardandoNfe55();

            if ($this->vendaPdvAguardandoNfe55Atual() !== null) {
                $this->notifyPdvError(
                    'Não é possível emitir outro documento desta venda.',
                    'A NF-e ainda tem situação fiscal indefinida ou já foi autorizada. Regularize a nota antes de continuar.',
                );

                return;
            }
        }

        if (PdvFinalizarOperacao::isNfe55($operacao)) {
            $this->executarFinalizarVendaNfe55();

            return;
        }

        if (PdvFinalizarOperacao::isFiscal($operacao)) {
            $this->executarFinalizarVendaNfce($operacao, $imprimir);

            return;
        }

        $this->executarFinalizarVendaPedido($imprimir);
    }

    protected function executarFinalizarVendaNfe55(): void
    {
        if (! $this->terminalExibeF4Pdv()) {
            $this->notifyPdvError('Operação não permitida para este terminal.');

            return;
        }

        if (! $this->validarClienteParaNfe55()) {
            return;
        }

        if ($this->retomarVendaPdvAguardandoNfe55()) {
            return;
        }

        $this->concluirVendaFinalizada(
            fiscal: true,
            nfceOperacao: PdvFinalizarOperacao::NFE_55,
            tituloNotificacao: 'Complete a NF-e modelo 55. A venda só será concluída após a transmissão.',
            imprimir: null,
            askPrintAfter: false,
        );
    }

    protected function validarPreCondicoesFinalizarVenda(): bool
    {
        if (! $this->caixaAberto || ! $this->caixaSessaoId || ! $this->cupomTemItens()) {
            return false;
        }

        if (! $this->vendedorDaVendaConfirmado()) {
            $this->notifyPdvError('Selecione o vendedor da venda.');

            return false;
        }

        if (! $this->validateFinalizarTotais()) {
            return false;
        }

        $total = $this->finalizarTotalVendaValor();

        if ($msg = $this->validaLimiteClienteFinalizar($total)) {
            $this->notifyPdvError($msg);

            return false;
        }

        $cpfNota = trim($this->finalizarForm['cpf_nota'] ?? '');

        if ($msg = (new PdvNotaClienteService())->validaDocumentoCpfNota($cpfNota)) {
            $this->notifyPdvError($msg);

            return false;
        }

        if ($msg = $this->validaPagamentosFinalizar()) {
            $this->notifyPdvError($msg);

            return false;
        }

        if (! $this->ensureTabelaPrazoCrediario()) {
            return false;
        }

        if ($msg = $this->validaTabelaPrazoFinalizar()) {
            $this->notifyPdvError($msg);

            return false;
        }

        if (! $this->ensureCartaoCanhoto()) {
            return false;
        }

        if ($msg = $this->validaCartaoCanhotoFinalizar()) {
            $this->notifyPdvError($msg);

            return false;
        }

        if (! $this->ensureSuperTefCreditoParcelas()) {
            $this->dispatch('erp-pdv-hide-fiscal-progress');

            return false;
        }

        $restante = $this->finalizarValorRestanteValor();

        if ($restante > 0) {
            if ($this->finalizarTotalPagoValor() <= 0) {
                $this->notifyPdvError('Informe o meio de pagamento.');
            } else {
                $this->notifyPdvError(
                    'Pagamento incompleto.',
                    'Valor restante: R$ ' . ErpMoney::formatBr($restante),
                );
            }

            return false;
        }

        if (! $this->ensureSuperTefPdv()) {
            $this->dispatch('erp-pdv-hide-fiscal-progress');

            return false;
        }

        if ($msg = $this->validaSuperTefFinalizar()) {
            $this->notifyPdvError($msg);

            return false;
        }

        if (! $this->ensurePixQrcodePdv()) {
            $this->dispatch('erp-pdv-hide-fiscal-progress');

            return false;
        }

        if ($msg = $this->validaPixQrcodeFinalizar()) {
            $this->notifyPdvError($msg);

            return false;
        }

        if ($msg = $this->validaEstoqueCupomFinalizar()) {
            $this->notifyPdvError($msg);

            return false;
        }

        return true;
    }

    /**
     * Revalida o estoque do cupom no momento do finalize (quando o bloqueio
     * de estoque negativo estiver ativo). Evita fechar venda se o saldo
     * mudou desde a inclusão do item.
     */
    protected function validaEstoqueCupomFinalizar(): ?string
    {
        if (! $this->pdvConfig()->bloquearEstoqueNegativo()) {
            return null;
        }

        $agregado = [];

        foreach ($this->cupomItens as $item) {
            $productId = (int) ($item['product_id'] ?? 0);

            if ($productId <= 0) {
                continue;
            }

            $gradeId = (int) ($item['product_grade_id'] ?? 0);
            $key = $productId.'|'.$gradeId;
            $agregado[$key] = [
                'product_id' => $productId,
                'product_grade_id' => $gradeId > 0 ? $gradeId : null,
                'quantidade' => round(($agregado[$key]['quantidade'] ?? 0) + (float) ($item['quantidade'] ?? 0), 3),
            ];
        }

        $validator = $this->pdvItemValidator();

        foreach ($agregado as $row) {
            $product = Product::query()->find($row['product_id']);

            if (! $product) {
                return 'Produto do cupom não encontrado para validar estoque.';
            }

            if ($msg = $validator->validaEstoque(
                $product,
                (float) $row['quantidade'],
                $row['product_grade_id'],
                $this->pdvEstoqueId ? (int) $this->pdvEstoqueId : null,
            )) {
                $desc = trim((string) ($product->descricao ?? $product->codigo ?? 'produto'));

                return $msg.' ('.$desc.')';
            }
        }

        return null;
    }

    protected function executarFinalizarVendaPedido(bool $imprimir = true, bool $askPrintAfter = false): void
    {
        // Se o caller não pediu askPrintAfter, ainda respeita "Perguntar Imprimir" do terminal.
        if (! $askPrintAfter) {
            $askPrintAfter = PdvFinalizarOperacao::solicitaConfirmacaoImpressaoApos(
                PdvFinalizarOperacao::PEDIDO,
                $this->pdvConfig()->perguntarImprimir(),
            );
        }

        $imprimirCallback = null;

        if ($imprimir && ! $askPrintAfter) {
            $imprimirCallback = function (int $vendaId): void {
                $this->imprimirCupomPosVenda($vendaId);
            };
        }

        $this->concluirVendaFinalizada(
            fiscal: false,
            nfceOperacao: null,
            tituloNotificacao: 'Pedido finalizado.',
            imprimir: $imprimirCallback,
            askPrintAfter: $askPrintAfter,
        );
    }

    protected function executarFinalizarVendaNfce(string $operacao, bool $imprimir = true): void
    {
        $empresa = $this->pdvConfig()->empresa();

        if ($empresa === null) {
            $this->dispatch('erp-pdv-hide-fiscal-progress');
            $this->notifyPdvError('Empresa não configurada para emissão fiscal.');

            return;
        }

        $parametros = \App\Models\VendasParametro::forEmpresa((int) $empresa->id);
        $builder = new \App\Support\Fiscal\PdvNfceFiscalPayloadBuilder();
        $motivos = $builder->motivosBloqueioEmissaoReal($parametros, $empresa, $operacao);

        if ($motivos !== []) {
            $this->dispatch('erp-pdv-hide-fiscal-progress');
            $this->notifyPdvError(
                'NFC-e real não configurada.',
                implode(' ', $motivos).' Cupom simulado foi desativado.',
            );

            return;
        }

        $askPrintAfter = PdvFinalizarOperacao::solicitaConfirmacaoImpressaoApos(
            $operacao,
            $this->pdvConfig()->perguntarImprimir(),
        );
        $imprimirCallback = null;

        if ($imprimir && ! $askPrintAfter) {
            $imprimirCallback = function (int $vendaId): void {
                $this->imprimirNfceCupomPosVenda($vendaId, $this->pdvConfig()->viasImpressao());
            };
        }

        $this->concluirVendaFinalizada(
            fiscal: true,
            nfceOperacao: $operacao,
            tituloNotificacao: PdvNfceFiscalMensagens::PDV_VENDA_CONCLUIDA,
            imprimir: $imprimirCallback,
            askPrintAfter: $askPrintAfter,
        );
    }

    /**
     * @param  (callable(int): void)|null  $imprimir
     */
    protected function concluirVendaFinalizada(
        bool $fiscal,
        ?string $nfceOperacao,
        string $tituloNotificacao,
        ?callable $imprimir,
        bool $askPrintAfter = false,
    ): void {
        if (! $fiscal || blank($nfceOperacao) || PdvFinalizarOperacao::isNfe55((string) $nfceOperacao)) {
            $this->executarConclusaoVendaFinalizada($fiscal, $nfceOperacao, $tituloNotificacao, $imprimir, $askPrintAfter);

            return;
        }

        $this->pdvNfceTempos = new \App\Support\Fiscal\NfceTransmissaoTempos();
        $this->pdvNfceTemposEtapaFinal = 'validacoes_pdv';
        $this->pdvNfceTemposContexto = [
            'operacao' => (string) $nfceOperacao,
            'itens' => count($this->cupomItens),
            'resultado' => 'nao_finalizada',
        ];

        try {
            $this->executarConclusaoVendaFinalizada($fiscal, $nfceOperacao, $tituloNotificacao, $imprimir, $askPrintAfter);
        } finally {
            $this->pdvNfceTempos->marcar($this->pdvNfceTemposEtapaFinal);
            $this->pdvNfceTempos->registrar($this->pdvNfceTemposContexto);
            $this->pdvNfceTempos = null;
            $this->pdvNfceTemposContexto = [];
        }
    }

    private function marcarTemposNfce(string $resultado, ?\App\Models\PdvVendaNfce $nfce, ?\Throwable $erro = null): void
    {
        if ($this->pdvNfceTempos === null) {
            return;
        }

        $this->pdvNfceTempos->marcar($this->pdvNfceTempos->etapaFiscalAtual());
        $this->pdvNfceTemposEtapaFinal = 'preparar_resposta';
        $this->pdvNfceTemposContexto['resultado'] = $resultado;

        $pdvVendaId = (int) ($this->pdvNfceTemposContexto['pdv_venda_id'] ?? 0);
        if ($nfce === null && $pdvVendaId > 0) {
            $nfce = \App\Models\PdvVendaNfce::query()->where('pdv_venda_id', $pdvVendaId)->first(['id', 'status']);
        }

        if ($nfce !== null) {
            $this->pdvNfceTemposContexto['nfce_id'] = (int) $nfce->id;
            $this->pdvNfceTemposContexto['status'] = (string) $nfce->status;
        }

        if ($erro !== null) {
            $this->pdvNfceTemposContexto['erro'] = class_basename($erro);

            if ($erro instanceof FiscalEngineException && filled($erro->sefazCodigo)) {
                $this->pdvNfceTemposContexto['cstat'] = (string) $erro->sefazCodigo;
            }
        }
    }

    /**
     * @param  (callable(int): void)|null  $imprimir
     */
    private function executarConclusaoVendaFinalizada(
        bool $fiscal,
        ?string $nfceOperacao,
        string $tituloNotificacao,
        ?callable $imprimir,
        bool $askPrintAfter,
    ): void {
        $formaPagamento = $this->resolveFormaPagamentoPrincipal();
        $observacoes = trim($this->finalizarForm['informacoes_adicionais'] ?? '');
        $cpfNota = trim($this->finalizarForm['cpf_nota'] ?? '');
        $subtotal = $this->finalizarSubtotalValor();
        $desconto = $this->finalizarDescontoValor();
        $acrescimo = $this->finalizarAcrescimoValor();
        $total = $this->finalizarTotalVendaValor();
        $troco = $this->finalizarTrocoValor();
        $dinheiroRow = collect($this->finalizarPagamentos)->firstWhere('forma', 'DINHEIRO');
        $dinheiro = ErpMoney::parseBr(is_array($dinheiroRow) ? ($dinheiroRow['valor'] ?? '0') : '0');
        $vendaId = null;
        $contasReceberCriadas = [];
        $nfceSimulada = false;
        $nfceContingencia = false;
        $emitirNfceAposCommit = $fiscal
            && filled($nfceOperacao)
            && PdvFinalizarOperacao::isFiscal((string) $nfceOperacao);
        $abrirNfe55AposCommit = PdvFinalizarOperacao::isNfe55((string) $nfceOperacao);

        // CPF na nota: se o operador escolheu cliente e o campo ficou vazio, usa o CPF do cadastro.
        if ($cpfNota === '' && $this->finalizarClienteId) {
            $cliente = Person::query()->find((int) $this->finalizarClienteId);
            if ($cliente) {
                $extraido = PdvNotaClienteService::extrairCpfParaNota(
                    $cliente->cpf_cnpj,
                    $cliente->pessoa_tipo,
                );
                if (filled($extraido)) {
                    $cpfNota = trim((string) $extraido);
                }
            }
        }

        try {
            $clienteFinalizar = $this->finalizarClienteId
                ? Person::query()->find((int) $this->finalizarClienteId)
                : Person::resolveConsumidorFinal();

            foreach ($this->finalizarPagamentos as $pagamentoGuard) {
                if (ErpMoney::parseBr($pagamentoGuard['valor'] ?? '0') <= 0) {
                    continue;
                }

                ConsumidorFinalGuard::assertPagamentoPermitido($clienteFinalizar, $pagamentoGuard);
            }
        } catch (\DomainException $e) {
            Notification::make()
                ->title($e->getMessage())
                ->warning()
                ->send();

            return;
        }

        try {
            $empresaPdv = (int) (\App\Support\Erp\ErpContext::currentEmpresaId() ?? 0);
            app(\App\Support\Erp\Financeiro\CaixaAbertoGuard::class)
                ->assertPodeFinalizarVenda($empresaPdv > 0 ? $empresaPdv : null);
        } catch (\InvalidArgumentException $e) {
            Notification::make()
                ->title($e->getMessage())
                ->danger()
                ->send();

            return;
        }

        $this->pdvNfceTempos?->marcar('validacoes_pdv');
        $this->pdvNfceTemposEtapaFinal = 'transacao_venda';

        try {
            DB::transaction(function () use ($fiscal, $nfceOperacao, $formaPagamento, $total, $subtotal, $desconto, $acrescimo, $observacoes, $cpfNota, $troco, $dinheiro, $abrirNfe55AposCommit, &$vendaId, &$contasReceberCriadas): void {
            if (! $this->exigirSessaoUnicaDoCaixa(true)) {
                $texto = trim(($this->caixaBloqueioTitulo ?? '').' '.implode(' ', $this->caixaBloqueioLinhas));

                throw new \RuntimeException($texto !== '' ? $texto : 'Caixa não disponível neste terminal.');
            }

            $empresaPdvTx = (int) (\App\Support\Erp\ErpContext::currentEmpresaId() ?? 0);
            app(\App\Support\Erp\Financeiro\CaixaAbertoGuard::class)
                ->assertPodeFinalizarVenda($empresaPdvTx > 0 ? $empresaPdvTx : null);
            $numero = PdvVenda::nextNumero($this->caixaSessaoId);
            $docSaida = 'PDV-' . str_pad((string) $numero, 6, '0', STR_PAD_LEFT);
            $stockService = new \App\Support\Erp\Pdv\PdvStockService();
            $orcamentoId = session('erp.pdv.orcamento_id');
            $pedidoOrigemId = (int) session('erp.pdv.venda_id', 0);
            // Documento importado: lock de linha + revalidação impede faturar duas vezes.
            $orcamentoImportado = filled($orcamentoId) ? $this->travarOrcamentoImportado((int) $orcamentoId) : null;
            $pedidoOrigem = $pedidoOrigemId > 0 ? $this->travarPedidoImportado($pedidoOrigemId) : null;
            $personId = $this->finalizarClienteId;
            if ($personId === null && $cpfNota !== '') {
                $resolvido = \App\Support\Erp\Nfce\NfceConsumidorIdentificado::findByCpf($cpfNota);
                if ($resolvido !== null) {
                    $personId = (int) $resolvido->id;
                }
            }

            $mesaAtual = PdvMesaSessao::atual();
            $mesaNumero = ($mesaAtual !== null && (int) ($mesaAtual['numero'] ?? 0) > 0)
                ? (int) $mesaAtual['numero']
                : null;

            $vendedorGravar = $this->vendedorParaGravarNaVenda();

            $venda = PdvVenda::query()->create([
                'pdv_caixa_sessao_id' => $this->caixaSessaoId,
                'user_id' => Auth::id(),
                'orcamento_id' => filled($orcamentoId) ? (int) $orcamentoId : null,
                'person_id' => $personId,
                'cpf_nota' => $cpfNota !== '' ? $cpfNota : null,
                'vendedor_id' => $vendedorGravar['id'],
                'vendedor_nome' => $vendedorGravar['nome'],
                'numero' => $numero,
                'pdv_mesa_numero' => $mesaNumero,
                'subtotal' => $subtotal,
                'desconto' => $desconto,
                'acrescimo' => $acrescimo,
                'total' => $total,
                'forma_pagamento' => $formaPagamento,
                'fiscal' => $fiscal,
                'nfce_operacao' => $nfceOperacao,
                'observacoes' => $observacoes !== '' ? $observacoes : null,
                'troco' => $troco,
                'dinheiro' => $dinheiro,
                'situacao' => $abrirNfe55AposCommit ? PdvNfeModelo55::SITUACAO_AGUARDANDO_NFE : 'F',
                'fechado_em' => $abrirNfe55AposCommit ? null : now(),
                'aberto_em' => $this->resolveCupomIniciadoEm(),
            ]);

            if (! $abrirNfe55AposCommit) {
                $this->baixarMesaNaVenda((int) $venda->id);
            }

            foreach ($this->cupomItens as $item) {
                $composicaoSelecao = \App\Support\Erp\Pdv\PdvComposicaoSelecao::fromArray($item);
                $composicaoJson = ($composicaoSelecao->removidos !== [] || $composicaoSelecao->adicionais !== [])
                    ? json_encode($composicaoSelecao->toArray(), JSON_UNESCAPED_UNICODE)
                    : null;

                $custoSnap = [];
                $productIdItem = isset($item['product_id']) ? (int) $item['product_id'] : 0;
                if ($productIdItem > 0
                    && \App\Support\Erp\Dre\VendaItemCustoHistorico::tabelaTemCusto('pdv_venda_itens')
                ) {
                    $custoSnap = \App\Support\Erp\Dre\VendaItemCustoHistorico::snapshot(
                        $productIdItem,
                        (float) ($item['quantidade'] ?? 1),
                        (int) (\App\Support\Erp\ErpContext::currentEmpresaId() ?? 0) ?: null,
                    );
                }

                $pdvItem = PdvVendaItem::query()->create([
                    'pdv_venda_id' => $venda->id,
                    'product_id' => $item['product_id'] ?? null,
                    'product_grade_id' => $item['product_grade_id'] ?? null,
                    'product_serial_id' => $item['product_serial_id'] ?? null,
                    'codigo' => $item['codigo'] ?? null,
                    'descricao' => $item['descricao'] ?? '',
                    'unidade' => $item['unidade'] ?? 'UN',
                    'observacao' => filled($item['obs'] ?? null) ? (string) $item['obs'] : null,
                    'composicao_json' => $composicaoJson,
                    'quantidade' => $item['quantidade'] ?? 1,
                    'preco_unitario' => $item['preco'] ?? 0,
                    'desconto' => round((float) ($item['desconto'] ?? 0), 2),
                    'acrescimo' => round((float) ($item['acrescimo'] ?? 0), 2),
                    'total' => $item['total'] ?? 0,
                    ...$custoSnap,
                ]);

                if (! $abrirNfe55AposCommit && filled($item['product_id'] ?? null)) {
                    $product = Product::query()->find($item['product_id']);

                    if ($product) {
                        $stockService->baixaItemVenda(
                            $product,
                            (float) ($item['quantidade'] ?? 1),
                            isset($item['product_grade_id']) ? (int) $item['product_grade_id'] : null,
                            isset($item['product_serial_id']) ? (int) $item['product_serial_id'] : null,
                            $docSaida,
                            $this->pdvEstoqueId ? (int) $this->pdvEstoqueId : null,
                            null,
                            new \App\Support\Erp\EstoqueMovimentacaoContext(
                                tipo: \App\Models\EstoqueMovimentacao::TIPO_VENDA,
                                empresaId: \App\Support\Erp\ErpContext::currentEmpresaId(),
                                origemTipo: 'pdv_venda',
                                origemId: (int) $venda->id,
                                origemNumero: (string) $numero,
                            ),
                            'pdv_venda_item',
                            (int) $pdvItem->id,
                            $composicaoSelecao,
                        );
                    }
                }
            }

            foreach ($this->finalizarPagamentos as $pagamentoIdx => $pagamento) {
                $valor = ErpMoney::parseBr($pagamento['valor'] ?? '0');

                if ($valor <= 0) {
                    continue;
                }

                $payload = [
                    'pdv_venda_id' => $venda->id,
                    'forma' => $pagamento['forma'],
                    'valor' => $valor,
                ];

                if (PdvFinalizarPagamentosHelper::isFormaSuperTef($pagamento)) {
                    $tef = $this->finalizarSuperTefPayload();
                    if ($tef !== null) {
                        $payload['cartao_nsu'] = $tef['nsu'];
                        $payload['cartao_autorizacao'] = $tef['autorizacao'];
                        $payload['cartao_maquininha'] = $tef['maquininha'];
                        $payload['cartao_bandeira'] = $tef['bandeira'];
                        $parcelas = (int) ($tef['parcelas'] ?? 1);
                        $payload['cartao_parcela'] = max(1, $parcelas).'x';
                    }
                } elseif (PdvFinalizarPagamentosHelper::precisaCanhotoPosManual($pagamento)) {
                    $canhoto = $this->finalizarCartaoCanhotoPayload();
                    if ($canhoto !== null) {
                        $qtd = count($canhoto['dias'] ?? []);
                        $payload['cartao_nsu'] = ($canhoto['nsu'] ?? '') !== '' ? $canhoto['nsu'] : null;
                        $payload['cartao_autorizacao'] = ($canhoto['autorizacao'] ?? '') !== '' ? $canhoto['autorizacao'] : null;
                        $payload['cartao_maquininha'] = ($canhoto['maquininha'] ?? '') !== '' ? $canhoto['maquininha'] : null;
                        $payload['cartao_bandeira'] = ($canhoto['bandeira'] ?? '') !== '' ? $canhoto['bandeira'] : null;
                        $payload['cartao_parcela'] = $qtd > 0 ? $qtd.'x' : null;

                        $taxaSnap = is_array($canhoto['taxa'] ?? null) ? $canhoto['taxa'] : null;
                        if ($taxaSnap !== null && \Illuminate\Support\Facades\Schema::hasColumn('pdv_venda_pagamentos', 'cartao_taxa_percentual')) {
                            $cadastrada = (bool) ($taxaSnap['cadastrada'] ?? false);
                            $payload['cartao_taxa_origem'] = (string) ($taxaSnap['origem'] ?? \App\Support\Erp\Pdv\CartaoTaxaCalculoService::ORIGEM_NAO_CADASTRADA);
                            if ($cadastrada) {
                                $payload['cartao_taxa_percentual'] = (float) ($taxaSnap['taxa_percentual'] ?? 0);
                                $payload['cartao_taxa_valor'] = (float) ($taxaSnap['valor_taxa'] ?? 0);
                                $payload['cartao_valor_liquido'] = (float) ($taxaSnap['valor_liquido'] ?? 0);
                            } else {
                                $payload['cartao_taxa_percentual'] = null;
                                $payload['cartao_taxa_valor'] = null;
                                $payload['cartao_valor_liquido'] = null;
                            }

                            if (\Illuminate\Support\Facades\Schema::hasColumn('pdv_venda_pagamentos', 'cartao_taxa_repassada')) {
                                $repassada = (bool) ($taxaSnap['repassada'] ?? false);
                                $payload['cartao_taxa_repassada'] = $repassada;
                                $payload['cartao_taxa_repasse_valor'] = $repassada
                                    ? (float) ($taxaSnap['repasse_valor'] ?? 0)
                                    : null;
                            }
                        }
                    }
                } elseif (PdvFinalizarPagamentosHelper::precisaParcelasCarne($pagamento)) {
                    $qtd = count($this->finalizarTabelaPrazoDiasList() ?? []);
                    if ($qtd > 1) {
                        $payload['cartao_parcela'] = $qtd.'x';
                    }
                }

                $pagRow = PdvVendaPagamento::query()->create($payload);
                if (PdvFinalizarPagamentosHelper::isFormaSuperTef($pagamento)) {
                    $this->vincularSuperTefAposVenda((int) $venda->id, (int) $pagRow->id);
                }

                if (
                    PdvFinalizarPagamentosHelper::isFormaPixGerarQrcodePdv($pagamento)
                    && (int) ($this->finalizarPixCobrancaId ?? 0) > 0
                ) {
                    $this->finalizarPagamentos[$pagamentoIdx]['pdv_venda_pagamento_id'] = (int) $pagRow->id;

                    if (! $abrirNfe55AposCommit) {
                        app(\App\Support\Pix\PixPdvLivroCaixaService::class)->vincularELancar(
                            (int) $this->finalizarPixCobrancaId,
                            $venda,
                            $pagRow,
                        );
                    }
                }
            }

            if ($abrirNfe55AposCommit) {
                $vendaId = $venda->id;

                return;
            }

            $this->consumirCreditoClienteDaVenda($venda, $personId ? (int) $personId : null, (string) $numero);

            $contasReceberCriadas = (new \App\Support\Erp\Pdv\PdvVendaFinanceiroService())->gerarContasReceber(
                $venda,
                $this->finalizarClienteId,
                $this->finalizarPagamentos,
                $this->finalizarTabelaPrazoDiasList(),
                $this->finalizarCartaoCanhotoPayload(),
                $this->finalizarParcelasChequeNumerosList(),
            );

            (new \App\Support\Erp\Pdv\PdvCaixaMovimentoService($this->pdvConfig()))->registrarEntradasVenda(
                $this->caixaSessaoId,
                $venda,
                $this->finalizarPagamentos,
                $troco,
            );

            $venda->load('itens');
            $retaguardaVenda = (new \App\Support\Erp\Pdv\PdvVendaRetaguardaMirrorService())->espelhar($venda, $pedidoOrigem);

            $orcamentoImportado?->update(['status' => Orcamento::STATUS_IMPORTADO]);

            if (filled($orcamentoId)) {
                (new \App\Support\VendasInternas\VendasInternasPdvHookService())
                    ->onVendaPdvFinalizada((int) $orcamentoId, (int) $retaguardaVenda->id);
            }

            (new \App\Support\Logistica\LogisticaVendaHookService())
                ->onVendaFechada($retaguardaVenda, \App\Models\Entrega::ORIGEM_PDV);

            $vendaId = $venda->id;
        });
        } catch (\Throwable $e) {
            $this->pdvNfceTemposContexto['resultado'] = 'falha_venda';
            $this->pdvNfceTemposContexto['erro'] = class_basename($e);

            $this->dispatch('erp-pdv-hide-fiscal-progress');

            Notification::make()
                ->title('Não foi possível finalizar a venda')
                ->body($e->getMessage())
                ->danger()
                ->persistent()
                ->send();

            return;
        }

        $this->pdvNfceTempos?->marcar('transacao_venda');
        $this->pdvNfceTemposEtapaFinal = 'recarregar_venda';
        $this->pdvNfceTemposContexto['pdv_venda_id'] = (int) $vendaId;

        if ($abrirNfe55AposCommit && $vendaId) {
            $this->guardarSnapshotFinalizarNfe55((int) $vendaId);
            $this->closePdvModal();

            Notification::make()
                ->title($tituloNotificacao)
                ->body('Total: R$ '.ErpMoney::formatBr($total).' — '.$formaPagamento)
                ->success()
                ->send();

            $this->dispatch('erp-pdv-hide-fiscal-progress');
            $this->abrirOverlayNfePdv((int) $vendaId);

            return;
        }

        $this->persistirPdvUltimoResumoVenda(
            $total,
            $dinheiro,
            $troco,
        );

        if ($dinheiro > 0.0001) {
            $this->abrirGavetaAutomatica();
        }

        // HTTP SEFAZ fora da transaction: evita NFC-e autorizada + rollback local.
        if ($emitirNfceAposCommit && $vendaId) {
            try {
                $vendaFiscal = PdvVenda::query()
                    ->with(['itens', 'pagamentos', 'person'])
                    ->find($vendaId);

                if ($vendaFiscal) {
                    $nfce = (new PdvVendaNfceService())->registrar(
                        $vendaFiscal,
                        $this->pdvConfig()->empresa(),
                        (string) $nfceOperacao,
                        $this->pdvNfceTempos?->progresso(),
                        fechamentoPdv: true,
                    );
                    $nfceSimulada = $nfce->simulada;
                    // Só "concluída" com autorização SEFAZ (ou simulada). Pendente/rejeitada/contingência = mensagem curta.
                    $nfceContingencia = ! $nfce->simulada && $nfce->status !== \App\Models\PdvVendaNfce::STATUS_AUTORIZADA;
                    $this->marcarTemposNfce('emitida', $nfce);
                }
            } catch (FiscalEngineException $e) {
                $this->marcarTemposNfce('pendente', null, $e);
                $this->dispatch('erp-pdv-hide-fiscal-progress');
                $this->avancarNumeroNfceAposDuplicidade($e);

                $this->encerrarEsperaAtivaAposVenda($vendaId ? (int) $vendaId : null);
                $this->finalizarUiAposNfcePendente(
                    $vendaId ? (int) $vendaId : null,
                    $e,
                    $askPrintAfter,
                    $imprimir,
                );

                return;
            } catch (\Throwable $e) {
                $this->marcarTemposNfce('pendente', null, $e);
                $this->dispatch('erp-pdv-hide-fiscal-progress');

                $this->encerrarEsperaAtivaAposVenda($vendaId ? (int) $vendaId : null);
                $this->finalizarUiAposNfcePendente(
                    $vendaId ? (int) $vendaId : null,
                    $e,
                    $askPrintAfter,
                    $imprimir,
                );

                return;
            }
        }

        $this->encerrarEsperaAtivaAposVenda($vendaId ? (int) $vendaId : null);

        // Abre Sim/Não ANTES de fechar o finalizar — assim o morph já inclui o modal.
        if ($askPrintAfter && $vendaId) {
            $this->pdvImprimirPosVendaId = (int) $vendaId;
            $this->pdvConfirmImprimirPosVenda = true;
        }

        $this->limparCupom();
        $this->closePdvModal();

        if ($abrirNfe55AposCommit && $vendaId) {
            Notification::make()
                ->title($tituloNotificacao)
                ->body('Total: R$ '.ErpMoney::formatBr($total).' — '.$formaPagamento)
                ->success()
                ->send();

            $this->dispatch('erp-pdv-hide-fiscal-progress');
            $this->abrirOverlayNfePdv((int) $vendaId);

            return;
        }

        if ($fiscal) {
            $msg = PdvNfceFiscalMensagens::mensagemPdvAposVenda(
                $nfceContingencia ? 'pendente' : 'autorizada'
            );
            $n = Notification::make()->title($msg['titulo']);
            if ($nfceContingencia) {
                $n->warning();
            } else {
                $n->success();
            }
            $n->send();
        } else {
            Notification::make()
                ->title($tituloNotificacao)
                ->body('Total: R$ '.ErpMoney::formatBr($total).' — '.$formaPagamento)
                ->success()
                ->send();
        }

        $this->dispatch('erp-pdv-hide-fiscal-progress');

        if ($vendaId && $imprimir !== null) {
            $imprimir((int) $vendaId);
        }

        if ($this->offerEmitirBoletosPosDocumento($contasReceberCriadas)) {
            // Mantém pdvImprimirPosVendaId; afterBoletoPosDocumentoFluxo reabre o Sim/Não.
            $this->pdvConfirmImprimirPosVenda = false;
            $this->dispatch('erp-pdv-focus-search');
            $this->dispatch('erp-pdv-caixa-opened');

            return;
        }

        if ($askPrintAfter && $vendaId) {
            $this->pdvConfirmImprimirPosVenda = true;
            $this->dispatch('erp-pdv-hide-fiscal-progress');
            $this->dispatch('erp-pdv-imprimir-pos-venda-opened');
            $this->js(<<<'JS'
                queueMicrotask(() => {
                    try {
                        document.querySelectorAll('.erp-pdv-fiscal-progress').forEach((el) => {
                            el.classList.remove('is-visible');
                            el.setAttribute('aria-busy', 'false');
                        });
                    } catch (e) {}
                    const nao = document.getElementById('erp-pdv-imprimir-pos-venda-nao');
                    nao?.focus();
                });
            JS);

            return;
        }

        // Sempre devolve o operador para o Código, pronto para a próxima venda.
        $this->dispatch('erp-pdv-focus-search');
        $this->dispatch('erp-pdv-caixa-opened');
    }

    public function cupomTotalValor(): float
    {
        return round(collect($this->cupomItens)->sum(fn (array $item): float => (float) ($item['total'] ?? 0)), 2);
    }

    public function getCupomTotalProperty(): string
    {
        // Com hot path, o bip grava só na sessão e $cupomItens pode estar defasado entre requisições.
        if ($this->pdvHotPathEnabled ?? false) {
            $stored = session('erp.pdv.cupom', []);
            $itens = is_array($stored) ? $stored : [];

            return ErpMoney::formatBr(round(collect($itens)->sum(
                fn ($item): float => is_array($item) ? (float) ($item['total'] ?? 0) : 0.0
            ), 2));
        }

        return ErpMoney::formatBr($this->cupomTotalValor());
    }

    public function getSelectedSearchResultProperty(): ?array
    {
        if ($this->selectedSearchIndex === null || ! isset($this->pdvSearchResults[$this->selectedSearchIndex])) {
            return null;
        }

        return $this->pdvSearchResults[$this->selectedSearchIndex];
    }

    public function getCupomItemSelecionadoProperty(): ?array
    {
        if ($this->selectedCupomIndex === null || ! isset($this->cupomItens[$this->selectedCupomIndex])) {
            return null;
        }

        return $this->cupomItens[$this->selectedCupomIndex];
    }

    public function getCupomItemQtdProperty(): string
    {
        $item = $this->cupomItemSelecionado;

        if (! $item) {
            return '0';
        }

        $qtd = (float) ($item['quantidade'] ?? 0);

        return fmod($qtd, 1.0) === 0.0
            ? (string) (int) $qtd
            : ErpMoney::formatBr($qtd, 3);
    }

    public function getCupomItemPrecoProperty(): string
    {
        $item = $this->cupomItemSelecionado;

        if (! $item) {
            return ErpMoney::formatBr(0);
        }

        return ErpMoney::formatBr($item['preco'] ?? 0);
    }

    public function getCupomItemTotalProperty(): string
    {
        $item = $this->cupomItemSelecionado;

        if (! $item) {
            return ErpMoney::formatBr(0);
        }

        return ErpMoney::formatBr($item['total'] ?? 0);
    }

    public function getPdvLaunchItemTotalProperty(): string
    {
        $quantidade = $this->parsePdvLaunchQtd();
        $preco = ErpMoney::parseBr($this->pdvLaunchPreco, 2);

        return ErpMoney::formatBr(round($quantidade * $preco, 2));
    }

    public function formatCupomQuantidade(float $quantidade): string
    {
        return fmod($quantidade, 1.0) === 0.0
            ? (string) (int) $quantidade
            : number_format($quantidade, 3, ',', '');
    }

    protected function syncPdvPreviewFotoForProduct(?Product $product): void
    {
        $this->pdvPreviewFotoUrl = $product?->fotoUrl();
        $this->pdvPreviewProductName = $product
            ? mb_strtoupper(trim((string) $product->descricao), 'UTF-8')
            : null;
    }

    protected function syncPdvPreviewFotoFromSearchSelection(): void
    {
        if (! $this->pdvEmConsulta) {
            return;
        }

        $row = $this->selectedSearchResult;
        $productId = isset($row['product_id']) ? (int) $row['product_id'] : null;

        if (! $productId) {
            $this->pdvPreviewFotoUrl = null;
            $this->pdvPreviewProductName = null;

            return;
        }

        $this->syncPdvPreviewFotoForProduct(Product::query()->find($productId));
    }

    protected function syncPdvPreviewFotoFromCupomSelection(): void
    {
        if ($this->pdvEmConsulta) {
            return;
        }

        // Sem seleção manual: não apaga a foto do último lançamento.
        if (! $this->pdvMostrarDetalheItem) {
            return;
        }

        $item = $this->cupomItemSelecionado;
        $productId = isset($item['product_id']) ? (int) $item['product_id'] : null;

        if (! $productId) {
            return;
        }

        $this->syncPdvPreviewFotoForProduct(Product::query()->find($productId));
    }

    /**
     * Venda já gravada; NFC-e falhou/pendente. Ainda pergunta impressão (cupom com EMITIDA EM CONTINGÊNCIA).
     *
     * @param  (callable(int): void)|null  $imprimir
     */
    protected function finalizarUiAposNfcePendente(
        ?int $pdvVendaId,
        \Throwable $exception,
        bool $askPrintAfter,
        ?callable $imprimir,
    ): void {
        if ($askPrintAfter && $pdvVendaId) {
            $this->pdvImprimirPosVendaId = $pdvVendaId;
            $this->pdvConfirmImprimirPosVenda = true;
        }

        $this->limparCupom();
        $this->closePdvModal();

        $nfce = $pdvVendaId ? PdvVenda::query()->with('nfce')->find($pdvVendaId)?->nfce : null;
        $this->notificarPdvVendaGravadaNfcePendente($pdvVendaId, $exception, $nfce, $askPrintAfter);

        // Emissão normal pendente acabou de ser consultada sem autorização: DANFE só depois de recuperá-la.
        if ($pdvVendaId && $imprimir !== null && ! NfceImpressaoFiscal::emissaoNormalPendente($nfce)) {
            $imprimir($pdvVendaId);
        }

        if ($askPrintAfter && $pdvVendaId) {
            $this->pdvConfirmImprimirPosVenda = true;
            $this->dispatch('erp-pdv-hide-fiscal-progress');
            $this->dispatch('erp-pdv-imprimir-pos-venda-opened');
            $this->js(<<<'JS'
                queueMicrotask(() => {
                    try {
                        document.querySelectorAll('.erp-pdv-fiscal-progress').forEach((el) => {
                            el.classList.remove('is-visible');
                            el.setAttribute('aria-busy', 'false');
                        });
                    } catch (e) {}
                    document.getElementById('erp-pdv-imprimir-pos-venda-nao')?.focus();
                });
            JS);

            return;
        }

        $this->dispatch('erp-pdv-focus-search');
        $this->dispatch('erp-pdv-caixa-opened');
    }

    /**
     * Venda já gravada; NFC-e falhou. Operador vê texto curto; detalhe fica no log/gestão NFC-e.
     */
    protected function notificarPdvVendaGravadaNfcePendente(
        ?int $pdvVendaId,
        \Throwable $exception,
        ?PdvVendaNfce $nfce = null,
        bool $askPrintAfter = false,
    ): void {
        $msg = PdvNfceFiscalMensagens::mensagemPdvAposVenda('pendente');

        Log::warning('PDV: venda gravada com NFC-e pendente', [
            'pdv_venda_id' => $pdvVendaId,
            'cStat' => $exception instanceof FiscalEngineException ? $exception->sefazCodigo : null,
            'sefaz_motivo' => $exception instanceof FiscalEngineException ? $exception->sefazMotivo : null,
            'message' => $exception->getMessage(),
        ]);

        $numero = 'NFC-e nº '.($nfce?->numero ?: '—');
        $corpo = match (true) {
            $nfce?->status === PdvVendaNfce::STATUS_DUPLICIDADE => $numero
                .': número já usado na SEFAZ por outra chave (rejeição 539). A numeração não foi trocada; '
                .'confira o conflito na tela NFC-e, aba Duplicidade.',
            NfceImpressaoFiscal::emissaoNormalPendente($nfce) => $numero
                .' enviada e aguardando autorização da SEFAZ. O DANFE será impresso depois de recuperada a autorização'
                .($askPrintAfter ? ' (Sim tenta novamente agora)' : ' (F4/F5 na tela NFC-e)').'.',
            default => null,
        };

        $notificacao = Notification::make()
            ->title($msg['titulo'])
            ->body($corpo)
            ->warning();

        if ($nfce?->status === PdvVendaNfce::STATUS_DUPLICIDADE) {
            $notificacao->persistent();
        }

        $notificacao->send();
    }

    /**
     * Após rejeição 539 (duplicidade), o nº já existe na SEFAZ — avança o sequencial local.
     */
    protected function avancarNumeroNfceAposDuplicidade(FiscalEngineException $exception): void
    {
        $codigo = $exception->sefazCodigo;
        $mensagem = mb_strtoupper($exception->getMessage(), 'UTF-8');

        if ($codigo !== '539' && ! str_contains($mensagem, 'DUPLICIDADE')) {
            return;
        }

        $empresaId = (int) ($this->pdvConfig()->empresa()?->id ?? 0);
        if ($empresaId <= 0) {
            return;
        }

        $proximo = 2;
        $serie = null;
        if (preg_match('/CHNFE:\s*(\d{44})/i', $exception->getMessage().' '.$exception->sefazMotivo, $matches) === 1) {
            $proximo = ((int) substr($matches[1], 25, 9)) + 1;
            $serie = ((int) substr($matches[1], 22, 3)) ?: null;
        }

        NfceTerminalSequencia::ensureNumeroPeloMenos(
            TerminalResolver::make()->current(),
            $proximo,
            VendasParametro::forEmpresa($empresaId),
            $serie,
        );
    }

    protected function guardarSnapshotFinalizarNfe55(int $pdvVendaId): void
    {
        session([
            PdvNfeModelo55::SESSION_VENDA => $pdvVendaId,
            PdvNfeModelo55::SESSION_FINALIZAR => [
                'pagamentos' => $this->finalizarPagamentos,
                'cliente_id' => $this->finalizarClienteId,
                'form' => $this->finalizarForm,
                'tabela_prazo' => $this->finalizarTabelaPrazoDiasList(),
                'cartao_canhoto' => $this->finalizarCartaoCanhotoPayload(),
                'cheque_numeros' => $this->finalizarParcelasChequeNumerosList(),
                'pix_cobranca_id' => (int) ($this->finalizarPixCobrancaId ?? 0),
            ],
        ]);
    }

    protected function restaurarSnapshotFinalizarNfe55(): void
    {
        $snapshot = session(PdvNfeModelo55::SESSION_FINALIZAR);

        if (! is_array($snapshot)) {
            return;
        }

        if (is_array($snapshot['pagamentos'] ?? null) && $snapshot['pagamentos'] !== []) {
            $this->finalizarPagamentos = $snapshot['pagamentos'];
        }

        if (array_key_exists('cliente_id', $snapshot)) {
            $this->finalizarClienteId = $snapshot['cliente_id'] !== null
                ? (int) $snapshot['cliente_id']
                : null;
        }

        if (is_array($snapshot['form'] ?? null) && $snapshot['form'] !== []) {
            $this->finalizarForm = $snapshot['form'];
        }

        if ((int) ($snapshot['pix_cobranca_id'] ?? 0) > 0) {
            $this->finalizarPixCobrancaId = (int) $snapshot['pix_cobranca_id'];
        }
    }

    protected function limparSnapshotFinalizarNfe55(): void
    {
        session()->forget([
            PdvNfeModelo55::SESSION_VENDA,
            PdvNfeModelo55::SESSION_FINALIZAR,
        ]);
    }

    /**
     * Overlay da NF-e do PDV fechou: transmite conclui a venda; sair descarta o rascunho
     * e devolve o cupom com os pagamentos.
     */
    protected function resolverRetornoNfePdv(int $pdvVendaId): void
    {
        if ($pdvVendaId <= 0) {
            $this->dispatch('erp-pdv-focus-search');
            $this->dispatch('erp-pdv-caixa-opened');

            return;
        }

        $venda = PdvVenda::query()->with(['itens', 'pagamentos', 'person', 'sessao'])->find($pdvVendaId);
        $nfe = $venda ? PdvNfeModelo55::nfeAtivaDaVendaPdv($venda) : null;
        $transmitida = $nfe !== null
            && in_array((string) $nfe->status, [Nfe::STATUS_TRANSMITIDA, 'autorizada'], true);

        if ($transmitida) {
            try {
                $this->efetivarVendaPdvAposNfe55($pdvVendaId);
            } catch (\Throwable $exception) {
                Notification::make()
                    ->title('NF-e transmitida, mas a venda não pôde ser concluída.')
                    ->body($exception->getMessage())
                    ->danger()
                    ->persistent()
                    ->send();
                $this->dispatch('erp-pdv-focus-search');
                $this->dispatch('erp-pdv-caixa-opened');

                return;
            }

            $total = (float) ($venda?->total ?? 0);
            $forma = (string) ($venda?->forma_pagamento ?? '');
            $dinheiro = (float) ($venda?->dinheiro ?? 0);
            $troco = (float) ($venda?->troco ?? 0);

            $this->persistirPdvUltimoResumoVenda($total, $dinheiro, $troco);

            if ($dinheiro > 0.0001) {
                $this->abrirGavetaAutomatica();
            }

            $this->limparCupom();
            $this->resetFinalizarForm();
            $this->nfe55PreservarFinalizar = false;
            $this->limparSnapshotFinalizarNfe55();
            $this->marcarFinalizarPdvConcluido();

            Notification::make()
                ->title('Venda finalizada.')
                ->body('NF-e transmitida. Total: R$ '.ErpMoney::formatBr($total).($forma !== '' ? ' — '.$forma : ''))
                ->success()
                ->send();

            $this->dispatch('erp-pdv-focus-search');
            $this->dispatch('erp-pdv-caixa-opened');

            return;
        }

        $this->descartarVendaPdvAguardandoNfe55($pdvVendaId);
        $this->restaurarSnapshotFinalizarNfe55();
        $this->nfe55PreservarFinalizar = true;

        $vendaPendente = PdvVenda::query()->find($pdvVendaId);

        if (PdvNfeModelo55::vendaAguardandoNfe55($vendaPendente)) {
            Notification::make()
                ->title('Situação fiscal da NF-e indefinida.')
                ->body('A pendência foi preservada. Não cancele o cupom nem emita outra NF-e desta venda até a SEFAZ confirmar a situação.')
                ->warning()
                ->persistent()
                ->send();

            $this->dispatch('erp-pdv-focus-search');
            $this->dispatch('erp-pdv-caixa-opened');

            return;
        }

        $this->limparSnapshotFinalizarNfe55();

        Notification::make()
            ->title('NF-e não transmitida.')
            ->body('O rascunho foi descartado. A venda e os pagamentos permanecem no PDV para continuar ou cancelar.')
            ->warning()
            ->send();

        $this->dispatch('erp-pdv-focus-search');
        $this->dispatch('erp-pdv-caixa-opened');
    }

    protected function retomarVendaPdvAguardandoNfe55(): bool
    {
        $venda = $this->vendaPdvAguardandoNfe55Atual();

        if ($venda === null) {
            return false;
        }

        $nfe = PdvNfeModelo55::nfeAtivaDaVendaPdv($venda);

        if ($nfe && in_array((string) $nfe->status, [Nfe::STATUS_TRANSMITIDA, 'autorizada'], true)) {
            $this->resolverRetornoNfePdv((int) $venda->id);

            return true;
        }

        if (PdvNfeModelo55::situacaoFiscalIndefinida($nfe)) {
            $this->notifyPdvError(
                'Situação fiscal da NF-e indefinida.',
                'Não é possível emitir outra NF-e desta venda. A mesma nota será reaberta para regularizar.',
            );
            $this->abrirOverlayNfePdv((int) $venda->id);

            return true;
        }

        $this->descartarVendaPdvAguardandoNfe55((int) $venda->id);

        $vendaPendente = PdvVenda::query()->find((int) $venda->id);
        $nfePendente = $vendaPendente ? PdvNfeModelo55::nfeAtivaDaVendaPdv($vendaPendente) : null;

        if ($nfePendente && in_array((string) $nfePendente->status, [Nfe::STATUS_TRANSMITIDA, 'autorizada'], true)) {
            $this->resolverRetornoNfePdv((int) $venda->id);

            return true;
        }

        if (PdvNfeModelo55::vendaAguardandoNfe55($vendaPendente)) {
            $this->notifyPdvError(
                'Situação fiscal da NF-e indefinida.',
                'Não é possível emitir outra NF-e desta venda. A mesma nota será reaberta para regularizar.',
            );
            $this->abrirOverlayNfePdv((int) $venda->id);

            return true;
        }

        return false;
    }

    protected function vendaPdvAguardandoNfe55Atual(): ?PdvVenda
    {
        $sessaoId = (int) ($this->caixaSessaoId ?? 0);

        if ($sessaoId <= 0) {
            return null;
        }

        $sessionId = (int) session(PdvNfeModelo55::SESSION_VENDA, 0);

        $query = PdvVenda::query()
            ->where('pdv_caixa_sessao_id', $sessaoId)
            ->where('situacao', PdvNfeModelo55::SITUACAO_AGUARDANDO_NFE)
            ->where('user_id', Auth::id());

        if ($sessionId > 0) {
            $encontrada = (clone $query)->whereKey($sessionId)->first();

            if ($encontrada) {
                return $encontrada;
            }
        }

        return $query->orderByDesc('id')->first();
    }

    protected function descartarVendaPdvAguardandoNfe55(?int $pdvVendaId = null): void
    {
        $venda = $pdvVendaId
            ? PdvVenda::query()->find($pdvVendaId)
            : $this->vendaPdvAguardandoNfe55Atual();

        if (! PdvNfeModelo55::vendaAguardandoNfe55($venda)) {
            return;
        }

        $nfe = PdvNfeModelo55::nfeAtivaDaVendaPdv($venda);

        if ($nfe && $nfe->status === Nfe::STATUS_ABERTA) {
            try {
                $resultado = app(\App\Support\Erp\Nfe\NfePdvRascunhoDescarteService::class)
                    ->descartarAoSairDoPdv($nfe);
            } catch (\Throwable) {
                return;
            }

            if (in_array($resultado, [
                \App\Support\Erp\Nfe\NfePdvRascunhoDescarteService::RESULTADO_AUTORIZADA,
                \App\Support\Erp\Nfe\NfePdvRascunhoDescarteService::RESULTADO_PENDENTE,
            ], true)) {
                return;
            }
        } elseif ($nfe && ! in_array((string) $nfe->status, [Nfe::STATUS_TRANSMITIDA, 'autorizada'], true)) {
            return;
        }

        if (Schema::hasTable('tef_intencoes')) {
            \App\Models\TefIntencao::query()
                ->where('pdv_venda_id', (int) $venda->id)
                ->update([
                    'pdv_venda_id' => null,
                    'pdv_venda_pagamento_id' => null,
                ]);
        }

        $venda->pagamentos()->delete();
        $venda->itens()->delete();
        $venda->delete();
    }

    protected function bloquearOperacaoPdvComNfe55Indefinida(string $operacao): bool
    {
        $venda = $this->vendaPdvAguardandoNfe55Atual();

        if ($venda === null) {
            return false;
        }

        $nfe = PdvNfeModelo55::nfeAtivaDaVendaPdv($venda);

        if (! PdvNfeModelo55::situacaoFiscalIndefinida($nfe)) {
            return false;
        }

        $acao = $operacao === 'cancelar' ? 'cancelar o cupom' : 'emitir outro documento';

        $this->notifyPdvError(
            'Situação fiscal da NF-e indefinida.',
            'Não é possível '.$acao.' desta venda enquanto a SEFAZ não confirmar a situação da nota.',
        );

        return true;
    }

    /**
     * Posta estoque, caixa e financeiro uma única vez depois da NF-e autorizada.
     */
    protected function efetivarVendaPdvAposNfe55(int $pdvVendaId): void
    {
        $this->restaurarSnapshotFinalizarNfe55();

        DB::transaction(function () use ($pdvVendaId): void {
            $venda = PdvVenda::query()
                ->with(['itens', 'pagamentos', 'sessao'])
                ->lockForUpdate()
                ->find($pdvVendaId);

            if ($venda === null) {
                throw new \RuntimeException('Venda do PDV não encontrada para concluir após a NF-e.');
            }

            if ((string) $venda->situacao === 'F' && (int) ($venda->venda_id ?? 0) > 0) {
                return;
            }

            if (! PdvNfeModelo55::vendaAguardandoNfe55($venda) && (string) $venda->situacao !== 'F') {
                throw new \RuntimeException('A venda do PDV não está aguardando a NF-e.');
            }

            $jaTemEstoque = \App\Models\EstoqueMovimentacao::query()
                ->where('origem_tipo', 'pdv_venda')
                ->where('origem_id', (int) $venda->id)
                ->exists();
            $jaTemCaixa = \App\Models\PdvCaixaMovimento::query()
                ->where('pdv_venda_id', (int) $venda->id)
                ->exists();
            $jaTemFinanceiro = \App\Models\ContaReceber::query()
                ->where('pdv_venda_id', (int) $venda->id)
                ->exists();

            $docSaida = 'PDV-'.str_pad((string) $venda->numero, 6, '0', STR_PAD_LEFT);
            $stockService = new \App\Support\Erp\Pdv\PdvStockService();

            if (! $jaTemEstoque) {
                foreach ($venda->itens as $item) {
                    if (! filled($item->product_id ?? null)) {
                        continue;
                    }

                    $product = Product::query()->find($item->product_id);

                    if (! $product) {
                        continue;
                    }

                    $composicao = \App\Support\Erp\Pdv\PdvComposicaoSelecao::fromArray(
                        is_string($item->composicao_json ?? null)
                            ? (json_decode((string) $item->composicao_json, true) ?: [])
                            : (is_array($item->composicao_json ?? null) ? $item->composicao_json : []),
                    );

                    $stockService->baixaItemVenda(
                        $product,
                        (float) ($item->quantidade ?? 1),
                        $item->product_grade_id ? (int) $item->product_grade_id : null,
                        $item->product_serial_id ? (int) $item->product_serial_id : null,
                        $docSaida,
                        $this->pdvEstoqueId ? (int) $this->pdvEstoqueId : null,
                        null,
                        new \App\Support\Erp\EstoqueMovimentacaoContext(
                            tipo: \App\Models\EstoqueMovimentacao::TIPO_VENDA,
                            empresaId: \App\Support\Erp\ErpContext::currentEmpresaId(),
                            origemTipo: 'pdv_venda',
                            origemId: (int) $venda->id,
                            origemNumero: (string) $venda->numero,
                        ),
                        'pdv_venda_item',
                        (int) $item->id,
                        $composicao,
                    );
                }
            }

            $this->baixarMesaNaVenda((int) $venda->id);

            foreach ($venda->pagamentos as $pagamento) {
                $idx = collect($this->finalizarPagamentos)->search(
                    fn ($row): bool => is_array($row)
                        && (int) ($row['pdv_venda_pagamento_id'] ?? 0) === (int) $pagamento->id,
                );

                if (
                    $idx !== false
                    && PdvFinalizarPagamentosHelper::isFormaPixGerarQrcodePdv($this->finalizarPagamentos[$idx])
                    && (int) ($this->finalizarPixCobrancaId ?? 0) > 0
                ) {
                    app(\App\Support\Pix\PixPdvLivroCaixaService::class)->vincularELancar(
                        (int) $this->finalizarPixCobrancaId,
                        $venda,
                        $pagamento,
                    );
                }
            }

            if (! $jaTemFinanceiro) {
                $this->consumirCreditoClienteDaVenda(
                    $venda,
                    $venda->person_id ? (int) $venda->person_id : null,
                    (string) $venda->numero,
                );

                (new \App\Support\Erp\Pdv\PdvVendaFinanceiroService())->gerarContasReceber(
                    $venda,
                    $this->finalizarClienteId ?: ($venda->person_id ? (int) $venda->person_id : null),
                    $this->finalizarPagamentos !== []
                        ? $this->finalizarPagamentos
                        : $venda->pagamentos->map(fn ($p): array => [
                            'forma' => (string) $p->forma,
                            'valor' => (string) $p->valor,
                        ])->all(),
                    $this->finalizarTabelaPrazoDiasList(),
                    $this->finalizarCartaoCanhotoPayload(),
                    $this->finalizarParcelasChequeNumerosList(),
                );
            }

            if (! $jaTemCaixa) {
                (new \App\Support\Erp\Pdv\PdvCaixaMovimentoService($this->pdvConfig()))->registrarEntradasVenda(
                    (int) $venda->pdv_caixa_sessao_id,
                    $venda,
                    $this->finalizarPagamentos !== []
                        ? $this->finalizarPagamentos
                        : $venda->pagamentos->map(fn ($p): array => [
                            'forma' => (string) $p->forma,
                            'valor' => (string) $p->valor,
                        ])->all(),
                    (float) ($venda->troco ?? 0),
                );
            }

            $pedidoOrigemId = (int) session('erp.pdv.venda_id', 0);
            $pedidoOrigem = $pedidoOrigemId > 0 ? $this->travarPedidoImportado($pedidoOrigemId) : null;
            $orcamentoId = session('erp.pdv.orcamento_id');
            $orcamentoImportado = filled($orcamentoId) ? $this->travarOrcamentoImportado((int) $orcamentoId) : null;

            $venda->load('itens');
            $retaguardaVenda = (new \App\Support\Erp\Pdv\PdvVendaRetaguardaMirrorService())->espelhar($venda, $pedidoOrigem);

            $orcamentoImportado?->update(['status' => Orcamento::STATUS_IMPORTADO]);

            if (filled($orcamentoId)) {
                (new \App\Support\VendasInternas\VendasInternasPdvHookService())
                    ->onVendaPdvFinalizada((int) $orcamentoId, (int) $retaguardaVenda->id);
            }

            (new \App\Support\Logistica\LogisticaVendaHookService())
                ->onVendaFechada($retaguardaVenda, \App\Models\Entrega::ORIGEM_PDV);

            $venda->update([
                'situacao' => 'F',
                'fechado_em' => now(),
            ]);

            Nfe::query()
                ->where('pdv_venda_id', (int) $venda->id)
                ->whereNull('venda_id')
                ->update(['venda_id' => (int) $retaguardaVenda->id]);
        });
    }
}

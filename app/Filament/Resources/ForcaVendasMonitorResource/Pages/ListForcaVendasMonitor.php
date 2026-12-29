<?php

namespace App\Filament\Resources\ForcaVendasMonitorResource\Pages;

use App\Filament\Pages\ForcaVendasTelaVendaPage;
use App\Livewire\Erp\ForcaVendasMonitorDetalhePanel;
use App\Filament\Concerns\InteractsWithErpListPage;
use App\Filament\Resources\ForcaVendasMonitorResource;
use App\Filament\Resources\NfeResource;
use App\Models\ContaReceber;
use App\Models\ErpUserPreference;
use App\Models\ForcaVendasOrder;
use App\Models\FormaPagamento;
use App\Models\Pedido;
use App\Models\Person;
use App\Models\PixCobranca;
use App\Models\Vendedor;
use App\Models\Venda;
use App\Support\Erp\EmpresaParametros;
use App\Support\Erp\ErpAccess;
use App\Support\Erp\ErpContext;
use App\Support\Erp\ErpDataSyncVersion;
use App\Support\Erp\ErpScreen;
use App\Support\Erp\ErpTimezone;
use App\Support\Erp\Financeiro\ContaReceberJurosCarteira;
use App\Support\Erp\Financeiro\FaturamentoPendenciaFinanceiraGuard;
use App\Models\PdvVenda;
use App\Support\Erp\Nfce\NfceRegularizacaoService;
use App\Support\Erp\Nfe\NfeMonitorEmitenteResolver;
use App\Support\Erp\Nfe\NfeVendaLoteEmissionService;
use App\Support\Erp\Nfe\NfeVendaMercadoriaService;
use App\Support\Erp\Pdv\PdvConfig;
use App\Support\Erp\Pdv\PdvEstornoMotivo;
use App\Support\Erp\Pdv\PdvNfceCupomPrinter;
use App\Support\ForcaVendas\ForcaVendasCancelamentoBoletoPendenteException;
use App\Support\ForcaVendas\ForcaVendasEdicaoLockService;
use App\Support\ForcaVendas\ForcaVendasFaturamentoService;
use App\Support\ForcaVendas\ForcaVendasMonitorCancelamentoService;
use App\Support\ForcaVendas\ForcaVendasMonitorTotaisAggregator;
use App\Support\ForcaVendas\ForcaVendasTelaVendaService;
use App\Support\ForcaVendas\MonitorMeioPgtoQuery;
use App\Support\ForcaVendas\MonitorVendasGridColunasPreferences;
use Carbon\Carbon;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Js;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;

class ListForcaVendasMonitor extends ListRecords
{
    use InteractsWithErpListPage;
    use Concerns\ManagesForcaVendasMonitorEmailModal;
    use Concerns\ManagesForcaVendasMonitorNfeClienteIncompleto;
    use Concerns\ManagesForcaVendasMonitorNfeEmitenteModal;
    use Concerns\ProvidesForcaVendasMonitorSelecaoUi;

    protected static string $resource = ForcaVendasMonitorResource::class;

    protected static ?string $title = '';

    #[Url(as: 'situacao')]
    public string $situacaoFilter = 'pendente';

    #[Url(as: 'campo')]
    public string $filtroCampo = 'cliente';

    #[Url(as: 'busca')]
    public string $filtroValor = 'todos';

    #[Url(as: 'plataforma')]
    public string $plataformaFilter = 'todos';

    public string $periodoDe = '';

    public string $periodoAte = '';

    public string $periodoDeApplied = '';

    public string $periodoAteApplied = '';

    /** Sequência do auto-apply de período (descarta response Livewire mais antiga). */
    public int $periodoApplySeq = 0;

    /**
     * Colunas ocultas da grade, por usuário.
     *
     * @var list<string>
     */
    public array $monitorColunasOcultas = [];

    /**
     * Colunas extras do cliente visíveis, por usuário e empresa.
     *
     * @var list<string>
     */
    public array $monitorColunasExtras = [];

    public string $monitorClienteModo = MonitorVendasGridColunasPreferences::CLIENTE_NOME;

    /**
     * IDs dos pedidos marcados (check-boxes) para faturar/cancelar em lote.
     *
     * @var array<int, string>
     */
    public array $selecionados = [];

    public bool $financeiroModalOpen = false;

    public ?int $financeiroOrderId = null;

    public bool $cancelarPedidosModalOpen = false;

    public bool $clonarPedidoModalOpen = false;

    public ?int $clonarPedidoOrderId = null;

    public bool $clonarProgressOpen = false;

    public bool $clonarOk = false;

    public ?int $clonarNovoId = null;

    public string $clonarEtapa = '';

    public string $clonarErro = '';

    public string $cancelarPedidosMotivo = '';

    public int $cancelarPedidosQuantidade = 0;

    public bool $cancelarProgressOpen = false;

    public int $cancelarAtual = 0;

    public int $cancelarTotal = 0;

    public string $cancelarProgressStatus = '';

    public string $cancelarMotivoAplicado = '';

    /** @var list<array{id: int, numero: string, pendente: bool}> */
    public array $cancelarFila = [];

    public int $cancelarFilaIndex = 0;

    public ?int $cancelarBoletoAutorizadoId = null;

    /** @var list<array{id: string, ok: bool, numero: string, etapa: string, erro: ?string}> */
    public array $cancelarResultados = [];

    public bool $reabrirProgressOpen = false;

    public ?int $reabrirOrderId = null;

    public string $reabrirNumero = '';

    public string $reabrirProgressStatus = '';

    public ?int $reabrirBoletoAutorizadoId = null;

    public bool $reabrirOk = false;

    public bool $reabrirSemVenda = false;

    public bool $reabrirTemBoleto = false;

    public string $reabrirEtapa = '';

    public string $reabrirErro = '';

    /** Overlay de transmissão em lote (permanece no Monitor). */
    public bool $nfeLoteProgressOpen = false;

    public bool $nfeLoteResumoOpen = false;

    public int $nfeLoteAtual = 0;

    public int $nfeLoteTotal = 0;

    public int $nfeLoteProgressStep = 0;

    public string $nfeLoteProgressStatus = '';

    public string $nfeLoteResumoTitulo = '';

    public string $nfeLoteResumoTexto = '';

    /** @var list<int> */
    public array $nfeLoteFilaVendaIds = [];

    public int $nfeLoteFilaIndex = 0;

    /** @var list<array{ok: bool, venda_id: int, numero: ?string, erro: ?string}> */
    public array $nfeLoteResultados = [];

    /**
     * Emitente fixada para todo o lote (Monitor multi-empresa).
     * Null = fluxo antigo (empresa da sessão).
     */
    public ?int $nfeLoteEmpresaEmitenteId = null;

    public bool $faturarProgressOpen = false;

    /** Confirmação pós-autorização NFC-e (Sim/Não imprimir DANFE). */
    public bool $nfceImprimirConfirmOpen = false;

    public ?int $nfceImprimirPdvVendaId = null;

    public string $nfceImprimirConfirmDetalhe = '';

    /** Trava leve anti duplo clique enquanto a emissão NFC-e roda. */
    public bool $nfceTransmitindo = false;

    /**
     * Venda alvo entre a fase rápida (trava + pausa do poll) e a transmissão SEFAZ.
     * Evita corrida do poll 5s com o request longo — sintoma: overlay preso em SEFAZ e F5 “conclui”.
     */
    public ?int $nfceTransmitirVendaId = null;

    public int $faturarAtual = 0;

    public int $faturarTotal = 0;

    public string $faturarProgressStatus = '';

    /** @var list<array{id: int, numero: string}> */
    public array $faturarFila = [];

    public int $faturarFilaIndex = 0;

    public int $faturarIgnorados = 0;

    /** @var list<array{id: string, ok: bool, numero: string, etapa: string, erro: ?string}> */
    public array $faturarResultados = [];

    /** Assinatura dos pedidos do filtro atual na última renderização da grade. */
    #[Locked]
    public string $pollAssinatura = '';

    #[Locked]
    public int $pollRenderizadoEm = 0;

    /** Cache dos totais do rodapé (evita recomputar no force-render de NF/PIX). */
    #[Locked]
    public string $totaisCacheKey = '';

    /**
     * @var array{desconto: float, acrescimo: float, bruto: float, liquido: float, qtd: int}
     */
    #[Locked]
    public array $totaisCachePayload = [];

    /**
     * Mudanças em dados relacionados (NF-e/NFC-e, PIX) não alteram o pedido;
     * a grade é renderizada ao menos nesse intervalo mesmo sem mudança na assinatura.
     */
    private const POLL_RENDER_FORCADO_SEGUNDOS = 30;

    public function mount(): void
    {
        parent::mount();

        ErpScreen::set('Monitor de Vendas');

        $this->situacaoFilter = $this->resolveSituacaoFilterOnMount();
        $prefsColunas = MonitorVendasGridColunasPreferences::loadPreferencias();
        $this->monitorColunasOcultas = $prefsColunas['ocultas'];
        $this->monitorColunasExtras = $prefsColunas['extras'];
        $this->monitorClienteModo = $prefsColunas['cliente_modo'];

        // Padrão: do dia de hoje até o fim do mês. Usa o fuso local
        // (America/Sao_Paulo); senão as datas saem +1 dia, pois o servidor é UTC.
        $hoje = ErpTimezone::toLocal();

        if ($this->periodoDe === '') {
            $this->periodoDe = $hoje->format('Y-m-d');
        }

        if ($this->periodoAte === '') {
            $this->periodoAte = $hoje->copy()->endOfMonth()->format('Y-m-d');
        }

        if ($this->periodoDeApplied === '') {
            $this->periodoDeApplied = $this->periodoDe;
        }

        if ($this->periodoAteApplied === '') {
            $this->periodoAteApplied = $this->periodoAte;
        }
    }

    protected static function erpListPageClass(): string
    {
        return 'erp-fv-monitor-page';
    }

    protected function erpListEntityName(): string
    {
        return 'um pedido';
    }

    protected function customErpListKeyboardConfig(): array
    {
        return [
            'searchInput' => null,
            'create' => null,
            'edit' => null,
            'delete' => null,
            'refresh' => null,
            'rowSelection' => false,
            // 1 clique = destaque claro + detalhe; duplo = toggle checkbox (erp-list.js).
            'monitorRowClicks' => true,
            'doubleClickEdit' => false,
            'extraKeys' => [
                'F9' => ['method' => 'openEmailModal'],
            ],
        ];
    }

    public function table(Table $table): Table
    {
        // Clique: azul claro (detalhe). Duplo/checkbox: azul forte (marcado).
        $table = ForcaVendasMonitorResource::table($table);
        $table->getColumn('cliente')?->label(
            MonitorVendasGridColunasPreferences::clienteModoLabel($this->monitorClienteModo)
        );

        $extrasVisiveis = array_fill_keys($this->monitorColunasExtras, true);
        foreach (MonitorVendasGridColunasPreferences::colunasExtrasKeys() as $chave) {
            $oculta = ! isset($extrasVisiveis[$chave]);
            $classe = $oculta ? 'erp-fv-mon-cli-extra erp-fv-mon-col-hidden' : 'erp-fv-mon-cli-extra';
            $table->getColumn($chave)?->extraHeaderAttributes([
                'class' => $classe,
                'data-erp-fv-mon-col' => $chave,
                'data-erp-csort-key' => $chave,
                'data-erp-csort-type' => 'text',
            ], merge: true);
            $table->getColumn($chave)?->extraCellAttributes([
                'class' => $classe,
                'data-erp-fv-mon-col' => $chave,
            ], merge: true);
        }

        return $table
            ->recordUrl(null)
            ->recordAction(null)
            ->recordClasses(function (Model $record): string {
                $situacao = $record->situacao ?? ForcaVendasOrder::SITUACAO_PENDENTE;
                $tint = 'erp-fv-mon--' . $situacao;

                $classes = [$tint];
                $key = (string) $record->getKey();

                if (in_array($key, $this->selecionados, true)) {
                    $classes[] = 'erp-row-selected';
                }

                if ((int) $this->highlightedRecordId === (int) $record->getKey()) {
                    $classes[] = 'erp-row-focus';
                }

                return implode(' ', $classes);
            });
    }

    /**
     * Destaque da linha (1 clique) — atualiza o painel de detalhe sem remount da grade.
     */
    public function highlightRecord(int|string $recordId): void
    {
        $this->highlightedRecordId = (int) $recordId;
        $this->pushSelecaoToDetalhePanel();
        $this->skipRender();
    }

    protected function getTableQuery(): Builder
    {
        $query = parent::getTableQuery()
            ->where('tipo', 'pedido')
            ->with([
                'user:id,name',
                'vendedor:id,nome',
                'cliente:id,codigo,nome_razao,apelido_fantasia,cpf_cnpj,cidade_nome,uf,bairro,endereco,numero',
                'empresa:id,param_pix_habilitar',
                'pedido' => fn ($q) => $q
                    ->select(['id', 'numero', 'subtotal', 'desconto_valor', 'forma_pagamento'])
                    ->withSum('itens', 'desconto'),
                'venda' => fn ($q) => $q
                    ->select(['id', 'numero'])
                    ->with([
                        'nfes' => fn ($n) => $n
                            ->select(['id', 'venda_id', 'numero', 'modelo', 'status']),
                        'pdvVenda' => fn ($p) => $p
                            ->select(['id', 'venda_id'])
                            ->with([
                                'nfce' => fn ($c) => $c
                                    ->select(['id', 'pdv_venda_id', 'numero', 'status', 'simulada']),
                            ]),
                    ]),
            ])
            ->withExists(['pixCobrancasPedido as tem_pix_api']);

        if (array_key_exists($this->situacaoFilter, ForcaVendasOrder::situacaoLabels())) {
            if ($this->situacaoFilter === ForcaVendasOrder::SITUACAO_PENDENTE) {
                // Inclui pedidos aguardando liberação financeira na visão padrão.
                $query->whereIn('situacao', [
                    ForcaVendasOrder::SITUACAO_PENDENTE,
                    ForcaVendasOrder::SITUACAO_FINANCEIRO,
                ]);
            } else {
                $query->where('situacao', $this->situacaoFilter);
            }
        }

        // Período na timezone do ERP (America/Sao_Paulo). As datas em
        // client_created_at / received_at são gravadas no fuso do app — não converter
        // para UTC aqui, senão pedidos entre 00:00 e 02:59 sumem do filtro "hoje".
        if (filled($this->periodoDeApplied)) {
            $inicio = Carbon::parse($this->periodoDeApplied, ErpTimezone::DEFAULT)->startOfDay();
            $query->where(function (Builder $q) use ($inicio): void {
                $q->where('client_created_at', '>=', $inicio)
                    ->orWhere(fn (Builder $q2) => $q2
                        ->whereNull('client_created_at')
                        ->where('received_at', '>=', $inicio));
            });
        }

        if (filled($this->periodoAteApplied)) {
            $fim = Carbon::parse($this->periodoAteApplied, ErpTimezone::DEFAULT)->endOfDay();
            $query->where(function (Builder $q) use ($fim): void {
                $q->where('client_created_at', '<=', $fim)
                    ->orWhere(fn (Builder $q2) => $q2
                        ->whereNull('client_created_at')
                        ->where('received_at', '<=', $fim));
            });
        }

        $this->aplicarFiltroUnificado($query);
        $this->aplicarFiltroPlataforma($query);

        return $query;
    }

    /**
     * Filtro dedicado de plataforma/canal de venda (ao lado do filtro unificado).
     * Predicados alinhados a ForcaVendasMonitorResource::plataformaLabel().
     */
    protected function aplicarFiltroPlataforma(Builder $query): void
    {
        $plataforma = trim($this->plataformaFilter);

        if ($plataforma === '' || $plataforma === 'todos') {
            return;
        }

        $origem = "JSON_UNQUOTE(JSON_EXTRACT(payload, '$.origem'))";
        $isTela = "(device_uuid = 'monitor-web' OR {$origem} LIKE 'monitor_tela_venda%')";
        $isMeli = "(meli_order_id IS NOT NULL OR {$origem} = 'mercado_livre')";
        // Sem a coluna (atualização ainda não migrada): nenhum pedido é TikTok e a consulta não referencia a coluna.
        // Só consultado nos filtros que o usam (resultado em cache, sem tocar no schema a cada atualização).
        $isTiktok = static fn (): string => ForcaVendasOrder::temColunaTiktok() ? '(tiktok_order_id IS NOT NULL)' : '(1 = 0)';
        $isVi = "{$origem} = 'vendas_internas'";
        $isErp = "{$origem} = 'scv'";

        if ($plataforma === 'vi') {
            $query->whereRaw($isVi);

            return;
        }

        if ($plataforma === 'meli') {
            $query->whereRaw($isMeli);

            return;
        }

        if ($plataforma === 'tiktok') {
            $query->whereRaw($isTiktok());

            return;
        }

        if ($plataforma === 'erp') {
            $query->whereRaw($isErp);

            return;
        }

        if ($plataforma === 'tela') {
            $query->whereRaw($isTela);

            return;
        }

        // Vendas Mobile / Força de Vendas = app (exclui ERP/SCV, Tela, VI e ML).
        if ($plataforma === 'mobile' || $plataforma === 'fv') {
            $query->whereRaw("NOT {$isMeli}")
                ->whereRaw('NOT '.$isTiktok())
                ->whereRaw("NOT {$isVi}")
                ->whereRaw("NOT {$isErp}")
                ->whereRaw("NOT {$isTela}");

            return;
        }

        // Demais marketplaces ainda não geram pedidos no monitor.
        $query->whereRaw('0 = 1');
    }

    /**
     * Aplica o filtro unificado (campo + valor) à query, conforme o tipo do campo.
     */
    protected function aplicarFiltroUnificado(Builder $query): void
    {
        $campo = $this->filtroCampo;
        $valor = trim((string) $this->filtroValor);

        if ($valor === '' || $valor === 'todos') {
            return;
        }

        switch ($campo) {
            case 'dav':
            case 'pedido':
                $digits = preg_replace('/\D/', '', $valor) ?? '';
                $padded = $digits !== '' ? str_pad($digits, 6, '0', STR_PAD_LEFT) : '';
                $query->whereHas('pedido', function (Builder $s) use ($valor, $digits, $padded): void {
                    $s->where(function (Builder $inner) use ($valor, $digits, $padded): void {
                        $inner->where('numero', 'like', '%'.$valor.'%');

                        if ($digits !== '') {
                            $inner->orWhere('numero', $digits)
                                ->orWhere('numero', $padded);
                        }
                    });
                });
                break;

            case 'venda':
                $digits = preg_replace('/\D/', '', $valor) ?? '';
                $padded = $digits !== '' ? str_pad($digits, 6, '0', STR_PAD_LEFT) : '';
                $query->whereHas('venda', function (Builder $s) use ($valor, $digits, $padded): void {
                    $s->where(function (Builder $inner) use ($valor, $digits, $padded): void {
                        $inner->where('numero', 'like', '%'.$valor.'%');

                        if ($digits !== '') {
                            $inner->orWhere('numero', $digits)
                                ->orWhere('numero', $padded);
                        }
                    });
                });
                break;

            case 'meio_pgto':
                $this->aplicarFiltroMeioPgto($query, $valor);
                break;

            case 'cliente':
                if (is_numeric($valor)) {
                    $query->where('cliente_id', (int) $valor);
                }
                break;

            case 'vendedor':
                if (is_numeric($valor)) {
                    $query->where('vendedor_id', (int) $valor);
                }
                break;

            case 'status':
                if (array_key_exists($valor, ForcaVendasOrder::situacaoLabels())) {
                    $query->where('situacao', $valor);
                }
                break;

            case 'data_abert':
                [$ini, $fim] = $this->intervaloDoDia($valor);
                $query->where(function (Builder $q) use ($ini, $fim): void {
                    $q->whereBetween('client_created_at', [$ini, $fim])
                        ->orWhere(fn (Builder $q2) => $q2
                            ->whereNull('client_created_at')
                            ->whereBetween('received_at', [$ini, $fim]));
                });
                break;

            case 'sincronizado':
                [$ini, $fim] = $this->intervaloDoDia($valor);
                $query->whereBetween('received_at', [$ini, $fim]);
                break;

            case 'data_fech':
                [$ini, $fim] = $this->intervaloDoDia($valor);
                $query->where(function (Builder $q) use ($ini, $fim): void {
                    $q->whereBetween('faturado_at', [$ini, $fim])
                        ->orWhere(fn (Builder $q2) => $q2->whereNull('faturado_at')->whereBetween('confirmed_at', [$ini, $fim]));
                });
                break;

            case 'tt_liquido':
                $query->where('total', '>=', $this->parseNumeroFiltro($valor));
                break;

            case 'tt_bruto':
                // Espelha totalBruto(): subtotal − acréscimo + desconto (fontes das células).
                $num = $this->parseNumeroFiltro($valor);
                $prefix = DB::getTablePrefix();
                $orders = $prefix.$query->getModel()->getTable();
                $pedidos = $prefix.(new Pedido)->getTable();
                $itens = $prefix.(new \App\Models\PedidoItem)->getTable();
                $query->whereRaw(
                    '(COALESCE((SELECT p.subtotal FROM '.$pedidos.' p WHERE p.id = '.$orders.'.pedido_id), '.$orders.'.total)
                        - GREATEST(
                            COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT('.$orders.'.payload, \'$.acrescimo_valor\')) AS DECIMAL(15,2)), 0),
                            COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT('.$orders.'.payload, \'$.frete\')) AS DECIMAL(15,2)), 0)
                        )
                        + CASE
                            WHEN COALESCE((SELECT SUM(i.desconto) FROM '.$itens.' i WHERE i.pedido_id = '.$orders.'.pedido_id), 0) > 0
                                THEN COALESCE((SELECT SUM(i.desconto) FROM '.$itens.' i WHERE i.pedido_id = '.$orders.'.pedido_id), 0)
                            ELSE COALESCE((SELECT p.desconto_valor FROM '.$pedidos.' p WHERE p.id = '.$orders.'.pedido_id), 0)
                          END
                    ) >= ?',
                    [$num]
                );
                break;

            case 'desconto':
                // Espelha totalDesconto(): soma dos itens se > 0; senão cabeçalho.
                $num = $this->parseNumeroFiltro($valor);
                $prefix = DB::getTablePrefix();
                $orders = $prefix.$query->getModel()->getTable();
                $itens = $prefix.(new \App\Models\PedidoItem)->getTable();
                $pedidos = $prefix.(new Pedido)->getTable();
                $query->where(function (Builder $q) use ($num, $itens, $pedidos, $orders): void {
                    $q->whereRaw(
                        '(SELECT COALESCE(SUM(i.desconto), 0) FROM '.$itens.' i WHERE i.pedido_id = '.$orders.'.pedido_id) >= ?',
                        [$num]
                    )->orWhere(function (Builder $cab) use ($num, $itens, $pedidos, $orders): void {
                        $cab->whereRaw(
                            '(SELECT COALESCE(SUM(i.desconto), 0) FROM '.$itens.' i WHERE i.pedido_id = '.$orders.'.pedido_id) <= 0'
                        )->whereRaw(
                            'COALESCE((SELECT p.desconto_valor FROM '.$pedidos.' p WHERE p.id = '.$orders.'.pedido_id), 0) >= ?',
                            [$num]
                        );
                    });
                });
                break;

            case 'acrescimo':
                // Espelha totalAcrescimo(): acrescimo_valor, senão frete (itens[] só no PHP da célula).
                $num = $this->parseNumeroFiltro($valor);
                $query->where(function (Builder $q) use ($num): void {
                    $q->whereRaw(
                        'CAST(JSON_UNQUOTE(JSON_EXTRACT(payload, \'$.acrescimo_valor\')) AS DECIMAL(15,2)) >= ?',
                        [$num]
                    )->orWhereRaw(
                        'CAST(JSON_UNQUOTE(JSON_EXTRACT(payload, \'$.frete\')) AS DECIMAL(15,2)) >= ?',
                        [$num]
                    );
                });
                break;
        }
    }

    /**
     * Limites (início/fim) de um dia local informado como Y-m-d, no fuso do ERP.
     *
     * @return array{0: \Carbon\Carbon, 1: \Carbon\Carbon}
     */
    protected function intervaloDoDia(string $data): array
    {
        return [
            Carbon::parse($data, ErpTimezone::DEFAULT)->startOfDay(),
            Carbon::parse($data, ErpTimezone::DEFAULT)->endOfDay(),
        ];
    }

    protected function parseNumeroFiltro(string $valor): float
    {
        $normalizado = str_replace(['.', ' '], '', $valor);
        $normalizado = str_replace(',', '.', $normalizado);

        return (float) $normalizado;
    }

    #[Computed]
    public function clientesOptions(): array
    {
        return Person::query()
            ->where('is_cliente', true)
            ->whereIn('id', ForcaVendasMonitorResource::ordersQuery()->whereNotNull('cliente_id')->distinct()->pluck('cliente_id'))
            ->orderBy('nome_razao')
            ->pluck('nome_razao', 'id')
            ->all();
    }

    #[Computed]
    public function vendedoresOptions(): array
    {
        return Vendedor::query()
            ->whereIn('id', ForcaVendasMonitorResource::ordersQuery()->whereNotNull('vendedor_id')->distinct()->pluck('vendedor_id'))
            ->orderBy('nome')
            ->pluck('nome', 'id')
            ->all();
    }

    /**
     * Identificação discreta da empresa ativa na barra de filtros (só leitura).
     * Ex.: "Loja 01 — JONITAM CONFECÇÕES LTDA"
     */
    #[Computed]
    public function empresaLojaRotulo(): string
    {
        $empresa = ErpContext::currentEmpresa();

        if (! $empresa) {
            return 'Loja —';
        }

        $codigo = (int) ($empresa->codigo ?? 0);
        if ($codigo <= 0) {
            $codigo = (int) ($empresa->id ?? 0);
        }

        $loja = $codigo > 0
            ? str_pad((string) $codigo, 2, '0', STR_PAD_LEFT)
            : '—';

        $nome = trim((string) (
            $empresa->fantasia
            ?: $empresa->nome
            ?: ($empresa->razao_social ?? '')
        ));

        return $nome !== ''
            ? 'Loja '.$loja.' — '.$nome
            : 'Loja '.$loja;
    }

    /**
     * Totais do rodapé da grade (todos os registros filtrados, não só a página).
     * Reutiliza cache quando a assinatura do filtro/pedidos não mudou (poll force NF/PIX).
     *
     * @return array{desconto: float, acrescimo: float, bruto: float, liquido: float, qtd: int}
     */
    #[Computed]
    public function totaisFiltrados(): array
    {
        $key = $this->pollAssinatura;

        if ($key !== '' && $key === $this->totaisCacheKey && $this->totaisCachePayload !== []) {
            return $this->totaisCachePayload;
        }

        // Query filtrada sem eager/withExists da grade (já limpos no aggregator).
        $totais = ForcaVendasMonitorTotaisAggregator::fromQuery($this->getTableQuery());

        if ($key !== '') {
            $this->totaisCacheKey = $key;
            $this->totaisCachePayload = $totais;
        }

        return $totais;
    }

    #[Computed]
    public function totalFiltrado(): float
    {
        return (float) ($this->totaisFiltrados['liquido'] ?? 0);
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->gap(false)
            ->components([
                View::make('filament.components.erp.forca-vendas.monitor-screen'),
                EmbeddedTable::make()->columnSpanFull(),
                View::make('filament.components.erp.forca-vendas.monitor-footer-totais'),
                View::make('filament.components.erp.forca-vendas.monitor-detalhe-host'),
                View::make('filament.components.erp.forca-vendas.monitor-cancel-modal'),
                View::make('filament.components.erp.forca-vendas.monitor-clonar-pedido-modal'),
                View::make('filament.components.erp.forca-vendas.monitor-clonar-progress'),
                View::make('filament.components.erp.forca-vendas.monitor-financeiro-modal'),
                View::make('filament.components.erp.forca-vendas.monitor-nfe-lote-progress'),
                View::make('filament.components.erp.forca-vendas.monitor-faturar-progress'),
                View::make('filament.components.erp.forca-vendas.monitor-cancelar-progress'),
                View::make('filament.components.erp.forca-vendas.monitor-reabrir-progress'),
                View::make('filament.components.erp.forca-vendas.monitor-nfe-emitente-modal'),
                View::make('filament.components.erp.forca-vendas.monitor-email-modal'),
                View::make('filament.components.erp.forca-vendas.monitor-nfe-cliente-incompleto-modal'),
                View::make('filament.components.erp.forca-vendas.monitor-nfce-fiscal-overlays'),
            ]);
    }

    #[Computed]
    public function financeiroPedido(): ?ForcaVendasOrder
    {
        if (! $this->financeiroOrderId) {
            return null;
        }

        return ForcaVendasMonitorResource::ordersQuery()
            ->with(['pedido', 'cliente'])
            ->find($this->financeiroOrderId);
    }

    public function abrirLiberacaoFinanceira(int $orderId): void
    {
        $order = ForcaVendasMonitorResource::ordersQuery()->find($orderId);
        if (! $order || $order->situacao !== ForcaVendasOrder::SITUACAO_FINANCEIRO) {
            $this->avisa('Pedido não está aguardando liberação financeira.', 'warning');

            return;
        }

        $this->financeiroOrderId = $orderId;
        $this->financeiroModalOpen = true;
    }

    public function fecharLiberacaoFinanceira(): void
    {
        $this->financeiroModalOpen = false;
        $this->financeiroOrderId = null;
    }

    public function aprovarLiberacaoFinanceira(): void
    {
        $order = $this->financeiroPedido;
        if (! $order) {
            return;
        }

        try {
            (new ForcaVendasFaturamentoService())->liberarFinanceiro($order, auth()->user());
            $this->fecharLiberacaoFinanceira();
            $this->avisa('Pedido liberado. Status: Pendente (Enviado no app).', 'success');
        } catch (\Throwable $e) {
            $this->avisa($e->getMessage(), 'warning');
        }
    }

    public function negarLiberacaoFinanceira(): void
    {
        $order = $this->financeiroPedido;
        if (! $order) {
            return;
        }

        try {
            (new ForcaVendasFaturamentoService())->cancelarPendente($order);
            $this->fecharLiberacaoFinanceira();
            $this->avisa('Pedido negado e cancelado.', 'success');
        } catch (\Throwable $e) {
            $this->avisa($e->getMessage(), 'warning');
        }
    }

    public function consultar(): void
    {
        $this->periodoDeApplied = $this->periodoDe;
        $this->periodoAteApplied = $this->periodoAte;
        $this->clearListSelection();
        $this->resetTable();
    }

    /**
     * Aplica o período após o Flatpickr gravar periodoDe/periodoAte
     * (um único resetTable — sem remount dos inputs, que ficam em wire:ignore).
     *
     * @param  string|null  $de  ISO Y-m-d vindo do JS (evita corrida set/call)
     * @param  string|null  $ate  ISO Y-m-d vindo do JS
     * @param  int|null  $seq  sequência do cliente; response antiga é ignorada
     */
    public function applyPeriodFilterAuto(?string $de = null, ?string $ate = null, ?int $seq = null): void
    {
        if ($seq !== null) {
            if ($seq < $this->periodoApplySeq) {
                $this->skipRender();

                return;
            }
            $this->periodoApplySeq = $seq;
        }

        if ($de !== null) {
            $this->periodoDe = trim($de);
        }
        if ($ate !== null) {
            $this->periodoAte = trim($ate);
        }

        $de = trim((string) $this->periodoDe);
        $ate = trim((string) $this->periodoAte);

        if ($this->periodoDeApplied === $de && $this->periodoAteApplied === $ate) {
            $this->skipRender();

            return;
        }

        $this->periodoDeApplied = $de;
        $this->periodoAteApplied = $ate;
        $this->clearListSelection();
        $this->resetTable();
    }

    public function updatedSituacaoFilter(): void
    {
        $normalized = $this->normalizeSituacaoFilter($this->situacaoFilter)
            ?? ForcaVendasOrder::SITUACAO_PENDENTE;
        $this->situacaoFilter = $normalized;
        $this->persistSituacaoFilterPreference($normalized);

        $this->clearListSelection();
        $this->resetTable();
    }

    /**
     * URL válida só nesta abertura; senão preferência user/empresa; senão pendente.
     */
    private function resolveSituacaoFilterOnMount(): string
    {
        if (request()->has('situacao')) {
            $fromUrl = $this->normalizeSituacaoFilter(request()->query('situacao'));

            if ($fromUrl !== null) {
                return $fromUrl;
            }
        }

        return $this->restoreSituacaoFilterPreference()
            ?? ForcaVendasOrder::SITUACAO_PENDENTE;
    }

    private function normalizeSituacaoFilter(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));

        if ($value === '' || ! in_array($value, $this->allowedSituacaoFilters(), true)) {
            return null;
        }

        return $value;
    }

    /**
     * @return list<string>
     */
    private function allowedSituacaoFilters(): array
    {
        return [
            'todos',
            ...array_keys(ForcaVendasOrder::situacaoLabels()),
        ];
    }

    private function restoreSituacaoFilterPreference(): ?string
    {
        $userId = (int) (Auth::id() ?? 0);
        $empresaId = (int) (ErpContext::currentEmpresaId() ?? Auth::user()?->empresa_id ?? 0);

        if ($userId <= 0 || $empresaId <= 0) {
            return null;
        }

        return $this->normalizeSituacaoFilter(ErpUserPreference::getValue(
            $userId,
            $empresaId,
            ErpUserPreference::KEY_MONITOR_VENDAS_SITUACAO_FILTER
        ));
    }

    private function persistSituacaoFilterPreference(string $value): void
    {
        $userId = (int) (Auth::id() ?? 0);
        $empresaId = (int) (ErpContext::currentEmpresaId() ?? Auth::user()?->empresa_id ?? 0);

        if ($userId <= 0 || $empresaId <= 0) {
            return;
        }

        ErpUserPreference::putValue(
            $userId,
            $empresaId,
            ErpUserPreference::KEY_MONITOR_VENDAS_SITUACAO_FILTER,
            $value
        );
    }

    /**
     * @param  list<string>|array<int, mixed>  $ocultas
     */
    public function salvarMonitorGridColunas(array $ocultas = [], ?string $clienteModo = null, ?array $extras = null): void
    {
        $this->monitorColunasOcultas = MonitorVendasGridColunasPreferences::normalize($ocultas);
        if ($clienteModo !== null) {
            $this->monitorClienteModo = MonitorVendasGridColunasPreferences::normalizeClienteModo($clienteModo);
        }
        if ($extras !== null) {
            $this->monitorColunasExtras = MonitorVendasGridColunasPreferences::normalizeExtras($extras);
        }
        MonitorVendasGridColunasPreferences::save(
            $this->monitorColunasOcultas,
            $this->monitorClienteModo,
            null,
            null,
            $this->monitorColunasExtras,
        );
        $this->skipRender();
    }

    public function restaurarMonitorGridColunasPadrao(): void
    {
        $this->monitorColunasOcultas = [];
        $this->monitorColunasExtras = [];
        $this->monitorClienteModo = MonitorVendasGridColunasPreferences::CLIENTE_NOME;
        MonitorVendasGridColunasPreferences::save(
            [],
            MonitorVendasGridColunasPreferences::CLIENTE_NOME,
            null,
            null,
            [],
        );
        $this->skipRender();
    }

    public function updatedFiltroCampo(): void
    {
        // Ao trocar o campo, reinicia o valor conforme o tipo de controle.
        $this->filtroValor = match ($this->filtroCampoTipo()) {
            'select' => 'todos',
            'multi' => '',
            default => '',
        };
        $this->clearListSelection();
        $this->resetTable();
    }

    public function updatedFiltroValor(): void
    {
        $this->clearListSelection();
        $this->resetTable();
    }

    protected function clearListSelection(): void
    {
        // Trait InteractsWithErpListPage (não usar parent:: — ListRecords não tem o método).
        // Zera flags E seleção em lote — evita ações sobre IDs fora do filtro atual.
        $this->selecionados = [];
        $this->highlightedRecordId = null;
        $this->pushSelecaoToDetalhePanel();
    }

    public function updatedPlataformaFilter(): void
    {
        $this->clearListSelection();
        $this->resetTable();
    }

    /**
     * Rótulos dos campos do filtro unificado (espelha as colunas do grid).
     *
     * @return array<string, string>
     */
    public function filtroCamposOptions(): array
    {
        return [
            'pedido' => 'Nº DAV',
            'venda' => 'Nº Pedido',
            'status' => 'Status',
            'cliente' => 'Cliente',
            'vendedor' => 'Vendedor',
            'data_abert' => 'Data Abertura',
            'data_fech' => 'Data Fechamento',
            'sincronizado' => 'Sincronizado',
            'desconto' => 'Desconto',
            'acrescimo' => 'Acréscimo',
            'tt_bruto' => 'TT Bruto',
            'tt_liquido' => 'TT Líquido',
            'meio_pgto' => 'Meio Pgto',
        ];
    }

    /**
     * Tipo de controle do valor para o campo atual: select | multi | date | number | text.
     */
    public function filtroCampoTipo(): string
    {
        return match ($this->filtroCampo) {
            'cliente', 'vendedor', 'status' => 'select',
            'meio_pgto' => 'multi',
            'data_abert', 'data_fech', 'sincronizado' => 'date',
            'desconto', 'acrescimo', 'tt_bruto', 'tt_liquido' => 'number',
            default => 'text',
        };
    }

    /**
     * Nome do cliente atualmente selecionado no filtro (para exibir no combobox).
     */
    public function filtroClienteNome(): string
    {
        if ($this->filtroCampo !== 'cliente' || ! is_numeric($this->filtroValor)) {
            return '';
        }

        return (string) (Person::query()->whereKey((int) $this->filtroValor)->value('nome_razao') ?? '');
    }

    /**
     * Opções do filtro Meio Pgto: cadastro ativo, sem duplicidade e sem varrer payload.
     *
     * @return array<string, string> descricao => rótulo
     */
    #[Computed]
    public function meiosPagamentoOptions(): array
    {
        $formas = FormaPagamento::query()
            ->where('ativo', true)
            ->orderBy('descricao')
            ->pluck('descricao')
            ->all();

        $rotulos = [];
        $vistos = [];

        foreach ($formas as $forma) {
            $forma = trim((string) $forma);
            if ($forma === '') {
                continue;
            }

            $chave = self::normalizarChaveMeioPagamento($forma);
            if ($chave === '' || isset($vistos[$chave])) {
                continue;
            }

            $vistos[$chave] = true;
            $rotulos[$forma] = self::rotuloMeioPagamento($forma);
        }

        return $rotulos;
    }

    /**
     * Dados do combo multi (checkboxes) do filtro Meio Pgto.
     *
     * @return array{itens: list<array{id: string, nome: string}>, selecionados: list<string>, rotulo: string, quantidade: int, aplicado: string}
     */
    public function filtroMeioPgtoCombo(): array
    {
        $options = $this->meiosPagamentoOptions;
        $selecionados = self::parseFiltroMeioPgtoValor((string) $this->filtroValor);
        // Mantém só IDs ainda existentes no cadastro (evita lixo de URL antiga).
        $selecionados = array_values(array_filter(
            $selecionados,
            fn (string $id): bool => array_key_exists($id, $options),
        ));

        $itens = [];
        foreach ($options as $id => $nome) {
            $itens[] = [
                'id' => (string) $id,
                'nome' => (string) $nome,
            ];
        }

        $quantidade = count($selecionados);
        $rotulo = match (true) {
            $quantidade === 0 => '<todos>',
            $quantidade === 1 => (string) ($options[$selecionados[0]] ?? $selecionados[0]),
            default => $quantidade.' selecionados',
        };

        return [
            'itens' => $itens,
            'selecionados' => $selecionados,
            'rotulo' => $rotulo,
            'quantidade' => $quantidade,
            'aplicado' => self::encodeFiltroMeioPgtoValor($selecionados),
        ];
    }

    /**
     * Valor do filtro multi: vazio/"todos" = todos; senão IDs separados por "|".
     *
     * @return list<string>
     */
    public static function parseFiltroMeioPgtoValor(string $valor): array
    {
        $raw = trim($valor);
        if ($raw === '' || $raw === 'todos') {
            return [];
        }

        $parts = preg_split('/\|/', $raw) ?: [];
        $out = [];
        $vistos = [];

        foreach ($parts as $parte) {
            $id = trim((string) $parte);
            if ($id === '' || isset($vistos[$id])) {
                continue;
            }
            $vistos[$id] = true;
            $out[] = $id;
        }

        return $out;
    }

    public static function encodeFiltroMeioPgtoValor(array $selecionados): string
    {
        $clean = [];
        $vistos = [];

        foreach ($selecionados as $id) {
            $id = trim((string) $id);
            if ($id === '' || $id === 'todos' || isset($vistos[$id])) {
                continue;
            }
            $vistos[$id] = true;
            $clean[] = $id;
        }

        return $clean === [] ? '' : implode('|', $clean);
    }

    /**
     * Vendas com pelo menos uma das formas marcadas.
     * Prioriza pagamentos reais (payload.pagamentos / PDV); cabeçalho só sem detalhe.
     */
    protected function aplicarFiltroMeioPgto(Builder $query, string $valorRaw): void
    {
        MonitorMeioPgtoQuery::apply($query, self::parseFiltroMeioPgtoValor($valorRaw));
    }

    /**
     * @return list<string> variantes em minúsculas para LIKE (original + ASCII).
     */
    public static function variantesBuscaMeioPagamento(string $valor): array
    {
        return MonitorMeioPgtoQuery::variantesBusca($valor);
    }

    public static function normalizarChaveMeioPagamento(string $descricao): string
    {
        return MonitorMeioPgtoQuery::normalizarChave($descricao);
    }

    public static function rotuloMeioPagamento(string $descricao): string
    {
        $chave = self::normalizarChaveMeioPagamento($descricao);

        return match ($chave) {
            'DINHEIRO' => 'Dinheiro',
            'PIX' => 'PIX',
            'POS DEBITO' => 'POS Débito',
            'POS CREDITO' => 'POS Crédito',
            'CREDIARIO' => 'Crediário',
            'CARTAO CREDITO', 'CARTAO DE CREDITO' => 'Cartão Crédito',
            'CARTAO DEBITO', 'CARTAO DE DEBITO' => 'Cartão Débito',
            'CARTAO' => 'Cartão',
            'BOLETO' => 'Boleto',
            'CHEQUE' => 'Cheque',
            default => mb_convert_case(mb_strtolower(trim($descricao), 'UTF-8'), MB_CASE_TITLE, 'UTF-8'),
        };
    }

    /**
     * Opções de valor para o campo atual quando ele for do tipo "select".
     *
     * @return array<int|string, string>
     */
    public function filtroValorOptions(): array
    {
        return match ($this->filtroCampo) {
            'cliente' => $this->clientesOptions,
            'vendedor' => $this->vendedoresOptions,
            'status' => ForcaVendasOrder::situacaoLabels(),
            'meio_pgto' => $this->meiosPagamentoOptions,
            default => [],
        };
    }

    /**
     * Dados do combo compacto do filtro unificado (select).
     *
     * @return array{itens: list<array{id: string, nome: string}>, valor: string, rotulo: string, todos: string}
     */
    public function filtroSelectCombo(): array
    {
        return $this->montarSelectCombo(
            $this->filtroValorOptions(),
            (string) $this->filtroValor,
            '<todos>',
        );
    }

    /**
     * Dados do combo compacto de plataforma.
     *
     * @return array{itens: list<array{id: string, nome: string}>, valor: string, rotulo: string, todos: string}
     */
    public function plataformaSelectCombo(): array
    {
        return $this->montarSelectCombo(
            $this->plataformaOptions(),
            (string) $this->plataformaFilter,
            '<todas>',
        );
    }

    /**
     * @param  array<int|string, string>  $options
     * @return array{itens: list<array{id: string, nome: string}>, valor: string, rotulo: string, todos: string}
     */
    private function montarSelectCombo(array $options, string $valorAtual, string $todosLabel): array
    {
        $itens = [];

        foreach ($options as $id => $nome) {
            $itens[] = [
                'id' => (string) $id,
                'nome' => (string) $nome,
            ];
        }

        $valor = $valorAtual === '' ? 'todos' : $valorAtual;
        $rotulo = $todosLabel;
        if ($valor !== 'todos') {
            $rotulo = (string) ($options[$valor]
                ?? (is_numeric($valor) ? ($options[(int) $valor] ?? $valor) : $valor));
        }

        return [
            'itens' => $itens,
            'valor' => $valor,
            'rotulo' => $rotulo,
            'todos' => $todosLabel,
        ];
    }

    /**
     * Opções do filtro dedicado de plataforma/canal de venda.
     *
     * @return array<string, string>
     */
    public function plataformaOptions(): array
    {
        return [
            'mobile' => 'Vendas Mobile',
            'fv' => 'Força de Vendas',
            'tela' => 'Tela de Vendas',
            'erp' => 'ERP',
            'vi' => 'Vendas Internas',
            'meli' => 'Mercado Livre',
            'tiktok' => 'TikTok Shop',
            'ifood' => 'Ifood',
            'ecommerce' => 'Ecommerce',
        ];
    }

    /**
     * True enquanto há overlay operacional (poll não deve remontar a grade).
     */
    public function monitorOperacaoEmAndamento(): bool
    {
        return $this->faturarProgressOpen
            || $this->cancelarProgressOpen
            || $this->reabrirProgressOpen
            || $this->nfeLoteProgressOpen
            || $this->clonarProgressOpen
            || $this->nfceTransmitindo
            || $this->nfceImprimirConfirmOpen;
    }

    /**
     * Atualização automática silenciosa (sem notificação), mantendo a página.
     * Sem mudança nos pedidos: só a consulta de assinatura, sem render.
     */
    public function pollRefresh(): void
    {
        if ($this->monitorOperacaoEmAndamento()) {
            $this->skipRender();

            return;
        }

        $assinatura = $this->lerAssinaturaPedidos();

        if ($this->pollAssinatura === '') {
            // Primeiro ciclo após abrir a tela: a grade acabou de ser renderizada.
            $this->guardarAssinaturaPedidos($assinatura);
            $this->skipRender();

            return;
        }

        $mesmaAssinatura = $assinatura['hash'] === $this->pollAssinatura;

        if ($mesmaAssinatura
            && (time() - $this->pollRenderizadoEm) < self::POLL_RENDER_FORCADO_SEGUNDOS) {
            $this->skipRender();

            return;
        }

        // Mesma assinatura: só atualiza colunas derivadas (NF/PIX) — totais vêm do cache.
        $this->aplicarAtualizacaoTabela($assinatura, syncDetalhe: ! $mesmaAssinatura);
    }

    /**
     * Mudança de filtro: volta para a página 1 (comportamento do Filament).
     */
    public function resetTable(): void
    {
        parent::resetTable();

        $this->totaisCacheKey = '';
        $this->totaisCachePayload = [];
        unset($this->totaisFiltrados, $this->totalFiltrado);
        $this->guardarAssinaturaPedidos($this->lerAssinaturaPedidos());
    }

    /**
     * Recarrega a grade após ações (avisos, faturamento, cancelamento, liberação)
     * sem voltar para a página 1.
     */
    protected function atualizarTabelaMantendoPagina(): void
    {
        $this->totaisCacheKey = '';
        $this->totaisCachePayload = [];
        $this->aplicarAtualizacaoTabela($this->lerAssinaturaPedidos(), syncDetalhe: true);
    }

    /**
     * @param  array{hash: string, total: int}  $assinatura
     */
    private function aplicarAtualizacaoTabela(array $assinatura, bool $syncDetalhe = false): void
    {
        $this->guardarAssinaturaPedidos($assinatura);
        $this->ajustarPaginaAoTotal($assinatura['total']);
        $this->flushCachedTableRecords();
        $this->podarSelecaoOrfa();

        if ($syncDetalhe || $this->highlightedRecordId !== null) {
            $this->pushSelecaoToDetalhePanel();
        }
    }

    /**
     * Remove da seleção IDs que não pertencem mais à empresa ativa.
     */
    private function podarSelecaoOrfa(): void
    {
        if ($this->selecionados === [] && $this->highlightedRecordId === null) {
            return;
        }

        $ids = collect($this->selecionados)
            ->map(fn ($id): int => (int) $id)
            ->filter()
            ->values();

        if ($this->highlightedRecordId) {
            $ids->push((int) $this->highlightedRecordId);
        }

        $validos = ForcaVendasMonitorResource::ordersQuery()
            ->whereIn('id', $ids->unique()->all())
            ->pluck('id')
            ->map(fn ($id): string => (string) $id)
            ->all();

        $this->selecionados = array_values(array_filter(
            $this->selecionados,
            fn (mixed $id): bool => in_array((string) $id, $validos, true),
        ));

        if ($this->highlightedRecordId !== null
            && ! in_array((string) $this->highlightedRecordId, $validos, true)) {
            $this->highlightedRecordId = null;
        }
    }

    /**
     * @param  array{hash: string, total: int}  $assinatura
     */
    private function guardarAssinaturaPedidos(array $assinatura): void
    {
        $this->pollAssinatura = $assinatura['hash'];
        $this->pollRenderizadoEm = time();
    }

    /**
     * Se a página atual deixou de existir, vai para a última disponível.
     */
    private function ajustarPaginaAoTotal(int $total): void
    {
        $porPagina = $this->getTableRecordsPerPage();

        if (! is_numeric($porPagina) || (int) $porPagina <= 0) {
            return;
        }

        $ultima = max(1, (int) ceil($total / (int) $porPagina));

        if ((int) $this->getTablePage() > $ultima) {
            $this->setPage($ultima, $this->getTablePaginationPageName());
        }
    }

    /**
     * Uma única consulta agregada com os mesmos filtros da grade (sem eager load
     * nem ordenação) + versão em cache das vendas (número do pedido na grade).
     *
     * @return array{hash: string, total: int}
     */
    private function lerAssinaturaPedidos(): array
    {
        $query = $this->getFilteredTableQuery();

        if (! $query) {
            return ['hash' => '', 'total' => 0];
        }

        $base = $query->toBase();
        $grammar = $base->getGrammar();
        $updatedAt = $grammar->wrap($query->qualifyColumn('updated_at'));
        $id = $grammar->wrap($query->qualifyColumn($query->getModel()->getKeyName()));

        $row = $base
            ->reorder()
            ->select([
                DB::raw('COUNT(*) as total'),
                DB::raw("MAX({$updatedAt}) as max_updated"),
                DB::raw("MAX({$id}) as max_id"),
            ])
            ->first();

        $total = (int) ($row->total ?? 0);

        // Inclui a assinatura do filtro: evita colisão entre vendedores/filtros
        // com o mesmo COUNT/MAX e impede o poll de reutilizar totais/estado alheios.
        return [
            'hash' => md5(implode('|', [
                $total,
                (string) ($row->max_updated ?? ''),
                (string) ($row->max_id ?? ''),
                ErpDataSyncVersion::current(ErpDataSyncVersion::CHANNEL_SALES),
                $this->situacaoFilter,
                $this->filtroCampo,
                (string) $this->filtroValor,
                $this->plataformaFilter,
                (string) $this->periodoDeApplied,
                (string) $this->periodoAteApplied,
            ])),
            'total' => $total,
        ];
    }

    // ---- Seleção em lote ---------------------------------------------------

    /**
     * Marca/desmarca a flag da linha e acompanha o destaque do pedido.
     * skipRender: não remonta a EmbeddedTable; o painel filho atualiza detalhe/barra.
     */
    public function alternarSelecionado(int|string $recordId): void
    {
        $key = (string) $recordId;
        $index = array_search($key, $this->selecionados, true);

        if ($index !== false) {
            unset($this->selecionados[$index]);
            $this->selecionados = array_values($this->selecionados);
            // Mantém highlightedRecordId: azul claro + detalhe após desmarcar.

            $this->pushSelecaoToDetalhePanel();
            $this->skipRender();

            return;
        }

        $this->selecionados[] = $key;
        $this->highlightedRecordId = (int) $recordId;
        $this->pushSelecaoToDetalhePanel();
        $this->skipRender();
    }

    /**
     * Compat: antes fazia full render (~1 MB). Agora só sincroniza o painel filho.
     * Mantido para rollback / chamadas legadas; o checkbox não usa mais debounce.
     */
    public function syncSelecaoUi(): void
    {
        $this->pushSelecaoToDetalhePanel();
        $this->skipRender();
    }

    /**
     * Notifica o Livewire filho (detalhe + barra) sem remontar a tabela do pai.
     */
    protected function pushSelecaoToDetalhePanel(): void
    {
        $this->dispatch(
            'fv-monitor-selecao',
            selecionados: $this->selecionados,
            highlightedRecordId: $this->highlightedRecordId,
            nfeLoteProgressOpen: $this->nfeLoteProgressOpen,
            faturarProgressOpen: $this->faturarProgressOpen,
            cancelarProgressOpen: $this->cancelarProgressOpen,
            reabrirProgressOpen: $this->reabrirProgressOpen,
            clonarProgressOpen: $this->clonarProgressOpen,
            nfceImprimirConfirmOpen: $this->nfceImprimirConfirmOpen,
            nfceTransmitindo: $this->nfceTransmitindo,
        )->to(ForcaVendasMonitorDetalhePanel::class);
    }

    /**
     * Imprime os pedidos marcados em um único relatório A4 (vários blocos por folha).
     * Prefere DAV/orçamento; se faturado sem DAV, usa a venda.
     */
    public function imprimirSelecionados(): void
    {
        $orders = $this->pedidosSelecionados();

        if ($orders->isEmpty()) {
            $this->avisa('Selecione ao menos um pedido para imprimir.', 'warning');

            return;
        }

        $ids = [];
        $semDocumento = 0;

        foreach ($orders as $order) {
            $pedidoId = (int) ($order->pedido_id ?? 0);
            $vendaId = (int) ($order->venda_id ?? 0);

            if ($pedidoId <= 0 && $vendaId <= 0) {
                $semDocumento++;

                continue;
            }

            $ids[] = (int) $order->id;
        }

        if ($ids === []) {
            $this->avisa('Nenhum dos pedidos selecionados possui DAV/orçamento ou venda para imprimir.', 'warning');

            return;
        }

        $url = route('erp.reports.monitor-pedidos', [
            'ids' => implode(',', $ids),
            'auto' => 1,
        ]);

        $this->js('window.location.assign('.Js::from($url).');');

        if ($semDocumento > 0) {
            $this->avisa(
                'Abrindo impressão de '.count($ids).' pedido(s). Sem documento: '.$semDocumento.'.',
                'warning',
            );
        }
    }

    /**
     * Estado do botão Emitir NF-e / Lote conforme a seleção.
     *
     * @return array{enabled: bool, label: string, title: string, mode: string, venda_ids: list<int>}
     */
    // ---- Ações -------------------------------------------------------------

    /**
     * Fatura em lote os pedidos pendentes selecionados: para cada um gera a
     * Venda de retaguarda, dá baixa no estoque e cria as contas a receber.
     */
    public function faturarSelecionados(): void
    {
        if ($this->faturarProgressOpen) {
            return;
        }

        $orders = $this->pedidosSelecionados();

        if ($orders->isEmpty()) {
            $this->avisa('Selecione ao menos um pedido para faturar.', 'warning');

            return;
        }

        $candidatos = [];
        $podeFaturarFinanceiro = FaturamentoPendenciaFinanceiraGuard::podeFaturarSemLiberacaoFinanceira(
            ErpContext::currentEmpresaId(),
        );

        foreach ($orders as $order) {
            if ($order->situacao === ForcaVendasOrder::SITUACAO_FATURADO) {
                continue;
            }

            if (
                $order->situacao === ForcaVendasOrder::SITUACAO_FINANCEIRO
                && ! $podeFaturarFinanceiro
            ) {
                continue;
            }

            if ($order->situacao === ForcaVendasOrder::SITUACAO_CANCELADO || ! $order->pedido) {
                continue;
            }

            if ($order->venda_id) {
                $statusVenda = (string) ($order->venda?->status ?? '');

                if ($statusVenda === Venda::STATUS_FECHADO) {
                    continue;
                }
            }

            $candidatos[] = $order;
        }

        if ($candidatos === []) {
            $this->avisa('Nenhum pedido pendente selecionado para faturar.', 'warning');

            return;
        }

        foreach ($candidatos as $order) {
            if (! $this->pedidoTemFormaPagamento($order)) {
                $this->avisa(
                    'DAV '.($order->pedido?->numero ?? $order->id).': sem forma de pagamento. Não é possível faturar.',
                    'warning',
                );

                return;
            }
        }

        $this->faturarFila = [];

        foreach ($candidatos as $order) {
            $this->faturarFila[] = [
                'id' => (int) $order->getKey(),
                'numero' => $this->numeroPedidoFaturamento($order),
            ];
        }

        $this->faturarIgnorados = $orders->count() - count($candidatos);
        $this->faturarFilaIndex = 0;
        $this->faturarResultados = [];
        $this->faturarAtual = 0;
        $this->faturarTotal = count($this->faturarFila);
        $this->faturarProgressStatus = 'Preparando faturamento...';
        $this->faturarProgressOpen = true;
        $this->pushSelecaoToDetalhePanel();
        $this->js(<<<'JS'
            queueMicrotask(() => {
                if (window.__erpFvMonFaturarRun) {
                    window.__erpFvMonFaturarRun($wire);
                }
            });
        JS);
    }

    /**
     * @return array{done: bool, atual: int, total: int, numero: string}
     */
    public function prepararProximoFaturamento(): array
    {
        if (! $this->faturarProgressOpen || $this->faturarFila === []) {
            return ['done' => true, 'atual' => 0, 'total' => 0, 'numero' => ''];
        }

        if ($this->faturarFilaIndex >= count($this->faturarFila)) {
            return [
                'done' => true,
                'atual' => $this->faturarTotal,
                'total' => $this->faturarTotal,
                'numero' => '',
            ];
        }

        $item = $this->faturarFila[$this->faturarFilaIndex];
        $this->faturarAtual = $this->faturarFilaIndex + 1;
        $this->faturarProgressStatus = 'Faturando pedido '.$item['numero'].' ('.$this->faturarAtual.' de '.$this->faturarTotal.')';

        return [
            'done' => false,
            'atual' => $this->faturarAtual,
            'total' => $this->faturarTotal,
            'numero' => $item['numero'],
        ];
    }

    /**
     * @return array{ok: bool, done: bool, atual: int, total: int, numero: string, etapa: string, erro: ?string}
     */
    public function processarProximoFaturamento(): array
    {
        $vazio = [
            'ok' => false,
            'done' => true,
            'atual' => $this->faturarTotal,
            'total' => $this->faturarTotal,
            'numero' => '',
            'etapa' => '',
            'erro' => null,
        ];

        if (! $this->faturarProgressOpen || $this->faturarFilaIndex >= count($this->faturarFila)) {
            return $vazio;
        }

        $item = $this->faturarFila[$this->faturarFilaIndex];
        $numero = (string) $item['numero'];
        $etapa = 'Validando pedido';
        $ok = false;
        $erro = null;

        $order = ForcaVendasMonitorResource::ordersQuery()->with('pedido')->find((int) $item['id']);

        if (! $order instanceof ForcaVendasOrder || $order->pedido === null) {
            $erro = 'Pedido não encontrado.';
        } else {
            try {
                $serv = new ForcaVendasFaturamentoService();
                DB::transaction(function () use ($serv, $order, &$etapa): void {
                    $serv->faturar($order, $order->pedido, function (string $nome) use (&$etapa): void {
                        $etapa = $nome;
                    });
                });
                $ok = true;
                $etapa = 'Pedido '.$numero.' faturado';
            } catch (\Throwable $e) {
                $erro = $e->getMessage();
            }
        }

        $this->faturarResultados[] = [
            'id' => (string) $item['id'],
            'ok' => $ok,
            'numero' => $numero,
            'etapa' => $etapa,
            'erro' => $erro,
        ];
        $this->faturarFilaIndex++;
        $this->faturarAtual = min($this->faturarFilaIndex, $this->faturarTotal);

        if (! $ok) {
            $this->faturarProgressStatus = 'Pedido '.$numero.' — falha em '.$etapa.($erro ? ': '.$erro : '');
        }

        return [
            'ok' => $ok,
            'done' => $this->faturarFilaIndex >= count($this->faturarFila),
            'atual' => $this->faturarAtual,
            'total' => $this->faturarTotal,
            'numero' => $numero,
            'etapa' => $etapa,
            'erro' => $erro,
        ];
    }

    public function concluirFaturamentoMonitor(): void
    {
        $faturadosIds = [];
        $erros = 0;
        $ultimoErro = '';

        foreach ($this->faturarResultados as $resultado) {
            if ($resultado['ok']) {
                $faturadosIds[] = (string) $resultado['id'];

                continue;
            }

            $erros++;
            $ultimoErro = trim(($resultado['etapa'] ?? '').($resultado['erro'] ? ': '.$resultado['erro'] : ''));
        }

        $faturados = count($faturadosIds);
        $ignorados = $this->faturarIgnorados;

        if ($faturados > 0) {
            $this->selecionados = $erros === 0
                ? []
                : array_values(array_filter(
                    $this->selecionados,
                    fn (mixed $id): bool => ! in_array((string) $id, $faturadosIds, true),
                ));

            if ($this->highlightedRecordId !== null
                && ($erros === 0 || in_array((string) $this->highlightedRecordId, $faturadosIds, true))) {
                $this->highlightedRecordId = null;
            }

            $this->js(
                'requestAnimationFrame(() => {'
                .'const todos = '.Js::from($erros === 0).';'
                .'const ids = '.Js::from($faturadosIds).';'
                .'document.querySelectorAll(".erp-fv-monitor-page .erp-fv-mon__check").forEach((el) => {'
                .'if (!todos && !ids.includes(String(el.value))) return;'
                .'el.checked = false;'
                .'el.removeAttribute("checked");'
                .'el.closest(".fi-ta-row")?.classList.remove("erp-row-selected");'
                .'});'
                .'});'
            );
        }

        $this->faturarProgressOpen = false;
        $this->faturarFila = [];
        $this->faturarFilaIndex = 0;
        $this->faturarResultados = [];
        $this->faturarAtual = 0;
        $this->faturarTotal = 0;
        $this->faturarProgressStatus = '';

        $msg = "Faturados: {$faturados}."
            . ($ignorados > 0 ? " Ignorados: {$ignorados}." : '')
            . ($erros > 0 ? " Com erro: {$erros}." : '')
            . ($erros > 0 && $ultimoErro !== '' ? ' '.$ultimoErro : '');

        $this->avisa($msg, $erros > 0 ? 'warning' : 'success');
        $this->pushSelecaoToDetalhePanel();
    }

    private function numeroPedidoFaturamento(ForcaVendasOrder $order): string
    {
        $dav = preg_replace('/\D/', '', (string) ($order->pedido?->numero ?? ''));
        $dav = ltrim((string) $dav, '0');

        if ($dav !== '') {
            return $dav;
        }

        return (string) $order->getKey();
    }

    /**
     * Abre o modal de motivo para cancelar os pedidos faturados selecionados.
     */
    public function pedirCancelarSelecionados(): void
    {
        if ($this->cancelarProgressOpen) {
            return;
        }

        $orders = $this->pedidosSelecionados();

        if ($orders->isEmpty()) {
            $this->avisa('Selecione ao menos um pedido para cancelar.', 'warning');

            return;
        }

        $empresa = ErpContext::currentEmpresa();
        $this->cancelarPedidosQuantidade = $orders->count();
        $this->cancelarPedidosMotivo = ($empresa && (bool) $empresa->param_fiscal_motivo_estorno_automatico)
            ? PdvEstornoMotivo::MOTIVO_AUTOMATICO
            : '';
        $this->cancelarPedidosModalOpen = true;
    }

    public function closeCancelarPedidosModal(): void
    {
        $this->cancelarPedidosModalOpen = false;
        $this->cancelarPedidosMotivo = '';
        $this->cancelarPedidosQuantidade = 0;
    }

    /**
     * Monta a fila e abre o progresso. Cada pedido é cancelado numa chamada seguinte.
     */
    public function confirmCancelarSelecionados(): void
    {
        if ($this->cancelarProgressOpen || ! $this->cancelarPedidosModalOpen) {
            return;
        }

        $motivo = PdvEstornoMotivo::normalize($this->cancelarPedidosMotivo);
        $erroMotivo = PdvEstornoMotivo::validate($motivo, PdvEstornoMotivo::MIN_LENGTH_MONITOR_FV);

        if ($erroMotivo !== null) {
            $this->avisa($erroMotivo, 'warning');

            return;
        }

        $orders = $this->pedidosSelecionados();

        if ($orders->isEmpty()) {
            $this->closeCancelarPedidosModal();
            $this->avisa('Selecione ao menos um pedido para cancelar.', 'warning');

            return;
        }

        $this->cancelarMotivoAplicado = $motivo;
        $this->cancelarFila = [];

        foreach ($orders as $order) {
            $this->cancelarFila[] = [
                'id' => (int) $order->getKey(),
                'numero' => $this->numeroPedidoFaturamento($order),
                'pendente' => ! $order->venda_id,
            ];
        }

        $this->cancelarFilaIndex = 0;
        $this->cancelarResultados = [];
        $this->cancelarBoletoAutorizadoId = null;
        $this->cancelarAtual = 0;
        $this->cancelarTotal = count($this->cancelarFila);
        $this->cancelarProgressStatus = 'Preparando cancelamento...';
        $this->cancelarProgressOpen = true;
        $this->closeCancelarPedidosModal();
        $this->pushSelecaoToDetalhePanel();
        $this->js(<<<'JS'
            queueMicrotask(() => {
                if (window.__erpFvMonCancelarRun) {
                    window.__erpFvMonCancelarRun($wire);
                }
            });
        JS);
    }

    /**
     * @return array{done: bool, atual: int, total: int, numero: string, pendente: bool}
     */
    public function prepararProximoCancelamento(): array
    {
        if (! $this->cancelarProgressOpen || $this->cancelarFilaIndex >= count($this->cancelarFila)) {
            return [
                'done' => true,
                'atual' => $this->cancelarTotal,
                'total' => $this->cancelarTotal,
                'numero' => '',
                'pendente' => false,
            ];
        }

        $item = $this->cancelarFila[$this->cancelarFilaIndex];
        $this->cancelarAtual = $this->cancelarFilaIndex + 1;
        $this->cancelarProgressStatus = 'Cancelando pedido '.$item['numero'].' ('.$this->cancelarAtual.' de '.$this->cancelarTotal.')';

        return [
            'done' => false,
            'atual' => $this->cancelarAtual,
            'total' => $this->cancelarTotal,
            'numero' => $item['numero'],
            'pendente' => (bool) $item['pendente'],
        ];
    }

    /**
     * @return array{ok: bool, done: bool, aguardandoBoleto: bool, atual: int, total: int, numero: string, etapa: string, erro: ?string, mensagem: string}
     */
    public function processarProximoCancelamento(): array
    {
        $vazio = $this->respostaCancelamento(false, true, false, '', '', null, '');

        if (! $this->cancelarProgressOpen || $this->cancelarFilaIndex >= count($this->cancelarFila)) {
            return $vazio;
        }

        $item = $this->cancelarFila[$this->cancelarFilaIndex];
        $numero = (string) $item['numero'];
        $etapa = 'Validando pedido';
        $order = ForcaVendasMonitorResource::ordersQuery()->with('pedido')->find((int) $item['id']);

        if (! $order instanceof ForcaVendasOrder) {
            return $this->registrarResultadoCancelamento($item, false, $etapa, 'Pedido não encontrado.');
        }

        try {
            (new ForcaVendasMonitorCancelamentoService())->cancelar(
                $order,
                $this->cancelarMotivoAplicado,
                $numero,
                (int) $this->cancelarBoletoAutorizadoId === (int) $order->getKey(),
                function (string $nome) use (&$etapa): void {
                    $etapa = $nome;
                },
            );
        } catch (ForcaVendasCancelamentoBoletoPendenteException $e) {
            $this->cancelarProgressStatus = $e->getMessage();

            return $this->respostaCancelamento(
                false,
                false,
                true,
                $numero,
                'Verificando boleto bancário',
                null,
                $e->getMessage(),
            );
        } catch (\Throwable $e) {
            return $this->registrarResultadoCancelamento($item, false, $etapa, $e->getMessage());
        }

        $this->cancelarBoletoAutorizadoId = null;

        return $this->registrarResultadoCancelamento($item, true, 'Finalizando pedido', null);
    }

    public function autorizarBaixaBoletoCancelamento(): void
    {
        if (! $this->cancelarProgressOpen || $this->cancelarFilaIndex >= count($this->cancelarFila)) {
            return;
        }

        $this->cancelarBoletoAutorizadoId = (int) $this->cancelarFila[$this->cancelarFilaIndex]['id'];
    }

    /**
     * @return array{ok: bool, done: bool, aguardandoBoleto: bool, atual: int, total: int, numero: string, etapa: string, erro: ?string, mensagem: string}
     */
    public function recusarBaixaBoletoCancelamento(): array
    {
        if (! $this->cancelarProgressOpen || $this->cancelarFilaIndex >= count($this->cancelarFila)) {
            return $this->respostaCancelamento(false, true, false, '', '', null, '');
        }

        $item = $this->cancelarFila[$this->cancelarFilaIndex];

        return $this->registrarResultadoCancelamento(
            $item,
            false,
            'Verificando boleto bancário',
            'Baixa do boleto não confirmada.',
        );
    }

    public function concluirCancelamentoMonitor(): void
    {
        $canceladosIds = [];
        $falhas = [];

        foreach ($this->cancelarResultados as $resultado) {
            if ($resultado['ok']) {
                $canceladosIds[] = (string) $resultado['id'];

                continue;
            }

            $falhas[] = 'Pedido '.$resultado['numero'].' — '
                .trim((string) ($resultado['etapa'] ?? ''))
                .($resultado['erro'] ? ': '.$resultado['erro'] : '');
        }

        $cancelados = count($canceladosIds);

        if ($cancelados > 0) {
            $this->selecionados = $falhas === []
                ? []
                : array_values(array_filter(
                    $this->selecionados,
                    fn (mixed $id): bool => ! in_array((string) $id, $canceladosIds, true),
                ));

            if ($this->highlightedRecordId !== null
                && ($falhas === [] || in_array((string) $this->highlightedRecordId, $canceladosIds, true))) {
                $this->highlightedRecordId = null;
            }

            $this->js(
                'requestAnimationFrame(() => {'
                .'const todos = '.Js::from($falhas === []).';'
                .'const ids = '.Js::from($canceladosIds).';'
                .'document.querySelectorAll(".erp-fv-monitor-page .erp-fv-mon__check").forEach((el) => {'
                .'if (!todos && !ids.includes(String(el.value))) return;'
                .'el.checked = false;'
                .'el.removeAttribute("checked");'
                .'el.closest(".fi-ta-row")?.classList.remove("erp-row-selected");'
                .'});'
                .'});'
            );
        }

        $this->cancelarProgressOpen = false;
        $this->cancelarFila = [];
        $this->cancelarFilaIndex = 0;
        $this->cancelarResultados = [];
        $this->cancelarBoletoAutorizadoId = null;
        $this->cancelarAtual = 0;
        $this->cancelarTotal = 0;
        $this->cancelarProgressStatus = '';
        $this->cancelarMotivoAplicado = '';

        $msg = "Cancelados: {$cancelados}.";

        if ($falhas !== []) {
            $msg .= ' '.implode(' ', $falhas);
        }

        $this->avisa($msg, $falhas === [] ? 'success' : 'warning');
        $this->pushSelecaoToDetalhePanel();
    }

    /**
     * @param  array{id: int, numero: string, pendente: bool}  $item
     * @return array{ok: bool, done: bool, aguardandoBoleto: bool, atual: int, total: int, numero: string, etapa: string, erro: ?string, mensagem: string}
     */
    private function registrarResultadoCancelamento(array $item, bool $ok, string $etapa, ?string $erro): array
    {
        $numero = (string) $item['numero'];
        $this->cancelarResultados[] = [
            'id' => (string) $item['id'],
            'ok' => $ok,
            'numero' => $numero,
            'etapa' => $etapa,
            'erro' => $erro,
        ];
        $this->cancelarBoletoAutorizadoId = null;
        $this->cancelarFilaIndex++;
        $this->cancelarAtual = min($this->cancelarFilaIndex, $this->cancelarTotal);

        if (! $ok) {
            $this->cancelarProgressStatus = 'Pedido '.$numero.' — falha em '.$etapa.($erro ? ': '.$erro : '');
        }

        return $this->respostaCancelamento(
            $ok,
            $this->cancelarFilaIndex >= count($this->cancelarFila),
            false,
            $numero,
            $etapa,
            $erro,
            '',
        );
    }

    /**
     * @return array{ok: bool, done: bool, aguardandoBoleto: bool, atual: int, total: int, numero: string, etapa: string, erro: ?string, mensagem: string}
     */
    private function respostaCancelamento(
        bool $ok,
        bool $done,
        bool $aguardandoBoleto,
        string $numero,
        string $etapa,
        ?string $erro,
        string $mensagem,
    ): array {
        return [
            'ok' => $ok,
            'done' => $done,
            'aguardandoBoleto' => $aguardandoBoleto,
            'atual' => $this->cancelarAtual,
            'total' => $this->cancelarTotal,
            'numero' => $numero,
            'etapa' => $etapa,
            'erro' => $erro,
            'mensagem' => $mensagem,
        ];
    }

    /**
     * @deprecated Use pedirCancelarSelecionados / confirmCancelarSelecionados.
     */
    public function estornarSelecionados(): void
    {
        $this->pedirCancelarSelecionados();
    }

    /**
     * Reabre um pedido por vez. Faturado estorna como o Cancelar e volta a pendente.
     */
    public function reabrirPedido(): void
    {
        if ($this->reabrirProgressOpen) {
            return;
        }

        if (count($this->selecionados) > 1) {
            $this->avisa('Reabrir apenas um pedido por vez. Desmarque a seleção em lote.', 'warning');

            return;
        }

        $orderId = count($this->selecionados) === 1
            ? (int) $this->selecionados[0]
            : 0;

        if ($orderId <= 0) {
            $this->avisa('Selecione um pedido para reabrir.', 'warning');

            return;
        }

        $order = ForcaVendasMonitorResource::ordersQuery()->with('pedido')->find($orderId);

        if (! $order instanceof ForcaVendasOrder) {
            $this->avisa('Pedido não encontrado.', 'warning');

            return;
        }

        $this->reabrirOrderId = (int) $order->getKey();
        $this->reabrirNumero = $this->numeroPedidoFaturamento($order);
        $this->reabrirBoletoAutorizadoId = null;
        $this->reabrirOk = false;
        $this->reabrirSemVenda = false;
        $this->reabrirTemBoleto = false;
        $this->reabrirEtapa = '';
        $this->reabrirErro = '';
        $this->reabrirProgressStatus = 'Preparando reabertura...';
        $this->reabrirProgressOpen = true;
        $this->pushSelecaoToDetalhePanel();
        $this->js(<<<'JS'
            queueMicrotask(() => {
                if (window.__erpFvMonReabrirRun) {
                    window.__erpFvMonReabrirRun($wire);
                }
            });
        JS);
    }

    /**
     * Administrador libera o bloqueio EM EDIÇÃO NO FV (confirmação no botão, registro no histórico).
     */
    public function liberarEdicaoFv(): void
    {
        $admin = auth()->user();

        if (! $admin instanceof \App\Models\User || ! $admin->is_admin) {
            $this->avisa('Somente o administrador pode liberar a edição no Força de Vendas.', 'warning');

            return;
        }

        if (count($this->selecionados) !== 1) {
            $this->avisa('Selecione um único pedido em edição no Força de Vendas.', 'warning');

            return;
        }

        $order = ForcaVendasMonitorResource::ordersQuery()->find((int) $this->selecionados[0]);

        if (! $order instanceof ForcaVendasOrder) {
            $this->avisa('Pedido não encontrado.', 'warning');

            return;
        }

        try {
            $r = app(ForcaVendasEdicaoLockService::class)->liberarPeloAdmin($order, $admin);
        } catch (\Throwable $e) {
            report($e);
            $this->avisa('Não foi possível liberar a edição: '.$e->getMessage(), 'danger');

            return;
        }

        $this->avisa($r['message'], $r['ok'] ? 'success' : 'warning');
        $this->pushSelecaoToDetalhePanel();
    }

    /**
     * @return array{ok: bool, aguardandoBoleto: bool, numero: string, etapa: string, erro: ?string, mensagem: string, semVenda: bool, temBoleto: bool}
     */
    public function processarReabertura(): array
    {
        $vazio = $this->respostaReabertura(false, false, '', '', null, '', false, false);

        if (! $this->reabrirProgressOpen || ! $this->reabrirOrderId) {
            return $vazio;
        }

        $numero = $this->reabrirNumero;
        $etapa = 'Validando pedido';
        $order = ForcaVendasMonitorResource::ordersQuery()->with('pedido')->find($this->reabrirOrderId);

        if (! $order instanceof ForcaVendasOrder) {
            return $this->guardarReabertura(false, $numero, $etapa, 'Pedido não encontrado.', false, false);
        }

        try {
            $info = (new ForcaVendasMonitorCancelamentoService())->reabrir(
                $order,
                $numero,
                (int) $this->reabrirBoletoAutorizadoId === (int) $order->getKey(),
                function (string $nome) use (&$etapa): void {
                    $etapa = $nome;
                },
            );
        } catch (ForcaVendasCancelamentoBoletoPendenteException $e) {
            $this->reabrirTemBoleto = true;
            $this->reabrirProgressStatus = $e->getMessage();

            return $this->respostaReabertura(
                false,
                true,
                $numero,
                'Verificando boleto bancário',
                null,
                $e->getMessage(),
                false,
                true,
            );
        } catch (\Throwable $e) {
            return $this->guardarReabertura(false, $numero, $etapa, $e->getMessage(), false, $this->reabrirTemBoleto);
        }

        $this->reabrirBoletoAutorizadoId = null;

        return $this->guardarReabertura(true, $numero, 'Reabrindo pedido', null, $info['sem_venda'], $info['tem_boleto']);
    }

    public function autorizarBaixaBoletoReabertura(): void
    {
        if (! $this->reabrirProgressOpen || ! $this->reabrirOrderId) {
            return;
        }

        $this->reabrirBoletoAutorizadoId = $this->reabrirOrderId;
    }

    /**
     * @return array{ok: bool, aguardandoBoleto: bool, numero: string, etapa: string, erro: ?string, mensagem: string, semVenda: bool, temBoleto: bool}
     */
    public function recusarBaixaBoletoReabertura(): array
    {
        return $this->guardarReabertura(
            false,
            $this->reabrirNumero,
            'Verificando boleto bancário',
            'Baixa do boleto não confirmada.',
            false,
            true,
        );
    }

    public function concluirReabertura(): void
    {
        $ok = $this->reabrirOk;
        $erro = trim($this->reabrirEtapa.($this->reabrirErro !== '' ? ': '.$this->reabrirErro : ''));
        $numero = $this->reabrirNumero;

        // Fecha o overlay antes de notificar/atualizar — evita modal preso se o refresh falhar.
        $this->reabrirProgressOpen = false;
        $this->reabrirOrderId = null;
        $this->reabrirNumero = '';
        $this->reabrirProgressStatus = '';
        $this->reabrirBoletoAutorizadoId = null;
        $this->reabrirOk = false;
        $this->reabrirSemVenda = false;
        $this->reabrirTemBoleto = false;
        $this->reabrirEtapa = '';
        $this->reabrirErro = '';

        try {
            $this->pushSelecaoToDetalhePanel();
        } catch (\Throwable) {
            // Painel é secundário; o overlay já fechou.
        }

        if ($ok) {
            $this->avisa('Pedido '.$numero.' reaberto.', 'success');
        } else {
            $this->avisa($erro !== '' ? 'Pedido '.$numero.' — '.$erro : 'Não foi possível reabrir o pedido.', 'warning');
        }
    }

    /**
     * @return array{ok: bool, aguardandoBoleto: bool, numero: string, etapa: string, erro: ?string, mensagem: string, semVenda: bool, temBoleto: bool}
     */
    private function guardarReabertura(
        bool $ok,
        string $numero,
        string $etapa,
        ?string $erro,
        bool $semVenda,
        bool $temBoleto,
    ): array {
        $this->reabrirOk = $ok;
        $this->reabrirSemVenda = $semVenda;
        $this->reabrirTemBoleto = $temBoleto;
        $this->reabrirEtapa = $etapa;
        $this->reabrirErro = (string) ($erro ?? '');

        if (! $ok) {
            $this->reabrirProgressStatus = 'Pedido '.$numero.' — falha em '.$etapa.($erro ? ': '.$erro : '');
        }

        return $this->respostaReabertura(ok: $ok, aguardandoBoleto: false, numero: $numero, etapa: $etapa, erro: $erro, mensagem: '', semVenda: $semVenda, temBoleto: $temBoleto);
    }

    /**
     * @return array{ok: bool, aguardandoBoleto: bool, numero: string, etapa: string, erro: ?string, mensagem: string, semVenda: bool, temBoleto: bool}
     */
    private function respostaReabertura(
        bool $ok,
        bool $aguardandoBoleto,
        string $numero,
        string $etapa,
        ?string $erro,
        string $mensagem,
        bool $semVenda,
        bool $temBoleto,
    ): array {
        return [
            'ok' => $ok,
            'aguardandoBoleto' => $aguardandoBoleto,
            'numero' => $numero,
            'etapa' => $etapa,
            'erro' => $erro,
            'mensagem' => $mensagem,
            'semVenda' => $semVenda,
            'temBoleto' => $temBoleto,
        ];
    }

    /**
     * Endpoint legado desativado: gerava ContaReceber/faturamento fora do
     * ForcaVendasFaturamentoService. Use Faturar na barra de ações.
     */
    public function recebimento(): void
    {
        $this->avisa(
            'Operação desativada. Use o botão Faturar para gerar o financeiro oficialmente.',
            'warning',
        );
    }

    /**
     * @param  list<int>  $vendaIds
     * @return list<int>
     */
    private function vendaIdsPermitidosDoMonitor(array $vendaIds): array
    {
        $vendaIds = array_values(array_unique(array_filter(array_map('intval', $vendaIds))));

        if ($vendaIds === []) {
            return [];
        }

        return ForcaVendasMonitorResource::ordersQuery()
            ->whereIn('venda_id', $vendaIds)
            ->whereNotNull('venda_id')
            ->pluck('venda_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Fase 1 (rápida): valida e trava a UI/poll antes da SEFAZ.
     * A transmissão longa fica em transmitirNfceDoBotao (indicador SEFAZ).
     */
    public function emitirNfceDoBotao(): void
    {
        if ($this->nfceTransmitindo || $this->nfceImprimirConfirmOpen) {
            Notification::make()
                ->title('Já existe uma emissão NFC-e em andamento.')
                ->warning()
                ->send();

            return;
        }

        $estado = $this->nfceEmitirEstado;

        if (! ($estado['enabled'] ?? false) || ! ($estado['venda_id'] ?? null)) {
            $mensagem = (string) ($estado['title'] ?? 'Selecione um pedido faturado sem documento fiscal.');
            Notification::make()
                ->title('Não é possível emitir NFC-e.')
                ->body($mensagem)
                ->warning()
                ->send();

            return;
        }

        if (! ErpAccess::authorizeOrNotify(Auth::user(), 'nfce.access')) {
            return;
        }

        $vendaId = (int) $estado['venda_id'];

        if ($this->vendaIdsPermitidosDoMonitor([$vendaId]) === []) {
            Notification::make()
                ->title('Pedido não pertence à empresa ativa.')
                ->warning()
                ->send();

            return;
        }

        $empresa = ErpContext::currentEmpresa();

        if ($empresa === null) {
            Notification::make()
                ->title('Empresa não configurada para emissão fiscal.')
                ->warning()
                ->send();

            return;
        }

        $motivosConfig = app(NfceRegularizacaoService::class)->motivosBloqueioConfiguracao($empresa);

        if ($motivosConfig !== []) {
            Notification::make()
                ->title('NFC-e não configurada.')
                ->body(implode(' ', $motivosConfig))
                ->warning()
                ->send();

            return;
        }

        // Trava visível ao cliente ANTES do request longo — pausa o poll 5s e evita duplo clique.
        $this->nfceTransmitindo = true;
        $this->nfceTransmitirVendaId = $vendaId;
        $this->pushSelecaoToDetalhePanel();
        $this->js(<<<'JS'
            queueMicrotask(() => { $wire.transmitirNfceDoBotao(); });
        JS);
    }

    /**
     * Fase 2: transmite NFC-e à SEFAZ (só fiscal).
     * Indicador = erp-sefaz-progress.js + pdvui::fiscal-progress (método = este).
     */
    public function transmitirNfceDoBotao(): void
    {
        $vendaId = (int) ($this->nfceTransmitirVendaId ?? 0);

        if (! $this->nfceTransmitindo || $vendaId <= 0) {
            $this->nfceTransmitindo = false;
            $this->nfceTransmitirVendaId = null;
            $this->dispatch(
                'erp-sefaz-resultado',
                ok: false,
                etapa: 'validacao',
                mensagem: 'Emissão NFC-e não preparada. Clique novamente em Emitir NFC-e.',
            );

            return;
        }

        if ($this->nfceImprimirConfirmOpen) {
            $this->nfceTransmitindo = false;
            $this->nfceTransmitirVendaId = null;
            $this->dispatch(
                'erp-sefaz-resultado',
                ok: false,
                etapa: 'validacao',
                mensagem: 'Já existe uma emissão NFC-e em andamento.',
            );

            return;
        }

        // Revalida permissão/escopo na fase longa (anti replay / sessão trocada).
        if (! ErpAccess::authorizeOrNotify(Auth::user(), 'nfce.access')) {
            $this->nfceTransmitindo = false;
            $this->nfceTransmitirVendaId = null;
            $this->dispatch(
                'erp-sefaz-resultado',
                ok: false,
                etapa: 'validacao',
                mensagem: 'Sem permissão para emitir NFC-e.',
            );

            return;
        }

        if ($this->vendaIdsPermitidosDoMonitor([$vendaId]) === []) {
            $this->nfceTransmitindo = false;
            $this->nfceTransmitirVendaId = null;
            $this->dispatch(
                'erp-sefaz-resultado',
                ok: false,
                etapa: 'validacao',
                mensagem: 'Pedido não pertence à empresa ativa.',
            );

            return;
        }

        $empresa = ErpContext::currentEmpresa();

        if ($empresa === null) {
            $this->nfceTransmitindo = false;
            $this->nfceTransmitirVendaId = null;
            $this->dispatch(
                'erp-sefaz-resultado',
                ok: false,
                etapa: 'validacao',
                mensagem: 'Empresa não configurada para emissão fiscal.',
            );

            return;
        }

        @set_time_limit(180);

        $t0 = microtime(true);
        $resultado = ['status' => '', 'mensagem' => 'Falha na emissão.', 'nfce_numero' => null];

        try {
            $resultado = app(NfceRegularizacaoService::class)->emitir($vendaId, $empresa, null);
        } finally {
            $msSefaz = (int) round((microtime(true) - $t0) * 1000);
            // Libera trava só no fim do transmit; poll continua pausado se a confirmação de impressão abrir.
            $this->nfceTransmitindo = false;
            $this->nfceTransmitirVendaId = null;
        }

        if (($resultado['status'] ?? '') === NfceRegularizacaoService::STATUS_AUTORIZADA) {
            // Sinaliza o overlay ANTES do refresh pesado da grade (UI não fica presa em “SEFAZ”).
            $this->dispatch('erp-sefaz-resultado', ok: true);

            $tUi = microtime(true);
            $pdvVendaId = (int) (PdvVenda::query()->where('venda_id', $vendaId)->value('id') ?? 0);
            $mensagem = (string) ($resultado['mensagem'] ?? 'NFC-e autorizada.');

            Notification::make()
                ->title($mensagem)
                ->success()
                ->send();

            unset($this->nfceEmitirEstado, $this->nfeEmitirEstado, $this->nfeAbrirEstado);

            // Pergunta de impressão no mesmo padrão do PDV (após o indicador SEFAZ fechar).
            if ($pdvVendaId > 0) {
                $this->nfceImprimirPdvVendaId = $pdvVendaId;
                $this->nfceImprimirConfirmDetalhe = $mensagem;
                $this->nfceImprimirConfirmOpen = true;
            }

            $this->pushSelecaoToDetalhePanel();

            $msPos = (int) round((microtime(true) - $tUi) * 1000);
            Log::info('Monitor NFC-e autorizada (tempos)', [
                'venda_id' => $vendaId,
                'ms_sefaz_e_persistencia' => $msSefaz,
                'ms_pos_ui_leve' => $msPos,
            ]);

            // Refresh da grade no próximo tick — resposta do transmit fica leve e o overlay fecha sem F5.
            $this->js(<<<'JS'
                queueMicrotask(() => { $wire.aposTransmitirNfceMonitor(); });
            JS);

            return;
        }

        $mensagemFalha = (string) ($resultado['mensagem'] ?? 'Falha na emissão.');
        $this->dispatch(
            'erp-sefaz-resultado',
            ok: false,
            etapa: 'sefaz',
            mensagem: mb_substr($mensagemFalha, 0, 600, 'UTF-8'),
        );
        Notification::make()
            ->title('NFC-e não autorizada.')
            ->body($mensagemFalha)
            ->danger()
            ->send();

        unset($this->nfceEmitirEstado, $this->nfeEmitirEstado, $this->nfeAbrirEstado);
        $this->pushSelecaoToDetalhePanel();

        Log::info('Monitor NFC-e não autorizada (tempos)', [
            'venda_id' => $vendaId,
            'ms_sefaz_e_persistencia' => $msSefaz,
            'status' => (string) ($resultado['status'] ?? ''),
        ]);
    }

    /** Atualiza a grade após o transmit (request curto; não compete com o overlay SEFAZ). */
    public function aposTransmitirNfceMonitor(): void
    {
        $t0 = microtime(true);

        // Só é chamado após STATUS_AUTORIZADA — limpa checkbox e destaque azul.
        // Erro / rejeição / pendente não passam por aqui (seleção permanece).
        $haviaSelecao = $this->selecionados !== [] || $this->highlightedRecordId !== null;
        $this->selecionados = [];
        $this->highlightedRecordId = null;

        $this->atualizarTabelaMantendoPagina();
        unset($this->nfceEmitirEstado, $this->nfeEmitirEstado, $this->nfeAbrirEstado);
        $this->pushSelecaoToDetalhePanel();

        if ($haviaSelecao) {
            $this->js(
                'requestAnimationFrame(() => {'
                .'document.querySelectorAll(".erp-fv-monitor-page .erp-fv-mon__check").forEach((el) => {'
                .'el.checked = false;'
                .'el.removeAttribute("checked");'
                .'el.closest(".fi-ta-row")?.classList.remove("erp-row-selected");'
                .'});'
                .'});'
            );
        }

        Log::info('Monitor NFC-e refresh pós-autorização', [
            'ms_refresh_grade' => (int) round((microtime(true) - $t0) * 1000),
        ]);
    }

    /**
     * Sim: imprime DANFE NFC-e pelo fluxo existente do PDV.
     * Não: só fecha a confirmação (sem reemitir).
     */
    public function confirmImprimirNfceMonitor(bool $imprimir): void
    {
        $pdvVendaId = (int) ($this->nfceImprimirPdvVendaId ?? 0);

        $this->nfceImprimirConfirmOpen = false;
        $this->nfceImprimirPdvVendaId = null;
        $this->nfceImprimirConfirmDetalhe = '';
        $this->pushSelecaoToDetalhePanel();

        if (! $imprimir || $pdvVendaId <= 0) {
            return;
        }

        $copias = PdvConfig::make()->viasImpressao();
        $js = PdvNfceCupomPrinter::livewireOpenJs($pdvVendaId, $copias);

        if ($js !== '') {
            $this->js($js);
        }
    }

    public function emitirNfeDoBotao(): void
    {
        $estado = $this->nfeEmitirEstado;
        $pendencias = array_values($estado['cliente_pendencias'] ?? []);

        // Cadastro incompleto: modal (padrão OS) — sem toast e sem emissão parcial no lote.
        if ($pendencias !== []) {
            $this->abrirModalClienteNfeIncompleto(
                $pendencias,
                (string) ($estado['mode'] ?? 'single'),
            );

            return;
        }

        if (! ($estado['enabled'] ?? false)) {
            Notification::make()
                ->title('Não é possível emitir NF-e.')
                ->body((string) ($estado['title'] ?? 'Selecione pedidos faturados com cliente apto.'))
                ->warning()
                ->send();

            return;
        }

        $vendaIds = array_values(array_map('intval', $estado['venda_ids'] ?? []));

        if ($vendaIds === []) {
            return;
        }

        $mode = (($estado['mode'] ?? '') === 'lote') ? 'lote' : 'single';
        $resolver = app(NfeMonitorEmitenteResolver::class);

        if ($resolver->flagAtivo(ErpContext::currentEmpresa())) {
            $this->abrirModalEmpresaEmitenteNfe($vendaIds, $mode);

            return;
        }

        if ($mode === 'lote') {
            $this->iniciarNfeLote($vendaIds);

            return;
        }

        $this->redirect(NfeResource::getUrl('index').'?venda_id='.$vendaIds[0]);
    }

    /**
     * Fatia 4B1: abre NF-e aberta existente (não cria outra).
     */
    public function abrirNfeAbertaDoBotao(): void
    {
        $estado = $this->nfeAbrirEstado;

        if (! ($estado['enabled'] ?? false) || ! ($estado['nfe_id'] ?? null)) {
            Notification::make()
                ->title('Não é possível abrir a NF-e.')
                ->body((string) ($estado['title'] ?? 'Selecione um pedido com NF-e aberta.'))
                ->warning()
                ->send();

            return;
        }

        $this->redirect(NfeResource::getUrl('index').'?nfe_id='.(int) $estado['nfe_id']);
    }

    /**
     * @param  list<int>  $vendaIds
     */
    public function iniciarNfeLote(array $vendaIds, ?int $empresaEmitenteId = null): void
    {
        if ($this->nfeLoteProgressOpen) {
            return;
        }

        $vendaIds = array_values(array_filter(array_map('intval', $vendaIds)));

        // Não confiar nos IDs recebidos: só vendas ligadas a pedidos da empresa ativa.
        $vendaIds = $this->vendaIdsPermitidosDoMonitor($vendaIds);

        if (count($vendaIds) < 2) {
            Notification::make()->title('Selecione ao menos duas vendas da empresa ativa para o lote.')->warning()->send();

            return;
        }

        $emitenteId = $empresaEmitenteId && $empresaEmitenteId > 0 ? (int) $empresaEmitenteId : null;

        if ($emitenteId !== null) {
            $resolver = app(NfeMonitorEmitenteResolver::class);
            if (! $resolver->emitentePermitida($emitenteId, ErpContext::currentEmpresa(), Auth::user())) {
                Notification::make()
                    ->title('Empresa emitente inválida.')
                    ->body('A emitente escolhida não está mais autorizada ou acessível. O lote não foi iniciado.')
                    ->warning()
                    ->send();
                $this->nfeLoteEmpresaEmitenteId = null;

                return;
            }
        }

        $this->nfeLoteEmpresaEmitenteId = $emitenteId;
        $this->nfeLoteFilaVendaIds = $vendaIds;
        $this->nfeLoteFilaIndex = 0;
        $this->nfeLoteTotal = count($vendaIds);
        $this->nfeLoteAtual = 0;
        $this->nfeLoteResultados = [];
        $this->nfeLoteResumoOpen = false;
        $this->nfeLoteProgressOpen = true;
        $this->nfeLoteProgressStep = 0;
        $this->nfeLoteProgressStatus = 'Preparando lote…';
        $this->pushSelecaoToDetalhePanel();
        $this->js(<<<'JS'
            queueMicrotask(() => {
                if (window.__erpFvMonNfeLoteRun) {
                    window.__erpFvMonNfeLoteRun($wire);
                }
            });
        JS);
    }

    /**
     * Atualiza UI para a próxima nota (sem transmitir ainda).
     *
     * @return array{done: bool, atual: int, total: int}
     */
    public function prepararProximoItemNfeLote(): array
    {
        if (! $this->nfeLoteProgressOpen || $this->nfeLoteFilaVendaIds === []) {
            return ['done' => true, 'atual' => 0, 'total' => 0];
        }

        if ($this->nfeLoteFilaIndex >= count($this->nfeLoteFilaVendaIds)) {
            $this->finalizarNfeLote();

            return [
                'done' => true,
                'atual' => $this->nfeLoteTotal,
                'total' => $this->nfeLoteTotal,
            ];
        }

        $this->nfeLoteAtual = $this->nfeLoteFilaIndex + 1;
        $this->nfeLoteProgressStep = 0;
        $this->nfeLoteProgressStatus = 'Nota '.$this->nfeLoteAtual.' de '.$this->nfeLoteTotal.' — Validando dados da NF-e…';

        return [
            'done' => false,
            'atual' => $this->nfeLoteAtual,
            'total' => $this->nfeLoteTotal,
        ];
    }

    /**
     * Transmite a nota já preparada na fila (index atual).
     *
     * @return array{done: bool, atual: int, total: int, ok: ?bool, erro: ?string}
     */
    public function processarProximoItemNfeLote(): array
    {
        if (! $this->nfeLoteProgressOpen || $this->nfeLoteFilaVendaIds === []) {
            return ['done' => true, 'atual' => 0, 'total' => 0, 'ok' => null, 'erro' => null];
        }

        if ($this->nfeLoteFilaIndex >= count($this->nfeLoteFilaVendaIds)) {
            $this->finalizarNfeLote();

            return [
                'done' => true,
                'atual' => $this->nfeLoteTotal,
                'total' => $this->nfeLoteTotal,
                'ok' => null,
                'erro' => null,
            ];
        }

        $vendaId = (int) $this->nfeLoteFilaVendaIds[$this->nfeLoteFilaIndex];
        $this->nfeLoteAtual = $this->nfeLoteFilaIndex + 1;

        // Revalida empresa a cada item (props Livewire públicas podem ser adulteradas).
        $venda = null;
        if ($this->vendaIdsPermitidosDoMonitor([$vendaId]) !== []) {
            $venda = Venda::query()
                ->with(['itens.product', 'cliente', 'vendedor', 'forcaVendasOrder.pedido'])
                ->find($vendaId);
        }

        $davLabel = null;

        if (! $venda) {
            $resultado = [
                'ok' => false,
                'venda_id' => $vendaId,
                'nfe_id' => null,
                'numero' => null,
                'erro' => 'Venda #'.$vendaId.' não encontrada na empresa ativa.',
            ];
        } else {
            $davLabel = (string) ($venda->forcaVendasOrder?->pedido?->numero
                ?? $venda->numero
                ?? $vendaId);

            $emitenteId = $this->nfeLoteEmpresaEmitenteId && $this->nfeLoteEmpresaEmitenteId > 0
                ? (int) $this->nfeLoteEmpresaEmitenteId
                : null;

            if ($emitenteId !== null) {
                $resolver = app(NfeMonitorEmitenteResolver::class);
                if (! $resolver->emitentePermitida($emitenteId, ErpContext::currentEmpresa(), Auth::user())) {
                    $resultado = [
                        'ok' => false,
                        'venda_id' => $vendaId,
                        'nfe_id' => null,
                        'numero' => null,
                        'protocolo' => null,
                        'erro' => 'Empresa emitente inválida ou sem acesso. A emissão deste pedido foi interrompida sem alterar a empresa da sessão.',
                    ];
                } else {
                    $resultado = app(NfeVendaLoteEmissionService::class)
                        ->criarETransmitir($venda, function (int $step, string $label): void {
                            $this->nfeLoteProgressStep = $step;
                            $this->nfeLoteProgressStatus = 'Nota '.$this->nfeLoteAtual.' de '.$this->nfeLoteTotal.' — '.$label.'…';
                        }, $emitenteId);
                }
            } else {
                $resultado = app(NfeVendaLoteEmissionService::class)
                    ->criarETransmitir($venda, function (int $step, string $label): void {
                        $this->nfeLoteProgressStep = $step;
                        $this->nfeLoteProgressStatus = 'Nota '.$this->nfeLoteAtual.' de '.$this->nfeLoteTotal.' — '.$label.'…';
                    });
            }
        }

        $nfeIdResultado = isset($resultado['nfe_id']) && (int) $resultado['nfe_id'] > 0
            ? (int) $resultado['nfe_id']
            : null;

        $this->nfeLoteResultados[] = [
            'ok' => (bool) ($resultado['ok'] ?? false),
            'venda_id' => (int) ($resultado['venda_id'] ?? $vendaId),
            'nfe_id' => $nfeIdResultado,
            'dav' => $davLabel,
            'numero' => $resultado['numero'] ?? null,
            'erro' => $resultado['erro'] ?? null,
        ];

        $this->nfeLoteFilaIndex++;

        $ok = (bool) ($resultado['ok'] ?? false);

        if ($this->nfeLoteFilaIndex >= count($this->nfeLoteFilaVendaIds)) {
            $this->finalizarNfeLote();

            return [
                'done' => true,
                'atual' => $this->nfeLoteTotal,
                'total' => $this->nfeLoteTotal,
                'ok' => $ok,
                'erro' => $resultado['erro'] ?? null,
            ];
        }

        return [
            'done' => false,
            'atual' => $this->nfeLoteAtual,
            'total' => $this->nfeLoteTotal,
            'ok' => $ok,
            'erro' => $resultado['erro'] ?? null,
        ];
    }

    protected function finalizarNfeLote(): void
    {
        $ok = collect($this->nfeLoteResultados)->where('ok', true)->count();
        $erro = collect($this->nfeLoteResultados)->where('ok', false)->count();

        $this->nfeLoteProgressOpen = false;
        $this->nfeLoteResumoOpen = true;
        $this->nfeLoteResumoTitulo = 'Lote de NF-e concluído';
        $this->nfeLoteResumoTexto = $ok.' autorizada(s), '.$erro.' com erro.';
        // Detalhes de erro + Abrir NF-e (Fatia 4B2) vêm de nfeLoteResultados no Blade.

        $this->selecionados = [];
        $this->pushSelecaoToDetalhePanel();
        $this->atualizarTabelaMantendoPagina();
        unset($this->nfeEmitirEstado, $this->nfeAbrirEstado, $this->nfceEmitirEstado);
        $this->nfeLoteEmpresaEmitenteId = null;
    }

    /**
     * Fatia 4B2: link do resumo só se a NF-e ainda existir e estiver aberta.
     * Autorização real fica no deep link ?nfe_id= (Fatia 4B1).
     */
    public function nfeIdAbertaDoResumoLote(?int $nfeId): ?int
    {
        if (! $nfeId || $nfeId <= 0) {
            return null;
        }

        $empresaId = (int) (ErpContext::currentEmpresaId() ?? 0);

        if ($empresaId <= 0) {
            return null;
        }

        $exists = \App\Models\Nfe::query()
            ->whereKey($nfeId)
            ->where('status', \App\Models\Nfe::STATUS_ABERTA)
            ->where(function ($q) use ($empresaId): void {
                $q->where('empresa_id', $empresaId)
                    ->orWhereIn('venda_id', ForcaVendasMonitorResource::ordersQuery()
                        ->whereNotNull('venda_id')
                        ->select('venda_id'));
            })
            ->exists();

        return $exists ? $nfeId : null;
    }

    public function fecharNfeLoteResumo(): void
    {
        $this->nfeLoteResumoOpen = false;
        $this->nfeLoteFilaVendaIds = [];
        $this->nfeLoteResultados = [];
        $this->nfeLoteFilaIndex = 0;
        $this->nfeLoteAtual = 0;
        $this->nfeLoteTotal = 0;
        $this->nfeLoteEmpresaEmitenteId = null;
    }

    /** @deprecated Use emitirNfeDoBotao */
    public function emitirNfeSelecionado(): void
    {
        $this->emitirNfeDoBotao();
    }

    public function telaVenda(): void
    {
        if ($this->clonarProgressOpen) {
            return;
        }

        if (count($this->selecionados) > 1) {
            $this->avisa('Abra apenas um pedido por vez na Tela de Venda. Desmarque a seleção em lote.', 'warning');

            return;
        }

        // Sem flag: nova venda. Destaque (azul claro) não conta — só a checkbox.
        if ($this->selecionados === []) {
            $this->redirect(ForcaVendasTelaVendaPage::getUrl());

            return;
        }

        $recordId = (int) ($this->selecionados[0] ?? 0);

        if ($recordId <= 0) {
            Notification::make()
                ->title('Selecione um pedido na lista (flag).')
                ->warning()
                ->send();

            return;
        }

        $order = ForcaVendasMonitorResource::ordersQuery()->with('pedido')->find($recordId);

        if (! $order) {
            $this->avisa('Pedido não encontrado.', 'warning');

            return;
        }

        if ($order->situacao === ForcaVendasOrder::SITUACAO_CANCELADO) {
            if ($order->tipo !== ForcaVendasOrder::TIPO_PEDIDO) {
                $this->avisa('Somente pedidos podem ser abertos nesta tela.', 'warning');

                return;
            }

            $this->clonarPedidoOrderId = (int) $order->getKey();
            $this->clonarPedidoModalOpen = true;

            return;
        }

        try {
            app(ForcaVendasTelaVendaService::class)->assertEditavel($order);
        } catch (\Throwable $e) {
            Notification::make()
                ->title('Não é possível editar este pedido.')
                ->body($e->getMessage())
                ->warning()
                ->send();

            return;
        }

        $this->redirect(ForcaVendasTelaVendaPage::getUrl(['pedido' => $order->id]));
    }

    public function confirmarClonarPedidoCancelado(): void
    {
        if ($this->clonarProgressOpen || ! $this->clonarPedidoModalOpen || ! $this->clonarPedidoOrderId) {
            return;
        }

        $this->clonarOk = false;
        $this->clonarNovoId = null;
        $this->clonarEtapa = '';
        $this->clonarErro = '';
        $this->clonarPedidoModalOpen = false;
        $this->clonarProgressOpen = true;
        $this->pushSelecaoToDetalhePanel();
        $this->js(<<<'JS'
            queueMicrotask(() => {
                if (window.__erpFvMonClonarRun) {
                    window.__erpFvMonClonarRun($wire);
                }
            });
        JS);
    }

    /**
     * @return array{ok: bool, etapa: string, erro: ?string, pedidoId: ?int}
     */
    public function processarClonagemPedido(): array
    {
        $vazio = ['ok' => false, 'etapa' => 'Validando pedido cancelado', 'erro' => 'Clonagem não iniciada.', 'pedidoId' => null];

        if (! $this->clonarProgressOpen || ! $this->clonarPedidoOrderId) {
            return $vazio;
        }

        $user = auth()->user();

        if (! $user instanceof \App\Models\User) {
            return $this->guardarClonagem(false, 'Validando pedido cancelado', 'Usuário não autenticado.', null);
        }

        $order = ForcaVendasMonitorResource::ordersQuery()->with('pedido.itens')->find($this->clonarPedidoOrderId);

        if (! $order instanceof ForcaVendasOrder) {
            return $this->guardarClonagem(false, 'Validando pedido cancelado', 'Pedido não encontrado.', null);
        }

        $etapa = 'Validando pedido cancelado';

        try {
            $novo = app(ForcaVendasTelaVendaService::class)->clonarPedidoCancelado(
                $order,
                $user,
                function (string $nome) use (&$etapa): void {
                    $etapa = $nome;
                },
            );
        } catch (\Throwable $e) {
            return $this->guardarClonagem(false, $etapa, $e->getMessage(), null);
        }

        if (! $novo->id) {
            return $this->guardarClonagem(false, $etapa, 'Não foi possível criar o pedido clonado.', null);
        }

        return $this->guardarClonagem(true, 'Abrindo Tela de Venda', null, (int) $novo->id);
    }

    public function concluirClonagemPedido(): void
    {
        $ok = $this->clonarOk;
        $novoId = $this->clonarNovoId;
        $erro = trim($this->clonarEtapa.($this->clonarErro !== '' ? ': '.$this->clonarErro : ''));

        $this->clonarProgressOpen = false;
        $this->clonarPedidoModalOpen = false;
        $this->clonarPedidoOrderId = null;
        $this->clonarOk = false;
        $this->clonarNovoId = null;
        $this->clonarEtapa = '';
        $this->clonarErro = '';
        $this->pushSelecaoToDetalhePanel();

        if ($ok && $novoId) {
            $this->redirect(ForcaVendasTelaVendaPage::getUrl(['pedido' => $novoId]));

            return;
        }

        $this->avisa($erro !== '' ? $erro : 'Não foi possível clonar o pedido.', 'warning');
    }

    /**
     * @return array{ok: bool, etapa: string, erro: ?string, pedidoId: ?int}
     */
    private function guardarClonagem(bool $ok, string $etapa, ?string $erro, ?int $pedidoId): array
    {
        $this->clonarOk = $ok;
        $this->clonarNovoId = $pedidoId;
        $this->clonarEtapa = $etapa;
        $this->clonarErro = (string) ($erro ?? '');

        return [
            'ok' => $ok,
            'etapa' => $etapa,
            'erro' => $erro,
            'pedidoId' => $pedidoId,
        ];
    }

    public function recusarClonarPedidoCancelado(): void
    {
        $this->clonarPedidoModalOpen = false;
        $this->clonarPedidoOrderId = null;
    }


    protected function pedidoSelecionadoOuAvisa(): ?ForcaVendasOrder
    {
        $recordId = $this->highlightedRecordIdOrNotify('edit');

        if (! $recordId) {
            return null;
        }

        $order = ForcaVendasMonitorResource::ordersQuery()->with('pedido')->find($recordId);

        if (! $order) {
            $this->avisa('Pedido não encontrado.', 'warning');

            return null;
        }

        return $order;
    }

    protected function avisa(string $titulo, string $tipo): void
    {
        $notification = Notification::make()->title($titulo);

        match ($tipo) {
            'success' => $notification->success(),
            'warning' => $notification->warning(),
            'danger' => $notification->danger(),
            default => $notification->info(),
        };

        $notification->send();
        $this->atualizarTabelaMantendoPagina();
    }
}

<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ForcaVendasMonitorResource\Pages;
use App\Models\ForcaVendasOrder;
use App\Models\Nfe;
use App\Models\PdvVendaNfce;
use App\Support\Erp\ErpAccess;
use App\Support\Erp\ErpContext;
use App\Support\Erp\ErpMoney;
use App\Support\Erp\ErpTimezone;
use App\Support\ForcaVendas\ForcaVendasEdicaoLockService;
use App\Support\ForcaVendas\MonitorVendasGridColunasPreferences;
use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Filament\Resources\Resource;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Table;

class ForcaVendasMonitorResource extends Resource
{
    protected static ?string $model = ForcaVendasOrder::class;

    protected static ?string $slug = 'forca-vendas-monitor';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static ?string $modelLabel = 'pedido';

    protected static ?string $pluralModelLabel = 'pedidos';

    protected static bool $shouldRegisterNavigation = false;

    public static function canAccess(): bool
    {
        return ErpAccess::currentCan('vendas.access') || ErpAccess::currentCan('forca_vendas.access');
    }

    /**
     * Isola pedidos à empresa ativa da sessão (`ErpContext`).
     * Sem empresa selecionada → nenhum registro (não vaza cross-empresa).
     * `empresa_id` nulo/0 fica oculto por padrão (sem vínculo comprovado).
     *
     * Usa `forca_vendas_orders.empresa_id` (pedidos não tem essa coluna).
     */
    public static function constrainEmpresaAtiva(Builder $query): Builder
    {
        $empresaId = ErpContext::currentEmpresaId();

        if ($empresaId === null || $empresaId <= 0) {
            return $query->whereRaw('0 = 1');
        }

        $table = $query->getModel()->getTable();

        return $query->where("{$table}.empresa_id", $empresaId);
    }

    /**
     * Query para ações/lookups do Monitor (respeita empresa ativa).
     * Sempre restringe a `tipo=pedido` (orçamentos ficam em outra tela).
     */
    public static function ordersQuery(): Builder
    {
        return self::constrainEmpresaAtiva(static::getModel()::query())
            ->where('tipo', 'pedido');
    }

    /**
     * O Monitor de Vendas mostra apenas os documentos do tipo "pedido"
     * (os do tipo "orcamento" vão para a tela "Orçamentos recebidos"),
     * da empresa em que o usuário está logado.
     */
    public static function getEloquentQuery(): Builder
    {
        // Eager/withExists ficam na página (getTableQuery): count/totais/poll
        // não pagam EXISTS de PIX nem coleções pesadas na abertura.
        return self::constrainEmpresaAtiva(parent::getEloquentQuery())
            ->where('tipo', 'pedido');
    }

    /**
     * Ordenação client-side da grade (js/erp-grid-sort.js): tipo por coluna.
     * Fora do mapa = não ordenável (flag de seleção, Local).
     *
     * @var array<string, string>
     */
    public const GRID_SORT_TYPES = [
        'numero_pedido' => 'number',
        'numero_venda' => 'number',
        'nf_nfc' => 'text',
        'situacao' => 'text',
        'cliente' => 'text',
        'cli_codigo' => 'text',
        'cli_fantasia' => 'text',
        'cli_cpf_cnpj' => 'text',
        'cli_cidade' => 'text',
        'cli_bairro' => 'text',
        'cli_endereco' => 'text',
        'vendedor' => 'text',
        'data_abert' => 'datetime',
        'data_fech' => 'datetime',
        'sincronizado' => 'datetime',
        'desconto' => 'money',
        'acrescimo' => 'money',
        'tt_bruto' => 'money',
        'total' => 'money',
        'meio_pgto' => 'text',
        'plataforma' => 'text',
        'envio' => 'text',
        'financeiro' => 'text',
    ];

    public static function table(Table $table): Table
    {
        $table = self::monitorTable($table);

        foreach ($table->getColumns() as $name => $column) {
            if ($name !== 'selecionar') {
                $column->extraHeaderAttributes([
                    'data-erp-fv-mon-col' => $name,
                ], merge: true);
                $column->extraCellAttributes([
                    'data-erp-fv-mon-col' => $name,
                ], merge: true);
            }

            if (isset(self::GRID_SORT_TYPES[$name])) {
                $column->extraHeaderAttributes([
                    'data-erp-csort-key' => $name,
                    'data-erp-csort-type' => self::GRID_SORT_TYPES[$name],
                ], merge: true);
            }
        }

        return $table->extraAttributes([
            'data-erp-csort' => 'fv-monitor-pedidos',
            'data-erp-csort-scope' => (string) (auth()->id() ?? 0),
            'data-erp-csort-stripe' => 'fi-striped',
        ], merge: true);
    }

    /**
     * @return list<TextColumn>
     */
    private static function colunasExtrasCliente(): array
    {
        $colunas = [];

        foreach (MonitorVendasGridColunasPreferences::colunasExtras() as $chave => $meta) {
            $colunas[] = TextColumn::make($chave)
                ->label($meta['label'])
                ->wrap(false)
                ->placeholder('—')
                ->extraHeaderAttributes(['class' => 'erp-fv-mon-cli-extra'])
                ->extraCellAttributes(['class' => 'erp-fv-mon-cli-extra'])
                ->state(fn (ForcaVendasOrder $record): string => MonitorVendasGridColunasPreferences::extraValor($record, $chave))
                ->tooltip(function (ForcaVendasOrder $record) use ($chave): ?string {
                    $valor = MonitorVendasGridColunasPreferences::extraValor($record, $chave);

                    return $valor !== '—' ? $valor : null;
                });
        }

        return $colunas;
    }

    private static function monitorTable(Table $table): Table
    {
        return $table
            ->columns([
                ViewColumn::make('selecionar')
                    ->label('')
                    ->view('filament.components.erp.forca-vendas.monitor-select-cell')
                    ->alignCenter(),
                TextColumn::make('numero_pedido')
                    ->label('Nº DAV')
                    ->state(fn (ForcaVendasOrder $record): string => self::formatNumeroDav($record))
                    ->alignCenter()
                    ->weight(FontWeight::SemiBold),
                TextColumn::make('numero_venda')
                    ->label('Nº Pedido')
                    ->state(fn (ForcaVendasOrder $record): string => self::formatNumeroVenda($record))
                    ->alignCenter()
                    ->placeholder('—'),
                TextColumn::make('nf_nfc')
                    ->label('NF/NFC')
                    ->state(fn (ForcaVendasOrder $record): string => self::documentoFiscalNumero($record))
                    ->html()
                    ->alignStart()
                    ->placeholder('—'),
                TextColumn::make('situacao')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (ForcaVendasOrder $record): string => self::emEdicaoFv($record)
                        ? ForcaVendasEdicaoLockService::LABEL
                        : (self::isTiktokShop($record)
                            ? self::statusTiktok($record)['label']
                            : $record->situacaoLabel()))
                    ->color(fn (ForcaVendasOrder $record): string => self::emEdicaoFv($record)
                        ? 'warning'
                        : (self::isTiktokShop($record)
                            ? self::statusTiktok($record)['color']
                            : $record->situacaoColor()))
                    // Só pedidos TikTok: motivo/situação na plataforma ao passar o mouse (nada muda nas demais origens).
                    ->tooltip(fn (ForcaVendasOrder $record): ?string => self::emEdicaoFv($record)
                        ? 'Pedido reaberto no aplicativo Força de Vendas. Cancelamento, reabertura, edição e faturamento ficam bloqueados até sincronizar ou cancelar a edição no app. Status no ERP: '.$record->situacaoLabel()
                        : (self::isTiktokShop($record)
                            ? self::statusTiktok($record)['detalhe']
                            : null))
                    ->alignCenter(),
                ViewColumn::make('local')
                    ->label('Local')
                    ->view('filament.components.erp.forca-vendas.monitor-local-cell')
                    ->alignCenter()
                    ->disabledClick(),
                ViewColumn::make('cliente')
                    ->label('Nome')
                    ->grow()
                    ->view('filament.components.erp.forca-vendas.monitor-cliente-cell'),
                ...self::colunasExtrasCliente(),
                TextColumn::make('vendedor')
                    ->label('Vendedor')
                    ->wrap(false)
                    ->extraHeaderAttributes(['class' => 'erp-fv-mon-vendedor'])
                    ->extraCellAttributes(['class' => 'erp-fv-mon-vendedor'])
                    ->state(fn (ForcaVendasOrder $record): string => $record->vendedor?->nome
                        ?? $record->user?->name
                        ?? '—'),
                TextColumn::make('data_abert')
                    ->label('Data Abert.')
                    ->state(fn (ForcaVendasOrder $record): string => $record->dataAberturaAt()
                        ? ErpTimezone::toLocal($record->dataAberturaAt())->format('d/m/Y H:i')
                        : '—')
                    ->alignCenter()
                    ->extraHeaderAttributes(['class' => 'erp-fv-mon-dt'])
                    ->extraCellAttributes(['class' => 'erp-fv-mon-dt']),
                TextColumn::make('data_fech')
                    ->label('Data Fech.')
                    ->state(function (ForcaVendasOrder $record): string {
                        $fech = $record->faturado_at ?? $record->confirmed_at;

                        return $fech ? ErpTimezone::toLocal($fech)->format('d/m/Y H:i') : '—';
                    })
                    ->alignCenter()
                    ->extraHeaderAttributes(['class' => 'erp-fv-mon-dt'])
                    ->extraCellAttributes(['class' => 'erp-fv-mon-dt']),
                TextColumn::make('sincronizado')
                    ->label('Sincronizado')
                    ->state(fn (ForcaVendasOrder $record): string => $record->received_at ? ErpTimezone::toLocal($record->received_at)->format('d/m/Y H:i') : '—')
                    ->alignCenter()
                    ->extraHeaderAttributes(['class' => 'erp-fv-mon-dt'])
                    ->extraCellAttributes(['class' => 'erp-fv-mon-dt']),
                ViewColumn::make('desconto')
                    ->label('Desc.')
                    ->state(fn (ForcaVendasOrder $record): float => self::totalDesconto($record))
                    ->view('filament.components.erp.forca-vendas.monitor-money-cell')
                    ->extraCellAttributes(['class' => 'erp-fv-mon-money-cell erp-fv-mon-money-cell--desc']),
                ViewColumn::make('acrescimo')
                    ->label('Acre.')
                    ->state(fn (ForcaVendasOrder $record): float => self::totalAcrescimo($record))
                    ->view('filament.components.erp.forca-vendas.monitor-money-cell')
                    ->extraCellAttributes(['class' => 'erp-fv-mon-money-cell erp-fv-mon-money-cell--acre']),
                ViewColumn::make('tt_bruto')
                    ->label('TT Bruto')
                    ->state(fn (ForcaVendasOrder $record): float => self::totalBruto($record))
                    ->view('filament.components.erp.forca-vendas.monitor-money-cell')
                    ->extraCellAttributes(['class' => 'erp-fv-mon-money-cell']),
                ViewColumn::make('total')
                    ->label('TT Líquido')
                    ->state(fn (ForcaVendasOrder $record): float => (float) $record->total)
                    ->view('filament.components.erp.forca-vendas.monitor-money-cell')
                    ->extraCellAttributes(['class' => 'erp-fv-mon-money-cell erp-fv-mon-money-cell--bold']),
                TextColumn::make('meio_pgto')
                    ->label('Meio Pgto')
                    ->state(fn (ForcaVendasOrder $record): string => self::meioPagamentoLabel($record))
                    ->formatStateUsing(function (string $state, ForcaVendasOrder $record): string {
                        $exibicao = self::meioPagamentoExibicao($record);
                        $visivel = $exibicao['visivel'];
                        $tooltip = $exibicao['tooltip'];
                        $title = ($tooltip !== '' && $tooltip !== $visivel)
                            ? ' title="'.e($tooltip).'"'
                            : '';
                        $inner = e($visivel);

                        if (self::meioPagamentoEhPix($record)) {
                            return '<span class="erp-fv-mon-meio--pix"'.$title.'>'.$inner.'</span>';
                        }

                        return $title !== '' ? '<span'.$title.'>'.$inner.'</span>' : $inner;
                    })
                    ->html()
                    ->placeholder('—')
                    ->wrap(false)
                    ->extraHeaderAttributes(['class' => 'erp-fv-mon-meio'])
                    ->extraCellAttributes(['class' => 'erp-fv-mon-meio']),
                TextColumn::make('plataforma')
                    ->label('Plataforma')
                    ->state(fn (ForcaVendasOrder $record): string => self::plataformaLabel($record))
                    ->badge()
                    ->color(fn (ForcaVendasOrder $record): string => self::plataformaColor($record))
                    // Pedido TikTok: aqui só a origem (loja e nº do pedido na dica); a situação fica na coluna Status.
                    ->tooltip(fn (ForcaVendasOrder $record): ?string => self::plataformaDetalhe($record))
                    ->alignCenter(),
                ViewColumn::make('envio')
                    ->label('Env.')
                    ->view('filament.components.erp.forca-vendas.monitor-envio-cell')
                    ->alignCenter()
                    ->disabledClick(),
                TextColumn::make('financeiro')
                    ->label('Financeiro')
                    ->alignCenter()
                    ->state(function (ForcaVendasOrder $record): string {
                        if ($record->situacao === ForcaVendasOrder::SITUACAO_FINANCEIRO) {
                            return 'Financeiro';
                        }
                        $payload = is_array($record->payload) ? $record->payload : [];

                        return ! empty($payload['financeiro_liberado']) ? 'Liberado' : '—';
                    })
                    ->badge(fn (ForcaVendasOrder $record): bool => $record->situacao === ForcaVendasOrder::SITUACAO_FINANCEIRO
                        || ! empty((is_array($record->payload) ? $record->payload : [])['financeiro_liberado']))
                    ->color(function (ForcaVendasOrder $record): string {
                        if ($record->situacao === ForcaVendasOrder::SITUACAO_FINANCEIRO) {
                            return 'warning';
                        }
                        $payload = is_array($record->payload) ? $record->payload : [];

                        return ! empty($payload['financeiro_liberado']) ? 'success' : 'gray';
                    })
                    ->extraCellAttributes(function (ForcaVendasOrder $record): array {
                        if ($record->situacao !== ForcaVendasOrder::SITUACAO_FINANCEIRO) {
                            return [];
                        }

                        return [
                            'class' => 'erp-fv-mon__fin-cell',
                            'data-fv-fin' => (string) $record->getKey(),
                            'role' => 'button',
                            'tabindex' => '0',
                            'title' => 'Abrir liberação financeira',
                        ];
                    }),
            ])
            ->defaultSort('client_created_at', 'desc')
            ->striped()
            ->searchable(false)
            ->defaultPaginationPageOption(50)
            ->paginationPageOptions([25, 50, 100])
            ->selectable(false)
            ->recordActions([])
            ->toolbarActions([])
            ->emptyStateHeading('Não há dados para mostrar');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListForcaVendasMonitor::route('/'),
        ];
    }

    /**
     * Pedido reaberto no App Força de Vendas (bloqueio persistente EM EDIÇÃO NO FV).
     * Só apresentação: a situação interna do pedido não muda.
     */
    public static function emEdicaoFv(ForcaVendasOrder $record): bool
    {
        return (bool) $record->em_edicao_fv
            && ! in_array($record->situacao, [ForcaVendasOrder::SITUACAO_CANCELADO, ForcaVendasOrder::SITUACAO_FATURADO], true);
    }

    public static function plataformaLabel(ForcaVendasOrder $record): string
    {
        if (self::isMercadoLivre($record)) {
            return 'Mercado Livre';
        }

        if (self::isTiktokShop($record)) {
            return 'TikTok Shop';
        }

        if (self::isVendasInternas($record)) {
            return 'Vendas Internas';
        }

        // Histórico SCV (desktop): exibe ERP; origem interna permanece payload.origem=scv.
        if (self::isScvMigrado($record)) {
            return 'ERP';
        }

        return self::isTelaVenda($record) ? 'Tela de Vendas' : 'Força de Vendas';
    }

    public static function plataformaColor(ForcaVendasOrder $record): string
    {
        if (self::isMercadoLivre($record)) {
            return 'warning';
        }

        // TikTok Shop: a coluna Plataforma mostra só a origem; a situação aparece na coluna Status.
        if (self::isTiktokShop($record)) {
            return 'info';
        }

        if (self::isVendasInternas($record)) {
            return 'info';
        }

        if (self::isScvMigrado($record)) {
            return 'success';
        }

        return self::isTelaVenda($record) ? 'primary' : 'gray';
    }

    public static function isMercadoLivre(ForcaVendasOrder $record): bool
    {
        if (filled($record->meli_order_id)) {
            return true;
        }

        $payload = is_array($record->payload) ? $record->payload : [];

        return ($payload['origem'] ?? '') === 'mercado_livre';
    }

    /** Pedido importado da TikTok Shop (origem e loja gravadas no próprio pedido). */
    public static function isTiktokShop(ForcaVendasOrder $record): bool
    {
        return filled($record->tiktok_order_id);
    }

    /** Dica da coluna Plataforma para pedidos TikTok: loja e nº do pedido na TikTok. */
    public static function plataformaDetalhe(ForcaVendasOrder $record): ?string
    {
        if (! self::isTiktokShop($record)) {
            return null;
        }

        $payload = is_array($record->payload) ? $record->payload : [];
        $partes = array_filter([
            filled($payload['loja_nome'] ?? null) ? 'Loja: '.$payload['loja_nome'] : null,
            'Pedido TikTok: '.$record->tiktok_order_id,
        ]);

        return implode(' · ', $partes);
    }

    /** Situação na TikTok (estado da API) em português, para a dica da coluna Status. */
    private const TIKTOK_ESTADOS = [
        'ON_HOLD' => 'Em espera',
        'AWAITING_SHIPMENT' => 'Aguardando envio',
        'PARTIALLY_SHIPPING' => 'Envio parcial',
        'AWAITING_COLLECTION' => 'Aguardando coleta',
        'IN_TRANSIT' => 'Em trânsito',
        'DELIVERED' => 'Entregue',
        'COMPLETED' => 'Concluído',
        'CANCELLED' => 'Cancelado',
    ];

    /** Cor do selo (paleta já usada no Monitor) por estado da TikTok quando não há aviso nem bloqueio. */
    private const TIKTOK_ESTADOS_COR = [
        'AWAITING_SHIPMENT' => 'info',
        'AWAITING_COLLECTION' => 'info',
        'PARTIALLY_SHIPPING' => 'info',
        'IN_TRANSIT' => 'primary',
        // Azul enquanto não faturado no ERP (verde só aparece no "Faturado" padrão do Monitor).
        'DELIVERED' => 'info',
        'COMPLETED' => 'info',
    ];

    /**
     * Apresentação da coluna Status para pedido TikTok (só visual; situacao/pendência/regras não mudam).
     * Um único selo curto (não aumenta a linha): problemas a resolver primeiro, depois a situação padrão do Monitor.
     *
     * @return array{label: string, color: string, detalhe: ?string}
     */
    public static function statusTiktok(ForcaVendasOrder $record): array
    {
        $payload = is_array($record->payload) ? $record->payload : [];
        $estado = self::TIKTOK_ESTADOS[strtoupper((string) ($payload['tiktok_status'] ?? ''))] ?? null;
        $codigo = (string) ($record->integracao_pendencia ?? '');
        $aberto = ! in_array($record->situacao, [ForcaVendasOrder::SITUACAO_CANCELADO, ForcaVendasOrder::SITUACAO_FATURADO], true);

        // Pendência fiscal (NF-e à TikTok): só pedido TikTok já faturado que ainda exige nota.
        $fiscal = $record->tiktokFiscalStatus();

        // Pedido já faturado e liberado (NF-e aceita ou dispensada): acompanha a logística da TikTok no selo.
        // Só apresentação: a situação interna continua "Faturado".
        $logistica = $record->situacao === ForcaVendasOrder::SITUACAO_FATURADO
            ? (ForcaVendasOrder::TIKTOK_LOGISTICA[strtoupper((string) ($payload['tiktok_status'] ?? ''))] ?? null)
            : null;

        [$label, $color] = match (true) {
            $codigo === ForcaVendasOrder::PENDENCIA_CANCELADO_FATURADO => ['Cancelado na TikTok', 'danger'],
            $fiscal !== null => [$fiscal['label'], $fiscal['color']],
            $logistica !== null => $logistica,
            ! $aberto => [$record->situacaoLabel(), $record->situacaoColor()],
            $codigo === ForcaVendasOrder::PENDENCIA_SEM_VINCULO => ['Sem vínculo', 'danger'],
            $codigo === ForcaVendasOrder::PENDENCIA_RESERVA => ['Reserva pendente', 'danger'],
            $record->tiktokValoresDivergentes() !== null => ['Valores divergentes', 'danger'],
            $record->tiktokEmEspera() => ['Em espera', 'warning'],
            $record->tiktokDadosCompradorPendentes() !== null => ['Dados incompletos', 'warning'],
            $codigo === ForcaVendasOrder::PENDENCIA_CONFERIR => ['Conferir', 'warning'],
            // Restrição financeira (situação interna) mantém a prioridade de sempre.
            $record->situacao === ForcaVendasOrder::SITUACAO_FINANCEIRO => [$record->situacaoLabel(), $record->situacaoColor()],
            // Sem faturar, cancelar nem pendência: a situação atual do pedido na TikTok.
            $estado !== null => [$estado, self::TIKTOK_ESTADOS_COR[strtoupper((string) ($payload['tiktok_status'] ?? ''))] ?? 'gray'],
            default => [$record->situacaoLabel(), $record->situacaoColor()],
        };

        $detalhe = array_filter([
            $estado !== null ? 'Situação na TikTok: '.$estado : null,
            $aberto ? 'Status no ERP: '.$record->situacaoLabel() : null,
            $logistica !== null ? 'Status no ERP: '.$record->situacaoLabel() : null,
            $fiscal['detalhe'] ?? null,
            $record->pendenciaLabel() !== null ? ($record->pendenciaDetalhe() ?? $record->pendenciaLabel()) : null,
        ]);

        return ['label' => $label, 'color' => $color, 'detalhe' => $detalhe === [] ? null : implode(' · ', $detalhe)];
    }

    public static function isVendasInternas(ForcaVendasOrder $record): bool
    {
        $payload = is_array($record->payload) ? $record->payload : [];

        return ($payload['origem'] ?? '') === 'vendas_internas';
    }

    /** Venda histórica importada do SCV (rastreio: payload.origem = scv). */
    public static function isScvMigrado(ForcaVendasOrder $record): bool
    {
        $payload = is_array($record->payload) ? $record->payload : [];

        return ($payload['origem'] ?? '') === 'scv';
    }

    /** Pedido gerado na Tela de Venda do ERP (não no app mobile). */
    public static function isTelaVenda(ForcaVendasOrder $record): bool
    {
        if ((string) ($record->device_uuid ?? '') === 'monitor-web') {
            return true;
        }

        $origem = (string) ((is_array($record->payload) ? $record->payload : [])['origem'] ?? '');

        return str_starts_with($origem, 'monitor_tela_venda');
    }

    /**
     * Número da NF-e ou NFC-e vinculada ao pedido (venda/DAV), se houver.
     */
    public static function documentoFiscalNumero(ForcaVendasOrder $record): string
    {
        $venda = $record->relationLoaded('venda')
            ? $record->venda
            : ($record->venda_id ? $record->venda()->with(['nfes', 'pdvVenda.nfce'])->first() : null);

        if (! $venda) {
            return '—';
        }

        $nfe = $venda->relationLoaded('nfes')
            ? $venda->nfes
            : $venda->nfes()->get();

        $nfeAtiva = $nfe
            ->filter(fn (Nfe $n): bool => $n->status !== Nfe::STATUS_CANCELADA
                && $n->status !== Nfe::STATUS_INUTILIZADA)
            ->sortByDesc(fn (Nfe $n): int => match ($n->status) {
                Nfe::STATUS_TRANSMITIDA => 3,
                Nfe::STATUS_CONTINGENCIA => 2,
                default => 1,
            })
            ->first();

        if ($nfeAtiva) {
            $num = self::formatNotaNumero((string) ($nfeAtiva->numero ?? ''));
            // Modelo 55 = NF-e → NF; modelo 65 = NFC-e → NC
            $pref = ((string) ($nfeAtiva->modelo ?? '') === '65') ? 'NC' : 'NF';

            return $num !== '' ? self::formatDocPrefHtml($pref, $num) : '—';
        }

        $nfce = $venda->pdvVenda?->nfce;

        if ($nfce && ! in_array($nfce->status, [
            PdvVendaNfce::STATUS_CANCELADA,
            PdvVendaNfce::STATUS_REJEITADA,
        ], true)) {
            $num = self::formatNotaNumero((string) ($nfce->numero ?? ''));

            return $num !== '' ? self::formatDocPrefHtml('NC', $num) : '—';
        }

        return '—';
    }

    protected static function formatDocPrefHtml(string $prefix, string $numero): string
    {
        return '<span class="erp-doc-pref"><span class="erp-doc-pref__letra">'.e($prefix).'-</span><span class="erp-doc-pref__num">'.e($numero).'</span></span>';
    }

    protected static function formatNotaNumero(string $numero): string
    {
        $digits = preg_replace('/\D/', '', $numero) ?? '';

        if ($digits === '') {
            return trim($numero) !== '' ? trim($numero) : '';
        }

        return (string) (int) $digits;
    }

    /**
     * Nº Pedido estável = DAV (pedidos.numero). Mantém-se após reabrir/refaturar.
     */
    public static function formatNumeroDav(ForcaVendasOrder $record): string
    {
        $raw = trim((string) ($record->pedido?->numero ?? ''));

        if ($raw === '') {
            return (string) $record->id;
        }

        $digits = preg_replace('/\D/', '', $raw) ?? '';

        return $digits !== '' ? (string) (int) $digits : $raw;
    }

    /**
     * Número oficial da venda de faturamento (sequência independente do DAV).
     */
    public static function formatNumeroVenda(ForcaVendasOrder $record): string
    {
        $raw = trim((string) ($record->venda?->numero ?? ''));

        if ($raw === '') {
            return '—';
        }

        $digits = preg_replace('/\D/', '', $raw) ?? '';

        return $digits !== '' ? (string) (int) $digits : $raw;
    }

    /**
     * Desconto do pedido: soma dos itens (rateio da tela de venda) ou cabeçalho do DAV/payload.
     */
    public static function totalDesconto(ForcaVendasOrder $record): float
    {
        $pedido = $record->pedido;
        $somaItens = 0.0;

        if ($pedido) {
            // withSum('itens', 'desconto') na grade — evita carregar todos os itens.
            if (array_key_exists('itens_sum_desconto', $pedido->getAttributes())) {
                $somaItens = round((float) $pedido->itens_sum_desconto, 2);
            } elseif ($pedido->relationLoaded('itens')) {
                $somaItens = round((float) $pedido->itens->sum('desconto'), 2);
            }
        }

        if ($somaItens > 0) {
            return $somaItens;
        }

        $payload = is_array($record->payload) ? $record->payload : [];

        return round((float) (
            $pedido?->desconto_valor
            ?? $payload['desconto_valor']
            ?? 0
        ), 2);
    }

    /**
     * Bruto = líquido dos itens − acréscimos + descontos.
     * (O subtotal do pedido já embute acréscimo/desconto das linhas.)
     */
    public static function totalBruto(ForcaVendasOrder $record): float
    {
        $subtotal = (float) ($record->pedido?->subtotal ?? $record->total);

        return round($subtotal - self::totalAcrescimo($record) + self::totalDesconto($record), 2);
    }

    /**
     * Acréscimo do pedido: payload (tela de venda) ou frete legado do app.
     */
    public static function totalAcrescimo(ForcaVendasOrder $record): float
    {
        $payload = is_array($record->payload) ? $record->payload : [];

        if (isset($payload['acrescimo_valor']) && (float) $payload['acrescimo_valor'] > 0) {
            return round((float) $payload['acrescimo_valor'], 2);
        }

        $itens = is_array($payload['itens'] ?? null) ? $payload['itens'] : [];
        $soma = 0.0;

        foreach ($itens as $item) {
            if (! is_array($item)) {
                continue;
            }

            $soma += (float) ($item['acrescimo'] ?? 0);
        }

        if ($soma > 0) {
            return round($soma, 2);
        }

        return round((float) ($payload['frete'] ?? 0), 2);
    }

    /**
     * Linhas de pagamento da venda (payload.pagamentos ou cabeçalho legado).
     * Sem SQL — só dados já carregados no registro.
     *
     * @return list<array{nome: string, valor: float|null}>
     */
    public static function meioPagamentoLinhas(ForcaVendasOrder $record): array
    {
        $payload = is_array($record->payload) ? $record->payload : [];
        $raw = $payload['pagamentos'] ?? null;

        if (is_array($raw) && $raw !== []) {
            $linhas = [];

            foreach ($raw as $pag) {
                if (! is_array($pag)) {
                    continue;
                }

                $nome = mb_strtoupper(trim((string) (
                    $pag['descricao']
                    ?? $pag['forma_pagamento']
                    ?? $pag['forma']
                    ?? ''
                )), 'UTF-8');

                $valor = null;
                if (isset($pag['valor']) && is_numeric($pag['valor'])) {
                    $v = round((float) $pag['valor'], 2);
                    if ($v > 0.009) {
                        $valor = $v;
                    } else {
                        continue;
                    }
                } elseif ($nome === '') {
                    continue;
                }

                if ($nome === '') {
                    $nome = 'DINHEIRO';
                }

                $linhas[] = [
                    'nome' => $nome,
                    'valor' => $valor,
                ];
            }

            if ($linhas !== []) {
                return $linhas;
            }
        }

        $forma = trim((string) (
            $payload['forma_pagamento']
            ?? $record->pedido?->forma_pagamento
            ?? ''
        ));

        if ($forma === '') {
            return [];
        }

        // Legado / cabeçalho misto: "DINHEIRO / PIX" ou "DINHEIRO + PIX".
        $partes = preg_split('/\s*(?:\/|\+)\s*/u', $forma) ?: [];
        $linhas = [];

        foreach ($partes as $parte) {
            $nome = mb_strtoupper(trim((string) $parte), 'UTF-8');
            if ($nome === '') {
                continue;
            }
            $linhas[] = [
                'nome' => $nome,
                'valor' => null,
            ];
        }

        return $linhas;
    }

    public static function meioPagamentoRotuloAmigavel(string $nome): string
    {
        $chave = mb_strtoupper(trim($nome), 'UTF-8');
        $chave = str_replace(
            ['Á', 'À', 'Ã', 'Â', 'É', 'Ê', 'Í', 'Ó', 'Ô', 'Õ', 'Ú', 'Ç'],
            ['A', 'A', 'A', 'A', 'E', 'E', 'I', 'O', 'O', 'O', 'U', 'C'],
            $chave,
        );

        return match ($chave) {
            'DINHEIRO' => 'Dinheiro',
            'PIX' => 'PIX',
            'POS DEBITO' => 'POS Débito',
            'POS CREDITO' => 'POS Crédito',
            'CREDIARIO' => 'Crediário',
            default => trim($nome) !== '' ? trim($nome) : '—',
        };
    }

    /**
     * Texto completo (compatível com filtros/export): "Dinheiro / PIX".
     */
    public static function meioPagamentoLabel(ForcaVendasOrder $record): string
    {
        $linhas = self::meioPagamentoLinhas($record);

        if ($linhas === []) {
            return '—';
        }

        $nomes = [];
        foreach ($linhas as $linha) {
            $nomes[] = self::meioPagamentoRotuloAmigavel($linha['nome']);
        }

        return implode(' / ', $nomes);
    }

    /**
     * Grade: um meio; misto → "Dinheiro +". Tooltip: todos os meios (+ valores se persistidos).
     *
     * @return array{visivel: string, tooltip: string}
     */
    public static function meioPagamentoExibicao(ForcaVendasOrder $record): array
    {
        $linhas = self::meioPagamentoLinhas($record);

        if ($linhas === []) {
            return ['visivel' => '—', 'tooltip' => ''];
        }

        $primeiro = self::meioPagamentoRotuloAmigavel($linhas[0]['nome']);
        $misto = count($linhas) > 1;
        $visivel = $misto ? $primeiro.' +' : $primeiro;

        $temValor = false;
        foreach ($linhas as $linha) {
            if ($linha['valor'] !== null) {
                $temValor = true;
                break;
            }
        }

        $tooltipLinhas = [];
        foreach ($linhas as $linha) {
            $nome = mb_strtoupper(trim($linha['nome']), 'UTF-8');
            if ($temValor && $linha['valor'] !== null) {
                $tooltipLinhas[] = $nome.' — R$ '.ErpMoney::formatBr((float) $linha['valor']);
            } else {
                $tooltipLinhas[] = $nome;
            }
        }

        // title HTML: quebra de linha leve (Chrome/Edge).
        $tooltip = implode("\n", $tooltipLinhas);

        return [
            'visivel' => $visivel,
            'tooltip' => $tooltip,
        ];
    }

    /**
     * Exibição compacta a partir do texto completo (legado / testes).
     */
    public static function meioPagamentoLabelCompacto(string $labelCompleto): string
    {
        $label = trim($labelCompleto);
        if ($label === '' || $label === '—') {
            return $label === '' ? '—' : $label;
        }

        if (! preg_match('/\s*(?:\/|\+)\s*/u', $label)) {
            return $label;
        }

        $partes = preg_split('/\s*(?:\/|\+)\s*/u', $label) ?: [];
        $primeiro = trim((string) ($partes[0] ?? ''));

        if ($primeiro === '') {
            return $label;
        }

        return count($partes) > 1 ? $primeiro.' +' : $primeiro;
    }

    public static function meioPagamentoEhPix(ForcaVendasOrder $record): bool
    {
        $linhas = self::meioPagamentoLinhas($record);
        $temPix = false;

        foreach ($linhas as $linha) {
            if (str_contains(mb_strtoupper($linha['nome'], 'UTF-8'), 'PIX')) {
                $temPix = true;
                break;
            }
        }

        if (! $temPix) {
            $label = mb_strtoupper(self::meioPagamentoLabel($record), 'UTF-8');
            if ($label === '—' || ! str_contains($label, 'PIX')) {
                return false;
            }
        }

        if (! $record->relationLoaded('empresa') || ! (bool) ($record->empresa?->param_pix_habilitar ?? false)) {
            return false;
        }

        return (bool) ($record->tem_pix_api ?? false);
    }

    /**
     * URL do Google Maps com as coordenadas GPS gravadas no pedido (aparelho).
     * Retorna null se latitude/longitude forem inválidas ou ausentes.
     */
    public static function googleMapsUrl(ForcaVendasOrder $record): ?string
    {
        $latRaw = $record->latitude;
        $lngRaw = $record->longitude;

        if ($latRaw === null || $lngRaw === null || $latRaw === '' || $lngRaw === '') {
            return null;
        }

        if (! is_numeric($latRaw) || ! is_numeric($lngRaw)) {
            return null;
        }

        $lat = (float) $latRaw;
        $lng = (float) $lngRaw;

        if ($lat < -90.0 || $lat > 90.0 || $lng < -180.0 || $lng > 180.0) {
            return null;
        }

        return 'https://www.google.com/maps?q='.rawurlencode(sprintf('%.7f,%.7f', $lat, $lng));
    }
}

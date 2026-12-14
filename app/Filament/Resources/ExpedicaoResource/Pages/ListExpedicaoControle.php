<?php

namespace App\Filament\Resources\ExpedicaoResource\Pages;

use App\Filament\Concerns\InteractsWithErpListPage;
use App\Filament\Pages\ExpedicaoBipagemPage;
use App\Filament\Resources\ExpedicaoResource;
use App\Models\Entrega;
use App\Models\Venda;
use App\Support\Erp\ErpAccess;
use App\Support\Erp\ErpScreen;
use App\Support\Erp\ErpTimezone;
use App\Support\Erp\Expedicao\ExpedicaoConfig;
use App\Support\Logistica\ExpedicaoService;
use App\Support\TikTokShop\TiktokExpedicaoService;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use App\Support\Erp\Expedicao\ExpedicaoPlataformas;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;

class ListExpedicaoControle extends ListRecords
{
    use InteractsWithErpListPage;

    protected static string $resource = ExpedicaoResource::class;

    protected static ?string $title = '';

    public string $periodoDe = '';

    public string $periodoAte = '';

    public string $periodoDeApplied = '';

    public string $periodoAteApplied = '';

    #[Url(as: 'status')]
    public string $statusFilter = 'pendentes';

    #[Url(as: 'pedido')]
    public string $numeroPedido = '';

    /** @var array<int, string> */
    public array $selecionados = [];

    public bool $limitePedidosAvisoOpen = false;

    public int $limitePedidosAvisoMax = 0;

    public ?string $selecionadoLimitePendente = null;

    /** Entrega cujo modal de ações da plataforma está aberto (null = fechado). */
    public ?int $acoesEntregaId = null;

    /** Escolha do método de envio/coleta TikTok, dentro do modal de ações. */
    public bool $tiktokEnvioModalAberto = false;

    /**
     * Histórico de rastreamento do pedido aberto no modal (consulta sob demanda; zera ao abrir/fechar o modal).
     *
     * @var list<array{data: string, hora: string, descricao: string}>
     */
    public array $rastreioEventos = [];

    public ?string $rastreioMensagem = null;

    public bool $rastreioConsultado = false;

    public function mount(): void
    {
        parent::mount();

        ErpScreen::set('Controle de Expedição');

        $hoje = ErpTimezone::toLocal();

        if ($this->periodoDe === '') {
            $this->periodoDe = $hoje->format('Y-m-d');
        }

        if ($this->periodoAte === '') {
            $this->periodoAte = $hoje->format('Y-m-d');
        }

        if ($this->periodoDeApplied === '') {
            $this->periodoDeApplied = $this->periodoDe;
        }

        if ($this->periodoAteApplied === '') {
            $this->periodoAteApplied = $this->periodoAte;
        }

        $this->statusFilter = $this->normalizeStatusFilter($this->statusFilter);
    }

    protected static function erpListPageClass(): string
    {
        return 'erp-expedicao-controle-page';
    }

    protected function erpListEntityName(): string
    {
        return 'um pedido';
    }

    protected function customErpListKeyboardConfig(): array
    {
        return [
            'searchInput' => '.erp-expedicao__pedido-input',
            'extraKeys' => [
                'F5' => ['method' => 'refreshTable'],
                'F9' => ['method' => 'confirmarSelecionados'],
            ],
        ];
    }

    public function table(Table $table): Table
    {
        return ExpedicaoResource::table($table)
            ->defaultSort(null)
            ->recordUrl(null)
            ->recordAction('highlightRecord')
            ->recordClasses(function (Model $record): string {
                $classes = ['erp-expedicao-row--' . ($record->status ?? 'pendente')];

                if ($this->highlightedRecordId === $record->getKey()) {
                    $classes[] = 'erp-row-selected';
                }

                if (in_array((string) $record->getKey(), $this->selecionados, true)) {
                    $classes[] = 'erp-expedicao-row--checked';
                }

                return implode(' ', $classes);
            });
    }

    protected function getTableQuery(): Builder
    {
        $query = parent::getTableQuery()
            ->with(['venda', 'usuarioExpedicao'])
            ->whereIn((new Entrega)->qualifyColumn('status'), Entrega::statusControleFiltro($this->statusFilter));

        if (filled($this->periodoDeApplied)) {
            $query->whereHas('venda', fn (Builder $v): Builder => $v->whereDate('data', '>=', $this->periodoDeApplied));
        }

        if (filled($this->periodoAteApplied)) {
            $query->whereHas('venda', fn (Builder $v): Builder => $v->whereDate('data', '<=', $this->periodoAteApplied));
        }

        if (filled(trim($this->numeroPedido))) {
            $term = ltrim(trim($this->numeroPedido), '0') ?: '0';
            $query->whereHas('venda', fn (Builder $v): Builder => $v->where('numero', 'like', '%' . $term . '%'));
        }

        $entregaTable = (new Entrega)->getTable();
        $vendaTable = (new Venda)->getTable();

        return $query
            ->leftJoin("{$vendaTable} as expedicao_controle_vendas", 'expedicao_controle_vendas.id', '=', "{$entregaTable}.venda_id")
            ->reorder()
            ->orderByDesc('expedicao_controle_vendas.numero')
            ->orderByDesc("{$entregaTable}.id")
            ->select("{$entregaTable}.*");
    }

    #[Computed]
    public function totalListaFormatado(): string
    {
        $total = (float) Venda::query()
            ->whereIn('id', $this->getTableQuery()->select((new Entrega)->qualifyColumn('venda_id')))
            ->sum('total');

        return 'R$ ' . number_format($total, 2, ',', '.');
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->gap(false)
            ->components([
                View::make('filament.components.erp.expedicao.controle-screen'),
                EmbeddedTable::make()->columnSpanFull(),
                View::make('filament.components.erp.expedicao.controle-footer'),
                View::make('filament.components.erp.expedicao.acoes-modal'),
            ]);
    }

    public function consultar(): void
    {
        $this->periodoDeApplied = $this->periodoDe;
        $this->periodoAteApplied = $this->periodoAte;
        $this->selecionados = [];
        $this->clearListSelection();
        $this->resetTable();
    }

    public function updatedStatusFilter(): void
    {
        $this->statusFilter = $this->normalizeStatusFilter($this->statusFilter);
        $this->selecionados = [];
        $this->resetTable();
    }

    public function updatedNumeroPedido(): void
    {
        $this->selecionados = [];
        $this->resetTable();
    }

    public function desmarcarTodos(): void
    {
        $this->selecionados = [];
    }

    public function marcarTodos(): void
    {
        $max = ExpedicaoConfig::make()->maxPedidosControle();
        $ids = $this->getTableQuery()
            ->pluck((new Entrega)->qualifyColumn('id'))
            ->map(fn ($id): string => (string) $id)
            ->take($max)
            ->all();

        $this->selecionados = $ids;

        if ($this->getTableQuery()->count() > $max) {
            $this->notifyLimitePedidosSelecionados($max);
        }
    }

    public function toggleSelecionado(int $id): void
    {
        $key = (string) $id;

        if (in_array($key, $this->selecionados, true)) {
            $this->selecionados = array_values(array_filter(
                $this->selecionados,
                fn (string $value): bool => $value !== $key,
            ));

            return;
        }

        $max = ExpedicaoConfig::make()->maxPedidosControle();

        if (count($this->selecionados) >= $max) {
            $this->notifyLimitePedidosSelecionados($max, $id);

            return;
        }

        $this->selecionados[] = $key;
    }

    public function confirmarSelecionados(): void
    {
        if (! ErpAccess::currentCan('logistica.update')) {
            Notification::make()->title('Sem permissão.')->danger()->send();

            return;
        }

        $ids = array_values(array_filter(array_map('intval', $this->selecionados)));

        if ($ids === []) {
            Notification::make()
                ->title('Selecione ao menos um pedido.')
                ->warning()
                ->send();

            return;
        }

        $max = ExpedicaoConfig::make()->maxPedidosControle();

        if (count($ids) > $max) {
            $this->notifyLimitePedidosSelecionados($max);

            return;
        }

        (new ExpedicaoService())->iniciarSessao($ids);

        $this->redirect(ExpedicaoBipagemPage::getUrl(['ids' => implode(',', $ids)]));
    }

    // ---- TikTok Shop (só pedidos dessa plataforma; as demais vendas não passam por aqui) ----------------------------

    // ---- Plataformas (coluna Plataforma + modal de ações; a grade só identifica, o detalhe carrega ao abrir) ----------

    /**
     * Plataforma de cada linha da página (entrega => chave), em uma consulta curta. Não lê NF-e, pacotes nem payload.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function plataformasDaPagina(): array
    {
        return app(ExpedicaoPlataformas::class)->identificar($this->getTableRecords());
    }

    /**
     * Decide se as colunas Plataforma/Ações existem. Não pode usar `plataformasDaPagina` (lê as linhas da tabela):
     * a coluna é avaliada durante a montagem da tabela e causaria acesso recursivo à propriedade computada.
     */
    public function temPlataformaNaPagina(): bool
    {
        return ExpedicaoPlataformas::existeNoErp();
    }

    public function abrirAcoesPlataforma(int $entregaId): void
    {
        $entrega = ExpedicaoResource::getEloquentQuery()->whereKey($entregaId)->first(['id', 'venda_id']);

        if (! $entrega instanceof Entrega || ! isset(app(ExpedicaoPlataformas::class)->identificar([$entrega])[$entrega->id])) {
            return;
        }

        $this->tiktokEnvioModalAberto = false;
        $this->limparRastreio();
        $this->acoesEntregaId = (int) $entrega->id;
        unset($this->tiktokAcao, $this->acoesEntrega);
    }

    public function fecharAcoesPlataforma(): void
    {
        $this->acoesEntregaId = null;
        $this->tiktokEnvioModalAberto = false;
        $this->limparRastreio();
        unset($this->tiktokAcao, $this->acoesEntrega);
    }

    private function limparRastreio(): void
    {
        $this->rastreioEventos = [];
        $this->rastreioMensagem = null;
        $this->rastreioConsultado = false;
    }

    /** Histórico de rastreamento do pedido aberto no modal: 1 consulta por clique, sem gravar nem agendar nada. */
    public function consultarRastreioTiktok(): void
    {
        $entrega = $this->entregasTiktokMarcadas()->first();

        if (! $entrega instanceof Entrega) {
            $this->rastreioMensagem = 'Abra as ações de um pedido TikTok.';
            $this->rastreioConsultado = true;

            return;
        }

        try {
            $r = app(TiktokExpedicaoService::class)->historicoRastreamento($entrega);
        } catch (\Throwable) {
            $r = ['ok' => false, 'message' => 'Falha inesperada ao consultar o rastreamento.'];
        }

        $this->rastreioEventos = $r['ok'] ? ($r['eventos'] ?? []) : [];
        $this->rastreioMensagem = $r['message'];
        $this->rastreioConsultado = true;
    }

    /**
     * Contexto TikTok (NF-e, pacote, transportadora, rastreio) do pedido aberto no modal. Só é consultado com o modal
     * aberto (a vista lê esta propriedade apenas dentro do modal); as operações abaixo agem sobre esta única entrega.
     *
     * @return array<int, array<string, mixed>>
     */
    #[Computed]
    public function tiktokAcao(): array
    {
        if ($this->acoesEntregaId === null) {
            return [];
        }

        return app(TiktokExpedicaoService::class)->contextos(Entrega::query()->whereKey($this->acoesEntregaId)->get(['id', 'venda_id']));
    }

    /** Cabeçalho do modal (número e cliente), lido só com o modal aberto. */
    #[Computed]
    public function acoesEntrega(): ?Entrega
    {
        return $this->acoesEntregaId === null
            ? null
            : Entrega::query()->with('venda:id,numero')->whereKey($this->acoesEntregaId)->first(['id', 'venda_id', 'cliente_nome', 'status']);
    }

    /** @return Collection<int, Entrega> */
    private function entregasTiktokMarcadas(): Collection
    {
        $ids = array_keys($this->tiktokAcao);

        return $ids === [] ? new Collection : Entrega::query()->whereIn('id', $ids)->orderBy('id')->get();
    }

    public function pedirEnvioTiktok(): void
    {
        if (! ErpAccess::currentCan('logistica.update')) {
            Notification::make()->title('Sem permissão.')->danger()->send();

            return;
        }

        if ($this->tiktokAcao === []) {
            Notification::make()->title('Abra as ações de um pedido TikTok.')->warning()->send();

            return;
        }

        $this->tiktokEnvioModalAberto = true;
    }

    public function fecharEnvioTiktok(): void
    {
        $this->tiktokEnvioModalAberto = false;
    }

    /** @param string $metodo PICKUP (coleta) ou DROP_OFF (entrega na agência) */
    public function solicitarEnvioTiktok(string $metodo): void
    {
        $this->tiktokEnvioModalAberto = false;

        if (! ErpAccess::currentCan('logistica.update')) {
            Notification::make()->title('Sem permissão.')->danger()->send();

            return;
        }

        $servico = app(TiktokExpedicaoService::class);
        $ok = [];
        $falhas = [];

        foreach ($this->entregasTiktokMarcadas() as $entrega) {
            try {
                $r = $servico->solicitarEnvio($entrega, $metodo);
            } catch (\Throwable) {
                $r = ['ok' => false, 'message' => 'Pedido '.$entrega->numero.': falha inesperada ao solicitar o envio.'];
            }

            $r['ok'] ? $ok[] = $r['message'] : $falhas[] = $r['message'];
        }

        $this->notificarLote($ok, $falhas);
    }

    public function imprimirEtiquetaTiktok(): void
    {
        if (! ErpAccess::currentCan('logistica.print')) {
            Notification::make()->title('Sem permissão para imprimir.')->danger()->send();

            return;
        }

        // Mesma regra do botão: etiqueta só depois do envio/coleta solicitado (use Atualizar se foi pedido fora do ERP).
        if (! collect($this->tiktokAcao)->contains(fn (array $c): bool => (bool) ($c['etiqueta_apta'] ?? false))) {
            Notification::make()->title('A etiqueta só fica disponível depois de solicitar o envio ou a coleta.')->warning()->send();

            return;
        }

        $servico = app(TiktokExpedicaoService::class);
        $entregas = $this->entregasTiktokMarcadas()->take(5);
        $ok = [];
        $falhas = [];
        $urls = [];

        foreach ($entregas as $entrega) {
            try {
                $r = $servico->etiqueta($entrega, (int) Auth::id());
            } catch (\Throwable) {
                $r = ['ok' => false, 'message' => 'Pedido '.$entrega->numero.': falha inesperada ao obter a etiqueta.'];
            }

            if ($r['ok'] && isset($r['token'])) {
                $urls[] = route('erp.expedicao.tiktok-etiqueta', ['token' => $r['token']]);
                $ok[] = $r['message'];
            } else {
                $falhas[] = $r['message'];
            }
        }

        foreach ($urls as $url) {
            $this->js('window.open('.\Illuminate\Support\Js::from($url).", '_blank')");
        }

        $this->notificarLote($urls === [] ? [] : [count($urls) === 1 ? 'Etiqueta aberta para impressão.' : count($urls).' etiquetas abertas para impressão.'], $falhas);
        unset($this->plataformasDaPagina, $this->tiktokAcao);
    }

    public function atualizarTiktok(): void
    {
        $r = app(TiktokExpedicaoService::class)->atualizar($this->entregasTiktokMarcadas());

        unset($this->plataformasDaPagina, $this->tiktokAcao);
        $r['ok'] ? $this->notificarLote([$r['message']], []) : $this->notificarLote([], [$r['message']]);
    }

    public function reenviarNfeTiktok(): void
    {
        if (! ErpAccess::currentCan('logistica.update')) {
            Notification::make()->title('Sem permissão.')->danger()->send();

            return;
        }

        $servico = app(TiktokExpedicaoService::class);
        $ok = [];
        $falhas = [];
        $tentou = false;

        foreach ($this->entregasTiktokMarcadas() as $entrega) {
            $codigo = $this->tiktokAcao[(int) $entrega->getKey()]['nfe']['codigo'] ?? '';

            if (! in_array($codigo, ['rejeitada', 'erro'], true)) {
                continue;
            }

            $tentou = true;

            try {
                $r = $servico->reenviarNfe($entrega);
            } catch (\Throwable) {
                $r = ['ok' => false, 'message' => 'Pedido '.$entrega->numero.': falha inesperada ao reenviar a NF-e.'];
            }

            $r['ok'] ? $ok[] = $r['message'] : $falhas[] = $r['message'];
        }

        if (! $tentou) {
            $falhas[] = 'Nenhum pedido selecionado com NF-e rejeitada ou com erro.';
        }

        unset($this->plataformasDaPagina, $this->tiktokAcao);
        $this->notificarLote($ok, $falhas);
    }

    /**
     * @param  list<string>  $ok
     * @param  list<string>  $falhas
     */
    private function notificarLote(array $ok, array $falhas): void
    {
        if ($ok !== []) {
            Notification::make()->title(implode(' | ', array_slice($ok, 0, 3)))->success()->send();
        }

        if ($falhas !== []) {
            Notification::make()->title(implode(' | ', array_slice($falhas, 0, 3)))->warning()->send();
        }

        unset($this->plataformasDaPagina, $this->tiktokAcao);
        $this->resetTable();
    }

    public function refreshTable(): void
    {
        $this->resetTable();

        Notification::make()->title('Lista atualizada.')->success()->send();
    }

    private function normalizeStatusFilter(string $status): string
    {
        return in_array($status, ['pendentes', 'expedidos', 'todos'], true) ? $status : 'pendentes';
    }

    private function notifyLimitePedidosSelecionados(int $max, ?int $idTentativa = null): void
    {
        $this->limitePedidosAvisoMax = $max;
        $this->selecionadoLimitePendente = $idTentativa !== null ? (string) $idTentativa : null;
        $this->limitePedidosAvisoOpen = true;
    }

    public function fecharLimitePedidosAviso(): void
    {
        $this->enforceLimiteSelecionados($this->selecionadoLimitePendente);
        $this->selecionadoLimitePendente = null;
        $this->limitePedidosAvisoOpen = false;
        $this->resetTable();
    }

    private function enforceLimiteSelecionados(?string $removerId = null): void
    {
        $max = ExpedicaoConfig::make()->maxPedidosControle();

        if ($removerId !== null) {
            $this->selecionados = array_values(array_filter(
                $this->selecionados,
                fn (string $value): bool => $value !== $removerId,
            ));
        }

        if (count($this->selecionados) > $max) {
            $this->selecionados = array_values(array_slice($this->selecionados, 0, $max));
        }
    }
}

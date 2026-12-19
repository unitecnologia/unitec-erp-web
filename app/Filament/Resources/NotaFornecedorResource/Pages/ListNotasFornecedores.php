<?php

namespace App\Filament\Resources\NotaFornecedorResource\Pages;

use App\Filament\Concerns\InteractsWithErpListPage;
use App\Filament\Concerns\ManagesImportarXmlModal;
use App\Filament\Resources\NotaFornecedorResource;
use App\Models\Empresa;
use App\Models\NotaFornecedor;
use App\Models\VendasParametro;
use App\Support\Erp\Compra\CancelarCompraService;
use App\Support\Erp\ErpContext;
use App\Support\Erp\ErpScreen;
use App\Support\Fiscal\DistribuicaoDfeConfig;
use App\Support\Fiscal\DistribuicaoDfeMensagens;
use App\Support\Fiscal\DistribuicaoDfeService;
use App\Support\Fiscal\NotaFornecedorConsultaChaveService;
use App\Support\Fiscal\NotaFornecedorXmlDownloadService;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Js;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Unitec\FiscalEngine\Exception\FiscalEngineException;

class ListNotasFornecedores extends ListRecords
{
    use InteractsWithErpListPage;
    use ManagesImportarXmlModal;

    protected static string $resource = NotaFornecedorResource::class;

    protected static ?string $title = '';

    #[Url(as: 'q')]
    public string $localSearch = '';

    public string $localSearchDe = '';

    public string $localSearchAte = '';

    #[Url(as: 'campo')]
    public string $searchColumn = 'data_emissao';

    #[Url(as: 'status')]
    public string $statusFilter = 'todas';

    public string $periodoDe = '';

    public string $periodoAte = '';

    public string $periodoDeApplied = '';

    public string $periodoAteApplied = '';

    public ?string $nfFornFiscalOverlayTitulo = null;

    public ?string $nfFornFiscalOverlayMensagem = null;

    public ?string $nfFornFiscalOverlayCodigo = null;

    public ?string $nfFornFiscalOverlayOrigem = null;

    /** @var 'error'|'warning'|'info' */
    public string $nfFornFiscalOverlayTone = 'error';

    public bool $consultaChaveModalOpen = false;

    public string $consultaChaveInput = '';

    public bool $notaFornecedorDanfeModalOpen = false;

    public ?int $notaFornecedorDanfeId = null;

    /**
     * Dados leves da nota marcada (id, status, chave, cancelada), validados no escopo da empresa.
     *
     * @var array<string, mixed>
     */
    #[Locked]
    public array $selecaoInfo = [];

    public function mount(): void
    {
        parent::mount();

        ErpScreen::set('Notas de Fornecedores');

        // Datas vazias = sem filtro de período (lista tudo).
        $this->periodoDe = $this->normalizePeriodDate($this->periodoDe) ?? '';
        $this->periodoAte = $this->normalizePeriodDate($this->periodoAte) ?? '';
        $this->periodoDeApplied = $this->normalizePeriodDate($this->periodoDeApplied) ?? $this->periodoDe;
        $this->periodoAteApplied = $this->normalizePeriodDate($this->periodoAteApplied) ?? $this->periodoAte;
        $this->localSearchDe = $this->normalizePeriodDate($this->localSearchDe) ?? '';
        $this->localSearchAte = $this->normalizePeriodDate($this->localSearchAte) ?? '';

        $this->statusFilter = $this->normalizeStatusFilter($this->statusFilter);
        $this->searchColumn = $this->normalizeSearchColumn($this->searchColumn);

        CancelarCompraService::repararNotasComCompraCancelada();

        $this->dispatch(
            'erp-hydrate-nf-forn-dates',
            de: $this->periodoDe,
            ate: $this->periodoAte,
            deEmissao: $this->localSearchDe,
            ateEmissao: $this->localSearchAte,
        );
    }

    protected function normalizeSearchColumn(string $column): string
    {
        if ($column === 'data_entrada') {
            return 'periodo_entrada';
        }

        return array_key_exists($column, $this->filterFieldOptions())
            ? $column
            : 'data_emissao';
    }

    /**
     * @return array<string, string>
     */
    protected function filterFieldOptions(): array
    {
        return [
            'periodo_entrada' => 'Período (Data Entrada)',
            'data_emissao' => 'Data Emissão',
            'numero' => 'Número',
            'chave' => 'Chave',
            'cnpj' => 'CNPJ',
            'nome' => 'Fornecedor',
            'nsu' => 'NSU',
            'total' => 'Total',
        ];
    }

    protected static function erpListPageClass(): string
    {
        return 'erp-nfe-page';
    }

    protected function erpListExtraPageClasses(): array
    {
        return ['erp-notas-fornecedores-page'];
    }

    protected function erpListEntityName(): string
    {
        return 'uma nota de fornecedor';
    }

    protected function customErpListKeyboardConfig(): array
    {
        // Config estática: o script da lista é registrado uma única vez, então o atalho
        // não pode depender do estado da seleção. O erp-list.js já ignora a tecla quando o
        // botão `data-erp-key` correspondente está desabilitado, e o F4 decide no servidor
        // (acaoF4) entre Confirmar e Ler XML conforme a nota marcada.
        // create/edit/delete/refresh ficam nulos para o F2–F5 não caírem em método inexistente.
        return [
            'searchInput' => '.erp-nfe__period-from, .erp-nfe__search-text, .erp-nfe__search-date-from',
            'searchFocusKey' => 'F12',
            // Seleção só pela flag: clique em célula não marca nem destaca a linha.
            'rowSelection' => false,
            'create' => null,
            'edit' => null,
            'delete' => null,
            'refresh' => null,
            'extraKeys' => [
                'F2' => ['method' => 'openConsultaChaveModal'],
                'F3' => ['method' => 'consultarLote'],
                'F4' => ['method' => 'acaoF4'],
                'F5' => ['method' => 'desconhecerNota'],
            ],
        ];
    }

    protected function bloquearAcaoNaAbaAceitas(string $acao): bool
    {
        if ($this->statusFilter !== 'aceita') {
            return false;
        }

        Notification::make()
            ->title("Ação \"{$acao}\" indisponível na aba Aceitas.")
            ->warning()
            ->send();

        return true;
    }

    public function table(Table $table): Table
    {
        // Seleção só pela flag da linha; clicar em outras células não marca.
        return NotaFornecedorResource::table($table)
            ->recordUrl(null)
            ->recordAction(null)
            ->recordClasses(function (\Illuminate\Database\Eloquent\Model $record): string {
                $classes = $this->erpListRecordClasses($record);

                if ((int) $this->highlightedRecordId === (int) $record->getKey()) {
                    $classes[] = 'erp-row-selected';
                }

                return implode(' ', array_filter($classes));
            });
    }

    /**
     * Confirmar e Desconhecer só valem para nota pendente.
     * Nota aceita troca o F4 por Ler XML; o F5 continua desligado.
     */
    public function acaoNotaPendenteDesabilitada(): bool
    {
        if ($this->statusFilter === 'aceita') {
            return true;
        }

        $info = $this->selecaoAtual();

        if ($info === null) {
            return true;
        }

        return ($info['status'] ?? '') !== NotaFornecedor::STATUS_PENDENTE;
    }

    /**
     * Nota já aceita/confirmada: o lugar do F4 deixa de ser Confirmar e passa a ler o XML.
     */
    public function botaoConfirmarExibeLerXml(): bool
    {
        $info = $this->selecaoAtual();

        if ($info === null) {
            return false;
        }

        return in_array($info['status'] ?? '', [
            NotaFornecedor::STATUS_ACEITA,
            NotaFornecedor::STATUS_GEROU_COMPRAS,
        ], true);
    }

    /**
     * Ler XML fica bloqueado sem nota marcada, para nota pendente, que já gerou compras ou NF-e cancelada na SEFAZ.
     */
    public function lerXmlSelecionadaDesabilitada(): bool
    {
        $info = $this->selecaoAtual();

        if ($info === null) {
            return true;
        }

        if (in_array($info['status'] ?? '', [
            NotaFornecedor::STATUS_PENDENTE,
            NotaFornecedor::STATUS_GEROU_COMPRAS,
        ], true)) {
            return true;
        }

        return (bool) ($info['cancelada'] ?? false);
    }

    /**
     * Dados leves da nota marcada (guardados na seleção; nenhuma consulta no render).
     * Só vale quando batem com a nota efetivamente marcada na flag.
     *
     * @return array{id: int, status: string, chave: string, cancelada: bool}|null
     */
    protected function selecaoAtual(): ?array
    {
        $id = (int) ($this->highlightedRecordId ?? 0);

        if ($id <= 0 || (int) ($this->selecaoInfo['id'] ?? 0) !== $id) {
            return null;
        }

        return $this->selecaoInfo;
    }

    /**
     * Estado dos botões que dependem da nota marcada (mesma regra do render e do sync pelo cliente).
     *
     * @return array{f4: array{mode: string, disabled: bool, title: string}, f5: array{disabled: bool, title: string}, danfe: array{disabled: bool, title: string}}
     */
    public function botoesSelecaoEstado(): array
    {
        $somenteLeituraAceitas = $this->statusFilter === 'aceita';
        $semNota = $this->selecaoAtual() === null;
        $exibeLerXml = $this->botaoConfirmarExibeLerXml();
        $lerXmlDesabilitado = $this->lerXmlSelecionadaDesabilitada();
        $acaoDesabilitada = $this->acaoNotaPendenteDesabilitada();

        if ($exibeLerXml) {
            $f4Title = $lerXmlDesabilitado
                ? 'Indisponível para nota pendente, cancelada ou que já gerou compras'
                : 'Ler XML da nota selecionada';
        } elseif ($somenteLeituraAceitas) {
            $f4Title = 'Indisponível na aba Aceitas';
        } elseif ($semNota) {
            $f4Title = 'Selecione uma nota';
        } elseif ($acaoDesabilitada) {
            $f4Title = 'Nota já confirmada';
        } else {
            $f4Title = 'Confirmar a nota marcada';
        }

        if ($somenteLeituraAceitas) {
            $f5Title = 'Indisponível na aba Aceitas';
        } elseif ($semNota) {
            $f5Title = 'Selecione uma nota';
        } elseif ($acaoDesabilitada) {
            $f5Title = 'Somente notas pendentes podem ser desconhecidas';
        } else {
            $f5Title = '';
        }

        return [
            'f4' => [
                'mode' => $exibeLerXml ? 'xml' : 'confirmar',
                'disabled' => $exibeLerXml ? $lerXmlDesabilitado : $acaoDesabilitada,
                'title' => $f4Title,
            ],
            'f5' => ['disabled' => $acaoDesabilitada, 'title' => $f5Title],
            'danfe' => ['disabled' => $semNota, 'title' => $semNota ? 'Selecione uma nota' : ''],
        ];
    }

    /**
     * Quadro completo da seleção para o cliente (flag, linha, chave e botões).
     *
     * @return array<string, mixed>
     */
    protected function selecaoPayload(): array
    {
        $info = $this->selecaoAtual();

        return [
            'id' => $info['id'] ?? null,
            'chave' => $info['chave'] ?? '',
            'botoes' => $this->botoesSelecaoEstado(),
        ];
    }

    /**
     * Atualiza só a flag/linha/botões no navegador, sem renderizar a grade de novo.
     */
    protected function sincronizarSelecaoNoCliente(): void
    {
        $this->dispatch('erp-nf-forn-selecao', ...$this->selecaoPayload());
        $this->skipRender();
    }

    /**
     * Lê só o necessário da nota (sem o XML) no escopo da empresa e guarda na seleção.
     * O XML só é lido para nota aceita, para saber se a NF-e foi cancelada.
     */
    protected function carregarSelecaoInfo(int $id): bool
    {
        $nota = $this->findNotaLeveNoEscopo($id);

        if (! $nota) {
            $this->selecaoInfo = [];

            return false;
        }

        $cancelada = false;

        if ($nota->status === NotaFornecedor::STATUS_ACEITA) {
            $xml = (string) (NotaFornecedor::query()->whereKey($nota->id)->value('xml') ?? '');
            $cancelada = $this->xmlIndicaNfeCancelada($xml);
        }

        $this->selecaoInfo = [
            'id' => (int) $nota->id,
            'status' => (string) $nota->status,
            'chave' => (string) ($nota->chave ?? ''),
            'cancelada' => $cancelada,
        ];

        return true;
    }

    /**
     * Cada botão só age sobre a nota efetivamente marcada na flag.
     * Se o servidor e a flag divergirem, a seleção é limpa e o usuário marca de novo.
     */
    protected function idNotaMarcadaOuNotifica(string $acao): ?int
    {
        $id = $this->highlightedRecordIdOrNotify($acao);

        if (! $id) {
            return null;
        }

        if ($this->selecaoAtual() === null) {
            $this->clearListSelection();

            Notification::make()
                ->title('Marque a nota (flag) novamente.')
                ->warning()
                ->send();

            return null;
        }

        return (int) $id;
    }

    /**
     * F4: Ler XML (nota aceita) ou Confirmar (nota pendente), sempre conforme a nota marcada.
     */
    public function acaoF4(): void
    {
        if ($this->botaoConfirmarExibeLerXml()) {
            $id = $this->idNotaMarcadaOuNotifica('ler o XML');

            if ($id && ! $this->lerXmlSelecionadaDesabilitada()) {
                $this->openLerXml($id);
            }

            return;
        }

        $this->confirmarNota();
    }

    protected function clearListSelection(): void
    {
        $this->highlightedRecordId = null;
        $this->selecaoInfo = [];
    }

    /**
     * Compatibilidade com chamadas antigas: marcar é sempre pela flag, validado no escopo.
     */
    public function highlightRecord(int|string $recordId): void
    {
        $this->alternarSelecionado($recordId, true);
    }

    public function refreshTable(): void
    {
        $this->clearListSelection();
        $this->resetTable();
        $this->syncErpListSyncVersionFromStore();

        Notification::make()
            ->title('Lista atualizada.')
            ->success()
            ->send();
    }

    /**
     * Notifica e devolve true quando o XML/resumo da nota indica NF-e cancelada, denegada ou incompatível.
     */
    private function bloquearConfirmacaoNfeCancelada(NotaFornecedor $nota): bool
    {
        $xml = trim((string) $nota->xml);

        if ($xml === '' || ! $this->xmlIndicaNfeCancelada($xml)) {
            return false;
        }

        Notification::make()
            ->title('NF-e cancelada')
            ->body('A SEFAZ informa que esta NF-e está cancelada. A nota não pode ser confirmada nem gerar compra.')
            ->danger()
            ->send();

        return true;
    }

    private function xmlIndicaNfeCancelada(string $xml): bool
    {
        if ($xml === '') {
            return false;
        }

        if (preg_match('/<cSitNFe>\s*3\s*<\/cSitNFe>/', $xml) === 1) {
            return true;
        }

        if (preg_match('/<tpEvento>\s*110111\s*<\/tpEvento>/', $xml) === 1) {
            return true;
        }

        return preg_match('/<infProt\b[^>]*>[\s\S]*?<cStat>\s*(101|151)\s*<\/cStat>/', $xml) === 1;
    }

    /**
     * Marca/desmarca a nota pela flag. Só uma nota fica marcada por vez.
     *
     * Idempotente: o checkbox informa o estado desejado ($marcar). Sem ele, alterna.
     * Valida a nota no escopo da empresa, lê só id/status/chave (sem XML) e atualiza o
     * navegador por evento, sem renderizar a grade de novo.
     */
    public function alternarSelecionado(int|string $recordId, ?bool $marcar = null): void
    {
        $id = (int) $recordId;
        $atual = (int) ($this->highlightedRecordId ?? 0);
        $marcar ??= $atual !== $id;

        if (! $marcar) {
            // Desmarcar só vale para a nota que está marcada; outro id não mexe na seleção.
            if ($atual === $id) {
                $this->clearListSelection();
            }
        } elseif ($id > 0 && $atual === $id && $this->selecaoAtual() !== null) {
            // Já marcada: nada a refazer.
        } elseif ($id > 0 && $this->carregarSelecaoInfo($id)) {
            $this->highlightedRecordId = $id;
        } else {
            $this->clearListSelection();
            Notification::make()->title('Nota não encontrada.')->danger()->send();
        }

        $this->sincronizarSelecaoNoCliente();
    }

    /**
     * A grade não carrega o XML (longText): só as colunas exibidas. O XML é lido sob demanda.
     */
    protected function getTableQuery(): Builder
    {
        $table = (new NotaFornecedor())->getTable();

        return $this->buildListQuery()->select([
            "{$table}.id",
            "{$table}.empresa_id",
            "{$table}.data_entrada",
            "{$table}.data_emissao",
            "{$table}.numero",
            "{$table}.chave",
            "{$table}.cnpj",
            "{$table}.nome",
            "{$table}.nsu",
            "{$table}.total",
            "{$table}.status",
            "{$table}.compra_id",
        ]);
    }

    protected function buildListQuery(): Builder
    {
        $query = parent::getTableQuery();

        // Escopo central: sem empresa ativa não há acesso; nota sem empresa só em instalação de empresa única.
        $query->daEmpresa(ErpContext::currentEmpresaId());

        if ($this->statusFilter !== 'todas') {
            $query->where('status', $this->statusFilter);
        }

        if ($this->isPeriodoEntradaFilter()) {
            if ($de = $this->normalizePeriodDate($this->periodoDeApplied)) {
                $query->whereDate('data_entrada', '>=', $de);
            }

            if ($ate = $this->normalizePeriodDate($this->periodoAteApplied)) {
                $query->whereDate('data_entrada', '<=', $ate);
            }
        } elseif ($this->isDateSearchColumn()) {
            $this->applyLocalSearchByDateRange($query);
        } elseif (filled($this->localSearch)) {
            $this->applyLocalSearch($query, $this->localSearch);
        }

        return $query;
    }

    protected function isDateSearchColumn(): bool
    {
        return $this->searchColumn === 'data_emissao';
    }

    protected function isPeriodoEntradaFilter(): bool
    {
        return $this->searchColumn === 'periodo_entrada';
    }

    protected function applyLocalSearchByDateRange(Builder $query): void
    {
        $de = $this->normalizePeriodDate($this->localSearchDe);
        $ate = $this->normalizePeriodDate($this->localSearchAte);

        if ($de === null && $ate === null) {
            return;
        }

        $column = 'data_emissao';

        if ($de !== null) {
            $query->whereDate($column, '>=', $de);
        }

        if ($ate !== null) {
            $query->whereDate($column, '<=', $ate);
        }
    }

    protected function normalizePeriodDate(?string $value): ?string
    {
        $value = trim((string) ($value ?? ''));

        if ($value === '') {
            return null;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            return $this->isValidPeriodIsoDate($value) ? $value : null;
        }

        // dd/mm/yyyy (não usar Carbon::parse — interpreta m/d/Y estilo US)
        if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})$/', $value, $matches) === 1) {
            $iso = sprintf('%s-%s-%s', $matches[3], $matches[2], $matches[1]);

            return $this->isValidPeriodIsoDate($iso) ? $iso : null;
        }

        // ddmmyyyy (máscara sem barras / valor digitado)
        if (preg_match('/^(\d{2})(\d{2})(\d{4})$/', $value, $matches) === 1) {
            $iso = sprintf('%s-%s-%s', $matches[3], $matches[2], $matches[1]);

            return $this->isValidPeriodIsoDate($iso) ? $iso : null;
        }

        return null;
    }

    protected function isValidPeriodIsoDate(string $iso): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $iso, $matches) !== 1) {
            return false;
        }

        return checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1]);
    }

    /**
     * @return array<int, string>
     */
    protected function localSearchColumns(): array
    {
        return ['data_entrada', 'data_emissao', 'numero', 'chave', 'cnpj', 'nome', 'nsu', 'total'];
    }

    protected function applyLocalSearch(Builder $query, string $term): void
    {
        $term = mb_strtoupper(trim($term), 'UTF-8');

        if ($term === '') {
            return;
        }

        $column = in_array($this->searchColumn, $this->localSearchColumns(), true)
            ? $this->searchColumn
            : 'nome';

        $like = '%' . $term . '%';

        match ($column) {
            'numero', 'nome', 'nsu' => $query->where($column, 'like', $like),
            'chave', 'cnpj' => $query->where($column, 'like', '%' . preg_replace('/\D/', '', $term) . '%'),
            'total' => $this->applyLocalSearchByTotal($query, $term),
            default => null,
        };
    }

    protected function applyLocalSearchByTotal(Builder $query, string $term): void
    {
        $normalized = str_replace(['R$', ' '], '', $term);

        if (str_contains($normalized, ',')) {
            $normalized = str_replace('.', '', $normalized);
            $normalized = str_replace(',', '.', $normalized);
        }

        if (is_numeric($normalized)) {
            if ($this->databaseDriver($query) === 'sqlite') {
                $query->whereRaw('CAST(total AS TEXT) LIKE ?', ['%' . $normalized . '%']);

                return;
            }

            $query->where('total', 'like', '%' . $normalized . '%');

            return;
        }

        if ($this->databaseDriver($query) === 'sqlite') {
            $query->whereRaw("REPLACE(printf('%.2f', total), '.', ',') LIKE ?", ['%' . $term . '%']);

            return;
        }

        $query->whereRaw("REPLACE(FORMAT(total, 2), '.', ',') LIKE ?", ['%' . $term . '%']);
    }

    protected function databaseDriver(Builder $query): string
    {
        return $query->getConnection()->getDriverName();
    }

    public function setStatusFilter(string $status): void
    {
        $this->statusFilter = $this->normalizeStatusFilter($status);
        $this->clearListSelection();
        $this->resetTable();
        $this->sincronizarAbaStatus();
    }

    /**
     * Quando o filtro vem de fora do clique (URL, servidor), valida e volta à 1ª página.
     */
    public function updatedStatusFilter(): void
    {
        $this->statusFilter = $this->normalizeStatusFilter($this->statusFilter);
        $this->clearListSelection();
        $this->resetTable();
        $this->sincronizarAbaStatus();
    }

    /**
     * As abas ficam fora do morph (wire:ignore); o servidor avisa qual é a aba real.
     */
    protected function sincronizarAbaStatus(): void
    {
        $this->dispatch('erp-nf-forn-status', status: $this->statusFilter);
    }

    public function updatedLocalSearch(): void
    {
        $this->clearListSelection();
        $this->resetPage();
    }

    public function updatedTableRecordsPerPage(): void
    {
        $this->clearListSelection();

        parent::updatedTableRecordsPerPage();
    }

    public function gotoPage($page, $pageName = 'page'): void
    {
        $this->clearListSelection();

        parent::gotoPage($page, $pageName);
    }

    public function nextPage($pageName = 'page'): void
    {
        $this->clearListSelection();

        parent::nextPage($pageName);
    }

    public function previousPage($pageName = 'page'): void
    {
        $this->clearListSelection();

        parent::previousPage($pageName);
    }

    protected function normalizeStatusFilter(string $status): string
    {
        if ($status === 'todas') {
            return 'todas';
        }

        return in_array($status, NotaFornecedor::statusKeys(), true)
            ? $status
            : 'todas';
    }

    public function search(): void
    {
        $this->resetTable();
    }

    public function applyFilter(): void
    {
        if ($this->isPeriodoEntradaFilter()) {
            $this->applyPeriodFilter();

            return;
        }

        if ($this->isDateSearchColumn()) {
            $this->localSearchDe = $this->normalizePeriodDate($this->localSearchDe) ?? '';
            $this->localSearchAte = $this->normalizePeriodDate($this->localSearchAte) ?? '';

            if (
                filled($this->localSearchDe)
                && filled($this->localSearchAte)
                && $this->localSearchDe > $this->localSearchAte
            ) {
                [$this->localSearchDe, $this->localSearchAte] = [$this->localSearchAte, $this->localSearchDe];
            }
        }

        $this->clearListSelection();
        $this->resetPage();
        $this->resetTable();
    }

    public function applyPeriodFilter(): void
    {
        $this->periodoDe = $this->normalizePeriodDate($this->periodoDe) ?? '';
        $this->periodoAte = $this->normalizePeriodDate($this->periodoAte) ?? '';

        $this->periodoDeApplied = $this->periodoDe;
        $this->periodoAteApplied = $this->periodoAte;

        if (
            filled($this->periodoDeApplied)
            && filled($this->periodoAteApplied)
            && $this->periodoDeApplied > $this->periodoAteApplied
        ) {
            [$this->periodoDeApplied, $this->periodoAteApplied] = [$this->periodoAteApplied, $this->periodoDeApplied];
            $this->periodoDe = $this->periodoDeApplied;
            $this->periodoAte = $this->periodoAteApplied;
        }

        $this->clearListSelection();
        $this->resetPage();
        $this->resetTable();

        $this->dispatch(
            'erp-hydrate-nf-forn-dates',
            de: $this->periodoDe,
            ate: $this->periodoAte,
            deEmissao: $this->localSearchDe,
            ateEmissao: $this->localSearchAte,
        );
    }

    public function updatedSearchColumn(): void
    {
        $this->searchColumn = $this->normalizeSearchColumn($this->searchColumn);
        $this->localSearch = '';
        $this->localSearchDe = '';
        $this->localSearchAte = '';
        $this->clearListSelection();
        $this->resetPage();
        $this->resetTable();

        if ($this->isPeriodoEntradaFilter()) {
            $this->dispatch(
                'erp-hydrate-nf-forn-dates',
                de: $this->periodoDe,
                ate: $this->periodoAte,
                deEmissao: '',
                ateEmissao: '',
            );
        }
    }

    public function openNotaFornecedorVisualizar(int $notaId): void
    {
        // Só a nota efetivamente marcada na flag; a chave vem da seleção (sem ler o XML).
        $info = $this->selecaoAtual();

        if ($info === null || (int) $info['id'] !== $notaId) {
            Notification::make()->title('Marque a nota (flag) para visualizar o DANFE.')->warning()->send();

            return;
        }

        $nota = $this->findNotaLeveNoEscopo($notaId);

        if (! $nota) {
            $this->clearListSelection();
            Notification::make()->title('Nota não encontrada.')->danger()->send();

            return;
        }

        if (blank($nota->chave)) {
            Notification::make()
                ->title('Nota sem chave de acesso para gerar o DANFE.')
                ->warning()
                ->send();

            return;
        }

        // DANFE só com dados locais (XML completo ou resumo DF-e) — sem SEFAZ.
        $this->notaFornecedorDanfeId = (int) $nota->id;
        $this->notaFornecedorDanfeModalOpen = true;
    }

    public function closeNotaFornecedorDanfe(): void
    {
        $this->notaFornecedorDanfeModalOpen = false;
        $this->notaFornecedorDanfeId = null;
    }

    public function printNotaFornecedorDanfe(): void
    {
        if (! $this->notaFornecedorDanfeId) {
            return;
        }

        $url = route('erp.reports.nota-fornecedor-danfe', [
            'nota' => $this->notaFornecedorDanfeId,
            'auto' => 1,
        ]);

        $this->js('window.ErpNfFornPrint?.openDanfe(' . Js::from($url) . ')');
    }

    public function downloadNotaFornecedorDanfePdf(): void
    {
        if (! $this->notaFornecedorDanfeId) {
            return;
        }

        $url = route('erp.reports.nota-fornecedor-danfe', [
            'nota' => $this->notaFornecedorDanfeId,
            'pdf' => 1,
        ]);

        $this->js('window.open(' . Js::from($url) . ', "_blank")');
    }

    public function openNotaFornecedorVisualizarSelecionada(): void
    {
        $id = $this->idNotaMarcadaOuNotifica('visualizar');

        if (! $id) {
            return;
        }

        $this->openNotaFornecedorVisualizar($id);
    }

    public function confirmarNota(): void
    {
        if ($this->bloquearAcaoNaAbaAceitas('Confirmar')) {
            return;
        }

        $id = $this->idNotaMarcadaOuNotifica('confirmar');

        if (! $id) {
            return;
        }

        $nota = $this->findNotaNoEscopo($id);

        if (! $nota) {
            Notification::make()->title('Nota não encontrada.')->danger()->send();

            return;
        }

        if ($nota->status !== NotaFornecedor::STATUS_PENDENTE) {
            Notification::make()
                ->title('Somente notas pendentes podem ser confirmadas.')
                ->warning()
                ->send();

            return;
        }

        // NF-e cancelada (resumo/XML já recebido): não envia Ciência nem confirma.
        if ($this->bloquearConfirmacaoNfeCancelada($nota)) {
            return;
        }

        $empresa = $this->resolveEmpresaAtiva();

        if (! $empresa) {
            Notification::make()
                ->title('Empresa não encontrada para Ciência da Operação.')
                ->danger()
                ->send();

            return;
        }

        $xmlLiberado = false;

        try {
            if (function_exists('set_time_limit')) {
                @set_time_limit(120);
            }

            $nota = (new NotaFornecedorXmlDownloadService())->ensureProcNfe($nota, $empresa);
            $xmlLiberado = true;
        } catch (FiscalEngineException $exception) {
            $mensagem = mb_strtolower($exception->getMessage(), 'UTF-8');
            $prazoExpirado = $exception->sefazCodigo === '596' || str_contains($mensagem, 'prazo de 10 dias');
            $cienciaSemXml = str_contains($mensagem, 'ainda não liberou o xml');

            if ($prazoExpirado || $cienciaSemXml) {
                $this->showNfFornFiscalOverlay(
                    $prazoExpirado
                        ? 'XML completo indisponível (prazo de 10 dias)'
                        : 'XML completo ainda não liberado',
                    $exception->getMessage()
                    ."\n\nA nota será marcada como aceita. Para ler os itens, solicite o XML (procNFe) ao fornecedor.",
                    $exception->sefazCodigo,
                    'Ciência da Operação',
                    'warning',
                );
            } elseif (
                DistribuicaoDfeMensagens::isBloqueioLocalException($exception)
                || $exception->sefazCodigo === DistribuicaoDfeMensagens::CSTAT_CONSUMO_INDEVIDO
            ) {
                // Consulta à Distribuição DF-e recusada (espera de 1 hora, 656, limite ou consulta em andamento).
                $falha = $this->overlayFalhaDistribuicao($exception, 'Falha na Ciência da Operação');

                $this->showNfFornFiscalOverlay($falha['titulo'], $falha['mensagem'], $falha['codigo'], 'Distribuição DF-e');

                return;
            } else {
                $this->showNfFornFiscalOverlay(
                    'Falha na Ciência da Operação',
                    $exception->getMessage(),
                    $exception->sefazCodigo,
                    'Ciência da Operação',
                );

                return;
            }
        } catch (\Throwable $exception) {
            $this->showNfFornFiscalOverlay(
                'Falha na Ciência da Operação',
                $exception->getMessage(),
                null,
                'Ciência da Operação',
            );

            return;
        }

        // O XML baixado pode revelar cancelamento: não confirma.
        if ($this->bloquearConfirmacaoNfeCancelada($nota->fresh() ?? $nota)) {
            return;
        }

        // Só confirma se a nota continua pendente (outro terminal pode ter mudado a situação durante a consulta).
        $confirmou = NotaFornecedor::query()
            ->whereKey($nota->getKey())
            ->where('status', NotaFornecedor::STATUS_PENDENTE)
            ->update(['status' => NotaFornecedor::STATUS_ACEITA, 'updated_at' => now()]);

        if ($confirmou === 0) {
            Notification::make()
                ->title('A situação da nota mudou')
                ->body('Outro usuário alterou esta nota durante a confirmação. A lista foi atualizada.')
                ->warning()
                ->send();

            $this->clearListSelection();
            $this->resetTable();

            return;
        }

        // A nota sai da aba Pendentes; em Todas ela continua na grade, já marcada.
        if ($this->statusFilter === NotaFornecedor::STATUS_PENDENTE) {
            $this->statusFilter = 'todas';
            $this->resetPage();
            $this->sincronizarAbaStatus();
        }

        // A nota segue marcada, agora como aceita: o F4 passa a ser Ler XML.
        $this->carregarSelecaoInfo((int) $id);

        if ($xmlLiberado) {
            Notification::make()
                ->title('Nota confirmada')
                ->body('Ciência da Operação enviada. XML liberado — use F4 | Ler XML.')
                ->success()
                ->send();
        }

        $this->resetTable();
    }

    public function openConsultaChaveModal(): void
    {
        if ($this->bloquearAcaoNaAbaAceitas('Consulta Chave')) {
            return;
        }

        $this->consultaChaveInput = preg_replace('/\D/', '', $this->selectedChave) ?? '';
        $this->consultaChaveModalOpen = true;
        $this->dispatch('erp-nf-forn-focus-consulta-chave');
    }

    public function closeConsultaChaveModal(): void
    {
        $this->consultaChaveModalOpen = false;
    }

    /**
     * Falha da Distribuição DF-e para o overlay. Espera de 1 hora, bloqueio 656, limite pontual e
     * consulta em andamento têm título próprio e mostram quando a próxima consulta fica disponível.
     *
     * @return array{titulo: string, mensagem: string, codigo: ?string}
     */
    protected function overlayFalhaDistribuicao(FiscalEngineException $exception, string $tituloPadrao): array
    {
        $codigo = $exception->sefazCodigo;

        if (DistribuicaoDfeMensagens::isBloqueioLocalException($exception) || $codigo === DistribuicaoDfeMensagens::CSTAT_CONSUMO_INDEVIDO) {
            $real656 = in_array($codigo, [
                DistribuicaoDfeMensagens::CSTAT_CONSUMO_INDEVIDO,
                DistribuicaoDfeMensagens::CODIGO_BLOQUEIO_656,
            ], true);

            return [
                'titulo' => 'Consulta temporariamente indisponível',
                'mensagem' => $exception->getMessage(),
                'codigo' => $real656 ? DistribuicaoDfeMensagens::CSTAT_CONSUMO_INDEVIDO : null,
            ];
        }

        $overlay = DistribuicaoDfeMensagens::mensagemOverlay($exception);

        return ['titulo' => $tituloPadrao, 'mensagem' => $overlay['mensagem'], 'codigo' => $overlay['codigo']];
    }

    public function confirmarConsultaChave(): void
    {
        $empresa = $this->resolveEmpresaAtiva();

        if (! $empresa) {
            Notification::make()
                ->title('Empresa não encontrada para consulta na SEFAZ.')
                ->warning()
                ->send();

            return;
        }

        $chave = preg_replace('/\D/', '', $this->consultaChaveInput) ?? '';

        if (strlen($chave) !== 44) {
            Notification::make()
                ->title('Chave inválida')
                ->body('Informe a chave de acesso da NF-e com 44 dígitos.')
                ->warning()
                ->send();

            return;
        }

        try {
            $resultado = (new NotaFornecedorConsultaChaveService())->consultar($empresa, $chave);
        } catch (FiscalEngineException $exception) {
            $falha = $this->overlayFalhaDistribuicao($exception, 'Falha na consulta por chave');

            $this->showNfFornFiscalOverlay($falha['titulo'], $falha['mensagem'], $falha['codigo'], 'Distribuição DF-e');

            return;
        }

        $this->closeConsultaChaveModal();
        $this->clearListSelection();
        $this->resetTable();

        $titulo = $resultado['criada'] ? 'Nota importada' : 'Nota atualizada';

        Notification::make()
            ->title($titulo)
            ->body(
                sprintf(
                    '%s Nº %s — %s',
                    $resultado['mensagem'],
                    $resultado['nota']->numero,
                    $resultado['nota']->nome,
                ),
            )
            ->success()
            ->send();
    }

    public function consultarLote(): void
    {
        if ($this->bloquearAcaoNaAbaAceitas('Consulta Lote')) {
            return;
        }

        $empresa = $this->resolveEmpresaAtiva();

        if (! $empresa) {
            $this->dispatch('erp-nf-forn-hide-consulta-progress');

            Notification::make()
                ->title('Empresa não encontrada para consulta na SEFAZ.')
                ->warning()
                ->send();

            return;
        }

        try {
            $resultado = (new DistribuicaoDfeService())->consultarLote($empresa);
        } catch (FiscalEngineException $exception) {
            $falha = $this->overlayFalhaDistribuicao($exception, 'Falha na consulta de lote');

            $this->showNfFornFiscalOverlay($falha['titulo'], $falha['mensagem'], $falha['codigo'], 'Distribuição DF-e');

            $this->dispatch('erp-nf-forn-hide-consulta-progress');

            return;
        }

        $this->dispatch('erp-nf-forn-hide-consulta-progress');

        $this->clearListSelection();
        $this->resetTable();

        $importadas = (int) $resultado['importadas'];
        $atualizadas = (int) $resultado['atualizadas'];
        $falhas = (array) ($resultado['falhas'] ?? []);

        if ($falhas !== []) {
            Notification::make()
                ->title('Alguns documentos não foram gravados')
                ->body(
                    'Separados para conferência: ' . implode(', ', array_slice($falhas, 0, 5))
                    . (count($falhas) > 5 ? ' e mais ' . (count($falhas) - 5) : '')
                    . '. Use a Consulta por Chave (F2) para recuperá-los.',
                )
                ->warning()
                ->persistent()
                ->send();
        }

        if ($importadas === 0 && $atualizadas === 0) {
            Notification::make()
                ->title('Consulta de lote concluída')
                ->body(trim($resultado['mensagem'] . ' Último NSU: ' . $resultado['ultimo_nsu'] . '. ' . ($resultado['proxima'] ?? '')))
                ->info()
                ->send();

            return;
        }

        Notification::make()
            ->title('Consulta de lote concluída.')
            ->body(
                trim(sprintf(
                    '%d nota(s) nova(s), %d já existente(s) atualizada(s) (mesma chave). NSU: %s. %s',
                    $importadas,
                    $atualizadas,
                    $resultado['ultimo_nsu'],
                    $resultado['proxima'] ?? '',
                )),
            )
            ->success()
            ->send();
    }

    public function desconhecerNota(): void
    {
        if ($this->bloquearAcaoNaAbaAceitas('Desconhecer')) {
            return;
        }

        $id = $this->idNotaMarcadaOuNotifica('desconhecer');

        if (! $id) {
            return;
        }

        $nota = $this->findNotaNoEscopo($id);

        if (! $nota) {
            Notification::make()->title('Nota não encontrada.')->danger()->send();

            return;
        }

        if ($nota->status !== NotaFornecedor::STATUS_PENDENTE) {
            Notification::make()
                ->title('Somente notas pendentes podem ser desconhecidas.')
                ->warning()
                ->send();

            return;
        }

        $alterou = NotaFornecedor::query()
            ->whereKey($nota->getKey())
            ->where('status', NotaFornecedor::STATUS_PENDENTE)
            ->update(['status' => NotaFornecedor::STATUS_DESCONHECIDA, 'updated_at' => now()]);

        if ($alterou === 0) {
            Notification::make()
                ->title('A situação da nota mudou')
                ->body('Outro usuário alterou esta nota. A lista foi atualizada.')
                ->warning()
                ->send();

            $this->clearListSelection();
            $this->resetTable();

            return;
        }

        $this->clearListSelection();

        Notification::make()->title('Nota marcada como desconhecida.')->success()->send();
        $this->resetTable();
    }

    #[Computed]
    public function empresaNome(): string
    {
        $empresaId = ErpContext::currentEmpresaId();

        $empresa = $empresaId
            ? Empresa::query()->whereKey($empresaId)->where('ativo', true)->first()
            : null;

        if (! $empresa) {
            return '—';
        }

        return $empresa->fantasia ?: ($empresa->nome ?: $empresa->razao_social);
    }

    #[Computed]
    public function filteredTotal(): float
    {
        return (float) $this->buildListQuery()->sum('total');
    }

    #[Computed]
    public function selectedChave(): string
    {
        // Vem da seleção validada na marcação da flag: sem varrer a grade nem consultar o banco.
        return (string) ($this->selecaoAtual()['chave'] ?? '');
    }

    /**
     * Mesmo recorte da grade, só com as colunas usadas pela seleção (sem o XML).
     */
    protected function findNotaLeveNoEscopo(int $id): ?NotaFornecedor
    {
        $query = NotaFornecedor::query()
            ->select(['id', 'empresa_id', 'status', 'chave'])
            ->whereKey($id);
        $query->daEmpresa(ErpContext::currentEmpresaId());

        return $query->first();
    }

    /**
     * Mesmo recorte da grade: empresa atual ou nota legada sem empresa.
     */
    protected function findNotaNoEscopo(int $id): ?NotaFornecedor
    {
        $query = NotaFornecedor::query()->whereKey($id);
        $query->daEmpresa(ErpContext::currentEmpresaId());

        return $query->first();
    }

    protected function findNotaFornecedorParaLeitura(int $notaId): ?NotaFornecedor
    {
        return $this->findNotaNoEscopo($notaId);
    }

    protected function erpListSelectPrompt(string $action): string
    {
        return match ($action) {
            'confirmar' => 'uma nota (flag) pendente para confirmar',
            'desconhecer' => 'uma nota (flag) para desconhecer',
            'visualizar' => 'uma nota (flag) para visualizar o DANFE',
            'ler o XML' => 'uma nota (flag) para ler o XML',
            default => 'uma nota na lista (flag)',
        };
    }

    protected function resolveEmpresaAtiva(): ?Empresa
    {
        $empresaId = ErpContext::currentEmpresaId();

        return $empresaId
            ? Empresa::query()->whereKey($empresaId)->where('ativo', true)->first()
            : null;
    }

    public function closeNfFornFiscalOverlay(): void
    {
        $this->nfFornFiscalOverlayTitulo = null;
        $this->nfFornFiscalOverlayMensagem = null;
        $this->nfFornFiscalOverlayCodigo = null;
        $this->nfFornFiscalOverlayOrigem = null;
        $this->nfFornFiscalOverlayTone = 'error';
    }

    protected function showNfFornFiscalOverlay(
        string $titulo,
        string $mensagem,
        ?string $codigo = null,
        string $origem = 'Distribuição DF-e',
        string $tone = 'error',
    ): void {
        $this->nfFornFiscalOverlayTitulo = mb_strtoupper($titulo, 'UTF-8');
        $this->nfFornFiscalOverlayMensagem = trim($mensagem) !== '' ? trim($mensagem) : null;
        $this->nfFornFiscalOverlayCodigo = filled($codigo) ? $codigo : null;
        $this->nfFornFiscalOverlayOrigem = $origem;
        $this->nfFornFiscalOverlayTone = in_array($tone, ['error', 'warning', 'info'], true) ? $tone : 'error';
        $this->dispatch('erp-nf-forn-focus-fiscal-overlay');
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->gap(false)
            ->components([
                View::make('filament.components.erp.notas-fornecedores.screen'),
                EmbeddedTable::make()
                    ->columnSpanFull(),
                View::make('filament.components.erp.notas-fornecedores.footer-total'),
                View::make('filament.components.erp.notas-fornecedores.action-bar'),
                View::make('filament.components.erp.notas-fornecedores.fiscal-progress'),
                View::make('filament.components.erp.notas-fornecedores.ler-xml-progress'),
                View::make('filament.components.erp.notas-fornecedores.fiscal-overlay'),
                View::make('filament.components.erp.notas-fornecedores.consulta-chave-modal'),
                View::make('filament.components.erp.notas-fornecedores.danfe-modal'),
                View::make('filament.components.erp.notas-fornecedores.importar-xml-modal'),
                View::make('filament.components.erp.notas-fornecedores.product-overlay'),
            ]);
    }
}

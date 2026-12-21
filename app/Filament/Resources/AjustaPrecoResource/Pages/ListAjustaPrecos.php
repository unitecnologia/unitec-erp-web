<?php

namespace App\Filament\Resources\AjustaPrecoResource\Pages;

use App\Filament\Concerns\InteractsWithErpListPage;
use App\Filament\Resources\AjustaPrecoResource;
use App\Models\Empresa;
use App\Models\Grupo;
use App\Models\Marca;
use App\Models\Person;
use App\Models\Product;
use App\Models\ProductPriceHistory;
use App\Models\User;
use App\Support\Erp\BrDecimal;
use App\Support\Erp\ErpAccess;
use App\Support\Erp\ErpScreen;
use App\Support\Erp\Product\ProductPriceHistoryRecorder;
use App\Support\Erp\ProductEmpresaPrecoService;
use App\Support\Erp\ProductPriceCalculator;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;

class ListAjustaPrecos extends ListRecords
{
    use InteractsWithErpListPage;

    protected static string $resource = AjustaPrecoResource::class;

    protected static ?string $title = '';

    public const SELECTION_LIMIT = 500;

    /** @var list<string> */
    public array $selecionados = [];

    /** Gate da grade: só carrega produtos após F5 Consulta (tela abre limpa). */
    public bool $pesquisado = false;

    #[Url(as: 'desc')]
    public string $descricaoFilter = '';

    #[Url(as: 'desc_op')]
    public string $descricaoOp = 'contem';

    #[Url(as: 'barra')]
    public string $codigoBarrasFilter = '';

    #[Url(as: 'marca')]
    public string $marcaFilter = 'todos';

    #[Url(as: 'grupo')]
    public string $grupoFilter = 'todos';

    #[Url(as: 'forn')]
    public string $fornecedorFilter = 'todos';

    #[Url(as: 'ncm')]
    public string $ncmFilter = '';

    #[Url(as: 'status')]
    public string $statusFilter = 'ativo';

    public string $applyPrecoCompra = '';

    public string $applyPrecoCusto = '';

    public string $applyPctLucro = '';

    public string $applyPrecoVenda = '';

    public string $applyPrecoAtacado = '';

    public string $applyPrecoEspecial = '';

    public string $applyOrigem = '';

    public string $applyCsosn = '';

    public string $applyAliqIcms = '';

    public string $applyCst = '';

    /** @var list<array<string, mixed>> */
    public array $precosPainel = [];

    /** @var array<int, string> */
    public array $painelCampoAlterado = [];

    public bool $confirmacaoAberta = false;

    public string $confirmacaoTipo = '';

    public string $confirmacaoCampo = '';

    public string $confirmacaoValor = '';

    public string $confirmacaoTexto = '';

    public bool $confirmacaoZero = false;

    public ?int $confirmacaoPainelIndex = null;

    /** @var list<int> */
    public array $confirmacaoIds = [];

    public function mount(): void
    {
        parent::mount();

        ErpScreen::set('Ajuste de Preço em Lote');
    }

    protected static function erpListPageClass(): string
    {
        return 'erp-ajusta-precos-page';
    }

    protected function erpListEntityName(): string
    {
        return 'um produto';
    }

    protected function customErpListKeyboardConfig(): array
    {
        return [
            'searchInput' => '.erp-ajusta-precos__input--descricao',
            'create' => null,
            'edit' => null,
            'delete' => null,
            'refresh' => null,
            'extraKeys' => [
                'F5' => ['method' => 'pesquisar'],
                'F2' => ['method' => 'marcarOuInverterTodos'],
            ],
        ];
    }

    #[Computed]
    public function gruposOptions(): array
    {
        return Grupo::query()->where('ativo', true)->orderBy('nome')->pluck('nome', 'nome')->all();
    }

    #[Computed]
    public function marcasOptions(): array
    {
        return Marca::query()->where('ativo', true)->orderBy('nome')->pluck('nome', 'nome')->all();
    }

    #[Computed]
    public function fornecedoresOptions(): array
    {
        return Person::query()
            ->where('is_fornecedor', true)
            ->where('ativo', true)
            ->orderBy('nome_razao')
            ->limit(800)
            ->pluck('nome_razao', 'id')
            ->all();
    }

    public function table(Table $table): Table
    {
        return $this->applyErpListSelection(
            AjustaPrecoResource::table($table)
                ->recordUrl(null)
                ->recordAction(null)
                ->emptyStateHeading('Não há dados para mostrar')
                ->emptyStateDescription(
                    $this->pesquisado
                        ? 'Nenhum produto corresponde aos filtros.'
                        : 'Pressione F5 Consulta para carregar os produtos.'
                )
        );
    }

    protected function getTableQuery(): Builder
    {
        $empresaId = $this->empresaSessaoId();

        $query = parent::getTableQuery()->with([
            'ultFornecedor:id,nome_razao',
            'empresaPrecos' => function ($relation) use ($empresaId): void {
                if ($empresaId > 0) {
                    $relation->where('empresa_id', $empresaId);
                } else {
                    $relation->whereRaw('0 = 1');
                }
            },
        ]);

        if (! $this->pesquisado) {
            return $query->whereRaw('0 = 1');
        }

        if (filled($this->descricaoFilter)) {
            $term = mb_strtoupper(trim($this->descricaoFilter), 'UTF-8');

            match ($this->descricaoOp) {
                'igual' => $query->whereRaw('UPPER(descricao) = ?', [$term]),
                'inicia' => $query->whereRaw('UPPER(descricao) LIKE ?', [$term.'%']),
                default => $query->whereRaw('UPPER(descricao) LIKE ?', ['%'.$term.'%']),
            };
        }

        if (filled($this->codigoBarrasFilter)) {
            $barra = trim($this->codigoBarrasFilter);
            $query->where(function (Builder $q) use ($barra): void {
                $q->where('codigo_barras', 'like', '%'.$barra.'%')
                    ->orWhere('codigo_barras_caixa', 'like', '%'.$barra.'%')
                    ->orWhere('codigo', 'like', '%'.$barra.'%')
                    ->orWhere('referencia', 'like', '%'.$barra.'%');
            });
        }

        if ($this->marcaFilter !== 'todos') {
            $query->where('marca', $this->marcaFilter);
        }

        if ($this->grupoFilter !== 'todos') {
            $query->where('grupo', $this->grupoFilter);
        }

        if ($this->fornecedorFilter !== 'todos' && ctype_digit((string) $this->fornecedorFilter)) {
            $query->where('ult_fornecedor_id', (int) $this->fornecedorFilter);
        }

        if (filled($this->ncmFilter)) {
            $ncm = preg_replace('/\D+/', '', $this->ncmFilter) ?: trim($this->ncmFilter);
            $query->where('ncm', 'like', $ncm.'%');
        }

        match ($this->statusFilter) {
            'inativo' => $query->where('ativo', false),
            'todos' => null,
            default => $query->where('ativo', true),
        };

        return $query;
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->gap(false)
            ->components([
                View::make('filament.components.erp.ajusta-precos.titlebar'),
                View::make('filament.components.erp.ajusta-precos.screen'),
                EmbeddedTable::make()->columnSpanFull(),
                View::make('filament.components.erp.ajusta-precos.prices-panel'),
                View::make('filament.components.erp.ajusta-precos.action-bar'),
            ]);
    }

    public function handleAjustaPrecosEscape(): void
    {
        if ($this->confirmacaoAberta) {
            $this->cancelarConfirmacao();

            return;
        }

        $this->closeScreen();
    }

    public function highlightRecord(int|string $recordId): void
    {
        $this->highlightedRecordId = (int) $recordId;
        $this->carregarPrecosPainel((int) $recordId);
    }

    public function updatedDescricaoFilter(): void
    {
        $this->limparSelecaoPorMudancaDeConsulta();
    }

    public function updatedDescricaoOp(): void
    {
        $this->limparSelecaoPorMudancaDeConsulta();
    }

    public function updatedCodigoBarrasFilter(): void
    {
        $this->limparSelecaoPorMudancaDeConsulta();
    }

    public function updatedMarcaFilter(): void
    {
        $this->limparSelecaoPorMudancaDeConsulta();
    }

    public function updatedGrupoFilter(): void
    {
        $this->limparSelecaoPorMudancaDeConsulta();
    }

    public function updatedFornecedorFilter(): void
    {
        $this->limparSelecaoPorMudancaDeConsulta();
    }

    public function updatedNcmFilter(): void
    {
        $this->limparSelecaoPorMudancaDeConsulta();
    }

    public function updatedStatusFilter(): void
    {
        $this->limparSelecaoPorMudancaDeConsulta();
    }

    public function updatedPrecosPainel(mixed $value, ?string $key = null): void
    {
        if (! is_string($key) || ! preg_match('/^(\d+)\.(pct_lucro|preco_venda|pct_lucro_atacado|preco_atacado|pct_lucro_especial|preco_especial)$/', $key, $matches)) {
            return;
        }

        $this->painelCampoAlterado[(int) $matches[1]] = $matches[2];
    }

    public function pesquisar(): void
    {
        $this->pesquisado = true;
        $this->selecionados = [];
        $this->clearListSelection();
        $this->precosPainel = [];
        $this->painelCampoAlterado = [];
        $this->fecharConfirmacao();
        $this->resetTable();
    }

    public function limparFiltros(): void
    {
        $this->descricaoFilter = '';
        $this->descricaoOp = 'contem';
        $this->codigoBarrasFilter = '';
        $this->marcaFilter = 'todos';
        $this->grupoFilter = 'todos';
        $this->fornecedorFilter = 'todos';
        $this->ncmFilter = '';
        $this->statusFilter = 'ativo';
        $this->pesquisado = false;
        $this->selecionados = [];
        $this->clearListSelection();
        $this->precosPainel = [];
        $this->painelCampoAlterado = [];
        $this->resetApplyDefaults();
        $this->fecharConfirmacao();
        $this->resetTable();
    }

    protected function resetApplyDefaults(): void
    {
        $this->applyPrecoCompra = '';
        $this->applyPrecoCusto = '';
        $this->applyPctLucro = '';
        $this->applyPrecoVenda = '';
        $this->applyPrecoAtacado = '';
        $this->applyPrecoEspecial = '';
        $this->applyOrigem = '';
        $this->applyCsosn = '';
        $this->applyCst = '';
        $this->applyAliqIcms = '';
    }

    public function marcarOuInverterTodos(): void
    {
        if (! $this->pesquisado) {
            Notification::make()->title('Pressione F5 Consulta para carregar os produtos.')->warning()->send();

            return;
        }

        $query = $this->getTableQuery()->orderBy('codigo');
        $totalConsulta = (clone $query)->count();
        $ids = $query
            ->limit(self::SELECTION_LIMIT)
            ->pluck('id')
            ->map(fn ($id): string => (string) $id)
            ->all();

        if ($ids === []) {
            Notification::make()->title('Nenhum produto na consulta.')->warning()->send();

            return;
        }

        $selecionadosAtuais = array_values(array_intersect($this->selecionados, $ids));
        $invertidos = [];

        foreach ($ids as $id) {
            if (! in_array($id, $selecionadosAtuais, true)) {
                $invertidos[] = $id;
            }
        }

        $this->selecionados = $invertidos;

        $limiteAviso = $totalConsulta > self::SELECTION_LIMIT
            ? ' A consulta tem '.$totalConsulta.' produto(s); o F2 vale só para os '.self::SELECTION_LIMIT.' primeiros, ordenados por código.'
            : ' Limite de '.self::SELECTION_LIMIT.' produtos.';

        if ($invertidos === []) {
            Notification::make()
                ->title('Seleção invertida: nenhum produto marcado.')
                ->body(trim($limiteAviso))
                ->success()
                ->send();

            return;
        }

        Notification::make()
            ->title('Seleção invertida: '.count($invertidos).' produto(s) marcado(s).')
            ->body(trim($limiteAviso))
            ->success()
            ->send();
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

        if (! $this->produtoPertenceConsultaAtual($id)) {
            Notification::make()->title('Este produto não está na consulta atual.')->warning()->send();

            return;
        }

        if (count($this->selecionados) >= self::SELECTION_LIMIT) {
            Notification::make()
                ->title('Limite de '.self::SELECTION_LIMIT.' produtos selecionados.')
                ->warning()
                ->send();

            return;
        }

        $this->selecionados[] = $key;
    }

    public function aplicarCampoSelecionados(string $campo): void
    {
        if (! ErpAccess::currentCan('ajusta_preco.update')) {
            Notification::make()->title('Sem permissão para alterar preços.')->danger()->send();

            return;
        }

        $map = $this->applyFieldMap();

        if (! array_key_exists($campo, $map)) {
            Notification::make()->title('Campo inválido.')->warning()->send();

            return;
        }

        $raw = trim((string) $map[$campo]);
        $parsed = $this->parseCampoAplicacao($campo, $raw);

        if ($parsed === null) {
            return;
        }

        $ids = $this->idsSelecionadosNaConsultaAtual();

        if ($ids === []) {
            Notification::make()->title('Marque ao menos um produto da consulta atual (F2).')->warning()->send();

            return;
        }

        $empresaId = $this->empresaSessaoAutorizada();

        if ($empresaId === null) {
            return;
        }

        if ($this->campoPreco($campo) && ! $this->lotePrecosPodeGravar($ids, $campo, $parsed, $empresaId)) {
            return;
        }

        $this->confirmacaoAberta = true;
        $this->confirmacaoTipo = 'lote';
        $this->confirmacaoCampo = $campo;
        $this->confirmacaoValor = $raw;
        $this->confirmacaoIds = $ids;
        $this->confirmacaoPainelIndex = null;
        $this->confirmacaoZero = $this->valorEhZeroIntencional($campo, $parsed);
        $this->confirmacaoTexto = $this->montarTextoConfirmacaoLote($campo, $raw, count($ids), $parsed);
    }

    public function salvarPrecoPainel(int $index): void
    {
        if (! ErpAccess::currentCan('ajusta_preco.update')) {
            Notification::make()->title('Sem permissão para alterar preços.')->danger()->send();

            return;
        }

        $preparado = $this->prepararLinhaPainel($index);

        if ($preparado === null) {
            return;
        }

        $this->confirmacaoAberta = true;
        $this->confirmacaoTipo = 'painel';
        $this->confirmacaoCampo = 'painel';
        $this->confirmacaoValor = '';
        $this->confirmacaoIds = [(int) $preparado['product_id']];
        $this->confirmacaoPainelIndex = $index;
        $this->confirmacaoZero = $preparado['zero'];
        $this->confirmacaoTexto = $preparado['texto'];
    }

    public function confirmarGravacao(): void
    {
        if (! $this->confirmacaoAberta) {
            return;
        }

        if ($this->confirmacaoTipo === 'painel') {
            $index = $this->confirmacaoPainelIndex;
            $this->fecharConfirmacao();

            if ($index === null) {
                return;
            }

            $this->gravarPrecoPainel($index);

            return;
        }

        $campo = $this->confirmacaoCampo;
        $raw = $this->confirmacaoValor;
        $ids = $this->confirmacaoIds;
        $this->fecharConfirmacao();
        $this->gravarCampoSelecionados($campo, $raw, $ids);
    }

    public function cancelarConfirmacao(): void
    {
        $this->fecharConfirmacao();
    }

    protected function gravarCampoSelecionados(string $campo, string $raw, array $ids): void
    {
        if (! ErpAccess::currentCan('ajusta_preco.update')) {
            Notification::make()->title('Sem permissão para alterar preços.')->danger()->send();

            return;
        }

        $parsed = $this->parseCampoAplicacao($campo, $raw);

        if ($parsed === null) {
            return;
        }

        $idsAtuais = $this->idsSelecionadosNaConsultaAtual();
        $ids = array_values(array_intersect($ids, $idsAtuais));

        if ($ids === []) {
            Notification::make()->title('Marque ao menos um produto da consulta atual (F2).')->warning()->send();

            return;
        }

        $empresaId = $this->empresaSessaoAutorizada();

        if ($empresaId === null) {
            return;
        }

        if ($this->campoPreco($campo) && ! $this->lotePrecosPodeGravar($ids, $campo, $parsed, $empresaId)) {
            return;
        }

        $service = app(ProductEmpresaPrecoService::class);
        $history = new ProductPriceHistoryRecorder();
        $updated = 0;

        try {
            DB::transaction(function () use ($ids, $campo, $parsed, $empresaId, $service, $history, &$updated): void {
                Product::query()
                    ->whereIn('id', $ids)
                    ->orderBy('id')
                    ->chunkById(100, function ($products) use ($campo, $parsed, $empresaId, $service, $history, &$updated): void {
                        foreach ($products as $product) {
                            $this->aplicarValorNoProduto($product, $campo, $parsed, (int) $empresaId, $service, $history);
                            $updated++;
                        }
                    });
            });
        } catch (RuntimeException $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            return;
        }

        if ($this->highlightedRecordId) {
            $this->carregarPrecosPainel((int) $this->highlightedRecordId);
        }

        $this->resetTable();

        Notification::make()
            ->title("Aplicado em {$updated} produto(s).")
            ->success()
            ->send();
    }

    protected function gravarPrecoPainel(int $index): void
    {
        if (! ErpAccess::currentCan('ajusta_preco.update')) {
            Notification::make()->title('Sem permissão para alterar preços.')->danger()->send();

            return;
        }

        $preparado = $this->prepararLinhaPainel($index);

        if ($preparado === null) {
            return;
        }

        $product = $preparado['product'];
        $empresaId = $preparado['empresa_id'];
        $prices = $preparado['prices'];
        $fiscais = $preparado['fiscais'];
        $service = app(ProductEmpresaPrecoService::class);
        $history = new ProductPriceHistoryRecorder();

        $antesOverlay = $service->resolve($product, $empresaId);
        $antesCadastro = $this->precosCadastro($product);
        $syncCadastro = $this->deveSincronizarCadastro($empresaId);

        if ($this->precosOuCustoMudaram($syncCadastro ? $antesCadastro : $antesOverlay, $prices)
            && $this->zeroIncompativelComResolve($product, $prices, $syncCadastro)) {
            Notification::make()
                ->title('Não é possível gravar zero: o preço resolvido desta empresa continuaria diferente de zero.')
                ->danger()
                ->send();

            return;
        }

        try {
            DB::transaction(function () use ($product, $empresaId, $prices, $fiscais, $service, $history, $antesOverlay, $antesCadastro, $syncCadastro): void {
                $service->upsert($product, $empresaId, $prices);
                $product->unsetRelation('empresaPrecos');

                $product->fill($fiscais);

                if ($syncCadastro) {
                    $product->fill($prices);
                    $service->upsert($product, $empresaId, $prices);
                }

                $product->save();

                $this->registrarHistoricoPrecos(
                    $history,
                    $product,
                    $syncCadastro ? $antesCadastro : $antesOverlay,
                    $syncCadastro ? $this->precosCadastro($product) : $prices,
                );
            });
        } catch (RuntimeException $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            return;
        }

        unset($this->painelCampoAlterado[$index]);
        $this->carregarPrecosPainel((int) $product->id);
        $this->resetTable();

        Notification::make()->title('Preços salvos.')->success()->send();
    }

    protected function carregarPrecosPainel(int $productId): void
    {
        $product = Product::query()->find($productId);

        if (! $product) {
            $this->precosPainel = [];

            return;
        }

        $service = app(ProductEmpresaPrecoService::class);
        $empresas = $service->empresasParaPainelPrecos(auth()->user());
        $painel = [];

        foreach ($empresas as $empresa) {
            $empresaId = (int) $empresa->id;
            $prices = $service->resolve($product, $empresaId);

            $painel[] = $this->montarLinhaPainel(
                $product,
                $empresaId,
                (string) $empresa->nome,
                $empresa->codigo,
                $prices,
            );
        }

        if ($painel === []) {
            $currentEmpresaId = $this->empresaSessaoId();
            $empresa = $currentEmpresaId > 0
                ? Empresa::query()->find($currentEmpresaId, ['id', 'codigo', 'nome'])
                : null;

            $painel[] = $this->montarLinhaPainel(
                $product,
                $currentEmpresaId,
                $empresa?->nome ?: 'Empresa atual',
                $empresa?->codigo,
                $service->resolve($product, $currentEmpresaId > 0 ? $currentEmpresaId : null),
            );
        }

        $this->precosPainel = $painel;
        $this->painelCampoAlterado = [];
    }

    /**
     * @param  array<string, float>  $prices
     * @return array<string, mixed>
     */
    protected function montarLinhaPainel(
        Product $product,
        int $empresaId,
        string $empresaNome,
        mixed $empresaCodigo,
        array $prices,
    ): array {
        $custo = (float) ($prices['preco_custo'] ?? 0);
        $pctAtacado = $custo > 0
            ? round((((float) ($prices['preco_atacado'] ?? 0) * 100) / $custo) - 100, 2)
            : 0.0;
        $pctEspecial = $custo > 0
            ? round((((float) ($prices['preco_especial'] ?? 0) * 100) / $custo) - 100, 2)
            : 0.0;

        $pctLucro = number_format((float) ($prices['pct_lucro'] ?? 0), 2, '.', '');
        $precoVenda = number_format((float) ($prices['preco_venda'] ?? 0), 2, '.', '');
        $precoAtacado = number_format((float) ($prices['preco_atacado'] ?? 0), 2, '.', '');
        $precoEspecial = number_format((float) ($prices['preco_especial'] ?? 0), 2, '.', '');

        return [
            'product_id' => (int) $product->id,
            'empresa_id' => $empresaId,
            'empresa' => trim(($empresaCodigo ? $empresaCodigo.' — ' : '').$empresaNome),
            'pct_lucro' => $pctLucro,
            'preco_venda' => $precoVenda,
            'pct_lucro_atacado' => number_format($pctAtacado, 2, '.', ''),
            'preco_atacado' => $precoAtacado,
            'pct_lucro_especial' => number_format($pctEspecial, 2, '.', ''),
            'preco_especial' => $precoEspecial,
            'preco_compra' => number_format((float) ($prices['preco_compra'] ?? 0), 2, '.', ''),
            'pct_custos' => number_format((float) ($prices['pct_custos'] ?? 0), 2, '.', ''),
            'preco_custo' => number_format((float) ($prices['preco_custo'] ?? 0), 2, '.', ''),
            'origem' => (string) ($product->origem ?? ''),
            'csosn' => (string) ($product->csosn ?? ''),
            'cst_icms' => (string) ($product->cst_icms ?? ''),
            'aliq_icms' => number_format((float) ($product->aliq_icms ?? 0), 2, '.', ''),
            'orig_pct_lucro' => $pctLucro,
            'orig_preco_venda' => $precoVenda,
            'orig_pct_lucro_atacado' => number_format($pctAtacado, 2, '.', ''),
            'orig_preco_atacado' => $precoAtacado,
            'orig_pct_lucro_especial' => number_format($pctEspecial, 2, '.', ''),
            'orig_preco_especial' => $precoEspecial,
        ];
    }

    /**
     * @param  array{0: float|int|string, 1?: mixed}  $parsed
     */
    protected function aplicarValorNoProduto(
        Product $product,
        string $campo,
        mixed $parsed,
        int $empresaId,
        ProductEmpresaPrecoService $service,
        ProductPriceHistoryRecorder $history,
    ): void {
        if (! $this->campoPreco($campo)) {
            match ($campo) {
                'origem' => $product->origem = (int) $parsed,
                'csosn' => $product->csosn = (string) $parsed,
                'cst_icms' => $product->cst_icms = (string) $parsed,
                'aliq_icms' => $product->aliq_icms = (float) $parsed,
                default => null,
            };
            $product->save();

            return;
        }

        $antesCadastro = $this->precosCadastro($product);
        $antesOverlay = $service->resolve($product, $empresaId);
        $prices = $this->calcularPrecosAposCampo($product, $campo, $parsed, $empresaId, $service);

        $syncCadastro = $this->deveSincronizarCadastro($empresaId);

        if ($this->zeroIncompativelComResolve($product, $prices, $syncCadastro)) {
            throw new RuntimeException('Não é possível gravar zero: o preço resolvido desta empresa continuaria diferente de zero.');
        }

        if ($syncCadastro) {
            $product->fill($prices);
        }

        $product->save();

        if ($empresaId > 0) {
            $service->upsert($product, $empresaId, $prices);
            $product->unsetRelation('empresaPrecos');
        }

        $this->registrarHistoricoPrecos(
            $history,
            $product,
            $syncCadastro ? $antesCadastro : $antesOverlay,
            $syncCadastro ? $this->precosCadastro($product->fresh() ?? $product) : $prices,
        );
    }

    /**
     * @return array<string, string>
     */
    protected function applyFieldMap(): array
    {
        return [
            'preco_compra' => $this->applyPrecoCompra,
            'preco_custo' => $this->applyPrecoCusto,
            'pct_lucro' => $this->applyPctLucro,
            'preco_venda' => $this->applyPrecoVenda,
            'preco_atacado' => $this->applyPrecoAtacado,
            'preco_especial' => $this->applyPrecoEspecial,
            'origem' => $this->applyOrigem,
            'csosn' => $this->applyCsosn,
            'aliq_icms' => $this->applyAliqIcms,
            'cst_icms' => $this->applyCst,
        ];
    }

    protected function parseCampoAplicacao(string $campo, string $raw): mixed
    {
        if ($raw === '') {
            Notification::make()->title('Informe um valor antes de aplicar.')->warning()->send();

            return null;
        }

        if (in_array($campo, ['preco_compra', 'preco_custo', 'pct_lucro', 'preco_venda', 'preco_atacado', 'preco_especial', 'aliq_icms'], true)) {
            $parsed = BrDecimal::tryParse($raw, 2);

            if ($parsed === null) {
                Notification::make()->title('Valor inválido. Informe um número.')->warning()->send();

                return null;
            }

            if ($parsed < 0) {
                Notification::make()->title('O valor não pode ser negativo.')->warning()->send();

                return null;
            }

            return $parsed;
        }

        if ($campo === 'origem') {
            if (! preg_match('/^\d$/', $raw)) {
                Notification::make()->title('Origem inválida. Informe um dígito de 0 a 9.')->warning()->send();

                return null;
            }

            return (int) $raw;
        }

        if (in_array($campo, ['csosn', 'cst_icms'], true)) {
            if (! preg_match('/^\d{1,3}$/', $raw)) {
                Notification::make()->title('Código fiscal inválido. Informe até 3 dígitos.')->warning()->send();

                return null;
            }

            return str_pad($raw, 3, '0', STR_PAD_LEFT);
        }

        Notification::make()->title('Campo inválido.')->warning()->send();

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function prepararLinhaPainel(int $index): ?array
    {
        $row = $this->precosPainel[$index] ?? null;

        if (! is_array($row) || empty($row['product_id'])) {
            Notification::make()->title('Selecione um produto na grade.')->warning()->send();

            return null;
        }

        $productId = (int) $row['product_id'];

        if ((int) ($this->highlightedRecordId ?? 0) !== $productId) {
            Notification::make()->title('A linha não corresponde ao produto selecionado.')->danger()->send();

            return null;
        }

        $empresaId = (int) ($row['empresa_id'] ?? 0);

        if (! $this->empresaAutorizada($empresaId)) {
            Notification::make()->title('Empresa não autorizada para este usuário.')->danger()->send();

            return null;
        }

        $product = Product::query()->find($productId);

        if (! $product) {
            Notification::make()->title('Produto não encontrado.')->danger()->send();

            return null;
        }

        $base = app(ProductEmpresaPrecoService::class)->resolve($product, $empresaId);
        $pctLucro = $this->parsePainelDecimal($row['pct_lucro'] ?? null, '% lucro varejo', true);
        $precoVenda = $this->parsePainelDecimal($row['preco_venda'] ?? null, 'preço varejo');
        $pctAtacado = $this->parsePainelDecimal($row['pct_lucro_atacado'] ?? null, '% lucro atacado', true);
        $precoAtacado = $this->parsePainelDecimal($row['preco_atacado'] ?? null, 'preço atacado');
        $pctEspecial = $this->parsePainelDecimal($row['pct_lucro_especial'] ?? null, '% lucro especial', true);
        $precoEspecial = $this->parsePainelDecimal($row['preco_especial'] ?? null, 'preço especial');
        $aliqIcms = $this->parsePainelDecimal($row['aliq_icms'] ?? null, '% ICMS');

        if ($pctLucro === null || $precoVenda === null || $pctAtacado === null || $precoAtacado === null || $pctEspecial === null || $precoEspecial === null || $aliqIcms === null) {
            return null;
        }

        $origemRaw = trim((string) ($row['origem'] ?? ''));
        $csosnRaw = trim((string) ($row['csosn'] ?? ''));
        $cstRaw = trim((string) ($row['cst_icms'] ?? ''));

        if ($origemRaw === '' || ! preg_match('/^\d$/', $origemRaw)) {
            Notification::make()->title('Origem inválida. Informe um dígito de 0 a 9.')->warning()->send();

            return null;
        }

        if ($csosnRaw === '' || ! preg_match('/^\d{1,3}$/', $csosnRaw) || $cstRaw === '' || ! preg_match('/^\d{1,3}$/', $cstRaw)) {
            Notification::make()->title('CSOSN/CST inválido. Informe até 3 dígitos.')->warning()->send();

            return null;
        }

        $campoAlterado = $this->painelCampoAlterado[$index] ?? $this->detectarCampoPainelAlterado($row);
        $prices = $base;
        $custo = (float) ($base['preco_custo'] ?? 0);

        if ($campoAlterado === 'pct_lucro') {
            $prices = ProductPriceCalculator::recalculateFromMargem([
                ...$prices,
                'pct_lucro' => $pctLucro,
            ]);
        } elseif ($campoAlterado === 'preco_venda' || $this->decimalMudou($row['preco_venda'] ?? null, $row['orig_preco_venda'] ?? null)) {
            $prices = ProductPriceCalculator::recalculateFromVenda([
                ...$prices,
                'preco_venda' => $precoVenda,
            ]);
        } else {
            $prices['pct_lucro'] = $pctLucro;
            $prices['preco_venda'] = $precoVenda;
        }

        if ($campoAlterado === 'pct_lucro_atacado') {
            $prices['preco_atacado'] = round($custo + ($custo * $pctAtacado / 100), 2);
        } else {
            $prices['preco_atacado'] = $precoAtacado;
        }

        if ($campoAlterado === 'pct_lucro_especial') {
            $prices['preco_especial'] = round($custo + ($custo * $pctEspecial / 100), 2);
        } else {
            $prices['preco_especial'] = $precoEspecial;
        }

        foreach (ProductEmpresaPrecoService::FIELDS as $field) {
            $prices[$field] = round((float) ($prices[$field] ?? 0), 2);
        }

        $zero = ((float) $prices['preco_venda'] == 0.0 && $this->decimalMudou($row['preco_venda'] ?? null, $row['orig_preco_venda'] ?? null))
            || ((float) $prices['preco_atacado'] == 0.0 && ($campoAlterado === 'preco_atacado' || $campoAlterado === 'pct_lucro_atacado'))
            || ((float) $prices['preco_especial'] == 0.0 && ($campoAlterado === 'preco_especial' || $campoAlterado === 'pct_lucro_especial'))
            || ((float) $prices['pct_lucro'] == 0.0 && $campoAlterado === 'pct_lucro');
        $empresaNome = (string) ($row['empresa'] ?? ('Empresa '.$empresaId));
        $texto = 'Salvar preços de '.$product->descricao.' na empresa '.$empresaNome.'.';
        $texto .= ' Varejo '.number_format((float) $prices['preco_venda'], 2, ',', '.');
        $texto .= ', margem '.number_format((float) $prices['pct_lucro'], 2, ',', '.').'%';
        $texto .= ', atacado '.number_format((float) $prices['preco_atacado'], 2, ',', '.');
        $texto .= ', especial '.number_format((float) $prices['preco_especial'], 2, ',', '.').'.';

        if ($campoAlterado === 'pct_lucro') {
            $texto .= ' A margem informada recalcula o preço de varejo.';
        } elseif ($campoAlterado === 'preco_venda') {
            $texto .= ' O preço de varejo recalcula a margem.';
        } elseif ($campoAlterado === 'pct_lucro_atacado') {
            $texto .= ' A margem de atacado recalcula o preço de atacado a partir do custo.';
        } elseif ($campoAlterado === 'pct_lucro_especial') {
            $texto .= ' A margem especial recalcula o preço especial a partir do custo.';
        }

        if ($this->deveSincronizarCadastro($empresaId)) {
            $texto .= ' Os mesmos preços serão gravados no cadastro e no PDV desta empresa.';
        } else {
            $texto .= ' Somente os preços desta empresa serão alterados; cadastro e demais empresas permanecem.';
        }

        $texto .= ' Origem, CSOSN, CST e ICMS são dados globais do produto.';

        if ($zero) {
            $texto .= ' Atenção: há valor zero nesta gravação.';
        }

        $syncCadastro = $this->deveSincronizarCadastro($empresaId);

        if ($this->zeroIncompativelComResolve($product, $prices, $syncCadastro)) {
            Notification::make()
                ->title('Não é possível gravar zero: o preço resolvido desta empresa continuaria diferente de zero.')
                ->danger()
                ->send();

            return null;
        }

        return [
            'product' => $product,
            'product_id' => $productId,
            'empresa_id' => $empresaId,
            'prices' => $prices,
            'fiscais' => [
                'origem' => (int) $origemRaw,
                'csosn' => str_pad($csosnRaw, 3, '0', STR_PAD_LEFT),
                'cst_icms' => str_pad($cstRaw, 3, '0', STR_PAD_LEFT),
                'aliq_icms' => $aliqIcms,
            ],
            'zero' => $zero,
            'texto' => $texto,
        ];
    }

    protected function parsePainelDecimal(mixed $raw, string $label, bool $allowNegative = false): ?float
    {
        if ($raw === null || trim((string) $raw) === '') {
            Notification::make()->title('Informe '.$label.'.')->warning()->send();

            return null;
        }

        $parsed = BrDecimal::tryParse($raw, 2);

        if ($parsed === null) {
            Notification::make()->title(ucfirst($label).' inválido.')->warning()->send();

            return null;
        }

        if (! $allowNegative && $parsed < 0) {
            Notification::make()->title(ucfirst($label).' não pode ser negativo.')->warning()->send();

            return null;
        }

        return $parsed;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    protected function detectarCampoPainelAlterado(array $row): ?string
    {
        foreach (['pct_lucro', 'preco_venda', 'pct_lucro_atacado', 'preco_atacado', 'pct_lucro_especial', 'preco_especial'] as $campo) {
            if ($this->decimalMudou($row[$campo] ?? null, $row['orig_'.$campo] ?? null)) {
                return $campo;
            }
        }

        return null;
    }

    protected function decimalMudou(mixed $atual, mixed $original): bool
    {
        $a = BrDecimal::tryParse($atual, 2);
        $b = BrDecimal::tryParse($original, 2);

        if ($a === null || $b === null) {
            return trim((string) $atual) !== trim((string) $original);
        }

        return $a !== $b;
    }

    protected function montarTextoConfirmacaoLote(string $campo, string $raw, int $qtd, mixed $parsed): string
    {
        $labels = [
            'preco_compra' => 'Pr. Fornecedor',
            'preco_custo' => 'Custo',
            'pct_lucro' => '% Margem Var.',
            'preco_venda' => 'Preço Varejo',
            'preco_atacado' => 'Preço Atacado',
            'preco_especial' => 'Preço Especial',
            'origem' => 'Origem',
            'csosn' => 'CSOSN',
            'cst_icms' => 'CST',
            'aliq_icms' => '% ICMS',
        ];

        $texto = 'Aplicar '.$labels[$campo].' = '.$raw.' em '.$qtd.' produto(s) selecionado(s).';

        $texto .= match ($campo) {
            'preco_compra' => ' Recalcula custo e preço de varejo; atacado e especial permanecem.',
            'preco_custo' => ' Recalcula % de custos e preço de varejo; atacado e especial permanecem.',
            'pct_lucro' => ' Recalcula o preço de varejo a partir do custo.',
            'preco_venda' => ' Recalcula a margem de varejo a partir do custo.',
            'preco_atacado', 'preco_especial' => ' Altera somente este preço.',
            default => ' Altera somente este campo.',
        };

        if ($this->campoPreco($campo)) {
            $texto .= $this->deveSincronizarCadastro($this->empresaSessaoId())
                ? ' A gravação vale para a empresa atual, no cadastro, na grade e no PDV.'
                : ' A gravação vale só para a empresa atual, na grade e no PDV; o cadastro e as demais empresas permanecem.';
        } else {
            $texto .= ' Este campo fiscal é global e vale para todas as empresas.';
        }

        if ($this->valorEhZeroIntencional($campo, $parsed)) {
            $texto .= ' Atenção: o valor informado é zero.';

            if ($campo === 'preco_compra') {
                $texto .= ' Custo e varejo também serão zerados pelo recálculo.';
            } elseif ($campo === 'preco_custo') {
                $texto .= ' O varejo será zerado pelo recálculo.';
            } elseif ($campo === 'pct_lucro') {
                $texto .= ' O varejo passará a ser igual ao custo.';
            }
        }

        return $texto;
    }

    protected function valorEhZeroIntencional(string $campo, mixed $parsed): bool
    {
        if (! in_array($campo, ['preco_compra', 'preco_custo', 'pct_lucro', 'preco_venda', 'preco_atacado', 'preco_especial', 'aliq_icms'], true)) {
            return false;
        }

        return round((float) $parsed, 2) === 0.0;
    }

    protected function campoPreco(string $campo): bool
    {
        return in_array($campo, ProductEmpresaPrecoService::FIELDS, true);
    }

    /**
     * @return list<int>
     */
    protected function idsSelecionadosNaConsultaAtual(): array
    {
        if (! $this->pesquisado || $this->selecionados === []) {
            return [];
        }

        $ids = array_values(array_unique(array_map('intval', $this->selecionados)));
        $permitidos = $this->getTableQuery()
            ->whereIn('id', $ids)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        return array_values(array_intersect($ids, $permitidos));
    }

    protected function produtoPertenceConsultaAtual(int $id): bool
    {
        if (! $this->pesquisado) {
            return false;
        }

        return $this->getTableQuery()->where('id', $id)->exists();
    }

    protected function limparSelecaoPorMudancaDeConsulta(): void
    {
        $this->selecionados = [];
        $this->clearListSelection();
        $this->precosPainel = [];
        $this->painelCampoAlterado = [];
        $this->fecharConfirmacao();
    }

    protected function fecharConfirmacao(): void
    {
        $this->confirmacaoAberta = false;
        $this->confirmacaoTipo = '';
        $this->confirmacaoCampo = '';
        $this->confirmacaoValor = '';
        $this->confirmacaoTexto = '';
        $this->confirmacaoZero = false;
        $this->confirmacaoPainelIndex = null;
        $this->confirmacaoIds = [];
    }

    protected function empresaSessaoId(): int
    {
        return (int) (session('erp_empresa_id') ?? 0);
    }

    protected function empresaSessaoAutorizada(): ?int
    {
        $empresaId = $this->empresaSessaoId();

        if ($empresaId <= 0 || ! $this->empresaAutorizada($empresaId)) {
            Notification::make()->title('Empresa da sessão inválida ou não autorizada.')->danger()->send();

            return null;
        }

        return $empresaId;
    }

    protected function empresaAutorizada(int $empresaId): bool
    {
        if ($empresaId <= 0) {
            return false;
        }

        $user = auth()->user();

        if (! $user instanceof User || ! $user->canAccessEmpresa($empresaId)) {
            return false;
        }

        return Empresa::query()->where('id', $empresaId)->where('ativo', true)->exists();
    }

    /**
     * @return array<string, float>
     */
    protected function precosCadastro(Product $product): array
    {
        $out = [];

        foreach (ProductEmpresaPrecoService::FIELDS as $field) {
            $out[$field] = round((float) ($product->{$field} ?? 0), 2);
        }

        return $out;
    }

    /**
     * @param  list<int>  $ids
     */
    protected function lotePrecosPodeGravar(array $ids, string $campo, mixed $parsed, int $empresaId): bool
    {
        $service = app(ProductEmpresaPrecoService::class);
        $syncCadastro = $this->deveSincronizarCadastro($empresaId);

        foreach (Product::query()->whereIn('id', $ids)->orderBy('id')->cursor() as $product) {
            $prices = $this->calcularPrecosAposCampo($product, $campo, $parsed, $empresaId, $service);

            if ($this->zeroIncompativelComResolve($product, $prices, $syncCadastro)) {
                Notification::make()
                    ->title('Não é possível gravar zero: o preço resolvido desta empresa continuaria diferente de zero.')
                    ->body('Produto '.$product->codigo.'.')
                    ->danger()
                    ->send();

                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, float>
     */
    protected function calcularPrecosAposCampo(
        Product $product,
        string $campo,
        mixed $parsed,
        int $empresaId,
        ProductEmpresaPrecoService $service,
    ): array {
        $data = $service->resolve($product, $empresaId);

        $data = match ($campo) {
            'preco_compra' => ProductPriceCalculator::recalculateFromCompra([
                ...$data,
                'preco_compra' => (float) $parsed,
            ]),
            'preco_custo' => ProductPriceCalculator::recalculateFromCusto([
                ...$data,
                'preco_custo' => (float) $parsed,
            ]),
            'pct_lucro' => ProductPriceCalculator::recalculateFromMargem([
                ...$data,
                'pct_lucro' => (float) $parsed,
            ]),
            'preco_venda' => ProductPriceCalculator::recalculateFromVenda([
                ...$data,
                'preco_venda' => (float) $parsed,
            ]),
            'preco_atacado' => [...$data, 'preco_atacado' => (float) $parsed],
            'preco_especial' => [...$data, 'preco_especial' => (float) $parsed],
            default => $data,
        };

        $prices = [];
        foreach (ProductEmpresaPrecoService::FIELDS as $field) {
            $prices[$field] = round((float) ($data[$field] ?? 0), 2);
        }

        return $prices;
    }

    protected function deveSincronizarCadastro(int $empresaId): bool
    {
        return $empresaId > 0
            && $empresaId === $this->empresaSessaoId()
            && Empresa::query()->where('ativo', true)->count() === 1;
    }

    /**
     * Espelha resolve() sem alterar o serviço compartilhado.
     *
     * @param  array<string, float>  $overlay
     * @param  array<string, float>  $cadastro
     * @return array<string, float>
     */
    protected function resolverComoServico(array $overlay, array $cadastro): array
    {
        $out = [];

        foreach (ProductEmpresaPrecoService::FIELDS as $field) {
            $valorOverlay = round((float) ($overlay[$field] ?? 0), 2);
            $valorCadastro = round((float) ($cadastro[$field] ?? 0), 2);
            $out[$field] = ($valorOverlay == 0.0 && $valorCadastro != 0.0) ? $valorCadastro : $valorOverlay;
        }

        return $out;
    }

    /**
     * @param  array<string, float>  $prices
     */
    protected function zeroIncompativelComResolve(Product $product, array $prices, bool $syncCadastro): bool
    {
        $cadastro = $syncCadastro ? $prices : $this->precosCadastro($product);
        $resolvido = $this->resolverComoServico($prices, $cadastro);

        foreach (ProductEmpresaPrecoService::FIELDS as $field) {
            if (round((float) ($prices[$field] ?? 0), 2) == 0.0
                && round((float) ($resolvido[$field] ?? 0), 2) != 0.0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, float>  $anteriores
     * @param  array<string, float>  $novos
     */
    protected function precosOuCustoMudaram(array $anteriores, array $novos): bool
    {
        foreach (['preco_custo', 'preco_venda', 'preco_atacado', 'preco_especial'] as $field) {
            if (round((float) ($anteriores[$field] ?? 0), 2) !== round((float) ($novos[$field] ?? 0), 2)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, float>  $anteriores
     * @param  array<string, float>  $novos
     */
    protected function registrarHistoricoPrecos(
        ProductPriceHistoryRecorder $history,
        Product $product,
        array $anteriores,
        array $novos,
    ): void {
        $mudou = $this->precosOuCustoMudaram($anteriores, $novos);
        $ultimoId = (int) (ProductPriceHistory::query()->where('product_id', $product->id)->max('id') ?? 0);

        $history->recordSalePricesIfChanged(
            product: $product,
            forma: ProductPriceHistoryRecorder::FORMA_DIGITACAO,
            varejoAnterior: (float) ($anteriores['preco_venda'] ?? 0),
            atacadoAnterior: (float) ($anteriores['preco_atacado'] ?? 0),
            especialAnterior: (float) ($anteriores['preco_especial'] ?? 0),
            custoAnterior: (float) ($anteriores['preco_custo'] ?? 0),
            varejoNovo: (float) ($novos['preco_venda'] ?? 0),
            atacadoNovo: (float) ($novos['preco_atacado'] ?? 0),
            especialNovo: (float) ($novos['preco_especial'] ?? 0),
            custoNovo: (float) ($novos['preco_custo'] ?? 0),
        );

        if (! $mudou) {
            return;
        }

        $gravou = ProductPriceHistory::query()
            ->where('product_id', $product->id)
            ->where('id', '>', $ultimoId)
            ->exists();

        if ($gravou) {
            return;
        }

        ProductPriceHistory::query()->create([
            'product_id' => (int) $product->id,
            'ultimo_preco' => round((float) ($novos['preco_venda'] ?? 0), 2),
            'preco_custo' => round((float) ($novos['preco_custo'] ?? 0), 2),
            'preco_atacado' => round((float) ($novos['preco_atacado'] ?? 0), 2),
            'preco_especial' => round((float) ($novos['preco_especial'] ?? 0), 2),
            'registrado_em' => now()->toDateString(),
            'usuario' => Auth::user()?->name ?? 'Sistema',
            'forma_alteracao' => ProductPriceHistoryRecorder::FORMA_DIGITACAO,
            'compra_id' => null,
        ]);

        $gravou = ProductPriceHistory::query()
            ->where('product_id', $product->id)
            ->where('id', '>', $ultimoId)
            ->exists();

        if (! $gravou) {
            throw new RuntimeException('Alteração de preço ou custo sem registro no histórico.');
        }
    }
}

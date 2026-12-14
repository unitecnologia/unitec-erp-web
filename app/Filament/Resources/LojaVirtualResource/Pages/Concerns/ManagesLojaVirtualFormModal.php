<?php

namespace App\Filament\Resources\LojaVirtualResource\Pages\Concerns;

use App\Models\Empresa;
use App\Models\Estoque;
use App\Models\LojaVirtual;
use App\Models\LojaVirtualProduto;
use App\Models\PriceTable;
use App\Models\Product;
use App\Support\Erp\ErpAccess;
use App\Support\Erp\ErpContext;
use App\Support\Erp\ErpMoney;
use App\Support\Erp\LojaVirtual\LojaVirtualCatalogService;
use App\Support\Erp\LojaVirtual\LojaVirtualPrecoResolver;
use App\Support\MercadoLivre\LojaVirtualMeliService;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

trait ManagesLojaVirtualFormModal
{
    public bool $showForm = false;

    public ?int $formId = null;

    /** @var array<string, mixed> */
    public array $form = [];

    /**
     * @var list<array{product_id:int,codigo:string,descricao:string,grupo:string,preco:string,ativo:bool}>
     */
    public array $itens = [];

    public string $itemProdutoSearch = '';

    /** @var list<array{id:int,codigo:string,descricao:string,preco:string}> */
    public array $produtoResults = [];

    public bool $produtoLookupOpen = false;

    public int $produtoSelecionadoIndex = 0;

    public bool $credencialGeradaAgora = false;

    public int $catalogoPreviewCount = 0;

    public function createLojaVirtual(): void
    {
        if (! ErpAccess::currentCan('lojas_virtuais.create')) {
            Notification::make()->title('Sem permissão para incluir.')->warning()->send();

            return;
        }

        $empresaId = ErpContext::currentEmpresaId();
        $credencial = $this->gerarCredencialPlain();

        $this->formId = null;
        $this->form = [
            'plataforma' => LojaVirtual::PLATAFORMA_SITE,
            'nome' => '',
            'url' => '',
            'credencial_nova' => $credencial,
            'price_table_id' => '',
            'estoque_id' => $this->estoquePadraoId($empresaId),
            'empresa_id' => $empresaId ? (string) $empresaId : '',
            'ativo' => true,
        ];
        $this->itens = [];
        $this->credencialGeradaAgora = true;
        $this->catalogoPreviewCount = 0;
        $this->limparTiktokCred();
        $this->preencherMeliCfg(null);
        $this->resetProdutoLookup();
        $this->showForm = true;
    }

    public function editLojaVirtual(): void
    {
        if (! ErpAccess::currentCan('lojas_virtuais.update')) {
            Notification::make()->title('Sem permissão para alterar.')->warning()->send();

            return;
        }

        $recordId = $this->highlightedRecordIdOrNotify('edit');

        if (! $recordId) {
            return;
        }

        $this->openLojaVirtualForm((int) $recordId);
    }

    public function openLojaVirtualForm(int $id): void
    {
        $loja = $this->findLojaVirtualAcessivel($id, withProdutosAtivos: true);

        if (! $loja) {
            Notification::make()->title('Loja virtual não encontrada.')->warning()->send();

            return;
        }

        $empresaId = (int) $loja->empresa_id;
        $this->formId = (int) $loja->id;
        $this->form = [
            'plataforma' => $loja->plataforma ?: LojaVirtual::PLATAFORMA_SITE,
            'nome' => (string) $loja->nome,
            'url' => (string) $loja->url,
            'credencial_nova' => '',
            'price_table_id' => $loja->price_table_id ? (string) $loja->price_table_id : '',
            'estoque_id' => $loja->estoque_id ? (string) $loja->estoque_id : '',
            'empresa_id' => (string) $empresaId,
            'ativo' => (bool) $loja->ativo,
            'uuid' => (string) $loja->uuid,
        ];

        $this->limparTiktokCred([
            'app_key' => (string) ($loja->tiktok?->app_key ?? ''),
            'service_id' => (string) ($loja->tiktok?->service_id ?? ''),
        ]);
        $this->tiktokUrlRetorno = '';
        $this->preencherMeliCfg($loja);

        $this->itens = [];

        $productIds = $loja->produtos->pluck('product_id')->map(static fn ($id): int => (int) $id)->all();
        $products = Product::query()
            ->whereIn('id', $productIds)
            ->get(['id', 'codigo', 'descricao', 'grupo', 'preco_venda', 'preco_atacado', 'preco_especial'])
            ->keyBy('id');

        $precos = app(LojaVirtualPrecoResolver::class)->resolveMany(
            $products,
            $empresaId,
            $loja->price_table_id ? (int) $loja->price_table_id : null,
        );

        foreach ($loja->produtos as $link) {
            $product = $products->get((int) $link->product_id);
            if (! $product) {
                continue;
            }

            $this->itens[] = [
                'product_id' => (int) $product->id,
                'codigo' => (string) ($product->codigo ?? ''),
                'descricao' => mb_strtoupper(trim((string) $product->descricao), 'UTF-8'),
                'grupo' => (string) ($product->grupo ?? ''),
                'preco' => ErpMoney::formatBr((float) ($precos[(int) $product->id] ?? 0)),
                'ativo' => (bool) $link->ativo,
            ];
        }

        $this->credencialGeradaAgora = false;
        $this->catalogoPreviewCount = collect($this->itens)->where('ativo', true)->count();
        $this->resetProdutoLookup();
        $this->showForm = true;
    }

    public function closeForm(): void
    {
        $this->showForm = false;
        $this->formId = null;
        $this->form = [];
        $this->itens = [];
        $this->credencialGeradaAgora = false;
        $this->catalogoPreviewCount = 0;
        $this->limparTiktokCred();
        $this->preencherMeliCfg(null);
        $this->resetProdutoLookup();
    }

    public function saveLojaVirtual(): void
    {
        $can = $this->formId
            ? ErpAccess::currentCan('lojas_virtuais.update')
            : ErpAccess::currentCan('lojas_virtuais.create');

        if (! $can) {
            Notification::make()->title('Sem permissão para salvar.')->warning()->send();

            return;
        }

        $nome = mb_strtoupper(trim((string) ($this->form['nome'] ?? '')), 'UTF-8');
        $url = trim((string) ($this->form['url'] ?? ''));
        $empresaId = (int) ($this->form['empresa_id'] ?? 0);
        $priceTableId = (int) ($this->form['price_table_id'] ?? 0);
        $estoqueId = (int) ($this->form['estoque_id'] ?? 0);
        $ativo = (bool) ($this->form['ativo'] ?? false);
        $credencialNova = trim((string) ($this->form['credencial_nova'] ?? ''));

        // Em edição a plataforma vem do registro (o formulário no navegador não é confiável).
        $existente = $this->formId ? $this->findLojaVirtualAcessivel((int) $this->formId) : null;
        $plataforma = $existente
            ? (string) $existente->plataforma
            : (string) ($this->form['plataforma'] ?? LojaVirtual::PLATAFORMA_SITE);

        if (! in_array($plataforma, [LojaVirtual::PLATAFORMA_TIKTOK_SHOP, LojaVirtual::PLATAFORMA_MERCADO_LIVRE], true)) {
            $plataforma = LojaVirtual::PLATAFORMA_SITE;
        }

        // TikTok Shop e Mercado Livre não usam URL/credencial de site: conectam por OAuth.
        $marketplace = $plataforma !== LojaVirtual::PLATAFORMA_SITE;

        if ($nome === '') {
            throw ValidationException::withMessages(['form.nome' => 'Informe o nome da loja.']);
        }

        if (! $marketplace && ($url === '' || ! filter_var($url, FILTER_VALIDATE_URL))) {
            throw ValidationException::withMessages(['form.url' => 'Informe uma URL válida (https://...).']);
        }

        if ($empresaId <= 0 || ! ErpContext::userCanAccessEmpresa($empresaId)) {
            throw ValidationException::withMessages(['form.empresa_id' => 'Empresa inválida.']);
        }

        if ($estoqueId <= 0) {
            throw ValidationException::withMessages(['form.estoque_id' => 'Selecione o estoque de origem.']);
        }

        $estoqueOk = Estoque::query()
            ->whereKey($estoqueId)
            ->where('empresa_id', $empresaId)
            ->where('ativo', true)
            ->exists();

        if (! $estoqueOk) {
            throw ValidationException::withMessages(['form.estoque_id' => 'Estoque inválido para a empresa.']);
        }

        if ($priceTableId > 0 && ! PriceTable::query()->whereKey($priceTableId)->where('ativo', true)->exists()) {
            throw ValidationException::withMessages(['form.price_table_id' => 'Tabela de preços inválida.']);
        }

        if (! $this->formId && $credencialNova === '' && ! $marketplace) {
            throw ValidationException::withMessages(['form.credencial_nova' => 'Gere ou informe a credencial.']);
        }

        DB::transaction(function () use ($nome, $url, $empresaId, $priceTableId, $estoqueId, $ativo, $credencialNova, $plataforma, $marketplace, $existente): void {
            if ($this->formId) {
                $loja = $this->findLojaVirtualAcessivel((int) $this->formId);

                if (! $loja) {
                    throw ValidationException::withMessages([
                        'form.nome' => 'Loja virtual não encontrada ou sem acesso.',
                    ]);
                }
            } else {
                $loja = new LojaVirtual;
            }

            $loja->fill([
                'empresa_id' => $empresaId,
                'nome' => $nome,
                'url' => $marketplace
                    ? ($loja->exists ? $loja->url : $this->urlPadraoPlataforma($plataforma))
                    : $url,
                'price_table_id' => $priceTableId > 0 ? $priceTableId : null,
                'estoque_id' => $estoqueId,
                'ativo' => $ativo,
            ]);

            if (! $loja->exists && $marketplace) {
                // Marketplace não usa credencial de site; o campo é obrigatório no schema.
                $loja->plataforma = $plataforma;
                $loja->credencial = Str::random(48);
            } elseif ($credencialNova !== '' && ! $marketplace) {
                $loja->credencial = $credencialNova;
            }

            $loja->save();

            if ($plataforma === LojaVirtual::PLATAFORMA_MERCADO_LIVRE) {
                $servicoMeli = app(LojaVirtualMeliService::class);
                $servicoMeli->garantirConfig($loja);

                // Edição: grava também a configuração avançada exibida no modal (somente quem pode conectar).
                if ($existente && $this->meliPodeConectar()) {
                    $config = $servicoMeli->salvarConfig($loja, $this->meliCfg);

                    if (! $config['ok']) {
                        throw ValidationException::withMessages(['meliCfg' => $config['message']]);
                    }
                }
            }

            $keepIds = [];

            foreach ($this->itens as $ordem => $row) {
                $productId = (int) ($row['product_id'] ?? 0);
                if ($productId <= 0) {
                    continue;
                }

                $keepIds[] = $productId;

                LojaVirtualProduto::query()->updateOrCreate(
                    [
                        'loja_virtual_id' => $loja->id,
                        'product_id' => $productId,
                    ],
                    [
                        'ativo' => (bool) ($row['ativo'] ?? true),
                        'ordem' => (int) $ordem,
                    ],
                );
            }

            // Despublica vínculos removidos da grade (mantém linha para tombstone incremental).
            $despublicar = LojaVirtualProduto::query()
                ->where('loja_virtual_id', $loja->id)
                ->where('ativo', true);

            if ($keepIds !== []) {
                $despublicar->whereNotIn('product_id', $keepIds);
            }

            $despublicar->update([
                'ativo' => false,
                'updated_at' => now(),
            ]);

            $this->formId = (int) $loja->id;
        });

        $lojaSalvaId = (int) $this->formId;
        // Loja TikTok/Mercado Livre recém-cadastrada: abre direto a configuração da conexão.
        $abrirConexao = ! $existente && $marketplace && $lojaSalvaId > 0;

        Notification::make()
            ->title($abrirConexao ? 'Loja virtual salva. Configure a conexão.' : 'Loja virtual salva.')
            ->success()
            ->send();
        $this->closeForm();
        $this->resetTable();

        if ($abrirConexao) {
            $this->openLojaVirtualForm($lojaSalvaId);
        }
    }

    public function deleteLojaVirtual(): void
    {
        if (! ErpAccess::currentCan('lojas_virtuais.delete')) {
            Notification::make()->title('Sem permissão para excluir.')->warning()->send();

            return;
        }

        $recordId = $this->highlightedRecordIdOrNotify('delete');

        if (! $recordId) {
            return;
        }

        $record = $this->findLojaVirtualAcessivel((int) $recordId);

        if (! $record) {
            Notification::make()->title('Loja virtual não encontrada.')->warning()->send();

            return;
        }

        if ($record->ehTiktokShop() && $record->tiktok?->estaConectada()) {
            Notification::make()
                ->title('TikTok Shop')
                ->body('Desvincule a conta TikTok Shop (Alterar > Desvincular) antes de excluir a loja.')
                ->warning()
                ->send();

            return;
        }

        if ($record->ehMercadoLivre() && $record->meli?->estaConectada()) {
            Notification::make()
                ->title('Mercado Livre')
                ->body('Desvincule a conta Mercado Livre (Alterar > Desvincular) antes de excluir a loja.')
                ->warning()
                ->send();

            return;
        }

        $record->delete();
        Notification::make()->title('Loja virtual excluída.')->success()->send();
        $this->clearListSelection();
        $this->resetTable();
    }

    public function gerarNovaCredencial(): void
    {
        $this->form['credencial_nova'] = $this->gerarCredencialPlain();
        $this->credencialGeradaAgora = true;
    }

    public function previewCatalogoCount(): void
    {
        if (! $this->formId) {
            $this->catalogoPreviewCount = collect($this->itens)->where('ativo', true)->count();

            return;
        }

        $loja = $this->findLojaVirtualAcessivel((int) $this->formId);

        if (! $loja) {
            $this->catalogoPreviewCount = 0;

            return;
        }

        $payload = app(LojaVirtualCatalogService::class)->buildPayload($loja);
        $this->catalogoPreviewCount = count($payload['products'] ?? []);
    }

    /**
     * @return array<int, string>
     */
    public function empresaOptions(): array
    {
        $ids = ErpContext::accessibleEmpresaIds();

        if ($ids === []) {
            return [];
        }

        return Empresa::query()
            ->whereIn('id', $ids)
            ->where('ativo', true)
            ->orderBy('nome')
            ->pluck('nome', 'id')
            ->mapWithKeys(fn ($nome, $id) => [(string) $id => (string) $nome])
            ->all();
    }

    /**
     * @return array<string, string>
     */
    public function priceTableOptions(): array
    {
        return PriceTable::query()
            ->where('ativo', true)
            ->orderBy('codigo')
            ->get(['id', 'codigo', 'descricao'])
            ->mapWithKeys(static function (PriceTable $t): array {
                $label = trim((string) $t->codigo.' — '.(string) $t->descricao);

                return [(string) $t->id => $label !== '—' ? $label : (string) $t->id];
            })
            ->all();
    }

    /**
     * @return array<string, string>
     */
    public function estoqueOptions(): array
    {
        $empresaId = (int) ($this->form['empresa_id'] ?? 0) ?: (int) ErpContext::currentEmpresaId();

        if ($empresaId <= 0) {
            return [];
        }

        return Estoque::query()
            ->where('empresa_id', $empresaId)
            ->where('ativo', true)
            ->orderBy('codigo')
            ->get(['id', 'codigo', 'nome'])
            ->mapWithKeys(static fn (Estoque $e): array => [
                (string) $e->id => $e->label(),
            ])
            ->all();
    }

    public function updatedFormEmpresaId(): void
    {
        $empresaId = (int) ($this->form['empresa_id'] ?? 0);
        $estoqueId = (int) ($this->form['estoque_id'] ?? 0);

        if ($estoqueId > 0) {
            $ok = Estoque::query()
                ->whereKey($estoqueId)
                ->where('empresa_id', $empresaId)
                ->exists();

            if (! $ok) {
                $this->form['estoque_id'] = $this->estoquePadraoId($empresaId);
            }
        } else {
            $this->form['estoque_id'] = $this->estoquePadraoId($empresaId);
        }
    }

    public function updatedItemProdutoSearch(string $value): void
    {
        $this->itemProdutoSearch = mb_strtoupper($value, 'UTF-8');
        $this->atualizarProdutoResults();
    }

    public function abrirProdutoLookup(): void
    {
        $this->produtoLookupOpen = true;
        $this->atualizarProdutoResults();
    }

    public function atualizarProdutoResults(): void
    {
        $term = trim($this->itemProdutoSearch);
        if ($term === '') {
            $this->produtoResults = [];
            $this->produtoSelecionadoIndex = 0;

            return;
        }

        $like = '%'.$term.'%';
        $empresaId = (int) ($this->form['empresa_id'] ?? 0) ?: (int) ErpContext::currentEmpresaId();
        $priceTableId = (int) ($this->form['price_table_id'] ?? 0) ?: null;

        $products = Product::query()
            ->where('ativo', true)
            ->where(function ($q) use ($like, $term): void {
                $q->where('codigo', 'like', $like)
                    ->orWhere('codigo_barras', 'like', $like)
                    ->orWhere('descricao', 'like', $like)
                    ->orWhere('referencia', 'like', $like);
                if (ctype_digit($term)) {
                    $q->orWhere('id', (int) $term);
                }
            })
            ->orderBy('descricao')
            ->limit(30)
            ->get(['id', 'codigo', 'descricao', 'preco_venda', 'preco_atacado', 'preco_especial']);

        $precos = app(LojaVirtualPrecoResolver::class)->resolveMany(
            $products,
            $empresaId,
            $priceTableId,
        );

        $this->produtoResults = $products
            ->map(static function (Product $p) use ($precos): array {
                return [
                    'id' => (int) $p->id,
                    'codigo' => (string) ($p->codigo ?? ''),
                    'descricao' => mb_strtoupper(trim((string) $p->descricao), 'UTF-8'),
                    'preco' => ErpMoney::formatBr((float) ($precos[(int) $p->id] ?? 0)),
                ];
            })
            ->values()
            ->all();

        $this->produtoSelecionadoIndex = 0;
        $this->produtoLookupOpen = $this->produtoResults !== [];
    }

    public function moverProdutoSelecionado(int $delta): void
    {
        if ($this->produtoResults === []) {
            return;
        }

        $count = count($this->produtoResults);
        $this->produtoSelecionadoIndex = max(0, min($count - 1, $this->produtoSelecionadoIndex + $delta));
    }

    public function selecionarProdutoInclusao(int $productId): void
    {
        $this->adicionarProdutoNaGrade($productId);
    }

    public function confirmarInclusaoProduto(?string $termo = null): void
    {
        if (filled($termo)) {
            $this->itemProdutoSearch = mb_strtoupper(trim($termo), 'UTF-8');
            $this->atualizarProdutoResults();
        }

        if ($this->produtoResults === []) {
            Notification::make()->title('Produto não encontrado.')->warning()->send();

            return;
        }

        $row = $this->produtoResults[$this->produtoSelecionadoIndex] ?? $this->produtoResults[0];
        $this->adicionarProdutoNaGrade((int) $row['id']);
    }

    protected function adicionarProdutoNaGrade(int $productId): void
    {
        foreach ($this->itens as $i => $row) {
            if ((int) ($row['product_id'] ?? 0) === $productId) {
                if (! (bool) ($row['ativo'] ?? true)) {
                    $this->itens[$i]['ativo'] = true;
                    $this->resetProdutoLookup();
                    $this->itemProdutoSearch = '';
                    $this->catalogoPreviewCount = collect($this->itens)->where('ativo', true)->count();

                    return;
                }

                Notification::make()->title('Produto já está na loja.')->warning()->send();

                return;
            }
        }

        $product = Product::query()
            ->whereKey($productId)
            ->where('ativo', true)
            ->first(['id', 'codigo', 'descricao', 'grupo', 'preco_venda', 'preco_atacado', 'preco_especial']);

        if (! $product) {
            Notification::make()->title('Produto indisponível.')->warning()->send();

            return;
        }

        $empresaId = (int) ($this->form['empresa_id'] ?? 0) ?: (int) ErpContext::currentEmpresaId();
        $priceTableId = (int) ($this->form['price_table_id'] ?? 0) ?: null;
        $preco = app(LojaVirtualPrecoResolver::class)->resolve($product, $empresaId, $priceTableId);

        $this->itens[] = [
            'product_id' => (int) $product->id,
            'codigo' => (string) ($product->codigo ?? ''),
            'descricao' => mb_strtoupper(trim((string) $product->descricao), 'UTF-8'),
            'grupo' => (string) ($product->grupo ?? ''),
            'preco' => ErpMoney::formatBr($preco),
            'ativo' => true,
        ];

        $this->resetProdutoLookup();
        $this->itemProdutoSearch = '';
        $this->catalogoPreviewCount = collect($this->itens)->where('ativo', true)->count();
    }

    public function removerItemLoja(int $index): void
    {
        if (! isset($this->itens[$index])) {
            return;
        }

        unset($this->itens[$index]);
        $this->itens = array_values($this->itens);
        $this->catalogoPreviewCount = collect($this->itens)->where('ativo', true)->count();
    }

    public function toggleItemAtivo(int $index): void
    {
        if (! isset($this->itens[$index])) {
            return;
        }

        $this->itens[$index]['ativo'] = ! (bool) ($this->itens[$index]['ativo'] ?? true);
        $this->catalogoPreviewCount = collect($this->itens)->where('ativo', true)->count();
    }

    protected function resetProdutoLookup(): void
    {
        $this->itemProdutoSearch = '';
        $this->produtoResults = [];
        $this->produtoLookupOpen = false;
        $this->produtoSelecionadoIndex = 0;
    }

    protected function gerarCredencialPlain(): string
    {
        return Str::random(48);
    }

    protected function urlPadraoPlataforma(string $plataforma): string
    {
        return match ($plataforma) {
            LojaVirtual::PLATAFORMA_TIKTOK_SHOP => LojaVirtual::TIKTOK_URL_PADRAO,
            LojaVirtual::PLATAFORMA_MERCADO_LIVRE => LojaVirtual::MERCADO_LIVRE_URL_PADRAO,
            default => '',
        };
    }

    protected function estoquePadraoId(?int $empresaId): string
    {
        if (! $empresaId) {
            return '';
        }

        $id = Estoque::query()
            ->where('empresa_id', $empresaId)
            ->where('ativo', true)
            ->orderBy('codigo')
            ->value('id');

        return $id ? (string) $id : '';
    }

    protected function findLojaVirtualAcessivel(int $id, bool $withProdutosAtivos = false): ?LojaVirtual
    {
        $query = $this->lojaVirtualQueryAcessivel()->whereKey($id);

        if ($withProdutosAtivos) {
            $query->with(['produtos' => static function ($q): void {
                $q->where('ativo', true)->orderBy('ordem')->orderBy('id');
            }]);
        }

        return $query->first();
    }

    /**
     * @return Builder<\App\Models\LojaVirtual>
     */
    protected function lojaVirtualQueryAcessivel(): Builder
    {
        $query = LojaVirtual::query();
        $empresaAtual = ErpContext::currentEmpresaId();

        if ($empresaAtual) {
            return $query->where('empresa_id', $empresaAtual);
        }

        $ids = ErpContext::accessibleEmpresaIds();

        if ($ids === []) {
            return $query->whereRaw('0 = 1');
        }

        return $query->whereIn('empresa_id', $ids);
    }
}

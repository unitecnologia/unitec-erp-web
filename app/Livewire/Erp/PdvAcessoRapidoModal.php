<?php

namespace App\Livewire\Erp;

use App\Models\Grupo;
use App\Models\PdvAcessoRapido;
use App\Support\Erp\Pdv\PdvAcessoRapidoCatalogService;
use App\Support\Erp\Pdv\PdvAcessoRapidoOpenGuard;
use App\Support\Erp\Pdv\TerminalResolver;
use Filament\Notifications\Notification;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Acesso Rápido (F3) isolado do Filament PdvPage — abre/troca aba sem remorph do PDV.
 */
class PdvAcessoRapidoModal extends Component
{
    public const SLOTS_MIN = 12;

    public const SLOTS_MAX = 60;

    public const SLOTS_STEP = 6;

    public const SLOTS_DEFAULT = 30;

    public const GRUPO_SLOTS = 30;

    /** Reutiliza o catálogo apenas nesta requisição Livewire, sem congelar preços. */
    protected ?PdvAcessoRapidoCatalogService $catalogCache = null;

    public bool $aberto = false;

    public bool $acessoRapidoEditando = false;

    public int $acessoRapidoSlotsCount = self::SLOTS_DEFAULT;

    public int $acessoRapidoFavoritosSlots = self::SLOTS_DEFAULT;

    /** @var array<int, array{product_id: int, codigo: string, descricao: string, preco: string, foto_url: ?string}|null> */
    public array $acessoRapidoTiles = [];

    /** @var list<array{type: string, grupo: ?string, label: string, itens: list<array{pos: int, product_id: int}>}> */
    public array $acessoRapidoAbas = [];

    public int $acessoRapidoAbaIndex = 0;

    public string $acessoRapidoBusca = '';

    /** @var list<array{product_id: int, codigo: string, descricao: string, preco: string, foto_url: ?string}> */
    public array $acessoRapidoBuscaResults = [];

    public ?int $acessoRapidoSlotAlvo = null;

    public string $acessoRapidoGrupoAdd = '';

    /** @var list<array{nome: string, label: string}> */
    public array $acessoRapidoGruposDisponiveis = [];

    #[On('erp-pdv-acesso-rapido-open')]
    public function openFromParent(): void
    {
        $openToken = (int) session(PdvAcessoRapidoOpenGuard::LAST_OPEN_KEY, 0);

        if (PdvAcessoRapidoOpenGuard::isRejected($openToken)) {
            $this->aberto = false;
            $this->skipRender();

            return;
        }

        $this->acessoRapidoEditando = false;
        $this->acessoRapidoBusca = '';
        $this->acessoRapidoBuscaResults = [];
        $this->acessoRapidoSlotAlvo = null;
        $this->acessoRapidoGrupoAdd = '';
        $this->acessoRapidoGruposDisponiveis = [];
        $this->acessoRapidoAbaIndex = 0;
        $this->loadAcessoRapidoFromDb();
        $this->aberto = true;
    }

    #[On('erp-pdv-acesso-rapido-close')]
    public function closeFromParent(): void
    {
        $this->fecharAcessoRapido(notifyParent: false);
    }

    /** Recarrega preços da aba atual quando a tabela do PDV muda. */
    #[On('erp-pdv-acesso-rapido-refresh-precos')]
    public function refreshPrecosDaTabelaAtual(): void
    {
        if (! $this->aberto) {
            $this->skipRender();

            return;
        }

        $this->syncAcessoRapidoTilesParaAbaAtual();
        $this->carregarAcessoRapidoAbaAtual();
    }

    protected function catalog(): PdvAcessoRapidoCatalogService
    {
        return $this->catalogCache ??= PdvAcessoRapidoCatalogService::make();
    }

    protected function resolveEmpresaId(): ?int
    {
        $id = (int) (session('erp_empresa_id') ?? Auth::user()?->empresa_id ?? 0);

        return $id > 0 ? $id : null;
    }

    protected function loadAcessoRapidoFromDb(): void
    {
        $terminal = TerminalResolver::make()->resolveOrCreateDefault($this->resolveEmpresaId());
        $config = $this->catalog()->configForTerminal($terminal?->id);

        $favoritosSlots = $this->clampSlots((int) ($config?->slots_count ?: self::SLOTS_DEFAULT));
        $this->acessoRapidoFavoritosSlots = $favoritosSlots;

        $favoritosItens = $config?->itensNormalizados() ?? [];

        // configForTerminal() busca a linha completa: a presença do atributo indica
        // se a coluna existe, inclusive quando é NULL, sem consultar o schema aqui.
        $abas = ($config && array_key_exists('abas', $config->getAttributes()))
            ? $config->abasNormalizadas()
            : [[
                'type' => 'favoritos',
                'grupo' => null,
                'label' => 'Favoritos',
                'itens' => [],
            ]];

        foreach ($abas as $i => $aba) {
            if (($aba['type'] ?? '') === 'favoritos') {
                $abas[$i]['itens'] = $favoritosItens;
                $abas[$i]['label'] = 'Favoritos';
                $abas[$i]['grupo'] = null;
            } else {
                $abas[$i]['itens'] = PdvAcessoRapido::normalizeItensList($aba['itens'] ?? []);
            }
        }

        $this->acessoRapidoAbas = array_values($abas);
        $this->acessoRapidoAbaIndex = 0;
        $this->carregarAcessoRapidoAbaAtual();
    }

    protected function saveAcessoRapidoToDb(): void
    {
        $this->syncAcessoRapidoTilesParaAbaAtual();

        $terminal = TerminalResolver::make()->resolveOrCreateDefault($this->resolveEmpresaId());

        if (! $terminal?->id) {
            Notification::make()
                ->title('Terminal não encontrado.')
                ->warning()
                ->send();

            return;
        }

        $favoritosItens = [];
        $abasPersist = [];

        foreach ($this->acessoRapidoAbas as $aba) {
            $type = (string) ($aba['type'] ?? '');
            $itens = PdvAcessoRapido::normalizeItensList($aba['itens'] ?? []);

            if ($type === 'favoritos') {
                $favoritosItens = $itens;
                $abasPersist[] = [
                    'type' => 'favoritos',
                    'itens' => $itens,
                ];

                continue;
            }

            if ($type !== 'grupo') {
                continue;
            }

            $grupo = mb_strtoupper(trim((string) ($aba['grupo'] ?? '')), 'UTF-8');

            if ($grupo === '') {
                continue;
            }

            $abasPersist[] = [
                'type' => 'grupo',
                'grupo' => $grupo,
                'label' => mb_strtoupper(trim((string) ($aba['label'] ?? $grupo)), 'UTF-8'),
                'itens' => $itens,
            ];
        }

        if ($abasPersist === []) {
            $abasPersist = [['type' => 'favoritos', 'itens' => $favoritosItens]];
        }

        $payload = [
            'empresa_id' => $this->resolveEmpresaId() ?? Auth::user()?->empresa_id,
            'slots_count' => $this->clampSlots($this->acessoRapidoFavoritosSlots),
            'itens' => $favoritosItens,
        ];

        if ($this->catalog()->hasAbasColumn()) {
            $payload['abas'] = $abasPersist;
        }

        PdvAcessoRapido::query()->updateOrCreate(
            ['terminal_id' => $terminal->id],
            $payload,
        );
    }

    protected function clampSlots(int $slots): int
    {
        $slots = max(self::SLOTS_MIN, min(self::SLOTS_MAX, $slots));
        $mod = $slots % self::SLOTS_STEP;

        if ($mod !== 0) {
            $slots -= $mod;
        }

        return max(self::SLOTS_MIN, $slots);
    }

    protected function isAcessoRapidoAbaFavoritos(): bool
    {
        $aba = $this->acessoRapidoAbas[$this->acessoRapidoAbaIndex] ?? null;

        return is_array($aba) && ($aba['type'] ?? '') === 'favoritos';
    }

    protected function acessoRapidoAbaAtual(): ?array
    {
        $aba = $this->acessoRapidoAbas[$this->acessoRapidoAbaIndex] ?? null;

        return is_array($aba) ? $aba : null;
    }

    protected function acessoRapidoSlotsDaAba(?array $aba = null): int
    {
        $aba ??= $this->acessoRapidoAbaAtual();

        if (($aba['type'] ?? '') === 'favoritos') {
            return $this->clampSlots($this->acessoRapidoFavoritosSlots);
        }

        return self::GRUPO_SLOTS;
    }

    protected function acessoRapidoGrupoDaAbaAtual(): ?string
    {
        $aba = $this->acessoRapidoAbaAtual();

        if (! $aba || ($aba['type'] ?? '') !== 'grupo') {
            return null;
        }

        $grupo = mb_strtoupper(trim((string) ($aba['grupo'] ?? '')), 'UTF-8');

        return $grupo !== '' ? $grupo : null;
    }

    protected function syncAcessoRapidoTilesParaAbaAtual(): void
    {
        if (! isset($this->acessoRapidoAbas[$this->acessoRapidoAbaIndex])) {
            return;
        }

        $itens = [];

        foreach ($this->acessoRapidoTiles as $pos => $tile) {
            if (! is_array($tile) || (int) ($tile['product_id'] ?? 0) <= 0) {
                continue;
            }

            $itens[] = [
                'pos' => (int) $pos,
                'product_id' => (int) $tile['product_id'],
            ];
        }

        $this->acessoRapidoAbas[$this->acessoRapidoAbaIndex]['itens'] = $itens;

        if ($this->isAcessoRapidoAbaFavoritos()) {
            $this->acessoRapidoFavoritosSlots = $this->clampSlots(
                max(count($this->acessoRapidoTiles), self::SLOTS_MIN)
            );
        }
    }

    public function carregarAcessoRapidoAbaAtual(): void
    {
        $aba = $this->acessoRapidoAbaAtual();
        $slots = $this->acessoRapidoSlotsDaAba($aba);
        $itens = PdvAcessoRapido::normalizeItensList($aba['itens'] ?? []);

        $this->acessoRapidoSlotsCount = $slots;
        $this->acessoRapidoTiles = $this->catalog()->buildTilesFromItens($itens, $slots);
        $this->acessoRapidoSlotAlvo = null;
        $this->acessoRapidoBusca = '';
        $this->acessoRapidoBuscaResults = [];
    }

    protected function refreshAcessoRapidoGruposDisponiveis(): void
    {
        $this->acessoRapidoGruposDisponiveis = $this->catalog()->gruposDisponiveis($this->acessoRapidoAbas);
    }

    public function selecionarAcessoRapidoAba(int $index): void
    {
        if (! $this->aberto || ! isset($this->acessoRapidoAbas[$index])) {
            return;
        }

        $this->syncAcessoRapidoTilesParaAbaAtual();
        $this->acessoRapidoAbaIndex = $index;
        $this->carregarAcessoRapidoAbaAtual();
    }

    public function adicionarAbaAcessoRapidoGrupo(?string $grupo = null): void
    {
        if (! $this->acessoRapidoEditando) {
            return;
        }

        $nome = mb_strtoupper(trim((string) ($grupo ?? $this->acessoRapidoGrupoAdd)), 'UTF-8');

        if ($nome === '') {
            Notification::make()->title('Selecione um grupo.')->warning()->send();

            return;
        }

        foreach ($this->acessoRapidoAbas as $aba) {
            if (($aba['type'] ?? '') === 'grupo'
                && mb_strtoupper(trim((string) ($aba['grupo'] ?? '')), 'UTF-8') === $nome) {
                Notification::make()->title('Grupo já adicionado.')->warning()->send();

                return;
            }
        }

        $existe = Grupo::query()
            ->where('ativo', true)
            ->get(['nome'])
            ->contains(fn (Grupo $g): bool => Grupo::displayNome((string) $g->nome) === $nome);

        if (! $existe) {
            Notification::make()->title('Grupo não encontrado no cadastro.')->warning()->send();

            return;
        }

        $this->syncAcessoRapidoTilesParaAbaAtual();

        $this->acessoRapidoAbas[] = [
            'type' => 'grupo',
            'grupo' => $nome,
            'label' => $nome,
            'itens' => [],
        ];
        $this->acessoRapidoGrupoAdd = '';
        $this->refreshAcessoRapidoGruposDisponiveis();
        $this->acessoRapidoAbaIndex = count($this->acessoRapidoAbas) - 1;
        $this->carregarAcessoRapidoAbaAtual();
    }

    public function removerAbaAcessoRapido(int $index): void
    {
        if (! $this->acessoRapidoEditando || ! isset($this->acessoRapidoAbas[$index])) {
            return;
        }

        if (($this->acessoRapidoAbas[$index]['type'] ?? '') === 'favoritos') {
            Notification::make()->title('A aba Favoritos não pode ser removida.')->warning()->send();

            return;
        }

        $this->syncAcessoRapidoTilesParaAbaAtual();
        array_splice($this->acessoRapidoAbas, $index, 1);
        $this->acessoRapidoAbas = array_values($this->acessoRapidoAbas);

        if ($this->acessoRapidoAbaIndex >= count($this->acessoRapidoAbas)) {
            $this->acessoRapidoAbaIndex = max(0, count($this->acessoRapidoAbas) - 1);
        } elseif ($this->acessoRapidoAbaIndex > $index) {
            $this->acessoRapidoAbaIndex--;
        }

        $this->refreshAcessoRapidoGruposDisponiveis();
        $this->carregarAcessoRapidoAbaAtual();
    }

    public function moverAbaAcessoRapido(int $index, int $delta): void
    {
        if (! $this->acessoRapidoEditando) {
            return;
        }

        $destino = $index + $delta;

        if (! isset($this->acessoRapidoAbas[$index], $this->acessoRapidoAbas[$destino])) {
            return;
        }

        $this->syncAcessoRapidoTilesParaAbaAtual();

        $tmp = $this->acessoRapidoAbas[$destino];
        $this->acessoRapidoAbas[$destino] = $this->acessoRapidoAbas[$index];
        $this->acessoRapidoAbas[$index] = $tmp;

        if ($this->acessoRapidoAbaIndex === $index) {
            $this->acessoRapidoAbaIndex = $destino;
        } elseif ($this->acessoRapidoAbaIndex === $destino) {
            $this->acessoRapidoAbaIndex = $index;
        }

        $this->carregarAcessoRapidoAbaAtual();
    }

    public function toggleAcessoRapidoEditar(): void
    {
        if ($this->acessoRapidoEditando) {
            $this->saveAcessoRapidoToDb();
            $this->acessoRapidoEditando = false;
            $this->acessoRapidoBusca = '';
            $this->acessoRapidoBuscaResults = [];
            $this->acessoRapidoSlotAlvo = null;
            $this->acessoRapidoGrupoAdd = '';
            $this->acessoRapidoGruposDisponiveis = [];

            Notification::make()->title('Atalhos salvos.')->success()->send();

            return;
        }

        $this->acessoRapidoEditando = true;
        $this->refreshAcessoRapidoGruposDisponiveis();
    }

    public function aumentarAcessoRapidoSlots(): void
    {
        if (! $this->acessoRapidoEditando || ! $this->isAcessoRapidoAbaFavoritos()) {
            return;
        }

        $novo = $this->clampSlots($this->acessoRapidoSlotsCount + self::SLOTS_STEP);

        if ($novo === $this->acessoRapidoSlotsCount) {
            return;
        }

        for ($i = $this->acessoRapidoSlotsCount; $i < $novo; $i++) {
            $this->acessoRapidoTiles[$i] = null;
        }

        $this->acessoRapidoSlotsCount = $novo;
        $this->acessoRapidoFavoritosSlots = $novo;
        $this->syncAcessoRapidoTilesParaAbaAtual();
    }

    public function diminuirAcessoRapidoSlots(): void
    {
        if (! $this->acessoRapidoEditando || ! $this->isAcessoRapidoAbaFavoritos()) {
            return;
        }

        $novo = $this->clampSlots($this->acessoRapidoSlotsCount - self::SLOTS_STEP);

        if ($novo >= $this->acessoRapidoSlotsCount) {
            return;
        }

        for ($i = $novo; $i < $this->acessoRapidoSlotsCount; $i++) {
            if (is_array($this->acessoRapidoTiles[$i] ?? null)) {
                Notification::make()
                    ->title('Esvazie os últimos atalhos antes de reduzir.')
                    ->body('Remova os produtos das últimas posições e tente novamente.')
                    ->warning()
                    ->send();

                return;
            }
        }

        $this->acessoRapidoTiles = array_slice($this->acessoRapidoTiles, 0, $novo, true);
        $this->acessoRapidoSlotsCount = $novo;
        $this->acessoRapidoFavoritosSlots = $novo;
        $this->syncAcessoRapidoTilesParaAbaAtual();
    }

    public function removerAcessoRapidoSlot(int $pos): void
    {
        if (! $this->acessoRapidoEditando || ! array_key_exists($pos, $this->acessoRapidoTiles)) {
            return;
        }

        $this->acessoRapidoTiles[$pos] = null;
        $this->syncAcessoRapidoTilesParaAbaAtual();
    }

    public function moverAcessoRapidoSlot(int $pos, int $delta): void
    {
        if (! $this->acessoRapidoEditando) {
            return;
        }

        $destino = $pos + $delta;

        if (! array_key_exists($pos, $this->acessoRapidoTiles) || ! array_key_exists($destino, $this->acessoRapidoTiles)) {
            return;
        }

        $tmp = $this->acessoRapidoTiles[$destino];
        $this->acessoRapidoTiles[$destino] = $this->acessoRapidoTiles[$pos];
        $this->acessoRapidoTiles[$pos] = $tmp;
        $this->syncAcessoRapidoTilesParaAbaAtual();
    }

    public function selecionarSlotAcessoRapido(int $pos): void
    {
        if (! $this->acessoRapidoEditando || $pos < 0 || $pos >= $this->acessoRapidoSlotsCount) {
            return;
        }

        $this->acessoRapidoSlotAlvo = $pos;
    }

    public function updatedAcessoRapidoBusca(string $value): void
    {
        $term = mb_strtoupper(trim($value), 'UTF-8');

        if ($this->acessoRapidoBusca !== $term) {
            $this->acessoRapidoBusca = $term;
        }

        if (! $this->acessoRapidoEditando || mb_strlen($term) < 1) {
            $this->acessoRapidoBuscaResults = [];

            return;
        }

        $this->acessoRapidoBuscaResults = $this->catalog()->buscarProdutosEdicao(
            $term,
            $this->acessoRapidoGrupoDaAbaAtual(),
            12,
        );
    }

    public function atribuirProdutoAcessoRapido(int $productId): void
    {
        if (! $this->acessoRapidoEditando || $productId <= 0) {
            return;
        }

        $products = $this->catalog()->loadProductsForTiles([$productId]);
        $product = $products->get($productId);

        if (! $product || ! $product->ativo) {
            Notification::make()->title('Produto inválido.')->warning()->send();

            return;
        }

        $grupoFiltro = $this->acessoRapidoGrupoDaAbaAtual();

        if ($grupoFiltro !== null) {
            $produtoGrupo = mb_strtoupper(trim((string) ($product->grupo ?? '')), 'UTF-8');

            if ($produtoGrupo !== $grupoFiltro) {
                Notification::make()
                    ->title('Produto fora do grupo da aba.')
                    ->body('Selecione um produto do grupo '.$grupoFiltro.'.')
                    ->warning()
                    ->send();

                return;
            }
        }

        $pos = $this->acessoRapidoSlotAlvo;

        if ($pos === null || ! array_key_exists($pos, $this->acessoRapidoTiles)) {
            $pos = null;

            foreach ($this->acessoRapidoTiles as $i => $tile) {
                if ($tile === null) {
                    $pos = (int) $i;

                    break;
                }
            }
        }

        if ($pos === null) {
            Notification::make()
                ->title('Sem slot vazio.')
                ->body('Selecione um quadrado ou remova um atalho.')
                ->warning()
                ->send();

            return;
        }

        $this->acessoRapidoTiles[$pos] = $this->catalog()->mapProductToTile($product);
        $this->syncAcessoRapidoTilesParaAbaAtual();
        $this->acessoRapidoSlotAlvo = null;
        $this->acessoRapidoBusca = '';
        $this->acessoRapidoBuscaResults = [];
    }

    public function lancarAcessoRapido(int $pos, string $codigoCampo = '', int $openToken = 0): void
    {
        if ($this->acessoRapidoEditando) {
            $this->selecionarSlotAcessoRapido($pos);

            return;
        }

        $tile = $this->acessoRapidoTiles[$pos] ?? null;

        if (! is_array($tile)) {
            return;
        }

        $productId = (int) ($tile['product_id'] ?? 0);

        if ($productId <= 0) {
            return;
        }

        // Validação oficial (ativo, preço, estoque) fica no PDV pai — evita find duplicado.
        PdvAcessoRapidoOpenGuard::rejectUntil($openToken);
        $this->aberto = false;
        $this->acessoRapidoBusca = '';
        $this->acessoRapidoBuscaResults = [];
        $this->acessoRapidoSlotAlvo = null;

        $this->dispatch(
            'erp-pdv-acesso-rapido-lancar',
            productId: $productId,
            codigoCampo: $codigoCampo,
            openToken: $openToken,
        );
    }

    public function fecharAcessoRapido(bool $notifyParent = true): void
    {
        PdvAcessoRapidoOpenGuard::rejectUntil();

        if ($this->acessoRapidoEditando) {
            $this->saveAcessoRapidoToDb();
            $this->acessoRapidoEditando = false;
        }

        $this->aberto = false;
        $this->acessoRapidoBusca = '';
        $this->acessoRapidoBuscaResults = [];
        $this->acessoRapidoSlotAlvo = null;
        $this->acessoRapidoGrupoAdd = '';
        $this->acessoRapidoGruposDisponiveis = [];

        if ($notifyParent) {
            $this->dispatch('erp-pdv-acesso-rapido-closed');
        }
    }

    public function render(): View
    {
        return view('livewire.erp.pdv-acesso-rapido-modal');
    }
}

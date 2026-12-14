<?php

namespace App\Filament\Resources\LojaVirtualResource\Pages\Concerns;

use App\Support\TikTokShop\LojaVirtualTiktokPublicacaoService;
use App\Support\TikTokShop\TiktokMidiaTemporaria;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Storage;

/**
 * Publicação de produtos na TikTok Shop dentro do modal de Lojas Virtuais.
 *
 * Uma única lista (a de produtos da loja): cada linha tem Publicar/Editar, que abre um formulário
 * compacto só com o que falta (categoria, atributos, dimensões, fotos adicionais e vídeo); a
 * publicação em lote usa as caixas de seleção da própria lista. A TikTok só é consultada quando o
 * usuário pede (buscar/sugerir categoria, atributos, publicar, atualizar situação). Nada é criado
 * sem o clique de confirmação.
 */
trait ManagesLojaVirtualTiktokPublicacao
{
    /** Produto cujo formulário de anúncio está aberto (null = fechado). */
    public ?int $tiktokPubEditando = null;

    /** @var array<int|string, bool> product_id => marcado (atualizado só nas ações, sem round-trip por clique) */
    public array $tiktokPubSel = [];

    public string $tiktokPubBusca = '';

    /** @var list<array{id: string, nome: string, versao: string}> */
    public array $tiktokPubCategorias = [];

    /** @var array{id?: string, nome?: string, versao?: string} */
    public array $tiktokPubCategoria = [];

    /** @var list<array<string, mixed>> atributos obrigatórios da categoria escolhida */
    public array $tiktokPubAtributos = [];

    /** @var array<string, array{id?: string, name?: string}> */
    public array $tiktokPubValores = [];

    /** @var array<int|string, array{peso?: string, c?: string, l?: string, a?: string}> */
    public array $tiktokPubMedidas = [];

    /** @var array<int|string, array{bloqueios: list<string>, campos: list<string>}> */
    public array $tiktokPubDiag = [];

    public bool $tiktokPubTrocarCategoria = false;

    /** Memorizar a categoria (só ela, nunca atributos) para o grupo do ERP dos produtos marcados. Opt-in. */
    public bool $tiktokPubLembrarGrupo = false;

    /** Produto cujos atributos estão sendo informados (categoria já definida, ex.: a do grupo). */
    public ?int $tiktokPubAtributosDe = null;

    protected function limparTiktokPub(): void
    {
        $this->tiktokPubLembrarGrupo = false;
        $this->tiktokPubAtributosDe = null;
        $this->tiktokPubEditando = null;
        $this->tiktokPubSel = [];
        $this->tiktokPubBusca = '';
        $this->tiktokPubCategorias = [];
        $this->tiktokPubCategoria = [];
        $this->tiktokPubAtributos = [];
        $this->tiktokPubValores = [];
        $this->tiktokPubMedidas = [];
        $this->tiktokPubDiag = [];
        $this->tiktokPubTrocarCategoria = false;
    }

    /** Abre o formulário compacto do anúncio (Publicar/Editar) do produto da linha. Só leitura local + atributos em cache. */
    public function abrirAnuncioTiktok(int $productId): void
    {
        if (! $loja = $this->lojaTiktokAutorizada()) {
            return;
        }

        $link = \App\Models\LojaVirtualProduto::query()
            ->where('loja_virtual_id', $loja->getKey())
            ->where('product_id', $productId)
            ->first();

        if (! $link || $link->estaVinculadoExterno()) {
            $this->notificarPubTiktok('Salve a loja (F2) com este produto antes de publicar; produtos já vinculados à TikTok não são publicados de novo.', false);

            return;
        }

        $servico = app(LojaVirtualTiktokPublicacaoService::class);
        $this->resetarFormularioTiktok();
        TiktokMidiaTemporaria::limparAntigas(); // temporários esquecidos de outras sessões

        $this->tiktokPubEditando = $productId;
        $this->tiktokPubMedidas[$productId] = $servico->medidasDe($loja, $productId);
        $this->tiktokPubDiag = $servico->diagnosticar($loja, [$productId]) + $this->tiktokPubDiag; // aplica a categoria do grupo, se houver
        $this->carregarCategoriaDoProdutoTiktok($loja, $productId);
    }

    public function fecharAnuncioTiktok(): void
    {
        $this->resetarFormularioTiktok();
    }

    /** Zera só o estado do formulário (a seleção do lote e as pendências da lista continuam). */
    private function resetarFormularioTiktok(): void
    {
        $this->tiktokPubEditando = null;
        $this->tiktokPubAtributosDe = null;
        $this->tiktokPubLembrarGrupo = false;
        $this->tiktokPubBusca = '';
        $this->tiktokPubCategorias = [];
        $this->tiktokPubCategoria = [];
        $this->tiktokPubAtributos = [];
        $this->tiktokPubValores = [];
        $this->tiktokPubMedidas = [];
        $this->tiktokPubTrocarCategoria = false;
    }

    /** Dados do produto do formulário aberto (cabeçalho). Uma consulta local. */
    public function tiktokPubFormulario(): ?array
    {
        $loja = $this->tiktokPubEditando && $this->formId ? $this->findLojaVirtualAcessivel((int) $this->formId) : null;

        if (! $loja) {
            return null;
        }

        $produto = \App\Models\Product::query()->whereKey($this->tiktokPubEditando)->first(['id', 'codigo', 'descricao', 'grupo', 'foto_path']);
        $pub = \App\Models\LojaVirtualTiktokPublicacao::query()
            ->where('loja_virtual_id', $loja->getKey())
            ->where('product_id', $this->tiktokPubEditando)
            ->first(['situacao', 'erro', 'categoria_do_grupo']);

        $mapeamentoId = $produto && filled($produto->grupo)
            ? \App\Models\LojaVirtualTiktokGrupo::query()
                ->where('loja_virtual_id', $loja->getKey())
                ->where('grupo_chave', \App\Models\LojaVirtualTiktokGrupo::chave((string) $produto->grupo))
                ->value('id')
            : null;

        return $produto ? [
            'mapeamento_id' => $mapeamentoId ? (int) $mapeamentoId : null,
            'codigo' => (string) $produto->codigo,
            'descricao' => (string) $produto->descricao,
            'grupo' => (string) $produto->grupo,
            'tem_foto' => filled($produto->foto_path),
            'rotulo' => \App\Models\LojaVirtualTiktokPublicacao::rotulo($pub?->situacao),
            'erro' => (string) ($pub?->erro ?? ''),
            'categoria_do_grupo' => (bool) ($pub?->categoria_do_grupo ?? false),
        ] : null;
    }

    /**
     * Produtos candidatos (sem vínculo com a TikTok) para "Marcar todos". Uma consulta local.
     *
     * @return array{linhas: list<array<string, mixed>>, total: int}
     */
    public function tiktokPubLinhas(): array
    {
        $loja = $this->formId ? $this->findLojaVirtualAcessivel((int) $this->formId) : null;

        return $loja ? app(LojaVirtualTiktokPublicacaoService::class)->linhas($loja) : ['linhas' => [], 'total' => 0];
    }

    /**
     * Fotos/vídeo temporários escolhidos no computador, por produto (só os que têm arquivo; uma leitura
     * de pasta por render, sem consulta à TikTok). O envio dos arquivos é feito por
     * `public/js/erp-tiktok-midia.js` (blocos de 1 MB); aqui só se lista e se remove.
     *
     * @return array<int, array{fotos: list<array{arquivo: string, nome: string, tamanho: int}>, video: array{arquivo: string, nome: string, tamanho: int}|null}>
     */
    public function tiktokPubMidias(): array
    {
        $loja = $this->tiktokPubEditando && $this->formId ? $this->findLojaVirtualAcessivel((int) $this->formId) : null;

        if (! $loja || ! $loja->ehTiktokShop()) {
            return [];
        }

        $lojaId = (int) $loja->getKey();
        $mapa = [];

        foreach (Storage::disk('local')->directories('tiktok-midia/'.$lojaId) as $pasta) {
            $produtoId = (int) basename($pasta);
            $lista = $produtoId > 0 ? TiktokMidiaTemporaria::listar($lojaId, $produtoId) : null;

            if ($lista && ($lista['fotos'] !== [] || $lista['video'] !== null)) {
                $mapa[$produtoId] = [
                    'fotos' => array_map(static fn (array $f): array => ['arquivo' => $f['arquivo'], 'nome' => $f['nome'], 'tamanho' => $f['tamanho']], $lista['fotos']),
                    'video' => $lista['video'] ? ['arquivo' => $lista['video']['arquivo'], 'nome' => $lista['video']['nome'], 'tamanho' => $lista['video']['tamanho']] : null,
                ];
            }
        }

        return $mapa;
    }

    /** Remove uma foto/vídeo temporário escolhido (o original no computador não é tocado). */
    public function removerMidiaTiktok(int $productId, string $arquivo): void
    {
        if (! $loja = $this->lojaTiktokAutorizada(false)) {
            return;
        }

        TiktokMidiaTemporaria::remover((int) $loja->getKey(), $productId, $arquivo);
    }

    /** Apenas devolve a tela atualizada depois que o navegador termina de enviar os arquivos. */
    public function midiasTiktokAtualizadas(): void
    {
        // Sem corpo: a re-renderização do Livewire já lista os arquivos recebidos.
    }

    /** Esquece a categoria memorizada de um grupo (produtos já preenchidos continuam como estão). */
    public function esquecerGrupoTiktok(int $mapeamentoId): void
    {
        if (! $loja = $this->lojaTiktokAutorizada()) {
            return;
        }

        app(LojaVirtualTiktokPublicacaoService::class)->esquecerGrupo($loja, $mapeamentoId);
    }

    /** Marca/desmarca os produtos listados (a publicação continua exigindo a confirmação). */
    public function marcarTodosPubTiktok(bool $marcar): void
    {
        $this->tiktokPubSel = [];
        $this->tiktokPubDiag = [];

        if ($marcar) {
            foreach ($this->tiktokPubLinhas()['linhas'] as $l) {
                $this->tiktokPubSel[$l['product_id']] = true;
            }
        }
    }

    public function buscarCategoriasTiktok(): void
    {
        if (! $loja = $this->lojaTiktokAutorizada()) {
            return;
        }

        $r = app(LojaVirtualTiktokPublicacaoService::class)->buscarCategorias($loja, $this->tiktokPubBusca, $this->tiktokPubEditando);
        $this->receberCategorias($r);
    }

    public function sugerirCategoriaTiktok(): void
    {
        if (! $loja = $this->lojaTiktokAutorizada()) {
            return;
        }

        $ids = $this->tiktokPubEditando ? [$this->tiktokPubEditando] : $this->tiktokPubSelecionados();

        if ($ids === []) {
            $this->notificarPubTiktok('Abra o anúncio de um produto para a TikTok sugerir a categoria.', false);

            return;
        }

        $this->receberCategorias(app(LojaVirtualTiktokPublicacaoService::class)->sugerirCategoria($loja, $ids[0]));
    }

    public function escolherCategoriaTiktok(string $id): void
    {
        if (! $loja = $this->lojaTiktokAutorizada()) {
            return;
        }

        $escolhida = collect($this->tiktokPubCategorias)->firstWhere('id', $id);

        if (! $escolhida) {
            return;
        }

        $r = app(LojaVirtualTiktokPublicacaoService::class)->atributosObrigatorios($loja, $id, $escolhida['versao'] ?: null);

        if (! $r['ok']) {
            $this->notificarPubTiktok($r['message'], false);

            return;
        }

        // Guarda o caminho completo como nome (a mesma categoria aparece igual no formulário e na memória do grupo).
        $this->tiktokPubCategoria = ['id' => $escolhida['id'], 'nome' => $escolhida['caminho'] ?: $escolhida['nome'], 'versao' => $escolhida['versao']];
        $this->tiktokPubAtributos = $r['data']['atributos'];
        $this->tiktokPubValores = $this->tiktokPubEditando
            ? app(LojaVirtualTiktokPublicacaoService::class)->completarValores($this->tiktokPubEditando, $this->tiktokPubAtributos, [])
            : [];
        $this->tiktokPubCategorias = [];
    }

    /**
     * Abre o formulário de atributos obrigatórios da categoria JÁ definida do produto (própria ou do grupo),
     * para preencher os valores só deste produto. Usa o cache de atributos; não troca a categoria.
     */
    private function carregarCategoriaDoProdutoTiktok(\App\Models\LojaVirtual $loja, int $productId): void
    {
        $pub = \App\Models\LojaVirtualTiktokPublicacao::query()
            ->where('loja_virtual_id', $loja->getKey())
            ->where('product_id', $productId)
            ->first();

        if (! $pub || blank($pub->categoria_id)) {
            return; // sem categoria própria nem do grupo: o formulário pede a categoria
        }

        // A categoria já é do produto: aparece de imediato; os atributos vêm do cache (ou 1 chamada).
        $this->tiktokPubCategoria = ['id' => (string) $pub->categoria_id, 'nome' => (string) $pub->categoria_nome, 'versao' => (string) $pub->categoria_versao];
        $this->tiktokPubValores = collect((array) $pub->atributos)->map(static fn ($v): array => (array) $v)->all();
        $this->tiktokPubAtributosDe = $productId;

        $r = app(LojaVirtualTiktokPublicacaoService::class)->atributosObrigatorios($loja, (string) $pub->categoria_id, $pub->categoria_versao);

        if (! $r['ok']) {
            $this->notificarPubTiktok($r['message'], false);

            return;
        }

        $this->tiktokPubAtributos = $r['data']['atributos'];
        $this->tiktokPubValores = app(LojaVirtualTiktokPublicacaoService::class)->completarValores($productId, $this->tiktokPubAtributos, $this->tiktokPubValores);
    }

    public function trocarCategoriaTiktok(): void
    {
        $this->tiktokPubAtributosDe = null;
        $this->tiktokPubTrocarCategoria = true;
        $this->tiktokPubCategoria = [];
        $this->tiktokPubAtributos = [];
        $this->tiktokPubValores = [];
    }

    /** Salva o formulário do anúncio aberto (categoria, atributos, dimensões) sem publicar. */
    public function salvarAnuncioTiktok(): void
    {
        if (! $loja = $this->lojaTiktokAutorizada() or ! $this->tiktokPubEditando) {
            return;
        }

        $id = $this->tiktokPubEditando;
        $pendentes = $this->salvarEConferirTiktok($loja, [$id]);

        if ($pendentes === null) {
            return;
        }

        $this->recarregarFormularioTiktok($loja, $id);
        $this->notificarPubTiktok($pendentes === 0 ? 'Dados salvos. O produto está pronto para publicar.' : 'Dados salvos. Ainda falta: '.$this->pendenciasTexto($id).'.', $pendentes === 0);
    }

    /** Salva e cria na TikTok o anúncio do formulário aberto. Só roda com o clique de confirmação. */
    public function publicarAnuncioTiktok(): void
    {
        if (! $loja = $this->lojaTiktokAutorizada() or ! $this->tiktokPubEditando) {
            return;
        }

        $id = $this->tiktokPubEditando;
        $pendentes = $this->salvarEConferirTiktok($loja, [$id]);

        if ($pendentes === null) {
            return;
        }

        if ($pendentes > 0) {
            $this->recarregarFormularioTiktok($loja, $id);
            $this->notificarPubTiktok('Ainda falta: '.$this->pendenciasTexto($id).'.', false);

            return;
        }

        $r = app(LojaVirtualTiktokPublicacaoService::class)->publicar($loja, [$id]);
        $this->notificarPubTiktok($r['message'], $r['ok']);

        unset($this->tiktokPubSel[$id], $this->tiktokPubDiag[$id]);
        $this->resetarFormularioTiktok();
    }

    /** Publicação em lote: cria na TikTok os produtos marcados na lista que já estão prontos. */
    public function publicarProdutosTiktok(): void
    {
        if (! $loja = $this->lojaTiktokAutorizada()) {
            return;
        }

        $this->resetarFormularioTiktok(); // o lote nunca herda categoria/atributos de um formulário aberto
        $ids = $this->tiktokPubSelecionados();

        if ($ids === []) {
            $this->notificarPubTiktok('Marque na lista os produtos que deseja publicar.', false);

            return;
        }

        $pendentes = $this->salvarEConferirTiktok($loja, $ids);

        if ($pendentes === null) {
            return;
        }

        $prontos = array_values(array_filter($ids, fn (int $id): bool => ($this->tiktokPubDiag[$id]['bloqueios'] ?? ['x']) === [] && ($this->tiktokPubDiag[$id]['campos'] ?? ['x']) === []));

        if ($prontos === []) {
            $this->notificarPubTiktok('Nenhum produto marcado está pronto: use "Editar" na linha para completar os dados.', false);

            return;
        }

        $r = app(LojaVirtualTiktokPublicacaoService::class)->publicar($loja, $prontos);

        $mensagem = $r['message'].($pendentes > 0 ? ' '.$pendentes.' produto(s) aguardam dados (veja "Faltam" na lista).' : '');
        $this->notificarPubTiktok($mensagem, $r['ok']);

        foreach ($prontos as $id) {
            unset($this->tiktokPubSel[$id], $this->tiktokPubDiag[$id]);
        }
    }

    /** Recarrega do banco local o que o formulário mostra (categoria, atributos em cache, dimensões). */
    private function recarregarFormularioTiktok(\App\Models\LojaVirtual $loja, int $productId): void
    {
        $this->tiktokPubCategoria = [];
        $this->tiktokPubAtributos = [];
        $this->tiktokPubValores = [];
        $this->tiktokPubAtributosDe = null;
        $this->tiktokPubTrocarCategoria = false;
        $this->tiktokPubMedidas[$productId] = app(LojaVirtualTiktokPublicacaoService::class)->medidasDe($loja, $productId);
        $this->carregarCategoriaDoProdutoTiktok($loja, $productId);
    }

    private function pendenciasTexto(int $productId): string
    {
        $d = $this->tiktokPubDiag[$productId] ?? ['bloqueios' => [], 'campos' => []];
        $rotulos = ['categoria' => 'categoria', 'atributos' => 'atributos', 'peso' => 'peso', 'dimensoes' => 'dimensões'];

        return implode('; ', array_merge(
            array_map(static fn (string $c): string => $rotulos[$c] ?? $c, $d['campos']),
            $d['bloqueios'],
        ));
    }

    /** Consulta a situação (Em análise → Publicado/Erro) dos produtos já enviados. */
    public function atualizarSituacaoTiktok(): void
    {
        if (! $loja = $this->lojaTiktokAutorizada()) {
            return;
        }

        $r = app(LojaVirtualTiktokPublicacaoService::class)->atualizarSituacoes($loja, incluirPublicados: true);
        $this->notificarPubTiktok($r['message'], $r['ok']);
    }

    /**
     * @param  list<int>  $ids
     * @return int|null  quantidade de produtos com pendência (null = parou por erro já notificado)
     */
    private function salvarEConferirTiktok(\App\Models\LojaVirtual $loja, array $ids): ?int
    {
        $servico = app(LojaVirtualTiktokPublicacaoService::class);

        if (filled($this->tiktokPubCategoria['id'] ?? null)) {
            $atributos = [];
            $faltando = [];

            foreach ($this->tiktokPubAtributos as $attr) {
                $v = (array) ($this->tiktokPubValores[$attr['id']] ?? []);
                $valorId = trim((string) ($v['id'] ?? ''));
                $valorNome = trim((string) ($v['name'] ?? ''));

                if ($valorId !== '') {
                    $atributos[$attr['id']] = ['id' => $valorId];
                } elseif ($valorNome !== '' && ! empty($attr['personalizavel'])) {
                    $atributos[$attr['id']] = ['name' => $valorNome];
                } else {
                    $faltando[] = (string) $attr['nome'];
                }
            }

            if ($faltando !== []) {
                $this->notificarPubTiktok('Preencha os atributos obrigatórios da categoria: '.implode(', ', $faltando).'.', false);

                return null;
            }

            // Atributos de um produto só: grava só os atributos dele (a categoria não muda).
            // (Sem atributos carregados — falha de consulta ou categoria sem obrigatórios — nada é regravado.)
            $r = $this->tiktokPubAtributosDe
                ? ($this->tiktokPubAtributos === [] ? ['ok' => true, 'message' => '', 'data' => []] : $servico->salvarDados($loja, [$this->tiktokPubAtributosDe], ['atributos' => $atributos]))
                : $servico->salvarDados($loja, $ids, [
                    'categoria_id' => $this->tiktokPubCategoria['id'],
                    'categoria_nome' => $this->tiktokPubCategoria['nome'] ?? '',
                    'categoria_versao' => $this->tiktokPubCategoria['versao'] ?? null,
                    'atributos' => $atributos,
                    'lembrar_grupo' => $this->tiktokPubLembrarGrupo,
                ]);

            if (! $r['ok']) {
                $this->notificarPubTiktok($r['message'], false);

                return null;
            }

            if (($r['data']['grupos'] ?? []) !== []) {
                $this->notificarPubTiktok('Categoria memorizada para o(s) grupo(s): '.implode(', ', $r['data']['grupos']).'. Os próximos produtos desses grupos já virão com ela.', true);
            }

            $this->tiktokPubCategoria = [];
            $this->tiktokPubAtributos = [];
            $this->tiktokPubValores = [];
            $this->tiktokPubTrocarCategoria = false;
            $this->tiktokPubAtributosDe = null;
        }

        foreach ($ids as $id) {
            $m = (array) ($this->tiktokPubMedidas[$id] ?? []);
            $campos = array_filter([
                'peso_kg' => $m['peso'] ?? null,
                'comprimento_cm' => $m['c'] ?? null,
                'largura_cm' => $m['l'] ?? null,
                'altura_cm' => $m['a'] ?? null,
            ], static fn ($v): bool => trim((string) $v) !== '');

            if ($campos !== []) {
                $servico->salvarDados($loja, [$id], $campos);
            }
        }

        $this->tiktokPubDiag = $servico->diagnosticar($loja, $ids);

        return count(array_filter($this->tiktokPubDiag, static fn (array $d): bool => $d['bloqueios'] !== [] || $d['campos'] !== []));
    }

    /** @return list<int> */
    private function tiktokPubSelecionados(): array
    {
        return array_values(array_map('intval', array_keys(array_filter($this->tiktokPubSel))));
    }

    /**
     * @param  array{ok: bool, message: string, data: array<string, mixed>}  $r
     */
    private function receberCategorias(array $r): void
    {
        if (! $r['ok']) {
            $this->tiktokPubCategorias = [];
            $this->notificarPubTiktok($r['message'], false);

            return;
        }

        $versao = (string) ($r['data']['versao'] ?? '');
        $this->tiktokPubCategorias = array_map(
            static fn (array $c): array => ['id' => $c['id'], 'nome' => $c['nome'], 'caminho' => (string) ($c['caminho'] ?? ''), 'versao' => $versao],
            $r['data']['categorias'],
        );
    }

    private function notificarPubTiktok(string $mensagem, bool $ok): void
    {
        $n = Notification::make()->title('TikTok Shop')->body($mensagem);
        $ok ? $n->success() : $n->warning();
        $n->send();
    }
}

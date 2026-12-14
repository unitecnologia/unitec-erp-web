<?php

namespace App\Support\TikTokShop;

use App\Models\LojaVirtual;
use App\Models\LojaVirtualProduto;
use App\Models\LojaVirtualTiktok;
use App\Models\LojaVirtualTiktokGrupo;
use App\Models\LojaVirtualTiktokPublicacao;
use App\Models\Product;
use App\Support\Erp\EstoqueReservaService;
use App\Support\Erp\LojaVirtual\LojaVirtualPrecoResolver;
use App\Support\Erp\ProductEstoqueSaldoService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Publicação de produtos do ERP na TikTok Shop (Create Product 202309).
 *
 * - Nada é criado sem confirmação: só os produtos que o usuário seleciona e confirma na tela.
 * - Reaproveita o cadastro: título, descrição, foto, código de barras, peso, preço (tabela da loja) e
 *   estoque disponível (saldo − reservas). SKU do vendedor = código interno do ERP.
 * - Só pede o que a TikTok exige e o cadastro não tem: categoria, atributos obrigatórios e dimensões.
 * - Sem anúncio duplicado: confere o SKU na TikTok antes de criar, envia idempotency_key estável por
 *   produto (reutilizada em nova tentativa sem resposta) e external_product_id.
 * - Após criar, vincula os IDs retornados (mesmo vínculo da sincronização de preço/estoque).
 *
 * Retornos: ['ok' => bool, 'message' => string, 'data' => array].
 */
final class LojaVirtualTiktokPublicacaoService
{
    private const API = '/product/202309';

    private const ESTOQUE_MAXIMO = 99999;

    /** Regiões em que a árvore de categorias é a v2 (7 níveis); nas demais, v1. Corrigido sozinho se a TikTok recusar. */
    private const REGIOES_V2 = ['US', 'GB', 'DE', 'ES', 'FR', 'IE', 'IT', 'SG', 'MY', 'PH', 'TH', 'VN', 'ID'];

    /** Códigos da TikTok: versão da árvore de categorias incorreta para a loja. */
    private const CODIGOS_VERSAO_CATEGORIA = [12052217, 12052230];

    private const CODIGO_EXTERNAL_ID_DUPLICADO = 12052996;

    private const CODIGO_IMAGEM_INEXISTENTE = 12052722;

    private const COLUNAS_PRODUTO = [
        'id', 'codigo', 'codigo_barras', 'referencia', 'descricao', 'unidade',
        'marca', 'grupo', 'ativo', 'foto_path', 'usa_tab_preco', 'preco_venda',
        'preco_atacado', 'preco_especial', 'estoque', 'peso_kg', 'altura_cm', 'largura_cm', 'comprimento_cm', 'info_adicionais', 'updated_at',
    ];

    public function __construct(
        private readonly TiktokApiClient $cliente,
        private readonly LojaVirtualPrecoResolver $precos,
        private readonly ProductEstoqueSaldoService $saldos,
        private readonly EstoqueReservaService $reservas,
        private readonly LojaVirtualTiktokProdutosService $produtos,
    ) {}

    // ------------------------------------------------------------------ tela (leitura local)

    /**
     * Produtos da loja ainda sem vínculo com a TikTok (candidatos à publicação). Uma consulta.
     *
     * @return array{linhas: list<array<string, mixed>>, total: int}
     */
    public function linhas(LojaVirtual $loja, int $limite = 100): array
    {
        $base = DB::table('loja_virtual_produtos as lvp')
            ->join('products as p', 'p.id', '=', 'lvp.product_id')
            ->leftJoin('loja_virtual_tiktok_publicacoes as pub', function ($j): void {
                $j->on('pub.product_id', '=', 'lvp.product_id')->on('pub.loja_virtual_id', '=', 'lvp.loja_virtual_id');
            })
            ->where('lvp.loja_virtual_id', $loja->getKey())
            ->where('lvp.ativo', true)
            ->whereNull('lvp.externo_sku_id')
            ->where('p.ativo', true);

        $total = (clone $base)->count();
        $mapa = $this->mapeamentosDeGrupo($loja);

        $linhas = $base
            ->orderBy('p.descricao')
            ->limit(max(1, $limite))
            ->get([
                'p.id as product_id', 'p.codigo', 'p.descricao',
                'p.grupo', 'pub.situacao', 'pub.erro', 'pub.categoria_id', 'pub.categoria_nome', 'pub.categoria_do_grupo',
                'pub.peso_kg', 'pub.comprimento_cm', 'pub.largura_cm', 'pub.altura_cm',
                'p.comprimento_cm as prod_comprimento_cm', 'p.largura_cm as prod_largura_cm', 'p.altura_cm as prod_altura_cm',
            ])
            ->map(function (object $r) use ($mapa): array {
                // Categoria da publicação; na falta, a memorizada para o grupo do produto (leitura local, sem API).
                $doGrupo = $mapa[LojaVirtualTiktokGrupo::chave($r->grupo)] ?? null;
                $propria = filled($r->categoria_id);
                $categoria = $propria ? (string) $r->categoria_nome : (string) ($doGrupo['categoria_nome'] ?? '');

                return [
                'product_id' => (int) $r->product_id,
                'codigo' => (string) $r->codigo,
                'descricao' => (string) $r->descricao,
                'grupo' => (string) $r->grupo,
                'situacao' => (string) ($r->situacao ?? LojaVirtualTiktokPublicacao::NAO_PUBLICADO),
                'rotulo' => LojaVirtualTiktokPublicacao::rotulo($r->situacao ?? null),
                'erro' => (string) ($r->erro ?? ''),
                'categoria' => $categoria,
                'categoria_do_grupo' => $categoria !== '' && (! $propria || (bool) $r->categoria_do_grupo),
                'peso' => $r->peso_kg !== null ? rtrim(rtrim((string) $r->peso_kg, '0'), '.') : '',
                // Dimensão da publicação; na falta, a do cadastro do produto (cm inteiros, como a TikTok exige).
                'c' => self::medidaTexto(self::dimensaoCm($r->comprimento_cm, $r->prod_comprimento_cm)),
                'l' => self::medidaTexto(self::dimensaoCm($r->largura_cm, $r->prod_largura_cm)),
                'a' => self::medidaTexto(self::dimensaoCm($r->altura_cm, $r->prod_altura_cm)),
                ];
            })
            ->all();

        return ['linhas' => $linhas, 'total' => $total, 'mapeamentos' => array_values($mapa)];
    }

    /**
     * Peso e dimensões já gravados na publicação (ou, na falta, as do cadastro) para preencher o formulário.
     *
     * @return array{peso: string, c: string, l: string, a: string}
     */
    public function medidasDe(LojaVirtual $loja, int $productId): array
    {
        $produto = Product::query()->whereKey($productId)->first(['id', 'peso_kg', 'comprimento_cm', 'largura_cm', 'altura_cm']);
        $pub = LojaVirtualTiktokPublicacao::query()
            ->where('loja_virtual_id', $loja->getKey())
            ->where('product_id', $productId)
            ->first(['peso_kg', 'comprimento_cm', 'largura_cm', 'altura_cm']);

        $peso = $produto ? $this->pesoKg($produto, $pub) : 0.0;

        return [
            'peso' => $peso > 0 ? rtrim(rtrim(number_format($peso, 3, '.', ''), '0'), '.') : '',
            'c' => self::medidaTexto(self::dimensaoCm($pub?->comprimento_cm, $produto?->comprimento_cm)),
            'l' => self::medidaTexto(self::dimensaoCm($pub?->largura_cm, $produto?->largura_cm)),
            'a' => self::medidaTexto(self::dimensaoCm($pub?->altura_cm, $produto?->altura_cm)),
        ];
    }

    // ------------------------------------------------------------------ grupo do ERP → categoria da TikTok

    /**
     * Categorias memorizadas por grupo nesta loja (uma consulta local, tabela pequena).
     *
     * @return array<string, array{id: int, grupo: string, categoria_id: string, categoria_nome: string, categoria_versao: ?string, atributos: array<string, mixed>}>  por chave do grupo
     */
    public function mapeamentosDeGrupo(LojaVirtual $loja): array
    {
        return LojaVirtualTiktokGrupo::query()
            ->where('loja_virtual_id', $loja->getKey())
            ->orderBy('grupo')
            ->get()
            ->mapWithKeys(static fn (LojaVirtualTiktokGrupo $g): array => [(string) $g->grupo_chave => [
                'id' => (int) $g->getKey(),
                'grupo' => (string) $g->grupo,
                'categoria_id' => (string) $g->categoria_id,
                'categoria_nome' => (string) $g->categoria_nome,
                'categoria_versao' => $g->categoria_versao,
                'atributos' => (array) $g->atributos,
            ]])
            ->all();
    }

    /** Esquece a categoria memorizada de um grupo (os produtos já preenchidos continuam como estão). */
    public function esquecerGrupo(LojaVirtual $loja, int $mapeamentoId): bool
    {
        return LojaVirtualTiktokGrupo::query()
            ->where('loja_virtual_id', $loja->getKey())
            ->whereKey($mapeamentoId)
            ->delete() > 0;
    }

    /**
     * Memoriza SÓ a categoria para os grupos dos produtos indicados. Valores de atributos (marca, volume,
     * tamanho...) são específicos de cada produto e nunca são memorizados nem replicados pelo grupo.
     *
     * @param  list<int>  $productIds
     * @return list<string>  nomes dos grupos memorizados
     */
    private function memorizarGrupos(LojaVirtual $loja, array $productIds, array $dados): array
    {
        $grupos = Product::query()->whereIn('id', $productIds)->pluck('grupo')
            ->map(static fn ($g): string => trim((string) $g))
            ->filter(static fn (string $g): bool => $g !== '')
            ->unique(static fn (string $g): string => LojaVirtualTiktokGrupo::chave($g))
            ->values()
            ->all();

        foreach ($grupos as $grupo) {
            LojaVirtualTiktokGrupo::query()->updateOrCreate(
                ['loja_virtual_id' => $loja->getKey(), 'grupo_chave' => LojaVirtualTiktokGrupo::chave($grupo)],
                [
                    'grupo' => Str::limit($grupo, 191, ''),
                    'categoria_id' => $dados['categoria_id'],
                    'categoria_nome' => $dados['categoria_nome'] ?? null,
                    'categoria_versao' => $dados['categoria_versao'] ?? null,
                    'atributos' => null,
                ],
            );
        }

        return $grupos;
    }

    /**
     * Preenche, nos produtos sem categoria própria, a categoria memorizada para o grupo (local, sem API).
     * Produtos já enviados à TikTok não são tocados; a categoria escolhida à mão para o produto tem prioridade.
     *
     * @param  array<int, Product>  $produtos
     * @param  array<int, LojaVirtualTiktokPublicacao>  $pubs
     * @return array<int, LojaVirtualTiktokPublicacao>
     */
    private function aplicarCategoriasDosGrupos(LojaVirtual $loja, array $produtos, array $pubs): array
    {
        $mapa = $this->mapeamentosDeGrupo($loja);

        if ($mapa === []) {
            return $pubs;
        }

        foreach ($produtos as $id => $produto) {
            $m = $mapa[LojaVirtualTiktokGrupo::chave($produto->grupo)] ?? null;
            $pub = $pubs[$id] ?? null;

            if ($m === null || in_array($pub?->situacao, [LojaVirtualTiktokPublicacao::EM_ANALISE, LojaVirtualTiktokPublicacao::PUBLICADO], true)) {
                continue;
            }

            $semCategoria = blank($pub?->categoria_id);
            $desatualizada = $pub !== null && (bool) $pub->categoria_do_grupo && (string) $pub->categoria_id !== $m['categoria_id'];

            if (! $semCategoria && ! $desatualizada) {
                continue;
            }

            $pub ??= $this->publicacao($loja, (int) $id);
            $pub->forceFill([
                'categoria_id' => $m['categoria_id'],
                'categoria_nome' => $m['categoria_nome'] !== '' ? $m['categoria_nome'] : null,
                'categoria_versao' => $m['categoria_versao'],
                'categoria_do_grupo' => true,
                'atributos' => null, // a categoria mudou (ou é nova): atributos são sempre informados por produto
            ])->save();
            $pubs[$id] = $pub;
        }

        return $pubs;
    }

    /**
     * Situação de publicação por produto da loja (uma consulta), para o grid.
     *
     * @return array<int, array{situacao: string, rotulo: string, erro: string}>
     */
    public function situacoes(LojaVirtual $loja): array
    {
        return LojaVirtualTiktokPublicacao::query()
            ->where('loja_virtual_id', $loja->getKey())
            ->get(['product_id', 'situacao', 'erro'])
            ->mapWithKeys(static fn (LojaVirtualTiktokPublicacao $p): array => [(int) $p->product_id => [
                'situacao' => (string) $p->situacao,
                'rotulo' => LojaVirtualTiktokPublicacao::rotulo($p->situacao),
                'erro' => (string) $p->erro,
            ]])
            ->all();
    }

    /**
     * Confere localmente (sem chamar a TikTok) o que falta em cada produto.
     *
     * @param  list<int>  $productIds
     * @return array<int, array{bloqueios: list<string>, campos: list<string>}> campos: categoria | peso | dimensoes
     */
    public function diagnosticar(LojaVirtual $loja, array $productIds): array
    {
        $contexto = $this->carregarContexto($loja, $productIds);
        $saida = [];

        foreach ($contexto['ids'] as $id) {
            $produto = $contexto['produtos'][$id] ?? null;

            if (! $produto) {
                $saida[$id] = ['bloqueios' => ['Produto não encontrado.'], 'campos' => []];

                continue;
            }

            $av = $this->avaliar($produto, $contexto['pubs'][$id] ?? null, $contexto['precos'][$id], $contexto['disponiveis'][$id]);
            $saida[$id] = ['bloqueios' => $av['bloqueios'], 'campos' => $av['campos']];
        }

        return $saida;
    }

    // ------------------------------------------------------------------ dados exigidos pela TikTok

    /**
     * Categorias folha disponíveis para a loja (Get Categories). Chamada só quando o usuário busca.
     *
     * @return array{ok: bool, message: string, data: array{categorias: list<array{id: string, nome: string}>, versao: string}}
     */
    public function buscarCategorias(LojaVirtual $loja, string $palavra, ?int $productId = null): array
    {
        $vinculo = $this->vinculoPronto($loja);

        if (is_string($vinculo)) {
            return $this->falha($vinculo);
        }

        $palavra = trim($palavra);

        if (mb_strlen($palavra) < 3) {
            return $this->falha('Digite ao menos 3 letras para buscar a categoria.');
        }

        $versao = '';
        $r = $this->comVersaoCategoria($vinculo, function (string $v) use ($vinculo, $palavra, &$versao): array {
            $versao = $v;

            return $this->cliente->executar($vinculo, 'GET', self::API.'/categories', ['keyword' => $palavra, 'category_version' => $v]);
        });

        if (! $r['ok']) {
            return $this->falha($r['message']);
        }

        // A própria resposta traz os ancestrais (id, parent_id, nome): o caminho sai dela, sem outra chamada.
        $todas = (array) ($r['data']['categories'] ?? []);
        $mapa = [];

        foreach ($todas as $c) {
            if (is_array($c) && filled($c['id'] ?? null)) {
                $mapa[(string) $c['id']] = ['pai' => (string) ($c['parent_id'] ?? '0'), 'nome' => trim((string) ($c['local_name'] ?? $c['id']))];
            }
        }

        $categorias = [];

        foreach ($todas as $c) {
            if (! is_array($c) || ! filled($c['id'] ?? null) || empty($c['is_leaf'])) {
                continue;
            }

            $permissoes = array_map('strval', (array) ($c['permission_statuses'] ?? []));

            if ($permissoes !== [] && ! in_array('AVAILABLE', $permissoes, true)) {
                continue;
            }

            $nomes = self::caminhoCategoria((string) $c['id'], $mapa);
            $categorias[(string) $c['id']] = [
                'id' => (string) $c['id'],
                'nome' => Str::limit(end($nomes) ?: (string) $c['id'], 150, ''),
                'caminho' => self::textoCaminho($nomes),
                'pais' => array_slice($nomes, 0, -1),
            ];
        }

        $categorias = array_slice($this->ordenarCategorias(array_values($categorias), $palavra, $productId), 0, 40);

        return $categorias === []
            ? $this->falha('Nenhuma categoria disponível encontrada para "'.Str::limit($palavra, 40, '').'".')
            : $this->sucesso(count($categorias).' categoria(s) encontrada(s).', ['categorias' => $this->semPais($categorias), 'versao' => $versao]);
    }

    /**
     * Nomes da raiz até a categoria, seguindo `parent_id` no mapa já recebido (no máximo 8 níveis).
     *
     * @param  array<string, array{pai: string, nome: string}>  $mapa
     * @return list<string>
     */
    private static function caminhoCategoria(string $id, array $mapa): array
    {
        $nomes = [];
        $visitados = [];

        while (isset($mapa[$id]) && ! isset($visitados[$id]) && count($nomes) < 8) {
            $visitados[$id] = true;
            array_unshift($nomes, $mapa[$id]['nome']);
            $id = $mapa[$id]['pai'];
        }

        return $nomes;
    }

    /** @param  list<string>  $nomes */
    private static function textoCaminho(array $nomes): string
    {
        $texto = implode(' › ', array_filter($nomes, static fn (string $n): bool => $n !== ''));

        return mb_strlen($texto) > 160 ? '…'.mb_substr($texto, -159) : $texto;
    }

    /**
     * Categorias mais específicas primeiro: palavra buscada no nome da folha, palavras do produto
     * (descrição e grupo do ERP) no nome/caminho e, a igualdade, a mais profunda. Só dados locais.
     *
     * @param  list<array{id: string, nome: string, caminho: string, pais: list<string>}>  $categorias
     * @return list<array{id: string, nome: string, caminho: string, pais: list<string>}>
     */
    private function ordenarCategorias(array $categorias, string $palavra, ?int $productId): array
    {
        $produto = $productId ? Product::query()->whereKey($productId)->first(['id', 'descricao', 'grupo']) : null;
        $tokensBusca = self::tokensCategoria($palavra);
        $tokensProduto = $produto ? self::tokensCategoria(trim((string) $produto->descricao.' '.(string) $produto->grupo)) : [];

        $pontos = static function (array $c) use ($tokensBusca, $tokensProduto): float {
            $folha = self::tokensCategoria($c['nome']);
            $pais = self::tokensCategoria(implode(' ', $c['pais']));
            $total = 0.0;

            foreach ($tokensBusca as $t) {
                $total += (self::contem($folha, $t) ? 10 : 0) + (self::contem($pais, $t) ? 2 : 0);
            }

            foreach ($tokensProduto as $t) {
                // Grupo/descrição batendo com o nome da categoria e/ou com o ramo da árvore (ex.: "bebidas" em Alimentos e bebidas › Bebidas).
                $total += (self::contem($folha, $t) ? 4 : 0) + (self::contem($pais, $t) ? 3 : 0);
            }

            return $total + 2 * count($c['pais']); // mais profunda = mais específica
        };

        $pontuacao = array_map($pontos, $categorias);
        $indices = array_keys($categorias);
        usort($indices, static fn (int $a, int $b): int => $pontuacao[$b] <=> $pontuacao[$a] ?: $a <=> $b); // empate: ordem da TikTok

        return array_map(static fn (int $i): array => $categorias[$i], $indices);
    }

    /** @return list<string> palavras normalizadas (sem acento, 3+ letras, sem conectivos) */
    private static function tokensCategoria(string $texto): array
    {
        $parada = ['para', 'com', 'sem', 'por', 'dos', 'das', 'uma', 'uns', 'the', 'and', 'ml', 'lts', 'pet', 'cx', 'und', 'unid'];
        $palavras = preg_split('/[^a-z]+/', Str::lower(Str::ascii($texto)), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_filter(
            $palavras,
            static fn (string $p): bool => strlen($p) >= 3 && ! in_array($p, $parada, true),
        )));
    }

    /** Palavra presente na lista, tolerando plural/gênero (mesmo radical de 5 letras). @param list<string> $lista */
    private static function contem(array $lista, string $palavra): bool
    {
        $radical = substr($palavra, 0, 5);

        foreach ($lista as $p) {
            if ($p === $palavra || (strlen($radical) >= 5 && str_starts_with($p, $radical))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array{id: string, nome: string, caminho: string, pais: list<string>}>  $categorias
     * @return list<array{id: string, nome: string, caminho: string}>
     */
    private function semPais(array $categorias): array
    {
        return array_map(static fn (array $c): array => ['id' => $c['id'], 'nome' => $c['nome'], 'caminho' => $c['caminho']], $categorias);
    }

    /**
     * Categoria sugerida pela TikTok (Recommend Category) a partir do título/descrição do produto.
     *
     * @return array{ok: bool, message: string, data: array{categorias: list<array{id: string, nome: string}>, versao: string}}
     */
    public function sugerirCategoria(LojaVirtual $loja, int $productId): array
    {
        $vinculo = $this->vinculoPronto($loja);

        if (is_string($vinculo)) {
            return $this->falha($vinculo);
        }

        $produto = Product::query()->whereKey($productId)->first(self::COLUNAS_PRODUTO);

        if (! $produto || trim((string) $produto->descricao) === '') {
            return $this->falha('Produto sem descrição para sugerir categoria.');
        }

        $versao = '';
        $r = $this->comVersaoCategoria($vinculo, function (string $v) use ($vinculo, $produto, &$versao): array {
            $versao = $v;

            return $this->cliente->executar($vinculo, 'POST', self::API.'/categories/recommend', [], [
                'product_title' => self::titulo($produto),
                'description' => self::descricaoHtml($produto),
                'category_version' => $v,
            ]);
        });

        if (! $r['ok']) {
            return $this->falha($r['message']);
        }

        // A recomendação já vem como cadeia (raiz → folha): o caminho sai da mesma resposta.
        $cadeia = array_values(array_filter((array) ($r['data']['categories'] ?? []), static fn ($c): bool => is_array($c) && filled($c['id'] ?? null)));
        usort($cadeia, static fn (array $a, array $b): int => (int) ($a['level'] ?? 0) <=> (int) ($b['level'] ?? 0));
        $nomes = array_map(static fn (array $c): string => trim((string) ($c['name'] ?? $c['id'])), $cadeia);
        $categorias = [];

        foreach ($cadeia as $i => $c) {
            if (! empty($c['is_leaf'])) {
                $categorias[] = [
                    'id' => (string) $c['id'],
                    'nome' => Str::limit($nomes[$i], 150, ''),
                    'caminho' => self::textoCaminho(array_slice($nomes, 0, $i + 1)),
                ];
            }
        }

        if ($categorias === [] && filled($r['data']['leaf_category_id'] ?? null)) {
            $categorias[] = ['id' => (string) $r['data']['leaf_category_id'], 'nome' => 'Categoria '.$r['data']['leaf_category_id'], 'caminho' => 'Categoria '.$r['data']['leaf_category_id']];
        }

        return $categorias === []
            ? $this->falha('A TikTok não sugeriu categoria para este produto. Busque pelo nome.')
            : $this->sucesso('Categoria sugerida pela TikTok.', ['categorias' => $categorias, 'versao' => $versao]);
    }

    /**
     * Atributos de produto OBRIGATÓRIOS da categoria (Get Attributes), com os valores aceitos.
     * Cache curto: vários produtos da mesma categoria custam uma chamada só.
     *
     * @return array{ok: bool, message: string, data: array{atributos: list<array<string, mixed>>}}
     */
    public function atributosObrigatorios(LojaVirtual $loja, string $categoriaId, ?string $versao = null): array
    {
        $vinculo = $this->vinculoPronto($loja);

        if (is_string($vinculo)) {
            return $this->falha($vinculo);
        }

        $categoriaId = trim($categoriaId);

        if ($categoriaId === '') {
            return $this->falha('Escolha a categoria primeiro.');
        }

        $versao = in_array($versao, ['v1', 'v2'], true) ? $versao : $this->versaoCategorias($vinculo);
        $chave = 'tiktok:attrs:'.$vinculo->getKey().':'.$categoriaId.':'.$versao;
        $guardado = Cache::get($chave);

        if (is_array($guardado)) {
            return $this->sucesso('OK', ['atributos' => self::traduzirAtributos($guardado)]);
        }

        $r = $this->cliente->executar($vinculo, 'GET', self::API.'/categories/'.rawurlencode($categoriaId).'/attributes', ['category_version' => $versao]);

        if (! $r['ok']) {
            return $this->falha($r['message']);
        }

        $atributos = [];

        foreach ((array) ($r['data']['attributes'] ?? []) as $a) {
            if (! is_array($a) || ! filled($a['id'] ?? null) || strtoupper((string) ($a['type'] ?? '')) !== 'PRODUCT_PROPERTY') {
                continue;
            }

            // A TikTok grafa o campo como "is_requried" na documentação; aceita as duas grafias.
            // Só vale o booleano verdadeiro (a API manda true/false; "false" em texto não pode contar como obrigatório).
            if (! filter_var($a['is_requried'] ?? false, FILTER_VALIDATE_BOOLEAN) && ! filter_var($a['is_required'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                continue;
            }

            $valores = [];

            foreach (array_slice((array) ($a['values'] ?? []), 0, 300) as $v) {
                if (is_array($v) && filled($v['id'] ?? null)) {
                    $valores[] = ['id' => (string) $v['id'], 'nome' => Str::limit(trim((string) ($v['name'] ?? $v['id'])), 80, '')];
                }
            }

            $atributos[] = [
                'id' => (string) $a['id'],
                'nome' => Str::limit(trim((string) ($a['name'] ?? $a['id'])), 80, ''),
                'personalizavel' => ! empty($a['is_customizable']),
                'valores' => $valores,
            ];
        }

        Cache::put($chave, $atributos, now()->addMinutes(15)); // guarda os nomes originais da TikTok

        return $this->sucesso('OK', ['atributos' => self::traduzirAtributos($atributos)]);
    }

    /**
     * Nomes em português só para exibição: `id` do atributo e `id` dos valores (os da API) não mudam.
     * `nome_original` guarda o nome da TikTok; `tipo` marca código de barras / marca / ingredientes.
     *
     * @param  list<array<string, mixed>>  $atributos
     * @return list<array<string, mixed>>
     */
    public static function traduzirAtributos(array $atributos): array
    {
        return array_map(static function (array $a): array {
            $original = (string) ($a['nome_original'] ?? $a['nome']);
            $a['nome_original'] = $original;
            $a['nome'] = TiktokAtributosPt::nome($original);
            $a['tipo'] = TiktokAtributosPt::tipo($original);
            $a['valores'] = array_map(static fn (array $v): array => ['id' => $v['id'], 'nome' => TiktokAtributosPt::valor((string) $v['nome'])], (array) ($a['valores'] ?? []));

            return $a;
        }, $atributos);
    }

    /**
     * Valores que o cadastro do produto já tem para os atributos da categoria (só os que a TikTok aceita):
     * código de barras válido (UPC/EAN/GTIN) e marca. Ingredientes e demais atributos continuam sendo pedidos.
     *
     * @param  list<array<string, mixed>>  $atributos  já traduzidos (com `tipo`)
     * @return array<string, array{id?: string, name?: string}>  atributo => valor
     */
    public static function valoresDoCadastro(array $atributos, Product $produto): array
    {
        $saida = [];
        $barras = self::identificador($produto->codigo_barras)['code'] ?? null;
        $marca = trim((string) $produto->marca);

        foreach ($atributos as $a) {
            $tipo = $a['tipo'] ?? null;
            $texto = match ($tipo) {
                TiktokAtributosPt::TIPO_CODIGO_BARRAS => $barras,
                TiktokAtributosPt::TIPO_MARCA => $marca !== '' ? $marca : null,
                default => null,
            };

            if ($texto === null) {
                continue;
            }

            foreach ((array) ($a['valores'] ?? []) as $v) {
                if (TiktokAtributosPt::normalizar((string) $v['nome']) === TiktokAtributosPt::normalizar($texto)) {
                    $saida[(string) $a['id']] = ['id' => (string) $v['id']];

                    continue 2;
                }
            }

            if (! empty($a['personalizavel'])) {
                $saida[(string) $a['id']] = ['name' => mb_substr($texto, 0, 200)];
            }
        }

        return $saida;
    }

    /**
     * Completa com o cadastro do produto os valores ainda vazios do formulário (nunca sobrescreve o que o usuário já informou).
     *
     * @param  list<array<string, mixed>>  $atributos
     * @param  array<string, mixed>  $valores
     * @return array<string, array<string, string>>
     */
    public function completarValores(int $productId, array $atributos, array $valores): array
    {
        $produto = Product::query()->whereKey($productId)->first(['id', 'codigo_barras', 'marca']);
        $saida = collect($valores)->map(static fn ($v): array => (array) $v)->all();

        if (! $produto) {
            return $saida;
        }

        foreach (self::valoresDoCadastro($atributos, $produto) as $id => $valor) {
            $atual = (array) ($saida[$id] ?? []);

            if (trim((string) ($atual['id'] ?? '')) === '' && trim((string) ($atual['name'] ?? '')) === '') {
                $saida[$id] = $valor;
            }
        }

        return $saida;
    }

    /**
     * Grava, para os produtos escolhidos, os dados que a TikTok exige e o cadastro não tem.
     * Só altera o que vier preenchido em $campos (categoria_*, atributos, peso_kg, comprimento_cm, largura_cm, altura_cm).
     *
     * @param  list<int>  $productIds
     * @param  array<string, mixed>  $campos
     * @return array{ok: bool, message: string, data: array<string, mixed>}
     */
    public function salvarDados(LojaVirtual $loja, array $productIds, array $campos): array
    {
        $ids = LojaVirtualProduto::query()
            ->where('loja_virtual_id', $loja->getKey())
            ->whereIn('product_id', array_values(array_unique(array_map('intval', $productIds))))
            ->pluck('product_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        if ($ids === []) {
            return $this->falha('Selecione produtos desta loja.');
        }

        $dados = [];

        if (array_key_exists('categoria_id', $campos) && filled($campos['categoria_id'])) {
            $dados['categoria_id'] = Str::limit(trim((string) $campos['categoria_id']), 30, '');
            $dados['categoria_nome'] = Str::limit(trim((string) ($campos['categoria_nome'] ?? '')), 160, '');
            $dados['categoria_versao'] = in_array($campos['categoria_versao'] ?? null, ['v1', 'v2'], true) ? $campos['categoria_versao'] : null;
            $dados['categoria_do_grupo'] = false; // escolhida à mão: tem prioridade sobre a memorizada do grupo
        }

        if (array_key_exists('atributos', $campos) && is_array($campos['atributos'])) {
            $dados['atributos'] = $campos['atributos'] === [] ? null : $campos['atributos'];
        }

        $peso = self::numero($campos['peso_kg'] ?? null);

        if ($peso !== null && $peso > 0) {
            $dados['peso_kg'] = min(999.999, round($peso, 3));
        }

        foreach (['comprimento_cm', 'largura_cm', 'altura_cm'] as $dim) {
            $valor = self::numero($campos[$dim] ?? null);

            if ($valor !== null && $valor > 0) {
                $dados[$dim] = (int) min(999, max(1, ceil($valor)));
            }
        }

        if ($dados === []) {
            return $this->falha('Nada para salvar.');
        }

        foreach ($ids as $id) {
            $pub = $this->publicacao($loja, $id);
            $pub->forceFill($dados)->save();
        }

        $grupos = [];

        if (isset($dados['categoria_id']) && ! empty($campos['lembrar_grupo'])) {
            $grupos = $this->memorizarGrupos($loja, $ids, $dados);
        }

        return $this->sucesso('Dados salvos para '.count($ids).' produto(s).', ['produtos' => count($ids), 'grupos' => $grupos]);
    }

    // ------------------------------------------------------------------ publicação

    /**
     * Cria na TikTok os produtos confirmados pelo usuário (até o limite por rodada).
     *
     * @param  list<int>  $productIds
     * @return array{ok: bool, message: string, data: array<string, mixed>}
     */
    public function publicar(LojaVirtual $loja, array $productIds): array
    {
        $vinculo = $this->vinculoPronto($loja);

        if (is_string($vinculo)) {
            return $this->falha($vinculo);
        }

        $ids = array_values(array_unique(array_filter(array_map('intval', $productIds))));

        if ($ids === []) {
            return $this->falha('Selecione ao menos um produto para publicar.');
        }

        $limite = max(1, (int) config('tiktok.publicar_max_por_rodada', 10));
        $restantes = max(0, count($ids) - $limite);
        $ids = array_slice($ids, 0, $limite);

        $trava = Cache::lock('tiktok:pub:'.$loja->getKey(), 900);

        if (! $trava->get()) {
            return $this->falha('Já existe uma publicação desta loja em andamento.');
        }

        try {
            $r = $this->executarPublicacao($loja, $vinculo, $ids);
        } finally {
            $trava->release();
        }

        if ($restantes > 0) {
            $r['message'] .= ' '.$restantes.' produto(s) ficaram para a próxima rodada (limite de '.$limite.' por vez).';
            $r['data']['restantes'] = $restantes;
        }

        return $r;
    }

    /**
     * Atualiza a situação (Em análise → Publicado/Erro) dos produtos já enviados. Poucas chamadas:
     * só produtos "Em análise" (e os "Publicados" quando $incluirPublicados), no máximo $limite por vez.
     *
     * @return array{ok: bool, message: string, data: array<string, mixed>}
     */
    public function atualizarSituacoes(LojaVirtual $loja, bool $incluirPublicados = false, int $limite = 20): array
    {
        $vinculo = $this->vinculoPronto($loja);

        if (is_string($vinculo)) {
            return $this->falha($vinculo);
        }

        $situacoes = [LojaVirtualTiktokPublicacao::EM_ANALISE];

        if ($incluirPublicados) {
            $situacoes[] = LojaVirtualTiktokPublicacao::PUBLICADO;
        }

        $linhas = DB::table('loja_virtual_tiktok_publicacoes as pub')
            ->join('loja_virtual_produtos as lvp', function ($j): void {
                $j->on('lvp.product_id', '=', 'pub.product_id')->on('lvp.loja_virtual_id', '=', 'pub.loja_virtual_id');
            })
            ->where('pub.loja_virtual_id', $loja->getKey())
            ->whereIn('pub.situacao', $situacoes)
            ->whereNotNull('lvp.externo_produto_id')
            ->orderBy('pub.verificado_em')
            ->limit(max(1, $limite))
            ->get(['pub.id as pub_id', 'lvp.id as link_id', 'lvp.externo_produto_id']);

        $resumo = ['verificados' => 0, 'publicados' => 0, 'em_analise' => 0, 'erros' => 0];

        foreach ($linhas as $linha) {
            $r = $this->cliente->executar($vinculo, 'GET', self::API.'/products/'.rawurlencode((string) $linha->externo_produto_id));

            if (! $r['ok']) {
                if ($r['transitorio']) {
                    break;
                }

                $this->gravarSituacao((int) $linha->pub_id, LojaVirtualTiktokPublicacao::ERRO, null, 'Consulta à TikTok: '.$r['message']);
                $resumo['erros']++;

                continue;
            }

            $mapa = self::mapearSituacao((string) ($r['data']['status'] ?? ''), $r['data']);
            $this->gravarSituacao((int) $linha->pub_id, $mapa['situacao'], (string) ($r['data']['status'] ?? ''), $mapa['erro']);
            $resumo['verificados']++;

            if ($mapa['situacao'] === LojaVirtualTiktokPublicacao::PUBLICADO) {
                $resumo['publicados']++;
            } elseif ($mapa['situacao'] === LojaVirtualTiktokPublicacao::ERRO) {
                $resumo['erros']++;
            } else {
                $resumo['em_analise']++;
            }
        }

        return $this->sucesso(
            $resumo['verificados'] === 0 ? 'Nenhum produto aguardando análise.' : sprintf('%d verificado(s): %d publicado(s), %d em análise, %d com erro.', $resumo['verificados'], $resumo['publicados'], $resumo['em_analise'], $resumo['erros']),
            $resumo,
        );
    }

    /**
     * Situação da TikTok → situação do ERP.
     *
     * @param  array<string, mixed>  $dados  resposta do Get Product (para o motivo da reprovação)
     * @return array{situacao: string, erro: string|null}
     */
    public static function mapearSituacao(string $status, array $dados = []): array
    {
        $status = strtoupper(trim($status));

        return match ($status) {
            'ACTIVATE' => ['situacao' => LojaVirtualTiktokPublicacao::PUBLICADO, 'erro' => null],
            'PENDING', 'SCHEDULED', 'INITIAL' => ['situacao' => LojaVirtualTiktokPublicacao::EM_ANALISE, 'erro' => null],
            'FAILED' => ['situacao' => LojaVirtualTiktokPublicacao::ERRO, 'erro' => self::motivoReprovacao($dados)],
            'DRAFT' => ['situacao' => LojaVirtualTiktokPublicacao::ERRO, 'erro' => 'Salvo como rascunho na TikTok: conclua no Seller Center.'],
            'SELLER_DEACTIVATED' => ['situacao' => LojaVirtualTiktokPublicacao::ERRO, 'erro' => 'Desativado no Seller Center.'],
            'PLATFORM_DEACTIVATED' => ['situacao' => LojaVirtualTiktokPublicacao::ERRO, 'erro' => 'Desativado pela TikTok: revise o produto no Seller Center.'],
            'FREEZE' => ['situacao' => LojaVirtualTiktokPublicacao::ERRO, 'erro' => 'Produto congelado pela TikTok por violar políticas.'],
            'DELETED' => ['situacao' => LojaVirtualTiktokPublicacao::ERRO, 'erro' => 'Excluído na TikTok Shop.'],
            default => ['situacao' => LojaVirtualTiktokPublicacao::EM_ANALISE, 'erro' => null],
        };
    }

    // ------------------------------------------------------------------ corpo do Create Product (puro)

    /**
     * @param  array{
     *     titulo: string, descricao: string, categoria_id: string, categoria_versao: ?string, imagem_uri: string,
     *     imagens_extras?: list<string>, video_id?: ?string,
     *     sku: string, preco: float, moeda: string, deposito_id: string, quantidade: int,
     *     identificador: ?array{code: string, type: string}, peso_kg: float,
     *     dimensoes: array{c: int, l: int, a: int}, atributos: list<array<string, mixed>>,
     *     external_id: string, chave: string
     * }  $d
     * @return array<string, mixed>
     */
    public static function montarCorpo(array $d): array
    {
        $sku = [
            'seller_sku' => $d['sku'],
            'external_sku_id' => $d['external_id'],
            'price' => ['amount' => number_format($d['preco'], 2, '.', ''), 'currency' => $d['moeda']],
            'inventory' => [['warehouse_id' => $d['deposito_id'], 'quantity' => $d['quantidade']]],
        ];

        if ($d['identificador'] !== null) {
            $sku['identifier_code'] = $d['identificador'];
        }

        $corpo = [
            'save_mode' => 'LISTING',
            'title' => $d['titulo'],
            'description' => $d['descricao'],
            'category_id' => $d['categoria_id'],
            // Foto do ERP primeiro; depois as adicionais (a TikTok aceita no máximo 9 em main_images).
            'main_images' => array_map(
                static fn (string $uri): array => ['uri' => $uri],
                array_slice(array_merge([$d['imagem_uri']], array_values((array) ($d['imagens_extras'] ?? []))), 0, 1 + TiktokMidiaTemporaria::MAX_FOTOS),
            ),
            'skus' => [$sku],
            'package_weight' => ['value' => number_format($d['peso_kg'], 3, '.', ''), 'unit' => 'KILOGRAM'],
            'package_dimensions' => [
                'length' => (string) $d['dimensoes']['c'],
                'width' => (string) $d['dimensoes']['l'],
                'height' => (string) $d['dimensoes']['a'],
                'unit' => 'CENTIMETER',
            ],
            'external_product_id' => $d['external_id'],
            'idempotency_key' => $d['chave'],
        ];

        if (filled($d['video_id'] ?? null)) {
            $corpo['video'] = ['id' => (string) $d['video_id']];
        }

        if (filled($d['categoria_versao'])) {
            $corpo['category_version'] = $d['categoria_versao'];
        }

        if ($d['atributos'] !== []) {
            $corpo['product_attributes'] = $d['atributos'];
        }

        return $corpo;
    }

    /**
     * GTIN/EAN/UPC válido (dígito verificador GS1) a partir do código de barras do ERP, ou null.
     *
     * @return array{code: string, type: string}|null
     */
    public static function identificador(?string $codigoBarras): ?array
    {
        $digitos = preg_replace('/\D+/', '', (string) $codigoBarras) ?? '';
        $tipo = match (strlen($digitos)) {
            8, 13 => 'EAN',
            12 => 'UPC',
            14 => 'GTIN',
            default => null,
        };

        if ($tipo === null || preg_match('/^(\d)\1+$/', $digitos) === 1) {
            return null;
        }

        $soma = 0;
        $tamanho = strlen($digitos);

        for ($i = 0; $i < $tamanho - 1; $i++) {
            $peso = (($tamanho - 1 - $i) % 2 === 1) ? 3 : 1;
            $soma += (int) $digitos[$i] * $peso;
        }

        $verificador = (10 - ($soma % 10)) % 10;

        return $verificador === (int) $digitos[$tamanho - 1] ? ['code' => $digitos, 'type' => $tipo] : null;
    }

    public static function titulo(Product $produto): string
    {
        $titulo = self::limpar((string) $produto->descricao);

        return mb_substr($titulo, 0, 255);
    }

    public static function descricaoHtml(Product $produto): string
    {
        $partes = ['<p>'.e(self::limpar((string) $produto->descricao)).'</p>'];

        if (trim((string) $produto->marca) !== '') {
            $partes[] = '<p>Marca: '.e(self::limpar((string) $produto->marca)).'</p>';
        }

        $extra = trim(strip_tags((string) ($produto->info_adicionais ?? '')));

        if ($extra !== '') {
            foreach (array_slice(preg_split('/\R+/', mb_substr($extra, 0, 3000)) ?: [], 0, 30) as $linha) {
                $linha = self::limpar($linha);

                if ($linha !== '') {
                    $partes[] = '<p>'.e($linha).'</p>';
                }
            }
        }

        return implode('', $partes);
    }

    // ------------------------------------------------------------------ execução

    /**
     * @param  list<int>  $ids
     * @return array{ok: bool, message: string, data: array<string, mixed>}
     */
    private function executarPublicacao(LojaVirtual $loja, LojaVirtualTiktok $vinculo, array $ids): array
    {
        $contexto = $this->carregarContexto($loja, $ids);
        $links = LojaVirtualProduto::query()
            ->where('loja_virtual_id', $loja->getKey())
            ->whereIn('product_id', $ids)
            ->get()
            ->keyBy('product_id');

        $resumo = ['criados' => 0, 'vinculados' => 0, 'erros' => 0, 'ignorados' => 0];
        $prontos = [];

        foreach ($ids as $id) {
            $link = $links[$id] ?? null;
            $produto = $contexto['produtos'][$id] ?? null;

            if (! $link || ! $produto || ! $link->ativo) {
                $resumo['erros']++;

                continue;
            }

            if ($link->estaVinculadoExterno()) {
                $resumo['ignorados']++; // já vinculado: nunca cria de novo

                continue;
            }

            $pub = $contexto['pubs'][$id] ?? $this->publicacao($loja, $id);
            $av = $this->avaliar($produto, $pub, $contexto['precos'][$id], $contexto['disponiveis'][$id]);
            $faltas = array_merge($av['bloqueios'], array_map(self::rotuloCampo(...), $av['campos']));

            if ($faltas !== []) {
                $this->registrarErro($pub, 'Faltam dados: '.implode('; ', $faltas).'.', false);
                $resumo['erros']++;

                continue;
            }

            $prontos[$id] = ['link' => $link, 'produto' => $produto, 'pub' => $pub, 'preco' => $contexto['precos'][$id], 'quantidade' => min(self::ESTOQUE_MAXIMO, $contexto['disponiveis'][$id])];
        }

        if ($prontos === []) {
            return $this->resultado($resumo);
        }

        // 1) Confere na TikTok se o SKU já existe (criado antes, mesmo sem resposta ou fora do ERP).
        $remoto = $this->skusRemotos($loja, array_map(static fn (array $p): string => (string) $p['produto']->codigo, $prontos));

        if (is_string($remoto)) {
            foreach ($prontos as $p) {
                $this->registrarErro($p['pub'], 'Não foi possível conferir se o produto já existe na TikTok: '.$remoto, false);
                $resumo['erros']++;
            }

            return $this->resultado($resumo, $remoto);
        }

        $emUso = LojaVirtualProduto::query()
            ->where('loja_virtual_id', $loja->getKey())
            ->whereNotNull('externo_sku_id')
            ->pluck('externo_sku_id')
            ->map(static fn ($v): string => (string) $v)
            ->flip()
            ->all();

        foreach ($prontos as $id => $p) {
            $achados = $remoto[self::normalizar((string) $p['produto']->codigo)] ?? [];

            if ($achados === []) {
                continue;
            }

            // Já existe na TikTok: nada é criado, então as mídias escolhidas não serão usadas.
            if (TiktokMidiaTemporaria::excluirTudo((int) $loja->getKey(), $id)) {
                $resumo['midias_descartadas'] = ($resumo['midias_descartadas'] ?? 0) + 1;
            }

            if ($this->adotarExistente($p['link'], $p['pub'], $achados, $emUso)) {
                $resumo['vinculados']++;
            } else {
                $resumo['erros']++;
            }

            unset($prontos[$id]);
        }

        if ($prontos === []) {
            return $this->resultado($resumo);
        }

        // 2) Depósito de envio (uma chamada, em cache).
        $deposito = $this->deposito($vinculo);

        if (is_string($deposito['erro'] ?? null)) {
            foreach ($prontos as $p) {
                $this->registrarErro($p['pub'], $deposito['erro'], false);
                $resumo['erros']++;
            }

            return $this->resultado($resumo, $deposito['erro']);
        }

        // 3) Cria um a um; instabilidade/limite da TikTok interrompe a rodada sem perder o que falta.
        $moeda = self::moedaDaRegiao((string) $vinculo->shop_region);
        $interrompido = null;

        foreach ($prontos as $id => $p) {
            if ($interrompido !== null) {
                break;
            }

            $r = $this->criarUm($loja, $vinculo, $p['link'], $p['produto'], $p['pub'], $p['preco'], (int) $p['quantidade'], $moeda, (string) $deposito['id'], $emUso);

            if ($r['status'] === 'criado') {
                $resumo['criados']++;
            } elseif ($r['status'] === 'vinculado') {
                $resumo['vinculados']++;
            } else {
                $resumo['erros']++;
            }

            if ($r['interromper']) {
                $interrompido = $r['mensagem'];
            }
        }

        return $this->resultado($resumo, $interrompido);
    }

    /**
     * @param  array<string, true>  $emUso
     * @return array{status: 'criado'|'vinculado'|'erro', mensagem: string, interromper: bool}
     */
    private function criarUm(LojaVirtual $loja, LojaVirtualTiktok $vinculo, LojaVirtualProduto $link, Product $produto, LojaVirtualTiktokPublicacao $pub, float $preco, int $quantidade, string $moeda, string $deposito, array &$emUso): array
    {
        $erro = fn (string $mensagem, bool $limparChave = true, bool $interromper = false): array => $this->falhaPublicacao($pub, $mensagem, $limparChave, $interromper);

        // Chave estável gravada ANTES do envio: nova tentativa sem resposta reaproveita a mesma.
        if (blank($pub->chave_idempotencia)) {
            $pub->forceFill(['chave_idempotencia' => (string) Str::uuid()])->save();
        }

        $imagem = $this->imagemUri($vinculo, $produto, $pub);

        if (! $imagem['ok']) {
            return $erro($imagem['message'], false, $imagem['transitorio']);
        }

        $midias = $this->midiasAdicionais($vinculo, $loja, $produto, $pub);

        if (! $midias['ok']) {
            return $erro($midias['message'], false, $midias['transitorio']);
        }

        $atributos = $this->atributosDoProduto($loja, $pub, $produto);

        if (is_string($atributos)) {
            return $erro($atributos, false);
        }

        $codigo = trim((string) $produto->codigo);
        $externalId = 'unitec-'.$loja->getKey().'-'.$produto->getKey();

        $corpo = self::montarCorpo([
            'titulo' => self::titulo($produto),
            'descricao' => self::descricaoHtml($produto),
            'categoria_id' => (string) $pub->categoria_id,
            'categoria_versao' => $pub->categoria_versao,
            'imagem_uri' => $imagem['uri'],
            'imagens_extras' => $midias['fotos'],
            'video_id' => $midias['video'],
            'sku' => $codigo,
            'preco' => $preco,
            'moeda' => $moeda,
            'deposito_id' => $deposito,
            'quantidade' => $quantidade,
            'identificador' => self::identificador($produto->codigo_barras),
            'peso_kg' => $this->pesoKg($produto, $pub),
            'dimensoes' => [
                'c' => self::dimensaoCm($pub->comprimento_cm, $produto->comprimento_cm),
                'l' => self::dimensaoCm($pub->largura_cm, $produto->largura_cm),
                'a' => self::dimensaoCm($pub->altura_cm, $produto->altura_cm),
            ],
            'atributos' => $atributos,
            'external_id' => $externalId,
            'chave' => (string) $pub->chave_idempotencia,
        ]);

        $pub->forceFill(['enviado_em' => now()])->save();

        $r = $this->cliente->executar($vinculo, 'POST', self::API.'/products', [], $corpo);

        if (! $r['ok']) {
            if ($r['transitorio'] || $r['http'] === 0) {
                // Sem resposta confiável: a TikTok pode ter criado. Mantém a chave; a próxima tentativa confere o SKU antes.
                return $erro('Sem confirmação da TikTok ('.$r['message'].'). Ao tentar de novo o ERP confere se o produto já foi criado, sem duplicar.', false, true);
            }

            if ($r['codigo'] === self::CODIGO_EXTERNAL_ID_DUPLICADO) {
                $achados = $this->skusRemotos($loja, [$codigo]);

                if (is_array($achados) && ($achados[self::normalizar($codigo)] ?? []) !== []) {
                    TiktokMidiaTemporaria::excluirTudo((int) $loja->getKey(), (int) $produto->getKey()); // produto já existia: mídias não foram usadas

                    return $this->adotarExistente($link, $pub, $achados[self::normalizar($codigo)], $emUso)
                        ? ['status' => 'vinculado', 'mensagem' => 'Já existia na TikTok: vinculado.', 'interromper' => false]
                        : ['status' => 'erro', 'mensagem' => 'Já existe na TikTok, mas não foi possível vincular.', 'interromper' => false];
                }
            }

            if ($r['codigo'] === self::CODIGO_IMAGEM_INEXISTENTE) {
                $pub->forceFill(['imagem_uri' => null, 'imagem_hash' => null, 'midias' => null])->save();
            }

            return $erro($r['message']);
        }

        $this->vincularCriado($link, $pub, $r['data'], $codigo, $preco, $quantidade, $moeda, $deposito, $emUso);

        // Envio confirmado: os temporários cumpriram o papel (ficam só os identificadores da TikTok).
        TiktokMidiaTemporaria::excluirTudo((int) $loja->getKey(), (int) $produto->getKey());

        return ['status' => 'criado', 'mensagem' => 'Criado na TikTok (em análise).', 'interromper' => false];
    }

    /**
     * Vincula os IDs retornados pela TikTok e deixa preço/estoque como já enviados (a sincronização
     * seguinte só manda o que mudar).
     *
     * @param  array<string, mixed>  $dados  resposta do Create Product
     * @param  array<string, true>  $emUso
     */
    private function vincularCriado(LojaVirtualProduto $link, LojaVirtualTiktokPublicacao $pub, array $dados, string $codigo, float $preco, int $quantidade, string $moeda, string $deposito, array &$emUso): void
    {
        $produtoId = (string) ($dados['product_id'] ?? '');
        $skuId = '';

        foreach ((array) ($dados['skus'] ?? []) as $sku) {
            if (is_array($sku) && filled($sku['id'] ?? null)) {
                $skuId = (string) $sku['id'];

                if (self::normalizar((string) ($sku['seller_sku'] ?? '')) === self::normalizar($codigo)) {
                    break;
                }
            }
        }

        if ($produtoId !== '' && $skuId !== '') {
            $this->produtos->vincularRemoto($link, ['produto_id' => $produtoId, 'sku_id' => $skuId, 'sku' => $codigo]);

            LojaVirtualProduto::query()->whereKey($link->getKey())->toBase()->update([
                'externo_deposito_id' => $deposito,
                'externo_moeda' => $moeda,
                'sync_preco' => round($preco, 2),
                'sync_estoque' => $quantidade,
                'sync_em' => now(),
            ]);

            $emUso[$skuId] = true;
        } elseif ($produtoId !== '') {
            // Resposta sem o SKU: grava o produto; "Vincular por SKU" completa o vínculo.
            LojaVirtualProduto::query()->whereKey($link->getKey())->toBase()->update(['externo_produto_id' => $produtoId]);
        }

        $pub->forceFill([
            'situacao' => LojaVirtualTiktokPublicacao::EM_ANALISE,
            'tiktok_status' => 'PENDING',
            'erro' => null,
            'erro_em' => null,
            'enviado_em' => now(),
            'verificado_em' => now(),
        ])->save();
    }

    /**
     * O SKU já existe na TikTok: não cria; vincula (se for único e livre) e assume a situação de lá.
     *
     * @param  list<array<string, string>>  $achados
     * @param  array<string, true>  $emUso
     */
    private function adotarExistente(LojaVirtualProduto $link, LojaVirtualTiktokPublicacao $pub, array $achados, array &$emUso): bool
    {
        if (count($achados) > 1) {
            $this->registrarErro($pub, 'Há mais de um produto com este SKU na TikTok Shop. Ajuste no Seller Center.', false);

            return false;
        }

        $sku = $achados[0];

        if (isset($emUso[$sku['sku_id']])) {
            $this->registrarErro($pub, 'Este SKU da TikTok já está vinculado a outro produto desta loja.', false);

            return false;
        }

        $this->produtos->vincularRemoto($link, $sku);
        $emUso[$sku['sku_id']] = true;

        $mapa = self::mapearSituacao((string) ($sku['status'] ?? ''));
        $pub->forceFill([
            'situacao' => $mapa['situacao'],
            'tiktok_status' => (string) ($sku['status'] ?? ''),
            'erro' => $mapa['erro'],
            'erro_em' => $mapa['erro'] !== null ? now() : null,
            'verificado_em' => now(),
        ])->save();

        return true;
    }

    /**
     * SKUs do vendedor que já existem na TikTok (consulta em lotes de 10).
     *
     * @param  list<string>  $codigos
     * @return array<string, list<array<string, string>>>|string  por SKU normalizado, ou a mensagem de erro
     */
    private function skusRemotos(LojaVirtual $loja, array $codigos): array|string
    {
        $mapa = [];

        foreach (array_chunk(array_values(array_unique(array_map('trim', $codigos))), 10) as $lote) {
            $r = $this->produtos->consultarPorSkus($loja, $lote);

            if (! $r['ok']) {
                return $r['message'];
            }

            foreach ($r['data']['skus'] as $sku) {
                $chave = self::normalizar($sku['sku']);

                if ($chave !== '') {
                    $mapa[$chave][] = $sku;
                }
            }
        }

        return $mapa;
    }

    /**
     * @return array{ok: bool, message: string, transitorio: bool, uri: string}
     */
    private function imagemUri(LojaVirtualTiktok $vinculo, Product $produto, LojaVirtualTiktokPublicacao $pub): array
    {
        $falha = static fn (string $m, bool $t = false): array => ['ok' => false, 'message' => $m, 'transitorio' => $t, 'uri' => ''];
        $caminho = self::caminhoFoto($produto);

        if ($caminho === null) {
            return $falha('Produto sem foto (a TikTok exige ao menos uma imagem).');
        }

        $hash = sha1($caminho.'|'.filesize($caminho).'|'.filemtime($caminho));

        if (filled($pub->imagem_uri) && $pub->imagem_hash === $hash) {
            return ['ok' => true, 'message' => 'OK', 'transitorio' => false, 'uri' => (string) $pub->imagem_uri];
        }

        $info = @getimagesize($caminho);

        if ($info === false || ! in_array((int) $info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_BMP], true)) {
            return $falha('A foto do produto precisa ser JPG, PNG, WEBP ou BMP.');
        }

        if ($info[0] < 300 || $info[1] < 300) {
            return $falha('A foto tem '.$info[0].'x'.$info[1].' px; a TikTok exige no mínimo 300x300.');
        }

        if ($info[0] > 4000 || $info[1] > 4000) {
            return $falha('A foto tem '.$info[0].'x'.$info[1].' px; a TikTok aceita no máximo 4000x4000.');
        }

        if (filesize($caminho) > 10 * 1024 * 1024) {
            return $falha('A foto tem mais de 10 MB (limite da TikTok).');
        }

        $conteudo = @file_get_contents($caminho);

        if ($conteudo === false || $conteudo === '') {
            return $falha('Não foi possível ler a foto do produto.');
        }

        $r = $this->cliente->enviarArquivo($vinculo, self::API.'/images/upload', 'data', $conteudo, basename($caminho), ['use_case' => 'MAIN_IMAGE']);

        if (! $r['ok'] || blank($r['data']['uri'] ?? null)) {
            return $falha('Envio da foto: '.($r['ok'] ? 'a TikTok não retornou a imagem.' : $r['message']), $r['transitorio']);
        }

        $pub->forceFill(['imagem_uri' => (string) $r['data']['uri'], 'imagem_hash' => $hash])->save();

        return ['ok' => true, 'message' => 'OK', 'transitorio' => false, 'uri' => (string) $r['data']['uri']];
    }

    /**
     * Envia à TikTok as fotos adicionais e o vídeo escolhidos no computador (arquivos temporários) que
     * ainda não foram enviados e devolve só os identificadores (URI das imagens / id do vídeo).
     * Cada mídia é enviada uma única vez: o identificador fica gravado e uma nova tentativa o reaproveita.
     *
     * @return array{ok: bool, message: string, transitorio: bool, fotos: list<string>, video: ?string}
     */
    private function midiasAdicionais(LojaVirtualTiktok $vinculo, LojaVirtual $loja, Product $produto, LojaVirtualTiktokPublicacao $pub): array
    {
        $temp = TiktokMidiaTemporaria::listar((int) $loja->getKey(), (int) $produto->getKey());

        if ($temp['fotos'] === [] && $temp['video'] === null) {
            return ['ok' => true, 'message' => 'OK', 'transitorio' => false, 'fotos' => [], 'video' => null];
        }

        $falha = static fn (string $m, bool $t = false): array => ['ok' => false, 'message' => $m, 'transitorio' => $t, 'fotos' => [], 'video' => null];
        $guardados = (array) $pub->midias;
        $fotosGuardadas = (array) ($guardados['fotos'] ?? []);
        $videoGuardado = (array) ($guardados['video'] ?? []);
        $usadas = [];
        $uris = [];

        foreach ($temp['fotos'] as $foto) {
            $chave = sha1($foto['arquivo'].'|'.$foto['tamanho']);

            if (blank($fotosGuardadas[$chave] ?? null)) {
                $erro = TiktokMidiaTemporaria::validarFoto($foto['caminho']);

                if ($erro !== null) {
                    return $falha('Foto adicional "'.$foto['nome'].'": '.$erro);
                }

                $r = $this->enviarTemporario($vinculo, self::API.'/images/upload', $foto['caminho'], $foto['nome'], ['use_case' => 'MAIN_IMAGE']);

                if (! $r['ok'] || blank($r['data']['uri'] ?? null)) {
                    return $falha('Envio da foto adicional "'.$foto['nome'].'": '.($r['ok'] ? 'a TikTok não retornou a imagem.' : $r['message']), $r['transitorio']);
                }

                $fotosGuardadas[$chave] = (string) $r['data']['uri'];
                $pub->forceFill(['midias' => ['fotos' => $fotosGuardadas, 'video' => $videoGuardado ?: null]])->save();
            }

            $usadas[$chave] = $fotosGuardadas[$chave];
            $uris[] = $fotosGuardadas[$chave];
        }

        $videoId = null;
        $videoChave = null;

        if ($temp['video'] !== null) {
            $video = $temp['video'];
            $videoChave = sha1($video['arquivo'].'|'.$video['tamanho']);

            if (($videoGuardado['chave'] ?? null) === $videoChave && filled($videoGuardado['id'] ?? null)) {
                $videoId = (string) $videoGuardado['id'];
            } else {
                if ($video['tamanho'] <= 0 || $video['tamanho'] > TiktokMidiaTemporaria::VIDEO_MAX_BYTES) {
                    return $falha('O vídeo precisa ter entre 1 byte e 100 MB (limite da TikTok).');
                }

                $nome = 'video.'.strtolower((string) pathinfo($video['arquivo'], PATHINFO_EXTENSION));
                @set_time_limit(600);
                $r = $this->enviarTemporario($vinculo, self::API.'/files/upload', $video['caminho'], $nome, ['name' => $nome], (int) config('tiktok.upload_video_timeout', 240));

                if (! $r['ok'] || blank($r['data']['id'] ?? null)) {
                    return $falha('Envio do vídeo: '.($r['ok'] ? 'a TikTok não retornou o vídeo.' : $r['message']), $r['transitorio']);
                }

                $videoId = (string) $r['data']['id'];
            }
        }

        // Guarda só os identificadores das mídias que vão neste anúncio.
        $pub->forceFill(['midias' => ['fotos' => $usadas, 'video' => $videoId !== null ? ['chave' => $videoChave, 'id' => $videoId] : null]])->save();

        return ['ok' => true, 'message' => 'OK', 'transitorio' => false, 'fotos' => $uris, 'video' => $videoId];
    }

    /**
     * Upload de um arquivo temporário em fluxo (sem carregar tudo na memória).
     *
     * @param  array<string, string>  $campos
     * @return array{ok: bool, http: int, codigo: int, message: string, data: array<string, mixed>, transitorio: bool}
     */
    private function enviarTemporario(LojaVirtualTiktok $vinculo, string $caminhoApi, string $arquivo, string $nome, array $campos, ?int $timeout = null): array
    {
        $fluxo = @fopen($arquivo, 'rb');

        if ($fluxo === false) {
            return ['ok' => false, 'http' => 0, 'codigo' => 0, 'message' => 'Não foi possível ler o arquivo temporário.', 'data' => [], 'transitorio' => false];
        }

        try {
            return $this->cliente->enviarArquivo($vinculo, $caminhoApi, 'data', $fluxo, $nome, $campos, $timeout);
        } finally {
            if (is_resource($fluxo)) {
                fclose($fluxo);
            }
        }
    }

    /**
     * Atributos obrigatórios da categoria preenchidos (ou a mensagem do que falta).
     *
     * @return list<array<string, mixed>>|string
     */
    private function atributosDoProduto(LojaVirtual $loja, LojaVirtualTiktokPublicacao $pub, Product $produto): array|string
    {
        $obrigatorios = $this->atributosObrigatorios($loja, (string) $pub->categoria_id, $pub->categoria_versao);

        if (! $obrigatorios['ok']) {
            return 'Não foi possível conferir os atributos da categoria: '.$obrigatorios['message'];
        }

        // O que o usuário informou vale; o que faltar é completado com o cadastro (código de barras válido, marca).
        $informados = array_filter((array) $pub->atributos, static fn ($v): bool => is_array($v) && (trim((string) ($v['id'] ?? '')) !== '' || trim((string) ($v['name'] ?? '')) !== ''));
        $dados = $informados + self::valoresDoCadastro($obrigatorios['data']['atributos'], $produto);
        $lista = [];
        $faltando = [];

        foreach ($obrigatorios['data']['atributos'] as $attr) {
            $valor = $dados[$attr['id']] ?? null;
            $valorId = is_array($valor) ? trim((string) ($valor['id'] ?? '')) : '';
            $valorNome = is_array($valor) ? trim((string) ($valor['name'] ?? '')) : '';

            if ($valorId === '' && ($valorNome === '' || ! $attr['personalizavel'])) {
                $faltando[] = $attr['nome'];

                continue;
            }

            $lista[] = ['id' => $attr['id'], 'values' => [$valorId !== '' ? ['id' => $valorId] : ['name' => mb_substr($valorNome, 0, 200)]]];
        }

        return $faltando === [] ? $lista : 'Atributos obrigatórios da categoria: '.implode(', ', $faltando).'.';
    }

    /**
     * Depósito de envio ativo (preferindo o padrão). Em cache curto.
     *
     * @return array{id?: string, erro?: string}
     */
    private function deposito(LojaVirtualTiktok $vinculo): array
    {
        $chave = 'tiktok:deposito:'.$vinculo->getKey();
        $guardado = Cache::get($chave);

        if (is_string($guardado) && $guardado !== '') {
            return ['id' => $guardado];
        }

        $r = $this->cliente->executar($vinculo, 'GET', '/logistics/202309/warehouses');

        if (! $r['ok']) {
            return ['erro' => 'Depósitos da TikTok: '.$r['message']];
        }

        $escolhido = null;

        foreach ((array) ($r['data']['warehouses'] ?? []) as $w) {
            if (! is_array($w) || ! filled($w['id'] ?? null)) {
                continue;
            }

            if (strtoupper((string) ($w['type'] ?? '')) !== 'SALES_WAREHOUSE' || strtoupper((string) ($w['effect_status'] ?? '')) !== 'ENABLED') {
                continue;
            }

            if ($escolhido === null || ! empty($w['is_default'])) {
                $escolhido = (string) $w['id'];
            }
        }

        if ($escolhido === null) {
            return ['erro' => 'Nenhum depósito de envio ativo na TikTok Shop. Cadastre ou ative um no Seller Center.'];
        }

        Cache::put($chave, $escolhido, now()->addMinutes(10));

        return ['id' => $escolhido];
    }

    // ------------------------------------------------------------------ avaliação local

    /**
     * @param  list<int>  $productIds
     * @return array{ids: list<int>, produtos: array<int, Product>, pubs: array<int, LojaVirtualTiktokPublicacao>, precos: array<int, float>, disponiveis: array<int, int>}
     */
    private function carregarContexto(LojaVirtual $loja, array $productIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $productIds))));

        if ($ids === []) {
            return ['ids' => [], 'produtos' => [], 'pubs' => [], 'precos' => [], 'disponiveis' => []];
        }

        $produtos = Product::query()->whereIn('id', $ids)->get(self::COLUNAS_PRODUTO)->keyBy('id');
        $pubs = LojaVirtualTiktokPublicacao::query()
            ->where('loja_virtual_id', $loja->getKey())
            ->whereIn('product_id', $ids)
            ->get()
            ->keyBy('product_id');

        $pubs = $this->aplicarCategoriasDosGrupos($loja, $produtos->all(), $pubs->all());

        $estoqueId = $loja->estoque_id ? (int) $loja->estoque_id : null;
        $precosErp = $this->precos->resolveMany($produtos->values(), (int) $loja->empresa_id, $loja->price_table_id ? (int) $loja->price_table_id : null);
        $fisicos = $this->saldos->fisicoParaProdutos($ids, $estoqueId);
        $reservados = $this->reservas->totaisReservadosAtivosParaProdutos($ids, $estoqueId);

        $precos = [];
        $disponiveis = [];

        foreach ($ids as $id) {
            $precos[$id] = round((float) ($precosErp[$id] ?? 0), 2);
            $disponiveis[$id] = max(0, (int) floor((float) ($fisicos[$id] ?? 0) - (float) ($reservados[$id] ?? 0)));
        }

        return ['ids' => $ids, 'produtos' => $produtos->all(), 'pubs' => $pubs, 'precos' => $precos, 'disponiveis' => $disponiveis];
    }

    /**
     * @return array{bloqueios: list<string>, campos: list<string>}
     */
    private function avaliar(Product $produto, ?LojaVirtualTiktokPublicacao $pub, float $preco, int $disponivel): array
    {
        $bloqueios = [];
        $campos = [];
        $codigo = trim((string) $produto->codigo);

        if ($codigo === '' || mb_strlen($codigo) > 50 || preg_match('/\s/u', $codigo) === 1) {
            $bloqueios[] = 'o código interno não serve como SKU (vazio, com espaço ou acima de 50 caracteres)';
        }

        if (trim((string) $produto->descricao) === '') {
            $bloqueios[] = 'produto sem descrição';
        }

        if (self::caminhoFoto($produto) === null) {
            $bloqueios[] = 'produto sem foto';
        }

        if ($preco <= 0) {
            $bloqueios[] = 'sem preço na tabela da loja';
        }

        if ($disponivel < 1) {
            $bloqueios[] = 'sem estoque disponível';
        }

        if (blank($pub?->categoria_id)) {
            $campos[] = 'categoria';
        }

        if ($this->pesoKg($produto, $pub) <= 0) {
            $campos[] = 'peso';
        }

        if (self::dimensaoCm($pub?->comprimento_cm, $produto->comprimento_cm) <= 0
            || self::dimensaoCm($pub?->largura_cm, $produto->largura_cm) <= 0
            || self::dimensaoCm($pub?->altura_cm, $produto->altura_cm) <= 0) {
            $campos[] = 'dimensoes';
        }

        return ['bloqueios' => $bloqueios, 'campos' => $campos];
    }

    private function pesoKg(Product $produto, ?LojaVirtualTiktokPublicacao $pub): float
    {
        $informado = (float) ($pub?->peso_kg ?? 0);

        return $informado > 0 ? $informado : (float) ($produto->peso_kg ?? 0);
    }

    /**
     * Dimensão em cm inteiros (a TikTok não aceita decimais): a da publicação, senão a do cadastro do produto.
     * Retorna 0 quando nenhuma está preenchida.
     */
    public static function dimensaoCm(mixed $publicacao, mixed $produto): int
    {
        foreach ([$publicacao, $produto] as $valor) {
            $n = is_numeric($valor) ? (float) $valor : 0.0;

            if ($n > 0) {
                return (int) min(999, max(1, ceil($n - 0.00001)));
            }
        }

        return 0;
    }

    private static function medidaTexto(int $cm): string
    {
        return $cm > 0 ? (string) $cm : '';
    }

    private static function rotuloCampo(string $campo): string
    {
        return match ($campo) {
            'categoria' => 'categoria da TikTok',
            'peso' => 'peso',
            'dimensoes' => 'dimensões (comprimento, largura e altura)',
            default => $campo,
        };
    }

    private static function caminhoFoto(Product $produto): ?string
    {
        $path = ltrim(str_replace('\\', '/', (string) $produto->foto_path), '/');

        if ($path === '' || str_contains($path, '..')) {
            return null;
        }

        $disco = Storage::disk('public');

        if (! $disco->exists($path)) {
            return null;
        }

        $absoluto = $disco->path($path);

        return is_file($absoluto) ? $absoluto : null;
    }

    // ------------------------------------------------------------------ persistência

    private function publicacao(LojaVirtual $loja, int $productId): LojaVirtualTiktokPublicacao
    {
        return LojaVirtualTiktokPublicacao::query()->firstOrCreate([
            'loja_virtual_id' => $loja->getKey(),
            'product_id' => $productId,
        ]);
    }

    private function registrarErro(LojaVirtualTiktokPublicacao $pub, string $mensagem, bool $limparChave): void
    {
        $dados = [
            'situacao' => LojaVirtualTiktokPublicacao::ERRO,
            'erro' => mb_substr($mensagem, 0, 255),
            'erro_em' => now(),
        ];

        if ($limparChave) {
            $dados['chave_idempotencia'] = null;
        }

        $pub->forceFill($dados)->save();
    }

    /**
     * @return array{status: 'erro', mensagem: string, interromper: bool}
     */
    private function falhaPublicacao(LojaVirtualTiktokPublicacao $pub, string $mensagem, bool $limparChave, bool $interromper): array
    {
        $this->registrarErro($pub, $mensagem, $limparChave);

        return ['status' => 'erro', 'mensagem' => $mensagem, 'interromper' => $interromper];
    }

    private function gravarSituacao(int $pubId, string $situacao, ?string $statusTiktok, ?string $erro): void
    {
        LojaVirtualTiktokPublicacao::query()->whereKey($pubId)->toBase()->update([
            'situacao' => $situacao,
            'tiktok_status' => $statusTiktok,
            'erro' => $erro !== null ? mb_substr($erro, 0, 255) : null,
            'erro_em' => $erro !== null ? now() : null,
            'verificado_em' => now(),
        ]);
    }

    // ------------------------------------------------------------------ utilidades

    /**
     * Executa a chamada com a versão da árvore de categorias da loja; se a TikTok disser que a versão
     * é outra, repete uma vez com a outra e lembra a que funcionou.
     *
     * @param  callable(string): array{ok: bool, http: int, codigo: int, message: string, data: array<string, mixed>, transitorio: bool}  $chamada
     * @return array{ok: bool, http: int, codigo: int, message: string, data: array<string, mixed>, transitorio: bool}
     */
    private function comVersaoCategoria(LojaVirtualTiktok $vinculo, callable $chamada): array
    {
        $versao = $this->versaoCategorias($vinculo);
        $r = $chamada($versao);

        if (! $r['ok'] && in_array($r['codigo'], self::CODIGOS_VERSAO_CATEGORIA, true)) {
            $versao = $versao === 'v2' ? 'v1' : 'v2';
            $r = $chamada($versao);
        }

        if ($r['ok']) {
            Cache::put('tiktok:catver:'.$vinculo->getKey(), $versao, now()->addDays(30));
        }

        return $r;
    }

    private function versaoCategorias(LojaVirtualTiktok $vinculo): string
    {
        $lembrada = Cache::get('tiktok:catver:'.$vinculo->getKey());

        if (in_array($lembrada, ['v1', 'v2'], true)) {
            return $lembrada;
        }

        return in_array(strtoupper((string) $vinculo->shop_region), self::REGIOES_V2, true) ? 'v2' : 'v1';
    }

    /**
     * @param  array<string, mixed>  $dados
     */
    private static function motivoReprovacao(array $dados): string
    {
        $motivos = [];

        foreach ((array) ($dados['audit']['audit_failed_reasons'] ?? $dados['audit_failed_reasons'] ?? []) as $falha) {
            if (! is_array($falha)) {
                continue;
            }

            foreach ((array) ($falha['suggestions'] ?? $falha['reasons'] ?? []) as $texto) {
                if (is_string($texto) && trim($texto) !== '') {
                    $motivos[] = trim($texto);
                }
            }
        }

        return $motivos === []
            ? 'Reprovado na análise da TikTok. Veja os detalhes no Seller Center.'
            : mb_substr('Reprovado na análise: '.implode(' ', array_unique($motivos)), 0, 255);
    }

    /** Remove controles, junta espaços e limita repetições (a TikTok recusa mais de 9 caracteres iguais seguidos). */
    private static function limpar(string $texto): string
    {
        $texto = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $texto) ?? '';
        $texto = preg_replace('/(.)\1{9,}/us', '$1$1$1', $texto) ?? '';

        return trim(preg_replace('/\s{2,}/u', ' ', $texto) ?? '');
    }

    private static function numero(mixed $valor): ?float
    {
        if (is_int($valor) || is_float($valor)) {
            return (float) $valor;
        }

        $texto = trim((string) $valor);

        if ($texto === '') {
            return null;
        }

        $texto = str_replace(',', '.', preg_replace('/[^\d,.\-]/', '', $texto) ?? '');

        return is_numeric($texto) ? (float) $texto : null;
    }

    private static function normalizar(string $valor): string
    {
        return mb_strtoupper(trim($valor), 'UTF-8');
    }

    private static function moedaDaRegiao(string $regiao): string
    {
        return match (strtoupper($regiao)) {
            'US' => 'USD',
            'GB' => 'GBP',
            'MX' => 'MXN',
            default => 'BRL',
        };
    }

    /**
     * @param  array{criados: int, vinculados: int, erros: int, ignorados: int, midias_descartadas?: int}  $resumo
     * @return array{ok: bool, message: string, data: array<string, mixed>}
     */
    private function resultado(array $resumo, ?string $interrompida = null): array
    {
        $partes = [];

        if ($resumo['criados'] > 0) {
            $partes[] = $resumo['criados'].' criado(s) na TikTok (em análise)';
        }

        if ($resumo['vinculados'] > 0) {
            $partes[] = $resumo['vinculados'].' já existia(m) na TikTok e foi(ram) vinculado(s), sem duplicar';
        }

        if ($resumo['ignorados'] > 0) {
            $partes[] = $resumo['ignorados'].' já vinculado(s)';
        }

        if (($resumo['midias_descartadas'] ?? 0) > 0) {
            $partes[] = 'fotos/vídeo extras de '.$resumo['midias_descartadas'].' produto(s) não foram enviados porque ele(s) já existia(m) na TikTok';
        }

        if ($resumo['erros'] > 0) {
            $partes[] = $resumo['erros'].' com erro (veja a situação de cada produto)';
        }

        $mensagem = $partes === [] ? 'Nada foi publicado.' : ucfirst(implode('; ', $partes)).'.';

        if ($interrompida !== null) {
            $mensagem .= ' Rodada interrompida: '.$interrompida;
        }

        return ['ok' => $resumo['erros'] === 0 && $interrompida === null, 'message' => $mensagem, 'data' => $resumo];
    }

    private function vinculoPronto(LojaVirtual $loja): LojaVirtualTiktok|string
    {
        if (! $loja->ehTiktokShop()) {
            return 'Esta loja não é do tipo TikTok Shop.';
        }

        $vinculo = $loja->tiktok;

        if (! $vinculo || $vinculo->status !== LojaVirtualTiktok::STATUS_CONECTADA) {
            return 'Conecte a conta TikTok Shop antes de publicar produtos.';
        }

        if (blank($vinculo->shop_id)) {
            return 'Selecione a loja TikTok desta loja virtual antes de publicar produtos.';
        }

        return $vinculo;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{ok: bool, message: string, data: array<string, mixed>}
     */
    private function sucesso(string $mensagem, array $data = []): array
    {
        return ['ok' => true, 'message' => $mensagem, 'data' => $data];
    }

    /**
     * @return array{ok: bool, message: string, data: array<string, mixed>}
     */
    private function falha(string $mensagem): array
    {
        return ['ok' => false, 'message' => $mensagem, 'data' => []];
    }
}

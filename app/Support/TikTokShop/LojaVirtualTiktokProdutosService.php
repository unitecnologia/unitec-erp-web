<?php

namespace App\Support\TikTokShop;

use App\Models\LojaVirtual;
use App\Models\LojaVirtualProduto;
use App\Models\LojaVirtualTiktok;
use App\Models\EstoqueReserva;
use App\Models\Product;
use App\Models\ProductEmpresaPreco;
use App\Models\ProductEstoqueSaldo;
use App\Support\Erp\ErpSchema;
use App\Support\Erp\EstoqueReservaService;
use App\Support\Erp\LojaVirtual\LojaVirtualPrecoResolver;
use App\Support\Erp\ProductEstoqueSaldoService;
use App\Support\TikTokShop\Concerns\ImportaPedidosTiktok;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Etapa 2 da TikTok Shop: produtos, preços e estoque.
 *
 * - Os produtos continuam sendo os de loja_virtual_produtos (nada é duplicado nem criado no ERP).
 * - Vínculo ERP ↔ SKU da TikTok: automático pelo SKU do vendedor (código/referência/código de barras
 *   do ERP) ou manual (informando o SKU do vendedor da TikTok).
 * - Preço pela tabela da loja; estoque = físico do estoque da loja − reservas ativas.
 * - Só envia o que mudou desde o último envio (preço e estoque guardados no próprio vínculo).
 *
 * Retornos: ['ok' => bool, 'message' => string, 'data' => array].
 */
final class LojaVirtualTiktokProdutosService
{
    // Etapa 3 (importação de pedidos): reaproveita o cliente de API, as reservas e o vínculo SKU ↔ produto.
    use ImportaPedidosTiktok;

    private const API = '/product/202309/products';

    private const ESTOQUE_MAXIMO = 99999;

    /** Sem mudança de preço/estoque, um SKU que falhou só é reenviado depois deste tempo. */
    private const MINUTOS_REPETIR_ERRO = 60;

    private const COLUNAS_PRODUTO = [
        'id', 'codigo', 'codigo_barras', 'referencia', 'descricao', 'unidade',
        'marca', 'grupo', 'ativo', 'foto_path', 'usa_tab_preco', 'preco_venda',
        'preco_atacado', 'preco_especial', 'estoque', 'updated_at',
    ];

    public function __construct(
        private readonly TiktokApiClient $cliente,
        private readonly LojaVirtualPrecoResolver $precos,
        private readonly ProductEstoqueSaldoService $saldos,
        private readonly EstoqueReservaService $reservas,
    ) {}

    // ------------------------------------------------------------------ consulta e vínculo

    /**
     * Consulta os produtos existentes na TikTok Shop (somente leitura).
     *
     * @return array{ok: bool, message: string, data: array{skus: list<array<string, string>>, truncado: bool}}
     */
    public function consultarProdutos(LojaVirtual $loja, ?string $sellerSku = null): array
    {
        $vinculo = $this->vinculoPronto($loja);

        if (is_string($vinculo)) {
            return $this->falha($vinculo);
        }

        return $this->listarSkus($vinculo, $sellerSku);
    }

    /**
     * Consulta (somente leitura) os SKUs do vendedor informados (a TikTok aceita até 10 por consulta).
     *
     * @param  list<string>  $skus
     * @return array{ok: bool, message: string, data: array{skus: list<array<string, string>>, truncado: bool}}
     */
    public function consultarPorSkus(LojaVirtual $loja, array $skus): array
    {
        $vinculo = $this->vinculoPronto($loja);

        if (is_string($vinculo)) {
            return $this->falha($vinculo);
        }

        return $this->listarSkus($vinculo, array_slice($skus, 0, 10));
    }

    /**
     * Grava o vínculo do produto com um SKU já existente na TikTok (zera o que foi enviado antes).
     *
     * @param  array<string, string>  $sku  produto_id, sku_id, sku
     */
    public function vincularRemoto(LojaVirtualProduto $link, array $sku): void
    {
        $this->gravarVinculo($link, $sku);
    }

    /**
     * Vincula, pelo SKU, os produtos da loja que ainda não têm vínculo.
     *
     * @return array{ok: bool, message: string, data: array<string, mixed>}
     */
    public function vincularAutomatico(LojaVirtual $loja): array
    {
        $vinculo = $this->vinculoPronto($loja);

        if (is_string($vinculo)) {
            return $this->falha($vinculo);
        }

        $remoto = $this->listarSkus($vinculo);

        if (! $remoto['ok']) {
            return $remoto;
        }

        /** @var array<string, list<array<string, string>>> $porSku */
        $porSku = [];

        foreach ($remoto['data']['skus'] as $sku) {
            $chave = $this->normalizar($sku['sku']);

            if ($chave !== '') {
                $porSku[$chave][] = $sku;
            }
        }

        $links = LojaVirtualProduto::query()
            ->where('loja_virtual_id', $loja->id)
            ->with(['product' => static fn ($q) => $q->select(['id', 'codigo', 'codigo_barras', 'referencia'])])
            ->get();

        $emUso = [];

        foreach ($links as $link) {
            if (filled($link->externo_sku_id)) {
                $emUso[(string) $link->externo_sku_id] = true;
            }
        }

        $vinculados = 0;
        $jaVinculados = 0;
        $ambiguos = 0;
        $semCorrespondencia = 0;

        foreach ($links as $link) {
            if ($link->estaVinculadoExterno()) {
                $jaVinculados++;

                continue;
            }

            $produto = $link->product;

            if (! $produto) {
                continue;
            }

            $achado = null;
            $duvida = false;

            foreach ([$produto->codigo, $produto->referencia, $produto->codigo_barras] as $candidato) {
                $chave = $this->normalizar((string) $candidato);

                if ($chave === '' || ! isset($porSku[$chave])) {
                    continue;
                }

                $livres = array_values(array_filter(
                    $porSku[$chave],
                    static fn (array $s): bool => ! isset($emUso[$s['sku_id']]),
                ));

                if (count($livres) === 1 && count($porSku[$chave]) === 1) {
                    $achado = $livres[0];

                    break;
                }

                $duvida = true;
            }

            if ($achado === null) {
                $duvida ? $ambiguos++ : $semCorrespondencia++;

                continue;
            }

            $this->gravarVinculo($link, $achado);
            $emUso[$achado['sku_id']] = true;
            $vinculados++;
        }

        $naoVinculadosTikTok = array_values(array_filter(
            $remoto['data']['skus'],
            static fn (array $s): bool => ! isset($emUso[$s['sku_id']]),
        ));

        return $this->sucesso(
            $this->mensagemVinculo($vinculados, $jaVinculados, $semCorrespondencia + $ambiguos),
            [
                'vinculados' => $vinculados,
                'ja_vinculados' => $jaVinculados,
                'sem_correspondencia' => $semCorrespondencia,
                'ambiguos' => $ambiguos,
                'tiktok_total' => count($remoto['data']['skus']),
                'tiktok_sem_vinculo' => count($naoVinculadosTikTok),
                'tiktok_sem_vinculo_exemplos' => array_slice(array_map(
                    static fn (array $s): string => $s['sku'] !== '' ? $s['sku'] : $s['sku_id'],
                    $naoVinculadosTikTok,
                ), 0, 8),
                'truncado' => $remoto['data']['truncado'],
            ],
        );
    }

    /**
     * Vínculo manual: o usuário informa o SKU do vendedor cadastrado na TikTok Shop.
     *
     * @return array{ok: bool, message: string, data: array<string, mixed>}
     */
    public function vincularManual(LojaVirtual $loja, int $productId, string $sellerSku): array
    {
        $sellerSku = trim($sellerSku);

        if ($sellerSku === '') {
            return $this->falha('Informe o SKU do produto na TikTok Shop.');
        }

        $vinculo = $this->vinculoPronto($loja);

        if (is_string($vinculo)) {
            return $this->falha($vinculo);
        }

        $link = LojaVirtualProduto::query()
            ->where('loja_virtual_id', $loja->id)
            ->where('product_id', $productId)
            ->first();

        if (! $link) {
            return $this->falha('Salve a loja com este produto antes de vincular.');
        }

        $remoto = $this->listarSkus($vinculo, $sellerSku);

        if (! $remoto['ok']) {
            return $remoto;
        }

        $chave = $this->normalizar($sellerSku);
        $achados = array_values(array_filter(
            $remoto['data']['skus'],
            fn (array $s): bool => $this->normalizar($s['sku']) === $chave,
        ));

        if ($achados === []) {
            return $this->falha('SKU "'.Str::limit($sellerSku, 60, '').'" não encontrado na TikTok Shop.');
        }

        if (count($achados) > 1) {
            return $this->falha('Há mais de um produto com este SKU na TikTok Shop. Ajuste o SKU no Seller Center.');
        }

        $emOutro = LojaVirtualProduto::query()
            ->where('loja_virtual_id', $loja->id)
            ->where('externo_sku_id', $achados[0]['sku_id'])
            ->whereKeyNot($link->getKey())
            ->exists();

        if ($emOutro) {
            return $this->falha('Este SKU da TikTok Shop já está vinculado a outro produto desta loja.');
        }

        $this->gravarVinculo($link, $achados[0]);

        return $this->sucesso('Produto vinculado ao SKU '.$achados[0]['sku'].'.', ['sku_id' => $achados[0]['sku_id']]);
    }

    /**
     * @return array{ok: bool, message: string, data: array<string, mixed>}
     */
    public function desvincular(LojaVirtual $loja, int $productId): array
    {
        $link = LojaVirtualProduto::query()
            ->where('loja_virtual_id', $loja->id)
            ->where('product_id', $productId)
            ->first();

        if (! $link) {
            return $this->falha('Produto não encontrado nesta loja.');
        }

        LojaVirtualProduto::query()->whereKey($link->getKey())->toBase()->update([
            'externo_produto_id' => null, 'externo_sku_id' => null, 'externo_sku' => null,
            'externo_deposito_id' => null, 'externo_moeda' => null,
            'sync_preco' => null, 'sync_estoque' => null, 'sync_em' => null,
            'sync_erro' => null, 'sync_erro_em' => null, 'sync_erro_chave' => null,
        ]);

        return $this->sucesso('Vínculo removido. O produto continua na loja e na TikTok Shop.');
    }

    // ------------------------------------------------------------------ preço e estoque

    /**
     * Envia à TikTok somente os preços e estoques que mudaram desde o último envio.
     *
     * @return array{ok: bool, message: string, data: array<string, mixed>}
     */
    public function sincronizar(LojaVirtual $loja, bool $forcar = false): array
    {
        $vinculo = $this->vinculoPronto($loja);

        if (is_string($vinculo)) {
            return $this->falha($vinculo);
        }

        $trava = Cache::lock('tiktok:sync:'.$loja->getKey(), 600);

        if (! $trava->get()) {
            return $this->falha('Já existe uma sincronização desta loja em andamento.');
        }

        try {
            $inicio = now()->getTimestamp();
            $r = $this->executarSincronizacao($loja, $vinculo, $forcar);
            $this->gravarMarca($loja, $inicio, completa: true, pendentes: (array) ($r['data']['pendentes'] ?? []));

            return $r;
        } finally {
            $trava->release();
        }
    }

    /**
     * Sincronização automática (a cada minuto): olha só o que PODE ter mudado e só envia o que mudou.
     *
     * - Sem alterações desde a última rodada: nenhuma requisição à TikTok e nenhuma gravação.
     * - Candidatos = produtos vinculados cujo cadastro/preço da empresa/saldo/reserva/vínculo mudou
     *   desde a última rodada + os que ainda não têm base de envio, com erro ou adiados.
     * - Para cada candidato compara o valor FINAL de hoje com o último enviado (várias alterações viram
     *   um envio só) e manda separadamente preço e/ou estoque, apenas o que mudou.
     * - A cada `tiktok.sync_completa_minutos` (ou se a configuração da loja mudou) faz uma conferência
     *   completa, que cobre qualquer alteração que não tenha deixado rastro por produto.
     *
     * @return array{ok: bool, message: string, data: array<string, mixed>}
     */
    public function sincronizarAlteracoes(LojaVirtual $loja): array
    {
        $vinculo = $this->vinculoPronto($loja);

        if (is_string($vinculo)) {
            return $this->falha($vinculo);
        }

        $trava = Cache::lock('tiktok:sync:'.$loja->getKey(), 600);

        if (! $trava->get()) {
            return $this->falha('Já existe uma sincronização desta loja em andamento.');
        }

        try {
            $inicio = now()->getTimestamp();
            $marca = Cache::get(self::chaveMarca($loja));
            $config = self::assinaturaConfiguracao($loja);
            $intervalo = max(1, (int) config('tiktok.sync_completa_minutos', 30)) * 60;
            $completa = ! is_array($marca)
                || ($marca['config'] ?? null) !== $config
                || $inicio - (int) ($marca['completa_em'] ?? 0) >= $intervalo;

            if ($completa) {
                $r = $this->executarSincronizacao($loja, $vinculo, false);
                $this->gravarMarca($loja, $inicio, completa: true, pendentes: (array) ($r['data']['pendentes'] ?? []));

                return $r;
            }

            // Uma leitura leve dos vínculos (sem hidratar produtos): base para detectar o que mudou.
            $links = LojaVirtualProduto::query()
                ->where('loja_virtual_id', $loja->getKey())
                ->whereNotNull('externo_produto_id')
                ->whereNotNull('externo_sku_id')
                ->get(['product_id', 'sync_preco', 'sync_estoque', 'sync_erro', 'updated_at']);

            // No fuso do app (o mesmo dos updated_at gravados); folga de 2 s no relógio: reavaliar é inofensivo.
            $desde = Carbon::now()->setTimestamp(max(0, (int) $marca['desde'] - 2));
            $candidatos = array_map('intval', (array) ($marca['pendentes'] ?? []));

            foreach ($links as $l) {
                if ($l->sync_preco === null || $l->sync_estoque === null || filled($l->sync_erro) || ($l->updated_at && $l->updated_at->gt($desde))) {
                    $candidatos[] = (int) $l->product_id;
                }
            }

            $candidatos = array_merge($candidatos, $this->idsAlteradosDesde($loja, $links->pluck('product_id')->map(static fn ($id): int => (int) $id)->all(), $desde));
            $candidatos = array_values(array_unique($candidatos));

            if ($candidatos === []) {
                Cache::put(self::chaveMarca($loja), array_merge($marca, ['desde' => $inicio]), now()->addDays(7));

                return $this->sucesso('Sem alterações de preço ou estoque.', ['vinculados' => $links->count(), 'candidatos' => 0, 'preco_enviado' => 0, 'estoque_enviado' => 0, 'erros' => 0, 'pendentes' => []]);
            }

            $r = $this->executarSincronizacao($loja, $vinculo, false, $candidatos);
            $this->gravarMarca($loja, $inicio, completa: false, pendentes: (array) ($r['data']['pendentes'] ?? []), anterior: $marca);

            return $r;
        } finally {
            $trava->release();
        }
    }

    /**
     * Produtos vinculados com sinal de alteração depois de $desde. Cada consulta usa o índice do produto
     * (lotes de 500) e traz só ids: nenhuma varredura das tabelas inteiras.
     *
     * @param  list<int>  $produtoIds
     * @return list<int>
     */
    private function idsAlteradosDesde(LojaVirtual $loja, array $produtoIds, Carbon $desde): array
    {
        $achados = [];
        $estoqueId = $loja->estoque_id ? (int) $loja->estoque_id : null;
        $empresaId = (int) $loja->empresa_id;

        foreach (array_chunk($produtoIds, 500) as $lote) {
            // Cadastro (preço próprio, tabelas, estoque global do produto, ativo).
            $achados[] = Product::query()->whereIn('id', $lote)->where('updated_at', '>', $desde)->pluck('id')->all();

            // Reservas criadas, liberadas ou consumidas (qualquer status).
            if (ErpSchema::hasTable('estoque_reservas')) {
                $achados[] = EstoqueReserva::query()->whereIn('product_id', $lote)->where('updated_at', '>', $desde)->distinct()->pluck('product_id')->all();
            }

            // Saldo do depósito da loja.
            if ($estoqueId !== null && ErpSchema::hasTable('product_estoque_saldos')) {
                $achados[] = ProductEstoqueSaldo::query()->whereIn('product_id', $lote)->where('estoque_id', $estoqueId)->where('updated_at', '>', $desde)->pluck('product_id')->all();
            }

            // Preço específico da empresa (não mexe no updated_at do produto).
            if ($empresaId > 0 && ErpSchema::hasTable('product_empresa_precos')) {
                $achados[] = ProductEmpresaPreco::query()->whereIn('product_id', $lote)->where('empresa_id', $empresaId)->where('updated_at', '>', $desde)->pluck('product_id')->all();
            }
        }

        return array_values(array_unique(array_map('intval', array_merge([], ...$achados))));
    }

    private static function chaveMarca(LojaVirtual $loja): string
    {
        return 'tiktok:sync:marca:'.$loja->getKey();
    }

    /** O que, na loja, muda o resultado do cálculo (preço/estoque): mudou ⇒ conferência completa. */
    private static function assinaturaConfiguracao(LojaVirtual $loja): string
    {
        return md5(implode('|', [(int) $loja->empresa_id, (int) $loja->price_table_id, (int) $loja->estoque_id, (int) $loja->ativo]));
    }

    /**
     * @param  list<int>  $pendentes  produtos que ficaram para a próxima rodada
     * @param  array<string, mixed>|null  $anterior
     */
    private function gravarMarca(LojaVirtual $loja, int $inicio, bool $completa, array $pendentes, ?array $anterior = null): void
    {
        Cache::put(self::chaveMarca($loja), [
            'desde' => $inicio,
            'completa_em' => $completa ? $inicio : (int) ($anterior['completa_em'] ?? $inicio),
            'config' => self::assinaturaConfiguracao($loja),
            'pendentes' => array_slice(array_values(array_unique(array_map('intval', $pendentes))), 0, 2000),
        ], now()->addDays(7));
    }

    /**
     * Contagens baratas para a tela (uma consulta).
     *
     * @return array{vinculados: int, total: int, com_erro: int, ultimo_envio: string|null}
     */
    public function resumo(LojaVirtual $loja): array
    {
        $linhas = LojaVirtualProduto::query()
            ->where('loja_virtual_id', $loja->id)
            ->get(['externo_sku_id', 'sync_erro', 'sync_em']);

        $ultimo = $linhas->max('sync_em');

        return [
            'total' => $linhas->count(),
            'vinculados' => $linhas->filter(fn ($l): bool => filled($l->externo_sku_id))->count(),
            'com_erro' => $linhas->filter(fn ($l): bool => filled($l->externo_sku_id) && filled($l->sync_erro))->count(),
            'ultimo_envio' => $ultimo ? $ultimo->format('d/m/Y H:i') : null,
        ];
    }

    /**
     * @return array{ok: bool, message: string, data: array<string, mixed>}
     */
    private function executarSincronizacao(LojaVirtual $loja, LojaVirtualTiktok $vinculo, bool $forcar, ?array $apenasProdutos = null): array
    {
        $links = LojaVirtualProduto::query()
            ->where('loja_virtual_id', $loja->id)
            ->whereNotNull('externo_produto_id')
            ->whereNotNull('externo_sku_id')
            ->when($apenasProdutos !== null, static fn ($q) => $q->whereIn('product_id', $apenasProdutos))
            ->with(['product' => static fn ($q) => $q->select(self::COLUNAS_PRODUTO)])
            ->orderBy('id')
            ->get();

        $resumo = ['vinculados' => $links->count(), 'sem_alteracao' => 0, 'preco_enviado' => 0, 'estoque_enviado' => 0, 'erros' => 0, 'adiados' => 0, 'pendentes' => []];

        if ($links->isEmpty()) {
            return $this->sucesso($apenasProdutos !== null ? 'Sem alterações de preço ou estoque.' : 'Nenhum produto vinculado à TikTok Shop. Vincule os produtos pelo SKU primeiro.', $resumo);
        }

        $produtos = $links->pluck('product')->filter()->values();
        $ids = $produtos->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $estoqueId = $loja->estoque_id ? (int) $loja->estoque_id : null;

        $precosErp = $this->precos->resolveMany(
            $produtos,
            (int) $loja->empresa_id,
            $loja->price_table_id ? (int) $loja->price_table_id : null,
        );
        $fisicos = $this->saldos->fisicoParaProdutos($ids, $estoqueId);
        $reservados = $this->reservas->totaisReservadosAtivosParaProdutos($ids, $estoqueId);

        $limite = max(1, (int) config('tiktok.sync_max_produtos', 100));
        $grupos = [];

        foreach ($links as $link) {
            $produto = $link->product;

            if (! $produto) {
                continue;
            }

            $publicado = $link->ativo && $produto->ativo;
            $disponivel = (int) floor((float) ($fisicos[$produto->id] ?? 0) - (float) ($reservados[$produto->id] ?? 0));
            $desejado = [
                'preco' => round((float) ($precosErp[$produto->id] ?? 0), 2),
                // Despublicado/inativo no ERP: zera na TikTok para não vender o que não deve.
                'estoque' => $publicado ? max(0, min(self::ESTOQUE_MAXIMO, $disponivel)) : 0,
            ];

            $chave = md5($desejado['preco'].'|'.$desejado['estoque']);

            if (! $forcar && filled($link->sync_erro) && $link->sync_erro_chave === $chave
                && $link->sync_erro_em !== null && $link->sync_erro_em->gt(now()->subMinutes(self::MINUTOS_REPETIR_ERRO))) {
                $resumo['adiados']++;

                continue;
            }

            if (! $this->mudou($link, $desejado) && blank($link->sync_erro)) {
                $resumo['sem_alteracao']++;

                continue;
            }

            $grupos[(string) $link->externo_produto_id][] = ['link' => $link, 'desejado' => $desejado, 'chave' => $chave];
        }

        $concluidos = [];

        foreach (array_slice($grupos, 0, $limite, true) as $produtoId => $itens) {
            $r = $this->sincronizarProduto((string) $produtoId, $itens, $vinculo, $loja);

            $resumo['preco_enviado'] += $r['preco'];
            $resumo['estoque_enviado'] += $r['estoque'];
            $resumo['erros'] += $r['erros'];
            $resumo['sem_alteracao'] += $r['iguais'];

            if ($r['abortar']) {
                $resumo['adiados'] += count($grupos) - 1;

                break;
            }

            $concluidos[$produtoId] = true;
        }

        // O que não foi concluído (limite por rodada ou falha transitória) volta como candidato na próxima.
        foreach ($grupos as $produtoId => $itens) {
            if (! isset($concluidos[$produtoId])) {
                foreach ($itens as $i) {
                    $resumo['pendentes'][] = (int) $i['link']->product_id;
                }
            }
        }

        if (count($grupos) > $limite) {
            $resumo['adiados'] += count($grupos) - $limite;
        }

        // Rodada automática sem envio nem erro novo: sem gravação no banco.
        if ($apenasProdutos === null || $resumo['preco_enviado'] + $resumo['estoque_enviado'] + $resumo['erros'] > 0) {
            $loja->forceFill(['catalogo_sincronizado_em' => now()])->saveQuietly();
        }

        $mensagem = $resumo['preco_enviado'] + $resumo['estoque_enviado'] === 0 && $resumo['erros'] === 0
            ? 'Tudo já estava atualizado na TikTok Shop (nada para enviar).'
            : sprintf('Enviado: %d preço(s) e %d estoque(s).', $resumo['preco_enviado'], $resumo['estoque_enviado']);

        if ($resumo['erros'] > 0) {
            $mensagem .= ' '.$resumo['erros'].' SKU(s) com erro (veja a coluna TikTok).';
        }

        if ($resumo['adiados'] > 0) {
            $mensagem .= ' '.$resumo['adiados'].' adiado(s) para a próxima rodada.';
        }

        return ['ok' => $resumo['erros'] === 0, 'message' => $mensagem, 'data' => $resumo];
    }

    /**
     * @param  list<array{link: LojaVirtualProduto, desejado: array{preco: float, estoque: int}, chave: string}>  $itens
     * @return array{preco: int, estoque: int, erros: int, iguais: int, abortar: bool}
     */
    private function sincronizarProduto(string $produtoId, array $itens, LojaVirtualTiktok $vinculo, LojaVirtual $loja): array
    {
        $saida = ['preco' => 0, 'estoque' => 0, 'erros' => 0, 'iguais' => 0, 'abortar' => false];

        /** @var array<int, true> $falhas SKUs com erro nesta rodada (um SKU conta uma vez) */
        $falhas = [];
        $falhar = function (LojaVirtualProduto $link, string $mensagem, string $chave) use (&$falhas): void {
            $this->registrarErro($link, $mensagem, $chave);
            $falhas[(int) $link->getKey()] = true;
        };

        // Primeira vez neste produto: descobre depósito/moeda e o que já está igual na TikTok.
        if (collect($itens)->contains(fn (array $i): bool => blank($i['link']->externo_moeda))) {
            $detalhe = $this->detalhar($vinculo, $produtoId);

            if (! $detalhe['ok']) {
                foreach ($itens as $i) {
                    $falhar($i['link'], $detalhe['message'], $i['chave']);
                }

                $saida['erros'] = count($falhas);
                $saida['abortar'] = $detalhe['transitorio'];

                return $saida;
            }

            foreach ($itens as $k => $i) {
                $itens[$k]['link'] = $this->aplicarDetalhe($i['link'], $detalhe['data']['skus'][(string) $i['link']->externo_sku_id] ?? null, $i['desejado'], $vinculo);
            }
        }

        $precos = [];
        $estoques = [];

        foreach ($itens as $i) {
            $link = $i['link'];

            if ($link->sync_preco !== null && ! $this->precoMudou($link, $i['desejado']['preco']) && $this->estoqueIgual($link, $i['desejado']['estoque'])) {
                $saida['iguais']++;
                $this->limparErro($link);

                continue;
            }

            if ($this->precoMudou($link, $i['desejado']['preco'])) {
                if ($i['desejado']['preco'] <= 0) {
                    $falhar($link, 'Preço zerado no ERP: nada enviado.', $i['chave']);
                } else {
                    $precos[] = $i;
                }
            }

            if (! $this->estoqueIgual($link, $i['desejado']['estoque'])) {
                if ((string) $link->externo_deposito_id === 'MULTIPLOS') {
                    $falhar($link, 'SKU com mais de um depósito na TikTok: ajuste o estoque no Seller Center.', $i['chave']);
                } else {
                    $estoques[] = $i;
                }
            }
        }

        if ($precos !== []) {
            $corpo = ['skus' => array_map(static fn (array $i): array => [
                'id' => (string) $i['link']->externo_sku_id,
                'price' => [
                    'amount' => number_format($i['desejado']['preco'], 2, '.', ''),
                    'currency' => (string) ($i['link']->externo_moeda ?: 'BRL'),
                ],
            ], $precos)];

            $r = $this->cliente->executar($vinculo, 'POST', self::API.'/'.rawurlencode($produtoId).'/prices/update', [], $corpo);

            foreach ($precos as $i) {
                if ($r['ok']) {
                    $this->gravarEnviado($i['link'], ['sync_preco' => $i['desejado']['preco']]);
                    $saida['preco']++;
                } else {
                    $falhar($i['link'], 'Preço: '.$r['message'], $i['chave']);
                }
            }

            if (! $r['ok'] && $r['transitorio']) {
                $saida['abortar'] = true;
                $saida['erros'] = count($falhas);

                return $saida;
            }
        }

        if ($estoques !== []) {
            $corpo = ['skus' => array_map(static function (array $i): array {
                $linha = [];

                if (filled($i['link']->externo_deposito_id)) {
                    $linha['warehouse_id'] = (string) $i['link']->externo_deposito_id;
                }

                $linha['quantity'] = $i['desejado']['estoque'];

                return ['id' => (string) $i['link']->externo_sku_id, 'inventory' => [$linha]];
            }, $estoques)];

            $r = $this->cliente->executar($vinculo, 'POST', self::API.'/'.rawurlencode($produtoId).'/inventory/update', [], $corpo);

            foreach ($estoques as $i) {
                if ($r['ok']) {
                    $this->gravarEnviado($i['link'], ['sync_estoque' => $i['desejado']['estoque']]);
                    $saida['estoque']++;
                } else {
                    $falhar($i['link'], 'Estoque: '.$r['message'], $i['chave']);
                }
            }

            if (! $r['ok'] && $r['transitorio']) {
                $saida['abortar'] = true;
            }
        }

        // Quem foi enviado sem falha nesta rodada deixa de mostrar o erro antigo.
        foreach ($itens as $i) {
            if (! isset($falhas[(int) $i['link']->getKey()])) {
                $this->limparErro($i['link']);
            }
        }

        $saida['erros'] = count($falhas);

        return $saida;
    }

    // ------------------------------------------------------------------ API da TikTok

    /**
     * @return array{ok: bool, message: string, data: array{skus: list<array<string, string>>, truncado: bool}}
     */
    private function listarSkus(LojaVirtualTiktok $vinculo, string|array|null $sellerSku = null): array
    {
        $corpo = [
            'status' => 'ALL',
            'product_field_options' => ['id', 'title', 'status', 'skus'],
            'sku_field_options' => ['id', 'seller_sku'],
        ];

        $filtro = array_values(array_filter(
            array_map(static fn ($s): string => trim((string) $s), is_array($sellerSku) ? $sellerSku : [(string) $sellerSku]),
            static fn (string $s): bool => $s !== '',
        ));

        if ($filtro !== []) {
            $corpo['seller_skus'] = $filtro;
        }

        $maxPaginas = max(1, (int) config('tiktok.sync_max_paginas', 20));
        $token = '';
        $skus = [];
        $truncado = false;

        for ($pagina = 1; $pagina <= $maxPaginas; $pagina++) {
            $query = ['page_size' => '100'];

            if ($token !== '') {
                $query['page_token'] = $token;
            }

            $r = $this->cliente->executar($vinculo, 'POST', self::API.'/search', $query, $corpo);

            if (! $r['ok']) {
                return $this->falha($r['message']);
            }

            foreach ((array) ($r['data']['products'] ?? []) as $produto) {
                if (! is_array($produto) || ! filled($produto['id'] ?? null)) {
                    continue;
                }

                if (strtoupper((string) ($produto['status'] ?? '')) === 'DELETED') {
                    continue;
                }

                foreach ((array) ($produto['skus'] ?? []) as $sku) {
                    if (! is_array($sku) || ! filled($sku['id'] ?? null)) {
                        continue;
                    }

                    $skus[] = [
                        'produto_id' => (string) $produto['id'],
                        'sku_id' => (string) $sku['id'],
                        'sku' => trim((string) ($sku['seller_sku'] ?? '')),
                        'titulo' => Str::limit(trim((string) ($produto['title'] ?? '')), 200, ''),
                        'status' => strtoupper((string) ($produto['status'] ?? '')),
                    ];
                }
            }

            $token = (string) ($r['data']['next_page_token'] ?? '');

            if ($token === '') {
                break;
            }

            if ($pagina === $maxPaginas) {
                $truncado = true;
            }
        }

        return $this->sucesso('OK', ['skus' => $skus, 'truncado' => $truncado]);
    }

    /**
     * @return array{ok: bool, message: string, transitorio: bool, data: array{skus: array<string, array<string, mixed>>}}
     */
    private function detalhar(LojaVirtualTiktok $vinculo, string $produtoId): array
    {
        $r = $this->cliente->executar($vinculo, 'GET', self::API.'/'.rawurlencode($produtoId));

        if (! $r['ok']) {
            return ['ok' => false, 'message' => $r['message'], 'transitorio' => $r['transitorio'], 'data' => ['skus' => []]];
        }

        $skus = [];

        foreach ((array) ($r['data']['skus'] ?? []) as $sku) {
            if (! is_array($sku) || ! filled($sku['id'] ?? null)) {
                continue;
            }

            $depositos = [];
            $quantidade = 0;

            foreach ((array) ($sku['inventory'] ?? []) as $inv) {
                if (is_array($inv)) {
                    if (filled($inv['warehouse_id'] ?? null)) {
                        $depositos[] = (string) $inv['warehouse_id'];
                    }

                    $quantidade += (int) ($inv['quantity'] ?? 0);
                }
            }

            $preco = $sku['price']['sale_price'] ?? $sku['price']['tax_exclusive_price'] ?? null;

            $skus[(string) $sku['id']] = [
                'depositos' => array_values(array_unique($depositos)),
                'estoque' => $quantidade,
                'preco' => is_numeric($preco) ? round((float) $preco, 2) : null,
                'moeda' => strtoupper(trim((string) ($sku['price']['currency'] ?? ''))),
            ];
        }

        return ['ok' => true, 'message' => 'OK', 'transitorio' => false, 'data' => ['skus' => $skus]];
    }

    // ------------------------------------------------------------------ vínculo no banco

    /**
     * @param  array<string, string>  $sku
     */
    private function gravarVinculo(LojaVirtualProduto $link, array $sku): void
    {
        LojaVirtualProduto::query()->whereKey($link->getKey())->toBase()->update([
            'externo_produto_id' => $sku['produto_id'],
            'externo_sku_id' => $sku['sku_id'],
            'externo_sku' => Str::limit($sku['sku'], 120, ''),
            'externo_deposito_id' => null,
            'externo_moeda' => null,
            'sync_preco' => null,
            'sync_estoque' => null,
            'sync_em' => null,
            'sync_erro' => null,
            'sync_erro_em' => null,
            'sync_erro_chave' => null,
        ]);
    }

    /**
     * Grava depósito/moeda e, quando o que já está na TikTok é igual ao desejado, a linha de base
     * (evita o primeiro envio desnecessário).
     *
     * @param  array<string, mixed>|null  $remoto
     * @param  array{preco: float, estoque: int}  $desejado
     */
    private function aplicarDetalhe(LojaVirtualProduto $link, ?array $remoto, array $desejado, LojaVirtualTiktok $vinculo): LojaVirtualProduto
    {
        $depositos = (array) ($remoto['depositos'] ?? []);
        $moeda = (string) ($remoto['moeda'] ?? '');

        $dados = [
            'externo_deposito_id' => count($depositos) > 1 ? 'MULTIPLOS' : ($depositos[0] ?? null),
            'externo_moeda' => $moeda !== '' ? $moeda : ($this->moedaDaRegiao((string) $vinculo->shop_region)),
        ];

        if ($remoto !== null) {
            if ($remoto['preco'] !== null && abs((float) $remoto['preco'] - $desejado['preco']) < 0.005) {
                $dados['sync_preco'] = $desejado['preco'];
            }

            if (count($depositos) <= 1 && (int) $remoto['estoque'] === $desejado['estoque']) {
                $dados['sync_estoque'] = $desejado['estoque'];
            }
        }

        LojaVirtualProduto::query()->whereKey($link->getKey())->toBase()->update($dados);

        return $link->fresh() ?? $link;
    }

    /**
     * @param  array<string, mixed>  $campos
     */
    private function gravarEnviado(LojaVirtualProduto $link, array $campos): void
    {
        // O erro (se houver) é limpo no fim da rodada, só para quem não falhou em nenhuma chamada.
        LojaVirtualProduto::query()->whereKey($link->getKey())->toBase()->update($campos + ['sync_em' => now()]);
    }

    private function registrarErro(LojaVirtualProduto $link, string $mensagem, string $chave): void
    {
        LojaVirtualProduto::query()->whereKey($link->getKey())->toBase()->update([
            'sync_erro' => mb_substr($mensagem, 0, 255),
            'sync_erro_em' => now(),
            'sync_erro_chave' => $chave,
        ]);
    }

    private function limparErro(LojaVirtualProduto $link): void
    {
        if (filled($link->sync_erro)) {
            LojaVirtualProduto::query()->whereKey($link->getKey())->toBase()->update([
                'sync_erro' => null, 'sync_erro_em' => null, 'sync_erro_chave' => null,
            ]);
        }
    }

    // ------------------------------------------------------------------ utilidades

    /**
     * @param  array{preco: float, estoque: int}  $desejado
     */
    private function mudou(LojaVirtualProduto $link, array $desejado): bool
    {
        return $link->sync_preco === null
            || $link->sync_estoque === null
            || $this->precoMudou($link, $desejado['preco'])
            || ! $this->estoqueIgual($link, $desejado['estoque']);
    }

    private function precoMudou(LojaVirtualProduto $link, float $preco): bool
    {
        return $link->sync_preco === null || abs((float) $link->sync_preco - $preco) >= 0.005;
    }

    private function estoqueIgual(LojaVirtualProduto $link, int $estoque): bool
    {
        return $link->sync_estoque !== null && (int) $link->sync_estoque === $estoque;
    }

    private function normalizar(string $valor): string
    {
        return mb_strtoupper(trim($valor), 'UTF-8');
    }

    private function moedaDaRegiao(string $regiao): string
    {
        return match (strtoupper($regiao)) {
            'US' => 'USD',
            'GB' => 'GBP',
            'MX' => 'MXN',
            default => 'BRL',
        };
    }

    private function mensagemVinculo(int $vinculados, int $jaVinculados, int $pendentes): string
    {
        $texto = $vinculados.' produto(s) vinculado(s) pelo SKU';

        if ($jaVinculados > 0) {
            $texto .= ', '.$jaVinculados.' já estavam vinculados';
        }

        if ($pendentes > 0) {
            $texto .= ', '.$pendentes.' sem SKU correspondente (vincule manualmente)';
        }

        return $texto.'.';
    }

    /**
     * @return LojaVirtualTiktok|string vínculo pronto, ou a mensagem do motivo
     */
    private function vinculoPronto(LojaVirtual $loja): LojaVirtualTiktok|string
    {
        if (! $loja->ehTiktokShop()) {
            return 'Esta loja não é do tipo TikTok Shop.';
        }

        $vinculo = $loja->tiktok;

        if (! $vinculo || $vinculo->status !== LojaVirtualTiktok::STATUS_CONECTADA) {
            return 'Conecte a conta TikTok Shop antes de sincronizar produtos.';
        }

        if (blank($vinculo->shop_id)) {
            return 'Selecione a loja TikTok desta loja virtual antes de sincronizar produtos.';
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

<?php

namespace App\Support\Erp\Os;

use App\Models\EstoqueReserva;
use App\Models\OrdemServico;
use App\Models\OrdemServicoItem;
use App\Models\Product;
use App\Models\ProductComposition;
use App\Models\User;
use App\Support\Erp\EstoqueNegativoPolicy;
use App\Support\Erp\ProductEstoqueSaldoService;
use App\Support\Erp\VendedorEstoque;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reserva de peças de OS no mesmo estoque_reservas do Força de Vendas.
 *
 * - Incluir/alterar peça → sincroniza reserva
 * - Excluir peça / cancelar OS → libera
 * - Encaminhar p/ faturamento → mantém reserva ativa
 * - Faturar → consome reserva + baixa física (OsFaturamentoService)
 *
 * Não altera o fluxo de reserva de pedidos FV.
 */
final class OsEstoqueReservaService
{
    public const PLATAFORMA_OS = 'os';

    public function __construct(
        private readonly ProductEstoqueSaldoService $saldos = new ProductEstoqueSaldoService(),
    ) {}

    public function habilitado(): bool
    {
        return Schema::hasTable('estoque_reservas')
            && Schema::hasColumn('estoque_reservas', 'ordem_servico_id');
    }

    /**
     * Alinha reservas ativas da OS com as peças atuais (idempotente; sem duplicar).
     */
    public function sincronizar(OrdemServico $os, ?User $user = null): void
    {
        if (! $this->habilitado()) {
            return;
        }

        if ($os->situacao === OrdemServico::SITUACAO_CANCELADA) {
            $this->liberar($os);

            return;
        }

        if (in_array($os->situacao, [
            OrdemServico::SITUACAO_FINALIZADA,
            OrdemServico::SITUACAO_ENTREGUE,
        ], true)) {
            // Faturada: não recria; faturamento consome.
            return;
        }

        DB::transaction(function () use ($os, $user): void {
            $travada = OrdemServico::query()->whereKey($os->id)->lockForUpdate()->first();
            if (! $travada instanceof OrdemServico) {
                return;
            }

            $travada->loadMissing(['itens.product', 'atendente', 'cliente']);

            $estoqueId = $this->estoqueIdDaOs($travada);
            $desejadas = $this->linhasDesejadas($travada);
            $ativas = EstoqueReserva::query()
                ->where('ordem_servico_id', $travada->id)
                ->where('status', EstoqueReserva::STATUS_ATIVA)
                ->lockForUpdate()
                ->get();

            $keptIds = [];
            $empresa = \App\Models\Empresa::query()->find($travada->empresa_id);

            // Ordem fixa por produto: duas OS simultâneas travam os mesmos produtos na mesma
            // sequência (sem deadlock).
            usort($desejadas, static fn (array $a, array $b): int => ((int) $a['product']->id) <=> ((int) $b['product']->id));

            foreach ($desejadas as $linha) {
                /** @var Product $product */
                $product = $linha['product'];
                $itemId = (int) $linha['item_id'];
                $qtd = round((float) $linha['quantidade'], 3);

                if ($qtd <= 0 || $product->is_servico) {
                    continue;
                }

                // Trava o produto ANTES de conferir o saldo: a verificação e a gravação da
                // reserva passam a ser atômicas entre OS diferentes.
                Product::query()->whereKey($product->id)->lockForUpdate()->first();

                $existente = $ativas->first(static function (EstoqueReserva $r) use ($itemId, $product, $keptIds): bool {
                    return ! in_array((int) $r->id, $keptIds, true)
                        && (int) $r->ordem_servico_item_id === $itemId
                        && (int) $r->product_id === (int) $product->id;
                });

                // A API regrava os itens da OS (ids novos). A reserva do mesmo produto é
                // reaproveitada em vez de liberada e recriada a cada sincronização.
                if (! $existente instanceof EstoqueReserva) {
                    $existente = $ativas->first(static function (EstoqueReserva $r) use ($product, $keptIds): bool {
                        return ! in_array((int) $r->id, $keptIds, true)
                            && (int) $r->product_id === (int) $product->id;
                    });
                }

                if ($existente instanceof EstoqueReserva) {
                    $qtdAtual = round((float) $existente->quantidade, 3);
                    $mudouQtd = abs($qtdAtual - $qtd) > 0.0005;
                    $mudouEstoque = (int) ($existente->estoque_id ?? 0) !== (int) ($estoqueId ?? 0);
                    $mudouItem = $itemId > 0 && (int) ($existente->ordem_servico_item_id ?? 0) !== $itemId;
                    if ($mudouQtd || $mudouEstoque || $mudouItem) {
                        if ($qtd > $qtdAtual + 0.0005) {
                            $this->assertDisponivelParaAumento($product, $qtd - $qtdAtual, $estoqueId, (int) $travada->id, $empresa);
                        }
                        $existente->forceFill([
                            'quantidade' => $qtd,
                            'estoque_id' => $estoqueId,
                            'ordem_servico_item_id' => $itemId > 0 ? $itemId : null,
                        ])->save();
                    }
                    $keptIds[] = (int) $existente->id;

                    continue;
                }

                $this->assertDisponivelParaAumento($product, $qtd, $estoqueId, (int) $travada->id, $empresa);

                $criada = EstoqueReserva::query()->create([
                    'product_id' => $product->id,
                    'estoque_id' => $estoqueId,
                    'quantidade' => $qtd,
                    'ordem_servico_id' => $travada->id,
                    'ordem_servico_item_id' => $itemId > 0 ? $itemId : null,
                    'vendedor_id' => $travada->atendente_id,
                    'vendedor_nome' => $travada->atendente?->nome,
                    'user_id' => $user?->id ?? $travada->usuario_id,
                    'empresa_id' => $travada->empresa_id,
                    'plataforma' => self::PLATAFORMA_OS,
                    'cliente_nome' => $travada->clienteNome(),
                    'pedido_numero' => (string) $travada->numero,
                    'status' => EstoqueReserva::STATUS_ATIVA,
                ]);
                $keptIds[] = (int) $criada->id;
            }

            foreach ($ativas as $reserva) {
                if (! in_array((int) $reserva->id, $keptIds, true)) {
                    $reserva->forceFill([
                        'status' => EstoqueReserva::STATUS_LIBERADA,
                        'liberada_at' => now(),
                    ])->save();
                }
            }
        });
    }

    public function liberar(OrdemServico $os): void
    {
        if (! $this->habilitado()) {
            return;
        }

        EstoqueReserva::query()
            ->where('ordem_servico_id', $os->id)
            ->where('status', EstoqueReserva::STATUS_ATIVA)
            ->update([
                'status' => EstoqueReserva::STATUS_LIBERADA,
                'liberada_at' => now(),
            ]);
    }

    /**
     * No faturamento: marca reserva como consumida (mantém histórico; sai do disponível).
     */
    public function consumir(OrdemServico $os): void
    {
        if (! $this->habilitado()) {
            return;
        }

        EstoqueReserva::query()
            ->where('ordem_servico_id', $os->id)
            ->where('status', EstoqueReserva::STATUS_ATIVA)
            ->update([
                'status' => EstoqueReserva::STATUS_CONSUMIDA,
                'consumida_at' => now(),
            ]);
    }

    /**
     * Repara todas as OS abertas/em andamento (ou uma específica).
     *
     * @return int quantidade de OS sincronizadas
     */
    public function repararAbertas(?int $ordemServicoId = null): int
    {
        if (! $this->habilitado()) {
            return 0;
        }

        $query = OrdemServico::query()
            ->whereIn('situacao', [
                OrdemServico::SITUACAO_ABERTA,
                OrdemServico::SITUACAO_ANDAMENTO,
            ]);

        if ($ordemServicoId !== null && $ordemServicoId > 0) {
            $query->whereKey($ordemServicoId);
        }

        $count = 0;
        $query->orderBy('id')->chunkById(50, function ($ordens) use (&$count): void {
            foreach ($ordens as $os) {
                $this->sincronizar($os);
                $count++;
            }
        });

        return $count;
    }

    /**
     * @return list<array{item_id: int, product: Product, quantidade: float}>
     */
    private function linhasDesejadas(OrdemServico $os): array
    {
        $linhas = [];

        foreach ($os->itens as $item) {
            if (! $item instanceof OrdemServicoItem) {
                continue;
            }
            if (mb_strtoupper(trim((string) $item->tipo), 'UTF-8') !== 'P') {
                continue;
            }
            if (! $item->product_id || ! $item->product) {
                continue;
            }

            $qtd = (float) $item->qtd;
            if ($qtd <= 0) {
                continue;
            }

            foreach ($this->expandirProduto($item->product, $qtd) as $linha) {
                $linhas[] = [
                    'item_id' => (int) $item->id,
                    'product' => $linha['product'],
                    'quantidade' => $linha['quantidade'],
                ];
            }
        }

        return $linhas;
    }

    /**
     * @return list<array{product: Product, quantidade: float}>
     */
    private function expandirProduto(Product $product, float $quantidade, array $visited = []): array
    {
        if ($product->is_servico) {
            return [];
        }

        if (! $product->is_composicao) {
            return [['product' => $product, 'quantidade' => $quantidade]];
        }

        $kitId = (int) $product->id;
        if (isset($visited[$kitId])) {
            return [['product' => $product, 'quantidade' => $quantidade]];
        }
        $visited[$kitId] = true;

        $linhas = [];
        $componentes = ProductComposition::query()
            ->where('product_id', $product->id)
            ->with('componentProduct')
            ->get();

        foreach ($componentes as $componente) {
            $comp = $componente->componentProduct;
            if ($comp === null || $comp->is_servico) {
                continue;
            }
            $qtd = $quantidade * (float) $componente->quantidade;
            foreach ($this->expandirProduto($comp, $qtd, $visited) as $sub) {
                $linhas[] = $sub;
            }
        }

        return $linhas !== [] ? $linhas : [['product' => $product, 'quantidade' => $quantidade]];
    }

    private function estoqueIdDaOs(OrdemServico $os): ?int
    {
        $vendedorId = $os->atendente_id ? (int) $os->atendente_id : null;
        if ($vendedorId === null) {
            return null;
        }

        $info = VendedorEstoque::fromVendedorId($vendedorId);

        return isset($info['id']) && $info['id'] ? (int) $info['id'] : null;
    }

    private function assertDisponivelParaAumento(
        Product $product,
        float $quantidadeExtra,
        ?int $estoqueId,
        int $ignorarOsId,
        ?\App\Models\Empresa $empresa = null,
    ): void {
        if ($quantidadeExtra <= 0) {
            return;
        }

        // Mesmo critério do FV: só bloqueia se parâmetro geral estiver ON — na empresa da
        // própria OS (a empresa "atual" da requisição da API pode ser outra/nenhuma).
        if (! EstoqueNegativoPolicy::ativo($empresa)) {
            return;
        }

        $fisico = $this->saldos->fisico((int) $product->id, $estoqueId);
        $reservadoOutros = $this->reservadoAtivoExcetoOs((int) $product->id, $ignorarOsId, $estoqueId);
        $disponivel = $fisico - $reservadoOutros;

        if ($disponivel + 0.0005 < $quantidadeExtra) {
            $desc = trim((string) ($product->descricao ?? $product->codigo ?? 'produto'));
            throw new \RuntimeException(
                'Estoque insuficiente para reservar '.$desc
                .' (disponível: '.number_format($disponivel, 3, ',', '.')
                .', necessário: '.number_format($quantidadeExtra, 3, ',', '.').').'
                .' Bloqueio de estoque negativo está ativo.'
            );
        }
    }

    private function reservadoAtivoExcetoOs(int $productId, int $ignorarOsId, ?int $estoqueId): float
    {
        $query = EstoqueReserva::query()
            ->where('product_id', $productId)
            ->where('status', EstoqueReserva::STATUS_ATIVA)
            ->where(function ($q) use ($ignorarOsId): void {
                $q->whereNull('ordem_servico_id')
                    ->orWhere('ordem_servico_id', '!=', $ignorarOsId);
            });

        if ($estoqueId !== null && Schema::hasColumn('estoque_reservas', 'estoque_id')) {
            $query->where(function ($q) use ($estoqueId): void {
                $q->where('estoque_id', $estoqueId)->orWhereNull('estoque_id');
            });
        }

        return (float) $query->sum('quantidade');
    }
}

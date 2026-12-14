<?php

namespace App\Support\Erp\Compras;

use App\Models\Compra;
use App\Models\CompraItem;
use App\Models\DevolucaoCompra;
use App\Models\DevolucaoCompraItem;
use App\Support\Erp\ErpTimezone;
use App\Support\Erp\NotaFornecedor\NotaFornecedorDevolucaoFiscalService;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Grava (cria/edita) devolução de compra ABERTA.
 *
 * Nada do que vem da tela é confiável além da compra de origem e das quantidades:
 * empresa, fornecedor, produto, preços, totais e saldo devolvível são recalculados
 * aqui, dentro de uma transação, com a devolução e a compra travadas (mesma ordem
 * de lock do finalizar: devolução -> compra), o que serializa gravações/finalizações
 * concorrentes da mesma compra.
 */
final class GravarDevolucaoCompraService
{
    /** @var list<string> */
    private array $avisos = [];

    public function __construct(
        private readonly CompraDevolucaoIndicadorService $indicadores = new CompraDevolucaoIndicadorService(),
        private readonly NotaFornecedorDevolucaoFiscalService $fiscal = new NotaFornecedorDevolucaoFiscalService(),
    ) {}

    /**
     * @param  array<int, float|int|string>  $qtdPorCompraItemId  compra_item_id => quantidade a devolver
     * @param  array{data?: ?string, observacoes?: ?string, troca_em_garantia?: bool}  $dados
     *
     * @throws DomainException
     */
    public function gravar(
        ?int $devolucaoId,
        int $compraId,
        array $qtdPorCompraItemId,
        array $dados,
        ?int $empresaId,
        ?int $usuarioId,
    ): DevolucaoCompra {
        $this->avisos = [];

        $gravada = DB::transaction(function () use ($devolucaoId, $compraId, $qtdPorCompraItemId, $dados, $empresaId, $usuarioId): DevolucaoCompra {
            $devolucao = null;

            if ($devolucaoId) {
                $devolucao = DevolucaoCompra::query()
                    ->whereKey($devolucaoId)
                    ->when($empresaId, fn ($q, int $eid) => $q->where('empresa_id', $eid))
                    ->lockForUpdate()
                    ->first();

                if (! $devolucao) {
                    throw new DomainException('Devolução de compra não encontrada.');
                }

                if ($devolucao->situacao !== DevolucaoCompra::SITUACAO_ABERTA) {
                    throw new DomainException('Somente devolução aberta pode ser gravada.');
                }

                // Regravar apagaria itens sem vínculo (migrados do legado): não altera o dado, só avisa.
                if ($devolucao->itens()->whereNull('compra_item_id')->exists()) {
                    throw new DomainException(
                        'Esta devolução possui itens sem vínculo com a compra de origem (migrada do legado) e não pode ser regravada. Finalize ou cancele.'
                    );
                }
            }

            $compra = Compra::query()
                ->whereKey($compraId)
                ->where('status', Compra::STATUS_FECHADA)
                ->when($empresaId, fn ($q, int $eid) => $q->where('empresa_id', $eid))
                ->lockForUpdate()
                ->first();

            if (! $compra) {
                throw new DomainException('Compra não encontrada ou não elegível para devolução (somente compras finalizadas).');
            }

            $compra->loadMissing('fornecedor');

            $compraItens = CompraItem::query()
                ->with(['notaFornecedorItem', 'product'])
                ->where('compra_id', $compra->id)
                ->orderBy('id')
                ->get()
                ->keyBy(fn (CompraItem $item): int => (int) $item->id);

            $solicitadas = [];
            foreach ($qtdPorCompraItemId as $compraItemId => $qtd) {
                $qtd = round((float) $qtd, 3);

                if ($qtd <= 0) {
                    continue;
                }

                $compraItemId = (int) $compraItemId;

                if (! $compraItens->has($compraItemId)) {
                    throw new DomainException('Item informado não pertence à compra de origem.');
                }

                $solicitadas[$compraItemId] = round(($solicitadas[$compraItemId] ?? 0) + $qtd, 3);
            }

            if ($solicitadas === []) {
                throw new DomainException('Informe ao menos um item com quantidade.');
            }

            ksort($solicitadas);

            $linhas = [];
            $total = 0.0;

            // Saldo já devolvido de todos os itens pedidos em 2 consultas (não 2 por item).
            $jaDevolvidas = $this->fiscal->quantidadesJaDevolvidas(
                $compraItens->only(array_keys($solicitadas)),
                $devolucao?->id,
            );

            foreach ($solicitadas as $compraItemId => $qtd) {
                /** @var CompraItem $compraItem */
                $compraItem = $compraItens->get($compraItemId);
                $descricao = (string) ($compraItem->product?->descricao ?? 'ITEM');

                try {
                    $this->fiscal->assertQuantidadePermitida(
                        $compraItem,
                        $qtd,
                        $devolucao?->id,
                        $jaDevolvidas[$compraItemId] ?? 0.0,
                    );
                } catch (DomainException $e) {
                    throw new DomainException(
                        "Quantidade devolvida de \"{$descricao}\" excede o disponível. ".$e->getMessage()
                    );
                }

                $preco = round((float) $compraItem->valor_unitario, 4);
                $totalLinha = round($qtd * $preco, 2);
                $total = round($total + $totalLinha, 2);

                $linhas[$compraItemId] = [
                    'product_id' => $compraItem->product_id ? (int) $compraItem->product_id : null,
                    'compra_item_id' => $compraItemId,
                    'produto_codigo' => (string) ($compraItem->product?->codigo ?? '') ?: null,
                    'produto_descricao' => mb_strtoupper($descricao, 'UTF-8') ?: null,
                    'qtd' => $qtd,
                    'qtd_comprada' => round($this->fiscal->quantidadeOriginal($compraItem), 3),
                    'preco' => $preco,
                    'total' => $totalLinha,
                ];
            }

            $momento = ErpTimezone::toLocal();
            $data = $this->validarData((string) ($dados['data'] ?? ''), $compra, $momento);
            $observacoes = $this->normalizarObservacoes((string) ($dados['observacoes'] ?? ''));

            $attributes = [
                'empresa_id' => $compra->empresa_id,
                'compra_id' => (int) $compra->id,
                'compra_numero' => (string) $compra->numero ?: null,
                'fornecedor_id' => $compra->fornecedor_id ? (int) $compra->fornecedor_id : null,
                'fornecedor_nome' => mb_strtoupper(trim((string) ($compra->fornecedor?->nome_razao ?? '')), 'UTF-8') ?: null,
                'usuario_id' => $usuarioId,
                'data' => $data,
                'hora' => $momento->format('H:i:s'),
                'tipo_devolucao' => $this->indicadores->classificarTipo(
                    (int) $compra->id,
                    $solicitadas,
                    $devolucao?->id,
                ),
                'observacoes' => $observacoes,
                'troca_em_garantia' => (bool) ($dados['troca_em_garantia'] ?? false),
                'total' => $total,
            ];

            if ($devolucao) {
                // Situação nunca é reescrita aqui: só devolução aberta chega neste ponto.
                $devolucao->update($attributes);
            } else {
                $devolucao = DevolucaoCompra::query()->create([
                    'numero' => DevolucaoCompra::nextNumero(),
                    'situacao' => DevolucaoCompra::SITUACAO_ABERTA,
                    ...$attributes,
                ]);
            }

            $existentes = $devolucao->itens()->get()->keyBy(
                fn (DevolucaoCompraItem $item): int => (int) ($item->compra_item_id ?? 0)
            );

            $mantidos = [];
            $seq = 0;

            foreach ($linhas as $compraItemId => $linha) {
                $seq++;
                $dadosItem = ['item' => $seq, ...$linha];
                $existente = $existentes->get($compraItemId);

                if ($existente) {
                    $existente->update($dadosItem);
                    $mantidos[] = (int) $existente->id;

                    continue;
                }

                $mantidos[] = (int) $devolucao->itens()->create($dadosItem)->id;
            }

            $devolucao->itens()->whereNotIn('id', $mantidos)->delete();

            return $devolucao->fresh(['itens']) ?? $devolucao;
        });

        $this->avisos = $this->avisosOutrasAbertas($gravada);

        return $gravada;
    }

    public const OBSERVACOES_MAX = 250;

    /**
     * Data da devolução: vazia = hoje; senão precisa ser uma data real (AAAA-MM-DD),
     * não futura e não anterior à entrada/emissão da compra de origem.
     *
     * @throws DomainException
     */
    private function validarData(string $valor, Compra $compra, CarbonInterface $agora): string
    {
        $valor = trim($valor);

        if ($valor === '') {
            return $agora->format('Y-m-d');
        }

        $data = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $valor, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1])
            ? $valor
            : null;

        if ($data === null || (int) $m[1] < 1900) {
            throw new DomainException('Data da devolução inválida.');
        }

        if ($data > $agora->format('Y-m-d')) {
            throw new DomainException('A data da devolução não pode ser futura.');
        }

        $origem = ($compra->data_entrada ?? $compra->data_emissao)?->format('Y-m-d');

        if ($origem !== null && $origem <= $agora->format('Y-m-d') && $data < $origem) {
            throw new DomainException('A data da devolução não pode ser anterior à data da compra ('.Carbon::parse($origem)->format('d/m/Y').').');
        }

        return $data;
    }

    /**
     * Observação em texto simples, sem caracteres de controle, até {@see OBSERVACOES_MAX}.
     *
     * @throws DomainException
     */
    private function normalizarObservacoes(string $valor): ?string
    {
        $valor = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $valor));

        if (mb_strlen($valor) > self::OBSERVACOES_MAX) {
            throw new DomainException('A observação pode ter no máximo '.self::OBSERVACOES_MAX.' caracteres.');
        }

        return $valor !== '' ? $valor : null;
    }

    /**
     * Avisos da última gravação (não bloqueiam e não reservam quantidade).
     *
     * @return list<string>
     */
    public function avisos(): array
    {
        return $this->avisos;
    }

    /**
     * Outras devoluções ABERTAS da mesma compra que já incluem algum dos mesmos itens.
     * Só informa: a quantidade só é consumida na finalização, então quem finalizar primeiro
     * fica com o saldo e a outra será barrada pela validação do servidor.
     *
     * @return list<string>
     */
    private function avisosOutrasAbertas(DevolucaoCompra $devolucao): array
    {
        $meusItens = $devolucao->itens->pluck('qtd', 'compra_item_id');

        if ($meusItens->isEmpty()) {
            return [];
        }

        $outros = DevolucaoCompraItem::query()
            ->whereIn('compra_item_id', $meusItens->keys()->all())
            ->whereHas('devolucao', function ($q) use ($devolucao): void {
                $q->where('compra_id', (int) $devolucao->compra_id)
                    ->where('situacao', DevolucaoCompra::SITUACAO_ABERTA)
                    ->where('id', '!=', (int) $devolucao->id);
            })
            ->with('devolucao:id,numero')
            ->get(['devolucao_compra_id', 'compra_item_id', 'qtd']);

        if ($outros->isEmpty()) {
            return [];
        }

        $numeros = $outros
            ->map(fn (DevolucaoCompraItem $i): string => '#'.ltrim((string) ($i->devolucao?->numero ?? $i->devolucao_compra_id), '0'))
            ->unique()
            ->values()
            ->implode(', ');

        $aviso = 'Existem outras devoluções abertas para o mesmo item desta compra ('.$numeros.'). '
            .'A quantidade não fica reservada: a primeira devolução finalizada consome o saldo.';

        $porItem = $outros->groupBy('compra_item_id');
        $compraItens = CompraItem::query()
            ->with('notaFornecedorItem')
            ->whereIn('id', $porItem->keys()->all())
            ->get()
            ->keyBy(fn (CompraItem $i): int => (int) $i->id);
        $jaDevolvidas = $this->fiscal->quantidadesJaDevolvidas($compraItens, (int) $devolucao->id);

        $excedeu = $porItem->contains(function ($linhas, $compraItemId) use ($meusItens, $compraItens, $jaDevolvidas, $devolucao): bool {
            $compraItem = $compraItens->get((int) $compraItemId);

            if (! $compraItem) {
                return false;
            }

            $soma = round((float) $linhas->sum('qtd') + (float) ($meusItens[$compraItemId] ?? 0), 3);
            $devolvivel = $this->fiscal->quantidadeDevolvivel(
                $compraItem,
                (int) $devolucao->id,
                $jaDevolvidas[(int) $compraItemId] ?? 0.0,
            );

            return $soma > $devolvivel + 0.00001;
        });

        if ($excedeu) {
            $aviso .= ' Somadas, as quantidades abertas excedem o saldo disponível de pelo menos um item.';
        }

        return [$aviso];
    }
}

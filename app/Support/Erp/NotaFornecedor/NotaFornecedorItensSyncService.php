<?php

namespace App\Support\Erp\NotaFornecedor;

use App\Models\CompraItem;
use App\Models\NotaFornecedor;
use App\Models\NotaFornecedorItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Upsert de itens da nota fornecedor a partir do XML.
 * Preserva IDs (FK em compra_itens). Nunca faz DELETE+INSERT geral.
 */
final class NotaFornecedorItensSyncService
{
    public function __construct(
        private readonly NotaFornecedorFiscalSnapshotParser $parser = new NotaFornecedorFiscalSnapshotParser(),
    ) {}

    /**
     * @return array{synced: int, inconsistencias: int, removidos: int}
     */
    public function sync(NotaFornecedor $nota): array
    {
        $xml = trim((string) ($nota->xml ?? ''));

        if ($xml === '') {
            return ['synced' => 0, 'inconsistencias' => 0, 'removidos' => 0];
        }

        $parsed = $this->parser->parseItens($xml);

        if ($parsed === null) {
            return ['synced' => 0, 'inconsistencias' => 0, 'removidos' => 0];
        }

        return DB::transaction(function () use ($nota, $parsed): array {
            $synced = 0;
            $inconsistencias = 0;
            $seenSet = [];
            $now = now();

            $existentesPorNItem = NotaFornecedorItem::query()
                ->where('nota_fornecedor_id', $nota->id)
                ->get()
                ->keyBy(static fn (NotaFornecedorItem $item): int => (int) $item->n_item);

            $idsExistentes = $existentesPorNItem
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->all();

            $vinculadosSet = $idsExistentes !== []
                ? array_fill_keys(
                    CompraItem::query()
                        ->whereIn('nota_fornecedor_item_id', $idsExistentes)
                        ->distinct()
                        ->pluck('nota_fornecedor_item_id')
                        ->map(static fn ($id): int => (int) $id)
                        ->all(),
                    true,
                )
                : [];

            $novosParaInserir = [];

            foreach ($parsed as $row) {
                $nItem = (int) $row['n_item'];
                $seenSet[$nItem] = true;

                /** @var NotaFornecedorItem|null $existente */
                $existente = $existentesPorNItem->get($nItem);

                $cfopXml = $row['cfop'] !== '' ? $row['cfop'] : null;

                $comercial = [
                    'c_prod' => $row['c_prod'] !== '' ? $row['c_prod'] : null,
                    'c_ean' => $row['c_ean'] !== '' ? $row['c_ean'] : null,
                    'descricao' => $row['descricao'] !== '' ? $row['descricao'] : null,
                    'ncm' => $row['ncm'] !== '' ? $row['ncm'] : null,
                    'cfop' => $existente
                        ? $this->preservarCfopEntrada($existente->cfop, $cfopXml)
                        : $cfopXml,
                    'unidade' => $row['unidade'] !== '' ? $row['unidade'] : null,
                    'quantidade' => round((float) $row['quantidade'], 4),
                    'valor_unitario' => round((float) $row['valor_unitario'], 4),
                    'valor_total' => round((float) $row['valor_total'], 2),
                ];

                $novoSnapshot = $row['fiscal_snapshot'];

                if ($existente === null) {
                    $novosParaInserir[] = [
                        'nota_fornecedor_id' => $nota->id,
                        'n_item' => $nItem,
                        ...$comercial,
                        'fiscal_snapshot' => json_encode($novoSnapshot, JSON_UNESCAPED_UNICODE),
                        'fiscal_inconsistente' => false,
                        'fiscal_snapshot_conflito' => null,
                        'fiscal_inconsistente_em' => null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                    $synced++;

                    continue;
                }

                $vinculado = isset($vinculadosSet[(int) $existente->id]);
                $snapshotMudou = ! $this->parser->snapshotsIguais(
                    $existente->fiscal_snapshot,
                    $novoSnapshot,
                );

                $updates = $comercial;

                if ($vinculado && $snapshotMudou) {
                    $updates['fiscal_inconsistente'] = true;
                    $updates['fiscal_snapshot_conflito'] = $novoSnapshot;
                    $updates['fiscal_inconsistente_em'] = $now;
                    // Mantém fiscal_snapshot histórico — não sobrescreve.
                    $inconsistencias++;

                    Log::warning('Snapshot fiscal divergente em item de nota já vinculado à compra.', [
                        'nota_fornecedor_id' => $nota->id,
                        'nota_fornecedor_item_id' => $existente->id,
                        'n_item' => $nItem,
                    ]);
                } else {
                    $updates['fiscal_snapshot'] = $novoSnapshot;

                    if (! $vinculado) {
                        $updates['fiscal_inconsistente'] = false;
                        $updates['fiscal_snapshot_conflito'] = null;
                        $updates['fiscal_inconsistente_em'] = null;
                    }
                }

                $existente->forceFill($updates);
                if ($existente->isDirty()) {
                    $existente->save();
                }
                $synced++;
            }

            if ($novosParaInserir !== []) {
                foreach (array_chunk($novosParaInserir, 200) as $chunk) {
                    NotaFornecedorItem::query()->insert($chunk);
                }
            }

            $orphanIds = [];
            foreach ($existentesPorNItem as $nItem => $itemExistente) {
                if (isset($seenSet[(int) $nItem])) {
                    continue;
                }
                if (isset($vinculadosSet[(int) $itemExistente->id])) {
                    continue;
                }
                $orphanIds[] = (int) $itemExistente->id;
            }

            $removidos = 0;
            if ($orphanIds !== []) {
                $removidos = NotaFornecedorItem::query()
                    ->whereIn('id', $orphanIds)
                    ->delete();
            }

            return [
                'synced' => $synced,
                'inconsistencias' => $inconsistencias,
                'removidos' => $removidos,
            ];
        });
    }

    /**
     * O XML traz CFOP de saída. Se a compra já gravou o CFOP de entrada, o sync não o substitui.
     */
    private function preservarCfopEntrada(?string $atual, ?string $doXml): ?string
    {
        $gravado = preg_replace('/\D/', '', (string) $atual) ?? '';
        $xml = preg_replace('/\D/', '', (string) $doXml) ?? '';
        $entrada = strlen($gravado) === 4 && in_array($gravado[0], ['1', '2', '3'], true);
        $saida = strlen($xml) === 4 && in_array($xml[0], ['5', '6', '7'], true);

        if ($entrada && $saida) {
            return $gravado;
        }

        return $doXml;
    }
}

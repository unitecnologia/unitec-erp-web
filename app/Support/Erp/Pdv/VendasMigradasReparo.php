<?php

namespace App\Support\Erp\Pdv;

use App\Models\Person;
use App\Models\Venda;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reparo pontual de vendas PDV importadas (ex.: SCV) para que os relatórios de retaguarda as enxerguem.
 *
 * O Relatório de Vendas Geral (e dashboards) leem `vendas`/`venda_itens`; o PDV do ERP grava esse espelho ao fechar
 * a venda (PdvVendaRetaguardaMirrorService). Vendas importadas ficaram só em `pdv_vendas` (venda_id nulo).
 *
 * Escopo seguro para base de cliente em produção:
 *  - só atua em `pdv_vendas.origem` exatamente igual à informada (padrão `scv`);
 *  - nunca altera vendas do Unitec ERP (origem nula/vazia ou outra origem);
 *  - espelho só onde `venda_id` é nulo (não sobrescreve vínculo já existente);
 *  - troco só onde o cabeçalho ainda tem troco 0/nulo.
 *
 * Passos (idempotentes):
 *  1. troco: linha DINHEIRO que na verdade é o troco (soma dos pagamentos − 2×linha = total) vira pdv_vendas.troco;
 *  2. espelho: cria vendas + venda_itens (F = fechado, C = cancelado) e grava pdv_vendas.venda_id;
 *  3. sequência global de números: GREATEST(atual, MAX(numero das vendas)).
 */
final class VendasMigradasReparo
{
    public const SITUACOES = ['F' => Venda::STATUS_FECHADO, 'C' => Venda::STATUS_CANCELADO];

    private const CHUNK = 200;

    /**
     * @return array{candidatas: int, corrigiveis: int, nao_explicadas: int, diferenca_total: float, linhas: list<array<string, mixed>>}
     */
    public function corrigirTroco(string $origem, bool $aplicar, ?string $logCsv = null): array
    {
        $origem = $this->origemObrigatoria($origem);
        $prefix = DB::getTablePrefix();
        $p = $prefix.'p';
        $g = $prefix.'g';

        $candidatas = DB::table('pdv_vendas as p')
            ->join('pdv_venda_pagamentos as g', 'g.pdv_venda_id', '=', 'p.id')
            ->where('p.origem', $origem)
            ->where('p.situacao', 'F')
            ->where(function ($q): void {
                $q->whereNull('p.troco')->orWhere('p.troco', 0);
            })
            ->groupBy('p.id', 'p.total')
            ->havingRaw('SUM('.$g.'.valor) - '.$p.'.total > 0.004')
            ->get(['p.id', 'p.total', DB::raw('SUM('.$g.'.valor) as soma')]);

        $resumo = ['candidatas' => $candidatas->count(), 'corrigiveis' => 0, 'nao_explicadas' => 0, 'diferenca_total' => 0.0, 'linhas' => []];
        $csv = null;
        if ($aplicar && $logCsv !== null && $candidatas->isNotEmpty()) {
            $dir = dirname($logCsv);
            if (! is_dir($dir)) {
                mkdir($dir, 0775, true);
            }
            $csv = fopen($logCsv, 'wb');
            fputcsv($csv, ['pagamento_id', 'pdv_venda_id', 'forma', 'valor', 'troco_gravado']);
        }

        foreach ($candidatas as $c) {
            $troco = round(((float) $c->soma - (float) $c->total) / 2, 2);
            $linha = DB::table('pdv_venda_pagamentos')
                ->where('pdv_venda_id', $c->id)
                ->where('forma', 'DINHEIRO')
                ->whereRaw('ABS(valor - ?) < 0.006', [$troco])
                ->orderByDesc('id')
                ->first(['id', 'forma', 'valor']);

            if ($linha === null) {
                $resumo['nao_explicadas']++;

                continue;
            }

            $resumo['corrigiveis']++;
            $resumo['diferenca_total'] += (float) $linha->valor;

            if (! $aplicar) {
                continue;
            }

            if ($csv !== null) {
                fputcsv($csv, [$linha->id, $c->id, $linha->forma, $linha->valor, number_format($troco, 2, '.', '')]);
            }

            DB::transaction(function () use ($c, $linha, $troco, $origem): void {
                DB::table('pdv_venda_pagamentos')->where('id', $linha->id)->delete();
                DB::table('pdv_vendas')
                    ->where('id', $c->id)
                    ->where('origem', $origem)
                    ->where(function ($q): void {
                        $q->whereNull('troco')->orWhere('troco', 0);
                    })
                    ->update(['troco' => $troco]);
            });
        }

        if ($csv !== null) {
            fclose($csv);
        }

        $resumo['diferenca_total'] = round($resumo['diferenca_total'], 2);

        return $resumo;
    }

    /**
     * @return array{pendentes: int, criadas: int, itens: int, conflitos: int, sem_itens: int, sequencia_atualizada: int|null}
     */
    public function espelhar(string $origem, ?int $empresaId, bool $aplicar): array
    {
        $origem = $this->origemObrigatoria($origem);
        $resumo = [
            'pendentes' => 0,
            'criadas' => 0,
            'itens' => 0,
            'conflitos' => 0,
            'sem_itens' => 0,
            'sequencia_atualizada' => null,
        ];

        $base = fn () => DB::table('pdv_vendas as p')
            ->join('pdv_caixa_sessoes as s', 's.id', '=', 'p.pdv_caixa_sessao_id')
            ->whereNull('p.venda_id')
            ->where('p.origem', $origem)
            ->whereIn('p.situacao', array_keys(self::SITUACOES))
            ->whereNotNull('p.fechado_em')
            ->when($empresaId !== null, fn ($q) => $q->where('s.empresa_id', $empresaId));

        $resumo['pendentes'] = (int) $base()->count();
        if (! $aplicar) {
            return $resumo;
        }

        $consumidor = null;
        $base()->select([
            'p.id', 'p.numero', 'p.person_id', 'p.vendedor_id', 'p.vendedor_nome', 'p.total', 'p.forma_pagamento',
            'p.fiscal', 'p.situacao', 'p.fechado_em', 'p.aberto_em', 's.empresa_id',
        ])->chunkById(self::CHUNK, function ($chunk) use (&$resumo, &$consumidor, $origem): void {
            $ids = $chunk->pluck('id')->all();
            $numeros = $chunk->map(fn ($p): string => (string) $p->numero)->all();
            $existentes = DB::table('vendas')->whereIn('numero', $numeros)->pluck('numero')->flip()->all();

            $formas = DB::table('pdv_venda_pagamentos')
                ->whereIn('pdv_venda_id', $ids)
                ->where('valor', '>', 0)
                ->orderBy('id')
                ->get(['pdv_venda_id', 'forma'])
                ->groupBy('pdv_venda_id')
                ->map(fn ($rows): string => $rows->pluck('forma')->map(fn ($f): string => trim((string) $f))
                    ->filter()->unique()->values()->implode(' / '));

            $linhas = [];
            $aceitas = [];
            foreach ($chunk as $p) {
                $numero = (string) $p->numero;
                if ($numero === '' || isset($existentes[$numero])) {
                    $resumo['conflitos']++;

                    continue;
                }

                $fechado = (string) $p->fechado_em;
                $abertura = $p->aberto_em ? substr((string) $p->aberto_em, 11, 8) : null;

                $linhas[] = [
                    'empresa_id' => $p->empresa_id,
                    'numero' => $numero,
                    'data' => substr($fechado, 0, 10),
                    'hora' => substr($fechado, 11, 8),
                    'hora_abertura' => $abertura,
                    'cliente_id' => $p->person_id ?: ($consumidor ??= (int) Person::resolveConsumidorFinal()->id),
                    'vendedor_id' => $p->vendedor_id,
                    'vendedor_nome' => $p->vendedor_nome,
                    'total' => $p->total,
                    'forma_pagamento' => ($formas[$p->id] ?? '') !== '' ? $formas[$p->id] : (string) ($p->forma_pagamento ?? ''),
                    'status' => self::SITUACOES[$p->situacao],
                    'tipo' => $p->fiscal ? Venda::TIPO_CUPOM : Venda::TIPO_PEDIDO,
                    'plataforma' => Venda::PLATAFORMA_PDV,
                    'created_at' => $fechado,
                    'updated_at' => $fechado,
                ];
                $aceitas[$numero] = $p;
            }

            if ($linhas === []) {
                return;
            }

            DB::transaction(function () use ($linhas, $aceitas, &$resumo, $origem): void {
                DB::table('vendas')->insert($linhas);

                $vendaPorNumero = DB::table('vendas')->whereIn('numero', array_keys($aceitas))->pluck('id', 'numero');
                $vendaPorPdv = [];
                foreach ($aceitas as $numero => $p) {
                    $vendaId = (int) ($vendaPorNumero[$numero] ?? 0);
                    if ($vendaId > 0) {
                        $vendaPorPdv[(int) $p->id] = $vendaId;
                    }
                }

                $fechadoPorPdv = [];
                foreach ($aceitas as $p) {
                    $fechadoPorPdv[(int) $p->id] = $p->fechado_em;
                }
                $itens = [];
                DB::table('pdv_venda_itens')
                    ->whereIn('pdv_venda_id', array_keys($vendaPorPdv))
                    ->whereNotNull('product_id')
                    ->orderBy('id')
                    ->get(['pdv_venda_id', 'product_id', 'quantidade', 'preco_unitario', 'total'])
                    ->each(function ($i) use (&$itens, $vendaPorPdv, $fechadoPorPdv): void {
                        $fechadoEm = $fechadoPorPdv[(int) $i->pdv_venda_id] ?? null;
                        $itens[] = [
                            'venda_id' => $vendaPorPdv[(int) $i->pdv_venda_id],
                            'product_id' => $i->product_id,
                            'quantidade' => $i->quantidade,
                            'valor_item' => $i->preco_unitario,
                            'total' => $i->total,
                            'created_at' => $fechadoEm,
                            'updated_at' => $fechadoEm,
                        ];
                    });

                foreach (array_chunk($itens, 500) as $lote) {
                    DB::table('venda_itens')->insert($lote);
                }

                foreach ($vendaPorPdv as $pdvId => $vendaId) {
                    DB::table('pdv_vendas')
                        ->where('id', $pdvId)
                        ->where('origem', $origem)
                        ->whereNull('venda_id')
                        ->update(['venda_id' => $vendaId]);
                }

                $resumo['criadas'] += count($vendaPorPdv);
                $resumo['itens'] += count($itens);
                $resumo['sem_itens'] += count($vendaPorPdv) - count(array_unique(array_column($itens, 'venda_id')));
            });
        }, 'p.id', 'id');

        $resumo['sequencia_atualizada'] = $this->atualizarSequenciaNumeros();

        return $resumo;
    }

    /**
     * Contagem de proteção: vendas PDV do ERP (origem nula/vazia) e já espelhadas — não devem ser tocadas.
     *
     * @return array{erp_sem_origem: int, erp_com_venda_id: int, migradas_pendentes: int}
     */
    public function contagemProtecao(string $origem): array
    {
        $origem = $this->origemObrigatoria($origem);

        return [
            'erp_sem_origem' => (int) DB::table('pdv_vendas')
                ->where(function ($q): void {
                    $q->whereNull('origem')->orWhere('origem', '');
                })
                ->count(),
            'erp_com_venda_id' => (int) DB::table('pdv_vendas')
                ->where(function ($q): void {
                    $q->whereNull('origem')->orWhere('origem', '');
                })
                ->whereNotNull('venda_id')
                ->count(),
            'migradas_pendentes' => (int) DB::table('pdv_vendas')
                ->where('origem', $origem)
                ->whereNull('venda_id')
                ->whereIn('situacao', array_keys(self::SITUACOES))
                ->whereNotNull('fechado_em')
                ->count(),
        ];
    }

    private function origemObrigatoria(string $origem): string
    {
        $origem = trim($origem);
        if ($origem === '') {
            throw new \InvalidArgumentException('origem das vendas migradas é obrigatória (ex.: scv).');
        }

        return $origem;
    }

    private function atualizarSequenciaNumeros(): ?int
    {
        if (! Schema::hasTable('venda_numero_sequencias')) {
            return null;
        }

        $max = (int) (DB::table('vendas')
            ->whereRaw("numero REGEXP '^[0-9]+$'")
            ->selectRaw('COALESCE(MAX(CAST(numero AS UNSIGNED)), 0) as m')
            ->value('m') ?? 0);

        if ($max <= 0) {
            return null;
        }

        $atual = (int) (DB::table('venda_numero_sequencias')->where('chave', 'global')->value('ultimo_numero') ?? 0);
        $novo = max($atual, $max);
        $now = now();
        if ($atual === 0 && ! DB::table('venda_numero_sequencias')->where('chave', 'global')->exists()) {
            DB::table('venda_numero_sequencias')->insert([
                'chave' => 'global',
                'ultimo_numero' => $novo,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } elseif ($novo > $atual) {
            DB::table('venda_numero_sequencias')->where('chave', 'global')->update([
                'ultimo_numero' => $novo,
                'updated_at' => $now,
            ]);
        }

        return $novo;
    }
}

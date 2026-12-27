<?php

namespace App\Support\Erp\Nfce;

use App\Models\PdvVenda;
use App\Models\PdvVendaNfce;
use Illuminate\Database\Eloquent\Builder;

/**
 * Contadores das abas e totalizadores do rodapé numa única passagem.
 * A query recebida já traz empresa, período, chave e busca, sem filtro de aba.
 */
final class NfceListStatusCounts
{
    /**
     * @param  Builder<PdvVendaNfce>  $querySemAba  empresa/período/busca/chave, sem filtro de aba
     * @return array<string, string> chave da aba => "(N)"
     */
    public static function paraAbas(Builder $querySemAba): array
    {
        $table = $querySemAba->getModel()->getTable();
        $grammar = $querySemAba->getConnection()->getQueryGrammar();
        // wrapTable aplica o prefixo (ex.: unitec_) — obrigatório com STRAIGHT_JOIN.
        $statusCol = $grammar->wrapTable($table).'.'.$grammar->wrap('status');

        $rows = (clone $querySemAba)->toBase()
            ->cloneWithout(['columns', 'orders', 'groups', 'havings', 'limit', 'offset'])
            ->cloneWithoutBindings(['select', 'order'])
            ->selectRaw($statusCol.' as status_key, COUNT(*) as qtd')
            ->groupByRaw($statusCol)
            ->get();

        $byStatus = [];
        foreach ($rows as $row) {
            $byStatus[(string) ($row->status_key ?? '')] = (int) ($row->qtd ?? 0);
        }

        $byStatus[PdvVendaNfce::STATUS_CONTINGENCIA] = ($byStatus[PdvVendaNfce::STATUS_CONTINGENCIA] ?? 0)
            + NfceSubstituicaoPendente::contarForaDaContingencia($querySemAba);

        return self::formatarAbas($byStatus);
    }

    /**
     * Abas e totais (bruto/canceladas) na mesma varredura da base sem aba.
     * Notas simuladas entram na contagem e ficam de fora do dinheiro.
     * Sem período, LEFT JOIN preserva NFC-e sem venda na contagem.
     *
     * Originais canceladas por substituição ({@see NfceSubstituidasCanceladas}) somam na aba
     * Cancelados, no bruto e nas canceladas; o líquido não muda (a venda já está na substituta).
     * Substituta já transmitida com a original pendente ({@see NfceSubstituicaoPendente}) conta
     * também na aba Contingência (só a quantidade; o dinheiro segue pelo status).
     *
     * @param  Builder<PdvVendaNfce>  $querySemAba
     * @param  array{qtd: int, valor: float}|null  $substituidas
     * @return array{abas: array<string, string>, bruto: float, canceladas: float}
     */
    public static function resumo(Builder $querySemAba, ?array $substituidas = null): array
    {
        $query = clone $querySemAba;
        $table = $query->getModel()->getTable();

        if (! NfceListPeriodo::temOrigemVendas($query)) {
            $query->leftJoin(
                (new PdvVenda)->getTable().' as '.NfceListPeriodo::JOIN_ALIAS,
                NfceListPeriodo::JOIN_ALIAS.'.id',
                '=',
                $table.'.pdv_venda_id',
            );
        }

        $grammar = $query->getConnection()->getQueryGrammar();
        $statusCol = $grammar->wrapTable($table).'.'.$grammar->wrap('status');
        $simCol = $grammar->wrapTable($table).'.'.$grammar->wrap('simulada');
        $prefix = (string) $query->getConnection()->getTablePrefix();
        $aliasSql = $prefix !== '' ? $prefix.NfceListPeriodo::JOIN_ALIAS : NfceListPeriodo::JOIN_ALIAS;
        $totalCol = $grammar->wrap($aliasSql).'.'.$grammar->wrap('total');
        $fiscal = '('.$simCol.' = 0 OR '.$simCol.' IS NULL)';

        $statuses = [];
        foreach (array_keys(PdvVendaNfce::tabLabels()) as $tab) {
            foreach (PdvVendaNfce::statusesForTab($tab) as $status) {
                $statuses[$status] = 'q'.count($statuses);
            }
        }

        $select = [];
        foreach ($statuses as $status => $alias) {
            $select[] = 'SUM('.$statusCol.' = '.$grammar->quoteString($status).') AS '.$alias;
        }

        $inList = implode(',', array_map(
            static fn (string $status): string => $grammar->quoteString($status),
            [
                PdvVendaNfce::STATUS_AUTORIZADA,
                PdvVendaNfce::STATUS_CANCELADA,
                PdvVendaNfce::STATUS_CONTINGENCIA,
            ],
        ));
        $select[] = 'COALESCE(SUM(CASE WHEN '.$fiscal.' AND '.$statusCol.' IN ('.$inList.') THEN '.$totalCol.' ELSE 0 END), 0) AS bruto';
        $select[] = 'COALESCE(SUM(CASE WHEN '.$fiscal.' AND '.$statusCol.' = '.$grammar->quoteString(PdvVendaNfce::STATUS_CANCELADA).' THEN '.$totalCol.' ELSE 0 END), 0) AS canceladas';

        $row = $query->toBase()
            ->cloneWithout(['columns', 'orders', 'groups', 'havings', 'limit', 'offset'])
            ->cloneWithoutBindings(['select', 'order'])
            ->selectRaw(implode(', ', $select))
            ->first();

        $byStatus = [];
        foreach ($statuses as $status => $alias) {
            $byStatus[$status] = (int) ($row->{$alias} ?? 0);
        }

        $qtdSubst = (int) ($substituidas['qtd'] ?? 0);
        $valorSubst = (float) ($substituidas['valor'] ?? 0);
        $byStatus[PdvVendaNfce::STATUS_CANCELADA] = ($byStatus[PdvVendaNfce::STATUS_CANCELADA] ?? 0) + $qtdSubst;
        $byStatus[PdvVendaNfce::STATUS_CONTINGENCIA] = ($byStatus[PdvVendaNfce::STATUS_CONTINGENCIA] ?? 0)
            + NfceSubstituicaoPendente::contarForaDaContingencia($querySemAba);

        return [
            'abas' => self::formatarAbas($byStatus),
            'bruto' => round((float) ($row->bruto ?? 0) + $valorSubst, 2),
            'canceladas' => round((float) ($row->canceladas ?? 0) + $valorSubst, 2),
        ];
    }

    /**
     * @param  array<string, int>  $byStatus
     * @return array<string, string>
     */
    private static function formatarAbas(array $byStatus): array
    {
        $out = [];
        foreach (array_keys(PdvVendaNfce::tabLabels()) as $tab) {
            $qtd = 0;
            foreach (PdvVendaNfce::statusesForTab($tab) as $status) {
                $qtd += (int) ($byStatus[$status] ?? 0);
            }
            $out[$tab] = '('.self::formatar($qtd).')';
        }

        return $out;
    }

    private static function formatar(int $qtd): string
    {
        return number_format($qtd, 0, ',', '.');
    }
}

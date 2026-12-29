<?php

namespace App\Support\Erp\Reports;

use App\Support\Erp\ErpTimezone;
use Illuminate\Support\Carbon;

class ContaPagarRelatorio
{
    /**
     * @return array<string, string>
     */
    public static function columnDefinitions(): array
    {
        return [
            'numero' => 'NÚMERO',
            'inclusao' => 'INCLUSÃO',
            'emissao' => 'EMISSÃO',
            'vencimento' => 'VENCIMENTO',
            'pagamento' => 'PAGAMENTO',
            'empresa' => 'EMPRESA',
            'fornecedor' => 'FORNECEDOR',
            'documento' => 'DOCUMENTO',
            'historico' => 'HISTÓRICO',
            'num_compra' => 'NUM. COMPRA',
            'nota_fiscal' => 'NOTA FISCAL',
            'competencia' => 'COMPETÊNCIA',
            'plano_contas' => 'PLANO CONTAS',
            'valor' => 'VALOR',
            'desconto' => 'DESCONTO',
            'juros' => 'JUROS',
            'multa' => 'MULTA',
            'valor_pago' => 'PAGO',
            'saldo' => 'SALDO',
            'valor_corrigido' => 'VLR. CORRIGIDO',
            'situacao' => 'SITUAÇÃO',
        ];
    }

    /**
     * @return list<string>
     */
    public static function defaultColumns(): array
    {
        return [
            'numero',
            'emissao',
            'vencimento',
            'fornecedor',
            'documento',
            'historico',
            'valor',
            'juros',
            'multa',
            'valor_pago',
            'saldo',
            'valor_corrigido',
            'situacao',
        ];
    }

    /**
     * @param  list<string>|null  $requested
     * @return list<string>
     */
    public static function resolveColumns(?array $requested): array
    {
        $allowed = array_keys(static::columnDefinitions());

        if ($requested === null || $requested === []) {
            return static::defaultColumns();
        }

        $columns = [];

        foreach ($requested as $column) {
            if (in_array($column, $allowed, true) && ! in_array($column, $columns, true)) {
                $columns[] = $column;
            }
        }

        return $columns !== [] ? $columns : static::defaultColumns();
    }

    /**
     * @return array<string, string>
     */
    public static function situacaoLabels(): array
    {
        return [
            'todos' => 'Todos',
            'a_pagar' => 'À Pagar',
            'atrasadas' => 'Atrasadas',
            'pagas' => 'Pagas',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function agruparLabels(): array
    {
        return [
            'nenhum' => 'Sem agrupamento',
            'fornecedor' => 'Fornecedor',
            'vencimento' => 'Vencimento',
            'emissao' => 'Emissão',
            'empresa' => 'Empresa',
            'plano' => 'Plano de contas',
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public static function cellValue(array $row, string $column): string
    {
        if (static::isNumericColumn($column)) {
            return static::formatMoney((float) ($row[$column] ?? 0));
        }

        return (string) ($row[$column] ?? '');
    }

    public static function situacaoFromValores(float $saldo, mixed $vencimento, mixed $hoje = null): string
    {
        if ($saldo <= 0) {
            return 'PAGA';
        }

        $hoje = $hoje instanceof \DateTimeInterface
            ? Carbon::parse($hoje)->startOfDay()
            : ErpTimezone::toLocal()->startOfDay();
        $venc = $vencimento ? ErpTimezone::toLocal($vencimento)->startOfDay() : null;

        if ($venc && $venc->lt($hoje)) {
            return 'ATRASADA';
        }

        return 'À PAGAR';
    }

    public static function formatNumero(mixed $numero): string
    {
        $texto = trim((string) ($numero ?? ''));

        if ($texto === '') {
            return '';
        }

        $semZeros = ltrim($texto, '0');

        return $semZeros !== '' ? $semZeros : '0';
    }

    public static function formatDate(mixed $value): string
    {
        if (! filled($value)) {
            return '';
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format('d/m/Y');
        }

        return Carbon::parse((string) $value)->format('d/m/Y');
    }

    public static function formatMoney(float $value): string
    {
        return number_format($value, 2, ',', '.');
    }

    public static function isNumericColumn(string $column): bool
    {
        return in_array($column, [
            'valor',
            'desconto',
            'juros',
            'multa',
            'valor_pago',
            'saldo',
            'valor_corrigido',
        ], true);
    }

    /**
     * @param  list<string>  $visible
     */
    public static function columnWidthPercent(string $column, array $visible): string
    {
        $weights = [
            'numero' => 6,
            'inclusao' => 9,
            'emissao' => 9,
            'vencimento' => 9,
            'pagamento' => 9,
            'empresa' => 12,
            'fornecedor' => 22,
            'documento' => 12,
            'historico' => 14,
            'num_compra' => 8,
            'nota_fiscal' => 9,
            'competencia' => 9,
            'plano_contas' => 12,
            'valor' => 9,
            'desconto' => 8,
            'juros' => 8,
            'multa' => 8,
            'valor_pago' => 9,
            'saldo' => 9,
            'valor_corrigido' => 10,
            'situacao' => 9,
        ];

        $sum = 0;

        foreach ($visible as $key) {
            $sum += $weights[$key] ?? 10;
        }

        $weight = $weights[$column] ?? 10;
        $percent = $sum > 0 ? ($weight / $sum) * 100 : 0;

        return number_format($percent, 2, '.', '').'%';
    }

    /**
     * @param  array<string, float|int>  $totals
     */
    public static function totalsLabel(array $totals, string $prefix): string
    {
        return $prefix
            .'  QTD '.((int) ($totals['qtd'] ?? 0))
            .'  VALOR '.static::formatMoney((float) ($totals['valor'] ?? 0))
            .'  PAGO '.static::formatMoney((float) ($totals['pago'] ?? 0))
            .'  SALDO '.static::formatMoney((float) ($totals['saldo'] ?? 0))
            .'  JUROS '.static::formatMoney((float) ($totals['juros'] ?? 0))
            .'  MULTA '.static::formatMoney((float) ($totals['multa'] ?? 0))
            .'  CORRIGIDO '.static::formatMoney((float) ($totals['valor_corrigido'] ?? 0));
    }
}

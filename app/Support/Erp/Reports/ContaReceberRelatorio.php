<?php

namespace App\Support\Erp\Reports;

use App\Models\ContaReceber;
use App\Support\Erp\ErpTimezone;
use Illuminate\Support\Carbon;

class ContaReceberRelatorio
{
    /**
     * @return array<string, string>
     */
    public static function columnDefinitions(): array
    {
        return [
            'numero' => 'NÚMERO',
            'emissao' => 'EMISSÃO',
            'vencimento' => 'VENCIMENTO',
            'recebimento' => 'RECEBIMENTO',
            'empresa' => 'EMPRESA',
            'cliente' => 'CLIENTE',
            'documento' => 'DOCUMENTO',
            'historico' => 'HISTÓRICO',
            'forma' => 'FORMA',
            'vendedor' => 'VENDEDOR',
            'plano_contas' => 'PLANO CONTAS',
            'valor' => 'VALOR',
            'desconto' => 'DESCONTO',
            'juros' => 'JUROS',
            'multa' => 'MULTA',
            'valor_recebido' => 'RECEBIDO',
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
            'cliente',
            'documento',
            'forma',
            'valor',
            'juros',
            'multa',
            'valor_recebido',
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
            'a_receber' => 'À Receber',
            'atrasadas' => 'Atrasadas',
            'recebidas' => 'Recebidas',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function formaFiltroLabels(): array
    {
        return ['todos' => 'Todos'] + ContaReceber::formaLabels();
    }

    /**
     * @return array<string, string>
     */
    public static function agruparLabels(): array
    {
        return [
            'nenhum' => 'Sem agrupamento',
            'cliente' => 'Cliente',
            'vencimento' => 'Vencimento',
            'empresa' => 'Empresa',
            'forma' => 'Forma de pagamento',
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

    public static function situacaoTitulo(ContaReceber $conta): string
    {
        return static::situacaoFromValores(
            (float) $conta->saldo,
            $conta->vencimento,
            ErpTimezone::toLocal()->startOfDay(),
        );
    }

    public static function situacaoFromValores(float $saldo, mixed $vencimento, mixed $hoje = null): string
    {
        if ($saldo <= 0) {
            return 'RECEBIDA';
        }

        $hoje = $hoje instanceof \DateTimeInterface
            ? Carbon::parse($hoje)->startOfDay()
            : ErpTimezone::toLocal()->startOfDay();
        $venc = $vencimento ? ErpTimezone::toLocal($vencimento)->startOfDay() : null;

        if ($venc && $venc->lt($hoje)) {
            return 'ATRASADA';
        }

        return 'À RECEBER';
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
            'valor_recebido',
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
            'emissao' => 9,
            'vencimento' => 9,
            'recebimento' => 9,
            'empresa' => 12,
            'cliente' => 22,
            'documento' => 12,
            'historico' => 14,
            'forma' => 9,
            'vendedor' => 11,
            'plano_contas' => 12,
            'valor' => 9,
            'desconto' => 8,
            'juros' => 8,
            'multa' => 8,
            'valor_recebido' => 9,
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
            .'  RECEBIDO '.static::formatMoney((float) ($totals['recebido'] ?? 0))
            .'  SALDO '.static::formatMoney((float) ($totals['saldo'] ?? 0))
            .'  JUROS '.static::formatMoney((float) ($totals['juros'] ?? 0))
            .'  MULTA '.static::formatMoney((float) ($totals['multa'] ?? 0))
            .'  CORRIGIDO '.static::formatMoney((float) ($totals['valor_corrigido'] ?? 0));
    }
}

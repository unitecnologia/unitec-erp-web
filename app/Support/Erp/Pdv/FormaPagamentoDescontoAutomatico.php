<?php

namespace App\Support\Erp\Pdv;

/**
 * Desconto automático por finalizadora (PDV F7 e Tela de Vendas).
 * A flag controla a aplicação; o percentual cadastrado pode existir com a flag desligada.
 */
final class FormaPagamentoDescontoAutomatico
{
    /**
     * @param  array<string, mixed>  $pagamento
     */
    public static function isDinheiro(array $pagamento): bool
    {
        return strtolower(trim((string) ($pagamento['tipo'] ?? ''))) === 'dinheiro';
    }

    /**
     * @param  array<int, array<string, mixed>>  $pagamentos
     */
    public static function indexDinheiro(array $pagamentos): ?int
    {
        foreach ($pagamentos as $index => $pagamento) {
            if (self::isDinheiro(is_array($pagamento) ? $pagamento : [])) {
                return (int) $index;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $pagamento
     */
    public static function formaTemDescontoAutomatico(array $pagamento): bool
    {
        if (! (bool) ($pagamento['desconto_automatico'] ?? false)) {
            return false;
        }

        return round((float) ($pagamento['desconto_automatico_percentual'] ?? 0), 2) > 0;
    }

    /**
     * @param  array<string, mixed>  $pagamento
     */
    public static function deveAplicar(
        array $pagamento,
        bool $habilitarDescontoVenda,
        bool $cabecalhoTravado,
        int $quantidadeComValor,
    ): bool {
        if (! $habilitarDescontoVenda || $cabecalhoTravado || $quantidadeComValor > 1) {
            return false;
        }

        return self::formaTemDescontoAutomatico($pagamento);
    }

    /**
     * Digitação da finalizadora: só aplica se o valor cobre o total atual (pagamento integral).
     */
    public static function digitacaoIntegral(float $digitado, float $totalAtual): bool
    {
        return $digitado > 0.009 && ($digitado + 0.009) >= $totalAtual;
    }

    /**
     * @return array{valor: float, pct: float}
     */
    public static function calcular(float $subtotal, float $pctConfigurado, float $maxPctEmpresa): array
    {
        $subtotal = max(0, round($subtotal, 2));
        $pct = min(100, max(0, round($pctConfigurado, 2)));
        $valor = round($subtotal * $pct / 100, 2);

        if ($maxPctEmpresa > 0) {
            $maxValor = round($subtotal * $maxPctEmpresa / 100, 2);
            if ($valor > $maxValor) {
                $valor = $maxValor;
                $pct = $subtotal > 0 ? round(($valor / $subtotal) * 100, 2) : 0.0;
            }
        }

        if ($valor > $subtotal) {
            $valor = $subtotal;
            $pct = $subtotal > 0 ? 100.0 : 0.0;
        }

        return ['valor' => $valor, 'pct' => $pct];
    }

    /**
     * @param  array<int, array<string, mixed>>  $pagamentos
     * @param  callable(array<string, mixed>): float  $valorDe
     */
    public static function quantidadeComValor(array $pagamentos, callable $valorDe): int
    {
        $n = 0;

        foreach ($pagamentos as $pagamento) {
            if (! is_array($pagamento)) {
                continue;
            }

            if ($valorDe($pagamento) > 0.009) {
                $n++;
            }
        }

        return $n;
    }
}

<?php

namespace App\Support\Gestor;

use App\Models\Entrega;
use App\Models\ForcaVendasOrder;
use App\Models\Product;
use App\Support\Erp\Dashboard\ErpDashboardFiscalDocsChart;
use App\Support\Erp\Dashboard\ErpDashboardGauges;
use App\Support\Erp\Dashboard\ErpDashboardPaymentMethodsChart;
use App\Support\Erp\Dashboard\ErpDashboardSalesChart;
use App\Support\Erp\Dashboard\ErpDashboardSalesMetrics;
use App\Support\Erp\Dashboard\ErpDashboardSalesMixChart;
use App\Support\Erp\Financeiro\ErpFinanceiroMetricas;
use App\Support\Erp\ErpTimezone;
use App\Support\Gestor\GestorAprovacaoService;
use Illuminate\Support\Facades\Auth;
use App\Support\Erp\ErpSchema;
use Throwable;

/**
 * Snapshot rápido do Painel Executivo (/gestor).
 *
 * Etapas do produto:
 * 1) Shell app + dashboard + financeiro/vendas/estoque + produtos
 * 2) PWA instalável + cache offline de consultas
 * 3) Central de aprovações
 * 4) Push notifications (HTTPS) — atual
 */
final class GestorExecutivoService
{
    /**
     * @return array<string, mixed>
     */
    public function snapshot(?int $empresaId = null, bool $comFinanceiro = true, bool $comVendas = true, bool $comAprovacoes = true): array
    {
        $empresaId = $empresaId ?: $this->empresaId();
        $empresaArg = $empresaId > 0 ? $empresaId : null;
        $hoje = ErpFinanceiroMetricas::hoje();
        $ontem = $hoje->copy()->subDay();
        $inicioMes = $hoje->copy()->startOfMonth();

        $fatHoje = 0.0;
        $fatOntem = 0.0;
        $fatMes = 0.0;
        $varDia = null;
        if ($comVendas) {
            $fatHoje = ErpDashboardSalesMetrics::faturamentoDia($hoje, $empresaArg);
            $fatOntem = ErpDashboardSalesMetrics::faturamentoDia($ontem, $empresaArg);
            $fatMes = ErpDashboardSalesMetrics::faturamentoPeriodo($inicioMes, $hoje, $empresaArg);
            $varDia = ErpDashboardSalesMetrics::variacaoPercentual($fatHoje, $fatOntem);
        }

        $caixa = 0.0;
        $receberHoje = 0.0;
        $pagarHoje = 0.0;
        $receberVencido = 0.0;
        $pagarVencido = 0.0;
        if ($comFinanceiro) {
            $caixa = ErpFinanceiroMetricas::saldoCaixa(null, $empresaArg);
            $receberHoje = (float) ErpFinanceiroMetricas::receberNoDia($hoje, $empresaArg)['valor'];
            $pagarHoje = (float) ErpFinanceiroMetricas::pagarNoDia($hoje, $empresaArg)['valor'];
            $receberVencido = (float) ErpFinanceiroMetricas::receberVencido($hoje, $empresaArg)['valor'];
            $pagarVencido = (float) ErpFinanceiroMetricas::pagarVencido($hoje, $empresaArg)['valor'];
        }

        $pedidosPendentes = $comVendas ? $this->countPedidosPendentes($empresaId) : 0;
        $entregasPendentes = $this->countEntregasPendentes($empresaId);
        $estoqueBaixo = $this->countEstoqueBaixo($empresaId);

        $saudeVazia = [
            'percent' => 0.0,
            'tone' => 'slate',
            'label' => '',
            'short' => '',
            'message' => '',
            'factors' => [],
        ];

        try {
            $saude = ! $comFinanceiro ? $saudeVazia : ErpDashboardGauges::saudeSnapshot(
                $empresaId > 0 ? $empresaId : null,
                [
                    'saldo' => $caixa,
                    'receber_vencido' => $receberVencido,
                    'pagar_vencido' => $pagarVencido,
                    'faturamento_mes' => $fatMes,
                    // obrigacoes_7d: sem equivalente no snapshot — factorCaixa consulta normalmente.
                ],
            );
        } catch (Throwable) {
            $saude = ! $comFinanceiro ? $saudeVazia : $this->saudeRapida(
                caixa: $caixa,
                fatHoje: $fatHoje,
                fatOntem: $fatOntem,
                receberVencido: $receberVencido,
                pagarVencido: $pagarVencido,
                estoqueBaixo: $estoqueBaixo,
            );
        }

        $metas = [];
        if ($comVendas) {
            try {
                $metas = ErpDashboardGauges::buildVendedores($empresaId > 0 ? $empresaId : null);
            } catch (Throwable) {
                $metas = [];
            }
        }

        $pulso = $this->montarPulso(
            receberVencido: $receberVencido,
            pagarVencido: $pagarVencido,
            estoqueBaixo: $estoqueBaixo,
            pedidosPendentes: $pedidosPendentes,
            entregasPendentes: $entregasPendentes,
            receberHoje: $receberHoje,
            pagarHoje: $pagarHoje,
        );

        $aprovacoes = 0;
        if ($comAprovacoes) {
            try {
                $aprovacoes = app(GestorAprovacaoService::class)->countPendencias($empresaId);
            } catch (Throwable) {
                $aprovacoes = $pedidosPendentes;
            }
        }

        return [
            'mostrar_financeiro' => $comFinanceiro,
            'mostrar_vendas' => $comVendas,
            'mostrar_aprovacoes' => $comAprovacoes,
            'atualizado_em' => ErpFinanceiroMetricas::agoraLabelHora(),
            'saudacao' => $this->saudacao(),
            'faturamento_hoje' => $fatHoje,
            'faturamento_ontem' => $fatOntem,
            'faturamento_mes' => $fatMes,
            'variacao_dia_pct' => $varDia,
            'variacao_dia_hint' => ErpDashboardSalesMetrics::hintVariacaoDia($fatHoje, $fatOntem),
            'caixa' => $caixa,
            'receber_hoje' => $receberHoje,
            'pagar_hoje' => $pagarHoje,
            'receber_vencido' => $receberVencido,
            'pagar_vencido' => $pagarVencido,
            'pedidos_pendentes' => $pedidosPendentes,
            'entregas_pendentes' => $entregasPendentes,
            'estoque_baixo' => $estoqueBaixo,
            'aprovacoes_pendentes' => $aprovacoes,
            'saude' => $saude,
            'metas_vendedores' => array_slice($metas, 0, 6),
            'pulso' => $pulso,
        ];
    }

    /**
     * KPIs leves da tela /gestor/vendas (somente campos usados na view).
     * Não substitui snapshot() do Dashboard/Estoque.
     *
     * @return array{
     *     faturamento_hoje: float,
     *     variacao_dia_hint: string,
     *     faturamento_mes: float,
     *     pedidos_pendentes: int,
     *     entregas_pendentes: int,
     *     metas_vendedores: list<array<string, mixed>>
     * }
     */
    public function vendasSnapshot(?int $empresaId = null): array
    {
        $empresaId = $empresaId ?: $this->empresaId();
        $empresaArg = $empresaId > 0 ? $empresaId : null;
        $hoje = ErpFinanceiroMetricas::hoje();
        $ontem = $hoje->copy()->subDay();
        $inicioMes = $hoje->copy()->startOfMonth();

        $fatHoje = ErpDashboardSalesMetrics::faturamentoDia($hoje, $empresaArg);
        $fatOntem = ErpDashboardSalesMetrics::faturamentoDia($ontem, $empresaArg);
        $fatMes = ErpDashboardSalesMetrics::faturamentoPeriodo($inicioMes, $hoje, $empresaArg);

        $metas = [];
        try {
            $metas = ErpDashboardGauges::buildVendedores($empresaId > 0 ? $empresaId : null);
        } catch (Throwable) {
            $metas = [];
        }

        return [
            'faturamento_hoje' => $fatHoje,
            'variacao_dia_hint' => ErpDashboardSalesMetrics::hintVariacaoDia($fatHoje, $fatOntem),
            'faturamento_mes' => $fatMes,
            'pedidos_pendentes' => $this->countPedidosPendentes($empresaId),
            'entregas_pendentes' => $this->countEntregasPendentes($empresaId),
            'metas_vendedores' => array_slice($metas, 0, 6),
        ];
    }

    /**
     * Indicadores da tela Vendas (mesmos do dashboard ERP).
     * Mix/fiscal/pagamentos vêm com períodos mês e dia no mesmo payload (sem request ao clicar).
     *
     * @return array{
     *     sales: array<string, mixed>,
     *     mix: array{month: array<string, mixed>, day: array<string, mixed>},
     *     fiscal: array{month: array<string, mixed>, day: array<string, mixed>},
     *     payments: array{month: array<string, mixed>, day: array<string, mixed>},
     *     periodDefault: string,
     *     today: string,
     *     monthFrom: string,
     *     monthTo: string
     * }
     */
    public function vendasCharts(?int $empresaId = null): array
    {
        $empresaId = $empresaId ?: $this->empresaId();
        $empresaArg = $empresaId > 0 ? $empresaId : null;
        $hoje = ErpFinanceiroMetricas::hoje()->copy()->startOfDay();
        $inicioMes = $hoje->copy()->startOfMonth();
        $emptyPie = ['labels' => [], 'values' => [], 'colors' => [], 'unit' => 'money'];
        $emptyFiscal = ['labels' => [], 'values' => [], 'amounts' => [], 'colors' => [], 'unit' => 'count', 'empty' => true];

        try {
            $sales = ErpDashboardSalesChart::data($inicioMes, $hoje, $empresaArg);
        } catch (Throwable) {
            $sales = ['defaultFrom' => $inicioMes->toDateString(), 'defaultTo' => $hoje->toDateString(), 'points' => []];
        }

        $sales['today'] = $hoje->toDateString();

        try {
            $mixMonth = ErpDashboardSalesMixChart::data($empresaArg, $inicioMes, $hoje);
        } catch (Throwable) {
            $mixMonth = $emptyPie;
        }

        try {
            $mixDay = ErpDashboardSalesMixChart::data($empresaArg, $hoje, $hoje);
        } catch (Throwable) {
            $mixDay = $emptyPie;
        }

        try {
            $fiscalMonth = ErpDashboardFiscalDocsChart::data($empresaArg, $inicioMes, $hoje);
        } catch (Throwable) {
            $fiscalMonth = $emptyFiscal;
        }

        try {
            $fiscalDay = ErpDashboardFiscalDocsChart::data($empresaArg, $hoje, $hoje);
        } catch (Throwable) {
            $fiscalDay = $emptyFiscal;
        }

        try {
            $paymentsMonth = ErpDashboardPaymentMethodsChart::data($empresaArg, $inicioMes, $hoje);
        } catch (Throwable) {
            $paymentsMonth = $emptyPie;
        }

        try {
            $paymentsDay = ErpDashboardPaymentMethodsChart::data($empresaArg, $hoje, $hoje);
        } catch (Throwable) {
            $paymentsDay = $emptyPie;
        }

        return [
            'sales' => $sales,
            'mix' => ['month' => $mixMonth, 'day' => $mixDay],
            'fiscal' => ['month' => $fiscalMonth, 'day' => $fiscalDay],
            'payments' => ['month' => $paymentsMonth, 'day' => $paymentsDay],
            'periodDefault' => 'month',
            'today' => $hoje->toDateString(),
            'monthFrom' => $inicioMes->toDateString(),
            'monthTo' => $hoje->toDateString(),
        ];
    }

    public function empresaId(): int
    {
        return (int) (session('erp_empresa_id') ?? Auth::user()?->empresa_id ?? 0);
    }

    private function saudacao(): string
    {
        $h = (int) ErpTimezone::toLocal()->format('G');
        $nome = trim((string) (Auth::user()?->name ?? ''));
        $primeiro = $nome !== '' ? explode(' ', $nome)[0] : '';

        $base = match (true) {
            $h < 12 => 'Bom dia',
            $h < 18 => 'Boa tarde',
            default => 'Boa noite',
        };

        return $primeiro !== '' ? "{$base}, {$primeiro}" : $base;
    }

    private function countPedidosPendentes(int $empresaId): int
    {
        try {
            if (! ErpSchema::hasTable((new ForcaVendasOrder)->getTable())) {
                return 0;
            }

            $q = ForcaVendasOrder::query()
                ->where('situacao', ForcaVendasOrder::SITUACAO_PENDENTE)
                ->where('tipo', ForcaVendasOrder::TIPO_PEDIDO);

            if ($empresaId > 0 && ErpSchema::hasColumn((new ForcaVendasOrder)->getTable(), 'empresa_id')) {
                $q->where('empresa_id', $empresaId);
            }

            return (int) $q->count();
        } catch (Throwable) {
            return 0;
        }
    }

    private function countEntregasPendentes(int $empresaId = 0): int
    {
        try {
            if (! ErpSchema::hasTable((new Entrega)->getTable())) {
                return 0;
            }

            $q = Entrega::query()
                ->whereIn('status', Entrega::statusControleFiltro('pendentes'));

            if ($empresaId > 0 && ErpSchema::hasColumn((new Entrega)->getTable(), 'empresa_id')) {
                $q->where('empresa_id', $empresaId);
            }

            return (int) $q->count();
        } catch (Throwable) {
            return 0;
        }
    }

    private function countEstoqueBaixo(int $empresaId = 0): int
    {
        try {
            if (! ErpSchema::hasTable((new Product)->getTable())) {
                return 0;
            }

            $saldos = app(\App\Support\Erp\ProductEstoqueSaldoService::class);
            if ($empresaId > 0 && $saldos->suportaEstoquePorEmpresa($empresaId)) {
                $expr = $saldos->sqlEstoqueEmpresaExpression($saldos->estoqueIdParaEmpresa($empresaId));
                $products = $saldos->tabelaProductsSql();

                return (int) Product::query()
                    ->where('ativo', true)
                    ->where('estoque_minimo', '>', 0)
                    ->whereRaw("{$expr} < {$products}.estoque_minimo")
                    ->count();
            }

            return (int) Product::query()->estoqueCritico()->count();
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * Saúde leve (sem varrer tabela inteira de produtos / margem).
     *
     * @return array{percent: float, tone: string, label: string, short: string, message: string, factors: list<array<string, mixed>>}
     */
    private function saudeRapida(
        float $caixa,
        float $fatHoje,
        float $fatOntem,
        float $receberVencido,
        float $pagarVencido,
        int $estoqueBaixo,
    ): array {
        $vendasPct = 55.0;
        if ($fatOntem > 0) {
            $ratio = $fatHoje / $fatOntem;
            $vendasPct = max(15.0, min(100.0, $ratio * 70));
        } elseif ($fatHoje > 0) {
            $vendasPct = 85.0;
        }

        $caixaPct = $caixa >= 0 ? min(100.0, 60 + ($caixa > 0 ? 25 : 0)) : max(10.0, 40 + ($caixa / 1000));
        if ($caixa < 0) {
            $caixaPct = max(5.0, min(45.0, 40 + ($caixa / 500)));
        }

        $receberPct = $receberVencido <= 0 ? 95.0 : max(10.0, 90.0 - min(80.0, $receberVencido / 500));
        $pagarPct = $pagarVencido <= 0 ? 95.0 : max(10.0, 90.0 - min(80.0, $pagarVencido / 500));
        $estoquePct = $estoqueBaixo <= 0 ? 95.0 : max(15.0, 90.0 - min(75.0, $estoqueBaixo * 4));

        $metaPct = 70.0;

        $score = ErpDashboardGauges::scoreFromFactors([
            ['key' => 'caixa', 'label' => 'Caixa', 'percent' => $caixaPct, 'weight' => 20, 'hint' => 'Saldo R$ '.number_format($caixa, 2, ',', '.')],
            ['key' => 'vendas', 'label' => 'Vendas', 'percent' => $vendasPct, 'weight' => 25, 'hint' => 'Hoje vs ontem'],
            ['key' => 'receber', 'label' => 'Receber', 'percent' => $receberPct, 'weight' => 20, 'hint' => 'Vencido R$ '.number_format($receberVencido, 2, ',', '.')],
            ['key' => 'pagar', 'label' => 'Pagar', 'percent' => $pagarPct, 'weight' => 15, 'hint' => 'Vencido R$ '.number_format($pagarVencido, 2, ',', '.')],
            ['key' => 'estoque', 'label' => 'Estoque', 'percent' => $estoquePct, 'weight' => 20, 'hint' => $estoqueBaixo.' item(ns) crítico(s)'],
        ]);

        $status = ErpDashboardGauges::healthStatus((float) $score['percent']);

        return [
            'percent' => (float) $score['percent'],
            'tone' => $status['tone'],
            'label' => $status['label'],
            'short' => $status['short'],
            'message' => $status['message'],
            'factors' => $score['factors'],
        ];
    }

    /**
     * @return list<array{tipo: string, titulo: string, detalhe: string, tom: string}>
     */
    private function montarPulso(
        float $receberVencido,
        float $pagarVencido,
        int $estoqueBaixo,
        int $pedidosPendentes,
        int $entregasPendentes,
        float $receberHoje,
        float $pagarHoje,
    ): array {
        $itens = [];

        if ($receberVencido > 0) {
            $itens[] = [
                'tipo' => 'receber',
                'titulo' => 'Contas vencidas a receber',
                'detalhe' => 'R$ '.number_format($receberVencido, 2, ',', '.'),
                'tom' => 'danger',
            ];
        }

        if ($pagarVencido > 0) {
            $itens[] = [
                'tipo' => 'pagar',
                'titulo' => 'Contas vencidas a pagar',
                'detalhe' => 'R$ '.number_format($pagarVencido, 2, ',', '.'),
                'tom' => 'warning',
            ];
        }

        if ($estoqueBaixo > 0) {
            $itens[] = [
                'tipo' => 'estoque',
                'titulo' => 'Estoque baixo',
                'detalhe' => $estoqueBaixo.' produto(s)',
                'tom' => 'warning',
            ];
        }

        if ($pedidosPendentes > 0) {
            $itens[] = [
                'tipo' => 'pedidos',
                'titulo' => 'Pedidos pendentes',
                'detalhe' => (string) $pedidosPendentes,
                'tom' => 'info',
            ];
        }

        if ($entregasPendentes > 0) {
            $itens[] = [
                'tipo' => 'entregas',
                'titulo' => 'Entregas em aberto',
                'detalhe' => (string) $entregasPendentes,
                'tom' => 'info',
            ];
        }

        if ($receberHoje > 0) {
            $itens[] = [
                'tipo' => 'receber_hoje',
                'titulo' => 'Receber hoje',
                'detalhe' => 'R$ '.number_format($receberHoje, 2, ',', '.'),
                'tom' => 'ok',
            ];
        }

        if ($pagarHoje > 0) {
            $itens[] = [
                'tipo' => 'pagar_hoje',
                'titulo' => 'Pagar hoje',
                'detalhe' => 'R$ '.number_format($pagarHoje, 2, ',', '.'),
                'tom' => 'ok',
            ];
        }

        if ($itens === []) {
            $itens[] = [
                'tipo' => 'ok',
                'titulo' => 'Nada urgente agora',
                'detalhe' => 'Empresa sob controle',
                'tom' => 'ok',
            ];
        }

        return array_slice($itens, 0, 6);
    }
}

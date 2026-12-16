<?php

namespace App\Support\Erp\Pdv;

use App\Models\PdvCaixaMovimento;
use App\Models\PdvVenda;
use App\Models\PdvVendaPagamento;
use App\Support\Erp\ErpMoney;
use App\Support\Erp\Financeiro\FormaPagamentoDestino;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

final class PdvCaixaMovimentoService
{
    public function __construct(
        private ?PdvConfig $config = null,
    ) {}

    /**
     * @param  array<int, array{forma: string, valor: string|float|int}>  $pagamentos
     */
    public function registrarEntradasVenda(
        int $sessaoId,
        PdvVenda $venda,
        array $pagamentos,
        float $troco = 0,
    ): void {
        $this->registrarMovimentosVenda($sessaoId, $venda, $pagamentos, $troco, 'entrada');
    }

    /**
     * @param  array<int, array{forma: string, valor: string|float|int}>  $pagamentos
     */
    public function registrarSaidasEstorno(
        int $sessaoId,
        PdvVenda $venda,
        array $pagamentos,
        float $troco = 0,
    ): void {
        $this->registrarMovimentosVenda($sessaoId, $venda, $pagamentos, $troco, 'estorno');
    }

    /**
     * @param  Collection<int, PdvVendaPagamento>  $pagamentos
     */
    public function registrarSaidasEstornoFromModel(
        int $sessaoId,
        PdvVenda $venda,
        Collection $pagamentos,
    ): void {
        $array = $pagamentos
            ->map(fn (PdvVendaPagamento $pagamento): array => [
                'forma' => $pagamento->forma,
                'valor' => (float) $pagamento->valor,
            ])
            ->all();

        $this->registrarSaidasEstorno($sessaoId, $venda, $array, (float) $venda->troco);
    }

    /**
     * @param  array<int, array{forma: string, valor: string|float|int}>  $pagamentos
     */
    private function registrarMovimentosVenda(
        int $sessaoId,
        PdvVenda $venda,
        array $pagamentos,
        float $troco,
        string $direcao,
    ): void {
        $trocoRestante = round(max(0, $troco), 2);
        $numero = $venda->numero;
        $tipo = $direcao === 'estorno' ? 'estorno' : 'venda';
        $prefixo = $direcao === 'estorno' ? 'ESTORNO VENDA PDV #' : 'VENDA PDV #';

        foreach ($pagamentos as $pagamento) {
            $forma = mb_strtoupper(trim((string) ($pagamento['forma'] ?? '')), 'UTF-8');
            $valor = is_numeric($pagamento['valor'] ?? null)
                ? (float) $pagamento['valor']
                : ErpMoney::parseBr((string) ($pagamento['valor'] ?? '0'));

            if ($valor <= 0 || $forma === '') {
                continue;
            }

            // Só tipo_movimento=caixa entra na sessão PDV (CR / crédito / troca / depósito / nenhum: fora).
            if (! $this->pagamentoLancaNoCaixaSessao($pagamento, $forma)) {
                continue;
            }

            // PIX Ailos (QR do PDV) já vai à conta BANCO na confirmação — não entra no CAIXA GERAL.
            $pagId = (int) ($pagamento['pdv_venda_pagamento_id'] ?? 0);
            if ($pagId > 0 && \App\Support\Pix\PixPdvLivroCaixaService::jaLancadoPagamento($pagId)) {
                continue;
            }

            $liquido = $valor;

            if ($forma === 'DINHEIRO' && $trocoRestante > 0) {
                $descontoTroco = min($liquido, $trocoRestante);
                $liquido = round($liquido - $descontoTroco, 2);
                $trocoRestante = round($trocoRestante - $descontoTroco, 2);
            }

            if ($liquido <= 0) {
                continue;
            }

            $historico = $prefixo . $numero;

            if ($forma !== 'DINHEIRO') {
                $historico .= ' - ' . $forma;
            }

            $operador = $direcao === 'estorno'
                ? ((int) (Auth::id() ?? 0) ?: (int) $venda->user_id)
                : (int) $venda->user_id;

            PdvCaixaMovimento::query()->create(PdvCaixaMovimento::comOperador($this->movimentoPayload($tipo, [
                'pdv_caixa_sessao_id' => $sessaoId,
                'tipo' => $tipo,
                'historico' => $historico,
                'forma_pagamento' => $forma,
                'entrada' => $direcao === 'entrada' ? $liquido : 0,
                'saida' => $direcao === 'estorno' ? $liquido : 0,
                'pdv_venda_id' => $venda->id,
            ]), $operador > 0 ? $operador : null));
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function movimentoPayload(string $tipo, array $payload): array
    {
        if ($this->config !== null) {
            $plano = $this->config->planoContaCodigo($tipo);

            if ($plano) {
                $payload['plano_conta_codigo'] = $plano;
            }
        }

        return $payload;
    }

    /**
     * @param  array{forma?: string, tipo?: string, tipo_movimento?: string, aparece_contas_receber?: bool|int|string}  $pagamento
     */
    private function pagamentoLancaNoCaixaSessao(array $pagamento, string $forma): bool
    {
        $tipoMovimento = (string) ($pagamento['tipo_movimento'] ?? '');
        $tipo = (string) ($pagamento['tipo'] ?? '');
        $aparece = $pagamento['aparece_contas_receber'] ?? null;

        if ($tipoMovimento === '') {
            $cadastro = \App\Models\FormaPagamento::query()
                ->whereRaw('UPPER(TRIM(descricao)) = ?', [$forma])
                ->first(['tipo', 'aparece_contas_receber', 'tipo_movimento']);

            if ($cadastro) {
                $tipo = $tipo !== '' ? $tipo : (string) ($cadastro->tipo ?? '');
                $tipoMovimento = (string) ($cadastro->tipo_movimento ?? '');
                $aparece = $aparece !== null ? $aparece : (bool) $cadastro->aparece_contas_receber;
            }
        }

        $enriched = [
            'forma' => $forma,
            'tipo' => $tipo,
            'aparece_contas_receber' => (bool) $aparece,
            'tipo_movimento' => $tipoMovimento,
        ];

        if (FormaPagamentoDestino::lancaNoCaixaSessao($enriched)) {
            return true;
        }

        // Legado cartão sem movimento definido: parâmetro empresa pode mandar para o caixa.
        if (
            FormaPagamentoDestino::from($enriched) === 'nenhum'
            && PdvFinalizarPagamentosHelper::isFormaCartao($enriched)
            && ! PdvFinalizarPagamentosHelper::cartaoVaiParaContasReceber(
                $enriched,
                ($this->config ?? PdvConfig::make())->lancarCartaoNoCaixa(),
            )
        ) {
            return true;
        }

        // Legado dinheiro/PIX sem tipo_movimento: mantém entrada na sessão.
        if (FormaPagamentoDestino::from($enriched) === 'nenhum') {
            $tipoLower = mb_strtolower($tipo, 'UTF-8');

            return in_array($tipoLower, ['dinheiro', 'pix'], true)
                || $forma === 'DINHEIRO'
                || str_contains($forma, 'PIX');
        }

        return false;
    }
}

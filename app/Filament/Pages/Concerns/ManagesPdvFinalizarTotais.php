<?php

namespace App\Filament\Pages\Concerns;

use App\Models\PdvVenda;
use App\Support\Erp\ErpMoney;
use App\Support\Erp\Nfce\NfceImpressaoFiscal;
use App\Support\Erp\Pdv\PdvNfceCupomPrinter;

trait ManagesPdvFinalizarTotais
{
    public function finalizarSubtotalValor(): float
    {
        return $this->cupomTotalValor();
    }

    /**
     * Desconto/acréscimo vindos do documento importado (pedido/orçamento) valem mesmo com
     * o campo desabilitado nos parâmetros: já foram concedidos no documento de origem.
     */
    public function finalizarDescontoValor(): float
    {
        if (! $this->pdvConfig()->habilitarDescontoVenda()) {
            return $this->importDescontoVenda();
        }

        return ErpMoney::parseBr($this->finalizarForm['desconto_venda'] ?? '0');
    }

    public function finalizarAcrescimoValor(): float
    {
        if (! $this->pdvConfig()->habilitarAcrescimoVenda()) {
            return $this->importAcrescimoVenda();
        }

        return ErpMoney::parseBr($this->finalizarForm['acrescimo_venda'] ?? '0');
    }

    public function finalizarTotalVendaValor(): float
    {
        return max(0, round(
            $this->finalizarSubtotalValor()
            - $this->finalizarDescontoValor()
            + $this->finalizarAcrescimoValor(),
            2,
        ));
    }

    public function getPdvHabilitarDescontoVendaProperty(): bool
    {
        return $this->pdvConfig()->habilitarDescontoVenda();
    }

    public function getPdvHabilitarAcrescimoVendaProperty(): bool
    {
        return $this->pdvConfig()->habilitarAcrescimoVenda();
    }

    public function getFinalizarSubtotalProperty(): string
    {
        return ErpMoney::formatBr($this->finalizarSubtotalValor());
    }

    protected function validateFinalizarTotais(): bool
    {
        $subtotal = $this->finalizarSubtotalValor();
        $desconto = $this->finalizarDescontoValor();
        $acrescimo = $this->finalizarAcrescimoValor();

        if ($desconto < 0 || $acrescimo < 0) {
            $this->notifyPdvError('Desconto ou acréscimo inválido.');

            return false;
        }

        if ($desconto > $subtotal) {
            $this->notifyPdvError('Desconto maior que o subtotal da venda.');

            return false;
        }

        $maxPct = $this->pdvConfig()->descontoMaximo();

        if ($maxPct > 0 && $desconto > 0 && $desconto > $this->importDescontoVenda() + 0.004) {
            $maxDesconto = round($subtotal * $maxPct / 100, 2);

            if ($desconto > $maxDesconto) {
                $this->notifyPdvError(
                    'Desconto maior que o máximo permitido (' . ErpMoney::formatBr($maxPct) . '%).'
                );

                return false;
            }
        }

        $maxAcrescimoPct = $this->pdvConfig()->acrescimoMaximo();

        if ($maxAcrescimoPct > 0 && $acrescimo > 0 && $acrescimo > $this->importAcrescimoVenda() + 0.004) {
            $maxAcrescimo = round($subtotal * $maxAcrescimoPct / 100, 2);

            if ($acrescimo > $maxAcrescimo) {
                $this->notifyPdvError(
                    'Acréscimo maior que o máximo permitido (' . ErpMoney::formatBr($maxAcrescimoPct) . '%).'
                );

                return false;
            }
        }

        if ($this->finalizarTotalVendaValor() <= 0) {
            $this->notifyPdvError('Total da venda inválido.');

            return false;
        }

        return true;
    }

    /**
     * Recebe %/R$ digitados no DOM (sem request por tecla, igual Tela de Vendas).
     * Só o valor em R$ entra no total, na gravação e no fiscal.
     *
     * @param  array<string, mixed>  $ajuste
     */
    public function aplicarAjusteFinalizarDoDom(array $ajuste): void
    {
        if ($this->pdvConfig()->habilitarDescontoVenda()) {
            if (array_key_exists('desconto_valor', $ajuste) || array_key_exists('desconto_pct', $ajuste)) {
                $valor = ErpMoney::parseBr((string) ($ajuste['desconto_valor'] ?? '0'));
                $pct = ErpMoney::parseBr((string) ($ajuste['desconto_pct'] ?? '0'));
                $base = $this->finalizarSubtotalValor();

                if ($valor <= 0 && $pct > 0) {
                    $valor = round(($base * $pct) / 100, 2);
                }

                $this->finalizarForm['desconto_venda'] = ErpMoney::formatBr($valor);
                $this->finalizarForm['desconto_venda_pct'] = $base > 0
                    ? ErpMoney::formatBr(($valor / $base) * 100)
                    : '0,00';
            }
        }

        if ($this->pdvConfig()->habilitarAcrescimoVenda()) {
            if (array_key_exists('acrescimo_valor', $ajuste) || array_key_exists('acrescimo_pct', $ajuste)) {
                $valor = ErpMoney::parseBr((string) ($ajuste['acrescimo_valor'] ?? '0'));
                $pct = ErpMoney::parseBr((string) ($ajuste['acrescimo_pct'] ?? '0'));
                $base = $this->finalizarSubtotalValor();

                if ($valor <= 0 && $pct > 0) {
                    $valor = round(($base * $pct) / 100, 2);
                }

                // Repasse POS: inputs em wire:ignore podem ficar stale (0,00) e apagar o Δ no confirm.
                $repasseDelta = (float) ($this->finalizarCartaoRepasseValorAplicado ?? 0);
                $repasseAtivo = (bool) ($this->finalizarCartaoRepasseMarcado ?? false) && $repasseDelta > 0.004;
                $formAtual = ErpMoney::parseBr($this->finalizarForm['acrescimo_venda'] ?? '0');

                if ($repasseAtivo && $valor + 0.004 < $repasseDelta) {
                    $valor = $formAtual > 0 ? $formAtual : $repasseDelta;
                }

                $this->finalizarForm['acrescimo_venda'] = ErpMoney::formatBr($valor);
                $this->finalizarForm['acrescimo_venda_pct'] = $base > 0
                    ? ErpMoney::formatBr(($valor / $base) * 100)
                    : '0,00';
            }
        }

        // Preferir valores já recalculados no DOM (fonte da verdade na digitação).
        if (isset($ajuste['pagamentos']) && is_array($ajuste['pagamentos'])) {
            $this->aplicarPagamentosDoDom($ajuste['pagamentos']);
        } else {
            $this->syncFinalizarPagamentosAposAjuste();
        }

        $this->skipRender();
    }

    /**
     * @param  list<mixed>  $valoresDom
     */
    protected function aplicarPagamentosDoDom(array $valoresDom): void
    {
        $pagamentos = $this->finalizarPagamentos;

        if ($pagamentos === []) {
            return;
        }

        $changed = false;

        foreach ($pagamentos as $i => $pagamento) {
            if (! array_key_exists($i, $valoresDom)) {
                continue;
            }

            $novo = ErpMoney::formatBr(ErpMoney::parseBr((string) $valoresDom[$i]));
            if (($pagamento['valor'] ?? '') !== $novo) {
                $pagamentos[$i]['valor'] = $novo;
                $changed = true;
            }
        }

        if ($changed) {
            $this->finalizarPagamentos = $pagamentos;
        }
    }

    /**
     * Fallback: se o DOM não enviou pagamentos, alinha a única finalizadora preenchida ao total.
     */
    protected function syncFinalizarPagamentosAposAjuste(): void
    {
        $totalDepois = $this->finalizarTotalVendaValor();
        $pagamentos = $this->finalizarPagamentos;

        if ($pagamentos === []) {
            return;
        }

        $comValor = [];

        foreach ($pagamentos as $i => $pagamento) {
            if (ErpMoney::parseBr($pagamento['valor'] ?? '0') > 0.009) {
                $comValor[] = $i;
            }
        }

        if ($comValor === []) {
            if ($this->pdvConfig()->pagamentoPadraoDinheiro() && isset($pagamentos[0])) {
                $pagamentos[0]['valor'] = ErpMoney::formatBr($totalDepois);
                $this->finalizarPagamentos = $pagamentos;
            }

            return;
        }

        if (count($comValor) === 1) {
            $i = $comValor[0];
            $pagamentos[$i]['valor'] = ErpMoney::formatBr($totalDepois);
            $this->finalizarPagamentos = $pagamentos;

            return;
        }

        // Múltiplos: ajusta a linha selecionada (se tiver valor) para o restante.
        $index = (int) ($this->selectedPagamentoIndex ?? -1);

        if ($index < 0 || ! isset($pagamentos[$index])) {
            return;
        }

        if (ErpMoney::parseBr($pagamentos[$index]['valor'] ?? '0') <= 0.009) {
            return;
        }

        $outros = 0.0;

        foreach ($pagamentos as $i => $pagamento) {
            if ((int) $i === $index) {
                continue;
            }

            $outros += ErpMoney::parseBr($pagamento['valor'] ?? '0');
        }

        $pagamentos[$index]['valor'] = ErpMoney::formatBr(max(0, round($totalDepois - $outros, 2)));
        $this->finalizarPagamentos = $pagamentos;
    }


    /** Sem $copias usa o Nº de vias do terminal (pedido: no mínimo 2 se "pedido em duas vias"). */
    protected function imprimirCupomPosVenda(int $vendaId, ?int $copias = null): void
    {
        $venda = PdvVenda::query()->find($vendaId);

        if (PdvNfceCupomPrinter::imprimeComoNfce($venda)) {
            $this->imprimirNfceCupomPosVenda($vendaId, $copias ?? $this->pdvConfig()->viasImpressao());

            return;
        }

        $copias ??= $this->pdvConfig()->viasPedido();
        $url = route('erp.reports.pdv-cupom', ['venda' => $vendaId, 'auto' => 1]);
        $payload = json_encode(
            PdvNfceCupomPrinter::printPayload($url, $copias, $vendaId),
            JSON_THROW_ON_ERROR,
        );
        $this->js('(function (payload) {
            if (window.ErpPrint?.openCupom) {
                window.ErpPrint.openCupom(payload);
                return;
            }
            window.ErpPdvPrint?.openCupom(payload);
        })(' . $payload . ')');
    }

    protected function imprimirNfceCupomPosVenda(int $vendaId, int $copias = 1): void
    {
        $venda = PdvVenda::query()->with('nfce')->find($vendaId);

        if ($venda && ($bloqueio = NfceImpressaoFiscal::motivoBloqueio($venda->nfce)) !== null) {
            $this->notifyPdvError('Impressão fiscal bloqueada.', $bloqueio);

            return;
        }

        $this->js(PdvNfceCupomPrinter::livewireOpenJs($vendaId, $copias));
    }
}

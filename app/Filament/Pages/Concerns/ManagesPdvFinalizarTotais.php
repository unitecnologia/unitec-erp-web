<?php

namespace App\Filament\Pages\Concerns;

use App\Models\Empresa;
use App\Models\PdvVenda;
use App\Support\Erp\ErpMoney;
use App\Support\Erp\Nfce\NfceImpressaoFiscal;
use App\Support\Erp\Pdv\FormaPagamentoDescontoAutomatico;
use App\Support\Erp\Pdv\PdvNfceCupomPrinter;
use App\Support\Fiscal\PdvNfceConsultaService;
use App\Support\Fiscal\PdvNfceEmissionService;

trait ManagesPdvFinalizarTotais
{
    /** Desconto do F7 veio da finalizadora (não digito manual). */
    public bool $finalizarDescontoAutomaticoAtivo = false;

    /** Manual (F7/Ctrl+D) ou cabeçalho importado: não sobrescrever com automático. */
    public bool $finalizarDescontoCabecalhoTravado = false;

    public function finalizarSubtotalValor(): float
    {
        return $this->cupomTotalValor();
    }

    /**
     * Desconto vindo do documento importado (pedido/orçamento) vale mesmo com
     * o campo desabilitado nos parâmetros: já foi concedido no documento de origem.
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
        // Flush atrasado de um F7 já concluído/fechado não pode gravar pagamentos no fechamento atual.
        if (array_key_exists('sessao', $ajuste)
            ? ! $this->finalizarSessaoValida((string) $ajuste['sessao'])
            : ($this->activeModal ?? null) !== 'finalizar'
        ) {
            $this->skipRender();

            return;
        }

        if ($this->pdvConfig()->habilitarDescontoVenda()) {
            if (array_key_exists('desconto_valor', $ajuste) || array_key_exists('desconto_pct', $ajuste)) {
                $valor = ErpMoney::parseBr((string) ($ajuste['desconto_valor'] ?? '0'));
                $pct = ErpMoney::parseBr((string) ($ajuste['desconto_pct'] ?? '0'));
                $base = $this->finalizarSubtotalValor();

                if ($valor <= 0 && $pct > 0) {
                    $valor = round(($base * $pct) / 100, 2);
                }

                $atual = ErpMoney::parseBr($this->finalizarForm['desconto_venda'] ?? '0');
                $mudouDesconto = abs($valor - $atual) > 0.004;

                if ($mudouDesconto) {
                    // Digitação no %/R$ do F7 = desconto manual (não acumula nem é sobrescrito).
                    $this->finalizarDescontoAutomaticoAtivo = false;
                    $this->finalizarDescontoCabecalhoTravado = true;
                }

                $this->finalizarForm['desconto_venda'] = ErpMoney::formatBr($valor);
                $this->finalizarForm['desconto_venda_pct'] = $base > 0
                    ? ErpMoney::formatBr(($valor / $base) * 100)
                    : '0,00';
            }
        }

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

        // Preferir valores já recalculados no DOM (fonte da verdade na digitação).
        if (isset($ajuste['pagamentos']) && is_array($ajuste['pagamentos'])) {
            $this->aplicarPagamentosDoDom($ajuste['pagamentos']);
        } else {
            $this->syncFinalizarPagamentosAposAjuste();
        }

        // Cartão saiu do gross-up (zerou ou trocou): tira só o Δ da taxa antes do desconto.
        if (method_exists($this, 'reconciliarRepasseCartaoSeFinalizadoraMudou')) {
            $this->reconciliarRepasseCartaoSeFinalizadoraMudou();
        }

        // Pagamento misto: remove só o desconto automático (valores digitados no DOM permanecem).
        if ($this->finalizarDescontoAutomaticoAtivo && $this->countFinalizarPagamentosComValor() > 1) {
            $this->limparDescontoAutomaticoFinalizarSeAtivo(false);
            $this->syncDescontoFinalizarNoDom();
        }

        // Concluir/F10 sem Enter na finalizadora: mesmo critério da digitação integral.
        $index = (int) ($this->selectedPagamentoIndex ?? 0);
        if (isset($this->finalizarPagamentos[$index])) {
            $this->aplicarDescontoAutomaticoNaDigitacaoFinalizadora(
                $index,
                ErpMoney::parseBr($this->finalizarPagamentos[$index]['valor'] ?? '0'),
            );
        }

        $this->skipRender();
    }

    /**
     * Aplica o % da finalizadora no desconto da venda (pagamento integral / uma forma).
     * Respeita habilitar desconto e o máximo da empresa; não acumula com digito manual.
     * Por padrão não pinta o DOM — o caller sincroniza junto com o valor líquido da finalizadora.
     */
    protected function aplicarDescontoAutomaticoDaForma(int $index, bool $syncDom = false): void
    {
        if (! isset($this->finalizarPagamentos[$index])) {
            return;
        }

        if ($this->finalizarDescontoCabecalhoTravado) {
            return;
        }

        $pag = $this->finalizarPagamentos[$index];
        $qtdComValor = $this->countFinalizarPagamentosComValor();

        if (! FormaPagamentoDescontoAutomatico::deveAplicar(
            $pag,
            $this->pdvConfig()->habilitarDescontoVenda(),
            $this->finalizarDescontoCabecalhoTravado,
            $qtdComValor,
        )) {
            $this->limparDescontoAutomaticoFinalizarSeAtivo(false);

            return;
        }

        $subtotal = $this->finalizarSubtotalValor();
        $calc = FormaPagamentoDescontoAutomatico::calcular(
            $subtotal,
            (float) ($pag['desconto_automatico_percentual'] ?? 0),
            $this->pdvConfig()->descontoMaximo(),
        );

        $this->finalizarForm['desconto_venda'] = ErpMoney::formatBr($calc['valor']);
        $this->finalizarForm['desconto_venda_pct'] = ErpMoney::formatBr($calc['pct']);
        $this->finalizarDescontoAutomaticoAtivo = true;

        if ($syncDom) {
            $this->syncDescontoFinalizarNoDom();
        }
    }

    /**
     * Enter na finalizadora: aplica o % automático só em pagamento integral (não misto).
     * Não dispara request extra — reusa o Enter já existente.
     */
    protected function aplicarDescontoAutomaticoNaDigitacaoFinalizadora(int $index, float $valorDigitado): void
    {
        if (! isset($this->finalizarPagamentos[$index]) || $valorDigitado <= 0.009) {
            return;
        }

        if ($this->finalizarDescontoCabecalhoTravado) {
            return;
        }

        $outrosComValor = 0;
        foreach ($this->finalizarPagamentos as $i => $pagamento) {
            if ((int) $i === $index) {
                continue;
            }
            if (ErpMoney::parseBr($pagamento['valor'] ?? '0') > 0.009) {
                $outrosComValor++;
            }
        }

        if ($outrosComValor > 0) {
            if ($this->finalizarDescontoAutomaticoAtivo) {
                $this->limparDescontoAutomaticoFinalizarSeAtivo(false);
                $this->syncDescontoFinalizarNoDom();
            }

            return;
        }

        $totalAntes = $this->finalizarTotalVendaValor();
        if (! FormaPagamentoDescontoAutomatico::digitacaoIntegral($valorDigitado, $totalAntes)) {
            return;
        }

        $pagamento = $this->finalizarPagamentos[$index];
        $dinheiro = FormaPagamentoDescontoAutomatico::isDinheiro($pagamento)
            || str_contains(mb_strtoupper((string) ($pagamento['forma'] ?? ''), 'UTF-8'), 'DINHEIRO');

        $descontoAntes = [
            $this->finalizarDescontoAutomaticoAtivo,
            $this->finalizarForm['desconto_venda'] ?? null,
            $this->finalizarForm['desconto_venda_pct'] ?? null,
        ];

        $this->aplicarDescontoAutomaticoDaForma($index, false);
        $liquido = $this->finalizarTotalVendaValor();

        // Sem troco fora do dinheiro: a finalizadora fica no total líquido.
        if (! $dinheiro) {
            $pagamentos = $this->finalizarPagamentos;
            $pagamentos[$index]['valor'] = ErpMoney::formatBr($liquido);
            $this->finalizarPagamentos = $pagamentos;
            $this->syncDescontoFinalizarNoDom($index, $pagamentos[$index]['valor']);

            return;
        }

        // Dinheiro: o valor digitado é o recebido (troco) e só vira o líquido quando é exatamente
        // o total (bruto ou já líquido) com % automático aplicado.
        if ($this->finalizarDescontoAutomaticoAtivo) {
            $bruto = round($liquido + ErpMoney::parseBr((string) ($this->finalizarForm['desconto_venda'] ?? '0')), 2);

            if (abs($valorDigitado - $totalAntes) <= 0.009 || abs($valorDigitado - $bruto) <= 0.009) {
                $pagamentos = $this->finalizarPagamentos;
                $pagamentos[$index]['valor'] = ErpMoney::formatBr($liquido);
                $this->finalizarPagamentos = $pagamentos;
                $this->syncDescontoFinalizarNoDom($index, $pagamentos[$index]['valor']);

                return;
            }
        }

        $descontoDepois = [
            $this->finalizarDescontoAutomaticoAtivo,
            $this->finalizarForm['desconto_venda'] ?? null,
            $this->finalizarForm['desconto_venda_pct'] ?? null,
        ];

        if ($descontoDepois !== $descontoAntes) {
            $this->syncDescontoFinalizarNoDom();
        }
    }

    /**
     * Remove desconto automático ativo (troca de forma sem % ou pagamento misto).
     */
    protected function limparDescontoAutomaticoFinalizarSeAtivo(bool $syncDom = true): void
    {
        if (! $this->finalizarDescontoAutomaticoAtivo) {
            return;
        }

        $this->finalizarDescontoAutomaticoAtivo = false;

        if (! $this->pdvConfig()->habilitarDescontoVenda()) {
            return;
        }

        $this->finalizarForm['desconto_venda'] = '0,00';
        $this->finalizarForm['desconto_venda_pct'] = '0,00';

        if ($syncDom) {
            $this->syncDescontoFinalizarNoDom();
        }
    }

    /**
     * Pinta desconto no DOM e, se informado, a finalizadora no valor líquido (evita troco indevido).
     */
    protected function syncDescontoFinalizarNoDom(?int $payIndex = null, ?string $payValorBr = null): void
    {
        $valorJs = json_encode($this->finalizarForm['desconto_venda'] ?? '0,00', JSON_UNESCAPED_UNICODE);
        $pctJs = json_encode($this->finalizarForm['desconto_venda_pct'] ?? '0,00', JSON_UNESCAPED_UNICODE);
        $idxJs = $payIndex === null ? 'null' : (string) (int) $payIndex;
        $payJs = $payValorBr === null ? 'null' : json_encode($payValorBr, JSON_UNESCAPED_UNICODE);
        $this->js(
            'window.erpPdvSyncFinDesconto && window.erpPdvSyncFinDesconto('
            .$valorJs.', '.$pctJs.', '.$idxJs.', '.$payJs.');'
        );
    }

    protected function countFinalizarPagamentosComValor(): int
    {
        $n = 0;

        foreach ($this->finalizarPagamentos as $pagamento) {
            if (ErpMoney::parseBr($pagamento['valor'] ?? '0') > 0.009) {
                $n++;
            }
        }

        return $n;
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

        // Venda fiscal com NFC-e real só imprime o DANFE (ou o motivo do bloqueio), nunca o Pedido no lugar.
        if (PdvNfceCupomPrinter::imprimeComoNfce($venda)
            || ($venda?->fiscal && $venda->nfce !== null && ! $venda->nfce->simulada)) {
            $this->imprimirNfceCupomPosVenda($vendaId, $copias ?? $this->pdvConfig()->viasImpressao());

            return;
        }

        $this->imprimirPedidoPosVenda($vendaId, $copias ?? $this->pdvConfig()->viasPedido());
    }

    /** Pedido (DAV, não fiscal) explícito: nunca decide sozinho entre NFC-e e Pedido. */
    protected function imprimirPedidoPosVenda(int $vendaId, int $copias): void
    {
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

        if ($venda?->nfce !== null && NfceImpressaoFiscal::emissaoNormalPendente($venda->nfce)
            && ($empresa = Empresa::query()->find($venda->nfce->empresa_id)) !== null) {
            $venda->setRelation('nfce', (new PdvNfceConsultaService())->recuperarAutorizacaoPendente(
                $venda->nfce,
                $empresa,
                PdvNfceEmissionService::LIMITE_CONSULTA_PDV_SEGUNDOS,
            ));
        }

        if ($venda && ($bloqueio = NfceImpressaoFiscal::motivoBloqueio($venda->nfce)) !== null) {
            $this->notifyPdvError('Impressão fiscal bloqueada.', $bloqueio);

            return;
        }

        $this->js(PdvNfceCupomPrinter::livewireOpenJs($vendaId, $copias));
    }
}

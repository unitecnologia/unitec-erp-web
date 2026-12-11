<?php

namespace App\Filament\Resources\OrdemServicoResource\Pages\Concerns;

use App\Filament\Pages\Concerns\ManagesPdvFinalizarCartaoCanhoto;
use App\Models\CartaoBandeira;
use App\Models\CartaoMaquininha;
use App\Models\FormaPagamento;
use App\Support\Erp\ErpContext;
use App\Support\Erp\ErpMoney;
use App\Support\Erp\Pdv\CartaoTaxaCalculoService;
use App\Support\Erp\Pdv\PdvFinalizarPagamentosHelper;
use Filament\Notifications\Notification;

/**
 * Canhoto POS + taxas de cartão no faturamento da OS (mesmo stack do PDV/TV).
 * Overlay no DOM (x-show) + skipRender — sem remorph do formulário da OS.
 */
trait ManagesOrdemServicoCartaoCanhoto
{
    use ManagesPdvFinalizarCartaoCanhoto {
        updatedFinalizarCartaoMaquininha as pdvUpdatedFinalizarCartaoMaquininha;
        updatedFinalizarCartaoBandeira as pdvUpdatedFinalizarCartaoBandeira;
        updatedFinalizarCartaoParcelasQtd as pdvUpdatedFinalizarCartaoParcelasQtd;
        updatedFinalizarCartaoRepasseMarcado as pdvUpdatedFinalizarCartaoRepasseMarcado;
        abrirConsultaTaxasCartaoCanhoto as pdvAbrirConsultaTaxasCartaoCanhoto;
        fecharConsultaTaxasCartaoCanhoto as pdvFecharConsultaTaxasCartaoCanhoto;
        aplicarConsultaTaxaCartaoCanhoto as pdvAplicarConsultaTaxaCartaoCanhoto;
        selectFinalizarCartaoConsultaTaxaRow as pdvSelectFinalizarCartaoConsultaTaxaRow;
        aplicarRepasseCartaoCanhoto as pdvAplicarRepasseCartaoCanhoto;
        desfazerRepasseCartaoCanhoto as pdvDesfazerRepasseCartaoCanhoto;
    }

    /**
     * Espelho mínimo do PDV (`finalizarForm.acrescimo_venda`) para o trait de repasse.
     *
     * @var array{acrescimo_venda: string}
     */
    public array $finalizarForm = [
        'acrescimo_venda' => '0,00',
    ];

    public bool $osCanhotoOcultarParcelas = false;

    public string $osCanhotoTotalLabel = '0,00';

    public string $osCanhotoParcelasTotalLabel = '';

    /** @var list<string> */
    public array $osCanhotoMaquininhas = [];

    /** @var list<string> */
    public array $osCanhotoBandeiras = [];

    public bool $osCanhotoTaxaVisivel = false;

    public bool $osCanhotoTaxaCadastradaUi = false;

    public string $osCanhotoTaxaPctLabel = '';

    public string $osCanhotoTaxaValorLabel = '';

    public string $osCanhotoTaxaLiquidoLabel = '';

    public string $osCanhotoTaxaOrigemUi = '';

    public bool $osCanhotoLupaVisivel = false;

    public bool $osCanhotoRepasseBlocoVisivel = false;

    public string $osCanhotoRepasseDeltaLabel = '';

    /** @var list<array{qtd: int, label: string, taxa_label: string, valor_taxa_label: string, valor_liquido_label: string}> */
    public array $osCanhotoConsultaTaxasRowsUi = [];

    /**
     * Total do Canhoto POS: só formas com usa_pos (maquininha manual).
     */
    public function getFinalizarCartaoTotalValorProperty(): float
    {
        foreach ($this->osMeiosPagamento as $meio) {
            if (! PdvFinalizarPagamentosHelper::isFormaUsaPos($meio)) {
                continue;
            }

            $valor = ErpMoney::parseBr($meio['valor'] ?? '0');

            if ($valor > 0) {
                return $valor;
            }
        }

        return 0.0;
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function resolvePagamentoCartaoContasReceber(): ?array
    {
        foreach ($this->osMeiosPagamento as $meio) {
            if (
                PdvFinalizarPagamentosHelper::isFormaUsaPos($meio)
                && ErpMoney::parseBr($meio['valor'] ?? '0') > 0
            ) {
                if (! isset($meio['forma_pagamento_id'])) {
                    $meio['forma_pagamento_id'] = (int) ($meio['id'] ?? 0);
                }

                return $meio;
            }
        }

        return null;
    }

    protected function finalizarTemCartaoContasReceberComValor(): bool
    {
        return $this->finalizarCartaoTotalValor > 0;
    }

    protected function finalizarTemSuperTefCreditoComValor(): bool
    {
        return false;
    }

    protected function notifyPdvError(string $title, ?string $body = null): void
    {
        $n = Notification::make()->title($title)->warning();

        if (filled($body)) {
            $n->body($body);
        }

        $n->send();
    }

    protected function resetFinalizarCartaoCanhoto(): void
    {
        $this->finalizarCartaoCanhotoAberta = false;
        $this->finalizarCartaoCanhotoConfirmado = false;
        $this->finalizarCartaoModoSuperTef = false;
        $this->finalizarCartaoNsu = '';
        $this->finalizarCartaoAutorizacao = '';
        $this->finalizarCartaoMaquininha = '';
        $this->finalizarCartaoBandeira = '';
        $this->finalizarCartaoParcelasQtd = '1';
        $this->finalizarCartaoIntervalo = '30';
        $this->finalizarCartaoParcelasRows = [];
        $this->selectedFinalizarCartaoParcelaIndex = null;
        $this->finalizarCartaoTabelasListaAberta = false;
        $this->finalizarCartaoTabelasPredefinidas = [];
        $this->selectedFinalizarCartaoTabelaIndex = null;
        $this->finalizarCartaoTabelaId = null;
        $this->finalizarCartaoTaxaPreview = null;
        $this->resetConsultaTaxasCartaoCanhoto();
        $this->resetRepasseCartaoCanhotoEstado(desfazerAcrescimo: false);
        $this->osCanhotoOcultarParcelas = false;
        $this->osCanhotoTotalLabel = '0,00';
        $this->osCanhotoParcelasTotalLabel = '';
        $this->resetOsCanhotoTaxaUi();
    }

    /**
     * Canhoto OS: overlay no DOM (x-show) + skipRender — sem remorph do form.
     */
    protected function abrirCartaoCanhoto(bool $superTef = false): bool
    {
        unset($superTef);
        $this->finalizarCartaoModoSuperTef = false;
        $this->finalizarCartaoTabelasListaAberta = false;
        $this->finalizarCartaoTabelasPredefinidas = [];
        $this->selectedFinalizarCartaoTabelaIndex = null;
        $this->finalizarCartaoTabelaId = null;
        $this->finalizarCartaoConsultaTaxasAberta = false;
        $this->finalizarCartaoConsultaTaxasRows = [];
        $this->selectedFinalizarCartaoConsultaTaxaIndex = null;
        $this->osCanhotoConsultaTaxasRowsUi = [];
        $this->finalizarCartaoRepasseAviso = '';
        $this->ensureOsCanhotoOpcoesCached();
        $this->prepararCartaoCanhotoForm();
        $this->finalizarCartaoCanhotoAberta = true;
        $this->finalizarCartaoCanhotoConfirmado = false;
        $this->selectedFinalizarCartaoParcelaIndex = $this->finalizarCartaoParcelasRows !== [] ? 0 : null;
        if ($this->finalizarCartaoRepasseValorAplicado <= 0) {
            $this->finalizarCartaoRepasseBaseValor = round(max(0, (float) $this->finalizarCartaoTotalValor), 2);
        }
        $this->recalcularTaxaCartaoCanhotoPos();
        $this->syncOsCanhotoModalUi();
        $this->skipRender();
        $this->dispatch('erp-pdv-focus-finalizar-cartao-canhoto');

        return false;
    }

    protected function prepararCartaoCanhotoForm(): void
    {
        $pagamento = $this->resolvePagamentoCartaoParcelamentoAtivo() ?? [];
        $max = max(1, (int) ($pagamento['max_parcelas'] ?? 1));
        $prazo = max(0, (int) ($pagamento['prazo_cartao'] ?? 0));
        $intervalo = max(0, (int) ($pagamento['intervalo_parcelas'] ?? 0));

        if ($prazo <= 0) {
            $prazo = $intervalo > 0 ? $intervalo : 30;
        }

        if ($intervalo <= 0) {
            $intervalo = $prazo;
        }

        $this->finalizarCartaoIntervalo = (string) $intervalo;

        if (PdvFinalizarPagamentosHelper::isFormaConsiderarAVista($pagamento)) {
            $this->finalizarCartaoParcelasQtd = '1';
            $this->finalizarCartaoTabelaId = null;
            $this->finalizarCartaoIntervalo = '0';
            $this->gerarParcelasCartaoPorDias([0]);

            return;
        }

        if (PdvFinalizarPagamentosHelper::deveAssumirParcelaUnicaSemSelecao($pagamento)) {
            $this->finalizarCartaoParcelasQtd = '1';
            $this->finalizarCartaoTabelaId = null;
            $dias = PdvFinalizarPagamentosHelper::diasParcelaUnicaFinanceiro($pagamento);
            $this->finalizarCartaoIntervalo = (string) ($dias[0] ?? $intervalo);
            $this->gerarParcelasCartaoPorDias($dias);

            return;
        }

        $this->finalizarCartaoParcelasQtd = (string) min(max(1, (int) $this->finalizarCartaoParcelasQtd), $max);

        if ($this->finalizarCartaoParcelasRows === []) {
            $this->gerarParcelasCartaoCanhoto();
        }
    }

    public function gerarParcelasCartaoCanhoto(): void
    {
        $pagamento = $this->resolvePagamentoCartaoParcelamentoAtivo() ?? [];

        if (PdvFinalizarPagamentosHelper::isFormaConsiderarAVista($pagamento)) {
            $this->finalizarCartaoParcelasQtd = '1';
            $this->finalizarCartaoIntervalo = '0';
            $this->finalizarCartaoTabelaId = null;
            $this->finalizarCartaoCanhotoConfirmado = false;
            $this->gerarParcelasCartaoPorDias([0]);
            $this->selectedFinalizarCartaoParcelaIndex = 0;
            $this->syncOsCanhotoModalUi();
            $this->skipRender();
            $this->dispatch('erp-pdv-focus-finalizar-cartao-canhoto');

            return;
        }

        if (PdvFinalizarPagamentosHelper::deveAssumirParcelaUnicaSemSelecao($pagamento)) {
            $this->finalizarCartaoParcelasQtd = '1';
        }

        $max = max(1, (int) ($pagamento['max_parcelas'] ?? 12));
        $qtd = max(1, min($max, (int) preg_replace('/\D/', '', $this->finalizarCartaoParcelasQtd) ?: 1));
        $intervalo = max(0, (int) preg_replace('/\D/', '', $this->finalizarCartaoIntervalo) ?: 30);

        $this->finalizarCartaoParcelasQtd = (string) $qtd;
        $this->finalizarCartaoIntervalo = (string) $intervalo;
        $this->finalizarCartaoCanhotoConfirmado = false;
        $this->finalizarCartaoTabelaId = null;

        $dias = [];
        for ($i = 1; $i <= $qtd; $i++) {
            $dias[] = $intervalo * $i;
        }

        $this->gerarParcelasCartaoPorDias($dias);
        $this->selectedFinalizarCartaoParcelaIndex = 0;
        $this->syncOsCanhotoModalUi();
        $this->skipRender();
        $this->dispatch('erp-pdv-focus-finalizar-cartao-canhoto');
    }

    public function selectFinalizarCartaoParcelaRow(int $index): void
    {
        if (! isset($this->finalizarCartaoParcelasRows[$index])) {
            $this->skipRender();

            return;
        }

        $this->selectedFinalizarCartaoParcelaIndex = $index;
        $this->skipRender();
    }

    public function updatedFinalizarCartaoMaquininha(mixed $value): void
    {
        $this->pdvUpdatedFinalizarCartaoMaquininha($value);
        $this->syncOsCanhotoModalUi();
        $this->skipRender();
    }

    public function updatedFinalizarCartaoBandeira(mixed $value): void
    {
        $this->pdvUpdatedFinalizarCartaoBandeira($value);
        $this->syncOsCanhotoModalUi();
        $this->skipRender();
    }

    public function updatedFinalizarCartaoParcelasQtd(mixed $value): void
    {
        $this->pdvUpdatedFinalizarCartaoParcelasQtd($value);
        $this->syncOsCanhotoModalUi();
        $this->skipRender();
    }

    public function updatedFinalizarCartaoRepasseMarcado(mixed $value): void
    {
        $this->pdvUpdatedFinalizarCartaoRepasseMarcado($value);
        $this->syncOsCanhotoModalUi();
        $this->skipRender();
    }

    public function abrirConsultaTaxasCartaoCanhoto(): void
    {
        $this->pdvAbrirConsultaTaxasCartaoCanhoto();
        $this->syncOsCanhotoConsultaTaxasRowsUi();
        $this->syncOsCanhotoModalUi();
        $this->skipRender();
    }

    public function fecharConsultaTaxasCartaoCanhoto(): void
    {
        $this->pdvFecharConsultaTaxasCartaoCanhoto();
        $this->osCanhotoConsultaTaxasRowsUi = [];
        $this->syncOsCanhotoModalUi();
        $this->skipRender();
    }

    public function selectFinalizarCartaoConsultaTaxaRow(int $index): void
    {
        $this->pdvSelectFinalizarCartaoConsultaTaxaRow($index);
        $this->skipRender();
    }

    public function aplicarConsultaTaxaCartaoCanhoto(): void
    {
        $this->pdvAplicarConsultaTaxaCartaoCanhoto();
        $this->osCanhotoConsultaTaxasRowsUi = [];
        $this->syncOsCanhotoModalUi();
        $this->skipRender();
        $this->dispatch('erp-pdv-focus-finalizar-cartao-canhoto');
    }

    public function cancelFinalizarCartaoCanhoto(): void
    {
        if (! $this->finalizarCartaoCanhotoAberta) {
            $this->skipRender();

            return;
        }

        if ($this->finalizarCartaoConsultaTaxasAberta) {
            $this->fecharConsultaTaxasCartaoCanhoto();

            return;
        }

        $this->desfazerRepasseCartaoCanhoto();
        $this->finalizarCartaoCanhotoAberta = false;
        $this->finalizarCartaoTabelasListaAberta = false;
        $this->resetConsultaTaxasCartaoCanhoto();
        $this->resetRepasseCartaoCanhotoEstado(desfazerAcrescimo: false);
        $this->osCanhotoConsultaTaxasRowsUi = [];
        $this->syncOsCanhotoModalUi();
        $this->skipRender();
        $this->dispatch('erp-os-focus-finalizar-pagamento', index: $this->osPagamentoIndex ?? 0);
    }

    public function concluirCartaoCanhoto(): void
    {
        $pagamento = $this->resolvePagamentoCartaoParcelamentoAtivo() ?? [];

        if (
            $this->finalizarCartaoParcelasRows === []
            && PdvFinalizarPagamentosHelper::isFormaConsiderarAVista($pagamento)
        ) {
            $this->gerarParcelasCartaoPorDias([0]);
        }

        if ($this->finalizarCartaoParcelasRows === []) {
            $this->notifyPdvError(
                'Gere as parcelas do cartão.',
                $this->osCanhotoOcultarParcelas
                    ? 'Confirme o canhoto à vista com F7.'
                    : 'Informe Qtd. Parcelas + Intervalo e use F2 | Gerar.',
            );
            $this->skipRender();

            return;
        }

        $this->finalizarCartaoNsu = mb_strtoupper(trim($this->finalizarCartaoNsu), 'UTF-8');
        $this->finalizarCartaoAutorizacao = mb_strtoupper(trim($this->finalizarCartaoAutorizacao), 'UTF-8');
        $this->finalizarCartaoMaquininha = mb_strtoupper(trim($this->finalizarCartaoMaquininha), 'UTF-8');
        $this->finalizarCartaoBandeira = mb_strtoupper(trim($this->finalizarCartaoBandeira), 'UTF-8');

        if ($this->canhotoPosControleTaxasAtivo() && ! $this->canhotoPosMaquininhaBandeiraInformados()) {
            $this->notifyPdvError(
                'Selecione maquininha e bandeira.',
                'Com o controle de taxas habilitado, esses campos são obrigatórios no canhoto POS.',
            );
            $this->skipRender();
            $this->dispatch('erp-pdv-focus-finalizar-cartao-canhoto');

            return;
        }

        $this->recalcularTaxaCartaoCanhotoPos();
        if ($this->finalizarCartaoRepasseMarcado) {
            $this->aplicarRepasseCartaoCanhoto();
        }

        $this->finalizarCartaoCanhotoConfirmado = true;
        $this->finalizarCartaoCanhotoAberta = false;
        $this->finalizarCartaoConsultaTaxasAberta = false;
        $this->osCanhotoConsultaTaxasRowsUi = [];

        $dias = collect($this->finalizarCartaoParcelasRows)
            ->map(fn (array $row): int => (int) ($row['dias'] ?? 0))
            ->values()
            ->all();

        if ($dias !== []) {
            $this->osTabelaPrazoDias = implode(',', $dias);
        }

        $this->syncOsCanhotoModalUi();
        $this->skipRender();
        $this->dispatch('erp-os-focus-finalizar-pagamento', index: $this->osPagamentoIndex ?? 0);
    }

    /**
     * OS: lupa sem listar a matriz no banco — a lista só carrega no clique.
     */
    protected function atualizarConsultarTaxasDisponivel(): void
    {
        $this->finalizarCartaoConsultarTaxasDisponivel = false;

        if ($this->finalizarCartaoModoSuperTef) {
            return;
        }

        $pagamento = $this->resolvePagamentoCartaoContasReceber();
        if ($pagamento === null) {
            return;
        }

        if (! app(CartaoTaxaCalculoService::class)->formaTemControleAtivo($pagamento)) {
            return;
        }

        if (! $this->canhotoPosMaquininhaBandeiraInformados()) {
            return;
        }

        $this->finalizarCartaoConsultarTaxasDisponivel = true;
    }

    protected function syncOsCanhotoModalUi(): void
    {
        $pagamento = $this->resolvePagamentoCartaoParcelamentoAtivo();
        $this->osCanhotoOcultarParcelas = $pagamento !== null
            && PdvFinalizarPagamentosHelper::deveAssumirParcelaUnicaSemSelecao($pagamento);
        $this->osCanhotoTotalLabel = ErpMoney::formatBr($this->finalizarCartaoTotalValor);
        $this->osCanhotoParcelasTotalLabel = $this->finalizarCartaoParcelasTotalLabel;

        $preview = $this->finalizarCartaoTaxaPreview;
        $this->osCanhotoTaxaVisivel = is_array($preview);
        $this->osCanhotoTaxaCadastradaUi = is_array($preview) && (bool) ($preview['cadastrada'] ?? false);
        $this->osCanhotoTaxaPctLabel = $this->osCanhotoTaxaCadastradaUi
            ? (string) $this->finalizarCartaoTaxaPercentualLabel
            : '';
        $this->osCanhotoTaxaValorLabel = $this->osCanhotoTaxaCadastradaUi
            ? ErpMoney::formatBr((float) ($preview['valor_taxa'] ?? 0))
            : '';
        $this->osCanhotoTaxaLiquidoLabel = $this->osCanhotoTaxaCadastradaUi
            ? ErpMoney::formatBr((float) ($preview['valor_liquido'] ?? 0))
            : '';
        $this->osCanhotoTaxaOrigemUi = is_array($preview)
            ? (string) $this->finalizarCartaoTaxaOrigemLabel
            : '';
        $this->osCanhotoLupaVisivel = (bool) $this->finalizarCartaoConsultarTaxasDisponivel;
        $this->osCanhotoRepasseBlocoVisivel = $this->finalizarCartaoRepasseDisponivel
            || $this->finalizarCartaoRepasseAviso !== '';
        $this->osCanhotoRepasseDeltaLabel = $this->finalizarCartaoRepasseMarcado
            && $this->finalizarCartaoRepasseValorAplicado > 0
            ? ErpMoney::formatBr($this->finalizarCartaoRepasseValorAplicado)
            : '';

        if ($this->finalizarCartaoConsultaTaxasAberta && $this->osCanhotoConsultaTaxasRowsUi === [] && $this->finalizarCartaoConsultaTaxasRows !== []) {
            $this->syncOsCanhotoConsultaTaxasRowsUi();
        }

        if ($this->osFaturamentoOpen) {
            $this->dispatchOsFinTotaisAposRepasseCartao();
        }
    }

    protected function dispatchOsFinTotaisAposRepasseCartao(): void
    {
        $cartaoIndex = null;
        $cartaoValor = null;

        foreach ($this->osMeiosPagamento as $i => $meio) {
            if (! PdvFinalizarPagamentosHelper::isFormaUsaPos($meio)) {
                continue;
            }
            $cartaoIndex = (int) $i;
            $cartaoValor = (string) ($meio['valor'] ?? '0,00');
            if (ErpMoney::parseBr($cartaoValor) > 0) {
                break;
            }
        }

        $total = (float) $this->moneyOs($this->osTotalLiquido());

        $this->dispatch(
            'erp-os-sync-fin-apos-repasse-cartao',
            acrescimoPct: $this->osAcrescimoPct,
            acrescimoValor: $this->osAcrescimoValor,
            totalPagar: $this->formatOsMoney($this->osTotalLiquido()),
            totalPagarRaw: number_format($total, 2, '.', ''),
            restante: $this->formatOsMoney($this->osValorRestante()),
            troco: $this->formatOsMoney($this->osTroco()),
            cartaoIndex: $cartaoIndex,
            cartaoValor: $cartaoValor,
            canhotoTotal: $this->osCanhotoTotalLabel,
        );
    }

    protected function syncOsCanhotoConsultaTaxasRowsUi(): void
    {
        $rows = [];
        foreach ($this->finalizarCartaoConsultaTaxasRows as $row) {
            $rows[] = [
                'qtd' => (int) ($row['qtd'] ?? 0),
                'label' => (string) ($row['label'] ?? (($row['qtd'] ?? 0).'x')),
                'taxa_label' => (string) ($row['taxa_label'] ?? '—'),
                'valor_taxa_label' => ErpMoney::formatBr((float) ($row['valor_taxa'] ?? 0)),
                'valor_liquido_label' => ErpMoney::formatBr((float) ($row['valor_liquido'] ?? 0)),
            ];
        }
        $this->osCanhotoConsultaTaxasRowsUi = $rows;
    }

    protected function resetOsCanhotoTaxaUi(): void
    {
        $this->osCanhotoTaxaVisivel = false;
        $this->osCanhotoTaxaCadastradaUi = false;
        $this->osCanhotoTaxaPctLabel = '';
        $this->osCanhotoTaxaValorLabel = '';
        $this->osCanhotoTaxaLiquidoLabel = '';
        $this->osCanhotoTaxaOrigemUi = '';
        $this->osCanhotoLupaVisivel = false;
        $this->osCanhotoRepasseBlocoVisivel = false;
        $this->osCanhotoRepasseDeltaLabel = '';
        $this->osCanhotoConsultaTaxasRowsUi = [];
    }

    protected function ensureOsCanhotoOpcoesCached(): void
    {
        if ($this->osCanhotoMaquininhas === []) {
            $this->osCanhotoMaquininhas = array_values(CartaoMaquininha::optionsAtivas());
        }

        if ($this->osCanhotoBandeiras === []) {
            $this->osCanhotoBandeiras = array_values(CartaoBandeira::optionsAtivas());
        }
    }

    protected function atualizarValorPagamentoCartaoCanhoto(float $valor): void
    {
        $valorBr = ErpMoney::formatBr(round(max(0, $valor), 2));

        foreach ($this->osMeiosPagamento as $i => $meio) {
            if (! PdvFinalizarPagamentosHelper::isFormaUsaPos($meio)) {
                continue;
            }
            if (ErpMoney::parseBr($meio['valor'] ?? '0') <= 0 && $this->finalizarCartaoRepasseValorAplicado <= 0) {
                if ($this->finalizarCartaoRepasseBaseValor <= 0) {
                    continue;
                }
            }

            $this->osMeiosPagamento[$i]['valor'] = $valorBr;
            break;
        }
    }

    protected function contarCartoesPosComValor(): int
    {
        $n = 0;
        foreach ($this->osMeiosPagamento as $meio) {
            if (! PdvFinalizarPagamentosHelper::isFormaUsaPos($meio)) {
                continue;
            }
            if (ErpMoney::parseBr($meio['valor'] ?? '0') > 0) {
                $n++;
            }
        }

        return $n;
    }

    /**
     * Trait PDV lê/escreve finalizarForm['acrescimo_venda']. Na OS o canônico é osAcrescimo*.
     */
    protected function aplicarRepasseCartaoCanhoto(): bool
    {
        $this->syncOsFinalizarFormAcrescimoFromPedido();
        $ok = $this->pdvAplicarRepasseCartaoCanhoto();
        $this->syncOsFinalizarFormAcrescimoFromPedido();

        return $ok;
    }

    protected function desfazerRepasseCartaoCanhoto(): void
    {
        $this->syncOsFinalizarFormAcrescimoFromPedido();
        $this->pdvDesfazerRepasseCartaoCanhoto();
        $this->syncOsFinalizarFormAcrescimoFromPedido();
    }

    protected function syncOsFinalizarFormAcrescimoFromPedido(): void
    {
        $this->finalizarForm = [
            'acrescimo_venda' => $this->osAcrescimoValor !== ''
                ? $this->osAcrescimoValor
                : '0,00',
        ];
    }

    protected function gravarAcrescimoFormSemDeltaRepasse(float $acrescimo): void
    {
        $valor = max(0, round($acrescimo, 2));
        $this->osAcrescimoValor = ErpMoney::formatBr($valor);
        $base = $this->moneyOs($this->totalGeral);
        $this->osAcrescimoPct = bccomp($base, '0.00', 2) === 1
            ? $this->formatOsMoney(bcdiv(bcmul($this->moneyOs($this->osAcrescimoValor), '100', 4), $base, 2))
            : '0,00';
        $this->syncOsFinalizarFormAcrescimoFromPedido();
    }

    protected function motivoImpedimentoRepasseCartao(float $pct): ?string
    {
        $base = $this->resolverBaseOriginalRepasseCartao();
        $calc = app(CartaoTaxaCalculoService::class)->calcularRepasseIntegral($base, $pct);
        if ($calc === null) {
            return 'Taxa inválida para repasse integral (deve ser maior que 0% e menor que 100%).';
        }

        $delta = (float) $calc['valor_taxa'];
        $atual = ErpMoney::parseBr($this->osAcrescimoValor);
        $semTaxa = round($atual - $this->finalizarCartaoRepasseValorAplicado, 2);
        $projetado = round($semTaxa + $delta, 2);

        $maxPct = $this->osAcrescimoMaximoPct();
        if ($maxPct > 0) {
            $subtotal = (float) $this->moneyOs($this->totalGeral);
            $maxValor = round($subtotal * $maxPct / 100, 2);
            if ($projetado > $maxValor + 0.004) {
                return 'Repasse ultrapassa o limite de acréscimo ('.ErpMoney::formatBr($maxPct).'%). A OS pode seguir sem repasse.';
            }
        }

        return null;
    }

    private function osAcrescimoMaximoPct(): float
    {
        return (float) (ErpContext::currentEmpresa()?->param_acrescimo_maximo ?? 0);
    }

    /**
     * Anexa payload do canhoto (dias + taxa) na linha POS com valor.
     *
     * @param  list<array<string, mixed>>  $pagamentos
     * @return list<array<string, mixed>>
     */
    protected function osMeiosComCartaoCanhotoPayload(array $pagamentos): array
    {
        $canhoto = $this->finalizarCartaoCanhotoPayload();
        if ($canhoto === null) {
            return $pagamentos;
        }

        foreach ($pagamentos as $i => $meio) {
            if (! PdvFinalizarPagamentosHelper::isFormaUsaPos($meio)) {
                continue;
            }
            if (ErpMoney::parseBr($meio['valor'] ?? '0') <= 0) {
                continue;
            }

            $pagamentos[$i]['cartao_canhoto'] = $canhoto;
            break;
        }

        return $pagamentos;
    }
}

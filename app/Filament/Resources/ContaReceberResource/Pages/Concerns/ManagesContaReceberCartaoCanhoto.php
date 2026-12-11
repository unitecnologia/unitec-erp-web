<?php

namespace App\Filament\Resources\ContaReceberResource\Pages\Concerns;

use App\Filament\Pages\Concerns\ManagesPdvFinalizarCartaoCanhoto;
use App\Models\CartaoBandeira;
use App\Models\CartaoMaquininha;
use App\Models\ContaReceber;
use App\Models\FormaPagamento;
use App\Support\Erp\ErpMoney;
use App\Support\Erp\Pdv\CartaoTaxaCalculoService;
use App\Support\Erp\Pdv\PdvFinalizarPagamentosHelper;
use Filament\Notifications\Notification;

/**
 * Canhoto POS + taxas na Baixa de Contas a Receber (mesmo stack do PDV/TV/OS).
 * Só para pagamento NOVO em cartão — não reaplica taxa em títulos já cartão.
 * Dívida/juros/desconto/parcial intactos; repasse só no canhoto + histórico.
 */
trait ManagesContaReceberCartaoCanhoto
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
     * Espelho mínimo do PDV para o trait de repasse (não altera juros/desconto da baixa).
     *
     * @var array{acrescimo_venda: string}
     */
    public array $finalizarForm = [
        'acrescimo_venda' => '0,00',
    ];

    /** Valor cobrado na maquininha (L ou V com repasse). Não altera baixaValorRecebido. */
    public float $crCanhotoValorCobrado = 0.0;

    public bool $crCanhotoOcultarParcelas = false;

    public string $crCanhotoTotalLabel = '0,00';

    public string $crCanhotoParcelasTotalLabel = '';

    /** @var list<string> */
    public array $crCanhotoMaquininhas = [];

    /** @var list<string> */
    public array $crCanhotoBandeiras = [];

    public bool $crCanhotoTaxaVisivel = false;

    public bool $crCanhotoTaxaCadastradaUi = false;

    public string $crCanhotoTaxaPctLabel = '';

    public string $crCanhotoTaxaValorLabel = '';

    public string $crCanhotoTaxaLiquidoLabel = '';

    public string $crCanhotoTaxaOrigemUi = '';

    public bool $crCanhotoLupaVisivel = false;

    public bool $crCanhotoRepasseBlocoVisivel = false;

    public string $crCanhotoRepasseDeltaLabel = '';

    /** @var list<array{qtd: int, label: string, taxa_label: string, valor_taxa_label: string, valor_liquido_label: string}> */
    public array $crCanhotoConsultaTaxasRowsUi = [];

    public function getFinalizarCartaoTotalValorProperty(): float
    {
        if ($this->crCanhotoValorCobrado > 0.009) {
            return round($this->crCanhotoValorCobrado, 2);
        }

        return round(max(0, ErpMoney::parseBr($this->baixaValorAReceber ?? '0')), 2);
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function resolvePagamentoCartaoContasReceber(): ?array
    {
        if (! $this->baixaDeveAbrirCanhotoCartao()) {
            return null;
        }

        $forma = $this->baixaFormaSelecionadaOptions();
        if ($forma === null) {
            return null;
        }

        $valor = $this->finalizarCartaoTotalValor;
        if ($valor <= 0) {
            return null;
        }

        return array_merge($forma, [
            'forma_pagamento_id' => (int) ($forma['id'] ?? 0),
            'forma' => (string) ($forma['descricao'] ?? $forma['label'] ?? ''),
            'descricao' => (string) ($forma['descricao'] ?? $forma['label'] ?? ''),
            'valor' => ErpMoney::formatBr($valor),
        ]);
    }

    protected function finalizarTemCartaoContasReceberComValor(): bool
    {
        return $this->baixaDeveAbrirCanhotoCartao()
            && ErpMoney::parseBr($this->baixaValorAReceber ?? '0') > 0.009;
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

    /**
     * Pagamento novo em cartão POS/controle — não aplica em título já cartão.
     */
    protected function baixaDeveAbrirCanhotoCartao(): bool
    {
        if (! $this->baixaModalOpen || $this->baixaContaIds === []) {
            return false;
        }

        if ($this->baixaTitulosSaoCartaoExistente()) {
            return false;
        }

        $forma = $this->baixaFormaSelecionadaOptions();
        if ($forma === null) {
            return false;
        }

        return PdvFinalizarPagamentosHelper::isFormaUsaPos($forma)
            || PdvFinalizarPagamentosHelper::precisaCanhotoPosManual($forma);
    }

    protected function baixaTitulosSaoCartaoExistente(): bool
    {
        if ($this->baixaContaIds === []) {
            return true;
        }

        $contas = ContaReceber::query()
            ->whereIn('id', $this->baixaContaIds)
            ->get(['id', 'forma', 'cartao_nsu', 'cartao_autorizacao', 'cartao_maquininha', 'cartao_bandeira', 'cartao_parcela']);

        if ($contas->isEmpty()) {
            return true;
        }

        return $contas->every(fn (ContaReceber $conta): bool => $this->contaReceberJaEhCartao($conta));
    }

    protected function contaReceberJaEhCartao(ContaReceber $conta): bool
    {
        $forma = mb_strtolower(trim((string) ($conta->forma ?? '')), 'UTF-8');
        if ($forma === ContaReceber::FORMA_CARTAO || str_contains($forma, 'cartao') || str_contains($forma, 'cartão')) {
            return true;
        }

        return filled($conta->cartao_nsu)
            || filled($conta->cartao_autorizacao)
            || filled($conta->cartao_maquininha)
            || filled($conta->cartao_bandeira)
            || filled($conta->cartao_parcela);
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function baixaFormaSelecionadaOptions(): ?array
    {
        $formaId = (int) ($this->baixaFormaPagamentoId ?? 0);
        if ($formaId <= 0) {
            return null;
        }

        foreach ($this->baixaFormasOptions as $opcao) {
            if ((int) ($opcao['id'] ?? 0) === $formaId) {
                return $opcao;
            }
        }

        return null;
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
        $this->crCanhotoValorCobrado = 0.0;
        $this->crCanhotoOcultarParcelas = false;
        $this->crCanhotoTotalLabel = '0,00';
        $this->crCanhotoParcelasTotalLabel = '';
        $this->finalizarForm = ['acrescimo_venda' => '0,00'];
        $this->resetCrCanhotoTaxaUi();
    }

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
        $this->crCanhotoConsultaTaxasRowsUi = [];
        $this->finalizarCartaoRepasseAviso = '';
        $this->ensureCrCanhotoOpcoesCached();

        $base = round(max(0, ErpMoney::parseBr($this->baixaValorAReceber ?? '0')), 2);
        $this->crCanhotoValorCobrado = $base;
        $this->finalizarCartaoRepasseBaseValor = $base;
        // Espelha acréscimo manual já informado na baixa (repasse soma Δ sem zerar).
        $this->finalizarForm = [
            'acrescimo_venda' => $this->baixaAcrescimo !== '' ? $this->baixaAcrescimo : '0,00',
        ];

        $this->prepararCartaoCanhotoForm();
        $this->finalizarCartaoCanhotoAberta = true;
        $this->finalizarCartaoCanhotoConfirmado = false;
        $this->selectedFinalizarCartaoParcelaIndex = $this->finalizarCartaoParcelasRows !== [] ? 0 : null;
        $this->recalcularTaxaCartaoCanhotoPos();
        $this->syncCrCanhotoModalUi();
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

        if (PdvFinalizarPagamentosHelper::isFormaConsiderarAVista($pagamento)
            || PdvFinalizarPagamentosHelper::deveAssumirParcelaUnicaSemSelecao($pagamento)) {
            $this->finalizarCartaoParcelasQtd = '1';
            $this->finalizarCartaoTabelaId = null;
            $dias = PdvFinalizarPagamentosHelper::isFormaConsiderarAVista($pagamento)
                ? [0]
                : PdvFinalizarPagamentosHelper::diasParcelaUnicaFinanceiro($pagamento);
            $this->finalizarCartaoIntervalo = (string) ($dias[0] ?? 0);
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
            $this->syncCrCanhotoModalUi();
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
        $this->syncCrCanhotoModalUi();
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
        $this->syncCrCanhotoModalUi();
        $this->skipRender();
    }

    public function updatedFinalizarCartaoBandeira(mixed $value): void
    {
        $this->pdvUpdatedFinalizarCartaoBandeira($value);
        $this->syncCrCanhotoModalUi();
        $this->skipRender();
    }

    public function updatedFinalizarCartaoParcelasQtd(mixed $value): void
    {
        $this->pdvUpdatedFinalizarCartaoParcelasQtd($value);
        $this->syncCrCanhotoModalUi();
        $this->skipRender();
    }

    public function updatedFinalizarCartaoRepasseMarcado(mixed $value): void
    {
        $this->pdvUpdatedFinalizarCartaoRepasseMarcado($value);
        $this->syncCrCanhotoModalUi();
        $this->skipRender();
    }

    public function abrirConsultaTaxasCartaoCanhoto(): void
    {
        $this->pdvAbrirConsultaTaxasCartaoCanhoto();
        $this->syncCrCanhotoConsultaTaxasRowsUi();
        $this->syncCrCanhotoModalUi();
        $this->skipRender();
        $this->dispatch('erp-pdv-focus-finalizar-cartao-canhoto');
    }

    public function fecharConsultaTaxasCartaoCanhoto(): void
    {
        $this->pdvFecharConsultaTaxasCartaoCanhoto();
        $this->crCanhotoConsultaTaxasRowsUi = [];
        $this->syncCrCanhotoModalUi();
        $this->skipRender();
        $this->dispatch('erp-pdv-focus-finalizar-cartao-canhoto');
    }

    public function selectFinalizarCartaoConsultaTaxaRow(int $index): void
    {
        $this->pdvSelectFinalizarCartaoConsultaTaxaRow($index);
        $this->skipRender();
    }

    public function aplicarConsultaTaxaCartaoCanhoto(): void
    {
        $this->pdvAplicarConsultaTaxaCartaoCanhoto();
        $this->crCanhotoConsultaTaxasRowsUi = [];
        $this->syncCrCanhotoModalUi();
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
        $this->crCanhotoConsultaTaxasRowsUi = [];
        $this->crCanhotoValorCobrado = round(max(0, ErpMoney::parseBr($this->baixaValorAReceber ?? '0')), 2);
        $this->syncCrCanhotoModalUi();
        // Remorph da baixa: preserva plano/acréscimo/valores no DOM ao sair do canhoto.
        $this->dispatch('erp-receber-focus-baixa-apos-canhoto');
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
                $this->crCanhotoOcultarParcelas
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

        $this->ensureBaixaPlanoContaSelecionado();
        $this->finalizarCartaoCanhotoConfirmado = true;
        $this->finalizarCartaoCanhotoAberta = false;
        $this->finalizarCartaoConsultaTaxasAberta = false;
        $this->crCanhotoConsultaTaxasRowsUi = [];
        $this->syncCrCanhotoModalUi();
        // Sem skipRender: remorph alinha selects (plano) e totais da baixa após o canhoto.
        $this->dispatch('erp-receber-focus-baixa-apos-canhoto');
    }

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

    protected function syncCrCanhotoModalUi(): void
    {
        $pagamento = $this->resolvePagamentoCartaoParcelamentoAtivo();
        $this->crCanhotoOcultarParcelas = $pagamento !== null
            && PdvFinalizarPagamentosHelper::deveAssumirParcelaUnicaSemSelecao($pagamento);
        $this->crCanhotoTotalLabel = ErpMoney::formatBr($this->finalizarCartaoTotalValor);
        $this->crCanhotoParcelasTotalLabel = $this->finalizarCartaoParcelasTotalLabel;

        $preview = $this->finalizarCartaoTaxaPreview;
        $this->crCanhotoTaxaVisivel = is_array($preview);
        $this->crCanhotoTaxaCadastradaUi = is_array($preview) && (bool) ($preview['cadastrada'] ?? false);
        $this->crCanhotoTaxaPctLabel = $this->crCanhotoTaxaCadastradaUi
            ? (string) $this->finalizarCartaoTaxaPercentualLabel
            : '';
        $this->crCanhotoTaxaValorLabel = $this->crCanhotoTaxaCadastradaUi
            ? ErpMoney::formatBr((float) ($preview['valor_taxa'] ?? 0))
            : '';
        $this->crCanhotoTaxaLiquidoLabel = $this->crCanhotoTaxaCadastradaUi
            ? ErpMoney::formatBr((float) ($preview['valor_liquido'] ?? 0))
            : '';
        $this->crCanhotoTaxaOrigemUi = is_array($preview)
            ? (string) $this->finalizarCartaoTaxaOrigemLabel
            : '';
        $this->crCanhotoLupaVisivel = (bool) $this->finalizarCartaoConsultarTaxasDisponivel;
        $this->crCanhotoRepasseBlocoVisivel = $this->finalizarCartaoRepasseDisponivel
            || $this->finalizarCartaoRepasseAviso !== '';
        $this->crCanhotoRepasseDeltaLabel = $this->finalizarCartaoRepasseMarcado
            && $this->finalizarCartaoRepasseValorAplicado > 0
            ? ErpMoney::formatBr($this->finalizarCartaoRepasseValorAplicado)
            : '';

        if ($this->finalizarCartaoConsultaTaxasAberta && $this->crCanhotoConsultaTaxasRowsUi === [] && $this->finalizarCartaoConsultaTaxasRows !== []) {
            $this->syncCrCanhotoConsultaTaxasRowsUi();
        }
    }

    protected function syncCrCanhotoConsultaTaxasRowsUi(): void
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
        $this->crCanhotoConsultaTaxasRowsUi = $rows;
    }

    protected function resetCrCanhotoTaxaUi(): void
    {
        $this->crCanhotoTaxaVisivel = false;
        $this->crCanhotoTaxaCadastradaUi = false;
        $this->crCanhotoTaxaPctLabel = '';
        $this->crCanhotoTaxaValorLabel = '';
        $this->crCanhotoTaxaLiquidoLabel = '';
        $this->crCanhotoTaxaOrigemUi = '';
        $this->crCanhotoLupaVisivel = false;
        $this->crCanhotoRepasseBlocoVisivel = false;
        $this->crCanhotoRepasseDeltaLabel = '';
        $this->crCanhotoConsultaTaxasRowsUi = [];
    }

    protected function ensureCrCanhotoOpcoesCached(): void
    {
        if ($this->crCanhotoMaquininhas === []) {
            $this->crCanhotoMaquininhas = array_values(CartaoMaquininha::optionsAtivas());
        }
        if ($this->crCanhotoBandeiras === []) {
            $this->crCanhotoBandeiras = array_values(CartaoBandeira::optionsAtivas());
        }
    }

    /**
     * Atualiza só o valor cobrado na maquininha — não mexe em baixaValorRecebido/juros/desconto.
     * Totais da baixa (acréscimo/valor a receber) vêm de gravarAcrescimoFormSemDeltaRepasse + recalcular.
     */
    protected function atualizarValorPagamentoCartaoCanhoto(float $valor): void
    {
        $this->crCanhotoValorCobrado = round(max(0, $valor), 2);
    }

    protected function contarCartoesPosComValor(): int
    {
        return $this->baixaDeveAbrirCanhotoCartao() ? 1 : 0;
    }

    protected function aplicarRepasseCartaoCanhoto(): bool
    {
        $this->syncCrFinalizarFormAcrescimoFromBaixa();
        $ok = $this->pdvAplicarRepasseCartaoCanhoto();
        $this->syncCrFinalizarFormAcrescimoFromBaixa();
        $this->syncCrCanhotoModalUi();

        return $ok;
    }

    protected function desfazerRepasseCartaoCanhoto(): void
    {
        $this->syncCrFinalizarFormAcrescimoFromBaixa();
        $this->pdvDesfazerRepasseCartaoCanhoto();
        $this->syncCrFinalizarFormAcrescimoFromBaixa();
        $this->syncCrCanhotoModalUi();
    }

    protected function syncCrFinalizarFormAcrescimoFromBaixa(): void
    {
        $this->finalizarForm = [
            'acrescimo_venda' => $this->baixaAcrescimo !== '' ? $this->baixaAcrescimo : '0,00',
        ];
    }

    /**
     * Repasse na baixa: grava Δ no acréscimo (preserva manual), recalcula valor a receber/recebido
     * e alinha total do canhoto — sem alterar o principal da dívida.
     */
    protected function gravarAcrescimoFormSemDeltaRepasse(float $acrescimo): void
    {
        $valor = max(0, round($acrescimo, 2));
        $this->baixaAcrescimo = ErpMoney::formatBr($valor);
        $basePct = round(
            ErpMoney::parseBr($this->baixaSaldo)
            + ErpMoney::parseBr($this->baixaJuros)
            + ErpMoney::parseBr($this->baixaMulta),
            2,
        );
        $this->baixaPercAcrescimo = $this->percentualSobre($valor, $basePct);
        if ($valor > 0.009) {
            $this->baixaAcrescimoEditado = true;
        }
        $this->finalizarForm = [
            'acrescimo_venda' => $this->baixaAcrescimo,
        ];

        // Evita loop com sincronizarCanhotoAposRecalculoBaixa durante aplicar/desfazer repasse.
        $wasSyncing = $this->finalizarCartaoRepasseEmSync;
        $this->finalizarCartaoRepasseEmSync = true;
        try {
            $this->recalcularBaixaReceber();
        } finally {
            $this->finalizarCartaoRepasseEmSync = $wasSyncing;
        }
    }

    protected function motivoImpedimentoRepasseCartao(float $pct): ?string
    {
        $base = $this->resolverBaseOriginalRepasseCartao();
        $calc = app(CartaoTaxaCalculoService::class)->calcularRepasseIntegral($base, $pct);
        if ($calc === null) {
            return 'Taxa inválida para repasse integral (deve ser maior que 0% e menor que 100%).';
        }

        return null;
    }

    /**
     * Após troca do meio: abre canhoto se for pagamento novo em cartão.
     */
    protected function syncBaixaCanhotoAposTrocaForma(): void
    {
        $this->resetFinalizarCartaoCanhoto();

        if (! $this->baixaDeveAbrirCanhotoCartao()) {
            return;
        }

        $this->ensureCartaoCanhoto();
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function baixaCartaoCanhotoPayloadParaService(): ?array
    {
        if (! $this->baixaDeveAbrirCanhotoCartao()) {
            return null;
        }

        return $this->finalizarCartaoCanhotoPayload();
    }
}

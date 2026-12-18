<?php

namespace App\Filament\Pages\Concerns;

use App\Models\FormaPagamento;
use App\Support\Erp\ErpMoney;
use App\Support\Erp\Pdv\CartaoTaxaCalculoService;
use App\Support\Erp\Pdv\PdvFinalizarPagamentosHelper;
use Carbon\Carbon;

/**
 * Cartão Contas a Receber: canhoto POS (NSU/auth/bandeira + parcelas).
 * SuperTEF Crédito: reusa o mesmo overlay de parcelas (Qtd/Intervalo/F2/F7 e F8 tabelas),
 * sem NSU manual e sem gerar títulos CR — installment_count vai para a adquirente.
 */
trait ManagesPdvFinalizarCartaoCanhoto
{
    public bool $finalizarCartaoCanhotoAberta = false;

    public bool $finalizarCartaoCanhotoConfirmado = false;

    /** true = overlay em modo SuperTEF Crédito (sem canhoto manual / sem CR). */
    public bool $finalizarCartaoModoSuperTef = false;

    public string $finalizarCartaoNsu = "";

    public string $finalizarCartaoAutorizacao = "";

    public string $finalizarCartaoMaquininha = "";

    public string $finalizarCartaoBandeira = "";

    public string $finalizarCartaoParcelasQtd = "1";

    public string $finalizarCartaoIntervalo = "30";

    /** @var array<int, array{documento: string, vencimento: string, valor: string, dias: int}> */
    public array $finalizarCartaoParcelasRows = [];

    public ?int $selectedFinalizarCartaoParcelaIndex = null;

    public bool $finalizarCartaoTabelasListaAberta = false;

    /** @var array<int, array{tabela_prazo_id: int, dias: string, label: string}> */
    public array $finalizarCartaoTabelasPredefinidas = [];

    public ?int $selectedFinalizarCartaoTabelaIndex = null;

    public ?int $finalizarCartaoTabelaId = null;

    /**
     * Preview da taxa no canhoto POS (somente quando controle habilitado).
     *
     * @var array{
     *     habilitado: bool,
     *     cadastrada: bool,
     *     taxa_percentual: float|null,
     *     valor_taxa: float|null,
     *     valor_liquido: float|null,
     *     origem: string,
     *     especifica: bool,
     *     qtd_parcelas: int,
     *     forma_pagamento_id: int
     * }|null
     */
    public ?array $finalizarCartaoTaxaPreview = null;

    /** Exibe o botão Consultar taxas (combo com ao menos uma taxa cadastrada). */
    public bool $finalizarCartaoConsultarTaxasDisponivel = false;

    public bool $finalizarCartaoConsultaTaxasAberta = false;

    /**
     * @var list<array{
     *     qtd: int,
     *     label: string,
     *     taxa_percentual: float,
     *     taxa_label: string,
     *     valor_taxa: float,
     *     valor_liquido: float,
     *     valor_cobrado: float
     * }>
     */
    public array $finalizarCartaoConsultaTaxasRows = [];

    public ?int $selectedFinalizarCartaoConsultaTaxaIndex = null;

    /** Checkbox / auto: repasse da taxa ao consumidor no canhoto POS. */
    public bool $finalizarCartaoRepasseMarcado = false;

    /** Exibe a opção de repasse (modo permite + taxa específica > 0 + sem impedimento estrutural). */
    public bool $finalizarCartaoRepasseDisponivel = false;

    public string $finalizarCartaoRepasseModo = FormaPagamento::REPASSE_TAXA_NAO;

    /** Aviso de impedimento (acréscimo off, teto, multi-cartão, etc.). Não bloqueia venda sem repasse. */
    public string $finalizarCartaoRepasseAviso = '';

    /** Δ de acréscimo atualmente aplicado pelo repasse (para desfazer sem tocar no manual). */
    public float $finalizarCartaoRepasseValorAplicado = 0.0;

    /** Valor do cartão antes do repasse (L). */
    public float $finalizarCartaoRepasseBaseValor = 0.0;

    /** Evita loop recalcular → aplicar → gerar → recalcular. */
    public bool $finalizarCartaoRepasseEmSync = false;

    /** Evita que a qtd digitada dispare outra geração no meio do Gerar. */
    protected bool $finalizarCartaoGerandoParcelas = false;

    public function getFinalizarCartaoParcelasTotalLabelProperty(): string
    {
        $total = collect($this->finalizarCartaoParcelasRows)->sum(
            fn (array $row): float => ErpMoney::parseBr($row["valor"] ?? "0"),
        );

        return $this->finalizarCartaoParcelasRows === []
            ? ""
            : ErpMoney::formatBr($total);
    }

    public function getFinalizarCartaoTotalValorProperty(): float
    {
        $pagamento = $this->resolvePagamentoCartaoParcelamentoAtivo();
        if ($pagamento === null) {
            return 0.0;
        }

        return ErpMoney::parseBr($pagamento["valor"] ?? "0");
    }

    public function getFinalizarCartaoModoPrazoProperty(): string
    {
        $pagamento = $this->resolvePagamentoCartaoParcelamentoAtivo();

        return FormaPagamento::normalizeModoPrazo($pagamento["modo_prazo"] ?? null);
    }

    /** POS canhoto: à vista / Financeiro 1x — esconde Qtd/Intervalo/F2 (NSU permanece). */
    public function getFinalizarCartaoOcultarEscolhaParcelasProperty(): bool
    {
        if ($this->finalizarCartaoModoSuperTef) {
            return false;
        }

        $pagamento = $this->resolvePagamentoCartaoParcelamentoAtivo();

        return $pagamento !== null
            && PdvFinalizarPagamentosHelper::deveAssumirParcelaUnicaSemSelecao($pagamento);
    }

    protected function resetFinalizarCartaoCanhoto(): void
    {
        $this->finalizarCartaoCanhotoAberta = false;
        $this->finalizarCartaoCanhotoConfirmado = false;
        $this->finalizarCartaoModoSuperTef = false;
        $this->finalizarCartaoNsu = "";
        $this->finalizarCartaoAutorizacao = "";
        $this->finalizarCartaoMaquininha = "";
        $this->finalizarCartaoBandeira = "";
        $this->finalizarCartaoParcelasQtd = "1";
        $this->finalizarCartaoIntervalo = "30";
        $this->finalizarCartaoParcelasRows = [];
        $this->selectedFinalizarCartaoParcelaIndex = null;
        $this->finalizarCartaoTabelasListaAberta = false;
        $this->finalizarCartaoTabelasPredefinidas = [];
        $this->selectedFinalizarCartaoTabelaIndex = null;
        $this->finalizarCartaoTabelaId = null;
        $this->finalizarCartaoTaxaPreview = null;
        $this->resetConsultaTaxasCartaoCanhoto();
        $this->resetRepasseCartaoCanhotoEstado(desfazerAcrescimo: false);
    }

    public function updatedFinalizarCartaoMaquininha(mixed $value): void
    {
        if ($this->finalizarCartaoModoSuperTef) {
            return;
        }
        $this->fecharConsultaTaxasCartaoCanhoto();
        $this->recalcularTaxaCartaoCanhotoPos();
    }

    public function updatedFinalizarCartaoBandeira(mixed $value): void
    {
        if ($this->finalizarCartaoModoSuperTef) {
            return;
        }
        $this->fecharConsultaTaxasCartaoCanhoto();
        $this->recalcularTaxaCartaoCanhotoPos();
    }

    public function updatedFinalizarCartaoParcelasQtd(mixed $value): void
    {
        if ($this->finalizarCartaoModoSuperTef) {
            return;
        }
        // Preview usa a qtd digitada mesmo antes de Gerar (F2).
        $this->recalcularTaxaCartaoCanhotoPos();
    }

    public function updatedFinalizarCartaoRepasseMarcado(mixed $value): void
    {
        if ($this->finalizarCartaoModoSuperTef || $this->finalizarCartaoRepasseEmSync) {
            return;
        }

        if (filter_var($value, FILTER_VALIDATE_BOOLEAN)) {
            $ok = $this->aplicarRepasseCartaoCanhoto();
            if (! $ok) {
                $this->finalizarCartaoRepasseMarcado = false;
            }
        } else {
            $this->desfazerRepasseCartaoCanhoto();
            $this->finalizarCartaoRepasseMarcado = false;
        }

        $this->atualizarConsultaTaxasSeAberta();
    }

    protected function finalizarTemCartaoContasReceberComValor(): bool
    {
        foreach ($this->finalizarPagamentos as $pagamento) {
            if (! PdvFinalizarPagamentosHelper::precisaCanhotoPosManual($pagamento)) {
                continue;
            }
            if (ErpMoney::parseBr($pagamento["valor"] ?? "0") > 0) {
                return true;
            }
        }

        return false;
    }

    protected function finalizarTemSuperTefCreditoComValor(): bool
    {
        foreach ($this->finalizarPagamentos as $pagamento) {
            if (! PdvFinalizarPagamentosHelper::isFormaSuperTefCredito($pagamento)) {
                continue;
            }
            if (ErpMoney::parseBr($pagamento["valor"] ?? "0") > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Cartão POS manual (usa_pos ou legado Contas a Receber) exige canhoto confirmado (F7).
     */
    protected function ensureCartaoCanhoto(bool $abrirSeNecessario = true): bool
    {
        if (! $this->finalizarTemCartaoContasReceberComValor()) {
            return true;
        }

        if ($this->finalizarCartaoModoSuperTef) {
            // Overlay estava em SuperTEF; POS CR precisa reabrir em modo canhoto.
            $this->finalizarCartaoCanhotoConfirmado = false;
        }

        if ($this->finalizarCartaoCanhotoConfirmado && $this->finalizarCartaoParcelasRows !== [] && ! $this->finalizarCartaoModoSuperTef) {
            if ($this->canhotoPosControleTaxasAtivo() && ! $this->canhotoPosMaquininhaBandeiraInformados()) {
                $this->finalizarCartaoCanhotoConfirmado = false;
            } else {
                return true;
            }
        }

        if (! $abrirSeNecessario) {
            return false;
        }

        return $this->abrirCartaoCanhoto(superTef: false);
    }

    /**
     * SuperTEF Crédito: exige confirmação das parcelas no mesmo overlay do cartão.
     */
    protected function ensureSuperTefCreditoParcelas(bool $abrirSeNecessario = true): bool
    {
        if (! $this->finalizarTemSuperTefCreditoComValor()) {
            return true;
        }

        if ($this->pagamentoCartaoAssumeParcelaUnica(superTef: true)) {
            $this->aplicarCartaoAVistaSemEscolhaParcelas(superTef: true);

            return true;
        }

        if (
            $this->finalizarCartaoCanhotoConfirmado
            && $this->finalizarCartaoModoSuperTef
            && $this->finalizarCartaoParcelasRows !== []
        ) {
            $this->sincronizarParcelasSuperTefNoPagamento();

            return true;
        }

        if (! $abrirSeNecessario) {
            return false;
        }

        return $this->abrirCartaoCanhoto(superTef: true);
    }

    protected function abrirCartaoCanhoto(bool $superTef = false): bool
    {
        $this->finalizarCartaoModoSuperTef = $superTef;
        $this->finalizarCartaoTabelasListaAberta = false;
        $this->finalizarCartaoTabelasPredefinidas = [];
        $this->selectedFinalizarCartaoTabelaIndex = null;
        $this->finalizarCartaoTabelaId = null;
        $this->finalizarCartaoConsultaTaxasAberta = false;
        $this->finalizarCartaoConsultaTaxasRows = [];
        $this->selectedFinalizarCartaoConsultaTaxaIndex = null;
        // Não desfaz repasse já aplicado nesta finalização (evita duplicar ao reabrir).
        $this->finalizarCartaoRepasseAviso = '';
        $this->prepararCartaoCanhotoForm();
        $this->finalizarCartaoCanhotoAberta = true;
        $this->finalizarCartaoCanhotoConfirmado = false;
        $this->selectedFinalizarCartaoParcelaIndex = $this->finalizarCartaoParcelasRows !== [] ? 0 : null;
        if ($this->finalizarCartaoRepasseValorAplicado <= 0) {
            $this->finalizarCartaoRepasseBaseValor = round(max(0, (float) $this->finalizarCartaoTotalValor), 2);
        }
        $this->recalcularTaxaCartaoCanhotoPos();
        $this->dispatch("erp-pdv-focus-finalizar-cartao-canhoto");

        return false;
    }

    protected function prepararCartaoCanhotoForm(): void
    {
        $pagamento = $this->resolvePagamentoCartaoParcelamentoAtivo();
        $max = max(1, (int) ($pagamento["max_parcelas"] ?? 1));
        $prazo = max(0, (int) ($pagamento["prazo_cartao"] ?? 0));
        $intervalo = max(0, (int) ($pagamento["intervalo_parcelas"] ?? 0));
        $modo = FormaPagamento::normalizeModoPrazo($pagamento["modo_prazo"] ?? null);

        if ($prazo <= 0) {
            $prazo = $intervalo > 0 ? $intervalo : 30;
        }

        if ($intervalo <= 0) {
            $intervalo = $prazo;
        }

        $this->finalizarCartaoIntervalo = (string) $intervalo;

        // POS canhoto: flag à vista ou Financeiro max=1 → 1x sem pedir escolha (NSU permanece).
        if (! $this->finalizarCartaoModoSuperTef && PdvFinalizarPagamentosHelper::deveAssumirParcelaUnicaSemSelecao($pagamento ?? [])) {
            $this->finalizarCartaoParcelasQtd = "1";
            $this->finalizarCartaoTabelaId = null;
            $dias = PdvFinalizarPagamentosHelper::diasParcelaUnicaFinanceiro($pagamento ?? []);
            $this->finalizarCartaoIntervalo = (string) ($dias[0] ?? $intervalo);
            $this->gerarParcelasCartaoPorDias($dias);

            return;
        }

        if ($this->finalizarCartaoModoSuperTef && $modo === FormaPagamento::MODO_PRAZO_TABELA) {
            $this->refreshCartaoTabelasDaForma();
            // Não inventa 1..N: só condições cadastradas (F8).
            if ($this->finalizarCartaoParcelasRows === [] && count($this->finalizarCartaoTabelasPredefinidas) === 1) {
                $this->selectedFinalizarCartaoTabelaIndex = 0;
                $this->aplicarTabelaCartaoPredefinida();
            } elseif ($this->finalizarCartaoParcelasRows === []) {
                $this->finalizarCartaoParcelasQtd = "1";
                $this->finalizarCartaoTabelasListaAberta = $this->finalizarCartaoTabelasPredefinidas !== [];
            }

            return;
        }

        $this->finalizarCartaoParcelasQtd = (string) min(max(1, (int) $this->finalizarCartaoParcelasQtd), $max);

        if ($this->finalizarCartaoParcelasRows === []) {
            $this->gerarParcelasCartaoCanhoto();
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function resolvePagamentoCartaoParcelamentoAtivo(): ?array
    {
        if ($this->finalizarCartaoModoSuperTef) {
            foreach ($this->finalizarPagamentos as $pagamento) {
                if (
                    PdvFinalizarPagamentosHelper::isFormaSuperTefCredito($pagamento)
                    && ErpMoney::parseBr($pagamento["valor"] ?? "0") > 0
                ) {
                    return $pagamento;
                }
            }

            return null;
        }

        return $this->resolvePagamentoCartaoContasReceber();
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function resolvePagamentoCartaoContasReceber(): ?array
    {
        foreach ($this->finalizarPagamentos as $pagamento) {
            if (
                PdvFinalizarPagamentosHelper::precisaCanhotoPosManual($pagamento)
                && ErpMoney::parseBr($pagamento["valor"] ?? "0") > 0
            ) {
                return $pagamento;
            }
        }

        return null;
    }

    public function gerarParcelasCartaoCanhoto(): void
    {
        $this->montarParcelasCartaoCanhoto(true);
    }

    /**
     * Gera as parcelas da qtd/intervalo atuais.
     * F2 reposiciona o foco; a digitação da qtd no PDV não (senão o cursor sai do campo).
     */
    protected function montarParcelasCartaoCanhoto(bool $focar): void
    {
        $jaGerando = $this->finalizarCartaoGerandoParcelas;
        $this->finalizarCartaoGerandoParcelas = true;

        try {
            $this->montarParcelasCartaoCanhotoAgora($focar);
        } finally {
            $this->finalizarCartaoGerandoParcelas = $jaGerando;
        }
    }

    protected function montarParcelasCartaoCanhotoAgora(bool $focar): void
    {
        $pagamento = $this->resolvePagamentoCartaoParcelamentoAtivo();
        $modo = FormaPagamento::normalizeModoPrazo($pagamento["modo_prazo"] ?? null);

        if ($this->finalizarCartaoModoSuperTef && $modo === FormaPagamento::MODO_PRAZO_TABELA) {
            $this->notifyPdvError(
                "Selecione uma tabela de prazo.",
                "No modo Tabela de Prazo use F8 | Tabelas (condições cadastradas na forma).",
            );

            return;
        }

        if (PdvFinalizarPagamentosHelper::deveAssumirParcelaUnicaSemSelecao($pagamento ?? [])) {
            $this->finalizarCartaoParcelasQtd = "1";
        }

        $max = max(1, (int) ($pagamento["max_parcelas"] ?? 12));
        if ($this->finalizarCartaoModoSuperTef && method_exists($this, "finalizarSuperTefMaxParcelasUi")) {
            $max = min($max, max(1, (int) $this->finalizarSuperTefMaxParcelasUi()));
        }

        $qtd = max(1, min($max, (int) preg_replace("/\D/", "", $this->finalizarCartaoParcelasQtd) ?: 1));
        $intervalo = max(0, (int) preg_replace("/\D/", "", $this->finalizarCartaoIntervalo) ?: 30);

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
        if ($focar) {
            $this->dispatch("erp-pdv-focus-finalizar-cartao-canhoto");
        }
    }

    /**
     * @param  list<int>  $dias
     */
    protected function gerarParcelasCartaoPorDias(array $dias): void
    {
        $total = round($this->finalizarCartaoTotalValor, 2);

        if ($total <= 0 || $dias === []) {
            $this->finalizarCartaoParcelasRows = [];
            $this->recalcularTaxaCartaoCanhotoPos();

            return;
        }

        $n = count($dias);
        $base = floor($total / $n * 100) / 100;
        $hoje = Carbon::today();
        $rows = [];

        foreach (array_values($dias) as $i => $dia) {
            $valor = $i === $n - 1
                ? round($total - $base * ($n - 1), 2)
                : $base;

            $diaInt = max(0, (int) $dia);
            $venc = $hoje->copy()->addDays($diaInt);

            $rows[] = [
                "documento" => ($i + 1)."/".$n,
                "vencimento" => $venc->format("d/m/Y"),
                "valor" => ErpMoney::formatBr($valor),
                "dias" => $diaInt,
            ];
        }

        $this->finalizarCartaoParcelasRows = $rows;
        $this->finalizarCartaoParcelasQtd = (string) $n;
        $this->recalcularTaxaCartaoCanhotoPos();
    }

    public function abrirTabelasCartaoPredefinidas(): void
    {
        if (! $this->finalizarCartaoModoSuperTef) {
            return;
        }

        $this->refreshCartaoTabelasDaForma();

        if ($this->finalizarCartaoTabelasPredefinidas === []) {
            $this->notifyPdvError(
                "Nenhuma tabela de prazo nesta forma.",
                "Cadastre condições em Formas de Pagamento (Tabela de Prazo).",
            );

            return;
        }

        $this->finalizarCartaoTabelasListaAberta = true;
        $this->selectedFinalizarCartaoTabelaIndex = 0;
        $this->dispatch("erp-pdv-focus-finalizar-cartao-tabelas");
    }

    public function fecharTabelasCartaoPredefinidas(): void
    {
        $this->finalizarCartaoTabelasListaAberta = false;
        $this->selectedFinalizarCartaoTabelaIndex = null;
        $this->dispatch("erp-pdv-focus-finalizar-cartao-canhoto");
    }

    protected function refreshCartaoTabelasDaForma(): void
    {
        $pagamento = $this->resolvePagamentoCartaoParcelamentoAtivo();
        $tabelas = $pagamento["tabelas_prazo"] ?? [];
        $maxTec = 18;
        if ($this->finalizarCartaoModoSuperTef && method_exists($this, "finalizarSuperTefMaxParcelasUi")) {
            $maxTec = max(1, (int) $this->finalizarSuperTefMaxParcelasUi());
        }

        $out = [];
        if (is_array($tabelas)) {
            foreach ($tabelas as $tab) {
                if (! is_array($tab)) {
                    continue;
                }
                $dias = PdvFinalizarPagamentosHelper::diasDeString((string) ($tab["dias"] ?? ""));
                $qtd = count($dias);
                if ($qtd < 1 || $qtd > $maxTec) {
                    continue;
                }
                $id = (int) ($tab["id"] ?? 0);
                $out[] = [
                    "tabela_prazo_id" => $id,
                    "dias" => implode(",", $dias),
                    "label" => implode("/", $dias).($qtd === 1 ? " (à vista)" : " (".$qtd."x)"),
                ];
            }
        }

        $this->finalizarCartaoTabelasPredefinidas = $out;
    }

    public function selectFinalizarCartaoTabelaPredefinida(int $index): void
    {
        if (isset($this->finalizarCartaoTabelasPredefinidas[$index])) {
            $this->selectedFinalizarCartaoTabelaIndex = $index;
        }
    }

    public function aplicarTabelaCartaoPredefinida(): void
    {
        $index = $this->selectedFinalizarCartaoTabelaIndex;
        if ($index === null || ! isset($this->finalizarCartaoTabelasPredefinidas[$index])) {
            $this->notifyPdvError("Selecione uma tabela de prazos.");

            return;
        }

        $row = $this->finalizarCartaoTabelasPredefinidas[$index];
        $dias = PdvFinalizarPagamentosHelper::diasDeString((string) $row["dias"]);
        if ($dias === []) {
            $this->notifyPdvError("Tabela de prazos inválida.");

            return;
        }

        $this->finalizarCartaoTabelaId = (int) ($row["tabela_prazo_id"] ?? 0) ?: null;
        $this->finalizarCartaoCanhotoConfirmado = false;
        $this->gerarParcelasCartaoPorDias($dias);
        $this->finalizarCartaoIntervalo = (string) $this->estimarIntervaloCartao($dias);
        $this->selectedFinalizarCartaoParcelaIndex = 0;
        $this->finalizarCartaoTabelasListaAberta = false;
        $this->selectedFinalizarCartaoTabelaIndex = null;
        $this->dispatch("erp-pdv-focus-finalizar-cartao-canhoto");
    }

    /**
     * @param  list<int>  $dias
     */
    protected function estimarIntervaloCartao(array $dias): int
    {
        if (count($dias) < 2) {
            return max(0, (int) ($dias[0] ?? 0));
        }

        return max(0, (int) $dias[1] - (int) $dias[0]);
    }

    public function selectFinalizarCartaoParcelaRow(int $index): void
    {
        if (isset($this->finalizarCartaoParcelasRows[$index])) {
            $this->selectedFinalizarCartaoParcelaIndex = $index;
        }
    }

    public function cancelFinalizarCartaoCanhoto(): void
    {
        if (! $this->finalizarCartaoCanhotoAberta) {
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
        $this->dispatch("erp-pdv-focus-finalizar-pagamento", index: $this->selectedPagamentoIndex ?? 0);
    }

    public function abrirConsultaTaxasCartaoCanhoto(): void
    {
        if ($this->finalizarCartaoModoSuperTef || ! $this->finalizarCartaoConsultarTaxasDisponivel) {
            return;
        }

        $pagamento = $this->resolvePagamentoCartaoContasReceber();
        if ($pagamento === null) {
            return;
        }

        $service = app(CartaoTaxaCalculoService::class);
        $maxParcelas = (int) ($pagamento["max_parcelas"] ?? 0);
        $pdv = method_exists($this, "pdvConfig");
        $valorConsulta = $pdv
            ? $this->resolverBaseOriginalRepasseCartao()
            : (float) $this->finalizarCartaoTotalValor;
        $rows = $service->listarTaxasCadastradasParaPos(
            (int) ($pagamento["forma_pagamento_id"] ?? 0) ?: null,
            $this->finalizarCartaoMaquininha,
            $this->finalizarCartaoBandeira,
            $valorConsulta,
            $maxParcelas > 0 ? $maxParcelas : null,
        );

        if ($rows === []) {
            $this->finalizarCartaoConsultarTaxasDisponivel = false;
            $this->notifyPdvError(
                "Nenhuma taxa cadastrada para esta combinação.",
                "Cadastre taxas em Formas de Pagamento para a maquininha e bandeira selecionadas.",
            );

            return;
        }

        if ($pdv) {
            $rows = $service->recalcularConsultaTaxasSobreOriginal(
                $rows,
                $this->resolverBaseOriginalRepasseCartao(),
                $this->finalizarCartaoRepasseMarcado,
            );
        }

        $this->finalizarCartaoConsultaTaxasRows = $rows;
        $this->selectedFinalizarCartaoConsultaTaxaIndex = 0;
        $this->finalizarCartaoConsultaTaxasAberta = true;
    }

    public function fecharConsultaTaxasCartaoCanhoto(): void
    {
        $this->finalizarCartaoConsultaTaxasAberta = false;
        $this->selectedFinalizarCartaoConsultaTaxaIndex = null;
    }

    public function selectFinalizarCartaoConsultaTaxaRow(int $index): void
    {
        if (isset($this->finalizarCartaoConsultaTaxasRows[$index])) {
            $this->selectedFinalizarCartaoConsultaTaxaIndex = $index;
        }
    }

    public function moveFinalizarCartaoConsultaTaxaSelection(int $delta): void
    {
        if (! $this->finalizarCartaoConsultaTaxasAberta || $this->finalizarCartaoConsultaTaxasRows === []) {
            return;
        }

        $count = count($this->finalizarCartaoConsultaTaxasRows);
        $atual = $this->selectedFinalizarCartaoConsultaTaxaIndex ?? 0;
        $novo = max(0, min($count - 1, $atual + $delta));
        $this->selectedFinalizarCartaoConsultaTaxaIndex = $novo;
    }

    public function aplicarConsultaTaxaCartaoCanhoto(): void
    {
        $index = $this->selectedFinalizarCartaoConsultaTaxaIndex;
        if ($index === null || ! isset($this->finalizarCartaoConsultaTaxasRows[$index])) {
            $this->notifyPdvError("Selecione uma parcela com taxa cadastrada.");

            return;
        }

        $row = $this->finalizarCartaoConsultaTaxasRows[$index];
        $this->finalizarCartaoParcelasQtd = (string) max(1, (int) ($row["qtd"] ?? 1));
        $this->fecharConsultaTaxasCartaoCanhoto();
        $this->gerarParcelasCartaoCanhoto();
    }

    protected function resetConsultaTaxasCartaoCanhoto(): void
    {
        $this->finalizarCartaoConsultarTaxasDisponivel = false;
        $this->finalizarCartaoConsultaTaxasAberta = false;
        $this->finalizarCartaoConsultaTaxasRows = [];
        $this->selectedFinalizarCartaoConsultaTaxaIndex = null;
    }

    /**
     * A grade aberta acompanha o checkbox sem nova consulta ao banco.
     * Cada parcela parte do valor original, não do total já com taxa.
     */
    protected function atualizarConsultaTaxasSeAberta(): void
    {
        if (! method_exists($this, "pdvConfig")) {
            return;
        }

        if (! $this->finalizarCartaoConsultaTaxasAberta || $this->finalizarCartaoConsultaTaxasRows === []) {
            return;
        }

        $this->finalizarCartaoConsultaTaxasRows = app(CartaoTaxaCalculoService::class)
            ->recalcularConsultaTaxasSobreOriginal(
                $this->finalizarCartaoConsultaTaxasRows,
                $this->resolverBaseOriginalRepasseCartao(),
                $this->finalizarCartaoRepasseMarcado,
            );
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

        $service = app(CartaoTaxaCalculoService::class);
        if (! $service->formaTemControleAtivo($pagamento)) {
            return;
        }

        if (! $this->canhotoPosMaquininhaBandeiraInformados()) {
            return;
        }

        $maxParcelas = (int) ($pagamento["max_parcelas"] ?? 0);
        $this->finalizarCartaoConsultarTaxasDisponivel = $service->comboPossuiTaxasCadastradas(
            (int) ($pagamento["forma_pagamento_id"] ?? 0) ?: null,
            $this->finalizarCartaoMaquininha,
            $this->finalizarCartaoBandeira,
            $maxParcelas > 0 ? $maxParcelas : null,
        );
    }

    public function concluirCartaoCanhoto(): void
    {
        if ($this->finalizarCartaoParcelasRows === []) {
            $this->notifyPdvError(
                $this->finalizarCartaoModoSuperTef
                    ? "Confirme as parcelas do SuperTEF Crédito."
                    : "Gere as parcelas do cartão.",
                $this->finalizarCartaoModoPrazo === FormaPagamento::MODO_PRAZO_TABELA
                    ? "Use F8 | Tabelas e Enter | Usar tabela."
                    : "Informe Qtd. Parcelas + Intervalo e use F2 | Gerar.",
            );

            return;
        }

        if ($this->finalizarCartaoModoSuperTef) {
            $this->finalizarCartaoCanhotoConfirmado = true;
            $this->finalizarCartaoCanhotoAberta = false;
            $this->finalizarCartaoTabelasListaAberta = false;
            $this->sincronizarParcelasSuperTefNoPagamento();
            $this->dispatch("erp-pdv-focus-finalizar-ok");

            return;
        }

        $this->finalizarCartaoNsu = mb_strtoupper(trim($this->finalizarCartaoNsu), "UTF-8");
        $this->finalizarCartaoAutorizacao = mb_strtoupper(trim($this->finalizarCartaoAutorizacao), "UTF-8");
        $this->finalizarCartaoMaquininha = mb_strtoupper(trim($this->finalizarCartaoMaquininha), "UTF-8");
        $this->finalizarCartaoBandeira = mb_strtoupper(trim($this->finalizarCartaoBandeira), "UTF-8");

        if ($this->canhotoPosControleTaxasAtivo() && ! $this->canhotoPosMaquininhaBandeiraInformados()) {
            $this->notifyPdvError(
                "Selecione maquininha e bandeira.",
                "Com o controle de taxas habilitado, esses campos são obrigatórios no canhoto POS.",
            );
            $this->dispatch("erp-pdv-focus-finalizar-cartao-canhoto");

            return;
        }

        $this->recalcularTaxaCartaoCanhotoPos();
        if ($this->finalizarCartaoRepasseMarcado) {
            $this->aplicarRepasseCartaoCanhoto();
        }

        $this->finalizarCartaoCanhotoConfirmado = true;
        $this->finalizarCartaoCanhotoAberta = false;
        $this->dispatch("erp-pdv-focus-finalizar-ok");
    }

    protected function pagamentoCartaoAssumeParcelaUnica(bool $superTef): bool
    {
        $prev = $this->finalizarCartaoModoSuperTef;
        $this->finalizarCartaoModoSuperTef = $superTef;
        $pagamento = $this->resolvePagamentoCartaoParcelamentoAtivo();
        $this->finalizarCartaoModoSuperTef = $prev;

        return $pagamento !== null
            && PdvFinalizarPagamentosHelper::deveAssumirParcelaUnicaSemSelecao($pagamento);
    }

    protected function aplicarCartaoAVistaSemEscolhaParcelas(bool $superTef): void
    {
        $this->finalizarCartaoModoSuperTef = $superTef;
        $this->finalizarCartaoTabelasListaAberta = false;
        $this->finalizarCartaoTabelaId = null;
        $this->finalizarCartaoParcelasQtd = "1";

        $pagamento = $this->resolvePagamentoCartaoParcelamentoAtivo() ?? [];
        $dias = PdvFinalizarPagamentosHelper::diasParcelaUnicaFinanceiro($pagamento);
        $this->finalizarCartaoIntervalo = (string) ($dias[0] ?? 30);
        $this->gerarParcelasCartaoPorDias($dias);
        $this->finalizarCartaoCanhotoConfirmado = true;
        $this->finalizarCartaoCanhotoAberta = false;

        if ($superTef) {
            $this->sincronizarParcelasSuperTefNoPagamento();
        }
    }

    protected function sincronizarParcelasSuperTefNoPagamento(): void
    {
        $qtd = max(1, count($this->finalizarCartaoParcelasRows));
        $tabId = (int) ($this->finalizarCartaoTabelaId ?? 0);
        $key = $tabId > 0 ? "tab:".$tabId : "fin:".$qtd;

        foreach ($this->finalizarPagamentos as $i => $pagamento) {
            if (! PdvFinalizarPagamentosHelper::isFormaSuperTefCredito($pagamento)) {
                continue;
            }
            if (ErpMoney::parseBr($pagamento["valor"] ?? "0") <= 0) {
                continue;
            }
            $this->finalizarPagamentos[$i]["supertef_parcelas"] = (string) $qtd;
            $this->finalizarPagamentos[$i]["supertef_condicao"] = $key;
            break;
        }
    }

    /**
     * @return list<int>|null
     */
    protected function finalizarCartaoDiasList(): ?array
    {
        // SuperTEF: preview de parcelas não vira CR.
        if ($this->finalizarCartaoModoSuperTef || ! $this->finalizarTemCartaoContasReceberComValor() || ! $this->finalizarCartaoCanhotoConfirmado) {
            return null;
        }

        $dias = collect($this->finalizarCartaoParcelasRows)
            ->map(fn (array $row): int => (int) ($row["dias"] ?? 0))
            ->filter(fn (int $d): bool => $d >= 0)
            ->values()
            ->all();

        return $dias !== [] ? $dias : null;
    }

    /**
     * @return array{
     *     nsu: string,
     *     autorizacao: string,
     *     maquininha: string,
     *     bandeira: string,
     *     dias: list<int>,
     *     taxa?: array{
     *         cadastrada: bool,
     *         taxa_percentual: float|null,
     *         valor_taxa: float|null,
     *         valor_liquido: float|null,
     *         origem: string
     *     }
     * }|null
     */
    protected function finalizarCartaoCanhotoPayload(): ?array
    {
        $dias = $this->finalizarCartaoDiasList();

        if ($dias === null) {
            return null;
        }

        $this->recalcularTaxaCartaoCanhotoPos();

        $payload = [
            "nsu" => trim($this->finalizarCartaoNsu),
            "autorizacao" => trim($this->finalizarCartaoAutorizacao),
            "maquininha" => trim($this->finalizarCartaoMaquininha),
            "bandeira" => trim($this->finalizarCartaoBandeira),
            "dias" => $dias,
        ];

        if (is_array($this->finalizarCartaoTaxaPreview) && ($this->finalizarCartaoTaxaPreview["habilitado"] ?? false)) {
            $cadastrada = (bool) ($this->finalizarCartaoTaxaPreview["cadastrada"] ?? false);
            $repassada = $cadastrada
                && $this->finalizarCartaoRepasseMarcado
                && $this->finalizarCartaoRepasseValorAplicado > 0;
            $payload["taxa"] = [
                "cadastrada" => $cadastrada,
                "taxa_percentual" => $cadastrada ? (float) ($this->finalizarCartaoTaxaPreview["taxa_percentual"] ?? 0) : null,
                "valor_taxa" => $cadastrada ? (float) ($this->finalizarCartaoTaxaPreview["valor_taxa"] ?? 0) : null,
                "valor_liquido" => $cadastrada ? (float) ($this->finalizarCartaoTaxaPreview["valor_liquido"] ?? 0) : null,
                "origem" => (string) ($this->finalizarCartaoTaxaPreview["origem"] ?? CartaoTaxaCalculoService::ORIGEM_NAO_CADASTRADA),
                "repassada" => $repassada,
                "repasse_valor" => $repassada ? round($this->finalizarCartaoRepasseValorAplicado, 2) : null,
            ];
        }

        return $payload;
    }

    /**
     * Recalcula preview no canhoto POS. SuperTEF não entra nesta etapa.
     */
    protected function recalcularTaxaCartaoCanhotoPos(): void
    {
        if ($this->finalizarCartaoModoSuperTef) {
            $this->finalizarCartaoTaxaPreview = null;
            $this->finalizarCartaoConsultarTaxasDisponivel = false;
            $this->finalizarCartaoRepasseDisponivel = false;
            $this->finalizarCartaoRepasseAviso = '';

            return;
        }

        $pagamento = $this->resolvePagamentoCartaoContasReceber();
        if ($pagamento === null) {
            $this->finalizarCartaoTaxaPreview = null;
            $this->finalizarCartaoConsultarTaxasDisponivel = false;
            $this->finalizarCartaoRepasseDisponivel = false;
            $this->finalizarCartaoRepasseAviso = '';

            return;
        }

        $service = app(CartaoTaxaCalculoService::class);
        if (! $service->formaTemControleAtivo($pagamento)) {
            $this->finalizarCartaoTaxaPreview = null;
            $this->finalizarCartaoConsultarTaxasDisponivel = false;
            $this->finalizarCartaoRepasseDisponivel = false;
            $this->finalizarCartaoRepasseAviso = '';

            return;
        }

        $qtd = count($this->finalizarCartaoParcelasRows);
        if ($qtd <= 0) {
            $qtd = max(1, (int) preg_replace("/\D/", "", $this->finalizarCartaoParcelasQtd) ?: 1);
        }

        $valorBasePreview = $this->finalizarCartaoRepasseValorAplicado > 0
            ? $this->finalizarCartaoRepasseBaseValor
            : (float) $this->finalizarCartaoTotalValor;

        $this->finalizarCartaoTaxaPreview = $service->calcularParaPos(
            (int) ($pagamento["forma_pagamento_id"] ?? 0) ?: null,
            $this->finalizarCartaoMaquininha,
            $this->finalizarCartaoBandeira,
            $qtd,
            $valorBasePreview,
        );

        if (
            $this->finalizarCartaoRepasseValorAplicado > 0
            && is_array($this->finalizarCartaoTaxaPreview)
            && (bool) ($this->finalizarCartaoTaxaPreview['cadastrada'] ?? false)
        ) {
            $pct = (float) ($this->finalizarCartaoTaxaPreview['taxa_percentual'] ?? 0);
            $repasse = $service->calcularRepasseIntegral($this->finalizarCartaoRepasseBaseValor, $pct);
            if ($repasse !== null) {
                $this->finalizarCartaoTaxaPreview['valor_taxa'] = $repasse['valor_taxa'];
                $this->finalizarCartaoTaxaPreview['valor_liquido'] = $repasse['valor_liquido'];
            }
        }

        $this->atualizarConsultarTaxasDisponivel();
        if (! $this->finalizarCartaoRepasseEmSync) {
            $this->sincronizarRepasseCartaoCanhotoPos();
        }
    }

    protected function sincronizarRepasseCartaoCanhotoPos(): void
    {
        $this->finalizarCartaoRepasseEmSync = true;

        try {
            $pagamento = $this->resolvePagamentoCartaoContasReceber();
            $service = app(CartaoTaxaCalculoService::class);
            $modo = $pagamento !== null
                ? $service->formaModoRepasse($pagamento)
                : FormaPagamento::REPASSE_TAXA_NAO;
            $this->finalizarCartaoRepasseModo = $modo;

            $this->finalizarCartaoRepasseAviso = '';
            $this->finalizarCartaoRepasseDisponivel = false;

            if ($modo === FormaPagamento::REPASSE_TAXA_NAO || $pagamento === null) {
                if ($this->finalizarCartaoRepasseMarcado || $this->finalizarCartaoRepasseValorAplicado > 0) {
                    $this->desfazerRepasseCartaoCanhoto();
                    $this->finalizarCartaoRepasseMarcado = false;
                }

                return;
            }

            if ($this->contarCartoesPosComValor() > 1) {
                $this->finalizarCartaoRepasseAviso = 'Repasse indisponível com mais de um cartão nesta venda. A venda pode seguir sem repasse.';
                if ($this->finalizarCartaoRepasseMarcado || $this->finalizarCartaoRepasseValorAplicado > 0) {
                    $this->desfazerRepasseCartaoCanhoto();
                    $this->finalizarCartaoRepasseMarcado = false;
                }

                return;
            }

            $pct = 0.0;
            $taxaOk = is_array($this->finalizarCartaoTaxaPreview)
                && (bool) ($this->finalizarCartaoTaxaPreview['cadastrada'] ?? false)
                && (bool) ($this->finalizarCartaoTaxaPreview['especifica'] ?? false);
            if ($taxaOk) {
                $pct = (float) ($this->finalizarCartaoTaxaPreview['taxa_percentual'] ?? 0);
            }

            if (! $taxaOk || $pct <= 0) {
                if ($this->finalizarCartaoRepasseMarcado || $this->finalizarCartaoRepasseValorAplicado > 0) {
                    $this->desfazerRepasseCartaoCanhoto();
                    $this->finalizarCartaoRepasseMarcado = false;
                }

                return;
            }

            $impedimento = $this->motivoImpedimentoRepasseCartao($pct);
            if ($impedimento !== null) {
                $this->finalizarCartaoRepasseAviso = $impedimento;
                if ($this->finalizarCartaoRepasseMarcado || $this->finalizarCartaoRepasseValorAplicado > 0) {
                    $this->desfazerRepasseCartaoCanhoto();
                    $this->finalizarCartaoRepasseMarcado = false;
                }

                return;
            }

            $this->finalizarCartaoRepasseDisponivel = true;

            if ($modo === FormaPagamento::REPASSE_TAXA_AUTOMATICO && ! $this->finalizarCartaoRepasseMarcado) {
                $this->finalizarCartaoRepasseMarcado = true;
                $this->aplicarRepasseCartaoCanhoto();

                return;
            }

            if ($this->finalizarCartaoRepasseMarcado) {
                $this->aplicarRepasseCartaoCanhoto();
            }
        } finally {
            $this->finalizarCartaoRepasseEmSync = false;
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

    protected function aplicarRepasseCartaoCanhoto(): bool
    {
        if ($this->finalizarCartaoModoSuperTef) {
            return false;
        }

        $pagamento = $this->resolvePagamentoCartaoContasReceber();
        if ($pagamento === null) {
            return false;
        }

        if ($this->contarCartoesPosComValor() > 1) {
            $this->finalizarCartaoRepasseAviso = 'Repasse indisponível com mais de um cartão nesta venda. A venda pode seguir sem repasse.';

            return false;
        }

        if (! is_array($this->finalizarCartaoTaxaPreview) || ! (bool) ($this->finalizarCartaoTaxaPreview['cadastrada'] ?? false)) {
            return false;
        }

        $pct = (float) ($this->finalizarCartaoTaxaPreview['taxa_percentual'] ?? 0);
        if ($pct <= 0) {
            return false;
        }

        $impedimento = $this->motivoImpedimentoRepasseCartao($pct);
        if ($impedimento !== null) {
            $this->finalizarCartaoRepasseAviso = $impedimento;

            return false;
        }

        $base = $this->resolverBaseOriginalRepasseCartao();
        $calc = app(CartaoTaxaCalculoService::class)->calcularRepasseIntegral($base, $pct);
        if ($calc === null) {
            return false;
        }

        $delta = (float) $calc['valor_taxa'];
        $cobrado = (float) $calc['valor_cobrado'];

        // Idempotente: remove Δ anterior e aplica o novo a partir da base original.
        // EmSync: o updated da finalizadora não pode interpretar o gross-up como troca de forma.
        $wasSyncing = $this->finalizarCartaoRepasseEmSync;
        $this->finalizarCartaoRepasseEmSync = true;
        try {
            $this->gravarAcrescimoFormSemDeltaRepasse(round(
                ErpMoney::parseBr($this->finalizarForm['acrescimo_venda'] ?? '0') - $this->finalizarCartaoRepasseValorAplicado + $delta,
                2,
            ));

            $this->finalizarCartaoRepasseBaseValor = $base;
            $this->finalizarCartaoRepasseValorAplicado = $delta;
            $this->atualizarValorPagamentoCartaoCanhoto($cobrado);
            $this->aplicarPreviewRepasseNoTaxa($base, $delta, $pct);
            $this->regenerarParcelasAposRepasseCartao();

            $this->finalizarCartaoRepasseAviso = '';
            $this->finalizarCartaoRepasseDisponivel = true;
            $this->finalizarCartaoRepasseMarcado = true;
        } finally {
            $this->finalizarCartaoRepasseEmSync = $wasSyncing;
        }

        $this->sincronizarDomRepasseCartao($cobrado);

        return true;
    }

    protected function desfazerRepasseCartaoCanhoto(): void
    {
        $base = $this->resolverBaseOriginalRepasseCartao();
        $tinhaRepasse = $this->finalizarCartaoRepasseValorAplicado > 0
            || abs((float) $this->finalizarCartaoTotalValor - $base) > 0.004;

        if (! $tinhaRepasse && $this->finalizarCartaoRepasseValorAplicado <= 0) {
            $this->finalizarCartaoRepasseValorAplicado = 0.0;

            return;
        }

        $deltaRemover = $this->finalizarCartaoRepasseValorAplicado;
        $wasSyncing = $this->finalizarCartaoRepasseEmSync;
        $this->finalizarCartaoRepasseEmSync = true;
        try {
            $this->gravarAcrescimoFormSemDeltaRepasse(round(
                ErpMoney::parseBr($this->finalizarForm['acrescimo_venda'] ?? '0') - $deltaRemover,
                2,
            ));

            // Mantém base original enquanto o canhoto estiver aberto (permite remarcar sem acumular).
            $this->finalizarCartaoRepasseBaseValor = $base;
            $this->atualizarValorPagamentoCartaoCanhoto($base);
            $this->finalizarCartaoRepasseValorAplicado = 0.0;
            $this->regenerarParcelasAposRepasseCartao();
            $this->recalcularTaxaCartaoCanhotoPos();
        } finally {
            $this->finalizarCartaoRepasseEmSync = $wasSyncing;
        }

        $this->sincronizarDomRepasseCartao($base);
    }

    /**
     * Valor original do cartão (L), nunca o valor já com repasse.
     */
    protected function resolverBaseOriginalRepasseCartao(): float
    {
        if ($this->finalizarCartaoRepasseBaseValor > 0) {
            return round($this->finalizarCartaoRepasseBaseValor, 2);
        }

        $atual = round(max(0, (float) $this->finalizarCartaoTotalValor), 2);
        if ($this->finalizarCartaoRepasseValorAplicado > 0) {
            return round(max(0, $atual - $this->finalizarCartaoRepasseValorAplicado), 2);
        }

        return $atual;
    }

    protected function gravarAcrescimoFormSemDeltaRepasse(float $acrescimo): void
    {
        $base = method_exists($this, 'finalizarSubtotalValor')
            ? (float) $this->finalizarSubtotalValor()
            : 0.0;
        $valor = max(0, round($acrescimo, 2));
        $pct = $base > 0 ? round(($valor / $base) * 100, 2) : 0.0;

        $form = $this->finalizarForm;
        $form['acrescimo_venda'] = ErpMoney::formatBr($valor);
        $form['acrescimo_venda_pct'] = ErpMoney::formatBr($pct);
        $this->finalizarForm = $form;
    }

    /**
     * PDV: pinta acréscimo (wire:ignore) e, se informado, só a linha do cartão.
     * Não rebalanceia as outras finalizadoras (misto, parcial, troco, digitação).
     */
    protected function sincronizarDomRepasseCartao(?float $valorPagamento): void
    {
        if (! method_exists($this, 'pdvConfig')) {
            return;
        }

        $valorJs = json_encode((string) ($this->finalizarForm['acrescimo_venda'] ?? '0,00'), JSON_UNESCAPED_UNICODE);
        $pctJs = json_encode((string) ($this->finalizarForm['acrescimo_venda_pct'] ?? '0,00'), JSON_UNESCAPED_UNICODE);
        $idxJs = 'null';
        $payJs = 'null';

        if ($valorPagamento !== null) {
            $idx = $this->indiceCartaoCanhotoRepasse();
            if ($idx !== null) {
                $idxJs = (string) $idx;
                $payJs = json_encode(ErpMoney::formatBr($valorPagamento), JSON_UNESCAPED_UNICODE);
            }
        }

        $this->js(
            'window.erpPdvSyncFinAcrescimo && window.erpPdvSyncFinAcrescimo('
            .$valorJs.', '.$pctJs.', '.$idxJs.', '.$payJs.');'
        );
    }

    /**
     * Valor do cartão deixou de ser o gross-up: tira só o Δ da taxa.
     * Acréscimo manual, as outras formas e o valor que o operador digitou permanecem.
     */
    protected function reconciliarRepasseCartaoSeFinalizadoraMudou(): void
    {
        if ($this->finalizarCartaoRepasseEmSync) {
            return;
        }

        $delta = round((float) $this->finalizarCartaoRepasseValorAplicado, 2);
        if ($delta <= 0.004) {
            return;
        }

        $cobrado = round((float) $this->finalizarCartaoRepasseBaseValor + $delta, 2);
        $idx = $this->indiceCartaoCanhotoRepasse();
        $atual = $idx === null
            ? 0.0
            : ErpMoney::parseBr($this->finalizarPagamentos[$idx]['valor'] ?? '0');

        if ($idx !== null && abs($atual - $cobrado) <= 0.009) {
            return;
        }

        $wasSyncing = $this->finalizarCartaoRepasseEmSync;
        $this->finalizarCartaoRepasseEmSync = true;
        try {
            $this->gravarAcrescimoFormSemDeltaRepasse(round(
                ErpMoney::parseBr($this->finalizarForm['acrescimo_venda'] ?? '0') - $delta,
                2,
            ));
            $this->finalizarCartaoRepasseMarcado = false;
            $this->finalizarCartaoRepasseDisponivel = false;
            $this->finalizarCartaoRepasseValorAplicado = 0.0;
            $this->finalizarCartaoRepasseBaseValor = 0.0;
            $this->finalizarCartaoCanhotoConfirmado = false;
            $this->finalizarCartaoParcelasRows = [];
        } finally {
            $this->finalizarCartaoRepasseEmSync = $wasSyncing;
        }

        $this->sincronizarDomRepasseCartao(null);
    }

    protected function indiceCartaoCanhotoRepasse(): ?int
    {
        foreach ($this->finalizarPagamentos as $i => $pagamento) {
            if (! PdvFinalizarPagamentosHelper::precisaCanhotoPosManual($pagamento)) {
                continue;
            }
            if (ErpMoney::parseBr($pagamento['valor'] ?? '0') <= 0 && $this->finalizarCartaoRepasseValorAplicado <= 0) {
                if ($this->finalizarCartaoRepasseBaseValor <= 0) {
                    continue;
                }
            }

            return (int) $i;
        }

        return null;
    }

    protected function aplicarPreviewRepasseNoTaxa(float $base, float $delta, float $pct): void
    {
        if (! is_array($this->finalizarCartaoTaxaPreview)) {
            return;
        }

        $preview = $this->finalizarCartaoTaxaPreview;
        $preview['valor_taxa'] = $delta;
        $preview['valor_liquido'] = $base;
        $preview['taxa_percentual'] = $pct;
        $this->finalizarCartaoTaxaPreview = $preview;
    }

    protected function regenerarParcelasAposRepasseCartao(): void
    {
        $wasSyncing = $this->finalizarCartaoRepasseEmSync;
        $this->finalizarCartaoRepasseEmSync = true;
        try {
            $this->gerarParcelasCartaoCanhoto();
        } finally {
            $this->finalizarCartaoRepasseEmSync = $wasSyncing;
        }
    }

    protected function resetRepasseCartaoCanhotoEstado(bool $desfazerAcrescimo): void
    {
        if ($desfazerAcrescimo) {
            $this->desfazerRepasseCartaoCanhoto();
        }

        $this->finalizarCartaoRepasseMarcado = false;
        $this->finalizarCartaoRepasseDisponivel = false;
        $this->finalizarCartaoRepasseModo = FormaPagamento::REPASSE_TAXA_NAO;
        $this->finalizarCartaoRepasseAviso = '';
        $this->finalizarCartaoRepasseValorAplicado = 0.0;
        $this->finalizarCartaoRepasseBaseValor = 0.0;
        $this->finalizarCartaoRepasseEmSync = false;
    }

    protected function atualizarValorPagamentoCartaoCanhoto(float $valor): void
    {
        $valorBr = ErpMoney::formatBr(round(max(0, $valor), 2));
        $pagamentos = $this->finalizarPagamentos;
        $atualizado = false;

        foreach ($pagamentos as $i => $pagamento) {
            if (! PdvFinalizarPagamentosHelper::precisaCanhotoPosManual($pagamento)) {
                continue;
            }
            if (ErpMoney::parseBr($pagamento['valor'] ?? '0') <= 0 && $this->finalizarCartaoRepasseValorAplicado <= 0) {
                // Ainda permite atualizar o cartão ativo após desfazer (valor pode já ter sido zerado em edge-case).
                if ($this->finalizarCartaoRepasseBaseValor <= 0) {
                    continue;
                }
            }

            $pagamentos[$i]['valor'] = $valorBr;
            $atualizado = true;
            break;
        }

        if ($atualizado) {
            $this->finalizarPagamentos = $pagamentos;
        }
    }

    protected function contarCartoesPosComValor(): int
    {
        $n = 0;
        foreach ($this->finalizarPagamentos as $pagamento) {
            if (! PdvFinalizarPagamentosHelper::precisaCanhotoPosManual($pagamento)) {
                continue;
            }
            if (ErpMoney::parseBr($pagamento['valor'] ?? '0') > 0) {
                $n++;
            }
        }

        return $n;
    }

    public function getFinalizarCartaoTaxaCadastradaProperty(): bool
    {
        return is_array($this->finalizarCartaoTaxaPreview)
            && (bool) ($this->finalizarCartaoTaxaPreview["cadastrada"] ?? false);
    }

    public function getFinalizarCartaoTaxaPercentualLabelProperty(): string
    {
        if (! $this->finalizarCartaoTaxaCadastrada) {
            return "";
        }

        $pct = (float) ($this->finalizarCartaoTaxaPreview["taxa_percentual"] ?? 0);
        $texto = number_format($pct, 4, ",", "");
        [$i, $d] = array_pad(explode(",", $texto, 2), 2, "00");
        $d = rtrim($d, "0");
        if (strlen($d) < 2) {
            $d = str_pad($d, 2, "0");
        }

        return $i.",".$d."%";
    }

    public function getFinalizarCartaoTaxaOrigemLabelProperty(): string
    {
        if (! is_array($this->finalizarCartaoTaxaPreview)) {
            return "";
        }

        return (string) ($this->finalizarCartaoTaxaPreview["origem"] ?? CartaoTaxaCalculoService::ORIGEM_NAO_CADASTRADA);
    }

    protected function validaCartaoCanhotoFinalizar(): ?string
    {
        if (! $this->finalizarTemCartaoContasReceberComValor()) {
            return null;
        }

        if ($this->finalizarCartaoModoSuperTef) {
            return null;
        }

        if (! $this->finalizarCartaoCanhotoConfirmado || $this->finalizarCartaoParcelasRows === []) {
            return "Informe o canhoto da POS (parcelas do cartão) para Contas à Receber.";
        }

        if ($this->canhotoPosControleTaxasAtivo() && ! $this->canhotoPosMaquininhaBandeiraInformados()) {
            return "Selecione maquininha e bandeira no canhoto POS (controle de taxas habilitado).";
        }

        return null;
    }

    protected function canhotoPosControleTaxasAtivo(): bool
    {
        $pagamento = $this->resolvePagamentoCartaoContasReceber();
        if ($pagamento === null) {
            return false;
        }

        return app(CartaoTaxaCalculoService::class)->formaTemControleAtivo($pagamento);
    }

    protected function canhotoPosMaquininhaBandeiraInformados(): bool
    {
        return trim($this->finalizarCartaoMaquininha) !== ''
            && trim($this->finalizarCartaoBandeira) !== '';
    }
}

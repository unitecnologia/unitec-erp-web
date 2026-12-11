<?php

namespace App\Filament\Resources\ContaReceberResource\Pages\Concerns;

use App\Models\CaixaConta;
use App\Models\ContaReceber;
use App\Models\PlanoConta;
use App\Support\Erp\EmpresaParametros;
use App\Support\Erp\ErpMoney;
use App\Support\Erp\ErpTimezone;
use App\Support\Erp\Financeiro\ContaReceberBaixaService;
use App\Support\Erp\Financeiro\ContaReceberJurosCarteira;
use Filament\Notifications\Notification;
use Illuminate\Support\Collection;
use InvalidArgumentException;

trait ManagesContaReceberBaixaModal
{
    public bool $baixaModalOpen = false;

    /** Impede duplo OK / recebimento duplicado enquanto a baixa grava. */
    public bool $baixaConfirmando = false;

    /** @var list<int> */
    public array $baixaContaIds = [];

    public ?int $baixaFormaPagamentoId = null;

    public string $baixaResumoQtd = '0';

    public string $baixaResumoTotal = '0,00';

    /** @var list<array{id: int, label: string, tipo: string|null, caixa_conta_id?: int|null, caixa_label?: string, movimenta_caixa?: bool}> */
    public array $baixaFormasOptions = [];

    public bool $baixaMovimentaCaixa = false;

    public ?int $baixaCaixaContaId = null;

    /** @var list<array{id: int, label: string}> */
    public array $baixaCaixasOptions = [];

    public bool $baixaUnica = false;

    public string $baixaJuros = '0,00';

    public string $baixaMultaPct = '0,00';

    public string $baixaMulta = '0,00';

    public bool $baixaMultaEditada = false;

    public string $baixaDesconto = '0,00';

    public string $baixaAcrescimo = '0,00';

    public string $baixaValorRecebido = '0,00';

    public string $baixaData = '';

    public string $baixaCheque = '';

    public bool $baixaValorEditado = false;

    public bool $baixaJurosEditado = false;

    public bool $baixaDescontoEditado = false;

    public bool $baixaAcrescimoEditado = false;

    public bool $baixaVencimentosMistos = false;

    /** @var array<string, string> */
    public array $baixaDados = [];

    public string $baixaSaldo = '0,00';

    public string $baixaPercJuros = '0,00';

    public string $baixaSaldoComJuros = '0,00';

    public string $baixaPercDesconto = '0,00';

    public string $baixaPercAcrescimo = '0,00';

    public string $baixaValorAReceber = '0,00';

    public string $baixaDiasAtraso = '0';

    public string $baixaVencimentoIso = '';

    public string $baixaContaDestino = '—';

    public string $baixaPlanoContas = '—';

    public string $baixaPlanoContaId = '';

    /** @var list<array{id: int, label: string}> */
    public array $baixaPlanosOptions = [];

    public function baixarConta(): void
    {
        $ids = $this->resolverIdsParaBaixa();

        if ($ids === []) {
            return;
        }

        $contas = ContaReceber::query()
            ->whereIn('id', $ids)
            ->get();

        $pendentes = $contas->filter(fn (ContaReceber $c): bool => (float) $c->saldo > 0);

        if ($pendentes->isEmpty()) {
            Notification::make()
                ->title('Nenhuma conta com saldo para baixar.')
                ->warning()
                ->send();

            return;
        }

        $service = app(ContaReceberBaixaService::class);
        $this->baixaFormasOptions = $service->formasDisponiveis();
        $this->baixaCaixasOptions = $this->caixasAtivasBaixaOptions();

        if ($this->baixaFormasOptions === []) {
            Notification::make()
                ->title('Cadastre um meio de pagamento')
                ->body('Nenhuma forma de pagamento disponível para Contas a Receber.')
                ->warning()
                ->send();

            return;
        }

        $this->baixaContaIds = $pendentes->pluck('id')->map(fn ($id): int => (int) $id)->values()->all();
        $this->baixaResumoQtd = (string) count($this->baixaContaIds);
        $this->baixaResumoTotal = ErpMoney::formatBr((float) $pendentes->sum(fn (ContaReceber $c): float => (float) $c->saldo));
        $this->baixaFormaPagamentoId = (int) ($this->baixaFormasOptions[0]['id'] ?? 0);
        $this->baixaUnica = count($this->baixaContaIds) === 1;
        $this->baixaValorEditado = false;
        $this->baixaJurosEditado = false;
        $this->baixaDescontoEditado = false;
        $this->baixaAcrescimoEditado = false;
        $this->baixaCheque = '';
        $this->baixaData = ErpTimezone::toLocal()->toDateString();
        $this->baixaJuros = '0,00';
        $this->baixaMultaPct = '0,00';
        $this->baixaMulta = '0,00';
        $this->baixaMultaEditada = false;
        $this->baixaDesconto = '0,00';
        $this->baixaAcrescimo = '0,00';
        $this->baixaPercAcrescimo = '0,00';
        $this->baixaValorRecebido = $this->baixaResumoTotal;
        $this->resetFinalizarCartaoCanhoto();
        $this->syncFormaBaixa();
        $this->preencherBaixa($pendentes);

        $this->baixaConfirmando = false;
        $this->baixaModalOpen = true;
        $this->syncBaixaCanhotoAposTrocaForma();
    }

    public function updatedBaixaFormaPagamentoId(): void
    {
        $this->syncFormaBaixa();
        $this->syncBaixaCanhotoAposTrocaForma();
    }

    public function updatedBaixaData(): void
    {
        if ($this->baixaVencimentosMistos) {
            $this->baixaDiasAtraso = '—';
        } else {
            $this->atualizarDiasAtraso($this->baixaVencimentoIso);
        }

        $atualizarMulta = ! $this->baixaMultaEditada;
        $atualizarJuros = ! $this->baixaUnica && ! $this->baixaJurosEditado;

        if (! $atualizarMulta && ! $atualizarJuros) {
            return;
        }

        $contas = ContaReceber::query()->whereIn('id', $this->baixaContaIds)->get();
        if ($contas->isEmpty()) {
            return;
        }

        $data = $this->baixaData !== '' ? \Carbon\Carbon::parse($this->baixaData) : null;

        if ($atualizarMulta) {
            $multa = round($contas->sum(fn (ContaReceber $conta): float => ContaReceberJurosCarteira::calcularMulta($conta, $data)), 2);
            $this->baixaMulta = ErpMoney::formatBr($multa);
        }

        if ($atualizarJuros) {
            $juros = round($contas->sum(fn (ContaReceber $conta): float => ContaReceberJurosCarteira::jurosAdicional($conta, $data)), 2);
            $this->baixaJuros = ErpMoney::formatBr($juros);
            $this->baixaPercJuros = $this->percentualSobre($juros, ErpMoney::parseBr($this->baixaSaldo));
        }

        $this->recalcularBaixaReceber();
    }

    public function updatingBaixaMulta(mixed $value): void
    {
        if ($this->baixaUnica || $this->dinheiroMudou($value, $this->baixaMulta)) {
            $this->baixaMultaEditada = true;
        }
    }

    public function updatedBaixaMulta(mixed $value): void
    {
        $this->baixaMulta = ErpMoney::formatBr(ErpMoney::parseBr($value));
        $this->recalcularBaixaReceber();
    }

    public function updatingBaixaPercJuros(mixed $value): void
    {
        if ($this->dinheiroMudou($value, $this->baixaPercJuros)) {
            $this->baixaJurosEditado = true;
        }
    }

    public function updatedBaixaPercJuros(mixed $value): void
    {
        $saldo = ErpMoney::parseBr($this->baixaSaldo);
        $perc = ErpMoney::parseBr($value);
        $this->baixaPercJuros = ErpMoney::formatBr($perc);
        $this->baixaJuros = ErpMoney::formatBr(round($saldo * ($perc / 100), 2));
        $this->recalcularBaixaReceber();
    }

    public function updatingBaixaJuros(mixed $value): void
    {
        if ($this->dinheiroMudou($value, $this->baixaJuros)) {
            $this->baixaJurosEditado = true;
        }
    }

    public function updatedBaixaJuros(mixed $value): void
    {
        $juros = ErpMoney::parseBr($value);
        $saldo = ErpMoney::parseBr($this->baixaSaldo);
        $this->baixaJuros = ErpMoney::formatBr($juros);
        $this->baixaPercJuros = $this->percentualSobre($juros, $saldo);
        $this->recalcularBaixaReceber();
    }

    public function updatingBaixaPercDesconto(mixed $value): void
    {
        if ($this->dinheiroMudou($value, $this->baixaPercDesconto)) {
            $this->baixaDescontoEditado = true;
        }
    }

    public function updatedBaixaPercDesconto(mixed $value): void
    {
        $base = round(ErpMoney::parseBr($this->baixaSaldo) + ErpMoney::parseBr($this->baixaJuros) + ErpMoney::parseBr($this->baixaMulta), 2);
        $perc = ErpMoney::parseBr($value);
        $this->baixaPercDesconto = ErpMoney::formatBr($perc);
        $this->baixaDesconto = ErpMoney::formatBr(round($base * ($perc / 100), 2));
        $this->recalcularBaixaReceber();
    }

    public function updatingBaixaDesconto(mixed $value): void
    {
        if ($this->dinheiroMudou($value, $this->baixaDesconto)) {
            $this->baixaDescontoEditado = true;
        }
    }

    public function updatedBaixaDesconto(mixed $value): void
    {
        $desconto = ErpMoney::parseBr($value);
        $base = round(ErpMoney::parseBr($this->baixaSaldo) + ErpMoney::parseBr($this->baixaJuros) + ErpMoney::parseBr($this->baixaMulta), 2);
        $this->baixaDesconto = ErpMoney::formatBr($desconto);
        $this->baixaPercDesconto = $this->percentualSobre($desconto, $base);
        $this->recalcularBaixaReceber();
    }

    public function updatingBaixaPercAcrescimo(mixed $value): void
    {
        if ($this->dinheiroMudou($value, $this->baixaPercAcrescimo)) {
            $this->baixaAcrescimoEditado = true;
        }
    }

    public function updatedBaixaPercAcrescimo(mixed $value): void
    {
        $base = round(ErpMoney::parseBr($this->baixaSaldo) + ErpMoney::parseBr($this->baixaJuros) + ErpMoney::parseBr($this->baixaMulta), 2);
        $perc = ErpMoney::parseBr($value);
        $this->baixaPercAcrescimo = ErpMoney::formatBr($perc);
        $this->baixaAcrescimo = ErpMoney::formatBr(round($base * ($perc / 100), 2));
        $this->sincronizarAcrescimoManualNaBaixa();
    }

    public function updatingBaixaAcrescimo(mixed $value): void
    {
        if ($this->dinheiroMudou($value, $this->baixaAcrescimo)) {
            $this->baixaAcrescimoEditado = true;
        }
    }

    public function updatedBaixaAcrescimo(mixed $value): void
    {
        $acrescimo = ErpMoney::parseBr($value);
        $base = round(ErpMoney::parseBr($this->baixaSaldo) + ErpMoney::parseBr($this->baixaJuros) + ErpMoney::parseBr($this->baixaMulta), 2);
        $this->baixaAcrescimo = ErpMoney::formatBr($acrescimo);
        $this->baixaPercAcrescimo = $this->percentualSobre($acrescimo, $base);
        $this->sincronizarAcrescimoManualNaBaixa();
    }

    public function updatingBaixaValorRecebido(mixed $value): void
    {
        if ($this->baixaUnica || $this->dinheiroMudou($value, $this->baixaValorRecebido)) {
            $this->baixaValorEditado = true;
        }
    }

    public function updatedBaixaValorRecebido(mixed $value): void
    {
        $this->baixaValorRecebido = ErpMoney::formatBr(ErpMoney::parseBr($value));
    }

    /**
     * Edição manual do acréscimo: recalcula totais e alinha canhoto (sem acumular repasse antigo).
     */
    protected function sincronizarAcrescimoManualNaBaixa(): void
    {
        // Edição manual invalida Δ de repasse já aplicado — o valor digitado passa a ser o canônico.
        if ($this->finalizarCartaoRepasseValorAplicado > 0.009 || $this->finalizarCartaoRepasseMarcado) {
            $this->finalizarCartaoRepasseMarcado = false;
            $this->finalizarCartaoRepasseValorAplicado = 0.0;
            $this->finalizarCartaoRepasseAviso = '';
        }

        $this->finalizarForm = [
            'acrescimo_venda' => $this->baixaAcrescimo !== '' ? $this->baixaAcrescimo : '0,00',
        ];
        $this->finalizarCartaoCanhotoConfirmado = false;
        $this->recalcularBaixaReceber();
    }

    protected function recalcularBaixaReceber(): void
    {
        $saldo = ErpMoney::parseBr($this->baixaResumoTotal);
        $juros = ErpMoney::parseBr($this->baixaJuros);
        $multa = ErpMoney::parseBr($this->baixaMulta);
        $saldoComJuros = round($saldo + $juros, 2);
        $base = round($saldoComJuros + $multa, 2);
        $desconto = min(ErpMoney::parseBr($this->baixaDesconto), $base);
        $acrescimo = max(0, ErpMoney::parseBr($this->baixaAcrescimo));
        $devido = round(max(0, $base - $desconto + $acrescimo), 2);
        $this->baixaDesconto = ErpMoney::formatBr($desconto);
        $this->baixaAcrescimo = ErpMoney::formatBr($acrescimo);
        $this->baixaSaldoComJuros = ErpMoney::formatBr($saldoComJuros);
        $this->baixaValorAReceber = ErpMoney::formatBr($devido);
        $this->baixaPercDesconto = $this->percentualSobre($desconto, $base);
        $this->baixaPercAcrescimo = $this->percentualSobre($acrescimo, $base);

        if (! $this->baixaValorEditado) {
            $this->baixaValorRecebido = ErpMoney::formatBr($devido);
        }

        $this->sincronizarCanhotoAposRecalculoBaixa();
    }

    /**
     * Mantém total/parcelas do canhoto alinhados ao valor a receber (quando aberto e sem sync de repasse).
     */
    protected function sincronizarCanhotoAposRecalculoBaixa(): void
    {
        if (! $this->finalizarCartaoCanhotoAberta || $this->finalizarCartaoRepasseEmSync) {
            return;
        }

        $base = round(max(0, ErpMoney::parseBr($this->baixaValorAReceber)), 2);
        $this->crCanhotoValorCobrado = $base;
        $this->finalizarCartaoRepasseBaseValor = $base;
        $this->finalizarForm = [
            'acrescimo_venda' => $this->baixaAcrescimo !== '' ? $this->baixaAcrescimo : '0,00',
        ];

        if ($this->finalizarCartaoParcelasRows !== []) {
            $this->regenerarParcelasAposRepasseCartao();
        }

        $this->syncCrCanhotoModalUi();
    }

    public function handleBaixaModalEscape(): void
    {
        if ($this->finalizarCartaoConsultaTaxasAberta) {
            $this->fecharConsultaTaxasCartaoCanhoto();

            return;
        }

        if ($this->finalizarCartaoCanhotoAberta) {
            $this->cancelFinalizarCartaoCanhoto();

            return;
        }

        $this->closeBaixaModal();
    }

    public function closeBaixaModal(): void
    {
        $this->baixaModalOpen = false;
        $this->baixaConfirmando = false;
        $this->baixaContaIds = [];
        $this->baixaFormaPagamentoId = null;
        $this->baixaResumoQtd = '0';
        $this->baixaResumoTotal = '0,00';
        $this->baixaFormasOptions = [];
        $this->baixaUnica = false;
        $this->baixaJuros = '0,00';
        $this->baixaMultaPct = '0,00';
        $this->baixaMulta = '0,00';
        $this->baixaMultaEditada = false;
        $this->baixaDesconto = '0,00';
        $this->baixaAcrescimo = '0,00';
        $this->baixaValorRecebido = '0,00';
        $this->baixaData = '';
        $this->baixaCheque = '';
        $this->baixaValorEditado = false;
        $this->baixaJurosEditado = false;
        $this->baixaDescontoEditado = false;
        $this->baixaAcrescimoEditado = false;
        $this->baixaVencimentosMistos = false;
        $this->baixaDados = [];
        $this->baixaSaldo = '0,00';
        $this->baixaPercJuros = '0,00';
        $this->baixaSaldoComJuros = '0,00';
        $this->baixaPercDesconto = '0,00';
        $this->baixaPercAcrescimo = '0,00';
        $this->baixaValorAReceber = '0,00';
        $this->baixaDiasAtraso = '0';
        $this->baixaVencimentoIso = '';
        $this->baixaContaDestino = '—';
        $this->baixaPlanoContas = '—';
        $this->baixaPlanoContaId = '';
        $this->baixaPlanosOptions = [];
        $this->baixaCaixasOptions = [];
        $this->baixaMovimentaCaixa = false;
        $this->baixaCaixaContaId = null;
        $this->resetFinalizarCartaoCanhoto();
    }

    /**
     * @param  Collection<int, ContaReceber>  $contas
     */
    protected function preencherBaixa(Collection $contas): void
    {
        $contas->loadMissing('cliente:id,nome_razao');

        $saldo = round($contas->sum(fn (ContaReceber $conta): float => (float) $conta->saldo), 2);
        $nomes = $contas
            ->map(fn (ContaReceber $conta): string => mb_strtoupper(trim((string) ($conta->cliente?->nome_razao ?? '')), 'UTF-8'))
            ->filter()
            ->unique()
            ->values();
        $cliente = $nomes->count() === 1 ? (string) $nomes->first() : ($nomes->isEmpty() ? '—' : 'VÁRIOS');

        if ($contas->count() === 1) {
            $conta = $contas->first();
            $documento = mb_strtoupper(trim((string) ($conta->documento ?: '—')), 'UTF-8');
            $emissao = $conta->emissao?->format('d/m/Y') ?? '—';
            $vencimento = $conta->vencimento?->format('d/m/Y') ?? '—';
            $this->baixaVencimentosMistos = false;
            $this->baixaVencimentoIso = $conta->vencimento?->toDateString() ?? '';
            $this->atualizarDiasAtraso($this->baixaVencimentoIso);
        } else {
            $documento = $contas->count().' TÍTULOS';
            $emissoes = $contas->map(fn (ContaReceber $conta): string => $conta->emissao?->format('d/m/Y') ?? '')->unique();
            $vencimentos = $contas->map(fn (ContaReceber $conta): string => $conta->vencimento?->format('d/m/Y') ?? '')->unique();
            $emissao = $emissoes->count() === 1 && (string) $emissoes->first() !== '' ? (string) $emissoes->first() : '—';
            $vencimento = $vencimentos->count() === 1 && (string) $vencimentos->first() !== '' ? (string) $vencimentos->first() : '—';
            $isos = $contas->map(fn (ContaReceber $conta): string => $conta->vencimento?->toDateString() ?? '')->unique();
            $this->baixaVencimentosMistos = $isos->count() !== 1 || (string) $isos->first() === '';
            $this->baixaVencimentoIso = $this->baixaVencimentosMistos ? '' : (string) $isos->first();
            if ($this->baixaVencimentosMistos) {
                $this->baixaDiasAtraso = '—';
            } else {
                $this->atualizarDiasAtraso($this->baixaVencimentoIso);
            }
        }

        $this->baixaDados = [
            'cliente' => $cliente,
            'documento' => $documento,
            'emissao' => $emissao,
            'vencimento' => $vencimento,
            'valor' => ErpMoney::formatBr(round($contas->sum(fn (ContaReceber $conta): float => (float) $conta->valor), 2)),
            'valor_recebido' => ErpMoney::formatBr(round($contas->sum(fn (ContaReceber $conta): float => (float) $conta->valor_recebido), 2)),
            'saldo' => ErpMoney::formatBr($saldo),
        ];
        $this->baixaSaldo = ErpMoney::formatBr($saldo);
        $this->baixaResumoTotal = $this->baixaSaldo;

        $data = $this->baixaData !== '' ? \Carbon\Carbon::parse($this->baixaData) : null;
        $pcts = $contas
            ->map(fn (ContaReceber $conta): string => number_format(ContaReceberJurosCarteira::percentuaisEfetivos($conta)['multa_pct'], 2, ',', '.'))
            ->unique();
        $this->baixaMultaPct = $pcts->count() === 1 ? (string) $pcts->first() : '—';

        $juros = round($contas->sum(fn (ContaReceber $conta): float => ContaReceberJurosCarteira::jurosAdicional($conta, $data)), 2);
        $multa = round($contas->sum(fn (ContaReceber $conta): float => ContaReceberJurosCarteira::calcularMulta($conta, $data)), 2);
        $this->baixaJuros = ErpMoney::formatBr($juros);
        $this->baixaMulta = ErpMoney::formatBr($multa);
        $this->baixaMultaEditada = false;
        $this->baixaPercJuros = $this->percentualSobre($juros, $saldo);
        $this->baixaPercDesconto = '0,00';
        $this->baixaDesconto = '0,00';
        $this->baixaPercAcrescimo = '0,00';
        $this->baixaAcrescimo = '0,00';
        $this->baixaAcrescimoEditado = false;
        $this->syncFormaBaixa();
        $this->baixaPlanosOptions = $this->planosCreditoBaixaOptions();
        $planosTitulo = $contas->map(fn (ContaReceber $conta): int => (int) ($conta->plano_conta_id ?? 0))->unique();
        $this->baixaPlanoContaId = $this->sugerirPlanoBaixa($planosTitulo->count() === 1 ? $contas->first() : null);
        $this->ensureBaixaPlanoContaSelecionado();
        $this->recalcularBaixaReceber();
    }

    protected function syncFormaBaixa(): void
    {
        $formaId = (int) $this->baixaFormaPagamentoId;
        $forma = null;

        foreach ($this->baixaFormasOptions as $opcao) {
            if ((int) $opcao['id'] === $formaId) {
                $forma = $opcao;
                break;
            }
        }

        $this->baixaMovimentaCaixa = (bool) ($forma['movimenta_caixa'] ?? false);

        if (! $this->baixaMovimentaCaixa) {
            $this->baixaCaixaContaId = null;
            $this->baixaContaDestino = 'Não movimenta o caixa';

            return;
        }

        // Pré-seleção: destino da forma (já resolvido no service) ou Caixa Geral.
        $sugerida = (int) ($forma['caixa_conta_id'] ?? 0);
        if ($sugerida <= 0 || ! collect($this->baixaCaixasOptions)->contains(fn (array $c): bool => (int) $c['id'] === $sugerida)) {
            $sugerida = (int) CaixaConta::ensureCaixaGeral()->id;
        }

        $this->baixaCaixaContaId = $sugerida;
        $this->baixaContaDestino = (string) ($forma['caixa_label'] ?? CaixaConta::LABEL_CAIXA_GERAL_PADRAO);
    }

    /**
     * @return list<array{id: int, label: string}>
     */
    protected function caixasAtivasBaixaOptions(): array
    {
        CaixaConta::ensureCaixaGeral();

        return CaixaConta::query()
            ->visiveisNaEmpresa()
            ->where('ativo', true)
            ->orderBy('codigo')
            ->orderBy('nome')
            ->get(['id', 'codigo', 'nome'])
            ->map(function (CaixaConta $caixa): array {
                $codigo = trim((string) ($caixa->codigo ?? ''));
                $nome = mb_strtoupper(trim((string) ($caixa->nome ?? '')), 'UTF-8');
                $label = $codigo !== '' && $nome !== ''
                    ? $codigo.' — '.$nome
                    : ($nome !== '' ? $nome : ($codigo !== '' ? $codigo : 'Caixa #'.$caixa->id));

                return [
                    'id' => (int) $caixa->id,
                    'label' => $label,
                ];
            })
            ->values()
            ->all();
    }

    protected function atualizarDiasAtraso(string $vencimentoIso): void
    {
        if ($vencimentoIso === '' || $this->baixaData === '') {
            $this->baixaDiasAtraso = '0';

            return;
        }

        $vencimento = ErpTimezone::toLocal($vencimentoIso)->startOfDay();
        $pagamento = ErpTimezone::toLocal($this->baixaData)->startOfDay();
        $this->baixaDiasAtraso = $pagamento->gt($vencimento)
            ? (string) $vencimento->diffInDays($pagamento)
            : '0';
    }

    /**
     * @return list<array{id: int, label: string}>
     */
    protected function planosCreditoBaixaOptions(): array
    {
        return PlanoConta::query()
            ->where('ativo', true)
            ->where('dc', 'C')
            ->orderBy('codigo')
            ->get(['id', 'codigo', 'descricao'])
            ->map(fn (PlanoConta $plano): array => [
                'id' => (int) $plano->id,
                'label' => trim((string) $plano->codigo).' — '.mb_strtoupper((string) $plano->descricao, 'UTF-8'),
            ])
            ->values()
            ->all();
    }

    protected function sugerirPlanoBaixa(?ContaReceber $conta): string
    {
        $ids = array_map(fn (array $plano): int => (int) $plano['id'], $this->baixaPlanosOptions);
        $doTitulo = (int) ($conta?->plano_conta_id ?? 0);

        if ($doTitulo > 0 && in_array($doTitulo, $ids, true)) {
            return (string) $doTitulo;
        }

        $empresaId = $conta?->empresa_id ? (int) $conta->empresa_id : null;
        $sugerido = (int) (EmpresaParametros::planoVendaId($empresaId) ?? 0);

        return ($sugerido > 0 && in_array($sugerido, $ids, true)) ? (string) $sugerido : '';
    }

    /**
     * Alinha Livewire ao que o <select> exibe (sem option vazia o browser mostra o 1º item
     * sem disparar change — wire:model ficava '' e o OK falhava após o canhoto/skipRender).
     */
    protected function ensureBaixaPlanoContaSelecionado(): void
    {
        $ids = [];
        foreach ($this->baixaPlanosOptions as $plano) {
            $id = (int) ($plano['id'] ?? 0);
            if ($id > 0) {
                $ids[] = $id;
            }
        }

        $atual = (int) $this->baixaPlanoContaId;
        if ($atual > 0 && in_array($atual, $ids, true)) {
            $this->baixaPlanoContaId = (string) $atual;

            return;
        }

        $this->baixaPlanoContaId = $ids !== [] ? (string) $ids[0] : '';
    }

    protected function percentualSobre(float $parte, float $base): string
    {
        if ($base <= 0) {
            return '0,00';
        }

        return ErpMoney::formatBr(round(($parte / $base) * 100, 2));
    }

    public function confirmarBaixaConta(): void
    {
        if ($this->baixaConfirmando) {
            return;
        }

        if (! $this->baixaModalOpen || $this->baixaContaIds === []) {
            return;
        }

        // Re-sincroniza plano exibido no select (Alpine/DOM) antes da validação.
        $this->ensureBaixaPlanoContaSelecionado();

        if (! $this->baixaFormaPagamentoId) {
            Notification::make()
                ->title('Selecione o meio de pagamento.')
                ->warning()
                ->send();

            return;
        }

        if ((int) $this->baixaPlanoContaId <= 0) {
            Notification::make()
                ->title('Selecione o plano de contas.')
                ->warning()
                ->send();

            return;
        }

        if ($this->baixaDeveAbrirCanhotoCartao()) {
            if ($msg = $this->validaCartaoCanhotoFinalizar()) {
                Notification::make()->title($msg)->warning()->send();
                $this->ensureCartaoCanhoto();

                return;
            }

            if (! $this->ensureCartaoCanhoto(abrirSeNecessario: true)) {
                return;
            }
        }

        $this->baixaConfirmando = true;
        $contaIds = array_values(array_map(static fn ($id): int => (int) $id, $this->baixaContaIds));
        $formaId = (int) $this->baixaFormaPagamentoId;

        $opcoes = [
            'juros' => ErpMoney::parseBr($this->baixaJuros),
            'multa' => ErpMoney::parseBr($this->baixaMulta),
            'desconto' => ErpMoney::parseBr($this->baixaDesconto),
            'acrescimo' => ErpMoney::parseBr($this->baixaAcrescimo),
            'perc_acrescimo' => ErpMoney::parseBr($this->baixaPercAcrescimo),
            'valor_recebido' => ErpMoney::parseBr($this->baixaValorRecebido),
            'recebido_em' => $this->baixaData,
            'numero_cheque' => $this->baixaCheque,
            'plano_conta_id' => (int) $this->baixaPlanoContaId,
            'caixa_conta_id' => $this->baixaMovimentaCaixa
                ? ((int) ($this->baixaCaixaContaId ?? 0) ?: null)
                : null,
        ];

        $canhoto = $this->baixaCartaoCanhotoPayloadParaService();
        if (is_array($canhoto)) {
            $opcoes['cartao_canhoto'] = $canhoto;
            $opcoes['cartao_valor_cobrado'] = round(max(0, (float) $this->crCanhotoValorCobrado), 2);
        }

        if (! $this->baixaUnica) {
            $opcoes['grupo'] = [
                'juros_editado' => $this->baixaJurosEditado,
                'multa_editada' => $this->baixaMultaEditada,
                'desconto_editado' => $this->baixaDescontoEditado,
                'acrescimo_editado' => $this->baixaAcrescimoEditado,
                'valor_editado' => $this->baixaValorEditado,
            ];
        }

        try {
            $resultado = app(ContaReceberBaixaService::class)
                ->baixarMuitas($contaIds, $formaId, $opcoes);
        } catch (InvalidArgumentException $e) {
            $this->baixaConfirmando = false;
            Notification::make()
                ->title($e->getMessage())
                ->danger()
                ->send();

            return;
        } catch (\Throwable $e) {
            $this->baixaConfirmando = false;
            report($e);

            Notification::make()
                ->title('Não foi possível baixar a conta.')
                ->body($e->getMessage())
                ->danger()
                ->send();

            return;
        }

        if ($resultado['ok'] < 1) {
            $this->baixaConfirmando = false;
            Notification::make()
                ->title('Nenhuma conta foi baixada.')
                ->warning()
                ->send();

            return;
        }

        $this->finalizarBaixaComSucesso($resultado);
    }

    /**
     * Fecha modal, limpa estado/canhoto, atualiza grade/totais e devolve o foco à listagem.
     *
     * @param  array{ok: int, total: float, parciais?: int}  $resultado
     */
    protected function finalizarBaixaComSucesso(array $resultado): void
    {
        $qtd = (int) ($resultado['ok'] ?? 0);
        $total = (float) ($resultado['total'] ?? 0);

        // Fecha antes de limpar demais campos — remorph remove o overlay.
        $this->baixaModalOpen = false;
        $this->closeBaixaModal();
        $this->selecionadosParaBaixa = [];
        $this->clearListSelection();
        $this->pushContaReceberListRefresh(skipPageRender: false);

        $this->dispatch('erp-receber-baixa-concluida');
        $this->js(<<<'JS'
(() => {
    document.querySelectorAll('.erp-receber-baixa-modal').forEach((el) => el.remove());
    const input = document.querySelector('.erp-receber-page .erp-receber__input, .erp-receber__input');
    if (input) {
        input.focus({ preventScroll: true });
        return;
    }
    const row = document.querySelector('.erp-receber-page tbody tr, .erp-receber-page .fi-ta-row');
    row?.focus?.({ preventScroll: true });
})();
JS);

        Notification::make()
            ->title($qtd === 1 ? 'Conta baixada.' : "{$qtd} contas baixadas.")
            ->body('Total recebido: R$ '.ErpMoney::formatBr($total))
            ->success()
            ->send();
    }

    protected function dinheiroMudou(mixed $novo, string $atual): bool
    {
        return abs(round(ErpMoney::parseBr($novo), 2) - round(ErpMoney::parseBr($atual), 2)) > 0.001;
    }

    /**
     * @return list<int>
     */
    protected function resolverIdsParaBaixa(): array
    {
        $ids = collect($this->selecionadosParaBaixa)
            ->map(fn ($id): int => (int) $id)
            ->filter()
            ->values()
            ->all();

        if ($ids !== []) {
            if ($this->clienteFilter === 'todos' || ! is_numeric($this->clienteFilter)) {
                Notification::make()
                    ->title('Selecione um cliente antes de marcar contas para baixa.')
                    ->warning()
                    ->send();

                return [];
            }

            return $ids;
        }

        if (! $this->highlightedRecordIdOrNotify('baixar')) {
            return [];
        }

        return [(int) $this->highlightedRecordId];
    }
}

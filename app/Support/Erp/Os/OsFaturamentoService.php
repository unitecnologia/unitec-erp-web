<?php

namespace App\Support\Erp\Os;

use App\Models\CaixaConta;
use App\Models\ContaReceber;
use App\Models\Empresa;
use App\Models\EstoqueMovimentacao;
use App\Models\FormaPagamento;
use App\Models\OrdemServico;
use App\Models\Person;
use App\Models\Product;
use App\Support\Erp\ConsumidorFinalGuard;
use App\Support\Erp\EmpresaParametros;
use App\Support\Erp\ErpContext;
use App\Support\Erp\ErpTimezone;
use App\Support\Erp\EstoqueMovimentacaoContext;
use App\Support\Erp\Financeiro\CaixaAbertoGuard;
use App\Support\Erp\Financeiro\ContaReceberBaixaService;
use App\Support\Erp\Financeiro\ContaReceberJurosCarteira;
use App\Support\Erp\Financeiro\FormaPagamentoDestino;
use App\Support\Erp\Pdv\PdvFinalizarPagamentosHelper;
use App\Support\Erp\Pdv\PdvStockService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

final class OsFaturamentoService
{
    /**
     * @param  list<array{id: int, valor: string, descricao?: string, forma?: string, tipo?: string, tipo_movimento?: string}>  $pagamentos
     * @param  list<int>|null  $tabelaPrazoDias  Dias das parcelas (crediário/cheque/boleto), igual PDV.
     * @param  list<string>|null  $chequeNumeros
     * @return list<\App\Models\ContaReceber>
     */
    public function faturar(
        OrdemServico $os,
        array $pagamentos,
        ?array $tabelaPrazoDias = null,
        ?array $chequeNumeros = null,
    ): array {
        OsFinPerf::mark('svc.faturar.start');

        if (in_array($os->situacao, [OrdemServico::SITUACAO_FINALIZADA, OrdemServico::SITUACAO_ENTREGUE, OrdemServico::SITUACAO_CANCELADA], true)) {
            throw new \RuntimeException('Esta OS não pode ser faturada.');
        }

        $motivoFiscal = OsFiscalLock::motivoBloqueioAlteracao($os);
        if ($motivoFiscal !== null) {
            throw new \RuntimeException($motivoFiscal);
        }

        if ($os->cliente_id === null) {
            throw new \RuntimeException('Informe o cliente da OS.');
        }

        $os->loadMissing(['itens.product', 'cliente']);
        OsFinPerf::mark('svc.load_itens_cliente');
        $total = $this->money($os->total_geral);

        if (bccomp($total, '0.00', 2) !== 1) {
            throw new \RuntimeException('A OS não tem valor para faturar.');
        }

        $empresaIdPre = $os->empresa_id ? (int) $os->empresa_id : (int) (ErpContext::currentEmpresaId() ?? 0);
        try {
            app(CaixaAbertoGuard::class)->assertPodeFinalizarVenda($empresaIdPre > 0 ? $empresaIdPre : null);
        } catch (\InvalidArgumentException $e) {
            throw new \RuntimeException($e->getMessage(), 0, $e);
        }
        OsFinPerf::mark('svc.caixa_guard');

        $linhas = $this->linhas($pagamentos, $total);
        OsFinPerf::mark('svc.linhas_pagamento');
        $contasCriadas = [];

        DB::transaction(function () use ($os, $linhas, $total, $pagamentos, $tabelaPrazoDias, $chequeNumeros, &$contasCriadas): void {
            $travada = OrdemServico::query()->whereKey($os->id)->lockForUpdate()->first();
            OsFinPerf::mark('svc.lock_os');

            if (! $travada instanceof OrdemServico) {
                throw new \RuntimeException('OS não encontrada.');
            }

            if (in_array($travada->situacao, [OrdemServico::SITUACAO_FINALIZADA, OrdemServico::SITUACAO_ENTREGUE, OrdemServico::SITUACAO_CANCELADA], true)) {
                throw new \RuntimeException('Esta OS não pode ser faturada.');
            }

            $motivoFiscalTravada = OsFiscalLock::motivoBloqueioAlteracao($travada);
            if ($motivoFiscalTravada !== null) {
                throw new \RuntimeException($motivoFiscalTravada);
            }

            $documento = 'OS-'.preg_replace('/\D/', '', (string) $os->numero);
            $hoje = ErpTimezone::toLocal()->toDateString();
            $empresaId = $os->empresa_id ? (int) $os->empresa_id : ErpContext::currentEmpresaId();
            app(CaixaAbertoGuard::class)->assertPodeFinalizarVenda($empresaId ? (int) $empresaId : null);
            $baixa = app(ContaReceberBaixaService::class);
            $caixaGeral = (int) CaixaConta::ensureCaixaGeral()->id;
            $planoVenda = EmpresaParametros::planoVendaLancamento($empresaId);
            OsFinPerf::mark('svc.prep_financeiro');

            foreach ($linhas as $linha) {
                $meta = $this->metaPagamento($pagamentos, (int) $linha['forma']->id);

                $contasCriadas = array_merge($contasCriadas, $this->lancar(
                    $os,
                    $linha['forma'],
                    $linha['valor'],
                    $documento,
                    $hoje,
                    $empresaId,
                    $baixa,
                    $caixaGeral,
                    $meta,
                    $tabelaPrazoDias,
                    $chequeNumeros,
                    $planoVenda,
                ));
            }
            OsFinPerf::mark('svc.lancar_pagamentos');

            // Consome reserva da OS (sai do estoque reservado) e baixa o físico.
            app(OsEstoqueReservaService::class)->consumir($os);
            $this->baixarPecas($os, $documento, $empresaId);
            OsFinPerf::mark('svc.baixar_pecas');

            $snapshotPagamentos = $this->montarSnapshotPagamentos(
                $pagamentos,
                $linhas,
                $tabelaPrazoDias,
                $hoje,
            );

            $payload = [
                'situacao' => OrdemServico::SITUACAO_FINALIZADA,
                'data_termino' => $os->data_termino ?? $hoje,
                'hora_termino' => $os->hora_termino ?: ErpTimezone::toLocal()->format('H:i:s'),
                'total_geral' => $total,
            ];

            if ($this->osTemColunaFaturamentoPagamentos($os)) {
                $payload['faturamento_pagamentos'] = $snapshotPagamentos;
            }

            $os->forceFill($payload)->save();
            OsFinPerf::mark('svc.save_os');

            // Espelho comercial na Lista de Vendas (sem estoque/financeiro/caixa/comissão).
            app(OsVendaEspelhoService::class)->sincronizarAoFaturar($os, $linhas);
            OsFinPerf::mark('svc.espelho_venda');
        });
        OsFinPerf::mark('svc.transaction_done');

        return $contasCriadas;
    }

    /**
     * @param  list<array{id: int, valor?: string, descricao?: string, forma?: string, tipo?: string, tipo_movimento?: string, cartao_canhoto?: array<string, mixed>}>  $pagamentos
     * @return array{forma: string, tipo: string, tipo_movimento: string, cartao_canhoto: array<string, mixed>|null}
     */
    private function metaPagamento(array $pagamentos, int $formaId): array
    {
        foreach ($pagamentos as $pagamento) {
            if ((int) ($pagamento['id'] ?? 0) !== $formaId) {
                continue;
            }

            $canhoto = is_array($pagamento['cartao_canhoto'] ?? null)
                ? $pagamento['cartao_canhoto']
                : null;

            return [
                'forma' => (string) ($pagamento['descricao'] ?? $pagamento['forma'] ?? ''),
                'tipo' => (string) ($pagamento['tipo'] ?? ''),
                'tipo_movimento' => (string) ($pagamento['tipo_movimento'] ?? ''),
                'cartao_canhoto' => $canhoto,
            ];
        }

        return ['forma' => '', 'tipo' => '', 'tipo_movimento' => '', 'cartao_canhoto' => null];
    }

    /**
     * @param  list<array{id: int, valor: string}>  $pagamentos
     * @return list<array{forma: FormaPagamento, valor: string}>
     */
    private function linhas(array $pagamentos, string $total): array
    {
        $ids = [];
        $brutos = [];

        foreach ($pagamentos as $pagamento) {
            $id = (int) ($pagamento['id'] ?? 0);
            $valor = $this->money((string) ($pagamento['valor'] ?? '0'));

            if ($id <= 0 || bccomp($valor, '0.00', 2) !== 1) {
                continue;
            }

            $ids[] = $id;
            $brutos[] = ['id' => $id, 'valor' => $valor];
        }

        if ($brutos === []) {
            throw new \RuntimeException('Informe o valor nos meios de pagamento.');
        }

        $formas = FormaPagamento::query()->whereIn('id', $ids)->get()->keyBy('id');
        $soma = '0.00';
        $linhas = [];

        foreach ($brutos as $bruto) {
            $forma = $formas->get($bruto['id']);

            if (! $forma instanceof FormaPagamento) {
                throw new \RuntimeException('Forma de pagamento não encontrada.');
            }

            $soma = bcadd($soma, $bruto['valor'], 2);
            $linhas[] = ['forma' => $forma, 'valor' => $bruto['valor']];
        }

        if (bccomp($soma, $total, 2) === -1) {
            throw new \RuntimeException('Valor restante: R$ '.$this->formatBr(bcsub($total, $soma, 2)).'.');
        }

        $excesso = bcsub($soma, $total, 2);

        if (bccomp($excesso, '0.00', 2) === 1) {
            $linhas = $this->abaterTroco($linhas, $excesso);
        }

        return array_values(array_filter(
            $linhas,
            fn (array $linha): bool => bccomp($linha['valor'], '0.00', 2) === 1,
        ));
    }

    /**
     * @param  list<array{forma: FormaPagamento, valor: string}>  $linhas
     * @return list<array{forma: FormaPagamento, valor: string}>
     */
    private function abaterTroco(array $linhas, string $excesso): array
    {
        foreach ($linhas as $index => $linha) {
            if (! $this->eDinheiro($linha['forma'])) {
                continue;
            }

            if (bccomp($linha['valor'], $excesso, 2) === -1) {
                throw new \RuntimeException('O valor informado é maior que o total.');
            }

            $linhas[$index]['valor'] = bcsub($linha['valor'], $excesso, 2);

            return $linhas;
        }

        throw new \RuntimeException('O valor informado é maior que o total.');
    }

    /**
     * @param  list<int>|null  $tabelaPrazoDias
     * @param  list<string>|null  $chequeNumeros
     * @return list<ContaReceber>
     */
    private function lancar(
        OrdemServico $os,
        FormaPagamento $forma,
        string $valor,
        string $documento,
        string $hoje,
        ?int $empresaId,
        ContaReceberBaixaService $baixa,
        int $caixaGeral,
        array $meta = [],
        ?array $tabelaPrazoDias = null,
        ?array $chequeNumeros = null,
        ?array $planoVenda = null,
    ): array {
        $movimento = FormaPagamentoDestino::from($forma);
        $label = mb_strtoupper(trim((string) $forma->descricao), 'UTF-8');
        $historico = 'OS '.$os->numero.' ('.$label.')';
        $valorFloat = (float) $valor;
        $planoVenda ??= EmpresaParametros::planoVendaLancamento($empresaId);

        ConsumidorFinalGuard::assertPagamentoPermitido(
            $os->relationLoaded('cliente')
                ? $os->cliente
                : Person::query()->find((int) $os->cliente_id),
            $forma,
        );

        if (FormaPagamentoDestino::semLancamento($movimento)) {
            if ($this->formaAvistaSemMovimentoVaiParaCaixa($forma)) {
                $baixa->registrarEntradaCaixa(
                    valor: $valorFloat,
                    data: $hoje,
                    documento: $documento,
                    historico: $historico,
                    caixaContaId: $forma->conta_destino_id ? (int) $forma->conta_destino_id : $caixaGeral,
                    empresaId: $empresaId,
                    planoContaId: $planoVenda['id'] ?? null,
                    planoNome: $planoVenda['nome'] ?? null,
                );
            }

            return [];
        }

        if (FormaPagamentoDestino::vaiParaCaixa($movimento) || FormaPagamentoDestino::vaiParaDeposito($movimento)) {
            $baixa->registrarEntradaCaixa(
                valor: $valorFloat,
                data: $hoje,
                documento: $documento,
                historico: $historico,
                caixaContaId: $forma->conta_destino_id ? (int) $forma->conta_destino_id : $caixaGeral,
                empresaId: $empresaId,
                planoContaId: $planoVenda['id'] ?? null,
                planoNome: $planoVenda['nome'] ?? null,
            );

            return [];
        }

        $pdvMeta = [
            'forma' => $meta['forma'] !== '' ? $meta['forma'] : $label,
            'tipo' => $meta['tipo'] !== '' ? $meta['tipo'] : (string) ($forma->tipo ?? ''),
            'tipo_movimento' => $meta['tipo_movimento'] !== ''
                ? $meta['tipo_movimento']
                : (string) ($forma->tipo_movimento ?? ''),
        ];

        $precisaParcelas = PdvFinalizarPagamentosHelper::precisaParcelasCarne($pdvMeta);
        $canhoto = is_array($meta['cartao_canhoto'] ?? null) ? $meta['cartao_canhoto'] : null;
        $canhotoDias = is_array($canhoto['dias'] ?? null) ? $canhoto['dias'] : null;

        if (! FormaPagamentoDestino::geraContasReceber($movimento) && ! $precisaParcelas) {
            return [];
        }

        if (is_array($canhotoDias) && $canhotoDias !== []) {
            $dias = $this->normalizarDias(array_map('intval', $canhotoDias));
        } elseif ($precisaParcelas) {
            $dias = $this->normalizarDias($tabelaPrazoDias);
        } else {
            $dias = $this->diasPadraoForma($forma);
        }

        return $this->criarParcelasContaReceber(
            os: $os,
            forma: $forma,
            total: $valorFloat,
            dias: $dias,
            documentoBase: $documento,
            hoje: $hoje,
            empresaId: $empresaId,
            baixa: $baixa,
            planoContaId: $planoVenda['id'] ?? null,
            chequeNumeros: PdvFinalizarPagamentosHelper::isFormaCheque($pdvMeta['forma'])
                || mb_strtolower($pdvMeta['tipo'], 'UTF-8') === 'cheque'
                ? ($chequeNumeros ?? [])
                : null,
            canhoto: $canhoto,
        );
    }

    /**
     * @param  list<int>|null  $dias
     * @return list<int>
     */
    private function normalizarDias(?array $dias): array
    {
        $normalizados = collect($dias ?? [])
            ->map(fn ($d): int => (int) $d)
            ->filter(fn (int $d): bool => $d >= 0)
            ->values()
            ->all();

        return $normalizados !== [] ? $normalizados : [30];
    }

    /**
     * @return list<int>
     */
    private function diasPadraoForma(FormaPagamento $forma): array
    {
        $prazo = max(0, (int) ($forma->prazo_cartao ?: $forma->intervalo_parcelas ?: 0));

        return [$prazo > 0 ? $prazo : 30];
    }

    /**
     * @param  list<int>  $dias
     * @param  list<string>|null  $chequeNumeros
     * @return list<ContaReceber>
     */
    /**
     * @param  array<string, mixed>|null  $canhoto
     */
    private function criarParcelasContaReceber(
        OrdemServico $os,
        FormaPagamento $forma,
        float $total,
        array $dias,
        string $documentoBase,
        string $hoje,
        ?int $empresaId,
        ContaReceberBaixaService $baixa,
        ?int $planoContaId = null,
        ?array $chequeNumeros = null,
        ?array $canhoto = null,
    ): array {
        $n = count($dias);
        $parcelaBase = floor($total / $n * 100) / 100;
        $label = mb_strtoupper(trim((string) $forma->descricao), 'UTF-8');
        $emissao = Carbon::parse($hoje)->startOfDay();
        $criadas = [];
        $numeros = ContaReceber::nextNumeros($n);
        $isCartao = PdvFinalizarPagamentosHelper::isFormaCartao([
            'forma' => (string) ($forma->descricao ?? ''),
            'tipo' => (string) ($forma->tipo ?? ''),
            'tipo_movimento' => (string) ($forma->tipo_movimento ?? ''),
        ]);

        foreach (array_values($dias) as $i => $dia) {
            $valor = $i === $n - 1
                ? round($total - $parcelaBase * ($n - 1), 2)
                : $parcelaBase;

            $parcelaLabel = $n > 1 ? ($i + 1).'/'.$n : '1/1';
            $historico = 'OS '.$os->numero.' ('.$label.')'
                .($n > 1 ? ' ('.$parcelaLabel.')' : '');

            $cheque = is_array($chequeNumeros)
                ? trim((string) ($chequeNumeros[$i] ?? ''))
                : '';

            if ($cheque !== '') {
                $historico .= ' CHQ '.$cheque;
            }

            if ($isCartao && is_array($canhoto)) {
                $extra = array_filter([
                    trim((string) ($canhoto['maquininha'] ?? '')) !== '' ? 'POS '.$canhoto['maquininha'] : null,
                    trim((string) ($canhoto['bandeira'] ?? '')) !== '' ? 'BANDEIRA '.$canhoto['bandeira'] : null,
                    trim((string) ($canhoto['nsu'] ?? '')) !== '' ? 'NSU '.$canhoto['nsu'] : null,
                    trim((string) ($canhoto['autorizacao'] ?? '')) !== '' ? 'AUT '.$canhoto['autorizacao'] : null,
                ]);

                $taxaSnap = is_array($canhoto['taxa'] ?? null) ? $canhoto['taxa'] : null;
                if (is_array($taxaSnap) && ! empty($taxaSnap['cadastrada'])) {
                    $pct = (float) ($taxaSnap['taxa_percentual'] ?? 0);
                    $valorTaxa = (float) ($taxaSnap['valor_taxa'] ?? 0);
                    $liquido = (float) ($taxaSnap['valor_liquido'] ?? 0);
                    $extra[] = 'TAXA '.number_format($pct, 2, ',', '').'%';
                    $extra[] = 'TX R$ '.number_format($valorTaxa, 2, ',', '.');
                    $extra[] = 'LIQ R$ '.number_format($liquido, 2, ',', '.');
                    if (! empty($taxaSnap['repassada'])) {
                        $extra[] = 'REPASSE R$ '.number_format((float) ($taxaSnap['repasse_valor'] ?? $valorTaxa), 2, ',', '.');
                    }
                }

                if ($extra !== []) {
                    $historico .= ' | '.implode(' ', $extra);
                }
            }

            $formaConta = $baixa->mapFormaConta($forma);

            $payload = [
                'empresa_id' => $empresaId,
                'numero' => $numeros[$i],
                'emissao' => $hoje,
                'historico' => mb_substr($historico, 0, 500),
                'documento' => $n > 1 ? $documentoBase.'-'.($i + 1) : $documentoBase,
                'cliente_id' => (int) $os->cliente_id,
                'vencimento' => $emissao->copy()->addDays(max(0, (int) $dia))->toDateString(),
                'valor' => $valor,
                'forma' => $formaConta,
                ...ContaReceberJurosCarteira::atributosParaCreate($formaConta, $empresaId),
            ];

            if ($isCartao && is_array($canhoto)) {
                $payload['cartao_nsu'] = $canhoto['nsu'] ?? null;
                $payload['cartao_autorizacao'] = $canhoto['autorizacao'] ?? null;
                $payload['cartao_maquininha'] = $canhoto['maquininha'] ?? null;
                $payload['cartao_bandeira'] = $canhoto['bandeira'] ?? null;
                $payload['cartao_parcela'] = $parcelaLabel;
            }

            if ($planoContaId) {
                $payload['plano_conta_id'] = $planoContaId;
            }

            $criadas[] = ContaReceber::query()->create($payload);
        }

        return $criadas;
    }

    private function baixarPecas(OrdemServico $os, string $documento, ?int $empresaId): void
    {
        $stock = new PdvStockService();
        $empresa = $empresaId ? Empresa::query()->find($empresaId) : null;

        foreach ($os->itens as $item) {
            if (mb_strtoupper(trim((string) $item->tipo), 'UTF-8') !== 'P' || ! $item->product_id) {
                continue;
            }

            $product = $item->product ?? Product::query()->find($item->product_id);

            if (! $product instanceof Product) {
                continue;
            }

            $qtd = (float) $this->money((string) $item->qtd, 3);

            if ($qtd <= 0) {
                continue;
            }

            $stock->baixaItemVenda(
                $product,
                $qtd,
                null,
                null,
                $documento,
                null,
                $empresa,
                EstoqueMovimentacaoContext::make(
                    EstoqueMovimentacao::TIPO_VENDA,
                    empresaId: $empresaId,
                    origemTipo: 'ordem_servico',
                    origemId: (int) $os->id,
                    origemNumero: (string) $os->numero,
                ),
                'os_item',
                (int) $item->id,
            );
        }
    }

    /**
     * PIX/dinheiro/deposito com tipo_movimento legado "nenhum" ainda entram no caixa (igual PDV à vista).
     */
    private function formaAvistaSemMovimentoVaiParaCaixa(FormaPagamento $forma): bool
    {
        $tipo = mb_strtolower(trim((string) ($forma->tipo ?? '')), 'UTF-8');
        $nome = mb_strtoupper(trim((string) ($forma->descricao ?? '')), 'UTF-8');

        return in_array($tipo, ['pix', 'dinheiro', 'deposito'], true)
            || str_contains($nome, 'PIX')
            || str_contains($nome, 'DINHEIRO')
            || str_contains($nome, 'ESPÉCIE')
            || str_contains($nome, 'ESPECIE')
            || str_contains($nome, 'DEPOSIT');
    }

    /**
     * @param  list<array{id: int, valor?: string, descricao?: string, forma?: string, tipo?: string, tipo_movimento?: string}>  $pagamentos
     * @param  list<array{forma: FormaPagamento, valor: string}>  $linhas
     * @param  list<int>|null  $tabelaPrazoDias
     * @return list<array{forma: string, valor: float, parcelas: list<array{dias: int, vencimento: string, valor: float}>|null}>
     */
    private function montarSnapshotPagamentos(array $pagamentos, array $linhas, ?array $tabelaPrazoDias, string $hoje): array
    {
        $out = [];
        $emissao = Carbon::parse($hoje)->startOfDay();

        foreach ($linhas as $linha) {
            /** @var FormaPagamento $forma */
            $forma = $linha['forma'];
            $label = mb_strtoupper(trim((string) $forma->descricao), 'UTF-8');
            $valor = (float) $linha['valor'];
            $meta = $this->metaPagamento($pagamentos, (int) $forma->id);
            $pdvMeta = [
                'forma' => $meta['forma'] !== '' ? $meta['forma'] : $label,
                'tipo' => $meta['tipo'] !== '' ? $meta['tipo'] : (string) ($forma->tipo ?? ''),
                'tipo_movimento' => $meta['tipo_movimento'] !== ''
                    ? $meta['tipo_movimento']
                    : (string) ($forma->tipo_movimento ?? ''),
            ];

            $entry = [
                'forma' => $label,
                'valor' => round($valor, 2),
                'parcelas' => null,
            ];

            $canhoto = is_array($meta['cartao_canhoto'] ?? null) ? $meta['cartao_canhoto'] : null;
            if (is_array($canhoto)) {
                $entry['cartao_canhoto'] = [
                    'nsu' => (string) ($canhoto['nsu'] ?? ''),
                    'autorizacao' => (string) ($canhoto['autorizacao'] ?? ''),
                    'maquininha' => (string) ($canhoto['maquininha'] ?? ''),
                    'bandeira' => (string) ($canhoto['bandeira'] ?? ''),
                    'dias' => array_values(array_map('intval', is_array($canhoto['dias'] ?? null) ? $canhoto['dias'] : [])),
                    'taxa' => is_array($canhoto['taxa'] ?? null) ? $canhoto['taxa'] : null,
                ];
            }

            $diasSnapshot = null;
            if (is_array($canhoto['dias'] ?? null) && $canhoto['dias'] !== []) {
                $diasSnapshot = $this->normalizarDias(array_map('intval', $canhoto['dias']));
            } elseif (PdvFinalizarPagamentosHelper::precisaParcelasCarne($pdvMeta)) {
                $diasSnapshot = $this->normalizarDias($tabelaPrazoDias);
            }

            if (is_array($diasSnapshot)) {
                $n = count($diasSnapshot);
                $parcelaBase = floor($valor / $n * 100) / 100;
                $parcelas = [];

                foreach (array_values($diasSnapshot) as $i => $dia) {
                    $valorParcela = $i === $n - 1
                        ? round($valor - $parcelaBase * ($n - 1), 2)
                        : $parcelaBase;
                    $parcelas[] = [
                        'dias' => max(0, (int) $dia),
                        'vencimento' => $emissao->copy()->addDays(max(0, (int) $dia))->format('d/m/Y'),
                        'valor' => $valorParcela,
                    ];
                }

                $entry['parcelas'] = $parcelas;
            }

            $out[] = $entry;
        }

        return $out;
    }

    private function osTemColunaFaturamentoPagamentos(OrdemServico $os): bool
    {
        static $cached = null;

        return $cached ??= \Illuminate\Support\Facades\Schema::hasColumn($os->getTable(), 'faturamento_pagamentos');
    }

    private function eDinheiro(FormaPagamento $forma): bool
    {
        $tipo = mb_strtolower(trim((string) $forma->tipo), 'UTF-8');
        $nome = mb_strtoupper(trim((string) $forma->descricao), 'UTF-8');

        return $tipo === 'dinheiro' || str_contains($nome, 'DINHEIRO');
    }

    private function money(mixed $value, int $scale = 2): string
    {
        $raw = trim((string) $value);

        if ($raw === '') {
            return $scale === 2 ? '0.00' : '0.'.str_repeat('0', $scale);
        }

        if (str_contains($raw, ',')) {
            $raw = str_replace('.', '', $raw);
            $raw = str_replace(',', '.', $raw);
        }

        if (preg_match('/^-?\d+(\.\d+)?$/', $raw) !== 1) {
            return $scale === 2 ? '0.00' : '0.'.str_repeat('0', $scale);
        }

        return bcadd($raw, '0', $scale);
    }

    private function formatBr(string $value): string
    {
        $neg = str_starts_with($value, '-');
        $abs = $neg ? substr($value, 1) : $value;
        [$int, $frac] = array_pad(explode('.', $abs, 2), 2, '00');
        $int = preg_replace('/\B(?=(\d{3})+(?!\d))/', '.', $int) ?? $int;

        return ($neg ? '-' : '').$int.','.str_pad(substr($frac, 0, 2), 2, '0');
    }
}

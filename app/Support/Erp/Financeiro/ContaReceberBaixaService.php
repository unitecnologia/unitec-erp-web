<?php

namespace App\Support\Erp\Financeiro;

use App\Models\CaixaConta;
use App\Models\CaixaLancamento;
use App\Models\ContaReceber;
use App\Models\ContaReceberPagamento;
use App\Models\FormaPagamento;
use App\Models\PlanoConta;
use App\Support\Erp\ErpTimezone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Baixa de Contas a Receber + lançamento no Livro Caixa quando a forma movimenta caixa.
 *
 * Regra operacional de caixa (PDV vs Força de Vendas):
 * - PDV: dinheiro/cartão à vista entram em `pdv_caixa_movimentos` da sessão
 *   aberta; o Livro Caixa (`caixa_lancamentos`) recebe o consolidado no
 *   fechamento da sessão (`PdvCaixaFechamentoService`).
 * - Contas a Receber / Força de Vendas: baixa com forma que movimenta caixa
 *   (dinheiro/PIX) registra entrada direto no Livro Caixa neste serviço.
 * - PIX de título (`PixCobrancaService`): baixa o CR e também gera entrada
 *   no Livro Caixa (mesmo caminho deste serviço).
 */
final class ContaReceberBaixaService
{
    /**
     * Dinheiro/Pix (mesmo com movimento legado vazio) ou tipo_movimento = caixa.
     * Mesma regra de Contas a Pagar — boleto/cheque/cartão/crediário não geram Livro Caixa.
     */
    public function formaMovimentaCaixa(FormaPagamento $forma): bool
    {
        $movimento = FormaPagamentoDestino::from($forma);

        if ($movimento === 'caixa') {
            return true;
        }

        if ($movimento !== 'nenhum') {
            return false;
        }

        $tipo = mb_strtolower(trim((string) ($forma->tipo ?? '')), 'UTF-8');
        $nome = mb_strtoupper(trim((string) ($forma->descricao ?? '')), 'UTF-8');

        return in_array($tipo, ['dinheiro', 'pix'], true)
            || str_contains($nome, 'PIX')
            || str_contains($nome, 'DINHEIRO')
            || str_contains($nome, 'ESPÉCIE')
            || str_contains($nome, 'ESPECIE');
    }

    /**
     * Formas ativas para baixa em Contas a Receber.
     *
     * Prefere `aparece_contas_receber`; se nenhuma estiver marcada, usa todas as ativas.
     *
     * @return list<array{
     *     id: int,
     *     label: string,
     *     tipo: string|null,
     *     caixa_conta_id: int|null,
     *     caixa_label: string,
     *     movimenta_caixa: bool
     * }>
     */
    public function formasDisponiveis(): array
    {
        $base = FormaPagamento::query()
            ->with('contaDestino:id,codigo,nome,ativo')
            ->where('ativo', true)
            ->orderBy('codigo')
            ->orderBy('descricao');

        $colunas = [
            'id', 'codigo', 'descricao', 'tipo', 'tipo_movimento', 'conta_destino_id',
            'aparece_contas_receber', 'max_parcelas', 'prazo_cartao', 'intervalo_parcelas',
            'modo_prazo', 'usa_pos', 'considerar_a_vista',
        ];
        if (Schema::hasColumn('formas_pagamento', 'controle_taxas_cartao')) {
            $colunas[] = 'controle_taxas_cartao';
        }
        if (Schema::hasColumn('formas_pagamento', 'repasse_taxa_cartao')) {
            $colunas[] = 'repasse_taxa_cartao';
        }

        $query = (clone $base)->where('aparece_contas_receber', true);
        $formas = $query->get($colunas);

        if ($formas->isEmpty()) {
            $formas = $base->get($colunas);
        }

        return $formas
            ->map(function (FormaPagamento $forma): array {
                $codigo = (int) ($forma->codigo ?? 0);
                $descricao = trim((string) ($forma->descricao ?? ''));
                $label = $codigo > 0
                    ? str_pad((string) $codigo, 2, '0', STR_PAD_LEFT).' — '.($descricao !== '' ? $descricao : 'Sem descrição')
                    : ($descricao !== '' ? $descricao : 'Forma #'.$forma->id);

                $movimenta = $this->formaMovimentaCaixa($forma);
                $caixa = $forma->contaDestino;
                $caixaAtivo = $caixa && (bool) $caixa->ativo;
                $caixaId = null;
                $caixaLabel = 'Não movimenta o caixa';

                if ($movimenta) {
                    if ($caixaAtivo) {
                        $caixaId = (int) $caixa->id;
                        $caixaLabel = $this->rotuloCaixa($caixa);
                    } else {
                        $caixaId = (int) CaixaConta::ensureCaixaGeral()->id;
                        $caixaLabel = CaixaConta::LABEL_CAIXA_GERAL_PADRAO;
                    }
                }

                $row = [
                    'id' => (int) $forma->id,
                    'forma_pagamento_id' => (int) $forma->id,
                    'label' => $label,
                    'descricao' => $descricao,
                    'forma' => $descricao,
                    'tipo' => $forma->tipo,
                    'tipo_movimento' => (string) ($forma->tipo_movimento ?? ''),
                    'caixa_conta_id' => $caixaId,
                    'caixa_label' => $caixaLabel,
                    'movimenta_caixa' => $movimenta,
                    'aparece_contas_receber' => (bool) ($forma->aparece_contas_receber ?? false),
                    'max_parcelas' => max(1, (int) ($forma->max_parcelas ?: 12)),
                    'prazo_cartao' => max(0, (int) ($forma->prazo_cartao ?: 0)),
                    'intervalo_parcelas' => max(0, (int) ($forma->intervalo_parcelas ?: 30)),
                    'modo_prazo' => FormaPagamento::normalizeModoPrazo($forma->modo_prazo ?? null),
                    'usa_pos' => (bool) ($forma->usa_pos ?? false),
                    'considerar_a_vista' => (bool) ($forma->considerar_a_vista ?? false),
                    'controle_taxas_cartao' => false,
                    'repasse_taxa_cartao' => FormaPagamento::REPASSE_TAXA_NAO,
                ];

                if (Schema::hasColumn('formas_pagamento', 'controle_taxas_cartao')) {
                    $row['controle_taxas_cartao'] = (bool) ($forma->controle_taxas_cartao ?? false);
                }
                if (Schema::hasColumn('formas_pagamento', 'repasse_taxa_cartao')) {
                    $row['repasse_taxa_cartao'] = FormaPagamento::normalizeRepasseTaxaCartao($forma->repasse_taxa_cartao ?? null);
                }

                return $row;
            })
            ->values()
            ->all();
    }

    /**
     * @param  list<int>  $contaIds
     * @param  array{
     *     perc_juros?: float,
     *     juros?: float,
     *     perc_desconto?: float,
     *     desconto?: float,
     *     perc_acrescimo?: float,
     *     acrescimo?: float,
     *     valor_recebido?: float|null,
     *     recebido_em?: string|null,
     *     numero_cheque?: string|null,
     *     plano_conta_id?: int|null,
     *     caixa_conta_id?: int|null,
     *     multa?: float,
     *     grupo?: array{juros_editado?: bool, multa_editada?: bool, desconto_editado?: bool, acrescimo_editado?: bool, valor_editado?: bool}
     * }  $opcoes
     * @return array{ok: int, total: float, parciais: int}
     */
    public function baixarMuitas(array $contaIds, int $formaPagamentoId, array $opcoes = []): array
    {
        $ids = collect($contaIds)
            ->map(fn ($id): int => (int) $id)
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($ids === []) {
            throw new InvalidArgumentException('Nenhuma conta selecionada para baixar.');
        }

        $forma = FormaPagamento::query()
            ->whereKey($formaPagamentoId)
            ->where('ativo', true)
            ->first();

        if (! $forma) {
            throw new InvalidArgumentException('Meio de pagamento inválido ou inativo.');
        }

        $hoje = ErpTimezone::toLocal()->toDateString();
        $movimentaCaixa = $this->formaMovimentaCaixa($forma);
        $caixaContaId = null;

        if ($movimentaCaixa) {
            $selecionada = (int) ($opcoes['caixa_conta_id'] ?? 0);
            $caixaContaId = CaixaConta::resolverDestinoLivroCaixa(
                $selecionada > 0 ? $selecionada : null,
                (int) ($forma->conta_destino_id ?? 0) ?: null,
            );
            app(CaixaAbertoGuard::class)->assertPodeLancarNaConta($caixaContaId);
        } else {
            // Baixa sem livro ainda é operação financeira: exige CAIXA GERAL aberto.
            app(CaixaAbertoGuard::class)->assertEmpresaOperacional();
        }

        $recebidoEm = trim((string) ($opcoes['recebido_em'] ?? ''));
        if ($recebidoEm === '' || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $recebidoEm)) {
            $recebidoEm = $hoje;
        }

        $percJuros = round((float) ($opcoes['perc_juros'] ?? 0), 4);
        $jurosInformado = round((float) ($opcoes['juros'] ?? 0), 2);
        $multaInformada = round((float) ($opcoes['multa'] ?? 0), 2);
        $percDesconto = round((float) ($opcoes['perc_desconto'] ?? 0), 4);
        $descontoInformado = round((float) ($opcoes['desconto'] ?? 0), 2);
        $percAcrescimo = round((float) ($opcoes['perc_acrescimo'] ?? 0), 4);
        $acrescimoInformado = round((float) ($opcoes['acrescimo'] ?? 0), 2);
        $valorInformado = array_key_exists('valor_recebido', $opcoes) && $opcoes['valor_recebido'] !== null
            ? round((float) $opcoes['valor_recebido'], 2)
            : null;
        $numeroCheque = trim((string) ($opcoes['numero_cheque'] ?? ''));
        $personalizada = count($ids) === 1 && $valorInformado !== null;
        $grupo = is_array($opcoes['grupo'] ?? null) ? $opcoes['grupo'] : null;
        $planoContaId = filled($opcoes['plano_conta_id'] ?? null) ? (int) $opcoes['plano_conta_id'] : null;
        $planoNome = null;
        $canhoto = is_array($opcoes['cartao_canhoto'] ?? null) ? $opcoes['cartao_canhoto'] : null;
        $cartaoValorCobrado = array_key_exists('cartao_valor_cobrado', $opcoes)
            ? round((float) $opcoes['cartao_valor_cobrado'], 2)
            : null;

        if ($planoContaId) {
            $plano = PlanoConta::query()
                ->whereKey($planoContaId)
                ->where('ativo', true)
                ->where('dc', 'C')
                ->first();

            if (! $plano) {
                throw new InvalidArgumentException('Plano de contas inválido.');
            }

            $planoNome = mb_substr(mb_strtoupper((string) $plano->descricao, 'UTF-8'), 0, 120);
        }

        $ok = 0;
        $total = 0.0;
        $parciais = 0;

        DB::transaction(function () use (
            $ids,
            $forma,
            $recebidoEm,
            $movimentaCaixa,
            $caixaContaId,
            $percJuros,
            $jurosInformado,
            $multaInformada,
            $percDesconto,
            $descontoInformado,
            $percAcrescimo,
            $acrescimoInformado,
            $valorInformado,
            $numeroCheque,
            $personalizada,
            $grupo,
            $planoContaId,
            $planoNome,
            $canhoto,
            $cartaoValorCobrado,
            &$ok,
            &$total,
            &$parciais,
        ): void {
            $contas = ContaReceber::query()
                ->whereIn('id', $ids)
                ->lockForUpdate()
                ->get();

            $rateio = is_array($grupo)
                ? $this->ratearGrupo(
                    $contas,
                    $recebidoEm,
                    $jurosInformado,
                    $multaInformada,
                    $descontoInformado,
                    $acrescimoInformado,
                    (float) ($valorInformado ?? 0),
                    is_array($grupo) ? $grupo : [],
                )
                : null;

            foreach ($contas as $conta) {
                $item = is_array($rateio) ? ($rateio[(int) $conta->id] ?? null) : null;

                if (is_array($rateio)) {
                    if (! is_array($item)) {
                        continue;
                    }

                    $informada = true;
                    $juros = $item['juros'];
                    $desconto = $item['desconto'];
                    $acrescimo = $item['acrescimo'];
                    $percJ = $item['perc_juros'];
                    $percD = $item['perc_desconto'];
                    $multa = $item['multa'];
                    $valorAReceber = $item['valor_a_receber'];
                    $valorRecebido = $item['valor_recebido'];
                } elseif ($personalizada) {
                    $informada = true;
                    $saldo = round((float) $conta->saldo, 2);

                    if ($saldo <= 0) {
                        continue;
                    }

                    $juros = $jurosInformado;
                    $desconto = $descontoInformado;
                    $acrescimo = $acrescimoInformado;
                    $percJ = $percJuros;
                    $percD = $percDesconto;
                    $percA = $percAcrescimo;
                    $multa = round((float) $conta->multa, 2) > 0.009
                        ? 0.0
                        : $multaInformada;

                    if ($juros <= 0 && $percJ > 0) {
                        $juros = round($saldo * ($percJ / 100), 2);
                    }

                    $saldoComJuros = round($saldo + $juros + $multa, 2);

                    if ($desconto <= 0 && $percD > 0) {
                        $desconto = round($saldoComJuros * ($percD / 100), 2);
                    }

                    if ($acrescimo <= 0 && $percA > 0) {
                        $acrescimo = round($saldoComJuros * ($percA / 100), 2);
                    }

                    $desconto = min($desconto, $saldoComJuros);
                    $acrescimo = max(0, $acrescimo);
                    // Principal intacto: acréscimo só entra no valor a receber/caixa, não no valor do título.
                    $valorAReceber = round(max(0, $saldoComJuros - $desconto + $acrescimo), 2);
                    $valorRecebido = $valorInformado ?? $valorAReceber;

                    if ($valorRecebido <= 0) {
                        throw new InvalidArgumentException('Informe o valor recebido.');
                    }

                    if ($valorRecebido > $valorAReceber + 0.009) {
                        throw new InvalidArgumentException('Valor recebido maior que o saldo.');
                    }
                } else {
                    $informada = false;
                    $jurosAntes = round((float) $conta->juros, 2);
                    $multa = ContaReceberJurosCarteira::calcularMulta($conta, \Carbon\Carbon::parse($recebidoEm));
                    $conta->multa = round((float) $conta->multa + $multa, 2);
                    ContaReceberJurosCarteira::aplicarNaConta($conta, \Carbon\Carbon::parse($recebidoEm));
                    $conta->save();

                    $saldo = round((float) $conta->saldo, 2);

                    if ($saldo <= 0) {
                        continue;
                    }

                    $juros = round(max(0, (float) $conta->juros - $jurosAntes), 2);
                    $desconto = 0.0;
                    $acrescimo = 0.0;
                    $percJ = 0.0;
                    $percD = 0.0;
                    $valorAReceber = $saldo;
                    $valorRecebido = $saldo;
                }

                $this->registrarPagamento(
                    $conta,
                    (int) $forma->id,
                    $recebidoEm,
                    $juros,
                    $desconto,
                    $percJ,
                    $percD,
                    $valorRecebido,
                    $numeroCheque !== '' ? $numeroCheque : null,
                    $movimentaCaixa ? $caixaContaId : null,
                    $planoContaId,
                    $multa,
                );

                $conta->juros = round((float) $conta->juros + ($informada ? $juros : 0), 2);
                $conta->multa = round((float) $conta->multa + ($informada ? $multa : 0), 2);
                $conta->desconto = round((float) $conta->desconto + ($informada ? $desconto : 0), 2);
                $conta->valor_recebido = round((float) $conta->valor_recebido + $valorRecebido, 2);
                $conta->recebido_em = $recebidoEm;

                // Canhoto/taxa só em pagamento NOVO (título ainda não era cartão).
                if (is_array($canhoto) && ! $this->contaJaEhCartaoExistente($conta)) {
                    $this->aplicarCanhotoTaxaNaConta($conta, $canhoto, $cartaoValorCobrado, $valorRecebido);
                }

                if ($informada && $acrescimo > 0.009) {
                    $this->registrarAcrescimoNoHistorico($conta, $acrescimo);
                }

                $conta->save();

                if ($movimentaCaixa && $caixaContaId) {
                    $this->lancarEntradaCaixa(
                        valor: $valorRecebido,
                        data: $recebidoEm,
                        documento: (string) ($conta->documento ?: $conta->numero ?: ('CR-'.$conta->id)),
                        historico: 'Recebimento conta a receber #'.($conta->numero ?: $conta->id),
                        caixaContaId: $caixaContaId,
                        empresaId: $conta->empresa_id ? (int) $conta->empresa_id : null,
                        planoContaId: $planoContaId,
                        planoNome: $planoNome,
                    );
                }

                $ok++;
                $total += $valorRecebido;

                if ($valorRecebido + 0.009 < $valorAReceber) {
                    $parciais++;
                }
            }
        });

        return [
            'ok' => $ok,
            'total' => round($total, 2),
            'parciais' => $parciais,
        ];
    }

    /**
     * Reparte juros, multa, desconto, acréscimo e valor do formulário entre os títulos do grupo.
     * O que não foi editado continua com a sugestão de cada título.
     *
     * @param  \Illuminate\Support\Collection<int, ContaReceber>  $contas
     * @param  array{juros_editado?: bool, multa_editada?: bool, desconto_editado?: bool, acrescimo_editado?: bool, valor_editado?: bool}  $flags
     * @return array<int, array{juros: float, multa: float, desconto: float, acrescimo: float, perc_juros: float, perc_desconto: float, valor_a_receber: float, valor_recebido: float}>
     */
    private function ratearGrupo(
        $contas,
        string $recebidoEm,
        float $jurosTotal,
        float $multaTotal,
        float $descontoTotal,
        float $acrescimoTotal,
        float $valorTotal,
        array $flags,
    ): array {
        $data = \Carbon\Carbon::parse($recebidoEm);
        $linhas = [];

        foreach ($contas as $conta) {
            $saldo = round((float) $conta->saldo, 2);
            if ($saldo <= 0) {
                continue;
            }

            $podeMulta = round((float) $conta->multa, 2) <= 0.009;
            $linhas[] = [
                'id' => (int) $conta->id,
                'saldo' => $saldo,
                'juros' => ContaReceberJurosCarteira::jurosAdicional($conta, $data),
                'multa' => $podeMulta ? ContaReceberJurosCarteira::calcularMulta($conta, $data) : 0.0,
                'peso_multa' => $podeMulta ? $saldo : 0.0,
            ];
        }

        if ($linhas === []) {
            return [];
        }

        if (! empty($flags['juros_editado'])) {
            $this->distribuirProporcional($linhas, 'juros', $jurosTotal, 'saldo');
        }

        if (! empty($flags['multa_editada'])) {
            $this->distribuirProporcional($linhas, 'multa', $multaTotal, 'peso_multa');
        }

        foreach ($linhas as $i => $linha) {
            $base = round($linha['saldo'] + $linha['juros'] + $linha['multa'], 2);
            $linhas[$i]['base'] = $base;
            $linhas[$i]['desconto'] = 0.0;
            $linhas[$i]['acrescimo'] = 0.0;
        }

        if (! empty($flags['desconto_editado'])) {
            $this->distribuirProporcional($linhas, 'desconto', $descontoTotal, 'base');
            foreach ($linhas as $i => $linha) {
                $linhas[$i]['desconto'] = round(min((float) $linha['desconto'], (float) $linha['base']), 2);
            }
        }

        if (! empty($flags['acrescimo_editado'])) {
            $this->distribuirProporcional($linhas, 'acrescimo', $acrescimoTotal, 'base');
            foreach ($linhas as $i => $linha) {
                $linhas[$i]['acrescimo'] = round(max(0, (float) $linha['acrescimo']), 2);
            }
        }

        $somaDevido = 0.0;
        foreach ($linhas as $i => $linha) {
            $devido = round(max(0, (float) $linha['base'] - (float) $linha['desconto'] + (float) $linha['acrescimo']), 2);
            $linhas[$i]['devido'] = $devido;
            $somaDevido = round($somaDevido + $devido, 2);
        }

        if (! empty($flags['valor_editado'])) {
            if ($valorTotal <= 0) {
                throw new InvalidArgumentException('Informe o valor recebido.');
            }

            if ($valorTotal > $somaDevido + 0.009) {
                throw new InvalidArgumentException('Valor recebido maior que o saldo.');
            }

            $this->distribuirProporcional($linhas, 'valor', $valorTotal, 'devido');
            foreach ($linhas as $i => $linha) {
                $linhas[$i]['valor'] = round(min((float) $linha['valor'], (float) $linha['devido']), 2);
            }

            $falta = round($valorTotal - array_sum(array_map(fn (array $linha): float => (float) $linha['valor'], $linhas)), 2);
            if ($falta > 0) {
                foreach ($linhas as $i => $linha) {
                    $espaco = round((float) $linha['devido'] - (float) $linha['valor'], 2);
                    if ($espaco <= 0) {
                        continue;
                    }

                    $add = min($espaco, $falta);
                    $linhas[$i]['valor'] = round((float) $linha['valor'] + $add, 2);
                    $falta = round($falta - $add, 2);
                    if ($falta <= 0) {
                        break;
                    }
                }
            }
        } else {
            foreach ($linhas as $i => $linha) {
                $linhas[$i]['valor'] = $linha['devido'];
            }
        }

        $saida = [];
        foreach ($linhas as $linha) {
            if ((float) $linha['valor'] <= 0) {
                continue;
            }

            $saida[(int) $linha['id']] = [
                'juros' => round((float) $linha['juros'], 2),
                'multa' => round((float) $linha['multa'], 2),
                'desconto' => round((float) $linha['desconto'], 2),
                'acrescimo' => round((float) $linha['acrescimo'], 2),
                'perc_juros' => (float) $linha['saldo'] > 0 ? round(((float) $linha['juros'] / (float) $linha['saldo']) * 100, 4) : 0.0,
                'perc_desconto' => (float) $linha['base'] > 0 ? round(((float) $linha['desconto'] / (float) $linha['base']) * 100, 4) : 0.0,
                'valor_a_receber' => (float) $linha['devido'],
                'valor_recebido' => round((float) $linha['valor'], 2),
            ];
        }

        if ($saida === []) {
            throw new InvalidArgumentException('Informe o valor recebido.');
        }

        return $saida;
    }

    /**
     * @param  list<array<string, mixed>>  $linhas
     */
    private function distribuirProporcional(array &$linhas, string $campo, float $total, string $peso): void
    {
        $total = round(max(0, $total), 2);

        foreach ($linhas as $i => $linha) {
            $linhas[$i][$campo] = 0.0;
        }

        $indices = [];
        $pesoTotal = 0.0;
        foreach ($linhas as $i => $linha) {
            $p = round((float) ($linha[$peso] ?? 0), 2);
            if ($p > 0) {
                $indices[] = $i;
                $pesoTotal = round($pesoTotal + $p, 2);
            }
        }

        if ($indices === [] || $total <= 0 || $pesoTotal <= 0) {
            return;
        }

        $acumulado = 0.0;
        $ultimo = $indices[array_key_last($indices)];
        foreach ($indices as $i) {
            if ($i === $ultimo) {
                $linhas[$i][$campo] = round(max(0, $total - $acumulado), 2);
            } else {
                $parte = round($total * ((float) $linhas[$i][$peso] / $pesoTotal), 2);
                $linhas[$i][$campo] = $parte;
                $acumulado = round($acumulado + $parte, 2);
            }
        }
    }

    private function registrarPagamento(
        ContaReceber $conta,
        int $formaPagamentoId,
        string $data,
        float $juros,
        float $desconto,
        float $percJuros,
        float $percDesconto,
        float $valorRecebido,
        ?string $numeroCheque,
        ?int $caixaContaId,
        ?int $planoContaId = null,
        float $multa = 0,
    ): void {
        $max = (int) ContaReceberPagamento::query()->max('codigo_legado');

        ContaReceberPagamento::query()->create([
            'codigo_legado' => max($max + 1, 1),
            'conta_receber_id' => (int) $conta->id,
            'data' => $data,
            'valor_parcela' => round((float) $conta->valor, 2),
            'perc_juros' => $percJuros,
            'juros' => $juros,
            'multa' => round($multa, 2),
            'perc_desconto' => $percDesconto,
            'desconto' => $desconto,
            'valor_recebido' => $valorRecebido,
            'forma_pagamento_id' => $formaPagamentoId,
            'caixa_conta_id' => $caixaContaId,
            'plano_conta_id' => $planoContaId,
            'numero_cheque' => $numeroCheque,
            'cliente_id' => $conta->cliente_id,
        ]);
    }

    private function lancarCaixa(
        float $valor,
        string $data,
        string $documento,
        string $historico,
        ?int $caixaContaId,
        ?int $empresaId = null,
        bool $saida = false,
        ?int $planoContaId = null,
        ?string $planoNome = null,
    ): void {
        static $caixaTabelaOk = null;
        static $caixaTemEmpresaId = null;
        $caixaTabela = (new CaixaLancamento)->getTable();
        $caixaTabelaOk ??= Schema::hasTable($caixaTabela);

        if (! $caixaTabelaOk || $valor <= 0) {
            return;
        }

        $empresaId = $empresaId ?? \App\Support\Erp\ErpContext::currentEmpresaId();
        app(CaixaAbertoGuard::class)->assertPodeLancarNaConta(
            $caixaContaId ? (int) $caixaContaId : null,
            $empresaId ? (int) $empresaId : null,
        );

        $payload = [
            'codigo' => CaixaLancamento::nextCodigo(),
            'emissao' => $data,
            'documento' => mb_substr($documento, 0, 40),
            'historico' => mb_substr($historico, 0, 180),
            'plano_contas' => $planoNome,
            'plano_conta_id' => $planoContaId,
            'caixa_conta_id' => $caixaContaId,
            'entrada' => $saida ? 0 : $valor,
            'saida' => $saida ? $valor : 0,
        ];

        $caixaTemEmpresaId ??= Schema::hasColumn($caixaTabela, 'empresa_id');

        if ($caixaTemEmpresaId) {
            $payload['empresa_id'] = $empresaId;
        }

        CaixaLancamento::query()->create($payload);
    }

    private function lancarEntradaCaixa(
        float $valor,
        string $data,
        string $documento,
        string $historico,
        ?int $caixaContaId,
        ?int $empresaId = null,
        ?int $planoContaId = null,
        ?string $planoNome = null,
    ): void {
        $this->lancarCaixa($valor, $data, $documento, $historico, $caixaContaId, $empresaId, false, $planoContaId, $planoNome);
    }

    /**
     * Registra entrada no Livro Caixa (ex.: baixa à vista / faturamento FV).
     */
    public function registrarEntradaCaixa(
        float $valor,
        string $data,
        string $documento,
        string $historico,
        ?int $caixaContaId,
        ?int $empresaId = null,
        ?int $planoContaId = null,
        ?string $planoNome = null,
    ): void {
        $this->lancarEntradaCaixa($valor, $data, $documento, $historico, $caixaContaId, $empresaId, $planoContaId, $planoNome);
    }

    /**
     * Registra saída no Livro Caixa (estorno de entrada do faturamento FV).
     */
    public function registrarSaidaCaixa(
        float $valor,
        string $data,
        string $documento,
        string $historico,
        ?int $caixaContaId,
        ?int $empresaId = null,
        ?int $planoContaId = null,
        ?string $planoNome = null,
    ): void {
        $this->lancarCaixa($valor, $data, $documento, $historico, $caixaContaId, $empresaId, true, $planoContaId, $planoNome);
    }

    public function mapFormaConta(FormaPagamento $forma): string
    {
        $tipo = mb_strtolower(trim((string) ($forma->tipo ?? '')), 'UTF-8');
        $descricao = mb_strtoupper(trim((string) ($forma->descricao ?? '')), 'UTF-8');

        return match (true) {
            $tipo === 'pix' || str_contains($descricao, 'PIX') => ContaReceber::FORMA_PIX,
            $tipo === 'cheque' || str_contains($descricao, 'CHEQUE') => ContaReceber::FORMA_CHEQUE,
            $tipo === 'boleto' || str_contains($descricao, 'BOLETO') => ContaReceber::FORMA_BOLETO,
            $tipo === 'crediario'
                || str_contains($descricao, 'CREDI')
                || str_contains($descricao, 'PRAZO')
                || str_contains($descricao, 'CARTEIRA') => ContaReceber::FORMA_CARTEIRA,
            in_array($tipo, ['cartao_debito', 'cartao_credito', 'tef'], true)
                || str_contains($descricao, 'CART')
                || str_contains($descricao, 'TEF')
                || str_contains($descricao, 'POS') => ContaReceber::FORMA_CARTAO,
            // Dinheiro / depósito / demais à vista → dinheiro (aparece no gráfico)
            $tipo === 'dinheiro'
                || str_contains($descricao, 'DINHEIRO')
                || str_contains($descricao, 'ESPÉCIE')
                || str_contains($descricao, 'ESPECIE') => 'dinheiro',
            $tipo === 'deposito' || str_contains($descricao, 'DEPOSIT') => 'deposito',
            default => ContaReceber::FORMA_CARTEIRA,
        };
    }

    private function contaJaEhCartaoExistente(ContaReceber $conta): bool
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
     * Acréscimo (manual e/ou repasse de taxa) no histórico — principal do título intacto.
     */
    private function registrarAcrescimoNoHistorico(ContaReceber $conta, float $acrescimo): void
    {
        $acrescimo = round(max(0, $acrescimo), 2);
        if ($acrescimo <= 0.009) {
            return;
        }

        $fragmento = 'ACRESCIMO R$ '.number_format($acrescimo, 2, ',', '.');
        $historico = trim((string) ($conta->historico ?? ''));
        if ($historico !== '' && str_contains($historico, $fragmento)) {
            return;
        }

        $conta->historico = mb_substr(
            $historico !== '' ? $historico.' | '.$fragmento : $fragmento,
            0,
            500,
        );
    }

    /**
     * Grava canhoto/taxa no título (pagamento novo). Não altera valor/juros/desconto/parcial.
     * Repasse fica só no histórico (separado da dívida).
     *
     * @param  array<string, mixed>  $canhoto
     */
    private function aplicarCanhotoTaxaNaConta(
        ContaReceber $conta,
        array $canhoto,
        ?float $valorCobrado,
        float $valorRecebido,
    ): void {
        $dias = is_array($canhoto['dias'] ?? null) ? $canhoto['dias'] : [];
        $n = count($dias);
        $parcelaLabel = $n > 1 ? '1/'.$n : '1/1';

        $conta->cartao_nsu = filled($canhoto['nsu'] ?? null) ? (string) $canhoto['nsu'] : $conta->cartao_nsu;
        $conta->cartao_autorizacao = filled($canhoto['autorizacao'] ?? null) ? (string) $canhoto['autorizacao'] : $conta->cartao_autorizacao;
        $conta->cartao_maquininha = filled($canhoto['maquininha'] ?? null) ? (string) $canhoto['maquininha'] : $conta->cartao_maquininha;
        $conta->cartao_bandeira = filled($canhoto['bandeira'] ?? null) ? (string) $canhoto['bandeira'] : $conta->cartao_bandeira;
        $conta->cartao_parcela = $parcelaLabel;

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
                $repasse = (float) ($taxaSnap['repasse_valor'] ?? $valorTaxa);
                $extra[] = 'REPASSE R$ '.number_format($repasse, 2, ',', '.');
                if ($valorCobrado !== null && $valorCobrado > $valorRecebido + 0.009) {
                    $extra[] = 'COBRADO R$ '.number_format($valorCobrado, 2, ',', '.');
                }
            }
        }

        if ($extra === []) {
            return;
        }

        $historico = trim((string) ($conta->historico ?? ''));
        $fragmento = 'BAIXA POS | '.implode(' ', $extra);
        $conta->historico = mb_substr(
            $historico !== '' ? $historico.' | '.$fragmento : $fragmento,
            0,
            500,
        );
    }

    private function rotuloCaixa(CaixaConta $caixa): string
    {
        $codigo = trim((string) ($caixa->codigo ?? ''));
        $nome = mb_strtoupper(trim((string) ($caixa->nome ?? '')), 'UTF-8');

        if ($codigo !== '' && $nome !== '') {
            return $codigo.' — '.$nome;
        }

        return $nome !== '' ? $nome : ($codigo !== '' ? $codigo : '—');
    }
}

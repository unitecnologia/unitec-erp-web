<?php

namespace App\Support\TikTokShop;

use App\Models\ContaReceber;
use App\Models\LojaVirtual;
use App\Models\LojaVirtualTiktok;
use App\Models\LojaVirtualTiktokRepasse as Repasse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * TikTok Shop - Etapa 5.1: consulta e armazenamento dos repasses financeiros (statements).
 *
 * Endpoints vigentes (Brasil incluido; "Applicable for all regions' sellers", dados a partir de 2023-07-01):
 * - GET /finance/202309/statements                                   lista os repasses (1 por dia, 00:00 UTC), com
 *                                                                    status de pagamento (PAID/PROCESSING/FAILED);
 * - GET /finance/202501/statements/{id}/statement_transactions       transacoes do repasse (pedido, ajuste, reserva).
 *   A versao 202309 das transacoes foi desativada em 2025-07-01. Escopo: seller.finance.info.
 * O Get Payments (202605) NAO e usado: o status/id/data do pagamento ja vem no repasse e a disponibilidade dele no
 * Brasil nao esta confirmada.
 *
 * Regras:
 * - Somente leitura da API e gravacao local. NAO baixa titulo, NAO estorna, NAO lanca no Livro Caixa.
 * - Roda dentro da rotina de 1 minuto, mas so consulta a cada `repasses_intervalo_minutos` (3 h) por loja, e so
 *   com loja TikTok conectada. Sem trabalho represado, o intervalo e sempre o cheio.
 * - Incremental: pede so repasses gerados depois do ultimo guardado e, enquanto existir repasse nao pago, desde o
 *   mais antigo deles (a mesma requisicao atualiza o status de todos). Sem repasse pendente e antes do proximo
 *   repasse esperado (ultimo + 24 h) nem faz a requisicao.
 * - As transacoes de cada repasse sao baixadas uma unica vez (paginas de 100); se a rodada acabar no meio, retoma
 *   da pagina seguinte. Sem duplicidade: UNIQUE(loja, repasse) e UNIQUE(repasse, transacao) com upsert.
 * - Ajustes/reembolsos posteriores: pedido que aparece em repasse mais novo que o do seu ORDER fica marcado em
 *   `ajuste_posterior`. Os valores sao guardados com os sinais da TikTok; `valor_liquido` (settlement_amount) e o
 *   oficial e nunca e recalculado.
 */
final class TiktokRepassesService
{
    public const TABELA_ITENS = 'loja_virtual_tiktok_repasse_itens';

    private const API_LISTA = '/finance/202309/statements';

    private const API_TRANSACOES = '/finance/202501/statements/%s/statement_transactions';

    private const ESCOPO = 'seller.finance.info';

    private const UM_DIA = 86400;

    public function __construct(private readonly TiktokApiClient $cliente) {}

    /**
     * Rotina da loja (chamada a cada minuto). Fora do intervalo ou sem loja conectada: nenhuma requisicao.
     *
     * @return array{ok: bool, message: string, data: array<string, int>}
     */
    public function processar(LojaVirtual $loja, bool $forcar = false): array
    {
        $resumo = ['novidades' => 0, 'atualizados' => 0, 'itens' => 0, 'requisicoes' => 0, 'represado' => 0, 'reconferir' => 0, 'removidos' => 0];

        if (! Repasse::tabelaExiste()) {
            return $this->resposta(true, $resumo);
        }

        $vinculo = $loja->tiktok;

        if (! $vinculo || $vinculo->status !== LojaVirtualTiktok::STATUS_CONECTADA || blank($vinculo->shop_id)) {
            return $this->resposta(true, $resumo);
        }

        $gate = 'tiktok:repasses:gate:'.$loja->getKey();

        if (! $forcar && Cache::has($gate)) {
            return $this->resposta(true, $resumo);
        }

        $concedidos = array_values(array_map('strval', (array) $vinculo->granted_scopes));

        if ($concedidos !== [] && ! in_array(self::ESCOPO, $concedidos, true)) {
            Cache::put($gate, 1, now()->addMinutes($this->minutos('repasses_espera_erro_minutos', 30)));

            return $this->resposta(false, $resumo, 'O app TikTok não tem o escopo financeiro ('.self::ESCOPO.') para consultar os repasses. Selecione-o no Partner Center e conecte a loja novamente.');
        }

        $trava = Cache::lock('tiktok:repasses:'.$loja->getKey(), 600);

        if (! $trava->get()) {
            return $this->resposta(true, $resumo);
        }

        try {
            $max = max(3, (int) config('tiktok.repasses_max_requisicoes', 25));

            $erro = $this->listar($loja, $vinculo, $resumo, $max, $forcar);

            if ($erro === null) {
                $erro = $this->baixarTransacoes($loja, $vinculo, $resumo, $max);
            }

            $this->revincular($loja);

            if ($erro !== null) {
                $espera = $this->minutos('repasses_espera_erro_minutos', 30);
            } elseif ($resumo['represado'] > 0) {
                $espera = $this->minutos('repasses_intervalo_represado_minutos', 10);
            } else {
                $espera = $this->minutos('repasses_intervalo_minutos', 180);
            }

            Cache::put($gate, 1, now()->addMinutes($espera));

            return $this->resposta($erro === null, $resumo, $erro);
        } finally {
            $trava->release();
        }
    }

    /**
     * Lista os repasses novos e atualiza os pendentes. Retorna a mensagem de erro (ou null).
     *
     * @param  array<string, int>  $resumo
     */
    private function listar(LojaVirtual $loja, LojaVirtualTiktok $vinculo, array &$resumo, int $max, bool $forcar): ?string
    {
        $agora = time();
        $ultimo = (int) Repasse::query()->where('loja_virtual_id', $loja->getKey())->max('statement_time');

        $pendente = Repasse::query()
            ->where('loja_virtual_id', $loja->getKey())
            ->where(function ($q): void {
                $q->whereNull('status_pagamento')->orWhere('status_pagamento', '<>', Repasse::PAGO);
            })
            ->where('statement_time', '>=', $agora - max(1, (int) config('tiktok.repasses_acompanhar_dias', 60)) * self::UM_DIA)
            ->min('statement_time');

        // O proximo repasse so existe 24 h depois do ultimo: sem pendente e antes disso, nao ha o que perguntar.
        if (! $forcar && $pendente === null && $ultimo > 0 && $agora < $ultimo + self::UM_DIA) {
            return null;
        }

        $desde = $ultimo > 0
            ? $ultimo + 1
            : $agora - max(1, (int) config('tiktok.repasses_janela_inicial_dias', 30)) * self::UM_DIA;

        if ($pendente !== null) {
            $desde = min($desde, (int) $pendente);
        }

        $token = '';

        do {
            if ($resumo['requisicoes'] >= $max) {
                $resumo['represado']++;

                return null;
            }

            $query = [
                'sort_field' => 'statement_time',
                'sort_order' => 'ASC',
                'page_size' => 100,
                'statement_time_ge' => $desde,
            ];

            if ($token !== '') {
                $query['page_token'] = $token;
            }

            $r = $this->cliente->executar($vinculo, 'GET', self::API_LISTA, $query);
            $resumo['requisicoes']++;

            if (! $r['ok']) {
                return $this->mensagemErro($r, 'Falha ao consultar os repasses');
            }

            foreach ((array) ($r['data']['statements'] ?? []) as $statement) {
                if (is_array($statement)) {
                    $this->gravarRepasse($loja, $statement, $resumo);
                }
            }

            $token = (string) ($r['data']['next_page_token'] ?? '');
        } while ($token !== '');

        return null;
    }

    /**
     * Baixa as transacoes dos repasses que ainda nao as tem completas.
     *
     * @param  array<string, int>  $resumo
     */
    private function baixarTransacoes(LojaVirtual $loja, LojaVirtualTiktok $vinculo, array &$resumo, int $max): ?string
    {
        $repasses = Repasse::query()
            ->where('loja_virtual_id', $loja->getKey())
            ->whereNull('itens_completos_em')
            ->orderByRaw('CASE WHEN ultimo_erro IS NULL THEN 0 ELSE 1 END')
            ->orderBy('statement_time')
            ->limit(30)
            ->get();

        foreach ($repasses as $repasse) {
            $r = $this->baixarTransacoesDoRepasse($loja, $vinculo, $repasse, $resumo, $max);

            if ($r === 'represado') {
                $resumo['represado']++;

                return null;
            }

            if (is_array($r)) { // falha
                if ($r['transitorio']) {
                    return $r['message'];
                }
                // Falha definitiva deste repasse: fica registrada nele e segue para os demais.
            }
        }

        return null;
    }

    /**
     * @param  array<string, int>  $resumo
     * @return 'ok'|'represado'|array{message: string, transitorio: bool}
     */
    private function baixarTransacoesDoRepasse(LojaVirtual $loja, LojaVirtualTiktok $vinculo, Repasse $repasse, array &$resumo, int $max): string|array
    {
        $chavePagina = 'tiktok:repasses:pagina:'.$repasse->getKey();
        $token = (string) Cache::get($chavePagina, '');
        $primeira = $token === '';
        $chaveVistos = 'tiktok:repasses:vistos:'.$repasse->getKey();

        // Reconferencia (repasse que ja tinha transacoes, ex.: virou PAID): guarda as chaves vistas nesta passada para
        // remover depois as que a TikTok nao devolveu mais (valores definitivos), sem duplicar nada.
        if ($primeira) {
            Cache::forget($chaveVistos);
            $vistos = DB::table(self::TABELA_ITENS)->where('repasse_id', $repasse->getKey())->exists() ? [] : null;
        } else {
            $vistos = Cache::get($chaveVistos); // retomada: sem a lista, nao remove nada
        }

        do {
            if ($resumo['requisicoes'] >= $max) {
                if ($token !== '') {
                    Cache::put($chavePagina, $token, now()->addDay());

                    if (is_array($vistos)) {
                        Cache::put($chaveVistos, $vistos, now()->addDay());
                    }
                }

                return 'represado';
            }

            $query = ['sort_field' => 'order_create_time', 'sort_order' => 'ASC', 'page_size' => 100];

            if ($token !== '') {
                $query['page_token'] = $token;
            }

            $r = $this->cliente->executar($vinculo, 'GET', sprintf(self::API_TRANSACOES, rawurlencode((string) $repasse->statement_id)), $query);
            $resumo['requisicoes']++;

            if (! $r['ok']) {
                Cache::forget($chaveVistos);
                Cache::forget($chavePagina); // token pode ter expirado: recomeca (upsert nao duplica)
                $mensagem = $this->mensagemErro($r, 'Falha ao consultar as transações do repasse '.$repasse->statement_id);
                $repasse->forceFill(['ultimo_erro' => mb_substr($mensagem, 0, 255)])->save();

                return ['message' => $mensagem, 'transitorio' => (bool) $r['transitorio']];
            }

            $dados = $r['data'];

            if ($primeira) {
                $primeira = false;
                $repasse->forceFill([
                    'valor_reserva' => $this->dinheiro($dados['total_reserve_amount'] ?? null),
                    'valor_a_pagar' => isset($dados['payable_amount']) && is_numeric($dados['payable_amount']) ? $this->dinheiro($dados['payable_amount']) : null,
                    'itens_total' => isset($dados['total_count']) && is_numeric($dados['total_count']) ? (int) $dados['total_count'] : $repasse->itens_total,
                ])->save();
            }

            $transacoes = array_values(array_filter((array) ($dados['transactions'] ?? []), 'is_array'));
            $chaves = $this->gravarTransacoes($loja, $repasse, $transacoes);
            $resumo['itens'] += count($chaves);

            if (is_array($vistos)) {
                $vistos = array_values(array_unique(array_merge($vistos, $chaves)));
            }

            $token = (string) ($dados['next_page_token'] ?? '');
        } while ($token !== '');

        Cache::forget($chavePagina);
        Cache::forget($chaveVistos);

        if (is_array($vistos)) {
            $resumo['removidos'] += $this->removerNaoVistas($repasse, $vistos);
        }

        $repasse->forceFill([
            'itens_gravados' => (int) DB::table(self::TABELA_ITENS)->where('repasse_id', $repasse->getKey())->count(),
            'itens_completos_em' => now(),
            'consultado_em' => now(),
            'ultimo_erro' => null,
        ])->save();

        $this->marcarAjustesPosteriores($repasse);

        return 'ok';
    }

    /**
     * @param  array<string, mixed>  $s
     * @param  array<string, int>  $resumo
     */
    private function gravarRepasse(LojaVirtual $loja, array $s, array &$resumo): void
    {
        $id = trim((string) ($s['id'] ?? ''));

        if ($id === '') {
            return;
        }

        $repasse = Repasse::query()->firstOrNew(['loja_virtual_id' => $loja->getKey(), 'statement_id' => $id]);
        $novo = ! $repasse->exists;
        $statusAnterior = $novo ? null : (string) $repasse->status_pagamento;

        $status = mb_strtoupper(trim((string) ($s['payment_status'] ?? '')));
        $pagoTs = (int) ($s['payment_time'] ?? 0);

        $repasse->fill([
            'statement_time' => (int) ($s['statement_time'] ?? 0),
            'moeda' => mb_substr(mb_strtoupper(trim((string) ($s['currency'] ?? 'BRL'))) ?: 'BRL', 0, 3),
            'status_pagamento' => $status !== '' ? mb_substr($status, 0, 15) : null,
            'payment_id' => ($s['payment_id'] ?? '') !== '' ? mb_substr((string) $s['payment_id'], 0, 40) : null,
            'pago_em' => $pagoTs > 0 ? $this->data($pagoTs) : null,
            'valor_receita' => $this->dinheiro($s['revenue_amount'] ?? null),
            'valor_taxas' => $this->dinheiro($s['fee_amount'] ?? null),
            'valor_frete' => $this->dinheiro($s['shipping_cost_amount'] ?? null),
            'valor_ajustes' => $this->dinheiro($s['adjustment_amount'] ?? null),
            'valor_liquido' => $this->dinheiro($s['settlement_amount'] ?? null),
        ]);

        if ($novo) {
            $repasse->consultado_em = now();
            $repasse->save();
            $resumo['novidades']++;

            return;
        }

        // Virou PAID (de PROCESSING, FAILED ou sem status): os valores definitivos so valem agora. Reabre a baixa das
        // transacoes UMA vez; depois de completa e paga, o repasse nunca mais e consultado (sai da lista de pendentes
        // e de `itens_completos_em IS NULL`). Recomeca da primeira pagina; o upsert nao duplica.
        if ($statusAnterior !== Repasse::PAGO && $repasse->status_pagamento === Repasse::PAGO) {
            $repasse->itens_completos_em = null;
            Cache::forget('tiktok:repasses:pagina:'.$repasse->getKey());
            Cache::forget('tiktok:repasses:vistos:'.$repasse->getKey());
            $resumo['reconferir']++;
        }

        if ($repasse->isDirty()) {
            $repasse->consultado_em = now();
            $repasse->save();
            $resumo['atualizados']++;
        }
    }

    /**
     * Grava (upsert) as transacoes de uma pagina e retorna as chaves processadas.
     *
     * @param  list<array<string, mixed>>  $transacoes
     * @return list<string>
     */
    private function gravarTransacoes(LojaVirtual $loja, Repasse $repasse, array $transacoes): array
    {
        if ($transacoes === []) {
            return [];
        }

        $pedidos = [];

        foreach ($transacoes as $t) {
            $pedido = $this->pedidoDaTransacao($t);

            if ($pedido !== '') {
                $pedidos[$pedido] = true;
            }
        }

        $vinculos = $this->vinculosDosPedidos((int) $loja->getKey(), array_keys($pedidos));
        $agora = now()->format('Y-m-d H:i:s');
        $linhas = [];

        foreach ($transacoes as $t) {
            $linha = $this->linha($t, $repasse, $loja, $agora);
            $v = $vinculos[$linha['tiktok_order_id']] ?? null;
            $linha['forca_vendas_order_id'] = $v['order'] ?? null;
            $linha['conta_receber_id'] = $v['conta'] ?? null;
            $linhas[$linha['chave']] = $linha; // mesma chave na pagina: vale a ultima
        }

        $atualizar = array_values(array_diff(array_keys(reset($linhas)), ['repasse_id', 'chave', 'ajuste_posterior', 'created_at']));

        foreach (array_chunk(array_values($linhas), 100) as $bloco) {
            DB::table(self::TABELA_ITENS)->upsert($bloco, ['repasse_id', 'chave'], $atualizar);
        }

        return array_map('strval', array_keys($linhas));
    }

    /**
     * Apos reconferir um repasse que ja tinha transacoes (virou PAID), remove as que a TikTok nao devolveu mais:
     * o que fica e exatamente o definitivo. So roda com a passada completa e a lista de chaves vistas integra.
     *
     * @param  list<string>  $vistos
     */
    private function removerNaoVistas(Repasse $repasse, array $vistos): int
    {
        if ($vistos === []) {
            return 0; // resposta vazia: nunca apaga tudo por causa de uma passada sem dados
        }

        $vistos = array_flip(array_map('strval', $vistos));
        $remover = [];

        foreach (DB::table(self::TABELA_ITENS)->where('repasse_id', $repasse->getKey())->pluck('chave', 'id') as $id => $chave) {
            if (! isset($vistos[(string) $chave])) {
                $remover[] = (int) $id;
            }
        }

        foreach (array_chunk($remover, 500) as $bloco) {
            DB::table(self::TABELA_ITENS)->whereIn('id', $bloco)->delete();
        }

        return count($remover);
    }

    /**
     * @param  array<string, mixed>  $t
     * @return array<string, mixed>
     */
    private function linha(array $t, Repasse $repasse, LojaVirtual $loja, string $agora): array
    {
        $tipo = mb_strtoupper(trim((string) ($t['type'] ?? '')));
        $pedido = $this->pedidoDaTransacao($t);

        if ($tipo === '') {
            $tipo = 'ORDER';
        }

        $receita = (array) ($t['revenue_breakdown'] ?? []);
        $frete = (array) ($t['shipping_cost_breakdown'] ?? []);
        $fee = (array) ($t['fee_tax_breakdown']['fee'] ?? []);
        $tax = (array) ($t['fee_tax_breakdown']['tax'] ?? []);
        $suplReceita = (array) ($t['supplementary_component'] ?? []);

        $comissao = 0.0;

        foreach (['platform_commission_amount', 'affiliate_commission_amount', 'affiliate_partner_commission_amount', 'affiliate_ads_commission_amount'] as $k) {
            $comissao += $this->dinheiro($fee[$k] ?? null);
        }

        $id = trim((string) ($t['id'] ?? ''));
        $chave = $id !== '' && strlen($id) <= 64
            ? $id
            : sha1(implode('|', [$tipo, $pedido, (string) ($t['adjustment_id'] ?? ''), (string) ($t['reserve_id'] ?? ''), (string) ($t['order_create_time'] ?? ''), $id]));

        $criacao = (int) ($t['order_create_time'] ?? 0);
        $liberacao = (int) ($t['estimated_release_time'] ?? 0);
        $reservaStatus = mb_strtoupper(trim((string) ($t['reserve_status'] ?? '')));

        return [
            'repasse_id' => $repasse->getKey(),
            'loja_virtual_id' => $loja->getKey(),
            'chave' => $chave,
            'tipo' => mb_substr($tipo, 0, 60),
            'tiktok_order_id' => $pedido !== '' ? mb_substr($pedido, 0, 40) : null,
            'pedido_em' => $criacao > 0 ? $this->data($criacao) : null,
            'ajuste_id' => ($t['adjustment_id'] ?? '') !== '' ? mb_substr((string) $t['adjustment_id'], 0, 40) : null,
            'reserva_id' => ($t['reserve_id'] ?? '') !== '' ? mb_substr((string) $t['reserve_id'], 0, 40) : null,
            'reserva_status' => $reservaStatus !== '' ? mb_substr($reservaStatus, 0, 15) : null,
            'reserva_liberacao_em' => $liberacao > 0 ? $this->data($liberacao) : null,
            'forca_vendas_order_id' => null,
            'conta_receber_id' => null,
            'ajuste_posterior' => false,
            'valor_bruto' => $this->dinheiro($receita['subtotal_before_discount_amount'] ?? null),
            'valor_desconto' => $this->dinheiro($receita['seller_discount_amount'] ?? null),
            'valor_desconto_plataforma' => $this->dinheiro($suplReceita['platform_discount_amount'] ?? null),
            // Reembolso liquido da receita: itens devolvidos (negativo) mais o desconto do lojista devolvido.
            'valor_reembolso' => round($this->dinheiro($receita['refund_subtotal_before_discount_amount'] ?? null) + $this->dinheiro($receita['seller_discount_refund_amount'] ?? null), 2),
            'valor_receita' => $this->dinheiro($t['revenue_amount'] ?? null),
            'valor_frete' => $this->dinheiro($t['shipping_cost_amount'] ?? null),
            'valor_comissao' => round($comissao, 2),
            'valor_taxa_item' => $this->dinheiro($fee['fee_per_item_sold_amount'] ?? null),
            'valor_taxas' => $this->dinheiro($t['fee_tax_amount'] ?? null),
            'valor_ajuste' => $this->dinheiro($t['adjustment_amount'] ?? null),
            'valor_reserva' => $this->dinheiro($t['reserve_amount'] ?? null),
            'valor_liquido' => $this->dinheiro($t['settlement_amount'] ?? null),
            'detalhe' => $this->detalhe($fee, $tax, $frete),
            'created_at' => $agora,
            'updated_at' => $agora,
        ];
    }

    /**
     * Somente os componentes diferentes de zero (taxas, impostos, frete) em JSON curto.
     *
     * @param  array<string, mixed>  $fee
     * @param  array<string, mixed>  $tax
     * @param  array<string, mixed>  $frete
     */
    private function detalhe(array $fee, array $tax, array $frete): ?string
    {
        $naoZero = function (array $itens): array {
            $saida = [];

            foreach ($itens as $chave => $valor) {
                if (is_scalar($valor) && is_numeric($valor) && abs((float) $valor) > 0.0) {
                    $saida[(string) $chave] = round((float) $valor, 2);
                }
            }

            return $saida;
        };

        $complementoFrete = (array) ($frete['supplementary_component'] ?? []);
        unset($frete['supplementary_component']);

        $detalhe = array_filter([
            'taxas' => $naoZero($fee),
            'impostos' => $naoZero($tax),
            'frete' => $naoZero($frete),
            'frete_complemento' => $naoZero($complementoFrete),
        ]);

        return $detalhe === [] ? null : (string) json_encode($detalhe, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @param  array<string, mixed>  $t */
    private function pedidoDaTransacao(array $t): string
    {
        foreach (['order_id', 'adjustment_order_id', 'associated_order_id'] as $campo) {
            $valor = trim((string) ($t[$campo] ?? ''));

            if ($valor !== '') {
                return $valor;
            }
        }

        return '';
    }

    /**
     * Pedido do Monitor e titulo do Contas a Receber (forma TikTok, documento FV-{id}) de cada pedido TikTok.
     * Duas consultas por pagina, so leitura.
     *
     * @param  list<string>  $tiktokOrderIds
     * @return array<string, array{order: int, conta: int|null}>
     */
    private function vinculosDosPedidos(int $lojaId, array $tiktokOrderIds): array
    {
        if ($tiktokOrderIds === []) {
            return [];
        }

        $saida = [];
        $porDocumento = [];

        foreach (array_chunk($tiktokOrderIds, 500) as $bloco) {
            $pedidos = DB::table('forca_vendas_orders')
                ->where('loja_virtual_id', $lojaId)
                ->whereIn('tiktok_order_id', $bloco)
                ->pluck('id', 'tiktok_order_id');

            foreach ($pedidos as $tiktokId => $orderId) {
                $saida[(string) $tiktokId] = ['order' => (int) $orderId, 'conta' => null];
                $porDocumento['FV-'.(int) $orderId] = (string) $tiktokId;
            }
        }

        foreach (array_chunk(array_keys($porDocumento), 500) as $bloco) {
            // Menor id vence (parcelas "FV-n/x" nao existem para TikTok: titulo unico por pedido).
            $contas = DB::table('contas_receber')
                ->whereIn('documento', $bloco)
                ->where('forma', ContaReceber::FORMA_TIKTOK)
                ->orderByDesc('id')
                ->pluck('id', 'documento');

            foreach ($contas as $documento => $contaId) {
                $saida[$porDocumento[(string) $documento]]['conta'] = (int) $contaId;
            }
        }

        return $saida;
    }

    /**
     * Itens ainda sem titulo (pedido que so foi faturado depois, por exemplo): tenta vincular de novo, com limite
     * por rodada e so nos itens recentes.
     */
    private function revincular(LojaVirtual $loja): void
    {
        $limite = now()->subDays(60);

        $itens = DB::table(self::TABELA_ITENS)
            ->where('loja_virtual_id', $loja->getKey())
            ->whereNull('conta_receber_id')
            ->whereNotNull('tiktok_order_id')
            ->where('created_at', '>=', $limite)
            ->orderByDesc('id')
            ->limit(500)
            ->get(['id', 'tiktok_order_id']);

        if ($itens->isEmpty()) {
            return;
        }

        $vinculos = $this->vinculosDosPedidos((int) $loja->getKey(), $itens->pluck('tiktok_order_id')->unique()->map(static fn ($v): string => (string) $v)->values()->all());

        foreach ($itens as $item) {
            $v = $vinculos[(string) $item->tiktok_order_id] ?? null;

            if ($v === null) {
                continue;
            }

            DB::table(self::TABELA_ITENS)->where('id', $item->id)->update([
                'forca_vendas_order_id' => $v['order'],
                'conta_receber_id' => $v['conta'],
            ]);
        }
    }

    /**
     * Marca como ajuste posterior o item (ajuste, reembolso, nova movimentacao) de pedido que ja tinha sido liquidado
     * (tipo ORDER) em repasse mais antigo. A reserva nao conta: liberar reserva nao e ajuste do pedido.
     */
    private function marcarAjustesPosteriores(Repasse $repasse): void
    {
        $pedidos = DB::table(self::TABELA_ITENS)
            ->where('repasse_id', $repasse->getKey())
            ->whereNotNull('tiktok_order_id')
            ->distinct()
            ->pluck('tiktok_order_id');

        foreach ($pedidos->chunk(500) as $bloco) {
            $ids = DB::table(self::TABELA_ITENS.' as i')
                ->where('i.loja_virtual_id', $repasse->loja_virtual_id)
                ->whereIn('i.tiktok_order_id', $bloco->all())
                ->where('i.tipo', '<>', 'RESERVE')
                ->where('i.ajuste_posterior', false)
                ->whereExists(function ($q) use ($repasse): void {
                    $q->selectRaw('1')
                        ->from(self::TABELA_ITENS.' as a')
                        ->join('loja_virtual_tiktok_repasses as r', 'r.id', '=', 'a.repasse_id')
                        ->whereColumn('a.tiktok_order_id', 'i.tiktok_order_id')
                        ->where('a.loja_virtual_id', $repasse->loja_virtual_id)
                        ->where('a.tipo', 'ORDER')
                        ->whereColumn('a.repasse_id', '<>', 'i.repasse_id')
                        ->whereRaw('r.statement_time < (SELECT r2.statement_time FROM loja_virtual_tiktok_repasses r2 WHERE r2.id = i.repasse_id)');
                })
                ->pluck('i.id');

            foreach ($ids->chunk(500) as $parte) {
                DB::table(self::TABELA_ITENS)->whereIn('id', $parte->all())->update(['ajuste_posterior' => true]);
            }
        }
    }

    private function dinheiro(mixed $valor): float
    {
        return is_numeric($valor) ? round((float) $valor, 2) : 0.0;
    }

    private function data(int $timestamp): string
    {
        return Carbon::createFromTimestamp($timestamp)->setTimezone((string) config('app.timezone', 'UTC'))->format('Y-m-d H:i:s');
    }

    private function minutos(string $chave, int $padrao): int
    {
        return max(1, (int) config('tiktok.'.$chave, $padrao));
    }

    /**
     * @param  array{message?: string, codigo?: int, http?: int}  $r
     */
    private function mensagemErro(array $r, string $prefixo): string
    {
        return $prefixo.': '.mb_substr((string) ($r['message'] ?? 'erro desconhecido'), 0, 200);
    }

    /**
     * @param  array<string, int>  $resumo
     * @return array{ok: bool, message: string, data: array<string, int>}
     */
    private function resposta(bool $ok, array $resumo, ?string $erro = null): array
    {
        if ($erro !== null) {
            return ['ok' => false, 'message' => $erro, 'data' => $resumo];
        }

        $partes = [];

        if ($resumo['novidades'] > 0) {
            $partes[] = $resumo['novidades'].' repasse(s) novo(s)';
        }

        if ($resumo['atualizados'] > 0) {
            $partes[] = $resumo['atualizados'].' atualizado(s)';
        }

        if ($resumo['itens'] > 0) {
            $partes[] = $resumo['itens'].' transação(ões)';
        }

        if ($resumo['reconferir'] > 0) {
            $partes[] = $resumo['reconferir'].' pago(s) reconferido(s)';
        }

        if ($resumo['removidos'] > 0) {
            $partes[] = $resumo['removidos'].' transação(ões) obsoleta(s) removida(s)';
        }

        if ($resumo['represado'] > 0) {
            $partes[] = 'continua na próxima rodada';
        }

        return [
            'ok' => $ok,
            'message' => $partes === [] ? 'Repasses em dia.' : 'Repasses: '.implode(', ', $partes).'.',
            'data' => $resumo,
        ];
    }
}

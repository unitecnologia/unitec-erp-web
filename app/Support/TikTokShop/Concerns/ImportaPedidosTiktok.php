<?php

namespace App\Support\TikTokShop\Concerns;

use App\Models\Empresa;
use App\Models\ForcaVendasOrder;
use App\Models\FormaPagamento;
use App\Models\LojaVirtual;
use App\Models\LojaVirtualProduto;
use App\Models\LojaVirtualTiktok;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\Person;
use App\Models\User;
use App\Support\Erp\ConsumidorFinalGuard;
use App\Support\Erp\ErpTimezone;
use App\Support\ForcaVendas\ForcaVendasFaturamentoService;
use App\Support\TikTokShop\TiktokCompradorService;
use App\Support\TikTokShop\TiktokFinanceiroCadastro;
use App\Support\TikTokShop\TiktokPacoteRegistro;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * TikTok Shop — Etapa 3: importação de pedidos para o Monitor de Pedidos (forca_vendas_orders) existente.
 *
 * Usado por LojaVirtualTiktokProdutosService (usa o mesmo cliente de API, reservas e vínculo SKU ↔ produto).
 *
 * API (Order 202309): POST /order/202309/orders/search (escopo seller.order.info), filtro update_time_ge, ordenado por
 * update_time ASC, até 100 por página. A resposta já traz os pedidos completos (inclusive line_items), então uma
 * rodada sem novidade custa UMA requisição e nenhuma consulta de detalhe.
 *
 * - Elegíveis: ON_HOLD, AWAITING_SHIPMENT, PARTIALLY_SHIPPING, AWAITING_COLLECTION, IN_TRANSIT, DELIVERED e
 *   COMPLETED. UNPAID (pagamento não concluído) espera; CANCELLED nunca é importado, só cancela o que já existe.
 * - Cada linha de line_items é UMA unidade (a API não tem quantidade): agrupa por SKU e preço.
 * - Produto pelo vínculo já existente (loja_virtual_produtos.externo_sku_id; seller_sku só se for inequívoco).
 * - Duplicidade: UNIQUE(loja_virtual_id, tiktok_order_id) + uuid determinístico; pedido que não mudou é ignorado.
 * - Reserva no depósito da Loja Virtual; falha de reserva ou item sem vínculo viram pendência visível no Monitor.
 * - Cursor (update_time) só avança depois de processar os resultados; qualquer falha o mantém antes do pedido afetado.
 * - Faturamento continua manual (Monitor). Cancelado antes de faturar libera a reserva; depois, só sinaliza.
 *
 * Requer na classe: $this->cliente (TiktokApiClient), $this->reservas (EstoqueReservaService), vinculoPronto(),
 * sucesso() e falha().
 */
trait ImportaPedidosTiktok
{
    private const PEDIDOS_API = '/order/202309/orders/search';

    /** Pagamento aceito na TikTok. UNPAID fica de fora; CANCELLED só cancela pedido já importado. */
    private const PEDIDOS_ESTADOS_IMPORTAVEIS = [
        'ON_HOLD', 'AWAITING_SHIPMENT', 'PARTIALLY_SHIPPING', 'AWAITING_COLLECTION', 'IN_TRANSIT', 'DELIVERED', 'COMPLETED',
    ];

    /** Folga (segundos) ao reler a partir do cursor: reler é inofensivo (pedido igual é ignorado), perder não. */
    private const PEDIDOS_SOBREPOSICAO = 120;

    private const PEDIDOS_RETENTATIVAS = 50;

    // ------------------------------------------------------------------ rotina (a cada minuto)

    /**
     * Importa os pedidos novos/alterados da loja desde a última rodada e tenta resolver as pendências locais
     * (reserva e vínculo). Não depende de haver produtos vinculados para consultar a TikTok.
     *
     * @return array{ok: bool, message: string, data: array<string, mixed>}
     */
    public function importarPedidos(LojaVirtual $loja): array
    {
        $vinculo = $this->vinculoPronto($loja);

        if (is_string($vinculo)) {
            return $this->falha($vinculo);
        }

        $concedidos = array_values(array_map('strval', (array) $vinculo->granted_scopes));

        if ($concedidos !== [] && array_intersect(['seller.order.info', 'seller.fs.order&fufillment.management'], $concedidos) === []) {
            return $this->falha('O app TikTok não tem o escopo de pedidos (seller.order.info). Selecione-o no Partner Center e conecte a loja novamente.');
        }

        $trava = Cache::lock('tiktok:pedidos:'.$loja->getKey(), 300);

        if (! $trava->get()) {
            return $this->sucesso('Importação de pedidos já em andamento.', ['novidades' => 0]);
        }

        try {
            $resumo = ['novidades' => 0, 'importados' => 0, 'atualizados' => 0, 'cancelados' => 0, 'pendencias' => 0, 'conferir' => 0, 'erros' => 0];

            $this->garantirCadastroFinanceiroTiktok();
            $erroApi = $this->consultarPedidosTiktok($loja, $vinculo, $resumo);
            $this->reprocessarPendenciasTiktok($loja, $resumo);
            $this->reprocessarCompradoresTiktok($loja, $resumo);

            if ($erroApi !== null) {
                return ['ok' => false, 'message' => $erroApi, 'data' => $resumo];
            }

            return $this->sucesso($this->mensagemPedidos($resumo), $resumo);
        } finally {
            $trava->release();
        }
    }

    /**
     * @param  array<string, int>  $resumo
     * @return string|null mensagem de erro da consulta (null = consulta concluída ou adiada)
     */
    private function consultarPedidosTiktok(LojaVirtual $loja, LojaVirtualTiktok $vinculo, array &$resumo): ?string
    {
        $espera = 'tiktok:pedidos:espera:'.$loja->getKey();

        if (Cache::has($espera)) {
            return null; // falha recente na consulta: aguarda antes de pedir de novo
        }

        $inicio = now()->getTimestamp();
        $cursor = $this->cursorPedidosTiktok($loja);
        $ge = max(0, $cursor - self::PEDIDOS_SOBREPOSICAO);
        $maxPaginas = max(1, (int) config('tiktok.pedidos_max_paginas', 10));
        $token = '';
        $paginas = 0;
        $processado = null; // maior update_time tratado com sucesso
        $falhaMin = null; // menor update_time de pedido que falhou

        do {
            $query = ['page_size' => '100', 'sort_field' => 'update_time', 'sort_order' => 'ASC'];

            if ($token !== '') {
                $query['page_token'] = $token;
            }

            $r = $this->cliente->executar($vinculo, 'POST', self::PEDIDOS_API, $query, ['update_time_ge' => $ge]);

            if (! $r['ok']) {
                Cache::put($espera, 1, now()->addMinutes(max(1, (int) config('tiktok.pedidos_espera_erro_minutos', 3))));
                $this->gravarCursorPedidosTiktok($loja, $cursor, $inicio, false, $processado, $falhaMin);

                return $r['message'];
            }

            $pedidos = array_values(array_filter((array) ($r['data']['orders'] ?? []), 'is_array'));
            $ids = array_values(array_filter(array_map(static fn (array $p): string => (string) ($p['id'] ?? ''), $pedidos), static fn (string $id): bool => $id !== ''));
            $existentes = $ids === []
                ? collect()
                : ForcaVendasOrder::query()->where('loja_virtual_id', $loja->getKey())->whereIn('tiktok_order_id', $ids)->get()->keyBy('tiktok_order_id');

            foreach ($pedidos as $p) {
                $atualizadoEm = (int) ($p['update_time'] ?? 0);

                try {
                    $resultado = $this->processarPedidoTiktok($loja, $p, $existentes->get((string) ($p['id'] ?? '')));
                    $this->contarPedidoTiktok($resumo, $resultado);
                    $processado = max((int) $processado, $atualizadoEm);

                    // Pacotes (ids e logística) guardados para a futura expedição: sem requisição extra, só pedido alterado.
                    if (in_array($resultado, ['importado', 'importado_pendencia', 'sem_vinculo', 'atualizado', 'conferir'], true)) {
                        TiktokPacoteRegistro::gravar((int) $loja->getKey(), $p, ($existentes->get((string) ($p['id'] ?? ''))?->getKey()));
                    }
                } catch (\Throwable $e) {
                    $resumo['erros']++;
                    $falhaMin = min($falhaMin ?? PHP_INT_MAX, $atualizadoEm > 0 ? $atualizadoEm : $cursor + 1);
                    Log::warning('tiktok.pedido.falhou', [
                        'loja_virtual_id' => $loja->getKey(),
                        'tiktok_order_id' => (string) ($p['id'] ?? ''),
                        'erro' => Str::limit($e->getMessage(), 200, ''),
                    ]);
                }
            }

            $token = (string) ($r['data']['next_page_token'] ?? '');
            $paginas++;
        } while ($token !== '' && $paginas < $maxPaginas);

        $this->gravarCursorPedidosTiktok($loja, $cursor, $inicio, $token === '', $processado, $falhaMin);

        return null;
    }

    /**
     * Avança o cursor só até onde tudo foi processado com segurança: o início da rodada se leu tudo sem falha;
     * senão o último pedido tratado, nunca além do primeiro que falhou. Nunca recua.
     */
    private function gravarCursorPedidosTiktok(LojaVirtual $loja, int $cursor, int $inicio, bool $completo, ?int $processado, ?int $falhaMin): void
    {
        $novo = $completo ? $inicio : ($processado ?? $cursor);

        if ($falhaMin !== null) {
            $novo = min($novo, $falhaMin - 1);
        }

        Cache::put(self::chaveCursorPedidosTiktok($loja), max($cursor, $novo), now()->addDays(30));
    }

    private function cursorPedidosTiktok(LojaVirtual $loja): int
    {
        $guardado = Cache::get(self::chaveCursorPedidosTiktok($loja));

        if (is_numeric($guardado) && (int) $guardado > 0) {
            return (int) $guardado;
        }

        // Sem cursor em cache: parte do último pedido que o banco conhece (menos 1 h) ou da janela inicial.
        $conhecido = (int) ForcaVendasOrder::query()->where('loja_virtual_id', $loja->getKey())->max('tiktok_atualizado_em');

        if ($conhecido > 0) {
            return max(0, $conhecido - 3600);
        }

        return now()->getTimestamp() - max(1, (int) config('tiktok.pedidos_janela_inicial_dias', 7)) * 86400;
    }

    private static function chaveCursorPedidosTiktok(LojaVirtual $loja): string
    {
        return 'tiktok:pedidos:cursor:'.$loja->getKey();
    }

    /**
     * @param  array<string, mixed>  $p  pedido como veio da API
     */
    private function processarPedidoTiktok(LojaVirtual $loja, array $p, ?ForcaVendasOrder $existente): string
    {
        $id = trim((string) ($p['id'] ?? ''));
        $estado = strtoupper(trim((string) ($p['status'] ?? '')));
        $atualizadoEm = (int) ($p['update_time'] ?? 0);

        if ($id === '') {
            return 'ignorado';
        }

        if ($existente !== null && $atualizadoEm > 0 && (int) $existente->tiktok_atualizado_em >= $atualizadoEm) {
            return 'sem_mudanca';
        }

        if ($estado === 'CANCELLED') {
            return $existente !== null ? $this->cancelarPedidoTiktok($existente, $atualizadoEm) : 'ignorado';
        }

        if (! in_array($estado, self::PEDIDOS_ESTADOS_IMPORTAVEIS, true)) {
            return 'ignorado';
        }

        if ($existente === null) {
            return $this->importarPedidoTiktok($loja, $p);
        }

        if ($existente->integracao_pendencia === ForcaVendasOrder::PENDENCIA_SEM_VINCULO) {
            return $this->importarPedidoTiktok($loja, $p, $existente);
        }

        return $this->atualizarPedidoTiktok($existente, $p);
    }

    // ------------------------------------------------------------------ importação

    /**
     * Cria o pedido (DAV + itens + registro no Monitor) e reserva o estoque. Sem vínculo de SKU para todos os
     * itens, o pedido NÃO é montado pela metade: fica no Monitor como pendência e é refeito sozinho quando
     * os produtos forem vinculados.
     *
     * @param  array<string, mixed>  $p
     * @return string importado | importado_pendencia | sem_vinculo | ignorado
     */
    private function importarPedidoTiktok(LojaVirtual $loja, array $p, ?ForcaVendasOrder $existente = null): string
    {
        $enxuto = $this->enxugarPedidoTiktok($p);
        $itens = $this->itensPedidoTiktok($enxuto);

        if ($itens === []) {
            return 'ignorado'; // nenhuma linha ativa (tudo cancelado)
        }

        $semVinculo = $this->vincularItensTiktok($loja, $itens);
        $valores = $this->valoresPedidoTiktok($enxuto, $itens);
        $subtotal = $valores['subtotal'];
        $criadoEm = Carbon::createFromTimestamp((int) ($enxuto['create_time'] ?: ($enxuto['update_time'] ?: now()->getTimestamp())));
        $nomeComprador = trim((string) (($enxuto['comprador']['nome_fiscal'] ?? '') !== '' ? $enxuto['comprador']['nome_fiscal'] : ($enxuto['comprador']['nome'] ?? '')));
        $identificacao = Str::limit('TikTok #'.$enxuto['id'].($this->nomeUtilizavel($nomeComprador) ? ' — '.$nomeComprador : ''), 60, '');

        $base = [
            'uuid' => $existente?->uuid ?? $this->uuidPedidoTiktok($loja, (string) $enxuto['id']),
            'empresa_id' => (int) $loja->empresa_id,
            'loja_virtual_id' => (int) $loja->getKey(),
            'tiktok_order_id' => (string) $enxuto['id'],
            'tiktok_atualizado_em' => (int) $enxuto['update_time'],
            'tipo' => ForcaVendasOrder::TIPO_PEDIDO,
            'identificacao' => $identificacao,
            'client_created_at' => $criadoEm,
            'received_at' => $existente?->received_at ?? now(),
        ];

        $payloadBase = [
            'origem' => 'tiktok_shop',
            'tiktok_order_id' => (string) $enxuto['id'],
            'loja_virtual_id' => (int) $loja->getKey(),
            'loja_nome' => (string) $loja->nome,
            'tiktok_status' => (string) $enxuto['status'],
            'qtd_linhas' => (int) array_sum(array_column($itens, 'quantidade')),
            'valores' => $valores,
            'tiktok_pedido' => $enxuto,
        ];

        if ($semVinculo !== []) {
            $mensagem = 'Itens sem vínculo de SKU: '.implode(', ', array_slice($semVinculo, 0, 5)).(count($semVinculo) > 5 ? '…' : '').'.';

            // Sem mudança desde a última tentativa: não regrava a cada minuto.
            if ($existente !== null && $existente->integracao_pendencia === ForcaVendasOrder::PENDENCIA_SEM_VINCULO && (string) $existente->erro === $mensagem) {
                $existente->forceFill(['tiktok_atualizado_em' => (int) $enxuto['update_time']])->save();

                return 'sem_vinculo';
            }

            ($existente ?? new ForcaVendasOrder())->forceFill($base + [
                'cliente_id' => null,
                'pedido_id' => null,
                'total' => $valores['total'],
                'status' => ForcaVendasOrder::STATUS_ERRO,
                'situacao' => ForcaVendasOrder::SITUACAO_PENDENTE,
                'erro' => $mensagem,
                'integracao_pendencia' => ForcaVendasOrder::PENDENCIA_SEM_VINCULO,
                'payload' => $payloadBase + ['cliente_nome' => $nomeComprador !== '' ? $nomeComprador : 'Comprador TikTok Shop', 'pendencia_msg' => $mensagem],
            ])->save();

            return 'sem_vinculo';
        }

        $reservou = true;

        DB::transaction(function () use ($loja, $existente, $enxuto, $itens, $valores, $criadoEm, $base, $payloadBase, &$reservou): void {
            $comprador = $this->resolverCompradorTiktok($enxuto);
            $cliente = $comprador['person'];
            $momento = ErpTimezone::toLocal($criadoEm);
            $forma = $this->formaPagamentoTiktok();

            $pedido = Pedido::query()->create([
                'numero' => Pedido::nextNumero(),
                'data' => $momento->toDateString(),
                'hora' => $momento->format('H:i:s'),
                'cliente_id' => $cliente->id,
                'vendedor_id' => null,
                'subtotal' => $valores['subtotal'],
                'percentual_desconto' => 0,
                'desconto_valor' => $valores['desconto'],
                'forma_pagamento' => 'TikTok Shop',
                'validade_dias' => 0,
                'observacoes' => 'Pedido TikTok Shop #'.$enxuto['id'],
                'total' => $valores['total'],
                'status' => Pedido::STATUS_ABERTO,
                'plataforma' => 'tiktok',
            ]);

            foreach ($itens as $i => $item) {
                PedidoItem::query()->create([
                    'pedido_id' => $pedido->id,
                    'item' => $i + 1,
                    'product_id' => (int) $item['product_id'],
                    'product_grade_id' => null,
                    'quantidade' => (float) $item['quantidade'],
                    'preco_unitario' => (float) $item['preco'],
                    'total' => (float) $item['total'],
                    'desconto' => 0,
                    'descricao' => $item['nome'] !== '' ? Str::limit($item['nome'], 250, '') : null,
                ]);
            }

            $fv = $existente ?? new ForcaVendasOrder();
            $fv->forceFill($base + [
                'cliente_id' => $cliente->id,
                'pedido_id' => $pedido->id,
                'total' => $valores['total'],
                'status' => ForcaVendasOrder::STATUS_IMPORTADO,
                'situacao' => ForcaVendasOrder::SITUACAO_PENDENTE,
                'erro' => null,
                // Divergência de valores não é código de pendência: vive em payload.valores.divergencia e bloqueia
                // o faturamento mesmo que reserva/vínculo mudem de estado.
                'integracao_pendencia' => null,
                'payload' => $payloadBase + $forma + [
                    'tipo' => ForcaVendasOrder::TIPO_PEDIDO,
                    'cliente_id' => $cliente->id,
                    'comprador_nfe' => TiktokCompradorService::estado($cliente, TiktokCompradorService::notaExigida($enxuto['nota_fiscal'] ?? '')),
                    'created_at' => $criadoEm->toIso8601String(),
                    'itens' => array_map(static fn (array $item): array => [
                        'product_id' => (int) $item['product_id'],
                        'sku' => $item['seller_sku'],
                        'tiktok_sku_id' => $item['sku_id'],
                        'descricao' => $item['nome'],
                        'quantidade' => (float) $item['quantidade'],
                        'preco_unitario' => (float) $item['preco'],
                        'total' => (float) $item['total'],
                    ], $itens),
                ],
            ])->save();

            $reservou = $this->reservarPedidoTiktok($loja, $fv, $pedido);
        });

        return $reservou ? 'importado' : 'importado_pendencia';
    }

    /**
     * Reserva o estoque no depósito da Loja Virtual. Tudo ou nada (savepoint): falha não deixa reserva pela
     * metade; o pedido permanece e a pendência fica visível no Monitor (e é retentada a cada rodada).
     *
     * @return bool true = reservado (ou já estava reservado)
     */
    private function reservarPedidoTiktok(LojaVirtual $loja, ForcaVendasOrder $fv, Pedido $pedido): bool
    {
        $mensagem = null;

        try {
            $usuario = User::query()->where('empresa_id', $loja->empresa_id)->where('ativo', true)->orderBy('id')->first();

            if (! $usuario instanceof User) {
                throw new \RuntimeException('Nenhum usuário ativo na empresa para registrar a reserva.');
            }

            // Agendador não tem sessão: a política de estoque negativo vem da empresa da loja, não do contexto de login.
            $empresa = Empresa::query()->find((int) $loja->empresa_id);

            if (! $empresa instanceof Empresa) {
                throw new \RuntimeException('Empresa da Loja Virtual não encontrada para validar o estoque.');
            }

            DB::transaction(fn () => $this->reservas->reservarPedido($fv, $pedido, $usuario, $loja->estoque_id ? (int) $loja->estoque_id : null, $empresa));
        } catch (\Throwable $e) {
            $mensagem = Str::limit(trim($e->getMessage()) !== '' ? trim($e->getMessage()) : 'Falha ao reservar o estoque.', 240, '');
        }

        $payload = is_array($fv->payload) ? $fv->payload : [];

        if ($mensagem === null) {
            if ($fv->integracao_pendencia === ForcaVendasOrder::PENDENCIA_RESERVA) {
                unset($payload['pendencia_msg']);
                $fv->forceFill(['integracao_pendencia' => null, 'payload' => $payload])->save();
            }

            return true;
        }

        // Mesma falha da tentativa anterior: não regrava a cada minuto.
        if ($fv->integracao_pendencia !== ForcaVendasOrder::PENDENCIA_RESERVA || ($payload['pendencia_msg'] ?? null) !== $mensagem) {
            $payload['pendencia_msg'] = $mensagem;
            $fv->forceFill(['integracao_pendencia' => ForcaVendasOrder::PENDENCIA_RESERVA, 'payload' => $payload])->save();
        }

        return false;
    }

    /**
     * Pedido já importado que mudou de estado na TikTok (ex.: enviado): só atualiza o controle. Se a quantidade
     * de itens mudou (cancelamento parcial), sinaliza para conferência — o DAV não é reescrito sozinho.
     *
     * @param  array<string, mixed>  $p
     */
    private function atualizarPedidoTiktok(ForcaVendasOrder $existente, array $p): string
    {
        $enxuto = $this->enxugarPedidoTiktok($p);
        $linhas = (int) array_sum(array_column($this->itensPedidoTiktok($enxuto), 'quantidade'));
        $payload = is_array($existente->payload) ? $existente->payload : [];
        $antes = (int) ($payload['qtd_linhas'] ?? $linhas);
        $campos = ['tiktok_atualizado_em' => (int) $enxuto['update_time']];
        $resultado = 'atualizado';

        $payload['tiktok_status'] = (string) $enxuto['status'];

        if ($linhas !== $antes && $existente->situacao !== ForcaVendasOrder::SITUACAO_CANCELADO) {
            $payload['qtd_linhas'] = $linhas;
            $payload['pendencia_msg'] = 'A quantidade de itens mudou na TikTok (de '.$antes.' para '.$linhas.'). Confira o pedido.';

            if (blank($existente->integracao_pendencia)) {
                $campos['integracao_pendencia'] = ForcaVendasOrder::PENDENCIA_CONFERIR;
            }

            $resultado = 'conferir';
        } elseif (is_array($payload['valores'] ?? null) && $existente->situacao !== ForcaVendasOrder::SITUACAO_CANCELADO) {
            // Mesmas linhas: confere se os valores mudaram na TikTok depois da importação (o DAV não é reescrito).
            $novos = $this->valoresPedidoTiktok($enxuto, $this->itensPedidoTiktok($enxuto));
            $gravados = $payload['valores'];
            $mudou = round(abs((float) $novos['total'] - (float) ($gravados['total'] ?? 0)), 2) > 0.05
                || round(abs((float) $novos['desconto'] - (float) ($gravados['desconto'] ?? 0)), 2) > 0.05;

            if ($mudou) {
                $gravados['divergencia'] = 'Os valores do pedido mudaram na TikTok depois da importação (total R$ '
                    .number_format((float) ($gravados['total'] ?? 0), 2, ',', '.').' → R$ '.number_format((float) $novos['total'], 2, ',', '.')
                    .'). O pedido do ERP não foi alterado. Faturamento bloqueado até conferir.';
                $payload['valores'] = $gravados;
                $resultado = 'conferir';
            } else {
                $payload['valores'] = $novos; // também libera o bloqueio se a API passou a fechar os valores
            }
        }

        // Saiu de ON_HOLD (ou mudou na TikTok) e ainda não foi faturado: atualiza o comprador com os dados liberados.
        $this->sincronizarCompradorTiktok($existente, $enxuto, $payload, $campos);

        $existente->forceFill($campos + ['payload' => $payload])->save();

        return $resultado;
    }

    // ------------------------------------------------------------------ cancelamento

    /**
     * Antes do faturamento: cancela o pedido e libera a reserva (mesmo caminho do cancelamento do Monitor).
     * Depois do faturamento: nada é estornado; apenas sinaliza para conferência manual.
     */
    private function cancelarPedidoTiktok(ForcaVendasOrder $existente, int $atualizadoEm): string
    {
        if ($existente->situacao === ForcaVendasOrder::SITUACAO_CANCELADO) {
            $existente->forceFill(['tiktok_atualizado_em' => $atualizadoEm])->save();

            return 'sem_mudanca';
        }

        $payload = is_array($existente->payload) ? $existente->payload : [];
        $payload['tiktok_status'] = 'CANCELLED';

        if ($existente->venda_id || $existente->situacao === ForcaVendasOrder::SITUACAO_FATURADO) {
            $payload['pendencia_msg'] = 'Pedido cancelado na TikTok depois de faturado. Nada foi estornado: confira e trate manualmente.';
            $existente->forceFill([
                'tiktok_atualizado_em' => $atualizadoEm,
                'integracao_pendencia' => ForcaVendasOrder::PENDENCIA_CANCELADO_FATURADO,
                'payload' => $payload,
            ])->save();

            return 'conferir';
        }

        DB::transaction(function () use ($existente, $atualizadoEm, $payload): void {
            if ($existente->pedido_id) {
                $existente->load('pedido');
                (new ForcaVendasFaturamentoService())->cancelarPendente($existente);
            } else {
                $existente->forceFill(['situacao' => ForcaVendasOrder::SITUACAO_CANCELADO, 'canceled_at' => now()])->save();
            }

            unset($payload['pendencia_msg']);
            $existente->forceFill([
                'tiktok_atualizado_em' => $atualizadoEm,
                'integracao_pendencia' => null,
                'payload' => $payload,
            ])->save();
        });

        return 'cancelado';
    }

    // ------------------------------------------------------------------ pendências locais

    /**
     * Retenta, sem tocar na TikTok, o que ficou pendente: reserva de estoque e itens sem vínculo.
     *
     * @param  array<string, int>  $resumo
     */
    private function reprocessarPendenciasTiktok(LojaVirtual $loja, array &$resumo): void
    {
        $linhas = ForcaVendasOrder::query()
            ->where('loja_virtual_id', $loja->getKey())
            ->whereIn('integracao_pendencia', [ForcaVendasOrder::PENDENCIA_RESERVA, ForcaVendasOrder::PENDENCIA_SEM_VINCULO])
            ->where('situacao', '!=', ForcaVendasOrder::SITUACAO_CANCELADO)
            ->orderBy('id')
            ->limit(self::PEDIDOS_RETENTATIVAS)
            ->get();

        foreach ($linhas as $fv) {
            try {
                if ($fv->integracao_pendencia === ForcaVendasOrder::PENDENCIA_RESERVA) {
                    $fv->loadMissing('pedido');

                    if ($fv->venda_id || $fv->situacao === ForcaVendasOrder::SITUACAO_FATURADO || ! $fv->pedido) {
                        $fv->forceFill(['integracao_pendencia' => null])->save();

                        continue;
                    }

                    if ($this->reservarPedidoTiktok($loja, $fv, $fv->pedido)) {
                        $resumo['novidades']++;
                    }

                    continue;
                }

                $guardado = is_array($fv->payload) ? ($fv->payload['tiktok_pedido'] ?? null) : null;

                if (is_array($guardado)) {
                    $resultado = $this->importarPedidoTiktok($loja, $guardado, $fv);

                    // Continua sem vínculo: nada de novo (e nada a registrar no log a cada minuto).
                    if ($resultado !== 'sem_vinculo') {
                        $this->contarPedidoTiktok($resumo, $resultado);
                    }
                }
            } catch (\Throwable $e) {
                $resumo['erros']++;
                Log::warning('tiktok.pedido.pendencia_falhou', [
                    'loja_virtual_id' => $loja->getKey(),
                    'forca_vendas_order_id' => $fv->getKey(),
                    'erro' => Str::limit($e->getMessage(), 200, ''),
                ]);
            }
        }
    }

    /**
     * Reavalia os compradores com dados incompletos para a NF-e (a cada rodada, sem chamar a TikTok): primeiro só no
     * banco (o usuário pode ter completado o cadastro); a consulta de CEP é refeita no máximo a cada 10 minutos.
     *
     * @param  array<string, int>  $resumo
     */
    private function reprocessarCompradoresTiktok(LojaVirtual $loja, array &$resumo): void
    {
        $linhas = ForcaVendasOrder::query()
            ->where('loja_virtual_id', $loja->getKey())
            ->where('payload->comprador_nfe->pendente', true)
            ->whereNull('venda_id')
            ->whereNotNull('pedido_id')
            ->whereIn('situacao', [ForcaVendasOrder::SITUACAO_PENDENTE, ForcaVendasOrder::SITUACAO_CONFIRMADO])
            ->orderBy('id')
            ->limit(20)
            ->get();

        foreach ($linhas as $fv) {
            try {
                $servico = app(TiktokCompradorService::class);
                $servico->reavaliar($fv);
                $fv->refresh();

                if (($fv->payload['comprador_nfe']['pendente'] ?? false) !== true) {
                    continue;
                }

                $chave = 'tiktok:comprador:espera:'.$fv->getKey();

                if (Cache::has($chave)) {
                    continue;
                }

                Cache::put($chave, 1, now()->addMinutes(10));

                $payload = is_array($fv->payload) ? $fv->payload : [];
                $campos = [];
                $this->sincronizarCompradorTiktok($fv, ['comprador' => [], 'nota_fiscal' => ''], $payload, $campos);
                $fv->forceFill($campos + ['payload' => $payload])->save();
            } catch (\Throwable $e) {
                $resumo['erros']++;
                Log::warning('tiktok.pedido.comprador_falhou', [
                    'loja_virtual_id' => $loja->getKey(),
                    'forca_vendas_order_id' => $fv->getKey(),
                    'erro' => Str::limit($e->getMessage(), 200, ''),
                ]);
            }
        }
    }

    // ------------------------------------------------------------------ itens, vínculo, cliente

    /**
     * @param  array<string, mixed>  $enxuto
     * @return array{person: Person, faltando: list<string>, cep_falhou: bool}
     */
    private function resolverCompradorTiktok(array $enxuto): array
    {
        return app(TiktokCompradorService::class)->resolver(
            (array) ($enxuto['comprador'] ?? []),
            TiktokCompradorService::notaExigida((string) ($enxuto['nota_fiscal'] ?? '')),
        );
    }

    /** Cadastro financeiro do repasse (pessoa e forma TikTok Shop); falha aqui não pode parar a importação. */
    private function garantirCadastroFinanceiroTiktok(): void
    {
        try {
            app(TiktokFinanceiroCadastro::class)->garantirSeNecessario();
        } catch (\Throwable $e) {
            Log::warning('tiktok.financeiro.cadastro_falhou', ['erro' => Str::limit($e->getMessage(), 200, '')]);
        }
    }

    /**
     * Atualiza o comprador de um pedido em aberto (nunca faturado/cancelado): reaplica CPF + nome fiscal + CEP e
     * troca o cliente do DAV só se ele ainda estiver no Consumidor Final. Guarda payload.comprador_nfe.
     *
     * @param  array<string, mixed>  $enxuto
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $campos
     */
    private function sincronizarCompradorTiktok(ForcaVendasOrder $fv, array $enxuto, array &$payload, array &$campos): void
    {
        if ($fv->venda_id || ! $fv->pedido_id || in_array($fv->situacao, [ForcaVendasOrder::SITUACAO_CANCELADO, ForcaVendasOrder::SITUACAO_FATURADO], true)) {
            return;
        }

        $snapshot = is_array($payload['tiktok_pedido'] ?? null) ? $payload['tiktok_pedido'] : [];
        $guardado = is_array($snapshot['comprador'] ?? null) ? $snapshot['comprador'] : [];
        $novo = array_filter((array) ($enxuto['comprador'] ?? []), static fn ($v): bool => $v !== '' && $v !== null);
        $comprador = array_merge($guardado, $novo);
        $nota = trim((string) ($enxuto['nota_fiscal'] ?? '')) !== '' ? (string) $enxuto['nota_fiscal'] : (string) ($snapshot['nota_fiscal'] ?? '');
        $exigida = TiktokCompradorService::notaExigida($nota);

        $resultado = app(TiktokCompradorService::class)->resolver($comprador, $exigida);
        $pedido = Pedido::query()->find((int) $fv->pedido_id);
        $atual = $pedido ? Person::query()->find((int) $pedido->cliente_id) : null;

        if ($pedido && ConsumidorFinalGuard::isCadastro($atual) && ! ConsumidorFinalGuard::isCadastro($resultado['person'])) {
            $pedido->forceFill(['cliente_id' => $resultado['person']->id])->save();
            $campos['cliente_id'] = $resultado['person']->id;
            $payload['cliente_id'] = $resultado['person']->id;
            $atual = $resultado['person'];
        }

        $payload['comprador_nfe'] = TiktokCompradorService::estado($atual ?? $resultado['person'], $exigida);
        $snapshot['comprador'] = $comprador;
        $snapshot['nota_fiscal'] = $nota;
        $payload['tiktok_pedido'] = $snapshot;
    }

    /**
     * Só o necessário do pedido (sem endereço, telefone nem e-mail do comprador).
     *
     * @param  array<string, mixed>  $p
     * @return array<string, mixed>
     */
    private function enxugarPedidoTiktok(array $p): array
    {
        $pagamento = is_array($p['payment'] ?? null) ? $p['payment'] : [];
        $endereco = is_array($p['recipient_address'] ?? null) ? $p['recipient_address'] : [];
        $linhas = [];

        foreach ((array) ($p['line_items'] ?? []) as $l) {
            if (! is_array($l)) {
                continue;
            }

            $linhas[] = [
                'id' => (string) ($l['id'] ?? ''),
                'sku_id' => (string) ($l['sku_id'] ?? ''),
                'seller_sku' => trim((string) ($l['seller_sku'] ?? '')),
                'product_id' => (string) ($l['product_id'] ?? ''),
                'product_name' => Str::limit(trim((string) ($l['product_name'] ?? '')), 250, ''),
                'sale_price' => (string) ($l['sale_price'] ?? '0'),
                'original_price' => (string) ($l['original_price'] ?? ''),
                'seller_discount' => (string) ($l['seller_discount'] ?? ''),
                'platform_discount' => (string) ($l['platform_discount'] ?? ''),
                'display_status' => strtoupper((string) ($l['display_status'] ?? '')),
            ];
        }

        // Reprocessamento local: o pedido já guardado (enxuto) traz o comprador em 'comprador'.
        $guardado = is_array($p['comprador'] ?? null) ? $p['comprador'] : [];
        $doc = preg_replace('/\D/', '', (string) (($p['cpf'] ?? '') !== '' ? $p['cpf'] : ($guardado['cpf'] ?? ''))) ?? '';
        $nomeComprador = (string) (($endereco['name'] ?? '') !== '' ? $endereco['name'] : ($guardado['nome'] ?? ''));

        // Nome fiscal = cpf_name (titular do CPF, o nome para a NF-e). Endereço: só CEP, UF e o número quando inequívoco;
        // o restante vem do CEP pelo cadastro do ERP. Telefone, e-mail e endereço completo não são guardados.
        $nomeFiscal = (string) (($p['cpf_name'] ?? '') !== '' ? $p['cpf_name'] : ($guardado['nome_fiscal'] ?? ''));
        $cep = preg_replace('/\D/', '', (string) (($endereco['postal_code'] ?? '') !== '' ? $endereco['postal_code'] : ($guardado['cep'] ?? ''))) ?? '';
        $uf = '';

        foreach ((array) ($endereco['district_info'] ?? []) as $nivel) {
            if (is_array($nivel) && strtoupper((string) ($nivel['address_level'] ?? '')) === 'L1') {
                $candidata = strtoupper(trim((string) (($nivel['iso_code'] ?? '') !== '' ? $nivel['iso_code'] : ($nivel['address_name'] ?? ''))));
                $uf = preg_match('/^[A-Z]{2}$/', $candidata) === 1 ? $candidata : '';
            }
        }

        $uf = $uf !== '' ? $uf : strtoupper(trim((string) ($guardado['uf'] ?? '')));
        $numero = TiktokCompradorService::numeroDoEndereco($endereco) ?? (trim((string) ($guardado['numero'] ?? '')) ?: null);
        $nota = strtoupper(trim((string) (($p['need_upload_invoice'] ?? '') !== '' ? $p['need_upload_invoice'] : ($p['nota_fiscal'] ?? ''))));

        return [
            'id' => (string) ($p['id'] ?? ''),
            'status' => strtoupper((string) ($p['status'] ?? '')),
            'create_time' => (int) ($p['create_time'] ?? 0),
            'update_time' => (int) ($p['update_time'] ?? 0),
            'paid_time' => (int) ($p['paid_time'] ?? 0),
            'payment' => [
                'currency' => (string) ($pagamento['currency'] ?? ''),
                'sub_total' => (string) ($pagamento['sub_total'] ?? ''),
                'total_amount' => (string) ($pagamento['total_amount'] ?? ''),
                'original_total_product_price' => (string) ($pagamento['original_total_product_price'] ?? ''),
                'seller_discount' => (string) ($pagamento['seller_discount'] ?? ''),
                'platform_discount' => (string) ($pagamento['platform_discount'] ?? ''),
                'shipping_fee' => (string) ($pagamento['shipping_fee'] ?? ''),
                'original_shipping_fee' => (string) ($pagamento['original_shipping_fee'] ?? ''),
                'shipping_fee_seller_discount' => (string) ($pagamento['shipping_fee_seller_discount'] ?? ''),
                'shipping_fee_platform_discount' => (string) ($pagamento['shipping_fee_platform_discount'] ?? ''),
                'tax' => (string) ($pagamento['tax'] ?? ''),
            ],
            'line_items' => $linhas,
            'nota_fiscal' => $nota,
            'comprador' => [
                'nome' => Str::limit(trim($nomeComprador), 120, ''),
                'cpf' => $doc,
                'nome_fiscal' => Str::limit(trim($nomeFiscal), 120, ''),
                'cep' => $cep,
                'uf' => $uf,
                'numero' => $numero,
            ],
        ];
    }

    /**
     * Cada linha da TikTok é UMA unidade: agrupa por SKU e preço. Linhas canceladas não contam.
     *
     * @param  array<string, mixed>  $enxuto
     * @return list<array{sku_id: string, seller_sku: string, nome: string, preco: float, quantidade: int, total: float, product_id?: int}>
     */
    private function itensPedidoTiktok(array $enxuto): array
    {
        $grupos = [];

        foreach ((array) ($enxuto['line_items'] ?? []) as $l) {
            if (($l['display_status'] ?? '') === 'CANCELLED') {
                continue;
            }

            // Preço de tabela (original_price): descontos do vendedor/plataforma entram no desconto do pedido
            // (valoresPedidoTiktok), nunca embutidos no preço, para não descontar duas vezes.
            $original = round((float) ($l['original_price'] ?? 0), 2);
            $preco = $original > 0 ? $original : round((float) ($l['sale_price'] ?? 0), 2);
            $chave = ($l['sku_id'] !== '' ? $l['sku_id'] : 'sku:'.$l['seller_sku']).'|'.number_format($preco, 2, '.', '');

            if (! isset($grupos[$chave])) {
                $grupos[$chave] = [
                    'sku_id' => (string) $l['sku_id'],
                    'seller_sku' => (string) $l['seller_sku'],
                    'nome' => (string) $l['product_name'],
                    'preco' => $preco,
                    'quantidade' => 0,
                    'total' => 0.0,
                ];
            }

            $grupos[$chave]['quantidade']++;
        }

        foreach ($grupos as &$g) {
            $g['total'] = round($g['quantidade'] * $g['preco'], 2);
        }
        unset($g);

        return array_values($grupos);
    }

    /**
     * Valores do pedido conforme a API (Order 202309):
     * - sub_total = original_total_product_price − seller_discount − platform_discount (o que o comprador pagou pelos
     *   produtos, já com cupons); shipping_fee = original_shipping_fee − descontos de frete;
     *   total_amount = sub_total + shipping_fee + impostos.
     * - Pedido do ERP (receita do lojista): subtotal = preço de tabela × quantidade; desconto = SÓ o desconto do
     *   vendedor; total = subtotal − desconto do vendedor. O desconto financiado pela plataforma (cupom/campanha) não
     *   reduz a receita: a TikTok repassa essa parte ao lojista (fica em `recebivel_plataforma`).
     * - O que o comprador pagou pelos produtos (`pago_comprador_produtos` = sub_total) e os valores originais da API
     *   (original_total_product_price, descontos, frete, total_amount) ficam preservados em `valores`.
     * - Frete: separado, só registrado (o pedido do ERP não tem campo de frete; somá-lo quebraria a soma dos itens).
     * - Divergência (> R$ 0,05) entre o que a API informa (sub_total, original_total_product_price) e o calculado pelas
     *   linhas bloqueia o faturamento. Com linha cancelada os totais da API não são comparáveis e não são checados.
     *
     * @param  array<string, mixed>  $enxuto
     * @param  list<array<string, mixed>>  $itens
     * @return array<string, mixed>
     */
    private function valoresPedidoTiktok(array $enxuto, array $itens): array
    {
        $dinheiro = static fn (mixed $v): ?float => is_numeric(str_replace(',', '.', (string) $v)) && trim((string) $v) !== ''
            ? round((float) str_replace(',', '.', (string) $v), 2)
            : null;

        $subtotal = round(array_sum(array_column($itens, 'total')), 2);
        $descVendedor = 0.0;
        $descPlataforma = 0.0;
        $temCancelada = false;

        foreach ((array) ($enxuto['line_items'] ?? []) as $l) {
            if (($l['display_status'] ?? '') === 'CANCELLED') {
                $temCancelada = true;

                continue;
            }

            $descVendedor += $dinheiro($l['seller_discount'] ?? '') ?? 0.0;
            $descPlataforma += $dinheiro($l['platform_discount'] ?? '') ?? 0.0;
        }

        $pag = (array) ($enxuto['payment'] ?? []);
        $descVendedorApi = $dinheiro($pag['seller_discount'] ?? '');
        $descPlataformaApi = $dinheiro($pag['platform_discount'] ?? '');

        // Linhas sem o desconto detalhado: usa o total do pedido informado pela API.
        if ($descVendedor == 0.0 && ! $temCancelada && $descVendedorApi !== null) {
            $descVendedor = $descVendedorApi;
        }

        if ($descPlataforma == 0.0 && ! $temCancelada && $descPlataformaApi !== null) {
            $descPlataforma = $descPlataformaApi;
        }

        $descVendedor = min($subtotal, round($descVendedor, 2));
        $descPlataforma = round($descPlataforma, 2);
        $pagoPelasLinhas = max(0.0, round($subtotal - $descVendedor - $descPlataforma, 2));

        $subTotalApi = $dinheiro($pag['sub_total'] ?? '');
        $originalApi = $dinheiro($pag['original_total_product_price'] ?? '');
        $divergencias = [];

        if (! $temCancelada) {
            if ($subTotalApi !== null && round(abs($subTotalApi - $pagoPelasLinhas), 2) > 0.05) {
                $divergencias[] = 'valor dos produtos pago pelo comprador: TikTok R$ '.number_format($subTotalApi, 2, ',', '.')
                    .' × itens e descontos R$ '.number_format($pagoPelasLinhas, 2, ',', '.');
            }

            if ($originalApi !== null && round(abs($originalApi - $subtotal), 2) > 0.05) {
                $divergencias[] = 'valor original dos produtos: TikTok R$ '.number_format($originalApi, 2, ',', '.')
                    .' × itens R$ '.number_format($subtotal, 2, ',', '.');
            }
        }

        return [
            'subtotal' => $subtotal,
            'desconto' => $descVendedor,
            'total' => round($subtotal - $descVendedor, 2),
            'desconto_vendedor' => $descVendedor,
            'desconto_plataforma' => $descPlataforma,
            'recebivel_plataforma' => $descPlataforma,
            'pago_comprador_produtos' => ($subTotalApi !== null && ! $temCancelada) ? $subTotalApi : $pagoPelasLinhas,
            'frete_pago' => $dinheiro($pag['shipping_fee'] ?? '') ?? 0.0,
            'frete_original' => $dinheiro($pag['original_shipping_fee'] ?? '') ?? 0.0,
            'total_pago_comprador' => $dinheiro($pag['total_amount'] ?? '') ?? 0.0,
            'impostos' => $dinheiro($pag['tax'] ?? '') ?? 0.0,
            'original_total_api' => $originalApi,
            'sub_total_api' => $subTotalApi,
            'divergencia' => $divergencias === []
                ? null
                : 'Divergência de valores (acima de R$ 0,05) — '.implode('; ', $divergencias).'. Faturamento bloqueado até conferir.',
        ];
    }

    /**
     * Preenche product_id pelo vínculo existente da loja. O SKU do vendedor só vale se apontar para UM produto.
     *
     * @param  list<array<string, mixed>>  $itens
     * @return list<string> identificação dos itens sem vínculo
     */
    private function vincularItensTiktok(LojaVirtual $loja, array &$itens): array
    {
        $skuIds = array_values(array_unique(array_filter(array_column($itens, 'sku_id'), static fn ($s): bool => $s !== '')));
        $porSkuId = $skuIds === []
            ? collect()
            : LojaVirtualProduto::query()->where('loja_virtual_id', $loja->getKey())->whereIn('externo_sku_id', $skuIds)->pluck('product_id', 'externo_sku_id');

        $sellerSkus = [];

        foreach ($itens as $item) {
            if (! $porSkuId->has($item['sku_id']) && $item['seller_sku'] !== '') {
                $sellerSkus[] = $item['seller_sku'];
            }
        }

        $porSellerSku = $sellerSkus === []
            ? collect()
            : LojaVirtualProduto::query()->where('loja_virtual_id', $loja->getKey())->whereNotNull('externo_sku_id')
                ->whereIn('externo_sku', array_values(array_unique($sellerSkus)))
                ->get(['product_id', 'externo_sku'])->groupBy('externo_sku');

        $semVinculo = [];

        foreach ($itens as &$item) {
            $produtoId = $porSkuId->get($item['sku_id']);

            if ($produtoId === null && $item['seller_sku'] !== '') {
                $candidatos = $porSellerSku->get($item['seller_sku']);
                $produtoId = $candidatos !== null && $candidatos->pluck('product_id')->unique()->count() === 1 ? $candidatos->first()->product_id : null;
            }

            if ($produtoId === null) {
                $semVinculo[] = $item['seller_sku'] !== '' ? $item['seller_sku'] : ($item['sku_id'] !== '' ? 'SKU '.$item['sku_id'] : 'sem SKU');

                continue;
            }

            $item['product_id'] = (int) $produtoId;
        }
        unset($item);

        return array_values(array_unique($semVinculo));
    }

    /** A TikTok mascara nome/telefone do destinatário quando a logística é dela (asteriscos). */
    private function nomeUtilizavel(string $nome): bool
    {
        return $nome !== '' && ! str_contains($nome, '*');
    }

    /**
     * Forma de pagamento "TikTok Shop": usa a do cadastro quando existe; senão segue o padrão do marketplace
     * já existente (apenas o texto no pedido).
     *
     * @return array<string, mixed>
     */
    private function formaPagamentoTiktok(): array
    {
        $forma = FormaPagamento::query()->whereRaw('UPPER(TRIM(descricao)) = ?', ['TIKTOK SHOP'])->orderByDesc('ativo')->first();

        return $forma
            ? ['forma_pagamento_id' => (int) $forma->id, 'forma_pagamento' => (string) $forma->descricao]
            : ['forma_pagamento' => 'TikTok Shop'];
    }

    private function uuidPedidoTiktok(LojaVirtual $loja, string $pedidoId): string
    {
        $hash = md5('tiktok-order-'.$loja->getKey().'-'.$pedidoId);

        return sprintf('%08s-%04s-%04s-%04s-%12s', substr($hash, 0, 8), substr($hash, 8, 4), substr($hash, 12, 4), substr($hash, 16, 4), substr($hash, 20, 12));
    }

    // ------------------------------------------------------------------ resumo

    /**
     * @param  array<string, int>  $resumo
     */
    private function contarPedidoTiktok(array &$resumo, string $resultado): void
    {
        match ($resultado) {
            'importado' => $this->somarPedidos($resumo, ['importados', 'novidades']),
            'importado_pendencia' => $this->somarPedidos($resumo, ['importados', 'pendencias', 'novidades']),
            'sem_vinculo' => $this->somarPedidos($resumo, ['pendencias', 'novidades']),
            'cancelado' => $this->somarPedidos($resumo, ['cancelados', 'novidades']),
            'conferir' => $this->somarPedidos($resumo, ['conferir', 'novidades']),
            'atualizado' => $this->somarPedidos($resumo, ['atualizados']),
            default => null,
        };
    }

    /**
     * @param  array<string, int>  $resumo
     * @param  list<string>  $chaves
     */
    private function somarPedidos(array &$resumo, array $chaves): void
    {
        foreach ($chaves as $chave) {
            $resumo[$chave] = ($resumo[$chave] ?? 0) + 1;
        }
    }

    /**
     * @param  array<string, int>  $resumo
     */
    private function mensagemPedidos(array $resumo): string
    {
        $partes = [];

        foreach (['importados' => 'importado(s)', 'cancelados' => 'cancelado(s)', 'conferir' => 'para conferir', 'pendencias' => 'com pendência'] as $chave => $rotulo) {
            if (($resumo[$chave] ?? 0) > 0) {
                $partes[] = $resumo[$chave].' '.$rotulo;
            }
        }

        return $partes === [] ? 'Sem pedidos novos ou alterados.' : 'Pedidos TikTok: '.implode(', ', $partes).'.';
    }
}

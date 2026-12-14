<?php

namespace App\Support\TikTokShop;

use App\Models\ForcaVendasOrder;
use App\Models\LojaVirtual;
use App\Models\LojaVirtualTiktok;
use App\Models\LojaVirtualTiktokNfeEnvio as Envio;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * TikTok Shop — Etapa 4.1: envio automático do XML da NF-e à TikTok (Brasil).
 *
 * No Brasil o vendedor precisa enviar a nota antes de despachar: POST /fulfillment/202502/invoice/upload
 * (escopo seller.fulfillment.basic), com package_id, order_ids e o XML autorizado em base64 (até 1 MB).
 * O resultado final só chega por webhook; o ERP local não recebe webhook, então confirma por consulta ao
 * pedido (need_upload_invoice: NEED_INVOICE, INVOICE_PROCESSING, INVOICE_UPLOADED).
 *
 * Regras:
 * - Roda na rotina de 1 minuto, depois da importação de pedidos, e só com loja conectada. Sem NF-e pendente
 *   (nem envio aguardando confirmação) não faz NENHUMA requisição: o trabalho é decidido só no banco.
 * - Só envia NF-e modelo 55 autorizada (status transmitida, com protocolo cStat 100, até 1 MB), vinculada ao
 *   pedido TikTok pela venda do Monitor. O XML é lido de nfes.xml como está; nada do fiscal é tocado.
 * - Sem duplicidade: UNIQUE(loja, pedido, chave); trava por pedido; a tentativa é registrada ANTES da
 *   requisição (se o processo cair no meio, a próxima passada primeiro consulta o pedido e só reenvia se a
 *   TikTok ainda pedir a nota); pedido já enviado/em análise/aceito nunca é reenviado automaticamente.
 * - Falha transitória: nova tentativa com espera crescente; esgotadas, ou falha definitiva, vira "erro".
 *   "Rejeitada" e "erro" só reenviam pelo botão do Monitor (mesma chave nunca é reenviada sozinha; uma NF-e
 *   nova, com outra chave, entra sozinha na fila).
 */
final class TiktokNfeEnvioService
{
    /** Motivo gravado quando a rejeição é só presumida pelo prazo de espera (a TikTok voltou a pedir a nota). */
    public const MOTIVO_NAO_VALIDADA = 'A TikTok não validou a NF-e enviada. O motivo detalhado só é informado por webhook; confira o XML (CNPJ do emitente, UF do depósito, nota autorizada) e use Reenviar.';

    private const API_UPLOAD = '/fulfillment/202502/invoice/upload';

    private const API_PEDIDOS = '/order/202309/orders';

    /** Já existe uma nota com esta chave no envio da TikTok: tratar como enviado e confirmar pela consulta. */
    private const CODIGO_JA_ENVIADA = 10007014;

    /** Pedido em processamento na TikTok: tentar de novo mais tarde. */
    private const CODIGO_EM_PROCESSAMENTO = 21001028;

    private const LIMITE_XML_BYTES = 1048576;

    public function __construct(private readonly TiktokApiClient $cliente) {}

    /**
     * Rotina da loja (cada minuto). Sem trabalho pendente: nenhuma requisição.
     *
     * @return array{ok: bool, message: string, data: array<string, int>}
     */
    public function processar(LojaVirtual $loja): array
    {
        $resumo = ['novidades' => 0, 'enviadas' => 0, 'aceitas' => 0, 'rejeitadas' => 0, 'erros' => 0, 'requisicoes' => 0];

        if (! Envio::tabelaExiste()) {
            return $this->resposta(true, $resumo);
        }

        $vinculo = $loja->tiktok;

        if (! $vinculo || $vinculo->status !== LojaVirtualTiktok::STATUS_CONECTADA || blank($vinculo->shop_id)) {
            return $this->resposta(true, $resumo);
        }

        $espera = 'tiktok:nfe:espera:'.$loja->getKey();

        if (Cache::has($espera)) {
            return $this->resposta(true, $resumo);
        }

        // Decisão só no banco: sem nada pendente, encerra sem requisição.
        $aConfirmar = $this->aConfirmar($loja);
        $candidatas = $this->candidatas($loja);

        if ($aConfirmar === [] && $candidatas === []) {
            return $this->resposta(true, $resumo);
        }

        $concedidos = array_values(array_map('strval', (array) $vinculo->granted_scopes));

        if ($concedidos !== [] && array_intersect(['seller.fulfillment.basic', 'seller.fs.order&fufillment.management'], $concedidos) === []) {
            return $this->resposta(false, $resumo, 'O app TikTok não tem o escopo de fulfillment (seller.fulfillment.basic) para enviar a NF-e. Selecione-o no Partner Center e conecte a loja novamente.');
        }

        $trava = Cache::lock('tiktok:nfe:'.$loja->getKey(), 240);

        if (! $trava->get()) {
            return $this->resposta(true, $resumo);
        }

        try {
            $erroApi = null;

            if ($aConfirmar !== []) {
                $erroApi = $this->confirmar($loja, $vinculo, $aConfirmar, $resumo);
            }

            foreach ($candidatas as $candidata) {
                if ($erroApi !== null) {
                    break; // API indisponível: não insiste nas demais nesta rodada
                }

                $resultado = $this->enviarUma($loja, $vinculo, $candidata, false, $resumo);

                if ($resultado['api_indisponivel'] ?? false) {
                    $erroApi = (string) $resultado['message'];
                }
            }

            if ($erroApi !== null) {
                Cache::put($espera, 1, now()->addMinutes(max(1, (int) config('tiktok.pedidos_espera_erro_minutos', 3))));
            }

            return $this->resposta($erroApi === null, $resumo, $erroApi);
        } finally {
            $trava->release();
        }
    }

    /**
     * Reenvio manual (botão do Monitor): só para envio em erro ou rejeitado. Zera as tentativas e envia agora.
     *
     * @return array{ok: bool, message: string}
     */
    public function reenviarManual(ForcaVendasOrder $pedido): array
    {
        if (! Envio::tabelaExiste() || blank($pedido->tiktok_order_id) || blank($pedido->loja_virtual_id)) {
            return ['ok' => false, 'message' => 'Pedido sem envio de NF-e para a TikTok.'];
        }

        $envio = Envio::query()
            ->where('loja_virtual_id', $pedido->loja_virtual_id)
            ->where('tiktok_order_id', $pedido->tiktok_order_id)
            ->whereIn('status', [Envio::ERRO, Envio::REJEITADO])
            ->orderByDesc('id')
            ->first();

        if (! $envio) {
            return ['ok' => false, 'message' => 'Não há envio de NF-e em erro ou rejeitado para este pedido.'];
        }

        $loja = LojaVirtual::query()->find($pedido->loja_virtual_id);
        $vinculo = $loja?->tiktok;

        if (! $loja || ! $vinculo || $vinculo->status !== LojaVirtualTiktok::STATUS_CONECTADA) {
            return ['ok' => false, 'message' => 'A loja TikTok não está conectada.'];
        }

        $trava = Cache::lock('tiktok:nfe:'.$loja->getKey(), 240);

        if (! $trava->get()) {
            return ['ok' => false, 'message' => 'O envio de NF-e desta loja está em andamento. Tente novamente em instantes.'];
        }

        try {
            $envio->refresh();

            if (! in_array($envio->status, [Envio::ERRO, Envio::REJEITADO], true)) {
                return ['ok' => false, 'message' => 'O envio da NF-e já foi reprocessado.'];
            }

            $envio->forceFill([
                'status' => Envio::PENDENTE,
                'tentativas' => 0,
                'proxima_tentativa_em' => null,
                'ultimo_erro' => null,
            ])->save();

            $resumo = ['novidades' => 0, 'enviadas' => 0, 'aceitas' => 0, 'rejeitadas' => 0, 'erros' => 0, 'requisicoes' => 0];
            $r = $this->tentar($loja, $vinculo, $envio, $resumo);
            $final = $envio->fresh();

            return [
                'ok' => in_array($final?->status, [Envio::ENVIADO, Envio::PROCESSANDO, Envio::ACEITO, Envio::DISPENSADO], true),
                'message' => $r['message'],
            ];
        } finally {
            $trava->release();
        }
    }

    // ------------------------------------------------------------------ fila (só banco)

    /**
     * NF-e 55 autorizada de pedido TikTok faturado, ainda sem envio em andamento. Uma NF-e por pedido (a mais nova).
     *
     * @return list<array{order_id: int, tiktok_order_id: string, venda_id: int, nfe_id: int, chave: string}>
     */
    private function candidatas(LojaVirtual $loja): array
    {
        $agora = now();

        $linhas = DB::table('forca_vendas_orders as o')
            ->join('nfes as n', 'n.venda_id', '=', 'o.venda_id')
            ->where('o.loja_virtual_id', $loja->getKey())
            ->whereNotNull('o.tiktok_order_id')
            ->whereNotNull('o.venda_id')
            ->where('o.situacao', ForcaVendasOrder::SITUACAO_FATURADO)
            ->where('o.created_at', '>=', $agora->copy()->subDays(max(1, (int) config('tiktok.nfe_janela_dias', 30))))
            ->where('o.payload->tiktok_pedido->nota_fiscal', 'NEED_INVOICE')
            ->where('o.payload->tiktok_status', 'AWAITING_SHIPMENT')
            ->where('n.modelo', '55')
            ->where('n.status', 'transmitida')
            ->whereNotNull('n.chave')
            ->whereNotNull('n.xml')
            ->whereNotExists(function ($q) use ($agora): void {
                $q->select(DB::raw(1))
                    ->from('loja_virtual_tiktok_nfe_envios as e')
                    ->whereColumn('e.loja_virtual_id', 'o.loja_virtual_id')
                    ->whereColumn('e.tiktok_order_id', 'o.tiktok_order_id')
                    ->where(function ($w) use ($agora): void {
                        $w->whereIn('e.status', [Envio::ENVIADO, Envio::PROCESSANDO, Envio::ACEITO, Envio::DISPENSADO])
                            ->orWhere(function ($m): void {
                                $m->whereColumn('e.chave', 'n.chave')->whereIn('e.status', [Envio::ERRO, Envio::REJEITADO]);
                            })
                            ->orWhere(function ($m) use ($agora): void {
                                $m->whereColumn('e.chave', 'n.chave')
                                    ->where('e.status', Envio::PENDENTE)
                                    ->where('e.proxima_tentativa_em', '>', $agora);
                            });
                    });
            })
            ->orderByDesc('n.id')
            ->limit(50)
            ->get(['o.id as order_id', 'o.tiktok_order_id', 'o.venda_id', 'n.id as nfe_id', 'n.chave']);

        $porPedido = [];

        foreach ($linhas as $l) {
            $porPedido[(int) $l->order_id] ??= [
                'order_id' => (int) $l->order_id,
                'tiktok_order_id' => (string) $l->tiktok_order_id,
                'venda_id' => (int) $l->venda_id,
                'nfe_id' => (int) $l->nfe_id,
                'chave' => (string) $l->chave,
            ];
        }

        return array_slice(array_values($porPedido), 0, max(1, (int) config('tiktok.nfe_max_por_rodada', 5)));
    }

    /**
     * Envios já feitos que aguardam a confirmação da TikTok (enviado / processando), na vez de nova consulta.
     *
     * @return list<Envio>
     */
    private function aConfirmar(LojaVirtual $loja): array
    {
        $agora = now();

        $linhas = Envio::query()
            ->where('loja_virtual_id', $loja->getKey())
            ->whereIn('status', [Envio::ENVIADO, Envio::PROCESSANDO])
            ->where('enviado_em', '>=', $agora->copy()->subHours(48))
            ->where(function ($q) use ($agora): void {
                $q->whereNull('verificado_em')->orWhere('verificado_em', '<', $agora->copy()->subSeconds(60));
            })
            ->orderBy('id')
            ->limit(50)
            ->get();

        // Primeiros 15 min: confere a cada minuto; depois a cada 5 min.
        return $linhas->filter(function (Envio $e) use ($agora): bool {
            if ($e->verificado_em === null || $e->enviado_em === null || $e->enviado_em->gt($agora->copy()->subMinutes(15))) {
                return true;
            }

            return $e->verificado_em->lt($agora->copy()->subMinutes(5));
        })->values()->all();
    }

    // ------------------------------------------------------------------ confirmação (1 requisição para todos)

    /**
     * @param  list<Envio>  $envios
     * @param  array<string, int>  $resumo
     * @return string|null mensagem quando a API falhou
     */
    private function confirmar(LojaVirtual $loja, LojaVirtualTiktok $vinculo, array $envios, array &$resumo): ?string
    {
        $ids = array_values(array_unique(array_map(static fn (Envio $e): string => $e->tiktok_order_id, $envios)));

        $r = $this->cliente->executar($vinculo, 'GET', self::API_PEDIDOS, ['ids' => implode(',', $ids)]);
        $resumo['requisicoes']++;

        if (! $r['ok']) {
            return $r['message'];
        }

        $pedidos = [];

        foreach ((array) ($r['data']['orders'] ?? []) as $p) {
            if (is_array($p) && filled($p['id'] ?? null)) {
                $pedidos[(string) $p['id']] = $p;
            }
        }

        foreach ($envios as $envio) {
            $this->aplicarConsulta($loja, $envio, $pedidos[$envio->tiktok_order_id] ?? null, $resumo);
        }

        return null;
    }

    /**
     * Aplica ao envio (enviado/processando) o que a consulta do pedido na TikTok devolveu. Usado pela rotina de
     * 1 minuto e pela conferência manual do Controle de Expedição (mesma regra, sem duplicar).
     *
     * @param  array<string, mixed>|null  $p  pedido como veio da API (null = não veio na resposta)
     * @param  array<string, int>  $resumo
     */
    public function aplicarConsulta(LojaVirtual $loja, Envio $envio, ?array $p, array &$resumo): void
    {
        $janela = max(1, (int) config('tiktok.nfe_confirmacao_minutos', 10));
        $campos = ['verificado_em' => now()];

        if (is_array($p)) {
            TiktokPacoteRegistro::gravar((int) $loja->getKey(), $p, (int) $envio->forca_vendas_order_id);
            $nota = strtoupper(trim((string) ($p['need_upload_invoice'] ?? '')));
            $estado = strtoupper(trim((string) ($p['status'] ?? '')));

            if ($estado === 'CANCELLED' || $nota === 'NO_NEED') {
                $campos += ['status' => Envio::DISPENSADO, 'ultimo_erro' => null];
            } elseif ($nota === 'INVOICE_UPLOADED') {
                $campos += ['status' => Envio::ACEITO, 'confirmado_em' => now(), 'ultimo_erro' => null];
                $resumo['aceitas']++;
                $resumo['novidades']++;
            } elseif ($nota === 'INVOICE_PROCESSING') {
                $campos += ['status' => Envio::PROCESSANDO, 'ultimo_erro' => null];
            } elseif ($nota === 'NEED_INVOICE' && $envio->enviado_em !== null && $envio->enviado_em->lt(now()->subMinutes($janela))) {
                // A TikTok voltou a pedir a nota depois do envio: ela não foi validada.
                $campos += [
                    'status' => Envio::REJEITADO,
                    'ultimo_erro' => self::MOTIVO_NAO_VALIDADA,
                ];
                $resumo['rejeitadas']++;
                $resumo['novidades']++;
            }
        }

        $envio->forceFill($campos)->save();
    }

    // ------------------------------------------------------------------ envio

    /**
     * @param  array{order_id: int, tiktok_order_id: string, venda_id: int, nfe_id: int, chave: string}  $c
     * @param  array<string, int>  $resumo
     * @return array{message: string, api_indisponivel?: bool}
     */
    private function enviarUma(LojaVirtual $loja, LojaVirtualTiktok $vinculo, array $c, bool $ignorarEspera, array &$resumo): array
    {
        $trava = Cache::lock('tiktok:nfe:pedido:'.$loja->getKey().':'.$c['tiktok_order_id'], 240);

        if (! $trava->get()) {
            return ['message' => 'Pedido em envio por outro processo.'];
        }

        try {
            try {
                $envio = Envio::query()->firstOrCreate(
                    ['loja_virtual_id' => $loja->getKey(), 'tiktok_order_id' => $c['tiktok_order_id'], 'chave' => $c['chave']],
                    ['forca_vendas_order_id' => $c['order_id'], 'nfe_id' => $c['nfe_id'], 'status' => Envio::PENDENTE],
                );
            } catch (QueryException) {
                return ['message' => 'Envio já registrado.']; // corrida na chave única: o outro processo cuida
            }

            if ($envio->status !== Envio::PENDENTE
                || (! $ignorarEspera && $envio->proxima_tentativa_em !== null && $envio->proxima_tentativa_em->isFuture())) {
                return ['message' => 'Sem envio pendente.'];
            }

            return $this->tentar($loja, $vinculo, $envio, $resumo);
        } finally {
            $trava->release();
        }
    }

    /**
     * Uma tentativa completa: valida a NF-e, consulta o pedido (evita reenviar o que a TikTok já tem), registra
     * a tentativa e só então envia.
     *
     * @param  array<string, int>  $resumo
     * @return array{message: string, api_indisponivel?: bool}
     */
    private function tentar(LojaVirtual $loja, LojaVirtualTiktok $vinculo, Envio $envio, array &$resumo): array
    {
        $nfe = DB::table('nfes')->where('id', $envio->nfe_id)->first(['id', 'venda_id', 'modelo', 'status', 'chave', 'xml']);
        $pedido = DB::table('forca_vendas_orders')->where('id', $envio->forca_vendas_order_id)->first(['id', 'venda_id', 'situacao']);

        if (! $nfe || ! $pedido || (string) $nfe->modelo !== '55' || $nfe->status !== 'transmitida'
            || (string) $nfe->chave !== (string) $envio->chave || (int) $nfe->venda_id !== (int) $pedido->venda_id) {
            // A NF-e deixou de valer (cancelada/alterada) antes de qualquer envio: descarta a fila; a nova nota entra sozinha.
            if ($envio->enviado_em === null) {
                $envio->delete();

                return ['message' => 'NF-e não está mais autorizada; envio descartado.'];
            }

            return $this->falhaDefinitiva($envio, 'A NF-e enviada não está mais autorizada no ERP. Confira o pedido na TikTok.', $resumo);
        }

        $xml = (string) $nfe->xml;
        $problema = $this->problemaDoXml($xml, (string) $envio->chave);

        if ($problema !== null) {
            return $this->falhaDefinitiva($envio, $problema, $resumo);
        }

        // Registra a tentativa ANTES de qualquer requisição (queda no meio não gera reenvio cego).
        $tentativa = (int) $envio->tentativas + 1;
        $envio->forceFill([
            'tentativas' => $tentativa,
            'ultima_tentativa_em' => now(),
            'proxima_tentativa_em' => now()->addMinutes($this->espera($tentativa)),
        ])->save();

        $r = $this->cliente->executar($vinculo, 'GET', self::API_PEDIDOS, ['ids' => $envio->tiktok_order_id]);
        $resumo['requisicoes']++;

        if (! $r['ok']) {
            return $this->falhaDeApi($envio, $r, $resumo);
        }

        $p = null;

        foreach ((array) ($r['data']['orders'] ?? []) as $o) {
            if (is_array($o) && (string) ($o['id'] ?? '') === (string) $envio->tiktok_order_id) {
                $p = $o;
            }
        }

        if ($p === null) {
            return $this->falhaTransitoria($envio, 'Pedido não encontrado na TikTok.', $resumo);
        }

        TiktokPacoteRegistro::gravar((int) $loja->getKey(), $p, (int) $envio->forca_vendas_order_id);

        $nota = strtoupper(trim((string) ($p['need_upload_invoice'] ?? '')));
        $estado = strtoupper(trim((string) ($p['status'] ?? '')));

        if ($estado === 'CANCELLED' || $nota === 'NO_NEED') {
            $this->encerrar($envio, Envio::DISPENSADO, null);

            return ['message' => 'A TikTok não exige nota para este pedido.'];
        }

        if ($nota === 'INVOICE_UPLOADED') {
            $this->encerrar($envio, Envio::ACEITO, null);
            $resumo['aceitas']++;
            $resumo['novidades']++;

            return ['message' => 'A TikTok já tem a nota deste pedido.'];
        }

        if ($nota === 'INVOICE_PROCESSING') {
            $this->encerrar($envio, Envio::PROCESSANDO, null, enviado: true);

            return ['message' => 'A TikTok já está processando a nota deste pedido.'];
        }

        // Pedido ainda não liberado (ON_HOLD/UNPAID) ou nota "desconhecida": espera sem gastar tentativa.
        if (in_array($estado, ['ON_HOLD', 'UNPAID'], true) || $nota !== 'NEED_INVOICE') {
            $envio->forceFill(['tentativas' => $tentativa - 1, 'proxima_tentativa_em' => now()->addMinutes(10)])->save();

            return ['message' => 'Pedido ainda não liberado para envio da nota na TikTok.'];
        }

        $pacotes = array_values(array_filter(
            array_map(static fn ($pk): string => is_array($pk) ? trim((string) ($pk['id'] ?? '')) : '', (array) ($p['packages'] ?? [])),
            static fn (string $id): bool => $id !== '',
        ));

        if (count($pacotes) !== 1) {
            return $this->falhaDefinitiva(
                $envio,
                $pacotes === []
                    ? 'A TikTok ainda não informou o pacote deste pedido.'
                    : 'Pedido com '.count($pacotes).' pacotes: envie a NF-e correspondente pelo Seller Center da TikTok.',
                $resumo,
            );
        }

        $envio->forceFill(['package_id' => Str::limit($pacotes[0], 40, '')])->save();

        $corpo = ['invoices' => [[
            'package_id' => $pacotes[0],
            'order_ids' => [(string) $envio->tiktok_order_id],
            'file_type' => 'XML',
            'file' => base64_encode($xml),
        ]]];

        $u = $this->cliente->executar($vinculo, 'POST', self::API_UPLOAD, [], $corpo);
        $resumo['requisicoes']++;

        if (! $u['ok']) {
            if ((int) $u['codigo'] === self::CODIGO_EM_PROCESSAMENTO) {
                return $this->falhaTransitoria($envio, $this->limpar($u['message']), $resumo);
            }

            return $this->falhaDeApi($envio, $u, $resumo);
        }

        $erros = array_values(array_filter((array) ($u['data']['errors'] ?? []), 'is_array'));

        if ($erros !== []) {
            $primeiro = $erros[0];

            if ((int) ($primeiro['code'] ?? 0) !== self::CODIGO_JA_ENVIADA) {
                return $this->falhaDefinitiva($envio, $this->limpar('A TikTok recusou a NF-e: '.($primeiro['message'] ?? 'erro desconhecido').' (código '.($primeiro['code'] ?? '?').')'), $resumo);
            }
            // "já existe": a TikTok já recebeu esta nota — segue como enviado e a consulta confirma.
        }

        $this->encerrar($envio, Envio::ENVIADO, null, enviado: true);
        $resumo['enviadas']++;
        $resumo['novidades']++;

        return ['message' => 'NF-e enviada à TikTok.'];
    }

    // ------------------------------------------------------------------ desfechos

    private function encerrar(Envio $envio, string $status, ?string $erro, bool $enviado = false): void
    {
        $campos = ['status' => $status, 'proxima_tentativa_em' => null, 'ultimo_erro' => $erro, 'verificado_em' => null];

        if ($enviado) {
            $campos['enviado_em'] = $envio->enviado_em ?? now();
        }

        if ($status === Envio::ACEITO) {
            $campos['confirmado_em'] = now();
        }

        $envio->forceFill($campos)->save();
    }

    /**
     * @param  array<string, int>  $resumo
     * @return array{message: string}
     */
    private function falhaDefinitiva(Envio $envio, string $mensagem, array &$resumo): array
    {
        $envio->forceFill(['status' => Envio::ERRO, 'proxima_tentativa_em' => null, 'ultimo_erro' => Str::limit($mensagem, 250, '')])->save();
        $resumo['erros']++;
        $resumo['novidades']++;

        return ['message' => $mensagem];
    }

    /**
     * @param  array<string, int>  $resumo
     * @return array{message: string}
     */
    private function falhaTransitoria(Envio $envio, string $mensagem, array &$resumo): array
    {
        if ((int) $envio->tentativas >= max(1, (int) config('tiktok.nfe_max_tentativas', 6))) {
            return $this->falhaDefinitiva($envio, 'Tentativas esgotadas: '.$mensagem, $resumo);
        }

        // A próxima tentativa já foi agendada antes da requisição.
        $envio->forceFill(['ultimo_erro' => Str::limit($mensagem, 250, '')])->save();

        return ['message' => $mensagem];
    }

    /**
     * Erro da API: de rede/5xx/429, de credencial (105xxx, 106xxx), ou falha de conexão da loja = tenta de novo;
     * qualquer outro código é definitivo.
     *
     * @param  array{ok: bool, http: int, codigo: int, message: string, data: array<string, mixed>, transitorio: bool}  $r
     * @param  array<string, int>  $resumo
     * @return array{message: string, api_indisponivel: bool}
     */
    private function falhaDeApi(Envio $envio, array $r, array &$resumo): array
    {
        $codigo = (int) $r['codigo'];
        $retentavel = (bool) $r['transitorio'] || $codigo === -1 || ($codigo >= 105000 && $codigo < 107000);
        $mensagem = $this->limpar($r['message']);

        $resultado = $retentavel
            ? $this->falhaTransitoria($envio, $mensagem, $resumo)
            : $this->falhaDefinitiva($envio, $mensagem, $resumo);

        return $resultado + ['api_indisponivel' => $retentavel];
    }

    private function problemaDoXml(string $xml, string $chave): ?string
    {
        if ($xml === '') {
            return 'NF-e sem XML autorizado.';
        }

        if (strlen($xml) > self::LIMITE_XML_BYTES) {
            return 'O XML da NF-e passa de 1 MB, limite da TikTok.';
        }

        if (! str_contains($xml, '<protNFe') || ! preg_match('/<protNFe[\s\S]*?<cStat>100<\/cStat>/', $xml) || ! str_contains($xml, $chave)) {
            return 'O XML da NF-e não traz o protocolo de autorização (cStat 100) desta chave.';
        }

        return null;
    }

    private function espera(int $tentativa): int
    {
        $lista = array_values(array_filter(array_map('intval', (array) config('tiktok.nfe_espera_minutos', [1, 5, 15, 60, 180])), static fn (int $m): bool => $m > 0)) ?: [5];

        return $lista[min(max(1, $tentativa) - 1, count($lista) - 1)];
    }

    private function limpar(string $mensagem): string
    {
        return Str::limit(trim(preg_replace('/\s+/', ' ', $mensagem) ?? ''), 240, '');
    }

    /**
     * @param  array<string, int>  $resumo
     * @return array{ok: bool, message: string, data: array<string, int>}
     */
    private function resposta(bool $ok, array $resumo, ?string $erro = null): array
    {
        if (! $ok) {
            return ['ok' => false, 'message' => 'NF-e TikTok: '.($erro ?? 'falha ao consultar a API.'), 'data' => $resumo];
        }

        $partes = [];

        foreach (['enviadas' => 'enviada(s)', 'aceitas' => 'aceita(s)', 'rejeitadas' => 'rejeitada(s)', 'erros' => 'com erro'] as $chave => $rotulo) {
            if (($resumo[$chave] ?? 0) > 0) {
                $partes[] = $resumo[$chave].' '.$rotulo;
            }
        }

        return ['ok' => true, 'message' => 'NF-e TikTok: '.($partes === [] ? 'sem novidades.' : implode(', ', $partes).'.'), 'data' => $resumo];
    }
}

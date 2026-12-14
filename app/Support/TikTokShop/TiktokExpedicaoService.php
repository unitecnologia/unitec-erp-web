<?php

namespace App\Support\TikTokShop;

use App\Models\Entrega;
use App\Models\ForcaVendasOrder;
use App\Models\LojaVirtual;
use App\Models\LojaVirtualTiktok;
use App\Models\LojaVirtualTiktokNfeEnvio as Envio;
use App\Models\LojaVirtualTiktokPacote;
use App\Support\Erp\ErpTimezone;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * TikTok Shop — Etapa 4.2: operações logísticas dentro do Controle de Expedição existente.
 *
 * - Identifica, em lote, quais entregas da tela são de pedido TikTok (Entrega.venda_id = pedido do Monitor) e
 *   traz NF-e, pacote, transportadora e rastreio já gravados (nenhuma requisição para montar a lista).
 * - Valida a aceitação da NF-e antes de liberar a expedição e de solicitar o envio.
 * - Solicita envio/coleta (ship), obtém a etiqueta oficial (PDF) e atualiza rastreio sob demanda.
 * Vendas de outras origens nunca entram aqui: sem pedido TikTok vinculado, tudo devolve "não é TikTok".
 */
final class TiktokExpedicaoService
{
    private const API_PEDIDOS = '/order/202309/orders';

    private const API_ENVIO = '/fulfillment/202309/packages/%s/ship';

    private const API_DOCUMENTOS = '/fulfillment/202309/packages/%s/shipping_documents';

    private const API_RASTREAMENTO = '/fulfillment/202309/orders/%s/tracking';

    /** Erro da TikTok: o envio exige a NF-e já enviada e validada. */
    private const CODIGO_SEM_NFE = 21004006;

    /** Erro da TikTok: etiqueta só existe depois que o envio é solicitado. */
    private const CODIGO_ANTES_DO_ENVIO = 21042104;

    private const LIMITE_ETIQUETA_BYTES = 5242880;

    private const ESCOPO_FULFILLMENT = ['seller.fulfillment.basic', 'seller.fs.order&fufillment.management'];

    public function __construct(
        private readonly TiktokApiClient $cliente,
        private readonly TiktokNfeEnvioService $nfe,
    ) {}

    /** Tabelas da 4.1 e colunas da 4.2 existem? (banco ainda sem a atualização: tudo some e nada roda) */
    public static function disponivel(): bool
    {
        return ForcaVendasOrder::temColunaTiktok()
            && Envio::tabelaExiste()
            && LojaVirtualTiktokPacote::temColunasExpedicao();
    }

    // ------------------------------------------------------------------ contexto (só banco, em lote)

    /**
     * @param  iterable<Entrega>  $entregas
     * @return array<int, array<string, mixed>> contexto por id de entrega (só as de pedido TikTok)
     */
    public function contextos(iterable $entregas): array
    {
        [$porVenda, $pedidos] = $this->pedidosDasEntregas($entregas, ['id', 'venda_id', 'loja_virtual_id', 'tiktok_order_id', 'situacao', 'payload']);

        if ($pedidos->isEmpty()) {
            return [];
        }

        $lojas = $pedidos->pluck('loja_virtual_id')->filter()->unique()->values()->all();
        $ids = $pedidos->pluck('tiktok_order_id')->unique()->values()->all();

        $envios = Envio::query()->whereIn('loja_virtual_id', $lojas)->whereIn('tiktok_order_id', $ids)
            ->orderBy('id')->get()
            ->keyBy(fn (Envio $e): string => $e->loja_virtual_id.':'.$e->tiktok_order_id);

        $pacotes = LojaVirtualTiktokPacote::query()->whereIn('loja_virtual_id', $lojas)->whereIn('tiktok_order_id', $ids)
            ->orderBy('id')->get()
            ->groupBy(fn (LojaVirtualTiktokPacote $p): string => $p->loja_virtual_id.':'.$p->tiktok_order_id);

        $saida = [];

        foreach ($pedidos as $vendaId => $pedido) {
            $chave = $pedido->loja_virtual_id.':'.$pedido->tiktok_order_id;
            $lista = $pacotes->get($chave, collect());
            $envio = $envios->get($chave);
            $pacote = $lista->first();

            $ctx = [
                'order' => $pedido,
                'envio' => $envio,
                'pacote' => $pacote,
                'pacotes' => $lista->count(),
                'nfe' => $this->estadoNfe($pedido, $envio),
                'transportadora' => $pacote?->shipping_provider,
                'rastreio' => $pacote?->tracking_number,
                'solicitado' => $pacote?->envio_solicitado_em !== null,
                'etiqueta' => $pacote?->etiqueta_impressa_em !== null,
                'metodo' => $pacote?->handover_method,
                'etiqueta_apta' => $this->etiquetaApta($pedido, $pacote),
                // Situação da entrega na TikTok (atualizada pela sincronização de pedidos que já roda a cada minuto).
                'status_tiktok' => strtoupper((string) (is_array($pedido->payload) ? ($pedido->payload['tiktok_status'] ?? '') : '')),
            ];

            foreach ($porVenda[(int) $vendaId] as $entregaId) {
                $saida[$entregaId] = $ctx;
            }
        }

        return $saida;
    }

    /**
     * A TikTok só emite a etiqueta depois do envio/coleta solicitado (21042104). Apto = solicitado pelo ERP ou, quando
     * foi pedido fora dele (Seller Center), o pedido já aparece aguardando coleta ou em trânsito.
     */
    private function etiquetaApta(ForcaVendasOrder $pedido, ?LojaVirtualTiktokPacote $pacote): bool
    {
        if ($pacote === null || blank($pacote->package_id)) {
            return false;
        }

        if ($pacote->envio_solicitado_em !== null) {
            return true;
        }

        $payload = is_array($pedido->payload) ? $pedido->payload : [];

        return in_array(strtoupper((string) ($payload['tiktok_status'] ?? '')), ['AWAITING_COLLECTION', 'IN_TRANSIT'], true);
    }

    /**
     * Quais entregas da lista são de pedido TikTok. Uma única consulta curta (sem NF-e, pacotes nem payload):
     * é o que a grade usa para identificar a plataforma; os detalhes só vêm em `contextos()` ao abrir o modal.
     *
     * @param  iterable<Entrega>  $entregas
     * @return list<int> ids das entregas TikTok
     */
    public function origens(iterable $entregas): array
    {
        [$porVenda, $pedidos] = $this->pedidosDasEntregas($entregas, ['venda_id']);

        $ids = [];

        foreach ($pedidos as $vendaId => $pedido) {
            array_push($ids, ...$porVenda[(int) $vendaId]);
        }

        return $ids;
    }

    /**
     * @param  iterable<Entrega>  $entregas
     * @param  list<string>  $colunas
     * @return array{0: array<int, list<int>>, 1: \Illuminate\Support\Collection<int, ForcaVendasOrder>} entregas por venda e pedidos TikTok por venda
     */
    private function pedidosDasEntregas(iterable $entregas, array $colunas): array
    {
        if (! self::disponivel()) {
            return [[], collect()];
        }

        $porVenda = [];

        foreach ($entregas as $e) {
            if ($e instanceof Entrega && (int) $e->venda_id > 0) {
                $porVenda[(int) $e->venda_id][] = (int) $e->getKey();
            }
        }

        if ($porVenda === []) {
            return [[], collect()];
        }

        $pedidos = ForcaVendasOrder::query()
            ->whereIn('venda_id', array_keys($porVenda))
            ->whereNotNull('tiktok_order_id')
            ->get($colunas)
            ->keyBy('venda_id');

        return [$porVenda, $pedidos];
    }

    /**
     * Situação da NF-e para a expedição: liberada quando a TikTok aceitou (ou não exige) a nota.
     *
     * @return array{liberada: bool, codigo: string, label: string, detalhe: string}
     */
    private function estadoNfe(ForcaVendasOrder $pedido, ?Envio $envio): array
    {
        $payload = is_array($pedido->payload) ? $pedido->payload : [];
        $nota = strtoupper((string) ($payload['tiktok_pedido']['nota_fiscal'] ?? ''));
        $status = $envio?->status;

        if (in_array($status, [Envio::ACEITO], true) || $nota === 'INVOICE_UPLOADED') {
            return ['liberada' => true, 'codigo' => 'aceita', 'label' => 'NF-e aceita', 'detalhe' => 'A TikTok aceitou a NF-e.'];
        }

        if ($status === Envio::DISPENSADO || ! in_array($nota, ['NEED_INVOICE', 'INVOICE_PROCESSING'], true)) {
            return ['liberada' => true, 'codigo' => 'dispensada', 'label' => 'NF-e não exigida', 'detalhe' => 'A TikTok não exige NF-e para este pedido.'];
        }

        $erro = filled($envio?->ultimo_erro) ? ' '.$envio->ultimo_erro : '';

        return match ($status) {
            Envio::ENVIADO => ['liberada' => false, 'codigo' => 'enviada', 'label' => 'NF-e enviada', 'detalhe' => 'NF-e enviada; aguardando a TikTok validar.'],
            Envio::PROCESSANDO => ['liberada' => false, 'codigo' => 'analise', 'label' => 'NF-e em análise', 'detalhe' => 'A TikTok está validando a NF-e.'],
            // A rejeição é presumida quando a TikTok apenas voltou a pedir a nota depois do prazo de espera: não é
            // uma rejeição confirmada (o motivo real só chega por webhook). Mantém o código para reenvio e bloqueio.
            Envio::REJEITADO => $envio?->ultimo_erro === TiktokNfeEnvioService::MOTIVO_NAO_VALIDADA
                ? ['liberada' => false, 'codigo' => 'rejeitada', 'label' => 'NF-e não validada', 'detalhe' => 'A TikTok ainda não validou a NF-e dentro do prazo de espera (não é uma rejeição confirmada). Confira o XML e use Reenviar NF-e.']
                : ['liberada' => false, 'codigo' => 'rejeitada', 'label' => 'NF-e rejeitada', 'detalhe' => 'NF-e rejeitada pela TikTok.'.$erro],
            Envio::ERRO => ['liberada' => false, 'codigo' => 'erro', 'label' => 'Erro no envio da NF-e', 'detalhe' => 'Erro no envio da NF-e.'.$erro],
            Envio::PENDENTE => ['liberada' => false, 'codigo' => 'fila', 'label' => 'NF-e na fila', 'detalhe' => 'NF-e na fila para envio à TikTok.'.$erro],
            default => ['liberada' => false, 'codigo' => 'pendente', 'label' => 'NF-e pendente', 'detalhe' => 'Ainda não há NF-e modelo 55 autorizada para enviar à TikTok.'],
        };
    }

    /**
     * Motivo que impede confirmar a expedição de uma entrega TikTok (null = pode, ou não é TikTok).
     * Confere na TikTok só quando o envio da NF-e está em andamento (enviado/em análise); nos demais casos usa o banco.
     *
     * @param  array<string, mixed>|null  $ctx
     */
    public function bloqueioDeExpedicao(Entrega $entrega, ?array $ctx = null): ?string
    {
        $ctx ??= ($this->contextos([$entrega])[(int) $entrega->getKey()] ?? null);

        if ($ctx === null) {
            return null;
        }

        if (! $ctx['nfe']['liberada'] && in_array($ctx['nfe']['codigo'], ['enviada', 'analise'], true)) {
            try {
                $this->conferirPedido($ctx);
                $ctx = $this->contextos([$entrega])[(int) $entrega->getKey()] ?? $ctx;
            } catch (\Throwable) {
                // sem rede: vale o que está gravado
            }
        }

        if ($ctx['nfe']['liberada']) {
            return null;
        }

        return 'Pedido TikTok '.$ctx['order']->tiktok_order_id.': '.$ctx['nfe']['detalhe'].' A expedição só é liberada com a NF-e aceita pela TikTok.';
    }

    // ------------------------------------------------------------------ operações (sob demanda)

    /**
     * Solicita o envio/coleta do pacote na TikTok (ship). Antes confere, na TikTok, que a NF-e foi aceita e que o
     * pedido ainda aguarda envio; nunca solicita duas vezes.
     *
     * @return array{ok: bool, message: string}
     */
    public function solicitarEnvio(Entrega $entrega, string $metodo): array
    {
        $metodo = strtoupper($metodo);

        if (! in_array($metodo, ['PICKUP', 'DROP_OFF'], true)) {
            return $this->falha('Método de envio inválido.');
        }

        $ctx = $this->contextos([$entrega])[(int) $entrega->getKey()] ?? null;

        if ($ctx === null) {
            return $this->falha('Este pedido não é da TikTok Shop.');
        }

        $loja = $this->lojaConectada($ctx);

        if (is_string($loja)) {
            return $this->falha($loja);
        }

        [$lojaModel, $vinculo] = $loja;
        $rotulo = 'Pedido '.$ctx['order']->tiktok_order_id;
        $trava = Cache::lock('tiktok:ship:'.$ctx['order']->loja_virtual_id.':'.$ctx['order']->tiktok_order_id, 90);

        if (! $trava->get()) {
            return $this->falha($rotulo.': solicitação em andamento.');
        }

        try {
            $consulta = $this->conferirPedido($ctx, $lojaModel, $vinculo);

            if (! $consulta['ok']) {
                return $this->falha($rotulo.': '.$consulta['message']);
            }

            $p = $consulta['pedido'];
            $estado = strtoupper((string) ($p['status'] ?? ''));
            $nota = strtoupper((string) ($p['need_upload_invoice'] ?? ''));

            if ($estado === 'CANCELLED') {
                return $this->falha($rotulo.': pedido cancelado na TikTok.');
            }

            if (in_array($nota, ['NEED_INVOICE', 'INVOICE_PROCESSING'], true)) {
                $ctx = $this->contextos([$entrega])[(int) $entrega->getKey()] ?? $ctx;

                return $this->falha($rotulo.': '.$ctx['nfe']['detalhe'].' O envio só pode ser solicitado com a NF-e aceita.');
            }

            $pacotes = array_values(array_filter(array_map(
                static fn ($pk): string => is_array($pk) ? trim((string) ($pk['id'] ?? '')) : '',
                (array) ($p['packages'] ?? []),
            )));

            if (count($pacotes) !== 1) {
                return $this->falha($rotulo.': '.($pacotes === [] ? 'a TikTok ainda não informou o pacote.' : 'pedido com '.count($pacotes).' pacotes; solicite pelo Seller Center da TikTok.'));
            }

            $pacoteId = $pacotes[0];

            if ($estado !== 'AWAITING_SHIPMENT') {
                $this->marcarSolicitado($lojaModel, $pacoteId, $metodo, somenteSeVazio: true);

                return ['ok' => true, 'message' => $rotulo.': a TikTok já registra o envio ('.$estado.').'];
            }

            $pacoteLocal = LojaVirtualTiktokPacote::query()->where('loja_virtual_id', $lojaModel->getKey())->where('package_id', $pacoteId)->first();

            if ($pacoteLocal?->envio_solicitado_em !== null && $pacoteLocal->envio_solicitado_em->gt(now()->subMinutes(10))) {
                return $this->falha($rotulo.': envio solicitado há instantes; aguarde a TikTok processar e atualize.');
            }

            if (preg_match('/^[A-Za-z0-9_-]{1,40}$/', $pacoteId) !== 1) {
                return $this->falha($rotulo.': identificador de pacote inválido.');
            }

            $r = $this->cliente->executar($vinculo, 'POST', sprintf(self::API_ENVIO, $pacoteId), [], ['handover_method' => $metodo]);

            if (! $r['ok']) {
                $msg = (int) $r['codigo'] === self::CODIGO_SEM_NFE
                    ? 'a TikTok ainda não validou a NF-e deste pedido.'
                    : $this->limpar($r['message']);

                return $this->falha($rotulo.': '.$msg);
            }

            $this->marcarSolicitado($lojaModel, $pacoteId, $metodo);
            $this->conferirPedido($ctx, $lojaModel, $vinculo); // traz transportadora e rastreio já gerados

            return ['ok' => true, 'message' => $rotulo.': '.($metodo === 'PICKUP' ? 'coleta solicitada.' : 'envio solicitado (entrega na agência).')];
        } finally {
            $trava->release();
        }
    }

    /**
     * Busca a etiqueta oficial (PDF) e a deixa disponível por 2 minutos para quem pediu (nada é gravado em disco).
     *
     * @return array{ok: bool, message: string, token?: string}
     */
    public function etiqueta(Entrega $entrega, int $usuarioId): array
    {
        $ctx = $this->contextos([$entrega])[(int) $entrega->getKey()] ?? null;

        if ($ctx === null) {
            return $this->falha('Este pedido não é da TikTok Shop.');
        }

        $loja = $this->lojaConectada($ctx);

        if (is_string($loja)) {
            return $this->falha($loja);
        }

        [$lojaModel, $vinculo] = $loja;
        $rotulo = 'Pedido '.$ctx['order']->tiktok_order_id;
        $pacoteId = (string) ($ctx['pacote']?->package_id ?? '');

        if ($pacoteId === '') {
            $consulta = $this->conferirPedido($ctx, $lojaModel, $vinculo);
            $pacoteId = (string) (LojaVirtualTiktokPacote::query()->where('loja_virtual_id', $lojaModel->getKey())
                ->where('tiktok_order_id', $ctx['order']->tiktok_order_id)->value('package_id') ?? '');

            if (! $consulta['ok'] || $pacoteId === '') {
                return $this->falha($rotulo.': pacote não encontrado na TikTok.');
            }
        }

        if (preg_match('/^[A-Za-z0-9_-]{1,40}$/', $pacoteId) !== 1) {
            return $this->falha($rotulo.': identificador de pacote inválido.');
        }

        $r = $this->cliente->executar($vinculo, 'GET', sprintf(self::API_DOCUMENTOS, $pacoteId), ['document_type' => 'SHIPPING_LABEL', 'document_format' => 'PDF']);

        if (! $r['ok']) {
            $msg = (int) $r['codigo'] === self::CODIGO_ANTES_DO_ENVIO
                ? 'a etiqueta só fica disponível depois de solicitar o envio/coleta.'
                : $this->limpar($r['message']);

            return $this->falha($rotulo.': '.$msg);
        }

        $url = (string) ($r['data']['doc_url'] ?? '');
        $partes = parse_url($url);

        if ($url === '' || ($partes['scheme'] ?? '') !== 'https' || blank($partes['host'] ?? null)) {
            return $this->falha($rotulo.': a TikTok não devolveu a etiqueta.');
        }

        try {
            $resposta = Http::timeout(25)->get($url);
        } catch (\Throwable) {
            return $this->falha($rotulo.': não foi possível baixar a etiqueta da TikTok.');
        }

        $pdf = $resposta->successful() ? (string) $resposta->body() : '';

        if ($pdf === '' || strlen($pdf) > self::LIMITE_ETIQUETA_BYTES || ! str_starts_with($pdf, '%PDF')) {
            return $this->falha($rotulo.': a etiqueta devolvida pela TikTok não é um PDF válido.');
        }

        $token = Str::random(40);
        Cache::put('tiktok:etiqueta:'.$token, ['usuario' => $usuarioId, 'pdf' => base64_encode($pdf)], now()->addMinutes(2));

        LojaVirtualTiktokPacote::query()->where('loja_virtual_id', $lojaModel->getKey())->where('package_id', $pacoteId)
            ->update(['etiqueta_impressa_em' => now(), 'tracking_number' => $this->rastreioDoDocumento($r['data'], $ctx)]);

        return ['ok' => true, 'message' => $rotulo.': etiqueta pronta.', 'token' => $token];
    }

    /** PDF guardado (2 min) para o usuário que o pediu; null se expirou ou é de outro usuário. */
    public static function etiquetaPdf(string $token, int $usuarioId): ?string
    {
        $dado = Cache::get('tiktok:etiqueta:'.$token);

        if (! is_array($dado) || (int) ($dado['usuario'] ?? 0) !== $usuarioId) {
            return null;
        }

        $pdf = base64_decode((string) ($dado['pdf'] ?? ''), true);

        return $pdf === false || $pdf === '' ? null : $pdf;
    }

    /**
     * Atualiza rastreio/transportadora e a situação da NF-e dos pedidos TikTok das entregas (1 consulta por loja,
     * até 50 pedidos).
     *
     * @param  iterable<Entrega>  $entregas
     * @return array{ok: bool, message: string}
     */
    public function atualizar(iterable $entregas): array
    {
        $contextos = $this->contextos($entregas);

        if ($contextos === []) {
            return $this->falha('Nenhum pedido TikTok selecionado.');
        }

        $porLoja = [];

        foreach ($contextos as $ctx) {
            $porLoja[(int) $ctx['order']->loja_virtual_id][(string) $ctx['order']->tiktok_order_id] = $ctx;
        }

        $atualizados = 0;
        $erros = [];

        foreach ($porLoja as $lojaId => $pedidos) {
            $loja = LojaVirtual::query()->with('tiktok')->find($lojaId);
            $vinculo = $loja?->tiktok;

            if (! $loja || ! $vinculo || $vinculo->status !== LojaVirtualTiktok::STATUS_CONECTADA) {
                $erros[] = 'loja TikTok não conectada';

                continue;
            }

            foreach (array_chunk(array_keys($pedidos), 50) as $lote) {
                $r = $this->cliente->executar($vinculo, 'GET', self::API_PEDIDOS, ['ids' => implode(',', $lote)]);

                if (! $r['ok']) {
                    $erros[] = $this->limpar($r['message']);

                    continue;
                }

                foreach ((array) ($r['data']['orders'] ?? []) as $p) {
                    if (is_array($p) && isset($pedidos[(string) ($p['id'] ?? '')])) {
                        $this->aplicarPedido($loja, $pedidos[(string) $p['id']], $p);
                        $atualizados++;
                    }
                }
            }
        }

        if ($atualizados === 0) {
            return $this->falha($erros !== [] ? 'Não foi possível atualizar: '.$erros[0] : 'Nenhum pedido encontrado na TikTok.');
        }

        return ['ok' => true, 'message' => $atualizados === 1 ? 'Pedido TikTok atualizado.' : $atualizados.' pedidos TikTok atualizados.'];
    }

    /**
     * Histórico de rastreamento do pedido, sob demanda (1 requisição por clique; nada é gravado nem agendado).
     * Eventos em português, do mais recente para o mais antigo.
     *
     * @return array{ok: bool, message: string, eventos?: list<array{data: string, hora: string, descricao: string}>}
     */
    public function historicoRastreamento(Entrega $entrega): array
    {
        $ctx = $this->contextos([$entrega])[(int) $entrega->getKey()] ?? null;

        if ($ctx === null) {
            return $this->falha('Este pedido não é da TikTok Shop.');
        }

        $loja = $this->lojaConectada($ctx);

        if (is_string($loja)) {
            return $this->falha($loja);
        }

        $pedidoId = (string) $ctx['order']->tiktok_order_id;

        if (preg_match('/^[0-9]{1,30}$/', $pedidoId) !== 1) {
            return $this->falha('Identificador de pedido inválido.');
        }

        $r = $this->cliente->executar($loja[1], 'GET', sprintf(self::API_RASTREAMENTO, $pedidoId));

        if (! $r['ok']) {
            return $this->falha('Não foi possível consultar o rastreamento: '.$this->limpar($r['message']));
        }

        $eventos = [];

        foreach ((array) ($r['data']['tracking'] ?? []) as $e) {
            if (! is_array($e)) {
                continue;
            }

            $ms = (int) ($e['update_time_millis'] ?? 0);
            $quando = $ms > 0 ? ErpTimezone::toLocal(Carbon::createFromTimestampMs($ms)) : null;

            $eventos[] = [
                'ts' => $ms,
                'data' => $quando?->format('d/m/Y') ?? '—',
                'hora' => $quando?->format('H:i') ?? '—',
                'descricao' => TiktokRastreioTexto::traduzir((string) ($e['description'] ?? '')),
            ];
        }

        usort($eventos, static fn (array $a, array $b): int => $b['ts'] <=> $a['ts']);

        return [
            'ok' => true,
            'message' => $eventos === [] ? 'A transportadora ainda não registrou eventos de rastreamento.' : 'Histórico atualizado.',
            'eventos' => array_map(static fn (array $e): array => ['data' => $e['data'], 'hora' => $e['hora'], 'descricao' => $e['descricao']], array_slice($eventos, 0, 100)),
        ];
    }

    /**
     * Reenvio manual da NF-e de uma entrega TikTok (mesma rotina da 4.1, agora a partir do Controle de Expedição).
     *
     * @return array{ok: bool, message: string}
     */
    public function reenviarNfe(Entrega $entrega): array
    {
        $ctx = $this->contextos([$entrega])[(int) $entrega->getKey()] ?? null;

        if ($ctx === null) {
            return $this->falha('Este pedido não é da TikTok Shop.');
        }

        $r = $this->nfe->reenviarManual($ctx['order']);

        return ['ok' => $r['ok'], 'message' => 'Pedido '.$ctx['order']->tiktok_order_id.': '.$r['message']];
    }

    // ------------------------------------------------------------------ internos

    /**
     * Consulta o pedido na TikTok (1 requisição), grava o pacote e atualiza o envio da NF-e em andamento.
     *
     * @param  array<string, mixed>  $ctx
     * @return array{ok: bool, message: string, pedido?: array<string, mixed>}
     */
    private function conferirPedido(array $ctx, ?LojaVirtual $loja = null, ?LojaVirtualTiktok $vinculo = null): array
    {
        if ($loja === null || $vinculo === null) {
            $conectada = $this->lojaConectada($ctx);

            if (is_string($conectada)) {
                return ['ok' => false, 'message' => $conectada];
            }

            [$loja, $vinculo] = $conectada;
        }

        $r = $this->cliente->executar($vinculo, 'GET', self::API_PEDIDOS, ['ids' => (string) $ctx['order']->tiktok_order_id]);

        if (! $r['ok']) {
            return ['ok' => false, 'message' => $this->limpar($r['message'])];
        }

        foreach ((array) ($r['data']['orders'] ?? []) as $p) {
            if (is_array($p) && (string) ($p['id'] ?? '') === (string) $ctx['order']->tiktok_order_id) {
                $this->aplicarPedido($loja, $ctx, $p);

                return ['ok' => true, 'message' => 'ok', 'pedido' => $p];
            }
        }

        return ['ok' => false, 'message' => 'pedido não encontrado na TikTok.'];
    }

    /**
     * @param  array<string, mixed>  $ctx
     * @param  array<string, mixed>  $p
     */
    private function aplicarPedido(LojaVirtual $loja, array $ctx, array $p): void
    {
        TiktokPacoteRegistro::gravar((int) $loja->getKey(), $p, (int) $ctx['order']->getKey());

        $envio = $ctx['envio'] ?? null;

        if ($envio instanceof Envio && in_array($envio->status, [Envio::ENVIADO, Envio::PROCESSANDO], true)) {
            $resumo = ['novidades' => 0, 'enviadas' => 0, 'aceitas' => 0, 'rejeitadas' => 0, 'erros' => 0, 'requisicoes' => 0];
            $this->nfe->aplicarConsulta($loja, $envio, $p, $resumo);
        }
    }

    private function marcarSolicitado(LojaVirtual $loja, string $pacoteId, string $metodo, bool $somenteSeVazio = false): void
    {
        $q = LojaVirtualTiktokPacote::query()->where('loja_virtual_id', $loja->getKey())->where('package_id', $pacoteId);

        if ($somenteSeVazio) {
            $q->whereNull('envio_solicitado_em');
        }

        $q->update(['handover_method' => $metodo, 'envio_solicitado_em' => now()]);
    }

    /**
     * @param  array<string, mixed>  $ctx
     * @return array{0: LojaVirtual, 1: LojaVirtualTiktok}|string
     */
    private function lojaConectada(array $ctx): array|string
    {
        $loja = LojaVirtual::query()->with('tiktok')->find((int) $ctx['order']->loja_virtual_id);
        $vinculo = $loja?->tiktok;

        if (! $loja || ! $vinculo || $vinculo->status !== LojaVirtualTiktok::STATUS_CONECTADA || blank($vinculo->shop_id)) {
            return 'A loja TikTok não está conectada.';
        }

        $concedidos = array_values(array_map('strval', (array) $vinculo->granted_scopes));

        if ($concedidos !== [] && array_intersect(self::ESCOPO_FULFILLMENT, $concedidos) === []) {
            return 'O app TikTok não tem o escopo de fulfillment (seller.fulfillment.basic). Selecione-o no Partner Center e conecte a loja novamente.';
        }

        return [$loja, $vinculo];
    }

    /**
     * @param  array<string, mixed>  $dados
     * @param  array<string, mixed>  $ctx
     */
    private function rastreioDoDocumento(array $dados, array $ctx): ?string
    {
        $codigo = trim((string) ($dados['tracking_number'] ?? ''));

        return $codigo !== '' ? Str::limit($codigo, 80, '') : ($ctx['pacote']?->tracking_number);
    }

    /** @return array{ok: false, message: string} */
    private function falha(string $mensagem): array
    {
        return ['ok' => false, 'message' => $mensagem];
    }

    private function limpar(string $mensagem): string
    {
        return Str::limit(trim(preg_replace('/\s+/', ' ', $mensagem) ?? ''), 240, '');
    }
}

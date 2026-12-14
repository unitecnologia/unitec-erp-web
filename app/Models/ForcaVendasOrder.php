<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

#[Fillable([
    'uuid',
    'meli_order_id',
    'loja_virtual_id',
    'tiktok_order_id',
    'tiktok_atualizado_em',
    'integracao_pendencia',
    'device_uuid',
    'user_id',
    'empresa_id',
    'tipo',
    'cliente_id',
    'vendedor_id',
    'orcamento_id',
    'pedido_id',
    'venda_id',
    'total',
    'latitude',
    'longitude',
    'status',
    'situacao',
    'identificacao',
    'erro',
    'payload',
    'client_created_at',
    'received_at',
    'confirmed_at',
    'faturado_at',
    'canceled_at',
    'envio_whats_status',
    'numero_whatsapp',
])]
class ForcaVendasOrder extends Model
{
    public const TIPO_PEDIDO = 'pedido';

    public const TIPO_ORCAMENTO = 'orcamento';

    public const STATUS_IMPORTADO = 'importado';

    public const STATUS_ERRO = 'erro';

    public const SITUACAO_PENDENTE = 'pendente';

    public const SITUACAO_FINANCEIRO = 'financeiro';

    public const SITUACAO_CONFIRMADO = 'confirmado';

    public const SITUACAO_FATURADO = 'faturado';

    /**
     * Pedido TikTok faturado: situação logística exibida no Monitor no lugar de "Faturado" e no modal do Controle de
     * Expedição (estado da TikTok → [texto, cor]). Só apresentação: a situação interna não muda.
     */
    public const TIKTOK_LOGISTICA = [
        'AWAITING_SHIPMENT' => ['Em expedição', 'info'],
        'AWAITING_COLLECTION' => ['Aguardando coleta', 'info'],
        'IN_TRANSIT' => ['Em trânsito', 'primary'],
        'DELIVERED' => ['Entregue', 'success'],
        'COMPLETED' => ['Concluído', 'success'],
    ];

    public const SITUACAO_CANCELADO = 'cancelado';

    /** Pendências de pedidos de marketplace (coluna integracao_pendencia), exibidas no Monitor. */
    public const PENDENCIA_RESERVA = 'reserva';

    public const PENDENCIA_SEM_VINCULO = 'sem_vinculo';

    public const PENDENCIA_CONFERIR = 'conferir';

    public const PENDENCIA_CANCELADO_FATURADO = 'cancelado_faturado';

    protected $table = 'forca_vendas_orders';

    /**
     * @return array<string, string>
     */
    public static function pendenciaLabels(): array
    {
        return [
            self::PENDENCIA_RESERVA => 'Reserva de estoque pendente',
            self::PENDENCIA_SEM_VINCULO => 'Itens sem vínculo de SKU',
            self::PENDENCIA_CONFERIR => 'Pedido alterado na plataforma: conferir',
            self::PENDENCIA_CANCELADO_FATURADO => 'Cancelado na plataforma após faturar: conferir',
        ];
    }

    /**
     * Pendência de integração ainda relevante para o Monitor (some ao cancelar; ao faturar só sobra o aviso de
     * cancelamento na plataforma, que exige conferência manual).
     */
    public function pendenciaLabel(): ?string
    {
        $codigo = (string) ($this->integracao_pendencia ?? '');

        if ($codigo === '' && $this->tiktokEmEspera()) {
            return 'Em espera na TikTok: aguarde a liberação';
        }

        if ($codigo === '' && $this->tiktokValoresDivergentes() !== null) {
            return 'Valores divergentes: conferir antes de faturar';
        }

        if ($codigo === '' && $this->tiktokDadosCompradorPendentes() !== null) {
            return 'Dados do comprador incompletos (NF-e)';
        }

        if ($codigo === '' || $this->situacao === self::SITUACAO_CANCELADO) {
            return null;
        }

        if ($this->situacao === self::SITUACAO_FATURADO && $codigo !== self::PENDENCIA_CANCELADO_FATURADO) {
            return null;
        }

        return self::pendenciaLabels()[$codigo] ?? 'Pendência de integração';
    }

    /**
     * A coluna tiktok_order_id existe? Resultado em cache (sem consultar o schema a cada atualização do Monitor):
     * "existe" fica para sempre; "não existe" vale por 10 min (ou até o cache ser limpo na atualização).
     */
    public static function temColunaTiktok(): bool
    {
        $chave = 'erp:fvo:tem_tiktok_order_id';
        $guardado = Cache::get($chave);

        if ($guardado !== null) {
            return (int) $guardado === 1;
        }

        $existe = Schema::hasColumn('forca_vendas_orders', 'tiktok_order_id');

        if ($existe) {
            Cache::forever($chave, 1);
        } else {
            Cache::put($chave, 0, now()->addMinutes(10));
        }

        return $existe;
    }

    /**
     * Pendência fiscal de um pedido TikTok Shop já faturado: a TikTok ainda espera a NF-e (modelo 55) e o envio
     * automático do XML não terminou. Exclusivo da TikTok; null = sem pendência (ou já aceita/dispensada).
     * Custo: nenhuma consulta fora de pedido TikTok faturado que ainda exige nota; 1 consulta indexada nele.
     *
     * @return array{label: string, color: string, detalhe: string}|null
     */
    public function tiktokFiscalStatus(): ?array
    {
        if (blank($this->tiktok_order_id) || $this->situacao !== self::SITUACAO_FATURADO || blank($this->loja_virtual_id)) {
            return null;
        }

        $payload = is_array($this->payload) ? $this->payload : [];
        $nota = strtoupper((string) (($payload['tiktok_pedido']['nota_fiscal'] ?? '')));

        if (! in_array($nota, ['NEED_INVOICE', 'INVOICE_PROCESSING'], true)
            || strtoupper((string) ($payload['tiktok_status'] ?? '')) !== 'AWAITING_SHIPMENT'
            || ! LojaVirtualTiktokNfeEnvio::tabelaExiste()) {
            return null;
        }

        $envio = LojaVirtualTiktokNfeEnvio::query()
            ->where('loja_virtual_id', $this->loja_virtual_id)
            ->where('tiktok_order_id', $this->tiktok_order_id)
            ->orderByDesc('id')
            ->first(['status', 'tentativas', 'ultimo_erro']);

        $erro = filled($envio?->ultimo_erro) ? ' '.$envio->ultimo_erro : '';

        return match (true) {
            $envio === null => ['label' => 'NF-e pendente', 'color' => 'warning', 'detalhe' => 'NF-e: a TikTok aguarda a nota; ainda não há NF-e modelo 55 autorizada para enviar.'],
            $envio->status === LojaVirtualTiktokNfeEnvio::PENDENTE && (int) $envio->tentativas > 0 => ['label' => 'NF-e: reenvio agendado', 'color' => 'warning', 'detalhe' => 'NF-e: nova tentativa de envio agendada.'.$erro],
            $envio->status === LojaVirtualTiktokNfeEnvio::PENDENTE => ['label' => 'NF-e: fila de envio', 'color' => 'info', 'detalhe' => 'NF-e: na fila para envio à TikTok.'],
            $envio->status === LojaVirtualTiktokNfeEnvio::ENVIADO => ['label' => 'NF-e enviada', 'color' => 'info', 'detalhe' => 'NF-e: XML enviado, aguardando a TikTok validar.'],
            $envio->status === LojaVirtualTiktokNfeEnvio::PROCESSANDO => ['label' => 'NF-e em análise', 'color' => 'info', 'detalhe' => 'NF-e: a TikTok está validando o XML.'],
            // Só apresentação (igual ao Controle de Expedição): rejeição presumida pelo prazo de espera não é confirmada.
            $envio->status === LojaVirtualTiktokNfeEnvio::REJEITADO && $envio->ultimo_erro === \App\Support\TikTokShop\TiktokNfeEnvioService::MOTIVO_NAO_VALIDADA => ['label' => 'NF-e não validada', 'color' => 'danger', 'detalhe' => 'A TikTok ainda não validou a NF-e dentro do prazo de espera (não é uma rejeição confirmada). Confira o XML e use Reenviar NF-e no Controle de Expedição.'],
            $envio->status === LojaVirtualTiktokNfeEnvio::REJEITADO => ['label' => 'NF-e rejeitada', 'color' => 'danger', 'detalhe' => 'NF-e rejeitada pela TikTok.'.$erro],
            $envio->status === LojaVirtualTiktokNfeEnvio::ERRO => ['label' => 'Erro no envio da NF-e', 'color' => 'danger', 'detalhe' => 'NF-e: erro no envio.'.$erro],
            default => null,
        };
    }

    /** Pedido TikTok Shop ainda ON_HOLD (aceito, mas não liberado pela plataforma) e em aberto no ERP. */
    public function tiktokEmEspera(): bool
    {        if (blank($this->tiktok_order_id)
            || in_array($this->situacao, [self::SITUACAO_CANCELADO, self::SITUACAO_FATURADO], true)) {
            return false;
        }

        $payload = is_array($this->payload) ? $this->payload : [];

        return strtoupper((string) ($payload['tiktok_status'] ?? '')) === 'ON_HOLD';
    }

    /**
     * Motivo que impede o faturamento de um pedido TikTok Shop (null = pode faturar). Pedidos de outras origens
     * nunca são bloqueados aqui (sem tiktok_order_id retorna na hora).
     */
    public function bloqueioFaturamentoTiktok(): ?string
    {
        if (blank($this->tiktok_order_id)) {
            return null;
        }

        if ($this->tiktokEmEspera()) {
            return 'Pedido em espera na TikTok Shop (ON_HOLD): aguarde a liberação pela plataforma para faturar.';
        }

        $pendencia = match ((string) ($this->integracao_pendencia ?? '')) {
            self::PENDENCIA_RESERVA => 'Reserva de estoque pendente: resolva a pendência do pedido TikTok Shop antes de faturar.',
            self::PENDENCIA_SEM_VINCULO => 'Pedido TikTok Shop com itens sem vínculo de SKU: vincule os produtos antes de faturar.',
            default => null,
        };

        return $pendencia ?? $this->tiktokValoresDivergentes() ?? $this->tiktokDadosCompradorPendentes();
    }

    /**
     * Pedido TikTok com NF-e exigida pela plataforma e cadastro do comprador incompleto (ou Consumidor Final).
     * Estado gravado em payload.comprador_nfe pela importação (sem consulta ao banco aqui). Só pedido em aberto.
     */
    public function tiktokDadosCompradorPendentes(): ?string
    {
        if (blank($this->tiktok_order_id)
            || in_array($this->situacao, [self::SITUACAO_CANCELADO, self::SITUACAO_FATURADO], true)) {
            return null;
        }

        $payload = is_array($this->payload) ? $this->payload : [];
        $estado = is_array($payload['comprador_nfe'] ?? null) ? $payload['comprador_nfe'] : [];

        if (($estado['pendente'] ?? false) !== true) {
            return null;
        }

        $faltando = array_values(array_filter(array_map('strval', (array) ($estado['faltando'] ?? []))));

        return 'Dados do comprador incompletos para a NF-e exigida pela TikTok'
            .($faltando !== [] ? ' (faltando: '.implode(', ', $faltando).')' : '')
            .'. Complete o cadastro do cliente do pedido antes de faturar.';
    }

    /**
     * Divergência de valores (> R$ 0,05) entre o que a TikTok informa e o calculado pelos itens; bloqueia o faturamento.
     * Guardada em payload.valores.divergencia (independe do código de pendência). Só pedidos TikTok em aberto.
     */
    public function tiktokValoresDivergentes(): ?string
    {
        if (blank($this->tiktok_order_id)
            || in_array($this->situacao, [self::SITUACAO_CANCELADO, self::SITUACAO_FATURADO], true)) {
            return null;
        }

        $payload = is_array($this->payload) ? $this->payload : [];
        $mensagem = trim((string) ($payload['valores']['divergencia'] ?? ''));

        return $mensagem === '' ? null : $mensagem;
    }

    /** Detalhe da pendência (ex.: motivo da falha de reserva), sem dados pessoais. */
    public function pendenciaDetalhe(): ?string
    {
        $payload = is_array($this->payload) ? $this->payload : [];
        $detalhe = trim((string) ($payload['pendencia_msg'] ?? ''));

        if (blank($this->integracao_pendencia)) {
            return $this->tiktokValoresDivergentes() ?? $this->tiktokDadosCompradorPendentes();
        }

        return $detalhe === '' ? null : $detalhe;
    }

    protected function casts(): array
    {
        return [
            'total' => 'decimal:2',
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'payload' => 'array',
            'client_created_at' => 'datetime',
            'received_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'faturado_at' => 'datetime',
            'canceled_at' => 'datetime',
            'em_edicao_fv' => 'boolean',
            'em_edicao_fv_at' => 'datetime',
            'em_edicao_erp' => 'boolean',
            'em_edicao_erp_at' => 'datetime',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function situacaoLabels(): array
    {
        return [
            self::SITUACAO_PENDENTE => 'Pendente',
            self::SITUACAO_FINANCEIRO => 'Financeiro',
            self::SITUACAO_CONFIRMADO => 'Confirmado',
            self::SITUACAO_FATURADO => 'Faturado',
            self::SITUACAO_CANCELADO => 'Cancelado',
        ];
    }

    public function situacaoLabel(): string
    {
        return self::situacaoLabels()[$this->situacao] ?? 'Pendente';
    }

    /**
     * Cor (paleta Filament) usada no badge/linha da situação.
     */
    public function situacaoColor(): string
    {
        return match ($this->situacao) {
            self::SITUACAO_PENDENTE => 'gray',
            self::SITUACAO_FINANCEIRO => 'warning',
            self::SITUACAO_CONFIRMADO => 'info',
            self::SITUACAO_FATURADO => 'success',
            self::SITUACAO_CANCELADO => 'danger',
            default => 'gray',
        };
    }

    public function temRestricaoFinanceira(): bool
    {
        if ($this->situacao === self::SITUACAO_FINANCEIRO) {
            return true;
        }

        $payload = is_array($this->payload) ? $this->payload : [];

        return ! empty($payload['restricao_financeira']);
    }

    /**
     * Resumo estruturado para o modal de liberação (motivos + situação).
     *
     * @return array{motivos: list<string>, situacao: list<array{label: string, valor: string}>}
     */
    public function financeiroResumo(): array
    {
        $payload = is_array($this->payload) ? $this->payload : [];
        $money = static fn (float $v): string => 'R$ '.number_format($v, 2, ',', '.');

        $hasSnapshot = array_key_exists('credito_total_aberto', $payload)
            || array_key_exists('credito_limite', $payload)
            || ! empty($payload['credito_titulos_vencidos'])
            || ! empty($payload['credito_limite_excedido'])
            || ! empty($payload['credito_boleto_atrasado']);

        if (! $hasSnapshot) {
            $texto = trim((string) ($payload['credito_motivo'] ?? ''));

            return [
                'motivos' => [$texto !== '' ? $texto : 'Pendência financeira informada pelo aplicativo.'],
                'situacao' => [],
            ];
        }

        $motivos = [];
        if (! empty($payload['credito_titulos_vencidos'])) {
            $motivos[] = 'Títulos vencidos: '.$money((float) ($payload['credito_titulos_vencidos_saldo'] ?? 0));
        }
        if (! empty($payload['credito_boleto_atrasado'])) {
            $motivos[] = 'Boletos vencidos: '.$money((float) ($payload['credito_boleto_saldo'] ?? 0));
        }
        if (! empty($payload['credito_limite_excedido'])) {
            $motivos[] = 'Limite insuficiente / excedido';
        }
        if (! empty($payload['credito_cliente_em_debito']) && empty($payload['credito_titulos_vencidos'])) {
            $motivos[] = 'Cliente com débitos em aberto';
        }

        $limiteVal = (float) ($payload['credito_limite'] ?? 0);
        $situacao = [
            ['label' => 'Em aberto', 'valor' => $money((float) ($payload['credito_total_aberto'] ?? 0))],
        ];
        if (! empty($payload['credito_titulos_vencidos'])) {
            $situacao[] = [
                'label' => 'Vencidos',
                'valor' => $money((float) ($payload['credito_titulos_vencidos_saldo'] ?? 0)),
            ];
        }
        $situacao[] = [
            'label' => 'Limite',
            'valor' => $limiteVal > 0 ? $money($limiteVal) : 'não cadastrado',
        ];
        if ($limiteVal > 0) {
            $situacao[] = [
                'label' => 'Disponível',
                'valor' => $money((float) ($payload['credito_disponivel'] ?? 0)),
            ];
        }
        $situacao[] = [
            'label' => 'Pedido',
            'valor' => $money((float) ($payload['credito_total_pedido'] ?? $this->total)),
        ];
        $situacao[] = [
            'label' => 'Aberto após pedido',
            'valor' => $money((float) ($payload['credito_aberto_apos_pedido'] ?? 0)),
        ];
        if ($limiteVal > 0) {
            $situacao[] = [
                'label' => 'Disponível após',
                'valor' => $money((float) ($payload['credito_disponivel_apos_pedido'] ?? 0)),
            ];
        }

        return [
            'motivos' => $motivos,
            'situacao' => $situacao,
        ];
    }

    /**
     * Texto resumido da restrição financeira (vindo do app).
     */
    public function motivoFinanceiro(): string
    {
        $payload = is_array($this->payload) ? $this->payload : [];
        $motivo = trim((string) ($payload['credito_motivo'] ?? ''));
        if ($motivo !== '') {
            return $motivo;
        }

        $resumo = $this->financeiroResumo();
        $linhas = [];
        if ($resumo['motivos'] !== []) {
            $linhas[] = 'MOTIVOS:';
            foreach ($resumo['motivos'] as $m) {
                $linhas[] = '• '.$m;
            }
        }
        if ($resumo['situacao'] !== []) {
            if ($linhas !== []) {
                $linhas[] = '';
            }
            $linhas[] = 'SITUAÇÃO:';
            foreach ($resumo['situacao'] as $row) {
                $linhas[] = $row['label'].': '.$row['valor'];
            }
        }

        return $linhas !== []
            ? implode("\n", $linhas)
            : 'Pendência financeira informada pelo aplicativo.';
    }

    public function clienteNome(): string
    {
        $payload = $this->payload ?? [];

        return $this->cliente?->nome_razao
            ?? ($payload['cliente_nome'] ?? null)
            ?? ($this->cliente_id ? '#' . $this->cliente_id : '—');
    }

    /**
     * Data/hora em que a venda foi registrada no app (não a sincronização).
     */
    public function dataAberturaAt(): ?\Illuminate\Support\Carbon
    {
        return $this->client_created_at ?? $this->received_at;
    }

    public function enviouEmail(): bool
    {
        $status = mb_strtoupper(trim((string) ($this->envio_whats_status ?? '')), 'UTF-8');

        return $status === 'E'
            || $status === 'E/W'
            || str_contains($status, 'EMAIL')
            || str_contains($status, 'E-MAIL');
    }

    public function enviouWhatsApp(): bool
    {
        $status = mb_strtoupper(trim((string) ($this->envio_whats_status ?? '')), 'UTF-8');

        if ($status === '' || $status === 'E') {
            return false;
        }

        if ($status === 'W' || $status === 'E/W') {
            return true;
        }

        return ! str_contains($status, 'EMAIL') && ! str_contains($status, 'E-MAIL');
    }

    /**
     * Resumo de envio para a grade: E | W | E/W | —.
     */
    public function envioListaLabel(): string
    {
        $email = $this->enviouEmail();
        $whats = $this->enviouWhatsApp();

        if ($email && $whats) {
            return 'E/W';
        }

        if ($email) {
            return 'E';
        }

        if ($whats) {
            return 'W';
        }

        return '—';
    }

    public function registrarEnvioEmail(): void
    {
        $this->forceFill([
            'envio_whats_status' => $this->enviouWhatsApp() ? 'E/W' : 'E',
        ])->save();
    }

    public function registrarEnvioWhatsApp(?string $numero = null): void
    {
        $payload = [
            'envio_whats_status' => $this->enviouEmail() ? 'E/W' : 'W',
        ];

        $fone = trim((string) $numero);

        if ($fone !== '') {
            $payload['numero_whatsapp'] = $fone;
        }

        $this->forceFill($payload)->save();
    }

    public function orcamento(): BelongsTo
    {
        return $this->belongsTo(Orcamento::class);
    }

    public function pedido(): BelongsTo
    {
        return $this->belongsTo(Pedido::class);
    }

    /**
     * Documento de linhas do pedido (DAV). Orçamento do app continua em orcamento().
     */
    public function documentoPedido(): ?Pedido
    {
        return $this->pedido;
    }

    public function venda(): BelongsTo
    {
        return $this->belongsTo(Venda::class);
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function pixCobrancasPedido(): HasMany
    {
        return $this->hasMany(PixCobranca::class, 'order_uuid', 'uuid')
            ->where('origem', PixCobranca::ORIGEM_PEDIDO);
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'cliente_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function vendedor(): BelongsTo
    {
        return $this->belongsTo(Vendedor::class, 'vendedor_id');
    }
}

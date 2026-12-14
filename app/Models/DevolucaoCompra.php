<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

#[Fillable([
    'empresa_id',
    'codigo_legado',
    'numero',
    'situacao',
    'tipo_devolucao',
    'data',
    'hora',
    'compra_id',
    'compra_numero',
    'fornecedor_id',
    'fornecedor_nome',
    'usuario_id',
    'observacoes',
    'troca_em_garantia',
    'total',
])]
class DevolucaoCompra extends Model
{
    protected $table = 'devolucoes_compra';

    public const SITUACAO_ABERTA = 'aberta';

    public const SITUACAO_FINALIZADA = 'finalizada';

    public const SITUACAO_CANCELADA = 'cancelada';

    public const TIPO_PARCIAL = 'parcial';

    public const TIPO_TOTAL = 'total';

    /**
     * @return array<string, string>
     */
    public static function situacaoLabels(): array
    {
        return [
            self::SITUACAO_ABERTA => 'Aberta',
            self::SITUACAO_FINALIZADA => 'Finalizada',
            self::SITUACAO_CANCELADA => 'Cancelada',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function tipoLabels(): array
    {
        return [
            self::TIPO_PARCIAL => 'Parcial',
            self::TIPO_TOTAL => 'Total',
        ];
    }

    public function situacaoLabel(): string
    {
        return static::situacaoLabels()[$this->situacao] ?? mb_strtoupper((string) $this->situacao, 'UTF-8');
    }

    public function tipoLabel(): string
    {
        return static::tipoLabels()[$this->tipo_devolucao] ?? (string) ($this->tipo_devolucao ?: '—');
    }

    public function fornecedorNome(): string
    {
        if (filled($this->fornecedor_nome)) {
            return (string) $this->fornecedor_nome;
        }

        return (string) ($this->fornecedor?->nome_razao ?? '—');
    }

    public function horaExibicao(): ?string
    {
        if ($this->hora === null) {
            return null;
        }

        return substr((string) $this->hora, 0, 5);
    }

    public function isEditable(): bool
    {
        return $this->situacao === self::SITUACAO_ABERTA;
    }

    /** Chave da sequência em venda_numero_sequencias (numeração global, como sempre foi). */
    public const SEQUENCIA_CHAVE = 'devolucao_compra';

    /**
     * Próximo número (global, sem zeros à esquerda: max + 1, como antes).
     *
     * Reserva pela linha da sequência com lock (mesmo padrão de CargaNumeroService):
     * gravações simultâneas esperam o commit da anterior e não repetem o número.
     * O MAX é uma única agregação no banco — não carrega os registros.
     * Quando chamado dentro de uma transação (gravação), o lock vale até o commit.
     */
    public static function nextNumero(): string
    {
        return DB::transaction(function (): string {
            $agora = now();

            DB::table('venda_numero_sequencias')->insertOrIgnore([
                'chave' => self::SEQUENCIA_CHAVE,
                'ultimo_numero' => 0,
                'created_at' => $agora,
                'updated_at' => $agora,
            ]);

            $sequencia = DB::table('venda_numero_sequencias')
                ->where('chave', self::SEQUENCIA_CHAVE)
                ->lockForUpdate()
                ->first();

            // Nunca abaixo do maior número já gravado (inclui importados/legado e canceladas).
            $proximo = max((int) ($sequencia->ultimo_numero ?? 0), static::maxNumeroExistente()) + 1;

            DB::table('venda_numero_sequencias')
                ->where('chave', self::SEQUENCIA_CHAVE)
                ->update(['ultimo_numero' => $proximo, 'updated_at' => now()]);

            return (string) $proximo;
        });
    }

    public static function maxNumeroExistente(): int
    {
        $expr = DB::connection()->getDriverName() === 'sqlite'
            ? 'MAX(CAST(numero AS INTEGER))'
            : 'MAX(CAST(numero AS UNSIGNED))';

        return max(0, (int) (static::query()->toBase()->selectRaw("{$expr} as max_numero")->value('max_numero') ?? 0));
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function compra(): BelongsTo
    {
        return $this->belongsTo(Compra::class);
    }

    public function fornecedor(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'fornecedor_id');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usuario_id');
    }

    public function itens(): HasMany
    {
        return $this->hasMany(DevolucaoCompraItem::class, 'devolucao_compra_id');
    }

    public function nfe(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(Nfe::class, 'devolucao_compra_id')
            ->whereNot('status', Nfe::STATUS_CANCELADA);
    }

    public function isTrocaEmGarantia(): bool
    {
        return (bool) $this->troca_em_garantia;
    }

    protected function casts(): array
    {
        return [
            'data' => 'date',
            'hora' => 'string',
            'troca_em_garantia' => 'boolean',
            'total' => 'decimal:2',
        ];
    }
}

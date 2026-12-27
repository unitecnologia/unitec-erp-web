<?php

namespace App\Support\Erp\Nfce;

use App\Models\PdvVendaNfce;
use App\Support\Fiscal\NfceSubstituicaoService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Contingência que substituiu uma original enviada sem resposta e cuja original ainda não foi
 * regularizada (cancelamento por substituição ou inutilização). Só o F5 do operador regulariza:
 * enquanto houver pendência, a substituta fica na aba Contingência mesmo já autorizada.
 */
final class NfceSubstituicaoPendente
{
    private static bool $tabelaExiste = false;

    /**
     * Filtro de status da aba. Na Contingência inclui a substituta já transmitida com a original
     * pendente; sem pendência no banco, é o mesmo whereIn de sempre.
     *
     * @param  Builder<PdvVendaNfce>  $query
     */
    public static function filtrarAba(Builder $query, string $table, string $tab): void
    {
        $statuses = PdvVendaNfce::statusesForTab($tab);

        if ($tab !== PdvVendaNfce::TAB_CONTINGENCIA || ! self::haPendentes()) {
            $query->whereIn("{$table}.status", $statuses);

            return;
        }

        $query->where(fn (Builder $q) => $q->whereIn("{$table}.status", $statuses)
            ->orWhereIn("{$table}.id", self::idsSubstitutas()));
    }

    /**
     * Substitutas já fora do status contingência (autorizadas/canceladas) com a original pendente,
     * dentro dos filtros da tela — somam no contador da aba Contingência.
     *
     * @param  Builder<PdvVendaNfce>  $querySemAba
     */
    public static function contarForaDaContingencia(Builder $querySemAba): int
    {
        if (! self::haPendentes()) {
            return 0;
        }

        $table = $querySemAba->getModel()->getTable();

        return (int) (clone $querySemAba)->toBase()
            ->cloneWithout(['columns', 'orders', 'groups', 'havings', 'limit', 'offset'])
            ->cloneWithoutBindings(['select', 'order'])
            ->where("{$table}.status", '!=', PdvVendaNfce::STATUS_CONTINGENCIA)
            ->whereIn("{$table}.id", self::idsSubstitutas())
            ->count();
    }

    public static function existe(int $substitutaId): bool
    {
        return self::linha($substitutaId) !== null;
    }

    /**
     * @return object{numero: int|string, ultimo_retorno: string|null}|null
     */
    public static function linha(int $substitutaId): ?object
    {
        if ($substitutaId <= 0 || ! self::tabelaExiste()) {
            return null;
        }

        return DB::table(NfceSubstituicaoService::TABELA)
            ->where('pdv_venda_nfce_id', $substitutaId)
            ->where('situacao', NfceSubstituicaoService::PENDENTE)
            ->orderBy('id')
            ->first(['numero', 'ultimo_retorno']);
    }

    /**
     * Situação mais recente da original desta substituta (para o aviso após o F5).
     *
     * @return object{numero: int|string, situacao: string, ultimo_retorno: string|null}|null
     */
    public static function resultado(int $substitutaId): ?object
    {
        if ($substitutaId <= 0 || ! self::tabelaExiste()) {
            return null;
        }

        return DB::table(NfceSubstituicaoService::TABELA)
            ->where('pdv_venda_nfce_id', $substitutaId)
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->first(['numero', 'situacao', 'ultimo_retorno']);
    }

    /**
     * Rodapé amarelo da aba Contingência para a substituta já transmitida.
     *
     * @return array{titulo: string, motivo: string, ajuda: string}|null
     */
    public static function avisoRodape(PdvVendaNfce $record): ?array
    {
        $linha = self::linha((int) $record->id);

        if ($linha === null) {
            return null;
        }

        $numero = str_pad((string) $record->numero, 6, '0', STR_PAD_LEFT);
        $original = str_pad((string) $linha->numero, 6, '0', STR_PAD_LEFT);

        return [
            'titulo' => 'NFC-e '.$numero.' transmitida — original '.$original.' pendente',
            'motivo' => trim((string) $linha->ultimo_retorno),
            'ajuda' => 'A NFC-e '.$original.' foi enviada no fechamento da venda sem resposta da SEFAZ e substituída por esta contingência. '
                .'Use F5 | Transmitir para consultar a original: autorizada é cancelada por substituição; não recebida tem o número inutilizado.',
        ];
    }

    private static function haPendentes(): bool
    {
        return self::tabelaExiste()
            && DB::table(NfceSubstituicaoService::TABELA)->where('situacao', NfceSubstituicaoService::PENDENTE)->exists();
    }

    private static function idsSubstitutas(): \Illuminate\Database\Query\Builder
    {
        return DB::table(NfceSubstituicaoService::TABELA)
            ->select('pdv_venda_nfce_id')
            ->where('situacao', NfceSubstituicaoService::PENDENTE);
    }

    private static function tabelaExiste(): bool
    {
        if (self::$tabelaExiste) {
            return true;
        }

        try {
            return self::$tabelaExiste = Schema::hasTable(NfceSubstituicaoService::TABELA);
        } catch (Throwable) {
            return false;
        }
    }
}

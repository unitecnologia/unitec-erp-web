<?php

namespace App\Support\Erp\Nfce;

use App\Models\PdvVenda;
use App\Models\PdvVendaNfce;
use App\Support\Fiscal\NfceSubstituicaoService;
use App\Support\Fiscal\NfceXmlProtocolo;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * NFC-e original cancelada por substituição (evento 110112). É um documento fiscal próprio, mas fica
 * só em nfce_substituicoes: a venda guarda a substituta em pdv_venda_nfce. A tela operacional de
 * NFC-e não lista essas originais. Elas entram no relatório F7, no pacote de XMLs e no Portal do
 * Contador pelo fechamento da venda. O valor é o total da venda, que é o vNF da original
 * (a substituta repete a mesma venda).
 */
final class NfceSubstituidasCanceladas
{
    /** Marca do registro montado em memória (nunca gravado) para a grade. */
    public const OPERACAO = 'substituicao_original';

    /** Teto de segurança da ordenação conjunta na grade. */
    private const LIMITE_LINHAS = 2000;

    /** Busca da tela feita nos dados da própria original; as demais colunas seguem a venda. */
    private const BUSCA_NA_ORIGINAL = [
        'serie' => 's.serie',
        'numero' => 's.numero',
        'chave' => 's.chave_original',
        'protocolo' => 's.protocolo_original',
    ];

    /** Só guarda o "sim": no worker a tabela pode surgir por migration sem reiniciar o processo. */
    private static bool $tabelaExiste = false;

    /**
     * Originais canceladas da empresa no período (fechamento da venda), com os filtros da tela.
     *
     * @param  (callable(Builder<PdvVendaNfce>): void)|null  $buscaPelaVenda  aplica a busca da tela (CPF, caixa, usuário…) numa query de NFC-e
     */
    public static function query(
        ?int $empresaId,
        string $de,
        string $ate,
        string $chave = '',
        string $coluna = '',
        string $termo = '',
        ?callable $buscaPelaVenda = null,
    ): ?QueryBuilder {
        if (! $empresaId || ! self::tabelaExiste()) {
            return null;
        }

        $query = DB::table(NfceSubstituicaoService::TABELA.' as s')
            ->join((new PdvVenda)->getTable().' as v', 'v.id', '=', 's.pdv_venda_id')
            ->where('s.situacao', NfceSubstituicaoService::CANCELADA)
            ->where('s.empresa_id', $empresaId);

        if (trim($de) !== '') {
            $query->where('v.fechado_em', '>=', Carbon::parse($de)->startOfDay());
        }

        if (trim($ate) !== '') {
            $query->where('v.fechado_em', '<', Carbon::parse($ate)->addDay()->startOfDay());
        }

        $digits = preg_replace('/\D/', '', $chave) ?? '';
        if ($digits !== '') {
            $query->where('s.chave_original', 'like', '%'.$digits.'%');
        }

        $termo = mb_strtoupper(trim($termo), 'UTF-8');
        if ($termo === '') {
            return $query;
        }

        $coluna = $coluna !== '' ? $coluna : 'numero';
        if (isset(self::BUSCA_NA_ORIGINAL[$coluna])) {
            return $query->where(self::BUSCA_NA_ORIGINAL[$coluna], 'like', '%'.$termo.'%');
        }

        if ($buscaPelaVenda === null) {
            return $query->whereRaw('1 = 0');
        }

        // Poucas originais no período: aplica a busca da venda só nas candidatas.
        $candidatas = (clone $query)->limit(self::LIMITE_LINHAS)->pluck('s.pdv_venda_id')->filter()->unique()->values()->all();
        if ($candidatas === []) {
            return $query->whereRaw('1 = 0');
        }

        $nfces = PdvVendaNfce::query();
        $nfces->whereIn($nfces->getModel()->getTable().'.pdv_venda_id', $candidatas);
        $buscaPelaVenda($nfces);
        $vendas = $nfces->distinct()->pluck($nfces->getModel()->getTable().'.pdv_venda_id')->all();

        return $vendas === []
            ? $query->whereRaw('1 = 0')
            : $query->whereIn('s.pdv_venda_id', $vendas);
    }

    /**
     * @return array{qtd: int, valor: float}
     */
    public static function resumo(?QueryBuilder $query): array
    {
        if ($query === null) {
            return ['qtd' => 0, 'valor' => 0.0];
        }

        $total = $query->getGrammar()->wrap('v.total');
        $row = (clone $query)->selectRaw('COUNT(*) as qtd, COALESCE(SUM('.$total.'), 0) as valor')->first();

        return [
            'qtd' => (int) ($row->qtd ?? 0),
            'valor' => round((float) ($row->valor ?? 0), 2),
        ];
    }

    /**
     * Chaves leves de ordenação (sem XML) para intercalar com as canceladas da grade.
     *
     * @return list<array{id: int, fechado_em: string, numero: int}>
     */
    public static function ordenacao(?QueryBuilder $query): array
    {
        if ($query === null) {
            return [];
        }

        return (clone $query)
            ->orderBy('s.id')
            ->limit(self::LIMITE_LINHAS)
            ->get(['s.id', 'v.fechado_em', 's.numero'])
            ->map(static fn ($row): array => [
                'id' => (int) $row->id,
                'fechado_em' => (string) ($row->fechado_em ?? ''),
                'numero' => (int) $row->numero,
            ])
            ->all();
    }

    /**
     * Registros em memória para a grade (id negativo; nunca são salvos nem selecionáveis).
     *
     * @param  list<int>  $ids  ids de nfce_substituicoes
     * @return array<int, PdvVendaNfce> por id de nfce_substituicoes
     */
    public static function registrosGrade(array $ids): array
    {
        if ($ids === [] || ! self::tabelaExiste()) {
            return [];
        }

        $linhas = DB::table(NfceSubstituicaoService::TABELA)
            ->whereIn('id', $ids)
            ->get(['id', 'empresa_id', 'pdv_venda_nfce_id', 'pdv_venda_id', 'serie', 'numero', 'chave_original', 'protocolo_original']);

        $substitutas = PdvVendaNfce::query()
            ->whereIn('id', $linhas->pluck('pdv_venda_nfce_id')->filter()->unique()->values()->all())
            ->pluck('numero', 'id');

        $out = [];
        foreach ($linhas as $linha) {
            $registro = (new PdvVendaNfce)->forceFill([
                'id' => -1 * (int) $linha->id,
                'pdv_venda_id' => $linha->pdv_venda_id,
                'empresa_id' => $linha->empresa_id,
                'serie' => $linha->serie,
                'numero' => $linha->numero,
                'chave' => $linha->chave_original,
                'protocolo' => $linha->protocolo_original,
                'status' => PdvVendaNfce::STATUS_CANCELADA,
                'simulada' => false,
                'operacao' => self::OPERACAO,
            ]);
            $registro->setAttribute('substituta_numero', $substitutas[$linha->pdv_venda_nfce_id] ?? null);
            $out[(int) $linha->id] = $registro;
        }

        return $out;
    }

    /**
     * Mesmos registros da grade para o relatório F7, na ordem de emissão.
     *
     * @param  array<string, \Closure|string>|list<string>  $relacoes
     * @return list<PdvVendaNfce>
     */
    public static function registrosRelatorio(?QueryBuilder $query, array $relacoes): array
    {
        $ordem = self::ordenacao($query);
        usort($ordem, static fn (array $a, array $b): int => [$a['fechado_em'], $a['numero']] <=> [$b['fechado_em'], $b['numero']]);

        $registros = self::registrosGrade(array_column($ordem, 'id'));
        if ($registros === []) {
            return [];
        }

        $colecao = new EloquentCollection(array_values($registros));
        $colecao->load($relacoes);

        $out = [];
        foreach ($ordem as $linha) {
            if (isset($registros[$linha['id']])) {
                $out[] = $registros[$linha['id']];
            }
        }

        return $out;
    }

    /**
     * NFe da original (sem protocolo) para a tributação do relatório, por id negativo da grade.
     *
     * @param  list<int>  $idsGrade  ids negativos ({@see registrosGrade})
     * @return array<int, string>
     */
    public static function xmlsOriginais(array $idsGrade): array
    {
        $ids = array_values(array_filter(array_map(static fn (int $id): int => -$id, $idsGrade), static fn (int $id): bool => $id > 0));
        if ($ids === [] || ! self::tabelaExiste()) {
            return [];
        }

        $out = [];
        foreach (DB::table(NfceSubstituicaoService::TABELA)->whereIn('id', $ids)->get(['id', 'xml_original']) as $linha) {
            $original = (string) ($linha->xml_original ?? '');
            $out[-1 * (int) $linha->id] = NfceXmlProtocolo::nfe($original) ?? $original;
        }

        return $out;
    }

    public static function ehOriginal(PdvVendaNfce $record): bool
    {
        return (string) $record->operacao === self::OPERACAO;
    }

    public static function descricao(PdvVendaNfce $record): string
    {
        $numero = $record->getAttribute('substituta_numero');

        return $numero !== null && $numero !== ''
            ? 'Original cancelada por substituição pela NFC-e nº '.str_pad((string) $numero, 6, '0', STR_PAD_LEFT)
            : 'Original cancelada por substituição';
    }

    /**
     * Grava o XML da original e o evento 110112 no pacote do contador, em lotes.
     *
     * @return array{notas: int, xml: int}
     */
    public static function exportarXmls(?QueryBuilder $query, string $xmlDir): array
    {
        if ($query === null) {
            return ['notas' => 0, 'xml' => 0];
        }

        $notas = 0;
        $xml = 0;
        $ultimoId = 0;

        do {
            $lote = (clone $query)
                ->where('s.id', '>', $ultimoId)
                ->orderBy('s.id')
                ->limit(100)
                ->get(['s.id', 's.chave_original', 's.xml_original', 's.xml_regularizacao']);

            foreach ($lote as $linha) {
                $ultimoId = (int) $linha->id;
                $chave = preg_replace('/\D/', '', (string) $linha->chave_original) ?? '';
                if ($chave === '') {
                    continue;
                }

                $notas++;
                $original = (string) ($linha->xml_original ?? '');
                $nfe = trim(NfceXmlProtocolo::nfe($original) ?? $original);
                if ($nfe !== '') {
                    file_put_contents($xmlDir.DIRECTORY_SEPARATOR.$chave.'.xml', $nfe);
                    $xml++;
                }

                $evento = trim((string) ($linha->xml_regularizacao ?? ''));
                if ($evento !== '') {
                    file_put_contents($xmlDir.DIRECTORY_SEPARATOR.$chave.'-cancel.xml', $evento);
                    $xml++;
                }
            }

            $vazio = $lote->isEmpty();
            unset($lote);
        } while (! $vazio);

        return ['notas' => $notas, 'xml' => $xml];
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

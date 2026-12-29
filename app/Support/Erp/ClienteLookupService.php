<?php

namespace App\Support\Erp;

use App\Models\Person;

/**
 * Busca padrão Uni (listagens): clientes ativos por código, nome, fantasia ou CPF/CNPJ.
 */
class ClienteLookupService
{
    /**
     * @return array<int, array{id: int, codigo: string, nome: string, fantasia: string, cpf_cnpj: string}>
     */
    public function buscar(string $term, int $limit = 50): array
    {
        $term = trim($term);

        if ($term === '') {
            return [];
        }

        if (mb_strlen($term) > 80) {
            $term = mb_substr($term, 0, 80);
        }

        $like = '%'.$term.'%';
        $digits = preg_replace('/\D/', '', $term) ?? '';

        $query = Person::query()
            ->where('ativo', true)
            ->where('is_cliente', true)
            ->where(function ($sub) use ($like, $digits, $term): void {
                $sub->where('nome_razao', 'like', $like)
                    ->orWhere('apelido_fantasia', 'like', $like)
                    ->orWhere('cpf_cnpj', 'like', $like);

                if (strlen($digits) >= 2) {
                    $digitsLike = '%'.$digits.'%';
                    $sub->orWhereRaw(
                        "replace(replace(replace(replace(cpf_cnpj, '.', ''), '-', ''), '/', ''), ' ', '') like ?",
                        [$digitsLike]
                    );
                }

                if (ctype_digit($term)) {
                    $sub->orWhere('codigo', 'like', $like)
                        ->orWhere('id', (int) $term);
                }
            });

        return $query
            ->orderBy('nome_razao')
            ->limit(max(1, min(100, $limit)))
            ->get(['id', 'codigo', 'nome_razao', 'apelido_fantasia', 'cpf_cnpj'])
            ->map(static fn (Person $person): array => [
                'id' => (int) $person->id,
                'codigo' => (string) ($person->codigo ?? ''),
                'nome' => mb_strtoupper((string) $person->nome_razao, 'UTF-8'),
                'fantasia' => mb_strtoupper((string) ($person->apelido_fantasia ?? ''), 'UTF-8'),
                'cpf_cnpj' => (string) ($person->cpf_cnpj ?? ''),
            ])
            ->all();
    }

    /**
     * Contas a Receber: exato, depois prefixo, depois aproximado.
     * Acentos e maiúsculas não alteram o ranking.
     *
     * @return array<int, array{id: int, codigo: string, nome: string, fantasia: string, cpf_cnpj: string, cidade: string, endereco: string}>
     */
    public function buscarRanqueado(string $term, int $limit = 30, string $papel = 'cliente'): array
    {
        $term = trim($term);

        if ($term === '') {
            return [];
        }

        if (mb_strlen($term) > 80) {
            $term = mb_substr($term, 0, 80);
        }

        $papelColuna = $papel === 'fornecedor' ? 'is_fornecedor' : 'is_cliente';
        $fold = self::fold($term);
        $contains = '%'.$fold.'%';
        $prefix = $fold.'%';
        $digits = preg_replace('/\D/', '', $term) ?? '';
        $nomeFold = self::sqlFold('nome_razao');
        $fantasiaFold = self::sqlFold('apelido_fantasia');
        $codigoFold = self::sqlFold('codigo');
        $cidadeFold = self::sqlFold('cidade_nome');
        $enderecoFold = self::sqlFold('endereco');
        $numeroFold = self::sqlFold('numero');
        $bairroFold = self::sqlFold('bairro');

        $query = Person::query()
            ->where('ativo', true)
            ->where($papelColuna, true)
            ->where(function ($sub) use (
                $contains,
                $digits,
                $term,
                $nomeFold,
                $fantasiaFold,
                $codigoFold,
                $cidadeFold,
                $enderecoFold,
                $numeroFold,
                $bairroFold,
            ): void {
                $sub->whereRaw("{$nomeFold} like ?", [$contains])
                    ->orWhereRaw("{$fantasiaFold} like ?", [$contains])
                    ->orWhere('cpf_cnpj', 'like', '%'.$term.'%')
                    ->orWhereRaw("{$codigoFold} like ?", [$contains])
                    ->orWhereRaw("{$cidadeFold} like ?", [$contains])
                    ->orWhereRaw("{$enderecoFold} like ?", [$contains])
                    ->orWhereRaw("{$numeroFold} like ?", [$contains])
                    ->orWhereRaw("{$bairroFold} like ?", [$contains]);

                if (strlen($digits) >= 2) {
                    $digitsLike = '%'.$digits.'%';
                    $sub->orWhereRaw(
                        "replace(replace(replace(replace(cpf_cnpj, '.', ''), '-', ''), '/', ''), ' ', '') like ?",
                        [$digitsLike]
                    );
                }

                if (ctype_digit($term)) {
                    $sub->orWhere('id', (int) $term);
                }
            });

        $rankSql = "CASE
            WHEN {$nomeFold} = ? OR {$codigoFold} = ? THEN 0
            WHEN {$fantasiaFold} = ? THEN 1
            WHEN {$nomeFold} like ? THEN 2
            WHEN {$fantasiaFold} like ? OR {$codigoFold} like ? THEN 3
            WHEN {$nomeFold} like ? THEN 4
            WHEN {$cidadeFold} = ? OR {$enderecoFold} = ? THEN 5
            WHEN {$cidadeFold} like ? OR {$enderecoFold} like ? THEN 6
            ELSE 7
        END";

        return $query
            ->orderByRaw($rankSql, [$fold, $fold, $fold, $prefix, $prefix, $prefix, $contains, $fold, $fold, $prefix, $prefix])
            ->orderBy('nome_razao')
            ->limit(max(1, min(100, $limit)))
            ->get(['id', 'codigo', 'nome_razao', 'apelido_fantasia', 'cpf_cnpj', 'cidade_nome', 'uf', 'endereco', 'numero', 'bairro'])
            ->map(static function (Person $person): array {
                $cidade = mb_strtoupper(trim((string) ($person->cidade_nome ?? '')), 'UTF-8');
                $uf = mb_strtoupper(trim((string) ($person->uf ?? '')), 'UTF-8');
                if ($cidade !== '' && $uf !== '') {
                    $cidade .= '/'.$uf;
                }

                $rua = mb_strtoupper(trim((string) ($person->endereco ?? '')), 'UTF-8');
                $numero = trim((string) ($person->numero ?? ''));
                $bairro = mb_strtoupper(trim((string) ($person->bairro ?? '')), 'UTF-8');
                $endereco = $rua;
                if ($numero !== '') {
                    $endereco = $endereco === '' ? $numero : $endereco.', '.$numero;
                }
                if ($bairro !== '') {
                    $endereco = $endereco === '' ? $bairro : $endereco.' - '.$bairro;
                }

                return [
                    'id' => (int) $person->id,
                    'codigo' => (string) ($person->codigo ?? ''),
                    'nome' => mb_strtoupper((string) $person->nome_razao, 'UTF-8'),
                    'fantasia' => mb_strtoupper((string) ($person->apelido_fantasia ?? ''), 'UTF-8'),
                    'cpf_cnpj' => (string) ($person->cpf_cnpj ?? ''),
                    'cidade' => $cidade,
                    'endereco' => $endereco,
                ];
            })
            ->all();
    }

    public static function fold(string $value): string
    {
        $value = mb_strtoupper(trim($value), 'UTF-8');

        return strtr($value, self::accentMap());
    }

    /**
     * @return array<string, string>
     */
    private static function accentMap(): array
    {
        return [
            'Á' => 'A', 'À' => 'A', 'Â' => 'A', 'Ã' => 'A', 'Ä' => 'A',
            'É' => 'E', 'È' => 'E', 'Ê' => 'E', 'Ë' => 'E',
            'Í' => 'I', 'Ì' => 'I', 'Î' => 'I', 'Ï' => 'I',
            'Ó' => 'O', 'Ò' => 'O', 'Ô' => 'O', 'Õ' => 'O', 'Ö' => 'O',
            'Ú' => 'U', 'Ù' => 'U', 'Û' => 'U', 'Ü' => 'U',
            'Ç' => 'C', 'Ñ' => 'N',
            'á' => 'A', 'à' => 'A', 'â' => 'A', 'ã' => 'A', 'ä' => 'A',
            'é' => 'E', 'è' => 'E', 'ê' => 'E', 'ë' => 'E',
            'í' => 'I', 'ì' => 'I', 'î' => 'I', 'ï' => 'I',
            'ó' => 'O', 'ò' => 'O', 'ô' => 'O', 'õ' => 'O', 'ö' => 'O',
            'ú' => 'U', 'ù' => 'U', 'û' => 'U', 'ü' => 'U',
            'ç' => 'C', 'ñ' => 'N',
        ];
    }

    private static function sqlFold(string $column): string
    {
        $expr = 'UPPER(TRIM(COALESCE('.$column.", '')))";

        foreach (self::accentMap() as $from => $to) {
            if ($from === mb_strtoupper($from, 'UTF-8') || $from === $to) {
                $expr = "REPLACE({$expr}, '{$from}', '{$to}')";
            }
        }

        return $expr;
    }

    /**
     * Cidades distintas apenas de clientes ativos.
     *
     * @return array<int, array{cidade: string, uf: string}>
     */
    public function buscarCidades(string $term, int $limit = 50): array
    {
        $term = trim($term);

        if ($term === '') {
            return [];
        }

        if (mb_strlen($term) > 80) {
            $term = mb_substr($term, 0, 80);
        }

        $like = '%'.$term.'%';

        $rows = Person::query()
            ->where('ativo', true)
            ->where('is_cliente', true)
            ->whereNotNull('cidade_nome')
            ->where('cidade_nome', '!=', '')
            ->where('cidade_nome', 'like', $like)
            ->selectRaw('MAX(cidade_nome) as cidade_nome, MAX(uf) as uf')
            ->groupByRaw('UPPER(TRIM(cidade_nome)), UPPER(TRIM(COALESCE(uf, "")))')
            ->orderByRaw('UPPER(TRIM(cidade_nome))')
            ->limit(max(1, min(100, $limit)))
            ->get();

        return $rows
            ->map(static function ($row): array {
                return [
                    'cidade' => mb_strtoupper(trim((string) ($row->cidade_nome ?? '')), 'UTF-8'),
                    'uf' => mb_strtoupper(trim((string) ($row->uf ?? '')), 'UTF-8'),
                ];
            })
            ->filter(static fn (array $row): bool => $row['cidade'] !== '')
            ->values()
            ->all();
    }
}

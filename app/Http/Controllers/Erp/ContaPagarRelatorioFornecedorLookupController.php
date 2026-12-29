<?php

namespace App\Http\Controllers\Erp;

use App\Http\Controllers\Controller;
use App\Models\Person;
use App\Support\Erp\ErpAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ContaPagarRelatorioFornecedorLookupController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        abort_unless(ErpAccess::currentCan('contas_pagar.print'), 403);

        $term = trim((string) $request->query('q', ''));
        if (mb_strlen($term) > 80) {
            $term = mb_substr($term, 0, 80);
        }

        $results = [];
        if ($term !== '') {
            $like = '%'.$term.'%';
            $digits = preg_replace('/\D/', '', $term) ?? '';

            $results = Person::query()
                ->where('ativo', true)
                ->where('is_fornecedor', true)
                ->where(function ($sub) use ($like, $digits, $term): void {
                    $sub->where('nome_razao', 'like', $like)
                        ->orWhere('apelido_fantasia', 'like', $like)
                        ->orWhere('cpf_cnpj', 'like', $like);

                    if (strlen($digits) >= 2) {
                        $sub->orWhereRaw(
                            "replace(replace(replace(replace(cpf_cnpj, '.', ''), '-', ''), '/', ''), ' ', '') like ?",
                            ['%'.$digits.'%']
                        );
                    }

                    if (ctype_digit($term)) {
                        $sub->orWhere('codigo', 'like', $like)
                            ->orWhere('id', (int) $term);
                    }
                })
                ->orderBy('nome_razao')
                ->limit(50)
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

        return response()->json([
            'term' => $term,
            'results' => $results,
        ]);
    }
}

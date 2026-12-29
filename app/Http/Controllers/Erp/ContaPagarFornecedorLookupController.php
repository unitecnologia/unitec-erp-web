<?php

namespace App\Http\Controllers\Erp;

use App\Http\Controllers\Controller;
use App\Support\Erp\ClienteLookupService;
use App\Support\Erp\ErpAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Sugestões do filtro de fornecedor em Contas a Pagar.
 * GET leve: não passa pelo Livewire nem recarrega a grade.
 */
class ContaPagarFornecedorLookupController extends Controller
{
    public function __invoke(Request $request, ClienteLookupService $lookup): JsonResponse
    {
        $user = Auth::user();

        if (! ErpAccess::can($user, 'contas_pagar.access')) {
            throw new AuthorizationException('Sem permissão para Contas a Pagar.');
        }

        $term = trim((string) $request->query('q', ''));

        if (mb_strlen($term) > 80) {
            $term = mb_substr($term, 0, 80);
        }

        return response()->json([
            'term' => $term,
            'results' => $term === '' ? [] : $lookup->buscarRanqueado($term, 30, 'fornecedor'),
        ]);
    }
}

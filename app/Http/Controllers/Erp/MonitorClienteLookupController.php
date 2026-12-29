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
 * Sugestões do filtro de cliente no Monitor de Vendas.
 * GET leve: não passa pelo Livewire nem recarrega a grade.
 */
class MonitorClienteLookupController extends Controller
{
    public function __invoke(Request $request, ClienteLookupService $lookup): JsonResponse
    {
        $user = Auth::user();

        if (
            ! ErpAccess::can($user, 'vendas.access')
            && ! ErpAccess::can($user, 'forca_vendas.access')
        ) {
            throw new AuthorizationException('Sem permissão para o Monitor de Vendas.');
        }

        $term = trim((string) $request->query('q', ''));

        if (mb_strlen($term) > 80) {
            $term = mb_substr($term, 0, 80);
        }

        return response()->json([
            'term' => $term,
            'results' => $term === '' ? [] : $lookup->buscarRanqueado($term, 30),
        ]);
    }
}

<?php

namespace App\Http\Controllers\Api\UnitecOs;

use App\Models\Empresa;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InfoController
{
    /**
     * Identificador estável (e não reversível) desta instalação do ERP.
     * O app usa para separar dados locais por servidor, mesmo acessando por LAN ou túnel.
     */
    public static function serverUid(): string
    {
        return substr(hash_hmac('sha256', 'unitec-os-server-uid', (string) config('app.key')), 0, 16);
    }

    public function ping(): JsonResponse
    {
        return response()->json([
            'ok' => true,
            'app' => 'unitec-os',
            'server_uid' => self::serverUid(),
            'server_time' => now()->toIso8601String(),
        ]);
    }

    public function index(): JsonResponse
    {
        $empresas = Empresa::query()
            ->where('ativo', true)
            ->orderByRaw('COALESCE(NULLIF(fantasia, ""), NULLIF(nome, ""), razao_social) ASC')
            ->get(['id', 'nome', 'fantasia', 'razao_social', 'codigo'])
            ->map(fn (Empresa $e): array => [
                'id' => $e->id,
                'codigo' => $e->codigo,
                'nome' => $e->fantasia ?: ($e->nome ?: $e->razao_social),
            ])
            ->all();

        return response()->json([
            'app' => 'unitec-os',
            'server_time' => now()->toIso8601String(),
            'empresas' => $empresas,
        ]);
    }

    public function users(Request $request): JsonResponse
    {
        // Escopo fixo na empresa da sessão (ignora empresa_id da query).
        $empresaId = (int) ($request->user()?->empresa_id ?? 0);
        if ($empresaId <= 0) {
            return response()->json(['users' => []]);
        }

        $users = User::query()
            ->comAcessoApp(User::APP_UNITEC_OS)
            ->where('empresa_id', $empresaId)
            ->orderBy('name')
            ->get(['id', 'name', 'empresa_id', 'vendedor_id'])
            ->map(fn (User $u): array => [
                'id' => $u->id,
                'name' => $u->name,
                'empresa_id' => $u->empresa_id,
                'vendedor_id' => $u->vendedor_id,
            ])
            ->all();

        return response()->json(['users' => $users]);
    }
}

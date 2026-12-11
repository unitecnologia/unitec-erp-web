<?php

namespace App\Http\Middleware;

use App\Models\UnitecOsDevice;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rotas autenticadas do Unitec OS: aparelho aprovado + usuário do token
 * deve ser o vinculado ao aparelho; token com ability unitec-os.
 * Não afeta Força de Vendas / Vendas Internas / Entregas / Mesas.
 */
class EnsureUnitecOsDeviceUser
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $device = $request->attributes->get('unitec_os_device');

        if (! $device instanceof UnitecOsDevice) {
            $device = UnitecOsDevice::query()
                ->where('device_uuid', (string) $request->header('X-OS-Device', ''))
                ->first();
        }

        if (! $user instanceof User || $device === null) {
            return response()->json([
                'message' => 'Sessão ou aparelho inválidos para o Unitec OS.',
                'code' => 'os_device_user_mismatch',
            ], 403);
        }

        $token = $user->currentAccessToken();
        if ($token instanceof PersonalAccessToken && ! $token->can('unitec-os')) {
            return response()->json([
                'message' => 'Token sem permissão para o Unitec OS.',
                'code' => 'os_token_ability',
            ], 403);
        }

        $deviceUserId = $device->user_id ? (int) $device->user_id : 0;
        if ($deviceUserId > 0 && $deviceUserId !== (int) $user->id) {
            return response()->json([
                'message' => 'Este aparelho está vinculado a outro usuário.',
                'code' => 'os_device_other_user',
            ], 403);
        }

        if ($device->empresa_id && (int) $device->empresa_id !== (int) ($user->empresa_id ?? 0)) {
            return response()->json([
                'message' => 'Empresa do aparelho não confere com a sessão.',
                'code' => 'os_device_empresa',
            ], 403);
        }

        return $next($request);
    }
}

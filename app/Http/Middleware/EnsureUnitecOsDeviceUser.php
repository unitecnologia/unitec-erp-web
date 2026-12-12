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

        // Usuário desativado ou sem acesso ao app: bloqueio confirmado (o app revoga as credenciais locais).
        if (! (bool) $user->ativo || ! $user->podeAcessarApp(User::APP_UNITEC_OS)) {
            return response()->json([
                'message' => 'Usuário sem acesso ao Unitec OS.',
                'code' => 'os_user_blocked',
            ], 403);
        }

        // Token precisa ter sido emitido para ESTE aparelho e ser o token atual dele.
        if ($token instanceof PersonalAccessToken) {
            $nomeEsperado = 'unitec-os:'.$device->device_uuid;
            $atualId = $device->current_token_id ? (int) $device->current_token_id : 0;
            if ($token->name !== $nomeEsperado || $atualId <= 0 || $atualId !== (int) $token->getKey()) {
                return response()->json([
                    'message' => 'Sessão não pertence a este aparelho. Faça login novamente.',
                    'code' => 'os_token_device_mismatch',
                ], 403);
            }

            $this->renovarValidadeDoToken($token);
        }

        return $next($request);
    }

    /**
     * Validade deslizante só dos tokens do Unitec OS (não altera config/sanctum.php,
     * compartilhado com os outros apps). Token legado sem validade passa a ter uma.
     */
    private function renovarValidadeDoToken(PersonalAccessToken $token): void
    {
        $ttl = max(7, (int) config('unitec.os_token_ttl_days', 90));
        $expira = $token->expires_at;

        if ($expira !== null && $expira->gt(now()->addDays((int) floor($ttl / 2)))) {
            return;
        }

        try {
            $token->forceFill(['expires_at' => now()->addDays($ttl)])->save();
        } catch (\Throwable) {
            // Renovação é best-effort; não derruba a requisição.
        }
    }
}

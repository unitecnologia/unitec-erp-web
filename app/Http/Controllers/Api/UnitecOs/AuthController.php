<?php

namespace App\Http\Controllers\Api\UnitecOs;

use App\Models\UnitecOsDevice;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Login Unitec OS — Sanctum + senha_app_forca_vendas + aparelho aprovado.
 * Empresa é obrigatória após autenticação (nunca emite token sem empresa_id).
 */
class AuthController
{
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'empresa_id' => ['nullable', 'integer'],
            'user_id' => ['nullable', 'integer'],
            'usuario' => ['nullable', 'string', 'max:120'],
            'login' => ['nullable', 'string', 'max:120'],
            'senha' => ['required', 'string', 'max:60'],
            'device_uuid' => ['required', 'string', 'max:100'],
            'device_name' => ['nullable', 'string', 'max:120'],
            'platform' => ['nullable', 'string', 'max:40'],
            'app_version' => ['nullable', 'string', 'max:40'],
        ]);

        // O aparelho validado pelo middleware (header X-OS-Device) é o único aceito:
        // impede logar "como" outro aparelho e sobrescrever o vínculo dele.
        $headerUuid = (string) $request->header('X-OS-Device', '');
        if ($headerUuid === '' || ! hash_equals($headerUuid, (string) $data['device_uuid'])) {
            return response()->json([
                'message' => 'Aparelho do login não confere com o aparelho autorizado.',
                'code' => 'os_device_mismatch',
            ], 403);
        }

        // Limite de tentativas com falha por aparelho+usuário (e teto por aparelho).
        $identificador = ! empty($data['user_id'])
            ? 'id:'.(int) $data['user_id']
            : 'nome:'.mb_strtolower(trim((string) ($data['usuario'] ?? $data['login'] ?? '')), 'UTF-8');
        $chaveUsuario = 'unitec-os-login:'.sha1($headerUuid.'|'.$identificador);
        $chaveAparelho = 'unitec-os-login-dev:'.sha1($headerUuid);
        $maxUsuario = (int) config('unitec.os_login_max_attempts', 5);
        $maxAparelho = $maxUsuario * 4;
        $decay = (int) config('unitec.os_login_decay_seconds', 300);

        foreach ([[$chaveUsuario, $maxUsuario], [$chaveAparelho, $maxAparelho]] as [$chave, $max]) {
            if (RateLimiter::tooManyAttempts($chave, $max)) {
                $espera = RateLimiter::availableIn($chave);

                return response()->json([
                    'message' => 'Muitas tentativas de login. Aguarde '.max(1, (int) ceil($espera / 60)).' min e tente novamente.',
                    'code' => 'login_throttled',
                    'retry_after' => $espera,
                ], 429)->header('Retry-After', (string) $espera);
            }
        }

        $falhaLogin = function () use ($chaveUsuario, $chaveAparelho, $decay): never {
            RateLimiter::hit($chaveUsuario, $decay);
            RateLimiter::hit($chaveAparelho, $decay);

            // Mensagem única: não revela se o usuário existe, está inativo ou sem senha/acesso.
            throw ValidationException::withMessages([
                'senha' => 'Usuário ou senha inválidos.',
            ]);
        };

        $query = User::query()->where('ativo', true);

        if (! empty($data['user_id'])) {
            $query->whereKey($data['user_id']);
        } else {
            $login = trim((string) ($data['usuario'] ?? $data['login'] ?? ''));
            if ($login === '') {
                throw ValidationException::withMessages([
                    'usuario' => 'Informe o usuário.',
                ]);
            }
            $query->where(function ($q) use ($login): void {
                $q->where('name', mb_strtoupper($login, 'UTF-8'))
                    ->orWhere('name', $login);
            });
        }

        $user = $query->first();

        // Usuário inexistente/inativo, sem senha do app ou senha errada: mesma resposta
        // (e mesmo custo de comparação) para não permitir enumeração.
        $senhaCadastrada = $user instanceof User ? (string) $user->senha_app_forca_vendas : '';
        $senhaConfere = hash_equals($senhaCadastrada, (string) $data['senha']);
        if (! $user instanceof User || $senhaCadastrada === '' || ! $senhaConfere) {
            $falhaLogin();
        }

        // A partir daqui a senha foi validada: mensagens específicas não vazam dados a terceiros.
        $empresaInformada = ! empty($data['empresa_id']) ? (int) $data['empresa_id'] : 0;
        $empresaUsuario = (int) ($user->empresa_id ?? 0);

        if ($empresaUsuario <= 0) {
            throw ValidationException::withMessages([
                'empresa_id' => 'Usuário sem empresa padrão cadastrada. Login bloqueado.',
            ]);
        }

        if ($empresaInformada > 0 && $empresaInformada !== $empresaUsuario) {
            $nomeEmpresa = \App\Models\Empresa::query()->whereKey($empresaUsuario)->value('fantasia')
                ?: \App\Models\Empresa::query()->whereKey($empresaUsuario)->value('nome')
                ?: ('#'.$empresaUsuario);

            throw ValidationException::withMessages([
                'empresa_id' => 'Empresa incorreta para este usuário. Use a empresa padrão: '.$nomeEmpresa,
            ]);
        }

        if (! $user->podeAcessarApp(User::APP_UNITEC_OS)) {
            throw ValidationException::withMessages([
                'senha' => 'Usuário sem acesso a este app.',
            ]);
        }

        RateLimiter::clear($chaveUsuario);

        $empresaId = $empresaUsuario;

        $tokenName = 'unitec-os:'.$data['device_uuid'];

        // Um aparelho = um token ativo (de qualquer usuário): o login novo invalida o anterior.
        DB::transaction(function () use ($tokenName): void {
            PersonalAccessToken::query()->where('name', $tokenName)->delete();
        });

        $ttlDias = (int) config('unitec.os_token_ttl_days', 90);
        $token = $user->createToken($tokenName, ['unitec-os'], now()->addDays($ttlDias));

        UnitecOsDevice::query()->updateOrCreate(
            ['device_uuid' => $data['device_uuid']],
            [
                'user_id' => $user->id,
                'empresa_id' => $empresaId,
                'device_name' => $data['device_name'] ?? null,
                'platform' => $data['platform'] ?? null,
                'app_version' => $data['app_version'] ?? null,
                'current_token_id' => $token->accessToken->getKey(),
                'last_seen_at' => now(),
                'revoked_at' => null,
            ]
        );

        return response()->json([
            'token' => $token->plainTextToken,
            'server_uid' => InfoController::serverUid(),
            'user' => $this->userPayload($user),
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! $user->empresa_id) {
            return response()->json([
                'message' => 'Usuário sem empresa. Sessão inválida.',
                'code' => 'empresa_required',
            ], 403);
        }

        return response()->json([
            'server_uid' => InfoController::serverUid(),
            'user' => $this->userPayload($user),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $token = $request->user()?->currentAccessToken();

        if ($token !== null) {
            UnitecOsDevice::query()
                ->where('current_token_id', $token->getKey())
                ->update(['current_token_id' => null]);

            $token->delete();
        }

        return response()->json(['message' => 'Sessão encerrada.']);
    }

    /**
     * @return array<string, mixed>
     */
    private function userPayload(User $user): array
    {
        $user->loadMissing(['vendedor.estoqueCadastro', 'empresa']);

        $bloquearEstoqueNegativo = (bool) ($user->empresa?->param_geral_bloquear_estoque_negativo ?? false);
        $empresa = $user->empresa;
        $empresaNome = trim((string) (
            $empresa?->fantasia
            ?: $empresa?->nome
            ?: $empresa?->razao_social
            ?: ''
        ));
        $estoque = $user->vendedor?->estoqueCadastro;
        $estoqueId = $user->vendedor?->estoque_id ? (int) $user->vendedor->estoque_id : null;
        $estoqueNome = trim((string) ($estoque?->nome ?? ''));
        if ($estoqueNome === '' && $estoqueId !== null) {
            $estoqueNome = 'Estoque #'.$estoqueId;
        }

        return [
            'id' => $user->id,
            'name' => $user->name,
            'empresa_id' => (int) $user->empresa_id,
            'empresa_nome' => $empresaNome !== '' ? mb_strtoupper($empresaNome, 'UTF-8') : null,
            'vendedor_id' => $user->vendedor_id,
            'tecnico' => $user->vendedor?->nome ?? $user->name,
            'estoque_id' => $estoqueId,
            'estoque_nome' => $estoqueNome !== '' ? mb_strtoupper($estoqueNome, 'UTF-8') : null,
            // Informativo para o app (alerta). Baixa de estoque só no faturamento ERP.
            'bloquear_estoque_negativo' => $bloquearEstoqueNegativo,
            // Parâmetro da empresa (Parâmetros → Ordem de Serviço). Padrão: desabilitado.
            'alterar_preco_peca' => \App\Support\Erp\EmpresaParametros::unitecOsAlterarPrecoPeca(
                (int) $user->empresa_id,
            ),
        ];
    }
}

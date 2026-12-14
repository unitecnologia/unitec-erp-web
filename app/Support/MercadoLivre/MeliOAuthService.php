<?php

namespace App\Support\MercadoLivre;

use App\Models\LojaVirtual;
use App\Models\LojaVirtualMeli;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

final class MeliOAuthService
{
    /**
     * @return array{ok: bool, message: string, data?: array<string, mixed>}
     */
    public function beginAuthorization(LojaVirtual $loja, int $userId): array
    {
        $credentials = $this->resolveCredentials($loja->meli);

        if ($credentials['client_id'] === '' || $credentials['redirect_uri'] === '') {
            return [
                'ok' => false,
                'message' => 'Preencha Client ID e URI de redirect na configuração avançada da loja Mercado Livre antes de conectar.',
            ];
        }

        if ($credentials['client_secret'] === '') {
            return [
                'ok' => false,
                'message' => 'Preencha o Client Secret na configuração avançada da loja Mercado Livre antes de conectar.',
            ];
        }

        $pkce = $this->generatePkcePair();
        $state = Str::random(40);

        Cache::put($this->stateCacheKey($state), [
            'loja_virtual_id' => (int) $loja->getKey(),
            'user_id' => $userId,
            'code_verifier' => $pkce['verifier'],
        ], now()->addMinutes((int) config('meli.oauth_state_ttl_minutes', 15)));

        $query = http_build_query([
            'response_type' => 'code',
            'client_id' => $credentials['client_id'],
            'redirect_uri' => $credentials['redirect_uri'],
            'state' => $state,
            'code_challenge' => $pkce['challenge'],
            'code_challenge_method' => 'S256',
        ]);

        return [
            'ok' => true,
            'message' => 'Redirecionando para o Mercado Livre.',
            'data' => [
                'authorize_url' => rtrim((string) config('meli.auth_url'), '?').'?'.$query,
                'state' => $state,
            ],
        ];
    }

    /**
     * @return array{ok: bool, message: string, data?: array<string, mixed>}
     */
    public function completeAuthorization(string $code, string $state, int $userId): array
    {
        $cached = Cache::pull($this->stateCacheKey($state));

        if (! is_array($cached)) {
            return [
                'ok' => false,
                'message' => 'Sessão de autorização expirada. Tente conectar novamente.',
            ];
        }

        if ((int) ($cached['user_id'] ?? 0) !== $userId) {
            return [
                'ok' => false,
                'message' => 'Usuário da sessão não confere com o login atual.',
                'data' => ['loja_virtual_id' => (int) ($cached['loja_virtual_id'] ?? 0)],
            ];
        }

        $lojaId = (int) ($cached['loja_virtual_id'] ?? 0);
        $loja = LojaVirtual::query()->with('meli')->find($lojaId);

        if (! $loja || ! $loja->meli) {
            return [
                'ok' => false,
                'message' => 'Loja Mercado Livre não encontrada para concluir a autorização.',
            ];
        }

        $tokenResult = $this->exchangeAuthorizationCode(
            $loja->meli,
            $code,
            (string) ($cached['code_verifier'] ?? ''),
        );

        if (! $tokenResult['ok'] || ! is_array($tokenResult['data'])) {
            return array_merge($tokenResult, [
                'data' => ['loja_virtual_id' => $lojaId],
            ]);
        }

        $accessToken = trim((string) ($tokenResult['data']['access_token'] ?? ''));

        if ($accessToken === '') {
            return [
                'ok' => false,
                'message' => 'Mercado Livre não retornou access token.',
                'data' => ['loja_virtual_id' => $lojaId],
            ];
        }

        $userResult = app(MeliApiClient::class)->getMe($accessToken);

        if (! $userResult['ok'] || ! is_array($userResult['data'])) {
            return [
                'ok' => false,
                'message' => $userResult['message'] ?: 'Não foi possível ler os dados da conta Mercado Livre.',
                'data' => ['loja_virtual_id' => $lojaId],
            ];
        }

        $expiresIn = (int) ($tokenResult['data']['expires_in'] ?? 0);

        return [
            'ok' => true,
            'message' => 'Conta Mercado Livre conectada com sucesso.',
            'data' => [
                'loja_virtual_id' => $lojaId,
                'access_token' => $accessToken,
                'refresh_token' => trim((string) ($tokenResult['data']['refresh_token'] ?? '')),
                'expires_at' => $expiresIn > 0 ? now()->addSeconds($expiresIn) : null,
                'user_id' => (string) ($userResult['data']['id'] ?? ''),
                'nickname' => trim((string) ($userResult['data']['nickname'] ?? '')),
            ],
        ];
    }

    /**
     * @return array{ok: bool, message: string, data?: array<string, mixed>}
     */
    public function refreshAccessToken(LojaVirtualMeli $meli): array
    {
        $refreshToken = trim((string) $meli->refresh_token);

        if ($refreshToken === '') {
            return [
                'ok' => false,
                'message' => 'Loja sem refresh token do Mercado Livre.',
            ];
        }

        $credentials = $this->resolveCredentials($meli);

        if ($credentials['client_id'] === '' || $credentials['client_secret'] === '') {
            return [
                'ok' => false,
                'message' => 'Client ID / Secret do Mercado Livre não configurados na loja.',
            ];
        }

        $response = Http::asForm()
            ->acceptJson()
            ->timeout(30)
            ->post((string) config('meli.token_url'), [
                'grant_type' => 'refresh_token',
                'client_id' => $credentials['client_id'],
                'client_secret' => $credentials['client_secret'],
                'refresh_token' => $refreshToken,
            ]);

        if (! $response->successful()) {
            return [
                'ok' => false,
                'message' => $this->extractErrorMessage($response->json(), 'Falha ao renovar token do Mercado Livre.'),
            ];
        }

        $payload = $response->json();

        if (! is_array($payload)) {
            return [
                'ok' => false,
                'message' => 'Resposta inválida ao renovar token do Mercado Livre.',
            ];
        }

        $expiresIn = (int) ($payload['expires_in'] ?? 0);

        return [
            'ok' => true,
            'message' => 'Token renovado.',
            'data' => [
                'access_token' => trim((string) ($payload['access_token'] ?? '')),
                'refresh_token' => trim((string) ($payload['refresh_token'] ?? $refreshToken)),
                'expires_at' => $expiresIn > 0 ? now()->addSeconds($expiresIn) : null,
            ],
        ];
    }

    /**
     * Credenciais do app ML — somente cadastro da loja virtual (banco).
     *
     * @return array{client_id: string, client_secret: string, redirect_uri: string}
     */
    public function resolveCredentials(?LojaVirtualMeli $meli = null): array
    {
        $config = MeliConfig::forMeli($meli);

        return [
            'client_id' => $config['client_id'],
            'client_secret' => $config['client_secret'],
            'redirect_uri' => $config['redirect_uri'],
        ];
    }

    /**
     * @return array{verifier: string, challenge: string}
     */
    public function generatePkcePair(): array
    {
        $verifier = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        return [
            'verifier' => $verifier,
            'challenge' => $challenge,
        ];
    }

    /**
     * @return array{ok: bool, message: string, data?: array<string, mixed>}
     */
    private function exchangeAuthorizationCode(LojaVirtualMeli $meli, string $code, string $codeVerifier): array
    {
        if ($codeVerifier === '') {
            return [
                'ok' => false,
                'message' => 'PKCE inválido para troca do código de autorização.',
            ];
        }

        $credentials = $this->resolveCredentials($meli);

        $response = Http::asForm()
            ->acceptJson()
            ->timeout(30)
            ->post((string) config('meli.token_url'), [
                'grant_type' => 'authorization_code',
                'client_id' => $credentials['client_id'],
                'client_secret' => $credentials['client_secret'],
                'code' => $code,
                'redirect_uri' => $credentials['redirect_uri'],
                'code_verifier' => $codeVerifier,
            ]);

        if (! $response->successful()) {
            return [
                'ok' => false,
                'message' => $this->extractErrorMessage($response->json(), 'Mercado Livre recusou a autorização.'),
            ];
        }

        $payload = $response->json();

        if (! is_array($payload)) {
            return [
                'ok' => false,
                'message' => 'Resposta inválida do Mercado Livre ao obter token.',
            ];
        }

        return [
            'ok' => true,
            'message' => 'Token obtido.',
            'data' => $payload,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $payload
     */
    private function extractErrorMessage(?array $payload, string $fallback): string
    {
        if (! is_array($payload)) {
            return $fallback;
        }

        $message = trim((string) ($payload['message'] ?? $payload['error_description'] ?? $payload['error'] ?? ''));

        return $message !== '' ? $message : $fallback;
    }

    private function stateCacheKey(string $state): string
    {
        return 'meli_oauth_state:'.hash('sha256', $state);
    }
}

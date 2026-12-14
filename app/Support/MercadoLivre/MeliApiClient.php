<?php

namespace App\Support\MercadoLivre;

use App\Models\LojaVirtualMeli;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

final class MeliApiClient
{
    /**
     * @return array{ok: bool, message: string, data?: array<string, mixed>}
     */
    public function getShipment(string $accessToken, string|int $shipmentId): array
    {
        return $this->get('/shipments/'.urlencode((string) $shipmentId), $accessToken);
    }

    /**
     * @return array{ok: bool, message: string, data?: array<string, mixed>}
     */
    public function getMe(string $accessToken): array
    {
        return $this->get('/users/me', $accessToken);
    }

    /**
     * @return array{ok: bool, message: string, data?: array<string, mixed>}
     */
    public function getOrder(string $accessToken, string|int $orderId): array
    {
        return $this->get('/orders/'.urlencode((string) $orderId), $accessToken);
    }

    /**
     * Access token da loja. Renova SOMENTE quando já venceu (ou vence em instantes), sob trava por loja:
     * o refresh token do ML é de uso único, então duas renovações simultâneas invalidariam uma delas.
     */
    public function accessTokenFor(LojaVirtualMeli $meli): ?string
    {
        $token = trim((string) $meli->access_token);

        if ($token === '') {
            return null;
        }

        if (! $this->vencido($meli)) {
            return $token;
        }

        $trava = Cache::lock('meli:token:'.$meli->getKey(), 60);

        try {
            $trava->block(10);
        } catch (LockTimeoutException) {
            return null;
        }

        try {
            $meli->refresh();
            $token = trim((string) $meli->access_token);

            if ($token !== '' && ! $this->vencido($meli)) { // outro processo renovou enquanto esperávamos
                return $token;
            }

            $refresh = app(MeliOAuthService::class)->refreshAccessToken($meli);

            if (! $refresh['ok'] || ! is_array($refresh['data'])) {
                return null;
            }

            $novo = trim((string) ($refresh['data']['access_token'] ?? ''));

            if ($novo === '') {
                return null;
            }

            $meli->update([
                'access_token' => $novo,
                'refresh_token' => $refresh['data']['refresh_token'] ?? $meli->refresh_token,
                'token_expires_at' => $refresh['data']['expires_at'] ?? null,
            ]);

            return $novo;
        } finally {
            $trava->release();
        }
    }

    private function vencido(LojaVirtualMeli $meli): bool
    {
        $expiresAt = $meli->token_expires_at;

        return $expiresAt !== null && $expiresAt->lte(now()->addMinute());
    }

    /**
     * @return array{ok: bool, message: string, data?: array<string, mixed>}
     */
    private function get(string $path, string $accessToken): array
    {
        $response = Http::acceptJson()
            ->timeout(30)
            ->withToken($accessToken)
            ->get(rtrim((string) config('meli.api_url'), '/').$path);

        if (! $response->successful()) {
            return [
                'ok' => false,
                'message' => $this->extractErrorMessage($response->json(), 'Falha na API do Mercado Livre.'),
            ];
        }

        $payload = $response->json();

        if (! is_array($payload)) {
            return [
                'ok' => false,
                'message' => 'Resposta inválida da API do Mercado Livre.',
            ];
        }

        return [
            'ok' => true,
            'message' => 'OK',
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
}

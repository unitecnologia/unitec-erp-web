<?php

namespace App\Http\Controllers\Api\UnitecOs;

use App\Models\User;
use App\Support\UnitecOs\CatalogSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class SyncController
{
    public function pull(Request $request, CatalogSyncService $catalog): JsonResponse
    {
        ini_set('memory_limit', '512M');

        /** @var User $user */
        $user = $request->user();

        $signature = $catalog->pullSignature($user);
        $ifNoneMatch = trim((string) $request->header('If-None-Match'), '"');

        if ($ifNoneMatch !== '' && hash_equals($signature, $ifNoneMatch)) {
            return response()->json(null, 304)->setEtag($signature);
        }

        $since = null;
        $sinceRaw = $request->query('since');
        if (is_string($sinceRaw) && $sinceRaw !== '') {
            try {
                $since = Carbon::parse($sinceRaw);
            } catch (\Throwable) {
                $since = null;
            }
        }

        // Marca do início da leitura (menos 2 s): o que mudar durante a consulta entra no próximo pull.
        $pulledAt = now()->subSeconds(2)->toIso8601String();

        $limit = $request->query('limit') !== null
            ? max(100, min(5000, (int) $request->query('limit')))
            : null;
        $data = $catalog->pull(
            $user,
            $since,
            $limit,
            max(0, (int) $request->query('clientes_apos', 0)),
            max(0, (int) $request->query('produtos_apos', 0)),
        );

        return response()->json([
            'data' => $data,
            'full' => (bool) ($data['full'] ?? ($since === null)),
            'since' => $since?->toIso8601String(),
            'pulled_at' => $pulledAt,
        ])->setEtag($signature);
    }
}

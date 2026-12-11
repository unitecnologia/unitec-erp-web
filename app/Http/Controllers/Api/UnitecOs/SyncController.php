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

        $data = $catalog->pull($user, $since);
        $pulledAt = now()->toIso8601String();

        return response()->json([
            'data' => $data,
            'full' => (bool) ($data['full'] ?? ($since === null)),
            'since' => $since?->toIso8601String(),
            'pulled_at' => $pulledAt,
        ])->setEtag($signature);
    }
}

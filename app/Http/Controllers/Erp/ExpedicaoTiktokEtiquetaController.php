<?php

namespace App\Http\Controllers\Erp;

use App\Http\Controllers\Controller;
use App\Support\TikTokShop\TiktokExpedicaoService;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Entrega ao navegador a etiqueta oficial (PDF) da TikTok que o Controle de Expedição acabou de buscar.
 * O PDF vive 2 minutos no cache, só para o usuário que o pediu; nada é gravado em disco.
 */
class ExpedicaoTiktokEtiquetaController extends Controller
{
    public function __invoke(string $token): Response
    {
        $user = Auth::user();

        abort_unless($user, 403);
        abort_unless(preg_match('/^[A-Za-z0-9]{40}$/', $token) === 1, 404);

        $pdf = TiktokExpedicaoService::etiquetaPdf($token, (int) $user->getAuthIdentifier());

        abort_if($pdf === null, 404, 'Etiqueta expirada. Solicite novamente no Controle de Expedição.');

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="etiqueta-tiktok.pdf"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}

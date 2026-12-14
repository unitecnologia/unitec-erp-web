<?php

namespace App\Http\Controllers\OAuth;

use App\Http\Controllers\Controller;
use App\Support\TikTokShop\LojaVirtualTiktokService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Redirect URL do app TikTok Shop do cliente. Conclui a autorização iniciada em Lojas Virtuais.
 * Nunca exibe nem registra tokens, código de autorização ou App Secret.
 */
class TiktokOAuthController extends Controller
{
    public function callback(Request $request, LojaVirtualTiktokService $servico): Response
    {
        if (filled($request->query('error'))) {
            return $this->resultado(false, 'Autorização recusada na TikTok Shop. Volte ao ERP e tente novamente.');
        }

        $resultado = $servico->concluirAutorizacao(
            (string) $request->query('code', ''),
            (string) $request->query('state', ''),
            null,
            is_string($request->query('app_key')) ? $request->query('app_key') : null,
        );

        return $this->resultado(
            $resultado['ok'],
            $resultado['ok'] ? 'Conta TikTok Shop autorizada. Volte ao ERP — a conexão conclui automaticamente.' : $resultado['message'],
            $resultado['ok'] ? 200 : 422,
            $resultado['data']['seller_name'] ?? null,
        );
    }

    private function resultado(bool $ok, string $mensagem, int $status = 422, ?string $vendedor = null): Response
    {
        return response()->view('tiktok.autorizacao-resultado', [
            'ok' => $ok,
            'message' => $mensagem,
            'seller' => $vendedor,
        ], $status);
    }
}

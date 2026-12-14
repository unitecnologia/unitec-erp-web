<?php

namespace App\Http\Controllers\OAuth;

use App\Filament\Resources\LojaVirtualResource;
use App\Http\Controllers\Controller;
use App\Models\LojaVirtual;
use App\Support\Erp\ErpAccess;
use App\Support\Erp\ErpContext;
use App\Support\MercadoLivre\LojaVirtualMeliService;
use App\Support\MercadoLivre\MeliOAuthService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Retorno OAuth do Mercado Livre (servidor hub / OAuth direto). A URL /admin/meli/oauth/callback
 * é a registrada nos apps do ML e não pode mudar; o destino final é a tela de Lojas Virtuais.
 */
class MeliOAuthCallbackController extends Controller
{
    public function __invoke(Request $request, MeliOAuthService $oauth, LojaVirtualMeliService $lojas): RedirectResponse
    {
        $user = $request->user();

        if (! $user) {
            return redirect()->route('filament.admin.auth.login');
        }

        if (filled($request->query('error'))) {
            return $this->redirectTo(
                null,
                (string) $request->query('error_description', 'Autorização recusada no Mercado Livre.'),
                false,
            );
        }

        $code = trim((string) $request->query('code', ''));
        $state = trim((string) $request->query('state', ''));

        if ($code === '' || $state === '') {
            return $this->redirectTo(null, 'Retorno inválido do Mercado Livre.', false);
        }

        $result = $oauth->completeAuthorization($code, $state, (int) $user->getKey());

        $lojaId = (int) ($result['data']['loja_virtual_id'] ?? 0);

        if (! $result['ok'] || ! is_array($result['data'])) {
            return $this->redirectTo($lojaId ?: null, $result['message'], false);
        }

        $loja = LojaVirtual::query()->with('meli')->find($lojaId);

        if (! $loja || ! $loja->ehMercadoLivre()) {
            return $this->redirectTo(null, 'Loja Mercado Livre não encontrada para salvar o vínculo.', false);
        }

        $permitido = (ErpAccess::can($user, 'mercado_livre.config') || ErpAccess::can($user, 'lojas_virtuais.update'))
            && ErpContext::userCanAccessEmpresa((int) $loja->empresa_id, $user);

        if (! $permitido) {
            return $this->redirectTo($lojaId, 'Sem permissão para conectar Mercado Livre nesta loja.', false);
        }

        $conexao = $lojas->registrarConexao($loja, [
            'user_id' => (string) ($result['data']['user_id'] ?? ''),
            'nickname' => (string) ($result['data']['nickname'] ?? ''),
            'access_token' => (string) ($result['data']['access_token'] ?? ''),
            'refresh_token' => (string) ($result['data']['refresh_token'] ?? ''),
            'expires_at' => $result['data']['expires_at'] ?? null,
        ]);

        return $this->redirectTo($lojaId, $conexao['ok'] ? $result['message'] : $conexao['message'], $conexao['ok']);
    }

    private function redirectTo(?int $lojaId, string $message, bool $ok): RedirectResponse
    {
        $redirect = redirect()->to(LojaVirtualResource::getUrl('index'))
            ->with($ok ? 'meli_oauth_success' : 'meli_oauth_error', $message);

        return $lojaId ? $redirect->with('meli_oauth_loja', $lojaId) : $redirect;
    }
}

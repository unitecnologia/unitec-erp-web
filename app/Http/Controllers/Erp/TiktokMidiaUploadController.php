<?php

namespace App\Http\Controllers\Erp;

use App\Http\Controllers\Controller;
use App\Models\LojaVirtual;
use App\Models\LojaVirtualProduto;
use App\Support\Erp\ErpAccess;
use App\Support\Erp\ErpContext;
use App\Support\TikTokShop\TiktokMidiaTemporaria;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Recebe, em blocos de 1 MB, fotos adicionais e o vídeo escolhidos no computador para publicar um
 * produto na TikTok Shop. Grava só em arquivo temporário (ver TiktokMidiaTemporaria); não toca no
 * cadastro do produto. O corpo é binário puro (não passa por upload_max_filesize do PHP).
 */
class TiktokMidiaUploadController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        if (! (ErpAccess::currentCan('lojas_virtuais.tiktok') || ErpAccess::currentCan('lojas_virtuais.update'))) {
            return $this->resposta(false, 'Sem permissão para publicar na TikTok Shop.', 403);
        }

        $lojaId = (int) $request->header('X-TT-Loja');
        $produtoId = (int) $request->header('X-TT-Produto');

        if (! $this->lojaAcessivel($lojaId) || ! LojaVirtualProduto::query()->where('loja_virtual_id', $lojaId)->where('product_id', $produtoId)->exists()) {
            return $this->resposta(false, 'Produto não encontrado nesta loja.', 404);
        }

        $r = TiktokMidiaTemporaria::receberBloco(
            $lojaId,
            $produtoId,
            (string) $request->header('X-TT-Tipo'),
            (string) $request->header('X-TT-Upload'),
            rawurldecode((string) $request->header('X-TT-Nome')),
            (int) $request->header('X-TT-Total'),
            (int) $request->header('X-TT-Offset'),
            $request->getContent(),
        );

        return $this->resposta($r['ok'], $r['message'], $r['http'], ['concluido' => $r['concluido'], 'arquivo' => $r['arquivo']]);
    }

    private function lojaAcessivel(int $lojaId): bool
    {
        if ($lojaId <= 0) {
            return false;
        }

        $query = LojaVirtual::query()->whereKey($lojaId)->where('plataforma', LojaVirtual::PLATAFORMA_TIKTOK_SHOP);
        $empresa = ErpContext::currentEmpresaId();

        if ($empresa) {
            return $query->where('empresa_id', $empresa)->exists();
        }

        $ids = ErpContext::accessibleEmpresaIds();

        return $ids !== [] && $query->whereIn('empresa_id', $ids)->exists();
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function resposta(bool $ok, string $mensagem, int $http, array $extra = []): JsonResponse
    {
        return response()->json(['ok' => $ok, 'message' => $mensagem] + $extra, $http);
    }
}

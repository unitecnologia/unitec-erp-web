<?php

namespace App\Http\Controllers\Erp;

use App\Http\Controllers\Controller;
use App\Models\LojaVirtual;
use App\Models\LojaVirtualProduto;
use App\Models\Product;
use App\Support\Erp\ErpAccess;
use App\Support\Erp\ErpContext;
use App\Support\TikTokShop\TiktokMidiaTemporaria;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * Visualização das mídias do anúncio da TikTok Shop (somente leitura):
 * - `mini=1`: miniatura pequena (foto principal do ERP, fotos adicionais ou capa do vídeo);
 * - sem `mini`: arquivo completo, só quando o usuário abre a visualização (vídeo com suporte a Range).
 * Nada daqui grava no banco; miniaturas ficam na pasta temporária do produto.
 */
class TiktokMidiaVisualizarController extends Controller
{
    private const CACHE = 'private, max-age=300';

    public function ver(Request $request): Response
    {
        if (! $this->autorizado()) {
            abort(403);
        }

        $lojaId = (int) $request->query('loja');
        $produtoId = (int) $request->query('produto');
        $arquivo = (string) $request->query('arq');
        $mini = $request->boolean('mini');

        if (! $this->lojaAcessivel($lojaId) || ! LojaVirtualProduto::query()->where('loja_virtual_id', $lojaId)->where('product_id', $produtoId)->exists()) {
            abort(404);
        }

        if ($arquivo === 'principal') {
            $origem = $this->fotoPrincipal($produtoId);

            if ($origem === null) {
                abort(404);
            }

            if (! $mini) {
                return response()->file($origem, ['Cache-Control' => self::CACHE]);
            }

            $chave = 'principal-'.filemtime($origem);
            $miniatura = TiktokMidiaTemporaria::miniaturaFoto($lojaId, $produtoId, $chave, $origem);

            if ($miniatura === null) {
                abort(404);
            }

            TiktokMidiaTemporaria::limparMiniaturasAntigas($lojaId, $produtoId, 'principal', $chave);

            return response()->file($miniatura, ['Cache-Control' => self::CACHE, 'Content-Type' => 'image/jpeg']);
        }

        $caminho = TiktokMidiaTemporaria::caminho($lojaId, $produtoId, $arquivo);

        if ($caminho === null) {
            abort(404);
        }

        $ehVideo = str_starts_with($arquivo, 'video-');

        if (! $mini) {
            return response()->file($caminho, ['Cache-Control' => self::CACHE]);
        }

        // Capa do vídeo: enviada pelo navegador ao anexar (sem ffmpeg no servidor).
        $miniatura = $ehVideo
            ? TiktokMidiaTemporaria::capaVideo($lojaId, $produtoId, $arquivo)
            : TiktokMidiaTemporaria::miniaturaFoto($lojaId, $produtoId, $arquivo, $caminho);

        if ($miniatura === null) {
            abort(404);
        }

        return response()->file($miniatura, ['Cache-Control' => self::CACHE, 'Content-Type' => 'image/jpeg']);
    }

    /** Recebe a capa (JPEG pequeno) do vídeo gerada no navegador. */
    public function capa(Request $request): JsonResponse
    {
        if (! $this->autorizado()) {
            return response()->json(['ok' => false, 'message' => 'Sem permissão.'], 403);
        }

        $lojaId = (int) $request->header('X-TT-Loja');
        $produtoId = (int) $request->header('X-TT-Produto');

        if (! $this->lojaAcessivel($lojaId) || ! LojaVirtualProduto::query()->where('loja_virtual_id', $lojaId)->where('product_id', $produtoId)->exists()) {
            return response()->json(['ok' => false, 'message' => 'Produto não encontrado nesta loja.'], 404);
        }

        $r = TiktokMidiaTemporaria::salvarCapaVideo($lojaId, $produtoId, (string) $request->header('X-TT-Arquivo'), $request->getContent());

        return response()->json($r, $r['ok'] ? 200 : 422);
    }

    private function autorizado(): bool
    {
        return ErpAccess::currentCan('lojas_virtuais.tiktok') || ErpAccess::currentCan('lojas_virtuais.update');
    }

    /** Foto do cadastro do produto (disco público), sem caminhos fora da pasta. */
    private function fotoPrincipal(int $produtoId): ?string
    {
        $path = ltrim(str_replace('\\', '/', (string) Product::query()->whereKey($produtoId)->value('foto_path')), '/');

        if ($path === '' || str_contains($path, '..')) {
            return null;
        }

        $disco = Storage::disk('public');

        if (! $disco->exists($path)) {
            return null;
        }

        $absoluto = $disco->path($path);

        return is_file($absoluto) ? $absoluto : null;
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
}

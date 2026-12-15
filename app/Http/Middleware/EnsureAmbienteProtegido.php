<?php

namespace App\Http\Middleware;

use App\Support\Erp\Atualizacao\AmbienteEstado;
use App\Support\Erp\Atualizacao\CupomAtivo;
use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Protege servidor e estacoes que compartilham o banco durante uma atualizacao.
 *
 * - Versao do codigo diferente da versao do schema no banco => tela "Atualizando..." (sem SQLite, sem polling:
 *   uma leitura da linha unica por requisicao, com memo de 3 s).
 * - Estado "drenando": so quem tem operacao em andamento continua; novas operacoes ficam pausadas.
 * - Estado "atualizando"/"falha": ambiente protegido ate o servidor concluir ou ser recuperado.
 *
 * Instalacao sem a tabela de estado (servidor unico antigo) nunca e bloqueada.
 * Usado nos paineis (authMiddleware + persistentMiddleware do Livewire) e no grupo api.
 */
class EnsureAmbienteProtegido
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($this->isExempt($request)) {
            return $next($request);
        }

        try {
            $api = $request->is('api/*') || $request->expectsJson() && ! $request->hasHeader('X-Livewire');
            $userId = $api ? null : Auth::id();
            $bloqueio = AmbienteEstado::bloqueio($userId !== null ? (int) $userId : null, $api);
        } catch (\Throwable) {
            // Nunca derruba o ERP por falha da propria verificacao.
            return $next($request);
        }

        if ($bloqueio === null) {
            $resposta = $next($request);
            if (! $api && $userId !== null) {
                CupomAtivo::sincronizar(); // marca/desmarca "cupom em andamento" para a drenagem do servidor
            }

            return $resposta;
        }

        $resposta = $this->resposta($request, $bloqueio);

        // Livewire (persistentMiddleware) so interrompe a requisicao por excecao/redirect.
        if ($request->hasHeader('X-Livewire')) {
            throw new HttpResponseException($resposta);
        }

        return $resposta;
    }

    /**
     * @param  array{codigo: string, titulo: string, mensagem: string}  $bloqueio
     */
    private function resposta(Request $request, array $bloqueio): Response
    {
        if ($request->is('api/*') || ($request->expectsJson() && ! $request->hasHeader('X-Livewire'))) {
            return response()->json([
                'message' => $bloqueio['mensagem'],
                'codigo' => $bloqueio['codigo'],
            ], 503, ['Retry-After' => '15']);
        }

        return response()->view('erp.ambiente-protegido', [
            'titulo' => $bloqueio['titulo'],
            'mensagem' => $bloqueio['mensagem'],
            'codigo' => $bloqueio['codigo'],
            'versaoLocal' => AmbienteEstado::versaoLocal(),
        ], 503, ['Retry-After' => '15', 'Cache-Control' => 'no-store']);
    }

    private function isExempt(Request $request): bool
    {
        if ($request->routeIs('filament.admin.auth.logout')
            || $request->routeIs('filament.gestor.auth.logout')
            || $request->routeIs('filament.inventario.auth.logout')) {
            return true;
        }

        $path = trim($request->path(), '/');

        return $path === 'api/health'
            || str_starts_with($path, 'api/health/')
            || str_contains($path, '/login');
    }
}

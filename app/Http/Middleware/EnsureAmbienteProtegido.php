<?php

namespace App\Http\Middleware;

use App\Support\Erp\Atualizacao\AmbienteEstado;
use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Unica protecao entre servidor e estacoes: ESTACAO com codigo mais antigo que a versao aplicada no servidor
 * fica na tela "Atualizando esta estacao..." ate acompanhar o servidor (o banco ja esta no schema novo).
 *
 * Servidor e instalacao de PC unico (banco local) nunca sao bloqueados aqui: sem leitura de banco, sem custo.
 * Nao ha trava por venda, caixa, NFC-e, PIX, TEF nem estado persistente de atualizacao.
 */
class EnsureAmbienteProtegido
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($this->isExempt($request)) {
            return $next($request);
        }

        try {
            $bloqueio = AmbienteEstado::bloqueio();
        } catch (\Throwable) {
            // Nunca derruba o ERP por falha da propria verificacao.
            return $next($request);
        }

        if ($bloqueio === null) {
            return $next($request);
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

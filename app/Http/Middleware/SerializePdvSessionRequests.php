<?php

namespace App\Http\Middleware;

use App\Filament\Pages\PdvPage;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * O cupom do PDV vive na sessão (driver file), e cada requisição grava a sessão inteira ao terminar.
 * Duas requisições do PDV em paralelo (bip × F6, bip × impressão, duas abas) fazem a última
 * sobrescrever a outra: some um bip ou volta um item cancelado.
 *
 * Liga o bloqueio de sessão nativo do Laravel só para requisições do PDV; os demais módulos seguem iguais.
 */
final class SerializePdvSessionRequests
{
    /** Cobre a finalização com transmissão fiscal (mesmo prazo de VendaFiscalLock::TTL_SEGUNDOS). */
    private const TRAVA_SEGUNDOS = 300;

    private const ESPERA_SEGUNDOS = 30;

    /** @var list<string> */
    private const COMPONENTES_PDV = ['app.filament.pages.pdv-page', 'erp.pdv-hot-path'];

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->ehRequisicaoDoPdv($request)) {
            return $next($request);
        }

        $original = [
            'session.block' => config('session.block'),
            'session.block_lock_seconds' => config('session.block_lock_seconds'),
            'session.block_wait_seconds' => config('session.block_wait_seconds'),
        ];

        config([
            'session.block' => true,
            'session.block_lock_seconds' => self::TRAVA_SEGUNDOS,
            'session.block_wait_seconds' => self::ESPERA_SEGUNDOS,
        ]);

        // Restaura no fim: em modo worker o config sobrevive entre requisições.
        try {
            return $next($request);
        } finally {
            config($original);
        }
    }

    private function ehRequisicaoDoPdv(Request $request): bool
    {
        $caminhoPdv = 'admin/' . PdvPage::getSlug();

        if ($request->is($caminhoPdv)) {
            return true;
        }

        $referer = (string) $request->headers->get('referer', '');
        if ($referer !== '') {
            $host = parse_url($referer, PHP_URL_HOST);
            $caminho = trim((string) parse_url($referer, PHP_URL_PATH), '/');

            if ($caminho === $caminhoPdv && (! is_string($host) || strcasecmp($host, $request->getHost()) === 0)) {
                return true;
            }
        }

        if (! $request->isMethod('POST') || ! $request->is('livewire/update')) {
            return false;
        }

        $corpo = $request->getContent();
        foreach (self::COMPONENTES_PDV as $nome) {
            if (str_contains($corpo, $nome)) {
                return true;
            }
        }

        return false;
    }
}

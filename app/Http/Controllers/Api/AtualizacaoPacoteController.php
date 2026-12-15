<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Erp\Atualizacao\AmbienteEstado;
use App\Support\Erp\Node\NodeRole;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Servidor entrega as estacoes o ZIP EXATO que ele aplicou (mesmo SHA256), em vez de depender de o canal
 * "update" do GitHub ainda estar na mesma versao. Download retomavel (Range) feito pelo UnitecErpServer.
 *
 * Seguranca: so no servidor, token por versao gravado no banco compartilhado (hash_equals), sem token = 404
 * (nao revela existencia), nenhum caminho vem do cliente.
 */
class AtualizacaoPacoteController extends Controller
{
    public function __invoke(Request $request, string $versao): BinaryFileResponse|Response
    {
        if (! NodeRole::servidor() || ! preg_match('/^\d+(\.\d+){1,5}$/', $versao)) {
            return response('', 404);
        }

        $token = (string) ($request->bearerToken() ?? '');
        $row = AmbienteEstado::ler(true);
        $esperado = trim((string) ($row['pacote_token'] ?? ''));
        if ($token === '' || $esperado === '' || ! hash_equals($esperado, $token)
            || trim((string) ($row['pacote_versao'] ?? '')) !== $versao) {
            return response('', 404);
        }

        $pacote = AmbienteEstado::pacoteRetido($versao);
        if ($pacote === null) {
            return response('', 404);
        }

        return response()->file(AmbienteEstado::pacoteCaminho($versao), [
            'Content-Type' => 'application/zip',
            'Content-Disposition' => 'attachment; filename="Unitec-ERP-Update-'.$versao.'.zip"',
            'X-Unitec-Sha256' => $pacote['sha256'],
            'Cache-Control' => 'no-store',
        ]);
    }
}

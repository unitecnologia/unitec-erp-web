<?php

namespace App\Http\Controllers\Erp;

use App\Filament\Resources\EstoqueTransferenciaResource;
use App\Http\Controllers\Controller;
use App\Models\Empresa;
use App\Models\EstoqueTransferencia;
use App\Support\Erp\ErpAccess;
use App\Support\Erp\ErpContext;
use App\Support\Erp\Reports\EstoqueTransferenciaReport;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class EstoqueTransferenciaReportController extends Controller
{
    public function __invoke(Request $request): View|Response
    {
        abort_unless(Auth::user(), 403);
        abort_unless(
            ErpAccess::currentCan('transferencia_estoque.access')
            || ErpAccess::currentCan('ajuste_estoque.access'),
            403
        );

        $snapshot = $this->resolveSnapshot($request);
        abort_if($snapshot === null, 404);

        $empresa = $this->currentEmpresa();
        $data = EstoqueTransferenciaReport::viewDataFromSnapshot($snapshot, $empresa);
        $data['autoPrint'] = $request->boolean('auto');
        $data['reportUrl'] = $request->url();
        $data['closeUrl'] = EstoqueTransferenciaResource::getUrl('index');
        $data['pdfUrl'] = $request->fullUrlWithQuery(['pdf' => 1, 'auto' => null]);

        if ($request->boolean('pdf')) {
            $numero = preg_replace('/\D/', '', (string) $data['numero']) ?: 'provisoria';

            return Pdf::loadView('reports.estoque-transferencia-pdf', $data)
                ->setPaper('a4', 'portrait')
                ->download('transferencia-estoque-'.$numero.'.pdf');
        }

        return view('reports.estoque-transferencia', $data);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function resolveSnapshot(Request $request): ?array
    {
        $token = trim((string) $request->query('token', ''));
        if ($token !== '') {
            $snapshot = session(EstoqueTransferenciaReport::SESSION_PREFIX.$token);

            return is_array($snapshot) ? $snapshot : null;
        }

        $id = (int) $request->query('id', 0);
        if ($id <= 0) {
            return null;
        }

        $empresaId = (int) (ErpContext::currentEmpresaId() ?? 0);
        $transferencia = EstoqueTransferencia::query()
            ->with(['itens.product', 'estoqueOrigem', 'estoqueDestino', 'funcionario'])
            ->whereKey($id)
            ->when($empresaId > 0, fn ($q) => $q->where('empresa_origem_id', $empresaId))
            ->first();

        return $transferencia ? EstoqueTransferenciaReport::snapshotFromTransferencia($transferencia) : null;
    }

    private function currentEmpresa(): ?Empresa
    {
        $empresaId = session('erp_empresa_id', Auth::user()?->empresa_id);

        return $empresaId ? Empresa::query()->find($empresaId) : null;
    }
}

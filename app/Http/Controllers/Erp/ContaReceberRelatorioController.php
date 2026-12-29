<?php

namespace App\Http\Controllers\Erp;

use App\Http\Controllers\Controller;
use App\Models\Empresa;
use App\Support\Erp\ErpAccess;
use App\Support\Erp\Queries\ContaReceberRelatorioQuery;
use App\Support\Erp\Reports\ContaReceberRelatorio;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ContaReceberRelatorioController extends Controller
{
    public function __invoke(Request $request): View|Response|StreamedResponse|RedirectResponse
    {
        abort_unless(ErpAccess::currentCan('contas_receber.print'), 403);

        $wantsExport = $request->boolean('pdf') || $request->boolean('csv');

        if (! $request->boolean('gerar') && ! $wantsExport) {
            return redirect()->to($this->filtersUrl($request));
        }

        if ($wantsExport && ! $request->boolean('gerar')) {
            abort(422, 'Gere o relatório antes de exportar.');
        }

        $query = ContaReceberRelatorioQuery::fromRequest($request);
        $columns = ContaReceberRelatorio::resolveColumns($request->query('cols'));
        $fetched = $query->fetch($request);
        $empresa = $this->currentEmpresa();

        $data = [
            'empresa' => $empresa,
            'groups' => $fetched['groups'],
            'rows' => $fetched['rows'],
            'columns' => $columns,
            'columnLabels' => ContaReceberRelatorio::columnDefinitions(),
            'reportTitle' => 'RELATÓRIO DE CONTAS A RECEBER',
            'summaryLines' => $query->summaryLines($request),
            'printedAt' => now(),
            'empresaEndereco' => $this->formatEmpresaEndereco($empresa),
            'logoDataUri' => $this->logoDataUri($empresa),
            'logoUrl' => $empresa?->logoUrl(),
            'resumo' => $fetched['totals'],
            'agrupar' => $query->agrupar,
            'filters' => $this->filterState($request, $query, $columns),
            'reportUrl' => route('erp.reports.contas-receber'),
            'filtersUrl' => $this->filtersUrl($request),
            'closeUrl' => $this->closeUrl($request),
            'autoPrint' => $request->boolean('auto'),
        ];

        if ($request->boolean('pdf')) {
            $pdf = Pdf::loadView('reports.contas-receber-pdf', $data)
                ->setPaper('a4', 'landscape');

            $dompdf = $pdf->getDomPDF();
            $dompdf->render();
            $canvas = $dompdf->getCanvas();
            $font = $dompdf->getFontMetrics()->getFont('Helvetica');
            $canvas->page_text(
                $canvas->get_width() - 78,
                $canvas->get_height() - 18,
                'Pág. {PAGE_NUM} / {PAGE_COUNT}',
                $font,
                7,
                [0.2, 0.2, 0.2]
            );

            return response($dompdf->output(), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="relatorio-contas-receber.pdf"',
            ]);
        }

        if ($request->boolean('csv')) {
            return $this->csvResponse($fetched['groups'], $columns, $query->agrupar, $fetched['totals']);
        }

        return view('reports.contas-receber', $data);
    }

    /**
     * @param  list<array{key: string, label: string, rows: list<array<string, mixed>>, totals: array<string, float|int>}>  $groups
     * @param  list<string>  $columns
     * @param  array<string, float|int>  $totals
     */
    protected function csvResponse(array $groups, array $columns, string $agrupar, array $totals): StreamedResponse
    {
        $labels = ContaReceberRelatorio::columnDefinitions();

        return response()->streamDownload(function () use ($groups, $columns, $labels, $agrupar, $totals): void {
            $handle = fopen('php://output', 'w');

            if ($handle === false) {
                return;
            }

            fwrite($handle, "\xEF\xBB\xBF");

            $header = [];
            if ($agrupar !== 'nenhum') {
                $header[] = 'GRUPO';
            }
            foreach ($columns as $column) {
                $header[] = $labels[$column] ?? $column;
            }
            fputcsv($handle, $header, ';');

            foreach ($groups as $group) {
                foreach ($group['rows'] as $row) {
                    $line = [];
                    if ($agrupar !== 'nenhum') {
                        $line[] = $group['label'];
                    }
                    foreach ($columns as $column) {
                        $line[] = ContaReceberRelatorio::cellValue($row, $column);
                    }
                    fputcsv($handle, $line, ';');
                }

                if ($agrupar !== 'nenhum') {
                    fputcsv($handle, [
                        'SUBTOTAL '.$group['label'],
                        'QTD '.$group['totals']['qtd'],
                        'VALOR '.ContaReceberRelatorio::formatMoney((float) $group['totals']['valor']),
                        'RECEBIDO '.ContaReceberRelatorio::formatMoney((float) $group['totals']['recebido']),
                        'SALDO '.ContaReceberRelatorio::formatMoney((float) $group['totals']['saldo']),
                        'JUROS '.ContaReceberRelatorio::formatMoney((float) $group['totals']['juros']),
                        'MULTA '.ContaReceberRelatorio::formatMoney((float) $group['totals']['multa']),
                        'CORRIGIDO '.ContaReceberRelatorio::formatMoney((float) $group['totals']['valor_corrigido']),
                    ], ';');
                }
            }

            fputcsv($handle, [
                'TOTAL GERAL',
                'QTD '.$totals['qtd'],
                'VALOR '.ContaReceberRelatorio::formatMoney((float) $totals['valor']),
                'RECEBIDO '.ContaReceberRelatorio::formatMoney((float) $totals['recebido']),
                'SALDO '.ContaReceberRelatorio::formatMoney((float) $totals['saldo']),
                'JUROS '.ContaReceberRelatorio::formatMoney((float) $totals['juros']),
                'MULTA '.ContaReceberRelatorio::formatMoney((float) $totals['multa']),
                'CORRIGIDO '.ContaReceberRelatorio::formatMoney((float) $totals['valor_corrigido']),
            ], ';');

            fclose($handle);
        }, 'relatorio-contas-receber.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * @param  list<string>  $columns
     * @return array<string, mixed>
     */
    protected function filterState(Request $request, ContaReceberRelatorioQuery $query, array $columns): array
    {
        return array_merge($query->filterQuery(), [
            'gerar' => 1,
            'cols' => $columns,
            'return' => $this->filtersUrl($request),
        ]);
    }

    protected function filtersUrl(Request $request): string
    {
        $params = $request->query();
        foreach (['gerar', 'pdf', 'csv', 'auto', 'return'] as $key) {
            unset($params[$key]);
        }

        $base = route('erp.reports.contas-receber.filtros');

        return $params === [] ? $base : $base.'?'.http_build_query($params);
    }

    protected function closeUrl(Request $request): string
    {
        $returnUrl = trim((string) $request->query('return'));

        if ($returnUrl !== '' && str_starts_with($returnUrl, url('/admin'))) {
            return $returnUrl;
        }

        return $this->filtersUrl($request);
    }

    protected function currentEmpresa(): ?Empresa
    {
        $empresaId = session('erp_empresa_id', Auth::user()?->empresa_id);

        return $empresaId ? Empresa::query()->find($empresaId) : null;
    }

    protected function formatEmpresaEndereco(?Empresa $empresa): string
    {
        if (! $empresa) {
            return '';
        }

        $partes = array_filter([
            filled($empresa->endereco) ? mb_strtoupper(trim($empresa->endereco), 'UTF-8') : null,
            filled($empresa->numero) ? trim((string) $empresa->numero) : null,
            filled($empresa->bairro) ? mb_strtoupper(trim($empresa->bairro), 'UTF-8') : null,
        ]);

        if ($partes === []) {
            return '';
        }

        $endereco = array_shift($partes);

        if ($partes !== []) {
            $endereco .= ', '.implode(' - ', $partes);
        }

        return 'END: '.$endereco;
    }

    protected function logoDataUri(?Empresa $empresa): ?string
    {
        if (! $empresa || blank($empresa->logo_path)) {
            return null;
        }

        if (! Storage::disk('public')->exists($empresa->logo_path)) {
            return null;
        }

        $contents = Storage::disk('public')->get($empresa->logo_path);
        $mime = Storage::disk('public')->mimeType($empresa->logo_path) ?: 'image/png';

        return 'data:'.$mime.';base64,'.base64_encode($contents);
    }
}

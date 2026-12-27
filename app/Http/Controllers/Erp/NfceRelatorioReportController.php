<?php

namespace App\Http\Controllers\Erp;

use App\Filament\Resources\NfceResource;
use App\Http\Controllers\Controller;
use App\Models\Empresa;
use App\Models\PdvVendaNfce;
use App\Support\Erp\Nfce\NfceSubstituidasCanceladas;
use App\Support\Erp\Queries\NfceListQueryBuilder;
use App\Support\Erp\Reports\NfceRelatorioReport;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class NfceRelatorioReportController extends Controller
{
    public function __invoke(Request $request): View|Response
    {
        $empresa = $this->currentEmpresa();
        $builder = NfceListQueryBuilder::fromRequest($request);
        $nfces = $this->nfcesDoRelatorio($builder);
        [$empresaEnderecoLinha1, $empresaEnderecoLinha2] = $this->formatEmpresaEnderecoLinhas($empresa);

        $data = [
            'empresa' => $empresa,
            'reportTitle' => 'RELATÓRIO DE NFC-e',
            'statusLabel' => NfceRelatorioReport::statusLabel($builder->statusFilter),
            'periodLabel' => NfceRelatorioReport::periodSummary($builder->periodoDe, $builder->periodoAte),
            'resumidoRows' => NfceRelatorioReport::buildResumido($nfces),
            'detalhadoSections' => NfceRelatorioReport::buildDetalhado($nfces),
            'tributacaoRows' => $this->tributacaoEmLotes($nfces),
            'grandTotal' => NfceRelatorioReport::formatMoney(NfceRelatorioReport::grandTotal($nfces)),
            'substituidas' => NfceRelatorioReport::resumoSubstituidas($nfces),
            'printedAt' => now(),
            'empresaEnderecoLinha1' => $empresaEnderecoLinha1,
            'empresaEnderecoLinha2' => $empresaEnderecoLinha2,
            'logoDataUri' => $this->logoDataUri($empresa),
            'logoUrl' => $empresa?->logoUrl(),
            'filters' => $this->filterState($request, $builder),
            'filterOptions' => [
                'status' => PdvVendaNfce::tabLabels(),
            ],
            'reportUrl' => route('erp.reports.nfce-relatorio'),
            'closeUrl' => $this->closeUrl($builder),
            'autoPrint' => $request->boolean('auto'),
        ];

        unset($nfces);

        if ($request->boolean('pdf')) {
            return Pdf::loadView('reports.nfce-relatorio-pdf', $data)
                ->setPaper('a4', 'landscape')
                ->download('relatorio-nfce.pdf');
        }

        return view('reports.nfce-relatorio', $data);
    }

    /**
     * Colunas dos três layouts. O XML entra depois, em lotes, só na tributação.
     *
     * @return EloquentCollection<int, PdvVendaNfce>
     */
    protected function nfcesDoRelatorio(NfceListQueryBuilder $builder): EloquentCollection
    {
        $table = (new PdvVendaNfce)->getTable();
        $vendaColunas = ['pdvVenda' => static fn ($query) => $query->select(['id', 'total', 'fechado_em'])];

        $nfces = $builder->build()
            ->setEagerLoads([])
            ->select([
                $table.'.id',
                $table.'.numero',
                $table.'.chave',
                $table.'.protocolo',
                $table.'.autorizada_em',
                $table.'.pdv_venda_id',
            ])
            ->with($vendaColunas)
            ->get();

        if ($builder->statusFilter !== PdvVendaNfce::TAB_CANCELADOS) {
            return $nfces;
        }

        // Mesmo critério da aba Cancelados: originais canceladas por substituição (110112).
        $originais = NfceSubstituidasCanceladas::registrosRelatorio(
            NfceSubstituidasCanceladas::query(
                $builder->empresaId,
                $builder->periodoDe,
                $builder->periodoAte,
                $builder->chaveFilter,
                $builder->searchColumn,
                $builder->localSearch,
                static fn (Builder $query) => $builder->aplicarBusca($query),
            ),
            $vendaColunas,
        );

        if ($originais === []) {
            return $nfces;
        }

        return $nfces->concat($originais)
            ->sortBy(static fn (PdvVendaNfce $nfce): array => [
                (string) ($nfce->pdvVenda?->fechado_em ?? ''),
                (int) $nfce->numero,
            ])
            ->values();
    }

    /**
     * Mesma soma de {@see NfceRelatorioReport::buildTributacao}, nota a nota e na ordem do relatório.
     * Cada lote traz 100 XMLs; a nota libera o XML ao terminar.
     *
     * @param  EloquentCollection<int, PdvVendaNfce>  $nfces
     * @return list<array{cst: string, csosn: string, total: string, total_raw: float}>
     */
    protected function tributacaoEmLotes(EloquentCollection $nfces): array
    {
        $grupos = [];

        foreach ($nfces->chunk(100) as $lote) {
            $ids = [];

            foreach ($lote as $nota) {
                $ids[] = (int) $nota->id;
            }

            $reais = array_values(array_filter($ids, static fn (int $id): bool => $id > 0));
            $xmls = ($reais === [] ? collect() : PdvVendaNfce::query()->whereIn('id', $reais)->pluck('xml', 'id'))
                ->union(NfceSubstituidasCanceladas::xmlsOriginais(array_values(array_diff($ids, $reais))));

            foreach ($lote as $nota) {
                $id = (int) $nota->id;
                $nota->setAttribute('xml', $xmls[$id] ?? $xmls[(string) $id] ?? null);

                foreach (NfceRelatorioReport::extractTributacaoLinhas($nota) as $linha) {
                    $chave = $linha['cst'].'|'.$linha['csosn'];
                    $grupos[$chave] = ($grupos[$chave] ?? 0.0) + $linha['total_raw'];
                }

                $nota->offsetUnset('xml');
                $nota->pdvVenda?->unsetRelation('itens');
            }

            unset($xmls);
        }

        ksort($grupos);

        $rows = [];

        foreach ($grupos as $chave => $total) {
            [$cst, $csosn] = array_pad(explode('|', (string) $chave, 2), 2, '');
            $rows[] = [
                'cst' => $cst,
                'csosn' => $csosn,
                'total' => NfceRelatorioReport::formatMoney((float) $total),
                'total_raw' => (float) $total,
            ];
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    protected function filterState(Request $request, NfceListQueryBuilder $builder): array
    {
        return [
            'status' => $builder->statusFilter,
            'de' => $builder->periodoDe,
            'ate' => $builder->periodoAte,
            'chave' => $builder->chaveFilter,
            'campo' => $builder->searchColumn,
            'q' => $builder->localSearch,
        ];
    }

    protected function closeUrl(NfceListQueryBuilder $builder): string
    {
        $params = array_filter(
            $builder->reportFilters(),
            fn ($value): bool => filled($value),
        );

        $url = NfceResource::getUrl('index');

        return $params === [] ? $url : $url.'?'.http_build_query($params);
    }

    protected function currentEmpresa(): ?Empresa
    {
        $empresaId = session('erp_empresa_id', Auth::user()?->empresa_id);

        return $empresaId ? Empresa::query()->find($empresaId) : null;
    }

    /**
     * @return array{0: string, 1: string}
     */
    protected function formatEmpresaEnderecoLinhas(?Empresa $empresa): array
    {
        if (! $empresa) {
            return ['', ''];
        }

        $rua = filled($empresa->endereco) ? mb_strtoupper(trim($empresa->endereco), 'UTF-8') : null;
        $numero = filled($empresa->numero) ? trim((string) $empresa->numero) : null;
        $bairro = filled($empresa->bairro) ? mb_strtoupper(trim($empresa->bairro), 'UTF-8') : null;
        $cidade = filled($empresa->cidade) ? mb_strtoupper(trim($empresa->cidade), 'UTF-8') : null;
        $uf = filled($empresa->uf) ? strtoupper(trim((string) $empresa->uf)) : null;

        $linha1Partes = [];

        if ($rua) {
            $linha1Partes[] = $numero ? $rua.', '.$numero : $rua;
        }

        if ($bairro) {
            $linha1Partes[] = $bairro;
        }

        $linha2 = $cidade;

        if ($uf) {
            $linha2 = $linha2 ? $linha2.'- '.$uf : $uf;
        }

        return [
            implode(' - ', array_filter($linha1Partes)),
            (string) $linha2,
        ];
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

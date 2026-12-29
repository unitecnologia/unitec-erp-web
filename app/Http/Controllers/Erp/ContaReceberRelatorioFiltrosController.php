<?php

namespace App\Http\Controllers\Erp;

use App\Http\Controllers\Controller;
use App\Models\PlanoConta;
use App\Models\Vendedor;
use App\Support\Erp\ErpAccess;
use App\Support\Erp\ErpContext;
use App\Support\Erp\Queries\ContaReceberRelatorioQuery;
use App\Support\Erp\Reports\ContaReceberRelatorio;
use App\Support\Erp\Reports\ReportEmpresaScope;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Tela exclusiva de filtros do Relatório de Contas a Receber.
 * Não consulta títulos até o usuário confirmar em Gerar Relatório.
 */
class ContaReceberRelatorioFiltrosController extends Controller
{
    public function __invoke(Request $request): View
    {
        abort_unless(ErpAccess::currentCan('contas_receber.print'), 403);

        $query = ContaReceberRelatorioQuery::fromRequest($request);
        $empresa = ErpContext::currentEmpresa();
        $empresaLabel = $empresa
            ? trim((string) ($empresa->fantasia ?: $empresa->nome ?: $empresa->razao_social ?: ('#'.$empresa->id)))
            : '—';

        $requestedCols = $request->query('cols');
        $cols = ContaReceberRelatorio::resolveColumns(is_array($requestedCols) ? $requestedCols : null);

        $vendedorOptions = ['todos' => 'Todos'];
        foreach (Vendedor::query()->where('ativo', true)->orderBy('nome')->get(['id', 'nome']) as $vendedor) {
            $vendedorOptions[(string) $vendedor->id] = (string) $vendedor->nome;
        }

        $planoOptions = ['todos' => 'Todos', 'sem' => 'Sem plano'];
        foreach (PlanoConta::query()->where('ativo', true)->where('dc', 'C')->orderBy('codigo')->get(['id', 'codigo', 'descricao']) as $plano) {
            $planoOptions[(string) $plano->id] = trim((string) $plano->codigo).' — '.(string) $plano->descricao;
        }

        return view('reports.contas-receber-filtros', [
            'reportUrl' => route('erp.reports.contas-receber'),
            'filtersUrl' => route('erp.reports.contas-receber.filtros'),
            'clienteLookupUrl' => route('erp.reports.contas-receber.clientes-lookup'),
            'closeUrl' => url('/admin'),
            'empresaLabel' => $empresaLabel,
            'empresaOptions' => ReportEmpresaScope::filterOptions(),
            'situacaoOptions' => ContaReceberRelatorio::situacaoLabels(),
            'formaOptions' => ContaReceberRelatorio::formaFiltroLabels(),
            'agruparOptions' => ContaReceberRelatorio::agruparLabels(),
            'vendedorOptions' => $vendedorOptions,
            'planoOptions' => $planoOptions,
            'columnOptions' => ContaReceberRelatorio::columnDefinitions(),
            'selectedCols' => $cols,
            'values' => [
                'empresa' => $query->empresa,
                'situacao' => $query->situacao,
                'forma' => $query->forma,
                'cliente_q' => $query->clienteQ !== ''
                    ? $query->clienteQ
                    : ($query->clienteId !== '' ? $query->clienteId : ''),
                'vendedor' => $query->vendedor,
                'plano_conta' => $query->planoConta,
                'emissao_de' => $query->emissaoDe,
                'emissao_ate' => $query->emissaoAte,
                'venc_de' => $query->vencimentoDe,
                'venc_ate' => $query->vencimentoAte,
                'receb_de' => $query->recebimentoDe,
                'receb_ate' => $query->recebimentoAte,
                'q' => $query->pesquisa,
                'agrupar' => $query->agrupar,
            ],
            'erro' => (string) $request->query('erro', ''),
        ]);
    }
}

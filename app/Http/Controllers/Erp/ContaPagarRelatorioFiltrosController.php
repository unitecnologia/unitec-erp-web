<?php

namespace App\Http\Controllers\Erp;

use App\Http\Controllers\Controller;
use App\Models\PlanoConta;
use App\Support\Erp\ErpAccess;
use App\Support\Erp\ErpContext;
use App\Support\Erp\Financeiro\ContaPagarCompetencia;
use App\Support\Erp\Queries\ContaPagarRelatorioQuery;
use App\Support\Erp\Reports\ContaPagarRelatorio;
use App\Support\Erp\Reports\ReportEmpresaScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

/**
 * Tela exclusiva de filtros do Relatório de Contas a Pagar.
 * Não consulta títulos até o usuário confirmar em Gerar Relatório.
 */
class ContaPagarRelatorioFiltrosController extends Controller
{
    public function __invoke(Request $request): View
    {
        abort_unless(ErpAccess::currentCan('contas_pagar.print'), 403);

        $query = ContaPagarRelatorioQuery::fromRequest($request);
        $empresa = ErpContext::currentEmpresa();
        $empresaLabel = $empresa
            ? trim((string) ($empresa->fantasia ?: $empresa->nome ?: $empresa->razao_social ?: ('#'.$empresa->id)))
            : '—';

        $requestedCols = $request->query('cols');
        $cols = ContaPagarRelatorio::resolveColumns(is_array($requestedCols) ? $requestedCols : null);

        $planoOptions = ['todos' => 'Todos', 'sem' => 'Sem plano'];
        if (Schema::hasTable('planos_contas')) {
            foreach (PlanoConta::query()->where('ativo', true)->orderBy('codigo')->get(['id', 'codigo', 'descricao']) as $plano) {
                $planoOptions[(string) $plano->id] = trim((string) $plano->codigo).' — '.(string) $plano->descricao;
            }
        }

        return view('reports.contas-pagar-filtros', [
            'reportUrl' => route('erp.reports.contas-pagar'),
            'filtersUrl' => route('erp.reports.contas-pagar.filtros'),
            'fornecedorLookupUrl' => route('erp.reports.contas-pagar.fornecedores-lookup'),
            'closeUrl' => url('/admin'),
            'empresaLabel' => $empresaLabel,
            'empresaOptions' => ReportEmpresaScope::filterOptions(),
            'situacaoOptions' => ContaPagarRelatorio::situacaoLabels(),
            'agruparOptions' => ContaPagarRelatorio::agruparLabels(),
            'planoOptions' => $planoOptions,
            'columnOptions' => ContaPagarRelatorio::columnDefinitions(),
            'selectedCols' => $cols,
            'values' => [
                'empresa' => $query->empresa,
                'situacao' => $query->situacao,
                'fornecedor_q' => $query->fornecedorQ !== ''
                    ? $query->fornecedorQ
                    : ($query->fornecedorId !== '' ? $query->fornecedorId : ''),
                'plano_conta' => $query->planoConta,
                'competencia' => $query->competencia !== ''
                    ? ContaPagarCompetencia::formatMesAno($query->competencia)
                    : '',
                'inclusao_de' => $query->inclusaoDe,
                'inclusao_ate' => $query->inclusaoAte,
                'emissao_de' => $query->emissaoDe,
                'emissao_ate' => $query->emissaoAte,
                'venc_de' => $query->vencimentoDe,
                'venc_ate' => $query->vencimentoAte,
                'pag_de' => $query->pagamentoDe,
                'pag_ate' => $query->pagamentoAte,
                'q' => $query->pesquisa,
                'agrupar' => $query->agrupar,
            ],
            'erro' => (string) $request->query('erro', ''),
        ]);
    }
}

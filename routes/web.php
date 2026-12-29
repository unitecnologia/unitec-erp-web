<?php

use App\Http\Controllers\Erp\AjusteEstoqueListagemReportController;
use App\Http\Controllers\Erp\EstoqueTransferenciaReportController;
use App\Http\Controllers\Erp\BoletoPdfReportController;
use App\Http\Controllers\Erp\AtualizacaoProgressController;
use App\Http\Controllers\Erp\TiktokMidiaUploadController;
use App\Http\Controllers\Erp\TiktokMidiaVisualizarController;
use App\Http\Controllers\Erp\ComissaoVendedoresReportController;
use App\Http\Controllers\Erp\CompraDanfeReportController;
use App\Http\Controllers\Erp\NotaFornecedorDanfeReportController;
use App\Http\Controllers\Erp\NfeCartaCorrecaoReportController;
use App\Http\Controllers\Erp\NfseEspelhoReportController;
use App\Http\Controllers\Erp\NfseImpressaoReportController;
use App\Http\Controllers\Erp\NfeDanfeReportController;
use App\Http\Controllers\Erp\NfeEspelhoReportController;
use App\Http\Controllers\Erp\NfeEtiquetaVolumeReportController;
use App\Http\Controllers\Erp\NfeListagemReportController;
use App\Http\Controllers\Erp\CargaRomaneioReportController;
use App\Http\Controllers\Erp\ExpedicaoRetiradaReportController;
use App\Http\Controllers\Erp\ExpedicaoSeparacaoReportController;
use App\Http\Controllers\Erp\ErpWarmUrlsController;
use App\Http\Controllers\Erp\ErpBrowserResetController;
use App\Http\Controllers\Erp\DeviceServiceEnsureController;
use App\Http\Controllers\Erp\MonitorClienteLookupController;
use App\Http\Controllers\Erp\MonitorPedidosReportController;
use App\Http\Controllers\Erp\OrcamentoReportController;
use App\Http\Controllers\Erp\OrdemServicoReportController;
use App\Http\Controllers\Erp\FvClienteLookupController;
use App\Http\Controllers\Erp\LucratividadePorVendaFiltrosController;
use App\Http\Controllers\Erp\VendasGeralCidadeLookupController;
use App\Http\Controllers\Erp\VendasGeralClienteLookupController;
use App\Http\Controllers\Erp\FvProdutoLookupController;
use App\Http\Controllers\Erp\OsClienteLookupController;
use App\Http\Controllers\Erp\OsProdutoLookupController;
use App\Http\Controllers\Erp\OsVeiculoHistoricoReportController;
use App\Http\Controllers\Erp\NfceCancelamentoProtocoloEscPosPrintController;
use App\Http\Controllers\Erp\NfceCancelamentoProtocoloReportController;
use App\Http\Controllers\Erp\NfceCupomReportController;
use App\Http\Controllers\Erp\NfceEscPosPrintController;
use App\Http\Controllers\Erp\NfceRelatorioReportController;
use App\Http\Controllers\Erp\QzTraySignController;
use App\Http\Controllers\Erp\PdvCupomReportController;
use App\Http\Controllers\Erp\PdvEscPosPrintController;
use App\Http\Controllers\Erp\PdvCaixaResumoEscPosPrintController;
use App\Http\Controllers\Erp\PdvMovimentoCaixaEscPosPrintController;
use App\Http\Controllers\Erp\PdvMovimentoCaixaReportController;
use App\Http\Controllers\Erp\PdvMesaCupomController;
use App\Http\Controllers\Erp\PdvMesasPulsoController;
use App\Http\Controllers\Erp\PersonListagemReportController;
use App\Http\Controllers\Erp\ProductEstoqueReportController;
use App\Http\Controllers\Erp\RhAnexoDownloadController;
use App\Http\Controllers\Erp\RhDocumentosListagemReportController;
use App\Http\Controllers\Erp\RhEpiComprovanteReportController;
use App\Http\Controllers\Erp\RhEpisListagemReportController;
use App\Http\Controllers\Erp\RhUniformeComprovanteReportController;
use App\Http\Controllers\Erp\RhUniformesListagemReportController;
use App\Http\Controllers\Erp\RhExamesListagemReportController;
use App\Http\Controllers\Erp\RhFeriasListagemReportController;
use App\Http\Controllers\Erp\RhHoleritesListagemReportController;
use App\Http\Controllers\Erp\RhBeneficiosListagemReportController;
use App\Http\Controllers\Erp\RhOcorrenciaRegistroReportController;
use App\Http\Controllers\Erp\RhOcorrenciasListagemReportController;
use App\Http\Controllers\Erp\RhEscalasListagemReportController;
use App\Http\Controllers\Erp\RhEscalaMensalReportController;
use App\Http\Controllers\Erp\RhTreinamentosListagemReportController;
use App\Http\Controllers\Erp\ContaReceberCartoesReportController;
use App\Http\Controllers\Erp\ContaPagarRelatorioController;
use App\Http\Controllers\Erp\ContaPagarRelatorioFiltrosController;
use App\Http\Controllers\Erp\ContaPagarFornecedorLookupController;
use App\Http\Controllers\Erp\ContaPagarRelatorioFornecedorLookupController;
use App\Http\Controllers\Erp\ContaReceberClienteLookupController;
use App\Http\Controllers\Erp\ContaReceberRelatorioClienteLookupController;
use App\Http\Controllers\Erp\ContaReceberRelatorioController;
use App\Http\Controllers\Erp\ContaReceberRelatorioFiltrosController;
use App\Http\Controllers\Erp\ReciboEscPosPrintController;
use App\Http\Controllers\Erp\ReciboReportController;
use App\Http\Controllers\Erp\TabularReportController;
use App\Http\Controllers\Erp\VendasGeralFiltrosController;
use App\Http\Controllers\Erp\VendaListagemReportController;
use App\Http\Controllers\Erp\PublicStorageFileController;
use App\Http\Controllers\OAuth\MeliHubOAuthController;
use App\Http\Controllers\OAuth\TiktokOAuthController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// Pós-instalação / reinstalação: limpa cookie+storage do navegador e vai ao login.
Route::middleware('web')->get('/admin/sessao-limpa', ErpBrowserResetController::class)
    ->name('erp.browser.reset');

// Hub Mercado Livre (público) — OAuth central Unitec para clientes sem domínio.
Route::middleware('web')->group(function (): void {
    Route::get('/meli/hub/connect', [MeliHubOAuthController::class, 'connect'])
        ->name('meli.hub.connect');
    Route::get('/meli/hub/oauth/callback', [MeliHubOAuthController::class, 'callback'])
        ->name('meli.hub.oauth.callback');
});

// TikTok Shop: Redirect URL do app do cliente (Partner Center) → {URL do ERP}/integracoes/tiktok/callback.
// Sem login: o `state` (aleatório, uso único, 30 min) criado ao clicar em Conectar é a prova de posse.
Route::middleware(['web', 'throttle:30,1'])->get('/integracoes/tiktok/callback', [TiktokOAuthController::class, 'callback'])
    ->name('tiktok.oauth.callback');

// Pulso do painel de Mesas do PDV: sem sessão (credencial HMAC) para não regravar o cupom em paralelo.
Route::match(['get', 'post'], '/admin/erp/pdv-mesas/pulso', PdvMesasPulsoController::class)
    ->withoutMiddleware([
        \Illuminate\Session\Middleware\StartSession::class,
        \Illuminate\View\Middleware\ShareErrorsFromSession::class,
        \Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class,
    ])
    ->name('erp.pdv.mesas.pulso');

Route::middleware(['web', 'auth'])->group(function (): void {
    // TikTok Shop: fotos/vídeo extras do computador, em blocos, só como arquivo temporário (publicação de produtos).
    Route::post('/admin/erp/tiktok/midia', TiktokMidiaUploadController::class)
        ->middleware('throttle:600,1')
        ->name('erp.tiktok.midia');
    // Visualização (miniatura ou arquivo completo sob demanda) e capa do vídeo.
    Route::get('/admin/erp/tiktok/midia/ver', [TiktokMidiaVisualizarController::class, 'ver'])
        ->middleware('throttle:300,1')
        ->name('erp.tiktok.midia.ver');
    Route::post('/admin/erp/tiktok/midia/capa', [TiktokMidiaVisualizarController::class, 'capa'])
        ->middleware('throttle:60,1')
        ->name('erp.tiktok.midia.capa');
    Route::get('/admin/erp/atualizacao-progress', AtualizacaoProgressController::class)
        ->name('erp.atualizacao.progress');
    Route::get('/admin/erp/warm-urls', ErpWarmUrlsController::class)
        ->name('erp.warm.urls');
    Route::get('/admin/erp/os/produtos-lookup', OsProdutoLookupController::class)
        ->middleware('erp.permission:ordens_servico.access')
        ->name('erp.os.produtos-lookup');
    Route::get('/admin/erp/ordens-servico/clientes-lookup', OsClienteLookupController::class)
        ->middleware('erp.permission:ordens_servico.access')
        ->name('erp.os.clientes-lookup');
    Route::get('/admin/erp/contas-receber/clientes-lookup', ContaReceberClienteLookupController::class)
        ->middleware('erp.permission:contas_receber.access')
        ->name('erp.contas-receber.clientes-lookup');
    Route::get('/admin/erp/contas-pagar/fornecedores-lookup', ContaPagarFornecedorLookupController::class)
        ->middleware('erp.permission:contas_pagar.access')
        ->name('erp.contas-pagar.fornecedores-lookup');
    Route::get('/admin/erp/forca-vendas/produtos-lookup', FvProdutoLookupController::class)
        ->name('erp.fv.produtos-lookup');
    Route::get('/admin/erp/forca-vendas/clientes-lookup', FvClienteLookupController::class)
        ->name('erp.fv.clientes-lookup');
    Route::get('/admin/erp/monitor-vendas/clientes-lookup', MonitorClienteLookupController::class)
        ->name('erp.monitor.clientes-lookup');
    Route::post('/admin/erp/device-service/ensure', DeviceServiceEnsureController::class)
        ->name('erp.device-service.ensure');
    Route::get('/admin/erp/files/{path}', PublicStorageFileController::class)
        ->where('path', '.*')
        ->name('erp.storage.file');
    Route::get('/admin/relatorio-vendas-geral', VendasGeralFiltrosController::class)
        ->middleware('erp.permission:vendas.print')
        ->name('erp.reports.vendas-geral.filtros');
    Route::get('/admin/relatorio-lucratividade-por-venda', LucratividadePorVendaFiltrosController::class)
        ->middleware('erp.permission:vendas.print')
        ->name('erp.reports.lucratividade-por-venda.filtros');
    Route::get('/admin/relatorio-vendas-geral/clientes-lookup', VendasGeralClienteLookupController::class)
        ->middleware('erp.permission:vendas.print')
        ->name('erp.reports.vendas-geral.clientes-lookup');
    Route::get('/admin/relatorio-vendas-geral/cidades-lookup', VendasGeralCidadeLookupController::class)
        ->middleware('erp.permission:vendas.print')
        ->name('erp.reports.vendas-geral.cidades-lookup');
    Route::get('/admin/reports/produtos-estoque', ProductEstoqueReportController::class)
        ->middleware('erp.permission:produtos.print')
        ->name('erp.reports.produtos-estoque');
    Route::get('/admin/reports/pessoas-listagem', PersonListagemReportController::class)
        ->middleware('erp.permission:pessoas.print')
        ->name('erp.reports.pessoas-listagem');
    Route::get('/admin/reports/rh-documentos-listagem', RhDocumentosListagemReportController::class)
        ->middleware('erp.permission:rh.documentos.print')
        ->name('erp.reports.rh-documentos-listagem');
    Route::get('/admin/reports/rh-epis-listagem', RhEpisListagemReportController::class)
        ->middleware('erp.permission:rh.epis.print')
        ->name('erp.reports.rh-epis-listagem');
    Route::get('/admin/reports/rh-epi-comprovante/{entrega}', RhEpiComprovanteReportController::class)
        ->middleware('erp.permission:rh.epis.print')
        ->whereNumber('entrega')
        ->name('erp.reports.rh-epi-comprovante');
    Route::get('/admin/reports/rh-uniformes-listagem', RhUniformesListagemReportController::class)
        ->middleware('erp.permission:rh.uniformes.print')
        ->name('erp.reports.rh-uniformes-listagem');
    Route::get('/admin/reports/rh-uniforme-comprovante/{entrega}', RhUniformeComprovanteReportController::class)
        ->middleware('erp.permission:rh.uniformes.print')
        ->whereNumber('entrega')
        ->name('erp.reports.rh-uniforme-comprovante');
    Route::get('/admin/reports/rh-exames-listagem', RhExamesListagemReportController::class)
        ->middleware('erp.permission:rh.exames.print')
        ->name('erp.reports.rh-exames-listagem');
    Route::get('/admin/reports/rh-ferias-listagem', RhFeriasListagemReportController::class)
        ->middleware('erp.permission:rh.ferias.print')
        ->name('erp.reports.rh-ferias-listagem');
    Route::get('/admin/reports/rh-holerites-listagem', RhHoleritesListagemReportController::class)
        ->middleware('erp.permission:rh.holerites.print')
        ->name('erp.reports.rh-holerites-listagem');
    Route::get('/admin/reports/rh-beneficios-listagem', RhBeneficiosListagemReportController::class)
        ->middleware('erp.permission:rh.beneficios.print')
        ->name('erp.reports.rh-beneficios-listagem');
    Route::get('/admin/reports/rh-ocorrencias-listagem', RhOcorrenciasListagemReportController::class)
        ->middleware('erp.permission:rh.ocorrencias.print')
        ->name('erp.reports.rh-ocorrencias-listagem');
    Route::get('/admin/reports/rh-ocorrencia-registro/{ocorrencia}', RhOcorrenciaRegistroReportController::class)
        ->middleware('erp.permission:rh.ocorrencias.print')
        ->whereNumber('ocorrencia')
        ->name('erp.reports.rh-ocorrencia-registro');
    Route::get('/admin/reports/rh-treinamentos-listagem', RhTreinamentosListagemReportController::class)
        ->middleware('erp.permission:rh.treinamentos.print')
        ->name('erp.reports.rh-treinamentos-listagem');
    Route::get('/admin/reports/rh-escalas-listagem', RhEscalasListagemReportController::class)
        ->middleware('erp.permission:rh.escalas.print')
        ->name('erp.reports.rh-escalas-listagem');
    Route::get('/admin/reports/rh-escala-mensal', RhEscalaMensalReportController::class)
        ->middleware('erp.permission:rh.escalas.print')
        ->name('erp.reports.rh-escala-mensal');
    Route::get('/admin/erp/rh/anexos/{anexo}/download', RhAnexoDownloadController::class)
        ->whereNumber('anexo')
        ->name('erp.rh.anexo.download');
    Route::get('/admin/reports/vendas-listagem', VendaListagemReportController::class)
        ->middleware('erp.permission:vendas.print')
        ->name('erp.reports.vendas-listagem');
    Route::get('/admin/reports/contas-receber-cartoes', ContaReceberCartoesReportController::class)
        ->middleware('erp.permission:contas_receber.print')
        ->name('erp.reports.contas-receber-cartoes');
    Route::get('/admin/relatorio-contas-receber', ContaReceberRelatorioFiltrosController::class)
        ->middleware('erp.permission:contas_receber.print')
        ->name('erp.reports.contas-receber.filtros');
    Route::get('/admin/relatorio-contas-receber/clientes-lookup', ContaReceberRelatorioClienteLookupController::class)
        ->middleware('erp.permission:contas_receber.print')
        ->name('erp.reports.contas-receber.clientes-lookup');
    Route::get('/admin/reports/contas-receber', ContaReceberRelatorioController::class)
        ->middleware('erp.permission:contas_receber.print')
        ->name('erp.reports.contas-receber');
    Route::get('/admin/relatorio-contas-pagar', ContaPagarRelatorioFiltrosController::class)
        ->middleware('erp.permission:contas_pagar.print')
        ->name('erp.reports.contas-pagar.filtros');
    Route::get('/admin/relatorio-contas-pagar/fornecedores-lookup', ContaPagarRelatorioFornecedorLookupController::class)
        ->middleware('erp.permission:contas_pagar.print')
        ->name('erp.reports.contas-pagar.fornecedores-lookup');
    Route::get('/admin/reports/contas-pagar', ContaPagarRelatorioController::class)
        ->middleware('erp.permission:contas_pagar.print')
        ->name('erp.reports.contas-pagar');
    Route::get('/admin/reports/recibo/{recibo}', ReciboReportController::class)
        ->middleware('erp.permission:recibos.print')
        ->name('erp.reports.recibo');
    Route::get('/admin/reports/boleto/{boleto}/pdf', BoletoPdfReportController::class)
        ->middleware('erp.permission:contas_receber.access')
        ->name('erp.reports.boleto-pdf');
    Route::get('/admin/print/recibo-escpos/{recibo}', ReciboEscPosPrintController::class)
        ->middleware('erp.permission:recibos.print')
        ->name('erp.print.recibo-escpos');
    Route::get('/admin/reports/ajustes-estoque-listagem', AjusteEstoqueListagemReportController::class)
        ->middleware('erp.permission:ajuste_estoque.access')
        ->name('erp.reports.ajustes-estoque-listagem');
    Route::get('/admin/reports/estoque-transferencia', EstoqueTransferenciaReportController::class)
        ->name('erp.reports.estoque-transferencia');
    Route::get('/admin/reports/comissao-vendedores', ComissaoVendedoresReportController::class)
        ->middleware('erp.permission:vendas.print')
        ->name('erp.reports.comissao-vendedores');
    Route::get('/admin/reports/r/{slug}/chart', [TabularReportController::class, 'chart'])
        ->where('slug', '[a-z0-9\-]+')
        ->name('erp.reports.tabular.chart');
    Route::get('/admin/reports/r/{slug}/details', [TabularReportController::class, 'details'])
        ->where('slug', '[a-z0-9\-]+')
        ->name('erp.reports.tabular.details');
    Route::get('/admin/reports/r/{slug}', TabularReportController::class)
        ->where('slug', '[a-z0-9\-]+')
        ->name('erp.reports.tabular');
    Route::get('/admin/reports/pdv-cupom/{venda}', PdvCupomReportController::class)
        ->middleware('erp.permission:vendas.reprint_cupom')
        ->name('erp.reports.pdv-cupom');
    Route::get('/admin/reports/pdv-resumo-caixa/{sessao}', \App\Http\Controllers\Erp\PdvCaixaResumoReportController::class)
        ->name('erp.reports.pdv-resumo-caixa');
    Route::get('/admin/reports/caixa-livro-fechamento/{movimento}', \App\Http\Controllers\Erp\CaixaLivroFechamentoReportController::class)
        ->middleware('erp.permission:caixa.print')
        ->name('erp.reports.caixa-livro-fechamento');
    Route::get('/admin/print/pdv-resumo-caixa-escpos/{sessao}', PdvCaixaResumoEscPosPrintController::class)
        ->name('erp.print.pdv-resumo-caixa-escpos');
    Route::get('/admin/reports/pdv-movimento-caixa/{movimento}', PdvMovimentoCaixaReportController::class)
        ->name('erp.reports.pdv-movimento-caixa');
    Route::get('/admin/print/pdv-movimento-escpos/{movimento}', PdvMovimentoCaixaEscPosPrintController::class)
        ->name('erp.print.pdv-movimento-escpos');
    Route::get('/admin/reports/pdv-carne-bobina', \App\Http\Controllers\Erp\PdvCarneBobinaReportController::class)
        ->middleware('erp.permission:vendas.reprint_cupom')
        ->name('erp.reports.pdv-carne-bobina');
    Route::get('/admin/reports/pdv-carne-a4', \App\Http\Controllers\Erp\PdvCarneA4ReportController::class)
        ->middleware('erp.permission:vendas.reprint_cupom')
        ->name('erp.reports.pdv-carne-a4');
    Route::get('/admin/print/pdv-escpos/{venda}', PdvEscPosPrintController::class)
        ->middleware('erp.permission:vendas.reprint_cupom')
        ->name('erp.print.pdv-escpos');
    Route::get('/admin/reports/pdv-mesa/{mesa}/{tipo}', [PdvMesaCupomController::class, 'report'])
        ->where('tipo', 'pedido|item|parcial')
        ->name('erp.reports.pdv-mesa');
    Route::get('/admin/print/pdv-mesa-escpos/{mesa}/{tipo}', [PdvMesaCupomController::class, 'escpos'])
        ->where('tipo', 'pedido|item|parcial')
        ->name('erp.print.pdv-mesa-escpos');
    Route::get('/admin/reports/nfce-relatorio', NfceRelatorioReportController::class)
        ->middleware('erp.permission:nfce.access')
        ->name('erp.reports.nfce-relatorio');
    Route::get('/admin/reports/nfce-cupom/{venda}', NfceCupomReportController::class)
        ->middleware('erp.permission:vendas.reprint_cupom')
        ->name('erp.reports.nfce-cupom');
    Route::get('/admin/reports/nfce-danfe-a4/{venda}', \App\Http\Controllers\Erp\NfceDanfeA4ReportController::class)
        ->middleware('erp.permission:vendas.reprint_cupom')
        ->name('erp.reports.nfce-danfe-a4');
    Route::get('/admin/print/nfce-escpos/{venda}', NfceEscPosPrintController::class)
        ->middleware('erp.permission:vendas.reprint_cupom')
        ->name('erp.print.nfce-escpos');
    Route::get('/admin/print/qz/certificate', [QzTraySignController::class, 'certificate'])
        ->name('erp.print.qz.certificate');
    Route::get('/admin/print/qz/sign', [QzTraySignController::class, 'sign'])
        ->name('erp.print.qz.sign');
    Route::get('/admin/reports/nfce-cancelamento-protocolo/{venda}', NfceCancelamentoProtocoloReportController::class)
        ->middleware('erp.permission:vendas.reprint_cupom')
        ->name('erp.reports.nfce-cancelamento-protocolo');
    Route::get('/admin/print/nfce-cancelamento-escpos/{venda}', NfceCancelamentoProtocoloEscPosPrintController::class)
        ->middleware('erp.permission:vendas.reprint_cupom')
        ->name('erp.print.nfce-cancelamento-escpos');
    Route::get('/admin/reports/compra-danfe/{compra}', CompraDanfeReportController::class)
        ->name('erp.reports.compra-danfe');
    Route::get('/admin/reports/nota-fornecedor-danfe/{nota}', NotaFornecedorDanfeReportController::class)
        ->middleware('erp.permission:compras.access')
        ->name('erp.reports.nota-fornecedor-danfe');
    Route::get('/admin/reports/nfe-danfe/{nfe}', NfeDanfeReportController::class)
        ->name('erp.reports.nfe-danfe');
    Route::get('/admin/reports/nfse-impressao/{nfse}', NfseImpressaoReportController::class)
        ->middleware('erp.permission:nfse.access')
        ->name('erp.reports.nfse-impressao');
    Route::get('/admin/reports/nfse-espelho/{nfse}', NfseEspelhoReportController::class)
        ->middleware('erp.permission:nfse.access')
        ->name('erp.reports.nfse-espelho');
    Route::get('/admin/reports/nfe-espelho/{nfe}', NfeEspelhoReportController::class)
        ->name('erp.reports.nfe-espelho');
    Route::get('/admin/reports/nfe-etiqueta-volume/{nfe}', NfeEtiquetaVolumeReportController::class)
        ->name('erp.reports.nfe-etiqueta-volume');
    Route::get('/admin/reports/nfe-listagem', NfeListagemReportController::class)
        ->middleware('erp.permission:nfe.access')
        ->name('erp.reports.nfe-listagem');
    Route::get('/admin/reports/nfe-carta-correcao/{carta}', NfeCartaCorrecaoReportController::class)
        ->name('erp.reports.nfe-carta-correcao');
    Route::get('/admin/reports/orcamento/{orcamento}', OrcamentoReportController::class)
        ->name('erp.reports.orcamento');
    Route::get('/admin/reports/monitor-pedidos', MonitorPedidosReportController::class)
        ->name('erp.reports.monitor-pedidos');
    Route::get('/admin/reports/ordem-servico/{ordem}', OrdemServicoReportController::class)
        ->middleware('erp.permission:ordens_servico.print')
        ->name('erp.reports.ordem-servico');
    Route::get('/admin/reports/os-veiculo-historico/{veiculo}', OsVeiculoHistoricoReportController::class)
        ->middleware('erp.permission:ordens_servico.access')
        ->name('erp.reports.os-veiculo-historico');
    Route::get('/admin/reports/expedicao-separacao', ExpedicaoSeparacaoReportController::class)
        ->middleware('erp.permission:logistica.print')
        ->name('erp.reports.expedicao-separacao');
    Route::get('/admin/reports/expedicao-retirada/{entrega}', ExpedicaoRetiradaReportController::class)
        ->middleware('erp.permission:logistica.print')
        ->name('erp.reports.expedicao-retirada');
    Route::get('/admin/expedicao/tiktok/etiqueta/{token}', \App\Http\Controllers\Erp\ExpedicaoTiktokEtiquetaController::class)
        ->middleware('erp.permission:logistica.print')
        ->name('erp.expedicao.tiktok-etiqueta');
    Route::get('/admin/reports/carga-romaneio/{carga}', CargaRomaneioReportController::class)
        ->middleware('erp.permission:cargas.print')
        ->name('erp.reports.carga-romaneio');
});

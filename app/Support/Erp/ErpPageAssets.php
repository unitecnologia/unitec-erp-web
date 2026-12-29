<?php

namespace App\Support\Erp;

class ErpPageAssets
{
    /** @var array<string, list<string>> */
    private const LIST_MODULE_STYLES = [
        'products' => ['css/erp-produtos.css'],
        'people' => ['css/erp-pessoas.css'],
        'empresas' => ['css/erp-empresas.css'],
        'vendedores' => ['css/erp-vendedores.css', 'css/erp-form-ui.css'],
        'entregadores' => ['css/erp-entregadores.css'],
        'contadores' => ['css/erp-contadores.css', 'css/erp-form-ui.css'],
        'terminais' => ['css/erp-terminais.css'],
        'aniversariantes' => ['css/erp-aniversariantes.css'],
        'compras' => ['css/erp-form-ui.css', 'css/erp-produtos-form.css', 'css/erp-notas-fornecedores.css', 'css/erp-compras.css'],
        'analise-compras' => ['css/erp-os-form.css', 'css/erp-analise-compras.css'],
        'relatorio-vendas-geral' => ['css/erp-os-form.css', 'css/erp-relatorio-vendas-geral.css'],
        'notas-fornecedores' => ['css/erp-nfe.css', 'css/erp-notas-fornecedores.css'],
        'vendas' => ['css/erp-vendas.css'],
        'log-operacoes' => ['css/erp-operacao-logs.css'],
        'orcamentos' => ['css/erp-orcamentos.css', 'css/erp-form-ui.css', 'css/erp-nfe.css', 'css/erp-pdv.css', 'css/erp-forca-vendas.css', 'css/erp-fv-tela-venda.css', 'css/erp-orcamentos-form.css', 'css/erp-equipamento-modal.css'],
        'ordens-servico' => [
            'css/erp-orcamentos.css',
            'css/erp-form-ui.css',
            'css/erp-ordens-servico.css',
            'css/erp-nfe.css',
            'css/erp-pdv.css',
            'css/erp-sefaz-progress.css',
        ],
        'devolucoes-venda' => ['css/erp-orcamentos.css', 'css/erp-form-ui.css'],
        'devolucoes-compra' => ['css/erp-orcamentos.css', 'css/erp-form-ui.css', 'css/erp-devolucoes-compra.css'],
        'caixa' => ['css/erp-caixa.css'],
        'conciliacao-bancaria' => ['css/erp-rh-list.css', 'css/erp-conciliacao-bancaria.css', 'css/erp-form-ui.css'],
        'dre-gerencial' => ['css/erp-rh-list.css', 'css/erp-conciliacao-bancaria.css', 'css/erp-form-ui.css', 'css/erp-dre-gerencial.css'],
        'faturamento-mensal' => ['css/erp-rh-list.css', 'css/erp-conciliacao-bancaria.css', 'css/erp-form-ui.css', 'css/erp-faturamento-mensal.css'],
        'tef-liquidacao-destinos' => ['css/erp-rh-list.css', 'css/erp-rh-documentos.css', 'css/erp-form-ui.css', 'css/erp-tef-liquidacao-destinos.css'],
        'tef-liquidacao-lotes' => ['css/erp-rh-list.css', 'css/erp-rh-documentos.css', 'css/erp-form-ui.css', 'css/erp-tef-liquidacao-lotes.css'],
        /* erp-pdv.css: Canhoto POS / parcelas / consulta taxas (mesmo padrão OS e Tela de Venda). */
        'contas-receber' => ['css/erp-receber.css', 'css/erp-form-ui.css', 'css/erp-pdv.css', 'css/erp-btn-cadastrar-cliente.css'],
        'contas-pagar' => ['css/erp-pagar.css'],
        'comissoes' => ['css/erp-comissoes.css'],
        'formas-pagamento' => ['css/erp-estoque-menus.css'],
        'promocoes' => ['css/erp-estoque-menus.css', 'css/erp-promocoes.css'],
        'lojas-virtuais' => ['css/erp-estoque-menus.css', 'css/erp-promocoes.css', 'css/erp-lojas-virtuais.css'],
        'contas-caixa' => ['css/erp-estoque-menus.css', 'css/erp-contas-caixa.css'],
        'recibos' => ['css/erp-estoque-menus.css', 'css/erp-form-ui.css', 'css/erp-recibos.css'],
        'planos-contas' => ['css/erp-estoque-menus.css'],
        'grupos' => ['css/erp-estoque-menus.css'],
        'marcas' => ['css/erp-estoque-menus.css'],
        'unidades' => ['css/erp-estoque-menus.css'],
        'ajustes-estoque' => ['css/erp-estoque-menus.css'],
        'ajusta-estoque-grupo' => ['css/erp-estoque-menus.css'],
        'ajusta-precos' => ['css/erp-estoque-menus.css', 'css/erp-ajusta-precos.css'],
        'impressao-etiquetas-novo' => ['css/erp-estoque-menus.css'],
        'zera-estoque-negativo' => ['css/erp-estoque-menus.css', 'css/erp-zera-estoque.css'],
        'sessoes-pdv-abandonadas' => ['css/erp-form-ui.css', 'css/erp-pdv-sessoes-abandonadas.css'],
        'fabricar-produto' => ['css/erp-list-ui.css', 'css/erp-form-ui.css', 'css/erp-fabricar-produto.css'],
        'estoque-transferencias' => ['css/erp-estoque-menus.css', 'css/erp-estoque-transf.css', 'css/erp-form-ui.css'],
        'outras-saidas-movimento' => ['css/erp-os-form.css', 'css/erp-mov-saidas.css'],
        'migra-dados-fb' => ['css/erp-estoque-menus.css'],
        'backup' => ['css/erp-backup.css'],
        'comandos-sistema' => ['css/erp-comandos-sistema.css'],
        'trocar-empresa' => ['css/erp-trocar-empresa.css'],
        'licenca-sistema' => ['css/erp-licenca-sistema.css'],
        'parcelas-portal' => ['css/erp-parcelas-portal.css'],
        'licenca-bloqueada' => ['css/erp-licenca-bloqueada.css'],
        'balanca' => ['css/erp-balanca.css', 'css/erp-form-ui.css'],
        'mesas' => ['css/erp-mesas-config.css', 'css/erp-form-ui.css'],
        'nfce' => ['css/erp-nfe.css', 'css/erp-form-ui.css', 'css/erp-nfce-regularizacao.css', 'css/erp-pdv.css', 'css/erp-sefaz-progress.css'],
        'nfe' => ['css/erp-nfe.css', 'css/erp-form-ui.css', 'css/erp-pdv.css', 'css/erp-transportadoras.css', 'css/erp-btn-cadastrar-cliente.css'],
        'nfse' => ['css/erp-nfe.css', 'css/erp-nfse.css', 'css/erp-form-ui.css', 'css/erp-equipamento-modal.css', 'css/erp-btn-cadastrar-cliente.css'],
        'cfops' => ['css/erp-estoque-menus.css', 'css/erp-cfop.css'],
        'operacoes-fiscais' => ['css/erp-os-form.css', 'css/erp-operacoes-fiscais.css'],
        'tabela-icms' => ['css/erp-tabela-icms.css'],
        'config-fiscais' => ['css/erp-config-fiscais.css'],
        'forca-vendas-pedidos' => ['css/erp-forca-vendas.css'],
        'forca-vendas-aparelhos' => ['css/erp-forca-vendas.css'],
        'vendas-internas-aparelhos' => ['css/erp-forca-vendas.css'],
        'forca-vendas-monitor' => ['css/erp-nfe.css', 'css/erp-pdv.css', 'css/erp-sefaz-progress.css', 'css/erp-forca-vendas.css', 'css/erp-orcamentos.css', 'css/erp-form-ui.css', 'css/erp-fv-monitor.css', 'css/erp-fv-monitor-envio.css'],
        'forca-vendas-tela-venda' => ['css/erp-nfe.css', 'css/erp-pdv.css', 'css/erp-forca-vendas.css', 'css/erp-fv-tela-venda.css', 'css/erp-form-ui.css', 'css/erp-btn-cadastrar-cliente.css'],
        'expedicao-controle' => ['css/erp-nfe.css', 'css/erp-expedicao.css'],
        'expedicao-bipagem' => ['css/erp-nfe.css', 'css/erp-expedicao.css'],
        'cargas-romaneio' => ['css/erp-nfe.css', 'css/erp-cargas.css', 'css/erp-form-ui.css'],
        'gestao-entregas' => ['css/erp-nfe.css', 'css/erp-form-ui.css', 'css/erp-gestao-entregas.css'],
        'transportadoras' => ['css/erp-transportadoras.css', 'css/erp-logistica-simple.css', 'css/erp-form-ui.css'],
        'veiculos' => ['css/erp-veiculos.css', 'css/erp-logistica-simple.css', 'css/erp-form-ui.css'],
        'os-veiculos' => ['css/erp-veiculos.css', 'css/erp-logistica-simple.css', 'css/erp-form-ui.css', 'css/erp-os-veiculos.css'],
        'tomadores-servico' => ['css/erp-logistica-simple.css', 'css/erp-form-ui.css'],
        'logistica-destinatarios' => ['css/erp-logistica-simple.css', 'css/erp-form-ui.css'],
        'logistica-remetentes' => ['css/erp-logistica-simple.css', 'css/erp-form-ui.css'],
        'rh-dashboard' => ['css/erp-home.css', 'css/erp-rh.css'],
        'rh-funcionarios' => ['css/erp-rh-list.css', 'css/erp-rh-form.css', 'css/erp-rh.css', 'css/erp-form-ui.css'],
        'rh-cargos' => ['css/erp-rh-list.css', 'css/erp-form-ui.css'],
        'rh-departamentos' => ['css/erp-rh-list.css', 'css/erp-form-ui.css'],
        'rh-documentos' => ['css/erp-rh-list.css', 'css/erp-rh-documentos.css', 'css/erp-form-ui.css'],
        'rh-epis' => ['css/erp-rh-list.css', 'css/erp-rh-epis.css', 'css/erp-form-ui.css'],
        'rh-uniformes' => ['css/erp-rh-list.css', 'css/erp-rh-uniformes.css', 'css/erp-form-ui.css'],
        'rh-exames' => ['css/erp-rh-list.css', 'css/erp-rh-exames.css', 'css/erp-form-ui.css'],
        'rh-ferias' => ['css/erp-rh-list.css', 'css/erp-rh-ferias.css', 'css/erp-form-ui.css'],
        'rh-holerites' => ['css/erp-rh-list.css', 'css/erp-rh-holerites.css', 'css/erp-form-ui.css'],
        'rh-beneficios' => ['css/erp-rh-list.css', 'css/erp-rh-beneficios.css', 'css/erp-form-ui.css'],
        'rh-ocorrencias' => ['css/erp-rh-list.css', 'css/erp-rh-ocorrencias.css', 'css/erp-form-ui.css'],
        'rh-treinamentos' => ['css/erp-rh-list.css', 'css/erp-rh-treinamentos.css', 'css/erp-form-ui.css'],
        'rh-escalas' => ['css/erp-rh-list.css', 'css/erp-rh-escalas.css', 'css/erp-form-ui.css'],
        'pdv' => ['css/erp-pdv.css', 'css/erp-btn-cadastrar-cliente.css'],
        'usuarios' => ['css/erp-acesso.css', 'css/erp-form-ui.css'],
        'permissoes' => ['css/erp-os-form.css', 'css/erp-acesso.css', 'css/erp-form-ui.css'],
    ];

    /** @var array<string, list<string>> */
    private const CARDEX_MODULE_STYLES = [
        'products' => ['css/erp-produtos-form.css', 'css/erp-produtos.css'],
    ];

    /** @var array<string, list<string>> */
    private const FORM_MODULE_STYLES = [
        'products' => ['css/erp-produtos-form.css', 'css/erp-cclass-trib-modal.css'],
        'people' => ['css/erp-pessoas-form.css'],
        'empresas' => ['css/erp-empresas-form.css', 'css/erp-cclass-trib-modal.css'],
        'terminais' => ['css/erp-terminais-form.css', 'css/erp-terminais.css'],
        'orcamentos' => ['css/erp-nfe.css', 'css/erp-pdv.css', 'css/erp-forca-vendas.css', 'css/erp-fv-tela-venda.css', 'css/erp-orcamentos-form.css', 'css/erp-equipamento-modal.css', 'css/erp-btn-cadastrar-cliente.css'],
        'ordens-servico' => ['css/erp-os-form.css', 'css/erp-form-ui.css', 'css/erp-nfe.css', 'css/erp-pdv.css', 'css/erp-fv-tela-venda.css', 'css/erp-orcamentos-form.css'],
        'devolucoes-venda' => ['css/erp-devolucao-venda-form.css'],
        'config-fiscais' => ['css/erp-config-fiscais.css'],
    ];

    /**
     * CSS base compartilhado (grade + listagem ou formulário).
     *
     * @return list<string>
     */
    public static function coreStylesheets(): array
    {
        if (! self::shouldLoadAuthenticatedAssets()) {
            return [];
        }

        $styles = match (self::routeKind()) {
            'form' => ['css/erp-form-ui.css'],
            'cardex' => ['css/erp-form-ui.css'],
            'pdv' => [],
            'list' => ['css/erp-grid.css', 'css/erp-list-ui.css'],
            'dashboard' => (
                ErpAccess::currentCan('dashboard.access')
                && EmpresaParametros::mostrarDashboardInicial()
            )
                ? ['css/erp-home.css', 'css/erp-form-ui.css']
                : [],
            default => [],
        };

        return $styles;
    }

    /**
     * CSS específico do módulo da rota atual (um arquivo na maioria das telas).
     *
     * @return list<string>
     */
    public static function moduleStylesheets(): array
    {
        if (! self::shouldLoadAuthenticatedAssets()) {
            return [];
        }

        $segment = self::resourceSegment();

        if ($segment === null) {
            return [];
        }

        return match (self::routeKind()) {
            'form' => self::FORM_MODULE_STYLES[$segment] ?? [],
            'cardex' => self::CARDEX_MODULE_STYLES[$segment] ?? [],
            'pdv' => self::LIST_MODULE_STYLES['pdv'],
            'list' => self::LIST_MODULE_STYLES[$segment] ?? [],
            default => [],
        };
    }

    public static function shouldLoadAuthenticatedAssets(): bool
    {
        if (! filament()->auth()->check()) {
            return false;
        }

        $path = request()->path();

        return $path === 'admin' || str_starts_with($path, 'admin/');
    }

    public static function resourceSegment(): ?string
    {
        $path = trim(request()->path(), '/');

        if (! str_starts_with($path, 'admin')) {
            return null;
        }

        $suffix = trim(substr($path, strlen('admin')), '/');

        if ($suffix === '') {
            return null;
        }

        return explode('/', $suffix)[0] ?: null;
    }

    public static function routeKind(): string
    {
        $path = request()->path();

        if ($path === 'admin/pdv' || str_starts_with($path, 'admin/pdv/')) {
            return 'pdv';
        }

        if ($path === 'admin') {
            return 'dashboard';
        }

        if (str_ends_with($path, '/create') || preg_match('#/edit$#', $path)) {
            return 'form';
        }

        if (preg_match('#/cardex$#', $path)) {
            return 'cardex';
        }

        $segment = self::resourceSegment();

        if ($segment === null) {
            return 'other';
        }

        $parts = explode('/', trim(substr($path, strlen('admin/')), '/'));

        if (count($parts) === 1) {
            if (in_array($segment, ['terminais', 'config-fiscais'], true)) {
                return 'form';
            }

            return 'list';
        }

        return 'other';
    }
}

<?php

namespace App\Support\ForcaVendas;

use App\Models\ContaReceber;
use App\Models\Empresa;
use App\Models\Estoque;
use App\Models\EstoqueReserva;
use App\Models\ForcaVendasClienteImport;
use App\Models\ForcaVendasOrder;
use App\Models\ForcaVendasVisitaSemVenda;
use App\Models\FormaPagamento;
use App\Models\Orcamento;
use App\Models\OrcamentoItem;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\Person;
use App\Models\PersonVisitaDia;
use App\Models\PixCobranca;
use App\Models\PriceTable;
use App\Models\Product;
use App\Models\ProductEstoqueSaldo;
use App\Models\ProductPriceTableItem;
use App\Models\Transportadora;
use App\Models\User;
use App\Models\Venda;
use App\Models\Vendedor;
use App\Support\Erp\EmpresaParametros;
use App\Support\Erp\ErpContext;
use App\Support\Erp\ErpTimezone;
use App\Support\Erp\EstoqueReservaService;
use App\Support\Erp\Financeiro\FaturamentoPendenciaFinanceiraGuard;
use App\Support\Erp\PersonCpfCnpjUnicidade;
use App\Support\Erp\PersonDocumentoDuplicadoException;
use App\Support\Erp\ProductAppCatalog;
use App\Support\Erp\ProductEstoqueSaldoService;
use App\Support\Erp\ProductTabelaPrecoService;
use App\Support\Pix\PixProviderManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ForcaVendasSyncService
{
    /**
     * Quantidade de dias de histÃ³rico de vendas trazidos no pull.
     */
    private const HISTORICO_DIAS = 120;

    /**
     * OrÃ§amentos do ERP enviados ao app (sobrevivem a reinstalaÃ§Ã£o).
     */
    private const ORCAMENTO_HISTORICO_DIAS = 30;

    /**
     * Monta o pacote de dados (pull) para o aplicativo.
     *
     * @return array<string, mixed>
     */
    public function buildPull(?Carbon $since, ?int $vendedorId = null, ?int $empresaId = null): array
    {
        $verTodosClientes = $this->vendedoresVeemTodosClientes($empresaId);
        $carteiraVendedorId = $this->carteiraVendedorId($vendedorId, $empresaId);

        return [
            'server_time' => now()->toIso8601String(),
            'since' => $since?->toIso8601String(),
            'meta' => [
                // Mesma regra do login: flag PIX da empresa do usuário autenticado.
                'pix_api_habilitada' => app(PixProviderManager::class)->apiHabilitadaParaEmpresa($empresaId),
                'empresa_id' => $empresaId,
                'ver_todos_clientes' => $verTodosClientes,
                'alterar_preco_unitario' => $this->alterarPrecoUnitarioPermitido($empresaId),
                // Parâmetro "Permitir Reabrir Pedido": o app atualiza o menu sem novo login.
                'permitir_reabrir_pedido' => EmpresaParametros::forcaVendasPermitirReabrirPedido($empresaId),
                'desconto_reais_item_modo' => $this->descontoReaisItemModo($empresaId),
                'imp_valor_liquido' => $this->impressaoPedidoValorLiquido($empresaId),
                'imp_sem_coluna_desconto' => $this->impressaoPedidoSemColunaDesconto($empresaId),
            ],
            'products' => $this->products($since, $vendedorId),
            'price_tables' => $this->priceTables($since),
            'price_table_items' => $this->priceTableItems($since),
            'customers' => $this->customers($since, $carteiraVendedorId),
            'visita_dias' => $this->visitaDias($carteiraVendedorId),
            'vendedores' => $this->vendedores($empresaId, $vendedorId),
            'formas_pagamento' => $this->formasPagamento(),
            'transportadoras' => $this->transportadoras(),
            'grupos' => $this->grupos(),
            'financeiro' => $this->financeiro($since, $carteiraVendedorId),
            'historico_vendas' => $this->historicoVendas($since, $vendedorId),
            'historico_orcamentos' => $this->historicoOrcamentos($since, $vendedorId),
            'pedidos_fv' => $this->pedidosFv($since, $vendedorId),
        ];
    }

    /**
     * Assinatura barata para ETag: contagens + maior updated_at de cada tabela.
     */
    public function pullSignature(?int $vendedorId = null, ?int $empresaId = null): string
    {
        $verTodosClientes = $this->vendedoresVeemTodosClientes($empresaId);
        $carteiraVendedorId = $this->carteiraVendedorId($vendedorId, $empresaId);

        // Histórico por vendedor + empresa (flag PIX não pode reutilizar cache de outra empresa).
        $parts = [
            'vendedor:'.($vendedorId ?? 0),
            'empresa:'.($empresaId ?? 0),
            'fv_todos_clientes:'.(int) $verTodosClientes,
        ];

        foreach ([
            'products' => Product::query(),
            'price_tables' => PriceTable::query(),
            'price_table_items' => ProductPriceTableItem::query(),
            'people' => $this->peopleSignatureQuery($carteiraVendedorId),
            'person_visita_dias' => $this->visitaDiasSignatureQuery($carteiraVendedorId),
            'vendedores' => $this->vendedoresCatalogoQuery($empresaId, $vendedorId),
            'formas_pagamento' => FormaPagamento::query()->where('disponivel_mobile', true),
            'transportadoras' => Schema::hasTable('transportadoras')
                ? Transportadora::query()->where('ativo', true)
                : null,
            'grupos' => \App\Support\Erp\GrupoAppCatalog::queryVisivel(),
            'contas_receber' => $this->financeiroSignatureQuery($carteiraVendedorId),
            'vendas' => Venda::query(),
            'orcamentos' => Orcamento::query(),
            'forca_vendas_orders' => ForcaVendasOrder::query(),
        ] as $label => $query) {
            if ($query === null) {
                $parts[] = "{$label}:0:";
                continue;
            }
            $table = $query->getModel()->getTable();
            $count = (clone $query)->count();
            $max = Schema::hasColumn($table, 'updated_at')
                ? (string) (clone $query)->max('updated_at')
                : '';
            $parts[] = "{$label}:{$count}:{$max}";
        }

        $reservaCount = EstoqueReserva::query()->where('status', EstoqueReserva::STATUS_ATIVA)->count();
        $reservaMax = (string) EstoqueReserva::query()->max('updated_at');
        $parts[] = "estoque_reservas:{$reservaCount}:{$reservaMax}";

        if (Schema::hasTable('product_estoque_saldos')) {
            $saldoCount = (int) DB::table('product_estoque_saldos')->count();
            $saldoMax = (string) DB::table('product_estoque_saldos')->max('updated_at');
            $parts[] = "product_estoque_saldos:{$saldoCount}:{$saldoMax}";
        }

        $estoqueVendedor = $vendedorId
            ? (int) (Vendedor::query()->whereKey($vendedorId)->value('estoque_id') ?? 0)
            : 0;
        $parts[] = "vendedor_estoque:{$estoqueVendedor}";

        $parts[] = 'pix_api:'.(int) app(PixProviderManager::class)->apiHabilitadaParaEmpresa($empresaId);
        // Parâmetros do meta: sem isso o ETag devolveria 304 e o app não saberia da mudança.
        $parts[] = 'alterar_preco_unitario:'.(int) $this->alterarPrecoUnitarioPermitido($empresaId);
        $parts[] = 'permitir_reabrir:'.(int) EmpresaParametros::forcaVendasPermitirReabrirPedido($empresaId);
        $parts[] = 'desc_reais_item:'.$this->descontoReaisItemModo($empresaId);
        $parts[] = 'imp_valor_liquido:'.(int) $this->impressaoPedidoValorLiquido($empresaId);
        $parts[] = 'imp_sem_coluna_desconto:'.(int) $this->impressaoPedidoSemColunaDesconto($empresaId);

        return sha1(implode('|', $parts));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function products(?Carbon $since, ?int $vendedorId = null): array
    {
        $estoqueId = null;
        if ($vendedorId) {
            $raw = Vendedor::query()->whereKey($vendedorId)->value('estoque_id');
            $estoqueId = $raw ? (int) $raw : null;
        }

        $saldosService = new ProductEstoqueSaldoService();
        $reservados = (new EstoqueReservaService())->totaisReservadosAtivos($estoqueId);

        $query = Product::query()->select([
            'id',
            'codigo',
            'codigo_barras',
            'descricao',
            'unidade',
            'marca',
            'grupo',
            'preco_venda',
            'preco_atacado',
            'preco_especial',
            'qtd_atacado',
            'estoque',
            'usa_tab_preco',
            'mostrar_no_app',
            'promo_preco_venda',
            'promo_data_inicio',
            'promo_data_fim',
            'foto_path',
            'ativo',
            'updated_at',
        ]);

        ProductAppCatalog::constrainParaSync($query, $since);

        if ($since !== null && Schema::hasColumn('products', 'updated_at')) {
            $idsReservaAlterada = EstoqueReserva::query()
                ->where('updated_at', '>', $since)
                ->distinct()
                ->pluck('product_id')
                ->all();

            $idsComReservaAtiva = array_keys($reservados);
            $idsExtras = array_values(array_unique(array_merge($idsReservaAlterada, $idsComReservaAtiva)));

            $query->where(function ($q) use ($since, $idsExtras): void {
                $q->where('updated_at', '>', $since);

                if ($idsExtras !== []) {
                    $q->orWhereIn('id', $idsExtras);
                }
            });
        }

        $products = $query->orderBy('id')->get();

        /** @var array<int, array<int, float>> $saldosPorProduto estoque_id => qty */
        $saldosPorProduto = [];
        $principalId = null;
        $usarSaldosDeposito = $estoqueId !== null && $saldosService->tabelaDisponivel();

        if ($usarSaldosDeposito && $products->isNotEmpty()) {
            $principalId = $this->estoquePrincipalIdParaPull($saldosService);

            $productIds = $products->pluck('id')->all();
            foreach (array_chunk($productIds, 2000) as $chunkIds) {
                $rows = ProductEstoqueSaldo::query()
                    ->whereIn('product_id', $chunkIds)
                    ->get(['product_id', 'estoque_id', 'quantidade']);

                foreach ($rows as $row) {
                    $pid = (int) $row->product_id;
                    $eid = (int) $row->estoque_id;
                    $saldosPorProduto[$pid][$eid] = (float) $row->quantidade;
                }
            }
        }

        return $products
            ->map(function (Product $p) use ($reservados, $estoqueId, $usarSaldosDeposito, $saldosPorProduto, $principalId): array {
                $global = (float) ($p->estoque ?? 0);
                $fisico = $usarSaldosDeposito
                    ? $this->fisicoDeSaldosCarregados($global, $estoqueId, $saldosPorProduto[(int) $p->id] ?? [], $principalId)
                    : $global;
                $reservado = (float) ($reservados[$p->id] ?? 0);
                $disponivel = $fisico - $reservado;

                return [
                    'id' => $p->id,
                    'codigo' => $p->codigo,
                    'codigo_barras' => $p->codigo_barras,
                    'descricao' => $p->descricao,
                    'unidade' => $p->unidade,
                    'marca' => $p->marca,
                    'grupo' => $p->grupo,
                    'preco_venda' => (float) $p->preco_venda,
                    'preco_atacado' => (float) $p->preco_atacado,
                    'preco_especial' => (float) ($p->preco_especial ?? 0),
                    'qtd_atacado' => (float) $p->qtd_atacado,
                    'estoque' => $fisico,
                    'estoque_reservado' => $reservado,
                    'estoque_disponivel' => $disponivel,
                    'estoque_id' => $estoqueId,
                    'usa_tab_preco' => (bool) $p->usa_tab_preco,
                    'mostrar_no_app' => (bool) ($p->mostrar_no_app ?? true),
                    'promo_preco_venda' => (float) $p->promo_preco_venda,
                    'promo_data_inicio' => optional($p->promo_data_inicio)->toDateString(),
                    'promo_data_fim' => optional($p->promo_data_fim)->toDateString(),
                    'foto_url' => $this->fotoApp($p),
                    'ativo' => (bool) $p->ativo,
                    'updated_at' => optional($p->updated_at)->toIso8601String(),
                ];
            })
            ->all();
    }

    /**
     * Espelha {@see ProductEstoqueSaldoService::fisico()} com saldos já carregados.
     *
     * @param  array<int, float>  $saldos  estoque_id => quantidade
     */
    private function fisicoDeSaldosCarregados(float $global, int $estoqueId, array $saldos, ?int $principalId): float
    {
        $saldoDeposito = $saldos[$estoqueId] ?? null;
        $sumDepots = array_sum($saldos);
        $naoDistribuido = max(0.0, round($global - $sumDepots, 3));

        if ($saldoDeposito === null) {
            if ($sumDepots > 0) {
                return 0.0;
            }

            return $principalId !== null && $estoqueId === $principalId
                ? $global
                : 0.0;
        }

        $fisico = (float) $saldoDeposito;

        if ($naoDistribuido > 0 && $principalId !== null && $estoqueId === $principalId) {
            $fisico += $naoDistribuido;
        }

        return $fisico;
    }

    /**
     * Mesma resolução de depósito principal de ProductEstoqueSaldoService::estoquePrincipalId().
     */
    private function estoquePrincipalIdParaPull(ProductEstoqueSaldoService $saldosService): ?int
    {
        $empresaId = (int) (ErpContext::currentEmpresa()?->id ?? 0);
        $id = $saldosService->estoqueIdParaEmpresa($empresaId > 0 ? $empresaId : null);

        if ($id !== null) {
            return $id;
        }

        if (! Schema::hasTable('estoques')) {
            return null;
        }

        $id = Estoque::query()
            ->where('ativo', true)
            ->orderBy('id')
            ->value('id');

        return $id !== null ? (int) $id : null;
    }

    /**
     * URL pÃºblica (relativa) da foto do produto para o app. Retorna null quando
     * o produto nÃ£o tem foto. O app prefixa com o endereÃ§o do servidor.
     */
    private function fotoApp(Product $p): ?string
    {
        if (blank($p->foto_path)) {
            return null;
        }

        $url = route('forcavendas.produto.foto', ['product' => $p->id], false);
        $version = optional($p->updated_at)->timestamp;

        return $version ? $url . '?v=' . $version : $url;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function priceTables(?Carbon $since): array
    {
        return $this->applySince(PriceTable::query(), $since, 'price_tables')
            ->orderBy('id')
            ->get()
            ->map(fn (PriceTable $t): array => [
                'id' => $t->id,
                'codigo' => $t->codigo,
                'descricao' => $t->descricao,
                'ativo' => (bool) $t->ativo,
                'updated_at' => optional($t->updated_at)->toIso8601String(),
            ])
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function priceTableItems(?Carbon $since): array
    {
        $tabSvc = app(\App\Support\Erp\ProductTabelaPrecoService::class);

        return $this->applySince(ProductPriceTableItem::query(), $since, 'product_price_table_items')
            ->orderBy('id')
            ->get()
            ->map(fn (ProductPriceTableItem $i): array => [
                'id' => $i->id,
                'product_id' => $i->product_id,
                'price_table_id' => $i->price_table_id,
                'nivel' => $tabSvc->nivelDaTabelaId((int) $i->price_table_id),
                // Compat apps antigos: presença do item = habilitado; preço vem da Precificação.
                'valor' => 0.0,
                'fator' => 0.0,
                'updated_at' => optional($i->updated_at)->toIso8601String(),
            ])
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function customers(?Carbon $since, ?int $vendedorId = null): array
    {
        $query = Person::query()->where('is_cliente', true);

        if ($vendedorId !== null) {
            $query->where('vendedor_fv_id', $vendedorId);
        }

        return $this->applySince($query, $since, 'people')
            ->with('tabelaPrazo:id,dias')
            ->orderBy('id')
            ->get()
            ->map(fn (Person $c): array => [
                'id' => $c->id,
                'codigo' => $c->codigo,
                'nome_razao' => $c->nome_razao,
                'apelido_fantasia' => $c->apelido_fantasia,
                'cpf_cnpj' => $c->cpf_cnpj,
                'rg_ie' => $c->rg_ie,
                'endereco' => $c->endereco,
                'numero' => $c->numero,
                'bairro' => $c->bairro,
                'cidade_nome' => $c->cidade_nome,
                'uf' => $c->uf,
                'cep' => $c->cep,
                'email' => $c->email,
                'fone1' => $c->fone1,
                'celular1' => $c->celular1,
                'whatsapp' => $c->fone1,
                'limite_credito' => (float) $c->limite_credito,
                'dia_pgto' => $c->dia_pgto,
                'forma_pagamento_id' => $c->forma_pagamento_id,
                'tabela_prazo_id' => $c->tabela_prazo_id,
                'tabela_prazo_dias' => $c->tabelaPrazo?->dias,
                'price_table_id' => $c->price_table_id,
                'vendedor_fv_id' => $c->vendedor_fv_id,
                'vendedor_loja_id' => $c->vendedor_loja_id,
                'observacoes' => $c->observacoes,
                'ativo' => (bool) $c->ativo,
                'updated_at' => optional($c->updated_at)->toIso8601String(),
            ])
            ->all();
    }

    /**
     * Dias de visita (rotas) dos clientes da carteira do vendedor.
     *
     * @return array<int, array<string, mixed>>
     */
    private function visitaDias(?int $vendedorId = null): array
    {
        if (! Schema::hasTable('person_visita_dias')) {
            return [];
        }

        $query = PersonVisitaDia::query()
            ->whereHas('person', function ($q) use ($vendedorId): void {
                $q->where('is_cliente', true)
                    ->where('ativo', true);

                if ($vendedorId !== null) {
                    $q->where('vendedor_fv_id', $vendedorId);
                }
            })
            ->orderBy('dia_semana')
            ->orderBy('ordem');

        return $query
            ->get(['person_id', 'dia_semana', 'ordem'])
            ->map(fn (PersonVisitaDia $v): array => [
                'person_id' => (int) $v->person_id,
                'dia_semana' => (int) $v->dia_semana,
                'ordem' => (int) $v->ordem,
            ])
            ->all();
    }

    /**
     * Catálogo de operadores para o app (lookup de nome/tabela).
     * Não envia a tabela inteira: só operadores atuais (ativo + efetua_venda + RH + empresa).
     * Sempre inclui o vendedor do usuário autenticado (mesmo se legado inconsistente),
     * para nome/tabela_venda_id continuarem resolvíveis no SQLite local.
     * setor_vendas não é exigido — no app o operador vem do login; exigir a flag
     * poderia excluir operadores válidos já em uso.
     *
     * @return array<int, array<string, mixed>>
     */
    private function vendedores(?int $empresaId = null, ?int $vendedorId = null): array
    {
        return $this->vendedoresCatalogoQuery($empresaId, $vendedorId)
            ->with('tabelaVenda:id,codigo,descricao')
            ->orderBy('nome')
            ->get()
            ->map(fn (Vendedor $v): array => [
                'id' => $v->id,
                'codigo' => $v->codigo,
                'nome' => $v->nome,
                'ativo' => (bool) $v->ativo,
                'tabela_venda_id' => $v->tabela_venda_id,
                'tabela_venda_codigo' => $v->tabelaVenda?->codigo,
                'tabela_venda_descricao' => $v->tabelaVenda?->descricao,
            ])
            ->all();
    }

    /**
     * Mesmo escopo do catálogo pull — usado no ETag/signature.
     *
     * @return \Illuminate\Database\Eloquent\Builder<\App\Models\Vendedor>
     */
    private function vendedoresCatalogoQuery(?int $empresaId = null, ?int $vendedorId = null)
    {
        $authVendedorId = $vendedorId && $vendedorId > 0 ? (int) $vendedorId : null;

        return Vendedor::query()->where(function ($query) use ($empresaId, $authVendedorId): void {
            $query->where(function ($base) use ($empresaId): void {
                $base->where('ativo', true)
                    ->where('efetua_venda', true)
                    ->whereHas('rhFuncionario');

                if ($empresaId) {
                    $base->whereHas(
                        'empresas',
                        fn ($q) => $q->where('empresas.id', (int) $empresaId)
                    );
                }
            });

            // Garante o operador do usuário logado no payload (nome/tabela no app).
            if ($authVendedorId !== null) {
                $query->orWhere('id', $authVendedorId);
            }
        });
    }

    /**
     * Formas de pagamento liberadas para o app (flag "DisponÃ­vel Mobile"),
     * jÃ¡ com as tabelas de prazo (parcelamentos) vinculadas.
     *
     * @return array<int, array<string, mixed>>
     */
    private function formasPagamento(): array
    {
        return FormaPagamento::query()
            ->where('ativo', true)
            ->where('disponivel_mobile', true)
            ->with('tabelasPrazo')
            ->orderBy('codigo')
            ->get()
            ->map(fn (FormaPagamento $f): array => [
                'id' => $f->id,
                'codigo' => $f->codigo,
                'descricao' => $f->descricao,
                'tipo' => $f->tipo,
                'tipo_movimento' => \App\Support\Erp\Financeiro\FormaPagamentoDestino::normalize(
                    (string) ($f->tipo_movimento ?? '')
                ),
                'nfce' => (bool) $f->nfce,
                'max_parcelas' => $f->max_parcelas,
                'intervalo_parcelas' => $f->intervalo_parcelas,
                // App antigo ignora; app novo usa para não aplicar financeiro residual.
                'modo_prazo' => Schema::hasColumn('formas_pagamento', 'modo_prazo')
                    ? FormaPagamento::normalizeModoPrazo((string) ($f->modo_prazo ?? ''))
                    : FormaPagamento::MODO_PRAZO_TABELA,
                'tabelas_prazo' => $f->tabelasPrazo
                    ->map(fn ($t): array => [
                        'id' => $t->id,
                        'dias' => $t->dias,
                        'ordem' => $t->ordem,
                    ])
                    ->values()
                    ->all(),
            ])
            ->all();
    }

    /**
     * Grupos de produto ativos (fonte oficial do filtro no app).
     *
     * @return array<int, array<string, mixed>>
     */
    private function grupos(): array
    {
        return \App\Support\Erp\GrupoAppCatalog::paraSync();
    }

    /**
     * Transportadoras ativas para frete no app.
     *
     * @return array<int, array<string, mixed>>
     */
    private function transportadoras(): array
    {
        if (! Schema::hasTable('transportadoras')) {
            return [];
        }

        return Transportadora::query()
            ->where('ativo', true)
            ->orderByRaw('CAST(codigo AS UNSIGNED)')
            ->orderBy('proprietario')
            ->get()
            ->map(fn (Transportadora $t): array => [
                'id' => $t->id,
                'codigo' => $t->codigo,
                'nome' => filled($t->apelido) ? (string) $t->apelido : (string) $t->proprietario,
                'proprietario' => $t->proprietario,
                'apelido' => $t->apelido,
                'cnpj_cpf' => $t->cnpj_cpf,
                'cidade' => $t->cidade,
                'uf' => $t->uf,
                'ativo' => (bool) $t->ativo,
                'updated_at' => optional($t->updated_at)->toIso8601String(),
            ])
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function financeiro(?Carbon $since, ?int $vendedorId = null): array
    {
        $query = ContaReceber::query()->where('saldo', '>', 0);

        if ($vendedorId !== null) {
            $query->whereIn('cliente_id', function ($sub) use ($vendedorId): void {
                $sub->select('id')
                    ->from('people')
                    ->where('is_cliente', true)
                    ->where('vendedor_fv_id', $vendedorId);
            });
        }

        return $this->applySince($query, $since, 'contas_receber')
            ->orderBy('vencimento')
            ->get()
            ->map(fn (ContaReceber $c): array => [
                'id' => $c->id,
                'numero' => $c->numero,
                'documento' => $c->documento,
                'cliente_id' => $c->cliente_id,
                'emissao' => optional($c->emissao)->toDateString(),
                'vencimento' => optional($c->vencimento)->toDateString(),
                'valor' => (float) $c->valor,
                'saldo' => (float) $c->saldo,
                'forma' => $c->forma,
                'updated_at' => optional($c->updated_at)->toIso8601String(),
            ])
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function historicoVendas(?Carbon $since, ?int $vendedorId = null): array
    {
        $query = Venda::query()
            ->with(['forcaVendasOrder.orcamento', 'forcaVendasOrder.pedido'])
            ->where('data', '>=', now()->subDays(self::HISTORICO_DIAS)->toDateString());

        // Cada vendedor enxerga apenas o prÃ³prio histÃ³rico de vendas.
        if ($vendedorId !== null) {
            $query->where('vendedor_id', $vendedorId);
        }

        return $this->applySince($query, $since, 'vendas')
            ->orderByDesc('data')
            ->limit(2000)
            ->get()
            ->map(fn (Venda $v): array => [
                'id' => $v->id,
                'numero' => $v->numero,
                'numero_orcamento' => $v->forcaVendasOrder?->pedido?->numero
                    ?? $v->forcaVendasOrder?->orcamento?->numero,
                'data' => optional($v->data)->toDateString(),
                'cliente_id' => $v->cliente_id,
                'vendedor_id' => $v->vendedor_id,
                'total' => (float) $v->total,
                'status' => $v->status,
                'tipo' => $v->tipo,
                'updated_at' => optional($v->updated_at)->toIso8601String(),
            ])
            ->all();
    }

    /**
     * OrÃ§amentos do ERP (Ãºltimos 30 dias) do vendedor logado â€” exibidos no app
     * apÃ³s reinstalaÃ§Ã£o, junto com os orÃ§amentos locais da outbox.
     *
     * @return array<int, array<string, mixed>>
     */
    private function historicoOrcamentos(?Carbon $since, ?int $vendedorId = null): array
    {
        $query = Orcamento::query()
            ->with([
                'itens.product:id,descricao',
                'forcaVendasOrder:id,uuid,orcamento_id,tipo',
            ])
            ->where('data', '>=', now()->subDays(self::ORCAMENTO_HISTORICO_DIAS)->toDateString())
            // Pedidos do app já entram em pedidos_fv; aqui só orçamentos (ERP ou FV).
            ->where(function ($q): void {
                $q->whereDoesntHave('forcaVendasOrder')
                    ->orWhereHas(
                        'forcaVendasOrder',
                        fn ($fv) => $fv->where('tipo', ForcaVendasOrder::TIPO_ORCAMENTO),
                    );
            });

        if ($vendedorId !== null) {
            $query->where('vendedor_id', $vendedorId);
        }

        return $this->applySince($query, $since, 'orcamentos')
            ->orderByDesc('data')
            ->orderByDesc('id')
            ->limit(1000)
            ->get()
            ->map(function (Orcamento $o): array {
                $fv = $o->forcaVendasOrder;
                $itens = $o->itens
                    ->map(fn ($item): array => [
                        'product_id' => $item->product_id,
                        'descricao' => $item->descricao ?: $item->product?->descricao,
                        'quantidade' => (float) $item->quantidade,
                        'preco_unitario' => (float) $item->preco_unitario,
                        'desconto' => (float) ($item->desconto ?? 0),
                    ])
                    ->values()
                    ->all();

                return [
                    'id' => $o->id,
                    'uuid' => $fv?->uuid ?: ('erp-orc-'.$o->id),
                    'numero' => $o->numero,
                    'data' => optional($o->data)->toDateString(),
                    'cliente_id' => $o->cliente_id,
                    'vendedor_id' => $o->vendedor_id,
                    'total' => (float) $o->total,
                    'status' => $o->status,
                    'tipo' => 'orcamento',
                    'situacao' => $o->status,
                    'observacoes' => $o->observacoes,
                    'desconto_valor' => (float) ($o->desconto_valor ?? 0),
                    'percentual_desconto' => (float) ($o->percentual_desconto ?? 0),
                    'forma_pagamento' => $o->forma_pagamento,
                    'itens' => $itens,
                    'updated_at' => optional($o->updated_at)->toIso8601String(),
                ];
            })
            ->all();
    }

    /**
     * Pedidos/orÃ§amentos enviados pelo app â€” atualiza nÃºmeros e situaÃ§Ã£o no aparelho.
     *
     * @return array<int, array<string, mixed>>
     */
    private function pedidosFv(?Carbon $since, ?int $vendedorId = null): array
    {
        $query = ForcaVendasOrder::query()
            ->with([
                'pedido.itens.product:id,descricao',
                'orcamento.itens.product:id,descricao',
                'venda:id,numero',
            ])
            ->where('received_at', '>=', now()->subDays(self::HISTORICO_DIAS));

        if ($vendedorId !== null) {
            $query->where('vendedor_id', $vendedorId);
        }

        return $this->applySince($query, $since, 'forca_vendas_orders')
            ->orderByDesc('received_at')
            ->limit(2000)
            ->get()
            ->map(fn (ForcaVendasOrder $order): array => $this->pedidoFvParaApp($order))
            ->all();
    }

    /**
     * Campos do cabeçalho (payload original do app) devolvidos em `extra`, para o app
     * reabrir/converter o documento sem perder tabela de preços, frete, transportadora e prazo.
     *
     * @var list<string>
     */
    private const PEDIDO_FV_EXTRA_CHAVES = [
        'percentual_desconto',
        'forma_pagamento',
        'forma_pagamento_id',
        'caixa_id',
        'caixa_nome',
        'tabela_prazo_id',
        'tabela_prazo_dias',
        'condicao_pagamento',
        'price_table_id',
        'lista_preco_nome',
        'frete',
        'transportadora_id',
        'transportadora_nome',
    ];

    /**
     * Campos do item (payload original do app) que não existem no item do pedido.
     *
     * @var list<string>
     */
    private const PEDIDO_FV_ITEM_EXTRA_CHAVES = [
        'preco_original',
        'desconto_unitario',
        'desconto_reais_modo',
        'price_table_id',
        'tabela_nivel',
        'nivel',
    ];

    /**
     * Pedido/orçamento no formato do app (pull `pedidos_fv` e resposta do lock de edição).
     * Os dados vêm do documento no ERP; o payload original só complementa o que o
     * documento não guarda (e apenas quando o item não foi alterado no ERP).
     *
     * @return array<string, mixed>
     */
    public function pedidoFvParaApp(ForcaVendasOrder $order): array
    {
        $payload = is_array($order->payload) ? $order->payload : [];
        $doc = $order->tipo === ForcaVendasOrder::TIPO_PEDIDO
            ? ($order->pedido ?? $order->orcamento)
            : ($order->orcamento ?? $order->pedido);

        $payloadItens = is_array($payload['itens'] ?? null) ? array_values($payload['itens']) : [];

        $itens = [];
        foreach ($doc?->itens ?? [] as $item) {
            $linha = [
                'product_id' => $item->product_id,
                'descricao' => $item->descricao ?: $item->product?->descricao,
                'quantidade' => (float) $item->quantidade,
                'preco_unitario' => (float) $item->preco_unitario,
                'desconto' => (float) ($item->desconto ?? 0),
            ];

            $priceTableId = (int) ($item->price_table_id ?? 0);
            if ($priceTableId > 0) {
                $linha['price_table_id'] = $priceTableId;
            }
            $nivel = trim((string) ($item->tabela_nivel ?? ''));
            if ($nivel !== '') {
                $linha['tabela_nivel'] = $nivel;
            }

            foreach ($payloadItens as $idx => $original) {
                if (! is_array($original)
                    || (int) ($original['product_id'] ?? 0) !== (int) $item->product_id
                    || abs((float) ($original['quantidade'] ?? 0) - $linha['quantidade']) > 0.0001
                    || abs((float) ($original['preco_unitario'] ?? 0) - $linha['preco_unitario']) > 0.009) {
                    continue;
                }

                foreach (self::PEDIDO_FV_ITEM_EXTRA_CHAVES as $chave) {
                    if (! array_key_exists($chave, $linha) && isset($original[$chave]) && $original[$chave] !== '') {
                        $linha[$chave] = $original[$chave];
                    }
                }
                unset($payloadItens[$idx]);

                break;
            }

            $itens[] = $linha;
        }

        $extra = [];
        foreach (self::PEDIDO_FV_EXTRA_CHAVES as $chave) {
            if (isset($payload[$chave]) && $payload[$chave] !== '') {
                $extra[$chave] = $payload[$chave];
            }
        }

        $locks = app(ForcaVendasEdicaoLockService::class)->flagsParaApp($order);

        return [
            'uuid' => $order->uuid,
            'numero' => $doc?->numero,
            'numero_pedido' => $order->venda?->numero,
            'situacao' => $order->situacao,
            'status' => $order->status,
            'tipo' => $order->tipo,
            'total' => (float) $order->total,
            'cliente_id' => $order->cliente_id,
            'observacoes' => $doc?->observacoes,
            'desconto_valor' => (float) ($doc?->desconto_valor ?? 0),
            'forma_pagamento' => $doc?->forma_pagamento ?? ($payload['forma_pagamento'] ?? null),
            'condicao_pagamento' => $payload['condicao_pagamento'] ?? null,
            'extra' => $extra,
            'itens' => $itens,
            'data' => optional($order->dataAberturaAt())->toDateString(),
            'created_at' => optional($order->client_created_at ?? $order->received_at)->toIso8601String(),
            'updated_at' => optional($order->updated_at)->toIso8601String(),
            'em_edicao_fv' => $locks['em_edicao_fv'],
            'em_edicao_erp' => $locks['em_edicao_erp'],
        ];
    }

    /**
     * Pedido para reabrir no app (resposta do bloqueio): o mesmo de `pedidoFvParaApp` mais o Pix
     * já pago, para o app não gerar nova cobrança nem alterar o valor recebido. Uma consulta só,
     * na reabertura (o pull continua sem ela).
     *
     * @return array<string, mixed>
     */
    public function pedidoFvParaReabertura(ForcaVendasOrder $order): array
    {
        $dados = $this->pedidoFvParaApp($order);
        $pix = PixCobranca::pagaDoPedido((string) $order->uuid);

        if ($pix !== null) {
            $dados['extra'] = array_merge(is_array($dados['extra']) ? $dados['extra'] : [], [
                'pix_pago' => true,
                'pix_cobranca_id' => (int) $pix->id,
                'pix_valor' => round((float) $pix->valor, 2),
            ]);
        }

        return $dados;
    }

    /**
     * @return array<string, mixed>
     */
    private function orderPushResult(ForcaVendasOrder $order, bool $duplicado = false): array
    {
        $order->loadMissing(['orcamento:id,numero', 'pedido:id,numero', 'venda:id,numero']);

        $isPedido = $order->tipo === ForcaVendasOrder::TIPO_PEDIDO;
        $numero = $isPedido
            ? ($order->pedido?->numero ?? $order->orcamento?->numero)
            : ($order->orcamento?->numero ?? $order->pedido?->numero);

        $result = [
            'uuid' => $order->uuid,
            'status' => $order->status,
            'situacao' => $order->situacao,
            'numero' => $numero,
            'numero_pedido' => $order->venda?->numero,
            'total' => (float) $order->total,
            'duplicado' => $duplicado,
        ];

        if ($isPedido) {
            $result['pedido_id'] = $order->pedido_id;
        } else {
            $result['orcamento_id'] = $order->orcamento_id;
        }

        return $result;
    }

    /**
     * Aplica o filtro incremental (delta) quando a coluna updated_at existir.
     *
     * @template TQuery of \Illuminate\Database\Eloquent\Builder
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    private function applySince($query, ?Carbon $since, string $table)
    {
        if ($since !== null && Schema::hasColumn($table, 'updated_at')) {
            $query->where('updated_at', '>', $since);
        }

        return $query;
    }

    /**
     * Aplica os pedidos enviados pelo aplicativo (push), de forma idempotente por UUID.
     *
     * @param  array<int, array<string, mixed>>  $orders
     * @return array<int, array<string, mixed>>
     */
    public function applyPush(array $orders, User $user): array
    {
        $results = [];

        foreach ($orders as $order) {
            $uuid = (string) ($order['uuid'] ?? '');

            if ($uuid === '') {
                $results[] = ['uuid' => null, 'status' => 'erro', 'erro' => 'UUID ausente.'];

                continue;
            }

            $existing = ForcaVendasOrder::query()->where('uuid', $uuid)->first();

            if ($existing !== null) {
                // Pedido que falhou na importação (STATUS_ERRO) pode ser
                // reprocessado pelo mesmo UUID no próximo push: o registro de
                // erro não gerou orçamento/venda (a transação deu rollback),
                // então é seguro descartá-lo e tentar importar de novo.
                if ($this->podeReprocessarErro($existing)) {
                    $existing->delete();
                    $results[] = $this->createOrder($uuid, $order, $user);

                    continue;
                }

                $empresaId = $user->empresa_id ? (int) $user->empresa_id : null;
                $reabertura = ! empty($order['reabertura']);

                // Apps antigos / param off: mantém idempotência (duplicado).
                // Só atualiza in-place com flag reabertura + parâmetro ligado.
                if ($reabertura && EmpresaParametros::forcaVendasPermitirReabrirPedido($empresaId)) {
                    $results[] = $this->updateOrderExistente(
                        $existing,
                        $order,
                        $user,
                        (string) ($order['device_uuid'] ?? ''),
                    );

                    continue;
                }

                $results[] = $this->orderPushResult($existing, duplicado: true);

                continue;
            }

            $results[] = $this->createOrder($uuid, $order, $user);
        }

        return $results;
    }

    /**
     * Expõe regras de reabertura para o bloqueio de edição (API lock).
     */
    public function assertPodeReabrirPedidoPublico(ForcaVendasOrder $order, User $user): void
    {
        $order->loadMissing(['venda', 'pedido']);
        $this->assertPodeReabrirPedido($order, $user);
    }

    /**
     * Reabre/edita pedido FV existente (mesmo UUID), sem duplicar DAV/itens/estoque.
     *
     * @param  array<string, mixed>  $order
     * @return array<string, mixed>
     */
    private function updateOrderExistente(
        ForcaVendasOrder $existing,
        array $order,
        User $user,
        string $deviceUuid = '',
    ): array {
        try {
            return DB::transaction(function () use ($existing, $order, $user, $deviceUuid): array {
                $fv = ForcaVendasOrder::query()->lockForUpdate()->findOrFail($existing->id);
                $fv->loadMissing(['pedido', 'venda']);

                // Primeiro o bloqueio: edição liberada pelo administrador nunca é aplicada,
                // mesmo que o pedido tenha mudado de situação no ERP depois da liberação.
                app(ForcaVendasEdicaoLockService::class)->assertPodeAplicarReabertura($fv, $deviceUuid);
                $this->assertPodeReabrirPedido($fv, $user);

                if ((string) ($fv->tipo ?? '') !== ForcaVendasOrder::TIPO_PEDIDO) {
                    throw new \RuntimeException('Somente pedidos podem ser reabertos para edição.');
                }

                $tipoPayload = (string) ($order['tipo'] ?? ForcaVendasOrder::TIPO_PEDIDO);
                if ($tipoPayload !== '' && $tipoPayload !== ForcaVendasOrder::TIPO_PEDIDO) {
                    throw new \RuntimeException(
                        'Não é possível alterar o tipo do documento na reabertura. Use pedido.'
                    );
                }

                $result = $this->updatePedidoExistente($fv, $order, $user);

                $fresh = ForcaVendasOrder::query()->find($fv->id);
                if ($fresh instanceof ForcaVendasOrder) {
                    app(ForcaVendasEdicaoLockService::class)->liberarAposSync($fresh);
                }

                return $result;
            });
        } catch (\Throwable $e) {
            return [
                'uuid' => $existing->uuid,
                'tipo' => $existing->tipo ?? ForcaVendasOrder::TIPO_PEDIDO,
                'status' => ForcaVendasOrder::STATUS_ERRO,
                'erro' => $e->getMessage(),
                // O app descarta a edição local (não reenvia) quando o bloqueio não é mais dele.
                'codigo' => $e instanceof ForcaVendasEdicaoLiberadaException ? ForcaVendasEdicaoLiberadaException::CODIGO : null,
            ];
        }
    }

    /**
     * @throws \RuntimeException
     */
    private function assertPodeReabrirPedido(ForcaVendasOrder $order, User $user): void
    {
        $empresaId = $user->empresa_id ? (int) $user->empresa_id : 0;
        $orderEmpresaId = (int) ($order->empresa_id ?? 0);

        if ($empresaId <= 0 || $orderEmpresaId <= 0 || $orderEmpresaId !== $empresaId) {
            throw new \RuntimeException('Documento pertence a outra empresa. Não é possível reabrir.');
        }

        $mesmoUsuario = (int) ($order->user_id ?? 0) === (int) $user->id;
        $mesmoVendedor = $user->vendedor_id
            && (int) ($order->vendedor_id ?? 0) === (int) $user->vendedor_id;

        if (! $mesmoUsuario && ! $mesmoVendedor) {
            throw new \RuntimeException('Documento de outro usuário. Não é possível reabrir.');
        }

        if ((string) $order->status === ForcaVendasOrder::STATUS_ERRO) {
            throw new \RuntimeException('Documento com erro de importação. Não é possível reabrir.');
        }

        if ((string) ($order->tipo ?? '') !== ForcaVendasOrder::TIPO_PEDIDO) {
            throw new \RuntimeException('Somente pedidos podem ser reabertos para edição.');
        }

        if (in_array((string) $order->situacao, [
            ForcaVendasOrder::SITUACAO_FATURADO,
            ForcaVendasOrder::SITUACAO_CANCELADO,
        ], true)) {
            throw new \RuntimeException(
                'Pedido faturado ou cancelado não pode ser reaberto (situação: '.$order->situacao.').'
            );
        }

        if (! in_array((string) $order->situacao, ForcaVendasTelaVendaService::situacoesEditaveis(), true)) {
            throw new \RuntimeException(
                'Este pedido não pode mais ser editado (situação: '.$order->situacaoLabel().').'
            );
        }

        if ($order->venda_id) {
            $venda = $order->venda_id ? Venda::query()->find((int) $order->venda_id) : null;
            if ($venda instanceof Venda && $venda->status !== Venda::STATUS_ABERTO) {
                throw new \RuntimeException('Pedido já faturado. Não é possível reabrir.');
            }
        }
    }

    /**
     * Tolerância (R$) entre o valor do Pix pago e o total do app (arredondamento por item).
     */
    private const PIX_TOLERANCIA_TOTAL = 0.05;

    /**
     * @throws \RuntimeException
     */
    private function assertTotalCompativelComPixPago(ForcaVendasOrder $fv, float $total, float $frete): void
    {
        $pix = PixCobranca::pagaDoPedido((string) $fv->uuid);
        if ($pix === null) {
            return;
        }

        $pago = round((float) $pix->valor, 2);
        // O Pix é gerado pelo total do app (itens - desconto + frete).
        $totalApp = round($total + max(0.0, $frete), 2);

        if (abs($totalApp - $pago) <= self::PIX_TOLERANCIA_TOTAL) {
            return;
        }

        throw new \RuntimeException(
            'Pedido já pago via Pix (R$ '.number_format($pago, 2, ',', '.').'). '
            .'O total da reabertura (R$ '.number_format($totalApp, 2, ',', '.').') deve continuar igual ao valor pago. '
            .'Para alterar o valor, trate o Pix no ERP.'
        );
    }

    /**
     * Atualiza Pedido + ForcaVendasOrder in-place (mesmo DAV / número).
     *
     * @param  array<string, mixed>  $order
     * @return array<string, mixed>
     */
    private function updatePedidoExistente(ForcaVendasOrder $fv, array $order, User $user): array
    {
        $pedido = Pedido::query()->lockForUpdate()->find($fv->pedido_id);

        if (! $pedido instanceof Pedido) {
            throw new \RuntimeException('Pedido (DAV) não encontrado.');
        }

        $clienteId = (int) ($order['cliente_id'] ?? 0);
        if ($clienteId <= 0 || ! Person::query()->whereKey($clienteId)->exists()) {
            throw new \RuntimeException('Cliente inválido ou não encontrado.');
        }

        $itens = is_array($order['itens'] ?? null) ? $order['itens'] : [];
        if ($itens === []) {
            throw new \RuntimeException('Pedido sem itens.');
        }

        $descontoValor = (float) ($order['desconto_valor'] ?? 0);
        $percentualDesconto = (float) ($order['percentual_desconto'] ?? 0);
        $empresaIdPedido = $user->empresa_id ? (int) $user->empresa_id : null;
        $podeAlterarPreco = $this->alterarPrecoUnitarioPermitido($empresaIdPedido);
        $tabSvc = app(ProductTabelaPrecoService::class);

        $reserva = new EstoqueReservaService();
        $reserva->liberarPedido($fv);

        PedidoItem::query()->where('pedido_id', $pedido->id)->delete();

        $subtotal = 0.0;
        $linha = 1;

        foreach ($itens as $item) {
            $productId = (int) ($item['product_id'] ?? 0);
            $product = $productId > 0 ? Product::query()->find($productId) : null;

            if (! $product) {
                throw new \RuntimeException('Produto inválido no item '.$linha.'.');
            }

            $quantidade = (float) ($item['quantidade'] ?? 0);
            $preco = round((float) ($item['preco_unitario'] ?? 0), 2);
            $descItem = round((float) ($item['desconto'] ?? 0), 2);

            if ($quantidade <= 0) {
                throw new \RuntimeException('Quantidade inválida no item '.$linha.'.');
            }

            if ($preco <= 0) {
                throw new \RuntimeException('Preço unitário inválido no item '.$linha.'.');
            }

            if ($descItem < 0) {
                throw new \RuntimeException('Desconto inválido no item '.$linha.'.');
            }

            $nivelItem = strtolower(trim((string) ($item['tabela_nivel'] ?? $item['nivel'] ?? '')));
            $priceTableItem = (int) ($item['price_table_id'] ?? 0);
            $precoEsperado = $this->precoEsperadoItemApp(
                $product,
                $quantidade,
                $nivelItem !== '' ? $nivelItem : null,
                $priceTableItem > 0 ? $priceTableItem : null,
                $empresaIdPedido,
                $tabSvc,
            );

            if (! $podeAlterarPreco && abs($preco - $precoEsperado) > 0.009) {
                throw new \RuntimeException(
                    'Preço unitário diferente do cadastro/tabela no item '.$linha
                    .'. A empresa não permite alterar preço no App Força de Vendas.'
                );
            }

            $totalItem = round(($quantidade * $preco) - $descItem, 2);
            if ($totalItem < 0) {
                throw new \RuntimeException('Total do item '.$linha.' ficou negativo.');
            }

            $subtotal += $totalItem;

            $attrs = [
                'pedido_id' => $pedido->id,
                'item' => $linha,
                'product_id' => $productId,
                'product_grade_id' => $item['product_grade_id'] ?? null,
                'quantidade' => $quantidade,
                'preco_unitario' => $preco,
                'total' => $totalItem,
                'desconto' => $descItem,
                'descricao' => $item['descricao'] ?? null,
            ];

            if (Schema::hasColumn('pedido_itens', 'price_table_id') && $priceTableItem > 0) {
                $attrs['price_table_id'] = $priceTableItem;
            }
            if (Schema::hasColumn('pedido_itens', 'tabela_nivel') && $nivelItem !== '') {
                $attrs['tabela_nivel'] = $nivelItem;
            }

            PedidoItem::query()->create($attrs);
            $linha++;
        }

        $total = round($subtotal - $descontoValor, 2);

        // Pix já pago neste pedido: o faturamento lança o Pix pelo valor da venda. Alterar o total
        // deixaria o recebido diferente do vendido (e exigiria nova cobrança = pagamento duplicado).
        $this->assertTotalCompativelComPixPago($fv, $total, (float) ($order['frete'] ?? 0));

        $pedido->update([
            'cliente_id' => $clienteId,
            'vendedor_id' => $user->vendedor_id ?? $pedido->vendedor_id,
            'percentual_desconto' => $percentualDesconto,
            'desconto_valor' => $descontoValor,
            'forma_pagamento' => $order['forma_pagamento'] ?? $pedido->forma_pagamento,
            'observacoes' => $order['observacoes'] ?? null,
            'subtotal' => round($subtotal, 2),
            'total' => $total,
            'status' => Pedido::STATUS_ABERTO,
        ]);

        $payloadAnterior = is_array($fv->payload) ? $fv->payload : [];
        $payload = array_merge($order, [
            'origem' => 'forca_vendas_reabertura',
            'reaberto_em' => now()->toIso8601String(),
            'device_uuid' => $order['device_uuid'] ?? ($payloadAnterior['device_uuid'] ?? null),
            // Itens como o app enviou (desconto unitário, preço original, tabela...), no mesmo
            // formato do push inicial; o documento no ERP já guarda os valores gravados.
            'itens' => $itens,
        ]);

        $empresaSyncId = (int) ($user->empresa_id ?? 0);
        $restricaoFinanceira = ! empty($order['restricao_financeira'])
            && FaturamentoPendenciaFinanceiraGuard::deveReterPorPendenciaCliente(
                $empresaSyncId > 0 ? $empresaSyncId : null,
            );

        $fv->update([
            'cliente_id' => $clienteId,
            'vendedor_id' => $user->vendedor_id ?? $fv->vendedor_id,
            'total' => $total,
            'payload' => $payload,
            'status' => ForcaVendasOrder::STATUS_IMPORTADO,
            'situacao' => $restricaoFinanceira
                ? ForcaVendasOrder::SITUACAO_FINANCEIRO
                : ForcaVendasOrder::SITUACAO_PENDENTE,
            'erro' => null,
        ]);

        $fv = $fv->fresh(['pedido', 'venda']) ?? $fv;
        $reserva->reservarPedido($fv, $pedido->fresh('itens') ?? $pedido, $user);

        return $this->orderPushResult($fv);
    }

    /**
     * Um pedido só pode ser reprocessado pelo mesmo UUID quando a importação
     * anterior falhou (STATUS_ERRO) e nada foi efetivado (sem orçamento, sem
     * venda e não cancelado manualmente). Pedidos importados com sucesso são
     * tratados como duplicados, preservando a idempotência do push.
     */
    private function podeReprocessarErro(ForcaVendasOrder $order): bool
    {
        return $order->status === ForcaVendasOrder::STATUS_ERRO
            && $order->orcamento_id === null
            && $order->pedido_id === null
            && $order->venda_id === null
            && $order->situacao !== ForcaVendasOrder::SITUACAO_CANCELADO;
    }

    /**
     * @param  array<string, mixed>  $order
     * @return array<string, mixed>
     */
    private function createOrder(string $uuid, array $order, User $user): array
    {
        try {
            return DB::transaction(function () use ($uuid, $order, $user): array {
                $clienteId = (int) ($order['cliente_id'] ?? 0);

                if ($clienteId <= 0 || ! Person::query()->whereKey($clienteId)->exists()) {
                    throw new \RuntimeException('Cliente inválido ou não encontrado.');
                }

                $itens = is_array($order['itens'] ?? null) ? $order['itens'] : [];

                if ($itens === []) {
                    throw new \RuntimeException('Pedido sem itens.');
                }

                $subtotal = 0.0;
                $descontoValor = (float) ($order['desconto_valor'] ?? 0);
                $clientCreatedAt = isset($order['created_at']) ? Carbon::parse($order['created_at']) : null;
                $momentoLocal = $clientCreatedAt
                    ? ErpTimezone::toLocal($clientCreatedAt)
                    : ErpTimezone::toLocal();
                $dataPedido = $momentoLocal->toDateString();
                $tipo = (string) ($order['tipo'] ?? ForcaVendasOrder::TIPO_ORCAMENTO);
                $isPedido = $tipo === ForcaVendasOrder::TIPO_PEDIDO;

                $docAttrs = [
                    'data' => $dataPedido,
                    'hora' => $momentoLocal->format('H:i:s'),
                    'cliente_id' => $clienteId,
                    'vendedor_id' => $user->vendedor_id,
                    'subtotal' => 0,
                    'percentual_desconto' => (float) ($order['percentual_desconto'] ?? 0),
                    'desconto_valor' => $descontoValor,
                    'forma_pagamento' => $order['forma_pagamento'] ?? null,
                    'validade_dias' => (int) ($order['validade_dias'] ?? 0),
                    'observacoes' => $order['observacoes'] ?? null,
                    'total' => 0,
                ];

                if ($isPedido) {
                    $documento = Pedido::query()->create(array_merge($docAttrs, [
                        'numero' => Pedido::nextNumero(),
                        'status' => Pedido::STATUS_ABERTO,
                        'plataforma' => Pedido::PLATAFORMA_FV,
                    ]));
                } else {
                    $documento = Orcamento::query()->create(array_merge($docAttrs, [
                        'numero' => Orcamento::nextNumero(),
                        'status' => Orcamento::STATUS_ABERTO,
                        'plataforma' => Orcamento::PLATAFORMA_FV,
                    ]));
                }

                $linha = 1;
                $empresaIdPedido = $user->empresa_id ? (int) $user->empresa_id : null;
                $podeAlterarPreco = $this->alterarPrecoUnitarioPermitido($empresaIdPedido);
                $tabSvc = app(ProductTabelaPrecoService::class);

                foreach ($itens as $item) {
                    $productId = (int) ($item['product_id'] ?? 0);
                    $product = $productId > 0
                        ? Product::query()->find($productId)
                        : null;

                    if (! $product) {
                        throw new \RuntimeException('Produto inválido no item '.$linha.'.');
                    }

                    $quantidade = (float) ($item['quantidade'] ?? 0);
                    $preco = round((float) ($item['preco_unitario'] ?? 0), 2);
                    $descItem = round((float) ($item['desconto'] ?? 0), 2);

                    if ($quantidade <= 0) {
                        throw new \RuntimeException('Quantidade inválida no item '.$linha.'.');
                    }

                    if ($preco <= 0) {
                        throw new \RuntimeException('Preço unitário inválido no item '.$linha.'.');
                    }

                    if ($descItem < 0) {
                        throw new \RuntimeException('Desconto inválido no item '.$linha.'.');
                    }

                    $nivelItem = strtolower(trim((string) ($item['tabela_nivel'] ?? $item['nivel'] ?? '')));
                    $priceTableItem = (int) ($item['price_table_id'] ?? 0);
                    $precoEsperado = $this->precoEsperadoItemApp(
                        $product,
                        $quantidade,
                        $nivelItem !== '' ? $nivelItem : null,
                        $priceTableItem > 0 ? $priceTableItem : null,
                        $empresaIdPedido,
                        $tabSvc,
                    );

                    if (! $podeAlterarPreco && abs($preco - $precoEsperado) > 0.009) {
                        throw new \RuntimeException(
                            'Preço unitário diferente do cadastro/tabela no item '.$linha
                            .'. A empresa não permite alterar preço no App Força de Vendas.'
                        );
                    }

                    $totalItem = round(($quantidade * $preco) - $descItem, 2);

                    if ($totalItem < 0) {
                        throw new \RuntimeException('Total do item '.$linha.' ficou negativo.');
                    }

                    $subtotal += $totalItem;

                    $itensTable = $isPedido ? 'pedido_itens' : 'orcamento_itens';

                    $itemAttrs = [
                        'item' => $linha,
                        'product_id' => $productId,
                        'product_grade_id' => $item['product_grade_id'] ?? null,
                        'quantidade' => $quantidade,
                        'preco_unitario' => $preco,
                        'total' => $totalItem,
                        'desconto' => $descItem,
                        'descricao' => $item['descricao'] ?? null,
                    ];

                    if (Schema::hasColumn($itensTable, 'price_table_id') && $priceTableItem > 0) {
                        $itemAttrs['price_table_id'] = $priceTableItem;
                    }
                    if (Schema::hasColumn($itensTable, 'tabela_nivel') && $nivelItem !== '') {
                        $itemAttrs['tabela_nivel'] = $nivelItem;
                    }

                    if ($isPedido) {
                        PedidoItem::query()->create(array_merge($itemAttrs, [
                            'pedido_id' => $documento->id,
                        ]));
                    } else {
                        OrcamentoItem::query()->create(array_merge($itemAttrs, [
                            'orcamento_id' => $documento->id,
                        ]));
                    }

                    $linha++;
                }

                $total = round($subtotal - $descontoValor, 2);

                $documento->update([
                    'subtotal' => $subtotal,
                    'total' => $total,
                ]);

                // Pedido com restrição financeira fica em "financeiro" até liberação
                // no Monitor de Vendas. Demais chegam como "pendente".
                // Financeiro → "Ignorar financeiro" marcado: não retém (fatura direto).
                $empresaSyncId = (int) ($user->empresa_id ?? 0);
                $restricaoFinanceira = $isPedido
                    && ! empty($order['restricao_financeira'])
                    && FaturamentoPendenciaFinanceiraGuard::deveReterPorPendenciaCliente(
                        $empresaSyncId > 0 ? $empresaSyncId : null,
                    );

                $fvOrder = ForcaVendasOrder::query()->create([
                    'uuid' => $uuid,
                    'device_uuid' => $order['device_uuid'] ?? null,
                    'user_id' => $user->id,
                    'empresa_id' => $user->empresa_id,
                    'tipo' => $tipo,
                    'cliente_id' => $clienteId,
                    'vendedor_id' => $user->vendedor_id,
                    'orcamento_id' => $isPedido ? null : $documento->id,
                    'pedido_id' => $isPedido ? $documento->id : null,
                    'venda_id' => null,
                    'total' => $total,
                    'latitude' => $order['latitude'] ?? null,
                    'longitude' => $order['longitude'] ?? null,
                    'status' => ForcaVendasOrder::STATUS_IMPORTADO,
                    'situacao' => $restricaoFinanceira
                        ? ForcaVendasOrder::SITUACAO_FINANCEIRO
                        : ForcaVendasOrder::SITUACAO_PENDENTE,
                    'payload' => $order,
                    // App envia ISO-8601 (UTC com Z ou offset local). DATETIME do MySQL
                    // não guarda fuso: persistir já normalizado em America/Sao_Paulo
                    // (mesmo $momentoLocal usado em pedido.data/hora). Sem created_at → null
                    // e a grade cai no fallback received_at via dataAberturaAt().
                    'client_created_at' => $clientCreatedAt ? $momentoLocal : null,
                    'received_at' => now(),
                ]);

                if ($isPedido) {
                    /** @var Pedido $documento */
                    (new EstoqueReservaService())->reservarPedido($fvOrder, $documento, $user);

                    try {
                        app(\App\Support\Gestor\GestorPushService::class)->notifyPedidoPendente($fvOrder);
                    } catch (\Throwable) {
                        // Push não deve quebrar o sync do pedido.
                    }
                }

                $extra = $isPedido
                    ? ['pedido_id' => $documento->id]
                    : ['orcamento_id' => $documento->id];

                return array_merge($this->orderPushResult($fvOrder), $extra);
            });
        } catch (\Throwable $e) {
            ForcaVendasOrder::query()->updateOrCreate(
                ['uuid' => $uuid],
                [
                    'device_uuid' => $order['device_uuid'] ?? null,
                    'user_id' => $user->id,
                    'empresa_id' => $user->empresa_id,
                    'tipo' => $order['tipo'] ?? 'orcamento',
                    'cliente_id' => $order['cliente_id'] ?? null,
                    'vendedor_id' => $user->vendedor_id,
                    'total' => 0,
                    'latitude' => $order['latitude'] ?? null,
                    'longitude' => $order['longitude'] ?? null,
                    'status' => ForcaVendasOrder::STATUS_ERRO,
                    'erro' => $e->getMessage(),
                    'payload' => $order,
                    'received_at' => now(),
                ]
            );

            return [
                'uuid' => $uuid,
                'status' => ForcaVendasOrder::STATUS_ERRO,
                'erro' => $e->getMessage(),
            ];
        }
    }

    /**
     * Importa clientes cadastrados no app (idempotente por UUID).
     *
     * @param  array<int, array<string, mixed>>  $customers
     * @return array<int, array<string, mixed>>
     */
    public function applyCustomersPush(array $customers, User $user): array
    {
        $results = [];

        foreach ($customers as $customer) {
            $uuid = (string) ($customer['uuid'] ?? '');

            if ($uuid === '') {
                $results[] = ['uuid' => null, 'status' => 'erro', 'erro' => 'UUID ausente.'];

                continue;
            }

            $existing = ForcaVendasClienteImport::query()->where('uuid', $uuid)->first();

            if ($existing !== null) {
                $person = $existing->person;

                $results[] = [
                    'uuid' => $uuid,
                    'status' => 'importado',
                    'local_id' => $existing->local_id,
                    'person_id' => $existing->person_id,
                    'codigo' => $person?->codigo,
                    'duplicado' => true,
                ];

                continue;
            }

            try {
                $result = DB::transaction(function () use ($uuid, $customer, $user): array {
                    $nome = trim((string) ($customer['nome_razao'] ?? ''));

                    if ($nome === '') {
                        throw new \RuntimeException('Informe o nome ou razão social do cliente.');
                    }

                    $person = $this->findExistingCustomerByDocument($customer)
                        ?? $this->createCustomerFromApp($customer, $user);

                    $this->syncVisitaDiasFromApp($person, $customer);

                    if ($user->vendedor_id && $person->vendedor_fv_id === null) {
                        $person->update(['vendedor_fv_id' => $user->vendedor_id]);
                    }

                    $import = ForcaVendasClienteImport::query()->create([
                        'uuid' => $uuid,
                        'person_id' => $person->id,
                        'local_id' => isset($customer['local_id']) ? (int) $customer['local_id'] : null,
                        'device_uuid' => $customer['device_uuid'] ?? null,
                        'user_id' => $user->id,
                        'empresa_id' => $user->empresa_id,
                        'received_at' => now(),
                    ]);

                    return [
                        'uuid' => $uuid,
                        'status' => 'importado',
                        'local_id' => $import->local_id,
                        'person_id' => $person->id,
                        'codigo' => $person->codigo,
                    ];
                });

                $results[] = $result;
            } catch (\Throwable $e) {
                $results[] = [
                    'uuid' => $uuid,
                    'status' => 'erro',
                    'local_id' => $customer['local_id'] ?? null,
                    'erro' => $e->getMessage(),
                ];
            }
        }

        return $results;
    }

    /**
     * Atualiza somente o e-mail de um cliente já existente.
     * Outros campos do cadastro não são gravados, mesmo se vierem no payload.
     *
     * @param  array<int, array<string, mixed>>  $updates
     * @return array<int, array<string, mixed>>
     */
    public function applyCustomerEmailUpdates(array $updates, User $user): array
    {
        $results = [];
        $carteira = $this->carteiraVendedorId(
            $user->vendedor_id ? (int) $user->vendedor_id : null,
            $user->empresa_id ? (int) $user->empresa_id : null,
        );

        foreach ($updates as $update) {
            $uuid = (string) ($update['uuid'] ?? '');
            $personId = (int) ($update['person_id'] ?? 0);

            if ($uuid === '' || $personId <= 0) {
                $results[] = [
                    'uuid' => $uuid !== '' ? $uuid : null,
                    'status' => 'erro',
                    'erro' => 'Identificação do cliente ausente.',
                ];

                continue;
            }

            if (! array_key_exists('email', $update)) {
                $results[] = [
                    'uuid' => $uuid,
                    'status' => 'erro',
                    'erro' => 'E-mail ausente.',
                ];

                continue;
            }

            $normalizado = $this->normalizarEmailCliente($update['email']);

            if ($normalizado['erro'] !== null) {
                $results[] = [
                    'uuid' => $uuid,
                    'status' => 'erro',
                    'erro' => $normalizado['erro'],
                ];

                continue;
            }

            $person = Person::query()->whereKey($personId)->where('is_cliente', true)->first();

            if ($person === null) {
                $results[] = [
                    'uuid' => $uuid,
                    'status' => 'erro',
                    'erro' => 'Cliente não encontrado.',
                ];

                continue;
            }

            if ($carteira !== null && (int) $person->vendedor_fv_id !== $carteira) {
                $results[] = [
                    'uuid' => $uuid,
                    'status' => 'erro',
                    'erro' => 'Cliente fora da carteira.',
                ];

                continue;
            }

            $person->forceFill(['email' => $normalizado['email']])->save();

            $results[] = [
                'uuid' => $uuid,
                'status' => 'importado',
                'person_id' => $person->id,
            ];
        }

        return $results;
    }

    /**
     * Vazio limpa o e-mail. Valor preenchido precisa do formato básico.
     *
     * @return array{email: ?string, erro: ?string}
     */
    private function normalizarEmailCliente(mixed $email): array
    {
        if ($email === null) {
            return ['email' => null, 'erro' => null];
        }

        if (! is_string($email)) {
            return ['email' => null, 'erro' => 'E-mail inválido.'];
        }

        $email = trim($email);

        if ($email === '') {
            return ['email' => null, 'erro' => null];
        }

        if (mb_strlen($email) > 255 || preg_match('/^[^\s@]+@[^\s@]+\.[^\s@]+$/u', $email) !== 1) {
            return ['email' => null, 'erro' => 'E-mail inválido.'];
        }

        return ['email' => $email, 'erro' => null];
    }

    /**
     * O WhatsApp do cadastro passou a ser o fone1. App antigo ainda envia a chave whatsapp.
     *
     * @param  array<string, mixed>  $customer
     */
    private function fone1ComWhatsappLegado(array $customer): ?string
    {
        $fone1 = trim((string) ($customer['fone1'] ?? ''));

        if ($fone1 !== '') {
            return $fone1;
        }

        $whatsapp = trim((string) ($customer['whatsapp'] ?? ''));

        return $whatsapp !== '' ? $whatsapp : null;
    }

    /**
     * @param  array<string, mixed>  $customer
     */
    private function findExistingCustomerByDocument(array $customer): ?Person
    {
        $digits = preg_replace('/\D/', '', (string) ($customer['cpf_cnpj'] ?? ''));

        if ($digits === '') {
            return null;
        }

        $person = app(PersonCpfCnpjUnicidade::class)->encontrar($digits);

        if ($person && ! $person->is_cliente) {
            $person->forceFill(['is_cliente' => true])->save();
        }

        return $person;
    }

    /**
     * @param  array<string, mixed>  $customer
     */
    private function createCustomerFromApp(array $customer, User $user): Person
    {
        $cpfCnpj = trim((string) ($customer['cpf_cnpj'] ?? ''));
        $uf = mb_strtoupper(trim((string) ($customer['uf'] ?? 'SC')), 'UTF-8');

        if ($uf === '') {
            $uf = 'SC';
        }

        if ($cpfCnpj !== '') {
            try {
                app(PersonCpfCnpjUnicidade::class)->assertDisponivel($cpfCnpj);
            } catch (PersonDocumentoDuplicadoException $e) {
                if ($e->existente) {
                    if (! $e->existente->is_cliente) {
                        $e->existente->forceFill(['is_cliente' => true])->save();
                    }

                    return $e->existente;
                }

                throw $e;
            }
        }

        return Person::query()->create([
            'codigo' => Person::nextCodigo(),
            'pessoa_tipo' => $this->inferPessoaTipo($cpfCnpj),
            'nome_razao' => mb_strtoupper(trim((string) ($customer['nome_razao'] ?? '')), 'UTF-8'),
            'apelido_fantasia' => mb_strtoupper(trim((string) ($customer['apelido_fantasia'] ?? '')) ?: '') ?: null,
            'cpf_cnpj' => $cpfCnpj !== '' ? $cpfCnpj : null,
            'rg_ie' => ($ie = trim((string) ($customer['rg_ie'] ?? ''))) !== '' ? mb_strtoupper($ie, 'UTF-8') : null,
            'endereco' => trim((string) ($customer['endereco'] ?? '')) ?: null,
            'numero' => trim((string) ($customer['numero'] ?? '')) ?: null,
            'bairro' => trim((string) ($customer['bairro'] ?? '')) ?: null,
            'cidade_nome' => trim((string) ($customer['cidade_nome'] ?? '')) ?: null,
            'uf' => $uf,
            'cep' => trim((string) ($customer['cep'] ?? '')) ?: null,
            'email' => trim((string) ($customer['email'] ?? '')) ?: null,
            'fone1' => $this->fone1ComWhatsappLegado($customer),
            'celular1' => trim((string) ($customer['celular1'] ?? '')) ?: null,
            'limite_credito' => (float) ($customer['limite_credito'] ?? 0),
            'dia_pgto' => isset($customer['dia_pgto']) && $customer['dia_pgto'] !== null && $customer['dia_pgto'] !== ''
                ? (int) $customer['dia_pgto']
                : null,
            'forma_pagamento_id' => isset($customer['forma_pagamento_id']) && $customer['forma_pagamento_id'] !== null && $customer['forma_pagamento_id'] !== ''
                ? (int) $customer['forma_pagamento_id']
                : null,
            'tabela_prazo_id' => isset($customer['tabela_prazo_id']) && $customer['tabela_prazo_id'] !== null && $customer['tabela_prazo_id'] !== ''
                ? (int) $customer['tabela_prazo_id']
                : null,
            'vendedor_fv_id' => $user->vendedor_id,
            'regime_tributario' => 'simples',
            'tipo_contribuinte' => 'nao_contribuinte',
            'is_cliente' => true,
            'ativo' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $customer
     */
    private function syncVisitaDiasFromApp(Person $person, array $customer): void
    {
        if (! Schema::hasTable('person_visita_dias') || ! array_key_exists('visita_dias', $customer)) {
            return;
        }

        $raw = $customer['visita_dias'];
        $dias = collect(is_array($raw) ? $raw : [])
            ->map(fn ($d) => (int) $d)
            ->filter(fn (int $d): bool => array_key_exists($d, PersonVisitaDia::diasLabels()))
            ->unique()
            ->values()
            ->all();

        $existentes = $person->visitaDias()->get()->keyBy('dia_semana');

        foreach ($dias as $dia) {
            if ($existentes->has($dia)) {
                continue;
            }

            $person->visitaDias()->create([
                'dia_semana' => $dia,
                'ordem' => PersonVisitaDia::nextOrdem(
                    $dia,
                    $person->vendedor_fv_id ? (int) $person->vendedor_fv_id : null
                ),
            ]);
        }

        foreach ($existentes as $dia => $visita) {
            if (! in_array((int) $dia, $dias, true)) {
                $visita->delete();
            }
        }
    }

    /**
     * Quando a empresa libera base aberta, o sync de clientes/visitas/financeiro
     * não filtra por carteira (vendedor_fv_id). Histórico/pedidos continuam do vendedor.
     */
    private function carteiraVendedorId(?int $vendedorId, ?int $empresaId): ?int
    {
        if ($vendedorId === null) {
            return null;
        }

        if ($this->vendedoresVeemTodosClientes($empresaId)) {
            return null;
        }

        return $vendedorId;
    }

    private function vendedoresVeemTodosClientes(?int $empresaId): bool
    {
        if ($empresaId === null || $empresaId <= 0) {
            return false;
        }

        if (! Schema::hasColumn('empresas', 'param_forca_vendas_ver_todos_clientes')) {
            return false;
        }

        return (bool) Empresa::query()
            ->whereKey($empresaId)
            ->value('param_forca_vendas_ver_todos_clientes');
    }

    private function alterarPrecoUnitarioPermitido(?int $empresaId): bool
    {
        return EmpresaParametros::forcaVendasAlterarPrecoUnitario($empresaId);
    }

    /**
     * Preço de catálogo/tabela esperado para o item (mesma lógica do app).
     */
    private function precoEsperadoItemApp(
        Product $product,
        float $quantidade,
        ?string $nivel,
        ?int $priceTableId,
        ?int $empresaId,
        ProductTabelaPrecoService $tabSvc,
    ): float {
        $nivelNorm = $tabSvc->normalizarNivel($nivel)
            ?? $tabSvc->nivelDaTabelaId($priceTableId)
            ?? ProductTabelaPrecoService::NIVEL_VAREJO;

        if ($product->usa_tab_preco ?? false) {
            if ($tabSvc->habilitaNivel($product, $nivelNorm)) {
                return $tabSvc->resolvePrecoNivel($product, $nivelNorm, $quantidade, $empresaId);
            }

            $habilitados = $tabSvc->niveisHabilitados($product);

            if ($habilitados !== []) {
                return $tabSvc->resolvePrecoNivel($product, $habilitados[0], $quantidade, $empresaId);
            }
        }

        return $tabSvc->resolvePrecoNivel($product, $nivelNorm, $quantidade, $empresaId);
    }

    private function descontoReaisItemModo(?int $empresaId): string
    {
        return EmpresaParametros::descontoReaisItemModo($empresaId);
    }

    public function impressaoPedidoValorLiquido(?int $empresaId): bool
    {
        if ($empresaId === null || $empresaId <= 0) {
            return false;
        }

        if (! Schema::hasColumn('empresas', 'param_monitor_vendas_imp_valor_liquido')) {
            return false;
        }

        return (bool) Empresa::query()->whereKey($empresaId)->value('param_monitor_vendas_imp_valor_liquido');
    }

    public function impressaoPedidoSemColunaDesconto(?int $empresaId): bool
    {
        if ($empresaId === null || $empresaId <= 0) {
            return true;
        }

        if (! Schema::hasColumn('empresas', 'param_monitor_vendas_imp_sem_coluna_desconto')) {
            return true;
        }

        return (bool) Empresa::query()->whereKey($empresaId)->value('param_monitor_vendas_imp_sem_coluna_desconto');
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<Person>
     */
    private function peopleSignatureQuery(?int $vendedorId)
    {
        $query = Person::query()->where('is_cliente', true);

        if ($vendedorId !== null) {
            $query->where('vendedor_fv_id', $vendedorId);
        }

        return $query;
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<\App\Models\PersonVisitaDia>|null
     */
    private function visitaDiasSignatureQuery(?int $vendedorId)
    {
        if (! Schema::hasTable('person_visita_dias')) {
            return null;
        }

        return PersonVisitaDia::query()
            ->whereHas('person', function ($q) use ($vendedorId): void {
                $q->where('is_cliente', true);

                if ($vendedorId !== null) {
                    $q->where('vendedor_fv_id', $vendedorId);
                }
            });
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<ContaReceber>
     */
    private function financeiroSignatureQuery(?int $vendedorId)
    {
        $query = ContaReceber::query()->where('saldo', '>', 0);

        if ($vendedorId !== null) {
            $query->whereIn('cliente_id', function ($sub) use ($vendedorId): void {
                $sub->select('id')
                    ->from('people')
                    ->where('is_cliente', true)
                    ->where('vendedor_fv_id', $vendedorId);
            });
        }

        return $query;
    }

    private function inferPessoaTipo(?string $cpfCnpj): string
    {
        $digits = preg_replace('/\D/', '', (string) $cpfCnpj);

        return strlen($digits) > 11
            ? Person::PESSOA_JURIDICA
            : Person::PESSOA_FISICA;
    }

    /**
     * Registra visitas sem venda enviadas pelo app (idempotente por UUID).
     *
     * @param  array<int, array<string, mixed>>  $visitas
     * @return array<int, array<string, mixed>>
     */
    public function applyVisitasPush(array $visitas, User $user): array
    {
        $results = [];

        foreach ($visitas as $visita) {
            $uuid = (string) ($visita['uuid'] ?? '');

            if ($uuid === '') {
                $results[] = ['uuid' => null, 'status' => 'erro', 'erro' => 'UUID ausente.'];

                continue;
            }

            $existing = ForcaVendasVisitaSemVenda::query()->where('uuid', $uuid)->first();

            if ($existing !== null) {
                $results[] = [
                    'uuid' => $uuid,
                    'status' => $existing->status,
                    'duplicado' => true,
                ];

                continue;
            }

            try {
                $clienteId = (int) ($visita['cliente_id'] ?? 0);

                if ($clienteId <= 0 || ! Person::query()->whereKey($clienteId)->exists()) {
                    throw new \RuntimeException('Cliente inválido ou não encontrado.');
                }

                $motivo = trim((string) ($visita['motivo'] ?? ''));

                if (mb_strlen($motivo) < 10) {
                    throw new \RuntimeException('Informe o motivo com pelo menos 10 caracteres.');
                }

                $clientCreatedAt = isset($visita['created_at']) ? Carbon::parse($visita['created_at']) : null;

                ForcaVendasVisitaSemVenda::query()->create([
                    'uuid' => $uuid,
                    'device_uuid' => $visita['device_uuid'] ?? null,
                    'user_id' => $user->id,
                    'empresa_id' => $user->empresa_id,
                    'cliente_id' => $clienteId,
                    'vendedor_id' => $user->vendedor_id,
                    'motivo' => $motivo,
                    'latitude' => $visita['latitude'] ?? null,
                    'longitude' => $visita['longitude'] ?? null,
                    'status' => ForcaVendasVisitaSemVenda::STATUS_IMPORTADO,
                    'client_created_at' => $clientCreatedAt,
                    'received_at' => now(),
                ]);

                $results[] = [
                    'uuid' => $uuid,
                    'status' => ForcaVendasVisitaSemVenda::STATUS_IMPORTADO,
                ];
            } catch (\Throwable $e) {
                ForcaVendasVisitaSemVenda::query()->updateOrCreate(
                    ['uuid' => $uuid],
                    [
                        'device_uuid' => $visita['device_uuid'] ?? null,
                        'user_id' => $user->id,
                        'empresa_id' => $user->empresa_id,
                        'cliente_id' => $visita['cliente_id'] ?? null,
                        'vendedor_id' => $user->vendedor_id,
                        'motivo' => trim((string) ($visita['motivo'] ?? '')),
                        'latitude' => $visita['latitude'] ?? null,
                        'longitude' => $visita['longitude'] ?? null,
                        'status' => ForcaVendasVisitaSemVenda::STATUS_ERRO,
                        'erro' => $e->getMessage(),
                        'received_at' => now(),
                    ]
                );

                $results[] = [
                    'uuid' => $uuid,
                    'status' => ForcaVendasVisitaSemVenda::STATUS_ERRO,
                    'erro' => $e->getMessage(),
                ];
            }
        }

        return $results;
    }
}

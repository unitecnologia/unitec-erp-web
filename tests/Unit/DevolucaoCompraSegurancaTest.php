<?php

namespace Tests\Unit;

use App\Filament\Resources\DevolucaoCompraResource\Pages\ListDevolucoesCompra;
use App\Models\Compra;
use App\Models\CompraItem;
use App\Models\ContaPagar;
use App\Models\DevolucaoCompra;
use App\Models\DevolucaoCompraItem;
use App\Models\Empresa;
use App\Models\EstoqueMovimentacao;
use App\Models\Nfe;
use App\Models\Person;
use App\Models\Product;
use App\Support\Erp\Compras\CancelarDevolucaoCompraService;
use App\Support\Erp\Compras\CompraDevolucaoIndicadorService;
use App\Support\Erp\Compras\FinalizarDevolucaoCompraService;
use App\Support\Erp\Compras\GravarDevolucaoCompraService;
use App\Support\Erp\Compras\ReabrirDevolucaoCompraService;
use App\Support\Erp\ErpContext;
use App\Support\Erp\Nfe\NfeDevolucaoCompraService;
use DomainException;
use Livewire\Attributes\Locked;
use ReflectionProperty;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\ForbidDestructiveDatabaseReset;
use Tests\TestCase;

/**
 * Devolução de compra: integridade, concorrência (releitura sob lock) e isolamento por empresa.
 * Roda só em SQLite :memory: com schema mínimo criado aqui (não usa o banco do .env).
 */
class DevolucaoCompraSegurancaTest extends TestCase
{
    private Empresa $empresa;

    private Empresa $outraEmpresa;

    private Person $fornecedor;

    private Product $produto;

    private Compra $compra;

    private CompraItem $item;

    protected function setUp(): void
    {
        parent::setUp();

        ForbidDestructiveDatabaseReset::assertSqliteMemoryOrFail();
        $this->criarSchemaMinimo();
        \App\Support\Erp\ErpSchema::flush();

        $this->empresa = $this->novaEmpresa('DV1');
        $this->outraEmpresa = $this->novaEmpresa('DV2');
        $this->usarEmpresa($this->empresa);

        $this->fornecedor = Person::query()->find(
            DB::table('people')->insertGetId(['nome_razao' => 'FORNECEDOR DEVOLUCAO'])
        );

        $this->produto = $this->novoProduto('DV-A', 10);
        [$this->compra, $this->item] = $this->novaCompra($this->empresa, $this->produto, 10, 5.5);
    }

    protected function tearDown(): void
    {
        ErpContext::clearMemo();

        parent::tearDown();
    }

    public function test_gravar_recalcula_valores_no_servidor(): void
    {
        $dev = $this->gravar([$this->item->id => 4]);

        $this->assertSame(DevolucaoCompra::SITUACAO_ABERTA, $dev->situacao);
        $this->assertSame((int) $this->empresa->id, (int) $dev->empresa_id);
        $this->assertSame((int) $this->fornecedor->id, (int) $dev->fornecedor_id);
        $this->assertSame('FORNECEDOR DEVOLUCAO', $dev->fornecedor_nome);
        $this->assertSame((string) $this->compra->numero, (string) $dev->compra_numero);
        $this->assertSame(22.0, (float) $dev->total);

        $linha = $dev->itens->first();
        $this->assertSame((int) $this->produto->id, (int) $linha->product_id);
        $this->assertSame(5.5, (float) $linha->preco);
        $this->assertSame(22.0, (float) $linha->total);
        $this->assertSame(10.0, (float) $linha->qtd_comprada);
    }

    public function test_gravar_edicao_mantem_item_e_nao_reescreve_situacao(): void
    {
        $dev = $this->gravar([$this->item->id => 4]);
        $itemId = (int) $dev->itens->first()->id;

        $dev = $this->gravar([$this->item->id => 6], $dev->id);

        $this->assertCount(1, $dev->itens);
        $this->assertSame($itemId, (int) $dev->itens->first()->id);
        $this->assertSame(6.0, (float) $dev->itens->first()->qtd);
        $this->assertSame(33.0, (float) $dev->total);
    }

    public function test_gravar_rejeita_item_de_outra_compra(): void
    {
        [, $itemOutra] = $this->novaCompra($this->empresa, $this->produto, 5, 1);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('não pertence à compra de origem');

        $this->gravar([$itemOutra->id => 1]);
    }

    public function test_gravar_rejeita_compra_de_outra_empresa_e_compra_nao_finalizada(): void
    {
        [$compraOutra, $itemOutra] = $this->novaCompra($this->outraEmpresa, $this->produto, 5, 1);

        try {
            $this->gravar([$itemOutra->id => 1], null, (int) $compraOutra->id);
            $this->fail('Compra de outra empresa não pode ser devolvida.');
        } catch (DomainException) {
            $this->assertSame(0, DevolucaoCompra::query()->count());
        }

        $this->compra->update(['status' => Compra::STATUS_ABERTA]);

        $this->expectException(DomainException::class);
        $this->gravar([$this->item->id => 1]);
    }

    public function test_gravar_respeita_saldo_de_devolucoes_finalizadas(): void
    {
        $primeira = $this->gravar([$this->item->id => 8]);
        app(FinalizarDevolucaoCompraService::class)->finalizar($primeira);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('excede o disponível');

        $this->gravar([$this->item->id => 3]);
    }

    public function test_gravar_nao_altera_devolucao_finalizada_nem_cancelada(): void
    {
        $dev = $this->gravar([$this->item->id => 2]);
        $stale = DevolucaoCompra::query()->findOrFail($dev->id);

        app(FinalizarDevolucaoCompraService::class)->finalizar($dev);

        try {
            // Aba antiga ainda achando que a devolução está aberta.
            $this->gravar([$this->item->id => 5], (int) $stale->id);
            $this->fail('Devolução finalizada não pode ser regravada.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Somente devolução aberta', $e->getMessage());
        }

        $this->assertSame(DevolucaoCompra::SITUACAO_FINALIZADA, $stale->fresh()->situacao);
        $this->assertSame(2.0, (float) $stale->fresh()->itens()->first()->qtd);

        $outra = $this->gravar([$this->item->id => 1]);
        app(CancelarDevolucaoCompraService::class)->cancelar((int) $outra->id);

        $this->expectException(DomainException::class);
        $this->gravar([$this->item->id => 1], (int) $outra->id);
    }

    public function test_finalizar_duas_vezes_baixa_estoque_uma_vez(): void
    {
        $dev = $this->gravar([$this->item->id => 4]);
        $copiaObsoleta = DevolucaoCompra::query()->findOrFail($dev->id);

        $service = app(FinalizarDevolucaoCompraService::class);
        $service->finalizar($dev);
        $service->finalizar($copiaObsoleta);

        $this->assertSame(6.0, (float) $this->produto->fresh()->estoque);
        $this->assertSame(
            1,
            EstoqueMovimentacao::query()
                ->where('origem_tipo', 'devolucao_compra')
                ->where('origem_id', $dev->id)
                ->count()
        );
        $this->assertSame(DevolucaoCompra::SITUACAO_FINALIZADA, $dev->fresh()->situacao);
    }

    public function test_finalizar_rejeita_compra_nao_finalizada_item_sem_vinculo_e_outra_empresa(): void
    {
        $service = app(FinalizarDevolucaoCompraService::class);

        $dev = $this->gravar([$this->item->id => 2]);
        $this->compra->update(['status' => Compra::STATUS_ABERTA]);

        try {
            $service->finalizar($dev);
            $this->fail('Compra não finalizada não pode ser devolvida.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('compra finalizada', $e->getMessage());
        }

        $this->compra->update(['status' => Compra::STATUS_FECHADA]);

        // Item de outra compra injetado direto no banco (dado adulterado/legado).
        [, $itemOutra] = $this->novaCompra($this->empresa, $this->produto, 5, 1);
        DevolucaoCompraItem::query()->where('devolucao_compra_id', $dev->id)->update(['compra_item_id' => $itemOutra->id]);

        try {
            $service->finalizar($dev);
            $this->fail('Item de outra compra não pode ser finalizado.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('não pertence à compra de origem', $e->getMessage());
        }

        DevolucaoCompraItem::query()->where('devolucao_compra_id', $dev->id)->update(['compra_item_id' => null]);

        try {
            $service->finalizar($dev);
            $this->fail('Item sem vínculo não pode ser finalizado.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('vínculo', $e->getMessage());
        }

        $this->assertSame(10.0, (float) $this->produto->fresh()->estoque);

        $this->usarEmpresa($this->outraEmpresa);
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('não encontrada');
        $service->finalizar($dev);
    }

    public function test_cancelar_so_aberta_e_da_empresa_atual(): void
    {
        $aberta = $this->gravar([$this->item->id => 1]);

        $this->usarEmpresa($this->outraEmpresa);
        try {
            app(CancelarDevolucaoCompraService::class)->cancelar((int) $aberta->id);
            $this->fail('Devolução de outra empresa não pode ser cancelada.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('não encontrada', $e->getMessage());
        }

        $this->usarEmpresa($this->empresa);
        $cancelada = app(CancelarDevolucaoCompraService::class)->cancelar((int) $aberta->id);
        $this->assertSame(DevolucaoCompra::SITUACAO_CANCELADA, $cancelada->situacao);

        $outra = $this->gravar([$this->item->id => 1]);
        app(FinalizarDevolucaoCompraService::class)->finalizar($outra);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('finalizada');
        app(CancelarDevolucaoCompraService::class)->cancelar((int) $outra->id);
    }

    public function test_reabrir_estorna_uma_vez_e_segunda_reabertura_falha(): void
    {
        $dev = $this->gravar([$this->item->id => 4]);
        app(FinalizarDevolucaoCompraService::class)->finalizar($dev);
        $this->assertSame(6.0, (float) $this->produto->fresh()->estoque);

        $copiaObsoleta = DevolucaoCompra::query()->findOrFail($dev->id);
        $reabrir = app(ReabrirDevolucaoCompraService::class);
        $reabrir->reabrir($dev->fresh());

        $this->assertSame(10.0, (float) $this->produto->fresh()->estoque);
        $this->assertSame(DevolucaoCompra::SITUACAO_ABERTA, $dev->fresh()->situacao);

        $this->expectException(DomainException::class);
        $reabrir->reabrir($copiaObsoleta);
    }

    public function test_compras_elegiveis_somente_fechadas_da_empresa_com_saldo(): void
    {
        $this->novaCompra($this->outraEmpresa, $this->produto, 5, 1);
        [$aberta] = $this->novaCompra($this->empresa, $this->produto, 5, 1);
        $aberta->update(['status' => Compra::STATUS_ABERTA]);

        $ids = app(CompraDevolucaoIndicadorService::class)
            ->queryComprasElegiveis((int) $this->empresa->id)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $this->assertSame([(int) $this->compra->id], $ids);

        $total = $this->gravar([$this->item->id => 10]);
        app(FinalizarDevolucaoCompraService::class)->finalizar($total);

        $this->assertSame(
            [],
            app(CompraDevolucaoIndicadorService::class)
                ->queryComprasElegiveis((int) $this->empresa->id)
                ->pluck('id')
                ->all()
        );
    }

    public function test_numeracao_sequencial_global_sem_repetir_e_acima_do_maior_existente(): void
    {
        // Número já existente (ex.: importado) mais alto que a sequência: próximo = max + 1.
        DB::table('devolucoes_compra')->insert([
            'empresa_id' => $this->outraEmpresa->id,
            'numero' => '41',
            'situacao' => DevolucaoCompra::SITUACAO_CANCELADA,
        ]);

        $a = $this->gravar([$this->item->id => 1]);
        $b = $this->gravar([$this->item->id => 1]);

        $this->assertSame('42', $a->numero);
        $this->assertSame('43', $b->numero);

        // Apagar o último não faz a numeração voltar (a sequência guarda o último reservado).
        DevolucaoCompra::query()->whereKey($b->id)->delete();
        $this->assertSame('44', $this->gravar([$this->item->id => 1])->numero);

        $this->assertSame(
            44,
            (int) DB::table('venda_numero_sequencias')->where('chave', DevolucaoCompra::SEQUENCIA_CHAVE)->value('ultimo_numero')
        );
    }

    public function test_numero_da_compra_vem_do_registro_original(): void
    {
        $dev = $this->gravar([$this->item->id => 1]);

        $this->assertSame((int) $this->compra->id, (int) $dev->compra_id);
        $this->assertSame((string) $this->compra->numero, (string) $dev->compra_numero);
    }

    public function test_devolucao_migrada_do_legado_sem_vinculo_finaliza_sem_alterar_itens_e_nao_e_regravada(): void
    {
        $legada = DevolucaoCompra::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo_legado' => 77,
            'numero' => '5',
            'situacao' => DevolucaoCompra::SITUACAO_ABERTA,
            'compra_id' => $this->compra->id,
            'compra_numero' => $this->compra->numero,
            'total' => 11,
        ]);
        $legada->itens()->create([
            'item' => 1,
            'product_id' => $this->produto->id,
            'compra_item_id' => null,
            'qtd' => 2,
            'preco' => 5.5,
            'total' => 11,
        ]);

        try {
            $this->gravar([$this->item->id => 1], (int) $legada->id);
            $this->fail('Devolução com itens sem vínculo não pode ser regravada.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('sem vínculo', $e->getMessage());
        }

        $this->assertSame(1, $legada->itens()->count());
        $this->assertNull($legada->itens()->first()->compra_item_id);

        app(FinalizarDevolucaoCompraService::class)->finalizar($legada);

        $this->assertSame(DevolucaoCompra::SITUACAO_FINALIZADA, $legada->fresh()->situacao);
        $this->assertSame(8.0, (float) $this->produto->fresh()->estoque);
        $this->assertNull($legada->itens()->first()->compra_item_id);
    }

    public function test_estado_de_negocio_do_lancamento_e_locked(): void
    {
        foreach ([
            'lancamentoId', 'formCompraId', 'formFornecedorId', 'formEmpresaId', 'formEmpresa',
            'formFornecedor', 'formSituacao', 'formItens', 'formTotal',
            'compraLookupResults', 'compraSelecionarResults', 'compraSelecionarTotal', 'notaOriginalId',
        ] as $propriedade) {
            $atributos = (new ReflectionProperty(ListDevolucoesCompra::class, $propriedade))
                ->getAttributes(Locked::class);

            $this->assertNotEmpty($atributos, "{$propriedade} deve ser #[Locked].");
        }
    }

    // ------------------------------------------------------------ estoque (A4 / M4)

    public function test_baixa_usa_o_deposito_da_entrada_original_e_reabrir_estorna_no_mesmo_deposito(): void
    {
        $depA = $this->novoDeposito('1');
        $depB = $this->novoDeposito('2');
        $this->limparEntradas($this->compra);
        $this->registrarEntrada($this->compra, $this->produto, 10, $depB);

        $dev = $this->gravar([$this->item->id => 4]);
        app(FinalizarDevolucaoCompraService::class)->finalizar($dev);

        $baixa = $this->movimentosDaDevolucao($dev, EstoqueMovimentacao::TIPO_DEVOLUCAO_COMPRA);
        $this->assertCount(1, $baixa);
        $this->assertSame($depB, (int) $baixa[0]->estoque_id);
        $this->assertSame(6.0, (float) $this->produto->fresh()->estoque);

        // Um depósito novo "antes" do original não pode desviar o estorno.
        DB::table('estoques')->where('id', $depA)->update(['codigo' => '0']);

        app(ReabrirDevolucaoCompraService::class)->reabrir($dev->fresh());

        $estorno = $this->movimentosDaDevolucao($dev, EstoqueMovimentacao::TIPO_CANCELAMENTO_ESTORNO);
        $this->assertCount(1, $estorno);
        $this->assertSame($depB, (int) $estorno[0]->estoque_id);
        $this->assertSame(4.0, (float) $estorno[0]->quantidade);
        $this->assertSame(10.0, (float) $this->produto->fresh()->estoque);
    }

    public function test_ciclo_finalizar_reabrir_finalizar_reabrir_nao_acumula_movimento(): void
    {
        $dep = $this->novoDeposito('1');
        $this->limparEntradas($this->compra);
        $this->registrarEntrada($this->compra, $this->produto, 10, $dep);

        $dev = $this->gravar([$this->item->id => 3]);
        $finalizar = app(FinalizarDevolucaoCompraService::class);
        $reabrir = app(ReabrirDevolucaoCompraService::class);

        $finalizar->finalizar($dev);
        $reabrir->reabrir($dev->fresh());
        $finalizar->finalizar($dev->fresh());
        $this->assertSame(7.0, (float) $this->produto->fresh()->estoque);

        $reabrir->reabrir($dev->fresh());
        $this->assertSame(10.0, (float) $this->produto->fresh()->estoque);
        $this->assertSame(DevolucaoCompra::SITUACAO_ABERTA, $dev->fresh()->situacao);
    }

    public function test_compra_sem_entrada_de_estoque_nao_baixa_e_reabre_normalmente(): void
    {
        $this->limparEntradas($this->compra);
        $this->registrarLogFinalizacaoCompra($this->compra, ['gera_estoque' => false]);

        $dev = $this->gravar([$this->item->id => 4]);
        app(FinalizarDevolucaoCompraService::class)->finalizar($dev);

        $resumo = \App\Models\ErpOperacaoLog::query()->where('operacao', 'FINALIZAR_DEVOLUCAO_COMPRA')->value('resumo');
        $this->assertStringContainsString('sem movimenta', (string) $resumo);
        $this->assertStringNotContainsString('baixa de estoque', (string) $resumo);

        $this->assertSame(DevolucaoCompra::SITUACAO_FINALIZADA, $dev->fresh()->situacao);
        $this->assertSame(10.0, (float) $this->produto->fresh()->estoque);
        $this->assertSame(0, EstoqueMovimentacao::query()->where('origem_tipo', 'devolucao_compra')->count());

        app(ReabrirDevolucaoCompraService::class)->reabrir($dev->fresh());

        $this->assertSame(DevolucaoCompra::SITUACAO_ABERTA, $dev->fresh()->situacao);
        $this->assertSame(10.0, (float) $this->produto->fresh()->estoque);
        $this->assertSame(0, EstoqueMovimentacao::query()->where('origem_tipo', 'devolucao_compra')->count());
    }

    public function test_sem_historico_com_varios_depositos_bloqueia_sem_movimentar(): void
    {
        $this->novoDeposito('1');
        $this->novoDeposito('2');
        $this->semHistoricoMasAnteriorAoExtrato($this->compra);

        $dev = $this->gravar([$this->item->id => 4]);

        try {
            app(FinalizarDevolucaoCompraService::class)->finalizar($dev);
            $this->fail('Depósito ambíguo não pode ser baixado automaticamente.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('mais de um depósito ativo', $e->getMessage());
        }

        $this->assertSame(DevolucaoCompra::SITUACAO_ABERTA, $dev->fresh()->situacao);
        $this->assertSame(10.0, (float) $this->produto->fresh()->estoque);
        $this->assertSame(0, EstoqueMovimentacao::query()->where('origem_tipo', 'devolucao_compra')->count());
    }

    public function test_sem_historico_com_deposito_unico_baixa_nele(): void
    {
        $dep = $this->novoDeposito('1');
        $this->semHistoricoMasAnteriorAoExtrato($this->compra);

        $dev = $this->gravar([$this->item->id => 4]);
        app(FinalizarDevolucaoCompraService::class)->finalizar($dev);

        $baixa = $this->movimentosDaDevolucao($dev, EstoqueMovimentacao::TIPO_DEVOLUCAO_COMPRA);
        $this->assertSame($dep, (int) $baixa[0]->estoque_id);
        $this->assertSame(6.0, (float) $this->produto->fresh()->estoque);
    }

    public function test_entrada_em_mais_de_um_deposito_ou_produto_sem_entrada_bloqueia(): void
    {
        $depA = $this->novoDeposito('1');
        $depB = $this->novoDeposito('2');
        $this->limparEntradas($this->compra);
        $this->registrarEntrada($this->compra, $this->produto, 6, $depA);
        $this->registrarEntrada($this->compra, $this->produto, 4, $depB);

        $dev = $this->gravar([$this->item->id => 2]);

        try {
            app(FinalizarDevolucaoCompraService::class)->finalizar($dev);
            $this->fail('Entrada em dois depósitos é ambígua.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('mais de um depósito', $e->getMessage());
        }

        $this->assertSame(10.0, (float) $this->produto->fresh()->estoque);

        // Compra com entrada só de outro produto: este produto não tem entrada comprovada.
        $outro = $this->novoProduto('DV-B', 5);
        [$compra2, $item2] = $this->novaCompra($this->empresa, $this->produto, 3, 2);
        $this->limparEntradas($compra2);
        $this->registrarEntrada($compra2, $outro, 3, $depA);

        $dev2 = app(GravarDevolucaoCompraService::class)->gravar(
            null,
            (int) $compra2->id,
            [$item2->id => 1],
            ['data' => '2026-12-14', 'observacoes' => 'T', 'troca_em_garantia' => false],
            ErpContext::currentEmpresaId(),
            null,
        );

        try {
            app(FinalizarDevolucaoCompraService::class)->finalizar($dev2);
            $this->fail('Produto sem entrada na compra não pode ser baixado.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('não possui entrada de estoque', $e->getMessage());
        }

        $this->assertSame(10.0, (float) $this->produto->fresh()->estoque);
    }

    public function test_migrada_finalizada_sem_movimento_nao_reabre_nem_estorna(): void
    {
        $legada = $this->devolucaoLegada(DevolucaoCompra::SITUACAO_FINALIZADA, 2);

        try {
            app(ReabrirDevolucaoCompraService::class)->reabrir($legada);
            $this->fail('Migrada sem histórico não pode estornar estoque.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('migrada do sistema legado', $e->getMessage());
        }

        $this->assertSame(DevolucaoCompra::SITUACAO_FINALIZADA, $legada->fresh()->situacao);
        $this->assertSame(10.0, (float) $this->produto->fresh()->estoque);
        $this->assertSame(0, EstoqueMovimentacao::query()->where('origem_tipo', 'devolucao_compra')->count());
    }

    public function test_migrada_aberta_finaliza_no_web_e_reabre_com_estorno_exato(): void
    {
        $legada = $this->devolucaoLegada(DevolucaoCompra::SITUACAO_ABERTA, 2);

        app(FinalizarDevolucaoCompraService::class)->finalizar($legada);
        $this->assertSame(8.0, (float) $this->produto->fresh()->estoque);

        app(ReabrirDevolucaoCompraService::class)->reabrir($legada->fresh());
        $this->assertSame(10.0, (float) $this->produto->fresh()->estoque);
        $this->assertNull($legada->itens()->first()->compra_item_id);
    }

    public function test_migrada_sem_vinculo_valida_produto_e_saldo_contra_a_compra(): void
    {
        $legada = $this->devolucaoLegada(DevolucaoCompra::SITUACAO_ABERTA, 11);

        try {
            app(FinalizarDevolucaoCompraService::class)->finalizar($legada);
            $this->fail('Quantidade acima do comprado não pode ser baixada.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('excede o disponível', $e->getMessage());
        }

        $outro = $this->novoProduto('DV-X', 5);
        $legada->itens()->update(['product_id' => $outro->id, 'qtd' => 1]);

        try {
            app(FinalizarDevolucaoCompraService::class)->finalizar($legada->fresh());
            $this->fail('Produto fora da compra não pode ser baixado.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('não consta na compra de origem', $e->getMessage());
        }

        $this->assertSame(10.0, (float) $this->produto->fresh()->estoque);
        $this->assertSame(5.0, (float) $outro->fresh()->estoque);
        $this->assertSame(0, EstoqueMovimentacao::query()->where('origem_tipo', 'devolucao_compra')->count());
    }

    public function test_sem_registro_da_entrada_so_baixa_com_prova_de_compra_anterior_ao_extrato(): void
    {
        // Compra do web sem entrada e sem log: nada prova que o estoque entrou.
        $this->limparEntradas($this->compra);
        $this->novaCompra($this->empresa, $this->produto, 1, 1); // garante linhas no extrato (início do histórico = agora)
        $dev = $this->gravar([$this->item->id => 4]);

        try {
            app(FinalizarDevolucaoCompraService::class)->finalizar($dev);
            $this->fail('Sem prova de entrada não pode baixar.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Não há registro da entrada', $e->getMessage());
        }

        // Log posterior ao início do extrato e ainda sem entrada: inconsistente, bloqueia.
        $this->registrarLogFinalizacaoCompra($this->compra, ['gera_estoque' => true], '2999-01-01 00:00:00');
        try {
            app(FinalizarDevolucaoCompraService::class)->finalizar($dev->fresh());
            $this->fail('Log posterior ao extrato sem entrada deve bloquear.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Não há registro da entrada', $e->getMessage());
        }

        $this->assertSame(10.0, (float) $this->produto->fresh()->estoque);

        // Compra migrada do legado (sem log): aceita com depósito único e saldo suficiente.
        $this->compra->update(['codigo_legado' => 55]);
        app(FinalizarDevolucaoCompraService::class)->finalizar($dev->fresh());
        $this->assertSame(6.0, (float) $this->produto->fresh()->estoque);
    }

    public function test_sem_historico_nao_baixa_acima_do_saldo_atual(): void
    {
        $this->compra->update(['codigo_legado' => 55]);
        $this->limparEntradas($this->compra);
        DB::table('products')->where('id', $this->produto->id)->update(['estoque' => 1]);

        $dev = $this->gravar([$this->item->id => 4]);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('estoque atual');
        app(FinalizarDevolucaoCompraService::class)->finalizar($dev);
    }

    // ------------------------------------------------------------ financeiro (A4)

    public function test_abate_contas_em_aberto_por_vencimento_crescente_ate_o_valor_da_devolucao(): void
    {
        $tardia = $this->novaConta($this->compra, 30, '2026-12-20');
        $cedo = $this->novaConta($this->compra, 30, '2026-12-10');

        $dev = $this->gravar([$this->item->id => 4]); // 22,00
        $service = app(FinalizarDevolucaoCompraService::class);
        $service->finalizar($dev);

        $this->assertSame(8.0, (float) $cedo->fresh()->valor);
        $this->assertSame(8.0, (float) $cedo->fresh()->saldo);
        $this->assertSame(30.0, (float) $tardia->fresh()->saldo);
        $this->assertStringContainsString('Abatido nas contas a pagar: R$ 22,00', $service->descricaoResultado());
        $this->assertStringNotContainsString('A acertar', $service->descricaoResultado());
    }

    public function test_nunca_abate_acima_do_saldo_e_informa_o_valor_a_acertar(): void
    {
        $parcial = $this->novaConta($this->compra, 40, '2026-12-10', 25); // saldo 15
        $outra = $this->novaConta($this->compra, 20, '2026-12-15');        // saldo 20

        $dev = $this->gravar([$this->item->id => 8]); // 44,00
        $service = app(FinalizarDevolucaoCompraService::class);
        $service->finalizar($dev);

        $this->assertSame(25.0, (float) $parcial->fresh()->valor);
        $this->assertSame(25.0, (float) $parcial->fresh()->valor_pago);
        $this->assertSame(0.0, (float) $parcial->fresh()->saldo);
        $this->assertSame(0.0, (float) $outra->fresh()->saldo);
        $this->assertStringContainsString('A acertar com o fornecedor: R$ 9,00', $service->descricaoResultado());

        $log = \App\Models\ErpOperacaoLog::query()->where('operacao', 'FINALIZAR_DEVOLUCAO_COMPRA')->first();
        $this->assertSame(9.0, (float) $log->detalhes['financeiro']['a_acertar']);
        $this->assertCount(2, $log->detalhes['financeiro']['abatimentos']);
    }

    public function test_compra_a_vista_ou_sem_titulo_so_informa_valor_a_acertar_sem_caixa(): void
    {
        $dev = $this->gravar([$this->item->id => 4]);
        $service = app(FinalizarDevolucaoCompraService::class);
        $service->finalizar($dev);

        $this->assertStringContainsString('A acertar com o fornecedor: R$ 22,00', $service->descricaoResultado());
        $this->assertSame(0, DB::table('contas_pagar')->count());
    }

    public function test_respeita_gerar_financeiro_falso_e_troca_em_garantia(): void
    {
        $conta = $this->novaConta($this->compra, 30, '2026-12-10');
        $this->registrarLogFinalizacaoCompra($this->compra, ['gera_estoque' => true, 'gerar_financeiro' => false]);

        $dev = $this->gravar([$this->item->id => 2]);
        $service = app(FinalizarDevolucaoCompraService::class);
        $service->finalizar($dev);

        $this->assertSame(30.0, (float) $conta->fresh()->saldo);
        $this->assertSame(8.0, (float) $this->produto->fresh()->estoque);
        $this->assertStringNotContainsString('acertar', $service->descricaoResultado());

        // Troca em garantia: compra com financeiro, mas nada é movimentado nele.
        DB::table('erp_operacao_logs')->delete();
        $troca = $this->gravar([$this->item->id => 2]);
        $troca->update(['troca_em_garantia' => true]);
        app(FinalizarDevolucaoCompraService::class)->finalizar($troca->fresh());

        $this->assertSame(30.0, (float) $conta->fresh()->saldo);
        $this->assertSame(6.0, (float) $this->produto->fresh()->estoque);
    }

    public function test_reabrir_reverte_exatamente_o_abatimento_preservando_pagamento_posterior(): void
    {
        $conta = $this->novaConta($this->compra, 30, '2026-12-10');

        $dev = $this->gravar([$this->item->id => 4]); // abate 22 -> valor 8
        app(FinalizarDevolucaoCompraService::class)->finalizar($dev);
        $this->assertSame(8.0, (float) $conta->fresh()->valor);

        // Pagamento posterior da parte restante.
        $c = $conta->fresh();
        $c->valor_pago = 8;
        $c->save();
        $this->assertSame(0.0, (float) $conta->fresh()->saldo);

        $reabrir = app(ReabrirDevolucaoCompraService::class);
        $reabrir->reabrir($dev->fresh());

        $this->assertSame(30.0, (float) $conta->fresh()->valor);
        $this->assertSame(8.0, (float) $conta->fresh()->valor_pago);
        $this->assertSame(22.0, (float) $conta->fresh()->saldo);
        $this->assertStringContainsString('R$ 22,00', $reabrir->descricaoResultado());

        // Nova finalização abate de novo (uma vez só) e a segunda reabertura reverte só ela.
        app(FinalizarDevolucaoCompraService::class)->finalizar($dev->fresh());
        $this->assertSame(8.0, (float) $conta->fresh()->valor);
        $reabrir->reabrir($dev->fresh());
        $this->assertSame(30.0, (float) $conta->fresh()->valor);
    }

    public function test_finalizar_duas_vezes_nao_abate_duas_vezes(): void
    {
        $conta = $this->novaConta($this->compra, 100, '2026-12-10');

        $dev = $this->gravar([$this->item->id => 4]);
        $copia = DevolucaoCompra::query()->findOrFail($dev->id);
        $service = app(FinalizarDevolucaoCompraService::class);
        $service->finalizar($dev);
        $service->finalizar($copia);

        $this->assertSame(78.0, (float) $conta->fresh()->valor);
    }

    public function test_reabrir_bloqueia_titulo_inconsistente_sem_desfazer_nada_pela_metade(): void
    {
        $conta = $this->novaConta($this->compra, 30, '2026-12-10');

        $dev = $this->gravar([$this->item->id => 4]);
        app(FinalizarDevolucaoCompraService::class)->finalizar($dev);

        // Título excluído depois do abatimento.
        DB::table('contas_pagar')->where('id', $conta->id)->delete();

        try {
            app(ReabrirDevolucaoCompraService::class)->reabrir($dev->fresh());
            $this->fail('Título inexistente deve bloquear a reabertura.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('não existe mais', $e->getMessage());
        }

        $this->assertSame(DevolucaoCompra::SITUACAO_FINALIZADA, $dev->fresh()->situacao);
        $this->assertSame(6.0, (float) $this->produto->fresh()->estoque);

        // Título que mudou de compra.
        $outraCompra = $this->novaCompra($this->empresa, $this->produto, 1, 1)[0];
        $nova = $this->novaConta($this->compra, 30, '2026-12-10');
        $dev2 = $this->gravar([$this->item->id => 1]);
        app(FinalizarDevolucaoCompraService::class)->finalizar($dev2);
        DB::table('contas_pagar')->where('id', $nova->id)->update(['compra_id' => $outraCompra->id]);

        try {
            app(ReabrirDevolucaoCompraService::class)->reabrir($dev2->fresh());
            $this->fail('Título de outra compra deve bloquear.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('não pertence mais à compra', $e->getMessage());
        }

        $this->assertSame(DevolucaoCompra::SITUACAO_FINALIZADA, $dev2->fresh()->situacao);
    }

    public function test_financeiro_isola_titulos_de_outra_empresa(): void
    {
        $outra = $this->novaConta($this->compra, 30, '2026-12-10');
        DB::table('contas_pagar')->where('id', $outra->id)->update(['empresa_id' => $this->outraEmpresa->id]);

        $dev = $this->gravar([$this->item->id => 4]);
        $service = app(FinalizarDevolucaoCompraService::class);
        $service->finalizar($dev);

        $this->assertSame(30.0, (float) $outra->fresh()->saldo);
        $this->assertStringContainsString('A acertar com o fornecedor: R$ 22,00', $service->descricaoResultado());
    }

    // ------------------------------------------------------------------ helpers

    // ------------------------------------------------------------ M3 / M5 / M6 / M7

    public function test_precisao_nota_com_4_casas_nao_deixa_residuo_devolvivel(): void
    {
        $notaId = DB::table('nota_fornecedor_itens')->insertGetId(['quantidade' => 10.0005, 'fiscal_snapshot' => null]);
        $this->item->update(['nota_fornecedor_item_id' => $notaId]);

        try {
            $this->gravar([$this->item->id => 10.001]);
            $this->fail('10,001 excede o devolvível (10,000).');
        } catch (DomainException $e) {
            $this->assertStringContainsString('excede o disponível', $e->getMessage());
        }

        $dev = $this->gravar([$this->item->id => 10]);
        app(FinalizarDevolucaoCompraService::class)->finalizar($dev);

        $fiscal = new \App\Support\Erp\NotaFornecedor\NotaFornecedorDevolucaoFiscalService();
        $this->assertSame(0.0, $fiscal->quantidadeDevolvivel($this->item->fresh()));
        $this->assertFalse(app(CompraDevolucaoIndicadorService::class)->compraTemQuantidadeDevolvivel((int) $this->compra->id));
        $ids = app(CompraDevolucaoIndicadorService::class)
            ->aplicarFiltroComQuantidadeDevolvivel(
                app(CompraDevolucaoIndicadorService::class)->queryComprasElegiveis((int) $this->empresa->id)
            )
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
        $this->assertNotContains((int) $this->compra->id, $ids);

        $this->expectException(DomainException::class);
        $this->gravar([$this->item->id => 0.001]);
    }

    public function test_avisa_outras_devolucoes_abertas_do_mesmo_item_sem_reservar_quantidade(): void
    {
        $servico = app(GravarDevolucaoCompraService::class);
        $primeira = $servico->gravar(null, (int) $this->compra->id, [$this->item->id => 4], ['data' => '2026-12-14', 'troca_em_garantia' => false], (int) $this->empresa->id, null);
        $this->assertSame([], $servico->avisos(), 'A primeira devolução não tem com quem conflitar.');

        $servico = app(GravarDevolucaoCompraService::class);
        $servico->gravar(null, (int) $this->compra->id, [$this->item->id => 3], ['data' => '2026-12-14', 'troca_em_garantia' => false], (int) $this->empresa->id, null);
        $this->assertCount(1, $servico->avisos());
        $this->assertStringContainsString('outras devoluções abertas', $servico->avisos()[0]);
        $this->assertStringContainsString('#'.ltrim((string) $primeira->numero, '0'), $servico->avisos()[0]);
        $this->assertStringNotContainsString('excedem', $servico->avisos()[0]);

        $servico = app(GravarDevolucaoCompraService::class);
        $servico->gravar(null, (int) $this->compra->id, [$this->item->id => 5], ['data' => '2026-12-14', 'troca_em_garantia' => false], (int) $this->empresa->id, null);
        $this->assertStringContainsString('excedem', $servico->avisos()[0]);

        // Sem reserva: o saldo só é consumido na finalização.
        app(FinalizarDevolucaoCompraService::class)->finalizar($primeira);
        $this->assertSame(6.0, (float) $this->produto->fresh()->estoque);
    }

    public function test_nfe_nao_ignora_item_sem_produto_ou_sem_vinculo_com_a_compra(): void
    {
        $dev = $this->gravar([$this->item->id => 4]);
        $nfe = app(NfeDevolucaoCompraService::class);
        $nfe->validarItens(DevolucaoCompra::query()->find($dev->id));
        $this->addToAssertionCount(1);

        DevolucaoCompraItem::query()->where('devolucao_compra_id', $dev->id)->update(['compra_item_id' => null]);

        try {
            $nfe->validarItens(DevolucaoCompra::query()->find($dev->id));
            $this->fail('Item sem vínculo com a compra não pode sumir da NF-e.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('vínculo com a compra de origem', $e->getMessage());
        }

        DevolucaoCompraItem::query()->where('devolucao_compra_id', $dev->id)
            ->update(['compra_item_id' => $this->item->id, 'product_id' => null]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('produto vinculado');
        $nfe->validarItens(DevolucaoCompra::query()->find($dev->id));
    }

    /**
     * @return array{0: DevolucaoCompra, 1: int}
     */
    private function devolucaoFinalizadaComRascunho(array $extraNfe = [], array $eventos = ['criada', 'editada'], int $qtd = 4): array
    {
        $dev = $this->gravar([$this->item->id => $qtd]);
        app(FinalizarDevolucaoCompraService::class)->finalizar($dev);

        $nfeId = DB::table('nfes')->insertGetId(array_merge([
            'empresa_id' => $this->empresa->id, 'devolucao_compra_id' => $dev->id, 'numero' => '000048',
            'serie' => '1', 'status' => Nfe::STATUS_ABERTA, 'situacao' => Nfe::SITUACAO_ABERTA,
            'finalidade' => 'devolucao', 'cliente_id' => $this->fornecedor->id, 'total' => 22, 'subtotal' => 22,
        ], $extraNfe));
        DB::table('nfe_itens')->insert([
            'nfe_id' => $nfeId, 'item' => 1, 'product_id' => $this->produto->id, 'quantidade' => 4,
            'valor_unitario' => 5.5, 'total' => 22,
        ]);

        foreach ($eventos as $tipo) {
            DB::table('nfe_eventos')->insert(['nfe_id' => $nfeId, 'tipo' => $tipo, 'titulo' => $tipo, 'created_at' => now()]);
        }

        return [$dev, $nfeId];
    }

    public function test_reabrir_descarta_rascunho_nunca_transmitido_localmente_sem_sefaz_e_desvincula(): void
    {
        [$dev, $nfeId] = $this->devolucaoFinalizadaComRascunho();
        $this->assertSame(6.0, (float) $this->produto->fresh()->estoque);

        $reabrir = app(ReabrirDevolucaoCompraService::class);
        $reaberta = $reabrir->reabrir($dev->fresh());

        // Local: sem SEFAZ/certificado (a empresa de teste nem tem fiscal).
        // Descartada: some das consultas, mas guarda empresa/série/número/histórico.
        $this->assertNull(Nfe::query()->find($nfeId), 'Não aparece em listagem/Monitor/busca por id.');
        $this->assertSame(0, Nfe::query()->count());
        $this->assertSame(0, Nfe::query()->where('status', Nfe::STATUS_ABERTA)->count());

        $nfe = Nfe::query()->withoutGlobalScope(Nfe::ESCOPO_SEM_DESCARTADAS)->find($nfeId);
        $this->assertNull($nfe->devolucao_compra_id);
        $this->assertSame(Nfe::STATUS_DESCARTADA, $nfe->status);
        $this->assertSame('000048', $nfe->numero, 'A numeração fiscal é preservada.');
        $this->assertSame('1', $nfe->serie);
        $this->assertSame((int) $this->empresa->id, (int) $nfe->empresa_id);
        $this->assertSame(0, DB::table('nfe_itens')->where('nfe_id', $nfeId)->count());
        $this->assertSame(0.0, (float) $nfe->total);
        $this->assertNull($nfe->cliente_id);
        $this->assertSame(3, DB::table('nfe_eventos')->where('nfe_id', $nfeId)->count(), 'Histórico preservado + evento do descarte.');
        $this->assertSame(0, DB::table('nfe_eventos')->where('nfe_id', $nfeId)->where('tipo', 'inutilizada')->count());

        // Nunca transmite nem edita, mesmo se alguém chegar ao registro.
        try {
            (new \App\Support\Fiscal\NfeEmissionService())->transmitir($nfe, $this->empresa);
            $this->fail('NF-e descartada não pode ser transmitida.');
        } catch (\Unitec\FiscalEngine\Exception\FiscalEngineException $e) {
            $this->assertStringContainsString('Somente NF-e aberta', $e->getMessage());
        }

        // Inutilização posterior da faixa (rotina existente) marca a descartada como inutilizada.
        $marcadas = (new \App\Support\Fiscal\NfeInutilizacaoService())
            ->marcarNotasLocaisInutilizadas($this->empresa, 1, 48, 48);
        $this->assertSame(1, $marcadas);
        $this->assertSame(Nfe::STATUS_INUTILIZADA, Nfe::query()->find($nfeId)->status);

        // Coluna Nº NF-e (relação nfe) fica vazia.
        $this->assertNull(DevolucaoCompra::query()->with('nfe')->find($dev->id)->nfe);

        // Estoque estornado e devolução aberta.
        $this->assertSame(DevolucaoCompra::SITUACAO_ABERTA, $reaberta->situacao);
        $this->assertSame(10.0, (float) $this->produto->fresh()->estoque);

        $this->assertStringContainsString('NF-e em rascunho (nº 48) descartada', $reabrir->descricaoResultado());

        $log = \App\Models\ErpOperacaoLog::query()->where('operacao', 'REABRIR_DEVOLUCAO_COMPRA')->first();
        $this->assertSame($nfeId, (int) $log->detalhes['nfe_descartadas'][0]['id']);

        // Nova NF-e pode ser gerada depois: nada impeditivo ficou vinculado.
        $this->assertFalse(app(NfeDevolucaoCompraService::class)->temNfeImpeditiva($reaberta));
    }

    public function test_cancelar_devolucao_aplica_a_mesma_regra_de_descarte_e_bloqueio(): void
    {
        // Rascunho nunca transmitido: descartado localmente.
        $dev = $this->gravar([$this->item->id => 2]);
        $nfeId = DB::table('nfes')->insertGetId([
            'empresa_id' => $this->empresa->id, 'devolucao_compra_id' => $dev->id, 'numero' => '000050', 'serie' => '1',
            'status' => Nfe::STATUS_ABERTA, 'situacao' => Nfe::SITUACAO_ABERTA, 'finalidade' => 'devolucao',
        ]);
        DB::table('nfe_eventos')->insert(['nfe_id' => $nfeId, 'tipo' => 'criada', 'titulo' => 'criada', 'created_at' => now()]);

        $cancelada = app(CancelarDevolucaoCompraService::class)->cancelar((int) $dev->id);

        $this->assertSame(DevolucaoCompra::SITUACAO_CANCELADA, $cancelada->situacao);
        $this->assertNull(Nfe::query()->find($nfeId));
        $this->assertSame(
            Nfe::STATUS_DESCARTADA,
            Nfe::query()->withoutGlobalScope(Nfe::ESCOPO_SEM_DESCARTADAS)->find($nfeId)->status,
        );
        $this->assertNull(DevolucaoCompra::query()->with('nfe')->find($dev->id)->nfe);

        // NF-e autorizada vinculada: bloqueia o cancelamento sem alterar nada.
        $dev2 = $this->gravar([$this->item->id => 1]);
        $autorizada = DB::table('nfes')->insertGetId([
            'empresa_id' => $this->empresa->id, 'devolucao_compra_id' => $dev2->id, 'numero' => '000051', 'serie' => '1',
            'status' => Nfe::STATUS_TRANSMITIDA, 'chave' => str_repeat('3', 44), 'finalidade' => 'devolucao',
        ]);

        try {
            app(CancelarDevolucaoCompraService::class)->cancelar((int) $dev2->id);
            $this->fail('NF-e autorizada impede o cancelamento.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('autorizada', $e->getMessage());
            $this->assertStringContainsString('cancelar a devolução', $e->getMessage());
        }

        $this->assertSame(DevolucaoCompra::SITUACAO_ABERTA, $dev2->fresh()->situacao);
        $this->assertSame((int) $dev2->id, (int) Nfe::query()->find($autorizada)->devolucao_compra_id);
    }

    public function test_reabrir_bloqueia_nfe_autorizada_contingencia_ou_transmissao_pendente_sem_alterar_nada(): void
    {
        $casos = [
            'autorizada' => [['status' => Nfe::STATUS_TRANSMITIDA, 'chave' => str_repeat('1', 44)], ['criada', 'transmitida'], 'autorizada'],
            'contingência' => [['status' => Nfe::STATUS_CONTINGENCIA], ['criada'], 'contingência'],
            'rascunho com chave' => [['chave' => str_repeat('2', 44)], ['criada'], 'transmissão pendente'],
            'rascunho com protocolo' => [['protocolo' => '123456789012345'], ['criada'], 'transmissão pendente'],
            'rascunho com evento de transmissão' => [[], ['criada', 'transmitida'], 'transmissão pendente'],
            'rascunho com erro de transmissão' => [[], ['criada', 'erro_transmissao'], 'transmissão pendente'],
        ];

        foreach ($casos as $nome => [$extra, $eventos, $trecho]) {
            [$dev, $nfeId] = $this->devolucaoFinalizadaComRascunho($extra, $eventos, 1);
            $estoque = (float) $this->produto->fresh()->estoque;

            try {
                app(ReabrirDevolucaoCompraService::class)->reabrir($dev->fresh());
                $this->fail("Reabertura deveria ser bloqueada: {$nome}");
            } catch (DomainException $e) {
                $this->assertStringContainsString($trecho, $e->getMessage(), $nome);
            }

            $this->assertSame(DevolucaoCompra::SITUACAO_FINALIZADA, $dev->fresh()->situacao, $nome);
            $this->assertSame($estoque, (float) $this->produto->fresh()->estoque, $nome);
            $this->assertSame((int) $dev->id, (int) Nfe::query()->find($nfeId)->devolucao_compra_id, $nome);
            $this->assertSame(1, DB::table('nfe_itens')->where('nfe_id', $nfeId)->count(), $nome);
        }
    }

    public function test_reabrir_continua_bloqueado_com_nfe_transmitida_e_libera_rascunho_inutilizado(): void
    {
        $dev = $this->gravar([$this->item->id => 4]);
        app(FinalizarDevolucaoCompraService::class)->finalizar($dev);

        $transmitida = DB::table('nfes')->insertGetId([
            'devolucao_compra_id' => $dev->id, 'numero' => '000200', 'status' => Nfe::STATUS_TRANSMITIDA,
        ]);

        try {
            app(ReabrirDevolucaoCompraService::class)->reabrir($dev->fresh());
            $this->fail('NF-e transmitida impede a reabertura.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('autorizada', $e->getMessage());
        }

        $this->assertSame(DevolucaoCompra::SITUACAO_FINALIZADA, $dev->fresh()->situacao);
        $this->assertSame(6.0, (float) $this->produto->fresh()->estoque);

        DB::table('nfes')->where('id', $transmitida)->update(['status' => Nfe::STATUS_INUTILIZADA]);
        app(ReabrirDevolucaoCompraService::class)->reabrir($dev->fresh());
        $this->assertSame(DevolucaoCompra::SITUACAO_ABERTA, $dev->fresh()->situacao);
    }

    public function test_rascunho_confere_com_os_itens_da_devolucao(): void
    {
        $dev = $this->gravar([$this->item->id => 4]);
        $nfeId = DB::table('nfes')->insertGetId([
            'devolucao_compra_id' => $dev->id, 'numero' => '000300', 'status' => Nfe::STATUS_ABERTA,
        ]);
        DB::table('nfe_itens')->insert([
            'nfe_id' => $nfeId, 'item' => 1, 'product_id' => $this->produto->id, 'quantidade' => 4,
            'valor_unitario' => 5.5, 'total' => 22,
        ]);

        $servico = app(NfeDevolucaoCompraService::class);
        $this->assertTrue($servico->rascunhoConfere(Nfe::query()->find($nfeId), DevolucaoCompra::query()->find($dev->id)));

        $this->gravar([$this->item->id => 3], $dev->id);
        $this->assertFalse($servico->rascunhoConfere(Nfe::query()->find($nfeId), DevolucaoCompra::query()->find($dev->id)));

        // Tipo diferente (troca em garantia usa finalidade "normal") também desatualiza o rascunho.
        $this->gravar([$this->item->id => 4], $dev->id);
        DB::table('nfes')->where('id', $nfeId)->update(['finalidade' => '4']);
        $this->assertTrue($servico->rascunhoConfere(Nfe::query()->find($nfeId), DevolucaoCompra::query()->find($dev->id)));
        DevolucaoCompra::query()->whereKey($dev->id)->update(['troca_em_garantia' => true]);
        $this->assertFalse($servico->rascunhoConfere(Nfe::query()->find($nfeId), DevolucaoCompra::query()->find($dev->id)));
    }

    public function test_rascunho_nao_transmite_desatualizado_apos_reabrir_editar_e_finalizar(): void
    {
        $dev = $this->gravar([$this->item->id => 4]);
        app(FinalizarDevolucaoCompraService::class)->finalizar($dev);

        $reaberta = app(ReabrirDevolucaoCompraService::class)->reabrir($dev->fresh());
        $this->gravar([$this->item->id => 2], $reaberta->id);
        app(FinalizarDevolucaoCompraService::class)->finalizar(DevolucaoCompra::query()->find($dev->id));

        // Rascunho gerado com a quantidade anterior (4) e vinculado à devolução já editada (2).
        $nfeId = DB::table('nfes')->insertGetId([
            'devolucao_compra_id' => $dev->id, 'numero' => '000400', 'status' => Nfe::STATUS_ABERTA, 'finalidade' => 'devolucao',
        ]);
        DB::table('nfe_itens')->insert([
            'nfe_id' => $nfeId, 'item' => 1, 'product_id' => $this->produto->id, 'quantidade' => 4,
            'valor_unitario' => 5.5, 'total' => 22,
        ]);

        $this->fiscalStub();
        $servico = app(NfeDevolucaoCompraService::class);

        $motivo = $servico->motivoBloqueioTransmissao(Nfe::query()->find($nfeId));
        $this->assertNotNull($motivo);
        $this->assertStringContainsString('desatualizados', $motivo);

        // Ponto único de transmissão (modal, lote, Monitor): bloqueia antes de qualquer chamada fiscal.
        try {
            (new \App\Support\Fiscal\NfeEmissionService())->transmitir(Nfe::query()->find($nfeId), $this->empresa);
            $this->fail('Rascunho desatualizado não pode ser transmitido.');
        } catch (\Unitec\FiscalEngine\Exception\FiscalEngineException $e) {
            $this->assertStringContainsString('desatualizados', $e->getMessage());
        }

        // Refeito conforme a devolução, volta a liberar.
        DB::table('nfe_itens')->where('nfe_id', $nfeId)->update(['quantidade' => 2, 'total' => 11]);
        $this->assertNull($servico->motivoBloqueioTransmissao(Nfe::query()->find($nfeId)));
    }

    /** Substitui só a conferência fiscal (precisa de cadastros que o schema mínimo não tem). */
    private function fiscalStub(bool $diverge = false, ?\Throwable $falha = null): void
    {
        $this->app->bind(NfeDevolucaoCompraService::class, fn () => new class($diverge, $falha) extends NfeDevolucaoCompraService
        {
            public function __construct(private readonly bool $diverge, private readonly ?\Throwable $falha)
            {
                parent::__construct();
            }

            protected function impostosDivergem(Nfe $nfe, DevolucaoCompra $devolucao): bool
            {
                if ($this->falha !== null) {
                    throw $this->falha;
                }

                return $this->diverge;
            }
        });
    }

    public function test_falha_tecnica_na_conferencia_fiscal_bloqueia_a_transmissao_da_nfe_de_devolucao(): void
    {
        $dev = $this->gravar([$this->item->id => 4]);
        app(FinalizarDevolucaoCompraService::class)->finalizar($dev);
        $nfeId = DB::table('nfes')->insertGetId([
            'devolucao_compra_id' => $dev->id, 'numero' => '000500', 'status' => Nfe::STATUS_ABERTA, 'finalidade' => 'devolucao',
        ]);
        DB::table('nfe_itens')->insert([
            'nfe_id' => $nfeId, 'item' => 1, 'product_id' => $this->produto->id, 'quantidade' => 4,
            'valor_unitario' => 5.5, 'total' => 22,
        ]);
        $nfe = fn () => Nfe::query()->find($nfeId);

        // Itens conferem e impostos sem divergência: libera.
        $this->fiscalStub();
        $this->assertNull(app(NfeDevolucaoCompraService::class)->motivoBloqueioTransmissao($nfe()));

        // Divergência fiscal real, falha técnica (Error/exceção) ou NF-e que não pode ser remontada: bloqueia.
        foreach ([null, new \RuntimeException('Cadastro fiscal incompleto.'), new \TypeError('falha inesperada'), new \LogicException('x')] as $falha) {
            $this->fiscalStub($falha === null, $falha);
            $motivo = app(NfeDevolucaoCompraService::class)->motivoBloqueioTransmissao($nfe());
            $this->assertNotNull($motivo, $falha?->getMessage() ?? 'divergência');
        }

        // Sem stub (schema mínimo sem cadastros fiscais) a validação real também não passa.
        $this->app->forgetInstance(NfeDevolucaoCompraService::class);
        $this->app->bind(NfeDevolucaoCompraService::class);
        $this->assertNotNull(app(NfeDevolucaoCompraService::class)->motivoBloqueioTransmissao($nfe()));

        // Outras NF-e (sem devolução de compra) não passam por esta conferência.
        $outra = DB::table('nfes')->insertGetId(['numero' => '000501', 'status' => Nfe::STATUS_ABERTA]);
        $this->assertNull(app(NfeDevolucaoCompraService::class)->motivoBloqueioTransmissao(Nfe::query()->find($outra)));
    }

    public function test_rascunho_confere_valores_impostos_e_itens_sem_falso_bloqueio_por_arredondamento(): void
    {
        $servico = app(NfeDevolucaoCompraService::class);
        $esperado = [
            ['product_id' => 7, 'quantidade' => 3.0, 'valor_unitario' => 3.3333, 'total' => 10.0, 'cfop' => '5202',
                'valor_icms' => 1.2, 'valor_icms_st' => 0.0, 'valor_ipi' => 0.5, 'valor_pis_icms' => 0.0, 'valor_cofins_icms' => 0.0],
            ['product_id' => 7, 'quantidade' => 1.0, 'valor_unitario' => 9.0, 'total' => 9.0, 'cfop' => '5202',
                'valor_icms' => 0.0, 'valor_icms_st' => 0.0, 'valor_ipi' => 0.0, 'valor_pis_icms' => 0.0, 'valor_cofins_icms' => 0.0],
        ];
        $campos = ['valor_icms', 'valor_icms_st', 'valor_ipi', 'valor_pis_icms', 'valor_cofins_icms'];
        // Ordem diferente na NF-e, preço com 3 casas na grade, quantidade com 4, cfop formatado e centavo de diferença.
        $real = [
            ['product_id' => 7, 'quantidade' => 1.0, 'valor_unitario' => 9.0, 'total' => 9.0, 'cfop' => '5.202',
                'valor_icms' => 0.0, 'valor_icms_st' => 0.0, 'valor_ipi' => 0.0, 'valor_pis_icms' => 0.0, 'valor_cofins_icms' => 0.0],
            ['product_id' => 7, 'quantidade' => 3.0, 'valor_unitario' => 3.333, 'total' => 9.999, 'cfop' => '5202',
                'valor_icms' => 1.21, 'valor_icms_st' => 0.0, 'valor_ipi' => 0.5, 'valor_pis_icms' => 0.0, 'valor_cofins_icms' => 0.0],
        ];
        $this->assertFalse($servico->itensDivergem($esperado, $real, $campos));

        $mudou = static fn (int $linha, array $alteracao): array => array_replace($real, [$linha => [...$real[$linha], ...$alteracao]]);

        // Imposto realmente diferente (IPI), valor, preço, CFOP, quantidade e número de linhas desatualizam.
        $this->assertTrue($servico->itensDivergem($esperado, $mudou(1, ['valor_ipi' => 0.9]), $campos));
        $this->assertTrue($servico->itensDivergem($esperado, $mudou(1, ['valor_icms_st' => 2.0]), $campos));
        $this->assertTrue($servico->itensDivergem($esperado, $mudou(1, ['total' => 12.0]), $campos));
        $this->assertTrue($servico->itensDivergem($esperado, $mudou(1, ['valor_unitario' => 4.0]), $campos));
        $this->assertTrue($servico->itensDivergem($esperado, $mudou(1, ['cfop' => '5949']), $campos));
        $this->assertTrue($servico->itensDivergem($esperado, $mudou(1, ['quantidade' => 2.9990]), $campos));
        $this->assertTrue($servico->itensDivergem($esperado, [$real[0]], $campos));
        $this->assertTrue($servico->itensDivergem($esperado, [...$real, $real[0]], $campos));
        $this->assertTrue($servico->itensDivergem($esperado, $mudou(0, ['product_id' => 8]), $campos));

        // Só 1 centavo é arredondamento legítimo; 2 centavos já é divergência (ICMS 1,20 → 1,22; IPI 0,50 → 0,48).
        $this->assertFalse($servico->itensDivergem($esperado, $mudou(1, ['valor_icms' => 1.21, 'valor_ipi' => 0.49]), $campos));
        $this->assertTrue($servico->itensDivergem($esperado, $mudou(1, ['valor_icms' => 1.22]), $campos));
        $this->assertTrue($servico->itensDivergem($esperado, $mudou(1, ['valor_ipi' => 0.48]), $campos));
        $this->assertTrue($servico->itensDivergem($esperado, $mudou(1, ['total' => 10.03]), $campos));

        // Sem campos de imposto (conferência básica de itens), imposto/CFOP não entram.
        $this->assertFalse($servico->itensDivergem($esperado, $mudou(1, ['valor_ipi' => 0.9, 'cfop' => '5949']), []));
    }

    public function test_cancelar_exige_aberta_e_registra_a_operacao_no_log(): void
    {
        $dev = $this->gravar([$this->item->id => 4]);

        app(CancelarDevolucaoCompraService::class)->cancelar((int) $dev->id);

        $this->assertSame(DevolucaoCompra::SITUACAO_CANCELADA, $dev->fresh()->situacao);
        $log = \App\Models\ErpOperacaoLog::query()->where('operacao', 'CANCELAR_DEVOLUCAO_COMPRA')->first();
        $this->assertNotNull($log);
        $this->assertSame((int) $dev->id, (int) $log->documento_id);
        $this->assertSame(22.0, (float) $log->detalhes['total']);

        // Segunda tentativa e finalizada não cancelam nem geram novo log.
        try {
            app(CancelarDevolucaoCompraService::class)->cancelar((int) $dev->id);
            $this->fail('Já cancelada.');
        } catch (DomainException) {
        }
        $this->assertSame(1, \App\Models\ErpOperacaoLog::query()->where('operacao', 'CANCELAR_DEVOLUCAO_COMPRA')->count());
    }

    public function test_valida_data_e_observacao_no_servidor(): void
    {
        $hoje = \App\Support\Erp\ErpTimezone::toLocal();
        $servico = fn (array $dados) => app(GravarDevolucaoCompraService::class)->gravar(
            null, (int) $this->compra->id, [$this->item->id => 1], $dados + ['troca_em_garantia' => false],
            (int) $this->empresa->id, null,
        );

        foreach ([
            'Data da devolução inválida' => ['data' => '2026-02-30'],
            'Data da devolução inválida ' => ['data' => 'ontem'],
            'não pode ser futura' => ['data' => $hoje->copy()->addDay()->format('Y-m-d')],
            'no máximo 250' => ['data' => $hoje->format('Y-m-d'), 'observacoes' => str_repeat('A', 251)],
        ] as $esperado => $dados) {
            try {
                $servico($dados);
                $this->fail("Deveria rejeitar: {$esperado}");
            } catch (DomainException $e) {
                $this->assertStringContainsString(trim($esperado), $e->getMessage());
            }
        }

        $this->assertSame(0, DevolucaoCompra::query()->count(), 'Nada é gravado quando a validação falha.');

        // Compra com data de entrada: devolução anterior a ela é recusada.
        DB::table('compras')->where('id', $this->compra->id)->update(['data_entrada' => $hoje->copy()->subDays(5)->format('Y-m-d')]);
        try {
            $servico(['data' => $hoje->copy()->subDays(6)->format('Y-m-d')]);
            $this->fail('Anterior à compra.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('anterior à data da compra', $e->getMessage());
        }

        // Vazia = hoje; observação perde caracteres de controle e espaços das pontas.
        $dev = $servico(['data' => '', 'observacoes' => "  linha1\nlinha2\t  "]);
        $this->assertSame($hoje->format('Y-m-d'), $dev->data->format('Y-m-d'));
        $this->assertSame('linha1 linha2', $dev->observacoes);
    }

    public function test_financeiro_abate_mercadoria_mais_ipi_e_st_rateados_e_reverte_igual(): void
    {
        // Custo da compra (5,50) sem IPI/ST; nota: mercadoria 55,00 + IPI 10,00 + ST 5,00 = 70,00.
        $notaId = $this->notaItemComXml(10, 5.5, 55.0, 0.0, [
            'origem' => 0,
            'ipi' => ['v_bc' => 55.0, 'p_ipi' => 10.0, 'v_ipi' => 10.0],
            'icms' => ['v_bc_st' => 60.0, 'v_icms_st' => 5.0],
        ]);
        $this->item->update(['nota_fornecedor_item_id' => $notaId]);
        $conta = $this->novaConta($this->compra, 70, '2026-12-10');

        $dev = $this->gravar([$this->item->id => 4]); // mercadoria 22,00 + IPI 4,00 + ST 2,00
        $service = app(FinalizarDevolucaoCompraService::class);
        $service->finalizar($dev);

        $this->assertSame(22.0, (float) $dev->fresh()->total, 'O total da devolução continua sendo só mercadoria.');
        $this->assertSame(42.0, (float) $conta->fresh()->saldo);
        $this->assertStringContainsString('Abatido nas contas a pagar: R$ 28,00', $service->descricaoResultado());

        $log = \App\Models\ErpOperacaoLog::query()->where('operacao', 'FINALIZAR_DEVOLUCAO_COMPRA')->first();
        $this->assertSame(22.0, (float) $log->detalhes['financeiro']['mercadoria']);
        $this->assertSame(6.0, (float) $log->detalhes['financeiro']['impostos']);
        $this->assertSame(28.0, (float) $log->detalhes['financeiro']['total']);

        app(ReabrirDevolucaoCompraService::class)->reabrir($dev->fresh());
        $this->assertSame(70.0, (float) $conta->fresh()->saldo);
    }

    /**
     * Cria a nota de entrada (XML com um item) e a linha de itens com o snapshot fiscal.
     *
     * @param  array<string, mixed>  $snapshot
     */
    private function notaItemComXml(float $qCom, float $vUnCom, float $vProd, float $vDesc, array $snapshot): int
    {
        $xml = '<nfeProc><NFe><infNFe Id="NFe1" versao="4.00"><det nItem="1"><prod><cProd>1</cProd><xProd>X</xProd>'
            .'<qCom>'.$qCom.'</qCom><vUnCom>'.$vUnCom.'</vUnCom><vProd>'.$vProd.'</vProd>'
            .($vDesc > 0 ? '<vDesc>'.$vDesc.'</vDesc>' : '').'</prod></det></infNFe></NFe></nfeProc>';
        $notaId = DB::table('notas_fornecedores')->insertGetId(['xml' => $xml]);

        return (int) DB::table('nota_fornecedor_itens')->insertGetId([
            'nota_fornecedor_id' => $notaId,
            'n_item' => 1,
            'quantidade' => $qCom,
            'fiscal_snapshot' => json_encode($snapshot),
        ]);
    }

    public function test_compra_com_ipi_e_desconto_ja_no_custo_nao_duplica_valores_na_nfe_nem_no_financeiro(): void
    {
        // Caso da compra 000086: vProd 540,64 − desconto 108,13 + IPI 22,49 = 455,00 (custo da compra).
        $snapshot = [
            'origem' => 1,
            'icms' => ['v_bc' => 432.51, 'p_icms' => 12.0, 'v_icms' => 51.9, 'v_bc_st' => 0, 'v_icms_st' => 0],
            'ipi' => ['cst' => '50', 'p_ipi' => 5.2, 'v_ipi' => 22.49, 'v_bc' => 432.51],
        ];
        $notaId = $this->notaItemComXml(1, 540.64, 540.64, 108.13, $snapshot);
        $this->item->update(['nota_fornecedor_item_id' => $notaId, 'quantidade' => 1, 'valor_unitario' => 455.0, 'total' => 540.64]);
        DB::table('compras')->where('id', $this->compra->id)->update(['total' => 455]);
        $conta = $this->novaConta($this->compra, 455, '2026-12-10');

        $fiscal = new \App\Support\Erp\NotaFornecedor\NotaFornecedorDevolucaoFiscalService();
        $nota = \App\Models\NotaFornecedorItem::query()->find($notaId);

        // Total: 540,64 − 108,13 + 22,49 = 455,00 (e não 477,49).
        $total = $fiscal->valoresOperacaoOriginal($nota, 1.0);
        $this->assertSame(540.64, $total['bruto']);
        $this->assertSame(108.13, $total['desconto']);
        $this->assertSame(432.51, $total['mercadoria']);
        $this->assertSame(22.49, $total['impostos']);
        $this->assertSame(455.0, $total['total']);

        // Mesma conta que a NF-e faz: totais pelo NfeCalculoService com a linha montada como o payload.
        $overrides = $fiscal->montarOverridesNfe($nota, 1.0, $this->empresa);
        $calculo = (new \App\Support\Erp\Nfe\NfeCalculoService())->calcular([[
            'product_id' => $this->produto->id, 'quantidade' => 1.0, 'cfop' => '5202',
            ...$overrides,
            'valor_unitario' => $total['valor_unitario'], 'desconto' => $total['desconto'],
            'frete' => $total['frete'], 'seguro' => $total['seguro'], 'outros' => $total['outros'],
        ]], $this->empresa, 'SC');
        $this->assertSame(455.0, (float) $calculo['totais']['total']);
        $this->assertSame(22.49, (float) $calculo['totais']['valor_ipi']);

        // Devolução parcial: tudo proporcional (0,4 da linha).
        $parcial = $fiscal->valoresOperacaoOriginal($nota, 0.4);
        $this->assertSame(216.26, $parcial['bruto']);
        $this->assertSame(43.25, $parcial['desconto']);
        $this->assertSame(9.0, $parcial['impostos']);
        $this->assertEqualsWithDelta(455.0 * 0.4, $parcial['total'], 0.011);

        // Financeiro (devolução comum): abate 455,00 e não 477,49; reabrir devolve exatamente.
        $dev = $this->gravar([$this->item->id => 1]);
        $this->assertSame(455.0, (float) $dev->total);
        $service = app(FinalizarDevolucaoCompraService::class);
        $service->finalizar($dev);
        $this->assertSame(0.0, (float) $conta->fresh()->saldo);
        $this->assertStringContainsString('Abatido nas contas a pagar: R$ 455,00', $service->descricaoResultado());
        $log = \App\Models\ErpOperacaoLog::query()->where('operacao', 'FINALIZAR_DEVOLUCAO_COMPRA')->first();
        $this->assertSame(432.51, (float) $log->detalhes['financeiro']['mercadoria']);
        $this->assertSame(22.49, (float) $log->detalhes['financeiro']['impostos']);
        $this->assertSame(455.0, (float) $log->detalhes['financeiro']['total']);
        app(ReabrirDevolucaoCompraService::class)->reabrir($dev->fresh());
        $this->assertSame(455.0, (float) $conta->fresh()->saldo);
    }

    public function test_troca_em_garantia_nao_movimenta_financeiro_e_nota_sem_xml_nao_abate_acima_do_custo(): void
    {
        $conta = $this->novaConta($this->compra, 70, '2026-12-10');
        $notaId = $this->notaItemComXml(10, 5.5, 55.0, 0.0, ['origem' => 0, 'ipi' => ['v_bc' => 55.0, 'p_ipi' => 10.0, 'v_ipi' => 10.0]]);
        $this->item->update(['nota_fornecedor_item_id' => $notaId]);

        $dev = $this->gravar([$this->item->id => 4]);
        DevolucaoCompra::query()->whereKey($dev->id)->update(['troca_em_garantia' => true]);
        app(FinalizarDevolucaoCompraService::class)->finalizar($dev->fresh());
        $this->assertSame(70.0, (float) $conta->fresh()->saldo);

        // Sem o XML da nota (item não localizável), a base é só o valor da devolução: nunca acima do custo.
        DB::table('notas_fornecedores')->update(['xml' => null]);
        $this->assertNull((new \App\Support\Erp\NotaFornecedor\NotaFornecedorDevolucaoFiscalService())
            ->valoresOperacaoOriginal(\App\Models\NotaFornecedorItem::query()->find($notaId), 4.0));
    }

    private function novoDeposito(string $codigo): int
    {
        return (int) DB::table('estoques')->insertGetId([
            'empresa_id' => $this->empresa->id,
            'codigo' => $codigo,
            'ativo' => true,
        ]);
    }

    private function registrarEntrada(Compra $compra, Product $produto, float $qtd, ?int $estoqueId): void
    {
        DB::table('estoque_movimentacoes')->insert([
            'empresa_id' => $compra->empresa_id,
            'produto_id' => $produto->id,
            'estoque_id' => $estoqueId,
            'data_movimentacao' => now(),
            'tipo' => EstoqueMovimentacao::TIPO_ENTRADA_COMPRA,
            'quantidade' => $qtd,
            'saldo_anterior' => 0,
            'saldo_atual' => $qtd,
            'origem_tipo' => 'compra',
            'origem_id' => $compra->id,
            'origem_numero' => (string) $compra->numero,
        ]);
    }

    /**
     * @param  array<string, mixed>  $detalhes
     */
    private function registrarLogFinalizacaoCompra(Compra $compra, array $detalhes, string $quando = '2020-01-01 10:00:00'): void
    {
        DB::table('erp_operacao_logs')->insert([
            'empresa_id' => $compra->empresa_id,
            'operacao' => 'FINALIZAR_LANCAMENTO_COMPRA',
            'documento_tipo' => 'compra',
            'documento_id' => $compra->id,
            'documento_numero' => (string) $compra->numero,
            'resultado' => 'ok',
            'resumo' => 'teste',
            'ocorrido_em' => $quando,
            'detalhes' => json_encode($detalhes),
        ]);
    }

    private function limparEntradas(Compra $compra): void
    {
        DB::table('estoque_movimentacoes')->where('origem_tipo', 'compra')->where('origem_id', $compra->id)->delete();
    }

    /** Compra sem entrada no extrato, mas com log de finalização anterior ao início do extrato. */
    private function semHistoricoMasAnteriorAoExtrato(Compra $compra): void
    {
        $this->limparEntradas($compra);
        $this->registrarLogFinalizacaoCompra($compra, ['gera_estoque' => true], '2020-01-01 10:00:00');
    }

    private function novaConta(Compra $compra, float $valor, string $vencimento, float $pago = 0): ContaPagar
    {
        $id = DB::table('contas_pagar')->insertGetId([
            'empresa_id' => $compra->empresa_id,
            'numero' => str_pad((string) (DB::table('contas_pagar')->count() + 1), 6, '0', STR_PAD_LEFT),
            'compra_id' => $compra->id,
            'fornecedor_id' => $compra->fornecedor_id,
            'vencimento' => $vencimento,
            'valor' => $valor,
            'valor_pago' => $pago,
            'saldo' => $valor - $pago,
        ]);

        return ContaPagar::query()->findOrFail($id);
    }

    /**
     * @return list<object>
     */
    private function movimentosDaDevolucao(DevolucaoCompra $dev, string $tipo): array
    {
        return DB::table('estoque_movimentacoes')
            ->where('origem_tipo', 'devolucao_compra')
            ->where('origem_id', $dev->id)
            ->where('tipo', $tipo)
            ->get()
            ->all();
    }

    private function devolucaoLegada(string $situacao, float $qtd): DevolucaoCompra
    {
        $legada = DevolucaoCompra::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo_legado' => 90,
            'numero' => '9',
            'situacao' => $situacao,
            'compra_id' => $this->compra->id,
            'compra_numero' => $this->compra->numero,
            'total' => round($qtd * 5.5, 2),
        ]);
        $legada->itens()->create([
            'item' => 1,
            'product_id' => $this->produto->id,
            'compra_item_id' => null,
            'qtd' => $qtd,
            'preco' => 5.5,
            'total' => round($qtd * 5.5, 2),
        ]);

        return $legada;
    }

    /**
     * @param  array<int, float|int>  $qtd
     */
    private function gravar(array $qtd, ?int $devolucaoId = null, ?int $compraId = null): DevolucaoCompra
    {
        return app(GravarDevolucaoCompraService::class)->gravar(
            $devolucaoId,
            $compraId ?? (int) $this->compra->id,
            $qtd,
            ['data' => '2026-12-14', 'observacoes' => 'TESTE', 'troca_em_garantia' => false],
            ErpContext::currentEmpresaId(),
            null,
        );
    }

    private function usarEmpresa(Empresa $empresa): void
    {
        session(['erp_empresa_id' => $empresa->id]);
        ErpContext::clearMemo();
    }

    private function novaEmpresa(string $codigo): Empresa
    {
        return Empresa::query()->find(DB::table('empresas')->insertGetId([
            'codigo' => $codigo,
            'nome' => 'EMPRESA '.$codigo,
            'fantasia' => $codigo,
        ]));
    }

    private function novoProduto(string $codigo, float $estoque): Product
    {
        return Product::query()->find(DB::table('products')->insertGetId([
            'codigo' => $codigo,
            'descricao' => 'PRODUTO '.$codigo,
            'estoque' => $estoque,
            'is_servico' => false,
            'controla_lote_validade' => false,
        ]));
    }

    /**
     * Schema mínimo (SQLite :memory:) só com o que o fluxo de devolução de compra toca.
     * As migrations completas do projeto não rodam em SQLite (há SQL específico de MySQL).
     */
    private function criarSchemaMinimo(): void
    {
        Schema::create('empresas', function (Blueprint $t): void {
            $t->id();
            $t->string('codigo')->nullable();
            $t->string('nome')->nullable();
            $t->string('fantasia')->nullable();
            $t->string('razao_social')->nullable();
            $t->boolean('param_geral_bloquear_estoque_negativo')->default(false);
            $t->timestamps();
        });
        Schema::create('venda_numero_sequencias', function (Blueprint $t): void {
            $t->string('chave', 32)->primary();
            $t->unsignedBigInteger('ultimo_numero')->default(0);
            $t->timestamps();
        });
        Schema::create('people', function (Blueprint $t): void {
            $t->id();
            $t->string('nome_razao')->nullable();
            $t->timestamps();
        });
        Schema::create('products', function (Blueprint $t): void {
            $t->id();
            $t->string('codigo')->nullable();
            $t->string('descricao')->nullable();
            $t->decimal('estoque', 12, 3)->default(0);
            $t->boolean('is_servico')->default(false);
            $t->boolean('controla_lote_validade')->default(false);
            $t->timestamps();
        });
        Schema::create('estoques', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('empresa_id')->nullable();
            $t->string('codigo')->nullable();
            $t->boolean('ativo')->default(true);
            $t->timestamps();
        });
        Schema::create('estoque_movimentacoes', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('empresa_id')->nullable();
            $t->unsignedBigInteger('produto_id')->nullable();
            $t->unsignedBigInteger('estoque_id')->nullable();
            $t->dateTime('data_movimentacao')->nullable();
            $t->string('tipo')->nullable();
            $t->decimal('quantidade', 12, 3)->default(0);
            $t->decimal('saldo_anterior', 12, 3)->default(0);
            $t->decimal('saldo_atual', 12, 3)->default(0);
            $t->string('origem_tipo')->nullable();
            $t->unsignedBigInteger('origem_id')->nullable();
            $t->string('origem_numero')->nullable();
            $t->string('doc_fiscal_tipo')->nullable();
            $t->string('doc_fiscal_numero')->nullable();
            $t->unsignedBigInteger('usuario_id')->nullable();
            $t->string('observacao')->nullable();
            $t->timestamps();
        });
        Schema::create('erp_operacao_logs', function (Blueprint $t): void {
            $t->id();
            $t->dateTime('ocorrido_em')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('user_nome')->nullable();
            $t->unsignedBigInteger('empresa_id')->nullable();
            $t->string('operacao')->nullable();
            $t->string('origem')->nullable();
            $t->string('documento_tipo')->nullable();
            $t->unsignedBigInteger('documento_id')->nullable();
            $t->string('documento_numero')->nullable();
            $t->string('resultado')->nullable();
            $t->text('resumo')->nullable();
            $t->text('detalhes')->nullable();
            $t->timestamps();
        });
        Schema::create('contas_pagar', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('empresa_id')->nullable();
            $t->string('numero')->nullable();
            $t->date('emissao')->nullable();
            $t->string('produto')->nullable();
            $t->string('documento')->nullable();
            $t->unsignedBigInteger('fornecedor_id')->nullable();
            $t->unsignedBigInteger('compra_id')->nullable();
            $t->date('vencimento')->nullable();
            $t->date('competencia')->nullable();
            $t->unsignedBigInteger('plano_conta_id')->nullable();
            $t->decimal('valor', 15, 2)->default(0);
            $t->decimal('desconto', 15, 2)->default(0);
            $t->decimal('juros', 15, 2)->default(0);
            $t->decimal('multa', 15, 2)->default(0);
            $t->decimal('valor_pago', 15, 2)->default(0);
            $t->date('pago_em')->nullable();
            $t->decimal('saldo', 15, 2)->default(0);
            $t->timestamps();
        });
        Schema::create('nfes', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('empresa_id')->nullable();
            $t->unsignedBigInteger('cliente_id')->nullable();
            $t->unsignedBigInteger('devolucao_compra_id')->nullable();
            $t->string('numero')->nullable();
            $t->string('serie')->nullable();
            $t->string('status')->nullable();
            $t->string('situacao')->nullable();
            $t->string('finalidade')->nullable();
            $t->string('chave')->nullable();
            $t->string('protocolo')->nullable();
            $t->string('protocolo_cancelamento')->nullable();
            $t->text('xml')->nullable();
            $t->text('xml_cancelamento')->nullable();
            $t->text('obs_fisco')->nullable();
            $t->text('obs_contribuinte')->nullable();
            foreach ([
                'subtotal', 'desconto', 'frete', 'seguro', 'despesas', 'outros', 'troco', 'total',
                'base_icms', 'total_icms', 'base_icms_st', 'valor_icms_st', 'base_ipi', 'total_ipi',
                'base_icms_pis', 'total_icms_pis', 'base_icms_cofins', 'total_icms_cofins', 'total_desoneracao',
            ] as $coluna) {
                $t->decimal($coluna, 15, 2)->default(0);
            }
            $t->timestamps();
        });
        Schema::create('nfe_eventos', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('nfe_id');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('tipo')->nullable();
            $t->string('titulo')->nullable();
            $t->text('descricao')->nullable();
            $t->string('destinatario')->nullable();
            $t->string('referencia_tipo')->nullable();
            $t->unsignedBigInteger('referencia_id')->nullable();
            $t->text('metadata')->nullable();
            $t->dateTime('created_at')->nullable();
        });
        Schema::create('nfe_faturas', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('nfe_id');
            $t->unsignedInteger('numero')->nullable();
            $t->timestamps();
        });
        Schema::create('nfe_referencias', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('nfe_id');
            $t->timestamps();
        });
        Schema::create('nfe_itens', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('nfe_id');
            $t->unsignedInteger('item')->nullable();
            $t->unsignedBigInteger('product_id')->nullable();
            $t->decimal('quantidade', 15, 4)->default(0);
            $t->decimal('valor_unitario', 15, 4)->default(0);
            $t->decimal('total', 15, 3)->default(0);
            $t->string('cfop')->nullable();
            $t->decimal('valor_icms', 15, 2)->default(0);
            $t->decimal('valor_icms_st', 15, 2)->default(0);
            $t->decimal('valor_ipi', 15, 2)->default(0);
            $t->decimal('valor_pis_icms', 15, 2)->default(0);
            $t->decimal('valor_cofins_icms', 15, 2)->default(0);
            $t->timestamps();
        });
        Schema::create('compras', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('empresa_id')->nullable();
            $t->unsignedInteger('codigo_legado')->nullable();
            $t->string('numero')->nullable();
            $t->date('data_emissao')->nullable();
            $t->date('data_entrada')->nullable();
            $t->string('numero_nota')->nullable();
            $t->unsignedBigInteger('fornecedor_id')->nullable();
            $t->string('chave_nfe')->nullable();
            $t->decimal('total', 15, 2)->default(0);
            $t->string('status')->nullable();
            $t->text('lancamento_draft')->nullable();
            $t->timestamps();
        });
        Schema::create('notas_fornecedores', function (Blueprint $t): void {
            $t->id();
            $t->text('xml')->nullable();
            $t->timestamps();
        });
        Schema::create('nota_fornecedor_itens', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('nota_fornecedor_id')->nullable();
            $t->unsignedInteger('n_item')->nullable();
            $t->decimal('quantidade', 15, 4)->default(0);
            $t->text('fiscal_snapshot')->nullable();
            $t->timestamps();
        });
        Schema::create('compra_itens', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('compra_id');
            $t->unsignedBigInteger('product_id')->nullable();
            $t->unsignedBigInteger('nota_fornecedor_item_id')->nullable();
            $t->decimal('quantidade', 12, 3)->default(0);
            $t->decimal('valor_unitario', 15, 4)->default(0);
            $t->decimal('total', 15, 2)->default(0);
            $t->timestamps();
        });
        Schema::create('devolucoes_compra', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('empresa_id')->nullable();
            $t->unsignedInteger('codigo_legado')->nullable();
            $t->string('numero')->nullable();
            $t->string('situacao')->default('aberta');
            $t->string('tipo_devolucao')->nullable();
            $t->date('data')->nullable();
            $t->time('hora')->nullable();
            $t->unsignedBigInteger('compra_id')->nullable();
            $t->string('compra_numero')->nullable();
            $t->unsignedBigInteger('fornecedor_id')->nullable();
            $t->string('fornecedor_nome')->nullable();
            $t->unsignedBigInteger('usuario_id')->nullable();
            $t->string('observacoes')->nullable();
            $t->boolean('troca_em_garantia')->default(false);
            $t->decimal('total', 15, 2)->default(0);
            $t->timestamps();
        });
        Schema::create('devolucao_compra_itens', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('devolucao_compra_id');
            $t->unsignedInteger('codigo_legado')->nullable();
            $t->unsignedInteger('item')->nullable();
            $t->unsignedBigInteger('product_id')->nullable();
            $t->unsignedBigInteger('compra_item_id')->nullable();
            $t->string('produto_codigo')->nullable();
            $t->string('produto_descricao')->nullable();
            $t->decimal('qtd', 15, 3)->default(0);
            $t->decimal('qtd_comprada', 15, 3)->default(0);
            $t->decimal('preco', 15, 4)->default(0);
            $t->decimal('total', 15, 2)->default(0);
            $t->timestamps();
        });
    }

    /**
     * @return array{0: Compra, 1: CompraItem}
     */
    private function novaCompra(Empresa $empresa, Product $produto, float $qtd, float $preco): array
    {
        $compra = Compra::query()->create([
            'empresa_id' => $empresa->id,
            'numero' => Compra::nextNumero(),
            'fornecedor_id' => $this->fornecedor->id,
            'status' => Compra::STATUS_FECHADA,
            'total' => round($qtd * $preco, 2),
        ]);

        $item = CompraItem::query()->create([
            'compra_id' => $compra->id,
            'product_id' => $produto->id,
            'quantidade' => $qtd,
            'valor_unitario' => $preco,
            'total' => round($qtd * $preco, 2),
        ]);

        // Compra finalizada de verdade deixa entrada no extrato de estoque (sem depósito).
        $this->registrarEntrada($compra, $produto, $qtd, null);

        return [$compra, $item];
    }
}

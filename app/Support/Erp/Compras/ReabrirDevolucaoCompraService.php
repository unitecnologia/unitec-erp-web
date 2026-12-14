<?php

namespace App\Support\Erp\Compras;

use App\Models\DevolucaoCompra;
use App\Models\Empresa;
use App\Models\EstoqueMovimentacao;
use App\Models\Product;
use App\Support\Erp\Audit\ErpOperacaoLogService;
use App\Support\Erp\ErpContext;
use App\Support\Erp\EstoqueMovimentacaoContext;
use App\Support\Erp\EstoqueMovimentacaoDocumento;
use App\Support\Erp\Nfe\NfeDevolucaoCompraService;
use App\Support\Erp\Nfe\NfeDevolucaoRascunhoDescarteService;
use App\Support\Erp\ProductEstoqueSaldoService;
use App\Support\Erp\ProductLoteService;
use DomainException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Reabre devolução de compra finalizada: estorna a baixa de estoque/lote
 * e devolve a situação para aberta (editável no lançamento).
 */
final class ReabrirDevolucaoCompraService
{
    public const OPERACAO = 'REABRIR_DEVOLUCAO_COMPRA';

    /** @var array{estoque_estornado: bool, revertido: float, descartadas: list<string>}|null */
    private ?array $ultimoResumo = null;

    public function __construct(
        private readonly ProductEstoqueSaldoService $saldos = new ProductEstoqueSaldoService(),
        private readonly ProductLoteService $lotes = new ProductLoteService(),
        private readonly NfeDevolucaoCompraService $nfeDevolucao = new NfeDevolucaoCompraService(),
        private readonly ErpOperacaoLogService $operacaoLog = new ErpOperacaoLogService(),
        private readonly DevolucaoCompraEstoquePolicy $politica = new DevolucaoCompraEstoquePolicy(),
        private readonly DevolucaoCompraFinanceiroService $financeiro = new DevolucaoCompraFinanceiroService(),
        private readonly NfeDevolucaoRascunhoDescarteService $descarteRascunhos = new NfeDevolucaoRascunhoDescarteService(),
    ) {}

    /**
     * Texto curto do que a última reabertura fez, para a notificação.
     */
    public function descricaoResultado(): string
    {
        $r = $this->ultimoResumo;

        if ($r === null) {
            return '';
        }

        $texto = $r['estoque_estornado']
            ? 'O estoque baixado na finalização foi estornado.'
            : 'Esta devolução não havia movimentado estoque.';

        if ($r['revertido'] > 0) {
            $texto .= ' Abatimento revertido nas contas a pagar: R$ '.number_format($r['revertido'], 2, ',', '.').'.';
        }

        if (($r['descartadas'] ?? []) !== []) {
            $texto .= ' NF-e em rascunho (nº '.implode(', ', $r['descartadas'])
                .') descartada e desvinculada da devolução. O número não foi transmitido: inutilize-o depois (F5 em NF-e).';
        }

        return $texto;
    }

    /**
     * @throws DomainException
     */
    public function reabrir(DevolucaoCompra $devolucao): DevolucaoCompra
    {
        $devolucaoId = (int) $devolucao->id;
        $empresaContexto = ErpContext::currentEmpresaId();

        // Lock + releitura da situação dentro da transação: duas reaberturas concorrentes
        // (ou reabrir x finalizar) não estornam estoque em duplicidade.
        /** @var array{0: DevolucaoCompra, 1: ?int, 2: float} $resultado */
        $resultado = DB::transaction(function () use ($devolucaoId, $empresaContexto): array {
            $locked = DevolucaoCompra::query()
                ->whereKey($devolucaoId)
                ->when($empresaContexto, fn ($q, int $eid) => $q->where('empresa_id', $eid))
                ->lockForUpdate()
                ->first();

            if (! $locked) {
                throw new DomainException('Devolução de compra não encontrada.');
            }

            if ($locked->situacao === DevolucaoCompra::SITUACAO_CANCELADA) {
                throw new DomainException('Devolução cancelada não pode ser reaberta.');
            }

            if ($locked->situacao !== DevolucaoCompra::SITUACAO_FINALIZADA) {
                throw new DomainException('Só é possível reabrir devolução finalizada.');
            }

            // NF-e autorizada, em contingência ou com transmissão pendente bloqueia a reabertura.
            // Rascunho comprovadamente nunca transmitido não bloqueia: é descartado localmente abaixo.
            $bloqueio = $this->descarteRascunhos->motivoBloqueioReabertura($locked);

            if ($bloqueio !== null) {
                throw new DomainException($bloqueio);
            }

            $rascunhos = $this->nfeDevolucao->rascunhos($locked);

            $locked->load(['itens.product', 'compra']);

            $empresaId = $locked->empresa_id
                ? (int) $locked->empresa_id
                : ($locked->compra?->empresa_id ? (int) $locked->compra->empresa_id : $empresaContexto);

            // Estorna exatamente o que as movimentações da devolução deixaram (mesmo depósito).
            // Sem histórico (migrada do legado) bloqueia; sem movimento comprovado, reabre sem tocar no saldo.
            $plano = $this->politica->planejarEstorno($locked);

            // Financeiro primeiro (valida títulos); qualquer bloqueio desfaz tudo na transação.
            $financeiro = $this->financeiro->reverter($locked);

            $this->estornarEstoque($locked, $plano, $empresaId);

            // Descarte 100% local (sem SEFAZ/certificado), na mesma transação do estorno.
            $descartadas = $rascunhos === [] ? [] : $this->descarteRascunhos->descartar($locked);

            $locked->update([
                'situacao' => DevolucaoCompra::SITUACAO_ABERTA,
            ]);

            return [$locked, $empresaId, round((float) $locked->total, 2), $plano, $financeiro, $descartadas];
        });

        [$locked, $empresaId, $total, $plano, $financeiro, $descartadas] = $resultado;

        $this->ultimoResumo = [
            'estoque_estornado' => $plano['movimenta'],
            'revertido' => $financeiro['revertido'],
            'descartadas' => array_map(fn (array $r): string => $r['numero'], $descartadas),
        ];

        $this->operacaoLog->registrar(
            operacao: self::OPERACAO,
            resumo: 'Devolução compra #'.$locked->numero.' reaberta ('
                .($plano['movimenta'] ? 'estorno de estoque' : 'sem movimentação de estoque')
                .($financeiro['revertido'] > 0
                    ? '; revertido R$ '.number_format($financeiro['revertido'], 2, ',', '.').' em contas a pagar'
                    : '')
                .').',
            origem: 'devolucao_compra',
            documentoTipo: 'devolucao_compra',
            documentoId: (int) $locked->id,
            documentoNumero: (string) $locked->numero,
            detalhes: [
                'compra_id' => $locked->compra_id,
                'compra_numero' => $locked->compra_numero,
                'total' => $total,
                'estoque' => [
                    'movimentou' => $plano['movimenta'],
                    'motivo' => $plano['motivo'],
                    'estornos' => $plano['estornos'],
                ],
                'financeiro' => $financeiro,
                'nfe_descartadas' => $descartadas,
            ],
            empresaId: $empresaId,
        );

        return $locked->fresh(['itens', 'compra']) ?? $locked;
    }

    /**
     * @param  array{movimenta: bool, motivo: string, estornos: list<array{product_id: int, estoque_id: int|null, quantidade: float}>}  $plano
     */
    private function estornarEstoque(DevolucaoCompra $devolucao, array $plano, ?int $empresaId = null): void
    {
        if (! $plano['movimenta'] || $plano['estornos'] === []) {
            return;
        }

        $empresa = $empresaId ? Empresa::query()->find($empresaId) : null;
        $doc = EstoqueMovimentacaoDocumento::fromDevolucaoCompra($devolucao);
        $produtosEstornados = [];

        foreach ($plano['estornos'] as $estorno) {
            $product = Product::query()->find($estorno['product_id']);

            if (! $product) {
                continue;
            }

            $ctx = EstoqueMovimentacaoContext::make(
                EstoqueMovimentacao::TIPO_CANCELAMENTO_ESTORNO,
                empresaId: $empresaId,
                origemTipo: $doc['origemTipo'],
                origemId: $doc['origemId'],
                origemNumero: $doc['origemNumero'],
                docFiscalTipo: $doc['docFiscalTipo'],
                docFiscalNumero: $doc['docFiscalNumero'],
            );

            try {
                $this->saldos->incrementar(
                    (int) $product->id,
                    (float) $estorno['quantidade'],
                    $estorno['estoque_id'],
                    $empresa,
                    $ctx,
                );
            } catch (RuntimeException $e) {
                throw new DomainException($e->getMessage(), 0, $e);
            }

            $produtosEstornados[(int) $product->id] = $product;
        }

        // Lotes: só dos produtos que tiveram baixa estornada. Com rastro, restitui ao lote
        // original; sem rastro (legado) não inventa lote.
        foreach ($devolucao->itens as $item) {
            $product = $produtosEstornados[(int) $item->product_id] ?? null;

            if (! $product || ! $product->controla_lote_validade) {
                continue;
            }

            try {
                $this->lotes->estornarPorOrigem(
                    $product,
                    'devolucao_compra_item',
                    (int) $item->id,
                    (float) $item->qtd,
                );
            } catch (RuntimeException $e) {
                throw new DomainException($e->getMessage(), 0, $e);
            }
        }
    }
}

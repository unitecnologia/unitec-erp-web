<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'codigo',
    'descricao',
    'conta_destino_id',
    'tipo',
    'taxa_cartao',
    'controle_taxas_cartao',
    'repasse_taxa_cartao',
    'prazo_cartao',
    'max_parcelas',
    'intervalo_parcelas',
    'modo_prazo',
    'atalho',
    'tipo_movimento',
    'usa_tef',
    'usa_pos',
    'usa_super_tef',
    'considerar_a_vista',
    'aparece_venda',
    'aparece_contas_receber',
    'nfce',
    'nao_pagar_comissao',
    'disponivel_mobile',
    'gerar_qrcode_pdv',
    'desconto_automatico',
    'desconto_automatico_percentual',
    'parcelas',
    'ativo',
])]
class FormaPagamento extends Model
{
    public const MODO_PRAZO_FINANCEIRO = 'financeiro';

    public const MODO_PRAZO_TABELA = 'tabela';

    public const REPASSE_TAXA_NAO = 'nao';

    public const REPASSE_TAXA_AUTOMATICO = 'automatico';

    public const REPASSE_TAXA_ESCOLHER = 'escolher';

    protected $table = 'formas_pagamento';

    protected function casts(): array
    {
        return [
            'codigo' => 'integer',
            'conta_destino_id' => 'integer',
            'taxa_cartao' => 'decimal:2',
            'controle_taxas_cartao' => 'boolean',
            'prazo_cartao' => 'integer',
            'max_parcelas' => 'integer',
            'intervalo_parcelas' => 'integer',
            'usa_tef' => 'boolean',
            'usa_pos' => 'boolean',
            'usa_super_tef' => 'boolean',
            'considerar_a_vista' => 'boolean',
            'aparece_venda' => 'boolean',
            'aparece_contas_receber' => 'boolean',
            'nfce' => 'boolean',
            'nao_pagar_comissao' => 'boolean',
            'disponivel_mobile' => 'boolean',
            'gerar_qrcode_pdv' => 'boolean',
            'desconto_automatico' => 'boolean',
            'desconto_automatico_percentual' => 'decimal:2',
            'parcelas' => 'array',
            'ativo' => 'boolean',
        ];
    }

    public function contaDestino(): BelongsTo
    {
        return $this->belongsTo(CaixaConta::class, 'conta_destino_id');
    }

    public function tabelasPrazo(): HasMany
    {
        return $this->hasMany(TabelaPrazo::class)->orderBy('ordem');
    }

    public function cartaoTaxas(): HasMany
    {
        return $this->hasMany(CartaoTaxa::class);
    }

    /**
     * @return array<string, string>
     */
    public static function modoPrazoLabels(): array
    {
        return [
            self::MODO_PRAZO_FINANCEIRO => 'Financeiro',
            self::MODO_PRAZO_TABELA => 'Tabela de Prazo',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function repasseTaxaCartaoLabels(): array
    {
        return [
            self::REPASSE_TAXA_NAO => 'Não repassar',
            self::REPASSE_TAXA_AUTOMATICO => 'Repassar automaticamente',
            self::REPASSE_TAXA_ESCOLHER => 'Permitir escolher na venda',
        ];
    }

    public static function normalizeRepasseTaxaCartao(mixed $value): string
    {
        $modo = mb_strtolower(trim((string) $value), 'UTF-8');

        return array_key_exists($modo, self::repasseTaxaCartaoLabels())
            ? $modo
            : self::REPASSE_TAXA_NAO;
    }

    /**
     * Tooltips (title) das opções de modo_prazo.
     *
     * @return array<string, string>
     */
    public static function modoPrazoHints(): array
    {
        return [
            self::MODO_PRAZO_FINANCEIRO => 'Gera automaticamente os vencimentos conforme o número máximo de parcelas e o intervalo configurado. Ex.: 3 parcelas / 30 dias = 30, 60 e 90 dias.',
            self::MODO_PRAZO_TABELA => 'Utiliza os prazos cadastrados na tabela, permitindo condições específicas como 14, 28 e 42 dias.',
        ];
    }

    public static function normalizeModoPrazo(?string $modo): string
    {
        $m = mb_strtolower(trim((string) $modo), 'UTF-8');

        return array_key_exists($m, self::modoPrazoLabels())
            ? $m
            : self::MODO_PRAZO_TABELA;
    }

    /**
     * @return array<string, string>
     */
    public static function tipoLabels(): array
    {
        return [
            'dinheiro' => 'Dinheiro',
            'pix' => 'PIX',
            'cartao_debito' => 'Cartão de Débito',
            'cartao_credito' => 'Cartão de Crédito',
            'deposito' => 'Depósito',
            'tef' => 'TEF',
            'cheque' => 'Cheque',
            'boleto' => 'Boleto',
            'crediario' => 'Crediário',
            'troca' => 'Troca',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function tipoMovimentoLabels(): array
    {
        return [
            'caixa' => 'Caixa',
            'contas_receber' => 'Contas à Receber',
            'credito_cliente' => 'Crédito Cliente',
            'troca' => 'Troca',
            'deposito' => 'Depósito',
            'nenhum' => 'Nenhum',
        ];
    }

    /**
     * Ajuda discreta (tooltip) por tipo de movimento.
     *
     * @return array<string, string>
     */
    public static function tipoMovimentoHints(): array
    {
        return [
            'caixa' => 'Movimenta o caixa resolvido pelo sistema (ex.: caixa do vendedor/usuário).',
            'contas_receber' => 'Gera título financeiro em Contas a Receber.',
            'credito_cliente' => 'Gera crédito para o cliente (sem Caixa nem Contas a Receber).',
            'troca' => 'Fluxo de troca (sem lançamento financeiro).',
            'deposito' => 'Fluxo de depósito no Livro Caixa.',
            'nenhum' => 'Não gera movimento financeiro (nem Caixa nem Contas a Receber).',
        ];
    }

    /**
     * Pré-definição ao mudar o Tipo na tela Formas de Pagamento (somente criação).
     */
    public static function defaultTipoMovimento(?string $tipo): string
    {
        return match (mb_strtolower(trim((string) $tipo), 'UTF-8')) {
            'dinheiro', 'pix', 'cartao_debito', 'tef' => 'caixa',
            'cartao_credito', 'cheque', 'boleto', 'crediario' => 'contas_receber',
            'deposito' => 'deposito',
            'troca' => 'troca',
            default => 'nenhum',
        };
    }

    /**
     * Visibilidade de campos do modal por Tipo (somente UI; não altera persistência).
     *
     * @return array{
     *     taxa_cartao: bool,
     *     controle_taxas_cartao: bool,
     *     prazo_cartao: bool,
     *     max_parcelas: bool,
     *     intervalo_parcelas: bool,
     *     modo_prazo: bool,
     *     tabelas_prazo: bool,
     *     bandeiras: bool,
     *     usa_tef: bool,
     *     usa_pos: bool,
     *     usa_super_tef: bool,
     *     considerar_a_vista: bool,
     *     gerar_qrcode_pdv: bool,
     *     conta_destino: bool,
     *     nfce: bool,
     *     aparece_contas_receber: bool
     * }
     */
    public static function uiCamposPorTipo(?string $tipo): array
    {
        $tipo = mb_strtolower(trim((string) $tipo), 'UTF-8');

        $isCartao = in_array($tipo, ['cartao_credito', 'cartao_debito', 'tef'], true);
        $isCartaoCredito = $tipo === 'cartao_credito';
        $isCarne = in_array($tipo, ['boleto', 'cheque', 'crediario'], true);
        $isPix = $tipo === 'pix';

        return [
            // Conta destino / movimento: válidos para qualquer tipo (destino financeiro).
            'conta_destino' => true,
            // Campos próprios do cartão / TEF.
            'taxa_cartao' => $isCartao,
            'controle_taxas_cartao' => $isCartao,
            'prazo_cartao' => $isCartao,
            'usa_tef' => $isCartao,
            'usa_pos' => $isCartao,
            'usa_super_tef' => $isCartao,
            'considerar_a_vista' => $isCartaoCredito,
            'bandeiras' => $isCartao,
            // Cartão segue o mesmo financeiro do carnê: flag Financeiro ou Tabela de Prazo.
            'max_parcelas' => $isCartao || $isCarne,
            'intervalo_parcelas' => $isCartao || $isCarne,
            'modo_prazo' => $isCartao || $isCarne,
            'tabelas_prazo' => $isCartao || $isCarne,
            // QR Code PDV: exclusivo PIX (PdvFinalizarPagamentosHelper::isFormaPixGerarQrcodePdv).
            'gerar_qrcode_pdv' => $isPix,
            // NFC-e (PDV): no PDV online, forma com valor força transmissão automática.
            'nfce' => true,
            'aparece_contas_receber' => true,
        ];
    }
}

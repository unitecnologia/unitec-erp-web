<?php

namespace App\Support\TikTokShop;

use App\Models\FormaPagamento;
use App\Models\Person;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * TikTok Shop: cadastro financeiro do repasse. A TikTok paga o lojista, não o comprador; por isso o Contas a Receber
 * do pedido fica em nome da pessoa "TIKTOK SHOP" (nunca do comprador nem do Consumidor Final).
 *
 * Idempotente: só cria o que não existe e nunca altera cadastro existente. É chamado apenas por quem usa a
 * integração (rotina de pedidos da Loja Virtual TikTok e faturamento de pedido TikTok).
 */
class TiktokFinanceiroCadastro
{
    public const NOME = 'TIKTOK SHOP';

    private const CACHE_OK = 'tiktok:cadastro-financeiro:ok';

    /**
     * Garante pessoa e forma de pagamento (cheque barato: 2 consultas). Lança erro se não conseguir.
     *
     * @return array{pessoa: Person, forma: FormaPagamento}
     */
    public function garantir(): array
    {
        $pessoa = $this->pessoa() ?? $this->criarPessoa();
        $forma = $this->forma() ?? $this->criarForma();

        Cache::put(self::CACHE_OK, 1, now()->addHours(6));

        return ['pessoa' => $pessoa, 'forma' => $forma];
    }

    /** Para a rotina de pedidos: no máximo uma conferência a cada 6 h por servidor. */
    public function garantirSeNecessario(): void
    {
        if (Cache::get(self::CACHE_OK) === null) {
            $this->garantir();
        }
    }

    public function pessoa(): ?Person
    {
        return Person::query()
            ->whereRaw('UPPER(TRIM(nome_razao)) = ?', [self::NOME])
            ->where('is_cliente', true)
            ->orderBy('id')
            ->first();
    }

    public function forma(): ?FormaPagamento
    {
        return FormaPagamento::query()
            ->whereRaw('UPPER(TRIM(descricao)) = ?', [self::NOME])
            ->orderByDesc('ativo')
            ->orderBy('id')
            ->first();
    }

    private function criarPessoa(): Person
    {
        return DB::transaction(function (): Person {
            return $this->pessoa() ?? Person::query()->create([
                'codigo' => Person::nextCodigo(),
                'pessoa_tipo' => Person::PESSOA_JURIDICA,
                'nome_razao' => self::NOME,
                'apelido_fantasia' => self::NOME,
                'is_cliente' => true,
                'is_parceiro' => true,
                'ativo' => true,
                'observacoes' => 'Cadastro financeiro automático da integração TikTok Shop: recebimento dos repasses da plataforma. Não é comprador.',
            ]);
        });
    }

    /**
     * Não aparece na venda (PDV/Tela de Venda/mobile): é usada só pela integração.
     */
    private function criarForma(): FormaPagamento
    {
        return DB::transaction(function (): FormaPagamento {
            return $this->forma() ?? FormaPagamento::query()->create([
                'codigo' => (int) (FormaPagamento::query()->max('codigo') ?? 0) + 1,
                'descricao' => self::NOME,
                'tipo' => null,
                'tipo_movimento' => 'contas_receber',
                'modo_prazo' => FormaPagamento::MODO_PRAZO_TABELA,
                'repasse_taxa_cartao' => FormaPagamento::REPASSE_TAXA_NAO,
                'taxa_cartao' => 0,
                'controle_taxas_cartao' => false,
                'prazo_cartao' => 0,
                'max_parcelas' => 1,
                'intervalo_parcelas' => 0,
                'considerar_a_vista' => false,
                'aparece_venda' => false,
                'aparece_contas_receber' => true,
                'disponivel_mobile' => false,
                'gerar_qrcode_pdv' => false,
                'nfce' => false,
                'nao_pagar_comissao' => false,
                'ativo' => true,
            ]);
        });
    }
}

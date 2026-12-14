<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * TikTok Shop - Etapa 5.1 (consulta e armazenamento dos repasses). Somente leitura da API e gravacao local:
 * nada de baixa, estorno ou Livro Caixa.
 *
 * - loja_virtual_tiktok_repasses: um registro por repasse (statement) da TikTok. UNIQUE(loja, statement) impede
 *   duplicidade; acompanha o pagamento (PROCESSING -> PAID/FAILED) e se os itens ja foram baixados da API.
 * - loja_virtual_tiktok_repasse_itens: transacoes do repasse (pedido, ajuste ou reserva) com os valores separados
 *   e o vinculo com o pedido (Monitor) e o titulo do Contas a Receber. UNIQUE(repasse, chave) impede duplicidade.
 * Nenhuma tabela existente e alterada.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('loja_virtual_tiktok_repasses')) {
            Schema::create('loja_virtual_tiktok_repasses', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('loja_virtual_id');
                $table->string('statement_id', 40);
                // Instante de geracao do repasse (unix, UTC): base da consulta incremental.
                $table->unsignedBigInteger('statement_time');
                $table->string('moeda', 3)->default('BRL');
                // PAID, PROCESSING ou FAILED (como a TikTok informa).
                $table->string('status_pagamento', 15)->nullable();
                $table->string('payment_id', 40)->nullable();
                $table->timestamp('pago_em')->nullable();
                // Totais do repasse (sinais como a TikTok devolve; o liquido e o valor oficial, nunca recalculado).
                $table->decimal('valor_receita', 14, 2)->default(0);
                $table->decimal('valor_taxas', 14, 2)->default(0);
                $table->decimal('valor_frete', 14, 2)->default(0);
                $table->decimal('valor_ajustes', 14, 2)->default(0);
                $table->decimal('valor_liquido', 14, 2)->default(0);
                $table->decimal('valor_reserva', 14, 2)->default(0);
                $table->decimal('valor_a_pagar', 14, 2)->nullable();
                $table->unsignedInteger('itens_total')->nullable();
                $table->unsignedInteger('itens_gravados')->default(0);
                $table->timestamp('itens_completos_em')->nullable();
                $table->timestamp('consultado_em')->nullable();
                $table->string('ultimo_erro', 255)->nullable();
                $table->timestamps();

                $table->unique(['loja_virtual_id', 'statement_id'], 'lvtr_loja_statement_unique');
                $table->index(['loja_virtual_id', 'statement_time'], 'lvtr_loja_tempo_idx');
                $table->index(['loja_virtual_id', 'status_pagamento'], 'lvtr_loja_status_idx');
                $table->foreign('loja_virtual_id', 'lvtr_loja_fk')->references('id')->on('lojas_virtuais')->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable('loja_virtual_tiktok_repasse_itens')) {
            Schema::create('loja_virtual_tiktok_repasse_itens', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('repasse_id');
                $table->unsignedBigInteger('loja_virtual_id');
                // Id da transacao na TikTok (ou hash estavel quando ela nao informar).
                $table->string('chave', 64);
                // ORDER, RESERVE ou o tipo do ajuste (CHARGE_BACK, PLATFORM_PENALTY...).
                $table->string('tipo', 60);
                $table->string('tiktok_order_id', 40)->nullable();
                $table->timestamp('pedido_em')->nullable();
                $table->string('ajuste_id', 40)->nullable();
                $table->string('reserva_id', 40)->nullable();
                $table->string('reserva_status', 15)->nullable();
                $table->timestamp('reserva_liberacao_em')->nullable();
                // Vinculo com o ERP (preenchido quando o pedido/titulo existe; refeito nas rodadas seguintes).
                $table->unsignedBigInteger('forca_vendas_order_id')->nullable();
                $table->unsignedBigInteger('conta_receber_id')->nullable();
                // Pedido que ja tinha sido liquidado em repasse anterior (ajuste/reembolso posterior).
                $table->boolean('ajuste_posterior')->default(false);
                $table->decimal('valor_bruto', 14, 2)->default(0);
                $table->decimal('valor_desconto', 14, 2)->default(0);
                $table->decimal('valor_desconto_plataforma', 14, 2)->default(0);
                $table->decimal('valor_reembolso', 14, 2)->default(0);
                $table->decimal('valor_receita', 14, 2)->default(0);
                $table->decimal('valor_frete', 14, 2)->default(0);
                $table->decimal('valor_comissao', 14, 2)->default(0);
                $table->decimal('valor_taxa_item', 14, 2)->default(0);
                $table->decimal('valor_taxas', 14, 2)->default(0);
                $table->decimal('valor_ajuste', 14, 2)->default(0);
                $table->decimal('valor_reserva', 14, 2)->default(0);
                $table->decimal('valor_liquido', 14, 2)->default(0);
                // Somente os componentes diferentes de zero (taxas, impostos e frete), em JSON curto.
                $table->text('detalhe')->nullable();
                $table->timestamps();

                $table->unique(['repasse_id', 'chave'], 'lvtri_repasse_chave_unique');
                $table->index(['loja_virtual_id', 'tiktok_order_id'], 'lvtri_loja_pedido_idx');
                $table->index('conta_receber_id', 'lvtri_cr_idx');
                $table->index('forca_vendas_order_id', 'lvtri_fv_idx');
                $table->foreign('repasse_id', 'lvtri_repasse_fk')->references('id')->on('loja_virtual_tiktok_repasses')->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('loja_virtual_tiktok_repasse_itens');
        Schema::dropIfExists('loja_virtual_tiktok_repasses');
    }
};

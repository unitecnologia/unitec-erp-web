<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * TikTok Shop — Etapa 3 (pedidos). Só acrescenta colunas anuláveis em forca_vendas_orders (o Monitor de Pedidos):
 * - loja_virtual_id + tiktok_order_id: origem e loja; ÚNICOS juntos (um pedido TikTok nunca entra duas vezes na loja).
 * - tiktok_atualizado_em: update_time da TikTok já processado (ignora pedido que não mudou).
 * - integracao_pendencia: código curto da pendência exibida no Monitor (reserva, itens sem vínculo, conferir...).
 * Pedidos de outras origens ficam com tudo nulo (nenhuma regra existente muda).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('forca_vendas_orders')) {
            return;
        }

        Schema::table('forca_vendas_orders', function (Blueprint $table): void {
            if (! Schema::hasColumn('forca_vendas_orders', 'loja_virtual_id')) {
                $table->unsignedBigInteger('loja_virtual_id')->nullable()->after('meli_order_id');
            }

            if (! Schema::hasColumn('forca_vendas_orders', 'tiktok_order_id')) {
                $table->string('tiktok_order_id', 32)->nullable()->after('loja_virtual_id');
            }

            if (! Schema::hasColumn('forca_vendas_orders', 'tiktok_atualizado_em')) {
                $table->unsignedBigInteger('tiktok_atualizado_em')->nullable()->after('tiktok_order_id');
            }

            if (! Schema::hasColumn('forca_vendas_orders', 'integracao_pendencia')) {
                $table->string('integracao_pendencia', 30)->nullable()->after('tiktok_atualizado_em');
            }
        });

        Schema::table('forca_vendas_orders', function (Blueprint $table): void {
            if (! Schema::hasIndex('forca_vendas_orders', 'fvo_loja_tiktok_order_unique')) {
                $table->unique(['loja_virtual_id', 'tiktok_order_id'], 'fvo_loja_tiktok_order_unique');
            }

            if (! Schema::hasIndex('forca_vendas_orders', 'fvo_loja_pendencia_idx')) {
                $table->index(['loja_virtual_id', 'integracao_pendencia'], 'fvo_loja_pendencia_idx');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('forca_vendas_orders')) {
            return;
        }

        Schema::table('forca_vendas_orders', function (Blueprint $table): void {
            if (Schema::hasIndex('forca_vendas_orders', 'fvo_loja_tiktok_order_unique')) {
                $table->dropUnique('fvo_loja_tiktok_order_unique');
            }

            if (Schema::hasIndex('forca_vendas_orders', 'fvo_loja_pendencia_idx')) {
                $table->dropIndex('fvo_loja_pendencia_idx');
            }
        });

        Schema::table('forca_vendas_orders', function (Blueprint $table): void {
            foreach (['integracao_pendencia', 'tiktok_atualizado_em', 'tiktok_order_id', 'loja_virtual_id'] as $coluna) {
                if (Schema::hasColumn('forca_vendas_orders', $coluna)) {
                    $table->dropColumn($coluna);
                }
            }
        });
    }
};

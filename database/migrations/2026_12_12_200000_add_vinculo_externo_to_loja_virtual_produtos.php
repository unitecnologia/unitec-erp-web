<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Vínculo do produto da loja virtual com o produto/SKU da plataforma externa (TikTok Shop) e o
 * último preço/estoque enviado (para enviar só o que mudou). Reaproveita loja_virtual_produtos:
 * não cria tabela nova nem duplica produto.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('loja_virtual_produtos') || Schema::hasColumn('loja_virtual_produtos', 'externo_sku_id')) {
            return;
        }

        Schema::table('loja_virtual_produtos', function (Blueprint $table): void {
            $table->string('externo_produto_id', 40)->nullable()->after('ordem');
            $table->string('externo_sku_id', 40)->nullable()->after('externo_produto_id');
            $table->string('externo_sku', 120)->nullable()->after('externo_sku_id');
            $table->string('externo_deposito_id', 40)->nullable()->after('externo_sku');
            $table->string('externo_moeda', 3)->nullable()->after('externo_deposito_id');

            $table->decimal('sync_preco', 12, 2)->nullable()->after('externo_moeda');
            $table->unsignedInteger('sync_estoque')->nullable()->after('sync_preco');
            $table->timestamp('sync_em')->nullable()->after('sync_estoque');
            $table->string('sync_erro', 255)->nullable()->after('sync_em');
            $table->timestamp('sync_erro_em')->nullable()->after('sync_erro');
            $table->string('sync_erro_chave', 32)->nullable()->after('sync_erro_em');

            $table->unique(['loja_virtual_id', 'externo_sku_id'], 'lvp_loja_externo_sku_unique');
        });
    }

    public function down(): void
    {
        // Intencionalmente vazio: nunca remover vínculos já feitos com a plataforma.
    }
};

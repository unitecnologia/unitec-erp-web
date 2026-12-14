<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * TikTok Shop — Etapa 4.1.
 *
 * - loja_virtual_tiktok_nfe_envios: controle do envio do XML da NF-e (modelo 55 autorizada) à TikTok, por
 *   pedido + pacote + chave. UNIQUE(loja, pedido, chave) impede duplicidade; o XML NÃO é copiado para cá
 *   (continua só em nfes.xml, intocado).
 * - loja_virtual_tiktok_pacotes: dados do(s) pacote(s) do pedido (ids e logística informados na própria
 *   consulta de pedidos), guardados para a futura expedição. Nenhuma tabela existente é alterada.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('loja_virtual_tiktok_pacotes')) {
            Schema::create('loja_virtual_tiktok_pacotes', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('loja_virtual_id');
                $table->unsignedBigInteger('forca_vendas_order_id')->nullable();
                $table->string('tiktok_order_id', 40);
                $table->string('package_id', 40);
                $table->string('tracking_number', 80)->nullable();
                $table->string('shipping_provider_id', 40)->nullable();
                $table->string('shipping_provider', 120)->nullable();
                $table->string('shipping_type', 30)->nullable();
                $table->string('fulfillment_type', 50)->nullable();
                $table->string('delivery_option_id', 40)->nullable();
                $table->string('delivery_option_name', 120)->nullable();
                $table->string('warehouse_id', 40)->nullable();
                $table->unsignedBigInteger('rts_time')->nullable();
                $table->unsignedBigInteger('rts_sla_time')->nullable();
                $table->unsignedBigInteger('tts_sla_time')->nullable();
                $table->unsignedBigInteger('collection_due_time')->nullable();
                $table->timestamps();

                $table->unique(['loja_virtual_id', 'package_id'], 'lvtp_loja_pacote_unique');
                $table->index(['loja_virtual_id', 'tiktok_order_id'], 'lvtp_loja_pedido_idx');
                $table->foreign('loja_virtual_id', 'lvtp_loja_fk')->references('id')->on('lojas_virtuais')->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable('loja_virtual_tiktok_nfe_envios')) {
            Schema::create('loja_virtual_tiktok_nfe_envios', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('loja_virtual_id');
                $table->unsignedBigInteger('forca_vendas_order_id');
                $table->string('tiktok_order_id', 40);
                $table->string('package_id', 40)->nullable();
                $table->unsignedBigInteger('nfe_id');
                $table->string('chave', 44);
                // pendente (fila / aguardando nova tentativa), enviado, processando, aceito, rejeitado, erro, dispensado
                $table->string('status', 15)->default('pendente');
                $table->unsignedSmallInteger('tentativas')->default(0);
                $table->timestamp('proxima_tentativa_em')->nullable();
                $table->timestamp('ultima_tentativa_em')->nullable();
                $table->timestamp('enviado_em')->nullable();
                $table->timestamp('verificado_em')->nullable();
                $table->timestamp('confirmado_em')->nullable();
                $table->string('ultimo_erro', 255)->nullable();
                $table->timestamps();

                $table->unique(['loja_virtual_id', 'tiktok_order_id', 'chave'], 'lvtne_loja_pedido_chave_unique');
                $table->index(['loja_virtual_id', 'status', 'proxima_tentativa_em'], 'lvtne_fila_idx');
                $table->index('forca_vendas_order_id', 'lvtne_fv_idx');
                $table->foreign('loja_virtual_id', 'lvtne_loja_fk')->references('id')->on('lojas_virtuais')->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('loja_virtual_tiktok_nfe_envios');
        Schema::dropIfExists('loja_virtual_tiktok_pacotes');
    }
};

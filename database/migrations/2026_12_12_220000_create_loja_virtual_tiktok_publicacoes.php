<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Publicação de produtos do ERP na TikTok Shop: dados que a TikTok exige e o cadastro do produto não
 * tem (categoria, atributos, dimensões), chave de idempotência (evita anúncio duplicado em nova
 * tentativa), imagem já enviada e situação. Uma linha por produto da loja virtual; o produto, o
 * preço e o estoque continuam sendo os do ERP (nada é duplicado).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('loja_virtual_tiktok_publicacoes')) {
            return;
        }

        Schema::create('loja_virtual_tiktok_publicacoes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('loja_virtual_id')->constrained('lojas_virtuais')->cascadeOnDelete();
            $table->unsignedBigInteger('product_id');

            // nao_publicado | em_analise | publicado | erro
            $table->string('situacao', 20)->default('nao_publicado');
            $table->string('tiktok_status', 30)->nullable();
            $table->string('erro', 255)->nullable();
            $table->timestamp('erro_em')->nullable();

            // Gerada antes do envio e reutilizada em nova tentativa; zerada quando a TikTok recusa.
            $table->string('chave_idempotencia', 64)->nullable();

            $table->string('categoria_id', 30)->nullable();
            $table->string('categoria_nome', 160)->nullable();
            $table->string('categoria_versao', 4)->nullable();
            $table->json('atributos')->nullable();

            $table->decimal('peso_kg', 8, 3)->nullable();
            $table->unsignedSmallInteger('comprimento_cm')->nullable();
            $table->unsignedSmallInteger('largura_cm')->nullable();
            $table->unsignedSmallInteger('altura_cm')->nullable();

            $table->string('imagem_uri', 255)->nullable();
            $table->string('imagem_hash', 40)->nullable();

            $table->timestamp('enviado_em')->nullable();
            $table->timestamp('verificado_em')->nullable();
            $table->timestamps();

            $table->unique(['loja_virtual_id', 'product_id'], 'lvtp_loja_produto_unique');
            $table->index(['loja_virtual_id', 'situacao'], 'lvtp_loja_situacao_idx');
        });
    }

    public function down(): void
    {
        // Intencionalmente vazio: nunca remover o histórico de publicações.
    }
};

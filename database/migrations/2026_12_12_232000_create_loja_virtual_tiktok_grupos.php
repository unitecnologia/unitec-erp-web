<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Correspondência "grupo do ERP → categoria da TikTok Shop", por loja. Memoriza a categoria (e os
 * atributos obrigatórios informados) para os próximos produtos do mesmo grupo. O cadastro de produtos
 * não é alterado: o grupo continua sendo só o texto já existente em products.grupo.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('loja_virtual_tiktok_grupos')) {
            Schema::create('loja_virtual_tiktok_grupos', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('loja_virtual_id');
                $table->string('grupo', 191);
                $table->string('grupo_chave', 191);
                $table->string('categoria_id', 30);
                $table->string('categoria_nome', 160)->nullable();
                $table->string('categoria_versao', 4)->nullable();
                $table->json('atributos')->nullable();
                $table->timestamps();

                $table->unique(['loja_virtual_id', 'grupo_chave'], 'lvtg_loja_grupo_unique');
                $table->foreign('loja_virtual_id', 'lvtg_loja_fk')->references('id')->on('lojas_virtuais')->cascadeOnDelete();
            });
        }

        if (Schema::hasTable('loja_virtual_tiktok_publicacoes') && ! Schema::hasColumn('loja_virtual_tiktok_publicacoes', 'categoria_do_grupo')) {
            Schema::table('loja_virtual_tiktok_publicacoes', function (Blueprint $table): void {
                $table->boolean('categoria_do_grupo')->default(false)->after('categoria_versao');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('loja_virtual_tiktok_publicacoes') && Schema::hasColumn('loja_virtual_tiktok_publicacoes', 'categoria_do_grupo')) {
            Schema::table('loja_virtual_tiktok_publicacoes', function (Blueprint $table): void {
                $table->dropColumn('categoria_do_grupo');
            });
        }

        Schema::dropIfExists('loja_virtual_tiktok_grupos');
    }
};

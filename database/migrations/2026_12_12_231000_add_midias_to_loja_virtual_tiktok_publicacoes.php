<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Identificadores devolvidos pela TikTok para as mídias adicionais (URI das fotos e id do vídeo).
 * Os arquivos NÃO são guardados: só o suficiente para não reenviar a mesma mídia numa nova tentativa.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('loja_virtual_tiktok_publicacoes') || Schema::hasColumn('loja_virtual_tiktok_publicacoes', 'midias')) {
            return;
        }

        Schema::table('loja_virtual_tiktok_publicacoes', function (Blueprint $table): void {
            $table->json('midias')->nullable()->after('imagem_hash');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('loja_virtual_tiktok_publicacoes') && Schema::hasColumn('loja_virtual_tiktok_publicacoes', 'midias')) {
            Schema::table('loja_virtual_tiktok_publicacoes', function (Blueprint $table): void {
                $table->dropColumn('midias');
            });
        }
    }
};

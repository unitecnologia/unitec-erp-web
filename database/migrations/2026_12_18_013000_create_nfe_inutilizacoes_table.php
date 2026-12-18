<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Protocolo e XML procInutNFe das inutilizações de NF-e.
 * Não preenche inutilizações antigas: só grava o retorno real da SEFAZ daqui em diante.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('nfe_inutilizacoes')) {
            return;
        }

        Schema::create('nfe_inutilizacoes', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->string('modelo', 2)->default('55');
            $table->unsignedSmallInteger('serie');
            $table->unsignedTinyInteger('ambiente');
            $table->unsignedInteger('numero_inicial');
            $table->unsignedInteger('numero_final');
            $table->string('protocolo', 30)->nullable();
            $table->string('status_codigo', 5)->nullable();
            $table->string('justificativa', 255)->nullable();
            $table->longText('xml')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamps();

            $table->index(['empresa_id', 'serie', 'ambiente'], 'nfe_inutilizacao_faixa_idx');
            $table->index(['empresa_id', 'created_at'], 'nfe_inutilizacao_periodo_idx');
        });
    }

    public function down(): void
    {
        // Tabela fiscal: o rollback não apaga protocolo nem XML de inutilização.
    }
};

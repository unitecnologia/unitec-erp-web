<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Linha unica (id = 1) que coordena servidor e estacoes no mesmo banco:
 * versao do schema aplicada com sucesso, estado da atualizacao e revisao do HOTFIX do servidor.
 * O servidor e a autoridade; as estacoes so leem.
 *
 * NAO ALTERAR: esta migration ja foi executada. Colunas e tabelas novas entram em migrations novas
 * (ver 2026_12_14_230000_complete_erp_schema_estado_and_create_cupons_ativos).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('erp_schema_estado')) {
            return;
        }

        Schema::create('erp_schema_estado', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->string('versao_schema', 40)->nullable();
            $table->string('estado', 20)->default('ok'); // ok | drenando | atualizando | falha
            $table->string('versao_alvo', 40)->nullable();
            $table->string('mensagem', 500)->nullable();
            $table->string('node_id', 64)->nullable();
            $table->string('hotfix_versao_base', 40)->nullable();
            $table->unsignedInteger('hotfix_revisao')->nullable();
            $table->string('hotfix_id', 80)->nullable();
            $table->string('hotfix_sha256', 64)->nullable();
            $table->dateTime('iniciado_em')->nullable();
            $table->dateTime('atualizado_em')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('erp_schema_estado');
    }
};

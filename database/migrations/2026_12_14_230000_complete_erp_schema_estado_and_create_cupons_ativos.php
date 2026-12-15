<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Complementa o estado compartilhado de atualizacao em instalacoes que ja executaram a migration
 * 2026_12_14_220000 (sem editar migration ja executada):
 *  - assinatura do pacote EXATO aplicado pelo servidor (estacoes baixam e validam o mesmo ZIP);
 *  - marcador de cupom em andamento no PDV (a venda so e gravada ao finalizar; o cupom vive na sessao).
 *
 * Idempotente: so cria o que falta.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('erp_schema_estado')) {
            (require database_path('migrations/2026_12_14_220000_create_erp_schema_estado_table.php'))->up();
        }

        $colunas = [
            'pacote_versao' => fn (Blueprint $t) => $t->string('pacote_versao', 40)->nullable(),
            'pacote_sha256' => fn (Blueprint $t) => $t->string('pacote_sha256', 64)->nullable(),
            'pacote_size' => fn (Blueprint $t) => $t->unsignedBigInteger('pacote_size')->nullable(),
            'pacote_token' => fn (Blueprint $t) => $t->string('pacote_token', 64)->nullable(),
        ];

        foreach ($colunas as $coluna => $definir) {
            if (! Schema::hasColumn('erp_schema_estado', $coluna)) {
                Schema::table('erp_schema_estado', function (Blueprint $table) use ($definir): void {
                    $definir($table);
                });
            }
        }

        if (! Schema::hasTable('erp_cupons_ativos')) {
            Schema::create('erp_cupons_ativos', function (Blueprint $table): void {
                $table->string('sessao', 100)->primary();
                $table->unsignedBigInteger('user_id')->index();
                $table->string('node_id', 64)->nullable();
                $table->dateTime('atualizado_em');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('erp_cupons_ativos');
    }
};

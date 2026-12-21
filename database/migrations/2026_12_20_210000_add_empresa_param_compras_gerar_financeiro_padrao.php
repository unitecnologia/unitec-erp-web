<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Compras: "Gerar financeiro nas compras por padrão".
 * Default true — clientes atuais continuam abrindo a nota com Gerar Financeiro marcado.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('empresas') || Schema::hasColumn('empresas', 'param_compras_gerar_financeiro_padrao')) {
            return;
        }

        Schema::table('empresas', function (Blueprint $table): void {
            $table->boolean('param_compras_gerar_financeiro_padrao')->default(true);
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('empresas') || ! Schema::hasColumn('empresas', 'param_compras_gerar_financeiro_padrao')) {
            return;
        }

        Schema::table('empresas', function (Blueprint $table): void {
            $table->dropColumn('param_compras_gerar_financeiro_padrao');
        });
    }
};

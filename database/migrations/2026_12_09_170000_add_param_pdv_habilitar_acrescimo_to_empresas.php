<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Expõe no cadastro o flag já lido por PdvConfig::habilitarAcrescimoVenda().
 * Default false: clientes sem o parâmetro mantêm o comportamento atual (acréscimo off).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('empresas') || Schema::hasColumn('empresas', 'param_pdv_habilitar_acrescimo')) {
            return;
        }

        Schema::table('empresas', function (Blueprint $table): void {
            $col = $table->boolean('param_pdv_habilitar_acrescimo')->default(false);
            if (Schema::hasColumn('empresas', 'param_pdv_habilitar_desconto')) {
                $col->after('param_pdv_habilitar_desconto');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('empresas') || ! Schema::hasColumn('empresas', 'param_pdv_habilitar_acrescimo')) {
            return;
        }

        Schema::table('empresas', function (Blueprint $table): void {
            $table->dropColumn('param_pdv_habilitar_acrescimo');
        });
    }
};

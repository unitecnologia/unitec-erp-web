<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Acréscimo do PDV fica sempre disponível. O repasse segue só a forma de pagamento.
 * Não altera vendas, descontos nem o fechamento já gravado.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('empresas')) {
            return;
        }

        $drops = [];
        foreach (['param_pdv_habilitar_acrescimo', 'param_acrescimo_maximo'] as $column) {
            if (Schema::hasColumn('empresas', $column)) {
                $drops[] = $column;
            }
        }

        if ($drops === []) {
            return;
        }

        Schema::table('empresas', function (Blueprint $table) use ($drops): void {
            $table->dropColumn($drops);
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('empresas')) {
            return;
        }

        Schema::table('empresas', function (Blueprint $table): void {
            if (! Schema::hasColumn('empresas', 'param_pdv_habilitar_acrescimo')) {
                $table->boolean('param_pdv_habilitar_acrescimo')->default(false);
            }
            if (! Schema::hasColumn('empresas', 'param_acrescimo_maximo')) {
                $table->decimal('param_acrescimo_maximo', 12, 2)->default('0.00');
            }
        });
    }
};

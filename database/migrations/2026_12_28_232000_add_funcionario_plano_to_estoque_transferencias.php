<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Funcionário responsável e plano de contas da transferência.
 * O plano fica só no documento — a confirmação interna não gera financeiro.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('estoque_transferencias')) {
            return;
        }

        Schema::table('estoque_transferencias', function (Blueprint $table): void {
            if (! Schema::hasColumn('estoque_transferencias', 'funcionario_id')) {
                $table->unsignedBigInteger('funcionario_id')->nullable()->after('usuario_id');
            }
            if (! Schema::hasColumn('estoque_transferencias', 'plano_conta_id')) {
                $table->unsignedBigInteger('plano_conta_id')->nullable()->after('funcionario_id');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('estoque_transferencias')) {
            return;
        }

        Schema::table('estoque_transferencias', function (Blueprint $table): void {
            foreach (['plano_conta_id', 'funcionario_id'] as $col) {
                if (Schema::hasColumn('estoque_transferencias', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};

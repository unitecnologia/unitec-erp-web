<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tipo de preço, valores e aceite da transferência.
 * Aceite só é preenchido no recebimento efetivo — a confirmação interna não grava aceite.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('estoque_transferencias')) {
            Schema::table('estoque_transferencias', function (Blueprint $table): void {
                if (! Schema::hasColumn('estoque_transferencias', 'tipo_preco')) {
                    $table->string('tipo_preco', 20)->default('custo')->after('modo');
                }
                if (! Schema::hasColumn('estoque_transferencias', 'valor_total')) {
                    $table->decimal('valor_total', 15, 2)->default(0)->after('tipo_preco');
                }
                if (! Schema::hasColumn('estoque_transferencias', 'aceite_por')) {
                    $table->unsignedBigInteger('aceite_por')->nullable()->after('confirmado_por');
                }
                if (! Schema::hasColumn('estoque_transferencias', 'aceite_em')) {
                    $table->timestamp('aceite_em')->nullable()->after('aceite_por');
                }
            });
        }

        if (Schema::hasTable('estoque_transferencia_itens')) {
            Schema::table('estoque_transferencia_itens', function (Blueprint $table): void {
                if (! Schema::hasColumn('estoque_transferencia_itens', 'valor_unitario')) {
                    $table->decimal('valor_unitario', 15, 4)->nullable()->after('qtd');
                }
                if (! Schema::hasColumn('estoque_transferencia_itens', 'valor_total')) {
                    $table->decimal('valor_total', 15, 2)->nullable()->after('valor_unitario');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('estoque_transferencia_itens')) {
            Schema::table('estoque_transferencia_itens', function (Blueprint $table): void {
                if (Schema::hasColumn('estoque_transferencia_itens', 'valor_total')) {
                    $table->dropColumn('valor_total');
                }
                if (Schema::hasColumn('estoque_transferencia_itens', 'valor_unitario')) {
                    $table->dropColumn('valor_unitario');
                }
            });
        }

        if (Schema::hasTable('estoque_transferencias')) {
            Schema::table('estoque_transferencias', function (Blueprint $table): void {
                foreach (['aceite_em', 'aceite_por', 'valor_total', 'tipo_preco'] as $col) {
                    if (Schema::hasColumn('estoque_transferencias', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};

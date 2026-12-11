<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reserva de peças de OS no mesmo estoque_reservas do Força de Vendas.
 * Baixa física continua só no faturamento oficial da OS.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('estoque_reservas')) {
            return;
        }

        Schema::table('estoque_reservas', function (Blueprint $table): void {
            if (! Schema::hasColumn('estoque_reservas', 'ordem_servico_id')) {
                $table->unsignedBigInteger('ordem_servico_id')->nullable()->after('orcamento_item_id');
                $table->index('ordem_servico_id', 'estoque_reservas_os_id_idx');
            }
            if (! Schema::hasColumn('estoque_reservas', 'ordem_servico_item_id')) {
                $table->unsignedBigInteger('ordem_servico_item_id')->nullable()->after('ordem_servico_id');
                $table->index('ordem_servico_item_id', 'estoque_reservas_os_item_id_idx');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('estoque_reservas')) {
            return;
        }

        Schema::table('estoque_reservas', function (Blueprint $table): void {
            if (Schema::hasColumn('estoque_reservas', 'ordem_servico_item_id')) {
                $table->dropIndex('estoque_reservas_os_item_id_idx');
                $table->dropColumn('ordem_servico_item_id');
            }
            if (Schema::hasColumn('estoque_reservas', 'ordem_servico_id')) {
                $table->dropIndex('estoque_reservas_os_id_idx');
                $table->dropColumn('ordem_servico_id');
            }
        });
    }
};

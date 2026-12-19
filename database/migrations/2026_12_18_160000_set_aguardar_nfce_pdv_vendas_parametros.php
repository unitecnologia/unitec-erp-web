<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `aguardar` passa a ser o tempo máximo de resposta da NFC-e no fechamento do PDV. O valor anterior
 * nunca foi lido pelo emissor, então todas as empresas começam no padrão de 7 segundos.
 * `intervalo`, `tentativas` e `ajustar_auto` ficam no banco, sem uso, por compatibilidade.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('vendas_parametros') || ! Schema::hasColumn('vendas_parametros', 'aguardar')) {
            return;
        }

        DB::table('vendas_parametros')->update(['aguardar' => 7]);
    }

    public function down(): void
    {
        // O valor anterior não tinha efeito; nada a restaurar.
    }
};

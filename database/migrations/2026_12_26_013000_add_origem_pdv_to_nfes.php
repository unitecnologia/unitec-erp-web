<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('nfes')) {
            return;
        }

        if (! Schema::hasColumn('nfes', 'origem_pdv')) {
            Schema::table('nfes', function (Blueprint $table): void {
                $table->boolean('origem_pdv')->default(false)->after('pdv_venda_id');
            });
        }

        if (Schema::hasColumn('nfes', 'origem_pdv') && Schema::hasColumn('nfes', 'pdv_venda_id')) {
            DB::table('nfes')
                ->whereNotNull('pdv_venda_id')
                ->where('obs_contribuinte', 'like', 'Venda PDV nº%')
                ->update(['origem_pdv' => true]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('nfes') && Schema::hasColumn('nfes', 'origem_pdv')) {
            Schema::table('nfes', function (Blueprint $table): void {
                $table->dropColumn('origem_pdv');
            });
        }
    }
};

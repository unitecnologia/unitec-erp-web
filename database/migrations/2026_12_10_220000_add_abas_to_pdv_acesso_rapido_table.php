<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('pdv_acesso_rapido')) {
            return;
        }

        Schema::table('pdv_acesso_rapido', function (Blueprint $table): void {
            if (! Schema::hasColumn('pdv_acesso_rapido', 'abas')) {
                $table->json('abas')->nullable()->after('itens');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('pdv_acesso_rapido')) {
            return;
        }

        Schema::table('pdv_acesso_rapido', function (Blueprint $table): void {
            if (Schema::hasColumn('pdv_acesso_rapido', 'abas')) {
                $table->dropColumn('abas');
            }
        });
    }
};

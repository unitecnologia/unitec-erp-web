<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('pdv_caixa_movimentos') || ! Schema::hasTable('users')) {
            return;
        }

        if (Schema::hasColumn('pdv_caixa_movimentos', 'user_id')) {
            return;
        }

        Schema::table('pdv_caixa_movimentos', function (Blueprint $table): void {
            $table->foreignId('user_id')
                ->nullable()
                ->after('pdv_caixa_sessao_id')
                ->constrained('users')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('pdv_caixa_movimentos') || ! Schema::hasColumn('pdv_caixa_movimentos', 'user_id')) {
            return;
        }

        Schema::table('pdv_caixa_movimentos', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('user_id');
        });
    }
};

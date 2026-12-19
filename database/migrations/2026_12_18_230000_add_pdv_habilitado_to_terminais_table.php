<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PDV por terminal (não por usuário): o mesmo login pode operar o PDV no caixa e não no escritório.
 * Padrão habilitado preserva o comportamento atual de todos os clientes.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('terminais') || Schema::hasColumn('terminais', 'pdv_habilitado')) {
            return;
        }

        Schema::table('terminais', function (Blueprint $table): void {
            $table->boolean('pdv_habilitado')->default(true)->after('pdv');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('terminais') || ! Schema::hasColumn('terminais', 'pdv_habilitado')) {
            return;
        }

        Schema::table('terminais', function (Blueprint $table): void {
            $table->dropColumn('pdv_habilitado');
        });
    }
};

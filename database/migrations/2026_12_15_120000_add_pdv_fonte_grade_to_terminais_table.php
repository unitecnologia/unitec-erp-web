<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('terminais')) {
            return;
        }

        Schema::table('terminais', function (Blueprint $table): void {
            if (! Schema::hasColumn('terminais', 'pdv_fonte_grade')) {
                $table->string('pdv_fonte_grade', 20)->default('normal')->after('imprime');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('terminais') || ! Schema::hasColumn('terminais', 'pdv_fonte_grade')) {
            return;
        }

        Schema::table('terminais', function (Blueprint $table): void {
            $table->dropColumn('pdv_fonte_grade');
        });
    }
};

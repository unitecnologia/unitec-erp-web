<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dimensões da embalagem para envio (cm), opcionais. Usadas na publicação da TikTok Shop.
 * Não existia coluna equivalente em `products` (só `peso_kg`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            if (! Schema::hasColumn('products', 'altura_cm')) {
                $table->decimal('altura_cm', 8, 2)->nullable()->after('peso_kg');
            }

            if (! Schema::hasColumn('products', 'largura_cm')) {
                $table->decimal('largura_cm', 8, 2)->nullable()->after('altura_cm');
            }

            if (! Schema::hasColumn('products', 'comprimento_cm')) {
                $table->decimal('comprimento_cm', 8, 2)->nullable()->after('largura_cm');
            }
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            foreach (['comprimento_cm', 'largura_cm', 'altura_cm'] as $coluna) {
                if (Schema::hasColumn('products', $coluna)) {
                    $table->dropColumn($coluna);
                }
            }
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Desconto automático no fechamento do PDV (F7), por finalizadora.
 * Desligado por padrão; percentual só vale com a flag habilitada.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('formas_pagamento')) {
            return;
        }

        Schema::table('formas_pagamento', function (Blueprint $table): void {
            if (! Schema::hasColumn('formas_pagamento', 'desconto_automatico')) {
                $table->boolean('desconto_automatico')->default(false)->after('gerar_qrcode_pdv');
            }
            if (! Schema::hasColumn('formas_pagamento', 'desconto_automatico_percentual')) {
                $table->decimal('desconto_automatico_percentual', 8, 2)->default(0)->after('desconto_automatico');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('formas_pagamento')) {
            return;
        }

        Schema::table('formas_pagamento', function (Blueprint $table): void {
            foreach (['desconto_automatico_percentual', 'desconto_automatico'] as $col) {
                if (Schema::hasColumn('formas_pagamento', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};

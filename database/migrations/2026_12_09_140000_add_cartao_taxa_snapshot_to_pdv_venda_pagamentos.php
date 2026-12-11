<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Etapa 2 — snapshot da taxa no pagamento POS (histórico imutável da venda).
 * Não altera valor bruto cobrado; só registra % / taxa / líquido previsto.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('pdv_venda_pagamentos')) {
            return;
        }

        Schema::table('pdv_venda_pagamentos', function (Blueprint $table): void {
            if (! Schema::hasColumn('pdv_venda_pagamentos', 'cartao_taxa_percentual')) {
                $table->decimal('cartao_taxa_percentual', 8, 4)->nullable()->after('cartao_parcela');
            }
            if (! Schema::hasColumn('pdv_venda_pagamentos', 'cartao_taxa_valor')) {
                $table->decimal('cartao_taxa_valor', 12, 2)->nullable()->after('cartao_taxa_percentual');
            }
            if (! Schema::hasColumn('pdv_venda_pagamentos', 'cartao_valor_liquido')) {
                $table->decimal('cartao_valor_liquido', 12, 2)->nullable()->after('cartao_taxa_valor');
            }
            if (! Schema::hasColumn('pdv_venda_pagamentos', 'cartao_taxa_origem')) {
                $table->string('cartao_taxa_origem', 20)->nullable()->after('cartao_valor_liquido');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('pdv_venda_pagamentos')) {
            return;
        }

        Schema::table('pdv_venda_pagamentos', function (Blueprint $table): void {
            foreach (['cartao_taxa_percentual', 'cartao_taxa_valor', 'cartao_valor_liquido', 'cartao_taxa_origem'] as $col) {
                if (Schema::hasColumn('pdv_venda_pagamentos', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Repasse opcional da taxa de cartão ao consumidor (POS).
 * formas_pagamento.repasse_taxa_cartao: nao | automatico | escolher
 * Snapshot no pagamento: se repassou e o valor do acréscimo correspondente.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('formas_pagamento') && ! Schema::hasColumn('formas_pagamento', 'repasse_taxa_cartao')) {
            Schema::table('formas_pagamento', function (Blueprint $table): void {
                $col = $table->string('repasse_taxa_cartao', 20)->default('nao');
                if (Schema::hasColumn('formas_pagamento', 'controle_taxas_cartao')) {
                    $col->after('controle_taxas_cartao');
                }
            });
        }

        if (! Schema::hasTable('pdv_venda_pagamentos')) {
            return;
        }

        Schema::table('pdv_venda_pagamentos', function (Blueprint $table): void {
            if (! Schema::hasColumn('pdv_venda_pagamentos', 'cartao_taxa_repassada')) {
                $col = $table->boolean('cartao_taxa_repassada')->default(false);
                if (Schema::hasColumn('pdv_venda_pagamentos', 'cartao_taxa_origem')) {
                    $col->after('cartao_taxa_origem');
                }
            }
            if (! Schema::hasColumn('pdv_venda_pagamentos', 'cartao_taxa_repasse_valor')) {
                $col = $table->decimal('cartao_taxa_repasse_valor', 12, 2)->nullable();
                if (Schema::hasColumn('pdv_venda_pagamentos', 'cartao_taxa_repassada')) {
                    $col->after('cartao_taxa_repassada');
                }
            }
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('formas_pagamento') && Schema::hasColumn('formas_pagamento', 'repasse_taxa_cartao')) {
            Schema::table('formas_pagamento', function (Blueprint $table): void {
                $table->dropColumn('repasse_taxa_cartao');
            });
        }

        if (! Schema::hasTable('pdv_venda_pagamentos')) {
            return;
        }

        Schema::table('pdv_venda_pagamentos', function (Blueprint $table): void {
            foreach (['cartao_taxa_repasse_valor', 'cartao_taxa_repassada'] as $col) {
                if (Schema::hasColumn('pdv_venda_pagamentos', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};

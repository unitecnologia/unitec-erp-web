<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Etapa 1 — cadastro de taxas por maquininha/bandeira/parcelas.
 * Flag desabilitada por padrão; presença da linha = taxa cadastrada (0,00 = taxa zero).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('formas_pagamento') && ! Schema::hasColumn('formas_pagamento', 'controle_taxas_cartao')) {
            Schema::table('formas_pagamento', function (Blueprint $table): void {
                $after = Schema::hasColumn('formas_pagamento', 'taxa_cartao')
                    ? 'taxa_cartao'
                    : null;
                $col = $table->boolean('controle_taxas_cartao')->default(false);
                if ($after !== null) {
                    $col->after($after);
                }
            });
        }

        if (Schema::hasTable('cartao_taxas')) {
            return;
        }

        Schema::create('cartao_taxas', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('forma_pagamento_id')
                ->constrained('formas_pagamento')
                ->cascadeOnDelete();
            $table->foreignId('cartao_maquininha_id')
                ->constrained('cartao_maquininhas')
                ->restrictOnDelete();
            $table->foreignId('cartao_bandeira_id')
                ->constrained('cartao_bandeiras')
                ->restrictOnDelete();
            $table->unsignedTinyInteger('qtd_parcelas');
            $table->decimal('taxa_percentual', 8, 4);
            $table->timestamps();

            $table->unique(
                ['forma_pagamento_id', 'cartao_maquininha_id', 'cartao_bandeira_id', 'qtd_parcelas'],
                'cartao_taxas_combo_unique'
            );
            $table->index(['forma_pagamento_id', 'cartao_maquininha_id', 'cartao_bandeira_id'], 'cartao_taxas_lookup_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cartao_taxas');

        if (Schema::hasTable('formas_pagamento') && Schema::hasColumn('formas_pagamento', 'controle_taxas_cartao')) {
            Schema::table('formas_pagamento', function (Blueprint $table): void {
                $table->dropColumn('controle_taxas_cartao');
            });
        }
    }
};

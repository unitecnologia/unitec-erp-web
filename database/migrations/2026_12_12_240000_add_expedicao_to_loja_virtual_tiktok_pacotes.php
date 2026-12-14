<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * TikTok Shop — Etapa 4.2 (Controle de Expedição): registra, por pacote, a solicitação de envio/coleta e a
 * impressão da etiqueta oficial. Só colunas novas e nulas na tabela criada na 4.1; nada existente é alterado.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('loja_virtual_tiktok_pacotes')) {
            return;
        }

        Schema::table('loja_virtual_tiktok_pacotes', function (Blueprint $table): void {
            if (! Schema::hasColumn('loja_virtual_tiktok_pacotes', 'handover_method')) {
                $table->string('handover_method', 12)->nullable()->after('tracking_number');
            }

            if (! Schema::hasColumn('loja_virtual_tiktok_pacotes', 'envio_solicitado_em')) {
                $table->timestamp('envio_solicitado_em')->nullable()->after('handover_method');
            }

            if (! Schema::hasColumn('loja_virtual_tiktok_pacotes', 'etiqueta_impressa_em')) {
                $table->timestamp('etiqueta_impressa_em')->nullable()->after('envio_solicitado_em');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('loja_virtual_tiktok_pacotes')) {
            return;
        }

        Schema::table('loja_virtual_tiktok_pacotes', function (Blueprint $table): void {
            foreach (['etiqueta_impressa_em', 'envio_solicitado_em', 'handover_method'] as $coluna) {
                if (Schema::hasColumn('loja_virtual_tiktok_pacotes', $coluna)) {
                    $table->dropColumn($coluna);
                }
            }
        });
    }
};

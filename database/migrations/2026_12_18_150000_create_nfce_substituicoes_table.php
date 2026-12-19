<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * NFC-e original enviada sem resposta no fechamento do PDV e substituída por contingência com
 * outro número. A regularização em segundo plano cancela a original por substituição (110112)
 * depois que a substituta é autorizada, ou inutiliza o número quando a SEFAZ não a recebeu.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('nfce_substituicoes')) {
            return;
        }

        Schema::create('nfce_substituicoes', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('pdv_venda_nfce_id');
            $table->unsignedBigInteger('pdv_venda_id')->nullable();
            $table->string('chave_original', 44)->unique('nfce_subst_chave_unq');
            $table->unsignedSmallInteger('serie');
            $table->unsignedInteger('numero');
            $table->unsignedTinyInteger('ambiente');
            $table->longText('xml_original')->nullable();
            $table->string('situacao', 20)->default('pendente');
            $table->unsignedSmallInteger('tentativas')->default(0);
            $table->timestamp('proxima_tentativa_em')->nullable();
            $table->string('chave_substituta', 44)->nullable();
            $table->string('protocolo_original', 30)->nullable();
            $table->string('protocolo_regularizacao', 30)->nullable();
            $table->longText('xml_regularizacao')->nullable();
            $table->string('ultimo_retorno', 500)->nullable();
            $table->timestamp('regularizada_em')->nullable();
            $table->timestamps();

            $table->index(['situacao', 'proxima_tentativa_em'], 'nfce_subst_fila_idx');
            $table->index('pdv_venda_nfce_id', 'nfce_subst_nfce_idx');
        });
    }

    public function down(): void
    {
        // Tabela fiscal: o rollback não apaga XML nem protocolo da regularização.
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lojas_virtuais', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->string('nome', 120);
            $table->string('url', 500);
            $table->text('credencial')->nullable();
            $table->foreignId('price_table_id')->nullable()->constrained('price_tables')->nullOnDelete();
            $table->foreignId('estoque_id')->nullable()->constrained('estoques')->nullOnDelete();
            $table->boolean('ativo')->default(true);
            $table->timestamp('catalogo_sincronizado_em')->nullable();
            $table->string('catalogo_assinatura', 64)->nullable();
            $table->timestamps();

            $table->index(['empresa_id', 'ativo']);
        });

        Schema::create('loja_virtual_produtos', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('loja_virtual_id')->constrained('lojas_virtuais')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->boolean('ativo')->default(true);
            $table->unsignedInteger('ordem')->default(0);
            $table->timestamps();

            $table->unique(['loja_virtual_id', 'product_id']);
            $table->index(['loja_virtual_id', 'ativo']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('loja_virtual_produtos');
        Schema::dropIfExists('lojas_virtuais');
    }
};

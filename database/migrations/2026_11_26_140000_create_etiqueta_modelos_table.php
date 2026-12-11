<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('etiqueta_modelos', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->string('codigo', 40);
            $table->string('nome', 120);
            $table->boolean('sistema')->default(false);
            $table->string('origem', 40);
            $table->decimal('largura_mm', 6, 2);
            $table->decimal('altura_mm', 6, 2);
            $table->json('layout');
            $table->timestamps();

            $table->unique(['empresa_id', 'codigo']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('etiqueta_modelos');
    }
};

<?php

namespace Tests\Concerns;

use App\Support\Erp\ErpSchema;
use App\Support\ForcaVendas\ForcaVendasEdicaoLockService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use ReflectionProperty;

/**
 * Isola os testes do bloqueio EM EDIÇÃO NO FV do estado do processo:
 * - schema mínimo de `forca_vendas_orders` no SQLite em memória (sem migrations);
 * - caches estáticos de colunas (ForcaVendasEdicaoLockService / ErpSchema) zerados
 *   antes e depois de cada teste, para não vazar entre arquivos de teste.
 */
trait PreparaEdicaoFvSchema
{
    protected function prepararEdicaoFvSchema(): void
    {
        $this->limparCachesEdicaoFv();

        if (! Schema::hasColumn('forca_vendas_orders', 'em_edicao_fv')) {
            Schema::dropIfExists('forca_vendas_orders');
            Schema::create('forca_vendas_orders', function (Blueprint $table): void {
                $table->id();
                $table->string('uuid')->nullable();
                $table->unsignedBigInteger('empresa_id')->nullable();
                $table->unsignedBigInteger('pedido_id')->nullable();
                $table->string('tipo')->nullable();
                $table->string('situacao')->nullable();
                $table->boolean('em_edicao_fv')->default(false);
                $table->timestamp('em_edicao_fv_at')->nullable();
                $table->string('em_edicao_device_uuid')->nullable();
                $table->unsignedBigInteger('em_edicao_user_id')->nullable();
                $table->boolean('em_edicao_erp')->default(false);
                $table->timestamp('em_edicao_erp_at')->nullable();
                $table->unsignedBigInteger('em_edicao_erp_user_id')->nullable();
                $table->timestamps();
            });
        }

        $this->limparCachesEdicaoFv();
    }

    protected function limparCachesEdicaoFv(): void
    {
        foreach (['colunasOk', 'colunasErpOk'] as $cache) {
            $prop = new ReflectionProperty(ForcaVendasEdicaoLockService::class, $cache);
            $prop->setAccessible(true);
            $prop->setValue(null, null);
        }

        foreach (['tables', 'columnMaps'] as $cache) {
            $prop = new ReflectionProperty(ErpSchema::class, $cache);
            $prop->setAccessible(true);
            $prop->setValue(null, []);
        }
    }
}

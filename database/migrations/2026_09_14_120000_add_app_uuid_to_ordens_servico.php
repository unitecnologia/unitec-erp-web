<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ordens_servico', function (Blueprint $table) {
            // Guardas: reexecutar (ou aplicar em base parcial) não falha.
            if (! Schema::hasColumn('ordens_servico', 'app_local_uuid')) {
                $table->uuid('app_local_uuid')->nullable()->after('codigo_legado');
            }
            if (! Schema::hasColumn('ordens_servico', 'device_uuid')) {
                $table->string('device_uuid', 120)->nullable()->after('app_local_uuid');
            }
        });

        $existe = false;
        foreach (Schema::getIndexes('ordens_servico') as $indice) {
            if (($indice['name'] ?? '') === 'os_empresa_app_local_uuid_unique') {
                $existe = true;
                break;
            }
        }

        if (! $existe) {
            Schema::table('ordens_servico', function (Blueprint $table) {
                $table->unique(['empresa_id', 'app_local_uuid'], 'os_empresa_app_local_uuid_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::table('ordens_servico', function (Blueprint $table) {
            $table->dropUnique('os_empresa_app_local_uuid_unique');
            $table->dropColumn(['app_local_uuid', 'device_uuid']);
        });
    }
};
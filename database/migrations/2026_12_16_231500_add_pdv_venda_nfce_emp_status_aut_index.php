<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Índice do pacote F11 (nfcesForCompetencia): empresa_id + status + autorizada_em.
 * O nome da tabela passa pelo Schema, que aplica o prefixo (unitec_).
 * Só acrescenta este índice. Não remove nem recria os índices já existentes.
 */
return new class extends Migration
{
    private const TABLE = 'pdv_venda_nfce';

    private const INDEX = 'pdv_venda_nfce_emp_status_aut_idx';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        if ($this->indexExists(self::TABLE, self::INDEX)) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table): void {
            $table->index(
                ['empresa_id', 'status', 'autorizada_em'],
                self::INDEX,
            );
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        if (! $this->indexExists(self::TABLE, self::INDEX)) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table): void {
            $table->dropIndex(self::INDEX);
        });
    }

    private function indexExists(string $table, string $index): bool
    {
        foreach (Schema::getIndexes($table) as $row) {
            if (($row['name'] ?? null) === $index) {
                return true;
            }
        }

        return false;
    }
};

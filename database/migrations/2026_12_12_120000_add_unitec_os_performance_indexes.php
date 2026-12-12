<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Unitec OS — índices das consultas da API (sync incremental, listas de OS, aparelhos).
 * Somente índices NÃO únicos (não falham com dados existentes) e todos com guarda:
 * pode ser reexecutada sem erro.
 */
return new class extends Migration
{
    /**
     * @var list<array{0: string, 1: list<string>, 2: string}>  tabela, colunas, nome do índice
     */
    private array $indices = [
        ['ordem_servico_itens', ['ordem_servico_id', 'tipo'], 'os_itens_os_tipo_idx'],
        ['ordem_servico_imagens', ['ordem_servico_id', 'tipo'], 'os_imagens_os_tipo_idx'],
        ['unitec_os_devices', ['current_token_id'], 'unitec_os_devices_token_idx'],
        ['products', ['updated_at'], 'products_updated_at_idx'],
        ['people', ['is_cliente', 'updated_at'], 'people_cliente_updated_at_idx'],
        ['estoque_reservas', ['updated_at'], 'estoque_reservas_updated_at_idx'],
        ['product_estoque_saldos', ['updated_at'], 'product_estoque_saldos_updated_at_idx'],
        ['product_empresa_precos', ['empresa_id', 'updated_at'], 'product_empresa_precos_emp_upd_idx'],
    ];

    public function up(): void
    {
        foreach ($this->indices as [$tabela, $colunas, $nome]) {
            if (! $this->podeIndexar($tabela, $colunas) || $this->existe($tabela, $nome)) {
                continue;
            }

            Schema::table($tabela, function (Blueprint $table) use ($colunas, $nome): void {
                $table->index($colunas, $nome);
            });
        }
    }

    public function down(): void
    {
        foreach ($this->indices as [$tabela, , $nome]) {
            if (Schema::hasTable($tabela) && $this->existe($tabela, $nome)) {
                Schema::table($tabela, function (Blueprint $table) use ($nome): void {
                    $table->dropIndex($nome);
                });
            }
        }
    }

    /**
     * @param  list<string>  $colunas
     */
    private function podeIndexar(string $tabela, array $colunas): bool
    {
        if (! Schema::hasTable($tabela)) {
            return false;
        }

        foreach ($colunas as $coluna) {
            if (! Schema::hasColumn($tabela, $coluna)) {
                return false;
            }
        }

        return true;
    }

    private function existe(string $tabela, string $nome): bool
    {
        foreach (Schema::getIndexes($tabela) as $indice) {
            if (($indice['name'] ?? '') === $nome) {
                return true;
            }
        }

        return false;
    }
};

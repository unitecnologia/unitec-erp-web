<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Converge bancos que já rodaram a versão anterior (modelo com hub central, nunca publicada) para o
 * modelo direto: remove as tabelas do hub (somente se vazias) e ajusta loja_virtual_tiktok.
 * Em instalações novas, 2026_12_12_130100 já cria o schema final e esta migration não faz nada.
 */
return new class extends Migration
{
    /**
     * @return array<string, callable(Blueprint): mixed>
     */
    private function colunasNovas(): array
    {
        return [
            'app_key' => fn (Blueprint $t) => $t->string('app_key', 80)->nullable(),
            'app_secret' => fn (Blueprint $t) => $t->text('app_secret')->nullable(),
            'service_id' => fn (Blueprint $t) => $t->string('service_id', 80)->nullable(),
            'oauth_state_hash' => fn (Blueprint $t) => $t->string('oauth_state_hash', 64)->nullable()->index(),
            'oauth_state_expira_em' => fn (Blueprint $t) => $t->timestamp('oauth_state_expira_em')->nullable(),
            'open_id' => fn (Blueprint $t) => $t->string('open_id', 80)->nullable(),
            'access_token' => fn (Blueprint $t) => $t->text('access_token')->nullable(),
            'refresh_token' => fn (Blueprint $t) => $t->text('refresh_token')->nullable(),
            'access_expira_em' => fn (Blueprint $t) => $t->timestamp('access_expira_em')->nullable(),
            'refresh_expira_em' => fn (Blueprint $t) => $t->timestamp('refresh_expira_em')->nullable(),
        ];
    }

    public function up(): void
    {
        foreach (['tiktok_hub_pairs', 'tiktok_hub_conexoes'] as $tabela) {
            if (Schema::hasTable($tabela) && DB::table($tabela)->count() === 0) {
                Schema::drop($tabela);
            }
        }

        if (! Schema::hasTable('loja_virtual_tiktok')) {
            return;
        }

        foreach ($this->colunasNovas() as $coluna => $definicao) {
            if (! Schema::hasColumn('loja_virtual_tiktok', $coluna)) {
                Schema::table('loja_virtual_tiktok', fn (Blueprint $t) => $definicao($t));
            }
        }

        foreach (['pair_uuid', 'conexao_uuid', 'segredo'] as $antiga) {
            if (Schema::hasColumn('loja_virtual_tiktok', $antiga)) {
                Schema::table('loja_virtual_tiktok', fn (Blueprint $t) => $t->dropColumn($antiga));
            }
        }

        Schema::table('loja_virtual_tiktok', fn (Blueprint $t) => $t->string('status', 20)->default('nao_conectada')->change());
    }

    public function down(): void
    {
        // Sem retorno ao modelo com hub (nunca publicado).
    }
};

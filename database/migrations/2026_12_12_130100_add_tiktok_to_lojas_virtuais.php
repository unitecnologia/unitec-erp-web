<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cada loja virtual pode ser uma loja TikTok Shop (integração direta, app próprio do cliente).
 * - lojas_virtuais.plataforma: 'site' (padrão, comportamento atual) ou 'tiktok_shop'.
 * - loja_virtual_tiktok: credenciais do app (App Secret cifrado), tokens (cifrados) e loja vinculada.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('lojas_virtuais') && ! Schema::hasColumn('lojas_virtuais', 'plataforma')) {
            Schema::table('lojas_virtuais', function (Blueprint $table): void {
                $table->string('plataforma', 20)->default('site')->index();
            });
        }

        if (! Schema::hasTable('loja_virtual_tiktok')) {
            Schema::create('loja_virtual_tiktok', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('loja_virtual_id')->unique()->constrained('lojas_virtuais')->cascadeOnDelete();
                $table->string('status', 20)->default('nao_conectada')->index();
                $table->string('app_key', 80)->nullable();
                $table->text('app_secret')->nullable();
                $table->string('service_id', 80)->nullable();
                $table->string('oauth_state_hash', 64)->nullable()->index();
                $table->timestamp('oauth_state_expira_em')->nullable();
                $table->string('open_id', 80)->nullable();
                $table->text('access_token')->nullable();
                $table->text('refresh_token')->nullable();
                $table->timestamp('access_expira_em')->nullable();
                $table->timestamp('refresh_expira_em')->nullable();
                // Um shop TikTok só pode estar ligado a UMA loja do ERP (isolamento entre empresas).
                $table->string('shop_id', 32)->nullable()->unique();
                $table->string('shop_code', 40)->nullable();
                $table->string('shop_name', 160)->nullable();
                $table->string('shop_region', 8)->nullable();
                $table->string('seller_type', 20)->nullable();
                $table->string('seller_name', 160)->nullable();
                $table->json('shops')->nullable();
                $table->json('granted_scopes')->nullable();
                $table->timestamp('vinculado_em')->nullable();
                $table->timestamp('testado_em')->nullable();
                $table->string('ultimo_erro', 255)->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('loja_virtual_tiktok');

        if (Schema::hasTable('lojas_virtuais') && Schema::hasColumn('lojas_virtuais', 'plataforma')) {
            Schema::table('lojas_virtuais', function (Blueprint $table): void {
                $table->dropColumn('plataforma');
            });
        }
    }
};

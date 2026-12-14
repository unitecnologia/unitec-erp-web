<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Mercado Livre passa a ser uma plataforma de Lojas Virtuais (lojas_virtuais.plataforma = 'mercado_livre').
 *
 * - loja_virtual_meli: credenciais do app, tokens (cifrados) e conta vinculada de cada loja.
 * - Copia automaticamente, empresa a empresa, a configuração/credenciais/tokens que estavam em
 *   empresas.param_meli_* (cada empresa com dados vira UMA loja Mercado Livre; "habilitar" vira lojas_virtuais.ativo).
 * - As colunas antigas de empresas NÃO são alteradas nem removidas: ficam como cópia de segurança
 *   (e a migration é idempotente — não duplica se rodar de novo).
 */
return new class extends Migration
{
    private const PLATAFORMA = 'mercado_livre';

    private const URL_LOJA = 'https://www.mercadolivre.com.br';

    public function up(): void
    {
        if (! Schema::hasTable('loja_virtual_meli')) {
            Schema::create('loja_virtual_meli', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('loja_virtual_id')->unique()->constrained('lojas_virtuais')->cascadeOnDelete();
                $table->boolean('is_hub')->default(false);
                $table->string('client_id', 120)->nullable();
                $table->text('client_secret')->nullable();
                $table->text('redirect_uri')->nullable();
                $table->string('app_url', 255)->nullable();
                $table->string('hub_url', 255)->nullable();
                $table->string('user_id', 32)->nullable()->index();
                $table->string('nickname', 120)->nullable();
                $table->text('access_token')->nullable();
                $table->text('refresh_token')->nullable();
                $table->timestamp('token_expires_at')->nullable();
                $table->timestamp('vinculado_em')->nullable();
                $table->timestamps();
            });
        }

        $this->migrarEmpresas();
    }

    public function down(): void
    {
        // As colunas antigas de empresas continuam intactas; só remove o que esta migration criou.
        if (Schema::hasTable('lojas_virtuais') && Schema::hasColumn('lojas_virtuais', 'plataforma')) {
            DB::table('lojas_virtuais')->where('plataforma', self::PLATAFORMA)->delete();
        }

        Schema::dropIfExists('loja_virtual_meli');
    }

    private function migrarEmpresas(): void
    {
        if (! Schema::hasTable('empresas')
            || ! Schema::hasColumn('empresas', 'param_meli_habilitar')
            || ! Schema::hasTable('lojas_virtuais')
            || ! Schema::hasColumn('lojas_virtuais', 'plataforma')) {
            return;
        }

        foreach (DB::table('empresas')->orderBy('id')->get() as $linha) {
            $e = (array) $linha;

            if (! $this->temConfiguracao($e)) {
                continue;
            }

            $empresaId = (int) $e['id'];

            $jaMigrada = DB::table('lojas_virtuais')
                ->where('empresa_id', $empresaId)
                ->where('plataforma', self::PLATAFORMA)
                ->exists();

            if ($jaMigrada) {
                continue;
            }

            DB::transaction(function () use ($e, $empresaId): void {
                $this->copiarEmpresa($e, $empresaId);
            });
        }
    }

    /**
     * @param  array<string, mixed>  $e
     */
    private function temConfiguracao(array $e): bool
    {
        if (! empty($e['param_meli_habilitar']) || ! empty($e['param_meli_is_hub'])) {
            return true;
        }

        foreach (['client_id', 'client_secret', 'redirect_uri', 'user_id', 'access_token', 'refresh_token'] as $campo) {
            if (trim((string) ($e['param_meli_'.$campo] ?? '')) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $e
     */
    private function copiarEmpresa(array $e, int $empresaId): void
    {
        $texto = static fn (string $campo): string => trim((string) ($e['param_meli_'.$campo] ?? ''));
        $cifrar = static fn (string $valor): ?string => $valor === '' ? null : Crypt::encryptString($valor);
        $urlBase = static fn (string $valor): ?string => $valor === '' ? null : rtrim(strtolower($valor), '/');

        $nickname = $texto('nickname');
        $agora = now();

        $estoqueId = Schema::hasTable('estoques')
            ? DB::table('estoques')->where('empresa_id', $empresaId)->where('ativo', true)->orderBy('codigo')->value('id')
            : null;

        $lojaId = DB::table('lojas_virtuais')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'empresa_id' => $empresaId,
            'nome' => Str::limit('MERCADO LIVRE'.($nickname !== '' ? ' - '.mb_strtoupper($nickname, 'UTF-8') : ''), 120, ''),
            'url' => self::URL_LOJA,
            'credencial' => Crypt::encryptString(Str::random(48)),
            'price_table_id' => null,
            'estoque_id' => $estoqueId ?: null,
            'ativo' => ! empty($e['param_meli_habilitar']),
            'plataforma' => self::PLATAFORMA,
            'created_at' => $agora,
            'updated_at' => $agora,
        ]);

        $access = $texto('access_token');
        $refresh = $texto('refresh_token');
        $secret = $texto('client_secret');

        DB::table('loja_virtual_meli')->insert([
            'loja_virtual_id' => $lojaId,
            'is_hub' => ! empty($e['param_meli_is_hub']),
            'client_id' => $texto('client_id') ?: null,
            'client_secret' => $cifrar($secret),
            'redirect_uri' => $texto('redirect_uri') ?: null,
            'app_url' => $urlBase($texto('app_url')),
            'hub_url' => $urlBase($texto('hub_url')),
            'user_id' => $texto('user_id') ?: null,
            'nickname' => $nickname ?: null,
            'access_token' => $cifrar($access),
            'refresh_token' => $cifrar($refresh),
            'token_expires_at' => $e['param_meli_token_expires_at'] ?? null,
            'vinculado_em' => $e['param_meli_vinculado_em'] ?? null,
            'created_at' => $agora,
            'updated_at' => $agora,
        ]);

        // Confere a cópia (descriptografando) antes de dar a empresa por migrada.
        $copiado = DB::table('loja_virtual_meli')->where('loja_virtual_id', $lojaId)->first();

        foreach ([['access_token', $access], ['refresh_token', $refresh], ['client_secret', $secret]] as [$campo, $original]) {
            $lido = $copiado->{$campo} === null ? '' : Crypt::decryptString((string) $copiado->{$campo});

            if ($lido !== $original) {
                throw new RuntimeException("Mercado Livre: falha ao copiar {$campo} da empresa {$empresaId}.");
            }
        }
    }
};

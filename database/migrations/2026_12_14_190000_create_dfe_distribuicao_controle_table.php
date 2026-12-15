<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Controle da Distribuição DF-e (NT 2014.002) por CNPJ + ambiente fiscal (tpAmb).
 *
 * A SEFAZ mantém sequência de NSU, espera de 1 hora, bloqueio 656 e limite de consultas
 * por CNPJ e por ambiente. O estado antes ficava em vendas_parametros (uma linha por empresa,
 * sem ambiente). Aqui o NSU, o bloqueio, a trava de consulta simultânea e o lote pendente
 * ficam separados por (cnpj, tp_amb). O NSU atual de cada empresa é copiado, sem perdas.
 *
 * Idempotente: pode ser executada de novo pelo migrate tolerante do atualizador.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('dfe_distribuicao_controle')) {
            Schema::create('dfe_distribuicao_controle', function (Blueprint $table): void {
                $table->id();
                $table->string('cnpj', 14);
                $table->unsignedTinyInteger('tp_amb');
                $table->string('ultimo_nsu', 15)->default('000000000000000');
                $table->timestamp('bloqueado_ate')->nullable();
                // 'local' = espera preventiva de 1h (137 / ultNSU = maxNSU); '656' = rejeição real da SEFAZ.
                $table->string('bloqueio_tipo', 8)->nullable();
                $table->timestamp('consulta_lock_ate')->nullable();
                $table->text('pontuais_log')->nullable();
                // Bloco recebido da SEFAZ cuja gravação falhou: reprocessado localmente, sem nova consulta.
                $table->longText('lote_pendente')->nullable();
                $table->unsignedTinyInteger('lote_pendente_falhas')->default(0);
                $table->timestamps();

                $table->unique(['cnpj', 'tp_amb'], 'dfe_controle_cnpj_amb_unique');
            });
        }

        $this->copiarEstadoLegado();
    }

    /**
     * Copia NSU e bloqueio de cada empresa (vendas_parametros) para o ambiente em que ela está
     * configurada. Não sobrescreve linhas existentes; entre empresas com o mesmo CNPJ/ambiente
     * prevalece o maior NSU. Público para ser verificável isoladamente.
     */
    public function copiarEstadoLegado(): int
    {
        if (! Schema::hasTable('vendas_parametros') || ! Schema::hasTable('empresas')) {
            return 0;
        }

        $cnpjPorEmpresa = DB::table('empresas')->pluck('cnpj', 'id');
        $linhas = [];

        foreach (DB::table('vendas_parametros')->get() as $parametros) {
            $cnpj = preg_replace('/\D/', '', (string) ($cnpjPorEmpresa[$parametros->empresa_id] ?? '')) ?? '';

            if (strlen($cnpj) !== 14) {
                continue;
            }

            // Mesma regra de NfceFiscalCertificateResolver::tpAmb(): ambiente 0 = produção (tpAmb 1).
            $tpAmb = (int) $parametros->ambiente === 0 ? 1 : 2;
            $digitos = preg_replace('/\D/', '', (string) ($parametros->dfe_ultimo_nsu ?? '')) ?? '';
            $nsu = $digitos === '' ? '000000000000000' : str_pad(substr($digitos, -15), 15, '0', STR_PAD_LEFT);
            $bloqueadoAte = $parametros->dfe_bloqueado_ate ?? null;
            $bloqueioVigente = $bloqueadoAte !== null && strtotime((string) $bloqueadoAte) > time();

            $linhas[] = [
                'cnpj' => $cnpj,
                'tp_amb' => $tpAmb,
                'ultimo_nsu' => $nsu,
                'bloqueado_ate' => $bloqueioVigente ? $bloqueadoAte : null,
                'bloqueio_tipo' => $bloqueioVigente ? '656' : null,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        usort($linhas, static fn (array $a, array $b): int => strcmp($b['ultimo_nsu'], $a['ultimo_nsu']));

        $copiadas = 0;

        foreach ($linhas as $linha) {
            $copiadas += DB::table('dfe_distribuicao_controle')->insertOrIgnore($linha);
        }

        return $copiadas;
    }

    public function down(): void
    {
        Schema::dropIfExists('dfe_distribuicao_controle');
    }
};

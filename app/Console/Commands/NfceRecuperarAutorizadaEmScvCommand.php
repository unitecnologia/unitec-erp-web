<?php

namespace App\Console\Commands;

use App\Support\Erp\Nfce\NfceScvAutorizadaEmRecuperacaoService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class NfceRecuperarAutorizadaEmScvCommand extends Command
{
    protected $signature = 'nfce:recuperar-autorizada-em-scv
                            {--apply : Grava autorizada_em a partir do dhRecbto do XML}';

    protected $description = 'Recupera autorizada_em das NFC-e migradas pelo dhRecbto original do protocolo, sem inventar data';

    public function handle(NfceScvAutorizadaEmRecuperacaoService $service): int
    {
        if (app()->environment('production')) {
            $this->error('Bloqueado: APP_ENV=production.');

            return self::FAILURE;
        }

        $database = (string) DB::connection()->getDatabaseName();
        if ($database !== 'unitec_erp') {
            $this->error('Bloqueado: esta recuperação só roda no MySQL DEV unitec_erp. Banco atual: '.$database);

            return self::FAILURE;
        }

        $aplicar = (bool) $this->option('apply');
        $resultado = $service->executar($aplicar);

        $this->info($aplicar ? 'Recuperação aplicada no DEV.' : 'Dry-run: nenhum registro gravado.');
        $this->line('Analisados com autorizada_em nula: '.$resultado['analisados']);
        $this->line('Recuperáveis pelo dhRecbto: '.$resultado['recuperaveis']);
        $this->line('Recuperados: '.$resultado['recuperados']);
        $this->line('Permaneceram nulos: '.$resultado['permaneceram_nulos']);

        foreach ($resultado['nulos_por_motivo'] as $motivo => $qtd) {
            if ($qtd > 0) {
                $this->line('  '.$motivo.': '.$qtd);
            }
        }

        return self::SUCCESS;
    }
}

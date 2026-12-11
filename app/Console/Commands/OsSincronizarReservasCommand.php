<?php

namespace App\Console\Commands;

use App\Support\Erp\Os\OsEstoqueReservaService;
use Illuminate\Console\Command;

/**
 * Repara reservas de peças em OS abertas/em andamento (DEV / manutenção).
 */
class OsSincronizarReservasCommand extends Command
{
    protected $signature = 'unitec:os-sincronizar-reservas {--os= : ID da OS (opcional)}';

    protected $description = 'Sincroniza estoque_reservas das OS abertas com as peças (sem baixa física)';

    public function handle(OsEstoqueReservaService $service): int
    {
        if (! $service->habilitado()) {
            $this->error('Colunas ordem_servico_id ausentes em estoque_reservas. Rode as migrations.');

            return self::FAILURE;
        }

        $osId = $this->option('os');
        $osId = filled($osId) ? (int) $osId : null;

        try {
            $n = $service->repararAbertas($osId);
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("OS sincronizadas: {$n}");

        return self::SUCCESS;
    }
}

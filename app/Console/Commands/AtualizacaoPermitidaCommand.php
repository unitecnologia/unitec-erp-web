<?php

namespace App\Console\Commands;

use App\Support\Erp\Atualizacao\AtualizacaoAutorizacao;
use App\Support\Erp\Node\NodeRole;
use Illuminate\Console\Command;

/**
 * Usado pelo UnitecErpServer ANTES de baixar o ZIP oficial: so o servidor consulta o portal.
 * Exit 0 = liberada; 1 = negada/portal indisponivel (fail-closed).
 */
class AtualizacaoPermitidaCommand extends Command
{
    protected $signature = 'unitec:atualizacao-permitida';

    protected $description = 'Consulta o portal: a atualizacao oficial esta liberada para todas as empresas ativas? (exit 0/1)';

    public function handle(): int
    {
        $papel = NodeRole::role();
        $r = AtualizacaoAutorizacao::verificar(forcar: true);

        $this->line(json_encode([
            'papel' => $papel,
            'permitida' => $r['ok'],
            'motivo' => $r['motivo'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $r['ok'] ? self::SUCCESS : self::FAILURE;
    }
}

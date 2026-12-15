<?php

namespace App\Console\Commands;

use App\Support\Erp\Atualizacao\AtualizacaoRetomada;
use App\Support\Erp\Atualizacao\EstacaoSync;
use App\Support\Erp\Node\NodeRole;
use Illuminate\Console\Command;

/**
 * Retoma uma atualizacao interrompida (queda de energia/falha parcial) sem drenar e sem reconsultar o portal.
 * O agendador ja faz isso a cada minuto; este comando e para o suporte/diagnostico.
 */
class AtualizacaoRetomarCommand extends Command
{
    protected $signature = 'unitec:atualizacao-retomar';

    protected $description = 'Retoma a atualizacao interrompida (servidor) ou sincroniza a estacao com a versao do servidor';

    public function handle(): int
    {
        $resultado = NodeRole::servidor() ? AtualizacaoRetomada::tentar() : EstacaoSync::tick();
        $this->line('papel='.NodeRole::role().' resultado='.$resultado);

        return in_array($resultado, ['limite_tentativas', 'sem_pacote', 'pacote_divergente'], true) ? self::FAILURE : self::SUCCESS;
    }
}

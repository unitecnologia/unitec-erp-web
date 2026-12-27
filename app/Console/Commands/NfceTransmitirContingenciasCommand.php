<?php

namespace App\Console\Commands;

use App\Support\Fiscal\NfceContingenciaTransmissaoAutomatica;
use Illuminate\Console\Command;

/**
 * Transmite as NFC-e em contingência válidas quando a SEFAZ volta a responder (mesmo XML/chave/número).
 */
final class NfceTransmitirContingenciasCommand extends Command
{
    protected $signature = 'nfce:transmitir-contingencias {--limit=3 : Máximo de NFC-e transmitidas por execução}';

    protected $description = 'Transmite automaticamente as NFC-e em contingência, sem renumerar, substituir, cancelar ou inutilizar';

    public function handle(): int
    {
        $resumo = (new NfceContingenciaTransmissaoAutomatica())->executar(max(1, (int) $this->option('limit')));

        foreach ($resumo['mensagens'] as $mensagem) {
            $this->line('['.now()->format('d/m/Y H:i:s').'] '.$mensagem);
        }

        if ($resumo['transmitidas'] + $resumo['interrompidas'] + $resumo['adiadas'] + $resumo['ignoradas'] > 0) {
            $this->info(sprintf(
                'Contingências: %d transmitida(s), %d interrompida(s) para o F5, %d adiada(s), %d fora da rotina.',
                $resumo['transmitidas'],
                $resumo['interrompidas'],
                $resumo['adiadas'],
                $resumo['ignoradas'],
            ));
        }

        // Sempre SUCCESS no agendamento: falha de rede é esperada e a rotina se pausa sozinha.
        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Support\Erp\WhatsApp\GatewayDepsUpgrader;
use App\Support\Erp\WhatsApp\WhatsAppGatewayManager;
use Illuminate\Console\Command;

class WhatsAppGatewayUpgradeCommand extends Command
{
    protected $signature = 'unitec:whatsapp-gateway-upgrade
        {--force : Reaplica mesmo que a versão já esteja instalada ou haja espera após falha}
        {--dry-run : Só verifica pacote, Node e espaço; não altera nada}';

    protected $description = 'Atualiza as dependências do gateway WhatsApp (Baileys) a partir do pacote do update, com backup, verificação e rollback';

    public function handle(WhatsAppGatewayManager $manager): int
    {
        $r = (new GatewayDepsUpgrader($manager))->executar(
            (bool) $this->option('force'),
            (bool) $this->option('dry-run'),
        );

        $this->line('['.$r['resultado'].'] '.$r['mensagem']);

        // Resultados que nao exigem atencao (nada a fazer, adiado ou em espera) nao sao erro.
        return in_array($r['resultado'], ['atualizado', 'sem_pacote', 'pronto', 'aguardando', 'adiado', 'em_andamento'], true)
            ? self::SUCCESS
            : self::FAILURE;
    }
}

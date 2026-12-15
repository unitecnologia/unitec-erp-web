<?php

namespace App\Console\Commands;

use App\Support\Erp\Pdv\VendasMigradasReparo;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Uso no cliente (após atualização oficial), no servidor:
 *
 *   php artisan unitec:vendas-migradas-espelhar
 *   php artisan unitec:vendas-migradas-espelhar --aplicar --confirmar=SIM
 *
 * Só toca pdv_vendas.origem=scv sem venda_id. Vendas novas do Unitec ERP (origem vazia) permanecem intactas.
 */
class VendasMigradasEspelharCommand extends Command
{
    protected $signature = 'unitec:vendas-migradas-espelhar
        {--origem=scv : Origem das vendas PDV importadas (pdv_vendas.origem)}
        {--empresa= : Limita a uma empresa (opcional)}
        {--aplicar : Grava as alterações (sem isto é só simulação)}
        {--confirmar= : Exija SIM junto com --aplicar (proteção no cliente)}';

    protected $description = 'Espelha vendas PDV migradas (SCV) em vendas/venda_itens e corrige troco; não altera vendas novas do ERP.';

    public function handle(VendasMigradasReparo $reparo): int
    {
        $origem = trim((string) $this->option('origem'));
        if ($origem === '') {
            $this->error('Informe --origem (ex.: scv).');

            return self::FAILURE;
        }

        $empresa = $this->option('empresa') !== null && $this->option('empresa') !== '' ? (int) $this->option('empresa') : null;
        $aplicar = (bool) $this->option('aplicar');
        $confirmar = strtoupper(trim((string) $this->option('confirmar')));

        if ($aplicar && $confirmar !== 'SIM') {
            $this->error('Para gravar, use --aplicar --confirmar=SIM. Sem isso o comando só simula.');

            return self::FAILURE;
        }

        $db = DB::connection()->getDatabaseName();
        $this->info(sprintf('Banco: %s | origem: %s | modo: %s', $db, $origem, $aplicar ? 'APLICAR' : 'simulação'));

        $prot = $reparo->contagemProtecao($origem);
        $this->line(sprintf(
            'Proteção: %d venda(s) PDV do ERP (origem vazia); %d já com venda_id; %d migrada(s) %s pendente(s) de espelho.',
            $prot['erp_sem_origem'],
            $prot['erp_com_venda_id'],
            $prot['migradas_pendentes'],
            $origem,
        ));
        $this->line('Vendas novas do Unitec ERP não entram neste reparo (filtro por origem + venda_id nulo).');

        $csv = $aplicar ? storage_path('logs/vendas-migradas-troco-'.date('Ymd_His').'.csv') : null;
        $troco = $reparo->corrigirTroco($origem, $aplicar, $csv);
        $this->line(sprintf(
            'Troco: %d venda(s) com pagamentos acima do total; %d explicada(s) por linha DINHEIRO = troco (R$ %s); %d sem explicação (não alteradas).',
            $troco['candidatas'],
            $troco['corrigiveis'],
            number_format($troco['diferenca_total'], 2, ',', '.'),
            $troco['nao_explicadas'],
        ));
        if ($csv !== null && $troco['corrigiveis'] > 0) {
            $this->line('Log das linhas removidas: '.$csv);
        }

        $esp = $reparo->espelhar($origem, $empresa, $aplicar);
        $this->line(sprintf(
            'Espelho: %d venda(s) PDV sem registro em vendas%s',
            $esp['pendentes'],
            $aplicar
                ? sprintf(
                    '; criadas %d, itens %d, conflitos de número %d, sem itens %d; sequência global=%s.',
                    $esp['criadas'],
                    $esp['itens'],
                    $esp['conflitos'],
                    $esp['sem_itens'],
                    $esp['sequencia_atualizada'] ?? 'n/d',
                )
                : ' (simulação, nada gravado).',
        ));

        if (! $aplicar) {
            $this->comment('Simulação ok. No cliente, após o update oficial: php artisan unitec:vendas-migradas-espelhar --aplicar --confirmar=SIM');
        }

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Support\Erp\Atualizacao\AmbienteEstado;
use App\Support\Erp\Atualizacao\EstacaoSync;
use App\Support\Erp\ErpUpdateService;
use App\Support\Erp\Node\NodeRole;
use Illuminate\Console\Command;

/**
 * Diagnostico do que o servidor publica para as estacoes.
 *
 *   unitec:schema-estado                 status (somente leitura)
 *   unitec:schema-estado sincronizar     servidor: publica versao/pacote/hotfix agora; estacao: um ciclo de acompanhamento
 */
class SchemaEstadoCommand extends Command
{
    protected $signature = 'unitec:schema-estado {acao=status : status|sincronizar}';

    protected $description = 'Versao/hotfix publicados pelo servidor para as estacoes';

    public function handle(): int
    {
        return match ((string) $this->argument('acao')) {
            'status' => $this->status(),
            'sincronizar' => $this->sincronizar(),
            default => $this->erro('Acao invalida. Use status ou sincronizar.'),
        };
    }

    private function status(): int
    {
        $row = AmbienteEstado::ler(true);

        $this->line('Papel: '.NodeRole::role().' (DB_HOST='.NodeRole::dbHost().')');
        $this->line('Versao instalada: '.ErpUpdateService::readInstalledVersion());
        $this->line('Tabela de publicacao: '.(AmbienteEstado::tabelaExiste() ? 'sim' : 'nao (sem sincronizacao com estacoes)'));

        if ($row !== null) {
            foreach (['versao_schema', 'hotfix_versao_base', 'hotfix_revisao', 'hotfix_id', 'pacote_versao', 'pacote_sha256', 'pacote_size', 'node_id', 'atualizado_em'] as $k) {
                $this->line('  '.str_pad($k, 20).' '.(string) ($row[$k] ?? ''));
            }
        }

        $bloqueio = AmbienteEstado::bloqueio();
        $this->line('Bloqueio agora: '.($bloqueio === null ? 'nenhum' : $bloqueio['codigo'].' - '.$bloqueio['titulo']));

        return self::SUCCESS;
    }

    private function sincronizar(): int
    {
        if (NodeRole::servidor()) {
            AmbienteEstado::sincronizarServidor();
            $this->info('Servidor sincronizado.');

            return self::SUCCESS;
        }

        $this->info('Estacao: '.EstacaoSync::tick());

        return self::SUCCESS;
    }

    private function erro(string $mensagem): int
    {
        $this->error($mensagem);

        return self::FAILURE;
    }
}

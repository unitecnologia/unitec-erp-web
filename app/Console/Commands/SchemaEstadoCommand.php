<?php

namespace App\Console\Commands;

use App\Support\Erp\Atualizacao\AmbienteEstado;
use App\Support\Erp\Atualizacao\AtualizacaoApplyService;
use App\Support\Erp\Atualizacao\AtualizacaoRetomada;
use App\Support\Erp\Atualizacao\EstacaoSync;
use App\Support\Erp\Atualizacao\OperacoesEmAndamento;
use App\Support\Erp\ErpUpdateService;
use App\Support\Erp\Node\NodeRole;
use Illuminate\Console\Command;

/**
 * Diagnostico e recuperacao do estado compartilhado servidor/estacoes.
 *
 *   unitec:schema-estado                 status
 *   unitec:schema-estado liberar         (servidor) libera o ambiente apos reparo manual
 *   unitec:schema-estado liberar-local   remove o marcador de atualizacao incompleta deste PC
 *   unitec:schema-estado sincronizar     servidor: publica versao/hotfix; estacao: executa um ciclo do acompanhamento
 */
class SchemaEstadoCommand extends Command
{
    protected $signature = 'unitec:schema-estado {acao=status : status|liberar|liberar-local|sincronizar} {--confirmar : necessario para liberar}';

    protected $description = 'Estado da atualizacao compartilhada (servidor/estacoes) e recuperacao';

    public function handle(): int
    {
        return match ((string) $this->argument('acao')) {
            'status' => $this->status(),
            'liberar' => $this->liberar(),
            'liberar-local' => $this->liberarLocal(),
            'sincronizar' => $this->sincronizar(),
            default => $this->erro('Acao invalida. Use status, liberar, liberar-local ou sincronizar.'),
        };
    }

    private function status(): int
    {
        $row = AmbienteEstado::ler(true);

        $this->line('Papel: '.NodeRole::role().' (DB_HOST='.NodeRole::dbHost().')');
        $this->line('Versao instalada: '.ErpUpdateService::readInstalledVersion());
        $this->line('Tabela de estado: '.(AmbienteEstado::tabelaExiste() ? 'sim' : 'nao (comportamento legado, sem bloqueio)'));

        if ($row !== null) {
            foreach (['estado', 'versao_schema', 'versao_alvo', 'mensagem', 'node_id', 'hotfix_versao_base', 'hotfix_revisao', 'hotfix_id', 'pacote_versao', 'pacote_sha256', 'pacote_size', 'iniciado_em', 'atualizado_em'] as $k) {
                $this->line('  '.str_pad($k, 20).' '.(string) ($row[$k] ?? ''));
            }
        }

        $local = AmbienteEstado::localEmCurso();
        $this->line('Atualizacao local incompleta: '.($local === null ? 'nao' : json_encode($local, JSON_UNESCAPED_UNICODE)));
        $this->line('Apply em execucao neste PC: '.(AtualizacaoApplyService::emExecucao() ? 'sim' : 'nao'));
        if (NodeRole::servidor()) {
            $this->line('Retomada automatica: '.json_encode(AtualizacaoRetomada::lerTentativas()));
        }

        $ops = OperacoesEmAndamento::resumo();
        $this->line('Operacoes em andamento: '.($ops === [] ? 'nenhuma' : OperacoesEmAndamento::descrever($ops)));
        foreach (OperacoesEmAndamento::detalhes() as $categoria => $item) {
            $this->line('  - '.$categoria.': '.json_encode($item, JSON_UNESCAPED_UNICODE));
        }

        $bloqueio = AmbienteEstado::bloqueio(null);
        $this->line('Bloqueio agora: '.($bloqueio === null ? 'nenhum' : $bloqueio['codigo'].' - '.$bloqueio['titulo']));

        return self::SUCCESS;
    }

    private function liberar(): int
    {
        if (! NodeRole::servidor()) {
            return $this->erro('Somente o servidor libera o ambiente.');
        }
        if (! AmbienteEstado::tabelaExiste()) {
            return $this->erro('Tabela de estado inexistente: nada a liberar.');
        }
        if (! $this->option('confirmar')) {
            return $this->erro('Use --confirmar. Libere apenas depois de garantir que arquivos e banco estao na mesma versao (ex.: Reparar Sistema.bat).');
        }

        AmbienteEstado::liberarManual();
        $this->info('Ambiente liberado na versao '.ErpUpdateService::readInstalledVersion().'.');

        return self::SUCCESS;
    }

    private function liberarLocal(): int
    {
        AmbienteEstado::limparLocalEmCurso();
        $this->info('Marcador de atualizacao incompleta removido deste PC.');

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

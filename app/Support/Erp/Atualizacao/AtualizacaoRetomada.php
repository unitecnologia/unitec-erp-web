<?php

namespace App\Support\Erp\Atualizacao;

use App\Support\Erp\ErpUpdateProcessLauncher;
use App\Support\Erp\ErpUpdateService;
use App\Support\Erp\Node\NodeRole;
use Illuminate\Support\Facades\File;

/**
 * Servidor: retoma sozinho uma atualizacao interrompida (queda de energia, processo morto, falha parcial).
 *
 * - O ambiente permanece PROTEGIDO (atualizando/falha) o tempo todo; nada e liberado antes da conclusao.
 * - Nao drena de novo e nao reconsulta o portal (a versao-alvo ja foi autorizada e drenada).
 * - So retoma com o pacote da MESMA versao-alvo em atualizacao/. Sem pacote, nao inventa: aguarda o suporte
 *   (ou o download do servico) — nunca aplica outra versao por cima de um banco meio migrado.
 * - Tentativas limitadas com intervalo para nao entrar em laco quando a causa persiste.
 */
final class AtualizacaoRetomada
{
    private const INTERVALO_SEGUNDOS = 180;

    /**
     * @return string nada|sem_acao|apply_em_andamento|marcador_limpo|sem_pacote|pacote_divergente|aguardando_backoff|limite_tentativas|retomada_disparada
     */
    public static function tentar(?string $appPath = null): string
    {
        if (! NodeRole::servidor()) {
            return 'sem_acao';
        }

        $appPath = rtrim($appPath ?: base_path(), '\\/');
        $marcador = AmbienteEstado::localEmCurso();
        $protegido = AmbienteEstado::protegido();

        if ($marcador === null && ! $protegido) {
            return 'nada';
        }

        if (AtualizacaoApplyService::emExecucao($appPath)) {
            return 'apply_em_andamento';
        }

        $alvo = trim((string) ($marcador['versao_alvo'] ?? ''));
        if ($alvo === '') {
            $alvo = (string) AmbienteEstado::versaoAlvoProtegida();
        }

        $instalada = ErpUpdateService::readInstalledVersion($appPath);
        $temPacote = AtualizacaoPasta::hasArtisanTree($appPath);

        // Terminou (estado ok + versao publicada) e so faltou limpar marcador/pacote: nada a reaplicar.
        $row = AmbienteEstado::ler(true);
        if ($marcador !== null && $alvo !== '' && ! $protegido
            && ($row['estado'] ?? '') === AmbienteEstado::OK
            && AtualizacaoPasta::compareVersions((string) ($row['versao_schema'] ?? ''), $alvo) === 0
            && AtualizacaoPasta::compareVersions($instalada, $alvo) === 0) {
            AmbienteEstado::limparLocalEmCurso();
            if ($temPacote) {
                AtualizacaoPasta::clear($appPath);
            }
            AtualizacaoLog::line('Retomada', 'atualizacao ja concluida; marcador limpo', $appPath);

            return 'marcador_limpo';
        }

        if (! $temPacote) {
            return 'sem_pacote';
        }

        $pendente = (string) AtualizacaoPasta::pendingVersion($appPath);
        if ($alvo !== '' && AtualizacaoPasta::compareVersions($pendente, $alvo) !== 0) {
            return 'pacote_divergente';
        }

        $estado = self::lerTentativas();
        $max = max(1, (int) config('unitec.atualizacao.retomada_max_tentativas', 5));
        if ((int) $estado['tentativas'] >= $max) {
            return 'limite_tentativas';
        }
        if ((time() - (int) $estado['ultima']) < self::INTERVALO_SEGUNDOS) {
            return 'aguardando_backoff';
        }

        self::gravarTentativas(['tentativas' => (int) $estado['tentativas'] + 1, 'ultima' => time(), 'alvo' => $alvo]);

        $runId = AtualizacaoApplyService::initializeProgress($appPath, $pendente);
        AtualizacaoLog::line('Retomada', 'tentativa '.((int) $estado['tentativas'] + 1).'/'.$max.' para '.$pendente.' run_id='.$runId, $appPath);

        return ErpUpdateProcessLauncher::launch($appPath, $runId) ? 'retomada_disparada' : 'sem_acao';
    }

    public static function caminho(?string $appPath = null): string
    {
        if ($appPath) {
            return rtrim($appPath, '\\/').DIRECTORY_SEPARATOR.'storage'.DIRECTORY_SEPARATOR.'framework'.DIRECTORY_SEPARATOR.'atualizacao-retomada.json';
        }

        return storage_path('framework'.DIRECTORY_SEPARATOR.'atualizacao-retomada.json');
    }

    /**
     * @return array{tentativas: int, ultima: int, alvo?: string}
     */
    public static function lerTentativas(?string $appPath = null): array
    {
        $data = json_decode((string) @file_get_contents(self::caminho($appPath)), true);

        return [
            'tentativas' => is_array($data) ? (int) ($data['tentativas'] ?? 0) : 0,
            'ultima' => is_array($data) ? (int) ($data['ultima'] ?? 0) : 0,
            'alvo' => is_array($data) ? (string) ($data['alvo'] ?? '') : '',
        ];
    }

    /**
     * @param  array<string, mixed>  $dados
     */
    private static function gravarTentativas(array $dados): void
    {
        File::ensureDirectoryExists(dirname(self::caminho()));
        File::put(self::caminho(), json_encode($dados, JSON_UNESCAPED_SLASHES));
    }
}

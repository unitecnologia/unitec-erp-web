<?php

namespace App\Support\Erp\Atualizacao;

use App\Support\Erp\ErpUpdateProcessLauncher;
use App\Support\Erp\ErpUpdateService;
use App\Support\Erp\Node\NodeRole;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;

/**
 * Estacao acompanha EXATAMENTE a versao aplicada com sucesso no servidor (tabela erp_schema_estado).
 * Sem confirmacao individual e sem consultar o portal: a autorizacao e centralizada no servidor.
 *
 * Fluxo a cada minuto (agendador local, leve: 1 leitura de linha unica):
 *  1. servidor fora de "ok" ou versao igual  -> nada a fazer;
 *  2. pacote desta versao ja em atualizacao/ -> dispara o apply local (sem migrate);
 *  3. sem pacote                             -> sinaliza ao UnitecErpServer (arquivo flag) para baixar.
 */
final class EstacaoSync
{
    private const ESTADOS_APPLY_ATIVO = ['starting', 'copying', 'discovering', 'migrating', 'caching', 'runtime', 'finalizing'];

    /**
     * @return string o que foi feito (para log/teste): nada|aguardando_servidor|apply_disparado|apply_em_andamento|download_solicitado|aguardando_backoff|sem_acao
     */
    public static function tick(?string $appPath = null): string
    {
        if (! NodeRole::estacao()) {
            return 'sem_acao';
        }

        $appPath = rtrim($appPath ?: base_path(), '\\/');
        $row = AmbienteEstado::ler(true);

        if ($row === null || ($row['estado'] ?? AmbienteEstado::OK) !== AmbienteEstado::OK) {
            return 'aguardando_servidor';
        }

        $alvo = trim((string) ($row['versao_schema'] ?? ''));
        if ($alvo === '') {
            return 'aguardando_servidor';
        }

        $instalada = ErpUpdateService::readInstalledVersion($appPath);
        $comparacao = AtualizacaoPasta::compareVersions($instalada, $alvo);
        $incompleta = AmbienteEstado::localEmCurso() !== null;

        if ($comparacao === 0 && ! $incompleta) {
            self::limparFlag($appPath);

            return 'nada';
        }

        if ($comparacao > 0) {
            return 'aguardando_servidor'; // estacao a frente do banco: o middleware protege
        }

        // Apply VIVO = lock do SO ocupado. Progresso "em andamento" sem lock e sobra de queda de energia.
        if (AtualizacaoApplyService::emExecucao($appPath)) {
            return 'apply_em_andamento';
        }


        if (AtualizacaoPasta::hasArtisanTree($appPath)
            && AtualizacaoPasta::compareVersions((string) AtualizacaoPasta::pendingVersion($appPath), $alvo) === 0) {
            if (! Cache::add('erp.estacao.apply.backoff', 1, 180)) {
                return 'aguardando_backoff';
            }

            $runId = AtualizacaoApplyService::initializeProgress($appPath, $alvo);
            AtualizacaoLog::line('Estacao', 'apply automatico para '.$alvo.' run_id='.$runId, $appPath);

            return ErpUpdateProcessLauncher::launch($appPath, $runId) ? 'apply_disparado' : 'sem_acao';
        }

        return self::solicitarDownload($alvo, $incompleta, $appPath, $row);
    }

    /**
     * Pacote exato que o servidor aplicou (URL no proprio servidor + SHA256/tamanho + token), ou null quando o
     * servidor nao reteve o ZIP (a estacao so segue pelo canal oficial se ele ainda estiver nesta versao).
     *
     * @param  array<string, mixed>  $row
     * @return array{url: string, sha256: string, size: int, token: string}|null
     */
    public static function pacoteDoServidor(array $row, string $alvo): ?array
    {
        $sha = strtolower(trim((string) ($row['pacote_sha256'] ?? '')));
        $token = trim((string) ($row['pacote_token'] ?? ''));
        $size = (int) ($row['pacote_size'] ?? 0);
        if (trim((string) ($row['pacote_versao'] ?? '')) !== $alvo
            || ! preg_match('/^[a-f0-9]{64}$/', $sha) || $token === '' || $size <= 1024) {
            return null;
        }

        $base = trim((string) config('unitec.atualizacao.servidor_url', ''));
        if ($base === '') {
            $host = trim((string) config('database.connections.'.config('database.default').'.host', ''));
            if ($host === '') {
                return null;
            }
            $base = 'http://'.$host.':8765';
        }

        return [
            'url' => rtrim($base, '/').'/api/atualizacao/pacote/'.rawurlencode($alvo),
            'sha256' => $sha,
            'size' => $size,
            'token' => $token,
        ];
    }

    public static function flagPath(?string $appPath = null): string
    {
        $base = $appPath ? rtrim($appPath, '\\/') : base_path();

        return $base.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, (string) config('unitec.atualizacao.estacao_flag', 'storage/app/private/update-now.flag'));
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private static function solicitarDownload(string $alvo, bool $forcar, string $appPath, array $row = []): string
    {
        $flag = self::flagPath($appPath);
        if (is_file($flag)) {
            $atual = json_decode((string) @file_get_contents($flag), true);
            $mesmaVersao = is_array($atual) && trim((string) ($atual['versao'] ?? '')) === $alvo;
            // Flag da versao certa e recente: o servico ainda vai consumir. Outra versao (servidor avancou/voltou)
            // ou parada ha mais de 20 min (servico fora do ar): reescreve.
            if ($mesmaVersao && (time() - (int) @filemtime($flag)) < 1200) {
                return 'download_solicitado';
            }
        }

        File::ensureDirectoryExists(dirname($flag));
        File::put($flag, json_encode([
            'versao' => $alvo,
            'forcar' => $forcar,
            'pacote' => self::pacoteDoServidor($row, $alvo),
            'em' => now()->toIso8601String(),
        ], JSON_UNESCAPED_SLASHES));
        AtualizacaoLog::line('Estacao', 'download solicitado ao servico para '.$alvo, $appPath);

        return 'download_solicitado';
    }

    private static function limparFlag(?string $appPath = null): void
    {
        $flag = self::flagPath($appPath);
        if (is_file($flag)) {
            @unlink($flag);
        }
    }
}

<?php

namespace App\Console\Commands;

use App\Support\Erp\Backup\PortalBkpFileUploader;
use Illuminate\Console\Command;

class ErpBackupPortalUploadCommand extends Command
{
    protected $signature = 'erp:backup-portal-upload';

    protected $description = 'Reenvia arquivos de backup pendentes ao portal (mesmos UUID/metadados)';

    public function handle(PortalBkpFileUploader $uploader): int
    {
        $deadline = time() + PortalBkpFileUploader::RUN_BUDGET_SECONDS;
        $prepared = $uploader->prepareCompressedJobs();

        if ($prepared['compressed'] > 0 || $prepared['failed'] > 0) {
            $this->line(sprintf(
                'Compactação GZIP: %d concluída(s) · %d com falha (nova tentativa automática).',
                $prepared['compressed'],
                $prepared['failed'],
            ));
        }

        $result = $uploader->attemptDueJobs($deadline);
        $message = (string) ($result['message'] ?? 'Sem pendências.');

        if (($result['queued'] ?? 0) === 0) {
            $this->line($message !== '' ? $message : 'Nenhum envio pendente no momento.');

            return self::SUCCESS;
        }

        if (($result['ok'] ?? false) === true) {
            $this->info($message);
        } else {
            $this->warn($message);
        }

        $this->line(sprintf(
            'Tentativas nesta execução: %d · confirmados: %d · falhas: %d',
            (int) ($result['queued'] ?? 0),
            (int) ($result['confirmed'] ?? 0),
            (int) ($result['failed'] ?? 0),
        ));

        return self::SUCCESS;
    }
}

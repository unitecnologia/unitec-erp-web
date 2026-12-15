<?php

namespace App\Console\Commands;

use App\Support\Erp\Database\MigrateGuard;
use App\Support\Erp\Database\TolerantMigrateRunner;
use Illuminate\Database\Console\Migrations\MigrateCommand as BaseMigrateCommand;

/**
 * Com --force (atualizador / reparo): usa migrate tolerante a schema ja existente.
 * Assim o apply antigo (ainda em memoria) que chama "migrate --force" apos a copia
 * ja beneficia do codigo novo no disco.
 *
 * Em qualquer caminho: estacao nunca migra e so uma migration por vez no banco.
 */
class MigrateCommand extends BaseMigrateCommand
{
    public function handle()
    {
        $recusa = MigrateGuard::recusaPorPapel();
        if ($recusa !== null) {
            $this->components->error($recusa);

            return self::FAILURE;
        }

        $plain = getenv('UNITEC_MIGRATE_PLAIN');
        $usePlain = is_string($plain) && in_array(strtolower($plain), ['1', 'true', 'yes'], true);

        if ($this->option('force') && ! $usePlain) {
            // O runner aplica o proprio lock e repassa ao processo filho.
            $result = app(TolerantMigrateRunner::class)->run(base_path(), function (string $chunk): void {
                $this->output->write($chunk);
            });

            return $result['ok'] ? self::SUCCESS : self::FAILURE;
        }

        $lock = MigrateGuard::adquirirLock();
        if ($lock !== null) {
            $this->components->error($lock);

            return self::FAILURE;
        }

        try {
            return parent::handle();
        } finally {
            MigrateGuard::liberarLock();
        }
    }
}

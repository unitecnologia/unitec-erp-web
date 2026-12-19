<?php

namespace App\Support\Erp\Backup;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Bloqueio único para backup automático, manual, pré-update e restauração.
 *
 * O "lease" (operation-lock.json) identifica a operação e sobrevive entre requisições (restauração em
 * etapas). Durante cada etapa o processo segura flock em operation-lock.active: enquanto ele estiver
 * preso a operação é considerada viva, por mais longa que seja. Lease sem processo ativo e sem
 * atividade há mais de IDLE_SECONDS é tratado como abandonado e pode ser recuperado.
 */
final class BackupOperationLock
{
    /** Pausa máxima sem etapa em execução (entre requisições da restauração ou após queda do processo). */
    private const IDLE_SECONDS = 120;

    /** Espera do dono da operação pelo arquivo .active (outro processo só o testa por instantes). */
    private const HOLD_WAIT_SECONDS = 10;

    public function acquire(string $kind, int $waitSeconds = 0): ?string
    {
        $deadline = time() + max(0, $waitSeconds);

        while (true) {
            $token = $this->tryAcquire($kind);

            if ($token !== null || time() >= $deadline) {
                return $token;
            }

            sleep(2);
        }
    }

    /**
     * Executa uma etapa da operação dona do token, mantendo o .active preso durante toda a execução.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function hold(string $token, callable $callback): mixed
    {
        $handle = $this->open('active');
        $deadline = time() + self::HOLD_WAIT_SECONDS;

        while (! flock($handle, LOCK_EX | LOCK_NB)) {
            if (time() >= $deadline) {
                fclose($handle);

                throw new RuntimeException('Outra operação de backup/restauração está em execução.');
            }

            usleep(200_000);
        }

        try {
            if (! $this->touch($token)) {
                throw new RuntimeException('O bloqueio desta operação expirou ou foi assumido por outra; refaça a operação.');
            }

            try {
                return $callback();
            } finally {
                $this->touch($token);
            }
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    public function release(string $token): void
    {
        if ($token === '') {
            return;
        }

        $this->withMutex(function () use ($token): void {
            if (($this->readLease()['token'] ?? null) === $token) {
                @unlink($this->path('json'));
            }
        });
    }

    public function busyMessage(): string
    {
        $lease = $this->withMutex(fn (): ?array => $this->readLease());

        if ($lease === null) {
            return 'Outra operação de backup/restauração está em andamento.';
        }

        return 'Operação de '.($lease['kind'] ?? 'backup').' em andamento desde '
            .date('H:i:s', (int) ($lease['started_at'] ?? time())).'.';
    }

    private function tryAcquire(string $kind): ?string
    {
        return $this->withMutex(function () use ($kind): ?string {
            $lease = $this->readLease();

            if ($lease !== null) {
                if (! $this->isAbandoned($lease)) {
                    return null;
                }

                Log::warning('erp.backup.lock.recovered', [
                    'kind' => $lease['kind'] ?? null,
                    'pid' => $lease['pid'] ?? null,
                    'started_at' => $lease['started_at'] ?? null,
                    'heartbeat_at' => $lease['heartbeat_at'] ?? null,
                ]);
            }

            $token = bin2hex(random_bytes(16));
            $now = time();

            $this->writeLease([
                'token' => $token,
                'kind' => $kind,
                'pid' => getmypid(),
                'started_at' => $now,
                'heartbeat_at' => $now,
            ]);

            return $token;
        });
    }

    /**
     * @param  array<string, mixed>  $lease
     */
    private function isAbandoned(array $lease): bool
    {
        $handle = $this->open('active');
        $running = ! flock($handle, LOCK_EX | LOCK_NB);

        if (! $running) {
            flock($handle, LOCK_UN);
        }

        fclose($handle);

        return ! $running && time() - (int) ($lease['heartbeat_at'] ?? 0) > self::IDLE_SECONDS;
    }

    private function touch(string $token): bool
    {
        return $this->withMutex(function () use ($token): bool {
            $lease = $this->readLease();

            if (($lease['token'] ?? null) !== $token) {
                return false;
            }

            $lease['heartbeat_at'] = time();
            $this->writeLease($lease);

            return true;
        });
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function withMutex(callable $callback): mixed
    {
        $handle = $this->open('mutex');
        flock($handle, LOCK_EX);

        try {
            return $callback();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readLease(): ?array
    {
        $path = $this->path('json');

        if (! is_file($path)) {
            return null;
        }

        $data = json_decode((string) @file_get_contents($path), true);

        return is_array($data) && is_string($data['token'] ?? null) ? $data : null;
    }

    /**
     * @param  array<string, mixed>  $lease
     */
    private function writeLease(array $lease): void
    {
        $path = $this->path('json');
        $tmp = $path.'.'.bin2hex(random_bytes(4)).'.tmp';

        if (file_put_contents($tmp, json_encode($lease)) === false || ! @rename($tmp, $path)) {
            @unlink($tmp);

            throw new RuntimeException('Não foi possível gravar o bloqueio de backup.');
        }
    }

    /**
     * @return resource
     */
    private function open(string $suffix)
    {
        $path = $this->path($suffix);
        File::ensureDirectoryExists(dirname($path));
        $handle = @fopen($path, 'c');

        if ($handle === false) {
            throw new RuntimeException('Não foi possível abrir o bloqueio de backup: '.$path);
        }

        return $handle;
    }

    private function path(string $suffix): string
    {
        return storage_path('app/backup/operation-lock.'.$suffix);
    }
}

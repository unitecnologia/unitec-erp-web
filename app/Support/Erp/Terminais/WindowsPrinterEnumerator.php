<?php

namespace App\Support\Erp\Terminais;

/**
 * Lista impressoras instaladas no Windows do PC onde o PHP roda (caixa local).
 *
 * Sem filtro por nome, fabricante, modelo ou porta.
 * Prefere o Device Service (:9330); fallbacks locais não usam WMIC (removido no Windows recente).
 */
final class WindowsPrinterEnumerator
{
    private const TIMEOUT_SECONDS = 4;

    /** @var list<string>|null */
    private static ?array $cache = null;

    private static int $cacheAt = 0;

    private const CACHE_TTL_SECONDS = 120;

    /**
     * @return list<string>
     */
    public static function names(bool $forceRefresh = false): array
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            return [];
        }

        if (! $forceRefresh && self::$cache !== null && (time() - self::$cacheAt) < self::CACHE_TTL_SECONDS) {
            return self::$cache;
        }

        $names = self::viaDeviceService();

        if ($names === []) {
            $names = self::viaPowerShell();
        }

        if ($names === []) {
            $names = self::viaRegistry();
        }

        $names = self::normalizeNames($names);

        self::$cache = $names;
        self::$cacheAt = time();

        return self::$cache;
    }

    /**
     * @param  list<mixed>  $names
     * @return list<string>
     */
    public static function normalizeNames(array $names): array
    {
        $clean = [];

        foreach ($names as $name) {
            if (is_array($name)) {
                $name = $name['name'] ?? $name['Name'] ?? $name['printer'] ?? $name['Printer'] ?? '';
            }

            $name = trim((string) $name);
            if ($name === '' || strcasecmp($name, 'Name') === 0) {
                continue;
            }

            if (preg_match('/^RAW:(.+)$/iu', $name, $m) === 1) {
                $name = trim($m[1]);
            }

            if ($name !== '') {
                $clean[] = $name;
            }
        }

        $clean = array_values(array_unique($clean));
        natcasesort($clean);

        return array_values($clean);
    }

    /**
     * @return list<string>
     */
    private static function viaDeviceService(): array
    {
        $base = rtrim((string) config('unitec.device_service.base_url', 'http://127.0.0.1:9330'), '/');
        $url = $base.'/api/printers';

        $ctx = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => self::TIMEOUT_SECONDS,
                'ignore_errors' => true,
                'header' => "Accept: application/json\r\n",
            ],
        ]);

        $raw = @file_get_contents($url, false, $ctx);
        if ($raw === false || $raw === '') {
            return [];
        }

        $json = json_decode($raw, true);
        if (! is_array($json)) {
            return [];
        }

        $list = $json['printers'] ?? $json['Printers'] ?? null;
        if (! is_array($list)) {
            return [];
        }

        return self::normalizeNames($list);
    }

    /**
     * @return list<string>
     */
    private static function viaPowerShell(): array
    {
        // Sem Start-Job: o módulo PrintManagement falha com frequência em jobs.
        // O timeout fica no proc_open abaixo.
        $script = 'Get-Printer | Select-Object -ExpandProperty Name';
        $cmd = 'powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -Command "'.$script.'"';

        return self::runCommand($cmd);
    }

    /**
     * @return list<string>
     */
    private static function viaRegistry(): array
    {
        $script = '$p=\'HKLM:\\SOFTWARE\\Microsoft\\Windows NT\\CurrentVersion\\Print\\Printers\';'
            .'if(Test-Path $p){Get-ChildItem $p | Select-Object -ExpandProperty PSChildName}';
        $cmd = 'powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -Command "'.$script.'"';

        return self::runCommand($cmd);
    }

    /**
     * @return list<string>
     */
    private static function runCommand(string $command): array
    {
        if (! function_exists('proc_open')) {
            return [];
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = @proc_open($command, $descriptors, $pipes, null, null);

        if (! is_resource($process)) {
            return [];
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $started = microtime(true);
        $pid = null;

        while (true) {
            $status = proc_get_status($process);
            if ($pid === null && isset($status['pid'])) {
                $pid = (int) $status['pid'];
            }

            $chunk = stream_get_contents($pipes[1]);
            if (is_string($chunk) && $chunk !== '') {
                $stdout .= $chunk;
            }
            stream_get_contents($pipes[2]);

            if (! ($status['running'] ?? false)) {
                break;
            }

            if ((microtime(true) - $started) >= self::TIMEOUT_SECONDS + 2) {
                self::killProcessTree($pid);
                @proc_terminate($process, 9);
                break;
            }

            usleep(40_000);
        }

        $chunk = stream_get_contents($pipes[1]);
        if (is_string($chunk) && $chunk !== '') {
            $stdout .= $chunk;
        }

        fclose($pipes[1]);
        fclose($pipes[2]);
        @proc_close($process);

        $lines = [];
        foreach (preg_split('/\R/', $stdout) ?: [] as $line) {
            $line = trim((string) $line);
            if ($line === '' || strcasecmp($line, 'Name') === 0) {
                continue;
            }
            $lines[] = $line;
        }

        return $lines;
    }

    private static function killProcessTree(?int $pid): void
    {
        if ($pid === null || $pid <= 0 || PHP_OS_FAMILY !== 'Windows') {
            return;
        }

        @exec('taskkill /F /T /PID '.$pid.' 2>NUL');
    }
}

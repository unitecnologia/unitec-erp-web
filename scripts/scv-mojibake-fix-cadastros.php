<?php

declare(strict_types=1);

/**
 * Correção pontual de mojibake SCV (WIN1252 lido como CP1250/ISO-8859-2) em
 * products / people / empresas — SOMENTE DEV.
 *
 * Padrão: dry-run (relatório + backup). UPDATE só com --apply após autorização.
 * Reversão: --revert=caminho/do/backup.json
 *
 * Uso:
 *   tools\php\php.exe scripts\scv-mojibake-fix-cadastros.php
 *   tools\php\php.exe scripts\scv-mojibake-fix-cadastros.php --apply
 *   tools\php\php.exe scripts\scv-mojibake-fix-cadastros.php --revert=storage/app/scv-mojibake-backup-....json
 */

require __DIR__.'/../vendor/autoload.php';

$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$args = array_slice($argv, 1);
$apply = in_array('--apply', $args, true);
$revert = null;
foreach ($args as $arg) {
    if (str_starts_with($arg, '--revert=')) {
        $revert = substr($arg, 9);
    }
}

$dbName = (string) config('database.connections.'.config('database.default').'.database');
$env = (string) config('app.env');

echo "env={$env} db={$dbName}\n";

if (! in_array($env, ['local', 'testing'], true) && ! in_array('--force-env', $args, true)) {
    fwrite(STDERR, "Abortado: só roda em APP_ENV=local/testing (use --force-env se tiver certeza).\n");
    exit(1);
}

if ($dbName === '' || $dbName === ':memory:') {
    fwrite(STDERR, "Abortado: database inválido ({$dbName}).\n");
    exit(1);
}

/** @var array<string, string> */
$coreMap = [
    "\u{0102}" => "\u{00C3}", // Ă → Ã
    "\u{0103}" => "\u{00E3}", // ă → ã
    "\u{0150}" => "\u{00D5}", // Ő → Õ
    "\u{0151}" => "\u{00F5}", // ő → õ
    "\u{0118}" => "\u{00CA}", // Ę → Ê
    "\u{0119}" => "\u{00EA}", // ę → ê
];

$fixValue = static function (string $value) use ($coreMap): string {
    $fixed = strtr($value, $coreMap);
    // ş/Ş → º somente em Nş / nş / NŞ (ordinal)
    $fixed = preg_replace('/(?<=\b[Nn])[\x{015E}\x{015F}]\.?/u', 'º', $fixed) ?? $fixed;

    return $fixed;
};

$hasBad = static function (string $value): bool {
    return (bool) preg_match('/[\x{0102}\x{0103}\x{0150}\x{0151}\x{0118}\x{0119}\x{015E}\x{015F}]/u', $value);
};

if (is_string($revert) && $revert !== '') {
    $path = $revert;
    if (! is_file($path)) {
        $path = base_path($revert);
    }
    if (! is_file($path)) {
        fwrite(STDERR, "Backup não encontrado: {$revert}\n");
        exit(1);
    }
    $payload = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    $rows = $payload['rows'] ?? [];
    if (! is_array($rows) || $rows === []) {
        fwrite(STDERR, "Backup sem linhas.\n");
        exit(1);
    }
    DB::transaction(function () use ($rows): void {
        foreach ($rows as $row) {
            $table = (string) ($row['table'] ?? '');
            $id = (int) ($row['id'] ?? 0);
            $before = $row['before'] ?? [];
            if ($table === '' || $id <= 0 || ! is_array($before) || $before === []) {
                continue;
            }
            DB::table($table)->where('id', $id)->update($before);
            echo "reverted {$table}#{$id}\n";
        }
    });
    echo "OK revert=".count($rows)." linha(s)\n";
    exit(0);
}

$tables = [
    'empresas' => [
        'nome', 'razao_social', 'fantasia', 'endereco', 'complemento', 'bairro', 'cidade',
        'obs_fisco', 'obs_carne', 'obs_nfce', 'obs_contribuinte',
    ],
    'products' => ['descricao', 'info_adicionais', 'marca', 'grupo', 'ncm_descricao'],
    'people' => [
        'nome_razao', 'apelido_fantasia', 'endereco', 'complemento', 'bairro', 'cidade_nome', 'observacoes',
    ],
];

$empresas = DB::table('empresas')->select(['id', 'codigo', 'nome', 'razao_social', 'fantasia', 'cnpj'])->orderBy('id')->get();
echo "empresas_no_banco=".$empresas->count()."\n";
foreach ($empresas as $e) {
    echo "  emp#{$e->id} codigo=".($e->codigo ?? '')." nome=".($e->nome ?? '')." cnpj=".($e->cnpj ?? '')."\n";
}

$planned = [];
$reportRows = [];

foreach ($tables as $table => $cols) {
    $cols = array_values(array_filter($cols, static fn (string $c): bool => Schema::hasColumn($table, $c)));
    $select = array_values(array_unique(array_merge(['id', 'codigo'], $cols)));
    $all = DB::table($table)->select($select)->orderBy('id')->get();
    foreach ($all as $row) {
        $before = [];
        $after = [];
        foreach ($cols as $col) {
            $val = (string) ($row->{$col} ?? '');
            if ($val === '' || ! $hasBad($val)) {
                continue;
            }
            $fixed = $fixValue($val);
            if ($fixed === $val) {
                // Contém ş fora de Nş — não alterar automaticamente.
                continue;
            }
            $before[$col] = $val;
            $after[$col] = $fixed;
        }
        if ($before === []) {
            continue;
        }
        $planned[] = [
            'table' => $table,
            'id' => (int) $row->id,
            'codigo' => $row->codigo ?? null,
            'before' => $before,
            'after' => $after,
        ];
        $reportRows[] = [
            'table' => $table,
            'id' => (int) $row->id,
            'codigo' => $row->codigo ?? null,
            'changes' => array_map(
                static fn (string $col): array => [
                    'column' => $col,
                    'before' => $before[$col],
                    'after' => $after[$col],
                ],
                array_keys($before),
            ),
        ];
    }
}

$stamp = date('Ymd_His');
$reportPath = storage_path("app/scv-mojibake-report-dev-{$stamp}.json");
$backupPath = storage_path("app/scv-mojibake-backup-dev-{$stamp}.json");

$report = [
    'database' => $dbName,
    'app_env' => $env,
    'generated_at' => date('c'),
    'mode' => $apply ? 'apply' : 'dry-run',
    'map' => ['Ă→Ã', 'ă→ã', 'Ő→Õ', 'ő→õ', 'Ę→Ê', 'ę→ê', 'ş/Ş→º só em Nş'],
    'totals' => [
        'empresas' => count(array_filter($planned, static fn ($r) => $r['table'] === 'empresas')),
        'products' => count(array_filter($planned, static fn ($r) => $r['table'] === 'products')),
        'people' => count(array_filter($planned, static fn ($r) => $r['table'] === 'people')),
        'rows' => count($planned),
    ],
    'empresas_contexto' => $empresas->map(static fn ($e) => [
        'id' => (int) $e->id,
        'codigo' => $e->codigo,
        'nome' => $e->nome,
        'cnpj' => $e->cnpj,
    ])->all(),
    'rows' => $reportRows,
];

@mkdir(dirname($reportPath), 0777, true);
file_put_contents($reportPath, json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
file_put_contents($backupPath, json_encode([
    'database' => $dbName,
    'generated_at' => date('c'),
    'purpose' => 'backup pre-update para --revert',
    'rows' => array_map(static fn ($r) => [
        'table' => $r['table'],
        'id' => $r['id'],
        'codigo' => $r['codigo'],
        'before' => $r['before'],
        'after' => $r['after'],
    ], $planned),
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

echo 'TOTALS='.json_encode($report['totals'], JSON_UNESCAPED_UNICODE).PHP_EOL;
echo "REPORT={$reportPath}\n";
echo "BACKUP={$backupPath}\n";

foreach (array_slice($reportRows, 0, 25) as $row) {
    echo json_encode($row, JSON_UNESCAPED_UNICODE).PHP_EOL;
}
if (count($reportRows) > 25) {
    echo '... +'.(count($reportRows) - 25)." linha(s)\n";
}

if (! $apply) {
    echo "DRY-RUN: nenhum UPDATE. Para aplicar (após autorização): --apply\n";
    exit(0);
}

DB::transaction(function () use ($planned): void {
    foreach ($planned as $row) {
        DB::table($row['table'])->where('id', $row['id'])->update($row['after']);
        echo "updated {$row['table']}#{$row['id']}\n";
    }
});

echo 'OK apply='.count($planned)." linha(s). Reverter com --revert={$backupPath}\n";

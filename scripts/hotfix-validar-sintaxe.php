<?php

declare(strict_types=1);

/**
 * Valida sintaxe de um arquivo do pacote HOTFIX (mesma regra de HotfixService::validarSintaxe).
 *
 * Uso: php scripts/hotfix-validar-sintaxe.php <caminho-logico> <arquivo-fisico>
 *
 * - .json      → json_decode (JSON_THROW_ON_ERROR)
 * - .blade.php → blade.compiler->compileString + token_get_all(TOKEN_PARSE)
 * - demais     → token_get_all(TOKEN_PARSE)
 *
 * Exit 0 = ok; exit 1 = erro (mensagem em STDERR).
 */

if ($argc < 3) {
    fwrite(STDERR, "Uso: php scripts/hotfix-validar-sintaxe.php <caminho-logico> <arquivo-fisico>\n");
    exit(1);
}

$caminho = str_replace('\\', '/', (string) $argv[1]);
$arquivo = (string) $argv[2];

if ($arquivo === '' || ! is_file($arquivo)) {
    fwrite(STDERR, "Arquivo nao encontrado: {$arquivo}\n");
    exit(1);
}

$conteudo = (string) file_get_contents($arquivo);

try {
    if (str_ends_with($caminho, '.json')) {
        json_decode($conteudo, false, 512, JSON_THROW_ON_ERROR);
        exit(0);
    }

    if (str_ends_with($caminho, '.blade.php')) {
        require dirname(__DIR__).'/vendor/autoload.php';
        $app = require dirname(__DIR__).'/bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $conteudo = app('blade.compiler')->compileString($conteudo);
    }

    token_get_all($conteudo, TOKEN_PARSE);
} catch (Throwable $e) {
    fwrite(STDERR, 'Erro de sintaxe em '.$caminho.': '.$e->getMessage()."\n");
    exit(1);
}

exit(0);

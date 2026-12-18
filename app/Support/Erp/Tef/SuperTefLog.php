<?php

namespace App\Support\Erp\Tef;

use App\Models\Terminal;
use App\Models\TefIntencao;
use Throwable;

/**
 * Log dedicado do SuperTEF em storage/logs/supertef.log.
 * Não grava token, chave, senha, cartão nem URL com segredo.
 * Falha de log não altera cobrança nem dispara outro POST.
 */
final class SuperTefLog
{
    private const MAX_BYTES = 1048576;

    private const MANTER = 7;

    /** @var array<string, mixed> */
    private static array $contexto = [];

    private static ?string $arquivoTeste = null;

    private static ?int $limiteTeste = null;

    /**
     * @param  array<string, mixed>  $contexto
     */
    public static function com(array $contexto, callable $acao): mixed
    {
        $anterior = self::$contexto;
        self::$contexto = array_merge($anterior, self::filtrar($contexto));

        try {
            return $acao();
        } finally {
            self::$contexto = $anterior;
        }
    }

    public static function usarArquivoDeTeste(?string $arquivo, ?int $limiteBytes = null): void
    {
        self::$arquivoTeste = $arquivo;
        self::$limiteTeste = $limiteBytes;
    }

    public static function ok(string $operacao, string $metodo, string $endpoint, int $http, int $ms): void
    {
        self::emitir('INFO', $operacao, $metodo, $endpoint, $http, $ms, '', null, '');
    }

    public static function falha(
        string $operacao,
        string $metodo,
        string $endpoint,
        int $http,
        int $ms,
        string $mensagem,
        ?Throwable $erro = null,
        string $tratadaComo = 'api',
    ): void {
        self::emitir('ERRO', $operacao, $metodo, $endpoint, $http, $ms, $mensagem, $erro, $tratadaComo);
    }

    public static function falhaConfig(string $motivo): void
    {
        $ctx = self::$contexto;
        $ctx['operacao'] = 'config';
        self::com($ctx, function () use ($motivo): void {
            self::emitir('ERRO', 'config', '', '', 0, 0, $motivo, null, 'config');
        });
    }

    public static function configuracao(?Terminal $terminal, ?TefIntencao $intencao, string $motivo, int $pos = 0): void
    {
        self::com([
            'operacao' => 'config',
            'empresa' => (int) ($intencao->empresa_id ?? $terminal?->empresa_id ?? 0),
            'terminal' => (int) ($terminal?->id ?? 0),
            'pos' => $pos > 0 ? $pos : (int) ($intencao->pos_id ?? 0),
            'intencao' => (int) ($intencao->id ?? 0),
            'order' => (string) ($intencao->order_id ?? ''),
        ], function () use ($motivo): void {
            self::emitir('ERRO', 'config', '', '', 0, 0, $motivo, null, 'config');
        });
    }

    public static function limpar(string $texto): string
    {
        $texto = str_replace(["\r", "\n"], ' ', $texto);
        $texto = (string) preg_replace('/https?:\/\/\S+/iu', '[url]', $texto);
        $texto = (string) preg_replace('/(?<!\d)\d{13,19}(?!\d)/', '[cartao]', $texto);
        $texto = (string) preg_replace('/(?<!\d)(?:\d{4}[ -]){3}\d{4}(?!\d)/', '[cartao]', $texto);
        $texto = SuperTefPdvGate::mensagemOperador($texto);

        return $texto === 'A API SuperTEF não informou o motivo.' ? '' : $texto;
    }

    /**
     * @return array{0: int, 1: string}
     */
    public static function detalheCurl(Throwable $erro): array
    {
        $errno = 0;
        $texto = '';
        $atual = $erro;
        $passos = 0;

        while ($atual instanceof Throwable && $passos < 6) {
            if (method_exists($atual, 'getHandlerContext')) {
                $ctx = $atual->getHandlerContext();
                if (is_array($ctx)) {
                    $errno = (int) ($ctx['errno'] ?? $errno);
                    if ($texto === '' && isset($ctx['error']) && is_scalar($ctx['error'])) {
                        $texto = (string) $ctx['error'];
                    }
                }
            }

            if ($errno === 0 && preg_match('/cURL error (\d+)/', $atual->getMessage(), $m) === 1) {
                $errno = (int) $m[1];
            }

            $atual = $atual->getPrevious();
            $passos++;
        }

        if ($texto === '') {
            $texto = $erro->getMessage();
        }

        return [$errno, self::limpar($texto)];
    }

    private static function emitir(
        string $nivel,
        string $operacao,
        string $metodo,
        string $endpoint,
        int $http,
        int $ms,
        string $mensagem,
        ?Throwable $erro,
        string $tratadaComo,
    ): void {
        try {
            if (self::silencioso()) {
                return;
            }

            $op = self::operacao($operacao);
            $partes = [
                '['.date('Y-m-d H:i:s').']',
                $nivel,
                $op,
                'empresa='.self::inteiro('empresa'),
                'terminal='.self::inteiro('terminal'),
                'pos='.self::inteiro('pos'),
                'intencao='.self::inteiro('intencao'),
                'order='.self::pedido(),
            ];

            if ($tratadaComo !== 'config') {
                $partes[] = strtoupper($metodo);
                $partes[] = self::endpoint($endpoint);
                $partes[] = 'http='.$http;
                $partes[] = 'ms='.max(0, $ms);
            }

            if ($erro !== null) {
                [$curl, $textoCurl] = self::detalheCurl($erro);
                $partes[] = 'curl='.$curl;
                $partes[] = 'classe='.$erro::class;
                $partes[] = 'tratada_como='.(in_array($tratadaComo, ['rede', 'api', 'config'], true) ? $tratadaComo : 'api');
                $mensagem = $textoCurl !== '' ? $textoCurl : $mensagem;
            } elseif ($tratadaComo === 'api') {
                $partes[] = 'tratada_como=api';
            }

            $mensagem = self::limpar($mensagem);
            if ($mensagem !== '') {
                $partes[] = 'erro="'.str_replace('"', "'", $mensagem).'"';
            }

            self::gravar(implode(' ', $partes).PHP_EOL);
        } catch (Throwable) {
            // O log não pode interromper o pagamento.
        }
    }

    private static function gravar(string $linha): void
    {
        $arquivo = self::arquivo();
        $dir = dirname($arquivo);
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            return;
        }

        $lock = @fopen($arquivo.'.lock', 'cb');
        if ($lock === false) {
            return;
        }

        try {
            if (! flock($lock, LOCK_EX)) {
                return;
            }

            self::girar($arquivo);
            file_put_contents($arquivo, $linha, FILE_APPEND);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function girar(string $arquivo): void
    {
        if (! is_file($arquivo)) {
            return;
        }

        $tamanho = filesize($arquivo);
        $velho = date('Y-m-d', (int) filemtime($arquivo)) !== date('Y-m-d');
        $cheio = $tamanho !== false && $tamanho >= self::limite();

        if (! $velho && ! $cheio) {
            return;
        }

        $destino = dirname($arquivo).DIRECTORY_SEPARATOR.'supertef-'.date('Ymd-His').'.log';
        if (is_file($destino)) {
            $destino = dirname($arquivo).DIRECTORY_SEPARATOR.'supertef-'.date('Ymd-His').'-'.bin2hex(random_bytes(2)).'.log';
        }

        @rename($arquivo, $destino);

        $antigos = glob(dirname($arquivo).DIRECTORY_SEPARATOR.'supertef-*.log') ?: [];
        usort($antigos, static fn (string $a, string $b): int => filemtime($b) <=> filemtime($a));

        foreach (array_slice($antigos, self::MANTER) as $velhoArquivo) {
            @unlink($velhoArquivo);
        }
    }

    private static function silencioso(): bool
    {
        try {
            return app()->runningUnitTests() && self::$arquivoTeste === null;
        } catch (Throwable) {
            return false;
        }
    }

    private static function arquivo(): string
    {
        return self::$arquivoTeste ?? storage_path('logs'.DIRECTORY_SEPARATOR.'supertef.log');
    }

    private static function limite(): int
    {
        return self::$limiteTeste ?? self::MAX_BYTES;
    }

    /**
     * @param  array<string, mixed>  $contexto
     * @return array<string, mixed>
     */
    private static function filtrar(array $contexto): array
    {
        $limpo = [];
        foreach (['operacao', 'empresa', 'terminal', 'pos', 'intencao', 'order'] as $chave) {
            if (array_key_exists($chave, $contexto)) {
                $limpo[$chave] = $contexto[$chave];
            }
        }

        return $limpo;
    }

    private static function operacao(string $padrao): string
    {
        $op = (string) (self::$contexto['operacao'] ?? $padrao);
        $permitidas = ['teste', 'envio', 'consulta', 'recuperacao', 'cancelamento', 'config'];

        if (in_array($op, $permitidas, true)) {
            return $op;
        }

        return in_array($padrao, $permitidas, true) ? $padrao : 'config';
    }

    private static function inteiro(string $chave): int
    {
        return (int) (self::$contexto[$chave] ?? 0);
    }

    private static function pedido(): string
    {
        $order = (string) preg_replace('/[^A-Za-z0-9\-]/', '', (string) (self::$contexto['order'] ?? ''));

        return substr($order, 0, 48);
    }

    private static function endpoint(string $endpoint): string
    {
        $path = parse_url($endpoint, PHP_URL_PATH);
        $path = is_string($path) && $path !== '' ? $path : $endpoint;
        $path = strtok($path, '?') ?: $path;
        $path = (string) preg_replace('/[^A-Za-z0-9\/_\-]/', '', $path);

        return substr($path, 0, 80);
    }
}

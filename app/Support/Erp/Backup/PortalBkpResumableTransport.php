<?php

namespace App\Support\Erp\Backup;

use App\Support\Erp\License\LicencaHttpClient;
use GuzzleHttp\Psr7\LimitStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Throwable;

/**
 * Transporte resumível do .sql.gz ao portal: sessão no portal (X-BKP-Token) e partes enviadas
 * direto ao App Storage (sem token). A URL da sessão é credencial temporária: só vive em memória
 * e é obtida de novo do portal a cada ciclo, junto com o nextOffset para retomar.
 *
 * Resultado: kind = confirmed | deferred | retryable | permanent | renew | aborted.
 */
final class PortalBkpResumableTransport
{
    public const PART_BYTES = 8 * 1024 * 1024;

    public const MAX_BYTES = 2 * 1024 * 1024 * 1024;

    private const CONNECT_TIMEOUT = 15;

    private const PORTAL_TIMEOUT = 60;

    /** 8 MiB em 120 s exige ~0,6 Mbit/s de subida. */
    private const PART_TIMEOUT = 120;

    /** Falhas seguidas sem progresso antes de desistir neste ciclo. */
    private const MAX_FAILURES = 3;

    private const INIT_POLLS = 3;

    private const MAX_STEPS = 500;

    /**
     * @param  array<string, mixed>  $job
     * @param  callable(int $offset): bool  $onProgress  persiste o progresso; false = job não é mais desta execução
     * @return array<string, mixed>
     */
    public function send(array $job, string $token, int $deadline, callable $onProgress): array
    {
        $base = rtrim((string) config('unitec.licenca_api.base_url', ''), '/');

        if (! $this->isHttpsUrl($base)) {
            return $this->outcome('permanent', null, 'CONFIG', 'Endereço do portal não usa HTTPS; envio bloqueado.');
        }

        $ctx = [
            'base' => $base.'/api/bkp/'.$job['cnpj'].'/arquivo/resumable',
            'token' => $token,
            'upload_id' => (string) $job['upload_id'],
            'size' => (int) $job['size_bytes'],
            'sha256' => strtolower((string) $job['sha256']),
            'file_name' => (string) $job['file_name'],
            'generated_at' => (string) $job['generated_at'],
            'path' => (string) $job['path'],
        ];

        $offset = (int) ($job['next_offset'] ?? 0);
        $started = (bool) ($job['remote_started'] ?? false);
        $progressed = false;
        $failures = 0;
        $polls = 0;

        $state = $started ? $this->status($ctx) : $this->start($ctx);

        for ($step = 0; $step < self::MAX_STEPS; $step++) {
            if (in_array($state['kind'], ['session', 'finalize', 'confirmed'], true) && ! $started) {
                $started = true;
                if (! $onProgress($state['kind'] === 'session' ? $state['offset'] : $offset)) {
                    return $this->outcome('aborted', null, 'ABORTED', 'Envio substituído durante a execução.');
                }
            }

            switch ($state['kind']) {
                case 'session':
                    if (time() >= $deadline) {
                        return $this->deferred(0, 'PARTIAL', $this->partialMessage($state['offset'], $ctx['size']), $state['offset'], $progressed);
                    }

                    $sent = $this->sendParts($ctx, $state['url'], $state['offset'], $deadline, $onProgress);
                    $offset = $sent['offset'];

                    if ($sent['advanced']) {
                        $progressed = true;
                        $failures = 0;
                    }

                    if ($sent['kind'] === 'complete') {
                        $state = $this->finalize($ctx);
                        break;
                    }

                    if ($sent['kind'] === 'deadline') {
                        return $this->deferred(0, 'PARTIAL', $this->partialMessage($offset, $ctx['size']), $offset, $progressed);
                    }

                    if ($sent['kind'] === 'aborted') {
                        return $this->outcome('aborted', null, 'ABORTED', 'Envio substituído durante a execução.');
                    }

                    if (++$failures > self::MAX_FAILURES) {
                        return $this->outcome('retryable', $sent['http'], $sent['code'], $sent['message'], $offset, $progressed);
                    }

                    $state = $this->status($ctx);
                    break;

                case 'finalize':
                    $state = $this->finalize($ctx);
                    break;

                case 'start':
                    if (++$failures > self::MAX_FAILURES) {
                        return $this->outcome('retryable', $state['http'] ?? null, 'UPLOAD_NOT_FOUND', 'Portal não manteve a sessão de envio.', $offset, $progressed);
                    }
                    $offset = 0;
                    $state = $this->start($ctx);
                    break;

                case 'resync':
                    if (++$failures > self::MAX_FAILURES) {
                        return $this->outcome('retryable', $state['http'] ?? null, $state['code'], $state['message'], $offset, $progressed);
                    }
                    $state = $this->status($ctx);
                    break;

                case 'initializing':
                    if (++$polls > self::INIT_POLLS) {
                        return $this->deferred(30, 'SESSION_INITIALIZING', 'Portal ainda preparando a sessão de envio.', $offset, $progressed);
                    }
                    sleep(2);
                    $state = $this->status($ctx);
                    break;

                case 'confirmed':
                    return array_merge($state, ['offset' => $ctx['size'], 'progressed' => $progressed]);

                default:
                    return array_merge($state, ['offset' => $offset, 'progressed' => $progressed]);
            }
        }

        return $this->outcome('retryable', null, 'NO_PROGRESS', 'Envio sem progresso nesta execução.', $offset, $progressed);
    }

    /**
     * @param  array<string, mixed>  $ctx
     * @return array<string, mixed>
     */
    private function start(array $ctx): array
    {
        try {
            $response = $this->portal($ctx)->post($ctx['base'], [
                'uploadId' => $ctx['upload_id'],
                'fileName' => $ctx['file_name'],
                'sizeBytes' => $ctx['size'],
                'sha256' => $ctx['sha256'],
                'generatedAt' => $ctx['generated_at'],
            ]);
        } catch (Throwable) {
            return $this->outcome('retryable', null, 'CONNECTION', 'Conexão com o portal interrompida ao iniciar o envio.');
        }

        return $this->portalState($response, $ctx, 'start');
    }

    /**
     * @param  array<string, mixed>  $ctx
     * @return array<string, mixed>
     */
    private function status(array $ctx): array
    {
        try {
            $response = $this->portal($ctx)->get($ctx['base'].'/'.rawurlencode($ctx['upload_id']));
        } catch (Throwable) {
            return $this->outcome('retryable', null, 'CONNECTION', 'Conexão com o portal interrompida ao consultar o envio.');
        }

        return $this->portalState($response, $ctx, 'status');
    }

    /**
     * @param  array<string, mixed>  $ctx
     * @return array<string, mixed>
     */
    private function finalize(array $ctx): array
    {
        try {
            $response = $this->portal($ctx)->send('POST', $ctx['base'].'/'.rawurlencode($ctx['upload_id']).'/finalizar');
        } catch (Throwable) {
            // A finalização pode ter sido aplicada: a consulta seguinte (mesmo UUID) esclarece.
            return $this->outcome('resync', null, 'CONNECTION', 'Conexão interrompida ao finalizar; consultando o portal.');
        }

        return $this->portalState($response, $ctx, 'finalize');
    }

    /**
     * Envia partes de PART_BYTES a partir de $offset, lendo o arquivo por streaming (sem carregá-lo).
     *
     * @param  array<string, mixed>  $ctx
     * @param  callable(int): bool  $onProgress
     * @return array{kind: string, offset: int, advanced: bool, http: ?int, code: string, message: string}
     */
    private function sendParts(array $ctx, string $url, int $offset, int $deadline, callable $onProgress): array
    {
        $size = $ctx['size'];
        $advanced = false;
        $result = function (string $kind, ?int $http = null, string $code = '', string $message = '') use (&$offset, &$advanced): array {
            return ['kind' => $kind, 'offset' => $offset, 'advanced' => $advanced, 'http' => $http, 'code' => $code, 'message' => $message];
        };

        while ($offset < $size) {
            if (time() >= $deadline) {
                return $result('deadline');
            }

            $length = min(self::PART_BYTES, $size - $offset);
            $handle = @fopen($ctx['path'], 'rb');

            if ($handle === false) {
                return $result('error', null, 'IO', 'Não foi possível ler o backup compactado para envio.');
            }

            try {
                $response = $this->storage()
                    ->withHeaders([
                        'Content-Type' => 'application/octet-stream',
                        'Content-Length' => (string) $length,
                        'Content-Range' => 'bytes '.$offset.'-'.($offset + $length - 1).'/'.$size,
                    ])
                    ->send('PUT', $url, ['body' => new LimitStream(Utils::streamFor($handle), $length, $offset)]);
            } catch (Throwable) {
                return $result('error', null, 'CONNECTION', 'Conexão interrompida durante o envio de uma parte.');
            } finally {
                if (is_resource($handle)) {
                    fclose($handle);
                }
            }

            $http = $response->status();

            if ($http === 308) {
                // 308 = parte aceita, envio incompleto (não é redirecionamento). Range = bytes persistidos.
                $next = preg_match('/bytes=0-(\d+)/', (string) $response->header('Range'), $m) === 1 ? ((int) $m[1]) + 1 : 0;

                if ($next <= $offset || $next > $size) {
                    return $result('resync', $http, 'STORAGE_NO_PROGRESS', 'Armazenamento não confirmou a parte enviada.');
                }

                $offset = $next;
                $advanced = true;

                if (! $onProgress($offset)) {
                    return $result('aborted');
                }

                continue;
            }

            if ($http === 200 || $http === 201) {
                $offset = $size;
                $advanced = true;

                return $onProgress($offset) ? $result('complete', $http) : $result('aborted');
            }

            if ($http === 404 || $http === 410) {
                return $result('resync', $http, 'STORAGE_SESSION', 'Sessão de envio não aceita pelo armazenamento; consultando o portal.');
            }

            return $result('error', $http, 'STORAGE_HTTP_'.$http, 'Armazenamento recusou a parte (HTTP '.$http.').');
        }

        return $result('complete');
    }

    /**
     * @param  array<string, mixed>  $ctx
     * @return array<string, mixed>
     */
    private function portalState(Response $response, array $ctx, string $op): array
    {
        $http = $response->status();
        $data = $response->json();
        $data = is_array($data) ? $data : [];
        $rawCode = (string) ($data['code'] ?? $data['error'] ?? '');
        $code = preg_match('/^[A-Z][A-Z0-9_]{1,40}$/', $rawCode) === 1 ? $rawCode : '';
        $message = $this->safeText((string) ($data['message'] ?? $data['erro'] ?? ''));

        if ($data === [] && $http !== 429 && $http !== 503) {
            $isHtml = str_contains(strtolower((string) $response->header('Content-Type')), 'text/html')
                || str_starts_with(ltrim($response->body()), '<');

            return $this->outcome(
                'retryable',
                $http,
                $isHtml ? 'ENDPOINT_UNAVAILABLE' : 'INVALID_RESPONSE',
                $isHtml ? 'Envio resumível indisponível no portal (ainda não publicado ou URL incorreta).' : 'Resposta inválida do portal (HTTP '.$http.').',
            );
        }

        if ($http >= 200 && $http < 300) {
            return $this->successState($data, $ctx, $op, $http);
        }

        $text = fn (string $fallback): string => $message !== '' ? $message : $fallback;

        return match (true) {
            $http === 401 => $this->outcome('permanent', $http, 'UNAUTHORIZED', $text('Credencial de BKP recusada pelo portal; confira o token configurado no ERP.')),
            $http === 404 && $code === 'UPLOAD_NOT_FOUND' => $this->outcome('start', $http, $code, $text('Sessão de envio não encontrada.')),
            $http === 404 && $code === 'CLIENT_NOT_FOUND' => $this->outcome('permanent', $http, $code, $text('CNPJ não cadastrado no portal.')),
            $http === 404 => $this->outcome('retryable', $http, $code ?: 'ENDPOINT_UNAVAILABLE', $text('Envio resumível indisponível no portal.')),
            $http === 409 && $code === 'UPLOAD_IN_PROGRESS' => $this->deferred(120, $code, $text('Outra transferência deste cliente em andamento no portal; aguardando.'), http: $http),
            $http === 409 && $code === 'UPLOAD_INCOMPLETE' => $this->outcome('resync', $http, $code, $text('Portal ainda não recebeu todos os bytes; retomando.')),
            $http === 409 && $code === 'SESSION_INITIALIZING' => $this->outcome('initializing', $http, $code, $text('Sessão de envio sendo preparada.')),
            $http === 409 && $code === 'ID_REUSED' => $this->outcome('renew', $http, $code, $text('UUID já usado com outros dados; nova tentativa com novo UUID.')),
            $http === 410 => $this->outcome('renew', $http, $code ?: 'SESSION_EXPIRED', $text('Sessão de envio expirada; nova tentativa com novo UUID.')),
            $http === 413 => $this->outcome('permanent', $http, $code ?: 'INVALID_SIZE', $text('Backup compactado excede 2 GiB; não pode ser enviado ao portal.')),
            $http === 422 => $this->outcome('renew', $http, $code ?: 'INTEGRITY_MISMATCH', $text('Portal recusou o arquivo (tamanho ou SHA-256 divergente); nova tentativa com novo UUID.')),
            $http === 400 => $this->outcome('permanent', $http, $code ?: 'INVALID_DATA', $text('Portal recusou os dados do envio.')),
            $http === 429 || $http === 503 => $this->deferred($this->retryAfter($response), $code ?: 'HTTP_'.$http, $text('Portal ocupado; nova tentativa após o intervalo indicado.'), http: $http),
            default => $this->outcome('retryable', $http, $code ?: 'HTTP_'.$http, $text('Falha temporária no portal (HTTP '.$http.').')),
        };
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $ctx
     * @return array<string, mixed>
     */
    private function successState(array $data, array $ctx, string $op, int $http): array
    {
        if (($data['ok'] ?? null) !== true || (string) ($data['uploadId'] ?? '') !== $ctx['upload_id']) {
            return $this->outcome('retryable', $http, 'INVALID_RESPONSE', 'Resposta do portal não corresponde a este envio.');
        }

        $sizeOk = (int) ($data['sizeBytes'] ?? -1) === $ctx['size'];
        $hashOk = strtolower((string) ($data['sha256'] ?? '')) === $ctx['sha256'];

        if ((isset($data['sizeBytes']) && ! $sizeOk) || (isset($data['sha256']) && ! $hashOk)) {
            return $this->outcome('renew', $http, 'METADATA_MISMATCH', 'Portal informou tamanho/SHA-256 diferentes deste backup; nova tentativa com novo UUID.');
        }

        $status = (string) ($data['status'] ?? '');

        if ($status === 'recebido') {
            if ($sizeOk && $hashOk) {
                $cleanupPending = ($data['cleanupPending'] ?? false) === true;
                $replayed = ($data['replayed'] ?? false) === true;

                return $this->outcome('confirmed', $http, $replayed ? 'REPLAYED' : 'RECEBIDO', 'Arquivo recebido no portal.'
                    .($cleanupPending ? ' Limpeza da cópia anterior pendente no portal.' : ''));
            }

            return $op === 'finalize'
                ? $this->outcome('retryable', $http, 'INVALID_RESPONSE', 'Confirmação do portal sem tamanho/SHA-256; nova consulta.')
                : $this->outcome('finalize', $http, 'FINALIZE', '');
        }

        if ($status === 'enviado') {
            return $op === 'finalize'
                ? $this->outcome('resync', $http, 'NOT_CONFIRMED', 'Portal ainda não confirmou o arquivo.')
                : $this->outcome('finalize', $http, 'FINALIZE', '');
        }

        if ($status === 'enviando' && $op !== 'finalize') {
            $url = (string) ($data['uploadUrl'] ?? '');
            $next = $data['nextOffset'] ?? null;

            if (! $this->isHttpsUrl($url)) {
                return $this->outcome('retryable', $http, 'INSECURE_UPLOAD_URL', 'Portal devolveu destino de envio inválido ou sem HTTPS; envio bloqueado.');
            }

            if (! is_int($next) || $next < 0 || $next > $ctx['size']) {
                return $this->outcome('retryable', $http, 'INVALID_RESPONSE', 'Portal devolveu posição de retomada inválida.');
            }

            return ['kind' => 'session', 'url' => $url, 'offset' => $next];
        }

        return $this->outcome('retryable', $http, 'INVALID_RESPONSE', 'Estado de envio inesperado no portal.');
    }

    /**
     * @param  array<string, mixed>  $ctx
     */
    private function portal(array $ctx): PendingRequest
    {
        return LicencaHttpClient::make()
            ->withoutRedirecting()
            ->connectTimeout(self::CONNECT_TIMEOUT)
            ->timeout(self::PORTAL_TIMEOUT)
            ->withHeaders([
                'X-BKP-Token' => $ctx['token'],
                'Accept' => 'application/json',
            ]);
    }

    /** App Storage: sem X-BKP-Token e sem seguir redirecionamentos (308 é status do envio). */
    private function storage(): PendingRequest
    {
        return LicencaHttpClient::make()
            ->withoutRedirecting()
            ->connectTimeout(self::CONNECT_TIMEOUT)
            ->timeout(self::PART_TIMEOUT);
    }

    private function isHttpsUrl(string $url): bool
    {
        if ($url === '' || preg_match('/\s/', $url) === 1) {
            return false;
        }

        $parts = parse_url($url);

        return is_array($parts)
            && strtolower((string) ($parts['scheme'] ?? '')) === 'https'
            && (string) ($parts['host'] ?? '') !== ''
            && ! isset($parts['user'])
            && ! isset($parts['pass']);
    }

    private function retryAfter(Response $response): int
    {
        $raw = trim((string) $response->header('Retry-After'));
        $seconds = ctype_digit($raw) ? (int) $raw : (($ts = strtotime($raw)) !== false ? $ts - time() : 60);

        return max(2, min(3600, $seconds));
    }

    private function partialMessage(int $offset, int $size): string
    {
        $mb = fn (int $b): string => number_format($b / 1048576, 1, ',', '.');

        return 'Envio parcial ao portal: '.$mb($offset).' de '.$mb($size).' MB; continua no próximo ciclo.';
    }

    /** Remove URLs (podem conter credenciais temporárias) de textos vindos do portal. */
    private function safeText(string $text): string
    {
        return mb_substr(trim((string) preg_replace('~[a-z][a-z0-9+.-]*://\S+~i', '[url]', $text)), 0, 300);
    }

    /**
     * @return array<string, mixed>
     */
    private function deferred(int $wait, string $code, string $message, int $offset = 0, bool $progressed = false, ?int $http = null): array
    {
        return $this->outcome('deferred', $http, $code, $message, $offset, $progressed) + ['wait' => $wait];
    }

    /**
     * @return array<string, mixed>
     */
    private function outcome(string $kind, ?int $http, string $code, string $message, int $offset = 0, bool $progressed = false): array
    {
        return ['kind' => $kind, 'http' => $http, 'code' => $code, 'message' => $message, 'offset' => $offset, 'progressed' => $progressed];
    }
}

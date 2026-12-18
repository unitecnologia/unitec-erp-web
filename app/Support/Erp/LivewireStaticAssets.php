<?php

namespace App\Support\Erp;

use Throwable;

/**
 * Copia o JS do Livewire para public/livewire, no mesmo URL já usado pelas telas.
 *
 * FrankenPHP/Caddy entrega o arquivo estático sem subir o Laravel.
 * O PHP continua como fallback se a cópia não existir. O ?id= do manifest
 * permanece o versionamento do Livewire.
 */
final class LivewireStaticAssets
{
    /** @var list<string> */
    private const FILES = [
        'livewire.js',
        'livewire.min.js',
        'manifest.json',
    ];

    public static function sourceDirectory(?string $appPath = null): string
    {
        return self::root($appPath).DIRECTORY_SEPARATOR.'vendor'
            .DIRECTORY_SEPARATOR.'livewire'
            .DIRECTORY_SEPARATOR.'livewire'
            .DIRECTORY_SEPARATOR.'dist';
    }

    public static function publicDirectory(?string $appPath = null): string
    {
        return self::root($appPath).DIRECTORY_SEPARATOR.'public'
            .DIRECTORY_SEPARATOR.'livewire';
    }

    public static function isPresent(?string $appPath = null): bool
    {
        $public = self::publicDirectory($appPath);
        $source = self::sourceDirectory($appPath);

        foreach (self::FILES as $file) {
            $from = $source.DIRECTORY_SEPARATOR.$file;
            $to = $public.DIRECTORY_SEPARATOR.$file;

            if (! is_file($from) || ! is_file($to)) {
                return false;
            }

            if (filesize($from) !== filesize($to) || md5_file($from) !== md5_file($to)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array{ok: bool, skipped: bool, message: string}
     */
    public static function ensure(?string $appPath = null, bool $force = false): array
    {
        try {
            if (! $force && self::isPresent($appPath)) {
                return [
                    'ok' => true,
                    'skipped' => true,
                    'message' => 'JS estático do Livewire já publicado.',
                ];
            }

            $source = self::sourceDirectory($appPath);
            $public = self::publicDirectory($appPath);

            if (! is_dir($source)) {
                return [
                    'ok' => false,
                    'skipped' => false,
                    'message' => 'Pasta vendor/livewire/livewire/dist ausente.',
                ];
            }

            if (! is_dir($public) && ! @mkdir($public, 0775, true) && ! is_dir($public)) {
                return [
                    'ok' => false,
                    'skipped' => false,
                    'message' => 'Não foi possível criar public/livewire.',
                ];
            }

            foreach (self::FILES as $file) {
                $from = $source.DIRECTORY_SEPARATOR.$file;
                $to = $public.DIRECTORY_SEPARATOR.$file;

                if (! is_file($from)) {
                    return [
                        'ok' => false,
                        'skipped' => false,
                        'message' => 'Arquivo Livewire ausente: '.$file,
                    ];
                }

                if (! @copy($from, $to)) {
                    return [
                        'ok' => false,
                        'skipped' => false,
                        'message' => 'Falha ao copiar '.$file.' para public/livewire.',
                    ];
                }
            }

            if (! self::isPresent($appPath)) {
                return [
                    'ok' => false,
                    'skipped' => false,
                    'message' => 'Cópia do JS Livewire terminou divergente do vendor.',
                ];
            }

            return [
                'ok' => true,
                'skipped' => false,
                'message' => 'JS estático do Livewire publicado em public/livewire.',
            ];
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'skipped' => false,
                'message' => $e->getMessage(),
            ];
        }
    }

    private static function root(?string $appPath): string
    {
        return $appPath !== null && $appPath !== ''
            ? rtrim($appPath, '\\/')
            : base_path();
    }
}

<?php

namespace App\Support\Erp;

use Illuminate\Support\Facades\Storage;

/**
 * Miniatura em disco (96–128px) com cache; original permanece intacto.
 * Abertura do F3 só reutiliza thumb já existente (sem GD no request).
 */
final class ProductPhotoThumb
{
    public const SIZE = 128;

    /**
     * URL para tiles (Acesso Rápido): usa thumb em cache se pronta; senão original.
     * Não gera miniatura no request (evita travar F3 em PC fraco).
     */
    public static function urlForPath(?string $path, int $maxEdge = self::SIZE): ?string
    {
        if (blank($path)) {
            return null;
        }

        $path = ltrim(str_replace('\\', '/', (string) $path), '/');
        $thumb = self::existingThumbRel($path, $maxEdge);

        if ($thumb !== null) {
            return ProductPhotoUrl::forPath($thumb, cacheBust: true);
        }

        return ProductPhotoUrl::forPath($path, cacheBust: true);
    }

    /**
     * Gera/atualiza thumb (chamar ao salvar/alterar foto — não no F3).
     */
    public static function ensure(string $path, int $maxEdge = self::SIZE): ?string
    {
        if (! function_exists('imagecreatetruecolor')) {
            return null;
        }

        $path = ltrim(str_replace('\\', '/', $path), '/');

        if ($path === '' || str_contains($path, '..')) {
            return null;
        }

        $maxEdge = max(64, min(256, $maxEdge));
        $disk = Storage::disk('public');

        if (! $disk->exists($path)) {
            return null;
        }

        $thumbRel = self::thumbRelativePath($path, $maxEdge);

        if ($disk->exists($thumbRel)) {
            try {
                if ($disk->lastModified($thumbRel) >= $disk->lastModified($path)) {
                    return $thumbRel;
                }
            } catch (\Throwable) {
                // regenera abaixo
            }
        }

        $absolute = $disk->path($path);
        $info = @getimagesize($absolute);

        if (! is_array($info) || ($info[0] ?? 0) < 1 || ($info[1] ?? 0) < 1) {
            return null;
        }

        $src = match ($info[2] ?? 0) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($absolute),
            IMAGETYPE_PNG => @imagecreatefrompng($absolute),
            IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($absolute) : false,
            IMAGETYPE_GIF => @imagecreatefromgif($absolute),
            default => false,
        };

        if ($src === false) {
            return null;
        }

        $srcW = imagesx($src);
        $srcH = imagesy($src);
        $scale = min(1.0, $maxEdge / max($srcW, $srcH));
        $dstW = max(1, (int) round($srcW * $scale));
        $dstH = max(1, (int) round($srcH * $scale));

        $dst = imagecreatetruecolor($dstW, $dstH);
        if ($dst === false) {
            imagedestroy($src);

            return null;
        }

        $white = imagecolorallocate($dst, 255, 255, 255);
        imagefilledrectangle($dst, 0, 0, $dstW, $dstH, $white);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $dstW, $dstH, $srcW, $srcH);

        ob_start();
        imagejpeg($dst, null, 82);
        $binary = ob_get_clean();

        imagedestroy($src);
        imagedestroy($dst);

        if (! is_string($binary) || $binary === '') {
            return null;
        }

        $disk->put($thumbRel, $binary);

        return $thumbRel;
    }

    /** Remove thumbs cacheadas do path (troca/remoção de foto). */
    public static function invalidateForPath(?string $path): void
    {
        if (blank($path)) {
            return;
        }

        $path = ltrim(str_replace('\\', '/', (string) $path), '/');

        if ($path === '' || str_contains($path, '..')) {
            return;
        }

        $disk = Storage::disk('public');

        foreach ([96, 128, 256] as $size) {
            $rel = self::thumbRelativePath($path, $size);

            if ($disk->exists($rel)) {
                $disk->delete($rel);
            }
        }
    }

    public static function thumbRelativePath(string $path, int $maxEdge = self::SIZE): string
    {
        $maxEdge = max(64, min(256, $maxEdge));

        return 'product-thumbs/'.$maxEdge.'/'.sha1($path).'.jpg';
    }

    /** Thumb pronta e não mais antiga que o original; null = gerar depois / usar original. */
    public static function existingThumbRel(string $path, int $maxEdge = self::SIZE): ?string
    {
        $path = ltrim(str_replace('\\', '/', $path), '/');

        if ($path === '' || str_contains($path, '..')) {
            return null;
        }

        $disk = Storage::disk('public');
        $thumbRel = self::thumbRelativePath($path, $maxEdge);

        if (! $disk->exists($thumbRel)) {
            return null;
        }

        if (! $disk->exists($path)) {
            return $thumbRel;
        }

        try {
            if ($disk->lastModified($thumbRel) < $disk->lastModified($path)) {
                return null;
            }
        } catch (\Throwable) {
            return $thumbRel;
        }

        return $thumbRel;
    }
}

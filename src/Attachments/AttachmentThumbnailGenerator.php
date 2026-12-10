<?php

declare(strict_types=1);

namespace Tabula\Attachments;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tabula\Enums\AttachmentPreviewKind;
use Tabula\Support\ContainerConfig;
use Throwable;

/**
 * Generates compact private raster thumbnails using GD when available (zero hard dependency).
 */
final class AttachmentThumbnailGenerator
{
    public function isEligibleMime(string $mime): bool
    {
        return AttachmentPreviewKind::isSafeInlineImageMime($mime);
    }

    /**
     * Attempt to generate and store a scaled raster thumbnail alongside an uploaded image.
     *
     * @return array{disk: string, path: string}|null
     */
    public function generateAndStore(
        UploadedFile $file,
        string $detectedMime,
        string $disk,
        string $directory,
        string $ulid,
        string $visibility = 'private',
    ): ?array {
        if (! ContainerConfig::bool('tabula.attachments.thumbnails.enabled', true)) {
            return null;
        }

        if (! $this->isEligibleMime($detectedMime)) {
            return null;
        }

        if (! extension_loaded('gd') || ! function_exists('imagecreatefromstring') || ! function_exists('imagecreatetruecolor')) {
            return null;
        }

        $realPath = $file->getRealPath() ?: $file->getPathname();

        if (! is_string($realPath) || $realPath === '' || ! is_file($realPath)) {
            return null;
        }

        $sizeBytes = filesize($realPath);
        $maxSourceBytes = ContainerConfig::int('tabula.attachments.thumbnails.max_source_bytes', 10485760, 1024);

        if ($sizeBytes === false || $sizeBytes <= 0 || $sizeBytes > $maxSourceBytes) {
            return null;
        }

        $targetW = max(16, ContainerConfig::int('tabula.attachments.thumbnails.width', 128, 16));
        $targetH = max(16, ContainerConfig::int('tabula.attachments.thumbnails.height', 128, 16));

        try {
            $raw = file_get_contents($realPath);

            if (! is_string($raw) || $raw === '') {
                return null;
            }

            $src = @imagecreatefromstring($raw);

            if ($src === false) {
                return null;
            }

            $srcW = imagesx($src);
            $srcH = imagesy($src);

            if ($srcW <= 0 || $srcH <= 0) {
                imagedestroy($src);

                return null;
            }

            $ratio = min($targetW / $srcW, $targetH / $srcH, 1.0);
            $newW = max(1, (int) round($srcW * $ratio));
            $newH = max(1, (int) round($srcH * $ratio));

            $dst = imagecreatetruecolor($newW, $newH);

            if ($dst === false) {
                imagedestroy($src);

                return null;
            }

            imagealphablending($dst, false);
            imagesavealpha($dst, true);
            $transparent = imagecolorallocatealpha($dst, 0, 0, 0, 127);

            if ($transparent !== false) {
                imagefill($dst, 0, 0, $transparent);
            }

            imagecopyresampled($dst, $src, 0, 0, 0, 0, $newW, $newH, $srcW, $srcH);

            ob_start();
            $encodedExt = 'png';
            $encoded = false;

            if (function_exists('imagewebp')) {
                $encoded = imagewebp($dst, null, 82);
                $encodedExt = 'webp';
            } elseif (function_exists('imagepng')) {
                $encoded = imagepng($dst, null, 6);
                $encodedExt = 'png';
            } elseif (function_exists('imagejpeg')) {
                $encoded = imagejpeg($dst, null, 82);
                $encodedExt = 'jpg';
            }

            $bytes = ob_get_clean();
            imagedestroy($dst);
            imagedestroy($src);

            if (! $encoded || ! is_string($bytes) || $bytes === '') {
                return null;
            }

            $thumbDir = trim($directory, '/').'/.thumbs';
            $thumbPath = ($thumbDir !== '/.thumbs' ? $thumbDir.'/' : '.thumbs/')."{$ulid}_thumb.{$encodedExt}";

            $stored = Storage::disk($disk)->put($thumbPath, $bytes, ['visibility' => $visibility]);

            if (! $stored) {
                return null;
            }

            return [
                'disk' => $disk,
                'path' => $thumbPath,
            ];
        } catch (Throwable) {
            return null;
        }
    }
}

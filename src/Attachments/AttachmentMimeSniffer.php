<?php

declare(strict_types=1);

namespace Tabula\Attachments;

use finfo;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\UploadedFile;
use InvalidArgumentException;
use Tabula\Support\ContainerConfig;
use ZipArchive;

/**
 * Fail-closed server-side magic-byte MIME sniffer with OOXML disambiguation, ZIP-bomb, pixel-bomb, active-content, and path-traversal guards.
 */
final class AttachmentMimeSniffer
{
    /** @var list<string> */
    public const array NEVER_INLINE_MIMES = [
        'image/svg+xml',
        'text/html',
        'application/xhtml+xml',
        'application/xml',
        'text/xml',
        'text/javascript',
        'application/javascript',
        'application/x-javascript',
        'application/x-httpd-php',
        'text/x-php',
    ];

    /** @var list<string> */
    public const array SAFE_IMAGE_MIMES = [
        'image/jpeg',
        'image/png',
        'image/gif',
        'image/webp',
        'image/avif',
    ];

    /** @var list<string> */
    public const array SAFE_TEXT_MIMES = [
        'text/plain',
        'text/csv',
    ];

    /** @var array<string, string> */
    private const array CANONICAL_EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        'image/avif' => 'avif',
        'image/svg+xml' => 'svg',
        'application/pdf' => 'pdf',
        'text/plain' => 'txt',
        'text/csv' => 'csv',
        'application/json' => 'json',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
        'application/msword' => 'doc',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.ms-powerpoint' => 'ppt',
        'application/zip' => 'zip',
        'video/mp4' => 'mp4',
        'video/webm' => 'webm',
        'audio/mpeg' => 'mp3',
        'audio/wav' => 'wav',
        'text/html' => 'html',
        'application/xhtml+xml' => 'xhtml',
        'application/xml' => 'xml',
        'text/xml' => 'xml',
        'text/javascript' => 'js',
        'application/javascript' => 'js',
    ];

    /** @var array<string, string> */
    private const array MIME_ALIASES = [
        'image/pjpeg' => 'image/jpeg',
        'image/x-png' => 'image/png',
        'application/x-pdf' => 'application/pdf',
        'application/csv' => 'text/csv',
        'text/x-csv' => 'text/csv',
        'application/x-csv' => 'text/csv',
        'application/x-zip-compressed' => 'application/zip',
        'application/x-zip' => 'application/zip',
    ];

    /**
     * Inspect and validate an uploaded file, returning normalized metadata or throwing an HTTP 422 response exception.
     *
     * @param  list<string>  $allowedMimes
     * @return array{
     *     sanitized_name: string,
     *     mime: string,
     *     extension: string|null,
     *     size_bytes: int,
     *     width: int|null,
     *     height: int|null,
     *     is_active_content: bool,
     *     has_svg_active_content: bool,
     * }
     */
    public function inspect(
        UploadedFile $file,
        array $allowedMimes = [],
        ?int $maxFileSizeKb = null,
        ?int $maxImagePixels = null,
        ?int $maxZipEntries = null,
        ?int $maxZipUncompressedBytes = null,
        string $errorField = 'file',
    ): array {
        $result = $this->tryInspect(
            file: $file,
            allowedMimes: $allowedMimes,
            maxFileSizeKb: $maxFileSizeKb,
            maxImagePixels: $maxImagePixels,
            maxZipEntries: $maxZipEntries,
            maxZipUncompressedBytes: $maxZipUncompressedBytes,
            errorField: $errorField,
        );

        if (! $result['valid']) {
            throw new HttpResponseException(response()->json([
                'message' => $result['message'],
                'code' => $result['code'],
                'errors' => $result['errors'],
            ], 422));
        }

        unset($result['valid']);

        /** @var array{sanitized_name: string, mime: string, extension: string|null, size_bytes: int, width: int|null, height: int|null, is_active_content: bool, has_svg_active_content: bool} $result */
        return $result;
    }

    /**
     * Inspect and validate an uploaded file without throwing, returning a structured result.
     *
     * @param  list<string>  $allowedMimes
     * @return array{
     *     valid: true,
     *     sanitized_name: string,
     *     mime: string,
     *     extension: string|null,
     *     size_bytes: int,
     *     width: int|null,
     *     height: int|null,
     *     is_active_content: bool,
     *     has_svg_active_content: bool,
     * }|array{
     *     valid: false,
     *     code: string,
     *     message: string,
     *     errors: array<string, list<string>>,
     * }
     */
    public function tryInspect(
        UploadedFile $file,
        array $allowedMimes = [],
        ?int $maxFileSizeKb = null,
        ?int $maxImagePixels = null,
        ?int $maxZipEntries = null,
        ?int $maxZipUncompressedBytes = null,
        string $errorField = 'file',
    ): array {
        if (! class_exists(finfo::class) || ! extension_loaded('fileinfo')) {
            return $this->fail(
                code: 'attachment_mime_rejected',
                message: 'Server fileinfo extension is required to inspect attachments.',
                field: $errorField,
            );
        }

        $realPath = $file->getRealPath() ?: $file->getPathname();

        if (! is_string($realPath) || $realPath === '' || ! is_file($realPath) || ! is_readable($realPath)) {
            return $this->fail(
                code: 'attachment_mime_rejected',
                message: trans('tabula::tabula.attachments.errors.no_files'),
                field: $errorField,
            );
        }

        $sizeBytes = filesize($realPath);

        if ($sizeBytes === false || $sizeBytes < 0) {
            return $this->fail(
                code: 'attachment_mime_rejected',
                message: trans('tabula::tabula.attachments.errors.no_files'),
                field: $errorField,
            );
        }

        $effectiveMaxKb = $maxFileSizeKb ?? ContainerConfig::int('tabula.attachments.max_file_size_kb', 10240, 1);
        $hardMaxKb = ContainerConfig::int('tabula.attachments.hard_max_file_size_kb', 51200, 1);
        $effectiveMaxKb = max(1, min($effectiveMaxKb, $hardMaxKb));

        if ($sizeBytes > $effectiveMaxKb * 1024) {
            return $this->fail(
                code: 'attachment_size_exceeded',
                message: trans('tabula::tabula.attachments.errors.size_exceeded', ['max' => $effectiveMaxKb]),
                field: $errorField,
            );
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $rawDetected = $finfo->file($realPath);
        $detectedMime = $this->normalizeMime(is_string($rawDetected) ? $rawDetected : '');

        if ($detectedMime === '') {
            return $this->fail(
                code: 'attachment_mime_rejected',
                message: trans('tabula::tabula.attachments.errors.mime_rejected', ['mime' => 'unknown']),
                field: $errorField,
            );
        }

        $configuredAllowed = array_values(array_filter(
            array_map('strval', ContainerConfig::array('tabula.attachments.allowed_mimes', self::defaultAllowedMimes())),
            static fn (string $mime): bool => trim($mime) !== '',
        ));
        $resolvedAllowed = $allowedMimes !== []
            ? $allowedMimes
            : ($configuredAllowed !== [] ? $configuredAllowed : self::defaultAllowedMimes());

        $resolvedMaxPixels = $maxImagePixels ?? ContainerConfig::int('tabula.attachments.max_image_pixels', 25000000, 1);
        $resolvedMaxEntries = $maxZipEntries ?? ContainerConfig::int('tabula.attachments.max_zip_entries', 1000, 1);
        $resolvedMaxZipBytes = $maxZipUncompressedBytes ?? ContainerConfig::int('tabula.attachments.max_zip_uncompressed_bytes', 52428800, 1024);

        // Inspect ZIP/OOXML containers via central directory without extracting.
        if ($this->isZipContainerMime($detectedMime)) {
            $zipInspection = $this->inspectZipArchive($realPath, $sizeBytes, $resolvedMaxEntries, $resolvedMaxZipBytes);

            if (! $zipInspection['valid']) {
                return $this->fail(
                    code: 'attachment_invalid_archive',
                    message: trans('tabula::tabula.attachments.errors.invalid_archive'),
                    field: $errorField,
                );
            }

            $detectedMime = $zipInspection['mime'];
        }

        $head = $this->readHead($realPath, 65536);
        $hasSvgActiveContent = false;

        if ($this->shouldInspectTextualHeader($detectedMime)) {
            $detectedMime = $this->refineTextualMime(
                detectedMime: $detectedMime,
                head: $head,
                clientOriginalName: $file->getClientOriginalName(),
                allowedMimes: $resolvedAllowed,
            );
        }

        if ($detectedMime === 'image/svg+xml') {
            $svgSample = $sizeBytes <= 524288 ? (file_get_contents($realPath) ?: $head) : $head;
            $hasSvgActiveContent = $this->containsActiveSvgContent($svgSample);
        }

        if (! $this->matchesAllowedMime($detectedMime, $resolvedAllowed)) {
            return $this->fail(
                code: 'attachment_mime_rejected',
                message: trans('tabula::tabula.attachments.errors.mime_rejected', ['mime' => $detectedMime]),
                field: $errorField,
            );
        }

        $width = null;
        $height = null;

        if (in_array($detectedMime, self::SAFE_IMAGE_MIMES, true)) {
            $imageInfo = @getimagesize($realPath);

            if ($imageInfo === false) {
                if ($detectedMime !== 'image/avif') {
                    return $this->fail(
                        code: 'attachment_mime_rejected',
                        message: trans('tabula::tabula.attachments.errors.mime_rejected', ['mime' => $detectedMime]),
                        field: $errorField,
                    );
                }
            } else {
                $width = (int) $imageInfo[0];
                $height = (int) $imageInfo[1];

                if ($width <= 0 || $height <= 0) {
                    return $this->fail(
                        code: 'attachment_mime_rejected',
                        message: trans('tabula::tabula.attachments.errors.mime_rejected', ['mime' => $detectedMime]),
                        field: $errorField,
                    );
                }

                if ($width * $height > $resolvedMaxPixels) {
                    return $this->fail(
                        code: 'attachment_pixel_limit_exceeded',
                        message: trans('tabula::tabula.attachments.errors.pixel_limit_exceeded'),
                        field: $errorField,
                    );
                }
            }
        }

        $canonicalExt = $this->canonicalExtensionForMime($detectedMime);
        $sanitizedName = $this->sanitizeFilename($file->getClientOriginalName(), $canonicalExt);

        return [
            'valid' => true,
            'sanitized_name' => $sanitizedName,
            'mime' => $detectedMime,
            'extension' => $canonicalExt,
            'size_bytes' => $sizeBytes,
            'width' => $width,
            'height' => $height,
            'is_active_content' => $this->isActiveContentMime($detectedMime),
            'has_svg_active_content' => $hasSvgActiveContent,
        ];
    }

    public function isActiveContentMime(string $mime): bool
    {
        return in_array($this->normalizeMime($mime), self::NEVER_INLINE_MIMES, true);
    }

    public function containsActiveSvgContent(string $contents): bool
    {
        if ($contents === '') {
            return false;
        }

        return preg_match('/<script\b/i', $contents) === 1
            || preg_match('/\bon[a-z]+\s*=/i', $contents) === 1
            || preg_match('/<foreignObject\b/i', $contents) === 1
            || preg_match('/javascript\s*:/i', $contents) === 1
            || preg_match('/data\s*:\s*text\/html/i', $contents) === 1;
    }

    /**
     * @param  list<string>  $allowedMimes
     */
    public function matchesAllowedMime(string $detectedMime, array $allowedMimes): bool
    {
        $normalized = $this->normalizeMime($detectedMime);

        if ($normalized === '') {
            return false;
        }

        $expanded = $this->expandAllowedMimes($allowedMimes);

        return in_array($normalized, $expanded, true);
    }

    /**
     * Expand safe wildcard entries like image/* (excluding active SVG!) and text/* (excluding HTML/JS/XML!).
     *
     * @param  list<string>  $allowedMimes
     * @return list<string>
     */
    public function expandAllowedMimes(array $allowedMimes): array
    {
        $expanded = [];

        foreach ($allowedMimes as $entry) {
            $norm = $this->normalizeMime((string) $entry);

            if ($norm === '' || $norm === '*/*') {
                continue;
            }

            if ($norm === 'image/*') {
                foreach (self::SAFE_IMAGE_MIMES as $imgMime) {
                    $expanded[] = $imgMime;
                }

                continue;
            }

            if ($norm === 'text/*') {
                foreach (self::SAFE_TEXT_MIMES as $txtMime) {
                    $expanded[] = $txtMime;
                }

                continue;
            }

            $expanded[] = $norm;
        }

        return array_values(array_unique($expanded));
    }

    public function canonicalExtensionForMime(string $mime): ?string
    {
        return self::CANONICAL_EXTENSIONS[$this->normalizeMime($mime)] ?? null;
    }

    public function sanitizeFilename(string $rawName, ?string $canonicalExtension = null): string
    {
        $clean = str_replace(["\0", "\r", "\n"], '', $rawName);
        $clean = preg_replace('/[\x00-\x1F\x7F]/u', '', $clean) ?? $clean;
        $clean = str_replace('\\', '/', $clean);
        $base = basename($clean);
        $base = str_replace(['..', '/', '\\'], '', $base);
        $base = ltrim(trim($base), '.');

        if ($base === '') {
            return $canonicalExtension !== null ? "attachment.{$canonicalExtension}" : 'attachment';
        }

        if (mb_strlen($base, 'UTF-8') > 180) {
            $ext = pathinfo($base, PATHINFO_EXTENSION);
            $stem = pathinfo($base, PATHINFO_FILENAME);

            if (is_string($ext) && $ext !== '' && mb_strlen($ext, 'UTF-8') <= 16) {
                $maxStem = max(1, 180 - 1 - mb_strlen($ext, 'UTF-8'));
                $base = mb_substr($stem, 0, $maxStem, 'UTF-8').'.'.$ext;
            } else {
                $base = mb_substr($base, 0, 180, 'UTF-8');
            }
        }

        return $base !== '' ? $base : ($canonicalExtension !== null ? "attachment.{$canonicalExtension}" : 'attachment');
    }

    public function assertSafeRelativePath(string $path): string
    {
        if (
            $path === ''
            || str_contains($path, "\0")
            || str_contains($path, '\\')
            || str_contains($path, '://')
            || str_starts_with($path, '/')
            || preg_match('#(^|/)\.\.(/|$)#', $path) === 1
        ) {
            throw new InvalidArgumentException('Unsafe attachment storage path rejected.');
        }

        return $path;
    }

    /**
     * @return list<string>
     */
    public static function defaultAllowedMimes(): array
    {
        return [
            'image/jpeg',
            'image/png',
            'image/gif',
            'image/webp',
            'image/avif',
            'application/pdf',
            'text/plain',
            'text/csv',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'application/msword',
            'application/vnd.ms-excel',
            'application/vnd.ms-powerpoint',
            'application/zip',
        ];
    }

    private function normalizeMime(string $mime): string
    {
        $base = strtolower(trim(explode(';', $mime, 2)[0]));

        return self::MIME_ALIASES[$base] ?? $base;
    }

    private function isZipContainerMime(string $mime): bool
    {
        return $mime === 'application/zip'
            || str_starts_with($mime, 'application/vnd.openxmlformats-officedocument.');
    }

    /**
     * @return array{valid: true, mime: string}|array{valid: false}
     */
    private function inspectZipArchive(string $realPath, int $compressedFileSize, int $maxEntries, int $maxUncompressedBytes): array
    {
        if (! class_exists(ZipArchive::class)) {
            return ['valid' => false];
        }

        $zip = new ZipArchive;
        $flags = defined('ZipArchive::RDONLY') ? ZipArchive::RDONLY : 0;

        if ($zip->open($realPath, $flags) !== true) {
            return ['valid' => false];
        }

        try {
            $numFiles = $zip->numFiles;

            if ($numFiles < 0 || $numFiles > $maxEntries) {
                return ['valid' => false];
            }

            $totalUncompressed = 0;
            $hasContentTypes = false;
            $hasWordDocument = false;
            $hasWorkbook = false;
            $hasPresentation = false;

            for ($i = 0; $i < $numFiles; $i++) {
                $stat = $zip->statIndex($i);

                if (! is_array($stat)) {
                    return ['valid' => false];
                }

                $entryName = (string) ($stat['name'] ?? '');

                if (
                    $entryName === ''
                    || str_contains($entryName, "\0")
                    || str_contains($entryName, '\\')
                    || str_starts_with($entryName, '/')
                    || preg_match('#(^|/)\.\.(/|$)#', $entryName) === 1
                ) {
                    return ['valid' => false];
                }

                $entrySize = max(0, (int) ($stat['size'] ?? 0));
                $totalUncompressed += $entrySize;

                if ($totalUncompressed > $maxUncompressedBytes) {
                    return ['valid' => false];
                }

                $normalizedEntry = ltrim($entryName, './');

                if ($normalizedEntry === '[Content_Types].xml') {
                    $hasContentTypes = true;
                } elseif ($normalizedEntry === 'word/document.xml') {
                    $hasWordDocument = true;
                } elseif ($normalizedEntry === 'xl/workbook.xml') {
                    $hasWorkbook = true;
                } elseif ($normalizedEntry === 'ppt/presentation.xml') {
                    $hasPresentation = true;
                }
            }

            if ($totalUncompressed > 0 && $compressedFileSize > 0 && ($totalUncompressed / $compressedFileSize) > 100.0) {
                return ['valid' => false];
            }

            if ($hasContentTypes) {
                if ($hasWordDocument) {
                    return ['valid' => true, 'mime' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'];
                }

                if ($hasWorkbook) {
                    return ['valid' => true, 'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'];
                }

                if ($hasPresentation) {
                    return ['valid' => true, 'mime' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation'];
                }
            }

            return ['valid' => true, 'mime' => 'application/zip'];
        } finally {
            $zip->close();
        }
    }

    private function shouldInspectTextualHeader(string $mime): bool
    {
        return str_starts_with($mime, 'text/')
            || str_contains($mime, 'xml')
            || $mime === 'image/svg+xml'
            || $mime === 'application/json';
    }

    /**
     * @param  list<string>  $allowedMimes
     */
    private function refineTextualMime(
        string $detectedMime,
        string $head,
        string $clientOriginalName,
        array $allowedMimes,
    ): string {
        $trimmed = ltrim($head);

        if (str_starts_with($trimmed, '<?php') || str_starts_with($trimmed, '<?=')) {
            return 'text/x-php';
        }

        if (preg_match('/<svg\b/i', $head) === 1) {
            return 'image/svg+xml';
        }

        if (preg_match('/<!doctype\s+html|<html\b|<script\b/i', $head) === 1) {
            return 'text/html';
        }

        if ($detectedMime === 'text/plain' && ! str_contains($head, "\0")) {
            $clientExt = strtolower((string) pathinfo($clientOriginalName, PATHINFO_EXTENSION));

            if ($clientExt === 'csv' && $this->matchesAllowedMime('text/csv', $allowedMimes)) {
                return 'text/csv';
            }
        }

        return $detectedMime;
    }

    private function readHead(string $path, int $length): string
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            return '';
        }

        try {
            $bytes = fread($handle, $length);

            return is_string($bytes) ? $bytes : '';
        } finally {
            fclose($handle);
        }
    }

    /**
     * @return array{valid: false, code: string, message: string, errors: array<string, list<string>>}
     */
    private function fail(string $code, string $message, string $field): array
    {
        return [
            'valid' => false,
            'code' => $code,
            'message' => $message,
            'errors' => [
                $field => [$message],
            ],
        ];
    }
}

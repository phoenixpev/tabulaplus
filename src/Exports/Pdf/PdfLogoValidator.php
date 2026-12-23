<?php

declare(strict_types=1);

namespace Tabula\Exports\Pdf;

use Illuminate\Container\Container;
use InvalidArgumentException;

/**
 * Validates optional PDF brand logos against LFI, SSRF, SVG/XSS, symlink escape, and decompression bombs.
 */
final class PdfLogoValidator
{
    public const MAX_DIMENSION = 4096;

    public const MAX_PIXELS = 4_000_000;

    private const PNG_SIGNATURE = "\x89PNG\r\n\x1a\n";

    private const JPEG_SIGNATURE = "\xFF\xD8\xFF";

    /**
     * @param  list<string>|null  $allowedDirectories
     * @return array{
     *     mime: 'image/png'|'image/jpeg',
     *     bytes: string,
     *     width: int,
     *     height: int,
     *     data_uri: string,
     * }|null
     */
    public static function validate(
        ?string $logoSource,
        ?array $allowedDirectories = null,
        int $maxBytes = PdfBrandConfig::DEFAULT_MAX_LOGO_BYTES,
    ): ?array {
        if ($logoSource === null) {
            return null;
        }

        $trimmed = trim($logoSource);
        if ($trimmed === '') {
            return null;
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1) {
            throw new InvalidArgumentException('PDF logo path or data URI contains disallowed control characters.');
        }

        if ($maxBytes < 1) {
            throw new InvalidArgumentException('PDF logo max byte limit must be at least 1.');
        }

        if (stripos($trimmed, 'data:') === 0) {
            return self::validateDataUri($trimmed, $maxBytes);
        }

        return self::validateLocalFile($trimmed, $allowedDirectories, $maxBytes);
    }

    /**
     * @return array{
     *     mime: 'image/png'|'image/jpeg',
     *     bytes: string,
     *     width: int,
     *     height: int,
     *     data_uri: string,
     * }
     */
    private static function validateDataUri(string $dataUri, int $maxBytes): array
    {
        if (preg_match('/^data:image\/(png|jpeg);base64,([A-Za-z0-9+\/=]+)$/i', $dataUri, $matches) !== 1) {
            throw new InvalidArgumentException(
                'PDF logo data URI must be base64-encoded image/png or image/jpeg.',
            );
        }

        $claimedMime = strtolower($matches[1]) === 'png' ? 'image/png' : 'image/jpeg';
        $encoded = $matches[2];
        $maxEncodedLen = (int) (ceil($maxBytes / 3) * 4) + 4;

        if (strlen($encoded) > $maxEncodedLen) {
            throw new InvalidArgumentException(
                sprintf('PDF logo exceeds the maximum allowed size of %d bytes.', $maxBytes),
            );
        }

        $bytes = base64_decode($encoded, true);
        if ($bytes === false || $bytes === '') {
            throw new InvalidArgumentException('PDF logo data URI contains invalid base64 content.');
        }

        if (strlen($bytes) > $maxBytes) {
            throw new InvalidArgumentException(
                sprintf('PDF logo exceeds the maximum allowed size of %d bytes.', $maxBytes),
            );
        }

        return self::validateImageBytes($bytes, $claimedMime);
    }

    /**
     * @param  list<string>|null  $allowedDirectories
     * @return array{
     *     mime: 'image/png'|'image/jpeg',
     *     bytes: string,
     *     width: int,
     *     height: int,
     *     data_uri: string,
     * }
     */
    private static function validateLocalFile(string $path, ?array $allowedDirectories, int $maxBytes): array
    {
        if (str_contains($path, '://')) {
            throw new InvalidArgumentException('PDF logo must be a local file path or PNG/JPEG data URI; remote URLs and stream wrappers are forbidden.');
        }

        // Reject URI schemes (e.g. phar:, file:, php:, data:, http:) while preserving Windows drive letters (C:\ or C:/).
        $isWindowsDrive = preg_match('/^[a-zA-Z]:[\\\\\/]/', $path) === 1;
        if (! $isWindowsDrive && preg_match('/^[a-zA-Z][a-zA-Z0-9+.-]*:/', $path) === 1) {
            throw new InvalidArgumentException('PDF logo scheme is not allowed.');
        }

        $segments = preg_split('/[\\\\\/]+/', $path);
        if (is_array($segments) && in_array('..', $segments, true)) {
            throw new InvalidArgumentException('PDF logo path must not contain directory traversal segments.');
        }

        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (in_array($extension, ['svg', 'svgz', 'php', 'phtml', 'html', 'htm', 'xml'], true)) {
            throw new InvalidArgumentException(
                sprintf('PDF logo extension [.%s] is not allowed. Only PNG and JPEG images are supported.', $extension),
            );
        }

        $realPath = realpath($path);
        if ($realPath === false || ! is_file($realPath)) {
            throw new InvalidArgumentException('PDF logo file does not exist or is not readable.');
        }

        $realExtension = strtolower(pathinfo($realPath, PATHINFO_EXTENSION));
        if (in_array($realExtension, ['svg', 'svgz', 'php', 'phtml', 'html', 'htm', 'xml'], true)) {
            throw new InvalidArgumentException(
                sprintf('PDF logo resolved extension [.%s] is not allowed. Only PNG and JPEG images are supported.', $realExtension),
            );
        }

        $roots = self::resolveAllowedRoots($allowedDirectories);
        if ($roots === [] || ! self::isWithinAllowedRoots($realPath, $roots)) {
            throw new InvalidArgumentException('PDF logo path is outside the allowed logo directories.');
        }

        $fileSize = @filesize($realPath);
        if ($fileSize === false || $fileSize < 1) {
            throw new InvalidArgumentException('PDF logo file is empty or unreadable.');
        }

        if ($fileSize > $maxBytes) {
            throw new InvalidArgumentException(
                sprintf('PDF logo exceeds the maximum allowed size of %d bytes.', $maxBytes),
            );
        }

        $bytes = @file_get_contents($realPath, false, null, 0, $maxBytes + 1);
        if (! is_string($bytes) || $bytes === '') {
            throw new InvalidArgumentException('Unable to read PDF logo file.');
        }

        if (strlen($bytes) > $maxBytes) {
            throw new InvalidArgumentException(
                sprintf('PDF logo exceeds the maximum allowed size of %d bytes.', $maxBytes),
            );
        }

        return self::validateImageBytes($bytes);
    }

    /**
     * @return array{
     *     mime: 'image/png'|'image/jpeg',
     *     bytes: string,
     *     width: int,
     *     height: int,
     *     data_uri: string,
     * }
     */
    private static function validateImageBytes(string $bytes, ?string $expectedMime = null): array
    {
        if (str_starts_with($bytes, self::PNG_SIGNATURE)) {
            $detectedMime = 'image/png';
            $expectedType = IMAGETYPE_PNG;
        } elseif (str_starts_with($bytes, self::JPEG_SIGNATURE)) {
            $detectedMime = 'image/jpeg';
            $expectedType = IMAGETYPE_JPEG;
        } else {
            throw new InvalidArgumentException('PDF logo content must be a valid PNG or JPEG binary image.');
        }

        if ($expectedMime !== null && $expectedMime !== $detectedMime) {
            throw new InvalidArgumentException('PDF logo MIME type does not match image magic bytes.');
        }

        $info = @getimagesizefromstring($bytes);
        if (! is_array($info) || ($info[2] ?? null) !== $expectedType) {
            throw new InvalidArgumentException('PDF logo image header could not be verified as PNG or JPEG.');
        }

        $width = (int) ($info[0] ?? 0);
        $height = (int) ($info[1] ?? 0);

        if ($width < 1 || $height < 1 || $width > self::MAX_DIMENSION || $height > self::MAX_DIMENSION) {
            throw new InvalidArgumentException(
                sprintf('PDF logo dimensions must be between 1 and %d pixels per side.', self::MAX_DIMENSION),
            );
        }

        if (($width * $height) > self::MAX_PIXELS) {
            throw new InvalidArgumentException(
                sprintf('PDF logo exceeds the maximum allowed pixel count (%d).', self::MAX_PIXELS),
            );
        }

        return [
            'mime' => $detectedMime,
            'bytes' => $bytes,
            'width' => $width,
            'height' => $height,
            'data_uri' => sprintf('data:%s;base64,%s', $detectedMime, base64_encode($bytes)),
        ];
    }

    /**
     * @param  list<string>|null  $allowedDirectories
     * @return list<string>
     */
    private static function resolveAllowedRoots(?array $allowedDirectories): array
    {
        $candidates = $allowedDirectories;

        if ($candidates === null) {
            $candidates = [];
            $container = Container::getInstance();

            if (function_exists('public_path') && $container->bound('path.public')) {
                $candidates[] = public_path();
            }

            if (function_exists('resource_path') && $container->bound('path.resources')) {
                $candidates[] = resource_path();
            }

            if (function_exists('storage_path') && $container->bound('path.storage')) {
                $candidates[] = storage_path('app');
            }
        }

        $roots = [];

        foreach ($candidates as $dir) {
            if (! is_string($dir) || trim($dir) === '') {
                continue;
            }

            $realRoot = realpath($dir);
            if ($realRoot !== false && is_dir($realRoot)) {
                $roots[] = rtrim($realRoot, '\\/').DIRECTORY_SEPARATOR;
            }
        }

        return array_values(array_unique($roots));
    }

    /**
     * @param  list<string>  $roots
     */
    private static function isWithinAllowedRoots(string $realPath, array $roots): bool
    {
        $caseInsensitive = DIRECTORY_SEPARATOR === '\\';
        $normalizedPath = $caseInsensitive ? strtolower($realPath) : $realPath;

        foreach ($roots as $root) {
            $normalizedRoot = $caseInsensitive ? strtolower($root) : $root;

            if (str_starts_with($normalizedPath, $normalizedRoot)) {
                return true;
            }
        }

        return false;
    }
}

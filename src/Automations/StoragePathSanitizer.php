<?php

declare(strict_types=1);

namespace Tabula\Automations;

use Tabula\Exceptions\UnsafeStoragePathException;

/**
 * Validates and renders storage drop directory + filename templates against traversal, control chars,
 * null bytes, leading slashes, and unallowlisted placeholder tokens.
 */
final class StoragePathSanitizer
{
    /** @var list<string> */
    public const ALLOWED_TOKENS = [
        'table',
        'date',
        'datetime',
        'timestamp',
        'tenant',
        'export_id',
        'schedule_id',
        'alert_id',
        'trigger_key',
        'delivery_id',
        'ext',
    ];

    /**
     * Render a safe relative storage path from a base directory, template, and token map.
     *
     * @param  array<string, string|int|null>  $tokens
     */
    public static function render(string $baseDirectory, string $template, array $tokens): string
    {
        $cleanBase = self::validateBaseDirectory($baseDirectory);
        self::assertSafeRawPath($template, 'template');

        $relative = self::substituteTokens($template, $tokens);
        self::assertSafeRelativeSegments($relative, 'rendered_path');

        $fullPath = $cleanBase === '' ? $relative : "{$cleanBase}/{$relative}";
        self::assertSafeRelativeSegments($fullPath, 'full_path');

        return $fullPath;
    }

    /**
     * Append a sanitized delivery ID suffix before the file extension to avoid overwriting existing files.
     */
    public static function withCollisionSuffix(string $path, string $deliveryId): string
    {
        self::assertSafeRawPath($path, 'path');
        self::assertSafeRelativeSegments($path, 'path');

        $safeId = self::sanitizeTokenValue('delivery_id', $deliveryId);
        $lastSlash = strrpos($path, '/');
        $directory = $lastSlash === false ? '' : substr($path, 0, $lastSlash + 1);
        $filename = $lastSlash === false ? $path : substr($path, $lastSlash + 1);

        $lastDot = strrpos($filename, '.');
        if ($lastDot !== false && $lastDot > 0) {
            $stem = substr($filename, 0, $lastDot);
            $extension = substr($filename, $lastDot);
            $suffixed = "{$directory}{$stem}_{$safeId}{$extension}";
        } else {
            $suffixed = "{$directory}{$filename}_{$safeId}";
        }

        self::assertSafeRelativeSegments($suffixed, 'collision_path');

        return $suffixed;
    }

    /**
     * Sanitize an individual token value for safe inclusion in a storage path segment.
     */
    public static function sanitizeTokenValue(string $tokenName, string|int|null $raw): string
    {
        if ($raw === null) {
            if ($tokenName === 'tenant') {
                return 'default';
            }

            throw new UnsafeStoragePathException(
                "Storage path token [{$tokenName}] cannot be null.",
                'empty_token_value',
            );
        }

        $value = (string) $raw;

        if ($tokenName === 'ext') {
            $normalizedExt = strtolower(ltrim($value, '.'));
            $sanitizedExt = (string) preg_replace('/[^a-z0-9]+/', '', $normalizedExt);
            if ($sanitizedExt === '') {
                throw new UnsafeStoragePathException(
                    'Storage path token [ext] produced an empty extension.',
                    'empty_token_value',
                );
            }

            return $sanitizedExt;
        }

        $replaced = (string) preg_replace('/[^A-Za-z0-9._-]+/', '_', $value);
        $collapsedDots = (string) preg_replace('/\.{2,}/', '_', $replaced);
        $collapsed = (string) preg_replace('/_+/', '_', $collapsedDots);
        $trimmed = trim($collapsed, '._');

        if ($trimmed === '') {
            if ($tokenName === 'tenant') {
                return 'default';
            }

            throw new UnsafeStoragePathException(
                "Storage path token [{$tokenName}] produced an empty value.",
                'empty_token_value',
            );
        }

        return $trimmed;
    }

    private static function validateBaseDirectory(string $baseDirectory): string
    {
        if ($baseDirectory === '') {
            return '';
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $baseDirectory) === 1) {
            throw new UnsafeStoragePathException(
                'Storage base directory contains disallowed control characters.',
                'control_characters',
            );
        }

        if (str_contains($baseDirectory, '\\')) {
            throw new UnsafeStoragePathException(
                'Storage base directory contains disallowed backslash characters.',
                'backslash',
            );
        }

        if (str_starts_with($baseDirectory, '/')) {
            throw new UnsafeStoragePathException(
                'Storage base directory must not start with a leading slash.',
                'leading_slash',
            );
        }

        $trimmed = rtrim($baseDirectory, '/');
        if ($trimmed === '') {
            return '';
        }

        self::assertSafeRelativeSegments($trimmed, 'base_directory');

        return $trimmed;
    }

    private static function assertSafeRawPath(string $path, string $label): void
    {
        if ($path === '' || trim($path) === '') {
            throw new UnsafeStoragePathException(
                "Storage {$label} cannot be empty.",
                'empty_path',
            );
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $path) === 1) {
            throw new UnsafeStoragePathException(
                "Storage {$label} contains disallowed control characters.",
                'control_characters',
            );
        }

        if (str_contains($path, '\\')) {
            throw new UnsafeStoragePathException(
                "Storage {$label} contains disallowed backslash characters.",
                'backslash',
            );
        }

        if (str_starts_with($path, '/')) {
            throw new UnsafeStoragePathException(
                "Storage {$label} must not start with a leading slash.",
                'leading_slash',
            );
        }

        if (str_ends_with($path, '/')) {
            throw new UnsafeStoragePathException(
                "Storage {$label} must not end with a trailing slash.",
                'trailing_slash',
            );
        }

        if (str_contains($path, '..')) {
            throw new UnsafeStoragePathException(
                "Storage {$label} must not contain directory traversal sequences.",
                'path_traversal',
            );
        }

        // Validate segment structure before substitution so literal '.' or empty segments fail early.
        self::assertSafeRelativeSegments($path, $label);
    }

    /**
     * @param  array<string, string|int|null>  $tokens
     */
    private static function substituteTokens(string $template, array $tokens): string
    {
        $unknownToken = null;

        $rendered = preg_replace_callback(
            '/\{([^{}]*)\}/',
            static function (array $matches) use ($tokens, &$unknownToken): string {
                $tokenName = $matches[1];

                if (! in_array($tokenName, self::ALLOWED_TOKENS, true)) {
                    $unknownToken = $tokenName;

                    return '';
                }

                $raw = array_key_exists($tokenName, $tokens) ? $tokens[$tokenName] : null;

                return self::sanitizeTokenValue($tokenName, $raw);
            },
            $template,
        );

        if ($rendered === null) {
            throw new UnsafeStoragePathException(
                'Storage path template could not be parsed.',
                'invalid_template',
            );
        }

        if ($unknownToken !== null) {
            throw new UnsafeStoragePathException(
                sprintf('Storage path template contains disallowed token [{%s}].', $unknownToken),
                'disallowed_token',
            );
        }

        if (str_contains($rendered, '{') || str_contains($rendered, '}')) {
            throw new UnsafeStoragePathException(
                'Storage path template contains malformed brace characters.',
                'malformed_token',
            );
        }

        return $rendered;
    }

    private static function assertSafeRelativeSegments(string $path, string $label): void
    {
        if (str_contains($path, "\0") || preg_match('/[\x00-\x1F\x7F]/', $path) === 1) {
            throw new UnsafeStoragePathException(
                "Storage {$label} contains disallowed control characters.",
                'control_characters',
            );
        }

        if (str_contains($path, '\\')) {
            throw new UnsafeStoragePathException(
                "Storage {$label} contains disallowed backslash characters.",
                'backslash',
            );
        }

        if (str_starts_with($path, '/')) {
            throw new UnsafeStoragePathException(
                "Storage {$label} must not start with a leading slash.",
                'leading_slash',
            );
        }

        if (str_contains($path, '..')) {
            throw new UnsafeStoragePathException(
                "Storage {$label} must not contain directory traversal sequences.",
                'path_traversal',
            );
        }

        $segments = explode('/', $path);
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new UnsafeStoragePathException(
                    "Storage {$label} contains an invalid path segment.",
                    'invalid_segment',
                );
            }
        }
    }
}

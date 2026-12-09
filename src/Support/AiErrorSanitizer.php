<?php

declare(strict_types=1);

namespace Tabula\Support;

use SensitiveParameter;

/**
 * Secret-scrubbing, path/stack-stripping, and structured error payload formatting for AI exceptions.
 *
 * @internal
 */
final class AiErrorSanitizer
{
    public static function scrubSecrets(string $message, #[SensitiveParameter] string $apiKey = ''): string
    {
        $trimmedKey = trim($apiKey);
        $candidates = array_values(array_unique(array_filter([
            $apiKey,
            $trimmedKey,
            $apiKey !== '' ? urlencode($apiKey) : '',
            $apiKey !== '' ? rawurlencode($apiKey) : '',
            $trimmedKey !== '' ? urlencode($trimmedKey) : '',
            $trimmedKey !== '' ? rawurlencode($trimmedKey) : '',
        ], static fn (string $candidate): bool => strlen($candidate) >= 3)));

        usort($candidates, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        $scrubbed = $message;

        foreach ($candidates as $secret) {
            $scrubbed = str_replace($secret, '[REDACTED]', $scrubbed);
        }

        $scrubbed = (string) (preg_replace('/(\b(?:x-goog-api-key|(?:api_)?key)\s*=\s*)[^\s&"\'),;]+/i', '$1[REDACTED]', $scrubbed) ?? $scrubbed);
        $scrubbed = (string) (preg_replace('/(\bx-goog-api-key\s*:\s*)[^\s&"\'),;]+/i', '$1[REDACTED]', $scrubbed) ?? $scrubbed);
        $scrubbed = (string) (preg_replace('/\bBearer\s+[A-Za-z0-9._~+\/-]+=*/i', '[REDACTED]', $scrubbed) ?? $scrubbed);
        $scrubbed = (string) (preg_replace('/\bAIza[0-9A-Za-z_-]{8,}/', '[REDACTED]', $scrubbed) ?? $scrubbed);
        $scrubbed = (string) (preg_replace('/\bsk-[A-Za-z0-9_-]{6,}/i', '[REDACTED]', $scrubbed) ?? $scrubbed);
        $scrubbed = (string) (preg_replace('/\bgh[pousr]_[A-Za-z0-9]{12,}/', '[REDACTED]', $scrubbed) ?? $scrubbed);
        $scrubbed = (string) (preg_replace('/\bxox[baprs]-[A-Za-z0-9-]{8,}/i', '[REDACTED]', $scrubbed) ?? $scrubbed);
        $scrubbed = (string) (preg_replace('/[\x00-\x1F\x7F]+/', ' ', $scrubbed) ?? $scrubbed);

        return trim($scrubbed);
    }

    public static function sanitizeDetail(?string $detail, int $maxLength = 400, #[SensitiveParameter] string $apiKey = ''): ?string
    {
        if ($detail === null) {
            return null;
        }

        $cleaned = self::scrubSecrets($detail, $apiKey);

        if ($cleaned === '') {
            return null;
        }

        // Strip stack traces and filesystem paths before surfacing upstream error details.
        $cleaned = (string) (preg_replace('/\s*Stack trace:.*$/is', '', $cleaned) ?? $cleaned);
        $cleaned = (string) (preg_replace('/(?:\/[\w.-]+){2,}(?::\d+)?/', '[path]', $cleaned) ?? $cleaned);
        $cleaned = trim($cleaned);

        if ($cleaned === '') {
            return null;
        }

        return $maxLength > 0 && mb_strlen($cleaned) > $maxLength
            ? mb_substr($cleaned, 0, $maxLength)
            : $cleaned;
    }

    public static function shouldExposeDetails(): bool
    {
        return ContainerConfig::bool('tabula.ai.expose_error_details', false)
            || ContainerConfig::bool('app.debug', false);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    public static function buildErrorPayload(
        string $message,
        string $code,
        ?string $provider,
        ?string $model,
        ?string $reason,
        ?string $detail,
        array $extra = [],
    ): array {
        $payload = [
            'error' => $message,
            'code' => $code,
            'message' => $message,
            'provider' => $provider,
            'model' => $model,
            'reason' => $reason,
            ...$extra,
        ];

        if (self::shouldExposeDetails()) {
            $cleanDetail = self::sanitizeDetail($detail);

            if ($cleanDetail !== null && $cleanDetail !== '') {
                $payload['detail'] = $cleanDetail;
            }
        }

        return $payload;
    }
}

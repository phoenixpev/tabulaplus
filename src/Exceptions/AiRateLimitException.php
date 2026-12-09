<?php

declare(strict_types=1);

namespace Tabula\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Tabula\Support\AiErrorSanitizer;
use Throwable;

/**
 * Thrown when an actor exceeds the configured per-table AI daily quota or upstream provider rate limit.
 */
final class AiRateLimitException extends RuntimeException
{
    public readonly ?string $detail;

    public function __construct(
        string $message = '',
        public readonly int $retryAfter = 60,
        ?Throwable $previous = null,
        public readonly ?string $provider = null,
        public readonly ?string $model = null,
        public readonly ?string $reason = null,
        ?string $detail = null,
    ) {
        $cleaned = $message !== '' ? AiErrorSanitizer::scrubSecrets($message) : '';
        $resolved = $cleaned !== '' ? $cleaned : trans('tabula::tabula.ai.rate_limited');
        $this->detail = AiErrorSanitizer::sanitizeDetail($detail);

        parent::__construct($resolved, 429, $previous);
    }

    public static function exceeded(
        int $retryAfter = 60,
        ?string $provider = null,
        ?string $model = null,
        string $reason = 'rate_limited',
        ?string $detail = null,
        string $message = '',
    ): self {
        $seconds = max(1, $retryAfter);

        return new self(
            message: $message !== '' ? $message : trans('tabula::tabula.ai.rate_limited'),
            retryAfter: $seconds,
            provider: $provider,
            model: $model,
            reason: $reason,
            detail: $detail,
        );
    }

    public function withContext(
        ?string $provider = null,
        ?string $model = null,
        ?string $reason = null,
        ?string $detail = null,
    ): self {
        return new self(
            message: $this->getMessage(),
            retryAfter: $this->retryAfter,
            previous: $this->getPrevious(),
            provider: $provider ?? $this->provider,
            model: $model ?? $this->model,
            reason: $reason ?? $this->reason,
            detail: $detail ?? $this->detail,
        );
    }

    public function render(Request $request): JsonResponse
    {
        $retryAfter = max(1, $this->retryAfter);

        return response()->json(
            AiErrorSanitizer::buildErrorPayload(
                message: $this->getMessage(),
                code: 'ai_rate_limited',
                provider: $this->provider,
                model: $this->model,
                reason: $this->reason,
                detail: $this->detail,
                extra: ['retry_after' => $retryAfter],
            ),
            429,
            [
                'Retry-After' => (string) $retryAfter,
            ],
        );
    }
}

<?php

declare(strict_types=1);

namespace Tabula\Exceptions;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Tabula\Ai\TokenBudgets\AiTokenBudgetScope;
use Tabula\Support\AiErrorSanitizer;
use Throwable;

/**
 * Thrown when an actor or tenant exceeds a configured AI token budget window (HTTP 429).
 */
final class AiTokenBudgetExceededException extends RuntimeException
{
    public readonly ?string $detail;

    public function __construct(
        public readonly AiTokenBudgetScope $scope,
        public readonly CarbonImmutable $resetAt,
        public readonly int $retryAfter,
        string $message = '',
        ?Throwable $previous = null,
        public readonly ?string $provider = null,
        public readonly ?string $model = null,
        ?string $detail = null,
    ) {
        $cleaned = $message !== '' ? AiErrorSanitizer::scrubSecrets($message) : '';
        $resolved = $cleaned !== ''
            ? $cleaned
            : trans("tabula::tabula.ai.token_budget_exceeded_{$scope->value}", [
                'reset_at' => $resetAt->utc()->toIso8601ZuluString(),
            ]);
        $this->detail = AiErrorSanitizer::sanitizeDetail($detail);

        parent::__construct($resolved, 429, $previous);
    }

    public static function forScope(
        AiTokenBudgetScope $scope,
        CarbonImmutable $resetAt,
        int $retryAfter,
        ?string $provider = null,
        ?string $model = null,
        ?string $detail = null,
    ): self {
        return new self(
            scope: $scope,
            resetAt: $resetAt,
            retryAfter: max(1, $retryAfter),
            provider: $provider,
            model: $model,
            detail: $detail,
        );
    }

    public function render(Request $request): JsonResponse
    {
        $retryAfter = max(1, $this->retryAfter);
        $resetAtIso = $this->resetAt->utc()->toIso8601ZuluString();

        return response()->json(
            AiErrorSanitizer::buildErrorPayload(
                message: $this->getMessage(),
                code: 'ai_token_budget_exceeded',
                provider: $this->provider,
                model: $this->model,
                reason: 'token_budget_exceeded',
                detail: $this->detail,
                extra: [
                    'scope' => $this->scope->value,
                    'reset_at' => $resetAtIso,
                    'retry_after' => $retryAfter,
                ],
            ),
            429,
            [
                'Retry-After' => (string) $retryAfter,
            ],
        );
    }
}

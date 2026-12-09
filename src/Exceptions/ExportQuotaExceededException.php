<?php

declare(strict_types=1);

namespace Tabula\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Tabula\Exports\Governance\QuotaDecision;
use Throwable;

/**
 * Thrown when an export request exceeds actor or tenant volume quotas (renders HTTP 429 with Retry-After).
 */
final class ExportQuotaExceededException extends ExportGovernanceException
{
    public function __construct(
        public readonly QuotaDecision $decision,
        ?string $message = null,
        ?Throwable $previous = null,
    ) {
        $resolvedMessage = $message ?? (
            $decision->resetAt !== null
                ? "Export quota exceeded. Try again after {$decision->resetAt}."
                : trans('tabula::tabula.errors.export_quota_exceeded')
        );
        $retryAfter = max(1, $decision->retryAfterSeconds);

        parent::__construct(
            message: $resolvedMessage,
            errorCode: 'export_quota_exceeded',
            statusCode: 429,
            previous: $previous,
            headers: ['Retry-After' => (string) $retryAfter],
        );
    }

    public function render(Request $request): JsonResponse
    {
        $retryAfter = max(1, $this->decision->retryAfterSeconds);

        return response()->json([
            'message' => $this->getMessage(),
            'code' => $this->errorCode,
            'retry_after' => $retryAfter,
            'quota' => $this->decision->toQuotaPayload(),
        ], 429, [
            'Retry-After' => (string) $retryAfter,
        ]);
    }
}

<?php

declare(strict_types=1);

namespace Tabula\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Throwable;

/**
 * Thrown when saving a new import mapping profile exceeds configured per-table or per-actor limits.
 */
final class ImportMappingProfileQuotaException extends RuntimeException
{
    public readonly string $errorCode;

    public function __construct(
        public readonly string $scope,
        public readonly int $limit,
        public readonly int $current,
        ?string $message = null,
        ?Throwable $previous = null,
    ) {
        $this->errorCode = 'import_profile_quota_exceeded';

        $resolvedMessage = $message ?? trans('tabula::tabula.imports.profiles.quota_exceeded', [
            'limit' => $limit,
        ]);

        if ($resolvedMessage === 'tabula::tabula.imports.profiles.quota_exceeded') {
            $resolvedMessage = sprintf('Maximum number of import mapping profiles (%d) reached.', $limit);
        }

        parent::__construct($resolvedMessage, 422, $previous);
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => $this->errorCode,
            'scope' => $this->scope,
            'limit' => $this->limit,
            'current' => $this->current,
        ], 422);
    }
}

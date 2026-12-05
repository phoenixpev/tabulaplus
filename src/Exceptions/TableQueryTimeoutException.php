<?php

declare(strict_types=1);

namespace Tabula\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Throwable;

/**
 * Thrown when a guarded database query exceeds the configured statement execution timeout.
 */
final class TableQueryTimeoutException extends RuntimeException
{
    public function __construct(
        string $message = '',
        public readonly ?string $tableClass = null,
        public readonly ?int $timeoutMs = null,
        ?Throwable $previous = null,
    ) {
        $resolved = $message !== '' ? $message : trans('tabula::tabula.errors.query_timeout');

        parent::__construct($resolved, 504, $previous);
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => trans('tabula::tabula.errors.query_timeout'),
            'code' => 'query_timeout',
        ], 504);
    }
}

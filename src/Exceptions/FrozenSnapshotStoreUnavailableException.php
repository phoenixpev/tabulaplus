<?php

declare(strict_types=1);

namespace Tabula\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Throwable;

/**
 * Thrown when a write operation is attempted against a non-persistent frozen snapshot store such as NullFrozenSnapshotStore (HTTP 422).
 */
final class FrozenSnapshotStoreUnavailableException extends RuntimeException
{
    public const string ERROR_CODE = 'frozen_snapshot_store_unavailable';

    public function __construct(
        string $message = 'Frozen snapshots require a persistent store driver (configure "database", "array", or a custom FrozenSnapshotStore).',
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 422, $previous);
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => self::ERROR_CODE,
            'error_code' => self::ERROR_CODE,
        ], 422);
    }
}

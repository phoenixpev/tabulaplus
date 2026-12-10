<?php

declare(strict_types=1);

namespace Tabula\Exceptions;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Throwable;

/**
 * Thrown when attempting to delete a frozen snapshot protected by an active retention lock (HTTP 423).
 */
final class FrozenSnapshotLockedException extends RuntimeException
{
    public const string ERROR_CODE = 'frozen_snapshot_locked';

    public function __construct(
        string $message = '',
        public readonly ?CarbonImmutable $lockedUntil = null,
        public readonly bool $isPermanentlyLocked = false,
        ?Throwable $previous = null,
    ) {
        $resolvedMessage = $message !== '' ? $message : (
            $isPermanentlyLocked
                ? 'This frozen snapshot is permanently locked and cannot be deleted.'
                : sprintf(
                    'This frozen snapshot is locked until %s and cannot be deleted.',
                    $lockedUntil?->utc()->toIso8601ZuluString() ?? 'retention expiry',
                )
        );

        parent::__construct($resolvedMessage, 423, $previous);
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => self::ERROR_CODE,
            'error_code' => self::ERROR_CODE,
            'locked_until' => $this->lockedUntil?->utc()->toIso8601ZuluString(),
            'is_permanently_locked' => $this->isPermanentlyLocked,
        ], 423);
    }
}

<?php

declare(strict_types=1);

namespace Tabula\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Tabula\FrozenSnapshots\DTO\FrozenSnapshotVerificationResult;
use Throwable;

/**
 * Thrown when cryptographic integrity verification fails on read, sign-off, export, or diff (HTTP 409).
 */
final class FrozenSnapshotIntegrityException extends RuntimeException
{
    public const string ERROR_CODE = 'frozen_snapshot_integrity_failed';

    public function __construct(
        public readonly string $integrityStatus,
        public readonly ?string $reason = null,
        string $message = 'Frozen snapshot cryptographic integrity verification failed.',
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 409, $previous);
    }

    public static function fromVerification(FrozenSnapshotVerificationResult $result): self
    {
        return new self(
            integrityStatus: $result->status->value,
            reason: $result->reason,
        );
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => self::ERROR_CODE,
            'error_code' => self::ERROR_CODE,
            'integrity_status' => $this->integrityStatus,
            'reason' => $this->reason,
        ], 409);
    }
}

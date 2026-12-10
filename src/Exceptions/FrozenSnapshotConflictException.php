<?php

declare(strict_types=1);

namespace Tabula\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Tabula\FrozenSnapshots\Enums\FrozenSnapshotStatus;
use Throwable;

/**
 * Thrown on state/governance conflicts during frozen snapshot sign-off or read (HTTP 409).
 */
final class FrozenSnapshotConflictException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        string $message,
        public readonly string $errorCode,
        public readonly array $context = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 409, $previous);
    }

    public static function makerCheckerViolation(?string $reason = null): self
    {
        return new self(
            message: $reason !== null && $reason !== ''
                ? $reason
                : 'The user who captured this frozen snapshot cannot sign it off.',
            errorCode: 'frozen_snapshot_maker_checker_violation',
        );
    }

    public static function duplicateSignOff(): self
    {
        return new self(
            message: 'You have already signed off on this frozen snapshot.',
            errorCode: 'frozen_snapshot_duplicate_sign_off',
        );
    }

    public static function duplicateSignOffRole(string $role): self
    {
        return new self(
            message: "A sign-off for role [{$role}] has already been recorded on this frozen snapshot.",
            errorCode: 'frozen_snapshot_duplicate_sign_off_role',
            context: ['sign_off_role' => $role],
        );
    }

    public static function notReady(FrozenSnapshotStatus $status): self
    {
        return new self(
            message: "Frozen snapshot is not ready (current status: {$status->value}).",
            errorCode: 'frozen_snapshot_not_ready',
            context: ['status' => $status->value],
        );
    }

    public static function notCapturing(?FrozenSnapshotStatus $status = null): self
    {
        $suffix = $status !== null ? " (current status: {$status->value})" : '';

        return new self(
            message: "Frozen snapshot is not in capturing state{$suffix}.",
            errorCode: 'frozen_snapshot_not_capturing',
            context: $status !== null ? ['status' => $status->value] : [],
        );
    }

    public static function signOffClosed(): self
    {
        return new self(
            message: 'This frozen snapshot has already met all required sign-offs.',
            errorCode: 'frozen_snapshot_duplicate_sign_off',
        );
    }

    public static function concurrentSignOffConflict(): self
    {
        return new self(
            message: 'This frozen snapshot was modified by another sign-off concurrently. Please retry.',
            errorCode: 'frozen_snapshot_sign_off_conflict',
        );
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => $this->errorCode,
            'error_code' => $this->errorCode,
            ...$this->context,
        ], 409);
    }
}

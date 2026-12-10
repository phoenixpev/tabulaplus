<?php

declare(strict_types=1);

namespace Tabula\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Throwable;

/**
 * Thrown when a record merge encounters a lock, version/state drift, missing record, or plan mismatch (HTTP 409).
 */
final class MergeConflictException extends RuntimeException
{
    /**
     * @param  list<string>  $conflictKeys
     * @param  list<array<string, mixed>>  $rows
     * @param  list<array<string, mixed>>  $locks
     */
    public function __construct(
        string $message,
        public readonly string $errorCode,
        public readonly array $conflictKeys = [],
        public readonly array $rows = [],
        public readonly array $locks = [],
        public readonly int $httpStatus = 409,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $httpStatus, $previous);
    }

    /**
     * @param  list<string>  $conflictKeys
     * @param  list<array<string, mixed>>  $locks
     */
    public static function rowLocked(array $conflictKeys = [], array $locks = [], ?string $message = null): self
    {
        return new self(
            message: $message ?? self::resolveMessage(
                'tabula::tabula.merge.errors.row_locked',
                'Cannot merge because one or more selected records are currently being edited by another user.',
            ),
            errorCode: 'merge_row_locked',
            conflictKeys: array_values(array_map('strval', $conflictKeys)),
            locks: $locks,
        );
    }

    /**
     * @param  list<string>  $conflictKeys
     * @param  list<array<string, mixed>>  $rows
     */
    public static function versionConflict(array $conflictKeys = [], array $rows = [], ?string $message = null): self
    {
        return new self(
            message: $message ?? self::resolveMessage(
                'tabula::tabula.merge.errors.version_conflict',
                'One or more selected records changed since preview was generated. Refresh the preview and review before merging.',
            ),
            errorCode: 'merge_version_conflict',
            conflictKeys: array_values(array_map('strval', $conflictKeys)),
            rows: $rows,
        );
    }

    /**
     * @param  list<string>  $conflictKeys
     */
    public static function recordMissing(array $conflictKeys = [], ?string $message = null): self
    {
        return new self(
            message: $message ?? self::resolveMessage(
                'tabula::tabula.merge.errors.record_missing',
                'One or more selected records no longer exist or were already merged.',
            ),
            errorCode: 'merge_record_missing',
            conflictKeys: array_values(array_map('strval', $conflictKeys)),
        );
    }

    /**
     * @param  list<string>  $conflictKeys
     */
    public static function planMismatch(?string $message = null, array $conflictKeys = []): self
    {
        return new self(
            message: $message ?? self::resolveMessage(
                'tabula::tabula.merge.errors.plan_mismatch',
                'The merge plan no longer matches your last preview. Refresh the preview to continue.',
            ),
            errorCode: 'merge_plan_mismatch',
            conflictKeys: array_values(array_map('strval', $conflictKeys)),
        );
    }

    public function toResponse(): JsonResponse
    {
        $payload = [
            'message' => $this->getMessage(),
            'code' => $this->errorCode,
            'conflict_keys' => $this->conflictKeys,
        ];

        if ($this->rows !== []) {
            $payload['rows'] = $this->rows;
        }

        if ($this->locks !== []) {
            $payload['locks'] = $this->locks;
        }

        return response()->json($payload, $this->httpStatus);
    }

    public function render(Request $request): JsonResponse
    {
        return $this->toResponse();
    }

    private static function resolveMessage(string $key, string $fallback): string
    {
        if (function_exists('trans')) {
            $translated = trans($key);

            if (is_string($translated) && $translated !== '' && $translated !== $key) {
                return $translated;
            }
        }

        return $fallback;
    }
}

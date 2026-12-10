<?php

declare(strict_types=1);

namespace Tabula\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Throwable;

/**
 * Thrown when frozen snapshot capture, sort, export, or diff exceeds configured limits or unsupported export options (HTTP 422).
 */
final class FrozenSnapshotLimitException extends RuntimeException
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
        parent::__construct($message, 422, $previous);
    }

    public static function rowLimitExceeded(int $matchedCount, int $maxRows): self
    {
        return new self(
            message: "Matched rows ({$matchedCount}) exceed maximum frozen snapshot limit ({$maxRows}).",
            errorCode: 'frozen_snapshot_row_limit_exceeded',
            context: [
                'matched_count' => $matchedCount,
                'max_rows' => $maxRows,
            ],
        );
    }

    public static function snapshotLimitExceeded(int $maxSnapshots): self
    {
        return new self(
            message: "Maximum frozen snapshots per table ({$maxSnapshots}) reached.",
            errorCode: 'frozen_snapshot_limit_exceeded',
            context: [
                'max_snapshots' => $maxSnapshots,
            ],
        );
    }

    public static function diffLimitExceeded(int $rowCount, int $maxDiffRows): self
    {
        return new self(
            message: "Row count ({$rowCount}) exceeds maximum live diff limit ({$maxDiffRows}).",
            errorCode: 'frozen_snapshot_diff_limit_exceeded',
            context: [
                'row_count' => $rowCount,
                'max_diff_rows' => $maxDiffRows,
            ],
        );
    }

    public static function unsupportedExportFormat(string $format): self
    {
        return new self(
            message: "Export format [{$format}] is not configured for frozen snapshots. Register a custom driver via Tabula::extendExportDriver() or enable html_print fallback.",
            errorCode: 'frozen_snapshot_unsupported_export_format',
            context: [
                'format' => $format,
            ],
        );
    }

    public static function sortOffsetExceeded(int $requestedOffset, int $maxSortableOffset): self
    {
        return new self(
            message: "Sorted archive page offset ({$requestedOffset}) exceeds maximum sortable window ({$maxSortableOffset}). Narrow your search before sorting deeper pages.",
            errorCode: 'frozen_snapshot_sort_offset_exceeded',
            context: [
                'requested_offset' => $requestedOffset,
                'max_sortable_offset' => $maxSortableOffset,
            ],
        );
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => $this->errorCode,
            'error_code' => $this->errorCode,
            ...$this->context,
        ], 422);
    }
}

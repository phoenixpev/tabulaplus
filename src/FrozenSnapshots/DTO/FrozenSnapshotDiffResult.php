<?php

declare(strict_types=1);

namespace Tabula\FrozenSnapshots\DTO;

/**
 * Paginated frozen-vs-live row delta and summary delta response payload.
 */
final readonly class FrozenSnapshotDiffResult
{
    /**
     * @param  array<string, list<array{
     *     key: string,
     *     label: string,
     *     frozen: int|float|string|null,
     *     live: int|float|string|null,
     *     delta: int|float|null,
     *     delta_percent: float|null,
     * }>>  $summaryDeltas
     * @param  list<array{
     *     type: 'added'|'removed'|'modified',
     *     row_ref: string|null,
     *     row_fp: string,
     *     frozen_cells: array<string, mixed>|null,
     *     live_cells: array<string, mixed>|null,
     *     changed_columns: list<array{column: string, frozen: mixed, live: mixed}>,
     * }>  $changes
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public string $snapshotId,
        public FrozenSnapshotVerificationResult $integrity,
        public int $frozenRowCount,
        public int $liveRowCount,
        public int $addedCount,
        public int $removedCount,
        public int $modifiedCount,
        public int $unchangedCount,
        public array $summaryDeltas,
        public array $changes,
        public array $meta,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'snapshot_id' => $this->snapshotId,
            'integrity' => $this->integrity->toArray(),
            'frozen_row_count' => $this->frozenRowCount,
            'live_row_count' => $this->liveRowCount,
            'added_count' => $this->addedCount,
            'removed_count' => $this->removedCount,
            'modified_count' => $this->modifiedCount,
            'unchanged_count' => $this->unchangedCount,
            'summary_deltas' => $this->summaryDeltas,
            'changes' => $this->changes,
            'meta' => $this->meta,
        ];
    }
}

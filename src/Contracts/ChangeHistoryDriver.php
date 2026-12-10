<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Carbon\CarbonImmutable;
use Tabula\History\DTO\ChangeHistoryEntry;
use Tabula\History\DTO\ChangeHistoryFilter;
use Tabula\History\DTO\ChangeHistoryPage;

/**
 * Persistence and query contract for field-level change history drivers.
 */
interface ChangeHistoryDriver
{
    /**
     * Persist a recorded change history entry. Read-only external drivers may no-op.
     */
    public function record(ChangeHistoryEntry $entry): void;

    /**
     * List entries for a subject in reverse chronological order (newest first) using cursor pagination.
     */
    public function listForRow(
        string $subjectType,
        string $subjectId,
        ?string $tenantScope,
        ChangeHistoryFilter $filter,
    ): ChangeHistoryPage;

    /**
     * Fetch a single entry scoped strictly to subject and tenant.
     */
    public function findEntry(
        string $entryId,
        string $subjectType,
        string $subjectId,
        ?string $tenantScope,
    ): ?ChangeHistoryEntry;

    /**
     * Return entries occurring strictly after $entryId (newest-first, bounded by $limit)
     * so PointInTimeSnapshotReconstructor can walk backwards from current state to $entryId.
     *
     * @return array{entries: list<ChangeHistoryEntry>, truncated: bool}
     */
    public function entriesAfter(
        string $entryId,
        string $subjectType,
        string $subjectId,
        ?string $tenantScope,
        int $limit,
    ): array;

    /**
     * Whether this driver accepts Tabula write-path recordings.
     */
    public function supportsRecording(): bool;

    /**
     * Prune entries older than $cutoff (returns count deleted). Read-only drivers return 0.
     */
    public function pruneBefore(CarbonImmutable $cutoff, ?string $tableName = null): int;
}

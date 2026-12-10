<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Carbon\CarbonImmutable;
use Tabula\FrozenSnapshots\DTO\FrozenSnapshotListResult;
use Tabula\FrozenSnapshots\DTO\FrozenSnapshotRecord;
use Tabula\FrozenSnapshots\DTO\FrozenSnapshotSignOff;
use Tabula\FrozenSnapshots\Enums\FrozenSnapshotStatus;

/**
 * Pluggable metadata persistence contract for immutable period-close frozen snapshots.
 */
interface FrozenSnapshotStore
{
    public function isServerBacked(): bool;

    public function create(FrozenSnapshotRecord $record): FrozenSnapshotRecord;

    public function find(string $id, string $tableName, ?string $tenantScope): ?FrozenSnapshotRecord;

    /**
     * @param  array{status?: string|null, search?: string|null, scope_fingerprint?: string|null}  $filters
     */
    public function list(
        string $tableName,
        ?string $tenantScope,
        array $filters = [],
        int $page = 1,
        int $perPage = 20,
    ): FrozenSnapshotListResult;

    public function markCapturing(string $id, string $tableName, ?string $tenantScope): bool;

    public function markReady(FrozenSnapshotRecord $sealedRecord): FrozenSnapshotRecord;

    public function markFailed(
        string $id,
        string $tableName,
        ?string $tenantScope,
        string $errorMessage,
    ): bool;

    /**
     * Atomically append a signed attestation and update status inside a transaction/lock.
     */
    public function appendSignOff(
        string $id,
        string $tableName,
        ?string $tenantScope,
        FrozenSnapshotSignOff $signOff,
        FrozenSnapshotStatus $nextStatus,
    ): FrozenSnapshotRecord;

    /**
     * Delete ONLY when unlocked (is_permanently_locked === false and locked_until <= now).
     * Implementations MUST throw FrozenSnapshotLockedException if locked.
     */
    public function delete(string $id, string $tableName, ?string $tenantScope): bool;

    /**
     * Prune unlocked expired snapshots and stale failed captures.
     * MUST NEVER delete snapshots where is_permanently_locked = true or locked_until > now.
     *
     * @return list<FrozenSnapshotRecord> Deleted records (so caller can remove associated blobs)
     */
    public function pruneUnlocked(CarbonImmutable $now, CarbonImmutable $failedCutoff): array;
}

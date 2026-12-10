<?php

declare(strict_types=1);

namespace Tabula\FrozenSnapshots\Stores;

use Carbon\CarbonImmutable;
use Closure;
use Tabula\Contracts\FrozenSnapshotStore;
use Tabula\Exceptions\FrozenSnapshotStoreUnavailableException;
use Tabula\FrozenSnapshots\DTO\FrozenSnapshotListResult;
use Tabula\FrozenSnapshots\DTO\FrozenSnapshotRecord;
use Tabula\FrozenSnapshots\DTO\FrozenSnapshotSignOff;
use Tabula\FrozenSnapshots\Enums\FrozenSnapshotStatus;

/**
 * Default zero-overhead no-op store keeping frozen snapshots disabled until a persistent driver is configured.
 */
final class NullFrozenSnapshotStore implements FrozenSnapshotStore
{
    public function isServerBacked(): bool
    {
        return false;
    }

    public function create(FrozenSnapshotRecord $record): FrozenSnapshotRecord
    {
        throw new FrozenSnapshotStoreUnavailableException;
    }

    public function find(string $id, string $tableName, ?string $tenantScope): ?FrozenSnapshotRecord
    {
        return null;
    }

    public function list(
        string $tableName,
        ?string $tenantScope,
        array $filters = [],
        int $page = 1,
        int $perPage = 20,
    ): FrozenSnapshotListResult {
        $normalizedPerPage = max(1, min(100, $perPage));

        return new FrozenSnapshotListResult(
            items: [],
            total: 0,
            currentPage: max(1, $page),
            perPage: $normalizedPerPage,
            lastPage: 1,
        );
    }

    public function markCapturing(string $id, string $tableName, ?string $tenantScope): bool
    {
        throw new FrozenSnapshotStoreUnavailableException;
    }

    public function markReady(FrozenSnapshotRecord $sealedRecord): FrozenSnapshotRecord
    {
        throw new FrozenSnapshotStoreUnavailableException;
    }

    public function markFailed(
        string $id,
        string $tableName,
        ?string $tenantScope,
        string $errorMessage,
    ): bool {
        throw new FrozenSnapshotStoreUnavailableException;
    }

    public function appendSignOff(
        string $id,
        string $tableName,
        ?string $tenantScope,
        FrozenSnapshotSignOff $signOff,
        FrozenSnapshotStatus $nextStatus,
    ): FrozenSnapshotRecord {
        throw new FrozenSnapshotStoreUnavailableException;
    }

    public function recordSignOff(
        string $id,
        string $tableName,
        ?string $tenantScope,
        Closure $callback,
    ): ?FrozenSnapshotRecord {
        throw new FrozenSnapshotStoreUnavailableException;
    }

    public function delete(string $id, string $tableName, ?string $tenantScope): bool
    {
        throw new FrozenSnapshotStoreUnavailableException;
    }

    public function pruneUnlocked(CarbonImmutable $now, CarbonImmutable $failedCutoff): array
    {
        return [];
    }
}

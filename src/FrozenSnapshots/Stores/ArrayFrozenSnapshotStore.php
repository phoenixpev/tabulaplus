<?php

declare(strict_types=1);

namespace Tabula\FrozenSnapshots\Stores;

use Carbon\CarbonImmutable;
use Closure;
use RuntimeException;
use Tabula\Contracts\FrozenSnapshotStore;
use Tabula\Exceptions\FrozenSnapshotConflictException;
use Tabula\Exceptions\FrozenSnapshotLockedException;
use Tabula\FrozenSnapshots\DTO\FrozenSnapshotListResult;
use Tabula\FrozenSnapshots\DTO\FrozenSnapshotRecord;
use Tabula\FrozenSnapshots\DTO\FrozenSnapshotSignOff;
use Tabula\FrozenSnapshots\Enums\FrozenSnapshotStatus;

/**
 * In-memory FrozenSnapshotStore for offline tests and Tabula::fakeFrozenSnapshots().
 */
final class ArrayFrozenSnapshotStore implements FrozenSnapshotStore
{
    /** @var array<string, FrozenSnapshotRecord> */
    private array $records = [];

    public function isServerBacked(): bool
    {
        return true;
    }

    public function reset(): void
    {
        $this->records = [];
    }

    /**
     * @return list<FrozenSnapshotRecord>
     */
    public function all(): array
    {
        return array_values($this->records);
    }

    public function create(FrozenSnapshotRecord $record): FrozenSnapshotRecord
    {
        $now = CarbonImmutable::now('UTC')->startOfSecond();
        $stored = $record->with([
            'createdAt' => $record->createdAt ?? $now,
            'updatedAt' => $record->updatedAt ?? $now,
        ]);

        $this->records[$stored->id] = $stored;

        return $stored;
    }

    public function find(string $id, string $tableName, ?string $tenantScope): ?FrozenSnapshotRecord
    {
        $record = $this->records[$id] ?? null;

        if (! $record instanceof FrozenSnapshotRecord) {
            return null;
        }

        if ($record->tableName !== $tableName || $record->tenantScope !== $tenantScope) {
            return null;
        }

        return $record;
    }

    public function list(
        string $tableName,
        ?string $tenantScope,
        array $filters = [],
        int $page = 1,
        int $perPage = 20,
    ): FrozenSnapshotListResult {
        $hasScopeFilter = array_key_exists('scope_fingerprint', $filters);
        $scopeFilter = $filters['scope_fingerprint'] ?? null;
        $statusFilter = is_string($filters['status'] ?? null) && $filters['status'] !== '' ? $filters['status'] : null;
        $searchFilter = is_string($filters['search'] ?? null) ? mb_strtolower(trim($filters['search']), 'UTF-8') : '';

        $matched = [];

        foreach ($this->records as $record) {
            if ($record->tableName !== $tableName || $record->tenantScope !== $tenantScope) {
                continue;
            }

            if ($hasScopeFilter && $record->scopeFingerprint !== $scopeFilter) {
                continue;
            }

            if ($statusFilter !== null && $record->status->value !== $statusFilter) {
                continue;
            }

            if ($searchFilter !== '') {
                $haystack = mb_strtolower($record->periodLabel.' '.($record->description ?? ''), 'UTF-8');

                if (! str_contains($haystack, $searchFilter)) {
                    continue;
                }
            }

            $matched[] = $record;
        }

        usort($matched, static function (FrozenSnapshotRecord $a, FrozenSnapshotRecord $b): int {
            $cmp = $b->frozenAt->getTimestamp() <=> $a->frozenAt->getTimestamp();

            return $cmp !== 0 ? $cmp : strcmp($b->id, $a->id);
        });

        $total = count($matched);
        $normalizedPerPage = max(1, min(100, $perPage));
        $lastPage = max(1, (int) ceil($total / $normalizedPerPage));
        $normalizedPage = max(1, $page);
        $offset = ($normalizedPage - 1) * $normalizedPerPage;
        $items = array_values(array_slice($matched, $offset, $normalizedPerPage));

        return new FrozenSnapshotListResult(
            items: $items,
            total: $total,
            currentPage: $normalizedPage,
            perPage: $normalizedPerPage,
            lastPage: $lastPage,
        );
    }

    public function markCapturing(string $id, string $tableName, ?string $tenantScope): bool
    {
        $record = $this->find($id, $tableName, $tenantScope);

        if ($record === null || $record->status !== FrozenSnapshotStatus::Pending) {
            return false;
        }

        $this->records[$id] = $record->with([
            'status' => FrozenSnapshotStatus::Capturing,
            'updatedAt' => CarbonImmutable::now('UTC')->startOfSecond(),
        ]);

        return true;
    }

    public function markReady(FrozenSnapshotRecord $sealedRecord): FrozenSnapshotRecord
    {
        $existing = $this->find($sealedRecord->id, $sealedRecord->tableName, $sealedRecord->tenantScope);

        if ($existing === null || $existing->status !== FrozenSnapshotStatus::Capturing) {
            throw FrozenSnapshotConflictException::notCapturing($existing?->status);
        }

        $updated = $sealedRecord->with([
            'status' => FrozenSnapshotStatus::Ready,
            'createdAt' => $existing->createdAt ?? $sealedRecord->createdAt,
            'updatedAt' => CarbonImmutable::now('UTC')->startOfSecond(),
        ]);

        $this->records[$updated->id] = $updated;

        return $updated;
    }

    public function markFailed(
        string $id,
        string $tableName,
        ?string $tenantScope,
        string $errorMessage,
    ): bool {
        $record = $this->find($id, $tableName, $tenantScope);

        if (
            $record === null
            || ! in_array($record->status, [FrozenSnapshotStatus::Pending, FrozenSnapshotStatus::Capturing], true)
        ) {
            return false;
        }

        $this->records[$id] = $record->with([
            'status' => FrozenSnapshotStatus::Failed,
            'errorMessage' => $errorMessage,
            'updatedAt' => CarbonImmutable::now('UTC')->startOfSecond(),
        ]);

        return true;
    }

    public function appendSignOff(
        string $id,
        string $tableName,
        ?string $tenantScope,
        FrozenSnapshotSignOff $signOff,
        FrozenSnapshotStatus $nextStatus,
        bool $distinctRoles = false,
        bool $allowAdditionalSignOffs = true,
    ): FrozenSnapshotRecord {
        $record = $this->findOrFail($id, $tableName, $tenantScope);
        $updated = $record->withAppendedSignOff($signOff, $distinctRoles, $allowAdditionalSignOffs);
        $this->records[$id] = $updated;

        return $updated;
    }

    /**
     * Atomically run sign-off validation/signing against the current record and persist it.
     *
     * @param  Closure(FrozenSnapshotRecord): array{
     *     sign_off: FrozenSnapshotSignOff,
     *     distinct_roles?: bool,
     *     allow_additional_sign_offs?: bool,
     * }  $callback
     */
    public function recordSignOff(
        string $id,
        string $tableName,
        ?string $tenantScope,
        Closure $callback,
    ): ?FrozenSnapshotRecord {
        $record = $this->find($id, $tableName, $tenantScope);

        if ($record === null) {
            return null;
        }

        $payload = $callback($record);
        $updated = $record->withAppendedSignOff(
            signOff: $payload['sign_off'],
            distinctRoles: (bool) ($payload['distinct_roles'] ?? false),
            allowAdditionalSignOffs: (bool) ($payload['allow_additional_sign_offs'] ?? true),
        );
        $this->records[$record->id] = $updated;

        return $updated;
    }

    public function delete(string $id, string $tableName, ?string $tenantScope): bool
    {
        $record = $this->find($id, $tableName, $tenantScope);

        if ($record === null) {
            return false;
        }

        if ($record->isLocked()) {
            throw new FrozenSnapshotLockedException(
                lockedUntil: $record->lockedUntil,
                isPermanentlyLocked: $record->isPermanentlyLocked,
            );
        }

        unset($this->records[$id]);

        return true;
    }

    /**
     * Replace a stored record directly in tests (e.g., to simulate DB metadata tampering).
     */
    public function overwriteUnsafe(FrozenSnapshotRecord $record): void
    {
        $this->records[$record->id] = $record;
    }

    public function pruneUnlocked(CarbonImmutable $now, CarbonImmutable $failedCutoff): array
    {
        $deleted = [];

        foreach ($this->records as $id => $record) {
            if ($record->isLocked($now)) {
                continue;
            }

            $expired = $record->expiresAt !== null && $record->expiresAt->utc()->lte($now->utc());
            $staleFailed = $record->status === FrozenSnapshotStatus::Failed
                && ($record->createdAt ?? $record->frozenAt)->utc()->lte($failedCutoff->utc());

            if ($expired || $staleFailed) {
                $deleted[] = $record;
                unset($this->records[$id]);
            }
        }

        return $deleted;
    }

    private function findOrFail(string $id, string $tableName, ?string $tenantScope): FrozenSnapshotRecord
    {
        $record = $this->find($id, $tableName, $tenantScope);

        if ($record === null) {
            throw new RuntimeException("Frozen snapshot [{$id}] not found for table [{$tableName}].");
        }

        return $record;
    }
}

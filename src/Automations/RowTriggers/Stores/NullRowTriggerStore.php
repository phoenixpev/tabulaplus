<?php

declare(strict_types=1);

namespace Tabula\Automations\RowTriggers\Stores;

use Carbon\CarbonImmutable;
use Tabula\Automations\RowTriggers\RowTriggerRunRecord;
use Tabula\Contracts\RowTriggerStore;

/**
 * No-op RowTriggerStore used when trigger persistence and deduplication are disabled.
 */
final class NullRowTriggerStore implements RowTriggerStore
{
    public function isServerBacked(): bool
    {
        return false;
    }

    public function recordRun(RowTriggerRunRecord $record): void {}

    public function recentRuns(string $tableName, ?string $triggerKey = null, ?string $tenantScope = null, int $limit = 20): array
    {
        return [];
    }

    public function wasDedupedSince(string $dedupHash, CarbonImmutable $since): bool
    {
        return false;
    }

    public function incrementConsecutiveFailures(string $tableName, string $triggerKey, ?string $tenantScope = null): int
    {
        return 0;
    }

    public function resetConsecutiveFailures(string $tableName, string $triggerKey, ?string $tenantScope = null): void {}

    public function pauseTrigger(string $tableName, string $triggerKey, string $reason, CarbonImmutable $pausedAt, ?string $tenantScope = null): void {}

    public function isPaused(string $tableName, string $triggerKey, ?string $tenantScope = null): bool
    {
        return false;
    }

    public function pausedReason(string $tableName, string $triggerKey, ?string $tenantScope = null): ?string
    {
        return null;
    }

    public function resumeTrigger(string $tableName, string $triggerKey, ?string $tenantScope = null): void {}

    public function pruneRuns(CarbonImmutable $olderThan): int
    {
        return 0;
    }
}

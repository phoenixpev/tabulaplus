<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Carbon\CarbonImmutable;
use Tabula\Automations\RowTriggers\RowTriggerRunRecord;

/**
 * Pluggable persistence contract for row-trigger run history, cooldown deduplication, and circuit-breaker state.
 */
interface RowTriggerStore
{
    public function isServerBacked(): bool;

    public function recordRun(RowTriggerRunRecord $record): void;

    /**
     * @return list<RowTriggerRunRecord>
     */
    public function recentRuns(string $tableName, ?string $triggerKey = null, ?string $tenantScope = null, int $limit = 20): array;

    public function wasDedupedSince(string $dedupHash, CarbonImmutable $since): bool;

    public function incrementConsecutiveFailures(string $tableName, string $triggerKey, ?string $tenantScope = null): int;

    public function resetConsecutiveFailures(string $tableName, string $triggerKey, ?string $tenantScope = null): void;

    public function pauseTrigger(string $tableName, string $triggerKey, string $reason, CarbonImmutable $pausedAt, ?string $tenantScope = null): void;

    public function isPaused(string $tableName, string $triggerKey, ?string $tenantScope = null): bool;

    public function pausedReason(string $tableName, string $triggerKey, ?string $tenantScope = null): ?string;

    public function resumeTrigger(string $tableName, string $triggerKey, ?string $tenantScope = null): void;

    public function pruneRuns(CarbonImmutable $olderThan): int;
}

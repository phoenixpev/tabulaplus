<?php

declare(strict_types=1);

namespace Tabula\Automations\RowTriggers\Stores;

use Carbon\CarbonImmutable;
use Tabula\Automations\RowTriggers\RowTriggerRunRecord;
use Tabula\Contracts\RowTriggerStore;

/**
 * In-memory RowTriggerStore intended for automated tests and ephemeral evaluation runs.
 */
final class ArrayRowTriggerStore implements RowTriggerStore
{
    /** @var list<RowTriggerRunRecord> */
    private array $runs = [];

    /** @var array<string, int> */
    private array $failures = [];

    /** @var array<string, array{reason: string, paused_at: CarbonImmutable}> */
    private array $paused = [];

    public function isServerBacked(): bool
    {
        return true;
    }

    public function recordRun(RowTriggerRunRecord $record): void
    {
        $this->runs[] = $record;
    }

    public function recentRuns(string $tableName, ?string $triggerKey = null, ?string $tenantScope = null, int $limit = 20): array
    {
        $filtered = [];

        foreach ($this->runs as $run) {
            if ($run->tableName !== $tableName || $run->tenantScope !== $tenantScope) {
                continue;
            }

            if ($triggerKey !== null && $triggerKey !== '' && $run->triggerKey !== $triggerKey) {
                continue;
            }

            $filtered[] = $run;
        }

        usort($filtered, static function (RowTriggerRunRecord $a, RowTriggerRunRecord $b): int {
            $cmp = $b->executedAt->getTimestamp() <=> $a->executedAt->getTimestamp();

            return $cmp !== 0 ? $cmp : strcmp($b->id, $a->id);
        });

        return array_slice($filtered, 0, max(1, $limit));
    }

    public function wasDedupedSince(string $dedupHash, CarbonImmutable $since): bool
    {
        if ($dedupHash === '') {
            return false;
        }

        foreach ($this->runs as $run) {
            if ($run->dedupHash === $dedupHash
                && $run->outcome === 'executed'
                && $run->executedAt->greaterThanOrEqualTo($since)) {
                return true;
            }
        }

        return false;
    }

    public function incrementConsecutiveFailures(string $tableName, string $triggerKey, ?string $tenantScope = null): int
    {
        $key = $this->stateKey($tableName, $triggerKey, $tenantScope);
        $this->failures[$key] = ($this->failures[$key] ?? 0) + 1;

        return $this->failures[$key];
    }

    public function resetConsecutiveFailures(string $tableName, string $triggerKey, ?string $tenantScope = null): void
    {
        unset($this->failures[$this->stateKey($tableName, $triggerKey, $tenantScope)]);
    }

    public function pauseTrigger(string $tableName, string $triggerKey, string $reason, CarbonImmutable $pausedAt, ?string $tenantScope = null): void
    {
        $this->paused[$this->stateKey($tableName, $triggerKey, $tenantScope)] = [
            'reason' => $reason,
            'paused_at' => $pausedAt->utc(),
        ];
    }

    public function isPaused(string $tableName, string $triggerKey, ?string $tenantScope = null): bool
    {
        return isset($this->paused[$this->stateKey($tableName, $triggerKey, $tenantScope)]);
    }

    public function pausedReason(string $tableName, string $triggerKey, ?string $tenantScope = null): ?string
    {
        return $this->paused[$this->stateKey($tableName, $triggerKey, $tenantScope)]['reason'] ?? null;
    }

    public function resumeTrigger(string $tableName, string $triggerKey, ?string $tenantScope = null): void
    {
        $key = $this->stateKey($tableName, $triggerKey, $tenantScope);
        unset($this->paused[$key], $this->failures[$key]);
    }

    public function pruneRuns(CarbonImmutable $olderThan): int
    {
        $kept = [];
        $pruned = 0;

        foreach ($this->runs as $run) {
            if ($run->executedAt->lessThan($olderThan)) {
                $pruned++;
            } else {
                $kept[] = $run;
            }
        }

        $this->runs = $kept;

        return $pruned;
    }

    public function flush(): void
    {
        $this->runs = [];
        $this->failures = [];
        $this->paused = [];
    }

    private function stateKey(string $tableName, string $triggerKey, ?string $tenantScope): string
    {
        return hash('sha256', implode("\0", [$tableName, $triggerKey, $tenantScope ?? '']));
    }
}

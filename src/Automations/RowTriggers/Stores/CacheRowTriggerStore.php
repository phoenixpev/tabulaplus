<?php

declare(strict_types=1);

namespace Tabula\Automations\RowTriggers\Stores;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Tabula\AbstractTable;
use Tabula\Automations\RowTriggers\RowTriggerRunRecord;
use Tabula\Contracts\RowTriggerStore;
use Tabula\Support\ContainerConfig;

/**
 * Zero-migration cache-backed RowTriggerStore persisting bounded run histories, dedup timestamps,
 * failure counters, and pause state with atomic locks when supported by the cache store.
 */
final class CacheRowTriggerStore implements RowTriggerStore
{
    private const MAX_RECENT_RUNS = 200;

    public function __construct(
        private readonly ?string $cacheStore = null,
        private readonly string $prefix = 'tabula:row_triggers',
    ) {}

    public function isServerBacked(): bool
    {
        return true;
    }

    public function recordRun(RowTriggerRunRecord $record): void
    {
        $cache = $this->cache();
        $ttl = $this->retentionSeconds();
        $runsKey = $this->runsKey($record->tableName, $record->tenantScope);

        $this->withLock($runsKey, function () use ($cache, $runsKey, $record, $ttl): void {
            /** @var list<array<string, mixed>> $existing */
            $existing = is_array($cache->get($runsKey)) ? $cache->get($runsKey) : [];

            array_unshift($existing, [
                'id' => $record->id,
                'table_name' => $record->tableName,
                'table_class' => $record->tableClass,
                'trigger_key' => $record->triggerKey,
                'tenant_scope' => $record->tenantScope,
                'row_id' => $record->rowId,
                'event' => $record->event,
                'dedup_hash' => $record->dedupHash,
                'outcome' => $record->outcome,
                'depth' => $record->depth,
                'actions_executed' => $record->actionsExecuted,
                'error' => $record->error,
                'executed_at' => $record->executedAt->utc()->toIso8601ZuluString(),
            ]);

            if (count($existing) > self::MAX_RECENT_RUNS) {
                $existing = array_slice($existing, 0, self::MAX_RECENT_RUNS);
            }

            $cache->put($runsKey, $existing, $ttl);
        });

        if ($record->outcome === 'executed' && is_string($record->dedupHash) && $record->dedupHash !== '') {
            $dedupKey = $this->dedupKey($record->dedupHash);
            $cache->put($dedupKey, $record->executedAt->utc()->getTimestamp(), $ttl);
        }
    }

    public function recentRuns(string $tableName, ?string $triggerKey = null, ?string $tenantScope = null, int $limit = 20): array
    {
        $raw = $this->cache()->get($this->runsKey($tableName, $tenantScope));
        if (! is_array($raw)) {
            return [];
        }

        $runs = [];
        foreach ($raw as $item) {
            if (! is_array($item)) {
                continue;
            }

            $itemTriggerKey = (string) ($item['trigger_key'] ?? '');
            if ($triggerKey !== null && $triggerKey !== '' && $itemTriggerKey !== $triggerKey) {
                continue;
            }

            /** @var class-string<AbstractTable> $tableClass */
            $tableClass = (string) ($item['table_class'] ?? '');
            /** @var list<array<string, mixed>> $actionsExecuted */
            $actionsExecuted = is_array($item['actions_executed'] ?? null) ? array_values($item['actions_executed']) : [];
            $executedAtStr = is_string($item['executed_at'] ?? null) ? $item['executed_at'] : null;

            $runs[] = new RowTriggerRunRecord(
                id: (string) ($item['id'] ?? ''),
                tableName: (string) ($item['table_name'] ?? $tableName),
                tableClass: $tableClass,
                triggerKey: $itemTriggerKey,
                tenantScope: is_string($item['tenant_scope'] ?? null) ? $item['tenant_scope'] : null,
                rowId: (string) ($item['row_id'] ?? ''),
                event: (string) ($item['event'] ?? ''),
                dedupHash: is_string($item['dedup_hash'] ?? null) ? $item['dedup_hash'] : null,
                outcome: (string) ($item['outcome'] ?? ''),
                depth: (int) ($item['depth'] ?? 0),
                actionsExecuted: $actionsExecuted,
                error: is_string($item['error'] ?? null) ? $item['error'] : null,
                executedAt: $executedAtStr !== null ? CarbonImmutable::parse($executedAtStr, 'UTC') : CarbonImmutable::now('UTC'),
            );

            if (count($runs) >= max(1, $limit)) {
                break;
            }
        }

        return $runs;
    }

    public function wasDedupedSince(string $dedupHash, CarbonImmutable $since): bool
    {
        if ($dedupHash === '') {
            return false;
        }

        $timestamp = $this->cache()->get($this->dedupKey($dedupHash));

        return is_numeric($timestamp) && (int) $timestamp >= $since->utc()->getTimestamp();
    }

    public function incrementConsecutiveFailures(string $tableName, string $triggerKey, ?string $tenantScope = null): int
    {
        $cache = $this->cache();
        $key = $this->failureKey($tableName, $triggerKey, $tenantScope);

        return $this->withLock($key, static function () use ($cache, $key): int {
            $current = $cache->get($key);
            $next = (is_numeric($current) ? (int) $current : 0) + 1;
            $cache->forever($key, $next);

            return $next;
        });
    }

    public function resetConsecutiveFailures(string $tableName, string $triggerKey, ?string $tenantScope = null): void
    {
        $this->cache()->forget($this->failureKey($tableName, $triggerKey, $tenantScope));
    }

    public function pauseTrigger(string $tableName, string $triggerKey, string $reason, CarbonImmutable $pausedAt, ?string $tenantScope = null): void
    {
        $this->cache()->forever($this->pausedKey($tableName, $triggerKey, $tenantScope), [
            'reason' => $reason,
            'paused_at' => $pausedAt->utc()->toIso8601ZuluString(),
        ]);
    }

    public function isPaused(string $tableName, string $triggerKey, ?string $tenantScope = null): bool
    {
        return is_array($this->cache()->get($this->pausedKey($tableName, $triggerKey, $tenantScope)));
    }

    public function pausedReason(string $tableName, string $triggerKey, ?string $tenantScope = null): ?string
    {
        $state = $this->cache()->get($this->pausedKey($tableName, $triggerKey, $tenantScope));

        return is_array($state) && is_string($state['reason'] ?? null) ? $state['reason'] : null;
    }

    public function resumeTrigger(string $tableName, string $triggerKey, ?string $tenantScope = null): void
    {
        $cache = $this->cache();
        $cache->forget($this->pausedKey($tableName, $triggerKey, $tenantScope));
        $cache->forget($this->failureKey($tableName, $triggerKey, $tenantScope));
    }

    public function pruneRuns(CarbonImmutable $olderThan): int
    {
        return 0;
    }

    private function cache(): CacheRepository
    {
        return ContainerConfig::cacheStore($this->cacheStore, 'tabula.row_triggers.cache_store');
    }

    private function retentionSeconds(): int
    {
        return ContainerConfig::int('tabula.row_triggers.run_history_retention_days', 30, 1) * 86400;
    }

    private function runsKey(string $tableName, ?string $tenantScope): string
    {
        return $this->prefix.':runs:'.hash('sha256', implode("\0", [$tableName, $tenantScope ?? '']));
    }

    private function dedupKey(string $dedupHash): string
    {
        return $this->prefix.':dedup:'.hash('sha256', $dedupHash);
    }

    private function failureKey(string $tableName, string $triggerKey, ?string $tenantScope): string
    {
        return $this->prefix.':failures:'.hash('sha256', implode("\0", [$tableName, $triggerKey, $tenantScope ?? '']));
    }

    private function pausedKey(string $tableName, string $triggerKey, ?string $tenantScope): string
    {
        return $this->prefix.':paused:'.hash('sha256', implode("\0", [$tableName, $triggerKey, $tenantScope ?? '']));
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function withLock(string $key, callable $callback): mixed
    {
        $store = $this->cache()->getStore();

        if ($store instanceof LockProvider) {
            /** @var TReturn */
            return $store->lock("{$key}:lock", 5)->block(3, $callback);
        }

        return $callback();
    }
}

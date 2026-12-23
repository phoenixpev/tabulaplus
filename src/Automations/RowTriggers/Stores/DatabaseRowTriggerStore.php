<?php

declare(strict_types=1);

namespace Tabula\Automations\RowTriggers\Stores;

use Carbon\CarbonImmutable;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tabula\AbstractTable;
use Tabula\Automations\RowTriggers\RowTriggerRunRecord;
use Tabula\Contracts\RowTriggerStore;
use Tabula\Support\ContainerConfig;
use Throwable;

/**
 * Database-backed RowTriggerStore targeting the optional tabula_trigger_runs migration table,
 * pairing durable run history and deduplication queries with cache-locked circuit-breaker state.
 */
final class DatabaseRowTriggerStore implements RowTriggerStore
{
    public function __construct(
        private readonly ?string $connection = null,
        private readonly string $runsTable = 'tabula_trigger_runs',
        private readonly ?string $cacheStore = null,
        private readonly string $cachePrefix = 'tabula:row_triggers:db',
    ) {}

    public function isServerBacked(): bool
    {
        return true;
    }

    public function recordRun(RowTriggerRunRecord $record): void
    {
        $this->db()->table($this->runsTable)->insert([
            'id' => $record->id !== '' ? $record->id : (string) Str::ulid(),
            'table_name' => $record->tableName,
            'table_class' => $record->tableClass,
            'trigger_key' => $record->triggerKey,
            'tenant_scope' => $record->tenantScope,
            'row_id' => $record->rowId,
            'event' => $record->event,
            'dedup_hash' => $record->dedupHash,
            'outcome' => $record->outcome,
            'depth' => max(0, min(255, $record->depth)),
            'actions_executed' => $record->actionsExecuted !== []
                ? json_encode($record->actionsExecuted, JSON_THROW_ON_ERROR)
                : null,
            'error' => $record->error,
            'executed_at' => $record->executedAt->utc()->toDateTimeString(),
        ]);
    }

    public function recentRuns(string $tableName, ?string $triggerKey = null, ?string $tenantScope = null, int $limit = 20): array
    {
        $query = $this->db()->table($this->runsTable)
            ->where('table_name', $tableName);

        $this->applyTenantScope($query, $tenantScope);

        if ($triggerKey !== null && $triggerKey !== '') {
            $query->where('trigger_key', $triggerKey);
        }

        $rows = $query
            ->orderByDesc('executed_at')
            ->orderByDesc('id')
            ->limit(max(1, $limit))
            ->get();

        $runs = [];
        foreach ($rows as $row) {
            $runs[] = $this->hydrateRun($row);
        }

        return $runs;
    }

    public function wasDedupedSince(string $dedupHash, CarbonImmutable $since): bool
    {
        if ($dedupHash === '') {
            return false;
        }

        return $this->db()->table($this->runsTable)
            ->where('dedup_hash', $dedupHash)
            ->where('outcome', 'executed')
            ->where('executed_at', '>=', $since->utc()->toDateTimeString())
            ->exists();
    }

    public function incrementConsecutiveFailures(string $tableName, string $triggerKey, ?string $tenantScope = null): int
    {
        $cache = $this->resolveCache('increment_failures', $tableName, $triggerKey, $tenantScope);

        if ($cache !== null) {
            $key = $this->failureKey($tableName, $triggerKey, $tenantScope);

            return $this->withLock($cache, $key, function () use ($cache, $key, $tableName, $triggerKey, $tenantScope): int {
                $cached = $cache->get($key);
                $baseline = is_numeric($cached)
                    ? (int) $cached
                    : $this->countConsecutiveFailuresFromDb($tableName, $triggerKey, $tenantScope);
                $next = $baseline + 1;
                $cache->forever($key, $next);

                return $next;
            });
        }

        return $this->countConsecutiveFailuresFromDb($tableName, $triggerKey, $tenantScope) + 1;
    }

    public function resetConsecutiveFailures(string $tableName, string $triggerKey, ?string $tenantScope = null): void
    {
        $cache = $this->resolveCache('reset_failures', $tableName, $triggerKey, $tenantScope);
        $cache?->forever($this->failureKey($tableName, $triggerKey, $tenantScope), 0);
    }

    public function pauseTrigger(string $tableName, string $triggerKey, string $reason, CarbonImmutable $pausedAt, ?string $tenantScope = null): void
    {
        $cache = $this->resolveCache('pause', $tableName, $triggerKey, $tenantScope);
        $cache?->forever($this->pausedKey($tableName, $triggerKey, $tenantScope), [
            'reason' => $reason,
            'paused_at' => $pausedAt->utc()->toIso8601ZuluString(),
        ]);
    }

    public function isPaused(string $tableName, string $triggerKey, ?string $tenantScope = null): bool
    {
        $cache = $this->resolveCache('is_paused', $tableName, $triggerKey, $tenantScope);

        return $cache !== null && is_array($cache->get($this->pausedKey($tableName, $triggerKey, $tenantScope)));
    }

    public function pausedReason(string $tableName, string $triggerKey, ?string $tenantScope = null): ?string
    {
        $cache = $this->resolveCache('paused_reason', $tableName, $triggerKey, $tenantScope);
        if ($cache === null) {
            return null;
        }

        $state = $cache->get($this->pausedKey($tableName, $triggerKey, $tenantScope));

        return is_array($state) && is_string($state['reason'] ?? null) ? $state['reason'] : null;
    }

    public function resumeTrigger(string $tableName, string $triggerKey, ?string $tenantScope = null): void
    {
        $cache = $this->resolveCache('resume', $tableName, $triggerKey, $tenantScope);
        if ($cache === null) {
            return;
        }

        $cache->forget($this->pausedKey($tableName, $triggerKey, $tenantScope));
        $cache->forever($this->failureKey($tableName, $triggerKey, $tenantScope), 0);
    }

    public function pruneRuns(CarbonImmutable $olderThan): int
    {
        if (! Schema::connection($this->connection)->hasTable($this->runsTable)) {
            return 0;
        }

        return $this->db()->table($this->runsTable)
            ->where('executed_at', '<', $olderThan->utc()->toDateTimeString())
            ->delete();
    }

    private function resolveCache(
        string $operation,
        string $tableName,
        string $triggerKey,
        ?string $tenantScope,
    ): ?CacheRepository {
        try {
            $cache = ContainerConfig::optionalCacheStore($this->cacheStore, 'tabula.row_triggers.cache_store');
        } catch (Throwable $e) {
            $this->logMissingCache($operation, $tableName, $triggerKey, $tenantScope, $e->getMessage());

            return null;
        }

        if ($cache === null) {
            $this->logMissingCache($operation, $tableName, $triggerKey, $tenantScope, 'Cache binding is unavailable.');
        }

        return $cache;
    }

    private function logMissingCache(
        string $operation,
        string $tableName,
        string $triggerKey,
        ?string $tenantScope,
        string $reason,
    ): void {
        $container = Container::getInstance();

        if (! $container->bound('log')) {
            return;
        }

        $logger = $container->make('log');

        if (is_object($logger) && method_exists($logger, 'warning')) {
            $logger->warning('Tabula DatabaseRowTriggerStore cache store unavailable; circuit-breaker state cannot be persisted or read.', [
                'operation' => $operation,
                'table_name' => $tableName,
                'trigger_key' => $triggerKey,
                'tenant_scope' => $tenantScope,
                'cache_store' => $this->cacheStore ?? ContainerConfig::nullableString('tabula.row_triggers.cache_store'),
                'reason' => $reason,
            ]);
        }
    }

    private function db(): ConnectionInterface
    {
        return DB::connection($this->connection);
    }

    private function applyTenantScope(Builder $query, ?string $tenantScope): void
    {
        if ($tenantScope === null) {
            $query->whereNull('tenant_scope');
        } else {
            $query->where('tenant_scope', $tenantScope);
        }
    }

    private function countConsecutiveFailuresFromDb(string $tableName, string $triggerKey, ?string $tenantScope): int
    {
        if (! Schema::connection($this->connection)->hasTable($this->runsTable)) {
            return 0;
        }

        $query = $this->db()->table($this->runsTable)
            ->where('table_name', $tableName)
            ->where('trigger_key', $triggerKey);
        $this->applyTenantScope($query, $tenantScope);

        $outcomes = $query
            ->orderByDesc('executed_at')
            ->orderByDesc('id')
            ->limit(20)
            ->pluck('outcome');

        $count = 0;
        foreach ($outcomes as $outcome) {
            if ($outcome === 'failed') {
                $count++;

                continue;
            }

            if ($outcome === 'executed') {
                break;
            }
        }

        return $count;
    }

    private function hydrateRun(object $row): RowTriggerRunRecord
    {
        /** @var class-string<AbstractTable> $tableClass */
        $tableClass = (string) $row->table_class;
        $actions = [];

        if (is_string($row->actions_executed ?? null) && $row->actions_executed !== '') {
            $decoded = json_decode($row->actions_executed, true);
            if (is_array($decoded)) {
                /** @var list<array<string, mixed>> $actions */
                $actions = array_values(array_filter($decoded, 'is_array'));
            }
        }

        $executedAt = is_string($row->executed_at ?? null) && $row->executed_at !== ''
            ? CarbonImmutable::parse($row->executed_at, 'UTC')
            : CarbonImmutable::now('UTC');

        return new RowTriggerRunRecord(
            id: (string) $row->id,
            tableName: (string) $row->table_name,
            tableClass: $tableClass,
            triggerKey: (string) $row->trigger_key,
            tenantScope: is_string($row->tenant_scope ?? null) ? $row->tenant_scope : null,
            rowId: (string) $row->row_id,
            event: (string) $row->event,
            dedupHash: is_string($row->dedup_hash ?? null) ? $row->dedup_hash : null,
            outcome: (string) $row->outcome,
            depth: (int) ($row->depth ?? 0),
            actionsExecuted: $actions,
            error: is_string($row->error ?? null) ? $row->error : null,
            executedAt: $executedAt,
        );
    }

    private function failureKey(string $tableName, string $triggerKey, ?string $tenantScope): string
    {
        return $this->cachePrefix.':failures:'.hash('sha256', implode("\0", [$tableName, $triggerKey, $tenantScope ?? '']));
    }

    private function pausedKey(string $tableName, string $triggerKey, ?string $tenantScope): string
    {
        return $this->cachePrefix.':paused:'.hash('sha256', implode("\0", [$tableName, $triggerKey, $tenantScope ?? '']));
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function withLock(CacheRepository $cache, string $key, callable $callback): mixed
    {
        $store = $cache->getStore();

        if ($store instanceof LockProvider) {
            /** @var TReturn */
            return $store->lock("{$key}:lock", 5)->block(3, $callback);
        }

        return $callback();
    }
}

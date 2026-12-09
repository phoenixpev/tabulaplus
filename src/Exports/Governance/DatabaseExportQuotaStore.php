<?php

declare(strict_types=1);

namespace Tabula\Exports\Governance;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tabula\Contracts\ExportQuotaStore;
use Tabula\Enums\QuotaScope;
use Tabula\Support\ContainerConfig;

/**
 * Transactional database-backed ExportQuotaStore using tabula_export_quota_events.
 */
final class DatabaseExportQuotaStore implements ExportQuotaStore
{
    public function __construct(
        private readonly ?string $connection = null,
        private readonly string $table = 'tabula_export_quota_events',
        private readonly ?string $cacheStore = null,
    ) {}

    public function reserve(
        string $exportId,
        string $tableName,
        string $actorId,
        ?string $tenantScope,
        int $rowCount,
        array $rules,
    ): QuotaDecision {
        if ($rules === []) {
            return new QuotaDecision(allowed: true);
        }

        [$actorMaxWindow, $tenantMaxWindow, $maxWindow] = $this->resolveScopeMaxWindows($rules);
        $hasActorRules = $actorMaxWindow > 0;
        $hasTenantRules = $tenantMaxWindow > 0;
        $tenantBucketId = $this->bucketId(QuotaScope::Tenant, $tenantScope ?? '__default__');
        $actorBucketId = $this->bucketId(QuotaScope::Actor, $actorId);
        $usePostgresAdvisoryLocks = $this->db()->getDriverName() === 'pgsql';

        /** @var list<Lock> $acquiredLocks */
        $acquiredLocks = [];

        try {
            if (! $usePostgresAdvisoryLocks) {
                $cache = ContainerConfig::optionalCacheStore($this->cacheStore, 'tabula.exports.governance.quota_cache_store');
                $store = $cache?->getStore();

                if ($store instanceof LockProvider) {
                    if ($hasTenantRules) {
                        $lock = $store->lock("tabula:export:quota:lock:{$tenantBucketId}", 10);
                        $lock->block(5);
                        $acquiredLocks[] = $lock;
                    }

                    if ($hasActorRules) {
                        $lock = $store->lock("tabula:export:quota:lock:{$actorBucketId}", 10);
                        $lock->block(5);
                        $acquiredLocks[] = $lock;
                    }
                }
            }

            return $this->db()->transaction(function () use (
                $exportId,
                $tableName,
                $actorId,
                $tenantScope,
                $rowCount,
                $rules,
                $maxWindow,
                $hasActorRules,
                $hasTenantRules,
                $actorMaxWindow,
                $tenantMaxWindow,
                $tenantBucketId,
                $actorBucketId,
                $usePostgresAdvisoryLocks,
            ): QuotaDecision {
                if ($usePostgresAdvisoryLocks) {
                    if ($hasTenantRules) {
                        $this->acquirePostgresAdvisoryLock("tenant:{$tenantBucketId}");
                    }

                    if ($hasActorRules) {
                        $this->acquirePostgresAdvisoryLock("actor:{$actorBucketId}");
                    }
                }

                $now = CarbonImmutable::now('UTC');
                $nowTs = $now->getTimestamp();

                $tenantRows = $hasTenantRules
                    ? $this->fetchScopeWindowRows(
                        scope: QuotaScope::Tenant,
                        actorId: $actorId,
                        tenantScope: $tenantScope,
                        cutoff: $now->subSeconds($tenantMaxWindow)->toDateTimeString(),
                        lockForUpdate: true,
                    )
                    : [];

                $actorRows = $hasActorRules
                    ? $this->fetchScopeWindowRows(
                        scope: QuotaScope::Actor,
                        actorId: $actorId,
                        tenantScope: $tenantScope,
                        cutoff: $now->subSeconds($actorMaxWindow)->toDateTimeString(),
                        lockForUpdate: true,
                    )
                    : [];

                foreach ($rules as $rule) {
                    $rows = $rule->scope === QuotaScope::Actor ? $actorRows : $tenantRows;
                    [$used, $earliestTs] = $this->evaluateRuleUsage($rule, $rows, $nowTs);
                    $requested = $rule->incrementFor($rowCount);

                    if (($used + $requested) > $rule->limit) {
                        $resetTs = ($earliestTs ?? $nowTs) + $rule->windowSeconds;
                        $retryAfter = max(1, $resetTs - $nowTs);

                        return new QuotaDecision(
                            allowed: false,
                            violatedRule: $rule,
                            retryAfterSeconds: $retryAfter,
                            used: $used,
                            remaining: max(0, $rule->limit - $used),
                            requested: $requested,
                            resetAt: CarbonImmutable::createFromTimestampUTC($resetTs)->toIso8601ZuluString(),
                        );
                    }
                }

                $nowStr = $now->toDateTimeString();
                $this->db()->table($this->table)->insert([
                    'id' => $exportId,
                    'table_name' => $tableName,
                    'actor_id' => $actorId,
                    'tenant_scope' => $tenantScope,
                    'row_count' => max(0, $rowCount),
                    'status' => 'reserved',
                    'expires_at' => $now->addSeconds($maxWindow)->toDateTimeString(),
                    'created_at' => $nowStr,
                    'updated_at' => $nowStr,
                ]);

                return new QuotaDecision(allowed: true);
            });
        } finally {
            foreach (array_reverse($acquiredLocks) as $lock) {
                $lock->release();
            }
        }
    }

    public function commit(string $exportId, ?int $actualRowCount = null): void
    {
        $payload = [
            'status' => 'committed',
            'updated_at' => CarbonImmutable::now('UTC')->toDateTimeString(),
        ];

        if ($actualRowCount !== null) {
            $payload['row_count'] = max(0, $actualRowCount);
        }

        $this->db()->table($this->table)
            ->where('id', $exportId)
            ->where('status', '!=', 'released')
            ->update($payload);
    }

    public function release(string $exportId): void
    {
        $this->db()->table($this->table)
            ->where('id', $exportId)
            ->where('status', '!=', 'released')
            ->update([
                'status' => 'released',
                'updated_at' => CarbonImmutable::now('UTC')->toDateTimeString(),
            ]);
    }

    public function snapshot(string $actorId, ?string $tenantScope, array $rules): QuotaSnapshot
    {
        if ($rules === []) {
            return new QuotaSnapshot([]);
        }

        [$actorMaxWindow, $tenantMaxWindow] = $this->resolveScopeMaxWindows($rules);

        $now = CarbonImmutable::now('UTC');
        $nowTs = $now->getTimestamp();

        $tenantRows = $tenantMaxWindow > 0
            ? $this->fetchScopeWindowRows(
                scope: QuotaScope::Tenant,
                actorId: $actorId,
                tenantScope: $tenantScope,
                cutoff: $now->subSeconds($tenantMaxWindow)->toDateTimeString(),
                lockForUpdate: false,
            )
            : [];

        $actorRows = $actorMaxWindow > 0
            ? $this->fetchScopeWindowRows(
                scope: QuotaScope::Actor,
                actorId: $actorId,
                tenantScope: $tenantScope,
                cutoff: $now->subSeconds($actorMaxWindow)->toDateTimeString(),
                lockForUpdate: false,
            )
            : [];

        $buckets = [];

        foreach ($rules as $rule) {
            $rows = $rule->scope === QuotaScope::Actor ? $actorRows : $tenantRows;
            [$used, $earliestTs] = $this->evaluateRuleUsage($rule, $rows, $nowTs);
            $resetTs = ($earliestTs ?? $nowTs) + $rule->windowSeconds;

            /** @var 'rows'|'jobs' $metric */
            $metric = $rule->metric;
            $buckets[] = [
                'scope' => $rule->scope->value,
                'metric' => $metric,
                'window_seconds' => $rule->windowSeconds,
                'limit' => $rule->limit,
                'used' => $used,
                'remaining' => max(0, $rule->limit - $used),
                'reset_at' => CarbonImmutable::createFromTimestampUTC($resetTs)->toIso8601ZuluString(),
            ];
        }

        return new QuotaSnapshot($buckets);
    }

    public function pruneExpired(): int
    {
        if (! Schema::connection($this->connection)->hasTable($this->table)) {
            return 0;
        }

        return $this->db()->table($this->table)
            ->where('expires_at', '<=', CarbonImmutable::now('UTC')->toDateTimeString())
            ->delete();
    }

    /**
     * @param  list<QuotaRule>  $rules
     * @return array{0: int, 1: int, 2: int}
     */
    private function resolveScopeMaxWindows(array $rules): array
    {
        $actorMaxWindow = 0;
        $tenantMaxWindow = 0;
        $maxWindow = 60;

        foreach ($rules as $rule) {
            if ($rule->scope === QuotaScope::Actor) {
                $actorMaxWindow = max($actorMaxWindow, $rule->windowSeconds);
            } else {
                $tenantMaxWindow = max($tenantMaxWindow, $rule->windowSeconds);
            }

            $maxWindow = max($maxWindow, $rule->windowSeconds);
        }

        return [$actorMaxWindow, $tenantMaxWindow, $maxWindow];
    }

    /**
     * @return list<array{row_count: int, created_at_ts: int}>
     */
    private function fetchScopeWindowRows(
        QuotaScope $scope,
        string $actorId,
        ?string $tenantScope,
        string $cutoff,
        bool $lockForUpdate,
    ): array {
        $query = $this->db()->table($this->table)
            ->where('status', '!=', 'released')
            ->where('created_at', '>', $cutoff);

        if ($scope === QuotaScope::Actor) {
            $query->where('actor_id', $actorId);
        } else {
            $this->applyTenantScope($query, $tenantScope);
        }

        $query->select(['row_count', 'created_at'])->orderBy('created_at');

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        $entries = [];

        foreach ($query->get() as $row) {
            $createdAtTs = $row->created_at !== null
                ? CarbonImmutable::parse((string) $row->created_at, 'UTC')->getTimestamp()
                : 0;

            $entries[] = [
                'row_count' => (int) $row->row_count,
                'created_at_ts' => $createdAtTs,
            ];
        }

        return $entries;
    }

    /**
     * @param  list<array{row_count: int, created_at_ts: int}>  $rows
     * @return array{0: int, 1: ?int}
     */
    private function evaluateRuleUsage(QuotaRule $rule, array $rows, int $nowTs): array
    {
        $cutoffTs = $nowTs - $rule->windowSeconds;
        $used = 0;
        $earliestTs = null;

        foreach ($rows as $row) {
            $createdAtTs = $row['created_at_ts'];

            if ($createdAtTs <= $cutoffTs) {
                continue;
            }

            $used += $rule->metric === 'jobs' ? 1 : $row['row_count'];

            if ($earliestTs === null || $createdAtTs < $earliestTs) {
                $earliestTs = $createdAtTs;
            }
        }

        return [$used, $earliestTs];
    }

    private function acquirePostgresAdvisoryLock(string $bucketKey): void
    {
        $bytes = substr(hash('sha256', 'tabula:export:quota:'.$bucketKey, true), 0, 8);
        /** @var array{1: int} $unpacked */
        $unpacked = unpack('q', $bytes);

        $this->db()->selectOne('select pg_advisory_xact_lock(CAST(? AS BIGINT))', [$unpacked[1]]);
    }

    private function bucketId(QuotaScope $scope, string $identifier): string
    {
        return hash('sha256', $scope->value.':'.$identifier);
    }

    private function applyTenantScope(Builder $query, ?string $tenantScope): void
    {
        if ($tenantScope === null) {
            $query->whereNull('tenant_scope');
        } else {
            $query->where('tenant_scope', $tenantScope);
        }
    }

    private function db(): ConnectionInterface
    {
        return DB::connection($this->connection);
    }
}

<?php

declare(strict_types=1);

namespace Tabula\Exports\Governance;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Tabula\Contracts\ExportQuotaStore;
use Tabula\Enums\QuotaScope;
use Tabula\Support\ContainerConfig;

/**
 * Lock-protected cache-backed ExportQuotaStore requiring zero database migrations.
 */
final class CacheExportQuotaStore implements ExportQuotaStore
{
    private const string BUCKET_INDEX_KEY = 'tabula:export:quota:buckets';

    private const string BUCKET_PREFIX = 'tabula:export:quota:bucket:';

    private const string RESERVATION_PREFIX = 'tabula:export:quota:res:';

    public function __construct(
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

        $actorBucketId = $this->bucketId(QuotaScope::Actor, $actorId);
        $tenantBucketId = $this->bucketId(QuotaScope::Tenant, $tenantScope ?? '__default__');

        $hasActorRules = false;
        $hasTenantRules = false;
        $maxWindow = 60;

        foreach ($rules as $rule) {
            if ($rule->scope === QuotaScope::Actor) {
                $hasActorRules = true;
            } else {
                $hasTenantRules = true;
            }

            if ($rule->windowSeconds > $maxWindow) {
                $maxWindow = $rule->windowSeconds;
            }
        }

        $cache = $this->cache();
        $locks = [];
        $store = $cache->getStore();

        if ($store instanceof LockProvider) {
            if ($hasTenantRules) {
                $locks[] = $store->lock("tabula:export:quota:lock:{$tenantBucketId}", 10);
            }

            if ($hasActorRules) {
                $locks[] = $store->lock("tabula:export:quota:lock:{$actorBucketId}", 10);
            }
        }

        foreach ($locks as $lock) {
            $lock->block(5);
        }

        try {
            $now = CarbonImmutable::now('UTC');
            $nowTs = $now->getTimestamp();

            $actorEvents = $hasActorRules ? $this->readActiveEvents($cache, $actorBucketId, $nowTs) : [];
            $tenantEvents = $hasTenantRules ? $this->readActiveEvents($cache, $tenantBucketId, $nowTs) : [];

            foreach ($rules as $rule) {
                $events = $rule->scope === QuotaScope::Actor ? $actorEvents : $tenantEvents;
                $cutoffTs = $nowTs - $rule->windowSeconds;
                $used = 0;
                $earliestTs = null;

                foreach ($events as $event) {
                    if ($event['created_at'] <= $cutoffTs) {
                        continue;
                    }

                    $used += $rule->metric === 'jobs' ? 1 : $event['rows'];

                    if ($earliestTs === null || $event['created_at'] < $earliestTs) {
                        $earliestTs = $event['created_at'];
                    }
                }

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

            $expiresAtTs = $nowTs + $maxWindow;
            $newEvent = [
                'id' => $exportId,
                'rows' => max(0, $rowCount),
                'status' => 'reserved',
                'created_at' => $nowTs,
                'expires_at' => $expiresAtTs,
            ];

            $ttlSeconds = max(60, $maxWindow);
            $touchedBuckets = [];

            if ($hasActorRules) {
                $actorEvents[] = $newEvent;
                $this->writeEvents($cache, $actorBucketId, $actorEvents, $ttlSeconds);
                $touchedBuckets['actor_bucket'] = $actorBucketId;
            }

            if ($hasTenantRules) {
                $tenantEvents[] = $newEvent;
                $this->writeEvents($cache, $tenantBucketId, $tenantEvents, $ttlSeconds);
                $touchedBuckets['tenant_bucket'] = $tenantBucketId;
            }

            $cache->put(self::RESERVATION_PREFIX.$exportId, [
                ...$touchedBuckets,
                'expires_at' => $expiresAtTs,
            ], $ttlSeconds);

            $this->registerBucketsInIndex($cache, array_values($touchedBuckets), $expiresAtTs);

            return new QuotaDecision(allowed: true);
        } finally {
            foreach (array_reverse($locks) as $lock) {
                $lock->release();
            }
        }
    }

    public function commit(string $exportId, ?int $actualRowCount = null): void
    {
        $cache = $this->cache();
        $res = $cache->get(self::RESERVATION_PREFIX.$exportId);

        if (! is_array($res)) {
            return;
        }

        $nowTs = CarbonImmutable::now('UTC')->getTimestamp();

        foreach (['actor_bucket', 'tenant_bucket'] as $key) {
            $bucketId = $res[$key] ?? null;

            if (! is_string($bucketId) || $bucketId === '') {
                continue;
            }

            $this->withBucketLock($cache, $bucketId, function () use ($cache, $bucketId, $exportId, $actualRowCount, $nowTs): void {
                $events = $this->readActiveEvents($cache, $bucketId, $nowTs);
                $changed = false;
                $maxExp = $nowTs + 60;

                foreach ($events as &$event) {
                    if ($event['expires_at'] > $maxExp) {
                        $maxExp = $event['expires_at'];
                    }

                    if ($event['id'] === $exportId) {
                        $event['status'] = 'committed';

                        if ($actualRowCount !== null) {
                            $event['rows'] = max(0, $actualRowCount);
                        }

                        $changed = true;
                    }
                }
                unset($event);

                if ($changed) {
                    $this->writeEvents($cache, $bucketId, $events, max(60, $maxExp - $nowTs));
                }
            });
        }
    }

    public function release(string $exportId): void
    {
        $cache = $this->cache();
        $res = $cache->get(self::RESERVATION_PREFIX.$exportId);

        if (! is_array($res)) {
            return;
        }

        $nowTs = CarbonImmutable::now('UTC')->getTimestamp();

        foreach (['actor_bucket', 'tenant_bucket'] as $key) {
            $bucketId = $res[$key] ?? null;

            if (! is_string($bucketId) || $bucketId === '') {
                continue;
            }

            $this->withBucketLock($cache, $bucketId, function () use ($cache, $bucketId, $exportId, $nowTs): void {
                $events = $this->readActiveEvents($cache, $bucketId, $nowTs);
                $filtered = [];
                $maxExp = $nowTs + 60;

                foreach ($events as $event) {
                    if ($event['id'] === $exportId) {
                        continue;
                    }

                    if ($event['expires_at'] > $maxExp) {
                        $maxExp = $event['expires_at'];
                    }

                    $filtered[] = $event;
                }

                $this->writeEvents($cache, $bucketId, $filtered, max(60, $maxExp - $nowTs));
            });
        }

        $cache->forget(self::RESERVATION_PREFIX.$exportId);
    }

    public function snapshot(string $actorId, ?string $tenantScope, array $rules): QuotaSnapshot
    {
        if ($rules === []) {
            return new QuotaSnapshot([]);
        }

        $cache = $this->cache();
        $nowTs = CarbonImmutable::now('UTC')->getTimestamp();
        $actorBucketId = $this->bucketId(QuotaScope::Actor, $actorId);
        $tenantBucketId = $this->bucketId(QuotaScope::Tenant, $tenantScope ?? '__default__');

        $actorEvents = null;
        $tenantEvents = null;
        $buckets = [];

        foreach ($rules as $rule) {
            if ($rule->scope === QuotaScope::Actor) {
                $actorEvents ??= $this->readActiveEvents($cache, $actorBucketId, $nowTs);
                $events = $actorEvents;
            } else {
                $tenantEvents ??= $this->readActiveEvents($cache, $tenantBucketId, $nowTs);
                $events = $tenantEvents;
            }

            $cutoffTs = $nowTs - $rule->windowSeconds;
            $used = 0;
            $earliestTs = null;

            foreach ($events as $event) {
                if ($event['created_at'] <= $cutoffTs) {
                    continue;
                }

                $used += $rule->metric === 'jobs' ? 1 : $event['rows'];

                if ($earliestTs === null || $event['created_at'] < $earliestTs) {
                    $earliestTs = $event['created_at'];
                }
            }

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
        $cache = $this->cache();
        $index = $cache->get(self::BUCKET_INDEX_KEY);

        if (! is_array($index) || $index === []) {
            return 0;
        }

        $nowTs = CarbonImmutable::now('UTC')->getTimestamp();
        $pruned = 0;
        $remaining = [];

        foreach ($index as $bucketId => $maxExpTs) {
            $bucketStr = (string) $bucketId;

            $this->withBucketLock($cache, $bucketStr, function () use ($cache, $bucketStr, $nowTs, &$pruned, &$remaining): void {
                $raw = $cache->get(self::BUCKET_PREFIX.$bucketStr);

                if (! is_array($raw)) {
                    return;
                }

                $kept = [];
                $newMaxExp = 0;

                foreach ($raw as $entry) {
                    if (! is_array($entry)) {
                        continue;
                    }

                    $exp = (int) ($entry['expires_at'] ?? 0);

                    if ($exp <= $nowTs) {
                        $pruned++;
                        $id = (string) ($entry['id'] ?? '');

                        if ($id !== '') {
                            $cache->forget(self::RESERVATION_PREFIX.$id);
                        }

                        continue;
                    }

                    $kept[] = $entry;

                    if ($exp > $newMaxExp) {
                        $newMaxExp = $exp;
                    }
                }

                if ($kept === []) {
                    $cache->forget(self::BUCKET_PREFIX.$bucketStr);
                } else {
                    $cache->put(self::BUCKET_PREFIX.$bucketStr, $kept, max(60, $newMaxExp - $nowTs));
                    $remaining[$bucketStr] = $newMaxExp;
                }
            });
        }

        $cache->forever(self::BUCKET_INDEX_KEY, $remaining);

        return $pruned;
    }

    /**
     * @return list<array{id: string, rows: int, status: string, created_at: int, expires_at: int}>
     */
    private function readActiveEvents(CacheRepository $cache, string $bucketId, int $nowTs): array
    {
        $raw = $cache->get(self::BUCKET_PREFIX.$bucketId);

        if (! is_array($raw)) {
            return [];
        }

        $active = [];

        foreach ($raw as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $exp = (int) ($entry['expires_at'] ?? 0);

            if ($exp <= $nowTs) {
                continue;
            }

            $active[] = [
                'id' => (string) ($entry['id'] ?? ''),
                'rows' => (int) ($entry['rows'] ?? 0),
                'status' => (string) ($entry['status'] ?? 'reserved'),
                'created_at' => (int) ($entry['created_at'] ?? $nowTs),
                'expires_at' => $exp,
            ];
        }

        return $active;
    }

    /**
     * @param  list<array{id: string, rows: int, status: string, created_at: int, expires_at: int}>  $events
     */
    private function writeEvents(CacheRepository $cache, string $bucketId, array $events, int $ttlSeconds): void
    {
        if ($events === []) {
            $cache->forget(self::BUCKET_PREFIX.$bucketId);

            return;
        }

        $cache->put(self::BUCKET_PREFIX.$bucketId, $events, max(60, $ttlSeconds));
    }

    /**
     * @param  list<string>  $bucketIds
     */
    private function registerBucketsInIndex(CacheRepository $cache, array $bucketIds, int $expiresAtTs): void
    {
        if ($bucketIds === []) {
            return;
        }

        $raw = $cache->get(self::BUCKET_INDEX_KEY);
        $index = is_array($raw) ? $raw : [];

        foreach ($bucketIds as $bucketId) {
            $current = (int) ($index[$bucketId] ?? 0);
            $index[$bucketId] = max($current, $expiresAtTs);
        }

        $cache->forever(self::BUCKET_INDEX_KEY, $index);
    }

    private function withBucketLock(CacheRepository $cache, string $bucketId, callable $callback): void
    {
        $store = $cache->getStore();

        if ($store instanceof LockProvider) {
            $store->lock("tabula:export:quota:lock:{$bucketId}", 10)->block(5, $callback);

            return;
        }

        $callback();
    }

    private function bucketId(QuotaScope $scope, string $identifier): string
    {
        return hash('sha256', $scope->value.':'.$identifier);
    }

    private function cache(): CacheRepository
    {
        return ContainerConfig::cacheStore($this->cacheStore, 'tabula.exports.governance.quota_cache_store');
    }
}

<?php

declare(strict_types=1);

namespace Tabula\Feeds\Stores;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Tabula\Contracts\FeedTokenStore;
use Tabula\Feeds\DTO\FeedTokenRecord;
use Tabula\Support\ContainerConfig;

/**
 * Zero-migration cache-backed FeedTokenStore (default driver) with deterministic index pruning.
 */
final class CacheFeedTokenStore implements FeedTokenStore
{
    public function __construct(
        private readonly ?string $cacheStore = null,
        private readonly string $prefix = 'tabula:feeds',
        private readonly int $pruneAfterDays = 30,
    ) {}

    public function isServerBacked(): bool
    {
        return true;
    }

    public function create(FeedTokenRecord $record): FeedTokenRecord
    {
        $now = CarbonImmutable::now('UTC');
        $persisted = new FeedTokenRecord(
            id: $record->id,
            tableName: $record->tableName,
            tableClass: $record->tableClass,
            routeNamePrefix: $record->routeNamePrefix,
            routeParams: $record->routeParams,
            tenantScope: $record->tenantScope,
            ownerId: $record->ownerId,
            name: $record->name,
            format: $record->format,
            tokenHash: $record->tokenHash,
            tokenPrefix: $record->tokenPrefix,
            queryState: $record->queryState,
            columns: $record->columns,
            maxRows: $record->maxRows,
            expiresAt: $record->expiresAt->utc(),
            revokedAt: $record->revokedAt?->utc(),
            lastAccessedAt: $record->lastAccessedAt?->utc(),
            accessCount: $record->accessCount,
            createdAt: $record->createdAt?->utc() ?? $now,
            updatedAt: $record->updatedAt?->utc() ?? $now,
        );

        $ownerKey = $this->ownerHash($persisted->tableName, $persisted->ownerId, $persisted->tenantScope);
        $ttl = $this->retentionTtlSeconds($persisted, $now);

        $this->withLock(function () use ($persisted, $ownerKey, $ttl): void {
            $cache = $this->cache();
            $cache->put($this->recordKey($persisted->id), $persisted->toArray(), $ttl);
            $cache->put($this->hashKey($persisted->tokenHash), $persisted->id, $ttl);

            $ownerIds = $cache->get($this->ownerKey($ownerKey));
            $ids = is_array($ownerIds) ? array_values(array_map('strval', $ownerIds)) : [];
            if (! in_array($persisted->id, $ids, true)) {
                $ids[] = $persisted->id;
            }
            $cache->forever($this->ownerKey($ownerKey), $ids);

            $index = $this->readIndex($cache);
            $index[$persisted->id] = [
                'hash' => $persisted->tokenHash,
                'owner_key' => $ownerKey,
                'expires_at' => $persisted->expiresAt->utc()->toIso8601ZuluString(),
                'revoked_at' => $persisted->revokedAt?->utc()->toIso8601ZuluString(),
            ];
            $cache->forever($this->indexKey(), $index);
        });

        return $persisted;
    }

    public function findById(string $id): ?FeedTokenRecord
    {
        $raw = $this->cache()->get($this->recordKey($id));

        return is_array($raw) ? FeedTokenRecord::fromArray($raw) : null;
    }

    public function findByTokenHash(string $tokenHash): ?FeedTokenRecord
    {
        $id = $this->cache()->get($this->hashKey($tokenHash));

        if (! is_string($id) || $id === '') {
            return null;
        }

        return $this->findById($id);
    }

    public function listForOwner(string $tableName, string $ownerId, ?string $tenantScope): array
    {
        $cache = $this->cache();
        $ownerKey = $this->ownerHash($tableName, $ownerId, $tenantScope);
        $rawIds = $cache->get($this->ownerKey($ownerKey));

        if (! is_array($rawIds) || $rawIds === []) {
            return [];
        }

        $records = [];
        foreach ($rawIds as $id) {
            if (! is_string($id) || $id === '') {
                continue;
            }

            $record = $this->findById($id);
            if ($record !== null
                && $record->tableName === $tableName
                && $record->ownerId === $ownerId
                && $record->tenantScope === $tenantScope) {
                $records[] = $record;
            }
        }

        usort($records, static function (FeedTokenRecord $a, FeedTokenRecord $b): int {
            $timeCmp = ($b->createdAt?->getTimestamp() ?? 0) <=> ($a->createdAt?->getTimestamp() ?? 0);

            return $timeCmp !== 0 ? $timeCmp : strcmp($b->id, $a->id);
        });

        return $records;
    }

    public function countActiveForOwner(string $tableName, string $ownerId, ?string $tenantScope): int
    {
        $now = CarbonImmutable::now('UTC');
        $count = 0;

        foreach ($this->listForOwner($tableName, $ownerId, $tenantScope) as $record) {
            if ($record->isActive($now)) {
                $count++;
            }
        }

        return $count;
    }

    public function revoke(
        string $id,
        string $tableName,
        string $ownerId,
        ?string $tenantScope,
        CarbonImmutable $revokedAt,
    ): ?FeedTokenRecord {
        /** @var FeedTokenRecord|null */
        return $this->withLock(fn (): ?FeedTokenRecord => $this->withLock(function () use ($id, $tableName, $ownerId, $tenantScope, $revokedAt): ?FeedTokenRecord {
            $record = $this->findById($id);

            if ($record === null
                || $record->tableName !== $tableName
                || $record->ownerId !== $ownerId
                || $record->tenantScope !== $tenantScope) {
                return null;
            }

            if ($record->isRevoked()) {
                return $record;
            }

            $updated = $record->withRevoked($revokedAt);
            $cache = $this->cache();
            $ttl = $this->retentionTtlSeconds($updated, CarbonImmutable::now('UTC'));

            $cache->put($this->recordKey($updated->id), $updated->toArray(), $ttl);
            $cache->put($this->hashKey($updated->tokenHash), $updated->id, $ttl);

            $index = $this->readIndex($cache);
            if (isset($index[$updated->id])) {
                $index[$updated->id]['revoked_at'] = $updated->revokedAt?->utc()->toIso8601ZuluString();
                $cache->forever($this->indexKey(), $index);
            }

            return $updated;
        }, $this->recordLockKey($id)));
    }

    public function recordAccess(string $id, CarbonImmutable $accessedAt): void
    {
        $this->withLock(function () use ($id, $accessedAt): void {
            $record = $this->findById($id);
            if ($record === null) {
                return;
            }

            $updated = $record->withAccess($accessedAt);
            $ttl = $this->retentionTtlSeconds($updated, CarbonImmutable::now('UTC'));
            $this->cache()->put($this->recordKey($updated->id), $updated->toArray(), $ttl);
        }, $this->recordLockKey($id));
    }

    public function pruneExpired(CarbonImmutable $cutoff): int
    {
        $utcCutoff = $cutoff->utc();

        /** @var int */
        return $this->withLock(function () use ($utcCutoff): int {
            $cache = $this->cache();
            $index = $this->readIndex($cache);

            if ($index === []) {
                return 0;
            }

            $remaining = [];
            $removedByOwner = [];
            $pruned = 0;

            foreach ($index as $id => $meta) {
                $expiresAt = isset($meta['expires_at']) && is_string($meta['expires_at'])
                    ? CarbonImmutable::parse($meta['expires_at'], 'UTC')
                    : null;
                $revokedAt = isset($meta['revoked_at']) && is_string($meta['revoked_at']) && $meta['revoked_at'] !== ''
                    ? CarbonImmutable::parse($meta['revoked_at'], 'UTC')
                    : null;

                $shouldPrune = ($revokedAt !== null && $revokedAt->lte($utcCutoff))
                    || ($expiresAt !== null && $expiresAt->lte($utcCutoff))
                    || $expiresAt === null;

                if ($shouldPrune) {
                    $cache->forget($this->recordKey($id));
                    if (isset($meta['hash']) && is_string($meta['hash']) && $meta['hash'] !== '') {
                        $cache->forget($this->hashKey($meta['hash']));
                    }
                    if (isset($meta['owner_key']) && is_string($meta['owner_key']) && $meta['owner_key'] !== '') {
                        $removedByOwner[$meta['owner_key']][$id] = true;
                    }
                    $pruned++;
                } else {
                    $remaining[$id] = $meta;
                }
            }

            foreach ($removedByOwner as $ownerHash => $removedSet) {
                $rawIds = $cache->get($this->ownerKey($ownerHash));
                if (! is_array($rawIds)) {
                    continue;
                }

                $filtered = [];
                foreach ($rawIds as $candidate) {
                    $candidateId = (string) $candidate;
                    if (! isset($removedSet[$candidateId])) {
                        $filtered[] = $candidateId;
                    }
                }

                if ($filtered === []) {
                    $cache->forget($this->ownerKey($ownerHash));
                } else {
                    $cache->forever($this->ownerKey($ownerHash), $filtered);
                }
            }

            $cache->forever($this->indexKey(), $remaining);

            return $pruned;
        });
    }

    private function cache(): CacheRepository
    {
        return ContainerConfig::cacheStore($this->cacheStore, 'tabula.cache.store');
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function withLock(callable $callback, ?string $lockKey = null): mixed
    {
        $store = $this->cache()->getStore();

        if ($store instanceof LockProvider) {
            return $store->lock($lockKey ?? "{$this->prefix}:lock", 10)->block(5, $callback);
        }

        return $callback();
    }

    private function recordLockKey(string $id): string
    {
        return "{$this->prefix}:lock:record:{$id}";
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function readIndex(CacheRepository $cache): array
    {
        $raw = $cache->get($this->indexKey());

        return is_array($raw) ? $raw : [];
    }

    private function retentionTtlSeconds(FeedTokenRecord $record, CarbonImmutable $now): int
    {
        $graceDays = max(1, $this->pruneAfterDays);
        $retainUntil = $record->expiresAt->greaterThan($now)
            ? $record->expiresAt->addDays($graceDays)
            : $now->addDays($graceDays);

        return max(60, (int) $now->diffInSeconds($retainUntil, false));
    }

    private function ownerHash(string $tableName, string $ownerId, ?string $tenantScope): string
    {
        return hash('sha256', implode("\0", [$tableName, $tenantScope ?? '__null__', $ownerId]));
    }

    private function indexKey(): string
    {
        return "{$this->prefix}:index";
    }

    private function recordKey(string $id): string
    {
        return "{$this->prefix}:record:{$id}";
    }

    private function hashKey(string $tokenHash): string
    {
        return "{$this->prefix}:hash:{$tokenHash}";
    }

    private function ownerKey(string $ownerHash): string
    {
        return "{$this->prefix}:owner:{$ownerHash}";
    }
}

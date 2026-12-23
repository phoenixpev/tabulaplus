<?php

declare(strict_types=1);

namespace Tabula\Feeds\Stores;

use Carbon\CarbonImmutable;
use Tabula\Contracts\FeedTokenStore;
use Tabula\Feeds\DTO\FeedTokenRecord;

/**
 * In-memory FeedTokenStore for unit tests and Tabula::fakeFeeds().
 */
final class ArrayFeedTokenStore implements FeedTokenStore
{
    /** @var array<string, FeedTokenRecord> */
    private array $records = [];

    /** @var array<string, string> tokenHash => id */
    private array $hashIndex = [];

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

        $this->records[$persisted->id] = $persisted;
        $this->hashIndex[$persisted->tokenHash] = $persisted->id;

        return $persisted;
    }

    public function findById(string $id): ?FeedTokenRecord
    {
        return $this->records[$id] ?? null;
    }

    public function findByTokenHash(string $tokenHash): ?FeedTokenRecord
    {
        $id = $this->hashIndex[$tokenHash] ?? null;

        return $id !== null ? ($this->records[$id] ?? null) : null;
    }

    public function listForOwner(string $tableName, string $ownerId, ?string $tenantScope): array
    {
        $matches = [];

        foreach ($this->records as $record) {
            if ($record->tableName === $tableName
                && $record->ownerId === $ownerId
                && $record->tenantScope === $tenantScope) {
                $matches[] = $record;
            }
        }

        usort($matches, static function (FeedTokenRecord $a, FeedTokenRecord $b): int {
            $timeCmp = ($b->createdAt?->getTimestamp() ?? 0) <=> ($a->createdAt?->getTimestamp() ?? 0);

            return $timeCmp !== 0 ? $timeCmp : strcmp($b->id, $a->id);
        });

        return $matches;
    }

    public function countActiveForOwner(string $tableName, string $ownerId, ?string $tenantScope): int
    {
        $now = CarbonImmutable::now('UTC');
        $count = 0;

        foreach ($this->records as $record) {
            if ($record->tableName === $tableName
                && $record->ownerId === $ownerId
                && $record->tenantScope === $tenantScope
                && $record->isActive($now)) {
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
        $record = $this->records[$id] ?? null;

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
        $this->records[$id] = $updated;

        return $updated;
    }

    public function recordAccess(string $id, CarbonImmutable $accessedAt): void
    {
        $record = $this->records[$id] ?? null;

        if ($record === null) {
            return;
        }

        $this->records[$id] = $record->withAccess($accessedAt);
    }

    public function pruneExpired(CarbonImmutable $cutoff): int
    {
        $pruned = 0;
        $utcCutoff = $cutoff->utc();

        foreach ($this->records as $id => $record) {
            $shouldPrune = ($record->revokedAt !== null && $record->revokedAt->lte($utcCutoff))
                || $record->expiresAt->lte($utcCutoff);

            if ($shouldPrune) {
                unset($this->hashIndex[$record->tokenHash], $this->records[$id]);
                $pruned++;
            }
        }

        return $pruned;
    }

    /**
     * @return list<FeedTokenRecord>
     */
    public function all(): array
    {
        return array_values($this->records);
    }

    public function flush(): void
    {
        $this->records = [];
        $this->hashIndex = [];
    }
}

<?php

declare(strict_types=1);

namespace Tabula\Feeds\Stores;

use Carbon\CarbonImmutable;
use Tabula\Contracts\FeedTokenStore;
use Tabula\Feeds\DTO\FeedTokenRecord;

/**
 * No-op FeedTokenStore disabling live feed persistence.
 */
final class NullFeedTokenStore implements FeedTokenStore
{
    public function isServerBacked(): bool
    {
        return false;
    }

    public function create(FeedTokenRecord $record): FeedTokenRecord
    {
        return $record;
    }

    public function findById(string $id): ?FeedTokenRecord
    {
        return null;
    }

    public function findByTokenHash(string $tokenHash): ?FeedTokenRecord
    {
        return null;
    }

    public function listForOwner(string $tableName, string $ownerId, ?string $tenantScope): array
    {
        return [];
    }

    public function countActiveForOwner(string $tableName, string $ownerId, ?string $tenantScope): int
    {
        return 0;
    }

    public function revoke(
        string $id,
        string $tableName,
        string $ownerId,
        ?string $tenantScope,
        CarbonImmutable $revokedAt,
    ): ?FeedTokenRecord {
        return null;
    }

    public function recordAccess(string $id, CarbonImmutable $accessedAt): void {}

    public function pruneExpired(CarbonImmutable $cutoff): int
    {
        return 0;
    }
}

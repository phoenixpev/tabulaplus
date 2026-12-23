<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Carbon\CarbonImmutable;
use Tabula\Feeds\DTO\FeedTokenRecord;

/**
 * Pluggable persistence contract for revocable, expiring live data feed subscription tokens.
 */
interface FeedTokenStore
{
    public function isServerBacked(): bool;

    public function create(FeedTokenRecord $record): FeedTokenRecord;

    public function findById(string $id): ?FeedTokenRecord;

    public function findByTokenHash(string $tokenHash): ?FeedTokenRecord;

    /**
     * @return list<FeedTokenRecord>
     */
    public function listForOwner(string $tableName, string $ownerId, ?string $tenantScope): array;

    public function countActiveForOwner(string $tableName, string $ownerId, ?string $tenantScope): int;

    public function revoke(
        string $id,
        string $tableName,
        string $ownerId,
        ?string $tenantScope,
        CarbonImmutable $revokedAt,
    ): ?FeedTokenRecord;

    public function recordAccess(string $id, CarbonImmutable $accessedAt): void;

    public function pruneExpired(CarbonImmutable $cutoff): int;
}

<?php

declare(strict_types=1);

namespace Tabula\Portals\Stores;

use Carbon\CarbonImmutable;
use LogicException;
use Tabula\Contracts\PartnerPortalStore;
use Tabula\Portals\DTO\PartnerPortalGrantRecord;
use Tabula\Portals\DTO\PartnerPortalSessionRecord;

/**
 * Zero-overhead no-op PartnerPortalStore used when partner portals are disabled ('null' driver).
 */
final class NullPartnerPortalStore implements PartnerPortalStore
{
    public function isServerBacked(): bool
    {
        return false;
    }

    public function createGrant(PartnerPortalGrantRecord $grant): PartnerPortalGrantRecord
    {
        throw new LogicException('Cannot create partner portal grants with the null driver.');
    }

    public function findGrantById(string $id): ?PartnerPortalGrantRecord
    {
        return null;
    }

    public function findGrantByTokenHash(string $tokenHash): ?PartnerPortalGrantRecord
    {
        return null;
    }

    public function listGrantsForTable(string $tableName, ?string $tenantScope = null): array
    {
        return [];
    }

    public function revokeGrant(string $id, CarbonImmutable $revokedAt): int
    {
        return 0;
    }

    public function recordGrantAccess(string $id, CarbonImmutable $accessedAt): void {}

    public function tryConsumeGrantUse(string $id, CarbonImmutable $accessedAt): bool
    {
        return false;
    }

    public function createSession(PartnerPortalSessionRecord $session): PartnerPortalSessionRecord
    {
        throw new LogicException('Cannot create partner portal sessions with the null driver.');
    }

    public function findSessionByTokenHash(string $sessionTokenHash): ?PartnerPortalSessionRecord
    {
        return null;
    }

    public function touchSession(string $sessionId, CarbonImmutable $seenAt): void {}

    public function revokeSession(string $sessionId, CarbonImmutable $revokedAt): void {}

    public function revokeAllSessionsForGrant(string $grantId, CarbonImmutable $revokedAt): int
    {
        return 0;
    }

    public function prune(CarbonImmutable $grantCutoff, CarbonImmutable $sessionCutoff): array
    {
        return ['grants' => 0, 'sessions' => 0];
    }
}

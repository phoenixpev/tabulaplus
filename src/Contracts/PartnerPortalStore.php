<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Carbon\CarbonImmutable;
use Tabula\Portals\DTO\PartnerPortalGrantRecord;
use Tabula\Portals\DTO\PartnerPortalSessionRecord;

/**
 * Pluggable persistence contract for revocable partner portal grants and sessions.
 *
 * Implementations MUST persist only SHA-256 token hashes — never raw tb_pt_* or tb_ps_* tokens.
 */
interface PartnerPortalStore
{
    public function isServerBacked(): bool;

    public function createGrant(PartnerPortalGrantRecord $grant): PartnerPortalGrantRecord;

    public function findGrantById(string $id): ?PartnerPortalGrantRecord;

    public function findGrantByTokenHash(string $tokenHash): ?PartnerPortalGrantRecord;

    /**
     * @return list<PartnerPortalGrantRecord>
     */
    public function listGrantsForTable(string $tableName, ?string $tenantScope = null): array;

    /**
     * Revoke a grant and immediately revoke all sessions belonging to it.
     *
     * @return int Number of newly revoked sessions.
     */
    public function revokeGrant(string $id, CarbonImmutable $revokedAt): int;

    public function recordGrantAccess(string $id, CarbonImmutable $accessedAt): void;

    /**
     * Atomically verify the grant is active and below max_uses, then increment use_count and update last_accessed_at.
     */
    public function tryConsumeGrantUse(string $id, CarbonImmutable $accessedAt): bool;

    public function createSession(PartnerPortalSessionRecord $session): PartnerPortalSessionRecord;

    public function findSessionByTokenHash(string $sessionTokenHash): ?PartnerPortalSessionRecord;

    public function touchSession(string $sessionId, CarbonImmutable $seenAt): void;

    public function revokeSession(string $sessionId, CarbonImmutable $revokedAt): void;

    /**
     * @return int Number of newly revoked sessions.
     */
    public function revokeAllSessionsForGrant(string $grantId, CarbonImmutable $revokedAt): int;

    /**
     * Remove aged/expired/revoked grants and sessions.
     *
     * @return array{grants: int, sessions: int}
     */
    public function prune(CarbonImmutable $grantCutoff, CarbonImmutable $sessionCutoff): array;
}

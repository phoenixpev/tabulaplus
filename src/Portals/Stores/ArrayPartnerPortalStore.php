<?php

declare(strict_types=1);

namespace Tabula\Portals\Stores;

use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Tabula\Contracts\PartnerPortalStore;
use Tabula\Portals\DTO\PartnerPortalGrantRecord;
use Tabula\Portals\DTO\PartnerPortalSessionRecord;

/**
 * In-memory PartnerPortalStore for unit and feature testing via Tabula::fakePartnerPortals().
 */
final class ArrayPartnerPortalStore implements PartnerPortalStore
{
    /** @var array<string, PartnerPortalGrantRecord> */
    private array $grants = [];

    /** @var array<string, string> */
    private array $grantTokenIndex = [];

    /** @var array<string, PartnerPortalSessionRecord> */
    private array $sessions = [];

    /** @var array<string, string> */
    private array $sessionTokenIndex = [];

    public function isServerBacked(): bool
    {
        return true;
    }

    public function reset(): void
    {
        $this->grants = [];
        $this->grantTokenIndex = [];
        $this->sessions = [];
        $this->sessionTokenIndex = [];
    }

    /**
     * @return list<PartnerPortalGrantRecord>
     */
    public function allGrants(): array
    {
        return array_values($this->grants);
    }

    /**
     * @return list<PartnerPortalSessionRecord>
     */
    public function allSessions(): array
    {
        return array_values($this->sessions);
    }

    public function createGrant(PartnerPortalGrantRecord $grant): PartnerPortalGrantRecord
    {
        if (isset($this->grants[$grant->id])) {
            throw new InvalidArgumentException("Partner portal grant [{$grant->id}] already exists.");
        }

        if (isset($this->grantTokenIndex[$grant->tokenHash])) {
            throw new InvalidArgumentException('Partner portal grant token hash must be unique.');
        }

        $this->grants[$grant->id] = $grant;
        $this->grantTokenIndex[$grant->tokenHash] = $grant->id;

        return $grant;
    }

    public function findGrantById(string $id): ?PartnerPortalGrantRecord
    {
        return $this->grants[$id] ?? null;
    }

    public function findGrantByTokenHash(string $tokenHash): ?PartnerPortalGrantRecord
    {
        if (preg_match('/^[a-f0-9]{64}$/', $tokenHash) !== 1) {
            return null;
        }

        $id = $this->grantTokenIndex[$tokenHash] ?? null;

        return $id !== null ? ($this->grants[$id] ?? null) : null;
    }

    public function listGrantsForTable(string $tableName, ?string $tenantScope = null): array
    {
        $normalizedScope = $tenantScope !== null && $tenantScope !== '' ? $tenantScope : null;
        $items = [];

        foreach ($this->grants as $grant) {
            $grantScope = $grant->tenantScope !== null && $grant->tenantScope !== '' ? $grant->tenantScope : null;

            if ($grant->tableName === $tableName && $grantScope === $normalizedScope) {
                $items[] = $grant;
            }
        }

        usort($items, static fn (PartnerPortalGrantRecord $a, PartnerPortalGrantRecord $b): int => [
            $b->createdAt->utc()->getTimestamp(),
            $b->id,
        ] <=> [
            $a->createdAt->utc()->getTimestamp(),
            $a->id,
        ]);

        return $items;
    }

    public function revokeGrant(string $id, CarbonImmutable $revokedAt): int
    {
        $grant = $this->grants[$id] ?? null;

        if ($grant !== null && ! $grant->isRevoked()) {
            $this->grants[$id] = $grant->withRevokedAt($revokedAt);
        }

        return $this->revokeAllSessionsForGrant($id, $revokedAt);
    }

    public function recordGrantAccess(string $id, CarbonImmutable $accessedAt): void
    {
        $grant = $this->grants[$id] ?? null;

        if ($grant === null) {
            return;
        }

        $this->grants[$id] = $grant->withAccessRecorded($accessedAt);
    }

    public function tryConsumeGrantUse(string $id, CarbonImmutable $accessedAt): bool
    {
        $grant = $this->grants[$id] ?? null;

        if ($grant === null || ! $grant->isActive($accessedAt)) {
            return false;
        }

        $this->grants[$id] = $grant->withAccessRecorded($accessedAt, incrementUseCount: true);

        return true;
    }

    public function createSession(PartnerPortalSessionRecord $session): PartnerPortalSessionRecord
    {
        if (isset($this->sessions[$session->id])) {
            throw new InvalidArgumentException("Partner portal session [{$session->id}] already exists.");
        }

        if (isset($this->sessionTokenIndex[$session->sessionTokenHash])) {
            throw new InvalidArgumentException('Partner portal session token hash must be unique.');
        }

        $this->sessions[$session->id] = $session;
        $this->sessionTokenIndex[$session->sessionTokenHash] = $session->id;

        return $session;
    }

    public function findSessionByTokenHash(string $sessionTokenHash): ?PartnerPortalSessionRecord
    {
        if (preg_match('/^[a-f0-9]{64}$/', $sessionTokenHash) !== 1) {
            return null;
        }

        $id = $this->sessionTokenIndex[$sessionTokenHash] ?? null;

        return $id !== null ? ($this->sessions[$id] ?? null) : null;
    }

    public function touchSession(string $sessionId, CarbonImmutable $seenAt): void
    {
        $session = $this->sessions[$sessionId] ?? null;

        if ($session === null || $session->isRevoked()) {
            return;
        }

        $this->sessions[$sessionId] = $session->withLastSeenAt($seenAt);
    }

    public function revokeSession(string $sessionId, CarbonImmutable $revokedAt): void
    {
        $session = $this->sessions[$sessionId] ?? null;

        if ($session === null || $session->isRevoked()) {
            return;
        }

        $this->sessions[$sessionId] = $session->withRevokedAt($revokedAt);
    }

    public function revokeAllSessionsForGrant(string $grantId, CarbonImmutable $revokedAt): int
    {
        $revokedCount = 0;

        foreach ($this->sessions as $id => $session) {
            if ($session->grantId === $grantId && ! $session->isRevoked()) {
                $this->sessions[$id] = $session->withRevokedAt($revokedAt);
                $revokedCount++;
            }
        }

        return $revokedCount;
    }

    public function prune(CarbonImmutable $grantCutoff, CarbonImmutable $sessionCutoff): array
    {
        $grantCutoffUtc = $grantCutoff->utc();
        $sessionCutoffUtc = $sessionCutoff->utc();
        $prunedSessions = 0;
        $prunedGrants = 0;

        foreach ($this->sessions as $id => $session) {
            $expired = $session->expiresAt->utc()->lte($sessionCutoffUtc);
            $revoked = $session->revokedAt !== null && $session->revokedAt->utc()->lte($sessionCutoffUtc);

            if ($expired || $revoked) {
                unset($this->sessionTokenIndex[$session->sessionTokenHash], $this->sessions[$id]);
                $prunedSessions++;
            }
        }

        $prunedGrantIds = [];

        foreach ($this->grants as $id => $grant) {
            $expired = $grant->expiresAt->utc()->lte($grantCutoffUtc);
            $revoked = $grant->revokedAt !== null && $grant->revokedAt->utc()->lte($grantCutoffUtc);

            if ($expired || $revoked) {
                unset($this->grantTokenIndex[$grant->tokenHash], $this->grants[$id]);
                $prunedGrantIds[$id] = true;
                $prunedGrants++;
            }
        }

        if ($prunedGrantIds !== []) {
            foreach ($this->sessions as $id => $session) {
                if (isset($prunedGrantIds[$session->grantId])) {
                    unset($this->sessionTokenIndex[$session->sessionTokenHash], $this->sessions[$id]);
                    $prunedSessions++;
                }
            }
        }

        return [
            'grants' => $prunedGrants,
            'sessions' => $prunedSessions,
        ];
    }
}

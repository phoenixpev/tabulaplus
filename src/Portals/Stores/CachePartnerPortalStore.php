<?php

declare(strict_types=1);

namespace Tabula\Portals\Stores;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use InvalidArgumentException;
use Tabula\Contracts\PartnerPortalStore;
use Tabula\Portals\DTO\PartnerPortalGrantRecord;
use Tabula\Portals\DTO\PartnerPortalSessionRecord;
use Tabula\Support\ContainerConfig;

/**
 * Zero-migration cache-backed PartnerPortalStore storing only SHA-256 token hashes.
 */
final class CachePartnerPortalStore implements PartnerPortalStore
{
    private readonly ?string $cacheStore;

    private readonly string $prefix;

    private readonly int $pruneAfterDays;

    public function __construct(
        ?string $cacheStore = null,
        ?string $prefix = null,
        ?int $pruneAfterDays = null,
    ) {
        $resolvedStore = $cacheStore ?? ContainerConfig::nullableString('tabula.partner_portals.drivers.cache.cache_store');
        $this->cacheStore = $resolvedStore ?? ContainerConfig::nullableString('tabula.cache.store');
        $this->prefix = ($prefix !== null && $prefix !== '')
            ? rtrim($prefix, ':')
            : rtrim(ContainerConfig::string('tabula.partner_portals.drivers.cache.prefix', 'tabula:portals'), ':');
        $this->pruneAfterDays = max(1, $pruneAfterDays ?? ContainerConfig::int('tabula.partner_portals.prune_after_days', 30, 1));
    }

    public function isServerBacked(): bool
    {
        return true;
    }

    public function createGrant(PartnerPortalGrantRecord $grant): PartnerPortalGrantRecord
    {
        $this->withLock(function () use ($grant): void {
            $cache = $this->cache();

            if ($cache->get($this->grantKey($grant->id)) !== null) {
                throw new InvalidArgumentException("Partner portal grant [{$grant->id}] already exists.");
            }

            if ($cache->get($this->grantTokenKey($grant->tokenHash)) !== null) {
                throw new InvalidArgumentException('Partner portal grant token hash must be unique.');
            }

            $ttl = $this->grantCacheTtl($grant);
            $cache->put($this->grantKey($grant->id), $grant->toStorageArray(), $ttl);
            $cache->put($this->grantTokenKey($grant->tokenHash), $grant->id, $ttl);

            $index = $this->readIndex($this->grantsIndexKey());
            $index[$grant->id] = true;
            $cache->forever($this->grantsIndexKey(), $index);
        });

        return $grant;
    }

    public function findGrantById(string $id): ?PartnerPortalGrantRecord
    {
        if ($id === '') {
            return null;
        }

        $raw = $this->cache()->get($this->grantKey($id));

        return is_array($raw) ? PartnerPortalGrantRecord::fromStorage($raw) : null;
    }

    public function findGrantByTokenHash(string $tokenHash): ?PartnerPortalGrantRecord
    {
        if (preg_match('/^[a-f0-9]{64}$/', $tokenHash) !== 1) {
            return null;
        }

        $id = $this->cache()->get($this->grantTokenKey($tokenHash));

        return is_string($id) && $id !== '' ? $this->findGrantById($id) : null;
    }

    public function listGrantsForTable(string $tableName, ?string $tenantScope = null): array
    {
        $normalizedScope = $tenantScope !== null && $tenantScope !== '' ? $tenantScope : null;
        $index = $this->readIndex($this->grantsIndexKey());
        $items = [];

        foreach (array_keys($index) as $id) {
            $grant = $this->findGrantById((string) $id);

            if ($grant === null) {
                continue;
            }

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
        return $this->withLock(function () use ($id, $revokedAt): int {
            $grant = $this->findGrantById($id);

            if ($grant !== null && ! $grant->isRevoked()) {
                $updated = $grant->withRevokedAt($revokedAt);
                $this->persistGrant($updated);
            }

            return $this->revokeAllSessionsForGrantUnlocked($id, $revokedAt);
        });
    }

    public function recordGrantAccess(string $id, CarbonImmutable $accessedAt): void
    {
        $this->withLock(function () use ($id, $accessedAt): void {
            $grant = $this->findGrantById($id);

            if ($grant === null) {
                return;
            }

            $this->persistGrant($grant->withAccessRecorded($accessedAt));
        });
    }

    public function tryConsumeGrantUse(string $id, CarbonImmutable $accessedAt): bool
    {
        return $this->withLock(function () use ($id, $accessedAt): bool {
            $grant = $this->findGrantById($id);

            if ($grant === null || ! $grant->isActive($accessedAt)) {
                return false;
            }

            $this->persistGrant($grant->withAccessRecorded($accessedAt, incrementUseCount: true));

            return true;
        });
    }

    public function createSession(PartnerPortalSessionRecord $session): PartnerPortalSessionRecord
    {
        $this->withLock(function () use ($session): void {
            $cache = $this->cache();

            if ($cache->get($this->sessionKey($session->id)) !== null) {
                throw new InvalidArgumentException("Partner portal session [{$session->id}] already exists.");
            }

            if ($cache->get($this->sessionTokenKey($session->sessionTokenHash)) !== null) {
                throw new InvalidArgumentException('Partner portal session token hash must be unique.');
            }

            $ttl = $this->sessionCacheTtl($session);
            $cache->put($this->sessionKey($session->id), $session->toStorageArray(), $ttl);
            $cache->put($this->sessionTokenKey($session->sessionTokenHash), $session->id, $ttl);

            $index = $this->readIndex($this->sessionsIndexKey());
            $index[$session->id] = true;
            $cache->forever($this->sessionsIndexKey(), $index);

            $grantSessions = $this->readIdList($this->grantSessionsKey($session->grantId));

            if (! in_array($session->id, $grantSessions, true)) {
                $grantSessions[] = $session->id;
                $cache->forever($this->grantSessionsKey($session->grantId), $grantSessions);
            }
        });

        return $session;
    }

    public function findSessionByTokenHash(string $sessionTokenHash): ?PartnerPortalSessionRecord
    {
        if (preg_match('/^[a-f0-9]{64}$/', $sessionTokenHash) !== 1) {
            return null;
        }

        $id = $this->cache()->get($this->sessionTokenKey($sessionTokenHash));

        return is_string($id) && $id !== '' ? $this->findSessionById($id) : null;
    }

    public function touchSession(string $sessionId, CarbonImmutable $seenAt): void
    {
        $this->withLock(function () use ($sessionId, $seenAt): void {
            $session = $this->findSessionById($sessionId);

            if ($session === null || $session->isRevoked()) {
                return;
            }

            $this->persistSession($session->withLastSeenAt($seenAt));
        });
    }

    public function revokeSession(string $sessionId, CarbonImmutable $revokedAt): void
    {
        $this->withLock(function () use ($sessionId, $revokedAt): void {
            $session = $this->findSessionById($sessionId);

            if ($session === null || $session->isRevoked()) {
                return;
            }

            $this->persistSession($session->withRevokedAt($revokedAt));
        });
    }

    public function revokeAllSessionsForGrant(string $grantId, CarbonImmutable $revokedAt): int
    {
        return $this->withLock(fn (): int => $this->revokeAllSessionsForGrantUnlocked($grantId, $revokedAt));
    }

    public function prune(CarbonImmutable $grantCutoff, CarbonImmutable $sessionCutoff): array
    {
        return $this->withLock(function () use ($grantCutoff, $sessionCutoff): array {
            $cache = $this->cache();
            $grantCutoffUtc = $grantCutoff->utc();
            $sessionCutoffUtc = $sessionCutoff->utc();
            $prunedSessions = 0;
            $prunedGrants = 0;

            $sessionIndex = $this->readIndex($this->sessionsIndexKey());
            $grantSessionsCache = [];

            foreach (array_keys($sessionIndex) as $sessionId) {
                $idStr = (string) $sessionId;
                $session = $this->findSessionById($idStr);

                if ($session === null) {
                    unset($sessionIndex[$idStr]);

                    continue;
                }

                $expired = $session->expiresAt->utc()->lte($sessionCutoffUtc);
                $revoked = $session->revokedAt !== null && $session->revokedAt->utc()->lte($sessionCutoffUtc);

                if ($expired || $revoked) {
                    $cache->forget($this->sessionKey($idStr));
                    $cache->forget($this->sessionTokenKey($session->sessionTokenHash));
                    unset($sessionIndex[$idStr]);
                    $grantSessionsCache[$session->grantId][$idStr] = true;
                    $prunedSessions++;
                }
            }

            $grantIndex = $this->readIndex($this->grantsIndexKey());
            $prunedGrantIds = [];

            foreach (array_keys($grantIndex) as $grantId) {
                $idStr = (string) $grantId;
                $grant = $this->findGrantById($idStr);

                if ($grant === null) {
                    unset($grantIndex[$idStr]);
                    $cache->forget($this->grantSessionsKey($idStr));

                    continue;
                }

                $expired = $grant->expiresAt->utc()->lte($grantCutoffUtc);
                $revoked = $grant->revokedAt !== null && $grant->revokedAt->utc()->lte($grantCutoffUtc);

                if ($expired || $revoked) {
                    $cache->forget($this->grantKey($idStr));
                    $cache->forget($this->grantTokenKey($grant->tokenHash));
                    unset($grantIndex[$idStr]);
                    $prunedGrantIds[$idStr] = true;
                    $prunedGrants++;

                    foreach ($this->readIdList($this->grantSessionsKey($idStr)) as $sessionId) {
                        $session = $this->findSessionById($sessionId);

                        if ($session !== null) {
                            $cache->forget($this->sessionKey($sessionId));
                            $cache->forget($this->sessionTokenKey($session->sessionTokenHash));
                            $prunedSessions++;
                        }

                        unset($sessionIndex[$sessionId]);
                    }

                    $cache->forget($this->grantSessionsKey($idStr));
                }
            }

            foreach ($grantSessionsCache as $grantId => $removedIds) {
                if (isset($prunedGrantIds[$grantId])) {
                    continue;
                }

                $remaining = array_values(array_filter(
                    $this->readIdList($this->grantSessionsKey((string) $grantId)),
                    static fn (string $sid): bool => ! isset($removedIds[$sid]),
                ));

                if ($remaining === []) {
                    $cache->forget($this->grantSessionsKey((string) $grantId));
                } else {
                    $cache->forever($this->grantSessionsKey((string) $grantId), $remaining);
                }
            }

            $cache->forever($this->sessionsIndexKey(), $sessionIndex);
            $cache->forever($this->grantsIndexKey(), $grantIndex);

            return [
                'grants' => $prunedGrants,
                'sessions' => $prunedSessions,
            ];
        });
    }

    private function revokeAllSessionsForGrantUnlocked(string $grantId, CarbonImmutable $revokedAt): int
    {
        $sessionIds = $this->readIdList($this->grantSessionsKey($grantId));
        $revokedCount = 0;

        foreach ($sessionIds as $sessionId) {
            $session = $this->findSessionById($sessionId);

            if ($session !== null && $session->grantId === $grantId && ! $session->isRevoked()) {
                $this->persistSession($session->withRevokedAt($revokedAt));
                $revokedCount++;
            }
        }

        return $revokedCount;
    }

    private function findSessionById(string $id): ?PartnerPortalSessionRecord
    {
        if ($id === '') {
            return null;
        }

        $raw = $this->cache()->get($this->sessionKey($id));

        return is_array($raw) ? PartnerPortalSessionRecord::fromStorage($raw) : null;
    }

    private function persistGrant(PartnerPortalGrantRecord $grant): void
    {
        $cache = $this->cache();
        $ttl = $this->grantCacheTtl($grant);
        $cache->put($this->grantKey($grant->id), $grant->toStorageArray(), $ttl);
        $cache->put($this->grantTokenKey($grant->tokenHash), $grant->id, $ttl);
    }

    private function persistSession(PartnerPortalSessionRecord $session): void
    {
        $cache = $this->cache();
        $ttl = $this->sessionCacheTtl($session);
        $cache->put($this->sessionKey($session->id), $session->toStorageArray(), $ttl);
        $cache->put($this->sessionTokenKey($session->sessionTokenHash), $session->id, $ttl);
    }

    private function grantCacheTtl(PartnerPortalGrantRecord $grant): int
    {
        $anchor = $grant->revokedAt !== null && $grant->revokedAt->gt($grant->expiresAt)
            ? $grant->revokedAt->utc()
            : $grant->expiresAt->utc();

        $graceEnd = $anchor->addDays($this->pruneAfterDays);

        return max(60, (int) CarbonImmutable::now('UTC')->diffInSeconds($graceEnd, false));
    }

    private function sessionCacheTtl(PartnerPortalSessionRecord $session): int
    {
        $anchor = $session->revokedAt !== null && $session->revokedAt->gt($session->expiresAt)
            ? $session->revokedAt->utc()
            : $session->expiresAt->utc();

        // Keep expired/revoked sessions briefly so runtime requests can return 401/410 before pruning.
        $graceEnd = $anchor->addDay();

        return max(3600, (int) CarbonImmutable::now('UTC')->diffInSeconds($graceEnd, false));
    }

    /**
     * @return array<string, true>
     */
    private function readIndex(string $key): array
    {
        $raw = $this->cache()->get($key);

        if (! is_array($raw)) {
            return [];
        }

        $out = [];

        foreach ($raw as $id => $flag) {
            if ($flag) {
                $out[(string) $id] = true;
            }
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    private function readIdList(string $key): array
    {
        $raw = $this->cache()->get($key);

        if (! is_array($raw)) {
            return [];
        }

        $out = [];

        foreach ($raw as $id) {
            if (is_string($id) && $id !== '') {
                $out[] = $id;
            }
        }

        return array_values(array_unique($out));
    }

    private function withLock(Closure $callback): mixed
    {
        $store = $this->cache()->getStore();

        if ($store instanceof LockProvider) {
            return $store->lock($this->prefix.':lock', 5)->block(3, $callback);
        }

        return $callback();
    }

    private function cache(): CacheRepository
    {
        return ContainerConfig::cacheStore($this->cacheStore);
    }

    private function grantsIndexKey(): string
    {
        return $this->prefix.':grants:index';
    }

    private function sessionsIndexKey(): string
    {
        return $this->prefix.':sessions:index';
    }

    private function grantKey(string $id): string
    {
        return $this->prefix.':grant:'.$id;
    }

    private function grantTokenKey(string $tokenHash): string
    {
        return $this->prefix.':grant_tok:'.$tokenHash;
    }

    private function grantSessionsKey(string $grantId): string
    {
        return $this->prefix.':grant_sessions:'.$grantId;
    }

    private function sessionKey(string $id): string
    {
        return $this->prefix.':session:'.$id;
    }

    private function sessionTokenKey(string $tokenHash): string
    {
        return $this->prefix.':session_tok:'.$tokenHash;
    }
}

<?php

declare(strict_types=1);

namespace Tabula\Snapshots;

use Carbon\CarbonImmutable;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository as CacheRepository;

/**
 * Cache-backed ShareableSnapshotStore with index tracking for deterministic pruning.
 */
final class CacheSnapshotStore implements ShareableSnapshotStore
{
    private const string INDEX_KEY = 'tabula:snapshots:index';

    public function __construct(
        private readonly ?string $cacheStore = null,
    ) {}

    public function put(
        string $id,
        string $tableName,
        ?string $ownerType,
        ?string $ownerId,
        ?string $tenantScope,
        array $state,
        CarbonImmutable $expiresAt,
    ): void {
        $cache = $this->cache();
        $ttl = max(1, (int) CarbonImmutable::now()->diffInSeconds($expiresAt, false));

        $payload = [
            'id' => $id,
            'table_name' => $tableName,
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'tenant_scope' => $tenantScope,
            'state' => $state,
            'expires_at' => $expiresAt->toIso8601String(),
        ];

        $cache->put($this->entryKey($id), $payload, $ttl);

        $index = $cache->get(self::INDEX_KEY);
        $entries = is_array($index) ? $index : [];
        $entries[$id] = $expiresAt->toIso8601String();
        $cache->forever(self::INDEX_KEY, $entries);
    }

    public function get(string $id, string $tableName): ?array
    {
        $record = $this->cache()->get($this->entryKey($id));

        if (! is_array($record) || ($record['table_name'] ?? null) !== $tableName) {
            return null;
        }

        $expiresAt = isset($record['expires_at']) && is_string($record['expires_at'])
            ? CarbonImmutable::parse($record['expires_at'])
            : null;

        if ($expiresAt === null || $expiresAt->isPast()) {
            $this->delete($id);

            return null;
        }

        return [
            'id' => (string) $record['id'],
            'table_name' => (string) $record['table_name'],
            'tenant_scope' => is_string($record['tenant_scope'] ?? null) ? $record['tenant_scope'] : null,
            'state' => is_array($record['state'] ?? null) ? $record['state'] : [],
            'expires_at' => $expiresAt->toIso8601String(),
        ];
    }

    public function delete(string $id): void
    {
        $cache = $this->cache();
        $cache->forget($this->entryKey($id));

        $index = $cache->get(self::INDEX_KEY);

        if (is_array($index) && array_key_exists($id, $index)) {
            unset($index[$id]);
            $cache->forever(self::INDEX_KEY, $index);
        }
    }

    public function pruneExpired(): int
    {
        $cache = $this->cache();
        $index = $cache->get(self::INDEX_KEY);

        if (! is_array($index) || $index === []) {
            return 0;
        }

        $now = CarbonImmutable::now();
        $pruned = 0;
        $remaining = [];

        foreach ($index as $id => $expiresIso) {
            $idStr = (string) $id;
            $expiresAt = is_string($expiresIso) ? CarbonImmutable::parse($expiresIso) : null;

            if ($expiresAt === null || $expiresAt->lte($now)) {
                $cache->forget($this->entryKey($idStr));
                $pruned++;
            } else {
                $remaining[$idStr] = $expiresIso;
            }
        }

        $cache->forever(self::INDEX_KEY, $remaining);

        return $pruned;
    }

    private function entryKey(string $id): string
    {
        return "tabula:snapshot:{$id}";
    }

    private function cache(): CacheRepository
    {
        /** @var CacheFactory $factory */
        $factory = Container::getInstance()->make('cache');

        return $factory->store($this->cacheStore !== '' ? $this->cacheStore : null);
    }
}

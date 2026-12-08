<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Tabula\Support\IndexedCacheStore;
use Tabula\Tests\TestCase;

final class IndexedCacheStoreTest extends TestCase
{
    public function test_put_get_update_delete_and_eviction_lifecycle(): void
    {
        Cache::flush();

        $evictions = [];
        $store = new IndexedCacheStore(
            indexKey: 'tabula:test:index',
            entryPrefix: 'tabula:test:',
            indexMetaResolver: static fn (array $payload, CarbonImmutable $expiresAt): array => [
                'expires_at' => $expiresAt->toIso8601String(),
                'status' => (string) ($payload['status'] ?? 'pending'),
                'artifact' => $payload['artifact'] ?? null,
            ],
            onEvict: static function (string $id, array $meta, ?array $record) use (&$evictions): void {
                $evictions[] = [
                    'id' => $id,
                    'meta' => $meta,
                    'record' => $record,
                ];
            },
        );

        $future = CarbonImmutable::now()->addMinutes(30);
        $store->put('rec-1', ['status' => 'queued', 'artifact' => 'a.csv'], $future);

        $fetched = $store->get('rec-1');
        $this->assertNotNull($fetched);
        $this->assertSame('queued', $fetched['status']);
        $this->assertSame($future->toIso8601String(), $fetched['expires_at']);

        // Update existing record preserves expiry when not overridden.
        $updated = $store->update('rec-1', static fn (?array $existing): array => [
            ...($existing ?? []),
            'status' => 'completed',
        ]);
        $this->assertSame('completed', $updated['status'] ?? null);
        $this->assertSame($future->toIso8601String(), $updated['expires_at'] ?? null);

        // Update missing record initializes via defaultExpiresAt; returning null leaves absent.
        $defaultExp = CarbonImmutable::now()->addMinutes(15);
        $createdViaUpdate = $store->update(
            'rec-2',
            static fn (?array $existing): array => $existing === null
                ? ['status' => 'processing', 'artifact' => 'b.csv']
                : $existing,
            $defaultExp,
        );
        $this->assertSame('processing', $createdViaUpdate['status'] ?? null);
        $this->assertSame($defaultExp->toIso8601String(), $createdViaUpdate['expires_at'] ?? null);
        $this->assertNull($store->update('rec-3', static fn (): ?array => null));
        $this->assertNull($store->get('rec-3'));

        // Index captures custom metadata.
        $index = Cache::get('tabula:test:index');
        $this->assertIsArray($index);
        $this->assertSame('completed', $index['rec-1']['status'] ?? null);
        $this->assertSame('processing', $index['rec-2']['status'] ?? null);

        // Explicit delete triggers onEvict and clears both entry and index.
        $store->delete('rec-2');
        $this->assertNull($store->get('rec-2'));
        $this->assertArrayNotHasKey('rec-2', Cache::get('tabula:test:index', []));
        $this->assertCount(1, $evictions);
        $this->assertSame('rec-2', $evictions[0]['id']);
        $this->assertSame('b.csv', $evictions[0]['meta']['artifact']);
        $this->assertSame('processing', $evictions[0]['record']['status'] ?? null);
    }

    public function test_get_evicts_expired_conditionally_and_prune_expired_supports_predicates(): void
    {
        Cache::flush();

        $evictedIds = [];
        $store = new IndexedCacheStore(
            indexKey: 'tabula:test:prune:index',
            entryPrefix: 'tabula:test:prune:',
            indexMetaResolver: static fn (array $payload, CarbonImmutable $expiresAt): array => [
                'expires_at' => $expiresAt->toIso8601String(),
                'status' => (string) ($payload['status'] ?? 'pending'),
            ],
            onEvict: static function (string $id) use (&$evictedIds): void {
                $evictedIds[] = $id;
            },
        );

        $past = CarbonImmutable::now()->subMinute();
        $future = CarbonImmutable::now()->addMinutes(20);

        $store->put('expired-lazy', ['status' => 'expired'], $past);
        $store->put('expired-prune', ['status' => 'expired'], $past);
        $store->put('completed-early', ['status' => 'completed'], $future);
        $store->put('active-keep', ['status' => 'processing'], $future);

        // evictExpired: false returns null without invoking onEvict or deleting index.
        $this->assertNull($store->get('expired-lazy', evictExpired: false));
        $this->assertSame([], $evictedIds);
        $this->assertArrayHasKey('expired-lazy', Cache::get('tabula:test:prune:index', []));

        // evictExpired: true evicts and invokes onEvict immediately.
        $this->assertNull($store->get('expired-lazy', evictExpired: true));
        $this->assertSame(['expired-lazy'], $evictedIds);
        $this->assertArrayNotHasKey('expired-lazy', Cache::get('tabula:test:prune:index', []));

        // Default pruneExpired removes remaining expired entry while keeping unexpired ones.
        $defaultPruned = $store->pruneExpired();
        $this->assertSame(1, $defaultPruned);
        $this->assertSame(['expired-lazy', 'expired-prune'], $evictedIds);
        $this->assertNotNull($store->get('completed-early'));
        $this->assertNotNull($store->get('active-keep'));

        // Custom predicate prunes completed entries early while keeping processing entries.
        $predicatePruned = $store->pruneExpired(
            static fn (string $id, array $meta, ?array $record, CarbonImmutable $now): bool => ($meta['status'] ?? '') === 'completed',
        );
        $this->assertSame(1, $predicatePruned);
        $this->assertNull($store->get('completed-early'));
        $this->assertNotNull($store->get('active-keep'));
        $this->assertSame(['expired-lazy', 'expired-prune', 'completed-early'], $evictedIds);
    }
}

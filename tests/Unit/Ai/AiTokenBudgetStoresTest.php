<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use Carbon\CarbonImmutable;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Cache\Store as CacheStoreContract;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tabula\Ai\DTO\AiTokenUsage;
use Tabula\Ai\TokenBudgets\AiTokenBudgetManager;
use Tabula\Ai\TokenBudgets\AiTokenBudgetScope;
use Tabula\Ai\TokenBudgets\AiTokenBudgetWindow;
use Tabula\Ai\TokenBudgets\ArrayAiTokenBudgetStore;
use Tabula\Ai\TokenBudgets\CacheAiTokenBudgetStore;
use Tabula\Ai\TokenBudgets\DatabaseAiTokenBudgetStore;
use Tabula\Ai\TokenBudgets\NullAiTokenBudgetStore;
use Tabula\Contracts\AiTokenBudgetStore;
use Tabula\Tabula;
use Tabula\Tests\TestCase;

final class AiTokenBudgetStoresTest extends TestCase
{
    private function migrateTokenUsageTable(): void
    {
        Schema::dropIfExists('tabula_ai_token_usage');
        $migration = require __DIR__.'/../../../database/migrations/create_tabula_ai_token_usage_table.php.stub';
        $migration->up();
    }

    private function makeStore(string $driver): AiTokenBudgetStore
    {
        return match ($driver) {
            'array' => new ArrayAiTokenBudgetStore,
            'cache_locked' => new CacheAiTokenBudgetStore(new CacheRepository(new ArrayStore)),
            'cache_lockless' => new CacheAiTokenBudgetStore(new CacheRepository($this->makeLocklessCacheStore())),
            'database' => tap(new DatabaseAiTokenBudgetStore, fn () => $this->migrateTokenUsageTable()),
            default => new NullAiTokenBudgetStore,
        };
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function meteredStoresProvider(): array
    {
        return [
            'array' => ['array'],
            'cache_locked' => ['cache_locked'],
            'cache_lockless' => ['cache_lockless'],
            'database' => ['database'],
        ];
    }

    public function test_null_store_executes_zero_io_and_returns_admitted_noop(): void
    {
        $store = new NullAiTokenBudgetStore;
        $now = CarbonImmutable::parse('2026-12-09T12:00:00Z');
        $window = new AiTokenBudgetWindow(
            scope: AiTokenBudgetScope::UserDaily,
            subjectKey: 'actor:user:1',
            windowKey: '2026-12-09',
            resetAt: $now->startOfDay()->addDay(),
            limit: 1,
        );

        $reservation = $store->reserve([$window], 500, 120, $now);
        $this->assertTrue($reservation->admitted);
        $this->assertSame(0, $reservation->reservedTokens);

        $snapshots = $store->reconcile($reservation, new AiTokenUsage(500, 200, 700), 700, $now);
        $this->assertCount(1, $snapshots);
        $this->assertSame(0, $snapshots[0]->usedTokens);
        $this->assertSame(0, $snapshots[0]->reservedTokens);
        $this->assertFalse($store->markThresholdNotifiedIfUnset($window, 80, $now));
        $this->assertSame(0, $store->pruneExpired(90, $now));
    }

    #[DataProvider('meteredStoresProvider')]
    public function test_reserve_reconcile_release_atomicity_and_threshold_contract(string $driver): void
    {
        $store = $this->makeStore($driver);
        $now = CarbonImmutable::parse('2026-12-09T12:00:00Z');
        $dailyReset = CarbonImmutable::parse('2026-12-10T00:00:00Z');
        $monthlyReset = CarbonImmutable::parse('2027-01-01T00:00:00Z');

        $userDaily = new AiTokenBudgetWindow(AiTokenBudgetScope::UserDaily, 'subj-u1', '2026-12-09', $dailyReset, 1000, 'tenant-a', 'user:1');
        $tenantMonthly = new AiTokenBudgetWindow(AiTokenBudgetScope::TenantMonthly, 'subj-t1', '2026-12', $monthlyReset, 1500, 'tenant-a', null);

        // 1. Concurrent reserve burst prevention: first reserves 600 of 1000.
        $res1 = $store->reserve([$userDaily, $tenantMonthly], 600, 120, $now);
        $this->assertTrue($res1->admitted);
        $this->assertSame(600, $res1->reservedTokens);

        $inFlightSnap = $store->snapshot($userDaily, $now);
        $this->assertSame(0, $inFlightSnap->usedTokens);
        $this->assertSame(600, $inFlightSnap->reservedTokens);
        $this->assertSame(400, $inFlightSnap->remainingTokens());

        // Second request needing 500 is denied while first is in-flight (600 + 500 > 1000).
        $res2 = $store->reserve([$userDaily, $tenantMonthly], 500, 120, $now);
        $this->assertFalse($res2->admitted);
        $this->assertSame(AiTokenBudgetScope::UserDaily, $res2->exceededScope);
        $this->assertSame(0, $res2->exceededSnapshot?->usedTokens);
        $this->assertSame(600, $res2->exceededSnapshot?->reservedTokens);

        // Reconcile first request with actual 300 billable tokens (idempotent on duplicate call).
        $usage = new AiTokenUsage(200, 50, 300, null, 50, 20, false);
        $snapshots = $store->reconcile($res1, $usage, 300, $now);
        $this->assertCount(2, $snapshots);
        $this->assertSame(300, $snapshots[0]->usedTokens);
        $this->assertSame(0, $snapshots[0]->reservedTokens);
        $this->assertSame(200, $snapshots[0]->promptTokens);
        $this->assertSame(50, $snapshots[0]->completionTokens);
        $this->assertSame(300, $snapshots[0]->totalTokens);
        $this->assertSame(50, $snapshots[0]->thoughtTokens);
        $this->assertSame(20, $snapshots[0]->cachedTokens);
        $this->assertSame(1, $snapshots[0]->requestCount);

        // Duplicate reconcile must not double-bill.
        $dupSnapshots = $store->reconcile($res1, $usage, 300, $now);
        $this->assertSame(300, $dupSnapshots[0]->usedTokens);
        $this->assertSame(1, $dupSnapshots[0]->requestCount);

        // Now second request for 500 succeeds (300 + 500 = 800 <= 1000) and then releases on error.
        $res3 = $store->reserve([$userDaily, $tenantMonthly], 500, 120, $now);
        $this->assertTrue($res3->admitted);
        $store->release($res3, $now);
        $store->release($res3, $now); // idempotent release

        $afterRelease = $store->snapshot($userDaily, $now);
        $this->assertSame(300, $afterRelease->usedTokens);
        $this->assertSame(0, $afterRelease->reservedTokens);
        $this->assertSame(1, $afterRelease->requestCount);

        // 2. All-or-nothing rollback when userDaily allows (limit 1000, used 300 + 600 <= 1000)
        //    but tenantDaily fails (limit 500).
        $tightTenantDaily = new AiTokenBudgetWindow(AiTokenBudgetScope::TenantDaily, 'subj-t1', '2026-12-09', $dailyReset, 500, 'tenant-a', null);
        $deniedMulti = $store->reserve([$userDaily, $tightTenantDaily], 600, 120, $now);
        $this->assertFalse($deniedMulti->admitted);
        $this->assertSame(AiTokenBudgetScope::TenantDaily, $deniedMulti->exceededScope);
        $this->assertSame(0, $store->snapshot($userDaily, $now)->reservedTokens);

        // 3. Priority order: when both userDaily (limit 200) and tenantMonthly (limit 200) breach, user_daily wins.
        $tightUserDaily = new AiTokenBudgetWindow(AiTokenBudgetScope::UserDaily, 'subj-u1', '2026-12-09', $dailyReset, 200, 'tenant-a', 'user:1');
        $tightTenantMonthly = new AiTokenBudgetWindow(AiTokenBudgetScope::TenantMonthly, 'subj-t1', '2026-12', $monthlyReset, 200, 'tenant-a', null);
        $bothBreached = $store->reserve([$tightTenantMonthly, $tightUserDaily], 100, 120, $now);
        $this->assertFalse($bothBreached->admitted);
        $this->assertSame(AiTokenBudgetScope::UserDaily, $bothBreached->exceededScope);

        // 4. Zero-estimate boundary: used=300, limit=300 breaches; limit=0 always breaches.
        $exactLimitWindow = new AiTokenBudgetWindow(AiTokenBudgetScope::UserDaily, 'subj-u1', '2026-12-09', $dailyReset, 300, 'tenant-a', 'user:1');
        $zeroEstAtCap = $store->reserve([$exactLimitWindow], 0, 120, $now);
        $this->assertFalse($zeroEstAtCap->admitted);

        $zeroLimitWindow = new AiTokenBudgetWindow(AiTokenBudgetScope::UserDaily, 'subj-zero', '2026-12-09', $dailyReset, 0, 'tenant-a', 'user:zero');
        $zeroLimitRes = $store->reserve([$zeroLimitWindow], 0, 120, $now);
        $this->assertFalse($zeroLimitRes->admitted);

        // 5. Once-per-window threshold marking.
        $this->assertTrue($store->markThresholdNotifiedIfUnset($userDaily, 80, $now));
        $this->assertFalse($store->markThresholdNotifiedIfUnset($userDaily, 80, $now));
        $nextDay = new AiTokenBudgetWindow(AiTokenBudgetScope::UserDaily, 'subj-u1', '2026-12-10', $dailyReset->addDay(), 1000, 'tenant-a', 'user:1');
        $this->assertTrue($store->markThresholdNotifiedIfUnset($nextDay, 80, $now->addDay()));
    }

    #[DataProvider('expiredReservationStoresProvider')]
    public function test_expired_reservations_are_evicted_automatically(string $driver): void
    {
        $store = $this->makeStore($driver);
        $now = CarbonImmutable::parse('2026-12-09T12:00:00Z');
        $window = new AiTokenBudgetWindow(AiTokenBudgetScope::UserDaily, 'subj-exp', '2026-12-09', $now->startOfDay()->addDay(), 1000, 'tenant-a', 'user:exp');

        $crashedWorkerRes = $store->reserve([$window], 800, 30, $now);
        $this->assertTrue($crashedWorkerRes->admitted);

        // 29s later: still reserved, so 300 is blocked.
        $blocked = $store->reserve([$window], 300, 30, $now->addSeconds(29));
        $this->assertFalse($blocked->admitted);

        // 31s later: orphaned reservation expired and evicted automatically.
        $later = $now->addSeconds(31);
        $this->assertSame(0, $store->snapshot($window, $later)->reservedTokens);

        $recovered = $store->reserve([$window], 800, 30, $later);
        $this->assertTrue($recovered->admitted);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function expiredReservationStoresProvider(): array
    {
        return [
            'array' => ['array'],
            'cache_locked' => ['cache_locked'],
            'database' => ['database'],
        ];
    }

    public function test_cache_store_hashes_subject_identifiers_and_database_store_prunes_safely(): void
    {
        $arrayStore = new ArrayStore;
        $cacheStore = new CacheAiTokenBudgetStore(new CacheRepository($arrayStore), prefix: 'test:budget');
        $now = CarbonImmutable::parse('2026-12-09T12:00:00Z');
        $secretTenant = 'secret-tenant-acme-corp-999';
        $window = new AiTokenBudgetWindow(AiTokenBudgetScope::TenantDaily, "tenant:{$secretTenant}", '2026-12-09', $now->startOfDay()->addDay(), 1000, $secretTenant, null);

        $res = $cacheStore->reserve([$window], 250, 60, $now);
        $cacheStore->reconcile($res, new AiTokenUsage(100, 50, 150), 150, $now);

        // Verify raw subject identifier is never exposed in underlying cache keys.
        $rawKeys = array_keys($arrayStore->many([''])); // initialize check via reflection
        $ref = new \ReflectionProperty($arrayStore, 'storage');
        /** @var array<string, mixed> $storage */
        $storage = $ref->getValue($arrayStore);
        $this->assertNotEmpty($storage);

        foreach (array_keys($storage) as $cacheKey) {
            $this->assertStringNotContainsString($secretTenant, $cacheKey);
        }

        // Database prune returns 0 safely when migration table does not exist.
        Schema::dropIfExists('tabula_ai_token_usage');
        $dbStore = new DatabaseAiTokenBudgetStore;
        $this->assertSame(0, $dbStore->pruneExpired(90, $now));

        // When migrated, prunes only rows whose window_resets_at < now - retentionDays.
        $this->migrateTokenUsageTable();
        $oldWindow = new AiTokenBudgetWindow(AiTokenBudgetScope::UserDaily, 'u-old', '2026-08-01', CarbonImmutable::parse('2026-08-02T00:00:00Z'), 1000, 't1', 'user:old');
        $freshWindow = new AiTokenBudgetWindow(AiTokenBudgetScope::UserDaily, 'u-fresh', '2026-12-09', CarbonImmutable::parse('2026-12-10T00:00:00Z'), 1000, 't1', 'user:fresh');

        $oldRes = $dbStore->reserve([$oldWindow], 100, 60, CarbonImmutable::parse('2026-08-01T12:00:00Z'));
        $dbStore->reconcile($oldRes, new AiTokenUsage(50, 25, 75), 75, CarbonImmutable::parse('2026-08-01T12:00:00Z'));

        $freshRes = $dbStore->reserve([$freshWindow], 100, 60, $now);
        $dbStore->reconcile($freshRes, new AiTokenUsage(60, 40, 100), 100, $now);

        $this->assertSame(1, $dbStore->pruneExpired(90, $now));
        $this->assertSame(0, DB::table('tabula_ai_token_usage')->where('subject_key', 'u-old')->count());
        $this->assertSame(1, DB::table('tabula_ai_token_usage')->where('subject_key', 'u-fresh')->count());
    }

    public function test_database_store_locks_existing_rows_first_skips_redundant_inserts_and_retries_concurrency_errors(): void
    {
        $this->migrateTokenUsageTable();
        $store = new DatabaseAiTokenBudgetStore;
        $now = CarbonImmutable::parse('2026-12-09T12:00:00Z');
        $dailyReset = $now->startOfDay()->addDay();

        // 1. Rejected reserve() on missing windows must NOT create empty zero-counter rows.
        $zeroCap = new AiTokenBudgetWindow(AiTokenBudgetScope::UserDaily, 'u-zero', '2026-12-09', $dailyReset, 0, 't-1', 'user:zero');
        $smallCap = new AiTokenBudgetWindow(AiTokenBudgetScope::UserDaily, 'u-small', '2026-12-09', $dailyReset, 50, 't-1', 'user:small');

        $this->assertFalse($store->reserve([$zeroCap], 0, 120, $now)->admitted);
        $this->assertFalse($store->reserve([$smallCap], 100, 120, $now)->admitted);
        $this->assertSame(0, DB::table('tabula_ai_token_usage')->count());

        // Mixed: existing exhausted tenant row + missing user row must NOT create user row on rejection.
        $tenantCap = new AiTokenBudgetWindow(AiTokenBudgetScope::TenantDaily, 't-exhausted', '2026-12-09', $dailyReset, 100, 't-1', null);
        $seedRes = $store->reserve([$tenantCap], 100, 120, $now);
        $this->assertTrue($seedRes->admitted);
        $store->reconcile($seedRes, new AiTokenUsage(60, 40, 100), 100, $now);

        $newUser = new AiTokenBudgetWindow(AiTokenBudgetScope::UserDaily, 'u-new-in-full-tenant', '2026-12-09', $dailyReset, 1000, 't-1', 'user:new');
        $mixedDenied = $store->reserve([$newUser, $tenantCap], 50, 120, $now);
        $this->assertFalse($mixedDenied->admitted);
        $this->assertSame(AiTokenBudgetScope::TenantDaily, $mixedDenied->exceededScope);
        $this->assertSame(0, DB::table('tabula_ai_token_usage')->where('subject_key', 'u-new-in-full-tenant')->count());

        // 2. Existing rows issue ZERO insert queries on reserve(), reconcile(), and markThresholdNotifiedIfUnset().
        $existingUser = new AiTokenBudgetWindow(AiTokenBudgetScope::UserDaily, 'u-existing', '2026-12-09', $dailyReset, 1000, 't-1', 'user:existing');
        $existingTenant = new AiTokenBudgetWindow(AiTokenBudgetScope::TenantDaily, 't-existing', '2026-12-09', $dailyReset, 2000, 't-1', null);
        $firstRes = $store->reserve([$existingUser, $existingTenant], 100, 120, $now);
        $this->assertTrue($firstRes->admitted);
        $store->reconcile($firstRes, new AiTokenUsage(70, 30, 100), 100, $now);

        DB::enableQueryLog();
        DB::flushQueryLog();

        $secondRes = $store->reserve([$existingUser, $existingTenant], 100, 120, $now);
        $this->assertTrue($secondRes->admitted);
        $store->reconcile($secondRes, new AiTokenUsage(400, 400, 800), 800, $now);
        $this->assertTrue($store->markThresholdNotifiedIfUnset($existingUser, 80, $now));
        $this->assertFalse($store->markThresholdNotifiedIfUnset($existingUser, 80, $now));

        $queries = array_map(
            static fn (array $entry): string => (string) ($entry['query'] ?? ''),
            DB::getQueryLog(),
        );
        DB::disableQueryLog();

        $insertQueries = array_filter(
            $queries,
            static fn (string $sql): bool => preg_match('/^\s*insert\b/i', $sql) === 1,
        );
        $this->assertSame([], array_values($insertQueries));

        // 3. Zero-estimate reserve() skips creating empty rows until reconcile() bills actual usage.
        $zeroEstWindow = new AiTokenBudgetWindow(AiTokenBudgetScope::UserDaily, 'u-zero-est', '2026-12-09', $dailyReset, 1000, 't-1', 'user:zero-est');
        $zeroEstRes = $store->reserve([$zeroEstWindow], 0, 120, $now);
        $this->assertTrue($zeroEstRes->admitted);
        $this->assertSame(0, DB::table('tabula_ai_token_usage')->where('subject_key', 'u-zero-est')->count());

        $zeroEstSnaps = $store->reconcile($zeroEstRes, new AiTokenUsage(50, 25, 75), 75, $now);
        $this->assertSame(75, $zeroEstSnaps[0]->usedTokens);
        $this->assertSame(1, $zeroEstSnaps[0]->requestCount);

        // 4. Duplicate windows in a single call are deduplicated cleanly without double-billing.
        $dupWindow = new AiTokenBudgetWindow(AiTokenBudgetScope::UserDaily, 'u-dup', '2026-12-09', $dailyReset, 1000, 't-1', 'user:dup');
        $dupRes = $store->reserve([$dupWindow, $dupWindow], 100, 120, $now);
        $this->assertTrue($dupRes->admitted);
        $dupSnaps = $store->reconcile($dupRes, new AiTokenUsage(60, 40, 100), 100, $now);
        $this->assertCount(2, $dupSnaps);
        $this->assertSame(100, $dupSnaps[0]->usedTokens);
        $this->assertSame(1, $dupSnaps[0]->requestCount);

        // 5. Transaction retry (attempts: 3) recovers from a transient concurrency deadlock during first-row creation.
        $retryWindow = new AiTokenBudgetWindow(AiTokenBudgetScope::UserDaily, 'u-deadlock-retry', '2026-12-09', $dailyReset, 1000, 't-1', 'user:retry');
        $deadlockTriggered = false;
        DB::listen(static function (QueryExecuted $query) use (&$deadlockTriggered): void {
            if (! $deadlockTriggered && str_contains($query->sql, 'insert') && str_contains($query->sql, 'tabula_ai_token_usage')) {
                $deadlockTriggered = true;

                throw new PDOException('Deadlock found when trying to get lock', 40001);
            }
        });

        $retriedRes = $store->reserve([$retryWindow], 150, 120, $now);
        $this->assertTrue($deadlockTriggered);
        $this->assertTrue($retriedRes->admitted);
        $this->assertSame(150, $store->snapshot($retryWindow, $now)->reservedTokens);

        // 6. Post-insert re-check catches usage committed concurrently before re-locking missing rows.
        $raceWindow = new AiTokenBudgetWindow(AiTokenBudgetScope::UserDaily, 'u-insert-race', '2026-12-09', $dailyReset, 100, 't-1', 'user:race');
        $raceSimulated = false;
        DB::listen(static function (QueryExecuted $query) use (&$raceSimulated): void {
            if (! $raceSimulated && str_contains($query->sql, 'insert') && str_contains($query->sql, 'tabula_ai_token_usage')) {
                $raceSimulated = true;
                DB::table('tabula_ai_token_usage')
                    ->where('subject_key', 'u-insert-race')
                    ->update(['billable_tokens' => 80]);
            }
        });

        $raceRes = $store->reserve([$raceWindow], 60, 120, $now);
        $this->assertTrue($raceSimulated);
        $this->assertFalse($raceRes->admitted);
        $this->assertSame(AiTokenBudgetScope::UserDaily, $raceRes->exceededScope);
        $this->assertSame(0, $store->snapshot($raceWindow, $now)->reservedTokens);
    }

    public function test_budget_manager_resolves_builtin_and_custom_extension_stores(): void
    {
        $manager = $this->app->make(AiTokenBudgetManager::class);

        $this->assertInstanceOf(NullAiTokenBudgetStore::class, $manager->driver('null'));
        $this->assertInstanceOf(CacheAiTokenBudgetStore::class, $manager->driver('cache'));
        $this->assertInstanceOf(ArrayAiTokenBudgetStore::class, $manager->driver('array'));
        $this->assertInstanceOf(DatabaseAiTokenBudgetStore::class, $manager->driver('database'));
        $this->assertSame($manager->driver('array'), $manager->driver('array'));

        $custom = new ArrayAiTokenBudgetStore;
        Tabula::extendAiTokenBudgetStore('custom_mem', static fn (): AiTokenBudgetStore => $custom);
        $this->assertSame($custom, $manager->driver('custom_mem'));
    }

    private function makeLocklessCacheStore(): CacheStoreContract
    {
        return new class implements CacheStoreContract
        {
            /** @var array<string, mixed> */
            private array $items = [];

            public function get($key): mixed
            {
                return $this->items[$key] ?? null;
            }

            public function many(array $keys): array
            {
                $out = [];
                foreach ($keys as $k) {
                    $out[$k] = $this->items[$k] ?? null;
                }

                return $out;
            }

            public function put($key, $value, $seconds): bool
            {
                $this->items[$key] = $value;

                return true;
            }

            public function putMany(array $values, $seconds): bool
            {
                foreach ($values as $k => $v) {
                    $this->items[$k] = $v;
                }

                return true;
            }

            public function increment($key, $value = 1): int|bool
            {
                $next = ((int) ($this->items[$key] ?? 0)) + (int) $value;
                $this->items[$key] = $next;

                return $next;
            }

            public function decrement($key, $value = 1): int|bool
            {
                $next = ((int) ($this->items[$key] ?? 0)) - (int) $value;
                $this->items[$key] = $next;

                return $next;
            }

            public function forever($key, $value): bool
            {
                $this->items[$key] = $value;

                return true;
            }

            public function touch($key, $seconds): bool
            {
                return array_key_exists($key, $this->items);
            }

            public function forget($key): bool
            {
                unset($this->items[$key]);

                return true;
            }

            public function flush(): bool
            {
                $this->items = [];

                return true;
            }

            public function getPrefix(): string
            {
                return '';
            }
        };
    }
}

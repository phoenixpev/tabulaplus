<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tabula\AbstractTable;
use Tabula\Columns\TextColumn;
use Tabula\Contracts\ExportQuotaStore;
use Tabula\Enums\ExecutionMode;
use Tabula\Events\TableExportQuotaExceeded;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\Governance\DatabaseExportQuotaStore;
use Tabula\Exports\Governance\ExportApprovalConfig;
use Tabula\Exports\Governance\ExportGovernanceConfig;
use Tabula\Exports\Governance\ExportQuotaConfig;
use Tabula\Exports\Governance\QuotaDecision;
use Tabula\Exports\Governance\QuotaSnapshot;
use Tabula\Jobs\GenerateTableExportJob;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class ExportGovernanceQuotaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        Storage::fake('local');
        config()->set('tabula.routing.export_throttle', null);

        $migration = require __DIR__.'/../../database/migrations/create_tabula_export_quota_events_table.php.stub';
        $migration->up();
    }

    protected function tearDown(): void
    {
        QuotaOrdersTable::$allowExport = true;
        QuotaOrdersTable::$mode = ExecutionMode::Sync;
        config()->set('tabula.exports.governance.tenant_resolver', null);

        parent::tearDown();
    }

    public function test_actor_and_tenant_quotas_enforce_caps_across_cache_and_database_drivers_with_window_reset_and_exemptions(): void
    {
        foreach (range(1, 3) as $i) {
            Order::create(['order_number' => "QTA-{$i}", 'status' => 'pending', 'amount_cents' => 100]);
        }

        Route::table('/quota-orders', QuotaOrdersTable::class)->name('quota.orders');

        foreach (['cache', 'database'] as $driver) {
            config()->set('tabula.exports.governance.quota_store', $driver);
            config()->set('tabula.exports.governance.tenant_resolver', null);

            $tenant = 'tenant-a';
            config()->set('tabula.exports.governance.tenant_resolver', static function () use (&$tenant): string {
                return $tenant;
            });

            $user1 = new GenericUser(['id' => 101, 'role' => 'user']);
            $user2 = new GenericUser(['id' => 102, 'role' => 'user']);
            $user3 = new GenericUser(['id' => 103, 'role' => 'user']);
            $admin = new GenericUser(['id' => 999, 'role' => 'super-admin']);

            // Initial schema + dynamic.export_quota check: schema_hash remains unchanged before and after exports!
            $initialPayload = $this->actingAs($user1)->getJson('/quota-orders')->assertOk();
            $initialHash = (string) $initialPayload->json('schema_hash');
            $initialPayload->assertJsonMissingPath('schema.exports.governance.quota_limits.used')
                ->assertJsonPath('dynamic.export_quota.0.scope', 'actor')
                ->assertJsonPath('dynamic.export_quota.0.limit', 5)
                ->assertJsonPath('dynamic.export_quota.0.remaining', 5);

            // Export 1 by user1 (3 rows): allowed (actor used=3/5, tenant-a used=3/7).
            $this->actingAs($user1)->postJson('/quota-orders/export', [
                'format' => 'csv',
                'scope' => 'filtered',
                'columns' => ['order_number'],
                'keys' => [],
                'excluded_keys' => [],
                'query' => [],
            ])->assertOk();

            $afterFirstPayload = $this->actingAs($user1)->getJson('/quota-orders')->assertOk();
            $this->assertSame($initialHash, $afterFirstPayload->json('schema_hash'));
            $afterFirstPayload->assertJsonPath('dynamic.export_quota.0.used', 3)
                ->assertJsonPath('dynamic.export_quota.0.remaining', 2);

            // Public embed strips dynamic.export_quota.
            $signedEmbedUrl = QuotaOrdersTable::signedEmbedUrl();
            $embedRes = $this->actingAs($user1)->getJson($signedEmbedUrl)->assertOk();
            $embedRes->assertJsonMissingPath('dynamic.export_quota');

            // Export 2 by user1 (3 more rows -> 6 > 5): 429 Too Many Requests + Retry-After + TableExportQuotaExceeded.
            Event::fake([TableExportQuotaExceeded::class]);

            $exceededRes = $this->actingAs($user1)->postJson('/quota-orders/export', [
                'format' => 'csv',
                'scope' => 'filtered',
                'columns' => ['order_number'],
                'keys' => [],
                'excluded_keys' => [],
                'query' => [],
            ]);

            $exceededRes->assertStatus(429)
                ->assertHeader('Retry-After')
                ->assertJsonPath('code', 'export_quota_exceeded')
                ->assertJsonPath('quota.scope', 'actor')
                ->assertJsonPath('quota.metric', 'rows')
                ->assertJsonPath('quota.limit', 5)
                ->assertJsonPath('quota.used', 3)
                ->assertJsonPath('quota.remaining', 2)
                ->assertJsonPath('quota.requested', 3);

            Event::assertDispatched(TableExportQuotaExceeded::class);

            // Tenant aggregation: user2 in tenant-a exports 3 rows (tenant-a used=6/7).
            $this->actingAs($user2)->postJson('/quota-orders/export', [
                'format' => 'csv',
                'scope' => 'filtered',
                'columns' => ['order_number'],
                'keys' => [],
                'excluded_keys' => [],
                'query' => [],
            ])->assertOk();

            // user3 in tenant-a tries 3 rows (6 + 3 = 9 > tenant limit 7): blocked by tenant cap!
            $this->actingAs($user3)->postJson('/quota-orders/export', [
                'format' => 'csv',
                'scope' => 'filtered',
                'columns' => ['order_number'],
                'keys' => [],
                'excluded_keys' => [],
                'query' => [],
            ])->assertStatus(429)
                ->assertJsonPath('code', 'export_quota_exceeded')
                ->assertJsonPath('quota.scope', 'tenant')
                ->assertJsonPath('quota.limit', 7)
                ->assertJsonPath('quota.used', 6);

            // Tenant isolation: user3 in tenant-b is completely unaffected.
            $tenant = 'tenant-b';
            $this->actingAs($user3)->postJson('/quota-orders/export', [
                'format' => 'csv',
                'scope' => 'filtered',
                'columns' => ['order_number'],
                'keys' => [],
                'excluded_keys' => [],
                'query' => [],
            ])->assertOk();

            // Exemption callback bypasses caps for super-admin even in tenant-a.
            $tenant = 'tenant-a';
            $this->actingAs($admin)->postJson('/quota-orders/export', [
                'format' => 'csv',
                'scope' => 'filtered',
                'columns' => ['order_number'],
                'keys' => [],
                'excluded_keys' => [],
                'query' => [],
            ])->assertOk();

            // Advancing past hourly window resets actor hourly cap cleanly (use fresh tenant so tenant-a daily cap doesn't block).
            $this->travel(3601)->seconds();
            $tenant = 'tenant-c';

            $afterResetPayload = $this->actingAs($user1)->getJson('/quota-orders')->assertOk();
            $afterResetPayload->assertJsonPath('dynamic.export_quota.0.scope', 'actor')
                ->assertJsonPath('dynamic.export_quota.0.used', 0)
                ->assertJsonPath('dynamic.export_quota.0.remaining', 5);

            $this->actingAs($user1)->postJson('/quota-orders/export', [
                'format' => 'csv',
                'scope' => 'filtered',
                'columns' => ['order_number'],
                'keys' => [],
                'excluded_keys' => [],
                'query' => [],
            ])->assertOk();

            // Travel forward to clear state before next driver iteration.
            $this->travel(86401)->seconds();
        }
    }

    public function test_rejected_approval_and_pre_stream_job_failure_release_reserved_quota_and_fail_closed_handles_store_outage(): void
    {
        foreach (range(1, 3) as $i) {
            Order::create(['order_number' => "REL-{$i}", 'status' => 'pending', 'amount_cents' => 100]);
        }

        Route::table('/quota-orders', QuotaOrdersTable::class)->name('quota.orders');
        Route::table('/quota-approval', QuotaWithApprovalTable::class)->name('quota.approval');

        $user = new GenericUser(['id' => 201, 'role' => 'user']);
        $approver = new GenericUser(['id' => 202, 'role' => 'approver']);

        // 1. Approval rejection releases reserved quota so user can retry.
        $pending = $this->actingAs($user)->postJson('/quota-approval/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertStatus(202);

        // While reserved (3/5), a second 3-row export fails with 429.
        $this->actingAs($user)->postJson('/quota-approval/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertStatus(429);

        // Rejecting releases the reservation.
        $this->actingAs($approver)->postJson('/quota-approval/export/'.$pending->json('export_id').'/reject', [
            'reason' => 'Wrong filter',
        ])->assertOk();

        // Retry now succeeds!
        $this->actingAs($user)->postJson('/quota-approval/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertStatus(202);

        // 2. Queued job failing before streaming ($processed === 0) releases reserved quota.
        QuotaOrdersTable::$mode = ExecutionMode::Queued;
        Queue::fake();

        $queuedUser = new GenericUser(['id' => 203, 'role' => 'user']);
        $this->actingAs($queuedUser)->postJson('/quota-orders/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertStatus(202);

        $pushed = Queue::pushedJobs()[GenerateTableExportJob::class][0]['job'];
        QuotaOrdersTable::$allowExport = false;

        try {
            $this->app->call([$pushed, 'handle']);
            $this->fail('Expected AuthorizationException on revoked export job.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        QuotaOrdersTable::$allowExport = true;
        QuotaOrdersTable::$mode = ExecutionMode::Sync;

        // Retry succeeds because failed job released quota!
        $this->actingAs($queuedUser)->postJson('/quota-orders/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertOk();

        // 3. Quota store outage obeys quota_fail_closed (503 when true, allowed when false).
        Schema::drop('tabula_export_quota_events');
        config()->set('tabula.exports.governance.quota_store', 'database');
        config()->set('tabula.exports.governance.quota_fail_closed', true);

        $this->actingAs($queuedUser)->postJson('/quota-orders/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertStatus(503)->assertJsonPath('code', 'export_quota_unavailable');

        config()->set('tabula.exports.governance.quota_fail_closed', false);
        $this->actingAs($queuedUser)->postJson('/quota-orders/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertOk();

        // 4. Custom quota store extension via Tabula::extendExportQuotaStore().
        Tabula::extendExportQuotaStore('custom_memory', static fn (): ExportQuotaStore => new class implements ExportQuotaStore
        {
            public function reserve(string $exportId, string $tableName, string $actorId, ?string $tenantScope, int $rowCount, array $rules): QuotaDecision
            {
                return new QuotaDecision(allowed: true);
            }

            public function commit(string $exportId, ?int $actualRowCount = null): void {}

            public function release(string $exportId): void {}

            public function snapshot(string $actorId, ?string $tenantScope, array $rules): QuotaSnapshot
            {
                return new QuotaSnapshot([]);
            }

            public function pruneExpired(): int
            {
                return 0;
            }
        });

        config()->set('tabula.exports.governance.quota_store', 'custom_memory');
        $this->actingAs($queuedUser)->postJson('/quota-orders/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertOk();
    }

    public function test_database_quota_store_acquires_tenant_then_actor_locks_and_queries_once_per_scope(): void
    {
        $events = [];
        $failActorLock = false;

        $spyStore = new class($events, $failActorLock) extends ArrayStore implements LockProvider
        {
            /** @param list<string> $events */
            public function __construct(
                private array &$events,
                private bool &$failActorLock,
            ) {}

            public function lock($name, $seconds = 0, $owner = null): Lock
            {
                $events = &$this->events;
                $failActor = &$this->failActorLock;

                return new class($name, $events, $failActor) implements Lock
                {
                    /** @param list<string> $events */
                    public function __construct(
                        private readonly string $name,
                        private array &$events,
                        private bool &$failActor,
                    ) {}

                    public function get($callback = null): mixed
                    {
                        return true;
                    }

                    public function block($seconds, $callback = null): mixed
                    {
                        $this->events[] = 'acquire:'.$this->name;

                        if ($this->failActor && str_contains($this->name, 'lock:')) {
                            $tenantHash = hash('sha256', 'tenant:tenant-lock');

                            if (! str_contains($this->name, $tenantHash)) {
                                throw new LockTimeoutException('Actor lock busy.');
                            }
                        }

                        return $callback !== null ? $callback() : true;
                    }

                    public function release(): bool
                    {
                        $this->events[] = 'release:'.$this->name;

                        return true;
                    }

                    public function owner(): string
                    {
                        return 'test-owner';
                    }

                    public function forceRelease(): void {}
                };
            }

            public function restoreLock($name, $owner): Lock
            {
                return $this->lock($name);
            }
        };

        Cache::extend('quota_spy', static fn (): CacheRepository => new CacheRepository($spyStore));
        config()->set('cache.stores.quota_spy', ['driver' => 'quota_spy']);
        config()->set('tabula.exports.governance.quota_cache_store', 'quota_spy');

        // 5 rules declared Actor-first, Tenant-second: store MUST lock & query Tenant before Actor, and only once per scope!
        $quotaConfig = ExportQuotaConfig::make()
            ->perActor(maxRowsPerHour: 3, maxRowsPerDay: 5, maxJobsPerDay: 2)
            ->perTenant(maxRowsPerDay: 100, maxJobsPerDay: 50);

        $store = new DatabaseExportQuotaStore(cacheStore: 'quota_spy');

        try {
            DB::flushQueryLog();
            DB::enableQueryLog();

            $decision1 = $store->reserve('01J00000000000000000000101', 'orders', 'user:1', 'tenant-lock', 3, $quotaConfig->getRules());

            $queries = DB::getQueryLog();
            DB::disableQueryLog();

            $this->assertTrue($decision1->allowed);

            $tenantLockName = 'tabula:export:quota:lock:'.hash('sha256', 'tenant:tenant-lock');
            $actorLockName = 'tabula:export:quota:lock:'.hash('sha256', 'actor:user:1');

            $this->assertSame([
                "acquire:{$tenantLockName}",
                "acquire:{$actorLockName}",
                "release:{$actorLockName}",
                "release:{$tenantLockName}",
            ], $events);

            $selectQueries = array_values(array_filter(
                $queries,
                static fn (array $q): bool => str_starts_with(strtolower(ltrim((string) $q['query'])), 'select')
                    && str_contains((string) $q['query'], 'tabula_export_quota_events'),
            ));

            // Exactly 2 SELECT queries (1 Tenant, 1 Actor) instead of 5, ordered Tenant before Actor.
            $this->assertCount(2, $selectQueries);
            $this->assertStringContainsString('tenant_scope', (string) $selectQueries[0]['query']);
            $this->assertStringContainsString('actor_id', (string) $selectQueries[1]['query']);

            // Multi-window accuracy from single max-window query:
            // Travel 3601s -> hourly window (3600s) expired, 24h daily window still holds 3 rows / 1 job.
            $this->travel(3601)->seconds();
            $deniedDailyRows = $store->reserve('01J00000000000000000000102', 'orders', 'user:1', 'tenant-lock', 3, $quotaConfig->getRules());
            $this->assertFalse($deniedDailyRows->allowed);
            $this->assertSame(86400, $deniedDailyRows->violatedRule?->windowSeconds);
            $this->assertSame('rows', $deniedDailyRows->violatedRule?->metric);

            $allowedWithinDaily = $store->reserve('01J00000000000000000000103', 'orders', 'user:1', 'tenant-lock', 2, $quotaConfig->getRules());
            $this->assertTrue($allowedWithinDaily->allowed);

            // 2 jobs already used today -> 3rd job denied by maxJobsPerDay.
            $deniedDailyJobs = $store->reserve('01J00000000000000000000104', 'orders', 'user:1', 'tenant-lock', 0, $quotaConfig->getRules());
            $this->assertFalse($deniedDailyJobs->allowed);
            $this->assertSame('jobs', $deniedDailyJobs->violatedRule?->metric);

            // If second lock acquisition throws LockTimeoutException, first (tenant) lock is still cleanly released.
            $events = [];
            $failActorLock = true;

            try {
                $store->reserve('01J00000000000000000000105', 'orders', 'user:1', 'tenant-lock', 1, $quotaConfig->getRules());
                $this->fail('Expected LockTimeoutException.');
            } catch (LockTimeoutException) {
                $this->addToAssertionCount(1);
            }

            $this->assertSame([
                "acquire:{$tenantLockName}",
                "acquire:{$actorLockName}",
                "release:{$tenantLockName}",
            ], $events);
        } finally {
            DB::disableQueryLog();
            config()->set('tabula.exports.governance.quota_cache_store', null);
        }
    }
}

final class QuotaOrdersTable extends AbstractTable
{
    public static bool $allowExport = true;

    public static ExecutionMode $mode = ExecutionMode::Sync;

    public function configure(TableConfig $config): void
    {
        $config->publicEmbed(true);
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv'])
            ->mode(self::$mode)
            ->authorize(static fn (): bool => self::$allowExport)
            ->governance(
                ExportGovernanceConfig::make()
                    ->quota(
                        ExportQuotaConfig::make()
                            ->perActor(maxRowsPerHour: 5, maxRowsPerDay: 20, maxJobsPerDay: 10)
                            ->perTenant(maxRowsPerDay: 7, maxJobsPerDay: 20)
                            ->exemptWhen(static fn (Request $r): bool => ($r->user()->role ?? null) === 'super-admin')
                            ->showInModal(true)
                    )
            );
    }
}

final class QuotaWithApprovalTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv'])
            ->mode(ExecutionMode::Sync)
            ->governance(
                ExportGovernanceConfig::make()
                    ->quota(
                        ExportQuotaConfig::make()
                            ->perActor(maxRowsPerHour: 5)
                    )
                    ->approval(
                        ExportApprovalConfig::make()
                            ->rowThreshold(1)
                            ->authorizeApprover(static fn (Request $r): bool => ($r->user()->role ?? null) === 'approver')
                    )
            );
    }
}

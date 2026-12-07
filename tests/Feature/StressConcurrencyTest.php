<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Actions\ActionResult;
use Tabula\Actions\BulkAction;
use Tabula\Columns\Column;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\DataSources\EloquentDataSource;
use Tabula\Enums\CountStrategy;
use Tabula\Filters\SelectFilter;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableRequestValidator;
use Tabula\Query\TableResponseCache;
use Tabula\TableConfig;
use Tabula\Tabs\TabCountResolver;
use Tabula\Tabs\TableTab;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\Team;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class StressConcurrencyTest extends TestCase
{
    private string $replicaFile = '';

    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        ConcurrencyOrdersTable::$executionCount = 0;
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        ConcurrencyOrdersTable::$executionCount = 0;

        if ($this->replicaFile !== '') {
            DB::purge('concurrency_read_replica');

            if (file_exists($this->replicaFile)) {
                @unlink($this->replicaFile);
            }
        }

        parent::tearDown();
    }

    public function test_optimistic_locking_returns_409_with_fresh_row_on_concurrent_stale_version(): void
    {
        $order = Order::create([
            'order_number' => 'OPT-1',
            'status' => 'pending',
            'notes' => 'Initial text',
            'amount_cents' => 1000,
        ]);

        Route::table('/conc-orders', ConcurrencyOrdersTable::class)->name('conc.orders');

        $actorA = new GenericUser(['id' => 1, 'name' => 'Actor A']);
        $actorB = new GenericUser(['id' => 2, 'name' => 'Actor B']);

        $initial = $this->actingAs($actorA)->getJson('/conc-orders')->assertOk();
        $rowKey = (string) $initial->json('data.0._key');
        $v0 = (string) $initial->json('data.0._version');

        // Advance clock so updated_at changes deterministically on the first write.
        $this->travel(5)->seconds();

        // First concurrent edit succeeds and advances _version.
        $first = $this->actingAs($actorA)->postJson('/conc-orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'notes',
            'interaction' => 'update',
            'version' => $v0,
            'payload' => ['value' => 'Actor A Commit'],
        ]);
        $first->assertOk()
            ->assertJsonPath('row.cells.notes', 'Actor A Commit');

        $v1 = (string) $first->json('row._version');
        $this->assertNotSame($v0, $v1);

        // Second concurrent edit using stale $v0 must return 409 with fresh row state & new version.
        $second = $this->actingAs($actorB)->postJson('/conc-orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'notes',
            'interaction' => 'update',
            'version' => $v0,
            'payload' => ['value' => 'Actor B Overwrite'],
        ]);
        $second->assertStatus(409)
            ->assertJsonPath('code', 'version_conflict')
            ->assertJsonPath('row._key', $rowKey)
            ->assertJsonPath('row._version', $v1)
            ->assertJsonPath('row.cells.notes', 'Actor A Commit');

        $this->assertSame('Actor A Commit', $order->fresh()->notes);

        // Retry with fresh $v1 succeeds.
        $this->actingAs($actorB)->postJson('/conc-orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'notes',
            'interaction' => 'update',
            'version' => $v1,
            'payload' => ['value' => 'Actor B Merged'],
        ])->assertOk()
            ->assertJsonPath('row.cells.notes', 'Actor B Merged');
    }

    public function test_row_edit_lock_blocks_other_actors_expires_after_ttl_and_releases_cleanly(): void
    {
        $order = Order::create([
            'order_number' => 'LOCK-1',
            'status' => 'pending',
            'notes' => 'Start',
        ]);

        Route::table('/conc-orders', ConcurrencyOrdersTable::class)->name('conc.orders');

        $actorA = new GenericUser(['id' => 11, 'name' => 'Actor One']);
        $actorB = new GenericUser(['id' => 22, 'name' => 'Actor Two']);

        $list = $this->actingAs($actorA)->getJson('/conc-orders')->assertOk();
        $rowKey = (string) $list->json('data.0._key');
        $version = (string) $list->json('data.0._version');

        // Actor A acquires lock.
        $acquire = $this->actingAs($actorA)->postJson('/conc-orders/set', [
            'operation' => 'acquire_lock',
            'row_key' => $rowKey,
        ])->assertOk()
            ->assertJsonPath('acquired', true);

        $releaseUrl = (string) $acquire->json('release_url');
        $this->assertNotSame('', $releaseUrl);

        // Actor B sees locked_by and is rejected across acquire_lock, inline edit, and batch edit.
        $this->actingAs($actorB)->getJson('/conc-orders')
            ->assertOk()
            ->assertJsonPath('data.0._locked_by.name', 'Actor One');

        $this->actingAs($actorB)->postJson('/conc-orders/set', [
            'operation' => 'acquire_lock',
            'row_key' => $rowKey,
        ])->assertStatus(409)
            ->assertJsonPath('code', 'row_locked');

        $this->actingAs($actorB)->postJson('/conc-orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'notes',
            'interaction' => 'update',
            'version' => $version,
            'payload' => ['value' => 'Hijack Attempt'],
        ])->assertStatus(409)
            ->assertJsonPath('code', 'row_locked');

        $this->actingAs($actorB)->postJson('/conc-orders/set', [
            'operation' => 'batch_component_interaction',
            'changes' => [[
                'row_key' => $rowKey,
                'column' => 'notes',
                'interaction' => 'update',
                'version' => $version,
                'payload' => ['value' => 'Batch Hijack'],
            ]],
        ])->assertStatus(409)
            ->assertJsonPath('code', 'row_locked');

        // Lock TTL expires after 30s -> Actor B can acquire lock cleanly.
        $this->travel(35)->seconds();

        $this->actingAs($actorB)->postJson('/conc-orders/set', [
            'operation' => 'acquire_lock',
            'row_key' => $rowKey,
        ])->assertOk()
            ->assertJsonPath('acquired', true);

        // Explicit release_lock lets Actor A acquire again, and signed beacon release frees Actor B to edit.
        $this->actingAs($actorB)->postJson('/conc-orders/set', [
            'operation' => 'release_lock',
            'row_key' => $rowKey,
        ])->assertOk()
            ->assertJsonPath('released', true);

        $reAcquire = $this->actingAs($actorA)->postJson('/conc-orders/set', [
            'operation' => 'acquire_lock',
            'row_key' => $rowKey,
        ])->assertOk();
        $secondReleaseUrl = (string) $reAcquire->json('release_url');

        $this->actingAs($actorA)->post($secondReleaseUrl, ['row_key' => $rowKey])
            ->assertOk()
            ->assertJsonPath('released', true);

        $this->actingAs($actorB)->postJson('/conc-orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'notes',
            'interaction' => 'update',
            'version' => $version,
            'payload' => ['value' => 'Clean Edit After Release'],
        ])->assertOk()
            ->assertJsonPath('row.cells.notes', 'Clean Edit After Release');

        $this->assertSame('Clean Edit After Release', $order->fresh()->notes);
    }

    public function test_selection_drift_conflict_override_and_idempotency_key_replay_executes_once(): void
    {
        $alpha = Team::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $beta = Team::create(['name' => 'Beta', 'slug' => 'beta']);

        $a1 = Order::create(['team_id' => $alpha->id, 'order_number' => 'DR-1', 'status' => 'pending']);
        $a2 = Order::create(['team_id' => $alpha->id, 'order_number' => 'DR-2', 'status' => 'pending']);
        $b1 = Order::create(['team_id' => $beta->id, 'order_number' => 'BETA-1', 'status' => 'pending']);

        Route::table('/conc-orders', ConcurrencyOrdersTable::class)->name('conc.orders');
        Route::model('team', Team::class);
        Route::table('/t-conc/{team}/orders', TenantConcurrencyOrdersTable::class)
            ->name('t.conc.orders')
            ->scopeBindings();

        $user = new GenericUser(['id' => 33, 'name' => 'Bulk Operator']);
        $this->actingAs($user);

        // Concurrent insert invalidates user's stale expected_count = 2.
        $a3 = Order::create(['team_id' => $alpha->id, 'order_number' => 'DR-3', 'status' => 'pending']);

        $driftPayload = [
            'scope' => 'bulk',
            'action' => 'mark_reviewed',
            'select_all_matching' => true,
            'expected_count' => 2,
            'query' => [
                'filters' => ['status' => 'pending'],
            ],
        ];

        // 409 selection_drift returned without executing the bulk action (3 total in ConcurrencyOrdersTable unscoped + b1 = 4!).
        // Limit to team alpha via TenantConcurrencyOrdersTable for exact count = 3.
        $driftRes = $this->postJson('/t-conc/alpha/orders/action', $driftPayload);
        $driftRes->assertStatus(409)
            ->assertJsonPath('code', 'selection_drift')
            ->assertJsonPath('expected_count', 2)
            ->assertJsonPath('actual_count', 3);

        $this->assertSame(0, ConcurrencyOrdersTable::$executionCount);
        $this->assertSame('pending', $a1->fresh()->status);

        // Override with actual expected_count = 3 + Idempotency-Key -> executes strictly once.
        $overridePayload = [
            ...$driftPayload,
            'expected_count' => 3,
        ];

        $first = $this->postJson('/t-conc/alpha/orders/action', $overridePayload, [
            'Idempotency-Key' => 'bulk-drift-key-1',
        ]);
        $first->assertOk()
            ->assertJsonPath('ok', true);
        $this->assertFalse($first->headers->has('Idempotent-Replayed'));
        $this->assertSame(1, ConcurrencyOrdersTable::$executionCount);
        $this->assertSame('reviewed', $a1->fresh()->status);
        $this->assertSame('reviewed', $a2->fresh()->status);
        $this->assertSame('reviewed', $a3->fresh()->status);
        $this->assertSame('pending', $b1->fresh()->status);

        // Idempotent replay with identical key & payload returns cached 200 without re-executing handler.
        Order::query()->where('team_id', $alpha->id)->update(['status' => 'reverted_check']);
        $replay = $this->postJson('/t-conc/alpha/orders/action', $overridePayload, [
            'Idempotency-Key' => 'bulk-drift-key-1',
        ]);
        $replay->assertOk()
            ->assertHeader('Idempotent-Replayed', 'true')
            ->assertJsonPath('ok', true);
        $this->assertSame(1, ConcurrencyOrdersTable::$executionCount);
        $this->assertSame('reverted_check', $a1->fresh()->status);

        // Same key with mismatched payload -> 422 idempotency_key_reused.
        $this->postJson('/t-conc/alpha/orders/action', [
            ...$overridePayload,
            'expected_count' => 99,
        ], [
            'Idempotency-Key' => 'bulk-drift-key-1',
        ])->assertStatus(422)
            ->assertJsonPath('code', 'idempotency_key_reused');

        // Different tenant route using the same Idempotency-Key must NOT cross-replay Alpha's cached result.
        $betaRes = $this->postJson('/t-conc/beta/orders/action', [
            'scope' => 'bulk',
            'action' => 'mark_reviewed',
            'select_all_matching' => true,
            'expected_count' => 1,
            'query' => ['filters' => ['status' => 'pending']],
        ], [
            'Idempotency-Key' => 'bulk-drift-key-1',
        ]);
        $betaRes->assertOk();
        $this->assertFalse($betaRes->headers->has('Idempotent-Replayed'));
        $this->assertSame(2, ConcurrencyOrdersTable::$executionCount);
        $this->assertSame('reviewed', $b1->fresh()->status);
    }

    public function test_simulated_read_replica_lag_respects_x_tabula_fresh_header_and_sticky_write_session(): void
    {
        $this->replicaFile = sys_get_temp_dir().'/tabula_conc_replica_'.uniqid('', true).'.sqlite';
        touch($this->replicaFile);

        config()->set('database.connections.concurrency_read_replica', [
            'driver' => 'sqlite',
            'database' => $this->replicaFile,
            'prefix' => '',
        ]);

        $primaryOrder = Order::create([
            'order_number' => 'PRIMARY-FRESH',
            'status' => 'pending',
            'notes' => 'Primary write row',
            'amount_cents' => 500,
        ]);

        DB::connection('concurrency_read_replica')->statement(
            'CREATE TABLE orders (id INTEGER PRIMARY KEY AUTOINCREMENT, team_id INTEGER NULL, customer_id INTEGER NULL, order_number TEXT, status TEXT, amount_cents INTEGER DEFAULT 0, currency TEXT DEFAULT "USD", is_priority INTEGER DEFAULT 0, ordered_at TEXT NULL, shipped_at TEXT NULL, due_at TEXT NULL, notes TEXT NULL, internal_secret TEXT NULL, metadata TEXT NULL, deleted_at TEXT NULL, created_at TEXT NULL, updated_at TEXT NULL)'
        );
        DB::connection('concurrency_read_replica')->table('orders')->insert([
            'id' => $primaryOrder->id,
            'order_number' => 'REPLICA-LAGGING',
            'status' => 'pending',
            'notes' => 'Stale replica row',
            'amount_cents' => 500,
            'currency' => 'USD',
        ]);

        Route::table('/replica-conc/orders', ReplicatedConcurrencyOrdersTable::class)->name('replica.conc.orders');

        // Normal GET hits lagging read replica.
        $replicaRes = $this->getJson('/replica-conc/orders')->assertOk();
        $replicaRes->assertJsonPath('data.0.cells.order_number', 'REPLICA-LAGGING')
            ->assertJsonPath('data.0.cells.notes', 'Stale replica row');

        $rowKey = (string) $replicaRes->json('data.0._key');

        // X-Tabula-Fresh: 1 forces write connection and bypasses response cache.
        $this->getJson('/replica-conc/orders', ['X-Tabula-Fresh' => '1'])
            ->assertOk()
            ->assertJsonPath('data.0.cells.order_number', 'PRIMARY-FRESH')
            ->assertJsonPath('data.0.cells.notes', 'Primary write row');

        // Mutation triggers sticky primary write session cookie/session flag so immediate reload sees updated primary.
        $this->postJson('/replica-conc/orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'notes',
            'interaction' => 'update',
            'payload' => ['value' => 'Updated primary row'],
        ])->assertOk()
            ->assertJsonPath('row.cells.notes', 'Updated primary row');

        $this->assertSame('Updated primary row', $primaryOrder->fresh()->notes);

        $this->getJson('/replica-conc/orders')
            ->assertOk()
            ->assertJsonPath('data.0.cells.order_number', 'PRIMARY-FRESH')
            ->assertJsonPath('data.0.cells.notes', 'Updated primary row');
    }

    public function test_x_tabula_fresh_and_sticky_write_session_bypass_cached_row_and_tab_counts(): void
    {
        $this->replicaFile = sys_get_temp_dir().'/tabula_conc_replica_'.uniqid('', true).'.sqlite';
        touch($this->replicaFile);

        config()->set('database.connections.concurrency_read_replica', [
            'driver' => 'sqlite',
            'database' => $this->replicaFile,
            'prefix' => '',
        ]);

        // Primary has 3 orders (2 pending, 1 completed).
        $p1 = Order::create([
            'order_number' => 'PRIMARY-1',
            'status' => 'pending',
            'notes' => 'Primary 1',
            'amount_cents' => 500,
        ]);
        Order::create([
            'order_number' => 'PRIMARY-2',
            'status' => 'pending',
            'notes' => 'Primary 2',
            'amount_cents' => 600,
        ]);
        Order::create([
            'order_number' => 'PRIMARY-3',
            'status' => 'completed',
            'notes' => 'Primary 3',
            'amount_cents' => 700,
        ]);

        // Lagging replica only has 1 pending order (0 completed).
        DB::connection('concurrency_read_replica')->statement(
            'CREATE TABLE orders (id INTEGER PRIMARY KEY AUTOINCREMENT, team_id INTEGER NULL, customer_id INTEGER NULL, order_number TEXT, status TEXT, amount_cents INTEGER DEFAULT 0, currency TEXT DEFAULT "USD", is_priority INTEGER DEFAULT 0, ordered_at TEXT NULL, shipped_at TEXT NULL, due_at TEXT NULL, notes TEXT NULL, internal_secret TEXT NULL, metadata TEXT NULL, deleted_at TEXT NULL, created_at TEXT NULL, updated_at TEXT NULL)'
        );
        DB::connection('concurrency_read_replica')->table('orders')->insert([
            'id' => $p1->id,
            'order_number' => 'REPLICA-1',
            'status' => 'pending',
            'notes' => 'Stale replica row',
            'amount_cents' => 500,
            'currency' => 'USD',
        ]);

        Route::table('/replica-cached-counts/orders', CachedReplicatedCountsOrdersTable::class)
            ->name('replica.cached.orders');

        $actorA = new GenericUser(['id' => 101, 'name' => 'Actor A']);

        // 1. Normal GET hits lagging replica and populates QueryCacheBuffer with stale counts (1 total, 1 pending, 0 completed).
        $replicaRes = $this->actingAs($actorA)
            ->getJson('/replica-cached-counts/orders')
            ->assertOk();

        $replicaRes->assertJsonPath('meta.total', 1)
            ->assertJsonPath('dynamic.tab_counts.all', 1)
            ->assertJsonPath('dynamic.tab_counts.pending', 1)
            ->assertJsonPath('dynamic.tab_counts.completed', 0);

        // (a) X-Tabula-Fresh: 1 bypasses TableResponseCache, read replica, AND QueryCacheBuffer cached row/tab counts.
        $freshRes = $this->actingAs($actorA)
            ->getJson('/replica-cached-counts/orders', ['X-Tabula-Fresh' => '1'])
            ->assertOk();

        $freshRes->assertJsonPath('meta.total', 3)
            ->assertJsonPath('dynamic.tab_counts.all', 3)
            ->assertJsonPath('dynamic.tab_counts.pending', 2)
            ->assertJsonPath('dynamic.tab_counts.completed', 1)
            ->assertJsonPath('data.0.cells.order_number', 'PRIMARY-1');

        // Direct EloquentDataSource & TabCountResolver calls ($cacheBuffer = null) also bypass cached preload on X-Tabula-Fresh: 1.
        $table = new CachedReplicatedCountsOrdersTable;
        $config = new TableConfig;
        $table->configure($config);
        $staleReq = Request::create('/replica-cached-counts/orders', 'GET');
        $staleReq->setUserResolver(static fn () => $actorA);
        $state = (new TableRequestValidator)->validate($table, $config, $staleReq);
        $staleContext = new TableQueryContext(
            table: $table,
            config: $config,
            state: $state,
            request: $staleReq,
            visibleColumns: $table->columns(),
            visibleFilters: $table->filters(),
            endpoint: 'get',
        );

        // Re-seed stale counts into QueryCacheBuffer from replica using direct resolver/data source.
        TableResponseCache::flushIfConfigured($table, $config);
        $ds = new EloquentDataSource($table);
        $staleDsResult = $ds->execute($staleContext);
        $staleTabCounts = (new TabCountResolver)->resolve(new TableQueryEngine, $staleContext, $table->tabs());
        $this->assertSame(1, $staleDsResult->total);
        $this->assertSame(['pending' => 1, 'completed' => 0, 'all' => 1], $staleTabCounts);

        $freshReq = Request::create('/replica-cached-counts/orders', 'GET', server: ['HTTP_X_TABULA_FRESH' => '1']);
        $freshReq->setUserResolver(static fn () => $actorA);
        $freshContext = new TableQueryContext(
            table: $table,
            config: $config,
            state: $state,
            request: $freshReq,
            visibleColumns: $table->columns(),
            visibleFilters: $table->filters(),
            endpoint: 'get',
        );
        $freshDsResult = $ds->execute($freshContext);
        $freshTabCounts = (new TabCountResolver)->resolve(new TableQueryEngine, $freshContext, $table->tabs());
        $this->assertSame(3, $freshDsResult->total);
        $this->assertSame(['pending' => 2, 'completed' => 1, 'all' => 3], $freshTabCounts);

        // Non-fresh direct call sees the refreshed cache values written by the fresh read above.
        $refreshedDsResult = $ds->execute($staleContext);
        $refreshedTabCounts = (new TabCountResolver)->resolve(new TableQueryEngine, $staleContext, $table->tabs());
        $this->assertSame(3, $refreshedDsResult->total);
        $this->assertSame(['pending' => 2, 'completed' => 1, 'all' => 3], $refreshedTabCounts);

        // (b) Mutation sets Actor A's sticky write session ('tabula.fresh.{table}').
        $rowKey = (string) $freshRes->json('data.0._key');

        $this->actingAs($actorA)->postJson('/replica-cached-counts/orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $rowKey,
            'column' => 'notes',
            'interaction' => 'update',
            'payload' => ['value' => 'Updated primary row'],
        ])->assertOk()
            ->assertJsonPath('row.cells.notes', 'Updated primary row');

        // Add a 4th pending order on primary while replica still has only 1 order.
        Order::create([
            'order_number' => 'PRIMARY-4',
            'status' => 'pending',
            'notes' => 'Primary 4',
            'amount_cents' => 800,
        ]);

        // Preserve Actor A's sticky session timestamp, then simulate a second session without sticky flag re-populating stale replica counts.
        $freshSessionKey = 'tabula.fresh.'.$table->name();
        $stickyExpiresAt = $this->app['session.store']->get($freshSessionKey);
        $this->assertNotNull($stickyExpiresAt);

        $this->app['session.store']->forget($freshSessionKey);
        $nonStickyRes = $this->actingAs($actorA)
            ->getJson('/replica-cached-counts/orders')
            ->assertOk();
        $nonStickyRes->assertJsonPath('meta.total', 1)
            ->assertJsonPath('dynamic.tab_counts.all', 1)
            ->assertJsonPath('dynamic.tab_counts.pending', 1)
            ->assertJsonPath('dynamic.tab_counts.completed', 0);

        // Restore Actor A's sticky session; next GET (without X-Tabula-Fresh) must bypass QueryCacheBuffer & see fresh primary counts.
        $this->app['session.store']->put($freshSessionKey, $stickyExpiresAt);
        $stickyRes = $this->actingAs($actorA)
            ->getJson('/replica-cached-counts/orders')
            ->assertOk();
        $stickyRes->assertJsonPath('meta.total', 4)
            ->assertJsonPath('dynamic.tab_counts.all', 4)
            ->assertJsonPath('dynamic.tab_counts.pending', 3)
            ->assertJsonPath('dynamic.tab_counts.completed', 1)
            ->assertJsonPath('data.0.cells.notes', 'Updated primary row');

        // Subsequent non-fresh read (sticky session expired) sees the refreshed cache values flushed by the sticky read.
        $this->app['session.store']->forget($freshSessionKey);
        $afterRefreshRes = $this->actingAs($actorA)
            ->getJson('/replica-cached-counts/orders')
            ->assertOk();
        $afterRefreshRes->assertJsonPath('meta.total', 4)
            ->assertJsonPath('dynamic.tab_counts.all', 4)
            ->assertJsonPath('dynamic.tab_counts.pending', 3)
            ->assertJsonPath('dynamic.tab_counts.completed', 1);
    }
}

class ConcurrencyOrdersTable extends AbstractTable
{
    public static int $executionCount = 0;

    public function configure(TableConfig $config): void
    {
        $config
            ->allowRowSelection(true, allowSelectAllMatching: true)
            ->allowBatchCellEditing(true)
            ->lockOnEdit(ttlSeconds: 30, heartbeatSeconds: 10, blockOtherEditors: true);
    }

    public function query(): Builder
    {
        return Order::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
            Column::make('notes')->component(
                EditableTextCell::make()->rules(['required', 'string', 'max:120']),
            ),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options([
                'pending' => 'Pending',
                'reviewed' => 'Reviewed',
            ]),
        ];
    }

    public function bulkActions(): array
    {
        return [
            BulkAction::make('mark_reviewed', 'Mark Reviewed')
                ->handle(static function (Collection $rows): ActionResult {
                    self::$executionCount++;
                    Order::query()->whereKey($rows->modelKeys())->update(['status' => 'reviewed']);

                    return ActionResult::success('Marked '.$rows->count().' orders reviewed.');
                }),
        ];
    }
}

final class TenantConcurrencyOrdersTable extends ConcurrencyOrdersTable
{
    public function query(): Builder
    {
        $team = $this->context()->route('team');
        $teamId = $team instanceof Team ? $team->id : 0;

        return Order::query()->where('team_id', $teamId)->orderBy('id');
    }
}

final class ReplicatedConcurrencyOrdersTable extends AbstractTable
{
    public function configure(TableConfig $config): void
    {
        $config
            ->cache(ttlSeconds: 60, varyByUser: false)
            ->connection('concurrency_read_replica', forceWriteAfterMutation: true);
    }

    public function query(): Builder
    {
        return Order::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            Column::make('notes')->component(EditableTextCell::make()),
        ];
    }
}

final class CachedReplicatedCountsOrdersTable extends AbstractTable
{
    public function configure(TableConfig $config): void
    {
        $config
            ->cache(ttlSeconds: 60, varyByUser: false)
            ->countStrategy(CountStrategy::Cached, cacheTtl: 60)
            ->connection('concurrency_read_replica', forceWriteAfterMutation: true);
    }

    public function query(): Builder
    {
        return Order::query()->orderBy('id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
            Column::make('notes')->component(EditableTextCell::make()),
        ];
    }

    public function tabs(): array
    {
        return [
            TableTab::make('all')
                ->default()
                ->query(static fn (Builder $query): Builder => $query)
                ->withCounts(true)
                ->cacheCountsSeconds(60),
            TableTab::make('pending')
                ->matchesValue('status', 'pending')
                ->cacheCountsSeconds(60),
            TableTab::make('completed')
                ->matchesValue('status', 'completed')
                ->cacheCountsSeconds(60),
        ];
    }
}

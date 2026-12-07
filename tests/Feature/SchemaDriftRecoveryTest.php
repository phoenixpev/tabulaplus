<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Columns\TextColumn;
use Tabula\Filters\SelectFilter;
use Tabula\TableConfig;
use Tabula\Tabs\TableTab;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class SchemaDriftRecoveryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        DriftOrdersTable::$version = 1;
        TestSchema::migrate();

        foreach ([
            'create_tabula_user_preferences_table.php.stub',
            'create_tabula_saved_views_table.php.stub',
            'create_tabula_user_states_table.php.stub',
            'create_tabula_shareable_snapshots_table.php.stub',
        ] as $stub) {
            $migration = require __DIR__.'/../../database/migrations/'.$stub;
            $migration->up();
        }

        config()->set('tabula.preferences.driver', 'database');
        config()->set('tabula.preferences.allow_saved_views', true);
        config()->set('tabula.state.driver', 'database');
    }

    protected function tearDown(): void
    {
        DriftOrdersTable::$version = 1;

        parent::tearDown();
    }

    public function test_mid_session_schema_drift_recovers_stale_hashes_views_state_preferences_and_snapshots(): void
    {
        Order::create([
            'order_number' => 'DRIFT-1',
            'status' => 'pending',
            'amount_cents' => 1000,
            'metadata' => ['legacy_code' => 'LEG-A', 'legacy_flag' => 'a', 'priority_tier' => 'gold'],
        ]);
        Order::create([
            'order_number' => 'DRIFT-2',
            'status' => 'completed',
            'amount_cents' => 2000,
            'metadata' => ['legacy_code' => 'LEG-B', 'legacy_flag' => 'b', 'priority_tier' => 'silver'],
        ]);

        Route::table('/drift-orders', DriftOrdersTable::class)
            ->name('drift.orders')
            ->withPage('Orders/Drift');

        $user = new GenericUser(['id' => 71, 'name' => 'Drift User']);
        $this->actingAs($user);

        // 1. Capture v1 schema hash and verify matching If-None-Match-Schema skips schema payload.
        $v1Response = $this->getJson('/drift-orders/data')->assertOk();
        $v1Hash = (string) $v1Response->json('schema_hash');
        $v1Response->assertJsonPath('schema.schema_version', 1);
        $this->assertContains('legacy_code', array_column($v1Response->json('schema.columns'), 'key'));
        $this->assertContains('legacy_filter', array_column($v1Response->json('schema.filters'), 'key'));

        $this->getJson('/drift-orders/data', ['If-None-Match-Schema' => $v1Hash])
            ->assertOk()
            ->assertJsonPath('schema', null)
            ->assertJsonPath('schema_hash', $v1Hash);

        // 2. Persist preferences, saved view, state, and snapshot under v1 referencing removed column & filter.
        $this->postJson('/drift-orders/set', [
            'operation' => 'save_preferences',
            'columns' => [
                'visible' => ['order_number', 'legacy_code'],
                'order' => ['legacy_code', 'order_number', 'status'],
                'pinned' => ['left' => ['legacy_code'], 'right' => []],
                'widths' => ['legacy_code' => 180, 'order_number' => 220],
            ],
            'density' => 'compact',
        ])->assertOk();

        $savedViewRes = $this->postJson('/drift-orders/set', [
            'operation' => 'save_view',
            'name' => 'Legacy v1 View',
            'is_default' => false,
            'state' => [
                'tab' => 'legacy_tab',
                'sort' => [
                    ['column' => 'legacy_code', 'direction' => 'desc'],
                    ['column' => 'order_number', 'direction' => 'asc'],
                ],
                'filters' => [
                    'legacy_filter' => 'a',
                    'status' => 'pending',
                ],
                'columns' => [
                    'visible' => ['legacy_code', 'order_number'],
                    'order' => ['legacy_code', 'order_number'],
                    'widths' => ['legacy_code' => 180, 'order_number' => 210],
                ],
            ],
        ])->assertStatus(201);
        $viewId = (string) $savedViewRes->json('view.id');

        $this->postJson('/drift-orders/set', [
            'operation' => 'persist_state',
            'state' => [
                'tab' => 'legacy_tab',
                'sort' => [['column' => 'legacy_code', 'direction' => 'asc']],
                'filters' => ['legacy_filter' => 'a', 'status' => 'pending'],
            ],
        ])->assertOk();

        $snapRes = $this->postJson('/drift-orders/set', [
            'operation' => 'create_snapshot',
            'state' => [
                'tab' => 'legacy_tab',
                'sort' => [
                    ['column' => 'legacy_code', 'direction' => 'desc'],
                    ['column' => 'status', 'direction' => 'desc'],
                ],
                'filters' => ['legacy_filter' => 'a', 'status' => 'pending'],
                'columns' => ['visible' => ['legacy_code', 'order_number']],
            ],
        ])->assertStatus(201);
        $snapshotId = (string) $snapRes->json('snapshot_id');

        // 3. Simulate mid-session deployment bumping schemaVersion from 1 -> 2:
        //    removes 'legacy_code' & 'legacy_filter', adds 'priority_tier' (default visible).
        DriftOrdersTable::$version = 2;

        // A. Stale If-None-Match-Schema returns full updated v2 schema and reconciled preferences & state.
        $v2Response = $this->getJson('/drift-orders/data', [
            'If-None-Match-Schema' => $v1Hash,
        ])->assertOk();

        $v2Hash = (string) $v2Response->json('schema_hash');
        $this->assertNotSame($v1Hash, $v2Hash);
        $v2Response->assertJsonPath('schema.schema_version', 2);

        $v2ColKeys = array_column($v2Response->json('schema.columns'), 'key');
        $v2FilterKeys = array_column($v2Response->json('schema.filters'), 'key');
        $this->assertNotContains('legacy_code', $v2ColKeys);
        $this->assertContains('priority_tier', $v2ColKeys);
        $this->assertNotContains('legacy_filter', $v2FilterKeys);

        // Matching v2 hash returns schema = null again.
        $this->getJson('/drift-orders/data', ['If-None-Match-Schema' => $v2Hash])
            ->assertOk()
            ->assertJsonPath('schema', null);

        // Persisted state pruned removed tab, sort & filter while keeping surviving 'status' filter and falling back to default 'all' tab.
        $v2Response->assertJsonPath('state.tab', 'all')
            ->assertJsonPath('state.sort', [])
            ->assertJsonPath('state.filters', ['status' => 'pending'])
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.cells.order_number', 'DRIFT-1')
            ->assertJsonPath('data.0.cells.priority_tier', 'gold');

        // Persisted preferences stripped legacy_code everywhere and auto-surfaced newly added priority_tier.
        $v2Response->assertJsonPath('dynamic.preferences.columns.visible', ['order_number', 'priority_tier'])
            ->assertJsonPath('dynamic.preferences.columns.order', ['order_number', 'status', 'priority_tier'])
            ->assertJsonPath('dynamic.preferences.columns.pinned.left', [])
            ->assertJsonPath('dynamic.preferences.columns.widths', ['order_number' => 220]);

        // Saved view in dynamic.views stripped removed column, sort clause, and filter key cleanly.
        $v2Response->assertJsonPath('dynamic.views.0.id', $viewId)
            ->assertJsonPath('dynamic.views.0.state.sort', [['column' => 'order_number', 'direction' => 'asc']])
            ->assertJsonPath('dynamic.views.0.state.filters', ['status' => 'pending'])
            ->assertJsonPath('dynamic.views.0.state.columns.visible', ['order_number'])
            ->assertJsonPath('dynamic.views.0.state.columns.widths', ['order_number' => 210]);

        // B. Loading the v1 saved view via ?view={id} prunes deleted tab ('legacy_tab' -> 'all') & merges surviving clauses cleanly without 422/500.
        $this->getJson('/drift-orders/data?view='.rawurlencode($viewId))
            ->assertOk()
            ->assertJsonPath('state.tab', 'all')
            ->assertJsonPath('state.sort', [['column' => 'order_number', 'direction' => 'asc']])
            ->assertJsonPath('state.filters', ['status' => 'pending'])
            ->assertJsonCount(1, 'data');

        // C. Visiting the v1 shareable snapshot under v2 prunes deleted tab ('legacy_tab' -> 'all') & removed column/filter safely.
        $this->getJson('/drift-orders/data?snapshot='.rawurlencode($snapshotId))
            ->assertOk()
            ->assertJsonPath('state.tab', 'all')
            ->assertJsonPath('state.sort', [['column' => 'status', 'direction' => 'desc']])
            ->assertJsonPath('state.filters', ['status' => 'pending'])
            ->assertJsonCount(1, 'data');

        // D. Explicit stale URL params recover cleanly on Inertia web visit (200) and reject deterministically on strict API (422).
        $staleQuery = http_build_query([
            'tab' => 'legacy_tab',
            'sort' => [
                ['column' => 'legacy_code', 'direction' => 'asc'],
                ['column' => 'order_number', 'direction' => 'desc'],
            ],
            'filters' => [
                'legacy_filter' => 'a',
                'status' => 'pending',
            ],
        ]);

        $webRecovery = $this->get('/drift-orders?'.$staleQuery, ['X-Inertia' => 'true']);
        $webRecovery->assertOk()
            ->assertJsonPath('props.drift_ordersTable.schema.schema_version', 2)
            ->assertJsonPath('props.drift_ordersTable.state.tab', 'all')
            ->assertJsonPath('props.drift_ordersTable.state.sort', [['column' => 'order_number', 'direction' => 'desc']])
            ->assertJsonPath('props.drift_ordersTable.state.filters', ['status' => 'pending'])
            ->assertJsonCount(1, 'props.drift_ordersTable.data');

        $apiStrict = $this->getJson('/drift-orders/data?'.$staleQuery);
        $this->assertSame(422, $apiStrict->getStatusCode());

        // Strict API explicit ?tab=deleted_tab alone still returns 422.
        $this->assertSame(422, $this->getJson('/drift-orders/data?tab=legacy_tab')->getStatusCode());

        // Strict API explicit unauthorized tab returns 422.
        $this->assertSame(422, $this->getJson('/drift-orders/data?tab=restricted_tab')->getStatusCode());
    }

    public function test_schema_drift_prunes_inherited_tab_to_null_when_all_tabs_are_removed_or_unauthorized(): void
    {
        Order::create([
            'order_number' => 'DRIFT-TAB-1',
            'status' => 'pending',
            'amount_cents' => 1000,
        ]);

        Route::table('/drift-orders', DriftOrdersTable::class)
            ->name('drift.orders')
            ->withPage('Orders/Drift');

        $user = new GenericUser(['id' => 72, 'name' => 'Tab Drift User']);
        $this->actingAs($user);

        $v1Hash = (string) $this->getJson('/drift-orders/data')->assertOk()->json('schema_hash');

        $viewId = (string) $this->postJson('/drift-orders/set', [
            'operation' => 'save_view',
            'name' => 'Legacy Tab View',
            'state' => ['tab' => 'legacy_tab'],
        ])->assertStatus(201)->json('view.id');

        $this->postJson('/drift-orders/set', [
            'operation' => 'persist_state',
            'state' => ['tab' => 'legacy_tab'],
        ])->assertOk();

        $snapshotId = (string) $this->postJson('/drift-orders/set', [
            'operation' => 'create_snapshot',
            'state' => ['tab' => 'legacy_tab'],
        ])->assertStatus(201)->json('snapshot_id');

        // Also verify unauthorized tab in persisted state under v2 prunes back to 'all'.
        $this->postJson('/drift-orders/set', [
            'operation' => 'persist_state',
            'state' => ['tab' => 'restricted_tab'],
        ])->assertOk();
        DriftOrdersTable::$version = 2;
        $this->getJson('/drift-orders/data', ['If-None-Match-Schema' => $v1Hash])
            ->assertOk()
            ->assertJsonPath('state.tab', 'all');

        // Switch to v3 where ALL tabs are removed: persisted state, saved view, and snapshot all resolve state.tab === null.
        $this->postJson('/drift-orders/set', [
            'operation' => 'persist_state',
            'state' => ['tab' => 'completed'],
        ])->assertOk();

        DriftOrdersTable::$version = 3;

        $this->getJson('/drift-orders/data', ['If-None-Match-Schema' => $v1Hash])
            ->assertOk()
            ->assertJsonPath('state.tab', null);

        $this->getJson('/drift-orders/data?view='.rawurlencode($viewId))
            ->assertOk()
            ->assertJsonPath('state.tab', null);

        $this->getJson('/drift-orders/data?snapshot='.rawurlencode($snapshotId))
            ->assertOk()
            ->assertJsonPath('state.tab', null);
    }
}

final class DriftOrdersTable extends AbstractTable
{
    public static int $version = 1;

    public function schemaVersion(): int
    {
        return self::$version;
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->cache(ttlSeconds: 60, varyByUser: true)
            ->preferenceDriver('database')
            ->allowSavedViews(true)
            ->shareableSnapshots(true)
            ->allowMultiSort(true, maxColumns: 3)
            ->allowColumnVisibility(true)
            ->allowColumnOrdering(true)
            ->allowColumnPinning(true)
            ->allowColumnResizing(true);
    }

    public function query(): Builder
    {
        return Order::query()->orderBy('id');
    }

    public function columns(): array
    {
        if (self::$version === 1) {
            return [
                TextColumn::make('order_number')->sortable(),
                TextColumn::make('legacy_code')->jsonPath('metadata->legacy_code')->sortable()->pinnable(),
                TextColumn::make('status')->sortable(),
            ];
        }

        return [
            TextColumn::make('order_number')->sortable(),
            TextColumn::make('status')->sortable(),
            TextColumn::make('priority_tier')->jsonPath('metadata->priority_tier')->sortable(),
        ];
    }

    public function filters(): array
    {
        $filters = [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'completed' => 'Completed']),
        ];

        if (self::$version === 1) {
            $filters[] = SelectFilter::make('legacy_filter')
                ->jsonPath('metadata->legacy_flag')
                ->options(['a' => 'Alpha', 'b' => 'Beta']);
        }

        return $filters;
    }

    public function tabs(): array
    {
        if (self::$version === 3) {
            return [];
        }

        if (self::$version === 1) {
            return [
                TableTab::make('all')->default(),
                TableTab::make('legacy_tab')->matchesValue('status', 'pending'),
            ];
        }

        return [
            TableTab::make('all')->default(),
            TableTab::make('completed')->matchesValue('status', 'completed'),
            TableTab::make('restricted_tab')->matchesValue('status', 'pending')->authorize(false),
        ];
    }
}

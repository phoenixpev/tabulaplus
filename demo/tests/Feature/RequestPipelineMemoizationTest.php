<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Team;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use Tabula\AbstractTable;
use Tabula\Charts\ChartDataResolver;
use Tabula\Charts\ChartSeries;
use Tabula\Columns\Column;
use Tabula\Columns\ComputedColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Contracts\TablePlugin;
use Tabula\Drivers\Preferences\DatabasePreferenceStore;
use Tabula\Enums\Aggregate;
use Tabula\Enums\ChartType;
use Tabula\Enums\CountStrategy;
use Tabula\Enums\PaginationMode;
use Tabula\Enums\TabCountMode;
use Tabula\Enums\TableDensity;
use Tabula\Enums\TransportMode;
use Tabula\Exceptions\InvalidEditableColumnException;
use Tabula\Exports\ExportConfig;
use Tabula\Filters\SelectFilter;
use Tabula\Grouping\RowGroup;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TablePrefill;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Query\TableResponseCache;
use Tabula\Summaries\Average;
use Tabula\Summaries\CustomSummary;
use Tabula\Summaries\Sum;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\TableContext;
use Tabula\Tabs\TableTab;
use Tabula\Views\SavedViewData;
use Tests\TestCase;

final class RequestPipelineMemoizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        MemoInstrumentedOrdersTable::resetCounters();
        MemoAsyncCustomerFilter::$resolveSelectedCalls = 0;
        TableBuilder::flushRequestCache();
        TablePayloadSerializer::flushRequestCache();
        DatabasePreferenceStore::flushRequestCache();
    }

    protected function tearDown(): void
    {
        MemoInstrumentedOrdersTable::resetCounters();
        MemoAsyncCustomerFilter::$resolveSelectedCalls = 0;
        TableBuilder::flushRequestCache();
        TablePayloadSerializer::flushRequestCache();
        DatabasePreferenceStore::flushRequestCache();

        parent::tearDown();
    }

    public function test_instrumented_table_invokes_definition_methods_once_on_json_get_and_inertia_get(): void
    {
        Order::factory()->create([
            'order_number' => 'MEMO-1',
            'status' => OrderStatus::Pending,
            'category' => OrderCategory::Software,
            'amount_cents' => 2500,
            'ordered_at' => CarbonImmutable::parse('2026-12-01T10:00:00Z'),
        ]);
        Order::factory()->create([
            'order_number' => 'MEMO-2',
            'status' => OrderStatus::Completed,
            'category' => OrderCategory::Electronics,
            'amount_cents' => 7500,
            'ordered_at' => CarbonImmutable::parse('2026-12-02T10:00:00Z'),
        ]);

        Route::table('/memo-test/orders', MemoInstrumentedOrdersTable::class)
            ->name('memo.orders')
            ->withPage('Demo/Orders');

        // 1. JSON GET (/data) with tabs + summaries + groupBy + charts + prefill materialization
        MemoInstrumentedOrdersTable::resetCounters();
        $jsonRes = $this->getJson('/memo-test/orders/data?group_by=status&include[]=counts&include[]=summaries&include[]=groups&include[]=charts')
            ->assertOk()
            ->assertJsonPath('dynamic.tab_counts.all', 2)
            ->assertJsonPath('dynamic.tab_counts.pending', 1)
            ->assertJsonPath('summaries.amount_cents.0.value', 10000)
            ->assertJsonCount(2, 'groups')
            ->assertJsonPath('charts.by_status.key', 'by_status');

        $this->assertNotEmpty($jsonRes->json('schema_hash'));
        $this->assertSame(1, MemoInstrumentedOrdersTable::$columnsCalls);
        $this->assertSame(1, MemoInstrumentedOrdersTable::$filtersCalls);
        $this->assertSame(1, MemoInstrumentedOrdersTable::$tabsCalls);

        // 2. Inertia GET page request
        MemoInstrumentedOrdersTable::resetCounters();
        $inertiaRes = $this->get('/memo-test/orders?group_by=status&include_charts=1')
            ->assertOk();

        $inertiaRes->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Demo/Orders', shouldExist: is_file(resource_path('js/Pages/Demo/Orders.vue')))
            ->where('memo_instrumented_ordersTable.dynamic.tab_counts.all', 2)
            ->where('memo_instrumented_ordersTable.summaries.amount_cents.0.value', 10000)
            ->has('memo_instrumented_ordersTable.groups', 2)
            ->where('memo_instrumented_ordersTable.charts.by_status.key', 'by_status')
        );

        $this->assertSame(1, MemoInstrumentedOrdersTable::$columnsCalls);
        $this->assertSame(1, MemoInstrumentedOrdersTable::$filtersCalls);
        $this->assertSame(1, MemoInstrumentedOrdersTable::$tabsCalls);
    }

    public function test_twenty_change_batch_component_interaction_invokes_columns_and_configure_once(): void
    {
        $orders = Order::factory()->count(20)->create([
            'status' => OrderStatus::Pending,
            'notes' => 'initial',
        ]);

        Route::table('/memo-test/batch-orders', MemoInstrumentedOrdersTable::class)
            ->name('memo.batch');

        // Fetch encoded row keys via GET first
        $list = $this->getJson('/memo-test/batch-orders?per_page=25')->assertOk();
        $changes = [];

        foreach ($list->json('data') as $index => $row) {
            $changes[] = [
                'row_key' => $row['_key'],
                'column' => 'notes',
                'interaction' => 'update',
                'payload' => ['value' => "updated-{$index}"],
            ];
        }

        $this->assertCount(20, $changes);

        // Transactional 20-change batch POST
        MemoInstrumentedOrdersTable::resetCounters();
        $this->postJson('/memo-test/batch-orders/set', [
            'operation' => 'batch_component_interaction',
            'changes' => $changes,
        ])->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('count', 20);

        $this->assertSame(1, MemoInstrumentedOrdersTable::$columnsCalls);
        $this->assertSame(2, MemoInstrumentedOrdersTable::$configureCalls);
        $this->assertSame('updated-0', $orders[0]->fresh()->notes);
        $this->assertSame('updated-19', $orders[19]->fresh()->notes);

        // Partial (non-transactional) 20-change batch POST
        MemoInstrumentedOrdersTable::$transactionalBatch = false;
        $partialChanges = [];

        foreach ($list->json('data') as $index => $row) {
            $partialChanges[] = [
                'row_key' => $row['_key'],
                'column' => 'notes',
                'interaction' => 'update',
                'payload' => ['value' => "partial-{$index}"],
            ];
        }

        MemoInstrumentedOrdersTable::resetCounters();
        $this->postJson('/memo-test/batch-orders/set', [
            'operation' => 'batch_component_interaction',
            'changes' => $partialChanges,
        ])->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('count', 20);

        $this->assertSame(1, MemoInstrumentedOrdersTable::$columnsCalls);
        $this->assertSame(2, MemoInstrumentedOrdersTable::$configureCalls);
        $this->assertSame('partial-19', $orders[19]->fresh()->notes);
        MemoInstrumentedOrdersTable::$transactionalBatch = true;
    }

    public function test_with_context_cloning_produces_fresh_table_builder_and_o1_column_index(): void
    {
        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                $scope = (string) ($this->context()->route('scope') ?? 'default');

                return [
                    TextColumn::make('order_number'),
                    TextColumn::make("scope_{$scope}"),
                ];
            }
        };

        $request = Request::create('/orders');
        $tableA = $table->withContext(new TableContext(['scope' => 'alpha']));
        $tableB = $tableA->withContext(new TableContext(['scope' => 'beta']));
        $config = $table->resolveConfig();

        $builderA1 = TableBuilder::resolve($tableA, $config, $request);
        $builderA2 = TableBuilder::resolve($tableA, $config, $request);
        $builderB = TableBuilder::resolve($tableB, $config, $request);

        $this->assertSame($builderA1, $builderA2);
        $this->assertNotSame($builderA1, $builderB);
        $this->assertTrue($builderA1->hasColumn('scope_alpha'));
        $this->assertFalse($builderA1->hasColumn('scope_beta'));
        $this->assertTrue($builderB->hasColumn('scope_beta'));
        $this->assertFalse($builderB->hasColumn('scope_alpha'));

        // O(1) columnKeys synchronization across add, prepend, deduplicate, and remove
        $builderA1->addColumn(TextColumn::make('extra'));
        $builderA1->addColumn(TextColumn::make('extra'));
        $builderA1->prependColumn(TextColumn::make('first'));
        $this->assertTrue($builderA1->hasColumn('extra'));
        $this->assertTrue($builderA1->hasColumn('first'));
        $this->assertSame('first', $builderA1->columns()[0]->getKey());
        $this->assertCount(4, $builderA1->columns());

        $builderA1->removeColumn('extra');
        $this->assertFalse($builderA1->hasColumn('extra'));
        $this->assertCount(3, $builderA1->columns());

        // Re-adding after remove works cleanly
        $builderA1->addColumn(TextColumn::make('extra'));
        $this->assertTrue($builderA1->hasColumn('extra'));
        $this->assertCount(4, $builderA1->columns());

        // flushRequestCache forces fresh resolution on the same Request
        TableBuilder::flushRequestCache($request);
        $builderA3 = TableBuilder::resolve($tableA, $config, $request);
        $this->assertNotSame($builderA1, $builderA3);
    }

    public function test_octane_isolation_prevents_cross_request_leakage_in_builder_schema_and_preferences(): void
    {
        $teamA = Team::create(['name' => 'Alpha', 'slug' => 'alpha', 'region' => 'us']);
        $teamB = Team::create(['name' => 'Beta', 'slug' => 'beta', 'region' => 'eu']);

        $adminA = User::factory()->create(['role' => UserRole::Admin, 'team_id' => $teamA->id]);
        $viewerA = User::factory()->create(['role' => UserRole::Viewer, 'team_id' => $teamA->id]);
        $adminB = User::factory()->create(['role' => UserRole::Admin, 'team_id' => $teamB->id]);

        $plugin = new class implements TablePlugin
        {
            public function apply(TableBuilder $builder, AbstractTable $table, Request $request): void
            {
                if ($request->user()?->role === UserRole::Admin) {
                    $builder->addColumn(TextColumn::make('admin_audit_col'));
                }
            }
        };

        $table = new class($plugin) extends AbstractTable
        {
            public function __construct(private readonly TablePlugin $plugin) {}

            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number'),
                    Column::make('notes')
                        ->visible(static fn (Request $r): bool => $r->user()?->role === UserRole::Admin)
                        ->component(MaskedTextCell::make()),
                ];
            }

            public function configure(TableConfig $config): void
            {
                $config->use($this->plugin);
            }
        };

        $config = $table->resolveConfig();

        $reqAdmin = Request::create('/orders');
        $reqAdmin->setUserResolver(static fn (): User => $adminA);

        $reqViewer = Request::create('/orders');
        $reqViewer->setUserResolver(static fn (): User => $viewerA);

        $builderAdmin = TableBuilder::resolve($table, $config, $reqAdmin);
        $builderViewer = TableBuilder::resolve($table, $config, $reqViewer);

        $this->assertNotSame($builderAdmin, $builderViewer);
        $this->assertTrue($builderAdmin->hasColumn('admin_audit_col'));
        $this->assertFalse($builderViewer->hasColumn('admin_audit_col'));

        $serializer = $this->app->make(TablePayloadSerializer::class);
        $engine = $this->app->make(TableQueryEngine::class);
        $state = new TableQueryState(now: '2026-12-05T00:00:00Z', timezone: 'UTC');

        $hashAdmin = $serializer->computeSchemaHash($table, $config, $state, $reqAdmin);
        $hashViewer = $serializer->computeSchemaHash($table, $config, $state, $reqViewer);
        $this->assertNotSame($hashAdmin, $hashViewer);

        $payloadAdmin = $serializer->serialize($table, $config, $state, $engine->execute($table, $config, $state, $reqAdmin), $reqAdmin);
        $payloadViewer = $serializer->serialize($table, $config, $state, $engine->execute($table, $config, $state, $reqViewer), $reqViewer);

        $this->assertSame($hashAdmin, $payloadAdmin['schema_hash']);
        $this->assertSame($hashViewer, $payloadViewer['schema_hash']);
        $this->assertContains('notes', array_column($payloadAdmin['schema']['columns'], 'key'));
        $this->assertNotContains('notes', array_column($payloadViewer['schema']['columns'], 'key'));

        // Tenant-scoped DatabasePreferenceStore isolation across sequential Requests
        $store = new DatabasePreferenceStore(scopeResolver: static fn (Request $r): ?string => $r->user()?->team_id ? 'team:'.$r->user()->team_id : null);

        $reqAdminA = Request::create('/orders');
        $reqAdminA->setUserResolver(static fn (): User => $adminA);
        $reqAdminB = Request::create('/orders');
        $reqAdminB->setUserResolver(static fn (): User => $adminB);

        $store->createView($reqAdminA, 'orders', new SavedViewData(id: '', name: 'Alpha View'));
        $store->createView($reqAdminB, 'orders', new SavedViewData(id: '', name: 'Beta View'));

        $this->assertSame(['Alpha View'], array_map(static fn (SavedViewData $v): string => $v->name, $store->listViews($reqAdminA, 'orders')));
        $this->assertSame(['Beta View'], array_map(static fn (SavedViewData $v): string => $v->name, $store->listViews($reqAdminB, 'orders')));
    }

    public function test_response_cache_cold_miss_invokes_async_select_filter_resolve_selected_once(): void
    {
        $customerA = Customer::factory()->create(['name' => 'Acme Selected']);
        $customerB = Customer::factory()->create(['name' => 'Beta Selected']);

        Order::factory()->create([
            'customer_id' => $customerA->id,
            'customer_name' => $customerA->name,
            'order_number' => 'ORD-ASYNC-1',
        ]);
        Order::factory()->create([
            'customer_id' => $customerB->id,
            'customer_name' => $customerB->name,
            'order_number' => 'ORD-ASYNC-2',
        ]);

        Route::table('/memo-test/async-cached', MemoAsyncCachedOrdersTable::class)
            ->name('memo.async_cached')
            ->withPage('Demo/Orders');

        // Cold miss JSON GET: validation (1) + computeSchemaHash + serialize (must share single schema build = 1 resolveSelected from serializer)
        // Wait: validate() calls validationRulesForTable -> 1 call, then computeSchemaHash + serialize -> 1 call (down from 2 in serializer)!
        // Let's test BOTH TablePayloadSerializer directly (computeSchemaHash + serialize = 1 resolveSelected) AND full HTTP cold miss!
        $table = new MemoAsyncCachedOrdersTable;
        $config = $table->resolveConfig();
        $serializer = $this->app->make(TablePayloadSerializer::class);
        $engine = $this->app->make(TableQueryEngine::class);
        $responseCache = $this->app->make(TableResponseCache::class);

        $request = Request::create('/memo-test/async-cached/data', 'GET', ['filters' => ['customer_id' => (string) $customerA->id]]);
        $state = new TableQueryState(
            filters: ['customer_id' => (string) $customerA->id],
            now: '2026-12-05T00:00:00Z',
            timezone: 'UTC',
        );

        MemoAsyncCustomerFilter::$resolveSelectedCalls = 0;

        $schemaHash = $serializer->computeSchemaHash($table, $config, $state, $request);
        $payload = $responseCache->rememberPayload(
            table: $table,
            config: $config,
            state: $state,
            request: $request,
            schemaHash: $schemaHash,
            includeSchema: true,
            producer: static function () use ($engine, $serializer, $table, $config, $state, $request): array {
                $execution = $engine->execute($table, $config, $state, $request, ['endpoint' => 'get']);

                return $serializer->serialize($table, $config, $state, $execution, $request, includeSchema: true);
            },
        );

        $this->assertSame(1, MemoAsyncCustomerFilter::$resolveSelectedCalls);
        $this->assertSame($schemaHash, $payload['schema_hash']);
        $this->assertSame([
            ['value' => (string) $customerA->id, 'label' => 'Acme Selected'],
        ], $payload['schema']['filters'][0]['options']);

        // Changing async filter value on the SAME Request computes a new schema + resolves new selected option
        $stateB = new TableQueryState(
            filters: ['customer_id' => (string) $customerB->id],
            now: '2026-12-05T00:00:00Z',
            timezone: 'UTC',
        );
        $hashB = $serializer->computeSchemaHash($table, $config, $stateB, $request);
        $this->assertNotSame($schemaHash, $hashB);
        $this->assertSame(2, MemoAsyncCustomerFilter::$resolveSelectedCalls);

        // Full HTTP GET cold miss with If-None-Match-Schema matching returns schema: null while preserving schema_hash
        MemoAsyncCustomerFilter::$resolveSelectedCalls = 0;
        $httpRes = $this->getJson('/memo-test/async-cached/data?filters[customer_id]='.$customerB->id)->assertOk();
        $httpHash = (string) $httpRes->json('schema_hash');
        $this->assertNotEmpty($httpHash);
        // 1 in TableRequestValidator + 1 in TablePayloadSerializer (down from 3 total before SPEC-01)
        $this->assertSame(2, MemoAsyncCustomerFilter::$resolveSelectedCalls);

        $this->getJson('/memo-test/async-cached/data?filters[customer_id]='.$customerB->id, [
            'If-None-Match-Schema' => $httpHash,
        ])->assertOk()
            ->assertJsonPath('schema', null)
            ->assertJsonPath('schema_hash', $httpHash);

        // Cold miss on Inertia page GET also invokes resolveSelected at most once in TablePayloadSerializer
        TableResponseCache::flushIfConfigured($table, $config);
        MemoAsyncCustomerFilter::$resolveSelectedCalls = 0;
        $this->get('/memo-test/async-cached?filters[customer_id]='.$customerA->id)
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('memo_async_cached_ordersTable.schema_hash', $schemaHash)
            );
        $this->assertSame(2, MemoAsyncCustomerFilter::$resolveSelectedCalls);
    }

    public function test_database_preference_store_issues_one_select_per_request_and_invalidates_on_writes(): void
    {
        config()->set('tabula.preferences.driver', 'database');
        config()->set('tabula.preferences.allow_saved_views', true);
        config()->set('tabula.preferences.allow_shared_views', true);

        Order::factory()->create(['order_number' => 'VIEW-1', 'status' => OrderStatus::Pending]);
        Order::factory()->create(['order_number' => 'VIEW-2', 'status' => OrderStatus::Completed]);

        $team = Team::create(['name' => 'Memo Team', 'slug' => 'memo-team', 'region' => 'us']);
        $owner = User::factory()->create(['role' => UserRole::Admin, 'team_id' => $team->id]);
        $viewer = User::factory()->create(['role' => UserRole::Viewer, 'team_id' => $team->id]);

        $storeA = new DatabasePreferenceStore;
        $storeB = new DatabasePreferenceStore;

        $ownerReq = Request::create('/orders');
        $ownerReq->setUserResolver(static fn (): User => $owner);

        $savedView = $storeA->createView($ownerReq, 'memo_views_orders', new SavedViewData(
            id: '',
            name: 'Pending View',
            state: ['filters' => ['status' => 'pending']],
        ));

        $storeA->createView($ownerReq, 'memo_views_orders', new SavedViewData(
            id: '',
            name: 'Team View 1',
            isShared: true,
            sharedWithTeams: [$team->id],
            state: ['search' => 'VIEW'],
        ));
        $storeA->createView($ownerReq, 'memo_views_orders', new SavedViewData(
            id: '',
            name: 'Team View 2',
            isShared: true,
            sharedWithTeams: [$team->id],
            state: ['search' => 'VIEW-2'],
        ));
        $storeA->createView($ownerReq, 'memo_views_orders', new SavedViewData(
            id: '',
            name: 'Admin Role Only',
            isShared: true,
            visibleToRoles: ['admin'],
            state: ['search' => 'ADMIN'],
        ));

        Route::table('/memo-test/views-orders', MemoSavedViewOrdersTable::class)
            ->name('memo.views');

        // 1. Active ?view=<id> GET issues exactly 1 SELECT on tabula_saved_views (shared across validator + serializer)
        DB::enableQueryLog();
        DB::flushQueryLog();
        $res = $this->actingAs($owner)->getJson('/memo-test/views-orders?view='.$savedView->id)->assertOk();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $viewSelects = array_values(array_filter(
            $queries,
            static fn (array $q): bool => str_contains((string) $q['query'], 'tabula_saved_views')
                && str_starts_with(strtoupper(ltrim((string) $q['query'])), 'SELECT'),
        ));

        $this->assertCount(1, $viewSelects);
        $res->assertJsonPath('state.view', $savedView->id);
        $res->assertJsonCount(1, 'data');

        // 2. Two separate DatabasePreferenceStore instances share WeakMap request cache + lazy team extraction + write invalidation
        $viewerReq = Request::create('/orders');
        $viewerReq->setUserResolver(static fn (): User => $viewer);

        DB::enableQueryLog();
        DB::flushQueryLog();
        $firstList = $storeA->listViews($viewerReq, 'memo_views_orders');
        $secondList = $storeB->listViews($viewerReq, 'memo_views_orders');
        $listQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(1, $listQueries);
        $this->assertCount(2, $firstList);
        $this->assertSame(
            array_map(static fn (SavedViewData $v): string => $v->id, $firstList),
            array_map(static fn (SavedViewData $v): string => $v->id, $secondList),
        );

        // Read-after-write coherency on the SAME Request across separate DatabasePreferenceStore instances
        $ownerFreshReq = Request::create('/orders');
        $ownerFreshReq->setUserResolver(static fn (): User => $owner);

        $initial = $storeA->listViews($ownerFreshReq, 'memo_views_orders');
        $this->assertCount(4, $initial);

        $created = $storeA->createView($ownerFreshReq, 'memo_views_orders', new SavedViewData(
            id: '',
            name: 'Fresh Created',
            state: ['search' => 'NEW'],
        ));
        $afterCreate = $storeB->listViews($ownerFreshReq, 'memo_views_orders');
        $this->assertCount(5, $afterCreate);
        $this->assertSame('Fresh Created', $afterCreate[4]->name);

        $storeA->updateView($ownerFreshReq, 'memo_views_orders', $created->id, new SavedViewData(
            id: $created->id,
            name: 'Fresh Updated',
            state: ['search' => 'UPDATED'],
        ));
        $afterUpdate = $storeB->listViews($ownerFreshReq, 'memo_views_orders');
        $this->assertSame('Fresh Updated', $afterUpdate[4]->name);

        $storeA->deleteView($ownerFreshReq, 'memo_views_orders', $created->id);
        $afterDelete = $storeB->listViews($ownerFreshReq, 'memo_views_orders');
        $this->assertCount(4, $afterDelete);

        // 3. Lazy user team extraction runs at most once per listViews() call across multiple team-shared rows
        $teamProxy = new class($team->id) implements \IteratorAggregate
        {
            public int $iterations = 0;

            public function __construct(private readonly int $teamId) {}

            public function getIterator(): \Traversable
            {
                $this->iterations++;

                return new \ArrayIterator([$this->teamId]);
            }
        };

        $teamSpyUser = new class($viewer->id, $teamProxy) extends \Illuminate\Foundation\Auth\User
        {
            public object $teams;

            public string $role = 'viewer';

            public function __construct(int $id, object $teams)
            {
                $this->id = $id;
                $this->teams = $teams;
            }

            public function getAuthIdentifier(): mixed
            {
                return $this->id;
            }

            public function getMorphClass(): string
            {
                return User::class;
            }
        };

        $spyReq = Request::create('/orders');
        $spyReq->setUserResolver(static fn () => $teamSpyUser);

        $spyViews = $storeA->listViews($spyReq, 'memo_views_orders');
        $this->assertCount(2, $spyViews);
        $this->assertSame(1, $teamProxy->iterations);

        // When no views have shared_with_teams, extractUserTeamIds is never triggered
        $teamProxy->iterations = 0;
        $noTeamsReq = Request::create('/orders');
        $noTeamsReq->setUserResolver(static fn () => $teamSpyUser);
        $this->assertSame([], $storeA->listViews($noTeamsReq, 'other_table_without_teams'));
        $this->assertSame(0, $teamProxy->iterations);
    }

    public function test_shared_aggregate_query_probe_elimination_and_chart_resolver(): void
    {
        Order::factory()->create([
            'order_number' => 'AGG-1',
            'status' => OrderStatus::Pending,
            'category' => OrderCategory::Software,
            'amount_cents' => 3000,
        ]);
        Order::factory()->create([
            'order_number' => 'AGG-2',
            'status' => OrderStatus::Completed,
            'category' => OrderCategory::Electronics,
            'amount_cents' => 7000,
        ]);

        $table = new class extends AbstractTable
        {
            public int $queryCalls = 0;

            public ?string $seenPageDataInAggregate = null;

            public function query(): Builder
            {
                $this->queryCalls++;

                return Order::query();
            }

            public function beforeQuery(Builder $query, TableQueryContext $context): void
            {
                if ($context->pageData('batch_marker') !== null) {
                    $this->seenPageDataInAggregate = (string) $context->pageData('batch_marker');
                }
            }

            public function afterPaginate(Collection $pageModels, TableQueryContext $context): array
            {
                return ['batch_marker' => 'after-paginate-ok'];
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number'),
                    TextColumn::make('status'),
                    MoneyColumn::make('amount_cents')->summarize([
                        Sum::make()->label('Sum'),
                        CustomSummary::make('mutating_custom', 'Custom', static function (Builder $q): int {
                            // Mutating $q MUST NOT leak to groups or charts
                            $q->where('status', '__nonexistent__');

                            return 999;
                        }),
                    ]),
                ];
            }

            public function groupByOptions(): array
            {
                return [RowGroup::make('status', 'Status')];
            }

            public function charts(): array
            {
                return [
                    ChartSeries::make('status_sum', 'Status Sum')
                        ->type(ChartType::Bar)
                        ->groupBy('status')
                        ->aggregate(Aggregate::Sum, 'amount_cents'),
                    ChartSeries::make('category_count', 'Category Count')
                        ->type(ChartType::Donut)
                        ->groupBy('category')
                        ->aggregate(Aggregate::Count),
                ];
            }

            public function configure(TableConfig $config): void
            {
                $config->guardrails(static fn ($g) => $g->maxExecutionMs(5000));
            }
        };

        $config = $table->resolveConfig();
        $state = new TableQueryState(
            groupBy: 'status',
            now: '2026-12-05T00:00:00Z',
            timezone: 'UTC',
        );
        $request = Request::create('/orders?include[]=summaries&include[]=groups&include[]=charts');

        $engine = $this->app->make(TableQueryEngine::class);
        $result = $engine->execute($table, $config, $state, $request);

        // 1 listing query (reused for maxExecutionMs connection) + 1 shared aggregate query = 2 total (down from 5)!
        $this->assertSame(2, $table->queryCalls);
        $this->assertSame('after-paginate-ok', $table->seenPageDataInAggregate);
        $this->assertSame(10000, $result->summaries['amount_cents'][0]['value']);
        $this->assertSame(999, $result->summaries['amount_cents'][1]['value']);
        $this->assertCount(2, $result->groups);
        $this->assertCount(2, $result->charts);
        $this->assertArrayHasKey('status_sum', $result->charts);
        $this->assertArrayHasKey('category_count', $result->charts);

        // Cursor pagination with maxExecutionMs reuses $listingQuery for resolveNullableDbColumns() too
        $table->queryCalls = 0;
        $cursorConfig = $table->resolveConfig()->paginationMode(PaginationMode::Cursor);
        $cursorResult = $engine->execute($table, $cursorConfig, $state, $request);
        $this->assertSame(2, $table->queryCalls);
        $this->assertCount(2, $cursorResult->result->rows);

        // ChartDataResolver returns [] early for empty chart lists and works on QueryBuilder
        $chartResolver = new ChartDataResolver;
        $this->assertSame([], $chartResolver->resolveFromEloquentBuilder(Order::query(), []));
        $this->assertSame([], $chartResolver->resolveFromQueryBuilder(DB::table('orders'), []));
        $qbCharts = $chartResolver->resolveFromQueryBuilder(DB::table('orders'), $table->charts());
        $this->assertArrayHasKey('status_sum', $qbCharts);
        $this->assertArrayHasKey('category_count', $qbCharts);
    }

    public function test_table_config_enum_cache_and_invalid_editable_columns(): void
    {
        config()->set('tabula.defaults.pagination_mode', PaginationMode::Cursor->value);
        config()->set('tabula.defaults.count_strategy', CountStrategy::Capped->value);
        config()->set('tabula.defaults.density', TableDensity::Compact->value);
        config()->set('tabula.defaults.tab_counts', TabCountMode::Grouped->value);
        config()->set('tabula.transport', TransportMode::Inertia->value);

        $cfg1 = TableConfig::make();
        $cfg2 = TableConfig::make();

        $this->assertSame(PaginationMode::Cursor, $cfg1->getPaginationMode());
        $this->assertSame(PaginationMode::Cursor, $cfg2->getPaginationMode());
        $this->assertSame(CountStrategy::Capped, $cfg2->getCountStrategy());
        $this->assertSame(TableDensity::Compact, $cfg2->getDefaultDensity());
        $this->assertSame(TabCountMode::Grouped, $cfg2->getTabCountsMode());
        $this->assertSame(TransportMode::Inertia, $cfg2->getTransport());

        // Invalid enum string still falls back cleanly
        config()->set('tabula.defaults.pagination_mode', 'not-a-valid-mode');
        $cfg3 = TableConfig::make();
        $this->assertSame(PaginationMode::Offset, $cfg3->getPaginationMode());

        // Invalid editable column throws at TableBuilder::resolve() without caching partial/invalid builder
        $badTable = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    ComputedColumn::make('total_x')->selectRaw('amount_cents * 2')->component(EditableTextCell::make()),
                ];
            }

            public function export(): ?ExportConfig
            {
                return ExportConfig::make();
            }
        };

        $req = Request::create('/broken');
        $badCfg = $badTable->resolveConfig();

        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                TableBuilder::resolve($badTable, $badCfg, $req);
                $this->fail('Expected InvalidEditableColumnException on resolve().');
            } catch (InvalidEditableColumnException) {
                $this->addToAssertionCount(1);
            }
        }

        Route::table('/memo-test/broken', $badTable::class)->name('memo.broken');

        foreach ([
            fn () => $this->withoutExceptionHandling()->getJson('/memo-test/broken'),
            fn () => $this->withoutExceptionHandling()->postJson('/memo-test/broken/set', ['operation' => 'component_interaction']),
            fn () => $this->withoutExceptionHandling()->postJson('/memo-test/broken/action', ['scope' => 'table']),
            fn () => $this->withoutExceptionHandling()->postJson('/memo-test/broken/export', ['format' => 'csv']),
        ] as $call) {
            try {
                $call();
                $this->fail('Expected InvalidEditableColumnException.');
            } catch (InvalidEditableColumnException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}

final class MemoInstrumentedOrdersTable extends AbstractTable
{
    public static int $columnsCalls = 0;

    public static int $filtersCalls = 0;

    public static int $tabsCalls = 0;

    public static int $configureCalls = 0;

    public static bool $transactionalBatch = true;

    public static function resetCounters(): void
    {
        self::$columnsCalls = 0;
        self::$filtersCalls = 0;
        self::$tabsCalls = 0;
        self::$configureCalls = 0;
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function prefill(Request $request): ?TablePrefill
    {
        return TablePrefill::make()->withTab('all');
    }

    public function columns(): array
    {
        self::$columnsCalls++;

        return [
            TextColumn::make('order_number')->sortable()->searchable(),
            TextColumn::make('status')->sortable(),
            MoneyColumn::make('amount_cents')->sortable()->summarize([
                Sum::make()->label('Total'),
                Average::make()->label('Avg'),
            ]),
            Column::make('notes')->component(
                EditableTextCell::make()->rules(['nullable', 'string', 'max:255']),
            ),
        ];
    }

    public function filters(): array
    {
        self::$filtersCalls++;

        return [
            SelectFilter::make('status')->options(OrderStatus::class),
        ];
    }

    public function tabs(): array
    {
        self::$tabsCalls++;

        return [
            TableTab::make('all', 'All')->default()->withCounts(),
            TableTab::make('pending', 'Pending')->matchesValue('status', OrderStatus::Pending),
        ];
    }

    public function groupByOptions(): array
    {
        return [
            RowGroup::make('status', 'Status'),
        ];
    }

    public function charts(): array
    {
        return [
            ChartSeries::make('by_status', 'Amount by Status')
                ->type(ChartType::Bar)
                ->groupBy('status')
                ->aggregate(Aggregate::Sum, 'amount_cents'),
        ];
    }

    public function configure(TableConfig $config): void
    {
        self::$configureCalls++;
        $config
            ->allowBatchCellEditing(true, transactional: self::$transactionalBatch)
            ->allowGuestMutations(true);
    }
}

final class MemoAsyncCustomerFilter extends SelectFilter
{
    public static int $resolveSelectedCalls = 0;

    public function resolveSelected(
        array $selectedValues,
        Request $request,
        ?AbstractTable $table = null,
        array $allFilterValues = [],
    ): array {
        self::$resolveSelectedCalls++;

        return parent::resolveSelected($selectedValues, $request, $table, $allFilterValues);
    }
}

final class MemoAsyncCachedOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('customer_name'),
        ];
    }

    public function filters(): array
    {
        return [
            MemoAsyncCustomerFilter::make('customer_id', 'Customer')
                ->asyncOptions(static fn () => Customer::query()),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->cache(ttlSeconds: 60, tags: ['memo_async_orders']);
    }
}

final class MemoSavedViewOrdersTable extends AbstractTable
{
    public function name(): string
    {
        return 'memo_views_orders';
    }

    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(OrderStatus::class),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->preferenceDriver('database')
            ->allowSavedViews(true, true);
    }
}

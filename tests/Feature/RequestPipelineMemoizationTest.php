<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use ArrayIterator;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use IteratorAggregate;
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
use Tabula\Tests\Fixtures\Models\Customer;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\Team;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;
use Tabula\Views\SavedViewData;
use Traversable;

final class RequestPipelineMemoizationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();

        Schema::create('users', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('role')->default('viewer');
            $table->unsignedBigInteger('team_id')->nullable();
            $table->timestamps();
        });

        foreach ([
            'create_tabula_user_preferences_table.php.stub',
            'create_tabula_saved_views_table.php.stub',
            'create_tabula_user_states_table.php.stub',
            'create_tabula_shareable_snapshots_table.php.stub',
        ] as $stub) {
            $migration = require __DIR__.'/../../database/migrations/'.$stub;
            $migration->up();
        }

        PkgMemoInstrumentedOrdersTable::resetCounters();
        PkgMemoAsyncCustomerFilter::$resolveSelectedCalls = 0;
        TableBuilder::flushRequestCache();
        TablePayloadSerializer::flushRequestCache();
        DatabasePreferenceStore::flushRequestCache();
    }

    protected function tearDown(): void
    {
        PkgMemoInstrumentedOrdersTable::resetCounters();
        PkgMemoAsyncCustomerFilter::$resolveSelectedCalls = 0;
        TableBuilder::flushRequestCache();
        TablePayloadSerializer::flushRequestCache();
        DatabasePreferenceStore::flushRequestCache();

        parent::tearDown();
    }

    public function test_instrumented_table_invokes_definition_methods_once_on_json_get_and_inertia_get(): void
    {
        Order::create([
            'order_number' => 'MEMO-1',
            'status' => 'pending',
            'amount_cents' => 2500,
            'ordered_at' => '2026-12-01 10:00:00',
        ]);
        Order::create([
            'order_number' => 'MEMO-2',
            'status' => 'completed',
            'amount_cents' => 7500,
            'ordered_at' => '2026-12-02 10:00:00',
        ]);

        Route::table('/pkg-memo/orders', PkgMemoInstrumentedOrdersTable::class)
            ->name('pkg.memo.orders')
            ->withPage('Orders/Memo');

        PkgMemoInstrumentedOrdersTable::resetCounters();
        $jsonRes = $this->getJson('/pkg-memo/orders/data?group_by=status&include[]=counts&include[]=summaries&include[]=groups&include[]=charts')
            ->assertOk()
            ->assertJsonPath('dynamic.tab_counts.all', 2)
            ->assertJsonPath('dynamic.tab_counts.pending', 1)
            ->assertJsonPath('summaries.amount_cents.0.value', 10000)
            ->assertJsonCount(2, 'groups')
            ->assertJsonPath('charts.by_status.key', 'by_status');

        $this->assertNotEmpty($jsonRes->json('schema_hash'));
        $this->assertSame(1, PkgMemoInstrumentedOrdersTable::$columnsCalls);
        $this->assertSame(1, PkgMemoInstrumentedOrdersTable::$filtersCalls);
        $this->assertSame(1, PkgMemoInstrumentedOrdersTable::$tabsCalls);

        PkgMemoInstrumentedOrdersTable::resetCounters();
        $this->get('/pkg-memo/orders?group_by=status&include_charts=1', ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonPath('props.pkg_memo_instrumented_ordersTable.dynamic.tab_counts.all', 2)
            ->assertJsonPath('props.pkg_memo_instrumented_ordersTable.summaries.amount_cents.0.value', 10000)
            ->assertJsonCount(2, 'props.pkg_memo_instrumented_ordersTable.groups')
            ->assertJsonPath('props.pkg_memo_instrumented_ordersTable.charts.by_status.key', 'by_status');

        $this->assertSame(1, PkgMemoInstrumentedOrdersTable::$columnsCalls);
        $this->assertSame(1, PkgMemoInstrumentedOrdersTable::$filtersCalls);
        $this->assertSame(1, PkgMemoInstrumentedOrdersTable::$tabsCalls);
    }

    public function test_twenty_change_batch_component_interaction_invokes_columns_once(): void
    {
        $orders = [];

        for ($i = 1; $i <= 20; $i++) {
            $orders[] = Order::create([
                'order_number' => "BATCH-{$i}",
                'status' => 'pending',
                'amount_cents' => 1000 * $i,
                'notes' => 'initial',
            ]);
        }

        Route::table('/pkg-memo/batch-orders', PkgMemoInstrumentedOrdersTable::class)
            ->name('pkg.memo.batch');

        $list = $this->getJson('/pkg-memo/batch-orders?per_page=25')->assertOk();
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

        PkgMemoInstrumentedOrdersTable::resetCounters();
        $this->postJson('/pkg-memo/batch-orders/set', [
            'operation' => 'batch_component_interaction',
            'changes' => $changes,
        ])->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('count', 20);

        $this->assertSame(1, PkgMemoInstrumentedOrdersTable::$columnsCalls);
        $this->assertSame(2, PkgMemoInstrumentedOrdersTable::$configureCalls);
        $this->assertSame('updated-0', $orders[0]->fresh()->notes);
        $this->assertSame('updated-19', $orders[19]->fresh()->notes);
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
        $this->assertTrue($builderB->hasColumn('scope_beta'));

        $builderA1->addColumn(TextColumn::make('extra'));
        $builderA1->prependColumn(TextColumn::make('first'));
        $this->assertTrue($builderA1->hasColumn('extra'));
        $this->assertTrue($builderA1->hasColumn('first'));

        $builderA1->removeColumn('extra');
        $this->assertFalse($builderA1->hasColumn('extra'));

        TableBuilder::flushRequestCache($request);
        $this->assertNotSame($builderA1, TableBuilder::resolve($tableA, $config, $request));
    }

    public function test_octane_isolation_prevents_cross_request_leakage(): void
    {
        $teamA = Team::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $teamB = Team::create(['name' => 'Beta', 'slug' => 'beta']);

        $adminA = new GenericUser(['id' => 1, 'name' => 'Admin A', 'role' => 'admin', 'team_id' => $teamA->id]);
        $viewerA = new GenericUser(['id' => 2, 'name' => 'Viewer A', 'role' => 'viewer', 'team_id' => $teamA->id]);
        $adminB = new GenericUser(['id' => 3, 'name' => 'Admin B', 'role' => 'admin', 'team_id' => $teamB->id]);

        $plugin = new class implements TablePlugin
        {
            public function apply(TableBuilder $builder, AbstractTable $table, Request $request): void
            {
                if (($request->user()?->role ?? null) === 'admin') {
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
                        ->visible(static fn (Request $r): bool => ($r->user()?->role ?? null) === 'admin')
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
        $reqAdmin->setUserResolver(static fn () => $adminA);
        $reqViewer = Request::create('/orders');
        $reqViewer->setUserResolver(static fn () => $viewerA);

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

        $store = new DatabasePreferenceStore(scopeResolver: static fn (Request $r): ?string => isset($r->user()->team_id) ? 'team:'.$r->user()->team_id : null);

        $reqAdminA = Request::create('/orders');
        $reqAdminA->setUserResolver(static fn () => $adminA);
        $reqAdminB = Request::create('/orders');
        $reqAdminB->setUserResolver(static fn () => $adminB);

        $store->createView($reqAdminA, 'orders', new SavedViewData(id: '', name: 'Alpha View'));
        $store->createView($reqAdminB, 'orders', new SavedViewData(id: '', name: 'Beta View'));

        $this->assertSame(['Alpha View'], array_map(static fn (SavedViewData $v): string => $v->name, $store->listViews($reqAdminA, 'orders')));
        $this->assertSame(['Beta View'], array_map(static fn (SavedViewData $v): string => $v->name, $store->listViews($reqAdminB, 'orders')));
    }

    public function test_response_cache_cold_miss_invokes_async_select_filter_resolve_selected_once(): void
    {
        $customerA = Customer::create(['name' => 'Acme Selected', 'email' => 'acme@example.test', 'country' => 'US']);
        $customerB = Customer::create(['name' => 'Beta Selected', 'email' => 'beta@example.test', 'country' => 'CA']);

        Order::create(['order_number' => 'ORD-A1', 'customer_id' => $customerA->id, 'status' => 'pending', 'amount_cents' => 1000]);
        Order::create(['order_number' => 'ORD-B1', 'customer_id' => $customerB->id, 'status' => 'pending', 'amount_cents' => 2000]);

        $table = new PkgMemoAsyncCachedOrdersTable;
        $config = $table->resolveConfig();
        $serializer = $this->app->make(TablePayloadSerializer::class);
        $engine = $this->app->make(TableQueryEngine::class);
        $responseCache = $this->app->make(TableResponseCache::class);

        $request = Request::create('/orders', 'GET', ['filters' => ['customer_id' => (string) $customerA->id]]);
        $state = new TableQueryState(
            filters: ['customer_id' => (string) $customerA->id],
            now: '2026-12-05T00:00:00Z',
            timezone: 'UTC',
        );

        PkgMemoAsyncCustomerFilter::$resolveSelectedCalls = 0;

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

        $this->assertSame(1, PkgMemoAsyncCustomerFilter::$resolveSelectedCalls);
        $this->assertSame($schemaHash, $payload['schema_hash']);
        $this->assertSame([
            ['value' => (string) $customerA->id, 'label' => 'Acme Selected'],
        ], $payload['schema']['filters'][0]['options']);

        $stateB = new TableQueryState(
            filters: ['customer_id' => (string) $customerB->id],
            now: '2026-12-05T00:00:00Z',
            timezone: 'UTC',
        );
        $this->assertNotSame($schemaHash, $serializer->computeSchemaHash($table, $config, $stateB, $request));
        $this->assertSame(2, PkgMemoAsyncCustomerFilter::$resolveSelectedCalls);
    }

    public function test_database_preference_store_single_query_lazy_teams_and_write_invalidation(): void
    {
        config()->set('tabula.preferences.driver', 'database');
        config()->set('tabula.preferences.allow_saved_views', true);
        config()->set('tabula.preferences.allow_shared_views', true);

        Order::create(['order_number' => 'VIEW-1', 'status' => 'pending']);
        Order::create(['order_number' => 'VIEW-2', 'status' => 'completed']);

        $team = Team::create(['name' => 'Memo Team', 'slug' => 'memo-team']);
        $owner = new GenericUser(['id' => 11, 'name' => 'Owner', 'role' => 'admin', 'team_id' => $team->id]);
        $viewer = new GenericUser(['id' => 22, 'name' => 'Viewer', 'role' => 'viewer', 'team_id' => $team->id]);

        $storeA = new DatabasePreferenceStore;
        $storeB = new DatabasePreferenceStore;

        $ownerReq = Request::create('/orders');
        $ownerReq->setUserResolver(static fn () => $owner);

        $savedView = $storeA->createView($ownerReq, 'pkg_memo_views_orders', new SavedViewData(
            id: '',
            name: 'Pending View',
            state: ['filters' => ['status' => 'pending']],
        ));
        $storeA->createView($ownerReq, 'pkg_memo_views_orders', new SavedViewData(
            id: '',
            name: 'Team View 1',
            isShared: true,
            sharedWithTeams: [$team->id],
            state: ['search' => 'VIEW'],
        ));
        $storeA->createView($ownerReq, 'pkg_memo_views_orders', new SavedViewData(
            id: '',
            name: 'Team View 2',
            isShared: true,
            sharedWithTeams: [$team->id],
            state: ['search' => 'VIEW-2'],
        ));

        Route::table('/pkg-memo/views-orders', PkgMemoSavedViewOrdersTable::class)
            ->name('pkg.memo.views');

        DB::enableQueryLog();
        DB::flushQueryLog();
        $res = $this->actingAs($owner)->getJson('/pkg-memo/views-orders?view='.$savedView->id)->assertOk();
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

        // Two separate DatabasePreferenceStore instances share WeakMap cache and invalidate on create/update/delete
        $viewerReq = Request::create('/orders');
        $viewerReq->setUserResolver(static fn () => $viewer);

        DB::enableQueryLog();
        DB::flushQueryLog();
        $first = $storeA->listViews($viewerReq, 'pkg_memo_views_orders');
        $second = $storeB->listViews($viewerReq, 'pkg_memo_views_orders');
        $listQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(1, $listQueries);
        $this->assertCount(2, $first);
        $this->assertSame($first[0]->id, $second[0]->id);

        $freshOwnerReq = Request::create('/orders');
        $freshOwnerReq->setUserResolver(static fn () => $owner);
        $this->assertCount(3, $storeA->listViews($freshOwnerReq, 'pkg_memo_views_orders'));

        $created = $storeA->createView($freshOwnerReq, 'pkg_memo_views_orders', new SavedViewData(id: '', name: 'Created', state: []));
        $this->assertCount(4, $storeB->listViews($freshOwnerReq, 'pkg_memo_views_orders'));

        $storeA->updateView($freshOwnerReq, 'pkg_memo_views_orders', $created->id, new SavedViewData(id: $created->id, name: 'Updated', state: []));
        $this->assertSame('Updated', $storeB->listViews($freshOwnerReq, 'pkg_memo_views_orders')[3]->name);

        $storeA->deleteView($freshOwnerReq, 'pkg_memo_views_orders', $created->id);
        $this->assertCount(3, $storeB->listViews($freshOwnerReq, 'pkg_memo_views_orders'));

        // Lazy team extraction runs once across multiple team-shared views
        $teamProxy = new class($team->id) implements IteratorAggregate
        {
            public int $iterations = 0;

            public function __construct(private readonly int $teamId) {}

            public function getIterator(): Traversable
            {
                $this->iterations++;

                return new ArrayIterator([$this->teamId]);
            }
        };

        $teamSpyUser = new GenericUser(['id' => $viewer->getAuthIdentifier(), 'role' => 'viewer', 'teams' => $teamProxy]);
        $spyReq = Request::create('/orders');
        $spyReq->setUserResolver(static fn () => $teamSpyUser);

        $this->assertCount(2, $storeA->listViews($spyReq, 'pkg_memo_views_orders'));
        $this->assertSame(1, $teamProxy->iterations);
    }

    public function test_shared_aggregate_query_probe_elimination_and_enum_cache_and_invalid_editable(): void
    {
        Order::create(['order_number' => 'AGG-1', 'status' => 'pending', 'amount_cents' => 3000]);
        Order::create(['order_number' => 'AGG-2', 'status' => 'completed', 'amount_cents' => 7000]);

        $table = new class extends AbstractTable
        {
            public int $queryCalls = 0;

            public ?string $seenPageData = null;

            public function query(): Builder
            {
                $this->queryCalls++;

                return Order::query();
            }

            public function beforeQuery(Builder $query, TableQueryContext $context): void
            {
                if ($context->pageData('marker') !== null) {
                    $this->seenPageData = (string) $context->pageData('marker');
                }
            }

            public function afterPaginate(Collection $pageModels, TableQueryContext $context): array
            {
                return ['marker' => 'ok'];
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number'),
                    TextColumn::make('status'),
                    MoneyColumn::make('amount_cents')->summarize([
                        Sum::make()->label('Sum'),
                        CustomSummary::make('mutator', 'Custom', static function (Builder $q): int {
                            $q->where('status', '__invalid__');

                            return 42;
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
                    ChartSeries::make('status_sum', 'Status Sum')->type(ChartType::Bar)->groupBy('status')->aggregate(Aggregate::Sum, 'amount_cents'),
                    ChartSeries::make('status_count', 'Status Count')->type(ChartType::Donut)->groupBy('status')->aggregate(Aggregate::Count),
                ];
            }

            public function configure(TableConfig $config): void
            {
                $config->guardrails(static fn ($g) => $g->maxExecutionMs(5000));
            }
        };

        $config = $table->resolveConfig();
        $state = new TableQueryState(groupBy: 'status', now: '2026-12-05T00:00:00Z', timezone: 'UTC');
        $request = Request::create('/orders?include[]=summaries&include[]=groups&include[]=charts');

        $engine = $this->app->make(TableQueryEngine::class);
        $result = $engine->execute($table, $config, $state, $request);

        $this->assertSame(2, $table->queryCalls);
        $this->assertSame('ok', $table->seenPageData);
        $this->assertSame(10000, $result->summaries['amount_cents'][0]['value']);
        $this->assertSame(42, $result->summaries['amount_cents'][1]['value']);
        $this->assertCount(2, $result->groups);
        $this->assertCount(2, $result->charts);

        $chartResolver = new ChartDataResolver;
        $this->assertSame([], $chartResolver->resolveFromEloquentBuilder(Order::query(), []));
        $this->assertSame([], $chartResolver->resolveFromQueryBuilder(DB::table('orders'), []));

        // Enum caching across repeated TableConfig instantiations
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

        // Invalid editable column throws repeatedly without caching invalid builder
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

        $badReq = Request::create('/broken');
        $badCfg = $badTable->resolveConfig();

        for ($i = 0; $i < 2; $i++) {
            try {
                TableBuilder::resolve($badTable, $badCfg, $badReq);
                $this->fail('Expected InvalidEditableColumnException.');
            } catch (InvalidEditableColumnException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}

final class PkgMemoInstrumentedOrdersTable extends AbstractTable
{
    public static int $columnsCalls = 0;

    public static int $filtersCalls = 0;

    public static int $tabsCalls = 0;

    public static int $configureCalls = 0;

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
            SelectFilter::make('status')->options([
                'pending' => 'Pending',
                'completed' => 'Completed',
            ]),
        ];
    }

    public function tabs(): array
    {
        self::$tabsCalls++;

        return [
            TableTab::make('all', 'All')->default()->withCounts(),
            TableTab::make('pending', 'Pending')->matchesValue('status', 'pending'),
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
        $config->allowBatchCellEditing(true)->allowGuestMutations(true);
    }
}

final class PkgMemoAsyncCustomerFilter extends SelectFilter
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

final class PkgMemoAsyncCachedOrdersTable extends AbstractTable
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

    public function filters(): array
    {
        return [
            PkgMemoAsyncCustomerFilter::make('customer_id', 'Customer')
                ->asyncOptions(static fn () => Customer::query()),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->cache(ttlSeconds: 60, tags: ['pkg_memo_async_orders']);
    }
}

final class PkgMemoSavedViewOrdersTable extends AbstractTable
{
    public function name(): string
    {
        return 'pkg_memo_views_orders';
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
            SelectFilter::make('status')->options([
                'pending' => 'Pending',
                'completed' => 'Completed',
            ]),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->preferenceDriver('database')
            ->allowSavedViews(true, true);
    }
}

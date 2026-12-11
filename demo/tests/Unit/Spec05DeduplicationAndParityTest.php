<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Tables\BatchEditingOrdersTable;
use App\Tables\BulkWorkflowsShowcaseTable;
use App\Tables\OrdersTable;
use App\Tables\Views\CompactLedgerView;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tabula\AbstractTable;
use Tabula\Charts\ChartDataResolver;
use Tabula\Charts\ChartSeries;
use Tabula\Columns\CountColumn;
use Tabula\Columns\ExistsColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\SumColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\MoneyCell;
use Tabula\Console\Concerns\ResolvesTableStubs;
use Tabula\Console\MakeTableCommand;
use Tabula\Console\MakeTableComponentCommand;
use Tabula\Console\MakeTableViewCommand;
use Tabula\Contracts\DataSource;
use Tabula\DataSources\CollectionDataSource;
use Tabula\DataSources\QueryBuilderDataSource;
use Tabula\Drivers\Preferences\ClientPreferenceStore;
use Tabula\Drivers\Preferences\DatabasePreferenceStore;
use Tabula\Drivers\Preferences\NullPreferenceStore;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Drivers\State\DatabaseStateStore;
use Tabula\Drivers\State\StateManager;
use Tabula\Enums\Aggregate;
use Tabula\Enums\ChartType;
use Tabula\Enums\PaginationMode;
use Tabula\Events\TableQueryExecuted;
use Tabula\Exports\ExportManager;
use Tabula\Exports\ExportStatusManager;
use Tabula\Filters\MultiSelectFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Grouping\GroupSummaryResolver;
use Tabula\Grouping\RowGroup;
use Tabula\Jobs\RunBulkActionJob;
use Tabula\Query\SqlSummaryCompiler;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Search\SearchConfig;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\Security\RowLockManager;
use Tabula\Snapshots\SnapshotManager;
use Tabula\Summaries\Average;
use Tabula\Summaries\Count;
use Tabula\Summaries\Sum;
use Tabula\Support\AbstractDriverManager;
use Tabula\Support\IndexedCacheStore;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Testing\InteractsWithTables;
use Tabula\Views\ColumnPreferences;
use Tabula\Views\Modes\CalendarView;
use Tabula\Views\Modes\CustomViewMode;
use Tabula\Views\Modes\GridView;
use Tabula\Views\Modes\KanbanView;
use Tabula\Views\Modes\TableViewMode;
use Tests\TestCase;

final class Spec05DeduplicationAndParityTest extends TestCase
{
    use InteractsWithTables;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_database_preference_and_state_stores_use_distinct_lock_keys_and_clean_up_null_tenant_duplicates(): void
    {
        $user = User::factory()->create();
        $req = Request::create('/orders');
        $req->setUserResolver(static fn (): User => $user);

        $ownerType = $user->getMorphClass();
        $ownerId = (string) $user->id;
        $now = now();

        DB::table('tabula_user_preferences')->insert([
            [
                'id' => (string) Str::ulid(),
                'table_name' => 'spec05_orders',
                'owner_type' => $ownerType,
                'owner_id' => $ownerId,
                'tenant_scope' => null,
                'schema_version' => 1,
                'preferences' => json_encode(['visible' => ['dup1']], JSON_THROW_ON_ERROR),
                'created_at' => $now->subMinute(),
                'updated_at' => $now->subMinute(),
            ],
            [
                'id' => (string) Str::ulid(),
                'table_name' => 'spec05_orders',
                'owner_type' => $ownerType,
                'owner_id' => $ownerId,
                'tenant_scope' => null,
                'schema_version' => 1,
                'preferences' => json_encode(['visible' => ['dup2']], JSON_THROW_ON_ERROR),
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        DB::table('tabula_user_states')->insert([
            [
                'id' => (string) Str::ulid(),
                'table_name' => 'spec05_orders',
                'owner_type' => $ownerType,
                'owner_id' => $ownerId,
                'tenant_scope' => null,
                'state' => json_encode(['search' => 'dup1'], JSON_THROW_ON_ERROR),
                'created_at' => $now->subMinute(),
                'updated_at' => $now->subMinute(),
            ],
            [
                'id' => (string) Str::ulid(),
                'table_name' => 'spec05_orders',
                'owner_type' => $ownerType,
                'owner_id' => $ownerId,
                'tenant_scope' => null,
                'state' => json_encode(['search' => 'dup2'], JSON_THROW_ON_ERROR),
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        config()->set('tabula.preferences.drivers.database.scope_resolver', null);

        $prefStore = new DatabasePreferenceStore(scopeResolver: null);
        $stateStore = new DatabaseStateStore(preferences: new PreferenceManager);

        $expectedPrefLockKey = 'tabula:upsert:prefs:spec05_orders:'.$ownerType.':'.$ownerId;
        $expectedStateLockKey = 'tabula:upsert:state:spec05_orders:'.$ownerType.':'.$ownerId;
        $this->assertNotSame($expectedPrefLockKey, $expectedStateLockKey);

        $mockLock = new class
        {
            public int $calls = 0;

            public function block(int $seconds, callable $callback): mixed
            {
                $this->calls++;

                return $callback();
            }
        };

        Cache::shouldReceive('lock')
            ->once()
            ->with($expectedPrefLockKey, 5)
            ->andReturn($mockLock);

        Cache::shouldReceive('lock')
            ->once()
            ->with($expectedStateLockKey, 5)
            ->andReturn($mockLock);

        $prefStore->savePreferences($req, 'spec05_orders', new ColumnPreferences(visible: ['order_number', 'amount_cents']));
        $stateStore->put($req, 'spec05_orders', ['search' => 'spec05-fresh']);

        $this->assertSame(2, $mockLock->calls);
        $this->assertSame(1, DB::table('tabula_user_preferences')->where('table_name', 'spec05_orders')->whereNull('tenant_scope')->count());
        $this->assertSame(['order_number', 'amount_cents'], $prefStore->getPreferences($req, 'spec05_orders')?->visible);
        $this->assertSame(1, DB::table('tabula_user_states')->where('table_name', 'spec05_orders')->whereNull('tenant_scope')->count());
        $this->assertSame(['search' => 'spec05-fresh'], $stateStore->get($req, 'spec05_orders'));
    }

    public function test_select_filter_multiple_parity_with_multi_select_filter_across_all_layers(): void
    {
        $usCustomer = Customer::factory()->create(['country' => 'US']);
        $caCustomer = Customer::factory()->create(['country' => 'CA']);

        $ordPending = Order::factory()->forCustomer($usCustomer)->create([
            'order_number' => 'ORD-S05-PEND',
            'status' => OrderStatus::Pending,
            'metadata' => ['tier' => 'gold'],
        ]);
        $ordProcessing = Order::factory()->forCustomer($caCustomer)->create([
            'order_number' => 'ORD-S05-PROC',
            'status' => OrderStatus::Processing,
            'metadata' => ['tier' => 'silver'],
        ]);
        $ordCancelled = Order::factory()->forCustomer($caCustomer)->create([
            'order_number' => 'ORD-S05-CANC',
            'status' => OrderStatus::Cancelled,
            'metadata' => ['tier' => 'bronze'],
        ]);

        $options = OrderStatus::options();
        $request = Request::create('/orders');

        $single = SelectFilter::make('status')->options($options);
        $fluent = SelectFilter::make('status')->options($options)->multiple();
        $toggledOff = SelectFilter::make('status')->options($options)->multiple()->multiple(false);
        $legacy = MultiSelectFilter::make('status')->options($options);

        $this->assertFalse($single->isMultiple());
        $this->assertSame('select', $single->type());
        $this->assertFalse($toggledOff->isMultiple());
        $this->assertTrue($fluent->isMultiple());
        $this->assertTrue($legacy->isMultiple());
        $this->assertSame('multi_select', $fluent->type());
        $this->assertSame($legacy->toSchema($request), $fluent->toSchema($request));
        $this->assertEquals($legacy->validationRules($request), $fluent->validationRules($request));

        $fluentRules = $fluent->validationRules($request);
        $ruleMap = ['status' => $fluentRules[''], 'status.*' => $fluentRules['*']];
        $this->assertTrue(Validator::make(['status' => ['pending', 'cancelled']], $ruleMap)->passes());
        $this->assertFalse(Validator::make(['status' => 'pending'], $ruleMap)->passes());
        $this->assertFalse(Validator::make(['status' => ['not_a_status']], $ruleMap)->passes());

        // Eloquent, dot-relation, JsonPath, and structured search parity
        $engine = $this->app->make(TableQueryEngine::class);
        $buildEloquentTable = static fn (bool $useFluent): AbstractTable => new class($useFluent, $options) extends AbstractTable
        {
            /**
             * @param  list<array{value: string, label: string}>  $options
             */
            public function __construct(
                private readonly bool $useFluent,
                private readonly array $options,
            ) {}

            public function query(): Builder
            {
                return Order::query()->orderBy('id');
            }

            public function search(): ?SearchConfig
            {
                return SearchConfig::auto()->structured(true);
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number')->searchable(),
                ];
            }

            public function filters(): array
            {
                return [
                    $this->useFluent
                        ? SelectFilter::make('status')->options($this->options)->multiple()
                        : MultiSelectFilter::make('status')->options($this->options),
                    $this->useFluent
                        ? SelectFilter::make('country')->column('customer.country')->options(['US' => 'US', 'CA' => 'CA'])->multiple()
                        : MultiSelectFilter::make('country')->column('customer.country')->options(['US' => 'US', 'CA' => 'CA']),
                    $this->useFluent
                        ? SelectFilter::make('tier')->jsonPath('metadata->tier')->options(['gold' => 'Gold', 'silver' => 'Silver', 'bronze' => 'Bronze'])->multiple()
                        : MultiSelectFilter::make('tier')->jsonPath('metadata->tier')->options(['gold' => 'Gold', 'silver' => 'Silver', 'bronze' => 'Bronze']),
                ];
            }
        };

        $fluentEloquent = $buildEloquentTable(true);
        $legacyEloquent = $buildEloquentTable(false);

        $multiFilterState = new TableQueryState(filters: [
            'status' => ['pending', 'cancelled'],
        ]);
        $fluentIds = $engine->execute($fluentEloquent, $fluentEloquent->resolveConfig(), $multiFilterState, $request)->result->rows->pluck('id')->all();
        $legacyIds = $engine->execute($legacyEloquent, $legacyEloquent->resolveConfig(), $multiFilterState, $request)->result->rows->pluck('id')->all();
        $this->assertSame([$ordPending->id, $ordCancelled->id], $fluentIds);
        $this->assertSame($legacyIds, $fluentIds);

        $relAndJsonState = new TableQueryState(filters: [
            'country' => ['US', 'CA'],
            'tier' => ['gold', 'silver'],
        ]);
        $fluentRelJsonIds = $engine->execute($fluentEloquent, $fluentEloquent->resolveConfig(), $relAndJsonState, $request)->result->rows->pluck('id')->all();
        $legacyRelJsonIds = $engine->execute($legacyEloquent, $legacyEloquent->resolveConfig(), $relAndJsonState, $request)->result->rows->pluck('id')->all();
        $this->assertSame([$ordPending->id, $ordProcessing->id], $fluentRelJsonIds);
        $this->assertSame($legacyRelJsonIds, $fluentRelJsonIds);

        $structuredFluent = $engine->execute($fluentEloquent, $fluentEloquent->resolveConfig(), new TableQueryState(search: 'status:pending'), $request)->result->rows->pluck('id')->all();
        $structuredLegacy = $engine->execute($legacyEloquent, $legacyEloquent->resolveConfig(), new TableQueryState(search: 'status:pending'), $request)->result->rows->pluck('id')->all();
        $this->assertSame([$ordPending->id], $structuredFluent);
        $this->assertSame($structuredLegacy, $structuredFluent);

        // QueryBuilderDataSource & CollectionDataSource parity
        $buildQbTable = static fn (bool $useFluent): AbstractTable => new class($useFluent, $options) extends AbstractTable
        {
            /**
             * @param  list<array{value: string, label: string}>  $options
             */
            public function __construct(
                private readonly bool $useFluent,
                private readonly array $options,
            ) {}

            public function dataSource(): DataSource
            {
                return QueryBuilderDataSource::make(DB::table('orders')->whereNull('deleted_at')->orderBy('id'));
            }

            public function columns(): array
            {
                return [TextColumn::make('order_number')];
            }

            public function filters(): array
            {
                return [
                    $this->useFluent
                        ? SelectFilter::make('status')->options($this->options)->multiple()
                        : MultiSelectFilter::make('status')->options($this->options),
                ];
            }
        };

        $qbFluent = $buildQbTable(true);
        $qbLegacy = $buildQbTable(false);
        $this->assertSame(
            [$ordPending->id, $ordCancelled->id],
            $engine->execute($qbFluent, $qbFluent->resolveConfig(), $multiFilterState, $request)->result->rows->pluck('id')->all(),
        );
        $this->assertSame(
            $engine->execute($qbLegacy, $qbLegacy->resolveConfig(), $multiFilterState, $request)->result->rows->pluck('id')->all(),
            $engine->execute($qbFluent, $qbFluent->resolveConfig(), $multiFilterState, $request)->result->rows->pluck('id')->all(),
        );

        $allOrders = Order::query()->orderBy('id')->get();
        $buildCollectionTable = static fn (bool $useFluent): AbstractTable => new class($useFluent, $options, $allOrders) extends AbstractTable
        {
            /**
             * @param  list<array{value: string, label: string}>  $options
             */
            public function __construct(
                private readonly bool $useFluent,
                private readonly array $options,
                private readonly mixed $rows,
            ) {}

            public function dataSource(): DataSource
            {
                return CollectionDataSource::make($this->rows);
            }

            public function columns(): array
            {
                return [TextColumn::make('order_number')];
            }

            public function filters(): array
            {
                return [
                    $this->useFluent
                        ? SelectFilter::make('status')->options($this->options)->multiple()
                        : MultiSelectFilter::make('status')->options($this->options),
                ];
            }
        };

        $colFluent = $buildCollectionTable(true);
        $colLegacy = $buildCollectionTable(false);
        $this->assertSame(
            [$ordPending->id, $ordCancelled->id],
            $engine->execute($colFluent, $colFluent->resolveConfig(), $multiFilterState, $request)->result->rows->pluck('id')->all(),
        );
        $this->assertSame(
            $engine->execute($colLegacy, $colLegacy->resolveConfig(), $multiFilterState, $request)->result->rows->pluck('id')->all(),
            $engine->execute($colFluent, $colFluent->resolveConfig(), $multiFilterState, $request)->result->rows->pluck('id')->all(),
        );

        // TableFilterOptionsController + fetchOptions / resolveSelected parity
        $queryFluent = SelectFilter::make('status')->optionsFromQuery()->multiple();
        $queryLegacy = MultiSelectFilter::make('status')->optionsFromQuery();
        $this->assertSame(
            $queryLegacy->fetchOptions($legacyEloquent, $request, 'pend'),
            $queryFluent->fetchOptions($fluentEloquent, $request, 'pend'),
        );
        $this->assertSame(
            $queryLegacy->resolveSelected(['pending'], $request, $legacyEloquent),
            $queryFluent->resolveSelected(['pending'], $request, $fluentEloquent),
        );

        Route::table('/spec05-filter-probe', Spec05FilterOptionsProbeTable::class)
            ->name('spec05.filter-probe')
            ->register();

        $httpFluentOpts = $this->getJson('/spec05-filter-probe/filters/statuses_fluent/options?q=pend')
            ->assertOk()
            ->json();
        $httpLegacyOpts = $this->getJson('/spec05-filter-probe/filters/statuses_legacy/options?q=pend')
            ->assertOk()
            ->json();
        $this->assertSame($httpLegacyOpts, $httpFluentOpts);
        $this->assertSame('pending', $httpFluentOpts['options'][0]['value'] ?? null);

        // Schema export & TypeScript codegen parity
        $suffix = bin2hex(random_bytes(4));
        $tmpDir = sys_get_temp_dir().'/tabula_spec05_types_'.$suffix;
        $className = 'Spec05SelectParity'.$suffix.'Table';
        $tableFile = "{$tmpDir}/{$className}.php";
        $schemaOut = "{$tmpDir}/schema.json";
        $typesOut = "{$tmpDir}/types.d.ts";

        File::ensureDirectoryExists($tmpDir);
        File::put($tableFile, <<<PHP
<?php

declare(strict_types=1);

namespace Tests\\Temp;

use App\\Models\\Order;
use Illuminate\\Database\\Eloquent\\Builder;
use Tabula\\AbstractTable;
use Tabula\\Columns\\TextColumn;
use Tabula\\Filters\\MultiSelectFilter;
use Tabula\\Filters\\SelectFilter;

final class {$className} extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [TextColumn::make('order_number')];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('fluent_statuses')->column('status')->options(['pending' => 'Pending', 'completed' => 'Completed'])->multiple(),
            MultiSelectFilter::make('legacy_statuses')->column('status')->options(['pending' => 'Pending', 'completed' => 'Completed']),
        ];
    }
}
PHP);

        try {
            $fqcn = "Tests\\Temp\\{$className}";
            require_once $tableFile;

            Artisan::call('tabula:schema', ['table' => $fqcn, '--output' => $schemaOut]);
            $exported = json_decode(File::get($schemaOut), true, 512, JSON_THROW_ON_ERROR);
            $prefix = Str::studly($className);
            $filterProps = $exported['$defs']["{$prefix}Filters"]['properties'] ?? [];
            $this->assertSame($filterProps['legacy_statuses'], $filterProps['fluent_statuses']);

            Artisan::call('tabula:types', ['--path' => [$tmpDir], '--output' => $typesOut]);
            $ts = File::get($typesOut);
            $this->assertStringContainsString('fluent_statuses?: string[] | undefined;', $ts);
            $this->assertStringContainsString('legacy_statuses?: string[] | undefined;', $ts);
        } finally {
            File::deleteDirectory($tmpDir);
        }
    }

    public function test_indexed_cache_store_and_snapshot_export_bulk_batch_callers(): void
    {
        Cache::flush();
        $now = CarbonImmutable::parse('2026-12-08T12:00:00Z');
        CarbonImmutable::setTestNow($now);

        // 1. Direct IndexedCacheStore lifecycle
        $evictions = [];
        $store = new IndexedCacheStore(
            indexKey: 'tabula:spec05:idx',
            entryPrefix: 'tabula:spec05:',
            indexMetaResolver: static fn (array $payload, CarbonImmutable $expiresAt): array => [
                'expires_at' => $expiresAt->toIso8601String(),
                'status' => (string) ($payload['status'] ?? 'pending'),
            ],
            onEvict: static function (string $id, array $meta, ?array $record) use (&$evictions): void {
                $evictions[] = ['id' => $id, 'meta' => $meta, 'record' => $record];
            },
        );

        $store->put('rec-1', ['status' => 'queued'], $now->addMinutes(10));
        $store->update('rec-1', static fn (?array $existing): array => [...($existing ?? []), 'status' => 'completed']);
        $store->update('rec-2', static fn (?array $existing): array => $existing ?? ['status' => 'processing'], $now->addMinutes(5));
        $this->assertNull($store->update('rec-3', static fn (): ?array => null));

        CarbonImmutable::setTestNow($now->addMinutes(6));
        $this->assertNull($store->get('rec-2', evictExpired: false));
        $this->assertSame([], $evictions);
        $this->assertNull($store->get('rec-2', evictExpired: true));
        $this->assertCount(1, $evictions);
        $this->assertSame('rec-2', $evictions[0]['id']);
        $this->assertSame(1, $store->pruneExpired(static fn (string $id, array $meta): bool => ($meta['status'] ?? '') === 'completed'));
        $this->assertNull($store->get('rec-1'));

        // 2. SnapshotManager ('cache' driver) lifecycle & tenant isolation
        CarbonImmutable::setTestNow($now);
        config()->set('tabula.snapshots.driver', 'cache');
        $tenant = 'tenant-alpha';
        config()->set('tabula.preferences.drivers.database.scope_resolver', static function () use (&$tenant): ?string {
            return $tenant;
        });

        $table = $this->app->make(OrdersTable::class);
        $config = $table->resolveConfig();
        $snapshots = $this->app->make(SnapshotManager::class);
        $req = Request::create('/demo/orders');

        $snapshotId = $snapshots->create($table, $config, $req, ['filters' => ['status' => ['pending']]]);
        $this->assertSame(['filters' => ['status' => ['pending']]], $snapshots->resolve($snapshotId, $table, $req));

        $tenant = 'tenant-beta';
        $this->assertNull($snapshots->resolve($snapshotId, $table, $req));

        $tenant = 'tenant-alpha';
        CarbonImmutable::setTestNow($now->addDays(40));
        $this->assertGreaterThanOrEqual(1, $snapshots->pruneExpired());
        $this->assertNull($snapshots->resolve($snapshotId, $table, $req));

        // 3. ExportStatusManager ('cache' driver) eviction cleans up stored artifact file
        CarbonImmutable::setTestNow($now);
        Storage::fake('local');
        Storage::disk('local')->put('tabula/exports/spec05.csv', "order_number\nORD-1\n");

        /** @var ExportStatusManager $exportStatuses */
        $exportStatuses = $this->app->make(ExportStatusManager::class);
        $exportStatuses->put('exp-spec05', [
            'status' => 'queued',
            'disk' => 'local',
            'path' => 'tabula/exports/spec05.csv',
        ], 5);
        $exportStatuses->update('exp-spec05', ['status' => 'completed']);
        $this->assertSame('completed', $exportStatuses->get('exp-spec05')['status'] ?? null);

        CarbonImmutable::setTestNow($now->addMinutes(10));
        $this->assertNull($exportStatuses->get('exp-spec05'));
        Storage::disk('local')->assertExists('tabula/exports/spec05.csv');

        $this->assertGreaterThanOrEqual(1, $exportStatuses->pruneExpired());
        Storage::disk('local')->assertMissing('tabula/exports/spec05.csv');

        // 4. RunBulkActionJob batch state + custom predicate pruning
        CarbonImmutable::setTestNow($now);
        RunBulkActionJob::writeBatchState('batch-proc', ['status' => 'processing', 'processed_rows' => 5]);
        RunBulkActionJob::writeBatchState('batch-done', ['status' => 'completed', 'processed_rows' => 10]);

        $this->assertSame(5, RunBulkActionJob::readBatchState('batch-proc')['processed_rows'] ?? null);
        $this->assertSame(0, RunBulkActionJob::pruneBatches(includeCompleted: false));
        $this->assertNotNull(RunBulkActionJob::readBatchState('batch-done'));

        $this->assertGreaterThanOrEqual(1, RunBulkActionJob::pruneBatches(includeCompleted: true));
        $this->assertNull(RunBulkActionJob::readBatchState('batch-done'));
        $this->assertNotNull(RunBulkActionJob::readBatchState('batch-proc'));
    }

    public function test_sql_summary_compiler_and_resolvers_parity_plus_table_query_engine_dispatch_event(): void
    {
        Order::factory()->create([
            'order_number' => 'PAR-1',
            'status' => OrderStatus::Pending,
            'amount_cents' => 1500,
            'currency' => 'USD',
            'ordered_at' => '2026-10-05 10:00:00',
        ]);
        Order::factory()->create([
            'order_number' => 'PAR-2',
            'status' => OrderStatus::Pending,
            'amount_cents' => 2500,
            'currency' => 'EUR',
            'ordered_at' => '2026-10-06 10:00:00',
        ]);
        Order::factory()->create([
            'order_number' => 'PAR-3',
            'status' => OrderStatus::Completed,
            'amount_cents' => 4000,
            'currency' => 'USD',
            'ordered_at' => '2026-11-02 10:00:00',
        ]);

        $eloquentQuery = Order::query();
        $qbQuery = DB::table('orders')->whereNull('deleted_at');

        // 1. SqlSummaryCompiler::executeDataSourceSummaries() parity
        $specs = [
            'amount_sum' => ['column' => 'amount_cents', 'aggregate' => 'sum'],
            'amount_avg' => ['column' => 'amount_cents', 'aggregate' => 'avg'],
            'rows_count' => ['column' => '*', 'aggregate' => 'count'],
        ];
        $eloquentSum = SqlSummaryCompiler::executeDataSourceSummaries($eloquentQuery, $specs);
        $qbSum = SqlSummaryCompiler::executeDataSourceSummaries($qbQuery, $specs);
        $this->assertSame($eloquentSum, $qbSum);
        $this->assertSame(8000, $eloquentSum['amount_sum']);
        $this->assertSame(3, $eloquentSum['rows_count']);

        // 2. SqlSummaryCompiler::executeBatchedColumnSummaries() & executeSelectionSummaries()
        $amountCol = MoneyColumn::make('amount_cents', 'Amount')
            ->currencyColumn('currency')
            ->summarize([
                Sum::make()->label('Total'),
                Sum::make()->groupByCurrency()->label('By Currency'),
                Average::make()->label('Average'),
            ]);
        $batched = SqlSummaryCompiler::executeBatchedColumnSummaries($eloquentQuery, [$amountCol]);
        $this->assertSame(8000, $batched['amount_cents'][0]);
        $byCurrency = $batched['amount_cents'][1];
        ksort($byCurrency);
        $this->assertSame(['EUR' => 2500, 'USD' => 5500], $byCurrency);
        $this->assertEqualsWithDelta(2666.67, (float) $batched['amount_cents'][2], 0.01);

        $selectionDefs = ['amount_cents' => [Sum::make()->label('Sum'), Count::make()->label('Count')]];
        $selResult = SqlSummaryCompiler::executeSelectionSummaries($eloquentQuery, $selectionDefs, isEmpty: false);
        $this->assertSame(8000, $selResult['amount_cents'][0]['value']);
        $this->assertSame(3, $selResult['amount_cents'][1]['value']);

        $emptySel = SqlSummaryCompiler::executeSelectionSummaries($eloquentQuery, $selectionDefs, isEmpty: true);
        $this->assertNull($emptySel['amount_cents'][0]['value']);
        $this->assertSame(0, $emptySel['amount_cents'][1]['value']);

        // 3. ChartDataResolver parity across Eloquent & QueryBuilder
        $charts = [
            ChartSeries::make('by_status', 'By Status')
                ->type(ChartType::Bar)
                ->groupByEnum('status', OrderStatus::class)
                ->aggregate(Aggregate::Sum, 'amount_cents'),
        ];
        $chartResolver = new ChartDataResolver;
        $eloquentCharts = $chartResolver->resolveFromBuilder($eloquentQuery, $charts);
        $qbCharts = $chartResolver->resolveFromBuilder($qbQuery, $charts);
        $this->assertSame($eloquentCharts, $qbCharts);
        $this->assertSame($eloquentCharts, $chartResolver->resolveFromEloquentBuilder($eloquentQuery, $charts));
        $this->assertSame($qbCharts, $chartResolver->resolveFromQueryBuilder($qbQuery, $charts));
        $this->assertSame([4000, 4000], $eloquentCharts['by_status']['values']);

        // 4. GroupSummaryResolver parity across Eloquent & QueryBuilder
        $group = RowGroup::make('status', 'Status');
        $groupResolver = new GroupSummaryResolver;
        $eloquentGroups = $groupResolver->resolveFromBuilder($eloquentQuery, $group, [$amountCol]);
        $qbGroups = $groupResolver->resolveFromBuilder($qbQuery, $group, [$amountCol]);
        $this->assertSame($eloquentGroups, $qbGroups);
        $this->assertSame($eloquentGroups, $groupResolver->resolveFromEloquentBuilder($eloquentQuery, $group, [$amountCol]));
        $this->assertSame($qbGroups, $groupResolver->resolveFromQueryBuilder($qbQuery, $group, [$amountCol]));
        $this->assertSame(
            $groupResolver->resolveEloquentGroupExpression($eloquentQuery, 'pgsql', $group),
            $groupResolver->resolveGroupExpression($eloquentQuery, 'pgsql', $group),
        );
        $this->assertSame(
            $groupResolver->resolveBaseGroupExpression($qbQuery, 'pgsql', $group),
            $groupResolver->resolveGroupExpression($qbQuery, 'pgsql', $group),
        );

        // 5. TableQueryEngine::dispatchExecutedEvent preserves TableConfig parameter (paginationMode)
        config()->set('tabula.observability.events', true);
        Event::fake([TableQueryExecuted::class]);

        $simpleTable = new class extends AbstractTable
        {
            public function configure(TableConfig $config): void
            {
                $config->paginationMode(PaginationMode::Simple);
            }

            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number')->sortable(),
                ];
            }
        };

        $this->app->make(TableQueryEngine::class)->execute(
            $simpleTable,
            $simpleTable->resolveConfig(),
            new TableQueryState,
            Request::create('/orders'),
        );

        Event::assertDispatched(
            TableQueryExecuted::class,
            static fn (TableQueryExecuted $event): bool => $event->paginationMode === PaginationMode::Simple,
        );
    }

    public function test_controllers_drivers_aggregates_view_modes_and_stubs_preserve_bc(): void
    {
        $this->withoutVite();

        $customer = Customer::factory()->create();
        $pendingOne = Order::factory()->forCustomer($customer)->create([
            'status' => OrderStatus::Pending,
            'currency' => 'USD',
            'amount_cents' => 12000,
        ]);
        $pendingTwo = Order::factory()->forCustomer($customer)->create([
            'status' => OrderStatus::Pending,
            'currency' => 'USD',
            'amount_cents' => 18000,
        ]);
        OrderItem::factory()->create(['order_id' => $pendingOne->id, 'quantity' => 2, 'unit_price_cents' => 3000]);
        OrderItem::factory()->create(['order_id' => $pendingOne->id, 'quantity' => 3, 'unit_price_cents' => 2000]);
        Invoice::factory()->create(['order_id' => $pendingOne->id, 'customer_id' => $customer->id]);

        // 1. TableRouteRegistry::dispatchAuthorized handles Response, Responsable, and 409 contract mismatch
        $this->get('/demo/headless', ['X-Tabula-Contract' => '99'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'contract_mismatch');
        $this->getJson('/demo/headless/data', ['X-Tabula-Contract' => '99'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'contract_mismatch');

        $this->get('/demo/headless')->assertOk();
        $this->getJson('/demo/headless/data')
            ->assertOk()
            ->assertJsonPath('contract_version', 1);

        // 2. TableLockController::release signature order, disabled table, validation, and release
        $manager = User::factory()->manager()->create();
        $reviewer = User::factory()->manager()->create();

        /** @var TableRouteRegistry $registry */
        $registry = $this->app->make(TableRouteRegistry::class);
        $ordersTable = $this->app->make(OrdersTable::class);
        $batchTable = $this->app->make(BatchEditingOrdersTable::class);

        $ordersLockUrl = $registry->lockReleaseSignedUrl($ordersTable, $ordersTable->resolveConfig());
        $batchLockUrl = $registry->lockReleaseSignedUrl($batchTable, $batchTable->resolveConfig());
        $this->assertNotNull($ordersLockUrl);
        $this->assertNotNull($batchLockUrl);

        /** @var RowKeyEncoderManager $encoders */
        $encoders = $this->app->make(RowKeyEncoderManager::class);
        $authReq = Request::create($batchLockUrl, 'POST');
        $authReq->setUserResolver(static fn (): User => $manager);
        $otherReq = Request::create($batchLockUrl, 'POST');
        $otherReq->setUserResolver(static fn (): User => $reviewer);

        $encodedBatchKey = $encoders->encoder($batchTable->resolveConfig()->getRowKeyEncoder())->encode(
            $pendingOne->id,
            $encoders->tableScope($batchTable),
            $encoders->routeScope($batchTable),
            $encoders->actorScope($authReq),
        );

        $this->postJson('/demo/batch-editing/lock/release', ['row_key' => $encodedBatchKey])->assertForbidden();
        $this->postJson($batchLockUrl, ['row_key' => $encodedBatchKey])->assertForbidden();

        /** @var RowLockManager $locks */
        $locks = $this->app->make(RowLockManager::class);
        $this->assertSame('acquired', $locks->acquire($batchTable->name(), $pendingOne->id, $authReq, 60, true)['status']);
        $this->assertNotNull($locks->otherHolder($batchTable->name(), $pendingOne->id, $otherReq));

        $this->actingAs($manager);
        $this->postJson($ordersLockUrl)->assertOk()->assertExactJson(['ok' => true, 'released' => false]);
        $this->postJson($batchLockUrl)->assertStatus(422)->assertExactJson(['ok' => false, 'released' => false]);
        $this->postJson($batchLockUrl, ['row_key' => $encodedBatchKey])->assertOk()->assertExactJson(['ok' => true, 'released' => true]);
        $this->assertNull($locks->otherHolder($batchTable->name(), $pendingOne->id, $otherReq));

        // 3. TableSetController selection_summary via HTTP
        $bulkTable = $this->app->make(BulkWorkflowsShowcaseTable::class);
        $bulkEncoder = $encoders->encoder($bulkTable->resolveConfig()->getRowKeyEncoder());
        $bulkKeys = [
            $bulkEncoder->encode($pendingOne->id, $encoders->tableScope($bulkTable), $encoders->routeScope($bulkTable), $encoders->actorScope($authReq)),
            $bulkEncoder->encode($pendingTwo->id, $encoders->tableScope($bulkTable), $encoders->routeScope($bulkTable), $encoders->actorScope($authReq)),
        ];

        $this->table(BulkWorkflowsShowcaseTable::class)
            ->set([
                'operation' => 'selection_summary',
                'keys' => $bulkKeys,
            ])
            ->assertOk()
            ->baseResponse()
            ->assertJsonPath('count', 2)
            ->assertJsonPath('summaries.amount_cents.0.key', 'sum')
            ->assertJsonPath('summaries.amount_cents.0.value', 30000);

        // 4. Route::table macro, ClientPreferenceStore inheritance, and AbstractDriverManager subclasses
        $this->assertTrue(Route::hasMacro('table'));
        $this->assertFalse(class_exists('Tabula\\Routing\\RouteMacroRegistrar'));

        $clientPrefs = new ClientPreferenceStore('demo_prefix');
        $this->assertInstanceOf(NullPreferenceStore::class, $clientPrefs);
        $this->assertFalse($clientPrefs->isServerBacked());
        $this->assertSame('demo_prefix', $clientPrefs->storagePrefix());

        $this->assertInstanceOf(AbstractDriverManager::class, $this->app->make(PreferenceManager::class));
        $this->assertInstanceOf(AbstractDriverManager::class, $this->app->make(StateManager::class));
        $this->assertInstanceOf(AbstractDriverManager::class, $this->app->make(ExportManager::class));
        $this->assertInstanceOf(AbstractDriverManager::class, $encoders);

        Tabula::extendStateDriver('broken_spec05', static fn (): string => 'not-a-state-store');
        try {
            $this->app->make(StateManager::class)->driver('broken_spec05');
            $this->fail('Expected InvalidArgumentException for invalid custom state driver.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('StateStore', $e->getMessage());
        }

        // 5. HasRelationAggregate across CountColumn, ExistsColumn, SumColumn
        $countCol = CountColumn::make('items_cnt')->relation('items');
        $existsCol = ExistsColumn::make('has_invoices')->relation('invoices');
        $sumCol = SumColumn::make('items_qty_sum')->relation('items', 'quantity')->money('USD', false);

        $this->assertTrue($countCol->isRelationAggregate());
        $this->assertTrue($existsCol->isRelationAggregate());
        $this->assertTrue($sumCol->isRelationAggregate());
        $this->assertTrue($countCol->isSubqueryAlias());
        $this->assertSame('quantity', $sumCol->getSumColumn());
        $this->assertInstanceOf(MoneyCell::class, $sumCol->getComponent());

        $aggQuery = Order::query()->whereKey($pendingOne->id);
        $countCol->applyAggregate($aggQuery);
        $existsCol->applyAggregate($aggQuery);
        $sumCol->applyAggregate($aggQuery);
        $hydrated = $aggQuery->firstOrFail();

        $this->assertSame(2, (int) $hydrated->getAttribute('items_cnt'));
        $this->assertTrue((bool) $hydrated->getAttribute('has_invoices'));
        $this->assertSame(5, (int) $hydrated->getAttribute('items_qty_sum'));

        // 6. TableViewMode BC across built-in and custom view modes
        $viewReq = Request::create('/demo/orders');
        $modes = [
            CompactLedgerView::make()->highlightBreached()->showMargin(),
            CustomViewMode::make('custom_board', 'Board')->props(['dense' => true]),
            CalendarView::make()->dateColumn('ordered_at'),
            KanbanView::make()->groupBy('status', OrderStatus::class),
            GridView::make()->itemsPerRow(4),
        ];

        foreach ($modes as $mode) {
            $this->assertInstanceOf(TableViewMode::class, $mode);
            $schema = $mode->toSchema($viewReq, false);
            $this->assertSame($mode->key(), $schema['key']);
        }
        $this->assertSame(['dense' => true], $modes[1]->toSchema($viewReq, false)['props']);

        // 7. ResolvesTableStubs across Make* commands resolves all package stubs
        $stubExpectations = [
            [MakeTableCommand::class, ['table.stub']],
            [MakeTableComponentCommand::class, ['cell-component.php.stub', 'cell-component.vue.stub']],
            [MakeTableViewCommand::class, ['table-view.php.stub', 'table-view.vue.stub']],
        ];

        foreach ($stubExpectations as [$commandClass, $stubs]) {
            $this->assertContains(ResolvesTableStubs::class, class_uses_recursive($commandClass));
            $command = $this->app->make($commandClass);
            $command->setLaravel($this->app);

            $resolver = Closure::bind(
                function (string $stub): string {
                    return $this->resolveStubPath($stub);
                },
                $command,
                $commandClass,
            );

            foreach ($stubs as $stub) {
                $path = $resolver($stub);
                $this->assertTrue(File::exists($path), "Expected stub [{$stub}] to exist at [{$path}].");
            }
        }
    }
}

final class Spec05FilterOptionsProbeTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return true;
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
            SelectFilter::make('statuses_fluent')->column('status')->optionsFromQuery()->multiple(),
            MultiSelectFilter::make('statuses_legacy')->column('status')->optionsFromQuery(),
        ];
    }
}

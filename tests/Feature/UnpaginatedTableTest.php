<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use ArrayIterator;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tabula\AbstractTable;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Contracts\DataSource;
use Tabula\DataSources\CollectionDataSource;
use Tabula\DataSources\QueryBuilderDataSource;
use Tabula\DataSources\ScoutDataSource;
use Tabula\Enums\ExecutionMode;
use Tabula\Enums\PaginationMode;
use Tabula\Exports\ExportConfig;
use Tabula\Filters\SelectFilter;
use Tabula\Jobs\GenerateTableExportJob;
use Tabula\Query\TablePrefill;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryState;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;
use Tabula\Views\Modes\GridView;
use Tabula\Views\Modes\TableView;

final class UnpaginatedTableTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        Storage::fake('local');
        config()->set('tabula.routing.export_throttle', null);
    }

    public function test_eloquent_unpaginated_table_returns_all_rows_without_limit_offset_or_count_queries(): void
    {
        for ($i = 1; $i <= 15; $i++) {
            Order::create([
                'order_number' => sprintf('ORD-%03d', $i),
                'status' => $i % 2 === 0 ? 'paid' : 'pending',
                'amount_cents' => $i * 1000,
                'notes' => $i === 12 ? 'Priority Alpha' : 'Standard',
            ]);
        }

        Route::table('/unpaginated-eloquent', UnpaginatedEloquentOrdersTable::class)
            ->name('unpaginated.eloquent')
            ->withPage('Orders/Index');

        // 1. JSON data endpoint returns all 15 rows (> default_per_page 5) with zero LIMIT/OFFSET/COUNT(*) queries
        DB::enableQueryLog();
        DB::flushQueryLog();

        $jsonResponse = $this->getJson('/unpaginated-eloquent/data');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $jsonResponse->assertOk()
            ->assertJsonPath('schema.pagination_mode', 'none')
            ->assertJsonPath('schema.default_per_page', 5)
            ->assertJsonCount(15, 'data')
            ->assertJsonPath('state.page', 1)
            ->assertJsonPath('state.cursor', null)
            ->assertJsonPath('state.per_page', 5)
            ->assertJsonPath('meta.mode', 'none')
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.per_page', 15)
            ->assertJsonPath('meta.total', 15)
            ->assertJsonPath('meta.total_is_estimate', false)
            ->assertJsonPath('meta.total_capped', false)
            ->assertJsonPath('meta.last_page', 1)
            ->assertJsonPath('meta.from', 1)
            ->assertJsonPath('meta.to', 15)
            ->assertJsonPath('meta.next_cursor', null)
            ->assertJsonPath('meta.prev_cursor', null)
            ->assertJsonPath('meta.has_more', false)
            ->assertJsonPath('meta.has_previous', false);

        $meta = (array) $jsonResponse->json('meta');
        $this->assertArrayNotHasKey('grid_pagination', $meta);

        foreach ($queries as $entry) {
            $sql = strtoupper((string) ($entry['query'] ?? ''));
            $this->assertStringNotContainsString('LIMIT', $sql);
            $this->assertStringNotContainsString('OFFSET', $sql);
            $this->assertStringNotContainsString('COUNT(', $sql);
        }

        // 2. Inertia page visit returns all rows and canonical meta without grid_pagination
        $pageResponse = $this->get('/unpaginated-eloquent?mode=grid', ['X-Inertia' => 'true']);
        $pageResponse->assertOk()
            ->assertJsonPath('component', 'Orders/Index')
            ->assertJsonPath('props.unpaginated_eloquent_ordersTable.schema.pagination_mode', 'none')
            ->assertJsonCount(15, 'props.unpaginated_eloquent_ordersTable.data')
            ->assertJsonPath('props.unpaginated_eloquent_ordersTable.meta.mode', 'none')
            ->assertJsonPath('props.unpaginated_eloquent_ordersTable.meta.total', 15);
        $this->assertArrayNotHasKey('grid_pagination', (array) $pageResponse->json('props.unpaginated_eloquent_ordersTable.meta'));

        // 3. Sorting, filtering, and search still work properly in unpaginated mode
        $filtered = $this->getJson('/unpaginated-eloquent/data?filters[status]=paid&sort=amount_cents&direction=desc')
            ->assertOk()
            ->assertJsonCount(7, 'data')
            ->assertJsonPath('meta.total', 7)
            ->assertJsonPath('meta.per_page', 7)
            ->assertJsonPath('meta.from', 1)
            ->assertJsonPath('meta.to', 7)
            ->assertJsonPath('data.0.cells.order_number', 'ORD-014');

        $this->assertSame('ORD-002', $filtered->json('data.6.cells.order_number'));

        $this->getJson('/unpaginated-eloquent/data?search=Priority+Alpha')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.cells.order_number', 'ORD-012');
    }

    public function test_unpaginated_table_empty_result_meta_and_optional_harmless_query_params(): void
    {
        Route::table('/unpaginated-empty', UnpaginatedEmptyOptionsOrdersTable::class)
            ->name('unpaginated.empty')
            ->withPage('Orders/Index');

        // 0-row canonical meta edge case
        $this->getJson('/unpaginated-empty/data')
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('schema.pagination_mode', 'none')
            ->assertJsonPath('schema.per_page_options', [])
            ->assertJsonPath('meta.mode', 'none')
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.per_page', 0)
            ->assertJsonPath('meta.total', 0)
            ->assertJsonPath('meta.total_is_estimate', false)
            ->assertJsonPath('meta.total_capped', false)
            ->assertJsonPath('meta.last_page', 1)
            ->assertJsonPath('meta.from', null)
            ->assertJsonPath('meta.to', null)
            ->assertJsonPath('meta.next_cursor', null)
            ->assertJsonPath('meta.prev_cursor', null)
            ->assertJsonPath('meta.has_more', false)
            ->assertJsonPath('meta.has_previous', false);

        Order::create(['order_number' => 'ORD-ONE', 'status' => 'pending', 'amount_cents' => 500]);

        // Optional / harmless page, per_page, and valid cursor params even with empty perPageOptions([]) and maxPage(2)
        $validCursor = (new Cursor(['id' => 1]))->encode();
        $this->getJson('/unpaginated-empty/data?page=99&per_page=250&cursor='.urlencode($validCursor))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('state.page', 1)
            ->assertJsonPath('state.cursor', null)
            ->assertJsonPath('state.per_page', 10)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.per_page', 1);

        $this->get('/unpaginated-empty?page=99&per_page=250', ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonPath('props.unpaginated_empty_options_ordersTable.state.page', 1)
            ->assertJsonPath('props.unpaginated_empty_options_ordersTable.state.per_page', 10)
            ->assertJsonCount(1, 'props.unpaginated_empty_options_ordersTable.data');

        // Invalid page=0 or per_page=0 still fails validation
        $this->getJson('/unpaginated-empty/data?page=0')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['page']);

        $this->getJson('/unpaginated-empty/data?per_page=0')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['per_page']);

        // save_preferences with empty perPageOptions and arbitrary positive per_page succeeds
        $this->postJson('/unpaginated-empty/set', [
            'operation' => 'save_preferences',
            'columns' => [
                'visible' => ['order_number', 'status'],
                'order' => ['order_number', 'status'],
            ],
            'per_page' => 99,
        ])->assertOk()->assertJsonPath('ok', true);
    }

    public function test_unpaginated_query_builder_and_collection_datasources_return_all_rows_with_sorting_and_filtering(): void
    {
        for ($i = 1; $i <= 12; $i++) {
            DB::table('orders')->insert([
                'order_number' => sprintf('QB-%03d', $i),
                'status' => $i <= 8 ? 'paid' : 'pending',
                'amount_cents' => $i * 100,
                'notes' => $i === 5 ? 'Target Row' : 'Regular',
                'currency' => 'USD',
            ]);
        }

        Route::table('/unpaginated-qb', UnpaginatedQueryBuilderOrdersTable::class)->name('unpaginated.qb');
        Route::table('/unpaginated-col', UnpaginatedCollectionOrdersTable::class)->name('unpaginated.col');

        DB::enableQueryLog();
        DB::flushQueryLog();

        $qbRes = $this->getJson('/unpaginated-qb');
        $qbQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $qbRes->assertOk()
            ->assertJsonPath('schema.pagination_mode', 'none')
            ->assertJsonCount(12, 'data')
            ->assertJsonPath('meta.mode', 'none')
            ->assertJsonPath('meta.total', 12)
            ->assertJsonPath('meta.per_page', 12)
            ->assertJsonPath('meta.has_more', false);

        foreach ($qbQueries as $entry) {
            $sql = strtoupper((string) ($entry['query'] ?? ''));
            $this->assertStringNotContainsString('LIMIT', $sql);
            $this->assertStringNotContainsString('OFFSET', $sql);
            $this->assertStringNotContainsString('COUNT(', $sql);
        }

        $this->getJson('/unpaginated-qb?filters[status]=paid&sort=amount_cents&direction=desc')
            ->assertOk()
            ->assertJsonCount(8, 'data')
            ->assertJsonPath('meta.total', 8)
            ->assertJsonPath('data.0.cells.order_number', 'QB-008');

        $this->getJson('/unpaginated-col')
            ->assertOk()
            ->assertJsonPath('schema.pagination_mode', 'none')
            ->assertJsonCount(12, 'data')
            ->assertJsonPath('meta.mode', 'none')
            ->assertJsonPath('meta.total', 12)
            ->assertJsonPath('meta.per_page', 12)
            ->assertJsonPath('meta.from', 1)
            ->assertJsonPath('meta.to', 12)
            ->assertJsonPath('meta.has_more', false);

        $this->getJson('/unpaginated-col?filters[status]=pending&sort=amount_cents&direction=desc')
            ->assertOk()
            ->assertJsonCount(4, 'data')
            ->assertJsonPath('meta.total', 4)
            ->assertJsonPath('data.0.cells.order_number', 'COL-012');

        // Empty 0-row QueryBuilderDataSource & CollectionDataSource edge cases
        $this->getJson('/unpaginated-qb?filters[status]=refunded')
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.mode', 'none')
            ->assertJsonPath('meta.total', 0)
            ->assertJsonPath('meta.per_page', 0)
            ->assertJsonPath('meta.from', null)
            ->assertJsonPath('meta.to', null)
            ->assertJsonPath('meta.has_more', false);

        $this->getJson('/unpaginated-col?filters[status]=refunded')
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.mode', 'none')
            ->assertJsonPath('meta.total', 0)
            ->assertJsonPath('meta.per_page', 0)
            ->assertJsonPath('meta.from', null)
            ->assertJsonPath('meta.to', null)
            ->assertJsonPath('meta.has_more', false);
    }

    public function test_unpaginated_scout_datasource_hydrates_or_fetches_all_rows_without_slicing(): void
    {
        $orders = [];

        for ($i = 1; $i <= 5; $i++) {
            $orders[] = Order::create([
                'order_number' => sprintf('SCT-%03d', $i),
                'status' => 'paid',
                'amount_cents' => $i * 500,
            ]);
        }

        $relevanceIds = [$orders[4]->id, $orders[2]->id, $orders[0]->id, $orders[3]->id, $orders[1]->id];

        $table = new class extends AbstractTable
        {
            public function configure(TableConfig $config): void
            {
                $config->withoutPagination()->defaultPerPage(2);
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number', 'Order #'),
                    MoneyColumn::make('amount_cents', 'Amount'),
                ];
            }
        };

        $config = $table->resolveConfig();
        $state = new TableQueryState(page: 1, perPage: 2, search: 'sct');
        $ctx = new TableQueryContext(
            table: $table,
            config: $config,
            state: $state,
            request: Request::create('/scout'),
            visibleColumns: [],
            visibleFilters: [],
            endpoint: 'get',
        );

        // 1. Bounded Eloquent hydration returns all 5 rows in relevance order (ignoring perPage=2)
        $hydratedDs = ScoutDataSource::make(static fn () => new class($relevanceIds)
        {
            /** @param list<int> $ids */
            public function __construct(private readonly array $ids) {}

            public function take(int $limit): self
            {
                return $this;
            }

            /** @return list<int> */
            public function keys(): array
            {
                return $this->ids;
            }
        })->hydrateEloquentUpTo(10, static fn () => Order::query());

        $hydratedResult = $hydratedDs->execute($ctx);
        $this->assertSame(PaginationMode::None, $hydratedResult->mode);
        $this->assertSame(5, $hydratedResult->total);
        $this->assertSame(5, $hydratedResult->perPage);
        $this->assertSame(1, $hydratedResult->currentPage);
        $this->assertSame(1, $hydratedResult->lastPage);
        $this->assertSame(1, $hydratedResult->from);
        $this->assertSame(5, $hydratedResult->to);
        $this->assertFalse($hydratedResult->hasMore);
        $this->assertFalse($hydratedResult->hasPrevious);
        $this->assertSame($relevanceIds, $hydratedResult->rows->pluck('id')->all());

        // 2. Direct Scout get() fallback when exceeding hydrateUpTo (proving take() probe does not cap get())
        $getFallbackDs = ScoutDataSource::make(static fn () => new class($orders)
        {
            private ?int $taken = null;

            /** @param list<Order> $models */
            public function __construct(private readonly array $models) {}

            public function take(int $limit): self
            {
                $this->taken = $limit;

                return $this;
            }

            /** @return list<int> */
            public function keys(): array
            {
                return array_map(static fn (Order $o): int => $o->id, $this->models);
            }

            /** @return Collection<int, Order> */
            public function get(): Collection
            {
                $items = $this->taken !== null ? array_slice($this->models, 0, $this->taken) : $this->models;

                return new Collection($items);
            }
        })->hydrateEloquentUpTo(2, static fn () => Order::query());

        $getFallbackResult = $getFallbackDs->execute($ctx);
        $this->assertSame(PaginationMode::None, $getFallbackResult->mode);
        $this->assertSame(5, $getFallbackResult->total);
        $this->assertSame(5, $getFallbackResult->perPage);
        $this->assertCount(5, $getFallbackResult->rows);

        // 3. Fallback when get() is not defined on mock builder
        $paginateFallbackDs = ScoutDataSource::make(static fn () => new class($orders)
        {
            public ?int $capturedPerPage = null;

            /** @param list<Order> $models */
            public function __construct(private readonly array $models) {}

            public function paginate(int $perPage, string $pageName = 'page', int $page = 1): object
            {
                $this->capturedPerPage = $perPage;

                return new LengthAwarePaginator($this->models, count($this->models), $perPage, $page);
            }
        })->hydrateEloquentUpTo(3, static fn () => Order::query());

        $paginateFallbackResult = $paginateFallbackDs->execute($ctx);
        $this->assertSame(PaginationMode::None, $paginateFallbackResult->mode);
        $this->assertSame(5, $paginateFallbackResult->total);
        $this->assertSame(5, $paginateFallbackResult->perPage);
        $this->assertCount(5, $paginateFallbackResult->rows);
    }

    public function test_unpaginated_table_prefill_with_rows_returns_all_rows_unsliced(): void
    {
        $orders = [];

        for ($i = 1; $i <= 6; $i++) {
            $orders[] = Order::create([
                'order_number' => sprintf('PRE-%03d', $i),
                'status' => 'pending',
                'amount_cents' => $i * 100,
            ]);
        }

        Route::table('/unpaginated-prefill', UnpaginatedPrefillOrdersTable::class)
            ->name('unpaginated.prefill')
            ->withPage('Orders/Index')
            ->prefill(static fn () => TablePrefill::make()->withRows(new Collection($orders)));

        DB::enableQueryLog();
        DB::flushQueryLog();

        $response = $this->get('/unpaginated-prefill', ['X-Inertia' => 'true']);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame([], $queries);

        $response->assertOk()
            ->assertJsonPath('props.unpaginated_prefill_ordersTable.schema.pagination_mode', 'none')
            ->assertJsonCount(6, 'props.unpaginated_prefill_ordersTable.data')
            ->assertJsonPath('props.unpaginated_prefill_ordersTable.meta.mode', 'none')
            ->assertJsonPath('props.unpaginated_prefill_ordersTable.meta.total', 6)
            ->assertJsonPath('props.unpaginated_prefill_ordersTable.meta.per_page', 6)
            ->assertJsonPath('props.unpaginated_prefill_ordersTable.meta.current_page', 1)
            ->assertJsonPath('props.unpaginated_prefill_ordersTable.meta.last_page', 1)
            ->assertJsonPath('props.unpaginated_prefill_ordersTable.meta.from', 1)
            ->assertJsonPath('props.unpaginated_prefill_ordersTable.meta.to', 6)
            ->assertJsonPath('props.unpaginated_prefill_ordersTable.meta.has_more', false)
            ->assertJsonPath('props.unpaginated_prefill_ordersTable.meta.has_previous', false);

        // Array and iterable prefill sources also remain un-sliced in PaginationMode::None
        Route::table('/unpaginated-prefill-array', UnpaginatedPrefillOrdersTable::class)
            ->name('unpaginated.prefill.array')
            ->withPage('Orders/Index')
            ->prefill(static fn () => TablePrefill::make()->withRows(new ArrayIterator($orders), total: 6));

        $this->get('/unpaginated-prefill-array', ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonCount(6, 'props.unpaginated_prefill_ordersTable.data')
            ->assertJsonPath('props.unpaginated_prefill_ordersTable.meta.mode', 'none')
            ->assertJsonPath('props.unpaginated_prefill_ordersTable.meta.total', 6);
    }

    public function test_unpaginated_page_scoped_exports_and_doctor_command(): void
    {
        for ($i = 1; $i <= 12; $i++) {
            Order::create([
                'order_number' => sprintf('EXP-%03d', $i),
                'status' => 'paid',
                'amount_cents' => $i * 100,
            ]);
        }

        Route::table('/unpaginated-export', UnpaginatedEloquentOrdersTable::class)->name('unpaginated.export');

        // Sync page-scoped export returns all 12 rows rather than slicing to defaultPerPage (5)
        $syncRes = $this->postJson('/unpaginated-export/export', [
            'format' => 'csv',
            'scope' => 'page',
            'columns' => ['order_number'],
            'query' => [
                'page' => 99,
                'per_page' => 3,
                'sort' => [['column' => 'amount_cents', 'direction' => 'desc']],
            ],
        ])->assertOk();

        $csv = $syncRes->streamedContent();
        $this->assertStringContainsString('EXP-012', $csv);
        $this->assertStringContainsString('EXP-001', $csv);

        // Queued page-scoped export job also exports all 12 rows without ->forPage() slicing
        Route::table('/unpaginated-queued-export', UnpaginatedQueuedExportOrdersTable::class)->name('unpaginated.queued.export');
        Queue::fake();
        $user = new GenericUser(['id' => 1]);

        $queuedRes = $this->actingAs($user)->postJson('/unpaginated-queued-export/export', [
            'format' => 'csv',
            'scope' => 'page',
            'columns' => ['order_number'],
        ])->assertStatus(202);

        $dispatchedJob = null;
        Queue::assertPushed(GenerateTableExportJob::class, static function (GenerateTableExportJob $job) use (&$dispatchedJob): bool {
            $dispatchedJob = $job;

            return true;
        });

        $this->assertInstanceOf(GenerateTableExportJob::class, $dispatchedJob);
        $this->app->call([$dispatchedJob, 'handle']);

        $exportId = (string) $queuedRes->json('export_id');
        $status = $this->actingAs($user)->getJson('/unpaginated-queued-export/export/'.$exportId)->assertOk();
        $this->assertSame('completed', $status->json('status'));
        $this->assertSame(12, $status->json('processed_rows'));
        $this->assertSame(12, $status->json('total_rows'));

        $downloadRes = $this->actingAs($user)->get((string) $status->json('download_url'))->assertOk();
        $queuedCsv = $downloadRes->streamedContent();
        $this->assertStringContainsString('EXP-001', $queuedCsv);
        $this->assertStringContainsString('EXP-012', $queuedCsv);

        // Doctor command passes cleanly on unpaginated table with empty perPageOptions([])
        Route::table('/unpaginated-doctor', UnpaginatedEmptyOptionsOrdersTable::class)->name('unpaginated.doctor');

        $this->artisan('tabula:doctor', ['--strict' => true])
            ->assertExitCode(0);

        config()->set('tabula.defaults.pagination_mode', 'none');
        $configured = TableConfig::make();
        $this->assertSame(PaginationMode::None, $configured->getPaginationMode());
    }
}

class UnpaginatedEloquentOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->withoutPagination()
            ->defaultPerPage(5)
            ->perPageOptions([5, 10])
            ->allowGuestMutations();
    }

    public function viewModes(): array
    {
        return [
            TableView::make('table', 'Table'),
            GridView::make('grid', 'Grid')->itemsPerRow(3)->rowsPerPageOptions([2, 4]),
        ];
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::auto();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #')->sortable()->searchable()->unindexedOk(),
            TextColumn::make('status', 'Status')->sortable()->unindexedOk(),
            MoneyColumn::make('amount_cents', 'Amount')->sortable()->unindexedOk(),
            TextColumn::make('notes', 'Notes')->searchable(),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status', 'Status')->options(['paid' => 'Paid', 'pending' => 'Pending']),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv'])
            ->mode(ExecutionMode::Sync)
            ->allowScopeSelection(true);
    }
}

final class UnpaginatedQueuedExportOrdersTable extends UnpaginatedEloquentOrdersTable
{
    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv'])
            ->mode(ExecutionMode::Queued)
            ->allowScopeSelection(true);
    }
}

final class UnpaginatedEmptyOptionsOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->withoutPagination()
            ->perPageOptions([])
            ->defaultPerPage(10)
            ->maxPage(2)
            ->allowGuestMutations();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #')->sortable()->unindexedOk(),
            TextColumn::make('status', 'Status')->sortable()->unindexedOk(),
        ];
    }
}

final class UnpaginatedQueryBuilderOrdersTable extends AbstractTable
{
    public function dataSource(): ?DataSource
    {
        return QueryBuilderDataSource::make(static fn () => DB::table('orders'));
    }

    public function configure(TableConfig $config): void
    {
        $config->withoutPagination()->defaultPerPage(3);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #')->sortable(),
            TextColumn::make('status', 'Status')->sortable(),
            MoneyColumn::make('amount_cents', 'Amount')->sortable(),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status', 'Status')->options([
                'paid' => 'Paid',
                'pending' => 'Pending',
                'refunded' => 'Refunded',
            ]),
        ];
    }
}

final class UnpaginatedCollectionOrdersTable extends AbstractTable
{
    public function dataSource(): ?DataSource
    {
        return CollectionDataSource::make(static function (): array {
            $rows = [];

            for ($i = 1; $i <= 12; $i++) {
                $rows[] = [
                    'id' => $i,
                    'order_number' => sprintf('COL-%03d', $i),
                    'status' => $i <= 8 ? 'paid' : 'pending',
                    'amount_cents' => $i * 100,
                ];
            }

            return $rows;
        });
    }

    public function configure(TableConfig $config): void
    {
        $config->withoutPagination()->defaultPerPage(3);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #')->sortable(),
            TextColumn::make('status', 'Status')->sortable(),
            MoneyColumn::make('amount_cents', 'Amount')->sortable(),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status', 'Status')->options([
                'paid' => 'Paid',
                'pending' => 'Pending',
                'refunded' => 'Refunded',
            ]),
        ];
    }
}

final class UnpaginatedPrefillOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->withoutPagination()->defaultPerPage(2);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('status', 'Status'),
        ];
    }
}

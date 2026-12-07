<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Actions\RowAction;
use Tabula\Charts\ChartSeries;
use Tabula\Columns\CountColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Contracts\DataSource;
use Tabula\Contracts\DataSourceResult;
use Tabula\DataSources\CollectionDataSource;
use Tabula\DataSources\QueryBuilderDataSource;
use Tabula\DataSources\ScoutDataSource;
use Tabula\Enums\CountStrategy;
use Tabula\Enums\PaginationMode;
use Tabula\Filters\SelectFilter;
use Tabula\Grouping\RowGroup;
use Tabula\Query\TablePrefill;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryState;
use Tabula\Search\SearchConfig;
use Tabula\Summaries\Sum;
use Tabula\TableConfig;
use Tabula\Tabs\TableTab;
use Tabula\Tests\Fixtures\Models\Customer;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\OrderItem;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;
use Tabula\Views\PresetView;

final class VirtualizedTableTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_schema_serialization_and_initial_payload_return_only_first_chunk_with_exact_total(): void
    {
        $this->seedOrders(135);

        Route::table('/virtual-orders', VirtualizedOrdersTable::class)
            ->name('virtual.orders')
            ->withPage('Orders/Index');

        Route::table('/virtual-explicit-height', VirtualizedExplicitHeightTable::class)
            ->name('virtual.explicit');

        Route::table('/non-virtual-none', NonVirtualizedUnpaginatedTable::class)
            ->name('non.virtual.none');

        $jsonRes = $this->getJson('/virtual-orders/data')->assertOk();

        $jsonRes
            ->assertJsonPath('schema.pagination_mode', 'none')
            ->assertJsonPath('schema.max_height', '600px')
            ->assertJsonPath('schema.virtualization.enabled', true)
            ->assertJsonPath('schema.virtualization.chunk_size', 50)
            ->assertJsonPath('schema.virtualization.row_height', 44)
            ->assertJsonCount(50, 'data')
            ->assertJsonPath('data.0.cells.order_number', 'ORD-0001')
            ->assertJsonPath('data.49.cells.order_number', 'ORD-0050')
            ->assertJsonPath('meta.mode', 'none')
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.per_page', 50)
            ->assertJsonPath('meta.total', 135)
            ->assertJsonPath('meta.total_is_estimate', false)
            ->assertJsonPath('meta.total_capped', false)
            ->assertJsonPath('meta.last_page', 1)
            ->assertJsonPath('meta.from', 1)
            ->assertJsonPath('meta.to', 50)
            ->assertJsonPath('meta.next_cursor', null)
            ->assertJsonPath('meta.prev_cursor', null)
            ->assertJsonPath('meta.has_more', true)
            ->assertJsonPath('meta.has_previous', false)
            ->assertJsonPath('meta.virtual.offset', 0)
            ->assertJsonPath('meta.virtual.limit', 50)
            ->assertJsonPath('meta.virtual.total', 135);

        $schemaKeys = array_keys((array) $jsonRes->json('schema'));
        $maxHeightIndex = array_search('max_height', $schemaKeys, true);
        $this->assertIsInt($maxHeightIndex);
        $this->assertSame('virtualization', $schemaKeys[$maxHeightIndex + 1] ?? null);

        $state = (array) $jsonRes->json('state');
        $this->assertArrayNotHasKey('range_offset', $state);
        $this->assertArrayNotHasKey('range_limit', $state);

        // Inertia visit also returns only the first chunk + exact total
        $this->get('/virtual-orders', ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonPath('props.virtualized_ordersTable.schema.max_height', '600px')
            ->assertJsonPath('props.virtualized_ordersTable.schema.virtualization.enabled', true)
            ->assertJsonCount(50, 'props.virtualized_ordersTable.data')
            ->assertJsonPath('props.virtualized_ordersTable.meta.total', 135)
            ->assertJsonPath('props.virtualized_ordersTable.meta.has_more', true)
            ->assertJsonPath('props.virtualized_ordersTable.meta.virtual', ['offset' => 0, 'limit' => 50, 'total' => 135]);

        // Explicit maxHeight is preserved instead of defaulting to 600px
        $this->getJson('/virtual-explicit-height')
            ->assertOk()
            ->assertJsonPath('schema.max_height', '480px')
            ->assertJsonPath('schema.virtualization', [
                'enabled' => true,
                'chunk_size' => 100,
                'row_height' => null,
            ]);

        // Non-virtualized PaginationMode::None omits meta.virtual and keeps existing unpaginated semantics
        $nonVirtualRes = $this->getJson('/non-virtual-none')->assertOk()
            ->assertJsonPath('schema.max_height', null)
            ->assertJsonPath('schema.virtualization', [
                'enabled' => false,
                'chunk_size' => 200,
                'row_height' => null,
            ])
            ->assertJsonCount(135, 'data')
            ->assertJsonPath('meta.has_more', false);

        $this->assertArrayNotHasKey('virtual', (array) $nonVirtualRes->json('meta'));

        // Empty virtualized table edge case
        Order::query()->forceDelete();
        $this->getJson('/virtual-orders/data')
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.total', 0)
            ->assertJsonPath('meta.from', null)
            ->assertJsonPath('meta.to', null)
            ->assertJsonPath('meta.has_more', false)
            ->assertJsonPath('meta.has_previous', false)
            ->assertJsonPath('meta.virtual', ['offset' => 0, 'limit' => 50, 'total' => 0]);
    }

    public function test_range_fetch_returns_exact_slices_across_sort_filter_search_and_tabs(): void
    {
        $this->seedOrders(130);

        Route::table('/virtual-orders', VirtualizedOrdersTable::class)
            ->name('virtual.orders')
            ->withPage('Orders/Index');

        // Default range_limit uses chunk_size (50)
        $chunk1 = $this->getJson('/virtual-orders/data?range_offset=50')->assertOk()
            ->assertJsonCount(50, 'data')
            ->assertJsonPath('data.0.cells.order_number', 'ORD-0051')
            ->assertJsonPath('data.49.cells.order_number', 'ORD-0100')
            ->assertJsonPath('meta.per_page', 50)
            ->assertJsonPath('meta.from', 51)
            ->assertJsonPath('meta.to', 100)
            ->assertJsonPath('meta.has_more', true)
            ->assertJsonPath('meta.has_previous', true)
            ->assertJsonPath('meta.virtual', ['offset' => 50, 'limit' => 50, 'total' => 130]);

        $this->assertArrayNotHasKey('range_offset', (array) $chunk1->json('state'));

        // Tail slice
        $this->getJson('/virtual-orders/data?range_offset=100&range_limit=50')
            ->assertOk()
            ->assertJsonCount(30, 'data')
            ->assertJsonPath('data.0.cells.order_number', 'ORD-0101')
            ->assertJsonPath('data.29.cells.order_number', 'ORD-0130')
            ->assertJsonPath('meta.from', 101)
            ->assertJsonPath('meta.to', 130)
            ->assertJsonPath('meta.has_more', false)
            ->assertJsonPath('meta.has_previous', true);

        // Sort on non-unique status column across chunk boundaries has stable tiebreaker (no duplicates or gaps)
        $s0 = $this->getJson('/virtual-orders/data?sort=status&direction=asc&range_offset=0&range_limit=60')->assertOk();
        $s1 = $this->getJson('/virtual-orders/data?sort=status&direction=asc&range_offset=60&range_limit=70')->assertOk();

        $allSortedNumbers = array_merge(
            array_column((array) $s0->json('data'), 'cells'),
            array_column((array) $s1->json('data'), 'cells'),
        );
        $numbers = array_column($allSortedNumbers, 'order_number');
        $this->assertCount(130, $numbers);
        $this->assertCount(130, array_unique($numbers));

        // Filter + search + tab
        $paidChunk = $this->getJson('/virtual-orders/data?filters[status]=paid&sort=amount_cents&direction=desc&range_offset=20&range_limit=25')
            ->assertOk()
            ->assertJsonCount(25, 'data')
            ->assertJsonPath('meta.total', 65)
            ->assertJsonPath('meta.from', 21)
            ->assertJsonPath('meta.to', 45)
            ->assertJsonPath('meta.has_more', true);
        $this->assertSame('paid', $paidChunk->json('data.0.cells.status'));

        $this->getJson('/virtual-orders/data?tab=pending&range_offset=10&range_limit=15')
            ->assertOk()
            ->assertJsonCount(15, 'data')
            ->assertJsonPath('meta.total', 65)
            ->assertJsonPath('data.0.cells.status', 'pending');

        $this->getJson('/virtual-orders/data?search=ORD-009&range_offset=5&range_limit=10')
            ->assertOk()
            ->assertJsonCount(5, 'data')
            ->assertJsonPath('meta.total', 10)
            ->assertJsonPath('data.0.cells.order_number', 'ORD-0095')
            ->assertJsonPath('meta.has_more', false);
    }

    public function test_deferred_join_preserves_order_and_eager_loads_and_chunks_large_where_in(): void
    {
        $customerA = Customer::create(['name' => 'Alpha Corp', 'email' => 'a@example.com']);
        $customerB = Customer::create(['name' => 'Beta LLC', 'email' => 'b@example.com']);

        for ($i = 1; $i <= 620; $i++) {
            $order = Order::create([
                'customer_id' => $i % 2 === 0 ? $customerA->id : $customerB->id,
                'order_number' => sprintf('DJ-%04d', $i),
                'status' => $i % 3 === 0 ? 'paid' : 'pending',
                // Deliberately invert amount vs ID so PK order != sorted order
                'amount_cents' => (700 - $i) * 100,
            ]);

            if ($i <= 10) {
                OrderItem::create(['order_id' => $order->id, 'sku' => 'SKU-'.$i, 'qty' => $i]);
            }
        }

        Route::table('/virtual-relations', VirtualizedRelationsTable::class)->name('virtual.relations');

        // 1. Non-subquery sort: inner query selects ONLY orders.id, outer fetches WHERE id IN (...) with eager loads + count
        DB::enableQueryLog();
        DB::flushQueryLog();

        $res = $this->getJson('/virtual-relations?sort=amount_cents&direction=asc&range_offset=10&range_limit=5')
            ->assertOk()
            ->assertJsonCount(5, 'data');

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        // amount_cents asc => highest IDs first (620, 619, ...). Offset 10 => IDs 610, 609, 608, 607, 606
        $this->assertSame(
            ['DJ-0610', 'DJ-0609', 'DJ-0608', 'DJ-0607', 'DJ-0606'],
            array_map(static fn (array $r): string => (string) $r['cells']['order_number'], (array) $res->json('data')),
        );
        $this->assertSame('Alpha Corp', $res->json('data.0.cells.customer_name'));
        $this->assertSame('Beta LLC', $res->json('data.1.cells.customer_name'));

        $innerSql = null;
        $outerSql = null;

        foreach ($queries as $entry) {
            $sql = strtolower((string) ($entry['query'] ?? ''));

            if (str_contains($sql, 'limit') && str_contains($sql, 'offset') && str_contains($sql, 'from "orders"')) {
                $innerSql = $sql;
            }

            if (str_contains($sql, 'from "orders"') && str_contains($sql, ' in (')) {
                $outerSql = $sql;
            }
        }

        $this->assertNotNull($innerSql, 'Expected inner deferred-join slice query with LIMIT/OFFSET.');
        $this->assertStringContainsString('select "orders"."id" from "orders"', $innerSql);
        $this->assertStringNotContainsString('items_count', $innerSql);
        $this->assertStringNotContainsString('"orders".*', $innerSql);

        $this->assertNotNull($outerSql, 'Expected outer WHERE id IN (...) hydration query.');
        $this->assertStringNotContainsString('limit', $outerSql);
        $this->assertStringNotContainsString('offset', $outerSql);

        // 2. Subquery alias sort (items_count desc) falls back to keeping listing selects on inner query cleanly
        $countSorted = $this->getJson('/virtual-relations?sort=items_count&direction=desc&range_offset=0&range_limit=5')
            ->assertOk()
            ->assertJsonCount(5, 'data');

        $this->assertSame('DJ-0010', $countSorted->json('data.0.cells.order_number'));
        $this->assertSame(1, $countSorted->json('data.0.cells.items_count'));

        // 2b. Custom Closure sort (sortCallback) keeps listing selects cleanly
        $callbackSorted = $this->getJson('/virtual-relations?sort=custom_rank&direction=desc&range_offset=1&range_limit=3')
            ->assertOk()
            ->assertJsonCount(3, 'data');
        $this->assertSame(['DJ-0619', 'DJ-0618', 'DJ-0617'], array_map(
            static fn (array $r): string => (string) $r['cells']['order_number'],
            (array) $callbackSorted->json('data'),
        ));

        // 2c. Custom string rowKey ('order_number') works through deferred join & re-ordering
        Route::table('/virtual-string-key', VirtualizedStringKeyTable::class)->name('virtual.string.key');
        $stringKeyRes = $this->getJson('/virtual-string-key?sort=amount_cents&direction=asc&range_offset=5&range_limit=4')
            ->assertOk()
            ->assertJsonCount(4, 'data');
        $this->assertSame(
            ['DJ-0615', 'DJ-0614', 'DJ-0613', 'DJ-0612'],
            array_map(static fn (array $r): string => (string) $r['cells']['order_number'], (array) $stringKeyRes->json('data')),
        );

        // 3. Large range_limit > 500 (chunk_size=120, max 600) chunks WHERE IN into batches of 500 and preserves exact order
        $largeRange = $this->getJson('/virtual-relations?sort=amount_cents&direction=asc&range_offset=0&range_limit=600')
            ->assertOk()
            ->assertJsonCount(600, 'data');

        $this->assertSame('DJ-0620', $largeRange->json('data.0.cells.order_number'));
        $this->assertSame('DJ-0021', $largeRange->json('data.599.cells.order_number'));
    }

    public function test_include_minimization_if_none_match_schema_count_cache_and_response_cache(): void
    {
        $this->seedOrders(120);

        Route::table('/virtual-cached', VirtualizedCachedTable::class)->name('virtual.cached');

        $user = new GenericUser(['id' => 1]);
        $initial = $this->actingAs($user)->getJson('/virtual-cached')->assertOk();
        $schemaHash = (string) $initial->json('schema_hash');
        $this->assertIsArray($initial->json('schema'));
        $this->assertNotEmpty($initial->json('summaries'));
        $this->assertNotEmpty($initial->json('dynamic.tab_counts'));

        // Second request at offset 50 with include[]=rows & If-None-Match-Schema skips schema, summaries, counts, groups, charts AND count query
        DB::enableQueryLog();
        DB::flushQueryLog();

        $rangeRes = $this->actingAs($user)->getJson(
            '/virtual-cached?range_offset=50&range_limit=50&include[]=rows',
            ['If-None-Match-Schema' => $schemaHash],
        )->assertOk();

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $rangeRes
            ->assertJsonPath('schema', null)
            ->assertJsonPath('schema_hash', $schemaHash)
            ->assertJsonPath('summaries', [])
            ->assertJsonPath('groups', [])
            ->assertJsonPath('charts', [])
            ->assertJsonPath('dynamic.tab_counts', [])
            ->assertJsonCount(50, 'data')
            ->assertJsonPath('data.0.cells.order_number', 'ORD-0051')
            ->assertJsonPath('meta.total', 120)
            ->assertJsonPath('meta.virtual', ['offset' => 50, 'limit' => 50, 'total' => 120]);

        foreach ($queries as $entry) {
            $sql = strtolower((string) ($entry['query'] ?? ''));
            $this->assertStringNotContainsString('count(', $sql);
            $this->assertStringNotContainsString('sum(', $sql);
            $this->assertStringNotContainsString('group by', $sql);
        }

        // Comma-separated include=rows also omits schema
        $this->getJson('/virtual-cached?range_offset=0&range_limit=50&include=rows')
            ->assertOk()
            ->assertJsonPath('schema', null)
            ->assertJsonCount(50, 'data');

        // Mutation invalidates CountStrategy::Cached count so next range request recomputes total
        $deleteKey = (string) $initial->json('data.0._key');
        $this->actingAs($user)->postJson('/virtual-cached/action', [
            'scope' => 'row',
            'action' => 'delete_order',
            'row_key' => $deleteKey,
            'input' => [],
        ])->assertOk()->assertJsonPath('ok', true);

        $afterDelete = $this->actingAs($user)->getJson('/virtual-cached?range_offset=50&range_limit=50&include[]=rows')
            ->assertOk()
            ->assertJsonPath('meta.total', 119)
            ->assertJsonPath('meta.virtual', ['offset' => 50, 'limit' => 50, 'total' => 119]);
        $this->assertSame('ORD-0052', $afterDelete->json('data.0.cells.order_number'));

        // ResponseCache keys vary by range_offset/range_limit
        Route::table('/virtual-response-cache', VirtualizedResponseCachedTable::class)->name('virtual.resp.cache');
        $p0 = $this->getJson('/virtual-response-cache?range_offset=0&range_limit=50')->assertOk();
        $p50 = $this->getJson('/virtual-response-cache?range_offset=50&range_limit=50')->assertOk();

        $this->assertSame('ORD-0002', $p0->json('data.0.cells.order_number'));
        $this->assertSame('ORD-0052', $p50->json('data.0.cells.order_number'));
    }

    public function test_validation_rejects_invalid_range_params_and_prohibits_non_virtualized_tables(): void
    {
        $this->seedOrders(30);

        Route::table('/virtual-orders', VirtualizedOrdersTable::class)
            ->name('virtual.orders')
            ->withPage('Orders/Index');
        Route::table('/non-virtual-offset', NonVirtualizedOffsetTable::class)->name('non.virtual.offset');
        Route::table('/non-virtual-none', NonVirtualizedUnpaginatedTable::class)->name('non.virtual.none');

        // Non-virtualized tables reject range_offset and range_limit with 422
        foreach (['/non-virtual-offset', '/non-virtual-none'] as $uri) {
            $this->getJson($uri.'?range_offset=0')
                ->assertStatus(422)
                ->assertJsonValidationErrors(['range_offset']);

            $this->getJson($uri.'?range_limit=50')
                ->assertStatus(422)
                ->assertJsonValidationErrors(['range_limit']);
        }

        // Negative, non-integer, and PHP_INT_MAX overflow range_offset fail with 422
        $chunkSize = 50;
        $overflowAtDefaultLimit = PHP_INT_MAX - $chunkSize + 1;
        $overflowAtCustomLimit = PHP_INT_MAX - 100;

        foreach (['-1', 'abc', '12.5', '1e20', (string) PHP_INT_MAX, (string) $overflowAtDefaultLimit] as $badOffset) {
            $this->getJson('/virtual-orders/data?range_offset='.$badOffset)
                ->assertStatus(422)
                ->assertJsonValidationErrors(['range_offset']);
        }

        // Safe boundary with default limit fails when custom larger range_limit pushes offset + limit > PHP_INT_MAX
        $this->getJson('/virtual-orders/data?range_offset='.$overflowAtCustomLimit.'&range_limit=150')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['range_offset']);

        // Invalid range_limit values (< 1, > chunk_size * 5 = 250, non-integer) fail with 422
        foreach (['0', '-5', 'abc', '251'] as $badLimit) {
            $this->getJson('/virtual-orders/data?range_limit='.$badLimit)
                ->assertStatus(422)
                ->assertJsonValidationErrors(['range_limit']);
        }

        // Boundary max range_limit = chunk_size * 5 succeeds
        $this->getJson('/virtual-orders/data?range_offset=0&range_limit=250')
            ->assertOk()
            ->assertJsonCount(30, 'data')
            ->assertJsonPath('meta.per_page', 250);

        // range_offset >= total returns 200 with empty data and accurate meta
        $this->getJson('/virtual-orders/data?range_offset=500&range_limit=50')
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.total', 30)
            ->assertJsonPath('meta.from', null)
            ->assertJsonPath('meta.to', null)
            ->assertJsonPath('meta.has_more', false)
            ->assertJsonPath('meta.has_previous', true)
            ->assertJsonPath('meta.virtual', ['offset' => 500, 'limit' => 50, 'total' => 30]);

        // Web visit invalid range_offset falls back cleanly to chunk 0
        $this->get('/virtual-orders?range_offset=-5', ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonCount(30, 'props.virtualized_ordersTable.data')
            ->assertJsonPath('props.virtualized_ordersTable.meta.virtual.offset', 0);

        // Prefixed urlParamPrefix accepts scoped range_offset/range_limit
        Route::table('/virtual-prefixed', VirtualizedPrefixedTable::class)->name('virtual.prefixed');
        $this->getJson('/virtual-prefixed?orders[range_offset]=10&orders[range_limit]=5')
            ->assertOk()
            ->assertJsonCount(5, 'data')
            ->assertJsonPath('data.0.cells.order_number', 'ORD-0011')
            ->assertJsonPath('meta.virtual', ['offset' => 10, 'limit' => 5, 'total' => 30]);
    }

    public function test_query_builder_collection_scout_and_prefill_support_virtualization_and_mutations(): void
    {
        $this->seedOrders(140);

        Route::table('/virtual-qb', VirtualizedQueryBuilderTable::class)->name('virtual.qb');
        Route::table('/virtual-col', VirtualizedCollectionTable::class)->name('virtual.col');
        Route::table('/virtual-orders', VirtualizedOrdersTable::class)
            ->name('virtual.orders')
            ->withPage('Orders/Index');
        Route::table('/virtual-prefill', VirtualizedPrefillTable::class)
            ->name('virtual.prefill')
            ->withPage('Orders/Index')
            ->prefill(static fn (): TablePrefill => TablePrefill::make()->withRows(
                Order::query()->orderBy('id')->get(),
            ));

        // 1. QueryBuilderDataSource deferred join + filter/sort + cached count
        DB::enableQueryLog();
        DB::flushQueryLog();

        $qbRes = $this->getJson('/virtual-qb?filters[status]=paid&sort=amount_cents&direction=desc&range_offset=20&range_limit=25')
            ->assertOk()
            ->assertJsonCount(25, 'data')
            ->assertJsonPath('meta.total', 70)
            ->assertJsonPath('meta.from', 21)
            ->assertJsonPath('meta.to', 45)
            ->assertJsonPath('meta.has_more', true)
            ->assertJsonPath('meta.has_previous', true)
            ->assertJsonPath('meta.virtual', ['offset' => 20, 'limit' => 25, 'total' => 70]);

        $qbQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame('ORD-0100', $qbRes->json('data.0.cells.order_number'));

        $qbHasInnerSelectId = false;
        $qbHasOuterWhereIn = false;

        foreach ($qbQueries as $entry) {
            $sql = strtolower((string) ($entry['query'] ?? ''));

            if (str_contains($sql, 'select "id" from "orders"') && str_contains($sql, 'limit') && str_contains($sql, 'offset')) {
                $qbHasInnerSelectId = true;
            }

            if (str_contains($sql, 'from "orders"') && str_contains($sql, '"id" in (')) {
                $qbHasOuterWhereIn = true;
            }
        }

        $this->assertTrue($qbHasInnerSelectId);
        $this->assertTrue($qbHasOuterWhereIn);

        // 2. CollectionDataSource slicing + sorting + beyond-total
        $this->getJson('/virtual-col?filters[status]=pending&sort=amount_cents&direction=desc&range_offset=10&range_limit=15')
            ->assertOk()
            ->assertJsonCount(15, 'data')
            ->assertJsonPath('meta.total', 70)
            ->assertJsonPath('meta.from', 11)
            ->assertJsonPath('meta.to', 25)
            ->assertJsonPath('meta.has_more', true)
            ->assertJsonPath('meta.has_previous', true)
            ->assertJsonPath('meta.virtual', ['offset' => 10, 'limit' => 15, 'total' => 70]);

        $this->getJson('/virtual-col?range_offset=500&range_limit=50')
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.total', 140)
            ->assertJsonPath('meta.has_more', false);

        // 3. Prefill with virtualized table
        $this->get('/virtual-prefill', ['X-Inertia' => 'true'])
            ->assertOk()
            ->assertJsonCount(50, 'props.virtualized_prefillTable.data')
            ->assertJsonPath('props.virtualized_prefillTable.meta.total', 140)
            ->assertJsonPath('props.virtualized_prefillTable.meta.virtual', ['offset' => 0, 'limit' => 50, 'total' => 140]);

        // 4. ScoutDataSource (hydrated Eloquent path + paginate fallback path)
        $orders = Order::query()->orderBy('id')->take(10)->get()->all();
        $scoutIds = array_reverse(array_map(static fn (Order $o): int => $o->id, $orders));

        $scoutTable = new VirtualizedOrdersTable;
        $scoutConfig = $scoutTable->resolveConfig()->virtualize(true, 50);

        $hydratedScout = ScoutDataSource::make(static fn () => new class($scoutIds)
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
        })->hydrateEloquentUpTo(100, static fn () => Order::query());

        $scoutCtx = new TableQueryContext(
            table: $scoutTable,
            config: $scoutConfig,
            state: new TableQueryState(search: 'ord', rangeOffset: 3, rangeLimit: 4),
            request: Request::create('/scout'),
            visibleColumns: [],
            visibleFilters: [],
            endpoint: 'get',
        );

        $hydratedResult = $hydratedScout->execute($scoutCtx);
        $this->assertSame(10, $hydratedResult->total);
        $this->assertSame(array_slice($scoutIds, 3, 4), $hydratedResult->rows->pluck('id')->all());
        $this->assertSame(['offset' => 3, 'limit' => 4, 'total' => 10], $hydratedResult->virtual);

        $paginateScout = ScoutDataSource::make(static fn () => new class($orders)
        {
            /** @param list<Order> $models */
            public function __construct(private readonly array $models) {}

            public function paginate(int $perPage, string $pageName = 'page', int $page = 1): LengthAwarePaginator
            {
                $slice = array_slice($this->models, ($page - 1) * $perPage, $perPage);

                return new LengthAwarePaginator($slice, count($this->models), $perPage, $page);
            }
        })->hydrateEloquentUpTo(0);

        $paginateResult = $paginateScout->execute($scoutCtx);
        $this->assertSame(10, $paginateResult->total);
        $this->assertSame(
            array_map(static fn (Order $o): int => $o->id, array_slice($orders, 3, 4)),
            $paginateResult->rows->pluck('id')->all(),
        );
        $this->assertSame(['offset' => 3, 'limit' => 4, 'total' => 10], $paginateResult->virtual);

        // 5. Mutations (inline edit + row action) on a row beyond chunk 0 work by _key
        $deepChunk = $this->getJson('/virtual-orders/data?range_offset=100&range_limit=50')->assertOk();
        $deepRowKey = (string) $deepChunk->json('data.5._key');
        $this->assertNotSame('', $deepRowKey);

        $this->postJson('/virtual-orders/set', [
            'operation' => 'component_interaction',
            'row_key' => $deepRowKey,
            'column' => 'notes',
            'interaction' => 'update',
            'payload' => ['value' => 'Updated Virtual Note'],
        ])->assertOk()->assertJsonPath('ok', true)->assertJsonPath('row.cells.notes', 'Updated Virtual Note');

        $this->postJson('/virtual-orders/action', [
            'scope' => 'row',
            'action' => 'mark_paid',
            'row_key' => $deepRowKey,
            'input' => [],
        ])->assertOk()->assertJsonPath('ok', true);

        $this->assertSame('paid', Order::query()->where('order_number', 'ORD-0106')->value('status'));
    }

    public function test_range_query_at_offset_uses_pk_covering_path_on_seeded_sqlite_table(): void
    {
        $now = now()->toDateTimeString();
        $batch = [];

        DB::transaction(static function () use (&$batch, $now): void {
            for ($i = 1; $i <= 2500; $i++) {
                $batch[] = [
                    'order_number' => sprintf('PERF-%05d', $i),
                    'status' => $i % 2 === 0 ? 'paid' : 'pending',
                    'amount_cents' => $i * 10,
                    'currency' => 'USD',
                    'is_priority' => false,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];

                if (count($batch) === 500) {
                    DB::table('orders')->insert($batch);
                    $batch = [];
                }
            }
        });

        Route::table('/virtual-perf', VirtualizedOrdersTable::class)->name('virtual.perf');

        DB::enableQueryLog();
        DB::flushQueryLog();

        $res = $this->getJson('/virtual-perf?range_offset=2000&range_limit=50&include[]=rows')
            ->assertOk()
            ->assertJsonCount(50, 'data')
            ->assertJsonPath('data.0.cells.order_number', 'PERF-02001')
            ->assertJsonPath('data.49.cells.order_number', 'PERF-02050')
            ->assertJsonPath('meta.total', 2500);

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame('PERF-02001', $res->json('data.0.cells.order_number'));

        $innerPkQueries = array_values(array_filter(
            $queries,
            static fn (array $q): bool => str_contains(strtolower((string) ($q['query'] ?? '')), 'select "orders"."id" from "orders"')
                && str_contains(strtolower((string) ($q['query'] ?? '')), 'limit')
                && str_contains(strtolower((string) ($q['query'] ?? '')), 'offset'),
        ));

        $outerWhereInQueries = array_values(array_filter(
            $queries,
            static fn (array $q): bool => str_contains(strtolower((string) ($q['query'] ?? '')), 'from "orders"')
                && str_contains(strtolower((string) ($q['query'] ?? '')), '"orders"."id" in ('),
        ));

        $this->assertCount(1, $innerPkQueries);
        $this->assertCount(1, $outerWhereInQueries);
    }

    public function test_range_requests_preserve_read_state_precedence_for_default_view_personal_default_and_state_store(): void
    {
        config()->set('tabula.preferences.driver', 'session');
        config()->set('tabula.preferences.allow_saved_views', true);
        config()->set('tabula.state.driver', 'session');

        $this->seedOrders(120);

        Route::table('/virtual-precedence', VirtualizedPrecedenceTable::class)
            ->name('virtual.precedence')
            ->withPage('Orders/Index');

        $user = new GenericUser(['id' => 42]);

        // Tier 5/6: AbstractTable::defaultView() applies consistently to chunk 0 and bare range requests
        $this->actingAs($user)->getJson('/virtual-precedence/data')
            ->assertOk()
            ->assertJsonPath('state.view', 'preset:paid_desc')
            ->assertJsonPath('state.filters.status', 'paid')
            ->assertJsonPath('meta.total', 60)
            ->assertJsonCount(50, 'data')
            ->assertJsonPath('data.0.cells.order_number', 'ORD-0120')
            ->assertJsonPath('data.49.cells.order_number', 'ORD-0022');

        $this->actingAs($user)->getJson('/virtual-precedence/data?range_offset=50&range_limit=50&include[]=rows')
            ->assertOk()
            ->assertJsonPath('state.view', 'preset:paid_desc')
            ->assertJsonPath('state.filters.status', 'paid')
            ->assertJsonPath('meta.total', 60)
            ->assertJsonPath('meta.virtual', ['offset' => 50, 'limit' => 50, 'total' => 60])
            ->assertJsonCount(10, 'data')
            ->assertJsonPath('data.0.cells.order_number', 'ORD-0020')
            ->assertJsonPath('data.9.cells.order_number', 'ORD-0002');

        // Tier 4/5: Personal default saved view applies consistently to chunk 0 and bare range requests
        $this->actingAs($user)->postJson('/virtual-precedence/set', [
            'operation' => 'save_view',
            'name' => 'Pending Asc',
            'is_default' => true,
            'state' => [
                'filters' => ['status' => 'pending'],
                'sort' => [['column' => 'amount_cents', 'direction' => 'asc']],
            ],
        ])->assertStatus(201);

        $this->actingAs($user)->getJson('/virtual-precedence/data')
            ->assertOk()
            ->assertJsonPath('state.filters.status', 'pending')
            ->assertJsonPath('meta.total', 60)
            ->assertJsonCount(50, 'data')
            ->assertJsonPath('data.0.cells.order_number', 'ORD-0001');

        $this->actingAs($user)->getJson('/virtual-precedence/data?range_offset=50&range_limit=50&include[]=rows')
            ->assertOk()
            ->assertJsonPath('state.filters.status', 'pending')
            ->assertJsonPath('meta.total', 60)
            ->assertJsonPath('meta.virtual', ['offset' => 50, 'limit' => 50, 'total' => 60])
            ->assertJsonCount(10, 'data')
            ->assertJsonPath('data.0.cells.order_number', 'ORD-0101')
            ->assertJsonPath('data.9.cells.order_number', 'ORD-0119');

        // Tier 3/4: StateStore persisted state applies consistently to chunk 0 and bare range requests
        $this->actingAs($user)->postJson('/virtual-precedence/set', [
            'operation' => 'persist_state',
            'state' => [
                'search' => 'ORD-00',
                'filters' => ['status' => 'paid'],
                'sort' => [['column' => 'amount_cents', 'direction' => 'asc']],
            ],
        ])->assertOk();

        $this->actingAs($user)->getJson('/virtual-precedence/data')
            ->assertOk()
            ->assertJsonPath('state.search', 'ORD-00')
            ->assertJsonPath('state.filters.status', 'paid')
            ->assertJsonPath('meta.total', 49)
            ->assertJsonCount(49, 'data')
            ->assertJsonPath('data.0.cells.order_number', 'ORD-0002');

        $this->actingAs($user)->getJson('/virtual-precedence/data?range_offset=40&range_limit=20&include[]=rows')
            ->assertOk()
            ->assertJsonPath('state.search', 'ORD-00')
            ->assertJsonPath('state.filters.status', 'paid')
            ->assertJsonPath('meta.total', 49)
            ->assertJsonPath('meta.virtual', ['offset' => 40, 'limit' => 20, 'total' => 49])
            ->assertJsonCount(9, 'data')
            ->assertJsonPath('data.0.cells.order_number', 'ORD-0082')
            ->assertJsonPath('data.8.cells.order_number', 'ORD-0098');

        // Tier 1: Explicit query params alongside range_offset still override persisted/default state
        $this->actingAs($user)->getJson('/virtual-precedence/data?filters[status]=pending&range_offset=50&range_limit=20&include[]=rows')
            ->assertOk()
            ->assertJsonPath('state.filters.status', 'pending')
            ->assertJsonPath('state.search', '')
            ->assertJsonPath('meta.total', 60)
            ->assertJsonCount(10, 'data')
            ->assertJsonPath('data.0.cells.order_number', 'ORD-0101');
    }

    public function test_joined_query_builder_deferred_slice_qualifies_tiebreaker_and_selects_base_table_columns(): void
    {
        $this->seedOrders(60);
        $customerId = DB::table('customers')->insertGetId([
            'name' => 'Ada',
            'email' => 'ada@example.test',
            'country' => 'US',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('orders')->update(['customer_id' => $customerId]);
        // Make customer ids differ from order ids so an unqualified `*`/`id` would be visibly wrong.
        DB::table('customers')->where('id', $customerId)->update(['id' => 9001]);
        DB::table('orders')->update(['customer_id' => 9001]);

        Route::table('/virtual-joined', VirtualizedJoinedQueryBuilderTable::class)->name('virtual.joined');

        $expected = DB::table('orders')
            ->orderBy('status', 'desc')
            ->orderBy('id', 'desc')
            ->offset(5)
            ->limit(10)
            ->pluck('order_number')
            ->all();

        $response = $this->getJson('/virtual-joined?sort=status&direction=desc&range_offset=5&range_limit=10')
            ->assertOk()
            ->assertJsonCount(10, 'data')
            ->assertJsonPath('meta.total', 60);

        $this->assertSame($expected, $response->json('data.*.cells.order_number'));
    }

    public function test_distinct_queries_use_direct_window_reads_instead_of_key_only_deferred_slice(): void
    {
        $this->seedOrders(80);

        Route::table('/virtual-distinct-qb', VirtualizedDistinctQueryBuilderTable::class)->name('virtual.distinct.qb');
        Route::table('/virtual-distinct-eloquent', VirtualizedDistinctEloquentTable::class)->name('virtual.distinct.eloquent');

        $expected = DB::table('orders')
            ->orderBy('status', 'asc')
            ->orderBy('id', 'asc')
            ->offset(30)
            ->limit(20)
            ->pluck('order_number')
            ->all();

        foreach (['/virtual-distinct-qb', '/virtual-distinct-eloquent'] as $url) {
            DB::enableQueryLog();
            DB::flushQueryLog();

            $res = $this->getJson($url.'?sort=status&direction=asc&range_offset=30&range_limit=20')
                ->assertOk()
                ->assertJsonCount(20, 'data')
                ->assertJsonPath('meta.total', 80);

            $queries = DB::getQueryLog();
            DB::disableQueryLog();

            $this->assertSame($expected, $res->json('data.*.cells.order_number'));

            foreach ($queries as $entry) {
                $this->assertStringNotContainsString('"id" in (', strtolower((string) ($entry['query'] ?? '')));
            }
        }
    }

    public function test_scout_virtualized_window_prefers_paginate_over_loading_every_result(): void
    {
        $this->seedOrders(10);
        $orders = Order::query()->orderBy('id')->get()->all();

        $scout = ScoutDataSource::make(static fn () => new class($orders)
        {
            /** @param list<Order> $models */
            public function __construct(private readonly array $models) {}

            public function get(): never
            {
                throw new \RuntimeException('get() must not be called when paginate() exists.');
            }

            public function paginate(int $perPage, string $pageName = 'page', int $page = 1): LengthAwarePaginator
            {
                $slice = array_slice($this->models, ($page - 1) * $perPage, $perPage);

                return new LengthAwarePaginator($slice, count($this->models), $perPage, $page);
            }
        })->hydrateEloquentUpTo(0);

        $table = new VirtualizedOrdersTable;
        $ctx = new TableQueryContext(
            table: $table,
            config: $table->resolveConfig()->virtualize(true, 50),
            state: new TableQueryState(search: 'ord', rangeOffset: 3, rangeLimit: 4),
            request: Request::create('/scout'),
            visibleColumns: [],
            visibleFilters: [],
            endpoint: 'get',
        );

        $result = $scout->execute($ctx);

        $this->assertSame(10, $result->total);
        $this->assertSame(
            array_map(static fn (Order $o): int => $o->id, array_slice($orders, 3, 4)),
            $result->rows->pluck('id')->all(),
        );
    }

    public function test_virtual_range_factory_builds_canonical_window_meta(): void
    {
        $rows = new Collection(['a', 'b', 'c']);
        $result = DataSourceResult::virtualRange($rows, 10, 5, 100);

        $this->assertSame(PaginationMode::None, $result->mode);
        $this->assertSame(11, $result->from);
        $this->assertSame(13, $result->to);
        $this->assertTrue($result->hasMore);
        $this->assertTrue($result->hasPrevious);
        $this->assertSame(['offset' => 10, 'limit' => 5, 'total' => 100], $result->virtual);

        $empty = DataSourceResult::virtualRange(new Collection, 500, 50, 140);
        $this->assertNull($empty->from);
        $this->assertFalse($empty->hasMore);
        $this->assertSame(['offset' => 500, 'limit' => 50, 'total' => 140], $empty->virtual);
    }

    private function seedOrders(int $count): void
    {
        for ($i = 1; $i <= $count; $i++) {
            Order::create([
                'order_number' => sprintf('ORD-%04d', $i),
                'status' => $i % 2 === 0 ? 'paid' : 'pending',
                'amount_cents' => $i * 100,
                'notes' => 'Note '.$i,
            ]);
        }
    }
}

class VirtualizedOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->virtualize(true, 50, 44)->allowGuestMutations();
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
            TextColumn::make('notes', 'Notes')->component(EditableTextCell::make())->searchable(),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status', 'Status')->options([
                'paid' => 'Paid',
                'pending' => 'Pending',
            ]),
        ];
    }

    public function tabs(): array
    {
        return [
            TableTab::make('all', 'All')->default(),
            TableTab::make('pending', 'Pending')->matchesValue('status', 'pending'),
        ];
    }

    public function rowActions(): array
    {
        return [
            RowAction::make('mark_paid', 'Mark Paid')
                ->handle(static function (Order $order): void {
                    $order->update(['status' => 'paid']);
                }),
        ];
    }
}

final class VirtualizedExplicitHeightTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->virtualize(true, 100)->maxHeight(480);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
        ];
    }
}

final class NonVirtualizedUnpaginatedTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->withoutPagination();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
        ];
    }
}

final class NonVirtualizedOffsetTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->paginationMode(PaginationMode::Offset);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
        ];
    }
}

final class VirtualizedRelationsTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->virtualize(true, 120);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #')->sortable()->unindexedOk(),
            TextColumn::make('customer_name', 'Customer')->attribute('customer.name')->with(['customer']),
            MoneyColumn::make('amount_cents', 'Amount')->sortable()->unindexedOk(),
            CountColumn::make('items_count', 'Items')->relation('items')->sortable(),
            TextColumn::make('custom_rank', 'Rank')
                ->value(static fn (Order $o): int => $o->id)
                ->sortable(static function (Builder $query, string $direction): void {
                    $query->selectRaw('"orders".*, "orders"."id" AS custom_rank_alias')
                        ->orderBy('custom_rank_alias', $direction);
                }),
        ];
    }
}

final class VirtualizedCachedTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->virtualize(true, 50)
            ->countStrategy(CountStrategy::Cached)
            ->allowGuestMutations();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #')->sortable()->unindexedOk(),
            TextColumn::make('status', 'Status')->sortable()->unindexedOk(),
            MoneyColumn::make('amount_cents', 'Amount')->summarize([Sum::make('total_amount')]),
        ];
    }

    public function tabs(): array
    {
        return [
            TableTab::make('all', 'All')->default(),
            TableTab::make('paid', 'Paid')->matchesValue('status', 'paid'),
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
            ChartSeries::make('by_status', 'By Status')->groupBy('status'),
        ];
    }

    public function rowActions(): array
    {
        return [
            RowAction::make('delete_order', 'Delete Order')
                ->handle(static function (Order $order): void {
                    $order->delete();
                }),
        ];
    }
}

final class VirtualizedResponseCachedTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->virtualize(true, 50)->cache(60);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
        ];
    }
}

final class VirtualizedQueryBuilderTable extends AbstractTable
{
    public function dataSource(): ?DataSource
    {
        return QueryBuilderDataSource::make(static fn () => DB::table('orders'));
    }

    public function configure(TableConfig $config): void
    {
        $config->virtualize(true, 50)->countStrategy(CountStrategy::Cached);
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
            ]),
        ];
    }
}

final class VirtualizedCollectionTable extends AbstractTable
{
    public function dataSource(): ?DataSource
    {
        return CollectionDataSource::make(static function (): Collection {
            return Order::query()->orderBy('id')->get();
        });
    }

    public function configure(TableConfig $config): void
    {
        $config->virtualize(true, 50);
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
            ]),
        ];
    }
}

final class VirtualizedPrefillTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->virtualize(true, 50);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('status', 'Status'),
        ];
    }
}

final class VirtualizedStringKeyTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->rowKey('order_number')->virtualize(true, 50);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #')->sortable()->unindexedOk(),
            MoneyColumn::make('amount_cents', 'Amount')->sortable()->unindexedOk(),
        ];
    }
}

final class VirtualizedPrefixedTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->urlParamPrefix('orders')->virtualize(true, 50);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #')->sortable()->unindexedOk(),
        ];
    }
}

final class VirtualizedPrecedenceTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function configure(TableConfig $config): void
    {
        $config->virtualize(true, 50)->allowSavedViews(true, true);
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
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status', 'Status')->options([
                'paid' => 'Paid',
                'pending' => 'Pending',
            ]),
        ];
    }

    public function presetViews(): array
    {
        return [
            PresetView::make('paid_desc', 'Paid Desc')
                ->filters(['status' => 'paid'])
                ->sort([['column' => 'amount_cents', 'direction' => 'desc']]),
        ];
    }

    public function defaultView(Request $request): ?string
    {
        return 'preset:paid_desc';
    }
}

final class VirtualizedJoinedQueryBuilderTable extends AbstractTable
{
    public function dataSource(): ?DataSource
    {
        return QueryBuilderDataSource::make(
            static fn () => DB::table('orders')->join('customers', 'customers.id', '=', 'orders.customer_id'),
        );
    }

    public function configure(TableConfig $config): void
    {
        $config->virtualize(true, 50);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #')->sortable(),
            TextColumn::make('status', 'Status')->sortable(),
        ];
    }
}

final class VirtualizedDistinctQueryBuilderTable extends AbstractTable
{
    public function dataSource(): ?DataSource
    {
        return QueryBuilderDataSource::make(static fn () => DB::table('orders')->distinct());
    }

    public function configure(TableConfig $config): void
    {
        $config->virtualize(true, 50);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #')->sortable(),
            TextColumn::make('status', 'Status')->sortable(),
        ];
    }
}

final class VirtualizedDistinctEloquentTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query()->distinct();
    }

    public function configure(TableConfig $config): void
    {
        $config->virtualize(true, 50);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #')->sortable(),
            TextColumn::make('status', 'Status')->sortable(),
        ];
    }
}

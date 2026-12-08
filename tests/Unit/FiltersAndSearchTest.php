<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Mockery;
use Tabula\AbstractTable;
use Tabula\Columns\CountColumn;
use Tabula\Columns\ExistsColumn;
use Tabula\Columns\SumColumn;
use Tabula\Columns\TextColumn;
use Tabula\Contracts\DataSource;
use Tabula\DataSources\CollectionDataSource;
use Tabula\DataSources\QueryBuilderDataSource;
use Tabula\Enums\DatePreset;
use Tabula\Enums\SearchMode;
use Tabula\Filters\BooleanFilter;
use Tabula\Filters\CallbackFilter;
use Tabula\Filters\DateRangeFilter;
use Tabula\Filters\HasRelationFilter;
use Tabula\Filters\MultiSelectFilter;
use Tabula\Filters\NumberRangeFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Filters\TrashedFilter;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Search\SearchConfig;
use Tabula\Search\SearchQueryApplier;
use Tabula\Support\JsonPathSql;
use Tabula\Tests\Fixtures\Models\Customer;
use Tabula\Tests\Fixtures\Models\Invoice;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\OrderItem;
use Tabula\Tests\Fixtures\Models\Payment;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class FiltersAndSearchTest extends TestCase
{
    private Customer $alice;

    private Customer $bob;

    private Order $ord1;

    private Order $ord2;

    private Order $ord3;

    private Order $ord4;

    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();

        $this->alice = Customer::create(['name' => 'Alice Real', 'email' => 'alice_vip@example.com', 'country' => 'US']);
        $this->bob = Customer::create(['name' => 'Bob \\ Builder', 'email' => 'bob@example.com', 'country' => 'CA']);

        $this->ord1 = Order::create([
            'customer_id' => $this->alice->id,
            'order_number' => 'ORD-100%',
            'status' => 'pending',
            'amount_cents' => 2500,
            'is_priority' => true,
            'ordered_at' => CarbonImmutable::parse('2026-12-05 03:00:00', 'UTC'), // 2026-12-04 22:00:00 America/New_York
        ]);
        OrderItem::create(['order_id' => $this->ord1->id, 'sku' => 'A', 'qty' => 1]);
        OrderItem::create(['order_id' => $this->ord1->id, 'sku' => 'B', 'qty' => 2]);
        Payment::create(['order_id' => $this->ord1->id, 'amount_cents' => 1500]);
        Payment::create(['order_id' => $this->ord1->id, 'amount_cents' => 1000]);
        Invoice::create(['order_id' => $this->ord1->id, 'invoice_number' => 'INV-1']);

        $this->ord2 = Order::create([
            'customer_id' => $this->bob->id,
            'order_number' => 'ORD-foo_bar',
            'status' => 'completed',
            'amount_cents' => 10000,
            'is_priority' => false,
            'ordered_at' => CarbonImmutable::parse('2026-12-04 03:00:00', 'UTC'), // 2026-12-03 22:00:00 America/New_York
        ]);
        OrderItem::create(['order_id' => $this->ord2->id, 'sku' => 'C', 'qty' => 1]);
        Payment::create(['order_id' => $this->ord2->id, 'amount_cents' => 500]);

        $this->ord3 = Order::create([
            'customer_id' => $this->alice->id,
            'order_number' => 'ORD-a\\b',
            'status' => 'cancelled',
            'amount_cents' => 500,
            'is_priority' => true,
            'ordered_at' => CarbonImmutable::parse('2026-11-15 12:00:00', 'UTC'),
        ]);

        $this->ord4 = Order::create([
            'customer_id' => $this->bob->id,
            'order_number' => 'ORD-DELETED',
            'status' => 'pending',
            'amount_cents' => 5000,
            'is_priority' => false,
            'ordered_at' => CarbonImmutable::parse('2026-12-04 15:00:00', 'UTC'),
        ]);
        $this->ord4->delete();
    }

    public function test_select_multi_select_boolean_trashed_has_relation_and_callback_filters(): void
    {
        $table = $this->makeOrdersTable();
        $engine = $this->app->make(TableQueryEngine::class);
        $config = $table->resolveConfig();
        $request = Request::create('/orders');

        // SelectFilter on direct column and dot-relation.
        $res = $engine->execute($table, $config, new TableQueryState(filters: ['status' => 'pending', 'country' => 'US']), $request);
        $this->assertSame([$this->ord1->id], $res->result->rows->pluck('id')->all());

        // MultiSelectFilter on direct column.
        $res = $engine->execute($table, $config, new TableQueryState(filters: ['statuses' => ['pending', 'cancelled']]), $request);
        $this->assertSame([$this->ord1->id, $this->ord3->id], $res->result->rows->pluck('id')->all());

        // BooleanFilter on direct boolean column & ExistsColumn target.
        $res = $engine->execute($table, $config, new TableQueryState(filters: ['is_priority' => 'true']), $request);
        $this->assertSame([$this->ord1->id, $this->ord3->id], $res->result->rows->pluck('id')->all());

        $res = $engine->execute($table, $config, new TableQueryState(filters: ['has_invoice' => false]), $request);
        $this->assertSame([$this->ord2->id, $this->ord3->id], $res->result->rows->pluck('id')->all());

        // TrashedFilter ('with' and 'only').
        $res = $engine->execute($table, $config, new TableQueryState(filters: ['trashed' => 'only']), $request);
        $this->assertSame([$this->ord4->id], $res->result->rows->pluck('id')->all());

        $res = $engine->execute($table, $config, new TableQueryState(filters: ['trashed' => 'with']), $request);
        $this->assertCount(4, $res->result->rows);

        // HasRelationFilter ('has', 'doesnt_have', count threshold).
        $res = $engine->execute($table, $config, new TableQueryState(filters: ['items_rel' => 'has']), $request);
        $this->assertSame([$this->ord1->id, $this->ord2->id], $res->result->rows->pluck('id')->all());

        $res = $engine->execute($table, $config, new TableQueryState(filters: ['items_rel' => 'doesnt_have']), $request);
        $this->assertSame([$this->ord3->id], $res->result->rows->pluck('id')->all());

        $res = $engine->execute($table, $config, new TableQueryState(filters: ['items_rel' => ['op' => 'gte', 'count' => 2]]), $request);
        $this->assertSame([$this->ord1->id], $res->result->rows->pluck('id')->all());

        // CallbackFilter.
        $res = $engine->execute($table, $config, new TableQueryState(filters: ['min_order_prefix' => 'ORD-1']), $request);
        $this->assertSame([$this->ord1->id], $res->result->rows->pluck('id')->all());
    }

    public function test_number_range_filter_handles_multiplier_count_column_and_sum_column(): void
    {
        $table = $this->makeOrdersTable();
        $engine = $this->app->make(TableQueryEngine::class);
        $config = $table->resolveConfig();
        $request = Request::create('/orders');

        // Multiplier 100: $20.00..$30.00 -> 2000..3000 cents (ord1 = 2500).
        $res = $engine->execute($table, $config, new TableQueryState(filters: [
            'amount_cents' => ['min' => '20', 'max' => '30'],
        ]), $request);
        $this->assertSame([$this->ord1->id], $res->result->rows->pluck('id')->all());

        // Floating decimal multiplier precision: 19.99 * 100 = 1999 (not 1998).
        $res = $engine->execute($table, $config, new TableQueryState(filters: [
            'amount_cents' => ['min' => '19.99', 'max' => '25.00'],
        ]), $request);
        $this->assertSame([$this->ord1->id], $res->result->rows->pluck('id')->all());

        // CountColumn target: 0..1 items includes ord2 (1 item) and ord3 (0 items).
        $res = $engine->execute($table, $config, new TableQueryState(filters: [
            'items_count' => ['min' => 0, 'max' => 1],
        ]), $request);
        $this->assertSame([$this->ord2->id, $this->ord3->id], $res->result->rows->pluck('id')->all());

        // SumColumn target: paid_cents >= 2000 includes ord1 (2500 total across 2 payments).
        $res = $engine->execute($table, $config, new TableQueryState(filters: [
            'paid_cents' => ['min' => 20, 'max' => 30], // multiplier(100) => 2000..3000
        ]), $request);
        $this->assertSame([$this->ord1->id], $res->result->rows->pluck('id')->all());

        // SumColumn with max=0 includes ord3 (0 payments).
        $res = $engine->execute($table, $config, new TableQueryState(filters: [
            'paid_cents' => ['min' => 0, 'max' => 0],
        ]), $request);
        $this->assertSame([$this->ord3->id], $res->result->rows->pluck('id')->all());
    }

    public function test_date_range_filter_rolling_presets_and_timezone_to_utc_boundaries(): void
    {
        $table = $this->makeOrdersTable();
        $engine = $this->app->make(TableQueryEngine::class);
        $config = $table->resolveConfig();
        $request = Request::create('/orders');

        // Frozen now = 2026-12-05T03:30:00Z => 2026-12-04 22:30:00 in America/New_York!
        // Today in NY is Dec 4 (2026-12-04 05:00:00Z .. 2026-12-05 04:59:59Z).
        // ord1 is 2026-12-05 03:00:00Z (Dec 4 22:00 NY -> INCLUDED).
        // ord2 is 2026-12-04 03:00:00Z (Dec 3 22:00 NY -> EXCLUDED from Today, INCLUDED in Yesterday).
        $frozenNow = '2026-12-05T03:30:00Z';

        $todayNy = $engine->execute($table, $config, new TableQueryState(
            filters: ['ordered_at' => ['preset' => DatePreset::Today->value]],
            now: $frozenNow,
            timezone: 'America/New_York',
        ), $request);
        $this->assertSame([$this->ord1->id], $todayNy->result->rows->pluck('id')->all());

        $yesterdayNy = $engine->execute($table, $config, new TableQueryState(
            filters: ['ordered_at' => ['preset' => DatePreset::Yesterday->value]],
            now: $frozenNow,
            timezone: 'America/New_York',
        ), $request);
        $this->assertSame([$this->ord2->id], $yesterdayNy->result->rows->pluck('id')->all());

        $last30Days = $engine->execute($table, $config, new TableQueryState(
            filters: ['ordered_at' => ['preset' => DatePreset::Last30Days->value]],
            now: $frozenNow,
            timezone: 'America/New_York',
        ), $request);
        $this->assertSame([$this->ord1->id, $this->ord2->id, $this->ord3->id], $last30Days->result->rows->pluck('id')->all());

        $lastMonth = $engine->execute($table, $config, new TableQueryState(
            filters: ['ordered_at' => ['preset' => DatePreset::LastMonth->value]],
            now: $frozenNow,
            timezone: 'America/New_York',
        ), $request);
        $this->assertSame([$this->ord3->id], $lastMonth->result->rows->pluck('id')->all());

        // Explicit {from, to} in America/New_York converts 00:00:00..23:59:59 to UTC.
        $explicit = $engine->execute($table, $config, new TableQueryState(
            filters: ['ordered_at' => ['from' => '2026-12-04', 'to' => '2026-12-04']],
            now: $frozenNow,
            timezone: 'America/New_York',
        ), $request);
        $this->assertSame([$this->ord1->id], $explicit->result->rows->pluck('id')->all());

        // ThisMonth, ThisQuarter, YearToDate presets.
        $thisMonth = $engine->execute($table, $config, new TableQueryState(
            filters: ['ordered_at' => ['preset' => DatePreset::ThisMonth->value]],
            now: $frozenNow,
            timezone: 'America/New_York',
        ), $request);
        $this->assertSame([$this->ord1->id, $this->ord2->id], $thisMonth->result->rows->pluck('id')->all());

        $thisQuarter = $engine->execute($table, $config, new TableQueryState(
            filters: ['ordered_at' => ['preset' => DatePreset::ThisQuarter->value]],
            now: $frozenNow,
            timezone: 'America/New_York',
        ), $request);
        $this->assertSame([$this->ord1->id, $this->ord2->id, $this->ord3->id], $thisQuarter->result->rows->pluck('id')->all());

        $ytd = $engine->execute($table, $config, new TableQueryState(
            filters: ['ordered_at' => ['preset' => DatePreset::YearToDate->value]],
            now: $frozenNow,
            timezone: 'America/New_York',
        ), $request);
        $this->assertSame([$this->ord1->id, $this->ord2->id, $this->ord3->id], $ytd->result->rows->pluck('id')->all());

        // whereDate(true) mode compares calendar dates directly.
        $whereDateTable = new class extends AbstractTable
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
                return [DateRangeFilter::make('ordered_at')->whereDate(true)];
            }
        };
        $whereDateRes = $engine->execute($whereDateTable, $whereDateTable->resolveConfig(), new TableQueryState(
            filters: ['ordered_at' => ['from' => '2026-12-05', 'to' => '2026-12-05']],
            now: $frozenNow,
            timezone: 'UTC',
        ), $request);
        $this->assertSame([$this->ord1->id], $whereDateRes->result->rows->pluck('id')->all());
    }

    public function test_global_search_escapes_like_wildcards_isolates_or_scope_and_searches_dot_relations(): void
    {
        $table = $this->makeOrdersTable();
        $engine = $this->app->make(TableQueryEngine::class);
        $config = $table->resolveConfig();
        $request = Request::create('/orders');

        // '%' literal must match ONLY ORD-100%, NOT ORD-foo_bar or ORD-a\b!
        $percentRes = $engine->execute($table, $config, new TableQueryState(search: '100%'), $request);
        $this->assertSame([$this->ord1->id], $percentRes->result->rows->pluck('id')->all());

        // '_' literal must match ONLY ORD-foo_bar, NOT arbitrary single chars!
        $underscoreRes = $engine->execute($table, $config, new TableQueryState(search: 'foo_bar'), $request);
        $this->assertSame([$this->ord2->id], $underscoreRes->result->rows->pluck('id')->all());

        // Wildcard safety: searching 'ORD-100%' does NOT match 'ORD-1000' when created!
        $extra = Order::create([
            'customer_id' => $this->bob->id,
            'order_number' => 'ORD-1000',
            'status' => 'completed',
        ]);
        $strictPercentRes = $engine->execute($table, $config, new TableQueryState(search: 'ORD-100%'), $request);
        $this->assertSame([$this->ord1->id], $strictPercentRes->result->rows->pluck('id')->all());
        $extra->forceDelete();

        // '\' literal must match ORD-a\b and Bob \ Builder cleanly!
        $backslashRes = $engine->execute($table, $config, new TableQueryState(search: 'a\\b'), $request);
        $this->assertSame([$this->ord3->id], $backslashRes->result->rows->pluck('id')->all());

        // Dot-relation search (customer.email) + case-insensitivity.
        $emailRes = $engine->execute($table, $config, new TableQueryState(search: 'ALICE_VIP'), $request);
        $this->assertSame([$this->ord1->id, $this->ord3->id], $emailRes->result->rows->pluck('id')->all());

        // Nested OR isolation: status = 'pending' AND search = 'alice' MUST NOT return ord3 (cancelled + alice)!
        $scopedRes = $engine->execute($table, $config, new TableQueryState(
            search: 'alice',
            filters: ['status' => 'pending'],
        ), $request);
        $this->assertSame([$this->ord1->id], $scopedRes->result->rows->pluck('id')->all());

        // Exact search mode.
        $exactSearchTable = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number')->searchable(),
                ];
            }

            public function search(): ?SearchConfig
            {
                return SearchConfig::auto()->mode(SearchMode::Exact);
            }
        };

        $exactMiss = $engine->execute($exactSearchTable, $exactSearchTable->resolveConfig(), new TableQueryState(search: 'ORD-100'), $request);
        $this->assertCount(0, $exactMiss->result->rows);

        $exactHit = $engine->execute($exactSearchTable, $exactSearchTable->resolveConfig(), new TableQueryState(search: 'ord-100%'), $request);
        $this->assertSame([$this->ord1->id], $exactHit->result->rows->pluck('id')->all());

        // Postgres ILIKE ESCAPE '\' generation check.
        $pgConn = Mockery::mock(PostgresConnection::class)->makePartial();
        $pgConn->shouldReceive('getDriverName')->andReturn('pgsql');
        $pgGrammar = new PostgresGrammar($pgConn);
        $pgConn->shouldReceive('getQueryGrammar')->andReturn($pgGrammar);

        $pgModel = new class extends Model
        {
            protected $table = 'orders';

            public static ?ConnectionInterface $mockConnection = null;

            public function getConnection(): ConnectionInterface
            {
                return self::$mockConnection ?? parent::getConnection();
            }
        };
        $pgModel::$mockConnection = $pgConn;

        $baseQuery = $pgModel->newQuery();
        $applier = new SearchQueryApplier;
        $context = new TableQueryContext($table, $config, new TableQueryState, $request);
        $applier->apply($baseQuery, SearchConfig::make()->columns(['order_number']), '100%', [TextColumn::make('order_number')], $context);

        $this->assertStringContainsString('ILIKE ? ESCAPE \'\\\'', $baseQuery->toSql());
        $this->assertSame(['%100\%%'], $baseQuery->getBindings());
    }

    public function test_number_range_date_range_and_boolean_filters_honor_json_path(): void
    {
        $j1 = Order::create([
            'order_number' => 'ORD-JSON-1',
            'metadata' => [
                'score' => 2500,
                'ordered_at' => '2026-12-05 03:00:00',
                'vip' => true,
            ],
        ]);
        $j2 = Order::create([
            'order_number' => 'ORD-JSON-2',
            'metadata' => [
                'score' => 9000,
                'ordered_at' => '2026-12-04 03:00:00',
                'vip' => false,
            ],
        ]);
        $j3 = Order::create([
            'order_number' => 'ORD-JSON-3',
            'metadata' => [
                'score' => 100,
                'ordered_at' => '2026-11-15 12:00:00',
                'vip' => null,
            ],
        ]);

        // Driver-aware boolean JSON path SQL generation.
        $this->assertSame("((\"orders\".\"metadata\"->>'vip'))::boolean", JsonPathSql::compileForDriver('pgsql', '"orders"."metadata"', 'metadata->vip', 'boolean'));
        $this->assertSame("CASE WHEN LOWER(JSON_UNQUOTE(JSON_EXTRACT(`orders`.`metadata`, '$.vip'))) IN ('true', '1') THEN 1 WHEN LOWER(JSON_UNQUOTE(JSON_EXTRACT(`orders`.`metadata`, '$.vip'))) IN ('false', '0') THEN 0 ELSE NULL END", JsonPathSql::compileForDriver('mysql', '`orders`.`metadata`', 'metadata->vip', 'boolean'));
        $this->assertSame("json_extract(\"orders\".\"metadata\", '$.vip')", JsonPathSql::compileForDriver('sqlite', '"orders"."metadata"', 'metadata->vip', 'boolean'));

        $jsonTable = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query()->whereIn('order_number', ['ORD-JSON-1', 'ORD-JSON-2', 'ORD-JSON-3'])->orderBy('id');
            }

            public function columns(): array
            {
                return [TextColumn::make('order_number')];
            }

            public function filters(): array
            {
                return [
                    NumberRangeFilter::make('meta_score')->jsonPath('metadata->score')->multiplier(100),
                    DateRangeFilter::make('meta_ordered_at')->jsonPath('metadata->ordered_at'),
                    DateRangeFilter::make('meta_ordered_date')->jsonPath('metadata->ordered_at')->whereDate(true),
                    BooleanFilter::make('meta_vip')->jsonPath('metadata->vip'),
                ];
            }
        };

        $engine = $this->app->make(TableQueryEngine::class);
        $config = $jsonTable->resolveConfig();
        $request = Request::create('/orders');

        // NumberRangeFilter with jsonPath + multiplier(100): $20..$30 => 2000..3000 -> matches $j1.
        $numRes = $engine->execute($jsonTable, $config, new TableQueryState(
            filters: ['meta_score' => ['min' => '20', 'max' => '30']],
        ), $request);
        $this->assertSame([$j1->id], $numRes->result->rows->pluck('id')->all());

        // DateRangeFilter with jsonPath (UTC boundaries from America/New_York Today = Dec 4).
        $dateRes = $engine->execute($jsonTable, $config, new TableQueryState(
            filters: ['meta_ordered_at' => ['preset' => DatePreset::Today->value]],
            now: '2026-12-05T03:30:00Z',
            timezone: 'America/New_York',
        ), $request);
        $this->assertSame([$j1->id], $dateRes->result->rows->pluck('id')->all());

        // DateRangeFilter with jsonPath + whereDate(true).
        $whereDateRes = $engine->execute($jsonTable, $config, new TableQueryState(
            filters: ['meta_ordered_date' => ['from' => '2026-12-04', 'to' => '2026-12-04']],
            now: '2026-12-05T03:30:00Z',
            timezone: 'UTC',
        ), $request);
        $this->assertSame([$j2->id], $whereDateRes->result->rows->pluck('id')->all());

        // BooleanFilter with jsonPath: true -> $j1, false -> $j2 (excludes null $j3!).
        $boolTrueRes = $engine->execute($jsonTable, $config, new TableQueryState(
            filters: ['meta_vip' => true],
        ), $request);
        $this->assertSame([$j1->id], $boolTrueRes->result->rows->pluck('id')->all());

        $boolFalseRes = $engine->execute($jsonTable, $config, new TableQueryState(
            filters: ['meta_vip' => false],
        ), $request);
        $this->assertSame([$j2->id], $boolFalseRes->result->rows->pluck('id')->all());
    }

    public function test_select_filter_multiple_parity_with_multi_select_filter(): void
    {
        $request = Request::create('/orders');
        $options = ['pending' => 'Pending', 'completed' => 'Completed', 'cancelled' => 'Cancelled'];

        $fluent = SelectFilter::make('status')->options($options)->multiple();
        $legacy = MultiSelectFilter::make('status')->options($options);

        $this->assertTrue($fluent->isMultiple());
        $this->assertTrue($legacy->isMultiple());
        $this->assertSame('multi_select', $fluent->type());
        $this->assertSame($legacy->type(), $fluent->type());
        $this->assertSame($legacy->toSchema($request), $fluent->toSchema($request));
        $this->assertEquals($legacy->validationRules($request), $fluent->validationRules($request));

        // 1. Eloquent + structured search parity
        $engine = $this->app->make(TableQueryEngine::class);
        $buildTable = static fn (bool $useFluent): AbstractTable => new class($useFluent, $options) extends AbstractTable
        {
            public function __construct(
                private readonly bool $useFluent,
                private readonly array $options,
            ) {}

            public function query(): Builder
            {
                return Order::query();
            }

            public function search(): ?SearchConfig
            {
                return SearchConfig::auto()->structured(true);
            }

            public function columns(): array
            {
                return [TextColumn::make('order_number')->searchable()];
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

        $fluentTable = $buildTable(true);
        $legacyTable = $buildTable(false);

        $fluentIds = $engine->execute($fluentTable, $fluentTable->resolveConfig(), new TableQueryState(filters: ['status' => ['pending', 'cancelled']]), $request)
            ->result->rows->pluck('id')->all();
        $legacyIds = $engine->execute($legacyTable, $legacyTable->resolveConfig(), new TableQueryState(filters: ['status' => ['pending', 'cancelled']]), $request)
            ->result->rows->pluck('id')->all();
        $this->assertSame($legacyIds, $fluentIds);

        // Structured search token status:pending
        $fluentStructured = $engine->execute($fluentTable, $fluentTable->resolveConfig(), new TableQueryState(search: 'status:pending'), $request)
            ->result->rows->pluck('id')->all();
        $legacyStructured = $engine->execute($legacyTable, $legacyTable->resolveConfig(), new TableQueryState(search: 'status:pending'), $request)
            ->result->rows->pluck('id')->all();
        $this->assertSame([$this->ord1->id], $fluentStructured);
        $this->assertSame($legacyStructured, $fluentStructured);

        // 2. QueryBuilderDataSource & CollectionDataSource parity
        $buildQbTable = static fn (bool $useFluent): AbstractTable => new class($useFluent, $options) extends AbstractTable
        {
            public function __construct(
                private readonly bool $useFluent,
                private readonly array $options,
            ) {}

            public function dataSource(): ?DataSource
            {
                return QueryBuilderDataSource::make(DB::table('orders')->whereNull('deleted_at'));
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

        $qbFluentTable = $buildQbTable(true);
        $qbLegacyTable = $buildQbTable(false);
        $this->assertSame(
            $engine->execute($qbLegacyTable, $qbLegacyTable->resolveConfig(), new TableQueryState(filters: ['status' => ['pending', 'cancelled']]), $request)->result->rows->pluck('id')->all(),
            $engine->execute($qbFluentTable, $qbFluentTable->resolveConfig(), new TableQueryState(filters: ['status' => ['pending', 'cancelled']]), $request)->result->rows->pluck('id')->all(),
        );

        $rows = Order::query()->orderBy('id')->get();
        $buildColTable = static fn (bool $useFluent): AbstractTable => new class($useFluent, $options, $rows) extends AbstractTable
        {
            public function __construct(
                private readonly bool $useFluent,
                private readonly array $options,
                private readonly mixed $rows,
            ) {}

            public function dataSource(): ?DataSource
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

        $colFluentTable = $buildColTable(true);
        $colLegacyTable = $buildColTable(false);
        $this->assertSame(
            $engine->execute($colLegacyTable, $colLegacyTable->resolveConfig(), new TableQueryState(filters: ['status' => ['pending', 'cancelled']]), $request)->result->rows->pluck('id')->all(),
            $engine->execute($colFluentTable, $colFluentTable->resolveConfig(), new TableQueryState(filters: ['status' => ['pending', 'cancelled']]), $request)->result->rows->pluck('id')->all(),
        );

        // 3. Options endpoint helpers (fetchOptions / resolveSelected) & validationRulesForTable
        $queryOptFluent = SelectFilter::make('status')->optionsFromQuery()->multiple();
        $queryOptLegacy = MultiSelectFilter::make('status')->optionsFromQuery();
        $this->assertSame(
            $queryOptLegacy->fetchOptions($legacyTable, $request, 'pend'),
            $queryOptFluent->fetchOptions($fluentTable, $request, 'pend'),
        );
        $this->assertSame(
            $queryOptLegacy->resolveSelected(['pending'], $request, $legacyTable),
            $queryOptFluent->resolveSelected(['pending'], $request, $fluentTable),
        );

        // 4. Schema export & TypeScript codegen parity
        $suffix = bin2hex(random_bytes(4));
        $tmpDir = sys_get_temp_dir().'/tabula_select_parity_'.$suffix;
        $className = 'SelectParityFixture'.$suffix.'Table';
        $tableFile = "{$tmpDir}/{$className}.php";
        $schemaOut = "{$tmpDir}/schema.json";
        $typesOut = "{$tmpDir}/types.d.ts";

        File::ensureDirectoryExists($tmpDir);
        File::put($tableFile, <<<PHP
<?php

declare(strict_types=1);

namespace Tabula\\Tests\\Temp;

use Illuminate\\Database\\Eloquent\\Builder;
use Tabula\\AbstractTable;
use Tabula\\Columns\\TextColumn;
use Tabula\\Filters\\MultiSelectFilter;
use Tabula\\Filters\\SelectFilter;
use Tabula\\Tests\\Fixtures\\Models\\Order;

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
            $fqcn = "Tabula\\Tests\\Temp\\{$className}";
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

    private function makeOrdersTable(): AbstractTable
    {
        return new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number')->searchable(),
                    TextColumn::make('customer_name')->attribute('customer.name')->with('customer')->searchable(),
                    TextColumn::make('customer_email')->attribute('customer.email')->with('customer')->searchable(),
                    TextColumn::make('internal_secret')->searchable()->visible(false),
                    CountColumn::make('items_count')->relation('items'),
                    SumColumn::make('paid_cents')->relation('payments', 'amount_cents'),
                    ExistsColumn::make('has_invoice')->relation('invoice'),
                ];
            }

            public function filters(): array
            {
                return [
                    SelectFilter::make('status')->options(['pending' => 'Pending', 'completed' => 'Completed', 'cancelled' => 'Cancelled']),
                    SelectFilter::make('country')->column('customer.country')->options(['US' => 'US', 'CA' => 'CA']),
                    MultiSelectFilter::make('statuses')->column('status')->options(['pending' => 'Pending', 'completed' => 'Completed', 'cancelled' => 'Cancelled']),
                    BooleanFilter::make('is_priority'),
                    BooleanFilter::make('has_invoice'),
                    DateRangeFilter::make('ordered_at'),
                    NumberRangeFilter::make('amount_cents')->multiplier(100),
                    NumberRangeFilter::make('items_count'),
                    NumberRangeFilter::make('paid_cents')->multiplier(100),
                    TrashedFilter::make('trashed'),
                    HasRelationFilter::make('items_rel')->relation('items'),
                    CallbackFilter::make('min_order_prefix')->query(
                        static fn (Builder $q, mixed $val): Builder => $q->where('order_number', 'like', $val.'%'),
                    ),
                ];
            }
        };
    }
}

<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\DeferProp;
use InvalidArgumentException;
use Tabula\AbstractTable;
use Tabula\Columns\ColumnGroup;
use Tabula\Columns\TextColumn;
use Tabula\Enums\Alignment;
use Tabula\Enums\MobileLayout;
use Tabula\Enums\NullsPosition;
use Tabula\Enums\PaginationMode;
use Tabula\Exceptions\UnsupportedCursorSortException;
use Tabula\Filters\SelectFilter;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Query\TableRequestValidator;
use Tabula\Support\JsonPathSql;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class JsonPathColumnGroupAndLoadMoreTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_json_path_sql_compiles_for_sqlite_postgres_mysql_and_rejects_injection(): void
    {
        $this->assertSame(
            'metadata->priority->tier',
            JsonPathSql::toEloquentAttribute('metadata.priority.tier'),
        );

        $this->assertSame(
            'json_extract("orders"."metadata", \'$.priority.tier\')',
            JsonPathSql::compileForDriver('sqlite', '"orders"."metadata"', 'metadata->priority->tier'),
        );

        $this->assertSame(
            '("orders"."metadata"#>>\'{priority,tier}\')',
            JsonPathSql::compileForDriver('pgsql', '"orders"."metadata"', 'metadata->priority->tier'),
        );

        $this->assertSame(
            '("orders"."metadata"->>\'priority\')',
            JsonPathSql::compileForDriver('pgsql', '"orders"."metadata"', 'metadata->priority'),
        );

        $this->assertSame(
            'JSON_UNQUOTE(JSON_EXTRACT(`orders`.`metadata`, \'$.priority\'))',
            JsonPathSql::compileForDriver('mysql', '`orders`.`metadata`', 'metadata->priority'),
        );

        $this->assertSame(
            'CAST(json_extract("orders"."metadata", \'$.score\') AS REAL)',
            JsonPathSql::compileForDriver('sqlite', '"orders"."metadata"', 'metadata->score', 'numeric'),
        );

        $this->assertSame(
            '(("orders"."metadata"->>\'ordered_at\'))::timestamp',
            JsonPathSql::compileForDriver('pgsql', '"orders"."metadata"', 'metadata->ordered_at', 'timestamp'),
        );

        $this->assertSame(
            '(("orders"."metadata"#>>\'{nested,ordered_at}\'))::timestamp',
            JsonPathSql::compileForDriver('pgsql', '"orders"."metadata"', 'metadata->nested->ordered_at', 'timestamp'),
        );

        $baseQuery = DB::table('orders');
        $this->assertSame(
            'json_extract("orders"."metadata", \'$.tier\')',
            JsonPathSql::extract($baseQuery, 'metadata->tier'),
        );
        $this->assertSame(
            'json_extract("orders"."metadata", \'$.tier\')',
            JsonPathSql::expression($baseQuery, 'metadata->tier')->getValue($baseQuery->getGrammar()),
        );

        $aliasedQuery = DB::table('orders as o');
        $this->assertSame(
            'json_extract("o"."metadata", \'$.tier\')',
            JsonPathSql::extract($aliasedQuery, 'metadata->tier'),
        );

        $spaceAliasedQuery = DB::table('orders o');
        $this->assertSame(
            'json_extract("o"."metadata", \'$.tier\')',
            JsonPathSql::extract($spaceAliasedQuery, 'metadata->tier'),
        );

        $this->expectException(InvalidArgumentException::class);
        JsonPathSql::validate("metadata->priority'); DROP TABLE orders;--");
    }

    public function test_json_path_column_sorts_filters_searches_and_normalizes_column_groups(): void
    {
        Order::create(['order_number' => 'ORD-J1', 'metadata' => ['tier' => 'gold', 'region' => 'US']]);
        Order::create(['order_number' => 'ORD-J2', 'metadata' => ['tier' => 'bronze', 'region' => 'EU']]);
        Order::create(['order_number' => 'ORD-J3', 'metadata' => ['tier' => 'silver', 'region' => 'US']]);

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    ColumnGroup::make('identity', 'Order Info', [
                        TextColumn::make('order_number')->sortable()->mobilePrimary(),
                        TextColumn::make('tier')
                            ->jsonPath('metadata->tier')
                            ->sortable()
                            ->searchable()
                            ->mobileBadge()
                            ->priority(1),
                    ])->align(Alignment::Center),
                    ColumnGroup::make('hidden_group', 'Hidden', [
                        TextColumn::make('hidden_leaf')->visible(false),
                    ]),
                    TextColumn::make('region')->jsonPath('metadata->region')->mobileHidden(),
                ];
            }

            public function filters(): array
            {
                return [
                    SelectFilter::make('tier')
                        ->jsonPath('metadata->tier')
                        ->options(['gold' => 'Gold', 'silver' => 'Silver', 'bronze' => 'Bronze']),
                ];
            }

            public function rowTone(mixed $row): ?string
            {
                return ($row->metadata['tier'] ?? null) === 'gold' ? 'success' : null;
            }

            public function rowUrl(mixed $row, Request $request): ?string
            {
                return "/orders/{$row->order_number}";
            }

            public function configure(TableConfig $config): void
            {
                $config
                    ->mobileLayout(MobileLayout::Cards, 'sm')
                    ->printable(true, 'Orders Print')
                    ->poll(15)
                    ->autoLoadOnScroll()
                    ->rowUrlExternal();
            }
        };

        $payload = $table->toInertiaProp(Request::create('/orders', 'GET', [
            'sort' => 'tier',
            'direction' => 'asc',
            'search' => 'gold',
        ]));

        // Search hit ORD-J1 (gold).
        $this->assertCount(1, $payload['data']);
        $this->assertSame('ORD-J1', $payload['data'][0]['cells']['order_number']);
        $this->assertSame('gold', $payload['data'][0]['cells']['tier']);
        $this->assertSame('success', $payload['data'][0]['_tone']);
        $this->assertSame('/orders/ORD-J1', $payload['data'][0]['_url']);

        // ColumnGroups emitted cleanly & hidden group omitted; flattened columns intact.
        $this->assertCount(1, $payload['schema']['column_groups']);
        $this->assertSame('identity', $payload['schema']['column_groups'][0]['key']);
        $this->assertSame(['order_number', 'tier'], $payload['schema']['column_groups'][0]['columns']);
        $this->assertSame('center', $payload['schema']['column_groups'][0]['align']);

        $this->assertSame(['mode' => 'cards', 'breakpoint' => 'sm'], $payload['schema']['mobile_layout']);
        $this->assertSame(15000, $payload['schema']['poll_interval_ms']);
        $this->assertTrue($payload['schema']['capabilities']['printable']);
        $this->assertTrue($payload['schema']['columns'][0]['mobile_primary']);
        $this->assertTrue($payload['schema']['columns'][1]['mobile_badge']);
        $this->assertSame(1, $payload['schema']['columns'][1]['priority']);
        $this->assertTrue($payload['schema']['columns'][2]['mobile_hidden']);

        // Filter & sort on jsonPath work without search.
        $filtered = $table->toInertiaProp(Request::create('/orders', 'GET', [
            'filters' => ['tier' => 'silver'],
        ]));
        $this->assertCount(1, $filtered['data']);
        $this->assertSame('ORD-J3', $filtered['data'][0]['cells']['order_number']);
    }

    public function test_load_more_pagination_and_cursor_nulls_guard(): void
    {
        Order::create(['order_number' => 'ORD-L1', 'notes' => 'Alpha', 'metadata' => ['rank' => 'B']]);
        Order::create(['order_number' => 'ORD-L2', 'notes' => null, 'metadata' => ['rank' => 'A']]);
        Order::create(['order_number' => 'ORD-L3', 'notes' => 'Charlie', 'metadata' => ['rank' => 'C']]);

        // Unsafe nullable column in LoadMore throws UnsupportedCursorSortException.
        $unsafeTable = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number')->sortable(),
                    TextColumn::make('notes')->sortable(),
                ];
            }

            public function configure(TableConfig $config): void
            {
                $config->paginationMode(PaginationMode::LoadMore);
            }
        };

        $validator = $this->app->make(TableRequestValidator::class);
        $engine = $this->app->make(TableQueryEngine::class);

        try {
            $req = Request::create('/orders');
            $cfg = $unsafeTable->resolveConfig();
            $engine->execute($unsafeTable, $cfg, $validator->validate($unsafeTable, $cfg, $req), $req);
            $this->fail('Expected UnsupportedCursorSortException for nullable notes column.');
        } catch (UnsupportedCursorSortException $e) {
            $this->assertContains('notes', $e->columns);
        }

        // Coalesced nullable + coalesced jsonPath sorts safely across LoadMore pages!
        $safeTable = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number')->sortable(),
                    TextColumn::make('notes')->sortable()->coalesce('zzz'),
                    TextColumn::make('rank')->jsonPath('metadata->rank')->sortable()->coalesce('zzz'),
                ];
            }

            public function configure(TableConfig $config): void
            {
                $config->paginationMode(PaginationMode::LoadMore)
                    ->perPageOptions([2, 10])
                    ->defaultPerPage(2);
            }
        };

        $page1 = $safeTable->toInertiaProp(Request::create('/orders', 'GET', [
            'sort' => 'notes',
            'direction' => 'asc',
        ]));

        $this->assertSame('load_more', $page1['meta']['mode']);
        $this->assertTrue($page1['meta']['has_more']);
        $this->assertCount(2, $page1['data']);
        $this->assertSame('ORD-L1', $page1['data'][0]['cells']['order_number']);
        $this->assertSame('ORD-L3', $page1['data'][1]['cells']['order_number']);
        $cursor = $page1['meta']['next_cursor'];
        $this->assertIsString($cursor);

        $page2 = $safeTable->toInertiaProp(Request::create('/orders', 'GET', [
            'sort' => 'notes',
            'direction' => 'asc',
            'cursor' => $cursor,
        ]));
        $this->assertFalse($page2['meta']['has_more']);
        $this->assertCount(1, $page2['data']);
        $this->assertSame('ORD-L2', $page2['data'][0]['cells']['order_number']);

        // JsonPath cursor pagination also traverses cleanly!
        $jsonPage1 = $safeTable->toInertiaProp(Request::create('/orders', 'GET', [
            'sort' => 'rank',
            'direction' => 'asc',
        ]));
        $this->assertCount(2, $jsonPage1['data']);
        $this->assertSame('ORD-L2', $jsonPage1['data'][0]['cells']['order_number']);
        $this->assertSame('ORD-L1', $jsonPage1['data'][1]['cells']['order_number']);
    }

    public function test_deferred_inertia_prop_wraps_table_hydration(): void
    {
        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [TextColumn::make('order_number')];
            }
        };

        $deferred = $table->toDeferredInertiaProp(Request::create('/orders'), 'tables');
        $this->assertInstanceOf(DeferProp::class, $deferred);
    }

    public function test_cursor_and_load_more_reject_bare_nulls_without_coalesce_and_cache_nullable_columns(): void
    {
        Order::create(['order_number' => 'ORD-NC1', 'notes' => null, 'metadata' => ['rank' => 'A']]);

        $engine = $this->app->make(TableQueryEngine::class);
        $request = Request::create('/orders');

        foreach ([PaginationMode::Cursor, PaginationMode::LoadMore] as $mode) {
            // Nullable DB column with bare ->nulls() (no ->coalesce()) throws.
            $bareNullsTable = new class($mode) extends AbstractTable
            {
                public function __construct(private readonly PaginationMode $mode) {}

                public function query(): Builder
                {
                    return Order::query();
                }

                public function columns(): array
                {
                    return [
                        TextColumn::make('notes')->sortable()->nulls(NullsPosition::Last),
                    ];
                }

                public function configure(TableConfig $config): void
                {
                    $config->paginationMode($this->mode);
                }
            };

            try {
                $engine->execute($bareNullsTable, $bareNullsTable->resolveConfig(), new TableQueryState, $request);
                $this->fail("Expected UnsupportedCursorSortException for bare ->nulls() on notes in {$mode->name}.");
            } catch (UnsupportedCursorSortException $e) {
                $this->assertContains('notes', $e->columns);
            }

            // JSON-path column with bare ->nulls() (no ->coalesce()) throws.
            $bareJsonNullsTable = new class($mode) extends AbstractTable
            {
                public function __construct(private readonly PaginationMode $mode) {}

                public function query(): Builder
                {
                    return Order::query();
                }

                public function columns(): array
                {
                    return [
                        TextColumn::make('rank')->jsonPath('metadata->rank')->sortable()->nulls(NullsPosition::First),
                    ];
                }

                public function configure(TableConfig $config): void
                {
                    $config->paginationMode($this->mode);
                }
            };

            try {
                $engine->execute($bareJsonNullsTable, $bareJsonNullsTable->resolveConfig(), new TableQueryState, $request);
                $this->fail("Expected UnsupportedCursorSortException for bare ->nulls() on JSON path in {$mode->name}.");
            } catch (UnsupportedCursorSortException $e) {
                $this->assertContains('rank', $e->columns);
            }
        }

        // resolveNullableDbColumns() caches schema introspection per (connection, table) until cleared.
        TableQueryEngine::clearNullableColumnCache();

        $cursorTable = new class extends AbstractTable
        {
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

            public function configure(TableConfig $config): void
            {
                $config->paginationMode(PaginationMode::Cursor);
            }
        };

        $countSchemaQueries = static function (array $queries): int {
            return count(array_filter(
                $queries,
                static fn (array $q): bool => str_contains(strtolower((string) $q['query']), 'pragma')
                    || str_contains(strtolower((string) $q['query']), 'sqlite_master')
                    || str_contains(strtolower((string) $q['query']), 'table_xinfo'),
            ));
        };

        DB::flushQueryLog();
        DB::enableQueryLog();
        $engine->execute($cursorTable, $cursorTable->resolveConfig(), new TableQueryState, $request);
        $firstIntrospectionCount = $countSchemaQueries(DB::getQueryLog());

        DB::flushQueryLog();
        $engine->execute($cursorTable, $cursorTable->resolveConfig(), new TableQueryState, $request);
        $secondIntrospectionCount = $countSchemaQueries(DB::getQueryLog());

        TableQueryEngine::clearNullableColumnCache();
        DB::flushQueryLog();
        $engine->execute($cursorTable, $cursorTable->resolveConfig(), new TableQueryState, $request);
        $thirdIntrospectionCount = $countSchemaQueries(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertGreaterThan(0, $firstIntrospectionCount);
        $this->assertSame(0, $secondIntrospectionCount);
        $this->assertGreaterThan(0, $thirdIntrospectionCount);
    }
}

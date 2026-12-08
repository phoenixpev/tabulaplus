<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tabula\AbstractTable;
use Tabula\Columns\CountColumn;
use Tabula\Columns\ExistsColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\SumColumn;
use Tabula\Columns\TextColumn;
use Tabula\Enums\CountStrategy;
use Tabula\Enums\NullsPosition;
use Tabula\Enums\PaginationMode;
use Tabula\Exceptions\UnsupportedCursorSortException;
use Tabula\Query\SqlQueryHelpers;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Sorting\SortByRelation;
use Tabula\Sorting\SortClause;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Customer;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\OrderItem;
use Tabula\Tests\Fixtures\Models\Payment;
use Tabula\Tests\Fixtures\Models\Team;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class SortingAndPaginationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_multi_sort_portable_nulls_and_deterministic_pk_tie_breaker(): void
    {
        $cZoe = Customer::create(['name' => 'Zoe', 'email' => 'zoe@example.com']);
        $cAmy = Customer::create(['name' => 'Amy', 'email' => 'amy@example.com']);

        // Create orders with duplicate amount_cents (1000) and nullable shipped_at.
        $o1 = Order::create(['customer_id' => $cZoe->id, 'order_number' => 'O1', 'amount_cents' => 1000, 'shipped_at' => null]);
        $o2 = Order::create(['customer_id' => $cAmy->id, 'order_number' => 'O2', 'amount_cents' => 1000, 'shipped_at' => '2026-12-01 10:00:00']);
        $o3 = Order::create(['customer_id' => null, 'order_number' => 'O3', 'amount_cents' => 2000, 'shipped_at' => '2026-12-03 10:00:00']);
        $o4 = Order::create(['customer_id' => $cAmy->id, 'order_number' => 'O4', 'amount_cents' => 1000, 'shipped_at' => null]);

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query()->with('customer');
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number')->sortable(),
                    NumberColumn::make('amount_cents')->sortable(),
                    TextColumn::make('shipped_at')->sortable()->nulls(NullsPosition::Last),
                    TextColumn::make('shipped_first')->attribute('shipped_at')->sortable()->nulls(NullsPosition::First),
                    TextColumn::make('customer_name')->attribute('customer.name')->sortable(SortByRelation::belongsTo('customer', 'name', NullsPosition::Last)),
                ];
            }

            public function configure(TableConfig $config): void
            {
                $config->allowMultiSort(true, 3);
            }
        };

        $engine = $this->app->make(TableQueryEngine::class);
        $config = $table->resolveConfig();
        $request = Request::create('/orders');

        // Multi-sort: amount_cents DESC, then shipped_at ASC NULLS LAST, tie-broken by id ASC!
        // o3 (2000) -> o2 (1000, Dec 1) -> o1 (1000, null, id=1) -> o4 (1000, null, id=4).
        $res = $engine->execute($table, $config, new TableQueryState(sort: [
            new SortClause('amount_cents', 'desc'),
            new SortClause('shipped_at', 'asc'),
        ]), $request);
        $this->assertSame([$o3->id, $o2->id, $o1->id, $o4->id], $res->result->rows->pluck('id')->all());

        // NullsPosition::First puts NULLs first even in DESC (tie-broken by PK DESC matching last sort direction)!
        $resFirst = $engine->execute($table, $config, new TableQueryState(sort: [
            new SortClause('shipped_first', 'desc'),
        ]), $request);
        $this->assertSame([$o4->id, $o1->id, $o3->id, $o2->id], $resFirst->result->rows->pluck('id')->all());

        // SortByRelation::belongsTo with NullsPosition::Last (Amy < Zoe < null customer!).
        $resRel = $engine->execute($table, $config, new TableQueryState(sort: [
            new SortClause('customer_name', 'asc'),
        ]), $request);
        $this->assertSame([$o2->id, $o4->id, $o1->id, $o3->id], $resRel->result->rows->pluck('id')->all());

        // Verify portable MySQL CASE WHEN ... IS NULL and Postgres NULLS LAST SQL generation.
        $this->assertPortableNullsSql('pgsql', 'NULLS LAST');
        $this->assertPortableNullsSql('mysql', 'CASE WHEN');
    }

    public function test_cursor_mode_rejects_aggregate_closure_and_relation_sortable_columns(): void
    {
        $engine = $this->app->make(TableQueryEngine::class);
        $request = Request::create('/orders');

        $tables = [
            'count' => new class extends AbstractTable
            {
                public function query(): Builder
                {
                    return Order::query();
                }

                public function columns(): array
                {
                    return [CountColumn::make('items_count')->relation('items')->sortable()];
                }

                public function configure(TableConfig $config): void
                {
                    $config->paginationMode(PaginationMode::Cursor);
                }
            },
            'sum' => new class extends AbstractTable
            {
                public function query(): Builder
                {
                    return Order::query();
                }

                public function columns(): array
                {
                    return [SumColumn::make('paid_cents')->relation('payments', 'amount_cents')->sortable()];
                }

                public function configure(TableConfig $config): void
                {
                    $config->paginationMode(PaginationMode::LoadMore);
                }
            },
            'exists' => new class extends AbstractTable
            {
                public function query(): Builder
                {
                    return Order::query();
                }

                public function columns(): array
                {
                    return [ExistsColumn::make('has_invoice')->relation('invoice')->sortable()];
                }

                public function configure(TableConfig $config): void
                {
                    $config->paginationMode(PaginationMode::Cursor);
                }
            },
            'closure' => new class extends AbstractTable
            {
                public function query(): Builder
                {
                    return Order::query();
                }

                public function columns(): array
                {
                    return [TextColumn::make('custom')->sortable(static fn (Builder $q, string $dir) => $q->orderBy('id', $dir))];
                }

                public function configure(TableConfig $config): void
                {
                    $config->paginationMode(PaginationMode::Cursor);
                }
            },
            'relation' => new class extends AbstractTable
            {
                public function query(): Builder
                {
                    return Order::query();
                }

                public function columns(): array
                {
                    return [TextColumn::make('customer_name')->attribute('customer.name')->sortable()];
                }

                public function configure(TableConfig $config): void
                {
                    $config->paginationMode(PaginationMode::LoadMore);
                }
            },
        ];

        foreach ($tables as $label => $table) {
            try {
                $engine->execute($table, $table->resolveConfig(), new TableQueryState, $request);
                $this->fail("Expected UnsupportedCursorSortException for [{$label}].");
            } catch (UnsupportedCursorSortException $e) {
                $this->assertNotEmpty($e->columns);
            }
        }
    }

    public function test_offset_count_strategies_simple_and_cursor_pagination(): void
    {
        foreach (range(1, 15) as $i) {
            Order::create(['order_number' => sprintf('ORD-%02d', $i), 'amount_cents' => $i * 100]);
        }

        $engine = $this->app->make(TableQueryEngine::class);
        $request = Request::create('/orders');

        $baseTable = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number')->sortable()->defaultSort('asc'),
                ];
            }
        };

        // 1. Offset + Exact + clampOutOfRangePage.
        $exactConfig = TableConfig::make()->perPageOptions([5, 10])->defaultPerPage(5)->clampOutOfRangePage(true);
        $clamped = $engine->execute($baseTable, $exactConfig, new TableQueryState(page: 99, perPage: 5), $request);
        $this->assertSame(3, $clamped->result->currentPage);
        $this->assertSame(15, $clamped->result->total);
        $this->assertFalse($clamped->result->hasMore);
        $this->assertTrue($clamped->result->hasPrevious);

        // 2. Offset + Capped (cap=10, perPage=10 => total=10, totalCapped=true, hasMore=true via +1 probe!).
        $cappedConfig = TableConfig::make()->countStrategy(CountStrategy::Capped, cap: 10)->perPageOptions([10])->defaultPerPage(10);
        $capped = $engine->execute($baseTable, $cappedConfig, new TableQueryState(page: 1, perPage: 10), $request);
        $this->assertSame(10, $capped->result->total);
        $this->assertTrue($capped->result->totalCapped);
        $this->assertTrue($capped->result->hasMore);
        $this->assertCount(10, $capped->result->rows);

        // 3. Offset + Estimated (SQLite fallback marks totalIsEstimate = true).
        $estConfig = TableConfig::make()->countStrategy(CountStrategy::Estimated, cap: 100)->perPageOptions([5])->defaultPerPage(5);
        $estimated = $engine->execute($baseTable, $estConfig, new TableQueryState(page: 1, perPage: 5), $request);
        $this->assertSame(15, $estimated->result->total);
        $this->assertTrue($estimated->result->totalIsEstimate);

        // 4. Offset + Cached (second request hits cache without running COUNT(*)).
        Cache::flush();
        $cachedConfig = TableConfig::make()->countStrategy(CountStrategy::Cached, cacheTtl: 60)->perPageOptions([5])->defaultPerPage(5);
        $firstCached = $engine->execute($baseTable, $cachedConfig, new TableQueryState(page: 1, perPage: 5), $request);
        $this->assertSame(15, $firstCached->result->total);

        DB::enableQueryLog();
        DB::flushQueryLog();
        $secondCached = $engine->execute($baseTable, $cachedConfig, new TableQueryState(page: 2, perPage: 5), $request);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame(15, $secondCached->result->total);
        $countQueries = array_filter($queries, static fn (array $q): bool => str_contains(strtolower($q['query']), 'count('));
        $this->assertCount(0, $countQueries);

        // 5. Simple pagination (zero COUNT(*), total: null, lastPage: null).
        DB::enableQueryLog();
        DB::flushQueryLog();
        $simpleConfig = TableConfig::make()->paginationMode(PaginationMode::Simple)->perPageOptions([5])->defaultPerPage(5);
        $simple = $engine->execute($baseTable, $simpleConfig, new TableQueryState(page: 1, perPage: 5), $request);
        $simpleQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertNull($simple->result->total);
        $this->assertNull($simple->result->lastPage);
        $this->assertTrue($simple->result->hasMore);
        $this->assertCount(0, array_filter($simpleQueries, static fn (array $q): bool => str_contains(strtolower($q['query']), 'count(')));

        // 6. Cursor & LoadMore pagination (forward + backward navigation).
        $cursorConfig = TableConfig::make()->paginationMode(PaginationMode::Cursor)->perPageOptions([5])->defaultPerPage(5);
        $page1 = $engine->execute($baseTable, $cursorConfig, new TableQueryState(perPage: 5, sort: [new SortClause('order_number', 'asc')]), $request);
        $this->assertNull($page1->result->total);
        $this->assertNotNull($page1->result->nextCursor);
        $this->assertSame(['ORD-01', 'ORD-02', 'ORD-03', 'ORD-04', 'ORD-05'], $page1->result->rows->pluck('order_number')->all());

        $page2 = $engine->execute($baseTable, $cursorConfig, new TableQueryState(cursor: $page1->result->nextCursor, perPage: 5, sort: [new SortClause('order_number', 'asc')]), $request);
        $this->assertSame(['ORD-06', 'ORD-07', 'ORD-08', 'ORD-09', 'ORD-10'], $page2->result->rows->pluck('order_number')->all());
        $this->assertTrue($page2->result->hasPrevious);
        $this->assertNotNull($page2->result->prevCursor);

        // LoadMore with includeCursorTotal(true).
        $loadMoreConfig = TableConfig::make()->paginationMode(PaginationMode::LoadMore)->includeCursorTotal()->perPageOptions([5])->defaultPerPage(5);
        $loadMore = $engine->execute($baseTable, $loadMoreConfig, new TableQueryState(perPage: 5, sort: [new SortClause('order_number', 'asc')]), $request);
        $this->assertSame(PaginationMode::LoadMore, $loadMore->result->mode);
        $this->assertSame(15, $loadMore->result->total);

        // Offset sorting on CountColumn & SumColumn.
        $firstOrder = Order::firstOrFail();
        OrderItem::create(['order_id' => $firstOrder->id, 'sku' => 'X', 'qty' => 1]);
        Payment::create(['order_id' => $firstOrder->id, 'amount_cents' => 9999]);

        $aggTable = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    CountColumn::make('items_count')->relation('items')->sortable(),
                    SumColumn::make('paid_cents')->relation('payments', 'amount_cents')->sortable(),
                ];
            }
        };
        $aggRes = $engine->execute($aggTable, $aggTable->resolveConfig(), new TableQueryState(
            perPage: 5,
            sort: [new SortClause('paid_cents', 'desc')],
        ), $request);
        $this->assertSame($firstOrder->id, $aggRes->result->rows->first()?->id);
    }

    private function assertPortableNullsSql(string $driver, string $expectedSqlFragment): void
    {
        if ($driver === 'pgsql') {
            $conn = Mockery::mock(PostgresConnection::class)->makePartial();
            $grammar = new PostgresGrammar($conn);
        } else {
            $conn = Mockery::mock(MySqlConnection::class)->makePartial();
            $grammar = new MySqlGrammar($conn);
        }

        $conn->shouldReceive('getDriverName')->andReturn($driver);
        $conn->shouldReceive('getQueryGrammar')->andReturn($grammar);

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('shipped_at')->sortable()->nulls(NullsPosition::Last),
                ];
            }
        };

        $query = $table->query();
        $query->getQuery()->connection = $conn;
        $query->getQuery()->grammar = $grammar;

        SqlQueryHelpers::applyPortableRawNullsSort(
            $query,
            $grammar->wrap('orders.shipped_at'),
            'desc',
            NullsPosition::Last,
        );

        $this->assertStringContainsString($expectedSqlFragment, $query->toSql());
    }

    public function test_cached_count_keys_are_scoped_by_tenant_actor_scope_token_and_parents(): void
    {
        Cache::flush();

        $teamA = Team::create(['name' => 'Team A', 'slug' => 'team-a']);
        $teamB = Team::create(['name' => 'Team B', 'slug' => 'team-b']);
        Order::create(['team_id' => $teamA->id, 'order_number' => 'ORD-TA-1']);
        Order::create(['team_id' => $teamB->id, 'order_number' => 'ORD-TB-1']);
        Order::create(['team_id' => $teamB->id, 'order_number' => 'ORD-TB-2']);

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                $team = $this->context()->parent('team');

                return Order::query()->when($team instanceof Team, static fn (Builder $q) => $q->where('team_id', $team->id));
            }

            public function columns(): array
            {
                return [TextColumn::make('order_number')];
            }

            public function configure(TableConfig $config): void
            {
                $config->countStrategy(CountStrategy::Cached, cacheTtl: 60);
            }
        };

        $engine = $this->app->make(TableQueryEngine::class);
        $state = new TableQueryState(page: 1, perPage: 10);

        // 1. Different parent context + scopeToken -> distinct cached count.
        $reqUser1 = Request::create('/orders');
        $reqUser1->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 1]));

        $tableA = $table->withContext(
            $table->context()->withBoundParent($table, $teamA)->withScope('tb_sc_team_a', $table::class, null, []),
        );
        $tableB = $table->withContext(
            $table->context()->withBoundParent($table, $teamB)->withScope('tb_sc_team_b', $table::class, null, []),
        );

        $this->assertSame(1, $engine->execute($tableA, $tableA->resolveConfig(), $state, $reqUser1)->result->total);
        $this->assertSame(2, $engine->execute($tableB, $tableB->resolveConfig(), $state, $reqUser1)->result->total);

        // 2. Different actor -> distinct cached count (never serves user1's cached count after DB change).
        Order::create(['team_id' => $teamA->id, 'order_number' => 'ORD-TA-2']);
        $reqUser2 = Request::create('/orders');
        $reqUser2->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 2]));

        $this->assertSame(1, $engine->execute($tableA, $tableA->resolveConfig(), $state, $reqUser1)->result->total);
        $this->assertSame(2, $engine->execute($tableA, $tableA->resolveConfig(), $state, $reqUser2)->result->total);

        // 3. Different tenant scope -> distinct cached count.
        $activeTenant = 'tenant-1';
        config()->set('tabula.preferences.drivers.database.scope_resolver', static function () use (&$activeTenant): string {
            return $activeTenant;
        });

        $this->assertSame(2, $engine->execute($tableA, $tableA->resolveConfig(), $state, $reqUser1)->result->total);
        Order::create(['team_id' => $teamA->id, 'order_number' => 'ORD-TA-3']);
        $activeTenant = 'tenant-2';
        $this->assertSame(3, $engine->execute($tableA, $tableA->resolveConfig(), $state, $reqUser1)->result->total);
    }
}

<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tabula\AbstractTable;
use Tabula\Columns\TextColumn;
use Tabula\Contracts\DataSource;
use Tabula\DataSources\QueryBuilderDataSource;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Tabs\TabCountResolver;
use Tabula\Tabs\TableTab;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

enum Spec03TabStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
}

final class QueryBuilderTabCountsBatchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();

        Schema::table('orders', static function (Blueprint $table): void {
            $table->string('nullable_status')->nullable();
        });
    }

    protected function tearDown(): void
    {
        DB::disableQueryLog();
        DB::flushQueryLog();

        parent::tearDown();
    }

    public function test_six_status_tabs_plus_all_execute_one_sql_query_and_match_eloquent_tab_count_resolver(): void
    {
        DB::table('orders')->insert([
            ['order_number' => 'T1', 'status' => 'pending', 'nullable_status' => 'pending', 'is_priority' => 1, 'metadata' => json_encode(['tier' => 'gold'])],
            ['order_number' => 'T2', 'status' => 'pending', 'nullable_status' => 'pending', 'is_priority' => 0, 'metadata' => json_encode(['tier' => 'gold'])],
            ['order_number' => 'T3', 'status' => 'processing', 'nullable_status' => 'processing', 'is_priority' => 1, 'metadata' => json_encode(['tier' => 'silver'])],
            ['order_number' => 'T4', 'status' => 'completed', 'nullable_status' => 'completed', 'is_priority' => 0, 'metadata' => json_encode(['tier' => null])],
            ['order_number' => 'T5', 'status' => 'completed', 'nullable_status' => 'completed', 'is_priority' => 1, 'metadata' => null],
            ['order_number' => 'T6', 'status' => 'cancelled', 'nullable_status' => 'cancelled', 'is_priority' => 0, 'metadata' => json_encode(['tier' => 'gold'])],
            ['order_number' => 'T7', 'status' => 'pending', 'nullable_status' => null, 'is_priority' => 1, 'metadata' => json_encode(['tier' => 'bronze'])],
            ['order_number' => 'T8', 'status' => 'pending', 'nullable_status' => null, 'is_priority' => 0, 'metadata' => json_encode(['tier' => 'silver'])],
            ['order_number' => 'T9', 'status' => 'pending', 'nullable_status' => '', 'is_priority' => 0, 'metadata' => json_encode(['tier' => 'bronze'])],
        ]);

        $qbTable = new class extends AbstractTable
        {
            public function dataSource(): DataSource
            {
                return QueryBuilderDataSource::make(DB::table('orders'));
            }

            public function columns(): array
            {
                return [TextColumn::make('order_number')];
            }

            public function tabs(): array
            {
                return [
                    TableTab::make('all', 'All')->default(),
                    TableTab::make('pending', 'Pending')->matchesValue('nullable_status', Spec03TabStatus::Pending),
                    TableTab::make('processing', 'Processing')->matchesValue('nullable_status', Spec03TabStatus::Processing),
                    TableTab::make('completed', 'Completed')->matchesValue('nullable_status', 'completed'),
                    TableTab::make('cancelled', 'Cancelled')->matchesValue('nullable_status', 'cancelled'),
                    TableTab::make('refunded', 'Refunded')->matchesValue('nullable_status', 'refunded'),
                    TableTab::make('unassigned', 'Unassigned')->matchesValue('nullable_status', null),
                ];
            }
        };

        $eloquentTable = new class extends AbstractTable
        {
            public function query(): EloquentBuilder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [TextColumn::make('order_number')];
            }

            public function tabs(): array
            {
                return [
                    TableTab::make('all', 'All')->default()->withCounts(true),
                    TableTab::make('pending', 'Pending')->matchesValue('nullable_status', Spec03TabStatus::Pending),
                    TableTab::make('processing', 'Processing')->matchesValue('nullable_status', Spec03TabStatus::Processing),
                    TableTab::make('completed', 'Completed')->matchesValue('nullable_status', 'completed'),
                    TableTab::make('cancelled', 'Cancelled')->matchesValue('nullable_status', 'cancelled'),
                    TableTab::make('refunded', 'Refunded')->matchesValue('nullable_status', 'refunded'),
                    TableTab::make('unassigned', 'Unassigned')->matchesValue('nullable_status', null),
                ];
            }
        };

        $engine = $this->app->make(TableQueryEngine::class);
        $request = Request::create('/orders');

        $qbCtx = new TableQueryContext($qbTable, $qbTable->resolveConfig(), new TableQueryState, $request, $qbTable->columns(), []);

        DB::enableQueryLog();
        DB::flushQueryLog();
        $qbCounts = $qbTable->dataSource()->tabCounts($qbCtx, $qbTable->tabs());
        $qbQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(1, $qbQueries);

        $eloquentCtx = new TableQueryContext($eloquentTable, $eloquentTable->resolveConfig(), new TableQueryState, $request, $eloquentTable->columns(), []);
        $eloquentCounts = (new TabCountResolver)->resolve($engine, $eloquentCtx, $eloquentTable->tabs());

        $this->assertSame([
            'all' => 9,
            'pending' => 2,
            'processing' => 1,
            'completed' => 2,
            'cancelled' => 1,
            'refunded' => 0,
            'unassigned' => 2,
        ], $qbCounts);

        foreach ($qbCounts as $key => $count) {
            $this->assertSame($eloquentCounts[$key] ?? null, $count);
        }

        $this->assertCount(count($eloquentCounts), $qbCounts);
    }

    public function test_batches_booleans_json_paths_empty_strings_closure_tabs_and_grouped_base_fallbacks(): void
    {
        DB::table('orders')->insert([
            ['order_number' => 'B1', 'status' => 'paid', 'nullable_status' => '', 'is_priority' => 1, 'metadata' => json_encode(['tier' => 'gold'])],
            ['order_number' => 'B2', 'status' => 'paid', 'nullable_status' => null, 'is_priority' => 0, 'metadata' => json_encode(['tier' => null])],
            ['order_number' => 'B3', 'status' => 'paid', 'nullable_status' => 'paid', 'is_priority' => 1, 'metadata' => null],
        ]);

        $table = new class extends AbstractTable
        {
            public function dataSource(): DataSource
            {
                return QueryBuilderDataSource::make(DB::table('orders'));
            }

            public function columns(): array
            {
                return [TextColumn::make('order_number')];
            }

            public function tabs(): array
            {
                return [
                    TableTab::make('all', 'All'),
                    TableTab::make('empty_status', 'Empty')->matchesValue('nullable_status', ''),
                    TableTab::make('null_status', 'Null')->matchesValue('nullable_status', null),
                    TableTab::make('priority', 'Priority')->matchesValue('is_priority', true),
                    TableTab::make('standard', 'Standard')->matchesValue('is_priority', false),
                    TableTab::make('tier_gold', 'Gold')->matchesValue('metadata->tier', 'gold'),
                    TableTab::make('tier_none', 'No Tier')->matchesValue('metadata->tier', null),
                    TableTab::make('custom_b', 'Custom')->query(static fn ($q) => $q->where('order_number', 'like', 'B%')),
                ];
            }
        };

        $engine = $this->app->make(TableQueryEngine::class);
        $request = Request::create('/orders');
        $ctx = new TableQueryContext($table, $table->resolveConfig(), new TableQueryState, $request, $table->columns(), []);

        // 3 distinct match columns (nullable_status, is_priority, metadata->tier) + 1 closure tab = 4 queries, 0 extra for 'all'.
        DB::enableQueryLog();
        DB::flushQueryLog();
        $counts = $table->dataSource()->tabCounts($ctx, $table->tabs());
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(4, $queries);
        $this->assertSame([
            'all' => 3,
            'empty_status' => 1,
            'null_status' => 1,
            'priority' => 2,
            'standard' => 1,
            'tier_gold' => 1,
            'tier_none' => 2,
            'custom_b' => 3,
        ], $counts);

        // Verify clicking a JSON-path null tab filters rows accurately (IS NULL, not = NULL).
        $nullTierExec = $engine->execute(
            $table,
            $table->resolveConfig(),
            new TableQueryState(tab: 'tier_none'),
            $request,
        );
        $this->assertSame(2, $nullTierExec->result->total);
        $this->assertSame(['B2', 'B3'], $nullTierExec->result->rows->pluck('order_number')->all());

        // Distinct/grouped base queries fall back cleanly to individual COUNT(*) queries.
        $distinctDs = QueryBuilderDataSource::make(DB::table('orders')->select('nullable_status')->distinct());
        $distinctCounts = $distinctDs->tabCounts($ctx, [
            TableTab::make('all', 'All'),
            TableTab::make('paid', 'Paid')->matchesValue('nullable_status', 'paid'),
            TableTab::make('null_status', 'Null')->matchesValue('nullable_status', null),
        ]);
        $this->assertSame(['all' => 3, 'paid' => 1, 'null_status' => 1], $distinctCounts);
    }
}

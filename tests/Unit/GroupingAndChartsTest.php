<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use Illuminate\Database\Query\Processors\PostgresProcessor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tabula\AbstractTable;
use Tabula\Charts\ChartDataResolver;
use Tabula\Charts\ChartSeries;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Enums\Aggregate;
use Tabula\Enums\ChartType;
use Tabula\Enums\DateBucket;
use Tabula\Filters\SelectFilter;
use Tabula\Grouping\GroupSummaryResolver;
use Tabula\Grouping\RowGroup;
use Tabula\Query\SqlSummaryCompiler;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableRequestValidator;
use Tabula\Summaries\Average;
use Tabula\Summaries\Sum;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

enum ChartOrderStatus: string
{
    case Pending = 'pending';
    case Completed = 'completed';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending Order',
            self::Completed => 'Completed Order',
        };
    }

    public function tone(): string
    {
        return match ($this) {
            self::Pending => 'warning',
            self::Completed => 'success',
        };
    }
}

final class GroupingAndChartsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_server_grouping_orders_rows_contiguously_and_computes_group_subtotals(): void
    {
        Order::create([
            'order_number' => 'ORD-1',
            'status' => 'pending',
            'amount_cents' => 1500,
            'ordered_at' => '2026-10-05 10:00:00',
        ]);
        Order::create([
            'order_number' => 'ORD-2',
            'status' => 'completed',
            'amount_cents' => 4000,
            'ordered_at' => '2026-10-18 10:00:00',
        ]);
        Order::create([
            'order_number' => 'ORD-3',
            'status' => 'pending',
            'amount_cents' => 2500,
            'ordered_at' => '2026-11-02 10:00:00',
        ]);

        $table = new AnalyticsTestOrdersTable;
        $config = $table->resolveConfig();
        $validator = $this->app->make(TableRequestValidator::class);
        $engine = $this->app->make(TableQueryEngine::class);

        // Default RowGroup('status')->default() activates automatically and orders groups ahead of sort.
        $req = Request::create('/analytics', 'GET', [
            'sort' => 'order_number',
            'direction' => 'desc',
        ]);
        $state = $validator->validate($table, $config, $req);
        $this->assertSame('status', $state->groupBy);

        $exec = $engine->execute($table, $config, $state, $req);

        // Groups ordered ASC ('completed' first, then 'pending'), rows within group sorted DESC by order_number.
        $orderNumbers = $exec->result->rows->pluck('order_number')->all();
        $this->assertSame(['ORD-2', 'ORD-3', 'ORD-1'], $orderNumbers);

        $this->assertCount(2, $exec->groups);
        $this->assertSame('completed', $exec->groups[0]['key']);
        $this->assertSame(1, $exec->groups[0]['count']);
        $this->assertSame(4000, $exec->groups[0]['summaries']['amount_cents'][0]['value']);
        $this->assertSame(4000, $exec->groups[0]['subtotals']['amount_cents']);

        $this->assertSame('pending', $exec->groups[1]['key']);
        $this->assertSame(2, $exec->groups[1]['count']);
        $this->assertSame(4000, $exec->groups[1]['summaries']['amount_cents'][0]['value']);
        $this->assertSame(2000.0, (float) $exec->groups[1]['summaries']['amount_cents'][1]['value']);

        // DateBucket grouping by Month respects active filters.
        $monthReq = Request::create('/analytics', 'GET', [
            'group_by' => 'ordered_at',
            'filters' => ['status' => 'pending'],
        ]);
        $monthState = $validator->validate($table, $config, $monthReq);
        $monthExec = $engine->execute($table, $config, $monthState, $monthReq);

        $this->assertCount(2, $monthExec->groups);
        $this->assertSame('2026-10', $monthExec->groups[0]['key']);
        $this->assertSame('Oct 2026', $monthExec->groups[0]['label']);
        $this->assertSame(1500, $monthExec->groups[0]['subtotals']['amount_cents']);
        $this->assertSame('2026-11', $monthExec->groups[1]['key']);
        $this->assertSame(2500, $monthExec->groups[1]['subtotals']['amount_cents']);

        // Explicitly passing empty ?group_by= clears the default grouping cleanly.
        $ungroupedReq = Request::create('/analytics', 'GET', ['group_by' => '']);
        $ungroupedState = $validator->validate($table, $config, $ungroupedReq);
        $this->assertNull($ungroupedState->groupBy);
        $ungroupedExec = $engine->execute($table, $config, $ungroupedState, $ungroupedReq);
        $this->assertSame([], $ungroupedExec->groups);

        // Unauthorized group_by fails validation with 422.
        $this->expectException(ValidationException::class);
        $validator->validate($table, $config, Request::create('/analytics', 'GET', ['group_by' => 'secret_group']));
    }

    public function test_charts_compute_only_when_requested_and_respect_max_buckets(): void
    {
        Order::create(['order_number' => 'ORD-1', 'status' => 'pending', 'amount_cents' => 1000, 'ordered_at' => '2026-10-01 12:00:00']);
        Order::create(['order_number' => 'ORD-2', 'status' => 'pending', 'amount_cents' => 2000, 'ordered_at' => '2026-10-02 12:00:00']);
        Order::create(['order_number' => 'ORD-3', 'status' => 'completed', 'amount_cents' => 5000, 'ordered_at' => '2026-10-03 12:00:00']);

        $table = new AnalyticsTestOrdersTable;
        $config = $table->resolveConfig();
        $validator = $this->app->make(TableRequestValidator::class);
        $engine = $this->app->make(TableQueryEngine::class);
        $serializer = $this->app->make(TablePayloadSerializer::class);

        // Default GET request without include[]=charts computes zero charts and zero chart SQL queries.
        $plainReq = Request::create('/analytics', 'GET');
        $plainState = $validator->validate($table, $config, $plainReq);
        $plainExec = $engine->execute($table, $config, $plainState, $plainReq);
        $this->assertSame([], $plainExec->charts);

        $serializedNoCharts = $serializer->serialize($table, $config, $plainState, $plainExec, $plainReq);
        $this->assertTrue($serializedNoCharts['schema']['charts_enabled']);
        $this->assertSame([], $serializedNoCharts['charts']);

        // include[]=charts computes all authorized charts with money meta and enum tones.
        config()->set('tabula.charts.max_buckets', 2);
        DB::enableQueryLog();
        DB::flushQueryLog();

        $chartReq = Request::create('/analytics', 'GET', ['include' => ['charts']]);
        $chartState = $validator->validate($table, $config, $chartReq);
        $chartExec = $engine->execute($table, $config, $chartState, $chartReq);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertNotEmpty($queries);
        $this->assertArrayHasKey('revenue_over_time', $chartExec->charts);
        $this->assertArrayHasKey('by_status', $chartExec->charts);
        $this->assertArrayNotHasKey('secret_chart', $chartExec->charts);

        $rev = $chartExec->charts['revenue_over_time'];
        $this->assertSame('bar', $rev['type']);
        // Bounded by tabula.charts.max_buckets = 2!
        $this->assertCount(2, $rev['labels']);
        $this->assertSame([1000, 2000], $rev['values']);
        $this->assertSame('money', $rev['meta']['format']);
        $this->assertSame('USD', $rev['meta']['currency']);
        $this->assertSame(2, $rev['meta']['exponent']);

        $donut = $chartExec->charts['by_status'];
        $this->assertSame('donut', $donut['type']);
        $this->assertSame(['Pending Order', 'Completed Order'], $donut['labels']);
        $this->assertSame([2, 1], $donut['values']);
        $this->assertSame(['warning', 'success'], $donut['tones']);
    }

    public function test_date_bucket_with_json_path_casts_timestamp_on_pgsql_and_runs_on_query_builder(): void
    {
        Order::create([
            'order_number' => 'JSON-DATE-1',
            'status' => 'paid',
            'amount_cents' => 1500,
            'metadata' => ['ordered_at' => '2026-11-10 09:00:00'],
        ]);
        Order::create([
            'order_number' => 'JSON-DATE-2',
            'status' => 'paid',
            'amount_cents' => 2500,
            'metadata' => ['ordered_at' => '2026-12-05 14:30:00'],
        ]);

        // 1. Verify GroupSummaryResolver and ChartDataResolver execute DateBucket + jsonPath on QueryBuilder (SQLite).
        $groupResolver = new GroupSummaryResolver;
        $jsonGroup = RowGroup::date('ordered_month', 'Ordered Month', DateBucket::Month)->jsonPath('metadata->ordered_at');
        $groups = $groupResolver->resolveFromQueryBuilder(DB::table('orders'), $jsonGroup, []);
        $this->assertSame(['2026-11', '2026-12'], array_column($groups, 'key'));

        $chartResolver = new ChartDataResolver;
        $jsonSeries = ChartSeries::make('json_dates', 'JSON Dates')
            ->type(ChartType::Bar)
            ->groupByDate('ordered_at', DateBucket::Month)
            ->jsonPath('metadata->ordered_at')
            ->aggregate(Aggregate::Sum, 'amount_cents');
        $charts = $chartResolver->resolveFromQueryBuilder(DB::table('orders'), [$jsonSeries]);
        $this->assertSame([1500, 2500], $charts['json_dates']['values']);

        // 2. Verify PostgreSQL SQL emission includes ::timestamp cast when DateBucket is paired with jsonPath.
        $pgsqlConn = new class(static fn () => null) extends Connection
        {
            public function getDriverName(): string
            {
                return 'pgsql';
            }
        };
        $pgsqlConn->setQueryGrammar(new PostgresGrammar($pgsqlConn));
        $pgsqlConn->setPostProcessor(new PostgresProcessor);

        $basePgsql = new QueryBuilder($pgsqlConn, $pgsqlConn->getQueryGrammar(), $pgsqlConn->getPostProcessor());
        $basePgsql->from('orders');

        $baseExpr = $groupResolver->resolveBaseGroupExpression($basePgsql, 'pgsql', $jsonGroup);
        $this->assertStringContainsString('::timestamp', $baseExpr);
        $this->assertStringContainsString('TO_CHAR(', $baseExpr);

        $eloquentOnPgsql = (new Order)->newEloquentBuilder($basePgsql)->setModel(new Order);
        $eloquentExpr = $groupResolver->resolveEloquentGroupExpression($eloquentOnPgsql, 'pgsql', $jsonGroup);
        $this->assertStringContainsString('::timestamp', $eloquentExpr);
        $this->assertStringContainsString('TO_CHAR(', $eloquentExpr);
    }

    public function test_sql_summary_compiler_and_unified_chart_group_resolvers_parity(): void
    {
        Order::create([
            'order_number' => 'PARITY-1',
            'status' => 'pending',
            'amount_cents' => 1500,
            'ordered_at' => '2026-10-05 10:00:00',
        ]);
        Order::create([
            'order_number' => 'PARITY-2',
            'status' => 'pending',
            'amount_cents' => 2500,
            'ordered_at' => '2026-10-06 10:00:00',
        ]);
        Order::create([
            'order_number' => 'PARITY-3',
            'status' => 'completed',
            'amount_cents' => 4000,
            'ordered_at' => '2026-11-02 10:00:00',
        ]);

        $eloquentQuery = Order::query();
        $qbQuery = DB::table('orders')->whereNull('deleted_at');

        // 1. SqlSummaryCompiler::executeDataSourceSummaries() parity
        $summarySpecs = [
            'amount_sum' => ['column' => 'amount_cents', 'aggregate' => 'sum'],
            'amount_avg' => ['column' => 'amount_cents', 'aggregate' => 'avg'],
            'rows_count' => ['column' => '*', 'aggregate' => 'count'],
        ];
        $this->assertSame(
            SqlSummaryCompiler::executeDataSourceSummaries($eloquentQuery, $summarySpecs),
            SqlSummaryCompiler::executeDataSourceSummaries($qbQuery, $summarySpecs),
        );

        // 2. Unified ChartDataResolver parity (resolveFromBuilder / Eloquent / QueryBuilder)
        $series = [
            ChartSeries::make('by_status', 'By Status')
                ->type(ChartType::Bar)
                ->groupByEnum('status', ChartOrderStatus::class)
                ->aggregate(Aggregate::Sum, 'amount_cents'),
        ];
        $chartResolver = new ChartDataResolver;
        $eloquentCharts = $chartResolver->resolveFromBuilder($eloquentQuery, $series);
        $qbCharts = $chartResolver->resolveFromBuilder($qbQuery, $series);
        $this->assertSame($eloquentCharts, $qbCharts);
        $this->assertSame($eloquentCharts, $chartResolver->resolveFromEloquentBuilder($eloquentQuery, $series));
        $this->assertSame($qbCharts, $chartResolver->resolveFromQueryBuilder($qbQuery, $series));
        $this->assertSame([4000, 4000], $eloquentCharts['by_status']['values']);

        // 3. Unified GroupSummaryResolver parity (resolveFromBuilder / Eloquent / QueryBuilder)
        $group = RowGroup::make('status', 'Status');
        $summaryColumns = [
            MoneyColumn::make('amount_cents', 'Amount')
                ->summarize([
                    Sum::make()->label('Total'),
                    Average::make()->label('Avg'),
                ]),
        ];
        $groupResolver = new GroupSummaryResolver;
        $eloquentGroups = $groupResolver->resolveFromBuilder($eloquentQuery, $group, $summaryColumns);
        $qbGroups = $groupResolver->resolveFromBuilder($qbQuery, $group, $summaryColumns);
        $this->assertSame($eloquentGroups, $qbGroups);
        $this->assertSame($eloquentGroups, $groupResolver->resolveFromEloquentBuilder($eloquentQuery, $group, $summaryColumns));
        $this->assertSame($qbGroups, $groupResolver->resolveFromQueryBuilder($qbQuery, $group, $summaryColumns));

        $this->assertSame(
            $groupResolver->resolveEloquentGroupExpression($eloquentQuery, 'pgsql', $group),
            $groupResolver->resolveGroupExpression($eloquentQuery, 'pgsql', $group),
        );
        $this->assertSame(
            $groupResolver->resolveBaseGroupExpression($qbQuery, 'pgsql', $group),
            $groupResolver->resolveGroupExpression($qbQuery, 'pgsql', $group),
        );
    }
}

final class AnalyticsTestOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->sortable(),
            TextColumn::make('status')->sortable(),
            MoneyColumn::make('amount_cents', 'Amount')
                ->sortable()
                ->summarize([
                    Sum::make()->label('Total'),
                    Average::make()->label('Avg'),
                ]),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status')->options(['pending' => 'Pending', 'completed' => 'Completed']),
        ];
    }

    public function groupByOptions(): array
    {
        return [
            RowGroup::make('status', 'Status')->default(),
            RowGroup::date('ordered_at', 'Order Month', DateBucket::Month),
            RowGroup::make('secret_group', 'Secret')->authorize(static fn (Request $req): bool => $req->boolean('allow_secret')),
        ];
    }

    public function charts(): array
    {
        return [
            ChartSeries::make('revenue_over_time', 'Revenue Trend')
                ->type(ChartType::Bar)
                ->groupByDate('ordered_at', DateBucket::Day)
                ->aggregate(Aggregate::Sum, 'amount_cents')
                ->formatAsMoney('USD'),
            ChartSeries::make('by_status', 'Orders by Status')
                ->type(ChartType::Donut)
                ->groupByEnum('status', ChartOrderStatus::class)
                ->aggregate(Aggregate::Count),
            ChartSeries::make('secret_chart', 'Secret Chart')
                ->groupBy('status')
                ->authorize(false),
        ];
    }
}

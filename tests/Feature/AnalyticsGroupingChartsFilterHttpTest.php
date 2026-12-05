<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tabula\AbstractTable;
use Tabula\Charts\ChartSeries;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Enums\Aggregate;
use Tabula\Enums\ChartType;
use Tabula\Enums\DateBucket;
use Tabula\Filters\QueryBuilderFilter;
use Tabula\Filters\RuleField;
use Tabula\Grouping\RowGroup;
use Tabula\Search\SearchConfig;
use Tabula\Summaries\Sum;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class AnalyticsGroupingChartsFilterHttpTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_http_endpoints_emit_grouping_metadata_gate_charts_via_include_and_validate_rules(): void
    {
        Order::create([
            'order_number' => 'ORD-HTTP-1',
            'status' => 'pending',
            'amount_cents' => 3000,
            'ordered_at' => '2026-11-10 08:00:00',
        ]);
        Order::create([
            'order_number' => 'ORD-HTTP-2',
            'status' => 'completed',
            'amount_cents' => 7000,
            'ordered_at' => '2026-11-11 08:00:00',
        ]);

        Route::table('/http-analytics', HttpAnalyticsOrdersTable::class)->name('http.analytics');

        // Default GET emits schema.group_by_options, charts_enabled, search.structured, but does NOT execute/emit charts.
        $res = $this->getJson('/http-analytics?group_by=status');
        $res->assertOk()
            ->assertJsonPath('schema.charts_enabled', true)
            ->assertJsonPath('schema.search.structured', true)
            ->assertJsonPath('schema.group_by_options.0.key', 'status')
            ->assertJsonPath('state.group_by', 'status')
            ->assertJsonCount(2, 'groups')
            ->assertJsonPath('charts', []);

        // Explicit include_charts=0 skips charts even if include[]=charts was somehow provided.
        $this->getJson('/http-analytics?include[]=charts&include_charts=0')
            ->assertOk()
            ->assertJsonPath('charts', []);

        // Query count verification: requesting include[]=charts executes chart aggregate query and populates series.
        DB::enableQueryLog();
        DB::flushQueryLog();
        $withCharts = $this->getJson('/http-analytics?include[]=charts&search=status:completed');
        $log = DB::getQueryLog();
        DB::disableQueryLog();

        $withCharts->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('charts.status_totals.labels.0', 'Completed')
            ->assertJsonPath('charts.status_totals.values.0', 7000);

        $this->assertNotEmpty($log);

        // Exchanging include=counts skips groups computation too.
        $withoutGroups = $this->getJson('/http-analytics?group_by=status&include=counts');
        $withoutGroups->assertOk()
            ->assertJsonPath('groups', []);

        // Invalid QueryBuilderFilter field returns 422.
        $this->getJson('/http-analytics?'.http_build_query([
            'filters' => [
                'rules' => [
                    'combinator' => 'and',
                    'rules' => [
                        ['field' => 'non_existent', 'operator' => 'equals', 'value' => 'abc'],
                    ],
                ],
            ],
        ]))->assertStatus(422)
            ->assertJsonValidationErrors(['filters.rules']);
    }
}

final class HttpAnalyticsOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return Order::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number')->searchable()->sortable(),
            TextColumn::make('status')->searchable()->sortable(),
            MoneyColumn::make('amount_cents', 'Amount')
                ->sortable()
                ->summarize([Sum::make()->label('Total')]),
        ];
    }

    public function filters(): array
    {
        return [
            QueryBuilderFilter::make('rules', 'Rules')
                ->maxDepth(2)
                ->maxRules(15)
                ->fields([
                    RuleField::text('order_number', 'Order #'),
                    RuleField::text('status', 'Status'),
                    RuleField::number('amount_cents', 'Amount'),
                ]),
        ];
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::auto()->structured(true);
    }

    public function groupByOptions(): array
    {
        return [
            RowGroup::make('status', 'Status'),
            RowGroup::date('ordered_at', 'Order Day', DateBucket::Day),
        ];
    }

    public function charts(): array
    {
        return [
            ChartSeries::make('status_totals', 'Amount by Status')
                ->type(ChartType::Bar)
                ->groupBy('status')
                ->aggregate(Aggregate::Sum, 'amount_cents')
                ->formatAsMoney('USD'),
        ];
    }
}

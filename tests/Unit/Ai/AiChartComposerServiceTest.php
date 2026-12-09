<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use Illuminate\Database\Query\Processors\PostgresProcessor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tabula\AbstractTable;
use Tabula\Ai\AiChartComposerService;
use Tabula\Ai\AiChartProposalValidator;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiSchemaSanitizer;
use Tabula\Charts\ChartDataResolver;
use Tabula\Charts\ChartSeries;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\ComputedColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\EnumColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\DataSources\CollectionDataSource;
use Tabula\DataSources\QueryBuilderDataSource;
use Tabula\Enums\Aggregate;
use Tabula\Enums\ChartType;
use Tabula\Enums\DateBucket;
use Tabula\Filters\SelectFilter;
use Tabula\Grouping\RowGroup;
use Tabula\Query\TableQueryState;
use Tabula\Tabs\TableTab;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

enum ServiceOrderStatus: string
{
    case Pending = 'pending';
    case Paid = 'paid';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending Order',
            self::Paid => 'Paid Order',
            self::Cancelled => 'Cancelled Order',
        };
    }

    public function tone(): string
    {
        return match ($this) {
            self::Pending => 'warning',
            self::Paid => 'success',
            self::Cancelled => 'danger',
        };
    }
}

final class AiChartComposerServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
        AiSchemaSanitizer::flushRequestCache();
    }

    private function seedOrders(): void
    {
        Order::create([
            'order_number' => 'O-1',
            'status' => 'paid',
            'amount_cents' => 5000,
            'currency' => 'USD',
            'ordered_at' => '2026-08-10 10:00:00',
            'metadata' => ['region' => 'na'],
        ]);
        Order::create([
            'order_number' => 'O-2',
            'status' => 'paid',
            'amount_cents' => 3000,
            'currency' => 'USD',
            'ordered_at' => '2026-09-12 10:00:00',
            'metadata' => ['region' => 'emea'],
        ]);
        Order::create([
            'order_number' => 'O-3',
            'status' => 'pending',
            'amount_cents' => 2000,
            'currency' => 'USD',
            'ordered_at' => '2026-09-20 10:00:00',
            'metadata' => ['region' => 'apac'],
        ]);
        Order::create([
            'order_number' => 'O-4',
            'status' => 'cancelled',
            'amount_cents' => 1000,
            'currency' => 'USD',
            'ordered_at' => '2026-10-01 10:00:00',
            'metadata' => ['region' => 'latam'],
        ]);
        Order::create([
            'order_number' => 'O-5',
            'status' => 'paid',
            'amount_cents' => 4000,
            'currency' => 'USD',
            'ordered_at' => '2026-10-15 10:00:00',
            'metadata' => ['region' => 'mena'],
        ]);
    }

    public function test_resolves_sum_rollup_avg_no_other_date_bucket_enum_tones_and_scopes(): void
    {
        $this->seedOrders();

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query()->where('order_number', '<>', 'O-5'); // exclude O-5 in base scope!
            }

            public function columns(): array
            {
                return [
                    EnumColumn::make('status')->enum(ServiceOrderStatus::class),
                    MoneyColumn::make('amount_cents', 'Revenue')->currencyColumn('currency'),
                    DateColumn::make('ordered_at'),
                    TextColumn::make('region')->jsonPath('metadata->region'),
                    ComputedColumn::make('doubled_cents', 'Doubled')->selectRaw('amount_cents * 2 as doubled_cents'),
                ];
            }

            public function filters(): array
            {
                return [
                    SelectFilter::make('currency')->options(['USD' => 'USD', 'EUR' => 'EUR']),
                ];
            }

            public function tabs(): array
            {
                return [
                    TableTab::make('all', 'All'),
                    TableTab::make('paid', 'Paid')->matchesValue('status', 'paid'),
                ];
            }
        };

        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()->query(true)->chartComposer(true)->maxChartBuckets(2);
        $request = Request::create('/orders');
        $schema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, $request);

        $validator = new AiChartProposalValidator;
        $service = new AiChartComposerService;

        // 1. Top-2 SUM(amount_cents) by metadata->region with include_other=true -> exact "Other" remainder.
        $dropped = [];
        $amb = [];
        $sumSpec = $validator->validate($schema, [
            'chart_type' => 'bar',
            'title' => 'Revenue by Region',
            'x_column' => 'region',
            'aggregate' => 'sum',
            'metric_column' => 'amount_cents',
            'limit' => 2,
            'include_other' => true,
        ], $dropped, $amb);
        $this->assertNotNull($sumSpec);

        $sumResult = $service->resolve($table, $config, $aiConfig, $schema, $sumSpec, new TableQueryState, $request);
        $this->assertSame('single', $sumResult->currencyStatus);
        $this->assertNull($sumResult->currencyWarning);
        $this->assertTrue($sumResult->truncated);
        $this->assertSame(4, $sumResult->basedOnRowCount);
        $this->assertNotNull($sumResult->series);
        $this->assertSame(['Na', 'Emea', 'Other'], $sumResult->series['labels']);
        $this->assertSame([5000, 3000, 3000], $sumResult->series['values']); // 2000 + 1000 = 3000
        $this->assertSame('__tabula_other__', $sumResult->series['points'][2]['key']);
        $this->assertSame('USD', $sumResult->series['meta']['currency']);
        $this->assertTrue($sumResult->series['meta']['in_cents']);
        $this->assertTrue($sumResult->series['meta']['composed_by_ai']);

        // 2. AVG(amount_cents) by Enum status with limit 2 -> truncated=true, NO "Other" bucket, inherits enum labels & tones!
        $avgSpec = $validator->validate($schema, [
            'chart_type' => 'bar',
            'title' => 'Average Order by Status',
            'x_column' => 'status',
            'aggregate' => 'avg',
            'metric_column' => 'amount_cents',
            'limit' => 2,
            'include_other' => true,
        ], $dropped, $amb);
        $this->assertNotNull($avgSpec);
        $this->assertFalse($avgSpec->includeOther);

        $avgResult = $service->resolve($table, $config, $aiConfig, $schema, $avgSpec, new TableQueryState, $request);
        $this->assertTrue($avgResult->truncated);
        $this->assertNotNull($avgResult->series);
        $this->assertCount(2, $avgResult->series['points']);
        $this->assertSame(['Paid Order', 'Pending Order'], $avgResult->series['labels']);
        $this->assertSame([4000, 2000], $avgResult->series['values']);
        $this->assertSame(['success', 'warning'], $avgResult->series['tones']);
        $this->assertArrayNotHasKey('__tabula_other__', array_column($avgResult->series['points'], null, 'key'));

        // 3. DateBucket::Month chronological count + active tab filter ('paid').
        $dateSpec = $validator->validate($schema, [
            'chart_type' => 'line',
            'title' => 'Monthly Paid Orders',
            'x_column' => 'ordered_at',
            'date_bucket' => 'month',
            'aggregate' => 'count',
            'limit' => 10,
        ], $dropped, $amb);
        $this->assertNotNull($dateSpec);

        $dateResult = $service->resolve($table, $config, $aiConfig, $schema, $dateSpec, new TableQueryState(tab: 'paid'), $request);
        $this->assertSame('not_applicable', $dateResult->currencyStatus);
        $this->assertSame(2, $dateResult->basedOnRowCount);
        $this->assertSame(['Aug 2026', 'Sep 2026'], $dateResult->series['labels']);
        $this->assertSame([1, 1], $dateResult->series['values']);

        // 4. ComputedColumn::selectRaw() metric works seamlessly.
        $computedSpec = $validator->validate($schema, [
            'chart_type' => 'bar',
            'x_column' => 'status',
            'aggregate' => 'sum',
            'metric_column' => 'doubled_cents',
        ], $dropped, $amb);
        $this->assertNotNull($computedSpec);
        $computedResult = $service->resolve($table, $config, $aiConfig, $schema, $computedSpec, new TableQueryState(tab: 'paid'), $request);
        $this->assertSame([16000], $computedResult->series['values']);
    }

    public function test_multi_currency_safety_matrix_and_collection_query_builder_parity(): void
    {
        Order::create(['order_number' => 'MC-1', 'status' => 'paid', 'amount_cents' => 5000, 'currency' => 'USD', 'metadata' => ['region' => 'na']]);
        Order::create(['order_number' => 'MC-2', 'status' => 'pending', 'amount_cents' => 1000, 'currency' => 'USD', 'metadata' => ['region' => 'emea']]);
        Order::create(['order_number' => 'MC-3', 'status' => 'paid', 'amount_cents' => 3000, 'currency' => 'EUR', 'metadata' => ['region' => 'emea']]);
        Order::create(['order_number' => 'MC-4', 'status' => 'pending', 'amount_cents' => 2000, 'currency' => 'EUR', 'metadata' => ['region' => 'na']]);

        $eloquentTable = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('status'),
                    TextColumn::make('currency'),
                    MoneyColumn::make('amount_cents', 'Revenue')->currencyColumn('currency'),
                    TextColumn::make('region')->jsonPath('metadata->region'),
                ];
            }

            public function filters(): array
            {
                return [
                    SelectFilter::make('currency')->options(['USD' => 'USD', 'EUR' => 'EUR']),
                ];
            }
        };

        $collectionRows = Order::all()->map(static fn (Order $o): array => [
            'id' => $o->id,
            'order_number' => $o->order_number,
            'status' => $o->status,
            'amount_cents' => $o->amount_cents,
            'currency' => $o->currency,
            'region' => $o->metadata['region'] ?? null,
        ])->all();

        $collectionTable = new class($collectionRows) extends AbstractTable
        {
            /** @param list<array<string, mixed>> $rows */
            public function __construct(private readonly array $rows) {}

            public function dataSource(): CollectionDataSource
            {
                return CollectionDataSource::make($this->rows);
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('status'),
                    TextColumn::make('currency'),
                    MoneyColumn::make('amount_cents', 'Revenue')->currencyColumn('currency'),
                    TextColumn::make('region'),
                ];
            }

            public function filters(): array
            {
                return [
                    SelectFilter::make('currency')->options(['USD' => 'USD', 'EUR' => 'EUR']),
                ];
            }
        };

        $qbTable = new class extends AbstractTable
        {
            public function dataSource(): QueryBuilderDataSource
            {
                return QueryBuilderDataSource::make(static fn (): QueryBuilder => DB::table('orders'));
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('status'),
                    TextColumn::make('currency'),
                    MoneyColumn::make('amount_cents', 'Revenue')->currencyColumn('currency'),
                    TextColumn::make('region')->jsonPath('metadata->region'),
                ];
            }

            public function filters(): array
            {
                return [
                    SelectFilter::make('currency')->options(['USD' => 'USD', 'EUR' => 'EUR']),
                ];
            }
        };

        $aiSplit = AiConfig::make()->query(true)->chartComposer(true)->multiCurrencyChartPolicy('split');
        $aiStrict = AiConfig::make()->query(true)->chartComposer(true)->multiCurrencyChartPolicy('require_filter');
        $request = Request::create('/orders');
        $sanitizer = new AiSchemaSanitizer;
        $validator = new AiChartProposalValidator;
        $service = new AiChartComposerService;
        $dropped = [];
        $amb = [];

        foreach ([$eloquentTable, $collectionTable, $qbTable] as $table) {
            $config = $table->resolveConfig();
            $schema = $sanitizer->buildSchema($table, $config, $aiSplit, $request);

            // A. Bar SUM(amount_cents) by region with mixed USD+EUR -> auto-splits into USD & EUR series.
            $barSpec = $validator->validate($schema, [
                'chart_type' => 'bar',
                'title' => 'Revenue by Region',
                'x_column' => 'region',
                'aggregate' => 'sum',
                'metric_column' => 'amount_cents',
            ], $dropped, $amb);
            $this->assertNotNull($barSpec);

            $splitRes = $service->resolve($table, $config, $aiSplit, $schema, $barSpec, new TableQueryState, $request);
            $this->assertSame('split', $splitRes->currencyStatus);
            $this->assertNull($splitRes->series);
            $this->assertCount(2, $splitRes->multiSeries);
            $this->assertNotNull($splitRes->currencyWarning);
            $this->assertSame('mixed_currencies_split', $splitRes->currencyWarning->code);
            $this->assertSame(['EUR', 'USD'], $splitRes->currencyWarning->detectedCurrencies);
            $this->assertSame('currency', $splitRes->currencyWarning->currencyFilterKey);

            // Under require_filter policy, same bar chart is blocked!
            $blockedBar = $service->resolve($table, $config, $aiStrict, $schema, $barSpec, new TableQueryState, $request);
            $this->assertSame('blocked', $blockedBar->currencyStatus);
            $this->assertNull($blockedBar->series);
            $this->assertSame('mixed_currencies_blocked', $blockedBar->currencyWarning?->code);

            // B. Pie/Donut with mixed USD+EUR -> blocked under split policy too.
            $pieSpec = $validator->validate($schema, [
                'chart_type' => 'pie',
                'x_column' => 'status',
                'aggregate' => 'sum',
                'metric_column' => 'amount_cents',
            ], $dropped, $amb);
            $this->assertNotNull($pieSpec);

            $blockedPie = $service->resolve($table, $config, $aiSplit, $schema, $pieSpec, new TableQueryState, $request);
            $this->assertSame('blocked', $blockedPie->currencyStatus);
            $this->assertNull($blockedPie->series);
            $this->assertSame('mixed_currencies_blocked', $blockedPie->currencyWarning?->code);

            // Filtering to EUR resolves single-currency pie cleanly with pie_style=true!
            $singlePie = $service->resolve($table, $config, $aiSplit, $schema, $pieSpec, new TableQueryState(filters: ['currency' => 'EUR']), $request);
            $this->assertSame('single', $singlePie->currencyStatus);
            $this->assertNull($singlePie->currencyWarning);
            $this->assertSame('EUR', $singlePie->series['meta']['currency']);
            $this->assertTrue($singlePie->series['meta']['pie_style']);
            $this->assertSame([3000, 2000], $singlePie->series['values']);

            // C. Grouping by x_column === 'currency' on bar -> per_bucket with per-point currency!
            $perBucketSpec = $validator->validate($schema, [
                'chart_type' => 'bar',
                'x_column' => 'currency',
                'aggregate' => 'sum',
                'metric_column' => 'amount_cents',
            ], $dropped, $amb);
            $this->assertNotNull($perBucketSpec);

            $perBucketRes = $service->resolve($table, $config, $aiSplit, $schema, $perBucketSpec, new TableQueryState, $request);
            $this->assertSame('per_bucket', $perBucketRes->currencyStatus);
            $this->assertSame('mixed_currencies_per_bucket', $perBucketRes->currencyWarning?->code);
            $this->assertSame('USD', $perBucketRes->series['points'][0]['currency']);
            $this->assertSame('EUR', $perBucketRes->series['points'][1]['currency']);
            $this->assertTrue($perBucketRes->series['meta']['in_cents']);

            // D. Explicit 2D series_column breakdown on Count(*) works identically across all 3 data sources!
            $seriesSpec = $validator->validate($schema, [
                'chart_type' => 'bar',
                'x_column' => 'region',
                'series_column' => 'status',
                'aggregate' => 'count',
            ], $dropped, $amb);
            $this->assertNotNull($seriesSpec);

            $seriesRes = $service->resolve($table, $config, $aiSplit, $schema, $seriesSpec, new TableQueryState, $request);
            $this->assertSame('not_applicable', $seriesRes->currencyStatus);
            $this->assertCount(2, $seriesRes->multiSeries);
            $this->assertSame(2, $seriesRes->bucketCount);
        }
    }

    public function test_enum_with_json_path_and_row_group_enum_resolve_sql_and_presentations(): void
    {
        Order::create([
            'order_number' => 'EJ-1',
            'status' => 'paid',
            'amount_cents' => 3000,
            'metadata' => ['stage' => 'paid', 'channel' => 'paid'],
        ]);
        Order::create([
            'order_number' => 'EJ-2',
            'status' => 'pending',
            'amount_cents' => 1500,
            'metadata' => ['stage' => 'pending', 'channel' => 'pending'],
        ]);

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    EnumColumn::make('meta_stage', 'Meta Stage')
                        ->jsonPath('metadata->stage')
                        ->enum(ServiceOrderStatus::class),
                    MoneyColumn::make('amount_cents', 'Revenue')->currencyColumn('currency'),
                ];
            }

            public function groupByOptions(): array
            {
                return [
                    RowGroup::make('group_status', 'Status Group', 'status')->enum(ServiceOrderStatus::class),
                    RowGroup::make('meta_channel_group', 'Channel Group')->jsonPath('metadata->channel')->enum(ServiceOrderStatus::class),
                ];
            }
        };

        $config = $table->resolveConfig();
        $aiConfig = AiConfig::make()->query(true)->chartComposer(true);
        $request = Request::create('/orders');
        $schema = (new AiSchemaSanitizer)->buildSchema($table, $config, $aiConfig, $request);
        $validator = new AiChartProposalValidator;
        $service = new AiChartComposerService;
        $dropped = [];
        $amb = [];

        // 1. EnumColumn paired with jsonPath must extract JSON path AND format enum labels/tones.
        $jsonEnumSpec = $validator->validate($schema, [
            'chart_type' => 'bar',
            'x_column' => 'meta_stage',
            'aggregate' => 'sum',
            'metric_column' => 'amount_cents',
        ], $dropped, $amb);
        $this->assertNotNull($jsonEnumSpec);

        $jsonEnumRes = $service->resolve($table, $config, $aiConfig, $schema, $jsonEnumSpec, new TableQueryState, $request);
        $this->assertNotNull($jsonEnumRes->series);
        $this->assertSame(['Paid Order', 'Pending Order'], $jsonEnumRes->series['labels']);
        $this->assertSame(['success', 'warning'], $jsonEnumRes->series['tones']);
        $this->assertSame([3000, 1500], $jsonEnumRes->series['values']);

        // 2. Unrepresented RowGroup with ->enum() uses RowGroup::getEnumClass() for labels and tones.
        $groupEnumSpec = $validator->validate($schema, [
            'chart_type' => 'bar',
            'x_column' => 'group_status',
            'aggregate' => 'count',
        ], $dropped, $amb);
        $this->assertNotNull($groupEnumSpec);

        $groupEnumRes = $service->resolve($table, $config, $aiConfig, $schema, $groupEnumSpec, new TableQueryState, $request);
        $this->assertNotNull($groupEnumRes->series);
        $this->assertSame(['Paid Order', 'Pending Order'], $groupEnumRes->series['labels']);
        $this->assertSame(['success', 'warning'], $groupEnumRes->series['tones']);
        $this->assertSame([1, 1], $groupEnumRes->series['values']);

        // 3. Unrepresented RowGroup with BOTH ->jsonPath() and ->enum() works as x_column and series_column.
        $groupJsonEnumSpec = $validator->validate($schema, [
            'chart_type' => 'bar',
            'x_column' => 'meta_channel_group',
            'series_column' => 'group_status',
            'aggregate' => 'count',
        ], $dropped, $amb);
        $this->assertNotNull($groupJsonEnumSpec);

        $groupJsonEnumRes = $service->resolve($table, $config, $aiConfig, $schema, $groupJsonEnumSpec, new TableQueryState, $request);
        $this->assertCount(2, $groupJsonEnumRes->multiSeries);
        $this->assertSame(['Paid Order', 'Pending Order'], $groupJsonEnumRes->multiSeries[0]['labels']);
        $this->assertSame(['Paid Order', 'Pending Order'], array_column($groupJsonEnumRes->multiSeries, 'label'));
    }

    public function test_boolean_dimensions_and_series_normalize_false_without_colliding_with_null(): void
    {
        // 1. ChartSeries::resolveBucketPresentation handles false/true/null explicitly.
        $boolSeries = ChartSeries::make('bool_test')->groupBy('is_priority');
        $this->assertSame(['label' => '0', 'tone' => null], $boolSeries->resolveBucketPresentation(false));
        $this->assertSame(['label' => '1', 'tone' => null], $boolSeries->resolveBucketPresentation(true));
        $this->assertSame(['label' => 'Unassigned', 'tone' => null], $boolSeries->resolveBucketPresentation(null));

        // 2. CollectionDataSource handles PHP bool false/true + null in 1D rollup and 2D multi-series.
        $rows = [
            ['id' => 1, 'status' => 'paid', 'is_priority' => true, 'flag' => false, 'amount' => 400],
            ['id' => 2, 'status' => 'paid', 'is_priority' => false, 'flag' => true, 'amount' => 300],
            ['id' => 3, 'status' => 'pending', 'is_priority' => false, 'flag' => false, 'amount' => 200],
            ['id' => 4, 'status' => 'pending', 'is_priority' => null, 'flag' => false, 'amount' => 100],
            ['id' => 5, 'status' => 'pending', 'is_priority' => null, 'flag' => null, 'amount' => 50],
        ];

        $collectionTable = new class($rows) extends AbstractTable
        {
            /** @param list<array<string, mixed>> $rows */
            public function __construct(private readonly array $rows) {}

            public function dataSource(): CollectionDataSource
            {
                return CollectionDataSource::make($this->rows);
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('status'),
                    BooleanColumn::make('is_priority', 'Priority'),
                    BooleanColumn::make('flag', 'Flag'),
                ];
            }
        };

        $config = $collectionTable->resolveConfig();
        $aiConfig = AiConfig::make()->query(true)->chartComposer(true);
        $request = Request::create('/orders');
        $schema = (new AiSchemaSanitizer)->buildSchema($collectionTable, $config, $aiConfig, $request);
        $validator = new AiChartProposalValidator;
        $service = new AiChartComposerService;
        $dropped = [];
        $amb = [];

        $xBoolSpec = $validator->validate($schema, [
            'chart_type' => 'bar',
            'x_column' => 'is_priority',
            'aggregate' => 'count',
        ], $dropped, $amb);
        $this->assertNotNull($xBoolSpec);

        $xBoolRes = $service->resolve($collectionTable, $config, $aiConfig, $schema, $xBoolSpec, new TableQueryState, $request);
        $this->assertNotNull($xBoolRes->series);
        $pointsByKey = array_column($xBoolRes->series['points'], null, 'key');
        $this->assertArrayHasKey('0', $pointsByKey);
        $this->assertArrayHasKey('1', $pointsByKey);
        $this->assertArrayHasKey('', $pointsByKey);
        $this->assertSame('0', $pointsByKey['0']['label']);
        $this->assertSame(2, $pointsByKey['0']['value']);
        $this->assertSame('1', $pointsByKey['1']['label']);
        $this->assertSame(1, $pointsByKey['1']['value']);
        $this->assertSame('Unassigned', $pointsByKey['']['label']);
        $this->assertSame(2, $pointsByKey['']['value']);

        $seriesBoolSpec = $validator->validate($schema, [
            'chart_type' => 'bar',
            'x_column' => 'is_priority',
            'series_column' => 'flag',
            'aggregate' => 'count',
        ], $dropped, $amb);
        $this->assertNotNull($seriesBoolSpec);

        $seriesBoolRes = $service->resolve($collectionTable, $config, $aiConfig, $schema, $seriesBoolSpec, new TableQueryState, $request);
        $this->assertCount(2, $seriesBoolRes->multiSeries);
        $seriesByKey = array_column($seriesBoolRes->multiSeries, null, 'key');
        $this->assertArrayHasKey($seriesBoolSpec->key.'__0', $seriesByKey);
        $this->assertArrayHasKey($seriesBoolSpec->key.'__1', $seriesByKey);
        $this->assertSame('0', $seriesByKey[$seriesBoolSpec->key.'__0']['label']);
        $this->assertSame('1', $seriesByKey[$seriesBoolSpec->key.'__1']['label']);

        $falsePoints = array_column($seriesByKey[$seriesBoolSpec->key.'__0']['points'], null, 'key');
        $this->assertSame(1, $falsePoints['0']['value']);
        $this->assertSame(1, $falsePoints['1']['value']);
        $this->assertSame(1, $falsePoints['']['value']);

        $truePoints = array_column($seriesByKey[$seriesBoolSpec->key.'__1']['points'], null, 'key');
        $this->assertSame(1, $truePoints['0']['value']);
        $this->assertSame(0, $truePoints['1']['value']);
        $this->assertSame(0, $truePoints['']['value']);

        // 3. Simulated Postgres PDO bool returns in ChartDataResolver::resolveWithRollup() and resolveMultiSeries(),
        // verifying '1'/'0' normalization without losing raw typed bool SQL bindings.
        $recordedBindings = [];
        $pgsqlConn = new class($recordedBindings) extends Connection
        {
            /** @param list<array{sql: string, bindings: array<mixed>}> $recorded */
            public function __construct(private array &$recorded)
            {
                parent::__construct(static fn () => null);
            }

            public function getDriverName(): string
            {
                return 'pgsql';
            }

            /**
             * @param  array<mixed>  $bindings
             * @param  array<mixed>  $fetchUsing
             * @return list<object>
             */
            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
            {
                $this->recorded[] = ['sql' => (string) $query, 'bindings' => $bindings];

                if (str_contains((string) $query, 'tabula_series_key') && str_contains((string) $query, 'tabula_series_mag')) {
                    return [
                        (object) ['tabula_series_key' => false, 'tabula_series_mag' => 5],
                        (object) ['tabula_series_key' => true, 'tabula_series_mag' => 2],
                    ];
                }

                if (str_contains((string) $query, 'tabula_chart_key') && str_contains((string) $query, 'tabula_series_key')) {
                    return [
                        (object) ['tabula_chart_key' => false, 'tabula_series_key' => false, 'tabula_chart_value' => 3],
                        (object) ['tabula_chart_key' => null, 'tabula_series_key' => false, 'tabula_chart_value' => 2],
                        (object) ['tabula_chart_key' => true, 'tabula_series_key' => true, 'tabula_chart_value' => 2],
                    ];
                }

                return [
                    (object) ['tabula_chart_key' => false, 'tabula_chart_value' => 3],
                    (object) ['tabula_chart_key' => true, 'tabula_chart_value' => 2],
                    (object) ['tabula_chart_key' => null, 'tabula_chart_value' => 2],
                ];
            }
        };
        $pgsqlConn->setQueryGrammar(new PostgresGrammar($pgsqlConn));
        $pgsqlConn->setPostProcessor(new PostgresProcessor);

        $pgQuery = (new QueryBuilder($pgsqlConn, $pgsqlConn->getQueryGrammar(), $pgsqlConn->getPostProcessor()))->from('orders');
        $resolver = new ChartDataResolver;

        $pgRollup = $resolver->resolveWithRollup(
            $pgQuery,
            ChartSeries::make('pg_bool')->groupBy('is_priority')->aggregate(Aggregate::Count),
            includeOther: false,
        );
        $pgRollupPoints = array_column($pgRollup['points'], null, 'key');
        $this->assertArrayHasKey('0', $pgRollupPoints);
        $this->assertArrayHasKey('1', $pgRollupPoints);
        $this->assertArrayHasKey('', $pgRollupPoints);
        $this->assertSame('0', $pgRollupPoints['0']['label']);
        $this->assertSame('Unassigned', $pgRollupPoints['']['label']);

        $recordedBindings = [];
        $pgMulti = $resolver->resolveMultiSeries(
            $pgQuery,
            ChartSeries::make('pg_multi')->type(ChartType::Bar)->groupBy('is_priority')->aggregate(Aggregate::Count),
            seriesColumn: 'flag',
        );
        $this->assertCount(2, $pgMulti['multi_series']);
        $pgMultiByKey = array_column($pgMulti['multi_series'], null, 'key');
        $this->assertArrayHasKey('pg_multi__0', $pgMultiByKey);
        $this->assertArrayHasKey('pg_multi__1', $pgMultiByKey);
        $this->assertSame('0', $pgMultiByKey['pg_multi__0']['label']);
        $this->assertSame('1', $pgMultiByKey['pg_multi__1']['label']);

        $pgFalsePoints = array_column($pgMultiByKey['pg_multi__0']['points'], null, 'key');
        $this->assertSame(3, $pgFalsePoints['0']['value']);
        $this->assertSame(2, $pgFalsePoints['']['value']);
        $this->assertSame(0, $pgFalsePoints['1']['value']);

        // Confirm raw typed bool bindings [false, true] were preserved for SQL IN clauses.
        $lastQueryBindings = $recordedBindings[count($recordedBindings) - 1]['bindings'];
        $this->assertContains(false, $lastQueryBindings, 'Expected raw bool false in SQL bindings.');
        $this->assertContains(true, $lastQueryBindings, 'Expected raw bool true in SQL bindings.');
    }

    public function test_truncated_per_bucket_currency_chart_disables_other_rollup_and_emits_truncated_notice(): void
    {
        Order::create(['order_number' => 'PB-1', 'status' => 'paid', 'amount_cents' => 5000, 'currency' => 'USD']);
        Order::create(['order_number' => 'PB-2', 'status' => 'paid', 'amount_cents' => 3000, 'currency' => 'EUR']);
        Order::create(['order_number' => 'PB-3', 'status' => 'paid', 'amount_cents' => 1000, 'currency' => 'GBP']);

        $eloquentTable = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('currency'),
                    MoneyColumn::make('amount_cents', 'Revenue')->currencyColumn('currency'),
                ];
            }
        };

        $collectionRows = Order::all()->map(static fn (Order $o): array => [
            'id' => $o->id,
            'order_number' => $o->order_number,
            'status' => $o->status,
            'amount_cents' => $o->amount_cents,
            'currency' => $o->currency,
        ])->all();

        $collectionTable = new class($collectionRows) extends AbstractTable
        {
            /** @param list<array<string, mixed>> $rows */
            public function __construct(private readonly array $rows) {}

            public function dataSource(): CollectionDataSource
            {
                return CollectionDataSource::make($this->rows);
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('currency'),
                    MoneyColumn::make('amount_cents', 'Revenue')->currencyColumn('currency'),
                ];
            }
        };

        $qbTable = new class extends AbstractTable
        {
            public function dataSource(): QueryBuilderDataSource
            {
                return QueryBuilderDataSource::make(static fn (): QueryBuilder => DB::table('orders'));
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('currency'),
                    MoneyColumn::make('amount_cents', 'Revenue')->currencyColumn('currency'),
                ];
            }
        };

        $aiConfig = AiConfig::make()->query(true)->chartComposer(true)->multiCurrencyChartPolicy('split');
        $request = Request::create('/orders');
        $sanitizer = new AiSchemaSanitizer;
        $validator = new AiChartProposalValidator;
        $service = new AiChartComposerService;
        $dropped = [];
        $amb = [];

        foreach ([$eloquentTable, $collectionTable, $qbTable] as $table) {
            $config = $table->resolveConfig();
            $schema = $sanitizer->buildSchema($table, $config, $aiConfig, $request);

            $spec = $validator->validate($schema, [
                'chart_type' => 'bar',
                'title' => 'Revenue by Currency',
                'x_column' => 'currency',
                'aggregate' => 'sum',
                'metric_column' => 'amount_cents',
                'limit' => 2,
                'include_other' => true,
            ], $dropped, $amb);
            $this->assertNotNull($spec);
            $this->assertTrue($spec->includeOther);

            $res = $service->resolve($table, $config, $aiConfig, $schema, $spec, new TableQueryState, $request);
            $this->assertSame('per_bucket', $res->currencyStatus);
            $this->assertSame('mixed_currencies_per_bucket', $res->currencyWarning?->code);
            $this->assertTrue($res->truncated);
            $this->assertSame(2, $res->bucketCount);
            $this->assertNotNull($res->series);
            $this->assertCount(2, $res->series['points']);
            $this->assertSame([5000, 3000], $res->series['values']);
            $this->assertArrayNotHasKey('__tabula_other__', array_column($res->series['points'], null, 'key'));
            $this->assertNotContains('Other', $res->series['labels']);
            $this->assertSame('USD', $res->series['points'][0]['currency']);
            $this->assertSame('EUR', $res->series['points'][1]['currency']);
            $this->assertTrue($res->series['meta']['truncated']);
            $this->assertSame(
                trans('tabula::tabula.ai.chart_truncated_notice', ['count' => 2]),
                $res->series['meta']['truncated_notice'] ?? null,
            );

            // Non-per-bucket COUNT(*) on currency still permits '__tabula_other__' when truncated.
            $countSpec = $validator->validate($schema, [
                'chart_type' => 'bar',
                'title' => 'Orders by Currency',
                'x_column' => 'currency',
                'aggregate' => 'count',
                'limit' => 2,
                'include_other' => true,
            ], $dropped, $amb);
            $this->assertNotNull($countSpec);

            $countRes = $service->resolve($table, $config, $aiConfig, $schema, $countSpec, new TableQueryState, $request);
            $this->assertSame('not_applicable', $countRes->currencyStatus);
            $this->assertTrue($countRes->truncated);
            $this->assertNotNull($countRes->series);
            $this->assertArrayHasKey('__tabula_other__', array_column($countRes->series['points'], null, 'key'));
            $this->assertContains('Other', $countRes->series['labels']);
        }
    }
}

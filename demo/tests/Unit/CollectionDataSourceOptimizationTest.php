<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Enums\OrderStatus;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Charts\ChartSeries;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Contracts\DataSource;
use Tabula\DataSources\CollectionDataSource;
use Tabula\Enums\Aggregate;
use Tabula\Enums\ChartType;
use Tabula\Enums\DateBucket;
use Tabula\Enums\DatePreset;
use Tabula\Enums\NullsPosition;
use Tabula\Enums\SearchMode;
use Tabula\Filters\BooleanFilter;
use Tabula\Filters\DateRangeFilter;
use Tabula\Filters\FilterPreset;
use Tabula\Filters\MultiSelectFilter;
use Tabula\Filters\NumberRangeFilter;
use Tabula\Filters\QueryBuilderFilter;
use Tabula\Filters\RuleField;
use Tabula\Filters\SelectFilter;
use Tabula\Grouping\RowGroup;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Query\TableRequestValidator;
use Tabula\Search\SearchConfig;
use Tabula\Search\SearchQueryApplier;
use Tabula\Summaries\Average;
use Tabula\Summaries\Count;
use Tabula\Summaries\Sum;
use Tabula\TableConfig;
use Tabula\Tabs\TableTab;
use Tests\TestCase;

final class CollectionDataSourceOptimizationTest extends TestCase
{
    public function test_full_request_with_tabs_summaries_grouping_and_charts_invokes_items_closure_once(): void
    {
        CarbonImmutable::setTestNow('2026-11-15 12:00:00');

        try {
            $closureInvocations = 0;

            $table = new class($closureInvocations) extends AbstractTable
            {
                public function __construct(public int &$closureInvocations) {}

                public function dataSource(): DataSource
                {
                    $counter = &$this->closureInvocations;

                    return CollectionDataSource::make(static function () use (&$counter): array {
                        $counter++;

                        return [
                            [
                                'id' => 1,
                                'order_number' => 'COL-1',
                                'status' => 'paid',
                                'amount_cents' => 25000,
                                'is_priority' => true,
                                'ordered_at' => '2026-11-05 10:00:00',
                                'customer' => ['tier' => 'vip'],
                            ],
                            [
                                'id' => 2,
                                'order_number' => 'COL-2',
                                'status' => 'pending',
                                'amount_cents' => 12000,
                                'is_priority' => false,
                                'ordered_at' => '2026-10-12 10:00:00',
                                'customer' => ['tier' => 'standard'],
                            ],
                            [
                                'id' => 3,
                                'order_number' => 'COL-3',
                                'status' => 'paid',
                                'amount_cents' => 45000,
                                'is_priority' => true,
                                'ordered_at' => '2026-11-14 10:00:00',
                                'customer' => ['tier' => 'vip'],
                            ],
                        ];
                    });
                }

                public function columns(): array
                {
                    return [
                        TextColumn::make('order_number')->sortable()->searchable(),
                        TextColumn::make('status')->sortable()->searchable(),
                        NumberColumn::make('amount_cents')->sortable()->summarize([Sum::make('total'), Average::make('avg'), Count::make('cnt')]),
                        DateColumn::make('ordered_at')->sortable(),
                    ];
                }

                public function tabs(): array
                {
                    return [
                        TableTab::make('all', 'All')->default(),
                        TableTab::make('paid', 'Paid')->matchesValue('status', 'paid'),
                        TableTab::make('high_value', 'High Value')->query(static fn (array $row): bool => ($row['amount_cents'] ?? 0) >= 20000),
                    ];
                }

                public function groupByOptions(): array
                {
                    return [
                        RowGroup::date('ordered_at', 'Order Month', DateBucket::Month),
                    ];
                }

                public function charts(): array
                {
                    return [
                        ChartSeries::make('by_month', 'By Month')
                            ->type(ChartType::Bar)
                            ->groupByDate('ordered_at', DateBucket::Month)
                            ->aggregate(Aggregate::Sum, 'amount_cents'),
                    ];
                }
            };

            $engine = $this->app->make(TableQueryEngine::class);
            $validator = $this->app->make(TableRequestValidator::class);
            $config = $table->resolveConfig();

            $req = Request::create('/col-orders', 'GET', [
                'tab' => 'paid',
                'group_by' => 'ordered_at',
                'include' => ['counts', 'summaries', 'groups', 'charts'],
            ]);
            $state = $validator->validate($table, $config, $req);
            $exec = $engine->execute($table, $config, $state, $req);

            $this->assertSame(1, $closureInvocations, 'Expected $items closure to be invoked exactly once per Request.');
            $this->assertSame(2, $exec->result->total);
            $this->assertSame(['all' => 3, 'paid' => 2, 'high_value' => 2], $exec->tabCounts);
            $this->assertSame(70000, $exec->summaries['amount_cents'][0]['value']);
            $this->assertCount(1, $exec->groups);
            $this->assertSame('2026-11', $exec->groups[0]['key']);
            $this->assertSame([70000], $exec->charts['by_month']['values']);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_compiled_search_filters_closure_tab_month_group_and_schwartzian_sort_match_reference_over_1000_rows(): void
    {
        CarbonImmutable::setTestNow('2026-11-20 15:00:00');

        try {
            $rows = [];
            $statuses = [OrderStatus::Pending, OrderStatus::Processing, OrderStatus::Completed, OrderStatus::Cancelled];
            $tiers = ['vip', 'gold', 'standard', null, ''];

            for ($i = 1; $i <= 1000; $i++) {
                $status = $statuses[$i % 4];
                $tier = $tiers[$i % 5];
                $day = ($i % 28) + 1;
                $month = (intdiv($i, 3) % 3) + 9; // Sep, Oct, Nov 2026 across multiples of 30 too!
                $orderedAt = match ($i % 7) {
                    0 => null,
                    1 => CarbonImmutable::create(2026, $month, $day, 4, 30, 0, 'UTC'), // tests America/New_York date boundary
                    default => sprintf('2026-%02d-%02d %02d:15:00', $month, $day, $i % 24),
                };

                $rows[] = [
                    'id' => $i,
                    'order_number' => sprintf('ORD-%04d', $i),
                    'customer_name' => ($i % 3 === 0 ? 'VIP Alice ' : 'Bob ').$i,
                    'status' => $status,
                    'amount_cents' => ($i % 50) * 1000,
                    'score' => ($i % 6 === 0) ? null : (($i % 2 === 0) ? (string) ($i % 30) : ($i % 30)),
                    'mixed_code' => ($i % 4 === 0) ? ($i % 20) : 'code-'.($i % 20),
                    'is_priority' => ($i % 2 === 0),
                    'ordered_at' => $orderedAt,
                    'customer' => ['tier' => $tier],
                    'metadata' => ['region' => $i % 2 === 0 ? 'us' : 'eu'],
                ];
            }

            $table = new class($rows) extends AbstractTable
            {
                /** @param list<array<string, mixed>> $rows */
                public function __construct(private readonly array $rows) {}

                public function dataSource(): DataSource
                {
                    return CollectionDataSource::make($this->rows, 'id');
                }

                public function configure(TableConfig $config): void
                {
                    $config->allowMultiSort(true, 4)->defaultPerPage(2000);
                }

                public function search(): ?SearchConfig
                {
                    return SearchConfig::auto()->structured(true)->mode(SearchMode::Contains);
                }

                public function columns(): array
                {
                    return [
                        TextColumn::make('order_number')->sortable()->searchable(),
                        TextColumn::make('customer_name')->sortable()->searchable(),
                        TextColumn::make('status')->sortable()->searchable(),
                        NumberColumn::make('amount_cents')->sortable()->searchable(),
                        NumberColumn::make('score')->sortable()->nulls(NullsPosition::First),
                        TextColumn::make('mixed_code')->sortable()->nulls(NullsPosition::Last),
                        BooleanColumn::make('is_priority')->sortable(),
                        DateColumn::make('ordered_at')->sortable()->nulls(NullsPosition::Last),
                        TextColumn::make('tier')->attribute('customer.tier')->sortable()->searchable()->nulls(NullsPosition::Last),
                    ];
                }

                public function filters(): array
                {
                    return [
                        SelectFilter::make('region')->jsonPath('metadata->region')->options(['us' => 'US', 'eu' => 'EU']),
                        MultiSelectFilter::make('statuses')->column('status')->options([
                            'pending' => 'Pending',
                            'processing' => 'Processing',
                            'completed' => 'Completed',
                            'cancelled' => 'Cancelled',
                        ]),
                        BooleanFilter::make('is_priority'),
                        NumberRangeFilter::make('amount_cents')->multiplier(100),
                        DateRangeFilter::make('ordered_at'),
                        QueryBuilderFilter::make('rules')->fields([
                            RuleField::number('amount_cents')->multiplier(100),
                        ]),
                    ];
                }

                public function filterPresets(): array
                {
                    return [
                        FilterPreset::make('not_zero', 'Non-Zero')->matches(static fn (array $row): bool => ($row['amount_cents'] ?? 0) > 0),
                    ];
                }

                public function tabs(): array
                {
                    return [
                        TableTab::make('all', 'All'),
                        TableTab::make('active_vip', 'Active VIP')->query(
                            static fn (array $row, TableQueryContext $ctx): bool => ($row['customer']['tier'] ?? null) === 'vip'
                                && $ctx->state->timezone !== '',
                        ),
                        TableTab::make('completed', 'Completed')->matchesValue('status', OrderStatus::Completed),
                    ];
                }

                public function groupByOptions(): array
                {
                    return [
                        RowGroup::date('ordered_at', 'Month', DateBucket::Month)->direction('desc'),
                    ];
                }
            };

            $engine = $this->app->make(TableQueryEngine::class);
            $validator = $this->app->make(TableRequestValidator::class);
            $config = $table->resolveConfig();

            $req = Request::create('/col-1000', 'GET', [
                'tab' => 'active_vip',
                'search' => '-status:cancelled amount_cents:>=10000 ordered_at:>=2026-10-01 "Alice"',
                'filters' => [
                    'statuses' => ['pending', 'processing', 'completed'],
                    'is_priority' => '1',
                    'region' => 'us',
                    'amount_cents' => ['min' => '100', 'max' => '450'],
                    'ordered_at' => ['preset' => DatePreset::Last30Days->value],
                    'rules' => [
                        'combinator' => 'and',
                        'rules' => [
                            ['field' => 'amount_cents', 'operator' => 'gte', 'value' => 100],
                        ],
                    ],
                ],
                'presets' => ['not_zero'],
                'group_by' => 'ordered_at',
                'timezone' => 'America/New_York',
                'sort' => [
                    ['column' => 'score', 'direction' => 'asc'],
                    ['column' => 'mixed_code', 'direction' => 'desc'],
                    ['column' => 'amount_cents', 'direction' => 'desc'],
                ],
            ]);

            $state = $validator->validate($table, $config, $req);
            $exec = $engine->execute($table, $config, $state, $req);

            // Reference calculation from independent predicates & comparator
            $applier = new SearchQueryApplier;
            $compiledSearch = $applier->compileRowMatcher(
                $table->search(),
                $state->search,
                $exec->context->visibleColumns,
                $exec->context,
            );

            $tz = 'America/New_York';
            $nowNy = CarbonImmutable::parse('2026-11-20 15:00:00', 'UTC')->setTimezone($tz);
            $rangeStart = $nowNy->subDays(29)->startOfDay()->utc();
            $rangeEnd = $nowNy->endOfDay()->utc();

            $expectedRows = [];

            foreach ($rows as $row) {
                // Verify SearchQueryApplier::compileRowMatcher() matches matchesRow() on every single row!
                $this->assertSame(
                    $applier->matchesRow($row, $table->search(), $state->search, $exec->context->visibleColumns, $exec->context),
                    $compiledSearch($row),
                    "Search parity mismatch on row {$row['id']}",
                );

                if (($row['customer']['tier'] ?? null) !== 'vip') {
                    continue;
                }

                if (($row['amount_cents'] ?? 0) <= 0) {
                    continue;
                }

                if (! $compiledSearch($row)) {
                    continue;
                }

                if (! in_array($row['status']->value, ['pending', 'processing', 'completed'], true)) {
                    continue;
                }

                if ((bool) $row['is_priority'] !== true) {
                    continue;
                }

                if (($row['metadata']['region'] ?? null) !== 'us') {
                    continue;
                }

                if ($row['amount_cents'] < 10000 || $row['amount_cents'] > 45000) {
                    continue;
                }

                if ($row['ordered_at'] === null) {
                    continue;
                }

                $dt = $row['ordered_at'] instanceof CarbonImmutable
                    ? $row['ordered_at']->utc()
                    : CarbonImmutable::parse((string) $row['ordered_at'], 'UTC')->utc();

                if ($dt->lt($rangeStart) || $dt->gt($rangeEnd)) {
                    continue;
                }

                $expectedRows[] = $row;
            }

            usort($expectedRows, static function (array $a, array $b) use ($tz): int {
                // 1. Month group DESC, nulls last
                $ga = ($a['ordered_at'] instanceof CarbonImmutable ? $a['ordered_at']->setTimezone($tz) : CarbonImmutable::parse((string) $a['ordered_at'], 'UTC')->setTimezone($tz))->format('Y-m');
                $gb = ($b['ordered_at'] instanceof CarbonImmutable ? $b['ordered_at']->setTimezone($tz) : CarbonImmutable::parse((string) $b['ordered_at'], 'UTC')->setTimezone($tz))->format('Y-m');
                $cmp = -($ga <=> $gb);

                if ($cmp !== 0) {
                    return $cmp;
                }

                // 2. score ASC, nulls FIRST
                $sa = $a['score'];
                $sb = $b['score'];

                if ($sa !== $sb) {
                    if ($sa === null || $sa === '') {
                        return -1;
                    }

                    if ($sb === null || $sb === '') {
                        return 1;
                    }

                    $cmp = (float) $sa <=> (float) $sb;

                    if ($cmp !== 0) {
                        return $cmp;
                    }
                }

                // 3. mixed_code DESC, nulls last
                $ma = $a['mixed_code'];
                $mb = $b['mixed_code'];

                if ($ma !== $mb) {
                    $cmp = (is_numeric($ma) && is_numeric($mb))
                        ? ((float) $ma <=> (float) $mb)
                        : strnatcasecmp((string) $ma, (string) $mb);

                    if ($cmp !== 0) {
                        return -$cmp;
                    }
                }

                // 4. amount_cents DESC
                $cmp = -((float) $a['amount_cents'] <=> (float) $b['amount_cents']);

                if ($cmp !== 0) {
                    return $cmp;
                }

                // 5. id ASC tie-breaker
                return $a['id'] <=> $b['id'];
            });

            $actualIds = $exec->result->rows->pluck('id')->all();
            $expectedIds = array_column($expectedRows, 'id');

            $this->assertNotEmpty($actualIds);
            $this->assertSame($expectedIds, $actualIds);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_octane_request_isolation_does_not_leak_memoized_collections_across_requests(): void
    {
        $batch = 1;
        $invocations = 0;

        $ds = CollectionDataSource::make(static function () use (&$batch, &$invocations): array {
            $invocations++;

            return [
                ['id' => $batch * 10 + 1, 'name' => "Batch {$batch} Row 1", 'status' => 'active'],
                ['id' => $batch * 10 + 2, 'name' => "Batch {$batch} Row 2", 'status' => 'archived'],
            ];
        });

        $table = new class($ds) extends AbstractTable
        {
            public function __construct(private readonly CollectionDataSource $ds) {}

            public function dataSource(): DataSource
            {
                return $this->ds;
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('name')->searchable(),
                    TextColumn::make('status'),
                ];
            }

            public function tabs(): array
            {
                return [
                    TableTab::make('active', 'Active')->matchesValue('status', 'active'),
                    TableTab::make('archived', 'Archived')->matchesValue('status', 'archived'),
                ];
            }
        };

        $config = $table->resolveConfig();
        $engine = $this->app->make(TableQueryEngine::class);

        // Request 1: batch = 1, active tab
        $req1 = Request::create('/octane', 'GET');
        $res1 = $engine->execute($table, $config, new TableQueryState(tab: 'active'), $req1);
        $this->assertSame(1, $invocations);
        $this->assertSame([11], $res1->result->rows->pluck('id')->all());

        // Request 2 (different Request instance on same CollectionDataSource): batch = 2, must NOT see batch 1 cached rows!
        $batch = 2;
        $req2 = Request::create('/octane', 'GET');
        $res2 = $engine->execute($table, $config, new TableQueryState(tab: 'active'), $req2);
        $this->assertSame(2, $invocations);
        $this->assertSame([21], $res2->result->rows->pluck('id')->all());

        // Same Request 2 with a different tab ('archived') still re-uses raw closure (1x per request) without colliding with 'active' tab!
        $res2Archived = $engine->execute($table, $config, new TableQueryState(tab: 'archived'), $req2);
        $this->assertSame(2, $invocations);
        $this->assertSame([22], $res2Archived->result->rows->pluck('id')->all());
    }

    public function test_filtering_runs_at_most_twice_with_active_tab_once_without_tab_and_handles_stdclass_explicit_dates_and_search_modes(): void
    {
        $presetCalls = 0;

        $table = new class($presetCalls) extends AbstractTable
        {
            public function __construct(public int &$presetCalls) {}

            public function dataSource(): DataSource
            {
                return CollectionDataSource::make(static fn (): array => [
                    (object) ['id' => 1, 'code' => 'ALPHA-1', 'ordered_at' => '2026-11-10 10:00:00', 'is_vip' => true, 'status' => 'paid'],
                    (object) ['id' => 2, 'code' => 'BETA-2', 'ordered_at' => '2026-11-12 10:00:00', 'is_vip' => false, 'status' => 'pending'],
                    (object) ['id' => 3, 'code' => 'ALPHA-2', 'ordered_at' => '2026-10-05 10:00:00', 'is_vip' => true, 'status' => 'paid'],
                ]);
            }

            public function search(): ?SearchConfig
            {
                return SearchConfig::auto()->structured(true)->mode(SearchMode::StartsWith);
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('code')->sortable()->searchable(),
                    DateColumn::make('ordered_at')->sortable(),
                    BooleanColumn::make('is_vip'),
                    TextColumn::make('status'),
                ];
            }

            public function filters(): array
            {
                return [
                    DateRangeFilter::make('ordered_at'),
                    BooleanFilter::make('is_vip'),
                ];
            }

            public function filterPresets(): array
            {
                $counter = &$this->presetCalls;

                return [
                    FilterPreset::make('count_calls')->matches(static function () use (&$counter): bool {
                        $counter++;

                        return true;
                    }),
                ];
            }

            public function tabs(): array
            {
                return [
                    TableTab::make('all', 'All'),
                    TableTab::make('paid', 'Paid')->matchesValue('status', 'paid'),
                ];
            }

            public function groupByOptions(): array
            {
                return [
                    RowGroup::date('ordered_at', 'Week', DateBucket::Week),
                ];
            }
        };

        $engine = $this->app->make(TableQueryEngine::class);
        $config = $table->resolveConfig();

        // 1. No active tab -> filtering runs 1x across execute + tabCounts + groups!
        $presetCalls = 0;
        $reqNoTab = Request::create('/stdclass', 'GET', ['include' => ['counts', 'groups']]);
        $stateNoTab = new TableQueryState(
            search: 'is_vip:true ALPHA-',
            filters: ['ordered_at' => ['from' => '2026-11-01', 'to' => '2026-11-30']],
            filterPresets: ['count_calls'],
            groupBy: 'ordered_at',
        );
        $resNoTab = $engine->execute($table, $config, $stateNoTab, $reqNoTab);
        $this->assertSame(3, $presetCalls, 'Expected 1 filtering pass (3 rows) when no tab is active.');
        $this->assertSame([1], $resNoTab->result->rows->pluck('id')->all());
        $this->assertSame('2026-W46', $resNoTab->groups[0]['key']);

        // 2. Active tab set -> filtering runs at most 2x (3 * 2 = 6 preset calls across execute + tabCounts + groups).
        $presetCalls = 0;
        $reqWithTab = Request::create('/stdclass', 'GET', ['include' => ['counts', 'groups']]);
        $stateWithTab = new TableQueryState(
            tab: 'paid',
            search: 'is_vip:true ALPHA-',
            filters: ['ordered_at' => ['from' => '2026-11-01', 'to' => '2026-11-30']],
            filterPresets: ['count_calls'],
            groupBy: 'ordered_at',
        );
        $resWithTab = $engine->execute($table, $config, $stateWithTab, $reqWithTab);
        $this->assertSame(5, $presetCalls, 'Expected at most 2 filtering passes (short-circuiting on tab on pass 1 -> 2 + 3 = 5 calls).');
        $this->assertSame([1], $resWithTab->result->rows->pluck('id')->all());
    }
}

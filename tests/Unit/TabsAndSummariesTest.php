<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tabula\AbstractTable;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\DataSources\EloquentDataSource;
use Tabula\Enums\SummaryScope;
use Tabula\Enums\TabCountMode;
use Tabula\Filters\SelectFilter;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Query\TableRequestValidator;
use Tabula\Summaries\Average;
use Tabula\Summaries\Count;
use Tabula\Summaries\CustomSummary;
use Tabula\Summaries\Max;
use Tabula\Summaries\Min;
use Tabula\Summaries\Sum;
use Tabula\TableConfig;
use Tabula\Tabs\TabCountResolver;
use Tabula\Tabs\TableTab;
use Tabula\Tests\Fixtures\Models\Customer;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\Team;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class TabsAndSummariesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_tab_count_resolver_batches_matches_value_into_single_group_by_query(): void
    {
        Order::create(['order_number' => 'ORD-1', 'status' => 'pending', 'amount_cents' => 1000, 'is_priority' => true]);
        Order::create(['order_number' => 'ORD-2', 'status' => 'pending', 'amount_cents' => 2000, 'is_priority' => false]);
        Order::create(['order_number' => 'ORD-3', 'status' => 'completed', 'amount_cents' => 3000, 'is_priority' => true]);
        Order::create(['order_number' => 'ORD-4', 'status' => 'cancelled', 'amount_cents' => 4000, 'is_priority' => true]);

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number')->sortable(),
                    TextColumn::make('status'),
                ];
            }

            public function tabs(): array
            {
                return [
                    TableTab::make('all', 'All')
                        ->default()
                        ->withCounts()
                        ->query(static fn (Builder $q): Builder => $q),
                    TableTab::make('pending', 'Pending')
                        ->matchesValue('status', 'pending')
                        ->badgeTone('warning'),
                    TableTab::make('completed', 'Completed')
                        ->matchesValue('status', 'completed')
                        ->badgeTone('success'),
                    TableTab::make('cancelled', 'Cancelled')
                        ->matchesValue('status', 'cancelled')
                        ->withCounts(false),
                    TableTab::make('secret', 'Secret')
                        ->matchesValue('status', 'secret')
                        ->authorize(false),
                ];
            }
        };

        $validator = $this->app->make(TableRequestValidator::class);
        $engine = $this->app->make(TableQueryEngine::class);
        $config = $table->resolveConfig();

        DB::flushQueryLog();
        DB::enableQueryLog();

        $request = Request::create('/orders', 'GET', ['tab' => 'pending']);
        $state = $validator->validate($table, $config, $request);
        $execution = $engine->execute($table, $config, $state, $request);

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        // Active tab filters rows to only pending (2 rows).
        $this->assertCount(2, $execution->result->rows);

        // Tab counts exclude active tab so completed count is still 1!
        $this->assertSame([
            'pending' => 2,
            'completed' => 1,
            'all' => 4,
        ], $execution->tabCounts);

        $this->assertArrayNotHasKey('cancelled', $execution->tabCounts);
        $this->assertArrayNotHasKey('secret', $execution->tabCounts);

        // Verify a SINGLE GROUP BY query computed both pending and completed counts.
        $groupByQueries = array_values(array_filter(
            $queries,
            static fn (array $entry): bool => str_contains(strtolower((string) $entry['query']), 'group by'),
        ));
        $this->assertCount(1, $groupByQueries);
    }

    public function test_tab_count_mode_none_and_caching_reduce_queries(): void
    {
        Order::create(['order_number' => 'ORD-C1', 'status' => 'pending', 'amount_cents' => 100]);

        $cachedTable = new class extends AbstractTable
        {
            public function query(): Builder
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
                    TableTab::make('pending', 'Pending')->matchesValue('status', 'pending')->cacheCountsSeconds(60),
                    TableTab::make('completed', 'Completed')->matchesValue('status', 'completed')->cacheCountsSeconds(60),
                ];
            }
        };

        $req = Request::create('/orders', 'GET');
        $validator = $this->app->make(TableRequestValidator::class);
        $engine = $this->app->make(TableQueryEngine::class);
        $config = $cachedTable->resolveConfig();
        $state = $validator->validate($cachedTable, $config, $req);

        $first = $engine->execute($cachedTable, $config, $state, $req);
        $this->assertSame(['pending' => 1, 'completed' => 0], $first->tabCounts);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $second = $engine->execute($cachedTable, $config, $state, $req);
        $secondQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame(['pending' => 1, 'completed' => 0], $second->tabCounts);
        $groupByOnSecond = array_filter(
            $secondQueries,
            static fn (array $entry): bool => str_contains(strtolower((string) $entry['query']), 'group by'),
        );
        $this->assertCount(0, $groupByOnSecond);

        // TabCountMode::None emits empty tab_counts with zero count queries.
        $noneTable = new class extends AbstractTable
        {
            public function query(): Builder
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
                    TableTab::make('pending', 'Pending')->matchesValue('status', 'pending'),
                ];
            }

            public function configure(TableConfig $config): void
            {
                $config->tabCounts(TabCountMode::None);
            }
        };

        $noneConfig = $noneTable->resolveConfig();
        $noneState = $validator->validate($noneTable, $noneConfig, $req);
        $noneResult = $engine->execute($noneTable, $noneConfig, $noneState, $req);
        $this->assertSame([], $noneResult->tabCounts);
    }

    public function test_batched_summarize_and_group_by_currency_support_filtered_page_and_both_scopes(): void
    {
        Order::create(['order_number' => 'ORD-USD-1', 'amount_cents' => 1000, 'currency' => 'USD', 'metadata' => ['score' => 10]]);
        Order::create(['order_number' => 'ORD-USD-2', 'amount_cents' => 2500, 'currency' => 'USD', 'metadata' => ['score' => 20]]);
        Order::create(['order_number' => 'ORD-EUR-1', 'amount_cents' => 4000, 'currency' => 'EUR', 'metadata' => ['score' => 30]]);

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number')->sortable()->defaultSort('asc'),
                    MoneyColumn::make('amount_cents', 'Amount')
                        ->currencyColumn('currency')
                        ->summarize([
                            Sum::make('Total'),
                            Average::make('Average'),
                            Min::make('Min'),
                            Max::make('Max'),
                            Count::make('Count'),
                            Sum::make('By Currency')->groupByCurrency()->scope(SummaryScope::Both),
                            CustomSummary::make('double_count', 'Double', static fn (Builder $q): int => (clone $q)->count() * 2),
                        ]),
                    TextColumn::make('score')
                        ->jsonPath('metadata->score')
                        ->summarize(Sum::make('Score Sum')),
                    TextColumn::make('page_only_col')
                        ->attribute('amount_cents')
                        ->summarize(Sum::make('Page Sum')->scope(SummaryScope::Page)),
                ];
            }

            public function configure(TableConfig $config): void
            {
                $config->perPageOptions([2, 10])->defaultPerPage(2);
            }
        };

        $validator = $this->app->make(TableRequestValidator::class);
        $engine = $this->app->make(TableQueryEngine::class);
        $config = $table->resolveConfig();

        DB::flushQueryLog();
        DB::enableQueryLog();

        $request = Request::create('/orders', 'GET', ['per_page' => 2, 'page' => 1]);
        $state = $validator->validate($table, $config, $request);
        $execution = $engine->execute($table, $config, $state, $request);

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $amountSummaries = $execution->summaries['amount_cents'] ?? [];
        $byLabelScope = [];

        foreach ($amountSummaries as $entry) {
            $byLabelScope[$entry['label'].':'.$entry['scope']] = $entry['value'];
        }

        $this->assertSame(7500, $byLabelScope['Total:filtered']);
        $this->assertSame(2500.0, (float) $byLabelScope['Average:filtered']);
        $this->assertSame(1000, $byLabelScope['Min:filtered']);
        $this->assertSame(4000, $byLabelScope['Max:filtered']);
        $this->assertSame(3, $byLabelScope['Count:filtered']);
        $this->assertSame(6, $byLabelScope['Double:filtered']);
        $this->assertSame(['EUR' => 4000, 'USD' => 3500], $byLabelScope['By Currency:filtered']);

        // Sorted asc by order_number: page 1 (per_page=2) contains ORD-EUR-1 (4000 EUR) & ORD-USD-1 (1000 USD).
        $this->assertSame(['EUR' => 4000, 'USD' => 1000], $byLabelScope['By Currency:page']);
        $this->assertSame(5000, $execution->summaries['page_only_col'][0]['value']);
        $this->assertSame(60, (int) $execution->summaries['score'][0]['value']);

        // Confirm scalar filtered aggregates combined into ONE query (+1 currency GROUP BY query).
        $scalarSummaryQueries = array_values(array_filter(
            $queries,
            static fn (array $q): bool => str_contains((string) $q['query'], 'tabula_sum_0'),
        ));
        $this->assertCount(1, $scalarSummaryQueries);
    }

    public function test_eloquent_data_source_summarize_and_tab_counts_work_directly(): void
    {
        Order::create(['order_number' => 'ORD-DS1', 'status' => 'pending', 'amount_cents' => 500, 'metadata' => ['score' => 7]]);
        Order::create(['order_number' => 'ORD-DS2', 'status' => 'completed', 'amount_cents' => 800, 'metadata' => ['score' => 3]]);

        $table = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number'),
                ];
            }

            public function filters(): array
            {
                return [SelectFilter::make('status')->options(['pending' => 'Pending', 'completed' => 'Completed'])];
            }
        };

        $ds = new EloquentDataSource($table);
        $config = $table->resolveConfig();
        $req = Request::create('/orders');
        $state = $this->app->make(TableRequestValidator::class)->validate($table, $config, $req);
        $ctx = new TableQueryContext($table, $config, $state, $req, $table->columns(), $table->filters());

        $sums = $ds->summarize($ctx, [
            'amount' => ['column' => 'amount_cents', 'aggregate' => 'sum'],
            'score' => ['column' => 'metadata->score', 'aggregate' => 'sum'],
        ]);
        $this->assertSame(1300, $sums['amount']);
        $this->assertSame(10, (int) $sums['score']);

        $counts = $ds->tabCounts($ctx, [
            TableTab::make('pending')->matchesValue('status', 'pending'),
            TableTab::make('completed')->matchesValue('status', 'completed'),
        ]);
        $this->assertSame(['pending' => 1, 'completed' => 1], $counts);
    }

    public function test_dot_relation_tabs_count_individually_and_tab_cache_keys_are_scoped_and_lazy(): void
    {
        Cache::flush();

        $teamA = Team::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $teamB = Team::create(['name' => 'Beta', 'slug' => 'beta']);
        $usCustomer = Customer::create(['name' => 'US Buyer', 'email' => 'us@example.com', 'country' => 'US']);
        $caCustomer = Customer::create(['name' => 'CA Buyer', 'email' => 'ca@example.com', 'country' => 'CA']);

        Order::create(['team_id' => $teamA->id, 'customer_id' => $usCustomer->id, 'order_number' => 'ORD-US-1', 'status' => 'pending']);
        Order::create(['team_id' => $teamA->id, 'customer_id' => $usCustomer->id, 'order_number' => 'ORD-US-2', 'status' => 'completed']);
        Order::create(['team_id' => $teamA->id, 'customer_id' => $caCustomer->id, 'order_number' => 'ORD-CA-1', 'status' => 'pending']);
        Order::create(['team_id' => $teamB->id, 'customer_id' => $caCustomer->id, 'order_number' => 'ORD-CA-2', 'status' => 'pending']);

        // 1. Dot-relation matchesValue('customer.country', ...) counts individually (no GROUP BY crash) in Auto & Grouped.
        foreach ([TabCountMode::Auto, TabCountMode::Grouped] as $tabMode) {
            $dotTable = new class($tabMode) extends AbstractTable
            {
                public function __construct(private readonly TabCountMode $tabMode) {}

                public function query(): Builder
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
                        TableTab::make('us', 'US')->matchesValue('customer.country', 'US'),
                        TableTab::make('ca', 'CA')->matchesValue('customer.country', 'CA'),
                        TableTab::make('pending', 'Pending')->matchesValue('status', 'pending'),
                    ];
                }

                public function configure(TableConfig $config): void
                {
                    $config->tabCounts($this->tabMode);
                }
            };

            $engine = $this->app->make(TableQueryEngine::class);
            $validator = $this->app->make(TableRequestValidator::class);
            $req = Request::create('/orders', 'GET', ['tab' => 'us']);
            $cfg = $dotTable->resolveConfig();
            $res = $engine->execute($dotTable, $cfg, $validator->validate($dotTable, $cfg, $req), $req);

            $this->assertCount(2, $res->result->rows);
            $this->assertSame([
                'pending' => 3,
                'us' => 2,
                'ca' => 2,
            ], $res->tabCounts);
        }

        // 2. Scoped cache keys in TabCountResolver + lazy $baseQuery skipping when all tabs hit cache.
        $queryCalls = 0;
        $scopedTabTable = new class($queryCalls) extends AbstractTable
        {
            public function __construct(public int &$queryCalls) {}

            public function query(): Builder
            {
                $this->queryCalls++;
                $team = $this->context()->parent('team');

                return Order::query()->when($team instanceof Team, static fn (Builder $q) => $q->where('team_id', $team->id));
            }

            public function columns(): array
            {
                return [TextColumn::make('order_number')];
            }

            public function tabs(): array
            {
                return [
                    TableTab::make('pending', 'Pending')->matchesValue('status', 'pending')->cacheCountsSeconds(60),
                    TableTab::make('completed', 'Completed')->matchesValue('status', 'completed')->cacheCountsSeconds(60),
                ];
            }
        };

        $engine = $this->app->make(TableQueryEngine::class);
        $resolver = new TabCountResolver;
        $req1 = Request::create('/orders');
        $req1->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 1]));

        $tableA = $scopedTabTable->withContext(
            $scopedTabTable->context()->withBoundParent($scopedTabTable, $teamA)->withScope('tb_sc_a', $scopedTabTable::class, null, []),
        );
        $tableB = $scopedTabTable->withContext(
            $scopedTabTable->context()->withBoundParent($scopedTabTable, $teamB)->withScope('tb_sc_b', $scopedTabTable::class, null, []),
        );

        $ctxA1 = new TableQueryContext($tableA, $tableA->resolveConfig(), new TableQueryState, $req1, $tableA->columns(), []);
        $ctxB1 = new TableQueryContext($tableB, $tableB->resolveConfig(), new TableQueryState, $req1, $tableB->columns(), []);

        $this->assertSame(['pending' => 2, 'completed' => 1], $resolver->resolve($engine, $ctxA1, $tableA->tabs()));
        $this->assertSame(['pending' => 1, 'completed' => 0], $resolver->resolve($engine, $ctxB1, $tableB->tabs()));

        // Cache hit on $ctxA1 avoids invoking $table->query() completely (lazy $baseQuery)!
        $beforeCalls = $queryCalls;
        $this->assertSame(['pending' => 2, 'completed' => 1], $resolver->resolve($engine, $ctxA1, $tableA->tabs()));
        $this->assertSame($beforeCalls, $queryCalls);

        // Different actor -> cache miss (sees newly inserted row).
        Order::create(['team_id' => $teamA->id, 'customer_id' => $usCustomer->id, 'order_number' => 'ORD-US-3', 'status' => 'pending']);
        $req2 = Request::create('/orders');
        $req2->setUserResolver(static fn (): GenericUser => new GenericUser(['id' => 2]));
        $ctxA2 = new TableQueryContext($tableA, $tableA->resolveConfig(), new TableQueryState, $req2, $tableA->columns(), []);
        $this->assertSame(['pending' => 3, 'completed' => 1], $resolver->resolve($engine, $ctxA2, $tableA->tabs()));

        // Different tenant scope -> cache miss.
        $tenant = 't1';
        config()->set('tabula.preferences.drivers.database.scope_resolver', static function () use (&$tenant): string {
            return $tenant;
        });
        $this->assertSame(['pending' => 3, 'completed' => 1], $resolver->resolve($engine, $ctxA1, $tableA->tabs()));
        Order::create(['team_id' => $teamA->id, 'customer_id' => $usCustomer->id, 'order_number' => 'ORD-US-4', 'status' => 'pending']);
        $tenant = 't2';
        $this->assertSame(['pending' => 4, 'completed' => 1], $resolver->resolve($engine, $ctxA1, $tableA->tabs()));
    }
}

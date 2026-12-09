<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Tabula\AbstractTable;
use Tabula\Charts\ChartSeries;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Contracts\DataSource;
use Tabula\DataSources\CollectionDataSource;
use Tabula\DataSources\QueryBuilderDataSource;
use Tabula\DataSources\ScoutDataSource;
use Tabula\Enums\Aggregate;
use Tabula\Enums\ChartType;
use Tabula\Enums\DateBucket;
use Tabula\Enums\DatePreset;
use Tabula\Enums\NullsPosition;
use Tabula\Enums\PaginationMode;
use Tabula\Filters\BooleanFilter;
use Tabula\Filters\CallbackFilter;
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
use Tabula\Sorting\SortClause;
use Tabula\Summaries\Average;
use Tabula\Summaries\Count;
use Tabula\Summaries\Sum;
use Tabula\Support\JsonPathSql;
use Tabula\TableConfig;
use Tabula\Tabs\TableTab;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class ExtendedDataSourcesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_query_builder_datasource_executes_filtering_grouping_charts_pagination_and_distinct_options(): void
    {
        DB::table('orders')->insert([
            [
                'order_number' => 'QB-001',
                'notes' => 'Alice Alpha',
                'status' => 'paid',
                'amount_cents' => 25000,
                'currency' => 'USD',
                'is_priority' => 1,
                'ordered_at' => '2026-11-05 10:00:00',
                'metadata' => json_encode(['priority' => 'vip']),
            ],
            [
                'order_number' => 'QB-002',
                'notes' => 'Bob Beta',
                'status' => 'pending',
                'amount_cents' => 12000,
                'currency' => 'USD',
                'is_priority' => 0,
                'ordered_at' => '2026-11-12 10:00:00',
                'metadata' => json_encode(['priority' => 'standard']),
            ],
            [
                'order_number' => 'QB-003',
                'notes' => 'Carol Gamma',
                'status' => 'paid',
                'amount_cents' => 45000,
                'currency' => 'USD',
                'is_priority' => 1,
                'ordered_at' => null,
                'metadata' => json_encode(['priority' => 'vip']),
            ],
        ]);

        $table = new QueryBuilderOrdersTestTable;
        $ds = $table->dataSource();
        $this->assertInstanceOf(QueryBuilderDataSource::class, $ds);

        $caps = $ds->capabilities();
        $this->assertTrue($caps->offsetPagination);
        $this->assertTrue($caps->simplePagination);
        $this->assertTrue($caps->cursorPagination);
        $this->assertTrue($caps->grouping);
        $this->assertTrue($caps->summaries);
        $this->assertTrue($caps->tabCounts);
        $this->assertTrue($caps->charts);
        $this->assertTrue($caps->distinctOptions);
        $this->assertFalse($caps->relations);
        $this->assertFalse($caps->mutations);

        $engine = $this->app->make(TableQueryEngine::class);
        $validator = $this->app->make(TableRequestValidator::class);
        $config = $table->resolveConfig();

        // Filter by structured search, group_by, and charts.
        $req = Request::create('/qb-orders', 'GET', [
            'search' => 'status:paid',
            'group_by' => 'status',
            'include' => ['counts', 'summaries', 'groups', 'charts'],
        ]);
        $state = $validator->validate($table, $config, $req);
        $exec = $engine->execute($table, $config, $state, $req);

        $this->assertSame(2, $exec->result->total);
        $this->assertSame(['paid' => 2, 'pending' => 0], $exec->tabCounts);
        $this->assertSame(70000, $exec->summaries['amount_cents'][0]['value']);
        $this->assertCount(1, $exec->groups);
        $this->assertSame('paid', $exec->groups[0]['key']);
        $this->assertSame(2, $exec->groups[0]['count']);
        $this->assertSame(70000, $exec->groups[0]['subtotals']['amount_cents']);
        $this->assertSame(['Vip'], $exec->charts['by_priority']['labels']);
        $this->assertSame([70000], $exec->charts['by_priority']['values']);

        // Distinct options query (scoped to paid query -> finds Alice Alpha)
        $ctx = $exec->context;
        $opts = $ds->distinctOptions($ctx, 'notes', 'Al', 10);
        $this->assertSame([['value' => 'Alice Alpha', 'label' => 'Alice Alpha']], $opts);

        // Find single row (respects active query scope) & iterate cursor
        $this->assertNull($ds->findRow('2', $ctx));
        $found = $ds->findRow('3', $ctx);
        $this->assertSame('QB-003', $found?->order_number);
        $this->assertCount(2, iterator_to_array($ds->cursor($ctx)));

        // Cursor pagination & coalesce() nullable safety + Offset NullsPosition::First
        $offsetNullsReq = Request::create('/qb-orders', 'GET', ['sort' => 'ordered_at']);
        $offsetNullsExec = $engine->execute($table, $config, $validator->validate($table, $config, $offsetNullsReq), $offsetNullsReq);
        $this->assertNull($offsetNullsExec->result->rows->first()->ordered_at);

        $cursorTable = new class extends QueryBuilderOrdersTestTable
        {
            public function configure(TableConfig $config): void
            {
                parent::configure($config);
                $config->paginationMode(PaginationMode::Cursor)->defaultPerPage(2);
            }

            public function columns(): array
            {
                $cols = parent::columns();

                return array_map(
                    static fn ($c) => $c->getKey() === 'ordered_at'
                        ? $c->coalesce('1970-01-01 00:00:00')
                        : $c,
                    $cols,
                );
            }
        };

        $reqCursor = Request::create('/qb-cursor', 'GET', ['sort' => 'ordered_at']);
        $cConfig = $cursorTable->resolveConfig();
        $cState = $validator->validate($cursorTable, $cConfig, $reqCursor);
        $cExec = $engine->execute($cursorTable, $cConfig, $cState, $reqCursor);

        $this->assertCount(2, $cExec->result->rows);
        $this->assertNull($cExec->result->rows->first()->ordered_at);
        $this->assertNotNull($cExec->result->nextCursor);

        // Page 2 via cursor
        $reqCursor2 = Request::create('/qb-cursor', 'GET', [
            'sort' => 'ordered_at',
            'cursor' => $cExec->result->nextCursor,
        ]);
        $cState2 = $validator->validate($cursorTable, $cConfig, $reqCursor2);
        $cExec2 = $engine->execute($cursorTable, $cConfig, $cState2, $reqCursor2);
        $this->assertCount(1, $cExec2->result->rows);
        $this->assertSame('QB-002', $cExec2->result->rows->first()->order_number);

        // Presets + NumberRange
        $reqPreset = Request::create('/qb-orders', 'GET', [
            'presets' => ['high_value'],
            'filters' => [
                'amount_cents' => ['min' => 300, 'max' => 500],
            ],
        ]);
        $pState = $validator->validate($table, $config, $reqPreset);
        $pExec = $engine->execute($table, $config, $pState, $reqPreset);
        $this->assertSame(1, $pExec->result->total);

        // QueryBuilderDataSource handles jsonPath in QueryBuilderFilter, RowGroup DateBucket, and ChartSeries DateBucket.
        $jsonTable = new class extends QueryBuilderOrdersTestTable
        {
            public function filters(): array
            {
                return [
                    QueryBuilderFilter::make('rules', 'Rules')->fields([
                        RuleField::text('tier', 'Tier')->jsonPath('metadata->tier'),
                        RuleField::boolean('vip', 'VIP')->jsonPath('metadata->vip'),
                    ]),
                ];
            }

            public function groupByOptions(): array
            {
                return [
                    RowGroup::date('meta_month', 'Meta Month', DateBucket::Month)->jsonPath('metadata->ordered_at'),
                ];
            }

            public function charts(): array
            {
                return [
                    ChartSeries::make('meta_chart', 'Meta Chart')
                        ->groupByDate('ordered_at', DateBucket::Month)
                        ->jsonPath('metadata->ordered_at')
                        ->aggregate(Aggregate::Sum, 'amount_cents'),
                ];
            }
        };

        Order::create([
            'order_number' => 'QB-JSON-1',
            'status' => 'paid',
            'amount_cents' => 40000,
            'metadata' => ['tier' => 'gold', 'vip' => true, 'ordered_at' => '2026-12-01 10:00:00'],
        ]);

        $jReq = Request::create('/qb-json', 'GET', [
            'group_by' => 'meta_month',
            'include_charts' => '1',
            'filters' => [
                'rules' => [
                    'combinator' => 'and',
                    'rules' => [
                        ['field' => 'tier', 'operator' => 'equals', 'value' => 'gold'],
                        ['field' => 'vip', 'operator' => 'is_true'],
                    ],
                ],
            ],
        ]);
        $jConfig = $jsonTable->resolveConfig();
        $jState = $validator->validate($jsonTable, $jConfig, $jReq);
        $jExec = $engine->execute($jsonTable, $jConfig, $jState, $jReq);

        $this->assertSame(1, $jExec->result->total);
        $this->assertSame('QB-JSON-1', $jExec->result->rows->first()->order_number);
        $this->assertSame('2026-12', $jExec->groups[0]['key']);
        $this->assertSame([40000], $jExec->charts['meta_chart']['values']);
        $this->assertSame('QB-003', $pExec->result->rows->first()->order_number);
    }

    public function test_collection_datasource_supports_closures_filters_presets_sorting_grouping_charts_and_pagination(): void
    {
        CarbonImmutable::setTestNow('2026-11-15 12:00:00');

        try {
            $table = new CollectionOrdersTestTable;
            $ds = $table->dataSource();
            $this->assertInstanceOf(CollectionDataSource::class, $ds);

            $caps = $ds->capabilities();
            $this->assertTrue($caps->offsetPagination);
            $this->assertTrue($caps->simplePagination);
            $this->assertFalse($caps->cursorPagination);
            $this->assertTrue($caps->grouping);
            $this->assertTrue($caps->charts);
            $this->assertTrue($caps->distinctOptions);
            $this->assertFalse($caps->mutations);

            $engine = $this->app->make(TableQueryEngine::class);
            $validator = $this->app->make(TableRequestValidator::class);
            $config = $table->resolveConfig();

            // Multi-sort, structured search, date preset, summaries, grouping & charts
            $req = Request::create('/col-orders', 'GET', [
                'search' => '-status:cancelled tier:vip',
                'filters' => [
                    'ordered_at' => ['preset' => DatePreset::Last30Days->value],
                ],
                'presets' => ['priority_only'],
                'sort' => 'amount_cents',
                'direction' => 'desc',
                'group_by' => 'status',
                'include' => ['counts', 'summaries', 'groups', 'charts'],
            ]);
            $state = $validator->validate($table, $config, $req);
            $exec = $engine->execute($table, $config, $state, $req);

            $this->assertSame(2, $exec->result->total);
            $this->assertSame('COL-3', $exec->result->rows->first()['order_number']);
            $this->assertSame(80000, $exec->summaries['amount_cents'][0]['value']);
            $this->assertSame(['paid' => 2, 'pending' => 0, 'cancelled' => 0], $exec->tabCounts);
            $this->assertSame('paid', $exec->groups[0]['key']);
            $this->assertSame(80000, $exec->groups[0]['subtotals']['amount_cents']);
            $this->assertSame(['Paid'], $exec->charts['by_status']['labels']);
            $this->assertSame([80000], $exec->charts['by_status']['values']);

            // Distinct options + findRow + cursor
            $ctx = $exec->context;
            $this->assertSame([
                ['value' => 'Alice VIP', 'label' => 'Alice VIP'],
                ['value' => 'Cara VIP', 'label' => 'Cara VIP'],
            ], $ds->distinctOptions($ctx, 'customer_name', 'VIP', 10));
            $this->assertSame('COL-2', $ds->findRow('2', $ctx)['order_number']);
            $this->assertCount(2, iterator_to_array($ds->cursor($ctx)));

            // QueryBuilderFilter on CollectionDataSource
            $reqQb = Request::create('/col-orders', 'GET', [
                'filters' => [
                    'rules' => [
                        'combinator' => 'and',
                        'rules' => [
                            ['field' => 'amount_cents', 'operator' => 'gte', 'value' => 300],
                            ['field' => 'is_priority', 'operator' => 'is_true', 'value' => null],
                        ],
                    ],
                ],
            ]);
            $qbState = $validator->validate($table, $config, $reqQb);
            $qbExec = $engine->execute($table, $config, $qbState, $reqQb);
            $this->assertSame(2, $qbExec->result->total);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_scout_datasource_enforces_engine_allowlists_bounded_hydration_and_relevance_order(): void
    {
        $o1 = Order::create(['order_number' => 'SCT-1', 'notes' => 'Alpha', 'status' => 'paid', 'amount_cents' => 1000]);
        $o2 = Order::create(['order_number' => 'SCT-2', 'notes' => 'Beta', 'status' => 'paid', 'amount_cents' => 2000]);
        $o3 = Order::create(['order_number' => 'SCT-3', 'notes' => 'Gamma', 'status' => 'pending', 'amount_cents' => 3000]);

        $capturedCalls = [];
        $fallbackModels = [$o1, $o2];
        $fakeBuilderFactory = static function (string $term, array $relevanceIds) use (&$capturedCalls, $fallbackModels): object {
            return new class($term, $relevanceIds, $capturedCalls, $fallbackModels)
            {
                /**
                 * @param  list<int>  $relevanceIds
                 * @param  list<Order>  $models
                 */
                public function __construct(
                    private readonly string $term,
                    private readonly array $relevanceIds,
                    private array &$log,
                    private readonly array $models,
                ) {}

                public function where(string $field, mixed $value): self
                {
                    $this->log[] = ['where', $field, $value];

                    return $this;
                }

                /**
                 * @param  list<mixed>  $values
                 */
                public function whereIn(string $field, array $values): self
                {
                    $this->log[] = ['whereIn', $field, $values];

                    return $this;
                }

                public function orderBy(string $col, string $dir = 'asc'): self
                {
                    $this->log[] = ['orderBy', $col, $dir];

                    return $this;
                }

                public function take(int $limit): self
                {
                    $this->log[] = ['take', $limit];

                    return $this;
                }

                /**
                 * @return list<int>
                 */
                public function keys(): array
                {
                    return $this->relevanceIds;
                }

                public function paginate(int $perPage, string $pageName = 'page', int $page = 1): LengthAwarePaginator
                {
                    $this->log[] = ['paginate', $perPage, $page, $this->term];

                    return new LengthAwarePaginator([$this->models[0]], 3, $perPage, $page);
                }

                public function simplePaginate(int $perPage, string $pageName = 'page', int $page = 1): Paginator
                {
                    $this->log[] = ['simplePaginate', $perPage, $page, $this->term];

                    return new Paginator([$this->models[1]], $perPage, $page);
                }
            };
        };

        // 1. Bounded Eloquent hydration preserving exact Scout relevance ordering [$o3, $o1, $o2]
        $ds = ScoutDataSource::make(static fn (string $term): object => $fakeBuilderFactory($term, [$o3->id, $o1->id, $o2->id]))
            ->engineFilterable(['status'])
            ->engineSortable(['amount_cents'])
            ->hydrateEloquentUpTo(10, static fn () => Order::query());

        $caps = $ds->capabilities();
        $this->assertTrue($caps->fullTextSearch);
        $this->assertTrue($caps->offsetPagination);
        $this->assertFalse($caps->cursorPagination);
        $this->assertFalse($caps->grouping);

        $table = new class extends AbstractTable
        {
            public function columns(): array
            {
                return [
                    TextColumn::make('order_number', 'Order #'),
                    NumberColumn::make('amount_cents', 'Amount')->sortable(),
                ];
            }
        };

        $config = $table->resolveConfig()->defaultPerPage(10);
        $state = new TableQueryState(
            search: 'gamma',
            filters: [
                'status' => 'paid',
                'unallowlisted_col' => 'secret',
            ],
            sort: [
                new SortClause('amount_cents', 'desc'),
                new SortClause('disallowed_col', 'asc'),
            ],
            perPage: 2,
            page: 1,
            now: '2026-11-15T12:00:00Z',
            timezone: 'UTC',
        );

        $ctx = new TableQueryContext(
            table: $table,
            config: $config,
            state: $state,
            request: Request::create('/scout'),
            visibleColumns: [],
            visibleFilters: [],
            endpoint: 'get',
        );

        $res = $ds->execute($ctx);
        $this->assertSame(3, $res->total);
        // Page 1 returns [$o3, $o1] in exact Scout relevance order!
        $this->assertSame([$o3->id, $o1->id], $res->rows->pluck('id')->all());
        $this->assertContains(['where', 'status', 'paid'], $capturedCalls);
        $this->assertNotContains(['where', 'unallowlisted_col', 'secret'], $capturedCalls);
        $this->assertContains(['orderBy', 'amount_cents', 'desc'], $capturedCalls);
        $this->assertNotContains(['orderBy', 'disallowed_col', 'asc'], $capturedCalls);
        $this->assertNotNull($ds->findRow((string) $o2->id, $ctx));

        // 2. Falls back to direct Scout pagination when keys exceed hydrateEloquentUpTo threshold
        $capturedCalls = [];
        $fallbackDs = ScoutDataSource::make(static fn (string $term): object => $fakeBuilderFactory($term, [$o1->id, $o2->id, $o3->id]))
            ->hydrateEloquentUpTo(2, static fn () => Order::query());
        $fallbackRes = $fallbackDs->execute($ctx);
        $this->assertCount(1, $fallbackRes->rows);
        $this->assertSame($o1->id, $fallbackRes->rows->first()->id);
        $this->assertContains(['paginate', 2, 1, 'gamma'], $capturedCalls);
    }

    public function test_query_builder_and_collection_datasources_support_json_text_callback_and_multiselect_json_array_filters(): void
    {
        DB::table('orders')->insert([
            [
                'order_number' => 'J-1',
                'status' => 'paid',
                'amount_cents' => 1000,
                'metadata' => json_encode(['po_number' => 'PO-100%_Alpha', 'tags' => ['priority', 'annual'], 'channel' => 'web']),
            ],
            [
                'order_number' => 'J-2',
                'status' => 'paid',
                'amount_cents' => 2000,
                'metadata' => json_encode(['po_number' => 'PO-200-Café', 'tags' => ['trial'], 'channel' => 'api']),
            ],
            [
                'order_number' => 'J-3',
                'status' => 'pending',
                'amount_cents' => 3000,
                'metadata' => json_encode(['po_number' => 'PO-300-Other', 'tags' => 'annual', 'channel' => 'partner']),
            ],
        ]);

        $engine = $this->app->make(TableQueryEngine::class);
        $validator = $this->app->make(TableRequestValidator::class);

        // 1. Aliased QueryBuilderDataSource with CallbackFilter (no query closure, Eloquent-only closure fallback, and Base+Eloquent closure) + MultiSelectFilter->jsonArray()
        $qbTable = new class extends AbstractTable
        {
            public function dataSource(): ?DataSource
            {
                return QueryBuilderDataSource::make(static fn () => DB::table('orders as o')->select(['o.*']), 'o.id');
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number', 'Order #'),
                    TextColumn::make('po_number', 'PO')->jsonPath('metadata->po_number'),
                    TextColumn::make('tags', 'Tags')->jsonPath('metadata->tags'),
                ];
            }

            public function filters(): array
            {
                return [
                    CallbackFilter::make('po_number', 'PO')
                        ->inputType('text')
                        ->jsonPath('metadata->po_number'),
                    CallbackFilter::make('po_eloquent_fallback', 'PO Eloquent Fallback')
                        ->inputType('text')
                        ->jsonPath('metadata->po_number')
                        ->query(static function (EloquentBuilder $q, mixed $value): void {
                            $q->whereRaw('1 = 0');
                        }),
                    CallbackFilter::make('po_dual', 'PO Dual')
                        ->inputType('text')
                        ->jsonPath('metadata->po_number')
                        ->query(static function (EloquentBuilder|QueryBuilder $q, mixed $value): void {
                            JsonPathSql::applyTextLike($q, 'metadata->po_number', trim((string) $value));
                        }),
                    MultiSelectFilter::make('tags', 'Tags')
                        ->options(['priority' => 'Priority', 'annual' => 'Annual', 'trial' => 'Trial'])
                        ->jsonPath('metadata->tags')
                        ->jsonArray(),
                    SelectFilter::make('channel', 'Channel')
                        ->options(['web' => 'Web', 'api' => 'API', 'partner' => 'Partner'])
                        ->jsonPath('metadata->channel')
                        ->query(static function (EloquentBuilder|QueryBuilder $q, mixed $value): void {
                            $q->whereRaw(JsonPathSql::extract($q, 'metadata->channel').' = ?', [(string) $value]);
                        }),
                ];
            }
        };

        $qbConfig = $qbTable->resolveConfig();

        // Escaped wildcard %_ match on aliased QueryBuilder without closure
        $qbTextReq = Request::create('/qb-json-filters', 'GET', ['filters' => ['po_number' => '100%_alpha']]);
        $qbTextExec = $engine->execute($qbTable, $qbConfig, $validator->validate($qbTable, $qbConfig, $qbTextReq), $qbTextReq);
        $this->assertSame(['J-1'], $qbTextExec->result->rows->pluck('order_number')->all());

        // Eloquent-typed closure falls back cleanly to JsonPathSql::applyTextLike on QueryBuilder
        $qbFallbackReq = Request::create('/qb-json-filters', 'GET', ['filters' => ['po_eloquent_fallback' => 'café']]);
        $qbFallbackExec = $engine->execute($qbTable, $qbConfig, $validator->validate($qbTable, $qbConfig, $qbFallbackReq), $qbFallbackReq);
        $this->assertSame(['J-2'], $qbFallbackExec->result->rows->pluck('order_number')->all());

        // Dual closure on aliased QueryBuilder
        $qbDualReq = Request::create('/qb-json-filters', 'GET', ['filters' => ['po_dual' => 'other']]);
        $qbDualExec = $engine->execute($qbTable, $qbConfig, $validator->validate($qbTable, $qbConfig, $qbDualReq), $qbDualReq);
        $this->assertSame(['J-3'], $qbDualExec->result->rows->pluck('order_number')->all());

        // MultiSelectFilter jsonArray matches J-1 (['priority', 'annual']) and rejects J-3 ('annual' scalar string)
        $qbMultiReq = Request::create('/qb-json-filters', 'GET', ['filters' => ['tags' => ['annual']]]);
        $qbMultiExec = $engine->execute($qbTable, $qbConfig, $validator->validate($qbTable, $qbConfig, $qbMultiReq), $qbMultiReq);
        $this->assertSame(['J-1'], $qbMultiExec->result->rows->pluck('order_number')->all());

        // Single SelectFilter with EloquentBuilder|QueryBuilder closure on aliased QueryBuilder
        $qbChannelReq = Request::create('/qb-json-filters', 'GET', ['filters' => ['channel' => 'api']]);
        $qbChannelExec = $engine->execute($qbTable, $qbConfig, $validator->validate($qbTable, $qbConfig, $qbChannelReq), $qbChannelReq);
        $this->assertSame(['J-2'], $qbChannelExec->result->rows->pluck('order_number')->all());

        // Verify JsonPathSql::applyArrayContainment SQL on pgsql and mysql QueryBuilders (including nested mysql closure without TypeError)
        foreach (['pgsql' => PostgresGrammar::class, 'mysql' => MySqlGrammar::class] as $driver => $grammarClass) {
            $pdo = DB::connection()->getPdo();
            $conn = new class($pdo, '', '', ['driver' => $driver], $driver) extends Connection
            {
                public function __construct(mixed $pdo, string $db, string $prefix, array $config, private readonly string $fakeDriver)
                {
                    parent::__construct($pdo, $db, $prefix, $config);
                }

                public function getDriverName(): string
                {
                    return $this->fakeDriver;
                }
            };
            $qb = new QueryBuilder($conn, new $grammarClass($conn));
            $qb->from('orders as o');
            JsonPathSql::applyArrayContainment($qb, 'metadata->tags', ['priority', 'annual']);
            JsonPathSql::applyTextLike($qb, 'metadata->po_number', '100%');

            if ($driver === 'pgsql') {
                $this->assertStringContainsString("jsonb_typeof((\"o\".\"metadata\"::jsonb -> 'tags')) = 'array'", $qb->toSql());
                $this->assertStringContainsString("(\"o\".\"metadata\"->>'po_number') ILIKE ? ESCAPE '\\'", $qb->toSql());
                $this->assertSame(['priority', 'annual', '%100\\%%'], $qb->getBindings());
            } else {
                $this->assertStringContainsString('JSON_VALID(`o`.`metadata`) = 1', $qb->toSql());
                $this->assertStringContainsString('JSON_CONTAINS(JSON_EXTRACT(`o`.`metadata`, \'$.tags\'), JSON_QUOTE(?))', $qb->toSql());
                $this->assertStringContainsString("LOWER(JSON_UNQUOTE(JSON_EXTRACT(`o`.`metadata`, '$.po_number'))) LIKE ? ESCAPE '\\'", $qb->toSql());
                $this->assertSame(['priority', 'annual', '%100\\%%'], $qb->getBindings());
            }
        }

        // 2. CollectionDataSource with array metadata, JSON-string metadata, JSON-array string tags, and scalar rejection
        $colTable = new class extends AbstractTable
        {
            public function dataSource(): ?DataSource
            {
                return CollectionDataSource::make([
                    ['id' => 1, 'order_number' => 'C-1', 'status' => 'paid', 'metadata' => ['po_number' => 'PO-Café-1', 'tags' => ['priority', 'annual']]],
                    ['id' => 2, 'order_number' => 'C-2', 'status' => 'pending', 'metadata' => json_encode(['po_number' => 'PO-JsonStr-2', 'tags' => '["annual","trial"]'], JSON_THROW_ON_ERROR)],
                    ['id' => 3, 'order_number' => 'C-3', 'status' => 'paid', 'metadata' => ['po_number' => ['unexpected' => 'array'], 'tags' => 'annual']],
                ]);
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number', 'Order #'),
                    TextColumn::make('status', 'Status'),
                ];
            }

            public function filters(): array
            {
                return [
                    CallbackFilter::make('po_number', 'PO')->inputType('text')->jsonPath('metadata->po_number'),
                    MultiSelectFilter::make('tags', 'Tags')->options(['priority' => 'Priority', 'annual' => 'Annual', 'trial' => 'Trial'])->jsonPath('metadata->tags')->jsonArray(),
                    MultiSelectFilter::make('statuses', 'Statuses')->column('status')->options(['paid' => 'Paid', 'pending' => 'Pending']),
                ];
            }
        };

        $colConfig = $colTable->resolveConfig();

        // UTF-8 case-insensitive substring match + non-scalar array value ignored cleanly
        $colTextReq = Request::create('/col-json-filters', 'GET', ['filters' => ['po_number' => 'CAFÉ']]);
        $colTextExec = $engine->execute($colTable, $colConfig, $validator->validate($colTable, $colConfig, $colTextReq), $colTextReq);
        $this->assertSame(['C-1'], $colTextExec->result->rows->pluck('order_number')->all());

        // Text match into JSON-encoded metadata string
        $colJsonStrReq = Request::create('/col-json-filters', 'GET', ['filters' => ['po_number' => 'jsonstr']]);
        $colJsonStrExec = $engine->execute($colTable, $colConfig, $validator->validate($colTable, $colConfig, $colJsonStrReq), $colJsonStrReq);
        $this->assertSame(['C-2'], $colJsonStrExec->result->rows->pluck('order_number')->all());

        // MultiSelect jsonArray matches C-1 (array) and C-2 (JSON array string inside JSON metadata), rejects C-3 (scalar string 'annual')
        $colMultiReq = Request::create('/col-json-filters', 'GET', ['filters' => ['tags' => ['annual']]]);
        $colMultiExec = $engine->execute($colTable, $colConfig, $validator->validate($colTable, $colConfig, $colMultiReq), $colMultiReq);
        $this->assertSame(['C-1', 'C-2'], $colMultiExec->result->rows->pluck('order_number')->all());

        // Non-jsonArray MultiSelectFilter still filters scalar columns
        $colScalarMultiReq = Request::create('/col-json-filters', 'GET', ['filters' => ['statuses' => ['pending']]]);
        $colScalarMultiExec = $engine->execute($colTable, $colConfig, $validator->validate($colTable, $colConfig, $colScalarMultiReq), $colScalarMultiReq);
        $this->assertSame(['C-2'], $colScalarMultiExec->result->rows->pluck('order_number')->all());
    }
}

class QueryBuilderOrdersTestTable extends AbstractTable
{
    public function dataSource(): ?DataSource
    {
        return QueryBuilderDataSource::make(static fn () => DB::table('orders'));
    }

    public function configure(TableConfig $config): void
    {
        $config->allowMultiSort(true)->defaultPerPage(10);
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::auto()->structured(true);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #')->sortable()->searchable(),
            TextColumn::make('notes', 'Notes')->sortable()->searchable(),
            TextColumn::make('status', 'Status')->sortable(),
            MoneyColumn::make('amount_cents', 'Amount')->sortable()->summarize([Sum::make('total'), Average::make('avg')]),
            DateColumn::make('ordered_at', 'Ordered')->sortable()->nulls(NullsPosition::First),
            TextColumn::make('priority', 'Priority')->jsonPath('metadata->priority'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status', 'Status')->options(['paid' => 'Paid', 'pending' => 'Pending']),
            MultiSelectFilter::make('statuses', 'Statuses')->column('status')->options(['paid' => 'Paid', 'pending' => 'Pending']),
            BooleanFilter::make('is_priority', 'Priority'),
            NumberRangeFilter::make('amount_cents', 'Amount')->multiplier(100),
            DateRangeFilter::make('ordered_at', 'Ordered'),
            QueryBuilderFilter::make('rules', 'Rules')->fields([
                RuleField::text('notes', 'Notes'),
                RuleField::number('amount_cents', 'Amount')->multiplier(100),
            ]),
        ];
    }

    public function filterPresets(): array
    {
        return [
            FilterPreset::make('high_value', 'High Value')->query(static fn ($q) => $q->where('amount_cents', '>=', 20000)),
        ];
    }

    public function tabs(): array
    {
        return [
            TableTab::make('paid', 'Paid')->matchesValue('status', 'paid'),
            TableTab::make('pending', 'Pending')->matchesValue('status', 'pending'),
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
            ChartSeries::make('by_priority', 'By Priority')
                ->type(ChartType::Donut)
                ->groupBy('metadata->priority')
                ->aggregate(Aggregate::Sum, 'amount_cents'),
        ];
    }
}

final class CollectionOrdersTestTable extends AbstractTable
{
    public function dataSource(): ?DataSource
    {
        return CollectionDataSource::make(static fn (): array => [
            [
                'id' => 1,
                'order_number' => 'COL-1',
                'customer_name' => 'Alice VIP',
                'customer' => ['tier' => 'vip'],
                'status' => 'paid',
                'amount_cents' => 30000,
                'is_priority' => true,
                'ordered_at' => '2026-11-01 10:00:00',
            ],
            [
                'id' => 2,
                'order_number' => 'COL-2',
                'customer_name' => 'Bob Regular',
                'customer' => ['tier' => 'standard'],
                'status' => 'pending',
                'amount_cents' => 15000,
                'is_priority' => true,
                'ordered_at' => '2026-11-10 10:00:00',
            ],
            [
                'id' => 3,
                'order_number' => 'COL-3',
                'customer_name' => 'Cara VIP',
                'customer' => ['tier' => 'vip'],
                'status' => 'paid',
                'amount_cents' => 50000,
                'is_priority' => true,
                'ordered_at' => '2026-11-14 10:00:00',
            ],
            [
                'id' => 4,
                'order_number' => 'COL-4',
                'customer_name' => 'Dan VIP',
                'customer' => ['tier' => 'vip'],
                'status' => 'cancelled',
                'amount_cents' => 90000,
                'is_priority' => false,
                'ordered_at' => '2026-11-14 10:00:00',
            ],
        ]);
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::auto()->structured(true);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #')->sortable()->searchable(),
            TextColumn::make('customer_name', 'Customer')->sortable()->searchable(),
            TextColumn::make('tier', 'Tier')->attribute('customer.tier')->searchable(),
            TextColumn::make('status', 'Status')->sortable(),
            MoneyColumn::make('amount_cents', 'Amount')->sortable()->summarize([Sum::make('total'), Count::make('cnt')]),
            BooleanColumn::make('is_priority', 'Priority'),
            DateColumn::make('ordered_at', 'Ordered')->sortable(),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status', 'Status')->options(['paid' => 'Paid', 'pending' => 'Pending', 'cancelled' => 'Cancelled']),
            DateRangeFilter::make('ordered_at', 'Ordered'),
            QueryBuilderFilter::make('rules', 'Rules')->fields([
                RuleField::number('amount_cents', 'Amount')->multiplier(100),
                RuleField::boolean('is_priority', 'Priority'),
            ]),
        ];
    }

    public function filterPresets(): array
    {
        return [
            FilterPreset::make('priority_only', 'Priority Only')->query(static fn (array $row): bool => (bool) ($row['is_priority'] ?? false)),
        ];
    }

    public function tabs(): array
    {
        return [
            TableTab::make('paid', 'Paid')->matchesValue('status', 'paid'),
            TableTab::make('pending', 'Pending')->matchesValue('status', 'pending'),
            TableTab::make('cancelled', 'Cancelled')->matchesValue('status', 'cancelled'),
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
            ChartSeries::make('by_status', 'By Status')
                ->type(ChartType::Bar)
                ->groupBy('status')
                ->aggregate(Aggregate::Sum, 'amount_cents'),
        ];
    }
}

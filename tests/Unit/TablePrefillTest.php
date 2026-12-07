<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Tabula\AbstractTable;
use Tabula\Actions\BulkAction;
use Tabula\Actions\QuickCreateConfig;
use Tabula\Actions\QuickCreateField;
use Tabula\Actions\SelectionConfig;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\Cells\ToggleCell;
use Tabula\Components\CustomCell;
use Tabula\Components\ExpandableRow;
use Tabula\Components\RowComponent;
use Tabula\Details\RowDetail;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Drivers\State\StateManager;
use Tabula\Enums\ExpandMode;
use Tabula\Enums\PaginationMode;
use Tabula\Enums\SummaryScope;
use Tabula\Filters\FilterPreset;
use Tabula\Filters\SelectFilter;
use Tabula\Grouping\RowGroup;
use Tabula\Query\TablePayloadSerializer;
use Tabula\Query\TablePrefill;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableRequestValidator;
use Tabula\Query\TableResponseCache;
use Tabula\Search\SearchConfig;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\Sorting\SortClause;
use Tabula\Summaries\Count;
use Tabula\Summaries\Sum;
use Tabula\TableConfig;
use Tabula\Tabs\TableTab;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\Models\Team;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;
use Tabula\Views\Modes\KanbanView;
use Tabula\Views\Modes\TableView;
use Tabula\Views\PresetView;
use Tabula\Views\SavedViewData;

enum UnitPrefillStatus: string
{
    case Pending = 'pending';
    case Completed = 'completed';
}

enum UnitPrefillPriority
{
    case High;
}

final class TablePrefillTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();
    }

    public function test_immutable_dto_and_fluent_abstract_table_preserve_octane_isolation(): void
    {
        $empty = TablePrefill::make();
        $this->assertTrue($empty->isEmpty());
        $this->assertNull($empty->cacheFingerprint());
        $this->assertSame([], $empty->toQueryInput());

        $prefill = $empty
            ->withFilters(['status' => 'pending'])
            ->withSearch('acme')
            ->withSort([
                new SortClause('order_number', 'desc'),
                ['column' => 'status', 'direction' => 'ASC'],
                'amount_cents' => 'desc',
            ])
            ->withTab('open')
            ->withPage(2)
            ->withPerPage(25)
            ->withView('preset:high')
            ->withMode('kanban')
            ->withGroupBy('status')
            ->withFilterPresets(['vip'])
            ->withSelectedRows((static function (): iterable {
                yield 10;
                yield 20;
            })())
            ->withQuickCreateValues(['status' => UnitPrefillStatus::Pending])
            ->withDraftEdits([
                0 => ['notes' => 'Zero row'],
                1 => ['notes' => 'First row'],
                ['row' => 2, 'column' => 'is_priority', 'value' => true, 'interaction' => 'toggle'],
            ]);

        $this->assertFalse($prefill->isEmpty());
        $this->assertTrue($empty->isEmpty());
        $this->assertSame('acme', $prefill->search);
        $this->assertNull($prefill->withSearch(null)->search);
        $this->assertSame([
            ['column' => 'order_number', 'direction' => 'desc'],
            ['column' => 'status', 'direction' => 'asc'],
            ['column' => 'amount_cents', 'direction' => 'desc'],
        ], $prefill->sort);
        $this->assertSame([
            ['row' => 0, 'column' => 'notes', 'value' => 'Zero row'],
            ['row' => 1, 'column' => 'notes', 'value' => 'First row'],
            ['row' => 2, 'column' => 'is_priority', 'value' => true, 'interaction' => 'toggle'],
        ], $prefill->draftEdits);

        $fromQueryState = TablePrefill::make()->withQueryState([
            'filters' => ['currency' => 'USD'],
            'search' => 'foo',
            'sort' => 'ordered_at',
            'direction' => 'desc',
            'tab' => 'all',
            'page' => '3',
            'perPage' => 50,
            'view' => 'custom',
            'mode' => 'table',
            'groupBy' => 'currency',
            'presets' => 'vip, urgent',
        ]);
        $this->assertSame(50, $fromQueryState->perPage);
        $this->assertSame(3, $fromQueryState->page);
        $this->assertSame('currency', $fromQueryState->groupBy);
        $this->assertSame(['vip', 'urgent'], $fromQueryState->filterPresets);
        $this->assertSame([['column' => 'ordered_at', 'direction' => 'desc']], $fromQueryState->sort);

        // Merge semantics: later non-empty overrides earlier, filters/quickCreateValues merge by key, rowsTotal resets when rows change.
        $base = TablePrefill::make()
            ->withFilters(['status' => 'pending', 'currency' => 'USD'])
            ->withQuickCreateValues(['status' => 'pending', 'notes' => 'Base'])
            ->withRows([['id' => 1]], 99);
        $override = TablePrefill::make()
            ->withFilters(['status' => 'completed'])
            ->withQuickCreateValues(['notes' => 'Override'])
            ->withRows([['id' => 2]]);
        $merged = $base->merge($override);
        $this->assertSame(['status' => 'completed', 'currency' => 'USD'], $merged->filters);
        $this->assertSame(['status' => 'pending', 'notes' => 'Override'], $merged->quickCreateValues);
        $this->assertNull($merged->rowsTotal);
        $this->assertSame([['id' => 2]], $merged->rows);

        // Fingerprint is JSON-encodable even with Eloquent Models, enums, and dates.
        $order = Order::create(['order_number' => 'ORD-FP']);
        $fpPrefill = TablePrefill::make()
            ->withFilters(['ordered_at' => CarbonImmutable::parse('2026-12-06T00:00:00Z')])
            ->withSelectedRows([$order])
            ->withQuickCreateValues(['priority' => UnitPrefillPriority::High])
            ->withDraftEdits([['row' => $order, 'column' => 'notes', 'value' => 'hi']]);
        $encodedFp = json_encode($fpPrefill->cacheFingerprint(), JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('ORD-FP', json_encode($order->toArray()));
        $this->assertStringContainsString((string) $order->id, $encodedFp);

        // Octane isolation on AbstractTable: cloning via fluent methods never mutates base instance.
        $baseTable = $this->makeBaseTable();
        $req1 = Request::create('/orders');
        $req2 = Request::create('/orders?q=second');
        $cloneA = $baseTable
            ->withFilters(['status' => 'pending'])
            ->withFilters(['currency' => 'USD'])
            ->withSearch('alpha')
            ->withSort('order_number', 'desc')
            ->withTab('pending')
            ->withPage(1)
            ->withPerPage(25)
            ->withView('preset:pending')
            ->withMode('table')
            ->withGroupBy('status')
            ->withFilterPresets(['vip'])
            ->withQueryState(['search' => 'beta'])
            ->withRows(new Collection([$order]))
            ->withSelectedRows([$order])
            ->withQuickCreateValues(['customer_name' => 'Acme'])
            ->withQuickCreateValues(['status' => 'pending'])
            ->withDraftEdits([['row' => $order, 'column' => 'notes', 'value' => 'Draft A']]);

        $cloneB = $baseTable->withPrefill(static fn (Request $r): TablePrefill => TablePrefill::make()->withSearch((string) $r->query('q', 'fallback')));

        $this->assertNull($baseTable->context()->prefill());
        $this->assertFalse($baseTable->context()->hasMaterializedPrefill());
        $this->assertSame('beta', $cloneA->resolvePrefill($req1)?->search);
        $this->assertSame(['status' => 'pending', 'currency' => 'USD'], $cloneA->resolvePrefill($req1)?->filters);
        $this->assertSame(['customer_name' => 'Acme', 'status' => 'pending'], $cloneA->resolvePrefill($req1)?->quickCreateValues);
        $this->assertSame('fallback', $cloneB->resolvePrefill($req1)?->search);
        $this->assertSame('second', $cloneB->resolvePrefill($req2)?->search);

        // Subclass prefill(Request) + closure + fluent overrides precedence.
        $subclassTable = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [TextColumn::make('order_number')];
            }

            public function prefill(Request $request): ?TablePrefill
            {
                return TablePrefill::make()
                    ->withFilters(['status' => 'pending'])
                    ->withPerPage(25)
                    ->withSearch('from-subclass');
            }
        };

        $overridden = $subclassTable
            ->withPrefill(static fn (): TablePrefill => TablePrefill::make()->withSearch('from-closure'))
            ->withFilters(['status' => 'completed']);
        $resolved = $overridden->resolvePrefill($req1);
        $this->assertSame('completed', $resolved?->filters['status']);
        $this->assertSame(25, $resolved?->perPage);
        $this->assertSame('from-closure', $resolved?->search);
    }

    public function test_seven_tier_precedence_and_strict_prefill_sanitization_without_422(): void
    {
        config()->set('tabula.preferences.driver', 'session');
        config()->set('tabula.state.driver', 'session');

        $session = $this->app['session']->driver();
        $sessionRequest = static function (string $uri, array $query = []) use ($session): Request {
            $req = Request::create($uri, 'GET', $query);
            $req->setLaravelSession($session);

            return $req;
        };

        $prefStore = $this->app->make(PreferenceManager::class)->driver('session');
        $stateStore = $this->app->make(StateManager::class)->driver('session');

        $table = $this->makeRichPrecedenceTable();
        $config = $table->resolveConfig();
        $validator = $this->app->make(TableRequestValidator::class);

        // Tier 6 (defaultView) applies when nothing else is set.
        $tier6State = $validator->validate($table, $config, $sessionRequest('/orders'));
        $this->assertSame('preset:pending', $tier6State->view);
        $this->assertSame('pending', $tier6State->filters['status']);

        // Tier 5 (personal default saved view) overrides Tier 6.
        $createdView = $prefStore->createView($sessionRequest('/orders'), $table->name(), new SavedViewData(
            id: 'personal-1',
            name: 'Personal Default',
            isDefault: true,
            state: ['filters' => ['status' => 'completed']],
        ));
        $tier5State = $validator->validate($table, $config, $sessionRequest('/orders'));
        $this->assertSame($createdView->id, $tier5State->view);
        $this->assertSame('completed', $tier5State->filters['status']);

        // Tier 4 (StateStore) overrides Tier 5.
        $stateStore->put($sessionRequest('/orders'), $table->name(), ['search' => 'from-state-store']);
        $tier4State = $validator->validate($table, $config, $sessionRequest('/orders'));
        $this->assertSame('from-state-store', $tier4State->search);

        // Tier 3 (TablePrefill without query state, e.g. only withSelectedRows) does NOT block Tier 4!
        $runtimeOnlyTable = $table->withSelectedRows([1]);
        $runtimeOnlyState = $validator->validate($runtimeOnlyTable, $config, $sessionRequest('/orders'));
        $this->assertSame('from-state-store', $runtimeOnlyState->search);

        // Tier 3 (TablePrefill with query state) overrides Tier 4, 5, 6!
        $prefilledTable = $table
            ->withView('preset:pending')
            ->withFilters(['currency' => 'EUR'])
            ->withPage(2);
        $tier3State = $validator->validate($prefilledTable, $config, $sessionRequest('/orders'));
        $this->assertSame('preset:pending', $tier3State->view);
        $this->assertSame('pending', $tier3State->filters['status']);
        $this->assertSame('EUR', $tier3State->filters['currency']);
        $this->assertSame(2, $tier3State->page);

        // Partial URL query params (?page=3&filters[currency]=USD&presets=vip) merge over TablePrefill while keeping prefilled status!
        $partialUrlState = $validator->validate(
            $prefilledTable,
            $config,
            $sessionRequest('/orders', [
                'page' => '3',
                'filters' => ['currency' => 'USD'],
                'presets' => 'vip',
            ]),
        );
        $this->assertSame(3, $partialUrlState->page);
        $this->assertSame('pending', $partialUrlState->filters['status']);
        $this->assertSame('USD', $partialUrlState->filters['currency']);
        $this->assertSame(['vip'], $partialUrlState->filterPresets);

        // Tier 2 (?view=) overrides Tier 3 TablePrefill.
        $tier2State = $validator->validate(
            $prefilledTable,
            $config,
            $sessionRequest('/orders', ['view' => 'preset:completed']),
        );
        $this->assertSame('preset:completed', $tier2State->view);
        $this->assertSame('completed', $tier2State->filters['status']);

        // Tier 1 (Explicit URL params) overrides Tier 2 and Tier 3.
        $tier1State = $validator->validate(
            $prefilledTable,
            $config,
            $sessionRequest('/orders', [
                'view' => 'preset:completed',
                'filters' => ['status' => 'pending'],
                'sort' => 'order_number',
                'direction' => 'desc',
            ]),
        );
        $this->assertSame('pending', $tier1State->filters['status']);
        $this->assertSame('order_number', $tier1State->sort[0]->column);
        $this->assertSame('desc', $tier1State->sort[0]->direction);

        // Strict sanitization of stale/hidden/unauthorized TablePrefill values does NOT throw 422 in API mode!
        $dirtyPrefillTable = $table->withPrefill(
            TablePrefill::make()
                ->withView('preset:secret_admin_view')
                ->withFilters([
                    'status' => 'pending',
                    'unknown_filter' => 'bad',
                    'hidden_filter' => 'bad',
                    'currency' => 'INVALID_OPTION',
                    'extra_1' => 'a',
                ])
                ->withSort([
                    ['column' => 'secret_col', 'direction' => 'asc'],
                    ['column' => 'non_sortable', 'direction' => 'asc'],
                    ['column' => 'order_number', 'direction' => 'desc'],
                    ['column' => 'amount_cents', 'direction' => 'asc'],
                ])
                ->withTab('secret_tab')
                ->withMode('unauthorized_mode')
                ->withGroupBy('unauthorized_group')
                ->withFilterPresets(['secret_preset', 'vip'])
                ->withPerPage(999)
                ->withPage(999999)
                ->withSearch('one two three four'),
        );

        $sanitizedState = $validator->validate($dirtyPrefillTable, $config, $sessionRequest('/orders'), isWebPageVisit: false);
        $this->assertNull($sanitizedState->view);
        $this->assertSame('pending', $sanitizedState->filters['status']);
        $this->assertNull($sanitizedState->filters['currency']);
        $this->assertArrayNotHasKey('unknown_filter', $sanitizedState->filters);
        $this->assertArrayNotHasKey('hidden_filter', $sanitizedState->filters);
        $this->assertCount(1, $sanitizedState->sort); // multi-sort is disabled so capped at 1 valid sortable visible column
        $this->assertSame('order_number', $sanitizedState->sort[0]->column);
        $this->assertSame('desc', $sanitizedState->sort[0]->direction);
        $this->assertSame('all', $sanitizedState->tab); // invalid secret_tab stripped, falls back to default tab 'all'
        $this->assertSame('table', $sanitizedState->mode);
        $this->assertNull($sanitizedState->groupBy);
        $this->assertSame(['vip'], $sanitizedState->filterPresets);
        $this->assertSame(10, $sanitizedState->perPage);
        $this->assertSame(1, $sanitizedState->page);
        $this->assertSame('', $sanitizedState->search); // > maxSearchTerms(2) stripped

        // Invalid explicit URL params STILL throw ValidationException in API mode!
        $this->expectException(ValidationException::class);
        $validator->validate(
            $table,
            $config,
            $sessionRequest('/orders', ['filters' => ['unknown_filter' => 'bad']]),
            isWebPageVisit: false,
        );
    }

    public function test_with_rows_executes_zero_sql_queries_across_all_collection_and_paginator_types(): void
    {
        $o1 = Order::create(['order_number' => 'ORD-1', 'status' => 'pending', 'amount_cents' => 1000]);
        $o2 = Order::create(['order_number' => 'ORD-2', 'status' => 'pending', 'amount_cents' => 2500]);
        $o3 = Order::create(['order_number' => 'ORD-3', 'status' => 'completed', 'amount_cents' => 4000]);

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
                    MoneyColumn::make('amount_cents')
                        ->currencyColumn('currency')
                        ->summarize([
                            Sum::make('page_sum', 'Page Sum')->scope(SummaryScope::Page),
                            Sum::make('filtered_sum', 'Filtered Sum')->scope(SummaryScope::Filtered),
                            Count::make('both_count', 'Count')->scope(SummaryScope::Both),
                        ]),
                ];
            }

            public function tabs(): array
            {
                return [
                    TableTab::make('pending')->query(static fn (Builder $q) => $q->where('status', 'pending')),
                ];
            }

            public function groupByOptions(): array
            {
                return [RowGroup::make('status')->column('status')];
            }

            public function afterPaginate(Collection $pageModels, TableQueryContext $context): array
            {
                return ['after_count' => $pageModels->count()];
            }

            public function authorizeMany(Collection $pageModels, Request $request): void
            {
                $request->attributes->set('authorized_ids', $pageModels->pluck('id')->all());
            }

            public function transformRow(array $serializedRow, mixed $row, TableQueryContext $context): array
            {
                $serializedRow['meta']['after_count'] = $context->pageData('after_count');

                return $serializedRow;
            }

            public function configure(TableConfig $config): void
            {
                $config->perPageOptions([2, 10, 25])->defaultPerPage(2)
                    ->guardrails(static fn ($g) => $g->maxExecutionMs(500));
            }
        };

        DB::enableQueryLog();

        // 1. Plain Collection (3 items, per_page=2, page=2) -> slices to 1 item, total=3, 0 SQL!
        DB::flushQueryLog();
        $req1 = Request::create('/orders');
        $payload1 = $table->withRows(new Collection([$o1, $o2, $o3]))->withPage(2)->toInertiaProp($req1);
        $this->assertSame([], DB::getQueryLog());
        $this->assertCount(1, $payload1['data']);
        $this->assertSame('ORD-3', $payload1['data'][0]['cells']['order_number']);
        $this->assertSame(1, $payload1['data'][0]['meta']['after_count']);
        $this->assertSame([$o3->id], $req1->attributes->get('authorized_ids'));
        $this->assertSame(3, $payload1['meta']['total']);
        $this->assertSame(2, $payload1['meta']['current_page']);
        $this->assertSame(2, $payload1['meta']['last_page']);
        $this->assertSame(3, $payload1['meta']['from']);
        $this->assertSame(3, $payload1['meta']['to']);
        $this->assertFalse($payload1['meta']['has_more']);
        $this->assertTrue($payload1['meta']['has_previous']);
        $this->assertTrue($payload1['dynamic']['prefill']['rows_prefilled']);
        // Page-scoped summaries computed in memory; Filtered SQL summaries skipped!
        $this->assertCount(2, $payload1['summaries']['amount_cents']);
        $this->assertSame(4000, $payload1['summaries']['amount_cents'][0]['value']);
        $this->assertSame('page', $payload1['summaries']['amount_cents'][0]['scope']);
        $this->assertSame(1, $payload1['summaries']['amount_cents'][1]['value']);
        $this->assertSame('page', $payload1['summaries']['amount_cents'][1]['scope']);

        // 2. Pre-sliced Collection with explicit $total (2 items for page 2, total=5) -> does not re-slice!
        DB::flushQueryLog();
        $payload2 = $table->withRows(new Collection([$o2, $o3]), total: 5)->withPage(2)->toInertiaProp(Request::create('/orders'));
        $this->assertSame([], DB::getQueryLog());
        $this->assertCount(2, $payload2['data']);
        $this->assertSame(5, $payload2['meta']['total']);
        $this->assertSame(3, $payload2['meta']['last_page']);
        $this->assertSame(3, $payload2['meta']['from']);
        $this->assertSame(4, $payload2['meta']['to']);
        $this->assertTrue($payload2['meta']['has_more']);

        // 3. LengthAwarePaginator -> 0 SQL!
        DB::flushQueryLog();
        $lap = new LengthAwarePaginator([$o1, $o2], total: 12, perPage: 2, currentPage: 2);
        $payload3 = $table->withRows($lap)->toInertiaProp(Request::create('/orders'));
        $this->assertSame([], DB::getQueryLog());
        $this->assertSame('offset', $payload3['meta']['mode']);
        $this->assertSame(12, $payload3['meta']['total']);
        $this->assertSame(2, $payload3['meta']['current_page']);
        $this->assertSame(6, $payload3['meta']['last_page']);
        $this->assertTrue($payload3['meta']['has_more']);
        $this->assertTrue($payload3['meta']['has_previous']);

        // 4. Simple Paginator -> 0 SQL!
        DB::flushQueryLog();
        $simple = new Paginator([$o1, $o2, $o3], perPage: 2, currentPage: 1);
        $payload4 = $table->withRows($simple)->toInertiaProp(Request::create('/orders'));
        $this->assertSame([], DB::getQueryLog());
        $this->assertSame('simple', $payload4['meta']['mode']);
        $this->assertNull($payload4['meta']['total']);
        $this->assertTrue($payload4['meta']['has_more']);

        // 5. CursorPaginator -> 0 SQL!
        DB::flushQueryLog();
        $cursorTable = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [TextColumn::make('order_number')];
            }

            public function configure(TableConfig $config): void
            {
                $config->paginationMode(PaginationMode::LoadMore);
            }
        };
        $cp = new CursorPaginator([$o1, $o2, $o3], perPage: 2);
        $payload5 = $cursorTable->withRows($cp, total: 10)->toInertiaProp(Request::create('/orders'));
        $this->assertSame([], DB::getQueryLog());
        $this->assertSame('load_more', $payload5['meta']['mode']);
        $this->assertSame(10, $payload5['meta']['total']);
        $this->assertTrue($payload5['meta']['has_more']);
        $this->assertNotNull($payload5['meta']['next_cursor']);

        // 6. Plain associative array rows -> 0 SQL!
        DB::flushQueryLog();
        $arrayTable = new class extends AbstractTable
        {
            public function columns(): array
            {
                return [TextColumn::make('order_number')];
            }
        };
        $payload6 = $arrayTable->withRows([
            ['id' => 101, 'order_number' => 'ARR-1'],
            ['id' => 102, 'order_number' => 'ARR-2'],
        ])->toInertiaProp(Request::create('/orders'));
        $this->assertSame([], DB::getQueryLog());
        $this->assertCount(2, $payload6['data']);
        $this->assertSame('ARR-1', $payload6['data'][0]['cells']['order_number']);
    }

    public function test_selection_quick_create_draft_edits_embed_stripping_and_cache_semantics(): void
    {
        $unselectable = Order::create(['order_number' => 'ORD-UNSEL', 'status' => 'archived', 'currency' => 'USD', 'amount_cents' => 100, 'notes' => 'a', 'is_priority' => false]);
        $eligibleA = Order::create(['order_number' => 'ORD-A', 'status' => 'pending', 'currency' => 'USD', 'amount_cents' => 200, 'notes' => 'b', 'is_priority' => false]);
        $eligibleB = Order::create(['order_number' => 'ORD-B', 'status' => 'pending', 'currency' => 'USD', 'amount_cents' => 300, 'notes' => 'c', 'is_priority' => true]);
        $cohortMismatch = Order::create(['order_number' => 'ORD-EUR', 'status' => 'pending', 'currency' => 'EUR', 'amount_cents' => 400, 'notes' => 'd', 'is_priority' => false]);
        $offPageForbidden = Order::create(['order_number' => 'ORD-OFF-NO', 'status' => 'locked', 'currency' => 'USD', 'amount_cents' => 500, 'notes' => 'e', 'is_priority' => false]);
        $offPageAllowed = Order::create(['order_number' => 'ORD-OFF-OK', 'status' => 'pending', 'currency' => 'USD', 'amount_cents' => 600, 'notes' => 'f', 'is_priority' => false]);

        $encoders = $this->app->make(RowKeyEncoderManager::class);
        $encoder = $encoders->encoder('encrypted');

        $table = new class extends AbstractTable
        {
            public bool $allowQc = true;

            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [
                    TextColumn::make('order_number'),
                    TextColumn::make('notes')->component(
                        EditableTextCell::make()->authorize(static fn (Order $row): bool => $row->status !== 'locked'),
                    ),
                    BooleanColumn::make('is_priority')->component(ToggleCell::make()),
                    TextColumn::make('internal_secret')->component(MaskedTextCell::make()->revealable(true)),
                    TextColumn::make('hidden_editable')->visible(false)->component(EditableTextCell::make()),
                    TextColumn::make('custom_col')->component(
                        CustomCell::for('app:badge-edit')->interaction('approve'),
                    ),
                ];
            }

            public function quickCreate(): ?QuickCreateConfig
            {
                return QuickCreateConfig::make()
                    ->authorize(fn (): bool => $this->allowQc)
                    ->fields([
                        QuickCreateField::text('order_number')->required(),
                        QuickCreateField::select('status', 'Status', ['pending' => 'Pending', 'completed' => 'Completed']),
                    ]);
            }

            public function bulkActions(): array
            {
                return [BulkAction::make('archive')->handle(static fn () => null)];
            }

            public function configure(TableConfig $config): void
            {
                $config->allowBatchCellEditing(true)
                    ->publicEmbed(true)
                    ->selection(static fn (SelectionConfig $s) => $s
                        ->selectableWhen(static fn (Order $row): bool => $row->status !== 'archived', 'Archived')
                        ->matchSelectedBy(['status', 'currency']));
            }
        };

        $req = Request::create('/orders');
        $scope = $encoders->tableScope($table);
        $routeScope = $encoders->routeScope($table);
        $actorScope = $encoders->actorScope($req);

        $eligibleAToken = $encoder->encode($eligibleA->id, $scope, $routeScope, $actorScope);
        $wrongScopeToken = $encoder->encode($eligibleB->id, 'other_table', $routeScope, $actorScope);

        // First page contains first 4 rows; $offPageForbidden & $offPageAllowed are off-page.
        $pageRows = new Collection([$unselectable, $eligibleA, $eligibleB, $cohortMismatch]);

        $baselinePayload = $table->toInertiaProp($req);
        $prefilledTable = $table
            ->withRows($pageRows, total: 6)
            ->withSelectedRows([
                $unselectable,         // unselectable -> dropped!
                $eligibleAToken,       // valid tb1_ token on page -> locks cohort {status: pending, currency: USD}
                $eligibleB->id,        // scalar ID on page -> same cohort -> kept!
                $cohortMismatch,       // EUR != USD -> dropped!
                $wrongScopeToken,      // wrong table scope -> dropped!
                $offPageAllowed,       // off-page Model matching cohort -> kept!
            ])
            ->withQuickCreateValues([
                'order_number' => 'ORD-NEW',
                'status' => UnitPrefillStatus::Pending,
                'injected_field' => 'must-be-stripped',
            ])
            ->withDraftEdits([
                ['row' => $eligibleA, 'column' => 'notes', 'value' => 'Rush'],
                ['row' => $eligibleB->id, 'column' => 'is_priority', 'value' => false],
                ['row' => $eligibleA, 'column' => 'custom_col', 'value' => 'ok', 'interaction' => 'approve'],
                ['row' => $eligibleA, 'column' => 'internal_secret', 'value' => 'hack', 'interaction' => 'reveal'],
                ['row' => $eligibleA, 'column' => 'hidden_editable', 'value' => 'hack'],
                ['row' => $wrongScopeToken, 'column' => 'notes', 'value' => 'hack'],
                ['row' => 999999, 'column' => 'notes', 'value' => 'unverified bare ID off-page'],
                ['row' => $offPageForbidden, 'column' => 'notes', 'value' => 'unauthorized model'],
                ['row' => $offPageAllowed, 'column' => 'notes', 'value' => 'authorized off-page model'],
            ]);

        $payload = $prefilledTable->toInertiaProp($req);

        // schema_hash stays 100% invariant!
        $this->assertSame($baselinePayload['schema_hash'], $payload['schema_hash']);

        $prefillOut = $payload['dynamic']['prefill'];
        $this->assertIsArray($prefillOut);
        $this->assertTrue($prefillOut['rows_prefilled']);
        $this->assertSame([
            $eligibleAToken,
            $encoder->encode($eligibleB->id, $scope, $routeScope, $actorScope),
            $encoder->encode($offPageAllowed->id, $scope, $routeScope, $actorScope),
        ], $prefillOut['selected_keys']);
        $this->assertSame(['status' => 'pending', 'currency' => 'USD'], $prefillOut['selection_cohort']);
        $this->assertSame(['order_number' => 'ORD-NEW', 'status' => 'pending'], $prefillOut['quick_create']);
        $this->assertSame([
            [
                'row_key' => $eligibleAToken,
                'column' => 'notes',
                'interaction' => 'update',
                'value' => 'Rush',
            ],
            [
                'row_key' => $encoder->encode($eligibleB->id, $scope, $routeScope, $actorScope),
                'column' => 'is_priority',
                'interaction' => 'toggle',
                'value' => false,
            ],
            [
                'row_key' => $eligibleAToken,
                'column' => 'custom_col',
                'interaction' => 'approve',
                'value' => 'ok',
            ],
            [
                'row_key' => $encoder->encode($offPageAllowed->id, $scope, $routeScope, $actorScope),
                'column' => 'notes',
                'interaction' => 'update',
                'value' => 'authorized off-page model',
            ],
        ], $prefillOut['draft_edits']);

        // stripPayloadForEmbed() strips selected_keys, selection_cohort, quick_create, draft_edits while keeping rows_prefilled=true.
        $serializer = $this->app->make(TablePayloadSerializer::class);
        $stripped = $serializer->stripPayloadForEmbed($payload, $prefilledTable, $prefilledTable->resolveConfig(), $req);
        $this->assertSame([
            'selected_keys' => [],
            'selection_cohort' => null,
            'quick_create' => [],
            'draft_edits' => [],
            'rows_prefilled' => true,
        ], $stripped['dynamic']['prefill']);

        // When rows_prefilled is false, stripPayloadForEmbed() sets prefill to null.
        $nonRowPrefill = $table->withSelectedRows([$eligibleA])->toInertiaProp($req);
        $strippedNoRows = $serializer->stripPayloadForEmbed($nonRowPrefill, $table, $table->resolveConfig(), $req);
        $this->assertNull($strippedNoRows['dynamic']['prefill']);

        // Unauthorized quickCreate strips quick_create; empty prefill yields dynamic.prefill = null.
        $table->allowQc = false;
        $deniedQcPayload = $table->withQuickCreateValues(['order_number' => 'X'])->toInertiaProp($req);
        $this->assertNull($deniedQcPayload['dynamic']['prefill']);

        // TableResponseCache bypasses caching when rows !== null and varies cache keys by prefill fingerprint otherwise.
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

            public function configure(TableConfig $config): void
            {
                $config->cache(ttlSeconds: 60, varyByUser: false);
            }
        };

        $cache = $this->app->make(TableResponseCache::class);
        $validator = $this->app->make(TableRequestValidator::class);
        $engine = $this->app->make(TableQueryEngine::class);

        $tPending = $cachedTable->withFilters(['status' => 'pending']);
        $tCompleted = $cachedTable->withFilters(['status' => 'completed']);
        $stateP = $validator->validate($tPending, $tPending->resolveConfig(), $req);
        $stateC = $validator->validate($tCompleted, $tCompleted->resolveConfig(), $req);
        $hashP = $serializer->computeSchemaHash($tPending, $tPending->resolveConfig(), $stateP, $req);
        $hashC = $serializer->computeSchemaHash($tCompleted, $tCompleted->resolveConfig(), $stateC, $req);

        $calls = 0;
        $res1 = $cache->rememberPayload($tPending, $tPending->resolveConfig(), $stateP, $req, $hashP, true, function () use (&$calls): array {
            $calls++;

            return ['tag' => 'pending'];
        });
        $res2 = $cache->rememberPayload($tCompleted, $tCompleted->resolveConfig(), $stateC, $req, $hashC, true, function () use (&$calls): array {
            $calls++;

            return ['tag' => 'completed'];
        });
        $this->assertSame(2, $calls);
        $this->assertSame('pending', $res1['tag']);
        $this->assertSame('completed', $res2['tag']);

        // With rows prefilled, cache is bypassed on every call (never reads or writes shared cache!).
        $tRows = $cachedTable->withRows(new Collection([$eligibleA]));
        $stateR = $validator->validate($tRows, $tRows->resolveConfig(), $req);
        $hashR = $serializer->computeSchemaHash($tRows, $tRows->resolveConfig(), $stateR, $req);
        $cache->rememberPayload($tRows, $tRows->resolveConfig(), $stateR, $req, $hashR, true, function () use (&$calls): array {
            $calls++;

            return ['tag' => 'rows-1'];
        });
        $cache->rememberPayload($tRows, $tRows->resolveConfig(), $stateR, $req, $hashR, true, function () use (&$calls): array {
            $calls++;

            return ['tag' => 'rows-2'];
        });
        $this->assertSame(4, $calls);

        // Expandable child sub-table does NOT inherit parent prefill.
        $parentWithSub = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query();
            }

            public function columns(): array
            {
                return [TextColumn::make('order_number')];
            }

            public function rowComponent(): ?RowComponent
            {
                return ExpandableRow::make()
                    ->mode(ExpandMode::Eager)
                    ->detail(static function (RowDetail $detail, Order $order): void {
                        $detail->heading($order->order_number)
                            ->subTable('children', ChildPrefillIsolationTable::class)
                            ->subTable('configured', ChildPrefillIsolationTable::class, static fn (ChildPrefillIsolationTable $sub): ChildPrefillIsolationTable => $sub->withFilters(['status' => 'completed']));
                    });
            }
        };

        $parentPayload = $parentWithSub->withRows(new Collection([$eligibleA]))->withFilters(['status' => 'pending'])->toInertiaProp($req);
        $subPayload = $parentPayload['data'][0]['_component_props']['_row']['detail']['sub_tables']['children'];
        $configuredSubPayload = $parentPayload['data'][0]['_component_props']['_row']['detail']['sub_tables']['configured'];
        $this->assertNull($subPayload['dynamic']['prefill']);
        $this->assertNull($subPayload['state']['filters']['status']);
        $this->assertSame('completed', $configuredSubPayload['state']['filters']['status']);

        // Route context preservation when fluent with*() precedes toInertiaProp($request).
        $team = Team::create(['name' => 'Alpha', 'slug' => 'alpha']);
        Order::create(['team_id' => $team->id, 'order_number' => 'TEAM-1']);
        Order::create(['team_id' => null, 'order_number' => 'NO-TEAM']);
        $route = Route::get('/unit-teams/{team}/orders', static fn () => 'ok')->name('unit.teams.orders');
        $boundReq = Request::create('/unit-teams/'.$team->id.'/orders');
        $boundReq->setRouteResolver(static function () use ($route, $boundReq, $team) {
            $cloned = clone $route;
            $cloned->bind($boundReq);
            $cloned->setParameter('team', (string) $team->id);

            return $cloned;
        });

        $scopedTable = new class extends AbstractTable
        {
            public function query(): Builder
            {
                return Order::query()->where('team_id', $this->context()->route('team'));
            }

            public function columns(): array
            {
                return [TextColumn::make('order_number')];
            }
        };

        $scopedPayload = $scopedTable->withSearch('TEAM')->toInertiaProp($boundReq);
        $this->assertCount(1, $scopedPayload['data']);
        $this->assertSame('TEAM-1', $scopedPayload['data'][0]['cells']['order_number']);
        unset($engine, $table);
    }

    private function makeBaseTable(): AbstractTable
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
                    TextColumn::make('order_number')->sortable(),
                    TextColumn::make('status')->sortable(),
                    TextColumn::make('notes')->component(EditableTextCell::make()),
                ];
            }

            public function configure(TableConfig $config): void
            {
                $config->perPageOptions([10, 25, 50])->allowBatchCellEditing(true);
            }
        };
    }

    private function makeRichPrecedenceTable(): AbstractTable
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
                    TextColumn::make('order_number')->sortable(),
                    TextColumn::make('amount_cents')->sortable(),
                    TextColumn::make('non_sortable'),
                    TextColumn::make('secret_col')->sortable()->visible(false),
                ];
            }

            public function filters(): array
            {
                return [
                    SelectFilter::make('status')->options(['pending' => 'Pending', 'completed' => 'Completed']),
                    SelectFilter::make('currency')->options(['USD' => 'USD', 'EUR' => 'EUR']),
                    SelectFilter::make('extra_1')->options(['a' => 'A']),
                    SelectFilter::make('hidden_filter')->options(['bad' => 'Bad'])->visible(false),
                ];
            }

            public function tabs(): array
            {
                return [
                    TableTab::make('all')->default(),
                    TableTab::make('pending'),
                    TableTab::make('secret_tab')->authorize(false),
                ];
            }

            public function viewModes(): array
            {
                return [
                    TableView::make()->default(),
                    KanbanView::make('status')->authorize(false),
                ];
            }

            public function groupByOptions(): array
            {
                return [
                    RowGroup::make('status')->column('status'),
                    RowGroup::make('unauthorized_group')->column('currency')->authorize(false),
                ];
            }

            public function filterPresets(): array
            {
                return [
                    FilterPreset::make('vip')->query(static fn (Builder $q) => $q),
                    FilterPreset::make('secret_preset')->query(static fn (Builder $q) => $q)->authorize(false),
                ];
            }

            public function presetViews(): array
            {
                return [
                    PresetView::make('pending')->filters(['status' => 'pending']),
                    PresetView::make('completed')->filters(['status' => 'completed']),
                    PresetView::make('secret_admin_view')->filters(['status' => 'completed'])->authorize(false),
                ];
            }

            public function defaultView(Request $request): ?string
            {
                return 'preset:pending';
            }

            public function search(): ?SearchConfig
            {
                return SearchConfig::auto()->maxLength(30);
            }

            public function configure(TableConfig $config): void
            {
                $config->perPageOptions([10, 25, 50])
                    ->defaultPerPage(10)
                    ->maxPage(10000)
                    ->allowMultiSort(false)
                    ->allowSavedViews(true)
                    ->guardrails(static fn ($g) => $g->maxFilterCount(2)->maxSearchTerms(2));
            }
        };
    }
}

final class ChildPrefillIsolationTable extends AbstractTable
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
            SelectFilter::make('status')->options(['pending' => 'Pending', 'completed' => 'Completed']),
        ];
    }
}

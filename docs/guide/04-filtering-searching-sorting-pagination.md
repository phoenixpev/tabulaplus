# Filtering, Searching, Sorting & Pagination

Large operational tables fail either by starving the database with unbounded `COUNT(*)` / `OFFSET` scans or by locking users out of compound filters and multi-column sorts. Tabula pairs index-aware SQL compilation across every query clause with typed pagination modes and cost-bounded count strategies.

---

## Built-In Filter Types (11 Classes)

All filters extend `Tabula\Filters\Filter` and inherit `column()`, `jsonPath()`, `dependsOn()`, `clearOnParentChange()`, `disabledWhenParentEmpty()`, `query()`, `default()`, `placeholder()`, `visible()`, and `meta()`:

| Filter | Use Case & Methods |
| --- | --- |
| `SelectFilter` | Single-value dropdown (`options(array\|Closure\|BackedEnum::class)`, `searchable()`, `optionsFromQuery($labelCol, $valueCol)`, `asyncOptions(Closure $baseQuery, ?Closure $searchUsing = null, string $valueKey = 'id', string $labelKey = 'name')`) |
| `MultiSelectFilter` | Multi-value `WHERE IN` (`options()`, `searchable()`, `optionsFromQuery()`, `asyncOptions(Closure $baseQuery, ?Closure $searchUsing = null, string $valueKey = 'id', string $labelKey = 'name')`) |
| `BooleanFilter` | Three-state all/yes/no toggle (`trueQuery()`, `falseQuery()`) |
| `DateRangeFilter` | Inclusive date bounds with timezone conversion (`withPresets(list<DatePreset>)`, `whereDate()`) |
| `NumberRangeFilter` | Min/max numeric range (`multiplier(100)` for cents-stored money columns, `min()`, `max()`, `step()`) |
| `TrashedFilter` | SoftDeletes filter (`without_trashed`, `with_trashed`, `only_trashed`) |
| `HasRelationFilter` | Relation existence/count predicate (`relation('items')`, `constraint(Closure)`, `allowCount()`) |
| `CallbackFilter` | Custom input (`inputType('text'\|'number'\|'date'\|'select')`, `rules()`, `options()`, `query()`) |
| `QueryBuilderFilter` | Nested AND/OR boolean rule builder (`fields(list<RuleField>)`, `maxDepth(2)`, `maxRules(15)`) |
| `ApprovalFilter` | Multi-stage approval filter (`ApprovalFilter::make('approval_status', $chain)` for `pending_my_approval`, `pending_any`, `overdue`, `approved`, `rejected`, `stage:{key}`; or `ApprovalFilter::pendingMyApproval($chain)` boolean toggle) |
| `CommentsFilter` | Contextual comments filter with SQL `EXISTS` pushdown (`CommentsFilter::make('comments')` select with `unresolved`, `resolved`, `any`, `none`, `mentioned_me`, `unread` — customizable via `modes([...])`; or boolean toggles `CommentsFilter::hasUnresolved()` / `CommentsFilter::mentionedMe()`). Automatically omits `mentioned_me`/`unread` for guests, omits `unread` when `trackUnread(false)`, and skips execution on `embed` endpoints |

### Rolling `DatePreset`s & `DateRangeFilter`

`DatePreset` values (`Today`, `Yesterday`, `Last7Days`, `Last30Days`, `ThisMonth`, `LastMonth`, `ThisQuarter`, `YearToDate`) resolve lazily inside `DateWindowResolver` against the user's table timezone—never baked into static timestamps—so saved views and bookmarks always roll forward:

```php
DateRangeFilter::make('ordered_at', 'Order Date')->withPresets([
    DatePreset::Today,
    DatePreset::Last7Days,
    DatePreset::ThisMonth,
    DatePreset::YearToDate,
]);
```

### Async Searchable & Cascading (`dependsOn()`) Filters

Large foreign-key dropdowns load options lazily over `GET {uri}/filters/{filter}/options`:

```php
SelectFilter::make('country', 'Country')->options($countries),

SelectFilter::make('city', 'City')
    ->dependsOn('country', fn (Builder $query, string $country) => $query->where('country', $country))
    ->clearOnParentChange(true)
    ->disabledWhenParentEmpty(true)
    ->asyncOptions(
        static fn (): Builder => City::query()->orderBy('name'),
        static fn (Builder $query, string $search) => $query->where('name', 'like', "%{$search}%"),
        valueKey: 'id',
        labelKey: 'name',
    ),
```

`Filter::queryFilterOptions()` automatically applies `dependsOn()` scoping and paginates the `Builder` returned by `$baseQuery` (defaulting to a `LIKE` filter on `$labelKey` when `$searchUsing` is omitted).

### Nested `QueryBuilderFilter`

Configure allowlisted operators and nested depth caps via `RuleField::text|number|enum|date|boolean()`:

```php
QueryBuilderFilter::make('rules', 'Advanced Rules')
    ->maxDepth(2)
    ->maxRules(10)
    ->fields([
        RuleField::enum('status', 'Status', OrderStatus::class),
        RuleField::number('amount_cents', 'Amount ($)')->multiplier(100),
        RuleField::date('ordered_at', 'Ordered'),
    ]);
```

---

## Filter Layouts & `FilterPreset` Chips

Switch filter placement with `$config->filterLayout(FilterLayout::...)`:

- `FilterLayout::Toolbar` *(default)* — compact toolbar strip above the table.
- `FilterLayout::Popover` — collapsible filter button + badge count.
- `FilterLayout::HeaderRow` — inline per-column filter inputs directly inside the `<thead>` sub-row.
- `FilterLayout::Sidebar` — sticky left filter drawer alongside the grid (`data-tabula-filter-sidebar`).

Add composable quick toggles via `filterPresets()`:

```php
public function filterPresets(): array
{
    return [
        FilterPreset::make('high_value', 'High Value (> $500)')
            ->badge('$500+')
            ->query(fn (Builder $q) => $q->where('amount_cents', '>=', 50000))
            ->matches(fn (Order $o) => $o->amount_cents >= 50000),
    ];
}
```

*(Dual `query()` + `matches()` guarantees identical behavior on SQL and `CollectionDataSource`.)*

---

## Search & Structured Operators

Configure search via `search(): ?SearchConfig`:

```php
public function search(): ?SearchConfig
{
    return SearchConfig::make()
        ->columns(['order_number', 'customer_name', 'customer.company'])
        ->mode(SearchMode::Contains) // Contains, StartsWith, Exact, Custom
        ->structured(true)
        ->debounceMs(250)
        ->minLength(2)
        ->maxLength(100);
}
```

When `structured(true)` is enabled, `StructuredSearchParser` extracts field-qualified clauses such as `status:paid amount:>500 -"test order"` against visible searchable columns/filters alongside full-text tokens, enforcing `$config->resolveGuardrails()->getMaxSearchTerms()`. Use `SearchConfig::auto()` to auto-include all `searchable()` columns.

---

## Single & Multi-Column Sorting (`NullsPosition` & `SortByRelation`)

- Call `->sortable()`, `->defaultSort('desc', priority: 0)`, `->nulls(NullsPosition::First | NullsPosition::Last)`, or `->coalesce(0)` on any column.
- Enable multi-column sorting via `$config->allowMultiSort(true, maxColumns: 3)`.
- Sort across a `belongsTo` relation via subquery without row duplication:

```php
TextColumn::make('customer_company', 'Company')
    ->attribute('customer.company')
    ->with(['customer'])
    ->sortable(SortByRelation::belongsTo('customer', 'company', NullsPosition::Last));
```

---

## Pagination Modes, Virtualization & Count Strategies

Choose pagination semantics for your dataset size in `configure(TableConfig $config)`:

| Mode | Wire Navigation & Best For |
| --- | --- |
| `PaginationMode::Offset` | Page numbers, jump-to-page, total counts; honors `countStrategy()` and `maxPage(?int $maxPage)` *(config default `null` = unlimited, optional `clampOutOfRangePage()`)* |
| `PaginationMode::Simple` | Previous / Next only with `LIMIT per_page + 1` (zero `COUNT(*)`) |
| `PaginationMode::Cursor` | Keyset cursor pagination on indexed stable columns; `O(1)` at deep pages |
| `PaginationMode::LoadMore` | Append-in-place feed backed by cursor tokens (`autoLoadOnScroll(true)` triggers `IntersectionObserver` auto-loading) |
| `PaginationMode::None` | Disables SQL `LIMIT`/`OFFSET` via `withoutPagination()` *(or `paginationMode(PaginationMode::None)`)*; returns all matching rows (`mode: 'none'`, `current_page: 1`, `last_page: 1`, `has_more: false` when non-virtualized), shows `'Showing all :total results'` (`pagination.showing_all`), and hides per-page & page navigation controls |

### Chunked Row Virtualization (`TableConfig::virtualize()`)

To render massive datasets smoothly without traditional page controls, pair `PaginationMode::None` with chunked server virtualization:

```php
$config
    ->virtualize(enabled: true, chunkSize: 200, rowHeight: 60) // Clamps chunkSize to 50..1000; sets PaginationMode::None
    ->maxHeight('600px')
    ->topScrollbar(true)
    ->countStrategy(CountStrategy::Cached, cacheTtl: 60);
```

- **Range protocol:** `TableRequestValidator` validates `range_offset` (`min:0`, overflow-guarded) and `range_limit` (`1..chunkSize * 5`), emitting `schema.virtualization` (`{ enabled, chunk_size, row_height }`) and `meta.virtual` (`{ offset, limit, total }`), with `<TablePagination>` displaying `[data-tabula-virtual-position]` (`Rows :from–:to of :total`). `maxHeight` defaults to `'600px'` in serialized schemas when `virtualize()` is enabled without an explicit height.
- **Deferred-join SQL slicing:** `SqlQueryHelpers::paginateVirtualized()` executes a lightweight inner slice on primary/ordered keys followed by outer `WHERE IN` hydration in `500`-ID batches (falling back to direct `->offset($offset)->limit($limit)->get()` when `DISTINCT` is active), paired with `CountStrategy::Cached` or `Exact` total resolution.
- **`rowHeight` as initial estimate:** Because rows with multi-line text, badges, or `<details>` vary in height, the grid uses `rowHeight` only for unmeasured rows and measures real DOM row heights lazily via internal `useVirtualMeasurement`.

For `Offset` mode on large tables, pair with `countStrategy(CountStrategy::...)`:

- `CountStrategy::Exact` *(default)* — exact SQL `COUNT(*)`.
- `CountStrategy::Estimated` — queries PostgreSQL `pg_class.reltuples` or MySQL/MariaDB `information_schema.TABLES` (`TABLE_ROWS`) when unfiltered, and falls back to `CountStrategy::Capped` (using `count_cap`) when filtered or on SQLite (always reporting `total_is_estimate: true`).
- `CountStrategy::Capped` — runs `COUNT(*)` inside a bounded `LIMIT $cap` subquery (`countCap(10000)`, sets `total_capped: true`).
- `CountStrategy::Cached` — caches exact count by query fingerprint for `countCacheTtl(60)` seconds.

Enable Inertia bookmarkable sub-pages and browser Back/Forward history snapshots with `$config->paginateAsPages(true)` and `$config->urlHistoryMode('push')`.

---

## Tabs & Batched Footer Summaries

### `TableTab`

```php
public function tabs(): array
{
    return [
        TableTab::make('all', 'All')->default()->withCounts(),
        TableTab::make('pending', 'Pending')
            ->matchesValue('status', OrderStatus::Pending)
            ->badgeTone('warning')
            ->withCounts(),
        TableTab::make('recent', 'Last 7 Days')
            ->query(fn (Builder $q) => $q->where('ordered_at', '>=', now()->subDays(7)))
            ->sort('ordered_at', 'desc'),
    ];
}
```

When `$config->tabCounts(TabCountMode::Auto)` or `Grouped` is active, tabs using `matchesValue()` collapse into a single SQL `GROUP BY` query; custom `query()` tabs run only when `withCounts()` is enabled.

### `summarize()` & Currency Grouping

Attach one or more `Summarizer` instances (`Sum`, `Average`, `Min`, `Max`, `Count`, `CustomSummary`) to any column with `SummaryScope::Filtered`, `SummaryScope::Page`, or `SummaryScope::Both`. Tabula batches SQL footer aggregates per scope into **1 SQL query per scope**:

```php
MoneyColumn::make('amount_cents', 'Amount')
    ->currencyColumn('currency')
    ->inCents()
    ->summarize([
        Sum::make('Total')->scope(SummaryScope::Both)->groupByCurrency(),
        Average::make('Avg')->scope(SummaryScope::Filtered),
    ]);
```

Pair `summarize()` (and per-summarizer `->comparison(...)` rules) with `$config->periodComparison(...)` when you want automatic `MoM` / `QoQ` / `YoY` / custom prior-period variance badges and intra-window sparklines (see [Period-over-Period Comparison Overlay](07-details-view-modes-and-power-ux.md#period-over-period-comparison-overlay-tableconfigperiodcomparison)).

---

**Next:** [05 · Actions, Selection & Prefill](05-actions-selection-and-prefill.md) · [Guardrails & Timeouts](09-security-datasources-cli-and-testing.md#tableguardrails--statement-timeouts)

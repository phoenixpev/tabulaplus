# Row Details, View Modes & Power UX

Complex operational workflows quickly outgrow flat paginated tables—teams need expandable details with nested child tables, alternative views (Kanban, Calendar, Timeline, Gantt, Grid, Map), multi-cell batch staging, row pinning, collaborative edit locks, drag-to-reorder sequences, and signed read-only embeds. Tabula implements these capabilities natively inside `AbstractTable` and lazy-loaded async Vue components.

---

## Expandable Rows & Nested Sub-Tables

Return an `ExpandableRow` from `AbstractTable::rowComponent()` to inspect records inline or in a slide-over drawer (`DetailPresentation::Inline` \| `SlideOver`), either lazily via `GET {uri}/row/{rowKey}/details` (`ExpandMode::Lazy`) or hydrated upfront (`ExpandMode::Eager`):

```php
use App\Models\Order;
use App\Tables\OrderItemsTable;
use Tabula\Components\ExpandableRow;
use Tabula\Details\DetailStat;
use Tabula\Details\RowDetail;
use Tabula\Enums\DetailPresentation;
use Tabula\Enums\ExpandMode;

public function rowComponent(): ?ExpandableRow
{
    return ExpandableRow::make()
        ->mode(ExpandMode::Lazy)
        ->presentation(DetailPresentation::SlideOver)
        ->drawerWidth('xl')
        ->allowMultiple(false)
        ->detail(static function (RowDetail $detail, Order $order): void {
            $detail
                ->heading("Order {$order->order_number}")
                ->stats([
                    DetailStat::make('Status', $order->status->label())->tone('info'),
                    DetailStat::make('Items', $order->items()->count()),
                ])
                ->keyValue([
                    'Customer' => $order->customer_name,
                    'Shipping Address' => $order->shipping_address,
                ], heading: 'Order Info')
                ->subTable('items', OrderItemsTable::class, heading: 'Line Items');
        });
}
```

### How `tb_sc_` Scoped Sub-Tables Stay Secure

Inside `OrderItemsTable::query()`, read the parent model via `$this->context()->parent('order')`, which `ScopedTableResolver` and `TableContext::withBoundParent()` bind automatically when resolving each sub-table link. `SubTableScopeToken` mints an AES-256-CTR + HMAC-SHA256-SIV `tb_sc_` token whose associated data (AAD) binds to `(rootTableName, routeScope)` (with optional `bind_row_keys_to_user` actor binding on the embedded `tb1_` `row_key` tokens) and enforces `config('tabula.expandable.max_nesting_depth', 2)`. All sub-table GET/SET/Action/Export/Import requests route automatically through `{uri}/scoped/{scope}/...` (`TableSubTableController`), preventing tampered parent IDs from leaking sibling records.

Row details can also include custom registered Vue panels via `->component('app:order-map', [...])`, an approval timeline via `->approvalTrail($chain)` (`<TableApprovalTrail>`), an embedded lazy field-level change history feed via `->changeHistory(perPage: 20, showPointInTimeDiff: true)` (`<TableChangeHistoryPanel>`), nested `->tabs([...])`, plus scoped `->actions([...])`.

---

## All 12 View Modes & Chronological Date-Window Pagination

Declare alternate presentations via `AbstractTable::viewModes()`. Tabula lazy-loads every view component via `defineAsyncComponent`:

| PHP Class (`Tabula\Views\Modes\...`) | Purpose & Key Options |
| --- | --- |
| `TableView` | Standard data table grid (`default()`) |
| `TreeGridView` | Hierarchical parent-child tree-grid (`lazy`, `eager`, `parentColumn`, `materializedPath`, `nestedSet`, `includeAncestorsOnMatch`, `rollups`, `rollupUsing`, `reparentable`) |
| `PivotView` | Interactive cross-tab / pivot matrix (`dimensions`, `rowDimensions`, `columnDimensions`, `measures`, `defaultRows`, `defaultColumns`, `defaultMeasures`, `allowCalculations`, `defaultCalculation`, `showRowTotals`, `showColumnTotals`, `showGrandTotal`, `allowDrillThrough`, `allowInEmbeds`) |
| `ListView` | Compact media list (`titleColumn`, `subtitleColumn`, `avatarColumn`, `badgeColumns`, `timestampColumn`, `metaColumns`) |
| `SplitInboxView` | Split master list + live right-hand detail pane (`listWidth`, `titleColumn`, `subtitleColumn`, `badgeColumns`, `timestampColumn`) |
| `GridView` | Responsive card layout (`columns(sm: 1, md: 2, lg: 3)`, `itemsPerRow()`, `rowsPerPageOptions()`, `defaultRowsPerPage()`, `titleColumn`, `subtitleColumn`, `badgeColumn`, `coverColumn`, `metaColumns`) |
| `KanbanView` | Drag-and-drop columns grouped by field/enum (`groupBy`, `columns`, `cardTitle`, `cardSubtitle`, `cardMeta`, `swimlaneBy`, `allowDynamicGroupBy`, `allowDynamicSwimlaneBy`, `subtotal`, `perColumnLimit`, `onMove`, `authorizeMove`) |
| `CalendarView` | Month/week/day/quarter grid (`dateColumn`, `endDateColumn`, `titleColumn`, `toneColumn`, `defaultGranularity`, `onReschedule`, `authorizeReschedule`) |
| `TimelineView` | Chronological bucketed timeline (`dateColumn`/`startDateColumn`, `endDateColumn`, `titleColumn`, `subtitleColumn`, `toneColumn`, `groupBucket`, `orientation(TimelineOrientation::Vertical\|Horizontal)`, `allowOrientationSwitch`, `defaultPeriod`) |
| `GanttView` | Resource-lane Gantt planning view (`startDateColumn`, `endDateColumn`, `resourceColumn`/`resourceRelation`/`resources`, `dependsOnColumn`/`dependsOnRelation`, `progressColumn`, `milestoneWhen`, `effortColumn`/`resourceCapacity`/`overloadThresholds`, `snapUnit`, `workingDays`, `onReschedule`, `onResize`/`resizeUsesReschedule`, `onReassign`, `validateResourceTarget`) |
| `MapView` | Geographic map view backed by `TabulaMapAdapter` (`latColumn`, `lngColumn`, `titleColumn`, `subtitleColumn`, `popupDetail`, `cluster`, `defaultCenter`, `filterByViewport`) |
| `CustomViewMode` | Arbitrary user layout (`CustomViewMode::make('heatmap')->component('app:view-heatmap')->props([...])->modifyQueryUsing(...)`, `aiType()`, `aiMetadata()`, `datePaginated()`) or scaffolded with `php artisan make:table-view` |

### Date-Paginated Calendar, Timeline & Gantt Windows

`CalendarView`, `TimelineView`, and `GanttView` automatically engage **date-window pagination**:
- Instead of numeric `page=1`, queries accept `date_start`, `date_end`, and `date_period` (`day` \| `week` \| `month` \| `quarter`) evaluated by `DateWindowResolver` in the table's timezone and bounded by `date_window_max_rows` (default `500`). For `GanttView`, `DateWindowResolver::applyOverlapRangeToQuery()` selects tasks whose `[startDateColumn, endDateColumn]` interval overlaps the active window (including open-ended tasks with `null` `endDateColumn` starting on or after `windowStart`).
- `meta.date_window` (`DateWindowMeta`) drives Previous / Today / Next navigation controls (`previousDateWindow()`, `nextDateWindow()`, `goToTodayDateWindow()`).
- Both PHP queries and Vue view components (`compareRowsChronologically()`) sort rows chronologically by `dateColumn` / `startDateColumn` ascending (and `endDateColumn` as secondary tie-breaker).
- Interactive drag-move (`KanbanView::onMove`), drag-reschedule (`CalendarView::onReschedule`), and Gantt mutations (`GanttView::onReschedule`, `onResize`, `onReassign`) submit `POST {uri}/set` with `operation: 'view_mode_action'` (via `invokeViewModeAction()`) and return `ComponentInteractionResult` (`updated($row)`, `refreshTable()`, or `none()->status('warning')->message(...)`, optionally with `undoable()` backed by `TableViewMode::undo()`).

### Resource Planning & Gantt View (`GanttView`)

`GanttView` adds resource-grouped timeline bars, milestones, SVG dependency arrows, and capacity/overload indicators in a lazy `TableGanttView` (`tabula:view-gantt`) chunk:

- **Resource lanes & O(1) eager loading:** Group rows by attribute (`resourceColumn($col, $labelCol)`) or Eloquent relation (`resourceRelation($relation, $labelColumn, $keyColumn, $foreignKeyColumn)`), optionally declare fixed/ordered lanes via `resources(array|UnitEnum::class|Closure)`, customize `unassignedLabel()`, enable `allowUnassignedReassign()`, and toggle `collapsibleResources()`. `GanttView::applyEagerLoads()` attaches `resourceRelation` and `dependsOnRelation` automatically to avoid N+1 queries.
- **Dependencies, progress & milestones:** Encode task dependencies via `dependsOnColumn()` or `dependsOnRelation()` into type-preserving `tb1_` HMAC-SIV tokens in `meta.gantt.depends_on` (preserving `int` vs `string` primary key types and dropping self-references). Track completion with `progressColumn()` (clamped `0..100`) and render diamond milestones with `milestoneWhen(bool|Closure)`.
- **Capacity & working calendar:** Configure `effortColumn('hours', 'h')`, `resourceCapacity($capacity, per: 'day'|'week')`, `overloadThresholds(warning: 0.85, danger: 1.0)`, `snapUnit('day'|'hour')`, `workingDays([1, 2, 3, 4, 5])`, `defaultPeriod()` / `allowedPeriods()`, and `showTodayLine()`.
- **Fail-closed mutations & read-only embeds:** `reschedule`, `resize` (or `resizeUsesReschedule(true)`), and `reassign` enforce `authorizeReschedule()` / `authorizeResize()` / `authorizeReassign()` (falling back to Policy `'update'` when `$config->usePolicy(...)` is active), `RowLockManager`, `_version` concurrency, `resources()` allowlists, and optional `validateResourceTarget()`. `TablePayloadSerializer::stripPayloadForEmbed()` forces `can_reschedule`, `can_resize`, and `can_reassign` to `false` in signed embeds.

### Grid Card Pagination (`GridView`)

`GridView` supports row-aligned card pagination helpers that keep card rows flush across responsive breakpoints:

- `itemsPerRow(int $count, ?int $sm = null, ?int $md = null, ?int $lg = null)` clamps card column counts to `1..6`.
- `rowsPerPageOptions(array $options)` *(defaults to `[2, 3, 4, 6]`)* filters candidate row counts against `rows * items_per_row <= $config->getMaxPerPage()`, and `defaultRowsPerPage(int $rows)` selects the initial row count.
- When `mode !== 'none'`, the wire `meta.grid_pagination` object exposes `items_per_row`, `rows_per_page`, `rows_per_page_options`, and `items_per_page`, while `<TablePagination>` labels per-page choices as `"{rows} ({items} items)"`.

### Hierarchical Tree-Grid View (`TreeGridView` / `TableConfig::tree()`)

`TreeGridView` renders recursive self-referencing parent-child records inside the full table column layout without altering flat tables: tables without a `TreeGridView` execute zero CTEs, omit `_tree` row metadata, and keep `endpoints.tree_children = null`. The Vue view (`TableTreeGridView.vue`) loads lazily via `defineAsyncComponent`.

```php
use App\Models\Account;
use Illuminate\Http\Request;
use Tabula\Enums\Aggregate;
use Tabula\Enums\TreeSearchBehavior;
use Tabula\Enums\TreeSelectionMode;
use Tabula\Summaries\Sum;
use Tabula\Tree\TreeRollup;
use Tabula\Views\Modes\TreeGridView;

public function viewModes(): array
{
    return [
        TreeGridView::make()
            ->default()
            ->lazy(childrenPerPage: 50)            // or ->eager(maxNodes: 2000, defaultExpandedDepth: 1)
            ->parentColumn('parent_id')             // or ->materializedPath('path', '/') / ->nestedSet('_lft', '_rgt')
            ->hierarchyColumn('name')               // Optional explicit column hosting chevron + connectors
            ->orderColumn('sort_order')
            ->childrenRelation('children')          // Optional: switches batched GROUP BY child counts to withCount()
            ->maxDepth(8)                           // Clamped against config('tabula.tree.max_depth_limit', 20)
            ->searchBehavior(TreeSearchBehavior::RetainAncestors) // or FlatMatches / ->includeAncestorsOnMatch(false)
            ->selectionMode(TreeSelectionMode::Independent)       // or CascadeDescendants
            ->rollups([
                'budget' => TreeRollup::fromSummarizer(Sum::make('Total Budget'))->selfAndDescendants(),
                'leaf_count' => TreeRollup::make(Aggregate::Count)->descendantsOnly(),
            ])
            ->reparentable(true)
            ->allowRootDrop(true)
            ->canAcceptChildren(fn (Account $target): bool => ! $target->is_archived)
            ->authorizeReparent(fn (Account $source, ?Account $target, Request $request): bool => $request->user()?->can('update', $source) ?? false)
            ->allowUndo(true, ttlSeconds: 30),
    ];
}
```

Or configure concisely inside `configure(TableConfig $config)` via `$config->tree(fn (TreeGridView $t) => $t->lazy())`. An explicit `TreeGridView` returned from `viewModes()` takes precedence over `TableConfig::tree()`.

- **Loading Modes & Endpoints:**
  - `lazy(childrenPerPage: 50)` paginates root nodes on the main GET/Inertia payload and fetches direct child pages from `GET {uri}/tree/{rowKey}/children` (or `{uri}/scoped/{scope}/tree/{rowKey}/children` inside `ExpandableRow` sub-tables) inside `TableGuardrails::maxExecutionMs()` query timeouts. Pass `?unfiltered=1` when expanding matched ancestor branches to load unfiltered siblings while strictly preserving `$table->query()`, `beforeQuery()`, and active `tab`.
  - `eager(maxNodes: 2000, defaultExpandedDepth: 0)` streams bounded DFS trees up to `min($maxNodes, config('tabula.tree.max_eager_nodes_limit', 10000))` and sets `meta.tree.truncated = true` when capped. Both lazy and eager strategies work identically on Eloquent models and `CollectionDataSource`.
- **Storage Models & Dialect-Safe CTEs:** Supports `TreeStorage::AdjacencyList` (with optional `->rootValue(0)` or `->rootQuery(...)`), `TreeStorage::MaterializedPath` (path-only, no `parent_id` column required), and `TreeStorage::NestedSet` (`_lft`/`_rgt`-only, no `parent_id` column required). All recursive CTEs and ancestor/rollup queries wrap `$table->query()` in a scoped subquery so tenant predicates, soft deletes, and tabs are never bypassed across SQLite, MySQL, MariaDB, and PostgreSQL, with cycle-visited tracking and hard depth bounds.
- **Ancestor-Retaining Search, Rollups & Reparenting:**
  - With `TreeSearchBehavior::RetainAncestors`, matched rows mark `_tree.matched = true` while in-scope ancestor paths mark `_tree.is_ancestor_context = true` and `_tree.expanded = true`.
  - `TreeRollup` (or `->rollupUsing(fn (Collection $nodes, TableQueryContext $ctx) => ...)`) attaches computed branch summaries to `_tree.rollups` (omitted on pure leaves unless `->includeInLeaves()` is enabled) and refreshes ancestor `affected_rows` automatically on inline `component_interaction` / `batch_component_interaction` and `reparent_row` mutations. Rollups automatically filter out keys targeting hidden columns (`!$column->isVisible($request)`) and `MaskedTextCell` columns (unless `allowsExportUnmasked($request)` on non-embed routes; stripped unconditionally on signed public embeds).
  - `reparent_row` (`POST {uri}/set`) validates HMAC-SIV `tb1_` keys, loads both nodes strictly via `$table->query()`, enforces `PolicyResolver::authorizeTreeReparent()` (`'update'` on source; `'view'` or `'update'` on target when `->requireTargetUpdatePolicy(true)` is set) **before** `_version` checks and `RowLockManager`, supports Precognition and `Idempotency-Key`, blocks self/descendant cycles (`422 tree_cycle_detected`), disallowed targets (`422 tree_invalid_target`), and depth overflows (`422 tree_max_depth_exceeded`) transactionally with deterministic `ORDER BY pk ASC FOR UPDATE` locking on MySQL/MariaDB/PostgreSQL, dispatches `TableRowReparented`, and issues single-use `UndoTokenStore` tokens (`tree:reparent` on `POST {uri}/action`).
- **Accessibility, Coexistence & Indexes:**
  - Renders with WAI-ARIA `role="treegrid"` (`aria-level`, `aria-setsize`, `aria-posinset`, `aria-expanded`), RTL-aware CSS logical indentation (`padding-inline-start`), drag-and-drop 3-zone drops (`before` / `inside` / `after`), an accessible Move dialog (`data-tabula-tree-move-btn`), and keyboard navigation (`ArrowUp`/`ArrowDown`/`Home`/`End`, RTL-aware `ArrowRight`/`ArrowLeft` expand/collapse, `*` expand siblings, `Space`/`x` select, and `Alt+ArrowUp`/`Alt+ArrowDown` sibling reordering when `orderColumn()` is set). Suppresses active `RowGroup` grouping while remaining compatible with `ExpandableRow` row details, inline cell editing, and column pinning.
  - Recommended composite database indexes: `(tenant_id, parent_id, sort_order)` for Adjacency List, `(tenant_id, path)` for Materialized Path, and `(tenant_id, _lft, _rgt)` for Nested Set.

### Interactive Pivot / Cross-Tab View (`PivotView`)

Add `PivotView` to `viewModes()` to render a server-aggregated cross-tab matrix (`tabula:view-pivot`, lazy-loaded via `TablePivotView.vue`) over Eloquent, `QueryBuilderDataSource`, or `CollectionDataSource` tables:

```php
use Tabula\Enums\DateBucket;
use Tabula\Enums\PivotCalculation;
use Tabula\Pivot\PivotDimension;
use Tabula\Pivot\PivotMeasure;
use Tabula\Views\Modes\PivotView;

public function viewModes(): array
{
    return [
        TableView::make()->default(),
        PivotView::make()
            ->dimensions([
                PivotDimension::make('region', 'Region'),
                PivotDimension::make('status', 'Status')->enum(OrderStatus::class),
                PivotDimension::date('ordered_at', 'Order Month', DateBucket::Month),
            ])
            ->defaultRows(['region'])
            ->defaultColumns(['status'])
            ->measures([
                PivotMeasure::sum('revenue', 'amount_cents', 'Revenue')->format('money')->currency('USD')->inCents(),
                PivotMeasure::count('orders', label: 'Orders'),
            ])
            ->defaultMeasures(['revenue', 'orders'])
            ->allowCalculations([
                PivotCalculation::Value,
                PivotCalculation::PercentOfRow,
                PivotCalculation::PercentOfColumn,
                PivotCalculation::PercentOfGrandTotal,
            ])
            ->allowDrillThrough(true)
            ->allowInEmbeds(false), // Default false; strips PivotView from publicEmbed() unless opted in
    ];
}
```

- **Dimensions, measures & reuse:** `PivotDimension` accepts `make()`, `date()`, or `fromRowGroup(RowGroup)` (rejecting empty or comma-containing keys), plus optional `jsonPath()`, `enum()`, `labelResolver()`, `direction()`, `filterKey()`, and `authorize()`. `PivotMeasure` supports `sum()`, `avg()`, `min()`, `max()`, and `count()`, formatting as `'number'`, `'money'` (`currency()`, `currencyColumn()`, `inCents()`, `decimals()`), or `'percent'`, and automatically integrates with [Multi-Currency FX Normalization](10-fx-feeds-portals-triggers-and-hygiene.md#1-multi-currency-fx-normalization-tableconfigfx) when active. Sensitive / `MaskedTextCell` columns are automatically excluded.
- **Explicit empty-axis overrides:** `PivotQueryResolver` distinguishes omitted `view_options.rows` / `view_options.cols` (which fall back to `defaultRows()` / `defaultColumns()`) from explicit empty arrays (`rows: []` or `cols: []`), allowing users to clear an entire axis down to a grand-total or single-axis summary without snapping back to defaults. Row and column dimensions must remain disjoint (`viewOptionValidationRules()` rejects overlap), and sorting supports `'label'`, `'total:<measure>'`, or `'col:<colPath>:<measure>'`.
- **Bounded queries & row windowing:** `PivotQueryResolver` runs at most 3 bounded SQL queries (distinct column tuples, distinct row tuples, cell aggregation) capped by `tabula.pivot.*` (`max_row_dimensions: 3`, `max_col_dimensions: 2`, `max_measures: 4` / hard `6`, `max_rows: 200` / hard `500`, `max_columns: 50` / hard `100`, `max_cells: 10000` / hard `25000`) and flags `truncated_rows` / `truncated_columns` / `truncated_cells` (`[data-tabula-pivot-truncated]`). On the frontend, `TablePivotView` automatically switches to virtual row windowing once flattened visible rows exceed **80 rows** (`PIVOT_WINDOW_THRESHOLD = 80`, overscan `12`).
- **Drill-through & embed policy:** When `allowDrillThrough(true)` is enabled, `PivotView` resolves fail-closed filter bindings through `ChartCrossFilterResolver::resolveBindingForTarget()`; clicking a pivot cell switches back to table mode with the cell's row + column dimension filters applied. `allowInEmbeds()` defaults to `false`, stripping `PivotView` from signed `publicEmbed()` payloads unless explicitly opted in.

---

## Row Grouping (`RowGroup`) & Chart Strip (`ChartSeries`)

### Server-Side Multi-Level `RowGroup`

Offer single- or multi-level collapsible grouped tables with exact weighted SQL group rollups via `groupByOptions()` and `$config->maxGroupLevels(...)`:

```php
use Tabula\Enums\DateBucket;
use Tabula\Grouping\RowGroup;
use Tabula\TableConfig;

public function configure(TableConfig $config): void
{
    $config->maxGroupLevels(3); // Defaults to config('tabula.grouping.max_levels', 3); clamped to hard_max_levels (5)
}

public function groupByOptions(): array
{
    return [
        RowGroup::make('region', 'Region'),
        RowGroup::make('status', 'Status')->enum(OrderStatus::class),
        RowGroup::date('ordered_at', 'Order Month', DateBucket::Month),
        RowGroup::make('priority', 'Priority Tier')->jsonPath('priority_tier'),
    ];
}
```

- **Key rules & state serialization:** `RowGroup` keys cannot contain commas (`InvalidArgumentException` on `make()`/`key()`) because multi-level grouping encodes ordered levels as a comma-delimited string in `state.group_by` (for example `'region,status'`). When more than one level is active, `TableQueryState::toArray()` also emits the parsed `state.group_by_levels` list (`['region', 'status']`), and `schema.max_group_levels` exposes the active cap (`1` when multi-level grouping is inactive or fewer than two options exist).
- **Weighted rollups & truncation banner:** `GroupSummaryResolver::resolveMulti()` computes leaf groups in a single bounded `GROUP BY` query (`tabula.grouping.max_groups`, default `500`), folds leaves into nested ancestor trees with collision-free URL-encoded paths (`encodePath()`) and exact weighted `AVG` rollups (`SUM` / `COUNT`), and bounds `CustomSummary` callbacks to `tabula.grouping.max_custom_summary_nodes` (default `50`). When matched leaf groups exceed `max_groups`, the payload sets `meta.groups_truncated = true` so the UI displays a truncation banner alongside `<TableGroupByControl>`.

### Reactive `ChartSeries` (`charts()`) & Click-to-Cross-Filter (`ChartCrossFilterResolver`)

Declare up to `config('tabula.charts.max_buckets', 60)` server-computed chart buckets rendered lazily in `<TableChartStrip>` (with optional `#chart-{key}` Vue slots for Chart.js/ECharts). Opt into interactive click-to-cross-filter on any series with `crossFilterable()` or `filterBy()`:

```php
use Tabula\Charts\ChartSeries;
use Tabula\Enums\Aggregate;
use Tabula\Enums\ChartType;
use Tabula\Enums\DateBucket;

public function charts(): array
{
    return [
        ChartSeries::make('revenue_by_status', 'Revenue by Status')
            ->type(ChartType::Donut) // Bar, Line, Area, Donut
            ->groupByEnum('status', OrderStatus::class)
            ->aggregate(Aggregate::Sum, 'amount_cents')
            ->formatAsMoney('USD')
            ->crossFilterable(), // Auto-matches visible Select/MultiSelect/Boolean/DateRange filter on 'status'

        ChartSeries::make('revenue_trend', 'Daily Revenue')
            ->type(ChartType::Bar)
            ->groupByDate('ordered_at', DateBucket::Day)
            ->aggregate(Aggregate::Sum, 'amount_cents')
            ->formatAsMoney('USD')
            ->filterBy('ordered_at'), // Explicit filter key + optional fn ($rawKey, $req) => ... transform
    ];
}
```

- **Fail-closed binding (`ChartCrossFilterResolver`):** Only visible `SelectFilter` (`select` / `multi_select`), `BooleanFilter` (`boolean`), and `DateRangeFilter` (`date_range`, requiring a `DateBucket` or explicit transform) filters are allowlisted. Auto-matching fails closed (emits no cross-filter metadata) if zero or multiple candidate filters match a column, or if the column/filter is sensitive under a stripped embed.
- **Toggle semantics:** Clicking a bar, point, donut slice, or legend entry computes an atomic filter patch (`resources/js/utils/chartCrossFilter.ts`): scalar filters (`select`, `boolean`, `date_range`) toggle on/off; `multi_select` filters toggle membership in the selected array; multi-series composite points toggle both bucket and series filters together while keeping the series filter active if other buckets remain selected.
- **Keyboard & ARIA accessibility:** In `<TableChartRenderer>`, SVGs with interactive cross-filter points switch from `role="img"` to `role="group"` so assistive tech can reach child interactive elements (`role="button"`, `tabindex="0"`, `:aria-pressed`, `Enter`/`Space` activation), mirrored by keyboard-accessible legend buttons. `<TableChartStrip>` announces every filter apply/clear action via a polite `aria-live="polite"` region (`[data-tabula-charts-announcement]`).

---

## Batch Cell Editing, Offline Queue & Presence Locks

### Batch Cell Editing (`allowBatchCellEditing`)

```php
$config->allowBatchCellEditing(enabled: true, transactional: true, maxChangesPerBatch: 200);
```

Users stage multiple inline cell edits offline or across cells without immediate HTTP round trips, guarded by `beforeunload` + Inertia router navigation guards when `hasUnsavedChanges` is true. Clicking **Save changes** in `<TableBatchEditBar>` sends `POST {uri}/set` (`operation: 'batch_component_interaction'`), authorizing **every** targeted row before checking `_version` or executing updates.

> [!IMPORTANT]
> **Upgrade note — `tabula.security.strict_batch_cell_editing_gate` (default `false`):** For backwards compatibility with tables that call `batch_component_interaction` directly without opting into `$config->allowBatchCellEditing(true)`, `TableSetController` allows `batch_component_interaction` unless the table explicitly disabled batch editing (`allowBatchCellEditing(false)`) OR `config('tabula.security.strict_batch_cell_editing_gate')` (`TABULA_STRICT_BATCH_CELL_EDITING_GATE`) is set to `true`. In strict mode (`true`), any table that has not explicitly enabled `allowBatchCellEditing(true)` (or `allowSpreadsheetEditing(true)`) rejects `batch_component_interaction` with `403`. Enable `TABULA_STRICT_BATCH_CELL_EDITING_GATE=true` in new deployments after confirming all batch-editing tables opt in explicitly.

### Spreadsheet UX (`allowSpreadsheetEditing()`, Range Selection, Fill-Handle, Paste & Find/Replace)

Enable spreadsheet-grade grid editing in one call — or toggle capabilities individually via `allowRangeSelection()` and `allowFindAndReplace()`:

```php
$config->allowSpreadsheetEditing(
    allow: true,
    fillHandle: true,         // Requires rangeSelection + batchCellEditing
    multiCellPaste: true,     // Requires rangeSelection + batchCellEditing
    findReplace: true,        // Ctrl+F find; Ctrl+H replace requires batchCellEditing
    transactional: true,
    maxChangesPerBatch: 200,
);
```

- **Range Selection (`useGridRangeSelection`):** Click, `Shift+Click`, pointer drag, and RTL-aware `Shift+Arrow` keyboard anchoring select rectangular cell ranges across editable and read-only cells, with `Ctrl+C` / `Cmd+C` copying RFC-4180 TSV (`serializeRangeToTsv()`) while preserving the `MaskedTextCell` zero-leak invariant (masked cells copy masked text only, never revealed or dirty values).
- **Drag Fill-Handle (`useSpreadsheetEditing`):** Renders an accessible `24×24px` (`h-6 w-6`) corner hit target at the bottom-right of the active selection. Pointer-dragging extends values or auto-detected linear numeric/date series (`detectFillSeries()`); clicking or pressing `Enter`/`Space` opens a keyboard menu for **Fill Down (`Ctrl+D` / `Cmd+D`)** and **Fill Right (`Ctrl+R` / `Cmd+R`)**. All fill changes stage exclusively through `useBatchCellEditing` and respect `maxChangesPerBatch` and single-step undo.
- **Multi-Cell Excel/TSV Paste:** `streamTsvClipboard()` parses clipboard payloads in a single linear pass, coercing pasted text into target column types (`EditableTextCell`, `EditableNumberCell`, `EditableMoneyCell` with ISO-4217 minor-unit exponents, `EditableDateCell`, `SelectCell`, `ToggleCell`/`CheckboxCell`) while skipping masked, locked, unauthorized, non-editable, and uncoercible cells with categorized skip counts. Exceeding `maxChangesPerBatch` short-circuits and refuses the entire paste **before** staging any cell; valid pastes exceeding **25 cells** (`DEFAULT_LARGE_PASTE_CONFIRM_THRESHOLD = 25`) pause for explicit confirmation in an accessible `role="alertdialog"` banner (`[data-tabula-large-paste-confirm]`).
- **Find & Replace (`Ctrl+F` / `Ctrl+H`, `<TableFindReplaceBar>`, `useGridFindReplace`):** Searches loaded rows across all cells or the active selection with case-sensitive, whole-cell, and optional regex modes, cycling matches via `Enter`/`Shift+Enter` and closing with `Escape`. Regex input is bounded client-side by `validateSafeRegex()` (`MAX_SAFE_REGEX_LENGTH = 128` chars, `MAX_SAFE_REGEX_QUANTIFIERS = 6`, `MAX_SAFE_REGEX_INPUT_LENGTH = 1024`, quantifier upper bound `<= 100`, and nested-quantifier ReDoS rejection). Replace / Replace All stages changes through `useBatchCellEditing` and never modifies masked, locked, or unauthorized cells.

### Row Pinning

Allow users to pin key rows to top/bottom (`$config->allowRowPinning(true)`) or auto-pin via predicate (`$config->pinRowWhen(fn (Order $o) => $o->is_urgent, 'top')`). Pinned rows are cached client-side across pagination. To let users pin or unpin rows from natural-language prompts too, opt in to AI row pinning via `$config->ai(fn (AiConfig $ai) => $ai->pinRows(true, maxRows: 10))`.

### Collaborative Presence Locks (`lockOnEdit`)

```php
$config->lockOnEdit(ttlSeconds: 60, heartbeatSeconds: 20, blockOtherEditors: true, enabled: true);
```

Requires an authenticated user. Acquires short-lived leases via `POST {uri}/set` (`acquire_lock` / `heartbeat_lock` / `release_lock`), releases reliably on tab close using CSRF-exempt signed `POST {uri}/lock/release` (`navigator.sendBeacon`), and blocks conflicting concurrent writers with HTTP `409` (`code: "row_locked"`) when `blockOtherEditors: true`.

### Contextual Row & Cell Comments (`TableConfig::comments()`)

Row and cell comments are **strictly opt-in** (`tabula.comments.driver` defaults to `'null'` and tables without `$config->comments(...)` execute zero comment queries, emit `capabilities.comments = false`, omit comment routes unless enabled, and load **0 KB** of comment UI code):

```php
use App\Models\User;
use Illuminate\Http\Request;
use Tabula\Comments\CommentsConfig;
use Tabula\Comments\DTO\MentionCandidate;
use Tabula\Comments\DTO\MentionContext;
use Tabula\Filters\CommentsFilter;

public function configure(TableConfig $config): void
{
    $config->comments(
        CommentsConfig::make()
            ->driver('database') // overrides tabula.comments.driver ('null' | 'database' | 'array' | custom)
            ->allowCellComments(true)
            ->excludeColumns(['internal_notes']) // MaskedTextCell & sensitive/hidden columns are always blocked
            ->allowReplies(true)
            ->allowResolve(true)
            ->trackUnread(true)
            ->allowEditWindowMinutes(15) // null = unlimited, 0 = disabled
            ->allowAuthorDelete(true)
            ->allowModeratorEdit(false)
            ->drawerWidth('lg') // 'md' | 'lg' | 'xl' | '2xl'
            ->mentions(function (string $query, MentionContext $ctx, int $limit): array {
                return User::query()
                    ->where('team_id', $ctx->tenantScope)
                    ->where('name', 'like', "%{$query}%")
                    ->limit($limit)
                    ->get()
                    ->map(fn (User $u) => new MentionCandidate(
                        id: (string) $u->getKey(),
                        label: $u->name,
                        handle: $u->handle,
                        avatarUrl: $u->avatar_url,
                        subtitle: $u->title,
                    ))
                    ->all();
            })
            ->authorizeCreate(fn (Request $req): bool => $req->user() !== null)
            ->authorizeResolve(fn (Request $req, $row, $comment): bool => $req->user() !== null)
            ->authorizeModerate(fn (Request $req): bool => $req->user()?->hasRole('admin') ?? false),
    );
}

public function filters(): array
{
    return [
        CommentsFilter::make('comments'),
        CommentsFilter::hasUnresolved(),
    ];
}
```

- **Zero-N+1 batched page hydration:** `CommentService::summarizeForPage()` fetches counts, unresolved counts, unread flags, and per-cell summaries for all visible rows in **1 batched `CommentStore::summarizeForRows()` query**, attaching `_comments` to each row payload (and refreshing single-row summaries on mutation responses). Signed public embeds (`publicEmbed()`) always strip comment payloads and block comment routes.
- **Tenant-scoped `@mentions` & profile sanitization:** Configure `mentions()` with a `MentionCandidateResolver` (implementing both `search()` and `resolveByIds()`), a `Closure(string $query, MentionContext $context, int $limit): list<MentionCandidate>`, or a class-string. Submitted `mention_ids` are authoritatively re-validated server-side against `MentionCandidateResolver` (invalid or cross-tenant IDs are silently dropped), and `MentionCandidate::sanitizeAvatarUrl()` permits only `http(s)://` URLs or single-slash relative paths.
- **Cross-references:** See [`CommentsFilter`](04-filtering-searching-sorting-pagination.md#built-in-filter-types-11-classes) for SQL `EXISTS` filtering, [`CommentStore` Drivers & Migrations](06-views-drivers-exports-and-imports.md#commentstore-drivers--migrations) for database tables and `tabula:prune` retention, [Frontend Headless & Lazy Comment Components](08-frontend-transports-and-theming.md#pure-headless-mode-tabulaheadless--useservertable) for `useTableComments` / `<TableCommentsDrawer>` / `<TableCellCommentPopover>`, and [Security, Events & `Tabula::fakeComments()`](09-security-datasources-cli-and-testing.md#policy-authorization--weakmap-memoization) for `CommentColumnGuard` and policy/testing helpers.

---

## Live Polling, Echo Broadcasts, Reordering & UX Shortcuts

- **Polling:** `$config->poll(seconds: 30, pauseWhenHidden: true)` pauses automatically when the tab is hidden, offline, or an overlay modal/drawer is open (`registerActiveOverlay`).
- **Laravel Echo / Reverb Live Updates:** Add the `BroadcastsTableUpdates` trait to an Eloquent model and configure `$config->listen("orders.team.{$teamId}", ['updated', 'created', 'deleted'], BroadcastMode::Banner | AutoRefresh | PatchRow)` (wire your Echo instance into `TabulaPlugin` or `options.echo`).
- **Drag-and-Drop Reordering:** `$config->reorderable(column: 'sort_order', saveUsing: ..., allowWhileFiltered: false)` enables accessible pointer drag handles plus Alt+ArrowUp/Down keyboard moves (`moveRow()`), persisting sequentially via `POST {uri}/set` (`operation: 'reorder'`).
- **Power Productivity:** Enable `$config->commandPalette(true)` (`Ctrl/Cmd+K`), `$config->contextMenu(true)` (right-click row actions), `$config->allowClipboardCopy(true)` (TSV / Markdown / JSON copy), `$config->keyboardNavigation(true)`, and `CompareRowsAction` or `$config->allowRowComparison(...)` (`<TableCompareRowsModal>` diffing 2–4 rows by default via `tabula.ai.max_compare_rows`, hard-capped at `6`).

---

## User-Configurable Conditional Formatting Rules

Enable per-user and view-scoped row/cell highlighting rules without custom PHP deployments via `$config->allowConditionalFormatting()` *(disabled by default)*:

```php
use Illuminate\Http\Request;
use Tabula\Enums\FormattingMergeStrategy;
use Tabula\Enums\FormattingPrecedence;
use Tabula\Formatting\ConditionalFormattingRule;
use Tabula\TableConfig;
use Tabula\Views\PresetView;

public function configure(TableConfig $config): void
{
    $config
        ->allowSavedViews(true, allowShared: true)
        ->allowConditionalFormatting(
            enabled: true,
            maxRules: 20,
            maxConditionDepth: 2,
            maxPredicatesPerRule: 10,
            precedence: FormattingPrecedence::PhpWins,       // or UserWins
            mergeStrategy: FormattingMergeStrategy::FirstMatch, // or Merge
            allowRowScope: true,
            allowCellScope: true,
            allowColumnComparison: true,
            allowCuratedPalette: true,
            allowExportStyling: false,
            authorize: fn (Request $request): bool => $request->user() !== null,
        );
}

public function presetViews(): array
{
    return [
        PresetView::make('exceptions', 'Exceptions')
            ->formattingRules([
                ConditionalFormattingRule::row('over-budget', 'Over Budget')
                    ->whenColumn('actual_spend', '>', 'budget_amount')
                    ->tone('danger')
                    ->emphasis('border_start'),
                ConditionalFormattingRule::cell('due-soon', 'Due Within 3 Days', targetColumn: 'due_date')
                    ->when('due_date', 'within_days', 3)
                    ->andWhen('paid_at', 'is_null')
                    ->tone('warning')
                    ->indicator('badge', label: 'Due soon'),
            ]),
    ];
}
```

- **Zero-migration & zero-overhead design:** Rules persist inside existing `SavedViewData` (`state.formatting_rules`) and `ColumnPreferences` (`formatting_rules`) payloads with no database migrations. On read, rules evaluate purely in memory against serialized `TableRow.cells` (**zero extra SQL queries**); when disabled (`capabilities.conditional_formatting === false`), neither the lazy `<TableFormattingRulesModal>` component nor the `conditionalFormatting` evaluator chunk is fetched.
- **Column eligibility & `MaskedTextCell` safety:** `ConditionalFormattingFieldResolver` derives eligible fields (`number`, `date`, `boolean`, `enum`, `text`) and operators from visible columns. `MaskedTextCell`, `ActionButtonCell`, `AvatarCell`, `TagListCell`, and multi-`SelectCell` columns are excluded automatically; opt out any other column via `Column::allowConditionalFormatting(false)` (calling `allowConditionalFormatting(true)` on a `MaskedTextCell` throws `InvalidArgumentException`). `ConditionalFormattingSanitizer` enforces `422` validation on save (`TableSetController`), silently prunes stale/unauthorized/masked column references per viewer on read, and strips conditional formatting from `publicEmbed` payloads (`TablePayloadSerializer::stripPayloadForEmbed()`).
- **Injection-free styling & UI entrypoints:** Styles accept only allowlisted semantic tones (`neutral`, `info`, `success`, `warning`, `danger`, `muted`), curated palettes (`emerald`, `sky`, `amber`, `rose`, `indigo`, `violet`, `teal`, `slate`), emphases (`subtle`, `tinted`, `border_start`), font weights, text decorations, indicators (`dot`, `icon`, `badge`), and plain-text tooltips. Users open the rule builder from the toolbar trigger (`[data-tabula-formatting-trigger]`), a column header menu (`[data-tabula-col-add-formatting]`), or the Command Palette; non-owners of locked team views or preset views open the drawer in read-only inspection mode with a one-click duplicate action.

---

## Period-over-Period Comparison Overlay (`TableConfig::periodComparison()`)

Period-over-period comparisons are **100% opt-in and zero-overhead when unconfigured or set to `ComparisonMode::Off`** (executing zero extra SQL queries, emitting `capabilities.period_comparison = false` and `schema.period_comparison = null`, and omitting `.comparison` keys across `meta`, `summaries`, `groups`, and `_cell_meta`). Configure them in `configure(TableConfig $config)` with `PeriodComparisonConfig`:

```php
use Tabula\Columns\MoneyColumn;
use Tabula\Comparison\PeriodComparisonConfig;
use Tabula\Enums\ComparisonFormat;
use Tabula\Enums\ComparisonMode;
use Tabula\Enums\ComparisonPolarity;
use Tabula\Enums\DatePreset;
use Tabula\Enums\ZeroBaselineBehavior;
use Tabula\Summaries\Sum;
use Tabula\TableConfig;

public function configure(TableConfig $config): void
{
    $config->periodComparison(
        PeriodComparisonConfig::make()
            ->dateColumn('ordered_at')
            ->dateFilterKey('ordered_at')
            ->allowedModes([
                ComparisonMode::PreviousPeriod,
                ComparisonMode::MonthOverMonth,
                ComparisonMode::QuarterOverQuarter,
                ComparisonMode::YearOverYear,
                ComparisonMode::Custom,
            ])
            ->defaultMode(ComparisonMode::Off)
            ->defaultWindow(DatePreset::ThisMonth)
            ->defaultPolarity(ComparisonPolarity::HigherIsBetter)
            ->defaultFormat(ComparisonFormat::DeltaAndPercent)
            ->zeroBaselineBehavior(ZeroBaselineBehavior::Na)
            ->sparklineBuckets(6) // 0 disables; non-zero clamps to 4..config('tabula.period_comparison.max_sparkline_buckets', 14)
            ->maxWindowDays(366)
            ->rowKeyMatcher(
                column: 'order_number',
                rowKeyResolver: static fn (Order $order): string => (string) $order->order_number,
            ),
    );
}
```

- **Column & summarizer rules:** Override defaults on any column via `Column::comparable(enabled: true, polarity: ComparisonPolarity::LowerIsBetter, format: ..., zeroBaseline: ..., sparkline: true, aggregate: 'sum')` or per summarizer via `Summarizer::comparison(...)`. Passing `comparable()` on a `MaskedTextCell` column (or assigning `MaskedTextCell` to a `comparable()` column) throws `InvalidArgumentException`, and `sensitive()` / `SummaryScope::Page` entries are excluded automatically.
- **Bounded server-side execution:** `DateWindowResolver::resolveComparisonWindow()` computes DST-safe, leap-year-safe, and month-end-safe `CarbonImmutable` bounds from either the linked visible `DateRangeFilter` (which `defaultWindow()` pre-populates when comparison is active and no range is selected) or an active date-paginated `ViewMode` (`CalendarView` / `TimelineView` / `GanttView`); if neither is active, it returns `meta.comparison.active = false` with `inactive_reason: 'no_active_date_range'` instead of comparing unfiltered rows against a windowed prior period. `PeriodComparisonResolver` runs prior-period footer aggregates (`SqlSummaryCompiler` + automatic `by_currency` segregation on `MoneyColumn`s with `currencyColumn`, never summing mixed currencies), optional group subtotal comparisons (skipped automatically on `DateBucket` groups over the same date column), batched `rowKeyMatcher` entity queries (with automatic `currency_mismatch` checks), and single-query `values` sparklines strictly inside `$table->query()`, `beforeQuery()`, read routing, and `TableGuardrails::runWithTimeout()` (`'comparison_ms'`).
- **State, embeds & exports:** URL params (`compare`, `compare_start`, `compare_end`, respecting `urlParamPrefix()`), `SavedViewData::sanitizeState()`, and `TableResponseCache` isolate comparison state automatically. `TablePayloadSerializer::stripPayloadForEmbed()` strips all comparison capabilities and payloads unless `->allowInEmbeds(true)` is configured explicitly, and `ExportConfig::includePeriodComparison(true)` appends DLP-safe `Prior`, `Δ`, and `Δ%` export columns with formula-safe sanitization.

---

## Public Signed Embeds (`publicEmbed`) & Response Caching (`cache`)

### Read-Only Public Embeds

```php
$config->publicEmbed(
    enabled: true,
    defaultTtlMinutes: 60,
    stripSensitiveColumns: true, // Strips MaskedTextCell columns + blocks sorting/filtering/grouping/charts on them
    authorizeSnapshot: fn (Request $req, ?string $snapshotId) => true,
);

// Generate signed embed JSON URL for dashboards/external widgets:
$url = OrdersTable::signedEmbedUrl(params: ['tab' => 'completed'], ttlMinutes: 30);
```

`TableEmbedController` (`GET {uri}/embed`) validates Laravel URL signatures and delegates to `TablePayloadSerializer::stripPayloadForEmbed()`, stripping all row/header/bulk actions, quick-create, exports, imports, AI & formula surfaces (`endpoints.ai_*`, `schema.ai`, `schema.formulas`, `capabilities.ai_*`, `capabilities.formula_columns_manage`), and mutation endpoints while enforcing `stripSensitiveColumns` on `MaskedTextCell` columns. `PivotView` (`allowInEmbeds(false)`) and FX normalization (`FxConfig::allowInEmbeds(false)`) are also stripped unless explicitly opted in.

> **Need external stakeholders to edit rows, comment, or upload documents?** Keep `publicEmbed()` strictly read-only and use [Scoped Interactive Partner Portals (`TableConfig::partnerPortal()`)](10-fx-feeds-portals-triggers-and-hygiene.md#3-scoped-interactive-partner-portals-tableconfigpartnerportal), which run on isolated `/portal/{portalToken}/*` routes with revocable sessions, optional email OTP, and dedicated `X-Tabula-Portal-Csrf` protection.

### Full-Payload Response Cache (`TableConfig::cache()`)

```php
$config->cache(ttlSeconds: 120, tags: ['orders'], varyByUser: true);

// Manually flush after external model writes:
OrdersTable::flushCache();
```

`TableResponseCache` keys cached payloads by epoch, route scope, validated `TableQueryState`, schema hash, actor scope (when `varyByUser: true`), and read-replica bypass tokens (`X-Tabula-Fresh: 1`), and flushes automatically on Tabula actions/interactions/imports/reorders.

---

## Schema-Constrained AI Assistant (`TableConfig::ai()`)

Opt in per table via `$config->ai()` and a configured `Tabula\Contracts\TableAiDriver` (`config('tabula.ai.driver')`, defaulting to `'null'`; built-in drivers include `'null'`, `'array'`, and opt-in `'gemini'`, with `GeminiAiDriver` and `ArrayFakeAiDriver` also implementing the segregated `Tabula\Contracts\TableAiActionDriver`, `Tabula\Contracts\TableAiBatchEditDriver`, `Tabula\Contracts\ConditionalFormattingAiDriver`, `Tabula\Contracts\TableAiFormulaDriver`, `Tabula\Contracts\SupportsAiSavedViews`, `Tabula\Contracts\SupportsAiQuickCreate`, `Tabula\Contracts\OutlierInvestigationAiDriver`, `Tabula\Contracts\TableAiSimulationDriver`, `Tabula\Contracts\TableAiApprovalTriageDriver`, and `Tabula\Contracts\DiagnosticsAiDriver` interfaces). Tabula never executes LLM-generated SQL or `eval()`: the AI driver receives only an actor-authorized, sensitivity-stripped schema or aggregate snapshot, and every proposed state change, layout tweak, action, cell draft, formatting rule, formula, saved view, quick-create draft, drill-down target, triage action, diagnostic remediation, or workflow pre-fill requires explicit human confirmation:

### Built-In `gemini` Driver (`GeminiAiDriver`)

To use Google Gemini without writing a custom driver, set `TABULA_AI_DRIVER=gemini` (or `$ai->driver('gemini')` per table) and configure `GEMINI_API_KEY`:

```dotenv
TABULA_AI_DRIVER=gemini
GEMINI_API_KEY=your-gemini-api-key
GEMINI_MODEL=gemini-3.5-flash-lite
# Optional metadata / tuning overrides:
# GEMINI_BASE_URL=https://generativelanguage.googleapis.com/v1beta
# GEMINI_NAME=tabula-app
# GEMINI_PROJECT_NAME=analytics
# GEMINI_PROJECT_NUMBER=123456789
# TABULA_AI_GEMINI_TIMEOUT=20
# TABULA_AI_GEMINI_CONNECT_TIMEOUT=5
# TABULA_AI_GEMINI_TEMPERATURE=0.1
# TABULA_AI_GEMINI_MAX_OUTPUT_TOKENS=2048
```

- Uses Laravel's built-in `Http` client with `x-goog-api-key` header authentication (never URL query params) and Draft 2020-12 `responseJsonSchema` structured outputs against `{base_url}/models/{model}:generateContent`.
- Fails closed with HTTP `503` (`ai_driver_unavailable`) when `api_key` is blank, validates HTTPS-only `base_url` and traversal-safe `model` identifiers, maps upstream `429` responses to `AiRateLimitException` (`Retry-After`), scrubs API keys/tokens from upstream errors (`502 ai_driver_error`), and records `usageMetadata` token counts into `TableAiQueryExecuted`.
- `AiManager::driver('gemini')` still respects custom overrides (`Tabula::extendAiDriver('gemini', ...)` and `tabula.ai.drivers.gemini.driver`) ahead of the built-in `GeminiAiDriver`.

### Custom Drivers & Per-Table `AiConfig`

```php
use App\Services\OpenAiTableDriver;
use Illuminate\Http\Request;
use Tabula\Ai\AiConfig;
use Tabula\Enums\ChartType;
use Tabula\Tabula;

// Register your application's TableAiDriver once (e.g., AppServiceProvider::boot):
Tabula::extendAiDriver('openai', fn ($app, array $cfg) => $app->make(OpenAiTableDriver::class));
```

```php
// Inside AbstractTable::configure(TableConfig $config):
$config
    ->allowSavedViews(true) // required for AI saved views
    ->allowRowPinning(true) // required for AI row pinning
    ->allowBatchCellEditing(enabled: true, transactional: true, maxChangesPerBatch: 200)
    ->ai(static function (AiConfig $ai): void {
        $ai->driver('openai') // optional override; falls back to config('tabula.ai.driver')
            ->query(true)
            ->columnVisibility(true) // opt-in AI column hide/show & ColumnSet switching (default: false)
            ->columnLayout(false) // opt-in AI column ordering, pinning, density & wrap ui_patch presets (default: false)
            ->viewNavigation(true) // opt-in AI view-mode switching, view_options & natural date windows (default: false)
            ->multiTurn(true, maxTurns: 5) // opt-in stateless client-held follow-up refinement (default: false; clamped 1..10)
            ->summarize(true)
            ->copyableBrief(enabled: true, defaultIncludeSnapshot: false, auditCopies: false)
            ->briefTitle('Orders Operations') // optional heading override (BiDi/control chars stripped, max 120 chars)
            ->importAssist(true)
            ->savedViews(true) // requires TableConfig::allowSavedViews(true) & SupportsAiSavedViews driver
            ->quickCreate(true) // opt-in quick-create draft pre-fill (default: false; requires SupportsAiQuickCreate driver)
            ->exportPrefill(true)   // optional opt-in AI pre-fill for export modal (default: false)
            ->schedulePrefill(true) // optional opt-in AI pre-fill for scheduled reports (default: false)
            ->alertPrefill(true)    // optional opt-in AI pre-fill for threshold alerts (default: false)
            ->pinRows(true, maxRows: 10) // capped at AiConfig::HARD_MAX_PIN_ROWS (25)
            ->pinRowSummaryColumns(['order_number', 'status', 'amount_cents'])
            ->authorizePinRows(fn (Request $req): bool => $req->user() !== null)
            ->compareRows(true) // auto-gates on authorized CompareRowsAction or $config->allowRowComparison(true)
            ->compareRowSummaryColumns(['order_number', 'status', 'amount_cents']) // optional max 3 preview summary keys
            ->authorizeCompareRows(fn (Request $req): bool => $req->user() !== null)
            ->actions(true)     // opt-in AI proposal support for rowActions() marked ->aiCallable()
            ->bulkActions(true) // opt-in AI proposal support for bulkActions() marked ->aiCallable()
            ->authorizeActions(fn (Request $req): bool => $req->user()?->can('run-actions') ?? false)
            ->authorizeBulkActions(fn (Request $req): bool => $req->user()?->can('run-bulk-actions') ?? false)
            ->maxActionAffectedRows(2000)
            ->actionPreviewColumns(['order_number', 'status', 'amount_cents'])
            ->actionTokenTtlSeconds(300)
            ->requireTypedConfirmForDanger(true)
            ->batchEdits(enabled: true, maxChanges: 50, requireTarget: false) // requires allowBatchCellEditing(true)
            ->conditionalFormatting(true) // opt-in; requires FEAT-06 conditional formatting enabled on TableConfig
            ->formulaColumns(true) // requires formula-columns config (FEAT-08 or ProvidesFormulaBridgeConfig) + authorization
            ->outlierInvestigation(true) // opt-in aggregate-only outlier & quality findings
            ->outlierMaxProfiledColumns(12)
            ->outlierMaxCards(3)
            ->outlierRowScanCap(10000)
            ->outlierSigmaThreshold(2.5)
            ->outlierMaxExecutionMs(3000)
            ->outlierCacheTtlSeconds(120)
            ->whatIfSimulation(true) // strictly opt-in (default: false)
            ->rowDrillDown(true) // opt-in; auto-gated on ExpandableRow and/or tableLinkBus
            ->rowDrillDownDetailTabs(['overview' => 'Overview', 'items' => 'Line Items'])
            ->rowDrillDownSubTables(['line_items' => 'Order Line Items'])
            ->rowDrillDownLinkBus(['invoices' => 'Invoices']) // true | false | target map
            ->rowDrillDownSummaryColumns(['order_number', 'customer_name', 'status', 'amount_cents'])
            ->rowDrillDownCandidateLimit(10) // clamped to 1..20 (HARD_MAX_DRILL_DOWN_CANDIDATES)
            ->approvalTriage(true) // opt-in; auto-gated on active approval chain + authenticated actor
            ->authorizeApprovalTriage(fn (Request $req): bool => $req->user() !== null)
            ->approvalTriageAmountColumn('amount_cents', divisor: 100, currencyColumn: 'currency', defaultCurrency: 'USD')
            ->approvalTriageHighValueThresholds(['USD' => 10_000, 'EUR' => 10_000])
            ->approvalTriageDueSoonHours(24)
            ->approvalTriageMaxScanRows(2_000)
            ->approvalTriageCacheTtlSeconds(60)
            ->approvalTriageHandoffTtlSeconds(300)
            ->approvalTriageExamplePrompts(['Summarize my overdue approvals over $10k'])
            ->diagnostics(true)
            ->diagnosticsMaxMatches(5)
            ->diagnosticsMaxRowKeys(50)
            ->diagnosticsMaxExecutionMs(3000)
            ->diagnosticsCacheTtlSeconds(60)
            ->diagnosticsRevealLockHolders(true)
            ->diagnosticsRevealPolicyMessages(false)
            ->chartComposer(true) // opt-in AI chart & grouping composer (default: false)
            ->chartTypes([ChartType::Bar, ChartType::Line, ChartType::Area, ChartType::Donut])
            ->maxChartBuckets(25) // clamped to 2..tabula.charts.max_buckets (hard cap 60)
            ->allowSeriesBreakdown(true)
            ->multiCurrencyChartPolicy('split') // 'split' (default) | 'require_filter'
            ->requireDeclaredChartsOrGroups(false)
            ->excludeChartColumns(['internal_notes'])
            ->voiceInput(true, autoSubmitToPreview: false, maxDurationSeconds: 30) // optional browser Web Speech API dictation (5–60s)
            ->mergeMode('merge') // 'merge' (default) or 'replace'
            ->formattingMergeMode('merge') // 'merge' (default) or 'replace'
            ->examplePrompts([
                'High-value pending orders from last 30 days',
                'Top 50 overdue shipments sorted by amount',
                'Hide Notes and switch to Finance columns',
                'Chart revenue by status as a bar chart',
            ])
            ->batchEditExamplePrompts([
                'Mark selected pending orders as priority',
                'Set shipping notes to Expedited on pending orders over $500',
            ])
            ->formattingExamplePrompts([
                'Highlight pending orders over $5,000 in red',
            ])
            ->formulaExamplePrompts(['Unit price from amount divided by quantity'])
            ->quickCreateExampleSnippets([
                'Add a $2,500 software order for Acme Corp ops@acme.test, due next Friday',
            ])
            ->whatIfSimulationExamplePrompts([
                '10% discount on paid orders',
                '+$5 surcharge on priority shipments by status',
            ])
            ->systemContext('Amounts are stored in minor units (cents).')
            ->maxPromptLength(500)
            ->maxQuickCreateSnippetLength(2000)
            ->maxOutputTokens(1024)
            ->cacheTtlSeconds(300)
            ->summaryCacheTtlSeconds(120)
            ->savedViewCacheTtlSeconds(0) // 0 by default because saved-view context depends on actor views
            ->quickCreateCacheTtlSeconds(0) // disabled by default to prevent cross-user PII caching
            ->whatIfSimulationCacheTtlSeconds(120)
            ->whatIfSimulationMaxRows(25000)
            ->whatIfSimulationMaxGroups(25)
            ->throttle('20,1')
            ->dailyLimit(100)
            ->excludeColumns(['internal_cost_cents'])
            ->excludeEditableColumns(['approved_by'])
            ->whatIfSimulationExcludeColumns(['margin_cents'])
            ->excludeFilters(['internal_audit_flag'])
            ->excludeQuickCreateFields(['internal_token'])
            ->multiLanguage(true, responseLocaleMode: 'match_prompt') // or ->responseLocaleMode('table_locale' | 'match_prompt')
            ->allowedResponseLocales(['en', 'es', 'fr', 'ar', 'pt-BR'])
            ->enumSynonyms([
                'status' => [
                    'pending' => ['pendiente', 'en attente', 'قيد الانتظار'],
                ],
            ])
            ->authorize(fn (Request $req): bool => $req->user() !== null)
            ->authorizeBatchEdits(fn (Request $req): bool => $req->user()?->can('update', Order::class) === true)
            ->authorizeConditionalFormatting(fn (Request $req): bool => $req->user() !== null)
            ->authorizeFormulaColumns(fn (Request $req): bool => $req->user()?->can('manageFormulas') === true)
            ->authorizeWhatIfSimulation(fn (Request $req): bool => $req->user() !== null)
            ->authorizeChartComposer(fn (Request $req): bool => $req->user() !== null);
    });
```

- **Natural-language query translation & multi-turn refinement (`POST {uri}/ai/query`):** `AiSchemaSanitizer` builds `AiTableSchema` (with `toOutputJsonSchema()` generating a Draft 2020-12 JSON Schema constrained to authorized columns, filters, sorts, tabs, presets, groups, view modes, date windows, and optional `ui_patch` / `row_pinning` / `compare_rows` / `prefill` / `row_drill_down` / `chart_proposal` / `response_locale` rules, placing `explanation` before `proposed_state` with schema field descriptions to improve structured-output adherence). `AiQueryProposalValidator` validates the driver's `AiQueryDriverResponse` through `TableRequestValidator` and returns an `AiQueryProposal` (`applied_chips`, `patch`, `validated_state`, `ui_patch`, `row_pinning`, `compare_rows`, `row_drill_down`, `chart_proposal`, `chart_preview`, `dropped_fields`, `ambiguities`, `confidence`, optional `prefill`, and optional `response_locale` / `response_dir`). Tables that opt into `->multiTurn(true, maxTurns: 5)` (default turn cap configurable via `tabula.ai.multi_turn_max_turns`, still disabled until `multiTurn(true)` is called) accept stateless client-held `history` turns validated by `AiHistorySanitizer`, map them into alternating `user`/`model` entries in `GeminiAiDriver`, and isolate cache keys via canonical `history_hash`. On the frontend, `<TableToolbar>` and `<TableCommandPalette>` (`Ask AI: "..."` fallback) open the lazy `<TableAiAssistantBar>` where users can toggle individual chips, click **Apply**, refine across turns via a collapsible turn-history thread pill with per-turn step-back Undo (`stepBackToTurn()`) or **Reset conversation** (`resetConversation()`), dismiss, or **Undo** (`undoLastAiQuery()`).
- **Opt-in AI column visibility & `ColumnSet` switching (`AiConfig::columnVisibility()`):** Disabled by default (`false`) and gated on both `AiConfig::allowsQuery()` and `TableConfig::allowsColumnVisibility()`. When enabled, `AiSchemaSanitizer` exposes authorized `toggleableColumns` and `columnSets` in `AiTableSchema` (and `ui_patch` in `toOutputJsonSchema()`), `useTableAi` forwards `ui_state.column_visibility`, and validated `ui_patch` directives (`show_columns`, `hide_columns`, `visible_columns`, `column_set`) render preview chips (`hide_column`, `show_column`, `visible_columns`, `column_set`).
- **Opt-in AI column layout presets (`AiConfig::columnLayout()`):** Disabled by default (`false`) and automatically gated per capability on `allowsColumnOrdering()`, `allowsColumnPinning()`, `allowsDensityToggle()`, and `allowsWrapToggle()`. When enabled, `AiSchemaSanitizer` exposes `orderableColumns`, `pinnableColumns`, `defaultDensity`, and `defaultWrapMode`, `useTableAi` forwards layout fields in `ui_state`, and `AiQueryProposalValidator` validates `ui_patch` directives (`column_order`, `move_columns_first`, `move_columns_last`, `pin_left`, `pin_right`, `unpin_columns`, `density`, `wrap`, `column_wrap`, `reset_layout`). Both column visibility and layout directives compose on the shared `ui_state` / `ui_patch` channel: pure UI-only proposals (`patch: {}`) apply instantaneously with zero server data refetch, persist server-backed preferences through `PreferenceStore` (while keeping wrap-only overrides local), and roll back cleanly via `undoLastAiQuery()` (`previousUiSnapshot`).
- **Opt-in view-mode & date-window navigation (`$ai->viewNavigation(true)`):** Requires `query(true)`. When enabled (`schema.ai.view_navigation` / `capabilities.ai_view_navigation`), `AiSchemaSanitizer` enriches `AiTableSchema::$viewModes` with each authorized `TableViewMode`'s `viewType()`, `date_paginated`, `supportedDatePeriods()`, `default_date_period`, and sanitized `aiViewMetadata()` / `aiViewOptionSchema()`, while `DateWindowResolver::resolveNaturalExpression()` deterministically resolves relative expressions (`"next month"`, `"Q4 2026"`, `"this week"`, `"next 2 weeks"`, `"last 30 days"`, named months/years) in the table's timezone via `CarbonImmutable` (clamped to `supportedDatePeriods()`, bounded to `DateWindowResolver::MAX_NATURAL_WINDOW_DAYS = 366` and years `1970..2100`, and formatted via `formatChipLabel()`). Modes opt into runtime `view_options` via `KanbanView::allowDynamicGroupBy()` / `allowDynamicSwimlaneBy()`, `TimelineView::allowOrientationSwitch()`, or custom `TableViewMode::viewOptionValidationRules()` / `aiViewOptionSchema()`, and `DataTableContent` merges validated `view_options` into `ViewModeComponentProps` (`viewProps` and `viewOptions`). In `<TableAiAssistantBar>`, `mode`, `date_window`, and `view_option` chips render with dedicated icons and coupled toggles (excluding an incompatible `mode` chip disables its dependent `view_option` / `date_window` chips), applying or reverting `mode`, `date_*`, and `view_options` atomically on **Apply** / **Undo**.
- **Rule-based AI row pinning & unpinning (inside `POST {uri}/ai/query`):** Strictly opt-in via BOTH `TableConfig::allowRowPinning()` AND `AiConfig::pinRows(true, maxRows: 10)` *(default `config('tabula.ai.max_pin_rows') = 10`, hard-capped at `AiConfig::HARD_MAX_PIN_ROWS = 25`; optionally pair with `->query(false)` for pin-only tables)*. External `TableAiDriver`s receive only the sanitized schema and non-PII `pinnedTopCount` / `pinnedBottomCount` integers, returning a structured `row_pinning` rule (`position`, `limit`, `unpin`, `unpin_all`, `filter_state`, `search`, `sort`, `tab`, `filter_presets`, `date_*`). `TableAiService` caches only the validated `AiRowPinRule` while `AiRowPinResolver` always resolves live rows against `$table->query()` (`PaginationMode::Simple`, bounded `limit + 1`, zero `COUNT(*)`) and verifies any client `pinned_rows` tokens for unpinning and `current_pin` badges, stripping `MaskedTextCell`, hidden columns, and `excludeColumns()` from preview labels.
- **Opt-in AI workflow pre-fills (`exportPrefill()`, `schedulePrefill()`, `alertPrefill()`):** All three default to `false` and reuse `POST {uri}/ai/query` with optional `intent` (`auto` \| `query` \| `export` \| `schedule` \| `alert`). `AiPrefillSchemaBuilder` and `AiPrefillProposalValidator` automatically gate against underlying `export()` / server-backed schedule & alert configuration + actor authorization (including runtime bridges for DLP export governance, multi-sheet XLSX layouts, and FEAT-04 schedule/alert modals). **Zero autonomous execution:** AI only stages validated table query filters/sorts and pre-fills the `<TableExportModal>` or schedule/alert modal (unconditionally stripping any LLM-supplied DLP `reason`/`reason_code`/`reason_note` and raw cron strings) for explicit human review and submission.
- **Opt-in AI chart & grouping composer (`AiConfig::chartComposer(true)` + `POST {uri}/ai/chart-resolve`):** Requires `allowsQuery()`, `DataSourceCapabilities::$charts === true` (auto-disabled for `ScoutDataSource`), optional `requireDeclaredChartsOrGroups(true)`, and actor authorization (`aiChartComposer`). `AiSchemaSanitizer` exposes SQL/queryable-backed `chart_dimensions` and `chart_metrics` (omitting `MaskedTextCell`, excluded columns, relation aggregates, unjoined dot relations, and `MoneyColumn`s whose `currencyColumn` is sensitive). When the driver emits `chart_proposal`, `AiChartProposalValidator` validates it strictly against `AiTableSchema`, `AiChartComposerService` compiles transient `ChartSeries` and executes bounded server-side aggregation (`ChartDataResolver::resolveWithRollup()` / `resolveMultiSeries()` or `CollectionDataSource` parity) under `TableGuardrails::runWithTimeout()` with automatic multi-currency safety (`single`, `per_bucket`, `split`, or `blocked`). LLM prompt cache stores only the validated `chart_proposal` specification and **never** caches live `chart_preview` numbers (always recomputed authoritatively on every cache hit). `POST {uri}/ai/chart-resolve` provides zero-LLM, zero-quota re-resolution for chart-type switches, date-bucket changes, currency quick-filters, and live post-Apply filter reactivity via `<TableAiChartPreview>` and `<TableChartRenderer>`.
- **Optional browser voice-to-table input (`AiConfig::voiceInput()`):** Opt-in (`false` by default) and gated on `query(true)`. Exposes `capabilities.ai_voice_input` plus `schema.ai` flags (`voice_input`, `voice_auto_submit_to_preview`, and `voice_max_duration_seconds`, clamped `5–60` with `config('tabula.ai.voice_max_duration_seconds', 30)` as default; also configurable via `voiceAutoSubmitToPreview()` and `voiceMaxDurationSeconds()`). When enabled and the browser supports the Web Speech API (`SpeechRecognition` / `webkitSpeechRecognition`) in a secure context, `<TableAiAssistantBar>` lazy-loads `useAiVoiceInput` (`@tabula/headless`) to stream interim and final dictation into the prompt bar with **Append** / **Replace** modes, zero backend audio endpoints, and a strict preview-only guardrail (`autoSubmitToPreview` only submits `POST {uri}/ai/query` for proposal preview and never calls `applyAiProposal()`).
- **Aggregate executive summary (`POST {uri}/ai/summarize`):** Runs `TableQueryEngine` for counts, summaries, grouped subtotals, charts, and tab counts into `AiAggregateSnapshot` (sending zero raw rows unless `allowRowSample(true, maxRows: 5)` and optional `redactSampleRow()` are opted in). `<TableAiSummaryDrawer>` renders the headline, bullets, privacy badge, severity-tagged anomalies (`info` | `warning` | `critical`), and clickable `suggested_follow_ups` that pre-fill `<TableAiAssistantBar>`.
- **Copyable Executive Brief & Shareable Snapshot Link (`AiConfig::copyableBrief()`):** When `summarize(true)` and `copyableBrief(true)` are enabled, `<TableAiSummaryDrawer>` renders **Copy for Slack** (Slack `mrkdwn`), **Copy for Email** (dual-MIME `text/html` + `text/plain` via `ClipboardItem`), and **Copy as Markdown** (GFM) actions formatted client-side from the frozen summary and `summaryQueryState` (`resources/js/utils/aiBriefFormatter.ts`) with zero extra backend endpoints or migrations. When `shareableSnapshots()` is also enabled and authorized (and the snapshot store is available), users can toggle **Include shareable snapshot link** (defaulting from `defaultIncludeSnapshot`) to mint and attach a frozen `?snapshot=<ulid>` URL (`source: 'ai_brief'`), with a manual fallback preview if the browser blocks clipboard writes. Setting `auditCopies: true` emits a fire-and-forget `audit_ai_brief_copy` (`POST {uri}/set`) beacon that dispatches `Tabula\Events\TableAiBriefCopied`.
- **Smart import mapping (`POST {uri}/ai/import-assist`):** Analyzes uploaded CSV/XLSX headers against `ImportColumn` definitions (without sending cell values unless `allowImportSampleValues(true)` is opted in). Inside `<TableImportModal>`, `<TableAiImportSuggestions>` displays confidence-scored header mappings, normalization hints (`trim`, `lowercase`, `uppercase`, `date_format`, `currency_strip`, `boolean_map`, `enum_map`, `custom`), and one-click application to the column mapping state.
- **AI Compare Rows (`$ai->compareRows(true)`):** Auto-gates on either an authorized `CompareRowsAction` in `bulkActions()` (including inside an `ActionGroup`) or `$config->allowRowComparison(true, minRows: 2, maxRows: 4, columns: [...], highlightDifferencesOnly: false)` (ceiling defaults to `tabula.ai.max_compare_rows = 4`, hard cap `6`). Works alongside `query(true)` or standalone (`query(false)->compareRows(true)`). The LLM returns only validated comparison rules (`AiCompareRowsRule`: filters, sort, tab, presets, date window, `limit`, `search_terms`, `highlight_differences_only`, `focus_columns`), while PHP resolves live rows strictly through `$table->query()` (`PaginationMode::Simple`, zero `COUNT(*)`), masks `MaskedTextCell` fields, mints actor/table/route-bound `tb1_` keys, caches rules without caching live rows, throws `422` (`ai_compare_insufficient_rows`) when compare-only matches fall below `min_rows`, and previews matches in lazy `<TableAiComparePreview>` before opening `<TableCompareRowsModal>`.
- **Confirmed row & bulk actions (`POST {uri}/ai/action/propose` + `POST {uri}/ai/action/items`):** Drivers implementing the companion interface `Tabula\Contracts\TableAiActionDriver extends TableAiDriver` (including built-in `GeminiAiDriver` and `ArrayFakeAiDriver`) propose one allowlisted action from `AiActionCatalog`, optional constrained `target_query` / `current_selection` / `context_row`, and draft `input_values`. Both propose and items endpoints are strictly read-only: Tabula resolves the full set of eligible rows using per-row authorization, eligibility, cohort, and `RowLockManager` checks, mints an AAD-bound `tb_ai_act_` HMAC-SIV confirmation token (`AiActionTokenCodec`), and opens the lazy `<TableAiActionConfirmModal>` (`0 KB` entry bundle cost) so humans can paginate/search all affected rows, deselect items (`bulk`) or choose a single candidate (`row`), edit fields with Precognition, confirm danger phrases (`ForceDeleteAction` defaults to `'DELETE'`), and commit via standard `POST {uri}/action` with `Idempotency-Key` and TOCTOU verification (`409 selection_drift` / `ai_action_expired` / `preview_stale` / `row_locked` + zero-LLM `refresh: true` recovery). Optionally bridges runtime `DryRunConfig` evaluations when present.
- **AI-staged inline/batch cell edits (`POST {uri}/ai/batch-edits`):** Protected by double opt-in gating (`$config->allowBatchCellEditing(true)` + `$ai->batchEdits(true)`), `TableAiBatchEditDriver` (an optional extension of `TableAiDriver` implemented by `GeminiAiDriver`, `NullAiDriver`, and `ArrayFakeAiDriver`) receives only `AiTableSchema` and allowlisted `AiEditableColumnDescriptor` metadata (`EditableTextCell`, `EditableNumberCell`, `EditableMoneyCell`, `EditableDateCell`, `SelectCell`, `ToggleCell`, `CheckboxCell` — excluding `MaskedTextCell`, computed/aggregate columns, sensitive/excluded columns, unauthorized interactions, and dot-relation columns without `allowRelationSave()`). `AiBatchEditStager` resolves candidate rows strictly via `$table->query()` / `DataSource` (`selected`, `current_view`, or validated `query` scope; optionally requiring an active filter/search/tab/date constraint via `requireTarget: true`), runs `authorizeMany()`, enforces per-cell authorization, skips locked rows (`lockOnEdit`), validates against Laravel rules, filters no-op edits, and caps drafts at `min($config->getMaxChangesPerBatch(), $ai->getMaxBatchEditChanges())` **without writing to the database**. The frontend enters batch edit mode with inline `CellDirtyDiffStrip` diffs (`before → after` + per-cell revert), preserves existing manual dirty edits by default, and surfaces `<TableAiBatchEditReview>` inside `<TableBatchEditBar>` (including `requires_confirm` warnings, skipped/dropped summaries, and **Filter to affected**), requiring an explicit human click on **Save changes** (`POST {uri}/set` `batch_component_interaction`) to persist.
- **AI conditional formatting rule authoring (`POST {uri}/ai/conditional-formatting`):** Strictly double-gated via `ConditionalFormattingBridge` on both FEAT-06 table conditional formatting (`allowsConditionalFormatting()` + `canManageConditionalFormatting()`, plus `AiFormattingFieldResolver` and `AiFormattingRuleSanitizer`) and `AiConfig::conditionalFormatting(true)` + `PolicyResolver::authorizeAi($aiConfig, 'conditional_formatting', ...)`. `AiFormattingSchemaBuilder` builds an Octane-safe, `MaskedTextCell`-stripped `AiFormattingSchema` with **zero row data** sent to the LLM (ignoring `allowRowSample()`). Custom drivers opt in by implementing the additive `Tabula\Contracts\ConditionalFormattingAiDriver` sub-interface (preserving 100% BC on `TableAiDriver`, returning HTTP `503` `unsupported_capability` otherwise); `GeminiAiDriver` implements it using Draft 2020-12 `toOutputJsonSchema()` with unrolled depth bounds. `AiFormattingProposalValidator` rejects prototype-pollution keys, normalizes rule IDs/operator aliases/scopes/text, and validates every candidate rule through `AiFormattingRuleSanitizer::validateOrFail()`, emitting non-oracle `dropped_rules` diagnostics (or HTTP `422 ai_proposal_empty` when zero rules survive).
- **Safe formula column authoring (`POST {uri}/ai/formula`):** Active only under dual authorization (both table formula-management config/permission via FEAT-08 or a `Tabula\Contracts\ProvidesFormulaBridgeConfig` plugin AND `AiConfig::formulaColumns(true)` + `PolicyResolver::authorizeAi(..., 'formula_columns', ...)`, falling back to the `aiFormulaColumns` policy ability). `AiSchemaSanitizer` sends strictly allowlisted reference column metadata (never raw rows, `MaskedTextCell`, hidden, sensitive, existing formula columns, or `AiConfig::excludeColumns()` entries) via Draft 2020-12 `AiTableSchema::toFormulaOutputJsonSchema()`. `AiFormulaProposalValidator` parses expressions without `eval()` via `SafeFormulaEngine`, rejects disallowed functions or unknown/sensitive column references with a uniform non-oracle `422` (`ai_formula_invalid`), evaluates `preview_rows` locally via `AiFormulaPreviewEvaluator`, and hands off persistence only when the user explicitly clicks **Save** (`POST {uri}/set` `save_formula_column`).
- **Natural-language saved view creation & updates (`POST {uri}/ai/saved-views`):** Requires both `$config->allowSavedViews(true)` (with a non-`'null'` `PreferenceStore`) and `$ai->savedViews(true)`, backed by a driver implementing `Tabula\Contracts\SupportsAiSavedViews` (`'array'` and `'gemini'` implement it; unsupported drivers fail closed with `503 ai_driver_unavailable`). `AiSchemaSanitizer::buildSavedViewContext()` and `sanitizeUiStateForAi()` send only actor-scoped view metadata (`AiSavedViewContext`, excluding owner IDs, sharing target lists, and non-active view states) plus visible, non-sensitive column layout state. `AiSavedViewProposalValidator` validates query patches via `AiQueryProposalValidator::validatePatchForSavedView()` and column/UI patches via `SavedViewData::migrateAndSanitize()`, enforces view quotas (`422 ai_view_quota_exceeded`), and automatically converts updates targeting `PresetView`, locked, or non-owned views into a safe duplicate-to-personal `create` proposal (`converted_from_update`, `blocked_target`, `duplicate_source_view_id`). Drivers never persist views directly: users review/edit view metadata and toggle query/column chips inside the lazy `<TableAiSavedViewPreview>` modal (opened from `<TableViewsBar>`, `<TableAiAssistantBar>`, or `<TableCommandPalette>`) before confirming via `POST {uri}/set` (`save_view` / `update_view`).
- **Quick-create draft pre-fill (`POST {uri}/ai/quick-create`):** Opt in via `->quickCreate(true)` on drivers implementing `Tabula\Contracts\SupportsAiQuickCreate` (built into `GeminiAiDriver` and `ArrayFakeAiDriver`). Quadruple-gated on `AiConfig::allowsQuickCreate()`, `QuickCreateConfig` presence/fields, `PolicyResolver::authorizeQuickCreate()`, and `PolicyResolver::authorizeAi('quick_create')` (plus optional `authorizeQuickCreate()`). `AiSchemaSanitizer::buildQuickCreateSchema()` omits `MaskedTextCell`, `excludeColumns()`, `excludeQuickCreateFields()`, and `unique:`/`exists:` rules; `AiQuickCreateProposalValidator` coerces field types, performs deterministic string-decimal ISO-4217 money scaling (`QuickCreateField::money()->currency()->currencyField()->inMinorUnits()`), evaluates `visibleWhen`/`optionsMap`, and runs `ActionField::validateFields()` dry-run validation without ever calling `createUsing()` or writing to the database. Records are only saved when a human explicitly submits `<TableQuickCreateRow>` via `POST {uri}/set` (`create_row`).
- **Opt-in multi-language prompting & locale-aware / RTL replies:** Disabled by default (`config/tabula.php` keys `ai.multi_language: false`, `ai.response_locale_mode: 'table_locale'`, `ai.allowed_response_locales: []`). Opt in globally or per table via `AiConfig::multiLanguage()`, `responseLocaleMode()` (`'table_locale'` replies in the table's locale; `'match_prompt'` replies in the prompt's language or an explicit client `response_locale` hint constrained by `allowedResponseLocales()`), and `enumSynonyms()` (attached as `synonyms` hints on select/enum options in query schemas only, never summary schemas, while requiring canonical schema keys/directions/enum values in `proposed_state`). When enabled, `schema.ai` exposes `multi_language` and `response_locale_mode`, `schema.capabilities.ai_multi_language` is `true`, and `ai/query`, `ai/summarize`, and `ai/import-assist` payloads include `response_locale` (normalized BCP-47 tag) and `response_dir` (`'ltr'` | `'rtl'`).
- **Aggregate outlier & data-quality investigation (`POST {uri}/ai/investigate`):** Profiles bounded column statistics (`p05`/`p25`/`p50`/`p75`/`p95`, Tukey IQR fences, future dates, missing fields, allowlisted enum skew, and cross-column null anomalies) strictly in SQL/PHP inside `TableGuardrails::runWithTimeout()` without sending any raw rows or free-text cell contents—even when `allowRowSample(true)` is set. Drivers implementing `OutlierInvestigationAiDriver` return validated remediation cards (`<TableAiOutlierCards>`) with 1-click preview filters and `undoLastAiQuery()`.
- **Read-only "What-If" impact simulation (`POST {uri}/ai/what-if`):** Opt in via `$ai->whatIfSimulation(true)` (requires a driver implementing `Tabula\Contracts\TableAiSimulationDriver`, such as built-in `'array'` or `'gemini'`; custom legacy drivers implementing only `TableAiDriver` return HTTP `503` `ai_driver_unavailable` with `reason: 'unsupported_capability'`). `AiSchemaSanitizer::buildWhatIfCatalog()` exposes only actor-authorized, non-sensitive numeric/currency columns (`MoneyColumn`/`NumberColumn`) and dimensions (`RowGroup`, `EnumColumn`, `BooleanColumn`) into a Draft 2020-12 structured output schema without sending any row data. `AiWhatIfSimulationValidator` validates `TableAiSimulationDriver::proposeWhatIfSimulation()` or zero-LLM `spec_override` tweaks across 7 closed-world operations (`discount_percent`, `markup_percent`, `multiply_percent`, `add_constant`, `set_constant`, `cap_max`, `floor_min`), optional bounds (`clamp_min`, `clamp_max`), non-negative guards, and `scope_patch`. `AiWhatIfSimulationEngine` then computes live Before/After/Delta impacts strictly inside `$table->query()` + actor scope using parameterized aggregate SQL (`AiWhatIfSqlCompiler`) or bounded `chunked_php` fallback (`whatIfSimulationMaxRows`), grouping strictly by ISO-4217 currency (`multi_currency: true`, `summary: null`, `combined_total_omitted_reason: 'heterogeneous_currencies'` when `> 1` currency) and capping dimension breakdowns with a reconciled `__tabula_other__` bucket. On the frontend, `<TableAiWhatIfDrawer>` renders read-only Before/After cards, inline `spec_override` recalculation (`0` LLM tokens), and safe filter/handoff actions.
- **Row detail & cross-table focus (`rowDrillDown(true)` via `POST {uri}/ai/query`):** Strictly opt-in (`false` by default) and auto-gated on `$table->rowComponent() instanceof ExpandableRow` and/or linked child tables (`rowDrillDownLinkBus(bool|array)` sets `link_bus_mode` to `'enabled'` or `'disabled'`, while the default `'auto'` mode combines server-configured targets with client-discovered `tableLinkBus` targets). The AI driver translates natural-language lookup intent into a schema-constrained `AiRowDrillDownRule` (`action`: `open_detail` | `focus_link_bus` | `both`) with zero raw rows or `tb1_` keys sent upstream; `AiRowDrillDownProposalValidator` and `AiRowDrillDownResolver` then run a bounded live PHP query (`PaginationMode::Simple`, `LIMIT candidateLimit + 1`), enforce row `view` (when `usePolicy()` is enabled), `ExpandableRow`, and sub-table `PolicyResolver::authorizeTable()` checks, and return a redacted preview card inside lazy `<TableAiRowDrillDownPreview>` for explicit user confirmation (**Open** / **Focus** / **Open & Focus**, or **Apply & Open** / **Apply & Focus** / **Apply, Open & Focus** when combined with query chips, plus **Undo / Close** via `undoLastAiQuery()`). Confirmed targets switch tabs/scroll to sub-tables via `detailFocusTarget` and fall back to the slide-over drawer when the matched row is off-page. Use `authorizeRowDrillDown()` for capability-specific authorization.
- **Actor-scoped approval queue triage (`POST {uri}/ai/approval-triage`):** Zero-hard-coupling bridge `AiApprovalBridge` activates approval triage only when `AiConfig::approvalTriage(true)` is configured, an approval chain (`ApprovalPlugin`, `ApprovalAction`, `ApprovalFilter`, `ApprovalStatusCell`, or explicit chain) and non-null store are present, the caller is authenticated (non-embed), and `PolicyResolver::authorizeAi(..., 'approval_triage', ...)` passes. `AiApprovalTriageAggregator` runs read-only chunked queries respecting `authorizeMany()`, stage/delegation rules, already-voted quorum checks, and `MakerCheckerGuard`, sending strictly aggregate `AiApprovalTriageSnapshot` data (plus optional PHP-parsed `prompt_threshold_bucket`) to `TableAiApprovalTriageDriver::triageApprovals()` (falling back cleanly to `TableAiDriver::summarizeAggregates()` with `sampleRows: []` for third-party drivers). Validated filter chips are synthesized by `AiApprovalTriageValidator`, while lazy `<TableAiApprovalTriagePanel>` renders KPI metrics, priority callouts, chips, stage breakdowns, and conditional bulk review handoff (`feat14_confirm_modal` with signed `tb_ai_trg_...` tokens or `feat03_filter_and_select`).
- **Self-service diagnostics (`POST {uri}/ai/diagnose`):** Strictly opt-in via `$ai->diagnostics(true)` (default `false`; drivers opt in to natural-language extraction via the additive `Tabula\Contracts\DiagnosticsAiDriver` interface). Supports **Mode 1 (`missing_record`)** to probe strictly inside `$table->query()` + `$table->beforeQuery()`, enforce anti-oracle opaque `not_found_in_scope` parity (gated soft-deletes via authorized visible `TrashedFilter`), isolate individual blocking tabs/search/filters/rules/presets/date windows deterministically in PHP, and return verified 1-click query remediations with **1-Click Undo**; and **Mode 2 (`action_eligibility`)** to inspect `SelectionConfig`, `Action` / `TransitionAction` / `CompareRowsAction` eligibility & cohorts, batch `PolicyResolver`, `RowLockManager`, and optional `FEAT-03` maker-checker / approval stages with **0 LLM calls** when `action_key` or `action_scope: 'selection'` is supplied, returning verified `deselect_rows` / `keep_rows` selection patches. Zero DB rows or `MaskedTextCell` values ever reach the AI driver.

### Opt-In AI Prompt Library & Parameterized Shortcuts (`AiConfig::promptLibrary()` / `prompts()`)

Disabled by default (unless `promptLibrary(true)`, `prompts([...])`, or `promptLibraryStore(...)` is configured, and force-disabled via `promptLibrary(false)`), the AI Prompt Library lets teams expose curated code-defined shortcuts (`AiPromptTemplate`) or user/team persisted prompts (`AiPromptLibraryStore`) with typed `{param_key}` placeholders (`string`, `number`, `date`, `enum` / `select`, and actor-safe `optionsFromFilter()`):

```php
use Tabula\Ai\AiConfig;
use Tabula\Ai\Prompts\AiPromptParameter;
use Tabula\Ai\Prompts\AiPromptTemplate;

$config->ai(
    AiConfig::make()
        ->query(true)
        ->summarize(true)
        ->promptLibrary(true)        // Opt-in saved library; omit for code-only zero-migration templates
        ->promptLibraryStore('cache') // Or set TABULA_AI_PROMPT_LIBRARY_DRIVER=database|cache (defaults to 'null')
        ->allowSharedPrompts(true)   // Opt-in team sharing (default: false)
        ->manageSharedPrompts(fn ($user): bool => (bool) ($user?->isAdmin() ?? false))
        ->maxSavedPrompts(25)
        ->prompts([
            AiPromptTemplate::make('orders_by_status_customer', 'Orders by Status & Customer')
                ->category('Sales')
                ->pinned(true)
                ->template('Show {status} orders for {customer} over {amount}')
                ->parameters([
                    AiPromptParameter::fromFilter('status', 'Status')->default('paid'),
                    AiPromptParameter::string('customer', 'Customer')->maxLength(80),
                    AiPromptParameter::number('amount', 'Minimum Amount')->min(0)->default(5000),
                ])
                ->visible(fn ($user): bool => $user !== null),
        ]),
);
```

- **Code-only zero-migration mode:** Declaring `$ai->prompts([...])` alone enables read-only code templates (`can_save: false`, `can_share: false`) with zero storage I/O and zero migrations.
- **Pluggable persistence (`AiPromptLibraryStore`):** Built-in drivers are `'null'` (default), `'array'`, `'cache'`, and optional `'database'` (publishable under `--tag=tabula-ai-prompt-library-migrations`), or register custom drivers via `Tabula::extendAiPromptLibraryStore()`.
- **Lazy UX & Command Palette (`⌘K`):** Prompts are fetched on demand via `GET {uri}/ai/prompts` when opening `<TableAiAssistantBar>` or `<TableCommandPalette>`, and rendered prompts always pass through `AiPromptInterpolator` (single-pass non-recursive substitution + `maxPromptLength` enforcement) and standard human-confirmed `/ai/query` or `/ai/summarize` pipelines.

### Opt-In Token Budgets & Usage Metering (`AiTokenBudgetConfig`)

AI token budgets are **strictly opt-in** (`tabula.ai.token_budgets.enabled` defaults to `false`). When disabled, Tabula performs zero budget store reads/writes and adds zero UI chrome on `200 OK` responses. Enable budgets globally via `.env` (`TABULA_AI_TOKEN_BUDGETS_ENABLED=true`) or per table via `$ai->tokenBudget(...)` across four calendar-aligned windows (`user_daily`, `user_monthly`, `tenant_daily`, `tenant_monthly`):

```php
use Illuminate\Http\Request;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiTokenBudgetConfig;
use Tabula\Tabula;

// Optional global tenant resolver (e.g., in AppServiceProvider::boot):
Tabula::resolveTenantUsing(fn (Request $request): ?string => $request->user()?->current_team_id);

// Inside AbstractTable::configure(TableConfig $config):
$config->ai(static function (AiConfig $ai): void {
    $ai->tokenBudget(
        AiTokenBudgetConfig::make()
            ->userDaily(50_000)
            ->userMonthly(500_000)
            ->tenantDaily(250_000)
            ->tenantMonthly(2_500_000)
            ->warningThreshold(80)
            ->weighted(input: 1.0, output: 1.0, thought: 1.0, cached: 0.25)
            ->store('cache') // 'cache' (default, zero migrations), 'database', 'array', 'null', or custom
            ->timezone('UTC')
            ->reserveEstimatedTokens(enabled: true, minReserveTokens: 256, reservationTtlSeconds: 120)
            ->charsPerToken(4)
            ->missingTenantBehavior('reject')
    );
});
```

- Pass `->tokenBudget(false)` (or a `Closure(Request): (AiTokenBudgetConfig|bool|null)`) to exempt a table or assign plan-specific caps per user/request.
- **Tenant resolution precedence:** `AiConfig::tenantResolver()` → `Tabula::resolveTenantUsing()` → `config('tabula.ai.token_budgets.tenant_resolver')` → `PreferenceManager::resolveTenantScope()` (`tabula.preferences.drivers.database.scope_resolver`).
- **Atomic reserve & reconcile lifecycle:** Before calling the `TableAiDriver`, `AiTokenBudgetEnforcer` estimates input tokens (`AiTokenEstimator`), runs an all-or-nothing pre-flight `reserve()` across applicable windows (`AiTokenBudgetStore` using atomic cache locks in `'cache'` or `SELECT ... FOR UPDATE` row locks in `'database'`), and reconciles actual driver `AiTokenUsage` (or byte-length fallback estimates with `estimated: true` when a driver omits usage) in `reconcile()`. Failed upstream calls release the reservation without billing, and response-cache hits bypass driver calls and token charges.
- **Custom stores & `429` UX:** Register custom backends via `Tabula::extendAiTokenBudgetStore('redis', fn ($app, array $cfg) => ...)` implementing `Tabula\Contracts\AiTokenBudgetStore`. Breached limits throw `AiTokenBudgetExceededException` (HTTP `429`, `code: 'ai_token_budget_exceeded'`, `Retry-After` header, `scope`, `reset_at`, `retry_after`), rendered by `<TableAiAssistantBar>`, `<TableAiSummaryDrawer>`, and `<TableAiImportSuggestions>` as localized budget-reset alerts with `data-tabula-ai-budget-exceeded="<scope>"`.

---

## Opt-In Field-Level Change History, Row Diff & Revert (`TableConfig::changeHistory()`)

Field-level change history is **100% opt-in**: tables without `$config->changeHistory(...)` (or with `tabula.change_history.driver === 'null'`) register zero `row.history*` routes, execute zero extra SQL queries on reads or writes, emit `capabilities.change_history === false`, `schema.change_history === null`, and `endpoints.row_history* === null`, and return HTTP `404` if probed.

```php
use App\Tables\OrdersTable;
use Illuminate\Http\Request;
use Tabula\History\ChangeHistoryConfig;
use Tabula\TableConfig;

public function configure(TableConfig $config): void
{
    $config->changeHistory(function (ChangeHistoryConfig $ch): void {
        $ch->driver('database')
            ->perPage(20)
            ->pointInTimeDiff(true)
            ->maxSnapshotWalkEntries(500)
            ->onlyColumns(['status', 'amount_cents', 'notes'])
            ->redactColumns(['notes'])
            ->allowFieldRevert(['status', 'amount_cents'])
            ->allowVersionRestore(true)
            ->requireRevertReason(true, minLength: 8)
            ->showIp(fn (Request $req): bool => $req->user()?->is_admin ?? false)
            ->anonymizeIp(true)
            ->viewAuthorize(fn (Request $req): bool => $req->user() !== null)
            ->revertAuthorize(fn (Request $req): bool => $req->user()?->can('revert', OrdersTable::class) ?? false)
            ->drawerWidth('xl');
    });
}
```

- **Automatic Tabula write capture & Octane-safe deduplication:** `ChangeHistoryRecorder` records structured field diffs automatically across inline cell edits, batch edits (sharing a per-request ULID `batch_id`), `quickCreate()`, view-mode mutations (`KanbanView`, `CalendarView`, `GanttView`), synchronous/queued row, detail, and bulk actions, FEAT-03 approval stage/completion transitions (`ApprovalLifecycleHistoryListener`), and reverts (`revert_field`, `restore_snapshot`). `ChangeHistoryContext` stores per-request suppression state in a `WeakMap<Request, ...>` flushed on Octane `RequestTerminated`. To capture out-of-band Eloquent writes (`eloquent_created`, `eloquent_updated`, `eloquent_restored`), add `Tabula\History\Concerns\TracksTabulaChangeHistory` on the model (uses `static::registerModelEvent()` and automatically skips Tabula-managed transactions so entries are never duplicated). Read-only `MaskedTextCell` `'reveal'` interactions never record history entries.
- **Two-stage privacy & redaction firewall:** Hidden/unauthorized columns and `default_excluded_attributes` are stripped both at storage time and at read time (`hideEmptyEntriesAfterFiltering(true)` omits entries with zero remaining visible changes). Columns using `MaskedTextCell`, `Column::sensitive()`, or `redactColumns()` default to redacted storage (`old_value: null`, `new_value: null`, `old_hash`/`new_hash` SHA-256 digests, and `redacted_label: 'Changed (redacted)'`); explicit opt-in reveal requires `storeRedactedForSensitive(false)`, `allowUnredactedHistory()`, `MaskedTextCell::revealable()` authorization, and dispatches `TableSensitiveValueRevealed`. IP address and User-Agent recording/display are independent, with optional `anonymizeIp(true)` masking IPv4 `/24` and IPv6 `/48`. Cross-tenant probes fail closed with HTTP `404`.
- **Point-in-time diff reconstruction & bounded safety:** `PointInTimeSnapshotReconstructor` walks newer entries backward from live model state (`GET {uri}/row/{rowKey}/history/snapshot?entry_id=...&compare_entry_id=...`) cleanly up to `maxSnapshotWalkEntries` (default `500`, hard max `2000`), setting `truncated: true` and disabling `can_restore_snapshot` / snapshot restore (`422 snapshot_truncated`) when the cap is reached.
- **Guarded revert & FEAT-03 approval integration:** Reverts (`POST {uri}/row/{rowKey}/history/revert`) enforce `viewChangeHistory` / `revertChangeHistory` authorization (`403`) BEFORE `RowLockManager::otherHolder()` (`423`, `code: 'row_locked'`) and `_version` checks (`409 Conflict` with fresh row), wrap writes in `IdempotencyStore` (`'history.revert'`), validate field allowlists, disallow redacted/computed/PK/version columns (`422 field_not_revertible`), reuse `ComponentInteraction` validation rules (`422`), support custom `revertUsing(...)` writers, or queue multi-stage changes via `$ch->routeRevertsThroughApproval($chain, when: ...)` returning `202 Accepted` (`status: 'pending_approval'`, storing `meta['tabula_revert']` executed atomically by `ApplyApprovedRevertListener` on `ApprovalChainCompleted`). Both `<TableChangeHistoryDrawer>` and `<TableChangeHistoryPanel>` load asynchronously via `defineAsyncComponent()` with `0 KB` initial bundle cost when unused and are stripped from signed `publicEmbed()` payloads.

> **Security, Events & Testing:** See [AI Assistant Privacy & Proposal Validation](09-security-datasources-cli-and-testing.md#ai-assistant-privacy--proposal-validation), [Observability & Laravel Pulse](09-security-datasources-cli-and-testing.md#observability--laravel-pulse), and [Testing AI Tables (`Tabula::fakeAi()`)](09-security-datasources-cli-and-testing.md#testing-ai-tables-tabulafakeai).

---

**Next:** [08 · Frontend, Transports & Theming](08-frontend-transports-and-theming.md)

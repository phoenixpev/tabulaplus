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

Row details can also include custom registered Vue panels via `->component('app:order-map', [...])`, an approval timeline via `->approvalTrail($chain)` (`<TableApprovalTrail>`), nested `->tabs([...])`, plus scoped `->actions([...])`.

---

## All 11 View Modes & Chronological Date-Window Pagination

Declare alternate presentations via `AbstractTable::viewModes()`. Tabula lazy-loads every view component via `defineAsyncComponent`:

| PHP Class (`Tabula\Views\Modes\...`) | Purpose & Key Options |
| --- | --- |
| `TableView` | Standard data table grid (`default()`) |
| `TreeGridView` | Hierarchical parent-child tree-grid (`lazy`, `eager`, `parentColumn`, `materializedPath`, `nestedSet`, `includeAncestorsOnMatch`, `rollups`, `rollupUsing`, `reparentable`) |
| `ListView` | Compact media list (`titleColumn`, `subtitleColumn`, `avatarColumn`, `badgeColumns`, `timestampColumn`, `metaColumns`) |
| `SplitInboxView` | Split master list + live right-hand detail pane (`listWidth`, `titleColumn`, `subtitleColumn`, `badgeColumns`, `timestampColumn`) |
| `GridView` | Responsive card layout (`columns(sm: 1, md: 2, lg: 3)`, `itemsPerRow()`, `rowsPerPageOptions()`, `defaultRowsPerPage()`, `titleColumn`, `subtitleColumn`, `badgeColumn`, `coverColumn`, `metaColumns`) |
| `KanbanView` | Drag-and-drop columns grouped by field/enum (`groupBy`, `columns`, `cardTitle`, `cardSubtitle`, `cardMeta`, `swimlaneBy`, `subtotal`, `perColumnLimit`, `onMove`, `authorizeMove`) |
| `CalendarView` | Month/week/day/quarter grid (`dateColumn`, `endDateColumn`, `titleColumn`, `toneColumn`, `defaultGranularity`, `onReschedule`, `authorizeReschedule`) |
| `TimelineView` | Chronological bucketed timeline (`dateColumn`/`startDateColumn`, `endDateColumn`, `titleColumn`, `subtitleColumn`, `toneColumn`, `groupBucket`, `orientation(TimelineOrientation::Vertical\|Horizontal)`, `defaultPeriod`) |
| `GanttView` | Resource-lane Gantt planning view (`startDateColumn`, `endDateColumn`, `resourceColumn`/`resourceRelation`/`resources`, `dependsOnColumn`/`dependsOnRelation`, `progressColumn`, `milestoneWhen`, `effortColumn`/`resourceCapacity`/`overloadThresholds`, `snapUnit`, `workingDays`, `onReschedule`, `onResize`/`resizeUsesReschedule`, `onReassign`, `validateResourceTarget`) |
| `MapView` | Geographic map view backed by `TabulaMapAdapter` (`latColumn`, `lngColumn`, `titleColumn`, `subtitleColumn`, `popupDetail`, `cluster`, `defaultCenter`, `filterByViewport`) |
| `CustomViewMode` | Arbitrary user layout (`CustomViewMode::make('heatmap')->component('app:view-heatmap')->props([...])->modifyQueryUsing(...)`) or scaffolded with `php artisan make:table-view` |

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

---

## Row Grouping (`RowGroup`) & Chart Strip (`ChartSeries`)

### Server-Side `RowGroup`

Offer collapsible grouped tables with optional SQL group subtotals via `groupByOptions()`:

```php
use Tabula\Enums\DateBucket;
use Tabula\Grouping\RowGroup;

public function groupByOptions(): array
{
    return [
        RowGroup::make('status', 'Status')->enum(OrderStatus::class),
        RowGroup::date('ordered_at', 'Order Month', DateBucket::Month),
        RowGroup::make('priority', 'Priority Tier')->jsonPath('priority_tier'),
    ];
}
```

### Reactive `ChartSeries` (`charts()`)

Declare up to `config('tabula.charts.max_buckets', 60)` server-computed chart buckets rendered lazily in `<TableChartStrip>` (with optional `#chart-{key}` Vue slots for Chart.js/ECharts):

```php
use Tabula\Charts\ChartSeries;
use Tabula\Enums\Aggregate;
use Tabula\Enums\ChartType;
use Tabula\Enums\DateBucket;

public function charts(): array
{
    return [
        ChartSeries::make('revenue_trend', 'Daily Revenue')
            ->type(ChartType::Bar) // Bar, Line, Area, Donut
            ->groupByDate('ordered_at', DateBucket::Day)
            ->aggregate(Aggregate::Sum, 'amount_cents')
            ->formatAsMoney('USD'),
    ];
}
```

---

## Batch Cell Editing, Offline Queue & Presence Locks

### Batch Cell Editing (`allowBatchCellEditing`)

```php
$config->allowBatchCellEditing(enabled: true, transactional: true, maxChangesPerBatch: 200);
```

Users stage multiple inline cell edits offline or across cells without immediate HTTP round trips, guarded by `beforeunload` + Inertia router navigation guards when `hasUnsavedChanges` is true. Clicking **Save changes** in `<TableBatchEditBar>` sends `POST {uri}/set` (`operation: 'batch_component_interaction'`), authorizing **every** targeted row before checking `_version` or executing updates.

### Row Pinning

Allow users to pin key rows to top/bottom (`$config->allowRowPinning(true)`) or auto-pin via predicate (`$config->pinRowWhen(fn (Order $o) => $o->is_urgent, 'top')`). Pinned rows are cached client-side across pagination.

### Collaborative Presence Locks (`lockOnEdit`)

```php
$config->lockOnEdit(ttlSeconds: 60, heartbeatSeconds: 20, blockOtherEditors: true, enabled: true);
```

Requires an authenticated user. Acquires short-lived leases via `POST {uri}/set` (`acquire_lock` / `heartbeat_lock` / `release_lock`), releases reliably on tab close using CSRF-exempt signed `POST {uri}/lock/release` (`navigator.sendBeacon`), and blocks conflicting concurrent writers with HTTP `409` (`code: "row_locked"`) when `blockOtherEditors: true`.

---

## Live Polling, Echo Broadcasts, Reordering & UX Shortcuts

- **Polling:** `$config->poll(seconds: 30, pauseWhenHidden: true)` pauses automatically when the tab is hidden, offline, or an overlay modal/drawer is open (`registerActiveOverlay`).
- **Laravel Echo / Reverb Live Updates:** Add the `BroadcastsTableUpdates` trait to an Eloquent model and configure `$config->listen("orders.team.{$teamId}", ['updated', 'created', 'deleted'], BroadcastMode::Banner | AutoRefresh | PatchRow)` (wire your Echo instance into `TabulaPlugin` or `options.echo`).
- **Drag-and-Drop Reordering:** `$config->reorderable(column: 'sort_order', saveUsing: ..., allowWhileFiltered: false)` enables accessible pointer drag handles plus Alt+ArrowUp/Down keyboard moves (`moveRow()`), persisting sequentially via `POST {uri}/set` (`operation: 'reorder'`).
- **Power Productivity:** Enable `$config->commandPalette(true)` (`Ctrl/Cmd+K`), `$config->contextMenu(true)` (right-click row actions), `$config->allowClipboardCopy(true)` (TSV / Markdown / JSON copy), `$config->keyboardNavigation(true)`, and `CompareRowsAction` (`<TableCompareRowsModal>` diffing 2–4 rows).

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

`TableEmbedController` (`GET {uri}/embed`) validates Laravel URL signatures and delegates to `TablePayloadSerializer::stripPayloadForEmbed()`, stripping all row/header/bulk actions, quick-create, exports, imports, and mutation endpoints while enforcing `stripSensitiveColumns` on `MaskedTextCell` columns.

### Full-Payload Response Cache (`TableConfig::cache()`)

```php
$config->cache(ttlSeconds: 120, tags: ['orders'], varyByUser: true);

// Manually flush after external model writes:
OrdersTable::flushCache();
```

`TableResponseCache` keys cached payloads by epoch, route scope, validated `TableQueryState`, schema hash, actor scope (when `varyByUser: true`), and read-replica bypass tokens (`X-Tabula-Fresh: 1`), and flushes automatically on Tabula actions/interactions/imports/reorders.

---

**Next:** [08 · Frontend, Transports & Theming](08-frontend-transports-and-theming.md)

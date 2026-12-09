# Row Details, View Modes & Power UX

Complex operational workflows quickly outgrow flat paginated tables—teams need expandable details with nested child tables, alternative views (Kanban, Calendar, Grid, Map), multi-cell batch staging, row pinning, collaborative edit locks, drag-to-reorder sequences, and signed read-only embeds. Tabula implements these capabilities natively inside `AbstractTable` and lazy-loaded async Vue components.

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

Row details can also include custom registered Vue panels via `->component('app:order-map', [...])` or nested `->tabs([...])`, plus scoped `->actions([...])`.

---

## All 9 View Modes & Chronological Date-Window Pagination

Declare alternate presentations via `AbstractTable::viewModes()`. Tabula lazy-loads every view component via `defineAsyncComponent`:

| PHP Class (`Tabula\Views\Modes\...`) | Purpose & Key Options |
| --- | --- |
| `TableView` | Standard data table grid (`default()`) |
| `ListView` | Compact media list (`titleColumn`, `subtitleColumn`, `avatarColumn`, `badgeColumns`, `timestampColumn`, `metaColumns`) |
| `SplitInboxView` | Split master list + live right-hand detail pane (`listWidth`, `titleColumn`, `subtitleColumn`, `badgeColumns`, `timestampColumn`) |
| `GridView` | Responsive card layout (`columns(sm: 1, md: 2, lg: 3)`, `itemsPerRow()`, `rowsPerPageOptions()`, `defaultRowsPerPage()`, `titleColumn`, `subtitleColumn`, `badgeColumn`, `coverColumn`, `metaColumns`) |
| `KanbanView` | Drag-and-drop columns grouped by field/enum (`groupBy`, `columns`, `cardTitle`, `cardSubtitle`, `cardMeta`, `swimlaneBy`, `allowDynamicGroupBy`, `allowDynamicSwimlaneBy`, `subtotal`, `perColumnLimit`, `onMove`, `authorizeMove`) |
| `CalendarView` | Month/week/day grid (`dateColumn`, `endDateColumn`, `titleColumn`, `toneColumn`, `defaultGranularity`, `onReschedule`, `authorizeReschedule`) |
| `TimelineView` | Chronological bucketed timeline (`dateColumn`/`startDateColumn`, `endDateColumn`, `titleColumn`, `subtitleColumn`, `toneColumn`, `groupBucket`, `orientation(TimelineOrientation::Vertical\|Horizontal)`, `allowOrientationSwitch`, `defaultPeriod`) |
| `MapView` | Geographic map view backed by `TabulaMapAdapter` (`latColumn`, `lngColumn`, `titleColumn`, `subtitleColumn`, `popupDetail`, `cluster`, `defaultCenter`, `filterByViewport`) |
| `CustomViewMode` | Arbitrary user layout (`CustomViewMode::make('heatmap')->component('app:view-heatmap')->props([...])->modifyQueryUsing(...)`, `aiType()`, `aiMetadata()`, `datePaginated()`) or scaffolded with `php artisan make:table-view` |

### Date-Paginated Calendar & Timeline Windows

`CalendarView` and `TimelineView` automatically engage **date-window pagination**:
- Instead of numeric `page=1`, queries accept `date_start`, `date_end`, and `date_period` (`day` \| `week` \| `month` \| `quarter`) evaluated by `DateWindowResolver` in the table's timezone and bounded by `date_window_max_rows` (default `500`).
- `meta.date_window` (`DateWindowMeta`) drives Previous / Today / Next navigation controls (`previousDateWindow()`, `nextDateWindow()`, `goToTodayDateWindow()`).
- Both PHP queries and Vue view components (`compareRowsChronologically()`) sort rows chronologically by `dateColumn` ascending (and `endDateColumn` as secondary tie-breaker).
- Interactive drag-move (`KanbanView::onMove`) and drag-reschedule (`CalendarView::onReschedule`) submit `POST {uri}/set` with `operation: 'view_mode_action'` and return `ComponentInteractionResult` (`updated($row)`, `refreshTable()`, or `none()->status('warning')->message(...)`).

### Grid Card Pagination (`GridView`)

`GridView` supports row-aligned card pagination helpers that keep card rows flush across responsive breakpoints:

- `itemsPerRow(int $count, ?int $sm = null, ?int $md = null, ?int $lg = null)` clamps card column counts to `1..6`.
- `rowsPerPageOptions(array $options)` *(defaults to `[2, 3, 4, 6]`)* filters candidate row counts against `rows * items_per_row <= $config->getMaxPerPage()`, and `defaultRowsPerPage(int $rows)` selects the initial row count.
- When `mode !== 'none'`, the wire `meta.grid_pagination` object exposes `items_per_row`, `rows_per_page`, `rows_per_page_options`, and `items_per_page`, while `<TablePagination>` labels per-page choices as `"{rows} ({items} items)"`.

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

Allow users to pin key rows to top/bottom (`$config->allowRowPinning(true)`) or auto-pin via predicate (`$config->pinRowWhen(fn (Order $o) => $o->is_urgent, 'top')`). Pinned rows are cached client-side across pagination. To let users pin or unpin rows from natural-language prompts too, opt in to AI row pinning via `$config->ai(fn (AiConfig $ai) => $ai->pinRows(true, maxRows: 10))`.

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
- **Power Productivity:** Enable `$config->commandPalette(true)` (`Ctrl/Cmd+K`), `$config->contextMenu(true)` (right-click row actions), `$config->allowClipboardCopy(true)` (TSV / Markdown / JSON copy), `$config->keyboardNavigation(true)`, and `CompareRowsAction` or `$config->allowRowComparison(...)` (`<TableCompareRowsModal>` diffing 2–4 rows by default via `tabula.ai.max_compare_rows`, hard-capped at `6`).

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

`TableEmbedController` (`GET {uri}/embed`) validates Laravel URL signatures and delegates to `TablePayloadSerializer::stripPayloadForEmbed()`, stripping all row/header/bulk actions, quick-create, exports, imports, AI & formula surfaces (`endpoints.ai_*`, `schema.ai`, `schema.formulas`, `capabilities.ai_*`, `capabilities.formula_columns_manage`), and mutation endpoints while enforcing `stripSensitiveColumns` on `MaskedTextCell` columns.

### Full-Payload Response Cache (`TableConfig::cache()`)

```php
$config->cache(ttlSeconds: 120, tags: ['orders'], varyByUser: true);

// Manually flush after external model writes:
OrdersTable::flushCache();
```

`TableResponseCache` keys cached payloads by epoch, route scope, validated `TableQueryState`, schema hash, actor scope (when `varyByUser: true`), and read-replica bypass tokens (`X-Tabula-Fresh: 1`), and flushes automatically on Tabula actions/interactions/imports/reorders.

---

## Schema-Constrained AI Assistant (`TableConfig::ai()`)

Opt in per table via `$config->ai()` and a configured `Tabula\Contracts\TableAiDriver` (`config('tabula.ai.driver')`, defaulting to `'null'`; built-in drivers include `'null'`, `'array'`, and opt-in `'gemini'`, with `GeminiAiDriver` and `ArrayFakeAiDriver` also implementing the segregated `Tabula\Contracts\TableAiActionDriver`, `Tabula\Contracts\TableAiBatchEditDriver`, `Tabula\Contracts\ConditionalFormattingAiDriver`, `Tabula\Contracts\TableAiFormulaDriver`, `Tabula\Contracts\SupportsAiSavedViews`, `Tabula\Contracts\SupportsAiQuickCreate`, `Tabula\Contracts\OutlierInvestigationAiDriver`, and `Tabula\Contracts\TableAiSimulationDriver` interfaces). Tabula never executes LLM-generated SQL or `eval()`: the AI driver receives only an actor-authorized, sensitivity-stripped schema or aggregate snapshot, and every proposed state change, layout tweak, action, cell draft, formatting rule, formula, saved view, quick-create draft, or workflow pre-fill requires explicit human confirmation:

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
            ->mergeMode('merge') // 'merge' (default) or 'replace'
            ->formattingMergeMode('merge') // 'merge' (default) or 'replace'
            ->examplePrompts([
                'High-value pending orders from last 30 days',
                'Top 50 overdue shipments sorted by amount',
                'Hide Notes and switch to Finance columns',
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
            ->authorizeWhatIfSimulation(fn (Request $req): bool => $req->user() !== null);
    });
```

- **Natural-language query translation & multi-turn refinement (`POST {uri}/ai/query`):** `AiSchemaSanitizer` builds `AiTableSchema` (with `toOutputJsonSchema()` generating a Draft 2020-12 JSON Schema constrained to authorized columns, filters, sorts, tabs, presets, groups, view modes, date windows, and optional `ui_patch` / `row_pinning` / `compare_rows` / `prefill` / `response_locale` rules, placing `explanation` before `proposed_state` with schema field descriptions to improve structured-output adherence). `AiQueryProposalValidator` validates the driver's `AiQueryDriverResponse` through `TableRequestValidator` and returns an `AiQueryProposal` (`applied_chips`, `patch`, `validated_state`, `ui_patch`, `row_pinning`, `compare_rows`, `dropped_fields`, `ambiguities`, `confidence`, optional `prefill`, and optional `response_locale` / `response_dir`). Tables that opt into `->multiTurn(true, maxTurns: 5)` (default turn cap configurable via `tabula.ai.multi_turn_max_turns`, still disabled until `multiTurn(true)` is called) accept stateless client-held `history` turns validated by `AiHistorySanitizer`, map them into alternating `user`/`model` entries in `GeminiAiDriver`, and isolate cache keys via canonical `history_hash`. On the frontend, `<TableToolbar>` and `<TableCommandPalette>` (`Ask AI: "..."` fallback) open the lazy `<TableAiAssistantBar>` where users can toggle individual chips, click **Apply**, refine across turns via a collapsible turn-history thread pill with per-turn step-back Undo (`stepBackToTurn()`) or **Reset conversation** (`resetConversation()`), dismiss, or **Undo** (`undoLastAiQuery()`).
- **Opt-in AI column visibility & `ColumnSet` switching (`AiConfig::columnVisibility()`):** Disabled by default (`false`) and gated on both `AiConfig::allowsQuery()` and `TableConfig::allowsColumnVisibility()`. When enabled, `AiSchemaSanitizer` exposes authorized `toggleableColumns` and `columnSets` in `AiTableSchema` (and `ui_patch` in `toOutputJsonSchema()`), `useTableAi` forwards `ui_state.column_visibility`, and validated `ui_patch` directives (`show_columns`, `hide_columns`, `visible_columns`, `column_set`) render preview chips (`hide_column`, `show_column`, `visible_columns`, `column_set`).
- **Opt-in AI column layout presets (`AiConfig::columnLayout()`):** Disabled by default (`false`) and automatically gated per capability on `allowsColumnOrdering()`, `allowsColumnPinning()`, `allowsDensityToggle()`, and `allowsWrapToggle()`. When enabled, `AiSchemaSanitizer` exposes `orderableColumns`, `pinnableColumns`, `defaultDensity`, and `defaultWrapMode`, `useTableAi` forwards layout fields in `ui_state`, and `AiQueryProposalValidator` validates `ui_patch` directives (`column_order`, `move_columns_first`, `move_columns_last`, `pin_left`, `pin_right`, `unpin_columns`, `density`, `wrap`, `column_wrap`, `reset_layout`). Both column visibility and layout directives compose on the shared `ui_state` / `ui_patch` channel: pure UI-only proposals (`patch: {}`) apply instantaneously with zero server data refetch, persist server-backed preferences through `PreferenceStore` (while keeping wrap-only overrides local), and roll back cleanly via `undoLastAiQuery()` (`previousUiSnapshot`).
- **Opt-in view-mode & date-window navigation (`$ai->viewNavigation(true)`):** Requires `query(true)`. When enabled (`schema.ai.view_navigation` / `capabilities.ai_view_navigation`), `AiSchemaSanitizer` enriches `AiTableSchema::$viewModes` with each authorized `TableViewMode`'s `viewType()`, `date_paginated`, `supportedDatePeriods()`, `default_date_period`, and sanitized `aiViewMetadata()` / `aiViewOptionSchema()`, while `DateWindowResolver::resolveNaturalExpression()` deterministically resolves relative expressions (`"next month"`, `"Q4 2026"`, `"this week"`, `"next 2 weeks"`, `"last 30 days"`, named months/years) in the table's timezone via `CarbonImmutable` (clamped to `supportedDatePeriods()`, bounded to `DateWindowResolver::MAX_NATURAL_WINDOW_DAYS = 366` and years `1970..2100`, and formatted via `formatChipLabel()`). Modes opt into runtime `view_options` via `KanbanView::allowDynamicGroupBy()` / `allowDynamicSwimlaneBy()`, `TimelineView::allowOrientationSwitch()`, or custom `TableViewMode::viewOptionValidationRules()` / `aiViewOptionSchema()`, and `DataTableContent` merges validated `view_options` into `ViewModeComponentProps` (`viewProps` and `viewOptions`). In `<TableAiAssistantBar>`, `mode`, `date_window`, and `view_option` chips render with dedicated icons and coupled toggles (excluding an incompatible `mode` chip disables its dependent `view_option` / `date_window` chips), applying or reverting `mode`, `date_*`, and `view_options` atomically on **Apply** / **Undo**.
- **Rule-based AI row pinning & unpinning (inside `POST {uri}/ai/query`):** Strictly opt-in via BOTH `TableConfig::allowRowPinning()` AND `AiConfig::pinRows(true, maxRows: 10)` *(default `config('tabula.ai.max_pin_rows') = 10`, hard-capped at `AiConfig::HARD_MAX_PIN_ROWS = 25`; optionally pair with `->query(false)` for pin-only tables)*. External `TableAiDriver`s receive only the sanitized schema and non-PII `pinnedTopCount` / `pinnedBottomCount` integers, returning a structured `row_pinning` rule (`position`, `limit`, `unpin`, `unpin_all`, `filter_state`, `search`, `sort`, `tab`, `filter_presets`, `date_*`). `TableAiService` caches only the validated `AiRowPinRule` while `AiRowPinResolver` always resolves live rows against `$table->query()` (`PaginationMode::Simple`, bounded `limit + 1`, zero `COUNT(*)`) and verifies any client `pinned_rows` tokens for unpinning and `current_pin` badges, stripping `MaskedTextCell`, hidden columns, and `excludeColumns()` from preview labels.
- **Opt-in AI workflow pre-fills (`exportPrefill()`, `schedulePrefill()`, `alertPrefill()`):** All three default to `false` and reuse `POST {uri}/ai/query` with optional `intent` (`auto` \| `query` \| `export` \| `schedule` \| `alert`). `AiPrefillSchemaBuilder` and `AiPrefillProposalValidator` automatically gate against underlying `export()` / server-backed schedule & alert configuration + actor authorization (including runtime bridges for DLP export governance, multi-sheet XLSX layouts, and FEAT-04 schedule/alert modals). **Zero autonomous execution:** AI only stages validated table query filters/sorts and pre-fills the `<TableExportModal>` or schedule/alert modal (unconditionally stripping any LLM-supplied DLP `reason`/`reason_code`/`reason_note` and raw cron strings) for explicit human review and submission.
- **Aggregate executive summary (`POST {uri}/ai/summarize`):** Runs `TableQueryEngine` for counts, summaries, grouped subtotals, charts, and tab counts into `AiAggregateSnapshot` (sending zero raw rows unless `allowRowSample(true, maxRows: 5)` and optional `redactSampleRow()` are opted in). `<TableAiSummaryDrawer>` renders the headline, bullets, privacy badge, severity-tagged anomalies (`info` | `warning` | `critical`), and clickable `suggested_follow_ups` that pre-fill `<TableAiAssistantBar>`.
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

> **Security, Events & Testing:** See [AI Assistant Privacy & Proposal Validation](09-security-datasources-cli-and-testing.md#ai-assistant-privacy--proposal-validation) and [Testing AI Tables (`Tabula::fakeAi()`)](09-security-datasources-cli-and-testing.md#testing-ai-tables-tabulafakeai).

---

**Next:** [08 · Frontend, Transports & Theming](08-frontend-transports-and-theming.md)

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
| `KanbanView` | Drag-and-drop columns grouped by field/enum (`groupBy`, `columns`, `cardTitle`, `cardSubtitle`, `cardMeta`, `swimlaneBy`, `subtotal`, `perColumnLimit`, `onMove`, `authorizeMove`) |
| `CalendarView` | Month/week/day/quarter grid (`dateColumn`, `endDateColumn`, `titleColumn`, `toneColumn`, `defaultGranularity`, `onReschedule`, `authorizeReschedule`) |
| `TimelineView` | Chronological bucketed timeline (`dateColumn`/`startDateColumn`, `endDateColumn`, `titleColumn`, `subtitleColumn`, `toneColumn`, `groupBucket`, `orientation(TimelineOrientation::Vertical\|Horizontal)`, `defaultPeriod`) |
| `MapView` | Geographic map view backed by `TabulaMapAdapter` (`latColumn`, `lngColumn`, `titleColumn`, `subtitleColumn`, `popupDetail`, `cluster`, `defaultCenter`, `filterByViewport`) |
| `CustomViewMode` | Arbitrary user layout (`CustomViewMode::make('heatmap')->component('app:view-heatmap')->props([...])->modifyQueryUsing(...)`) or scaffolded with `php artisan make:table-view` |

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

## Schema-Constrained AI Assistant (`TableConfig::ai()`)

Opt in per table via `$config->ai()` and a configured `Tabula\Contracts\TableAiDriver` (`config('tabula.ai.driver')`, defaulting to `'null'`; built-in drivers include `'null'`, `'array'`, and opt-in `'gemini'`). Tabula never executes LLM-generated SQL: the AI driver receives only an actor-authorized, sensitivity-stripped schema or aggregate snapshot, and every proposed state change requires explicit human confirmation:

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
$config->ai(static function (AiConfig $ai): void {
    $ai->driver('openai') // optional override; falls back to config('tabula.ai.driver')
        ->query(true)
        ->summarize(true)
        ->copyableBrief(enabled: true, defaultIncludeSnapshot: false, auditCopies: false)
        ->briefTitle('Orders Operations') // optional heading override (BiDi/control chars stripped, max 120 chars)
        ->importAssist(true)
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
        ->examplePrompts([
            'High-value pending orders from last 30 days',
            'Top 50 overdue shipments sorted by amount',
            'Chart revenue by status as a bar chart',
        ])
        ->systemContext('Amounts are stored in minor units (cents).')
        ->maxPromptLength(500)
        ->maxOutputTokens(1024)
        ->cacheTtlSeconds(300)
        ->summaryCacheTtlSeconds(120)
        ->throttle('20,1')
        ->dailyLimit(100)
        ->excludeColumns(['internal_cost_cents'])
        ->excludeFilters(['internal_audit_flag'])
        ->authorize(fn (Request $req): bool => $req->user() !== null)
        ->authorizeChartComposer(fn (Request $req): bool => $req->user() !== null);
});
```

- **Natural-language query translation (`POST {uri}/ai/query`):** `AiSchemaSanitizer` builds `AiTableSchema` (with `toOutputJsonSchema()` generating a Draft 2020-12 JSON Schema constrained to authorized columns, filters, sorts, tabs, presets, groups, view modes, and date windows, placing `explanation` before `proposed_state` with schema field descriptions to improve structured-output adherence). `AiQueryProposalValidator` validates the driver's `AiQueryDriverResponse` through `TableRequestValidator` and returns an `AiQueryProposal` (`applied_chips`, `patch`, `validated_state`, `dropped_fields`, `ambiguities`, `confidence`). On the frontend, `<TableToolbar>` and `<TableCommandPalette>` (`Ask AI: "..."` fallback) open the lazy `<TableAiAssistantBar>` where users can toggle individual chips, click **Apply**, refine, dismiss, or **Undo** (`undoLastAiQuery()`).
- **Opt-in AI chart & grouping composer (`AiConfig::chartComposer(true)` + `POST {uri}/ai/chart-resolve`):** Requires `allowsQuery()`, `DataSourceCapabilities::$charts === true` (auto-disabled for `ScoutDataSource`), optional `requireDeclaredChartsOrGroups(true)`, and actor authorization (`aiChartComposer`). `AiSchemaSanitizer` exposes SQL/queryable-backed `chart_dimensions` and `chart_metrics` (omitting `MaskedTextCell`, excluded columns, relation aggregates, unjoined dot relations, and `MoneyColumn`s whose `currencyColumn` is sensitive). When the driver emits `chart_proposal`, `AiChartProposalValidator` validates it strictly against `AiTableSchema`, `AiChartComposerService` compiles transient `ChartSeries` and executes bounded server-side aggregation (`ChartDataResolver::resolveWithRollup()` / `resolveMultiSeries()` or `CollectionDataSource` parity) under `TableGuardrails::runWithTimeout()` with automatic multi-currency safety (`single`, `per_bucket`, `split`, or `blocked`). LLM prompt cache stores only the validated `chart_proposal` specification and **never** caches live `chart_preview` numbers (always recomputed authoritatively on every cache hit). `POST {uri}/ai/chart-resolve` provides zero-LLM, zero-quota re-resolution for chart-type switches, date-bucket changes, currency quick-filters, and live post-Apply filter reactivity via `<TableAiChartPreview>` and `<TableChartRenderer>`.
- **Optional browser voice-to-table input (`AiConfig::voiceInput()`):** Opt-in (`false` by default) and gated on `query(true)`. Exposes `capabilities.ai_voice_input` plus `schema.ai` flags (`voice_input`, `voice_auto_submit_to_preview`, and `voice_max_duration_seconds`, clamped `5–60` with `config('tabula.ai.voice_max_duration_seconds', 30)` as default; also configurable via `voiceAutoSubmitToPreview()` and `voiceMaxDurationSeconds()`). When enabled and the browser supports the Web Speech API (`SpeechRecognition` / `webkitSpeechRecognition`) in a secure context, `<TableAiAssistantBar>` lazy-loads `useAiVoiceInput` (`@tabula/headless`) to stream interim and final dictation into the prompt bar with **Append** / **Replace** modes, zero backend audio endpoints, and a strict preview-only guardrail (`autoSubmitToPreview` only submits `POST {uri}/ai/query` for proposal preview and never calls `applyAiProposal()`).
- **Aggregate executive summary (`POST {uri}/ai/summarize`):** Runs `TableQueryEngine` for counts, summaries, grouped subtotals, charts, and tab counts into `AiAggregateSnapshot` (sending zero raw rows unless `allowRowSample(true, maxRows: 5)` and optional `redactSampleRow()` are opted in). `<TableAiSummaryDrawer>` renders the headline, bullets, privacy badge, severity-tagged anomalies (`info` | `warning` | `critical`), and clickable `suggested_follow_ups` that pre-fill `<TableAiAssistantBar>`.
- **Copyable Executive Brief & Shareable Snapshot Link (`AiConfig::copyableBrief()`):** When `summarize(true)` and `copyableBrief(true)` are enabled, `<TableAiSummaryDrawer>` renders **Copy for Slack** (Slack `mrkdwn`), **Copy for Email** (dual-MIME `text/html` + `text/plain` via `ClipboardItem`), and **Copy as Markdown** (GFM) actions formatted client-side from the frozen summary and `summaryQueryState` (`resources/js/utils/aiBriefFormatter.ts`) with zero extra backend endpoints or migrations. When `shareableSnapshots()` is also enabled and authorized (and the snapshot store is available), users can toggle **Include shareable snapshot link** (defaulting from `defaultIncludeSnapshot`) to mint and attach a frozen `?snapshot=<ulid>` URL (`source: 'ai_brief'`), with a manual fallback preview if the browser blocks clipboard writes. Setting `auditCopies: true` emits a fire-and-forget `audit_ai_brief_copy` (`POST {uri}/set`) beacon that dispatches `Tabula\Events\TableAiBriefCopied`.
- **Smart import mapping (`POST {uri}/ai/import-assist`):** Analyzes uploaded CSV/XLSX headers against `ImportColumn` definitions (without sending cell values unless `allowImportSampleValues(true)` is opted in). Inside `<TableImportModal>`, `<TableAiImportSuggestions>` displays confidence-scored header mappings, normalization hints (`trim`, `lowercase`, `uppercase`, `date_format`, `currency_strip`, `boolean_map`, `enum_map`, `custom`), and one-click application to the column mapping state.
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

> **Security, Events & Testing:** See [AI Assistant Privacy & Proposal Validation](09-security-datasources-cli-and-testing.md#ai-assistant-privacy--proposal-validation), [Observability & Laravel Pulse](09-security-datasources-cli-and-testing.md#observability--laravel-pulse), and [Testing AI Tables (`Tabula::fakeAi()`)](09-security-datasources-cli-and-testing.md#testing-ai-tables-tabulafakeai).

---

**Next:** [08 · Frontend, Transports & Theming](08-frontend-transports-and-theming.md)

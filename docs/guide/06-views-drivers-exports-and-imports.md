# Views, Drivers, Exports & Imports

Server tables rarely live in isolation: users expect saved presets, team-locked views, shareable deep links, multi-table synchronization, compliant CSV/XLSX exports, and validated bulk imports without leaking records across tenants or unauthenticated guests. Tabula centralizes all persistence drivers, saved views, exports, imports, and database schemas behind swappable contracts and `config/tabula.php`.

---

## Configuration Reference (`config/tabula.php`)

Publish the config file via `php artisan vendor:publish --tag=tabula-config`:

<details>
<summary>Complete config/tabula.php top-level keys and defaults</summary>

| Key Path | Default | Purpose |
| --- | --- | --- |
| `tabula.transport` | `'tanstack-query'` (`TABULA_TRANSPORT`) | `'tanstack-query'`, `'inertia'`, or `'fetch'` |
| `tabula.defaults.*` | `offset`, `exact`, `per_page: 10`, `[10,25,50]`, `max_page: null`, `clamp_out_of_range_page: false`, `comfortable`, `replace`, `date_window_max_rows: 500`, `top_scrollbar: false`, `max_height: null`, `virtualize: false`, `virtual_chunk_size: 200`, `virtual_row_height: null` | Baseline defaults inherited by every `TableConfig` |
| `tabula.expandable.max_nesting_depth` | `2` | Maximum recursive sub-table depth |
| `tabula.preferences.*` | `driver: 'client'` (`TABULA_PREFERENCE_DRIVER`), `allow_saved_views: true`, `allow_shared_views: false`, `max_views_per_user_per_table: 25` | `PreferenceStore` driver + per-user saved view caps |
| `tabula.state.*` | `driver: 'url'` (`TABULA_STATE_DRIVER`), `session.persist_page: false` | `StateStore` driver (`url`, `session`, `database`, or custom) |
| `tabula.exports.*` | `csv`, `mode: 'auto'`, `auto_queue_threshold: 2000`, `chunk_size: 1000`, `max_rows: 100000`, `sanitize_formulas: true`, `schedules: []` | Streaming CSV/XLSX drivers, queue disk/TTL/status store, scheduled cron exports |
| `tabula.imports.*` | `disk: 'local'`, `path: 'tabula/imports'`, `max_file_size_kb: 10240`, `max_rows: 25000`, `auto_queue_threshold: 1000`, `ttl_minutes: 60` | Temporary upload/preview/error storage |
| `tabula.snapshots.*` | `driver: 'cache'`, `table: 'tabula_shareable_snapshots'`, `default_ttl_days: 30` | Shareable URL snapshot storage (`cache` or `database`) |
| `tabula.undo.default_ttl_seconds` | `30` | Default undo token TTL |
| `tabula.locking.*` | `default_ttl_seconds: 60`, `default_heartbeat_seconds: 20` | Presence row lock lease timings |
| `tabula.localization.*` | `rtl_locales: ['ar', 'he', 'fa', 'ur']`, `timezone_resolver: null` | Auto RTL list and app-wide timezone callback |
| `tabula.charts.max_buckets` | `60` | Safety bucket limit per chart series |
| `tabula.actions.allowed_artisan_commands` | `null` | Global allowlist for `ArtisanAction` |
| `tabula.cache.*` | `prefix: 'tabula:cache'`, `default_ttl_seconds: 60` | Default cache store & TTL for `TableConfig::cache()` |
| `tabula.theme` | `'default'` | Default UI theme (`'default'`, `'minimal'`, or custom registered theme) |
| `tabula.plugins` | `[]` | Global `TablePlugin` instances applied to every table |
| `tabula.guardrails.*` | `max_execution_ms: null`, `max_filter_count: 20`, `max_search_terms: 10` | Query DoS and execution timeout limits |
| `tabula.idempotency.*` | `enabled: true`, `ttl_seconds: 600`, `lock_seconds: 30` | `Idempotency-Key` deduplication & atomic cache locks |
| `tabula.observability.*` | `events: true`, `slow_threshold_ms: 500`, `log_channel: null`, `pulse: false` | Slow table logging and Laravel Pulse integration |
| `tabula.queue.tenancy_initializer` | `null` | Callback rehydrating tenant context inside queued jobs |
| `tabula.typegen.*` | `paths: [app_path('Tables')]`, `output: resource_path('js/types/tabula.d.ts')` | `php artisan tabula:types` defaults |
| `tabula.debug` | `false` (`TABULA_DEBUG`) | Emits `TableDebugFooter` query/timing telemetry |
| `tabula.security.*` | `row_key_encoder: 'encrypted'`, `bind_row_keys_to_table: true`, `bind_row_keys_to_route_scope: true`, `bind_row_keys_to_user: false`, `encrypt_inertia_history: 'auto'` | HMAC-SIV row key scoping and Inertia history encryption |
| `tabula.ai.*` | `driver: 'null'` (`TABULA_AI_DRIVER`), `expose_error_details: false` (`TABULA_AI_EXPOSE_ERROR_DETAILS`), `max_prompt_length: 500`, `max_quick_create_snippet_length: 2000`, `max_output_tokens: 1024`, `multi_turn_max_turns: 5`, `max_pin_rows: 10`, `max_compare_rows: 4`, `batch_edit_max_changes: null`, `cache_store: null`, `cache_ttl_seconds: 300`, `summary_cache_ttl_seconds: 120`, `quick_create_cache_ttl_seconds: 0`, `outlier_cache_ttl_seconds: 120`, `outlier_max_execution_ms: 3000`, `what_if_cache_ttl_seconds: 120`, `what_if_max_rows: 25000`, `formula_preview_rows: 5` (`TABULA_AI_FORMULA_PREVIEW_ROWS`), `diagnostics_cache_ttl_seconds: 60`, `diagnostics_max_execution_ms: 3000`, `daily_limit: null`, `multi_language: false`, `response_locale_mode: 'table_locale'`, `allowed_response_locales: []`, `actions.*` (`ttl_seconds: 300`, `default_per_page: 25`, `max_per_page: 100`, `max_affected_rows: 2000`, `hard_max_affected_rows: 10000`, `max_preview_columns: 6`, `max_row_candidates: 200`, `require_typed_confirm_for_danger: true`, `read_only_transaction: true`), `row_drill_down_candidate_limit: 10`, `approval_triage` (`cache_ttl_seconds: 60`, `handoff_ttl_seconds: 300`, `due_soon_hours: 24`, `max_scan_rows: 2000`, `hard_max_scan_rows: 10000`, `read_only_transaction: true`), `voice_max_duration_seconds: 30`, `prompt_library` (`driver: 'null'`, `allow_shared_prompts: false`, `max_prompts_per_user_per_table: 25`, `max_shared_prompts_per_table: 50`), `drivers.null`, `drivers.array`, `drivers.gemini` (`GEMINI_API_KEY`, `GEMINI_MODEL: 'gemini-3.5-flash-lite'`, `GEMINI_BASE_URL`, `GEMINI_NAME`, `GEMINI_PROJECT_NAME`, `GEMINI_PROJECT_NUMBER`, `TABULA_AI_GEMINI_TIMEOUT: 20`, `TABULA_AI_GEMINI_CONNECT_TIMEOUT: 5`, `TABULA_AI_GEMINI_TEMPERATURE: 0.1`, `TABULA_AI_GEMINI_MAX_OUTPUT_TOKENS: 2048`) | Opt-in schema-constrained AI assistant adapter (`'null'`, `'array'`, `'gemini'`, or custom via `Tabula::extendAiDriver()`), column visibility/layout, row pinning & comparison, confirmed actions, batch cell edit staging, conditional formatting, safe formula columns, multi-turn context bounds, quick-create/outlier/what-if caps, multi-language reply policy, row drill-down, approval triage, diagnostics, voice duration, and prompt library defaults |
| `tabula.ai.token_budgets.*` | `enabled: false` (`TABULA_AI_TOKEN_BUDGETS_ENABLED`), `store: 'cache'` (`TABULA_AI_TOKEN_BUDGET_STORE`), `timezone: 'UTC'` (`TABULA_AI_TOKEN_BUDGET_TIMEZONE`), `limits` (`TABULA_AI_USER_DAILY_TOKENS`, `TABULA_AI_USER_MONTHLY_TOKENS`, `TABULA_AI_TENANT_DAILY_TOKENS`, `TABULA_AI_TENANT_MONTHLY_TOKENS` — all `null`), `warning_threshold_percent: 80`, `reserve_estimated_tokens: true`, `min_reserve_tokens: 256`, `reservation_ttl_seconds: 120`, `chars_per_token: 4`, `weighting` (`mode: 'total'`, `input_weight: 1.0`, `output_weight: 1.0`, `thought_weight: 1.0`, `cached_weight: 0.25`), `missing_tenant_behavior: 'reject'`, `tenant_resolver: null`, `stores.cache` (`prefix: 'tabula:ai:budget'`, `lock_seconds: 10`, `lock_wait_seconds: 3`), `stores.database` (`table: 'tabula_ai_token_usage'`, `retention_days: 90`) | Opt-in per-user & per-tenant AI token budget caps, pre-flight reservations, weighting, and usage metering stores (`'cache'`, `'database'`, `'array'`, `'null'`, or custom via `Tabula::extendAiTokenBudgetStore()`) |
| `tabula.routing.*` | `middleware: ['web']`, `export_throttle: '10,1'`, `filter_options_throttle: '60,1'`, `ai_throttle: '20,1'`, `ai_action_propose_throttle: 20`, `ai_action_items_throttle: 60`, `ai_approval_triage_throttle: null` | Base route middleware and built-in rate limits |

</details>

---

## `PreferenceStore` & `StateStore` Drivers (and Guest Safeguards)

### Built-In Drivers & Custom Extensions

- **Preferences & Saved Views (`PreferenceStore`):** `'client'` *(localStorage)*, `'null'`, `'session'`, `'database'`. Register custom drivers with `Tabula::extendPreferenceDriver('redis', fn ($app, $cfg) => new RedisPreferenceStore(...))`.
- **Query State Persistence (`StateStore`):** `'url'` *(default, bookmarkable query string)*, `'session'`, `'database'`. Register custom drivers with `Tabula::extendStateDriver('redis', fn ($app, $cfg) => ...)`.

Use `$config->preferenceDriver('database')` and `$config->stateDriver('session')` to override drivers per table. When `'database'` is enabled globally, supply `tabula.preferences.drivers.database.scope_resolver` (`fn (?Request $req): ?string => ...`) to isolate records by tenant/team ID.

### Guest / Unauthenticated Table Safeguards

- `PreferenceManager::resolveEffectiveDriverName()` automatically downgrades `'database'` to `'client'` whenever `$request->user() === null` so public/guest tables never attempt orphan database writes.
- `TableSetController` explicitly returns HTTP `401`/`403` (`unauthorized`) on `save_preferences`, `reset_preferences`, `save_view`, `update_view`, `delete_view`, and `duplicate_view` when the table configures `'database'` without an authenticated user, and row lock operations (`acquire_lock`, `heartbeat_lock`, `release_lock`) always require an authenticated user.
- `$config->allowGuestMutations(bool)` (`false` by default) controls only the `php artisan tabula:doctor` static audit warning and is NOT a runtime block inside `PolicyResolver`. Runtime write protection on mutation endpoints (`component_interaction`, `create_row`, `action`, `reorder`, etc.) requires overriding `AbstractTable::authorize()`, enabling `$config->usePolicy()`, defining per-action/per-cell `authorize()` callbacks, or attaching `auth` middleware on `Route::table()`.

---

## Preset Views, Personal Views, Team-Locked Views & Snapshots

### 1. Code-Defined `PresetView`

Define read-only views directly in `presetViews()`:

```php
public function presetViews(): array
{
    return [
        PresetView::make('high_priority', 'High Priority Queue')
            ->group('Operations')
            ->filters(['status' => 'pending'])
            ->sort([['column' => 'amount_cents', 'direction' => 'desc']])
            ->visibleColumns(['order_number', 'customer_name', 'amount_cents', 'status'])
            ->pinnedColumns(left: ['order_number'])
            ->default()
            ->authorize(fn (Request $req) => $req->user() !== null),
    ];
}
```

Or return a default view key dynamically from `defaultView(Request $request): ?string`.

### 2. Personal & Shared/Locked Team Views

Enable saving views in `configure(TableConfig $config)`:

```php
$config
    ->allowSavedViews(enabled: true, allowShared: true)
    ->manageLockedViews(fn (Request $req): bool => $req->user()?->role === 'admin');
```

- Users create/update/delete personal views up to `max_views_per_user_per_table` (`25` by default).
- Admins (where `manageLockedViews` returns `true`) can share views (`is_shared: true`), restrict visibility (`visible_to_roles`, `shared_with_users`, `shared_with_teams`), or lock them (`is_locked: true`).
- Non-owners viewing a shared/locked view can trigger `duplicate_view` (`POST {uri}/set`) to fork an editable personal copy.
- **Schema evolution:** Bump `schemaVersion()` on `AbstractTable` and override `migrateSavedState(array $state, int $fromVersion): array`; `SavedViewData::migrateAndSanitize()` and `ColumnPreferences::reconcile()` upgrade older saved views and user preferences, pruning deleted or unauthorized columns, sorts, pinnable keys, filters, and per-page options while preserving newly added columns.

### 3. Shareable Snapshots (`ShareableSnapshot`)

Enable `$config->shareableSnapshots(enabled: true, ttlDays: 30, authorize: fn (Request $req): bool => ...)` to let users mint short `?snapshot=<ulid>` URLs via `create_snapshot` (`POST {uri}/set`, supporting `source: 'views_bar' | 'ai_brief'` and returning `snapshot_id`, `url`, `expires_at`, and `ttl_days`), stored in cache or `tabula_shareable_snapshots` (`tabula.snapshots.driver`).

- **Gating & Authorization:** `TablePayloadSerializer` enables `capabilities.shareable_snapshots` only when `$config->allowsShareableSnapshots()`, `PolicyResolver::authorizeShareableSnapshot()` passes (explicit `$authorize` closure, or `createSnapshot` policy/Gate ability when `$config->usesPolicy()`), and `SnapshotManager::isStoreAvailable()` confirms the configured driver is usable.
- **State Preservation & Audit:** `SavedViewData::sanitizeState()` preserves validated `date_start`, `date_end` (with `date_end >= date_start`), and `date_period` alongside columns, filters, search, tabs, presets, grouping, and view mode. When `tabula.observability.events` is `true`, creating a snapshot dispatches `Tabula\Events\TableSnapshotCreated` (`snapshotId`, `source`, `expiresAt`, `tenantScope`, `actorId`).

---

## Database Driver Migrations

Run `php artisan vendor:publish --tag=tabula-migrations` to publish these 4 migrations:

| Migration Table | Key Columns |
| --- | --- |
| `tabula_user_preferences` | `ulid('id')`, `table_name`, `owner_type`, `owner_id`, `tenant_scope`, `schema_version`, `json('preferences')`; unique index on `(table_name, owner_type, owner_id, tenant_scope)` |
| `tabula_saved_views` | `ulid('id')`, `table_name`, `owner_type`, `owner_id`, `tenant_scope`, `schema_version`, `name`, `group`, `is_shared`, `is_locked`, `json('visible_to_roles')`, `json('shared_with_users')`, `json('shared_with_teams')`, `is_default`, `json('state')` |
| `tabula_user_states` | `ulid('id')`, `table_name`, `owner_type`, `owner_id`, `tenant_scope`, `json('state')`; unique index on `(table_name, owner_type, owner_id, tenant_scope)` |
| `tabula_shareable_snapshots` | `ulid('id')`, `table_name`, `owner_type`, `owner_id`, `tenant_scope`, `json('state')`, `timestamp('expires_at')` |

<details>
<summary>Optional database tables for queued exports, saved AI prompt templates & durable AI token budgets</summary>

- **Queued export status (`tabula_exports`):** When setting `config('tabula.exports.queue.status_store')` to `'database'` (default is `'cache'`), `DatabaseExportStatusStore` reads/writes `tabula_exports` (`id`, `table_name`, `owner_id`, `status`, `format`, `disk`, `path`, `filename`, `processed_rows`, `total_rows`, `download_url`, `error`, `expires_at`, timestamps). Create this table in your app migration if you choose database status tracking instead of cache.
- **AI Prompt Library (`tabula_ai_prompt_templates`):** Code-defined `AiConfig::prompts([...])` and the `'array'`/`'cache'` `AiPromptLibraryStore` drivers require zero migrations. If you opt into `tabula.ai.prompt_library.driver = 'database'` (or `$ai->promptLibraryStore('database')`), publish the optional migration separately via `php artisan vendor:publish --tag=tabula-ai-prompt-library-migrations`.
- **AI token usage & budgets (`tabula_ai_token_usage`):** The default `'cache'` store requires zero migrations. If you choose `'database'` (`TABULA_AI_TOKEN_BUDGET_STORE=database` or `$budget->store('database')`), publish the optional migration separately with `php artisan vendor:publish --tag=tabula-ai-token-budgets-migration` and migrate `tabula_ai_token_usage` (`ulid('id')`, `scope_type`, `subject_key`, `tenant_id`, `actor_id`, `window_type`, `window_key`, `window_resets_at`, `billable_tokens`, `reserved_tokens`, `prompt_tokens`, `completion_tokens`, `total_tokens`, `thought_tokens`, `cached_tokens`, `request_count`, `json('active_reservations')`, `threshold_notified_percent`, `threshold_notified_at`; unique index on `(scope_type, subject_key, window_type, window_key)`).

</details>

---

## Multi-Table Namespacing & Linked Tables

When rendering multiple tables on one page, namespace URL query keys and coordinate search or master-detail selection:

- **URL Namespacing:** Set `$config->urlParamPrefix('orders')` (or chain `$ordersTable->withUrlPrefix('orders')`). `UrlStateCoordinator` reads/writes `?orders[page]=2&orders[filters][status]=pending` without colliding across sibling `<DataTable>` instances.
- **Federated Search:** Use `useFederatedTableSearch(['orders', 'invoices'])` (backed by `tableSearchCoordinator`) to broadcast a single global search input across registered tables and display per-table hit counts.
- **Master-Detail Linking (`tableLinkBus`):** `useServerTable()` automatically publishes the active selected/focused row on any table to `tableLinkBus.publish(tableName, row)`. Configure `linked_from` (`LinkedFromSchema`) on a child table schema (`{ source_table: 'orders', target_filter: 'order_id', source_key: 'id', empty_behavior: 'show_empty' }`), or subscribe directly with `useTableLinkBus().getSelection('orders')`, so selecting an Order filters the child Invoices table automatically. `tableLinkBus` also exposes `getLinkedTargets(sourceTable)`, `getCurrentSelection(tableName)`, and `restoreSelection(tableName, selection)` for automatic target discovery and undo in AI `rowDrillDown()`.

---

## Streaming Exports & Scheduled Exports

Configure exports on `AbstractTable::export()`:

```php
use Tabula\Enums\ExecutionMode;
use Tabula\Exports\ExportConfig;

public function export(): ?ExportConfig
{
    return ExportConfig::make()
        ->formats(['csv', 'xlsx'])
        ->filename('orders-report')
        ->mode(ExecutionMode::Auto)
        ->queueThreshold(2000)
        ->maxRows(100000)
        ->authorize(fn (Request $req) => $req->user() !== null)
        ->allowColumnSelection(true)
        ->allowScopeSelection(true) // filtered, selected, page
        ->withMetadataHeader(true)
        ->watermark(fn (Request $req) => 'Generated by ' . $req->user()?->email)
        ->sanitizeFormulas(true); // Neutralizes =, +, -, @ prefixes in CSV/XLSX
}
```

- **Sync vs Queued:** `ExecutionMode::Auto` streams immediately below `queueThreshold()`, or dispatches a background job that writes to `tabula.exports.queue.disk` and serves a time-limited signed URL (`GET {uri}/export/{exportId}/download`), firing `TableExportRequested`, `TableExportCompleted` / `TableExportFailed`, and `TableExportDownloaded`.
- **Custom format drivers:** Register via `Tabula::extendExportDriver('json', fn () => new JsonExportDriver)`.
- **Scheduled recurring exports:** Declare `ScheduledExport::make('daily_orders', OrdersTable::class)->dailyAt('06:00')->timezone('UTC')->format('xlsx')->store('s3', 'reports')->mail(['ops@example.com'])` in `config('tabula.exports.schedules')` and schedule `php artisan tabula:run-scheduled-exports` every minute in Laravel's scheduler.

### Multi-Sheet XLSX Lookup Sheets & Dropdown Validation (`XlsxLookupSheet`)

When `openspout/openspout` is installed, `.xlsx` exports and `.xlsx` import templates can include extra reference worksheets (`Ref_*`) and native Excel `<dataValidations>` dropdown lists:

- **Automatic relation lookups:** `includeRelationLookups(bool $enabled = true)` *(default `true` on `ExportConfig` and `ImportConfig`)* auto-generates `Ref_*` sheets from `SelectCell` and `EnumCell` columns.
- **Explicit lookup sheets:** Attach custom sheets via `lookupSheet(XlsxLookupSheet|Closure $sheet)` or `lookupSheets([...])` using:
  - `XlsxLookupSheet::make(columnKey, sheetName, options)` for static value lists or `value => label` maps,
  - `XlsxLookupSheet::fromQuery(columnKey, sheetName, $query, valueColumn, ?labelColumn)` for compact SQL lookups, and
  - `XlsxLookupSheet::fromNestedQuery(columnKey, sheetName, $parentQuery, childRelation, parentColumn, childColumn, pathDelimiter: ' > ')` for 2-level hierarchy tokens.
- `XlsxLookupSheet::sanitizeSheetName()` enforces valid Excel `Ref_*` names capped at `31` characters, and `OpenSpoutXlsxDriver` invokes `XlsxDropdownInjector` to bind OOXML dropdown validation on unencrypted workbooks.

---

## Tenant-Scoped Imports (`ImportConfig`)

```php
use App\Models\Customer;
use App\Models\Order;
use App\Models\Tag;
use Illuminate\Http\Request;
use Tabula\Imports\ImportColumn;
use Tabula\Imports\ImportConfig;

public function import(): ?ImportConfig
{
    return ImportConfig::make()
        ->formats(['csv', 'xlsx'])
        ->authorize(fn (Request $req) => $req->user()?->can('create', Order::class) === true)
        ->fillScope(fn (Request $req) => ['team_id' => $req->user()?->current_team_id])
        ->withTemplateExampleRow(true)
        ->columns([
            ImportColumn::make('order_number', 'Order #')->required()->unique('orders')->aliases(['order_no']),
            ImportColumn::make('customer_email', 'Email')->required()->rules(['email'])->example('ops@acme.test'),
            ImportColumn::make('customer_id', 'Customer')->belongsTo(Customer::class, lookupColumn: 'email'),
            ImportColumn::make('tag_ids', 'Tags')->belongsToMany('tags', Tag::class, lookupColumn: 'name')->nullable(),
            ImportColumn::make('amount_cents', 'Amount')->required()->transform(fn ($v) => (int) $v),
        ])
        ->upsertBy('order_number')
        ->afterRow(static function (Order $order, array $validatedRow, Request $request, bool $wasUpdated): void {
            // Optional post-save hook with created vs updated status
        });
}
```

- **Zero-boilerplate model persistence:** `handleRow()` is optional. When omitted, `ImportExecutor` instantiates or updates `$table->query()->getModel()`, merges `fillScope()`, matches `upsertBy()` keys strictly through `$table->query()`, and executes any post-save relation sync inside `DB::transaction()` chunks (`persistChunk()` prefetches relation targets and single-column `upsertBy()` keys in `500`-ID batches). Pass `->handleRow(...)` whenever custom persistence is needed.
- **Relational & validation helpers on `ImportColumn`:** Supports `nullable()`, `unique(string $table, ?string $column = null)` *(automatically stripped by `buildRules()` for `upsertBy()` key columns so updates do not fail self-uniqueness)*, `example()`, and **10 Eloquent relation mappers**: `belongsTo()`, `hasOne()`, `morphOne()`, `belongsToMany()`, `morphToMany()`, `morphedByMany()`, `hasMany()`, `morphMany()`, `morphTo()`, and `nestedRelation()`.
- **Multi-stage workflow:** Users download CSV or multi-sheet XLSX templates (`GET {uri}/import/template`, populated with an optional sample row and `Ref_*` lookup tabs), upload a file for delimiter/encoding auto-detection & dry-run validation (`POST {uri}/import/preview`), optionally download rejected rows with error messages (`GET {uri}/import/{importId}/errors`), and commit idempotently (`POST {uri}/import`).

## Pruning Temporary Artifacts (`tabula:prune`)

Schedule daily cleanup of expired snapshots, temporary import previews/error CSVs, queued export files, completed bulk batch status records, and expired `tabula_ai_token_usage` rows (older than `tabula.ai.token_budgets.stores.database.retention_days`, default `90`, when using the `'database'` store):

```bash
php artisan tabula:prune
```

---

**Next:** [07 · Details, View Modes & Power UX](07-details-view-modes-and-power-ux.md) · [CLI & Testing](09-security-datasources-cli-and-testing.md)

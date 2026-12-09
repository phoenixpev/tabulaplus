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
| `tabula.exports.*` | `csv`, `mode: 'auto'`, `auto_queue_threshold: 2000`, `chunk_size: 1000`, `max_rows: 100000`, `sanitize_formulas: true`, `xlsx` (`max_slots: 50`, `max_matrix_options: 100`, `default_lookup_limit: 500`, `max_validation_rows: 1000`), `schedules: []` | Streaming CSV/XLSX drivers, multi-sheet XLSX limits, queue disk/TTL/status store, scheduled cron exports |
| `tabula.imports.*` | `disk: 'local'`, `path: 'tabula/imports'`, `max_file_size_kb: 10240`, `max_rows: 25000`, `auto_queue_threshold: 1000`, `ttl_minutes: 60`, `require_scoped_auto_lookups: false`, `xlsx` (`max_sheets: 20`, `max_child_rows: 100000`, `max_matrix_cells: 500000`, `max_uncompressed_xml_bytes: 52428800`) | Temporary upload/preview/error storage, scoped lookup enforcement, and XLSX workbook zip-bomb/row limits |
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
| `tabula.generator.*` | `table_namespace: 'App\\Tables'`, `table_path: null` (`app_path('Tables')`), `model_paths: null` (`[app_path('Models')]`), `extra_sensitive_patterns: []`, `async_options_row_threshold: 50`, `default_per_page: 25`, `per_page_options: [10, 25, 50, 100]` | `tabula:generate` / `make:table --table=` schema scaffolder defaults |
| `tabula.debug` | `false` (`TABULA_DEBUG`) | Emits `TableDebugFooter` query/timing telemetry |
| `tabula.security.*` | `row_key_encoder: 'encrypted'`, `bind_row_keys_to_table: true`, `bind_row_keys_to_route_scope: true`, `bind_row_keys_to_user: false`, `encrypt_inertia_history: 'auto'` | HMAC-SIV row key scoping and Inertia history encryption |
| `tabula.routing.*` | `middleware: ['web']`, `export_throttle: '10,1'`, `filter_options_throttle: '60,1'` | Base route middleware and built-in rate limits |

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

Enable `$config->shareableSnapshots(enabled: true, ttlDays: 30)` to let users mint short `?snapshot=<ulid>` URLs via `create_snapshot` (`POST {uri}/set`), stored in cache or `tabula_shareable_snapshots` (`tabula.snapshots.driver`).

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
<summary>Optional database table for queued export tracking</summary>

When setting `config('tabula.exports.queue.status_store')` to `'database'` (default is `'cache'`), `DatabaseExportStatusStore` reads/writes `tabula_exports` (`id`, `table_name`, `owner_id`, `status`, `format`, `disk`, `path`, `filename`, `processed_rows`, `total_rows`, `download_url`, `error`, `expires_at`, timestamps). Create this table in your app migration if you choose database status tracking instead of cache.

</details>

---

## Multi-Table Namespacing & Linked Tables

When rendering multiple tables on one page, namespace URL query keys and coordinate search or master-detail selection:

- **URL Namespacing:** Set `$config->urlParamPrefix('orders')` (or chain `$ordersTable->withUrlPrefix('orders')`). `UrlStateCoordinator` reads/writes `?orders[page]=2&orders[filters][status]=pending` without colliding across sibling `<DataTable>` instances.
- **Federated Search:** Use `useFederatedTableSearch(['orders', 'invoices'])` (backed by `tableSearchCoordinator`) to broadcast a single global search input across registered tables and display per-table hit counts.
- **Master-Detail Linking (`tableLinkBus`):** `useServerTable()` automatically publishes the active selected/focused row on any table to `tableLinkBus.publish(tableName, row)`. Configure `linked_from` (`LinkedFromSchema`) on a child table schema (`{ source_table: 'orders', target_filter: 'order_id', source_key: 'id', empty_behavior: 'show_empty' }`), or subscribe directly with `useTableLinkBus().getSelection('orders')`, so selecting an Order filters the child Invoices table automatically.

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

- **Automatic relation lookups:** `includeRelationLookups(bool $enabled = true)` *(default `true` on `ExportConfig` and `ImportConfig`)* auto-generates `Ref_*` sheets from `SelectCell`, `TagListCell`, and `EnumCell` columns, plus `ImportColumn` relation/lookup definitions (`belongsTo`, `belongsToMany`, `morphTo`, `lookupOptions`).
- **Explicit lookup sheets:** Attach custom sheets via `lookupSheet(XlsxLookupSheet|Closure $sheet)` or `lookupSheets([...])` using:
  - `XlsxLookupSheet::make(columnKey, sheetName, options)` for static value lists or `value => label` maps,
  - `XlsxLookupSheet::fromQuery(columnKey, sheetName, $query, valueColumn, ?labelColumn)` for compact SQL lookups,
  - `XlsxLookupSheet::fromNestedQuery(columnKey, sheetName, $parentQuery, childRelation, parentColumn, childColumn, pathDelimiter: ' > ')` for 2-level hierarchy tokens, and
  - `XlsxLookupSheet::makeToggleSheet(checkedValue: 'Yes', uncheckedValue: 'No')` for `Ref_Toggle` dropdowns used by matrix sheets.
- `XlsxLookupSheet::sanitizeSheetName()` enforces valid Excel `Ref_*` names capped at `31` characters. `OpenSpoutXlsxDriver` invokes `XlsxDropdownInjector::injectWorkbook()` to apply OOXML `<sheetViews>` (via `freezeHeaderRow()`), `<autoFilter>` (via `autoFilter()`), and `<dataValidations>` across Sheet 1 and companion sheets in a single O(1)-memory `ZipArchive` pass on unencrypted workbooks.

### Macro-Free XLSX Multi-Selection & 1:N Companion Sheets (`XlsxMultiSelectMode`)

Excel does not allow native multi-select dropdowns without VBA macros. Tabula provides four macro-free `Tabula\Enums\XlsxMultiSelectMode` strategies configurable at the table level (`$exportConfig->multiSelectMode(...)`, `$importConfig->multiSelectMode(...)`, `$exportConfig->allowMultiSelectModeSelection([...])`) or per column, with O(1) NDJSON disk-spooled streaming (`XlsxSpoolBuffer`) and full `GenerateTableExportJob` / `ImportTableRowsJob` queued parity:

| Mode | Strategy & Key API | Round-Trip Behavior |
| --- | --- | --- |
| `XlsxMultiSelectMode::Delimited` *(default)* | Joins multiple values in a single primary cell using `Column::exportSeparator()`. | Normalizes `TagListCell`, `SelectCell::multiple()`, nested arrays, and hierarchy tokens cleanly on export and splits tokens on import. |
| `XlsxMultiSelectMode::Slots` | `Column::exportSlots(minSlots: 3, maxSlots: null, autoExpand: true, headerPattern: '{label} [{n}]', allowDuplicates: false, overflow: 'join_last')` and `ImportColumn::slots(...)` (`XlsxSlotConfig`). | Expands each multi-value column into `{label} [1]..[n]` columns (capped by `tabula.exports.xlsx.max_slots`, default `50`) with single-select `Ref_*` dropdowns; `ImportSlotCoalescer` merges slot groups back into lists during preview/commit. |
| `XlsxMultiSelectMode::ChildSheet` | `Column::exportChildSheet($relation, $attr)` or `$exportConfig->childSheet(...)` / `$importConfig->childSheet(...)` with `XlsxChildSheet::make()` & `XlsxChildColumn` (or `XlsxChildSheet::fromValues()`). | Exports 1:N child records onto dedicated `Rel_*` worksheets linked by `parentKey()`. Supports simple 2-column sheets or multi-attribute child rows with `XlsxChildColumn::belongsTo()` `Ref_*` dropdowns, `syncMode('replace' \| 'append' \| 'upsert')`, `upsertBy()`, `pruneMissing()`, `parentLinkMode('workbook' \| 'workbook_or_scoped_db')`, `exportQuery()`, `createDefaults()`, and `fillScope()`. Use `csvChildSheetFallback('delimited' \| 'omit' \| 'reject')` to control CSV exports when child sheets are defined. |
| `XlsxMultiSelectMode::Matrix` | `Column::exportMatrix()`, `ImportColumn::matrix()`, or `ImportConfig::matrixSheet()` (`XlsxMatrixConfig`). | Exports a `Matrix_*` companion worksheet with one column per option (`Yes`/blank with `Ref_Toggle` dropdown, capped by `tabula.exports.xlsx.max_matrix_options`, default `100`, with `onMatrixOverflow('fallback' \| 'throw')`). On import, `Matrix_*` selections authoritatively override Sheet 1 values. |

```php
use Tabula\Enums\XlsxMultiSelectMode;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\XlsxChildColumn;
use Tabula\Exports\XlsxChildSheet;

public function export(): ?ExportConfig
{
    return ExportConfig::make()
        ->formats(['csv', 'xlsx'])
        ->multiSelectMode(XlsxMultiSelectMode::Slots)
        ->allowMultiSelectModeSelection([
            XlsxMultiSelectMode::Delimited,
            XlsxMultiSelectMode::Slots,
            XlsxMultiSelectMode::ChildSheet,
            XlsxMultiSelectMode::Matrix,
        ])
        ->freezeHeaderRow()
        ->autoFilter()
        ->childSheet(
            XlsxChildSheet::make('line_items', 'items', 'Rel_LineItems')
                ->parentKey('order_number')
                ->syncMode('upsert')
                ->upsertBy(['sku'])
                ->pruneMissing()
                ->columns([
                    XlsxChildColumn::make('sku', 'SKU')->required()->belongsTo(Product::class, lookupColumn: 'sku'),
                    XlsxChildColumn::make('qty', 'Qty')->required()->rules(['integer', 'min:1']),
                ]),
        );
}
```

- **Progressive-disclosure UI:** `TableExportModal` renders the Excel layout picker only when `format === 'xlsx'` and `allowMultiSelectModeSelection()` exposes more than one mode. `TableImportModal` adds a **Download XLSX template** action (when `xlsx` is enabled, honoring `?format=xlsx&layout=...`), displays detected workbook sheets with role badges (`Primary`, `Child`, `Matrix`, `Lookup (ignored)`), lets users toggle auto-merged slot columns back to single-column mapping, surfaces sheet-qualified preview errors (`Sheet!Row N`), and warns when uploading CSV for a table with companion child/matrix sheets.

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
- **Relational & validation helpers on `ImportColumn` & `ImportConfig`:** `ImportColumn` supports `nullable()`, `unique(string $table, ?string $column = null)` *(automatically stripped by `buildRules()` for `upsertBy()` key columns so updates do not fail self-uniqueness)*, `example()`, `slots()`, `matrix()`, `lookupOptions()`, `clearOnEmpty(bool)`, `lookupLabelColumn:` on `belongsTo()` / `belongsToMany()`, and **10 Eloquent relation mappers**: `belongsTo()`, `hasOne()`, `morphOne()`, `belongsToMany()`, `morphToMany()`, `morphedByMany()`, `hasMany()`, `morphMany()`, `morphTo()`, and `nestedRelation()`. `ImportConfig` adds `parentKey()`, `multiSelectMode()`, `childSheet()` / `childSheets()`, `matrixSheet()`, and `requireScopedAutoLookups(bool)` *(or global `tabula.imports.require_scoped_auto_lookups`)* to suppress unscoped auto-generated lookup dropdowns on multi-tenant tables.
- **Multi-stage workflow & XLSX security guardrails:** Users download CSV or multi-sheet XLSX templates (`GET {uri}/import/template?format=xlsx&layout=...`, populated with an optional sample row, `Rel_*` / `Matrix_*` companion sheets, and `Ref_*` lookup tabs), upload a file for delimiter/encoding auto-detection or multi-sheet XLSX parsing (`XlsxWorkbookReader` skips `Ref_*` tabs and enforces `tabula.imports.xlsx.max_sheets`, `max_child_rows`, `max_matrix_cells`, `max_uncompressed_xml_bytes`, and zip compression-ratio limits), optionally download rejected rows with sheet-qualified error coordinates (`GET {uri}/import/{importId}/errors`), and commit idempotently (`POST {uri}/import`, dispatching `ImportTableRowsJob` for queued chunks and companion child sheets).

## Pruning Temporary Artifacts (`tabula:prune`)

Schedule daily cleanup of expired snapshots, temporary import previews/error CSVs, queued export files, and completed bulk batch status records:

```bash
php artisan tabula:prune
```

---

**Next:** [07 · Details, View Modes & Power UX](07-details-view-modes-and-power-ux.md) · [CLI & Testing](09-security-datasources-cli-and-testing.md)

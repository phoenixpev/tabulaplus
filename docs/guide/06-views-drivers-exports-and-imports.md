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
| `tabula.tree.*` | `max_depth_limit: 20`, `max_eager_nodes_limit: 10000`, `max_children_per_page: 500` | Global `TreeGridView` depth, eager node, and child page caps |
| `tabula.preferences.*` | `driver: 'client'` (`TABULA_PREFERENCE_DRIVER`), `allow_saved_views: true`, `allow_shared_views: false`, `max_views_per_user_per_table: 25` | `PreferenceStore` driver + per-user saved view caps |
| `tabula.state.*` | `driver: 'url'` (`TABULA_STATE_DRIVER`), `session.persist_page: false` | `StateStore` driver (`url`, `session`, `database`, or custom) |
| `tabula.exports.*` | `csv`, `mode: 'auto'`, `auto_queue_threshold: 2000`, `chunk_size: 1000`, `max_rows: 100000`, `sanitize_formulas: true`, `schedules: []` | Streaming CSV/XLSX drivers, queue disk/TTL/status store, scheduled cron exports |
| `tabula.imports.*` | `disk: 'local'`, `path: 'tabula/imports'`, `max_file_size_kb: 10240`, `max_rows: 25000`, `auto_queue_threshold: 1000`, `ttl_minutes: 60` | Temporary upload/preview/error storage |
| `tabula.snapshots.*` | `driver: 'cache'`, `table: 'tabula_shareable_snapshots'`, `default_ttl_days: 30` | Shareable URL snapshot storage (`cache` or `database`) |
| `tabula.undo.default_ttl_seconds` | `30` | Default undo token TTL |
| `tabula.locking.*` | `default_ttl_seconds: 60`, `default_heartbeat_seconds: 20` | Presence row lock lease timings |
| `tabula.localization.*` | `rtl_locales: ['ar', 'he', 'fa', 'ur']`, `timezone_resolver: null` | Auto RTL list and app-wide timezone callback |
| `tabula.charts.max_buckets` | `60` | Safety bucket limit per chart series |
| `tabula.formatting.*` | `enabled: false`, `max_rules_per_view: 20`, `max_condition_depth: 2`, `max_predicates_per_rule: 10`, `max_in_values: 50` | Global defaults and complexity caps for user-configurable conditional formatting rules |
| `tabula.actions.allowed_artisan_commands` | `null` | Global allowlist for `ArtisanAction` |
| `tabula.actions.dry_run.*` | `token_ttl_seconds: 300`, `max_evaluated_rows: 2000`, `hard_max_evaluated_rows: 10000`, `default_sample_limit: 5`, `hard_max_sample_limit: 25`, `read_only_transaction: true` | Bulk-action dry-run token TTL, row/sample caps, and read-only DB transaction guard |
| `tabula.cache.*` | `prefix: 'tabula:cache'`, `default_ttl_seconds: 60` | Default cache store & TTL for `TableConfig::cache()` |
| `tabula.theme` | `'default'` | Default UI theme (`'default'`, `'minimal'`, or custom registered theme) |
| `tabula.plugins` | `[]` | Global `TablePlugin` instances applied to every table |
| `tabula.guardrails.*` | `max_execution_ms: null`, `max_filter_count: 20`, `max_search_terms: 10` | Query DoS and execution timeout limits |
| `tabula.custom_fields.*` | `max_fields_per_table: 50`, `max_options_per_field: 200`, `table: 'tabula_custom_fields'`, `connection: null`, `cache_store: null`, `cache_ttl_seconds: 0` | Opt-in tenant custom fields limits and DB provider storage |
| `tabula.formulas.*` | `max_columns_per_table: 10`, `max_expression_length: 1024`, `max_ast_depth: 12`, `max_ast_nodes: 64`, `max_string_length: 4096`, `table: 'tabula_formula_columns'`, `connection: null`, `cache_store: null`, `cache_ttl_seconds: 0` | Formula AST anti-DoS caps and DB provider storage |
| `tabula.idempotency.*` | `enabled: true`, `ttl_seconds: 600`, `lock_seconds: 30` | `Idempotency-Key` deduplication & atomic cache locks |
| `tabula.observability.*` | `events: true`, `slow_threshold_ms: 500`, `log_channel: null`, `pulse: false` | Slow table logging and Laravel Pulse integration |
| `tabula.queue.tenancy_initializer` | `null` | Callback rehydrating tenant context inside queued jobs |
| `tabula.typegen.*` | `paths: [app_path('Tables')]`, `output: resource_path('js/types/tabula.d.ts')` | `php artisan tabula:types` defaults |
| `tabula.debug` | `false` (`TABULA_DEBUG`) | Emits `TableDebugFooter` query/timing telemetry |
| `tabula.security.*` | `row_key_encoder: 'encrypted'`, `bind_row_keys_to_table: true`, `bind_row_keys_to_route_scope: true`, `bind_row_keys_to_user: false`, `encrypt_inertia_history: 'auto'` | HMAC-SIV row key scoping and Inertia history encryption |
| `tabula.routing.*` | `middleware: ['web']`, `export_throttle: '10,1'`, `filter_options_throttle: '60,1'`, `action_preview_throttle: '30,1'` | Base route middleware and built-in rate limits |
| `tabula.approvals.*` | `enabled: false`, `store: 'null'` (`TABULA_APPROVAL_STORE`), `submission_driver: 'chain'` (`TABULA_APPROVAL_SUBMISSION_DRIVER`), `retention_days: null`, `role_checker: null` | Multi-stage approval store (`null`, `database`, `json_column`), submission driver (`chain`, `status`, `callback`, `null`), retention, and custom role checker |

</details>

---

## `PreferenceStore` & `StateStore` Drivers (and Guest Safeguards)

### Built-In Drivers & Custom Extensions

- **Preferences & Saved Views (`PreferenceStore`):** `'client'` *(localStorage)*, `'null'`, `'session'`, `'database'`. Register custom drivers with `Tabula::extendPreferenceDriver('redis', fn ($app, $cfg) => new RedisPreferenceStore(...))`.
- **Query State Persistence (`StateStore`):** `'url'` *(default, bookmarkable query string)*, `'session'`, `'database'`. Register custom drivers with `Tabula::extendStateDriver('redis', fn ($app, $cfg) => ...)`.

### `ApprovalStore` Drivers & Migrations

- **Built-in `ApprovalStore` drivers:** `'null'` *(default opt-in)*, `'database'` (`DatabaseApprovalStore`, normalized request/step tables with `lockForUpdate()`, unique vote constraint, and `scope_resolver` tenant isolation), and `'json_column'` (`JsonColumnApprovalStore`, zero-migration JSON column `'approval_state'` on the subject model). Register custom stores via `Tabula::extendApprovalStore('redis', fn ($app, $cfg) => ...)` and select per chain with `$chain->store('database')`.
- **Opt-in approval migrations:** Publish the two approval tables separately via `php artisan vendor:publish --tag=tabula-approvals-migrations` (`tabula_approval_requests` and `tabula_approval_steps`).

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
- **Schema evolution:** Bump `schemaVersion()` on `AbstractTable` and override `migrateSavedState(array $state, int $fromVersion): array`; `SavedViewData::migrateAndSanitize()` and `ColumnPreferences::reconcile()` upgrade older saved views and user preferences, pruning deleted or unauthorized columns, sorts, pinnable keys, filters, and per-page options while preserving newly added columns. When conditional formatting is enabled, `PresetView::formattingRules()`, `SavedViewData`, `ColumnPreferences`, and `ShareableSnapshot` persist and re-sanitize `formatting_rules` per viewer without additional database migrations (see [User-Configurable Conditional Formatting Rules](07-details-view-modes-and-power-ux.md#user-configurable-conditional-formatting-rules)).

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
<summary>Optional custom fields & formula columns migrations (`--tag=tabula-custom-fields-migrations`)</summary>

Run `php artisan vendor:publish --tag=tabula-custom-fields-migrations` only if using `DatabaseCustomFieldProvider` or `DatabaseFormulaColumnProvider`:

| Migration Table | Key Columns |
| --- | --- |
| `tabula_custom_fields` | `ulid('id')`, `table_name`, `tenant_scope`, `key`, `label`, `type`, `storage_mode`, `storage_target`, capability flags (`sortable`, `searchable`, `filterable`, `editable`, `exportable`, `importable`, `hidden_by_default`, `required`), `json('default_value')`, `json('validation_rules')`, `json('options')`, `json('settings')`, `position`, `is_active` |
| `tabula_formula_columns` | `ulid('id')`, `table_name`, `tenant_scope`, `owner_type`, `owner_id`, `is_shared`, `key`, `label`, `expression`, `format`, `json('format_options')`, `sql_sortable`, `position`, `is_active` |

</details>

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
- **Optional XLSX conditional formatting styling:** When both `$config->allowConditionalFormatting(allowExportStyling: true)` and a matching active rule set are present, `ExportRunner` passes an `ExportFormattingContext` to `OpenSpoutXlsxDriver` and maps winning row/cell styles via `ExportStylePalette` (while `CsvExportDriver` ignores styling and `MaskedTextCell` columns remain strictly excluded).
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
- **Relational & validation helpers on `ImportColumn`:** Supports `nullable()`, `unique(string $table, ?string $column = null)` *(automatically stripped by `buildRules()` for `upsertBy()` key columns so updates do not fail self-uniqueness)*, `example()`, `jsonPath(string $path)` / `targetAttribute()` *(routes imported values to nested Eloquent JSON attributes)*, `afterSaveOnly()` *(skips parent `forceFill` for post-save relation/EAV hooks)*, and **10 Eloquent relation mappers**: `belongsTo()`, `hasOne()`, `morphOne()`, `belongsToMany()`, `morphToMany()`, `morphedByMany()`, `hasMany()`, `morphMany()`, `morphTo()`, and `nestedRelation()`. Adding `importable: true` in `CustomFieldsPlugin` automatically appends custom-field `ImportColumn`s and EAV post-save hooks via `TableBuilder::resolveImportConfig()`.
- **Multi-stage workflow:** Users download CSV or multi-sheet XLSX templates (`GET {uri}/import/template`, populated with an optional sample row and `Ref_*` lookup tabs), upload a file for delimiter/encoding auto-detection & dry-run validation (`POST {uri}/import/preview`), optionally download rejected rows with error messages (`GET {uri}/import/{importId}/errors`), and commit idempotently (`POST {uri}/import`).

## Pruning Temporary Artifacts (`tabula:prune`)

Schedule daily cleanup of expired snapshots, temporary import previews/error CSVs, queued export files, completed bulk batch status records, and aged terminal approval requests (when `tabula.approvals.retention_days` is set):

```bash
php artisan tabula:prune
```

---

**Next:** [07 · Details, View Modes & Power UX](07-details-view-modes-and-power-ux.md) · [CLI & Testing](09-security-datasources-cli-and-testing.md)

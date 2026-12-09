# Security, DataSources, CLI & Testing

Shipping data tables to production requires airtight row-level tenancy isolation, protection against slow SQL queries and replay attacks, adapters when rows do not live in Eloquent, diagnostic tooling, and fast test helpers. This guide covers Tabula's security guarantees, pluggable `DataSource`s, all 15 Artisan commands, and full-stack testing utilities.

---

## Security Architecture

### Policy Authorization & `WeakMap` Memoization

`AbstractTable::authorize(Request $request): bool` returns `true` in the base class (while `php artisan make:table` scaffolds `return $request->user() !== null;` via `stubs/table.stub`). Every table exposing protected or mutating data MUST override `authorize()`, enable `$config->usePolicy(OrderPolicy::class)` (pass `null` to auto-discover the policy for `$this->query()->getModel()`), or attach `auth` middleware on `Route::table()`:

- Explicit `authorize()` callbacks on tables, actions, interactions, view modes (`authorizeMove()` / `authorizeReschedule()` / `authorizeResize()` / `authorizeReassign()` / `authorizeReparent()`), exports, or imports **always take precedence** over policy inference.
- Automatic policy abilities checked when `$config->usePolicy(...)` is enabled:
  - `viewAny`: table index, data, and schema access (`PolicyResolver::authorizeTable()`).
  - `view`: `OpenDetailAction` and `ExpandableRow`.
  - `create`: `CreateAction` and `quickCreate()`.
  - `update`: `EditAction`, `BulkEditAction`, attribute-bound cell interactions including `ToggleCell` (via `InteractsWithModelAttribute`, which sets `->policyAbility('update')`), `reorderable()`, `KanbanView` move, `CalendarView` reschedule, `GanttView` reschedule/resize/reassign, `TreeGridView` reparent (checks `'update'` on source, plus `'view'` or `'update'` on target when `requireTargetUpdatePolicy(true)` is set), and presence lock acquire/heartbeat.
  - `delete`: `DeleteAction` (extends `BulkAction` and handles both single-row and bulk deletion), `restore` (`RestoreAction`), and `forceDelete` (`ForceDeleteAction`).
  - `submitForApproval` (`SubmitForApprovalAction`) and `withdrawApproval` (`WithdrawApprovalAction`).
  - `export` (`ExportConfig`), `import` (`ImportConfig`), `scheduleExport` (`ScheduledReportConfig`, also requires `export`), and `manageAlerts` (`AlertConfig`).
- **`ToggleAction` vs `ToggleCell`:** `Tabula\Actions\ToggleAction` has no default policy ability (`getPolicyAbility()` returns `null`), so `PolicyResolver` allows it by default unless you configure an explicit `->authorize(...)` callback or `->policyAbility('update')`. By contrast, `Tabula\Components\Cells\ToggleCell` (via `InteractsWithModelAttribute`) automatically checks `'update'`.
- `PolicyResolver` caches policy checks inside a per-request `WeakMap<Request, array<string, bool>>` so Octane workers never leak decisions across requests. Use `AbstractTable::authorizeMany(Collection $pageModels, Request $request)` or action `->authorizeMany()` to warm N+1 policy checks per page.
- **Background automation re-authorization & auto-pause:** Scheduled reports and alerts rehydrate the owner model via `OwnerAuthorizationGuard` (checking `tabula.automations.owner_active_resolver` and soft-deletes), re-verify table, export/alert, and Saved View permissions at run time, and fail-closed to `status = 'paused_unauthorized'` (`ScheduledExportAutoPaused` / `TableAlertAutoPaused`) if access is revoked. Guests and `publicEmbed()` payloads always receive `scheduled_reports = false` and `table_alerts = false`.

> [!WARNING]
> **Fail-open fallback for `export`, `import`, `scheduleExport`, and `manageAlerts`:** In `PolicyResolver::evaluatePolicyObject()`, if a resolved Policy class omits an `export()`, `import()`, `scheduleExport()`, or `manageAlerts()` method (and `before()` returns non-boolean) and no matching Laravel `Gate` (`Gate::has(...)`) is defined, `PolicyResolver` defaults to `true` (**fail-open**). By contrast, omitted policy methods for `viewAny`, `view`, `create`, `update`, `delete`, `restore`, and `forceDelete` **fail closed (`false`)** when no matching `Gate` exists. Always define explicit policy methods (or matching `Gate` abilities, or `->authorize(...)` callbacks on `ExportConfig`, `ImportConfig`, `ScheduledReportConfig`, and `AlertConfig`).

### `tb1_` HMAC-SIV Encrypted Row Keys & Idempotency

- **Row Key Encoding (`RowKeyEncoder`):** By default (`config('tabula.security.row_key_encoder') === 'encrypted'`), `DeterministicEncryptedRowKeyEncoder` encodes every primary key into a `tb1_` AES-256-CTR + HMAC-SHA256-SIV token bound via associated data (AAD) to the table name (`bind_row_keys_to_table`), route scope (`bind_row_keys_to_route_scope`), and optional actor (`bind_row_keys_to_user`). Built-in drivers are `'encrypted'` and `'plain'`, plus custom drivers registered via `Tabula::extendRowKeyEncoder(...)`.
- **Scoped Model Reload:** Decoding a `tb1_` key reloads the model strictly through `$table->query()` so out-of-tenant IDs return `404` even if a valid key from another team or table is replayed.
- **Idempotency Store:** Sending an `Idempotency-Key` header on POST requests engages an atomic `Cache::lock()` inside `IdempotencyStore`, preventing double execution (`409 idempotency_in_flight`), blocking payload tampering under the same key (`422 idempotency_key_reused`), and replaying cached 2xx responses with `Idempotent-Replayed: true`.

### Strict Validation, Formula Neutralization & Read/Write Routing

- **API Validation vs Web Query Recovery:** `strictApiValidation(true)` rejects unknown filter keys on API endpoints (`422`), whereas `invalid_web_query_behavior: 'fallback'` recovers broken web query links gracefully.
- **Spreadsheet Formula Neutralization:** Exports prefix cells starting with `=`, `+`, `-`, `@`, `\t`, or `\r` with a single quote unless disabled via `sanitizeFormulas(false)`.
- **Read Replica Bypass:** Configure `$config->connection('pgsql_read', forceWriteAfterMutation: true)`. After any write, Tabula sets a short-lived session marker and accepts `X-Tabula-Fresh: 1` so subsequent reads hit the primary write connection without stale replication lag.

---

## `TableGuardrails` & Statement Timeouts

Protect shared databases from runaway queries inside `configure(TableConfig $config)`:

```php
$config->guardrails(function ($guardrails): void {
    $guardrails
        ->maxExecutionMs(3000)   // Sets MySQL MAX_EXECUTION_TIME / PgSQL statement_timeout; throws TableQueryTimeoutException (HTTP 408/504)
        ->maxFilterCount(15)     // Caps concurrent active filters + rules
        ->maxSearchTerms(8)      // Caps tokenized/structured search clauses
        ->throttle('120,1');     // Rate-limits GET table reads per minute
});
```

---

## Observability & Laravel Pulse

When `config('tabula.observability.events')` is `true`, Tabula dispatches typed events across reads, mutations, reveals, exports, and export governance (`TableQueryExecuted`, `TableComponentInteracted`, `TableSensitiveValueRevealed`, `TableActionExecuted`, `TableExportRequested`, `TableExportCompleted`, `TableExportFailed`, `TableExportDownloaded`, `TableExportQuotaExceeded`, `TableExportApprovalRequested`, `TableExportApproved`, `TableExportRejected`). When export governance is enabled, export events carry an immutable [`ExportAuditContext`](06-views-drivers-exports-and-imports.md#export-governance--data-loss-prevention-dlp). Scheduled reports and alerts also dispatch `ScheduledExportCreated`, `ScheduledExportUpdated`, `ScheduledExportDeleted`, `ScheduledExportDelivered`, `ScheduledExportAutoPaused`, `TableAlertCreated`, `TableAlertUpdated`, `TableAlertDeleted`, `TableAlertEvaluated`, `TableAlertTriggered`, `TableAlertResolved`, `TableAlertAutoPaused`, and `TableAlertFailed`.
- `SlowTableLogger` writes structured warnings when queries exceed `slow_threshold_ms` (default `500`).
- Enable `tabula.observability.pulse` (`true`) to record per-table latency histograms and slow-query samples into Laravel Pulse via `TablePerformanceRecorder`.

---

## Pluggable `DataSource` Adapters

When rows come from aggregates, HTTP APIs, static collections, or Laravel Scout instead of an Eloquent model, override `AbstractTable::dataSource(): ?DataSource`:

| Adapter (`Tabula\DataSources\...`) | Constructor & Capabilities |
| --- | --- |
| `EloquentDataSource` | Default wrapper around `AbstractTable::query()` with full capabilities (`DataSourceCapabilities::all()`) |
| `QueryBuilderDataSource` | Wraps `Illuminate\Database\Query\Builder\|Closure` (`QueryBuilderDataSource::make($builder, keyColumn: 'id')`); supports offset/simple/cursor/load_more/none pagination & chunked `virtualize()` ranges, grouping, summaries, tabs, charts, JSON paths, search (`mutations: false`, `relations: false`) |
| `CollectionDataSource` | Wraps `iterable\|Closure` (`CollectionDataSource::make($items, keyColumn: 'id')`); supports offset/simple/none pagination & chunked `virtualize()` slices, lazy & eager `TreeGridView` hierarchies, in-memory filtering, sorting, grouping, summaries, tab counts, charts, and relations (`relations: true`; `cursorPagination: false`, `mutations: false`) |
| `ScoutDataSource` | Wraps Scout `Model::class\|Closure` (`ScoutDataSource::make(Order::class)->engineFilterable([...])->engineSortable([...])->hydrateEloquentUpTo(1000)`) with strict allowlisting and bounded Eloquent rehydration |

Implement `Tabula\Contracts\DataSource` (declaring accurate `DataSourceCapabilities`) to connect external gRPC/REST/ClickHouse backends directly into Tabula.

---

## Artisan CLI Reference

All 15 registered console commands:

| Command | Signature Options & Purpose |
| --- | --- |
| `tabula:install` | `--transport=`, `--preferences=`, `--patch`, `--migrate`, `--force` — Publishes config/migrations and patches Vite, TS, CSS |
| `tabula:generate` | `{table}`, `--name=`, `--connection=`, `--model=`, `--no-model`, `--with-relations`, `--no-relations`, `--with-counts`, `--with-filters`, `--with-actions`, `--include-foreign-keys`, `--include-sensitive`, `--route`, `--page=`, `--dry-run`, `--interactive`, `--force` — Introspects a SQLite/MySQL/PostgreSQL table directly via Laravel `Schema`, discovers Eloquent models/casts/relations (or falls back to `QueryBuilderDataSource`), redacts sensitive columns by default, and emits Pint-clean `tabula:doctor --strict`-compliant tables |
| `make:table` | `{name}`, `--model=`, `--table=`, `--from-table=`, `--connection=`, `--no-model`, `--with-relations`, `--no-relations`, `--with-counts`, `--with-filters`, `--with-actions`, `--include-foreign-keys`, `--include-sensitive`, `--route`, `--page=`, `--dry-run`, `--interactive`, `--force` — Scaffolds an `AbstractTable` subclass with explicit `authorize()` and optional model introspection (or delegates to the schema-to-table generator when `--table=` / `--from-table=` or schema flags are passed) |
| `make:table-component` | `{name}`, `--extends=CellComponent`, `--row`, `--vue`, `--interactive`, `--force` — Scaffolds a PHP `CellComponent` / `RowComponent` + optional Vue SFC |
| `make:table-view` | `{name}`, `--vue`, `--force` — Scaffolds a custom `TableViewMode` class + optional `ViewModeComponentProps` Vue SFC |
| `tabula:types` | `--output=`, `--path=*`, `--check` — Generates strict `.d.ts` interfaces (`Cells`, `Filters`, `Row`, `Payload`) per discovered table (`--check` fails CI if stale) |
| `tabula:doctor` | `--strict`, `--path=*` — Audits missing SQL indexes on sortable/searchable columns, relation eager loads, policy coverage, `allowGuestMutations()`, duplicate routes, and npm peer packages |
| `tabula:inspect` | `{table}` — Displays resolved drivers, mounted routes, columns, filters, tabs, actions, and compiled SQL |
| `tabula:schema` | `{table?}`, `--format=json-schema\|openapi`, `--all`, `--output=`, `--path=*` — Exports JSON Schema Draft 2020-12 or OpenAPI 3.1 fragments |
| `tabula:fixtures` | `{table}`, `--output=`, `--pretty` — Dumps a realistic `TableInitialPayload` JSON fixture for frontend/contract tests |
| `tabula:diff-components` | `--stat`, `--component=` — Diffs ejected files in `resources/js/vendor/tabula/components/` against package originals |
| `tabula:prune` | *(no flags)* — Prunes expired exports, import staging files, shareable snapshots, bulk batch statuses, aged alert run logs, export governance approvals/quota events/retention-aged audit records, and aged terminal approval requests (`tabula.approvals.retention_days`) |
| `tabula:run-scheduled-exports` | `--schedule=`, `--source=all\|code\|database`, `--table=`, `--tenant=`, `--dry-run`, `--force`, `--sync`, `--now=` — Evaluates and dispatches due code-defined `ScheduledExport` and database-backed scheduled export jobs |
| `tabula:run-alerts` | `--alert=`, `--table=`, `--tenant=`, `--dry-run`, `--force`, `--sync`, `--now=` — Evaluates and dispatches due code-defined `TableAlert` and database-backed threshold/delta alert jobs |
| `tabula:approvals:check-sla` | `--chain=`, `--table=*`, `--path=*` — Scans overdue pending approval stages, dispatches `ApprovalStageOverdue`, and triggers `onOverdue()` callbacks at most once per stage attempt |

### Schema-to-Table Scaffolding (`tabula:generate` / `make:table --table=`)

Generate a runnable, `tabula:doctor --strict`-clean `AbstractTable` directly from any SQLite, MySQL/MariaDB, or PostgreSQL table (or `schema.table` on PostgreSQL):

```bash
# Auto-discover Eloquent model, BelongsTo/HasMany relations, filters, actions, and snippets
php artisan tabula:generate orders --with-relations --with-filters --with-actions --route --page=Orders/Index

# Preview without writing files or generate from a raw table without a model (QueryBuilderDataSource)
php artisan tabula:generate legacy_audit_logs --connection=reporting --no-model --with-filters --dry-run

# Or opt into the same schema pipeline from make:table
php artisan make:table Billing/InvoicesTable --table=billing.invoices --with-filters
```

- **Security by default:** Hard-blocked credential columns (`password`, `passwd`, `passphrase`, `password_hash`, `remember_token`, `two_factor_secret`, `two_factor_recovery_codes`, `recovery_codes`, `otp_secret`, `mfa_secret`, `pin`, `pin_hash`) are permanently omitted; sensitive/PII/$hidden/`encrypted` columns are excluded unless `--include-sensitive` wraps them in `MaskedTextCell` (`sortable(false)->searchable(false)->exportable(false)`).
- **Index & `tabula:doctor --strict` alignment:** Only leading-indexed columns (plus `SortByRelation::belongsTo()` and `CountColumn`) receive `->sortable()`, `TimestampsPlugin` disables sorting on unindexed timestamps (or splits mixed index states), and `authorize()` requires an authenticated user.
- **Stub & config overrides:** Customize defaults under `tabula.generator.*` in `config/tabula.php` or publish stubs (`php artisan vendor:publish --tag=tabula-stubs`) and edit `stubs/tabula/table-generated.stub`.

---

## Testing Helpers (PHPUnit & Vitest)

### Backend Feature Tests (`InteractsWithTables`)

```php
use Tabula\Testing\InteractsWithTables;

final class OrdersTableTest extends TestCase
{
    use InteractsWithTables;

    public function test_filters_and_bulk_expedite(): void
    {
        $order = Order::factory()->create(['status' => 'pending']);

        $this->actingAs($user)
            ->table(OrdersTable::class)
            ->filter('status', 'pending')
            ->sort('amount_cents', 'desc')
            ->get()
            ->assertOk()
            ->assertRowCount(1)
            ->assertFirstRowHas('order_number', $order->order_number);

        $this->actingAs($user)
            ->table(OrdersTable::class)
            ->bulkAction('expedite', [$order])
            ->assertActionSucceeded('Expedited 1 order(s).');
    }
}
```

`PendingTableTest` provides unprefixed query mutators (`filter()`, `filters()`, `sort()`, `search()`, `tab()`, `page()`, `cursor()`, `perPage()`, `mode()`, `groupBy()`, `presets()`, `fresh()`), prefill testing helpers (`withPrefill()`, `withRows()`, `withSelectedRows()`, `withQuickCreateValues()`, `withDraftEdits()`), export governance helpers (`withExportReason()`, `approveExport()`, `rejectExport()`), and endpoint drivers (`get()`, `payload()`, `rowDetails()`, `filterOptions()`, `previewBulkAction()`, `bulkAction()`, `rowAction()`, `headerAction()`, `interact()`, `set()`, `export()`). Pass `impactToken` to `bulkAction(..., impactToken: $token)` to exercise `tb_dr_` token continuity in feature tests.

### Frontend Unit & Component Tests (`@tabula/testing`)

Build typed mock payloads and recordable transports without booting PHP inside Vitest:

```ts
import {
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '@tabula/testing'

const payload = createTablePayload({
    columns: [createColumnSchema({ key: 'order_number', label: 'Order #' })],
    rows: [createTableRow({ _key: 'tb1_1', cells: { order_number: 'ORD-100' } })],
})

const transport = createMockTransport({
    getHandler: async () => ({ ...payload, schema: null }),
})
```

Inspect recorded calls via `transport.getCalls`, `transport.setCalls`, `transport.actionCalls`, and `transport.actionPreviewCalls` (and stub previews via `actionPreviewHandler` or `enqueueActionPreviewResponse()`).

---

**Back to:** [Documentation Home](../README.md) · [Root README](../../README.md)

# Security, DataSources, CLI & Testing

Shipping data tables to production requires airtight row-level tenancy isolation, protection against slow SQL queries and replay attacks, adapters when rows do not live in Eloquent, diagnostic tooling, and fast test helpers. This guide covers Tabula's security guarantees, pluggable `DataSource`s, all 12 Artisan commands, and full-stack testing utilities.

---

## Security Architecture

### Policy Authorization & `WeakMap` Memoization

`AbstractTable::authorize(Request $request): bool` returns `true` in the base class (while `php artisan make:table` scaffolds `return $request->user() !== null;` via `stubs/table.stub`). Every table exposing protected or mutating data MUST override `authorize()`, enable `$config->usePolicy(OrderPolicy::class)` (pass `null` to auto-discover the policy for `$this->query()->getModel()`), or attach `auth` middleware on `Route::table()`:

- Explicit `authorize()` callbacks on tables, actions, interactions, view modes (`authorizeMove()` / `authorizeReschedule()`), exports, or imports **always take precedence** over policy inference.
- Automatic policy abilities checked when `$config->usePolicy(...)` is enabled:
  - `viewAny`: table index, data, and schema access (`PolicyResolver::authorizeTable()`).
  - `view`: `OpenDetailAction` and `ExpandableRow`.
  - `create`: `CreateAction` and `quickCreate()`.
  - `update`: `EditAction`, `BulkEditAction`, attribute-bound cell interactions including `ToggleCell` (via `InteractsWithModelAttribute`, which sets `->policyAbility('update')`), `reorderable()`, `KanbanView` move, `CalendarView` reschedule, and presence lock acquire/heartbeat.
  - `delete`: `DeleteAction` (extends `BulkAction` and handles both single-row and bulk deletion), `restore` (`RestoreAction`), and `forceDelete` (`ForceDeleteAction`).
  - `export` (`ExportConfig`), `import` (`ImportConfig`), and `createSnapshot` (`TableConfig::shareableSnapshots()` via `PolicyResolver::authorizeShareableSnapshot()`).
  - `aiQuery`, `aiSummarize`, `aiImportAssist`, `aiRowDrillDown`, `aiApprovalTriage`, `aiDiagnostics`, and `aiChartComposer` (`AiConfig`): `PolicyResolver::authorizeAi()` checks per-capability callbacks (`authorizeQuery()`, `authorizeSummarize()`, `authorizeImportAssist()`, `authorizeRowDrillDown()`, `authorizeApprovalTriage()`, `authorizeDiagnostics()`, `authorizeChartComposer()`), then explicit `AiConfig::authorize()`, then `$config->usePolicy()` abilities (`aiImportAssist` also requires `authorizeImport()`, `aiApprovalTriage` requires an authenticated non-embed user and active `AiApprovalBridge` chain, `aiChartComposer` requires `query`, and copyable brief / `audit_ai_brief_copy` inherit `summarize` authorization). Action diagnostics also expose `PolicyResolver::inspectActionAuthorization()` to inspect `Response::deny()` denial reasons (gated behind `AiConfig::diagnosticsRevealPolicyMessages()`).
  - `aiPromptLibraryView`, `aiPromptLibraryManage`, and `aiPromptLibraryShare` (`AiConfig` prompt library): `PolicyResolver::authorizeAiPromptLibrary()` checks capability prerequisites (`query` or `summarize`), ownership/team `manageSharedPrompts()` rules, explicit callbacks (`authorizePromptLibrary()`, `authorizeManagePrompts()`, `authorizeSharePrompts()`), explicit `AiConfig::authorize()`, then `$config->usePolicy()` abilities.
- **`ToggleAction` vs `ToggleCell`:** `Tabula\Actions\ToggleAction` has no default policy ability (`getPolicyAbility()` returns `null`), so `PolicyResolver` allows it by default unless you configure an explicit `->authorize(...)` callback or `->policyAbility('update')`. By contrast, `Tabula\Components\Cells\ToggleCell` (via `InteractsWithModelAttribute`) automatically checks `'update'`.
- `PolicyResolver` caches policy checks inside a per-request `WeakMap<Request, array<string, bool>>` so Octane workers never leak decisions across requests. Use `AbstractTable::authorizeMany(Collection $pageModels, Request $request)` or action `->authorizeMany()` to warm N+1 policy checks per page.

> [!WARNING]
> **Fail-open fallback for `export`, `import`, `createSnapshot`, and AI abilities:** In `PolicyResolver::evaluatePolicyObject()`, if a resolved Policy class omits an `export()`, `import()`, `createSnapshot()`, `aiQuery()`, `aiSummarize()`, `aiImportAssist()`, `aiRowDrillDown()`, `aiApprovalTriage()`, `aiDiagnostics()`, `aiChartComposer()`, `aiPromptLibraryView()`, `aiPromptLibraryManage()`, or `aiPromptLibraryShare()` method (and `before()` returns non-boolean) and no matching Laravel `Gate` is defined, `PolicyResolver` defaults to `true` (**fail-open**). By contrast, omitted policy methods for `viewAny`, `view`, `create`, `update`, `delete`, `restore`, and `forceDelete` **fail closed (`false`)** when no matching `Gate` exists. Always define explicit methods on your Policy class (or matching `Gate` abilities, or explicit `->authorize(...)` callbacks on `ExportConfig`, `ImportConfig`, `shareableSnapshots()`, and `AiConfig`).

### `tb1_` HMAC-SIV Encrypted Row Keys & Idempotency

- **Row Key Encoding (`RowKeyEncoder`):** By default (`config('tabula.security.row_key_encoder') === 'encrypted'`), `DeterministicEncryptedRowKeyEncoder` encodes every primary key into a `tb1_` AES-256-CTR + HMAC-SHA256-SIV token bound via associated data (AAD) to the table name (`bind_row_keys_to_table`), route scope (`bind_row_keys_to_route_scope`), and optional actor (`bind_row_keys_to_user`). Built-in drivers are `'encrypted'` and `'plain'`, plus custom drivers registered via `Tabula::extendRowKeyEncoder(...)`.
- **Scoped Model Reload:** Decoding a `tb1_` key reloads the model strictly through `$table->query()` so out-of-tenant IDs return `404` even if a valid key from another team or table is replayed.
- **Idempotency Store:** Sending an `Idempotency-Key` header on POST requests engages an atomic `Cache::lock()` inside `IdempotencyStore`, preventing double execution (`409 idempotency_in_flight`), blocking payload tampering under the same key (`422 idempotency_key_reused`), and replaying cached 2xx responses with `Idempotent-Replayed: true`.

### Strict Validation, Formula Neutralization & Read/Write Routing

- **API Validation vs Web Query Recovery:** `strictApiValidation(true)` rejects unknown filter keys on API endpoints (`422`), whereas `invalid_web_query_behavior: 'fallback'` recovers broken web query links gracefully.
- **Spreadsheet Formula Neutralization:** Exports prefix cells starting with `=`, `+`, `-`, `@`, `\t`, or `\r` with a single quote unless disabled via `sanitizeFormulas(false)`.
- **Read Replica Bypass:** Configure `$config->connection('pgsql_read', forceWriteAfterMutation: true)`. After any write, Tabula sets a short-lived session marker and accepts `X-Tabula-Fresh: 1` so subsequent reads hit the primary write connection without stale replication lag.

### AI Assistant Privacy & Proposal Validation

- **Sensitivity-Stripped Schema (`AiSchemaSanitizer` & `AiDiagnosticValueRedactor`):** Strips `MaskedTextCell` columns, `AiConfig::excludeColumns()` / `excludeFilters()` / `excludeChartColumns()`, unauthorized columns/filters/tabs/groups/viewModes, and sensitive targets before calling any `TableAiDriver`. Chart composition (`AiChartCapabilityGate`) further omits non-SQL-backed columns on SQL sources (`CountColumn`/`SumColumn`/`ExistsColumn`, unjoined dot relations, closure-only cells) and omits `MoneyColumn`s whose `currencyColumn` is sensitive. Summarization sends aggregate metrics only (`AiAggregateSnapshot`) unless `allowRowSample()` is enabled; import assist sends headers and column metadata unless `allowImportSampleValues()` is enabled; approval triage strictly enforces PII-free aggregates even when `allowRowSample(true)` is set, redacts search terms to `has_active_search: bool`, skips masked/excluded amount columns, enforces `MakerCheckerGuard`/quorum/delegation/stage checks server-side, and signs bulk review handoffs with AAD-bound `tb_ai_trg_...` `HmacSivCipher` tokens (`AiTriageHandoffTokenCodec`); diagnostics (`POST {uri}/ai/diagnose`) never send raw DB rows to `DiagnosticsAiDriver`, maintain constant-shape anti-oracle `not_found_in_scope` parity across non-existent, cross-tenant, `beforeQuery()`-excluded, and unauthorized soft-deleted records, and redact every emitted `MaskedTextCell` / hidden / excluded value through `AiDiagnosticValueRedactor`.
- **Strict Proposal Validation & Server-Side Chart Aggregation (`AiQueryProposalValidator`, `AiRowDrillDownProposalValidator`, `AiChartProposalValidator`, `AiChartComposerService`):** Rejects prototype-pollution keys (`__proto__`, `constructor`, `prototype`), restricts top-level keys to allowed `TableQueryState` patch fields (`search`, `filters`, `sort`, `tab`, `filter_presets`, `group_by`, `mode`, `date_start`, `date_end`, `date_period`, `per_page`) plus `row_drill_down` lookup rule fields and optional schema-validated `chart_proposal`, validates through `TableRequestValidator`, computes live chart data authoritatively on the server inside scoped queries and `TableGuardrails::runWithTimeout()` (auto-splitting or blocking mixed-currency `MoneyColumn` totals without ever caching `chart_preview` in the LLM prompt cache), records hallucinated/dropped keys in `dropped_fields`, returns HTTP `422` (`ai_proposal_empty`) when no valid state, drill-down rule, or chart survives, and scrubs bearer/API keys, stack traces, and filesystem paths in `AiProposalException::driverError()` (`502 ai_driver_error`).
- **Live Split-Cached Row Drill-Down (`AiRowDrillDownResolver`):** Rule translations cache only `AiRowDrillDownRule` inside `AiQueryProposal::toCacheArray()`, while resolved records are **never cached** and are always resolved live through `TableQueryEngine::execute()` (`PaginationMode::Simple`, bounded `candidateLimit`, zero `COUNT(*)`), filtering candidates through row `view`, `ExpandableRow`, and sub-table `PolicyResolver::authorizeTable()` checks with zero existence oracle on unauthorized rows, HMAC-SIV `tb1_` key encoding, and `MaskedTextCell` / `excludeColumns()` / sensitive / hidden column redaction on preview cards.
- **Browser-Only Voice Dictation (`AiConfig::voiceInput()`):** Voice-to-table input executes exclusively in the browser via the Web Speech API (`SpeechRecognition` / `webkitSpeechRecognition`) in secure contexts (`window.isSecureContext !== false`). Zero audio is transmitted to Laravel, zero backend audio endpoints exist, microphone sessions abort unconditionally on bar close, `Escape`, manual prompt edits, tab hide (`visibilitychange`), `pagehide`, and unmount, and `voiceAutoSubmitToPreview()` only ever invokes `POST {uri}/ai/query` for proposal preview—never `applyAiProposal()`.
- **Copyable Brief Output Escaping & Snapshot URL Validation:** `AiConfig::briefTitle()` and `aiBriefFormatter.ts` strip ASCII control and BiDi override characters (`U+202A–U+202E`, `U+2066–U+2069`), escape Slack `mrkdwn` (`&`, `<`, `>`, span delimiters), GFM Markdown, and Email HTML entities (`escapeHtml()`), and validate snapshot links with `sanitizeBriefSnapshotUrl()` (same-origin HTTPS/HTTP, no credentials or unsafe characters, valid `[snapshot]` ULID).
- **Prompt Library Interpolation & Filter Privacy (`AiPromptInterpolator` / `AiPromptLibraryService`):** Enforces strict 1:1 `{param_key}` parity, single-pass non-recursive substitution, control-byte stripping, prototype-pollution key rejection (`__proto__`, `constructor`, `prototype`), `maxPromptLength` caps, per-request `SelectFilter` option hydration (never leaking hidden, excluded, sensitive, or async filters), strict `(tenant_scope, table_name, owner_type, owner_id)` + role/team/user isolation, and `DatabaseAiPromptLibraryStore` `WeakMap<Request, ...>` memoization (`flushRequestCache()`).
- **Signed Public Embeds & Tenant Budget Isolation:** `TablePayloadSerializer::stripPayloadForEmbed()` clears `schema.ai`, `capabilities.ai_*` (`ai_query`, `ai_summarize`, `ai_import_assist`, `ai_row_drill_down`, `ai_approval_triage`, `ai_diagnostics`, `ai_chart_composer`, `ai_copyable_brief`, `ai_voice_input`, and `ai_prompt_library`), and `endpoints.ai_*` (`ai_query`, `ai_chart_resolve`, `ai_summarize`, `ai_import_assist`, `ai_approval_triage`, `ai_diagnose`, `ai_prompts`, and `ai_prompt_item`) on read-only embeds, and `TableAiController` / `TableAiService` block embed AI calls (`404`). When AI token budgets are enabled with a tenant cap and tenant resolution returns `null`, `AiTokenBudgetEnforcer` defaults to `missing_tenant_behavior: 'reject'` (throwing `AuthorizationException`) and hashes storage subject keys (`user:` SHA-256 of `{tenant, actor}`, `tenant:` SHA-256 of `tenantId`).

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

When `config('tabula.observability.events')` is `true`, Tabula dispatches typed events across reads, mutations, reveals, exports, snapshots, and AI executions (`TableQueryExecuted`, `TableComponentInteracted`, `TableSensitiveValueRevealed`, `TableActionExecuted`, `TableExportRequested`, `TableExportCompleted`, `TableExportFailed`, `TableExportDownloaded`, `TableSnapshotCreated`, `TableAiQueryExecuted` — logging `promptHash`, optional `promptTemplateId`, `AiTokenUsage` including `thoughtTokens`/`cachedTokens`, and `'ok' | 'empty' | 'error' | 'rate_limited' | 'budget_exceeded'` status without storing raw prompt text — opt-in `TableAiBriefCopied` when `AiConfig::copyableBrief(..., auditCopies: true)` is enabled, and `TableAiPromptLibraryChanged` for saved template CRUD).
- When AI token budgets are enabled, Tabula also dispatches:
  - `TableAiTokenUsageRecorded` on every reconciled non-cached AI call (with raw/billable token counts, `estimated`, `estimatedCostUsd`, and `list<AiTokenBudgetSnapshot>`),
  - `TableAiTokenBudgetThresholdReached` once per window when consumption crosses `warning_threshold_percent`, and
  - `TableAiBudgetExceeded` whenever a pre-flight cap blocks a request.
- `SlowTableLogger` writes structured warnings when queries exceed `slow_threshold_ms` (default `500`).
- Enable `tabula.observability.pulse` (`true`) to record per-table latency histograms and slow-query samples into Laravel Pulse via `TablePerformanceRecorder`.

---

## Pluggable `DataSource` Adapters

When rows come from aggregates, HTTP APIs, static collections, or Laravel Scout instead of an Eloquent model, override `AbstractTable::dataSource(): ?DataSource`:

| Adapter (`Tabula\DataSources\...`) | Constructor & Capabilities |
| --- | --- |
| `EloquentDataSource` | Default wrapper around `AbstractTable::query()` with full capabilities (`DataSourceCapabilities::all()`) |
| `QueryBuilderDataSource` | Wraps `Illuminate\Database\Query\Builder\|Closure` (`QueryBuilderDataSource::make($builder, keyColumn: 'id')`); supports offset/simple/cursor/load_more/none pagination & chunked `virtualize()` ranges, grouping, summaries, tabs, charts, JSON paths, search (`mutations: false`, `relations: false`) |
| `CollectionDataSource` | Wraps `iterable\|Closure` (`CollectionDataSource::make($items, keyColumn: 'id')`); supports offset/simple/none pagination & chunked `virtualize()` slices, in-memory filtering, sorting, grouping, summaries, tab counts, charts, and relations (`relations: true`; `cursorPagination: false`, `mutations: false`) |
| `ScoutDataSource` | Wraps Scout `Model::class\|Closure` (`ScoutDataSource::make(Order::class)->engineFilterable([...])->engineSortable([...])->hydrateEloquentUpTo(1000)`) with strict allowlisting and bounded Eloquent rehydration |

Implement `Tabula\Contracts\DataSource` (declaring accurate `DataSourceCapabilities`) to connect external gRPC/REST/ClickHouse backends directly into Tabula.

---

## Artisan CLI Reference

All 12 registered console commands:

| Command | Signature Options & Purpose |
| --- | --- |
| `tabula:install` | `--transport=`, `--preferences=`, `--patch`, `--migrate`, `--force` — Publishes config/migrations and patches Vite, TS, CSS |
| `make:table` | `{name}`, `--model=`, `--route`, `--force` — Scaffolds an `AbstractTable` subclass with explicit `authorize()` and optional model column introspection |
| `make:table-component` | `{name}`, `--extends=CellComponent`, `--row`, `--vue`, `--interactive`, `--force` — Scaffolds a PHP `CellComponent` / `RowComponent` + optional Vue SFC |
| `make:table-view` | `{name}`, `--vue`, `--force` — Scaffolds a custom `TableViewMode` class + optional `ViewModeComponentProps` Vue SFC |
| `tabula:types` | `--output=`, `--path=*`, `--check` — Generates strict `.d.ts` interfaces (`Cells`, `Filters`, `Row`, `Payload`) per discovered table (`--check` fails CI if stale) |
| `tabula:doctor` | `--strict`, `--path=*` — Audits missing SQL indexes on sortable/searchable columns, relation eager loads, policy coverage, `allowGuestMutations()`, duplicate routes, and npm peer packages |
| `tabula:inspect` | `{table}` — Displays resolved drivers, mounted routes, columns, filters, tabs, actions, and compiled SQL |
| `tabula:schema` | `{table?}`, `--format=json-schema\|openapi`, `--all`, `--output=`, `--path=*` — Exports JSON Schema Draft 2020-12 or OpenAPI 3.1 fragments |
| `tabula:fixtures` | `{table}`, `--output=`, `--pretty` — Dumps a realistic `TableInitialPayload` JSON fixture for frontend/contract tests |
| `tabula:diff-components` | `--stat`, `--component=` — Diffs ejected files in `resources/js/vendor/tabula/components/` against package originals |
| `tabula:prune` | *(no flags)* — Prunes expired exports, import staging files, shareable snapshots, bulk batch statuses, and expired `tabula_ai_token_usage` rows (when `tabula.ai.token_budgets.store` is `'database'`) |
| `tabula:run-scheduled-exports` | `--schedule=`, `--force`, `--sync`, `--now=` — Evaluates and dispatches due `ScheduledExport` jobs |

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

`PendingTableTest` provides unprefixed query mutators (`filter()`, `filters()`, `sort()`, `search()`, `tab()`, `page()`, `cursor()`, `perPage()`, `mode()`, `groupBy()`, `presets()`, `fresh()`), prefill testing helpers (`withPrefill()`, `withRows()`, `withSelectedRows()`, `withQuickCreateValues()`, `withDraftEdits()`), and endpoint drivers (`get()`, `payload()`, `rowDetails()`, `filterOptions()`, `bulkAction()`, `rowAction()`, `headerAction()`, `interact()`, `set()`, `export()`).

### Testing AI Tables (`Tabula::fakeAi()`)

Swap in the deterministic in-memory `ArrayFakeAiDriver` in PHPUnit tests to stub AI responses and assert privacy boundaries without hitting external LLMs:

```php
use Tabula\Tabula;

$fake = Tabula::fakeAi()
    ->respondWithQuery([
        'proposed_state' => ['filters' => ['status' => 'pending']],
        'explanation' => 'Filtered to pending orders.',
    ])
    ->respondWithSummary([
        'headline' => '12 pending orders totaling $4,200.',
        'bullets' => ['Average order value is $350.'],
    ]);

$this->actingAs($user)
    ->postJson('/orders/ai/summarize', ['state' => []])
    ->assertOk();

$fake->assertNoRowDataSent()
    ->assertColumnExcludedFromSchema('internal_cost_cents');
```

Use `respondWithImportAssist(...)`, `respondWithApprovalTriage(...)` (or `fakeApprovalTriageResponse(...)`), `respondWithDiagnostics(...)`, `queueDiagnosticIntent(...)`, `failWith(...)`, `assertNoImportSampleValuesSent()`, `assertNoRowKeysOrPiiSent()`, `assertNoPiiSentInApprovalTriage(...)`, `assertFilterExcludedFromSchema()`, and `assertChartColumnExcludedFromSchema()` to test error paths, diagnostics, triage, and sanitization rules (plus `recordedApprovalTriages()`, `approvalTriageRequests()`, `lastApprovalTriageRequest()`, `recordedDiagnostics()`, `recordedDiagnosticRequests()`, and `lastDiagnosticRequest()`). `ArrayFakeAiDriver` also accepts `usage` arrays or `AiTokenUsage` instances with `input_tokens`, `output_tokens`, `thought_tokens`, `cached_tokens`, `total_tokens`, and `estimated_cost_usd` across query, summary, import assist, triage, and diagnostic stub responses. For prompt library tests without database migrations, call `Tabula::fakeAiPromptLibrary()` (or register custom stores via `Tabula::extendAiPromptLibraryStore()`). To test token budgets in memory without cache/database setup, call `Tabula::fakeAiTokenBudgetStore()` (registers an `ArrayAiTokenBudgetStore` and sets `tabula.ai.token_budgets.store` to `'array'`) and `Tabula::resolveTenantUsing(...)` / `Tabula::clearTenantResolver()`.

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

Inspect recorded calls via `transport.getCalls`, `transport.setCalls`, and `transport.actionCalls`.

---

**Back to:** [Documentation Home](../README.md) · [Root README](../../README.md)

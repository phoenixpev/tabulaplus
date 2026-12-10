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
  - `revealMaskedValue`: `MaskedTextCell::breakGlassReveal()` when no explicit `authorize()`/`authorizeMany()` callback is supplied (`PolicyResolver::authorizeBreakGlassReveal()` / `authorizeBreakGlassRevealForSchema()`). Supports 3-param Policy methods `revealMaskedValue($user, $record, $columnKey)`, 2-param methods, `Gate::define('revealMaskedValue', ...)`, and `before()` hooks, failing closed (`false`) when neither explicit callbacks nor a matching Policy/Gate rule permits access.
  - `update`: `EditAction`, `BulkEditAction`, attribute-bound cell interactions including `ToggleCell` (via `InteractsWithModelAttribute`, which sets `->policyAbility('update')`), `reorderable()`, `KanbanView` move, `CalendarView` reschedule, `GanttView` reschedule/resize/reassign, `TreeGridView` reparent (checks `'update'` on source, plus `'view'` or `'update'` on target when `requireTargetUpdatePolicy(true)` is set), and presence lock acquire/heartbeat.
  - `delete`: `DeleteAction` (extends `BulkAction` and handles both single-row and bulk deletion), `restore` (`RestoreAction`), and `forceDelete` (`ForceDeleteAction`).
  - `submitForApproval` (`SubmitForApprovalAction`) and `withdrawApproval` (`WithdrawApprovalAction`).
  - `viewChangeHistory` (`TableConfig::changeHistory()` timeline & point-in-time snapshot reads via `PolicyResolver::authorizeChangeHistoryView()`) and `revertChangeHistory` (`allowFieldRevert()` / `allowVersionRestore()` via `PolicyResolver::authorizeChangeHistoryRevert()`, always evaluated BEFORE `RowLockManager` `423` / `_version` `409` checks).
  - `export` (`ExportConfig`), `import` (`ImportConfig`), `scheduleExport` (`ScheduledReportConfig`, also requires `export`), `manageAlerts` (`AlertConfig`), `createSnapshot` (`TableConfig::shareableSnapshots()` via `PolicyResolver::authorizeShareableSnapshot()`), and `createFrozenSnapshot`, `viewFrozenSnapshot`, `signOffFrozenSnapshot`, `deleteFrozenSnapshot` (`FrozenSnapshotConfig` via explicit `authorizeCreate()` / `authorizeView()` / `authorizeSignOff()` / `authorizeDelete()` closures taking precedence over Policy abilities).
  - `viewComments`, `createComment`, `moderateComment`, and `resolveComment` (`CommentsConfig` via `PolicyResolver`): explicit `authorizeView()` / `authorizeCreate()` / `authorizeModerate()` / `authorizeResolve()` callbacks take precedence, otherwise Policy/Gate checks apply when `$config->usesPolicy()` is active (default fallbacks when no Policy method or Gate is defined: `viewComments` → `true`; `createComment` → `$user !== null`; `moderateComment` → `false`; `resolveComment` → moderator, comment author, or creator). In addition, `CommentColumnGuard` enforces 4-layer cell-comment protection by automatically blocking hidden columns (`!$column->isVisible($request)`), `$column->isSensitive()` / `MaskedTextCell` columns, `FormulaColumn`s referencing any blocked/sensitive column, and `excludeColumns()` / `onlyColumns()` restrictions on reads, writes, and schema serialization.
  - `aiQuery`, `aiSummarize`, `aiImportAssist`, `aiPinRows`, `aiCompareRows`, `aiActions`, `aiBulkActions`, `aiBatchEdits`, `aiConditionalFormatting`, `aiFormulaColumns`, `aiSavedViews`, `aiQuickCreate`, `aiExportPrefill`, `aiSchedulePrefill`, `aiAlertPrefill`, `aiOutlierInvestigation`, `aiWhatIfSimulation`, `aiRowDrillDown`, `aiApprovalTriage`, `aiDiagnostics`, and `aiChartComposer` (`AiConfig`): `PolicyResolver::authorizeAi()` checks underlying feature prerequisites (`pin_rows` fails closed when `$config->allowsRowPinning()` is `false`; `import_assist` requires `authorizeImport()`; `compare_rows` requires row comparison to be enabled and authorized via `CompareRowsAction` or `TableConfig::allowRowComparison()`; `batch_edits` requires `$config->allowsBatchCellEditing()`; `conditional_formatting` requires FEAT-06 `allowsConditionalFormatting()` and `canManageConditionalFormatting()`; `formula_columns` requires formula management authorization via `FormulaBridgeConfig::$authorizedToManage`; `saved_views` requires `$config->allowsSavedViews()`, a non-`'null'` preference driver, and an authenticated user for `'database'` driver; `quick_create` requires `QuickCreateConfig` with fields and `authorizeQuickCreate()`; `export_prefill` requires `authorizeExport()`; `schedule_prefill` requires authenticated user + server-backed store + `authorizeExport()` / `scheduleExport`; `alert_prefill` requires authenticated user + server-backed store + `manageAlerts`; `approval_triage` requires an authenticated non-embed user and active `AiApprovalBridge` chain; `chart_composer` requires `query`, and copyable brief / `audit_ai_brief_copy` inherit `summarize` authorization), then per-capability callbacks (`authorizeQuery()`, `authorizeSummarize()`, `authorizeImportAssist()`, `authorizePinRows()`, `authorizeCompareRows()`, `authorizeActions()`, `authorizeBulkActions()`, `authorizeBatchEdits()`, `authorizeConditionalFormatting()`, `authorizeFormulaColumns()`, `authorizeSavedViews()`, `authorizeQuickCreate()`, `authorizeExportPrefill()`, `authorizeSchedulePrefill()`, `authorizeAlertPrefill()`, `authorizeOutlierInvestigation()`, `authorizeWhatIfSimulation()`, `authorizeRowDrillDown()`, `authorizeApprovalTriage()`, `authorizeDiagnostics()`, `authorizeChartComposer()`), then explicit `AiConfig::authorize()`, then `$config->usePolicy()` abilities. Action diagnostics also expose `PolicyResolver::inspectActionAuthorization()` to inspect `Response::deny()` denial reasons (gated behind `AiConfig::diagnosticsRevealPolicyMessages()`).
  - `aiPromptLibraryView`, `aiPromptLibraryManage`, and `aiPromptLibraryShare` (`AiConfig` prompt library): `PolicyResolver::authorizeAiPromptLibrary()` checks capability prerequisites (`query` or `summarize`), ownership/team `manageSharedPrompts()` rules, explicit callbacks (`authorizePromptLibrary()`, `authorizeManagePrompts()`, `authorizeSharePrompts()`), explicit `AiConfig::authorize()`, then `$config->usePolicy()` abilities.
- **`ToggleAction` vs `ToggleCell`:** `Tabula\Actions\ToggleAction` has no default policy ability (`getPolicyAbility()` returns `null`), so `PolicyResolver` allows it by default unless you configure an explicit `->authorize(...)` callback or `->policyAbility('update')`. By contrast, `Tabula\Components\Cells\ToggleCell` (via `InteractsWithModelAttribute`) automatically checks `'update'`.
- `PolicyResolver` caches policy checks inside a per-request `WeakMap<Request, array<string, bool>>` so Octane workers never leak decisions across requests. Use `AbstractTable::authorizeMany(Collection $pageModels, Request $request)` or action `->authorizeMany()` to warm N+1 policy checks per page.
- **Background automation re-authorization & auto-pause:** Scheduled reports and alerts rehydrate the owner model via `OwnerAuthorizationGuard` (checking `tabula.automations.owner_active_resolver` and soft-deletes), re-verify table, export/alert, and Saved View permissions at run time, and fail-closed to `status = 'paused_unauthorized'` (`ScheduledExportAutoPaused` / `TableAlertAutoPaused`) if access is revoked. Guests and `publicEmbed()` payloads always receive `scheduled_reports = false` and `table_alerts = false`.

> [!WARNING]
> **Fail-open fallback for `export`, `import`, `createSnapshot`, `scheduleExport`, `manageAlerts`, `viewChangeHistory`, `revertChangeHistory`, frozen snapshot, and AI abilities:** In `PolicyResolver::evaluatePolicyObject()`, if a resolved Policy class omits an `export()`, `import()`, `createSnapshot()`, `scheduleExport()`, `manageAlerts()`, `viewChangeHistory()`, `revertChangeHistory()`, `createFrozenSnapshot()`, `viewFrozenSnapshot()`, `signOffFrozenSnapshot()`, `deleteFrozenSnapshot()`, `aiQuery()`, `aiSummarize()`, `aiImportAssist()`, `aiPinRows()`, `aiCompareRows()`, `aiActions()`, `aiBulkActions()`, `aiBatchEdits()`, `aiConditionalFormatting()`, `aiFormulaColumns()`, `aiSavedViews()`, `aiQuickCreate()`, `aiExportPrefill()`, `aiSchedulePrefill()`, `aiAlertPrefill()`, `aiOutlierInvestigation()`, `aiWhatIfSimulation()`, `aiRowDrillDown()`, `aiApprovalTriage()`, `aiDiagnostics()`, `aiChartComposer()`, `aiPromptLibraryView()`, `aiPromptLibraryManage()`, or `aiPromptLibraryShare()` method (and `before()` returns non-boolean) and no matching Laravel `Gate` (`Gate::has(...)`) is defined, `PolicyResolver` defaults to `true` (**fail-open**). By contrast, omitted policy methods for `viewAny`, `view`, `create`, `update`, `delete`, `restore`, `forceDelete`, and `revealMaskedValue` **fail closed (`false`)** when no matching `Gate` exists. Always define explicit methods on your Policy class (or matching `Gate` abilities, or explicit `->authorize*()` / `->viewAuthorize(...)` / `->revertAuthorize(...)` callbacks on `ExportConfig`, `ImportConfig`, `ScheduledReportConfig`, `AlertConfig`, `shareableSnapshots()`, `ChangeHistoryConfig`, `FrozenSnapshotConfig`, `AiConfig`, and `BreakGlassRevealConfig`). Note that actual cell edit staging and commits for `aiBatchEdits` still enforce per-row/per-cell `'update'` (or explicit interaction `authorize()`) checks via `AiBatchEditStager`, and `aiActions` / `aiBulkActions` still enforce per-action/per-row authorization inside `AiActionResolver` and `ActionExecutor`.

### Break-Glass PII Unmasking, Audit Trail & Rate Limiting

When `MaskedTextCell::breakGlassReveal()` is configured (`03` guide: [`MaskedTextCell::breakGlassReveal`](03-columns-and-cell-components.md#break-glass-pii-unmasking-maskedtextcellbreakglassreveal)), Tabula enforces strict anti-oracle, no-store, and fail-closed auditing guarantees:

- **Zero plaintext leak & embed stripping:** Normal table payloads (`GET` / `toInertiaProp()` / `POST /get`) keep `cells[col]` masked and never emit plaintext. `TablePayloadSerializer::stripPayloadForEmbed()` always forces `capabilities.break_glass_reveal = false`, `endpoints.reveal = null`, `endpoints.reveal_copy = null`, and strips `break_glass` from every column schema even when `embedStripSensitiveColumns` is `false`.
- **Anti-oracle request pipeline (`POST {uri}/reveal` & `POST {uri}/reveal/copy`):**
  1. Table authorization (`PolicyResolver::authorizeTable()`) and `X-Tabula-Contract: 1` check (`409 contract_mismatch`).
  2. `tb1_` row-key HMAC verification (`403 unauthorized`) & visible break-glass column resolution (`404 not_found` when hidden, missing, or non-break-glass).
  3. Scoped record lookup strictly inside `$table->query()` / `DataSource::findRow()` (`404 not_found` when out-of-scope or missing).
  4. Row/column break-glass authorization (`403 unauthorized` — or `404` when `maskDeniedAsNotFound()` is enabled) evaluated **before** reason validation, step-up checks, quota consumption, or audit writes.
  5. Optional step-up authentication (`StepUpAuthEvaluator` using `tabula.security.break_glass.step_up` or per-column `requireRecentAuth()`): returns HTTP `403` (`code: 'step_up_auth_required'`, `reauth_url`) when confirmation is absent or stale.
  6. Justification validation (`reason_code` / `reason_note`) + optional `Precognition: true` (`204 Precognition-Success: true` with zero quota/audit/plaintext extraction).
  7. Atomic quota enforcement (`PiiRevealRateLimiter`: `'cache'` default with `Cache::lock` and HMAC-hashed keys, `'array'`, `'null'`, or custom drivers via `Tabula::extendPiiRevealRateLimiter()`): returns `429 pii_reveal_rate_limited` + `Retry-After` or fails closed with `503 pii_reveal_quota_unavailable` (`fail_closed: true`).
  8. **Fail-closed audit persistence BEFORE plaintext extraction (`PiiRevealAuditStore`):** Built-in drivers are `'log'` (default), `'database'`, `'array'`, and `'null'` (`'event_only'` alias), plus custom stores via `Tabula::extendPiiRevealAuditStore()`. Persist `row_key_hash` (domain-separated HMAC-SHA256) and `user_agent_hash` (SHA-256) with **zero plaintext PII**. Database/audit failures return `503 audit_store_unavailable` before reading or returning the unmasked column value.
- **No-store HTTP response headers:** Every response from `TableRevealController` and `TableSubTableController` reveal endpoints (`200`, `204`, `403`, `404`, `409`, `422`, `429`, `503`) emits `Cache-Control: no-store, no-cache, must-revalidate, private, max-age=0`, `Pragma: no-cache`, `Expires: 0`, `Vary: Cookie, Authorization, X-Requested-With`, `X-Content-Type-Options: nosniff`, and `X-Robots-Tag: noindex, nofollow, noarchive`.
- **Optional `database` audit migration:** Publish the opt-in ledger table (`tabula.security.break_glass.audit_table`, default `'tabula_pii_reveal_audits'`) via `php artisan vendor:publish --tag=tabula-break-glass-migrations && php artisan migrate`. Configure retention and defaults under `config('tabula.security.break_glass.*')` and `tabula.routing.reveal_throttle` / `tabula.routing.reveal_copy_throttle`.

---

### `tb1_` HMAC-SIV Encrypted Row Keys & Idempotency

- **Row Key Encoding (`RowKeyEncoder`):** By default (`config('tabula.security.row_key_encoder') === 'encrypted'`), `DeterministicEncryptedRowKeyEncoder` encodes every primary key into a `tb1_` AES-256-CTR + HMAC-SHA256-SIV token bound via associated data (AAD) to the table name (`bind_row_keys_to_table`), route scope (`bind_row_keys_to_route_scope`), and optional actor (`bind_row_keys_to_user`). Built-in drivers are `'encrypted'` and `'plain'`, plus custom drivers registered via `Tabula::extendRowKeyEncoder(...)`.
- **Scoped Model Reload:** Decoding a `tb1_` key reloads the model strictly through `$table->query()` so out-of-tenant IDs return `404` even if a valid key from another team or table is replayed.
- **Idempotency Store:** Sending an `Idempotency-Key` header on POST requests engages an atomic `Cache::lock()` inside `IdempotencyStore`, preventing double execution (`409 idempotency_in_flight`), blocking payload tampering under the same key (`422 idempotency_key_reused`), and replaying cached 2xx responses with `Idempotent-Replayed: true`.

### Strict Validation, Formula Neutralization & Read/Write Routing

- **API Validation vs Web Query Recovery:** `strictApiValidation(true)` rejects unknown filter keys on API endpoints (`422`), whereas `invalid_web_query_behavior: 'fallback'` recovers broken web query links gracefully.
- **Spreadsheet Formula Neutralization:** Exports prefix cells starting with `=`, `+`, `-`, `@`, `\t`, or `\r` with a single quote unless disabled via `sanitizeFormulas(false)`.
- **Read Replica Bypass:** Configure `$config->connection('pgsql_read', forceWriteAfterMutation: true)`. After any write, Tabula sets a short-lived session marker and accepts `X-Tabula-Fresh: 1` so subsequent reads hit the primary write connection without stale replication lag.

### AI Assistant Privacy & Proposal Validation

- **Sensitivity-Stripped Schema (`AiSchemaSanitizer`, `AiFormattingSchemaBuilder`, `AiPrefillSchemaBuilder`, `AiOutlierProfiler` & `AiDiagnosticValueRedactor`):** Strips `MaskedTextCell` columns (unless `allowsExportUnmasked()` or permitted non-`omit` under an active `FEAT-01` redaction plan for export pre-fill), `AiConfig::excludeColumns()` / `excludeFilters()` / `excludeQuickCreateFields()` / `excludeChartColumns()`, `FEAT-01` `RedactionStrategy::Omit` columns, unauthorized columns/filters/tabs/groups/viewModes, and sensitive targets before calling any `TableAiDriver`. Chart composition (`AiChartCapabilityGate`) further omits non-SQL-backed columns on SQL sources (`CountColumn`/`SumColumn`/`ExistsColumn`, unjoined dot relations, closure-only cells) and omits `MoneyColumn`s whose `currencyColumn` is sensitive. When `AiConfig::columnVisibility()` and `TableConfig::allowsColumnVisibility()` are both enabled, `toggleableColumns` and actor-visible `columnSets` (with columns filtered to exposed non-sensitive keys) are included in `AiTableSchema` and hashed into `schema_hash` for actor-isolated caching; when disabled, zero `ColumnSet` metadata is emitted. When `AiConfig::columnLayout(true)` is enabled, `AiSchemaSanitizer` also omits `meta['locked'] === true` columns from `orderableColumns` and `pinnable(false)` columns from `pinnableColumns`. When `viewNavigation(true)` is enabled, unauthorized `TableViewMode::isAuthorized($request)` modes are omitted completely, sensitive/hidden/`MaskedTextCell` columns and lanes are scrubbed from view metadata and dynamic `view_options` allowlists, `$schemaHash` hashes enriched view descriptors and `view_option_schemas`, and `TableAiService` keys query caches by `current_date` in the table timezone to prevent midnight rollover leaks. Pre-fill schemas expose only declarative metadata (formats, layouts, child-sheet labels, cadence presets filtered by `minIntervalMinutes`, metrics with `divisor` hints, and non-secret channel target labels)—never export passwords, watermarks, DLP reason presets, webhook URLs, or user directories. Summarization sends aggregate metrics only (`AiAggregateSnapshot`) unless `allowRowSample()` is enabled (and omits `enumSynonyms` from summary schemas); import assist sends headers and column metadata unless `allowImportSampleValues()` is enabled; approval triage strictly enforces PII-free aggregates even when `allowRowSample(true)` is set, redacts search terms to `has_active_search: bool`, skips masked/excluded amount columns, enforces `MakerCheckerGuard`/quorum/delegation/stage checks server-side, and signs bulk review handoffs with AAD-bound `tb_ai_trg_...` `HmacSivCipher` tokens (`AiTriageHandoffTokenCodec`); diagnostics (`POST {uri}/ai/diagnose`) never send raw DB rows to `DiagnosticsAiDriver`, maintain constant-shape anti-oracle `not_found_in_scope` parity across non-existent, cross-tenant, `beforeQuery()`-excluded, and unauthorized soft-deleted records, and redact every emitted `MaskedTextCell` / hidden / excluded value through `AiDiagnosticValueRedactor`; batch edit staging (`buildEditableColumns()`) exposes only `AiEditableColumnDescriptor` schema metadata (respecting `excludeColumns()` and `excludeEditableColumns()`) with zero raw row values or `tb1_` keys in `AiBatchEditRequest`; conditional formatting and formula authoring send **zero row data** regardless of `allowRowSample()`; AI saved views build an actor-scoped `AiSavedViewContext` (`buildSavedViewContext()`) and sanitized column UI state (`sanitizeUiStateForAi()`) that never expose owner IDs, sharing target lists, or non-active view states; quick-create pre-fill sends sanitized `QuickCreateField` descriptors only (never `unique:`/`exists:` rules or Closure source) with `quickCreateCacheTtlSeconds = 0` by default; and outlier investigation (`AiDistributionProfile`) strictly sends bounded distribution aggregates only (zero raw rows and zero free-text cell values, with string `min`/`max` forced to `null` and non-allowlisted enum values bucketed under `__other__`), executing inside `TableGuardrails::runWithTimeout()` on the read connection.
- **Strict Proposal, Layout, Pinning, Compare, Batch-Edit, Formatting, Formula, Saved-View, Quick-Create, Pre-Fill, Outlier, What-If & Chart Validation (`AiQueryProposalValidator`, `AiRowPinProposalValidator`, `AiCompareRowsProposalValidator`, `AiBatchEditStager`, `AiFormattingProposalValidator`, `AiFormulaProposalValidator`, `AiSavedViewProposalValidator`, `AiQuickCreateProposalValidator`, `AiPrefillProposalValidator`, `AiOutlierInvestigationValidator`, `AiWhatIfSimulationValidator`, `AiRowDrillDownProposalValidator`, `AiChartProposalValidator` & `AiChartComposerService`):** Rejects prototype-pollution keys (`__proto__`, `constructor`, `prototype`), restricts top-level keys to allowed `TableQueryState` patch fields (`search`, `filters`, `sort`, `tab`, `filter_presets`, `group_by`, `mode`, `date_start`, `date_end`, `date_period`, `per_page`, plus opt-in `date_window_expression` and `view_options` when `viewNavigation(true)` is active), gated `ui_patch` fields (`show_columns`, `hide_columns`, `visible_columns`, `column_set`, `column_order`, `move_columns_first`, `move_columns_last`, `pin_left`, `pin_right`, `unpin_columns`, `density`, `wrap`, `column_wrap`, `reset_layout`), optional rule-based `row_pinning` (`unpin`, `unpin_all`, `position`, `limit`, plus filter/search/sort/tab/preset/date criteria clamped at `AiConfig::HARD_MAX_PIN_ROWS = 25`), `compare_rows` rules (`filter_state`, `search`, `search_terms`, `sort`, `tab`, `filter_presets`, `date_*`, `limit` clamped to `[minRows, maxRows]` up to `AiConfig::HARD_MAX_COMPARE_ROWS = 6`, `highlight_differences_only`, `focus_columns`), `row_drill_down` lookup rule fields, optional schema-validated `chart_proposal`, declared visible `QuickCreateField`s, or closed-world simulation operations/columns (`422 ai_simulation_*`). Reconstructs structured filter values strictly from the active schema (stripping arbitrary nested keys such as raw `rows`), enforces canonical schema keys, sort directions (`asc`/`desc`), and enum/select option values with zero fuzzy guessing (translating `applied_chips` labels via Octane-safe explicit-locale `$translator->get(..., $schema->locale)` without mutating global `App::setLocale()`), resolves `date_window_expression` via `DateWindowResolver::resolveNaturalExpression()` (capped at `DateWindowResolver::MAX_NATURAL_WINDOW_DAYS = 366` and rejected on non-date-paginated modes), validates query state and `view_options` through `TableRequestValidator` and `ui_patch` layout mutations through `ColumnPreferences::reconcile()` (enforcing `Column::toggleable(false)`, resolving `show_columns` over `hide_columns` conflicts, rejecting zero-visible-column mutations with `tabula::tabula.ai.min_visible_column_ambiguity`, preserving `meta['locked']` positions and `pinnable(false)` guards), validates optional workflow `prefill` drafts (`export`, `schedule`, `alert`) against server allowlists (stripping raw cron strings and DLP `reason`/`reason_code`/`reason_note`, clamping `day_of_month` to `1..28` and cooldowns to `[min_cooldown_minutes, 10080]`, forcing `recipients` to `['self']` unless team recipients + domain/target allowlists permit them, blocking raw `http(s)://` webhook URLs and disallowed `delta_*` operators), computes live chart data authoritatively on the server inside scoped queries and `TableGuardrails::runWithTimeout()` (auto-splitting or blocking mixed-currency `MoneyColumn` totals without ever caching `chart_preview` in the LLM prompt cache), drops forbidden/unit-confused/zero-match outlier cards, executes zero LLM-generated SQL and zero autonomous database writes, records hallucinated/dropped diagnostics (`dropped_fields` / `dropped_rules`), returns HTTP `422` (`ai_proposal_empty`, `ai_compare_insufficient_rows`, `ai_no_editable_columns`, `ai_batch_edit_target_required`) when no valid proposal survives or standalone comparison matches fall below `min_rows`, and scrubs bearer/API keys, stack traces, and filesystem paths in `AiProposalException::driverError()` (`502 ai_driver_error`). Client `pinned_rows` tokens stay on PHP for live `RowKeyEncoderManager` verification during unpinning and `current_pin` resolution (never forwarded to `TableAiDriver`), while `AiRowPinResolver` and `AiCompareRowsResolver` always resolve live rows strictly through `$table->query()` without caching live rows alongside `AiRowPinRule` / `AiCompareRowsRule`. For AI batch edits, `AiBatchEditStager` checks per-row/per-cell authorization, skips soft-locked rows (`lockOnEdit`), validates every candidate cell against Laravel rules, and performs zero immediate database writes. For conditional formatting, candidate rules pass `AiFormattingRuleSanitizer::validateOrFail()`. Formula proposals pass zero-`eval` AST parsing, depth/node/length caps, a closed 10-function catalog, uniform non-oracle `422 ai_formula_invalid` rejection on masked/hidden/unknown column references (never leaking `dropped_fields` or `detail`), and proposal-cache exclusion of `preview_rows`. For saved views (`SupportsAiSavedViews`), `AiSavedViewProposalValidator` validates UI patches through `SavedViewData::migrateAndSanitize()`, enforces `max_views_per_user_per_table` (`422 ai_view_quota_exceeded`), enforces `can_share` / `can_lock`, and converts blocked updates (`preset`, `locked`, `not_owner`) into duplicate-to-personal `create` proposals without persisting directly to `PreferenceStore`.
- **Confirmed AI Action Safeguards (`AiActionProposalValidator`, `AiActionResolver`, `AiActionTokenCodec`):** Enforces strict double opt-in (`AiConfig::actions()`/`bulkActions()` plus `Action::aiCallable()` on `ActionType::Function` only; non-Eloquent `DataSource` tables fail closed with `422`), sends zero row values/PKs/masked columns to `TableAiActionDriver`, never executes actions on `propose` or `items`, fails closed (`422 ai_proposal_empty`) when dropping invalid/excluded filters leaves `target_mode === 'query'` unconstrained, strips `MaskedTextCell`/excluded columns from modal search (`0` oracle rows), counts unauthorized/locked/ineligible rows in opaque buckets without leaking records, binds `tb_ai_act_` tokens via HMAC-SIV AAD to `(actor, tenant, table, route_scope, scope, action)`, and verifies TOCTOU drift, base-exclusion integrity, active row locks (`409 row_locked`), and danger phrases on `POST {uri}/action`.
- **Stateless Multi-Turn History Sanitization (`AiHistorySanitizer`):** When `AiConfig::multiTurn()` is disabled (default), `TableAiController` ignores client-supplied `history` with zero overhead. When enabled, `TableAiController` fails fast with HTTP `422` (`validation_failed`) before schema generation, cache lookup, quota checks, or AI driver invocation if `history` exceeds `maxTurns` (`1..10`), `16,384` raw bytes, `applied_patch` nesting depth `6`, or prompt (`<= maxPromptLength`) / explanation (`<= 500`) bounds; `AiHistorySanitizer` strips ASCII control bytes and Unicode BiDi Trojan Source overrides/isolates via `Bcp47Locale::stripUnsafeBidiAndControl()`, collapses line breaks, trims normalized history to `<= 12,000` bytes (oldest-first), re-validates every `applied_patch` via `AiQueryProposalValidator::sanitizePatchForContext()`, drops empty-patch turns, and hashes canonical sorted turns (`history_hash`) for Octane-safe cache isolation.
- **BCP-47 Locale Validation, BiDi Override Stripping & Locale-Partitioned Caching:** `Tabula\Support\Bcp47Locale` enforces RFC 5646 tag syntax (`BCP47_PATTERN`, max length 35), RFC 4647 allowlist matching (where primary tags like `'ar'` match regional tags like `'ar-SA'`), script-first RTL detection (e.g., `ar-Latn` -> `'ltr'`, `ku-Arab` -> `'rtl'`), and `stripUnsafeBidiAndControl()` to remove ASCII control bytes and Unicode BiDi Trojan Source overrides/isolates (`U+202A`–`U+202E`, `U+2066`–`U+2069`) from prompts, multi-turn history entries, AI replies, and `enumSynonyms`. `TableAiService` hashes `history_hash` (when multi-turn history is present) plus `multi_language`, `response_locale_mode`, `effective_response_locale`, and `allowed_response_locales` into `tabula:ai:v1:*` query and summary cache keys so cached proposals/summaries never leak across turns or locales.
- **Live Split-Cached Row Drill-Down (`AiRowDrillDownResolver`):** Rule translations cache only `AiRowDrillDownRule` inside `AiQueryProposal::toCacheArray()`, while resolved records are **never cached** and are always resolved live through `TableQueryEngine::execute()` (`PaginationMode::Simple`, bounded `candidateLimit`, zero `COUNT(*)`), filtering candidates through row `view`, `ExpandableRow`, and sub-table `PolicyResolver::authorizeTable()` checks with zero existence oracle on unauthorized rows, HMAC-SIV `tb1_` key encoding, and `MaskedTextCell` / `excludeColumns()` / sensitive / hidden column redaction on preview cards.
- **Browser-Only Voice Dictation (`AiConfig::voiceInput()`):** Voice-to-table input executes exclusively in the browser via the Web Speech API (`SpeechRecognition` / `webkitSpeechRecognition`) in secure contexts (`window.isSecureContext !== false`). Zero audio is transmitted to Laravel, zero backend audio endpoints exist, microphone sessions abort unconditionally on bar close, `Escape`, manual prompt edits, tab hide (`visibilitychange`), `pagehide`, and unmount, and `voiceAutoSubmitToPreview()` only ever invokes `POST {uri}/ai/query` for proposal preview—never `applyAiProposal()`.
- **Copyable Brief Output Escaping & Snapshot URL Validation:** `AiConfig::briefTitle()` and `aiBriefFormatter.ts` strip ASCII control and BiDi override characters (`U+202A–U+202E`, `U+2066–U+2069`), escape Slack `mrkdwn` (`&`, `<`, `>`, span delimiters), GFM Markdown, and Email HTML entities (`escapeHtml()`), and validate snapshot links with `sanitizeBriefSnapshotUrl()` (same-origin HTTPS/HTTP, no credentials or unsafe characters, valid `[snapshot]` ULID).
- **Prompt Library Interpolation & Filter Privacy (`AiPromptInterpolator` / `AiPromptLibraryService`):** Enforces strict 1:1 `{param_key}` parity, single-pass non-recursive substitution, control-byte stripping, prototype-pollution key rejection (`__proto__`, `constructor`, `prototype`), `maxPromptLength` caps, per-request `SelectFilter` option hydration (never leaking hidden, excluded, sensitive, or async filters), strict `(tenant_scope, table_name, owner_type, owner_id)` + role/team/user isolation, and `DatabaseAiPromptLibraryStore` `WeakMap<Request, ...>` memoization (`flushRequestCache()`).
- **Signed Public Embeds & Tenant Budget Isolation:** `TablePayloadSerializer::stripPayloadForEmbed()` clears `schema.ai`, `schema.formulas` (when present), `schema.quick_create`, `schema.change_history`, `schema.frozen_snapshots`, `capabilities.change_history`, `capabilities.frozen_snapshots`, `capabilities.ai_*` (`ai_query`, `ai_summarize`, `ai_import_assist`, `ai_column_visibility`, `ai_column_layout`, `ai_pin_rows`, `ai_compare_rows`, `ai_actions`, `ai_bulk_actions`, `ai_batch_edits`, `ai_conditional_formatting`, `ai_formula_columns`, `ai_saved_views`, `ai_quick_create`, `ai_export_prefill`, `ai_schedule_prefill`, `ai_alert_prefill`, `ai_view_navigation`, `ai_multi_turn`, `ai_multi_language`, `ai_outlier_investigation`, `ai_what_if_simulation`, `ai_row_drill_down`, `ai_approval_triage`, `ai_diagnostics`, `ai_chart_composer`, `ai_copyable_brief`, `ai_voice_input`, and `ai_prompt_library`), `capabilities.formula_columns_manage`, `endpoints.row_history*`, `endpoints.frozen_snapshots`, `endpoints.ai_*`, and any `type === 'change_history'` `RowDetail` section on read-only embeds, and `TableAiController` / `TableAiService` block embed AI calls (`404`). When AI token budgets are enabled with a tenant cap and tenant resolution returns `null`, `AiTokenBudgetEnforcer` defaults to `missing_tenant_behavior: 'reject'` (throwing `AuthorizationException`) and hashes storage subject keys (`user:` SHA-256 of `{tenant, actor}`, `tenant:` SHA-256 of `tenantId`).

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

When `config('tabula.observability.events')` is `true`, Tabula dispatches typed events across reads, mutations, reveals, change history, exports, snapshots, export governance, automations, contextual comments, and AI executions (`TableQueryExecuted`, `TableComponentInteracted`, `TableSensitiveValueRevealed` *(keeping its first 5 parameters verbatim and adding optional trailing `$breakGlass`, `$auditId`, `$reasonCode`, `$reasonNote`, `$ttlSeconds`, `$tenantId` without plaintext)*, `TableSensitiveValueCopied`, `TableChangeHistoryRecorded`, `TableChangeHistoryReverted`, `TableChangeHistoryRevertQueuedForApproval`, `TableActionExecuted`, `TableExportRequested`, `TableExportCompleted`, `TableExportFailed`, `TableExportDownloaded`, `TableExportQuotaExceeded`, `TableExportApprovalRequested`, `TableExportApproved`, `TableExportRejected`, `TableSnapshotCreated`, `TableCommentCreated`, `TableCommentMentioned`, `TableCommentResolved`, `TableCommentDeleted`, `TableAiQueryExecuted` — logging `promptHash`, `historyTurnCount`, `prefillKind`, optional `promptTemplateId`, `AiTokenUsage` including `thoughtTokens`/`cachedTokens`, and `'ok' | 'empty' | 'rejected' | 'error' | 'rate_limited' | 'budget_exceeded'` status without storing raw prompt text — opt-in `TableAiBriefCopied` when `AiConfig::copyableBrief(..., auditCopies: true)` is enabled, and `TableAiPromptLibraryChanged` for saved template CRUD). When export governance is enabled, export events carry an immutable [`ExportAuditContext`](06-views-drivers-exports-and-imports.md#export-governance--data-loss-prevention-dlp). Scheduled reports and alerts also dispatch `ScheduledExportCreated`, `ScheduledExportUpdated`, `ScheduledExportDeleted`, `ScheduledExportDelivered`, `ScheduledExportAutoPaused`, `TableAlertCreated`, `TableAlertUpdated`, `TableAlertDeleted`, `TableAlertEvaluated`, `TableAlertTriggered`, `TableAlertResolved`, `TableAlertAutoPaused`, and `TableAlertFailed`.
- Period-close frozen snapshots dispatch `FrozenSnapshotCaptureStarted`, `FrozenSnapshotCaptured`, `FrozenSnapshotCaptureFailed`, `FrozenSnapshotSignedOff`, `FrozenSnapshotViewed`, `FrozenSnapshotExported`, `FrozenSnapshotDeleted`, and `FrozenSnapshotTamperDetected` (whenever verification detects altered blobs, metadata envelopes, or sign-off attestation chains).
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
| `EloquentDataSource` | Default wrapper around `AbstractTable::query()` with full capabilities (`DataSourceCapabilities::all()`) and `SupportsOutlierProfiling` |
| `QueryBuilderDataSource` | Wraps `Illuminate\Database\Query\Builder\|Closure` (`QueryBuilderDataSource::make($builder, keyColumn: 'id')`); supports offset/simple/cursor/load_more/none pagination & chunked `virtualize()` ranges, grouping, summaries, tabs, charts, JSON paths, search, and `SupportsOutlierProfiling` (`mutations: false`, `relations: false`) |
| `CollectionDataSource` | Wraps `iterable\|Closure` (`CollectionDataSource::make($items, keyColumn: 'id')`); supports offset/simple/none pagination & chunked `virtualize()` slices, lazy & eager `TreeGridView` hierarchies, in-memory filtering, sorting, grouping, summaries, tab counts, charts, relations, and `SupportsOutlierProfiling` (`relations: true`; `cursorPagination: false`, `mutations: false`) |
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
| `tabula:doctor` | `--strict`, `--path=*` — Audits missing SQL indexes on sortable/searchable columns, relation eager loads, policy coverage, `allowGuestMutations()`, break-glass columns without auth or missing `tabula_pii_reveal_audits` database table, `CommentsConfig::mentions()` resolver contracts, missing comment database tables (`tabula_comments`, `tabula_comment_mentions`, `tabula_comment_reads`), duplicate routes, and npm peer packages |
| `tabula:inspect` | `{table}` — Displays resolved drivers, mounted routes, columns, filters, tabs, actions, and compiled SQL |
| `tabula:schema` | `{table?}`, `--format=json-schema\|openapi`, `--all`, `--output=`, `--path=*` — Exports JSON Schema Draft 2020-12 or OpenAPI 3.1 fragments |
| `tabula:fixtures` | `{table}`, `--output=`, `--pretty` — Dumps a realistic `TableInitialPayload` JSON fixture for frontend/contract tests |
| `tabula:diff-components` | `--stat`, `--component=` — Diffs ejected files in `resources/js/vendor/tabula/components/` against package originals |
| `tabula:prune` | *(no flags)* — Prunes expired exports, import staging files, shareable snapshots, unlocked expired or aged failed frozen snapshots (never locked/permanently locked records), bulk batch statuses, aged alert run logs, export governance approvals/quota events/retention-aged audit records, retention-aged break-glass audit records (`tabula.security.break_glass.retention_days`), aged terminal approval requests (`tabula.approvals.retention_days`), soft-deleted comments older than `tabula.comments.prune_deleted_after_days`, expired `tabula_ai_token_usage` rows (when `tabula.ai.token_budgets.store` is `'database'`), and aged `tabula_change_history` entries (`tabula.change_history.retention_days` when present) |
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

`PendingTableTest` provides unprefixed query mutators (`filter()`, `filters()`, `sort()`, `search()`, `tab()`, `page()`, `cursor()`, `perPage()`, `mode()`, `groupBy()`, `presets()`, `fresh()`), prefill testing helpers (`withPrefill()`, `withRows()`, `withSelectedRows()`, `withQuickCreateValues()`, `withDraftEdits()`), export governance helpers (`withExportReason()`, `approveExport()`, `rejectExport()`), and endpoint drivers (`get()`, `payload()`, `rowDetails()`, `filterOptions()`, `previewBulkAction()`, `bulkAction()`, `rowAction()`, `headerAction()`, `proposeAiAction()`, `aiActionItems()`, `interact()`, `set()`, `export()`). Pass `impactToken` to `bulkAction(..., impactToken: $token)` to exercise `tb_dr_` token continuity in feature tests.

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
    ->assertColumnExcludedFromSchema('internal_cost_cents')
    ->assertResponseLocaleRequested(null);
```

Use `respondWithQuery(['ui_patch' => ..., 'row_pinning' => ..., 'compare_rows' => ..., 'prefill' => ..., 'row_drill_down' => ..., 'chart_proposal' => ..., 'response_locale' => ...])`, `respondWithImportAssist(...)`, `fakeActionResponse(...)`, `actionRequests()`, `respondWithBatchEdits(...)`, `respondWithFormatting(...)`, `respondWithFormula(...)`, `respondWithSavedView(...)`, `respondWithQuickCreate(...)`, `respondWithOutlierInvestigation(...)`, `respondWithWhatIfSimulation(...)`, `respondWithApprovalTriage(...)` (or `fakeApprovalTriageResponse(...)`), `respondWithDiagnostics(...)`, `queueDiagnosticIntent(...)`, `failWith(...)`, `assertNoRowDataOrKeysSent()` / `assertNoRowKeysOrPiiSent()` / `assertNoRowDataSent()` / `assertNoPiiSentInApprovalTriage(...)` (verifying zero DB rows, `cells`, `pinned_rows`, or `tb1_` keys were sent), `assertNoImportSampleValuesSent()`, `assertColumnNotExposedInSchema()`, `assertFilterExcludedFromSchema()`, `assertChartColumnExcludedFromSchema()`, `assertBatchEditRequested()`, `assertBatchEditSchemaExcludesColumn()`, `assertFormattingColumnExcluded()`, `assertFormulaRequested()`, `assertFormulaSchemaNeverContainsColumn()`, `assertFormulaRequestContainsNoRowData()`, `assertSavedViewProposed()`, `assertNoSensitiveColumnInSavedViewContext()`, `assertOutlierProfileHasNoRawText()`, `assertNoRowDataInWhatIfRequests()`, `assertColumnExcludedFromWhatIfCatalog()`, `assertQuickCreateFieldExcluded()`, `assertQuickCreateSchemaDoesNotContain()`, `assertPrefillCapabilityExcluded()`, `assertNoDlpReasonInPrefillSchema()`, `assertLastQuerySchemaHasViewMode($key, $expectedType)`, `assertLastQuerySchemaExcludesViewMode($key)`, `assertHistoryTurnCount()`, `assertNoHistorySent()`, `assertResponseLocaleRequested(?string $expectedLocale)`, and `assertEnumSynonymsNotExposedForFilter(string $filterKey)` to test error paths, diagnostics, triage, chart proposals, `ui_patch` / `row_pinning` / `compare_rows` / `row_drill_down` sanitization, confirmed actions, batch edit staging, conditional formatting, formula authoring, workflow pre-fill gating, view-mode schemas, multi-turn history forwarding, multi-language locale propagation, zero-PII guarantees, and schema exclusion rules (plus `recordedApprovalTriages()`, `approvalTriageRequests()`, `lastApprovalTriageRequest()`, `recordedDiagnostics()`, `recordedDiagnosticRequests()`, and `lastDiagnosticRequest()`). `ArrayFakeAiDriver` also accepts `usage` arrays or `AiTokenUsage` instances with `input_tokens`, `output_tokens`, `thought_tokens`, `cached_tokens`, `total_tokens`, and `estimated_cost_usd` across query, summary, import assist, triage, diagnostic, and extension stub responses. For prompt library tests without database migrations, call `Tabula::fakeAiPromptLibrary()` (or register custom stores via `Tabula::extendAiPromptLibraryStore()`). To test token budgets in memory without cache/database setup, call `Tabula::fakeAiTokenBudgetStore()` (registers an `ArrayAiTokenBudgetStore` and sets `tabula.ai.token_budgets.store` to `'array'`) and `Tabula::resolveTenantUsing(...)` / `Tabula::clearTenantResolver()`. To test field-level change history without running migrations, call `Tabula::fakeChangeHistory()` (`ArrayChangeHistoryDriver` providing `assertRecorded()`, `assertNothingRecorded()`, `assertFieldRecorded()`, `assertFieldRedacted()`, `assertRevertRecorded()`, and `reset()`), or register custom drivers with `Tabula::extendChangeHistoryDriver()`. For offline period-close archive tests without DB migrations or filesystem disk I/O, call `Tabula::fakeFrozenSnapshots()` (configures `'array'` metadata store + in-memory blob storage, or register custom drivers via `Tabula::extendFrozenSnapshotStore()` and `Tabula::extendFrozenSnapshotBlobStorage()`). For contextual row/cell comments tests without database migrations, call `Tabula::fakeComments()` (returns an in-memory `ArrayCommentStore`) and reset via `Tabula::clearFakeComments()`.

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

Inspect recorded calls via `transport.getCalls`, `transport.setCalls`, `transport.actionCalls`, and `transport.actionPreviewCalls` (and stub previews via `actionPreviewHandler` or `enqueueActionPreviewResponse()`). Pass `schema.capabilities.comments: true` (and optional `schema.comments` overrides or `row._comments` summaries) to `createTablePayload()` to test comment UIs and `useTableComments()`.

---

**Back to:** [Documentation Home](../README.md) · [Root README](../../README.md)

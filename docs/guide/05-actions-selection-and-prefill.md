# Actions, Selection & Prefill

Hand-coding row buttons, confirmation modals, bulk selection across pages, CSRF/idempotency headers, undo tokens, and controller-side initial prefill typically scatters state across controllers and Pinia stores. Tabula models every header, row, detail, and bulk operation from 5 core action primitives and 20+ specialized presets, backed by homogeneous cohort selection, Precognition field validation, inline quick creation, and unified `TablePrefill` hydration.

---

## Core Action Primitives (5) & Presets

Place actions in `headerActions()`, `rowActions()`, `bulkActions()`, or `RowDetail::actions()`. All actions extend `Tabula\Actions\Action` and support `label()`, `icon()`, `variant()`, `authorize()`, `authorizeMany()`, `confirm()`, `fields()`, `transactional()`, `eligibleWhen()`, `matchSelectedBy()`, `allowPartialFailures()`, `showDisabled()`, and `disabledReason()`.

### The 5 Primitives

| Class (`Tabula\Actions\...`) | Purpose & Execution Path |
| --- | --- |
| `FunctionAction` | Runs server PHP closure via `POST {uri}/action` (`handle(Closure\|string)`) |
| `RouteAction` | Navigates to Laravel named route (`route(string, array\|Closure)`) or URL (`url(string\|Closure)`) via `RouteDispatch::Inertia \| Fetch \| Browser \| Download` |
| `FrontendAction` | Zero-round-trip client event (`frontend($event, $data)`) or clipboard helper (`copy($value, $message)`) |
| `ModalAction` | Opens a registered Vue component inside `TableManagedModal` / slide-over (`modal(string $component, DetailPresentation $presentation = DetailPresentation::Modal, array\|Closure $props = [], ?Closure $lazyProps = null, string $drawerWidth = 'lg')`) |
| `DownloadAction` | Streams a file download directly from `download(Closure $handler)` |

### Placement Wrappers & Grouping

- **`HeaderAction`**, **`RowAction`**, **`BulkAction`**: Explicit placement wrappers around `Action`.
- **`ActionGroup`**: Groups nested items as a dropdown button (`ActionGroup::make('more', 'Actions', [...])`) or compact `⋯` ellipsis menu (`ActionGroup::ellipsis('more', [...])`).
- **`TableConfig::rowActionsMenu(bool $asDropdown = true, ?string $label = null, string $triggerStyle = 'ellipsis')`**: Automatically collapses flat `rowActions()` into one dropdown menu per row without manually wrapping in `ActionGroup`.
- **AI-Callable Action Opt-In (Strict Double Opt-In):** All actions default to `aiCallable(false)`. Only `ActionType::Function` actions opted in via `aiCallable(true)` can be proposed by the AI assistant when `$aiConfig->actions(true)` (row actions) or `$aiConfig->bulkActions(true)` (bulk actions) is enabled. Non-function actions (`RouteAction`, `FrontendAction`, `ModalAction`, `TableModalAction`, `DownloadAction`) never become AI-callable. Annotate callable actions with `aiDescription(?string)`, `aiExamples(array)` (max 3 × 120 chars), `aiPreviewColumns(?array)`, and `aiRequireDangerConfirm(bool $required = true, ?string $phrase = null)`. `ForceDeleteAction` sets `$aiRequiresDangerAck = true` and phrase `'DELETE'` by default while remaining non-callable unless explicitly chained with `->aiCallable(true)`. See [Schema-Constrained AI Assistant](07-details-view-modes-and-power-ux.md#schema-constrained-ai-assistant-tableconfigai).

### Built-In Presets (CRUD, Ops, Workflow & Utilities)

| Category | Classes |
| --- | --- |
| **Core CRUD & UI** | `CreateAction`, `EditAction` (`fillUsing()`, `saveUsing()`), `DeleteAction` (`undoable()`), `RestoreAction`, `ForceDeleteAction`, `DuplicateAction` (`except()`, `beforeSave()`), `ToggleAction` (`attribute()`, `asTimestamp()`), `BulkEditAction` (`BulkEditField`, `saveRowUsing()`), `MergeRecordsAction` (`mergeableFields()`, `impactRelations()`, `validateMergeUsing()`, `duplicateDisposition()`, `mergeUsing()`, `dangerConfirm()`, `requireApproval()`), `OpenDetailAction`, `TableModalAction` (`table()`, `presentation()`, `drawerWidth()`), `ExportSelectedAction` (`format()`) |
| **Workflow & Approvals** | `TransitionAction` (`column()`, `from()`, `to()`, `note()`, `makerChecker()`, `preventSelfApproval()`, `beforeSave()`, `afterTransition()`), `ApprovalAction` (`chain()`, `approveTo()`, `rejectTo()`, `reasonColumn()`, `reviewedByColumn()`, `reviewedAtColumn()`, `notify()`, `audit()`, `makerChecker()`, `preventSelfApproval()`), `SubmitForApprovalAction` (`driver()`, `chain()`, `from()`, `to()`, `submittedByColumn()`, `submittedAtColumn()`, `noteColumn()`, `requireNote()`, `allowResubmit()`, `externalReferenceColumns()`, `beforeSubmit()`, `afterSubmit()`, `notify()`), `WithdrawApprovalAction` (`driver()`, `chain()`, `withdrawTo()`, `submittedByColumn()`, `requireReason()`, `beforeWithdraw()`, `afterWithdraw()`) |
| **Integrations & Background** | `RelationAction` (`relation()`, `attach()` \| `detach()` \| `sync()`, `options()`), `NotificationAction` (`notification()`, `to()`), `MailAction` (`mailable()`, `to()`, `queued()`), `WebhookAction` (`webhookUrl()`, `url()`, `method()`, `secret()`, `payload()`, `headers()`, `timeout()`, `retry()`, `allowedHosts()`, `allowPrivateNetwork()`), `PipelineAction` (`steps()`, `continueOnError()`), `ArtisanAction` (`command()`, `allowlist()`, `commandFromInput()`), `JobAction` (`job()`, `arguments()`, `perRow()` \| `perBatch()`) |
| **Row Utilities** | `ClipboardAction` (`copyColumn()`, `value()`, `text()`), `FilterByRowAction` (`filterBy()`, `filters()`), `PrintRowAction` (`printRoute()`, `printUrl()`, `printComponent()`), `CompareRowsAction` (`minRows()`, `maxRows()`, `columns()`, `highlightDifferencesOnly()`) |

> **`WebhookAction` Outbound Hardening:** Every `WebhookAction` dispatch validates its target through Tabula's shared [`OutboundUrlGuard`](09-security-datasources-cli-and-testing.md#outbound-ssrf-protection-outboundurlguard) (requiring HTTPS by default via `tabula.security.outbound.require_https`, blocking private/IMDS networks unless `allowPrivateNetwork(true)` or `tabula.security.outbound.allow_private_networks` is enabled, honoring optional `allowedHosts([...])`, pinning resolved IPs with `CURLOPT_RESOLVE`, and disabling redirects). It clamps timeouts (`<= 30s`), retries (`<= 3` on connection/429/5xx only, never on SSRF or oversized-body errors), and response bodies (`tabula.security.outbound.max_response_bytes`, default `4096`, hard max `65536`), strips control bytes and reserved signature headers from custom headers, and redacts `signingSecret`, sensitive headers, and URL paths/queries in `__debugInfo()`.

```php
use Tabula\Actions\ActionField;
use Tabula\Actions\ActionGroup;
use Tabula\Actions\ActionResult;
use Tabula\Actions\ClipboardAction;
use Tabula\Actions\DeleteAction;
use Tabula\Actions\EditAction;
use Tabula\Actions\TransitionAction;

public function rowActions(): array
{
    return [
        EditAction::make()->fields([
            ActionField::text('customer_name', 'Customer')->required(),
        ]),
        ActionGroup::ellipsis('more', [
            TransitionAction::make('mark_paid', 'Mark Paid')
                ->column('status')
                ->from(OrderStatus::Pending)
                ->to(OrderStatus::Processing),
            ClipboardAction::make('copy_num', 'Copy Order #')->copyColumn('order_number'),
            DeleteAction::make()->undoable(true, ttlSeconds: 30),
        ]),
    ];
}
```

---

## Selection Cohorts, Pinned Rows & Queued Bulk Actions

Configure homogeneous cohorts, per-row eligibility, cross-page sticky selection, and dynamic footer summaries in `configure(TableConfig $config)`:

```php
use Tabula\Actions\SelectionConfig;
use Tabula\Summaries\Sum;

$config
    ->selection(static function (SelectionConfig $selection): void {
        $selection
            ->selectableWhen(fn (Order $o): bool => $o->status !== OrderStatus::Cancelled, 'Cancelled orders cannot be selected.')
            ->matchSelectedBy(['status', 'currency'], 'Selected rows must share status and currency.')
            ->allowSelectAllMatching(true)
            ->pinSelectedRows(true);
    })
    ->selectionSummaries([
        'amount_cents' => Sum::make('Selected Total')->groupByCurrency(),
    ]);
```

### Queued Bulk Execution & TOCTOU Drift Protection

- `BulkAction::mode(ExecutionMode::Sync | Queued | Auto)` switches automatically to `RunBulkActionJob` when matching row count reaches `queueThreshold(int)` (use `chunkSize()`, `queue()`, `queueConnection()`, and `maxRecords()` to cap fan-out).
- **Connection-aware transactions:** Any action with `transactional(true)` executes inside a transaction on the table/query database connection (`$query->getConnection()->getName()` / `resolveTransactionConnectionName()`), preserving atomicity across multi-connection tables.
- During `"Select all matching"`, the client includes `expected_count` in the `POST {uri}/action` body. If concurrent writes altered matching row count before confirmation, `TableActionController` returns HTTP `409` with `code: 'selection_drift'`, and `<TableActionModal>` prompts the user to confirm the updated count (`submitActionDialog(acceptDrift = true)`).
- **Bulk partial-failure reporting:** Enable `->allowPartialFailures(true)` on any `Action` (or `ApprovalAction` / `SubmitForApprovalAction` / `WithdrawApprovalAction`) so ineligible, unauthorized, maker-checker-blocked, or conflicting rows are skipped per row instead of aborting the whole batch. `ActionExecutor` and `RunBulkActionJob` return `meta.partial_failures` (`succeeded_count`, `failed_count`, `total_count`, `failures`, `truncated_failure_count`) rendered in `<TableBulkPartialFailureNotice>` (`data-tabula-bulk-partial-failures`).

---

## Multi-Stage Approvals, Maker-Checker & Submission Drivers

Use `ApprovalChain`, `ApprovalStage`, `MakerCheckerGuard`, `ApprovalPlugin`, `SubmitForApprovalAction`, and `WithdrawApprovalAction` to build multi-stage sign-off pipelines with four-eyes segregation, SLA tracking, delegation, and external submission handoffs.

### 1. Declarative `ApprovalChain` & `ApprovalStage`

```php
use Tabula\Approvals\ApprovalChain;
use Tabula\Approvals\ApprovalStage;
use Tabula\Approvals\MakerCheckerGuard;
use Tabula\Approvals\RejectionBehavior;
use Tabula\Plugins\ApprovalPlugin;

$chain = ApprovalChain::make('expense_approval')
    ->store('database') // 'null' (default), 'database', 'json_column', or custom store
    ->submissionDriver('chain') // 'chain', 'status', 'callback', 'null', or custom driver
    ->statusColumn('status')
    ->onReject(RejectionBehavior::ReturnToPreviousStage) // RejectRequest | ReturnToPreviousStage | ReturnToStage
    ->makerChecker(
        MakerCheckerGuard::make()
            ->creatorColumn('created_by')
            ->modifierColumn('updated_by')
            ->allowBreakGlass(fn (Request $req) => $req->user()?->is_admin === true, requireReason: true, minReasonLength: 10),
    )
    ->stages([
        ApprovalStage::make('manager', 'Manager Review')
            ->authorizeRole('manager')
            ->slaHours(24)
            ->requireCommentOnReject(true),
        ApprovalStage::make('finance', 'Finance Sign-Off')
            ->when(fn (Expense $e): bool => $e->amount_cents >= 100_000)
            ->authorizeRole('finance')
            ->minApprovals(2)
            ->allowReturnToPrevious(true)
            ->slaHours(48)
            ->onOverdue(function ($approvalRequest, ?Expense $expense): void {
                // Escalate overdue stage (dispatched at most once per stage attempt)
            }),
    ]);

// Wire ApprovalStatusCell, Pending My Approval tab, ApprovalFilter, and review/submit/withdraw actions:
$config->use(
    (new ApprovalPlugin($chain))
        ->withSubmitAction()
        ->withWithdrawAction(),
);
```

- **Stages & quorum:** Stages with `->when(Closure)` that evaluate `false` are auto-skipped (`ApprovalStageSkipped`). Use `->minApprovals(2)` for multi-approver stage quorums (distinct actors enforced via unique database step constraints).
- **Stage authorization & delegation:** Authorize stages via `authorizeRole()` (uses `tabula.approvals.role_checker`, `hasAnyRole()`, `hasRole()`, or `role`/`roles` attributes), `authorizeAbility()`, or `authorize(Closure)`. Add `->scopeQuery(Closure)` for row-dependent SQL filtering inside `TableTab::pendingMyApproval($chain)` and `ApprovalFilter`. Configure out-of-office delegation via `$chain->delegateResolver(...)` and `$chain->delegatorsForUser(...)`.
- **Audit trail & SLA monitoring:** Render full stage/step history in expandable details with `$detail->approvalTrail($chain)` (`<TableApprovalTrail>`), and schedule `php artisan tabula:approvals:check-sla` to emit `ApprovalStageOverdue` and invoke `onOverdue()` callbacks once per overdue stage attempt.
- **Events:** Lifecycle actions dispatch `ApprovalSubmitted`, `ApprovalWithdrawn`, `ApprovalRequestStarted`, `ApprovalStageApproved`, `ApprovalStageRejected`, `ApprovalStageReturned`, `ApprovalStageSkipped`, `ApprovalChainCompleted`, `ApprovalStageOverdue`, and `ApprovalBreakGlassUsed`.

### 2. Standalone `MakerCheckerGuard`

`MakerCheckerGuard` can also be attached directly to single-step `ApprovalAction` or `TransitionAction` instances via `->makerChecker($guard)` or `->preventSelfApproval($creatorColumn, $modifierColumn)`—evaluating creator/modifier/custom `resolveMakers()` columns under `lockForUpdate()` and throwing `MakerCheckerViolationException` (HTTP `403`, `code: 'maker_checker_violation'`) unless an authorized break-glass justification is supplied.

### 3. Swappable `ApprovalSubmissionDriver` (`SubmitForApprovalAction` & `WithdrawApprovalAction`)

| Driver (`tabula.approvals.submission_driver`) | Behavior & Best For |
| --- | --- |
| `'chain'` *(default)* | Starts/re-submits a multi-stage `ApprovalChain` via `ApprovalEngine::submit()` and supports `withdraw()` |
| `'status'` | Zero-migration `StatusTransitionSubmissionDriver` transitioning `status_column` (`from_states` -> `to_status`) and optionally stamping `submitted_by_column`, `submitted_at_column`, and `note_column` |
| `'callback'` | Inline `submit` / `withdraw` / `can_submit` closures (`transactional: false` supported for external APIs) |
| `'null'` | Safe no-op submission driver |
| Custom driver | Implement `Tabula\Contracts\ApprovalSubmissionDriver` and register via `Tabula::extendApprovalSubmissionDriver('jira', ...)` |

When a driver returns `isTransactional() === false` (e.g., outbound Jira/ServiceNow/HTTP APIs), `SubmitForApprovalAction` and `WithdrawApprovalAction` automatically execute a **3-phase lock-free claim pattern** (short TX to lock & acquire a cache claim lock -> outbound network call outside any DB transaction -> short TX to persist local state and `externalReferenceColumns()`, validating `externalUrl` strictly as `http://` or `https://`). See [Approval Store Drivers & Migrations](06-views-drivers-exports-and-imports.md#approvalstore-drivers--migrations) for persistence options.

---

## Bulk-Action Dry-Run & Impact Summary Preview

Opt into read-only impact previews on any `BulkAction` (including `BulkEditAction` and custom subclasses) with `->dryRun()` or `->previewImpact()`. Actions without `dryRun()` incur zero extra HTTP requests, queries, or initial JS bundle overhead (`TableActionDryRunPreview.vue` is code-split via `defineAsyncComponent`).

```php
use App\Models\Invoice;
use Illuminate\Support\Collection;
use Tabula\Actions\ActionField;
use Tabula\Actions\ActionResult;
use Tabula\Actions\BulkAction;
use Tabula\Actions\DryRun\DryRunConfig;
use Tabula\Actions\DryRun\DryRunContext;
use Tabula\Actions\DryRun\DryRunImpact;
use Tabula\Enums\ActionVariant;
use Tabula\Enums\ExecutionMode;
use Tabula\Summaries\Average;
use Tabula\Summaries\Sum;

BulkAction::make('refund', 'Issue Refunds')
    ->variant(ActionVariant::Danger)
    ->mode(ExecutionMode::Auto)
    ->queueThreshold(200)
    ->skipIneligible()
    ->eligibleWhen(
        fn (Invoice $inv): bool => $inv->status === 'paid' && $inv->refunded_at === null,
        fn (Invoice $inv): string => $inv->refunded_at !== null ? 'Already refunded' : 'Invoice is not paid',
    )
    ->fields([
        ActionField::number('percent', 'Refund %')->default(100)->rules(['required', 'numeric', 'min:1', 'max:100']),
    ])
    ->previewImpact([
        'amount_cents' => Sum::make('Total Refund')->groupByCurrency(),
        'line_items_count' => Average::make('Avg. Line Items'),
    ])
    ->dryRun(
        DryRunConfig::make()
            ->livePreview(debounceMs: 300)
            ->sampleLimit(5)
            ->sampleColumns(['invoice_number', 'customer_name', 'amount_cents'])
            ->maxEvaluatedRows(2000)
            ->requirePreview()
            ->warnWhen(
                fn (DryRunContext $ctx): bool => $ctx->eligibleCount() > 200,
                fn (DryRunContext $ctx): string => "This will run asynchronously in the background for {$ctx->eligibleCount()} invoices.",
            )
            ->blockWhen(
                fn (DryRunContext $ctx): bool => ($ctx->input('percent') ?? 100) > 50 && ! $ctx->request()->user()?->can('refund.large'),
                'Refunds above 50% require finance supervisor approval.',
            ),
    )
    ->handle(function (Collection $invoices, array $input): ActionResult {
        // Never invoked during POST {uri}/action/preview
        return ActionResult::success("Refunded {$invoices->count()} invoices.");
    });
```

### Dry-Run API Primitives (`Tabula\Actions\DryRun\...`)

- **`BulkAction` methods:**
  - `dryRun(bool|Closure|DryRunConfig $config = true)`: Enables/disables dry-run, attaches a `DryRunConfig`, or registers a full custom evaluator `fn (DryRunContext $ctx): DryRunResult`.
  - `previewImpact(array|Closure $metrics)`: Enables dry-run and attaches declarative `Summarizer` / `DryRunImpact` items or a dynamic `Closure(DryRunContext): list<DryRunImpact>|DryRunResult` (use `$ctx->sum()`, `$ctx->sumByCurrency()`, `$ctx->avg()`, `$ctx->min()`, `$ctx->max()`, or `$ctx->eligibleQuery()`).
  - `skipIneligible(bool $enabled = true)`: Allows explicit-key bulk selections to skip ineligible rows on commit instead of rejecting the batch with `422`.
- **`DryRunConfig` options:** `impact()`, `evaluator()`, `skipWhen(Closure $predicate, string|Closure $reason, ?string $code = null)`, `warnWhen()`, `blockWhen()`, `livePreview(bool $enabled = true, int $debounceMs = 300)`, `autoPreview(bool $enabled = true)`, `requirePreview(bool $required = true)`, `previewLabel(?string $label)`, `sampleLimit(int $limit = 5)` (capped by `tabula.actions.dry_run.hard_max_sample_limit`), `sampleColumns(?array $columns)`, `maxEvaluatedRows(int $max = 2000)` (capped by `tabula.actions.dry_run.hard_max_evaluated_rows`), and `tokenTtlSeconds(int $seconds = 300)`.
- **`DryRunImpact`, `DryRunMessage`, `DryRunResult`, `DryRunSkippedReason`:** Structured KPI factories (`DryRunImpact::metric|money|number|percent|fromSummarizer()` with `->tone()`, `->formatted()`, `->currency()`, `->inCents()`, `->help()`), warnings/blockers (`DryRunMessage::info|warning|blocker()`), and `DryRunResult::fromContext()` for custom evaluators.

### Preview Execution, Security & Cryptographic Drift Tokens (`tb_dr_`)

- **Zero side-effects & read-only guard:** Preview requests hit `POST {uri}/action/preview` (or `{uri}/scoped/{scope}/action/preview`), bypass `IdempotencyStore`, never invoke action handlers or queue jobs, run under `TableGuardrails::runWithTimeout()`, and use read-only DB transactions when `tabula.actions.dry_run.read_only_transaction` is `true`.
- **Fail-closed authorization & zero leakage:** Table-level authorization and Precognition field validation run before row queries. Per-row `authorize()`, `authorizeMany()`, and policy checks run before eligibility/impact/sampling; unauthorized rows are aggregated only as opaque `{ code: 'unauthorized', count }` entries in `skipped_reasons`, and `sample_rows` renders visible/authorized columns with encrypted `_key` row tokens.
- **SQL fast path vs. bounded scan:** When `select_all_matching` has no per-row PHP predicates, `ActionDryRunExecutor` runs purely in SQL (`evaluation_mode: 'sql_exact'`); otherwise it scans chunks up to `maxEvaluatedRows` (`'row_scan_exact'` or `'row_scan_capped'` with `is_sampled: true`).
- **TOCTOU `impact_token` continuity:** Previews issue a signed `tb_dr_...` HMAC-SIV token bound to `(actor, tenantScope, table, routeScope, actionKey)`, `eligible_count`, `selection_hash`, `input_hash`, and `state_hash`. On `POST {uri}/action`, missing required tokens return `422 preview_required`, blocked previews return `422 preview_blocked`, tampered/cross-actor tokens return `403 invalid_impact_token`, and expired tokens, changed inputs, or row/count/state drift return `409` (`preview_expired`, `preview_stale`, or `selection_drift`) so `<TableActionModal>` can prompt the operator to refresh the preview.

---

## Visual Record Merge & Deduplication (`MergeRecordsAction`)

Opt into an interactive side-by-side record merge & deduplication wizard by registering `MergeRecordsAction::make()` inside `bulkActions()`. Tables without `MergeRecordsAction` incur zero extra routes, SQL queries, or frontend bundle weight (`<TableRecordMergeModal>` is lazy-loaded via `defineAsyncComponent()` and `capabilities.record_merge` is forced to `false` on `publicEmbed()`).

```php
use App\Models\Customer;
use App\Models\SupportTicket;
use Illuminate\Database\Eloquent\Collection;
use Tabula\Actions\Merge\DuplicateDisposition;
use Tabula\Actions\Merge\MergeConflict;
use Tabula\Actions\Merge\MergeField;
use Tabula\Actions\Merge\MergeFieldStrategy;
use Tabula\Actions\Merge\MergeMasterStrategy;
use Tabula\Actions\Merge\MergeRelationImpact;
use Tabula\Actions\MergeRecordsAction;

MergeRecordsAction::make('merge_records', 'Merge Customers')
    ->minRows(2) // clamped 2..6
    ->maxRows(4) // clamped minRows..6
    ->defaultMasterStrategy(MergeMasterStrategy::Oldest) // Oldest | Newest | MostComplete | FirstSelected | Closure
    ->displayLabelUsing(fn (Customer $row): string => "{$row->name} (#{$row->id})")
    ->mergeableFields([
        MergeField::make('name', 'Company Name')->strategy(MergeFieldStrategy::Pick)->rules(['required', 'string', 'max:255']),
        MergeField::make('email', 'Primary Email')->allowCustomInput()->rules(['required', 'email', 'max:255']),
        MergeField::make('credit_limit', 'Credit Limit')->strategy(MergeFieldStrategy::Max)->rules(['nullable', 'numeric', 'min:0']),
        MergeField::make('notes', 'Notes')->strategy(MergeFieldStrategy::ConcatUnique)->separator("\n---\n")->allowCustomInput(),
    ])
    ->impactRelations([
        MergeRelationImpact::make('orders', 'Orders'), // HasMany / MorphMany / BelongsToMany / HasOne
        MergeRelationImpact::make('segments', 'Segments')->onPivotConflict('deduplicate'), // 'deduplicate' | 'keep_master' | 'fail'
        MergeRelationImpact::make('tickets', 'Support Tickets')
            ->countUsing(fn (Customer $master, Collection $dups): int => SupportTicket::whereIn('customer_id', $dups->modelKeys())->count())
            ->reparentUsing(fn (Customer $master, Collection $dups): int => SupportTicket::whereIn('customer_id', $dups->modelKeys())->update(['customer_id' => $master->getKey()])),
    ])
    ->validateMergeUsing(fn (Customer $master, Collection $dups): array => $dups->push($master)->pluck('tax_jurisdiction')->filter()->unique()->count() > 1
        ? [MergeConflict::blocker('tax_jurisdiction_mismatch', 'Cannot merge customers across tax jurisdictions.', field: 'tax_jurisdiction')]
        : [])
    ->duplicateDisposition(DuplicateDisposition::SoftDelete) // SoftDelete | Archive | Delete | Custom
    ->dangerConfirm('MERGE')
    ->requireApproval(
        chain: $this->customerMergeApprovalChain(),
        when: fn (Customer $master, Collection $dups, array $fields, array $impacts): bool => ($impacts['orders']['count'] ?? 0) >= 10,
    );
```

### Merge Primitives, Strategies & Transactional Execution (`Tabula\Actions\Merge\...`)

- **Allowlisted `MergeField`s & privacy defaults:** Only fields listed in `mergeableFields()` can be previewed or written to `$master` (explicit `$master->setAttribute(...)`; prototype-pollution keys and unallowlisted attributes fail with `422`). Hidden (`visible(false)`), sensitive, and `MaskedTextCell` columns are excluded unless both `->allowMasked(true)` and `->authorize(Closure)` pass for every participating row (and masked values are redacted to `'[REDACTED]'` in `TableRecordsMerged::$winningFields`). Supported `MergeFieldStrategy` modes: `Pick`, `ConcatUnique` (arrays or string segments joined by `separator()`), `Max`, `Min`, and `Custom` (`resolveUsing()`).
- **Relation impact & re-parenting (`MergeRelationImpact` / `MergeRelationReparenter`):** Counts child records in a single grouped query (no N+1) and re-parents `HasMany`, `MorphMany`, `BelongsToMany` (with `'deduplicate'`, `'keep_master'`, or `'fail'` pivot conflict modes), and `HasOne` / `MorphOne` (blocking with `'has_one_conflict'` if both master and duplicate own a child without `reparentUsing()`), or custom `countUsing()` / `reparentUsing()` closures.
- **Dispositions, `mergeUsing()`, and approvals:** Duplicate records are handled via `DuplicateDisposition::SoftDelete`, `Archive` (paired with `archiveAttributes()`), `Delete`, or `Custom` (`disposeDuplicateUsing()`). Supply `->mergeUsing(fn (MergeExecutionContext $ctx): ?ActionResult => ...)` to wrap `$ctx->applyResolvedFieldsToMaster()`, `$ctx->reparentDefaultRelations()`, and `$ctx->disposeDuplicates()` with domain hooks inside the transaction. When `requireApproval($chain, $when, $revalidateOnCommit)` matches, commit defers mutation to `ApprovalEngine` (`FEAT-03`), dispatches `TableRecordMergeApprovalRequested`, and executes the stored merge plan upon final approval (`executeApprovedMergeFromApproval()`).
- **Two-phase `tb_mrg_` tokens, locking & TOCTOU safety:** Phase 1 hits `POST {uri}/action/preview` (read-only, checks `RowLockManager::locksForRows()`, issues an actor/tenant/table/route/action-bound HMAC-SIV `tb_mrg_...` token via `MergeTokenCodec` with `previewTtl(30..1800)`). Phase 2 hits `POST {uri}/action` with `Idempotency-Key`, verifies `tb_mrg_...` (`InvalidMergeTokenException`) and optional `dangerConfirm()` (`confirmation_phrase_mismatch`), acquires short-lived `RowLockManager` locks across all participating rows (`409 merge_row_locked` if locked by another editor), locks database rows in ascending primary-key order (`ORDER BY pk ASC FOR UPDATE` to prevent deadlocks), re-checks `_version` and `state_hash` (`MergeConflictException` `409` for `merge_version_conflict`, `merge_record_missing`, `merge_plan_mismatch`), re-validates fields and `validateMergeUsing()` blockers (`422 merge_blocked`), and dispatches `TableRecordsMerged` and `TableActionExecuted` on commit. See [Frontend Merge Wizard](08-frontend-transports-and-theming.md#pure-headless-mode-tabulaheadless--useservertable) and [Merge Security & Testing](09-security-datasources-cli-and-testing.md#policy-authorization--weakmap-memoization).

---

## Reactive `ActionField`s, Precognition & `ActionResult::undoable()`

`ActionField::text|textarea|number|select|checkbox|date()` supports live form reactivity and field-level Laravel Precognition (`Precognition: true` + `Precognition-Validate-Only` headers):

- **Conditional fields:** `->visibleWhen('action_type', 'reject')` and `->requiredWhen('status', 'in', ['cancelled', 'refunded'])`.
- **Cascading dropdowns:** `->optionsMap('department', ['sales' => [...], 'ops' => [...]])`.
- **Declarative bulk edit:** `BulkEditAction::make()` with `BulkEditField::boolean('is_vip', 'VIP')` automatically sends checkboxes alongside field inputs so only explicitly checked fields are applied.

### Undoable Action Results

Return `ActionResult::success|info|warning|error($message)` chained with `->refreshTable() | ->refreshRow($model) | ->refreshDetail() | ->noRefresh()`, `->clearSelection()`, `->redirect($url)`, `->download($url)`, or `->undoable($label, $ttlSeconds, $handlerName, $payload)`:

```php
BulkAction::make('archive', 'Archive')
    ->handle(function ($rows, array $input, $request, ActionContext $ctx): ActionResult {
        $keys = $rows->map(fn (Order $r) => $ctx->encodeRowKey($r))->all();
        // update rows...

        return ActionResult::success("Archived {$rows->count()} orders.")
            ->clearSelection()
            ->refreshTable()
            ->undoable('Undo archive', 60, 'revert_archive', ['keys' => $keys]);
    })
    ->undo('revert_archive', function (array $payload, $request, ActionContext $ctx): ActionResult {
        $models = $ctx->resolveRows($payload['keys'] ?? []);
        // restore models...

        return ActionResult::success('Restored.');
    });
```

Undo tokens are stored per-actor (`UndoTokenStore`) with single-use atomic consumption (`TTL` defaults to `config('tabula.undo.default_ttl_seconds', 30)`).

---

## Inline Row Creation (`quickCreate()`)

```php
public function quickCreate(): ?QuickCreateConfig
{
    return QuickCreateConfig::make()
        ->position(QuickCreatePosition::Bottom) // or Top
        ->triggerLabel('Quick add order')
        ->authorize(fn (Request $req): bool => $req->user()?->can('create', Order::class) === true)
        ->fields([
            QuickCreateField::text('customer_name', 'Customer')->required()->aiHint('Customer or company name'),
            QuickCreateField::select('currency', 'Currency', ['USD' => 'USD', 'EUR' => 'EUR', 'JPY' => 'JPY'])->default('USD'),
            QuickCreateField::money('amount_cents', 'Amount (cents)')->currencyField('currency')->inMinorUnits()->default(15000)->required(),
        ])
        ->createUsing(fn (array $input): Order => Order::query()->create($input));
}
```

Submissions post to `POST {uri}/set` (`operation: 'create_row'`), validating each field against Laravel rules + Precognition before running `createUsing()`. For opt-in AI draft pre-fill from unstructured text (`$ai->quickCreate(true)` on `POST {uri}/ai/quick-create`), see [Schema-Constrained AI Assistant](07-details-view-modes-and-power-ux.md#schema-constrained-ai-assistant-tableconfigai) — AI only pre-fills the draft and runs dry-run validation; records are never created until a human clicks Create.

---

## Pre-Filled Tables (`TablePrefill`)

Use `Tabula\Query\TablePrefill` to open a table pre-filtered, pre-sorted, pre-selected, pre-populated with inline quick-create values, pre-seeded with staged batch-edit drafts, or backed by zero-SQL preloaded rows (`withRows()`).

### Attachment Points (Routes, Tables, Tests & Fluent Proxies)

1. **Route macro (`Route::table()->prefill(...)`):** Ideal for bookmarkable landing routes sharing one `AbstractTable` class:
   ```php
   Route::table('/orders/triage', PrefillOrdersTable::class)
       ->withPage('Orders/Triage')
       ->prefill(fn (Request $request): TablePrefill => TablePrefill::make()
           ->withTab('pending')
           ->withFilters(['status' => 'pending'])
           ->withSort([['column' => 'amount_cents', 'direction' => 'desc']]));
   ```
2. **`AbstractTable::prefill(Request $request): ?TablePrefill`:** Default prefill owned by the table class itself. Route/instance overrides via `->withPrefill(...)` merge cleanly on top (`TablePrefill::merge()`), replacing scalar fields and deep-merging filter maps up to guardrail caps.
3. **Fluent instance helpers on `AbstractTable` vs `PendingTableTest`:** `AbstractTable` exposes `withPrefill()` plus all 15 `with*()` prefill methods (`withFilters()`, `withSearch()`, `withSort()`, `withTab()`, `withPage()`, `withPerPage()`, `withView()`, `withMode()`, `withGroupBy()`, `withFilterPresets()`, `withQueryState()`, `withRows()`, `withSelectedRows()`, `withQuickCreateValues()`, and `withDraftEdits()`). In PHPUnit tests (`InteractsWithTables`), `PendingTableTest` provides unprefixed query mutators (`filter()`, `filters()`, `sort()`, `search()`, `tab()`, `page()`, `cursor()`, `perPage()`, `mode()`, `groupBy()`, `presets()`) alongside `withPrefill()`, `withRows()`, `withSelectedRows()`, `withQuickCreateValues()`, and `withDraftEdits()`.

### Zero-SQL `withRows()`, Pre-Selection, Quick-Create & Draft Edits

```php
TablePrefill::make()
    // Pre-supplied rows skip the listing SQL query during initial SSR/Inertia load
    ->withRows($preloadedPaginatorOrCollection, total: 42)
    // Pre-select matching rows or IDs (automatically filtered by selectableWhen() + cohorts)
    ->withSelectedRows([$orderA, $orderB])
    // Pre-fill inline <TableQuickCreateRow> inputs
    ->withQuickCreateValues(['customer_name' => 'Acme Corp', 'amount_cents' => 25000])
    // Stage unsaved batch cell edits ready to commit in <TableBatchEditBar>
    ->withDraftEdits([
        [
            'row' => $orderA, // Model instance, raw row key, or encoded tb1_ key
            'column' => 'notes',
            'interaction' => 'update',
            'value' => 'Expedite morning dispatch.',
        ],
    ]);
```

- When `withRows()` is active, `rows` serialize directly without hitting `$table->query()` on initial load; `dynamic.prefill.rows_prefilled` becomes `true` (exposed on `useServerTable()` as `isPrefilledRows`), and `TableResponseCache` bypasses caching of static pre-supplied rows. On `PaginationMode::None` tables, iterable/`Collection`/array `withRows()` inputs return an unpaginated result (`buildUnpaginatedResult()`), or slice `range_offset`/`range_limit` into `DataSourceResult::virtualRange()` when `virtualize()` is enabled. Calling any subsequent interactive query (`setFilter`, `nextPage`, etc.) switches seamlessly back to live querying.
- Only prefill keys matching **visible**, **authorized** columns, filters, tabs, and editable interactions survive `TableRequestValidator` sanitization (`sanitizePrefillState()`).

---

## Read State Precedence

For every HTTP read (`TablePageController`, `TableGetController`, `toInertiaProp()`, `TableEmbedController`), `TableRequestValidator` evaluates query state using this strict **7-tier precedence**:

1. **Tier 1:** Explicit URL query parameters (`?filters[...]`, `?sort=`, `?search=`, `?tab=`, `?page=`, `?date_start=`, etc.)
2. **Tier 2:** Explicit saved view (`?view=<id>`) or shareable snapshot (`?snapshot=<id>`)
3. **Tier 3:** Resolved `TablePrefill` state (`AbstractTable::resolvePrefill()`)
4. **Tier 4:** Persisted `StateStore` session or database state *(ignored when URL parameters are present)*
5. **Tier 5:** Authenticated user's personal default saved view (`is_default: true`)
6. **Tier 6:** Code default view (`AbstractTable::defaultView()` or authorized `PresetView::default()`)
7. **Tier 7:** Table baseline defaults (`configure()`, default `TableTab`, default `TableViewMode`, filter `default()` values)

Any explicit URL query parameter overrides only its matching fields on top of the inherited tier (and filter arrays merge cleanly unless replaced explicitly).

---

**Next:** [06 · Views, Drivers, Exports & Imports](06-views-drivers-exports-and-imports.md) · [Batch Cell Editing](07-details-view-modes-and-power-ux.md#batch-cell-editing-offline-queue--presence-locks)

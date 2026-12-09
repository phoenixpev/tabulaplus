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

### Built-In Presets (CRUD, Ops, Workflow & Utilities)

| Category | Classes |
| --- | --- |
| **Core CRUD & UI** | `CreateAction`, `EditAction` (`fillUsing()`, `saveUsing()`), `DeleteAction` (`undoable()`), `RestoreAction`, `ForceDeleteAction`, `DuplicateAction` (`except()`, `beforeSave()`), `ToggleAction` (`attribute()`, `asTimestamp()`), `BulkEditAction` (`BulkEditField`, `saveRowUsing()`), `OpenDetailAction`, `TableModalAction` (`table()`, `presentation()`, `drawerWidth()`), `ExportSelectedAction` (`format()`) |
| **Workflow & Approvals** | `TransitionAction` (`column()`, `from()`, `to()`, `note()`, `makerChecker()`, `preventSelfApproval()`, `beforeSave()`, `afterTransition()`), `ApprovalAction` (`chain()`, `approveTo()`, `rejectTo()`, `reasonColumn()`, `reviewedByColumn()`, `reviewedAtColumn()`, `notify()`, `audit()`, `makerChecker()`, `preventSelfApproval()`), `SubmitForApprovalAction` (`driver()`, `chain()`, `from()`, `to()`, `submittedByColumn()`, `submittedAtColumn()`, `noteColumn()`, `requireNote()`, `allowResubmit()`, `externalReferenceColumns()`, `beforeSubmit()`, `afterSubmit()`, `notify()`), `WithdrawApprovalAction` (`driver()`, `chain()`, `withdrawTo()`, `submittedByColumn()`, `requireReason()`, `beforeWithdraw()`, `afterWithdraw()`) |
| **Integrations & Background** | `RelationAction` (`relation()`, `attach()` \| `detach()` \| `sync()`, `options()`), `NotificationAction` (`notification()`, `to()`), `MailAction` (`mailable()`, `to()`, `queued()`), `WebhookAction` (`webhookUrl()`, `method()`, `secret()`, `payload()`, `timeout()`, `retry()`), `PipelineAction` (`steps()`, `continueOnError()`), `ArtisanAction` (`command()`, `allowlist()`, `commandFromInput()`), `JobAction` (`job()`, `arguments()`, `perRow()` \| `perBatch()`) |
| **Row Utilities** | `ClipboardAction` (`copyColumn()`, `value()`, `text()`), `FilterByRowAction` (`filterBy()`, `filters()`), `PrintRowAction` (`printRoute()`, `printUrl()`, `printComponent()`), `CompareRowsAction` (`minRows()`, `maxRows()`, `columns()`, `highlightDifferencesOnly()`) |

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
            QuickCreateField::text('customer_name', 'Customer')->required(),
            QuickCreateField::money('amount_cents', 'Amount (cents)')->default(15000)->required(),
        ])
        ->createUsing(fn (array $input): Order => Order::query()->create($input));
}
```

Submissions post to `POST {uri}/set` (`operation: 'create_row'`), validating each field against Laravel rules + Precognition before running `createUsing()`.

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

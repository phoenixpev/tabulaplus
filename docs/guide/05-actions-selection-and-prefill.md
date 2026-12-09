# Actions, Selection & Prefill

Hand-coding row buttons, confirmation modals, bulk selection across pages, CSRF/idempotency headers, undo tokens, and controller-side initial prefill typically scatters state across controllers and Pinia stores. Tabula models every header, row, detail, and bulk operation from 5 core action primitives and 20+ specialized presets, backed by homogeneous cohort selection, Precognition field validation, inline quick creation, and unified `TablePrefill` hydration.

---

## Core Action Primitives (5) & Presets

Place actions in `headerActions()`, `rowActions()`, `bulkActions()`, or `RowDetail::actions()`. All actions extend `Tabula\Actions\Action` and support `label()`, `icon()`, `variant()`, `authorize()`, `authorizeMany()`, `confirm()`, `fields()`, `transactional()`, `eligibleWhen()`, and `matchSelectedBy()`.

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
| **Core CRUD & UI** | `CreateAction`, `EditAction` (`fillUsing()`, `saveUsing()`), `DeleteAction` (`undoable()`), `RestoreAction`, `ForceDeleteAction`, `DuplicateAction` (`except()`, `beforeSave()`), `ToggleAction` (`attribute()`, `asTimestamp()`), `BulkEditAction` (`BulkEditField`, `saveRowUsing()`), `OpenDetailAction`, `TableModalAction` (`table()`, `presentation()`, `drawerWidth()`), `ExportSelectedAction` (`format()`) |
| **Workflow & Approvals** | `TransitionAction` (`column()`, `from()`, `to()`, `note()`, `beforeSave()`, `afterTransition()`), `ApprovalAction` (`approveTo()`, `rejectTo()`, `reasonColumn()`, `reviewedByColumn()`, `reviewedAtColumn()`, `notify()`, `audit()`) |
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

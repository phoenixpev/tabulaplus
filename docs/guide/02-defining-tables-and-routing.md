# Defining Tables & Routing

Duplicating query scopes, authorization gates, Inertia prop serialization, and JSON API routes across controllers quickly drifts out of sync. In Tabula, a single `AbstractTable` subclass declares your data source, columns, configuration, and lifecycle hooks once, and `Route::table()` generates either API-only endpoints or a complete Inertia page + data surface from that class.

---

## `AbstractTable` Lifecycle & Octane Safety

Tabula resolves `AbstractTable` instances from Laravel's container. To stay safe under **Laravel Octane**, stateful parameters (route bindings, nested sub-table parent models, URL prefix overrides, prefill closures) are stored on an immutable `TableContext` value object rather than mutated on shared properties—`withContext()`, `withRouteParams()`, `forRoutePrefix()`, `withUrlPrefix()`, and `withPrefill()` all clone `$this`.

```php
<?php

declare(strict_types=1);

namespace App\Tables;

use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Columns\TextColumn;
use Tabula\TableConfig;

final class TeamOrdersTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return $request->user() !== null;
    }

    public function query(): Builder
    {
        // Route model binding or slug parameter from Route::table('/teams/{team:slug}/orders', ...)
        $team = $this->context()->route('team');

        return Order::query()
            ->when($team !== null, fn (Builder $q) => $q->where('team_id', is_object($team) ? $team->id : $team));
    }

    public function configure(TableConfig $config): void
    {
        $config->defaultPerPage(25);
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #')->sortable()->searchable(),
            TextColumn::make('customer_name', 'Customer')->sortable()->searchable(),
        ];
    }
}
```

### All `AbstractTable` Overridable Methods

- **Required (`abstract` & data source):** `columns(): array` (`abstract`) and either `query(): Builder` or `dataSource(): ?DataSource`.
- **Authorization:** `authorize(Request $request): bool` returns `true` in the base `AbstractTable` class (while `php artisan make:table` scaffolds `return $request->user() !== null;` via `stubs/table.stub`). Every table exposing protected or mutating data MUST override `authorize()`, enable `$config->usePolicy(...)`, or attach `auth` middleware on `Route::table()`.
- **Naming & Versioning:** `name(): string` (defaults to stripping a trailing `Table` suffix and converting to `snake_case`, e.g., `OrdersTable` → `'orders'`; anonymous classes → `'table'`), `schemaVersion(): int` (default `1`), `migrateSavedState(array $state, int $fromVersion): array`.
- **Schema Sections:** `configure(TableConfig $config)`, `filters()`, `tabs()`, `search(): ?SearchConfig`, `headerActions()`, `rowActions()`, `bulkActions()`, `quickCreate(): ?QuickCreateConfig`, `emptyState(): ?EmptyState`, `presetViews()`, `defaultView(Request $request): ?string`, `prefill(Request $request): ?TablePrefill`, `columnSets()`, `viewModes()`, `groupByOptions()`, `charts()`, `filterPresets()`, `export(): ?ExportConfig`, `import(): ?ImportConfig`, `alerts(): ?AlertConfig`, `rowTriggers(): ?RowTriggerConfig`, `duplicateDetection(): ?DuplicateDetectionConfig`, `dataHygiene(): ?DataHygieneConfig`.
- **External Access Factories:** Static `signedEmbedUrl(...)` (read-only signed embeds) and `createPartnerPortal(...)` (revocable scoped interactive partner portal grants).
- **Row Appearance:** `rowTone(mixed $row): ?string`, `rowUrl(mixed $row, Request $request): ?string`, `rowComponent(): ?RowComponent`.

### Lifecycle Hooks

| Hook | Timing & Purpose |
| --- | --- |
| `beforeQuery(Builder $query, TableQueryContext $context): void` | Runs after filters/search/tabs are applied and before pagination; inspect `$context->state`, `$context->endpoint` (`'inertia'`, `'get'`, `'export'`, `'action'`), etc. |
| `afterPaginate(Collection $pageModels, TableQueryContext $context): array` | Runs on only the fetched page chunk (and per `chunkById` chunk in queued bulk actions). Return extra `$meta` associative values, or mutate/load derived properties on `$pageModels` without N+1 overhead. |
| `authorizeMany(Collection $pageModels, Request $request): void` | Batch preloads per-row policy decisions using `WeakMap` memoization (see [Security, DataSources, CLI & Testing](09-security-datasources-cli-and-testing.md#policy-authorization--weakmap-memoization)). |
| `transformRow(array $serializedRow, mixed $row, TableQueryContext $context): array` | Final PHP transform on each serialized row wire payload (`_key`, `cells`, `meta`, etc.) before JSON encoding. |

### `TableContext` Helpers

Inside any `AbstractTable` method, read immutable request scope via `$this->context()`:

- `$this->context()->route('team')` — bound route parameter from `Route::table()` or `->withRouteParams([...])`.
- `$this->context()->parent('order')` — parent Eloquent model when rendered inside a nested `ExpandableRow::subTable()` (see [Row Details & Nested Sub-Tables](07-details-view-modes-and-power-ux.md#expandable-rows--nested-sub-tables)).
- `$this->withUrlPrefix('pending')` *(called directly on `AbstractTable`, returning a cloned instance)* — namespaces URL query parameters for multi-table pages.

---

## `TableConfig` Complete Reference

`TableConfig` initializes every setting from `config/tabula.php` defaults and overrides only what `configure(TableConfig $config)` sets:

<details>
<summary>Complete TableConfig fluent API reference (keys, query, UI, persistence, security, and v2 options)</summary>

| Group | Method Signature & Default Behavior |
| --- | --- |
| **Keys & Optimistic Locking** | `rowKey('id')`, `rowKeyEncoder('encrypted')`, `versionColumn('updated_at')` (`null` disables `_version` conflict checks) |
| **Pagination & Counts** | `paginationMode(PaginationMode::Offset)`, `withoutPagination()` *(shorthand for `PaginationMode::None`)*, `virtualize(bool $enabled = true, int $chunkSize = 200, ?int $rowHeight = null)` *(clamps `$chunkSize` to `50..1000`, implies `PaginationMode::None`)*, `countStrategy(CountStrategy::Exact, ?int $cap = null, ?int $cacheTtl = null)`, `countCap(10000)`, `countCacheTtl(60)`, `perPageOptions([10, 25, 50])`, `defaultPerPage(10)`, `maxPerPage(?int $maxPerPage)` *(bounds allowed `per_page` & `GridView` row options)*, `maxPage(?int $maxPage)` *(config default `null` = unlimited pages)*, `clampOutOfRangePage(false)`, `includeCursorTotal(false)` |
| **Sorting & Search** | `allowMultiSort(false, maxColumns: 3)`, `highlightSearch(true)` |
| **Columns & Layout** | `allowColumnVisibility(true)`, `allowColumnOrdering(true)`, `allowColumnPinning(true)`, `allowColumnResizing(true)`, `columnSets(array $sets)`, `defaultDensity(TableDensity::Comfortable)`, `allowDensityToggle(true)`, `allowWrapToggle(true)`, `theme('default')`, `topScrollbar(bool $enabled = true)` *(default `false`)*, `maxHeight(string\|int\|null $height)` *(positive int px or CSS length in `px\|rem\|em\|vh\|dvh\|svh\|lvh\|%\|ch`; defaults `null`, or auto `'600px'` in serialized schema when `virtualize()` is enabled without explicit height)*, `mobileLayout(MobileLayout::Scroll, breakpoint: 'md')`, `filterLayout(FilterLayout::Toolbar)`, `printable(false, ?string $title = null, bool $landscape = false)` |
| **Tabs & Row Actions** | `tabCounts(TabCountMode::Auto)`, `rowActionsMenu(bool $asDropdown = true, ?string $label = null, string $triggerStyle = 'ellipsis')`, `rowUrlExternal(false)` |
| **Selection & Batch Editing** | `allowRowSelection(false, allowSelectAllMatching: true)`, `selection(Closure $configure)`, `selectionSummaries(array $summaries)`, `allowBatchCellEditing(false, transactional: true, maxChangesPerBatch: 200)`, `allowRangeSelection(bool $allow = true)`, `allowFindAndReplace(bool $allow = true, bool $allowReplace = true)`, `allowSpreadsheetEditing(bool $allow = true, bool $fillHandle = true, bool $multiCellPaste = true, bool $findReplace = true, bool $transactional = true, int $maxChangesPerBatch = 200)` |
| **Navigation & History** | `urlParamPrefix(?string $prefix)`, `urlHistoryMode('replace')` (`'replace'` \| `'push'`), `paginateAsPages(false)`, `keyboardNavigation(false)`, `autoLoadOnScroll(false)`, `encryptInertiaHistory('auto')` (`true` \| `false` \| `'auto'`) |
| **Transport & Hydration** | `transport(TransportMode::TanStackQuery)`, `routeNamePrefix(?string $prefix)`, `inertiaPropName(?string $prop)`, `timezone(string\|Closure $tz)` |
| **Persistence & Views** | `preferenceDriver('client')`, `stateDriver('url')`, `allowSavedViews(true, allowShared: false)`, `manageLockedViews(Closure $authorize)`, `shareableSnapshots(false, ttlDays: 30, ?Closure $authorize = null)`, `frozenSnapshots(FrozenSnapshotConfig\|bool $config = true)` *(default `null`; see [Immutable Period-Close Frozen Snapshots](06-views-drivers-exports-and-imports.md#4-immutable-period-close-frozen-snapshots-frozensnapshotconfig))* |
| **Read/Write & Validation** | `connection(?string $readConnection, bool $forceWriteAfterMutation = true)`, `strictApiValidation(true)` *(non-page API GETs with `urlParamPrefix` fall back to flat query params when nested `?prefix[...]` params are absent)*, `debug(false)`, `guardrails(Closure $configure)`; transactional actions in `ActionExecutor` wrap execution on the table/query DB connection (`$query->getConnection()->getName()` / `resolveTransactionConnectionName()`) |
| **Security** | `usePolicy(?string $policyClass = null)`, `allowGuestMutations(bool $allow = true)` *(default `false` — controls only the `php artisan tabula:doctor` static audit warning and is NOT a runtime block inside `PolicyResolver`; protect writes via `authorize()`, `$config->usePolicy()`, per-action/per-cell `authorize()`, or route `auth` middleware)* |
| **Plugins & Macros** | `use(TablePlugin ...$plugins)`, `customFields(string\|CustomFieldProvider $provider, ?Closure $configure = null)`, `formulaColumns(?Closure $configure = null)`, `TableConfig::macro(...)` (`Macroable`) *(see [Tenant Custom Fields & Safe Formula Columns](03-columns-and-cell-components.md#tenant-custom-fields--safe-formula-columns))* |
| **Interactive Power UX** | `allowRowPinning(false)`, `pinRowWhen(Closure $predicate, string $position = 'top')`, `commandPalette(false)`, `contextMenu(false)`, `allowClipboardCopy(false)`, `reorderable(string $column = 'sort_order', ?Closure $authorize = null, ?Closure $saveUsing = null, bool $allowWhileFiltered = false)` |
| **Live & Collaborative** | `poll(int $seconds, bool $pauseWhenHidden = true, array $include = [])`, `lockOnEdit(int $ttlSeconds = 60, int $heartbeatSeconds = 20, bool $blockOtherEditors = false, bool $enabled = true)`, `listen(string\|Closure $channel, array $events = ['updated', 'created', 'deleted'], BroadcastMode $mode = BroadcastMode::Banner)`, `comments(CommentsConfig\|bool $config = true)` *(opt-in contextual row/cell comments; see [Contextual Row & Cell Comments](07-details-view-modes-and-power-ux.md#contextual-row--cell-comments-tableconfigcomments))* |
| **v2 Embed, Caching, Attachments & AI** | `publicEmbed(bool $enabled = true, int $defaultTtlMinutes = 60, bool $stripSensitiveColumns = true, ?Closure $authorizeSnapshot = null)`, `cache(int $ttlSeconds = 60, array $tags = [], bool $varyByUser = true, ?string $store = null)` *(forces per-actor keys & clamps TTL `<= half signed_url_ttl_seconds` when signed attachments are visible)*, `attachments(AttachmentConfig\|Closure\|bool $config = true)` *(route-cache-safe table defaults for opt-in `AttachmentCell` endpoints)*, `ai(AiConfig\|Closure\|bool $config = true)` *(opt-in schema-constrained AI assistant; see [Schema-Constrained AI Assistant](07-details-view-modes-and-power-ux.md#schema-constrained-ai-assistant-tableconfigai))* |
| **Change History & Revert** | `changeHistory(ChangeHistoryConfig\|Closure\|bool $config = true)` *(opt-in field-level audit timeline, point-in-time row diff, and optional field/snapshot revert; see [Opt-In Field-Level Change History](07-details-view-modes-and-power-ux.md#opt-in-field-level-change-history-row-diff--revert-tableconfigchangehistory))* |
| **Analytics, FX, Feeds & Portals** | `maxGroupLevels(int $levels = 3)` *(clamped to `1..tabula.grouping.hard_max_levels`)*, `fx(bool\|Closure\|FxConfig $config = true)` *(multi-currency FX normalization)*, `feeds(bool\|Closure\|FeedConfig $config = true)` *(live `.ics`/`.csv`/`.json` feeds)*, `partnerPortal(bool\|Closure\|PartnerPortalConfig $config = true)` *(scoped interactive partner portals; see [10 · FX, Feeds, Partner Portals, Triggers & Hygiene](10-fx-feeds-portals-triggers-and-hygiene.md))* |

</details>

---

## Routing with `Route::table()`

`Route::table($uri, $tableClass)` returns a `PendingTableRoute` that registers endpoints automatically on destruct (or explicitly via `->register()`). Two mounting modes exist:

- **Mode A (Backing Endpoints Only):** `Route::table('/api/orders', OrdersTable::class)` mounts `GET /api/orders` as `.get` (and skips `.page`). Use this when rendering from an explicit controller via `toInertiaProp()`.
- **Mode B (Full Inertia Page + Endpoints):** Adding `->withPage('Orders/Index')` mounts `GET /orders` as `.page` (`TablePageController`) and moves `.get` to `GET /orders/data`.

```php
use App\Tables\OrdersTable;
use Illuminate\Support\Facades\Route;

// Mode B: Inertia page + full endpoint surface
Route::table('/demo/teams/{team:slug}/orders', OrdersTable::class)
    ->name('demo.teams.orders')
    ->middleware(['auth'])
    ->scopeBindings()
    ->withPage('Demo/TeamOrders', fn ($request) => [
        'team' => $request->route('team'),
    ], propKey: 'teamOrdersTable');
```

### Fluent `PendingTableRoute` Modifiers

- `name(string $prefix)` — overrides default prefix `"tables.{$table->name()}"`.
- `middleware(array|string $middleware)` — appends route middleware on top of `config('tabula.routing.middleware', ['web'])`.
- `endpointMiddleware(string $endpoint, array|string $middleware)` — adds middleware to a single named endpoint (e.g., `'export'`).
- `only(array $endpoints)` / `except(array $endpoints)` — restrict registered endpoints; shorthand helpers: `withoutSet()`, `withoutActions()`, `withoutExports()`, `withoutImports()`, `withoutReveal()`, `withoutComments()`, `withoutAi()`, `withoutChangeHistory()`, `withoutFrozenSnapshots()`, `withAttachments(bool $upload = true, bool $delete = true)`, `withoutAttachments()`, `withoutFeeds()`, `withoutPortals()`, `withoutHygiene()`.
- `where(array|string $name, ?string $expression = null)`, `domain(?string $domain)`, `scopeBindings(bool $enabled = true)`.
- `withPage(string $component, ?Closure $props = null, ?string $propKey = null)` — switches to Mode B and merges extra Inertia props alongside the serialized table payload (`propKey` defaults to `TableConfig::inertiaPropName()`, or `"{$table->name()}Table"`).
- `withPortalPage(string $component, ?Closure $props = null, ?string $propKey = null)` — renders an Inertia page for `GET {uri}/portal/{portalToken}` (`propKey` defaults to `'portalBootstrap'`, alongside `'bootstrapUrl'` and `'initialBootstrap'`) instead of returning raw JSON.
- `prefill(TablePrefill|Closure $prefill)` — binds route-level initial query/row/draft state (see [Pre-Filled Tables](05-actions-selection-and-prefill.md#pre-filled-tables-tableprefill)).

### Registered Endpoint Reference

Every mounted `Route::table('/orders', OrdersTable::class)` registers the following route names (prefixed by `tables.orders.` unless `.name()` is specified):

<details>
<summary>All root and scoped endpoints registered by PendingTableRoute</summary>

| Suffix | HTTP Method & URI | Notes |
| --- | --- | --- |
| `page` *(Mode B only)* | `GET {uri}` | `TablePageController` (Inertia page response) |
| `get` | `GET {uri}` (Mode A) or `GET {uri}/data` (Mode B) | `TableGetController` (throttled via `guardrails()->throttle()`) |
| `embed` | `GET {uri}/embed` | `TableEmbedController` (signed public read-only embeds) |
| `set` | `POST {uri}/set` | `TableSetController` (mutations, views, snapshots, brief copy audit, locks, reorder, summaries, comments: `create_comment` / `update_comment` / `delete_comment` / `resolve_comment` / `reopen_comment` / `mark_comments_read`) |
| `reveal` | `POST {uri}/reveal` | `TableRevealController@reveal` (break-glass PII unmasking with justification, step-up auth, quota & audit; `tabula.routing.reveal_throttle`; disabled via `withoutReveal()`) |
| `reveal.copy` | `POST {uri}/reveal/copy` | `TableRevealController@copy` (audited break-glass copy logging via `TableSensitiveValueCopied`; `tabula.routing.reveal_copy_throttle`; disabled via `withoutReveal()`) |
| `lock.release` | `POST {uri}/lock/release` | `TableLockController@release` (CSRF-stripped for `navigator.sendBeacon` + signed URL) |
| `action` | `POST {uri}/action` | `TableActionController@store` (row/bulk/table/detail/undo actions) |
| `action.preview` | `POST {uri}/action/preview` | `TableActionController@preview` (read-only bulk dry-run impact preview; `tabula.routing.action_preview_throttle`) |
| `action.modal` | `GET {uri}/action/{action}/modal` | `TableActionController@modalProps` |
| `action.status` | `GET {uri}/action/{batchId}` | `TableActionController@status` (queued bulk progress) |
| `export` | `POST {uri}/export` | `TableExportController@store` (`tabula.routing.export_throttle`) |
| `export.download` | `GET {uri}/export/{exportId}/download` | `TableExportController@download` (signed download) |
| `export.status` | `GET {uri}/export/{exportId}` | `TableExportController@status` |
| `export.approve` | `POST {uri}/export/{exportId}/approve` | `TableExportController@approve` (dual-control export approval) |
| `export.reject` | `POST {uri}/export/{exportId}/reject` | `TableExportController@reject` (dual-control export rejection) |
| `import.template` | `GET {uri}/import/template` | `TableImportController@template` |
| `import.preview` | `POST {uri}/import/preview` | `TableImportController@preview` |
| `import.errors` | `GET {uri}/import/{importId}/errors` | `TableImportController@errors` |
| `import` | `POST {uri}/import` | `TableImportController@store` |
| `import.status` | `GET {uri}/import/{importId}` | `TableImportController@status` |
| `filter.options` | `GET {uri}/filters/{filter}/options` | `TableFilterOptionsController` (`tabula.routing.filter_options_throttle`) |
| `row.details` | `GET {uri}/row/{rowKey}/details` | `TableRowDetailController` |
| `row.history` *(opt-in)* | `GET {uri}/row/{rowKey}/history` | `TableChangeHistoryController@index` (registered only when `hasChangeHistory()` is true or explicitly listed via `only(['history'])`; throttled via `tabula.routing.history_throttle`) |
| `row.history.snapshot` *(opt-in)* | `GET {uri}/row/{rowKey}/history/snapshot` | `TableChangeHistoryController@snapshot` (point-in-time diff against live row or another entry; throttled via `tabula.routing.history_throttle`) |
| `row.history.revert` *(opt-in)* | `POST {uri}/row/{rowKey}/history/revert` | `TableChangeHistoryController@revert` (single-field revert or snapshot restore with `Idempotency-Key`, `RowLockManager`, `_version`, and optional `ApprovalChain`; throttled via `tabula.routing.history_revert_throttle`) |
| `comments.index` | `GET {uri}/row/{rowKey}/comments` | `TableCommentsController@index` (registered only when `$config->hasComments()` and not excluded via `withoutComments()`; supports `column_key`, `status`, `cursor`, `limit`, `mark_read`) |
| `comments.mentions` | `GET {uri}/comments/mentions` | `TableCommentsController@mentions` (tenant-scoped `@mention` candidate search; throttled via `tabula.routing.comments_mentions_throttle`) |
| `tree.children` | `GET {uri}/tree/{rowKey}/children` | `TableTreeChildrenController` (lazy hierarchical branch loading for `TreeGridView`) |
| `attachment.index` *(opt-in)* | `GET {uri}/attachments/{rowKey}/{column}` | `TableAttachmentController@index` (registered only when `AttachmentCell`, `TableConfig::attachments()`, or `->withAttachments()` is active) |
| `attachment.preview` *(opt-in)* | `GET {uri}/attachments/{rowKey}/{column}/{attachmentId}/preview` | `TableAttachmentController@preview` (actor-bound temporary signed proxy / `Range` 206 streaming; `tabula.attachments.throttle_download`) |
| `attachment.download` *(opt-in)* | `GET {uri}/attachments/{rowKey}/{column}/{attachmentId}/download` | `TableAttachmentController@download` (signed download with `attachment` disposition + `sandbox` CSP; `tabula.attachments.throttle_download`) |
| `attachment.upload` *(opt-in)* | `POST {uri}/attachments/{rowKey}/{column}` | `TableAttachmentController@upload` (when upload enabled; `files[]` or `file`, `tabula.attachments.throttle_upload`) |
| `attachment.delete` *(opt-in)* | `DELETE {uri}/attachments/{rowKey}/{column}/{attachmentId}` | `TableAttachmentController@delete` (when delete enabled; `tabula.attachments.throttle_delete`) |
| `ai.query` | `POST {uri}/ai/query` | `TableAiController@query` (query proposals, column visibility/layout `ui_patch`, rule-based AI row pinning, AI row comparison, workflow `prefill`, multi-turn history, opt-in `rowDrillDown()` proposals, opt-in `chartComposer()` specs, and raw `prompt` or `{ template_id, template_params }`; throttled via `tabula.routing.ai_throttle` or `AiConfig::throttle()`) |
| `ai.chart_resolve` | `POST {uri}/ai/chart-resolve` | `TableAiController@resolveChart` (zero-LLM, zero daily AI quota; throttled via `guardrails()->throttle()`, `AiConfig::throttle()`, or `tabula.routing.ai_throttle`) |
| `ai.summarize` | `POST {uri}/ai/summarize` | `TableAiController@summarize` (throttled via `tabula.routing.ai_throttle` or `AiConfig::throttle()`; supports optional `prompt` or `{ template_id, template_params }`) |
| `ai.import_assist` | `POST {uri}/ai/import-assist` | `TableAiController@importAssist` (throttled via `tabula.routing.ai_throttle` or `AiConfig::throttle()`) |
| `ai.action.propose` | `POST {uri}/ai/action/propose` | `TableAiController@proposeAction` (throttled via `tabula.routing.ai_action_propose_throttle` or `AiConfig::throttle()`; requires `AiConfig::actions(true)` or `bulkActions(true)` plus at least one `aiCallable()` function action) |
| `ai.action.items` | `POST {uri}/ai/action/items` | `TableAiController@actionItems` (throttled via `tabula.routing.ai_action_items_throttle` or `AiConfig::throttle()`; paginated, searchable & zero-LLM refresh inspection for `tb_ai_act_` tokens) |
| `ai.batch_edits` | `POST {uri}/ai/batch-edits` | `TableAiController@batchEdits` (throttled via `tabula.routing.ai_throttle` or `AiConfig::throttle()`) |
| `ai.conditional_formatting` | `POST {uri}/ai/conditional-formatting` | `TableAiController@conditionalFormatting` (dual-gated on `FEAT-06` + `AiConfig::conditionalFormatting(true)`, throttled via `tabula.routing.ai_throttle` or `AiConfig::throttle()`) |
| `ai.formula` | `POST {uri}/ai/formula` | `TableAiController@formula` (dual-gated on formula config + `AiConfig::formulaColumns(true)`, throttled via `tabula.routing.ai_throttle` or `AiConfig::throttle()`) |
| `ai.saved_views` | `POST {uri}/ai/saved-views` | `TableAiController@savedViews` (throttled via `tabula.routing.ai_throttle` or `AiConfig::throttle()`) |
| `ai.quick_create` | `POST {uri}/ai/quick-create` | `TableAiController@quickCreate` (throttled via `tabula.routing.ai_throttle` or `AiConfig::throttle()`) |
| `ai.investigate` | `POST {uri}/ai/investigate` | `TableAiController@investigate` (throttled via `tabula.routing.ai_throttle` or `AiConfig::throttle()`) |
| `ai.what_if` | `POST {uri}/ai/what-if` | `TableAiController@whatIf` (opt-in via `AiConfig::whatIfSimulation()`; throttled via `tabula.routing.ai_throttle` or `AiConfig::throttle()`) |
| `ai.approval_triage` | `POST {uri}/ai/approval-triage` | `TableAiController@approvalTriage` (throttled via `AiConfig::throttle()`, `tabula.routing.ai_approval_triage_throttle`, or `tabula.routing.ai_throttle`) |
| `ai.diagnose` | `POST {uri}/ai/diagnose` | `TableAiController@diagnose` (throttled via `tabula.routing.ai_throttle` or `AiConfig::throttle()`) |
| `ai.prompts.index` | `GET {uri}/ai/prompts` | `TableAiController@listPrompts` (opt-in AI Prompt Library; disabled via `except(['ai.prompts'])` or `withoutAi()`) |
| `ai.prompts.store` | `POST {uri}/ai/prompts` | `TableAiController@storePrompt` (persists personal/team saved prompt templates when writable store is enabled) |
| `ai.prompts.update` | `PATCH {uri}/ai/prompts/{promptId}` | `TableAiController@updatePrompt` |
| `ai.prompts.destroy` | `DELETE {uri}/ai/prompts/{promptId}` | `TableAiController@destroyPrompt` |
| `frozen_snapshots.index` | `GET {uri}/frozen-snapshots` | `TableFrozenSnapshotController@index` (throttled via `tabula.routing.frozen_snapshot_read_throttle`; disabled via `withoutFrozenSnapshots()`) |
| `frozen_snapshots.store` | `POST {uri}/frozen-snapshots` | `TableFrozenSnapshotController@store` (`201` sync / `202` queued; `frozen_snapshot_capture_throttle`) |
| `frozen_snapshots.show` | `GET {uri}/frozen-snapshots/{snapshotId}` | `TableFrozenSnapshotController@show` (Archive Mode paginated query + verification; `frozen_snapshot_read_throttle`) |
| `frozen_snapshots.status` | `GET {uri}/frozen-snapshots/{snapshotId}/status` | `TableFrozenSnapshotController@status` (poll async capture job progress; `frozen_snapshot_read_throttle`) |
| `frozen_snapshots.sign_off` | `POST {uri}/frozen-snapshots/{snapshotId}/sign-off` | `TableFrozenSnapshotController@signOff` (HMAC attestation + quorum + maker-checker; `frozen_snapshot_capture_throttle`) |
| `frozen_snapshots.export` | `POST {uri}/frozen-snapshots/{snapshotId}/export` | `TableFrozenSnapshotController@export` (stream CSV/XLSX/PDF of verified snapshot; `export_throttle`) |
| `frozen_snapshots.diff` | `GET {uri}/frozen-snapshots/{snapshotId}/diff` | `TableFrozenSnapshotController@diff` (frozen-vs-live row & summary delta; `frozen_snapshot_read_throttle`) |
| `frozen_snapshots.destroy` | `DELETE {uri}/frozen-snapshots/{snapshotId}` | `TableFrozenSnapshotController@destroy` (`423 Locked` while under retention hold; `frozen_snapshot_capture_throttle`) |
| `feeds.index` *(opt-in)* | `GET {uri}/feeds` | `TableFeedController@index` (owner's live feed subscriptions; `tabula.routing.feeds_manage_throttle`; disabled via `withoutFeeds()`) |
| `feeds.store` *(opt-in)* | `POST {uri}/feeds` | `TableFeedController@store` (mints revocable `tb_fd_*` feed token once; `feeds_manage_throttle`) |
| `feeds.destroy` *(opt-in)* | `DELETE {uri}/feeds/{feedId}` | `TableFeedController@destroy` (revokes feed token; `feeds_manage_throttle`) |
| `feeds.show` *(opt-in)* | `GET {uri}/feeds/{feedToken}.{format}` | `TableFeedController@show` (stateless `.ics`/`.csv`/`.json` read-only delivery with canonical `ETag`/`304`; `feeds_read_throttle`; strips auth/session/CSRF middleware via `tabula.feeds.excluded_middleware`) |
| `portals.index` / `.store` / `.destroy` *(opt-in)* | `GET`/`POST {uri}/portals`, `DELETE {uri}/portals/{portalId}` | `TablePortalAdminController` (host-authenticated grant management gated by `PolicyResolver::authorizePartnerPortalManage()`; disabled via `withoutPortals()`) |
| `portal.*` *(opt-in)* | `GET {uri}/portal/{portalToken}` (+ `/otp/request`, `/otp/verify`, `/logout`, `/data`, `/set`, `/action`, `/action/{action}/modal`, `/row/{rowKey}/comments`, `/attachments/{rowKey}/{column}*`, `/export`) | `TablePortalController` (isolated external partner portal routes using `PartnerPortalGuard`, `tb_ps_*` HttpOnly cookies, `X-Tabula-Portal-Csrf`, and `portal_read_throttle` / `portal_write_throttle` / `portal_otp_throttle`; strips host auth/CSRF middleware via `tabula.partner_portals.excluded_middleware`) |
| `hygiene.index` *(opt-in)* | `GET {uri}/hygiene` | `TableHygieneController@index` (paginated hygiene issues + duplicate candidate clusters with row-level count isolation; `tabula.routing.hygiene_throttle`; disabled via `withoutHygiene()`) |
| `hygiene.scan` / `.scan.status` *(opt-in)* | `POST {uri}/hygiene/scan`, `GET {uri}/hygiene/scan/{scanId}` | `TableHygieneController@scan` / `@scanStatus` (sync or queued hygiene & duplicate scan; `hygiene_scan_throttle` / `hygiene_throttle`) |
| `hygiene.duplicates.dismiss` / `.restore` *(opt-in)* | `POST`/`DELETE {uri}/hygiene/duplicates/{clusterKey}/dismiss` | `TableHygieneController@dismissDuplicate` / `@restoreDuplicate` (`clusterKey` = 64-hex SHA-256) |
| `scoped.*` | `{uri}/scoped/{scope}/...` | `TableSubTableController` mirrors `get`, `set`, `reveal`, `reveal.copy`, `lock.release`, `tree.children`, `action`, `action.preview`, `action.modal`, `action.status`, `export*`, `import*`, `filter.options`, `row.details`, `row.history`, `row.history.snapshot`, `row.history.revert`, `comments.index`, `comments.mentions`, opt-in `attachment.*`, `ai.query`, `ai.chart_resolve`, `ai.summarize`, `ai.import_assist`, `ai.action.propose`, `ai.action.items`, `ai.batch_edits`, `ai.conditional_formatting`, `ai.formula`, `ai.saved_views`, `ai.quick_create`, `ai.investigate`, `ai.what_if`, `ai.approval_triage`, `ai.diagnose`, `ai.prompts.*`, `frozen_snapshots.*`, `hygiene.*` |

</details>

---

## Embedding in Inertia Controllers & Multiple Mounts

When an existing controller renders the page (Mode A API routes), hydrate the initial payload with `toInertiaProp($request)` or defer heavy analytics tables inside `toDeferredInertiaProp($request)`:

```php
use App\Tables\OrdersTable;
use App\Tables\PendingOrdersTable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

public function __invoke(Request $request, OrdersTable $orders, PendingOrdersTable $pending): Response
{
    return Inertia::render('Dashboard/Operations', [
        'ordersTable' => $orders
            ->forRoutePrefix('orders')
            ->withUrlPrefix('all')
            ->toInertiaProp($request),
        'pendingTable' => $pending
            ->withUrlPrefix('pending')
            ->toDeferredInertiaProp($request, group: 'tables'),
    ]);
}
```

If one `AbstractTable` class is mounted under more than one `Route::table()` prefix, `TableRouteRegistry` throws `Tabula\Exceptions\AmbiguousTableRouteException` listing every matching prefix unless you explicitly call `->forRoutePrefix('admin.orders')` (or configure `$config->routeNamePrefix('admin.orders')`). See [Multi-Table Pages & URL Namespacing](06-views-drivers-exports-and-imports.md#multi-table-namespacing--linked-tables) for coordinating shared search and linked selection.

---

## Reusable `TablePlugin`s & `Macroable`

Bundle shared columns, filters, actions, views, or config logic into reusable classes implementing `Tabula\Contracts\TablePlugin`:

```php
use Tabula\Plugins\SoftDeletesPlugin;
use Tabula\Plugins\TimestampsPlugin;

public function configure(TableConfig $config): void
{
    $config->use(
        new SoftDeletesPlugin(trashedFilter: true, rowActions: true, bulkActions: true),
        new TimestampsPlugin(created: true, updated: true, hiddenByDefault: true),
    );
}
```

Global plugins can also be registered once for every table in `config/tabula.php` under `'plugins' => [...]`. Additionally, `TableConfig`, `Column`, `Filter`, and `Action` all use Laravel's `Macroable` trait for app-level helper methods.

---

**Next:** [03 · Columns & Cell Components](03-columns-and-cell-components.md) · [Multi-Table Linking](06-views-drivers-exports-and-imports.md#multi-table-namespacing--linked-tables)

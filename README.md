# Tabula (`resurgencebird/tabulaplus`)

Backend-driven server tables for **Laravel**, **Inertia**, **Vue 3**, **TanStack Table v9**, and **Tailwind CSS v4**.

Define queries, authorization, columns, filters, search, row/bulk actions, inline cell editing, exports/imports, view modes, and initial pre-fill state once in PHP (`Tabula\AbstractTable`). Mount a complete endpoint surface with one `Route::table()` call, and render either the batteries-included `<DataTable>` component or your own custom markup via `@tabula/headless`.

---

## Philosophy & Architecture

- **PHP is the complete source of truth.** Schema, authorization, validation rules, SQL execution, optimistic locking (`_version`), HMAC-SIV row keys (`tb1_...`), and scope chains (`tb_sc_...`) live in PHP. The frontend renders strictly from the serialized `TableInitialPayload`.
- **Composer-only distribution.** Both PHP (`src/`) and Vue/TypeScript sources (`resources/js/`, `resources/css/`) ship inside the Composer package with **zero committed `dist/` bundles**. Your application's Vite build compiles and tree-shakes Tabula directly via `vite-plugin.mjs`, with **zero external npm icon or date-library dependencies**.
- **Octane-safe & stateless.** `AbstractTable` instances are immutable-cloned per request via `TableContext`; built-in drivers span URL, session, client storage, and tenant-scoped database persistence.

> **Full Documentation:** Browse the complete guide suite starting at [`docs/README.md`](docs/README.md).

---

## Package Features (`resurgencebird/tabulaplus`)

- **Core Engine & Routing:** `AbstractTable` lifecycle, single-line `Route::table()`, `TablePrefill` (including zero-SQL `withRows()`), `Eloquent`/`QueryBuilder`/`Collection` adapters, response caching, guardrails, idempotency, and 19 Artisan commands.
- **Columns & Cells:** 13 column types, 26 built-in cells (inline editors, `MaskedTextCell` reveals, `TruncatedTextCell`, `ApprovalStatusCell`, `AttachmentCell`), direct related-model saving, and custom consumer cells.
- **Filtering, Search, Sorting & Pagination:** 11 filters (`QueryBuilderFilter`, async/cascading, presets), structured search, multi-sort, 5 pagination modes (`Offset`, `Simple`, `Cursor`, `LoadMore`, `None` + virtualization), 4 count strategies, tabs, and summaries.
- **Actions, Selection & Quick Create:** 5 action primitives, ellipsis menus, cohort & pinned selection, queued bulk actions with dry-run previews, undoable results, Precognition validation, and inline `quickCreate()`.
- **Views, Power UX & Frontend:** 12 lazy view modes (Table, Grid, Kanban, Calendar, Timeline, TreeGrid, Pivot, Gantt, List, Map, SplitInbox, Custom), saved/preset/locked views, shareable snapshots, expandable drawers & sub-tables, batch cell editing, pinning, presence locks, `@tabula/headless`, Tailwind v4 tokens, dark/RTL/mobile/print modes, and component ejection.
- **Exports, Imports, Governance & Automation:** Streaming CSV & multi-sheet `.xlsx` exports/imports, export DLP governance/quotas/approvals, multi-stage maker-checker approvals, scheduled reports & threshold alerts, conditional formatting builder, custom fields, and AST/SQL formulas.
- **Audit, Collaboration & Ingestion:** Field-level change history & revert, signed immutable frozen snapshots, break-glass PII reveal, row/cell comments with `@mentions`, inline document attachments, period comparisons, saved import profiles & drop-in ingestion, and visual record merge/deduplication.
- **Schema-Constrained AI Suite:** NL querying & multi-turn refinement, confirmed actions, staged batch edits, conditional formatting, formulas, saved views, pre-fills, diagnostics, what-if simulation, chart composer, prompt library, voice/RTL support, token budgets, intent routing, and `tabula:ai-eval`.
- **Security & Testing:** Policy authorization with contextual guest/authenticated 403 messages (`Response::deny()` preserved), HMAC-SIV row keys, observability events, PHP fakes, and `@tabula/testing` Vitest helpers.

---

## Stack Compatibility

| Layer | Requirement | Notes |
| --- | --- | --- |
| PHP | `^8.3` | Strict types, readonly DTOs, backed enums |
| Laravel | `^12.0 \| ^13.0` | `illuminate/*` ^12.0 or ^13.0 |
| Inertia | `^2.0 \| ^3.0` | `inertiajs/inertia-laravel` & `@inertiajs/vue3` (required for `withPage()` / Inertia transport) |
| Vue | `^3.5` | `<script setup lang="ts">`, Vue 3.5+ |
| TanStack Table | `@tanstack/vue-table` `^9.3` | Modular v9 `tableFeatures()` & `useTable()` |
| TanStack Query *(optional)* | `@tanstack/vue-query` `^5.108` | Required only when using the default `tanstack-query` transport |
| Tailwind CSS | `v4` (`@tailwindcss/vite`) | CSS-first `@import`, `@source`, `@theme`, `@variant dark` |
| XLSX Exports & Lookup Templates *(optional)* | `openspout/openspout` `^4.0 \| ^5.0` | Enables multi-sheet `.xlsx` exports and `.xlsx` import templates with `Ref_*` lookup worksheets & dropdowns |

---

## Installing from GitHub

`resurgencebird/tabulaplus` is hosted on GitHub (`https://github.com/phoenixpev/tabulaplus.git`, default branch `master`).

### 1. Add the VCS repository and require `^0.1.0`

Requiring `"resurgencebird/tabulaplus": "^0.1.0"` installs the tagged `v0.1.0` release (and compatible `0.1.x` patch updates) while keeping `"minimum-stability": "stable"` and `"prefer-stable": true` in `composer.json` (use `"dev-master"` instead to track unreleased commits on `master`):

```json
{
    "repositories": [
        {
            "type": "vcs",
            "url": "https://github.com/phoenixpev/tabulaplus.git"
        }
    ],
    "require": {
        "resurgencebird/tabulaplus": "^0.1.0"
    },
    "minimum-stability": "stable",
    "prefer-stable": true
}
```

```bash
composer require "resurgencebird/tabulaplus:^0.1.0"
```

### 2. Run the installer & install frontend peers

Install `vue` before `@tanstack/vue-query` in two commands so npm avoids an `ERESOLVE` conflict from `@tanstack/vue-query`'s optional Vue 2 peer (`@vue/composition-api`) without needing `--legacy-peer-deps`:

```bash
npm install vue @inertiajs/vue3 @tanstack/vue-table
npm install @tanstack/vue-query
php artisan tabula:install --patch
```

> On a fresh Laravel app without Inertia, Vue, or TypeScript configured yet, also run `composer require inertiajs/inertia-laravel` and `npm install -D @vitejs/plugin-vue @inertiajs/vite typescript vue-tsc`.

### 3. Wire Vite & Tailwind CSS v4 (if skipping `--patch`)

**`vite.config.ts`:**

```ts
import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'
import inertia from '@inertiajs/vite'
import tailwindcss from '@tailwindcss/vite'
import laravel from 'laravel-vite-plugin'
import tabula from './vendor/resurgencebird/tabulaplus/resources/js/vite-plugin.mjs'

export default defineConfig({
    plugins: [
        laravel({ input: ['resources/css/app.css', 'resources/js/app.ts'], refresh: true }),
        vue(),
        inertia(),
        tailwindcss(),
        tabula(),
    ],
})
```

> `inertia()` from `@inertiajs/vite` is required when `resources/js/app.ts` uses Inertia v3 (`createInertiaApp({ pages: './Pages', ... })`) so `vite build` bundles `resources/js/Pages/**/*.vue` into `public/build/manifest.json`. Inertia v2 apps use `resolvePageComponent` instead of `@inertiajs/vite`.

**`resources/css/app.css`:**

```css
@import "tailwindcss";
@import "../../vendor/resurgencebird/tabulaplus/resources/css/tabula.css";
```

See [Installation & Setup](docs/guide/01-installation-and-setup.md) for SSH repository configuration, full peer-dependency combinations (`@inertiajs/vue3`, `openspout/openspout`), `tsconfig.json`, `TabulaPlugin` options (`resources/js/app.ts`), custom `vendor-dir`, and multi-stage Docker builds.

---

## Visual Examples & Minimal Snippets

### 1. Minimal Server Table (5-Minute Quick Start)

Define your query, pagination, search, columns, and filters in one `AbstractTable`, register its endpoints with `Route::table()`, and drop `<DataTable>` into your Inertia page.

**`app/Tables/OrdersTable.php`:**

```php
<?php

declare(strict_types=1);

namespace App\Tables;

use App\Enums\OrderStatus;
use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Columns\BadgeColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\EnumCell;
use Tabula\Enums\DatePreset;
use Tabula\Enums\NullsPosition;
use Tabula\Enums\PaginationMode;
use Tabula\Enums\TransportMode;
use Tabula\Filters\DateRangeFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Search\SearchConfig;
use Tabula\TableConfig;

final class OrdersTable extends AbstractTable
{
    public function authorize(Request $request): bool
    {
        return $request->user() !== null;
    }

    public function query(): Builder
    {
        return Order::query()->with(['customer']);
    }

    public function configure(TableConfig $config): void
    {
        $config
            ->paginationMode(PaginationMode::Offset)
            ->transport(TransportMode::TanStackQuery)
            ->inertiaPropName('ordersTable')
            ->allowMultiSort(true, maxColumns: 3)
            ->perPageOptions([10, 25, 50])
            ->defaultPerPage(10);
    }

    public function search(): ?SearchConfig
    {
        return SearchConfig::make()
            ->columns(['order_number', 'customer_name', 'customer_email'])
            ->placeholder('Search order #, customer, or email...');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #')->sortable()->searchable()->monospace(),
            TextColumn::make('customer_name', 'Customer')->sortable()->searchable(),
            BadgeColumn::make('status', 'Status')
                ->sortable()
                ->component(EnumCell::make()->enum(OrderStatus::class)->colors([
                    'pending' => 'warning',
                    'processing' => 'info',
                    'completed' => 'success',
                    'cancelled' => 'danger',
                ])),
            MoneyColumn::make('amount_cents', 'Amount')->sortable()->alignRight()->currencyColumn('currency')->inCents(),
            DateColumn::make('shipped_at', 'Shipped')->sortable()->nulls(NullsPosition::Last)->unindexedOk(),
            DateColumn::make('ordered_at', 'Ordered')->sortable()->defaultSort('desc'),
        ];
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('status', 'Status')->options(OrderStatus::options()),
            DateRangeFilter::make('ordered_at', 'Order Date')->withPresets([
                DatePreset::Last7Days,
                DatePreset::Last30Days,
                DatePreset::ThisMonth,
                DatePreset::YearToDate,
            ]),
        ];
    }
}
```

**`routes/web.php`:**

```php
use App\Tables\OrdersTable;
use Illuminate\Support\Facades\Route;

Route::table('/orders', OrdersTable::class)
    ->name('orders')
    ->withPage('Orders/Index');
```

**`resources/js/Pages/Orders/Index.vue`:**

```vue
<script setup lang="ts">
import { DataTable, type TableInitialPayload } from '@tabula'

const props = defineProps<{ ordersTable: TableInitialPayload }>()
</script>

<template>
    <DataTable :initial="props.ordersTable" />
</template>
```

![Core Orders Table](docs/images/orders-table.png)

> Dive deeper: [Defining Tables & Routing](docs/guide/02-defining-tables-and-routing.md) · [Filtering, Searching, Sorting & Pagination](docs/guide/04-filtering-searching-sorting-pagination.md).

---

### 2. Editable Cells, Related-Model Editing & `TruncatedTextCell` `'i'` Info Button

Tabula includes **26 built-in `CellComponent` classes** covering display cells, multi-stage approval status badges (`ApprovalStatusCell`), server-masked secrets (`MaskedTextCell`), inline document/attachment previews & drag-and-drop row uploads (`AttachmentCell` / `AttachmentColumn`), inline editors with optimistic `_version` concurrency, direct related-model saving (`allowRelationSave()`), truncated text with circular `'i'` overlay controls (`FullTextDisplay::Hover`, `Popover`, or `Modal`), and consumer-defined cells (`make:table-component`).

```php
use App\Tables\Components\QuantityStepperCell;
use Illuminate\Http\Request;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\AvatarCell;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\Cells\TruncatedTextCell;
use Tabula\Enums\FullTextDisplay;

public function columns(): array
{
    $canMutate = static fn (Request $request): bool => $request->user()?->can('update', Order::class) === true;

    return [
        // Custom interactive cell component (`demo:quantity-stepper` / `app:quantity-stepper`)
        NumberColumn::make('items_count', 'Qty Stepper')
            ->component(
                QuantityStepperCell::make()
                    ->min(1)
                    ->max(999)
                    ->authorize($canMutate)
                    ->saveUsing(fn (Order $order, int $next) => $order->forceFill(['items_count' => $next])->save()),
            ),

        // Server-masked secret: raw text is never serialized until authorized reveal (or use ->breakGlassReveal(...) for audited justification + TTL)
        TextColumn::make('tax_id', 'Customer Tax ID')
            ->attribute('customer.tax_id')
            ->with(['customer'])
            ->component(
                MaskedTextCell::make()
                    ->monospace()
                    ->revealable(authorize: $canMutate, autoHideSeconds: 15, auditEvent: true),
            ),

        TextColumn::make('customer_avatar', 'Customer')
            ->attribute('customer.name')
            ->with(['customer'])
            ->component(AvatarCell::make()->image('customer.avatar_url')->subtitle('customer.company')->size('sm')),

        // Truncated text with circular 'i' info button (Hover, Popover, or Modal)
        TextColumn::make('contract_terms', 'Terms')
            ->component(
                TruncatedTextCell::make()
                    ->maxLength(28)
                    ->infoButton(true)
                    ->showFullTextIn(FullTextDisplay::Modal)
                    ->modalTitle('Full Order Details'),
            ),

        // Direct related-model inline editing on customer.company
        TextColumn::make('customer_company', 'Customer Company')
            ->attribute('customer.company')
            ->with(['customer'])
            ->component(
                EditableTextCell::make()
                    ->allowRelationSave()
                    ->authorize($canMutate)
                    ->rules(['required', 'string', 'max:120']),
            ),
    ];
}
```

![Cell Components Catalog](docs/images/cell-components.png)

> Dive deeper: [Columns & Cell Components](docs/guide/03-columns-and-cell-components.md).

---

### 3. Ellipsis (`⋯`) Row Actions, Cohort Selection & Auto-Pinned Selected Rows

Group secondary row actions under `ActionGroup::ellipsis()`, enforce homogeneous bulk selection cohorts (`matchSelectedBy()`), keep selected rows pinned across pagination (`pinSelectedRows()`), return undoable `ActionResult::undoable()` responses, and add inline creation with `quickCreate()`.

```php
use Tabula\Actions\ActionContext;
use Tabula\Actions\ActionField;
use Tabula\Actions\ActionGroup;
use Tabula\Actions\ActionResult;
use Tabula\Actions\BulkAction;
use Tabula\Actions\DeleteAction;
use Tabula\Actions\EditAction;
use Tabula\Actions\FrontendAction;
use Tabula\Actions\QuickCreateConfig;
use Tabula\Actions\QuickCreateField;
use Tabula\Actions\SelectionConfig;
use Tabula\Enums\ExecutionMode;
use Tabula\Enums\QuickCreatePosition;
use Tabula\Summaries\Sum;
use Tabula\TableConfig;

public function configure(TableConfig $config): void
{
    $config->selection(static function (SelectionConfig $selection): void {
        $selection
            ->selectableWhen(fn (Order $order): bool => $order->status !== OrderStatus::Cancelled, 'Cancelled orders cannot be selected.')
            ->matchSelectedBy(['status', 'currency'], 'Selected orders must share the same status and currency.')
            ->allowSelectAllMatching(true)
            ->pinSelectedRows(true);
    })->selectionSummaries([
        'amount_cents' => Sum::make()->groupByCurrency(),
    ]);
}

public function rowActions(): array
{
    return [
        EditAction::make()->fields([ActionField::text('customer_name', 'Customer Name')->required()]),
        ActionGroup::ellipsis('more', [
            FrontendAction::make('copy_order', 'Copy Order #')->copy(fn (Order $order) => $order->order_number),
            DeleteAction::make()->undoable(true, ttlSeconds: 30),
        ]),
    ];
}

public function bulkActions(): array
{
    return [
        BulkAction::make('expedite', 'Expedite Cohort')
            ->mode(ExecutionMode::Auto)
            ->queueThreshold(25)
            ->handle(function ($rows, array $input, $request, ActionContext $context): ActionResult {
                // ...update selected cohort...
                return ActionResult::success("Expedited {$rows->count()} order(s).")
                    ->clearSelection()
                    ->refreshTable()
                    ->undoable('Revert Expedite', 60, 'revert_expedite', [
                        'keys' => $rows->map(fn (Order $row) => $context->encodeRowKey($row))->all(),
                    ]);
            })
            ->undo('revert_expedite', fn (array $payload, $req, ActionContext $ctx) => ActionResult::success('Reverted.')),
    ];
}

public function quickCreate(): ?QuickCreateConfig
{
    return QuickCreateConfig::make()
        ->position(QuickCreatePosition::Bottom)
        ->triggerLabel('Quick add order')
        ->fields([
            QuickCreateField::text('customer_name', 'Customer')->required(),
            QuickCreateField::money('amount_cents', 'Amount (cents)')->default(15000)->required(),
        ])
        ->createUsing(fn (array $input): Order => Order::query()->create($input));
}
```

![Actions & Cohort Bulk Selection](docs/images/actions-bulk.png)

> Dive deeper: [Actions, Bulk Selection, Quick Create & TablePrefill](docs/guide/05-actions-selection-and-prefill.md).

---

### 4. Pre-Filled Tables on Load (`TablePrefill`)

Pre-populate tabs, filters, sort order, pre-selected cohort rows, quick-create form defaults, staged batch cell edits, or zero-SQL pre-loaded rows (`withRows()`) directly from a route or table method. Make sure your `AbstractTable` declares every tab, filter, selection, quick-create field, and editable cell referenced by your `TablePrefill`:

```php
// app/Tables/PrefillOrdersTable.php
public function configure(TableConfig $config): void
{
    $config
        ->allowBatchCellEditing(true)
        ->selection(fn (SelectionConfig $s) => $s->matchSelectedBy(['status']))
        ->selectionSummaries(['amount_cents' => Sum::make()->groupByCurrency()]);
}

public function tabs(): array
{
    return [
        TableTab::make('all', 'All Orders')->default()->withCounts(),
        TableTab::make('pending', 'Pending')->matchesValue('status', OrderStatus::Pending)->withCounts(),
    ];
}

public function columns(): array
{
    return [
        TextColumn::make('order_number', 'Order #')->sortable(),
        MoneyColumn::make('amount_cents', 'Amount')->sortable()->currencyColumn('currency')->inCents(),
        TextColumn::make('notes', 'Notes')->component(EditableTextCell::make()->nullable()),
        BooleanColumn::make('is_priority', 'Priority')->component(ToggleCell::make()->saveUsing(function (Order $order, bool $enabled): void {
            $order->forceFill(['metadata->priority_tier' => $enabled ? 'vip' : 'standard'])->save();
        })),
    ];
}

public function filters(): array
{
    return [
        SelectFilter::make('status', 'Status')->options(OrderStatus::options()),
    ];
}

public function quickCreate(): ?QuickCreateConfig
{
    return QuickCreateConfig::make()
        ->fields([
            QuickCreateField::text('customer_name', 'Customer Name')->required(),
            QuickCreateField::text('customer_email', 'Customer Email')->required(),
            QuickCreateField::money('amount_cents', 'Amount (cents)')->default(15000)->required(),
        ])
        ->createUsing(fn (array $input): Order => Order::query()->create($input));
}
```

```php
// routes/web.php
use App\Models\Order;
use App\Tables\PrefillOrdersTable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tabula\Query\TablePrefill;

Route::table('/orders/triage', PrefillOrdersTable::class)
    ->name('orders.triage')
    ->withPage('Orders/Triage')
    ->prefill(static function (Request $request): TablePrefill {
        $pending = Order::query()
            ->where('status', 'pending')
            ->orderByDesc('amount_cents')
            ->limit(2)
            ->get();

        return TablePrefill::make()
            ->withTab('pending')
            ->withFilters(['status' => 'pending'])
            ->withSort([['column' => 'amount_cents', 'direction' => 'desc']])
            ->withSelectedRows($pending)
            ->withQuickCreateValues([
                'customer_name' => 'Prefilled Acme Corp',
                'customer_email' => 'ops@acme.test',
                'amount_cents' => 25000,
            ])
            ->withDraftEdits([
                [
                    'row' => $pending->first(),
                    'column' => 'notes',
                    'interaction' => 'update',
                    'value' => 'Prefilled review: priority dispatch requested.',
                ],
            ]);
    });
```

![Pre-Filled Tables](docs/images/prefill-table.png)

> Dive deeper: [TablePrefill Reference & Zero-SQL `withRows()`](docs/guide/05-actions-selection-and-prefill.md#pre-filled-tables-tableprefill).

---

### 5. Lazy View Modes (Kanban, Grid & Date-Paginated Calendar)

Add alternative view modes via `viewModes()` (or hierarchical trees via `$config->tree(...)` / `TreeGridView::make()`). Tabula lazy-loads every view mode chunk via `defineAsyncComponent`, sorts `CalendarView` and `TimelineView` records chronologically (`compareRowsChronologically`), and drives calendar/timeline windows through timezone-aware server `meta.date_window` pagination:

```php
use App\Enums\OrderStatus;
use App\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Tabula\Components\ComponentInteractionResult;
use Tabula\Enums\Aggregate;
use Tabula\Enums\DateBucket;
use Tabula\Views\Modes\CalendarView;
use Tabula\Views\Modes\GridView;
use Tabula\Views\Modes\KanbanView;
use Tabula\Views\Modes\TableView;
use Tabula\Views\Modes\TimelineView;

public function viewModes(): array
{
    return [
        TableView::make()->default(),

        GridView::make()
            ->columns(sm: 1, md: 2, lg: 3)
            ->titleColumn('order_number')
            ->subtitleColumn('customer_name')
            ->badgeColumn('status')
            ->coverColumn('cover_url')
            ->metaColumns(['amount_cents', 'category', 'ordered_at']),

        KanbanView::make()
            ->groupBy('status', OrderStatus::class)
            ->cardTitle('order_number')
            ->cardSubtitle('customer_name')
            ->cardMeta(['amount_cents', 'priority_tier'])
            ->subtotal('amount_cents', Aggregate::Sum)
            // Omit authorizeMove() when $config->usePolicy(...) is enabled to defer automatically to 'update'.
            ->authorizeMove(fn (Order $order, Request $request): bool => $request->user()?->can('update', $order) ?? false)
            ->onMove(function (Order $order, string $targetStatus): ComponentInteractionResult {
                $status = OrderStatus::tryFrom($targetStatus);
                if ($status === null) {
                    return ComponentInteractionResult::none()->status('warning')->message('Invalid status.');
                }
                $order->forceFill(['status' => $status])->save();

                return ComponentInteractionResult::updated($order->fresh())->message("Moved to {$status->label()}.");
            }),

        CalendarView::make()
            ->dateColumn('ordered_at')
            ->endDateColumn('shipped_at')
            ->titleColumn('order_number')
            ->toneColumn('status')
            ->defaultGranularity('month')
            // Omit authorizeReschedule() when $config->usePolicy(...) is enabled to defer automatically to 'update'.
            ->authorizeReschedule(fn (Order $order, Request $request): bool => $request->user()?->can('update', $order) ?? false)
            ->onReschedule(function (Order $order, CarbonImmutable $start): ComponentInteractionResult {
                $order->forceFill(['ordered_at' => $start])->save();

                return ComponentInteractionResult::updated($order->fresh());
            }),

        TimelineView::make()
            ->startDateColumn('ordered_at')
            ->endDateColumn('shipped_at')
            ->titleColumn('order_number')
            ->groupBucket(DateBucket::Day),
    ];
}
```

| Calendar View (Date-Paginated) | Kanban View (Subtotals & Drag-Move) |
| --- | --- |
| ![Calendar View](docs/images/view-modes-calendar.png) | ![Kanban View](docs/images/view-modes-kanban.png) |

![Grid View](docs/images/view-modes-grid.png)

> Dive deeper: [Row Details, View Modes & Power UX](docs/guide/07-details-view-modes-and-power-ux.md).

---

### 6. Pure Headless Mode (`@tabula/headless`)

Need full control over every DOM node and CSS utility? Import `useServerTable()` and headless formatting utilities from `@tabula/headless` without loading `<DataTable>` or any built-in styled component:

```vue
<script setup lang="ts">
import {
    formatDate,
    formatMoney,
    useServerTable,
    type TableInitialPayload,
} from '@tabula/headless'

const props = defineProps<{ headlessOrdersTable: TableInitialPayload }>()

const {
    rows,
    meta,
    schema,
    queryState,
    searchInput,
    isFetching,
    setSearch,
    setFilter,
    toggleSort,
    nextPage,
    previousPage,
} = useServerTable(() => props.headlessOrdersTable)
</script>

<template>
    <input
        type="search"
        :value="searchInput"
        placeholder="Search orders..."
        @input="setSearch(($event.target as HTMLInputElement).value)"
    />

    <table>
        <thead>
            <tr>
                <th v-for="col in schema.columns" :key="col.key" @click="col.sortable && toggleSort(col.key)">
                    {{ col.label }}
                </th>
            </tr>
        </thead>
        <tbody>
            <tr v-for="row in rows" :key="row._key">
                <td>{{ row.cells.order_number }}</td>
                <td>{{ row.cells.customer_name }}</td>
                <td>{{ formatMoney(row.cells.amount_cents, String(row.meta.currency ?? 'USD'), { locale: schema.locale }) }}</td>
                <td>{{ formatDate(row.cells.ordered_at, { locale: schema.locale, timezone: schema.timezone }) }}</td>
            </tr>
        </tbody>
    </table>

    <button :disabled="!meta.has_previous" @click="previousPage()">Previous</button>
    <button :disabled="!meta.has_more" @click="nextPage()">Next</button>
</template>
```

![Headless Table](docs/images/headless-table.png)

> Dive deeper: [Frontend Architecture, Transports, Headless & Theming](docs/guide/08-frontend-transports-and-theming.md).

---

## Documentation Index

| Guide | Covers |
| --- | --- |
| [Docs Home](docs/README.md) | Learning graph and one-home-per-fact topic map |
| [01 · Installation & Setup](docs/guide/01-installation-and-setup.md) | GitHub VCS install, Vite plugin, `tsconfig.json`, Tailwind v4, `TabulaPlugin`, `tabula:install`, Docker multi-stage builds |
| [02 · Defining Tables & Routing](docs/guide/02-defining-tables-and-routing.md) | `AbstractTable` lifecycle & Octane safety, `TableConfig` (`withoutPagination()`, `virtualize()`, `maxPerPage()`, `topScrollbar()`, `maxHeight()`, `frozenSnapshots()`, `comments()`, `attachments()`, `maxGroupLevels()`, `fx()`, `feeds()`, `partnerPortal()`, `allowSpreadsheetEditing()`), `Route::table()` Mode A/B (`withPortalPage()`, `withoutReveal()`, `withoutComments()`, `withoutFrozenSnapshots()`, `withAttachments()`, `withoutAttachments()`, `withoutFeeds()`, `withoutPortals()`, `withoutHygiene()`, `comments.*`, `/frozen-snapshots*`, opt-in `attachment.*`, `/feeds*`, `/portals*`, `/portal/*`, `/hygiene*`), Inertia embedding, plugins |
| [03 · Columns & Cell Components](docs/guide/03-columns-and-cell-components.md) | 13 Column types (`withMorph`, `exportHierarchy`, `FormulaColumn`, `AttachmentColumn`), `CustomFieldsPlugin` (JSON & EAV), `ColumnGroup`/`ColumnSet`/`AutoColumns`, 26 `CellComponent`s (`ApprovalStatusCell`, `AttachmentCell`, `SelectCell::multiple()`, `optionsForRow`), `TruncatedTextCell`, `MaskedTextCell` (`revealable()`, `breakGlassReveal()`), relation editing (`saveRelation`, `createIfMissing`, `saveForeignKey`, `syncRelation`, `syncNestedRelation`, `saveMorphRelation`), `ComponentInteraction`, custom cells |
| [04 · Filtering, Searching, Sorting & Pagination](docs/guide/04-filtering-searching-sorting-pagination.md) | 11 Filters (`ApprovalFilter`, `CommentsFilter`), async & cascading filters, `FilterLayout`, `FilterPreset`, structured search, multi-sort, 5 `PaginationMode`s (`None` + chunked `virtualize()`), 4 `CountStrategy` modes, tabs, `summarize()` |
| [05 · Actions, Selection & Prefill](docs/guide/05-actions-selection-and-prefill.md) | 5 action primitives, `ActionGroup::ellipsis()`, 20+ presets (`ClipboardAction::text()`, `Action::aiCallable()` double opt-in, `MergeRecordsAction` with `MergeField` / `MergeRelationImpact` / `tb_mrg_` tokens), `ApprovalChain`/`MakerCheckerGuard`, `ApprovalSubmissionDriver`, `ApprovalPlugin`, bulk partial failures, connection-aware transactions, `SelectionConfig`, queued bulk + drift guards, dry-run impact previews (`BulkAction::dryRun()` / `tb_dr_` drift tokens), Precognition, undo, `quickCreate()`, `TablePrefill` |
| [06 · Views, Drivers, Exports & Imports](docs/guide/06-views-drivers-exports-and-imports.md) | `config/tabula.php` (`tabula.imports.profiles.*`, `tabula.imports.transforms.*`, `tabula.imports.ingestion.*`, `tabula.frozen_snapshots.*`, `tabula.attachments.*`, `tabula.ai.*`, `tabula.ai.token_budgets.*`, `tabula.approvals.*`, `tabula.change_history.*`, `tabula.comments.*`, `tabula.custom_fields.*`, `tabula.formulas.*`, `tabula.grouping.*`, `tabula.pivot.*`, `tabula.fx.*`, `tabula.datasources.*`, `tabula.feeds.*`, `tabula.partner_portals.*`, `tabula.row_triggers.*`, `tabula.hygiene.*`), `PreferenceStore`, `StateStore`, `ApprovalStore`, `ChangeHistoryDriver`, `CommentStore`, `FrozenSnapshotStore`, `AttachmentProvider` & `AttachmentScanner` drivers, guest safeguards, Preset/Saved/Locked views, `ColumnPreferences::reconcile()`, `ShareableSnapshot` (`views_bar` / `ai_brief`), immutable period-close `FrozenSnapshotConfig` archives (HKDF signing, quorum sign-offs, retention holds, verified exports & live diff), multi-table linking, CSV/XLSX export (with optional conditional formatting styles), branded PDF reports (`PdfExportDriver`: `pure_php`, `dompdf`, `gotenberg`), enterprise delivery channels (`slack`, `teams`, `webhook`, `storage_drop`) + `XlsxLookupSheet` & `XlsxMultiSelectMode` (`Slots`, `ChildSheet`, `Matrix`), `ExportGovernanceConfig` (DLP redaction, quotas, approvals, audit ledger), self-service `ScheduledReportConfig` & `AlertConfig`, relational import, saved import mapping profiles, safe cell transforms, dry-run match modes, and automated drop-in ingestion (`ImportIngestionConfig`) |
| [07 · Details, View Modes & Power UX](docs/guide/07-details-view-modes-and-power-ux.md) | `ExpandableRow` (`approvalTrail()`, `changeHistory()`) & `tb_sc_` sub-tables, all 12 view modes (`TreeGridView` tree-grid, rollups & reparenting, `PivotView` cross-tab matrix, `GanttView` resource planning, chronological/date-window & `GridView::itemsPerRow()` pagination), multi-level `RowGroup` grouping, click-to-cross-filter charts, period-over-period comparisons (`periodComparison()` / `PeriodComparisonConfig`), batch editing & spreadsheet UX (`allowSpreadsheetEditing()`), pinning, locks, Echo, contextual row & cell comments (`TableConfig::comments()` / `@mentions` / resolution), conditional formatting rules (`allowConditionalFormatting()`), v2 extensions (`TableConfig::changeHistory()` field-level audit/diff/revert, `TableConfig::ai()` schema-constrained AI assistant for query, multi-turn refinement, view-mode & date-window navigation, column visibility/layout `ui_patch` presets, rule-based `pinRows()`, `compareRows()`, confirmed row/bulk actions via `TableAiActionDriver`, batch cell edit staging via `TableAiBatchEditDriver`, conditional formatting via `ConditionalFormattingAiDriver`, safe formula columns via `TableAiFormulaDriver`, summary, import assist, saved views, quick-create pre-fill, export/schedule/alert pre-fills, multi-language/RTL replies, `outlierInvestigation()`, read-only `whatIfSimulation()`, `rowDrillDown()`, approval queue triage, self-service `diagnostics()`, opt-in `chartComposer()`, copyable executive briefs, optional browser voice input, opt-in AI Prompt Library, opt-in `GeminiAiDriver` defaulting to `gemini-3.5-flash-lite`, & opt-in `AiTokenBudgetConfig`) |
| [08 · Frontend, Transports & Theming](docs/guide/08-frontend-transports-and-theming.md) | `TableHttpClient`, transports, `@tabula/headless` (`virtualWindow`/`scrollToRow`/`remeasure`, `canComparePeriods`/`setComparisonMode` & sparkline helpers, `useChangeHistory`, `useTableAttachments`, `useTableAutomations`, `useTableFeeds`, `useTableMerge`, `useFrozenSnapshots`, `useTableComments`, `useTableAi` supporting saved views, quick-create, workflow pre-fills, view navigation, multi-turn, multi-language/RTL, outliers, what-if & `AiBudgetExceededInfo`, `useAiVoiceInput`, `aiBriefFormatter`), `<DataTable>` props/slots/events (`skeletonRows`/`topScrollbar`/`maxHeight`, `#action-dry-run-preview`, `#record-merge-modal`, `#ai-bar`, `#ai-diagnostics`, `#ai-summary`, `#ai-action-confirm-modal`, `#ai-formatting-prompt`, `#ai-formatting-preview`, `#formatting-modal`, `#ai-saved-view`, `#ai-what-if`), lazy `<TablePivotView>`, `<TableCurrencyControl>`, `<TableGroupByControl>`, `<TablePortalShell>`, `<TableFindReplaceBar>`, `<TableHygieneDrawer>`, `<TableDuplicateClustersPanel>`, `<TableComparisonControl>`, `<TableVarianceBadge>`, `<TableComparisonSparkline>`, `<AttachmentCell>`, `<TableDocumentPreviewDrawer>`, `<TableChangeHistoryDrawer>`, `<TableChangeHistoryPanel>`, `<TableCommentsDrawer>`, `<TableCellCommentPopover>`, `<TableMentionTextarea>`, `<TableScheduleModal>`, `<TableAlertsModal>`, `<TableFormattingRulesModal>`, `<TableFormulaBuilderModal>`, `<TableApprovalTrail>`, `<TableBulkPartialFailureNotice>`, `<TableActionDryRunPreview>`, `<TableRecordMergeModal>`, `<TableFrozenSnapshotBanner>`, `<TableFrozenSnapshotsModal>`, `<TableFrozenSnapshotDiffModal>`, `<TableAiRowPinPreview>`, `<TableAiComparePreview>`, `<TableCompareRowsModal>`, `<TableAiActionConfirmModal>`, `<TableAiBatchEditReview>`, `<TableAiFormattingPrompt>`, `<TableAiFormattingPreviewBanner>`, `<TableAiFormulaPrompt>`, `<TableAiFormulaModal>`, `<TableAiSavedViewPreview>`, `<TableAiQuickCreatePopover>`, `<TableAiOutlierCards>`, `<TableAiWhatIfDrawer>`, `<TableAiRowDrillDownPreview>`, `<TableAiDiagnosticsPanel>`, `<TableAiApprovalTriagePanel>`, `<TableAiChartPreview>`, `<TableChartRenderer>`, `<TableAiPromptLibraryPopover>`, & `<TableAiPromptParamForm>`, infinite scroll, scaled virtualization, multi-pinning, IME guard, `data-tabula-*` hooks (including comparison, attachment drop/drawer, change-history, frozen archive, comments, merge wizard, AI thread & RTL/BiDi hooks), `@theme` tokens, themes, dark/RTL/mobile/print, ejection |
| [09 · Security, DataSources, CLI & Testing](docs/guide/09-security-datasources-cli-and-testing.md) | Policies (`revealMaskedValue`, `viewComments`/`createComment`/`moderateComment`/`resolveComment`), `CommentColumnGuard`, `tb1_` HMAC-SIV keys, break-glass PII unmasking (justification, TTL, step-up auth, quotas & audit ledger), `OutboundUrlGuard` SSRF protection, idempotency & file hashing, `TableGuardrails`, attachment security (`finfo` MIME sniffing, ZIP/pixel bombs, active-content CSP, signed proxy URLs, `423` locks), AI privacy/validation, frozen snapshot tamper/PII isolation, pre-fill safety gates & metering/budget events, observability/Pulse (`TableAttachment*`, `TableRecordsMerged`, `TableRecordMergeApprovalRequested`), `DataSource` adapters (`PaginationMode::None` & virtualized slices, `HttpApiDataSource`, `WarehouseHttpDataSource`), all 19 Artisan commands (`tabula:generate`, `make:table --table=`, `tabula:run-alerts`, `tabula:approvals:check-sla`, `tabula:run-import-ingestion`, `tabula:run-triggers`, `tabula:scan-hygiene`, `tabula:ai-eval`, `tabula:prune`), PHP (`Tabula::fakeChangeHistory()`, `Tabula::fakeAttachments()`, `Tabula::fakeAttachmentScanner()`, `Tabula::fakeAi()`, `Tabula::fakeAiPromptLibrary()`, `Tabula::fakeAiTokenBudgetStore()`, `Tabula::fakeFrozenSnapshots()`, `Tabula::fakeComments()`, `Tabula::fakeImportProfiles()`, `Tabula::fakeFx()`, `Tabula::fakeFeeds()`, `Tabula::fakePartnerPortals()`, `Tabula::fakeRowTriggers()`, `Tabula::fakeHygiene()`) & Vitest (`@tabula/testing`, `createMergeAction()`, `mergePreviewHandler`) helpers |
| [10 · FX, Feeds, Partner Portals, Triggers & Hygiene](docs/guide/10-fx-feeds-portals-triggers-and-hygiene.md) | Multi-currency FX normalization (`TableConfig::fx()`, `FxRateProvider`, `FxDecimalMath` / `Iso4217`, `Spot` vs `TransactionDate`), live read-only `.ics`/`.csv`/`.json` data feeds (`TableConfig::feeds()`, canonical `ETag`/`304`, `tabula-feeds-migrations`), scoped interactive partner portals (`TableConfig::partnerPortal()`, `PartnerPortalGuard`, OTP & `X-Tabula-Portal-Csrf`, `tabula-partner-portals-migrations`), row-trigger automations (`AbstractTable::rowTriggers()`, `RowTriggerEngine`, `tabula:run-triggers`, `tabula-triggers-migrations`), data hygiene & duplicate detection (`dataHygiene()`, `duplicateDetection()`, `tabula:scan-hygiene`, `tabula-hygiene-migrations`), operational & upgrade notes (default `'cache'` vs `'database'` persistence, `tabula:prune --dry-run`, `strict_batch_cell_editing_gate`, unified `Tabula::resolveTenantUsing()`) |
| [Demo Application Guide](demo/README.md) | Standalone Laravel 13 + Inertia v3 + Vue 3 showcase (`composer setup && composer dev`, 23 `/demo/*` pages + `/orders`) |

---

## Standalone `demo/` Showcase

A complete Laravel 13 + Inertia v3 + Vue 3 showcase application lives in [`demo/`](demo/README.md) and pulls `resurgencebird/tabulaplus` (`^0.1.0`) directly from GitHub:

```bash
cd demo
composer setup
composer dev
```

Visit `http://localhost:8000` to explore all **23 `/demo/*` interactive showcase pages (plus `/orders`)**. See [`demo/README.md`](demo/README.md) for the complete route inventory and stress CLI commands.

### What the Demo Implements from the Package

- **Core, Pagination & Routing:** All 5 pagination modes, 4 count strategies, 3 transports, URL history modes, sticky pinning, route-scoped context, and a classic controller baseline (`/demo/orders`, `/demo/paginated-pages`, `/demo/infinite-scroll`, `/demo/unpaginated`, `/demo/teams/{team:slug}/orders`, `/orders`).
- **Cells, Actions, Prefill & Headless:** Built-in & custom cells, related-model edits, all 5 action primitives, cohort selection, undo, Precognition, `quickCreate()`, `TablePrefill` presets, `@tabula/headless`, custom extensions, and Tailwind v4 theming/ejection (`/demo/components`, `/demo/actions`, `/demo/prefill`, `/demo/headless`, `/demo/extending`, `/demo/theming`).
- **Views, Details, Relationships & Modes:** Saved/locked views, shareable snapshots, linked tables, CSV/XLSX import & export, sub-table drawers, `QueryBuilderFilter`, relationship editing, all view modes, `Collection`/`QueryBuilder` adapters, clipboard copy, signed embeds, response caching, and row comparison (`/demo/views-and-io`, `/demo/details-and-querying`, `/demo/relationships`, `/demo/view-modes`, `/demo/extensions`).
- **Governance, Automation, Planning & Enterprise:** Export DLP governance, bulk dry-run previews, 2-stage maker-checker approvals, scheduled reports & alerts, conditional formatting, custom fields & formulas, TreeGrid & Gantt planning, `OrderPolicy` authorization, `AutoColumns`, guardrails, idempotency, and all 17 CLI commands (`/demo/governance`, `/demo/automation-and-schema`, `/demo/planning`, `/demo/enterprise`).
- **Audit, Collaboration, Analytics & Ingestion:** Change history & revert, frozen snapshots, break-glass PII reveal, comments & `@mentions`, record merge, inline attachments, period comparisons, and saved import profiles & ingestion (`/demo/audit-and-collaboration`, `/demo/analytics-and-ingestion`).
- **AI Assistant & 1M+ Scale:** Complete AI assistant suite plus FTS5 search, 50-column pinned matrix, and chunked virtualization on `1,050,000` shipments (`/demo/ai-assistant`, `/demo/stress-test`).

### What the Demo Adds on Its Own

- **4-Persona Switcher:** Live `admin` / `manager` / `viewer` / `guest` switcher (`POST /demo/persona`) and team-scoped routes for testing permissions without re-authenticating.
- **Domain Models & Seeders:** Showcase models (`Order`, `Customer`, `Product`, `Invoice`, `Team`, `PlanningTask`, etc.) and 4 showcase seeders.
- **Showcase Shell & Explorer Panels:** `DemoLayout`, `DemoFeatureChecklist`, `InstallPackageModal`, theme/RTL switchers, and stress/observability/idempotency inspector panels.
- **Custom Demo UI & Components:** `OrderStatusBadge`, 6 custom cells (`QuantityStepperCell`, `ChannelPillCell`, `OrderPayloadModal`, `SlaCountdownCell`, `OrderMarginCell`, `PriorityRatingCell`), and 2 custom views (`InvoiceStripView`, `CompactLedgerView`).
- **Stress Seeder & Benchmark CLI:** Isolated `'stress'` SQLite seeder (`demo:seed-stress`) and 9-scenario SLA/`EXPLAIN` benchmark (`demo:stress-benchmark`).
- **Policy Matrix, AI Evals & Tests:** `OrderPolicy::matrix()` inspector, `demo/tabula/ai-evals/golden.json`, and 235 PHPUnit + 187 Vitest showcase tests.

---

## Verification Commands

### Package Root

```bash
# Typecheck package TypeScript & Vue files
npm run typecheck

# Run package Vitest suite
npm run test

# Run package PHPUnit suite (when root Composer dev deps are installed)
./vendor/bin/phpunit
```

### Demo Application (`demo/`)

```bash
cd demo

# Validate composer.json
composer validate --no-check-publish --no-check-lock

# Backend tests (PHPUnit) & style (Laravel Pint)
php artisan test
./vendor/bin/pint --test

# Frontend typecheck, unit/component tests, and production bundle
npm run typecheck
npm run test
npm run build
```

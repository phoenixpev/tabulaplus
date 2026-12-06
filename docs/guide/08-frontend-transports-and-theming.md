# Frontend, Transports & Theming

Frontend table packages often lock you into either a rigid styled widget you cannot theme or a blank headless hook that forces you to reimplement CSRF headers, idempotency keys, precognition, and accessibility from scratch. Tabula layers a framework-agnostic HTTP/transport core beneath `@tabula/headless` (`useServerTable`), while exposing `<DataTable>` with typed scoped slots, CSS tokens, themes, dark/RTL/mobile/print modes, and full component ejection.

---

## Pluggable Transports & `TableHttpClient`

Choose the transport globally (`config/tabula.php` `tabula.transport`) or per table (`$config->transport(TransportMode::...)` or `<DataTable :transport="..." />`):

| Mode / Import Path | Best For & Mechanics |
| --- | --- |
| `'tanstack-query'` (`@tabula/transports/tanstack-query`) | *(Default)* Stale-while-revalidate caching, background refetching, abort cancellation, and next-page/hover prefetching backed by `@tanstack/vue-query` |
| `'inertia'` (`@tabula/transports/inertia`) | Zero TanStack Query apps; reloads the `inertiaPropName` partial prop via `@inertiajs/vue3` `router.get()` for reads and uses `TableHttpClient` for writes |
| `'fetch'` (`@tabula/transports/fetch`) | Direct native `fetch()` reads & writes via `TableHttpClient` with zero extra runtime dependencies |

Every read/write automatically attaches `X-Tabula-Contract: 1`, `X-XSRF-TOKEN` / CSRF tokens, optional `X-Tabula-Fresh: 1` (bypass read replicas after mutations), unique `Idempotency-Key` headers on POST mutations, and `Precognition: true` / `Precognition-Validate-Only` headers for live validation. Customize HTTP behavior (e.g., Bearer tokens or custom headers) by passing `httpClient` in `TabulaPlugin` or `UseServerTableOptions`.

---

## Global Plugin Configuration (`TabulaPlugin`)

Register `TabulaPlugin` in `resources/js/app.ts` to customize icons, formatters, custom cells, custom view modes, reusable themes, Map adapters, Echo clients, and translators globally (`TabulaPluginOptions`):

```ts
import { TabulaPlugin, type DataTableUiClasses } from '@tabula'

const borderedTheme: DataTableUiClasses = {
    root: 'rounded-xl border border-slate-300 bg-white shadow-sm',
    thead: 'border-b border-slate-200 bg-slate-100/90 text-slate-700',
    th: 'border-r border-slate-200 px-3 py-2.5 text-xs font-bold uppercase tracking-wider last:border-r-0',
    td: 'border-r border-slate-200 px-3 py-2 text-sm last:border-r-0',
}

app.use(TabulaPlugin, {
    transport: 'tanstack-query',
    components: {
        'app:quantity-stepper': QuantityStepperCell,
    },
    views: {
        'app:view-heatmap': HeatmapView,
    },
    themes: {
        bordered: borderedTheme,
    },
    formatters: {
        money: (amount, currency, ctx) => `${currency} ${amount ?? 0}`,
    },
    t: (key, params) => myI18n.t(key, params),
    echo: window.Echo,
    mapAdapter: myLeafletAdapter,
})
```

---

## Pure Headless Mode (`@tabula/headless` & `useServerTable`)

Import from `@tabula/headless` when rendering completely custom markup without bundling `<DataTable>` or Tabula's built-in Vue components:

```ts
import {
    formatDate,
    formatMoney,
    serverTableFeatures,
    useServerTable,
    type TableInitialPayload,
} from '@tabula/headless'

const {
    table,           // Underlying TanStack Table v9 VueTable instance
    rows,
    meta,
    schema,
    dynamic,
    queryState,
    searchInput,
    isFetching,
    summaries,
    // State & pagination mutators
    setSearch,
    setTab,
    setFilter,
    clearFilter,
    clearAllFilters,
    toggleSort,
    setPage,
    nextPage,
    previousPage,
    loadMore,
    // Interactions, selection, actions, quick-create & batch edits
    invokeCellInteraction,
    validateCellInteraction,
    selectedKeys,
    toggleRowSelection,
    triggerAction,
    submitQuickCreate,
    stageCellChange,
    commitBatchChanges,
} = useServerTable(() => props.ordersTable, {
    syncUrl: true,
    precognition: true,
    flashUpdatedRows: true,
})
```

All supporting composables (`useTableActions`, `useComponentInteractions`, `useBatchCellEditing`, `useRowLocking`, `useEchoBroadcast`, `useTableExport`, `useTableImport`, `useTableLinkBus`, `useFederatedTableSearch`, `UrlStateCoordinator`) and Intl/currency formatters (`formatDate`, `formatMoney`, `formatNumber`, `getCurrencyExponent`, `majorToMinorUnits`, `minorToMajorInputString`) are re-exported directly from `@tabula/headless`.

---

## `<DataTable>` Props, Events, Slots & DOM Hooks

### Props & Events

```vue
<DataTable
    :initial="ordersTable"
    :options="{ flashUpdatedRows: true, prefetchNextPage: true }"
    :transport="'tanstack-query'"
    :components="{ 'app:custom': CustomCell }"
    :views="{ 'app:custom-view': CustomView }"
    :ui="{ root: 'my-table-shell' }"
    variant="default"
    @row-click="(row, event) => console.log(row._key)"
    @action="(event) => console.log(event.action, event.scope)"
    @error="(error) => reportError(error)"
/>
```

- Pass `:initial="undefined"` with `#loading` to customize loading state (defaults to `<TableSkeleton>`).
- Set `variant="embedded"` when nesting inside nested sub-tables or borderless cards.

### Typed Scoped Slots

- **Dynamic per-key slots:** `#cell-{columnKey}`, `#header-{columnKey}`, `#filter-{filterKey}`, `#summary-{columnKey}`, `#chart-{seriesKey}`.
- **Structural slots:** `#loading`, `#tabs`, `#toolbar`, `#toolbar-actions`, `#filters`, `#filter-chips`, `#bulk-bar`, `#quick-create`, `#mobile-card`, `#row-detail`, `#row-actions`, `#empty`, `#error`, `#pagination`.

### Drag Column Resize, Drag Reorder & Stable `data-tabula-*` Hooks

`<TableGrid>` wires native pointer drag-resize handles (`data-tabula-resize-handle`), drag column reordering (`data-tabula-draggable-column`), and deterministic DOM attributes across every widget (`data-tabula-table`, `data-tabula-theme`, `data-tabula-row`, `data-tabula-cell`, `data-tabula-row-flash`, `data-tabula-toolbar`, `data-tabula-filter`, `data-tabula-bulk-bar`, `data-tabula-batch-bar`, `data-tabula-pagination`, `data-tabula-stop-row-click`, and more) for styling and Playwright E2E selectors.

---

## Design Tokens, Built-In Themes, Dark/RTL/Mobile & Component Ejection

### Design Tokens & Built-In Themes

Override `--color-tabula-*` and `--radius-tabula` CSS custom properties declared inside `resources/css/tabula.css`:

```css
@import "tailwindcss";
@import "../../vendor/resurgencebird/tabulaplus/resources/css/tabula.css";

:root {
    --color-tabula-accent: #0f766e;
    --radius-tabula: 0.75rem;
}
```

Package-bundled themes:
- **`'default'`** — bordered card container with subtle header surface and shadow.
- **`'minimal'`** (`$config->theme('minimal')`) — borderless transparent container (`MINIMAL_THEME_UI` + `[data-tabula-theme="minimal"]`) suited for embedded panels and dense tables.

Dark mode follows Tailwind v4 `@variant dark` (`:root`), flipping surface, border, text, muted, accent, and danger tokens automatically. RTL (`dir="rtl"`) switches automatically for `tabula.localization.rtl_locales` (`ar`, `he`, `fa`, `ur`) using logical Tailwind utilities (`text-start`, `ps-*`, `pe-*`).

### Responsive Mobile & Print Layouts

- `$config->mobileLayout(MobileLayout::Auto | Cards | Scroll, breakpoint: 'md')` collapses tables into stacked `<TableMobileCards>` cards prioritizing `mobilePrimary()`, `mobileBadge()`, and `mobileHidden()` columns.
- `@media print` rules in `tabula.css` automatically hide `[data-tabula-toolbar]`, filters, pagination, bulk bars, and action buttons while keeping `<thead>`/`<tfoot>` groups intact and preventing split table rows (`break-inside: avoid`).

### Component Ejection & Diffing

Need to customize internal components like `TablePagination.vue` or `TableGrid.vue`? Publish them directly into your app:

```bash
php artisan vendor:publish --tag=tabula-components
```

`vite-plugin.mjs` checks `resources/js/vendor/tabula/components/` (configurable via `ejectedDir`) **before** resolving `@tabula/components/*` from Composer `vendor/`. When upgrading Tabula, inspect upstream divergence cleanly:

```bash
php artisan tabula:diff-components --stat
```

---

**Next:** [09 · Security, DataSources, CLI & Testing](09-security-datasources-cli-and-testing.md)

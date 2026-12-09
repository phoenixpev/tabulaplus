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

Every read/write automatically attaches `X-Tabula-Contract: 1`, `X-XSRF-TOKEN` / CSRF tokens, optional `X-Tabula-Fresh: 1` (bypass read replicas after mutations), unique `Idempotency-Key` headers on POST mutations, and `Precognition: true` / `Precognition-Validate-Only` headers for live validation. Non-2xx responses throw `TableHttpError` (with helpers such as `isContractMismatch`, `isSelectionDrift`, and `isTokenBudgetExceeded` alongside `budgetScope`, `resetAt`, and `retryAfter` on HTTP `429` `ai_token_budget_exceeded` responses). Customize HTTP behavior (e.g., Bearer tokens or custom headers) by passing `httpClient` in `TabulaPlugin` or `UseServerTableOptions`.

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
    // Batch edits & chunked virtualization
    stageCellChange,
    commitBatchChanges,
    virtualWindow,
    scrollToRow,
    remeasure,
    virtualChunkStats,
    // Schema-constrained AI assistant & AI-composed charts (submitAiQuery, applyAiProposal, updateProposedChartSpec, ...)
    ai,
    composedCharts,
} = useServerTable(() => props.ordersTable, {
    syncUrl: true,
    precognition: true,
    flashUpdatedRows: true,
})
```

All supporting composables (`useTableActions`, `useComponentInteractions`, `useBatchCellEditing`, `useRowLocking`, `useEchoBroadcast`, `useTableExport`, `useTableImport`, `useTableAi`, `useAiVoiceInput`, `useTableLinkBus`, `useFederatedTableSearch`, `useClientPreferences`, `useUrlStateCoordinator`, `UrlStateCoordinator`, `useDialogFocusTrap`), AI executive brief formatters (`formatAiExecutiveBrief`, `copyAiExecutiveBrief`, `extractBriefScopeChips`, `formatBriefTimestamp`, `resolveBriefTitle`, `sanitizeBriefSnapshotUrl`), Web Speech helpers (`isSpeechRecognitionSupported`, `resolveSpeechRecognitionConstructor`, `normalizeSpeechLocale`, `combineVoicePrompt`), and Intl/currency/triage formatters (`formatDate`, `formatMoney`, `formatNumber`, `getCurrencyExponent`, `majorToMinorUnits`, `minorToMajorInputString`, `formatTriageCurrencyTotals`, `formatTriageHours`) are re-exported directly from `@tabula/headless`.
`<DataTable>` also lazy-loads `<TableAiAssistantBar>` (which lazily loads `<TableAiRowDrillDownPreview>` and `<TableAiChartPreview>` backed by shared pure-SVG `<TableChartRenderer>` inside `<TableChartStrip>`, dynamically imports `useAiVoiceInput` only when `canVoiceInput` and browser Web Speech support are active, and renders `<TableAiPromptLibraryPopover>` and `<TableAiPromptParamForm>` only when opened), `<TableAiDiagnosticsPanel>`, `<TableAiSummaryDrawer>` (including opt-in Slack/Email/Markdown copyable brief & snapshot controls), `<TableAiApprovalTriagePanel>`, and `<TableAiImportSuggestions>` on demand (all exported lazily from `@tabula`, alongside `TableChartStrip`), and exposes `DataTableUiClasses` keys `charts`, `aiBar`, `aiProposal`, `aiDrillDownPreview`, `aiSummaryDrawer`, `aiTriagePanel`, `aiDiagnosticsPanel`, `aiVoiceToggle`, `aiVoiceStatus`, and `aiPromptPopover` (plus `microphone` and `stop` icons in `defaultIcons`). `useServerTable()` exposes `detailFocusTarget`, `drillDownRowCache`, and `createShareableSnapshot(options?)` alongside `ai` (`canRowDrillDown`, `canOpenAssistant`, `canChartComposer`, `canTriageApprovals`, `canDiagnose`, `canCopyBrief`, `canAttachBriefSnapshot`, `canVoiceInput`, `canPromptLibrary`, `canSavePrompts`, `canSharePrompts`, `linkedTargetTables`, `previousRowDrillDownSnapshot`, `previousChartSnapshot`, `lastAppliedDrillDownSummary`, `summaryQueryState`, `briefSnapshot`, `ensureBriefSnapshot()`, `clearBriefSnapshot()`, `recordBriefCopy()`, `loadPromptLibrary()`, `selectPromptTemplate()`, `runPromptTemplate()`, `savePromptTemplate()`, `updatePromptTemplate()`, `deletePromptTemplate()`), while `queryBudgetExceeded`, `summaryBudgetExceeded`, and `importAssistBudgetExceeded` (`AiBudgetExceededInfo` with `scope`, `resetAt`, `retryAfter`, and locale/timezone-formatted `formattedResetAt`) expose token-budget exceedance state for custom headless UIs.

- **Virtualized table helpers:** `virtualWindow` tracks the visible `{ start, end, total }` window, `scrollToRow(index)` scrolls even in proportional/scaled mode, `remeasure()` forces immediate re-measurement after un-observed height changes (such as late-loading images or external CSS), and `virtualChunkStats` exposes `{ loadedChunks, inflight, cachedRows }`.
- **Schema-drift column reconciliation (`reconcileColumnState`):** Whenever `onPayload` receives an updated `payload.schema`, `useServerTable` reconciles client `columnVisibility`, `columnOrder`, `columnPinning`, and `columnSizing` against incoming columns—keeping non-toggleable visible columns visible (`!col.toggleable && !col.hidden_by_default`), initializing newly added columns from `!col.hidden_by_default`, dropping deleted columns from `columnOrder`, filtering `columnPinning` to `pinnable === true`, and clamping persisted widths to `[col.min_width ?? 40, col.max_width ?? 2000]`.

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
    :skeleton-rows="8"
    :skeleton-columns="6"
    :top-scrollbar="true"
    :max-height="'520px'"
    @row-click="(row, event) => console.log(row._key)"
    @action="(event) => console.log(event.action, event.scope)"
    @error="(error) => reportError(error)"
/>
```

- Pass `:initial="undefined"` with `#loading` to customize loading state (defaults to `<TableSkeleton>`, whose `rows` defaults to `10`, `columns` defaults to `5`, and optional `maxHeight` locks height to prevent layout jump).
- Pass `:top-scrollbar` or `:max-height` on `<DataTable>` to override server `TableConfig::topScrollbar()` / `maxHeight()` settings per instance. When `virtualize()` is enabled and neither `:max-height` nor `schema.max_height` is set, `<DataTableContent>` defaults `effectiveMaxHeight` to `'600px'`.
- Set `variant="embedded"` when nesting inside nested sub-tables or borderless cards.

### Typed Scoped Slots

- **Dynamic per-key slots:** `#cell-{columnKey}`, `#header-{columnKey}`, `#filter-{filterKey}`, `#summary-{columnKey}`, `#chart-{seriesKey}`.
- **Structural slots:** `#loading`, `#tabs`, `#toolbar`, `#toolbar-actions`, `#ai-bar`, `#ai-diagnostics`, `#ai-summary`, `#filters`, `#filter-chips`, `#bulk-bar`, `#quick-create`, `#mobile-card`, `#row-detail`, `#row-actions`, `#empty`, `#error`, `#pagination` *(note: `#scroll-footer` is defined on internal `<TableGrid>` to host the infinite-scroll sentinel inside `DataTableContent`, not forwarded on `<DataTable>`)*.

### Drag Column Resize, Drag Reorder & Stable `data-tabula-*` Hooks

`<TableGrid>` wires native pointer drag-resize handles (`data-tabula-resize-handle`), drag column reordering (`data-tabula-draggable-column`), and deterministic DOM attributes across every widget (`data-tabula-table`, `data-tabula-scroll-container`, `data-tabula-theme`, `data-tabula-pin-edge="start|end"`, `data-tabula-row`, `data-tabula-cell`, `data-tabula-row-flash`, `data-tabula-loading-rows="true"` with `inert`/`opacity-0` live cell wrappers and `[data-tabula-cell-skeleton]` overlays during row refetches, `[data-tabula-skeleton-row]`, `[data-tabula-load-more-skeleton]`, `data-tabula-virtual-index`, `data-tabula-virtual-skeleton`, `data-tabula-infinite-sentinel`, `data-tabula-multiselect-overflow-trigger`, `data-tabula-multiselect-modal`, `data-tabula-toolbar`, `data-tabula-filter`, `data-tabula-bulk-bar`, `data-tabula-batch-bar`, `data-tabula-pagination`, `data-tabula-stop-row-click`, `data-tabula-sub-table-key`, `data-tabula-ai-query-trigger`, `data-tabula-ai-prompts-trigger`, `data-tabula-ai-prompts-toolbar-trigger`, `data-tabula-ai-diagnose-open`, `data-tabula-ai-diagnose-trigger`, `data-tabula-ai-diagnose-action`, `data-tabula-ai-diagnose-row-selection`, `data-tabula-ai-diagnose-empty`, `data-tabula-ai-summarize-trigger`, `data-tabula-ai-triage-trigger`, `data-tabula-ai-assistant-bar`, `data-tabula-ai-voice-toggle`, `data-tabula-ai-voice-status`, `data-tabula-ai-voice-mode`, `data-tabula-ai-voice-stop`, `data-tabula-ai-voice-error`, `data-tabula-ai-prompt-popover`, `data-tabula-ai-template-form`, `data-tabula-ai-drill-down-preview`, `data-tabula-ai-diagnostics-panel`, `data-tabula-ai-chart-preview`, `data-tabula-chart-composed`, `data-tabula-chart-ai-badge`, `data-tabula-chart-type-switch`, `data-tabula-chart-remove`, `data-tabula-ai-summary-drawer`, `data-tabula-ai-drawer-tab`, `data-tabula-ai-triage-panel`, `data-tabula-ai-triage-handoff-notice`, `data-tabula-ai-import-suggestions`, `data-tabula-ai-budget-exceeded`, and more) for styling and Playwright E2E selectors.

### Infinite Scroll, Scaled Virtualization, Multi-Pinning & IME Guard

- **Infinite scroll (`autoLoadOnScroll`):** When `PaginationMode::LoadMore` and `$config->autoLoadOnScroll(true)` are enabled, `DataTableContent` renders `[data-tabula-infinite-sentinel]` (inside `<TableGrid>` `#scroll-footer` when `maxHeight` is set, otherwise directly beneath the table) and observes it via `IntersectionObserver` (`rootMargin: '200px 0px'`).
- **Variable-height scaled virtualization:** On `TableConfig::virtualize()` tables, the internal `useVirtualMeasurement` composable measures real rendered row + expanded-detail heights into a bounded cache (`MAX_CACHED_HEIGHTS = 3000`, `CACHE_KEEP_RADIUS = 1000`, `HEIGHT_EPSILON = 0.5`), while `virtualScroll.ts` caps physical height at `MAX_VIRTUAL_SCROLL_HEIGHT` (`10,000,000px`), stabilizes scroll offsets via `stickyAnchor` (`computeVirtualLayout()`), normalizes wheel steps (`normalizeWheelDeltaY` / `computeScaledWheelStep`), and disables native scroll anchoring (`overflowAnchor: 'none'`).
- **Multi-column sticky pinning (`gridPinning.ts`):** `computePinnedLayout()` accumulates `insetInlineStart` / `insetInlineEnd` offsets across leading utility columns (`reorder`, `rowPinning`, `selection`, `expanding`), multiple start-pinned columns, multiple end-pinned columns, and trailing `rowActions`, keeping multi-pinned headers, filter rows, cells, and `<tfoot>` summaries aligned with `[data-tabula-pin-edge="start"|"end"]`.
- **IME search guard:** `<TableToolbar>` coordinates `isSearchComposing`, `localSearchText`, `compositionstart`/`compositionend`, and `InputEvent.isComposing` so intermediate CJK/IME keystrokes never trigger premature server queries.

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

Package-bundled themes & header density tokens:
- **`'default'`** — bordered card container with subtle header surface and shadow.
- **`'minimal'`** (`$config->theme('minimal')`) — borderless transparent container (`MINIMAL_THEME_UI` + `[data-tabula-theme="minimal"]`) suited for embedded panels and dense tables; `<thead>` renders borderless/transparent (switching to `bg-tabula-surface` only when sticky `maxHeight` is active).
- **Compact `<thead>` density tokens (`DENSITY_TOKENS` in `utils/gridLayout.ts`):** `compact` (`px-3 py-1.5 text-[11px]`, `min-h-6` sort button) and `minimal` (`px-1.5 py-1 text-[11px]`, `min-h-6` sort button) tighten header chrome compared to `comfortable` and `spacious`.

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

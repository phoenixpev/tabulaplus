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

Every read/write automatically attaches `X-Tabula-Contract: 1`, `X-XSRF-TOKEN` / CSRF tokens, optional `X-Tabula-Fresh: 1` (bypass read replicas after mutations), unique `Idempotency-Key` headers on POST mutations, and `Precognition: true` / `Precognition-Validate-Only` headers for live validation. When `createDefaultHttpClient({ portalCsrfToken })` is configured for a [Partner Portal](10-fx-feeds-portals-triggers-and-hygiene.md#3-scoped-interactive-partner-portals-tableconfigpartnerportal), it omits host `X-XSRF-TOKEN` cookies and attaches `X-Tabula-Portal-Csrf` on same-origin requests instead. Non-2xx responses throw `TableHttpError` (with helpers such as `isContractMismatch`, `isSelectionDrift`, and `isTokenBudgetExceeded` alongside `budgetScope`, `resetAt`, and `retryAfter` on HTTP `429` `ai_token_budget_exceeded` responses). Components and composables format failed responses through `resolveHttpErrorMessage()` (`resources/js/formatters.ts`), which preserves meaningful server messages and falls back to `DEFAULT_I18N['errors.unauthorized']` on HTTP `403` when the response carries no custom message or only a generic placeholder (`'Forbidden'`, `'Unauthorized'`, `'HTTP 403'`) instead of `errors.generic`. Customize HTTP behavior (e.g., Bearer tokens or custom headers) by passing `httpClient` in `TabulaPlugin` or `UseServerTableOptions`.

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
    // Interactions, selection, actions, dry-run preview, quick-create & batch edits
    invokeCellInteraction,
    validateCellInteraction,
    selectedKeys,
    toggleRowSelection,
    triggerAction,
    actionDryRun,
    requestActionDryRun,
    editActionDryRunInputs,
    submitQuickCreate,
    // Batch edits & chunked virtualization
    stageCellChange,
    revertCellChange,
    discardAiStagedChanges,
    aiStagedCount,
    commitBatchChanges,
    virtualWindow,
    scrollToRow,
    remeasure,
    virtualChunkStats,
    // Schema-constrained AI assistant & AI-composed charts (submitAiQuery, applyAiProposal, proposeAiAction, requestAiBatchEdits, submitAiFormatting, authorFormula, requestAiSummary, updateProposedChartSpec, submitAiSavedView, confirmAiSavedView, submitAiQuickCreate, requestOutlierInvestigation, submitWhatIfSimulation, ...)
    ai,
    composedCharts,
    // Contextual row & cell comments (openRowComments, openCellPopover, createComment, resolveThread, ...)
    comments,
    // Conditional formatting rules & live preview state
    formattingRules,
    draftFormattingRules,
    effectiveFormattingRules,
    evaluatedFormatting,
    setDraftFormattingRules,
    saveFormattingRules,
    countFormattingRuleMatches,
    // Opt-in field-level change history, point-in-time diff & revert
    changeHistory,
    // Break-glass PII unmasking state (RAM-only plaintext, justification modal, TTL remask & copy audit)
    breakGlass,
    // Inline attachments drawer & uploads (lazy AttachmentCell + TableDocumentPreviewDrawer)
    attachmentDrawer,
    uploadingAttachmentKeys,
    attachmentErrors,
    openAttachmentDrawer,
    closeAttachmentDrawer,
    selectAttachmentIndex,
    navigateAttachment,
    uploadAttachments,
    deleteAttachment,
    clearAttachmentError,
    // Period-over-period comparison overlay state & actions
    canComparePeriods,
    comparisonMode,
    comparisonMeta,
    isComparisonActive,
    setComparisonMode,
    clearComparison,
} = useServerTable(() => props.ordersTable, {
    syncUrl: true,
    precognition: true,
    flashUpdatedRows: true,
})
```

All supporting composables (`useTableActions`, `useTableMerge`, `useComponentInteractions`, `useBreakGlassReveal`, `useBatchCellEditing`, `useGridRangeSelection`, `useSpreadsheetEditing`, `useGridFindReplace`, `useRowLocking`, `useChangeHistory`, `useEchoBroadcast`, `useFormulaColumns`, `useTableExport`, `useTableFeeds`, `usePartnerPortal`, `useTableHygiene`, `useTableImport`, `useTableAttachments`, `useTableAutomations`, `useFrozenSnapshots` + `buildFrozenSnapshotUrl`, `useTableComments` + `UseTableCommentsOptions`, `useTableAi` plus `buildAppliedUiSnapshot` / `buildProposalChipKey`, `useAiVoiceInput`, `useTableLinkBus`, `useFederatedTableSearch`, `useClientPreferences`, `useUrlStateCoordinator`, `UrlStateCoordinator`, `useDialogFocusTrap`), grouping/chart/pivot/spreadsheet utilities (`encodeGroupPath`, `flattenGroupTree`, `resolveChartPointFilterPatch`, `resolveCompositeChartPointFilterPatch`, `buildPivotHeaderRows`, `flattenPivotRows`, `buildPivotDrillThrough`, `parseTsvClipboard`, `serializeRangeToTsv`, `detectFillSeries`, `coerceCellInput`, `findCellMatches`, `validateSafeRegex`), attachment utilities (`buildAttachmentAcceptAttribute`, `coerceAttachmentCellValue`, `formatFileSize`, `hasExternalFileDrag`, `isActiveContentMime`, `isAttachmentCellValue`, `resolveAttachmentIconName`, `resolvePreviewKind`, `validateAttachmentFileClient`), break-glass justification helpers (`buildBreakGlassCellKey`, `isBreakGlassNoteRequired`, `validateBreakGlassJustification`), URL builders (`buildRowHistoryUrl`, `buildFeedItemUrl`, `buildHygieneDuplicateDismissUrl`, alongside `buildTableGetUrl`, `buildRowDetailsUrl`, `buildActionModalUrl`, `buildFilterOptionsUrl`), AI executive brief formatters (`formatAiExecutiveBrief`, `copyAiExecutiveBrief`, `extractBriefScopeChips`, `formatBriefTimestamp`, `resolveBriefTitle`, `sanitizeBriefSnapshotUrl`), period-comparison & sparkline helpers (`buildComparisonAriaLabel`, `buildSparklineSrSummary`, `computeSparklineGeometry`, `formatComparisonDelta`, `formatComparisonPercent`, `formatComparisonScalarValue`, `formatSingleMetricAriaSegment`, `isMultiCurrencyComparison`, `resolveComparisonModeShortLabel`), approval helpers (`extractApprovalTrailData`, `extractPartialFailures`, `formatApprovalProgress`, `formatSlaRemaining`), Web Speech helpers (`isSpeechRecognitionSupported`, `resolveSpeechRecognitionConstructor`, `normalizeSpeechLocale`, `combineVoicePrompt`), and Intl/currency/triage formatters (`formatDate`, `formatMoney`, `formatNumber`, `getCurrencyExponent`, `majorToMinorUnits`, `minorToMajorInputString`, `formatTriageCurrencyTotals`, `formatTriageHours`) are re-exported directly from `@tabula/headless` (`useServerTable()` also exposes `merge`, `mergeModal`, `mergeModalState`, `openMergeModal`, and `closeMergeModal` alongside `MergeModalState`, `MergeConflictState`, and `UseTableMergeReturn`).
`<DataTable>` also lazy-loads core & enterprise async widgets (`<TableComparisonControl>`, `<TableVarianceBadge>`, `<TableComparisonSparkline>`, `<AttachmentCell>`, `<TableDocumentPreviewDrawer>`, `<TableCommentsDrawer>`, `<TableCellCommentPopover>` — mounted only when `schema.capabilities.comments` is enabled and opened by the user, plus row/cell comment triggers in `<TableRowContextMenu>` and `<TableGrid>`, with `<TableMentionTextarea>` bundled solely inside the lazy comment chunks for `0 KB` unused overhead — `<TableScheduleModal>`, `<TableAlertsModal>` — mounted only when `capabilities.scheduled_reports` or `capabilities.table_alerts` are enabled and opened by the user — `<TableBreakGlassRevealModal>`, mounted on demand only when `breakGlass.pendingRequest` is opened (`hasOpenedBreakGlassModal`) for **0 KB** unused bundle weight, plus `<TableFormattingRulesModal>`, `<TableFormulaBuilderModal>`, `<TableApprovalTrail>`, `<TableBulkPartialFailureNotice>`, `<TableActionDryRunPreview>`, `<TableRecordMergeModal>`, `<TableImportTransformEditor>` inside `<TableImportModal>`, `<TableFrozenSnapshotBanner>`, `<TableFrozenSnapshotsModal>`, `<TableFrozenSnapshotDiffModal>`, `<TableChangeHistoryDrawer>` — mounted only after `changeHistory.activeRowKey` opens, keeping initial bundle impact at `0 KB` when unused — and `<TableChangeHistoryPanel>` inside both the drawer and `<TableExpandableRow>` for `type === 'change_history'` detail sections) alongside `<TableAiAssistantBar>` (supporting `query`, `action`, `batch_edits`, `formula`, `quick-create`, and `diagnose` modes; lazily loading `<TableAiRowDrillDownPreview>` and `<TableAiChartPreview>` backed by shared pure-SVG `<TableChartRenderer>` inside `<TableChartStrip>`, dynamically importing `useAiVoiceInput` only when `canVoiceInput` and browser Web Speech support are active, and rendering `<TableAiPromptLibraryPopover>` and `<TableAiPromptParamForm>` only when opened), `<TableAiRowPinPreview>`, `<TableAiComparePreview>` (inside `<TableAiAssistantBar>`), `<TableCompareRowsModal>`, `<TableAiActionConfirmModal>`, `<TableAiBatchEditReview>` (inside `<TableBatchEditBar>`), `<TableAiDiagnosticsPanel>`, `<TableAiSummaryDrawer>` (including opt-in Slack/Email/Markdown copyable brief & snapshot controls), `<TableAiApprovalTriagePanel>`, `<TableAiImportSuggestions>`, `<TableAiFormattingPrompt>`, `<TableAiFormattingPreviewBanner>`, `<TableAiFormulaModal>`, `<TableAiFormulaPrompt>`, `<TableAiSavedViewPreview>`, `<TableAiQuickCreatePopover>`, `<TableAiOutlierCards>`, and `<TableAiWhatIfDrawer>` on demand via `defineAsyncComponent()` (all exported lazily from `@tabula` in `resources/js/index.ts`, alongside `TableChartStrip`), and exposes `DataTableUiClasses` keys `charts`, `comparisonControl`, `varianceBadge`, `attachmentCell`, `attachmentDrawer`, `attachmentDropzone`, `dryRunPreview`, `bulkPartialFailureNotice`, `scheduleModal`, `alertsModal`, `importProfiles`, `importTransformEditor`, `breakGlassModal`, `frozenBanner`, `frozenModal`, `frozenDiffModal`, `historyDrawer`, `historyPanel`, `commentsDrawer`, `commentsPopover`, `aiBar`, `aiProposal`, `aiThread`, `aiPinPreview`, `aiComparePreview`, `aiDrillDownPreview`, `aiSummaryDrawer`, `aiTriagePanel`, `aiDiagnosticsPanel`, `aiVoiceToggle`, `aiVoiceStatus`, `aiPromptPopover`, `compareModal`, `mergeModal`, `aiActionModal`, `aiFormattingPrompt`, `aiFormattingBanner`, `aiFormulaPrompt`, `aiFormulaModal`, `aiSavedViewModal`, `quickCreateAiPanel`, `quickCreateAiBanner`, `aiOutlierCards`, `aiWhatIfDrawer`, `batchBar`, and `batchDiffPanel` (plus `bell`, `scale`, `microphone`, `stop`, `archive`, `shieldCheck`, `messageSquare`, `checkCircle`, `paperclip`, `fileText`, `image`, `film`, `music`, `fileArchive`, `file`, and `gitMerge` — aliased as `'git-merge'` — icons among all `63` keys in `defaultIcons`). `useServerTable()` exposes `breakGlass`, `detailFocusTarget`, `drillDownRowCache`, `createShareableSnapshot(options?)`, `changeHistory` (`activeRowKey`, `entries`, `isLoading`, `isLoadingMore`, `hasMore`, `filters`, `availableActors`, `availableEvents`, `canRevertField`, `canRestoreVersion`, `activeSnapshot`, `isLoadingSnapshot`, `conflictMessage`, `lockedBy`, `revertError`, `revertFieldErrors`, `statusAnnouncement`, `openDrawer()`, `closeDrawer()`, `loadForRow()`, `loadMore()`, `setFilter()`, `resetFilters()`, `loadPointInTimeDiff()`, `clearPointInTimeDiff()`, `clearRevertFeedback()`, `revertField()`, `restoreSnapshot()`), `frozenSnapshots` (when `capabilities.frozen_snapshots` is `true`, projecting read-only Archive Mode rows, summaries, pagination, sorting, search, and verification state via `openSnapshot()`, `exitArchiveMode()`, `captureSnapshot()`, `signOffSnapshot()`, `exportSnapshot()`, `loadLiveDiff()`, and `deleteSnapshot()`), and `comments` (`UseTableCommentsReturn`: `openRowComments`, `openCellPopover`, `promotePopoverToDrawer`, `setColumnFilter`, `setStatusFilter`, `loadMore`, `refresh`, `closeComments`, `createComment`, `updateComment`, `deleteComment`, `resolveThread`, `reopenThread`, `markRowRead`, `searchMentionCandidates`) alongside `ai` (`canRowDrillDown`, `canOpenAssistant`, `canChartComposer`, `canTriageApprovals`, `canDiagnose`, `canCopyBrief`, `canAttachBriefSnapshot`, `canVoiceInput`, `canPromptLibrary`, `canSavePrompts`, `canSharePrompts`, `linkedTargetTables`, `previousRowDrillDownSnapshot`, `previousChartSnapshot`, `lastAppliedDrillDownSummary`, `summaryQueryState`, `chartPreviewError` — surfaced by `<TableAiChartPreview>` on `chartPreviewStatus === 'error'`, including `errors.unauthorized` on HTTP `403` — `briefSnapshot`, `ensureBriefSnapshot()`, `clearBriefSnapshot()`, `recordBriefCopy()`, `loadPromptLibrary()`, `selectPromptTemplate()`, `runPromptTemplate()`, `savePromptTemplate()`, `updatePromptTemplate()`, `deletePromptTemplate()`), while `queryBudgetExceeded`, `summaryBudgetExceeded`, and `importAssistBudgetExceeded` (`AiBudgetExceededInfo` with `scope`, `resetAt`, `retryAfter`, and locale/timezone-formatted `formattedResetAt`) expose token-budget exceedance state for custom headless UIs. When `AiConfig::columnVisibility(true)` and `TableConfig::columnVisibility(true)` are enabled (`ai.canColumnVisibility`), or when `AiConfig::columnLayout(true)` and at least one layout capability (`column_ordering`, `column_pinning`, `density_toggle`, `wrap_toggle`) are enabled (`ai.canColumnLayout`), `useServerTable` supplies `getUiSnapshot` / `applyUiSnapshot` to `useTableAi` so `ui_patch` proposals apply and undo `columnVisibility`, `ColumnSet` / `columnOrder`, `columnPinning`, `density`, `wrapMode`, and per-column `columnWrapModes` (also adjustable via `setColumnWrapMode(key, mode)`) without firing redundant data fetches on pure-UI changes; visibility, order, pinning, and density persist to `PreferenceStore` when not `'client'`/`'null'`, while wrap settings persist locally without hitting `POST /set`.
- **Break-glass PII unmasking (`useBreakGlassReveal` & `<TableBreakGlassRevealModal>`):** `useServerTable()` attaches `breakGlass` (provided automatically to `<MaskedTextCell>` via `TabulaCellEnvironment` and exported in `@tabula/headless`) with `openRevealPrompt`, `cancelRevealPrompt`, `validateReveal` (Precognition without `Idempotency-Key`), `submitReveal`, `remask`, `remaskAll`, `getReveal`, and `auditCopy`. Revealed plaintext is held strictly in a component-scoped `shallowRef<ReadonlyMap>` (never written to `TableRow.cells`, QueryClient caches, URL state, or Web Storage), automatically wipes on TTL expiration (`250ms` ticker active only while cells are unmasked), `window` `blur` / `visibilitychange` `hidden` (`blur_on_window_lose_focus`), `beforeprint` (`remask_on_print`), row removal or `_interactions` revocation, and scope teardown, and cleanly surfaces `403 step_up_auth_required` (with safe relative/same-origin `reauth_url` sanitization), `422` field errors, `429 pii_reveal_rate_limited` quota updates, and `503 audit_store_unavailable` fail-closed alerts inside `<TableBreakGlassRevealModal>`.
- **Saved import mapping profiles & safe transforms (`useTableImport` & `TableTransport.importPreview`):** When `capabilities.import_mapping_profiles` and `endpoints.import_profiles` are active, `useTableImport()` and `useServerTable()` expose `loadImportProfiles()`, `applyImportProfile()`, `clearImportProfile()`, `setImportTransforms()`, `setImportColumnDefaults()`, `setImportSheetMappings()`, `setImportMatchMode()`, `repreviewImport()`, `saveImportProfile()`, `updateImportProfile()`, and `deleteImportProfile()` alongside reactive `profiles`, `loadingProfiles`, `profilesLoaded`, `selectedProfileId`, `profileAutoMatched`, `profileMatchReason`, `profileMatchScore`, `suggestedProfiles`, `transforms`, `columnDefaults`, `sheetMappings`, `matchMode`, `dryRun`, `repreviewing`, `profileError`, and `profileWarnings`. `TableTransport.importPreview(endpoint, payload, options?)` accepts both multipart `FormData` uploads and JSON `ImportRepreviewPayload` requests (`import_token` + overrides) uniformly across `fetch`, `inertia`, and `tanstack-query`, while `<TableImportTransformEditor>` loads strictly on demand via `defineAsyncComponent()` inside `<TableImportModal>` (`0 KB` overhead when unused).
- **Opt-in AI workflow pre-fills:** `useTableAi` exposes `canExportPrefill`, `canSchedulePrefill`, `canAlertPrefill`, `pendingExportPrefill`, `pendingSchedulePrefill`, `pendingAlertPrefill`, `applyAiProposalAndStagePrefill()`, `clearPendingPrefill()`, and optional `intent` forwarding in `submitAiQuery(prompt, { mergeMode, intent })`; `<TableExportModal>` accepts `:prefill` (hydrating format/scope/columns/`xlsx_layout` without auto-submitting or touching DLP reasons) and `<DataTableContent>` hydrates `<TableScheduleModal>` and `<TableAlertsModal>` (or registered `'tabula:schedule-modal'` / `'tabula:alerts-modal'` overrides when supplied) while emitting `@clear-prefill`.
- **Multi-turn refinement state:** When multi-turn refinement is enabled, `useTableAi` exposes `canMultiTurn`, `maxTurns`, `conversationHistory`, `turnCount`, `stepBackToTurn(turnIndex)`, and `resetConversation({ restoreInitialState })`.
- **Multi-language AI composable state & 0 KB unused bundle impact:** `useTableAi` exposes `canMultiLanguage`, `lastAppliedLocale`, and `lastAppliedDir`, and accepts `{ responseLocale?: string | null }` on `submitAiQuery(prompt, options)` and `requestAiSummary(focusPrompt, options)` (forwarding `response_locale` only when `canMultiLanguage` is `true`). `applyAiProposal()`, `stepBackToTurn()`, `undoLastAiQuery()`, and `resetConversation()` keep `lastAppliedLocale` and `lastAppliedDir` synchronized across turns. Locale parsing/direction helpers in `resources/js/utils/locale.ts` (`normalizeBcp47Locale`, `primaryLanguageSubtag`, `isRtlLocale`, `resolveAiTextDirection`) are imported solely by the lazy-loaded AI components (`<TableAiAssistantBar>`, `<TableAiSummaryDrawer>`, `<TableAiImportSuggestions>`), adding **0 KB** to core/headless bundles when AI UI components are unused.

- **Additional lazy-loaded enterprise components (`resources/js/index.ts`):** `@tabula` exports `<TablePivotView>`, `<TableCurrencyControl>`, `<TableGroupByControl>`, `<TablePortalShell>`, `<TableFindReplaceBar>`, `<TableHygieneDrawer>`, and `<TableDuplicateClustersPanel>` via `defineAsyncComponent()` (`0 KB` initial bundle weight when unused). `<TableExportModal>` adds PDF paper/orientation selectors (when `allowOrientationSelection(true)` is enabled) and live data feed subscription management (`useTableFeeds`), while `<TableScheduleModal>` and `<TableAlertsModal>` render server-approved target pickers for enabled `slack`, `teams`, `webhook`, and `storage_drop` delivery channels.
- **Virtualized table helpers:** `virtualWindow` tracks the visible `{ start, end, total }` window, `scrollToRow(index)` scrolls even in proportional/scaled mode, `remeasure()` forces immediate re-measurement after un-observed height changes (such as late-loading images or external CSS), and `virtualChunkStats` exposes `{ loadedChunks, inflight, cachedRows }`.
- **Schema-drift column reconciliation (`reconcileColumnState`):** Whenever `onPayload` receives an updated `payload.schema`, `useServerTable` reconciles client `columnVisibility`, `columnOrder`, `columnPinning`, `columnSizing`, and `columnWrapModes` against incoming columns—keeping non-toggleable visible columns visible (`!col.toggleable && !col.hidden_by_default`), initializing newly added columns from `!col.hidden_by_default`, dropping deleted columns from `columnOrder` and `columnWrapModes`, filtering `columnPinning` to `pinnable === true`, validating safe `WrapMode` overrides, and clamping persisted widths to `[col.min_width ?? 40, col.max_width ?? 2000]`.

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

- **Dynamic per-key slots:** `#cell-{columnKey}`, `#header-{columnKey}`, `#filter-{filterKey}`, `#summary-{columnKey}` (receives `{ summaries, column, comparison }`), `#chart-{seriesKey}`.
- **Structural slots:** `#loading`, `#tabs`, `#toolbar`, `#toolbar-actions`, `#ai-bar`, `#ai-diagnostics`, `#ai-summary`, `#ai-action-confirm-modal`, `#ai-formatting-prompt`, `#ai-formatting-preview`, `#formatting-modal`, `#ai-saved-view`, `#ai-what-if`, `#filters`, `#filter-chips`, `#bulk-bar`, `#quick-create`, `#mobile-card`, `#row-detail`, `#row-actions`, `#action-dry-run-preview`, `#record-merge-modal` *(receives `{ table, merge, close }`)*, `#empty`, `#error`, `#pagination` *(note: `#scroll-footer` is defined on internal `<TableGrid>` to host the infinite-scroll sentinel inside `DataTableContent`, not forwarded on `<DataTable>`)*.

### Drag Column Resize, Drag Reorder & Stable `data-tabula-*` Hooks

`<TableGrid>` wires native pointer drag-resize handles (`data-tabula-resize-handle`), drag column reordering (`data-tabula-draggable-column`), external-file-only row/cell attachment drops (`hasExternalFileDrag()`, `[data-tabula-attachment-row-drop]`, `[data-tabula-attachment-cell]`, `[data-tabula-attachment-drawer]`), and deterministic DOM attributes across every widget (`data-tabula-table`, `data-tabula-scroll-container`, `data-tabula-theme`, `data-tabula-pin-edge="start|end"`, `data-tabula-row`, `data-tabula-cell`, `data-tabula-row-flash`, `data-tabula-loading-rows="true"` with `inert`/`opacity-0` live cell wrappers and `[data-tabula-cell-skeleton]` overlays during row refetches, `[data-tabula-skeleton-row]`, `[data-tabula-load-more-skeleton]`, `data-tabula-virtual-index`, `data-tabula-virtual-skeleton`, `data-tabula-infinite-sentinel`, `data-tabula-multiselect-overflow-trigger`, `data-tabula-multiselect-modal`, `data-tabula-toolbar`, `data-tabula-comparison-root`, `data-tabula-comparison-trigger`, `data-tabula-comparison-clear`, `data-tabula-comparison-hint`, `data-tabula-comparison-menu`, `data-tabula-comparison-mode`, `data-tabula-comparison-custom-start`, `data-tabula-comparison-custom-end`, `data-tabula-comparison-custom-error`, `data-tabula-comparison-custom-apply`, `data-tabula-comparison-announcement`, `data-tabula-variance-badge`, `data-tabula-variance-sentiment`, `data-tabula-variance-direction`, `data-tabula-variance-prior`, `data-tabula-comparison-sparkline`, `data-tabula-schedule-btn`, `data-tabula-schedule-modal`, `data-tabula-alerts-btn`, `data-tabula-alerts-modal`, `data-tabula-formatting-trigger`, `data-tabula-formatting-modal`, `data-tabula-filter`, `data-tabula-bulk-bar`, `data-tabula-batch-bar`, `data-tabula-batch-diff-panel`, `data-tabula-cell-diff`, `data-tabula-cell-revert`, `data-tabula-cell-ai-staged`, `data-tabula-dry-run`, `data-tabula-dry-run-counts`, `data-tabula-dry-run-impacts`, `data-tabula-dry-run-skipped-reasons`, `data-tabula-dry-run-samples`, `data-tabula-selection-drift`, `data-tabula-merge-modal`, `data-tabula-merge-diff-toggle`, `data-tabula-merge-close`, `data-tabula-merge-table`, `data-tabula-merge-master-option`, `data-tabula-merge-field`, `data-tabula-merge-cell`, `data-tabula-merge-strategy-option`, `data-tabula-merge-custom-toggle`, `data-tabula-merge-custom-input`, `data-tabula-merge-impact`, `data-tabula-merge-refresh-preview`, `data-tabula-merge-approval-notice`, `data-tabula-merge-approval-note`, `data-tabula-merge-confirm-input`, `data-tabula-merge-cancel`, `data-tabula-merge-commit`, `data-tabula-pagination`, `data-tabula-stop-row-click`, `data-tabula-sub-table-key`, `data-tabula-ai-query-trigger`, `data-tabula-ai-prompts-trigger`, `data-tabula-ai-prompts-toolbar-trigger`, `data-tabula-ai-diagnose-open`, `data-tabula-ai-diagnose-trigger`, `data-tabula-ai-diagnose-action`, `data-tabula-ai-diagnose-row-selection`, `data-tabula-ai-diagnose-empty`, `data-tabula-ai-formula-trigger`, `data-tabula-ai-investigate-trigger`, `data-tabula-ai-summarize-trigger`, `data-tabula-ai-triage-trigger`, `data-tabula-ai-batch-trigger`, `data-tabula-ai-what-if-trigger`, `data-tabula-ai-assistant-bar`, `data-tabula-ai-voice-toggle`, `data-tabula-ai-voice-status`, `data-tabula-ai-voice-mode`, `data-tabula-ai-voice-stop`, `data-tabula-ai-voice-error`, `data-tabula-ai-prompt-popover`, `data-tabula-ai-template-form`, `data-tabula-ai-thread`, `data-tabula-ai-thread-toggle`, `data-tabula-ai-thread-list`, `data-tabula-ai-thread-turn`, `data-tabula-ai-thread-limit-notice`, `data-tabula-ai-turn-undo`, `data-tabula-ai-reset-conversation`, `data-tabula-ai-response-locale`, `data-tabula-ai-explanation`, `data-tabula-ai-ambiguities`, `data-tabula-ai-applied-explanation`, `data-tabula-ai-pin-preview`, `data-tabula-ai-pin-row`, `data-tabula-ai-compare-preview`, `data-tabula-compare-modal`, `data-tabula-ai-drill-down-preview`, `data-tabula-ai-diagnostics-panel`, `data-tabula-ai-chart-preview`, `data-tabula-chart-composed`, `data-tabula-chart-ai-badge`, `data-tabula-chart-type-switch`, `data-tabula-chart-remove`, `data-tabula-ai-action-modal`, `data-tabula-ai-prefill-preview`, `data-tabula-ai-prefill-kind`, `data-tabula-ai-prefill-chip`, `data-tabula-ai-apply-prefill`, `data-tabula-ai-apply-filters-only`, `data-tabula-ai-prefill-banner`, `data-tabula-ai-prefill-reset`, `data-tabula-ai-summary-drawer`, `data-tabula-ai-drawer-tab`, `data-tabula-ai-summary-content`, `data-tabula-ai-triage-panel`, `data-tabula-ai-triage-handoff-notice`, `data-tabula-ai-what-if-drawer`, `data-tabula-ai-import-suggestions`, `data-tabula-ai-import-warnings`, `data-tabula-ai-outlier-cards`, `data-tabula-ai-formatting-prompt`, `data-tabula-ai-formatting-preview`, `data-tabula-ai-formula-prompt`, `data-tabula-formula-modal`, `data-tabula-ai-saved-view-trigger`, `data-tabula-ai-saved-view-modal`, `data-tabula-ai-query-to-view`, `data-tabula-quick-create-ai-trigger`, `data-tabula-quick-create-ai-panel`, `data-tabula-quick-create-ai-banner`, `data-tabula-ai-budget-exceeded`, `data-tabula-import-profiles`, `data-tabula-import-profile-select`, `data-tabula-import-profile-auto-badge`, `data-tabula-import-profile-save-toggle`, `data-tabula-import-profile-form`, `data-tabula-import-profile-delete`, `data-tabula-import-match-mode`, `data-tabula-import-dry-run`, `data-tabula-import-repreview`, `data-tabula-import-transform-editor`, `data-tabula-import-transform-rule`, `data-tabula-import-column-default`, `data-tabula-import-profile-warnings`, `data-tabula-break-glass-trigger`, `data-tabula-break-glass-modal`, `data-tabula-break-glass-plaintext`, `data-tabula-break-glass-print-fallback`, `data-tabula-break-glass-countdown`, `data-tabula-break-glass-hide`, `data-tabula-break-glass-copy`, `data-tabula-row-history`, `data-tabula-context-item="change_history"`, `data-tabula-history-drawer`, `data-tabula-history-drawer-prev`, `data-tabula-history-drawer-next`, `data-tabula-history-drawer-close`, `data-tabula-history-panel`, `data-tabula-history-filter-column`, `data-tabula-history-filter-actor`, `data-tabula-history-filter-event`, `data-tabula-history-refresh`, `data-tabula-history-snapshot-diff`, `data-tabula-history-snapshot-truncated`, `data-tabula-history-snapshot-changed-only`, `data-tabula-history-snapshot-restore-btn`, `data-tabula-history-snapshot-field`, `data-tabula-history-entry`, `data-tabula-history-approval-badge`, `data-tabula-history-change`, `data-tabula-history-redacted`, `data-tabula-history-revert-field`, `data-tabula-history-compare`, `data-tabula-history-restore-snapshot`, `data-tabula-history-load-more`, `data-tabula-history-confirm-dialog`, `data-tabula-history-approval-required`, `data-tabula-history-reason-input`, `data-tabula-history-ticket-input`, `data-tabula-history-confirm-submit`, `data-tabula-frozen-open`, `data-tabula-frozen-banner`, `data-tabula-frozen-integrity`, `data-tabula-frozen-lock-badge`, `data-tabula-frozen-signoff-btn`, `data-tabula-frozen-export-btn`, `data-tabula-frozen-diff-btn`, `data-tabula-frozen-exit-btn`, `data-tabula-frozen-modal`, `data-tabula-frozen-diff-modal`, `data-tabula-row-comment-badge`, `data-tabula-row-comment-unread`, `data-tabula-cell-comment-indicator`, `data-tabula-cell-comment-state`, `data-tabula-cell-comment-unread`, `data-tabula-comments-drawer`, `data-tabula-cell-comment-popover`, `data-tabula-comment-thread`, `data-tabula-mention-input`, `data-tabula-mention-dropdown`, `data-tabula-context-item`, and more) for styling and Playwright E2E selectors (`ui.comparisonControl`, `ui.varianceBadge`, `ui.attachmentCell`, `ui.attachmentDrawer`, `ui.attachmentDropzone`, `ui.dryRunPreview`, `ui.mergeModal`, `ui.bulkPartialFailureNotice`, `ui.scheduleModal`, `ui.alertsModal`, `ui.importProfiles`, `ui.importTransformEditor`, `ui.breakGlassModal`, `ui.historyDrawer`, `ui.historyPanel`, `ui.frozenBanner`, `ui.frozenModal`, `ui.frozenDiffModal`, `ui.commentsDrawer`, and `ui.commentsPopover` also theme their respective widgets). When AI responses carry `response_locale` / `response_dir`, those AI reply containers (including per-turn thread explanations) bind `:lang` and `:dir` per reply (with `dir="auto"` inputs, `<bdi>` isolation for turn prompts/chip values/metrics/dropped keys, and `rtl:rotate-180` directional arrows) independently of the surrounding table direction.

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
- `@media print` rules in `tabula.css` automatically hide `[data-tabula-toolbar]`, filters, pagination, bulk bars, and action buttons while keeping `<thead>`/`<tfoot>` groups intact and preventing split table rows (`break-inside: avoid`). Break-glass revealed `<MaskedTextCell>` values also hide via `print:hidden` alongside a masked `[data-tabula-break-glass-print-fallback]` (`hidden print:inline`) and wipe plaintext on `beforeprint` when `remask_on_print` is enabled.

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

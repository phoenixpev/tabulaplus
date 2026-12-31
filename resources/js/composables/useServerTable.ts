import {
    computed,
    nextTick,
    onScopeDispose,
    shallowRef,
    toValue,
    watch,
    type Component,
    type MaybeRefOrGetter,
    type Ref,
} from 'vue'
import { router } from '@inertiajs/vue3'
import {
    columnFilteringFeature,
    columnOrderingFeature,
    columnPinningFeature,
    columnResizingFeature,
    columnSizingFeature,
    columnVisibilityFeature,
    createColumnHelper,
    functionalUpdate,
    globalFilteringFeature,
    rowExpandingFeature,
    rowPaginationFeature,
    rowPinningFeature,
    rowSelectionFeature,
    rowSortingFeature,
    tableFeatures,
    useTable,
    type ColumnDef,
    type ColumnFiltersState,
    type ColumnOrderState,
    type ColumnPinningState,
    type ColumnResizeDirection,
    type ColumnSizingState,
    type ColumnVisibilityState,
    type ExpandedState,
    type PaginationState,
    type RowPinningState,
    type RowSelectionState,
    type SortingState,
} from '@tanstack/vue-table'
import {
    computeDateWindowRange,
    formatUtcIsoDate,
    resolveHttpErrorMessage,
    shiftDateWindowRange,
    toIsoDateString,
    translate,
} from '../formatters'
import { useTabulaContext } from '../plugin'
import { resolveComponentFromRegistries } from '../registry/unwrapComponent'
import { createDefaultHttpClient } from '../transports/httpClient'
import { resolveTransport } from '../transports/resolveTransport'
import {
    TableHttpError,
    buildFilterOptionsUrl,
    buildRowDetailsUrl,
    buildTableGetUrl,
    generateIdempotencyKey,
    registerServerTableRuntimeBridge,
    type ExternalRowSource,
} from '../transports/types'
import {
    VALID_WRAP_MODES,
    isSafePreferenceKey,
    mergeColumnOrder,
    reconcileFormattingRules,
    resolveInitialOrder,
    resolveInitialPinning,
    resolveInitialVisibility,
    sanitizeWrapModes,
    toTanStackPinning,
} from '../utils/columnPreferences'
import { copyTextToClipboard, formatRowsForClipboard } from '../utils/clipboard'
import {
    buildClearChartCrossFilterPatch,
    isChartCrossFilterActive as checkChartCrossFilterActive,
    resolveActiveChartBucketKeys,
    resolveChartPointFilterPatch,
} from '../utils/chartCrossFilter'
import { escapeSelectorAttr, isTypingTarget, readDocumentHidden } from '../utils/dom'
import { formatFilterChipValue } from '../utils/filterChips'
import { stripTransientFormattingRule } from '../utils/formattingRules'
import { resolveModePerPageConfig } from '../utils/gridPagination'
import { getColumnPinZone } from '../utils/gridPinning'
import { isPlainRecord } from '../utils/guards'
import { isAbortError } from '../utils/http'
import { parseNumericPx } from '../utils/layout'
import {
    cleanFilterMap,
    cloneQueryState,
    isEmptyFilterValue,
    normalizeCurrencyParam,
    normalizeGroupByLevels,
    resetFingerprint,
    sanitizeViewOptions,
    toNonPaginatedQueryState,
} from '../utils/queryState'
import { sanitizeSafeUrl } from '../utils/url'
import { registerFormulaBridge } from '../utils/formulaBridge'
import {
    computeScrollTopForRow,
    computeVirtualMetrics,
    DEFAULT_VIRTUAL_OVERSCAN,
    registerVirtualGridBridge,
    VIRTUAL_ROW_HEIGHT_BY_DENSITY,
    type VirtualGridScroller,
    type VirtualRenderRange,
} from '../utils/virtualScroll'
import type {
    AiUiSnapshot,
    ClipboardFormat,
    ClipboardScope,
    RowPinningBatchOperation,
    RowPinningUndoSnapshot,
    ComposedAiChartEntry,
    CreateShareableSnapshotOptions,
    PivotDrillThroughPayload,
    RowDrillDownExecution,
    RowDrillDownExecutionResult,
    RowDrillDownFocusTarget,
    RowDrillDownUndoSnapshot,
    SaveViewInput,
    ServerTableColumnMeta,
    ServerTableFeatures,
    TabulaTranslator,
    UpdateViewInput,
    UseFrozenSnapshotsReturn,
    UseServerTableOptions,
    UseServerTableReturn,
    VirtualChunkStats,
    VirtualWindowState,
} from '../types/components'
import type {
    EvaluatedRowFormatting,
    FormattingEvalContext,
} from '../utils/conditionalFormatting'
import type {
    ActionSchema,
    ColumnSchema,
    ComparisonMode,
    DatePeriod,
    FilterOption,
    IncludeSection,
    PinPosition,
    TableDensity,
    TableSchema,
    TableViewModeSchema,
    WrapMode,
} from '../types/schema'
import type {
    ActiveFilterChip,
    FilterValue,
    SortClause,
    TableQueryState,
    ViewOptionValue,
} from '../types/state'
import type {
    KeydownDelegateOptions,
    TransportConnection,
    WriteRequestOptions,
} from '../types/transport'
import type {
    AiChartPreviewPayload,
    AiChartProposalSpec,
    AiChartType,
    AuditAiBriefCopyResponse,
    BatchComponentInteractionResponse,
    ComparisonMeta,
    ConditionalFormattingRule,
    CreateSnapshotResponse,
    DeleteViewResponse,
    FilterOptionsResponse,
    FrozenSnapshotViewPayload,
    PaginationMeta,
    PivotPayload,
    RowDetailPayload,
    SavedViewSchema,
    SavedViewStateSchema,
    SaveViewResponse,
    SetOperationPayload,
    TableChartPoint,
    TableChartSeries,
    TableFxMeta,
    TableGroupItem,
    TableInitialPayload,
    TableRefreshPayload,
    TableRow,
    TransientConditionalFormattingRule,
    TableSummaries,
} from '../types/wire'
import {
    buildSchemaDefaultColumnState,
    resolveDefaultWrapMode,
    useClientPreferences,
} from './useClientPreferences'
import { useBatchCellEditing } from './useBatchCellEditing'
import { useBreakGlassReveal } from './useBreakGlassReveal'
import { useComponentInteractions } from './useComponentInteractions'
import { useEchoBroadcast } from './useEchoBroadcast'
import { useFrozenSnapshots } from './useFrozenSnapshots'
import { tableSearchCoordinator } from './useFederatedTableSearch'
import { useRowLocking } from './useRowLocking'
import { useChangeHistory } from './useChangeHistory'
import { useTableActions } from './useTableActions'
import { useTableComments } from './useTableComments'
import { useTableAttachments } from './useTableAttachments'
import { useTableExport } from './useTableExport'
import { useTableHygiene } from './useTableHygiene'
import { useTableImport } from './useTableImport'
import { isViewModeDatePaginated, useTableAi } from './useTableAi'
import { tableLinkBus } from './useTableLinkBus'
import { parseUrlQueryState, useUrlStateCoordinator } from './useUrlStateCoordinator'

const warnedMissingCellKeys = new Set<string>()
const warnedMissingViewKeys = new Set<string>()
const EMPTY_EVALUATED_FORMATTING: ReadonlyMap<string, EvaluatedRowFormatting> = new Map()
const PIVOT_DRILL_THROUGH_KEYS = new Set([
    'filters',
    'queryParams',
    'rowKeys',
    'colKeys',
    'measureKey',
])

interface RegisteredKeydownDelegate {
    handler: (event: KeyboardEvent) => boolean | void
    priority: number
    allowWithoutKeyboardNav: boolean
    seq: number
}

function isPivotDrillThroughPayload(
    input: PivotDrillThroughPayload | Record<string, FilterValue | undefined>,
): input is PivotDrillThroughPayload {
    if (!isPlainRecord(input) || !Object.hasOwn(input, 'filters')) {
        return false
    }
    if (!isPlainRecord(input['filters'])) {
        return false
    }
    return Object.keys(input).every((key) => PIVOT_DRILL_THROUGH_KEYS.has(key))
}

export const serverTableFeatures: ServerTableFeatures = tableFeatures({
    rowPaginationFeature,
    rowSortingFeature,
    columnFilteringFeature,
    globalFilteringFeature,
    columnVisibilityFeature,
    columnOrderingFeature,
    columnPinningFeature,
    columnSizingFeature,
    columnResizingFeature,
    rowExpandingFeature,
    rowPinningFeature,
    rowSelectionFeature,
    columnMeta: {} as ServerTableColumnMeta,
})

function mergeRowsByKey<TRow extends TableRow>(
    existing: readonly TRow[],
    incoming: readonly TRow[],
): TRow[] {
    const merged = [...existing]
    const indexByKey = new Map<string, number>()
    merged.forEach((row, idx) => indexByKey.set(row._key, idx))

    for (const row of incoming) {
        const existingIdx = indexByKey.get(row._key)
        if (existingIdx !== undefined) {
            merged[existingIdx] = row
        } else {
            indexByKey.set(row._key, merged.length)
            merged.push(row)
        }
    }

    return merged
}

function rowSignature(row: TableRow): string {
    if (row._version !== undefined && row._version !== null && row._version !== '') {
        return String(row._version)
    }
    return JSON.stringify(row.cells)
}

function readDeepLinkParam(
    search: string,
    prefix: string | null,
    key: 'highlight' | 'open',
): string | null {
    if (!search) {
        return null
    }
    const params = new URLSearchParams(search.startsWith('?') ? search.slice(1) : search)
    const direct = prefix ? params.get(`${prefix}[${key}]`) : params.get(key)
    if (direct !== null && direct !== '') {
        return direct
    }
    const unprefixed = params.get(key)
    return unprefixed !== null && unprefixed !== '' ? unprefixed : null
}

function extractInitialRowPinning(rows: readonly TableRow[]): RowPinningState {
    const top: string[] = []
    const bottom: string[] = []
    for (const row of rows) {
        if (row._pinned === 'top') {
            top.push(row._key)
        } else if (row._pinned === 'bottom') {
            bottom.push(row._key)
        }
    }
    return { top, bottom }
}

function buildArchiveSchemaOverlay<TCells extends Record<string, unknown>>(
    base: TableSchema,
    payload: FrozenSnapshotViewPayload<TCells> | null,
): TableSchema {
    const liveColsByKey = new Map(base.columns.map((col) => [col.key, col]))
    const archiveColumns: ColumnSchema[] = (payload?.columns ?? []).map((frozenCol) => {
        const liveCol = liveColsByKey.get(frozenCol.key)
        const isMasked =
            frozenCol.masked ||
            frozenCol.component === 'tabula:masked-text' ||
            liveCol?.component.name === 'tabula:masked-text'
        if (liveCol) {
            const safeProps = isMasked
                ? { ...liveCol.component.props, revealable: false }
                : { ...liveCol.component.props }
            return {
                ...liveCol,
                label: frozenCol.label,
                align: frozenCol.align,
                sortable: frozenCol.sortable,
                toggleable: false,
                hidden_by_default: false,
                pinnable: false,
                component: {
                    ...liveCol.component,
                    name: frozenCol.component,
                    props: safeProps,
                    interactions: [],
                },
            }
        }
        return {
            key: frozenCol.key,
            label: frozenCol.label,
            description: null,
            unit: null,
            dynamic: false,
            align: frozenCol.align,
            sortable: frozenCol.sortable,
            nulls: null,
            searchable: true,
            toggleable: false,
            hidden_by_default: false,
            pinnable: false,
            default_pin: null,
            width: null,
            min_width: null,
            max_width: null,
            resizable: false,
            component: {
                name: frozenCol.component,
                props: isMasked ? { revealable: false } : {},
                interactions: [],
            },
            meta: {},
        }
    })

    return {
        ...base,
        pagination_mode: 'offset',
        virtualization: null,
        view_modes: base.view_modes.filter((mode) => mode.key === 'table'),
        group_by_options: [],
        max_group_levels: 1,
        column_groups: [],
        column_sets: [],
        charts_enabled: false,
        tabs: [],
        filter_presets: [],
        filters: [],
        header_actions: [],
        row_actions: [],
        bulk_actions: [],
        quick_create: null,
        row_component: null,
        lock_config: null,
        reorder_config: null,
        exports: null,
        imports: null,
        scheduled_reports: null,
        alerts: null,
        conditional_formatting: null,
        formulas: null,
        fx: null,
        hygiene: null,
        ai: null,
        printable_config: null,
        command_palette: false,
        broadcast: null,
        empty_state: {
            ...base.empty_state,
            action: null,
        },
        columns: archiveColumns,
        selection: {
            ...base.selection,
            enabled: false,
            select_all_matching: false,
            pin_selected_rows: false,
        },
        capabilities: {
            ...base.capabilities,
            search: true,
            component_interactions: false,
            batch_cell_editing: false,
            row_selection: false,
            select_all_matching: false,
            selection_summaries: false,
            reorderable: false,
            saved_views: false,
            shared_views: false,
            shareable_snapshots: false,
            scheduled_reports: false,
            table_alerts: false,
            printable: false,
            exports: false,
            imports: false,
            row_expanding: false,
            row_pinning: false,
            context_menu: false,
            column_visibility: false,
            column_ordering: false,
            column_pinning: false,
            column_resizing: false,
            conditional_formatting: false,
            formula_columns_manage: false,
            ai_query: false,
            ai_summarize: false,
            ai_import_assist: false,
            ai_column_visibility: false,
            ai_column_layout: false,
            ai_pin_rows: false,
            ai_compare_rows: false,
            ai_actions: false,
            ai_bulk_actions: false,
            ai_batch_edits: false,
            ai_quick_create: false,
            ai_export_prefill: false,
            ai_schedule_prefill: false,
            ai_alert_prefill: false,
            ai_view_navigation: false,
            ai_what_if_simulation: false,
            ai_conditional_formatting: false,
            ai_formula_columns: false,
            ai_saved_views: false,
            ai_outlier_investigation: false,
            ai_row_drill_down: false,
            ai_approval_triage: false,
            ai_diagnostics: false,
            ai_chart_composer: false,
            ai_copyable_brief: false,
            ai_prompt_library: false,
            multi_level_grouping: false,
            pivot_view: false,
            chart_cross_filter: false,
            fx_normalization: false,
            range_selection: false,
            fill_handle: false,
            multi_cell_paste: false,
            find_replace: false,
            find_replace_edit: false,
            data_hygiene: false,
            duplicate_detection: false,
            frozen_snapshots: true,
        },
    }
}

function extractInitialPinnedRowCache<TRow extends TableRow>(
    rowsList: readonly TRow[],
): Record<string, TRow> {
    const cache: Record<string, TRow> = {}
    for (const row of rowsList) {
        if (row._pinned === 'top' || row._pinned === 'bottom') {
            cache[row._key] = row
        }
    }
    return cache
}

export function useServerTable<
    TCells extends Record<string, unknown> = Record<string, unknown>,
>(
    initialSource: MaybeRefOrGetter<TableInitialPayload<TCells>>,
    options: UseServerTableOptions<TCells> = {},
): UseServerTableReturn<TCells> {
    const pluginContext = useTabulaContext()
    const initialSnapshot = toValue(initialSource)

    const liveSchema = shallowRef<TableSchema>(initialSnapshot.schema)
    const liveEndpoints = shallowRef(initialSnapshot.endpoints)
    const schemaHash = shallowRef(initialSnapshot.schema_hash)
    const queryState = shallowRef<TableQueryState>(cloneQueryState(initialSnapshot.state))
    const searchInput = shallowRef<string>(initialSnapshot.state.search)

    const density = shallowRef<TableDensity>(
        initialSnapshot.dynamic.preferences.density ?? initialSnapshot.schema.default_density,
    )
    const wrapMode = shallowRef<WrapMode>(
        initialSnapshot.dynamic.preferences.columns.wrap_mode ??
            resolveDefaultWrapMode(initialSnapshot.schema),
    )
    const columnWrapModes = shallowRef<Record<string, WrapMode>>(
        sanitizeWrapModes(
            initialSnapshot.dynamic.preferences.columns.wrap_modes,
            new Set(initialSnapshot.schema.columns.map((col) => col.key)),
        ),
    )
    const columnVisibility = shallowRef<ColumnVisibilityState>(
        resolveInitialVisibility(initialSnapshot),
    )
    const columnOrder = shallowRef<ColumnOrderState>(resolveInitialOrder(initialSnapshot))
    const columnPinning = shallowRef<ColumnPinningState>(resolveInitialPinning(initialSnapshot))
    const columnSizing = shallowRef<ColumnSizingState>({
        ...(initialSnapshot.dynamic.preferences.columns.widths ?? {}),
    })
    const expanded = shallowRef<ExpandedState>({})
    const rowPinning = shallowRef<RowPinningState>(extractInitialRowPinning(initialSnapshot.data))
    const pinnedRowCache = shallowRef<Record<string, TableRow<TCells>>>(
        extractInitialPinnedRowCache(initialSnapshot.data),
    )
    const rowSelection = shallowRef<RowSelectionState>({})
    const manuallyUnpinnedKeys = new Set<string>()
    let currentTableName = initialSnapshot.schema.name

    const activeViewId = shallowRef<string | null>(initialSnapshot.state.view ?? null)
    const localServerViews = shallowRef<readonly SavedViewSchema[] | null>(null)
    const isSavingView = shallowRef(false)
    const viewError = shallowRef<string | null>(null)
    let lastViewMutationError: unknown = null

    const personalFormattingRules = shallowRef<readonly ConditionalFormattingRule[]>(
        reconcileFormattingRules(
            initialSnapshot.dynamic.preferences.formatting_rules,
            initialSnapshot.schema,
        ),
    )
    const draftFormattingRules = shallowRef<readonly ConditionalFormattingRule[] | null>(null)
    const ephemeralFormattingRules = shallowRef<readonly TransientConditionalFormattingRule[]>([])
    const isSavingFormatting = shallowRef(false)
    const formattingError = shallowRef<string | null>(null)
    const formattingModule = shallowRef<typeof import('../utils/conditionalFormatting') | null>(null)
    let formattingLoadPromise: Promise<void> | null = null
    let resetAiFormattingState: (() => void) | null = null
    let closeChangeHistoryDrawer: (() => void) | null = null
    let clearAttachmentCache: (() => void) | null = null
    let closeHygieneDrawer: (() => void) | null = null
    let refreshHygieneIfOpen: (() => void) | null = null
    let isHygieneDrawerOpenRef: Readonly<Ref<boolean>> | null = null

    function cloneFormattingRule(rule: ConditionalFormattingRule): ConditionalFormattingRule {
        return JSON.parse(JSON.stringify(rule)) as ConditionalFormattingRule
    }

    function extractHttpValidationMessage(err: unknown): string {
        if (err instanceof TableHttpError) {
            const firstFieldError = Object.values(err.errors)
                .flat()
                .find((msg) => typeof msg === 'string' && msg.trim() !== '')
            if (firstFieldError) {
                return firstFieldError
            }
            return resolveHttpErrorMessage(err, liveSchema.value, pluginContext.t, 'errors.generic')
        }
        return resolveHttpErrorMessage(err, liveSchema.value, pluginContext.t, 'errors.generic')
    }

    async function preloadFormattingEvaluator(): Promise<void> {
        if (formattingModule.value !== null) {
            return
        }
        if (formattingLoadPromise !== null) {
            await formattingLoadPromise
            return
        }
        formattingLoadPromise = import('../utils/conditionalFormatting')
            .then((mod) => {
                formattingModule.value = mod
            })
            .catch((err) => {
                formattingLoadPromise = null
                throw err
            })
        await formattingLoadPromise
    }

    const rowDetailsCache = shallowRef<Record<string, RowDetailPayload>>({})
    const loadingDetailKeys = shallowRef<ReadonlySet<string>>(new Set())
    const detailErrors = shallowRef<Record<string, string>>({})
    const activeDrawerRowKey = shallowRef<string | null>(null)
    const detailFocusTarget = shallowRef<RowDrillDownFocusTarget | null>(null)
    const drillDownRowCache = shallowRef<Record<string, TableRow<TCells>>>({})
    const explicitLinkBusRow = shallowRef<TableRow<TCells> | null>(null)
    const detailControllers = new Map<string, AbortController>()

    const filterOptionsCache = shallowRef<Record<string, readonly FilterOption[]>>({})
    const loadingFilterOptions = shallowRef<ReadonlySet<string>>(new Set())
    const filterOptionsHasMore = shallowRef<Record<string, boolean>>({})
    const filterOptionsError = shallowRef<Record<string, string>>({})
    const filterOptionControllers = new Map<string, AbortController>()

    const accumulatedRows = shallowRef<readonly TableRow<TCells>[]>(initialSnapshot.data)
    const isAppendingLoadMore = shallowRef(false)
    let lastAppendedCursor: string | null = initialSnapshot.state.cursor ?? null
    let prevResetKey = resetFingerprint(initialSnapshot.state)

    const manualPollingPaused = shallowRef(false)
    const isDocumentHidden = shallowRef(readDocumentHidden())
    const activeOverlays = shallowRef<ReadonlySet<string>>(new Set())

    const recentlyUpdatedKeys = shallowRef<ReadonlySet<string>>(new Set())
    const recentlyAddedKeys = shallowRef<ReadonlySet<string>>(new Set())
    const focusedRowKey = shallowRef<string | null>(null)
    const isLinkedEmpty = shallowRef(false)
    const isChartsExpanded = shallowRef<boolean>(
        initialSnapshot.schema.charts_enabled &&
            Object.keys(initialSnapshot.charts ?? {}).length > 0,
    )
    const composedCharts = shallowRef<readonly ComposedAiChartEntry[]>([])
    const resolvedFingerprintByPreview = new WeakMap<AiChartPreviewPayload, string>()
    let chartRefreshEpoch = 0
    const chartAffectingFingerprint = computed<string>(() =>
        JSON.stringify({
            search: queryState.value.search,
            filters: queryState.value.filters,
            tab: queryState.value.tab,
            filter_presets: queryState.value.filter_presets,
            group_by: queryState.value.group_by,
            date_start: queryState.value.date_start ?? null,
            date_end: queryState.value.date_end ?? null,
            date_period: queryState.value.date_period ?? null,
            currency: normalizeCurrencyParam(queryState.value.currency) ?? null,
        }),
    )
    const isCommandPaletteOpen = shallowRef(false)
    const localOrderedKeys = shallowRef<readonly string[] | null>(null)
    const isReordering = shallowRef(false)
    const reorderAnnouncement = shallowRef('')
    const highlightedRowKey = shallowRef<string | null>(
        typeof window !== 'undefined' && options.syncUrl !== false
            ? readDeepLinkParam(
                  window.location.search,
                  initialSnapshot.schema.url_param_prefix,
                  'highlight',
              )
            : null,
    )

    let searchTimer: ReturnType<typeof setTimeout> | undefined
    let pollTimer: ReturnType<typeof setInterval> | undefined
    let flashTimer: ReturnType<typeof setTimeout> | undefined
    let highlightTimer: ReturnType<typeof setTimeout> | undefined
    let hasPublishedLinkSelection = false
    let lastDrillDownViaFallbackDrawer = false
    let skipLinkWatchSnapshot: {
        selectedKey: string | null
        focusedKey: string | null
    } | null = null
    let prevRowSnapshots =
        options.flashUpdatedRows === false
            ? new Map<string, string>()
            : new Map<string, string>(
                  initialSnapshot.data.map((row) => [row._key, rowSignature(row)]),
              )

    function clearPendingSearchTimer(): void {
        if (searchTimer !== undefined) {
            clearTimeout(searchTimer)
            searchTimer = undefined
        }
    }

    function clearPollTimer(): void {
        if (pollTimer !== undefined) {
            clearInterval(pollTimer)
            pollTimer = undefined
        }
    }

    function clearFlashTimer(): void {
        if (flashTimer !== undefined) {
            clearTimeout(flashTimer)
            flashTimer = undefined
        }
    }

    function clearHighlightTimer(): void {
        if (highlightTimer !== undefined) {
            clearTimeout(highlightTimer)
            highlightTimer = undefined
        }
    }

    function flashRowKeys(updatedKeys: readonly string[], addedKeys: readonly string[]): void {
        if (updatedKeys.length === 0 && addedKeys.length === 0) {
            return
        }
        recentlyUpdatedKeys.value = new Set(updatedKeys)
        recentlyAddedKeys.value = new Set(addedKeys)
        clearFlashTimer()
        flashTimer = setTimeout(() => {
            recentlyUpdatedKeys.value = new Set()
            recentlyAddedKeys.value = new Set()
            flashTimer = undefined
        }, 2000)
    }

    onScopeDispose(() => {
        clearPendingSearchTimer()
        clearPollTimer()
        clearFlashTimer()
        clearHighlightTimer()
        abortAllInflightChunks()
        for (const controller of detailControllers.values()) {
            controller.abort()
        }
        detailControllers.clear()
        for (const controller of filterOptionControllers.values()) {
            controller.abort()
        }
        filterOptionControllers.clear()
        if (hasPublishedLinkSelection) {
            tableLinkBus.clear(liveSchema.value.name)
            hasPublishedLinkSelection = false
        }
    })

    const liveSchemaRef = computed(() => liveSchema.value)
    const liveEndpointsRef = computed(() => liveEndpoints.value)
    const liveQueryState = computed(() => queryState.value)

    const httpClient = options.httpClient ?? pluginContext.httpClient ?? createDefaultHttpClient()
    const frozenSnapshots = useFrozenSnapshots<TCells>({
        schema: liveSchemaRef,
        endpoints: liveEndpointsRef,
        liveQueryState,
        httpClient,
        pluginTranslator: pluginContext.t,
        onError: options.onError,
    })
    const isFrozenArchiveMode = frozenSnapshots.isArchiveMode
    const archiveSearchInput = shallowRef('')

    const MAX_VIRTUAL_CHUNKS = 60
    const isVirtualized = computed<boolean>(
        () =>
            !isFrozenArchiveMode.value &&
            liveSchema.value.virtualization?.enabled === true &&
            liveSchema.value.pagination_mode === 'none',
    )
    const virtualChunkSize = computed<number>(() => {
        const raw = liveSchema.value.virtualization?.chunk_size ?? 200
        return Math.max(50, Math.min(1000, Math.floor(raw)))
    })

    const chunkCache = new Map<number, readonly TableRow<TCells>[]>()
    const chunkCacheVersion = shallowRef(0)
    const inflightChunkControllers = new Map<number, AbortController>()
    const inflightVersion = shallowRef(0)
    let virtualQueryEpoch = 0
    // Row index the keyboard focus is travelling to while its chunk is still loading.
    let pendingFocusIndex: number | null = null
    let awaitingChunk0Response = false
    let registeredScroller: VirtualGridScroller | null = null
    const headlessScrollTop = shallowRef(0)

    function resolveHeadlessRowHeight(): number {
        const configured = liveSchema.value.virtualization?.row_height
        if (typeof configured === 'number' && Number.isFinite(configured) && configured > 0) {
            return configured
        }
        return (
            VIRTUAL_ROW_HEIGHT_BY_DENSITY[density.value] ??
            VIRTUAL_ROW_HEIGHT_BY_DENSITY.comfortable
        )
    }

    function resolveHeadlessViewportHeight(): number {
        return parseNumericPx(liveSchema.value.max_height) ?? 600
    }

    const initialVirtEnabled =
        initialSnapshot.schema.virtualization?.enabled === true &&
        initialSnapshot.schema.pagination_mode === 'none'
    const initialVirtTotal =
        initialSnapshot.meta.mode === 'none'
            ? (initialSnapshot.meta.virtual?.total ?? initialSnapshot.meta.total)
            : initialSnapshot.data.length
    const initialVirtMetrics = initialVirtEnabled
        ? computeVirtualMetrics({
              total: initialVirtTotal,
              rowHeight: resolveHeadlessRowHeight(),
              viewportHeight: resolveHeadlessViewportHeight(),
              scrollTop: 0,
              overscan: DEFAULT_VIRTUAL_OVERSCAN,
          })
        : null
    const renderRange = shallowRef<VirtualRenderRange>({
        visibleStart: initialVirtMetrics?.visibleStart ?? 0,
        visibleEnd: initialVirtMetrics?.visibleEnd ?? 0,
        renderStart: initialVirtMetrics?.renderStart ?? 0,
        renderEnd: initialVirtMetrics?.renderEnd ?? 0,
    })

    if (initialVirtEnabled) {
        chunkCache.set(0, initialSnapshot.data)
        chunkCacheVersion.value = 1
    }

    function touchChunkInLru(chunkIndex: number): void {
        const existing = chunkCache.get(chunkIndex)
        if (existing === undefined) {
            return
        }
        chunkCache.delete(chunkIndex)
        chunkCache.set(chunkIndex, existing)
    }

    function setCachedChunk(chunkIndex: number, nextRows: readonly TableRow<TCells>[]): void {
        if (chunkCache.has(chunkIndex)) {
            chunkCache.delete(chunkIndex)
        }
        chunkCache.set(chunkIndex, nextRows)
        while (chunkCache.size > MAX_VIRTUAL_CHUNKS) {
            const oldestKey = chunkCache.keys().next().value
            if (oldestKey === undefined) {
                break
            }
            chunkCache.delete(oldestKey)
        }
        chunkCacheVersion.value++
        applyPendingFocus()
    }

    function applyPendingFocus(): void {
        if (pendingFocusIndex === null) {
            return
        }
        const row = getLoadedVirtualRow(pendingFocusIndex)
        if (row) {
            focusedRowKey.value = row._key
            pendingFocusIndex = null
        }
    }

    function clearChunkCache(): void {
        if (chunkCache.size === 0) {
            return
        }
        chunkCache.clear()
        chunkCacheVersion.value++
    }

    function abortAllInflightChunks(): void {
        if (inflightChunkControllers.size === 0) {
            return
        }
        for (const controller of inflightChunkControllers.values()) {
            controller.abort()
        }
        inflightChunkControllers.clear()
        inflightVersion.value++
    }

    function getLoadedVirtualRow(rowIndex: number): TableRow<TCells> | undefined {
        const _v = chunkCacheVersion.value
        void _v
        const cSize = virtualChunkSize.value
        if (rowIndex < 0 || cSize <= 0) {
            return undefined
        }
        const chunkIdx = Math.floor(rowIndex / cSize)
        return chunkCache.get(chunkIdx)?.[rowIndex - chunkIdx * cSize]
    }

    const resolvedTransport = resolveTransport<TableRow<TCells>>({
        optionTransport: options.transport,
        pluginTransport: pluginContext.transport,
        schema: initialSnapshot.schema,
        httpClient,
        staleTime: options.staleTime,
        hasPageEndpoint: initialSnapshot.endpoints.page !== null,
    })

    const schema = computed<TableSchema>(() =>
        isFrozenArchiveMode.value
            ? buildArchiveSchemaOverlay(liveSchema.value, frozenSnapshots.activeViewPayload.value)
            : liveSchema.value,
    )
    const endpoints = computed(() => liveEndpoints.value)
    const transportMode = computed(() => resolvedTransport.mode)
    const readonlyQueryState = computed<TableQueryState>(() => {
        if (!isFrozenArchiveMode.value) {
            return queryState.value
        }
        const aq = frozenSnapshots.archiveQuery.value
        const saved = frozenSnapshots.activeSnapshot.value?.query_state
        return {
            ...queryState.value,
            filters: saved?.filters !== undefined ? { ...saved.filters } : {},
            tab: saved?.tab !== undefined ? saved.tab : null,
            filter_presets: saved?.filter_presets !== undefined ? [...saved.filter_presets] : [],
            group_by: saved?.group_by !== undefined ? saved.group_by : null,
            page: aq.page,
            per_page: aq.per_page,
            search: aq.search,
            sort: aq.sort.map((clause) => ({ ...clause })),
            cursor: null,
            mode: 'table',
        }
    })
    const readonlySearchInput = computed(() =>
        isFrozenArchiveMode.value ? archiveSearchInput.value : searchInput.value,
    )
    const precognitionEnabled = computed(
        () => options.precognition ?? liveSchema.value.capabilities.precognition,
    )
    const activeInclude = computed<readonly IncludeSection[] | undefined>(() => {
        const isPivotMode = !isFrozenArchiveMode.value && liveViewMode.value === 'pivot'
        if (!liveSchema.value.charts_enabled && !isPivotMode) {
            return undefined
        }
        const sections: IncludeSection[] = isPivotMode ? ['counts'] : ['counts', 'summaries']
        if (liveSchema.value.charts_enabled) {
            sections.push('groups')
            if (isChartsExpanded.value) {
                sections.push('charts')
            }
        }
        if (isPivotMode) {
            sections.push('pivot')
        }
        return sections
    })

    const resolvedHistoryMode = computed<'push' | 'replace'>(
        () => options.urlHistoryMode ?? liveSchema.value.url_history_mode ?? 'replace',
    )

    function reconcileColumnState(nextSchema: TableSchema): void {
        const colMap = new Map(nextSchema.columns.map((col) => [col.key, col]))
        const schemaKeys = nextSchema.columns.map((col) => col.key)
        const schemaSet = new Set(schemaKeys)

        const prevVisibility = columnVisibility.value
        const nextVisibility: ColumnVisibilityState = {}
        for (const col of nextSchema.columns) {
            if (Object.prototype.hasOwnProperty.call(prevVisibility, col.key)) {
                nextVisibility[col.key] =
                    !col.toggleable && !col.hidden_by_default
                        ? true
                        : Boolean(prevVisibility[col.key])
            } else {
                nextVisibility[col.key] = !col.hidden_by_default
            }
        }
        columnVisibility.value = nextVisibility

        const nextOrder: string[] = []
        const seenOrder = new Set<string>()
        const appendOrderKeys = (keys: readonly string[]): void => {
            for (const key of keys) {
                if (schemaSet.has(key) && !seenOrder.has(key)) {
                    seenOrder.add(key)
                    nextOrder.push(key)
                }
            }
        }
        appendOrderKeys(columnOrder.value)
        appendOrderKeys(schemaKeys)
        columnOrder.value = nextOrder

        const seenPinned = new Set<string>()
        const filterPinnedKeys = (keys: readonly string[]): string[] => {
            const result: string[] = []
            for (const key of keys) {
                const col = colMap.get(key)
                if (col?.pinnable === true && !seenPinned.has(key)) {
                    seenPinned.add(key)
                    result.push(key)
                }
            }
            return result
        }
        columnPinning.value = {
            start: filterPinnedKeys(columnPinning.value.start),
            end: filterPinnedKeys(columnPinning.value.end),
        }

        const nextSizing: ColumnSizingState = {}
        for (const [key, width] of Object.entries(columnSizing.value)) {
            const col = colMap.get(key)
            if (!col || !Number.isFinite(width) || width <= 0) {
                continue
            }
            const minPx = parseNumericPx(col.min_width) ?? 40
            const maxPx = parseNumericPx(col.max_width) ?? 2000
            nextSizing[key] = Math.min(Math.max(width, minPx), Math.max(minPx, maxPx))
        }
        columnSizing.value = nextSizing

        if (nextSchema.capabilities.conditional_formatting !== true) {
            personalFormattingRules.value = []
            draftFormattingRules.value = null
            ephemeralFormattingRules.value = []
            formattingError.value = null
        } else {
            if (personalFormattingRules.value.length > 0) {
                personalFormattingRules.value = reconcileFormattingRules(
                    personalFormattingRules.value,
                    nextSchema,
                )
            }
            if (ephemeralFormattingRules.value.length > 0) {
                ephemeralFormattingRules.value = reconcileFormattingRules(
                    ephemeralFormattingRules.value,
                    nextSchema,
                ).map(
                    (rule) =>
                        ({
                            ...rule,
                            transient: true,
                        }) as TransientConditionalFormattingRule,
                )
            }
        }

        const nextColumnWrapModes: Record<string, WrapMode> = {}
        let wrapModesChanged = false
        for (const [key, mode] of Object.entries(columnWrapModes.value)) {
            if (isSafePreferenceKey(key) && schemaSet.has(key) && VALID_WRAP_MODES.has(mode)) {
                nextColumnWrapModes[key] = mode
            } else {
                wrapModesChanged = true
            }
        }
        if (wrapModesChanged) {
            columnWrapModes.value = nextColumnWrapModes
        }
    }

    watch(
        () => toValue(initialSource),
        () => {
            if (isVirtualized.value) {
                awaitingChunk0Response = true
                virtualQueryEpoch++
                abortAllInflightChunks()
            }
        },
    )

    const rawConnection = resolvedTransport.connect<TableRow<TCells>>({
        initial: initialSource,
        queryState: liveQueryState,
        schema: liveSchemaRef,
        endpoints: liveEndpointsRef,
        schemaHash,
        httpClient,
        urlHistoryMode: resolvedHistoryMode,
        include: activeInclude,
        ...(options.staleTime !== undefined ? { staleTime: options.staleTime } : {}),
        onPayload(payload) {
            clearAttachmentCache?.()
            if (payload.schema !== null) {
                liveSchema.value = payload.schema
                reconcileColumnState(payload.schema)
            }
            liveEndpoints.value = payload.endpoints
            schemaHash.value = payload.schema_hash
            localServerViews.value = null
            if (
                liveSchema.value.capabilities.conditional_formatting === true &&
                liveSchema.value.preference_driver !== 'client' &&
                Array.isArray(payload.dynamic.preferences.formatting_rules)
            ) {
                personalFormattingRules.value = reconcileFormattingRules(
                    payload.dynamic.preferences.formatting_rules,
                    liveSchema.value,
                )
            }
            awaitingChunk0Response = false
            if (
                liveSchema.value.virtualization?.enabled === true &&
                liveSchema.value.pagination_mode === 'none'
            ) {
                virtualQueryEpoch++
                abortAllInflightChunks()
                clearChunkCache()
                setCachedChunk(0, payload.data)
                registeredScroller?.invalidateMeasurement?.({ resetEstimate: false })
                if (renderRange.value.renderEnd > virtualChunkSize.value) {
                    // rawConnection.meta has not updated yet; use the payload's own total.
                    const payloadTotal =
                        payload.meta.mode === 'none'
                            ? (payload.meta.virtual?.total ?? payload.meta.total)
                            : payload.meta.total
                    ensureChunksForRange(
                        renderRange.value.renderStart,
                        renderRange.value.renderEnd,
                        typeof payloadTotal === 'number' && Number.isFinite(payloadTotal)
                            ? payloadTotal
                            : undefined,
                    )
                }
            }
            refreshHygieneIfOpen?.()
        },
    })

    onScopeDispose(() => {
        rawConnection.dispose?.()
    })

    const virtualTotal = computed<number>(() => {
        if (isLinkedEmpty.value) {
            return 0
        }
        const currentMeta = rawConnection.meta.value
        const virtTotal =
            currentMeta.mode === 'none'
                ? (currentMeta.virtual?.total ?? currentMeta.total)
                : currentMeta.total
        if (typeof virtTotal === 'number' && Number.isFinite(virtTotal) && virtTotal >= 0) {
            return virtTotal
        }
        return rawConnection.rows.value.length
    })

    function resetVirtualScrollPosition(): void {
        headlessScrollTop.value = 0
        if (registeredScroller !== null) {
            registeredScroller.resetScroll()
            return
        }
        const metrics = computeVirtualMetrics({
            total: virtualTotal.value,
            rowHeight: resolveHeadlessRowHeight(),
            viewportHeight: resolveHeadlessViewportHeight(),
            scrollTop: 0,
            overscan: DEFAULT_VIRTUAL_OVERSCAN,
        })
        renderRange.value = {
            visibleStart: metrics.visibleStart,
            visibleEnd: metrics.visibleEnd,
            renderStart: metrics.renderStart,
            renderEnd: metrics.renderEnd,
        }
    }

    function resetVirtualQueryState(resetScroll = true): void {
        pendingFocusIndex = null
        virtualQueryEpoch++
        abortAllInflightChunks()
        clearChunkCache()
        if (resetScroll) {
            resetVirtualScrollPosition()
        } else {
            registeredScroller?.invalidateMeasurement?.({ resetEstimate: true })
        }
    }

    async function executeRangeFetch(
        offset: number,
        limit: number,
        signal: AbortSignal,
    ): Promise<TableRefreshPayload<TCells, TableRow<TCells>>> {
        if (rawConnection.fetchRange) {
            return await rawConnection.fetchRange(
                { offset, limit },
                { signal, include: ['rows'] },
            )
        }
        const url = buildTableGetUrl(liveEndpoints.value.get, queryState.value, ['rows'], {
            paginationMode: liveSchema.value.pagination_mode,
            rangeOffset: offset,
            rangeLimit: limit,
        })
        const response = await httpClient.request<
            TableRefreshPayload<TCells, TableRow<TCells>>
        >({
            url,
            method: 'GET',
            headers: {
                'If-None-Match-Schema': schemaHash.value,
            },
            signal,
        })
        return response.data
    }

    async function fetchVirtualChunk(chunkIndex: number, cSize: number): Promise<void> {
        const epoch = virtualQueryEpoch
        const controller = new AbortController()
        inflightChunkControllers.set(chunkIndex, controller)
        inflightVersion.value++

        const offset = chunkIndex * cSize
        try {
            const payload = await executeRangeFetch(offset, cSize, controller.signal)
            if (controller.signal.aborted || epoch !== virtualQueryEpoch) {
                return
            }
            setCachedChunk(chunkIndex, payload.data)
        } catch (err) {
            if (controller.signal.aborted || isAbortError(err) || epoch !== virtualQueryEpoch) {
                return
            }
            options.onError?.(err instanceof Error ? err : new Error(String(err)))
        } finally {
            if (inflightChunkControllers.get(chunkIndex) === controller) {
                inflightChunkControllers.delete(chunkIndex)
                inflightVersion.value++
            }
        }
    }

    function ensureChunksForRange(
        renderStart: number,
        renderEnd: number,
        totalOverride?: number,
    ): void {
        if (!isVirtualized.value || isLinkedEmpty.value || awaitingChunk0Response) {
            return
        }
        const total = Math.max(0, totalOverride ?? virtualTotal.value)
        if (total <= 0) {
            return
        }
        const clampedStart = Math.max(0, Math.min(total - 1, Math.floor(renderStart)))
        const clampedEnd = Math.max(clampedStart, Math.min(total, Math.ceil(renderEnd)))
        if (clampedEnd <= clampedStart) {
            return
        }
        const cSize = virtualChunkSize.value
        const firstChunk = Math.floor(clampedStart / cSize)
        const lastChunk = Math.floor((clampedEnd - 1) / cSize)

        let abortedAny = false
        for (const [inflightChunk, controller] of inflightChunkControllers.entries()) {
            if (inflightChunk < firstChunk || inflightChunk > lastChunk) {
                controller.abort()
                inflightChunkControllers.delete(inflightChunk)
                abortedAny = true
            }
        }
        if (abortedAny) {
            inflightVersion.value++
        }

        for (let chunkIndex = firstChunk; chunkIndex <= lastChunk; chunkIndex++) {
            if (chunkCache.has(chunkIndex)) {
                touchChunkInLru(chunkIndex)
                continue
            }
            if (inflightChunkControllers.has(chunkIndex)) {
                continue
            }
            void fetchVirtualChunk(chunkIndex, cSize)
        }
    }

    function syncVirtualRange(nextRange: VirtualRenderRange): void {
        const prev = renderRange.value
        if (
            prev.visibleStart !== nextRange.visibleStart ||
            prev.visibleEnd !== nextRange.visibleEnd ||
            prev.renderStart !== nextRange.renderStart ||
            prev.renderEnd !== nextRange.renderEnd
        ) {
            renderRange.value = nextRange
        }
        ensureChunksForRange(nextRange.renderStart, nextRange.renderEnd)
    }

    function applyPatchedRowsLocally(
        updatesByKey: ReadonlyMap<string, TableRow<TCells>>,
    ): void {
        if (isVirtualized.value) {
            const cSize = virtualChunkSize.value
            let patchedAny = false
            for (const [chunkIdx, chunkRows] of chunkCache.entries()) {
                let chunkChanged = false
                const nextChunk = chunkRows.map((row, rowIdx) => {
                    const replacement = updatesByKey.get(row._key)
                    if (replacement !== undefined) {
                        chunkChanged = true
                        registeredScroller?.invalidateMeasurement?.({
                            index: chunkIdx * cSize + rowIdx,
                        })
                        return replacement
                    }
                    return row
                })
                if (chunkChanged) {
                    chunkCache.set(chunkIdx, nextChunk)
                    patchedAny = true
                }
            }
            if (patchedAny) {
                chunkCacheVersion.value++
            }
        }

        let accChanged = false
        const nextAcc = accumulatedRows.value.map((row) => {
            const replacement = updatesByKey.get(row._key)
            if (replacement !== undefined) {
                accChanged = true
                return replacement
            }
            return row
        })
        if (accChanged) {
            accumulatedRows.value = nextAcc
        }

        let nextPinned: Record<string, TableRow<TCells>> | null = null
        for (const [key, replacement] of updatesByKey.entries()) {
            if (Object.hasOwn(pinnedRowCache.value, key)) {
                nextPinned ??= { ...pinnedRowCache.value }
                nextPinned[key] = replacement
            }
        }
        if (nextPinned !== null) {
            pinnedRowCache.value = nextPinned
        }

        if (options.flashUpdatedRows !== false) {
            for (const [key, replacement] of updatesByKey.entries()) {
                prevRowSnapshots.set(key, rowSignature(replacement))
            }
        }
    }

    const externalRowSources = new Set<ExternalRowSource<TCells>>()
    const keydownDelegates: RegisteredKeydownDelegate[] = []
    let keydownDelegateSeq = 0

    function dispatchKeydownDelegates(
        event: KeyboardEvent,
        allowWithoutKeyboardNav: boolean,
    ): boolean {
        if (keydownDelegates.length === 0) {
            return false
        }
        const candidates = keydownDelegates
            .filter((entry) => entry.allowWithoutKeyboardNav === allowWithoutKeyboardNav)
            .sort((a, b) => b.priority - a.priority || b.seq - a.seq)
        for (const entry of candidates) {
            const handled = entry.handler(event)
            if (handled === true || event.defaultPrevented) {
                return true
            }
        }
        return false
    }

    function findExternalRow(rowKey: string): TableRow<TCells> | undefined {
        for (const source of externalRowSources) {
            const match = source.findRow?.(rowKey)
            if (match !== undefined) {
                return match
            }
        }
        return undefined
    }

    function notifyExternalRowSources(nextRows: readonly TableRow<TCells>[]): void {
        if (nextRows.length === 0 || externalRowSources.size === 0) {
            return
        }
        for (const source of externalRowSources) {
            source.patchRows?.(nextRows)
        }
    }

    function patchRows(nextRows: readonly TableRow<TCells>[]): void {
        if (nextRows.length === 0) {
            return
        }
        if (rawConnection.patchRows) {
            rawConnection.patchRows(nextRows)
        } else {
            for (const nextRow of nextRows) {
                rawConnection.patchRow(nextRow._key, nextRow)
            }
        }
        const updatesByKey = new Map<string, TableRow<TCells>>()
        for (const nextRow of nextRows) {
            updatesByKey.set(nextRow._key, nextRow)
        }
        applyPatchedRowsLocally(updatesByKey)
        notifyExternalRowSources(nextRows)
    }

    const connection: TransportConnection<TableRow<TCells>> = {
        ...rawConnection,
        patchRow(rowKey, nextRow) {
            if (nextRow._key === rowKey) {
                patchRows([nextRow])
                return
            }
            rawConnection.patchRow(rowKey, nextRow)
            applyPatchedRowsLocally(new Map([[rowKey, nextRow]]))
            notifyExternalRowSources([nextRow])
        },
        patchRows,
        insertRow(row, position = 'top') {
            rawConnection.insertRow?.(row, position)
            if (isVirtualized.value) {
                const cSize = virtualChunkSize.value
                let updatedExisting = false
                for (const [chunkIdx, chunkRows] of chunkCache.entries()) {
                    const rowIdx = chunkRows.findIndex((entry) => entry._key === row._key)
                    if (rowIdx >= 0) {
                        chunkCache.set(
                            chunkIdx,
                            chunkRows.map((entry) => (entry._key === row._key ? row : entry)),
                        )
                        registeredScroller?.invalidateMeasurement?.({
                            index: chunkIdx * cSize + rowIdx,
                        })
                        updatedExisting = true
                    }
                }
                if (!updatedExisting) {
                    // Row boundaries shifted: drop every cached chunk and refetch the visible ones
                    // (total already updated by rawConnection.insertRow), keeping scroll position.
                    virtualQueryEpoch++
                    abortAllInflightChunks()
                    chunkCache.clear()
                    registeredScroller?.invalidateMeasurement?.({ resetEstimate: false })
                }
                chunkCacheVersion.value++
                if (!updatedExisting) {
                    ensureChunksForRange(renderRange.value.renderStart, renderRange.value.renderEnd)
                }
            }
            if (liveSchema.value.pagination_mode === 'load_more') {
                const exists = accumulatedRows.value.some((entry) => entry._key === row._key)
                accumulatedRows.value = exists
                    ? accumulatedRows.value.map((entry) => (entry._key === row._key ? row : entry))
                    : position === 'bottom'
                      ? [...accumulatedRows.value, row]
                      : [row, ...accumulatedRows.value]
            }
            if (options.flashUpdatedRows !== false) {
                prevRowSnapshots.set(row._key, rowSignature(row))
            }
        },
        async refresh(refreshOptions) {
            clearAttachmentCache?.()
            if (isVirtualized.value) {
                awaitingChunk0Response = true
                resetVirtualQueryState(true)
            }
            await rawConnection.refresh(refreshOptions)
        },
    }

    const urlCoordinator = useUrlStateCoordinator((search) => {
        if (options.syncUrl === false || resolvedTransport.mode === 'inertia') {
            return
        }
        const restored = parseUrlQueryState(search, liveSchema.value, queryState.value)
        clearPendingSearchTimer()
        searchInput.value = restored.search
        activeViewId.value = restored.view
        const nextResetKey = resetFingerprint(restored)
        const didReset = nextResetKey !== prevResetKey
        prevResetKey = nextResetKey
        lastAppendedCursor = restored.cursor ?? null
        isAppendingLoadMore.value = false
        queryState.value = restored
        if (didReset && isVirtualized.value) {
            awaitingChunk0Response = true
            resetVirtualQueryState(true)
        }
    })

    function mergeRowPinningWithRows(nextRows: readonly TableRow<TCells>[]): void {
        if (isFrozenArchiveMode.value) {
            return
        }
        if (rowPinning.value.top.length === 0 && rowPinning.value.bottom.length === 0) {
            let hasIncomingPin = false
            for (const row of nextRows) {
                if (row._pinned === 'top' || row._pinned === 'bottom') {
                    hasIncomingPin = true
                    break
                }
            }
            if (!hasIncomingPin) {
                return
            }
        }

        const currentTop = new Set(rowPinning.value.top)
        const currentBottom = new Set(rowPinning.value.bottom)
        let nextCache: Record<string, TableRow<TCells>> | null = null
        let pinningChanged = false

        for (const row of nextRows) {
            if (currentTop.has(row._key) || currentBottom.has(row._key)) {
                if ((nextCache ?? pinnedRowCache.value)[row._key] !== row) {
                    nextCache ??= { ...pinnedRowCache.value }
                    nextCache[row._key] = row
                }
                continue
            }
            if (manuallyUnpinnedKeys.has(row._key)) {
                continue
            }
            if (row._pinned === 'top') {
                currentBottom.delete(row._key)
                currentTop.add(row._key)
                nextCache ??= { ...pinnedRowCache.value }
                nextCache[row._key] = row
                pinningChanged = true
            } else if (row._pinned === 'bottom') {
                currentTop.delete(row._key)
                currentBottom.add(row._key)
                nextCache ??= { ...pinnedRowCache.value }
                nextCache[row._key] = row
                pinningChanged = true
            }
        }

        if (nextCache !== null) {
            pinnedRowCache.value = nextCache
        }
        if (pinningChanged) {
            rowPinning.value = {
                top: Array.from(currentTop),
                bottom: Array.from(currentBottom),
            }
        }
    }

    watch(
        () => toValue(initialSource),
        (nextInitial) => {
            clearPendingSearchTimer()
            archiveSearchInput.value = ''
            frozenSnapshots.exitArchiveMode()
            clearAttachmentCache?.()
            const nextIsVirtualized =
                nextInitial.schema.virtualization?.enabled === true &&
                nextInitial.schema.pagination_mode === 'none'
            if (isVirtualized.value || nextIsVirtualized) {
                awaitingChunk0Response = true
                virtualQueryEpoch++
                abortAllInflightChunks()
                clearChunkCache()
            }
            const isSameTable = nextInitial.schema.name === currentTableName
            currentTableName = nextInitial.schema.name
            liveSchema.value = nextInitial.schema
            liveEndpoints.value = nextInitial.endpoints
            schemaHash.value = nextInitial.schema_hash
            queryState.value = cloneQueryState(nextInitial.state)
            searchInput.value = nextInitial.state.search
            activeViewId.value = nextInitial.state.view ?? null
            localServerViews.value = null
            draftFormattingRules.value = null
            formattingError.value = null
            resetAiFormattingState?.()
            if (nextInitial.schema.capabilities.conditional_formatting !== true) {
                personalFormattingRules.value = []
            } else if (nextInitial.schema.preference_driver !== 'client') {
                personalFormattingRules.value = reconcileFormattingRules(
                    nextInitial.dynamic.preferences.formatting_rules,
                    nextInitial.schema,
                )
            } else if (!isSameTable) {
                personalFormattingRules.value = reconcileFormattingRules(
                    nextInitial.dynamic.preferences.formatting_rules,
                    nextInitial.schema,
                )
            }
            prevResetKey = resetFingerprint(nextInitial.state)
            lastAppendedCursor = nextInitial.state.cursor ?? null
            isAppendingLoadMore.value = false
            localOrderedKeys.value = null
            accumulatedRows.value = nextInitial.data
            if (isSameTable) {
                reconcileColumnState(nextInitial.schema)
                mergeRowPinningWithRows(nextInitial.data)
            } else {
                manuallyUnpinnedKeys.clear()
                rowPinning.value = extractInitialRowPinning(nextInitial.data)
                pinnedRowCache.value = extractInitialPinnedRowCache(nextInitial.data)
                composedCharts.value = []
                chartRefreshEpoch++
                closeChangeHistoryDrawer?.()
                closeHygieneDrawer?.()
                breakGlass.cancelRevealPrompt()
                breakGlass.remaskAll()
                attachments.closeAttachmentDrawer()
            }
            prevRowSnapshots =
                options.flashUpdatedRows === false
                    ? new Map()
                    : new Map(
                          nextInitial.data.map((row) => [row._key, rowSignature(row)]),
                      )
            if (nextIsVirtualized) {
                setCachedChunk(0, nextInitial.data)
                resetVirtualScrollPosition()
                awaitingChunk0Response = false
                if (renderRange.value.renderEnd > virtualChunkSize.value) {
                    ensureChunksForRange(renderRange.value.renderStart, renderRange.value.renderEnd)
                }
            } else {
                awaitingChunk0Response = false
            }
        },
    )

    function commitQueryState(patch: Partial<TableQueryState>): void {
        const next: TableQueryState = {
            ...queryState.value,
            ...patch,
        }
        if (next.compare === undefined) {
            delete next.compare
        }
        if (next.compare_start === undefined) {
            delete next.compare_start
        }
        if (next.compare_end === undefined) {
            delete next.compare_end
        }
        if (next.group_by_levels === undefined) {
            delete next.group_by_levels
        }
        if (next.currency === undefined) {
            delete next.currency
        }
        if (next.view_options === undefined) {
            delete next.view_options
        }

        if (JSON.stringify(next) === JSON.stringify(queryState.value)) {
            return
        }

        const nextResetKey = resetFingerprint(next)
        const didResetQuery = nextResetKey !== prevResetKey
        if (didResetQuery || next.cursor === null) {
            prevResetKey = nextResetKey
            lastAppendedCursor = null
            if (next.cursor === null) {
                isAppendingLoadMore.value = false
            }
        }

        queryState.value = next

        if (didResetQuery && isVirtualized.value) {
            awaitingChunk0Response = true
            resetVirtualQueryState(true)
        }

        if (options.syncUrl !== false && resolvedTransport.mode !== 'inertia') {
            urlCoordinator.sync(next, liveSchema.value, {
                historyMode: resolvedHistoryMode.value,
            })
        }
    }

    watch(
        () =>
            [
                rawConnection.rows.value,
                rawConnection.meta.value,
                rawConnection.serverState.value,
                rawConnection.isPlaceholderData.value,
                rawConnection.isFetching.value,
                rawConnection.isError.value,
            ] as const,
        ([nextRows, , , isPlaceholder, isFetchingNow, isErrorNow]) => {
            if (!isVirtualized.value || isPlaceholder || isFetchingNow || isErrorNow) {
                return
            }
            if (awaitingChunk0Response) {
                awaitingChunk0Response = false
                setCachedChunk(0, nextRows)
                if (renderRange.value.renderEnd > virtualChunkSize.value) {
                    ensureChunksForRange(
                        renderRange.value.renderStart,
                        renderRange.value.renderEnd,
                    )
                }
            }
        },
    )

    watch(
        [isVirtualized, virtualTotal, virtualChunkSize],
        ([virt, total]) => {
            if (!virt || registeredScroller !== null) {
                return
            }
            const metrics = computeVirtualMetrics({
                total,
                rowHeight: resolveHeadlessRowHeight(),
                viewportHeight: resolveHeadlessViewportHeight(),
                scrollTop: headlessScrollTop.value,
                overscan: DEFAULT_VIRTUAL_OVERSCAN,
            })
            const nextRange: VirtualRenderRange = {
                visibleStart: metrics.visibleStart,
                visibleEnd: metrics.visibleEnd,
                renderStart: metrics.renderStart,
                renderEnd: metrics.renderEnd,
            }
            renderRange.value = nextRange
        },
    )

    watch(
        () => rawConnection.rows.value,
        (nextRows) => {
            localOrderedKeys.value = null
            const currentCursor = queryState.value.cursor
            if (
                liveSchema.value.pagination_mode === 'load_more' &&
                currentCursor !== null
            ) {
                if (currentCursor !== lastAppendedCursor) {
                    accumulatedRows.value = mergeRowsByKey(accumulatedRows.value, nextRows)
                    lastAppendedCursor = currentCursor
                    isAppendingLoadMore.value = false
                } else {
                    const updatedByKey = new Map(nextRows.map((row) => [row._key, row]))
                    accumulatedRows.value = accumulatedRows.value.map(
                        (row) => updatedByKey.get(row._key) ?? row,
                    )
                }
            } else {
                accumulatedRows.value = nextRows
                isAppendingLoadMore.value = false
            }

            if (options.flashUpdatedRows !== false) {
                const updated: string[] = []
                const added: string[] = []
                const nextSnapshots = new Map<string, string>()

                for (const row of nextRows) {
                    const sig = rowSignature(row)
                    nextSnapshots.set(row._key, sig)
                    const prevSig = prevRowSnapshots.get(row._key)
                    if (prevSig === undefined) {
                        added.push(row._key)
                    } else if (prevSig !== sig) {
                        updated.push(row._key)
                    }
                }

                prevRowSnapshots = nextSnapshots
                flashRowKeys(updated, added)
            }
        },
    )

    watch(
        () => rawConnection.isError.value,
        (hasError) => {
            if (hasError) {
                isAppendingLoadMore.value = false
            }
        },
    )

    const virtualChunkSpanKey = computed<string>(() => {
        if (!isVirtualized.value || isLinkedEmpty.value) {
            return 'off'
        }
        const total = virtualTotal.value
        if (total === 0) {
            return 'empty'
        }
        const range = renderRange.value
        const cSize = virtualChunkSize.value
        const firstChunk = Math.floor(Math.max(0, range.renderStart) / cSize)
        const lastChunk = Math.floor(
            Math.max(
                0,
                Math.min(total - 1, Math.max(range.renderStart, range.renderEnd - 1)),
            ) / cSize,
        )
        return `${firstChunk}:${lastChunk}`
    })

    const rows = computed<readonly TableRow<TCells>[]>(() => {
        if (isFrozenArchiveMode.value) {
            return frozenSnapshots.archiveRows.value
        }
        if (isLinkedEmpty.value) {
            return []
        }
        if (isVirtualized.value) {
            const spanKey = virtualChunkSpanKey.value
            const _v = chunkCacheVersion.value
            void _v
            if (spanKey === 'off' || spanKey === 'empty') {
                return []
            }
            const sep = spanKey.indexOf(':')
            const firstChunk = Number(spanKey.slice(0, sep))
            const lastChunk = Number(spanKey.slice(sep + 1))
            const activeRows: TableRow<TCells>[] = []
            for (let chunkIdx = firstChunk; chunkIdx <= lastChunk; chunkIdx++) {
                const chunk = chunkCache.get(chunkIdx)
                if (chunk !== undefined) {
                    activeRows.push(...chunk)
                }
            }
            return activeRows
        }
        const base =
            liveSchema.value.pagination_mode === 'load_more'
                ? accumulatedRows.value
                : rawConnection.rows.value

        const orderKeys = localOrderedKeys.value
        if (!orderKeys || orderKeys.length === 0) {
            return base
        }

        const byKey = new Map(base.map((row) => [row._key, row]))
        const ordered: TableRow<TCells>[] = []
        const seen = new Set<string>()
        for (const key of orderKeys) {
            const match = byKey.get(key)
            if (match) {
                ordered.push(match)
                seen.add(key)
            }
        }
        for (const row of base) {
            if (!seen.has(row._key)) {
                ordered.push(row)
            }
        }
        return ordered
    })
    const dynamic = rawConnection.dynamic
    const isPrefilledRows = computed<boolean>(
        () => !isFrozenArchiveMode.value && dynamic.value.prefill?.rows_prefilled === true,
    )
    const meta = computed<PaginationMeta>(() =>
        isFrozenArchiveMode.value
            ? (frozenSnapshots.archiveMeta.value ?? rawConnection.meta.value)
            : rawConnection.meta.value,
    )
    const summaries = computed<TableSummaries>(() =>
        isFrozenArchiveMode.value ? frozenSnapshots.archiveSummaries.value : rawConnection.summaries.value,
    )
    const groups = computed<readonly TableGroupItem[]>(() =>
        isFrozenArchiveMode.value ? [] : rawConnection.groups.value,
    )
    const charts = computed<Record<string, TableChartSeries>>(() =>
        isFrozenArchiveMode.value ? {} : rawConnection.charts.value,
    )
    const pivot = computed<PivotPayload | null>(() =>
        isFrozenArchiveMode.value ? null : rawConnection.pivot.value,
    )
    const isFetching = computed<boolean>(() =>
        isFrozenArchiveMode.value ? frozenSnapshots.isLoadingArchive.value : rawConnection.isFetching.value,
    )
    const isPlaceholderData = computed<boolean>(() =>
        isFrozenArchiveMode.value ? false : rawConnection.isPlaceholderData.value,
    )
    const isError = computed<boolean>(() =>
        isFrozenArchiveMode.value ? false : rawConnection.isError.value,
    )
    const error = computed<Error | null>(() =>
        isFrozenArchiveMode.value ? null : rawConnection.error.value,
    )
    const debug = rawConnection.debug

    watch(
        rows,
        (nextRows) => {
            mergeRowPinningWithRows(nextRows)
        },
        { immediate: true, flush: 'sync' },
    )

    const activeViewMode = computed<TableViewModeSchema | null>(
        () =>
            liveSchema.value.view_modes.find((mode) => mode.key === queryState.value.mode) ??
            liveSchema.value.view_modes.find((mode) => mode.default) ??
            liveSchema.value.view_modes[0] ??
            null,
    )

    const liveViewMode = computed<string>(
        () => queryState.value.mode || activeViewMode.value?.key || 'table',
    )

    const viewMode = computed<string>(() =>
        isFrozenArchiveMode.value ? 'table' : liveViewMode.value,
    )

    const clientPrefs = useClientPreferences({
        schema: liveSchemaRef,
        dynamic,
        endpoints,
        transport: resolvedTransport,
        ...(options.storagePrefix !== undefined ? { storagePrefix: options.storagePrefix } : {}),
        ...(options.cookieMirrorPreferences !== undefined
            ? { cookieMirrorPreferences: options.cookieMirrorPreferences }
            : {}),
        mode: liveViewMode,
        paused: isFrozenArchiveMode,
        columnVisibility,
        columnOrder,
        columnPinning,
        columnSizing,
        density,
        wrapMode,
        columnWrapModes,
        perPage: computed(() => queryState.value.per_page),
        onPerPageChange: (size) => setPerPage(size),
        formattingRules: personalFormattingRules,
    })

    function isRowDetailVersionMismatch(
        detail: RowDetailPayload | undefined,
        rowVersion: string | null,
    ): boolean {
        return (
            detail !== undefined &&
            rowVersion !== null &&
            detail.version !== undefined &&
            detail.version !== null &&
            detail.version !== rowVersion
        )
    }

    function findRowAcrossSources(rowKey: string): TableRow<TCells> | undefined {
        return rows.value.find((row) => row._key === rowKey) ?? findExternalRow(rowKey)
    }

    async function fetchRowDetailsInternal(
        rowKey: string,
        force = false,
        silent = false,
    ): Promise<void> {
        const template = liveEndpoints.value.row_details
        if (!template || rowKey === '') {
            return
        }

        const existingRow = findRowAcrossSources(rowKey) ?? drillDownRowCache.value[rowKey]
        const cached = rowDetailsCache.value[rowKey]
        const isVersionStale = isRowDetailVersionMismatch(cached, existingRow?._version ?? null)
        if (!force && cached !== undefined && !isVersionStale) {
            return
        }

        const existingCtrl = detailControllers.get(rowKey)
        if (existingCtrl) {
            existingCtrl.abort()
        }
        const controller = new AbortController()
        detailControllers.set(rowKey, controller)

        if (!silent) {
            const nextLoading = new Set(loadingDetailKeys.value)
            nextLoading.add(rowKey)
            loadingDetailKeys.value = nextLoading

            if (rowKey in detailErrors.value) {
                const nextErrors = { ...detailErrors.value }
                delete nextErrors[rowKey]
                detailErrors.value = nextErrors
            }
        }

        try {
            const url = buildRowDetailsUrl(template, rowKey)
            const bypassCache = force || isVersionStale
            let detail = connection.fetchRowDetails
                ? await connection.fetchRowDetails(
                      url,
                      controller.signal,
                      bypassCache ? { force: true } : undefined,
                  )
                : await resolvedTransport.fetchRowDetails(url, controller.signal)
            if (detailControllers.get(rowKey) !== controller) {
                return
            }
            if (!bypassCache && connection.fetchRowDetails) {
                const latestRow = findRowAcrossSources(rowKey) ?? drillDownRowCache.value[rowKey]
                if (isRowDetailVersionMismatch(detail, latestRow?._version ?? null)) {
                    detail = await connection.fetchRowDetails(url, controller.signal, { force: true })
                    if (detailControllers.get(rowKey) !== controller) {
                        return
                    }
                }
            }
            rowDetailsCache.value = {
                ...rowDetailsCache.value,
                [rowKey]: detail,
            }
        } catch (err) {
            if (isAbortError(err) || detailControllers.get(rowKey) !== controller) {
                return
            }
            if (!silent) {
                detailErrors.value = {
                    ...detailErrors.value,
                    [rowKey]: resolveHttpErrorMessage(
                        err,
                        liveSchema.value,
                        pluginContext.t,
                        'errors.generic',
                    ),
                }
            }
        } finally {
            if (detailControllers.get(rowKey) === controller) {
                detailControllers.delete(rowKey)
                if (!silent) {
                    const nextLoading = new Set(loadingDetailKeys.value)
                    nextLoading.delete(rowKey)
                    loadingDetailKeys.value = nextLoading
                }
            }
        }
    }

    const initialPrefill = initialSnapshot.dynamic.prefill
    const initialSelectedKeys = options.initialSelectedKeys ?? initialPrefill?.selected_keys
    const initialSelectionCohort =
        options.initialSelectedKeys !== undefined
            ? null
            : (initialPrefill?.selection_cohort ?? null)
    const initialQuickCreateValues =
        options.initialQuickCreateValues ?? initialPrefill?.quick_create
    const initialDraftEdits = options.initialDraftEdits ?? initialPrefill?.draft_edits

    let dismissAiQuickCreate: (() => void) | undefined

    const tableActions = useTableActions<TCells>({
        schema,
        endpoints,
        rows,
        meta,
        payloadSummaries: summaries,
        queryState: readonlyQueryState,
        rowSelection,
        transport: resolvedTransport,
        connection,
        httpClient,
        precognitionEnabled,
        pluginTranslator: pluginContext.t,
        frontendActions: options.frontendActions,
        onFrontendAction: options.onFrontendAction,
        onActionResult: options.onActionResult,
        onRefreshDetail: async (rowKey) => {
            await fetchRowDetailsInternal(rowKey, true, false)
        },
        onApplyFilters: (incomingFilters) => {
            const nextFilters = cleanFilterMap({
                ...queryState.value.filters,
                ...incomingFilters,
            })
            commitQueryState({
                filters: nextFilters,
                page: 1,
                cursor: null,
            })
        },
        onQuickCreateReset: () => dismissAiQuickCreate?.(),
        onError: options.onError,
        initialSelectedKeys,
        initialSelectionCohort,
        initialQuickCreateValues,
    })

    const interactions = useComponentInteractions<TCells>({
        schema,
        endpoints,
        rows,
        transport: resolvedTransport,
        connection,
        precognitionEnabled,
        pluginTranslator: pluginContext.t,
        findExternalRow,
        onExternalPatchRows: notifyExternalRowSources,
        onUndoToken: tableActions.registerUndoToast,
        onInteractionResult: options.onInteractionResult,
        onInteractionError: options.onInteractionError,
    })

    const batchEditing = useBatchCellEditing<TCells>({
        schema,
        rows,
        findExternalRow,
        pluginTranslator: pluginContext.t,
        clearCellError: interactions.clearCellError,
        invokeBatchCellInteractions: interactions.invokeBatchCellInteractions,
        initialDraftEdits,
    })

    const rowLocking = useRowLocking<TCells>({
        schema,
        endpoints,
        rows,
        findExternalRow,
        transport: resolvedTransport,
    })

    const changeHistory = useChangeHistory<TCells>({
        schema,
        endpoints,
        httpClient,
        rows,
        patchRows,
        translator: pluginContext.t,
        onError: options.onError,
    })
    closeChangeHistoryDrawer = changeHistory.closeDrawer

    const translator: TabulaTranslator = (key, params) =>
        translate(liveSchema.value, pluginContext.t, key, params)

    const breakGlass = useBreakGlassReveal<TCells>({
        schema,
        endpoints,
        rows,
        httpClient,
        t: translator,
    })

    const attachments = useTableAttachments<TCells>({
        schema,
        endpoints,
        rows,
        findRow: findExternalRow,
        patchRow: connection.patchRow,
        transport: resolvedTransport,
        httpClient,
        pluginTranslator: pluginContext.t,
        isRowLockedByOther: rowLocking.isRowLockedByOther,
        onError: options.onError,
    })
    clearAttachmentCache = attachments.clearListCache

    const visibleExportColumnKeys = computed<string[]>(() =>
        liveSchema.value.columns
            .filter((col) => columnVisibility.value[col.key] !== false)
            .map((col) => col.key),
    )

    const tableExport = useTableExport({
        schema,
        endpoints,
        queryState: readonlyQueryState,
        meta,
        selectedKeys: tableActions.selectedKeys,
        excludedKeys: tableActions.excludedKeys,
        selectAllMatching: tableActions.selectAllMatching,
        selectedCount: tableActions.selectedCount,
        visibleColumnKeys: visibleExportColumnKeys,
        transport: resolvedTransport,
        pluginTranslator: pluginContext.t,
        onError: options.onError,
    })

    const tableImport = useTableImport({
        schema,
        endpoints,
        transport: resolvedTransport,
        httpClient,
        pluginTranslator: pluginContext.t,
        onCompleted: async () => {
            await connection.refresh({ forceWriteConnection: true })
            refreshHygieneIfOpen?.()
        },
        onError: options.onError,
    })

    function applyAiStatePatch(patch: Partial<TableQueryState>): void {
        clearPendingSearchTimer()
        if (patch.search !== undefined) {
            searchInput.value = patch.search
        }
        const nextPatch: Partial<TableQueryState> = { ...patch }
        if (
            nextPatch.mode !== undefined &&
            nextPatch.mode !== queryState.value.mode
        ) {
            if (nextPatch.per_page === undefined) {
                const reconciledPerPage = resolveModeTransitionPerPage(nextPatch.mode)
                if (reconciledPerPage !== undefined) {
                    nextPatch.per_page = reconciledPerPage
                }
            }
            if (nextPatch.view_options === undefined && queryState.value.view_options !== undefined) {
                nextPatch.view_options = {}
            }
        }
        commitQueryState(nextPatch)
    }

    function captureAiUiSnapshot(): AiUiSnapshot {
        const schemaKeys = new Set(liveSchema.value.columns.map((c) => c.key))
        const columnWidths: ColumnSizingState = {}
        for (const [key, width] of Object.entries(columnSizing.value)) {
            if (schemaKeys.has(key) && Number.isFinite(width) && width > 0) {
                columnWidths[key] = width
            }
        }
        return {
            columnVisibility: { ...columnVisibility.value },
            columnOrder: [...columnOrder.value],
            columnPinning: {
                start: [...columnPinning.value.start],
                end: [...columnPinning.value.end],
            },
            columnWidths,
            density: density.value,
            wrapMode: wrapMode.value,
            columnWrapModes: { ...columnWrapModes.value },
        }
    }

    function applyAiUiSnapshot(snapshot: AiUiSnapshot): void {
        let serverPersistNeeded = false

        if (snapshot.columnVisibility !== undefined) {
            columnVisibility.value = { ...snapshot.columnVisibility }
            serverPersistNeeded = true
        }
        if (snapshot.columnOrder !== undefined) {
            columnOrder.value = [...snapshot.columnOrder]
            serverPersistNeeded = true
        }
        if (snapshot.columnPinning !== undefined) {
            columnPinning.value = {
                start: [...snapshot.columnPinning.start],
                end: [...snapshot.columnPinning.end],
            }
            serverPersistNeeded = true
        }
        if (snapshot.columnWidths !== undefined) {
            columnSizing.value = { ...snapshot.columnWidths }
            serverPersistNeeded = true
        }
        if (snapshot.density !== undefined) {
            density.value = snapshot.density
            serverPersistNeeded = true
        }
        if (snapshot.wrapMode !== undefined) {
            wrapMode.value = snapshot.wrapMode
        }
        if (snapshot.columnWrapModes !== undefined) {
            columnWrapModes.value = { ...snapshot.columnWrapModes }
        }

        reconcileColumnState(liveSchema.value)

        const driver = liveSchema.value.preference_driver
        if (serverPersistNeeded && driver !== 'client' && driver !== 'null') {
            void clientPrefs.savePreferences().catch((err: unknown) => {
                options.onError?.(err instanceof Error ? err : new Error(String(err)))
            })
        }
    }

    function captureRowPinningSnapshot(): RowPinningUndoSnapshot<TCells> {
        return {
            rowPinning: {
                top: [...rowPinning.value.top],
                bottom: [...rowPinning.value.bottom],
            },
            pinnedRowCache: { ...pinnedRowCache.value },
            manuallyUnpinnedKeys: Array.from(manuallyUnpinnedKeys),
        }
    }

    function applyRowPinningBatch(operation: RowPinningBatchOperation<TCells>): void {
        if (operation.rows.length === 0) {
            return
        }

        const targetKeys = new Set(operation.rows.map((item) => item.key))
        const nextTop = rowPinning.value.top.filter((key) => !targetKeys.has(key))
        const nextBottom = rowPinning.value.bottom.filter((key) => !targetKeys.has(key))
        const nextCache = { ...pinnedRowCache.value }

        if (operation.action === 'pin') {
            const position = operation.position ?? 'top'
            const seenBatchKeys = new Set<string>()
            for (const item of operation.rows) {
                if (seenBatchKeys.has(item.key)) {
                    continue
                }
                seenBatchKeys.add(item.key)
                if (position === 'top') {
                    nextTop.push(item.key)
                } else {
                    nextBottom.push(item.key)
                }
                manuallyUnpinnedKeys.delete(item.key)
                const resolvedRow =
                    item.row ??
                    rows.value.find((row) => row._key === item.key) ??
                    tableActions.selectedRowCache.value[item.key] ??
                    nextCache[item.key]
                if (resolvedRow) {
                    nextCache[item.key] = resolvedRow
                }
            }
        } else {
            for (const item of operation.rows) {
                manuallyUnpinnedKeys.add(item.key)
                delete nextCache[item.key]
            }
        }

        pinnedRowCache.value = nextCache
        rowPinning.value = { top: nextTop, bottom: nextBottom }
    }

    function restoreRowPinningSnapshot(snapshot: RowPinningUndoSnapshot<TCells>): void {
        manuallyUnpinnedKeys.clear()
        for (const key of snapshot.manuallyUnpinnedKeys) {
            manuallyUnpinnedKeys.add(key)
        }
        pinnedRowCache.value = { ...snapshot.pinnedRowCache }
        rowPinning.value = {
            top: [...snapshot.rowPinning.top],
            bottom: [...snapshot.rowPinning.bottom],
        }
    }

    const views = computed<readonly SavedViewSchema[]>(() => {
        const serverViews = localServerViews.value ?? dynamic.value.views
        if (liveSchema.value.preference_driver !== 'client') {
            return serverViews
        }
        const presets = serverViews.filter((v) => v.is_preset)
        return [...presets, ...clientPrefs.clientViews.value]
    })

    const activeView = computed<SavedViewSchema | null>(() => {
        const viewId = activeViewId.value
        if (viewId === null) {
            return null
        }
        return views.value.find((entry) => entry.id === viewId) ?? null
    })

    const formattingRules = computed<readonly ConditionalFormattingRule[]>(() => {
        if (liveSchema.value.capabilities.conditional_formatting !== true) {
            return []
        }
        const currentView = activeView.value
        if (currentView !== null) {
            return currentView.state.formatting_rules ?? []
        }
        return personalFormattingRules.value
    })

    const effectiveFormattingRules = computed<readonly ConditionalFormattingRule[]>(() => {
        if (liveSchema.value.capabilities.conditional_formatting !== true) {
            return []
        }
        const base = draftFormattingRules.value ?? formattingRules.value
        if (ephemeralFormattingRules.value.length === 0) {
            return base
        }
        // Transient highlights win first_match precedence and never persist.
        return [...ephemeralFormattingRules.value, ...base]
    })

    const canEditFormattingRules = computed<boolean>(() =>
        Boolean(
            liveSchema.value.capabilities.conditional_formatting === true &&
                liveSchema.value.conditional_formatting?.can_manage === true &&
                (activeView.value === null || activeView.value.can_edit),
        ),
    )

    watch(
        () =>
            liveSchema.value.capabilities.conditional_formatting === true &&
            effectiveFormattingRules.value.length > 0,
        (shouldLoad) => {
            if (
                shouldLoad &&
                !options.formattingEvaluator &&
                formattingModule.value === null
            ) {
                void preloadFormattingEvaluator()
            }
        },
        { immediate: true },
    )

    function buildFormattingEvalContext(): FormattingEvalContext {
        const cfConfig = liveSchema.value.conditional_formatting
        const fieldsByKey = new Map((cfConfig?.fields ?? []).map((field) => [field.key, field]))
        return {
            nowIso: queryState.value.now,
            timezone: liveSchema.value.timezone || queryState.value.timezone || 'UTC',
            fieldsByKey,
            precedence: cfConfig?.precedence ?? 'php_wins',
            mergeStrategy: cfConfig?.merge_strategy ?? 'first_match',
        }
    }

    const evaluatedFormatting = computed<ReadonlyMap<string, EvaluatedRowFormatting>>(() => {
        const evaluator =
            options.formattingEvaluator?.evaluateFormattingForRows ??
            formattingModule.value?.evaluateFormattingForRows
        const cfConfig = liveSchema.value.conditional_formatting
        const rules = effectiveFormattingRules.value
        if (
            liveSchema.value.capabilities.conditional_formatting !== true ||
            !cfConfig ||
            rules.length === 0 ||
            !evaluator
        ) {
            return EMPTY_EVALUATED_FORMATTING
        }
        return evaluator(rows.value, rules, buildFormattingEvalContext())
    })

    function setDraftFormattingRules(rules: readonly ConditionalFormattingRule[] | null): void {
        draftFormattingRules.value = rules === null ? null : rules.map(cloneFormattingRule)
        if (
            rules !== null &&
            liveSchema.value.capabilities.conditional_formatting === true &&
            !options.formattingEvaluator
        ) {
            void preloadFormattingEvaluator()
        }
    }

    function setEphemeralFormattingRules(rules: readonly ConditionalFormattingRule[] | null): void {
        if (
            liveSchema.value.capabilities.conditional_formatting !== true ||
            rules === null ||
            rules.length === 0
        ) {
            ephemeralFormattingRules.value = []
            return
        }
        const maxTransient = Math.min(5, liveSchema.value.conditional_formatting?.max_rules ?? 5)
        ephemeralFormattingRules.value = rules
            .slice(0, maxTransient)
            .map(
                (rule) =>
                    ({
                        ...stripTransientFormattingRule(rule),
                        transient: true,
                    }) as TransientConditionalFormattingRule,
            )
        if (!options.formattingEvaluator) {
            void preloadFormattingEvaluator()
        }
    }

    function clearEphemeralFormattingRules(): void {
        ephemeralFormattingRules.value = []
    }

    function countFormattingRuleMatches(rule: ConditionalFormattingRule): number | null {
        const counter =
            options.formattingEvaluator?.countRuleMatches ??
            formattingModule.value?.countRuleMatches
        if (liveSchema.value.capabilities.conditional_formatting !== true || !counter) {
            return null
        }
        return counter(rows.value, rule, buildFormattingEvalContext())
    }

    async function saveFormattingRules(
        rules: readonly ConditionalFormattingRule[],
    ): Promise<boolean> {
        if (
            liveSchema.value.capabilities.conditional_formatting !== true ||
            !canEditFormattingRules.value
        ) {
            const permissionMsg =
                'You do not have permission to edit conditional formatting rules for this view.'
            formattingError.value = permissionMsg
            throw new Error(permissionMsg)
        }

        formattingError.value = null
        isSavingFormatting.value = true
        const nextRules = rules.map(stripTransientFormattingRule)

        try {
            const currentView = activeView.value
            if (currentView !== null) {
                const updated = await updateView(currentView.id, {
                    state: {
                        ...currentView.state,
                        formatting_rules: nextRules,
                    },
                })
                if (updated === null) {
                    const message =
                        lastViewMutationError !== null
                            ? extractHttpValidationMessage(lastViewMutationError)
                            : viewError.value || 'Failed to save conditional formatting rules.'
                    formattingError.value = message
                    throw lastViewMutationError instanceof Error
                        ? lastViewMutationError
                        : new Error(message)
                }
                draftFormattingRules.value = null
                return true
            }

            const previousPersonal = personalFormattingRules.value
            personalFormattingRules.value = nextRules
            if (liveSchema.value.preference_driver === 'null') {
                draftFormattingRules.value = null
                return true
            }

            try {
                await clientPrefs.savePreferences()
                draftFormattingRules.value = null
                return true
            } catch (err) {
                personalFormattingRules.value = previousPersonal
                formattingError.value = extractHttpValidationMessage(err)
                throw err
            }
        } finally {
            isSavingFormatting.value = false
        }
    }

    let linkedTargetsTableName = ''
    let linkedTargetsCache: ReturnType<typeof tableLinkBus.getLinkedTargets> | null = null
    const getLinkedTargetTables = (): readonly string[] => {
        const name = liveSchema.value.name
        if (linkedTargetsCache === null || linkedTargetsTableName !== name) {
            linkedTargetsTableName = name
            linkedTargetsCache = tableLinkBus.getLinkedTargets(name)
        }
        return linkedTargetsCache.value
    }

    const ai = useTableAi<TCells>({
        schema,
        endpoints,
        schemaHash,
        queryState: readonlyQueryState,
        httpClient,
        transport: resolvedTransport,
        applyQueryState: applyAiStatePatch,
        getUiSnapshot: captureAiUiSnapshot,
        applyUiSnapshot: applyAiUiSnapshot,
        getRowPinning: () => rowPinning.value,
        captureRowPinningSnapshot,
        applyRowPinningBatch,
        restoreRowPinningSnapshot,
        openCompareModal: tableActions.openCompareModal,
        applySelectionPatch: tableActions.applySelectionPatch,
        getImportMapping: () => tableImport.importState.value.mapping,
        setImportMapping: tableImport.setImportMapping,
        getLinkedTargetTables,
        captureRowDrillDownSnapshot: () => captureRowDrillDownSnapshot(),
        executeRowDrillDown: (input) => executeRowDrillDown(input),
        restoreRowDrillDownSnapshot: (snapshot) => restoreRowDrillDownSnapshot(snapshot),
        getChartSnapshot: () => ({
            composedCharts: composedCharts.value,
            isChartsExpanded: isChartsExpanded.value,
        }),
        applyChartSnapshot: (snapshot) => {
            const currentFingerprint = chartAffectingFingerprint.value
            for (const entry of snapshot.composedCharts) {
                if (!resolvedFingerprintByPreview.has(entry.preview)) {
                    resolvedFingerprintByPreview.set(entry.preview, currentFingerprint)
                }
            }
            composedCharts.value = snapshot.composedCharts
            isChartsExpanded.value = snapshot.isChartsExpanded
        },
        getSelection: () => ({
            keys: tableActions.selectedKeys.value,
            excluded_keys: tableActions.excludedKeys.value,
            select_all_matching: tableActions.selectAllMatching.value,
            cohort: tableActions.activeSelectionCohort.value,
        }),
        closeActionDialog: tableActions.closeActionDialog,
        executeConfirmedAiAction: tableActions.executeConfirmedAiAction,
        validateActionFieldWithPrecognition: tableActions.validateActionFieldWithPrecognition,
        selectedRowKeys: tableActions.selectedKeys,
        dirtyCells: batchEditing.dirtyCells,
        stageCellChange: batchEditing.stageCellChange,
        toggleBatchEditMode: batchEditing.toggleBatchEditMode,
        getFormattingRules: () => formattingRules.value,
        getEphemeralFormattingRules: () => ephemeralFormattingRules.value,
        setEphemeralFormattingRules,
        clearEphemeralFormattingRules,
        setDraftFormattingRules,
        saveFormattingRules,
        canEditFormattingRules,
        countFormattingRuleMatches: (rule) => countFormattingRuleMatches(rule),
        getFormattingMatchedRowCount: () => evaluatedFormatting.value.size,
        getFormattingRowCount: () => rows.value.length,
        activeViewId: activeViewId as Readonly<typeof activeViewId>,
        saveFormulaColumn: async (payload) => {
            const setEndpoint = liveEndpoints.value.set
            if (!setEndpoint) {
                return false
            }
            await resolvedTransport.mutateSet(setEndpoint, payload, {
                idempotencyKey: generateIdempotencyKey(),
            })
            await connection.refresh({
                forceWriteConnection: true,
                include: ['schema', 'rows', 'summaries'],
            })
            return true
        },
        getActiveViewId: () => activeViewId.value,
        getViews: () => views.value,
        getCurrentViewState: () => buildCurrentViewState(),
        saveView: (input) => saveView(input),
        updateView: (viewId, input) => updateView(viewId, input),
        applyView: (viewId) => applyView(viewId),
        getViewError: () => viewError.value,
        getQuickCreateValues: () => tableActions.quickCreateValues.value,
        getQuickCreateErrors: () => tableActions.quickCreateErrors.value,
        applyQuickCreatePrefill: tableActions.applyQuickCreatePrefill,
        pluginTranslator: pluginContext.t,
        createBriefSnapshot: (state) =>
            createShareableSnapshot({ copy: false, state, source: 'ai_brief' }),
        auditBriefCopy: ({ format, includedSnapshot, snapshotId }) => {
            const setEndpoint = liveEndpoints.value.set
            if (!setEndpoint) {
                return
            }
            void resolvedTransport
                .mutateSet<AuditAiBriefCopyResponse>(setEndpoint, {
                    operation: 'audit_ai_brief_copy',
                    format,
                    included_snapshot: includedSnapshot,
                    snapshot_id: snapshotId,
                })
                .catch(() => {})
        },
        onError: options.onError,
    })
    resetAiFormattingState = ai.resetFormattingState
    dismissAiQuickCreate = ai.dismissQuickCreatePrefill

    async function commitBatchChanges(): Promise<BatchComponentInteractionResponse<TCells>> {
        if (isFrozenArchiveMode.value) {
            return { ok: false, updated_rows: [], count: 0 }
        }
        const response = await batchEditing.commitBatchChanges()
        if (response.ok === true) {
            if (batchEditing.aiStagedCount.value === 0) {
                ai.clearAiBatchEdit()
            }
            refreshHygieneIfOpen?.()
        }
        return response
    }

    function discardBatchChanges(): void {
        batchEditing.discardBatchChanges()
        ai.clearAiBatchEdit()
    }

    function discardAiStagedChanges(): void {
        batchEditing.discardAiStagedChanges()
        ai.clearAiBatchEdit()
    }

    watch(
        [chartAffectingFingerprint, isChartsExpanded],
        ([fingerprint, expanded]) => {
            if (!expanded || composedCharts.value.length === 0) {
                return
            }
            const staleEntries = composedCharts.value.filter(
                (entry) => resolvedFingerprintByPreview.get(entry.preview) !== fingerprint,
            )
            if (staleEntries.length === 0) {
                return
            }
            const epoch = ++chartRefreshEpoch
            const staleKeys = new Set(staleEntries.map((entry) => entry.spec.key))
            composedCharts.value = composedCharts.value.map((entry) =>
                staleKeys.has(entry.spec.key) ? { ...entry, isRefreshing: true } : entry,
            )
            const targetState = toNonPaginatedQueryState(queryState.value)

            for (const entry of staleEntries) {
                const originalKey = entry.spec.key
                void ai.resolveChartForState(entry.spec, targetState).then((resolved) => {
                    if (epoch !== chartRefreshEpoch) {
                        return
                    }
                    if (!resolved) {
                        composedCharts.value = composedCharts.value.map((current) =>
                            current.spec.key === originalKey && current.isRefreshing
                                ? { spec: current.spec, preview: current.preview }
                                : current,
                        )
                        return
                    }
                    const nextSpec: AiChartProposalSpec = {
                        ...resolved.chart_proposal,
                        key: originalKey,
                    }
                    resolvedFingerprintByPreview.set(resolved.chart_preview, fingerprint)
                    composedCharts.value = composedCharts.value.map((current) =>
                        current.spec.key === originalKey
                            ? { spec: nextSpec, preview: resolved.chart_preview }
                            : current,
                    )
                })
            }
        },
        { flush: 'post' },
    )

    watch(error, (nextErr) => {
        if (nextErr) {
            options.onError?.(nextErr)
        }
    })

    const columnHelper = createColumnHelper<ServerTableFeatures, TableRow<TCells>>()

    const tableColumns = computed<
        readonly ColumnDef<ServerTableFeatures, TableRow<TCells>, unknown>[]
    >(() => {
        const currentSchema = schema.value
        const leafMap = new Map<
            string,
            ColumnDef<ServerTableFeatures, TableRow<TCells>, unknown>
        >()

        for (const col of currentSchema.columns) {
            const widthPx = parseNumericPx(col.width)
            const minWidthPx = parseNumericPx(col.min_width)
            const maxWidthPx = parseNumericPx(col.max_width)

            leafMap.set(
                col.key,
                columnHelper.accessor((row) => row.cells[col.key], {
                    id: col.key,
                    header: col.label,
                    enableSorting: col.sortable,
                    enableMultiSort: currentSchema.capabilities.multi_sort,
                    enableHiding: col.toggleable,
                    enablePinning: col.pinnable,
                    enableResizing: col.resizable ?? currentSchema.capabilities.column_resizing,
                    enableColumnFilter: false,
                    enableGlobalFilter: col.searchable,
                    ...(widthPx !== null ? { size: widthPx } : {}),
                    ...(minWidthPx !== null ? { minSize: minWidthPx } : {}),
                    ...(maxWidthPx !== null ? { maxSize: maxWidthPx } : {}),
                    meta: {
                        schema: col,
                        align: col.align,
                    },
                }),
            )
        }

        if (currentSchema.column_groups.length === 0) {
            return Array.from(leafMap.values())
        }

        const groupByColKey = new Map<string, (typeof currentSchema.column_groups)[number]>()
        for (const group of currentSchema.column_groups) {
            for (const colKey of group.columns) {
                if (!groupByColKey.has(colKey)) {
                    groupByColKey.set(colKey, group)
                }
            }
        }

        const emittedGroups = new Set<string>()
        const defs: ColumnDef<ServerTableFeatures, TableRow<TCells>, unknown>[] = []

        for (const col of currentSchema.columns) {
            const group = groupByColKey.get(col.key)
            if (!group) {
                const leaf = leafMap.get(col.key)
                if (leaf) {
                    defs.push(leaf)
                }
                continue
            }

            if (emittedGroups.has(group.key)) {
                continue
            }
            emittedGroups.add(group.key)

            const childDefs: ColumnDef<ServerTableFeatures, TableRow<TCells>, unknown>[] = []
            for (const memberKey of group.columns) {
                const leaf = leafMap.get(memberKey)
                if (leaf) {
                    childDefs.push(leaf)
                }
            }

            if (childDefs.length > 0) {
                defs.push(
                    columnHelper.group({
                        id: `_group_${group.key}`,
                        header: group.label,
                        meta: {
                            align: group.align ?? 'center',
                            group,
                        },
                        columns: childDefs,
                    }),
                )
            }
        }

        return defs
    })

    const paginationState = computed<PaginationState>(() => ({
        pageIndex: Math.max(0, readonlyQueryState.value.page - 1),
        pageSize: readonlyQueryState.value.per_page,
    }))

    const sortingState = computed<SortingState>(() =>
        readonlyQueryState.value.sort.map((clause) => ({
            id: clause.column,
            desc: clause.direction === 'desc',
        })),
    )

    const columnFiltersState = computed<ColumnFiltersState>(() =>
        Object.entries(readonlyQueryState.value.filters)
            .filter(([, val]) => !isEmptyFilterValue(val))
            .map(([id, value]) => ({ id, value })),
    )

    const pageCount = computed<number>(() => {
        const currentMeta = meta.value
        if (currentMeta.mode === 'none') {
            return 1
        }
        if (currentMeta.mode === 'offset') {
            return Math.max(1, currentMeta.last_page)
        }
        return -1
    })

    const rowCount = computed<number>(() => {
        const total = meta.value.total
        return typeof total === 'number' ? total : rows.value.length
    })

    const sortableColumnSet = computed<Set<string>>(
        () => new Set(schema.value.columns.filter((col) => col.sortable).map((col) => col.key)),
    )

    const effectiveRowPinning = computed<RowPinningState>(() => {
        if (isFrozenArchiveMode.value) {
            return { top: [], bottom: [] }
        }
        const top = [...rowPinning.value.top]
        const bottom = [...rowPinning.value.bottom]
        if (liveSchema.value.selection.pin_selected_rows !== false) {
            const existing = new Set([...top, ...bottom])
            for (const key of Object.keys(tableActions.selectedRowCache.value)) {
                if (!existing.has(key)) {
                    top.push(key)
                    existing.add(key)
                }
            }
        }
        return { top, bottom }
    })

    const tableGridRows = computed<readonly TableRow<TCells>[]>(() => {
        if (isLinkedEmpty.value) {
            return []
        }
        let currentRows: readonly TableRow<TCells>[]
        if (isVirtualized.value) {
            const _v = chunkCacheVersion.value
            void _v
            const total = virtualTotal.value
            const range = renderRange.value
            const cSize = virtualChunkSize.value
            const boundedEnd = Math.min(total, range.renderEnd)
            const windowRows: TableRow<TCells>[] = []
            for (let idx = Math.max(0, range.renderStart); idx < boundedEnd; idx++) {
                const chunkIdx = Math.floor(idx / cSize)
                const row = chunkCache.get(chunkIdx)?.[idx - chunkIdx * cSize]
                if (row !== undefined) {
                    windowRows.push(row)
                }
            }
            currentRows = windowRows
        } else {
            currentRows = rows.value
        }

        const currentKeys = new Set(currentRows.map((row) => row._key))
        const extraRows: TableRow<TCells>[] = []
        const addedKeys = new Set<string>()
        const pinState = effectiveRowPinning.value
        const allowSelectedPin = liveSchema.value.selection.pin_selected_rows !== false

        for (const key of [...pinState.top, ...pinState.bottom]) {
            if (currentKeys.has(key) || addedKeys.has(key)) {
                continue
            }
            const cached =
                pinnedRowCache.value[key] ??
                (allowSelectedPin ? tableActions.selectedRowCache.value[key] : undefined)
            if (cached) {
                extraRows.push(cached)
                addedKeys.add(key)
            }
        }

        return extraRows.length > 0 ? [...extraRows, ...currentRows] : currentRows
    })

    const table = useTable<ServerTableFeatures, TableRow<TCells>>({
        features: serverTableFeatures,
        columns: tableColumns,
        data: tableGridRows,
        getRowId: (row) => row._key,
        manualPagination: true,
        manualSorting: true,
        manualFiltering: true,
        manualExpanding: true,
        enableMultiSort: computed(() => schema.value.capabilities.multi_sort),
        maxMultiSortColCount: computed(() => schema.value.capabilities.max_sort_columns),
        enableSortingRemoval: true,
        enableColumnPinning: computed(() => schema.value.capabilities.column_pinning),
        enableColumnResizing: computed(() => schema.value.capabilities.column_resizing),
        columnResizeMode: 'onChange',
        enableRowPinning: computed(
            () =>
                !isFrozenArchiveMode.value &&
                (liveSchema.value.capabilities.row_pinning ||
                    rows.value.some((row) => row._pinned === 'top' || row._pinned === 'bottom') ||
                    Object.keys(pinnedRowCache.value).length > 0 ||
                    (liveSchema.value.selection.pin_selected_rows !== false &&
                        Object.keys(tableActions.selectedRowCache.value).length > 0)),
        ),
        keepPinnedRows: false,
        enableRowSelection: (row) =>
            !isFrozenArchiveMode.value && tableActions.isRowSelectable(row.original),
        columnResizeDirection: computed<ColumnResizeDirection>(() => schema.value.dir),
        pageCount,
        rowCount,
        state: {
            get pagination() {
                return paginationState.value
            },
            get sorting() {
                return sortingState.value
            },
            get columnFilters() {
                return columnFiltersState.value
            },
            get globalFilter() {
                return readonlyQueryState.value.search
            },
            get columnVisibility() {
                return isFrozenArchiveMode.value ? {} : columnVisibility.value
            },
            get columnOrder() {
                return isFrozenArchiveMode.value
                    ? schema.value.columns.map((col) => col.key)
                    : columnOrder.value
            },
            get columnPinning() {
                return isFrozenArchiveMode.value ? { start: [], end: [] } : columnPinning.value
            },
            get columnSizing() {
                return columnSizing.value
            },
            get expanded() {
                return isFrozenArchiveMode.value ? {} : expanded.value
            },
            get rowPinning() {
                return effectiveRowPinning.value
            },
            get rowSelection() {
                return isFrozenArchiveMode.value ? {} : rowSelection.value
            },
        },
        onPaginationChange: (updater) => {
            if (isFrozenArchiveMode.value) {
                const activeId = frozenSnapshots.activeSnapshot.value?.id
                if (!activeId) {
                    return
                }
                const next = functionalUpdate(updater, paginationState.value)
                const { allowed: allowedPerPage } = resolveModePerPageConfig(
                    schema.value,
                    'table',
                    meta.value,
                )
                const normalizedSize =
                    allowedPerPage.length === 0 || allowedPerPage.includes(next.pageSize)
                        ? next.pageSize
                        : frozenSnapshots.archiveQuery.value.per_page
                const perPageChanged = normalizedSize !== frozenSnapshots.archiveQuery.value.per_page
                void frozenSnapshots.openSnapshot(activeId, {
                    page: perPageChanged ? 1 : Math.max(1, next.pageIndex + 1),
                    per_page: normalizedSize,
                })
                return
            }
            if (liveSchema.value.pagination_mode === 'none' || meta.value.mode === 'none') {
                return
            }
            const next = functionalUpdate(updater, paginationState.value)
            const { allowed: allowedPerPage } = resolveModePerPageConfig(
                liveSchema.value,
                queryState.value.mode,
                meta.value,
            )
            const normalizedSize =
                allowedPerPage.length === 0 || allowedPerPage.includes(next.pageSize)
                    ? next.pageSize
                    : queryState.value.per_page
            const perPageChanged = normalizedSize !== queryState.value.per_page

            commitQueryState({
                page: perPageChanged ? 1 : Math.max(1, next.pageIndex + 1),
                cursor: null,
                per_page: normalizedSize,
            })
        },
        onSortingChange: (updater) => {
            if (isFrozenArchiveMode.value) {
                const activeId = frozenSnapshots.activeSnapshot.value?.id
                if (!activeId) {
                    return
                }
                const next = functionalUpdate(updater, sortingState.value)
                const allowed = sortableColumnSet.value
                const maxCols = schema.value.capabilities.multi_sort
                    ? Math.max(1, schema.value.capabilities.max_sort_columns)
                    : 1
                const nextSorts: SortClause[] = next
                    .filter((item) => allowed.has(item.id))
                    .slice(0, maxCols)
                    .map((item) => ({
                        column: item.id,
                        direction: item.desc ? 'desc' : 'asc',
                    }))
                void frozenSnapshots.openSnapshot(activeId, {
                    sort: nextSorts,
                    page: 1,
                })
                return
            }
            const next = functionalUpdate(updater, sortingState.value)
            const allowed = sortableColumnSet.value
            const maxCols = liveSchema.value.capabilities.multi_sort
                ? Math.max(1, liveSchema.value.capabilities.max_sort_columns)
                : 1

            const nextSorts: SortClause[] = next
                .filter((item) => allowed.has(item.id))
                .slice(0, maxCols)
                .map((item) => ({
                    column: item.id,
                    direction: item.desc ? 'desc' : 'asc',
                }))

            commitQueryState({
                sort: nextSorts,
                page: 1,
                cursor: null,
            })
        },
        onColumnFiltersChange: (updater) => {
            if (isFrozenArchiveMode.value) {
                return
            }
            const next = functionalUpdate(updater, columnFiltersState.value)
            const nextFilters: Record<string, FilterValue> = {}
            for (const entry of next) {
                if (!isEmptyFilterValue(entry.value)) {
                    nextFilters[entry.id] = entry.value as FilterValue
                }
            }
            commitQueryState({
                filters: nextFilters,
                page: 1,
                cursor: null,
            })
        },
        onGlobalFilterChange: (updater) => {
            const current = isFrozenArchiveMode.value
                ? archiveSearchInput.value
                : searchInput.value
            const next = functionalUpdate(updater, current)
            setSearch(typeof next === 'string' ? next : '')
        },
        onColumnVisibilityChange: (updater) => {
            columnVisibility.value = functionalUpdate(updater, columnVisibility.value)
        },
        onColumnOrderChange: (updater) => {
            columnOrder.value = functionalUpdate(updater, columnOrder.value)
        },
        onColumnPinningChange: (updater) => {
            columnPinning.value = functionalUpdate(updater, columnPinning.value)
        },
        onColumnSizingChange: (updater) => {
            columnSizing.value = functionalUpdate(updater, columnSizing.value)
        },
        onExpandedChange: (updater) => {
            expanded.value = functionalUpdate(updater, expanded.value)
        },
        onRowPinningChange: (updater) => {
            rowPinning.value = functionalUpdate(updater, rowPinning.value)
        },
        onRowSelectionChange: (updater) => {
            rowSelection.value = functionalUpdate(updater, rowSelection.value)
        },
    })

    function setSearch(value: string): void {
        if (isFrozenArchiveMode.value) {
            archiveSearchInput.value = value
            clearPendingSearchTimer()

            const searchCfg = schema.value.search
            const debounceMs = searchCfg?.debounce_ms ?? 250
            const minLen = searchCfg?.min_length ?? 1
            const maxLen = searchCfg?.max_length ?? 100

            searchTimer = setTimeout(() => {
                searchTimer = undefined
                const activeId = frozenSnapshots.activeSnapshot.value?.id
                if (!isFrozenArchiveMode.value || !activeId) {
                    return
                }
                let normalized = value.trim()
                if (maxLen > 0 && normalized.length > maxLen) {
                    normalized = normalized.slice(0, maxLen)
                }
                if (normalized !== '' && normalized.length < minLen) {
                    return
                }
                if (normalized !== frozenSnapshots.archiveQuery.value.search) {
                    void frozenSnapshots.openSnapshot(activeId, {
                        search: normalized,
                        page: 1,
                    })
                }
            }, debounceMs)
            return
        }

        searchInput.value = value
        clearPendingSearchTimer()

        const searchCfg = liveSchema.value.search
        const debounceMs = searchCfg?.debounce_ms ?? 250
        const minLen = searchCfg?.min_length ?? 1
        const maxLen = searchCfg?.max_length ?? 100

        searchTimer = setTimeout(() => {
            searchTimer = undefined
            let normalized = value.trim()
            if (maxLen > 0 && normalized.length > maxLen) {
                normalized = normalized.slice(0, maxLen)
            }

            if (normalized !== '' && normalized.length < minLen) {
                return
            }

            if (normalized !== queryState.value.search) {
                commitQueryState({
                    search: normalized,
                    page: 1,
                    cursor: null,
                })
            }
        }, debounceMs)
    }

    function resolveModeTransitionPerPage(
        targetMode: string,
        explicitPerPage?: number,
    ): number | undefined {
        const targetConfig = resolveModePerPageConfig(liveSchema.value, targetMode)
        if (explicitPerPage !== undefined) {
            const isValid =
                Number.isFinite(explicitPerPage) &&
                explicitPerPage > 0 &&
                (targetConfig.allowed.length === 0 || targetConfig.allowed.includes(explicitPerPage))
            return isValid ? explicitPerPage : targetConfig.defaultPerPage
        }
        if (targetMode !== queryState.value.mode && targetConfig.isGrid) {
            return targetConfig.defaultPerPage
        }
        if (
            targetConfig.allowed.length > 0 &&
            !targetConfig.allowed.includes(queryState.value.per_page)
        ) {
            return targetConfig.defaultPerPage
        }
        return undefined
    }

    function buildModeChangePatch(nextMode: string): Partial<TableQueryState> {
        if (nextMode === queryState.value.mode) {
            return { mode: nextMode }
        }
        const nextPerPage = resolveModeTransitionPerPage(nextMode)
        const resetViewOptions =
            queryState.value.view_options !== undefined ? { view_options: undefined } : {}
        if (nextPerPage !== undefined) {
            return {
                mode: nextMode,
                per_page: nextPerPage,
                page: 1,
                cursor: null,
                ...resetViewOptions,
            }
        }
        return {
            mode: nextMode,
            ...resetViewOptions,
        }
    }

    function setTab(tabKey: string | null): void {
        if (isFrozenArchiveMode.value) {
            return
        }
        const matchedTab =
            tabKey !== null ? liveSchema.value.tabs.find((tab) => tab.key === tabKey) : undefined
        const patch: Partial<TableQueryState> = {
            tab: tabKey,
            page: 1,
            cursor: null,
        }

        if (matchedTab?.resets_filters === true) {
            patch.filters = {}
        }

        if (matchedTab?.defaults) {
            if (Array.isArray(matchedTab.defaults.sort)) {
                patch.sort = matchedTab.defaults.sort.map((clause) => ({ ...clause }))
            }
            if (typeof matchedTab.defaults.view_mode === 'string') {
                Object.assign(patch, buildModeChangePatch(matchedTab.defaults.view_mode))
            }
            if (Array.isArray(matchedTab.defaults.columns)) {
                const targetSet = new Set(matchedTab.defaults.columns)
                const nextVis: ColumnVisibilityState = {}
                for (const col of liveSchema.value.columns) {
                    nextVis[col.key] = targetSet.has(col.key) || !col.toggleable
                }
                columnVisibility.value = nextVis
            }
        }

        commitQueryState(patch)
    }

    function clearDependentChildren(
        parentKey: string,
        nextFilters: Record<string, FilterValue>,
    ): void {
        for (const filter of liveSchema.value.filters) {
            if (filter.depends_on !== parentKey) {
                continue
            }
            if (filter.key in filterOptionsCache.value) {
                const nextCache = { ...filterOptionsCache.value }
                delete nextCache[filter.key]
                filterOptionsCache.value = nextCache
            }
            if (filter.clear_on_parent_change !== false && filter.key in nextFilters) {
                delete nextFilters[filter.key]
                clearDependentChildren(filter.key, nextFilters)
            }
        }
    }

    function setFilter(key: string, value: FilterValue): void {
        if (isFrozenArchiveMode.value) {
            return
        }
        const nextFilters: Record<string, FilterValue> = { ...queryState.value.filters }
        if (isEmptyFilterValue(value)) {
            delete nextFilters[key]
        } else {
            nextFilters[key] = value
        }

        clearDependentChildren(key, nextFilters)

        commitQueryState({
            filters: cleanFilterMap(nextFilters),
            page: 1,
            cursor: null,
        })
    }

    function clearFilter(key: string): void {
        if (isFrozenArchiveMode.value) {
            return
        }
        if (!(key in queryState.value.filters)) {
            return
        }
        const nextFilters: Record<string, FilterValue> = { ...queryState.value.filters }
        delete nextFilters[key]
        clearDependentChildren(key, nextFilters)

        commitQueryState({
            filters: cleanFilterMap(nextFilters),
            page: 1,
            cursor: null,
        })
    }

    function clearAllFilters(): void {
        if (isFrozenArchiveMode.value) {
            return
        }
        clearPendingSearchTimer()
        searchInput.value = ''
        const defaultTab = liveSchema.value.tabs[0]?.key ?? null
        commitQueryState({
            page: 1,
            cursor: null,
            search: '',
            filters: {},
            filter_presets: [],
            tab: defaultTab,
        })
    }

    function resetAll(): void {
        if (isFrozenArchiveMode.value) {
            return
        }
        clearPendingSearchTimer()
        searchInput.value = ''
        ai.resetFormattingState()
        activeViewId.value = null
        const defaultTab = liveSchema.value.tabs[0]?.key ?? null
        const { defaultPerPage } = resolveModePerPageConfig(
            liveSchema.value,
            queryState.value.mode,
            meta.value,
        )
        const comparisonConfig =
            liveSchema.value.capabilities.period_comparison === true &&
            liveSchema.value.period_comparison?.enabled === true
                ? liveSchema.value.period_comparison
                : null
        const defaultCompareMode =
            comparisonConfig && comparisonConfig.default_mode !== 'off'
                ? comparisonConfig.default_mode
                : undefined
        commitQueryState({
            page: 1,
            cursor: null,
            per_page: defaultPerPage,
            sort: liveSchema.value.default_sort.map((clause) => ({ ...clause })),
            search: '',
            filters: {},
            filter_presets: [],
            tab: defaultTab,
            group_by: null,
            group_by_levels: undefined,
            view: null,
            currency: undefined,
            compare: defaultCompareMode,
            compare_start: undefined,
            compare_end: undefined,
        })
    }

    function toggleSort(columnKey: string, multi?: boolean): void {
        const column = table.getColumn(columnKey)
        if (!column || !column.getCanSort()) {
            return
        }

        const allowMulti = Boolean(multi && schema.value.capabilities.multi_sort)
        column.toggleSorting(undefined, allowMulti)
    }

    function isUnpaginated(): boolean {
        if (isFrozenArchiveMode.value) {
            return false
        }
        return liveSchema.value.pagination_mode === 'none' || meta.value.mode === 'none'
    }

    function setPage(page: number): void {
        if (isFrozenArchiveMode.value) {
            const activeId = frozenSnapshots.activeSnapshot.value?.id
            if (!activeId) {
                return
            }
            const safePage = Math.max(1, Math.floor(page))
            void frozenSnapshots.openSnapshot(activeId, { page: safePage })
            return
        }
        if (isUnpaginated()) {
            return
        }
        const safePage = Math.max(1, Math.floor(page))
        commitQueryState({
            page: safePage,
            cursor: null,
        })
    }

    function setCursor(cursor: string | null): void {
        if (isFrozenArchiveMode.value || isUnpaginated()) {
            return
        }
        commitQueryState({
            page: 1,
            cursor,
        })
    }

    function nextPage(): void {
        if (isFrozenArchiveMode.value) {
            if (!meta.value.has_more) {
                return
            }
            setPage(frozenSnapshots.archiveQuery.value.page + 1)
            return
        }
        if (isUnpaginated()) {
            return
        }
        const currentMeta = meta.value
        if (!currentMeta.has_more) {
            return
        }

        if (currentMeta.mode === 'load_more') {
            void loadMore()
            return
        }

        if (currentMeta.mode === 'cursor') {
            if (currentMeta.next_cursor !== null) {
                setCursor(currentMeta.next_cursor)
            }
            return
        }

        setPage(queryState.value.page + 1)
    }

    function previousPage(): void {
        if (isFrozenArchiveMode.value) {
            if (!meta.value.has_previous || frozenSnapshots.archiveQuery.value.page <= 1) {
                return
            }
            setPage(frozenSnapshots.archiveQuery.value.page - 1)
            return
        }
        if (isUnpaginated()) {
            return
        }
        const currentMeta = meta.value
        if (!currentMeta.has_previous) {
            return
        }

        if (currentMeta.mode === 'cursor' || currentMeta.mode === 'load_more') {
            if (currentMeta.prev_cursor !== null) {
                setCursor(currentMeta.prev_cursor)
            }
            return
        }

        if (queryState.value.page > 1) {
            setPage(queryState.value.page - 1)
        }
    }

    function firstPage(): void {
        if (isFrozenArchiveMode.value) {
            setPage(1)
            return
        }
        if (isUnpaginated()) {
            return
        }
        const currentMeta = meta.value
        if (currentMeta.mode === 'cursor' || currentMeta.mode === 'load_more') {
            setCursor(null)
            return
        }

        setPage(1)
    }

    function lastPage(): void {
        if (isFrozenArchiveMode.value) {
            if (meta.value.mode === 'offset' && meta.value.last_page >= 1) {
                setPage(meta.value.last_page)
            }
            return
        }
        if (isUnpaginated()) {
            return
        }
        const currentMeta = meta.value
        if (currentMeta.mode === 'offset' && currentMeta.last_page >= 1) {
            setPage(currentMeta.last_page)
        }
    }

    function setPerPage(size: number): void {
        if (isFrozenArchiveMode.value) {
            const activeId = frozenSnapshots.activeSnapshot.value?.id
            if (!activeId) {
                return
            }
            const { allowed } = resolveModePerPageConfig(schema.value, 'table', meta.value)
            if (allowed.length > 0 && !allowed.includes(size)) {
                return
            }
            void frozenSnapshots.openSnapshot(activeId, { page: 1, per_page: size })
            return
        }
        if (isUnpaginated()) {
            return
        }
        const { allowed } = resolveModePerPageConfig(
            liveSchema.value,
            queryState.value.mode,
            meta.value,
        )
        if (allowed.length > 0 && !allowed.includes(size)) {
            return
        }

        commitQueryState({
            page: 1,
            cursor: null,
            per_page: size,
        })
    }

    const hasMore = computed<boolean>(() => meta.value.has_more)
    const canLoadMore = computed<boolean>(
        () =>
            !isFrozenArchiveMode.value &&
            liveSchema.value.pagination_mode === 'load_more' &&
            meta.value.has_more &&
            (meta.value.next_cursor ?? null) !== null,
    )
    const isLoadingMore = computed<boolean>(
        () => !isFrozenArchiveMode.value && isAppendingLoadMore.value && isFetching.value,
    )

    async function loadMore(): Promise<void> {
        if (isFrozenArchiveMode.value || !canLoadMore.value || isLoadingMore.value) {
            return
        }
        const nextCursor = meta.value.next_cursor ?? null
        if (nextCursor === null) {
            return
        }
        isAppendingLoadMore.value = true
        setCursor(nextCursor)
    }

    function prefetchNextPage(): void {
        if (isFrozenArchiveMode.value || isUnpaginated()) {
            return
        }
        const currentMeta = meta.value
        if (!currentMeta.has_more) {
            return
        }

        const nextState: TableQueryState =
            currentMeta.mode === 'cursor' || currentMeta.mode === 'load_more'
                ? {
                      ...cloneQueryState(queryState.value),
                      page: 1,
                      cursor: currentMeta.next_cursor,
                  }
                : {
                      ...cloneQueryState(queryState.value),
                      page: queryState.value.page + 1,
                      cursor: null,
                  }

        if (
            (currentMeta.mode === 'cursor' || currentMeta.mode === 'load_more') &&
            nextState.cursor === null
        ) {
            return
        }

        if (connection.prefetchPage) {
            connection.prefetchPage(nextState)
            return
        }
        resolvedTransport.prefetchPage?.(nextState)
    }

    watch(
        () => [options.prefetchNextPage, meta.value, queryState.value] as const,
        ([shouldPrefetch]) => {
            if (shouldPrefetch) {
                prefetchNextPage()
            }
        },
        { immediate: true, flush: 'sync' },
    )

    function setColumnVisible(key: string, visible: boolean): void {
        if (isFrozenArchiveMode.value) {
            return
        }
        const col = liveSchema.value.columns.find((entry) => entry.key === key)
        if (col && !col.toggleable && !visible) {
            return
        }
        columnVisibility.value = {
            ...columnVisibility.value,
            [key]: visible,
        }
    }

    function reorderColumns(keys: string[]): void {
        if (isFrozenArchiveMode.value) {
            return
        }
        columnOrder.value = [...keys]
    }

    function moveColumn(sourceKey: string, targetKey: string): void {
        if (isFrozenArchiveMode.value || !liveSchema.value.capabilities.column_ordering || sourceKey === targetKey) {
            return
        }
        const sourceCol = liveSchema.value.columns.find((col) => col.key === sourceKey)
        const targetCol = liveSchema.value.columns.find((col) => col.key === targetKey)
        if (!sourceCol || !targetCol) {
            return
        }
        if (sourceCol.meta?.['locked'] === true || targetCol.meta?.['locked'] === true) {
            return
        }
        const sourceZone = getColumnPinZone(columnPinning.value, sourceKey)
        const targetZone = getColumnPinZone(columnPinning.value, targetKey)
        if (sourceZone !== targetZone) {
            return
        }

        const currentOrder =
            columnOrder.value.length > 0
                ? [...columnOrder.value]
                : liveSchema.value.columns.map((col) => col.key)
        const fromIdx = currentOrder.indexOf(sourceKey)
        const toIdx = currentOrder.indexOf(targetKey)
        if (fromIdx < 0 || toIdx < 0) {
            return
        }

        const nextOrder = [...currentOrder]
        const [moved] = nextOrder.splice(fromIdx, 1)
        if (moved === undefined) {
            return
        }
        nextOrder.splice(toIdx, 0, moved)
        columnOrder.value = nextOrder

        if (sourceZone === 'start') {
            const nextStart = [...columnPinning.value.start]
            const sFrom = nextStart.indexOf(sourceKey)
            const sTo = nextStart.indexOf(targetKey)
            if (sFrom >= 0 && sTo >= 0) {
                const [pinnedMoved] = nextStart.splice(sFrom, 1)
                if (pinnedMoved !== undefined) {
                    nextStart.splice(sTo, 0, pinnedMoved)
                    columnPinning.value = { ...columnPinning.value, start: nextStart }
                }
            }
        } else if (sourceZone === 'end') {
            const nextEnd = [...columnPinning.value.end]
            const eFrom = nextEnd.indexOf(sourceKey)
            const eTo = nextEnd.indexOf(targetKey)
            if (eFrom >= 0 && eTo >= 0) {
                const [pinnedMoved] = nextEnd.splice(eFrom, 1)
                if (pinnedMoved !== undefined) {
                    nextEnd.splice(eTo, 0, pinnedMoved)
                    columnPinning.value = { ...columnPinning.value, end: nextEnd }
                }
            }
        }

        const driver = liveSchema.value.preference_driver
        if (driver === 'session' || driver === 'database') {
            void clientPrefs.savePreferences()
        }
    }

    function pinColumn(key: string, position: PinPosition | false): void {
        if (isFrozenArchiveMode.value) {
            return
        }
        const col = liveSchema.value.columns.find((entry) => entry.key === key)
        if (position !== false && col && !col.pinnable) {
            return
        }
        const nextStart = columnPinning.value.start.filter((id) => id !== key)
        const nextEnd = columnPinning.value.end.filter((id) => id !== key)

        if (position === 'left') {
            nextStart.push(key)
        } else if (position === 'right') {
            nextEnd.push(key)
        }

        columnPinning.value = {
            start: nextStart,
            end: nextEnd,
        }
    }

    function setDensity(nextDensity: TableDensity): void {
        density.value = nextDensity
    }

    function setWrapMode(nextMode: WrapMode): void {
        wrapMode.value = nextMode
    }

    function setColumnWrapMode(key: string, mode: WrapMode | null): void {
        if (
            !isSafePreferenceKey(key) ||
            !liveSchema.value.columns.some((col) => col.key === key)
        ) {
            return
        }
        if (mode !== null && !VALID_WRAP_MODES.has(mode)) {
            return
        }
        const next = { ...columnWrapModes.value }
        if (mode === null) {
            delete next[key]
        } else {
            next[key] = mode
        }
        columnWrapModes.value = next
    }

    function autoFitColumn(columnKey: string, widthPx?: number): void {
        const col = liveSchema.value.columns.find((entry) => entry.key === columnKey)
        if (!col) {
            return
        }
        const minPx = parseNumericPx(col.min_width) ?? 80
        const maxPx = parseNumericPx(col.max_width) ?? 480

        let targetWidth = widthPx
        if (targetWidth === undefined) {
            let maxLen = col.label.length + (col.unit ? col.unit.length + 3 : 0)
            for (const row of rows.value) {
                const val = row.cells[columnKey]
                if (val !== null && val !== undefined) {
                    maxLen = Math.max(maxLen, String(val).length)
                }
            }
            targetWidth = Math.round(maxLen * 8.5 + 32)
        }

        const clamped = Math.min(Math.max(targetWidth, minPx), Math.max(minPx, maxPx))
        columnSizing.value = {
            ...columnSizing.value,
            [columnKey]: clamped,
        }
    }

    function applyColumnSet(setKey: string): void {
        if (isFrozenArchiveMode.value) {
            return
        }
        const columnSet = liveSchema.value.column_sets.find((s) => s.key === setKey)
        if (!columnSet) {
            return
        }

        const targetSet = new Set(columnSet.columns)
        const nextVisibility: ColumnVisibilityState = {}
        for (const col of liveSchema.value.columns) {
            nextVisibility[col.key] = targetSet.has(col.key) || !col.toggleable
        }

        const schemaKeys = liveSchema.value.columns.map((col) => col.key)
        const nextOrder = mergeColumnOrder(columnSet.columns, schemaKeys)

        columnVisibility.value = nextVisibility
        columnOrder.value = nextOrder
    }

    function buildCurrentViewState(): SavedViewStateSchema {
        const visible = liveSchema.value.columns
            .filter((col) => columnVisibility.value[col.key] !== false)
            .map((col) => col.key)

        const widths: Record<string, number> = {}
        for (const [k, v] of Object.entries(columnSizing.value)) {
            if (typeof v === 'number' && Number.isFinite(v) && v > 0) {
                widths[k] = v
            }
        }

        const activeFormattingRules = draftFormattingRules.value ?? formattingRules.value
        const sanitizedViewOptions = sanitizeViewOptions(queryState.value.view_options)
        const activeCurrency = normalizeCurrencyParam(queryState.value.currency)

        return {
            filters: cleanFilterMap(queryState.value.filters),
            search: queryState.value.search,
            sort: queryState.value.sort.map((clause) => ({ ...clause })),
            per_page: queryState.value.per_page,
            tab: queryState.value.tab,
            filter_presets: [...queryState.value.filter_presets],
            group_by: queryState.value.group_by,
            mode: queryState.value.mode,
            columns: {
                visible,
                order: [...columnOrder.value],
                pinned: {
                    left: [...columnPinning.value.start],
                    right: [...columnPinning.value.end],
                },
                ...(Object.keys(widths).length > 0 ? { widths } : {}),
            },
            ...(liveSchema.value.capabilities.conditional_formatting === true &&
            activeFormattingRules.length > 0
                ? { formatting_rules: activeFormattingRules.map(stripTransientFormattingRule) }
                : {}),
            ...(canComparePeriods.value && queryState.value.compare !== undefined
                ? { compare: queryState.value.compare }
                : {}),
            ...(canComparePeriods.value &&
            queryState.value.compare === 'custom' &&
            queryState.value.compare_start !== undefined
                ? { compare_start: queryState.value.compare_start }
                : {}),
            ...(canComparePeriods.value &&
            queryState.value.compare === 'custom' &&
            queryState.value.compare_end !== undefined
                ? { compare_end: queryState.value.compare_end }
                : {}),
            ...(sanitizedViewOptions !== undefined ? { view_options: sanitizedViewOptions } : {}),
            ...(fxConfig.value !== null && activeCurrency !== undefined
                ? { currency: activeCurrency }
                : {}),
        }
    }

    function applyView(viewId: string | null): void {
        if (isFrozenArchiveMode.value) {
            return
        }
        if (viewId === null) {
            ai.resetFormattingState()
            activeViewId.value = null
            commitQueryState({ view: null, page: 1, cursor: null })
            return
        }

        const view = views.value.find((entry) => entry.id === viewId)
        if (!view) {
            return
        }

        ai.resetFormattingState()
        activeViewId.value = view.id
        const vs = view.state

        if (vs.columns) {
            if (Array.isArray(vs.columns.visible)) {
                const visibleSet = new Set(vs.columns.visible)
                const nextVis: ColumnVisibilityState = {}
                for (const col of liveSchema.value.columns) {
                    nextVis[col.key] = visibleSet.has(col.key) || !col.toggleable
                }
                columnVisibility.value = nextVis
            }
            if (Array.isArray(vs.columns.order) && vs.columns.order.length > 0) {
                const schemaKeys = liveSchema.value.columns.map((c) => c.key)
                const schemaSet = new Set(schemaKeys)
                const nextOrder = vs.columns.order.filter((k) => schemaSet.has(k))
                for (const key of schemaKeys) {
                    if (!nextOrder.includes(key)) {
                        nextOrder.push(key)
                    }
                }
                columnOrder.value = nextOrder
            }
            if (vs.columns.pinned) {
                columnPinning.value = toTanStackPinning(vs.columns.pinned)
            }
            if (vs.columns.widths) {
                columnSizing.value = { ...vs.columns.widths }
            }
        }

        const nextSearch = vs.search ?? ''
        clearPendingSearchTimer()
        searchInput.value = nextSearch

        const matchedTab =
            typeof vs.tab === 'string' && vs.tab !== ''
                ? liveSchema.value.tabs.find((tab) => tab.key === vs.tab)
                : undefined
        const tabViewMode =
            typeof matchedTab?.defaults?.view_mode === 'string' &&
            matchedTab.defaults.view_mode !== ''
                ? matchedTab.defaults.view_mode
                : undefined
        const explicitMode =
            typeof vs.mode === 'string' && vs.mode !== '' ? vs.mode : undefined
        const resolvedMode = explicitMode ?? tabViewMode
        const targetMode = resolvedMode ?? queryState.value.mode
        const resolvedPerPage = isUnpaginated()
            ? liveSchema.value.default_per_page
            : resolveModeTransitionPerPage(targetMode, vs.per_page)

        const defaultCmpMode =
            canComparePeriods.value &&
            liveSchema.value.period_comparison &&
            liveSchema.value.period_comparison.default_mode !== 'off'
                ? liveSchema.value.period_comparison.default_mode
                : undefined
        const resolvedCompare =
            canComparePeriods.value && vs.compare !== undefined && vs.compare !== null
                ? vs.compare === 'off' && defaultCmpMode === undefined
                    ? undefined
                    : vs.compare
                : defaultCmpMode
        const resolvedCompareStart =
            resolvedCompare === 'custom' &&
            typeof vs.compare_start === 'string' &&
            vs.compare_start !== ''
                ? vs.compare_start
                : undefined
        const resolvedCompareEnd =
            resolvedCompare === 'custom' &&
            typeof vs.compare_end === 'string' &&
            vs.compare_end !== ''
                ? vs.compare_end
                : undefined

        const resolvedGroupByLevels =
            vs.group_by !== undefined ? normalizeGroupByLevels(vs.group_by) : null
        const resolvedViewOptions =
            vs.view_options !== undefined ? sanitizeViewOptions(vs.view_options) : undefined
        const resolvedCurrency =
            fxConfig.value !== null && vs.currency !== undefined
                ? normalizeCurrencyParam(vs.currency)
                : undefined

        const defaultTab = liveSchema.value.tabs[0]?.key ?? null
        commitQueryState({
            view: view.id,
            page: 1,
            cursor: null,
            search: nextSearch,
            filters: vs.filters ? cleanFilterMap(vs.filters) : {},
            sort: Array.isArray(vs.sort)
                ? vs.sort.map((clause) => ({ ...clause }))
                : liveSchema.value.default_sort.map((clause) => ({ ...clause })),
            ...(resolvedPerPage !== undefined ? { per_page: resolvedPerPage } : {}),
            ...(vs.tab !== undefined
                ? { tab: vs.tab }
                : view.is_preset
                  ? { tab: defaultTab }
                  : {}),
            ...(vs.filter_presets !== undefined
                ? { filter_presets: [...vs.filter_presets] }
                : {}),
            ...(resolvedGroupByLevels !== null
                ? {
                      group_by:
                          resolvedGroupByLevels.length > 0
                              ? resolvedGroupByLevels.join(',')
                              : null,
                      group_by_levels:
                          resolvedGroupByLevels.length > 1 ? resolvedGroupByLevels : undefined,
                  }
                : {}),
            ...(resolvedMode !== undefined ? { mode: resolvedMode } : {}),
            ...(vs.view_options !== undefined ? { view_options: resolvedViewOptions } : {}),
            ...(fxConfig.value !== null && vs.currency !== undefined
                ? { currency: resolvedCurrency }
                : {}),
            compare: resolvedCompare,
            compare_start: resolvedCompareStart,
            compare_end: resolvedCompareEnd,
        })
    }

    async function saveView(input: SaveViewInput): Promise<SavedViewSchema | null> {
        if (isFrozenArchiveMode.value) {
            return null
        }
        const driver = liveSchema.value.preference_driver
        if (!liveSchema.value.capabilities.saved_views || driver === 'null') {
            return null
        }

        viewError.value = null
        lastViewMutationError = null
        const viewState = input.state ?? buildCurrentViewState()

        if (driver === 'client') {
            const newView: SavedViewSchema = {
                id: `client_${generateIdempotencyKey()}`,
                name: input.name.trim(),
                group: input.group ?? null,
                is_preset: false,
                is_shared: false,
                is_locked: false,
                is_pinned: Boolean(input.is_pinned),
                is_default: Boolean(input.is_default),
                can_edit: true,
                state: viewState,
            }
            const nextClientViews = input.is_default
                ? clientPrefs.clientViews.value.map((v) => ({ ...v, is_default: false }))
                : [...clientPrefs.clientViews.value]
            clientPrefs.saveClientViews([...nextClientViews, newView])
            activeViewId.value = newView.id
            return newView
        }

        const setEndpoint = liveEndpoints.value.set
        if (!setEndpoint) {
            return null
        }

        isSavingView.value = true
        try {
            const response = await resolvedTransport.mutateSet<SaveViewResponse>(
                setEndpoint,
                {
                    operation: 'save_view',
                    name: input.name.trim(),
                    ...(input.group !== undefined ? { group: input.group } : {}),
                    ...(input.is_shared !== undefined ? { is_shared: input.is_shared } : {}),
                    ...(input.is_locked !== undefined ? { is_locked: input.is_locked } : {}),
                    ...(input.is_pinned !== undefined ? { is_pinned: input.is_pinned } : {}),
                    ...(input.is_default !== undefined ? { is_default: input.is_default } : {}),
                    ...(input.visible_to_roles !== undefined
                        ? { visible_to_roles: input.visible_to_roles }
                        : {}),
                    ...(input.shared_with_users !== undefined
                        ? { shared_with_users: input.shared_with_users }
                        : {}),
                    ...(input.shared_with_teams !== undefined
                        ? { shared_with_teams: input.shared_with_teams }
                        : {}),
                    state: viewState,
                },
                { idempotencyKey: generateIdempotencyKey() },
            )

            if (response?.view) {
                const currentList = localServerViews.value ?? dynamic.value.views
                localServerViews.value = [...currentList, response.view]
                activeViewId.value = response.view.id
                return response.view
            }
            return null
        } catch (err) {
            lastViewMutationError = err
            const resolvedMessage = resolveHttpErrorMessage(
                err,
                liveSchema.value,
                pluginContext.t,
                'errors.generic',
            )
            viewError.value = resolvedMessage
            options.onError?.(err instanceof Error ? err : new Error(resolvedMessage))
            return null
        } finally {
            isSavingView.value = false
        }
    }

    async function updateView(
        viewId: string,
        input: UpdateViewInput,
    ): Promise<SavedViewSchema | null> {
        if (isFrozenArchiveMode.value) {
            return null
        }
        const existing = views.value.find((v) => v.id === viewId)
        if (!existing || existing.is_preset || !existing.can_edit) {
            return null
        }

        viewError.value = null
        lastViewMutationError = null
        const driver = liveSchema.value.preference_driver

        if (driver === 'client') {
            const updated: SavedViewSchema = {
                ...existing,
                ...(input.name !== undefined ? { name: input.name.trim() } : {}),
                ...(input.group !== undefined ? { group: input.group } : {}),
                ...(input.is_pinned !== undefined ? { is_pinned: input.is_pinned } : {}),
                ...(input.is_default !== undefined ? { is_default: input.is_default } : {}),
                ...(input.state !== undefined ? { state: input.state } : {}),
            }
            const nextList = clientPrefs.clientViews.value.map((v) => {
                if (v.id === viewId) {
                    return updated
                }
                return input.is_default ? { ...v, is_default: false } : v
            })
            clientPrefs.saveClientViews(nextList)
            return updated
        }

        const setEndpoint = liveEndpoints.value.set
        if (!setEndpoint) {
            return null
        }

        isSavingView.value = true
        try {
            const response = await resolvedTransport.mutateSet<SaveViewResponse>(
                setEndpoint,
                {
                    operation: 'update_view',
                    view_id: viewId,
                    ...(input.name !== undefined ? { name: input.name.trim() } : {}),
                    ...(input.group !== undefined ? { group: input.group } : {}),
                    ...(input.is_shared !== undefined ? { is_shared: input.is_shared } : {}),
                    ...(input.is_locked !== undefined ? { is_locked: input.is_locked } : {}),
                    ...(input.is_pinned !== undefined ? { is_pinned: input.is_pinned } : {}),
                    ...(input.is_default !== undefined ? { is_default: input.is_default } : {}),
                    ...(input.visible_to_roles !== undefined
                        ? { visible_to_roles: input.visible_to_roles }
                        : {}),
                    ...(input.shared_with_users !== undefined
                        ? { shared_with_users: input.shared_with_users }
                        : {}),
                    ...(input.shared_with_teams !== undefined
                        ? { shared_with_teams: input.shared_with_teams }
                        : {}),
                    ...(input.state !== undefined ? { state: input.state } : {}),
                },
                { idempotencyKey: generateIdempotencyKey() },
            )

            if (response?.view) {
                const currentList = localServerViews.value ?? dynamic.value.views
                localServerViews.value = currentList.map((v) =>
                    v.id === viewId ? response.view : v,
                )
                return response.view
            }
            return null
        } catch (err) {
            lastViewMutationError = err
            const resolvedMessage = resolveHttpErrorMessage(
                err,
                liveSchema.value,
                pluginContext.t,
                'errors.generic',
            )
            viewError.value = resolvedMessage
            options.onError?.(err instanceof Error ? err : new Error(resolvedMessage))
            return null
        } finally {
            isSavingView.value = false
        }
    }

    async function deleteView(viewId: string): Promise<boolean> {
        if (isFrozenArchiveMode.value) {
            return false
        }
        const existing = views.value.find((v) => v.id === viewId)
        if (!existing || existing.is_preset || !existing.can_edit) {
            return false
        }

        viewError.value = null
        lastViewMutationError = null
        const driver = liveSchema.value.preference_driver

        if (driver === 'client') {
            clientPrefs.saveClientViews(
                clientPrefs.clientViews.value.filter((v) => v.id !== viewId),
            )
            if (activeViewId.value === viewId) {
                activeViewId.value = null
            }
            return true
        }

        const setEndpoint = liveEndpoints.value.set
        if (!setEndpoint) {
            return false
        }

        isSavingView.value = true
        try {
            await resolvedTransport.mutateSet<DeleteViewResponse>(
                setEndpoint,
                {
                    operation: 'delete_view',
                    view_id: viewId,
                },
                { idempotencyKey: generateIdempotencyKey() },
            )

            const currentList = localServerViews.value ?? dynamic.value.views
            localServerViews.value = currentList.filter((v) => v.id !== viewId)
            if (activeViewId.value === viewId) {
                activeViewId.value = null
            }
            return true
        } catch (err) {
            lastViewMutationError = err
            const resolvedMessage = resolveHttpErrorMessage(
                err,
                liveSchema.value,
                pluginContext.t,
                'errors.generic',
            )
            viewError.value = resolvedMessage
            options.onError?.(err instanceof Error ? err : new Error(resolvedMessage))
            return false
        } finally {
            isSavingView.value = false
        }
    }

    async function duplicateView(viewId: string, name?: string): Promise<SavedViewSchema | null> {
        if (isFrozenArchiveMode.value) {
            return null
        }
        const source = views.value.find((v) => v.id === viewId)
        if (!source || !liveSchema.value.capabilities.saved_views) {
            return null
        }

        viewError.value = null
        lastViewMutationError = null
        const driver = liveSchema.value.preference_driver

        if (driver === 'client') {
            const copyName = name?.trim() || `${source.name} (Copy)`
            const canCopyFormatting =
                liveSchema.value.capabilities.conditional_formatting === true &&
                liveSchema.value.conditional_formatting?.can_manage === true
            const { formatting_rules: sourceFormattingRules, ...restSourceState } = source.state
            const cloned: SavedViewSchema = {
                id: `client_${generateIdempotencyKey()}`,
                name: copyName,
                group: source.group,
                is_preset: false,
                is_shared: false,
                is_locked: false,
                is_pinned: false,
                is_default: false,
                can_edit: true,
                state: {
                    ...restSourceState,
                    ...(canCopyFormatting && Array.isArray(sourceFormattingRules)
                        ? { formatting_rules: sourceFormattingRules.map(cloneFormattingRule) }
                        : {}),
                },
            }
            clientPrefs.saveClientViews([...clientPrefs.clientViews.value, cloned])
            activeViewId.value = cloned.id
            return cloned
        }

        const setEndpoint = liveEndpoints.value.set
        if (!setEndpoint) {
            return null
        }

        isSavingView.value = true
        try {
            const response = await resolvedTransport.mutateSet<SaveViewResponse>(
                setEndpoint,
                {
                    operation: 'duplicate_view',
                    view_id: viewId,
                    ...(name !== undefined && name.trim() !== '' ? { name: name.trim() } : {}),
                },
                { idempotencyKey: generateIdempotencyKey() },
            )

            if (response?.view) {
                const currentList = localServerViews.value ?? dynamic.value.views
                localServerViews.value = [...currentList, response.view]
                activeViewId.value = response.view.id
                return response.view
            }
            return null
        } catch (err) {
            lastViewMutationError = err
            const resolvedMessage = resolveHttpErrorMessage(
                err,
                liveSchema.value,
                pluginContext.t,
                'errors.generic',
            )
            viewError.value = resolvedMessage
            options.onError?.(err instanceof Error ? err : new Error(resolvedMessage))
            return null
        } finally {
            isSavingView.value = false
        }
    }

    function clonePartialQueryState(state: Partial<TableQueryState>): Partial<TableQueryState> {
        return {
            ...(state.page !== undefined ? { page: state.page } : {}),
            ...(state.cursor !== undefined ? { cursor: state.cursor } : {}),
            ...(state.per_page !== undefined ? { per_page: state.per_page } : {}),
            ...(state.sort !== undefined
                ? { sort: state.sort.map((clause) => ({ ...clause })) }
                : {}),
            ...(state.search !== undefined ? { search: state.search } : {}),
            ...(state.filters !== undefined ? { filters: { ...state.filters } } : {}),
            ...(state.tab !== undefined ? { tab: state.tab } : {}),
            ...(state.filter_presets !== undefined
                ? { filter_presets: [...state.filter_presets] }
                : {}),
            ...(state.group_by !== undefined ? { group_by: state.group_by } : {}),
            ...(state.group_by_levels !== undefined
                ? { group_by_levels: [...state.group_by_levels] }
                : {}),
            ...(state.view !== undefined ? { view: state.view } : {}),
            ...(state.mode !== undefined ? { mode: state.mode } : {}),
            ...(state.now !== undefined ? { now: state.now } : {}),
            ...(state.timezone !== undefined ? { timezone: state.timezone } : {}),
            ...(state.date_start !== undefined ? { date_start: state.date_start } : {}),
            ...(state.date_end !== undefined ? { date_end: state.date_end } : {}),
            ...(state.date_period !== undefined ? { date_period: state.date_period } : {}),
            ...(state.compare !== undefined ? { compare: state.compare } : {}),
            ...(state.compare_start !== undefined ? { compare_start: state.compare_start } : {}),
            ...(state.compare_end !== undefined ? { compare_end: state.compare_end } : {}),
            ...(state.currency !== undefined ? { currency: state.currency } : {}),
            ...(state.view_options !== undefined
                ? { view_options: sanitizeViewOptions(state.view_options) }
                : {}),
        }
    }

    async function createShareableSnapshot(
        snapshotOptions?: CreateShareableSnapshotOptions,
    ): Promise<CreateSnapshotResponse | null> {
        if (isFrozenArchiveMode.value) {
            return null
        }
        const setEndpoint = liveEndpoints.value.set
        if (!liveSchema.value.capabilities.shareable_snapshots || !setEndpoint) {
            return null
        }

        const shouldCopy = snapshotOptions?.copy ?? true
        const targetState = snapshotOptions?.state
            ? clonePartialQueryState(snapshotOptions.state)
            : cloneQueryState(queryState.value)
        const isAiBriefSource = snapshotOptions?.source === 'ai_brief'

        if (!isAiBriefSource) {
            viewError.value = null
        }
        try {
            const activeFormattingRules = draftFormattingRules.value ?? formattingRules.value
            const snapshotState = {
                ...targetState,
                ...(liveSchema.value.capabilities.conditional_formatting === true &&
                activeFormattingRules.length > 0
                    ? { formatting_rules: activeFormattingRules.map(stripTransientFormattingRule) }
                    : {}),
            }
            const response = await resolvedTransport.mutateSet<CreateSnapshotResponse>(
                setEndpoint,
                {
                    operation: 'create_snapshot',
                    state: snapshotState,
                    ...(snapshotOptions?.source ? { source: snapshotOptions.source } : {}),
                },
                { idempotencyKey: generateIdempotencyKey() },
            )
            if (shouldCopy) {
                const safeUrl = sanitizeSafeUrl(response.url)
                if (safeUrl) {
                    await copyTextToClipboard(safeUrl)
                }
            }
            return response
        } catch (err) {
            const errorObj = err instanceof Error ? err : new Error(String(err))
            lastViewMutationError = err
            if (!isAiBriefSource) {
                viewError.value = resolveHttpErrorMessage(
                    err,
                    liveSchema.value,
                    pluginContext.t,
                    'errors.generic',
                )
            }
            options.onError?.(errorObj)
            return null
        }
    }

    const isLinkedCycle = shallowRef(false)

    watch(
        () => [liveSchema.value.name, liveSchema.value.linked_from?.source_table ?? null] as const,
        ([tableName, sourceTable], _prev, onCleanup) => {
            if (!sourceTable) {
                isLinkedCycle.value = false
                return
            }
            const registration = tableLinkBus.registerLink(tableName, sourceTable)
            isLinkedCycle.value = !registration.accepted
            onCleanup(() => {
                registration.unregister()
            })
        },
        { immediate: true, flush: 'sync' },
    )

    const linkedSourceState = computed(() => {
        const linkedFrom = liveSchema.value.linked_from
        if (!linkedFrom || isLinkedCycle.value) {
            return null
        }
        return tableLinkBus.getSelection(linkedFrom.source_table).value
    })

    watch(
        () => [liveSchema.value.linked_from, linkedSourceState.value, isLinkedCycle.value] as const,
        ([linkedFrom, sourceSelection, hasCycle]) => {
            if (!linkedFrom || hasCycle) {
                isLinkedEmpty.value = false
                return
            }

            if (sourceSelection !== null) {
                isLinkedEmpty.value = false
                const sourceKey = linkedFrom.source_key
                const rawValue =
                    sourceKey && sourceKey !== '_key' && sourceKey in sourceSelection.row.cells
                        ? sourceSelection.row.cells[sourceKey]
                        : sourceSelection.rowKey
                if (rawValue !== undefined && rawValue !== null && rawValue !== '') {
                    const currentFilter = queryState.value.filters[linkedFrom.target_filter]
                    if (currentFilter !== rawValue) {
                        setFilter(linkedFrom.target_filter, rawValue as FilterValue)
                    }
                }
                return
            }

            const emptyBehavior = linkedFrom.empty_behavior ?? 'show_empty'
            isLinkedEmpty.value = emptyBehavior === 'show_empty'
            if (linkedFrom.target_filter in queryState.value.filters) {
                clearFilter(linkedFrom.target_filter)
            }
        },
        { immediate: true, flush: 'sync' },
    )

    watch(
        () => [tableActions.selectedRowsOnPage.value, focusedRowKey.value] as const,
        ([selectedRows, focusedKey], [prevSelectedRows]) => {
            const tableName = liveSchema.value.name
            const currentSelectedKey = selectedRows[0]?._key ?? null
            if (
                skipLinkWatchSnapshot !== null &&
                skipLinkWatchSnapshot.selectedKey === currentSelectedKey &&
                skipLinkWatchSnapshot.focusedKey === focusedKey
            ) {
                skipLinkWatchSnapshot = null
                return
            }
            skipLinkWatchSnapshot = null

            const prevSelectedKey = prevSelectedRows?.[0]?._key ?? null
            const selectionChanged = currentSelectedKey !== prevSelectedKey

            if (selectedRows.length > 0 && selectedRows[0]) {
                if (explicitLinkBusRow.value !== null) {
                    if (selectedRows[0]._key !== explicitLinkBusRow.value._key) {
                        explicitLinkBusRow.value = null
                    } else if (!selectionChanged) {
                        return
                    }
                }
                tableLinkBus.publish(tableName, selectedRows[0])
                hasPublishedLinkSelection = true
                return
            }
            if (focusedKey !== null) {
                const focused = findRowAcrossSources(focusedKey) ?? null
                if (focused) {
                    if (
                        explicitLinkBusRow.value !== null &&
                        focused._key !== explicitLinkBusRow.value._key
                    ) {
                        explicitLinkBusRow.value = null
                    }
                    tableLinkBus.publish(tableName, focused)
                    hasPublishedLinkSelection = true
                    return
                }
            }
            if (explicitLinkBusRow.value !== null) {
                return
            }
            if (hasPublishedLinkSelection) {
                tableLinkBus.clear(tableName)
                hasPublishedLinkSelection = false
            }
        },
    )

    const expandedRowKeys = computed<readonly string[]>(() => {
        if (expanded.value === true) {
            return rows.value.map((row) => row._key)
        }
        return Object.entries(expanded.value)
            .filter(([, val]) => val === true)
            .map(([key]) => key)
    })

    function expandRowOnly(rowKey: string): void {
        const currentExpanded = expanded.value === true ? {} : { ...expanded.value }
        if (expanded.value === true || currentExpanded[rowKey] === true) {
            return
        }

        const allowMultiple = liveSchema.value.row_component?.allow_multiple !== false
        if (!allowMultiple && liveSchema.value.lock_config) {
            for (const existingKey of Object.keys(currentExpanded)) {
                if (existingKey !== rowKey && currentExpanded[existingKey] === true) {
                    void rowLocking.releaseRowLock(existingKey)
                }
            }
        }

        expanded.value = allowMultiple
            ? { ...currentExpanded, [rowKey]: true }
            : { [rowKey]: true }

        if (liveSchema.value.lock_config) {
            void rowLocking.acquireRowLock(rowKey)
        }
    }

    async function toggleRowExpanded(rowKey: string): Promise<void> {
        if (isFrozenArchiveMode.value) {
            return
        }
        const currentExpanded = expanded.value === true ? {} : { ...expanded.value }
        const willExpand = currentExpanded[rowKey] !== true

        if (!willExpand) {
            delete currentExpanded[rowKey]
            expanded.value = currentExpanded
            if (detailFocusTarget.value?.rowKey === rowKey) {
                detailFocusTarget.value = null
            }
            if (liveSchema.value.lock_config) {
                void rowLocking.releaseRowLock(rowKey)
            }
            return
        }

        expandRowOnly(rowKey)

        if (liveEndpoints.value.row_details) {
            await fetchRowDetailsInternal(rowKey, false, false)
        }
    }

    function collapseAll(): void {
        if (liveSchema.value.lock_config) {
            for (const key of expandedRowKeys.value) {
                void rowLocking.releaseRowLock(key)
            }
        }
        expanded.value = {}
        if (activeDrawerRowKey.value === null) {
            detailFocusTarget.value = null
        }
    }

    async function openRowDrawer(rowKey: string): Promise<void> {
        if (isFrozenArchiveMode.value) {
            return
        }
        const prevKey = activeDrawerRowKey.value
        if (prevKey !== null && prevKey !== rowKey && liveSchema.value.lock_config) {
            void rowLocking.releaseRowLock(prevKey)
        }
        activeDrawerRowKey.value = rowKey
        if (liveSchema.value.lock_config) {
            void rowLocking.acquireRowLock(rowKey)
        }
        if (liveEndpoints.value.row_details) {
            await fetchRowDetailsInternal(rowKey, false, false)
        }
    }

    function closeRowDrawer(): void {
        const prevKey = activeDrawerRowKey.value
        activeDrawerRowKey.value = null
        if (prevKey !== null && detailFocusTarget.value?.rowKey === prevKey) {
            detailFocusTarget.value = null
        }
        if (prevKey !== null && liveSchema.value.lock_config) {
            void rowLocking.releaseRowLock(prevKey)
        }
    }

    function captureRowDrillDownSnapshot(): RowDrillDownUndoSnapshot<TCells> {
        return {
            expanded:
                typeof expanded.value === 'boolean' ? expanded.value : { ...expanded.value },
            activeDrawerRowKey: activeDrawerRowKey.value,
            focusedRowKey: focusedRowKey.value,
            detailFocusTarget: detailFocusTarget.value
                ? { ...detailFocusTarget.value }
                : null,
            linkBusSelection: tableLinkBus.getCurrentSelection(liveSchema.value.name),
            explicitLinkBusRow: explicitLinkBusRow.value,
            openedViaFallbackDrawer: lastDrillDownViaFallbackDrawer,
        }
    }

    async function executeRowDrillDown(
        input: RowDrillDownExecution<TCells>,
    ): Promise<RowDrillDownExecutionResult> {
        drillDownRowCache.value = {
            ...drillDownRowCache.value,
            [input.rowKey]: input.row,
        }

        const isOnPage = rows.value.some((r) => r._key === input.rowKey)
        let openedDetail = false
        let openedMode: 'inline' | 'slide_over' | null = null
        let openedViaFallbackDrawer = false
        let publishedLinkBus = false
        let linkedTargets: readonly string[] = []
        let detailPromise: Promise<void> | null = null

        if (input.action === 'open_detail' || input.action === 'both') {
            detailFocusTarget.value = {
                rowKey: input.rowKey,
                detailTab: input.detailTab ?? null,
                subTableKey: input.subTableKey ?? null,
            }

            const configuredPresentation =
                input.presentation ??
                liveSchema.value.row_component?.presentation ??
                (liveSchema.value.row_component?.props?.['presentation'] as
                    | 'inline'
                    | 'slide_over'
                    | undefined) ??
                'inline'

            if (configuredPresentation === 'slide_over' || !isOnPage) {
                openedDetail = true
                openedMode = 'slide_over'
                openedViaFallbackDrawer = configuredPresentation === 'inline' && !isOnPage
                detailPromise = openRowDrawer(input.rowKey)
            } else {
                openedDetail = true
                openedMode = 'inline'
                openedViaFallbackDrawer = false
                expandRowOnly(input.rowKey)
                highlightedRowKey.value = input.rowKey
                if (liveEndpoints.value.row_details) {
                    detailPromise = fetchRowDetailsInternal(input.rowKey, false, false)
                }
            }
        }

        if (input.action === 'focus_link_bus' || input.action === 'both') {
            explicitLinkBusRow.value = input.row
            if (isOnPage) {
                focusedRowKey.value = input.rowKey
                highlightedRowKey.value = input.rowKey
            } else {
                focusedRowKey.value = null
            }
            tableLinkBus.publish(liveSchema.value.name, input.row)
            hasPublishedLinkSelection = true
            skipLinkWatchSnapshot = {
                selectedKey: tableActions.selectedRowsOnPage.value[0]?._key ?? null,
                focusedKey: focusedRowKey.value,
            }
            publishedLinkBus = true
            linkedTargets = getLinkedTargetTables()
        }

        lastDrillDownViaFallbackDrawer = openedViaFallbackDrawer

        if (detailPromise !== null) {
            await detailPromise
        }

        return {
            openedDetail,
            openedMode,
            openedViaFallbackDrawer,
            publishedLinkBus,
            linkedTargets,
        }
    }

    function restoreRowDrillDownSnapshot(snapshot: RowDrillDownUndoSnapshot<TCells>): void {
        if (liveSchema.value.lock_config) {
            const snapshotExpandedSet =
                snapshot.expanded === true
                    ? null
                    : new Set(
                          Object.entries(snapshot.expanded)
                              .filter(([, isOpen]) => isOpen === true)
                              .map(([key]) => key),
                      )
            const currentDrawer = activeDrawerRowKey.value
            if (
                currentDrawer !== null &&
                currentDrawer !== snapshot.activeDrawerRowKey &&
                !(snapshotExpandedSet?.has(currentDrawer) ?? false)
            ) {
                void rowLocking.releaseRowLock(currentDrawer)
            }
            for (const key of expandedRowKeys.value) {
                const staysExpanded =
                    snapshot.expanded === true || (snapshotExpandedSet?.has(key) ?? false)
                if (!staysExpanded && key !== snapshot.activeDrawerRowKey) {
                    void rowLocking.releaseRowLock(key)
                }
            }
        }

        activeDrawerRowKey.value = snapshot.activeDrawerRowKey
        expanded.value =
            typeof snapshot.expanded === 'boolean' ? snapshot.expanded : { ...snapshot.expanded }
        focusedRowKey.value = snapshot.focusedRowKey
        detailFocusTarget.value = snapshot.detailFocusTarget
            ? { ...snapshot.detailFocusTarget }
            : null
        explicitLinkBusRow.value = snapshot.explicitLinkBusRow
        lastDrillDownViaFallbackDrawer = snapshot.openedViaFallbackDrawer
        highlightedRowKey.value = null
        clearHighlightTimer()

        tableLinkBus.restoreSelection(liveSchema.value.name, snapshot.linkBusSelection)
        hasPublishedLinkSelection =
            snapshot.linkBusSelection !== null &&
            (snapshot.focusedRowKey !== null ||
                snapshot.explicitLinkBusRow !== null ||
                tableActions.selectedRowsOnPage.value.length > 0)
        skipLinkWatchSnapshot = {
            selectedKey: tableActions.selectedRowsOnPage.value[0]?._key ?? null,
            focusedKey: focusedRowKey.value,
        }
    }

    async function navigateDrawer(direction: 'prev' | 'next'): Promise<void> {
        const currentKey = activeDrawerRowKey.value
        if (currentKey === null || rows.value.length === 0) {
            return
        }
        const currentIndex = rows.value.findIndex((row) => row._key === currentKey)
        if (currentIndex === -1) {
            return
        }
        const targetIndex = direction === 'prev' ? currentIndex - 1 : currentIndex + 1
        const targetRow = rows.value[targetIndex]
        if (!targetRow) {
            return
        }
        await openRowDrawer(targetRow._key)
    }

    function prefetchRowDetails(rowKey: string): void {
        if (isFrozenArchiveMode.value) {
            return
        }
        const template = liveEndpoints.value.row_details
        if (!template || rowDetailsCache.value[rowKey] !== undefined) {
            return
        }
        const url = buildRowDetailsUrl(template, rowKey)
        if (connection.prefetchRowDetails) {
            connection.prefetchRowDetails(url)
            return
        }
        if (resolvedTransport.prefetchRowDetails) {
            resolvedTransport.prefetchRowDetails(url)
            return
        }
        void fetchRowDetailsInternal(rowKey, false, true)
    }

    async function retryRowDetails(rowKey: string): Promise<void> {
        if (isFrozenArchiveMode.value) {
            return
        }
        await fetchRowDetailsInternal(rowKey, true, false)
    }

    async function fetchFilterOptions(
        filterKey: string,
        params: { q?: string | undefined; page?: number | undefined } = {},
    ): Promise<FilterOptionsResponse> {
        if (isFrozenArchiveMode.value) {
            return { options: [], has_more: false }
        }
        const template = liveEndpoints.value.filter_options
        if (!template) {
            return { options: [], has_more: false }
        }

        const filterSchema = liveSchema.value.filters.find((f) => f.key === filterKey)
        let depends: Record<string, unknown> | undefined
        if (filterSchema?.depends_on) {
            const parentVal = queryState.value.filters[filterSchema.depends_on]
            if (!isEmptyFilterValue(parentVal)) {
                depends = { [filterSchema.depends_on]: parentVal }
            }
        }

        const existingCtrl = filterOptionControllers.get(filterKey)
        if (existingCtrl) {
            existingCtrl.abort()
        }
        const controller = new AbortController()
        filterOptionControllers.set(filterKey, controller)

        const nextLoading = new Set(loadingFilterOptions.value)
        nextLoading.add(filterKey)
        loadingFilterOptions.value = nextLoading

        if (filterKey in filterOptionsError.value) {
            const nextErr = { ...filterOptionsError.value }
            delete nextErr[filterKey]
            filterOptionsError.value = nextErr
        }

        try {
            const url = buildFilterOptionsUrl(template, filterKey)
            const response = await resolvedTransport.fetchFilterOptions(
                url,
                {
                    ...(params.q !== undefined ? { q: params.q } : {}),
                    ...(params.page !== undefined ? { page: params.page } : {}),
                    ...(depends !== undefined ? { depends } : {}),
                },
                controller.signal,
            )

            if (filterOptionControllers.get(filterKey) !== controller) {
                return response
            }

            const existingOpts =
                params.page !== undefined && params.page > 1
                    ? (filterOptionsCache.value[filterKey] ?? [])
                    : []
            const seenValues = new Set(existingOpts.map((opt) => opt.value))
            const merged = [...existingOpts]
            for (const opt of response.options) {
                if (!seenValues.has(opt.value)) {
                    seenValues.add(opt.value)
                    merged.push(opt)
                }
            }

            filterOptionsCache.value = {
                ...filterOptionsCache.value,
                [filterKey]: merged,
            }
            filterOptionsHasMore.value = {
                ...filterOptionsHasMore.value,
                [filterKey]: response.has_more,
            }
            return response
        } catch (err) {
            if (!isAbortError(err) && filterOptionControllers.get(filterKey) === controller) {
                filterOptionsError.value = {
                    ...filterOptionsError.value,
                    [filterKey]: resolveHttpErrorMessage(
                        err,
                        liveSchema.value,
                        pluginContext.t,
                        'errors.generic',
                    ),
                }
            }
            return { options: filterOptionsCache.value[filterKey] ? [...filterOptionsCache.value[filterKey]] : [], has_more: false }
        } finally {
            if (filterOptionControllers.get(filterKey) === controller) {
                filterOptionControllers.delete(filterKey)
                const nextLoad = new Set(loadingFilterOptions.value)
                nextLoad.delete(filterKey)
                loadingFilterOptions.value = nextLoad
            }
        }
    }

    function registerActiveOverlay(id: string, isOpen: boolean): void {
        const next = new Set(activeOverlays.value)
        if (isOpen) {
            next.add(id)
        } else {
            next.delete(id)
        }
        activeOverlays.value = next
    }

    const isPollingPaused = computed<boolean>(
        () =>
            isFrozenArchiveMode.value ||
            manualPollingPaused.value ||
            isDocumentHidden.value ||
            batchEditing.hasUnsavedChanges.value ||
            isCommandPaletteOpen.value ||
            interactions.busyCells.value.size > 0 ||
            interactions.pendingInteractionConfirm.value !== null ||
            breakGlass.pendingRequest.value !== null ||
            tableActions.pendingActionDialog.value !== null ||
            ai.actionProposal.value !== null ||
            tableActions.managedModal.value !== null ||
            tableActions.merge?.isOpen.value === true ||
            activeDrawerRowKey.value !== null ||
            changeHistory.activeRowKey.value !== null ||
            attachments.attachmentDrawer.value !== null ||
            isHygieneDrawerOpenRef?.value === true ||
            activeOverlays.value.size > 0,
    )

    const echoBroadcast = useEchoBroadcast<TCells>({
        schema,
        rows,
        isPollingPaused,
        hasUnsavedChanges: batchEditing.hasUnsavedChanges,
        connection,
        optionEcho: options.echo,
        pluginEcho: pluginContext.echo,
        onFlashRows: (updated, added) => {
            if (options.flashUpdatedRows !== false) {
                flashRowKeys(updated, added)
            }
        },
    })

    let lockedDialogRowKey: string | null = null
    watch(
        () => tableActions.pendingActionDialog.value,
        (nextDialog) => {
            if (!liveSchema.value.lock_config) {
                return
            }
            const nextKey =
                nextDialog && (nextDialog.scope === 'row' || nextDialog.scope === 'detail')
                    ? (nextDialog.row?._key ?? null)
                    : null
            if (lockedDialogRowKey !== null && lockedDialogRowKey !== nextKey) {
                void rowLocking.releaseRowLock(lockedDialogRowKey)
                lockedDialogRowKey = null
            }
            if (nextKey !== null && lockedDialogRowKey !== nextKey) {
                lockedDialogRowKey = nextKey
                void rowLocking.acquireRowLock(nextKey)
            }
        },
    )

    function pausePolling(): void {
        manualPollingPaused.value = true
    }

    function resumePolling(): void {
        manualPollingPaused.value = false
    }

    watch(
        () => [liveSchema.value.poll_interval_ms, isPollingPaused.value] as const,
        ([intervalMs, paused]) => {
            clearPollTimer()
            if (intervalMs === null || intervalMs <= 0 || paused) {
                return
            }
            pollTimer = setInterval(() => {
                if (isPollingPaused.value || isFetching.value) {
                    return
                }
                void connection.refresh({
                    include: liveSchema.value.poll_include ?? [],
                })
            }, intervalMs)
        },
        { immediate: true, flush: 'sync' },
    )

    let pausedByVisibilityWhilePolling = false

    function handleVisibilityChange(): void {
        const nextHidden = readDocumentHidden()
        const wasHidden = isDocumentHidden.value
        isDocumentHidden.value = nextHidden

        if (!wasHidden && nextHidden) {
            if ((liveSchema.value.poll_interval_ms ?? 0) > 0) {
                pausedByVisibilityWhilePolling = true
            }
            return
        }

        if (wasHidden && !nextHidden) {
            const shouldCatchUp = pausedByVisibilityWhilePolling
            pausedByVisibilityWhilePolling = false
            if (
                shouldCatchUp &&
                (liveSchema.value.poll_interval_ms ?? 0) > 0 &&
                !isPollingPaused.value &&
                !isFetching.value
            ) {
                void connection.refresh({
                    include: liveSchema.value.poll_include ?? [],
                })
            }
        }
    }

    if (typeof document !== 'undefined') {
        document.addEventListener('visibilitychange', handleVisibilityChange)
        onScopeDispose(() => {
            document.removeEventListener('visibilitychange', handleVisibilityChange)
        })
    }

    function setFocusedRow(rowKey: string | null): void {
        if (
            explicitLinkBusRow.value !== null &&
            rowKey !== explicitLinkBusRow.value._key
        ) {
            explicitLinkBusRow.value = null
        }
        focusedRowKey.value = rowKey
    }

    function handleTableKeydown(
        event: KeyboardEvent,
        navOptions?: { focusSearch?: () => void },
    ): void {
        if (event.defaultPrevented) {
            return
        }

        if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k') {
            if (
                !isFrozenArchiveMode.value &&
                (schema.value.command_palette === true ||
                    schema.value.capabilities.keyboard_navigation)
            ) {
                event.preventDefault()
                isCommandPaletteOpen.value = !isCommandPaletteOpen.value
            }
            return
        }

        const hasOpenModalOrOverlay =
            tableActions.pendingActionDialog.value !== null ||
            ai.actionProposal.value !== null ||
            tableActions.managedModal.value !== null ||
            tableActions.merge?.isOpen.value === true ||
            interactions.pendingInteractionConfirm.value !== null ||
            breakGlass.pendingRequest.value !== null ||
            activeDrawerRowKey.value !== null ||
            changeHistory.activeRowKey.value !== null ||
            attachments.attachmentDrawer.value !== null ||
            isHygieneDrawerOpenRef?.value === true ||
            activeOverlays.value.size > 0

        const isFindShortcut =
            (event.metaKey || event.ctrlKey) &&
            !event.altKey &&
            !event.shiftKey &&
            (event.key.toLowerCase() === 'f' || event.key.toLowerCase() === 'h')
        if (!hasOpenModalOrOverlay && (isFindShortcut || !isTypingTarget(event.target))) {
            if (dispatchKeydownDelegates(event, true)) {
                return
            }
        }

        if (!liveSchema.value.capabilities.keyboard_navigation) {
            return
        }

        const target = event.target
        if (isTypingTarget(target)) {
            return
        }
        if (
            target instanceof Element &&
            target.closest(
                'button, a, summary, [role="button"], [role="tab"], [role="menuitem"], [role="option"], [role="switch"], [role="checkbox"], [role="combobox"], [role="listbox"], [role="menu"]',
            ) !== null
        ) {
            return
        }

        if (hasOpenModalOrOverlay) {
            return
        }

        if (event.key === '/') {
            event.preventDefault()
            if (navOptions?.focusSearch) {
                navOptions.focusSearch()
            } else if (typeof document !== 'undefined') {
                const input = document.querySelector<HTMLInputElement>(
                    `[data-tabula-table="${liveSchema.value.name}"] input[type="search"]`,
                )
                input?.focus()
            }
            return
        }

        if (dispatchKeydownDelegates(event, false)) {
            return
        }

        if (event.key === 'Escape') {
            focusedRowKey.value = null
            pendingFocusIndex = null
            return
        }

        if (isVirtualized.value) {
            const total = virtualTotal.value
            if (total === 0) {
                return
            }

            const findAbsIndex = (rowKey: string): number => {
                const cSize = virtualChunkSize.value
                const firstChunk = Math.floor(Math.max(0, renderRange.value.renderStart) / cSize)
                const lastChunk = Math.floor(
                    Math.max(
                        0,
                        Math.min(
                            total - 1,
                            Math.max(renderRange.value.renderStart, renderRange.value.renderEnd - 1),
                        ),
                    ) / cSize,
                )
                for (let c = firstChunk; c <= lastChunk; c++) {
                    const chunk = chunkCache.get(c)
                    if (!chunk) {
                        continue
                    }
                    const idx = chunk.findIndex((r) => r._key === rowKey)
                    if (idx >= 0) {
                        return c * cSize + idx
                    }
                }
                for (const [c, chunk] of chunkCache.entries()) {
                    const idx = chunk.findIndex((r) => r._key === rowKey)
                    if (idx >= 0) {
                        return c * cSize + idx
                    }
                }
                return -1
            }

            if (event.key === 'ArrowDown' || event.key === 'j') {
                event.preventDefault()
                const currentIndex =
                    pendingFocusIndex ??
                    (focusedRowKey.value !== null ? findAbsIndex(focusedRowKey.value) : -1)
                const nextIndex =
                    currentIndex >= 0
                        ? currentIndex < total - 1
                            ? currentIndex + 1
                            : 0
                        : Math.min(total - 1, Math.max(0, virtualWindow.value.start))
                const nextRow = getLoadedVirtualRow(nextIndex)
                if (nextRow) {
                    focusedRowKey.value = nextRow._key
                    pendingFocusIndex = null
                } else {
                    pendingFocusIndex = nextIndex
                }
                const needsReveal =
                    registeredScroller?.isRowFullyVisible !== undefined
                        ? !registeredScroller.isRowFullyVisible(nextIndex)
                        : nextIndex < virtualWindow.value.start ||
                          nextIndex >= virtualWindow.value.end
                if (needsReveal) {
                    if (registeredScroller?.revealRow) {
                        registeredScroller.revealRow(nextIndex)
                    } else {
                        scrollToRow(nextIndex)
                    }
                }
                return
            }

            if (event.key === 'ArrowUp' || event.key === 'k') {
                event.preventDefault()
                const currentIndex =
                    pendingFocusIndex ??
                    (focusedRowKey.value !== null ? findAbsIndex(focusedRowKey.value) : -1)
                const prevIndex =
                    currentIndex >= 0
                        ? currentIndex > 0
                            ? currentIndex - 1
                            : total - 1
                        : Math.max(0, Math.min(total - 1, virtualWindow.value.end - 1))
                const prevRow = getLoadedVirtualRow(prevIndex)
                if (prevRow) {
                    focusedRowKey.value = prevRow._key
                    pendingFocusIndex = null
                } else {
                    pendingFocusIndex = prevIndex
                }
                const needsReveal =
                    registeredScroller?.isRowFullyVisible !== undefined
                        ? !registeredScroller.isRowFullyVisible(prevIndex)
                        : prevIndex < virtualWindow.value.start ||
                          prevIndex >= virtualWindow.value.end
                if (needsReveal) {
                    if (registeredScroller?.revealRow) {
                        registeredScroller.revealRow(prevIndex)
                    } else {
                        scrollToRow(prevIndex)
                    }
                }
                return
            }
        }

        const currentRows = rows.value
        if (currentRows.length === 0) {
            return
        }

        if (event.key === 'ArrowDown' || event.key === 'j') {
            event.preventDefault()
            const currentIndex =
                focusedRowKey.value !== null
                    ? currentRows.findIndex((row) => row._key === focusedRowKey.value)
                    : -1
            const nextIndex =
                currentIndex < currentRows.length - 1 ? currentIndex + 1 : 0
            const nextRow = currentRows[nextIndex]
            if (nextRow) {
                focusedRowKey.value = nextRow._key
            }
            return
        }

        if (event.key === 'ArrowUp' || event.key === 'k') {
            event.preventDefault()
            const currentIndex =
                focusedRowKey.value !== null
                    ? currentRows.findIndex((row) => row._key === focusedRowKey.value)
                    : currentRows.length
            const prevIndex =
                currentIndex > 0 ? currentIndex - 1 : currentRows.length - 1
            const prevRow = currentRows[prevIndex]
            if (prevRow) {
                focusedRowKey.value = prevRow._key
            }
            return
        }

        let activeRow =
            focusedRowKey.value !== null
                ? currentRows.find((row) => row._key === focusedRowKey.value)
                : undefined
        if (!activeRow && isVirtualized.value && focusedRowKey.value !== null) {
            for (const chunk of chunkCache.values()) {
                const match = chunk.find((row) => row._key === focusedRowKey.value)
                if (match) {
                    activeRow = match
                    break
                }
            }
        }
        if (!activeRow) {
            return
        }

        if (event.key === ' ' || event.key === 'x') {
            if (
                schema.value.capabilities.row_selection ||
                schema.value.selection.enabled
            ) {
                event.preventDefault()
                tableActions.toggleRowSelection(activeRow)
            }
            return
        }

        if (event.key === 'Enter') {
            if (isFrozenArchiveMode.value) {
                return
            }
            event.preventDefault()
            if (
                (schema.value.capabilities.row_expanding ||
                    schema.value.row_component !== null) &&
                activeRow._expandable !== false
            ) {
                if (schema.value.row_component?.presentation === 'slide_over') {
                    void openRowDrawer(activeRow._key)
                } else {
                    void toggleRowExpanded(activeRow._key)
                }
                return
            }

            const safeUrl = sanitizeSafeUrl(activeRow._url)
            if (safeUrl) {
                if (
                    liveSchema.value.transport === 'inertia' &&
                    typeof router?.visit === 'function'
                ) {
                    router.visit(safeUrl)
                } else if (typeof window !== 'undefined') {
                    window.location.assign(safeUrl)
                }
            }
        }
    }

    const activeTab = computed<string | null>(() =>
        isFrozenArchiveMode.value ? null : queryState.value.tab,
    )

    const hasActiveFilters = computed<boolean>(() => {
        if (isFrozenArchiveMode.value) {
            return false
        }
        if (searchInput.value.trim() !== '' || queryState.value.search !== '') {
            return true
        }
        if (queryState.value.filter_presets.length > 0) {
            return true
        }
        const defaultTab = liveSchema.value.tabs[0]?.key ?? null
        if (queryState.value.tab !== null && queryState.value.tab !== defaultTab) {
            return true
        }
        return Object.values(queryState.value.filters).some((val) => !isEmptyFilterValue(val))
    })

    const activeFilterChips = computed<ActiveFilterChip[]>(() => {
        if (isFrozenArchiveMode.value) {
            return []
        }
        const chips: ActiveFilterChip[] = []
        const currentSchema = liveSchema.value

        if (queryState.value.search !== '') {
            chips.push({
                key: '_search',
                label: 'Search',
                valueLabel: queryState.value.search,
                type: 'search',
                clear: () => {
                    clearPendingSearchTimer()
                    searchInput.value = ''
                    commitQueryState({ search: '', page: 1, cursor: null })
                },
            })
        }

        const defaultTab = currentSchema.tabs[0]?.key ?? null
        if (queryState.value.tab !== null && queryState.value.tab !== defaultTab) {
            const matchedTab = currentSchema.tabs.find((t) => t.key === queryState.value.tab)
            chips.push({
                key: '_tab',
                label: 'Tab',
                valueLabel: matchedTab ? matchedTab.label : queryState.value.tab,
                type: 'tab',
                clear: () => setTab(defaultTab),
            })
        }

        for (const presetKey of queryState.value.filter_presets) {
            const matchedPreset = currentSchema.filter_presets?.find((p) => p.key === presetKey)
            chips.push({
                key: `_preset_${presetKey}`,
                label: 'Preset',
                valueLabel: matchedPreset ? matchedPreset.label : presetKey,
                type: 'preset',
                clear: () => {
                    commitQueryState({
                        filter_presets: queryState.value.filter_presets.filter(
                            (k) => k !== presetKey,
                        ),
                        page: 1,
                        cursor: null,
                    })
                },
            })
        }

        for (const filter of currentSchema.filters) {
            const val = queryState.value.filters[filter.key]
            if (val === undefined || isEmptyFilterValue(val)) {
                continue
            }

            chips.push({
                key: filter.key,
                label: filter.label,
                valueLabel: formatFilterChipValue(
                    filter,
                    val,
                    currentSchema,
                    filterOptionsCache.value[filter.key],
                ),
                type: 'filter',
                clear: () => clearFilter(filter.key),
            })
        }

        return chips
    })

    function resolveCellComponent(column: ColumnSchema): Component | null {
        return resolveComponentFromRegistries(column.component.name, {
            local: options.components,
            global: pluginContext.components,
            builtIn: options.builtInCellComponents,
            fallbackKey: 'tabula:text',
            warnedKeys: warnedMissingCellKeys,
            warningMessage: (name) =>
                options.builtInCellComponents
                    ? `[tabula] Unregistered cell component "${name}", falling back to "tabula:text".`
                    : `[tabula] Unregistered cell component "${name}" (no built-in cell registry attached).`,
        })
    }

    function setViewMode(key: string): void {
        if (isFrozenArchiveMode.value) {
            return
        }
        const hasModes = liveSchema.value.view_modes.length > 0
        if (hasModes && key !== 'table' && !liveSchema.value.view_modes.some((m) => m.key === key)) {
            return
        }
        commitQueryState(buildModeChangePatch(key))
    }

    function setViewOptions(nextOptions: Record<string, ViewOptionValue> | undefined): void {
        if (isFrozenArchiveMode.value) {
            return
        }
        const sanitized = sanitizeViewOptions(nextOptions)
        if (
            JSON.stringify(sanitized ?? null) ===
            JSON.stringify(sanitizeViewOptions(queryState.value.view_options) ?? null)
        ) {
            return
        }
        commitQueryState({
            view_options: sanitized,
            page: 1,
            cursor: null,
        })
    }

    const isDatePaginated = computed<boolean>(
        () => !isFrozenArchiveMode.value && isViewModeDatePaginated(liveSchema.value, viewMode.value),
    )

    function resolveEffectiveDatePeriod(): DatePeriod {
        const statePeriod = queryState.value.date_period
        if (statePeriod) {
            return statePeriod
        }
        const metaPeriod = meta.value.date_window?.period
        if (metaPeriod) {
            return metaPeriod
        }
        const viewDefault =
            activeViewMode.value?.props?.['default_period'] ??
            activeViewMode.value?.props?.['default_mode']
        if (
            viewDefault === 'day' ||
            viewDefault === 'week' ||
            viewDefault === 'month' ||
            viewDefault === 'quarter'
        ) {
            return viewDefault
        }
        return 'month'
    }

    function resolveTodayIso(): string {
        return toIsoDateString(queryState.value.now) ?? formatUtcIsoDate(new Date())
    }

    function setDateWindow(start: string, end: string, period?: DatePeriod): void {
        if (isFrozenArchiveMode.value) {
            return
        }
        commitQueryState({
            date_start: start,
            date_end: end,
            ...(period !== undefined ? { date_period: period } : {}),
            page: 1,
            cursor: null,
        })
    }

    function setDatePeriod(period: DatePeriod, anchorIso?: string): void {
        if (isFrozenArchiveMode.value) {
            return
        }
        const anchor =
            anchorIso ??
            meta.value.date_window?.start ??
            toIsoDateString(queryState.value.date_start) ??
            resolveTodayIso()
        const range = computeDateWindowRange(period, anchor)
        setDateWindow(range.start, range.end, period)
    }

    function previousDateWindow(): void {
        if (isFrozenArchiveMode.value) {
            return
        }
        const period = resolveEffectiveDatePeriod()
        const win = meta.value.date_window
        const matchesServerWindow =
            win !== null &&
            win !== undefined &&
            win.prev_start !== '' &&
            win.prev_end !== '' &&
            (!queryState.value.date_start || queryState.value.date_start === win.start) &&
            (!queryState.value.date_period || queryState.value.date_period === win.period)

        if (matchesServerWindow) {
            setDateWindow(win.prev_start, win.prev_end, win.period)
            return
        }

        const anchorStart =
            toIsoDateString(queryState.value.date_start) ?? win?.start ?? resolveTodayIso()
        const currentRange = computeDateWindowRange(period, anchorStart)
        const prevRange = shiftDateWindowRange(period, currentRange.start, -1)
        setDateWindow(prevRange.start, prevRange.end, period)
    }

    function nextDateWindow(): void {
        if (isFrozenArchiveMode.value) {
            return
        }
        const period = resolveEffectiveDatePeriod()
        const win = meta.value.date_window
        const matchesServerWindow =
            win !== null &&
            win !== undefined &&
            win.next_start !== '' &&
            win.next_end !== '' &&
            (!queryState.value.date_start || queryState.value.date_start === win.start) &&
            (!queryState.value.date_period || queryState.value.date_period === win.period)

        if (matchesServerWindow) {
            setDateWindow(win.next_start, win.next_end, win.period)
            return
        }

        const anchorStart =
            toIsoDateString(queryState.value.date_start) ?? win?.start ?? resolveTodayIso()
        const currentRange = computeDateWindowRange(period, anchorStart)
        const nextRange = shiftDateWindowRange(period, currentRange.start, 1)
        setDateWindow(nextRange.start, nextRange.end, period)
    }

    function goToTodayDateWindow(period?: DatePeriod): void {
        if (isFrozenArchiveMode.value) {
            return
        }
        const targetPeriod = period ?? resolveEffectiveDatePeriod()
        const range = computeDateWindowRange(targetPeriod, resolveTodayIso())
        setDateWindow(range.start, range.end, targetPeriod)
    }

    const canComparePeriods = computed<boolean>(
        () =>
            liveSchema.value.capabilities.period_comparison === true &&
            liveSchema.value.period_comparison?.enabled === true,
    )

    const comparisonMeta = computed<ComparisonMeta | null>(() => meta.value.comparison ?? null)

    const comparisonMode = computed<ComparisonMode>(() => {
        if (!canComparePeriods.value) {
            return 'off'
        }
        return queryState.value.compare ?? liveSchema.value.period_comparison?.default_mode ?? 'off'
    })

    const isComparisonActive = computed<boolean>(
        () =>
            canComparePeriods.value &&
            comparisonMode.value !== 'off' &&
            meta.value.comparison?.active === true,
    )

    function setComparisonMode(
        mode: ComparisonMode,
        customRange?: { start?: string | null; end?: string | null },
    ): void {
        const cfg = liveSchema.value.period_comparison
        if (!canComparePeriods.value || !cfg) {
            return
        }

        if (mode === 'off') {
            commitQueryState({
                compare: cfg.default_mode !== 'off' ? 'off' : undefined,
                compare_start: undefined,
                compare_end: undefined,
            })
            return
        }

        const isAllowed =
            cfg.allowed_modes.includes(mode) && (mode !== 'custom' || cfg.allow_custom_range)
        if (!isAllowed) {
            return
        }

        if (mode === 'custom') {
            const start =
                customRange !== undefined
                    ? customRange.start?.trim() || undefined
                    : queryState.value.compare_start
            const end =
                customRange !== undefined
                    ? customRange.end?.trim() || undefined
                    : queryState.value.compare_end

            if (customRange !== undefined) {
                if (!start || !end || end < start) {
                    return
                }
            }

            commitQueryState({
                compare: 'custom',
                compare_start: start,
                compare_end: end,
            })
            return
        }

        commitQueryState({
            compare: mode,
            compare_start: undefined,
            compare_end: undefined,
        })
    }

    function clearComparison(): void {
        setComparisonMode('off')
    }

    function resolveViewModeComponent(modeKey?: string): Component | null {
        const targetKey = modeKey ?? viewMode.value
        const matched = liveSchema.value.view_modes.find((m) => m.key === targetKey)
        const componentName =
            matched?.component ??
            (targetKey === 'table' ? 'tabula:view-table' : `tabula:view-${targetKey}`)
        return resolveComponentFromRegistries(componentName, {
            local: options.views,
            global: pluginContext.views,
            builtIn: options.builtInViewModes,
            fallbackKey: 'tabula:view-table',
            warnedKeys: warnedMissingViewKeys,
            warningMessage: (name) =>
                options.builtInViewModes
                    ? `[tabula] Unregistered view mode component "${name}", falling back to "tabula:view-table".`
                    : `[tabula] Unregistered view mode component "${name}" (no built-in view registry attached).`,
        })
    }

    const groupBy = computed<string | null>(() =>
        isFrozenArchiveMode.value ? null : queryState.value.group_by,
    )

    const groupByLevels = computed<readonly string[]>(() => {
        if (isFrozenArchiveMode.value) {
            return []
        }
        const raw = queryState.value.group_by
        if (raw !== null && raw !== '') {
            return normalizeGroupByLevels(raw)
        }
        return normalizeGroupByLevels(queryState.value.group_by_levels)
    })

    function resolveMaxGroupLevels(): number {
        const configured = liveSchema.value.max_group_levels
        if (typeof configured === 'number' && Number.isFinite(configured) && configured >= 1) {
            return Math.floor(configured)
        }
        return liveSchema.value.capabilities.multi_level_grouping === true ? 3 : 1
    }

    function commitGroupByLevels(levels: readonly string[]): void {
        if (isFrozenArchiveMode.value) {
            return
        }
        const capped = normalizeGroupByLevels(levels).slice(0, resolveMaxGroupLevels())
        commitQueryState({
            group_by: capped.length > 0 ? capped.join(',') : null,
            group_by_levels: capped.length > 1 ? capped : undefined,
            page: 1,
            cursor: null,
        })
    }

    function setGroupBy(key: string | readonly string[] | null): void {
        if (isFrozenArchiveMode.value) {
            return
        }
        if (key === null) {
            commitGroupByLevels([])
            return
        }
        commitGroupByLevels(normalizeGroupByLevels(key))
    }

    function addGroupByLevel(key: string): void {
        if (isFrozenArchiveMode.value) {
            return
        }
        const trimmed = key.trim()
        if (trimmed === '') {
            return
        }
        const current = groupByLevels.value
        if (current.includes(trimmed) || current.length >= resolveMaxGroupLevels()) {
            return
        }
        const optionsList = liveSchema.value.group_by_options
        if (optionsList.length > 0 && !optionsList.some((opt) => opt.key === trimmed)) {
            return
        }
        commitGroupByLevels([...current, trimmed])
    }

    function removeGroupByLevel(key: string): void {
        if (isFrozenArchiveMode.value) {
            return
        }
        const current = groupByLevels.value
        const next = current.filter((entry) => entry !== key)
        if (next.length === current.length) {
            return
        }
        commitGroupByLevels(next)
    }

    function reorderGroupByLevels(levels: readonly string[]): void {
        if (isFrozenArchiveMode.value) {
            return
        }
        const optionsList = liveSchema.value.group_by_options
        const allowed =
            optionsList.length > 0 ? new Set(optionsList.map((opt) => opt.key)) : null
        const normalized = normalizeGroupByLevels(levels)
        const filtered = allowed ? normalized.filter((key) => allowed.has(key)) : normalized
        commitGroupByLevels(filtered)
    }

    function applyAtomicFilterPatch(
        patch: Record<string, FilterValue | undefined>,
        extraPatch?: Partial<TableQueryState>,
    ): void {
        const entries = Object.entries(patch)
        if (entries.length === 0 && !extraPatch) {
            return
        }
        const currentFilters = queryState.value.filters
        const nextFilters: Record<string, FilterValue> = { ...currentFilters }
        for (const [key, value] of entries) {
            const prevValue = currentFilters[key]
            const changed =
                isEmptyFilterValue(prevValue) !== isEmptyFilterValue(value) ||
                JSON.stringify(prevValue ?? null) !== JSON.stringify(value ?? null)
            if (changed) {
                clearDependentChildren(key, nextFilters)
            }
        }
        for (const [key, value] of entries) {
            if (value === undefined || isEmptyFilterValue(value)) {
                delete nextFilters[key]
            } else {
                nextFilters[key] = value
            }
        }
        commitQueryState({
            ...(extraPatch ?? {}),
            filters: cleanFilterMap(nextFilters),
            page: 1,
            cursor: null,
        })
    }

    function drillThroughPivotCell(
        payload: PivotDrillThroughPayload | Record<string, FilterValue | undefined>,
    ): void {
        if (isFrozenArchiveMode.value) {
            return
        }
        const filterPatch = isPivotDrillThroughPayload(payload)
            ? payload.filters
            : payload
        applyAtomicFilterPatch(filterPatch, buildModeChangePatch('table'))
    }

    function toggleChartCrossFilter(series: TableChartSeries, point: TableChartPoint): void {
        if (isFrozenArchiveMode.value) {
            return
        }
        const patch = resolveChartPointFilterPatch(series, point, queryState.value.filters)
        if (!patch) {
            return
        }
        applyAtomicFilterPatch(patch)
    }

    function clearChartCrossFilter(
        seriesOrList?: TableChartSeries | readonly TableChartSeries[],
    ): void {
        if (isFrozenArchiveMode.value) {
            return
        }
        const target = seriesOrList ?? Object.values(charts.value)
        const patch = buildClearChartCrossFilterPatch(target)
        const hasActiveKey = Object.keys(patch).some(
            (key) => key in queryState.value.filters,
        )
        if (!hasActiveKey) {
            return
        }
        applyAtomicFilterPatch(patch)
    }

    function getActiveChartBucketKeys(series: TableChartSeries): string[] {
        if (isFrozenArchiveMode.value) {
            return []
        }
        return resolveActiveChartBucketKeys(series, queryState.value.filters)
    }

    function isChartCrossFilterActive(series: TableChartSeries): boolean {
        if (isFrozenArchiveMode.value) {
            return false
        }
        return checkChartCrossFilterActive(series, queryState.value.filters)
    }

    const fxConfig = computed(() =>
        liveSchema.value.capabilities.fx_normalization === true &&
        liveSchema.value.fx?.enabled === true
            ? liveSchema.value.fx
            : null,
    )

    const canToggleCurrency = computed<boolean>(
        () =>
            !isFrozenArchiveMode.value &&
            fxConfig.value !== null &&
            fxConfig.value.allow_user_toggle === true,
    )

    const currency = computed<string | null>(() => {
        if (isFrozenArchiveMode.value || fxConfig.value === null) {
            return null
        }
        const explicit = normalizeCurrencyParam(queryState.value.currency)
        if (explicit !== undefined) {
            return explicit
        }
        const defaultCode = normalizeCurrencyParam(fxConfig.value.default_currency)
        if (defaultCode !== undefined) {
            return defaultCode
        }
        return fxConfig.value.allow_native ? 'native' : null
    })

    const fxMeta = computed<TableFxMeta | null>(() =>
        isFrozenArchiveMode.value ? null : (meta.value.fx ?? null),
    )

    function setCurrency(nextCurrency: string | null): void {
        const cfg = fxConfig.value
        if (isFrozenArchiveMode.value || cfg === null || !cfg.allow_user_toggle) {
            return
        }
        if (nextCurrency === null || nextCurrency.trim() === '') {
            commitQueryState({ currency: undefined })
            return
        }
        const normalized = normalizeCurrencyParam(nextCurrency)
        if (normalized === undefined) {
            return
        }
        if (normalized === 'native') {
            if (!cfg.allow_native) {
                return
            }
            commitQueryState({ currency: 'native' })
            return
        }
        const isAllowed = cfg.allowed_currencies.some(
            (code) => code.trim().toUpperCase() === normalized,
        )
        if (!isAllowed) {
            return
        }
        commitQueryState({ currency: normalized })
    }

    async function toggleCharts(expandedState?: boolean): Promise<void> {
        if (isFrozenArchiveMode.value) {
            return
        }
        const next = expandedState ?? !isChartsExpanded.value
        if (next === isChartsExpanded.value) {
            return
        }
        isChartsExpanded.value = next
        if (liveSchema.value.charts_enabled) {
            await connection.refresh({ include: activeInclude.value })
        }
    }

    function removeComposedChart(key: string): void {
        const next = composedCharts.value.filter((entry) => entry.spec.key !== key)
        if (next.length === composedCharts.value.length) {
            return
        }
        composedCharts.value = next
        if (next.length === 0 && !liveSchema.value.charts_enabled) {
            isChartsExpanded.value = false
        }
    }

    async function updateComposedChartType(
        key: string,
        nextType: AiChartType | 'pie',
    ): Promise<void> {
        const target = composedCharts.value.find((entry) => entry.spec.key === key)
        if (!target) {
            return
        }
        const targetSpec: AiChartProposalSpec = {
            ...target.spec,
            chart_type: nextType === 'pie' ? 'donut' : nextType,
            pie_style: nextType === 'pie',
        }
        composedCharts.value = composedCharts.value.map((entry) =>
            entry.spec.key === key ? { ...entry, isRefreshing: true } : entry,
        )
        const fingerprint = chartAffectingFingerprint.value
        const resolved = await ai.resolveChartForState(
            targetSpec,
            toNonPaginatedQueryState(queryState.value),
        )
        if (!resolved) {
            composedCharts.value = composedCharts.value.map((entry) =>
                entry.spec.key === key && entry.isRefreshing
                    ? { spec: entry.spec, preview: entry.preview }
                    : entry,
            )
            return
        }
        const updatedSpec: AiChartProposalSpec = {
            ...resolved.chart_proposal,
            key,
        }
        resolvedFingerprintByPreview.set(resolved.chart_preview, fingerprint)
        composedCharts.value = composedCharts.value.map((entry) =>
            entry.spec.key === key
                ? { spec: updatedSpec, preview: resolved.chart_preview }
                : entry,
        )
    }

    const activeFilterPresets = computed<readonly string[]>(() =>
        isFrozenArchiveMode.value ? [] : queryState.value.filter_presets,
    )

    function toggleFilterPreset(key: string): void {
        if (isFrozenArchiveMode.value) {
            return
        }
        const current = queryState.value.filter_presets
        const next = current.includes(key)
            ? current.filter((item) => item !== key)
            : [...current, key]
        commitQueryState({
            filter_presets: next,
            page: 1,
            cursor: null,
        })
    }

    function pinRow(rowKey: string, position: 'top' | 'bottom' | false): void {
        if (isFrozenArchiveMode.value) {
            return
        }
        const nextTop = rowPinning.value.top.filter((key) => key !== rowKey)
        const nextBottom = rowPinning.value.bottom.filter((key) => key !== rowKey)
        const nextCache = { ...pinnedRowCache.value }

        if (position === 'top' || position === 'bottom') {
            if (position === 'top') {
                nextTop.push(rowKey)
            } else {
                nextBottom.push(rowKey)
            }
            manuallyUnpinnedKeys.delete(rowKey)
            const found =
                rows.value.find((row) => row._key === rowKey) ??
                tableActions.selectedRowCache.value[rowKey] ??
                nextCache[rowKey]
            if (found) {
                nextCache[rowKey] = found
            }
        } else {
            manuallyUnpinnedKeys.add(rowKey)
            delete nextCache[rowKey]
        }

        pinnedRowCache.value = nextCache
        rowPinning.value = { top: nextTop, bottom: nextBottom }
    }

    function openCommandPalette(): void {
        if (isFrozenArchiveMode.value) {
            return
        }
        isCommandPaletteOpen.value = true
    }

    function closeCommandPalette(): void {
        isCommandPaletteOpen.value = false
    }

    const canReorder = computed<boolean>(() => {
        if (isFrozenArchiveMode.value || !liveSchema.value.capabilities.reorderable) {
            return false
        }
        if (liveSchema.value.reorder_config?.allow_while_filtered === true) {
            return true
        }
        if (hasActiveFilters.value) {
            return false
        }
        const activeSorts = queryState.value.sort
        if (activeSorts.length === 0) {
            return true
        }
        const orderCol = liveSchema.value.reorder_config?.column
        return activeSorts.length === 1 && orderCol !== undefined && activeSorts[0]?.column === orderCol
    })

    const reorderDisabledReason = computed<string | null>(() => {
        if (!liveSchema.value.capabilities.reorderable || canReorder.value) {
            return null
        }
        return 'Reordering is disabled while sorted or filtered.'
    })

    async function reorderRows(
        orderedKeys: string[],
        context?: { afterKey?: string | null | undefined; beforeKey?: string | null | undefined },
    ): Promise<boolean> {
        if (isFrozenArchiveMode.value) {
            return false
        }
        const setEndpoint = liveEndpoints.value.set
        if (!canReorder.value || !setEndpoint || orderedKeys.length === 0) {
            return false
        }

        const prevOrder = localOrderedKeys.value
        localOrderedKeys.value = [...orderedKeys]
        isReordering.value = true

        try {
            await resolvedTransport.mutateSet(
                setEndpoint,
                {
                    operation: 'reorder',
                    ordered_keys: orderedKeys,
                    ...(context?.afterKey !== undefined ? { after_key: context.afterKey } : {}),
                    ...(context?.beforeKey !== undefined ? { before_key: context.beforeKey } : {}),
                },
                { idempotencyKey: generateIdempotencyKey() },
            )
            return true
        } catch (err) {
            localOrderedKeys.value = prevOrder
            options.onError?.(err instanceof Error ? err : new Error(String(err)))
            return false
        } finally {
            isReordering.value = false
        }
    }

    async function moveRow(rowKey: string, direction: 'up' | 'down'): Promise<boolean> {
        if (isFrozenArchiveMode.value || !canReorder.value) {
            return false
        }
        const currentKeys = rows.value.map((row) => row._key)
        const currentIndex = currentKeys.indexOf(rowKey)
        const targetIndex = direction === 'up' ? currentIndex - 1 : currentIndex + 1
        if (currentIndex < 0 || targetIndex < 0 || targetIndex >= currentKeys.length) {
            return false
        }
        const nextKeys = [...currentKeys]
        const moving = nextKeys[currentIndex]
        const displaced = nextKeys[targetIndex]
        if (moving === undefined || displaced === undefined) {
            return false
        }
        nextKeys[currentIndex] = displaced
        nextKeys[targetIndex] = moving

        const afterKey = targetIndex > 0 ? nextKeys[targetIndex - 1] ?? null : null
        const beforeKey =
            targetIndex < nextKeys.length - 1 ? nextKeys[targetIndex + 1] ?? null : null
        const ok = await reorderRows(nextKeys, { afterKey, beforeKey })
        if (ok) {
            reorderAnnouncement.value = translate(
                liveSchema.value,
                pluginContext.t,
                'accessibility.moved_to_position',
                { position: targetIndex + 1 },
            )
        }
        return ok
    }

    async function loadRowDetails(rowKey: string, force = false): Promise<void> {
        if (isFrozenArchiveMode.value) {
            return
        }
        await fetchRowDetailsInternal(rowKey, force, false)
    }

    async function triggerRowAction(action: ActionSchema, row: TableRow<TCells>): Promise<void> {
        if (isFrozenArchiveMode.value) {
            return
        }
        await tableActions.triggerAction(action, 'row', row)
    }

    async function copyRowsToClipboard(
        format: ClipboardFormat,
        scope?: ClipboardScope,
    ): Promise<string> {
        const resolvedScope: ClipboardScope =
            scope ?? (tableActions.selectedRowsOnPage.value.length > 0 ? 'selected' : 'page')
        const targetRows =
            resolvedScope === 'selected' ? tableActions.selectedRowsOnPage.value : rows.value

        const currentSchema = schema.value
        const colMap = new Map<string, ColumnSchema>()
        for (const col of currentSchema.columns) {
            colMap.set(col.key, col)
        }
        const orderedVisibleCols: ColumnSchema[] = []
        const seenCols = new Set<string>()
        if (!isFrozenArchiveMode.value) {
            for (const key of columnOrder.value) {
                const col = colMap.get(key)
                if (col && columnVisibility.value[col.key] !== false) {
                    orderedVisibleCols.push(col)
                    seenCols.add(col.key)
                }
            }
        }
        for (const col of currentSchema.columns) {
            if (
                !seenCols.has(col.key) &&
                (isFrozenArchiveMode.value || columnVisibility.value[col.key] !== false)
            ) {
                orderedVisibleCols.push(col)
            }
        }

        const formatted = formatRowsForClipboard(
            targetRows,
            orderedVisibleCols,
            currentSchema,
            format,
            pluginContext.formatters,
        )

        await copyTextToClipboard(formatted)

        return formatted
    }

    // Federated search registration
    watch(
        () => liveSchema.value.name,
        (tableName, _prev, onCleanup) => {
            const unregister = tableSearchCoordinator.register(tableName, {
                searchInput: readonlySearchInput,
                setSearch,
                count: computed(() =>
                    typeof meta.value.total === 'number' ? meta.value.total : rows.value.length,
                ),
                isFetching,
            })
            onCleanup(unregister)
        },
        { immediate: true, flush: 'sync' },
    )

    // Deep-link support (?highlight= & ?open=)
    if (typeof window !== 'undefined' && options.syncUrl !== false) {
        const initialOpenKey = readDeepLinkParam(
            window.location.search,
            initialSnapshot.schema.url_param_prefix,
            'open',
        )
        if (initialOpenKey !== null) {
            if (initialSnapshot.schema.row_component?.presentation === 'slide_over') {
                void openRowDrawer(initialOpenKey)
            } else {
                void toggleRowExpanded(initialOpenKey)
            }
        }
    }

    watch(
        () => [highlightedRowKey.value, rows.value] as const,
        ([highlightKey, currentRows]) => {
            if (!highlightKey || !currentRows.some((row) => row._key === highlightKey)) {
                return
            }
            if (typeof document !== 'undefined') {
                void nextTick(() => {
                    const rowEl = document.querySelector<HTMLElement>(
                        `[data-tabula-table="${escapeSelectorAttr(liveSchema.value.name)}"] [data-tabula-row="${escapeSelectorAttr(highlightKey)}"]`,
                    )
                    rowEl?.scrollIntoView?.({ block: 'center', behavior: 'smooth' })
                })
            }
            clearHighlightTimer()
            highlightTimer = setTimeout(() => {
                highlightedRowKey.value = null
                highlightTimer = undefined
            }, 3000)
        },
        { immediate: true },
    )

    const virtualWindow = computed<VirtualWindowState>(() => {
        if (!isVirtualized.value) {
            const total =
                typeof meta.value.total === 'number' ? meta.value.total : rows.value.length
            return {
                start: 0,
                end: rows.value.length,
                total,
            }
        }
        const total = virtualTotal.value
        if (total === 0) {
            return { start: 0, end: 0, total: 0 }
        }
        return {
            start: Math.min(total - 1, Math.max(0, renderRange.value.visibleStart)),
            end: Math.min(total, Math.max(0, renderRange.value.visibleEnd)),
            total,
        }
    })

    const virtualChunkStats = computed<VirtualChunkStats>(() => {
        const _cacheV = chunkCacheVersion.value
        const _inflightV = inflightVersion.value
        void _cacheV
        void _inflightV
        if (!isVirtualized.value) {
            return { loadedChunks: 0, inflight: 0, cachedRows: 0 }
        }
        let cachedRows = 0
        for (const chunkRows of chunkCache.values()) {
            cachedRows += chunkRows.length
        }
        return {
            loadedChunks: chunkCache.size,
            inflight: inflightChunkControllers.size,
            cachedRows,
        }
    })

    /**
     * Re-measures the rendered virtual rows immediately. The grid already re-measures after every
     * render and on density / wrap / column / resize changes; call this after changes it cannot see
     * (late-loading images or web fonts, external CSS) so the layout corrects without waiting for the
     * next scroll. No-op when the table is not virtualized or not mounted.
     */
    function remeasure(): void {
        registeredScroller?.remeasure()
    }

    function scrollToRow(index: number): void {
        if (!isVirtualized.value) {
            return
        }
        const total = virtualTotal.value
        if (total <= 0) {
            return
        }
        const clampedIndex = Math.min(total - 1, Math.max(0, Math.floor(index)))
        if (registeredScroller !== null) {
            registeredScroller.scrollToRow(clampedIndex)
            return
        }
        const rowHeight = resolveHeadlessRowHeight()
        const viewportHeight = resolveHeadlessViewportHeight()
        const nextTop = computeScrollTopForRow({
            index: clampedIndex,
            total,
            rowHeight,
            viewportHeight,
        })
        headlessScrollTop.value = nextTop
        const metrics = computeVirtualMetrics({
            total,
            rowHeight,
            viewportHeight,
            scrollTop: nextTop,
            overscan: DEFAULT_VIRTUAL_OVERSCAN,
        })
        const nextRange: VirtualRenderRange = {
            visibleStart: metrics.visibleStart,
            visibleEnd: metrics.visibleEnd,
            renderStart: metrics.renderStart,
            renderEnd: metrics.renderEnd,
        }
        renderRange.value = nextRange
        ensureChunksForRange(nextRange.renderStart, nextRange.renderEnd)
    }

    async function retry(): Promise<void> {
        if (isFrozenArchiveMode.value) {
            const activeId = frozenSnapshots.activeSnapshot.value?.id
            if (activeId) {
                await frozenSnapshots.openSnapshot(activeId)
            }
            return
        }
        await connection.refresh()
    }

    async function mutateSet<TResponse = unknown>(
        payload: SetOperationPayload,
        writeOptions?: WriteRequestOptions,
    ): Promise<TResponse> {
        if (isFrozenArchiveMode.value) {
            throw new Error('Cannot run live table mutations while viewing a frozen archive snapshot.')
        }
        const setEndpoint = liveEndpoints.value.set
        if (!setEndpoint) {
            throw new Error('Table set endpoint is not configured.')
        }
        return await resolvedTransport.mutateSet<TResponse>(setEndpoint, payload, writeOptions)
    }

    const exposedFrozenSnapshots: UseFrozenSnapshotsReturn<TCells> = {
        ...frozenSnapshots,
        async openSnapshot(snapshotId, query) {
            clearPendingSearchTimer()
            isCommandPaletteOpen.value = false
            closeHygieneDrawer?.()
            await frozenSnapshots.openSnapshot(snapshotId, query)
            if (isFrozenArchiveMode.value) {
                isCommandPaletteOpen.value = false
            }
            archiveSearchInput.value = frozenSnapshots.archiveQuery.value.search
        },
        exitArchiveMode() {
            clearPendingSearchTimer()
            archiveSearchInput.value = ''
            frozenSnapshots.exitArchiveMode()
        },
    }

    const comments = useTableComments<TCells>({
        schema,
        endpoints,
        httpClient,
        mutateSet,
        findRow: (rowKey) =>
            findRowAcrossSources(rowKey) ?? pinnedRowCache.value[rowKey],
        patchRow: (rowKey, nextRow) => connection.patchRow(rowKey, nextRow),
        registerActiveOverlay,
        pluginTranslator: pluginContext.t,
        onError: options.onError,
    })

    const hygiene = useTableHygiene({
        schema,
        endpoints,
        httpClient,
        dynamicSummary: computed(() =>
            isFrozenArchiveMode.value ? null : (dynamic.value.hygiene ?? null),
        ),
        pluginTranslator: pluginContext.t,
        onError: options.onError,
    })
    isHygieneDrawerOpenRef = hygiene.isDrawerOpen
    closeHygieneDrawer = hygiene.closeDrawer
    refreshHygieneIfOpen = () => {
        if (
            !isFrozenArchiveMode.value &&
            hygiene.isDrawerOpen.value &&
            (liveSchema.value.capabilities.data_hygiene === true ||
                liveSchema.value.capabilities.duplicate_detection === true)
        ) {
            void hygiene.refresh()
        }
    }

    const result: UseServerTableReturn<TCells> = {
        table,
        schema,
        endpoints,
        mutateSet,
        dynamic,
        rows,
        isPrefilledRows,
        meta,
        queryState: readonlyQueryState,
        searchInput: readonlySearchInput,
        isFetching,
        isPlaceholderData,
        isError,
        error,
        hasActiveFilters,
        activeFilterChips,
        summaries,
        debug,
        transportMode,
        density,
        wrapMode,
        columnWrapModes,
        columnVisibility,
        columnOrder,
        columnPinning,
        columnSizing,
        expanded,
        rowPinning,
        rowSelection,
        retry,
        setSearch,
        setTab,
        setFilter,
        clearFilter,
        clearAllFilters,
        resetAll,
        toggleSort,
        setPage,
        setCursor,
        nextPage,
        previousPage,
        firstPage,
        lastPage,
        setPerPage,
        prefetchNextPage,
        setColumnVisible,
        reorderColumns,
        moveColumn,
        pinColumn,
        setDensity,
        setWrapMode,
        setColumnWrapMode,
        autoFitColumn,
        savePreferences: async () => {
            if (isFrozenArchiveMode.value) {
                return
            }
            await clientPrefs.savePreferences()
        },
        resetPreferences: async () => {
            if (isFrozenArchiveMode.value) {
                return
            }
            await clientPrefs.resetPreferences()
            if (activeViewId.value === null) {
                ai.resetFormattingState()
            }
            const defaults = buildSchemaDefaultColumnState(liveSchema.value)
            wrapMode.value = defaults.wrapMode
            draftFormattingRules.value = null
            ephemeralFormattingRules.value = []
            formattingError.value = null
            if (Object.keys(columnWrapModes.value).length > 0) {
                columnWrapModes.value = {}
            }
        },
        formattingRules,
        draftFormattingRules: draftFormattingRules as Readonly<typeof draftFormattingRules>,
        ephemeralFormattingRules: ephemeralFormattingRules as Readonly<typeof ephemeralFormattingRules>,
        effectiveFormattingRules,
        evaluatedFormatting,
        canEditFormattingRules,
        isSavingFormatting: isSavingFormatting as Readonly<typeof isSavingFormatting>,
        formattingError: formattingError as Readonly<typeof formattingError>,
        setDraftFormattingRules,
        setEphemeralFormattingRules,
        clearEphemeralFormattingRules,
        saveFormattingRules,
        preloadFormattingEvaluator,
        countFormattingRuleMatches,
        views,
        activeViewId: activeViewId as Readonly<typeof activeViewId>,
        isSavingView: computed(() => isSavingView.value),
        viewError: viewError as Readonly<typeof viewError>,
        applyView,
        saveView,
        updateView,
        deleteView,
        duplicateView,
        createShareableSnapshot,
        applyColumnSet,
        linkedSourceState,
        isLinkedEmpty: computed(() => isLinkedEmpty.value),
        exportState: tableExport.exportState,
        startExport: async (exportOptions) => {
            if (isFrozenArchiveMode.value) {
                return
            }
            await tableExport.startExport(exportOptions)
        },
        cancelExportPolling: tableExport.cancelExportPolling,
        resetExport: tableExport.resetExport,
        downloadReadyExport: tableExport.downloadReadyExport,
        checkExportStatus: tableExport.checkExportStatus,
        importState: tableImport.importState,
        downloadImportTemplate: tableImport.downloadImportTemplate,
        uploadImportPreview: tableImport.uploadImportPreview,
        repreviewImport: tableImport.repreviewImport,
        loadImportProfiles: tableImport.loadImportProfiles,
        applyImportProfile: tableImport.applyImportProfile,
        clearImportProfile: tableImport.clearImportProfile,
        setImportMapping: tableImport.setImportMapping,
        setImportSlotMappings: tableImport.setImportSlotMappings,
        setImportTransforms: tableImport.setImportTransforms,
        setImportColumnDefaults: tableImport.setImportColumnDefaults,
        setImportSheetMappings: tableImport.setImportSheetMappings,
        setImportMatchMode: tableImport.setImportMatchMode,
        saveImportProfile: tableImport.saveImportProfile,
        updateImportProfile: tableImport.updateImportProfile,
        deleteImportProfile: tableImport.deleteImportProfile,
        downloadImportErrorReport: tableImport.downloadImportErrorReport,
        commitImport: async (skipInvalidRows) => {
            if (isFrozenArchiveMode.value) {
                return
            }
            await tableImport.commitImport(skipInvalidRows)
        },
        cancelImportPolling: tableImport.cancelImportPolling,
        resetImport: tableImport.resetImport,
        expandedRowKeys,
        rowDetailsCache: rowDetailsCache as Readonly<typeof rowDetailsCache>,
        loadingDetailKeys: loadingDetailKeys as Readonly<typeof loadingDetailKeys>,
        detailErrors: detailErrors as Readonly<typeof detailErrors>,
        activeDrawerRowKey: activeDrawerRowKey as Readonly<typeof activeDrawerRowKey>,
        toggleRowExpanded,
        collapseAll,
        openRowDrawer,
        closeRowDrawer,
        navigateDrawer,
        prefetchRowDetails,
        retryRowDetails,
        activeTab,
        fetchFilterOptions,
        filterOptionsCache: filterOptionsCache as Readonly<typeof filterOptionsCache>,
        loadingFilterOptions: loadingFilterOptions as Readonly<typeof loadingFilterOptions>,
        filterOptionsHasMore: filterOptionsHasMore as Readonly<typeof filterOptionsHasMore>,
        filterOptionsError: filterOptionsError as Readonly<typeof filterOptionsError>,
        loadMore,
        hasMore,
        canLoadMore,
        isLoadingMore,
        isPollingPaused,
        pausePolling,
        resumePolling,
        registerActiveOverlay,
        recentlyUpdatedKeys: recentlyUpdatedKeys as Readonly<typeof recentlyUpdatedKeys>,
        recentlyAddedKeys: recentlyAddedKeys as Readonly<typeof recentlyAddedKeys>,
        focusedRowKey: focusedRowKey as Readonly<typeof focusedRowKey>,
        setFocusedRow,
        handleTableKeydown,
        resolveCellComponent,
        invokeCellInteraction: async (rowKey, colKey, interaction, payload, interactionOpts) => {
            if (isFrozenArchiveMode.value) {
                return {
                    ok: false,
                    status: 'warning',
                    message: null,
                    refresh: 'none',
                    meta: {},
                }
            }
            return await interactions.invokeCellInteraction(
                rowKey,
                colKey,
                interaction,
                payload,
                interactionOpts,
            )
        },
        invokeViewModeAction: async (mode, rowKey, action, payload, actionOpts) => {
            if (isFrozenArchiveMode.value) {
                return {
                    ok: false,
                    status: 'warning',
                    message: null,
                    refresh: 'none',
                    meta: {},
                }
            }
            return await interactions.invokeViewModeAction(mode, rowKey, action, payload, actionOpts)
        },
        validateCellInteraction: async (rowKey, colKey, interaction, payload, validateOnly) => {
            if (isFrozenArchiveMode.value) {
                return false
            }
            return await interactions.validateCellInteraction(
                rowKey,
                colKey,
                interaction,
                payload,
                validateOnly,
            )
        },
        invokeBatchCellInteractions: async (changes) => {
            if (isFrozenArchiveMode.value) {
                return { ok: false, updated_rows: [], count: 0 }
            }
            return await interactions.invokeBatchCellInteractions(changes)
        },
        busyCells: interactions.busyCells,
        cellErrors: interactions.cellErrors,
        clearCellError: interactions.clearCellError,
        pendingInteractionConfirm: interactions.pendingInteractionConfirm,
        confirmPendingInteraction: interactions.confirmPendingInteraction,
        cancelPendingInteraction: interactions.cancelPendingInteraction,
        selectedKeys: tableActions.selectedKeys,
        selectedCount: tableActions.selectedCount,
        selectedRowsOnPage: tableActions.selectedRowsOnPage,
        selectedRowCache: tableActions.selectedRowCache,
        selectAllMatching: tableActions.selectAllMatching,
        excludedKeys: tableActions.excludedKeys,
        activeSelectionCohort: tableActions.activeSelectionCohort,
        selectedTotals: tableActions.selectedTotals,
        isLoadingSelectionSummary: tableActions.isLoadingSelectionSummary,
        isRowSelected: tableActions.isRowSelected,
        isRowSelectable: tableActions.isRowSelectable,
        getRowDisabledReason: tableActions.getRowDisabledReason,
        toggleRowSelection: (row, checked) => {
            if (isFrozenArchiveMode.value) {
                return
            }
            tableActions.toggleRowSelection(row, checked)
        },
        isAllOnPageSelected: tableActions.isAllOnPageSelected,
        isSomeOnPageSelected: tableActions.isSomeOnPageSelected,
        toggleSelectAllOnPage: (checked) => {
            if (isFrozenArchiveMode.value) {
                return
            }
            tableActions.toggleSelectAllOnPage(checked)
        },
        enableSelectAllMatching: () => {
            if (isFrozenArchiveMode.value) {
                return
            }
            tableActions.enableSelectAllMatching()
        },
        clearSelection: tableActions.clearSelection,
        canRunBulkAction: tableActions.canRunBulkAction,
        getBulkActionDisabledReason: tableActions.getBulkActionDisabledReason,
        triggerAction: async (action, scope, row) => {
            if (isFrozenArchiveMode.value) {
                return
            }
            await tableActions.triggerAction(action, scope, row)
        },
        pendingActionDialog: tableActions.pendingActionDialog,
        actionModalValues: tableActions.actionModalValues,
        actionModalCheckedFields: tableActions.actionModalCheckedFields,
        actionModalErrors: tableActions.actionModalErrors,
        isSubmittingAction: tableActions.isSubmittingAction,
        isLoadingActionProps: tableActions.isLoadingActionProps,
        selectionDrift: tableActions.selectionDrift,
        actionDryRun: tableActions.actionDryRun,
        requestActionDryRun: tableActions.requestActionDryRun,
        editActionDryRunInputs: tableActions.editActionDryRunInputs,
        submitActionDialog: tableActions.submitActionDialog,
        validateActionField: tableActions.validateActionField,
        closeActionDialog: tableActions.closeActionDialog,
        managedModal: tableActions.managedModal,
        closeManagedModal: tableActions.closeManagedModal,
        bulkActionBatch: tableActions.bulkActionBatch,
        dismissBulkActionBatch: tableActions.dismissBulkActionBatch,
        lastBulkPartialFailures: tableActions.lastBulkPartialFailures,
        dismissBulkPartialFailures: tableActions.dismissBulkPartialFailures,
        undoToasts: tableActions.undoToasts,
        executeUndo: tableActions.executeUndo,
        dismissUndo: tableActions.dismissUndo,
        actionToasts: tableActions.actionToasts,
        dismissActionToast: tableActions.dismissActionToast,
        quickCreateValues: tableActions.quickCreateValues,
        quickCreateErrors: tableActions.quickCreateErrors,
        isCreatingRow: tableActions.isCreatingRow,
        validateQuickCreateField: tableActions.validateQuickCreateField,
        submitQuickCreate: async () => {
            if (isFrozenArchiveMode.value) {
                return false
            }
            return await tableActions.submitQuickCreate()
        },
        resetQuickCreate: tableActions.resetQuickCreate,
        activeViewMode,
        viewMode,
        setViewMode,
        setViewOptions,
        isDatePaginated,
        setDateWindow,
        setDatePeriod,
        previousDateWindow,
        nextDateWindow,
        goToTodayDateWindow,
        canComparePeriods,
        comparisonMode,
        comparisonMeta,
        isComparisonActive,
        setComparisonMode,
        clearComparison,
        resolveViewModeComponent,
        groupBy,
        groupByLevels,
        setGroupBy,
        addGroupByLevel,
        removeGroupByLevel,
        reorderGroupByLevels,
        groups,
        pivot,
        drillThroughPivotCell,
        charts,
        composedCharts: composedCharts as Readonly<Ref<readonly ComposedAiChartEntry[]>>,
        isChartsExpanded: isChartsExpanded as Readonly<Ref<boolean>>,
        toggleCharts,
        removeComposedChart,
        updateComposedChartType,
        toggleChartCrossFilter,
        clearChartCrossFilter,
        getActiveChartBucketKeys,
        isChartCrossFilterActive,
        currency,
        fxMeta,
        setCurrency,
        canToggleCurrency,
        activeFilterPresets,
        toggleFilterPreset,
        isBatchEditMode: batchEditing.isBatchEditMode,
        toggleBatchEditMode: (enabled) => {
            if (isFrozenArchiveMode.value) {
                return
            }
            batchEditing.toggleBatchEditMode(enabled)
        },
        dirtyCells: batchEditing.dirtyCells,
        hasUnsavedChanges: batchEditing.hasUnsavedChanges,
        isOffline: batchEditing.isOffline,
        batchCommitError: batchEditing.batchCommitError,
        isCommittingBatch: batchEditing.isCommittingBatch,
        stageCellChange: (rowKey, columnKey, value, stageOpts) => {
            if (isFrozenArchiveMode.value) {
                return
            }
            batchEditing.stageCellChange(rowKey, columnKey, value, stageOpts)
        },
        revertCellChange: batchEditing.revertCellChange,
        discardAiStagedChanges,
        aiStagedCount: batchEditing.aiStagedCount,
        commitBatchChanges,
        discardBatchChanges,
        pinRow,
        pinnedRowCache: pinnedRowCache as Readonly<Ref<Record<string, TableRow<TCells>>>>,
        isCommandPaletteOpen: isCommandPaletteOpen as Readonly<Ref<boolean>>,
        openCommandPalette,
        closeCommandPalette,
        activeLockKeys: rowLocking.activeLockKeys,
        acquireRowLock: async (rowKey) => {
            if (isFrozenArchiveMode.value) {
                return false
            }
            return await rowLocking.acquireRowLock(rowKey)
        },
        releaseRowLock: rowLocking.releaseRowLock,
        getRowLock: rowLocking.getRowLock,
        isRowLockedByOther: rowLocking.isRowLockedByOther,
        pendingUpdatesCount: echoBroadcast.pendingUpdatesCount,
        applyRealtimeUpdates: echoBroadcast.applyRealtimeUpdates,
        dismissRealtimeUpdates: echoBroadcast.dismissRealtimeUpdates,
        canReorder,
        reorderDisabledReason,
        isReordering: isReordering as Readonly<Ref<boolean>>,
        reorderAnnouncement: reorderAnnouncement as Readonly<Ref<string>>,
        reorderRows,
        moveRow,
        highlightedRowKey: highlightedRowKey as Readonly<Ref<string | null>>,
        loadRowDetails,
        triggerRowAction,
        copyRowsToClipboard,
        compareModalRows: tableActions.compareModalRows,
        compareModalOptions: tableActions.compareModalOptions,
        openCompareModal: tableActions.openCompareModal,
        closeCompareModal: tableActions.closeCompareModal,
        merge: tableActions.merge,
        mergeModal: tableActions.mergeModal,
        mergeModalState: tableActions.mergeModalState,
        openMergeModal: tableActions.openMergeModal,
        closeMergeModal: tableActions.closeMergeModal,
        detailFocusTarget: detailFocusTarget as Readonly<Ref<RowDrillDownFocusTarget | null>>,
        drillDownRowCache: drillDownRowCache as Readonly<Ref<Record<string, TableRow<TCells>>>>,
        virtualWindow,
        scrollToRow,
        remeasure,
        virtualChunkStats,
        attachmentDrawer: attachments.attachmentDrawer,
        uploadingAttachmentKeys: attachments.uploadingAttachmentKeys,
        attachmentErrors: attachments.attachmentErrors,
        openAttachmentDrawer: attachments.openAttachmentDrawer,
        closeAttachmentDrawer: attachments.closeAttachmentDrawer,
        selectAttachmentIndex: attachments.selectAttachmentIndex,
        navigateAttachment: attachments.navigateAttachment,
        uploadAttachments: attachments.uploadAttachments,
        deleteAttachment: attachments.deleteAttachment,
        clearAttachmentError: attachments.clearAttachmentError,
        ai,
        changeHistory,
        frozenSnapshots: exposedFrozenSnapshots,
        breakGlass,
        comments,
        hygiene,
    }

    registerVirtualGridBridge<TCells>(result, {
        isVirtualized,
        chunkSize: virtualChunkSize,
        total: virtualTotal,
        renderRange,
        cacheVersion: chunkCacheVersion,
        getLoadedRow: getLoadedVirtualRow,
        syncRange: syncVirtualRange,
        registerScroller(scroller) {
            registeredScroller = scroller
            return () => {
                if (registeredScroller === scroller) {
                    registeredScroller = null
                }
            }
        },
    })

    registerServerTableRuntimeBridge<TCells>(result, {
        endpoints,
        httpClient,
        transport: resolvedTransport,
        patchRows,
        refresh: (refreshOptions) => connection.refresh(refreshOptions),
        registerUndoToast: tableActions.registerUndoToast,
        pushActionToast: tableActions.pushActionToast,
        setRowsSelection: tableActions.setRowsSelection,
        registerExternalRowSource(source) {
            externalRowSources.add(source)
            return () => {
                externalRowSources.delete(source)
            }
        },
        registerKeydownDelegate(delegate, delegateOptions?: KeydownDelegateOptions) {
            const entry: RegisteredKeydownDelegate = {
                handler: delegate,
                priority:
                    typeof delegateOptions?.priority === 'number' &&
                    Number.isFinite(delegateOptions.priority)
                        ? delegateOptions.priority
                        : 0,
                allowWithoutKeyboardNav: delegateOptions?.allowWithoutKeyboardNav === true,
                seq: ++keydownDelegateSeq,
            }
            keydownDelegates.push(entry)
            return () => {
                const idx = keydownDelegates.indexOf(entry)
                if (idx >= 0) {
                    keydownDelegates.splice(idx, 1)
                }
            }
        },
    })

    registerFormulaBridge<TCells>(result, {
        endpoints,
        transport: resolvedTransport,
        precognitionEnabled,
        refresh: (refreshOptions) => connection.refresh(refreshOptions),
        stripSortColumn(columnKey) {
            if (isFrozenArchiveMode.value) {
                return false
            }
            const currentSort = queryState.value.sort
            const nextSort = currentSort.filter((clause) => clause.column !== columnKey)
            if (nextSort.length === currentSort.length) {
                return false
            }
            commitQueryState({
                sort: nextSort,
                page: 1,
                cursor: null,
            })
            return true
        },
    })

    return result
}

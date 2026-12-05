import {
    computed,
    onScopeDispose,
    shallowRef,
    toValue,
    watch,
    type Component,
    type MaybeRefOrGetter,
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
import { formatDate, formatNumber, translate } from '../formatters'
import { useTabulaContext } from '../plugin'
import { resolveRegisteredCellComponent } from '../registry/componentRegistry'
import { createDefaultHttpClient } from '../transports/httpClient'
import { resolveTransport } from '../transports/resolveTransport'
import {
    buildFilterOptionsUrl,
    buildRowDetailsUrl,
    generateIdempotencyKey,
} from '../transports/types'
import { sanitizeSafeUrl } from '../utils/url'
import type {
    SaveViewInput,
    ServerTableColumnMeta,
    ServerTableFeatures,
    UpdateViewInput,
    UseServerTableOptions,
    UseServerTableReturn,
} from '../types/components'
import type {
    ColumnSchema,
    FilterOption,
    FilterSchema,
    PinPosition,
    TableDensity,
    TableSchema,
    WrapMode,
} from '../types/schema'
import type {
    ActiveFilterChip,
    FilterValue,
    SortClause,
    TableQueryState,
} from '../types/state'
import type { TransportConnection } from '../types/transport'
import type {
    ColumnPinningPreference,
    CreateSnapshotResponse,
    DeleteViewResponse,
    FilterOptionsResponse,
    RowDetailPayload,
    SavedViewSchema,
    SavedViewStateSchema,
    SaveViewResponse,
    TableInitialPayload,
    TableRow,
} from '../types/wire'
import {
    buildSchemaDefaultColumnState,
    resolveDefaultWrapMode,
    useClientPreferences,
} from './useClientPreferences'
import { useComponentInteractions } from './useComponentInteractions'
import { useTableActions } from './useTableActions'
import { useTableExport } from './useTableExport'
import { useTableImport } from './useTableImport'
import { tableLinkBus } from './useTableLinkBus'
import { parseUrlQueryState, useUrlStateCoordinator } from './useUrlStateCoordinator'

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

function isAbortError(error: unknown): boolean {
    if (error instanceof DOMException && error.name === 'AbortError') {
        return true
    }
    return error instanceof Error && error.name === 'AbortError'
}

function cloneQueryState(state: TableQueryState): TableQueryState {
    return {
        page: state.page,
        cursor: state.cursor,
        per_page: state.per_page,
        sort: state.sort.map((clause) => ({ ...clause })),
        search: state.search,
        filters: { ...state.filters },
        tab: state.tab,
        filter_presets: [...state.filter_presets],
        group_by: state.group_by,
        view: state.view,
        mode: state.mode,
        now: state.now,
        timezone: state.timezone,
    }
}

function isEmptyFilterValue(value: unknown): boolean {
    if (value === null || value === undefined || value === '') {
        return true
    }
    if (Array.isArray(value)) {
        return value.length === 0
    }
    if (typeof value === 'object') {
        return Object.values(value).every(
            (entry) => entry === null || entry === undefined || entry === '',
        )
    }
    return false
}

function cleanFilterMap(filters: Record<string, FilterValue>): Record<string, FilterValue> {
    const cleaned: Record<string, FilterValue> = {}
    for (const [key, val] of Object.entries(filters)) {
        if (!isEmptyFilterValue(val)) {
            cleaned[key] = val
        }
    }
    return cleaned
}

function toTanStackPinning(pinned: ColumnPinningPreference): ColumnPinningState {
    return {
        start: [...pinned.left],
        end: [...pinned.right],
    }
}

function resolveInitialVisibility(payload: TableInitialPayload): ColumnVisibilityState {
    const visibleList = payload.dynamic.preferences.columns.visible
    const hasPrefVisible = Array.isArray(visibleList) && visibleList.length > 0
    const visibleSet = new Set(visibleList)

    const map: ColumnVisibilityState = {}
    for (const col of payload.schema.columns) {
        map[col.key] = hasPrefVisible ? visibleSet.has(col.key) : !col.hidden_by_default
    }
    return map
}

function resolveInitialOrder(payload: TableInitialPayload): ColumnOrderState {
    const prefOrder = payload.dynamic.preferences.columns.order
    const schemaKeys = payload.schema.columns.map((col) => col.key)

    if (!Array.isArray(prefOrder) || prefOrder.length === 0) {
        return schemaKeys
    }

    const validSet = new Set(schemaKeys)
    const ordered = prefOrder.filter((key) => validSet.has(key))
    for (const key of schemaKeys) {
        if (!ordered.includes(key)) {
            ordered.push(key)
        }
    }
    return ordered
}

function resolveInitialPinning(payload: TableInitialPayload): ColumnPinningState {
    const prefPinned = payload.dynamic.preferences.columns.pinned
    if (prefPinned.left.length > 0 || prefPinned.right.length > 0) {
        return toTanStackPinning(prefPinned)
    }

    const start: string[] = []
    const end: string[] = []
    for (const col of payload.schema.columns) {
        if (col.default_pin === 'left') {
            start.push(col.key)
        } else if (col.default_pin === 'right') {
            end.push(col.key)
        }
    }
    return { start, end }
}

function parseNumericSize(value: string | null | undefined): number | undefined {
    if (!value) {
        return undefined
    }
    const match = /^(\d+(?:\.\d+)?)(?:px)?$/.exec(value.trim())
    if (!match?.[1]) {
        return undefined
    }
    const parsed = Number(match[1])
    return Number.isFinite(parsed) && parsed > 0 ? parsed : undefined
}

function resetFingerprint(state: TableQueryState): string {
    return JSON.stringify({
        per_page: state.per_page,
        sort: state.sort,
        search: state.search,
        filters: state.filters,
        tab: state.tab,
        filter_presets: state.filter_presets,
        group_by: state.group_by,
        view: state.view,
        mode: state.mode,
    })
}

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
    return `${row._version ?? ''}|${JSON.stringify(row.cells)}`
}

function formatFilterChipValue(
    filter: FilterSchema,
    value: FilterValue,
    schema: TableSchema,
    cachedOptions?: readonly FilterOption[],
): string {
    const lookupOptions =
        cachedOptions && cachedOptions.length > 0 ? cachedOptions : (filter.options ?? [])

    if (typeof value === 'boolean') {
        return value
            ? translate(schema, undefined, 'filters.yes')
            : translate(schema, undefined, 'filters.no')
    }

    if (typeof value === 'string' || typeof value === 'number') {
        const strVal = String(value)
        if (filter.type === 'boolean') {
            if (strVal === '1' || strVal === 'true') {
                return translate(schema, undefined, 'filters.yes')
            }
            if (strVal === '0' || strVal === 'false') {
                return translate(schema, undefined, 'filters.no')
            }
        }
        if (filter.type === 'trashed') {
            if (strVal === 'with') {
                return translate(schema, undefined, 'filters.with_trashed')
            }
            if (strVal === 'only') {
                return translate(schema, undefined, 'filters.only_trashed')
            }
        }
        if (filter.type === 'has_relation') {
            if (strVal === 'has') {
                return 'Has relation'
            }
            if (strVal === 'doesnt_have') {
                return 'Without relation'
            }
        }
        const matched = lookupOptions.find((opt) => opt.value === strVal)
        return matched ? matched.label : strVal
    }

    if (Array.isArray(value)) {
        return value
            .map((entry) => {
                const matched = lookupOptions.find((opt) => opt.value === entry)
                return matched ? matched.label : String(entry)
            })
            .join(', ')
    }

    if (value !== null && typeof value === 'object') {
        const obj = value as Record<string, unknown>
        if (typeof obj['preset'] === 'string') {
            return translate(schema, undefined, `filters.presets.${obj['preset']}`)
        }
        if ('from' in obj || 'to' in obj) {
            const from =
                typeof obj['from'] === 'string' && obj['from'] !== ''
                    ? formatDate(obj['from'], {
                          locale: schema.locale,
                          timezone: schema.timezone,
                      })
                    : '…'
            const to =
                typeof obj['to'] === 'string' && obj['to'] !== ''
                    ? formatDate(obj['to'], {
                          locale: schema.locale,
                          timezone: schema.timezone,
                      })
                    : '…'
            return `${from} → ${to}`
        }
        if ('min' in obj || 'max' in obj) {
            const min =
                obj['min'] !== undefined && obj['min'] !== ''
                    ? formatNumber(Number(obj['min']), { locale: schema.locale })
                    : '…'
            const max =
                obj['max'] !== undefined && obj['max'] !== ''
                    ? formatNumber(Number(obj['max']), { locale: schema.locale })
                    : '…'
            return `${min} – ${max}`
        }
        if ('op' in obj && 'count' in obj) {
            const opSymbol = obj['op'] === 'gte' ? '>=' : obj['op'] === 'lte' ? '<=' : '='
            return `${opSymbol} ${String(obj['count'])}`
        }
    }

    return String(value)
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
    const columnVisibility = shallowRef<ColumnVisibilityState>(
        resolveInitialVisibility(initialSnapshot),
    )
    const columnOrder = shallowRef<ColumnOrderState>(resolveInitialOrder(initialSnapshot))
    const columnPinning = shallowRef<ColumnPinningState>(resolveInitialPinning(initialSnapshot))
    const columnSizing = shallowRef<ColumnSizingState>({
        ...(initialSnapshot.dynamic.preferences.columns.widths ?? {}),
    })
    const expanded = shallowRef<ExpandedState>({})
    const rowPinning = shallowRef<RowPinningState>({ top: [], bottom: [] })
    const rowSelection = shallowRef<RowSelectionState>({})

    const activeViewId = shallowRef<string | null>(initialSnapshot.state.view ?? null)
    const localServerViews = shallowRef<readonly SavedViewSchema[] | null>(null)
    const isSavingView = shallowRef(false)
    const viewError = shallowRef<string | null>(null)

    const rowDetailsCache = shallowRef<Record<string, RowDetailPayload>>({})
    const loadingDetailKeys = shallowRef<ReadonlySet<string>>(new Set())
    const detailErrors = shallowRef<Record<string, string>>({})
    const activeDrawerRowKey = shallowRef<string | null>(null)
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
    const isDocumentHidden = shallowRef(
        typeof document !== 'undefined' ? document.hidden : false,
    )
    const activeOverlays = shallowRef<ReadonlySet<string>>(new Set())

    const recentlyUpdatedKeys = shallowRef<ReadonlySet<string>>(new Set())
    const recentlyAddedKeys = shallowRef<ReadonlySet<string>>(new Set())
    const focusedRowKey = shallowRef<string | null>(null)
    const isLinkedEmpty = shallowRef(false)

    let searchTimer: ReturnType<typeof setTimeout> | undefined
    let pollTimer: ReturnType<typeof setInterval> | undefined
    let flashTimer: ReturnType<typeof setTimeout> | undefined
    let hasPublishedLinkSelection = false
    let prevRowSnapshots = new Map<string, string>(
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

    function handleVisibilityChange(): void {
        if (typeof document !== 'undefined') {
            isDocumentHidden.value = document.hidden
        }
    }

    if (typeof document !== 'undefined') {
        document.addEventListener('visibilitychange', handleVisibilityChange)
    }

    onScopeDispose(() => {
        clearPendingSearchTimer()
        clearPollTimer()
        clearFlashTimer()
        if (typeof document !== 'undefined') {
            document.removeEventListener('visibilitychange', handleVisibilityChange)
        }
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

    const httpClient = options.httpClient ?? pluginContext.httpClient ?? createDefaultHttpClient()
    const resolvedTransport = resolveTransport<TableRow<TCells>>({
        optionTransport: options.transport,
        pluginTransport: pluginContext.transport,
        schema: initialSnapshot.schema,
        httpClient,
        staleTime: options.staleTime,
        hasPageEndpoint: initialSnapshot.endpoints.page !== null,
    })

    const schema = computed(() => liveSchema.value)
    const endpoints = computed(() => liveEndpoints.value)
    const transportMode = computed(() => resolvedTransport.mode)
    const readonlyQueryState = computed(() => queryState.value)
    const readonlySearchInput = computed(() => searchInput.value)
    const precognitionEnabled = computed(
        () => options.precognition ?? liveSchema.value.capabilities.precognition,
    )

    const rawConnection = resolvedTransport.connect<TableRow<TCells>>({
        initial: initialSource,
        queryState: readonlyQueryState,
        schema,
        endpoints,
        schemaHash,
        httpClient,
        ...(options.staleTime !== undefined ? { staleTime: options.staleTime } : {}),
        onPayload(payload) {
            if (payload.schema !== null) {
                liveSchema.value = payload.schema
            }
            liveEndpoints.value = payload.endpoints
            schemaHash.value = payload.schema_hash
            localServerViews.value = null
        },
    })

    const connection: TransportConnection<TableRow<TCells>> = {
        ...rawConnection,
        patchRow(rowKey, nextRow) {
            rawConnection.patchRow(rowKey, nextRow)
            if (accumulatedRows.value.some((row) => row._key === rowKey)) {
                accumulatedRows.value = accumulatedRows.value.map((row) =>
                    row._key === rowKey ? nextRow : row,
                )
            }
            prevRowSnapshots.set(rowKey, rowSignature(nextRow))
        },
        insertRow(row, position = 'top') {
            rawConnection.insertRow?.(row, position)
            if (liveSchema.value.pagination_mode === 'load_more') {
                const exists = accumulatedRows.value.some((entry) => entry._key === row._key)
                accumulatedRows.value = exists
                    ? accumulatedRows.value.map((entry) => (entry._key === row._key ? row : entry))
                    : position === 'bottom'
                      ? [...accumulatedRows.value, row]
                      : [row, ...accumulatedRows.value]
            }
            prevRowSnapshots.set(row._key, rowSignature(row))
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
        queryState.value = restored
    })

    watch(
        () => toValue(initialSource),
        (nextInitial) => {
            clearPendingSearchTimer()
            liveSchema.value = nextInitial.schema
            liveEndpoints.value = nextInitial.endpoints
            schemaHash.value = nextInitial.schema_hash
            queryState.value = cloneQueryState(nextInitial.state)
            searchInput.value = nextInitial.state.search
            activeViewId.value = nextInitial.state.view ?? null
            localServerViews.value = null
            prevResetKey = resetFingerprint(nextInitial.state)
            lastAppendedCursor = nextInitial.state.cursor ?? null
            isAppendingLoadMore.value = false
            accumulatedRows.value = nextInitial.data
            prevRowSnapshots = new Map(
                nextInitial.data.map((row) => [row._key, rowSignature(row)]),
            )
        },
    )

    function commitQueryState(patch: Partial<TableQueryState>): void {
        const next: TableQueryState = {
            ...queryState.value,
            ...patch,
        }

        if (JSON.stringify(next) === JSON.stringify(queryState.value)) {
            return
        }

        const nextResetKey = resetFingerprint(next)
        if (nextResetKey !== prevResetKey || next.cursor === null) {
            prevResetKey = nextResetKey
            lastAppendedCursor = null
            if (next.cursor === null) {
                isAppendingLoadMore.value = false
            }
        }

        queryState.value = next

        if (options.syncUrl !== false && resolvedTransport.mode !== 'inertia') {
            urlCoordinator.sync(next, liveSchema.value, {
                historyMode: options.urlHistoryMode ?? 'replace',
            })
        }
    }

    watch(
        () => rawConnection.rows.value,
        (nextRows) => {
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
                const updated = new Set<string>()
                const added = new Set<string>()
                const nextSnapshots = new Map<string, string>()

                for (const row of nextRows) {
                    const sig = rowSignature(row)
                    nextSnapshots.set(row._key, sig)
                    const prevSig = prevRowSnapshots.get(row._key)
                    if (prevSig === undefined) {
                        added.add(row._key)
                    } else if (prevSig !== sig) {
                        updated.add(row._key)
                    }
                }

                prevRowSnapshots = nextSnapshots
                if (updated.size > 0 || added.size > 0) {
                    recentlyUpdatedKeys.value = updated
                    recentlyAddedKeys.value = added
                    clearFlashTimer()
                    flashTimer = setTimeout(() => {
                        recentlyUpdatedKeys.value = new Set()
                        recentlyAddedKeys.value = new Set()
                        flashTimer = undefined
                    }, 2000)
                }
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

    const rows = computed<readonly TableRow<TCells>[]>(() => {
        if (isLinkedEmpty.value) {
            return []
        }
        return liveSchema.value.pagination_mode === 'load_more'
            ? accumulatedRows.value
            : rawConnection.rows.value
    })
    const dynamic = rawConnection.dynamic
    const meta = rawConnection.meta
    const summaries = rawConnection.summaries
    const isFetching = rawConnection.isFetching
    const isPlaceholderData = rawConnection.isPlaceholderData
    const isError = rawConnection.isError
    const error = rawConnection.error
    const debug = rawConnection.debug

    const clientPrefs = useClientPreferences({
        schema,
        dynamic,
        endpoints,
        transport: resolvedTransport,
        ...(options.storagePrefix !== undefined ? { storagePrefix: options.storagePrefix } : {}),
        ...(options.cookieMirrorPreferences !== undefined
            ? { cookieMirrorPreferences: options.cookieMirrorPreferences }
            : {}),
        columnVisibility,
        columnOrder,
        columnPinning,
        columnSizing,
        density,
        wrapMode,
        perPage: computed(() => queryState.value.per_page),
        onPerPageChange: (size) => setPerPage(size),
    })

    async function fetchRowDetailsInternal(
        rowKey: string,
        force = false,
        silent = false,
    ): Promise<void> {
        const template = liveEndpoints.value.row_details
        if (!template || rowKey === '') {
            return
        }

        const existingRow = rows.value.find((row) => row._key === rowKey)
        const cached = rowDetailsCache.value[rowKey]
        if (!force && cached !== undefined) {
            const rowVer = existingRow?._version ?? null
            if (rowVer === null || cached.version === undefined || cached.version === rowVer) {
                return
            }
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
            const detail = await resolvedTransport.fetchRowDetails(url, controller.signal)
            if (detailControllers.get(rowKey) !== controller) {
                return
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
                    [rowKey]: err instanceof Error ? err.message : String(err),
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
        onError: options.onError,
    })

    const interactions = useComponentInteractions<TCells>({
        schema,
        endpoints,
        rows,
        transport: resolvedTransport,
        connection,
        precognitionEnabled,
        onUndoToken: tableActions.registerUndoToast,
        onInteractionResult: options.onInteractionResult,
        onInteractionError: options.onInteractionError,
    })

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
        onError: options.onError,
    })

    const tableImport = useTableImport({
        schema,
        endpoints,
        transport: resolvedTransport,
        httpClient,
        onCompleted: async () => {
            await connection.refresh({ forceWriteConnection: true })
        },
        onError: options.onError,
    })

    watch(error, (nextErr) => {
        if (nextErr) {
            options.onError?.(nextErr)
        }
    })

    const columnHelper = createColumnHelper<ServerTableFeatures, TableRow<TCells>>()

    const tableColumns = computed<
        readonly ColumnDef<ServerTableFeatures, TableRow<TCells>, unknown>[]
    >(() => {
        const currentSchema = liveSchema.value
        const leafMap = new Map<
            string,
            ColumnDef<ServerTableFeatures, TableRow<TCells>, unknown>
        >()

        for (const col of currentSchema.columns) {
            const widthPx = parseNumericSize(col.width)
            const minWidthPx = parseNumericSize(col.min_width)
            const maxWidthPx = parseNumericSize(col.max_width)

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
                    ...(widthPx !== undefined ? { size: widthPx } : {}),
                    ...(minWidthPx !== undefined ? { minSize: minWidthPx } : {}),
                    ...(maxWidthPx !== undefined ? { maxSize: maxWidthPx } : {}),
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
        pageIndex: Math.max(0, queryState.value.page - 1),
        pageSize: queryState.value.per_page,
    }))

    const sortingState = computed<SortingState>(() =>
        queryState.value.sort.map((clause) => ({
            id: clause.column,
            desc: clause.direction === 'desc',
        })),
    )

    const columnFiltersState = computed<ColumnFiltersState>(() =>
        Object.entries(queryState.value.filters)
            .filter(([, val]) => !isEmptyFilterValue(val))
            .map(([id, value]) => ({ id, value })),
    )

    const pageCount = computed<number>(() => {
        const currentMeta = meta.value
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
        () => new Set(liveSchema.value.columns.filter((col) => col.sortable).map((col) => col.key)),
    )

    const table = useTable<ServerTableFeatures, TableRow<TCells>>({
        features: serverTableFeatures,
        columns: tableColumns,
        data: rows,
        getRowId: (row) => row._key,
        manualPagination: true,
        manualSorting: true,
        manualFiltering: true,
        manualExpanding: true,
        enableMultiSort: computed(() => liveSchema.value.capabilities.multi_sort),
        maxMultiSortColCount: computed(() => liveSchema.value.capabilities.max_sort_columns),
        enableSortingRemoval: true,
        enableColumnPinning: computed(() => liveSchema.value.capabilities.column_pinning),
        enableColumnResizing: computed(() => liveSchema.value.capabilities.column_resizing),
        columnResizeMode: 'onChange',
        enableRowSelection: (row) => tableActions.isRowSelectable(row.original),
        columnResizeDirection: computed<ColumnResizeDirection>(() => liveSchema.value.dir),
        pageCount,
        rowCount,
        state: computed(() => ({
            pagination: paginationState.value,
            sorting: sortingState.value,
            columnFilters: columnFiltersState.value,
            globalFilter: queryState.value.search,
            columnVisibility: columnVisibility.value,
            columnOrder: columnOrder.value,
            columnPinning: columnPinning.value,
            columnSizing: columnSizing.value,
            expanded: expanded.value,
            rowPinning: rowPinning.value,
            rowSelection: rowSelection.value,
        })),
        onPaginationChange: (updater) => {
            const next = functionalUpdate(updater, paginationState.value)
            const allowedPerPage = liveSchema.value.per_page_options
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
            const next = functionalUpdate(updater, searchInput.value)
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

    function setTab(tabKey: string | null): void {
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
                patch.mode = matchedTab.defaults.view_mode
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
        clearPendingSearchTimer()
        searchInput.value = ''
        activeViewId.value = null
        const defaultTab = liveSchema.value.tabs[0]?.key ?? null
        commitQueryState({
            page: 1,
            cursor: null,
            per_page: liveSchema.value.default_per_page,
            sort: liveSchema.value.default_sort.map((clause) => ({ ...clause })),
            search: '',
            filters: {},
            filter_presets: [],
            tab: defaultTab,
            group_by: null,
            view: null,
        })
    }

    function toggleSort(columnKey: string, multi?: boolean): void {
        const column = table.getColumn(columnKey)
        if (!column || !column.getCanSort()) {
            return
        }

        const allowMulti = Boolean(multi && liveSchema.value.capabilities.multi_sort)
        column.toggleSorting(undefined, allowMulti)
    }

    function setPage(page: number): void {
        const safePage = Math.max(1, Math.floor(page))
        commitQueryState({
            page: safePage,
            cursor: null,
        })
    }

    function setCursor(cursor: string | null): void {
        commitQueryState({
            page: 1,
            cursor,
        })
    }

    function nextPage(): void {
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
        const currentMeta = meta.value
        if (currentMeta.mode === 'cursor' || currentMeta.mode === 'load_more') {
            setCursor(null)
            return
        }

        setPage(1)
    }

    function lastPage(): void {
        const currentMeta = meta.value
        if (currentMeta.mode === 'offset' && currentMeta.last_page >= 1) {
            setPage(currentMeta.last_page)
        }
    }

    function setPerPage(size: number): void {
        const allowed = liveSchema.value.per_page_options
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
            liveSchema.value.pagination_mode === 'load_more' &&
            meta.value.has_more &&
            (meta.value.next_cursor ?? null) !== null,
    )
    const isLoadingMore = computed<boolean>(
        () => isAppendingLoadMore.value && isFetching.value,
    )

    async function loadMore(): Promise<void> {
        if (!canLoadMore.value || isLoadingMore.value) {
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

        connection.prefetchPage?.(nextState)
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
        columnOrder.value = [...keys]
    }

    function pinColumn(key: string, position: PinPosition | false): void {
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

    function autoFitColumn(columnKey: string, widthPx?: number): void {
        const col = liveSchema.value.columns.find((entry) => entry.key === columnKey)
        if (!col) {
            return
        }
        const minPx = parseNumericSize(col.min_width) ?? 80
        const maxPx = parseNumericSize(col.max_width) ?? 480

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
        const schemaSet = new Set(schemaKeys)
        const nextOrder = columnSet.columns.filter((key) => schemaSet.has(key))
        for (const key of schemaKeys) {
            if (!nextOrder.includes(key)) {
                nextOrder.push(key)
            }
        }

        columnVisibility.value = nextVisibility
        columnOrder.value = nextOrder
    }

    const views = computed<readonly SavedViewSchema[]>(() => {
        const serverViews = localServerViews.value ?? dynamic.value.views
        if (liveSchema.value.preference_driver !== 'client') {
            return serverViews
        }
        const presets = serverViews.filter((v) => v.is_preset)
        return [...presets, ...clientPrefs.clientViews.value]
    })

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
        }
    }

    function applyView(viewId: string | null): void {
        if (viewId === null) {
            activeViewId.value = null
            commitQueryState({ view: null, page: 1, cursor: null })
            return
        }

        const view = views.value.find((entry) => entry.id === viewId)
        if (!view) {
            return
        }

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

        commitQueryState({
            view: view.id,
            page: 1,
            cursor: null,
            search: nextSearch,
            filters: vs.filters ? cleanFilterMap(vs.filters) : {},
            sort: Array.isArray(vs.sort)
                ? vs.sort.map((clause) => ({ ...clause }))
                : liveSchema.value.default_sort.map((clause) => ({ ...clause })),
            ...(vs.per_page !== undefined ? { per_page: vs.per_page } : {}),
            ...(vs.tab !== undefined ? { tab: vs.tab } : {}),
            ...(vs.filter_presets !== undefined
                ? { filter_presets: [...vs.filter_presets] }
                : {}),
            ...(vs.group_by !== undefined ? { group_by: vs.group_by } : {}),
            ...(vs.mode !== undefined ? { mode: vs.mode } : {}),
        })
    }

    async function saveView(input: SaveViewInput): Promise<SavedViewSchema | null> {
        const driver = liveSchema.value.preference_driver
        if (!liveSchema.value.capabilities.saved_views || driver === 'null') {
            return null
        }

        viewError.value = null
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
            viewError.value = err instanceof Error ? err.message : String(err)
            options.onError?.(err instanceof Error ? err : new Error(viewError.value))
            return null
        } finally {
            isSavingView.value = false
        }
    }

    async function updateView(
        viewId: string,
        input: UpdateViewInput,
    ): Promise<SavedViewSchema | null> {
        const existing = views.value.find((v) => v.id === viewId)
        if (!existing || existing.is_preset || !existing.can_edit) {
            return null
        }

        viewError.value = null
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
            viewError.value = err instanceof Error ? err.message : String(err)
            options.onError?.(err instanceof Error ? err : new Error(viewError.value))
            return null
        } finally {
            isSavingView.value = false
        }
    }

    async function deleteView(viewId: string): Promise<boolean> {
        const existing = views.value.find((v) => v.id === viewId)
        if (!existing || existing.is_preset || !existing.can_edit) {
            return false
        }

        viewError.value = null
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
            viewError.value = err instanceof Error ? err.message : String(err)
            options.onError?.(err instanceof Error ? err : new Error(viewError.value))
            return false
        } finally {
            isSavingView.value = false
        }
    }

    async function duplicateView(viewId: string, name?: string): Promise<SavedViewSchema | null> {
        const source = views.value.find((v) => v.id === viewId)
        if (!source || !liveSchema.value.capabilities.saved_views) {
            return null
        }

        viewError.value = null
        const driver = liveSchema.value.preference_driver

        if (driver === 'client') {
            const copyName = name?.trim() || `${source.name} (Copy)`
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
                state: { ...source.state },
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
            viewError.value = err instanceof Error ? err.message : String(err)
            options.onError?.(err instanceof Error ? err : new Error(viewError.value))
            return null
        } finally {
            isSavingView.value = false
        }
    }

    async function createShareableSnapshot(): Promise<CreateSnapshotResponse | null> {
        const setEndpoint = liveEndpoints.value.set
        if (!liveSchema.value.capabilities.shareable_snapshots || !setEndpoint) {
            return null
        }

        viewError.value = null
        try {
            const response = await resolvedTransport.mutateSet<CreateSnapshotResponse>(
                setEndpoint,
                {
                    operation: 'create_snapshot',
                    state: cloneQueryState(queryState.value),
                },
                { idempotencyKey: generateIdempotencyKey() },
            )
            const safeUrl = sanitizeSafeUrl(response.url)
            if (
                safeUrl &&
                typeof navigator !== 'undefined' &&
                navigator.clipboard &&
                typeof navigator.clipboard.writeText === 'function'
            ) {
                try {
                    await navigator.clipboard.writeText(safeUrl)
                } catch {
                    // Ignore clipboard permission denials cleanly.
                }
            }
            return response
        } catch (err) {
            viewError.value = err instanceof Error ? err.message : String(err)
            options.onError?.(err instanceof Error ? err : new Error(viewError.value))
            return null
        }
    }

    const linkedSourceState = computed(() => {
        const linkedFrom = liveSchema.value.linked_from
        if (!linkedFrom) {
            return null
        }
        return tableLinkBus.getSelection(linkedFrom.source_table).value
    })

    watch(
        () => [liveSchema.value.linked_from, linkedSourceState.value] as const,
        ([linkedFrom, sourceSelection]) => {
            if (!linkedFrom) {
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
        ([selectedRows, focusedKey]) => {
            const tableName = liveSchema.value.name
            if (selectedRows.length > 0 && selectedRows[0]) {
                tableLinkBus.publish(tableName, selectedRows[0])
                hasPublishedLinkSelection = true
                return
            }
            if (focusedKey !== null) {
                const focused = rows.value.find((row) => row._key === focusedKey) ?? null
                if (focused) {
                    tableLinkBus.publish(tableName, focused)
                    hasPublishedLinkSelection = true
                    return
                }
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

    async function toggleRowExpanded(rowKey: string): Promise<void> {
        const currentExpanded = expanded.value === true ? {} : { ...expanded.value }
        const willExpand = currentExpanded[rowKey] !== true

        if (!willExpand) {
            delete currentExpanded[rowKey]
            expanded.value = currentExpanded
            return
        }

        const allowMultiple = liveSchema.value.row_component?.allow_multiple !== false
        expanded.value = allowMultiple
            ? { ...currentExpanded, [rowKey]: true }
            : { [rowKey]: true }

        if (liveEndpoints.value.row_details) {
            await fetchRowDetailsInternal(rowKey, false, false)
        }
    }

    function collapseAll(): void {
        expanded.value = {}
    }

    async function openRowDrawer(rowKey: string): Promise<void> {
        activeDrawerRowKey.value = rowKey
        if (liveEndpoints.value.row_details) {
            await fetchRowDetailsInternal(rowKey, false, false)
        }
    }

    function closeRowDrawer(): void {
        activeDrawerRowKey.value = null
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
        const template = liveEndpoints.value.row_details
        if (!template || rowDetailsCache.value[rowKey] !== undefined) {
            return
        }
        const url = buildRowDetailsUrl(template, rowKey)
        if (resolvedTransport.prefetchRowDetails) {
            resolvedTransport.prefetchRowDetails(url)
            return
        }
        void fetchRowDetailsInternal(rowKey, false, true)
    }

    async function retryRowDetails(rowKey: string): Promise<void> {
        await fetchRowDetailsInternal(rowKey, true, false)
    }

    async function fetchFilterOptions(
        filterKey: string,
        params: { q?: string | undefined; page?: number | undefined } = {},
    ): Promise<FilterOptionsResponse> {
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
                    [filterKey]: err instanceof Error ? err.message : String(err),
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
            manualPollingPaused.value ||
            isDocumentHidden.value ||
            interactions.busyCells.value.size > 0 ||
            interactions.pendingInteractionConfirm.value !== null ||
            tableActions.pendingActionDialog.value !== null ||
            tableActions.managedModal.value !== null ||
            activeDrawerRowKey.value !== null ||
            activeOverlays.value.size > 0,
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

    function setFocusedRow(rowKey: string | null): void {
        focusedRowKey.value = rowKey
    }

    function handleTableKeydown(
        event: KeyboardEvent,
        navOptions?: { focusSearch?: () => void },
    ): void {
        if (!liveSchema.value.capabilities.keyboard_navigation) {
            return
        }

        const target = event.target
        if (
            target instanceof HTMLElement &&
            (target.tagName === 'INPUT' ||
                target.tagName === 'TEXTAREA' ||
                target.tagName === 'SELECT' ||
                target.isContentEditable)
        ) {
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

        if (
            tableActions.pendingActionDialog.value !== null ||
            tableActions.managedModal.value !== null ||
            interactions.pendingInteractionConfirm.value !== null ||
            activeDrawerRowKey.value !== null ||
            activeOverlays.value.size > 0
        ) {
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

        if (event.key === 'Escape') {
            focusedRowKey.value = null
            return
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

        const activeRow =
            focusedRowKey.value !== null
                ? currentRows.find((row) => row._key === focusedRowKey.value)
                : undefined
        if (!activeRow) {
            return
        }

        if (event.key === ' ' || event.key === 'x') {
            if (
                liveSchema.value.capabilities.row_selection ||
                liveSchema.value.selection.enabled
            ) {
                event.preventDefault()
                tableActions.toggleRowSelection(activeRow)
            }
            return
        }

        if (event.key === 'Enter') {
            event.preventDefault()
            if (
                (liveSchema.value.capabilities.row_expanding ||
                    liveSchema.value.row_component !== null) &&
                activeRow._expandable !== false
            ) {
                if (liveSchema.value.row_component?.presentation === 'slide_over') {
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

    const activeTab = computed<string | null>(() => queryState.value.tab)

    const hasActiveFilters = computed<boolean>(() => {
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

    function resolveCellComponent(column: ColumnSchema): Component {
        return resolveRegisteredCellComponent(
            column.component.name,
            options.components,
            pluginContext.components,
        )
    }

    async function retry(): Promise<void> {
        await connection.refresh()
    }

    return {
        table,
        schema,
        dynamic,
        rows,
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
        pinColumn,
        setDensity,
        setWrapMode,
        autoFitColumn,
        savePreferences: clientPrefs.savePreferences,
        resetPreferences: async () => {
            await clientPrefs.resetPreferences()
            const defaults = buildSchemaDefaultColumnState(liveSchema.value)
            wrapMode.value = defaults.wrapMode
        },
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
        startExport: tableExport.startExport,
        cancelExportPolling: tableExport.cancelExportPolling,
        resetExport: tableExport.resetExport,
        downloadReadyExport: tableExport.downloadReadyExport,
        importState: tableImport.importState,
        downloadImportTemplate: tableImport.downloadImportTemplate,
        uploadImportPreview: tableImport.uploadImportPreview,
        setImportMapping: tableImport.setImportMapping,
        downloadImportErrorReport: tableImport.downloadImportErrorReport,
        commitImport: tableImport.commitImport,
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
        invokeCellInteraction: interactions.invokeCellInteraction,
        validateCellInteraction: interactions.validateCellInteraction,
        invokeBatchCellInteractions: interactions.invokeBatchCellInteractions,
        busyCells: interactions.busyCells,
        cellErrors: interactions.cellErrors,
        clearCellError: interactions.clearCellError,
        pendingInteractionConfirm: interactions.pendingInteractionConfirm,
        confirmPendingInteraction: interactions.confirmPendingInteraction,
        cancelPendingInteraction: interactions.cancelPendingInteraction,
        selectedKeys: tableActions.selectedKeys,
        selectedCount: tableActions.selectedCount,
        selectedRowsOnPage: tableActions.selectedRowsOnPage,
        selectAllMatching: tableActions.selectAllMatching,
        excludedKeys: tableActions.excludedKeys,
        activeSelectionCohort: tableActions.activeSelectionCohort,
        selectedTotals: tableActions.selectedTotals,
        isLoadingSelectionSummary: tableActions.isLoadingSelectionSummary,
        isRowSelected: tableActions.isRowSelected,
        isRowSelectable: tableActions.isRowSelectable,
        getRowDisabledReason: tableActions.getRowDisabledReason,
        toggleRowSelection: tableActions.toggleRowSelection,
        isAllOnPageSelected: tableActions.isAllOnPageSelected,
        isSomeOnPageSelected: tableActions.isSomeOnPageSelected,
        toggleSelectAllOnPage: tableActions.toggleSelectAllOnPage,
        enableSelectAllMatching: tableActions.enableSelectAllMatching,
        clearSelection: tableActions.clearSelection,
        canRunBulkAction: tableActions.canRunBulkAction,
        getBulkActionDisabledReason: tableActions.getBulkActionDisabledReason,
        triggerAction: tableActions.triggerAction,
        pendingActionDialog: tableActions.pendingActionDialog,
        actionModalValues: tableActions.actionModalValues,
        actionModalCheckedFields: tableActions.actionModalCheckedFields,
        actionModalErrors: tableActions.actionModalErrors,
        isSubmittingAction: tableActions.isSubmittingAction,
        isLoadingActionProps: tableActions.isLoadingActionProps,
        selectionDrift: tableActions.selectionDrift,
        submitActionDialog: tableActions.submitActionDialog,
        validateActionField: tableActions.validateActionField,
        closeActionDialog: tableActions.closeActionDialog,
        managedModal: tableActions.managedModal,
        closeManagedModal: tableActions.closeManagedModal,
        bulkActionBatch: tableActions.bulkActionBatch,
        dismissBulkActionBatch: tableActions.dismissBulkActionBatch,
        undoToasts: tableActions.undoToasts,
        executeUndo: tableActions.executeUndo,
        dismissUndo: tableActions.dismissUndo,
        quickCreateValues: tableActions.quickCreateValues,
        quickCreateErrors: tableActions.quickCreateErrors,
        isCreatingRow: tableActions.isCreatingRow,
        validateQuickCreateField: tableActions.validateQuickCreateField,
        submitQuickCreate: tableActions.submitQuickCreate,
        resetQuickCreate: tableActions.resetQuickCreate,
    }
}

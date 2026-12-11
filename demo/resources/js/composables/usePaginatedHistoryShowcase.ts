import { router } from '@inertiajs/vue3'
import { VUE_QUERY_CLIENT, useQueryClient, type QueryClient } from '@tanstack/vue-query'
import {
    formatQueryString,
    parseUrlQueryState,
    serializeUrlQueryParams,
    type PaginationMeta,
    type TableInitialPayload,
    type TableQueryState,
    type TableRow,
    type TableSchema,
    type TableTransport,
    type UseServerTableReturn,
} from '@tabula'
import {
    computed,
    inject,
    onBeforeUnmount,
    onMounted,
    onScopeDispose,
    ref,
    shallowRef,
    watch,
} from 'vue'
import type { DemoPaginatedPagesMode, TabulaCellRecord } from '@/types/demo'
import type { PaginatedPagesOrdersTableCells } from '@/types/tabula'

export type PaginatedPagesCells = TabulaCellRecord<PaginatedPagesOrdersTableCells>
export type HistoryTrailSource = 'initial' | 'push' | 'replace' | 'popstate'

export interface HistoryTrailEntry {
    id: number
    page: number
    url: string
    source: HistoryTrailSource
}

interface PersistedTableSelectionState {
    modeKey: string
    selectedRows: Record<string, TableRow<PaginatedPagesCells>>
    pinnedTop: TableRow<PaginatedPagesCells>[]
    pinnedBottom: TableRow<PaginatedPagesCells>[]
}

interface PaginatedPagesSessionState {
    modeKey: string
    nextTrailId: number
    trail: HistoryTrailEntry[]
    tableState: PersistedTableSelectionState | null
    payloadCache: Map<string, TableInitialPayload<PaginatedPagesCells>>
}

const MAX_HISTORY_TRAIL_ENTRIES = 20
const MAX_PAYLOAD_CACHE_ENTRIES = 30

let sessionState: PaginatedPagesSessionState | null = null
let pendingHistoryRestore = false
let globalPopstateAttached = false

function ensureGlobalPopstateListener(): void {
    if (typeof window === 'undefined' || globalPopstateAttached) {
        return
    }
    window.addEventListener('popstate', () => {
        if (sessionState !== null) {
            pendingHistoryRestore = true
        }
    })
    globalPopstateAttached = true
}

export function resetPaginatedPagesShowcaseState(): void {
    sessionState = null
    pendingHistoryRestore = false
}

function cloneTableQueryState(state: TableQueryState): TableQueryState {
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
        ...(state.date_start !== undefined ? { date_start: state.date_start } : {}),
        ...(state.date_end !== undefined ? { date_end: state.date_end } : {}),
        ...(state.date_period !== undefined ? { date_period: state.date_period } : {}),
    }
}

function computeCanonicalQueryString(state: TableQueryState, schema: TableSchema): string {
    return formatQueryString(serializeUrlQueryParams(state, schema, ''))
}

export interface UsePaginatedHistoryShowcaseOptions {
    paginatedPagesTable: () => TableInitialPayload<PaginatedPagesCells>
    showcaseMode: () => DemoPaginatedPagesMode
    pageNumber: () => number
    transport: () => TableTransport<TableRow<PaginatedPagesCells>> | undefined
}

export function usePaginatedHistoryShowcase(options: UsePaginatedHistoryShowcaseOptions) {
    ensureGlobalPopstateListener()

    const queryClient: QueryClient | null =
        inject<QueryClient | null>(VUE_QUERY_CLIENT, null) !== null ? useQueryClient() : null

    const isSwitchingMode = shallowRef(false)
    const copiedPageUrl = shallowRef(false)

    function readWindowLocationUrl(): string {
        if (typeof window === 'undefined') {
            return options.paginatedPagesTable().endpoints.page ?? '/demo/paginated-pages'
        }
        return `${window.location.pathname}${window.location.search}`
    }

    function deriveUrlFromQueryState(state: TableQueryState, schema: TableSchema): string {
        const currentSearch = typeof window !== 'undefined' ? window.location.search : ''
        const basePath =
            typeof window !== 'undefined'
                ? window.location.pathname
                : (options.paginatedPagesTable().endpoints.page ?? '/demo/paginated-pages')
        const queryString = formatQueryString(serializeUrlQueryParams(state, schema, currentSearch))
        return queryString !== '' ? `${basePath}?${queryString}` : basePath
    }

    function isTanStackQueryMode(): boolean {
        const t = options.transport() ?? options.showcaseMode().transport
        if (typeof t === 'string') {
            return t === 'tanstack-query'
        }
        return t.mode === 'tanstack-query'
    }

    const initialPayload = options.paginatedPagesTable()
    const initialShowcaseMode = options.showcaseMode()
    const currentModeKey = `${initialShowcaseMode.url_history_mode}:${initialShowcaseMode.transport}`
    const shouldRestoreSession = pendingHistoryRestore && sessionState !== null
    pendingHistoryRestore = false

    if (!shouldRestoreSession || sessionState === null) {
        sessionState = {
            modeKey: currentModeKey,
            nextTrailId: 1,
            trail: [],
            tableState: null,
            payloadCache: new Map(),
        }
    }

    const activeSessionState: PaginatedPagesSessionState = sessionState

    function cachePayloadSnapshot(payload: TableInitialPayload<PaginatedPagesCells>): void {
        const key = computeCanonicalQueryString(payload.state, payload.schema)
        if (activeSessionState.payloadCache.has(key)) {
            activeSessionState.payloadCache.delete(key)
        }
        activeSessionState.payloadCache.set(key, payload)
        while (activeSessionState.payloadCache.size > MAX_PAYLOAD_CACHE_ENTRIES) {
            const oldestKey = activeSessionState.payloadCache.keys().next().value
            if (oldestKey !== undefined) {
                activeSessionState.payloadCache.delete(oldestKey)
            }
        }
    }

    const currentWindowSearch = typeof window !== 'undefined' ? window.location.search : ''
    const initialUrlQueryState = parseUrlQueryState(
        currentWindowSearch,
        initialPayload.schema,
        initialPayload.state,
    )
    const initialCanonicalUrlKey = computeCanonicalQueryString(
        initialUrlQueryState,
        initialPayload.schema,
    )

    let restoredPayload: TableInitialPayload<PaginatedPagesCells> | null = null
    if (shouldRestoreSession && isTanStackQueryMode()) {
        const candidate = activeSessionState.payloadCache.get(initialCanonicalUrlKey)
        if (
            candidate &&
            candidate.schema.url_history_mode === initialShowcaseMode.url_history_mode &&
            candidate.schema.transport === initialShowcaseMode.transport
        ) {
            restoredPayload = candidate
        }
    }

    cachePayloadSnapshot(initialPayload)

    const initialPayloadOverride = shallowRef<TableInitialPayload<PaginatedPagesCells> | null>(
        restoredPayload,
    )
    const effectiveInitialPayload = computed<TableInitialPayload<PaginatedPagesCells>>(
        () => initialPayloadOverride.value ?? options.paginatedPagesTable(),
    )

    const resolvedInitial = effectiveInitialPayload.value
    const latestMeta = shallowRef<PaginationMeta>(resolvedInitial.meta)
    const latestQueryState = shallowRef<TableQueryState>(resolvedInitial.state)
    const needsUrlSyncOnMount =
        shouldRestoreSession && isTanStackQueryMode() && restoredPayload === null
    const urlDiffersFromInitial =
        needsUrlSyncOnMount && initialUrlQueryState.page !== resolvedInitial.state.page

    const popstatePageOverride = shallowRef<number | null>(
        urlDiffersFromInitial ? initialUrlQueryState.page : null,
    )
    const pendingClientPage = shallowRef<number | null>(null)

    let lastRecordedWindowUrl = readWindowLocationUrl()
    let lastDerivedQueryString = computeCanonicalQueryString(
        resolvedInitial.state,
        resolvedInitial.schema,
    )
    let copyTimer: ReturnType<typeof setTimeout> | undefined
    let removeNavigateListener: (() => void) | null = null
    let pendingTableRestore: PersistedTableSelectionState | null =
        shouldRestoreSession && activeSessionState.tableState?.modeKey === currentModeKey
            ? activeSessionState.tableState
            : null
    let canPersistTableSelection = false

    const liveUrl = shallowRef<string>(lastRecordedWindowUrl)
    const initialPageNumber =
        urlDiffersFromInitial
            ? initialUrlQueryState.page
            : (resolvedInitial.meta.current_page ??
              resolvedInitial.state.page ??
              options.pageNumber() ??
              1)

    if (!shouldRestoreSession || activeSessionState.trail.length === 0) {
        activeSessionState.trail = [
            {
                id: activeSessionState.nextTrailId++,
                page: initialPageNumber,
                url: lastRecordedWindowUrl,
                source: 'initial',
            },
        ]
    }

    const historyTrail = ref<HistoryTrailEntry[]>([...activeSessionState.trail])

    const activeSchema = computed(() => options.paginatedPagesTable().schema)
    const activeTransport = computed(() => options.transport() ?? options.showcaseMode().transport)

    // Keep DataTable mounted across page changes so pinned and selected rows stay visible.
    const tableInstanceKey = computed(
        () => `${options.showcaseMode().url_history_mode}:${options.showcaseMode().transport}`,
    )

    const activePageNumber = computed<number>(() => {
        if (popstatePageOverride.value !== null) {
            return popstatePageOverride.value
        }
        if (pendingClientPage.value !== null) {
            return pendingClientPage.value
        }
        return (
            latestMeta.value.current_page ??
            latestQueryState.value.page ??
            options.pageNumber() ??
            1
        )
    })

    const totalPages = computed<number>(() => {
        const meta = latestMeta.value
        if (meta.mode === 'offset') {
            return Math.max(1, meta.last_page)
        }
        return Math.max(1, activePageNumber.value)
    })

    const documentTitle = computed(
        () => `Page ${activePageNumber.value} — Paginated Pages — Tabula Showcase`,
    )

    const historyModePillLabel = computed(() =>
        options.showcaseMode().url_history_mode === 'push'
            ? 'paginateAsPages(true) · push'
            : 'paginateAsPages(false) · replace',
    )

    const transportPillLabel = computed(() =>
        options.showcaseMode().transport === 'inertia' ? 'Inertia' : 'TanStack Query',
    )

    const basePagePath = computed(
        () => options.paginatedPagesTable().endpoints.page ?? '/demo/paginated-pages',
    )

    const fullCopyUrl = computed(() => {
        if (
            typeof window !== 'undefined' &&
            window.location.origin &&
            window.location.origin !== 'null'
        ) {
            return `${window.location.origin}${liveUrl.value}`
        }
        return liveUrl.value
    })

    watch(
        documentTitle,
        (nextTitle) => {
            if (typeof document !== 'undefined') {
                document.title = nextTitle
            }
        },
        { immediate: true },
    )

    function recordTrailEntry(page: number, url: string, source: HistoryTrailSource): void {
        const entries = historyTrail.value
        const latest = entries[entries.length - 1]

        if (source === 'popstate') {
            if (latest && latest.url === url && latest.source === 'popstate') {
                return
            }
        } else if (latest && latest.url === url && latest.page === page) {
            return
        }

        const updated = [
            ...entries,
            {
                id: activeSessionState.nextTrailId++,
                page,
                url,
                source,
            },
        ]

        const bounded =
            updated.length > MAX_HISTORY_TRAIL_ENTRIES
                ? updated.slice(-MAX_HISTORY_TRAIL_ENTRIES)
                : updated
        historyTrail.value = bounded
        activeSessionState.trail = bounded
    }

    function captureTableSelectionState(
        table: UseServerTableReturn<PaginatedPagesCells>,
    ): PersistedTableSelectionState {
        const rowsByKey = new Map<string, TableRow<PaginatedPagesCells>>()
        for (const row of table.rows.value) {
            rowsByKey.set(row._key, row)
        }

        const resolveRow = (key: string): TableRow<PaginatedPagesCells> | undefined =>
            table.selectedRowCache.value[key] ?? table.pinnedRowCache.value[key] ?? rowsByKey.get(key)

        const selectedRows: Record<string, TableRow<PaginatedPagesCells>> = {}
        for (const [key, isSelected] of Object.entries(table.rowSelection.value)) {
            if (isSelected === true) {
                const row = resolveRow(key)
                if (row) {
                    selectedRows[key] = row
                }
            }
        }

        const pinnedTop: TableRow<PaginatedPagesCells>[] = []
        for (const key of table.rowPinning.value.top) {
            const row = resolveRow(key)
            if (row) {
                pinnedTop.push(row)
            }
        }

        const pinnedBottom: TableRow<PaginatedPagesCells>[] = []
        for (const key of table.rowPinning.value.bottom) {
            const row = resolveRow(key)
            if (row) {
                pinnedBottom.push(row)
            }
        }

        return {
            modeKey: tableInstanceKey.value,
            selectedRows,
            pinnedTop,
            pinnedBottom,
        }
    }

    function restoreTableSelectionState(
        table: UseServerTableReturn<PaginatedPagesCells>,
        saved: PersistedTableSelectionState,
    ): void {
        const selectedEntries = Object.entries(saved.selectedRows)
        const selectedKeySet = new Set(selectedEntries.map(([key]) => key))

        for (const [, row] of selectedEntries) {
            if (!table.isRowSelected(row)) {
                table.toggleRowSelection(row, true)
            }
        }

        const restorePinnedList = (
            rowsList: readonly TableRow<PaginatedPagesCells>[],
            position: 'top' | 'bottom',
        ): void => {
            for (const row of rowsList) {
                const onCurrentPage = table.rows.value.some((entry) => entry._key === row._key)
                if (onCurrentPage || selectedKeySet.has(row._key)) {
                    table.pinRow(row._key, position)
                    continue
                }

                // Temporarily seed selectedRowCache so pinRow can cache off-page rows on remount.
                if (table.isRowSelectable(row)) {
                    table.toggleRowSelection(row, true)
                    table.pinRow(row._key, position)
                    table.toggleRowSelection(row, false)
                }
            }
        }

        restorePinnedList(saved.pinnedTop, 'top')
        restorePinnedList(saved.pinnedBottom, 'bottom')
    }

    function syncTableToUrlState(
        table: UseServerTableReturn<PaginatedPagesCells>,
        urlState: TableQueryState,
    ): void {
        if (table.queryState.value.per_page !== urlState.per_page) {
            table.setPerPage(urlState.per_page)
        }

        const currentFilters = JSON.stringify(table.queryState.value.filters)
        const targetFilters = JSON.stringify(urlState.filters)
        if (currentFilters !== targetFilters) {
            table.clearAllFilters()
            for (const [key, value] of Object.entries(urlState.filters)) {
                table.setFilter(key, value)
            }
        }

        if (table.queryState.value.page !== urlState.page) {
            table.setPage(urlState.page)
        }
    }

    function handleTableReady(table: UseServerTableReturn<PaginatedPagesCells>): void {
        canPersistTableSelection = false

        if (pendingTableRestore !== null && pendingTableRestore.modeKey === tableInstanceKey.value) {
            restoreTableSelectionState(table, pendingTableRestore)
        }
        pendingTableRestore = null

        if (needsUrlSyncOnMount && typeof window !== 'undefined') {
            const parsedFromUrl = parseUrlQueryState(
                window.location.search,
                table.schema.value,
                table.queryState.value,
            )
            const urlCanonical = computeCanonicalQueryString(parsedFromUrl, table.schema.value)
            const tableCanonical = computeCanonicalQueryString(
                table.queryState.value,
                table.schema.value,
            )
            if (urlCanonical !== tableCanonical) {
                syncTableToUrlState(table, parsedFromUrl)
            }
        }

        canPersistTableSelection = true
        activeSessionState.tableState = captureTableSelectionState(table)
    }

    function handleTableSelectionChange(table: UseServerTableReturn<PaginatedPagesCells>): void {
        if (!canPersistTableSelection) {
            return
        }
        activeSessionState.tableState = captureTableSelectionState(table)
    }

    function buildPayloadSnapshotFromTable(
        base: TableInitialPayload<PaginatedPagesCells>,
        table: UseServerTableReturn<PaginatedPagesCells>,
    ): TableInitialPayload<PaginatedPagesCells> {
        return {
            ...base,
            schema: table.schema.value,
            dynamic: table.dynamic.value,
            data: [...table.rows.value],
            summaries: table.summaries.value,
            groups: [...table.groups.value],
            charts: table.charts.value,
            meta: table.meta.value,
            state: cloneTableQueryState(table.queryState.value),
            debug: table.debug.value,
        }
    }

    watch(tableInstanceKey, (nextKey, prevKey) => {
        if (nextKey !== prevKey) {
            activeSessionState.modeKey = nextKey
            activeSessionState.tableState = null
            activeSessionState.payloadCache.clear()
            pendingTableRestore = null
            canPersistTableSelection = false
        }
    })

    watch(
        options.paginatedPagesTable,
        (nextInitial) => {
            initialPayloadOverride.value = null
            cachePayloadSnapshot(nextInitial)
            latestMeta.value = nextInitial.meta
            latestQueryState.value = nextInitial.state
            lastDerivedQueryString = computeCanonicalQueryString(
                nextInitial.state,
                nextInitial.schema,
            )
            popstatePageOverride.value = null
            pendingClientPage.value = null

            const nextPage =
                nextInitial.meta.current_page ?? nextInitial.state.page ?? options.pageNumber() ?? 1
            const currentWindowUrl = readWindowLocationUrl()
            const resolvedUrl =
                currentWindowUrl !== lastRecordedWindowUrl
                    ? currentWindowUrl
                    : deriveUrlFromQueryState(
                          { ...nextInitial.state, page: nextPage },
                          nextInitial.schema,
                      )

            lastRecordedWindowUrl = currentWindowUrl
            liveUrl.value = resolvedUrl
            recordTrailEntry(nextPage, resolvedUrl, options.showcaseMode().url_history_mode)
        },
    )

    function handleTablePaginationUpdate(payload: {
        meta: PaginationMeta
        queryState: TableQueryState
        table: UseServerTableReturn<PaginatedPagesCells>
    }): void {
        if (latestMeta.value !== payload.meta) {
            latestMeta.value = payload.meta
        }
        if (latestQueryState.value !== payload.queryState) {
            latestQueryState.value = payload.queryState
        }

        if (
            isTanStackQueryMode() &&
            !payload.table.isPlaceholderData.value &&
            (payload.meta.mode !== 'offset' || payload.meta.current_page === payload.queryState.page)
        ) {
            cachePayloadSnapshot(
                buildPayloadSnapshotFromTable(options.paginatedPagesTable(), payload.table),
            )
        }

        const nextQueryString = computeCanonicalQueryString(payload.queryState, activeSchema.value)
        const currentWindowUrl = readWindowLocationUrl()
        const windowChanged = currentWindowUrl !== lastRecordedWindowUrl
        const resolvedUrl = windowChanged
            ? currentWindowUrl
            : deriveUrlFromQueryState(payload.queryState, activeSchema.value)

        if (windowChanged) {
            lastRecordedWindowUrl = currentWindowUrl
        }

        if (nextQueryString !== lastDerivedQueryString || windowChanged) {
            lastDerivedQueryString = nextQueryString
            const isPopstateSync =
                popstatePageOverride.value !== null && resolvedUrl === liveUrl.value

            if (!isPopstateSync) {
                popstatePageOverride.value = null
                pendingClientPage.value = payload.queryState.page
                liveUrl.value = resolvedUrl
                recordTrailEntry(
                    payload.queryState.page,
                    resolvedUrl,
                    options.showcaseMode().url_history_mode,
                )
            }
        }

        if (
            pendingClientPage.value !== null &&
            payload.meta.current_page === pendingClientPage.value
        ) {
            pendingClientPage.value = null
        }
    }

    function handlePopstate(): void {
        const windowUrl = readWindowLocationUrl()
        lastRecordedWindowUrl = windowUrl

        const search = typeof window !== 'undefined' ? window.location.search : ''
        const parsed = parseUrlQueryState(search, activeSchema.value, latestQueryState.value)

        popstatePageOverride.value = parsed.page
        pendingClientPage.value = null
        liveUrl.value = windowUrl
        recordTrailEntry(parsed.page, windowUrl, 'popstate')
    }

    onMounted(() => {
        if (typeof window !== 'undefined') {
            window.addEventListener('popstate', handlePopstate)
        }

        if (typeof router?.on === 'function') {
            removeNavigateListener = router.on('navigate', (event) => {
                const navType = event.detail?.type
                if (navType === 'initial') {
                    return
                }

                const rawNavUrl = event.detail?.page?.url
                const navUrl =
                    typeof rawNavUrl === 'string' && rawNavUrl !== ''
                        ? rawNavUrl
                        : readWindowLocationUrl()
                lastRecordedWindowUrl = readWindowLocationUrl()

                const queryIndex = navUrl.indexOf('?')
                const queryPart = queryIndex !== -1 ? navUrl.slice(queryIndex) : ''
                const parsed = parseUrlQueryState(
                    queryPart,
                    activeSchema.value,
                    latestQueryState.value,
                )

                const source: HistoryTrailSource =
                    navType === 'history' ? 'popstate' : options.showcaseMode().url_history_mode

                if (navType === 'history') {
                    pendingHistoryRestore = false
                    popstatePageOverride.value = parsed.page
                    pendingClientPage.value = null
                }

                liveUrl.value = navUrl
                recordTrailEntry(parsed.page, navUrl, source)
            })
        }
    })

    onBeforeUnmount(() => {
        if (typeof window !== 'undefined') {
            window.removeEventListener('popstate', handlePopstate)
        }
        removeNavigateListener?.()
        removeNavigateListener = null
    })

    onScopeDispose(() => {
        if (copyTimer !== undefined) {
            clearTimeout(copyTimer)
            copyTimer = undefined
        }
    })

    function directPageHref(page: number): string {
        return `${basePagePath.value}?page=${page}`
    }

    function goBackInHistory(): void {
        if (typeof window !== 'undefined') {
            window.history.back()
        }
    }

    function goForwardInHistory(): void {
        if (typeof window !== 'undefined') {
            window.history.forward()
        }
    }

    async function copyCurrentPageUrl(): Promise<void> {
        if (typeof navigator === 'undefined' || !navigator.clipboard?.writeText) {
            return
        }

        try {
            await navigator.clipboard.writeText(fullCopyUrl.value)
            copiedPageUrl.value = true
            if (copyTimer !== undefined) {
                clearTimeout(copyTimer)
            }
            copyTimer = setTimeout(() => {
                copiedPageUrl.value = false
                copyTimer = undefined
            }, 1800)
        } catch {
            // Ignore clipboard permission denial gracefully.
        }
    }

    function updateShowcaseMode(patch: Partial<DemoPaginatedPagesMode>): void {
        if (isSwitchingMode.value) {
            return
        }

        const currentMode = options.showcaseMode()
        const nextMode: DemoPaginatedPagesMode = {
            ...currentMode,
            ...patch,
        }

        if (
            nextMode.url_history_mode === currentMode.url_history_mode &&
            nextMode.transport === currentMode.transport
        ) {
            return
        }

        queryClient?.removeQueries({
            queryKey: [options.paginatedPagesTable().endpoints.get],
        })

        isSwitchingMode.value = true
        router.post(
            '/demo/paginated-pages/mode',
            {
                url_history_mode: nextMode.url_history_mode,
                transport: nextMode.transport,
            },
            {
                preserveScroll: true,
                onFinish: () => {
                    isSwitchingMode.value = false
                },
            },
        )
    }

    return {
        activePageNumber,
        activeTransport,
        copiedPageUrl,
        copyCurrentPageUrl,
        directPageHref,
        documentTitle,
        effectiveInitialPayload,
        goBackInHistory,
        goForwardInHistory,
        handleTablePaginationUpdate,
        handleTableReady,
        handleTableSelectionChange,
        historyModePillLabel,
        historyTrail,
        isSwitchingMode,
        liveUrl,
        tableInstanceKey,
        totalPages,
        transportPillLabel,
        updateShowcaseMode,
    }
}

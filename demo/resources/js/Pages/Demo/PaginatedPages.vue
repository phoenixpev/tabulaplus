<script lang="ts">
import {
    formatQueryString,
    parseUrlQueryState,
    serializeUrlQueryParams,
    type TableInitialPayload,
    type TableQueryState,
    type TableRow,
    type TableSchema,
} from '@tabula'
import type { TabulaCellRecord } from '@/types/demo'
import type { PaginatedPagesOrdersTableCells } from '@/types/tabula'

type PaginatedPagesCells = TabulaCellRecord<PaginatedPagesOrdersTableCells>
type HistoryTrailSource = 'initial' | 'push' | 'replace' | 'popstate'

interface HistoryTrailEntry {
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
</script>

<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3'
import { VUE_QUERY_CLIENT, useQueryClient, type QueryClient } from '@tanstack/vue-query'
import {
    DataTable,
    TablePagination,
    type PaginationMeta,
    type TableTransport,
    type UseServerTableReturn,
} from '@tabula'
import {
    computed,
    defineComponent,
    inject,
    onBeforeUnmount,
    onMounted,
    onScopeDispose,
    ref,
    shallowRef,
    watch,
    type PropType,
} from 'vue'
import DemoFeatureChecklist from '@/components/DemoFeatureChecklist.vue'
import OrderStatusBadge from '@/components/OrderStatusBadge.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import type { DemoPaginatedPagesMode } from '@/types/demo'
import type { OrderStatus } from '@/types/orders'

defineOptions({
    layout: DemoLayout,
})

ensureGlobalPopstateListener()

const props = defineProps<{
    paginatedPagesTable: TableInitialPayload<PaginatedPagesCells>
    showcaseMode: DemoPaginatedPagesMode
    pageNumber: number
    transport?: TableTransport<TableRow<PaginatedPagesCells>> | undefined
}>()

const DIRECT_PAGE_NUMBERS = [1, 2, 3, 4] as const

const VALID_ORDER_STATUSES = new Set<OrderStatus>([
    'pending',
    'processing',
    'completed',
    'cancelled',
])

const HISTORY_MODE_OPTIONS: ReadonlyArray<{
    value: DemoPaginatedPagesMode['url_history_mode']
    label: string
}> = [
    { value: 'push', label: 'Separate Web Pages (push)' },
    { value: 'replace', label: 'Replace URL (replace)' },
]

const TRANSPORT_MODE_OPTIONS: ReadonlyArray<{
    value: DemoPaginatedPagesMode['transport']
    label: string
}> = [
    { value: 'inertia', label: 'Inertia' },
    { value: 'tanstack-query', label: 'TanStack Query' },
]

const SOURCE_BADGE_CLASSES: Record<HistoryTrailSource, string> = {
    initial: 'bg-slate-100 text-slate-800 ring-slate-200',
    push: 'bg-indigo-50 text-indigo-800 ring-indigo-200/80',
    replace: 'bg-amber-50 text-amber-900 ring-amber-200/80',
    popstate: 'bg-emerald-50 text-emerald-900 ring-emerald-200/80',
}

const TablePaginationObserver = defineComponent({
    name: 'TablePaginationObserver',
    props: {
        meta: {
            type: Object as PropType<PaginationMeta>,
            required: true,
        },
        queryState: {
            type: Object as PropType<TableQueryState>,
            required: true,
        },
        table: {
            type: Object as PropType<UseServerTableReturn<PaginatedPagesCells>>,
            required: true,
        },
    },
    emits: {
        ready: (_table: UseServerTableReturn<PaginatedPagesCells>) => true,
        selectionChange: (_table: UseServerTableReturn<PaginatedPagesCells>) => true,
        update: (_payload: {
            meta: PaginationMeta
            queryState: TableQueryState
            table: UseServerTableReturn<PaginatedPagesCells>
        }) => true,
    },
    setup(observerProps, { emit }) {
        onMounted(() => {
            emit('ready', observerProps.table)
        })

        watch(
            () =>
                [
                    observerProps.meta,
                    observerProps.queryState,
                    observerProps.table.rows.value,
                    observerProps.table.isPlaceholderData.value,
                ] as const,
            ([nextMeta, nextQueryState]) => {
                emit('update', {
                    meta: nextMeta,
                    queryState: nextQueryState,
                    table: observerProps.table,
                })
            },
            { immediate: true },
        )

        watch(
            () =>
                [
                    observerProps.table.rowSelection.value,
                    observerProps.table.selectedRowCache.value,
                    observerProps.table.rowPinning.value,
                    observerProps.table.pinnedRowCache.value,
                ] as const,
            () => {
                emit('selectionChange', observerProps.table)
            },
        )

        return () => null
    },
})

const PER_TABLE_CONFIG_SNIPPET = `public function configure(TableConfig $config): void
{
    $config
        ->paginationMode(PaginationMode::Offset)
        ->paginateAsPages(true) // or ->urlHistoryMode('push')
        ->transport(TransportMode::Inertia);
}`

const GLOBAL_CONFIG_SNIPPET = `// config/tabula.php
'defaults' => [
    // ...
    'url_history_mode' => 'push',
],`

const queryClient: QueryClient | null =
    inject<QueryClient | null>(VUE_QUERY_CLIENT, null) !== null ? useQueryClient() : null

const isSwitchingMode = shallowRef(false)
const copiedPageUrl = shallowRef(false)

function readWindowLocationUrl(): string {
    if (typeof window === 'undefined') {
        return props.paginatedPagesTable.endpoints.page ?? '/demo/paginated-pages'
    }
    return `${window.location.pathname}${window.location.search}`
}

function deriveUrlFromQueryState(state: TableQueryState, schema: TableSchema): string {
    const currentSearch = typeof window !== 'undefined' ? window.location.search : ''
    const basePath =
        typeof window !== 'undefined'
            ? window.location.pathname
            : (props.paginatedPagesTable.endpoints.page ?? '/demo/paginated-pages')
    const queryString = formatQueryString(serializeUrlQueryParams(state, schema, currentSearch))
    return queryString !== '' ? `${basePath}?${queryString}` : basePath
}

function isTanStackQueryMode(): boolean {
    const t = props.transport ?? props.showcaseMode.transport
    if (typeof t === 'string') {
        return t === 'tanstack-query'
    }
    return t.mode === 'tanstack-query'
}

const currentModeKey = `${props.showcaseMode.url_history_mode}:${props.showcaseMode.transport}`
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
    props.paginatedPagesTable.schema,
    props.paginatedPagesTable.state,
)
const initialCanonicalUrlKey = computeCanonicalQueryString(
    initialUrlQueryState,
    props.paginatedPagesTable.schema,
)

let restoredPayload: TableInitialPayload<PaginatedPagesCells> | null = null
if (shouldRestoreSession && isTanStackQueryMode()) {
    const candidate = activeSessionState.payloadCache.get(initialCanonicalUrlKey)
    if (
        candidate &&
        candidate.schema.url_history_mode === props.showcaseMode.url_history_mode &&
        candidate.schema.transport === props.showcaseMode.transport
    ) {
        restoredPayload = candidate
    }
}

cachePayloadSnapshot(props.paginatedPagesTable)

const initialPayloadOverride = shallowRef<TableInitialPayload<PaginatedPagesCells> | null>(
    restoredPayload,
)
const effectiveInitialPayload = computed<TableInitialPayload<PaginatedPagesCells>>(
    () => initialPayloadOverride.value ?? props.paginatedPagesTable,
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
          props.pageNumber ??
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

const activeSchema = computed(() => props.paginatedPagesTable.schema)
const activeTransport = computed(() => props.transport ?? props.showcaseMode.transport)

// Keep DataTable mounted across page changes so pinned and selected rows stay visible.
const tableInstanceKey = computed(
    () => `${props.showcaseMode.url_history_mode}:${props.showcaseMode.transport}`,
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
        props.pageNumber ??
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
    props.showcaseMode.url_history_mode === 'push'
        ? 'paginateAsPages(true) · push'
        : 'paginateAsPages(false) · replace',
)

const transportPillLabel = computed(() =>
    props.showcaseMode.transport === 'inertia' ? 'Inertia' : 'TanStack Query',
)

const basePagePath = computed(
    () => props.paginatedPagesTable.endpoints.page ?? '/demo/paginated-pages',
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
    () => props.paginatedPagesTable,
    (nextInitial) => {
        initialPayloadOverride.value = null
        cachePayloadSnapshot(nextInitial)
        latestMeta.value = nextInitial.meta
        latestQueryState.value = nextInitial.state
        lastDerivedQueryString = computeCanonicalQueryString(nextInitial.state, nextInitial.schema)
        popstatePageOverride.value = null
        pendingClientPage.value = null

        const nextPage = nextInitial.meta.current_page ?? nextInitial.state.page ?? props.pageNumber ?? 1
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
        recordTrailEntry(nextPage, resolvedUrl, props.showcaseMode.url_history_mode)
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
        cachePayloadSnapshot(buildPayloadSnapshotFromTable(props.paginatedPagesTable, payload.table))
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
                props.showcaseMode.url_history_mode,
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
                navType === 'history' ? 'popstate' : props.showcaseMode.url_history_mode

            if (navType === 'history') {
                // This mounted instance received the history navigation without unmounting.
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

    const nextMode: DemoPaginatedPagesMode = {
        ...props.showcaseMode,
        ...patch,
    }

    if (
        nextMode.url_history_mode === props.showcaseMode.url_history_mode &&
        nextMode.transport === props.showcaseMode.transport
    ) {
        return
    }

    queryClient?.removeQueries({
        queryKey: [props.paginatedPagesTable.endpoints.get],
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

function getSwitcherButtonClasses(active: boolean): string {
    const base =
        'inline-flex min-h-8 items-center justify-center rounded-md px-2.5 py-1 text-xs font-medium transition-colors disabled:cursor-wait disabled:opacity-60'

    if (active) {
        return `${base} bg-indigo-600 text-white shadow-2xs`
    }

    return `${base} bg-transparent text-slate-700 hover:bg-white hover:text-slate-950`
}

function asOrderStatus(value: unknown): OrderStatus {
    if (typeof value === 'string' && VALID_ORDER_STATUSES.has(value as OrderStatus)) {
        return value as OrderStatus
    }
    return 'pending'
}

function readMetaString(meta: Record<string, unknown>, key: string): string | null {
    const value = meta[key]
    return typeof value === 'string' && value.trim() !== '' ? value : null
}

function formatCellText(value: unknown): string {
    if (value === null || value === undefined || value === '') {
        return '—'
    }
    return String(value)
}
</script>

<template>
    <Head :title="documentTitle" />

    <section class="space-y-6">
        <header class="space-y-1.5">
            <div class="flex flex-wrap items-center gap-2">
                <span
                    class="inline-flex items-center rounded-md bg-indigo-50 px-2 py-0.5 font-mono text-xs font-medium text-indigo-800 ring-1 ring-inset ring-indigo-200/80"
                >
                    M1 Pagination
                </span>
                <span class="text-xs font-medium text-slate-600">
                    paginateAsPages(true) · Browser History Entries · Direct Bookmarkable URLs
                </span>
            </div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">
                Paginated Pages
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                Each paginated page (<code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">?page=1</code>,
                <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">?page=2</code>,
                <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">?page=3</code>) acts as its own standalone web page and browser history entry across both Inertia visits and TanStack Query fetches.
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.paginatedPages" />

        <section
            aria-label="Separate-page pagination inspector"
            class="space-y-4 rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:p-5"
        >
            <div class="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
                <div class="space-y-1">
                    <h2 class="text-sm font-semibold text-slate-900">
                        Separate-Page Pagination Inspector
                    </h2>
                    <div class="flex flex-wrap items-center gap-2">
                        <span
                            data-testid="active-page-badge"
                            class="inline-flex items-center rounded-full bg-indigo-50 px-2.5 py-0.5 text-xs font-semibold tabular-nums text-indigo-900 ring-1 ring-inset ring-indigo-200/80"
                        >
                            Page {{ activePageNumber }} of {{ totalPages }}
                        </span>
                        <span
                            data-testid="history-mode-pill"
                            class="inline-flex items-center rounded-full px-2.5 py-0.5 font-mono text-xs font-medium ring-1 ring-inset"
                            :class="
                                props.showcaseMode.url_history_mode === 'push'
                                    ? 'bg-emerald-50 text-emerald-900 ring-emerald-200/80'
                                    : 'bg-amber-50 text-amber-900 ring-amber-200/80'
                            "
                        >
                            {{ historyModePillLabel }}
                        </span>
                        <span
                            data-testid="transport-mode-pill"
                            class="inline-flex items-center rounded-full bg-slate-100 px-2.5 py-0.5 text-xs font-medium text-slate-800 ring-1 ring-inset ring-slate-200"
                        >
                            {{ transportPillLabel }}
                        </span>
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <button
                        type="button"
                        data-testid="history-back-button"
                        class="inline-flex min-h-9 items-center justify-center rounded-md border border-slate-300 bg-white px-3 py-1.5 text-xs font-medium text-slate-700 shadow-2xs transition-colors hover:bg-slate-50 hover:text-slate-950"
                        @click="goBackInHistory"
                    >
                        ← Browser Back
                    </button>
                    <button
                        type="button"
                        data-testid="history-forward-button"
                        class="inline-flex min-h-9 items-center justify-center rounded-md border border-slate-300 bg-white px-3 py-1.5 text-xs font-medium text-slate-700 shadow-2xs transition-colors hover:bg-slate-50 hover:text-slate-950"
                        @click="goForwardInHistory"
                    >
                        Browser Forward →
                    </button>
                    <button
                        type="button"
                        data-testid="copy-page-url-button"
                        class="inline-flex min-h-9 items-center justify-center rounded-md border border-indigo-200 bg-indigo-50 px-3 py-1.5 text-xs font-semibold text-indigo-800 shadow-2xs transition-colors hover:bg-indigo-100"
                        @click="copyCurrentPageUrl"
                    >
                        {{ copiedPageUrl ? 'Copied' : 'Copy Page URL' }}
                    </button>
                </div>
            </div>

            <div
                class="flex flex-col gap-3 rounded-lg border border-slate-200 bg-slate-50/80 p-3 sm:flex-row sm:items-center sm:justify-between"
            >
                <div class="min-w-0 space-y-0.5">
                    <span class="block text-[11px] font-medium uppercase tracking-wide text-slate-600">
                        Live Paginated URL
                    </span>
                    <code
                        data-testid="live-page-url"
                        class="block truncate font-mono text-xs font-semibold text-slate-900"
                    >
                        {{ liveUrl }}
                    </code>
                </div>

                <nav
                    aria-label="Direct standalone page links"
                    class="flex flex-wrap items-center gap-1.5"
                >
                    <span class="mr-1 text-xs font-medium text-slate-600">
                        Direct links:
                    </span>
                    <a
                        v-for="page in DIRECT_PAGE_NUMBERS"
                        :key="page"
                        :href="directPageHref(page)"
                        :aria-current="activePageNumber === page ? 'page' : undefined"
                        class="inline-flex min-h-8 items-center justify-center rounded-md border px-2.5 py-1 text-xs font-medium transition-colors"
                        :class="
                            activePageNumber === page
                                ? 'border-indigo-600 bg-indigo-600 text-white shadow-2xs'
                                : 'border-slate-300 bg-white text-slate-700 hover:bg-slate-100 hover:text-slate-950'
                        "
                    >
                        Page {{ page }}
                    </a>
                </nav>
            </div>

            <div class="flex flex-wrap items-start justify-between gap-4 border-t border-slate-100 pt-3">
                <div class="flex flex-wrap items-center gap-x-6 gap-y-3">
                    <div class="space-y-1.5">
                        <span class="block text-xs font-medium text-slate-600">
                            Page history
                        </span>
                        <div
                            role="group"
                            aria-label="Page history mode"
                            class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-1"
                        >
                            <button
                                v-for="option in HISTORY_MODE_OPTIONS"
                                :key="option.value"
                                type="button"
                                data-mode-group="url_history_mode"
                                :data-mode-value="option.value"
                                :aria-pressed="props.showcaseMode.url_history_mode === option.value"
                                :disabled="isSwitchingMode"
                                :class="
                                    getSwitcherButtonClasses(
                                        props.showcaseMode.url_history_mode === option.value,
                                    )
                                "
                                @click="updateShowcaseMode({ url_history_mode: option.value })"
                            >
                                {{ option.label }}
                            </button>
                        </div>
                    </div>

                    <div class="space-y-1.5">
                        <span class="block text-xs font-medium text-slate-600">
                            Transport
                        </span>
                        <div
                            role="group"
                            aria-label="Transport mode"
                            class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-1"
                        >
                            <button
                                v-for="option in TRANSPORT_MODE_OPTIONS"
                                :key="option.value"
                                type="button"
                                data-mode-group="transport"
                                :data-mode-value="option.value"
                                :aria-pressed="props.showcaseMode.transport === option.value"
                                :disabled="isSwitchingMode"
                                :class="
                                    getSwitcherButtonClasses(
                                        props.showcaseMode.transport === option.value,
                                    )
                                "
                                @click="updateShowcaseMode({ transport: option.value })"
                            >
                                {{ option.label }}
                            </button>
                        </div>
                    </div>
                </div>

                <span
                    v-if="isSwitchingMode"
                    role="status"
                    aria-live="polite"
                    class="inline-flex items-center gap-2 rounded-full border border-indigo-200 bg-indigo-50 px-3 py-1 text-xs font-medium text-indigo-800"
                >
                    <span
                        class="size-2 animate-pulse rounded-full bg-indigo-600"
                        aria-hidden="true"
                    />
                    Switching mode…
                </span>
            </div>

            <div class="space-y-2 border-t border-slate-100 pt-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-700">
                        Visited History Trail
                    </h3>
                    <span class="text-xs text-slate-600">
                        Pin or select rows on Page 1, paginate to Page 2/3, then use Back/Forward — pinned rows stay visible.
                    </span>
                </div>

                <ol
                    data-testid="visited-history-trail"
                    class="flex flex-wrap items-center gap-2"
                >
                    <li
                        v-for="entry in historyTrail"
                        :key="entry.id"
                        :data-history-source="entry.source"
                        :data-history-page="entry.page"
                        class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-slate-50 px-2.5 py-1 text-xs"
                    >
                        <span class="font-semibold tabular-nums text-slate-900">
                            Page {{ entry.page }}
                        </span>
                        <code class="font-mono text-[11px] text-slate-700">
                            {{ entry.url }}
                        </code>
                        <span
                            class="rounded-full px-1.5 py-0.5 font-mono text-[10px] font-medium ring-1 ring-inset"
                            :class="SOURCE_BADGE_CLASSES[entry.source]"
                        >
                            {{ entry.source }}
                        </span>
                    </li>
                </ol>
            </div>
        </section>

        <DataTable
            :key="tableInstanceKey"
            :initial="effectiveInitialPayload"
            :transport="activeTransport"
        >
            <template #cell-status="{ value }">
                <OrderStatusBadge :status="asOrderStatus(value)" />
            </template>

            <template #cell-customer_name="{ row, value }">
                <div class="min-w-0">
                    <div class="font-medium text-tabula-text">
                        {{ formatCellText(value) }}
                    </div>
                    <div
                        v-if="readMetaString(row.meta, 'customer_email')"
                        class="truncate text-xs text-tabula-muted"
                    >
                        {{ readMetaString(row.meta, 'customer_email') }}
                    </div>
                </div>
            </template>

            <template #pagination="{ meta, table }">
                <TablePaginationObserver
                    :meta="meta"
                    :query-state="table.queryState.value"
                    :table="table"
                    @ready="handleTableReady"
                    @selection-change="handleTableSelectionChange"
                    @update="handleTablePaginationUpdate"
                />
                <TablePagination
                    :meta="meta"
                    :per-page="table.queryState.value.per_page"
                    :schema="table.schema.value"
                    :is-loading-more="table.isLoadingMore.value"
                    :date-paginated="table.isDatePaginated.value"
                    :query-state="table.queryState.value"
                    @first-page="table.firstPage()"
                    @previous-page="table.previousPage()"
                    @next-page="table.nextPage()"
                    @load-more="table.loadMore()"
                    @last-page="table.lastPage()"
                    @update:per-page="table.setPerPage($event)"
                    @previous-date-window="table.previousDateWindow()"
                    @next-date-window="table.nextDateWindow()"
                    @today-date-window="table.goToTodayDateWindow()"
                    @update:date-period="table.setDatePeriod($event)"
                />
            </template>
        </DataTable>

        <section
            aria-label="Configuration snippets for separate pages per pagination"
            data-testid="paginated-pages-config-card"
            class="space-y-4 rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:p-5"
        >
            <div class="space-y-1">
                <h2 class="text-sm font-semibold text-slate-900">
                    How to Configure Separate Pages per Pagination
                </h2>
                <p class="text-xs text-slate-600">
                    Enable separate browser history entries per table via
                    <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-slate-800">$config-&gt;paginateAsPages(true)</code>
                    or globally across your application in
                    <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-slate-800">config/tabula.php</code>.
                </p>
            </div>

            <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
                <div class="space-y-1.5">
                    <div class="flex items-center justify-between text-xs">
                        <span class="font-medium text-slate-800">Per-table configuration</span>
                        <span class="font-mono text-[11px] text-slate-500">AbstractTable::configure()</span>
                    </div>
                    <pre class="overflow-x-auto rounded-lg border border-slate-200 bg-slate-950 p-3.5 font-mono text-xs leading-relaxed text-slate-100"><code>{{ PER_TABLE_CONFIG_SNIPPET }}</code></pre>
                </div>

                <div class="space-y-1.5">
                    <div class="flex items-center justify-between text-xs">
                        <span class="font-medium text-slate-800">Global default configuration</span>
                        <span class="font-mono text-[11px] text-slate-500">config/tabula.php</span>
                    </div>
                    <pre class="overflow-x-auto rounded-lg border border-slate-200 bg-slate-950 p-3.5 font-mono text-xs leading-relaxed text-slate-100"><code>{{ GLOBAL_CONFIG_SNIPPET }}</code></pre>
                </div>
            </div>
        </section>
    </section>
</template>

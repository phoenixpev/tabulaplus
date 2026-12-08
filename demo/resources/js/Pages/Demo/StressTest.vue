<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3'
import { VUE_QUERY_CLIENT, useQueryClient, type QueryClient } from '@tanstack/vue-query'
import { computed, inject, nextTick, onScopeDispose, shallowRef, watch } from 'vue'
import {
    DataTable,
    createDefaultHttpClient,
    type FilterValue,
    type TableDebugTelemetry,
    type TableHttpRequest,
    type TableInitialPayload,
    type TableRow,
    type TableTransport,
    type UseServerTableOptions,
    type UseServerTableReturn,
} from '@tabula'
import DemoFeatureChecklist from '@/components/DemoFeatureChecklist.vue'
import StressChaosLab from '@/components/stress/StressChaosLab.vue'
import StressExplainDrawer from '@/components/stress/StressExplainDrawer.vue'
import StressTableBridge from '@/components/stress/StressTableBridge.vue'
import StressTelemetryHud from '@/components/stress/StressTelemetryHud.vue'
import {
    appendStressQueryParams,
    cleanActiveFilters,
    formatBytes,
    formatDurationMs,
    formatNumber,
    isFiniteNumber,
    isRecord,
    isValidBenchmarkReport,
    isValidExplainResponse,
    postStressJson,
    readDebugTelemetry,
} from '@/components/stress/stressGuards'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import type {
    DemoStressBenchmarkReport,
    DemoStressConfigState,
    DemoStressDatasetStats,
    DemoStressExplainRequest,
    StressBrowserMetrics,
    StressCountStrategy,
    StressLabTabKey,
    StressPaginationMode,
    StressTelemetrySnapshot,
    StressTorturePresetKey,
    TabulaCellRecord,
} from '@/types/demo'
import type {
    StressShipmentsTableCells,
    StressVirtualizedShipmentsTableCells,
    StressWideMatrixTableCells,
} from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type StressCells = TabulaCellRecord<StressShipmentsTableCells>
type WideCells = TabulaCellRecord<StressWideMatrixTableCells>
type VirtualizedCells = TabulaCellRecord<StressVirtualizedShipmentsTableCells>

interface TorturePresetSpec {
    key: StressTorturePresetKey
    label: string
    subtitle: string
    paginationMode: StressPaginationMode
    countStrategy: StressCountStrategy
    perPage: 15 | 25 | 50 | 100
    page: number
    search: string
    filters: Record<string, FilterValue>
    tone: 'emerald' | 'amber' | 'indigo'
}

const props = defineProps<{
    stressTable: TableInitialPayload<StressCells> | null
    wideMatrixTable?: TableInitialPayload<WideCells> | null | undefined
    virtualizedTable?: TableInitialPayload<VirtualizedCells> | null | undefined
    datasetStats: DemoStressDatasetStats
    stressConfig: DemoStressConfigState
    seedCommand: string
    transport?: TableTransport<TableRow<StressCells>> | undefined
    wideTransport?: TableTransport<TableRow<WideCells>> | undefined
    virtualizedTransport?: TableTransport<TableRow<VirtualizedCells>> | undefined
}>()

const STRESS_LAB_TABS: ReadonlyArray<{
    key: StressLabTabKey
    label: string
    badge: string
}> = [
    { key: 'shipments', label: '1.05M Shipments', badge: '17 cols' },
    { key: 'wide', label: 'Wide 50-Column Matrix', badge: '50 cols · Deferred' },
    { key: 'chaos', label: 'Chaos, Drift & Race Lab', badge: 'Race · Drift · SLA' },
    { key: 'virtualized', label: 'All Rows (Virtualized)', badge: '12 cols · variable-height rows' },
]

const VIRTUAL_MAX_HEIGHT = '600px'
const VIRTUAL_JUMP_TARGETS: ReadonlyArray<{
    key: string
    label: string
    resolve: (total: number) => number
}> = [
    { key: 'top', label: 'Top', resolve: () => 0 },
    { key: 'quarter', label: '25%', resolve: (total) => Math.floor(total * 0.25) },
    { key: 'middle', label: 'Middle', resolve: (total) => Math.floor(total / 2) },
    { key: 'ninety', label: '90%', resolve: (total) => Math.floor(total * 0.9) },
    { key: 'last', label: 'Last Row', resolve: (total) => total - 1 },
]

const TORTURE_PRESETS: readonly TorturePresetSpec[] = [
    {
        key: 'tuned_scale',
        label: 'Tuned Scale',
        subtitle: 'Cursor + Capped · Reset filters',
        paginationMode: 'cursor',
        countStrategy: 'capped',
        perPage: 25,
        page: 1,
        search: '',
        filters: {},
        tone: 'emerald',
    },
    {
        key: 'deep_offset',
        label: 'Deep Offset Torture',
        subtitle: 'Offset + Exact · Page 40,000',
        paginationMode: 'offset',
        countStrategy: 'exact',
        perPage: 25,
        page: 40000,
        search: '',
        filters: {},
        tone: 'amber',
    },
    {
        key: 'deep_offset_68k',
        label: 'Tail Jump (p. 68,600)',
        subtitle: 'Offset + Exact · Page 68,600 (15/pg)',
        paginationMode: 'offset',
        countStrategy: 'exact',
        perPage: 15,
        page: 68600,
        search: '',
        filters: {},
        tone: 'amber',
    },
    {
        key: 'relation_fanout',
        label: '5-Relation Fan-Out',
        subtitle: 'in_transit · critical · cold-chain · risk >= 70',
        paginationMode: 'cursor',
        countStrategy: 'capped',
        perPage: 25,
        page: 1,
        search: '',
        filters: {
            status: 'in_transit',
            priority: 'critical',
            tags: ['cold-chain'],
            risk_score: { min: 70 },
        },
        tone: 'indigo',
    },
    {
        key: 'adversarial_rows',
        label: 'Adversarial Edge Rows',
        subtitle: 'SHP-ADV-* · 5k chars · 24 tags · trashed=with',
        paginationMode: 'cursor',
        countStrategy: 'capped',
        perPage: 25,
        page: 1,
        search: 'SHP-ADV-',
        filters: {
            trashed: 'with',
        },
        tone: 'indigo',
    },
]

const PAGINATION_LABELS: Record<StressPaginationMode, string> = {
    cursor: 'Cursor (Keyset)',
    simple: 'Simple (No Count)',
    offset: 'Offset (Page #)',
}

const COUNT_STRATEGY_LABELS: Record<StressCountStrategy, string> = {
    capped: 'Capped (50k)',
    estimated: 'Estimated',
    cached: 'Cached (60s)',
    exact: 'Exact',
}

const MAX_HEIGHT_OPTIONS: ReadonlyArray<{ value: '540px' | null; label: string }> = [
    { value: '540px', label: '540px' },
    { value: null, label: 'Unbounded' },
]

const queryClient: QueryClient | null =
    inject<QueryClient | null>(VUE_QUERY_CLIENT, null) !== null ? useQueryClient() : null

const defaultHttpClient = createDefaultHttpClient()

const activeTab = shallowRef<StressLabTabKey>('shipments')
const isSwitchingMode = shallowRef(false)
const isRunningBenchmark = shallowRef(false)
const benchmarkReport = shallowRef<DemoStressBenchmarkReport | null>(null)
const benchmarkError = shallowRef<string | null>(null)
const copiedSeedCommand = shallowRef(false)

const shipmentsMaxHeight = shallowRef<'540px' | null>('540px')
const shipmentsTopScrollbar = shallowRef<boolean>(props.stressTable?.schema.top_scrollbar ?? true)

const shipmentsTelemetry = shallowRef<TableDebugTelemetry | null>(null)
const wideTelemetry = shallowRef<TableDebugTelemetry | null>(null)

const shipmentsExplain = shallowRef<StressTelemetrySnapshot | null>(null)
const wideExplain = shallowRef<StressTelemetrySnapshot | null>(null)
const explainStale = shallowRef<Record<'shipments' | 'wide', boolean>>({
    shipments: false,
    wide: false,
})
const isExplaining = shallowRef(false)
const explainError = shallowRef<string | null>(null)
const isExplainDrawerOpen = shallowRef(false)

const activePresetKey = shallowRef<StressTorturePresetKey | null>(null)
const pendingPreset = shallowRef<TorturePresetSpec | null>(null)

const shipmentsTableHandle = shallowRef<UseServerTableReturn<StressCells> | null>(null)
const virtualizedTableHandle = shallowRef<UseServerTableReturn<VirtualizedCells> | null>(null)
const virtualizedPanelEl = shallowRef<HTMLElement | null>(null)
const virtualizedRenderedRows = shallowRef(0)
const virtualJumpInput = shallowRef('')
const wideTableHandle = shallowRef<UseServerTableReturn<WideCells> | null>(null)

const browserMetrics = shallowRef<StressBrowserMetrics>({
    dom_nodes: typeof document !== 'undefined' ? document.querySelectorAll('*').length : 0,
    fps: null,
    cls: 0,
    cls_supported: false,
})

let copyResetTimer: ReturnType<typeof setTimeout> | undefined
let explainController: AbortController | null = null

watch(
    [() => props.stressTable, () => props.stressConfig],
    ([nextTable]) => {
        shipmentsTelemetry.value = readDebugTelemetry(nextTable)
        if (shipmentsExplain.value !== null) {
            explainStale.value = { ...explainStale.value, shipments: true }
        }
    },
    { immediate: true },
)

watch(
    () => props.wideMatrixTable,
    (nextWide) => {
        wideTelemetry.value = readDebugTelemetry(nextWide)
        if (wideExplain.value !== null) {
            explainStale.value = { ...explainStale.value, wide: true }
        }
    },
    { immediate: true },
)

onScopeDispose(() => {
    if (copyResetTimer !== undefined) {
        clearTimeout(copyResetTimer)
        copyResetTimer = undefined
    }
    if (explainController !== null) {
        explainController.abort()
        explainController = null
    }
})

const tableInstanceKey = computed(
    () => `${props.stressConfig.pagination_mode}:${props.stressConfig.count_strategy}`,
)

const activeTableKey = computed<'shipments' | 'wide'>(() =>
    activeTab.value === 'wide' ? 'wide' : 'shipments',
)

const activeDebugTelemetry = computed<TableDebugTelemetry | null>(() =>
    activeTableKey.value === 'wide' ? wideTelemetry.value : shipmentsTelemetry.value,
)

const activeExplainTelemetry = computed<StressTelemetrySnapshot | null>(() =>
    activeTableKey.value === 'wide' ? wideExplain.value : shipmentsExplain.value,
)

const isMillionScale = computed(() => props.datasetStats.shipments_total >= 1_000_000)

const isOffsetOrExactMode = computed(
    () =>
        props.stressConfig.pagination_mode === 'offset' ||
        props.stressConfig.count_strategy === 'exact',
)

const isOffsetExactPair = computed(
    () =>
        props.stressConfig.pagination_mode === 'offset' &&
        props.stressConfig.count_strategy === 'exact',
)

const formattedDbSize = computed(() => formatBytes(props.datasetStats.db_size_bytes))

const datasetStatCards = computed(() => [
    {
        key: 'total_rows',
        label: 'Total Relational Rows',
        value: formatNumber(props.datasetStats.total_rows),
        detail: `connection: ${props.datasetStats.connection}`,
        emphasize: true,
    },
    {
        key: 'shipments',
        label: 'Primary Shipments',
        value: formatNumber(props.datasetStats.shipments_total),
        detail: `${formatNumber(props.datasetStats.shipments_active)} active · ${formatNumber(props.datasetStats.shipments_trashed)} trashed`,
        emphasize: false,
    },
    {
        key: 'legs',
        label: 'Route Legs (hasMany)',
        value: formatNumber(props.datasetStats.legs),
        detail: '2 legs / shipment',
        emphasize: false,
    },
    {
        key: 'tags',
        label: 'Tag Pivots (belongsToMany)',
        value: formatNumber(props.datasetStats.tag_assignments),
        detail: `${formatNumber(props.datasetStats.tag_definitions)} tag definitions`,
        emphasize: false,
    },
    {
        key: 'customs',
        label: 'Customs (hasOne)',
        value: formatNumber(props.datasetStats.customs_declarations),
        detail: '~35% international declarations',
        emphasize: false,
    },
    {
        key: 'audit_notes',
        label: 'Audit Notes (morphMany)',
        value: formatNumber(props.datasetStats.audit_notes),
        detail: 'Compliance & routing logs',
        emphasize: false,
    },
    {
        key: 'dimensions',
        label: 'Lookup Dimensions',
        value: formatNumber(
            props.datasetStats.regions +
                props.datasetStats.organizations +
                props.datasetStats.warehouses +
                props.datasetStats.carriers,
        ),
        detail: `${formatNumber(props.datasetStats.regions)} regions · ${formatNumber(props.datasetStats.organizations)} orgs · ${formatNumber(props.datasetStats.warehouses)} WH · ${formatNumber(props.datasetStats.carriers)} carriers`,
        emphasize: false,
    },
    {
        key: 'db_size',
        label: 'SQLite Storage',
        value: formattedDbSize.value,
        detail:
            props.datasetStats.db_size_bytes === null
                ? 'Ephemeral memory DB'
                : 'WAL + 14 B-Tree indexes',
        emphasize: false,
    },
])

const shipmentsTableOptions: UseServerTableOptions<StressCells> = {
    httpClient: {
        async request<TResponse = unknown>(input: TableHttpRequest) {
            const targetInput =
                input.method === 'GET'
                    ? {
                          ...input,
                          url: appendStressQueryParams(input.url, props.stressConfig),
                      }
                    : input

            const response = await defaultHttpClient.request<TResponse>(targetInput)
            if (isRecord(response.data) && 'debug' in response.data) {
                shipmentsTelemetry.value = readDebugTelemetry(response.data)
            }
            if (input.method === 'GET') {
                explainStale.value = { ...explainStale.value, shipments: true }
            }
            return response
        },
    },
}

const wideTableOptions: UseServerTableOptions<WideCells> = {
    httpClient: {
        async request<TResponse = unknown>(input: TableHttpRequest) {
            const response = await defaultHttpClient.request<TResponse>(input)
            if (isRecord(response.data) && 'debug' in response.data) {
                wideTelemetry.value = readDebugTelemetry(response.data)
            }
            if (input.method === 'GET') {
                explainStale.value = { ...explainStale.value, wide: true }
            }
            return response
        },
    },
}

function isAbortError(error: unknown): boolean {
    if (error instanceof DOMException && error.name === 'AbortError') {
        return true
    }
    return error instanceof Error && error.name === 'AbortError'
}

function buildExplainRequestForTable(tableKey: 'shipments' | 'wide'): DemoStressExplainRequest {
    const handle = tableKey === 'wide' ? wideTableHandle.value : shipmentsTableHandle.value
    const fallbackState =
        tableKey === 'wide' ? props.wideMatrixTable?.state : props.stressTable?.state
    const state = handle?.queryState.value ?? fallbackState
    const firstSort = state?.sort[0]
    const filters = cleanActiveFilters(state?.filters)

    return {
        table: tableKey,
        pagination_mode: tableKey === 'wide' ? 'cursor' : props.stressConfig.pagination_mode,
        count_strategy: tableKey === 'wide' ? 'capped' : props.stressConfig.count_strategy,
        sort: firstSort?.column ?? 'id',
        direction: firstSort?.direction ?? 'desc',
        search: state !== undefined && state.search !== '' ? state.search : null,
        filters,
        tab: state?.tab ?? null,
        page: state?.page ?? 1,
        per_page: state?.per_page ?? (tableKey === 'wide' ? 20 : 25),
        cursor: state?.cursor ?? null,
    }
}

function buildPresetExplainRequest(preset: TorturePresetSpec): DemoStressExplainRequest {
    return {
        table: 'shipments',
        pagination_mode: preset.paginationMode,
        count_strategy: preset.countStrategy,
        sort: 'id',
        direction: 'desc',
        search: preset.search !== '' ? preset.search : null,
        filters: cleanActiveFilters(preset.filters),
        page: preset.page,
        per_page: preset.perPage,
    }
}

async function profileTableExplain(
    requestBody: DemoStressExplainRequest,
): Promise<void> {
    if (!props.datasetStats.seeded || typeof fetch !== 'function') {
        return
    }

    if (explainController !== null) {
        explainController.abort()
    }
    const controller = new AbortController()
    explainController = controller

    isExplaining.value = true
    explainError.value = null

    try {
        const res = await postStressJson(
            '/demo/stress-test/explain',
            requestBody,
            isValidExplainResponse,
            'Invalid SQL EXPLAIN response payload.',
            controller.signal,
        )

        if (res.table === 'wide') {
            wideExplain.value = res.telemetry
            explainStale.value = { ...explainStale.value, wide: false }
        } else {
            shipmentsExplain.value = res.telemetry
            explainStale.value = { ...explainStale.value, shipments: false }
        }
    } catch (error) {
        if (!isAbortError(error)) {
            explainError.value =
                error instanceof Error ? error.message : 'Unable to capture SQL EXPLAIN telemetry.'
        }
    } finally {
        if (explainController === controller) {
            explainController = null
            isExplaining.value = false
        }
    }
}

function handleInspectSqlExplain(): void {
    const tableKey = activeTableKey.value
    isExplainDrawerOpen.value = true
    const currentSnapshot = tableKey === 'wide' ? wideExplain.value : shipmentsExplain.value
    if (currentSnapshot === null || explainStale.value[tableKey]) {
        void profileTableExplain(buildExplainRequestForTable(tableKey))
    }
}

function handleReprofileExplain(): void {
    const tableKey = activeTableKey.value
    void profileTableExplain(buildExplainRequestForTable(tableKey))
}

function applyPresetToTable(
    table: UseServerTableReturn<StressCells>,
    preset: TorturePresetSpec,
): void {
    table.resetAll()
    if (preset.perPage !== table.queryState.value.per_page) {
        table.setPerPage(preset.perPage)
    }
    for (const [key, value] of Object.entries(preset.filters)) {
        table.setFilter(key, value)
    }
    if (preset.search !== '') {
        table.setSearch(preset.search)
    }
    if (preset.page > 1) {
        table.setPage(preset.page)
    }
}

function triggerTorturePreset(preset: TorturePresetSpec): void {
    activePresetKey.value = preset.key

    const needsModeSwitch =
        preset.paginationMode !== props.stressConfig.pagination_mode ||
        preset.countStrategy !== props.stressConfig.count_strategy

    if (needsModeSwitch) {
        pendingPreset.value = preset
        switchStressMode(
            {
                pagination_mode: preset.paginationMode,
                count_strategy: preset.countStrategy,
            },
            { preservePendingPreset: true },
        )
    } else if (shipmentsTableHandle.value !== null) {
        pendingPreset.value = null
        applyPresetToTable(shipmentsTableHandle.value, preset)
    } else {
        pendingPreset.value = preset
    }

    if (props.datasetStats.seeded) {
        void profileTableExplain(buildPresetExplainRequest(preset))
    }
}

function onShipmentsTableReady(table: UseServerTableReturn<StressCells>): void {
    shipmentsTableHandle.value = table

    if (
        pendingPreset.value !== null &&
        props.stressConfig.pagination_mode === pendingPreset.value.paginationMode &&
        props.stressConfig.count_strategy === pendingPreset.value.countStrategy
    ) {
        const presetToApply = pendingPreset.value
        pendingPreset.value = null
        applyPresetToTable(table, presetToApply)
    }
}

function onShipmentsTableDispose(): void {
    shipmentsTableHandle.value = null
    if (pendingPreset.value === null) {
        activePresetKey.value = null
    }
}

function onWideTableReady(table: UseServerTableReturn<WideCells>): void {
    wideTableHandle.value = table
}

function onWideTableDispose(): void {
    wideTableHandle.value = null
}

const virtualWindow = computed(() => virtualizedTableHandle.value?.virtualWindow.value ?? null)
const virtualChunkStats = computed(
    () => virtualizedTableHandle.value?.virtualChunkStats.value ?? null,
)

function refreshVirtualRenderedRows(): void {
    virtualizedRenderedRows.value =
        virtualizedPanelEl.value?.querySelectorAll('tbody tr').length ?? 0
}

watch(
    [
        virtualizedTableHandle,
        () => virtualWindow.value?.start,
        () => virtualWindow.value?.end,
        () => virtualChunkStats.value?.cachedRows,
    ],
    () => {
        void nextTick(refreshVirtualRenderedRows)
    },
    { flush: 'post' },
)

function onVirtualizedTableReady(table: UseServerTableReturn<VirtualizedCells>): void {
    virtualizedTableHandle.value = table
    // Debug/e2e hook: lets browser tests call table.remeasure() / table.scrollToRow() directly.
    if (typeof window !== 'undefined') {
        ;(window as unknown as { __tabulaVirtualTable?: unknown }).__tabulaVirtualTable = table
    }
}

function onVirtualizedTableDispose(): void {
    virtualizedTableHandle.value = null
    virtualizedRenderedRows.value = 0
    if (typeof window !== 'undefined') {
        delete (window as unknown as { __tabulaVirtualTable?: unknown }).__tabulaVirtualTable
    }
}

function jumpToVirtualRow(index: number): void {
    const handle = virtualizedTableHandle.value
    if (handle === null || !Number.isFinite(index)) {
        return
    }
    handle.scrollToRow(Math.max(0, Math.trunc(index)))
}

function jumpToVirtualTarget(resolve: (total: number) => number): void {
    const total = virtualWindow.value?.total ?? 0
    if (total <= 0) {
        return
    }
    jumpToVirtualRow(resolve(total))
}

function submitVirtualJump(): void {
    const parsed = Number.parseInt(virtualJumpInput.value, 10)
    if (!Number.isFinite(parsed) || parsed < 1) {
        return
    }
    jumpToVirtualRow(parsed - 1)
}

function switchStressMode(
    patch: Partial<Pick<DemoStressConfigState, 'pagination_mode' | 'count_strategy'>>,
    options: { preservePendingPreset?: boolean } = {},
): void {
    if (isSwitchingMode.value) {
        return
    }

    const nextPaginationMode = patch.pagination_mode ?? props.stressConfig.pagination_mode
    const nextCountStrategy = patch.count_strategy ?? props.stressConfig.count_strategy

    if (
        nextPaginationMode === props.stressConfig.pagination_mode &&
        nextCountStrategy === props.stressConfig.count_strategy
    ) {
        return
    }

    if (!options.preservePendingPreset) {
        pendingPreset.value = null
        activePresetKey.value = null
    }

    if (props.stressTable !== null) {
        queryClient?.removeQueries({
            queryKey: [props.stressTable.endpoints.get],
        })
    }

    isSwitchingMode.value = true
    router.post(
        '/demo/stress-test/mode',
        {
            pagination_mode: nextPaginationMode,
            count_strategy: nextCountStrategy,
        },
        {
            preserveScroll: true,
            onError: () => {
                if (options.preservePendingPreset) {
                    pendingPreset.value = null
                }
            },
            onCancel: () => {
                if (options.preservePendingPreset) {
                    pendingPreset.value = null
                }
            },
            onFinish: () => {
                isSwitchingMode.value = false
            },
        },
    )
}

function invalidateTableQueries(): void {
    if (queryClient === null) {
        return
    }
    const shipmentsUrl = props.stressTable?.endpoints.get ?? '/demo/stress-test/shipments'
    void queryClient.invalidateQueries({ queryKey: [shipmentsUrl] })
    if (props.wideMatrixTable) {
        void queryClient.invalidateQueries({ queryKey: [props.wideMatrixTable.endpoints.get] })
    }
}

function onTabKeydown(event: KeyboardEvent, index: number): void {
    const lastIndex = STRESS_LAB_TABS.length - 1
    let targetIndex: number | null = null

    if (event.key === 'ArrowRight') {
        targetIndex = index === lastIndex ? 0 : index + 1
    } else if (event.key === 'ArrowLeft') {
        targetIndex = index === 0 ? lastIndex : index - 1
    } else if (event.key === 'Home') {
        targetIndex = 0
    } else if (event.key === 'End') {
        targetIndex = lastIndex
    }

    if (targetIndex === null) {
        return
    }

    event.preventDefault()
    const nextTab = STRESS_LAB_TABS[targetIndex]
    if (nextTab) {
        activeTab.value = nextTab.key
        if (typeof document !== 'undefined') {
            document.getElementById(`stress-tab-${nextTab.key}`)?.focus()
        }
    }
}

async function copySeedCommand(): Promise<void> {
    if (typeof navigator === 'undefined' || !navigator.clipboard?.writeText) {
        return
    }

    try {
        await navigator.clipboard.writeText(props.seedCommand)
        copiedSeedCommand.value = true
        if (copyResetTimer !== undefined) {
            clearTimeout(copyResetTimer)
        }
        copyResetTimer = setTimeout(() => {
            copiedSeedCommand.value = false
            copyResetTimer = undefined
        }, 1800)
    } catch {
        // Ignore clipboard denial gracefully.
    }
}

async function runBenchmark(): Promise<void> {
    if (!props.datasetStats.seeded || isRunningBenchmark.value || typeof fetch !== 'function') {
        return
    }

    isRunningBenchmark.value = true
    benchmarkError.value = null

    try {
        benchmarkReport.value = await postStressJson(
            '/demo/stress-test/benchmark',
            {},
            isValidBenchmarkReport,
            'Invalid benchmark response payload.',
        )
    } catch (error) {
        benchmarkError.value =
            error instanceof Error ? error.message : 'Unable to execute stress benchmark suite.'
    } finally {
        isRunningBenchmark.value = false
    }
}

function getSwitcherButtonClasses(active: boolean): string {
    const base =
        'inline-flex min-h-8 items-center justify-center rounded-md px-2.5 py-1 text-xs font-medium transition-colors disabled:cursor-wait disabled:opacity-60'

    if (active) {
        return `${base} bg-indigo-600 text-white shadow-2xs`
    }

    return `${base} bg-transparent text-slate-700 hover:bg-white hover:text-slate-950`
}

function getPresetButtonClasses(preset: TorturePresetSpec): string {
    const isActive = activePresetKey.value === preset.key
    const base =
        'flex flex-col items-start rounded-lg border px-3 py-2 text-left transition-colors focus-visible:outline-2 focus-visible:outline-indigo-600'

    if (isActive && preset.tone === 'amber') {
        return `${base} border-amber-400 bg-amber-50 text-amber-950 ring-1 ring-amber-300`
    }
    if (isActive && preset.tone === 'emerald') {
        return `${base} border-emerald-400 bg-emerald-50 text-emerald-950 ring-1 ring-emerald-300`
    }
    if (isActive) {
        return `${base} border-indigo-400 bg-indigo-50 text-indigo-950 ring-1 ring-indigo-300`
    }
    if (preset.tone === 'amber') {
        return `${base} border-amber-200 bg-amber-50/50 text-slate-900 hover:border-amber-300 hover:bg-amber-50`
    }
    if (preset.tone === 'emerald') {
        return `${base} border-emerald-200 bg-emerald-50/50 text-slate-900 hover:border-emerald-300 hover:bg-emerald-50`
    }
    return `${base} border-slate-200 bg-slate-50/70 text-slate-900 hover:border-indigo-200 hover:bg-indigo-50/50`
}
</script>

<template>
    <Head title="1M+ Row Stress-Testing Lab — Tabula Showcase" />

    <section class="space-y-6">
        <header class="space-y-1.5">
            <div class="flex flex-wrap items-center gap-2">
                <span
                    class="inline-flex items-center rounded-md bg-indigo-50 px-2 py-0.5 font-mono text-xs font-medium text-indigo-800 ring-1 ring-inset ring-indigo-200/80"
                >
                    Scale · 1M+ Stress Lab
                </span>
                <span class="text-xs font-medium text-slate-600">
                    10-Table Relational Schema · 50-Col Wide Matrix · SQL EXPLAIN &amp; Waterfall · Chaos, Drift &amp; Race Lab
                </span>
            </div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">
                1M+ Row Stress-Testing Lab
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                High-scale <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">StressShipmentsTable</code>
                and <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">StressWideMatrixTable</code>
                running against an isolated <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">stress</code> SQLite database
                to inspect SQLite <code class="font-mono text-xs">EXPLAIN QUERY PLAN</code>, cursor stability vs. offset drift, burst latency percentiles, and browser render telemetry.
            </p>
        </header>

        <DemoFeatureChecklist
            title="1M+ Row Stress-Testing Lab Feature Coverage"
            :groups="DEMO_PAGE_FEATURES.stressTest"
        />

        <!-- Unseeded Setup Guard -->
        <section
            v-if="!props.datasetStats.seeded"
            data-testid="stress-unseeded-banner"
            role="status"
            aria-label="Stress dataset setup instructions"
            class="rounded-xl border border-amber-300 bg-amber-50/90 p-4 shadow-xs sm:px-5"
        >
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div class="space-y-1">
                    <h2 class="text-sm font-semibold text-amber-950">
                        {{
                            props.datasetStats.ready
                                ? 'Stress schema migrated, but 0 shipment rows are seeded'
                                : 'Stress database is not migrated or seeded yet'
                        }}
                    </h2>
                    <p class="text-xs text-amber-900">
                        Run the recursive CTE seeder inside <code class="font-mono font-semibold">demo/</code> to populate 1,050,000 primary shipments and ~5.35M total relational rows in ~30–50 seconds:
                    </p>
                    <code
                        data-testid="stress-seed-command"
                        class="mt-1 inline-block rounded-md border border-amber-200 bg-white px-2.5 py-1 font-mono text-xs font-medium text-slate-900"
                    >
                        {{ props.seedCommand }}
                    </code>
                </div>

                <button
                    type="button"
                    data-testid="copy-seed-command"
                    class="inline-flex min-h-9 shrink-0 items-center justify-center rounded-lg border border-amber-300 bg-white px-3 py-1.5 text-xs font-semibold text-amber-950 shadow-2xs transition-colors hover:bg-amber-100"
                    @click="copySeedCommand"
                >
                    {{ copiedSeedCommand ? 'Copied command' : 'Copy Seed Command' }}
                </button>
            </div>
        </section>

        <!-- Live Dataset Scale Banner -->
        <section
            data-testid="stress-dataset-stats"
            aria-label="Stress dataset scale telemetry"
            class="space-y-3 rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:p-5"
        >
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h2 class="text-sm font-semibold text-slate-900">
                        Live Relational Dataset Scale
                    </h2>
                    <p class="text-xs text-slate-600">
                        Counts queried directly from the isolated <code class="font-mono text-slate-800">{{ props.datasetStats.connection }}</code> connection across all 10 tables.
                    </p>
                </div>

                <span
                    data-testid="stress-scale-badge"
                    class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-xs font-semibold ring-1 ring-inset"
                    :class="
                        isMillionScale
                            ? 'bg-emerald-50 text-emerald-800 ring-emerald-200/80'
                            : props.datasetStats.seeded
                              ? 'bg-indigo-50 text-indigo-800 ring-indigo-200/80'
                              : 'bg-slate-100 text-slate-700 ring-slate-200'
                    "
                >
                    <span
                        class="size-1.5 rounded-full"
                        :class="
                            isMillionScale
                                ? 'bg-emerald-600'
                                : props.datasetStats.seeded
                                  ? 'bg-indigo-600'
                                  : 'bg-slate-400'
                        "
                        aria-hidden="true"
                    />
                    {{
                        isMillionScale
                            ? '1M+ Scale Verified'
                            : props.datasetStats.seeded
                              ? 'Sample Dataset Seeded'
                              : 'Awaiting Seed'
                    }}
                </span>
            </div>

            <dl class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                <div
                    v-for="stat in datasetStatCards"
                    :key="stat.key"
                    :data-stat-card="stat.key"
                    class="rounded-lg border px-3 py-2.5"
                    :class="
                        stat.emphasize
                            ? 'border-indigo-200 bg-indigo-50/70'
                            : 'border-slate-200/80 bg-slate-50/70'
                    "
                >
                    <dt class="text-xs font-medium text-slate-600">
                        {{ stat.label }}
                    </dt>
                    <dd
                        class="mt-1 font-mono text-base font-semibold tabular-nums"
                        :class="stat.emphasize ? 'text-indigo-950' : 'text-slate-900'"
                    >
                        {{ stat.value }}
                    </dd>
                    <dd class="mt-0.5 text-[11px] text-slate-600">
                        {{ stat.detail }}
                    </dd>
                </div>
            </dl>
        </section>

        <!-- Stress Lab Tab Strip -->
        <div
            data-testid="stress-lab-tabs"
            role="tablist"
            aria-label="Stress-Testing Lab Modules"
            class="flex flex-wrap items-center gap-1.5 rounded-xl border border-slate-200 bg-slate-100/90 p-1.5"
        >
            <button
                v-for="(tab, index) in STRESS_LAB_TABS"
                :id="`stress-tab-${tab.key}`"
                :key="tab.key"
                type="button"
                role="tab"
                :data-stress-tab="tab.key"
                :aria-selected="activeTab === tab.key"
                :aria-controls="`stress-tabpanel-${tab.key}`"
                :tabindex="activeTab === tab.key ? 0 : -1"
                class="inline-flex min-h-9 flex-1 items-center justify-center gap-2 rounded-lg px-3 py-1.5 text-xs font-semibold transition-colors sm:flex-none"
                :class="
                    activeTab === tab.key
                        ? 'bg-white text-indigo-950 shadow-xs ring-1 ring-slate-200/80'
                        : 'text-slate-700 hover:bg-white/70 hover:text-slate-950'
                "
                @click="activeTab = tab.key"
                @keydown="onTabKeydown($event, index)"
            >
                <span>{{ tab.label }}</span>
                <span
                    class="rounded-full px-2 py-0.5 font-mono text-[10px] font-medium"
                    :class="
                        activeTab === tab.key
                            ? 'bg-indigo-50 text-indigo-800'
                            : 'bg-slate-200/80 text-slate-700'
                    "
                >
                    {{ tab.badge }}
                </span>
            </button>
        </div>

        <!-- Live Browser & Server Telemetry HUD + SQL EXPLAIN Drawer (Tabs 1 & 2) -->
        <template v-if="activeTab === 'shipments' || activeTab === 'wide'">
            <StressTelemetryHud
                :table-key="activeTableKey"
                :seeded="props.datasetStats.seeded"
                :debug-telemetry="activeDebugTelemetry"
                :explain-telemetry="activeExplainTelemetry"
                :is-explaining="isExplaining"
                :explain-error="explainError"
                @inspect="handleInspectSqlExplain"
                @update:browser-metrics="browserMetrics = $event"
            />

            <StressExplainDrawer
                :open="isExplainDrawerOpen"
                :table-key="activeTableKey"
                :telemetry="activeExplainTelemetry"
                :is-loading="isExplaining"
                :error="explainError"
                @close="isExplainDrawerOpen = false"
                @reprofile="handleReprofileExplain"
            />
        </template>

        <!-- Tab 1: 1.05M Shipments -->
        <div
            v-if="activeTab === 'shipments'"
            id="stress-tabpanel-shipments"
            data-testid="stress-tabpanel-shipments"
            role="tabpanel"
            aria-labelledby="stress-tab-shipments"
            class="space-y-6"
        >
            <!-- 1-Click Torture Presets Strip -->
            <section
                data-testid="stress-torture-presets"
                aria-label="1-Click Torture Presets"
                class="space-y-3 rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:px-5"
            >
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h2 class="text-sm font-semibold text-slate-900">
                            1-Click Torture Presets
                        </h2>
                        <p class="text-xs text-slate-600">
                            Reconfigure pagination, jump to deep offsets, trigger 5-relation fan-outs, or inspect all 12 adversarial edge rows and profile their <code class="font-mono">EXPLAIN</code> plan immediately.
                        </p>
                    </div>
                    <span
                        v-if="pendingPreset !== null"
                        role="status"
                        class="rounded-full bg-indigo-50 px-2.5 py-0.5 font-mono text-[11px] font-medium text-indigo-800"
                    >
                        Applying {{ pendingPreset.label }}…
                    </span>
                </div>

                <div class="grid grid-cols-1 gap-2.5 sm:grid-cols-2 lg:grid-cols-5">
                    <button
                        v-for="preset in TORTURE_PRESETS"
                        :key="preset.key"
                        type="button"
                        :data-torture-preset="preset.key"
                        :disabled="isSwitchingMode"
                        :class="getPresetButtonClasses(preset)"
                        @click="triggerTorturePreset(preset)"
                    >
                        <span class="text-xs font-semibold">{{ preset.label }}</span>
                        <span class="mt-0.5 font-mono text-[11px] text-slate-600">
                            {{ preset.subtitle }}
                        </span>
                    </button>
                </div>
            </section>

            <!-- Runtime Architecture & Layout Controls -->
            <section
                data-testid="stress-mode-controls"
                aria-label="Runtime pagination, count strategy, and layout controls"
                class="space-y-3 rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:px-5"
            >
                <div class="flex flex-wrap items-start justify-between gap-4">
                    <div class="flex flex-wrap items-center gap-x-6 gap-y-3">
                        <div class="space-y-1.5">
                            <span class="block text-xs font-medium text-slate-600">
                                Pagination Mode
                            </span>
                            <div
                                role="group"
                                aria-label="Pagination mode"
                                class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-1"
                            >
                                <button
                                    v-for="mode in props.stressConfig.allowed_pagination_modes"
                                    :key="mode"
                                    type="button"
                                    data-stress-control="pagination_mode"
                                    :data-stress-value="mode"
                                    :aria-pressed="props.stressConfig.pagination_mode === mode"
                                    :disabled="isSwitchingMode"
                                    :class="
                                        getSwitcherButtonClasses(
                                            props.stressConfig.pagination_mode === mode,
                                        )
                                    "
                                    @click="switchStressMode({ pagination_mode: mode })"
                                >
                                    {{ PAGINATION_LABELS[mode] ?? mode }}
                                </button>
                            </div>
                        </div>

                        <div class="space-y-1.5">
                            <span class="block text-xs font-medium text-slate-600">
                                Count Strategy
                            </span>
                            <div
                                role="group"
                                aria-label="Count strategy"
                                class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-1"
                            >
                                <button
                                    v-for="strategy in props.stressConfig.allowed_count_strategies"
                                    :key="strategy"
                                    type="button"
                                    data-stress-control="count_strategy"
                                    :data-stress-value="strategy"
                                    :aria-pressed="props.stressConfig.count_strategy === strategy"
                                    :disabled="isSwitchingMode"
                                    :class="
                                        getSwitcherButtonClasses(
                                            props.stressConfig.count_strategy === strategy,
                                        )
                                    "
                                    @click="switchStressMode({ count_strategy: strategy })"
                                >
                                    {{ COUNT_STRATEGY_LABELS[strategy] ?? strategy }}
                                </button>
                            </div>
                        </div>

                        <div class="space-y-1.5">
                            <span class="block text-xs font-medium text-slate-600">
                                Container Max Height
                            </span>
                            <div
                                role="group"
                                aria-label="Container max height"
                                class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-1"
                            >
                                <button
                                    v-for="opt in MAX_HEIGHT_OPTIONS"
                                    :key="String(opt.value)"
                                    type="button"
                                    :data-stress-max-height="opt.value ?? 'null'"
                                    :aria-pressed="shipmentsMaxHeight === opt.value"
                                    :class="getSwitcherButtonClasses(shipmentsMaxHeight === opt.value)"
                                    @click="shipmentsMaxHeight = opt.value"
                                >
                                    {{ opt.label }}
                                </button>
                            </div>
                        </div>

                        <div class="space-y-1.5">
                            <span class="block text-xs font-medium text-slate-600">
                                Top Scrollbar
                            </span>
                            <button
                                type="button"
                                role="switch"
                                data-testid="stress-top-scrollbar-toggle"
                                :aria-checked="shipmentsTopScrollbar"
                                aria-label="Top horizontal scrollbar"
                                class="inline-flex min-h-9 items-center gap-2 rounded-lg border px-3 py-1 text-xs font-medium transition-colors"
                                :class="
                                    shipmentsTopScrollbar
                                        ? 'border-indigo-200 bg-indigo-50 text-indigo-900 hover:bg-indigo-100'
                                        : 'border-slate-200 bg-slate-100/80 text-slate-700 hover:bg-slate-200/70'
                                "
                                @click="shipmentsTopScrollbar = !shipmentsTopScrollbar"
                            >
                                <span
                                    class="size-2 rounded-full"
                                    :class="shipmentsTopScrollbar ? 'bg-indigo-600' : 'bg-slate-400'"
                                    aria-hidden="true"
                                />
                                <span>{{ shipmentsTopScrollbar ? 'On' : 'Off' }}</span>
                            </button>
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

                <div
                    data-testid="stress-mode-guidance"
                    class="flex flex-wrap items-center gap-2 rounded-lg border px-3 py-2 text-xs"
                    :class="
                        isOffsetOrExactMode
                            ? 'border-amber-200 bg-amber-50/80 text-amber-950'
                            : 'border-emerald-200 bg-emerald-50/70 text-emerald-950'
                    "
                >
                    <span
                        class="inline-flex shrink-0 items-center rounded-full px-2 py-0.5 font-mono text-[11px] font-semibold"
                        :class="
                            isOffsetOrExactMode
                                ? 'bg-amber-100 text-amber-900'
                                : 'bg-emerald-100 text-emerald-900'
                        "
                    >
                        {{
                            isOffsetExactPair
                                ? 'Full-Scan Alert (Offset + Exact)'
                                : isOffsetOrExactMode
                                  ? 'Count/Offset Cost Active'
                                  : 'Sub-10ms O(log N) Path'
                        }}
                    </span>
                    <span>
                        <template v-if="isOffsetExactPair">
                            <strong>Offset + Exact</strong> forces a full-table <code class="font-mono">COUNT(*)</code> scan and deep <code class="font-mono">OFFSET</code> row skipping at 1M+ rows, whereas <strong>Cursor + Capped</strong> avoids full counts and stays sub-10ms via B-Tree keyset seeking.
                        </template>
                        <template v-else-if="props.stressConfig.count_strategy === 'exact'">
                            <strong>Exact</strong> executes an uncached <code class="font-mono">COUNT(*)</code> across matching rows whenever pagination metadata needs totals; switch to <strong>Cursor + Capped</strong> for constant-cost keyset navigation.
                        </template>
                        <template v-else-if="props.stressConfig.pagination_mode === 'offset'">
                            <strong>Offset</strong> pagination enables numbered page jumps, while <strong>Cursor + Capped</strong> preserves sub-10ms keyset seeking across 1M+ rows.
                        </template>
                        <template v-else>
                            <strong>Cursor + Capped</strong> (and <strong>Simple</strong>) skips uncached full-table <code class="font-mono">COUNT(*)</code> scans and uses indexed keyset seeking instead of deep <code class="font-mono">OFFSET</code> scans.
                        </template>
                    </span>
                </div>
            </section>

            <!-- Primary High-Scale Tabula DataTable -->
            <DataTable
                v-if="props.stressTable !== null"
                :key="tableInstanceKey"
                :initial="props.stressTable"
                :options="shipmentsTableOptions"
                :transport="props.transport"
                :max-height="shipmentsMaxHeight"
                :top-scrollbar="shipmentsTopScrollbar"
            >
                <template #toolbar-actions="{ table }">
                    <StressTableBridge
                        :table="table"
                        @ready="onShipmentsTableReady"
                        @dispose="onShipmentsTableDispose"
                    />
                </template>
            </DataTable>

            <div
                v-else
                data-testid="stress-table-not-ready"
                class="rounded-xl border border-dashed border-slate-300 bg-white p-8 text-center shadow-2xs"
            >
                <h2 class="text-sm font-semibold text-slate-900">
                    Stress Shipments Table Not Initialized
                </h2>
                <p class="mx-auto mt-1 max-w-xl text-xs text-slate-600">
                    The <code class="font-mono text-slate-800">stress_shipments</code> schema does not exist yet on the <code class="font-mono text-slate-800">stress</code> connection. Run <code class="font-mono text-slate-800">{{ props.seedCommand }}</code> inside <code class="font-mono text-slate-800">demo/</code> and reload this page.
                </p>
            </div>

            <!-- Live 5-Workload Server Benchmark Runner -->
            <section
                data-testid="stress-benchmark-runner"
                aria-label="Live server benchmark runner"
                class="space-y-4 rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:p-5"
            >
                <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <div class="space-y-0.5">
                        <h2 class="text-sm font-semibold text-slate-900">
                            Live 5-Workload Server Benchmark
                        </h2>
                        <p class="text-xs text-slate-600">
                            Executes 5 real Tabula queries and relation hydrations directly against the <code class="font-mono text-slate-800">stress</code> database using <code class="font-mono text-slate-800">hrtime(true)</code> and SQL query logging.
                        </p>
                    </div>

                    <button
                        type="button"
                        data-testid="run-stress-benchmark"
                        :disabled="!props.datasetStats.seeded || isRunningBenchmark"
                        class="inline-flex min-h-9 shrink-0 items-center justify-center gap-2 rounded-lg bg-indigo-600 px-3.5 py-1.5 text-xs font-semibold text-white shadow-xs transition-colors hover:bg-indigo-700 disabled:cursor-not-allowed disabled:bg-slate-300 disabled:text-slate-600"
                        @click="runBenchmark"
                    >
                        <span
                            v-if="isRunningBenchmark"
                            class="size-2 animate-pulse rounded-full bg-white"
                            aria-hidden="true"
                        />
                        {{ isRunningBenchmark ? 'Running 5 workloads…' : 'Run 5-Query Stress Benchmark' }}
                    </button>
                </div>

                <div
                    v-if="benchmarkError !== null"
                    data-testid="stress-benchmark-error"
                    role="alert"
                    class="rounded-lg border border-rose-200 bg-rose-50 px-3.5 py-2.5 text-xs font-medium text-rose-900"
                >
                    {{ benchmarkError }}
                </div>

                <div v-if="benchmarkReport !== null" data-testid="stress-benchmark-results" class="space-y-3">
                    <div
                        class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-indigo-200/80 bg-indigo-50/70 px-3.5 py-2 text-xs text-indigo-950"
                    >
                        <div class="flex flex-wrap items-center gap-4 font-mono tabular-nums">
                            <span>
                                Total duration:
                                <strong>{{
                                    isFiniteNumber(benchmarkReport.total_duration_ms)
                                        ? formatDurationMs(benchmarkReport.total_duration_ms)
                                        : '—'
                                }}</strong>
                            </span>
                            <span>
                                Total queries: <strong>{{ benchmarkReport.total_queries }}</strong>
                            </span>
                        </div>
                        <span class="font-mono text-[11px] text-indigo-800">
                            Ran at {{ benchmarkReport.ran_at }}
                        </span>
                    </div>

                    <div class="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-5">
                        <article
                            v-for="item in benchmarkReport.benchmarks"
                            :key="item.key"
                            :data-benchmark-key="item.key"
                            class="flex flex-col justify-between rounded-lg border border-slate-200 bg-slate-50/60 p-3"
                        >
                            <div class="space-y-1">
                                <h3 class="text-xs font-semibold text-slate-900">
                                    {{ item.label }}
                                </h3>
                                <p class="text-[11px] leading-relaxed text-slate-600">
                                    {{ item.description }}
                                </p>
                            </div>

                            <dl class="mt-3 flex flex-wrap items-center justify-between gap-2 border-t border-slate-200/80 pt-2 font-mono text-[11px] tabular-nums">
                                <div>
                                    <dt class="sr-only">Duration</dt>
                                    <dd class="font-semibold text-indigo-800">
                                        {{
                                            isFiniteNumber(item.duration_ms)
                                                ? formatDurationMs(item.duration_ms)
                                                : '—'
                                        }}
                                    </dd>
                                </div>
                                <div class="flex items-center gap-2 text-slate-700">
                                    <dt class="sr-only">Queries and rows</dt>
                                    <dd>{{ item.query_count }} SQL</dd>
                                    <dd>· {{ item.rows_returned }} row{{ item.rows_returned === 1 ? '' : 's' }}</dd>
                                </div>
                            </dl>
                        </article>
                    </div>
                </div>
            </section>
        </div>

        <!-- Tab 2: Wide 50-Column Matrix -->
        <div
            v-else-if="activeTab === 'wide'"
            id="stress-tabpanel-wide"
            data-testid="stress-tabpanel-wide"
            role="tabpanel"
            aria-labelledby="stress-tab-wide"
            class="space-y-4"
        >
            <section class="rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:px-5">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h2 class="text-sm font-semibold text-slate-900">
                            50-Column Wide Matrix (<code class="font-mono text-xs text-slate-800">StressWideMatrixTable</code>)
                        </h2>
                        <p class="text-xs text-slate-600">
                            Streams via <code class="font-mono text-slate-800">Inertia::defer()</code> with an 8×8 <code class="font-mono text-slate-800">&lt;TableSkeleton&gt;</code> fallback, 2 Left-pinned (<code class="font-mono">reference_code</code>, <code class="font-mono">organization_name</code>) + 2 Right-pinned (<code class="font-mono">declared_value_cents</code>, <code class="font-mono">status</code>) columns, synchronized top horizontal scrollbar, and <code class="font-mono">520px</code> sticky container height.
                        </p>
                    </div>
                    <span
                        data-testid="wide-matrix-deferred-status"
                        class="rounded-full px-2.5 py-0.5 font-mono text-[11px] font-semibold ring-1 ring-inset"
                        :class="
                            props.wideMatrixTable === undefined
                                ? 'bg-amber-50 text-amber-900 ring-amber-200'
                                : props.wideMatrixTable === null
                                  ? 'bg-slate-100 text-slate-700 ring-slate-200'
                                  : 'bg-emerald-50 text-emerald-800 ring-emerald-200'
                        "
                    >
                        {{
                            props.wideMatrixTable === undefined
                                ? 'Streaming Deferred Prop…'
                                : props.wideMatrixTable === null
                                  ? 'Not Initialized'
                                  : '50 Columns Hydrated'
                        }}
                    </span>
                </div>
            </section>

            <div
                v-if="props.wideMatrixTable === null"
                data-testid="wide-matrix-not-ready"
                class="rounded-xl border border-dashed border-slate-300 bg-white p-8 text-center shadow-2xs"
            >
                <h3 class="text-sm font-semibold text-slate-900">
                    Wide 50-Column Matrix Not Initialized
                </h3>
                <p class="mx-auto mt-1 max-w-xl text-xs text-slate-600">
                    Run <code class="font-mono text-slate-800">{{ props.seedCommand }}</code> inside <code class="font-mono text-slate-800">demo/</code> and reload this page to hydrate the 50-column stress matrix.
                </p>
            </div>

            <DataTable
                v-else
                :initial="props.wideMatrixTable"
                :options="wideTableOptions"
                :transport="props.wideTransport"
                :skeleton-rows="8"
                :skeleton-columns="8"
                max-height="520px"
                :top-scrollbar="true"
            >
                <template #toolbar-actions="{ table }">
                    <StressTableBridge
                        :table="table"
                        @ready="onWideTableReady"
                        @dispose="onWideTableDispose"
                    />
                </template>
            </DataTable>
        </div>

        <!-- Tab 4: All Rows (Virtualized) -->
        <div
            v-else-if="activeTab === 'virtualized'"
            id="stress-tabpanel-virtualized"
            ref="virtualizedPanelEl"
            data-testid="stress-tabpanel-virtualized"
            role="tabpanel"
            aria-labelledby="stress-tab-virtualized"
            class="space-y-4"
        >
            <section class="rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:px-5">
                <h2 class="text-sm font-semibold text-slate-900">
                    All Rows, Virtualized (<code class="font-mono text-xs text-slate-800">StressVirtualizedShipmentsTable</code>)
                </h2>
                <p class="text-xs text-slate-600">
                    Unpaginated <code class="font-mono">virtualize(true, chunkSize: 200, rowHeight: 60)</code>: the scrollbar spans every row while only the visible window is rendered and chunks load on demand via <code class="font-mono">range_offset</code>/<code class="font-mono">range_limit</code>.
                </p>

                <div
                    data-testid="virtual-quick-jump"
                    class="mt-3 flex flex-wrap items-center gap-2"
                >
                    <span class="text-xs font-semibold text-slate-700">Quick Jump</span>
                    <button
                        v-for="target in VIRTUAL_JUMP_TARGETS"
                        :key="target.key"
                        type="button"
                        :data-virtual-jump="target.key"
                        :disabled="virtualizedTableHandle === null"
                        class="rounded-md border border-slate-300 bg-white px-2.5 py-1 text-xs font-medium text-slate-800 hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-50"
                        @click="jumpToVirtualTarget(target.resolve)"
                    >
                        {{ target.label }}
                    </button>
                    <form class="flex items-center gap-1.5" @submit.prevent="submitVirtualJump">
                        <label for="virtual-jump-row" class="text-xs text-slate-600">Jump to Row #</label>
                        <input
                            id="virtual-jump-row"
                            v-model="virtualJumpInput"
                            data-testid="virtual-jump-input"
                            type="number"
                            min="1"
                            inputmode="numeric"
                            class="w-28 rounded-md border border-slate-300 px-2 py-1 font-mono text-xs tabular-nums"
                        />
                        <button
                            type="submit"
                            data-testid="virtual-jump-go"
                            :disabled="virtualizedTableHandle === null"
                            class="rounded-md bg-slate-900 px-2.5 py-1 text-xs font-medium text-white hover:bg-slate-700 disabled:cursor-not-allowed disabled:opacity-50"
                        >
                            Go
                        </button>
                    </form>
                </div>

                <dl
                    data-testid="virtual-telemetry"
                    aria-live="off"
                    class="mt-3 grid grid-cols-2 gap-2 font-mono text-[11px] text-slate-700 sm:grid-cols-5"
                >
                    <div class="rounded-md bg-slate-50 px-2.5 py-1.5">
                        <dt class="text-slate-500">Window</dt>
                        <dd data-testid="virtual-telemetry-window" class="tabular-nums">
                            {{ formatNumber(virtualWindow?.start ?? 0) }}–{{ formatNumber(virtualWindow?.end ?? 0) }}
                            of {{ formatNumber(virtualWindow?.total ?? 0) }}
                        </dd>
                    </div>
                    <div class="rounded-md bg-slate-50 px-2.5 py-1.5">
                        <dt class="text-slate-500">Chunks</dt>
                        <dd data-testid="virtual-telemetry-chunks" class="tabular-nums">
                            {{ virtualChunkStats?.loadedChunks ?? 0 }} loaded · {{ virtualChunkStats?.inflight ?? 0 }} inflight
                        </dd>
                    </div>
                    <div class="rounded-md bg-slate-50 px-2.5 py-1.5">
                        <dt class="text-slate-500">Cached Rows</dt>
                        <dd data-testid="virtual-telemetry-cached" class="tabular-nums">
                            {{ formatNumber(virtualChunkStats?.cachedRows ?? 0) }}
                        </dd>
                    </div>
                    <div class="rounded-md bg-slate-50 px-2.5 py-1.5">
                        <dt class="text-slate-500">Rendered &lt;tr&gt;</dt>
                        <dd data-testid="virtual-telemetry-dom-rows" class="tabular-nums">
                            {{ virtualizedRenderedRows }}
                        </dd>
                    </div>
                    <div class="rounded-md bg-slate-50 px-2.5 py-1.5">
                        <dt class="text-slate-500">maxHeight</dt>
                        <dd data-testid="virtual-telemetry-max-height">{{ VIRTUAL_MAX_HEIGHT }}</dd>
                    </div>
                </dl>
            </section>

            <div
                v-if="props.virtualizedTable === null"
                data-testid="virtualized-not-ready"
                class="rounded-xl border border-dashed border-slate-300 bg-white p-8 text-center shadow-2xs"
            >
                <p class="text-xs text-slate-600">
                    Run <code class="font-mono text-slate-800">{{ props.seedCommand }}</code> inside <code class="font-mono text-slate-800">demo/</code> and reload to hydrate the virtualized table.
                </p>
            </div>

            <DataTable
                v-else
                :initial="props.virtualizedTable"
                :transport="props.virtualizedTransport"
                :skeleton-rows="10"
                :skeleton-columns="8"
            >
                <template #toolbar-actions="{ table }">
                    <StressTableBridge
                        :table="table"
                        @ready="onVirtualizedTableReady"
                        @dispose="onVirtualizedTableDispose"
                    />
                </template>
            </DataTable>
        </div>

        <!-- Tab 3: Chaos, Drift & Race Lab -->
        <div
            v-else
            id="stress-tabpanel-chaos"
            data-testid="stress-tabpanel-chaos"
            role="tabpanel"
            aria-labelledby="stress-tab-chaos"
        >
            <StressChaosLab
                :seeded="props.datasetStats.seeded"
                :latest-benchmark="benchmarkReport"
                :latest-explain="activeExplainTelemetry ?? shipmentsExplain ?? wideExplain"
                :browser-metrics="browserMetrics"
                @mutations-changed="invalidateTableQueries"
            />
        </div>
    </section>
</template>

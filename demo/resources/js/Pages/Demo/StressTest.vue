<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3'
import { VUE_QUERY_CLIENT, useQueryClient, type QueryClient } from '@tanstack/vue-query'
import { computed, inject, onScopeDispose, shallowRef, watch } from 'vue'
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
    StressCountStrategy,
    StressPaginationMode,
    StressTelemetrySnapshot,
    StressTorturePresetKey,
    TabulaCellRecord,
} from '@/types/demo'
import type { StressShipmentsTableCells } from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type StressCells = TabulaCellRecord<StressShipmentsTableCells>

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
    datasetStats: DemoStressDatasetStats
    stressConfig: DemoStressConfigState
    seedCommand: string
    transport?: TableTransport<TableRow<StressCells>> | undefined
}>()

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

const isSwitchingMode = shallowRef(false)
const isRunningBenchmark = shallowRef(false)
const benchmarkReport = shallowRef<DemoStressBenchmarkReport | null>(null)
const benchmarkError = shallowRef<string | null>(null)
const copiedSeedCommand = shallowRef(false)

const shipmentsMaxHeight = shallowRef<'540px' | null>('540px')
const shipmentsTopScrollbar = shallowRef<boolean>(props.stressTable?.schema.top_scrollbar ?? true)

const shipmentsTelemetry = shallowRef<TableDebugTelemetry | null>(null)

const shipmentsExplain = shallowRef<StressTelemetrySnapshot | null>(null)
const explainStale = shallowRef(false)
const isExplaining = shallowRef(false)
const explainError = shallowRef<string | null>(null)
const isExplainDrawerOpen = shallowRef(false)

const activePresetKey = shallowRef<StressTorturePresetKey | null>(null)
const pendingPreset = shallowRef<TorturePresetSpec | null>(null)

const shipmentsTableHandle = shallowRef<UseServerTableReturn<StressCells> | null>(null)

let copyResetTimer: ReturnType<typeof setTimeout> | undefined
let explainController: AbortController | null = null

watch(
    [() => props.stressTable, () => props.stressConfig],
    ([nextTable]) => {
        shipmentsTelemetry.value = readDebugTelemetry(nextTable)
        if (shipmentsExplain.value !== null) {
            explainStale.value = true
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
                explainStale.value = true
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

function buildExplainRequest(): DemoStressExplainRequest {
    const state = shipmentsTableHandle.value?.queryState.value ?? props.stressTable?.state
    const firstSort = state?.sort[0]
    const filters = cleanActiveFilters(state?.filters)

    return {
        table: 'shipments',
        pagination_mode: props.stressConfig.pagination_mode,
        count_strategy: props.stressConfig.count_strategy,
        sort: firstSort?.column ?? 'id',
        direction: firstSort?.direction ?? 'desc',
        search: state !== undefined && state.search !== '' ? state.search : null,
        filters,
        tab: state?.tab ?? null,
        page: state?.page ?? 1,
        per_page: state?.per_page ?? 25,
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

        shipmentsExplain.value = res.telemetry
        explainStale.value = false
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
    isExplainDrawerOpen.value = true
    if (shipmentsExplain.value === null || explainStale.value) {
        void profileTableExplain(buildExplainRequest())
    }
}

function handleReprofileExplain(): void {
    void profileTableExplain(buildExplainRequest())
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
    <Head title="1.05M Shipments & Plans — Tabula Showcase" />

    <section class="space-y-5">
        <header class="flex flex-wrap items-start justify-between gap-3">
            <div class="space-y-1">
                <div class="flex flex-wrap items-center gap-2">
                    <span
                        class="inline-flex items-center rounded-md bg-indigo-50 px-2 py-0.5 font-mono text-xs font-medium text-indigo-800 ring-1 ring-inset ring-indigo-200/80"
                    >
                        Scale · 1.05M Shipments
                    </span>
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
                <h1 class="text-2xl font-semibold tracking-tight text-slate-900">
                    1.05M Shipments &amp; Query Plans
                </h1>
                <p class="max-w-3xl text-sm text-slate-600">
                    High-scale <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">StressShipmentsTable</code>
                    comparing cursor keyset vs. offset pagination, count strategies, SQLite
                    <code class="font-mono text-xs">EXPLAIN QUERY PLAN</code>, and 1-click torture presets.
                </p>
            </div>
        </header>

        <DemoFeatureChecklist
            title="1.05M Shipments & Plans Feature Coverage"
            :groups="DEMO_PAGE_FEATURES.stressTest"
        />

        <!-- Unseeded Setup Guard -->
        <section
            v-if="!props.datasetStats.seeded"
            data-testid="stress-unseeded-banner"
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
                <span
                    data-testid="copy-seed-command-status"
                    role="status"
                    aria-live="polite"
                    class="sr-only"
                >
                    {{ copiedSeedCommand ? 'Seed command copied to clipboard.' : '' }}
                </span>
            </div>
        </section>

        <!-- Slim Runtime Architecture & Layout Controls (above DataTable) -->
        <section
            data-testid="stress-mode-controls"
            aria-label="Runtime pagination, count strategy, and layout controls"
            class="space-y-2.5 rounded-xl border border-slate-200 bg-white p-3.5 shadow-xs sm:px-4"
        >
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="flex flex-wrap items-center gap-x-5 gap-y-2.5">
                    <div class="space-y-1">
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

                    <div class="space-y-1">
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

                    <div class="space-y-1">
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

                    <div class="space-y-1">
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
                class="flex flex-wrap items-center gap-2 rounded-lg border px-3 py-1.5 text-xs"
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

        <!-- Primary High-Scale Tabula DataTable Above the Fold -->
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

        <!-- Secondary Telemetry & Stress Tools Below DataTable -->
        <StressTelemetryHud
            table-key="shipments"
            :seeded="props.datasetStats.seeded"
            :debug-telemetry="shipmentsTelemetry"
            :explain-telemetry="shipmentsExplain"
            :is-explaining="isExplaining"
            :explain-error="explainError"
            @inspect="handleInspectSqlExplain"
        />

        <StressExplainDrawer
            :open="isExplainDrawerOpen"
            table-key="shipments"
            :telemetry="shipmentsExplain"
            :is-loading="isExplaining"
            :error="explainError"
            @close="isExplainDrawerOpen = false"
            @reprofile="handleReprofileExplain"
        />

        <!-- 1-Click Torture Presets Disclosure -->
        <details
            class="rounded-xl border border-slate-200 bg-white shadow-xs"
        >
            <summary
                class="flex cursor-pointer list-none items-center justify-between gap-3 px-4 py-3 text-sm font-semibold text-slate-900 sm:px-5"
            >
                <span>1-Click Torture Presets &amp; Deep-Offset Triggers</span>
                <span class="text-xs font-normal text-slate-500">5 query plans</span>
            </summary>

            <section
                data-testid="stress-torture-presets"
                aria-label="1-Click Torture Presets"
                class="space-y-3 border-t border-slate-200 p-4 sm:px-5"
            >
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <p class="text-xs text-slate-600">
                        Reconfigure pagination, jump to deep offsets, trigger 5-relation fan-outs, or inspect all 12 adversarial edge rows and profile their <code class="font-mono">EXPLAIN</code> plan immediately.
                    </p>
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
        </details>

        <!-- Live 5-Workload Server Benchmark Runner Disclosure -->
        <details
            class="rounded-xl border border-slate-200 bg-white shadow-xs"
        >
            <summary
                class="flex cursor-pointer list-none items-center justify-between gap-3 px-4 py-3 text-sm font-semibold text-slate-900 sm:px-5"
            >
                <span>Live 5-Workload Server Benchmark</span>
                <span class="text-xs font-normal text-slate-500">SQLite hrtime + query counts</span>
            </summary>

            <section
                data-testid="stress-benchmark-runner"
                aria-label="Live server benchmark runner"
                class="space-y-4 border-t border-slate-200 p-4 sm:p-5"
            >
                <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <p class="text-xs text-slate-600">
                        Executes 5 real Tabula queries and relation hydrations directly against the <code class="font-mono text-slate-800">stress</code> database using <code class="font-mono text-slate-800">hrtime(true)</code> and SQL query logging.
                    </p>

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
        </details>

        <!-- Live Relational Dataset Scale Disclosure -->
        <details
            class="rounded-xl border border-slate-200 bg-white shadow-xs"
        >
            <summary
                class="flex cursor-pointer list-none items-center justify-between gap-3 px-4 py-3 text-sm font-semibold text-slate-900 sm:px-5"
            >
                <span>Live Relational Dataset Scale (10 Tables)</span>
                <span class="font-mono text-xs font-normal text-slate-500">
                    {{ formatNumber(props.datasetStats.total_rows) }} total rows
                </span>
            </summary>

            <section
                data-testid="stress-dataset-stats"
                aria-label="Stress dataset scale telemetry"
                class="space-y-3 border-t border-slate-200 p-4 sm:p-5"
            >
                <p class="text-xs text-slate-600">
                    Counts queried directly from the isolated <code class="font-mono text-slate-800">{{ props.datasetStats.connection }}</code> connection across all 10 tables.
                </p>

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
        </details>
    </section>
</template>

<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3'
import { VUE_QUERY_CLIENT, useQueryClient, type QueryClient } from '@tanstack/vue-query'
import { computed, inject, onScopeDispose, shallowRef, watch } from 'vue'
import {
    DataTable,
    createDefaultHttpClient,
    type TableDebugTelemetry,
    type TableHttpRequest,
    type TableInitialPayload,
    type TableRow,
    type TableTransport,
    type UseServerTableOptions,
} from '@tabula'
import DemoFeatureChecklist from '@/components/DemoFeatureChecklist.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import type {
    DemoStressBenchmarkItem,
    DemoStressBenchmarkReport,
    DemoStressConfigState,
    DemoStressDatasetStats,
    StressCountStrategy,
    StressPaginationMode,
    TabulaCellRecord,
} from '@/types/demo'
import type { StressShipmentsTableCells } from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type StressCells = TabulaCellRecord<StressShipmentsTableCells>

const props = defineProps<{
    stressTable: TableInitialPayload<StressCells> | null
    datasetStats: DemoStressDatasetStats
    stressConfig: DemoStressConfigState
    seedCommand: string
    transport?: TableTransport<TableRow<StressCells>> | undefined
}>()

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

const NUMBER_FORMATTER = new Intl.NumberFormat('en-US')

const queryClient: QueryClient | null =
    inject<QueryClient | null>(VUE_QUERY_CLIENT, null) !== null ? useQueryClient() : null

const defaultHttpClient = createDefaultHttpClient()

const isSwitchingMode = shallowRef(false)
const isRunningBenchmark = shallowRef(false)
const benchmarkReport = shallowRef<DemoStressBenchmarkReport | null>(null)
const benchmarkError = shallowRef<string | null>(null)
const copiedSeedCommand = shallowRef(false)
const latestTelemetry = shallowRef<TableDebugTelemetry | null>(null)

let copyResetTimer: ReturnType<typeof setTimeout> | undefined

watch(
    () => props.stressTable,
    (nextTable) => {
        latestTelemetry.value = readDebugTelemetry(nextTable)
    },
    { immediate: true },
)

onScopeDispose(() => {
    if (copyResetTimer !== undefined) {
        clearTimeout(copyResetTimer)
        copyResetTimer = undefined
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
        detail: props.datasetStats.db_size_bytes === null ? 'Ephemeral memory DB' : 'WAL + 14 B-Tree indexes',
        emphasize: false,
    },
])

function formatNumber(value: number): string {
    return NUMBER_FORMATTER.format(value)
}

function formatBytes(bytes: number | null): string {
    if (bytes === null) {
        return 'in-memory'
    }
    if (bytes < 1024) {
        return `${bytes} B`
    }
    if (bytes < 1024 * 1024) {
        return `${(bytes / 1024).toFixed(1)} KB`
    }
    if (bytes < 1024 * 1024 * 1024) {
        return `${(bytes / (1024 * 1024)).toFixed(1)} MB`
    }
    return `${(bytes / (1024 * 1024 * 1024)).toFixed(2)} GB`
}

function formatDurationMs(ms: number): string {
    return `${ms.toFixed(ms >= 100 ? 1 : 2)} ms`
}

function extractXsrfToken(): string | null {
    if (typeof document === 'undefined' || typeof document.cookie !== 'string') {
        return null
    }
    for (const cookie of document.cookie.split(';')) {
        const idx = cookie.indexOf('=')
        if (idx === -1) {
            continue
        }
        if (cookie.slice(0, idx).trim() !== 'XSRF-TOKEN') {
            continue
        }
        const value = cookie.slice(idx + 1).trim()
        if (value === '') {
            return null
        }
        try {
            return decodeURIComponent(value)
        } catch {
            return value
        }
    }
    return null
}

function appendStressQueryParams(url: string, config: DemoStressConfigState): string {
    const hashIndex = url.indexOf('#')
    const base = hashIndex !== -1 ? url.slice(0, hashIndex) : url
    const hash = hashIndex !== -1 ? url.slice(hashIndex) : ''
    const queryIndex = base.indexOf('?')
    const path = queryIndex !== -1 ? base.slice(0, queryIndex) : base
    const rawQuery = queryIndex !== -1 ? base.slice(queryIndex + 1) : ''

    const params = new URLSearchParams(rawQuery)
    params.set('pagination_mode', config.pagination_mode)
    params.set('count_strategy', config.count_strategy)

    const formatted = params.toString().replace(/%5B/gi, '[').replace(/%5D/gi, ']')
    return `${path}?${formatted}${hash}`
}

function isRecord(value: unknown): value is Record<string, unknown> {
    return value !== null && typeof value === 'object' && !Array.isArray(value)
}

function isFiniteNumber(value: unknown): value is number {
    return typeof value === 'number' && Number.isFinite(value)
}

function isValidBenchmarkItem(value: unknown): value is DemoStressBenchmarkItem {
    if (!isRecord(value)) {
        return false
    }

    return (
        typeof value.key === 'string' &&
        typeof value.label === 'string' &&
        typeof value.description === 'string' &&
        isFiniteNumber(value.duration_ms) &&
        isFiniteNumber(value.query_count) &&
        isFiniteNumber(value.rows_returned)
    )
}

function isValidBenchmarkReport(value: unknown): value is DemoStressBenchmarkReport {
    if (!isRecord(value)) {
        return false
    }

    return (
        typeof value.ran_at === 'string' &&
        isFiniteNumber(value.total_duration_ms) &&
        isFiniteNumber(value.total_queries) &&
        Array.isArray(value.benchmarks) &&
        value.benchmarks.every(isValidBenchmarkItem)
    )
}

function readDebugTelemetry(payload: unknown): TableDebugTelemetry | null {
    if (!isRecord(payload) || !isRecord(payload.debug)) {
        return null
    }

    const candidate = payload.debug
    const duration_ms = isFiniteNumber(candidate.duration_ms) ? candidate.duration_ms : undefined
    const query_count = isFiniteNumber(candidate.query_count) ? candidate.query_count : undefined

    if (duration_ms === undefined && query_count === undefined) {
        return null
    }

    return {
        duration_ms,
        query_count,
    }
}

const tableOptions: UseServerTableOptions<StressCells> = {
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
                latestTelemetry.value = readDebugTelemetry(response.data)
            }
            return response
        },
    },
}

function switchStressMode(
    patch: Partial<Pick<DemoStressConfigState, 'pagination_mode' | 'count_strategy'>>,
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

    const headers: Record<string, string> = {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
    }
    const xsrfToken = extractXsrfToken()
    if (xsrfToken !== null) {
        headers['X-XSRF-TOKEN'] = xsrfToken
    }

    try {
        const response = await fetch('/demo/stress-test/benchmark', {
            method: 'POST',
            credentials: 'same-origin',
            headers,
            body: '{}',
        })

        let body: unknown = null
        try {
            body = (await response.json()) as unknown
        } catch {
            body = null
        }

        if (!response.ok) {
            const message =
                isRecord(body) && typeof body.message === 'string'
                    ? body.message
                    : `Benchmark failed with HTTP ${response.status}.`
            throw new Error(message)
        }

        if (!isValidBenchmarkReport(body)) {
            throw new Error('Invalid benchmark response payload.')
        }

        benchmarkReport.value = body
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
</script>

<template>
    <Head title="1M+ Row Stress Test — Tabula Showcase" />

    <section class="space-y-6">
        <header class="space-y-1.5">
            <div class="flex flex-wrap items-center gap-2">
                <span
                    class="inline-flex items-center rounded-md bg-indigo-50 px-2 py-0.5 font-mono text-xs font-medium text-indigo-800 ring-1 ring-inset ring-indigo-200/80"
                >
                    Scale · 1M+ Rows
                </span>
                <span class="text-xs font-medium text-slate-600">
                    10-Table Relational Schema · Keyset Cursor Pagination · Prefix Search · SlideOver Details · Live SQL Telemetry
                </span>
            </div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">
                1M+ Row Stress Test
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                High-scale <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">StressShipmentsTable</code>
                running against an isolated <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">stress</code> SQLite database
                to compare cursor vs offset latencies, count strategies, and multi-relation hydration under 1M+ rows.
            </p>
        </header>

        <DemoFeatureChecklist
            title="1M+ Row Stress Test Feature Coverage"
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

        <!-- Runtime Architecture Controls + Live Telemetry -->
        <section
            data-testid="stress-mode-controls"
            aria-label="Runtime pagination and count strategy controls"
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
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <div
                        v-if="
                            latestTelemetry !== null &&
                            (isFiniteNumber(latestTelemetry.duration_ms) ||
                                isFiniteNumber(latestTelemetry.query_count))
                        "
                        data-testid="stress-live-telemetry"
                        class="inline-flex flex-wrap items-center gap-2.5 rounded-lg border border-slate-200 bg-slate-50 px-3 py-1.5 font-mono text-xs text-slate-700"
                    >
                        <span v-if="isFiniteNumber(latestTelemetry.duration_ms)" class="tabular-nums">
                            last query: <strong class="text-slate-950">{{ formatDurationMs(latestTelemetry.duration_ms) }}</strong>
                        </span>
                        <span v-if="isFiniteNumber(latestTelemetry.query_count)" class="tabular-nums">
                            SQL: <strong class="text-slate-950">{{ latestTelemetry.query_count }}</strong>
                        </span>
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

        <!-- Primary High-Scale Tabula DataTable -->
        <DataTable
            v-if="props.stressTable !== null"
            :key="tableInstanceKey"
            :initial="props.stressTable"
            :options="tableOptions"
            :transport="props.transport"
        />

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
    </section>
</template>

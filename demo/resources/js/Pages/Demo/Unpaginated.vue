<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3'
import { VUE_QUERY_CLIENT, useQueryClient, type QueryClient } from '@tanstack/vue-query'
import {
    computed,
    inject,
    nextTick,
    onMounted,
    onScopeDispose,
    shallowRef,
    watch,
} from 'vue'
import {
    DataTable,
    createDefaultHttpClient,
    type TableDebugTelemetry,
    type TableHttpClient,
    type TableHttpRequest,
    type TableInitialPayload,
    type TableRow,
    type TableTransport,
    type UseServerTableOptions,
    type UseServerTableReturn,
} from '@tabula'
import DemoFeatureChecklist from '@/components/DemoFeatureChecklist.vue'
import StressTableBridge from '@/components/stress/StressTableBridge.vue'
import {
    formatDurationMs,
    formatNumber,
    isFiniteNumber,
    isRecord,
    readDebugTelemetry,
} from '@/components/stress/stressGuards'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import type {
    TabulaCellRecord,
    UnpaginatedSliceSize,
    UnpaginatedTabKey,
} from '@/types/demo'
import type {
    UnpaginatedOrdersTableCells,
    UnpaginatedStressSliceTableCells,
} from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type UnpaginatedOrderCells = TabulaCellRecord<UnpaginatedOrdersTableCells>
type UnpaginatedStressCells = TabulaCellRecord<UnpaginatedStressSliceTableCells>
type OrdersMaxHeightValue = '540px' | '720px' | null

interface MetricCard {
    key: string
    label: string
    value: string
    detail: string
    emphasize?: boolean
}

const UNPAGINATED_TABS: ReadonlyArray<{
    key: UnpaginatedTabKey
    label: string
    badge: string
}> = [
    {
        key: 'orders',
        label: 'All Orders (100% Unpaginated — Zero LIMIT)',
        badge: '12 cols · Inline edits',
    },
    {
        key: 'stress',
        label: 'Unpaginated Volume Stress Test (500 → 5,000 rows)',
        badge: 'Deferred · Slice scale',
    },
]

const MAX_HEIGHT_OPTIONS: ReadonlyArray<{ value: OrdersMaxHeightValue; label: string }> = [
    { value: '540px', label: '540px' },
    { value: '720px', label: '720px' },
    { value: null, label: 'Unbounded' },
]

const SLICE_OPTIONS: ReadonlyArray<{ value: UnpaginatedSliceSize; label: string }> = [
    { value: 500, label: '500' },
    { value: 1000, label: '1,000' },
    { value: 2500, label: '2,500' },
    { value: 5000, label: '5,000' },
]

const props = defineProps<{
    unpaginatedTable: TableInitialPayload<UnpaginatedOrderCells>
    unpaginatedStressTable?: TableInitialPayload<UnpaginatedStressCells> | undefined
    activeSlice: UnpaginatedSliceSize
    totalOrdersCount: number
    transport?: TableTransport<TableRow<UnpaginatedOrderCells>> | undefined
    stressTransport?: TableTransport<TableRow<UnpaginatedStressCells>> | undefined
}>()

function resolveInitialTab(): UnpaginatedTabKey {
    if (typeof window === 'undefined') {
        return 'orders'
    }

    const params = new URLSearchParams(window.location.search)
    if (params.get('tab') === 'stress' || params.has('slice')) {
        return 'stress'
    }

    return 'orders'
}

function appendQueryParam(url: string, key: string, value: string): string {
    const hashIndex = url.indexOf('#')
    const base = hashIndex !== -1 ? url.slice(0, hashIndex) : url
    const hash = hashIndex !== -1 ? url.slice(hashIndex) : ''
    const queryIndex = base.indexOf('?')
    const path = queryIndex !== -1 ? base.slice(0, queryIndex) : base
    const rawQuery = queryIndex !== -1 ? base.slice(queryIndex + 1) : ''

    const params = new URLSearchParams(rawQuery)
    params.set(key, value)

    const formatted = params.toString().replace(/%5B/gi, '[').replace(/%5D/gi, ']')
    return `${path}?${formatted}${hash}`
}

const queryClient: QueryClient | null =
    inject<QueryClient | null>(VUE_QUERY_CLIENT, null) !== null ? useQueryClient() : null

const defaultHttpClient = createDefaultHttpClient()

const activeTab = shallowRef<UnpaginatedTabKey>(resolveInitialTab())
const selectedMaxHeight = shallowRef<OrdersMaxHeightValue>('540px')
const topScrollbarEnabled = shallowRef<boolean>(props.unpaginatedTable.schema.top_scrollbar ?? true)
const isSwitchingSlice = shallowRef<boolean>(false)

const ordersTableHandle = shallowRef<UseServerTableReturn<UnpaginatedOrderCells> | null>(null)
const stressTableHandle = shallowRef<UseServerTableReturn<UnpaginatedStressCells> | null>(null)

const ordersDebugTelemetry = shallowRef<TableDebugTelemetry | null>(null)
const stressDebugTelemetry = shallowRef<TableDebugTelemetry | null>(null)

const domNodeCount = shallowRef<number>(
    typeof document !== 'undefined' ? document.querySelectorAll('*').length : 0,
)

let disposed = false

function sampleDomNodesSync(): void {
    if (disposed || typeof document === 'undefined') {
        return
    }
    domNodeCount.value = document.querySelectorAll('*').length
}

async function refreshDomNodeCount(): Promise<void> {
    await nextTick()
    sampleDomNodesSync()
}

onScopeDispose(() => {
    disposed = true
})

onMounted(() => {
    sampleDomNodesSync()
    void refreshDomNodeCount()
})

watch(
    () => props.unpaginatedTable,
    () => {
        ordersDebugTelemetry.value = null
    },
)

watch(
    [() => props.unpaginatedStressTable, () => props.activeSlice],
    () => {
        stressDebugTelemetry.value = null
        isSwitchingSlice.value = false
    },
)

const ordersLoadedRows = computed<number>(
    () => ordersTableHandle.value?.rows.value.length ?? props.unpaginatedTable.data.length,
)

const ordersPaginationMode = computed<string>(
    () => ordersTableHandle.value?.meta.value.mode ?? props.unpaginatedTable.meta.mode,
)

const ordersDurationMs = computed<number | null>(() => {
    const raw =
        ordersDebugTelemetry.value?.duration_ms ??
        ordersTableHandle.value?.debug.value?.duration_ms ??
        props.unpaginatedTable.debug?.duration_ms
    return isFiniteNumber(raw) ? raw : null
})

const ordersQueryCount = computed<number | null>(() => {
    const raw =
        ordersDebugTelemetry.value?.query_count ??
        ordersTableHandle.value?.debug.value?.query_count ??
        props.unpaginatedTable.debug?.query_count
    return isFiniteNumber(raw) ? raw : null
})

const stressLoadedRows = computed<number>(
    () =>
        stressTableHandle.value?.rows.value.length ??
        props.unpaginatedStressTable?.data.length ??
        0,
)

const stressPaginationMode = computed<string>(
    () =>
        stressTableHandle.value?.meta.value.mode ??
        props.unpaginatedStressTable?.meta.mode ??
        'none',
)

const stressDurationMs = computed<number | null>(() => {
    const raw =
        stressDebugTelemetry.value?.duration_ms ??
        stressTableHandle.value?.debug.value?.duration_ms ??
        props.unpaginatedStressTable?.debug?.duration_ms
    return isFiniteNumber(raw) ? raw : null
})

const stressQueryCount = computed<number | null>(() => {
    const raw =
        stressDebugTelemetry.value?.query_count ??
        stressTableHandle.value?.debug.value?.query_count ??
        props.unpaginatedStressTable?.debug?.query_count
    return isFiniteNumber(raw) ? raw : null
})

watch(
    [
        activeTab,
        ordersLoadedRows,
        stressLoadedRows,
        () => props.activeSlice,
        selectedMaxHeight,
        topScrollbarEnabled,
        () => props.unpaginatedStressTable,
    ],
    () => {
        void refreshDomNodeCount()
    },
)

const activeMetricCards = computed<readonly MetricCard[]>(() => {
    if (activeTab.value === 'orders') {
        const denominator =
            props.totalOrdersCount > 0 ? props.totalOrdersCount : ordersLoadedRows.value
        const coveragePct =
            denominator > 0 ? Math.round((ordersLoadedRows.value / denominator) * 100) : 0

        return [
            {
                key: 'loaded_rows',
                label: 'Loaded Rows (100% of table)',
                value: `${formatNumber(ordersLoadedRows.value)} / ${formatNumber(denominator)}`,
                detail:
                    props.totalOrdersCount > 0
                        ? `${coveragePct}% of ${formatNumber(props.totalOrdersCount)} active orders`
                        : '0 active orders in database',
                emphasize: true,
            },
            {
                key: 'pagination_mode',
                label: 'Pagination Mode',
                value: ordersPaginationMode.value,
                detail: 'Zero LIMIT / OFFSET / COUNT(*)',
            },
            {
                key: 'dom_nodes',
                label: 'DOM Node Count',
                value: formatNumber(domNodeCount.value),
                detail: 'Live document.querySelectorAll("*")',
            },
            {
                key: 'sql_duration',
                label: 'Server SQL Duration (ms)',
                value:
                    ordersDurationMs.value !== null
                        ? formatDurationMs(ordersDurationMs.value)
                        : '—',
                detail:
                    ordersQueryCount.value !== null
                        ? `${ordersQueryCount.value} SQL queries logged`
                        : 'TableConfig::debug(true)',
            },
        ]
    }

    return [
        {
            key: 'loaded_rows',
            label: 'Loaded Rows',
            value: formatNumber(stressLoadedRows.value),
            detail: `Active slice <= ${formatNumber(props.activeSlice)}`,
            emphasize: true,
        },
        {
            key: 'pagination_mode',
            label: 'Pagination Mode',
            value: stressPaginationMode.value,
            detail: 'Primary-key id <= slice bound',
        },
        {
            key: 'dom_nodes',
            label: 'DOM Node Count',
            value: formatNumber(domNodeCount.value),
            detail: 'Live document.querySelectorAll("*")',
        },
        {
            key: 'sql_duration',
            label: 'Server SQL Duration (ms)',
            value:
                stressDurationMs.value !== null ? formatDurationMs(stressDurationMs.value) : '—',
            detail:
                stressQueryCount.value !== null
                    ? `${stressQueryCount.value} SQL queries logged`
                    : 'Awaiting deferred hydration',
        },
    ]
})

const isStressEmpty = computed<boolean>(
    () =>
        props.unpaginatedStressTable !== undefined &&
        props.unpaginatedStressTable.meta.total === 0,
)

function createTelemetryHttpClient(
    onDebug: (telemetry: TableDebugTelemetry | null) => void,
    transformInput?: (input: TableHttpRequest) => TableHttpRequest,
): TableHttpClient {
    return {
        async request<TResponse = unknown>(input: TableHttpRequest) {
            const targetInput = transformInput ? transformInput(input) : input
            const response = await defaultHttpClient.request<TResponse>(targetInput)
            if (isRecord(response.data) && 'debug' in response.data) {
                onDebug(readDebugTelemetry(response.data))
            }
            return response
        },
    }
}

const ordersTableOptions: UseServerTableOptions<UnpaginatedOrderCells> = {
    httpClient: createTelemetryHttpClient((telemetry) => {
        ordersDebugTelemetry.value = telemetry
    }),
}

const stressTableOptions: UseServerTableOptions<UnpaginatedStressCells> = {
    httpClient: createTelemetryHttpClient(
        (telemetry) => {
            stressDebugTelemetry.value = telemetry
        },
        (input) =>
            input.method === 'GET'
                ? {
                      ...input,
                      url: appendQueryParam(input.url, 'slice', String(props.activeSlice)),
                  }
                : input,
    ),
}

function onOrdersTableReady(table: UseServerTableReturn<UnpaginatedOrderCells>): void {
    ordersTableHandle.value = table
}

function onOrdersTableDispose(): void {
    ordersTableHandle.value = null
}

function onStressTableReady(table: UseServerTableReturn<UnpaginatedStressCells>): void {
    stressTableHandle.value = table
}

function onStressTableDispose(): void {
    stressTableHandle.value = null
}

function toggleTopScrollbar(): void {
    topScrollbarEnabled.value = !topScrollbarEnabled.value
}

function selectSlice(slice: UnpaginatedSliceSize): void {
    if (slice === props.activeSlice) {
        return
    }

    const stressEndpoint =
        props.unpaginatedStressTable?.endpoints.get ?? '/demo/unpaginated/stress-slice'
    queryClient?.removeQueries({
        queryKey: [stressEndpoint],
    })

    isSwitchingSlice.value = true
    router.get(
        '/demo/unpaginated',
        { slice },
        {
            preserveState: true,
            preserveScroll: true,
            only: ['unpaginatedStressTable', 'activeSlice'],
            onFinish: () => {
                isSwitchingSlice.value = false
            },
        },
    )
}

function onTabKeydown(event: KeyboardEvent, index: number): void {
    const lastIndex = UNPAGINATED_TABS.length - 1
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
    const nextTab = UNPAGINATED_TABS[targetIndex]
    if (nextTab) {
        activeTab.value = nextTab.key
        if (typeof document !== 'undefined') {
            document.getElementById(`unpaginated-tab-${nextTab.key}`)?.focus()
        }
    }
}

function getSwitcherButtonClasses(active: boolean): string {
    const base =
        'inline-flex min-h-8 items-center justify-center rounded-md px-2.5 py-1 text-xs font-medium transition-colors'

    if (active) {
        return `${base} bg-indigo-600 text-white shadow-2xs`
    }

    return `${base} bg-transparent text-slate-700 hover:bg-white hover:text-slate-950`
}
</script>

<template>
    <Head title="All Rows (No Pagination) — Tabula Showcase" />

    <section class="space-y-6">
        <header class="space-y-1.5">
            <div class="flex flex-wrap items-center gap-2">
                <span
                    class="inline-flex items-center rounded-md bg-indigo-50 px-2 py-0.5 font-mono text-xs font-medium text-indigo-800 ring-1 ring-inset ring-indigo-200/80"
                >
                    M12 · PaginationMode::None
                </span>
                <span class="text-xs font-medium text-slate-600">
                    Zero LIMIT / OFFSET · Full-Result Selection · Deferred Stress Slice Scaling
                </span>
            </div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">
                All Rows (No Pagination)
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                Inspect <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">UnpaginatedOrdersTable</code>
                configured with <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">TableConfig::withoutPagination()</code>
                to load 100% of matching rows in one query with zero pagination navigation buttons or per-page selectors, plus
                <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">UnpaginatedStressSliceTable</code>
                for testing 500 to 5,000 unpaginated rows in the browser.
            </p>
        </header>

        <DemoFeatureChecklist
            title="All Rows (No Pagination) Feature Coverage"
            :groups="DEMO_PAGE_FEATURES.unpaginated"
        />

        <div
            data-testid="unpaginated-tabs"
            role="tablist"
            aria-label="Unpaginated showcase modes"
            class="flex flex-wrap items-center gap-1.5 rounded-xl border border-slate-200 bg-slate-100/90 p-1.5"
        >
            <button
                v-for="(tab, index) in UNPAGINATED_TABS"
                :id="`unpaginated-tab-${tab.key}`"
                :key="tab.key"
                type="button"
                role="tab"
                :data-unpaginated-tab="tab.key"
                :aria-selected="activeTab === tab.key"
                :aria-controls="`unpaginated-tabpanel-${tab.key}`"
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

        <div
            :id="`unpaginated-tabpanel-${activeTab}`"
            :data-testid="`unpaginated-${activeTab}-panel`"
            role="tabpanel"
            :aria-labelledby="`unpaginated-tab-${activeTab}`"
            class="space-y-5"
        >
            <section
                v-if="activeTab === 'orders'"
                data-testid="unpaginated-orders-controls"
                aria-label="Unpaginated orders layout controls"
                class="flex flex-wrap items-end justify-between gap-4 rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:px-5"
            >
                <div class="flex flex-wrap items-end gap-x-6 gap-y-3">
                    <div class="space-y-1.5">
                        <span class="block text-xs font-medium text-slate-600">
                            Container Max Height
                        </span>
                        <div
                            role="group"
                            aria-label="Container max height"
                            class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-1"
                        >
                            <button
                                v-for="option in MAX_HEIGHT_OPTIONS"
                                :key="String(option.value)"
                                type="button"
                                :data-max-height-option="option.value ?? 'null'"
                                :aria-pressed="selectedMaxHeight === option.value"
                                :class="getSwitcherButtonClasses(selectedMaxHeight === option.value)"
                                @click="selectedMaxHeight = option.value"
                            >
                                {{ option.label }}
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
                            data-testid="top-scrollbar-toggle"
                            :aria-checked="topScrollbarEnabled"
                            aria-label="Top horizontal scrollbar"
                            class="inline-flex min-h-10 items-center gap-2 rounded-lg border px-3 py-1.5 text-xs font-medium transition-colors"
                            :class="
                                topScrollbarEnabled
                                    ? 'border-indigo-200 bg-indigo-50 text-indigo-900 hover:bg-indigo-100'
                                    : 'border-slate-200 bg-slate-100/80 text-slate-700 hover:bg-slate-200/70'
                            "
                            @click="toggleTopScrollbar"
                        >
                            <span
                                class="size-2 rounded-full"
                                :class="topScrollbarEnabled ? 'bg-indigo-600' : 'bg-slate-400'"
                                aria-hidden="true"
                            />
                            <span>{{ topScrollbarEnabled ? 'On' : 'Off' }}</span>
                        </button>
                    </div>
                </div>

                <p class="max-w-md text-xs text-slate-600">
                    All 12 columns are pinnable (<code class="font-mono text-slate-800">order_number</code> &amp;
                    <code class="font-mono text-slate-800">customer_name</code> pinned left,
                    <code class="font-mono text-slate-800">status</code> pinned right). Select rows across the entire dataset without a <q>Select all matching</q> banner.
                </p>
            </section>

            <section
                v-else
                data-testid="unpaginated-stress-controls"
                aria-label="Unpaginated stress slice selector"
                class="flex flex-wrap items-center justify-between gap-4 rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:px-5"
            >
                <div class="space-y-1.5">
                    <span class="block text-xs font-medium text-slate-600">
                        Stress Slice Size (<code class="font-mono text-[11px]">?slice=…</code>)
                    </span>
                    <div
                        role="group"
                        aria-label="Unpaginated stress row slice size"
                        class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-1"
                    >
                        <button
                            v-for="option in SLICE_OPTIONS"
                            :key="option.value"
                            type="button"
                            :data-slice-option="option.value"
                            :aria-pressed="props.activeSlice === option.value"
                            :class="getSwitcherButtonClasses(props.activeSlice === option.value)"
                            @click="selectSlice(option.value)"
                        >
                            {{ option.label }} rows
                        </button>
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <span
                        v-if="isSwitchingSlice"
                        role="status"
                        aria-live="polite"
                        class="inline-flex items-center gap-2 rounded-full border border-indigo-200 bg-indigo-50 px-3 py-1 text-xs font-medium text-indigo-800"
                    >
                        <span
                            class="size-2 animate-pulse rounded-full bg-indigo-600 motion-reduce:animate-none"
                            aria-hidden="true"
                        />
                        Loading slice…
                    </span>
                    <span
                        data-testid="unpaginated-stress-deferred-status"
                        role="status"
                        aria-live="polite"
                        class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 font-mono text-[11px] font-semibold ring-1 ring-inset"
                        :class="
                            props.unpaginatedStressTable === undefined
                                ? 'bg-amber-50 text-amber-900 ring-amber-200'
                                : 'bg-emerald-50 text-emerald-800 ring-emerald-200'
                        "
                    >
                        <span
                            class="size-1.5 rounded-full"
                            :class="
                                props.unpaginatedStressTable === undefined
                                    ? 'bg-amber-600 animate-pulse motion-reduce:animate-none'
                                    : 'bg-emerald-600'
                            "
                            aria-hidden="true"
                        />
                        {{
                            props.unpaginatedStressTable === undefined
                                ? 'Streaming Deferred Prop'
                                : `Slice <= ${formatNumber(props.activeSlice)} Hydrated`
                        }}
                    </span>
                </div>
            </section>

            <section
                :data-testid="
                    activeTab === 'orders'
                        ? 'unpaginated-orders-metrics'
                        : 'unpaginated-stress-metrics'
                "
                :aria-label="
                    activeTab === 'orders'
                        ? 'Unpaginated orders live telemetry'
                        : 'Unpaginated stress live telemetry'
                "
                class="rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:px-5"
            >
                <dl class="grid grid-cols-2 gap-3 lg:grid-cols-4">
                    <div
                        v-for="card in activeMetricCards"
                        :key="card.key"
                        :data-metric-key="card.key"
                        class="rounded-lg border px-3 py-2.5"
                        :class="
                            card.emphasize
                                ? 'border-indigo-200 bg-indigo-50/70'
                                : 'border-slate-200/80 bg-slate-50/70'
                        "
                    >
                        <dt class="text-xs font-medium text-slate-600">
                            {{ card.label }}
                        </dt>
                        <dd
                            class="mt-1 font-mono text-base font-semibold tabular-nums"
                            :class="card.emphasize ? 'text-indigo-950' : 'text-slate-900'"
                        >
                            {{ card.value }}
                        </dd>
                        <dd class="mt-0.5 text-[11px] text-slate-600">
                            {{ card.detail }}
                        </dd>
                    </div>
                </dl>
            </section>

            <DataTable
                v-if="activeTab === 'orders'"
                key="unpaginated-orders"
                :initial="props.unpaginatedTable"
                :options="ordersTableOptions"
                :transport="props.transport"
                :max-height="selectedMaxHeight"
                :top-scrollbar="topScrollbarEnabled"
            >
                <template #toolbar-actions="{ table }">
                    <StressTableBridge
                        :table="table"
                        @ready="onOrdersTableReady"
                        @dispose="onOrdersTableDispose"
                    />
                </template>
            </DataTable>

            <template v-else>
                <div
                    v-if="isStressEmpty"
                    data-testid="unpaginated-stress-empty-banner"
                    role="status"
                    class="rounded-xl border border-amber-300 bg-amber-50/90 p-4 text-xs text-amber-950 shadow-xs sm:px-5"
                >
                    <p class="font-semibold">
                        No stress shipment rows loaded on the <code class="font-mono">stress</code> connection.
                    </p>
                    <p class="mt-1 text-amber-900">
                        Run
                        <code class="rounded border border-amber-200 bg-white px-2 py-0.5 font-mono font-medium text-slate-900">
                            php artisan demo:seed-stress --rows=5000
                        </code>
                        inside <code class="font-mono font-semibold">demo/</code> to populate up to 5,000+ rows for unpaginated slice testing.
                    </p>
                </div>

                <DataTable
                    :key="`unpaginated-stress-${props.activeSlice}`"
                    :initial="props.unpaginatedStressTable"
                    :options="stressTableOptions"
                    :transport="props.stressTransport"
                    :max-height="'520px'"
                    :top-scrollbar="true"
                    :skeleton-rows="10"
                    :skeleton-columns="7"
                >
                    <template #toolbar-actions="{ table }">
                        <StressTableBridge
                            :table="table"
                            @ready="onStressTableReady"
                            @dispose="onStressTableDispose"
                        />
                    </template>
                </DataTable>
            </template>
        </div>
    </section>
</template>

<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { computed, onMounted, onScopeDispose, shallowRef, watch } from 'vue'
import {
    DataTable,
    createDefaultHttpClient,
    type TableDebugTelemetry,
    type TableHttpRequest,
    type TableInitialPayload,
    type TableRow,
    type TableTransport,
    type UseServerTableOptions,
    type UseServerTableReturn,
} from '@tabula'
import DemoFeatureChecklist from '@/components/DemoFeatureChecklist.vue'
import StressTableBridge from '@/components/stress/StressTableBridge.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import type { TabulaCellRecord } from '@/types/demo'
import type { UnpaginatedOrdersTableCells } from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type UnpaginatedCells = TabulaCellRecord<UnpaginatedOrdersTableCells>

interface UnpaginatedMetricCard {
    key: string
    label: string
    value: string
    hint?: string | undefined
    emphasize?: boolean | undefined
}

const props = defineProps<{
    unpaginatedTable: TableInitialPayload<UnpaginatedCells>
    totalOrdersCount: number
    transport?: TableTransport<TableRow<UnpaginatedCells>> | undefined
}>()

const MAX_HEIGHT_OPTIONS: ReadonlyArray<{ value: string | null; label: string }> = [
    { value: '360px', label: '360px' },
    { value: '520px', label: '520px' },
    { value: '720px', label: '720px' },
    { value: null, label: 'Unbounded' },
]

const selectedMaxHeight = shallowRef<string | null>(props.unpaginatedTable.schema.max_height ?? '520px')
const topScrollbarEnabled = shallowRef<boolean>(props.unpaginatedTable.schema.top_scrollbar ?? true)
const numberFormatter = new Intl.NumberFormat('en-US')
// Populated after mount (and refreshed after row changes while the telemetry
// disclosure is open) so the O(n) `querySelectorAll('*')` scan never runs during render.
const domNodeCount = shallowRef<number | null>(null)
const telemetryOpen = shallowRef(false)
const tableInstance = shallowRef<UseServerTableReturn<UnpaginatedCells> | null>(null)
function readQueryMs(debug: TableDebugTelemetry | null | undefined): number | null {
    if (typeof debug?.query_ms === 'number' && Number.isFinite(debug.query_ms)) {
        return debug.query_ms
    }
    if (typeof debug?.duration_ms === 'number' && Number.isFinite(debug.duration_ms)) {
        return debug.duration_ms
    }
    return null
}

const lastQueryMs = shallowRef<number | null>(readQueryMs(props.unpaginatedTable.debug))
const lastFetchMs = shallowRef<number | null>(null)

const lastRenderedCount = computed<number>(
    () => tableInstance.value?.rows.value.length ?? props.unpaginatedTable.data.length,
)

const defaultHttpClient = createDefaultHttpClient()
let disposed = false

onScopeDispose(() => {
    disposed = true
})

function refreshDomNodeCount(): void {
    if (!disposed && typeof document !== 'undefined') {
        domNodeCount.value = document.querySelectorAll('*').length
    }
}

function nowMs(): number {
    return typeof performance !== 'undefined' && typeof performance.now === 'function'
        ? performance.now()
        : Date.now()
}

const tableOptions: UseServerTableOptions<UnpaginatedCells> = {
    httpClient: {
        async request<TResponse = unknown>(input: TableHttpRequest) {
            const started = nowMs()
            const response = await defaultHttpClient.request<TResponse>(input)
            if (!disposed && input.method === 'GET') {
                lastFetchMs.value = Math.round((nowMs() - started) * 10) / 10
            }
            return response
        },
    },
}

function handleTableReady(table: UseServerTableReturn<UnpaginatedCells>): void {
    tableInstance.value = table
}

function handleTableDispose(): void {
    tableInstance.value = null
}

// Keep the last known non-null server query time (refetches without debug
// telemetry must not reset the card back to the initial payload value).
watch(
    () => tableInstance.value?.debug.value,
    (debug) => {
        const nextQueryMs = readQueryMs(debug)
        if (nextQueryMs !== null) {
            lastQueryMs.value = nextQueryMs
        }
    },
)

watch(
    () => tableInstance.value?.rows.value,
    () => {
        if (telemetryOpen.value) {
            refreshDomNodeCount()
        }
    },
    { flush: 'post' },
)

onMounted(refreshDomNodeCount)

function handleTelemetryToggle(event: Event): void {
    const target = event.currentTarget
    telemetryOpen.value = target instanceof HTMLDetailsElement && target.open
    if (telemetryOpen.value) {
        refreshDomNodeCount()
    }
}

function formatNumber(n: number): string {
    return numberFormatter.format(n)
}

const totalOrdersLabel = computed(() => `${formatNumber(props.totalOrdersCount)} total orders`)

const activeMetricCards = computed<UnpaginatedMetricCard[]>(() => [
    {
        key: 'mode',
        label: 'Pagination Mode',
        value: 'none',
        hint: 'Zero LIMIT/OFFSET or cursor SQL clauses',
        emphasize: true,
    },
    {
        key: 'rows',
        label: 'Loaded Rows',
        value: `${formatNumber(lastRenderedCount.value)} / ${formatNumber(props.totalOrdersCount)}`,
        hint: 'Full dataset rendered client-side',
    },
    {
        key: 'query_ms',
        label: 'Server Query Time',
        value: lastQueryMs.value !== null ? `${lastQueryMs.value.toFixed(1)} ms` : '0.0 ms',
        hint:
            lastFetchMs.value !== null
                ? `Last GET round-trip: ${lastFetchMs.value.toFixed(1)} ms`
                : 'Initial payload hydration',
    },
    {
        key: 'dom_nodes',
        label: 'Page DOM Nodes',
        value: domNodeCount.value !== null ? formatNumber(domNodeCount.value) : '—',
        hint: 'document.querySelectorAll("*").length',
    },
])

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
    <Head title="Unpaginated (All Rows) — Tabula Showcase" />

    <section class="space-y-5">
        <header class="space-y-1">
            <h1 class="text-xl font-semibold tracking-tight text-slate-900">
                Unpaginated (All Rows · PaginationMode::None)
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                Streams all filtered orders in a single payload with zero pagination chrome or <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">LIMIT/OFFSET</code> clauses. See <strong>Scale &rarr; Virtualized &amp; High-Volume</strong> for 500–5,000 slice stress benchmarks.
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.unpaginated" />

        <div
            data-testid="unpaginated-orders-panel"
            class="space-y-4"
        >
            <div
                data-testid="unpaginated-orders-controls"
                class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-4 py-2.5 shadow-2xs"
            >
                <div class="flex flex-wrap items-center gap-3">
                    <div
                        role="group"
                        aria-label="Scroll container height"
                        class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-0.5"
                    >
                        <button
                            v-for="option in MAX_HEIGHT_OPTIONS"
                            :key="option.value ?? 'null'"
                            type="button"
                            :data-max-height-option="option.value ?? 'null'"
                            :aria-pressed="selectedMaxHeight === option.value"
                            :class="getSwitcherButtonClasses(selectedMaxHeight === option.value)"
                            @click="selectedMaxHeight = option.value"
                        >
                            {{ option.label }}
                        </button>
                    </div>

                    <button
                        type="button"
                        role="switch"
                        data-testid="top-scrollbar-toggle"
                        :aria-checked="topScrollbarEnabled"
                        class="inline-flex min-h-8 items-center gap-1.5 rounded-md border px-2.5 py-1 text-xs font-medium transition-colors"
                        :class="
                            topScrollbarEnabled
                                ? 'border-indigo-300 bg-indigo-50 text-indigo-900'
                                : 'border-slate-300 bg-white text-slate-700 hover:bg-slate-50'
                        "
                        @click="topScrollbarEnabled = !topScrollbarEnabled"
                    >
                        <span>Top Scrollbar:</span>
                        <span class="font-semibold">{{ topScrollbarEnabled ? 'On' : 'Off' }}</span>
                    </button>
                </div>

                <span class="font-mono text-xs text-slate-600">
                    {{ totalOrdersLabel }}
                </span>
            </div>

            <DataTable
                :initial="props.unpaginatedTable"
                :options="tableOptions"
                :transport="props.transport"
                :max-height="selectedMaxHeight"
                :top-scrollbar="topScrollbarEnabled"
            >
                <template #toolbar-actions="{ table }">
                    <StressTableBridge
                        :table="table"
                        @ready="handleTableReady"
                        @dispose="handleTableDispose"
                    />
                </template>
            </DataTable>

            <details
                data-testid="unpaginated-telemetry-disclosure"
                class="rounded-xl border border-slate-200 bg-white shadow-2xs"
                @toggle="handleTelemetryToggle"
            >
                <summary class="cursor-pointer select-none px-4 py-3 text-sm font-semibold text-slate-900 hover:bg-slate-50/80 sm:px-5">
                    Unpaginated Query &amp; DOM Telemetry
                </summary>
                <section
                    data-testid="unpaginated-orders-metrics"
                    aria-label="Unpaginated orders live telemetry"
                    class="border-t border-slate-200 p-4 sm:px-5"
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
                            <dd class="mt-1 font-mono text-base font-semibold tabular-nums text-slate-900">
                                {{ card.value }}
                            </dd>
                            <p v-if="card.hint" class="mt-0.5 text-[11px] text-slate-500">
                                {{ card.hint }}
                            </p>
                        </div>
                    </dl>
                </section>
            </details>
        </div>
    </section>
</template>

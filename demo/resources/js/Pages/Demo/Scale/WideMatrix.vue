<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { computed, onScopeDispose, shallowRef, watch } from 'vue'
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
import StressExplainDrawer from '@/components/stress/StressExplainDrawer.vue'
import StressTableBridge from '@/components/stress/StressTableBridge.vue'
import StressTelemetryHud from '@/components/stress/StressTelemetryHud.vue'
import {
    cleanActiveFilters,
    formatBytes,
    formatNumber,
    isRecord,
    isValidExplainResponse,
    postStressJson,
    readDebugTelemetry,
} from '@/components/stress/stressGuards'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import type {
    DemoStressDatasetStats,
    DemoStressExplainRequest,
    StressBrowserMetrics,
    StressTelemetrySnapshot,
    TabulaCellRecord,
} from '@/types/demo'
import type { StressWideMatrixTableCells } from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type WideCells = TabulaCellRecord<StressWideMatrixTableCells>

const props = defineProps<{
    wideMatrixTable: TableInitialPayload<WideCells> | null
    datasetStats: DemoStressDatasetStats
    seedCommand: string
    wideTransport?: TableTransport<TableRow<WideCells>> | undefined
}>()

const wideTableHandle = shallowRef<UseServerTableReturn<WideCells> | null>(null)
const wideTelemetry = shallowRef<TableDebugTelemetry | null>(
    readDebugTelemetry(props.wideMatrixTable),
)
const wideExplain = shallowRef<StressTelemetrySnapshot | null>(null)
const explainStale = shallowRef(false)
const isExplaining = shallowRef(false)
const explainError = shallowRef<string | null>(null)
const isExplainDrawerOpen = shallowRef(false)
const copiedSeedCommand = shallowRef(false)
const browserMetrics = shallowRef<StressBrowserMetrics>({
    dom_nodes: typeof document !== 'undefined' ? document.querySelectorAll('*').length : 0,
    fps: null,
    cls: 0,
    cls_supported: false,
})

let copyResetTimer: ReturnType<typeof setTimeout> | undefined
let explainController: AbortController | null = null

onScopeDispose(() => {
    if (copyResetTimer !== undefined) {
        clearTimeout(copyResetTimer)
        copyResetTimer = undefined
    }
    explainController?.abort()
})

watch(
    () => props.wideMatrixTable,
    (nextWide) => {
        if (nextWide !== null) {
            wideTelemetry.value = readDebugTelemetry(nextWide)
            if (wideExplain.value !== null) {
                explainStale.value = true
            }
        }
    },
    { immediate: true },
)

const defaultHttpClient = createDefaultHttpClient()

const wideTableOptions: UseServerTableOptions<WideCells> = {
    httpClient: {
        async request<TResponse = unknown>(input: TableHttpRequest) {
            const response = await defaultHttpClient.request<TResponse>(input)
            if (isRecord(response.data) && 'debug' in response.data) {
                wideTelemetry.value = readDebugTelemetry(response.data)
            }
            if (input.method === 'GET') {
                explainStale.value = true
            }
            return response
        },
    },
}

const isWideHydrated = computed(() => props.wideMatrixTable !== null)

function onWideTableReady(table: UseServerTableReturn<WideCells>): void {
    wideTableHandle.value = table
}

function onWideTableDispose(): void {
    wideTableHandle.value = null
}

function buildWideExplainRequest(): DemoStressExplainRequest {
    const state = wideTableHandle.value?.queryState.value ?? props.wideMatrixTable?.state
    const firstSort = state?.sort[0]
    return {
        table: 'wide',
        pagination_mode: 'cursor',
        count_strategy: 'capped',
        sort: firstSort?.column ?? 'id',
        direction: firstSort?.direction ?? 'desc',
        search: state !== undefined && state.search !== '' ? state.search : null,
        filters: cleanActiveFilters(state?.filters),
        page: state?.page ?? 1,
        per_page: state?.per_page ?? 15,
    }
}

async function profileWideExplain(): Promise<void> {
    explainController?.abort()
    const controller = new AbortController()
    explainController = controller

    isExplaining.value = true
    explainError.value = null
    try {
        const res = await postStressJson(
            '/demo/stress-test/explain',
            buildWideExplainRequest(),
            isValidExplainResponse,
            'Invalid SQL EXPLAIN response payload.',
            controller.signal,
        )
        wideExplain.value = res.telemetry
        explainStale.value = false
    } catch (error: unknown) {
        if (error instanceof DOMException && error.name === 'AbortError') {
            return
        }
        explainError.value =
            error instanceof Error ? error.message : 'Unable to profile wide matrix query.'
    } finally {
        if (explainController === controller) {
            explainController = null
            isExplaining.value = false
        }
    }
}

function handleInspectSqlExplain(): void {
    isExplainDrawerOpen.value = true
    if (wideExplain.value === null || explainStale.value) {
        void profileWideExplain()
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
        // Ignore gracefully.
    }
}
</script>

<template>
    <Head title="50-Column Wide Matrix — Scale Lab — Tabula Showcase" />

    <section class="space-y-5">
        <header class="space-y-1">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h1 class="text-xl font-semibold tracking-tight text-slate-900">
                    50-Column Wide Projection Matrix
                </h1>
                <span
                    data-testid="wide-matrix-deferred-status"
                    class="rounded-full px-2.5 py-0.5 font-mono text-[11px] font-semibold ring-1 ring-inset"
                    :class="
                        isWideHydrated
                            ? 'bg-emerald-50 text-emerald-800 ring-emerald-200'
                            : 'bg-amber-50 text-amber-900 ring-amber-200'
                    "
                >
                    {{ isWideHydrated ? '50-Column Matrix Hydrated' : 'Not Ready' }}
                </span>
            </div>
            <p class="max-w-3xl text-sm text-slate-600">
                50 relational, JSON, money, boolean, and date columns across sticky left/right columns with top scrollbar synchronization on {{ formatNumber(props.datasetStats.shipments_total) }} shipments.
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.scaleWideMatrix" />

        <div
            v-if="!props.datasetStats.seeded"
            data-testid="stress-unseeded-banner"
            class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-amber-300 bg-amber-50 p-4 text-xs text-amber-950"
        >
            <div>
                <p class="font-semibold">Stress SQLite database not seeded yet.</p>
                <code data-testid="stress-seed-command" class="mt-1 block font-mono text-[11px]">
                    {{ props.seedCommand }}
                </code>
            </div>
            <button
                type="button"
                data-testid="copy-seed-command"
                class="rounded border border-amber-400 bg-white px-2.5 py-1 font-medium text-amber-900 hover:bg-amber-100"
                @click="copySeedCommand"
            >
                {{ copiedSeedCommand ? 'Copied' : 'Copy Seed Command' }}
            </button>
        </div>

        <div v-if="props.wideMatrixTable === null" data-testid="wide-matrix-not-ready" class="rounded-xl border border-slate-200 bg-white p-6 text-center text-xs text-slate-600">
            Wide 50-column matrix awaits stress dataset seeding (<code class="font-mono">{{ props.seedCommand }}</code>).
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

        <!-- Secondary telemetry lives below the table (spec §1 table-first rule). -->
        <div class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-slate-200 bg-white px-4 py-2 text-xs text-slate-600 shadow-2xs">
            <span>Rows: <strong class="font-mono text-slate-900">{{ formatNumber(props.datasetStats.total_rows) }}</strong> · Shipments: <strong class="font-mono text-slate-900">{{ formatNumber(props.datasetStats.shipments_total) }}</strong></span>
            <span>DB Size: <strong class="font-mono text-slate-900">{{ formatBytes(props.datasetStats.db_size_bytes) }}</strong></span>
        </div>

        <StressTelemetryHud
            table-key="wide"
            :seeded="props.datasetStats.seeded"
            :debug-telemetry="wideTelemetry"
            :explain-telemetry="wideExplain"
            :is-explaining="isExplaining"
            :explain-error="explainError"
            @inspect="handleInspectSqlExplain"
            @update:browser-metrics="browserMetrics = $event"
        />

        <StressExplainDrawer
            :open="isExplainDrawerOpen"
            table-key="wide"
            :telemetry="wideExplain"
            :is-loading="isExplaining"
            :error="explainError"
            @close="isExplainDrawerOpen = false"
            @reprofile="profileWideExplain"
        />
    </section>
</template>

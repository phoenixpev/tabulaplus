<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3'
import { computed, nextTick, onScopeDispose, shallowRef, useTemplateRef, watch } from 'vue'
import {
    DataTable,
    type TableInitialPayload,
    type TableRow,
    type TableTransport,
    type UseServerTableReturn,
} from '@tabula'
import DemoFeatureChecklist from '@/components/DemoFeatureChecklist.vue'
import StressTableBridge from '@/components/stress/StressTableBridge.vue'
import { formatNumber } from '@/components/stress/stressGuards'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import type {
    DemoStressDatasetStats,
    TabulaCellRecord,
    UnpaginatedSliceSize,
} from '@/types/demo'
import type {
    StressVirtualizedShipmentsTableCells,
    UnpaginatedStressSliceTableCells,
} from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type VirtualizedCells = TabulaCellRecord<StressVirtualizedShipmentsTableCells>
type StressSliceCells = TabulaCellRecord<UnpaginatedStressSliceTableCells>
type VirtualizedTabKey = 'virtualized' | 'slice'

const SLICE_OPTIONS: readonly UnpaginatedSliceSize[] = [500, 1000, 2500, 5000]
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

const props = defineProps<{
    virtualizedTable?: TableInitialPayload<VirtualizedCells> | null | undefined
    unpaginatedStressTable?: TableInitialPayload<StressSliceCells> | undefined
    datasetStats: DemoStressDatasetStats
    activeSlice: UnpaginatedSliceSize
    seedCommand: string
    virtualizedTransport?: TableTransport<TableRow<VirtualizedCells>> | undefined
    stressTransport?: TableTransport<TableRow<StressSliceCells>> | undefined
}>()

const tablistRef = useTemplateRef<HTMLElement>('tablistEl')
const activeTab = shallowRef<VirtualizedTabKey>('virtualized')
const virtualizedTableHandle = shallowRef<UseServerTableReturn<VirtualizedCells> | null>(null)
const virtualizedPanelEl = shallowRef<HTMLElement | null>(null)
const virtualizedRenderedRows = shallowRef(0)
const virtualJumpInput = shallowRef('')
const isSwitchingSlice = shallowRef(false)
const copiedSeedCommand = shallowRef(false)

let copyResetTimer: ReturnType<typeof setTimeout> | undefined
onScopeDispose(() => {
    if (copyResetTimer !== undefined) {
        clearTimeout(copyResetTimer)
        copyResetTimer = undefined
    }
    onVirtualizedTableDispose()
})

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
    if (typeof window !== 'undefined') {
        window.__tabulaVirtualTable = table
    }
}

function onVirtualizedTableDispose(): void {
    virtualizedTableHandle.value = null
    virtualizedRenderedRows.value = 0
    if (typeof window !== 'undefined') {
        delete window.__tabulaVirtualTable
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

function selectSlice(slice: UnpaginatedSliceSize): void {
    if (isSwitchingSlice.value || props.activeSlice === slice) {
        return
    }
    isSwitchingSlice.value = true
    router.get(
        '/demo/scale/virtualized',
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

const virtualizedTabs = computed<ReadonlyArray<{ key: VirtualizedTabKey; label: string }>>(() => [
    { key: 'virtualized', label: '1.05M Virtualized Scroll' },
    { key: 'slice', label: `Deferred Slice Scaling (${props.activeSlice} rows)` },
])

function focusTabByIndex(index: number): void {
    const target = virtualizedTabs.value[index]
    if (!target) {
        return
    }
    activeTab.value = target.key
    const btn = tablistRef.value?.querySelector<HTMLButtonElement>(
        `button[data-virtualized-tab="${target.key}"]`,
    )
    btn?.focus()
}

function onTabKeydown(event: KeyboardEvent, index: number): void {
    const count = virtualizedTabs.value.length
    if (event.key === 'ArrowRight' || event.key === 'ArrowDown') {
        event.preventDefault()
        focusTabByIndex((index + 1) % count)
        return
    }
    if (event.key === 'ArrowLeft' || event.key === 'ArrowUp') {
        event.preventDefault()
        focusTabByIndex((index - 1 + count) % count)
        return
    }
    if (event.key === 'Home') {
        event.preventDefault()
        focusTabByIndex(0)
        return
    }
    if (event.key === 'End') {
        event.preventDefault()
        focusTabByIndex(count - 1)
    }
}

function getButtonClasses(active: boolean): string {
    const base =
        'inline-flex min-h-8 items-center justify-center rounded-md px-2.5 py-1 text-xs font-medium transition-colors'
    return active
        ? `${base} bg-indigo-600 text-white shadow-2xs`
        : `${base} bg-transparent text-slate-700 hover:bg-white hover:text-slate-950`
}
</script>

<template>
    <Head title="Virtualized &amp; High-Volume — Scale Lab — Tabula Showcase" />

    <section class="space-y-5">
        <header class="space-y-1">
            <h1 class="text-xl font-semibold tracking-tight text-slate-900">
                Virtualized Scroll &amp; Unpaginated Slice Scaling
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                Switch between <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">@tanstack/vue-virtual</code> windowed chunk streaming over 1.05M shipments and deferred unpaginated slices (500–5,000 rows).
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.scaleVirtualized" />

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

        <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-4 py-2.5 shadow-2xs">
            <div
                ref="tablistEl"
                role="tablist"
                aria-label="Scale high-volume table mode"
                class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-0.5"
            >
                <button
                    v-for="(tab, index) in virtualizedTabs"
                    :id="`virtualized-tab-${tab.key}`"
                    :key="tab.key"
                    type="button"
                    role="tab"
                    :data-virtualized-tab="tab.key"
                    :aria-selected="activeTab === tab.key"
                    :aria-controls="`virtualized-panel-${tab.key}`"
                    :tabindex="activeTab === tab.key ? 0 : -1"
                    :class="getButtonClasses(activeTab === tab.key)"
                    @click="activeTab = tab.key"
                    @keydown="onTabKeydown($event, index)"
                >
                    {{ tab.label }}
                </button>
            </div>

            <div
                v-if="activeTab === 'virtualized'"
                data-testid="virtual-quick-jump"
                class="flex flex-wrap items-center gap-1.5"
            >
                <span class="text-xs font-medium text-slate-600">Quick Jump:</span>
                <button
                    v-for="target in VIRTUAL_JUMP_TARGETS"
                    :key="target.key"
                    type="button"
                    :data-virtual-jump="target.key"
                    :disabled="virtualizedTableHandle === null"
                    class="rounded border border-slate-300 bg-white px-2 py-1 text-xs font-medium text-slate-800 hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-50"
                    @click="jumpToVirtualTarget(target.resolve)"
                >
                    {{ target.label }}
                </button>
                <form class="flex items-center gap-1" @submit.prevent="submitVirtualJump">
                    <input
                        v-model="virtualJumpInput"
                        data-testid="virtual-jump-input"
                        type="number"
                        min="1"
                        inputmode="numeric"
                        aria-label="Jump to row number"
                        placeholder="Row #"
                        class="w-24 rounded border border-slate-300 px-2 py-1 font-mono text-xs tabular-nums"
                    />
                    <button
                        type="submit"
                        data-testid="virtual-jump-go"
                        :disabled="virtualizedTableHandle === null"
                        class="rounded bg-slate-900 px-2.5 py-1 text-xs font-medium text-white hover:bg-slate-700 disabled:cursor-not-allowed disabled:opacity-50"
                    >
                        Go
                    </button>
                </form>
            </div>

            <div
                v-else
                data-testid="unpaginated-stress-controls"
                class="flex flex-wrap items-center gap-2"
            >
                <span class="text-xs font-medium text-slate-600">Slice Size:</span>
                <div
                    role="group"
                    aria-label="Stress slice row count"
                    class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-0.5"
                >
                    <button
                        v-for="size in SLICE_OPTIONS"
                        :key="size"
                        type="button"
                        :data-slice-option="size"
                        :aria-pressed="props.activeSlice === size"
                        :disabled="isSwitchingSlice"
                        :class="getButtonClasses(props.activeSlice === size)"
                        @click="selectSlice(size)"
                    >
                        {{ formatNumber(size) }}
                    </button>
                </div>
                <span
                    data-testid="unpaginated-stress-deferred-status"
                    class="rounded-full px-2.5 py-0.5 font-mono text-[11px] font-semibold ring-1 ring-inset"
                    :class="
                        props.unpaginatedStressTable !== undefined
                            ? 'bg-emerald-50 text-emerald-800 ring-emerald-200'
                            : 'bg-amber-50 text-amber-900 ring-amber-200'
                    "
                >
                    {{
                        props.unpaginatedStressTable === undefined
                            ? 'Streaming Deferred Prop'
                            : `Slice <= ${formatNumber(props.activeSlice)} Hydrated`
                    }}
                </span>
            </div>
        </div>

        <div
            v-if="activeTab === 'virtualized'"
            id="virtualized-panel-virtualized"
            ref="virtualizedPanelEl"
            role="tabpanel"
            aria-labelledby="virtualized-tab-virtualized"
            data-testid="stress-tabpanel-virtualized"
            class="space-y-4"
        >
            <div v-if="props.virtualizedTable === null" data-testid="virtualized-not-ready" class="rounded-xl border border-slate-200 bg-white p-6 text-center text-xs text-slate-600">
                Virtualized shipments table awaits stress dataset seeding (<code class="font-mono">{{ props.seedCommand }}</code>).
            </div>

            <DataTable
                v-else
                :initial="props.virtualizedTable"
                :transport="props.virtualizedTransport"
                :max-height="VIRTUAL_MAX_HEIGHT"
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

            <details class="rounded-xl border border-slate-200 bg-white shadow-2xs">
                <summary class="cursor-pointer select-none px-4 py-3 text-xs font-semibold text-slate-800 hover:bg-slate-50/80 sm:px-5">
                    Virtual Window &amp; Chunk Telemetry
                </summary>
                <dl
                    data-testid="virtual-telemetry"
                    aria-live="off"
                    class="grid grid-cols-2 gap-2 border-t border-slate-200 p-4 font-mono text-[11px] text-slate-700 sm:grid-cols-5"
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
                        <dt class="text-slate-500">Rendered DOM Rows</dt>
                        <dd data-testid="virtual-telemetry-dom-rows" class="tabular-nums">
                            {{ virtualizedRenderedRows }}
                        </dd>
                    </div>
                    <div class="rounded-md bg-slate-50 px-2.5 py-1.5">
                        <dt class="text-slate-500">Max Height</dt>
                        <dd data-testid="virtual-telemetry-max-height">{{ VIRTUAL_MAX_HEIGHT }}</dd>
                    </div>
                </dl>
            </details>
        </div>

        <div
            v-else
            id="virtualized-panel-slice"
            role="tabpanel"
            aria-labelledby="virtualized-tab-slice"
            data-testid="unpaginated-stress-panel"
            class="space-y-4"
        >
            <div
                v-if="props.unpaginatedStressTable !== undefined && props.unpaginatedStressTable.data.length === 0"
                data-testid="unpaginated-stress-empty-banner"
                class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-xs text-amber-900"
            >
                No shipments returned in this unpaginated stress slice. Run <code class="font-mono">{{ props.seedCommand }}</code> if unseeded.
            </div>

            <DataTable
                :key="props.activeSlice"
                :initial="props.unpaginatedStressTable"
                :transport="props.stressTransport"
                :skeleton-rows="8"
                :skeleton-columns="7"
                max-height="520px"
                :top-scrollbar="true"
            />
        </div>
    </section>
</template>

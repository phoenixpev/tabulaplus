<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3'
import { VUE_QUERY_CLIENT, useQueryClient, type QueryClient } from '@tanstack/vue-query'
import { computed, inject, shallowRef } from 'vue'
import {
    DataTable,
    TableSkeleton,
    type RowLockConfigSchema,
    type TableInitialPayload,
    type TableRow,
    type TableSchema,
    type TableTransport,
} from '@tabula'
import DemoFeatureChecklist from '@/components/DemoFeatureChecklist.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import type { TabulaCellRecord } from '@/types/demo'
import type {
    ProductsCollectionTableCells,
    ProductsQueryBuilderTableCells,
    ViewModesShowcaseTableCells,
} from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type ViewModesCells = TabulaCellRecord<ViewModesShowcaseTableCells>
type ProductsCollectionCells = TabulaCellRecord<ProductsCollectionTableCells>
type ProductsQueryBuilderCells = TabulaCellRecord<ProductsQueryBuilderTableCells>
type GridColsOption = 2 | 3 | 4 | 5
type TimelineOrientationOption = 'horizontal' | 'vertical'

const GRID_COLS_OPTIONS: readonly GridColsOption[] = [2, 3, 4, 5]

const props = defineProps<{
    viewModesTable: TableInitialPayload<ViewModesCells>
    collectionProductsTable: TableInitialPayload<ProductsCollectionCells>
    queryBuilderProductsTable?: TableInitialPayload<ProductsQueryBuilderCells> | undefined
    transport?: TableTransport<TableRow<ViewModesCells>> | undefined
}>()

const queryClient: QueryClient | null =
    inject<QueryClient | null>(VUE_QUERY_CLIENT, null) !== null ? useQueryClient() : null

const isSwitchingControls = shallowRef(false)

function readQueryParam(name: string): string | null {
    if (typeof window === 'undefined') {
        return null
    }
    return new URLSearchParams(window.location.search).get(name)
}

const activeGridCols = computed<GridColsOption>(() => {
    const gridMode = props.viewModesTable.schema.view_modes.find((mode) => mode.key === 'grid')
    const raw = gridMode?.props?.['items_per_row']
    if (raw === 2 || raw === 3 || raw === 4 || raw === 5) {
        return raw
    }
    return 3
})

const activeTimelineOrientation = computed<TimelineOrientationOption>(() => {
    const timelineMode = props.viewModesTable.schema.view_modes.find(
        (mode) => mode.key === 'timeline',
    )
    return timelineMode?.props?.['orientation'] === 'vertical' ? 'vertical' : 'horizontal'
})

const activeMobileCards = computed<boolean>(
    () => props.viewModesTable.schema.mobile_layout?.mode === 'cards',
)

interface BackendLockingSchema {
    enabled?: boolean | undefined
    ttl_seconds?: number | undefined
    heartbeat_seconds?: number | undefined
    block_other_editors?: boolean | undefined
}

function isRecord(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null && !Array.isArray(value)
}

function extractBackendLocking(schema: TableSchema): BackendLockingSchema | null {
    if (!('locking' in schema) || !isRecord(schema.locking)) {
        return null
    }

    const raw = schema.locking
    return {
        enabled: typeof raw['enabled'] === 'boolean' ? raw['enabled'] : undefined,
        ttl_seconds:
            typeof raw['ttl_seconds'] === 'number' && Number.isFinite(raw['ttl_seconds'])
                ? raw['ttl_seconds']
                : undefined,
        heartbeat_seconds:
            typeof raw['heartbeat_seconds'] === 'number' && Number.isFinite(raw['heartbeat_seconds'])
                ? raw['heartbeat_seconds']
                : undefined,
        block_other_editors:
            typeof raw['block_other_editors'] === 'boolean'
                ? raw['block_other_editors']
                : undefined,
    }
}

const effectiveViewModesTable = computed<TableInitialPayload<ViewModesCells>>(() => {
    const base = props.viewModesTable
    if (base.schema.lock_config != null) {
        return base
    }

    const locking = extractBackendLocking(base.schema)
    if (locking?.enabled !== true) {
        return base
    }

    const lockConfig: RowLockConfigSchema = {
        ttl_seconds: locking.ttl_seconds ?? 60,
        heartbeat_seconds: locking.heartbeat_seconds ?? 20,
        block_other_editors: locking.block_other_editors ?? false,
    }

    return {
        ...base,
        schema: {
            ...base.schema,
            lock_config: lockConfig,
        },
    }
})

const activeHardLock = computed<boolean>(() => {
    const schema = effectiveViewModesTable.value.schema
    const blockFlag =
        schema.lock_config?.block_other_editors ??
        extractBackendLocking(schema)?.block_other_editors
    if (typeof blockFlag === 'boolean') {
        return blockFlag
    }
    return readQueryParam('hard_lock') === '1'
})

const tableInstanceKey = computed(
    () =>
        `${activeGridCols.value}:${activeTimelineOrientation.value}:${activeMobileCards.value ? '1' : '0'}:${activeHardLock.value ? '1' : '0'}`,
)

function switchViewModeControls(next: {
    gridCols?: GridColsOption
    timelineOrientation?: TimelineOrientationOption
    mobileCards?: boolean
    hardLock?: boolean
}): void {
    if (isSwitchingControls.value) {
        return
    }

    const nextGridCols = next.gridCols ?? activeGridCols.value
    const nextTimelineOrientation = next.timelineOrientation ?? activeTimelineOrientation.value
    const nextMobileCards = next.mobileCards ?? activeMobileCards.value
    const nextHardLock = next.hardLock ?? activeHardLock.value

    if (
        nextGridCols === activeGridCols.value &&
        nextTimelineOrientation === activeTimelineOrientation.value &&
        nextMobileCards === activeMobileCards.value &&
        nextHardLock === activeHardLock.value
    ) {
        return
    }

    queryClient?.removeQueries({
        queryKey: [props.viewModesTable.endpoints.get],
    })

    const currentMode = readQueryParam('mode')

    isSwitchingControls.value = true
    router.get(
        '/demo/view-modes',
        {
            grid_cols: nextGridCols,
            timeline_orientation: nextTimelineOrientation,
            mobile_cards: nextMobileCards ? '1' : '0',
            hard_lock: nextHardLock ? '1' : '0',
            ...(currentMode ? { mode: currentMode } : {}),
        },
        {
            preserveScroll: true,
            onFinish: () => {
                isSwitchingControls.value = false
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
</script>

<template>
    <Head title="View Modes & UX — Tabula Showcase" />

    <section class="space-y-8">
        <div class="space-y-6">
            <header class="space-y-1.5">
                <div class="flex flex-wrap items-center gap-2">
                    <span
                        class="inline-flex items-center rounded-md bg-indigo-50 px-2 py-0.5 font-mono text-xs font-medium text-indigo-800 ring-1 ring-inset ring-indigo-200/80"
                    >
                        M5 View Modes &amp; UX
                    </span>
                    <span class="text-xs font-medium text-slate-600">
                        9 View Modes · Grid Row Pagination · Kanban Swimlanes · Line &amp; Area Charts · Top/Bottom Pins
                    </span>
                </div>
                <h1 class="text-2xl font-semibold tracking-tight text-slate-900">
                    View Modes, Charts &amp; Operational UX
                </h1>
                <p class="max-w-3xl text-sm text-slate-600">
                    Switch between Table, List, SplitInbox, Grid (<code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">itemsPerRow</code> + zero orphan cards), Kanban (<code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">swimlaneBy('category')</code>), Calendar, Timeline (Horizontal/Vertical), Map (clustered + viewport-filtered), and <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">Invoice Strip</code> (<code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">demo:view-invoice-strip</code>). Inspect Donut, Bar, Line (<code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">Aggregate::Avg</code>), and Area charts, batch editing with soft/hard row locking, top VIP &amp; bottom Cancelled pins, mobile card layout, or press <kbd class="rounded border border-slate-300 bg-slate-50 px-1.5 py-0.5 font-mono text-[11px] text-slate-700">Cmd/Ctrl+K</kbd>.
                </p>
            </header>

            <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.viewModes" />

            <section
                aria-label="View mode and UX controls"
                class="flex flex-wrap items-center justify-between gap-4 rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:px-5"
            >
                <div class="flex flex-wrap items-center gap-x-6 gap-y-3">
                    <div class="space-y-1.5">
                        <span class="block text-xs font-medium text-slate-600">
                            Grid Cards / Row
                        </span>
                        <div
                            role="group"
                            aria-label="Grid cards per row"
                            class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-1"
                        >
                            <button
                                v-for="cols in GRID_COLS_OPTIONS"
                                :key="cols"
                                type="button"
                                :data-grid-cols="cols"
                                :aria-pressed="activeGridCols === cols"
                                :disabled="isSwitchingControls"
                                :class="getSwitcherButtonClasses(activeGridCols === cols)"
                                @click="switchViewModeControls({ gridCols: cols })"
                            >
                                {{ cols }} / row
                            </button>
                        </div>
                    </div>

                    <div class="space-y-1.5">
                        <span class="block text-xs font-medium text-slate-600">
                            Timeline Orientation
                        </span>
                        <div
                            role="group"
                            aria-label="Timeline orientation"
                            class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-1"
                        >
                            <button
                                type="button"
                                data-timeline-orientation="horizontal"
                                :aria-pressed="activeTimelineOrientation === 'horizontal'"
                                :disabled="isSwitchingControls"
                                :class="getSwitcherButtonClasses(activeTimelineOrientation === 'horizontal')"
                                @click="switchViewModeControls({ timelineOrientation: 'horizontal' })"
                            >
                                Horizontal
                            </button>
                            <button
                                type="button"
                                data-timeline-orientation="vertical"
                                :aria-pressed="activeTimelineOrientation === 'vertical'"
                                :disabled="isSwitchingControls"
                                :class="getSwitcherButtonClasses(activeTimelineOrientation === 'vertical')"
                                @click="switchViewModeControls({ timelineOrientation: 'vertical' })"
                            >
                                Vertical
                            </button>
                        </div>
                    </div>

                    <div class="space-y-1.5">
                        <span class="block text-xs font-medium text-slate-600">
                            Mobile Layout
                        </span>
                        <div
                            role="group"
                            aria-label="Mobile layout mode"
                            class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-1"
                        >
                            <button
                                type="button"
                                data-mobile-cards="0"
                                :aria-pressed="!activeMobileCards"
                                :disabled="isSwitchingControls"
                                :class="getSwitcherButtonClasses(!activeMobileCards)"
                                @click="switchViewModeControls({ mobileCards: false })"
                            >
                                Auto (Breakpoint)
                            </button>
                            <button
                                type="button"
                                data-mobile-cards="1"
                                :aria-pressed="activeMobileCards"
                                :disabled="isSwitchingControls"
                                :class="getSwitcherButtonClasses(activeMobileCards)"
                                @click="switchViewModeControls({ mobileCards: true })"
                            >
                                Force Cards
                            </button>
                        </div>
                    </div>

                    <div class="space-y-1.5">
                        <span class="block text-xs font-medium text-slate-600">
                            Edit Lock Mode
                        </span>
                        <div
                            role="group"
                            aria-label="Edit lock mode"
                            class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-1"
                        >
                            <button
                                type="button"
                                data-hard-lock="0"
                                :aria-pressed="!activeHardLock"
                                :disabled="isSwitchingControls"
                                :class="getSwitcherButtonClasses(!activeHardLock)"
                                @click="switchViewModeControls({ hardLock: false })"
                            >
                                Soft Advisory
                            </button>
                            <button
                                type="button"
                                data-hard-lock="1"
                                :aria-pressed="activeHardLock"
                                :disabled="isSwitchingControls"
                                :class="getSwitcherButtonClasses(activeHardLock)"
                                @click="switchViewModeControls({ hardLock: true })"
                            >
                                Hard Block Others
                            </button>
                        </div>
                    </div>
                </div>

                <span
                    v-if="isSwitchingControls"
                    role="status"
                    aria-live="polite"
                    class="inline-flex items-center gap-2 rounded-full border border-indigo-200 bg-indigo-50 px-3 py-1 text-xs font-medium text-indigo-800"
                >
                    <span class="size-2 animate-pulse rounded-full bg-indigo-600" aria-hidden="true" />
                    Updating view options…
                </span>
            </section>

            <DataTable
                :key="tableInstanceKey"
                :initial="effectiveViewModesTable"
                :transport="props.transport"
            />
        </div>

        <section
            aria-label="Alternative DataSource drivers"
            class="space-y-4 border-t border-slate-200 pt-6"
        >
            <div class="space-y-1">
                <h2 class="text-lg font-semibold text-slate-900">
                    Non-Eloquent DataSource Drivers
                </h2>
                <p class="text-xs text-slate-600">
                    Compare an in-memory <code class="font-mono text-slate-800">CollectionDataSource</code> side-by-side with a deferred Inertia <code class="font-mono text-slate-800">QueryBuilderDataSource</code> showing <code class="font-mono text-slate-800">&lt;TableSkeleton&gt;</code> while streaming.
                </p>
            </div>

            <div class="grid grid-cols-1 gap-6 xl:grid-cols-2">
                <article class="min-w-0 space-y-2.5 rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <h3 class="text-sm font-semibold text-slate-900">
                                CollectionDataSource
                            </h3>
                            <p class="text-xs text-slate-600">
                                In-memory sorting, search, and filtering over <code class="font-mono text-slate-800">ProductsCollectionTable</code>.
                            </p>
                        </div>
                        <span class="rounded bg-emerald-50 px-2 py-0.5 font-mono text-[11px] font-medium text-emerald-800 ring-1 ring-inset ring-emerald-200">
                            Sync Prop
                        </span>
                    </div>

                    <DataTable :initial="props.collectionProductsTable" />
                </article>

                <article class="min-w-0 space-y-2.5 rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <h3 class="text-sm font-semibold text-slate-900">
                                QueryBuilderDataSource
                            </h3>
                            <p class="text-xs text-slate-600">
                                Raw SQL builder over <code class="font-mono text-slate-800">DB::table('products')</code> via <code class="font-mono text-slate-800">toDeferredInertiaProp()</code>.
                            </p>
                        </div>
                        <span class="rounded bg-amber-50 px-2 py-0.5 font-mono text-[11px] font-medium text-amber-800 ring-1 ring-inset ring-amber-200">
                            Deferred Prop
                        </span>
                    </div>

                    <DataTable :initial="props.queryBuilderProductsTable">
                        <template #loading>
                            <TableSkeleton />
                        </template>
                    </DataTable>
                </article>
            </div>
        </section>
    </section>
</template>

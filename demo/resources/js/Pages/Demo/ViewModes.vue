<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3'
import { VUE_QUERY_CLIENT, useQueryClient, type QueryClient } from '@tanstack/vue-query'
import {
    DataTable,
    type TableInitialPayload,
    type TableRow,
    type TableTransport,
} from '@tabula'
import { computed, inject, shallowRef } from 'vue'
import DemoFeatureChecklist from '@/components/DemoFeatureChecklist.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import type { TabulaCellRecord } from '@/types/demo'
import type { ViewModesShowcaseTableCells } from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type ViewModesCells = TabulaCellRecord<ViewModesShowcaseTableCells>
type GridColsOption = 2 | 3 | 4 | 5
type TimelineOrientationOption = 'horizontal' | 'vertical'

const GRID_COLS_OPTIONS: readonly GridColsOption[] = [2, 3, 4, 5]

const props = defineProps<{
    viewModesTable: TableInitialPayload<ViewModesCells>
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

const tableInstanceKey = computed(
    () =>
        `${activeGridCols.value}:${activeTimelineOrientation.value}:${activeMobileCards.value ? '1' : '0'}`,
)

function updateViewModeControls(next: {
    gridCols?: GridColsOption
    timelineOrientation?: TimelineOrientationOption
    mobileCards?: boolean
}): void {
    if (isSwitchingControls.value) {
        return
    }

    const grid_cols = next.gridCols ?? activeGridCols.value
    const timeline_orientation = next.timelineOrientation ?? activeTimelineOrientation.value
    const mobileCards = next.mobileCards ?? activeMobileCards.value

    if (
        grid_cols === activeGridCols.value &&
        timeline_orientation === activeTimelineOrientation.value &&
        mobileCards === activeMobileCards.value
    ) {
        return
    }

    const currentMode = readQueryParam('mode')

    queryClient?.removeQueries({
        queryKey: [props.viewModesTable.endpoints.get],
    })

    isSwitchingControls.value = true
    router.get(
        '/demo/view-modes',
        {
            grid_cols,
            timeline_orientation,
            mobile_cards: mobileCards ? '1' : '0',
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

    return active
        ? `${base} bg-indigo-600 text-white shadow-2xs`
        : `${base} bg-transparent text-slate-700 hover:bg-white hover:text-slate-950`
}
</script>

<template>
    <Head title="View Modes &amp; Charts — Tabula Showcase" />

    <section class="space-y-5">
        <header class="space-y-1">
            <h1 class="text-xl font-semibold tracking-tight text-slate-900">
                View Modes &amp; Charts
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                All 9 interactive view modes (<code class="font-mono text-xs">Table</code>, <code class="font-mono text-xs">Grid</code>, <code class="font-mono text-xs">List</code>, <code class="font-mono text-xs">Kanban</code>, <code class="font-mono text-xs">Calendar</code>, <code class="font-mono text-xs">Timeline</code>, <code class="font-mono text-xs">Map</code>, <code class="font-mono text-xs">Split Inbox</code>, <code class="font-mono text-xs">Custom</code>), 4 <code class="font-mono text-xs">ChartSeries</code>, 3 ops presets, <code class="font-mono text-xs">SoftDeletesPlugin</code>, and <code class="font-mono text-xs">poll(30)</code>.
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.viewModes" />

        <div class="flex flex-wrap items-center gap-4 rounded-xl border border-slate-200 bg-white px-4 py-2.5 shadow-2xs">
            <div class="flex items-center gap-1.5">
                <span class="text-xs font-medium text-slate-600">Grid Columns:</span>
                <div
                    role="group"
                    aria-label="Grid columns"
                    class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-0.5"
                >
                    <button
                        v-for="cols in GRID_COLS_OPTIONS"
                        :key="cols"
                        type="button"
                        :data-grid-cols="cols"
                        :aria-pressed="activeGridCols === cols"
                        :disabled="isSwitchingControls"
                        :class="getSwitcherButtonClasses(activeGridCols === cols)"
                        @click="updateViewModeControls({ gridCols: cols })"
                    >
                        {{ cols }}
                    </button>
                </div>
            </div>

            <div class="flex items-center gap-1.5">
                <span class="text-xs font-medium text-slate-600">Timeline:</span>
                <div
                    role="group"
                    aria-label="Timeline orientation"
                    class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-0.5"
                >
                    <button
                        type="button"
                        data-timeline-orientation="horizontal"
                        :aria-pressed="activeTimelineOrientation === 'horizontal'"
                        :disabled="isSwitchingControls"
                        :class="getSwitcherButtonClasses(activeTimelineOrientation === 'horizontal')"
                        @click="updateViewModeControls({ timelineOrientation: 'horizontal' })"
                    >
                        Horizontal
                    </button>
                    <button
                        type="button"
                        data-timeline-orientation="vertical"
                        :aria-pressed="activeTimelineOrientation === 'vertical'"
                        :disabled="isSwitchingControls"
                        :class="getSwitcherButtonClasses(activeTimelineOrientation === 'vertical')"
                        @click="updateViewModeControls({ timelineOrientation: 'vertical' })"
                    >
                        Vertical
                    </button>
                </div>
            </div>

            <div class="flex items-center gap-1.5">
                <span class="text-xs font-medium text-slate-600">Mobile:</span>
                <div
                    role="group"
                    aria-label="Mobile layout mode"
                    class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-0.5"
                >
                    <button
                        type="button"
                        data-mobile-cards="0"
                        :aria-pressed="!activeMobileCards"
                        :disabled="isSwitchingControls"
                        :class="getSwitcherButtonClasses(!activeMobileCards)"
                        @click="updateViewModeControls({ mobileCards: false })"
                    >
                        Auto Table
                    </button>
                    <button
                        type="button"
                        data-mobile-cards="1"
                        :aria-pressed="activeMobileCards"
                        :disabled="isSwitchingControls"
                        :class="getSwitcherButtonClasses(activeMobileCards)"
                        @click="updateViewModeControls({ mobileCards: true })"
                    >
                        Force Cards
                    </button>
                </div>
            </div>
        </div>

        <DataTable
            :key="tableInstanceKey"
            :initial="props.viewModesTable"
            :transport="props.transport"
        />
    </section>
</template>

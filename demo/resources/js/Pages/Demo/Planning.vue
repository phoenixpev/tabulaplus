<script setup lang="ts">
import { Head, usePage } from '@inertiajs/vue3'
import { computed, shallowRef } from 'vue'
import {
    DataTable,
    type DatePeriod,
    type TableInitialPayload,
    type TableRow,
    type TableTransport,
    type UseServerTableReturn,
} from '@tabula'
import DemoFeatureChecklist from '@/components/DemoFeatureChecklist.vue'
import StressTableBridge from '@/components/stress/StressTableBridge.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import type {
    DemoPersonaRole,
    DemoSharedPageProps,
    TabulaCellRecord,
} from '@/types/demo'
import type { PlanningWbsTableCells } from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type PlanningCells = TabulaCellRecord<PlanningWbsTableCells>
type PlanningModeKey = 'tree' | 'gantt' | 'table'

const PLANNING_MODES: ReadonlyArray<{ key: PlanningModeKey; label: string; badge: string }> = [
    { key: 'tree', label: 'TreeGrid View', badge: 'FEAT-05' },
    { key: 'gantt', label: 'Gantt View', badge: 'FEAT-07' },
    { key: 'table', label: 'Flat WBS Table', badge: 'Table' },
]

const GANTT_ZOOM_OPTIONS: ReadonlyArray<{ period: DatePeriod; label: string }> = [
    { period: 'day', label: 'Day' },
    { period: 'week', label: 'Week' },
    { period: 'month', label: 'Month' },
    { period: 'quarter', label: 'Quarter' },
]

const props = defineProps<{
    planningWbsTable: TableInitialPayload<PlanningCells>
    transport?: TableTransport<TableRow<PlanningCells>> | undefined
}>()

const page = typeof usePage === 'function' ? usePage<DemoSharedPageProps>() : undefined
const tableHandle = shallowRef<UseServerTableReturn<PlanningCells> | null>(null)

const activePersonaRole = computed<DemoPersonaRole>(() => {
    const role = page?.props?.demoPersona?.role
    if (role === 'admin' || role === 'manager' || role === 'viewer' || role === 'guest') {
        return role
    }
    return 'guest'
})

const canMutate = computed<boolean>(
    () => activePersonaRole.value === 'admin' || activePersonaRole.value === 'manager',
)

const fallbackMode = computed<PlanningModeKey>(() => {
    const stateMode = props.planningWbsTable.state.mode
    if (stateMode === 'tree' || stateMode === 'gantt' || stateMode === 'table') {
        return stateMode
    }
    const defaultMode = props.planningWbsTable.schema.view_modes.find((m) => m.default)?.key
    if (defaultMode === 'tree' || defaultMode === 'gantt' || defaultMode === 'table') {
        return defaultMode
    }
    return 'tree'
})

const activeMode = computed<string>(
    () => tableHandle.value?.viewMode.value ?? fallbackMode.value,
)

const activeZoom = computed<DatePeriod>(() => {
    const qPeriod = tableHandle.value?.queryState.value.date_period
    if (qPeriod === 'day' || qPeriod === 'week' || qPeriod === 'month' || qPeriod === 'quarter') {
        return qPeriod
    }
    const ganttMode = props.planningWbsTable.schema.view_modes.find((m) => m.key === 'gantt')
    const rawDefault = ganttMode?.props?.['default_period']
    if (
        rawDefault === 'day' ||
        rawDefault === 'week' ||
        rawDefault === 'month' ||
        rawDefault === 'quarter'
    ) {
        return rawDefault
    }
    return 'week'
})

function onTableReady(table: UseServerTableReturn<PlanningCells>): void {
    tableHandle.value = table
}

function onTableDispose(): void {
    tableHandle.value = null
}

function selectMode(modeKey: PlanningModeKey): void {
    tableHandle.value?.setViewMode(modeKey)
}

function selectGanttZoom(period: DatePeriod): void {
    const handle = tableHandle.value
    if (!handle) {
        return
    }
    if (handle.viewMode.value !== 'gantt') {
        handle.setViewMode('gantt')
    }
    handle.setDatePeriod(period)
}

function getSwitcherButtonClass(active: boolean): string {
    const base =
        'inline-flex min-h-8 items-center gap-1.5 rounded-md px-3 py-1 text-xs font-medium transition-colors'
    if (active) {
        return `${base} bg-indigo-600 text-white shadow-2xs`
    }
    return `${base} bg-transparent text-slate-700 hover:bg-white hover:text-slate-950`
}
</script>

<template>
    <Head title="TreeGrid & Gantt — Tabula Showcase" />

    <section class="space-y-6">
        <header class="space-y-1.5">
            <div class="flex flex-wrap items-center gap-2">
                <span
                    class="inline-flex items-center rounded-md bg-indigo-50 px-2 py-0.5 font-mono text-xs font-medium text-indigo-800 ring-1 ring-inset ring-indigo-200/80"
                >
                    PLAN · FEAT-05 · FEAT-07
                </span>
                <span class="text-xs font-medium text-slate-600">
                    Lazy TreeGrid Rollups · Drag-to-Reparent + Undo · Resource Gantt · Milestones · Dependencies · Capacity
                </span>
            </div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">
                Hierarchical Tree-Grid &amp; Resource Gantt Planning
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                Explore hierarchical WBS initiatives (<code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">PlanningWbsTable</code>) across <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">TreeGridView</code> (lazy subtree loading, parent sum/avg rollups, drag-to-reparent with 30s undo) and <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">GanttView</code> (milestone diamonds, <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">depends_on</code> links, 40h/week capacity overload thresholds, and drag reschedule/resize/reassign).
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.planning" />

        <!-- Quick Mode & Gantt Zoom Bar -->
        <section
            data-testid="planning-controls"
            aria-label="Planning view mode and Gantt zoom controls"
            class="flex flex-wrap items-center justify-between gap-4 rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:px-5"
        >
            <div class="flex flex-wrap items-center gap-6">
                <div class="space-y-1.5">
                    <span class="block text-xs font-medium text-slate-600">Quick View Mode</span>
                    <div
                        role="group"
                        aria-label="Planning quick mode"
                        class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-1"
                    >
                        <button
                            v-for="mode in PLANNING_MODES"
                            :key="mode.key"
                            type="button"
                            :data-planning-mode="mode.key"
                            :aria-pressed="activeMode === mode.key"
                            :class="getSwitcherButtonClass(activeMode === mode.key)"
                            @click="selectMode(mode.key)"
                        >
                            <span>{{ mode.label }}</span>
                            <span
                                class="rounded px-1.5 py-0.5 font-mono text-[10px]"
                                :class="
                                    activeMode === mode.key
                                        ? 'bg-indigo-500 text-white'
                                        : 'bg-white text-slate-600'
                                "
                            >
                                {{ mode.badge }}
                            </span>
                        </button>
                    </div>
                </div>

                <div class="space-y-1.5">
                    <span class="block text-xs font-medium text-slate-600">Gantt Zoom Window</span>
                    <div
                        role="group"
                        aria-label="Gantt zoom window"
                        class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-1"
                    >
                        <button
                            v-for="zoom in GANTT_ZOOM_OPTIONS"
                            :key="zoom.period"
                            type="button"
                            :data-gantt-zoom="zoom.period"
                            :aria-pressed="activeMode === 'gantt' && activeZoom === zoom.period"
                            :class="getSwitcherButtonClass(activeMode === 'gantt' && activeZoom === zoom.period)"
                            @click="selectGanttZoom(zoom.period)"
                        >
                            {{ zoom.label }}
                        </button>
                    </div>
                </div>
            </div>

            <span
                class="rounded-full px-2.5 py-1 font-mono text-[11px] font-semibold ring-1 ring-inset"
                :class="
                    canMutate
                        ? 'bg-emerald-50 text-emerald-800 ring-emerald-200'
                        : 'bg-slate-100 text-slate-700 ring-slate-200'
                "
            >
                {{
                    canMutate
                        ? `${activePersonaRole}: Reparent & Gantt Drag Enabled`
                        : `${activePersonaRole}: Read-Only (Switch to Manager/Admin to drag)`
                }}
            </span>
        </section>

        <DataTable :initial="props.planningWbsTable" :transport="props.transport">
            <template #toolbar-actions="{ table }">
                <StressTableBridge
                    :table="table"
                    @ready="onTableReady"
                    @dispose="onTableDispose"
                />
            </template>
        </DataTable>

        <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
            <article class="rounded-xl border border-slate-200 bg-white p-4 text-xs shadow-xs">
                <h2 class="font-semibold text-slate-900">
                    FEAT-05 · TreeGrid Highlights
                </h2>
                <ul class="mt-2 space-y-1 text-slate-600">
                    <li>
                        <strong>Lazy Children:</strong> Expand initiatives (<code class="font-mono text-slate-800">WBS-1..WBS-4</code>) to fetch workstreams &amp; leaf tasks on demand.
                    </li>
                    <li>
                        <strong>Parent Rollups:</strong> Sums <code class="font-mono text-slate-800">budget_cents</code>, <code class="font-mono text-slate-800">estimated_hours</code>, <code class="font-mono text-slate-800">actual_hours</code> and averages <code class="font-mono text-slate-800">progress_percent</code>.
                    </li>
                    <li>
                        <strong>Reparent + Undo:</strong> Drag tasks between workstreams with a 30-second timed undo toast.
                    </li>
                </ul>
            </article>

            <article class="rounded-xl border border-slate-200 bg-white p-4 text-xs shadow-xs">
                <h2 class="font-semibold text-slate-900">
                    FEAT-07 · Resource Gantt Highlights
                </h2>
                <ul class="mt-2 space-y-1 text-slate-600">
                    <li>
                        <strong>Milestones &amp; Dependencies:</strong> Milestone diamonds (<code class="font-mono text-slate-800">WBS-4.2.M</code>) and <code class="font-mono text-slate-800">depends_on_id</code> connectors.
                    </li>
                    <li>
                        <strong>Capacity Overload:</strong> Resource team lanes track <code class="font-mono text-slate-800">40h/week</code> with 85% warning &amp; 100% overload badges.
                    </li>
                    <li>
                        <strong>Direct Manipulation:</strong> Drag bars to reschedule, drag edges to resize, or drag across team lanes to reassign.
                    </li>
                </ul>
            </article>
        </div>
    </section>
</template>

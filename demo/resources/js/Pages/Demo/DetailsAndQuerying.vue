<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3'
import { VUE_QUERY_CLIENT, useQueryClient, type QueryClient } from '@tanstack/vue-query'
import { computed, inject, shallowRef, watch } from 'vue'
import {
    DataTable,
    tableSearchCoordinator,
    type FilterValue,
    type TableInitialPayload,
    type TableRow,
    type TableTransport,
} from '@tabula'
import DemoFeatureChecklist from '@/components/DemoFeatureChecklist.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import type { DemoTeamSummary, TabulaCellRecord } from '@/types/demo'
import type { DetailsAndQueryingTableCells } from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type DetailsCells = TabulaCellRecord<DetailsAndQueryingTableCells>
type ExpandModeOption = 'lazy' | 'eager'

interface StructuredSearchChip {
    query: string
    label: string
}

const props = defineProps<{
    detailsTable: TableInitialPayload<DetailsCells>
    presentation: 'inline' | 'slide_over'
    teams: DemoTeamSummary[]
    transport?: TableTransport<TableRow<DetailsCells>> | undefined
}>()

const PRESENTATION_OPTIONS: ReadonlyArray<{ value: 'inline' | 'slide_over'; label: string }> = [
    { value: 'inline', label: 'Inline Expandable Row' },
    { value: 'slide_over', label: 'Slide-Over Drawer' },
]

const EXPAND_MODE_OPTIONS: ReadonlyArray<{ value: ExpandModeOption; label: string }> = [
    { value: 'lazy', label: 'Lazy (Fetch on Expand)' },
    { value: 'eager', label: 'Eager (Pre-loaded)' },
]

const STRUCTURED_SEARCH_CHIPS: readonly StructuredSearchChip[] = [
    { query: 'status:completed', label: 'status:completed' },
    { query: '-status:cancelled', label: '-status:cancelled' },
    { query: 'amount_cents:>=50000', label: 'amount_cents:>=50000' },
]

const queryClient: QueryClient | null =
    inject<QueryClient | null>(VUE_QUERY_CLIENT, null) !== null ? useQueryClient() : null

const isSwitchingPresentation = shallowRef(false)
const activeStructuredChip = shallowRef<string>(props.detailsTable.state.search ?? '')

const activeExpandMode = computed<ExpandModeOption>(() => {
    const raw =
        props.detailsTable.schema.row_component?.props?.['mode'] ??
        props.detailsTable.schema.row_component?.mode
    return raw === 'eager' ? 'eager' : 'lazy'
})

const activeGrouped = computed<boolean>(() => props.detailsTable.state.group_by !== null)

const tableInstanceKey = computed(
    () =>
        `${props.presentation}:${activeExpandMode.value}:${activeGrouped.value ? '1' : '0'}`,
)

watch(
    () => props.detailsTable.state.search,
    (nextSearch) => {
        activeStructuredChip.value = nextSearch ?? ''
    },
)

function switchDetailsOptions(next: {
    presentation?: 'inline' | 'slide_over'
    expandMode?: ExpandModeOption
    grouped?: boolean
}): void {
    if (isSwitchingPresentation.value) {
        return
    }

    const nextPresentation = next.presentation ?? props.presentation
    const nextExpandMode = next.expandMode ?? activeExpandMode.value
    const nextGrouped = next.grouped ?? activeGrouped.value

    if (
        nextPresentation === props.presentation &&
        nextExpandMode === activeExpandMode.value &&
        nextGrouped === activeGrouped.value
    ) {
        return
    }

    queryClient?.removeQueries({
        queryKey: [props.detailsTable.endpoints.get],
    })

    isSwitchingPresentation.value = true
    router.get(
        '/demo/details-and-querying',
        {
            presentation: nextPresentation,
            expand_mode: nextExpandMode,
            grouped: nextGrouped ? '1' : '0',
        },
        {
            preserveScroll: true,
            onFinish: () => {
                isSwitchingPresentation.value = false
            },
        },
    )
}

function applyStructuredSearch(query: string): void {
    activeStructuredChip.value = query
    tableSearchCoordinator.dispatchSearch([props.detailsTable.schema.name], query)
}

function formatNumericFilterValue(value: FilterValue): string {
    if (typeof value === 'number') {
        return Number.isFinite(value) ? String(value) : ''
    }

    return typeof value === 'string' ? value : ''
}

function onMinLineItemsChange(event: Event, setValue: (next: FilterValue) => void): void {
    const target = event.target
    if (!(target instanceof HTMLInputElement)) {
        return
    }

    const trimmed = target.value.trim()
    if (trimmed === '') {
        setValue(null)
        return
    }

    const parsed = Number(trimmed)
    if (!Number.isFinite(parsed)) {
        return
    }

    const next = Math.min(50, Math.max(0, Math.trunc(parsed)))
    target.value = String(next)
    setValue(next)
}

function getSwitcherButtonClasses(active: boolean): string {
    const base =
        'inline-flex min-h-8 items-center justify-center rounded-md px-3 py-1 text-xs font-medium transition-colors disabled:cursor-wait disabled:opacity-60'

    if (active) {
        return `${base} bg-indigo-600 text-white shadow-2xs`
    }

    return `${base} bg-transparent text-slate-700 hover:bg-white hover:text-slate-950`
}
</script>

<template>
    <Head title="Details & Sub-Tables — Tabula Showcase" />

    <section class="space-y-6">
        <header class="space-y-1.5">
            <div class="flex flex-wrap items-center gap-2">
                <span
                    class="inline-flex items-center rounded-md bg-indigo-50 px-2 py-0.5 font-mono text-xs font-medium text-indigo-800 ring-1 ring-inset ring-indigo-200/80"
                >
                    M4 Details &amp; Querying
                </span>
                <span class="text-xs font-medium text-slate-600">
                    Nested Tabbed Sub-Tables · Callback &amp; JSON Filters · Avg/Min/Max/Custom Summaries · Grouping
                </span>
            </div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">
                Details, Sub-Tables &amp; Advanced Querying
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                Explore tabbed <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">RowDetail::tabs()</code> with nested <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">OrderLineItemsTable</code> (<code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">tb_sc_...</code>), <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">DetailPresentation::Modal</code> actions, <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">CallbackFilter</code>, <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">Filter::jsonPath()</code>, <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">optionsFromQuery()</code>, bounded <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">NumberRangeFilter</code>, all 8 <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">DatePreset</code>s, <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">SummaryScope::Both</code> aggregates, structured search, and drag-reorder.
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.detailsAndQuerying" />

        <section
            aria-label="Detail presentation, expand mode, grouping, structured search, and team portals"
            class="space-y-4 rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:px-5"
        >
            <div class="flex flex-wrap items-center justify-between gap-4">
                <div class="flex flex-wrap items-center gap-x-6 gap-y-3">
                    <div class="space-y-1.5">
                        <span class="block text-xs font-medium text-slate-600">
                            Detail Presentation
                        </span>
                        <div
                            role="group"
                            aria-label="Detail presentation"
                            class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-1"
                        >
                            <button
                                v-for="option in PRESENTATION_OPTIONS"
                                :key="option.value"
                                type="button"
                                :data-presentation="option.value"
                                :aria-pressed="props.presentation === option.value"
                                :disabled="isSwitchingPresentation"
                                :class="getSwitcherButtonClasses(props.presentation === option.value)"
                                @click="switchDetailsOptions({ presentation: option.value })"
                            >
                                {{ option.label }}
                            </button>
                        </div>
                    </div>

                    <div class="space-y-1.5">
                        <span class="block text-xs font-medium text-slate-600">
                            Expand Mode
                        </span>
                        <div
                            role="group"
                            aria-label="Expand mode"
                            class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-1"
                        >
                            <button
                                v-for="option in EXPAND_MODE_OPTIONS"
                                :key="option.value"
                                type="button"
                                :data-expand-mode="option.value"
                                :aria-pressed="activeExpandMode === option.value"
                                :disabled="isSwitchingPresentation"
                                :class="getSwitcherButtonClasses(activeExpandMode === option.value)"
                                @click="switchDetailsOptions({ expandMode: option.value })"
                            >
                                {{ option.label }}
                            </button>
                        </div>
                    </div>

                    <div class="space-y-1.5">
                        <span class="block text-xs font-medium text-slate-600">
                            Default Row Grouping
                        </span>
                        <div
                            role="group"
                            aria-label="Default row grouping"
                            class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-1"
                        >
                            <button
                                type="button"
                                data-grouped-toggle="0"
                                :aria-pressed="!activeGrouped"
                                :disabled="isSwitchingPresentation"
                                :class="getSwitcherButtonClasses(!activeGrouped)"
                                @click="switchDetailsOptions({ grouped: false })"
                            >
                                Flat List
                            </button>
                            <button
                                type="button"
                                data-grouped-toggle="1"
                                :aria-pressed="activeGrouped"
                                :disabled="isSwitchingPresentation"
                                :class="getSwitcherButtonClasses(activeGrouped)"
                                @click="switchDetailsOptions({ grouped: true })"
                            >
                                Grouped by Status
                            </button>
                        </div>
                    </div>
                </div>

                <div class="space-y-1.5">
                    <span class="block text-xs font-medium text-slate-600">
                        Team-Scoped Portals (TableContext::route)
                    </span>
                    <div class="flex flex-wrap items-center gap-2">
                        <Link
                            v-for="team in props.teams"
                            :key="team.id"
                            :href="`/demo/teams/${team.slug}/orders`"
                            class="inline-flex min-h-8 items-center gap-1.5 rounded-lg border border-slate-200 bg-slate-50 px-3 py-1 text-xs font-medium text-slate-800 transition-colors hover:border-indigo-300 hover:bg-indigo-50 hover:text-indigo-900"
                        >
                            <span>{{ team.name }}</span>
                            <span class="rounded bg-white px-1.5 py-0.5 font-mono text-[10px] text-slate-600 ring-1 ring-slate-200">
                                {{ team.region }}
                            </span>
                        </Link>
                    </div>
                </div>
            </div>

            <div class="flex flex-wrap items-center gap-2 border-t border-slate-100 pt-3">
                <span class="text-xs font-medium text-slate-600">
                    Structured Search Examples:
                </span>
                <button
                    v-for="chip in STRUCTURED_SEARCH_CHIPS"
                    :key="chip.query"
                    type="button"
                    :data-structured-search-chip="chip.query"
                    :aria-pressed="activeStructuredChip === chip.query"
                    class="inline-flex min-h-7 items-center rounded-full border px-2.5 py-0.5 font-mono text-xs transition-colors"
                    :class="
                        activeStructuredChip === chip.query
                            ? 'border-indigo-500 bg-indigo-600 text-white'
                            : 'border-slate-300 bg-slate-50 text-slate-700 hover:border-indigo-300 hover:bg-indigo-50 hover:text-indigo-900'
                    "
                    @click="applyStructuredSearch(chip.query)"
                >
                    {{ chip.label }}
                </button>
                <button
                    v-if="activeStructuredChip !== ''"
                    type="button"
                    data-structured-search-clear
                    class="inline-flex min-h-7 items-center rounded-full border border-slate-200 bg-white px-2.5 py-0.5 text-xs font-medium text-slate-600 hover:bg-slate-100 hover:text-slate-900"
                    @click="applyStructuredSearch('')"
                >
                    Clear search
                </button>
            </div>
        </section>

        <DataTable
            :key="tableInstanceKey"
            :initial="props.detailsTable"
            :transport="props.transport"
        >
            <template #filter-min_line_items="{ filter, value, setValue }">
                <label
                    :for="`tabula-filter-${props.detailsTable.schema.name}-${filter.key}`"
                    class="text-xs font-medium text-tabula-muted"
                >
                    {{ filter.label }}
                </label>
                <input
                    :id="`tabula-filter-${props.detailsTable.schema.name}-${filter.key}`"
                    type="number"
                    min="0"
                    max="50"
                    step="1"
                    :value="formatNumericFilterValue(value)"
                    :placeholder="filter.placeholder ?? undefined"
                    class="min-h-9 w-28 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-sm text-tabula-text placeholder:text-tabula-muted"
                    @change="onMinLineItemsChange($event, setValue)"
                >
            </template>
        </DataTable>
    </section>
</template>

<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3'
import { VUE_QUERY_CLIENT, useQueryClient, type QueryClient } from '@tanstack/vue-query'
import {
    DataTable,
    type TableInitialPayload,
    type TableRow,
    type TableTransport,
} from '@tabula'
import { inject, shallowRef, useTemplateRef } from 'vue'
import DemoFeatureChecklist from '@/components/DemoFeatureChecklist.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import type { TabulaCellRecord } from '@/types/demo'
import type { QueryingShowcaseTableCells } from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type QueryingCells = TabulaCellRecord<QueryingShowcaseTableCells>

const STRUCTURED_SEARCH_CHIPS = [
    'status:completed',
    '-status:cancelled',
    'amount_cents:>=50000',
] as const

const props = defineProps<{
    queryingTable: TableInitialPayload<QueryingCells>
    groupedDefault: boolean
    transport?: TableTransport<TableRow<QueryingCells>> | undefined
}>()

const queryClient: QueryClient | null =
    inject<QueryClient | null>(VUE_QUERY_CLIENT, null) !== null ? useQueryClient() : null

const tableWrapperRef = useTemplateRef<HTMLElement>('tableWrapperEl')
const isSwitchingGrouped = shallowRef(false)
const activeSearchChip = shallowRef<string>('')

function minLineItemsInputId(): string {
    return `tabula-filter-${props.queryingTable.schema.name}-min_line_items`
}

function toggleGroupedDefault(nextGrouped: boolean): void {
    if (isSwitchingGrouped.value || props.groupedDefault === nextGrouped) {
        return
    }

    queryClient?.removeQueries({
        queryKey: [props.queryingTable.endpoints.get],
    })

    isSwitchingGrouped.value = true
    router.get(
        '/demo/querying',
        { grouped: nextGrouped ? '1' : '0' },
        {
            preserveScroll: true,
            onFinish: () => {
                isSwitchingGrouped.value = false
            },
        },
    )
}

function applyStructuredSearchChip(chip: string): void {
    activeSearchChip.value = chip
    const input = tableWrapperRef.value?.querySelector<HTMLInputElement>('input[type="search"]')
    if (!input) {
        return
    }
    input.value = chip
    input.dispatchEvent(new Event('input', { bubbles: true }))
}

function onMinLineItemsInput(
    event: Event,
    setValue: (value: number | null) => void,
): void {
    const target = event.target
    if (!(target instanceof HTMLInputElement)) {
        return
    }

    const raw = target.value.trim()
    if (raw === '') {
        setValue(null)
        return
    }

    const parsed = Number.parseInt(raw, 10)
    if (Number.isNaN(parsed)) {
        setValue(null)
        return
    }

    const clamped = Math.max(0, Math.min(50, parsed))
    if (clamped !== parsed) {
        target.value = String(clamped)
    }
    setValue(clamped)
}

function formatMinLineItemsValue(value: unknown): string {
    return typeof value === 'number' || typeof value === 'string' ? String(value) : ''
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
    <Head title="Querying, Aggregates &amp; Grouping — Tabula Showcase" />

    <section class="space-y-5">
        <header class="space-y-1">
            <h1 class="text-xl font-semibold tracking-tight text-slate-900">
                Querying, Aggregates &amp; Grouping
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                Explore <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">TableTab</code>s, 3-level <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">ColumnGroup</code>s, relational aggregates, dual-scope summaries, 11 filter types, <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">RowGroup</code>, and drag reordering.
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.querying" />

        <div
            aria-label="Grouping and structured search controls"
            class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-4 py-2.5 shadow-2xs"
        >
            <div class="flex flex-wrap items-center gap-2">
                <span class="text-xs font-medium text-slate-600">Grouped Default:</span>
                <div
                    role="group"
                    aria-label="Default row grouping"
                    class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-0.5"
                >
                    <button
                        type="button"
                        data-grouped-toggle="0"
                        :aria-pressed="!props.groupedDefault"
                        :disabled="isSwitchingGrouped"
                        :class="getSwitcherButtonClasses(!props.groupedDefault)"
                        @click="toggleGroupedDefault(false)"
                    >
                        Flat
                    </button>
                    <button
                        type="button"
                        data-grouped-toggle="1"
                        :aria-pressed="props.groupedDefault"
                        :disabled="isSwitchingGrouped"
                        :class="getSwitcherButtonClasses(props.groupedDefault)"
                        @click="toggleGroupedDefault(true)"
                    >
                        Grouped (Status)
                    </button>
                </div>
            </div>

            <div class="flex flex-wrap items-center gap-1.5">
                <span class="text-xs font-medium text-slate-600">Structured search:</span>
                <button
                    v-for="chip in STRUCTURED_SEARCH_CHIPS"
                    :key="chip"
                    type="button"
                    :data-structured-search-chip="chip"
                    class="inline-flex min-h-7 items-center rounded-md border px-2 py-0.5 font-mono text-[11px] transition-colors"
                    :class="
                        activeSearchChip === chip
                            ? 'border-indigo-300 bg-indigo-50 font-semibold text-indigo-900'
                            : 'border-slate-200 bg-slate-50 text-slate-700 hover:bg-slate-100'
                    "
                    @click="applyStructuredSearchChip(chip)"
                >
                    {{ chip }}
                </button>
                <button
                    type="button"
                    data-structured-search-clear
                    class="inline-flex min-h-7 items-center rounded-md border border-slate-200 bg-white px-2 py-0.5 text-[11px] font-medium text-slate-600 hover:bg-slate-50 hover:text-slate-900"
                    @click="applyStructuredSearchChip('')"
                >
                    Clear
                </button>
            </div>
        </div>

        <div ref="tableWrapperEl">
            <DataTable
                :key="props.groupedDefault ? 'grouped-1' : 'grouped-0'"
                :initial="props.queryingTable"
                :transport="props.transport"
            >
                <template #filter-min_line_items="{ filter, value, setValue }">
                    <div class="flex flex-col gap-1">
                        <label
                            :for="minLineItemsInputId()"
                            class="text-xs font-medium text-slate-700"
                        >
                            {{ filter.label }}
                        </label>
                        <input
                            :id="minLineItemsInputId()"
                            type="number"
                            min="0"
                            max="50"
                            step="1"
                            placeholder="e.g. 3"
                            :value="formatMinLineItemsValue(value)"
                            class="min-h-8 w-28 rounded-md border border-slate-300 bg-white px-2.5 py-1 text-xs text-slate-900 placeholder:text-slate-400 focus:border-indigo-500 focus:outline-none"
                            @input="onMinLineItemsInput($event, setValue)"
                        />
                    </div>
                </template>
            </DataTable>
        </div>
    </section>
</template>

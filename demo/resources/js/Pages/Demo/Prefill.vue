<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3'
import { VUE_QUERY_CLIENT, useQueryClient, type QueryClient } from '@tanstack/vue-query'
import { computed, inject, shallowRef } from 'vue'
import {
    DataTable,
    type SortClause,
    type TableInitialPayload,
    type TableRow,
    type TableTransport,
} from '@tabula'
import DemoFeatureChecklist from '@/components/DemoFeatureChecklist.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import type { DemoPrefillPreset, TabulaCellRecord } from '@/types/demo'
import type { PrefillShowcaseTableCells } from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type PrefillCells = TabulaCellRecord<PrefillShowcaseTableCells>

const props = defineProps<{
    prefillTable: TableInitialPayload<PrefillCells>
    preset: DemoPrefillPreset
    transport?: TableTransport<TableRow<PrefillCells>> | undefined
}>()

interface PrefillPresetOption {
    value: DemoPrefillPreset
    label: string
    summary: string
}

const PRESET_OPTIONS: readonly PrefillPresetOption[] = [
    {
        value: 'all',
        label: 'All Combined',
        summary: 'Query state, 2 selected USD rows, quick-create values, and 2 batch draft edits.',
    },
    {
        value: 'query',
        label: 'Query State Only',
        summary: 'Pre-filled tab, filters, search query, and multi-column sort (dynamic.prefill = null).',
    },
    {
        value: 'rows',
        label: 'Pre-Loaded Rows (0 SQL)',
        summary: '5 in-memory Order models passed via withRows() with zero initial SQL queries.',
    },
    {
        value: 'selection',
        label: 'Pre-Selected Cohort',
        summary: '2 Page-1 pending orders pre-selected via withSelectedRows() so TableBulkBar opens on mount.',
    },
    {
        value: 'drafts',
        label: 'Quick-Create + Draft Edits',
        summary: 'Pre-populated quick-create row and 2 guaranteed-dirty batch edits staged on mount.',
    },
]

const queryClient: QueryClient | null =
    inject<QueryClient | null>(VUE_QUERY_CLIENT, null) !== null ? useQueryClient() : null

const isSwitchingPreset = shallowRef(false)

const activePresetOption = computed(
    () => PRESET_OPTIONS.find((option) => option.value === props.preset) ?? PRESET_OPTIONS[0],
)

const prefill = computed(() => props.prefillTable.dynamic.prefill ?? null)

const rowsPrefilled = computed(() => prefill.value?.rows_prefilled === true)

const queryCount = computed<number | null>(() => {
    const count = props.prefillTable.debug?.query_count
    return typeof count === 'number' ? count : null
})

const preselectedCount = computed(() => prefill.value?.selected_keys?.length ?? 0)

const selectionCohortEntries = computed<Array<[string, string]>>(() => {
    const cohort = prefill.value?.selection_cohort
    if (!cohort) {
        return []
    }
    return Object.entries(cohort).map(([key, value]) => [key, value === null ? 'null' : String(value)])
})

const quickCreateKeys = computed<string[]>(() => {
    const quickCreate = prefill.value?.quick_create
    return quickCreate ? Object.keys(quickCreate) : []
})

const draftEditsCount = computed(() => prefill.value?.draft_edits?.length ?? 0)

const activeTab = computed(() => props.prefillTable.state.tab ?? 'none')

const activeSearch = computed(() => {
    const term = props.prefillTable.state.search
    return typeof term === 'string' && term.trim() !== '' ? term : null
})

const activeFilterEntries = computed<Array<[string, string]>>(() => {
    const filters = props.prefillTable.state.filters ?? {}
    const entries: Array<[string, string]> = []
    for (const [key, value] of Object.entries(filters)) {
        if (value === null || value === undefined || value === '') {
            continue
        }
        const formatted = typeof value === 'object' ? JSON.stringify(value) : String(value)
        entries.push([key, formatted])
    }
    return entries
})

const activeSortLabels = computed<string[]>(() =>
    (props.prefillTable.state.sort ?? []).map(
        (clause: SortClause) => `${clause.column}:${clause.direction}`,
    ),
)

function switchPreset(nextPreset: DemoPrefillPreset): void {
    if (isSwitchingPreset.value || nextPreset === props.preset) {
        return
    }

    queryClient?.removeQueries({
        queryKey: [props.prefillTable.endpoints.get],
    })

    router.get(
        '/demo/prefill',
        { preset: nextPreset },
        {
            preserveScroll: true,
            // Defer lock until onStart so cancelled router.on('before') guards never strand buttons.
            onStart: () => {
                isSwitchingPreset.value = true
            },
            onFinish: () => {
                isSwitchingPreset.value = false
            },
        },
    )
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
    <Head title="Pre-Filled Tables — Tabula Showcase" />

    <section class="space-y-6">
        <header class="space-y-1.5">
            <div class="flex flex-wrap items-center gap-2">
                <span
                    class="inline-flex items-center rounded-md bg-indigo-50 px-2 py-0.5 font-mono text-xs font-medium text-indigo-800 ring-1 ring-inset ring-indigo-200/80"
                >
                    M7 TablePrefill
                </span>
                <span class="text-xs font-medium text-slate-600">
                    Query State · Pre-Loaded Rows (0 SQL) · Selected Cohorts · Quick Create &amp; Batch Drafts
                </span>
            </div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">
                Pre-Filled Tables
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                Interactive showcase of <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">TablePrefill</code> and <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">Route::table()-&gt;prefill(...)</code> hydrating query state, in-memory Eloquent rows, cohort selection, quick-create defaults, and staged batch edits on initial mount.
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.prefill" />

        <section
            aria-label="Pre-fill preset switcher"
            class="space-y-3 rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:px-5"
        >
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="space-y-1.5">
                    <span class="block text-xs font-medium text-slate-600">
                        Pre-Fill Preset Mode
                    </span>
                    <div
                        role="group"
                        aria-label="Pre-fill preset modes"
                        class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-1"
                    >
                        <button
                            v-for="option in PRESET_OPTIONS"
                            :key="option.value"
                            type="button"
                            :data-preset="option.value"
                            :aria-pressed="props.preset === option.value"
                            :disabled="isSwitchingPreset"
                            :class="getSwitcherButtonClasses(props.preset === option.value)"
                            @click="switchPreset(option.value)"
                        >
                            {{ option.label }}
                        </button>
                    </div>
                </div>

                <span
                    v-if="isSwitchingPreset"
                    role="status"
                    aria-live="polite"
                    class="inline-flex items-center gap-2 rounded-full border border-indigo-200 bg-indigo-50 px-3 py-1 text-xs font-medium text-indigo-800"
                >
                    <span class="size-2 animate-pulse rounded-full bg-indigo-600" aria-hidden="true" />
                    Switching preset…
                </span>
            </div>

            <p class="text-xs text-slate-600">
                <span class="font-medium text-slate-800">{{ activePresetOption?.label }}:</span>
                {{ activePresetOption?.summary }}
            </p>
        </section>

        <DataTable
            :key="props.preset"
            :initial="props.prefillTable"
            :transport="props.transport"
        />

        <section
            data-testid="prefill-status-strip"
            aria-label="Initial pre-fill hydration status"
            class="space-y-3 rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:px-5"
        >
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-xs font-semibold uppercase tracking-wide text-slate-700">
                    Initial Hydration Snapshot (<code class="font-mono lowercase text-indigo-800">dynamic.prefill</code>)
                </h2>
                <span
                    v-if="prefill === null"
                    class="rounded-full bg-slate-100 px-2.5 py-0.5 font-mono text-[11px] font-medium text-slate-700 ring-1 ring-inset ring-slate-200"
                >
                    dynamic.prefill: null
                </span>
                <span
                    v-else
                    class="rounded-full bg-indigo-50 px-2.5 py-0.5 font-mono text-[11px] font-medium text-indigo-800 ring-1 ring-inset ring-indigo-200/80"
                >
                    preset={{ props.preset }}
                </span>
            </div>

            <dl class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
                <div class="rounded-lg border border-slate-200/80 bg-slate-50/70 px-3 py-2.5">
                    <dt class="text-xs font-medium text-slate-600">
                        rows_prefilled
                    </dt>
                    <dd class="mt-1 flex flex-wrap items-center gap-2">
                        <span
                            class="rounded px-1.5 py-0.5 font-mono text-xs font-semibold"
                            :class="
                                rowsPrefilled
                                    ? 'bg-emerald-100 text-emerald-900'
                                    : 'bg-slate-200/80 text-slate-800'
                            "
                        >
                            {{ rowsPrefilled ? 'true' : 'false' }}
                        </span>
                        <span
                            v-if="queryCount !== null"
                            class="font-mono text-xs text-slate-700"
                        >
                            query_count={{ queryCount }}
                        </span>
                    </dd>
                </div>

                <div class="rounded-lg border border-slate-200/80 bg-slate-50/70 px-3 py-2.5">
                    <dt class="text-xs font-medium text-slate-600">
                        Pre-selected rows
                    </dt>
                    <dd class="mt-1 flex flex-wrap items-center gap-1.5">
                        <span class="font-mono text-xs font-semibold text-slate-900">
                            {{ preselectedCount }} selected
                        </span>
                        <span
                            v-for="[key, value] in selectionCohortEntries"
                            :key="key"
                            class="rounded bg-indigo-50 px-1.5 py-0.5 font-mono text-[11px] text-indigo-900 ring-1 ring-inset ring-indigo-200/70"
                        >
                            cohort {{ key }}={{ value }}
                        </span>
                    </dd>
                </div>

                <div class="rounded-lg border border-slate-200/80 bg-slate-50/70 px-3 py-2.5">
                    <dt class="text-xs font-medium text-slate-600">
                        Quick-create keys ({{ quickCreateKeys.length }})
                    </dt>
                    <dd class="mt-1 flex flex-wrap items-center gap-1">
                        <span
                            v-if="quickCreateKeys.length === 0"
                            class="font-mono text-xs text-slate-600"
                        >
                            none
                        </span>
                        <code
                            v-for="fieldKey in quickCreateKeys"
                            :key="fieldKey"
                            class="rounded bg-white px-1.5 py-0.5 font-mono text-[11px] text-slate-800 ring-1 ring-slate-200"
                        >
                            {{ fieldKey }}
                        </code>
                    </dd>
                </div>

                <div class="rounded-lg border border-slate-200/80 bg-slate-50/70 px-3 py-2.5">
                    <dt class="text-xs font-medium text-slate-600">
                        Staged draft edits
                    </dt>
                    <dd class="mt-1 flex flex-wrap items-center gap-2">
                        <span
                            class="rounded px-1.5 py-0.5 font-mono text-xs font-semibold"
                            :class="
                                draftEditsCount > 0
                                    ? 'bg-amber-100 text-amber-900'
                                    : 'bg-slate-200/80 text-slate-800'
                            "
                        >
                            {{ draftEditsCount }} staged
                        </span>
                    </dd>
                </div>
            </dl>

            <div class="flex flex-wrap items-center gap-x-4 gap-y-2 border-t border-slate-100 pt-2.5 text-xs text-slate-700">
                <div class="flex items-center gap-1.5">
                    <span class="font-medium text-slate-600">Tab:</span>
                    <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-[11px] text-slate-900">
                        {{ activeTab }}
                    </code>
                </div>

                <div class="flex items-center gap-1.5">
                    <span class="font-medium text-slate-600">Search:</span>
                    <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-[11px] text-slate-900">
                        {{ activeSearch ?? 'none' }}
                    </code>
                </div>

                <div class="flex flex-wrap items-center gap-1.5">
                    <span class="font-medium text-slate-600">Filters:</span>
                    <span v-if="activeFilterEntries.length === 0" class="font-mono text-[11px] text-slate-600">
                        none
                    </span>
                    <code
                        v-for="[filterKey, filterVal] in activeFilterEntries"
                        :key="filterKey"
                        class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-[11px] text-slate-900"
                    >
                        {{ filterKey }}={{ filterVal }}
                    </code>
                </div>

                <div class="flex flex-wrap items-center gap-1.5">
                    <span class="font-medium text-slate-600">Sort:</span>
                    <span v-if="activeSortLabels.length === 0" class="font-mono text-[11px] text-slate-600">
                        none
                    </span>
                    <code
                        v-for="sortLabel in activeSortLabels"
                        :key="sortLabel"
                        class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-[11px] text-slate-900"
                    >
                        {{ sortLabel }}
                    </code>
                </div>
            </div>
        </section>
    </section>
</template>

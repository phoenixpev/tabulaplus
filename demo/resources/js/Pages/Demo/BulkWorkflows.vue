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
import type { BulkWorkflowsShowcaseTableCells } from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type BulkCells = TabulaCellRecord<BulkWorkflowsShowcaseTableCells>
type CohortMatchingMode = 'columns' | 'closure'

const props = defineProps<{
    bulkWorkflowsTable: TableInitialPayload<BulkCells>
    transport?: TableTransport<TableRow<BulkCells>> | undefined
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

const activeCohortMode = computed<CohortMatchingMode>(() => {
    const selection = props.bulkWorkflowsTable.schema.selection
    if (selection?.enabled) {
        return (selection.match_columns ?? []).length === 0 ? 'closure' : 'columns'
    }
    return readQueryParam('cohort') === 'closure' ? 'closure' : 'columns'
})

function switchCohortMode(cohort: CohortMatchingMode): void {
    if (isSwitchingControls.value || activeCohortMode.value === cohort) {
        return
    }

    queryClient?.removeQueries({
        queryKey: [props.bulkWorkflowsTable.endpoints.get],
    })

    isSwitchingControls.value = true
    router.get(
        '/demo/bulk-workflows',
        { cohort },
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
    <Head title="Bulk Cohorts &amp; Workflows — Tabula Showcase" />

    <section class="space-y-5">
        <header class="space-y-1">
            <h1 class="text-xl font-semibold tracking-tight text-slate-900">
                Bulk Cohorts &amp; Workflows
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                Cohort-locked selection (<code class="font-mono text-xs">selectableWhen</code> + <code class="font-mono text-xs">pinSelectedRows(true)</code>), cross-page revenue totals, <code class="font-mono text-xs">ExecutionMode::Queued</code> bulk sweeps, <code class="font-mono text-xs">BulkEditAction</code>, and workflow <code class="font-mono text-xs">ActionGroup</code>.
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.bulkWorkflows" />

        <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-4 py-2.5 shadow-2xs">
            <div class="flex items-center gap-2">
                <span class="text-xs font-medium text-slate-600">Cohort Strategy:</span>
                <div
                    role="group"
                    aria-label="Bulk selection cohort matching"
                    class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-0.5"
                >
                    <button
                        type="button"
                        data-action-control="cohort"
                        data-action-value="columns"
                        :aria-pressed="activeCohortMode === 'columns'"
                        :disabled="isSwitchingControls"
                        :class="getSwitcherButtonClasses(activeCohortMode === 'columns')"
                        @click="switchCohortMode('columns')"
                    >
                        Column Cohort (status + currency)
                    </button>
                    <button
                        type="button"
                        data-action-control="cohort"
                        data-action-value="closure"
                        :aria-pressed="activeCohortMode === 'closure'"
                        :disabled="isSwitchingControls"
                        :class="getSwitcherButtonClasses(activeCohortMode === 'closure')"
                        @click="switchCohortMode('closure')"
                    >
                        Closure Cohort (currency)
                    </button>
                </div>
            </div>

            <aside
                data-testid="actions-ux-callout"
                class="text-xs text-slate-600"
            >
                Selected rows automatically stay pinned to top via <code class="font-mono text-slate-800">pinSelectedRows(true)</code> across pages while tracking <code class="font-mono text-slate-800">selectionSummaries</code>.
            </aside>
        </div>

        <DataTable
            :key="activeCohortMode"
            :initial="props.bulkWorkflowsTable"
            :transport="props.transport"
        />
    </section>
</template>

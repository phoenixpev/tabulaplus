<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3'
import { VUE_QUERY_CLIENT, useQueryClient, type QueryClient } from '@tanstack/vue-query'
import { inject, shallowRef } from 'vue'
import {
    DataTable,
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

const queryClient: QueryClient | null =
    inject<QueryClient | null>(VUE_QUERY_CLIENT, null) !== null ? useQueryClient() : null

const isSwitchingPresentation = shallowRef(false)

function switchPresentation(nextPresentation: 'inline' | 'slide_over'): void {
    if (isSwitchingPresentation.value || nextPresentation === props.presentation) {
        return
    }

    queryClient?.removeQueries({
        queryKey: [props.detailsTable.endpoints.get],
    })

    isSwitchingPresentation.value = true
    router.get(
        '/demo/details-and-querying',
        { presentation: nextPresentation },
        {
            preserveScroll: true,
            onFinish: () => {
                isSwitchingPresentation.value = false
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
                    Nested Sub-Tables · Rule Builder · Cascading Filters · ColumnGroups · Row Grouping · Reorder
                </span>
            </div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">
                Details, Sub-Tables &amp; Advanced Querying
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                Explore nested <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">OrderLineItemsTable</code> via <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">tb_sc_...</code> scope chains, <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">TableModalAction</code> audit trails, cascading <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">dependsOn()</code> filters, <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">QueryBuilderFilter</code>, structured search, and drag-reorder.
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.detailsAndQuerying" />

        <section
            aria-label="Detail presentation and team portals"
            class="flex flex-wrap items-center justify-between gap-4 rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:px-5"
        >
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
                        @click="switchPresentation(option.value)"
                    >
                        {{ option.label }}
                    </button>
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
        </section>

        <DataTable
            :key="props.presentation"
            :initial="props.detailsTable"
            :transport="props.transport"
        />
    </section>
</template>

<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3'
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
import type { DemoTeamSummary, TabulaCellRecord } from '@/types/demo'
import type { DetailsAndQueryingTableCells } from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type DetailsCells = TabulaCellRecord<DetailsAndQueryingTableCells>

const props = defineProps<{
    detailsTable: TableInitialPayload<DetailsCells>
    presentation: 'inline' | 'slide_over'
    expandMode: 'lazy' | 'eager'
    teams: DemoTeamSummary[]
    transport?: TableTransport<TableRow<DetailsCells>> | undefined
}>()

const queryClient: QueryClient | null =
    inject<QueryClient | null>(VUE_QUERY_CLIENT, null) !== null ? useQueryClient() : null

const isSwitching = shallowRef(false)

const tableInstanceKey = computed(() => `${props.presentation}:${props.expandMode}`)

function updateDetailControls(next: {
    presentation?: 'inline' | 'slide_over'
    expandMode?: 'lazy' | 'eager'
}): void {
    if (isSwitching.value) {
        return
    }

    const presentation = next.presentation ?? props.presentation
    const expand_mode = next.expandMode ?? props.expandMode

    if (presentation === props.presentation && expand_mode === props.expandMode) {
        return
    }

    queryClient?.removeQueries({
        queryKey: [props.detailsTable.endpoints.get],
    })

    isSwitching.value = true
    router.get(
        '/demo/details',
        { presentation, expand_mode },
        {
            preserveScroll: true,
            onFinish: () => {
                isSwitching.value = false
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
    <Head title="Row Details &amp; Sub-Tables — Tabula Showcase" />

    <section class="space-y-5">
        <header class="space-y-1">
            <h1 class="text-xl font-semibold tracking-tight text-slate-900">
                Row Details &amp; Sub-Tables
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                Inspect nested order line items and fulfillment stats via <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">ExpandableRow</code> (inline or slide-over, lazy or eager), <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">TableModalAction</code>, and team drilldowns.
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.details" />

        <div
            aria-label="Detail presentation and expand mode controls"
            class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-4 py-2.5 shadow-2xs"
        >
            <div class="flex flex-wrap items-center gap-3">
                <div class="flex items-center gap-1.5">
                    <span class="text-xs font-medium text-slate-600">Presentation:</span>
                    <div
                        role="group"
                        aria-label="Detail presentation mode"
                        class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-0.5"
                    >
                        <button
                            type="button"
                            data-presentation="inline"
                            :aria-pressed="props.presentation === 'inline'"
                            :disabled="isSwitching"
                            :class="getSwitcherButtonClasses(props.presentation === 'inline')"
                            @click="updateDetailControls({ presentation: 'inline' })"
                        >
                            Inline Drawer
                        </button>
                        <button
                            type="button"
                            data-presentation="slide_over"
                            :aria-pressed="props.presentation === 'slide_over'"
                            :disabled="isSwitching"
                            :class="getSwitcherButtonClasses(props.presentation === 'slide_over')"
                            @click="updateDetailControls({ presentation: 'slide_over' })"
                        >
                            Slide-Over
                        </button>
                    </div>
                </div>

                <div class="flex items-center gap-1.5">
                    <span class="text-xs font-medium text-slate-600">Expand Mode:</span>
                    <div
                        role="group"
                        aria-label="Detail expand mode"
                        class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-0.5"
                    >
                        <button
                            type="button"
                            data-expand-mode="lazy"
                            :aria-pressed="props.expandMode === 'lazy'"
                            :disabled="isSwitching"
                            :class="getSwitcherButtonClasses(props.expandMode === 'lazy')"
                            @click="updateDetailControls({ expandMode: 'lazy' })"
                        >
                            Lazy
                        </button>
                        <button
                            type="button"
                            data-expand-mode="eager"
                            :aria-pressed="props.expandMode === 'eager'"
                            :disabled="isSwitching"
                            :class="getSwitcherButtonClasses(props.expandMode === 'eager')"
                            @click="updateDetailControls({ expandMode: 'eager' })"
                        >
                            Eager
                        </button>
                    </div>
                </div>
            </div>

            <nav aria-label="Team scoped portals" class="flex flex-wrap items-center gap-1.5">
                <span class="text-xs font-medium text-slate-600">Team portals:</span>
                <Link
                    v-for="team in props.teams"
                    :key="team.id"
                    :href="`/demo/teams/${team.slug}/orders`"
                    :data-team-portal="team.slug"
                    class="inline-flex min-h-7 items-center rounded-md border border-slate-200 bg-slate-50 px-2 py-0.5 text-xs font-medium text-slate-700 transition-colors hover:border-indigo-300 hover:bg-indigo-50 hover:text-indigo-800"
                >
                    {{ team.name }}
                </Link>
            </nav>
        </div>

        <DataTable
            :key="tableInstanceKey"
            :initial="props.detailsTable"
            :transport="props.transport"
        />
    </section>
</template>

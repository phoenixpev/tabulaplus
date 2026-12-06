<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3'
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
import type { TeamScopedOrdersTableCells } from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type TeamOrdersCells = TabulaCellRecord<TeamScopedOrdersTableCells>

const props = defineProps<{
    teamOrdersTable: TableInitialPayload<TeamOrdersCells>
    team: DemoTeamSummary
    allTeams: DemoTeamSummary[]
    transport?: TableTransport<TableRow<TeamOrdersCells>> | undefined
}>()
</script>

<template>
    <Head :title="`${props.team.name} Orders — Tabula Showcase`" />

    <section class="space-y-6">
        <header class="space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <Link
                    href="/demo/details-and-querying"
                    class="inline-flex min-h-8 items-center gap-1.5 rounded-md border border-slate-200 bg-white px-3 py-1 text-xs font-medium text-slate-700 shadow-2xs transition-colors hover:bg-slate-50 hover:text-slate-950"
                >
                    <span aria-hidden="true">←</span>
                    <span>Back to Details &amp; Sub-Tables</span>
                </Link>

                <span class="rounded bg-slate-100 px-2 py-0.5 font-mono text-xs text-slate-700">
                    slug: {{ props.team.slug }}
                </span>
            </div>

            <div class="space-y-1.5">
                <div class="flex flex-wrap items-center gap-2">
                    <span
                        class="inline-flex items-center rounded-md bg-indigo-50 px-2 py-0.5 font-mono text-xs font-medium text-indigo-800 ring-1 ring-inset ring-indigo-200/80"
                    >
                        M4 Route Scope
                    </span>
                    <span class="rounded-full bg-slate-100 px-2.5 py-0.5 text-xs font-medium text-slate-700">
                        Region: {{ props.team.region }}
                    </span>
                </div>
                <h1 class="text-2xl font-semibold tracking-tight text-slate-900">
                    {{ props.team.name }} — Scoped Orders
                </h1>
                <p class="max-w-3xl text-sm text-slate-600">
                    Route-scoped <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">TeamScopedOrdersTable</code> reading the bound <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">Team</code> model from immutable <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">TableContext::route('team')</code> across initial loads, refreshes, and exports.
                </p>
            </div>

            <nav
                aria-label="Switch team portal"
                class="flex flex-wrap items-center gap-2 rounded-xl border border-slate-200 bg-white p-3 shadow-xs"
            >
                <span class="px-1 text-xs font-medium text-slate-600">
                    Teams:
                </span>
                <Link
                    v-for="candidate in props.allTeams"
                    :key="candidate.id"
                    :href="`/demo/teams/${candidate.slug}/orders`"
                    :aria-current="candidate.slug === props.team.slug ? 'page' : undefined"
                    class="inline-flex min-h-8 items-center gap-1.5 rounded-lg border px-3 py-1 text-xs font-medium transition-colors"
                    :class="
                        candidate.slug === props.team.slug
                            ? 'border-indigo-600 bg-indigo-600 text-white shadow-2xs'
                            : 'border-slate-200 bg-slate-50 text-slate-700 hover:border-slate-300 hover:bg-slate-100 hover:text-slate-950'
                    "
                >
                    <span>{{ candidate.name }}</span>
                    <span
                        class="rounded px-1 py-0.5 font-mono text-[10px]"
                        :class="
                            candidate.slug === props.team.slug
                                ? 'bg-indigo-500 text-indigo-50'
                                : 'bg-white text-slate-600'
                        "
                    >
                        {{ candidate.region }}
                    </span>
                </Link>
            </nav>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.teamOrders" />

        <DataTable
            :key="props.team.slug"
            :initial="props.teamOrdersTable"
            :transport="props.transport"
        />
    </section>
</template>

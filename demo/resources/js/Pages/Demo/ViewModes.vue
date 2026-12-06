<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import {
    DataTable,
    TableSkeleton,
    type TableInitialPayload,
    type TableRow,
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

const props = defineProps<{
    viewModesTable: TableInitialPayload<ViewModesCells>
    collectionProductsTable: TableInitialPayload<ProductsCollectionCells>
    queryBuilderProductsTable?: TableInitialPayload<ProductsQueryBuilderCells> | undefined
    transport?: TableTransport<TableRow<ViewModesCells>> | undefined
}>()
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
                        9 View Modes · Charts · Batch Edit · Row Pinning · Context Menu · ⌘K Palette · Print
                    </span>
                </div>
                <h1 class="text-2xl font-semibold tracking-tight text-slate-900">
                    View Modes, Charts &amp; Operational UX
                </h1>
                <p class="max-w-3xl text-sm text-slate-600">
                    Switch between Table, List, SplitInbox, Grid, Kanban, Calendar, Timeline, Map, and custom <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">Invoice Strip</code> (<code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">demo:view-invoice-strip</code>). Toggle collapsible charts, batch cell editing, row pinning, right-click context menus, or press <kbd class="rounded border border-slate-300 bg-slate-50 px-1.5 py-0.5 font-mono text-[11px] text-slate-700">Cmd/Ctrl+K</kbd> for the command palette.
                </p>
            </header>

            <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.viewModes" />

            <DataTable :initial="props.viewModesTable" :transport="props.transport" />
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

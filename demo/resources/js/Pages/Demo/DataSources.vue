<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { computed, shallowRef, useTemplateRef } from 'vue'
import {
    DataTable,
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
} from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type CollectionCells = TabulaCellRecord<ProductsCollectionTableCells>
type QueryBuilderCells = TabulaCellRecord<ProductsQueryBuilderTableCells>
type DataSourceTabKey = 'collection' | 'query-builder'

const props = defineProps<{
    collectionProductsTable: TableInitialPayload<CollectionCells>
    queryBuilderProductsTable?: TableInitialPayload<QueryBuilderCells> | undefined
    transport?: TableTransport<TableRow<CollectionCells>> | undefined
    queryBuilderTransport?: TableTransport<TableRow<QueryBuilderCells>> | undefined
}>()

const tablistRef = useTemplateRef<HTMLElement>('tablistEl')
const activeTab = shallowRef<DataSourceTabKey>('collection')

const isQueryBuilderHydrated = computed(
    () => props.queryBuilderProductsTable !== undefined,
)

const dataSourceTabs = computed<ReadonlyArray<{ key: DataSourceTabKey; label: string }>>(() => [
    { key: 'collection', label: 'CollectionDataSource' },
    {
        key: 'query-builder',
        label: `QueryBuilderDataSource (${isQueryBuilderHydrated.value ? 'Hydrated' : 'Deferred'})`,
    },
])

function focusTabByIndex(index: number): void {
    const target = dataSourceTabs.value[index]
    if (!target) {
        return
    }
    activeTab.value = target.key
    const btn = tablistRef.value?.querySelector<HTMLButtonElement>(
        `button[data-datasource-tab="${target.key}"]`,
    )
    btn?.focus()
}

function onTabKeydown(event: KeyboardEvent, index: number): void {
    const count = dataSourceTabs.value.length
    if (event.key === 'ArrowRight' || event.key === 'ArrowDown') {
        event.preventDefault()
        focusTabByIndex((index + 1) % count)
        return
    }
    if (event.key === 'ArrowLeft' || event.key === 'ArrowUp') {
        event.preventDefault()
        focusTabByIndex((index - 1 + count) % count)
        return
    }
    if (event.key === 'Home') {
        event.preventDefault()
        focusTabByIndex(0)
        return
    }
    if (event.key === 'End') {
        event.preventDefault()
        focusTabByIndex(count - 1)
    }
}

function getTabButtonClasses(active: boolean): string {
    const base =
        'inline-flex min-h-8 items-center justify-center rounded-md px-3 py-1 text-xs font-medium transition-colors'

    return active
        ? `${base} bg-indigo-600 text-white shadow-2xs`
        : `${base} bg-transparent text-slate-700 hover:bg-white hover:text-slate-950`
}
</script>

<template>
    <Head title="Non-Eloquent DataSources — Tabula Showcase" />

    <section class="space-y-5">
        <header class="space-y-1">
            <h1 class="text-xl font-semibold tracking-tight text-slate-900">
                Non-Eloquent DataSources
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                Drive sorting, search, filtering, and pagination cleanly without an Eloquent Model via <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">CollectionDataSource</code> and deferred <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">QueryBuilderDataSource</code>.
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.dataSources" />

        <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-4 py-2.5 shadow-2xs">
            <div
                ref="tablistEl"
                role="tablist"
                aria-label="Non-Eloquent DataSource adapters"
                class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-0.5"
            >
                <button
                    v-for="(tab, index) in dataSourceTabs"
                    :id="`datasource-tab-${tab.key}`"
                    :key="tab.key"
                    type="button"
                    role="tab"
                    :data-datasource-tab="tab.key"
                    :aria-selected="activeTab === tab.key"
                    :aria-controls="`datasource-panel-${tab.key}`"
                    :tabindex="activeTab === tab.key ? 0 : -1"
                    :class="getTabButtonClasses(activeTab === tab.key)"
                    @click="activeTab = tab.key"
                    @keydown="onTabKeydown($event, index)"
                >
                    {{ tab.label }}
                </button>
            </div>

            <span class="font-mono text-xs text-slate-600">
                {{
                    activeTab === 'collection'
                        ? 'In-Memory PHP Collection · products_collection'
                        : 'Raw DB::table() Builder · products_query_builder'
                }}
            </span>
        </div>

        <div
            :id="`datasource-panel-${activeTab}`"
            role="tabpanel"
            :aria-labelledby="`datasource-tab-${activeTab}`"
        >
            <DataTable
                v-if="activeTab === 'collection'"
                data-testid="collection-datasource-table"
                :initial="props.collectionProductsTable"
                :transport="props.transport"
            />

            <DataTable
                v-else
                data-testid="query-builder-datasource-table"
                :initial="props.queryBuilderProductsTable"
                :transport="props.queryBuilderTransport"
                :skeleton-rows="6"
                :skeleton-columns="5"
            />
        </div>
    </section>
</template>

<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3'
import { VUE_QUERY_CLIENT, useQueryClient, type QueryClient } from '@tanstack/vue-query'
import { computed, inject, shallowRef } from 'vue'
import {
    DataTable,
    TableGlobalSearch,
    useTableLinkBus,
    type FilterLayout,
    type TableInitialPayload,
    type TableRow,
    type TableTransport,
} from '@tabula'
import DemoFeatureChecklist from '@/components/DemoFeatureChecklist.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import { DEMO_THEME_PRESETS, type DemoThemeKey, type TabulaCellRecord } from '@/types/demo'
import type {
    CustomersDashboardTableCells,
    InvoicesDashboardTableCells,
    ViewsAndIoOrdersTableCells,
} from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type ViewsOrdersCells = TabulaCellRecord<ViewsAndIoOrdersTableCells>
type CustomersCells = TabulaCellRecord<CustomersDashboardTableCells>
type InvoicesCells = TabulaCellRecord<InvoicesDashboardTableCells>

const props = defineProps<{
    viewsOrdersTable: TableInitialPayload<ViewsOrdersCells>
    customersTable: TableInitialPayload<CustomersCells>
    invoicesTable: TableInitialPayload<InvoicesCells>
    filterLayout: FilterLayout
    transport?: TableTransport<TableRow<ViewsOrdersCells>> | undefined
}>()

const FILTER_LAYOUT_OPTIONS: ReadonlyArray<{ value: FilterLayout; label: string }> = [
    { value: 'toolbar', label: 'Toolbar' },
    { value: 'popover', label: 'Popover' },
    { value: 'header_row', label: 'Header Row' },
    { value: 'sidebar', label: 'Sidebar' },
]

const THEME_OPTIONS: ReadonlyArray<{ value: DemoThemeKey; label: string }> = [
    { value: 'default', label: 'Default' },
    { value: 'minimal', label: 'Minimal' },
    { value: 'bordered', label: 'Bordered' },
    { value: 'striped', label: 'Striped' },
    { value: 'compact-ops', label: 'Compact Ops' },
]

const queryClient: QueryClient | null =
    inject<QueryClient | null>(VUE_QUERY_CLIENT, null) !== null ? useQueryClient() : null

const selectedTheme = shallowRef<DemoThemeKey>('default')
const isDarkMode = shallowRef(false)
const isRtl = shallowRef(false)
const isSwitchingLayout = shallowRef(false)

const linkBus = useTableLinkBus()
const linkedCustomerSelection = linkBus.getSelection(props.customersTable.schema.name)

const primaryInitial = computed<TableInitialPayload<ViewsOrdersCells>>(() => ({
    ...props.viewsOrdersTable,
    schema: {
        ...props.viewsOrdersTable.schema,
        dir: isRtl.value ? 'rtl' : 'ltr',
        theme: selectedTheme.value,
    },
}))

const linkedInvoicesInitial = computed<TableInitialPayload<InvoicesCells>>(() => ({
    ...props.invoicesTable,
    schema: {
        ...props.invoicesTable.schema,
        linked_from: {
            source_table: props.customersTable.schema.name,
            target_filter: 'customer_id',
            source_key: 'id',
            empty_behavior: 'show_empty',
        },
    },
}))

const selectedCustomerLabel = computed(() => {
    const selection = linkedCustomerSelection.value
    if (!selection) {
        return null
    }
    const name = selection.row.cells['name']
    return typeof name === 'string' && name.trim() !== '' ? name : selection.rowKey
})

function switchFilterLayout(nextLayout: FilterLayout): void {
    if (isSwitchingLayout.value || nextLayout === props.filterLayout) {
        return
    }

    queryClient?.removeQueries({
        queryKey: [props.viewsOrdersTable.endpoints.get],
    })

    isSwitchingLayout.value = true
    router.get(
        '/demo/views-and-io',
        { filter_layout: nextLayout },
        {
            preserveScroll: true,
            onFinish: () => {
                isSwitchingLayout.value = false
            },
        },
    )
}

function getButtonClasses(active: boolean): string {
    const base =
        'inline-flex min-h-8 items-center justify-center rounded-md px-2.5 py-1 text-xs font-medium transition-colors disabled:cursor-wait disabled:opacity-60'

    if (active) {
        return `${base} bg-indigo-600 text-white shadow-2xs`
    }

    return `${base} bg-transparent text-slate-700 hover:bg-white hover:text-slate-950 dark:text-slate-300 dark:hover:bg-slate-800 dark:hover:text-white`
}

function clearLinkedCustomer(): void {
    linkBus.clear(props.customersTable.schema.name)
}
</script>

<template>
    <Head title="Views & I/O — Tabula Showcase" />

    <div
        :class="[
            'space-y-8 transition-colors',
            isDarkMode ? 'dark rounded-2xl bg-slate-950 p-4 text-slate-100 sm:p-6' : '',
        ]"
        :dir="isRtl ? 'rtl' : 'ltr'"
    >
        <section class="space-y-6">
            <header class="space-y-1.5">
                <div class="flex flex-wrap items-center gap-2">
                    <span
                        class="inline-flex items-center rounded-md bg-indigo-50 px-2 py-0.5 font-mono text-xs font-medium text-indigo-800 ring-1 ring-inset ring-indigo-200/80 dark:bg-indigo-950/60 dark:text-indigo-200 dark:ring-indigo-700/60"
                    >
                        M3 Views &amp; I/O
                    </span>
                    <span class="text-xs font-medium text-slate-600 dark:text-slate-400">
                        ColumnSets · Saved Views · ShareableSnapshots · CSV Export &amp; Import · Multi-Table
                    </span>
                </div>
                <h1 class="text-2xl font-semibold tracking-tight text-slate-900 dark:text-slate-50">
                    Views, Layouts, I/O &amp; Multi-Table Dashboard
                </h1>
                <p class="max-w-3xl text-sm text-slate-600 dark:text-slate-300">
                    Switch filter layouts, UI themes, dark mode, and RTL direction live. Explore Preset, Personal, and Locked Team Views, Shareable Snapshots, CSV exports, and the tenant-scoped Import wizard.
                </p>
            </header>

            <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.viewsAndIo" />

            <section
                aria-label="Layout, theme, dark mode, and RTL controls"
                class="rounded-xl border border-slate-200 bg-white p-4 shadow-xs dark:border-slate-800 dark:bg-slate-900 sm:px-5"
            >
                <div class="flex flex-wrap items-start justify-between gap-4">
                    <div class="space-y-1.5">
                        <span class="block text-xs font-medium text-slate-600 dark:text-slate-400">
                            Filter Layout
                        </span>
                        <div
                            role="group"
                            aria-label="Filter layout"
                            class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-1 dark:border-slate-700 dark:bg-slate-800/70"
                        >
                            <button
                                v-for="option in FILTER_LAYOUT_OPTIONS"
                                :key="option.value"
                                type="button"
                                :data-filter-layout="option.value"
                                :aria-pressed="props.filterLayout === option.value"
                                :disabled="isSwitchingLayout"
                                :class="getButtonClasses(props.filterLayout === option.value)"
                                @click="switchFilterLayout(option.value)"
                            >
                                {{ option.label }}
                            </button>
                        </div>
                    </div>

                    <div class="space-y-1.5">
                        <span class="block text-xs font-medium text-slate-600 dark:text-slate-400">
                            Theme Preset
                        </span>
                        <div
                            role="group"
                            aria-label="Theme preset"
                            class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-1 dark:border-slate-700 dark:bg-slate-800/70"
                        >
                            <button
                                v-for="option in THEME_OPTIONS"
                                :key="option.value"
                                type="button"
                                :data-theme-preset="option.value"
                                :aria-pressed="selectedTheme === option.value"
                                :class="getButtonClasses(selectedTheme === option.value)"
                                @click="selectedTheme = option.value"
                            >
                                {{ option.label }}
                            </button>
                        </div>
                    </div>

                    <div class="space-y-1.5">
                        <span class="block text-xs font-medium text-slate-600 dark:text-slate-400">
                            Surface &amp; Direction
                        </span>
                        <div class="flex flex-wrap items-center gap-2">
                            <button
                                type="button"
                                data-testid="toggle-dark-mode"
                                :aria-pressed="isDarkMode"
                                class="inline-flex min-h-9 items-center gap-1.5 rounded-lg border px-3 py-1.5 text-xs font-medium transition-colors"
                                :class="
                                    isDarkMode
                                        ? 'border-indigo-500 bg-indigo-600 text-white'
                                        : 'border-slate-200 bg-white text-slate-700 hover:bg-slate-50 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-200'
                                "
                                @click="isDarkMode = !isDarkMode"
                            >
                                {{ isDarkMode ? 'Dark Mode: On' : 'Dark Mode: Off' }}
                            </button>

                            <button
                                type="button"
                                data-testid="toggle-rtl"
                                :aria-pressed="isRtl"
                                class="inline-flex min-h-9 items-center gap-1.5 rounded-lg border px-3 py-1.5 text-xs font-medium transition-colors"
                                :class="
                                    isRtl
                                        ? 'border-indigo-500 bg-indigo-600 text-white'
                                        : 'border-slate-200 bg-white text-slate-700 hover:bg-slate-50 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-200'
                                "
                                @click="isRtl = !isRtl"
                            >
                                {{ isRtl ? 'Direction: RTL' : 'Direction: LTR' }}
                            </button>
                        </div>
                    </div>
                </div>
            </section>

            <p
                data-testid="views-and-io-ux-banner"
                class="rounded-lg border border-slate-200/90 bg-slate-100/70 px-3.5 py-2 text-xs text-slate-700 dark:border-slate-700/80 dark:bg-slate-900/70 dark:text-slate-300"
            >
                Drag any column header to reorder, drag the column edge grip to resize (double-click to auto-fit), or switch to the Minimal theme for ultra-compact spacing.
            </p>

            <DataTable
                :key="props.filterLayout"
                :initial="primaryInitial"
                :ui="DEMO_THEME_PRESETS[selectedTheme]"
                :transport="props.transport"
            />
        </section>

        <section
            aria-label="Multi-table linked dashboard"
            class="space-y-4 border-t border-slate-200 pt-6 dark:border-slate-800"
        >
            <div class="flex flex-col gap-2 sm:flex-row sm:items-end sm:justify-between">
                <div class="space-y-1">
                    <h2 class="text-lg font-semibold text-slate-900 dark:text-slate-100">
                        Multi-Table Linked Dashboard
                    </h2>
                    <p class="text-xs text-slate-600 dark:text-slate-400">
                        Namespaced URL state (<code class="font-mono">customers_*</code> / <code class="font-mono">invoices_*</code>), federated <code class="font-mono">&lt;TableGlobalSearch&gt;</code>, and master–detail linking via <code class="font-mono">TableLinkBus</code>. Select or click a customer row to filter related invoices.
                    </p>
                </div>

                <div
                    v-if="selectedCustomerLabel !== null"
                    data-testid="linked-customer-status"
                    class="inline-flex items-center gap-2 rounded-full border border-indigo-200 bg-indigo-50 px-3 py-1 text-xs font-medium text-indigo-900 dark:border-indigo-700/60 dark:bg-indigo-950/60 dark:text-indigo-200"
                >
                    <span>Linked customer: <strong>{{ selectedCustomerLabel }}</strong></span>
                    <button
                        type="button"
                        class="rounded px-1.5 py-0.5 text-[11px] font-semibold text-indigo-700 hover:bg-indigo-100 dark:text-indigo-300 dark:hover:bg-indigo-900/60"
                        @click="clearLinkedCustomer"
                    >
                        Clear Selection
                    </button>
                </div>
            </div>

            <TableGlobalSearch
                :tables="[props.customersTable.schema.name, props.invoicesTable.schema.name]"
                placeholder="Search across customers & invoices..."
            />

            <div class="grid grid-cols-1 gap-6 xl:grid-cols-2">
                <div class="min-w-0 space-y-2">
                    <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-600 dark:text-slate-400">
                        Customers (Source)
                    </h3>
                    <DataTable :initial="props.customersTable" />
                </div>

                <div class="min-w-0 space-y-2">
                    <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-600 dark:text-slate-400">
                        Invoices (Linked Detail)
                    </h3>
                    <DataTable :initial="linkedInvoicesInitial" />
                </div>
            </div>
        </section>
    </div>
</template>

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

type PreferenceDriver = 'database' | 'session' | 'client'
type StateDriver = 'url' | 'session' | 'database'
type ExportExecutionMode = 'auto' | 'queued'
type DefaultViewOption = 'active_pipeline' | 'high_value_usd' | 'unshipped_backlog' | 'none'

const FILTER_LAYOUT_OPTIONS: ReadonlyArray<{ value: FilterLayout; label: string }> = [
    { value: 'toolbar', label: 'Toolbar' },
    { value: 'popover', label: 'Popover' },
    { value: 'header_row', label: 'Header Row' },
    { value: 'sidebar', label: 'Sidebar' },
]

const PREFERENCE_DRIVER_OPTIONS: ReadonlyArray<{ value: PreferenceDriver; label: string }> = [
    { value: 'database', label: 'Database' },
    { value: 'session', label: 'Session' },
    { value: 'client', label: 'Client (localStorage)' },
]

const STATE_DRIVER_OPTIONS: ReadonlyArray<{ value: StateDriver; label: string }> = [
    { value: 'url', label: 'URL Query' },
    { value: 'session', label: 'Session' },
    { value: 'database', label: 'Database' },
]

const EXPORT_MODE_OPTIONS: ReadonlyArray<{ value: ExportExecutionMode; label: string }> = [
    { value: 'auto', label: 'Auto (Threshold)' },
    { value: 'queued', label: 'Queued (Async Job)' },
]

const DEFAULT_VIEW_OPTIONS: ReadonlyArray<{ value: DefaultViewOption; label: string }> = [
    { value: 'active_pipeline', label: 'Active Pipeline' },
    { value: 'high_value_usd', label: 'High-Value USD' },
    { value: 'unshipped_backlog', label: 'Unshipped Backlog' },
    { value: 'none', label: 'None (All Rows)' },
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

function readQueryParam(name: string): string | null {
    if (typeof window === 'undefined') {
        return null
    }
    return new URLSearchParams(window.location.search).get(name)
}

const selectedTheme = shallowRef<DemoThemeKey>('default')
const isDarkMode = shallowRef(false)
const isRtl = shallowRef(false)
const isSwitchingLayout = shallowRef(false)
const localExportMode = shallowRef<ExportExecutionMode>(
    readQueryParam('export_mode') === 'queued' ? 'queued' : 'auto',
)

const activePreferenceDriver = computed<PreferenceDriver>(() => {
    const raw = props.viewsOrdersTable.schema.preference_driver
    if (raw === 'session' || raw === 'client' || raw === 'database') {
        return raw
    }
    return 'database'
})

const activeStateDriver = computed<StateDriver>(() => {
    const raw = props.viewsOrdersTable.schema.state_driver
    if (raw === 'session' || raw === 'database' || raw === 'url') {
        return raw
    }
    return 'url'
})

const activeExportMode = computed<ExportExecutionMode>(() => {
    const fromQuery = readQueryParam('export_mode')
    if (fromQuery === 'queued' || fromQuery === 'auto') {
        return fromQuery
    }
    return localExportMode.value
})

const activeDefaultView = computed<DefaultViewOption>(() => {
    const fromQuery = readQueryParam('default_view')
    if (
        fromQuery === 'active_pipeline' ||
        fromQuery === 'high_value_usd' ||
        fromQuery === 'unshipped_backlog' ||
        fromQuery === 'none'
    ) {
        return fromQuery
    }

    const view = props.viewsOrdersTable.state.view
    if (typeof view === 'string' && view.startsWith('preset:')) {
        const stripped = view.slice('preset:'.length)
        if (
            stripped === 'active_pipeline' ||
            stripped === 'high_value_usd' ||
            stripped === 'unshipped_backlog'
        ) {
            return stripped
        }
    }

    if (view === null && props.viewsOrdersTable.dynamic.views.length > 0) {
        return 'none'
    }

    return 'active_pipeline'
})

const primaryTableKey = computed(
    () =>
        `${props.filterLayout}:${activePreferenceDriver.value}:${activeStateDriver.value}:${activeExportMode.value}:${activeDefaultView.value}`,
)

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

function switchViewsConfig(next: {
    filterLayout?: FilterLayout
    preferenceDriver?: PreferenceDriver
    stateDriver?: StateDriver
    exportMode?: ExportExecutionMode
    defaultView?: DefaultViewOption
}): void {
    if (isSwitchingLayout.value) {
        return
    }

    const nextLayout = next.filterLayout ?? props.filterLayout
    const nextPrefDriver = next.preferenceDriver ?? activePreferenceDriver.value
    const nextStateDriver = next.stateDriver ?? activeStateDriver.value
    const nextExportMode = next.exportMode ?? activeExportMode.value
    const nextDefaultView = next.defaultView ?? activeDefaultView.value

    if (
        nextLayout === props.filterLayout &&
        nextPrefDriver === activePreferenceDriver.value &&
        nextStateDriver === activeStateDriver.value &&
        nextExportMode === activeExportMode.value &&
        nextDefaultView === activeDefaultView.value
    ) {
        return
    }

    localExportMode.value = nextExportMode

    queryClient?.removeQueries({
        queryKey: [props.viewsOrdersTable.endpoints.get],
    })

    isSwitchingLayout.value = true
    router.get(
        '/demo/views-and-io',
        {
            filter_layout: nextLayout,
            preference_driver: nextPrefDriver,
            state_driver: nextStateDriver,
            export_mode: nextExportMode,
            default_view: nextDefaultView,
        },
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
                        ColumnSets · Preset/v2 Migrated Views · Driver Switchers · CSV &amp; XLSX Lookups · Multi-Table
                    </span>
                </div>
                <h1 class="text-2xl font-semibold tracking-tight text-slate-900 dark:text-slate-50">
                    Views, Layouts, I/O &amp; Multi-Table Dashboard
                </h1>
                <p class="max-w-3xl text-sm text-slate-600 dark:text-slate-300">
                    Switch filter layouts, preference/state drivers, default views, export execution mode, themes, dark mode, and RTL direction live. Features v2 state migration (<code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800 dark:bg-slate-800 dark:text-slate-200">schemaVersion()</code> / <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800 dark:bg-slate-800 dark:text-slate-200">migrateSavedState()</code>), <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800 dark:bg-slate-800 dark:text-slate-200">PresetView</code> column order &amp; widths, Shareable Snapshots, live CSV &amp; XLSX export with <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800 dark:bg-slate-800 dark:text-slate-200">Ref_Customers</code>/<code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800 dark:bg-slate-800 dark:text-slate-200">Ref_Currencies</code> lookups, and CSV/XLSX import with <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800 dark:bg-slate-800 dark:text-slate-200">Ref_Teams</code> lookups and unique order validation.
                </p>
            </header>

            <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.viewsAndIo" />

            <section
                aria-label="Layout, driver, export mode, default view, theme, dark mode, and RTL controls"
                class="space-y-3 rounded-xl border border-slate-200 bg-white p-4 shadow-xs dark:border-slate-800 dark:bg-slate-900 sm:px-5"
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
                                @click="switchViewsConfig({ filterLayout: option.value })"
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

                <div class="flex flex-wrap items-start gap-x-6 gap-y-3 border-t border-slate-100 pt-3 dark:border-slate-800">
                    <div class="space-y-1.5">
                        <span class="block text-xs font-medium text-slate-600 dark:text-slate-400">
                            Preference Driver
                        </span>
                        <div
                            role="group"
                            aria-label="Preference driver"
                            class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-1 dark:border-slate-700 dark:bg-slate-800/70"
                        >
                            <button
                                v-for="option in PREFERENCE_DRIVER_OPTIONS"
                                :key="option.value"
                                type="button"
                                :data-preference-driver="option.value"
                                :aria-pressed="activePreferenceDriver === option.value"
                                :disabled="isSwitchingLayout"
                                :class="getButtonClasses(activePreferenceDriver === option.value)"
                                @click="switchViewsConfig({ preferenceDriver: option.value })"
                            >
                                {{ option.label }}
                            </button>
                        </div>
                    </div>

                    <div class="space-y-1.5">
                        <span class="block text-xs font-medium text-slate-600 dark:text-slate-400">
                            State Driver
                        </span>
                        <div
                            role="group"
                            aria-label="State driver"
                            class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-1 dark:border-slate-700 dark:bg-slate-800/70"
                        >
                            <button
                                v-for="option in STATE_DRIVER_OPTIONS"
                                :key="option.value"
                                type="button"
                                :data-state-driver="option.value"
                                :aria-pressed="activeStateDriver === option.value"
                                :disabled="isSwitchingLayout"
                                :class="getButtonClasses(activeStateDriver === option.value)"
                                @click="switchViewsConfig({ stateDriver: option.value })"
                            >
                                {{ option.label }}
                            </button>
                        </div>
                    </div>

                    <div class="space-y-1.5">
                        <span class="block text-xs font-medium text-slate-600 dark:text-slate-400">
                            Export Mode
                        </span>
                        <div
                            role="group"
                            aria-label="Export execution mode"
                            class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-1 dark:border-slate-700 dark:bg-slate-800/70"
                        >
                            <button
                                v-for="option in EXPORT_MODE_OPTIONS"
                                :key="option.value"
                                type="button"
                                :data-export-mode="option.value"
                                :aria-pressed="activeExportMode === option.value"
                                :disabled="isSwitchingLayout"
                                :class="getButtonClasses(activeExportMode === option.value)"
                                @click="switchViewsConfig({ exportMode: option.value })"
                            >
                                {{ option.label }}
                            </button>
                        </div>
                    </div>

                    <div class="space-y-1.5">
                        <span class="block text-xs font-medium text-slate-600 dark:text-slate-400">
                            Default View
                        </span>
                        <div
                            role="group"
                            aria-label="Default view"
                            class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-1 dark:border-slate-700 dark:bg-slate-800/70"
                        >
                            <button
                                v-for="option in DEFAULT_VIEW_OPTIONS"
                                :key="option.value"
                                type="button"
                                :data-default-view="option.value"
                                :aria-pressed="activeDefaultView === option.value"
                                :disabled="isSwitchingLayout"
                                :class="getButtonClasses(activeDefaultView === option.value)"
                                @click="switchViewsConfig({ defaultView: option.value })"
                            >
                                {{ option.label }}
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
                :key="primaryTableKey"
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

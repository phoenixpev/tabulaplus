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
import type { ViewsAndIoOrdersTableCells } from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type ViewsOrdersCells = TabulaCellRecord<ViewsAndIoOrdersTableCells>
type PreferenceDriverOption = 'database' | 'session' | 'client'
type StateDriverOption = 'url' | 'session' | 'database'
type DefaultViewOption = 'active_pipeline' | 'high_value_usd' | 'unshipped_backlog' | 'none'

const PREFERENCE_DRIVER_OPTIONS: ReadonlyArray<{ value: PreferenceDriverOption; label: string }> = [
    { value: 'database', label: 'Database' },
    { value: 'session', label: 'Session' },
    { value: 'client', label: 'Client' },
]

const STATE_DRIVER_OPTIONS: ReadonlyArray<{ value: StateDriverOption; label: string }> = [
    { value: 'url', label: 'URL' },
    { value: 'session', label: 'Session' },
    { value: 'database', label: 'Database' },
]

const DEFAULT_VIEW_OPTIONS: ReadonlyArray<{ value: DefaultViewOption; label: string }> = [
    { value: 'active_pipeline', label: 'Active Pipeline' },
    { value: 'high_value_usd', label: 'High Value USD' },
    { value: 'unshipped_backlog', label: 'Unshipped' },
    { value: 'none', label: 'None' },
]

const props = defineProps<{
    viewsOrdersTable: TableInitialPayload<ViewsOrdersCells>
    transport?: TableTransport<TableRow<ViewsOrdersCells>> | undefined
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

const activePreferenceDriver = computed<PreferenceDriverOption>(() => {
    const driver = props.viewsOrdersTable.schema.preference_driver
    if (driver === 'database' || driver === 'session' || driver === 'client') {
        return driver
    }
    return 'database'
})

const activeStateDriver = computed<StateDriverOption>(() => {
    const driver = props.viewsOrdersTable.schema.state_driver
    if (driver === 'url' || driver === 'session' || driver === 'database') {
        return driver
    }
    return 'url'
})

const activeDefaultView = computed<DefaultViewOption>(() => {
    const fromState = props.viewsOrdersTable.state.view
    if (typeof fromState === 'string') {
        const stripped = fromState.replace(/^preset:/, '')
        if (
            stripped === 'active_pipeline' ||
            stripped === 'high_value_usd' ||
            stripped === 'unshipped_backlog'
        ) {
            return stripped
        }
        return 'none'
    }
    if (fromState === null) {
        return 'none'
    }

    const fromQuery = readQueryParam('default_view')
    if (
        fromQuery === 'active_pipeline' ||
        fromQuery === 'high_value_usd' ||
        fromQuery === 'unshipped_backlog' ||
        fromQuery === 'none'
    ) {
        return fromQuery
    }

    return 'active_pipeline'
})

const tableInstanceKey = computed(
    () => `${activePreferenceDriver.value}:${activeStateDriver.value}:${activeDefaultView.value}`,
)

function updateSavedViewControls(next: {
    preferenceDriver?: PreferenceDriverOption
    stateDriver?: StateDriverOption
    defaultView?: DefaultViewOption
}): void {
    if (isSwitchingControls.value) {
        return
    }

    const preference_driver = next.preferenceDriver ?? activePreferenceDriver.value
    const state_driver = next.stateDriver ?? activeStateDriver.value
    const default_view = next.defaultView ?? activeDefaultView.value

    if (
        preference_driver === activePreferenceDriver.value &&
        state_driver === activeStateDriver.value &&
        default_view === activeDefaultView.value
    ) {
        return
    }

    queryClient?.removeQueries({
        queryKey: [props.viewsOrdersTable.endpoints.get],
    })

    isSwitchingControls.value = true
    router.get(
        '/demo/saved-views',
        { preference_driver, state_driver, default_view },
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
    <Head title="Saved Views &amp; Snapshots — Tabula Showcase" />

    <section class="space-y-5">
        <header class="space-y-1">
            <h1 class="text-xl font-semibold tracking-tight text-slate-900">
                Saved Views, ColumnSets &amp; Snapshots
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                Persist personal/shared views, admin-locked presets, <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">ColumnSet</code>s, versioned <code class="font-mono text-xs">schemaVersion() = 2</code> state migrations, and shareable snapshot URLs.
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.savedViews" />

        <div class="flex flex-wrap items-center gap-4 rounded-xl border border-slate-200 bg-white px-4 py-2.5 shadow-2xs">
            <div class="flex items-center gap-1.5">
                <span class="text-xs font-medium text-slate-600">Preference Driver:</span>
                <div
                    role="group"
                    aria-label="Preference storage driver"
                    class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-0.5"
                >
                    <button
                        v-for="option in PREFERENCE_DRIVER_OPTIONS"
                        :key="option.value"
                        type="button"
                        :data-preference-driver="option.value"
                        :aria-pressed="activePreferenceDriver === option.value"
                        :disabled="isSwitchingControls"
                        :class="getSwitcherButtonClasses(activePreferenceDriver === option.value)"
                        @click="updateSavedViewControls({ preferenceDriver: option.value })"
                    >
                        {{ option.label }}
                    </button>
                </div>
            </div>

            <div class="flex items-center gap-1.5">
                <span class="text-xs font-medium text-slate-600">State Driver:</span>
                <div
                    role="group"
                    aria-label="Query state storage driver"
                    class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-0.5"
                >
                    <button
                        v-for="option in STATE_DRIVER_OPTIONS"
                        :key="option.value"
                        type="button"
                        :data-state-driver="option.value"
                        :aria-pressed="activeStateDriver === option.value"
                        :disabled="isSwitchingControls"
                        :class="getSwitcherButtonClasses(activeStateDriver === option.value)"
                        @click="updateSavedViewControls({ stateDriver: option.value })"
                    >
                        {{ option.label }}
                    </button>
                </div>
            </div>

            <div class="flex items-center gap-1.5">
                <span class="text-xs font-medium text-slate-600">Default View:</span>
                <div
                    role="group"
                    aria-label="Default preset view"
                    class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-0.5"
                >
                    <button
                        v-for="option in DEFAULT_VIEW_OPTIONS"
                        :key="option.value"
                        type="button"
                        :data-default-view="option.value"
                        :aria-pressed="activeDefaultView === option.value"
                        :disabled="isSwitchingControls"
                        :class="getSwitcherButtonClasses(activeDefaultView === option.value)"
                        @click="updateSavedViewControls({ defaultView: option.value })"
                    >
                        {{ option.label }}
                    </button>
                </div>
            </div>
        </div>

        <DataTable
            :key="tableInstanceKey"
            :initial="props.viewsOrdersTable"
            :transport="props.transport"
        />

        <details class="rounded-xl border border-slate-200 bg-white shadow-2xs">
            <summary class="cursor-pointer select-none px-4 py-3 text-xs font-semibold text-slate-800 hover:bg-slate-50/80 sm:px-5">
                Column Ordering, Saved Views &amp; v1&rarr;v2 Schema Migration Notes
            </summary>
            <div class="border-t border-slate-200 px-4 py-3 text-xs leading-relaxed text-slate-600 sm:px-5">
                Drag any column header to reorder, drag column edge grips to resize, switch PresetViews or ColumnSets directly inside the table toolbar, and note legacy v1 keys (<code class="font-mono text-slate-800">order_no</code>, <code class="font-mono text-slate-800">customer</code>, <code class="font-mono text-slate-800">total_cents</code>) remap automatically via <code class="font-mono text-slate-800">migrateSavedState()</code>.
            </div>
        </details>
    </section>
</template>

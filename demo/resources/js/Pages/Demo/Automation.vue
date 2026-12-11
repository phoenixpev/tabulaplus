<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3'
import { computed, shallowRef } from 'vue'
import {
    DataTable,
    type TableInitialPayload,
    type TableRow,
    type TableTransport,
} from '@tabula'
import DemoFeatureChecklist from '@/components/DemoFeatureChecklist.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import type {
    DemoAutomationSummary,
    DemoPersonaRole,
    DemoSharedPageProps,
    TabulaCellRecord,
} from '@/types/demo'
import type { AutomationOrdersTableCells } from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type AutomationCells = TabulaCellRecord<AutomationOrdersTableCells>

const props = defineProps<{
    automationTable: TableInitialPayload<AutomationCells>
    automationSummary: DemoAutomationSummary
    transport?: TableTransport<TableRow<AutomationCells>> | undefined
}>()

const page = usePage<DemoSharedPageProps>()
const isRefreshing = shallowRef(false)

const personaRole = computed<DemoPersonaRole>(() => {
    const role = page.props?.demoPersona?.role
    if (role === 'admin' || role === 'manager' || role === 'viewer' || role === 'guest') {
        return role
    }
    return 'guest'
})

function refreshAutomationSummary(): void {
    if (isRefreshing.value) {
        return
    }
    isRefreshing.value = true
    router.reload({
        only: ['automationSummary'],
        onFinish: () => {
            isRefreshing.value = false
        },
    })
}
</script>

<template>
    <Head title="Schedules &amp; Threshold Alerts — Tabula Showcase" />

    <section class="space-y-5">
        <header class="space-y-1">
            <h1 class="text-xl font-semibold tracking-tight text-slate-900">
                Schedules &amp; Threshold Alerts (FEAT-04)
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                Self-service recurring <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">ScheduledReportConfig</code> deliveries and metric threshold/delta <code class="font-mono text-xs">AlertConfig</code> evaluation.
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.automation" />

        <aside
            data-testid="automation-persona-banner"
            class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-indigo-200/80 bg-indigo-50/60 px-4 py-2.5 text-xs text-slate-700"
        >
            <div>
                <span class="mr-1.5 rounded-full bg-white px-2 py-0.5 font-mono text-[11px] font-semibold text-indigo-800 ring-1 ring-inset ring-indigo-200">
                    {{ personaRole }}
                </span>
                <span>{{
                    personaRole === 'admin' || personaRole === 'manager'
                        ? 'Schedule & Alert Creation Enabled'
                        : 'Read-Only Preview'
                }}</span>
            </div>
            <div class="flex items-center gap-4 font-mono">
                <span>
                    Schedules: <strong data-testid="scheduled-exports-count" class="text-slate-900">{{ props.automationSummary.scheduled_exports_count }}</strong>
                </span>
                <span>
                    Alerts: <strong data-testid="alerts-count" class="text-slate-900">{{ props.automationSummary.alerts_count }}</strong>
                </span>
            </div>
        </aside>

        <DataTable :initial="props.automationTable" :transport="props.transport" />

        <details class="rounded-xl border border-slate-200 bg-white shadow-2xs">
            <summary class="cursor-pointer select-none px-4 py-3 text-sm font-semibold text-slate-900 hover:bg-slate-50/80 sm:px-5">
                Recent Alert Evaluation Runs ({{ props.automationSummary.recent_alert_runs.length }})
            </summary>

            <section data-testid="alert-runs-panel" class="space-y-3 border-t border-slate-200 p-4 text-xs sm:p-5">
                <div class="flex items-center justify-between">
                    <span class="text-slate-600">Evaluated by <code class="font-mono">php artisan tabula:evaluate-alerts</code></span>
                    <button
                        type="button"
                        data-testid="refresh-automation-summary-btn"
                        :disabled="isRefreshing"
                        class="rounded border border-slate-300 bg-white px-2.5 py-1 font-medium text-slate-700 hover:bg-slate-50"
                        @click="refreshAutomationSummary"
                    >
                        {{ isRefreshing ? 'Refreshing…' : 'Refresh Runs' }}
                    </button>
                </div>

                <p v-if="props.automationSummary.recent_alert_runs.length === 0" class="text-slate-500">
                    No alert runs recorded yet.
                </p>
                <ul v-else class="divide-y divide-slate-100 rounded-lg border border-slate-200">
                    <li
                        v-for="run in props.automationSummary.recent_alert_runs"
                        :key="run.id"
                        class="flex flex-wrap items-center justify-between gap-2 px-3 py-2"
                    >
                        <span>
                            <strong class="text-slate-900">{{ run.alert_name }}</strong>
                            <span class="ml-2 font-mono text-slate-600">{{ run.metric_key }} = {{ run.value ?? '—' }}</span>
                        </span>
                        <span class="font-mono text-[11px] text-slate-700">{{ run.outcome }} · {{ run.evaluated_at }}</span>
                    </li>
                </ul>
            </section>
        </details>
    </section>
</template>

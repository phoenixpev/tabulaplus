<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3'
import { computed, shallowRef } from 'vue'
import {
    DataTable,
    formatDate,
    type TableInitialPayload,
    type TableRow,
    type TableTransport,
} from '@tabula'
import DemoFeatureChecklist from '@/components/DemoFeatureChecklist.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import type {
    DemoAutomationAndSchemaSummary,
    DemoPersonaRole,
    DemoSharedPageProps,
    TabulaCellRecord,
} from '@/types/demo'
import type { AutomationAndSchemaOrdersTableCells } from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type AutomationSchemaCells = TabulaCellRecord<AutomationAndSchemaOrdersTableCells>

const EMPTY_SUMMARY: DemoAutomationAndSchemaSummary = {
    custom_fields: [],
    formula_columns: [],
    scheduled_exports_count: 0,
    alerts_count: 0,
    recent_alert_runs: [],
}

const props = withDefaults(
    defineProps<{
        automationAndSchemaTable: TableInitialPayload<AutomationSchemaCells>
        schemaSummary?: DemoAutomationAndSchemaSummary | undefined
        transport?: TableTransport<TableRow<AutomationSchemaCells>> | undefined
    }>(),
    {
        schemaSummary: () => ({
            custom_fields: [],
            formula_columns: [],
            scheduled_exports_count: 0,
            alerts_count: 0,
            recent_alert_runs: [],
        }),
    },
)

const page = typeof usePage === 'function' ? usePage<DemoSharedPageProps>() : undefined
const isRefreshingSummary = shallowRef(false)

const activePersonaRole = computed<DemoPersonaRole>(() => {
    const role = page?.props?.demoPersona?.role
    if (role === 'admin' || role === 'manager' || role === 'viewer' || role === 'guest') {
        return role
    }
    return 'guest'
})

const canManageSchedulesAndAlerts = computed<boolean>(() => activePersonaRole.value !== 'guest')
const canEditSchemaAndFields = computed<boolean>(
    () => activePersonaRole.value === 'admin' || activePersonaRole.value === 'manager',
)

const summary = computed<DemoAutomationAndSchemaSummary>(
    () => props.schemaSummary ?? EMPTY_SUMMARY,
)

function refreshSchemaSummary(): void {
    if (isRefreshingSummary.value) {
        return
    }
    isRefreshingSummary.value = true
    router.reload({
        only: ['schemaSummary'],
        onFinish: () => {
            isRefreshingSummary.value = false
        },
    })
}

function getAlertOutcomeClass(outcome: string): string {
    switch (outcome) {
        case 'triggered':
            return 'bg-amber-50 text-amber-900 ring-amber-200/80'
        case 'resolved':
        case 'ok':
            return 'bg-emerald-50 text-emerald-800 ring-emerald-200/80'
        case 'failed':
        case 'paused_unauthorized':
            return 'bg-rose-50 text-rose-800 ring-rose-200/80'
        default:
            return 'bg-slate-100 text-slate-700 ring-slate-200'
    }
}
</script>

<template>
    <Head title="Automation & Schema — Tabula Showcase" />

    <section class="space-y-6">
        <header class="space-y-1.5">
            <div class="flex flex-wrap items-center gap-2">
                <span
                    class="inline-flex items-center rounded-md bg-indigo-50 px-2 py-0.5 font-mono text-xs font-medium text-indigo-800 ring-1 ring-inset ring-indigo-200/80"
                >
                    AUTO · FEAT-04 · FEAT-06 · FEAT-08
                </span>
                <span class="text-xs font-medium text-slate-600">
                    Self-Service Schedules · Threshold Alerts · Conditional Formatting · Custom Fields &amp; Formula Columns
                </span>
            </div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">
                Self-Service Automation, Formatting &amp; Custom Schema
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                Use the table toolbar below to open <strong>Schedule</strong> (self-service recurring exports with Run Now), <strong>Alerts</strong> (threshold &amp; delta metric monitors with dry-run test), <strong>Formatting</strong> (user-configurable row &amp; cell rules), and <strong>Formulas</strong> (AST-validated SQL formula columns) alongside inline-editable JSON custom fields (<code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">po_reference</code>, <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">risk_tier</code>, <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">vip_priority</code>).
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.automationAndSchema" />

        <aside
            data-testid="automation-persona-banner"
            aria-label="Persona automation and schema capabilities"
            class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-indigo-200/80 bg-indigo-50/70 px-4 py-3 text-xs text-slate-800 sm:px-5"
        >
            <div class="space-y-0.5">
                <p class="font-semibold text-indigo-950">
                    Active Persona: <span class="font-mono uppercase">{{ activePersonaRole }}</span>
                </p>
                <p class="text-slate-700">
                    <span v-if="canEditSchemaAndFields">
                        Admin/Manager: create schedules &amp; alerts, author conditional formatting rules, inline-edit custom fields, and create/update/delete formula columns.
                    </span>
                    <span v-else-if="canManageSchedulesAndAlerts">
                        Viewer: create self-service schedules &amp; alerts and inspect starter formatting/formula columns (switch to Manager or Admin to edit custom fields or manage formulas).
                    </span>
                    <span v-else>
                        Guest: read-only view. Switch to Viewer, Manager, or Admin in the top bar to configure schedules, alerts, custom fields, and formulas.
                    </span>
                </p>
            </div>

            <button
                type="button"
                data-testid="refresh-schema-summary-btn"
                :disabled="isRefreshingSummary"
                class="inline-flex min-h-8 shrink-0 items-center rounded-md border border-indigo-200 bg-white px-3 py-1 text-xs font-medium text-indigo-800 shadow-2xs transition-colors hover:bg-indigo-50 disabled:opacity-60"
                @click="refreshSchemaSummary"
            >
                {{ isRefreshingSummary ? 'Refreshing…' : 'Refresh Summary' }}
            </button>
        </aside>

        <!-- Schema & Automation Summary -->
        <section
            data-testid="automation-schema-summary"
            aria-label="Custom fields, formulas, schedules, and alert runs summary"
            class="space-y-4"
        >
            <dl class="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                    <dt class="text-xs font-medium text-slate-600">Custom Fields</dt>
                    <dd class="mt-1 font-mono text-xl font-semibold text-slate-900">
                        {{ summary.custom_fields.length }}
                    </dd>
                    <dd class="mt-0.5 text-[11px] text-slate-500">tabula_custom_fields</dd>
                </div>
                <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                    <dt class="text-xs font-medium text-slate-600">Formula Columns</dt>
                    <dd class="mt-1 font-mono text-xl font-semibold text-slate-900">
                        {{ summary.formula_columns.length }}
                    </dd>
                    <dd class="mt-0.5 text-[11px] text-slate-500">tabula_formula_columns</dd>
                </div>
                <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                    <dt class="text-xs font-medium text-slate-600">Scheduled Exports</dt>
                    <dd
                        data-testid="scheduled-exports-count"
                        class="mt-1 font-mono text-xl font-semibold text-slate-900"
                    >
                        {{ summary.scheduled_exports_count }}
                    </dd>
                    <dd class="mt-0.5 text-[11px] text-slate-500">tabula_scheduled_exports</dd>
                </div>
                <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                    <dt class="text-xs font-medium text-slate-600">Threshold Alerts</dt>
                    <dd
                        data-testid="alerts-count"
                        class="mt-1 font-mono text-xl font-semibold text-slate-900"
                    >
                        {{ summary.alerts_count }}
                    </dd>
                    <dd class="mt-0.5 text-[11px] text-slate-500">tabula_table_alerts</dd>
                </div>
            </dl>

            <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
                <article
                    data-testid="custom-fields-panel"
                    class="rounded-xl border border-slate-200 bg-white p-4 shadow-xs"
                >
                    <h2 class="text-sm font-semibold text-slate-900">
                        Tenant Custom Fields
                    </h2>
                    <p class="mt-0.5 text-xs text-slate-600">
                        Stored in JSON <code class="font-mono text-slate-800">metadata</code> with filtering &amp; export support.
                    </p>
                    <ul v-if="summary.custom_fields.length > 0" class="mt-3 space-y-2 text-xs">
                        <li
                            v-for="field in summary.custom_fields"
                            :key="field.id"
                            class="rounded-lg border border-slate-200 bg-slate-50/70 p-2.5"
                        >
                            <div class="flex flex-wrap items-center justify-between gap-1.5">
                                <span class="font-semibold text-slate-900">{{ field.label }}</span>
                                <code class="rounded bg-white px-1.5 py-0.5 font-mono text-[11px] text-indigo-800 ring-1 ring-inset ring-slate-200">
                                    {{ field.key }} ({{ field.type }})
                                </code>
                            </div>
                            <div class="mt-1 flex flex-wrap gap-1.5 text-[11px] text-slate-600">
                                <span>{{ field.storage_mode }} &rarr; {{ field.storage_target }}</span>
                                <span v-if="field.filterable" class="rounded bg-emerald-50 px-1.5 py-0.5 text-emerald-800">
                                    Filterable
                                </span>
                                <span v-if="field.editable" class="rounded bg-sky-50 px-1.5 py-0.5 text-sky-800">
                                    Editable
                                </span>
                            </div>
                        </li>
                    </ul>
                    <p v-else class="mt-3 text-xs text-slate-500">No custom fields configured.</p>
                </article>

                <article
                    data-testid="formula-columns-panel"
                    class="rounded-xl border border-slate-200 bg-white p-4 shadow-xs"
                >
                    <h2 class="text-sm font-semibold text-slate-900">
                        Dynamic Formula Columns
                    </h2>
                    <p class="mt-0.5 text-xs text-slate-600">
                        Safe AST expressions compiled into SQL projections &amp; sorts.
                    </p>
                    <ul v-if="summary.formula_columns.length > 0" class="mt-3 space-y-2 text-xs">
                        <li
                            v-for="formula in summary.formula_columns"
                            :key="formula.id"
                            class="space-y-1 rounded-lg border border-slate-200 bg-slate-50/70 p-2.5"
                        >
                            <div class="flex flex-wrap items-center justify-between gap-1.5">
                                <span class="font-semibold text-slate-900">{{ formula.label }}</span>
                                <span class="rounded bg-indigo-50 px-1.5 py-0.5 font-mono text-[10px] font-semibold text-indigo-800">
                                    {{ formula.format }}
                                </span>
                            </div>
                            <code class="block overflow-x-auto rounded bg-slate-900 px-2 py-1 font-mono text-[11px] text-slate-100">
                                {{ formula.expression }}
                            </code>
                            <p class="text-[11px] text-slate-600">
                                Key: <code class="font-mono text-slate-800">{{ formula.key }}</code>
                                · SQL Sortable: <strong>{{ formula.sql_sortable ? 'Yes' : 'No' }}</strong>
                            </p>
                        </li>
                    </ul>
                    <p v-else class="mt-3 text-xs text-slate-500">No formula columns configured.</p>
                </article>

                <article
                    data-testid="alert-runs-panel"
                    class="rounded-xl border border-slate-200 bg-white p-4 shadow-xs"
                >
                    <h2 class="text-sm font-semibold text-slate-900">
                        Recent Alert Evaluations
                    </h2>
                    <p class="mt-0.5 text-xs text-slate-600">
                        Latest checks from <code class="font-mono text-slate-800">tabula_alert_runs</code>.
                    </p>
                    <ul v-if="summary.recent_alert_runs.length > 0" class="mt-3 space-y-2 text-xs">
                        <li
                            v-for="run in summary.recent_alert_runs"
                            :key="run.id"
                            class="space-y-1 rounded-lg border border-slate-200 bg-slate-50/70 p-2.5"
                        >
                            <div class="flex flex-wrap items-center justify-between gap-1.5">
                                <span class="font-semibold text-slate-900">{{ run.alert_name }}</span>
                                <span
                                    class="rounded-full px-2 py-0.5 font-mono text-[10px] font-semibold ring-1 ring-inset"
                                    :class="getAlertOutcomeClass(run.outcome)"
                                >
                                    {{ run.outcome }}
                                </span>
                            </div>
                            <p class="text-[11px] text-slate-600">
                                Metric: <code class="font-mono text-slate-800">{{ run.metric_key }}</code>
                                <span v-if="run.value !== null">
                                    · Value: <strong class="font-mono text-slate-900">{{ run.value }}</strong>
                                </span>
                            </p>
                            <p class="font-mono text-[10px] text-slate-500">
                                {{ formatDate(run.evaluated_at, { format: 'datetime' }) }}
                            </p>
                        </li>
                    </ul>
                    <p v-else class="mt-3 text-xs text-slate-500">No alert evaluations recorded yet.</p>
                </article>
            </div>
        </section>

        <DataTable
            :initial="props.automationAndSchemaTable"
            :transport="props.transport"
            @action="refreshSchemaSummary"
        />
    </section>
</template>

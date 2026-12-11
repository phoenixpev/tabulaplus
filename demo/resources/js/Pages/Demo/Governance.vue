<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3'
import { computed, nextTick, shallowRef } from 'vue'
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
    DemoExportApprovalItem,
    DemoExportGovernanceTelemetry,
    DemoPersonaRole,
    DemoSharedPageProps,
    TabulaCellRecord,
} from '@/types/demo'
import type { GovernanceOrdersTableCells } from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type OrdersCells = TabulaCellRecord<GovernanceOrdersTableCells>

const props = defineProps<{
    governanceOrdersTable: TableInitialPayload<OrdersCells>
    exportTelemetry: DemoExportGovernanceTelemetry
    transport?: TableTransport<TableRow<OrdersCells>> | undefined
}>()

const page = usePage<DemoSharedPageProps>()
const decidingExportId = shallowRef<string | null>(null)
const rejectOpenForId = shallowRef<string | null>(null)
const rejectReason = shallowRef('')
const decisionNotice = shallowRef<string | null>(null)
const decisionError = shallowRef<string | null>(null)

const personaRole = computed<DemoPersonaRole>(() => {
    const role = page.props?.demoPersona?.role
    if (role === 'admin' || role === 'manager' || role === 'viewer' || role === 'guest') {
        return role
    }
    return 'guest'
})

const canDecideExports = computed(
    () => personaRole.value === 'admin' || personaRole.value === 'manager',
)

function extractXsrfToken(): string | null {
    if (typeof document === 'undefined') {
        return null
    }
    const rawCookie = document.cookie
        .split('; ')
        .find((entry) => entry.startsWith('XSRF-TOKEN='))
    if (!rawCookie) {
        return null
    }
    try {
        return decodeURIComponent(rawCookie.slice('XSRF-TOKEN='.length))
    } catch {
        return null
    }
}

function resolveExportDecisionUrl(exportId: string, decision: 'approve' | 'reject'): string {
    const endpoints = props.governanceOrdersTable.endpoints as unknown as Record<
        string,
        string | null | undefined
    >
    const directKey = decision === 'approve' ? 'export_approve' : 'export_reject'
    const base = endpoints[directKey]
    if (typeof base === 'string' && base.includes('{id}')) {
        return base.replace('{id}', exportId)
    }
    return `/demo/governance/export/${exportId}/${decision}`
}

async function openRejectForm(exportId: string): Promise<void> {
    rejectOpenForId.value = exportId
    rejectReason.value = ''
    decisionError.value = null
    await nextTick()
    if (typeof document !== 'undefined') {
        const input = document.querySelector<HTMLInputElement>(
            `[data-export-reject-reason="${exportId}"]`,
        )
        input?.focus()
    }
}

async function cancelRejectForm(exportId: string): Promise<void> {
    rejectOpenForId.value = null
    rejectReason.value = ''
    decisionError.value = null
    await nextTick()
    if (typeof document !== 'undefined') {
        const btn = document.querySelector<HTMLButtonElement>(
            `[data-export-reject-open="${exportId}"]`,
        )
        btn?.focus()
    }
}

async function submitExportDecision(
    item: DemoExportApprovalItem,
    decision: 'approve' | 'reject',
): Promise<void> {
    if (decidingExportId.value !== null) {
        return
    }

    const trimmedReason = rejectReason.value.trim()
    if (decision === 'reject' && trimmedReason === '') {
        decisionError.value = 'Please enter a rejection reason before submitting.'
        if (typeof document !== 'undefined') {
            document
                .querySelector<HTMLInputElement>(`[data-export-reject-reason="${item.id}"]`)
                ?.focus()
        }
        return
    }

    decisionNotice.value = null
    decisionError.value = null

    const headers: Record<string, string> = {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
    }
    const xsrf = extractXsrfToken()
    if (xsrf !== null) {
        headers['X-XSRF-TOKEN'] = xsrf
    }

    decidingExportId.value = item.id
    try {
        const response = await fetch(resolveExportDecisionUrl(item.id, decision), {
            method: 'POST',
            credentials: 'same-origin',
            headers,
            body: JSON.stringify(
                decision === 'approve'
                    ? { note: 'Approved via Governance showcase UI' }
                    : { reason: trimmedReason },
            ),
        })

        const payload = (await response.json().catch(() => ({}))) as Record<string, unknown>
        if (!response.ok) {
            decisionError.value =
                typeof payload.message === 'string' && payload.message.trim() !== ''
                    ? payload.message
                    : `Unable to ${decision} export (${response.status}).`
            return
        }

        decisionNotice.value = `${item.id} ${decision === 'approve' ? 'approved' : 'rejected'}`
        rejectOpenForId.value = null
        rejectReason.value = ''
        router.reload({ only: ['exportTelemetry'] })
    } catch {
        decisionError.value = `Network failure while submitting ${decision} decision.`
    } finally {
        decidingExportId.value = null
    }
}
</script>

<template>
    <Head title="Export Governance &amp; Dry-Run — Tabula Showcase" />

    <section class="space-y-5">
        <header class="space-y-1">
            <h1 class="text-xl font-semibold tracking-tight text-slate-900">
                Export Governance, DLP &amp; Bulk Dry-Run
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                Threshold export justifications, watermarked CSV/XLSX downloads, daily quota metering (FEAT-01), and bulk action dry-run impact simulation (FEAT-02). See <strong>Multi-Stage Approvals</strong> for FEAT-03 chains.
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.governance" />

        <aside
            data-testid="governance-persona-banner"
            class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-indigo-200/80 bg-indigo-50/60 px-4 py-2.5 text-xs text-slate-700"
        >
            <div>
                <span class="mr-1.5 rounded-full bg-white px-2 py-0.5 font-mono text-[11px] font-semibold text-indigo-800 ring-1 ring-inset ring-indigo-200">
                    {{ personaRole }}
                </span>
                <span>{{ canDecideExports ? 'Export Approvals & DLP Decisions Enabled' : 'Read / Submit Only' }}</span>
            </div>
            <span class="font-mono text-xs text-slate-600">
                Quota Events:
                <strong data-testid="governance-quota-events-count" class="text-slate-900">
                    {{ props.exportTelemetry.quota_events_count }}
                </strong>
            </span>
        </aside>

        <DataTable :initial="props.governanceOrdersTable" :transport="props.transport" />

        <details class="rounded-xl border border-slate-200 bg-white shadow-2xs">
            <summary class="cursor-pointer select-none px-4 py-3 text-sm font-semibold text-slate-900 hover:bg-slate-50/80 sm:px-5">
                Export Approval Queue &amp; DLP Audit Trail
            </summary>

            <div
                data-testid="governance-telemetry"
                class="space-y-4 border-t border-slate-200 p-4 sm:p-5"
            >
                <p
                    v-if="decisionNotice"
                    data-testid="export-decision-notice"
                    role="status"
                    aria-live="polite"
                    class="rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2 text-xs font-medium text-emerald-900"
                >
                    {{ decisionNotice }}
                </p>

                <p
                    v-if="decisionError"
                    id="governance-decision-error"
                    data-testid="export-decision-error"
                    role="alert"
                    class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs font-medium text-rose-900"
                >
                    {{ decisionError }}
                </p>

                <section data-testid="export-approvals-panel" class="space-y-2 text-xs">
                    <h2 class="font-semibold text-slate-900">Export Approval Queue</h2>
                    <p v-if="!canDecideExports" class="text-slate-500">
                        Switch to Manager or Admin to approve or reject escalated export requests.
                    </p>
                    <p v-if="props.exportTelemetry.export_approvals.length === 0" class="text-slate-500">
                        No export approval records found.
                    </p>
                    <ul v-else class="divide-y divide-slate-200 rounded-lg border border-slate-200">
                        <li
                            v-for="item in props.exportTelemetry.export_approvals"
                            :key="item.id"
                            :data-export-approval-id="item.id"
                            class="space-y-2 p-3"
                        >
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <div>
                                    <span class="font-mono font-semibold text-slate-900">{{ item.id }}</span>
                                    <span class="ml-2 text-slate-600">{{ item.row_count }} rows · {{ item.format }} · {{ item.status }}</span>
                                </div>
                                <div
                                    v-if="
                                        canDecideExports &&
                                        (item.status === 'pending' || item.status === 'pending_approval')
                                    "
                                    class="flex items-center gap-2"
                                >
                                    <button
                                        type="button"
                                        :data-export-approve-btn="item.id"
                                        :disabled="decidingExportId !== null"
                                        class="inline-flex min-h-8 items-center rounded bg-emerald-700 px-2.5 py-1 text-xs font-medium text-white hover:bg-emerald-800 disabled:opacity-60"
                                        @click="submitExportDecision(item, 'approve')"
                                    >
                                        Approve
                                    </button>
                                    <button
                                        type="button"
                                        :data-export-reject-open="item.id"
                                        :disabled="decidingExportId !== null"
                                        class="inline-flex min-h-8 items-center rounded border border-rose-300 bg-rose-50 px-2.5 py-1 text-xs font-medium text-rose-800 hover:bg-rose-100 disabled:opacity-60"
                                        @click="openRejectForm(item.id)"
                                    >
                                        Reject
                                    </button>
                                </div>
                            </div>

                            <div v-if="rejectOpenForId === item.id" class="flex flex-wrap items-center gap-2 pt-1">
                                <label :for="`reject-reason-${item.id}`" class="sr-only">
                                    Rejection reason
                                </label>
                                <input
                                    :id="`reject-reason-${item.id}`"
                                    v-model="rejectReason"
                                    type="text"
                                    :data-export-reject-reason="item.id"
                                    :aria-invalid="decisionError ? 'true' : undefined"
                                    :aria-describedby="decisionError ? 'governance-decision-error' : undefined"
                                    placeholder="Rejection reason..."
                                    class="min-h-8 flex-1 rounded border border-slate-300 px-2.5 py-1 text-xs"
                                />
                                <button
                                    type="button"
                                    :data-export-reject-confirm="item.id"
                                    :disabled="decidingExportId !== null"
                                    class="inline-flex min-h-8 items-center rounded bg-rose-700 px-2.5 py-1 text-xs font-medium text-white hover:bg-rose-800 disabled:opacity-60"
                                    @click="submitExportDecision(item, 'reject')"
                                >
                                    Confirm Reject
                                </button>
                                <button
                                    type="button"
                                    :disabled="decidingExportId !== null"
                                    class="inline-flex min-h-8 items-center rounded border border-slate-300 bg-white px-2.5 py-1 text-xs text-slate-700 hover:bg-slate-50 disabled:opacity-60"
                                    @click="cancelRejectForm(item.id)"
                                >
                                    Cancel
                                </button>
                            </div>
                        </li>
                    </ul>
                </section>

                <section data-testid="export-audits-panel" class="space-y-2 border-t border-slate-200 pt-3 text-xs">
                    <h2 class="font-semibold text-slate-900">DLP Export Audit History</h2>
                    <p v-if="props.exportTelemetry.export_audits.length === 0" class="text-slate-500">
                        No export audit entries recorded yet.
                    </p>
                    <ul v-else class="divide-y divide-slate-100 rounded-lg border border-slate-200">
                        <li
                            v-for="audit in props.exportTelemetry.export_audits"
                            :key="audit.id"
                            class="flex flex-wrap items-center justify-between gap-2 px-3 py-2"
                        >
                            <span>
                                <strong class="font-mono text-slate-900">{{ audit.table_name }}</strong>
                                · {{ audit.format }} · {{ audit.row_count }} rows
                                <span v-if="audit.redacted_columns.length > 0" class="ml-1 font-mono text-slate-600">
                                    (masked: {{ audit.redacted_columns.join(', ') }})
                                </span>
                            </span>
                            <span class="font-mono text-[11px] text-slate-500">{{ audit.status }}</span>
                        </li>
                    </ul>
                </section>
            </div>
        </details>
    </section>
</template>

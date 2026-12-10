<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3'
import { computed, nextTick, shallowRef, useTemplateRef } from 'vue'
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
    DemoExportApprovalItem,
    DemoGovernanceTelemetry,
    DemoPersonaRole,
    DemoSharedPageProps,
    TabulaCellRecord,
} from '@/types/demo'
import type {
    GovernanceApprovalsTableCells,
    GovernanceOrdersTableCells,
} from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type GovernanceOrdersCells = TabulaCellRecord<GovernanceOrdersTableCells>
type GovernanceApprovalsCells = TabulaCellRecord<GovernanceApprovalsTableCells>
type GovernanceTabKey = 'orders' | 'approvals'

interface GovernanceTabMeta {
    key: GovernanceTabKey
    label: string
    badge: string
    summary: string
}

const GOVERNANCE_TABS: readonly GovernanceTabMeta[] = [
    {
        key: 'orders',
        label: 'Export Governance & Bulk Dry-Run',
        badge: 'FEAT-01 · FEAT-02',
        summary:
            'Inspect DLP redaction profiles (Standard Masked omits customer.tax_id & masks email; Privileged Admin allows unmasked export), required reason presets, actor/tenant quotas, 25-row approval thresholds, and BulkAction::dryRun() live impact previews.',
    },
    {
        key: 'approvals',
        label: 'Multi-Stage Approval Queue',
        badge: 'FEAT-03',
        summary:
            'Submit Processing or Cancelled orders into the 2-stage order_discount_approval chain (Stage 1: Manager Review → Stage 2: Finance Director Admin), enforce maker-checker preventSelfApproval(), and withdraw pending requests back to Processing.',
    },
]

const EMPTY_TELEMETRY: DemoGovernanceTelemetry = {
    export_audits: [],
    export_approvals: [],
    approval_requests: [],
    quota_events_count: 0,
}

const props = withDefaults(
    defineProps<{
        governanceOrdersTable: TableInitialPayload<GovernanceOrdersCells>
        governanceApprovalsTable: TableInitialPayload<GovernanceApprovalsCells>
        governanceTelemetry?: DemoGovernanceTelemetry | undefined
        transport?: TableTransport<TableRow<GovernanceOrdersCells>> | undefined
        approvalsTransport?: TableTransport<TableRow<GovernanceApprovalsCells>> | undefined
    }>(),
    {
        governanceTelemetry: () => ({
            export_audits: [],
            export_approvals: [],
            approval_requests: [],
            quota_events_count: 0,
        }),
    },
)

const page = typeof usePage === 'function' ? usePage<DemoSharedPageProps>() : undefined

const tablistRef = useTemplateRef<HTMLElement>('tablistEl')
const exportApprovalsPanelRef = useTemplateRef<HTMLElement>('exportApprovalsPanelEl')
const activeTab = shallowRef<GovernanceTabKey>('orders')
const decidingExportId = shallowRef<string | null>(null)
const rejectingExportId = shallowRef<string | null>(null)
const rejectionReason = shallowRef('')
const decisionNotice = shallowRef<string | null>(null)
const decisionError = shallowRef<string | null>(null)

const activePersonaRole = computed<DemoPersonaRole>(() => {
    const role = page?.props?.demoPersona?.role
    if (role === 'admin' || role === 'manager' || role === 'viewer' || role === 'guest') {
        return role
    }
    return 'guest'
})

const canApproveExports = computed<boolean>(
    () => activePersonaRole.value === 'admin' || activePersonaRole.value === 'manager',
)

const telemetry = computed<DemoGovernanceTelemetry>(
    () => props.governanceTelemetry ?? EMPTY_TELEMETRY,
)

const pendingExportApprovalsCount = computed<number>(
    () =>
        telemetry.value.export_approvals.filter(
            (item) => item.status === 'pending_approval' || item.status === 'pending',
        ).length,
)

const pendingApprovalRequestsCount = computed<number>(
    () =>
        telemetry.value.approval_requests.filter(
            (item) => item.status === 'pending' || item.status === 'in_review',
        ).length,
)

const activeTabMeta = computed<GovernanceTabMeta>(
    () => GOVERNANCE_TABS.find((tab) => tab.key === activeTab.value) ?? GOVERNANCE_TABS[0]!,
)

const personaGuidance = computed<string>(() => {
    switch (activePersonaRole.value) {
        case 'admin':
            return 'Admin: full access — exports unmasked Privileged profile, commits Bulk Dry-Run actions, approves Stage 1 & Stage 2 (Finance Director), and approves/rejects pending export requests.'
        case 'manager':
            return 'Manager: commits Bulk Dry-Run actions, approves Stage 1 (Manager Review) & pending export requests (cannot self-approve own requests or Stage 2 Finance Director).'
        case 'viewer':
            return 'Viewer: exports with Standard DLP masking (triggers approval at >=25 rows) and submits/withdraws orders for multi-stage approval; cannot approve or run mutating bulk actions.'
        case 'guest':
        default:
            return 'Guest: read-only table browsing. Switch to Viewer, Manager, or Admin in the top bar to test Export Governance, Dry-Run Impact Previews, and Multi-Stage Approvals.'
    }
})

function selectTab(key: GovernanceTabKey): void {
    activeTab.value = key
}

function focusTabByIndex(index: number): void {
    const target = GOVERNANCE_TABS[index]
    if (!target) {
        return
    }
    activeTab.value = target.key
    const button = tablistRef.value?.querySelector<HTMLButtonElement>(
        `button[data-governance-tab="${target.key}"]`,
    )
    button?.focus()
}

function onTabKeydown(event: KeyboardEvent, index: number): void {
    if (event.key === 'ArrowRight' || event.key === 'ArrowDown') {
        event.preventDefault()
        focusTabByIndex((index + 1) % GOVERNANCE_TABS.length)
        return
    }
    if (event.key === 'ArrowLeft' || event.key === 'ArrowUp') {
        event.preventDefault()
        focusTabByIndex((index - 1 + GOVERNANCE_TABS.length) % GOVERNANCE_TABS.length)
        return
    }
    if (event.key === 'Home') {
        event.preventDefault()
        focusTabByIndex(0)
        return
    }
    if (event.key === 'End') {
        event.preventDefault()
        focusTabByIndex(GOVERNANCE_TABS.length - 1)
    }
}

function extractXsrfToken(): string | null {
    if (typeof document === 'undefined' || typeof document.cookie !== 'string') {
        return null
    }
    for (const cookie of document.cookie.split(';')) {
        const idx = cookie.indexOf('=')
        if (idx === -1) {
            continue
        }
        if (cookie.slice(0, idx).trim() !== 'XSRF-TOKEN') {
            continue
        }
        const value = cookie.slice(idx + 1).trim()
        if (!value) {
            return null
        }
        try {
            return decodeURIComponent(value)
        } catch {
            return value
        }
    }
    return null
}

function resolveExportDecisionUrl(exportId: string, decision: 'approve' | 'reject'): string {
    const endpoints = props.governanceOrdersTable.endpoints as unknown as Record<
        string,
        string | null | undefined
    >
    const directKey = decision === 'approve' ? 'export_approve' : 'export_reject'
    const direct = endpoints[directKey]
    if (typeof direct === 'string' && direct.trim() !== '') {
        if (direct.includes('{exportId}')) {
            return direct.replace('{exportId}', encodeURIComponent(exportId))
        }
        if (direct.endsWith(`/${decision}`)) {
            return direct
        }
        return `${direct.replace(/\/+$/, '')}/${encodeURIComponent(exportId)}/${decision}`
    }

    const baseExport = endpoints['export']
    if (typeof baseExport === 'string' && baseExport.trim() !== '') {
        return `${baseExport.replace(/\/+$/, '')}/${encodeURIComponent(exportId)}/${decision}`
    }

    return `/demo/governance/export/${encodeURIComponent(exportId)}/${decision}`
}

function isPendingExportApproval(item: DemoExportApprovalItem): boolean {
    return item.status === 'pending_approval' || item.status === 'pending'
}

function focusExportApprovalControl(
    selector: string,
    attributeName: string,
    exportId: string,
): void {
    const elements = exportApprovalsPanelRef.value?.querySelectorAll<HTMLElement>(selector)
    if (!elements) {
        return
    }
    for (const element of elements) {
        if (element.getAttribute(attributeName) === exportId) {
            element.focus()
            return
        }
    }
}

async function startReject(exportId: string): Promise<void> {
    rejectingExportId.value = exportId
    rejectionReason.value = ''
    decisionError.value = null
    decisionNotice.value = null
    await nextTick()
    if (rejectingExportId.value !== exportId) {
        return
    }
    focusExportApprovalControl(
        'input[data-export-reject-reason]',
        'data-export-reject-reason',
        exportId,
    )
}

async function cancelReject(): Promise<void> {
    const cancelledId = rejectingExportId.value
    rejectingExportId.value = null
    rejectionReason.value = ''
    decisionError.value = null
    if (cancelledId === null) {
        return
    }
    await nextTick()
    if (rejectingExportId.value !== null) {
        return
    }
    focusExportApprovalControl(
        'button[data-export-reject-open]',
        'data-export-reject-open',
        cancelledId,
    )
}

async function submitExportDecision(
    item: DemoExportApprovalItem,
    decision: 'approve' | 'reject',
): Promise<void> {
    if (decidingExportId.value !== null) {
        return
    }

    decisionError.value = null
    decisionNotice.value = null

    if (decision === 'approve') {
        rejectingExportId.value = null
        rejectionReason.value = ''
    }

    const trimmedReason = rejectionReason.value.trim()
    if (decision === 'reject' && trimmedReason === '') {
        decisionError.value = 'A rejection reason is required by ExportApprovalConfig::requireRejectionReason(true).'
        await nextTick()
        focusExportApprovalControl(
            'input[data-export-reject-reason]',
            'data-export-reject-reason',
            item.id,
        )
        return
    }

    if (typeof fetch !== 'function') {
        decisionError.value = 'Fetch API is unavailable in this environment.'
        return
    }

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

        let body: Record<string, unknown> = {}
        try {
            const parsed = (await response.json()) as unknown
            if (parsed !== null && typeof parsed === 'object' && !Array.isArray(parsed)) {
                body = parsed as Record<string, unknown>
            }
        } catch {
            // Leave empty if non-JSON body.
        }

        if (!response.ok) {
            const message =
                typeof body['message'] === 'string' && body['message'] !== ''
                    ? body['message']
                    : `Unable to ${decision} export (${response.status}).`
            decisionError.value = message
            return
        }

        rejectingExportId.value = null
        rejectionReason.value = ''
        decisionNotice.value =
            decision === 'approve'
                ? `Export ${item.id} approved.`
                : `Export ${item.id} rejected.`
        router.reload({ only: ['governanceTelemetry', 'governanceOrdersTable'] })
    } catch (error) {
        decisionError.value =
            error instanceof Error ? error.message : `Unable to ${decision} export.`
    } finally {
        decidingExportId.value = null
    }
}

function getStatusBadgeClass(status: string): string {
    switch (status) {
        case 'approved':
        case 'completed':
            return 'bg-emerald-50 text-emerald-800 ring-emerald-200/80'
        case 'rejected':
        case 'failed':
            return 'bg-rose-50 text-rose-800 ring-rose-200/80'
        case 'pending_approval':
        case 'pending':
        case 'in_review':
            return 'bg-amber-50 text-amber-900 ring-amber-200/80'
        case 'withdrawn':
        case 'expired':
        default:
            return 'bg-slate-100 text-slate-700 ring-slate-200'
    }
}
</script>

<template>
    <Head title="Governance & Approvals — Tabula Showcase" />

    <section class="space-y-6">
        <header class="space-y-1.5">
            <div class="flex flex-wrap items-center gap-2">
                <span
                    class="inline-flex items-center rounded-md bg-indigo-50 px-2 py-0.5 font-mono text-xs font-medium text-indigo-800 ring-1 ring-inset ring-indigo-200/80"
                >
                    GOV · FEAT-01 · FEAT-02 · FEAT-03
                </span>
                <span class="text-xs font-medium text-slate-600">
                    Export DLP Redaction · Quotas · Bulk Dry-Run Impact · 2-Stage Maker-Checker Approvals
                </span>
            </div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">
                Governance, Bulk Dry-Run &amp; Approval Chains
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                Explore <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">ExportConfig::governance()</code> with DLP redaction profiles and approval thresholds, <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">BulkAction::dryRun()</code> signed impact previews, and <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">ApprovalChain</code> multi-stage maker-checker queues.
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.governance" />

        <aside
            data-testid="governance-persona-banner"
            aria-label="Persona governance capabilities"
            class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-indigo-200/80 bg-indigo-50/70 px-4 py-3 text-xs text-slate-800 sm:px-5"
        >
            <div class="min-w-0 space-y-0.5">
                <p class="font-semibold text-indigo-950">
                    Active Persona: <span class="font-mono uppercase">{{ activePersonaRole }}</span>
                </p>
                <p class="text-slate-700">{{ personaGuidance }}</p>
            </div>
            <span
                class="shrink-0 rounded-full px-2.5 py-0.5 font-mono text-[11px] font-semibold ring-1 ring-inset"
                :class="
                    canApproveExports
                        ? 'bg-emerald-50 text-emerald-800 ring-emerald-200'
                        : 'bg-white text-slate-700 ring-slate-200'
                "
            >
                {{ canApproveExports ? 'Approver & Dry-Run Enabled' : 'Read / Submit Only' }}
            </span>
        </aside>

        <!-- Showcase Table Switcher -->
        <div class="space-y-4">
            <div
                ref="tablistEl"
                role="tablist"
                aria-label="Governance showcase tables"
                data-testid="governance-tablist"
                class="flex flex-wrap gap-2"
            >
                <button
                    v-for="(tab, index) in GOVERNANCE_TABS"
                    :id="`governance-tab-${tab.key}`"
                    :key="tab.key"
                    type="button"
                    role="tab"
                    :data-governance-tab="tab.key"
                    :aria-selected="activeTab === tab.key"
                    :aria-controls="`governance-panel-${tab.key}`"
                    :tabindex="activeTab === tab.key ? 0 : -1"
                    class="inline-flex min-h-10 items-center gap-2 rounded-xl border px-3.5 py-2 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-indigo-600"
                    :class="
                        activeTab === tab.key
                            ? 'border-indigo-600 bg-indigo-600 text-white shadow-xs'
                            : 'border-slate-200 bg-white text-slate-700 hover:border-slate-300 hover:bg-slate-50 hover:text-slate-950'
                    "
                    @click="selectTab(tab.key)"
                    @keydown="onTabKeydown($event, index)"
                >
                    <span class="font-semibold">{{ tab.label }}</span>
                    <span
                        class="rounded-full px-2 py-0.5 font-mono text-[11px]"
                        :class="
                            activeTab === tab.key
                                ? 'bg-indigo-700 text-white'
                                : 'bg-slate-100 text-slate-700'
                        "
                    >
                        {{ tab.badge }}
                    </span>
                </button>
            </div>

            <div
                :id="`governance-panel-${activeTabMeta.key}`"
                role="tabpanel"
                :aria-labelledby="`governance-tab-${activeTabMeta.key}`"
                tabindex="0"
                class="space-y-4 focus-visible:outline-2 focus-visible:outline-indigo-600"
            >
                <p class="rounded-lg border border-slate-200 bg-white px-4 py-2.5 text-xs text-slate-700 shadow-2xs">
                    {{ activeTabMeta.summary }}
                </p>

                <DataTable
                    v-if="activeTab === 'orders'"
                    key="governance-orders"
                    :initial="props.governanceOrdersTable"
                    :transport="props.transport"
                />

                <DataTable
                    v-else
                    key="governance-approvals"
                    :initial="props.governanceApprovalsTable"
                    :transport="props.approvalsTransport"
                />
            </div>
        </div>

        <!-- Live Governance Telemetry -->
        <section
            data-testid="governance-telemetry"
            aria-label="Governance telemetry and approval queues"
            class="space-y-5"
        >
            <dl class="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                    <dt class="text-xs font-medium text-slate-600">Export Audits</dt>
                    <dd class="mt-1 font-mono text-xl font-semibold text-slate-900">
                        {{ telemetry.export_audits.length }}
                    </dd>
                    <dd class="mt-0.5 text-[11px] text-slate-500">tabula_export_audits</dd>
                </div>
                <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                    <dt class="text-xs font-medium text-slate-600">Export Approvals</dt>
                    <dd class="mt-1 font-mono text-xl font-semibold text-slate-900">
                        {{ telemetry.export_approvals.length }}
                    </dd>
                    <dd class="mt-0.5 text-[11px] text-amber-800">
                        {{ pendingExportApprovalsCount }} pending review
                    </dd>
                </div>
                <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                    <dt class="text-xs font-medium text-slate-600">Multi-Stage Requests</dt>
                    <dd class="mt-1 font-mono text-xl font-semibold text-slate-900">
                        {{ telemetry.approval_requests.length }}
                    </dd>
                    <dd class="mt-0.5 text-[11px] text-indigo-700">
                        {{ pendingApprovalRequestsCount }} active in chain
                    </dd>
                </div>
                <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                    <dt class="text-xs font-medium text-slate-600">Quota Events</dt>
                    <dd
                        data-testid="governance-quota-events-count"
                        class="mt-1 font-mono text-xl font-semibold text-slate-900"
                    >
                        {{ telemetry.quota_events_count }}
                    </dd>
                    <dd class="mt-0.5 text-[11px] text-slate-500">tabula_export_quota_events</dd>
                </div>
            </dl>

            <p
                v-if="decisionNotice"
                data-testid="export-decision-notice"
                role="status"
                aria-live="polite"
                class="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-2.5 text-xs font-medium text-emerald-900"
            >
                {{ decisionNotice }}
            </p>
            <p
                v-if="decisionError"
                id="governance-decision-error"
                data-testid="export-decision-error"
                role="alert"
                class="rounded-lg border border-rose-200 bg-rose-50 px-4 py-2.5 text-xs font-medium text-rose-900"
            >
                {{ decisionError }}
            </p>

            <div class="grid grid-cols-1 gap-5 xl:grid-cols-2">
                <!-- Export Approval Requests -->
                <article
                    ref="exportApprovalsPanelEl"
                    data-testid="export-approvals-panel"
                    class="rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:p-5"
                >
                    <div class="flex items-center justify-between gap-2 pb-3">
                        <div>
                            <h2 class="text-sm font-semibold text-slate-900">
                                Export Approval Queue (<code class="font-mono text-xs">tabula_export_approvals</code>)
                            </h2>
                            <p class="text-xs text-slate-600">
                                Exports &ge; 25 rows or unmasked sensitive columns pause here for maker-checker approval.
                            </p>
                        </div>
                    </div>

                    <p
                        v-if="telemetry.export_approvals.length === 0"
                        class="rounded-lg border border-dashed border-slate-200 bg-slate-50 p-4 text-center text-xs text-slate-600"
                    >
                        No export approval records found.
                    </p>

                    <ul v-else class="divide-y divide-slate-200 rounded-lg border border-slate-200">
                        <li
                            v-for="item in telemetry.export_approvals"
                            :key="item.id"
                            :data-export-approval-id="item.id"
                            class="space-y-2 p-3 text-xs"
                        >
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <div class="flex flex-wrap items-center gap-2">
                                    <code class="font-mono font-semibold text-slate-900">{{ item.id }}</code>
                                    <span class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-[11px] text-slate-700">
                                        {{ item.format.toUpperCase() }} · {{ item.row_count }} rows
                                    </span>
                                </div>
                                <span
                                    class="rounded-full px-2 py-0.5 font-mono text-[11px] font-semibold ring-1 ring-inset"
                                    :class="getStatusBadgeClass(item.status)"
                                >
                                    {{ item.status }}
                                </span>
                            </div>

                            <p class="text-slate-600">
                                Owner: <code class="font-mono text-slate-800">{{ item.owner_id }}</code>
                                <span v-if="item.reason_code">
                                    · Reason: <strong class="text-slate-800">{{ item.reason_code }}</strong>
                                </span>
                                <span v-if="item.reason_note"> — {{ item.reason_note }}</span>
                            </p>

                            <p v-if="item.decision_note" class="text-[11px] text-slate-600">
                                Decision note: {{ item.decision_note }}
                                <span v-if="item.decided_by">(by {{ item.decided_by }})</span>
                            </p>

                            <div v-if="isPendingExportApproval(item)" class="pt-1">
                                <div v-if="canApproveExports" class="space-y-2">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <button
                                            type="button"
                                            :data-export-approve-btn="item.id"
                                            :disabled="decidingExportId !== null"
                                            class="inline-flex min-h-8 items-center rounded-md bg-emerald-700 px-3 py-1 text-xs font-semibold text-white shadow-2xs transition-colors hover:bg-emerald-800 disabled:opacity-60"
                                            @click="submitExportDecision(item, 'approve')"
                                        >
                                            {{ decidingExportId === item.id ? 'Processing…' : 'Approve Export' }}
                                        </button>
                                        <button
                                            v-if="rejectingExportId !== item.id"
                                            type="button"
                                            :data-export-reject-open="item.id"
                                            :disabled="decidingExportId !== null"
                                            class="inline-flex min-h-8 items-center rounded-md border border-rose-200 bg-rose-50 px-3 py-1 text-xs font-semibold text-rose-800 transition-colors hover:bg-rose-100 disabled:opacity-60"
                                            @click="startReject(item.id)"
                                        >
                                            Reject…
                                        </button>
                                    </div>

                                    <div
                                        v-if="rejectingExportId === item.id"
                                        class="flex flex-wrap items-center gap-2 rounded-lg border border-rose-200 bg-rose-50/70 p-2"
                                    >
                                        <label :for="`reject-reason-${item.id}`" class="sr-only">
                                            Rejection reason
                                        </label>
                                        <input
                                            :id="`reject-reason-${item.id}`"
                                            v-model="rejectionReason"
                                            :data-export-reject-reason="item.id"
                                            type="text"
                                            placeholder="Required rejection reason…"
                                            :aria-invalid="decisionError ? 'true' : undefined"
                                            :aria-describedby="decisionError ? 'governance-decision-error' : undefined"
                                            class="min-h-8 min-w-48 flex-1 rounded border border-rose-300 bg-white px-2.5 py-1 text-xs text-slate-900"
                                        />
                                        <button
                                            type="button"
                                            :data-export-reject-confirm="item.id"
                                            :disabled="decidingExportId !== null"
                                            class="inline-flex min-h-8 items-center rounded-md bg-rose-700 px-3 py-1 text-xs font-semibold text-white hover:bg-rose-800 disabled:opacity-60"
                                            @click="submitExportDecision(item, 'reject')"
                                        >
                                            Confirm Reject
                                        </button>
                                        <button
                                            type="button"
                                            class="inline-flex min-h-8 items-center rounded-md border border-slate-300 bg-white px-2.5 py-1 text-xs font-medium text-slate-700 hover:bg-slate-50"
                                            @click="cancelReject"
                                        >
                                            Cancel
                                        </button>
                                    </div>
                                </div>
                                <p v-else class="text-[11px] text-amber-800">
                                    Switch to Manager or Admin in the persona bar to approve or reject pending exports.
                                </p>
                            </div>
                        </li>
                    </ul>
                </article>

                <!-- Export Audit Log -->
                <article
                    data-testid="export-audits-panel"
                    class="rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:p-5"
                >
                    <div class="pb-3">
                        <h2 class="text-sm font-semibold text-slate-900">
                            DLP Export Audit History (<code class="font-mono text-xs">tabula_export_audits</code>)
                        </h2>
                        <p class="text-xs text-slate-600">
                            Tracks redaction profiles, omitted/masked columns, reason codes, and approval states.
                        </p>
                    </div>

                    <p
                        v-if="telemetry.export_audits.length === 0"
                        class="rounded-lg border border-dashed border-slate-200 bg-slate-50 p-4 text-center text-xs text-slate-600"
                    >
                        No export audit entries recorded yet.
                    </p>

                    <ul v-else class="divide-y divide-slate-200 rounded-lg border border-slate-200">
                        <li
                            v-for="audit in telemetry.export_audits"
                            :key="audit.id"
                            class="space-y-1.5 p-3 text-xs"
                        >
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <div class="flex flex-wrap items-center gap-1.5">
                                    <span class="font-mono font-semibold text-slate-900">
                                        {{ audit.format.toUpperCase() }} · {{ audit.row_count }} rows
                                    </span>
                                    <span
                                        v-if="audit.redaction_profile"
                                        class="rounded bg-indigo-50 px-1.5 py-0.5 font-mono text-[11px] font-medium text-indigo-800"
                                    >
                                        profile: {{ audit.redaction_profile }}
                                    </span>
                                </div>
                                <span
                                    class="rounded-full px-2 py-0.5 font-mono text-[11px] font-semibold ring-1 ring-inset"
                                    :class="getStatusBadgeClass(audit.approval_status || audit.status)"
                                >
                                    {{ audit.status }} ({{ audit.approval_status }})
                                </span>
                            </div>

                            <p class="text-slate-600">
                                Actor: <code class="font-mono text-slate-800">{{ audit.actor_id }}</code>
                                <span v-if="audit.reason_code"> · Reason: {{ audit.reason_code }}</span>
                                <span v-if="audit.created_at">
                                    · {{ formatDate(audit.created_at, { format: 'datetime' }) }}
                                </span>
                            </p>

                            <div v-if="audit.redacted_columns.length > 0" class="flex flex-wrap items-center gap-1">
                                <span class="text-[11px] text-slate-500">Redacted:</span>
                                <code
                                    v-for="col in audit.redacted_columns"
                                    :key="col"
                                    class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-[11px] text-slate-700"
                                >
                                    {{ col }}
                                </code>
                            </div>
                        </li>
                    </ul>
                </article>
            </div>

            <!-- Multi-Stage Approval Requests Feed -->
            <article
                data-testid="approval-requests-panel"
                class="rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:p-5"
            >
                <div class="pb-3">
                    <h2 class="text-sm font-semibold text-slate-900">
                        Multi-Stage Approval Requests (<code class="font-mono text-xs">tabula_approval_requests</code>)
                    </h2>
                    <p class="text-xs text-slate-600">
                        Tracks active stages (<code class="font-mono text-slate-800">manager_review</code> &rarr; <code class="font-mono text-slate-800">finance_director</code>), SLA deadlines, and step audit counts.
                    </p>
                </div>

                <p
                    v-if="telemetry.approval_requests.length === 0"
                    class="rounded-lg border border-dashed border-slate-200 bg-slate-50 p-4 text-center text-xs text-slate-600"
                >
                    No multi-stage approval requests found.
                </p>

                <div v-else class="overflow-x-auto rounded-lg border border-slate-200">
                    <table class="w-full border-collapse text-start text-xs">
                        <thead class="border-b border-slate-200 bg-slate-50 text-[11px] font-semibold text-slate-600">
                            <tr>
                                <th scope="col" class="px-3 py-2 text-start">Subject</th>
                                <th scope="col" class="px-3 py-2 text-start">Chain</th>
                                <th scope="col" class="px-3 py-2 text-start">Status</th>
                                <th scope="col" class="px-3 py-2 text-start">Current Stage</th>
                                <th scope="col" class="px-3 py-2 text-start">Submitted By</th>
                                <th scope="col" class="px-3 py-2 text-start">Steps / Latest</th>
                                <th scope="col" class="px-3 py-2 text-start">SLA Due</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-200">
                            <tr v-for="req in telemetry.approval_requests" :key="req.id" class="bg-white">
                                <td class="whitespace-nowrap px-3 py-2 font-mono font-semibold text-slate-900">
                                    {{ req.subject_type }} #{{ req.subject_id }}
                                </td>
                                <td class="whitespace-nowrap px-3 py-2 font-mono text-slate-700">
                                    {{ req.chain_key }}
                                </td>
                                <td class="whitespace-nowrap px-3 py-2">
                                    <span
                                        class="rounded-full px-2 py-0.5 font-mono text-[11px] font-semibold ring-1 ring-inset"
                                        :class="getStatusBadgeClass(req.status)"
                                    >
                                        {{ req.status }}
                                    </span>
                                </td>
                                <td class="whitespace-nowrap px-3 py-2 font-mono text-slate-700">
                                    {{ req.current_stage_key ?? '—' }}
                                </td>
                                <td class="px-3 py-2 text-slate-700">
                                    {{ req.submitted_by_label ?? '—' }}
                                </td>
                                <td class="whitespace-nowrap px-3 py-2 text-slate-700">
                                    {{ req.steps_count }}
                                    <span v-if="req.latest_decision" class="font-mono text-slate-500">
                                        ({{ req.latest_decision }})
                                    </span>
                                </td>
                                <td class="whitespace-nowrap px-3 py-2 font-mono text-slate-600">
                                    {{ req.stage_due_at ? formatDate(req.stage_due_at, { format: 'datetime' }) : '—' }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </article>
        </section>
    </section>
</template>

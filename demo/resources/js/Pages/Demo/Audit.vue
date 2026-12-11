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
    DemoAuditTelemetry,
    DemoPersonaRole,
    DemoSharedPageProps,
    TabulaCellRecord,
} from '@/types/demo'
import type { AuditAndCollaborationOrdersTableCells } from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type AuditCells = TabulaCellRecord<AuditAndCollaborationOrdersTableCells>

const PERSONA_CALLOUTS: Record<DemoPersonaRole, string> = {
    admin: 'Admin: Revert History, Freeze/Sign-Off Snapshots & PII Reveals Enabled.',
    manager: 'Manager: History Viewing, Controller Snapshot Sign-Off & Audited PII Reveal Enabled.',
    viewer: 'Viewer: Read-only audit inspection (reverts & break-glass PII disabled).',
    guest: 'Guest: Read-only showcase — switch to Manager or Admin above to test revert & break-glass PII.',
}

const props = defineProps<{
    auditTable: TableInitialPayload<AuditCells>
    auditTelemetry: DemoAuditTelemetry
    transport?: TableTransport<TableRow<AuditCells>> | undefined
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

function refreshAuditTelemetry(): void {
    if (isRefreshing.value) {
        return
    }
    isRefreshing.value = true
    router.reload({
        only: ['auditTelemetry'],
        onFinish: () => {
            isRefreshing.value = false
        },
    })
}
</script>

<template>
    <Head title="Audit, Snapshots &amp; Break-Glass — Tabula Showcase" />

    <section class="space-y-5">
        <header class="space-y-1">
            <h1 class="text-xl font-semibold tracking-tight text-slate-900">
                Audit Trail, Frozen Snapshots &amp; Break-Glass PII
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                Field-level change history &amp; point-in-time revert (FEAT-36), cryptographically signed frozen snapshots with dual sign-offs (FEAT-37), and audited break-glass PII reveals (FEAT-38).
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.audit" />

        <aside
            data-testid="audit-persona-banner"
            class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-indigo-200/80 bg-indigo-50/60 px-4 py-2.5 text-xs text-slate-700"
        >
            <div>
                <span class="mr-1.5 rounded-full bg-white px-2 py-0.5 font-mono text-[11px] font-semibold text-indigo-800 ring-1 ring-inset ring-indigo-200">
                    {{ personaRole }}
                </span>
                <span>{{ PERSONA_CALLOUTS[personaRole] }}</span>
            </div>
            <div class="flex flex-wrap items-center gap-3 font-mono text-xs text-slate-600">
                <span>
                    History: <strong data-testid="change-history-count" class="text-slate-900">{{ props.auditTelemetry.change_history_count }}</strong>
                </span>
                <span>
                    Snapshots: <strong data-testid="frozen-snapshots-count" class="text-slate-900">{{ props.auditTelemetry.frozen_snapshots.length }}</strong>
                </span>
                <span>
                    PII Audits: <strong data-testid="pii-audits-count" class="text-slate-900">{{ props.auditTelemetry.pii_reveal_audits.length }}</strong>
                </span>
            </div>
        </aside>

        <DataTable :initial="props.auditTable" :transport="props.transport" />

        <details class="rounded-xl border border-slate-200 bg-white shadow-2xs">
            <summary class="cursor-pointer select-none px-4 py-3 text-sm font-semibold text-slate-900 hover:bg-slate-50/80 sm:px-5">
                Change History, Frozen Period Snapshots &amp; Break-Glass Audit Feed
            </summary>

            <div data-testid="audit-telemetry" class="space-y-4 border-t border-slate-200 p-4 text-xs sm:p-5">
                <div class="flex justify-end">
                    <button
                        type="button"
                        data-testid="refresh-audit-telemetry-btn"
                        :disabled="isRefreshing"
                        class="rounded border border-slate-300 bg-white px-2.5 py-1 font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-60"
                        @click="refreshAuditTelemetry"
                    >
                        {{ isRefreshing ? 'Refreshing…' : 'Refresh Audit Telemetry' }}
                    </button>
                </div>

                <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
                    <section data-testid="change-history-panel" class="space-y-2 rounded-lg border border-slate-200 bg-slate-50/70 p-3.5">
                        <h2 class="font-semibold text-slate-900">Recent Change History (FEAT-36)</h2>
                        <p v-if="props.auditTelemetry.recent_change_history.length === 0" class="text-slate-500">
                            No change history records found.
                        </p>
                        <ul v-else class="space-y-2">
                            <li
                                v-for="item in props.auditTelemetry.recent_change_history"
                                :key="item.id"
                                class="rounded border border-slate-200 bg-white p-2.5"
                            >
                                <div class="font-mono font-semibold text-slate-900">
                                    {{ item.event }} · {{ item.actor_label }}
                                </div>
                                <div class="text-slate-600">
                                    Fields: {{ item.changed_fields.join(', ') }}
                                </div>
                            </li>
                        </ul>
                    </section>

                    <section data-testid="frozen-snapshots-panel" class="space-y-2 rounded-lg border border-slate-200 bg-slate-50/70 p-3.5">
                        <h2 class="font-semibold text-slate-900">Frozen Snapshots (FEAT-37)</h2>
                        <p v-if="props.auditTelemetry.frozen_snapshots.length === 0" class="text-slate-500">
                            No frozen period snapshots captured yet.
                        </p>
                        <ul v-else class="space-y-2">
                            <li
                                v-for="snap in props.auditTelemetry.frozen_snapshots"
                                :key="snap.id"
                                class="rounded border border-slate-200 bg-white p-2.5"
                            >
                                <div class="flex items-center justify-between">
                                    <span class="font-semibold text-slate-900">{{ snap.period_label }}</span>
                                    <span class="font-mono text-[11px] text-indigo-800">{{ snap.status }}</span>
                                </div>
                                <div class="text-slate-600">
                                    {{ snap.row_count }} rows · {{ snap.sign_offs.length }}/{{ snap.required_sign_offs }} sign-offs
                                </div>
                            </li>
                        </ul>
                    </section>

                    <section data-testid="pii-reveal-audits-panel" class="space-y-2 rounded-lg border border-slate-200 bg-slate-50/70 p-3.5">
                        <h2 class="font-semibold text-slate-900">Break-Glass PII Audits (FEAT-38)</h2>
                        <p v-if="props.auditTelemetry.pii_reveal_audits.length === 0" class="text-slate-500">
                            No PII reveal audit events logged yet.
                        </p>
                        <ul v-else class="space-y-2">
                            <li
                                v-for="audit in props.auditTelemetry.pii_reveal_audits"
                                :key="audit.id"
                                class="rounded border border-slate-200 bg-white p-2.5"
                            >
                                <div class="font-mono font-semibold text-slate-900">
                                    {{ audit.event_type }} · {{ audit.column_key }}
                                </div>
                                <div class="text-slate-600">
                                    {{ audit.actor_identifier ?? audit.actor_id }} · {{ audit.outcome }} ({{ audit.ttl_seconds }}s TTL)
                                </div>
                            </li>
                        </ul>
                    </section>
                </div>
            </div>
        </details>
    </section>
</template>

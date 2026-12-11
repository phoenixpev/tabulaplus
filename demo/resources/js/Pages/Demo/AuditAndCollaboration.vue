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
    DemoAuditCollaborationTelemetry,
    DemoPersonaRole,
    DemoSharedPageProps,
    TabulaCellRecord,
} from '@/types/demo'
import type { AuditAndCollaborationOrdersTableCells } from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type AuditCollaborationCells = TabulaCellRecord<AuditAndCollaborationOrdersTableCells>

interface PersonaCapabilityRow {
    role: DemoPersonaRole
    label: string
    history: string
    snapshots: string
    breakGlassPii: string
    comments: string
    merge: string
}

const PERSONA_CAPABILITY_MATRIX: readonly PersonaCapabilityRow[] = [
    {
        role: 'guest',
        label: 'Guest',
        history: 'View redacted diffs',
        snapshots: 'View & export',
        breakGlassPii: 'Masked only',
        comments: 'Read threads',
        merge: 'Denied',
    },
    {
        role: 'viewer',
        label: 'Viewer',
        history: 'View redacted diffs',
        snapshots: 'View & export',
        breakGlassPii: 'Masked only',
        comments: 'Post, reply & resolve',
        merge: 'Denied',
    },
    {
        role: 'manager',
        label: 'Manager',
        history: 'View & revert fields',
        snapshots: 'Create, sign off & diff',
        breakGlassPii: '30s reason-audited reveal',
        comments: 'Post, resolve & moderate',
        merge: 'Merge 2–4 orders',
    },
    {
        role: 'admin',
        label: 'Admin',
        history: 'Unredacted + revert/restore',
        snapshots: 'Create, sign off & delete',
        breakGlassPii: '30s reveal + copy audit',
        comments: 'Full moderation',
        merge: 'Merge 2–4 orders',
    },
]

const EMPTY_TELEMETRY: DemoAuditCollaborationTelemetry = {
    change_history_count: 0,
    recent_change_history: [],
    frozen_snapshots: [],
    pii_reveal_audits: [],
    comments_total: 0,
    comments_unresolved: 0,
    comment_mentions_count: 0,
}

const props = withDefaults(
    defineProps<{
        auditCollaborationTable: TableInitialPayload<AuditCollaborationCells>
        auditCollaborationTelemetry?: DemoAuditCollaborationTelemetry | undefined
        transport?: TableTransport<TableRow<AuditCollaborationCells>> | undefined
    }>(),
    {
        auditCollaborationTelemetry: () => ({
            change_history_count: 0,
            recent_change_history: [],
            frozen_snapshots: [],
            pii_reveal_audits: [],
            comments_total: 0,
            comments_unresolved: 0,
            comment_mentions_count: 0,
        }),
    },
)

const page = typeof usePage === 'function' ? usePage<DemoSharedPageProps>() : undefined
const isRefreshing = shallowRef(false)

const activePersonaRole = computed<DemoPersonaRole>(() => {
    const role = page?.props?.demoPersona?.role
    if (role === 'admin' || role === 'manager' || role === 'viewer' || role === 'guest') {
        return role
    }
    return 'guest'
})

const canMutate = computed<boolean>(
    () => activePersonaRole.value === 'admin' || activePersonaRole.value === 'manager',
)

const telemetry = computed<DemoAuditCollaborationTelemetry>(
    () => props.auditCollaborationTelemetry ?? EMPTY_TELEMETRY,
)

const personaGuidance = computed<string>(() => {
    switch (activePersonaRole.value) {
        case 'admin':
            return 'Admin: full access — unredacted Change History & field revert/restore, create/sign-off/delete Frozen Snapshots, 30s Break-Glass PII reveal + audited copy, moderate Comments, and Merge Duplicate Orders.'
        case 'manager':
            return 'Manager: revert fields in Change History, create/sign-off Frozen Snapshots, run 30s reason-audited Break-Glass PII reveals, moderate Comments, and Merge Duplicate Orders.'
        case 'viewer':
            return 'Viewer: inspect redacted Change History & Frozen Snapshots, and post/reply/@mention/resolve Comments (switch to Manager or Admin for field revert, Break-Glass PII reveal, or Record Merge).'
        case 'guest':
        default:
            return 'Guest: read-only Change History, Frozen Snapshots, and Comments browsing. Switch to Viewer, Manager, or Admin in the top bar to collaborate or run audited mutations.'
    }
})

function refreshTelemetry(): void {
    if (isRefreshing.value) {
        return
    }
    isRefreshing.value = true
    router.reload({
        only: ['auditCollaborationTelemetry'],
        onFinish: () => {
            isRefreshing.value = false
        },
    })
}

function getStatusBadgeClass(status: string): string {
    switch (status) {
        case 'signed_off':
        case 'locked':
        case 'granted':
        case 'allowed':
            return 'bg-emerald-50 text-emerald-800 ring-emerald-200/80'
        case 'denied':
        case 'rate_limited':
        case 'failed':
            return 'bg-rose-50 text-rose-800 ring-rose-200/80'
        case 'pending_sign_off':
        case 'frozen':
        case 'pending':
            return 'bg-amber-50 text-amber-900 ring-amber-200/80'
        default:
            return 'bg-slate-100 text-slate-700 ring-slate-200'
    }
}
</script>

<template>
    <Head title="Audit & Collaboration — Tabula Showcase" />

    <section class="space-y-6">
        <header class="space-y-1.5">
            <div class="flex flex-wrap items-center gap-2">
                <span
                    class="inline-flex items-center rounded-md bg-indigo-50 px-2 py-0.5 font-mono text-xs font-medium text-indigo-800 ring-1 ring-inset ring-indigo-200/80"
                >
                    AUDIT · FEAT-36 · FEAT-37 · FEAT-38 · FEAT-39 · FEAT-43
                </span>
                <span class="text-xs font-medium text-slate-600">
                    Change History · Frozen Snapshots · Break-Glass PII · Comments &amp; @Mentions · Record Merge
                </span>
            </div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">
                Audit Trail, Snapshots, Break-Glass PII &amp; Collaboration
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                Inspect field-level <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">ChangeHistoryConfig</code> diffs and reverts inside row details, capture signed <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">FrozenSnapshotConfig</code> checkpoints, unlock <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">tax_id</code> via 30s break-glass justification, collaborate with threaded row/cell <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">@mentions</code>, and select 2–4 rows to run <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">MergeRecordsAction</code>.
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.auditAndCollaboration" />

        <!-- Persona Capability Strip -->
        <aside
            data-testid="audit-collab-persona-banner"
            aria-label="Persona audit and collaboration capabilities"
            class="space-y-3 rounded-xl border border-indigo-200/80 bg-indigo-50/70 p-4 text-xs text-slate-800 sm:px-5"
        >
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="min-w-0 space-y-0.5">
                    <p class="font-semibold text-indigo-950">
                        Active Persona: <span class="font-mono uppercase">{{ activePersonaRole }}</span>
                    </p>
                    <p class="text-slate-700">{{ personaGuidance }}</p>
                </div>
                <span
                    class="shrink-0 rounded-full px-2.5 py-0.5 font-mono text-[11px] font-semibold ring-1 ring-inset"
                    :class="
                        canMutate
                            ? 'bg-emerald-50 text-emerald-800 ring-emerald-200'
                            : 'bg-white text-slate-700 ring-slate-200'
                    "
                >
                    {{ canMutate ? 'Break-Glass, Revert & Merge Enabled' : 'Read / Comment Scope' }}
                </span>
            </div>

            <div class="overflow-x-auto rounded-lg border border-indigo-200/70 bg-white">
                <table class="w-full border-collapse text-start text-[11px]">
                    <thead class="border-b border-slate-200 bg-slate-50 font-semibold text-slate-600">
                        <tr>
                            <th scope="col" class="px-2.5 py-1.5 text-start">Persona</th>
                            <th scope="col" class="px-2.5 py-1.5 text-start">Change History (FEAT-36)</th>
                            <th scope="col" class="px-2.5 py-1.5 text-start">Snapshots (FEAT-37)</th>
                            <th scope="col" class="px-2.5 py-1.5 text-start">Break-Glass PII (FEAT-38)</th>
                            <th scope="col" class="px-2.5 py-1.5 text-start">Comments (FEAT-39)</th>
                            <th scope="col" class="px-2.5 py-1.5 text-start">Merge (FEAT-43)</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-200">
                        <tr
                            v-for="row in PERSONA_CAPABILITY_MATRIX"
                            :key="row.role"
                            :data-persona-capability-row="row.role"
                            :class="row.role === activePersonaRole ? 'bg-indigo-50/70 font-medium text-indigo-950' : 'text-slate-700'"
                        >
                            <th scope="row" class="whitespace-nowrap px-2.5 py-1.5 text-start font-semibold">
                                {{ row.label }}
                            </th>
                            <td class="px-2.5 py-1.5">{{ row.history }}</td>
                            <td class="px-2.5 py-1.5">{{ row.snapshots }}</td>
                            <td class="px-2.5 py-1.5">{{ row.breakGlassPii }}</td>
                            <td class="px-2.5 py-1.5">{{ row.comments }}</td>
                            <td class="px-2.5 py-1.5">{{ row.merge }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </aside>

        <!-- Compact Audit & Collaboration Telemetry -->
        <section
            data-testid="audit-collab-telemetry"
            aria-label="Audit and collaboration telemetry"
            class="space-y-4"
        >
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h2 class="text-sm font-semibold text-slate-900">
                    Live Audit, Snapshot &amp; Collaboration Telemetry
                </h2>
                <button
                    type="button"
                    data-testid="refresh-audit-telemetry-btn"
                    :disabled="isRefreshing"
                    class="inline-flex min-h-8 items-center rounded-md border border-indigo-200 bg-white px-3 py-1 text-xs font-medium text-indigo-800 shadow-2xs transition-colors hover:bg-indigo-50 disabled:opacity-60"
                    @click="refreshTelemetry"
                >
                    {{ isRefreshing ? 'Refreshing…' : 'Refresh Telemetry' }}
                </button>
            </div>

            <dl class="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                    <dt class="text-xs font-medium text-slate-600">Change History Events</dt>
                    <dd
                        data-testid="change-history-count"
                        class="mt-1 font-mono text-xl font-semibold text-slate-900"
                    >
                        {{ telemetry.change_history_count }}
                    </dd>
                    <dd class="mt-0.5 text-[11px] text-slate-500">tabula_change_history</dd>
                </div>
                <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                    <dt class="text-xs font-medium text-slate-600">Frozen Snapshots</dt>
                    <dd
                        data-testid="frozen-snapshots-count"
                        class="mt-1 font-mono text-xl font-semibold text-slate-900"
                    >
                        {{ telemetry.frozen_snapshots.length }}
                    </dd>
                    <dd class="mt-0.5 text-[11px] text-slate-500">tabula_frozen_snapshots</dd>
                </div>
                <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                    <dt class="text-xs font-medium text-slate-600">Break-Glass PII Audits</dt>
                    <dd
                        data-testid="pii-audits-count"
                        class="mt-1 font-mono text-xl font-semibold text-slate-900"
                    >
                        {{ telemetry.pii_reveal_audits.length }}
                    </dd>
                    <dd class="mt-0.5 text-[11px] text-slate-500">tabula_pii_reveal_audits</dd>
                </div>
                <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                    <dt class="text-xs font-medium text-slate-600">Comments &amp; @Mentions</dt>
                    <dd
                        data-testid="comments-summary-count"
                        class="mt-1 font-mono text-xl font-semibold text-slate-900"
                    >
                        {{ telemetry.comments_total }}
                    </dd>
                    <dd class="mt-0.5 text-[11px] text-amber-800">
                        {{ telemetry.comments_unresolved }} unresolved · {{ telemetry.comment_mentions_count }} mentions
                    </dd>
                </div>
            </dl>

            <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
                <!-- Change History -->
                <article
                    data-testid="change-history-panel"
                    class="rounded-xl border border-slate-200 bg-white p-4 shadow-xs"
                >
                    <h3 class="text-sm font-semibold text-slate-900">
                        Recent Change History (<code class="font-mono text-xs">FEAT-36</code>)
                    </h3>
                    <p class="mt-0.5 text-xs text-slate-600">
                        Tracked edits &amp; reverts with masked <code class="font-mono text-slate-800">tax_id</code> protection.
                    </p>
                    <ul v-if="telemetry.recent_change_history.length > 0" class="mt-3 space-y-2 text-xs">
                        <li
                            v-for="entry in telemetry.recent_change_history"
                            :key="entry.id"
                            class="space-y-1 rounded-lg border border-slate-200 bg-slate-50/70 p-2.5"
                        >
                            <div class="flex flex-wrap items-center justify-between gap-1.5">
                                <span class="font-mono font-semibold text-slate-900">
                                    {{ entry.event }} · #{{ entry.subject_id }}
                                </span>
                                <span class="text-[11px] text-slate-600">{{ entry.actor_label }}</span>
                            </div>
                            <div v-if="entry.changes.length > 0" class="space-y-0.5 text-[11px] text-slate-700">
                                <p v-for="diff in entry.changes" :key="diff.field">
                                    <code class="font-mono text-indigo-800">{{ diff.column_label ?? diff.field }}</code>:
                                    <span v-if="diff.redacted" class="font-mono text-slate-500">
                                        {{ diff.redacted_label ?? '[REDACTED]' }}
                                    </span>
                                    <span v-else class="font-mono">
                                        {{ String(diff.old_value ?? '—') }} &rarr; {{ String(diff.new_value ?? '—') }}
                                    </span>
                                </p>
                            </div>
                            <p v-else-if="entry.changed_fields.length > 0" class="text-[11px] text-slate-600">
                                Fields: <code class="font-mono">{{ entry.changed_fields.join(', ') }}</code>
                            </p>
                            <p v-if="entry.reason" class="text-[11px] italic text-slate-600">
                                Reason: {{ entry.reason }}
                            </p>
                            <p v-if="entry.occurred_at" class="font-mono text-[10px] text-slate-500">
                                {{ formatDate(entry.occurred_at, { format: 'datetime' }) }}
                            </p>
                        </li>
                    </ul>
                    <p v-else class="mt-3 text-xs text-slate-500">No change history entries recorded yet.</p>
                </article>

                <!-- Frozen Snapshots -->
                <article
                    data-testid="frozen-snapshots-panel"
                    class="rounded-xl border border-slate-200 bg-white p-4 shadow-xs"
                >
                    <h3 class="text-sm font-semibold text-slate-900">
                        Frozen Snapshots (<code class="font-mono text-xs">FEAT-37</code>)
                    </h3>
                    <p class="mt-0.5 text-xs text-slate-600">
                        Signed point-in-time checkpoints with dual sign-off &amp; live diff.
                    </p>
                    <ul v-if="telemetry.frozen_snapshots.length > 0" class="mt-3 space-y-2 text-xs">
                        <li
                            v-for="snap in telemetry.frozen_snapshots"
                            :key="snap.id"
                            class="space-y-1 rounded-lg border border-slate-200 bg-slate-50/70 p-2.5"
                        >
                            <div class="flex flex-wrap items-center justify-between gap-1.5">
                                <span class="font-semibold text-slate-900">{{ snap.period_label }}</span>
                                <span
                                    class="rounded-full px-2 py-0.5 font-mono text-[10px] font-semibold ring-1 ring-inset"
                                    :class="getStatusBadgeClass(snap.status)"
                                >
                                    {{ snap.status }}
                                </span>
                            </div>
                            <p class="text-[11px] text-slate-600">
                                {{ snap.row_count }} rows · {{ snap.masked_mode }} · Sign-offs:
                                <strong class="font-mono text-slate-900">
                                    {{ snap.sign_offs.length }}/{{ snap.required_sign_offs }}
                                </strong>
                            </p>
                            <p v-if="snap.signature_fingerprint" class="font-mono text-[10px] text-slate-500">
                                sig: {{ snap.signature_fingerprint }}…
                                <span v-if="snap.is_permanently_locked" class="ml-1 rounded bg-slate-200 px-1 text-slate-800">
                                    locked
                                </span>
                            </p>
                        </li>
                    </ul>
                    <p v-else class="mt-3 text-xs text-slate-500">No frozen snapshots created yet.</p>
                </article>

                <!-- Break-Glass PII Audit Log -->
                <article
                    data-testid="pii-reveal-audits-panel"
                    class="rounded-xl border border-slate-200 bg-white p-4 shadow-xs"
                >
                    <h3 class="text-sm font-semibold text-slate-900">
                        Break-Glass PII Audit Log (<code class="font-mono text-xs">FEAT-38</code>)
                    </h3>
                    <p class="mt-0.5 text-xs text-slate-600">
                        Records reveal &amp; copy justification, TTL (30s), and outcome.
                    </p>
                    <ul v-if="telemetry.pii_reveal_audits.length > 0" class="mt-3 space-y-2 text-xs">
                        <li
                            v-for="audit in telemetry.pii_reveal_audits"
                            :key="audit.id"
                            class="space-y-1 rounded-lg border border-slate-200 bg-slate-50/70 p-2.5"
                        >
                            <div class="flex flex-wrap items-center justify-between gap-1.5">
                                <span class="font-mono font-semibold text-slate-900">
                                    {{ audit.event_type }} · {{ audit.column_label ?? audit.column_key }}
                                </span>
                                <span
                                    class="rounded-full px-2 py-0.5 font-mono text-[10px] font-semibold ring-1 ring-inset"
                                    :class="getStatusBadgeClass(audit.outcome)"
                                >
                                    {{ audit.outcome }}
                                </span>
                            </div>
                            <p class="text-[11px] text-slate-600">
                                Actor: <code class="font-mono text-slate-800">{{ audit.actor_identifier ?? audit.actor_id }}</code>
                                · TTL: <strong class="font-mono">{{ audit.ttl_seconds }}s</strong>
                            </p>
                            <p v-if="audit.reason_note || audit.reason_code" class="text-[11px] text-slate-600">
                                <span v-if="audit.reason_code" class="font-mono font-semibold">{{ audit.reason_code }}</span>
                                <span v-if="audit.reason_note"> — {{ audit.reason_note }}</span>
                            </p>
                        </li>
                    </ul>
                    <p v-else class="mt-3 text-xs text-slate-500">No break-glass PII reveal events logged yet.</p>
                </article>
            </div>
        </section>

        <DataTable
            :initial="props.auditCollaborationTable"
            :transport="props.transport"
            @action="refreshTelemetry"
        />
    </section>
</template>

<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3'
import { shallowRef } from 'vue'
import {
    DataTable,
    type TableInitialPayload,
    type TableRow,
    type TableTransport,
} from '@tabula'
import DemoFeatureChecklist from '@/components/DemoFeatureChecklist.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import type { DemoApprovalTelemetry, TabulaCellRecord } from '@/types/demo'
import type { GovernanceApprovalsTableCells } from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type ApprovalsCells = TabulaCellRecord<GovernanceApprovalsTableCells>

const props = defineProps<{
    governanceApprovalsTable: TableInitialPayload<ApprovalsCells>
    approvalTelemetry: DemoApprovalTelemetry
    approvalsTransport?: TableTransport<TableRow<ApprovalsCells>> | undefined
}>()

const isRefreshing = shallowRef(false)

function refreshApprovals(): void {
    if (isRefreshing.value) {
        return
    }
    isRefreshing.value = true
    router.reload({
        only: ['approvalTelemetry'],
        onFinish: () => {
            isRefreshing.value = false
        },
    })
}
</script>

<template>
    <Head title="Multi-Stage Approvals — Tabula Showcase" />

    <section class="space-y-5">
        <header class="space-y-1">
            <h1 class="text-xl font-semibold tracking-tight text-slate-900">
                Multi-Stage Approvals (FEAT-03)
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                2-stage Maker-Checker approval workflows with SLA escalations, stage sign-off tracking, and resilient resubmission.
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.approvals" />

        <DataTable
            :initial="props.governanceApprovalsTable"
            :transport="props.approvalsTransport"
        />

        <details class="rounded-xl border border-slate-200 bg-white shadow-2xs">
            <summary class="cursor-pointer select-none px-4 py-3 text-sm font-semibold text-slate-900 hover:bg-slate-50/80 sm:px-5">
                Multi-Stage Approval Requests Trail ({{ props.approvalTelemetry.approval_requests.length }})
            </summary>

            <section
                data-testid="approval-requests-panel"
                class="space-y-3 border-t border-slate-200 p-4 text-xs sm:p-5"
            >
                <div class="flex items-center justify-between">
                    <span class="text-slate-600">Backed by <code class="font-mono">tabula_approval_requests</code></span>
                    <button
                        type="button"
                        data-testid="refresh-approval-telemetry-btn"
                        :disabled="isRefreshing"
                        class="rounded border border-slate-300 bg-white px-2.5 py-1 font-medium text-slate-700 hover:bg-slate-50"
                        @click="refreshApprovals"
                    >
                        {{ isRefreshing ? 'Refreshing…' : 'Refresh Trail' }}
                    </button>
                </div>

                <p v-if="props.approvalTelemetry.approval_requests.length === 0" class="text-slate-500">
                    No multi-stage approval requests seeded.
                </p>
                <div v-else class="overflow-x-auto rounded-lg border border-slate-200">
                    <table class="min-w-full divide-y divide-slate-200 text-left">
                        <thead class="bg-slate-50 text-[11px] font-semibold uppercase text-slate-600">
                            <tr>
                                <th class="px-3 py-2">Chain</th>
                                <th class="px-3 py-2">Subject</th>
                                <th class="px-3 py-2">Status &amp; Stage</th>
                                <th class="px-3 py-2">Submitted By</th>
                                <th class="px-3 py-2">Latest Decision</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 bg-white">
                            <tr v-for="req in props.approvalTelemetry.approval_requests" :key="req.id">
                                <td class="px-3 py-2 font-mono font-semibold text-indigo-800">{{ req.chain_key }}</td>
                                <td class="px-3 py-2 font-mono">{{ req.subject_type }}#{{ req.subject_id }}</td>
                                <td class="px-3 py-2">{{ req.status }} · {{ req.current_stage_key ?? 'complete' }}</td>
                                <td class="px-3 py-2">{{ req.submitted_by_label ?? 'System' }}</td>
                                <td class="px-3 py-2">{{ req.latest_decision ?? 'Pending' }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </details>
    </section>
</template>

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
    DemoAnalyticsSummary,
    DemoPersonaRole,
    DemoSharedPageProps,
    TabulaCellRecord,
} from '@/types/demo'
import type { AnalyticsAndIngestionOrdersTableCells } from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type AnalyticsCells = TabulaCellRecord<AnalyticsAndIngestionOrdersTableCells>

const props = defineProps<{
    analyticsTable: TableInitialPayload<AnalyticsCells>
    analyticsSummary: DemoAnalyticsSummary
    transport?: TableTransport<TableRow<AnalyticsCells>> | undefined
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

const canUploadAttachments = computed(
    () => personaRole.value === 'admin' || personaRole.value === 'manager',
)

function refreshAnalyticsSummary(): void {
    if (isRefreshing.value) {
        return
    }
    isRefreshing.value = true
    router.reload({
        only: ['analyticsSummary'],
        onFinish: () => {
            isRefreshing.value = false
        },
    })
}
</script>

<template>
    <Head title="Attachments &amp; Period Analytics — Tabula Showcase" />

    <section class="space-y-5">
        <header class="space-y-1">
            <h1 class="text-xl font-semibold tracking-tight text-slate-900">
                Inline Attachments &amp; Period Analytics
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                Inline JSON document attachments with private file upload/download/delete (FEAT-40) and Period-over-Period Comparison overlays, variance summaries, and sparklines (FEAT-41).
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.analytics" />

        <aside
            data-testid="analytics-persona-banner"
            class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-indigo-200/80 bg-indigo-50/60 px-4 py-2.5 text-xs text-slate-700"
        >
            <div>
                <span class="mr-1.5 rounded-full bg-white px-2 py-0.5 font-mono text-[11px] font-semibold text-indigo-800 ring-1 ring-inset ring-indigo-200">
                    {{ personaRole }}
                </span>
                <span>{{ canUploadAttachments ? 'Attachment Upload & Delete Enabled' : 'Read / Download Preview Scope' }}</span>
            </div>

            <button
                type="button"
                data-testid="refresh-analytics-summary-btn"
                :disabled="isRefreshing"
                class="rounded border border-slate-300 bg-white px-2.5 py-1 text-xs font-medium text-slate-700 hover:bg-slate-50"
                @click="refreshAnalyticsSummary"
            >
                {{ isRefreshing ? 'Refreshing…' : 'Refresh Stats' }}
            </button>
        </aside>

        <DataTable :initial="props.analyticsTable" :transport="props.transport" />

        <details class="rounded-xl border border-slate-200 bg-white shadow-2xs">
            <summary class="cursor-pointer select-none px-4 py-3 text-sm font-semibold text-slate-900 hover:bg-slate-50/80 sm:px-5">
                Attachment Inventory &amp; Period Comparison Guide
            </summary>

            <div data-testid="analytics-summary" class="grid grid-cols-1 gap-4 border-t border-slate-200 p-4 text-xs sm:p-5 lg:grid-cols-2">
                <section class="space-y-2 rounded-lg border border-slate-200 bg-slate-50/70 p-3.5">
                    <h2 class="font-semibold text-slate-900">Seeded Inline Document Inventory</h2>
                    <dl class="grid grid-cols-2 gap-3">
                        <div>
                            <dt class="text-slate-500">Orders with Documents</dt>
                            <dd data-testid="seeded-documents-orders-count" class="font-mono text-base font-semibold text-slate-900">
                                {{ props.analyticsSummary.seeded_documents_orders_count }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-slate-500">Attached Files Stored</dt>
                            <dd data-testid="seeded-documents-files-count" class="font-mono text-base font-semibold text-slate-900">
                                {{ props.analyticsSummary.seeded_documents_files_count }}
                            </dd>
                        </div>
                    </dl>
                </section>

                <section data-testid="period-comparison-guide-card" class="space-y-1.5 rounded-lg border border-slate-200 bg-slate-50/70 p-3.5">
                    <h2 class="font-semibold text-slate-900">Period-over-Period Comparison Overlay</h2>
                    <p class="text-slate-600">
                        Use the <strong>Compare Period</strong> control in the table toolbar to toggle Previous Period, MoM, QoQ, YoY, or Custom windows across totals, grouped rows, and 7-bucket sparklines.
                    </p>
                </section>
            </div>
        </details>
    </section>
</template>

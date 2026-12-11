<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3'
import { computed, onScopeDispose, shallowRef } from 'vue'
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
    DemoAnalyticsAndIngestionSummary,
    DemoPersonaRole,
    DemoSharedPageProps,
    TabulaCellRecord,
} from '@/types/demo'
import type { AnalyticsAndIngestionOrdersTableCells } from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type AnalyticsIngestionCells = TabulaCellRecord<AnalyticsAndIngestionOrdersTableCells>

const COPY_FEEDBACK_MS = 1800

const SAMPLE_ERP_CSV = [
    'ERP Order #,Account Name,Billing Email,Product Line,Fulfillment State,Unit Qty,Gross Cents,ISO Currency,Memo',
    'ORD-ERP-9001,Ada Lovelace,ada@analytical-engine.test,software,pending,3,45000,USD,Imported via ERP preset profile',
    'ORD-ERP-9002,Grace Hopper,grace@compiler-lab.test,electronics,processing,2,128500,EUR,Matched via ERP Orders Standard CSV',
].join('\n')

const EMPTY_SUMMARY: DemoAnalyticsAndIngestionSummary = {
    seeded_documents_orders_count: 0,
    seeded_documents_files_count: 0,
    mapping_profiles: [],
    ingestion_pipeline: {
        pipeline_key: 'analytics_orders_erp_dropin',
        driver: 'filesystem',
        disk: 'local',
        inbox: 'tabula/demo-ingestion/inbox',
        processed: 'tabula/demo-ingestion/processed',
        failed: 'tabula/demo-ingestion/failed',
        patterns: ['*.csv', '*.xlsx'],
        profile_id: 'preset:erp_orders_csv',
        command: 'php artisan tabula:run-import-ingestion --table=analytics_ingestion_orders --dry-run',
    },
}

const props = withDefaults(
    defineProps<{
        analyticsIngestionTable: TableInitialPayload<AnalyticsIngestionCells>
        analyticsSummary?: DemoAnalyticsAndIngestionSummary | undefined
        transport?: TableTransport<TableRow<AnalyticsIngestionCells>> | undefined
    }>(),
    {
        analyticsSummary: () => ({
            seeded_documents_orders_count: 0,
            seeded_documents_files_count: 0,
            mapping_profiles: [],
            ingestion_pipeline: {
                pipeline_key: 'analytics_orders_erp_dropin',
                driver: 'filesystem',
                disk: 'local',
                inbox: 'tabula/demo-ingestion/inbox',
                processed: 'tabula/demo-ingestion/processed',
                failed: 'tabula/demo-ingestion/failed',
                patterns: ['*.csv', '*.xlsx'],
                profile_id: 'preset:erp_orders_csv',
                command: 'php artisan tabula:run-import-ingestion --table=analytics_ingestion_orders --dry-run',
            },
        }),
    },
)

const page = typeof usePage === 'function' ? usePage<DemoSharedPageProps>() : undefined
const isRefreshing = shallowRef(false)
const copiedCsv = shallowRef(false)
const helperNotice = shallowRef<string | null>(null)
let csvCopyTimer: ReturnType<typeof setTimeout> | undefined

function clearCsvCopyTimer(): void {
    if (csvCopyTimer !== undefined) {
        clearTimeout(csvCopyTimer)
        csvCopyTimer = undefined
    }
}

onScopeDispose(() => {
    clearCsvCopyTimer()
})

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

const summary = computed<DemoAnalyticsAndIngestionSummary>(
    () => props.analyticsSummary ?? EMPTY_SUMMARY,
)

const personaGuidance = computed<string>(() => {
    switch (activePersonaRole.value) {
        case 'admin':
        case 'manager':
            return 'Admin/Manager: upload & delete inline Documents attachments, toggle Period-over-Period Comparisons & sparklines, manage/share Import Mapping Profiles, and run CSV/XLSX imports.'
        case 'viewer':
            return 'Viewer: preview & download seeded Documents, toggle Period-over-Period Comparisons, and inspect shared Import Mapping Profiles (switch to Manager or Admin to upload attachments or run imports).'
        case 'guest':
        default:
            return 'Guest: browse orders, preview/download Documents, and toggle Period-over-Period Comparison overlays. Switch to Viewer, Manager, or Admin to view profiles, upload attachments, or import ERP files.'
    }
})

function refreshSummary(): void {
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

async function copySampleCsv(): Promise<void> {
    helperNotice.value = null
    if (typeof navigator === 'undefined' || !navigator.clipboard?.writeText) {
        helperNotice.value = 'Clipboard API is unavailable in this environment.'
        return
    }

    try {
        await navigator.clipboard.writeText(SAMPLE_ERP_CSV)
        copiedCsv.value = true
        clearCsvCopyTimer()
        csvCopyTimer = setTimeout(() => {
            copiedCsv.value = false
            csvCopyTimer = undefined
        }, COPY_FEEDBACK_MS)
    } catch {
        helperNotice.value = 'Clipboard write permission was denied.'
    }
}

function downloadSampleCsv(): void {
    helperNotice.value = null
    if (
        typeof Blob === 'undefined' ||
        typeof URL === 'undefined' ||
        typeof URL.createObjectURL !== 'function' ||
        typeof document === 'undefined'
    ) {
        helperNotice.value = 'Blob download API is unavailable in this environment.'
        return
    }

    const blob = new Blob([SAMPLE_ERP_CSV], {
        type: 'text/csv;charset=utf-8',
    })
    const objectUrl = URL.createObjectURL(blob)

    try {
        const link = document.createElement('a')
        link.href = objectUrl
        link.download = 'tabula-erp-orders-sample.csv'
        document.body.appendChild(link)
        link.click()
        document.body.removeChild(link)
    } finally {
        if (typeof URL.revokeObjectURL === 'function') {
            URL.revokeObjectURL(objectUrl)
        }
    }
}
</script>

<template>
    <Head title="Analytics & Ingestion — Tabula Showcase" />

    <section class="space-y-6">
        <header class="space-y-1.5">
            <div class="flex flex-wrap items-center gap-2">
                <span
                    class="inline-flex items-center rounded-md bg-indigo-50 px-2 py-0.5 font-mono text-xs font-medium text-indigo-800 ring-1 ring-inset ring-indigo-200/80"
                >
                    DATA · FEAT-40 · FEAT-41 · FEAT-42
                </span>
                <span class="text-xs font-medium text-slate-600">
                    Inline Attachments · Period-over-Period Comparison &amp; Sparklines · Saved Import Profiles &amp; Ingestion Pipeline
                </span>
            </div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">
                Inline Attachments, Period Comparison &amp; Import Pipelines
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                Inspect JSON-backed <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">AttachmentColumn</code> thumbnails, preview/upload/delete controls, toolbar <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">PeriodComparisonConfig</code> overlays with 7-bucket sparklines, and <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">ImportMappingProfileConfig</code> + automated ingestion pipelines.
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.analyticsAndIngestion" />

        <!-- Persona Capability Strip -->
        <aside
            data-testid="analytics-ingestion-persona-banner"
            aria-label="Persona analytics and ingestion capabilities"
            class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-indigo-200/80 bg-indigo-50/70 px-4 py-3 text-xs text-slate-800 sm:px-5"
        >
            <div class="min-w-0 space-y-0.5">
                <p class="font-semibold text-indigo-950">
                    Active Persona: <span class="font-mono uppercase">{{ activePersonaRole }}</span>
                </p>
                <p class="text-slate-700">{{ personaGuidance }}</p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <span
                    class="shrink-0 rounded-full px-2.5 py-0.5 font-mono text-[11px] font-semibold ring-1 ring-inset"
                    :class="
                        canMutate
                            ? 'bg-emerald-50 text-emerald-800 ring-emerald-200'
                            : 'bg-white text-slate-700 ring-slate-200'
                    "
                >
                    {{ canMutate ? 'Upload, Profile & Import Enabled' : 'Read / Preview Scope' }}
                </span>
                <button
                    type="button"
                    data-testid="refresh-analytics-summary-btn"
                    :disabled="isRefreshing"
                    class="inline-flex min-h-8 items-center rounded-md border border-indigo-200 bg-white px-3 py-1 text-xs font-medium text-indigo-800 shadow-2xs transition-colors hover:bg-indigo-50 disabled:opacity-60"
                    @click="refreshSummary"
                >
                    {{ isRefreshing ? 'Refreshing…' : 'Refresh Summary' }}
                </button>
            </div>
        </aside>

        <!-- Compact Summary Cards & ERP CSV Sample -->
        <section
            data-testid="analytics-ingestion-summary"
            aria-label="Attachments, period comparison, and import pipeline summary"
            class="space-y-4"
        >
            <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
                <!-- FEAT-40: Seeded Document Attachments -->
                <article
                    data-testid="attachments-summary-card"
                    class="rounded-xl border border-slate-200 bg-white p-4 shadow-xs"
                >
                    <div class="flex items-center justify-between gap-2">
                        <span class="rounded bg-indigo-50 px-1.5 py-0.5 font-mono text-[10px] font-semibold text-indigo-800">
                            FEAT-40
                        </span>
                        <span class="font-mono text-[11px] text-slate-500">documents (JSON)</span>
                    </div>
                    <h2 class="mt-2 text-sm font-semibold text-slate-900">
                        Inline Row Document Attachments
                    </h2>
                    <dl class="mt-3 grid grid-cols-2 gap-2 text-xs">
                        <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2">
                            <dt class="text-[11px] text-slate-600">Orders w/ Docs</dt>
                            <dd
                                data-testid="seeded-documents-orders-count"
                                class="font-mono text-lg font-semibold text-slate-900"
                            >
                                {{ summary.seeded_documents_orders_count }}
                            </dd>
                        </div>
                        <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2">
                            <dt class="text-[11px] text-slate-600">Seeded Files</dt>
                            <dd
                                data-testid="seeded-documents-files-count"
                                class="font-mono text-lg font-semibold text-slate-900"
                            >
                                {{ summary.seeded_documents_files_count }}
                            </dd>
                        </div>
                    </dl>
                    <p class="mt-2.5 text-xs text-slate-600">
                        Click inline thumbnails in the <strong>Documents</strong> column to preview PDF/image/CSV files, download private storage objects, or upload/remove attachments (max 10 files, 5 MB each).
                    </p>
                </article>

                <!-- FEAT-41: Period Comparison Guide -->
                <article
                    data-testid="period-comparison-guide-card"
                    class="rounded-xl border border-slate-200 bg-white p-4 shadow-xs"
                >
                    <div class="flex items-center justify-between gap-2">
                        <span class="rounded bg-indigo-50 px-1.5 py-0.5 font-mono text-[10px] font-semibold text-indigo-800">
                            FEAT-41
                        </span>
                        <span class="font-mono text-[11px] text-slate-500">ordered_at</span>
                    </div>
                    <h2 class="mt-2 text-sm font-semibold text-slate-900">
                        Period-over-Period Comparison Overlay
                    </h2>
                    <p class="mt-1.5 text-xs text-slate-600">
                        Open the <strong>Compare</strong> control in the table toolbar and apply an <strong>Order Date</strong> filter (e.g. Last 30 Days or This Month) to compare <strong>Previous Period</strong>, <strong>MoM</strong>, <strong>QoQ</strong>, <strong>YoY</strong>, or <strong>Custom</strong> ranges.
                    </p>
                    <ul class="mt-2.5 space-y-1 text-[11px] text-slate-700">
                        <li>• Summary footer displays delta badges &amp; 7-bucket sparklines for Amount &amp; Items.</li>
                        <li>• Enable <strong>Group By</strong> (Status, Category, Currency, Order Month) for grouped delta subtotals.</li>
                    </ul>
                </article>

                <!-- FEAT-42: Saved Import Profiles & Ingestion Pipeline -->
                <article
                    data-testid="ingestion-pipeline-card"
                    class="rounded-xl border border-slate-200 bg-white p-4 shadow-xs"
                >
                    <div class="flex items-center justify-between gap-2">
                        <span class="rounded bg-indigo-50 px-1.5 py-0.5 font-mono text-[10px] font-semibold text-indigo-800">
                            FEAT-42
                        </span>
                        <span class="font-mono text-[11px] text-slate-500">
                            {{ summary.mapping_profiles.length }} profiles
                        </span>
                    </div>
                    <h2 class="mt-2 text-sm font-semibold text-slate-900">
                        Saved Import Profiles &amp; Ingestion Pipeline
                    </h2>
                    <ul v-if="summary.mapping_profiles.length > 0" class="mt-2 space-y-1.5 text-xs">
                        <li
                            v-for="profile in summary.mapping_profiles"
                            :key="profile.id"
                            class="rounded-lg border border-slate-200 bg-slate-50/70 px-2.5 py-1.5"
                        >
                            <div class="flex flex-wrap items-center justify-between gap-1">
                                <span class="font-semibold text-slate-900">{{ profile.name }}</span>
                                <span class="rounded bg-indigo-50 px-1.5 py-0.5 font-mono text-[10px] font-semibold text-indigo-800">
                                    {{ profile.match_mode }} · {{ profile.visibility }}
                                    <template v-if="profile.is_default"> · default</template>
                                </span>
                            </div>
                            <p v-if="profile.description" class="mt-0.5 text-[11px] text-slate-600">
                                {{ profile.description }}
                            </p>
                        </li>
                    </ul>
                    <p v-else class="mt-2 text-xs text-slate-600">
                        Preset profile <code class="font-mono text-slate-800">{{ summary.ingestion_pipeline.profile_id ?? 'preset:erp_orders_csv' }}</code> auto-matches ERP export headers in <strong>Import</strong>.
                    </p>
                    <div class="mt-2.5 space-y-1 rounded-lg border border-slate-200 bg-slate-50 px-2.5 py-2 text-[11px] text-slate-700">
                        <p>
                            Pipeline: <code class="font-mono font-semibold text-slate-900">{{ summary.ingestion_pipeline.pipeline_key }}</code>
                            ({{ summary.ingestion_pipeline.driver }}/{{ summary.ingestion_pipeline.disk }})
                        </p>
                        <p class="truncate">
                            Inbox: <code class="font-mono text-slate-800">{{ summary.ingestion_pipeline.inbox }}</code>
                            ({{ summary.ingestion_pipeline.patterns.join(', ') }})
                        </p>
                        <code class="block overflow-x-auto rounded bg-slate-900 px-2 py-1 font-mono text-[10px] text-emerald-300">
                            {{ summary.ingestion_pipeline.command }}
                        </code>
                    </div>
                </article>
            </div>

            <!-- Sample ERP CSV Copy/Download Card -->
            <article
                data-testid="analytics-erp-sample-card"
                aria-label="Sample ERP CSV for Import Mapping Profiles"
                class="flex flex-col justify-between gap-3 rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:p-5"
            >
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="space-y-1">
                        <h2 class="text-sm font-semibold text-slate-900">
                            Sample ERP Orders CSV (<code class="font-mono text-xs">preset:erp_orders_csv</code>)
                        </h2>
                        <p class="text-xs text-slate-600">
                            Copy or download this ERP export sample and upload it via <strong>Import</strong> to test auto-matched mapping profiles, trim/uppercase transforms, and upsert-by-order-number previews.
                        </p>
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        <button
                            type="button"
                            data-testid="copy-erp-sample-csv"
                            class="inline-flex min-h-8 items-center rounded-md border px-2.5 py-1 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-indigo-600"
                            :class="
                                copiedCsv
                                    ? 'border-emerald-200 bg-emerald-50 text-emerald-800'
                                    : 'border-slate-300 bg-white text-slate-700 hover:bg-slate-50 hover:text-slate-950'
                            "
                            @click="copySampleCsv"
                        >
                            {{ copiedCsv ? 'Copied CSV' : 'Copy CSV' }}
                        </button>
                        <button
                            type="button"
                            data-testid="download-erp-sample-csv"
                            class="inline-flex min-h-8 items-center rounded-md border border-indigo-200 bg-indigo-50 px-2.5 py-1 text-xs font-medium text-indigo-800 transition-colors hover:bg-indigo-100 focus-visible:outline-2 focus-visible:outline-indigo-600"
                            @click="downloadSampleCsv"
                        >
                            Download CSV
                        </button>
                    </div>
                </div>

                <pre
                    data-testid="analytics-erp-sample-csv"
                    class="overflow-x-auto rounded-lg border border-slate-200 bg-slate-50 px-3 py-2.5 font-mono text-[11px] leading-relaxed text-slate-800"
                >{{ SAMPLE_ERP_CSV }}</pre>
            </article>

            <p
                v-if="helperNotice"
                data-testid="analytics-helper-notice"
                role="status"
                aria-live="polite"
                class="rounded-lg border border-amber-200 bg-amber-50 px-3.5 py-2 text-xs font-medium text-amber-900"
            >
                {{ helperNotice }}
            </p>
        </section>

        <DataTable :initial="props.analyticsIngestionTable" :transport="props.transport" />
    </section>
</template>

<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3'
import { VUE_QUERY_CLIENT, useQueryClient, type QueryClient } from '@tanstack/vue-query'
import {
    DataTable,
    type TableInitialPayload,
    type TableRow,
    type TableTransport,
} from '@tabula'
import { computed, inject, onScopeDispose, shallowRef, useTemplateRef } from 'vue'
import DemoFeatureChecklist from '@/components/DemoFeatureChecklist.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import type {
    DemoImportExportSummary,
    DemoPersonaRole,
    DemoSharedPageProps,
    TabulaCellRecord,
} from '@/types/demo'
import type {
    ImportExportOrdersTableCells,
    RelationshipsXlsxModesTableCells,
} from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type ImportExportCells = TabulaCellRecord<ImportExportOrdersTableCells>
type XlsxModesCells = TabulaCellRecord<RelationshipsXlsxModesTableCells>
type ImportExportTabKey = 'orders' | 'xlsxModes'
type ExportModeOption = 'auto' | 'queued'

const IMPORT_EXPORT_TABS: ReadonlyArray<{ key: ImportExportTabKey; label: string }> = [
    { key: 'orders', label: 'Orders CSV/XLSX Import & Export' },
    { key: 'xlsxModes', label: 'XLSX Multi-Select (FEAT-11)' },
]

const SAMPLE_ERP_CSV = [
    'ERP Order #,Account Name,Billing Email,Team Name,Order Status,Category Key,Currency Code,Grand Total USD,Qty',
    'ORD-ERP-9001,Ada Lovelace,ada@analytical.test,Core Platform,processing,software,USD,499.00,2',
    'ORD-ERP-9002,Alan Turing,alan@bletchley.test,Growth Ops,completed,electronics,USD,1250.50,4',
].join('\n')

const props = defineProps<{
    importExportTable: TableInitialPayload<ImportExportCells>
    relationshipsXlsxModesTable: TableInitialPayload<XlsxModesCells>
    importSummary: DemoImportExportSummary
    transport?: TableTransport<TableRow<ImportExportCells>> | undefined
    xlsxModesTransport?: TableTransport<TableRow<XlsxModesCells>> | undefined
}>()

const page = usePage<DemoSharedPageProps>()
const queryClient: QueryClient | null =
    inject<QueryClient | null>(VUE_QUERY_CLIENT, null) !== null ? useQueryClient() : null

const tablistRef = useTemplateRef<HTMLElement>('tablistEl')
const activeTab = shallowRef<ImportExportTabKey>('orders')
const isSwitchingMode = shallowRef(false)
const copiedCsv = shallowRef(false)
const helperNotice = shallowRef<string | null>(null)
let copyResetTimer: ReturnType<typeof setTimeout> | undefined

onScopeDispose(() => {
    if (copyResetTimer !== undefined) {
        clearTimeout(copyResetTimer)
        copyResetTimer = undefined
    }
})

function readQueryParam(name: string): string | null {
    if (typeof window === 'undefined') {
        return null
    }
    return new URLSearchParams(window.location.search).get(name)
}

const personaRole = computed<DemoPersonaRole>(() => {
    const role = page.props?.demoPersona?.role
    if (role === 'admin' || role === 'manager' || role === 'viewer' || role === 'guest') {
        return role
    }
    return 'guest'
})

const canImport = computed(
    () =>
        props.importExportTable.schema.imports !== null &&
        (props.importExportTable.schema.capabilities.imports === true ||
            personaRole.value === 'admin' ||
            personaRole.value === 'manager'),
)

const activeExportMode = computed<ExportModeOption>(() => {
    return readQueryParam('export_mode') === 'queued' ? 'queued' : 'auto'
})

const xlsxTemplateUrl = computed<string | null>(() => {
    if (activeTab.value === 'orders') {
        return props.importExportTable.endpoints.import_template ?? null
    }
    return props.relationshipsXlsxModesTable.endpoints.import_template ?? null
})

function switchExportMode(exportMode: ExportModeOption): void {
    if (isSwitchingMode.value || activeExportMode.value === exportMode) {
        return
    }

    queryClient?.removeQueries({
        queryKey: [props.importExportTable.endpoints.get],
    })

    isSwitchingMode.value = true
    router.get(
        '/demo/import-export',
        { export_mode: exportMode },
        {
            preserveScroll: true,
            onFinish: () => {
                isSwitchingMode.value = false
            },
        },
    )
}

async function copyErpSampleCsv(): Promise<void> {
    if (typeof navigator === 'undefined' || !navigator.clipboard?.writeText) {
        helperNotice.value = 'Clipboard API is unavailable in this browser; copy from the preview box below.'
        return
    }

    try {
        await navigator.clipboard.writeText(SAMPLE_ERP_CSV)
        copiedCsv.value = true
        helperNotice.value = null
        if (copyResetTimer !== undefined) {
            clearTimeout(copyResetTimer)
        }
        copyResetTimer = setTimeout(() => {
            copiedCsv.value = false
            copyResetTimer = undefined
        }, 1800)
    } catch {
        helperNotice.value = 'Clipboard write failed.'
    }
}

function downloadErpSampleCsv(): void {
    if (typeof document === 'undefined' || typeof URL.createObjectURL !== 'function') {
        return
    }
    const blob = new Blob([SAMPLE_ERP_CSV], { type: 'text/csv;charset=utf-8;' })
    const url = URL.createObjectURL(blob)
    const link = document.createElement('a')
    link.href = url
    link.setAttribute('download', 'erp-orders-sample.csv')
    document.body.appendChild(link)
    link.click()
    document.body.removeChild(link)
    URL.revokeObjectURL(url)
}

function focusTabByIndex(index: number): void {
    const target = IMPORT_EXPORT_TABS[index]
    if (!target) {
        return
    }
    activeTab.value = target.key
    const btn = tablistRef.value?.querySelector<HTMLButtonElement>(
        `button[data-import-export-tab="${target.key}"]`,
    )
    btn?.focus()
}

function onTabKeydown(event: KeyboardEvent, index: number): void {
    const count = IMPORT_EXPORT_TABS.length
    if (event.key === 'ArrowRight' || event.key === 'ArrowDown') {
        event.preventDefault()
        focusTabByIndex((index + 1) % count)
        return
    }
    if (event.key === 'ArrowLeft' || event.key === 'ArrowUp') {
        event.preventDefault()
        focusTabByIndex((index - 1 + count) % count)
        return
    }
    if (event.key === 'Home') {
        event.preventDefault()
        focusTabByIndex(0)
        return
    }
    if (event.key === 'End') {
        event.preventDefault()
        focusTabByIndex(count - 1)
    }
}

function getTabClasses(active: boolean): string {
    const base =
        'inline-flex min-h-8 items-center justify-center rounded-md px-3 py-1 text-xs font-medium transition-colors'
    return active
        ? `${base} bg-indigo-600 text-white shadow-2xs`
        : `${base} bg-transparent text-slate-700 hover:bg-white hover:text-slate-950`
}
</script>

<template>
    <Head title="CSV &amp; XLSX Import / Export — Tabula Showcase" />

    <section class="space-y-5">
        <header class="space-y-1">
            <h1 class="text-xl font-semibold tracking-tight text-slate-900">
                CSV &amp; XLSX Import / Export
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                Streamed vs queued CSV/XLSX exports with <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">XlsxLookupSheet</code>s, FEAT-11 multi-select layouts, team-scoped imports, saved mapping profiles, and automated disk ingestion (FEAT-42).
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.importExport" />

        <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-4 py-2.5 shadow-2xs">
            <div class="flex flex-wrap items-center gap-3">
                <div
                    ref="tablistEl"
                    role="tablist"
                    aria-label="Import and Export tables"
                    class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-0.5"
                >
                    <button
                        v-for="(tab, index) in IMPORT_EXPORT_TABS"
                        :id="`import-export-tab-${tab.key}`"
                        :key="tab.key"
                        type="button"
                        role="tab"
                        :data-import-export-tab="tab.key"
                        :aria-selected="activeTab === tab.key"
                        :aria-controls="`import-export-panel-${tab.key}`"
                        :tabindex="activeTab === tab.key ? 0 : -1"
                        :class="getTabClasses(activeTab === tab.key)"
                        @click="activeTab = tab.key"
                        @keydown="onTabKeydown($event, index)"
                    >
                        {{ tab.label }}
                    </button>
                </div>

                <div
                    v-if="activeTab === 'orders'"
                    role="group"
                    aria-label="Export execution mode"
                    class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-0.5"
                >
                    <button
                        type="button"
                        data-export-mode="auto"
                        :aria-pressed="activeExportMode === 'auto'"
                        :disabled="isSwitchingMode"
                        :class="getTabClasses(activeExportMode === 'auto')"
                        @click="switchExportMode('auto')"
                    >
                        Auto Stream
                    </button>
                    <button
                        type="button"
                        data-export-mode="queued"
                        :aria-pressed="activeExportMode === 'queued'"
                        :disabled="isSwitchingMode"
                        :class="getTabClasses(activeExportMode === 'queued')"
                        @click="switchExportMode('queued')"
                    >
                        Queued Job
                    </button>
                </div>
            </div>

            <div class="flex items-center gap-2">
                <a
                    v-if="canImport && xlsxTemplateUrl !== null"
                    :href="xlsxTemplateUrl"
                    data-testid="xlsx-import-template-link"
                    class="inline-flex min-h-8 items-center rounded-md border border-indigo-200 bg-indigo-50 px-2.5 py-1 text-xs font-semibold text-indigo-800 hover:bg-indigo-100"
                >
                    Download XLSX Import Template
                </a>
                <span
                    v-else
                    data-testid="xlsx-import-template-readonly"
                    class="rounded-full bg-slate-100 px-2.5 py-1 text-xs font-medium text-slate-600"
                >
                    Read-only ({{ personaRole }}): switch to Manager/Admin to import
                </span>
            </div>
        </div>

        <div
            :id="`import-export-panel-${activeTab}`"
            role="tabpanel"
            :aria-labelledby="`import-export-tab-${activeTab}`"
        >
            <DataTable
                v-if="activeTab === 'orders'"
                key="import-export-orders"
                :initial="props.importExportTable"
                :transport="props.transport"
            />

            <div v-else class="space-y-4">
                <DataTable
                    key="xlsx-modes"
                    :initial="props.relationshipsXlsxModesTable"
                    :transport="props.xlsxModesTransport"
                />

                <section
                    data-testid="xlsx-modes-explainer"
                    aria-label="XLSX multi-select worksheet layouts"
                    class="grid grid-cols-1 gap-3 md:grid-cols-3"
                >
                    <article class="rounded-xl border border-slate-200 bg-white p-3.5 text-xs shadow-2xs">
                        <h3 class="font-semibold text-slate-900">XlsxMultiSelectMode::Slots</h3>
                        <p class="mt-1 text-slate-600">Fixed numbered columns (Order Tags [1..5]) enabling clean flat spreadsheet filters.</p>
                    </article>
                    <article class="rounded-xl border border-slate-200 bg-white p-3.5 text-xs shadow-2xs">
                        <h3 class="font-semibold text-slate-900">XlsxMultiSelectMode::ChildSheet</h3>
                        <p class="mt-1 text-slate-600">Normalized child worksheets (<code class="font-mono">Rel_OrderTags</code>) linked by Order ID for round-trip import.</p>
                    </article>
                    <article class="rounded-xl border border-slate-200 bg-white p-3.5 text-xs shadow-2xs">
                        <h3 class="font-semibold text-slate-900">XlsxMultiSelectMode::Matrix</h3>
                        <p class="mt-1 text-slate-600">Boolean pivot columns (<code class="font-mono">Matrix_Tags</code>) with Ref_* lookup dropdown validation.</p>
                    </article>
                </section>
            </div>
        </div>

        <details class="rounded-xl border border-slate-200 bg-white shadow-2xs">
            <summary class="cursor-pointer select-none px-4 py-3 text-sm font-semibold text-slate-900 hover:bg-slate-50/80 sm:px-5">
                Import Mapping Profiles, ERP Sample CSV &amp; Automated Ingestion Pipeline (FEAT-42)
            </summary>

            <div class="space-y-4 border-t border-slate-200 p-4 sm:p-5">
                <p
                    v-if="helperNotice"
                    data-testid="import-helper-notice"
                    role="status"
                    class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900"
                >
                    {{ helperNotice }}
                </p>

                <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
                    <section
                        data-testid="ingestion-pipeline-card"
                        aria-label="Saved import profiles and disk ingestion"
                        class="space-y-3 rounded-lg border border-slate-200 bg-slate-50/70 p-4 text-xs"
                    >
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <h3 class="font-semibold text-slate-900">Saved Mapping Profiles</h3>
                            <span class="rounded bg-indigo-50 px-2 py-0.5 font-mono text-[11px] font-semibold text-indigo-800">
                                {{ props.importSummary.mapping_profiles.length }} seeded
                            </span>
                        </div>

                        <ul class="space-y-2">
                            <li
                                v-for="profile in props.importSummary.mapping_profiles"
                                :key="profile.id"
                                class="rounded border border-slate-200 bg-white p-2.5"
                            >
                                <div class="flex items-center justify-between gap-2">
                                    <span class="font-semibold text-slate-900">{{ profile.name }}</span>
                                    <span class="font-mono text-[11px] text-slate-500">
                                        {{ profile.visibility }} · {{ profile.match_mode }}
                                    </span>
                                </div>
                                <p v-if="profile.description" class="mt-0.5 text-slate-600">
                                    {{ profile.description }}
                                </p>
                            </li>
                        </ul>

                        <div class="space-y-1 border-t border-slate-200 pt-2.5">
                            <div class="font-semibold text-slate-900">
                                Pipeline: <code class="font-mono">{{ props.importSummary.ingestion_pipeline.pipeline_key }}</code>
                            </div>
                            <p class="font-mono text-[11px] text-slate-700">
                                Inbox: {{ props.importSummary.ingestion_pipeline.inbox }} ({{ props.importSummary.ingestion_pipeline.patterns.join(', ') }})
                            </p>
                            <code class="block overflow-x-auto rounded bg-slate-950 px-2.5 py-2 font-mono text-[11px] text-slate-100">
                                {{ props.importSummary.ingestion_pipeline.command }}
                            </code>
                        </div>
                    </section>

                    <section class="space-y-2 rounded-lg border border-slate-200 bg-slate-50/70 p-4 text-xs">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <h3 class="font-semibold text-slate-900">Sample ERP CSV (Test Mapping Preset)</h3>
                            <div class="flex items-center gap-2">
                                <button
                                    type="button"
                                    data-testid="copy-erp-sample-csv"
                                    class="rounded border border-slate-300 bg-white px-2.5 py-1 text-xs font-medium text-slate-700 hover:bg-slate-50"
                                    @click="copyErpSampleCsv"
                                >
                                    {{ copiedCsv ? 'Copied CSV' : 'Copy CSV' }}
                                </button>
                                <button
                                    type="button"
                                    data-testid="download-erp-sample-csv"
                                    class="rounded border border-indigo-200 bg-indigo-50 px-2.5 py-1 text-xs font-medium text-indigo-800 hover:bg-indigo-100"
                                    @click="downloadErpSampleCsv"
                                >
                                    Download CSV
                                </button>
                            </div>
                        </div>
                        <pre class="overflow-x-auto rounded border border-slate-200 bg-white p-3 font-mono text-[11px] leading-relaxed text-slate-800">{{ SAMPLE_ERP_CSV }}</pre>
                    </section>
                </div>
            </div>
        </details>
    </section>
</template>

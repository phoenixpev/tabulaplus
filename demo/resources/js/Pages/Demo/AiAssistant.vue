<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3'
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
import type { DemoAiTokenUsageSummary, TabulaCellRecord } from '@/types/demo'
import type { AiAssistantShowcaseTableCells } from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type AiCells = TabulaCellRecord<AiAssistantShowcaseTableCells>

const FALLBACK_EXAMPLE_PROMPTS = [
    'Show high-value processing software orders above $500 sorted by amount descending',
    'Group pending electronics orders by category and highlight orders over $1,000',
    'Hide customer email and show a clean operations summary for VIP orders',
] as const

const SAMPLE_MISMATCHED_CSV = [
    'ord_num,cust_name,cust_email,cat,state,qty,amt_cents,curr,notes',
    'ORD-AI-9101,Ada Lovelace,ada@analytical-engine.test,software,pending,3,45000,USD,Priority AI import test order',
    'ORD-AI-9102,Grace Hopper,grace@compiler-lab.test,electronics,processing,2,128500,EUR,Matched via AI Import Assist',
].join('\n')

const props = defineProps<{
    aiAssistantTable: TableInitialPayload<AiCells>
    aiTokenUsageSummary?: DemoAiTokenUsageSummary | undefined
    transport?: TableTransport<TableRow<AiCells>> | undefined
}>()

const copiedPromptIndex = shallowRef<number | null>(null)
const copiedCsv = shallowRef(false)
const helperNotice = shallowRef<string | null>(null)

let copyResetTimer: ReturnType<typeof setTimeout> | undefined
onScopeDispose(() => {
    if (copyResetTimer !== undefined) {
        clearTimeout(copyResetTimer)
        copyResetTimer = undefined
    }
})

const examplePrompts = computed<readonly string[]>(() => {
    const configured = props.aiAssistantTable.schema.ai?.example_prompts ?? []
    return configured.length > 0 ? configured : FALLBACK_EXAMPLE_PROMPTS
})

function scheduleCopyReset(callback: () => void): void {
    if (copyResetTimer !== undefined) {
        clearTimeout(copyResetTimer)
    }
    copyResetTimer = setTimeout(() => {
        callback()
        copyResetTimer = undefined
    }, 1800)
}

async function copyPrompt(prompt: string, index: number): Promise<void> {
    if (typeof navigator === 'undefined' || !navigator.clipboard?.writeText) {
        helperNotice.value = 'Clipboard API unavailable in this environment.'
        return
    }
    try {
        await navigator.clipboard.writeText(prompt)
        copiedPromptIndex.value = index
        helperNotice.value = null
        scheduleCopyReset(() => {
            copiedPromptIndex.value = null
        })
    } catch {
        helperNotice.value = 'Clipboard write failed.'
    }
}

async function copySampleCsv(): Promise<void> {
    if (typeof navigator === 'undefined' || !navigator.clipboard?.writeText) {
        helperNotice.value = 'Clipboard API unavailable in this environment.'
        return
    }
    try {
        await navigator.clipboard.writeText(SAMPLE_MISMATCHED_CSV)
        copiedCsv.value = true
        helperNotice.value = null
        scheduleCopyReset(() => {
            copiedCsv.value = false
        })
    } catch {
        helperNotice.value = 'Clipboard write failed.'
    }
}

function downloadSampleCsv(): void {
    if (typeof document === 'undefined' || typeof URL.createObjectURL !== 'function') {
        return
    }
    helperNotice.value = null
    const blob = new Blob([SAMPLE_MISMATCHED_CSV], { type: 'text/csv;charset=utf-8;' })
    const url = URL.createObjectURL(blob)
    const link = document.createElement('a')
    link.href = url
    link.setAttribute('download', 'mismatched-orders-ai-sample.csv')
    document.body.appendChild(link)
    link.click()
    document.body.removeChild(link)
    URL.revokeObjectURL(url)
}
</script>

<template>
    <Head title="AI Assistant — Tabula Showcase" />

    <section class="space-y-5">
        <header class="space-y-1">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h1 class="text-xl font-semibold tracking-tight text-slate-900">
                    AI Assistant
                </h1>
                <Link
                    href="/demo/ai-observability"
                    class="inline-flex min-h-7 items-center rounded-md border border-indigo-200 bg-indigo-50 px-2.5 py-0.5 text-xs font-medium text-indigo-800 hover:bg-indigo-100"
                >
                    View Token Budgets &amp; Capabilities &rarr;
                </Link>
            </div>
            <p class="max-w-3xl text-sm text-slate-600">
                Schema-only Ask AI natural language queries, multi-turn refinement, batch/action proposals, what-if simulation, diagnostics, and AI command palette.
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.aiAssistant" />

        <DataTable :initial="props.aiAssistantTable" :transport="props.transport" />

        <details class="rounded-xl border border-slate-200 bg-white shadow-2xs">
            <summary class="cursor-pointer select-none px-4 py-3 text-sm font-semibold text-slate-900 hover:bg-slate-50/80 sm:px-5">
                Example Prompts &amp; Mismatched CSV Import Sample
            </summary>

            <div class="space-y-4 border-t border-slate-200 p-4 sm:p-5">
                <p
                    v-if="helperNotice"
                    data-testid="ai-helper-notice"
                    role="status"
                    aria-live="polite"
                    class="rounded-lg border border-amber-200 bg-amber-50 px-3.5 py-2 text-xs font-medium text-amber-900"
                >
                    {{ helperNotice }}
                </p>

                <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
                    <section data-testid="ai-example-prompts" class="space-y-2.5 rounded-lg border border-slate-200 bg-slate-50/70 p-4">
                        <h2 class="text-sm font-semibold text-slate-900">Example Natural-Language Prompts</h2>
                        <ul class="space-y-2">
                            <li
                                v-for="(prompt, index) in examplePrompts"
                                :key="prompt"
                                class="flex items-center justify-between gap-2 rounded border border-slate-200 bg-white px-3 py-2 text-xs"
                            >
                                <span class="min-w-0 flex-1 text-slate-800">{{ prompt }}</span>
                                <button
                                    type="button"
                                    :data-testid="`copy-example-prompt-${index}`"
                                    class="shrink-0 rounded border border-slate-300 bg-white px-2.5 py-1 text-xs font-medium text-slate-700 hover:bg-slate-50"
                                    @click="copyPrompt(prompt, index)"
                                >
                                    {{ copiedPromptIndex === index ? 'Copied' : 'Copy' }}
                                </button>
                            </li>
                        </ul>
                    </section>

                    <section data-testid="ai-import-sample-card" class="space-y-2.5 rounded-lg border border-slate-200 bg-slate-50/70 p-4">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <h2 class="text-sm font-semibold text-slate-900">Mismatched CSV Sample (AI Import Assist)</h2>
                            <div class="flex items-center gap-2">
                                <button
                                    type="button"
                                    data-testid="copy-sample-csv"
                                    class="rounded border border-slate-300 bg-white px-2.5 py-1 text-xs font-medium text-slate-700 hover:bg-slate-50"
                                    @click="copySampleCsv"
                                >
                                    {{ copiedCsv ? 'Copied CSV' : 'Copy CSV' }}
                                </button>
                                <button
                                    type="button"
                                    data-testid="download-sample-csv"
                                    class="rounded border border-indigo-200 bg-indigo-50 px-2.5 py-1 text-xs font-medium text-indigo-800 hover:bg-indigo-100"
                                    @click="downloadSampleCsv"
                                >
                                    Download CSV
                                </button>
                            </div>
                        </div>
                        <pre
                            data-testid="ai-import-sample-csv"
                            class="overflow-x-auto rounded border border-slate-200 bg-white p-3 font-mono text-[11px] leading-relaxed text-slate-800"
                        >{{ SAMPLE_MISMATCHED_CSV }}</pre>
                    </section>
                </div>
            </div>
        </details>
    </section>
</template>

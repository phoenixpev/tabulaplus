<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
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
import type { TabulaCellRecord } from '@/types/demo'
import type { AiAssistantShowcaseTableCells } from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type AiAssistantCells = TabulaCellRecord<AiAssistantShowcaseTableCells>

const COPY_FEEDBACK_MS = 1800

const FALLBACK_EXAMPLE_PROMPTS: readonly string[] = [
    'Show pending USD orders over $500 sorted by amount descending',
    'Completed software orders from last 30 days grouped by currency',
    'Cancelled orders in EUR sorted by order date newest first',
    'Group all orders by status and sort by amount descending',
]

const SAMPLE_MISMATCHED_CSV = [
    'ord_num,cust_name,cust_email,cat,state,qty,amt_cents,curr,notes',
    'ORD-AI-9101,Ada Lovelace,ada@analytical-engine.test,software,pending,3,45000,USD,Priority AI import test order',
    'ORD-AI-9102,Grace Hopper,grace@compiler-lab.test,electronics,processing,2,128500,EUR,Matched via AI Import Assist',
].join('\n')

const props = defineProps<{
    aiAssistantTable: TableInitialPayload<AiAssistantCells>
    transport?: TableTransport<TableRow<AiAssistantCells>> | undefined
}>()

const copiedPromptIndex = shallowRef<number | null>(null)
const copiedCsv = shallowRef(false)
const helperNotice = shallowRef<string | null>(null)

let promptCopyTimer: ReturnType<typeof setTimeout> | undefined
let csvCopyTimer: ReturnType<typeof setTimeout> | undefined

function clearTimer(timer: ReturnType<typeof setTimeout> | undefined): undefined {
    if (timer !== undefined) {
        clearTimeout(timer)
    }
    return undefined
}

onScopeDispose(() => {
    promptCopyTimer = clearTimer(promptCopyTimer)
    csvCopyTimer = clearTimer(csvCopyTimer)
})

const examplePrompts = computed<readonly string[]>(() => {
    const configured = props.aiAssistantTable.schema.ai?.example_prompts ?? []
    return configured.length > 0 ? configured : FALLBACK_EXAMPLE_PROMPTS
})

async function writeClipboardText(text: string, onSuccess: () => void): Promise<void> {
    helperNotice.value = null
    if (typeof navigator === 'undefined' || !navigator.clipboard?.writeText) {
        helperNotice.value = 'Clipboard API is unavailable in this environment.'
        return
    }

    try {
        await navigator.clipboard.writeText(text)
        onSuccess()
    } catch {
        helperNotice.value = 'Clipboard write permission was denied.'
    }
}

async function copyPrompt(prompt: string, index: number): Promise<void> {
    await writeClipboardText(prompt, () => {
        copiedPromptIndex.value = index
        promptCopyTimer = clearTimer(promptCopyTimer)
        promptCopyTimer = setTimeout(() => {
            copiedPromptIndex.value = null
            promptCopyTimer = undefined
        }, COPY_FEEDBACK_MS)
    })
}

async function copySampleCsv(): Promise<void> {
    await writeClipboardText(SAMPLE_MISMATCHED_CSV, () => {
        copiedCsv.value = true
        csvCopyTimer = clearTimer(csvCopyTimer)
        csvCopyTimer = setTimeout(() => {
            copiedCsv.value = false
            csvCopyTimer = undefined
        }, COPY_FEEDBACK_MS)
    })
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

    const blob = new Blob([SAMPLE_MISMATCHED_CSV], {
        type: 'text/csv;charset=utf-8',
    })
    const objectUrl = URL.createObjectURL(blob)

    try {
        const link = document.createElement('a')
        link.href = objectUrl
        link.download = 'tabula-ai-import-sample.csv'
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
    <Head title="AI Assistant — Tabula Showcase" />

    <section class="space-y-6">
        <header class="space-y-1.5">
            <div class="flex flex-wrap items-center gap-2">
                <span
                    class="inline-flex items-center rounded-md bg-indigo-50 px-2 py-0.5 font-mono text-xs font-medium text-indigo-800 ring-1 ring-inset ring-indigo-200/80"
                >
                    FEAT-09 · AI Assistant
                </span>
                <span class="text-xs font-medium text-slate-600">
                    NL Query · Executive Summary · AI Import Assist · Cmd/Ctrl+K Palette · PII Stripping
                </span>
            </div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">
                AI Assistant Showcase
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                Explore Tabula&apos;s built-in AI tools powered by the configured <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">gemini</code> driver: click <strong>Ask AI</strong> in the toolbar for natural-language filter/sort proposals, open <strong>Summarize</strong> for an aggregates-only executive summary drawer, press <kbd class="rounded border border-slate-300 bg-slate-100 px-1.5 py-0.5 font-mono text-[11px] text-slate-800">⌘K</kbd> / <kbd class="rounded border border-slate-300 bg-slate-100 px-1.5 py-0.5 font-mono text-[11px] text-slate-800">Ctrl+K</kbd> to run AI prompts from the Command Palette, or open <strong>Import</strong> to test <strong>Suggest mappings with AI</strong>. The <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">tax_id</code> column stays masked in cells (revealable for 15s by Admin or Manager) and is stripped from all AI schemas, summaries, and charts.
            </p>
        </header>

        <DemoFeatureChecklist
            title="AI Assistant Feature Coverage"
            :groups="DEMO_PAGE_FEATURES.aiAssistant"
        />

        <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
            <section
                data-testid="ai-example-prompts"
                aria-label="Example natural-language prompts"
                class="flex flex-col justify-between gap-3 rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:p-5"
            >
                <div class="space-y-1">
                    <h2 class="text-sm font-semibold text-slate-900">
                        Example Natural-Language Prompts
                    </h2>
                    <p class="text-xs text-slate-600">
                        Copy a prompt below to paste into <strong>Ask AI</strong> or the <kbd class="rounded border border-slate-200 bg-slate-50 px-1 py-0.5 font-mono text-[11px] text-slate-800">⌘K</kbd> Command Palette, or click any built-in example chip directly inside the Ask AI bar.
                    </p>
                </div>

                <ul class="space-y-2">
                    <li
                        v-for="(prompt, index) in examplePrompts"
                        :key="prompt"
                        class="flex items-center justify-between gap-3 rounded-lg border border-slate-200/80 bg-slate-50/70 px-3 py-2"
                    >
                        <span class="min-w-0 flex-1 text-xs leading-snug text-slate-800">
                            {{ prompt }}
                        </span>
                        <button
                            type="button"
                            :data-testid="`copy-example-prompt-${index}`"
                            :aria-label="`Copy prompt: ${prompt}`"
                            class="inline-flex min-h-8 shrink-0 items-center rounded-md border px-2.5 py-1 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-indigo-600"
                            :class="
                                copiedPromptIndex === index
                                    ? 'border-emerald-200 bg-emerald-50 text-emerald-800'
                                    : 'border-slate-300 bg-white text-slate-700 hover:bg-slate-50 hover:text-slate-950'
                            "
                            @click="copyPrompt(prompt, index)"
                        >
                            {{ copiedPromptIndex === index ? 'Copied' : 'Copy' }}
                        </button>
                    </li>
                </ul>
            </section>

            <section
                data-testid="ai-import-sample-card"
                aria-label="Sample mismatched CSV for AI Import Assist"
                class="flex flex-col justify-between gap-3 rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:p-5"
            >
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="space-y-1">
                        <h2 class="text-sm font-semibold text-slate-900">
                            AI Import Assist Sample CSV (Mismatched Headers)
                        </h2>
                        <p class="text-xs text-slate-600">
                            Download or copy this CSV with intentionally abbreviated headers, upload it in <strong>Import</strong>, click <strong>Preview</strong>, then click <strong>Suggest mappings with AI</strong> (zero cell values leave your server).
                        </p>
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        <button
                            type="button"
                            data-testid="copy-sample-csv"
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
                            data-testid="download-sample-csv"
                            class="inline-flex min-h-8 items-center rounded-md border border-indigo-200 bg-indigo-50 px-2.5 py-1 text-xs font-medium text-indigo-800 transition-colors hover:bg-indigo-100 focus-visible:outline-2 focus-visible:outline-indigo-600"
                            @click="downloadSampleCsv"
                        >
                            Download CSV
                        </button>
                    </div>
                </div>

                <pre
                    data-testid="ai-import-sample-csv"
                    class="overflow-x-auto rounded-lg border border-slate-200 bg-slate-50 px-3 py-2.5 font-mono text-[11px] leading-relaxed text-slate-800"
                >{{ SAMPLE_MISMATCHED_CSV }}</pre>
            </section>
        </div>

        <p
            v-if="helperNotice"
            data-testid="ai-helper-notice"
            role="status"
            aria-live="polite"
            class="rounded-lg border border-amber-200 bg-amber-50 px-3.5 py-2 text-xs font-medium text-amber-900"
        >
            {{ helperNotice }}
        </p>

        <DataTable :initial="props.aiAssistantTable" :transport="props.transport" />
    </section>
</template>

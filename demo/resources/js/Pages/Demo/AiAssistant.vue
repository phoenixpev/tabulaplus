<script setup lang="ts">
import { Head, usePage } from '@inertiajs/vue3'
import { computed, onScopeDispose, shallowRef } from 'vue'
import {
    DataTable,
    type TableAiSchema,
    type TableCapabilities,
    type TableInitialPayload,
    type TableRow,
    type TableTransport,
} from '@tabula'
import DemoFeatureChecklist from '@/components/DemoFeatureChecklist.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import type {
    DemoAiObservabilitySummary,
    DemoAiTokenUsageSummary,
    DemoPersonaRole,
    DemoSharedPageProps,
    TabulaCellRecord,
} from '@/types/demo'
import type { AiAssistantShowcaseTableCells } from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type AiAssistantCells = TabulaCellRecord<AiAssistantShowcaseTableCells>
type AiCapabilityGroupKey = 'all' | 'layout' | 'mutations' | 'authoring' | 'insights' | 'experience'

interface AiCapabilityEntry {
    code: string
    group: Exclude<AiCapabilityGroupKey, 'all'>
    title: string
    api: string
    prompt: string
    lang?: string
    dir?: 'ltr' | 'rtl'
    requiresAuth?: 'signed_in' | 'mutate'
    isEnabled: (
        ai: TableAiSchema | null | undefined,
        caps: Partial<TableCapabilities> | undefined,
        tokenSummary: DemoAiTokenUsageSummary | undefined,
        observabilitySummary: DemoAiObservabilitySummary | undefined,
    ) => boolean
}

const COPY_FEEDBACK_MS = 1800

const FALLBACK_EXAMPLE_PROMPTS: readonly string[] = [
    'Show pending USD orders over $500 sorted by amount descending',
    'Highlight pending orders over $3,000 with an amber badge',
    'Completed software orders from last 30 days grouped by currency',
    'Group all orders by status and sort by amount descending',
]

const MULTILANG_PROMPTS: ReadonlyArray<{ locale: string; label: string; dir: 'ltr' | 'rtl'; prompt: string }> = [
    {
        locale: 'ar',
        label: 'Arabic (RTL)',
        dir: 'rtl',
        prompt: 'اعرض الطلبات المعلقة مرتبة حسب المبلغ تنازلياً',
    },
    {
        locale: 'es',
        label: 'Spanish',
        dir: 'ltr',
        prompt: 'Muéstrame los pedidos pendientes en EUR ordenados por fecha',
    },
    {
        locale: 'fr',
        label: 'French',
        dir: 'ltr',
        prompt: 'Afficher les commandes software terminées groupées par devise',
    },
    {
        locale: 'de',
        label: 'German',
        dir: 'ltr',
        prompt: 'Zeige abgeschlossene Bestellungen sortiert nach Betrag absteigend',
    },
]

const SAMPLE_MISMATCHED_CSV = [
    'ord_num,cust_name,cust_email,cat,state,qty,amt_cents,curr,notes',
    'ORD-AI-9101,Ada Lovelace,ada@analytical-engine.test,software,pending,3,45000,USD,Priority AI import test order',
    'ORD-AI-9102,Grace Hopper,grace@compiler-lab.test,electronics,processing,2,128500,EUR,Matched via AI Import Assist',
].join('\n')

const CAPABILITY_GROUPS: ReadonlyArray<{ key: AiCapabilityGroupKey; label: string }> = [
    { key: 'all', label: 'All 29 Extensions' },
    { key: 'layout', label: 'Layout & Drill-Down' },
    { key: 'mutations', label: 'Actions & Edits' },
    { key: 'authoring', label: 'Authoring & Pre-Fill' },
    { key: 'insights', label: 'Insights & Simulation' },
    { key: 'experience', label: 'Library, Locale & Voice' },
]

const AI_CAPABILITIES: readonly AiCapabilityEntry[] = [
    {
        code: 'FEAT-12',
        group: 'layout',
        title: 'Column Visibility',
        api: 'columnVisibility(true)',
        prompt: 'Hide notes and currency columns and show only order number, customer, status, and amount',
        isEnabled: (ai) => ai?.column_visibility === true,
    },
    {
        code: 'FEAT-13',
        group: 'layout',
        title: 'Row Pinning',
        api: 'pinRows(true, 10)',
        prompt: 'Pin the top 3 pending USD orders to the top of the table',
        isEnabled: (ai) => ai?.pin_rows === true,
    },
    {
        code: 'FEAT-14',
        group: 'mutations',
        title: 'Confirmed Row & Bulk Actions',
        api: 'actions(true) / bulkActions(true)',
        prompt: 'Flag pending orders for priority follow-up',
        requiresAuth: 'mutate',
        isEnabled: (ai) => ai?.actions === true || ai?.bulk_actions === true,
    },
    {
        code: 'FEAT-15',
        group: 'mutations',
        title: 'Stage Batch Cell Edits',
        api: 'batchEdits(true, 100, false)',
        prompt: 'Set notes to Priority Q4 check on top 3 pending orders',
        requiresAuth: 'mutate',
        isEnabled: (ai) => ai?.batch_edits === true,
    },
    {
        code: 'FEAT-16',
        group: 'authoring',
        title: 'Conditional Formatting Rules',
        api: 'conditionalFormatting(true)',
        prompt: 'Highlight pending orders over $3,000 with an amber badge',
        requiresAuth: 'signed_in',
        isEnabled: (ai) => ai?.conditional_formatting === true,
    },
    {
        code: 'FEAT-17',
        group: 'authoring',
        title: 'Saved View Composer',
        api: 'savedViews(true)',
        prompt: 'Save a view of pending USD software orders sorted by amount descending',
        requiresAuth: 'signed_in',
        isEnabled: (ai) => ai?.saved_views === true,
    },
    {
        code: 'FEAT-18',
        group: 'authoring',
        title: 'Formula Column Authoring',
        api: 'formulaColumns(true)',
        prompt: 'Add a formula column showing order revenue minus 15% tax',
        requiresAuth: 'mutate',
        isEnabled: (ai) => ai?.formula_columns === true,
    },
    {
        code: 'FEAT-19',
        group: 'authoring',
        title: 'Pre-Fill Export / Schedule / Alert',
        api: 'exportPrefill / schedulePrefill / alertPrefill',
        prompt: 'Pre-fill an XLSX export of completed USD orders with order number, customer, and amount',
        requiresAuth: 'signed_in',
        isEnabled: (ai) =>
            ai?.export_prefill === true || ai?.schedule_prefill === true || ai?.alert_prefill === true,
    },
    {
        code: 'FEAT-20',
        group: 'mutations',
        title: 'Quick-Create Pre-Fill',
        api: 'quickCreate(true)',
        prompt: 'New order ORD-2026-9901 for Acme Labs (ops@acme.test), software, pending, 3 items, $1,250',
        requiresAuth: 'mutate',
        isEnabled: (ai) => ai?.quick_create === true,
    },
    {
        code: 'FEAT-21',
        group: 'mutations',
        title: 'Compare Rows',
        api: 'compareRows(true)',
        prompt: 'Compare the top 3 highest-value pending orders side by side',
        isEnabled: (ai) => ai?.compare_rows === true,
    },
    {
        code: 'FEAT-22',
        group: 'layout',
        title: 'View Mode & Date Navigation',
        api: 'viewNavigation(true)',
        prompt: 'Switch to Kanban view grouped by status',
        isEnabled: (ai) => ai?.view_navigation === true,
    },
    {
        code: 'FEAT-23',
        group: 'insights',
        title: 'Multi-Turn Refinement',
        api: 'multiTurn(true, 5)',
        prompt: 'Narrow those results to electronics only',
        isEnabled: (ai) => ai?.multi_turn === true,
    },
    {
        code: 'FEAT-24',
        group: 'insights',
        title: 'Outlier & Quality Investigation',
        api: 'outlierInvestigation(true)',
        prompt: 'Investigate anomalous order amounts and missing notes',
        isEnabled: (ai) => ai?.outlier_investigation === true,
    },
    {
        code: 'FEAT-25',
        group: 'layout',
        title: 'Column Layout, Density & Wrap',
        api: 'columnLayout(true)',
        prompt: 'Pin order_number left, move amount_cents next to status, and switch to compact density',
        isEnabled: (ai) => ai?.column_layout === true,
    },
    {
        code: 'FEAT-26',
        group: 'layout',
        title: 'Row Drill-Down & Link Bus',
        api: 'rowDrillDown(true) / rowDrillDownLinkBus(true)',
        prompt: 'Open details and line items sub-table for the highest-value pending order',
        isEnabled: (ai) => ai?.row_drill_down?.enabled === true,
    },
    {
        code: 'FEAT-27',
        group: 'mutations',
        title: 'Approval Queue Triage',
        api: 'approvalTriage(true)',
        prompt: 'Triage pending and overdue approval requests sorted by SLA urgency',
        requiresAuth: 'signed_in',
        isEnabled: (ai) => ai?.approval_triage === true,
    },
    {
        code: 'FEAT-28',
        group: 'insights',
        title: 'Self-Service Diagnostics',
        api: 'diagnostics(true)',
        prompt: 'Why is ORD-MISSING-001 missing or why is bulk action disabled?',
        isEnabled: (ai) => ai?.diagnostics === true,
    },
    {
        code: 'FEAT-29',
        group: 'insights',
        title: 'What-If Impact Simulation',
        api: 'whatIfSimulation(true)',
        prompt: 'What if we apply an 8% loyalty discount to completed software orders?',
        isEnabled: (ai) => ai?.what_if_simulation === true,
    },
    {
        code: 'FEAT-30',
        group: 'insights',
        title: 'Copyable Brief & Snapshot',
        api: 'copyableBrief(true)',
        prompt: 'Summarize Q4 order pipeline and copy executive brief with snapshot link',
        isEnabled: (ai) => ai?.copyable_brief === true,
    },
    {
        code: 'FEAT-31',
        group: 'experience',
        title: 'Saved Prompt Library',
        api: 'promptLibrary(true)',
        prompt: 'Open Prompts popover to run High-Value Status Sweep or save parameterized templates',
        requiresAuth: 'signed_in',
        isEnabled: (ai) => ai?.prompt_library?.enabled === true,
    },
    {
        code: 'FEAT-32',
        group: 'authoring',
        title: 'Dynamic Chart Composer',
        api: 'chartComposer(true)',
        prompt: 'Chart order revenue by category as a bar chart',
        isEnabled: (ai) => ai?.chart_composer === true,
    },
    {
        code: 'FEAT-33',
        group: 'experience',
        title: 'Multi-Language & RTL Replies',
        api: "multiLanguage(true, 'match_prompt')",
        prompt: 'اعرض الطلبات المعلقة مرتبة حسب المبلغ تنازلياً',
        lang: 'ar',
        dir: 'rtl',
        isEnabled: (ai) => ai?.multi_language === true,
    },
    {
        code: 'FEAT-34',
        group: 'experience',
        title: 'Voice-to-Table Input',
        api: 'voiceInput(true, false, 30)',
        prompt: 'Click the microphone button in Ask AI to dictate filter or diagnostic queries',
        isEnabled: (ai, caps) => ai?.voice_input === true || caps?.ai_voice_input === true,
    },
    {
        code: 'FEAT-35',
        group: 'experience',
        title: 'Token Budgets & Metering',
        api: 'AiTokenBudgetConfig::make(true)',
        prompt: 'Monitor per-user & per-tenant daily token consumption in tabula_ai_token_usage',
        isEnabled: (_ai, _caps, tokenSummary) => tokenSummary?.enabled === true,
    },
    {
        code: 'FEAT-44',
        group: 'insights',
        title: 'Intent-Routed Two-Stage Schemas',
        api: 'intentRouting(true, 2)->twoStageSchemas(true)',
        prompt: 'Show pending orders over $500 and sort by amount descending',
        requiresAuth: 'signed_in',
        isEnabled: (ai, caps) => ai?.intent_routing === true || caps?.ai_intent_routing === true,
    },
    {
        code: 'FEAT-45',
        group: 'mutations',
        title: 'Compound Proposals & Highlights',
        api: 'compoundProposals(true)->transientHighlights(true)',
        prompt: 'Highlight pending orders over $3,000 with an amber badge',
        requiresAuth: 'signed_in',
        isEnabled: (ai, caps) =>
            ai?.compound_proposals === true ||
            ai?.transient_highlights === true ||
            caps?.ai_compound_proposals === true ||
            caps?.ai_transient_highlights === true,
    },
    {
        code: 'FEAT-46',
        group: 'insights',
        title: 'Unit Grounding, Hints & Clarifications',
        api: 'unitGrounding()->valueHints()->clarificationChips()',
        prompt: 'Show high priority orders from last month',
        isEnabled: (ai, caps) =>
            ai?.unit_grounding === true ||
            ai?.value_hints === true ||
            ai?.clarification_chips === true ||
            caps?.ai_unit_grounding === true ||
            caps?.ai_value_hints === true ||
            caps?.ai_clarification_chips === true,
    },
    {
        code: 'FEAT-47',
        group: 'mutations',
        title: 'Dry-Run Execution Preview',
        api: 'dryRunPreview(true, 5000)',
        prompt: 'Flag pending orders over $1,000 and preview matching rows before applying',
        isEnabled: (ai, caps) => ai?.dry_run_preview === true || caps?.ai_dry_run_preview === true,
    },
    {
        code: 'FEAT-48',
        group: 'experience',
        title: 'Model Tiers, Telemetry & Feedback',
        api: 'modelTier() / ai_feedback / tabula:ai-eval',
        prompt: 'Run Ask AI or Summarize and rate the response thumbs up/down',
        isEnabled: (_ai, caps, _tokenSummary, observabilitySummary) =>
            caps?.ai_feedback === true || observabilitySummary?.telemetry_enabled === true,
    },
]

const props = defineProps<{
    aiAssistantTable: TableInitialPayload<AiAssistantCells>
    aiTokenUsageSummary?: DemoAiTokenUsageSummary | undefined
    aiObservabilitySummary?: DemoAiObservabilitySummary | undefined
    transport?: TableTransport<TableRow<AiAssistantCells>> | undefined
}>()

const page = typeof usePage === 'function' ? usePage<DemoSharedPageProps>() : undefined

const activeCapabilityGroup = shallowRef<AiCapabilityGroupKey>('all')
const copiedPromptIndex = shallowRef<number | null>(null)
const copiedCapabilityCode = shallowRef<string | null>(null)
const copiedLocaleCode = shallowRef<string | null>(null)
const copiedCsv = shallowRef(false)
const helperNotice = shallowRef<string | null>(null)

let promptCopyTimer: ReturnType<typeof setTimeout> | undefined
let csvCopyTimer: ReturnType<typeof setTimeout> | undefined
let capabilityCopyTimer: ReturnType<typeof setTimeout> | undefined
let localeCopyTimer: ReturnType<typeof setTimeout> | undefined

function clearTimer(timer: ReturnType<typeof setTimeout> | undefined): undefined {
    if (timer !== undefined) {
        clearTimeout(timer)
    }
    return undefined
}

onScopeDispose(() => {
    promptCopyTimer = clearTimer(promptCopyTimer)
    csvCopyTimer = clearTimer(csvCopyTimer)
    capabilityCopyTimer = clearTimer(capabilityCopyTimer)
    localeCopyTimer = clearTimer(localeCopyTimer)
})

const activePersonaRole = computed<DemoPersonaRole>(() => {
    const role = page?.props?.demoPersona?.role
    if (role === 'admin' || role === 'manager' || role === 'viewer' || role === 'guest') {
        return role
    }
    return 'guest'
})

const examplePrompts = computed<readonly string[]>(() => {
    const configured = props.aiAssistantTable.schema.ai?.example_prompts ?? []
    return configured.length > 0 ? configured : FALLBACK_EXAMPLE_PROMPTS
})

const filteredCapabilities = computed<readonly AiCapabilityEntry[]>(() =>
    activeCapabilityGroup.value === 'all'
        ? AI_CAPABILITIES
        : AI_CAPABILITIES.filter((item) => item.group === activeCapabilityGroup.value),
)

const activeCapabilitiesCount = computed<number>(
    () =>
        AI_CAPABILITIES.filter((item) =>
            item.isEnabled(
                props.aiAssistantTable.schema.ai,
                props.aiAssistantTable.schema.capabilities,
                props.aiTokenUsageSummary,
                props.aiObservabilitySummary,
            ),
        ).length,
)

const modelTierEntries = computed<readonly [string, string][]>(() =>
    Object.entries(props.aiObservabilitySummary?.model_tiers ?? {}),
)

const tokenBudgetMetrics = computed(() => {
    const summary = props.aiTokenUsageSummary
    if (!summary) {
        return null
    }

    const userPercent =
        summary.user_daily_limit > 0
            ? Math.min(100, Math.round((summary.user_daily_used / summary.user_daily_limit) * 100))
            : 0
    const tenantPercent =
        summary.tenant_daily_limit > 0
            ? Math.min(100, Math.round((summary.tenant_daily_used / summary.tenant_daily_limit) * 100))
            : 0
    const warningThreshold = summary.warning_threshold_percent ?? 80
    const isNearLimit = userPercent >= warningThreshold || tenantPercent >= warningThreshold

    return {
        ...summary,
        userPercent,
        tenantPercent,
        warningThreshold,
        isNearLimit,
    }
})

const isSpeechRecognitionSupported = computed<boolean>(() => {
    if (typeof window === 'undefined') {
        return false
    }
    const win = window as unknown as Record<string, unknown>
    return (
        typeof win['SpeechRecognition'] === 'function' ||
        typeof win['webkitSpeechRecognition'] === 'function'
    )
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

async function copyCapabilityPrompt(entry: AiCapabilityEntry): Promise<void> {
    await writeClipboardText(entry.prompt, () => {
        copiedCapabilityCode.value = entry.code
        capabilityCopyTimer = clearTimer(capabilityCopyTimer)
        capabilityCopyTimer = setTimeout(() => {
            copiedCapabilityCode.value = null
            capabilityCopyTimer = undefined
        }, COPY_FEEDBACK_MS)
    })
}

async function copyLocalePrompt(locale: string, prompt: string): Promise<void> {
    await writeClipboardText(prompt, () => {
        copiedLocaleCode.value = locale
        localeCopyTimer = clearTimer(localeCopyTimer)
        localeCopyTimer = setTimeout(() => {
            copiedLocaleCode.value = null
            localeCopyTimer = undefined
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

function isCapabilityEnabled(entry: AiCapabilityEntry): boolean {
    return entry.isEnabled(
        props.aiAssistantTable.schema.ai,
        props.aiAssistantTable.schema.capabilities,
        props.aiTokenUsageSummary,
        props.aiObservabilitySummary,
    )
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
                    FEAT-09 · FEAT-12–48 · AI Assistant
                </span>
                <span class="text-xs font-medium text-slate-600">
                    NL Query · Actions &amp; Batch Edits · Formatting &amp; Formulas · What-If &amp; Diagnostics · Prompt Library · RTL &amp; Voice · Token Budgets
                </span>
            </div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">
                AI Assistant Showcase
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                Explore Tabula&apos;s complete AI suite powered by the configured <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">gemini</code> driver: click <strong>Ask AI</strong> in the toolbar for natural-language queries, actions, batch edits, formatting, formulas, charts, and diagnostics; open <strong>Summarize</strong> for aggregates-only executive briefs &amp; approval triage; run <strong>What-If</strong> simulations; press <kbd class="rounded border border-slate-300 bg-slate-100 px-1.5 py-0.5 font-mono text-[11px] text-slate-800">⌘K</kbd> / <kbd class="rounded border border-slate-300 bg-slate-100 px-1.5 py-0.5 font-mono text-[11px] text-slate-800">Ctrl+K</kbd>; or open <strong>Import</strong> to test <strong>Suggest mappings with AI</strong>. Masked <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">tax_id</code> values remain stripped from all AI schemas, summaries, and charts.
            </p>
        </header>

        <DemoFeatureChecklist
            title="AI Assistant Feature Coverage"
            :groups="DEMO_PAGE_FEATURES.aiAssistant"
        />

        <!-- Live Token Budget & Metering (FEAT-35) -->
        <section
            v-if="tokenBudgetMetrics"
            data-testid="ai-token-budget-panel"
            aria-label="AI token budget and metering"
            class="rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:p-5"
        >
            <div class="flex flex-wrap items-center justify-between gap-3 pb-3">
                <div>
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="rounded bg-indigo-50 px-1.5 py-0.5 font-mono text-[10px] font-semibold text-indigo-800">
                            FEAT-35
                        </span>
                        <h2 class="text-sm font-semibold text-slate-900">
                            Per-Tenant &amp; Per-User AI Token Budget Metering
                        </h2>
                    </div>
                    <p class="mt-0.5 text-xs text-slate-600">
                        Scope: <code class="font-mono text-slate-800">{{ tokenBudgetMetrics.tenant_scope }}</code>
                        · Persona: <code class="font-mono uppercase text-slate-800">{{ activePersonaRole }}</code>
                        · Requests recorded: <strong class="font-mono text-slate-900">{{ tokenBudgetMetrics.request_count }}</strong>
                    </p>
                </div>

                <span
                    class="rounded-full px-2.5 py-0.5 font-mono text-[11px] font-semibold ring-1 ring-inset"
                    :class="
                        tokenBudgetMetrics.isNearLimit
                            ? 'bg-amber-50 text-amber-900 ring-amber-200'
                            : 'bg-emerald-50 text-emerald-800 ring-emerald-200'
                    "
                >
                    Warning threshold: {{ tokenBudgetMetrics.warningThreshold }}%
                </span>
            </div>

            <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                <div class="space-y-1.5 rounded-lg border border-slate-200 bg-slate-50/70 p-3 text-xs">
                    <div class="flex items-center justify-between gap-2">
                        <span class="font-medium text-slate-700">User Daily Token Budget</span>
                        <span class="font-mono font-semibold text-slate-900">
                            {{ tokenBudgetMetrics.user_daily_used.toLocaleString() }} / {{ tokenBudgetMetrics.user_daily_limit.toLocaleString() }} ({{ tokenBudgetMetrics.userPercent }}%)
                        </span>
                    </div>
                    <div class="h-2 w-full overflow-hidden rounded-full bg-slate-200">
                        <div
                            class="h-full rounded-full transition-all"
                            :class="tokenBudgetMetrics.userPercent >= tokenBudgetMetrics.warningThreshold ? 'bg-amber-500' : 'bg-indigo-600'"
                            :style="{ width: `${tokenBudgetMetrics.userPercent}%` }"
                        />
                    </div>
                </div>

                <div class="space-y-1.5 rounded-lg border border-slate-200 bg-slate-50/70 p-3 text-xs">
                    <div class="flex items-center justify-between gap-2">
                        <span class="font-medium text-slate-700">Tenant Daily Token Budget</span>
                        <span class="font-mono font-semibold text-slate-900">
                            {{ tokenBudgetMetrics.tenant_daily_used.toLocaleString() }} / {{ tokenBudgetMetrics.tenant_daily_limit.toLocaleString() }} ({{ tokenBudgetMetrics.tenantPercent }}%)
                        </span>
                    </div>
                    <div class="h-2 w-full overflow-hidden rounded-full bg-slate-200">
                        <div
                            class="h-full rounded-full transition-all"
                            :class="tokenBudgetMetrics.tenantPercent >= tokenBudgetMetrics.warningThreshold ? 'bg-amber-500' : 'bg-emerald-600'"
                            :style="{ width: `${tokenBudgetMetrics.tenantPercent}%` }"
                        />
                    </div>
                </div>
            </div>
        </section>

        <!-- AI Model Tier Routing, Telemetry, Feedback & Eval Harness (FEAT-48) -->
        <section
            v-if="props.aiObservabilitySummary"
            data-testid="ai-model-tier-panel"
            aria-label="AI model tier routing, telemetry, and evaluation harness"
            class="rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:p-5"
        >
            <div class="flex flex-wrap items-center justify-between gap-3 pb-3">
                <div>
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="rounded bg-indigo-50 px-1.5 py-0.5 font-mono text-[10px] font-semibold text-indigo-800">
                            FEAT-48
                        </span>
                        <h2 class="text-sm font-semibold text-slate-900">
                            AI Model Tier Routing, Telemetry &amp; Evaluation Harness
                        </h2>
                    </div>
                    <p class="mt-0.5 text-xs text-slate-600">
                        Capability-scoped Gemini model tiers alongside anonymized query telemetry, user feedback, and offline golden evaluation suites.
                    </p>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <span
                        data-testid="ai-telemetry-status"
                        class="rounded-full px-2.5 py-0.5 font-mono text-[11px] font-semibold ring-1 ring-inset"
                        :class="
                            props.aiObservabilitySummary.telemetry_enabled
                                ? 'bg-emerald-50 text-emerald-800 ring-emerald-200'
                                : 'bg-slate-100 text-slate-600 ring-slate-200'
                        "
                    >
                        Telemetry: {{ props.aiObservabilitySummary.telemetry_enabled ? 'Enabled' : 'Disabled' }}
                    </span>
                    <span
                        data-testid="ai-feedback-status"
                        class="rounded-full px-2.5 py-0.5 font-mono text-[11px] font-semibold ring-1 ring-inset"
                        :class="
                            props.aiObservabilitySummary.feedback_enabled
                                ? 'bg-emerald-50 text-emerald-800 ring-emerald-200'
                                : 'bg-slate-100 text-slate-600 ring-slate-200'
                        "
                    >
                        Feedback: {{ props.aiObservabilitySummary.feedback_enabled ? 'Enabled' : 'Disabled' }}
                    </span>
                </div>
            </div>

            <div class="grid grid-cols-1 gap-3 lg:grid-cols-2">
                <div class="space-y-2 rounded-lg border border-slate-200 bg-slate-50/70 p-3 text-xs">
                    <h3 class="font-semibold text-slate-800">Configured Capability &rarr; Model Tiers</h3>
                    <div v-if="modelTierEntries.length > 0" class="flex flex-wrap gap-1.5">
                        <span
                            v-for="[capability, tier] in modelTierEntries"
                            :key="capability"
                            data-testid="ai-model-tier-badge"
                            class="inline-flex items-center gap-1 rounded-md border border-slate-200 bg-white px-2 py-0.5 font-mono text-[11px] text-slate-800"
                        >
                            <span class="font-semibold text-indigo-800">{{ capability }}</span>
                            <span class="text-slate-400">&rarr;</span>
                            <span>{{ tier }}</span>
                        </span>
                    </div>
                    <p v-else class="text-[11px] text-slate-500">Default driver model applied to all capabilities.</p>
                </div>

                <div class="space-y-1.5 rounded-lg border border-slate-200 bg-slate-50/70 p-3 text-xs">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h3 class="font-semibold text-slate-800">Offline Evaluation Suite</h3>
                        <span
                            data-testid="ai-eval-cases-count"
                            class="rounded bg-indigo-50 px-2 py-0.5 font-mono text-[11px] font-semibold text-indigo-800"
                        >
                            {{ props.aiObservabilitySummary.eval_cases_count }} cases
                        </span>
                    </div>
                    <code class="block overflow-x-auto rounded bg-slate-900 px-2.5 py-1 font-mono text-[11px] text-emerald-300">
                        {{ props.aiObservabilitySummary.eval_command }}
                    </code>
                    <p class="text-[11px] text-slate-600">
                        Dataset: <code class="font-mono text-slate-800">{{ props.aiObservabilitySummary.eval_dataset_path }}</code>
                    </p>
                </div>
            </div>
        </section>

        <!-- 29 AI Capabilities Explorer (FEAT-12..48) -->
        <section
            data-testid="ai-capability-matrix"
            aria-label="29 AI capabilities explorer"
            class="space-y-3 rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:p-5"
        >
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-sm font-semibold text-slate-900">
                        29 AI Extensions Explorer (<code class="font-mono text-xs text-indigo-800">FEAT-12–FEAT-48</code>)
                    </h2>
                    <p class="text-xs text-slate-600">
                        {{ activeCapabilitiesCount }} of {{ AI_CAPABILITIES.length }} extensions active for persona <code class="font-mono uppercase text-slate-800">{{ activePersonaRole }}</code>. Copy any capability prompt below into <strong>Ask AI</strong> or <strong>What-If</strong>.
                    </p>
                </div>

                <div
                    role="group"
                    aria-label="Filter AI extensions by category"
                    class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-1"
                >
                    <button
                        v-for="group in CAPABILITY_GROUPS"
                        :key="group.key"
                        type="button"
                        :data-ai-cap-group="group.key"
                        :aria-pressed="activeCapabilityGroup === group.key"
                        class="inline-flex min-h-7 items-center rounded-md px-2.5 py-1 text-[11px] font-medium transition-colors"
                        :class="
                            activeCapabilityGroup === group.key
                                ? 'bg-indigo-600 text-white shadow-2xs'
                                : 'text-slate-700 hover:bg-white hover:text-slate-950'
                        "
                        @click="activeCapabilityGroup = group.key"
                    >
                        {{ group.label }}
                    </button>
                </div>
            </div>

            <div class="grid grid-cols-1 gap-2.5 md:grid-cols-2 xl:grid-cols-3">
                <article
                    v-for="entry in filteredCapabilities"
                    :key="entry.code"
                    :data-ai-capability="entry.code"
                    class="flex flex-col justify-between gap-2 rounded-lg border border-slate-200 bg-slate-50/70 p-3 text-xs"
                >
                    <div class="space-y-1">
                        <div class="flex items-center justify-between gap-2">
                            <div class="flex items-center gap-1.5">
                                <span class="rounded bg-indigo-50 px-1.5 py-0.5 font-mono text-[10px] font-semibold text-indigo-800">
                                    {{ entry.code }}
                                </span>
                                <h3 class="font-semibold text-slate-900">{{ entry.title }}</h3>
                            </div>
                            <span
                                class="rounded-full px-2 py-0.5 font-mono text-[10px] font-semibold ring-1 ring-inset"
                                :class="
                                    isCapabilityEnabled(entry)
                                        ? 'bg-emerald-50 text-emerald-800 ring-emerald-200'
                                        : 'bg-slate-100 text-slate-600 ring-slate-200'
                                "
                            >
                                {{
                                    isCapabilityEnabled(entry)
                                        ? 'Active'
                                        : entry.requiresAuth === 'mutate'
                                          ? 'Manager+'
                                          : entry.requiresAuth === 'signed_in'
                                            ? 'Sign-In'
                                            : 'Schema Off'
                                }}
                            </span>
                        </div>
                        <code class="block truncate font-mono text-[11px] text-slate-600">
                            {{ entry.api }}
                        </code>
                        <p class="text-[11px] leading-snug text-slate-700">
                            &ldquo;<span :lang="entry.lang" :dir="entry.dir">{{ entry.prompt }}</span>&rdquo;
                        </p>
                    </div>

                    <div class="flex justify-end pt-1">
                        <button
                            type="button"
                            :data-testid="`copy-capability-prompt-${entry.code}`"
                            class="inline-flex min-h-7 items-center rounded border px-2 py-0.5 text-[11px] font-medium transition-colors"
                            :class="
                                copiedCapabilityCode === entry.code
                                    ? 'border-emerald-200 bg-emerald-50 text-emerald-800'
                                    : 'border-slate-300 bg-white text-slate-700 hover:bg-slate-50'
                            "
                            @click="copyCapabilityPrompt(entry)"
                        >
                            {{ copiedCapabilityCode === entry.code ? 'Copied' : 'Copy Prompt' }}
                        </button>
                    </div>
                </article>
            </div>
        </section>

        <!-- Multi-Language RTL, Voice Input & Prompt Library Guide -->
        <section
            data-testid="ai-multilang-voice-guide"
            aria-label="Multi-language RTL, voice input, and prompt library guide"
            class="grid grid-cols-1 gap-4 lg:grid-cols-3"
        >
            <article class="rounded-xl border border-slate-200 bg-white p-4 text-xs shadow-xs lg:col-span-2">
                <div class="flex flex-wrap items-center justify-between gap-2 pb-2">
                    <div>
                        <h2 class="text-sm font-semibold text-slate-900">
                            Multi-Language Prompts &amp; RTL Replies (<code class="font-mono text-xs">FEAT-33</code>)
                        </h2>
                        <p class="text-slate-600">
                            Configured with <code class="font-mono text-slate-800">multiLanguage(true, 'match_prompt')</code> across <code class="font-mono text-slate-800">en, es, fr, de, ar, pt-BR</code> with localized enum synonyms.
                        </p>
                    </div>
                </div>
                <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
                    <div
                        v-for="item in MULTILANG_PROMPTS"
                        :key="item.locale"
                        class="flex items-center justify-between gap-2 rounded-lg border border-slate-200 bg-slate-50/70 px-3 py-2"
                    >
                        <div class="min-w-0 flex-1 space-y-0.5">
                            <span class="block font-mono text-[10px] font-semibold text-indigo-800">
                                {{ item.label }} ({{ item.locale }})
                            </span>
                            <p :dir="item.dir" :lang="item.locale" class="truncate text-slate-800">
                                {{ item.prompt }}
                            </p>
                        </div>
                        <button
                            type="button"
                            :data-copy-locale="item.locale"
                            class="inline-flex min-h-7 shrink-0 items-center rounded border px-2 py-0.5 text-[11px] font-medium transition-colors"
                            :class="
                                copiedLocaleCode === item.locale
                                    ? 'border-emerald-200 bg-emerald-50 text-emerald-800'
                                    : 'border-slate-300 bg-white text-slate-700 hover:bg-slate-50'
                            "
                            @click="copyLocalePrompt(item.locale, item.prompt)"
                        >
                            {{ copiedLocaleCode === item.locale ? 'Copied' : 'Copy' }}
                        </button>
                    </div>
                </div>
            </article>

            <article class="flex flex-col justify-between gap-2 rounded-xl border border-slate-200 bg-white p-4 text-xs shadow-xs">
                <div class="space-y-1.5">
                    <h2 class="text-sm font-semibold text-slate-900">
                        Voice Input (<code class="font-mono text-xs">FEAT-34</code>) &amp; Prompts (<code class="font-mono text-xs">FEAT-31</code>)
                    </h2>
                    <p class="text-slate-600">
                        Open <strong>Ask AI</strong> in the table toolbar to use the microphone button (<code class="font-mono text-slate-800">voiceInput(true)</code>, max 30s) or click <strong>Prompts</strong> for parameterized team templates (<code class="font-mono text-slate-800">High-Value Status Sweep</code>, <code class="font-mono text-slate-800">Pending Backlog Above Floor</code>).
                    </p>
                </div>
                <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-[11px] text-slate-700">
                    SpeechRecognition API:
                    <strong class="font-mono">
                        {{ isSpeechRecognitionSupported ? 'Supported in this browser' : 'Fallback notice active (no SpeechRecognition)' }}
                    </strong>
                </div>
            </article>
        </section>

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

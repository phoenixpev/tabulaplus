<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3'
import { computed, shallowRef } from 'vue'
import DemoFeatureChecklist from '@/components/DemoFeatureChecklist.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import type {
    DemoAiCapabilityConfig,
    DemoAiObservabilitySummary,
    DemoAiTokenUsageSummary,
} from '@/types/demo'

defineOptions({
    layout: DemoLayout,
})

type CapabilityGroupKey = 'all' | 'layout' | 'mutations' | 'authoring' | 'insights' | 'experience'

interface AiCapabilityEntry {
    code: string
    group: Exclude<CapabilityGroupKey, 'all'>
    title: string
    api: string
    enabled: boolean
}

const props = defineProps<{
    aiTokenUsageSummary: DemoAiTokenUsageSummary
    aiObservabilitySummary: DemoAiObservabilitySummary
    aiCapabilityConfig: DemoAiCapabilityConfig
}>()

const activeGroup = shallowRef<CapabilityGroupKey>('all')
const searchQuery = shallowRef('')

const GROUP_FILTERS: ReadonlyArray<{ key: CapabilityGroupKey; label: string }> = [
    { key: 'all', label: 'All Capabilities' },
    { key: 'layout', label: 'Layout & Drill-Down' },
    { key: 'mutations', label: 'Actions & Edits' },
    { key: 'authoring', label: 'Authoring & Pre-Fill' },
    { key: 'insights', label: 'Insights & Simulation' },
    { key: 'experience', label: 'Library, Locale & Voice' },
]

const capabilityEntries = computed<AiCapabilityEntry[]>(() => {
    const ai = props.aiCapabilityConfig.ai
    const caps = props.aiCapabilityConfig.capabilities
    return [
        { code: 'FEAT-12', group: 'layout', title: 'Column Visibility', api: 'columnVisibility', enabled: ai?.column_visibility === true },
        { code: 'FEAT-13', group: 'layout', title: 'Row Pinning', api: 'rowPinning', enabled: ai?.pin_rows === true },
        { code: 'FEAT-14', group: 'mutations', title: 'Confirmed Actions', api: 'actions', enabled: ai?.actions === true },
        { code: 'FEAT-15', group: 'mutations', title: 'Batch Inline Edits', api: 'batchEdit', enabled: ai?.batch_edits === true },
        { code: 'FEAT-16', group: 'authoring', title: 'Conditional Formatting', api: 'conditionalFormatting', enabled: ai?.conditional_formatting === true },
        { code: 'FEAT-17', group: 'authoring', title: 'Saved Views Authoring', api: 'savedViews', enabled: ai?.saved_views === true },
        { code: 'FEAT-18', group: 'authoring', title: 'Formula Authoring', api: 'formulaColumns', enabled: ai?.formula_columns === true },
        { code: 'FEAT-19', group: 'authoring', title: 'Export & Schedule Pre-Fill', api: 'exports', enabled: ai?.export_prefill === true || ai?.schedule_prefill === true || ai?.alert_prefill === true },
        { code: 'FEAT-20', group: 'mutations', title: 'Quick-Create Pre-Fill', api: 'quickCreate', enabled: ai?.quick_create === true },
        { code: 'FEAT-21', group: 'mutations', title: 'Compare Rows Modal', api: 'compareRows', enabled: caps.multi_sort !== undefined },
        { code: 'FEAT-22', group: 'layout', title: 'View Mode Switch', api: 'viewSwitch', enabled: ai?.view_navigation === true },
        { code: 'FEAT-23', group: 'experience', title: 'Multi-Turn Refinement', api: 'conversational', enabled: ai !== null },
        { code: 'FEAT-24', group: 'insights', title: 'Outlier Investigation', api: 'outliers', enabled: ai?.outlier_investigation === true },
        { code: 'FEAT-25', group: 'layout', title: 'Layout & Density Adjustments', api: 'layout', enabled: ai?.column_layout === true },
        { code: 'FEAT-26', group: 'layout', title: 'Row Detail & Link Bus', api: 'rowDrillDown', enabled: ai?.row_drill_down != null },
        { code: 'FEAT-27', group: 'mutations', title: 'Approval Queue Triage', api: 'approvalTriage', enabled: ai?.approval_triage === true },
        { code: 'FEAT-28', group: 'insights', title: 'Empty-State Diagnostics', api: 'diagnostics', enabled: ai?.diagnostics === true },
        { code: 'FEAT-29', group: 'insights', title: 'What-If Simulator', api: 'whatIf', enabled: ai?.what_if_simulation === true },
        { code: 'FEAT-30', group: 'insights', title: 'Executive Brief Summary', api: 'summary', enabled: ai?.copyable_brief === true },
        { code: 'FEAT-31', group: 'experience', title: 'Prompt Library', api: 'promptLibrary', enabled: ai?.prompt_library?.enabled === true },
        { code: 'FEAT-32', group: 'authoring', title: 'Dynamic Chart Composer', api: 'chartComposer', enabled: ai?.chart_composer === true },
        { code: 'FEAT-33', group: 'experience', title: 'Multi-Language & RTL', api: 'i18n / RTL', enabled: ai !== null },
        { code: 'FEAT-34', group: 'experience', title: 'Voice Query Input', api: 'Web Speech API', enabled: ai?.voice_input === true },
        { code: 'FEAT-35', group: 'insights', title: 'Per-Tenant & User Token Budgets', api: 'tokenBudgets', enabled: props.aiTokenUsageSummary.enabled },
        { code: 'FEAT-44', group: 'authoring', title: 'Intent-Routed Two-Stage Schemas', api: 'intentRouting', enabled: ai?.intent_routing === true },
        { code: 'FEAT-45', group: 'mutations', title: 'Compound Proposals & Highlights', api: 'compoundActions', enabled: ai !== null },
        { code: 'FEAT-46', group: 'insights', title: 'Unit Grounding & Hints', api: 'groundingHints', enabled: ai !== null },
        { code: 'FEAT-47', group: 'insights', title: 'Pre-Execution Dry-Run Preview', api: 'dryRunPreview', enabled: ai !== null },
        { code: 'FEAT-48', group: 'insights', title: 'Model Tiers, Telemetry & Evals', api: 'tabula:ai-eval', enabled: props.aiObservabilitySummary.telemetry_enabled },
    ]
})

const filteredCapabilities = computed(() => {
    const q = searchQuery.value.trim().toLowerCase()
    return capabilityEntries.value.filter((entry) => {
        if (activeGroup.value !== 'all' && entry.group !== activeGroup.value) {
            return false
        }
        if (q === '') {
            return true
        }
        return (
            entry.code.toLowerCase().includes(q) ||
            entry.title.toLowerCase().includes(q) ||
            entry.api.toLowerCase().includes(q)
        )
    })
})

const modelTierEntries = computed(() => Object.entries(props.aiObservabilitySummary.model_tiers))

function percentUsed(used: number, limit: number): number {
    if (limit <= 0) {
        return 0
    }
    return Math.min(100, Math.round((used / limit) * 100))
}
</script>

<template>
    <Head title="AI Budgets &amp; Capabilities — Tabula Showcase" />

    <section class="space-y-5">
        <header class="space-y-1">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h1 class="text-xl font-semibold tracking-tight text-slate-900">
                    AI Token Budgets, Telemetry &amp; Capability Schema
                </h1>
                <Link
                    href="/demo/ai-assistant"
                    class="inline-flex min-h-7 items-center rounded-md border border-indigo-200 bg-indigo-50 px-2.5 py-0.5 text-xs font-medium text-indigo-800 hover:bg-indigo-100"
                >
                    &larr; Back to Interactive AI Assistant
                </Link>
            </div>
            <p class="max-w-3xl text-sm text-slate-600">
                Per-tenant and per-user daily token quotas (FEAT-35), model tier routing and <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">tabula:ai-eval</code> harness (FEAT-48), plus searchable FEAT-12..FEAT-48 capability registry.
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.aiObservability" />

        <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
            <section
                data-testid="ai-token-budget-panel"
                aria-label="AI token budget and metering"
                class="space-y-3 rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:p-5"
            >
                <div class="flex items-center justify-between">
                    <h2 class="text-sm font-semibold text-slate-900">Token Budget &amp; Metering (FEAT-35)</h2>
                    <span class="rounded-full bg-indigo-50 px-2 py-0.5 font-mono text-[11px] font-semibold text-indigo-800">
                        {{ props.aiTokenUsageSummary.tenant_scope }} · {{ props.aiTokenUsageSummary.request_count }} reqs
                    </span>
                </div>

                <div class="space-y-3 text-xs">
                    <div>
                        <div class="mb-1 flex justify-between text-slate-700">
                            <span>User Daily Tokens</span>
                            <span class="font-mono font-semibold">
                                {{ props.aiTokenUsageSummary.user_daily_used }} / {{ props.aiTokenUsageSummary.user_daily_limit }}
                            </span>
                        </div>
                        <div class="h-2 w-full overflow-hidden rounded-full bg-slate-100">
                            <div
                                class="h-full bg-indigo-600 transition-all"
                                :style="{ width: `${percentUsed(props.aiTokenUsageSummary.user_daily_used, props.aiTokenUsageSummary.user_daily_limit)}%` }"
                            />
                        </div>
                    </div>

                    <div>
                        <div class="mb-1 flex justify-between text-slate-700">
                            <span>Tenant Daily Pool</span>
                            <span class="font-mono font-semibold">
                                {{ props.aiTokenUsageSummary.tenant_daily_used }} / {{ props.aiTokenUsageSummary.tenant_daily_limit }}
                            </span>
                        </div>
                        <div class="h-2 w-full overflow-hidden rounded-full bg-slate-100">
                            <div
                                class="h-full bg-emerald-600 transition-all"
                                :style="{ width: `${percentUsed(props.aiTokenUsageSummary.tenant_daily_used, props.aiTokenUsageSummary.tenant_daily_limit)}%` }"
                            />
                        </div>
                    </div>

                    <p v-if="props.aiTokenUsageSummary.warning_threshold_percent !== null" class="text-slate-500">
                        Warning threshold triggers at {{ props.aiTokenUsageSummary.warning_threshold_percent }}% quota utilization.
                    </p>
                </div>
            </section>

            <section
                data-testid="ai-model-tier-panel"
                aria-label="AI model tier routing, telemetry, and evaluation harness"
                class="space-y-3 rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:p-5"
            >
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 class="text-sm font-semibold text-slate-900">Model Tiers &amp; Eval Harness (FEAT-48)</h2>
                    <div class="flex items-center gap-1.5">
                        <span
                            data-testid="ai-telemetry-status"
                            class="rounded-full px-2 py-0.5 font-mono text-[11px] font-semibold ring-1 ring-inset"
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
                            class="rounded-full px-2 py-0.5 font-mono text-[11px] font-semibold ring-1 ring-inset"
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

                <div class="flex flex-wrap gap-1.5">
                    <span
                        v-for="[capability, tier] in modelTierEntries"
                        :key="capability"
                        data-testid="ai-model-tier-badge"
                        class="inline-flex items-center gap-1 rounded-md border border-slate-200 bg-slate-50 px-2 py-0.5 font-mono text-[11px] text-slate-800"
                    >
                        <span class="font-semibold text-indigo-800">{{ capability }}</span>
                        <span class="text-slate-400">&rarr;</span>
                        <span>{{ tier }}</span>
                    </span>
                </div>

                <div class="rounded-lg border border-slate-200 bg-slate-50/70 p-3 text-xs">
                    <div class="flex items-center justify-between font-medium text-slate-800">
                        <span>Golden Eval Harness</span>
                        <span class="font-mono text-slate-600">{{ props.aiObservabilitySummary.eval_cases_count }} cases</span>
                    </div>
                    <code class="mt-1 block font-mono text-[11px] text-indigo-800">
                        {{ props.aiObservabilitySummary.eval_command }}
                    </code>
                    <p class="mt-0.5 font-mono text-[11px] text-slate-500">
                        {{ props.aiObservabilitySummary.eval_dataset_path }}
                    </p>
                </div>
            </section>
        </div>

        <section
            data-testid="ai-capabilities-explorer"
            aria-label="Searchable AI capability schema explorer"
            class="space-y-3 rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:p-5"
        >
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="flex flex-wrap gap-1.5">
                    <button
                        v-for="group in GROUP_FILTERS"
                        :key="group.key"
                        type="button"
                        :data-capability-group="group.key"
                        :aria-pressed="activeGroup === group.key"
                        class="rounded-md border px-2.5 py-1 text-xs font-medium transition-colors"
                        :class="
                            activeGroup === group.key
                                ? 'border-indigo-600 bg-indigo-600 text-white'
                                : 'border-slate-200 bg-slate-50 text-slate-700 hover:bg-slate-100'
                        "
                        @click="activeGroup = group.key"
                    >
                        {{ group.label }}
                    </button>
                </div>

                <input
                    v-model="searchQuery"
                    type="search"
                    aria-label="Search AI capabilities"
                    placeholder="Filter FEAT codes or APIs..."
                    class="min-h-8 w-56 rounded-md border border-slate-300 px-2.5 py-1 text-xs"
                />
            </div>

            <div class="grid grid-cols-1 gap-2.5 md:grid-cols-2 xl:grid-cols-3">
                <article
                    v-for="entry in filteredCapabilities"
                    :key="entry.code"
                    :data-ai-capability="entry.code"
                    class="flex items-center justify-between gap-2 rounded-lg border border-slate-200 bg-slate-50/70 p-3 text-xs"
                >
                    <div class="min-w-0">
                        <div class="font-semibold text-slate-900">{{ entry.code }} · {{ entry.title }}</div>
                        <code class="font-mono text-[11px] text-slate-600">{{ entry.api }}</code>
                    </div>
                    <span
                        class="shrink-0 rounded-full px-2 py-0.5 font-mono text-[10px] font-semibold"
                        :class="
                            entry.enabled
                                ? 'bg-emerald-50 text-emerald-800 ring-1 ring-inset ring-emerald-200'
                                : 'bg-slate-100 text-slate-500'
                        "
                    >
                        {{ entry.enabled ? 'Active' : 'Schema Off' }}
                    </span>
                </article>
            </div>
        </section>

        <section
            data-testid="ai-multilang-voice-guide"
            aria-label="Multi-language RTL and voice input capabilities"
            class="rounded-xl border border-slate-200 bg-white p-4 text-xs shadow-2xs"
        >
            <h2 class="font-semibold text-slate-900">Multi-Language RTL &amp; Browser Voice Input (FEAT-33, FEAT-34)</h2>
            <p class="mt-1 text-slate-600">
                Ask AI adapts directional copy in RTL locales via Tailwind logical properties and integrates optional browser Web Speech dictation directly into the prompt bar.
            </p>
        </section>
    </section>
</template>

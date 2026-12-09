<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, defineAsyncComponent, nextTick, shallowRef, useTemplateRef, watch } from 'vue'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import { buildProposalChipKey, hasNonEmptyQueryPatch } from '../composables/useTableAi'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type { AiProposedChip } from '../types/wire'

const TableAiRowDrillDownPreview = defineAsyncComponent(
    () => import('@tabula/components/TableAiRowDrillDownPreview.vue'),
)
const TableAiDiagnosticsPanel = defineAsyncComponent(
    () => import('@tabula/components/TableAiDiagnosticsPanel.vue'),
)
const TableAiChartPreview = defineAsyncComponent(() => import('./TableAiChartPreview.vue'))

const props = defineProps<{
    table: UseServerTableReturn<TCells>
    open: boolean
    mode?: 'query' | 'diagnose' | undefined
    hideDiagnosticsPanel?: boolean | undefined
    ui?: DataTableUiClasses | undefined
}>()

const emit = defineEmits<{
    close: []
    'open-ai-triage': [prompt: string | null]
}>()

const plugin = useTabulaContext()
const sparklesIcon = computed(() => resolveIcon('sparkles', plugin.icons))
const inboxIcon = computed(() => resolveIcon('inbox', plugin.icons))
const closeIcon = computed(() => resolveIcon('x', plugin.icons))
const undoIcon = computed(() => resolveIcon('arrowUturnLeft', plugin.icons))
const checkIcon = computed(() => resolveIcon('check', plugin.icons))
const alertIcon = computed(() => resolveIcon('alertCircle', plugin.icons))
const barChartIcon = computed(() => resolveIcon('barChart', plugin.icons))

const promptInputRef = useTemplateRef<HTMLInputElement>('promptInputEl')
const localPrompt = shallowRef(props.table.ai.prompt.value)

watch(
    () => props.table.ai.prompt.value,
    (nextPrompt) => {
        if (nextPrompt !== localPrompt.value) {
            localPrompt.value = nextPrompt
        }
    },
    { immediate: true, flush: 'sync' },
)

watch(
    [() => props.open, () => props.mode],
    async ([isOpen]) => {
        if (isOpen) {
            await nextTick()
            promptInputRef.value?.focus()
        }
    },
    { immediate: true },
)

const maxPromptLength = computed<number>(
    () => props.table.schema.value.ai?.max_prompt_length ?? 500,
)

const examplePrompts = computed<readonly string[]>(
    () => props.table.schema.value.ai?.example_prompts ?? [],
)

const triageExamplePrompts = computed<readonly string[]>(() =>
    props.table.ai.canTriageApprovals.value
        ? (props.table.schema.value.ai?.approval_triage_example_prompts ?? [])
        : [],
)

const canAskOrDrillDown = computed<boolean>(() => props.table.ai.canOpenAssistant.value)
const canDiagnose = computed<boolean>(() => props.table.ai.canDiagnose.value)
const isDiagnoseMode = computed<boolean>(() => {
    if (!canDiagnose.value) {
        return false
    }
    if (!canAskOrDrillDown.value) {
        return true
    }
    return props.mode === 'diagnose'
})
const isQueryLoading = computed<boolean>(() => props.table.ai.queryStatus.value === 'loading')
const isDiagnosticLoading = computed<boolean>(
    () => props.table.ai.diagnosticStatus.value === 'loading',
)
const isLoading = computed<boolean>(() => isQueryLoading.value || isDiagnosticLoading.value)

const selectedKeysForDiagnostics = computed<string[]>(() =>
    props.table.selectAllMatching.value
        ? props.table.selectedRowsOnPage.value.map((row) => row._key)
        : props.table.selectedKeys.value,
)

const canSubmitDiagnose = computed<boolean>(
    () =>
        canDiagnose.value &&
        !isLoading.value &&
        (localPrompt.value.trim() !== '' || selectedKeysForDiagnostics.value.length > 0),
)

const activeProposal = computed(() => props.table.ai.proposal.value)

const effectiveChartSpec = computed(
    () =>
        props.table.ai.chartPreviewOverride.value?.chart_proposal ??
        activeProposal.value?.chart_proposal ??
        null,
)

const effectiveChartPreview = computed(
    () =>
        props.table.ai.chartPreviewOverride.value?.chart_preview ??
        activeProposal.value?.chart_preview ??
        null,
)

const isChartChipExcluded = computed<boolean>(() => {
    const current = activeProposal.value
    const spec = effectiveChartSpec.value
    if (!current || !spec) {
        return false
    }
    const excluded = props.table.ai.excludedChipKeys.value
    const chartChip = current.applied_chips.find((chip) => chip.type === 'chart')
    const key = chartChip ? buildProposalChipKey(chartChip) : `chart:${spec.key}`
    return excluded.has(key)
})

const hasActiveQueryChips = computed<boolean>(() => {
    const current = activeProposal.value
    if (!current) {
        return false
    }
    const excluded = props.table.ai.excludedChipKeys.value
    return (
        current.applied_chips.some(
            (chip) => chip.type !== 'chart' && !excluded.has(buildProposalChipKey(chip)),
        ) || Object.keys(props.table.ai.stagedChartFilters.value).length > 0
    )
})

const hasUnchippedPatch = computed<boolean>(() => {
    const current = activeProposal.value
    if (!current || !current.applied_chips.every((chip) => chip.type === 'chart')) {
        return false
    }
    return hasNonEmptyQueryPatch(current.patch)
})

const isChartBlocked = computed<boolean>(
    () => effectiveChartPreview.value?.currency_status === 'blocked',
)

const hasActiveChart = computed<boolean>(
    () =>
        effectiveChartSpec.value !== null &&
        effectiveChartPreview.value !== null &&
        !isChartChipExcluded.value &&
        !isChartBlocked.value,
)

const hasMatchedDrillDown = computed<boolean>(() =>
    Boolean(
        activeProposal.value?.row_drill_down?.matched &&
            activeProposal.value.row_drill_down.target !== null,
    ),
)

const hasApplicableChanges = computed<boolean>(
    () =>
        hasActiveQueryChips.value ||
        hasUnchippedPatch.value ||
        hasActiveChart.value ||
        hasMatchedDrillDown.value,
)

const applyButtonLabel = computed<string>(() => {
    const s = props.table.schema.value
    const current = activeProposal.value
    if (!hasMatchedDrillDown.value || !current?.row_drill_down) {
        return translate(s, plugin.t, 'ai.apply')
    }
    const action = current.row_drill_down.rule.action
    const withQuery = hasActiveQueryChips.value || hasUnchippedPatch.value || hasActiveChart.value
    if (action === 'open_detail') {
        return translate(
            s,
            plugin.t,
            withQuery ? 'ai.drill_down_cta_apply_and_open' : 'ai.drill_down_cta_open',
        )
    }
    if (action === 'focus_link_bus') {
        return translate(
            s,
            plugin.t,
            withQuery ? 'ai.drill_down_cta_apply_and_focus' : 'ai.drill_down_cta_focus',
        )
    }
    return translate(
        s,
        plugin.t,
        withQuery ? 'ai.drill_down_cta_apply_and_both' : 'ai.drill_down_cta_both',
    )
})

const appliedDrillDownNotice = computed<string | null>(() => {
    const summary = props.table.ai.lastAppliedDrillDownSummary.value
    if (!summary) {
        return null
    }
    const s = props.table.schema.value
    let base: string
    if (summary.action === 'open_detail') {
        base = translate(s, plugin.t, 'ai.drill_down_applied_opened', {
            label: summary.primaryLabel,
        })
    } else if (summary.action === 'focus_link_bus') {
        base = translate(s, plugin.t, 'ai.drill_down_applied_focused', {
            label: summary.primaryLabel,
        })
    } else {
        base = translate(s, plugin.t, 'ai.drill_down_applied_both', {
            label: summary.primaryLabel,
        })
    }

    const detailSuffix = summary.subTableLabel ?? summary.detailTabLabel
    const withDetail = detailSuffix ? `${base} — ${detailSuffix}` : base
    if (
        (summary.action === 'focus_link_bus' || summary.action === 'both') &&
        summary.linkedTargets.length > 0
    ) {
        return `${withDetail} (${summary.linkedTargets.join(', ')})`
    }
    return withDetail
})

const undoButtonLabel = computed<string>(() => {
    const s = props.table.schema.value
    return props.table.ai.lastAppliedDrillDownSummary.value !== null
        ? translate(s, plugin.t, 'ai.drill_down_undo_close')
        : translate(s, plugin.t, 'ai.undo')
})

const justUndidDrillDown = shallowRef(false)
watch(
    () => [props.table.ai.queryStatus.value, props.table.ai.lastAppliedDrillDownSummary.value] as const,
    ([status], [prevStatus, prevSummary]) => {
        if (status === 'idle' && prevStatus === 'applied' && prevSummary !== null) {
            justUndidDrillDown.value = true
        } else if (status !== 'idle') {
            justUndidDrillDown.value = false
        }
    },
)

const promptPlaceholder = computed<string>(() =>
    translate(
        props.table.schema.value,
        plugin.t,
        props.table.ai.canChartComposer.value
            ? 'ai.ask_placeholder_charts'
            : 'ai.ask_placeholder',
    ),
)
const liveAnnouncement = computed<string>(() => {
    const status = props.table.ai.queryStatus.value
    const s = props.table.schema.value
    if (status === 'loading') {
        return translate(s, plugin.t, 'ai.loading_query')
    }
    if (status === 'proposal' && activeProposal.value !== null) {
        const matchedTarget =
            activeProposal.value.row_drill_down?.matched
                ? activeProposal.value.row_drill_down.target
                : null
        if (matchedTarget !== null) {
            return `Matched ${matchedTarget.primary_label}. ${activeProposal.value.explanation}`
        }
        return activeProposal.value.explanation
    }
    if (status === 'applied') {
        if (appliedDrillDownNotice.value !== null) {
            return props.table.ai.lastAppliedDrillDownSummary.value?.openedViaFallbackDrawer
                ? `${appliedDrillDownNotice.value}. ${translate(s, plugin.t, 'ai.drill_down_off_page_drawer_note')}`
                : appliedDrillDownNotice.value
        }
        return translate(s, plugin.t, 'ai.applied_notice')
    }
    if (status === 'idle' && justUndidDrillDown.value) {
        return translate(s, plugin.t, 'ai.drill_down_undone')
    }
    if (status === 'error' && props.table.ai.queryError.value) {
        return props.table.ai.queryError.value
    }
    return ''
})

function isChipExcluded(chip: AiProposedChip): boolean {
    return props.table.ai.excludedChipKeys.value.has(buildProposalChipKey(chip))
}

function onToggleChip(chip: AiProposedChip): void {
    props.table.ai.toggleProposalChip(buildProposalChipKey(chip))
}

function onPromptInput(event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLInputElement)) {
        return
    }
    const maxLen = maxPromptLength.value
    const value = maxLen > 0 && target.value.length > maxLen
        ? target.value.slice(0, maxLen)
        : target.value
    if (value !== target.value) {
        target.value = value
    }
    localPrompt.value = value
    props.table.ai.setPrompt(value)
}

function onQuery(): void {
    if (isLoading.value || !canAskOrDrillDown.value || localPrompt.value.trim() === '') {
        return
    }
    void props.table.ai.submitAiQuery(localPrompt.value)
}

function onSubmit(): void {
    if (isLoading.value) {
        return
    }
    if (isDiagnoseMode.value) {
        if (canSubmitDiagnose.value) {
            onDiagnose()
        }
        return
    }
    onQuery()
}

function onDiagnose(): void {
    if (!canSubmitDiagnose.value) {
        return
    }
    void props.table.ai.diagnosePrompt(localPrompt.value, selectedKeysForDiagnostics.value)
}

function onSelectExample(example: string): void {
    const maxLen = maxPromptLength.value
    const clamped = maxLen > 0 && example.length > maxLen ? example.slice(0, maxLen) : example
    localPrompt.value = clamped
    props.table.ai.setPrompt(clamped)
    void props.table.ai.submitAiQuery(clamped)
}

function onSelectTriageExample(example: string): void {
    const maxLen = maxPromptLength.value
    const clamped = maxLen > 0 && example.length > maxLen ? example.slice(0, maxLen) : example
    emit('open-ai-triage', clamped.trim() || null)
}

function onOpenTriage(): void {
    emit('open-ai-triage', localPrompt.value.trim() || null)
}

function onRefine(): void {
    promptInputRef.value?.focus()
}

function onDismissProposal(): void {
    props.table.ai.discardAiProposal()
}

function onClose(): void {
    justUndidDrillDown.value = false
    if (isQueryLoading.value || props.table.ai.queryStatus.value === 'proposal') {
        props.table.ai.discardAiProposal()
    }
    if (isDiagnosticLoading.value) {
        props.table.ai.cancelAiRequests()
    }
    emit('close')
}
</script>

<template>
    <div
        v-if="props.open"
        role="region"
        :aria-label="
            translate(
                props.table.schema.value,
                plugin.t,
                isDiagnoseMode ? 'ai.diagnose_open' : 'ai.ask_label',
            )
        "
        data-tabula-ai-assistant-bar
        data-tabula-no-print
        class="border-b border-tabula-border bg-tabula-surface-subtle/60 px-4 py-3 text-start text-tabula-text sm:px-5"
        :class="props.ui?.aiBar"
        @keydown.escape.prevent.stop="onClose"
    >
        <p class="sr-only" aria-live="polite">
            {{ liveAnnouncement }}
        </p>

        <form class="flex flex-wrap items-center gap-2" @submit.prevent="onSubmit">
            <div class="relative min-w-60 flex-1">
                <span
                    class="pointer-events-none absolute inset-y-0 start-0 flex items-center ps-3 text-tabula-accent"
                >
                    <component :is="sparklesIcon" class="h-4 w-4" />
                </span>
                <input
                    ref="promptInputEl"
                    type="text"
                    data-tabula-ai-prompt-input
                    :value="localPrompt"
                    :maxlength="maxPromptLength"
                    :placeholder="
                        isDiagnoseMode
                            ? translate(
                                  props.table.schema.value,
                                  plugin.t,
                                  'ai.diagnose_placeholder',
                              )
                            : promptPlaceholder
                    "
                    :aria-label="
                        translate(
                            props.table.schema.value,
                            plugin.t,
                            isDiagnoseMode ? 'ai.diagnose_open' : 'ai.ask_label',
                        )
                    "
                    class="min-h-9 w-full rounded-md border border-tabula-border bg-tabula-surface ps-9 pe-16 py-1.5 text-sm text-tabula-text placeholder:text-tabula-muted focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-0"
                    @input="onPromptInput"
                />
                <span
                    data-tabula-ai-char-count
                    class="pointer-events-none absolute inset-y-0 end-0 flex items-center pe-2.5 text-[11px] tabular-nums text-tabula-muted"
                >
                    {{ localPrompt.length }}/{{ maxPromptLength }}
                </span>
            </div>

            <button
                v-if="isLoading"
                type="button"
                data-tabula-ai-cancel
                class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="props.table.ai.cancelAiRequests()"
            >
                {{ translate(props.table.schema.value, plugin.t, 'ai.cancel') }}
            </button>
            <template v-else>
                <button
                    v-if="canAskOrDrillDown"
                    :type="isDiagnoseMode ? 'button' : 'submit'"
                    data-tabula-ai-submit
                    :disabled="localPrompt.trim() === ''"
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md px-3.5 py-1.5 text-xs font-medium focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-50"
                    :class="
                        isDiagnoseMode
                            ? 'border border-tabula-border bg-tabula-surface text-tabula-text hover:bg-tabula-surface-subtle'
                            : 'bg-tabula-accent text-white hover:opacity-90'
                    "
                    @click="isDiagnoseMode ? onQuery() : undefined"
                >
                    <component :is="sparklesIcon" v-if="!isDiagnoseMode" class="h-3.5 w-3.5" />
                    <span>{{ translate(props.table.schema.value, plugin.t, 'ai.submit') }}</span>
                </button>
                <button
                    v-if="canDiagnose"
                    :type="isDiagnoseMode ? 'submit' : 'button'"
                    data-tabula-ai-diagnose-trigger
                    :disabled="!canSubmitDiagnose"
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md px-3 py-1.5 text-xs font-medium focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-50"
                    :class="
                        isDiagnoseMode
                            ? 'bg-tabula-accent text-white hover:opacity-90'
                            : 'border border-tabula-border bg-tabula-surface text-tabula-text hover:bg-tabula-surface-subtle'
                    "
                    @click="!isDiagnoseMode ? onDiagnose() : undefined"
                >
                    <component :is="sparklesIcon" v-if="isDiagnoseMode" class="h-3.5 w-3.5" />
                    <span>{{ translate(props.table.schema.value, plugin.t, 'ai.diagnose_trigger') }}</span>
                </button>
            </template>

            <button
                v-if="props.table.ai.canTriageApprovals.value"
                type="button"
                data-tabula-ai-triage-trigger
                class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="onOpenTriage"
            >
                <component :is="inboxIcon" class="h-3.5 w-3.5 text-tabula-accent" />
                <span>{{ translate(props.table.schema.value, plugin.t, 'ai.triage_label') }}</span>
            </button>

            <button
                type="button"
                data-tabula-ai-close
                :aria-label="translate(props.table.schema.value, plugin.t, 'actions.close')"
                class="inline-flex min-h-9 min-w-9 items-center justify-center rounded-md text-tabula-muted hover:bg-tabula-surface hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="onClose"
            >
                <component :is="closeIcon" class="h-4 w-4" />
            </button>
        </form>

        <div
            v-if="
                canAskOrDrillDown &&
                !isDiagnoseMode &&
                localPrompt.trim() === '' &&
                (examplePrompts.length > 0 || triageExamplePrompts.length > 0) &&
                props.table.ai.queryStatus.value !== 'proposal'
            "
            class="mt-2 flex flex-wrap items-center gap-1.5"
        >
            <button
                v-for="example in examplePrompts"
                :key="example"
                type="button"
                data-tabula-ai-example-prompt
                class="inline-flex min-h-7 items-center rounded-full border border-tabula-border bg-tabula-surface px-2.5 py-0.5 text-xs text-tabula-muted transition-colors hover:border-tabula-accent hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="onSelectExample(example)"
            >
                {{ example }}
            </button>
            <button
                v-for="example in triageExamplePrompts"
                :key="`triage:${example}`"
                type="button"
                data-tabula-ai-triage-example-prompt
                class="inline-flex min-h-7 items-center gap-1 rounded-full border border-tabula-accent/40 bg-tabula-accent/5 px-2.5 py-0.5 text-xs text-tabula-accent transition-colors hover:border-tabula-accent hover:bg-tabula-accent/10 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="onSelectTriageExample(example)"
            >
                <component :is="inboxIcon" class="h-3 w-3 shrink-0" />
                <span>{{ example }}</span>
            </button>
        </div>

        <p
            v-if="isQueryLoading"
            data-tabula-ai-loading
            class="mt-2 text-xs text-tabula-muted"
        >
            {{ translate(props.table.schema.value, plugin.t, 'ai.loading_query') }}
        </p>

        <div
            v-if="props.table.ai.queryError.value"
            role="alert"
            data-tabula-ai-error
            class="mt-2 rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-tabula-danger dark:border-rose-800/70 dark:bg-rose-950/40"
        >
            <p class="font-medium">
                {{ props.table.ai.queryError.value }}
            </p>
            <p
                v-if="props.table.ai.queryErrorDetail.value"
                data-tabula-ai-error-detail
                class="mt-1 break-words font-mono text-[11px] opacity-90"
            >
                {{ props.table.ai.queryErrorDetail.value }}
            </p>
        </div>

        <div
            v-if="props.table.ai.queryStatus.value === 'proposal' && activeProposal !== null"
            data-tabula-ai-proposal
            class="mt-3 rounded-tabula border border-tabula-border bg-tabula-surface p-3 shadow-2xs"
            :class="props.ui?.aiProposal"
        >
            <div class="flex flex-wrap items-start justify-between gap-2">
                <p class="text-xs font-medium text-tabula-text">
                    {{ activeProposal.explanation }}
                </p>
                <span
                    data-tabula-ai-confidence
                    class="inline-flex shrink-0 items-center rounded-full bg-tabula-accent/15 px-2 py-0.5 text-[11px] font-medium text-tabula-accent"
                >
                    {{
                        translate(props.table.schema.value, plugin.t, 'ai.confidence', {
                            percent: Math.round(activeProposal.confidence * 100),
                        })
                    }}
                </span>
            </div>

            <div
                v-if="activeProposal.applied_chips.length > 0"
                class="mt-2.5 flex flex-wrap items-center gap-1.5"
            >
                <button
                    v-for="chip in activeProposal.applied_chips"
                    :key="buildProposalChipKey(chip)"
                    type="button"
                    :data-tabula-ai-proposal-chip="buildProposalChipKey(chip)"
                    :data-tabula-ai-chip-kind="chip.type"
                    :aria-pressed="!isChipExcluded(chip)"
                    class="inline-flex min-h-7 items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-xs transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    :class="
                        isChipExcluded(chip)
                            ? 'border-tabula-border bg-tabula-surface-subtle text-tabula-muted line-through opacity-65'
                            : 'border-tabula-accent bg-tabula-accent/10 text-tabula-text'
                    "
                    @click="onToggleChip(chip)"
                >
                    <component
                        :is="barChartIcon"
                        v-if="chip.type === 'chart'"
                        class="h-3.5 w-3.5 shrink-0 text-tabula-accent"
                    />
                    <span class="font-medium text-tabula-muted">{{ chip.label }}:</span>
                    <span>{{ chip.value_label }}</span>
                </button>
            </div>

            <TableAiRowDrillDownPreview
                v-if="activeProposal.row_drill_down != null"
                :schema="props.table.schema.value"
                :proposal="activeProposal.row_drill_down"
                :linked-target-tables="props.table.ai.linkedTargetTables.value"
                :ui="props.ui"
                class="mt-2.5"
            />

            <TableAiChartPreview
                v-if="
                    effectiveChartSpec !== null &&
                    effectiveChartPreview !== null &&
                    !isChartChipExcluded
                "
                :table="props.table"
                :spec="effectiveChartSpec"
                :preview="effectiveChartPreview"
            />

            <div
                v-if="activeProposal.dropped_fields.length > 0 || activeProposal.ambiguities.length > 0"
                data-tabula-ai-dropped-warning
                class="mt-2.5 space-y-1 rounded-md border border-amber-300 bg-amber-50/80 px-3 py-2 text-xs text-amber-900 dark:border-amber-700/70 dark:bg-amber-950/40 dark:text-amber-200"
            >
                <p v-if="activeProposal.dropped_fields.length > 0" class="flex items-start gap-1.5 font-medium">
                    <component :is="alertIcon" class="mt-0.5 h-3.5 w-3.5 shrink-0" />
                    <span>
                        {{
                            translate(props.table.schema.value, plugin.t, 'ai.dropped_fields_notice', {
                                fields: activeProposal.dropped_fields.join(', '),
                            })
                        }}
                    </span>
                </p>
                <ul v-if="activeProposal.ambiguities.length > 0" class="list-disc space-y-0.5 ps-5">
                    <li v-for="(amb, idx) in activeProposal.ambiguities" :key="idx">
                        {{ amb }}
                    </li>
                </ul>
            </div>

            <div class="mt-3 flex flex-wrap items-center gap-2">
                <button
                    type="button"
                    data-tabula-ai-apply
                    :disabled="!hasApplicableChanges"
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md bg-tabula-accent px-3 py-1.5 text-xs font-medium text-white hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="void props.table.ai.applyAiProposal()"
                >
                    <component :is="checkIcon" class="h-3.5 w-3.5" />
                    <span>{{ applyButtonLabel }}</span>
                </button>
                <button
                    type="button"
                    data-tabula-ai-refine
                    class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onRefine"
                >
                    {{ translate(props.table.schema.value, plugin.t, 'ai.refine') }}
                </button>
                <button
                    type="button"
                    data-tabula-ai-dismiss
                    class="inline-flex min-h-9 items-center rounded-md px-2.5 py-1.5 text-xs font-medium text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onDismissProposal"
                >
                    {{ translate(props.table.schema.value, plugin.t, 'ai.dismiss') }}
                </button>
            </div>
        </div>

        <div
            v-else-if="props.table.ai.queryStatus.value === 'applied'"
            data-tabula-ai-applied-banner
            class="mt-2.5 flex flex-wrap items-center justify-between gap-2 rounded-md border border-tabula-border bg-tabula-surface px-3 py-2 text-xs"
        >
            <div class="min-w-0 flex-1">
                <template v-if="appliedDrillDownNotice !== null">
                    <span class="font-medium text-tabula-text">
                        {{ appliedDrillDownNotice }}
                    </span>
                    <span
                        v-if="props.table.ai.lastAppliedDrillDownSummary.value?.openedViaFallbackDrawer"
                        data-tabula-ai-off-page-note
                        class="ms-2 inline-flex items-center rounded-full bg-tabula-surface-subtle px-2 py-0.5 text-[11px] text-tabula-muted"
                    >
                        {{ translate(props.table.schema.value, plugin.t, 'ai.drill_down_off_page_drawer_note') }}
                    </span>
                </template>
                <template v-else>
                    <span class="font-medium text-tabula-text">
                        {{ translate(props.table.schema.value, plugin.t, 'ai.applied_notice') }}
                    </span>
                    <span
                        v-if="props.table.ai.lastAppliedExplanation.value"
                        class="ms-2 text-tabula-muted"
                    >
                        {{ props.table.ai.lastAppliedExplanation.value }}
                    </span>
                </template>
            </div>
            <button
                type="button"
                data-tabula-ai-undo
                class="inline-flex min-h-9 shrink-0 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="props.table.ai.undoLastAiQuery()"
            >
                <component :is="undoIcon" class="h-3.5 w-3.5 text-tabula-muted" />
                <span>{{ undoButtonLabel }}</span>
            </button>
        </div>

        <TableAiDiagnosticsPanel
            v-if="!props.hideDiagnosticsPanel && canDiagnose && props.table.ai.diagnosticStatus.value !== 'idle'"
            :table="props.table"
            :ui="props.ui"
        />
    </div>
</template>

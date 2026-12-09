<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, defineAsyncComponent, nextTick, shallowRef, useId, useTemplateRef, watch } from 'vue'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import { buildProposalChipKey } from '../composables/useTableAi'
import {
    normalizeBcp47Locale,
    primaryLanguageSubtag,
    resolveAiTextDirection,
    type ResolvedAiTextDirection,
} from '../utils/locale'
import type {
    AiConversationTurnEntry,
    DataTableUiClasses,
    UseServerTableReturn,
} from '../types/components'
import type { AiProposedChip } from '../types/wire'

const TableAiOutlierCards = defineAsyncComponent(
    () => import('@tabula/components/TableAiOutlierCards.vue'),
)

const props = defineProps<{
    table: UseServerTableReturn<TCells>
    open: boolean
    ui?: DataTableUiClasses | undefined
}>()

const emit = defineEmits<{
    close: []
}>()

const plugin = useTabulaContext()
const sparklesIcon = computed(() => resolveIcon('sparkles', plugin.icons))
const closeIcon = computed(() => resolveIcon('x', plugin.icons))
const undoIcon = computed(() => resolveIcon('arrowUturnLeft', plugin.icons))
const checkIcon = computed(() => resolveIcon('check', plugin.icons))
const alertIcon = computed(() => resolveIcon('alertCircle', plugin.icons))
const chevronDownIcon = computed(() => resolveIcon('chevronDown', plugin.icons))
const refreshIcon = computed(() => resolveIcon('refresh', plugin.icons))

const threadListId = useId()
const promptInputRef = useTemplateRef<HTMLInputElement>('promptInputEl')
const localPrompt = shallowRef(props.table.ai.prompt.value)
const isThreadExpanded = shallowRef(false)
const threadNotice = shallowRef<string | null>(null)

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
    () => props.table.ai.turnCount.value,
    (count) => {
        if (count === 0) {
            isThreadExpanded.value = false
        }
    },
)

watch(
    [() => props.table.ai.queryStatus.value, () => props.table.ai.proposal.value],
    () => {
        threadNotice.value = null
    },
    { flush: 'sync' },
)

watch(
    () => props.open,
    async (isOpen) => {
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

const canQuery = computed<boolean>(() => props.table.ai.canQuery.value)
const canInvestigateOutliers = computed<boolean>(
    () => props.table.ai.canInvestigateOutliers.value,
)
const isLoading = computed<boolean>(() => props.table.ai.queryStatus.value === 'loading')
const isOutlierLoading = computed<boolean>(() => props.table.ai.outlierStatus.value === 'loading')
const isAnyLoading = computed<boolean>(() => isLoading.value || isOutlierLoading.value)

const activeProposal = computed(() => props.table.ai.proposal.value)

const hasActiveThread = computed<boolean>(
    () => props.table.ai.canMultiTurn.value && props.table.ai.turnCount.value > 0,
)

const promptPlaceholder = computed<string>(() =>
    translate(
        props.table.schema.value,
        plugin.t,
        hasActiveThread.value ? 'ai.refine_placeholder' : 'ai.ask_placeholder',
    ),
)

const turnCountLabel = computed<string>(() => {
    const count = props.table.ai.turnCount.value
    const s = props.table.schema.value
    if (count === 1) {
        return translate(s, plugin.t, 'ai.thread_turn_single')
    }
    return translate(s, plugin.t, 'ai.thread_turns_count', { count })
})

const DROPPED_FIELDS_SENTINEL = '\uE000TABULA_DROPPED_FIELDS\uE001'

const proposalTextMeta = computed<ResolvedAiTextDirection>(() =>
    resolveAiTextDirection(
        activeProposal.value?.response_dir,
        activeProposal.value?.response_locale,
        props.table.schema.value.dir,
        props.table.schema.value.locale,
    ),
)

const appliedTextMeta = computed<ResolvedAiTextDirection>(() =>
    resolveAiTextDirection(
        props.table.ai.lastAppliedDir.value,
        props.table.ai.lastAppliedLocale.value,
        props.table.schema.value.dir,
        props.table.schema.value.locale,
    ),
)

const liveAnnouncementMeta = computed<ResolvedAiTextDirection>(() => {
    if (
        threadNotice.value === null &&
        props.table.ai.queryStatus.value === 'proposal' &&
        activeProposal.value !== null
    ) {
        return proposalTextMeta.value
    }
    return {
        lang: normalizeBcp47Locale(props.table.schema.value.locale) ?? 'en',
        dir: props.table.schema.value.dir,
    }
})

const normalizedResponseLocale = computed<string | null>(() =>
    normalizeBcp47Locale(activeProposal.value?.response_locale),
)

const responseLocalePrimary = computed<string | null>(() =>
    primaryLanguageSubtag(normalizedResponseLocale.value),
)

const showResponseLocaleBadge = computed<boolean>(() => {
    if (!props.table.ai.canMultiLanguage.value || responseLocalePrimary.value === null) {
        return false
    }
    const schemaPrimary = primaryLanguageSubtag(props.table.schema.value.locale) ?? 'en'
    return responseLocalePrimary.value !== schemaPrimary
})

const droppedFieldsSegments = computed<string[]>(() => {
    const templateWithSentinel = translate(
        props.table.schema.value,
        plugin.t,
        'ai.dropped_fields_notice',
        { fields: DROPPED_FIELDS_SENTINEL },
    )
    if (templateWithSentinel.includes(DROPPED_FIELDS_SENTINEL)) {
        return templateWithSentinel.split(DROPPED_FIELDS_SENTINEL)
    }
    if (templateWithSentinel.includes(':fields')) {
        return templateWithSentinel.split(':fields')
    }
    return [templateWithSentinel]
})

const allChipsExcluded = computed<boolean>(() => {
    const current = activeProposal.value
    if (!current || current.applied_chips.length === 0) {
        return false
    }
    const excluded = props.table.ai.excludedChipKeys.value
    return current.applied_chips.every((chip) => excluded.has(buildProposalChipKey(chip)))
})

const liveAnnouncement = computed<string>(() => {
    if (threadNotice.value !== null) {
        return threadNotice.value
    }
    const status = props.table.ai.queryStatus.value
    const outlierStatus = props.table.ai.outlierStatus.value
    const s = props.table.schema.value
    if (status === 'loading') {
        return translate(s, plugin.t, 'ai.loading_query')
    }
    if (outlierStatus === 'loading') {
        return translate(s, plugin.t, 'ai.investigate_outliers_loading')
    }
    if (status === 'proposal' && activeProposal.value !== null) {
        return activeProposal.value.explanation
    }
    if (status === 'applied') {
        if (
            props.table.ai.activeOutlierCardId.value !== null &&
            props.table.ai.lastAppliedExplanation.value
        ) {
            return translate(s, plugin.t, 'ai.investigate_outliers_inspecting_notice', {
                title: props.table.ai.lastAppliedExplanation.value,
            })
        }
        return translate(s, plugin.t, 'ai.applied_notice')
    }
    if (status === 'error' && props.table.ai.queryError.value) {
        return props.table.ai.queryError.value
    }
    if (outlierStatus === 'error' && props.table.ai.outlierError.value) {
        return props.table.ai.outlierError.value
    }
    if (outlierStatus === 'ready' && props.table.ai.outlierInvestigation.value !== null) {
        return props.table.ai.outlierInvestigation.value.summary
    }
    return ''
})

function resolveTurnExplanationMeta(turn: AiConversationTurnEntry): ResolvedAiTextDirection {
    return resolveAiTextDirection(
        turn.response_dir,
        turn.response_locale,
        props.table.schema.value.dir,
        props.table.schema.value.locale,
    )
}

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

function onSubmit(): void {
    if (canQuery.value) {
        if (localPrompt.value.trim() === '' || isLoading.value) {
            return
        }
        threadNotice.value = null
        void props.table.ai.submitAiQuery(localPrompt.value)
        return
    }
    if (canInvestigateOutliers.value && !isOutlierLoading.value) {
        threadNotice.value = null
        const trimmed = localPrompt.value.trim()
        void props.table.ai.requestOutlierInvestigation(trimmed === '' ? null : trimmed)
    }
}

function onInvestigateOutliers(): void {
    if (!canInvestigateOutliers.value || isOutlierLoading.value) {
        return
    }
    threadNotice.value = null
    const trimmed = localPrompt.value.trim()
    void props.table.ai.requestOutlierInvestigation(trimmed === '' ? null : trimmed)
}

function onSelectExample(example: string): void {
    const maxLen = maxPromptLength.value
    const clamped = maxLen > 0 && example.length > maxLen ? example.slice(0, maxLen) : example
    localPrompt.value = clamped
    threadNotice.value = null
    props.table.ai.setPrompt(clamped)
    if (canQuery.value) {
        void props.table.ai.submitAiQuery(clamped)
        return
    }
    if (canInvestigateOutliers.value && !isOutlierLoading.value) {
        void props.table.ai.requestOutlierInvestigation(clamped)
    }
}

function onRefine(): void {
    promptInputRef.value?.focus()
}

function onDismissProposal(): void {
    threadNotice.value = null
    props.table.ai.discardAiProposal()
}

function onUndoLastAiQuery(): void {
    threadNotice.value = null
    props.table.ai.undoLastAiQuery()
}

function onStepBackTurn(turnIndex: number): void {
    props.table.ai.stepBackToTurn(turnIndex)
    threadNotice.value = translate(
        props.table.schema.value,
        plugin.t,
        'ai.turn_undone_notice',
    )
}

function onResetConversation(): void {
    isThreadExpanded.value = false
    props.table.ai.resetConversation()
    threadNotice.value = translate(
        props.table.schema.value,
        plugin.t,
        'ai.conversation_reset_notice',
    )
    promptInputRef.value?.focus()
}

function onClose(): void {
    threadNotice.value = null
    if (isLoading.value || props.table.ai.queryStatus.value === 'proposal') {
        props.table.ai.discardAiProposal()
    }
    if (isOutlierLoading.value) {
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
                canQuery ? 'ai.ask_label' : 'ai.investigate_outliers_label',
            )
        "
        data-tabula-ai-assistant-bar
        data-tabula-no-print
        class="border-b border-tabula-border bg-tabula-surface-subtle/60 px-4 py-3 text-start text-tabula-text sm:px-5"
        :class="props.ui?.aiBar"
        @keydown.escape.prevent.stop="onClose"
    >
        <p
            class="sr-only"
            aria-live="polite"
            :lang="liveAnnouncementMeta.lang"
            :dir="liveAnnouncementMeta.dir"
        >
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
                    dir="auto"
                    data-tabula-ai-prompt-input
                    :value="localPrompt"
                    :maxlength="maxPromptLength"
                    :placeholder="
                        canQuery
                            ? promptPlaceholder
                            : translate(
                                  props.table.schema.value,
                                  plugin.t,
                                  'ai.summary_focus_placeholder',
                              )
                    "
                    :aria-label="
                        translate(
                            props.table.schema.value,
                            plugin.t,
                            canQuery ? 'ai.ask_label' : 'ai.investigate_outliers_label',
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
                v-if="isAnyLoading"
                type="button"
                data-tabula-ai-cancel
                class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="props.table.ai.cancelAiRequests()"
            >
                {{ translate(props.table.schema.value, plugin.t, 'ai.cancel') }}
            </button>
            <button
                v-else-if="canQuery"
                type="submit"
                data-tabula-ai-submit
                :disabled="localPrompt.trim() === ''"
                class="inline-flex min-h-9 items-center gap-1.5 rounded-md bg-tabula-accent px-3.5 py-1.5 text-xs font-medium text-white hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
            >
                <component :is="sparklesIcon" class="h-3.5 w-3.5" />
                <span>{{ translate(props.table.schema.value, plugin.t, 'ai.submit') }}</span>
            </button>

            <button
                v-if="canInvestigateOutliers"
                type="button"
                data-tabula-ai-investigate-outliers
                :disabled="isOutlierLoading"
                class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="onInvestigateOutliers"
            >
                <component :is="sparklesIcon" class="h-3.5 w-3.5 text-tabula-accent" />
                <span>
                    {{
                        translate(
                            props.table.schema.value,
                            plugin.t,
                            'ai.investigate_outliers_label',
                        )
                    }}
                </span>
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
            v-if="hasActiveThread"
            data-tabula-ai-thread
            class="mt-2"
            :class="props.ui?.aiThread"
        >
            <div class="flex flex-wrap items-center gap-2 text-xs">
                <button
                    type="button"
                    data-tabula-ai-thread-toggle
                    :aria-expanded="isThreadExpanded"
                    :aria-controls="threadListId"
                    class="inline-flex min-h-7 items-center gap-1.5 rounded-full border border-tabula-border bg-tabula-surface px-2.5 py-0.5 text-xs font-medium text-tabula-text transition-colors hover:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="isThreadExpanded = !isThreadExpanded"
                >
                    <component
                        :is="chevronDownIcon"
                        class="h-3.5 w-3.5 text-tabula-muted transition-transform"
                        :class="isThreadExpanded ? 'rotate-180' : ''"
                    />
                    <span class="tabular-nums">{{ turnCountLabel }}</span>
                </button>
                <span aria-hidden="true" class="text-tabula-muted">&middot;</span>
                <button
                    type="button"
                    data-tabula-ai-reset-conversation
                    class="inline-flex min-h-7 items-center gap-1 rounded-md px-2 py-0.5 text-xs font-medium text-tabula-muted transition-colors hover:bg-tabula-surface hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onResetConversation"
                >
                    <component :is="refreshIcon" class="h-3.5 w-3.5" />
                    <span>{{ translate(props.table.schema.value, plugin.t, 'ai.reset_conversation') }}</span>
                </button>
            </div>

            <ol
                v-if="isThreadExpanded"
                :id="threadListId"
                data-tabula-ai-thread-list
                class="mt-2 space-y-1.5 rounded-tabula border border-tabula-border bg-tabula-surface p-2"
            >
                <li
                    v-for="(turn, index) in props.table.ai.conversationHistory.value"
                    :key="turn.id"
                    :data-tabula-ai-thread-turn="index"
                    class="flex items-start justify-between gap-2 rounded-md border border-tabula-border/70 bg-tabula-surface-subtle/50 px-2.5 py-1.5 text-xs"
                >
                    <div class="min-w-0 flex-1 space-y-0.5 text-start">
                        <div class="flex items-baseline gap-1.5">
                            <span
                                class="shrink-0 font-mono text-[11px] font-medium tabular-nums text-tabula-accent"
                            >
                                #{{ index + 1 }}
                            </span>
                            <bdi dir="auto" class="break-words font-medium text-tabula-text">
                                {{ turn.prompt }}
                            </bdi>
                        </div>
                        <p
                            :lang="resolveTurnExplanationMeta(turn).lang"
                            :dir="resolveTurnExplanationMeta(turn).dir"
                            class="break-words text-start text-[11px] text-tabula-muted"
                        >
                            {{ turn.applied_explanation }}
                        </p>
                    </div>
                    <button
                        type="button"
                        :data-tabula-ai-turn-undo="index"
                        :aria-label="
                            translate(props.table.schema.value, plugin.t, 'ai.step_back_turn', {
                                turn: index + 1,
                            })
                        "
                        class="inline-flex min-h-7 min-w-7 shrink-0 items-center justify-center rounded-md border border-tabula-border bg-tabula-surface px-2 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="onStepBackTurn(index)"
                    >
                        <component :is="undoIcon" class="h-3.5 w-3.5 text-tabula-muted" />
                    </button>
                </li>
            </ol>

            <p
                v-if="
                    isThreadExpanded &&
                    props.table.ai.turnCount.value >= props.table.ai.maxTurns.value
                "
                data-tabula-ai-thread-limit-notice
                class="mt-1.5 text-[11px] text-tabula-muted"
            >
                {{
                    translate(props.table.schema.value, plugin.t, 'ai.thread_limit_notice', {
                        max: props.table.ai.maxTurns.value,
                    })
                }}
            </p>
        </div>

        <div
            v-if="
                !hasActiveThread &&
                localPrompt.trim() === '' &&
                examplePrompts.length > 0 &&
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
        </div>

        <p
            v-if="isLoading"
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
                <p
                    data-tabula-ai-explanation
                    :lang="proposalTextMeta.lang"
                    :dir="proposalTextMeta.dir"
                    class="text-start text-xs font-medium text-tabula-text"
                >
                    {{ activeProposal.explanation }}
                </p>
                <div class="flex shrink-0 items-center gap-1.5">
                    <span
                        v-if="showResponseLocaleBadge && normalizedResponseLocale !== null && responseLocalePrimary !== null"
                        data-tabula-ai-response-locale
                        :aria-label="
                            translate(props.table.schema.value, plugin.t, 'ai.response_locale_badge', {
                                locale: normalizedResponseLocale,
                            })
                        "
                        class="inline-flex shrink-0 items-center rounded-full border border-tabula-border bg-tabula-surface-subtle px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-tabula-muted"
                    >
                        {{ responseLocalePrimary.toUpperCase() }}
                    </span>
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
                    :aria-pressed="!isChipExcluded(chip)"
                    class="inline-flex min-h-7 items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-xs transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    :class="
                        isChipExcluded(chip)
                            ? 'border-tabula-border bg-tabula-surface-subtle text-tabula-muted line-through opacity-65'
                            : 'border-tabula-accent bg-tabula-accent/10 text-tabula-text'
                    "
                    @click="onToggleChip(chip)"
                >
                    <span class="font-medium text-tabula-muted">{{ chip.label }}:</span>
                    <bdi dir="auto">{{ chip.value_label }}</bdi>
                </button>
            </div>

            <div
                v-if="activeProposal.dropped_fields.length > 0 || activeProposal.ambiguities.length > 0"
                data-tabula-ai-dropped-warning
                class="mt-2.5 space-y-1 rounded-md border border-amber-300 bg-amber-50/80 px-3 py-2 text-xs text-amber-900 dark:border-amber-700/70 dark:bg-amber-950/40 dark:text-amber-200"
            >
                <p
                    v-if="activeProposal.dropped_fields.length > 0"
                    :lang="props.table.schema.value.locale"
                    :dir="props.table.schema.value.dir"
                    class="flex items-start gap-1.5 text-start font-medium"
                >
                    <component :is="alertIcon" class="mt-0.5 h-3.5 w-3.5 shrink-0" />
                    <span>
                        <template v-for="(segment, segIdx) in droppedFieldsSegments" :key="segIdx">
                            {{ segment }}<template
                                v-if="
                                    segIdx < droppedFieldsSegments.length - 1 ||
                                    (droppedFieldsSegments.length === 1 && activeProposal.dropped_fields.length > 0)
                                "
                            ><template v-if="droppedFieldsSegments.length === 1">{{ ' ' }}</template><template v-for="(field, fieldIdx) in activeProposal.dropped_fields" :key="`${segIdx}-${fieldIdx}`"><template v-if="fieldIdx > 0">, </template><bdi dir="ltr">{{ field }}</bdi></template></template>
                        </template>
                    </span>
                </p>
                <ul
                    v-if="activeProposal.ambiguities.length > 0"
                    data-tabula-ai-ambiguities
                    :lang="proposalTextMeta.lang"
                    :dir="proposalTextMeta.dir"
                    class="list-disc space-y-0.5 ps-5 text-start"
                >
                    <li v-for="(amb, idx) in activeProposal.ambiguities" :key="idx">
                        {{ amb }}
                    </li>
                </ul>
            </div>

            <div class="mt-3 flex flex-wrap items-center gap-2">
                <button
                    type="button"
                    data-tabula-ai-apply
                    :disabled="allChipsExcluded"
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md bg-tabula-accent px-3 py-1.5 text-xs font-medium text-white hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="props.table.ai.applyAiProposal()"
                >
                    <component :is="checkIcon" class="h-3.5 w-3.5" />
                    <span>{{ translate(props.table.schema.value, plugin.t, 'ai.apply') }}</span>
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
                <span
                    v-if="
                        props.table.ai.activeOutlierCardId.value !== null &&
                        props.table.ai.lastAppliedExplanation.value
                    "
                    class="font-medium text-tabula-text"
                >
                    {{
                        translate(
                            props.table.schema.value,
                            plugin.t,
                            'ai.investigate_outliers_inspecting_notice',
                            { title: props.table.ai.lastAppliedExplanation.value },
                        )
                    }}
                </span>
                <template v-else>
                    <span class="font-medium text-tabula-text">
                        {{ translate(props.table.schema.value, plugin.t, 'ai.applied_notice') }}
                    </span>
                    <bdi
                        v-if="props.table.ai.lastAppliedExplanation.value"
                        data-tabula-ai-applied-explanation
                        :lang="appliedTextMeta.lang"
                        :dir="appliedTextMeta.dir"
                        class="ms-2 text-tabula-muted"
                    >
                        {{ props.table.ai.lastAppliedExplanation.value }}
                    </bdi>
                </template>
            </div>
            <button
                type="button"
                data-tabula-ai-undo
                class="inline-flex min-h-9 shrink-0 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="onUndoLastAiQuery"
            >
                <component :is="undoIcon" class="h-3.5 w-3.5 text-tabula-muted" />
                <span>{{ translate(props.table.schema.value, plugin.t, 'ai.undo') }}</span>
            </button>
        </div>

        <TableAiOutlierCards
            v-if="canInvestigateOutliers && props.table.ai.outlierStatus.value !== 'idle'"
            :table="props.table"
            :ui="props.ui"
            @inspect="props.table.ai.applyOutlierCard($event)"
        />
    </div>
</template>

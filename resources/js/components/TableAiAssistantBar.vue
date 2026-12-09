<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import {
    computed,
    defineAsyncComponent,
    nextTick,
    shallowRef,
    useId,
    useTemplateRef,
    watch,
    type Component,
} from 'vue'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import {
    buildProposalChipKey,
    countExtractedQuickCreateFields,
    findExcludedModeChip,
    isProposalChipDisabledByExcludedMode,
    isProposalChipEffectivelyExcluded,
    isViewModeDatePaginated,
} from '../composables/useTableAi'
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
    initialMode?: 'query' | 'quick-create' | undefined
}>()

const emit = defineEmits<{
    close: []
    'open-ai-saved-view': [initialPrompt?: string]
    'focus-quick-create': []
    'open-prefill': [kind: 'export' | 'schedule' | 'alert']
}>()

const plugin = useTabulaContext()
const sparklesIcon = computed(() => resolveIcon('sparkles', plugin.icons))
const closeIcon = computed(() => resolveIcon('x', plugin.icons))
const undoIcon = computed(() => resolveIcon('arrowUturnLeft', plugin.icons))
const checkIcon = computed(() => resolveIcon('check', plugin.icons))
const alertIcon = computed(() => resolveIcon('alertCircle', plugin.icons))
const exportPrefillIcon = computed(() => resolveIcon('arrowDownTray', plugin.icons))
const schedulePrefillIcon = computed(() => resolveIcon('clock', plugin.icons))
const alertPrefillIcon = computed(() => resolveIcon('alertCircle', plugin.icons))
const layoutGridIcon = computed(() => resolveIcon('layoutGrid', plugin.icons))
const calendarIcon = computed(() => resolveIcon('calendar', plugin.icons))
const columnsIcon = computed(() => resolveIcon('columns', plugin.icons))
const chevronDownIcon = computed(() => resolveIcon('chevronDown', plugin.icons))
const refreshIcon = computed(() => resolveIcon('refresh', plugin.icons))

const threadListId = useId()
const promptInputRef = useTemplateRef<HTMLInputElement>('promptInputEl')
const localPrompt = shallowRef(props.table.ai.prompt.value)
const localSnippet = shallowRef(props.table.ai.quickCreateSnippet.value)

const canQueryOrPrefill = computed<boolean>(() =>
    Boolean(
        props.table.ai.canQuery.value ||
            props.table.ai.canExportPrefill.value ||
            props.table.ai.canSchedulePrefill.value ||
            props.table.ai.canAlertPrefill.value,
    ),
)
const canInvestigateOutliers = computed<boolean>(
    () => props.table.ai.canInvestigateOutliers.value,
)
const canQuickCreate = computed<boolean>(() => props.table.ai.canQuickCreatePrefill.value)

function resolvePreferredMode(requested?: 'query' | 'quick-create'): 'query' | 'quick-create' {
    const canQueryOrOutliers = canQueryOrPrefill.value || canInvestigateOutliers.value
    if (requested === 'quick-create' && canQuickCreate.value) {
        return 'quick-create'
    }
    if (requested === 'query' && canQueryOrOutliers) {
        return 'query'
    }
    if (canQueryOrOutliers) {
        return 'query'
    }
    if (canQuickCreate.value) {
        return 'quick-create'
    }
    return 'query'
}

const activeMode = shallowRef<'query' | 'quick-create'>(resolvePreferredMode(props.initialMode))
const transitionAnnouncement = shallowRef('')
const hasUndoneLastQuery = shallowRef(false)
const isThreadExpanded = shallowRef(false)
const threadNotice = shallowRef<string | null>(null)

watch(
    () => props.table.ai.queryStatus.value,
    (nextStatus, prevStatus) => {
        if (prevStatus === 'applied' && nextStatus === 'idle') {
            hasUndoneLastQuery.value = true
            transitionAnnouncement.value = ''
        } else if (nextStatus !== 'idle') {
            hasUndoneLastQuery.value = false
            transitionAnnouncement.value = ''
        }
    },
    { flush: 'sync' },
)

watch(
    () => props.open,
    (isOpen) => {
        if (!isOpen) {
            hasUndoneLastQuery.value = false
            transitionAnnouncement.value = ''
            threadNotice.value = null
        }
    },
)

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
    () => props.table.ai.quickCreateSnippet.value,
    (nextSnippet) => {
        if (nextSnippet !== localSnippet.value) {
            localSnippet.value = nextSnippet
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
    () =>
        [
            props.open,
            props.initialMode,
            canQueryOrPrefill.value,
            canInvestigateOutliers.value,
            canQuickCreate.value,
        ] as const,
    async ([isOpen, requestedMode]) => {
        activeMode.value = resolvePreferredMode(requestedMode)
        if (isOpen) {
            await nextTick()
            promptInputRef.value?.focus()
        }
    },
    { immediate: true },
)

const isQuickCreateMode = computed<boolean>(
    () => activeMode.value === 'quick-create' && canQuickCreate.value,
)

const maxPromptLength = computed<number>(
    () => props.table.schema.value.ai?.max_prompt_length ?? 500,
)

const maxQuickCreateLength = computed<number>(
    () => props.table.schema.value.ai?.max_quick_create_snippet_length ?? 2000,
)

const activeMaxLength = computed<number>(() =>
    isQuickCreateMode.value ? maxQuickCreateLength.value : maxPromptLength.value,
)

const activeInputValue = computed<string>(() =>
    isQuickCreateMode.value ? localSnippet.value : localPrompt.value,
)

const activePlaceholder = computed<string>(() => {
    const s = props.table.schema.value
    if (isQuickCreateMode.value) {
        return translate(s, plugin.t, 'ai.quick_create_placeholder')
    }
    if (canQueryOrPrefill.value) {
        return translate(
            s,
            plugin.t,
            hasActiveThread.value ? 'ai.refine_placeholder' : 'ai.ask_placeholder',
        )
    }
    return translate(s, plugin.t, 'ai.summary_focus_placeholder')
})

const activeAriaLabel = computed<string>(() => {
    const s = props.table.schema.value
    if (isQuickCreateMode.value) {
        return translate(s, plugin.t, 'ai.quick_create_mode_label')
    }
    if (canQueryOrPrefill.value) {
        return translate(s, plugin.t, 'ai.ask_label')
    }
    return translate(s, plugin.t, 'ai.investigate_outliers_label')
})

const activeExamples = computed<readonly string[]>(() =>
    isQuickCreateMode.value
        ? (props.table.schema.value.ai?.quick_create_example_snippets ?? [])
        : (props.table.schema.value.ai?.example_prompts ?? []),
)

const isQueryLoading = computed<boolean>(() => props.table.ai.queryStatus.value === 'loading')
const isQuickCreateLoading = computed<boolean>(
    () => props.table.ai.quickCreateStatus.value === 'loading',
)
const isOutlierLoading = computed<boolean>(() => props.table.ai.outlierStatus.value === 'loading')
const isLoading = computed<boolean>(() =>
    isQuickCreateMode.value ? isQuickCreateLoading.value : isQueryLoading.value,
)
const isAnyLoading = computed<boolean>(
    () => isQueryLoading.value || isQuickCreateLoading.value || isOutlierLoading.value,
)

const activeError = computed<string | null>(() =>
    isQuickCreateMode.value
        ? props.table.ai.quickCreateError.value
        : props.table.ai.queryError.value,
)

const activeErrorDetail = computed<string | null>(() =>
    isQuickCreateMode.value
        ? props.table.ai.quickCreateErrorDetail.value
        : props.table.ai.queryErrorDetail.value,
)

const activeProposal = computed(() => props.table.ai.proposal.value)
const activeQuickCreateProposal = computed(() => props.table.ai.quickCreateProposal.value)
const quickCreateMissingFields = computed(() => props.table.ai.quickCreateMissingFields.value)

const quickCreateExtractedCount = computed<number>(() =>
    countExtractedQuickCreateFields(activeQuickCreateProposal.value),
)

const activePrefill = computed(() => activeProposal.value?.prefill ?? null)

const prefillName = computed<string | null>(() => {
    const prefill = activePrefill.value
    if (!prefill) {
        return null
    }
    const rawName = prefill.schedule?.name ?? prefill.alert?.name ?? null
    if (typeof rawName !== 'string') {
        return null
    }
    const trimmed = rawName.trim()
    return trimmed !== '' ? trimmed : null
})

const prefillKindIcon = computed(() => {
    const kind = activePrefill.value?.kind
    if (kind === 'export') {
        return exportPrefillIcon.value
    }
    if (kind === 'schedule') {
        return schedulePrefillIcon.value
    }
    return alertPrefillIcon.value
})

function resolvePrefillKindLabel(kind: 'export' | 'schedule' | 'alert'): string {
    const s = props.table.schema.value
    if (kind === 'export') {
        return translate(s, plugin.t, 'ai.prefill_kind_export')
    }
    if (kind === 'schedule') {
        return translate(s, plugin.t, 'ai.prefill_kind_schedule')
    }
    return translate(s, plugin.t, 'ai.prefill_kind_alert')
}

const prefillKindLabel = computed<string>(() => {
    const kind = activePrefill.value?.kind
    return kind ? resolvePrefillKindLabel(kind) : ''
})

const excludedModeChip = computed<AiProposedChip | null>(() => {
    const current = activeProposal.value
    if (!current) {
        return null
    }
    return findExcludedModeChip(current.applied_chips, props.table.ai.excludedChipKeys.value)
})

const currentModeIsDatePaginated = computed<boolean>(() =>
    isViewModeDatePaginated(props.table.schema.value, props.table.queryState.value.mode),
)

const hasActiveThread = computed<boolean>(
    () => props.table.ai.canMultiTurn.value && props.table.ai.turnCount.value > 0,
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
        !isQuickCreateMode.value &&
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
    return current.applied_chips.every((chip) => isChipEffectivelyExcluded(chip))
})

const applyPrefillCtaLabel = computed<string>(() => {
    const current = activeProposal.value
    const kind = current?.prefill?.kind
    if (!current || !kind) {
        return ''
    }
    const hasQueryChips = current.applied_chips.length > 0 && !allChipsExcluded.value
    const s = props.table.schema.value
    if (kind === 'export') {
        return translate(
            s,
            plugin.t,
            hasQueryChips ? 'ai.apply_and_review_export' : 'ai.review_export',
        )
    }
    if (kind === 'schedule') {
        return translate(
            s,
            plugin.t,
            hasQueryChips ? 'ai.apply_and_review_schedule' : 'ai.review_schedule',
        )
    }
    return translate(
        s,
        plugin.t,
        hasQueryChips ? 'ai.apply_and_review_alert' : 'ai.review_alert',
    )
})

const liveAnnouncement = computed<string>(() => {
    const s = props.table.schema.value
    if (isQuickCreateMode.value) {
        const status = props.table.ai.quickCreateStatus.value
        if (status === 'loading') {
            return translate(s, plugin.t, 'ai.quick_create_loading')
        }
        if (activeQuickCreateProposal.value !== null) {
            if (quickCreateMissingFields.value.length > 0) {
                return translate(s, plugin.t, 'ai.quick_create_missing_summary', {
                    count: quickCreateMissingFields.value.length,
                })
            }
            return translate(s, plugin.t, 'ai.quick_create_ready_summary', {
                count: quickCreateExtractedCount.value,
            })
        }
        if (status === 'error' && props.table.ai.quickCreateError.value) {
            return props.table.ai.quickCreateError.value
        }
        return ''
    }

    if (threadNotice.value !== null) {
        return threadNotice.value
    }
    const status = props.table.ai.queryStatus.value
    const outlierStatus = props.table.ai.outlierStatus.value
    if (status === 'loading') {
        return translate(s, plugin.t, 'ai.loading_query')
    }
    if (outlierStatus === 'loading') {
        return translate(s, plugin.t, 'ai.investigate_outliers_loading')
    }
    if (status === 'proposal' && activeProposal.value !== null) {
        if (activePrefill.value !== null) {
            return `${activeProposal.value.explanation} ${prefillKindLabel.value}. ${translate(s, plugin.t, 'ai.prefill_review_notice')}`
        }
        return activeProposal.value.explanation
    }
    if (transitionAnnouncement.value !== '') {
        return transitionAnnouncement.value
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
    if (status === 'idle' && hasUndoneLastQuery.value) {
        return translate(s, plugin.t, 'ai.undone_notice')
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

function setMode(mode: 'query' | 'quick-create'): void {
    if (mode === 'query' && !canQueryOrPrefill.value && !canInvestigateOutliers.value) {
        return
    }
    if (mode === 'quick-create' && !canQuickCreate.value) {
        return
    }
    activeMode.value = mode
    void nextTick(() => {
        promptInputRef.value?.focus()
    })
}

function isChipDisabledByExcludedMode(chip: AiProposedChip): boolean {
    return isProposalChipDisabledByExcludedMode(
        chip,
        excludedModeChip.value,
        currentModeIsDatePaginated.value,
    )
}

function isChipEffectivelyExcluded(chip: AiProposedChip): boolean {
    return isProposalChipEffectivelyExcluded(
        chip,
        props.table.ai.excludedChipKeys.value,
        excludedModeChip.value,
        currentModeIsDatePaginated.value,
    )
}

function resolveChipIcon(chip: AiProposedChip): Component | null {
    if (chip.type === 'mode') {
        return layoutGridIcon.value
    }
    if (chip.type === 'date_window') {
        return calendarIcon.value
    }
    if (chip.type === 'view_option') {
        return columnsIcon.value
    }
    return null
}

function resolveTurnExplanationMeta(turn: AiConversationTurnEntry): ResolvedAiTextDirection {
    return resolveAiTextDirection(
        turn.response_dir,
        turn.response_locale,
        props.table.schema.value.dir,
        props.table.schema.value.locale,
    )
}

function onToggleChip(chip: AiProposedChip): void {
    if (isChipDisabledByExcludedMode(chip)) {
        return
    }
    props.table.ai.toggleProposalChip(buildProposalChipKey(chip))
}

function onPromptInput(event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLInputElement)) {
        return
    }
    const maxLen = activeMaxLength.value
    const value = maxLen > 0 && target.value.length > maxLen
        ? target.value.slice(0, maxLen)
        : target.value
    if (value !== target.value) {
        target.value = value
    }
    if (isQuickCreateMode.value) {
        localSnippet.value = value
        props.table.ai.setQuickCreateSnippet(value)
    } else {
        localPrompt.value = value
        props.table.ai.setPrompt(value)
    }
}

async function onSubmit(): Promise<void> {
    if (isQuickCreateMode.value) {
        if (localSnippet.value.trim() === '' || isQuickCreateLoading.value) {
            return
        }
        const result = await props.table.ai.submitAiQuickCreate(localSnippet.value)
        if (result !== null) {
            emit('focus-quick-create')
        }
        return
    }
    if (canQueryOrPrefill.value) {
        if (localPrompt.value.trim() === '' || isQueryLoading.value) {
            return
        }
        transitionAnnouncement.value = ''
        threadNotice.value = null
        void props.table.ai.submitAiQuery(localPrompt.value)
        return
    }
    if (canInvestigateOutliers.value && !isOutlierLoading.value) {
        transitionAnnouncement.value = ''
        threadNotice.value = null
        const trimmed = localPrompt.value.trim()
        void props.table.ai.requestOutlierInvestigation(trimmed === '' ? null : trimmed)
    }
}

function onInvestigateOutliers(): void {
    if (!canInvestigateOutliers.value || isOutlierLoading.value) {
        return
    }
    transitionAnnouncement.value = ''
    threadNotice.value = null
    const trimmed = localPrompt.value.trim()
    void props.table.ai.requestOutlierInvestigation(trimmed === '' ? null : trimmed)
}

async function onSelectExample(example: string): Promise<void> {
    const maxLen = activeMaxLength.value
    const clamped = maxLen > 0 && example.length > maxLen ? example.slice(0, maxLen) : example
    if (isQuickCreateMode.value) {
        localSnippet.value = clamped
        props.table.ai.setQuickCreateSnippet(clamped)
        const result = await props.table.ai.submitAiQuickCreate(clamped)
        if (result !== null) {
            emit('focus-quick-create')
        }
        return
    }
    transitionAnnouncement.value = ''
    localPrompt.value = clamped
    threadNotice.value = null
    props.table.ai.setPrompt(clamped)
    if (canQueryOrPrefill.value) {
        void props.table.ai.submitAiQuery(clamped)
        return
    }
    if (canInvestigateOutliers.value && !isOutlierLoading.value) {
        void props.table.ai.requestOutlierInvestigation(clamped)
    }
}

function onApplyAndOpenPrefill(): void {
    const staged = props.table.ai.applyAiProposalAndStagePrefill()
    if (!staged) {
        return
    }
    const kindLabel = resolvePrefillKindLabel(staged.kind)
    const notice = translate(props.table.schema.value, plugin.t, 'ai.prefill_review_notice')
    transitionAnnouncement.value = `${kindLabel}: ${notice}`
    emit('open-prefill', staged.kind)
}

function onApplyFiltersOnly(): void {
    transitionAnnouncement.value = ''
    props.table.ai.applyAiProposal()
}

function onRefine(): void {
    promptInputRef.value?.focus()
}

function onDismissProposal(): void {
    transitionAnnouncement.value = ''
    threadNotice.value = null
    props.table.ai.discardAiProposal()
}

function onUndoLastAiQuery(): void {
    transitionAnnouncement.value = ''
    threadNotice.value = null
    props.table.ai.undoLastAiQuery()
}

function onStepBackTurn(turnIndex: number): void {
    transitionAnnouncement.value = ''
    props.table.ai.stepBackToTurn(turnIndex)
    threadNotice.value = translate(
        props.table.schema.value,
        plugin.t,
        'ai.turn_undone_notice',
    )
}

function onResetConversation(): void {
    isThreadExpanded.value = false
    transitionAnnouncement.value = ''
    props.table.ai.resetConversation()
    threadNotice.value = translate(
        props.table.schema.value,
        plugin.t,
        'ai.conversation_reset_notice',
    )
    promptInputRef.value?.focus()
}

function onOpenSavedView(): void {
    const trimmed = localPrompt.value.trim()
    emit('open-ai-saved-view', trimmed !== '' ? trimmed : undefined)
}

function onClose(): void {
    transitionAnnouncement.value = ''
    threadNotice.value = null
    if (isAnyLoading.value) {
        props.table.ai.cancelAiRequests()
    }
    if (props.table.ai.queryStatus.value === 'proposal') {
        props.table.ai.discardAiProposal()
    }
    emit('close')
}
</script>

<template>
    <div
        v-if="props.open"
        role="region"
        :aria-label="activeAriaLabel"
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

        <div
            v-if="canQuickCreate"
            role="tablist"
            :aria-label="translate(props.table.schema.value, plugin.t, 'ai.ask_label')"
            class="mb-2 inline-flex rounded-md border border-tabula-border bg-tabula-surface p-0.5"
        >
            <button
                v-if="canQueryOrPrefill || canInvestigateOutliers"
                type="button"
                role="tab"
                :aria-selected="!isQuickCreateMode"
                data-tabula-ai-mode-query
                class="inline-flex min-h-8 items-center rounded px-2.5 py-1 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                :class="
                    !isQuickCreateMode
                        ? 'bg-tabula-accent text-white shadow-2xs'
                        : 'text-tabula-muted hover:text-tabula-text'
                "
                @click="setMode('query')"
            >
                {{
                    translate(
                        props.table.schema.value,
                        plugin.t,
                        canQueryOrPrefill ? 'ai.query_mode_label' : 'ai.investigate_outliers_label',
                    )
                }}
            </button>
            <button
                type="button"
                role="tab"
                :aria-selected="isQuickCreateMode"
                data-tabula-ai-mode-quick-create
                class="inline-flex min-h-8 items-center gap-1 rounded px-2.5 py-1 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                :class="
                    isQuickCreateMode
                        ? 'bg-tabula-accent text-white shadow-2xs'
                        : 'text-tabula-muted hover:text-tabula-text'
                "
                @click="setMode('quick-create')"
            >
                <component :is="sparklesIcon" class="h-3 w-3" />
                <span>{{ translate(props.table.schema.value, plugin.t, 'ai.quick_create_mode_label') }}</span>
            </button>
        </div>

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
                    :value="activeInputValue"
                    :maxlength="activeMaxLength"
                    :placeholder="activePlaceholder"
                    :aria-label="activeAriaLabel"
                    class="min-h-9 w-full rounded-md border border-tabula-border bg-tabula-surface ps-9 pe-16 py-1.5 text-sm text-tabula-text placeholder:text-tabula-muted focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-0"
                    @input="onPromptInput"
                />
                <span
                    data-tabula-ai-char-count
                    class="pointer-events-none absolute inset-y-0 end-0 flex items-center pe-2.5 text-[11px] tabular-nums text-tabula-muted"
                >
                    {{ activeInputValue.length }}/{{ activeMaxLength }}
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
                v-else-if="isQuickCreateMode || canQueryOrPrefill"
                type="submit"
                data-tabula-ai-submit
                :disabled="activeInputValue.trim() === ''"
                class="inline-flex min-h-9 items-center gap-1.5 rounded-md bg-tabula-accent px-3.5 py-1.5 text-xs font-medium text-white hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
            >
                <component :is="sparklesIcon" class="h-3.5 w-3.5" />
                <span>
                    {{
                        translate(
                            props.table.schema.value,
                            plugin.t,
                            isQuickCreateMode ? 'ai.quick_create_submit' : 'ai.submit',
                        )
                    }}
                </span>
            </button>

            <button
                v-if="!isQuickCreateMode && props.table.ai?.canSavedViews.value"
                type="button"
                data-tabula-ai-query-to-view
                class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="onOpenSavedView"
            >
                <component :is="sparklesIcon" class="h-3.5 w-3.5 text-tabula-accent" />
                <span>
                    {{
                        translate(
                            props.table.schema.value,
                            plugin.t,
                            'ai.saved_view_save_as_with_ai',
                        )
                    }}
                </span>
            </button>

            <button
                v-if="!isQuickCreateMode && canInvestigateOutliers"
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
            v-if="!isQuickCreateMode && hasActiveThread"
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
                activeInputValue.trim() === '' &&
                activeExamples.length > 0 &&
                (isQuickCreateMode ||
                    (!hasActiveThread && props.table.ai.queryStatus.value !== 'proposal'))
            "
            class="mt-2 flex flex-wrap items-center gap-1.5"
        >
            <button
                v-for="example in activeExamples"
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
            {{
                translate(
                    props.table.schema.value,
                    plugin.t,
                    isQuickCreateMode ? 'ai.quick_create_loading' : 'ai.loading_query',
                )
            }}
        </p>

        <div
            v-if="activeError"
            role="alert"
            data-tabula-ai-error
            class="mt-2 rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-tabula-danger dark:border-rose-800/70 dark:bg-rose-950/40"
        >
            <p class="font-medium">
                {{ activeError }}
            </p>
            <p
                v-if="activeErrorDetail"
                data-tabula-ai-error-detail
                class="mt-1 break-words font-mono text-[11px] opacity-90"
            >
                {{ activeErrorDetail }}
            </p>
        </div>

        <div
            v-if="isQuickCreateMode && activeQuickCreateProposal !== null"
            data-tabula-ai-quick-create-summary
            class="mt-2.5 flex flex-wrap items-center justify-between gap-2 rounded-md border border-tabula-border bg-tabula-surface px-3 py-2 text-xs"
        >
            <div class="min-w-0 flex-1 space-y-0.5">
                <p class="font-medium text-tabula-text">
                    {{
                        quickCreateMissingFields.length > 0
                            ? translate(props.table.schema.value, plugin.t, 'ai.quick_create_missing_summary', {
                                  count: quickCreateMissingFields.length,
                              })
                            : translate(props.table.schema.value, plugin.t, 'ai.quick_create_ready_summary', {
                                  count: quickCreateExtractedCount,
                              })
                    }}
                </p>
                <p class="text-[11px] text-tabula-muted">
                    {{ translate(props.table.schema.value, plugin.t, 'ai.quick_create_review_notice') }}
                </p>
            </div>
            <button
                type="button"
                data-tabula-ai-quick-create-review-cta
                class="inline-flex min-h-9 shrink-0 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="emit('focus-quick-create')"
            >
                <span>{{ translate(props.table.schema.value, plugin.t, 'ai.quick_create_review_cta') }}</span>
            </button>
        </div>

        <div
            v-if="!isQuickCreateMode && props.table.ai.queryStatus.value === 'proposal' && activeProposal !== null"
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
                    :data-tabula-ai-chip-type="chip.type"
                    :data-tabula-ai-chip-coupled-disabled="
                        isChipDisabledByExcludedMode(chip) ? 'true' : undefined
                    "
                    :aria-pressed="!isChipEffectivelyExcluded(chip)"
                    :aria-disabled="isChipDisabledByExcludedMode(chip) ? 'true' : undefined"
                    class="inline-flex min-h-7 items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-xs transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    :class="[
                        isChipEffectivelyExcluded(chip)
                            ? 'border-tabula-border bg-tabula-surface-subtle text-tabula-muted line-through opacity-65'
                            : 'border-tabula-accent bg-tabula-accent/10 text-tabula-text',
                        isChipDisabledByExcludedMode(chip) ? 'cursor-not-allowed' : '',
                    ]"
                    @click="onToggleChip(chip)"
                >
                    <component
                        :is="resolveChipIcon(chip)"
                        v-if="resolveChipIcon(chip) !== null"
                        aria-hidden="true"
                        class="h-3.5 w-3.5 shrink-0 text-tabula-muted"
                    />
                    <span class="font-medium text-tabula-muted">{{ chip.label }}:</span>
                    <bdi dir="auto">{{ chip.value_label }}</bdi>
                </button>
            </div>

            <div
                v-if="activePrefill !== null"
                data-tabula-ai-prefill-preview
                :data-tabula-ai-prefill-kind="activePrefill.kind"
                class="mt-2.5 rounded-md border border-tabula-border bg-tabula-surface-subtle/70 p-2.5 text-start"
            >
                <div class="flex flex-wrap items-center gap-2">
                    <span
                        class="inline-flex items-center gap-1.5 rounded-full bg-tabula-accent/15 px-2.5 py-0.5 text-[11px] font-medium text-tabula-accent"
                    >
                        <component :is="prefillKindIcon" class="h-3.5 w-3.5 shrink-0" />
                        <span>{{ prefillKindLabel }}</span>
                    </span>
                    <span
                        v-if="prefillName"
                        data-tabula-ai-prefill-name
                        class="min-w-0 truncate text-xs font-medium text-tabula-text"
                    >
                        {{ prefillName }}
                    </span>
                </div>

                <div
                    v-if="activePrefill.chips.length > 0"
                    class="mt-2 flex flex-wrap items-center gap-1.5"
                >
                    <span
                        v-for="chip in activePrefill.chips"
                        :key="chip.key"
                        :data-tabula-ai-prefill-chip="chip.key"
                        class="inline-flex min-h-6 items-center gap-1 rounded-full border border-tabula-border bg-tabula-surface px-2.5 py-0.5 text-xs text-tabula-text"
                    >
                        <span class="font-medium text-tabula-muted">{{ chip.label }}:</span>
                        <span>{{ chip.value_label }}</span>
                    </span>
                </div>

                <p class="mt-2 text-[11px] text-tabula-muted">
                    {{ translate(props.table.schema.value, plugin.t, 'ai.prefill_review_notice') }}
                </p>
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
                <template v-if="activePrefill !== null">
                    <button
                        type="button"
                        :data-tabula-ai-apply-prefill="activePrefill.kind"
                        class="inline-flex min-h-9 items-center gap-1.5 rounded-md bg-tabula-accent px-3 py-1.5 text-xs font-medium text-white hover:opacity-90 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="onApplyAndOpenPrefill"
                    >
                        <component :is="prefillKindIcon" class="h-3.5 w-3.5" />
                        <span>{{ applyPrefillCtaLabel }}</span>
                    </button>
                    <button
                        v-if="activeProposal.applied_chips.length > 0"
                        type="button"
                        data-tabula-ai-apply-filters-only
                        :disabled="allChipsExcluded"
                        class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="onApplyFiltersOnly"
                    >
                        <component :is="checkIcon" class="h-3.5 w-3.5" />
                        <span>{{ translate(props.table.schema.value, plugin.t, 'ai.apply_filters_only') }}</span>
                    </button>
                </template>
                <button
                    v-else
                    type="button"
                    data-tabula-ai-apply
                    :disabled="allChipsExcluded"
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md bg-tabula-accent px-3 py-1.5 text-xs font-medium text-white hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onApplyFiltersOnly"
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
            v-else-if="!isQuickCreateMode && props.table.ai.queryStatus.value === 'applied'"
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
            v-if="!isQuickCreateMode && canInvestigateOutliers && props.table.ai.outlierStatus.value !== 'idle'"
            :table="props.table"
            :ui="props.ui"
            @inspect="props.table.ai.applyOutlierCard($event)"
        />
    </div>
</template>

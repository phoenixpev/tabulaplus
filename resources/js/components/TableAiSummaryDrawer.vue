<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, defineAsyncComponent, onScopeDispose, shallowRef, useId, useTemplateRef, watch } from 'vue'
import { useDialogFocusTrap } from '../composables/useDialogFocusTrap'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import { copyAiExecutiveBrief } from '../utils/aiBriefFormatter'
import { resolveAiTextDirection, type ResolvedAiTextDirection } from '../utils/locale'
import { toNonPaginatedQueryState } from '../utils/queryState'
import type {
    AiBriefSnapshot,
    DataTableUiClasses,
    FormattedAiBrief,
    UseServerTableReturn,
} from '../types/components'
import type {
    AiBriefFormat,
    AiOutlierInvestigationCard,
    AiSummaryAnomaly,
} from '../types/wire'

const TableAiOutlierCards = defineAsyncComponent(
    () => import('@tabula/components/TableAiOutlierCards.vue'),
)
const TableAiApprovalTriagePanel = defineAsyncComponent(
    () => import('@tabula/components/TableAiApprovalTriagePanel.vue'),
)

const ANOMALY_SEVERITY_CLASSES: Record<AiSummaryAnomaly['severity'], string> = {
    info: 'border-sky-200 bg-sky-50/70 text-sky-900 dark:border-sky-800/70 dark:bg-sky-950/30 dark:text-sky-200',
    warning:
        'border-amber-300 bg-amber-50/70 text-amber-900 dark:border-amber-700/70 dark:bg-amber-950/30 dark:text-amber-200',
    critical:
        'border-rose-300 bg-rose-50/70 text-rose-900 dark:border-rose-700/70 dark:bg-rose-950/30 dark:text-rose-200',
}

const props = defineProps<{
    table: UseServerTableReturn<TCells>
    open: boolean
    initialMode?: 'summary' | 'approval_triage' | undefined
    ui?: DataTableUiClasses | undefined
}>()

const emit = defineEmits<{
    close: []
    'run-follow-up': [prompt: string]
    'inspect-outlier': [card: AiOutlierInvestigationCard]
}>()

const plugin = useTabulaContext()
const closeIcon = computed(() => resolveIcon('x', plugin.icons))
const sparklesIcon = computed(() => resolveIcon('sparkles', plugin.icons))
const refreshIcon = computed(() => resolveIcon('refresh', plugin.icons))
const lockIcon = computed(() => resolveIcon('lock', plugin.icons))
const copyIcon = computed(() => resolveIcon('copy', plugin.icons))
const checkIcon = computed(() => resolveIcon('check', plugin.icons))
const linkIcon = computed(() => resolveIcon('externalLink', plugin.icons))
const alertIcon = computed(() => resolveIcon('alertCircle', plugin.icons))
const clockIcon = computed(() => resolveIcon('clock', plugin.icons))
const summaryBudgetExceeded = computed(() => props.table.ai.summaryBudgetExceeded.value)

const BRIEF_FORMATS: readonly AiBriefFormat[] = ['slack', 'email', 'markdown']
const BRIEF_FORMAT_KEYS: Record<AiBriefFormat, string> = {
    slack: 'ai.brief_copy_slack',
    email: 'ai.brief_copy_email',
    markdown: 'ai.brief_copy_markdown',
}
const BRIEF_FORMAT_NAMES: Record<AiBriefFormat, string> = {
    slack: 'Slack',
    email: 'Email',
    markdown: 'Markdown',
}

const snapshotToggleId = useId()
const drawerRef = useTemplateRef<HTMLElement>('drawerEl')
const summaryTabRef = useTemplateRef<HTMLButtonElement>('summaryTabEl')
const triageTabRef = useTemplateRef<HTMLButtonElement>('triageTabEl')
const focusPrompt = shallowRef('')
const includeSnapshot = shallowRef(
    Boolean(props.table.schema.value.ai?.copyable_brief_default_snapshot),
)
const copiedFormat = shallowRef<AiBriefFormat | null>(null)
const briefFeedback = shallowRef('')
const copyFallbackBrief = shallowRef<FormattedAiBrief | null>(null)
let copiedTimer: ReturnType<typeof setTimeout> | undefined
let activeCopySeq = 0

function clearCopiedTimer(): void {
    if (copiedTimer !== undefined) {
        clearTimeout(copiedTimer)
        copiedTimer = undefined
    }
}

const canSummarize = computed<boolean>(() => props.table.ai.canSummarize.value)
const canTriageApprovals = computed<boolean>(() => props.table.ai.canTriageApprovals.value)
const hasBothModes = computed<boolean>(() => canSummarize.value && canTriageApprovals.value)

function resolveMode(requested?: 'summary' | 'approval_triage'): 'summary' | 'approval_triage' {
    if (requested === 'approval_triage' && canTriageApprovals.value) {
        return 'approval_triage'
    }
    if (requested === 'summary' && canSummarize.value) {
        return 'summary'
    }
    if (!canSummarize.value && canTriageApprovals.value) {
        return 'approval_triage'
    }
    return 'summary'
}

const activeMode = shallowRef<'summary' | 'approval_triage'>(resolveMode(props.initialMode))

const drawerTitle = computed<string>(() =>
    activeMode.value === 'approval_triage'
        ? translate(props.table.schema.value, plugin.t, 'ai.triage_title')
        : translate(props.table.schema.value, plugin.t, 'ai.summary_title'),
)

useDialogFocusTrap(
    computed(() => props.open),
    drawerRef,
    () => emit('close'),
)

watch(
    [() => props.open, () => props.initialMode],
    ([isOpen, nextInitialMode], [wasOpen, prevInitialMode]) => {
        props.table.registerActiveOverlay('ai-summary', isOpen)
        if (!isOpen) {
            return
        }
        if (!wasOpen || nextInitialMode !== prevInitialMode) {
            activeMode.value = resolveMode(nextInitialMode)
        }
        if (
            activeMode.value === 'summary' &&
            props.table.ai.summaryStatus.value === 'idle' &&
            canSummarize.value
        ) {
            void props.table.ai.requestAiSummary()
        } else if (
            activeMode.value === 'approval_triage' &&
            props.table.ai.triageStatus.value === 'idle' &&
            canTriageApprovals.value
        ) {
            void props.table.ai.requestApprovalTriage()
        }
    },
    { immediate: true, flush: 'sync' },
)

watch(
    () => props.table.ai.summaryQueryState.value,
    (nextState) => {
        copiedFormat.value = null
        clearCopiedTimer()
        briefFeedback.value = ''
        copyFallbackBrief.value = null
        if (
            nextState !== null &&
            includeSnapshot.value &&
            props.table.ai.canAttachBriefSnapshot.value &&
            props.table.ai.briefSnapshotStatus.value === 'idle'
        ) {
            void props.table.ai.ensureBriefSnapshot()
        }
    },
    { immediate: true },
)

onScopeDispose(() => {
    clearCopiedTimer()
    props.table.registerActiveOverlay('ai-summary', false)
})

const summary = computed(() => props.table.ai.summary.value)
const isLoading = computed(() => props.table.ai.summaryStatus.value === 'loading')
const canInvestigateOutliers = computed(
    () => props.table.ai.canInvestigateOutliers.value,
)
const isOutlierLoading = computed(() => props.table.ai.outlierStatus.value === 'loading')

const summaryTextMeta = computed<ResolvedAiTextDirection>(() =>
    resolveAiTextDirection(
        summary.value?.response_dir,
        summary.value?.response_locale,
        props.table.schema.value.dir,
        props.table.schema.value.locale,
    ),
)

const showBriefBar = computed<boolean>(
    () => summary.value !== null && props.table.ai.canCopyBrief.value,
)
const snapshotStatusText = computed<string>(() => {
    const schema = props.table.schema.value
    const status = props.table.ai.briefSnapshotStatus.value
    if (status === 'creating') {
        return translate(schema, plugin.t, 'ai.brief_snapshot_creating')
    }
    if (status === 'ready') {
        const ttlDays =
            props.table.ai.briefSnapshot.value?.ttlDays ?? schema.ai?.snapshot_ttl_days ?? null
        return ttlDays !== null && ttlDays > 0
            ? translate(schema, plugin.t, 'ai.brief_snapshot_ready_ttl', { days: ttlDays })
            : translate(schema, plugin.t, 'ai.brief_snapshot_ready')
    }
    if (status === 'error') {
        return translate(schema, plugin.t, 'ai.brief_snapshot_error')
    }
    return ''
})

const includesRowSample = computed<boolean>(
    () => summary.value?.included_row_sample ?? props.table.schema.value.ai?.allow_row_sample ?? false,
)

const privacyBadgeText = computed<string>(() =>
    includesRowSample.value
        ? translate(props.table.schema.value, plugin.t, 'ai.row_sample_badge')
        : translate(props.table.schema.value, plugin.t, 'ai.aggregates_only_badge'),
)

function selectMode(mode: 'summary' | 'approval_triage'): void {
    if (mode === 'summary' && !canSummarize.value) {
        return
    }
    if (mode === 'approval_triage' && !canTriageApprovals.value) {
        return
    }
    activeMode.value = mode
    if (
        mode === 'summary' &&
        props.table.ai.summaryStatus.value === 'idle' &&
        canSummarize.value
    ) {
        void props.table.ai.requestAiSummary()
    } else if (
        mode === 'approval_triage' &&
        props.table.ai.triageStatus.value === 'idle' &&
        canTriageApprovals.value
    ) {
        void props.table.ai.requestApprovalTriage()
    }
}

function onTabKeydown(event: KeyboardEvent): void {
    if (!hasBothModes.value) {
        return
    }
    const isRtl = props.table.schema.value.dir === 'rtl'
    let nextMode: 'summary' | 'approval_triage' | null = null

    if (event.key === 'Home') {
        nextMode = 'summary'
    } else if (event.key === 'End') {
        nextMode = 'approval_triage'
    } else if (
        event.key === 'ArrowRight' ||
        event.key === 'ArrowLeft'
    ) {
        const moveForward = isRtl ? event.key === 'ArrowLeft' : event.key === 'ArrowRight'
        nextMode = moveForward
            ? activeMode.value === 'summary'
                ? 'approval_triage'
                : 'summary'
            : activeMode.value === 'approval_triage'
              ? 'summary'
              : 'approval_triage'
    }

    if (nextMode === null) {
        return
    }
    event.preventDefault()
    selectMode(nextMode)
    if (nextMode === 'summary') {
        summaryTabRef.value?.focus()
    } else {
        triageTabRef.value?.focus()
    }
}

function onFocusPromptInput(event: Event): void {
    const target = event.target
    if (target instanceof HTMLInputElement) {
        focusPrompt.value = target.value
    }
}

function onRegenerate(): void {
    void props.table.ai.requestAiSummary(focusPrompt.value)
}

function onInvestigateOutliers(): void {
    if (!canInvestigateOutliers.value || isOutlierLoading.value) {
        return
    }
    const trimmed = focusPrompt.value.trim()
    void props.table.ai.requestOutlierInvestigation(trimmed === '' ? null : trimmed)
}

function onInspectOutlier(card: AiOutlierInvestigationCard): void {
    props.table.ai.applyOutlierCard(card)
    emit('inspect-outlier', card)
    emit('close')
}

function briefFormatLabel(format: AiBriefFormat): string {
    return translate(props.table.schema.value, plugin.t, BRIEF_FORMAT_KEYS[format])
}

function onToggleIncludeSnapshot(event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLInputElement)) {
        return
    }
    includeSnapshot.value = target.checked
    copyFallbackBrief.value = null
    if (target.checked && props.table.ai.canAttachBriefSnapshot.value) {
        void props.table.ai.ensureBriefSnapshot()
    }
}

function onRetrySnapshot(): void {
    if (props.table.ai.canAttachBriefSnapshot.value) {
        void props.table.ai.ensureBriefSnapshot()
    }
}

function markCopied(format: AiBriefFormat, usedSnapshot: boolean): void {
    const schema = props.table.schema.value
    copiedFormat.value = format
    briefFeedback.value = translate(
        schema,
        plugin.t,
        usedSnapshot
            ? 'ai.brief_copied_with_snapshot_announcement'
            : 'ai.brief_copied_announcement',
        { format: BRIEF_FORMAT_NAMES[format] },
    )
    clearCopiedTimer()
    copiedTimer = setTimeout(() => {
        copiedFormat.value = null
        copiedTimer = undefined
    }, 2000)
}

function executeBriefCopy(
    format: AiBriefFormat,
    snapshotArg: AiBriefSnapshot | Promise<AiBriefSnapshot | null> | null,
): void {
    const currentSummary = summary.value
    if (!currentSummary) {
        return
    }

    const currentSchema = props.table.schema.value
    const frozenState =
        props.table.ai.summaryQueryState.value ??
        toNonPaginatedQueryState(props.table.queryState.value)

    copyFallbackBrief.value = null
    const copySeq = ++activeCopySeq

    void copyAiExecutiveBrief(
        format,
        {
            summary: currentSummary,
            queryState: frozenState,
            schema: currentSchema,
            cachedFilterOptions: props.table.filterOptionsCache.value,
            translator: plugin.t,
        },
        snapshotArg,
    ).then((result) => {
        if (copySeq !== activeCopySeq) {
            return
        }
        if (result.ok) {
            const usedSnapshot = result.brief.snapshotUrl !== null
            const activeSnapshot = usedSnapshot ? props.table.ai.briefSnapshot.value : null
            markCopied(format, usedSnapshot)
            props.table.ai.recordBriefCopy(format, activeSnapshot)
        } else {
            copyFallbackBrief.value = result.brief
            briefFeedback.value = translate(
                currentSchema,
                plugin.t,
                'ai.brief_clipboard_blocked',
            )
        }
    })
}

function onCopyBrief(format: AiBriefFormat): void {
    const wantSnapshot =
        includeSnapshot.value && props.table.ai.canAttachBriefSnapshot.value

    let snapshotArg: AiBriefSnapshot | Promise<AiBriefSnapshot | null> | null = null
    if (wantSnapshot) {
        const cached = props.table.ai.briefSnapshot.value
        if (cached !== null) {
            snapshotArg = cached
        } else if (props.table.ai.briefSnapshotStatus.value !== 'error') {
            snapshotArg = props.table.ai.ensureBriefSnapshot()
        }
    }

    executeBriefCopy(format, snapshotArg)
}

function onRetryFallbackCopy(): void {
    const fallback = copyFallbackBrief.value
    if (!fallback) {
        return
    }
    const activeSnapshot =
        fallback.snapshotUrl !== null ? props.table.ai.briefSnapshot.value : null
    executeBriefCopy(fallback.format, activeSnapshot)
}

function onDismissFallback(): void {
    copyFallbackBrief.value = null
    briefFeedback.value = ''
}

function onFallbackTextareaFocus(event: FocusEvent): void {
    const target = event.target
    if (target instanceof HTMLTextAreaElement) {
        target.select()
    }
}
</script>

<template>
    <div
        v-if="props.open"
        data-tabula-ai-summary-backdrop
        class="fixed inset-0 z-50 flex justify-end bg-slate-950/50"
        @click.self="emit('close')"
        @keydown.escape.prevent.stop="emit('close')"
    >
        <div
            ref="drawerEl"
            role="dialog"
            aria-modal="true"
            aria-labelledby="tabula-ai-summary-title"
            data-tabula-ai-summary-drawer
            class="flex h-full w-full max-w-lg flex-col border-s border-tabula-border bg-tabula-surface text-start text-tabula-text shadow-xl"
            :class="[props.ui?.modal, props.ui?.aiSummaryDrawer]"
        >
            <div class="flex items-center justify-between gap-3 border-b border-tabula-border px-5 py-3.5">
                <div class="flex min-w-0 items-center gap-2">
                    <component :is="sparklesIcon" class="h-4 w-4 shrink-0 text-tabula-accent" />
                    <h3 id="tabula-ai-summary-title" class="truncate text-base font-semibold">
                        {{ drawerTitle }}
                    </h3>
                </div>
                <button
                    type="button"
                    data-tabula-ai-summary-close
                    :aria-label="translate(props.table.schema.value, plugin.t, 'accessibility.close_drawer')"
                    class="inline-flex min-h-8 min-w-8 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="emit('close')"
                >
                    <component :is="closeIcon" class="h-4 w-4" />
                </button>
            </div>

            <div
                v-if="hasBothModes"
                role="tablist"
                :aria-label="drawerTitle"
                class="flex items-center gap-1 border-b border-tabula-border bg-tabula-surface-subtle/40 px-5 py-2"
                @keydown="onTabKeydown"
            >
                <button
                    id="tabula-ai-drawer-tab-summary"
                    ref="summaryTabEl"
                    type="button"
                    role="tab"
                    data-tabula-ai-drawer-tab="summary"
                    :aria-selected="activeMode === 'summary'"
                    aria-controls="tabula-ai-drawer-panel-summary"
                    :tabindex="activeMode === 'summary' ? 0 : -1"
                    class="inline-flex min-h-9 items-center rounded-md px-3 py-1.5 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    :class="
                        activeMode === 'summary'
                            ? 'bg-tabula-surface text-tabula-text shadow-2xs ring-1 ring-tabula-border'
                            : 'text-tabula-muted hover:text-tabula-text'
                    "
                    @click="selectMode('summary')"
                >
                    {{ translate(props.table.schema.value, plugin.t, 'ai.triage_tab_summary') }}
                </button>
                <button
                    id="tabula-ai-drawer-tab-approval_triage"
                    ref="triageTabEl"
                    type="button"
                    role="tab"
                    data-tabula-ai-drawer-tab="approval_triage"
                    :aria-selected="activeMode === 'approval_triage'"
                    aria-controls="tabula-ai-drawer-panel-approval_triage"
                    :tabindex="activeMode === 'approval_triage' ? 0 : -1"
                    class="inline-flex min-h-9 items-center rounded-md px-3 py-1.5 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    :class="
                        activeMode === 'approval_triage'
                            ? 'bg-tabula-surface text-tabula-text shadow-2xs ring-1 ring-tabula-border'
                            : 'text-tabula-muted hover:text-tabula-text'
                    "
                    @click="selectMode('approval_triage')"
                >
                    {{ translate(props.table.schema.value, plugin.t, 'ai.triage_tab_approvals') }}
                </button>
            </div>

            <template v-if="activeMode === 'approval_triage' && canTriageApprovals">
                <div
                    id="tabula-ai-drawer-panel-approval_triage"
                    :role="hasBothModes ? 'tabpanel' : undefined"
                    :aria-labelledby="hasBothModes ? 'tabula-ai-drawer-tab-approval_triage' : undefined"
                    class="flex-1 overflow-y-auto p-5"
                >
                    <TableAiApprovalTriagePanel
                        :table="props.table"
                        :ui="props.ui"
                        @handoff-completed="emit('close')"
                    />
                </div>
            </template>

            <template v-else-if="canSummarize">
                <div class="border-b border-tabula-border bg-tabula-surface-subtle/50 px-5 py-2.5">
                    <span
                        data-tabula-ai-privacy-badge
                        class="inline-flex items-center gap-1.5 rounded-full border border-tabula-border bg-tabula-surface px-2.5 py-0.5 text-[11px] font-medium text-tabula-muted"
                    >
                        <component :is="lockIcon" class="h-3 w-3 text-tabula-accent" />
                        <span>{{ privacyBadgeText }}</span>
                    </span>
                </div>

                <div
                    id="tabula-ai-drawer-panel-summary"
                    :role="hasBothModes ? 'tabpanel' : undefined"
                    :aria-labelledby="hasBothModes ? 'tabula-ai-drawer-tab-summary' : undefined"
                    class="flex-1 space-y-4 overflow-y-auto p-5"
                >
                <form class="flex flex-wrap items-center gap-2" @submit.prevent="onRegenerate">
                    <input
                        type="text"
                        dir="auto"
                        data-tabula-ai-summary-focus-input
                        :value="focusPrompt"
                        :placeholder="
                            translate(props.table.schema.value, plugin.t, 'ai.summary_focus_placeholder')
                        "
                        :aria-label="
                            translate(props.table.schema.value, plugin.t, 'ai.summary_focus_placeholder')
                        "
                        class="min-h-9 min-w-48 flex-1 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs text-tabula-text placeholder:text-tabula-muted focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @input="onFocusPromptInput"
                    />
                    <button
                        type="submit"
                        data-tabula-ai-summary-regenerate
                        :disabled="isLoading"
                        class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    >
                        <component :is="refreshIcon" class="h-3.5 w-3.5 text-tabula-muted" />
                        <span>
                            {{ translate(props.table.schema.value, plugin.t, 'ai.summary_regenerate') }}
                        </span>
                    </button>
                    <button
                        v-if="canInvestigateOutliers"
                        type="button"
                        data-tabula-ai-summary-investigate
                        :disabled="isOutlierLoading"
                        class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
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
                </form>

                <TableAiOutlierCards
                    v-if="canInvestigateOutliers && props.table.ai.outlierStatus.value !== 'idle'"
                    :table="props.table"
                    :ui="props.ui"
                    @inspect="onInspectOutlier"
                />

                <p
                    v-if="isLoading"
                    role="status"
                    aria-live="polite"
                    data-tabula-ai-summary-loading
                    class="text-xs text-tabula-muted"
                >
                    {{ translate(props.table.schema.value, plugin.t, 'ai.loading_summary') }}
                </p>

                <div
                    v-if="props.table.ai.summaryError.value"
                    role="alert"
                    data-tabula-ai-summary-error
                    :data-tabula-ai-budget-exceeded="
                        summaryBudgetExceeded ? (summaryBudgetExceeded.scope ?? 'unknown') : undefined
                    "
                    class="rounded-md border px-3 py-2 text-xs"
                    :class="
                        summaryBudgetExceeded
                            ? 'border-amber-300 bg-amber-50/90 text-amber-950 dark:border-amber-700/70 dark:bg-amber-950/40 dark:text-amber-200'
                            : 'border-rose-200 bg-rose-50 text-tabula-danger dark:border-rose-800/70 dark:bg-rose-950/40'
                    "
                >
                    <div v-if="summaryBudgetExceeded" class="flex items-start gap-2">
                        <component :is="clockIcon" class="mt-0.5 h-3.5 w-3.5 shrink-0" />
                        <div class="min-w-0 flex-1">
                            <p class="font-medium">
                                {{ props.table.ai.summaryError.value }}
                            </p>
                            <p
                                v-if="props.table.ai.summaryErrorDetail.value"
                                data-tabula-ai-summary-error-detail
                                class="mt-1 break-words font-mono text-[11px] opacity-90"
                            >
                                {{ props.table.ai.summaryErrorDetail.value }}
                            </p>
                        </div>
                    </div>
                    <template v-else>
                        <p class="font-medium">
                            {{ props.table.ai.summaryError.value }}
                        </p>
                        <p
                            v-if="props.table.ai.summaryErrorDetail.value"
                            data-tabula-ai-summary-error-detail
                            class="mt-1 break-words font-mono text-[11px] opacity-90"
                        >
                            {{ props.table.ai.summaryErrorDetail.value }}
                        </p>
                    </template>
                </div>

                <div
                    v-if="summary !== null"
                    data-tabula-ai-summary-content
                    :lang="summaryTextMeta.lang"
                    :dir="summaryTextMeta.dir"
                    class="space-y-4 text-start"
                >
                    <div class="rounded-tabula border border-tabula-border bg-tabula-surface-subtle/60 p-3.5">
                        <h4
                            data-tabula-ai-summary-headline
                            :lang="summaryTextMeta.lang"
                            :dir="summaryTextMeta.dir"
                            class="text-start text-sm font-semibold text-tabula-text"
                        >
                            {{ summary.headline }}
                        </h4>
                        <p
                            v-if="summary.based_on_row_count !== null"
                            :lang="props.table.schema.value.locale"
                            :dir="props.table.schema.value.dir"
                            class="mt-1 text-start text-[11px] text-tabula-muted"
                        >
                            {{
                                translate(props.table.schema.value, plugin.t, 'ai.summary_based_on_rows', {
                                    count: summary.based_on_row_count,
                                })
                            }}
                        </p>
                    </div>

                    <ul
                        v-if="(summary.bullets?.length ?? 0) > 0"
                        data-tabula-ai-summary-bullets
                        :lang="summaryTextMeta.lang"
                        :dir="summaryTextMeta.dir"
                        class="list-disc space-y-1.5 ps-5 text-start text-xs leading-relaxed text-tabula-text"
                    >
                        <li v-for="(bullet, idx) in summary.bullets" :key="idx">
                            {{ bullet }}
                        </li>
                    </ul>

                    <div v-if="(summary.anomalies?.length ?? 0) > 0" class="space-y-2">
                        <h5
                            :lang="props.table.schema.value.locale"
                            :dir="props.table.schema.value.dir"
                            class="text-start text-xs font-semibold uppercase tracking-wide text-tabula-muted"
                        >
                            {{ translate(props.table.schema.value, plugin.t, 'ai.summary_anomalies') }}
                        </h5>
                        <div
                            v-for="(anomaly, idx) in summary.anomalies"
                            :key="idx"
                            :data-tabula-ai-anomaly="anomaly.severity"
                            :lang="summaryTextMeta.lang"
                            :dir="summaryTextMeta.dir"
                            class="rounded-md border p-3 text-start text-xs"
                            :class="ANOMALY_SEVERITY_CLASSES[anomaly.severity]"
                        >
                            <div class="flex items-center justify-between gap-2">
                                <span class="font-semibold">{{ anomaly.title }}</span>
                                <bdi
                                    v-if="anomaly.metric"
                                    dir="auto"
                                    class="rounded bg-tabula-surface/70 px-1.5 py-0.5 text-[11px] font-medium"
                                >
                                    {{ anomaly.metric }}
                                </bdi>
                            </div>
                            <p class="mt-1 opacity-90">
                                {{ anomaly.detail }}
                            </p>
                        </div>
                    </div>

                    <div v-if="(summary.suggested_follow_ups?.length ?? 0) > 0" class="space-y-2">
                        <h5
                            :lang="props.table.schema.value.locale"
                            :dir="props.table.schema.value.dir"
                            class="text-start text-xs font-semibold uppercase tracking-wide text-tabula-muted"
                        >
                            {{ translate(props.table.schema.value, plugin.t, 'ai.summary_follow_ups') }}
                        </h5>
                        <div class="flex flex-wrap gap-1.5">
                            <button
                                v-for="(followUp, idx) in summary.suggested_follow_ups"
                                :key="idx"
                                type="button"
                                data-tabula-ai-follow-up
                                :lang="summaryTextMeta.lang"
                                :dir="summaryTextMeta.dir"
                                class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-start text-xs font-medium text-tabula-text hover:border-tabula-accent hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click="emit('run-follow-up', followUp)"
                            >
                                <component :is="sparklesIcon" class="h-3.5 w-3.5 shrink-0 text-tabula-accent" />
                                <span>{{ followUp }}</span>
                            </button>
                        </div>
                    </div>

                    <div
                        v-if="showBriefBar"
                        data-tabula-ai-brief-bar
                        class="space-y-2.5 rounded-tabula border border-tabula-border bg-tabula-surface-subtle/50 p-3.5"
                    >
                        <div class="flex items-center justify-between gap-2">
                            <h5 class="text-xs font-semibold uppercase tracking-wide text-tabula-muted">
                                {{ translate(props.table.schema.value, plugin.t, 'ai.brief_share_heading') }}
                            </h5>
                        </div>

                        <div
                            v-if="props.table.ai.canAttachBriefSnapshot.value"
                            class="space-y-1.5"
                        >
                            <label
                                :for="snapshotToggleId"
                                class="inline-flex min-h-7 cursor-pointer items-center gap-2 text-xs text-tabula-text"
                            >
                                <input
                                    :id="snapshotToggleId"
                                    type="checkbox"
                                    role="switch"
                                    data-tabula-ai-brief-snapshot-toggle
                                    :checked="includeSnapshot"
                                    :aria-checked="includeSnapshot"
                                    class="h-4 w-4 rounded border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                    @change="onToggleIncludeSnapshot"
                                />
                                <component
                                    :is="linkIcon"
                                    class="h-3.5 w-3.5 shrink-0 text-tabula-muted"
                                />
                                <span>
                                    {{
                                        translate(
                                            props.table.schema.value,
                                            plugin.t,
                                            'ai.brief_include_snapshot',
                                        )
                                    }}
                                </span>
                            </label>

                            <div
                                v-if="includeSnapshot && snapshotStatusText !== ''"
                                data-tabula-ai-brief-snapshot-status
                                class="flex flex-wrap items-center gap-2 ps-6 text-[11px]"
                                :class="
                                    props.table.ai.briefSnapshotStatus.value === 'error'
                                        ? 'text-tabula-danger'
                                        : 'text-tabula-muted'
                                "
                            >
                                <component
                                    v-if="props.table.ai.briefSnapshotStatus.value === 'error'"
                                    :is="alertIcon"
                                    class="h-3.5 w-3.5 shrink-0"
                                />
                                <span>{{ snapshotStatusText }}</span>
                                <button
                                    v-if="props.table.ai.briefSnapshotStatus.value === 'error'"
                                    type="button"
                                    data-tabula-ai-brief-snapshot-retry
                                    class="inline-flex min-h-7 items-center rounded border border-tabula-border bg-tabula-surface px-2 py-0.5 text-[11px] font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                    @click="onRetrySnapshot"
                                >
                                    {{
                                        translate(
                                            props.table.schema.value,
                                            plugin.t,
                                            'ai.brief_snapshot_retry',
                                        )
                                    }}
                                </button>
                            </div>
                        </div>

                        <div class="flex flex-wrap items-center gap-2">
                            <button
                                v-for="format in BRIEF_FORMATS"
                                :key="format"
                                type="button"
                                :data-tabula-ai-brief-copy="format"
                                :aria-label="briefFormatLabel(format)"
                                class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text hover:border-tabula-accent hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click="onCopyBrief(format)"
                            >
                                <component
                                    :is="copiedFormat === format ? checkIcon : copyIcon"
                                    class="h-3.5 w-3.5 shrink-0"
                                    :class="
                                        copiedFormat === format
                                            ? 'text-emerald-600 dark:text-emerald-400'
                                            : 'text-tabula-muted'
                                    "
                                />
                                <span>
                                    {{
                                        copiedFormat === format
                                            ? translate(
                                                  props.table.schema.value,
                                                  plugin.t,
                                                  'ai.brief_copied',
                                              )
                                            : briefFormatLabel(format)
                                    }}
                                </span>
                            </button>
                        </div>

                        <p
                            data-tabula-ai-brief-feedback
                            role="status"
                            aria-live="polite"
                            :class="
                                briefFeedback !== ''
                                    ? 'text-[11px] text-tabula-muted'
                                    : 'sr-only'
                            "
                        >
                            {{ briefFeedback }}
                        </p>

                        <div
                            v-if="copyFallbackBrief !== null"
                            data-tabula-ai-brief-copy-fallback
                            class="space-y-2 rounded-md border border-tabula-border bg-tabula-surface p-3 text-xs"
                        >
                            <p class="text-tabula-text">
                                {{
                                    translate(
                                        props.table.schema.value,
                                        plugin.t,
                                        'ai.brief_clipboard_blocked',
                                    )
                                }}
                            </p>
                            <textarea
                                readonly
                                rows="5"
                                :aria-label="
                                    translate(
                                        props.table.schema.value,
                                        plugin.t,
                                        'ai.brief_share_heading',
                                    )
                                "
                                :value="copyFallbackBrief.plainText"
                                class="w-full rounded-md border border-tabula-border bg-tabula-surface-subtle p-2 font-mono text-[11px] text-tabula-text focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @focus="onFallbackTextareaFocus"
                            />
                            <div class="flex flex-wrap items-center gap-2">
                                <button
                                    type="button"
                                    data-tabula-ai-brief-copy-retry
                                    class="inline-flex min-h-8 items-center rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                    @click="onRetryFallbackCopy"
                                >
                                    {{
                                        translate(
                                            props.table.schema.value,
                                            plugin.t,
                                            'ai.brief_retry_copy',
                                        )
                                    }}
                                </button>
                                <button
                                    type="button"
                                    data-tabula-ai-brief-copy-dismiss
                                    class="inline-flex min-h-8 items-center rounded-md px-2.5 py-1 text-xs font-medium text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                    @click="onDismissFallback"
                                >
                                    {{
                                        translate(
                                            props.table.schema.value,
                                            plugin.t,
                                            'ai.dismiss',
                                        )
                                    }}
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            </template>
        </div>
    </div>
</template>

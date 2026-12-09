<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import {
    computed,
    defineAsyncComponent,
    nextTick,
    shallowRef,
    useTemplateRef,
    watch,
    type Component,
} from 'vue'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import {
    buildProposalChipKey,
    getIncludedCompareRows,
    hasActiveProposalQueryChanges,
} from '../composables/useTableAi'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type { AiProposedChip } from '../types/wire'

const TableAiRowPinPreview = defineAsyncComponent(
    () => import('@tabula/components/TableAiRowPinPreview.vue'),
)
const TableAiComparePreview = defineAsyncComponent(
    () => import('@tabula/components/TableAiComparePreview.vue'),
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
const scaleIcon = computed(() => resolveIcon('scale', plugin.icons))
const eyeIcon = computed(() => resolveIcon('eye', plugin.icons))
const eyeOffIcon = computed(() => resolveIcon('eyeOff', plugin.icons))
const columnsIcon = computed(() => resolveIcon('columns', plugin.icons))
const gripIcon = computed(() => resolveIcon('grip', plugin.icons))
const pinIcon = computed(() => resolveIcon('pin', plugin.icons))
const slidersIcon = computed(() => resolveIcon('sliders', plugin.icons))
const listIcon = computed(() => resolveIcon('list', plugin.icons))
const refreshIcon = computed(() => resolveIcon('refresh', plugin.icons))

const UI_CHIP_TYPES = new Set<AiProposedChip['type']>([
    'hide_column',
    'show_column',
    'visible_columns',
    'column_set',
    'reset_layout',
    'column_order',
    'move_columns_first',
    'move_columns_last',
    'pin_left',
    'pin_right',
    'unpin_column',
    'density',
    'wrap',
    'column_wrap',
])

const promptInputRef = useTemplateRef<HTMLInputElement>('promptInputEl')
const localPrompt = shallowRef(props.table.ai.prompt.value)
const undoAnnouncement = shallowRef('')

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
    () => props.open,
    async (isOpen) => {
        if (isOpen) {
            await nextTick()
            promptInputRef.value?.focus()
        }
    },
    { immediate: true },
)

watch(
    () => props.table.ai.queryStatus.value,
    (status) => {
        if (status !== 'idle') {
            undoAnnouncement.value = ''
        }
    },
    { flush: 'sync' },
)

const maxPromptLength = computed<number>(
    () => props.table.schema.value.ai?.max_prompt_length ?? 500,
)

const promptPlaceholder = computed<string>(() => {
    const s = props.table.schema.value
    if (props.table.ai.canQuery.value) {
        if (props.table.ai.canColumnLayout.value) {
            return translate(s, plugin.t, 'ai.ask_placeholder_layout')
        }
        if (props.table.ai.canColumnVisibility.value) {
            return translate(s, plugin.t, 'ai.ask_placeholder_columns')
        }
        return translate(s, plugin.t, 'ai.ask_placeholder')
    }
    if (props.table.ai.canPinRows.value && !props.table.ai.canCompareRows.value) {
        return translate(s, plugin.t, 'ai.pin_rows_command_label')
    }
    if (props.table.ai.canCompareRows.value && !props.table.ai.canPinRows.value) {
        return translate(s, plugin.t, 'ai.compare_rows_command_label')
    }
    return translate(s, plugin.t, 'ai.ask_placeholder')
})

const examplePrompts = computed<readonly string[]>(
    () => props.table.schema.value.ai?.example_prompts ?? [],
)

const isLoading = computed<boolean>(() => props.table.ai.queryStatus.value === 'loading')

const activeProposal = computed(() => props.table.ai.proposal.value)

function isUiChip(chip: AiProposedChip): boolean {
    return UI_CHIP_TYPES.has(chip.type)
}

function resolveChipIcon(type: AiProposedChip['type']): Component | null {
    switch (type) {
        case 'hide_column':
            return eyeOffIcon.value
        case 'show_column':
            return eyeIcon.value
        case 'visible_columns':
        case 'column_set':
            return columnsIcon.value
        case 'column_order':
        case 'move_columns_first':
        case 'move_columns_last':
            return gripIcon.value
        case 'pin_left':
        case 'pin_right':
        case 'unpin_column':
            return pinIcon.value
        case 'density':
            return slidersIcon.value
        case 'wrap':
        case 'column_wrap':
            return listIcon.value
        case 'reset_layout':
            return refreshIcon.value
        default:
            return null
    }
}

const chipRenderEntries = computed(() => {
    const current = activeProposal.value
    if (!current) {
        return []
    }
    const excluded = props.table.ai.excludedChipKeys.value
    return current.applied_chips.map((chip) => {
        const chipKey = buildProposalChipKey(chip)
        const isExcluded = excluded.has(chipKey)
        const isUi = isUiChip(chip)
        const icon = resolveChipIcon(chip.type)
        const classes = isExcluded
            ? 'border-tabula-border bg-tabula-surface-subtle text-tabula-muted line-through opacity-65'
            : isUi
              ? 'border-tabula-accent/70 bg-tabula-surface-subtle text-tabula-text'
              : 'border-tabula-accent bg-tabula-accent/10 text-tabula-text'
        return { chip, chipKey, isExcluded, isUi, icon, classes }
    })
})

const hasActiveQueryChanges = computed<boolean>(() => {
    if (!props.table.ai.canQuery.value) {
        return false
    }
    const current = activeProposal.value
    if (!current) {
        return false
    }
    if (hasActiveProposalQueryChanges(current, props.table.ai.excludedChipKeys.value)) {
        return true
    }
    const hasRawPatch = Object.values(current.patch).some((v) => v !== undefined)
    const hasRawUiPatch = Boolean(
        current.ui_patch && Object.keys(current.ui_patch).length > 0,
    )
    return (
        props.table.schema.value.ai?.merge_mode === 'replace' &&
        current.applied_chips.length === 0 &&
        !hasRawPatch &&
        !hasRawUiPatch &&
        current.row_pinning == null &&
        current.compare_rows == null
    )
})

const hasActiveUiChanges = computed<boolean>(() => {
    const current = activeProposal.value
    if (!current) {
        return false
    }
    if (chipRenderEntries.value.some((entry) => entry.isUi && !entry.isExcluded)) {
        return true
    }
    return (
        (props.table.ai.canColumnVisibility.value || props.table.ai.canColumnLayout.value) &&
        current.ui_patch != null &&
        Object.keys(current.ui_patch).length > 0 &&
        chipRenderEntries.value.every((entry) => !entry.isUi)
    )
})

const hasApplicablePinRows = computed<boolean>(() => {
    const pinProposal = activeProposal.value?.row_pinning
    if (!pinProposal || pinProposal.rows.length === 0) {
        return false
    }
    const excluded = props.table.ai.excludedPinRowKeys.value
    return pinProposal.rows.some((row) => !excluded.has(row.key))
})

const compareProposal = computed(() => activeProposal.value?.compare_rows ?? null)

const selectedCompareCount = computed<number>(
    () =>
        getIncludedCompareRows(
            activeProposal.value,
            props.table.ai.excludedCompareRowKeys.value,
        ).length,
)

const hasReadyCompare = computed<boolean>(() => {
    const cmp = compareProposal.value
    return cmp !== null && cmp.status === 'ready' && selectedCompareCount.value >= cmp.rule.min_rows
})

const isApplyDisabled = computed<boolean>(
    () =>
        !hasActiveQueryChanges.value &&
        !hasActiveUiChanges.value &&
        !hasApplicablePinRows.value &&
        !hasReadyCompare.value,
)

const applyButtonLabel = computed<string>(() => {
    const s = props.table.schema.value
    const cmp = compareProposal.value
    if (
        hasReadyCompare.value &&
        (hasActiveQueryChanges.value || hasActiveUiChanges.value || hasApplicablePinRows.value)
    ) {
        return translate(s, plugin.t, 'ai.compare_rows_apply_combined', {
            count: selectedCompareCount.value,
        })
    }
    if (cmp !== null && cmp.status === 'ready') {
        return translate(s, plugin.t, 'ai.compare_rows_apply', {
            count: selectedCompareCount.value,
        })
    }
    return translate(s, plugin.t, 'ai.apply')
})

const appliedNoticeText = computed<string>(() => {
    const s = props.table.schema.value
    const pinSummary = props.table.ai.lastAppliedPinSummary.value
    if (pinSummary !== null) {
        if (pinSummary.action === 'unpin') {
            return translate(s, plugin.t, 'ai.pin_rows_unpinned', {
                count: pinSummary.count,
            })
        }
        if (pinSummary.position === 'bottom') {
            return translate(s, plugin.t, 'ai.pin_rows_applied_bottom', {
                count: pinSummary.count,
            })
        }
        return translate(s, plugin.t, 'ai.pin_rows_applied_top', {
            count: pinSummary.count,
        })
    }
    return translate(s, plugin.t, 'ai.applied_notice')
})

const liveAnnouncement = computed<string>(() => {
    const status = props.table.ai.queryStatus.value
    const s = props.table.schema.value
    if (status === 'loading') {
        return translate(s, plugin.t, 'ai.loading_query')
    }
    if (status === 'proposal' && activeProposal.value !== null) {
        if (compareProposal.value?.status === 'ready') {
            return `${activeProposal.value.explanation} Found ${selectedCompareCount.value} rows to compare. Review and open comparison.`
        }
        return activeProposal.value.explanation
    }
    if (status === 'applied') {
        return appliedNoticeText.value
    }
    if (status === 'error' && props.table.ai.queryError.value) {
        return props.table.ai.queryError.value
    }
    if (status === 'idle' && undoAnnouncement.value !== '') {
        return undoAnnouncement.value
    }
    return ''
})

function onToggleChip(chipKey: string): void {
    props.table.ai.toggleProposalChip(chipKey)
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
    if (localPrompt.value.trim() === '' || isLoading.value) {
        return
    }
    void props.table.ai.submitAiQuery(localPrompt.value)
}

function onSelectExample(example: string): void {
    const maxLen = maxPromptLength.value
    const clamped = maxLen > 0 && example.length > maxLen ? example.slice(0, maxLen) : example
    localPrompt.value = clamped
    props.table.ai.setPrompt(clamped)
    void props.table.ai.submitAiQuery(clamped)
}

function onRefine(): void {
    promptInputRef.value?.focus()
}

function onDismissProposal(): void {
    props.table.ai.discardAiProposal()
}

function onUndo(): void {
    const hadPinUndo = props.table.ai.lastAppliedPinSummary.value !== null
    props.table.ai.undoLastAiQuery()
    undoAnnouncement.value = translate(
        props.table.schema.value,
        plugin.t,
        hadPinUndo ? 'ai.pin_rows_undone' : 'ai.undo',
    )
}

function onClose(): void {
    if (isLoading.value || props.table.ai.queryStatus.value === 'proposal') {
        props.table.ai.discardAiProposal()
    }
    emit('close')
}
</script>

<template>
    <div
        v-if="props.open"
        role="region"
        :aria-label="translate(props.table.schema.value, plugin.t, 'ai.ask_label')"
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
                    :placeholder="promptPlaceholder"
                    :aria-label="translate(props.table.schema.value, plugin.t, 'ai.ask_label')"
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
            <button
                v-else
                type="submit"
                data-tabula-ai-submit
                :disabled="localPrompt.trim() === ''"
                class="inline-flex min-h-9 items-center gap-1.5 rounded-md bg-tabula-accent px-3.5 py-1.5 text-xs font-medium text-white hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
            >
                <component :is="sparklesIcon" class="h-3.5 w-3.5" />
                <span>{{ translate(props.table.schema.value, plugin.t, 'ai.submit') }}</span>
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
                v-if="chipRenderEntries.length > 0"
                class="mt-2.5 flex flex-wrap items-center gap-1.5"
            >
                <button
                    v-for="entry in chipRenderEntries"
                    :key="entry.chipKey"
                    type="button"
                    :data-tabula-ai-proposal-chip="entry.chipKey"
                    :data-tabula-ai-chip-kind="entry.isUi ? 'ui' : 'query'"
                    :aria-pressed="!entry.isExcluded"
                    class="inline-flex min-h-7 items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-xs transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    :class="entry.classes"
                    @click="onToggleChip(entry.chipKey)"
                >
                    <component
                        :is="entry.icon"
                        v-if="entry.icon !== null"
                        class="h-3.5 w-3.5 shrink-0"
                        :class="{ 'text-tabula-accent': !entry.isExcluded }"
                    />
                    <span class="font-medium text-tabula-muted">{{ entry.chip.label }}:</span>
                    <span>{{ entry.chip.value_label }}</span>
                </button>
            </div>

            <TableAiRowPinPreview
                v-if="activeProposal.row_pinning != null"
                :proposal="activeProposal.row_pinning"
                :excluded-row-keys="props.table.ai.excludedPinRowKeys.value"
                :schema="props.table.schema.value"
                :ui="props.ui"
                @toggle-row="props.table.ai.toggleProposalPinRow($event)"
                @toggle-all="props.table.ai.setAllProposalPinRows($event)"
            />

            <TableAiComparePreview
                v-if="activeProposal.compare_rows"
                :table="props.table"
                :compare="activeProposal.compare_rows"
                :ui="props.ui"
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
                    :disabled="isApplyDisabled"
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md bg-tabula-accent px-3 py-1.5 text-xs font-medium text-white hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="props.table.ai.applyAiProposal()"
                >
                    <component
                        :is="
                            hasReadyCompare &&
                            !hasActiveQueryChanges &&
                            !hasActiveUiChanges &&
                            !hasApplicablePinRows
                                ? scaleIcon
                                : checkIcon
                        "
                        class="h-3.5 w-3.5"
                    />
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
                <span class="font-medium text-tabula-text">
                    {{ appliedNoticeText }}
                </span>
                <span
                    v-if="props.table.ai.lastAppliedExplanation.value"
                    class="ms-2 text-tabula-muted"
                >
                    {{ props.table.ai.lastAppliedExplanation.value }}
                </span>
            </div>
            <div class="flex shrink-0 flex-wrap items-center gap-2">
                <button
                    v-if="props.table.ai.lastAppliedCompare.value !== null"
                    type="button"
                    data-tabula-ai-reopen-compare
                    class="inline-flex min-h-9 shrink-0 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="props.table.ai.reopenLastAiComparison()"
                >
                    <component :is="scaleIcon" class="h-3.5 w-3.5 text-tabula-accent" />
                    <span>{{ translate(props.table.schema.value, plugin.t, 'ai.compare_rows_reopen') }}</span>
                </button>
                <button
                    v-if="
                        props.table.ai.previousStateSnapshot.value !== null ||
                        props.table.ai.previousUiSnapshot.value !== null ||
                        props.table.ai.previousRowPinningSnapshot.value !== null
                    "
                    type="button"
                    data-tabula-ai-undo
                    class="inline-flex min-h-9 shrink-0 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onUndo"
                >
                    <component :is="undoIcon" class="h-3.5 w-3.5 text-tabula-muted" />
                    <span>{{ translate(props.table.schema.value, plugin.t, 'ai.undo') }}</span>
                </button>
            </div>
        </div>
    </div>
</template>

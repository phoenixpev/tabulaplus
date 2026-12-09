<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, nextTick, shallowRef, useTemplateRef, watch, type Component } from 'vue'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import {
    buildProposalChipKey,
    findExcludedModeChip,
    isProposalChipDisabledByExcludedMode,
    isProposalChipEffectivelyExcluded,
    isViewModeDatePaginated,
} from '../composables/useTableAi'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type { AiProposedChip } from '../types/wire'

const props = defineProps<{
    table: UseServerTableReturn<TCells>
    open: boolean
    ui?: DataTableUiClasses | undefined
}>()

const emit = defineEmits<{
    close: []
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

const promptInputRef = useTemplateRef<HTMLInputElement>('promptInputEl')
const localPrompt = shallowRef(props.table.ai.prompt.value)
const transitionAnnouncement = shallowRef('')
const hasUndoneLastQuery = shallowRef(false)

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

const isLoading = computed<boolean>(() => props.table.ai.queryStatus.value === 'loading')

const activeProposal = computed(() => props.table.ai.proposal.value)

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
    const status = props.table.ai.queryStatus.value
    const s = props.table.schema.value
    if (status === 'loading') {
        return translate(s, plugin.t, 'ai.loading_query')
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
        return translate(s, plugin.t, 'ai.applied_notice')
    }
    if (status === 'idle' && hasUndoneLastQuery.value) {
        return translate(s, plugin.t, 'ai.undone_notice')
    }
    if (status === 'error' && props.table.ai.queryError.value) {
        return props.table.ai.queryError.value
    }
    return ''
})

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
    transitionAnnouncement.value = ''
    void props.table.ai.submitAiQuery(localPrompt.value)
}

function onSelectExample(example: string): void {
    const maxLen = maxPromptLength.value
    const clamped = maxLen > 0 && example.length > maxLen ? example.slice(0, maxLen) : example
    transitionAnnouncement.value = ''
    localPrompt.value = clamped
    props.table.ai.setPrompt(clamped)
    void props.table.ai.submitAiQuery(clamped)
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
    props.table.ai.discardAiProposal()
}

function onClose(): void {
    transitionAnnouncement.value = ''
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
                    :placeholder="translate(props.table.schema.value, plugin.t, 'ai.ask_placeholder')"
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
                    <span>{{ chip.value_label }}</span>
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
            v-else-if="props.table.ai.queryStatus.value === 'applied'"
            data-tabula-ai-applied-banner
            class="mt-2.5 flex flex-wrap items-center justify-between gap-2 rounded-md border border-tabula-border bg-tabula-surface px-3 py-2 text-xs"
        >
            <div class="min-w-0 flex-1">
                <span class="font-medium text-tabula-text">
                    {{ translate(props.table.schema.value, plugin.t, 'ai.applied_notice') }}
                </span>
                <span
                    v-if="props.table.ai.lastAppliedExplanation.value"
                    class="ms-2 text-tabula-muted"
                >
                    {{ props.table.ai.lastAppliedExplanation.value }}
                </span>
            </div>
            <button
                type="button"
                data-tabula-ai-undo
                class="inline-flex min-h-9 shrink-0 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="props.table.ai.undoLastAiQuery()"
            >
                <component :is="undoIcon" class="h-3.5 w-3.5 text-tabula-muted" />
                <span>{{ translate(props.table.schema.value, plugin.t, 'ai.undo') }}</span>
            </button>
        </div>
    </div>
</template>

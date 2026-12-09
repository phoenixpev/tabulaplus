<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, nextTick, shallowRef, useTemplateRef, watch } from 'vue'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import { buildProposalChipKey } from '../composables/useTableAi'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type { AiFormulaProposalResponse, AiProposedChip } from '../types/wire'

const props = defineProps<{
    table: UseServerTableReturn<TCells>
    open: boolean
    ui?: DataTableUiClasses | undefined
    initialMode?: 'query' | 'formula' | undefined
}>()

const emit = defineEmits<{
    close: []
    'open-formula-proposal': [proposal: AiFormulaProposalResponse]
}>()

const plugin = useTabulaContext()
const sparklesIcon = computed(() => resolveIcon('sparkles', plugin.icons))
const closeIcon = computed(() => resolveIcon('x', plugin.icons))
const undoIcon = computed(() => resolveIcon('arrowUturnLeft', plugin.icons))
const checkIcon = computed(() => resolveIcon('check', plugin.icons))
const alertIcon = computed(() => resolveIcon('alertCircle', plugin.icons))

const promptInputRef = useTemplateRef<HTMLInputElement>('promptInputEl')
const localPrompt = shallowRef(props.table.ai.prompt.value)
const localFormulaPrompt = shallowRef('')

const canQuery = computed<boolean>(() => props.table.ai.canQuery.value)
const canAuthorFormula = computed<boolean>(() => props.table.ai.canAuthorFormula.value)
const activeMode = shallowRef<'query' | 'formula'>('query')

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
    [() => props.open, () => props.initialMode],
    ([isOpen, nextInitial]) => {
        if (!isOpen) {
            return
        }
        if (nextInitial === 'formula' && canAuthorFormula.value) {
            activeMode.value = 'formula'
        } else if (nextInitial === 'query' && canQuery.value) {
            activeMode.value = 'query'
        } else if (!canQuery.value && canAuthorFormula.value) {
            activeMode.value = 'formula'
        } else {
            activeMode.value = 'query'
        }
    },
    { immediate: true },
)

watch([canQuery, canAuthorFormula], ([queryAllowed, formulaAllowed]) => {
    if (activeMode.value === 'formula' && !formulaAllowed) {
        activeMode.value = 'query'
    } else if (activeMode.value === 'query' && !queryAllowed && formulaAllowed) {
        activeMode.value = 'formula'
    }
})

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

const formulaExamplePrompts = computed<readonly string[]>(
    () => props.table.schema.value.ai?.formula_example_prompts ?? [],
)

const activeExamplePrompts = computed<readonly string[]>(() =>
    activeMode.value === 'formula' ? formulaExamplePrompts.value : examplePrompts.value,
)

const currentPrompt = computed<string>(() =>
    activeMode.value === 'formula' ? localFormulaPrompt.value : localPrompt.value,
)

const isQueryLoading = computed<boolean>(() => props.table.ai.queryStatus.value === 'loading')
const isFormulaLoading = computed<boolean>(() => props.table.ai.formulaStatus.value === 'loading')
const isLoading = computed<boolean>(() =>
    activeMode.value === 'formula' ? isFormulaLoading.value : isQueryLoading.value,
)

const activeProposal = computed(() => props.table.ai.proposal.value)

const allChipsExcluded = computed<boolean>(() => {
    const current = activeProposal.value
    if (!current || current.applied_chips.length === 0) {
        return false
    }
    const excluded = props.table.ai.excludedChipKeys.value
    return current.applied_chips.every((chip) => excluded.has(buildProposalChipKey(chip)))
})

const currentInputLabel = computed<string>(() => {
    const s = props.table.schema.value
    return activeMode.value === 'formula'
        ? translate(s, plugin.t, 'ai.formula_label')
        : translate(s, plugin.t, 'ai.ask_label')
})

const currentPlaceholder = computed<string>(() => {
    const s = props.table.schema.value
    return activeMode.value === 'formula'
        ? translate(s, plugin.t, 'ai.formula_placeholder')
        : translate(s, plugin.t, 'ai.ask_placeholder')
})

const currentSubmitLabel = computed<string>(() => {
    const s = props.table.schema.value
    return activeMode.value === 'formula'
        ? translate(s, plugin.t, 'ai.formula_generate')
        : translate(s, plugin.t, 'ai.submit')
})

const currentLoadingLabel = computed<string>(() => {
    const s = props.table.schema.value
    return activeMode.value === 'formula'
        ? translate(s, plugin.t, 'ai.loading_formula')
        : translate(s, plugin.t, 'ai.loading_query')
})

const liveAnnouncement = computed<string>(() => {
    const s = props.table.schema.value
    if (activeMode.value === 'formula') {
        const fStatus = props.table.ai.formulaStatus.value
        if (fStatus === 'loading') {
            return translate(s, plugin.t, 'ai.loading_formula')
        }
        if (fStatus === 'ready' && props.table.ai.formulaProposal.value !== null) {
            return translate(s, plugin.t, 'ai.formula_ready_announcement')
        }
        if (fStatus === 'error' && props.table.ai.formulaError.value) {
            return props.table.ai.formulaError.value
        }
        return ''
    }

    const status = props.table.ai.queryStatus.value
    if (status === 'loading') {
        return translate(s, plugin.t, 'ai.loading_query')
    }
    if (status === 'proposal' && activeProposal.value !== null) {
        return activeProposal.value.explanation
    }
    if (status === 'applied') {
        return translate(s, plugin.t, 'ai.applied_notice')
    }
    if (status === 'error' && props.table.ai.queryError.value) {
        return props.table.ai.queryError.value
    }
    return ''
})

function setMode(mode: 'query' | 'formula'): void {
    if (mode === 'formula' && !canAuthorFormula.value) {
        return
    }
    if (mode === 'query' && !canQuery.value) {
        return
    }
    activeMode.value = mode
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
    if (activeMode.value === 'formula') {
        localFormulaPrompt.value = value
    } else {
        localPrompt.value = value
        props.table.ai.setPrompt(value)
    }
}

async function submitFormulaPrompt(rawPrompt: string): Promise<void> {
    const result = await props.table.ai.authorFormula(rawPrompt)
    if (result !== null) {
        emit('open-formula-proposal', result)
    }
}

function onSubmit(): void {
    if (currentPrompt.value.trim() === '' || isLoading.value) {
        return
    }
    if (activeMode.value === 'formula') {
        void submitFormulaPrompt(localFormulaPrompt.value)
        return
    }
    void props.table.ai.submitAiQuery(localPrompt.value)
}

function onSelectExample(example: string): void {
    const maxLen = maxPromptLength.value
    const clamped = maxLen > 0 && example.length > maxLen ? example.slice(0, maxLen) : example
    if (activeMode.value === 'formula') {
        localFormulaPrompt.value = clamped
        void submitFormulaPrompt(clamped)
        return
    }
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

function onClose(): void {
    if (isFormulaLoading.value) {
        props.table.ai.cancelAiRequests()
    }
    if (isQueryLoading.value || props.table.ai.queryStatus.value === 'proposal') {
        props.table.ai.discardAiProposal()
    }
    emit('close')
}
</script>

<template>
    <div
        v-if="props.open && (canQuery || canAuthorFormula)"
        role="region"
        :aria-label="currentInputLabel"
        :aria-busy="isLoading ? 'true' : undefined"
        data-tabula-ai-assistant-bar
        data-tabula-no-print
        class="border-b border-tabula-border bg-tabula-surface-subtle/60 px-4 py-3 text-start text-tabula-text sm:px-5"
        :class="props.ui?.aiBar"
        @keydown.escape.prevent.stop="onClose"
    >
        <p class="sr-only" aria-live="polite">
            {{ liveAnnouncement }}
        </p>

        <div
            v-if="canAuthorFormula"
            role="group"
            aria-label="AI mode"
            :data-tabula-ai-mode="activeMode"
            class="mb-2 inline-flex rounded-md border border-tabula-border bg-tabula-surface p-0.5"
        >
            <button
                v-if="canQuery"
                type="button"
                data-tabula-ai-mode-option="query"
                :aria-pressed="activeMode === 'query'"
                class="inline-flex min-h-7 items-center rounded px-2.5 py-1 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                :class="
                    activeMode === 'query'
                        ? 'bg-tabula-accent/15 text-tabula-accent'
                        : 'text-tabula-muted hover:text-tabula-text'
                "
                @click="setMode('query')"
            >
                {{ translate(props.table.schema.value, plugin.t, 'ai.mode_query') }}
            </button>
            <button
                type="button"
                data-tabula-ai-mode-option="formula"
                :aria-pressed="activeMode === 'formula'"
                class="inline-flex min-h-7 items-center rounded px-2.5 py-1 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                :class="
                    activeMode === 'formula'
                        ? 'bg-tabula-accent/15 text-tabula-accent'
                        : 'text-tabula-muted hover:text-tabula-text'
                "
                @click="setMode('formula')"
            >
                {{ translate(props.table.schema.value, plugin.t, 'ai.mode_formula') }}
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
                    data-tabula-ai-prompt-input
                    :value="currentPrompt"
                    :maxlength="maxPromptLength"
                    :placeholder="currentPlaceholder"
                    :aria-label="currentInputLabel"
                    class="min-h-9 w-full rounded-md border border-tabula-border bg-tabula-surface ps-9 pe-16 py-1.5 text-sm text-tabula-text placeholder:text-tabula-muted focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-0"
                    @input="onPromptInput"
                />
                <span
                    data-tabula-ai-char-count
                    class="pointer-events-none absolute inset-y-0 end-0 flex items-center pe-2.5 text-[11px] tabular-nums text-tabula-muted"
                >
                    {{ currentPrompt.length }}/{{ maxPromptLength }}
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
                type="button"
                data-tabula-ai-submit
                :disabled="currentPrompt.trim() === ''"
                class="inline-flex min-h-9 items-center gap-1.5 rounded-md bg-tabula-accent px-3.5 py-1.5 text-xs font-medium text-white hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="onSubmit"
            >
                <component :is="sparklesIcon" class="h-3.5 w-3.5" />
                <span>{{ currentSubmitLabel }}</span>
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
                currentPrompt.trim() === '' &&
                activeExamplePrompts.length > 0 &&
                (activeMode === 'formula' || props.table.ai.queryStatus.value !== 'proposal')
            "
            class="mt-2 flex flex-wrap items-center gap-1.5"
        >
            <button
                v-for="example in activeExamplePrompts"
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
            role="status"
            aria-busy="true"
            data-tabula-ai-loading
            class="mt-2 text-xs text-tabula-muted"
        >
            {{ currentLoadingLabel }}
        </p>

        <div
            v-if="activeMode === 'formula' && props.table.ai.formulaError.value"
            role="alert"
            data-tabula-ai-formula-error
            class="mt-2 rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-tabula-danger dark:border-rose-800/70 dark:bg-rose-950/40"
        >
            <p class="font-medium">
                {{ props.table.ai.formulaError.value }}
            </p>
            <p
                v-if="props.table.ai.formulaErrorDetail.value"
                data-tabula-ai-formula-error-detail
                class="mt-1 break-words font-mono text-[11px] opacity-90"
            >
                {{ props.table.ai.formulaErrorDetail.value }}
            </p>
        </div>

        <div
            v-if="activeMode === 'query' && props.table.ai.queryError.value"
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
            v-if="
                activeMode === 'query' &&
                props.table.ai.queryStatus.value === 'proposal' &&
                activeProposal !== null
            "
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
                    <span>{{ chip.value_label }}</span>
                </button>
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
            v-else-if="activeMode === 'query' && props.table.ai.queryStatus.value === 'applied'"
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

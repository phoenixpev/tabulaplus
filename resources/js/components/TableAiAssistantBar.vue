<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, nextTick, shallowRef, useTemplateRef, watch } from 'vue'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import { buildProposalChipKey } from '../composables/useTableAi'
import TableAiPromptLibraryPopover from '@tabula/components/TableAiPromptLibraryPopover.vue'
import TableAiPromptParamForm from '@tabula/components/TableAiPromptParamForm.vue'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type { AiPromptTemplateSchema, AiProposedChip } from '../types/wire'

const props = defineProps<{
    table: UseServerTableReturn<TCells>
    open: boolean
    ui?: DataTableUiClasses | undefined
}>()

const emit = defineEmits<{
    close: []
    'open-ai-summary': []
}>()

const plugin = useTabulaContext()
const sparklesIcon = computed(() => resolveIcon('sparkles', plugin.icons))
const listIcon = computed(() => resolveIcon('list', plugin.icons))
const closeIcon = computed(() => resolveIcon('x', plugin.icons))
const undoIcon = computed(() => resolveIcon('arrowUturnLeft', plugin.icons))
const checkIcon = computed(() => resolveIcon('check', plugin.icons))
const alertIcon = computed(() => resolveIcon('alertCircle', plugin.icons))
const clockIcon = computed(() => resolveIcon('clock', plugin.icons))
const queryBudgetExceeded = computed(() => props.table.ai.queryBudgetExceeded.value)

const promptInputRef = useTemplateRef<HTMLInputElement>('promptInputEl')
const promptsTriggerRef = useTemplateRef<HTMLButtonElement>('promptsTriggerEl')
const localPrompt = shallowRef(props.table.ai.prompt.value)
const isPromptPopoverOpen = shallowRef(false)
const draftPromptForEditor = shallowRef('')
const draftEditorNonce = shallowRef(0)

const canQuery = computed<boolean>(() => props.table.ai.canQuery.value)
const canPromptLibrary = computed<boolean>(() => props.table.ai.canPromptLibrary.value)
const canSavePrompts = computed<boolean>(() => props.table.ai.canSavePrompts.value)

const pinnedPrompts = computed<readonly AiPromptTemplateSchema[]>(() =>
    canPromptLibrary.value
        ? props.table.ai.promptTemplates.value.filter((tpl) => tpl.is_pinned)
        : [],
)

const activeTemplate = computed<AiPromptTemplateSchema | null>(() => {
    const activeId = props.table.ai.activePromptTemplateId.value
    if (!activeId || !canPromptLibrary.value) {
        return null
    }
    return props.table.ai.promptTemplates.value.find((tpl) => tpl.id === activeId) ?? null
})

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
            if (canPromptLibrary.value) {
                void props.table.ai.loadPromptLibrary()
            }
            await nextTick()
            if (activeTemplate.value === null) {
                if (canQuery.value) {
                    promptInputRef.value?.focus()
                } else {
                    promptsTriggerRef.value?.focus()
                }
            }
        } else {
            isPromptPopoverOpen.value = false
            draftPromptForEditor.value = ''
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

const allChipsExcluded = computed<boolean>(() => {
    const current = activeProposal.value
    if (!current || current.applied_chips.length === 0) {
        return false
    }
    const excluded = props.table.ai.excludedChipKeys.value
    return current.applied_chips.every((chip) => excluded.has(buildProposalChipKey(chip)))
})

const liveAnnouncement = computed<string>(() => {
    const status = props.table.ai.queryStatus.value
    const s = props.table.schema.value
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

function togglePromptPopover(): void {
    draftPromptForEditor.value = ''
    isPromptPopoverOpen.value = !isPromptPopoverOpen.value
}

function onOpenSavePrompt(): void {
    const trimmed = localPrompt.value.trim()
    if (!canSavePrompts.value || trimmed === '') {
        return
    }
    draftPromptForEditor.value = trimmed
    draftEditorNonce.value += 1
    isPromptPopoverOpen.value = true
}

async function executePromptTemplate(
    template: AiPromptTemplateSchema,
    params: Record<string, string | number | null>,
): Promise<void> {
    const runPromise = props.table.ai.runPromptTemplate(template, params)
    if (template.target === 'summarize' && props.table.ai.canSummarize.value) {
        emit('open-ai-summary')
    }
    await runPromise
}

async function onSelectPromptTemplate(template: AiPromptTemplateSchema): Promise<void> {
    const wasPopoverOpen = isPromptPopoverOpen.value
    isPromptPopoverOpen.value = false
    if (template.parameters.length > 0) {
        props.table.ai.selectPromptTemplate(template.id)
        return
    }
    props.table.ai.selectPromptTemplate(null)
    if (wasPopoverOpen && template.target === 'summarize' && props.table.ai.canSummarize.value) {
        promptsTriggerRef.value?.focus()
    }
    await executePromptTemplate(template, {})
}

async function onRunActiveTemplate(
    params: Record<string, string | number | null>,
): Promise<void> {
    const tpl = activeTemplate.value
    if (!tpl) {
        return
    }
    await executePromptTemplate(tpl, params)
}

async function onInsertTemplateText(renderedPrompt: string): Promise<void> {
    const maxLen = maxPromptLength.value
    const clamped =
        maxLen > 0 && renderedPrompt.length > maxLen
            ? renderedPrompt.slice(0, maxLen)
            : renderedPrompt
    localPrompt.value = clamped
    props.table.ai.setPrompt(clamped)
    props.table.ai.selectPromptTemplate(null)
    await nextTick()
    promptInputRef.value?.focus()
}

async function onCancelParamForm(): Promise<void> {
    props.table.ai.selectPromptTemplate(null)
    await nextTick()
    if (canQuery.value) {
        promptInputRef.value?.focus()
    } else {
        promptsTriggerRef.value?.focus()
    }
}

function onClose(): void {
    isPromptPopoverOpen.value = false
    draftPromptForEditor.value = ''
    props.table.ai.selectPromptTemplate(null)
    if (isLoading.value || props.table.ai.queryStatus.value === 'proposal') {
        props.table.ai.discardAiProposal()
    }
    emit('close')
}

async function onEscape(): Promise<void> {
    if (isPromptPopoverOpen.value) {
        isPromptPopoverOpen.value = false
        await nextTick()
        promptsTriggerRef.value?.focus()
        return
    }
    if (activeTemplate.value !== null) {
        await onCancelParamForm()
        return
    }
    onClose()
}
</script>

<template>
    <div
        v-if="props.open"
        role="region"
        :aria-label="
            canQuery
                ? translate(props.table.schema.value, plugin.t, 'ai.ask_label')
                : translate(props.table.schema.value, plugin.t, 'ai.prompts_title')
        "
        data-tabula-ai-assistant-bar
        data-tabula-no-print
        class="border-b border-tabula-border bg-tabula-surface-subtle/60 px-4 py-3 text-start text-tabula-text sm:px-5"
        :class="props.ui?.aiBar"
        @keydown.escape.prevent.stop="onEscape"
    >
        <p class="sr-only" aria-live="polite">
            {{ liveAnnouncement }}
        </p>

        <form class="flex flex-wrap items-center gap-2" @submit.prevent="onSubmit">
            <button
                v-if="canPromptLibrary"
                ref="promptsTriggerEl"
                type="button"
                data-tabula-ai-prompts-trigger
                aria-haspopup="dialog"
                :aria-expanded="isPromptPopoverOpen"
                class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click.stop="togglePromptPopover"
            >
                <component :is="listIcon" class="h-3.5 w-3.5 text-tabula-accent" />
                <span>{{ translate(props.table.schema.value, plugin.t, 'ai.prompts_label') }}</span>
            </button>

            <div v-if="canQuery" class="relative min-w-60 flex-1">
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

            <template v-if="canQuery">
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
            </template>

            <button
                v-if="canSavePrompts && canQuery && localPrompt.trim() !== ''"
                type="button"
                data-tabula-ai-save-prompt-trigger
                class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click.stop="onOpenSavePrompt"
            >
                {{ translate(props.table.schema.value, plugin.t, 'ai.prompts_save') }}
            </button>

            <button
                type="button"
                data-tabula-ai-close
                :aria-label="translate(props.table.schema.value, plugin.t, 'actions.close')"
                class="inline-flex min-h-9 min-w-9 items-center justify-center rounded-md text-tabula-muted hover:bg-tabula-surface hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                :class="!canQuery ? 'ms-auto' : ''"
                @click="onClose"
            >
                <component :is="closeIcon" class="h-4 w-4" />
            </button>
        </form>

        <TableAiPromptLibraryPopover
            v-if="canPromptLibrary"
            :table="props.table"
            :open="isPromptPopoverOpen"
            :initial-draft-prompt="draftPromptForEditor"
            :draft-nonce="draftEditorNonce"
            :ui="props.ui"
            @close="isPromptPopoverOpen = false"
            @select-template="onSelectPromptTemplate"
            @clear-draft="draftPromptForEditor = ''"
        />

        <TableAiPromptParamForm
            v-if="activeTemplate !== null && activeTemplate.parameters.length > 0"
            :template="activeTemplate"
            :schema="props.table.schema.value"
            :max-prompt-length="maxPromptLength"
            :is-loading="
                activeTemplate.target === 'summarize'
                    ? props.table.ai.summaryStatus.value === 'loading'
                    : isLoading
            "
            :can-insert-text="canQuery"
            :ui="props.ui"
            @run="onRunActiveTemplate"
            @insert-text="onInsertTemplateText"
            @cancel="onCancelParamForm"
        />

        <div
            v-if="
                (!canQuery || localPrompt.trim() === '') &&
                activeTemplate === null &&
                props.table.ai.queryStatus.value !== 'proposal' &&
                (pinnedPrompts.length > 0 || (canQuery && examplePrompts.length > 0))
            "
            class="mt-2 flex flex-wrap items-center gap-1.5"
        >
            <button
                v-for="pinned in pinnedPrompts"
                :key="pinned.id"
                type="button"
                :data-tabula-ai-pinned-prompt="pinned.id"
                class="inline-flex min-h-7 items-center rounded-full border border-tabula-accent/40 bg-tabula-accent/10 px-2.5 py-0.5 text-xs font-medium text-tabula-accent transition-colors hover:border-tabula-accent hover:bg-tabula-accent/15 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="onSelectPromptTemplate(pinned)"
            >
                {{ pinned.title }}
            </button>
            <template v-if="canQuery">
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
            </template>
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
            :data-tabula-ai-budget-exceeded="
                queryBudgetExceeded ? (queryBudgetExceeded.scope ?? 'unknown') : undefined
            "
            class="mt-2 rounded-md border px-3 py-2 text-xs"
            :class="
                queryBudgetExceeded
                    ? 'border-amber-300 bg-amber-50/90 text-amber-950 dark:border-amber-700/70 dark:bg-amber-950/40 dark:text-amber-200'
                    : 'border-rose-200 bg-rose-50 text-tabula-danger dark:border-rose-800/70 dark:bg-rose-950/40'
            "
        >
            <div v-if="queryBudgetExceeded" class="flex items-start gap-2">
                <component :is="clockIcon" class="mt-0.5 h-3.5 w-3.5 shrink-0" />
                <div class="min-w-0 flex-1">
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
            </div>
            <template v-else>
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
            </template>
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

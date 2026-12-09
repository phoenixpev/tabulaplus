<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, nextTick, shallowRef, useTemplateRef, watch } from 'vue'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import { resolveFormattingBadgeClasses, resolveFormattingDotClasses } from '../utils/styles'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type { AiFormattingDroppedRule, ConditionalFormattingRule } from '../types/wire'

const DROPPED_REASON_FALLBACKS: Record<AiFormattingDroppedRule['reason'], string> = {
    disallowed_field: 'Disallowed or inaccessible column',
    invalid_operator: 'Unsupported operator',
    disallowed_style: 'Disallowed style token',
    depth_or_limit_exceeded: 'Condition complexity limit exceeded',
    capacity_exceeded: 'Maximum formatting rules capacity reached',
    invalid_structure: 'Invalid rule structure',
    invalid_rule: 'Invalid rule definition',
}

const props = withDefaults(
    defineProps<{
        table: UseServerTableReturn<TCells>
        open?: boolean | undefined
        showProposal?: boolean | undefined
        ui?: DataTableUiClasses | undefined
    }>(),
    {
        open: true,
        showProposal: true,
    },
)

const emit = defineEmits<{
    close: []
    'edit-in-modal': []
}>()

const plugin = useTabulaContext()
const sparklesIcon = computed(() => resolveIcon('sparkles', plugin.icons))
const closeIcon = computed(() => resolveIcon('x', plugin.icons))
const checkIcon = computed(() => resolveIcon('check', plugin.icons))
const alertIcon = computed(() => resolveIcon('alertCircle', plugin.icons))
const slidersIcon = computed(() => resolveIcon('sliders', plugin.icons))

const promptInputRef = useTemplateRef<HTMLInputElement>('promptInputEl')
const localPrompt = shallowRef(props.table.ai.formattingPrompt.value)
const localMergeMode = shallowRef<'merge' | 'replace'>(
    props.table.schema.value.ai?.formatting_merge_mode ?? 'merge',
)

watch(
    () => props.table.ai.formattingPrompt.value,
    (nextPrompt) => {
        if (nextPrompt !== localPrompt.value) {
            localPrompt.value = nextPrompt
        }
    },
    { immediate: true, flush: 'sync' },
)

watch(
    () => props.table.schema.value.ai?.formatting_merge_mode,
    (nextDefaultMode) => {
        if (
            nextDefaultMode &&
            props.table.ai.formattingStatus.value === 'idle'
        ) {
            localMergeMode.value = nextDefaultMode
        }
    },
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

function tf(
    key: string,
    fallback: string,
    params?: Record<string, string | number>,
): string {
    const resolved = translate(props.table.schema.value, plugin.t, key, params)
    if (resolved !== key) {
        return resolved
    }
    if (!params) {
        return fallback
    }
    return fallback.replace(/:([A-Za-z0-9_]+)/g, (match, paramKey: string) =>
        Object.hasOwn(params, paramKey) && params[paramKey] !== undefined
            ? String(params[paramKey])
            : match,
    )
}

const maxPromptLength = computed<number>(
    () => props.table.schema.value.ai?.max_prompt_length ?? 500,
)

const examplePrompts = computed<readonly string[]>(
    () => props.table.schema.value.ai?.formatting_example_prompts ?? [],
)

const formattingStatus = computed(() => props.table.ai.formattingStatus.value)
const isLoading = computed<boolean>(() => formattingStatus.value === 'loading')
const isSaving = computed<boolean>(() => formattingStatus.value === 'saving')
const activeProposal = computed(() => props.table.ai.formattingProposal.value)

const allProposedExcluded = computed<boolean>(() => {
    const current = activeProposal.value
    if (!current || current.proposed_rules.length === 0) {
        return false
    }
    const excluded = props.table.ai.excludedFormattingRuleIds.value
    return current.proposed_rules.every((rule) => excluded.has(rule.id))
})

const liveAnnouncement = computed<string>(() => {
    if (formattingStatus.value === 'loading') {
        return tf('ai.formatting.loading', 'Generating conditional formatting rules...')
    }
    if (formattingStatus.value === 'preview' && activeProposal.value !== null) {
        return tf(
            'ai.formatting.preview_ready',
            ':count rule(s) ready to preview. :explanation',
            {
                count: activeProposal.value.proposed_rules.length,
                explanation: activeProposal.value.explanation,
            },
        )
    }
    if (formattingStatus.value === 'saved') {
        return tf('ai.formatting.saved_notice', 'Saved :count AI formatting rules.', {
            count: props.table.formattingRules.value.length,
        })
    }
    if (formattingStatus.value === 'error' && props.table.ai.formattingError.value) {
        return props.table.ai.formattingError.value
    }
    return ''
})

function isRuleExcluded(ruleId: string): boolean {
    return props.table.ai.excludedFormattingRuleIds.value.has(ruleId)
}

function getRuleMatchCount(rule: ConditionalFormattingRule): number | null {
    return props.table.countFormattingRuleMatches(rule)
}

function formatScopeLabel(rule: ConditionalFormattingRule): string {
    if (rule.scope === 'row') {
        return tf('ai.formatting.scope_row', 'Row')
    }
    const colLabel =
        props.table.schema.value.columns.find((c) => c.key === rule.target_column)?.label ??
        rule.target_column ??
        ''
    return tf('ai.formatting.scope_cell', 'Cell: :column', { column: colLabel })
}

function formatDroppedReason(reason: AiFormattingDroppedRule['reason']): string {
    return tf(`ai.formatting.dropped_reason.${reason}`, DROPPED_REASON_FALLBACKS[reason])
}

function onToggleMergeMode(): void {
    localMergeMode.value = localMergeMode.value === 'merge' ? 'replace' : 'merge'
}

function onPromptInput(event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLInputElement)) {
        return
    }
    const maxLen = maxPromptLength.value
    const value =
        maxLen > 0 && target.value.length > maxLen
            ? target.value.slice(0, maxLen)
            : target.value
    if (value !== target.value) {
        target.value = value
    }
    localPrompt.value = value
    props.table.ai.setFormattingPrompt(value)
}

function onSubmit(): void {
    if (localPrompt.value.trim() === '' || isLoading.value || isSaving.value) {
        return
    }
    void props.table.ai.submitAiFormatting(localPrompt.value, {
        mergeMode: localMergeMode.value,
    })
}

function onSelectExample(example: string): void {
    if (isLoading.value || isSaving.value) {
        return
    }
    const maxLen = maxPromptLength.value
    const clamped =
        maxLen > 0 && example.length > maxLen ? example.slice(0, maxLen) : example
    localPrompt.value = clamped
    props.table.ai.setFormattingPrompt(clamped)
    void props.table.ai.submitAiFormatting(clamped, {
        mergeMode: localMergeMode.value,
    })
}

function onClose(): void {
    if (isLoading.value) {
        props.table.ai.cancelAiRequests()
    } else if (props.showProposal && formattingStatus.value === 'preview') {
        props.table.ai.discardAiFormattingProposal()
    }
    emit('close')
}
</script>

<template>
    <div
        v-if="props.open"
        role="region"
        :aria-label="tf('ai.formatting.prompt_label', 'Generate conditional formatting rules with AI')"
        data-tabula-ai-formatting-prompt
        data-tabula-no-print
        class="border-b border-tabula-border bg-tabula-surface-subtle/60 px-4 py-3 text-start text-tabula-text sm:px-5"
        :class="props.ui?.aiFormattingPrompt"
        @keydown.escape.prevent.stop="onClose"
    >
        <p class="sr-only" role="status" aria-live="polite">
            {{ liveAnnouncement }}
        </p>

        <form class="flex flex-wrap items-center gap-2" @submit.prevent="onSubmit">
            <div class="relative min-w-60 flex-1">
                <span
                    class="pointer-events-none absolute inset-y-0 start-0 flex items-center ps-3 text-tabula-accent"
                >
                    <component :is="sparklesIcon" aria-hidden="true" class="h-4 w-4" />
                </span>
                <input
                    ref="promptInputEl"
                    type="text"
                    data-tabula-ai-formatting-input
                    :value="localPrompt"
                    :maxlength="maxPromptLength"
                    :placeholder="
                        tf(
                            'ai.formatting.prompt_placeholder',
                            'Describe formatting rules (e.g., highlight pending orders over $5,000 in red)...',
                        )
                    "
                    :aria-label="
                        tf('ai.formatting.prompt_label', 'Describe conditional formatting rules')
                    "
                    class="min-h-9 w-full rounded-md border border-tabula-border bg-tabula-surface ps-9 pe-16 py-1.5 text-sm text-tabula-text placeholder:text-tabula-muted focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-0"
                    @input="onPromptInput"
                />
                <span
                    data-tabula-ai-formatting-char-count
                    class="pointer-events-none absolute inset-y-0 end-0 flex items-center pe-2.5 text-[11px] tabular-nums text-tabula-muted"
                >
                    {{ localPrompt.length }}/{{ maxPromptLength }}
                </span>
            </div>

            <button
                type="button"
                data-tabula-ai-formatting-merge-mode
                :aria-pressed="localMergeMode === 'replace'"
                :aria-label="
                    localMergeMode === 'merge'
                        ? tf('ai.formatting.merge_label', 'Mode: Merge (add to existing rules)')
                        : tf('ai.formatting.replace_label', 'Mode: Replace existing rules')
                "
                class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="onToggleMergeMode"
            >
                <span>
                    {{
                        localMergeMode === 'merge'
                            ? tf('ai.formatting.merge_mode', 'Merge (add)')
                            : tf('ai.formatting.replace_mode', 'Replace existing')
                    }}
                </span>
            </button>

            <button
                v-if="isLoading"
                type="button"
                data-tabula-ai-formatting-cancel
                class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="props.table.ai.cancelAiRequests()"
            >
                {{ tf('ai.formatting.cancel', 'Cancel') }}
            </button>
            <button
                v-else
                type="submit"
                data-tabula-ai-formatting-submit
                :disabled="localPrompt.trim() === '' || isSaving"
                class="inline-flex min-h-9 items-center gap-1.5 rounded-md bg-tabula-accent px-3.5 py-1.5 text-xs font-medium text-white hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
            >
                <component :is="sparklesIcon" aria-hidden="true" class="h-3.5 w-3.5" />
                <span>{{ tf('ai.formatting.submit', 'Generate Rules') }}</span>
            </button>

            <button
                type="button"
                data-tabula-ai-formatting-close
                :aria-label="tf('actions.close', 'Close')"
                class="inline-flex min-h-9 min-w-9 items-center justify-center rounded-md text-tabula-muted hover:bg-tabula-surface hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="onClose"
            >
                <component :is="closeIcon" aria-hidden="true" class="h-4 w-4" />
            </button>
        </form>

        <div
            v-if="
                localPrompt.trim() === '' &&
                examplePrompts.length > 0 &&
                formattingStatus !== 'preview'
            "
            class="mt-2 flex flex-wrap items-center gap-1.5"
        >
            <button
                v-for="example in examplePrompts"
                :key="example"
                type="button"
                data-tabula-ai-formatting-example
                class="inline-flex min-h-7 items-center rounded-full border border-tabula-border bg-tabula-surface px-2.5 py-0.5 text-xs text-tabula-muted transition-colors hover:border-tabula-accent hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="onSelectExample(example)"
            >
                {{ example }}
            </button>
        </div>

        <p
            v-if="isLoading"
            data-tabula-ai-formatting-loading
            class="mt-2 text-xs text-tabula-muted"
        >
            {{ tf('ai.formatting.loading', 'Generating conditional formatting rules...') }}
        </p>

        <div
            v-if="props.table.ai.formattingError.value"
            role="alert"
            data-tabula-ai-formatting-error
            class="mt-2 rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-tabula-danger dark:border-rose-800/70 dark:bg-rose-950/40"
        >
            <p class="font-medium">
                {{ props.table.ai.formattingError.value }}
            </p>
            <p
                v-if="props.table.ai.formattingErrorDetail.value"
                data-tabula-ai-formatting-error-detail
                class="mt-1 break-words font-mono text-[11px] opacity-90"
            >
                {{ props.table.ai.formattingErrorDetail.value }}
            </p>
        </div>

        <div
            v-if="
                props.showProposal &&
                (formattingStatus === 'preview' || formattingStatus === 'saving') &&
                activeProposal !== null
            "
            class="mt-3 rounded-tabula border border-tabula-border bg-tabula-surface p-3 shadow-2xs"
        >
            <div class="flex flex-wrap items-start justify-between gap-2">
                <p class="text-xs font-medium text-tabula-text">
                    {{ activeProposal.explanation }}
                </p>
                <span
                    class="inline-flex shrink-0 items-center rounded-full bg-tabula-accent/15 px-2 py-0.5 text-[11px] font-medium text-tabula-accent"
                >
                    {{
                        tf('ai.confidence', ':percent% confidence', {
                            percent: Math.round(activeProposal.confidence * 100),
                        })
                    }}
                </span>
            </div>

            <div
                v-if="activeProposal.proposed_rules.length > 0"
                class="mt-2.5 flex flex-wrap items-center gap-1.5"
            >
                <button
                    v-for="rule in activeProposal.proposed_rules"
                    :key="rule.id"
                    type="button"
                    :data-tabula-ai-formatting-rule-chip="rule.id"
                    :aria-pressed="!isRuleExcluded(rule.id)"
                    class="inline-flex min-h-7 items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-xs ring-1 ring-inset transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    :class="
                        isRuleExcluded(rule.id)
                            ? 'border-tabula-border bg-tabula-surface-subtle text-tabula-muted line-through opacity-65 ring-transparent'
                            : [resolveFormattingBadgeClasses(rule.style), 'border-transparent']
                    "
                    @click="props.table.ai.toggleProposedFormattingRule(rule.id)"
                >
                    <span
                        aria-hidden="true"
                        class="h-2 w-2 shrink-0 rounded-full"
                        :class="resolveFormattingDotClasses(rule.style)"
                    />
                    <span
                        class="rounded bg-tabula-surface/80 px-1 py-0.2 text-[10px] font-semibold text-tabula-accent"
                    >
                        {{ tf('ai.formatting.ai_draft_badge', 'AI Draft') }}
                    </span>
                    <span class="font-medium">{{ rule.name }}</span>
                    <span class="text-[11px] opacity-80">({{ formatScopeLabel(rule) }})</span>
                    <span
                        v-if="getRuleMatchCount(rule) !== null"
                        class="rounded bg-tabula-surface/80 px-1.5 py-0.2 text-[10px] tabular-nums"
                    >
                        {{
                            tf('ai.formatting.matches_count', 'Matches :count of :total rows', {
                                count: getRuleMatchCount(rule) ?? 0,
                                total: props.table.rows.value.length,
                            })
                        }}
                    </span>
                </button>
            </div>

            <div
                v-if="
                    activeProposal.dropped_rules.length > 0 ||
                    activeProposal.ambiguities.length > 0
                "
                data-tabula-ai-formatting-dropped-warning
                class="mt-2.5 space-y-1 rounded-md border border-amber-300 bg-amber-50/80 px-3 py-2 text-xs text-amber-900 dark:border-amber-700/70 dark:bg-amber-950/40 dark:text-amber-200"
            >
                <p
                    v-if="activeProposal.dropped_rules.length > 0"
                    class="flex items-start gap-1.5 font-medium"
                >
                    <component :is="alertIcon" aria-hidden="true" class="mt-0.5 h-3.5 w-3.5 shrink-0" />
                    <span>
                        {{
                            tf(
                                'ai.formatting.dropped_warning',
                                ':count proposed rules were skipped during validation.',
                                { count: activeProposal.dropped_rules.length },
                            )
                        }}
                    </span>
                </p>
                <ul
                    v-if="activeProposal.dropped_rules.length > 0"
                    class="list-disc space-y-0.5 ps-5"
                >
                    <li v-for="dropped in activeProposal.dropped_rules" :key="dropped.index">
                        <span v-if="dropped.name">{{ dropped.name }}: </span>
                        <span>{{ formatDroppedReason(dropped.reason) }}</span>
                    </li>
                </ul>
                <ul
                    v-if="activeProposal.ambiguities.length > 0"
                    class="list-disc space-y-0.5 ps-5"
                >
                    <li v-for="(amb, idx) in activeProposal.ambiguities" :key="idx">
                        {{ amb }}
                    </li>
                </ul>
            </div>

            <div class="mt-3 flex flex-wrap items-center gap-2">
                <button
                    type="button"
                    data-tabula-ai-formatting-save
                    :disabled="isSaving || allProposedExcluded"
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md bg-tabula-accent px-3 py-1.5 text-xs font-medium text-white hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="void props.table.ai.saveAiFormattingProposal()"
                >
                    <component :is="checkIcon" aria-hidden="true" class="h-3.5 w-3.5" />
                    <span>{{ tf('ai.formatting.save_rules', 'Save Rules') }}</span>
                </button>
                <button
                    type="button"
                    data-tabula-ai-formatting-edit
                    :disabled="isSaving"
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="emit('edit-in-modal')"
                >
                    <component :is="slidersIcon" aria-hidden="true" class="h-3.5 w-3.5 text-tabula-muted" />
                    <span>{{ tf('ai.formatting.edit_in_builder', 'Edit in Rule Builder') }}</span>
                </button>
                <button
                    type="button"
                    data-tabula-ai-formatting-discard
                    :disabled="isSaving"
                    class="inline-flex min-h-9 items-center rounded-md px-2.5 py-1.5 text-xs font-medium text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="props.table.ai.discardAiFormattingProposal()"
                >
                    {{ tf('ai.formatting.discard', 'Discard') }}
                </button>
            </div>
        </div>
    </div>
</template>

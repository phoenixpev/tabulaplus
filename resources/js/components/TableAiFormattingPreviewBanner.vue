<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, shallowRef, watch } from 'vue'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import { mergeFormattingRulesForDraft } from '../utils/formattingRules'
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

const props = defineProps<{
    table: UseServerTableReturn<TCells>
    ui?: DataTableUiClasses | undefined
}>()

const emit = defineEmits<{
    'edit-in-modal': []
}>()

const plugin = useTabulaContext()
const sparklesIcon = computed(() => resolveIcon('sparkles', plugin.icons))
const checkIcon = computed(() => resolveIcon('check', plugin.icons))
const alertIcon = computed(() => resolveIcon('alertCircle', plugin.icons))
const slidersIcon = computed(() => resolveIcon('sliders', plugin.icons))
const undoIcon = computed(() => resolveIcon('arrowUturnLeft', plugin.icons))
const closeIcon = computed(() => resolveIcon('x', plugin.icons))

const isSavedDismissed = shallowRef(false)
const lastSavedCount = shallowRef(0)

const status = computed(() => props.table.ai.formattingStatus.value)
const activeProposal = computed(() => props.table.ai.formattingProposal.value)
const ephemeralRules = computed(() => props.table.ephemeralFormattingRules.value)
const isSaving = computed<boolean>(() => status.value === 'saving')

watch(
    () => props.table.ai.formattingPreviewRules.value.length,
    (len) => {
        if (status.value === 'preview' || status.value === 'saving') {
            lastSavedCount.value = len
        }
    },
    { immediate: true, flush: 'sync' },
)

watch(
    status,
    (nextStatus) => {
        if (nextStatus === 'saved' || nextStatus === 'preview') {
            isSavedDismissed.value = false
        } else if (nextStatus === 'idle') {
            isSavedDismissed.value = false
            lastSavedCount.value = 0
        }
    },
    { flush: 'sync' },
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

const isPreviewMode = computed<boolean>(
    () =>
        (status.value === 'preview' || status.value === 'saving') &&
        activeProposal.value !== null,
)

const isEphemeralOnlyMode = computed<boolean>(
    () => !isPreviewMode.value && ephemeralRules.value.length > 0,
)

const isRulesPreviewMode = computed<boolean>(
    () => isPreviewMode.value || isEphemeralOnlyMode.value,
)

const isTransientBanner = computed<boolean>(
    () =>
        isEphemeralOnlyMode.value ||
        (isPreviewMode.value && activeProposal.value?.transient === true),
)

const displayRules = computed<readonly ConditionalFormattingRule[]>(() =>
    isPreviewMode.value && activeProposal.value !== null
        ? activeProposal.value.proposed_rules
        : ephemeralRules.value,
)

const isSavedMode = computed<boolean>(
    () => !isEphemeralOnlyMode.value && status.value === 'saved' && !isSavedDismissed.value,
)

const isVisible = computed<boolean>(
    () =>
        props.table.ai.canFormatRules.value &&
        (isPreviewMode.value || isEphemeralOnlyMode.value || isSavedMode.value),
)

const allProposedExcluded = computed<boolean>(() => {
    const current = activeProposal.value
    if (!current || current.proposed_rules.length === 0) {
        return false
    }
    const excluded = props.table.ai.excludedFormattingRuleIds.value
    return current.proposed_rules.every((rule) => excluded.has(rule.id))
})

const effectiveSavedCount = computed<number>(
    () => lastSavedCount.value || props.table.formattingRules.value.length,
)

const liveAnnouncement = computed<string>(() => {
    if (props.table.ai.formattingError.value) {
        return props.table.ai.formattingError.value
    }
    if (isPreviewMode.value && activeProposal.value !== null) {
        return tf(
            'ai.formatting.preview_ready',
            ':count rule(s) ready to preview. :explanation',
            {
                count: activeProposal.value.proposed_rules.length,
                explanation: activeProposal.value.explanation,
            },
        )
    }
    if (isEphemeralOnlyMode.value) {
        return tf('ai.transient.preview_label', 'Preview highlights (not saved)')
    }
    if (isSavedMode.value) {
        return tf('ai.formatting.saved_notice', 'Saved :count AI formatting rules.', {
            count: effectiveSavedCount.value,
        })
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

function onEscape(): void {
    if (isSaving.value) {
        return
    }
    if (isPreviewMode.value) {
        props.table.ai.discardAiFormattingProposal()
        return
    }
    if (isEphemeralOnlyMode.value) {
        props.table.clearEphemeralFormattingRules()
        return
    }
    if (isSavedMode.value) {
        isSavedDismissed.value = true
    }
}

function onEditInModal(): void {
    if (isSaving.value) {
        return
    }
    const maxRules = props.table.schema.value.conditional_formatting?.max_rules ?? 20
    if (isPreviewMode.value && activeProposal.value !== null) {
        if (activeProposal.value.transient === true) {
            const excluded = props.table.ai.excludedFormattingRuleIds.value
            const included = activeProposal.value.proposed_rules.filter(
                (rule) => !excluded.has(rule.id),
            )
            const mergeMode =
                activeProposal.value.merge_mode ??
                props.table.schema.value.ai?.formatting_merge_mode ??
                'merge'
            props.table.setDraftFormattingRules(
                mergeFormattingRulesForDraft({
                    existingRules: props.table.formattingRules.value,
                    incomingRules: included,
                    mergeMode,
                    maxRules,
                }),
            )
        }
    } else if (isEphemeralOnlyMode.value) {
        const mergeMode = props.table.schema.value.ai?.formatting_merge_mode ?? 'merge'
        props.table.setDraftFormattingRules(
            mergeFormattingRulesForDraft({
                existingRules: props.table.formattingRules.value,
                incomingRules: ephemeralRules.value,
                mergeMode,
                maxRules,
            }),
        )
    }
    emit('edit-in-modal')
}

function onSaveAction(): void {
    if (isPreviewMode.value) {
        void props.table.ai.saveAiFormattingProposal()
        return
    }
    void props.table.ai.promoteTransientFormattingRules()
}

function onDiscardAction(): void {
    if (isPreviewMode.value) {
        props.table.ai.discardAiFormattingProposal()
        return
    }
    props.table.clearEphemeralFormattingRules()
}
</script>

<template>
    <div
        v-if="isVisible"
        role="region"
        :aria-label="tf('ai.formatting.preview_title', 'AI Conditional Formatting Preview')"
        data-tabula-ai-formatting-preview
        data-tabula-no-print
        class="border-b border-tabula-border bg-tabula-surface-subtle/70 px-4 py-3 text-start text-tabula-text sm:px-5"
        :class="props.ui?.aiFormattingBanner"
        @keydown.escape.prevent.stop="onEscape"
    >
        <p class="sr-only" role="status" aria-live="polite">
            {{ liveAnnouncement }}
        </p>

        <div v-if="isRulesPreviewMode" class="space-y-2.5">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div class="flex min-w-0 items-start gap-2">
                    <component
                        :is="sparklesIcon"
                        aria-hidden="true"
                        class="mt-0.5 h-4 w-4 shrink-0 text-tabula-accent"
                    />
                    <div class="min-w-0">
                        <p
                            class="text-xs font-semibold text-tabula-text"
                            :data-tabula-ai-formatting-transient="
                                isTransientBanner ? 'true' : undefined
                            "
                        >
                            {{
                                isTransientBanner
                                    ? tf('ai.transient.preview_label', 'Preview highlights (not saved)')
                                    : tf(
                                          'ai.formatting.preview_title',
                                          'Previewing AI formatting rules (unsaved)',
                                      )
                            }}
                        </p>
                        <p
                            v-if="isPreviewMode && activeProposal !== null"
                            class="mt-0.5 text-xs text-tabula-muted"
                        >
                            {{ activeProposal.explanation }}
                        </p>
                    </div>
                </div>
                <span
                    v-if="isPreviewMode && activeProposal !== null"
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
                v-if="props.table.ai.formattingError.value"
                role="alert"
                data-tabula-ai-formatting-error
                class="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-tabula-danger dark:border-rose-800/70 dark:bg-rose-950/40"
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
                v-if="displayRules.length > 0"
                class="flex flex-wrap items-center gap-1.5"
            >
                <component
                    :is="isPreviewMode ? 'button' : 'span'"
                    v-for="rule in displayRules"
                    :key="rule.id"
                    :type="isPreviewMode ? 'button' : undefined"
                    :data-tabula-ai-formatting-rule-chip="rule.id"
                    :aria-pressed="isPreviewMode ? !isRuleExcluded(rule.id) : undefined"
                    class="inline-flex min-h-7 items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-xs ring-1 ring-inset"
                    :class="[
                        isPreviewMode
                            ? 'transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent'
                            : '',
                        isPreviewMode && isRuleExcluded(rule.id)
                            ? 'border-tabula-border bg-tabula-surface text-tabula-muted line-through opacity-65 ring-transparent'
                            : [resolveFormattingBadgeClasses(rule.style), 'border-transparent'],
                    ]"
                    @click="isPreviewMode ? props.table.ai.toggleProposedFormattingRule(rule.id) : undefined"
                >
                    <span
                        aria-hidden="true"
                        class="h-2 w-2 shrink-0 rounded-full"
                        :class="resolveFormattingDotClasses(rule.style)"
                    />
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
                </component>
            </div>

            <div
                v-if="
                    isPreviewMode &&
                    activeProposal !== null &&
                    (activeProposal.dropped_rules.length > 0 ||
                        activeProposal.ambiguities.length > 0)
                "
                data-tabula-ai-formatting-dropped-warning
                class="space-y-1 rounded-md border border-amber-300 bg-amber-50/80 px-3 py-2 text-xs text-amber-900 dark:border-amber-700/70 dark:bg-amber-950/40 dark:text-amber-200"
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

            <div class="flex flex-wrap items-center gap-2">
                <button
                    type="button"
                    data-tabula-ai-formatting-save
                    :disabled="isSaving || (isPreviewMode && allProposedExcluded)"
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md bg-tabula-accent px-3 py-1.5 text-xs font-medium text-white hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onSaveAction"
                >
                    <component :is="checkIcon" aria-hidden="true" class="h-3.5 w-3.5" />
                    <span>{{ tf('ai.formatting.save_rules', 'Save Rules') }}</span>
                </button>
                <button
                    type="button"
                    data-tabula-ai-formatting-edit
                    :disabled="isSaving"
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onEditInModal"
                >
                    <component :is="slidersIcon" aria-hidden="true" class="h-3.5 w-3.5 text-tabula-muted" />
                    <span>{{ tf('ai.formatting.edit_in_builder', 'Edit in Rule Builder') }}</span>
                </button>
                <button
                    type="button"
                    data-tabula-ai-formatting-discard
                    :disabled="isSaving"
                    class="inline-flex min-h-9 items-center rounded-md px-2.5 py-1.5 text-xs font-medium text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onDiscardAction"
                >
                    {{ tf('ai.formatting.discard', 'Discard') }}
                </button>
            </div>
        </div>

        <div v-else-if="isSavedMode" class="space-y-2">
            <div
                v-if="props.table.ai.formattingError.value"
                role="alert"
                data-tabula-ai-formatting-error
                class="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-tabula-danger dark:border-rose-800/70 dark:bg-rose-950/40"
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

            <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="flex min-w-0 flex-1 items-center gap-2 text-xs">
                    <component :is="checkIcon" aria-hidden="true" class="h-4 w-4 shrink-0 text-emerald-600 dark:text-emerald-400" />
                    <span class="font-medium text-tabula-text">
                        {{
                            tf('ai.formatting.saved_notice', 'Saved :count AI formatting rules.', {
                                count: effectiveSavedCount,
                            })
                        }}
                    </span>
                    <span
                        v-if="props.table.ai.lastFormattingExplanation.value"
                        class="truncate text-tabula-muted"
                    >
                        {{ props.table.ai.lastFormattingExplanation.value }}
                    </span>
                </div>
                <div class="flex items-center gap-1.5">
                    <button
                        v-if="props.table.ai.previousFormattingRulesSnapshot.value !== null"
                        type="button"
                        data-tabula-ai-formatting-undo
                        class="inline-flex min-h-9 shrink-0 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="void props.table.ai.undoLastAiFormatting()"
                    >
                        <component :is="undoIcon" aria-hidden="true" class="h-3.5 w-3.5 text-tabula-muted" />
                        <span>{{ tf('ai.formatting.undo', 'Undo') }}</span>
                    </button>
                    <button
                        type="button"
                        data-tabula-ai-formatting-dismiss
                        :aria-label="tf('actions.close', 'Close')"
                        class="inline-flex min-h-9 min-w-9 items-center justify-center rounded-md text-tabula-muted hover:bg-tabula-surface hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="isSavedDismissed = true"
                    >
                        <component :is="closeIcon" aria-hidden="true" class="h-4 w-4" />
                    </button>
                </div>
            </div>
        </div>
    </div>
</template>

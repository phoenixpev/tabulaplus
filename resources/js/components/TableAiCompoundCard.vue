<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, nextTick, shallowRef, useTemplateRef, watch } from 'vue'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import { mergeFormattingRulesForDraft } from '../utils/formattingRules'
import { resolveFormattingBadgeClasses, resolveFormattingDotClasses } from '../utils/styles'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type {
    AiCompoundSectionKey,
    AiCompoundSkipReason,
    ConditionalFormattingRule,
} from '../types/wire'

const SECTION_ORDER: readonly AiCompoundSectionKey[] = ['query', 'formatting', 'saved_view']

const SKIPPED_SECTION_FALLBACKS: Record<AiCompoundSectionKey, string> = {
    query: 'Query',
    formatting: 'Formatting',
    saved_view: 'Saved view',
}

const SKIPPED_REASON_FALLBACKS: Record<AiCompoundSkipReason, string> = {
    not_enabled: 'not enabled',
    not_authorized: 'not authorized',
    empty: 'no applicable changes',
    driver_unavailable: 'AI driver unavailable',
    validation_failed: 'validation failed',
    capacity_exceeded: 'capacity exceeded',
}

const props = defineProps<{
    table: UseServerTableReturn<TCells>
    ui?: DataTableUiClasses | undefined
}>()

const emit = defineEmits<{
    'open-saved-view': []
    'edit-formatting-in-modal': []
}>()

const plugin = useTabulaContext()
const sparklesIcon = computed(() => resolveIcon('sparkles', plugin.icons))
const checkIcon = computed(() => resolveIcon('check', plugin.icons))
const alertIcon = computed(() => resolveIcon('alertCircle', plugin.icons))
const undoIcon = computed(() => resolveIcon('arrowUturnLeft', plugin.icons))
const closeIcon = computed(() => resolveIcon('x', plugin.icons))
const slidersIcon = computed(() => resolveIcon('sliders', plugin.icons))

const cardRef = useTemplateRef<HTMLElement>('cardEl')
const isApplying = shallowRef(false)
const actionAnnouncement = shallowRef('')
let lastExternalFocus: HTMLElement | null = null

const proposal = computed(() => props.table.ai.compoundProposal.value)
const status = computed(() => props.table.ai.compoundStatus.value)
const error = computed(() => props.table.ai.compoundError.value)
const included = computed(() => props.table.ai.compoundSectionIncluded.value)
const isSavingFormatting = computed(() => props.table.ai.formattingStatus.value === 'saving')

const visibleSections = computed<AiCompoundSectionKey[]>(() => {
    const current = proposal.value
    if (!current) {
        return []
    }
    return SECTION_ORDER.filter((key) => current.sections[key] !== null)
})

const hasSelectedSection = computed<boolean>(() =>
    visibleSections.value.some((key) => included.value[key]),
)

const canUndo = computed<boolean>(() => props.table.ai.canUndoLastAiQuery.value)

const isVisible = computed<boolean>(
    () =>
        status.value === 'loading' ||
        (status.value === 'error' && error.value !== null) ||
        proposal.value !== null,
)

watch(
    isVisible,
    (nextVisible, prevVisible) => {
        if (nextVisible && !prevVisible && typeof document !== 'undefined') {
            const active = document.activeElement
            lastExternalFocus =
                active instanceof HTMLElement &&
                active !== document.body &&
                !cardRef.value?.contains(active)
                    ? active
                    : null
        }
    },
    { immediate: true, flush: 'sync' },
)

const liveAnnouncement = computed<string>(() => {
    if (status.value === 'loading') {
        return tf('ai.loading_query', 'Translating request...')
    }
    if (status.value === 'error' && error.value) {
        return ''
    }
    if (actionAnnouncement.value !== '') {
        return actionAnnouncement.value
    }
    if (proposal.value !== null) {
        return proposal.value.explanation
    }
    return ''
})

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

function getRuleMatchCount(rule: ConditionalFormattingRule): number | null {
    return props.table.countFormattingRuleMatches(rule)
}

async function onApply(): Promise<void> {
    if (!hasSelectedSection.value || isApplying.value || proposal.value === null) {
        return
    }
    const willStageSavedView =
        included.value.saved_view && proposal.value.sections.saved_view !== null
    isApplying.value = true
    try {
        await props.table.ai.applyAiCompoundProposal()
        actionAnnouncement.value = tf('ai.applied_notice', 'Applied from AI query')
        if (willStageSavedView && props.table.ai.lastAppliedCompound.value?.stagedSavedView) {
            emit('open-saved-view')
        }
    } finally {
        isApplying.value = false
    }
}

function onUndo(): void {
    if (!canUndo.value) {
        return
    }
    props.table.ai.undoLastAiQuery()
    actionAnnouncement.value = tf('ai.undone_notice', 'Changes reverted')
}

function restoreFocusOnDismiss(): void {
    const target =
        lastExternalFocus &&
        lastExternalFocus.isConnected &&
        lastExternalFocus !== document.body &&
        !cardRef.value?.contains(lastExternalFocus)
            ? lastExternalFocus
            : cardRef.value?.parentElement?.querySelector<HTMLElement>(
                  '[data-tabula-ai-prompt-input]',
              ) ?? null
    lastExternalFocus = null
    if (target && typeof target.focus === 'function') {
        void nextTick(() => {
            target.focus()
        })
    }
}

function onDiscard(): void {
    if (isApplying.value) {
        return
    }
    actionAnnouncement.value = ''
    props.table.ai.discardAiCompoundProposal()
    restoreFocusOnDismiss()
}

async function onSaveFormatting(): Promise<void> {
    const saved = await props.table.ai.saveCompoundFormattingSection()
    if (saved) {
        actionAnnouncement.value = tf(
            'ai.formatting.saved_notice',
            'Saved :count AI formatting rules.',
            {
                count: props.table.formattingRules.value.length,
            },
        )
    }
}

function onReviewSavedView(): void {
    const section = proposal.value?.sections.saved_view
    if (!section) {
        return
    }
    props.table.ai.stageCompoundSavedViewSection(section)
    emit('open-saved-view')
}

function onEditFormattingInModal(): void {
    if (isSavingFormatting.value) {
        return
    }
    const section = proposal.value?.sections.formatting
    if (section && props.table.ai.canFormatRules.value) {
        const mergeMode =
            section.merge_mode ??
            props.table.schema.value.ai?.formatting_merge_mode ??
            'merge'
        const maxRules = props.table.schema.value.conditional_formatting?.max_rules ?? 20
        props.table.setDraftFormattingRules(
            mergeFormattingRulesForDraft({
                existingRules: props.table.formattingRules.value,
                incomingRules: section.proposed_rules,
                mergeMode,
                maxRules,
            }),
        )
    }
    emit('edit-formatting-in-modal')
}

function formatSkippedSectionKey(key: AiCompoundSectionKey): string {
    return SKIPPED_SECTION_FALLBACKS[key] ?? String(key).replace(/_/g, ' ')
}

function formatSkippedSectionReason(reason: AiCompoundSkipReason): string {
    return SKIPPED_REASON_FALLBACKS[reason] ?? String(reason).replace(/_/g, ' ')
}

function formatSavedViewOperation(operation: 'create' | 'update', converted: boolean): string {
    if (converted) {
        return tf('ai.saved_view_save_copy', 'Save as Personal Copy')
    }
    if (operation === 'update') {
        return tf('ai.saved_view_update', 'Update View')
    }
    return tf('ai.saved_view_save', 'Save View')
}
</script>

<template>
    <p class="sr-only" role="status" aria-live="polite">
        {{ liveAnnouncement }}
    </p>

    <div
        v-if="isVisible"
        ref="cardEl"
        role="region"
        :aria-label="tf('ai.compound.explanation_fallback', 'Prepared compound table changes.')"
        data-tabula-ai-compound
        data-tabula-no-print
        class="border-b border-tabula-border bg-tabula-surface-subtle/70 px-4 py-3 text-start text-tabula-text sm:px-5"
        :class="props.ui?.aiCompoundCard"
        @keydown.escape.prevent.stop="onDiscard"
    >

        <div
            v-if="status === 'loading'"
            role="status"
            aria-busy="true"
            :aria-label="tf('ai.loading_query', 'Translating request...')"
            data-tabula-ai-compound-loading
            class="space-y-2 rounded-tabula border border-tabula-border bg-tabula-surface p-3"
        >
            <div class="h-4 w-2/3 animate-pulse motion-reduce:animate-none rounded bg-tabula-surface-subtle" />
            <div class="h-3 w-1/2 animate-pulse motion-reduce:animate-none rounded bg-tabula-surface-subtle" />
        </div>

        <div
            v-else-if="status === 'error' && error !== null"
            role="alert"
            data-tabula-ai-compound-error
            class="flex items-start justify-between gap-2 rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-tabula-danger dark:border-rose-800/70 dark:bg-rose-950/40"
        >
            <p class="min-w-0 flex-1 font-medium">{{ error }}</p>
            <button
                type="button"
                data-tabula-ai-compound-discard
                :aria-label="tf('ai.dismiss', 'Dismiss')"
                class="inline-flex min-h-7 min-w-7 shrink-0 items-center justify-center rounded text-tabula-danger/80 hover:text-tabula-danger focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="onDiscard"
            >
                <component :is="closeIcon" aria-hidden="true" class="h-3.5 w-3.5" />
            </button>
        </div>

        <div
            v-else-if="proposal !== null"
            class="space-y-3 rounded-tabula border border-tabula-border bg-tabula-surface p-3 shadow-2xs"
        >
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div class="flex min-w-0 flex-1 items-start gap-2">
                    <component
                        :is="sparklesIcon"
                        aria-hidden="true"
                        class="mt-0.5 h-4 w-4 shrink-0 text-tabula-accent"
                    />
                    <p
                        data-tabula-ai-compound-explanation
                        class="min-w-0 text-xs font-medium text-tabula-text"
                    >
                        <bdi dir="auto">{{ proposal.explanation }}</bdi>
                    </p>
                </div>
                <div class="flex shrink-0 items-center gap-1.5">
                    <span
                        data-tabula-ai-compound-confidence
                        class="inline-flex items-center rounded-full bg-tabula-accent/15 px-2 py-0.5 text-[11px] font-medium text-tabula-accent"
                    >
                        {{
                            tf('ai.confidence', ':percent% confidence', {
                                percent: Math.round(proposal.confidence * 100),
                            })
                        }}
                    </span>
                    <button
                        type="button"
                        :disabled="isApplying"
                        :aria-label="tf('ai.dismiss', 'Dismiss')"
                        class="inline-flex min-h-7 min-w-7 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="onDiscard"
                    >
                        <component :is="closeIcon" aria-hidden="true" class="h-3.5 w-3.5" />
                    </button>
                </div>
            </div>

            <div
                v-if="
                    proposal.warnings.length > 0 ||
                    proposal.dropped_fields.length > 0 ||
                    proposal.skipped_sections.length > 0
                "
                data-tabula-ai-compound-warnings
                class="space-y-1 rounded-md border border-amber-300 bg-amber-50/80 px-3 py-2 text-xs text-amber-900 dark:border-amber-700/70 dark:bg-amber-950/40 dark:text-amber-200"
            >
                <p
                    v-if="proposal.dropped_fields.length > 0"
                    class="flex items-start gap-1.5 font-medium"
                >
                    <component :is="alertIcon" aria-hidden="true" class="mt-0.5 h-3.5 w-3.5 shrink-0" />
                    <span>
                        {{
                            tf('ai.dropped_fields_notice', 'Some fields could not be applied: :fields', {
                                fields: proposal.dropped_fields.join(', '),
                            })
                        }}
                    </span>
                </p>
                <ul v-if="proposal.skipped_sections.length > 0" class="list-disc space-y-0.5 ps-5">
                    <li v-for="skipped in proposal.skipped_sections" :key="skipped.key">
                        {{
                            tf('ai.compound.skipped_section_notice', 'Skipped :section (:reason).', {
                                section: formatSkippedSectionKey(skipped.key),
                                reason: formatSkippedSectionReason(skipped.reason),
                            })
                        }}
                    </li>
                </ul>
                <ul v-if="proposal.warnings.length > 0" class="list-disc space-y-0.5 ps-5">
                    <li v-for="(warning, idx) in proposal.warnings" :key="idx">
                        {{ warning }}
                    </li>
                </ul>
            </div>

            <div
                role="group"
                :aria-label="tf('ai.compound.apply_selected', 'Apply selected')"
                class="space-y-2"
            >
                <div
                    v-for="sectionKey in visibleSections"
                    :key="sectionKey"
                    :data-tabula-ai-compound-section="sectionKey"
                    class="flex flex-wrap items-start justify-between gap-2 rounded-md border border-tabula-border bg-tabula-surface-subtle/50 px-3 py-2 text-xs"
                >
                    <div class="min-w-0 flex-1 space-y-1.5">
                        <label class="inline-flex min-h-6 cursor-pointer items-center gap-2 font-medium text-tabula-text">
                            <input
                                type="checkbox"
                                :data-tabula-ai-compound-checkbox="sectionKey"
                                :checked="included[sectionKey]"
                                class="h-4 w-4 rounded border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @change="props.table.ai.toggleCompoundSection(sectionKey)"
                            />
                            <span v-if="sectionKey === 'query'">
                                {{ tf('ai.compound.section_query', 'Apply filters & sorting') }}
                            </span>
                            <span v-else-if="sectionKey === 'formatting'">
                                {{
                                    proposal.sections.formatting?.transient
                                        ? tf('ai.transient.preview_label', 'Preview highlights (not saved)')
                                        : tf('ai.compound.section_formatting', 'Preview formatting rules')
                                }}
                            </span>
                            <span v-else>
                                {{ tf('ai.compound.section_saved_view', 'Prepare saved view') }}
                            </span>
                        </label>

                        <div
                            v-if="sectionKey === 'query' && proposal.sections.query !== null"
                            class="flex flex-wrap items-center gap-1.5 ps-6 text-[11px] text-tabula-muted"
                        >
                            <span class="tabular-nums">
                                {{
                                    proposal.sections.query.applied_chips.length === 1
                                        ? tf('ai.compound.changes_single', '1 change')
                                        : tf('ai.compound.changes_plural', ':count changes', {
                                              count: proposal.sections.query.applied_chips.length,
                                          })
                                }}
                            </span>
                            <span
                                v-for="chip in proposal.sections.query.applied_chips.slice(0, 3)"
                                :key="`${chip.type}:${chip.key}`"
                                class="inline-flex items-center gap-1 rounded-full border border-tabula-border bg-tabula-surface px-2 py-0.5 text-[11px] text-tabula-text"
                            >
                                <span class="text-tabula-muted">{{ chip.label }}:</span>
                                <span>{{ chip.value_label }}</span>
                            </span>
                        </div>

                        <div
                            v-else-if="
                                sectionKey === 'formatting' && proposal.sections.formatting !== null
                            "
                            class="flex flex-wrap items-center gap-1.5 ps-6"
                        >
                            <span
                                v-for="rule in proposal.sections.formatting.proposed_rules"
                                :key="rule.id"
                                class="inline-flex items-center gap-1.5 rounded-full border border-transparent px-2.5 py-0.5 text-[11px] ring-1 ring-inset"
                                :class="resolveFormattingBadgeClasses(rule.style)"
                            >
                                <span
                                    aria-hidden="true"
                                    class="h-2 w-2 shrink-0 rounded-full"
                                    :class="resolveFormattingDotClasses(rule.style)"
                                />
                                <span class="font-medium">{{ rule.name }}</span>
                                <span
                                    v-if="getRuleMatchCount(rule) !== null"
                                    class="rounded bg-tabula-surface/80 px-1 text-[10px] tabular-nums"
                                >
                                    <span aria-hidden="true">{{ getRuleMatchCount(rule) }}</span>
                                    <span class="sr-only">
                                        {{
                                            tf('ai.formatting.matches_count', 'Matches :count of :total rows', {
                                                count: getRuleMatchCount(rule) ?? 0,
                                                total: props.table.rows.value.length,
                                            })
                                        }}
                                    </span>
                                </span>
                            </span>
                        </div>

                        <div
                            v-else-if="
                                sectionKey === 'saved_view' && proposal.sections.saved_view !== null
                            "
                            class="flex flex-wrap items-center gap-2 ps-6 text-[11px] text-tabula-muted"
                        >
                            <span class="font-medium text-tabula-text">
                                {{ proposal.sections.saved_view.name }}
                            </span>
                            <span>
                                ({{
                                    formatSavedViewOperation(
                                        proposal.sections.saved_view.operation,
                                        proposal.sections.saved_view.converted_from_update,
                                    )
                                }})
                            </span>
                        </div>
                    </div>

                    <div
                        v-if="sectionKey === 'formatting' && proposal.sections.formatting !== null"
                        class="flex shrink-0 flex-wrap items-center gap-1.5"
                    >
                        <button
                            type="button"
                            data-tabula-ai-compound-save-formatting
                            :disabled="isSavingFormatting || !props.table.ai.canFormatRules.value"
                            class="inline-flex min-h-7 items-center gap-1 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-[11px] font-medium text-tabula-text hover:bg-tabula-surface-subtle disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click="void onSaveFormatting()"
                        >
                            <component :is="checkIcon" aria-hidden="true" class="h-3 w-3 text-tabula-accent" />
                            <span>{{ tf('ai.formatting.save_rule', 'Save Rule') }}</span>
                        </button>
                        <button
                            type="button"
                            data-tabula-ai-compound-edit-formatting
                            :disabled="isSavingFormatting"
                            class="inline-flex min-h-7 items-center gap-1 rounded-md border border-tabula-border bg-tabula-surface px-2 py-1 text-[11px] font-medium text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click="onEditFormattingInModal"
                        >
                            <component :is="slidersIcon" aria-hidden="true" class="h-3 w-3" />
                            <span>{{ tf('ai.formatting.edit_in_builder', 'Edit in Rule Builder') }}</span>
                        </button>
                    </div>

                    <div
                        v-else-if="sectionKey === 'saved_view' && proposal.sections.saved_view !== null"
                        class="flex shrink-0 items-center"
                    >
                        <button
                            type="button"
                            data-tabula-ai-compound-review-saved-view
                            class="inline-flex min-h-7 items-center gap-1 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-[11px] font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click="onReviewSavedView"
                        >
                            <span>{{ tf('ai.compound.review_and_save', 'Review & save') }}</span>
                        </button>
                    </div>
                </div>
            </div>

            <div class="flex flex-wrap items-center gap-2 pt-1">
                <button
                    type="button"
                    data-tabula-ai-compound-apply
                    :disabled="!hasSelectedSection || isApplying"
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md bg-tabula-accent px-3 py-1.5 text-xs font-medium text-white hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="void onApply()"
                >
                    <component :is="checkIcon" aria-hidden="true" class="h-3.5 w-3.5" />
                    <span>{{ tf('ai.compound.apply_selected', 'Apply selected') }}</span>
                </button>
                <button
                    type="button"
                    data-tabula-ai-compound-undo
                    :disabled="!canUndo"
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onUndo"
                >
                    <component :is="undoIcon" aria-hidden="true" class="h-3.5 w-3.5 text-tabula-muted" />
                    <span>{{ tf('ai.undo', 'Undo') }}</span>
                </button>
                <button
                    type="button"
                    data-tabula-ai-compound-discard
                    :disabled="isApplying"
                    class="inline-flex min-h-9 items-center rounded-md px-2.5 py-1.5 text-xs font-medium text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onDiscard"
                >
                    {{ tf('ai.compound.discard', 'Discard') }}
                </button>
            </div>
        </div>
    </div>
</template>

<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, shallowRef } from 'vue'
import { formatNumber, translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import {
    formatTriageAmount,
    formatTriageCurrencyTotals,
    formatTriageHours,
    resolveTriageCalloutClasses,
    resolveTriageChipClasses,
} from '../utils/aiApprovalTriage'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type {
    AiApprovalCurrencyTotal,
    AiApprovalFilterChip,
    AiApprovalPriorityCallout,
    AiApprovalReviewHandoff,
} from '../types/wire'

const props = defineProps<{
    table: UseServerTableReturn<TCells>
    ui?: DataTableUiClasses | undefined
}>()

const emit = defineEmits<{
    'applied-chip': [chip: AiApprovalFilterChip]
    'handoff-completed': [handoff: AiApprovalReviewHandoff]
}>()

const plugin = useTabulaContext()
const lockIcon = computed(() => resolveIcon('lock', plugin.icons))
const refreshIcon = computed(() => resolveIcon('refresh', plugin.icons))
const alertIcon = computed(() => resolveIcon('alertCircle', plugin.icons))
const infoIcon = computed(() => resolveIcon('info', plugin.icons))
const sparklesIcon = computed(() => resolveIcon('sparkles', plugin.icons))
const checkIcon = computed(() => resolveIcon('check', plugin.icons))
const undoIcon = computed(() => resolveIcon('arrowUturnLeft', plugin.icons))
const clockIcon = computed(() => resolveIcon('clock', plugin.icons))

const focusPrompt = shallowRef('')
const chipAppliedMessage = shallowRef('')
const isHandingOff = shallowRef(false)

const schema = computed(() => props.table.schema.value)
const locale = computed(() => schema.value.locale || 'en')
const maxPromptLength = computed(() => schema.value.ai?.max_prompt_length ?? 500)
const triage = computed(() => props.table.ai.triage.value)
const isLoading = computed(() => props.table.ai.triageStatus.value === 'loading')

const chipById = computed<ReadonlyMap<string, AiApprovalFilterChip>>(() => {
    const map = new Map<string, AiApprovalFilterChip>()
    for (const chip of triage.value?.filter_chips ?? []) {
        map.set(chip.id, chip)
    }
    return map
})

const formattedCurrencyTotals = computed<string>(() =>
    formatTriageCurrencyTotals(
        triage.value?.metrics.amount_totals_by_currency ?? [],
        locale.value,
    ),
)

const canUndoTriageChip = computed<boolean>(
    () =>
        props.table.ai.lastAppliedTriageChipId.value !== null &&
        props.table.ai.previousStateSnapshot.value !== null,
)

function resolveCalloutChip(chipId: string | null | undefined): AiApprovalFilterChip | null {
    if (!chipId) {
        return null
    }
    return chipById.value.get(chipId) ?? null
}

function severityLabel(severity: AiApprovalPriorityCallout['severity']): string {
    if (severity === 'critical') {
        return translate(schema.value, plugin.t, 'ai.triage_severity_critical')
    }
    if (severity === 'warning') {
        return translate(schema.value, plugin.t, 'ai.triage_severity_warning')
    }
    return translate(schema.value, plugin.t, 'ai.triage_severity_info')
}

function formatCount(value: number): string {
    return formatNumber(value, { locale: locale.value, decimals: 0 })
}

function formatAmount(amount: number, currency: string): string {
    return formatTriageAmount(amount, currency, locale.value)
}

function formatStageCurrencies(totals: readonly AiApprovalCurrencyTotal[]): string {
    return formatTriageCurrencyTotals(totals, locale.value)
}

function onFocusInput(event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLInputElement)) {
        return
    }
    const maxLen = maxPromptLength.value
    const nextValue = maxLen > 0 && target.value.length > maxLen
        ? target.value.slice(0, maxLen)
        : target.value
    if (nextValue !== target.value) {
        target.value = nextValue
    }
    focusPrompt.value = nextValue
}

function onRefreshSubmit(): void {
    if (isLoading.value) {
        return
    }
    void props.table.ai.requestApprovalTriage(focusPrompt.value, { forceRefresh: true })
}

function onApplyChip(chip: AiApprovalFilterChip): void {
    props.table.ai.applyApprovalTriageChip(chip)
    chipAppliedMessage.value = translate(
        schema.value,
        plugin.t,
        'ai.triage_chip_applied_notice',
        { label: chip.label },
    )
    emit('applied-chip', chip)
}

function onUndoChip(): void {
    props.table.ai.undoLastAiQuery()
    chipAppliedMessage.value = ''
}

async function onHandoff(handoff: AiApprovalReviewHandoff): Promise<void> {
    if (isHandingOff.value) {
        return
    }
    isHandingOff.value = true
    try {
        await props.table.ai.handoffApprovalTriageToBulkReview(handoff)
        if (props.table.ai.triageError.value === null) {
            emit('handoff-completed', handoff)
        }
    } finally {
        isHandingOff.value = false
    }
}
</script>

<template>
    <div
        data-tabula-ai-triage-panel
        class="space-y-4 text-start text-tabula-text"
        :class="props.ui?.aiTriagePanel"
    >
        <div class="rounded-md border border-tabula-border bg-tabula-surface-subtle/60 px-3 py-2">
            <span
                data-tabula-ai-triage-privacy-badge
                class="inline-flex items-center gap-1.5 text-[11px] font-medium text-tabula-muted"
            >
                <component :is="lockIcon" class="h-3.5 w-3.5 shrink-0 text-tabula-accent" />
                <span>{{ translate(schema, plugin.t, 'ai.triage_privacy_badge') }}</span>
            </span>
        </div>

        <form class="flex items-center gap-2" @submit.prevent="onRefreshSubmit">
            <input
                type="text"
                data-tabula-ai-triage-focus-input
                :value="focusPrompt"
                :maxlength="maxPromptLength"
                :placeholder="translate(schema, plugin.t, 'ai.triage_focus_placeholder')"
                :aria-label="translate(schema, plugin.t, 'ai.triage_focus_placeholder')"
                class="min-h-9 flex-1 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs text-tabula-text placeholder:text-tabula-muted focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @input="onFocusInput"
            />
            <button
                type="submit"
                data-tabula-ai-triage-refresh
                :disabled="isLoading"
                class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
            >
                <component
                    :is="refreshIcon"
                    class="h-3.5 w-3.5 text-tabula-muted"
                    :class="isLoading ? 'animate-spin motion-reduce:animate-none' : ''"
                />
                <span>{{ translate(schema, plugin.t, 'ai.triage_refresh') }}</span>
            </button>
        </form>

        <p
            v-if="isLoading"
            role="status"
            aria-live="polite"
            data-tabula-ai-triage-loading
            class="text-xs text-tabula-muted"
        >
            {{ translate(schema, plugin.t, 'ai.triage_loading') }}
        </p>

        <div
            v-if="chipAppliedMessage !== '' && canUndoTriageChip"
            role="status"
            aria-live="polite"
            data-tabula-ai-triage-chip-applied
            class="flex flex-wrap items-center justify-between gap-2 rounded-md border border-tabula-border bg-tabula-surface-subtle/60 px-3 py-2 text-xs"
        >
            <span class="font-medium text-tabula-text">{{ chipAppliedMessage }}</span>
            <button
                type="button"
                data-tabula-ai-triage-undo
                class="inline-flex min-h-9 items-center gap-1 rounded border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="onUndoChip"
            >
                <component :is="undoIcon" class="h-3.5 w-3.5 text-tabula-muted" />
                <span>{{ translate(schema, plugin.t, 'ai.undo') }}</span>
            </button>
        </div>

        <div
            v-if="props.table.ai.triageError.value"
            role="alert"
            data-tabula-ai-triage-error
            class="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-tabula-danger dark:border-rose-800/70 dark:bg-rose-950/40"
        >
            <p class="font-medium">
                {{ props.table.ai.triageError.value }}
            </p>
            <p
                v-if="props.table.ai.triageErrorDetail.value"
                data-tabula-ai-triage-error-detail
                class="mt-1 break-words font-mono text-[11px] opacity-90"
            >
                {{ props.table.ai.triageErrorDetail.value }}
            </p>
        </div>

        <div v-if="triage !== null" class="space-y-4">
            <div data-tabula-ai-triage-metrics class="space-y-2.5">
                <div class="grid grid-cols-2 gap-2">
                    <div
                        data-tabula-ai-triage-metric="pending_my_approval"
                        class="rounded-md border border-tabula-border bg-tabula-surface-subtle/50 p-2.5"
                    >
                        <p class="text-[11px] font-medium text-tabula-muted">
                            {{ translate(schema, plugin.t, 'ai.triage_waiting_on_me') }}
                        </p>
                        <p class="mt-0.5 text-lg font-semibold tabular-nums text-tabula-text">
                            {{ formatCount(triage.metrics.pending_my_approval) }}
                        </p>
                    </div>

                    <div
                        data-tabula-ai-triage-metric="overdue_sla_count"
                        class="rounded-md border p-2.5"
                        :class="
                            triage.metrics.overdue_sla_count > 0
                                ? 'border-rose-300 bg-rose-50/70 text-rose-900 dark:border-rose-700/70 dark:bg-rose-950/30 dark:text-rose-200'
                                : 'border-tabula-border bg-tabula-surface-subtle/50 text-tabula-text'
                        "
                    >
                        <p class="text-[11px] font-medium opacity-85">
                            {{ translate(schema, plugin.t, 'ai.triage_overdue_sla') }}
                        </p>
                        <p class="mt-0.5 text-lg font-semibold tabular-nums">
                            {{ formatCount(triage.metrics.overdue_sla_count) }}
                        </p>
                    </div>

                    <div
                        data-tabula-ai-triage-metric="blocked_by_maker_checker_count"
                        class="rounded-md border border-tabula-border bg-tabula-surface-subtle/50 p-2.5"
                    >
                        <p class="text-[11px] font-medium text-tabula-muted">
                            {{ translate(schema, plugin.t, 'ai.triage_maker_blocked') }}
                        </p>
                        <p class="mt-0.5 text-lg font-semibold tabular-nums text-tabula-text">
                            {{ formatCount(triage.metrics.blocked_by_maker_checker_count) }}
                        </p>
                    </div>

                    <div
                        data-tabula-ai-triage-metric="already_voted_by_actor_count"
                        class="rounded-md border border-tabula-border bg-tabula-surface-subtle/50 p-2.5"
                    >
                        <p class="text-[11px] font-medium text-tabula-muted">
                            {{ translate(schema, plugin.t, 'ai.triage_already_voted') }}
                        </p>
                        <p class="mt-0.5 text-lg font-semibold tabular-nums text-tabula-text">
                            {{ formatCount(triage.metrics.already_voted_by_actor_count) }}
                        </p>
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-1.5 text-[11px]">
                    <span
                        v-if="triage.metrics.due_soon_sla_count > 0"
                        class="inline-flex items-center gap-1 rounded-full border border-amber-300 bg-amber-50/70 px-2 py-0.5 font-medium text-amber-900 dark:border-amber-700/70 dark:bg-amber-950/30 dark:text-amber-200"
                    >
                        <component :is="clockIcon" class="h-3 w-3" />
                        <span>
                            {{
                                translate(schema, plugin.t, 'ai.triage_due_soon_sla', {
                                    hours: triage.metrics.due_soon_window_hours,
                                })
                            }}: {{ formatCount(triage.metrics.due_soon_sla_count) }}
                        </span>
                    </span>
                    <span
                        v-if="triage.metrics.delegated_actionable_count > 0"
                        class="inline-flex items-center rounded-full border border-tabula-border bg-tabula-surface px-2 py-0.5 font-medium text-tabula-text"
                    >
                        {{
                            translate(schema, plugin.t, 'ai.triage_delegated', {
                                count: triage.metrics.delegated_actionable_count,
                            })
                        }}
                    </span>
                    <span
                        v-if="triage.metrics.quorum_in_progress_count > 0"
                        class="inline-flex items-center rounded-full border border-tabula-border bg-tabula-surface px-2 py-0.5 font-medium text-tabula-text"
                    >
                        {{
                            translate(schema, plugin.t, 'ai.triage_quorum_in_progress', {
                                count: triage.metrics.quorum_in_progress_count,
                            })
                        }}
                    </span>
                    <span
                        v-if="triage.metrics.break_glass_eligible_count > 0"
                        class="inline-flex items-center rounded-full border border-tabula-border bg-tabula-surface px-2 py-0.5 font-medium text-tabula-muted"
                    >
                        {{
                            translate(schema, plugin.t, 'ai.triage_break_glass', {
                                count: triage.metrics.break_glass_eligible_count,
                            })
                        }}
                    </span>
                    <span
                        v-if="triage.metrics.max_overdue_hours !== null"
                        class="inline-flex items-center rounded-full border border-tabula-border bg-tabula-surface px-2 py-0.5 font-medium text-tabula-muted"
                    >
                        {{
                            translate(schema, plugin.t, 'ai.triage_max_overdue', {
                                hours: formatTriageHours(triage.metrics.max_overdue_hours),
                            })
                        }}
                    </span>
                    <span
                        v-if="triage.metrics.oldest_pending_hours !== null"
                        class="inline-flex items-center rounded-full border border-tabula-border bg-tabula-surface px-2 py-0.5 font-medium text-tabula-muted"
                    >
                        {{
                            translate(schema, plugin.t, 'ai.triage_oldest_pending', {
                                hours: formatTriageHours(triage.metrics.oldest_pending_hours),
                            })
                        }}
                    </span>
                </div>

                <div
                    v-if="triage.metrics.amount_totals_by_currency.length > 0"
                    data-tabula-ai-triage-currency-totals
                    class="rounded-md border border-tabula-border bg-tabula-surface p-2.5 text-xs"
                >
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <span class="text-[11px] font-semibold uppercase tracking-wide text-tabula-muted">
                            {{ translate(schema, plugin.t, 'ai.triage_currency_totals_heading') }}
                        </span>
                        <span class="font-semibold tabular-nums text-tabula-text">
                            {{ formattedCurrencyTotals }}
                        </span>
                    </div>
                    <div class="mt-2 flex flex-wrap gap-1.5">
                        <span
                            v-for="entry in triage.metrics.amount_totals_by_currency"
                            :key="entry.currency"
                            class="inline-flex items-center gap-1.5 rounded-full border border-tabula-border bg-tabula-surface-subtle/70 px-2.5 py-0.5 text-[11px] tabular-nums text-tabula-text"
                        >
                            <span class="font-semibold">{{ entry.currency }}</span>
                            <span>{{ formatAmount(entry.sum, entry.currency) }}</span>
                            <span class="text-tabula-muted">({{ formatCount(entry.count) }})</span>
                            <span
                                v-if="entry.overdue_count > 0"
                                class="text-tabula-danger"
                            >
                                ·
                                {{
                                    translate(schema, plugin.t, 'ai.triage_currency_overdue', {
                                        count: entry.overdue_count,
                                        amount: formatAmount(entry.overdue_sum, entry.currency),
                                    })
                                }}
                            </span>
                        </span>
                    </div>
                </div>

                <div
                    v-if="triage.metrics.prompt_threshold_bucket"
                    data-tabula-ai-triage-threshold-bucket
                    class="rounded-md border border-tabula-border bg-tabula-surface-subtle/60 px-3 py-2 text-xs text-tabula-text"
                >
                    {{
                        translate(schema, plugin.t, 'ai.triage_prompt_threshold', {
                            count: triage.metrics.prompt_threshold_bucket.actionable_count,
                            overdue: triage.metrics.prompt_threshold_bucket.overdue_count,
                        })
                    }}
                    <span
                        v-if="triage.metrics.prompt_threshold_bucket.currency"
                        class="ms-1 font-medium tabular-nums"
                    >
                        ({{
                            formatAmount(
                                triage.metrics.prompt_threshold_bucket.sum,
                                triage.metrics.prompt_threshold_bucket.currency,
                            )
                        }})
                    </span>
                </div>

                <p
                    v-if="triage.metrics.is_truncated"
                    data-tabula-ai-triage-truncated
                    class="rounded-md border border-amber-300 bg-amber-50/70 px-3 py-2 text-xs text-amber-900 dark:border-amber-700/70 dark:bg-amber-950/30 dark:text-amber-200"
                >
                    {{
                        translate(schema, plugin.t, 'ai.triage_truncated_notice', {
                            count: triage.metrics.evaluated_pending_rows,
                            evaluated: triage.metrics.evaluated_pending_rows,
                            total: triage.metrics.total_pending_visible,
                        })
                    }}
                </p>
            </div>

            <div
                v-if="triage.dropped_fields.length > 0"
                data-tabula-ai-triage-dropped-warning
                class="rounded-md border border-amber-300 bg-amber-50/70 px-3 py-2 text-xs text-amber-900 dark:border-amber-700/70 dark:bg-amber-950/30 dark:text-amber-200"
            >
                {{
                    translate(schema, plugin.t, 'ai.triage_dropped_fields', {
                        fields: triage.dropped_fields.join(', '),
                    })
                }}
            </div>

            <div
                data-tabula-ai-triage-brief
                class="space-y-2 rounded-tabula border border-tabula-border bg-tabula-surface-subtle/60 p-3.5"
            >
                <h4 class="text-sm font-semibold text-tabula-text">
                    {{ triage.headline }}
                </h4>
                <ul
                    v-if="triage.bullets.length > 0"
                    class="list-disc space-y-1.5 ps-5 text-xs leading-relaxed text-tabula-text"
                >
                    <li v-for="(bullet, idx) in triage.bullets" :key="idx">
                        {{ bullet }}
                    </li>
                </ul>
                <p
                    v-else-if="triage.metrics.pending_my_approval === 0"
                    data-tabula-ai-triage-empty
                    class="text-xs text-tabula-muted"
                >
                    {{ translate(schema, plugin.t, 'ai.triage_empty') }}
                </p>
            </div>

            <div v-if="triage.priority_callouts.length > 0" class="space-y-2">
                <h5 class="text-xs font-semibold uppercase tracking-wide text-tabula-muted">
                    {{ translate(schema, plugin.t, 'ai.triage_callouts_heading') }}
                </h5>
                <div
                    v-for="callout in triage.priority_callouts"
                    :key="callout.id"
                    :data-tabula-ai-triage-callout="callout.category"
                    class="rounded-md border p-3 text-xs"
                    :class="resolveTriageCalloutClasses(callout.severity)"
                >
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div class="flex min-w-0 items-center gap-1.5">
                            <component
                                :is="callout.severity === 'info' ? infoIcon : alertIcon"
                                class="h-3.5 w-3.5 shrink-0"
                            />
                            <span class="rounded bg-tabula-surface/75 px-1.5 py-0.5 text-[10px] font-semibold uppercase">
                                {{ severityLabel(callout.severity) }}
                            </span>
                            <span class="font-semibold">{{ callout.title }}</span>
                        </div>
                        <span
                            v-if="callout.metric"
                            class="rounded bg-tabula-surface/75 px-1.5 py-0.5 text-[11px] font-medium tabular-nums"
                        >
                            {{ callout.metric }}
                        </span>
                    </div>
                    <p class="mt-1 opacity-90">
                        {{ callout.detail }}
                    </p>
                    <div
                        v-if="resolveCalloutChip(callout.filter_chip_id) !== null"
                        class="mt-2"
                    >
                        <button
                            type="button"
                            data-tabula-ai-triage-callout-apply
                            class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click="onApplyChip(resolveCalloutChip(callout.filter_chip_id)!)"
                        >
                            <component :is="sparklesIcon" class="h-3.5 w-3.5 text-tabula-accent" />
                            <span>{{ translate(schema, plugin.t, 'ai.triage_apply_filter') }}</span>
                        </button>
                    </div>
                </div>
            </div>

            <div v-if="triage.filter_chips.length > 0" class="space-y-2">
                <h5 class="text-xs font-semibold uppercase tracking-wide text-tabula-muted">
                    {{ translate(schema, plugin.t, 'ai.triage_filter_chips_heading') }}
                </h5>
                <div class="flex flex-wrap gap-1.5">
                    <button
                        v-for="chip in triage.filter_chips"
                        :key="chip.id"
                        type="button"
                        :data-tabula-ai-triage-chip="chip.id"
                        :aria-pressed="props.table.ai.lastAppliedTriageChipId.value === chip.id"
                        :title="chip.description"
                        class="inline-flex min-h-9 items-center gap-1.5 rounded-md border px-3 py-1.5 text-start text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        :class="
                            resolveTriageChipClasses(
                                chip.tone,
                                props.table.ai.lastAppliedTriageChipId.value === chip.id,
                            )
                        "
                        @click="onApplyChip(chip)"
                    >
                        <span>{{ chip.label }}</span>
                        <span
                            v-if="chip.estimated_count !== null"
                            class="rounded-full bg-tabula-surface/80 px-1.5 py-0.5 text-[10px] font-semibold tabular-nums text-tabula-text"
                        >
                            {{ formatCount(chip.estimated_count) }}
                        </span>
                    </button>
                </div>
            </div>

            <div
                v-if="triage.metrics.stage_breakdown.length > 0"
                data-tabula-ai-triage-stages
                class="space-y-2"
            >
                <h5 class="text-xs font-semibold uppercase tracking-wide text-tabula-muted">
                    {{ translate(schema, plugin.t, 'ai.triage_stages_heading') }}
                </h5>
                <div class="space-y-1.5">
                    <div
                        v-for="stage in triage.metrics.stage_breakdown"
                        :key="stage.stage_key"
                        :data-tabula-ai-triage-stage="stage.stage_key"
                        class="rounded-md border border-tabula-border bg-tabula-surface px-3 py-2 text-xs"
                    >
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <span class="font-semibold text-tabula-text">
                                {{ stage.stage_label }}
                            </span>
                            <span
                                v-if="stage.amount_by_currency.length > 0"
                                class="font-medium tabular-nums text-tabula-text"
                            >
                                {{ formatStageCurrencies(stage.amount_by_currency) }}
                            </span>
                        </div>
                        <div class="mt-1 flex flex-wrap items-center gap-2 text-[11px] text-tabula-muted">
                            <span>
                                {{
                                    translate(schema, plugin.t, 'ai.triage_stage_actionable', {
                                        count: stage.actionable_count,
                                    })
                                }}
                            </span>
                            <span
                                v-if="stage.overdue_count > 0"
                                class="font-medium text-tabula-danger"
                            >
                                {{
                                    translate(schema, plugin.t, 'ai.triage_stage_overdue', {
                                        count: stage.overdue_count,
                                    })
                                }}
                            </span>
                            <span v-if="stage.due_soon_count > 0">
                                {{
                                    translate(schema, plugin.t, 'ai.triage_stage_due_soon', {
                                        count: stage.due_soon_count,
                                    })
                                }}
                            </span>
                            <span v-if="stage.maker_blocked_count > 0">
                                {{
                                    translate(schema, plugin.t, 'ai.triage_stage_maker_blocked', {
                                        count: stage.maker_blocked_count,
                                    })
                                }}
                            </span>
                            <span v-if="stage.already_voted_count > 0">
                                {{
                                    translate(schema, plugin.t, 'ai.triage_stage_already_voted', {
                                        count: stage.already_voted_count,
                                    })
                                }}
                            </span>
                        </div>
                    </div>
                </div>
            </div>

            <div
                v-if="triage.handoff !== null"
                data-tabula-ai-triage-handoff
                class="space-y-2.5 rounded-tabula border border-tabula-accent/40 bg-tabula-accent/5 p-3.5 text-xs"
            >
                <div class="flex items-center justify-between gap-2">
                    <span class="font-semibold text-tabula-text">
                        {{ translate(schema, plugin.t, 'ai.triage_handoff_heading') }}
                    </span>
                    <span class="rounded-full bg-tabula-surface px-2 py-0.5 text-[11px] font-medium tabular-nums text-tabula-muted">
                        {{ triage.handoff.action_label }} ({{ formatCount(triage.handoff.eligible_count_estimate) }})
                    </span>
                </div>

                <p
                    v-if="triage.handoff.allows_partial_failures"
                    class="text-[11px] text-tabula-muted"
                >
                    {{ translate(schema, plugin.t, 'ai.triage_handoff_partial_failures') }}
                </p>

                <button
                    type="button"
                    data-tabula-ai-triage-handoff-cta
                    :disabled="isHandingOff"
                    class="inline-flex min-h-9 w-full items-center justify-center gap-1.5 rounded-md bg-tabula-accent px-3.5 py-2 text-xs font-semibold text-white hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onHandoff(triage.handoff)"
                >
                    <component :is="checkIcon" class="h-3.5 w-3.5" />
                    <span>{{ triage.handoff.cta_label }}</span>
                </button>

                <p class="text-[11px] text-tabula-muted">
                    {{ translate(schema, plugin.t, 'ai.triage_compliance_notice') }}
                </p>
            </div>
        </div>
    </div>
</template>

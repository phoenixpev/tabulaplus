<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import ActionFieldControl from '@tabula/components/ActionFieldControl.vue'
import { computed, onScopeDispose, shallowRef, useTemplateRef, watch } from 'vue'
import { useDialogFocusTrap } from '../composables/useDialogFocusTrap'
import { formatMoney, formatNumber, translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import { isActionFieldRequired, isActionFieldVisible } from '../utils/actionFields'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type { ActionFieldSchema } from '../types/schema'
import type { AiActionAffectedRow, AiActionImpactItem } from '../types/wire'

const props = defineProps<{
    table: UseServerTableReturn<TCells>
    ui?: DataTableUiClasses | undefined
}>()

const plugin = useTabulaContext()
const closeIcon = computed(() => resolveIcon('x', plugin.icons))
const alertIcon = computed(() => resolveIcon('alertCircle', plugin.icons))
const refreshIcon = computed(() => resolveIcon('refresh', plugin.icons))
const checkIcon = computed(() => resolveIcon('check', plugin.icons))
const sparklesIcon = computed(() => resolveIcon('sparkles', plugin.icons))
const searchIcon = computed(() => resolveIcon('search', plugin.icons))
const chevronLeftIcon = computed(() => resolveIcon('chevronLeft', plugin.icons))
const chevronRightIcon = computed(() => resolveIcon('chevronRight', plugin.icons))

const dialogRef = useTemplateRef<HTMLElement>('dialogEl')
const searchInput = shallowRef(props.table.ai.actionItemsSearch.value)

let searchDebounceTimer: ReturnType<typeof setTimeout> | undefined
let inputRefreshTimer: ReturnType<typeof setTimeout> | undefined

function clearSearchTimer(): void {
    if (searchDebounceTimer !== undefined) {
        clearTimeout(searchDebounceTimer)
        searchDebounceTimer = undefined
    }
}

function clearInputRefreshTimer(): void {
    if (inputRefreshTimer !== undefined) {
        clearTimeout(inputRefreshTimer)
        inputRefreshTimer = undefined
    }
}

const proposal = computed(() => props.table.ai.actionProposal.value)
const status = computed(() => props.table.ai.actionProposalStatus.value)
const drift = computed(() => props.table.ai.actionDrift.value)
const isSubmitting = computed(() => status.value === 'submitting')
const isLoadingItems = computed(() => status.value === 'loading_items')
const isRefreshing = computed(() => status.value === 'refreshing')
const isBusy = computed(() => isSubmitting.value || isLoadingItems.value || isRefreshing.value)

function onRequestClose(): void {
    if (!isSubmitting.value) {
        props.table.ai.dismissAiActionProposal()
    }
}

useDialogFocusTrap(
    computed(() => proposal.value !== null),
    dialogRef,
    onRequestClose,
)

watch(
    () => props.table.ai.actionItemsSearch.value,
    (nextSearch) => {
        if (nextSearch !== searchInput.value) {
            searchInput.value = nextSearch
        }
    },
    { flush: 'sync' },
)

watch(
    () => proposal.value !== null,
    (isOpen) => {
        props.table.registerActiveOverlay('ai-action-confirm', isOpen)
        if (!isOpen) {
            clearSearchTimer()
            clearInputRefreshTimer()
        }
    },
    { immediate: true },
)

watch(
    [() => proposal.value?.proposal_id ?? null, isSubmitting],
    ([nextProposalId, submitting], prev) => {
        const prevProposalId = prev?.[0]
        if (nextProposalId === null || nextProposalId !== prevProposalId || submitting) {
            clearSearchTimer()
            clearInputRefreshTimer()
        }
    },
    { flush: 'sync' },
)

onScopeDispose(() => {
    clearSearchTimer()
    clearInputRefreshTimer()
    props.table.registerActiveOverlay('ai-action-confirm', false)
})

const visibleFields = computed<readonly ActionFieldSchema[]>(() => {
    const current = proposal.value
    if (!current) {
        return []
    }
    return current.fields.filter((field) =>
        isActionFieldVisible(field, props.table.ai.actionInputValues.value),
    )
})

const itemsFrom = computed<number>(() => {
    const current = proposal.value
    if (!current || current.affected_items.rows.length === 0) {
        return 0
    }
    const meta = current.affected_items.meta
    return (meta.page - 1) * meta.per_page + 1
})

const itemsTo = computed<number>(() => {
    const current = proposal.value
    if (!current || current.affected_items.rows.length === 0) {
        return 0
    }
    const meta = current.affected_items.meta
    return (meta.page - 1) * meta.per_page + current.affected_items.rows.length
})

const confirmButtonLabel = computed<string>(() => {
    const current = proposal.value
    const s = props.table.schema.value
    if (!current) {
        return ''
    }
    if (isSubmitting.value) {
        return translate(s, plugin.t, 'actions.processing')
    }
    if (current.scope === 'row') {
        return translate(s, plugin.t, 'ai.actions.confirm_single', {
            action: current.action_label,
        })
    }
    return translate(s, plugin.t, 'ai.actions.confirm_bulk', {
        action: current.action_label,
        count: props.table.ai.actionSelectedCount.value,
    })
})

const liveAnnouncement = computed<string>(() => {
    const current = proposal.value
    const s = props.table.schema.value
    if (!current) {
        return ''
    }
    if (isRefreshing.value) {
        return translate(s, plugin.t, 'actions.processing')
    }
    if (isLoadingItems.value) {
        return translate(s, plugin.t, 'accessibility.loading')
    }
    if (drift.value) {
        return drift.value.message
    }
    return translate(s, plugin.t, 'ai.actions.will_affect', {
        selected: props.table.ai.actionSelectedCount.value,
        eligible: current.eligible_count,
    })
})

const IMPACT_TONE_CLASSES: Record<NonNullable<AiActionImpactItem['tone']>, string> = {
    neutral: 'border-tabula-border bg-tabula-surface-subtle/60 text-tabula-text',
    info: 'border-sky-200 bg-sky-50/70 text-sky-950 dark:border-sky-800/70 dark:bg-sky-950/35 dark:text-sky-100',
    warning:
        'border-amber-200 bg-amber-50/70 text-amber-950 dark:border-amber-700/70 dark:bg-amber-950/35 dark:text-amber-100',
    danger:
        'border-rose-200 bg-rose-50/70 text-rose-950 dark:border-rose-800/70 dark:bg-rose-950/35 dark:text-rose-100',
}

function isFieldChecked(fieldName: string): boolean {
    return props.table.ai.actionCheckedFields.value[fieldName] === true
}

function isAiPrefilled(fieldName: string): boolean {
    const current = proposal.value
    if (!current) {
        return false
    }
    const raw = current.input_values[fieldName]
    return raw !== undefined && raw !== null && raw !== ''
}

function scheduleInputRefresh(): void {
    if (isSubmitting.value || !proposal.value?.has_input_dependent_rules) {
        return
    }
    clearInputRefreshTimer()
    inputRefreshTimer = setTimeout(() => {
        inputRefreshTimer = undefined
        if (isSubmitting.value) {
            return
        }
        void props.table.ai.refreshAiActionProposal()
    }, 300)
}

function setFieldChecked(fieldName: string, event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLInputElement)) {
        return
    }
    props.table.ai.actionCheckedFields.value = {
        ...props.table.ai.actionCheckedFields.value,
        [fieldName]: target.checked,
    }
    scheduleInputRefresh()
}

function onUpdateFieldValue(fieldName: string, value: unknown): void {
    props.table.ai.actionInputValues.value = {
        ...props.table.ai.actionInputValues.value,
        [fieldName]: value,
    }
    scheduleInputRefresh()
}

async function onFieldBlur(fieldName: string): Promise<void> {
    await props.table.ai.validateAiActionField(fieldName)
}

function onSearchInput(event: Event): void {
    if (isSubmitting.value) {
        return
    }
    const target = event.target
    if (!(target instanceof HTMLInputElement)) {
        return
    }
    const nextValue = target.value
    searchInput.value = nextValue
    clearSearchTimer()
    searchDebounceTimer = setTimeout(() => {
        searchDebounceTimer = undefined
        if (isSubmitting.value) {
            return
        }
        void props.table.ai.fetchAiActionItemsPage(1, { search: nextValue })
    }, 250)
}

function clearSearch(): void {
    if (isSubmitting.value) {
        return
    }
    clearSearchTimer()
    searchInput.value = ''
    void props.table.ai.fetchAiActionItemsPage(1, { search: '' })
}

function onPerPageChange(event: Event): void {
    if (isSubmitting.value) {
        return
    }
    const target = event.target
    if (!(target instanceof HTMLSelectElement)) {
        return
    }
    const nextPerPage = Number(target.value)
    if (Number.isFinite(nextPerPage) && nextPerPage > 0) {
        void props.table.ai.fetchAiActionItemsPage(1, { perPage: nextPerPage })
    }
}

function onRefreshClick(): void {
    if (isSubmitting.value) {
        return
    }
    clearInputRefreshTimer()
    void props.table.ai.refreshAiActionProposal()
}

function onDangerAckChange(event: Event): void {
    const target = event.target
    if (target instanceof HTMLInputElement) {
        props.table.ai.actionDangerAcknowledged.value = target.checked
    }
}

function onDangerPhraseInput(event: Event): void {
    const target = event.target
    if (target instanceof HTMLInputElement) {
        props.table.ai.actionDangerPhraseInput.value = target.value
    }
}

function isRowDeselected(rowKey: string): boolean {
    return props.table.ai.actionDeselectedKeys.value.has(rowKey)
}

function describeRow(row: AiActionAffectedRow, index: number): string {
    const firstCol = proposal.value?.affected_items.columns[0]
    const firstVal = firstCol ? row.cells[firstCol.key] : undefined
    if (firstVal !== null && firstVal !== undefined && String(firstVal).trim() !== '') {
        return String(firstVal)
    }
    return String(index + 1)
}

function formatAffectedCell(val: unknown): string {
    if (val === null || val === undefined || val === '') {
        return '—'
    }
    if (typeof val === 'boolean') {
        return val ? 'Yes' : 'No'
    }
    if (Array.isArray(val)) {
        return val.map((item) => String(item)).join(', ')
    }
    if (typeof val === 'object') {
        return JSON.stringify(val)
    }
    return String(val)
}

function formatImpactValue(impact: AiActionImpactItem): string {
    const s = props.table.schema.value
    if (impact.format === 'money') {
        return formatMoney(
            impact.value as number | string | null | undefined,
            impact.currency ?? 'USD',
            {
                locale: s.locale,
                timezone: s.timezone,
                inCents: impact.in_cents ?? true,
            },
            plugin.formatters,
        )
    }
    if (impact.format === 'number') {
        return formatNumber(
            impact.value as number | string | null | undefined,
            { locale: s.locale, timezone: s.timezone },
            plugin.formatters,
        )
    }
    if (impact.format === 'percent') {
        const num = formatNumber(
            impact.value as number | string | null | undefined,
            { locale: s.locale, timezone: s.timezone },
            plugin.formatters,
        )
        return num === '—' ? num : `${num}%`
    }
    return impact.value !== null && impact.value !== undefined && impact.value !== ''
        ? String(impact.value)
        : '—'
}
</script>

<template>
    <div
        v-if="proposal !== null"
        data-tabula-ai-action-modal
        class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4"
        @keydown.escape.prevent.stop="onRequestClose"
    >
        <div
            ref="dialogEl"
            role="dialog"
            aria-modal="true"
            aria-labelledby="tabula-ai-action-confirm-title"
            class="flex max-h-[90vh] w-full max-w-3xl flex-col overflow-hidden rounded-tabula border border-tabula-border bg-tabula-surface text-start text-tabula-text shadow-xl"
            :class="[props.ui?.modal, props.ui?.aiActionModal]"
        >
            <p class="sr-only" aria-live="polite">
                {{ liveAnnouncement }}
            </p>

            <!-- Sticky Header -->
            <header class="shrink-0 border-b border-tabula-border bg-tabula-surface px-5 py-4">
                <div class="flex items-start justify-between gap-3">
                    <div class="min-w-0 space-y-1.5">
                        <div class="flex flex-wrap items-center gap-2">
                            <span
                                data-tabula-ai-action-badge
                                class="inline-flex items-center gap-1 rounded-full border border-tabula-accent/30 bg-tabula-accent/10 px-2.5 py-0.5 text-[11px] font-semibold text-tabula-accent"
                            >
                                <component :is="sparklesIcon" class="h-3 w-3" />
                                <span>{{ translate(props.table.schema.value, plugin.t, 'ai.actions.badge') }}</span>
                            </span>
                            <span
                                class="inline-flex items-center rounded-full border border-tabula-border bg-tabula-surface-subtle px-2 py-0.5 text-[11px] font-medium text-tabula-muted"
                            >
                                {{
                                    proposal.scope === 'row'
                                        ? translate(props.table.schema.value, plugin.t, 'ai.actions.row_scope')
                                        : translate(props.table.schema.value, plugin.t, 'ai.actions.bulk_scope')
                                }}
                            </span>
                        </div>

                        <h3 id="tabula-ai-action-confirm-title" class="text-base font-semibold text-tabula-text">
                            {{ proposal.confirm?.title ?? proposal.action_label }}
                        </h3>

                        <p
                            v-if="proposal.confirm?.message || proposal.action_description"
                            class="text-xs text-tabula-muted"
                        >
                            {{ proposal.confirm?.message ?? proposal.action_description }}
                        </p>
                    </div>

                    <button
                        type="button"
                        :disabled="isSubmitting"
                        :aria-label="translate(props.table.schema.value, plugin.t, 'actions.close')"
                        class="inline-flex min-h-8 min-w-8 shrink-0 items-center justify-center rounded-md text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-50"
                        @click="onRequestClose"
                    >
                        <component :is="closeIcon" class="h-4 w-4" />
                    </button>
                </div>

                <div
                    v-if="proposal.action_variant === 'danger'"
                    data-tabula-ai-action-danger-banner
                    role="note"
                    class="mt-3 flex items-start gap-2 rounded-md border border-rose-300 bg-rose-50 px-3 py-2 text-xs text-rose-900 dark:border-rose-800/70 dark:bg-rose-950/40 dark:text-rose-100"
                >
                    <component :is="alertIcon" class="mt-0.5 h-4 w-4 shrink-0 text-tabula-danger" />
                    <span>Destructive action — carefully review every affected item below before confirming.</span>
                </div>
            </header>

            <!-- Scrollable Body -->
            <div class="min-h-0 flex-1 space-y-4 overflow-y-auto px-5 py-4">
                <!-- Explanation & Ambiguity / Dropped Fields -->
                <section
                    data-tabula-ai-action-explanation
                    class="rounded-md border border-tabula-border bg-tabula-surface-subtle/50 p-3 text-xs"
                >
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <p class="font-medium text-tabula-text">
                            {{ proposal.explanation }}
                        </p>
                        <span
                            class="inline-flex shrink-0 items-center rounded-full bg-tabula-accent/15 px-2 py-0.5 text-[11px] font-medium tabular-nums text-tabula-accent"
                        >
                            {{
                                translate(props.table.schema.value, plugin.t, 'ai.confidence', {
                                    percent: Math.round(proposal.confidence * 100),
                                })
                            }}
                        </span>
                    </div>

                    <details
                        v-if="proposal.ambiguities.length > 0 || proposal.dropped_fields.length > 0"
                        open
                        class="mt-2.5 rounded-md border border-amber-300 bg-amber-50/80 px-3 py-2 text-amber-900 dark:border-amber-700/70 dark:bg-amber-950/40 dark:text-amber-200"
                    >
                        <summary class="cursor-pointer font-medium select-none">
                            Review notes &amp; dropped fields
                        </summary>
                        <div class="mt-1.5 space-y-1">
                            <p v-if="proposal.dropped_fields.length > 0" class="font-medium">
                                {{
                                    translate(props.table.schema.value, plugin.t, 'ai.dropped_fields_notice', {
                                        fields: proposal.dropped_fields.join(', '),
                                    })
                                }}
                            </p>
                            <ul v-if="proposal.ambiguities.length > 0" class="list-disc space-y-0.5 ps-5">
                                <li v-for="(amb, idx) in proposal.ambiguities" :key="idx">
                                    {{ amb }}
                                </li>
                            </ul>
                        </div>
                    </details>
                </section>

                <!-- 409 Drift Banner -->
                <div
                    v-if="drift !== null"
                    role="alert"
                    data-tabula-ai-action-drift
                    class="flex flex-wrap items-start justify-between gap-3 rounded-md border border-amber-300 bg-amber-50 p-3 text-xs text-amber-950 dark:border-amber-700 dark:bg-amber-950/50 dark:text-amber-100"
                >
                    <div class="flex min-w-0 flex-1 items-start gap-2">
                        <component :is="alertIcon" class="mt-0.5 h-4 w-4 shrink-0" />
                        <div class="space-y-1">
                            <p class="font-semibold">{{ drift.message }}</p>
                            <p
                                v-if="drift.expected_count !== undefined && drift.actual_count !== undefined"
                                class="tabular-nums"
                            >
                                Expected {{ drift.expected_count }} rows, found {{ drift.actual_count }} matching rows.
                            </p>
                            <p v-if="drift.drift_reason" class="opacity-90">
                                {{ drift.drift_reason }}
                            </p>
                        </div>
                    </div>

                    <button
                        type="button"
                        data-tabula-ai-action-refresh
                        :disabled="isBusy"
                        class="inline-flex min-h-8 shrink-0 items-center gap-1.5 rounded-md border border-amber-400 bg-white px-3 py-1 text-xs font-medium text-amber-950 hover:bg-amber-100 focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-50 dark:border-amber-600 dark:bg-amber-900/60 dark:text-amber-50 dark:hover:bg-amber-900"
                        @click="onRefreshClick"
                    >
                        <component :is="refreshIcon" class="h-3.5 w-3.5" />
                        <span>{{ translate(props.table.schema.value, plugin.t, 'ai.actions.refresh_items') }}</span>
                    </button>
                </div>

                <!-- Blockers -->
                <div
                    v-if="proposal.blockers.length > 0"
                    role="alert"
                    data-tabula-ai-action-blockers
                    class="space-y-1 rounded-md border border-rose-300 bg-rose-50 px-3 py-2.5 text-xs text-rose-900 dark:border-rose-800/70 dark:bg-rose-950/40 dark:text-rose-100"
                >
                    <p
                        v-for="blocker in proposal.blockers"
                        :key="blocker.code"
                        class="flex items-start gap-2 font-medium"
                    >
                        <component :is="alertIcon" class="mt-0.5 h-3.5 w-3.5 shrink-0 text-tabula-danger" />
                        <span>{{ blocker.message }}</span>
                    </p>
                </div>

                <!-- Warnings -->
                <div
                    v-if="proposal.warnings.length > 0"
                    data-tabula-ai-action-warnings
                    class="space-y-1 rounded-md border border-amber-300 bg-amber-50/80 px-3 py-2 text-xs text-amber-900 dark:border-amber-700/70 dark:bg-amber-950/40 dark:text-amber-200"
                >
                    <p
                        v-for="warning in proposal.warnings"
                        :key="warning.code"
                        class="flex items-start gap-2"
                    >
                        <component :is="alertIcon" class="mt-0.5 h-3.5 w-3.5 shrink-0" />
                        <span>{{ warning.message }}</span>
                    </p>
                </div>

                <!-- Form-level Error -->
                <p
                    v-if="props.table.ai.actionInputErrors.value['_form']?.[0]"
                    role="alert"
                    data-tabula-ai-action-form-error
                    class="rounded-md border border-rose-300 bg-rose-50 px-3 py-2 text-xs text-tabula-danger dark:border-rose-800/70 dark:bg-rose-950/40"
                >
                    {{ props.table.ai.actionInputErrors.value['_form'][0] }}
                </p>

                <!-- Editable ActionFields -->
                <section
                    v-if="visibleFields.length > 0"
                    data-tabula-ai-action-fields
                    class="space-y-3"
                >
                    <div
                        v-for="field in visibleFields"
                        :key="field.name"
                        :data-tabula-ai-action-field="field.name"
                        class="flex flex-col gap-1.5"
                    >
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div class="flex items-center gap-2">
                                <label
                                    :for="`tabula-ai-action-field-${field.name}`"
                                    class="text-xs font-medium text-tabula-text"
                                >
                                    <span>{{ field.label }}</span>
                                    <span
                                        v-if="isActionFieldRequired(field, props.table.ai.actionInputValues.value)"
                                        class="ms-0.5 text-tabula-danger"
                                        aria-hidden="true"
                                    >*</span>
                                </label>
                                <span
                                    v-if="isAiPrefilled(field.name)"
                                    class="inline-flex items-center rounded-full bg-tabula-accent/10 px-2 py-0.5 text-[10px] font-medium text-tabula-accent"
                                >
                                    {{ translate(props.table.schema.value, plugin.t, 'ai.actions.ai_filled') }}
                                </span>
                            </div>

                            <label
                                v-if="proposal.is_bulk_edit"
                                class="inline-flex cursor-pointer items-center gap-1.5 text-xs text-tabula-muted"
                            >
                                <input
                                    type="checkbox"
                                    :checked="isFieldChecked(field.name)"
                                    :disabled="isSubmitting"
                                    :aria-label="`Update ${field.label}`"
                                    class="h-3.5 w-3.5 rounded border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                    @change="setFieldChecked(field.name, $event)"
                                />
                                <span>Update this field</span>
                            </label>
                        </div>

                        <ActionFieldControl
                            :control-id="`tabula-ai-action-field-${field.name}`"
                            :field="field"
                            :values="props.table.ai.actionInputValues.value"
                            :disabled="isSubmitting || (proposal.is_bulk_edit && !isFieldChecked(field.name))"
                            :error="props.table.ai.actionInputErrors.value[field.name]?.[0]"
                            variant="modal"
                            @update:value="onUpdateFieldValue(field.name, $event)"
                            @blur="onFieldBlur(field.name)"
                        />
                    </div>
                </section>

                <!-- Selection KPIs, Impacts & Skipped Breakdown -->
                <section data-tabula-ai-action-summary class="space-y-3">
                    <div class="flex flex-wrap items-center gap-2 text-xs">
                        <span
                            data-tabula-ai-action-selected-kpi
                            class="inline-flex items-center rounded-full border border-tabula-accent/30 bg-tabula-accent/10 px-2.5 py-1 font-semibold tabular-nums text-tabula-accent"
                        >
                            {{
                                translate(props.table.schema.value, plugin.t, 'ai.actions.will_affect', {
                                    selected: props.table.ai.actionSelectedCount.value,
                                    eligible: proposal.eligible_count,
                                })
                            }}
                        </span>

                        <span
                            v-if="proposal.skipped_count > 0"
                            data-tabula-ai-action-skipped-kpi
                            class="inline-flex items-center rounded-full border border-tabula-border bg-tabula-surface-subtle px-2.5 py-1 font-medium tabular-nums text-tabula-muted"
                        >
                            {{
                                translate(props.table.schema.value, plugin.t, 'ai.actions.skipped_count', {
                                    count: proposal.skipped_count,
                                })
                            }}
                        </span>

                        <span
                            v-if="proposal.will_queue"
                            data-tabula-ai-action-queued-badge
                            class="inline-flex items-center rounded-full border border-sky-300 bg-sky-50 px-2.5 py-1 font-medium text-sky-900 dark:border-sky-800/70 dark:bg-sky-950/40 dark:text-sky-200"
                        >
                            {{ translate(props.table.schema.value, plugin.t, 'ai.actions.queued_badge') }}
                        </span>
                    </div>

                    <div
                        v-if="proposal.impacts.length > 0"
                        class="grid grid-cols-1 gap-2.5 sm:grid-cols-2 lg:grid-cols-3"
                    >
                        <div
                            v-for="impact in proposal.impacts"
                            :key="impact.key"
                            :data-tabula-ai-action-impact="impact.key"
                            class="rounded-md border px-3 py-2"
                            :class="IMPACT_TONE_CLASSES[impact.tone ?? 'neutral']"
                        >
                            <p class="text-[11px] font-medium opacity-80">{{ impact.label }}</p>
                            <p class="mt-0.5 text-sm font-semibold tabular-nums">
                                {{ formatImpactValue(impact) }}
                            </p>
                        </div>
                    </div>

                    <details
                        v-if="proposal.skipped_reasons.length > 0"
                        data-tabula-ai-action-skipped-reasons
                        class="rounded-md border border-tabula-border bg-tabula-surface-subtle/50 px-3 py-2 text-xs"
                    >
                        <summary class="cursor-pointer font-medium text-tabula-text select-none">
                            {{
                                translate(props.table.schema.value, plugin.t, 'ai.actions.skipped_count', {
                                    count: proposal.skipped_count,
                                })
                            }}
                        </summary>
                        <ul class="mt-2 space-y-1 text-tabula-muted">
                            <li
                                v-for="reason in proposal.skipped_reasons"
                                :key="reason.code"
                                class="flex items-center justify-between gap-2"
                            >
                                <span>{{ reason.label }}</span>
                                <span class="font-mono font-medium tabular-nums text-tabula-text">
                                    {{ reason.count }}
                                </span>
                            </li>
                        </ul>
                    </details>
                </section>

                <!-- Affected-Items Table -->
                <section data-tabula-ai-action-items class="space-y-2.5">
                    <p
                        v-if="proposal.scope === 'row' && proposal.requires_row_choice"
                        class="text-xs font-medium text-amber-900 dark:text-amber-200"
                    >
                        {{ translate(props.table.schema.value, plugin.t, 'ai.actions.select_target_row') }}
                    </p>

                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div class="relative min-w-52 flex-1 sm:max-w-xs">
                            <span
                                class="pointer-events-none absolute inset-y-0 start-0 flex items-center ps-2.5 text-tabula-muted"
                            >
                                <component :is="searchIcon" class="h-3.5 w-3.5" />
                            </span>
                            <input
                                type="search"
                                data-tabula-ai-action-items-search
                                :value="searchInput"
                                :disabled="isSubmitting"
                                :placeholder="translate(props.table.schema.value, plugin.t, 'ai.actions.search_affected_placeholder')"
                                :aria-label="translate(props.table.schema.value, plugin.t, 'ai.actions.search_affected_placeholder')"
                                class="min-h-8 w-full rounded-md border border-tabula-border bg-tabula-surface ps-8 pe-8 py-1 text-xs text-tabula-text placeholder:text-tabula-muted focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-50"
                                @input="onSearchInput"
                            />
                            <button
                                v-if="searchInput !== ''"
                                type="button"
                                :disabled="isSubmitting"
                                :aria-label="translate(props.table.schema.value, plugin.t, 'search.clear')"
                                class="absolute inset-y-0 end-0 flex min-w-8 items-center justify-center text-tabula-muted hover:text-tabula-text disabled:cursor-not-allowed disabled:opacity-50"
                                @click="clearSearch"
                            >
                                <component :is="closeIcon" class="h-3 w-3" />
                            </button>
                        </div>

                        <div class="flex flex-wrap items-center gap-1.5 text-xs">
                            <template v-if="proposal.scope === 'bulk' && proposal.affected_items.rows.length > 0">
                                <button
                                    type="button"
                                    data-tabula-ai-action-select-page
                                    :disabled="isSubmitting"
                                    class="inline-flex min-h-8 items-center rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:opacity-50"
                                    @click="props.table.ai.toggleAiActionPageSelection(true)"
                                >
                                    {{ translate(props.table.schema.value, plugin.t, 'ai.actions.select_page') }}
                                </button>
                                <button
                                    type="button"
                                    data-tabula-ai-action-deselect-page
                                    :disabled="isSubmitting"
                                    class="inline-flex min-h-8 items-center rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:opacity-50"
                                    @click="props.table.ai.toggleAiActionPageSelection(false)"
                                >
                                    {{ translate(props.table.schema.value, plugin.t, 'ai.actions.deselect_page') }}
                                </button>
                            </template>

                            <template v-if="props.table.ai.actionDeselectedKeys.value.size > 0">
                                <span
                                    data-tabula-ai-action-deselected-count
                                    class="inline-flex items-center rounded-full bg-amber-100 px-2 py-0.5 font-medium tabular-nums text-amber-900 dark:bg-amber-950/60 dark:text-amber-200"
                                >
                                    {{
                                        translate(props.table.schema.value, plugin.t, 'ai.actions.deselected_count', {
                                            count: props.table.ai.actionDeselectedKeys.value.size,
                                        })
                                    }}
                                </span>
                                <button
                                    type="button"
                                    data-tabula-ai-action-reset-deselections
                                    :disabled="isSubmitting"
                                    class="inline-flex min-h-8 items-center rounded-md border border-tabula-border bg-tabula-surface px-2 py-1 font-medium text-tabula-accent hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:opacity-50"
                                    @click="props.table.ai.resetAiActionDeselections()"
                                >
                                    {{ translate(props.table.schema.value, plugin.t, 'ai.actions.reset_deselections') }}
                                </button>
                            </template>

                            <select
                                data-tabula-ai-action-per-page
                                :value="props.table.ai.actionItemsPerPage.value"
                                :aria-label="translate(props.table.schema.value, plugin.t, 'pagination.rows_per_page')"
                                :disabled="isBusy"
                                class="min-h-8 rounded-md border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:opacity-50"
                                @change="onPerPageChange"
                            >
                                <option :value="25">25</option>
                                <option :value="50">50</option>
                                <option :value="100">100</option>
                            </select>
                        </div>
                    </div>

                    <div
                        :aria-busy="isLoadingItems ? 'true' : undefined"
                        class="relative max-h-72 overflow-auto rounded-md border border-tabula-border"
                    >
                        <table class="w-full border-collapse text-start text-xs">
                            <thead
                                class="sticky top-0 z-10 border-b border-tabula-border bg-tabula-surface-subtle text-[11px] font-semibold text-tabula-muted"
                            >
                                <tr>
                                    <th scope="col" class="w-10 px-3 py-2 text-start">
                                        <span class="sr-only">Selection</span>
                                    </th>
                                    <th
                                        v-for="col in proposal.affected_items.columns"
                                        :key="col.key"
                                        scope="col"
                                        class="px-3 py-2 text-start"
                                    >
                                        {{ col.label }}
                                    </th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-tabula-border bg-tabula-surface">
                                <tr v-if="proposal.affected_items.rows.length === 0">
                                    <td
                                        :colspan="proposal.affected_items.columns.length + 1"
                                        class="px-3 py-6 text-center text-tabula-muted"
                                    >
                                        No affected items match your search.
                                    </td>
                                </tr>
                                <tr
                                    v-for="(row, idx) in proposal.affected_items.rows"
                                    :key="row._key"
                                    :data-tabula-ai-affected-row="row._key"
                                    class="hover:bg-tabula-surface-subtle/50"
                                    :class="
                                        proposal.scope === 'bulk' && isRowDeselected(row._key)
                                            ? 'opacity-55'
                                            : ''
                                    "
                                >
                                    <td class="px-3 py-2">
                                        <input
                                            v-if="proposal.scope === 'bulk'"
                                            type="checkbox"
                                            :checked="!isRowDeselected(row._key)"
                                            :disabled="isSubmitting"
                                            :aria-label="`Include row ${describeRow(row, idx)}`"
                                            class="h-4 w-4 rounded border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                            @change="props.table.ai.toggleAiActionRow(row._key)"
                                        />
                                        <input
                                            v-else-if="proposal.requires_row_choice"
                                            type="radio"
                                            name="tabula-ai-target-row"
                                            :value="row._key"
                                            :checked="props.table.ai.actionSelectedRowKey.value === row._key"
                                            :disabled="isSubmitting"
                                            :aria-label="`Select row ${describeRow(row, idx)}`"
                                            class="h-4 w-4 border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                            @change="props.table.ai.selectAiActionSingleRow(row._key)"
                                        />
                                        <component
                                            :is="checkIcon"
                                            v-else
                                            class="h-4 w-4 text-emerald-600 dark:text-emerald-400"
                                        />
                                    </td>
                                    <td
                                        v-for="col in proposal.affected_items.columns"
                                        :key="col.key"
                                        class="px-3 py-2 text-start text-tabula-text"
                                    >
                                        {{ formatAffectedCell(row.cells[col.key]) }}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <div
                        data-tabula-ai-action-pagination
                        class="flex flex-wrap items-center justify-between gap-2 text-xs text-tabula-muted"
                    >
                        <span class="tabular-nums">
                            {{
                                translate(props.table.schema.value, plugin.t, 'ai.actions.showing_affected', {
                                    from: itemsFrom,
                                    to: itemsTo,
                                    total: proposal.affected_items.meta.total,
                                })
                            }}
                        </span>

                        <div class="flex items-center gap-1.5">
                            <button
                                type="button"
                                data-tabula-ai-action-prev-page
                                :disabled="proposal.affected_items.meta.page <= 1 || isBusy"
                                class="inline-flex min-h-8 items-center gap-1 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-50"
                                @click="props.table.ai.fetchAiActionItemsPage(proposal.affected_items.meta.page - 1)"
                            >
                                <component :is="chevronLeftIcon" class="h-3.5 w-3.5" />
                                <span>{{ translate(props.table.schema.value, plugin.t, 'pagination.previous') }}</span>
                            </button>

                            <span class="px-1.5 tabular-nums">
                                {{
                                    translate(props.table.schema.value, plugin.t, 'pagination.page_of', {
                                        page: proposal.affected_items.meta.page,
                                        last_page: proposal.affected_items.meta.last_page,
                                    })
                                }}
                            </span>

                            <button
                                type="button"
                                data-tabula-ai-action-next-page
                                :disabled="
                                    proposal.affected_items.meta.page >= proposal.affected_items.meta.last_page ||
                                    isBusy
                                "
                                class="inline-flex min-h-8 items-center gap-1 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-50"
                                @click="props.table.ai.fetchAiActionItemsPage(proposal.affected_items.meta.page + 1)"
                            >
                                <span>{{ translate(props.table.schema.value, plugin.t, 'pagination.next') }}</span>
                                <component :is="chevronRightIcon" class="h-3.5 w-3.5" />
                            </button>
                        </div>
                    </div>
                </section>

                <!-- Danger Confirmation Safeguard -->
                <section
                    v-if="proposal.requires_danger_ack"
                    data-tabula-ai-action-danger-ack
                    class="space-y-2.5 rounded-md border border-rose-300 bg-rose-50/80 p-3 text-xs text-rose-950 dark:border-rose-800/70 dark:bg-rose-950/35 dark:text-rose-100"
                >
                    <label class="flex cursor-pointer items-start gap-2">
                        <input
                            type="checkbox"
                            data-tabula-ai-action-danger-checkbox
                            :checked="props.table.ai.actionDangerAcknowledged.value"
                            :disabled="isSubmitting"
                            class="mt-0.5 h-4 w-4 shrink-0 rounded border-rose-400 text-tabula-danger focus-visible:outline-2 focus-visible:outline-tabula-danger"
                            @change="onDangerAckChange"
                        />
                        <span class="font-medium">
                            {{ translate(props.table.schema.value, plugin.t, 'ai.actions.danger_ack') }}
                        </span>
                    </label>

                    <div
                        v-if="proposal.danger_confirm_phrase !== null && proposal.danger_confirm_phrase !== ''"
                        class="flex flex-col gap-1"
                    >
                        <label
                            for="tabula-ai-action-danger-phrase-input"
                            class="font-medium"
                        >
                            {{
                                translate(props.table.schema.value, plugin.t, 'ai.actions.type_phrase', {
                                    phrase: proposal.danger_confirm_phrase,
                                })
                            }}
                        </label>
                        <input
                            id="tabula-ai-action-danger-phrase-input"
                            type="text"
                            data-tabula-ai-action-danger-phrase
                            :value="props.table.ai.actionDangerPhraseInput.value"
                            :placeholder="proposal.danger_confirm_phrase"
                            :disabled="isSubmitting"
                            autocomplete="off"
                            class="min-h-8 w-full max-w-xs rounded-md border border-rose-300 bg-tabula-surface px-2.5 py-1 text-xs text-tabula-text focus:border-tabula-danger focus-visible:outline-2 focus-visible:outline-tabula-danger dark:border-rose-700"
                            @input="onDangerPhraseInput"
                        />
                    </div>
                </section>
            </div>

            <!-- Sticky Footer -->
            <footer
                data-tabula-ai-action-footer
                class="flex shrink-0 flex-wrap items-center justify-end gap-2 border-t border-tabula-border bg-tabula-surface px-5 py-3.5"
            >
                <button
                    type="button"
                    data-tabula-ai-action-cancel
                    :disabled="isSubmitting"
                    class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3.5 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-50"
                    @click="onRequestClose"
                >
                    {{
                        proposal.confirm?.cancel_label ??
                        translate(props.table.schema.value, plugin.t, 'actions.cancel')
                    }}
                </button>

                <button
                    v-if="drift !== null"
                    type="button"
                    data-tabula-ai-action-footer-refresh
                    :disabled="isBusy"
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3.5 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-50"
                    @click="onRefreshClick"
                >
                    <component :is="refreshIcon" class="h-3.5 w-3.5" />
                    <span>{{ translate(props.table.schema.value, plugin.t, 'actions.refresh') }}</span>
                </button>

                <button
                    type="button"
                    data-tabula-ai-action-confirm
                    :disabled="!props.table.ai.canConfirmAiAction.value"
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md px-4 py-1.5 text-xs font-medium text-white hover:opacity-90 focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 disabled:cursor-not-allowed disabled:opacity-50"
                    :class="proposal.action_variant === 'danger' ? 'bg-tabula-danger' : 'bg-tabula-accent'"
                    @click="props.table.ai.confirmAiAction()"
                >
                    <span>{{ confirmButtonLabel }}</span>
                </button>
            </footer>
        </div>
    </div>
</template>

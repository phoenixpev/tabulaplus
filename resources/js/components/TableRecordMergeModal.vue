<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, nextTick, onScopeDispose, useId, useTemplateRef, watch } from 'vue'
import { useDialogFocusTrap } from '../composables/useDialogFocusTrap'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import { escapeSelectorAttr, isTypingTarget, resolveEffectiveDir } from '../utils/dom'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type { MergeFieldStrategy } from '../types/schema'
import type {
    MergeFieldChoicePayload,
    MergePreviewConflict,
    MergePreviewField,
    MergePreviewFieldValue,
    MergePreviewRecord,
} from '../types/wire'

const props = defineProps<{
    table: UseServerTableReturn<TCells>
    ui?: DataTableUiClasses | undefined
}>()

const plugin = useTabulaContext()
const merge = computed(() => props.table.merge ?? null)
const schema = computed(() => props.table.schema.value)

const closeIcon = computed(() => resolveIcon('x', plugin.icons))
const mergeIcon = computed(() => resolveIcon('gitMerge', plugin.icons))
const lockIcon = computed(() => resolveIcon('lock', plugin.icons))
const alertIcon = computed(() => resolveIcon('alertCircle', plugin.icons))
const refreshIcon = computed(() => resolveIcon('refresh', plugin.icons))
const checkIcon = computed(() => resolveIcon('check', plugin.icons))

const modalRef = useTemplateRef<HTMLElement>('modalEl')
const radioGroupBaseId = useId()

const isOpen = computed<boolean>(() => Boolean(merge.value?.isOpen.value))
const isCommitting = computed<boolean>(() => Boolean(merge.value?.isCommitting.value))
const isLoadingPreview = computed<boolean>(() => Boolean(merge.value?.isLoadingPreview.value))
const preview = computed(() => merge.value?.preview.value ?? null)
const activeAction = computed(() => merge.value?.action.value ?? null)
const previewError = computed(() => merge.value?.previewError.value ?? null)
const commitError = computed(() => merge.value?.commitError.value ?? null)
const conflictState = computed(() => merge.value?.conflictState.value ?? null)
const differencesOnly = computed<boolean>(() => Boolean(merge.value?.differencesOnly.value))
const activeMasterKey = computed<string | null>(
    () => merge.value?.masterKey.value ?? preview.value?.master_key ?? null,
)
const dangerPhrase = computed<string | null>(() => merge.value?.dangerConfirmPhrase.value ?? null)
const canSubmitCommit = computed<boolean>(() => Boolean(merge.value?.canSubmitCommit.value))

function handleRequestClose(): void {
    if (isCommitting.value) {
        return
    }
    props.table.closeMergeModal?.()
}

useDialogFocusTrap(isOpen, modalRef, handleRequestClose)

watch(
    isOpen,
    (open) => {
        props.table.registerActiveOverlay('merge-modal', open)
    },
    { immediate: true },
)

onScopeDispose(() => {
    props.table.registerActiveOverlay('merge-modal', false)
})

const modalTitle = computed<string>(() => {
    const label = activeAction.value?.label?.trim()
    return label && label !== ''
        ? label
        : translate(schema.value, plugin.t, 'merge.title')
})

const selectedRecordCount = computed<number>(
    () => preview.value?.records.length ?? merge.value?.selectedRows.value.length ?? 0,
)

const displayedFields = computed<readonly MergePreviewField[]>(() => {
    const fields = preview.value?.fields ?? []
    if (!differencesOnly.value) {
        return fields
    }
    return fields.filter((field) => field.has_difference)
})

const fieldIndexByKey = computed<ReadonlyMap<string, number>>(() => {
    const fields = preview.value?.fields ?? []
    const map = new Map<string, number>()
    fields.forEach((field, index) => {
        map.set(field.key, index)
    })
    return map
})

function masterRadioId(recIdx: number): string {
    return `${radioGroupBaseId}-master-${recIdx}`
}

function fieldRadioIndex(fieldKey: string): number {
    return fieldIndexByKey.value.get(fieldKey) ?? -1
}

function cellRadioId(fieldKey: string, recIdx: number): string {
    return `${radioGroupBaseId}-f-${fieldRadioIndex(fieldKey)}-r-${recIdx}`
}

function strategyRadioId(fieldKey: string): string {
    return `${radioGroupBaseId}-f-${fieldRadioIndex(fieldKey)}-strategy`
}

function customRadioId(fieldKey: string): string {
    return `${radioGroupBaseId}-f-${fieldRadioIndex(fieldKey)}-custom`
}

const masterRadioOwns = computed<string>(() => {
    const records = preview.value?.records ?? []
    return records.map((_record, recIdx) => masterRadioId(recIdx)).join(' ')
})

function fieldRadioOwns(field: MergePreviewField): string {
    const records = preview.value?.records ?? []
    const ids = records.map((_record, recIdx) => cellRadioId(field.key, recIdx))
    if (field.strategy !== 'pick') {
        ids.push(strategyRadioId(field.key))
    }
    if (field.allow_custom_input) {
        ids.push(customRadioId(field.key))
    }
    return ids.join(' ')
}

interface FieldRadioGroupEntry {
    key: string
    label: string
    owns: string
}

const fieldRadioGroups = computed<readonly FieldRadioGroupEntry[]>(() =>
    displayedFields.value.flatMap((field) => {
        const owns = fieldRadioOwns(field)
        return owns !== '' ? [{ key: field.key, label: field.label, owns }] : []
    }),
)

const blockerConflicts = computed<readonly MergePreviewConflict[]>(() =>
    (preview.value?.conflicts ?? []).filter((item) => item.severity === 'blocker'),
)

const warningConflicts = computed<readonly MergePreviewConflict[]>(() =>
    (preview.value?.conflicts ?? []).filter((item) => item.severity === 'warning'),
)

const activeMasterLabel = computed<string>(() => {
    const records = preview.value?.records ?? []
    const matched = records.find((rec) => rec._key === activeMasterKey.value)
    return matched?.display_label ?? activeMasterKey.value ?? ''
})

const impactSummaryText = computed<string>(() => {
    const currentPreview = preview.value
    if (!currentPreview) {
        return ''
    }
    const nonZeroImpacts = currentPreview.relation_impacts.filter((item) => item.count > 0)
    if (nonZeroImpacts.length === 0) {
        const noneText = translate(schema.value, plugin.t, 'merge.reparent_none')
        return `${noneText} ${currentPreview.disposition.summary}`.trim()
    }
    const relationsList = nonZeroImpacts
        .map((item) => `${item.count} ${item.label}`)
        .join(', ')
    return translate(schema.value, plugin.t, 'merge.impact_summary', {
        relations: relationsList,
        master: activeMasterLabel.value,
        disposition: currentPreview.disposition.summary,
    })
})

const politeStatusText = computed<string>(() => {
    if (isCommitting.value) {
        return translate(schema.value, plugin.t, 'merge.committing')
    }
    if (isLoadingPreview.value) {
        return translate(schema.value, plugin.t, 'merge.loading_preview')
    }
    if (preview.value !== null) {
        return translate(schema.value, plugin.t, 'merge.preview_updated', {
            summary: impactSummaryText.value,
        })
    }
    return ''
})

const commitButtonLabel = computed<string>(() => {
    if (isCommitting.value) {
        return translate(schema.value, plugin.t, 'merge.committing')
    }
    if (preview.value?.requires_approval) {
        return translate(schema.value, plugin.t, 'merge.submit_for_approval')
    }
    return translate(schema.value, plugin.t, 'merge.submit_commit')
})

function strategyLabel(strategy: MergeFieldStrategy): string {
    return translate(schema.value, plugin.t, `merge.strategy_${strategy}`)
}

function isMasterRecord(record: MergePreviewRecord): boolean {
    if (activeMasterKey.value !== null) {
        return record._key === activeMasterKey.value
    }
    return record.is_master
}

function getFieldChoice(field: MergePreviewField): MergeFieldChoicePayload {
    const localChoice = merge.value?.fieldChoices.value[field.key]
    if (localChoice !== undefined) {
        return localChoice
    }
    return {
        source: field.selected_source,
        ...(field.selected_row_key !== null ? { row_key: field.selected_row_key } : {}),
        ...(field.selected_source === 'custom' ? { value: field.resolved_value } : {}),
    }
}

function isRowCellSelected(field: MergePreviewField, rowKey: string): boolean {
    const choice = getFieldChoice(field)
    return choice.source === 'row' && choice.row_key === rowKey
}

function isStrategySelected(field: MergePreviewField): boolean {
    return getFieldChoice(field).source === 'strategy'
}

function isCustomSelected(field: MergePreviewField): boolean {
    return getFieldChoice(field).source === 'custom'
}

function masterOptionAriaLabel(record: MergePreviewRecord): string {
    const parts = [
        `${translate(schema.value, plugin.t, 'merge.select_master')}: ${record.display_label}`,
    ]
    if (isMasterRecord(record)) {
        parts.push(translate(schema.value, plugin.t, 'merge.master_badge'))
    }
    if (record.is_recommended_master) {
        parts.push(translate(schema.value, plugin.t, 'merge.recommended_badge'))
    }
    if (record.lock_holder !== null) {
        parts.push(
            translate(schema.value, plugin.t, 'merge.locked_badge', {
                name: record.lock_holder.name,
            }),
        )
    }
    return parts.join(', ')
}

function getRowCellValue(field: MergePreviewField, rowKey: string): MergePreviewFieldValue {
    const entry = field.values_by_row[rowKey]
    if (entry !== undefined) {
        return entry
    }
    return {
        raw: null,
        display: translate(schema.value, plugin.t, 'merge.empty_value'),
        is_empty: true,
    }
}

function getRowCellDisplayText(field: MergePreviewField, rowKey: string): string {
    const cell = getRowCellValue(field, rowKey)
    return cell.is_empty
        ? translate(schema.value, plugin.t, 'merge.empty_value')
        : cell.display
}

function cellOptionAriaLabel(field: MergePreviewField, record: MergePreviewRecord): string {
    return `${field.label}: ${record.display_label} — ${getRowCellDisplayText(field, record._key)}`
}

function getCellRadioTabIndex(field: MergePreviewField, rowKey: string, colIndex: number): number {
    if (isRowCellSelected(field, rowKey)) {
        return 0
    }
    const choice = getFieldChoice(field)
    const hasStrategyRadio = field.strategy !== 'pick' && isStrategySelected(field)
    const hasCustomRadio = field.allow_custom_input && isCustomSelected(field)
    if (choice.source === 'row' && !preview.value?.records.some((r) => r._key === choice.row_key)) {
        return colIndex === 0 ? 0 : -1
    }
    if (choice.source !== 'row' && !hasStrategyRadio && !hasCustomRadio && colIndex === 0) {
        return 0
    }
    return -1
}

function getCustomInputValue(field: MergePreviewField): string {
    const choice = getFieldChoice(field)
    const rawVal = choice.source === 'custom' ? choice.value : field.resolved_value
    if (rawVal === null || rawVal === undefined) {
        return ''
    }
    return Array.isArray(rawVal) ? rawVal.join(', ') : String(rawVal)
}

function fieldValidationErrors(field: MergePreviewField): string[] {
    const commitFieldErrs = merge.value?.fieldErrors.value[field.key] ?? []
    const combined = [...field.validation_errors, ...commitFieldErrs]
    return Array.from(new Set(combined))
}

const confirmPhraseErrors = computed<string[]>(
    () => merge.value?.fieldErrors.value['confirm_phrase'] ?? [],
)

function onToggleDifferences(event: Event): void {
    const target = event.target
    if (target instanceof HTMLInputElement) {
        merge.value?.setDifferencesOnly(target.checked)
    }
}

function activateCustomField(field: MergePreviewField): void {
    const currentChoice = getFieldChoice(field)
    const initialValue =
        currentChoice.source === 'custom'
            ? (currentChoice.value ?? '')
            : (field.resolved_value ?? '')
    merge.value?.setCustomFieldValue(field.key, initialValue)
    void nextTick(() => {
        const input = modalRef.value?.querySelector<HTMLInputElement>(
            `[data-tabula-merge-custom-input="${escapeSelectorAttr(field.key)}"]`,
        )
        input?.focus()
    })
}

function onCustomValueInput(fieldKey: string, event: Event): void {
    const target = event.target
    if (target instanceof HTMLInputElement) {
        merge.value?.setCustomFieldValue(fieldKey, target.value)
    }
}

function onConfirmPhraseInput(event: Event): void {
    const target = event.target
    if (target instanceof HTMLInputElement) {
        merge.value?.setConfirmPhrase(target.value)
    }
}

const approvalNoteValue = computed<string>({
    get: () => merge.value?.approvalNote.value ?? '',
    set: (value: string) => {
        merge.value?.setApprovalNote(value)
    },
})

function navigateRadiogroup(event: KeyboardEvent): void {
    const targetNode = event.target
    if (
        targetNode instanceof HTMLInputElement ||
        targetNode instanceof HTMLTextAreaElement ||
        targetNode instanceof HTMLSelectElement ||
        (targetNode instanceof HTMLElement && targetNode.isContentEditable) ||
        isTypingTarget(targetNode)
    ) {
        return
    }
    const activeRadio =
        targetNode instanceof Element ? targetNode.closest<HTMLElement>('[role="radio"]') : null
    if (activeRadio === null) {
        return
    }

    const key = event.key
    const isRtl = schema.value.dir === 'rtl'
    let delta = 0
    if (key === 'ArrowRight') {
        delta = isRtl ? -1 : 1
    } else if (key === 'ArrowLeft') {
        delta = isRtl ? 1 : -1
    } else if (key === 'ArrowDown') {
        delta = 1
    } else if (key === 'ArrowUp') {
        delta = -1
    } else if (key !== 'Home' && key !== 'End') {
        return
    }

    const groupEl = event.currentTarget
    if (!(groupEl instanceof HTMLElement)) {
        return
    }
    const radios = Array.from(
        groupEl.querySelectorAll<HTMLElement>('[role="radio"]:not([disabled])'),
    )
    const currentIndex = radios.indexOf(activeRadio)
    if (radios.length === 0 || currentIndex < 0) {
        return
    }

    let nextIndex = 0
    if (key === 'Home') {
        nextIndex = 0
    } else if (key === 'End') {
        nextIndex = radios.length - 1
    } else {
        nextIndex = (currentIndex + delta + radios.length) % radios.length
    }

    const nextRadio = radios[nextIndex]
    if (nextRadio) {
        event.preventDefault()
        nextRadio.focus()
        nextRadio.click()
    }
}
</script>

<template>
    <div
        v-if="isOpen"
        data-tabula-merge-modal
        class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4"
        @click.self="handleRequestClose"
        @keydown.escape.prevent.stop="handleRequestClose"
    >
        <div
            ref="modalEl"
            role="dialog"
            aria-modal="true"
            aria-labelledby="tabula-merge-title"
            :dir="resolveEffectiveDir(schema.dir)"
            class="flex max-h-[90vh] w-full max-w-5xl flex-col overflow-hidden rounded-tabula border border-tabula-border bg-tabula-surface text-start text-tabula-text shadow-2xl"
            :class="props.ui?.mergeModal"
        >
            <!-- Live Announcements -->
            <p class="sr-only" role="status" aria-live="polite">
                {{ politeStatusText }}
            </p>

            <!-- Header -->
            <header class="flex shrink-0 flex-wrap items-center justify-between gap-3 border-b border-tabula-border px-5 py-3.5">
                <div class="flex flex-wrap items-center gap-2.5">
                    <component :is="mergeIcon" class="h-4 w-4 text-tabula-accent" />
                    <h3 id="tabula-merge-title" class="text-base font-semibold text-tabula-text">
                        {{ modalTitle }}
                    </h3>
                    <span class="inline-flex items-center rounded-full bg-tabula-surface-subtle px-2.5 py-0.5 text-xs font-medium text-tabula-muted ring-1 ring-tabula-border">
                        {{
                            translate(schema, plugin.t, 'merge.selected_count', {
                                count: selectedRecordCount,
                            })
                        }}
                    </span>
                    <span
                        v-if="isLoadingPreview"
                        class="inline-flex items-center gap-1 text-xs text-tabula-muted"
                    >
                        {{ translate(schema, plugin.t, 'merge.loading_preview') }}
                    </span>
                </div>

                <div class="flex items-center gap-3">
                    <label class="inline-flex cursor-pointer items-center gap-2 text-xs font-medium text-tabula-text">
                        <input
                            type="checkbox"
                            data-tabula-merge-diff-toggle
                            :checked="differencesOnly"
                            :disabled="isCommitting"
                            class="h-4 w-4 rounded border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @change="onToggleDifferences"
                        />
                        <span>{{ translate(schema, plugin.t, 'merge.show_differences') }}</span>
                    </label>

                    <button
                        type="button"
                        data-tabula-merge-close
                        :disabled="isCommitting"
                        :aria-label="translate(schema, plugin.t, 'actions.close')"
                        class="inline-flex min-h-8 min-w-8 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-50"
                        @click="handleRequestClose"
                    >
                        <component :is="closeIcon" class="h-4 w-4" />
                    </button>
                </div>
            </header>

            <!-- Scrollable Body -->
            <div class="flex-1 space-y-5 overflow-auto p-4 sm:p-5">
                <!-- Preview Error -->
                <div
                    v-if="previewError !== null"
                    role="alert"
                    aria-live="assertive"
                    class="flex flex-wrap items-center justify-between gap-3 rounded-md border border-rose-300 bg-rose-50 px-3.5 py-2.5 text-xs text-rose-900 dark:border-rose-800 dark:bg-rose-950/40 dark:text-rose-200"
                >
                    <div class="flex items-center gap-2">
                        <component :is="alertIcon" class="h-4 w-4 shrink-0" />
                        <span>{{ previewError }}</span>
                    </div>
                    <button
                        type="button"
                        data-tabula-merge-refresh-preview
                        :disabled="isLoadingPreview || isCommitting"
                        class="inline-flex min-h-7 items-center gap-1.5 rounded border border-rose-400 bg-tabula-surface px-2.5 py-1 text-xs font-medium text-rose-800 hover:bg-rose-100 focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:opacity-50 dark:border-rose-700 dark:text-rose-200 dark:hover:bg-rose-950"
                        @click="merge?.refreshPreviewNow()"
                    >
                        <component :is="refreshIcon" class="h-3.5 w-3.5" />
                        <span>{{ translate(schema, plugin.t, 'merge.refresh_preview') }}</span>
                    </button>
                </div>

                <!-- Field & Master Resolution Matrix -->
                <div v-if="preview !== null" class="overflow-x-auto rounded-md border border-tabula-border">
                    <table
                        data-tabula-merge-table
                        class="w-full border-collapse text-start text-xs"
                    >
                        <thead>
                            <tr
                                class="border-b border-tabula-border bg-tabula-surface-subtle align-top"
                                @keydown="navigateRadiogroup"
                            >
                                <th
                                    scope="col"
                                    class="min-w-40 px-3 py-2.5 text-start font-semibold text-tabula-muted"
                                >
                                    <div>{{ translate(schema, plugin.t, 'merge.field_column') }}</div>
                                    <div class="mt-0.5 text-[11px] font-normal text-tabula-muted">
                                        {{ translate(schema, plugin.t, 'merge.select_master') }}
                                    </div>
                                </th>

                                <th
                                    v-for="(record, recIdx) in preview.records"
                                    :key="record._key"
                                    scope="col"
                                    class="min-w-44 px-3 py-2.5 text-start font-semibold text-tabula-text"
                                >
                                    <button
                                        :id="masterRadioId(recIdx)"
                                        type="button"
                                        :data-tabula-merge-master-option="record._key"
                                        role="radio"
                                        :aria-checked="isMasterRecord(record) ? 'true' : 'false'"
                                        :aria-label="masterOptionAriaLabel(record)"
                                        :tabindex="isMasterRecord(record) || (activeMasterKey === null && recIdx === 0) ? 0 : -1"
                                        :disabled="isCommitting"
                                        class="flex w-full flex-col items-start gap-1.5 rounded-md border p-2.5 text-start transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-60"
                                        :class="
                                            isMasterRecord(record)
                                                ? 'border-tabula-accent bg-tabula-accent/10 ring-2 ring-tabula-accent'
                                                : 'border-tabula-border bg-tabula-surface hover:bg-tabula-surface-subtle'
                                        "
                                        @click="merge?.selectMaster(record._key)"
                                    >
                                        <span class="font-semibold text-tabula-text">
                                            {{ record.display_label }}
                                        </span>

                                        <span class="flex flex-wrap items-center gap-1">
                                            <span
                                                v-if="isMasterRecord(record)"
                                                class="inline-flex items-center rounded-full bg-tabula-accent px-2 py-0.5 text-[10px] font-semibold text-white"
                                            >
                                                {{ translate(schema, plugin.t, 'merge.master_badge') }}
                                            </span>
                                            <span
                                                v-if="record.is_recommended_master"
                                                class="inline-flex items-center rounded-full bg-emerald-100 px-2 py-0.5 text-[10px] font-medium text-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300"
                                            >
                                                {{ translate(schema, plugin.t, 'merge.recommended_badge') }}
                                            </span>
                                            <span
                                                v-if="record.lock_holder !== null"
                                                class="inline-flex items-center gap-1 rounded-full bg-rose-100 px-2 py-0.5 text-[10px] font-medium text-rose-800 dark:bg-rose-950/60 dark:text-rose-200"
                                            >
                                                <component :is="lockIcon" class="h-3 w-3" />
                                                <span>
                                                    {{
                                                        translate(schema, plugin.t, 'merge.locked_badge', {
                                                            name: record.lock_holder.name,
                                                        })
                                                    }}
                                                </span>
                                            </span>
                                        </span>
                                    </button>
                                </th>

                                <th
                                    scope="col"
                                    class="min-w-48 border-s border-tabula-border px-3 py-2.5 text-start font-semibold text-tabula-text"
                                >
                                    {{ translate(schema, plugin.t, 'merge.surviving_result') }}
                                </th>
                            </tr>
                        </thead>

                        <tbody class="divide-y divide-tabula-border">
                            <tr v-if="displayedFields.length === 0">
                                <td
                                    :colspan="preview.records.length + 2"
                                    class="px-3 py-6 text-center text-xs text-tabula-muted"
                                >
                                    {{ translate(schema, plugin.t, 'merge.no_differences') }}
                                </td>
                            </tr>

                            <template v-else>
                                <tr
                                    v-for="field in displayedFields"
                                    :key="field.key"
                                    :data-tabula-merge-field="field.key"
                                    :data-tabula-merge-diff="field.has_difference ? 'true' : 'false'"
                                    :class="
                                        field.has_difference
                                            ? 'bg-amber-50/60 dark:bg-amber-950/20'
                                            : ''
                                    "
                                    @keydown="navigateRadiogroup"
                                >
                                    <th
                                        scope="row"
                                        class="px-3 py-2.5 align-top text-start font-medium text-tabula-text"
                                    >
                                        <div class="flex flex-wrap items-center gap-1.5">
                                            <span>{{ field.label }}</span>
                                            <span class="inline-flex items-center rounded bg-tabula-surface-subtle px-1.5 py-0.5 text-[10px] font-medium text-tabula-muted ring-1 ring-tabula-border">
                                                {{ strategyLabel(field.strategy) }}
                                            </span>
                                        </div>
                                    </th>

                                    <td
                                        v-for="(record, recIdx) in preview.records"
                                        :key="`${field.key}:${record._key}`"
                                        class="px-3 py-2 align-top"
                                    >
                                        <button
                                            :id="cellRadioId(field.key, recIdx)"
                                            type="button"
                                            :data-tabula-merge-cell="`${field.key}:${record._key}`"
                                            role="radio"
                                            :aria-checked="isRowCellSelected(field, record._key) ? 'true' : 'false'"
                                            :aria-label="cellOptionAriaLabel(field, record)"
                                            :tabindex="getCellRadioTabIndex(field, record._key, recIdx)"
                                            :disabled="isCommitting"
                                            class="flex min-h-8 w-full items-start justify-between gap-2 rounded-md border px-2.5 py-1.5 text-start transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-60"
                                            :class="
                                                isRowCellSelected(field, record._key)
                                                    ? 'border-tabula-accent bg-tabula-accent/10 ring-2 ring-tabula-accent'
                                                    : 'border-tabula-border bg-tabula-surface hover:bg-tabula-surface-subtle'
                                            "
                                            @click="merge?.pickFieldFromRow(field.key, record._key)"
                                        >
                                            <span
                                                class="break-words"
                                                :class="
                                                    getRowCellValue(field, record._key).is_empty
                                                        ? 'text-tabula-muted'
                                                        : 'text-tabula-text'
                                                "
                                            >
                                                {{ getRowCellDisplayText(field, record._key) }}
                                            </span>
                                            <component
                                                :is="checkIcon"
                                                v-if="isRowCellSelected(field, record._key)"
                                                class="mt-0.5 h-3.5 w-3.5 shrink-0 text-tabula-accent"
                                            />
                                        </button>
                                    </td>

                                    <td class="border-s border-tabula-border px-3 py-2 align-top">
                                        <div class="space-y-1.5">
                                            <div
                                                class="break-words font-medium"
                                                :class="
                                                    field.resolved_display === ''
                                                        ? 'text-tabula-muted'
                                                        : 'text-tabula-text'
                                                "
                                            >
                                                {{
                                                    field.resolved_display !== ''
                                                        ? field.resolved_display
                                                        : translate(schema, plugin.t, 'merge.empty_value')
                                                }}
                                            </div>

                                            <div
                                                v-if="field.strategy !== 'pick' || field.allow_custom_input"
                                                class="flex flex-wrap items-center gap-1.5"
                                            >
                                                <button
                                                    v-if="field.strategy !== 'pick'"
                                                    :id="strategyRadioId(field.key)"
                                                    type="button"
                                                    :data-tabula-merge-strategy-option="field.key"
                                                    role="radio"
                                                    :aria-checked="isStrategySelected(field) ? 'true' : 'false'"
                                                    :aria-label="`${field.label}: ${translate(schema, plugin.t, 'merge.use_strategy_option')} (${strategyLabel(field.strategy)})`"
                                                    :tabindex="isStrategySelected(field) ? 0 : -1"
                                                    :disabled="isCommitting"
                                                    class="inline-flex min-h-6 items-center rounded border px-2 py-0.5 text-[11px] font-medium focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:opacity-50"
                                                    :class="
                                                        isStrategySelected(field)
                                                            ? 'border-tabula-accent bg-tabula-accent/10 text-tabula-accent ring-1 ring-tabula-accent'
                                                            : 'border-tabula-border bg-tabula-surface text-tabula-muted hover:text-tabula-text'
                                                    "
                                                    @click="merge?.useFieldStrategy(field.key)"
                                                >
                                                    {{ translate(schema, plugin.t, 'merge.use_strategy_option') }}
                                                </button>

                                                <button
                                                    v-if="field.allow_custom_input"
                                                    :id="customRadioId(field.key)"
                                                    type="button"
                                                    :data-tabula-merge-custom-toggle="field.key"
                                                    role="radio"
                                                    :aria-checked="isCustomSelected(field) ? 'true' : 'false'"
                                                    :aria-label="`${field.label}: ${translate(schema, plugin.t, 'merge.custom_value_option')}`"
                                                    :tabindex="isCustomSelected(field) ? 0 : -1"
                                                    :disabled="isCommitting"
                                                    class="inline-flex min-h-6 items-center rounded border px-2 py-0.5 text-[11px] font-medium focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:opacity-50"
                                                    :class="
                                                        isCustomSelected(field)
                                                            ? 'border-tabula-accent bg-tabula-accent/10 text-tabula-accent ring-1 ring-tabula-accent'
                                                            : 'border-tabula-border bg-tabula-surface text-tabula-muted hover:text-tabula-text'
                                                    "
                                                    @click="activateCustomField(field)"
                                                >
                                                    {{ translate(schema, plugin.t, 'merge.custom_value_option') }}
                                                </button>
                                            </div>

                                            <input
                                                v-if="field.allow_custom_input && isCustomSelected(field)"
                                                type="text"
                                                :data-tabula-merge-custom-input="field.key"
                                                :value="getCustomInputValue(field)"
                                                :placeholder="translate(schema, plugin.t, 'merge.custom_value_placeholder')"
                                                :aria-label="`${field.label} — ${translate(schema, plugin.t, 'merge.custom_value_option')}`"
                                                :aria-invalid="fieldValidationErrors(field).length > 0 ? 'true' : undefined"
                                                :aria-describedby="fieldValidationErrors(field).length > 0 ? `tabula-merge-err-${field.key}` : undefined"
                                                :disabled="isCommitting"
                                                class="min-h-7 w-full rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:opacity-50"
                                                @input="onCustomValueInput(field.key, $event)"
                                            />

                                            <div
                                                v-if="fieldValidationErrors(field).length > 0"
                                                :id="`tabula-merge-err-${field.key}`"
                                                class="space-y-0.5"
                                            >
                                                <p
                                                    v-for="(errMsg, errIdx) in fieldValidationErrors(field)"
                                                    :key="`${field.key}:err:${errIdx}`"
                                                    class="text-[11px] font-medium text-rose-600 dark:text-rose-400"
                                                >
                                                    {{ errMsg }}
                                                </p>
                                            </div>
                                        </div>
                                    </td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                    <!-- WAI-ARIA 1.2 radiogroup ownership preserving native table/tr semantics -->
                    <div class="sr-only">
                        <div
                            v-if="preview.records.length > 0"
                            role="radiogroup"
                            :aria-label="translate(schema, plugin.t, 'merge.select_master')"
                            :aria-owns="masterRadioOwns"
                        ></div>
                        <div
                            v-for="group in fieldRadioGroups"
                            :key="`rg:${group.key}`"
                            role="radiogroup"
                            :aria-label="group.label"
                            :aria-owns="group.owns"
                        ></div>
                    </div>
                </div>

                <!-- Impact & Guardrails Panel -->
                <section
                    v-if="preview !== null"
                    data-tabula-merge-impact
                    class="space-y-3 rounded-md border border-tabula-border bg-tabula-surface-subtle/50 p-4 text-xs"
                >
                    <div class="space-y-1">
                        <h4 class="text-xs font-semibold text-tabula-text">
                            {{ translate(schema, plugin.t, 'merge.impact_heading') }}
                        </h4>
                        <p class="text-tabula-text">
                            {{ impactSummaryText }}
                        </p>
                    </div>

                    <div
                        v-if="preview.relation_impacts.length > 0"
                        class="flex flex-wrap items-center gap-2"
                    >
                        <span
                            v-for="impact in preview.relation_impacts"
                            :key="impact.relation"
                            :title="impact.description ?? undefined"
                            class="inline-flex items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs text-tabula-text"
                        >
                            <span>{{ impact.label }}:</span>
                            <strong class="font-mono tabular-nums">+{{ impact.count }}</strong>
                            <span
                                v-if="impact.overlap_count > 0"
                                class="rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-medium text-amber-800 dark:bg-amber-950/60 dark:text-amber-300"
                            >
                                {{
                                    translate(schema, plugin.t, 'merge.overlap_deduplicated', {
                                        count: impact.overlap_count,
                                    })
                                }}
                            </span>
                        </span>
                    </div>

                    <!-- Assertive Alerts Region -->
                    <div aria-live="assertive" class="space-y-2">
                        <!-- Row Lock Alerts -->
                        <div
                            v-for="lock in preview.locks"
                            :key="`lock:${lock.row_key}`"
                            role="alert"
                            class="flex items-start gap-2 rounded-md border border-rose-300 bg-rose-50 px-3 py-2 text-xs text-rose-900 dark:border-rose-800 dark:bg-rose-950/40 dark:text-rose-200"
                        >
                            <component :is="lockIcon" class="mt-0.5 h-3.5 w-3.5 shrink-0" />
                            <span>
                                {{
                                    translate(schema, plugin.t, 'merge.locked_by', {
                                        record: lock.display_label,
                                        name: lock.locked_by.name,
                                        expires: lock.locked_by.expires_at,
                                    })
                                }}
                            </span>
                        </div>

                        <!-- Blocker Conflicts -->
                        <div
                            v-for="(conflict, idx) in blockerConflicts"
                            :key="`blocker:${conflict.code}:${idx}`"
                            role="alert"
                            class="flex items-start gap-2 rounded-md border border-rose-300 bg-rose-50 px-3 py-2 text-xs text-rose-900 dark:border-rose-800 dark:bg-rose-950/40 dark:text-rose-200"
                        >
                            <component :is="alertIcon" class="mt-0.5 h-3.5 w-3.5 shrink-0" />
                            <span>{{ conflict.message }}</span>
                        </div>

                        <!-- Warning Conflicts -->
                        <div
                            v-for="(conflict, idx) in warningConflicts"
                            :key="`warning:${conflict.code}:${idx}`"
                            class="flex items-start gap-2 rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-xs text-amber-900 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-200"
                        >
                            <component :is="alertIcon" class="mt-0.5 h-3.5 w-3.5 shrink-0" />
                            <span>{{ conflict.message }}</span>
                        </div>

                        <!-- 409 Conflict Recovery Banner -->
                        <div
                            v-if="conflictState !== null"
                            role="alert"
                            class="flex flex-wrap items-center justify-between gap-2 rounded-md border border-rose-300 bg-rose-50 px-3 py-2.5 text-xs text-rose-900 dark:border-rose-800 dark:bg-rose-950/40 dark:text-rose-200"
                        >
                            <div class="flex items-start gap-2">
                                <component :is="alertIcon" class="mt-0.5 h-4 w-4 shrink-0" />
                                <span>{{ conflictState.message }}</span>
                            </div>
                            <button
                                type="button"
                                data-tabula-merge-refresh-preview
                                :disabled="isLoadingPreview || isCommitting"
                                class="inline-flex min-h-7 items-center gap-1.5 rounded border border-rose-400 bg-tabula-surface px-2.5 py-1 text-xs font-medium text-rose-800 hover:bg-rose-100 focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:opacity-50 dark:border-rose-700 dark:text-rose-200 dark:hover:bg-rose-950"
                                @click="merge?.refreshPreviewNow()"
                            >
                                <component :is="refreshIcon" class="h-3.5 w-3.5" />
                                <span>{{ translate(schema, plugin.t, 'merge.refresh_preview') }}</span>
                            </button>
                        </div>

                        <!-- Commit Error Banner -->
                        <div
                            v-if="commitError !== null"
                            role="alert"
                            class="flex items-start gap-2 rounded-md border border-rose-300 bg-rose-50 px-3 py-2 text-xs text-rose-900 dark:border-rose-800 dark:bg-rose-950/40 dark:text-rose-200"
                        >
                            <component :is="alertIcon" class="mt-0.5 h-3.5 w-3.5 shrink-0" />
                            <span>{{ commitError }}</span>
                        </div>
                    </div>

                    <!-- Optional FEAT-03 Approval Notice & Note -->
                    <div
                        v-if="preview.requires_approval"
                        data-tabula-merge-approval-notice
                        class="space-y-2 rounded-md border border-sky-300 bg-sky-50/70 p-3 text-xs text-sky-900 dark:border-sky-800 dark:bg-sky-950/30 dark:text-sky-200"
                    >
                        <p class="font-medium">
                            {{ translate(schema, plugin.t, 'merge.approval_required_notice') }}
                        </p>
                        <p v-if="preview.approval_chain !== null" class="text-[11px] opacity-90">
                            {{
                                translate(schema, plugin.t, 'merge.approval_chain_meta', {
                                    chain: preview.approval_chain.key,
                                    stages: preview.approval_chain.stages_count,
                                })
                            }}
                        </p>
                        <div class="space-y-1">
                            <label for="tabula-merge-approval-note" class="block font-medium">
                                {{ translate(schema, plugin.t, 'merge.approval_note_label') }}
                            </label>
                            <textarea
                                id="tabula-merge-approval-note"
                                v-model="approvalNoteValue"
                                data-tabula-merge-approval-note
                                rows="2"
                                :placeholder="translate(schema, plugin.t, 'merge.approval_note_placeholder')"
                                :disabled="isCommitting"
                                class="w-full rounded-md border border-sky-300 bg-tabula-surface px-2.5 py-1.5 text-xs text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:opacity-50 dark:border-sky-700"
                            ></textarea>
                        </div>
                    </div>

                    <!-- Optional Danger Confirm Phrase -->
                    <div
                        v-if="dangerPhrase !== null && dangerPhrase !== ''"
                        class="space-y-1.5 rounded-md border border-rose-300 bg-rose-50/60 p-3 text-xs text-rose-900 dark:border-rose-800 dark:bg-rose-950/30 dark:text-rose-200"
                    >
                        <p v-if="preview.danger_confirm?.title" class="font-semibold">
                            {{ preview.danger_confirm.title }}
                        </p>
                        <p v-if="preview.danger_confirm?.message">
                            {{ preview.danger_confirm.message }}
                        </p>
                        <label for="tabula-merge-confirm-input" class="block font-medium">
                            {{
                                translate(schema, plugin.t, 'merge.danger_confirm_label', {
                                    phrase: dangerPhrase,
                                })
                            }}
                        </label>
                        <input
                            id="tabula-merge-confirm-input"
                            type="text"
                            data-tabula-merge-confirm-input
                            :value="merge?.confirmPhrase.value ?? ''"
                            :placeholder="dangerPhrase"
                            :aria-invalid="confirmPhraseErrors.length > 0 ? 'true' : undefined"
                            :aria-describedby="confirmPhraseErrors.length > 0 ? 'tabula-merge-confirm-err' : undefined"
                            :disabled="isCommitting"
                            autocomplete="off"
                            class="min-h-8 w-full max-w-xs rounded-md border border-rose-300 bg-tabula-surface px-2.5 py-1 text-xs text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:opacity-50 dark:border-rose-700"
                            @input="onConfirmPhraseInput"
                        />
                        <div
                            v-if="confirmPhraseErrors.length > 0"
                            id="tabula-merge-confirm-err"
                            class="space-y-0.5"
                        >
                            <p
                                v-for="(errMsg, errIdx) in confirmPhraseErrors"
                                :key="`confirm_phrase:err:${errIdx}`"
                                class="text-[11px] font-medium text-rose-600 dark:text-rose-400"
                            >
                                {{ errMsg }}
                            </p>
                        </div>
                    </div>
                </section>
            </div>

            <!-- Footer -->
            <footer class="flex shrink-0 flex-wrap items-center justify-end gap-2 border-t border-tabula-border bg-tabula-surface px-5 py-3.5">
                <button
                    type="button"
                    data-tabula-merge-cancel
                    :disabled="isCommitting"
                    class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3.5 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-50"
                    @click="handleRequestClose"
                >
                    {{ translate(schema, plugin.t, 'actions.cancel') }}
                </button>

                <button
                    type="button"
                    data-tabula-merge-commit
                    :disabled="!canSubmitCommit"
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md bg-tabula-accent px-4 py-1.5 text-xs font-medium text-white shadow-2xs transition-opacity hover:opacity-90 focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 disabled:cursor-not-allowed disabled:opacity-50"
                    @click="merge?.commitMerge()"
                >
                    <span>{{ commitButtonLabel }}</span>
                </button>
            </footer>
        </div>
    </div>
</template>

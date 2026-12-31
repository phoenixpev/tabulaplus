<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import ActionFieldControl from '@tabula/components/ActionFieldControl.vue'
import { computed, defineAsyncComponent, useTemplateRef } from 'vue'
import { useDialogFocusTrap } from '../composables/useDialogFocusTrap'
import { formatNumber, translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import { isActionFieldRequired, isActionFieldVisible } from '../utils/actionFields'
import type {
    ActionDryRunState,
    DataTableUiClasses,
    PendingActionDialogState,
    UseServerTableReturn,
} from '../types/components'
import type { ActionFieldSchema } from '../types/schema'
import type { BulkActionDryRunResponse } from '../types/wire'

const TableActionDryRunPreview = defineAsyncComponent(
    () => import('@tabula/components/TableActionDryRunPreview.vue'),
)

const {
    table: tableState,
    ui,
} = defineProps<{
    table: UseServerTableReturn<TCells>
    ui?: DataTableUiClasses | undefined
}>()

const slots = defineSlots<{
    'action-dry-run-preview'?: (props: {
        dialog: PendingActionDialogState<TCells>
        dryRun: ActionDryRunState
        refreshPreview: () => Promise<BulkActionDryRunResponse | null>
    }) => unknown
}>()

const plugin = useTabulaContext()
const closeIcon = computed(() => resolveIcon('x', plugin.icons))
const alertIcon = computed(() => resolveIcon('alertCircle', plugin.icons))
const refreshIcon = computed(() => resolveIcon('refresh', plugin.icons))

const confirmDialogRef = useTemplateRef<HTMLElement>('confirmDialogEl')
const actionDialogRef = useTemplateRef<HTMLElement>('actionDialogEl')

useDialogFocusTrap(
    computed(() => tableState.pendingInteractionConfirm.value !== null),
    confirmDialogRef,
    () => tableState.cancelPendingInteraction(),
)

useDialogFocusTrap(
    computed(
        () =>
            tableState.pendingInteractionConfirm.value === null &&
            tableState.pendingActionDialog.value !== null,
    ),
    actionDialogRef,
    () => tableState.closeActionDialog(),
)

const visibleFields = computed<readonly ActionFieldSchema[]>(() => {
    const dialog = tableState.pendingActionDialog.value
    if (!dialog) {
        return []
    }
    return dialog.action.fields.filter((field) =>
        isActionFieldVisible(field, tableState.actionModalValues.value),
    )
})

const activeDialog = computed(() => tableState.pendingActionDialog.value)

const dryRunConfig = computed(() => {
    const dialog = activeDialog.value
    return dialog?.scope === 'bulk' && dialog.action.dry_run?.enabled === true
        ? dialog.action.dry_run
        : null
})

const dryRunState = computed(() => tableState.actionDryRun.value)

const isDryRunActive = computed(
    () => dryRunConfig.value !== null && dryRunState.value !== null,
)

const showDryRunFields = computed(() => {
    if (!isDryRunActive.value || dryRunState.value === null || dryRunConfig.value === null) {
        return true
    }
    return dryRunState.value.step === 'configure' || dryRunConfig.value.live_preview === true
})

const showDryRunPreviewPane = computed(() => {
    if (!isDryRunActive.value || dryRunState.value === null || dryRunConfig.value === null) {
        return false
    }
    return dryRunState.value.step === 'preview' || dryRunConfig.value.live_preview === true
})

const showDryRunBackButton = computed(() => {
    if (!isDryRunActive.value || dryRunState.value === null || dryRunConfig.value === null) {
        return false
    }
    return (
        dryRunState.value.step === 'preview' &&
        !dryRunConfig.value.live_preview &&
        (activeDialog.value?.action.fields.length ?? 0) > 0
    )
})

const requiresPreviewRefresh = computed(
    () =>
        tableState.selectionDrift.value !== null &&
        (isDryRunActive.value || tableState.selectionDrift.value.preview_required === true),
)

const canConfirmDryRun = computed(() => {
    const dryRun = dryRunState.value
    return (
        dryRun !== null &&
        dryRun.status === 'ready' &&
        dryRun.result !== null &&
        dryRun.result.can_execute &&
        dryRun.result.eligible_count > 0 &&
        tableState.selectionDrift.value === null &&
        !tableState.isSubmittingAction.value
    )
})

const dialogWidthClass = computed(() => {
    if (!isDryRunActive.value) {
        return 'max-w-lg'
    }
    if (showDryRunPreviewPane.value && (dryRunState.value?.result?.sample_rows.length ?? 0) > 0) {
        return 'max-w-2xl'
    }
    if (showDryRunPreviewPane.value) {
        return 'max-w-xl'
    }
    return 'max-w-lg'
})

const formErrorMessage = computed(
    () =>
        tableState.actionModalErrors.value['_form']?.[0] ??
        tableState.actionModalErrors.value['impact_token']?.[0] ??
        (!showDryRunPreviewPane.value &&
        dryRunState.value?.status === 'error' &&
        Object.keys(tableState.actionModalErrors.value).length === 0
            ? dryRunState.value.error
            : null),
)

const dryRunPreviewTriggerLabel = computed(() => {
    if (dryRunState.value?.status === 'loading') {
        return translate(tableState.schema.value, plugin.t, 'dry_run.loading')
    }
    return (
        dryRunConfig.value?.preview_label ??
        translate(tableState.schema.value, plugin.t, 'dry_run.preview_action')
    )
})

const dryRunConfirmLabel = computed(() => {
    if (tableState.isSubmittingAction.value) {
        return translate(tableState.schema.value, plugin.t, 'actions.processing')
    }
    const customLabel = activeDialog.value?.action.confirm?.confirm_label
    if (customLabel) {
        return customLabel
    }
    if (dryRunState.value?.status === 'ready' && dryRunState.value.result !== null) {
        const formattedCount = formatNumber(
            dryRunState.value.result.eligible_count,
            { locale: tableState.schema.value.locale, decimals: 0 },
            plugin.formatters,
        )
        return translate(tableState.schema.value, plugin.t, 'dry_run.confirm_count', {
            count: formattedCount,
        })
    }
    return translate(tableState.schema.value, plugin.t, 'actions.confirm')
})

function isFieldChecked(fieldName: string): boolean {
    return tableState.actionModalCheckedFields.value[fieldName] === true
}

function setFieldChecked(fieldName: string, event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLInputElement)) {
        return
    }
    tableState.actionModalCheckedFields.value = {
        ...tableState.actionModalCheckedFields.value,
        [fieldName]: target.checked,
    }
}

function updateFieldValue(fieldName: string, value: unknown): void {
    tableState.actionModalValues.value = {
        ...tableState.actionModalValues.value,
        [fieldName]: value,
    }
}

async function onFieldBlur(fieldName: string): Promise<void> {
    await tableState.validateActionField(fieldName)
}
</script>

<template>
    <div
        v-if="tableState.pendingInteractionConfirm.value !== null"
        data-tabula-action="confirm-interaction"
        class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4"
        @keydown.escape.prevent.stop="tableState.cancelPendingInteraction()"
    >
        <div
            ref="confirmDialogEl"
            role="dialog"
            aria-modal="true"
            aria-labelledby="tabula-interaction-confirm-title"
            class="max-h-[90vh] w-full max-w-md overflow-y-auto overscroll-contain rounded-tabula border border-tabula-border bg-tabula-surface p-5 text-tabula-text shadow-xl"
            :class="ui?.modal"
        >
            <div class="flex items-start justify-between gap-3">
                <h3 id="tabula-interaction-confirm-title" class="text-base font-semibold">
                    {{ tableState.pendingInteractionConfirm.value.confirm.title }}
                </h3>
                <button
                    type="button"
                    :aria-label="translate(tableState.schema.value, plugin.t, 'actions.close')"
                    class="inline-flex min-h-7 min-w-7 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="tableState.cancelPendingInteraction()"
                >
                    <component :is="closeIcon" class="h-4 w-4" aria-hidden="true" />
                </button>
            </div>

            <p class="mt-2 text-sm text-tabula-muted">
                {{ tableState.pendingInteractionConfirm.value.confirm.message }}
            </p>

            <div class="mt-5 flex items-center justify-end gap-2">
                <button
                    type="button"
                    class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3.5 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="tableState.cancelPendingInteraction()"
                >
                    {{
                        tableState.pendingInteractionConfirm.value.confirm.cancel_label ??
                        translate(tableState.schema.value, plugin.t, 'actions.cancel')
                    }}
                </button>
                <button
                    type="button"
                    class="inline-flex min-h-9 items-center rounded-md bg-tabula-accent px-3.5 py-1.5 text-xs font-medium text-white hover:opacity-90 focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 dark:bg-indigo-600 dark:text-white"
                    @click="tableState.confirmPendingInteraction()"
                >
                    {{
                        tableState.pendingInteractionConfirm.value.confirm.confirm_label ??
                        translate(tableState.schema.value, plugin.t, 'actions.confirm')
                    }}
                </button>
            </div>
        </div>
    </div>

    <div
        v-else-if="tableState.pendingActionDialog.value !== null"
        data-tabula-action="action-modal"
        class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4"
        @keydown.escape.prevent.stop="tableState.closeActionDialog()"
    >
        <div
            ref="actionDialogEl"
            role="dialog"
            aria-modal="true"
            aria-labelledby="tabula-action-dialog-title"
            class="flex max-h-[90vh] w-full flex-col overflow-hidden rounded-tabula border border-tabula-border bg-tabula-surface text-start text-tabula-text shadow-xl transition-[max-width]"
            :class="[dialogWidthClass, ui?.modal]"
        >
            <div class="shrink-0 px-5 pt-5">
                <div class="flex items-start justify-between gap-3">
                    <h3 id="tabula-action-dialog-title" class="text-base font-semibold">
                        {{
                            tableState.pendingActionDialog.value.action.confirm?.title ??
                            tableState.pendingActionDialog.value.action.label
                        }}
                    </h3>
                    <button
                        type="button"
                        :aria-label="translate(tableState.schema.value, plugin.t, 'actions.close')"
                        class="inline-flex min-h-7 min-w-7 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="tableState.closeActionDialog()"
                    >
                        <component :is="closeIcon" class="h-4 w-4" aria-hidden="true" />
                    </button>
                </div>

                <p
                    v-if="tableState.pendingActionDialog.value.action.confirm?.message"
                    class="mt-2 text-sm text-tabula-muted"
                >
                    {{ tableState.pendingActionDialog.value.action.confirm.message }}
                </p>

                <div
                    v-if="tableState.selectionDrift.value !== null"
                    role="alert"
                    data-tabula-selection-drift
                    class="mt-3 rounded-md border border-amber-300 bg-amber-50 p-3 text-xs text-amber-900 dark:border-amber-700 dark:bg-amber-950/50 dark:text-amber-100"
                >
                    <div class="flex items-start justify-between gap-2">
                        <div class="flex items-start gap-2">
                            <component :is="alertIcon" class="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />
                            <div class="space-y-1">
                                <p class="font-medium">{{ tableState.selectionDrift.value.message }}</p>
                                <p
                                    v-if="
                                        !isDryRunActive ||
                                        (tableState.selectionDrift.value.code === 'selection_drift' &&
                                            tableState.selectionDrift.value.expected_count !==
                                                tableState.selectionDrift.value.actual_count)
                                    "
                                >
                                    Expected {{ tableState.selectionDrift.value.expected_count }} rows, found
                                    {{ tableState.selectionDrift.value.actual_count }} matching rows.
                                </p>
                            </div>
                        </div>

                        <button
                            v-if="requiresPreviewRefresh"
                            type="button"
                            data-tabula-dry-run-refresh
                            class="inline-flex min-h-7 shrink-0 items-center gap-1 rounded border border-amber-400 bg-white px-2.5 py-1 text-xs font-medium text-amber-900 hover:bg-amber-100 focus-visible:outline-2 focus-visible:outline-tabula-accent dark:border-amber-600 dark:bg-amber-950 dark:text-amber-100 dark:hover:bg-amber-900/60"
                            @click="tableState.requestActionDryRun()"
                        >
                            <component :is="refreshIcon" class="h-3.5 w-3.5" aria-hidden="true" />
                            <span>{{ translate(tableState.schema.value, plugin.t, 'dry_run.refresh_preview') }}</span>
                        </button>
                    </div>
                </div>
            </div>

            <div
                v-if="tableState.isLoadingActionProps.value"
                role="status"
                class="min-h-0 flex-1 overflow-y-auto overscroll-contain px-5 py-4 text-xs text-tabula-muted"
            >
                Loading…
            </div>

            <form
                v-else
                novalidate
                class="flex min-h-0 flex-1 flex-col overflow-hidden"
                @submit.prevent="
                    tableState.submitActionDialog(
                        !isDryRunActive && tableState.selectionDrift.value !== null,
                    )
                "
            >
                <div class="min-h-0 flex-1 space-y-3 overflow-y-auto overscroll-contain px-5 py-4">
                    <p
                        v-if="formErrorMessage"
                        role="alert"
                        class="rounded-md bg-rose-50 px-3 py-2 text-xs text-tabula-danger dark:bg-rose-950/40"
                    >
                        {{ formErrorMessage }}
                    </p>

                    <template v-if="showDryRunFields">
                        <div
                            v-for="field in visibleFields"
                            :key="field.name"
                            :data-tabula-action-field="field.name"
                            class="flex flex-col gap-1.5"
                        >
                            <div
                                v-if="field.type !== 'checkbox' || tableState.pendingActionDialog.value.isBulkEdit"
                                class="flex items-center justify-between gap-2"
                            >
                                <label
                                    v-if="field.type !== 'checkbox'"
                                    :for="`tabula-action-field-${field.name}`"
                                    class="text-xs font-medium text-tabula-text"
                                >
                                    <span>{{ field.label }}</span>
                                    <span
                                        v-if="isActionFieldRequired(field, tableState.actionModalValues.value)"
                                        class="ms-0.5 text-tabula-danger"
                                        aria-hidden="true"
                                    >*</span>
                                </label>

                                <label
                                    v-if="tableState.pendingActionDialog.value.isBulkEdit"
                                    class="inline-flex cursor-pointer items-center gap-1.5 text-xs text-tabula-muted"
                                    :class="field.type === 'checkbox' ? 'ms-auto' : ''"
                                >
                                    <input
                                        type="checkbox"
                                        :checked="isFieldChecked(field.name)"
                                        class="h-3.5 w-3.5 rounded border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                        @change="setFieldChecked(field.name, $event)"
                                    />
                                    <span>Update this field<span class="sr-only"> ({{ field.label }})</span></span>
                                </label>
                            </div>

                            <ActionFieldControl
                                :control-id="`tabula-action-field-${field.name}`"
                                :field="field"
                                :values="tableState.actionModalValues.value"
                                :disabled="tableState.pendingActionDialog.value.isBulkEdit && !isFieldChecked(field.name)"
                                :error="tableState.actionModalErrors.value[field.name]?.[0]"
                                variant="modal"
                                @update:value="updateFieldValue(field.name, $event)"
                                @blur="onFieldBlur(field.name)"
                            />
                        </div>
                    </template>

                    <template v-if="showDryRunPreviewPane && dryRunState !== null && activeDialog !== null">
                        <slot
                            v-if="slots['action-dry-run-preview']"
                            name="action-dry-run-preview"
                            :dialog="activeDialog"
                            :dry-run="dryRunState"
                            :refresh-preview="tableState.requestActionDryRun"
                        />
                        <TableActionDryRunPreview
                            v-else
                            :dry-run="dryRunState"
                            :schema="tableState.schema.value"
                            :ui="ui"
                            @refresh="tableState.requestActionDryRun()"
                        />
                    </template>
                </div>

                <div
                    v-if="isDryRunActive && dryRunState !== null && dryRunConfig !== null"
                    class="flex shrink-0 flex-wrap items-center justify-between gap-2 border-t border-tabula-border px-5 py-3.5"
                >
                    <div class="flex items-center gap-2">
                        <button
                            v-if="showDryRunBackButton"
                            type="button"
                            data-tabula-dry-run-back
                            class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3.5 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click="tableState.editActionDryRunInputs()"
                        >
                            {{ translate(tableState.schema.value, plugin.t, 'dry_run.edit_inputs') }}
                        </button>
                    </div>

                    <div class="ms-auto flex items-center gap-2">
                        <button
                            type="button"
                            class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3.5 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click="tableState.closeActionDialog()"
                        >
                            {{
                                tableState.pendingActionDialog.value.action.confirm?.cancel_label ??
                                translate(tableState.schema.value, plugin.t, 'actions.cancel')
                            }}
                        </button>

                        <button
                            v-if="dryRunState.step === 'configure' && !dryRunConfig.live_preview"
                            type="submit"
                            data-tabula-dry-run-trigger
                            :disabled="dryRunState.status === 'loading'"
                            class="inline-flex min-h-9 items-center rounded-md bg-tabula-accent px-3.5 py-1.5 text-xs font-medium text-white hover:opacity-90 focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 disabled:opacity-60 dark:bg-indigo-600 dark:text-white"
                        >
                            {{ dryRunPreviewTriggerLabel }}
                        </button>

                        <template v-else>
                            <button
                                v-if="dryRunState.status === 'idle' && !dryRunConfig.auto_preview"
                                type="button"
                                data-tabula-dry-run-trigger
                                class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3.5 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click="tableState.requestActionDryRun()"
                            >
                                {{ dryRunPreviewTriggerLabel }}
                            </button>

                            <button
                                v-else-if="
                                    dryRunState.status === 'stale' &&
                                    !dryRunConfig.live_preview &&
                                    tableState.selectionDrift.value === null
                                "
                                type="button"
                                data-tabula-dry-run-refresh
                                class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3.5 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click="tableState.requestActionDryRun()"
                            >
                                {{ translate(tableState.schema.value, plugin.t, 'dry_run.refresh_preview') }}
                            </button>

                            <button
                                type="submit"
                                :disabled="!canConfirmDryRun"
                                class="inline-flex min-h-9 items-center rounded-md px-3.5 py-1.5 text-xs font-medium text-white hover:opacity-90 focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 disabled:cursor-not-allowed disabled:opacity-50"
                                :class="
                                    tableState.pendingActionDialog.value.action.variant === 'danger'
                                        ? 'bg-tabula-danger dark:bg-rose-700 dark:text-white'
                                        : 'bg-tabula-accent dark:bg-indigo-600 dark:text-white'
                                "
                            >
                                {{ dryRunConfirmLabel }}
                            </button>
                        </template>
                    </div>
                </div>

                <div
                    v-else
                    class="flex shrink-0 items-center justify-end gap-2 border-t border-tabula-border px-5 py-3.5"
                >
                    <button
                        type="button"
                        class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3.5 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="tableState.closeActionDialog()"
                    >
                        {{
                            tableState.pendingActionDialog.value.action.confirm?.cancel_label ??
                            translate(tableState.schema.value, plugin.t, 'actions.cancel')
                        }}
                    </button>

                    <button
                        type="submit"
                        :disabled="tableState.isSubmittingAction.value"
                        class="inline-flex min-h-9 items-center rounded-md px-3.5 py-1.5 text-xs font-medium text-white hover:opacity-90 focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 disabled:opacity-60"
                        :class="
                            tableState.pendingActionDialog.value.action.variant === 'danger'
                                ? 'bg-tabula-danger dark:bg-rose-700 dark:text-white'
                                : 'bg-tabula-accent dark:bg-indigo-600 dark:text-white'
                        "
                    >
                        <template v-if="tableState.isSubmittingAction.value">
                            {{ translate(tableState.schema.value, plugin.t, 'actions.processing') }}
                        </template>
                        <template v-else-if="tableState.selectionDrift.value !== null">
                            Continue with {{ tableState.selectionDrift.value.actual_count }} rows
                        </template>
                        <template v-else>
                            {{
                                tableState.pendingActionDialog.value.action.confirm?.confirm_label ??
                                translate(tableState.schema.value, plugin.t, 'actions.submit')
                            }}
                        </template>
                    </button>
                </div>
            </form>
        </div>
    </div>
</template>

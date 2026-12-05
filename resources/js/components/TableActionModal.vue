<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, useTemplateRef } from 'vue'
import { useDialogFocusTrap } from '../composables/useDialogFocusTrap'
import {
    isActionFieldRequired,
    isActionFieldVisible,
    resolveActionFieldOptions,
} from '../composables/useTableActions'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type { ActionFieldSchema } from '../types/schema'

const {
    table: tableState,
    ui,
} = defineProps<{
    table: UseServerTableReturn<TCells>
    ui?: DataTableUiClasses | undefined
}>()

const plugin = useTabulaContext()
const closeIcon = computed(() => resolveIcon('x', plugin.icons))
const alertIcon = computed(() => resolveIcon('alertCircle', plugin.icons))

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

function getFieldString(fieldName: string): string {
    const val = tableState.actionModalValues.value[fieldName]
    if (val === null || val === undefined) {
        return ''
    }
    return String(val)
}

function getFieldBoolean(fieldName: string): boolean {
    const val = tableState.actionModalValues.value[fieldName]
    return val === true || val === 1 || val === '1' || val === 'true'
}

function updateFieldValue(fieldName: string, value: unknown): void {
    tableState.actionModalValues.value = {
        ...tableState.actionModalValues.value,
        [fieldName]: value,
    }
}

function onInputChange(field: ActionFieldSchema, event: Event): void {
    const target = event.target
    if (target instanceof HTMLInputElement && target.type === 'checkbox') {
        updateFieldValue(field.name, target.checked)
        return
    }
    if (
        target instanceof HTMLInputElement ||
        target instanceof HTMLTextAreaElement ||
        target instanceof HTMLSelectElement
    ) {
        updateFieldValue(field.name, target.value)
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
            class="w-full max-w-md rounded-tabula border border-tabula-border bg-tabula-surface p-5 text-tabula-text shadow-xl"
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
                    <component :is="closeIcon" class="h-4 w-4" />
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
                    class="inline-flex min-h-9 items-center rounded-md bg-tabula-accent px-3.5 py-1.5 text-xs font-medium text-white hover:opacity-90 focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2"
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
            class="w-full max-w-lg rounded-tabula border border-tabula-border bg-tabula-surface p-5 text-tabula-text shadow-xl"
            :class="ui?.modal"
        >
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
                    <component :is="closeIcon" class="h-4 w-4" />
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
                <div class="flex items-start gap-2">
                    <component :is="alertIcon" class="mt-0.5 h-4 w-4 shrink-0" />
                    <div class="space-y-1">
                        <p class="font-medium">{{ tableState.selectionDrift.value.message }}</p>
                        <p>
                            Expected {{ tableState.selectionDrift.value.expected_count }} rows, found
                            {{ tableState.selectionDrift.value.actual_count }} matching rows.
                        </p>
                    </div>
                </div>
            </div>

            <div
                v-if="tableState.isLoadingActionProps.value"
                role="status"
                class="mt-4 py-4 text-xs text-tabula-muted"
            >
                Loading…
            </div>

            <form
                v-else
                novalidate
                class="mt-4 space-y-3"
                @submit.prevent="tableState.submitActionDialog(tableState.selectionDrift.value !== null)"
            >
                <p
                    v-if="tableState.actionModalErrors.value['_form']?.[0]"
                    role="alert"
                    class="rounded-md bg-rose-50 px-3 py-2 text-xs text-tabula-danger dark:bg-rose-950/40"
                >
                    {{ tableState.actionModalErrors.value['_form'][0] }}
                </p>

                <div
                    v-for="field in visibleFields"
                    :key="field.name"
                    :data-tabula-action-field="field.name"
                    class="flex flex-col gap-1.5"
                >
                    <div class="flex items-center justify-between gap-2">
                        <label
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
                        >
                            <input
                                type="checkbox"
                                :checked="isFieldChecked(field.name)"
                                :aria-label="`Update ${field.label}`"
                                class="h-3.5 w-3.5 rounded border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @change="setFieldChecked(field.name, $event)"
                            />
                            <span>Update this field</span>
                        </label>
                    </div>

                    <textarea
                        v-if="field.type === 'textarea'"
                        :id="`tabula-action-field-${field.name}`"
                        :value="getFieldString(field.name)"
                        :placeholder="field.placeholder ?? undefined"
                        :disabled="tableState.pendingActionDialog.value.isBulkEdit && !isFieldChecked(field.name)"
                        :required="isActionFieldRequired(field, tableState.actionModalValues.value)"
                        :aria-invalid="Boolean(tableState.actionModalErrors.value[field.name]?.length) ? 'true' : undefined"
                        rows="3"
                        class="w-full rounded-md border border-tabula-border bg-tabula-surface px-3 py-2 text-sm text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-55"
                        @input="onInputChange(field, $event)"
                        @blur="onFieldBlur(field.name)"
                    />

                    <select
                        v-else-if="field.type === 'select'"
                        :id="`tabula-action-field-${field.name}`"
                        :value="getFieldString(field.name)"
                        :disabled="tableState.pendingActionDialog.value.isBulkEdit && !isFieldChecked(field.name)"
                        :required="isActionFieldRequired(field, tableState.actionModalValues.value)"
                        :aria-invalid="Boolean(tableState.actionModalErrors.value[field.name]?.length) ? 'true' : undefined"
                        class="min-h-9 w-full rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-sm text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-55"
                        @change="onInputChange(field, $event); onFieldBlur(field.name)"
                    >
                        <option value="">
                            {{ field.placeholder ?? 'Select...' }}
                        </option>
                        <option
                            v-for="option in resolveActionFieldOptions(field, tableState.actionModalValues.value)"
                            :key="option.value"
                            :value="option.value"
                        >
                            {{ option.label }}
                        </option>
                    </select>

                    <label
                        v-else-if="field.type === 'checkbox'"
                        class="inline-flex min-h-8 cursor-pointer items-center gap-2 text-sm text-tabula-text"
                    >
                        <input
                            :id="`tabula-action-field-${field.name}`"
                            type="checkbox"
                            :checked="getFieldBoolean(field.name)"
                            :disabled="tableState.pendingActionDialog.value.isBulkEdit && !isFieldChecked(field.name)"
                            class="h-4 w-4 rounded border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-55"
                            @change="onInputChange(field, $event); onFieldBlur(field.name)"
                        />
                        <span>{{ field.placeholder ?? field.label }}</span>
                    </label>

                    <input
                        v-else
                        :id="`tabula-action-field-${field.name}`"
                        :type="
                            field.type === 'number'
                                ? 'number'
                                : field.type === 'date'
                                  ? 'date'
                                  : 'text'
                        "
                        :value="getFieldString(field.name)"
                        :placeholder="field.placeholder ?? undefined"
                        :disabled="tableState.pendingActionDialog.value.isBulkEdit && !isFieldChecked(field.name)"
                        :required="isActionFieldRequired(field, tableState.actionModalValues.value)"
                        :aria-invalid="Boolean(tableState.actionModalErrors.value[field.name]?.length) ? 'true' : undefined"
                        class="min-h-9 w-full rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-sm text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-55"
                        @input="onInputChange(field, $event)"
                        @blur="onFieldBlur(field.name)"
                    />

                    <p
                        v-if="tableState.actionModalErrors.value[field.name]?.[0]"
                        role="alert"
                        class="text-xs text-tabula-danger"
                    >
                        {{ tableState.actionModalErrors.value[field.name]?.[0] }}
                    </p>
                </div>

                <div class="flex items-center justify-end gap-2 pt-2">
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
                                ? 'bg-tabula-danger'
                                : 'bg-tabula-accent'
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

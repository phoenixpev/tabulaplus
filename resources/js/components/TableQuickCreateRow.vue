<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, nextTick } from 'vue'
import {
    isActionFieldRequired,
    isActionFieldVisible,
    resolveActionFieldOptions,
} from '../composables/useTableActions'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type { ActionFieldSchema, QuickCreateSchema } from '../types/schema'

const {
    table: tableState,
    config,
    ui,
} = defineProps<{
    table: UseServerTableReturn<TCells>
    config: QuickCreateSchema
    ui?: DataTableUiClasses | undefined
}>()

const plugin = useTabulaContext()
const plusIcon = computed(() => resolveIcon('plus', plugin.icons))

let firstControlEl: HTMLElement | null = null

function setControlRef(index: number, el: unknown): void {
    if (index === 0) {
        firstControlEl = el instanceof HTMLElement ? el : null
    }
}

const visibleFields = computed<readonly ActionFieldSchema[]>(() =>
    config.fields.filter((field) =>
        isActionFieldVisible(field, tableState.quickCreateValues.value),
    ),
)

const submitLabel = computed(
    () =>
        config.trigger_label ??
        translate(tableState.schema.value, plugin.t, 'quick_create.submit'),
)

function getFieldString(fieldName: string): string {
    const val = tableState.quickCreateValues.value[fieldName]
    if (val === null || val === undefined) {
        return ''
    }
    return String(val)
}

function getFieldBoolean(fieldName: string): boolean {
    const val = tableState.quickCreateValues.value[fieldName]
    return val === true || val === 1 || val === '1' || val === 'true'
}

function onInputChange(field: ActionFieldSchema, event: Event): void {
    const target = event.target
    if (target instanceof HTMLInputElement && target.type === 'checkbox') {
        tableState.quickCreateValues.value = {
            ...tableState.quickCreateValues.value,
            [field.name]: target.checked,
        }
        return
    }
    if (
        target instanceof HTMLInputElement ||
        target instanceof HTMLTextAreaElement ||
        target instanceof HTMLSelectElement
    ) {
        tableState.quickCreateValues.value = {
            ...tableState.quickCreateValues.value,
            [field.name]: target.value,
        }
    }
}

async function onBlur(fieldName: string): Promise<void> {
    await tableState.validateQuickCreateField(fieldName)
}

async function onSubmit(): Promise<void> {
    const ok = await tableState.submitQuickCreate()
    if (ok) {
        await nextTick()
        firstControlEl?.focus()
    }
}
</script>

<template>
    <form
        data-tabula-quick-create
        novalidate
        class="border-y border-tabula-border bg-tabula-surface-subtle/70 px-4 py-3 sm:px-5"
        :class="ui?.quickCreate"
        @submit.prevent="onSubmit"
    >
        <p
            v-if="tableState.quickCreateErrors.value['_form']?.[0]"
            role="alert"
            class="mb-2 text-xs text-tabula-danger"
        >
            {{ tableState.quickCreateErrors.value['_form'][0] }}
        </p>

        <div class="flex flex-wrap items-end gap-3">
            <div
                v-for="(field, index) in visibleFields"
                :key="field.name"
                :data-tabula-quick-create-field="field.name"
                class="flex min-w-36 flex-1 flex-col gap-1 sm:max-w-xs"
            >
                <label
                    :for="`tabula-qc-${tableState.schema.value.name}-${field.name}`"
                    class="text-xs font-medium text-tabula-muted"
                >
                    <span>{{ field.label }}</span>
                    <span
                        v-if="isActionFieldRequired(field, tableState.quickCreateValues.value)"
                        class="ms-0.5 text-tabula-danger"
                        aria-hidden="true"
                    >*</span>
                </label>

                <select
                    v-if="field.type === 'select'"
                    :id="`tabula-qc-${tableState.schema.value.name}-${field.name}`"
                    :ref="(el) => setControlRef(index, el)"
                    :value="getFieldString(field.name)"
                    :disabled="tableState.isCreatingRow.value"
                    :aria-invalid="Boolean(tableState.quickCreateErrors.value[field.name]?.length) ? 'true' : undefined"
                    class="min-h-9 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1.5 text-sm text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @change="onInputChange(field, $event); onBlur(field.name)"
                >
                    <option value="">{{ field.placeholder ?? 'Select...' }}</option>
                    <option
                        v-for="option in resolveActionFieldOptions(field, tableState.quickCreateValues.value)"
                        :key="option.value"
                        :value="option.value"
                    >
                        {{ option.label }}
                    </option>
                </select>

                <label
                    v-else-if="field.type === 'checkbox'"
                    class="inline-flex min-h-9 cursor-pointer items-center gap-2 text-sm text-tabula-text"
                >
                    <input
                        :id="`tabula-qc-${tableState.schema.value.name}-${field.name}`"
                        :ref="(el) => setControlRef(index, el)"
                        type="checkbox"
                        :checked="getFieldBoolean(field.name)"
                        :disabled="tableState.isCreatingRow.value"
                        class="h-4 w-4 rounded border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @change="onInputChange(field, $event); onBlur(field.name)"
                    />
                    <span>{{ field.placeholder ?? field.label }}</span>
                </label>

                <input
                    v-else
                    :id="`tabula-qc-${tableState.schema.value.name}-${field.name}`"
                    :ref="(el) => setControlRef(index, el)"
                    :type="
                        field.type === 'number'
                            ? 'number'
                            : field.type === 'date'
                              ? 'date'
                              : 'text'
                    "
                    :value="getFieldString(field.name)"
                    :placeholder="field.placeholder ?? field.label"
                    :disabled="tableState.isCreatingRow.value"
                    :aria-invalid="Boolean(tableState.quickCreateErrors.value[field.name]?.length) ? 'true' : undefined"
                    class="min-h-9 rounded-md border bg-tabula-surface px-2.5 py-1.5 text-sm text-tabula-text placeholder:text-tabula-muted focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    :class="
                        tableState.quickCreateErrors.value[field.name]?.length
                            ? 'border-tabula-danger'
                            : 'border-tabula-border'
                    "
                    @input="onInputChange(field, $event)"
                    @blur="onBlur(field.name)"
                />

                <p
                    v-if="tableState.quickCreateErrors.value[field.name]?.[0]"
                    role="alert"
                    class="text-xs text-tabula-danger"
                >
                    {{ tableState.quickCreateErrors.value[field.name]?.[0] }}
                </p>
            </div>

            <div class="flex items-center gap-2">
                <button
                    type="submit"
                    :disabled="tableState.isCreatingRow.value"
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md bg-tabula-accent px-3.5 py-1.5 text-xs font-medium text-white shadow-2xs transition-opacity hover:opacity-90 focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 disabled:opacity-60"
                >
                    <component :is="plusIcon" class="h-3.5 w-3.5" />
                    <span>{{ submitLabel }}</span>
                </button>
            </div>
        </div>
    </form>
</template>

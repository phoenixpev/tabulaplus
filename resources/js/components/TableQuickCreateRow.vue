<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import ActionFieldControl from '@tabula/components/ActionFieldControl.vue'
import { computed, nextTick } from 'vue'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import { isActionFieldRequired, isActionFieldVisible } from '../utils/actionFields'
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

let firstControlEl: { focus: () => void } | null = null

function setControlRef(index: number, el: unknown): void {
    if (index === 0) {
        firstControlEl =
            el !== null && typeof el === 'object' && 'focus' in el
                ? (el as { focus: () => void })
                : null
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

function updateFieldValue(fieldName: string, value: unknown): void {
    tableState.quickCreateValues.value = {
        ...tableState.quickCreateValues.value,
        [fieldName]: value,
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

                <ActionFieldControl
                    :ref="(el) => setControlRef(index, el)"
                    :control-id="`tabula-qc-${tableState.schema.value.name}-${field.name}`"
                    :field="field"
                    :values="tableState.quickCreateValues.value"
                    :disabled="tableState.isCreatingRow.value"
                    :error="tableState.quickCreateErrors.value[field.name]?.[0]"
                    variant="quick-create"
                    @update:value="updateFieldValue(field.name, $event)"
                    @blur="onBlur(field.name)"
                />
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

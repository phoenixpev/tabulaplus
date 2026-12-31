<script setup lang="ts">
import { computed, useTemplateRef } from 'vue'
import type { ActionFieldSchema } from '../types/schema'
import { isActionFieldRequired, resolveActionFieldOptions } from '../utils/actionFields'

const {
    field,
    values,
    controlId,
    disabled = false,
    error = undefined,
    variant = 'modal',
} = defineProps<{
    field: ActionFieldSchema
    values: Record<string, unknown>
    controlId: string
    disabled?: boolean | undefined
    error?: string | undefined
    variant?: 'modal' | 'quick-create' | undefined
}>()

const emit = defineEmits<{
    'update:value': [value: unknown]
    blur: []
}>()

const controlRef = useTemplateRef<HTMLElement>('controlEl')

const required = computed(() => isActionFieldRequired(field, values))
const fieldOptions = computed(() => resolveActionFieldOptions(field, values))
const hasError = computed(() => Boolean(error))

const stringValue = computed(() => {
    const val = values[field.name]
    if (val === null || val === undefined) {
        return ''
    }
    return String(val)
})

const booleanValue = computed(() => {
    const val = values[field.name]
    return val === true || val === 1 || val === '1' || val === 'true'
})

const inputType = computed(() => {
    if (field.type === 'number') {
        return 'number'
    }
    if (field.type === 'date') {
        return 'date'
    }
    return 'text'
})

function onControlChange(event: Event): void {
    const target = event.target
    if (target instanceof HTMLInputElement && target.type === 'checkbox') {
        emit('update:value', target.checked)
        emit('blur')
        return
    }
    if (target instanceof HTMLSelectElement) {
        emit('update:value', target.value)
        emit('blur')
    }
}

function onTextInput(event: Event): void {
    const target = event.target
    if (target instanceof HTMLInputElement || target instanceof HTMLTextAreaElement) {
        emit('update:value', target.value)
    }
}

defineExpose({
    focus: () => {
        controlRef.value?.focus()
    },
})
</script>

<template>
    <textarea
        v-if="field.type === 'textarea'"
        :id="controlId"
        ref="controlEl"
        :value="stringValue"
        :placeholder="field.placeholder ?? undefined"
        :disabled="disabled"
        :required="required"
        :aria-invalid="hasError ? 'true' : undefined"
        :aria-describedby="hasError ? `${controlId}-error` : undefined"
        rows="3"
        class="w-full rounded-md border bg-tabula-surface px-3 py-2 text-sm text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-55"
        :class="hasError ? 'border-tabula-danger' : 'border-tabula-border'"
        @input="onTextInput"
        @blur="emit('blur')"
    />

    <select
        v-else-if="field.type === 'select'"
        :id="controlId"
        ref="controlEl"
        :value="stringValue"
        :disabled="disabled"
        :required="required"
        :aria-invalid="hasError ? 'true' : undefined"
        :aria-describedby="hasError ? `${controlId}-error` : undefined"
        :class="[
            variant === 'quick-create'
                ? 'min-h-9 rounded-md border bg-tabula-surface px-2.5 py-1.5 text-sm text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent'
                : 'min-h-9 w-full rounded-md border bg-tabula-surface px-3 py-1.5 text-sm text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-55',
            hasError ? 'border-tabula-danger' : 'border-tabula-border',
        ]"
        @change="onControlChange"
    >
        <option value="">
            {{ field.placeholder ?? 'Select...' }}
        </option>
        <option
            v-for="option in fieldOptions"
            :key="option.value"
            :value="option.value"
        >
            {{ option.label }}
        </option>
    </select>

    <label
        v-else-if="field.type === 'checkbox'"
        class="inline-flex cursor-pointer items-center gap-2 text-sm text-tabula-text"
        :class="variant === 'quick-create' ? 'min-h-9' : 'min-h-8'"
    >
        <input
            :id="controlId"
            ref="controlEl"
            type="checkbox"
            :checked="booleanValue"
            :disabled="disabled"
            :required="required"
            :aria-invalid="hasError ? 'true' : undefined"
            :aria-describedby="hasError ? `${controlId}-error` : undefined"
            class="h-4 w-4 rounded border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-55"
            @change="onControlChange"
        />
        <span>{{ field.placeholder ?? field.label }}</span>
    </label>

    <input
        v-else
        :id="controlId"
        ref="controlEl"
        :type="inputType"
        :value="stringValue"
        :placeholder="variant === 'quick-create' ? (field.placeholder ?? field.label) : (field.placeholder ?? undefined)"
        :disabled="disabled"
        :required="required"
        :aria-invalid="hasError ? 'true' : undefined"
        :aria-describedby="hasError ? `${controlId}-error` : undefined"
        :class="[
            variant === 'quick-create'
                ? 'min-h-9 rounded-md border bg-tabula-surface px-2.5 py-1.5 text-sm text-tabula-text placeholder:text-tabula-muted focus-visible:outline-2 focus-visible:outline-tabula-accent'
                : 'min-h-9 w-full rounded-md border bg-tabula-surface px-3 py-1.5 text-sm text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-55',
            hasError ? 'border-tabula-danger' : 'border-tabula-border',
        ]"
        @input="onTextInput"
        @blur="emit('blur')"
    />

    <p
        v-if="error"
        :id="`${controlId}-error`"
        role="alert"
        class="text-xs text-tabula-danger"
    >
        {{ error }}
    </p>
</template>

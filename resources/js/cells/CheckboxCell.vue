<script setup lang="ts">
import { computed } from 'vue'
import type { CellComponentProps } from '../types/components'

interface CheckboxCellProps {
    true_label?: string | undefined
    false_label?: string | undefined
    label?: string | null | undefined
}

const props = defineProps<CellComponentProps<boolean | number | string | null, CheckboxCellProps>>()

const canToggle = computed(() => props.allowedInteractions.includes('toggle'))

const isChecked = computed(() => {
    if (typeof props.value === 'boolean') {
        return props.value
    }
    if (typeof props.value === 'number') {
        return props.value !== 0
    }
    if (typeof props.value === 'string') {
        const lower = props.value.toLowerCase()
        return lower === '1' || lower === 'true' || lower === 'yes'
    }
    return false
})

async function onChange(event: Event): Promise<void> {
    if (!canToggle.value || props.isBusy) {
        return
    }
    const target = event.target
    if (!(target instanceof HTMLInputElement)) {
        return
    }
    const nextChecked = target.checked
    try {
        const res = await props.invoke(
            'toggle',
            { value: nextChecked },
            { optimisticValue: nextChecked },
        )
        if (!res.ok && res.meta['cancelled'] === true) {
            target.checked = isChecked.value
        }
    } catch {
        target.checked = isChecked.value
    }
}
</script>

<template>
    <div class="flex flex-col gap-1">
        <label
            data-tabula-stop-row-click
            class="inline-flex min-h-6 min-w-6 items-center gap-2 text-xs font-medium text-tabula-text"
            :class="!canToggle || isBusy ? 'cursor-not-allowed opacity-60' : 'cursor-pointer'"
            @click.stop
        >
            <input
                type="checkbox"
                :checked="isChecked"
                :disabled="!canToggle || isBusy"
                :aria-label="componentProps.label || column.label"
                data-tabula-stop-row-click
                class="h-4 w-4 rounded border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 disabled:cursor-not-allowed"
                @change="onChange"
            />
            <span v-if="componentProps.label">{{ componentProps.label }}</span>
        </label>

        <p v-if="error !== null" role="alert" class="text-xs text-tabula-danger">
            {{ error }}
        </p>
    </div>
</template>

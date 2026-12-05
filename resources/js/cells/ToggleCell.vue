<script setup lang="ts">
import { computed } from 'vue'
import type { CellComponentProps } from '../types/components'

interface ToggleCellProps {
    true_label?: string | undefined
    false_label?: string | undefined
    on_label?: string | undefined
    off_label?: string | undefined
}

const props = defineProps<CellComponentProps<boolean | number | string | null, ToggleCellProps>>()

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

const stateLabel = computed(() =>
    isChecked.value
        ? (props.componentProps.on_label ?? props.componentProps.true_label ?? 'On')
        : (props.componentProps.off_label ?? props.componentProps.false_label ?? 'Off'),
)

async function onToggle(): Promise<void> {
    if (!canToggle.value || props.isBusy) {
        return
    }
    const nextValue = !isChecked.value
    try {
        await props.invoke('toggle', { value: nextValue }, { optimisticValue: nextValue })
    } catch {
        // Error state is handled via props.error by useComponentInteractions.
    }
}
</script>

<template>
    <div class="flex flex-col gap-1">
        <button
            type="button"
            role="switch"
            :aria-checked="isChecked"
            :aria-label="`${column.label}: ${stateLabel}`"
            :disabled="!canToggle || isBusy"
            data-tabula-stop-row-click
            class="inline-flex min-h-6 items-center gap-2 rounded-full px-1 py-0.5 transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 disabled:cursor-not-allowed disabled:opacity-55"
            @click.stop="onToggle"
        >
            <span
                class="flex h-5 w-9 shrink-0 items-center rounded-full p-0.5 transition-colors"
                :class="[
                    isChecked ? 'justify-end bg-tabula-accent' : 'justify-start bg-slate-300 dark:bg-slate-600',
                ]"
            >
                <span class="h-4 w-4 rounded-full bg-white shadow-2xs" />
            </span>
            <span class="text-xs font-medium text-tabula-text">{{ stateLabel }}</span>
        </button>

        <p v-if="error !== null" role="alert" class="text-xs text-tabula-danger">
            {{ error }}
        </p>
    </div>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import type { CellComponentProps } from '../types/components'
import { useTabulaCellEnv } from './cellEnv'

interface ToggleCellProps {
    true_label?: string | undefined
    false_label?: string | undefined
    on_label?: string | undefined
    off_label?: string | undefined
}

const props = defineProps<CellComponentProps<boolean | number | string | null, ToggleCellProps>>()
const env = useTabulaCellEnv()

const canToggle = computed(() => props.allowedInteractions.includes('toggle'))
const cellDirtyKey = computed(() => `${props.row._key}:${props.column.key}`)
const stagedEntry = computed(() => env.dirtyCells.value.get(cellDirtyKey.value))
const isDirty = computed(() => stagedEntry.value !== undefined)
const effectiveValue = computed(() =>
    stagedEntry.value !== undefined ? stagedEntry.value.value : props.value,
)

const isChecked = computed(() => {
    const val = effectiveValue.value
    if (typeof val === 'boolean') {
        return val
    }
    if (typeof val === 'number') {
        return val !== 0
    }
    if (typeof val === 'string') {
        const lower = val.toLowerCase()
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
    if (env.isBatchEditMode.value && env.stageCellChange) {
        env.stageCellChange(props.row._key, props.column.key, nextValue, {
            interaction: 'toggle',
            payload: { value: nextValue },
        })
        return
    }
    try {
        await props.invoke('toggle', { value: nextValue }, { optimisticValue: nextValue })
    } catch {
        // Error state is handled via props.error by useComponentInteractions.
    }
}
</script>

<template>
    <div
        class="flex flex-col gap-1"
        :data-tabula-cell-dirty="isDirty ? 'true' : undefined"
        :class="isDirty ? 'rounded ring-2 ring-amber-400/70 bg-amber-50/40 dark:bg-amber-950/20' : ''"
    >
        <button
            type="button"
            role="switch"
            :aria-checked="isChecked"
            :aria-label="`${column.label}: ${stateLabel}`"
            :disabled="!canToggle || isBusy"
            data-tabula-stop-row-click
            data-tabula-editable-trigger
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

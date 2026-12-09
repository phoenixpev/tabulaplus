<script setup lang="ts">
import { computed } from 'vue'
import { useCellBatchState } from '../composables/useCellBatchState'
import type { CellComponentProps } from '../types/components'
import { isTruthyCellValue } from '../utils/cellValues'
import CellDirtyDiffStrip from './CellDirtyDiffStrip.vue'
import { useTabulaCellEnv } from './cellEnv'

interface CheckboxCellProps {
    true_label?: string | undefined
    false_label?: string | undefined
    label?: string | null | undefined
}

const props = defineProps<CellComponentProps<boolean | number | string | null, CheckboxCellProps>>()
const env = useTabulaCellEnv()

const {
    canInteract: canToggle,
    stagedEntry,
    isDirty,
    isAiStaged,
    effectiveValue,
    commitOrStage,
} = useCellBatchState(props, env, 'toggle')

const isChecked = computed(() => isTruthyCellValue(effectiveValue.value))

function formatCheckboxDisplay(val: unknown): string {
    return isTruthyCellValue(val)
        ? (props.componentProps.true_label ?? 'Yes')
        : (props.componentProps.false_label ?? 'No')
}

const beforeDisplay = computed(
    () =>
        stagedEntry.value?.currentDisplay ??
        formatCheckboxDisplay(stagedEntry.value?.originalValue),
)
const afterDisplay = computed(
    () => stagedEntry.value?.proposedDisplay ?? formatCheckboxDisplay(effectiveValue.value),
)
const showDiffStrip = computed(
    () =>
        isDirty.value &&
        stagedEntry.value !== undefined &&
        stagedEntry.value.originalValue !== undefined,
)

async function onChange(event: Event): Promise<void> {
    if (!canToggle.value || props.isBusy) {
        return
    }
    const target = event.target
    if (!(target instanceof HTMLInputElement)) {
        return
    }
    const revert = (): void => {
        target.checked = isChecked.value
    }
    await commitOrStage(target.checked, {
        onCancelled: revert,
        onError: revert,
    })
}
</script>

<template>
    <div
        class="flex flex-col gap-1"
        :data-tabula-cell-dirty="isDirty ? 'true' : undefined"
        :data-tabula-cell-ai-staged="isAiStaged ? 'true' : undefined"
        :class="isDirty ? 'rounded ring-2 ring-amber-400/70 bg-amber-50/40 dark:bg-amber-950/20' : ''"
    >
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
                data-tabula-editable-trigger
                class="h-4 w-4 rounded border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 disabled:cursor-not-allowed"
                @change="onChange"
            />
            <span v-if="componentProps.label">{{ componentProps.label }}</span>
        </label>

        <CellDirtyDiffStrip
            v-if="showDiffStrip"
            :row-key="row._key"
            :column-key="column.key"
            :column-label="column.label"
            :before-display="beforeDisplay"
            :after-display="afterDisplay"
        />

        <p v-if="error !== null" role="alert" class="text-xs text-tabula-danger">
            {{ error }}
        </p>
    </div>
</template>

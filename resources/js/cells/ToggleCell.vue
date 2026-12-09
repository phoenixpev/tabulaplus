<script setup lang="ts">
import { computed } from 'vue'
import { useCellBatchState } from '../composables/useCellBatchState'
import type { CellComponentProps } from '../types/components'
import { isTruthyCellValue } from '../utils/cellValues'
import CellDirtyDiffStrip from './CellDirtyDiffStrip.vue'
import { useTabulaCellEnv } from './cellEnv'

interface ToggleCellProps {
    true_label?: string | undefined
    false_label?: string | undefined
    on_label?: string | undefined
    off_label?: string | undefined
}

const props = defineProps<CellComponentProps<boolean | number | string | null, ToggleCellProps>>()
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

function formatToggleDisplay(val: unknown): string {
    return isTruthyCellValue(val)
        ? (props.componentProps.on_label ?? props.componentProps.true_label ?? 'On')
        : (props.componentProps.off_label ?? props.componentProps.false_label ?? 'Off')
}

const stateLabel = computed(() => formatToggleDisplay(effectiveValue.value))
const beforeDisplay = computed(
    () => stagedEntry.value?.currentDisplay ?? formatToggleDisplay(stagedEntry.value?.originalValue),
)
const afterDisplay = computed(() => stagedEntry.value?.proposedDisplay ?? stateLabel.value)
const showDiffStrip = computed(
    () =>
        isDirty.value &&
        stagedEntry.value !== undefined &&
        stagedEntry.value.originalValue !== undefined,
)

async function onToggle(): Promise<void> {
    await commitOrStage(!isChecked.value, {
        // Error state is handled via props.error by useComponentInteractions.
        onError: () => {},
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

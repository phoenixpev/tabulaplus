<script setup lang="ts">
import { computed, useTemplateRef } from 'vue'
import { resolveIcon } from '../icons'
import CellDirtyDiffStrip from './CellDirtyDiffStrip.vue'
import { useTabulaCellEnv } from './cellEnv'

const {
    isEditing,
    canEdit,
    isBusy,
    isDirty,
    columnLabel,
    displayError,
    rowKey,
    columnKey,
    fallbackBeforeDisplay,
    fallbackAfterDisplay,
    editRowAlignClass = 'items-center',
    triggerClass = '',
    rootClass = '',
    displayWrapperClass = '',
} = defineProps<{
    isEditing: boolean
    canEdit: boolean
    isBusy: boolean
    isDirty: boolean
    columnLabel: string
    displayError: string | null
    rowKey?: string | undefined
    columnKey?: string | undefined
    fallbackBeforeDisplay?: string | undefined
    fallbackAfterDisplay?: string | undefined
    editRowAlignClass?: string | undefined
    triggerClass?: string | undefined
    rootClass?: string | undefined
    displayWrapperClass?: string | undefined
}>()

const emit = defineEmits<{
    start: []
    save: []
    cancel: []
}>()

const env = useTabulaCellEnv()
const triggerEl = useTemplateRef<HTMLButtonElement>('triggerEl')

const pencilIcon = computed(() => resolveIcon('pencil', env.icons))
const checkIcon = computed(() => resolveIcon('check', env.icons))
const clearIcon = computed(() => resolveIcon('x', env.icons))

const stagedEntry = computed(() =>
    rowKey !== undefined && columnKey !== undefined
        ? env.dirtyCells.value.get(`${rowKey}:${columnKey}`)
        : undefined,
)
const isAiStaged = computed(() => stagedEntry.value?.source === 'ai')
const beforeDisplay = computed(
    () => stagedEntry.value?.currentDisplay ?? fallbackBeforeDisplay ?? '—',
)
const afterDisplay = computed(
    () => stagedEntry.value?.proposedDisplay ?? fallbackAfterDisplay ?? '—',
)
const showDiffStrip = computed(
    () =>
        isDirty &&
        !isEditing &&
        rowKey !== undefined &&
        columnKey !== undefined &&
        stagedEntry.value !== undefined &&
        stagedEntry.value.originalValue !== undefined,
)

defineExpose({
    triggerEl,
})
</script>

<template>
    <div
        class="flex flex-col gap-1"
        :data-tabula-cell-dirty="isDirty ? 'true' : undefined"
        :data-tabula-cell-ai-staged="isAiStaged ? 'true' : undefined"
        :class="[
            rootClass,
            isDirty ? 'rounded ring-2 ring-amber-400/70 bg-amber-50/40 dark:bg-amber-950/20' : '',
        ]"
    >
        <div
            v-if="isEditing"
            class="flex gap-1.5"
            :class="editRowAlignClass"
            data-tabula-stop-row-click
        >
            <slot name="input" />

            <button
                type="button"
                data-tabula-stop-row-click
                :disabled="isBusy"
                :aria-label="`Save ${columnLabel}`"
                class="inline-flex min-h-7 min-w-7 shrink-0 items-center justify-center rounded-md border border-tabula-border bg-tabula-surface px-1.5 text-emerald-600 hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 dark:text-emerald-400"
                @mousedown.prevent
                @click.stop="emit('save')"
            >
                <component :is="checkIcon" class="h-3.5 w-3.5" />
            </button>

            <button
                type="button"
                data-tabula-stop-row-click
                :disabled="isBusy"
                :aria-label="`Cancel editing ${columnLabel}`"
                class="inline-flex min-h-7 min-w-7 shrink-0 items-center justify-center rounded-md border border-tabula-border bg-tabula-surface px-1.5 text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2"
                @mousedown.prevent
                @click.stop="emit('cancel')"
            >
                <component :is="clearIcon" class="h-3.5 w-3.5" />
            </button>
        </div>

        <div v-else :class="displayWrapperClass">
            <button
                v-if="canEdit"
                ref="triggerEl"
                type="button"
                data-tabula-stop-row-click
                data-tabula-editable-trigger
                :disabled="isBusy"
                :aria-label="`Edit ${columnLabel}`"
                class="group inline-flex min-h-7 min-w-6 items-center gap-1.5 rounded px-1.5 py-0.5 transition-colors hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2"
                :class="[triggerClass, isBusy ? 'opacity-60' : '']"
                @click.stop="emit('start')"
            >
                <slot name="display" />
                <component
                    :is="pencilIcon"
                    class="h-3 w-3 shrink-0 text-tabula-muted opacity-60 transition-opacity group-hover:opacity-100"
                />
            </button>

            <slot v-else name="readonly" />
            <slot name="after-display" />
        </div>

        <CellDirtyDiffStrip
            v-if="showDiffStrip && rowKey !== undefined && columnKey !== undefined"
            :row-key="rowKey"
            :column-key="columnKey"
            :column-label="columnLabel"
            :before-display="beforeDisplay"
            :after-display="afterDisplay"
        />

        <p v-if="displayError !== null" role="alert" class="text-xs text-tabula-danger">
            {{ displayError }}
        </p>
    </div>
</template>

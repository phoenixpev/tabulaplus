<script setup lang="ts">
import { computed, useTemplateRef } from 'vue'
import { useEditableCell } from '../composables/useEditableCell'
import { formatNumber } from '../formatters'
import type { CellComponentProps } from '../types/components'
import InlineEditCellFrame from './InlineEditCellFrame.vue'
import { useTabulaCellEnv } from './cellEnv'

interface EditableNumberCellProps {
    decimals?: number | undefined
    prefix?: string | null | undefined
    suffix?: string | null | undefined
    locale?: string | null | undefined
    empty_text?: string | null | undefined
    min?: number | null | undefined
    max?: number | null | undefined
    step?: number | null | undefined
    nullable?: boolean | undefined
}

const props = defineProps<CellComponentProps<number | string | null, EditableNumberCellProps>>()
const env = useTabulaCellEnv()

const inputEl = useTemplateRef<HTMLInputElement>('inputEl')
const frameRef = useTemplateRef<InstanceType<typeof InlineEditCellFrame>>('frameEl')

const {
    isEditing,
    draft,
    displayError,
    canEdit,
    isDirty,
    effectiveValue,
    isEmpty,
    startEditing,
    cancelEditing,
    commitEditing,
    onBlur,
    onCompositionStart,
    onCompositionEnd,
    onEnterKeydown,
    onEscapeKeydown,
    onTabKeydown,
} = useEditableCell<number | string | null, number | null>({
    props,
    env,
    inputEl: () => inputEl.value,
    triggerEl: () => frameRef.value?.triggerEl,
    toDraft: (value, empty) => (empty ? '' : String(value)),
    parseDraft: (currentDraft) => {
        const trimmed = String(currentDraft ?? '').trim()
        if (trimmed === '') {
            return { ok: true, value: null }
        }
        const parsed = Number(trimmed)
        if (!Number.isFinite(parsed)) {
            return { ok: false, error: 'Enter a valid number.' }
        }
        return { ok: true, value: parsed }
    },
    isUnchanged: (nextValue, currentValue) =>
        nextValue !== null &&
        (nextValue === currentValue ||
            (typeof currentValue === 'string' &&
                currentValue.trim() !== '' &&
                Number(currentValue) === nextValue)),
})

function formatDisplayNumber(val: number | string | null | undefined): string {
    return formatNumber(
        val,
        {
            locale: props.componentProps.locale ?? env.locale.value,
            timezone: env.timezone.value,
            column: props.column,
            row: props.row,
            decimals: props.componentProps.decimals,
            prefix: props.componentProps.prefix ?? undefined,
            suffix: props.componentProps.suffix ?? undefined,
            emptyText: props.componentProps.empty_text ?? undefined,
        },
        env.formatters,
    )
}

const formatted = computed(() => formatDisplayNumber(effectiveValue.value))
const stagedOriginalValue = computed(
    () => env.dirtyCells.value.get(`${props.row._key}:${props.column.key}`)?.originalValue,
)
const fallbackBeforeDisplay = computed(() =>
    stagedOriginalValue.value !== undefined
        ? formatDisplayNumber(stagedOriginalValue.value as number | string | null)
        : '—',
)
</script>

<template>
    <InlineEditCellFrame
        ref="frameEl"
        :is-editing="isEditing"
        :can-edit="canEdit"
        :is-busy="isBusy"
        :is-dirty="isDirty"
        :column-label="column.label"
        :display-error="displayError"
        :row-key="row._key"
        :column-key="column.key"
        :fallback-before-display="fallbackBeforeDisplay"
        :fallback-after-display="formatted"
        :trigger-class="[
            'font-mono text-xs tabular-nums',
            isEmpty ? 'text-tabula-muted' : 'text-tabula-text',
        ].join(' ')"
        @start="startEditing"
        @save="commitEditing"
        @cancel="cancelEditing"
    >
        <template #input>
            <input
                ref="inputEl"
                v-model="draft"
                type="number"
                :min="componentProps.min ?? undefined"
                :max="componentProps.max ?? undefined"
                :step="componentProps.step ?? 'any'"
                :disabled="isBusy"
                :aria-label="`Edit ${column.label}`"
                :aria-invalid="displayError !== null ? 'true' : undefined"
                data-tabula-stop-row-click
                class="min-h-8 w-28 rounded-md border bg-tabula-surface px-2 py-1 font-mono text-xs tabular-nums text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-0"
                :class="displayError !== null ? 'border-tabula-danger' : 'border-tabula-border'"
                @compositionstart="onCompositionStart"
                @compositionend="onCompositionEnd"
                @keydown.enter="onEnterKeydown"
                @keydown.escape="onEscapeKeydown"
                @keydown.tab="onTabKeydown"
                @blur="onBlur"
            />
        </template>

        <template #display>
            <span>{{ formatted }}</span>
        </template>

        <template #readonly>
            <span
                class="font-mono text-xs tabular-nums"
                :class="isEmpty ? 'text-tabula-muted' : 'text-tabula-text'"
            >
                {{ formatted }}
            </span>
        </template>
    </InlineEditCellFrame>
</template>

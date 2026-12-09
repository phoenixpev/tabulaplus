<script setup lang="ts">
import { computed, useTemplateRef } from 'vue'
import { useEditableCell } from '../composables/useEditableCell'
import { formatDate } from '../formatters'
import type { CellComponentProps } from '../types/components'
import { toDateInputString } from '../utils/cellValues'
import InlineEditCellFrame from './InlineEditCellFrame.vue'
import { useTabulaCellEnv } from './cellEnv'

interface EditableDateCellProps {
    format?: 'date' | 'datetime' | 'relative' | undefined
    timezone?: string | null | undefined
    tooltip_format?: 'date' | 'datetime' | null | undefined
    empty_text?: string | null | undefined
    with_time?: boolean | undefined
    min_date?: string | null | undefined
    max_date?: string | null | undefined
    nullable?: boolean | undefined
}

const props = defineProps<CellComponentProps<string | number | null, EditableDateCellProps>>()
const env = useTabulaCellEnv()

const inputEl = useTemplateRef<HTMLInputElement>('inputEl')
const frameRef = useTemplateRef<InstanceType<typeof InlineEditCellFrame>>('frameEl')

const activeTimezone = computed(() => props.componentProps.timezone ?? env.timezone.value)
const withTime = computed(() => props.componentProps.with_time === true)

function toInputString(val: string | number | null): string {
    return toDateInputString(val, withTime.value, activeTimezone.value)
}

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
} = useEditableCell<string | number | null, string | null>({
    props,
    env,
    inputEl: () => inputEl.value,
    triggerEl: () => frameRef.value?.triggerEl,
    focusInput: () => inputEl.value?.focus(),
    toDraft: (value) => toInputString(value),
    parseDraft: (currentDraft) => {
        const trimmed = String(currentDraft ?? '').trim()
        if (trimmed === '') {
            return { ok: true, value: props.componentProps.nullable ? null : '' }
        }
        return { ok: true, value: trimmed }
    },
    isUnchanged: (nextValue, currentValue) =>
        nextValue !== null && nextValue !== '' && nextValue === toInputString(currentValue),
})

function formatDisplayDate(val: string | number | null | undefined): string {
    return formatDate(
        val,
        {
            locale: env.locale.value,
            timezone: activeTimezone.value,
            column: props.column,
            row: props.row,
            format: props.componentProps.format ?? (withTime.value ? 'datetime' : 'date'),
            emptyText: props.componentProps.empty_text ?? undefined,
        },
        env.formatters,
    )
}

const formatted = computed(() => formatDisplayDate(effectiveValue.value))
const stagedOriginalValue = computed(
    () => env.dirtyCells.value.get(`${props.row._key}:${props.column.key}`)?.originalValue,
)
const fallbackBeforeDisplay = computed(() =>
    stagedOriginalValue.value !== undefined
        ? formatDisplayDate(stagedOriginalValue.value as string | number | null)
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
            'text-xs tabular-nums',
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
                :type="withTime ? 'datetime-local' : 'date'"
                :min="componentProps.min_date ?? undefined"
                :max="componentProps.max_date ?? undefined"
                :disabled="isBusy"
                :aria-label="`Edit ${column.label}`"
                :aria-invalid="displayError !== null ? 'true' : undefined"
                data-tabula-stop-row-click
                class="min-h-8 rounded-md border bg-tabula-surface px-2 py-1 text-xs tabular-nums text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-0"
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
            <time v-if="!isEmpty" :datetime="String(effectiveValue)">{{ formatted }}</time>
            <span v-else>{{ formatted }}</span>
        </template>

        <template #readonly>
            <span v-if="isEmpty" class="text-xs text-tabula-muted">{{ formatted }}</span>
            <time
                v-else
                :datetime="String(effectiveValue)"
                class="whitespace-nowrap text-xs tabular-nums text-tabula-muted"
            >
                {{ formatted }}
            </time>
        </template>
    </InlineEditCellFrame>
</template>

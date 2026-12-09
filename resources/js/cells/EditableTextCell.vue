<script setup lang="ts">
import { computed, useTemplateRef } from 'vue'
import { useEditableCell } from '../composables/useEditableCell'
import type { CellComponentProps } from '../types/components'
import CellCopyButton from './CellCopyButton.vue'
import InlineEditCellFrame from './InlineEditCellFrame.vue'
import { useTabulaCellEnv } from './cellEnv'

interface EditableTextCellProps {
    monospace?: boolean | undefined
    copyable?: boolean | undefined
    empty_text?: string | null | undefined
    placeholder?: string | null | undefined
    multiline?: boolean | undefined
    nullable?: boolean | undefined
}

const props = defineProps<CellComponentProps<unknown, EditableTextCellProps>>()
const env = useTabulaCellEnv()

const inputEl = useTemplateRef<HTMLInputElement>('inputEl')
const textareaEl = useTemplateRef<HTMLTextAreaElement>('textareaEl')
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
} = useEditableCell<unknown, string | null>({
    props,
    env,
    inputEl: () => (props.componentProps.multiline ? textareaEl.value : inputEl.value),
    triggerEl: () => frameRef.value?.triggerEl,
    toDraft: (value) => (value === null || value === undefined ? '' : String(value)),
    parseDraft: (currentDraft) => {
        const text = String(currentDraft)
        if (props.componentProps.nullable && text.trim() === '') {
            return { ok: true, value: null }
        }
        return { ok: true, value: text }
    },
    isUnchanged: (nextValue, currentValue) => {
        const currentComparable = currentValue === undefined ? null : currentValue
        const raw = currentComparable === null ? '' : String(currentComparable)
        if (
            nextValue === currentComparable ||
            (nextValue === '' && currentComparable === null && !props.componentProps.nullable)
        ) {
            return nextValue === raw && raw !== ''
        }
        return false
    },
})

const rawText = computed(() =>
    effectiveValue.value === null || effectiveValue.value === undefined
        ? ''
        : String(effectiveValue.value),
)

function formatDisplayText(val: unknown): string {
    if (val === null || val === undefined || val === '') {
        return props.componentProps.empty_text ?? props.componentProps.placeholder ?? '—'
    }
    return String(val)
}

const stagedOriginalValue = computed(
    () => env.dirtyCells.value.get(`${props.row._key}:${props.column.key}`)?.originalValue,
)
const fallbackBeforeDisplay = computed(() => formatDisplayText(stagedOriginalValue.value))
const fallbackAfterDisplay = computed(() => formatDisplayText(effectiveValue.value))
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
        :fallback-after-display="fallbackAfterDisplay"
        root-class="text-start"
        :edit-row-align-class="componentProps.multiline ? 'items-start' : 'items-center'"
        display-wrapper-class="inline-flex items-center gap-1.5"
        :trigger-class="[
            'text-start',
            componentProps.monospace ? 'font-mono text-xs' : 'text-sm',
            isEmpty ? 'text-tabula-muted' : 'text-tabula-text',
        ].join(' ')"
        @start="startEditing"
        @save="commitEditing"
        @cancel="cancelEditing"
    >
        <template #input>
            <textarea
                v-if="componentProps.multiline"
                ref="textareaEl"
                v-model="draft"
                rows="2"
                :placeholder="componentProps.placeholder ?? undefined"
                :disabled="isBusy"
                :aria-label="`Edit ${column.label}`"
                :aria-invalid="displayError !== null ? 'true' : undefined"
                data-tabula-stop-row-click
                class="min-h-14 w-full min-w-36 rounded-md border bg-tabula-surface px-2 py-1 text-sm text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-0"
                :class="[
                    displayError !== null ? 'border-tabula-danger' : 'border-tabula-border',
                    componentProps.monospace ? 'font-mono text-xs' : '',
                ]"
                @compositionstart="onCompositionStart"
                @compositionend="onCompositionEnd"
                @keydown.ctrl.enter="onEnterKeydown"
                @keydown.meta.enter="onEnterKeydown"
                @keydown.escape="onEscapeKeydown"
                @keydown.tab="onTabKeydown"
                @blur="onBlur"
            />
            <input
                v-else
                ref="inputEl"
                v-model="draft"
                type="text"
                :placeholder="componentProps.placeholder ?? undefined"
                :disabled="isBusy"
                :aria-label="`Edit ${column.label}`"
                :aria-invalid="displayError !== null ? 'true' : undefined"
                data-tabula-stop-row-click
                class="min-h-8 w-full min-w-32 rounded-md border bg-tabula-surface px-2 py-1 text-sm text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-0"
                :class="[
                    displayError !== null ? 'border-tabula-danger' : 'border-tabula-border',
                    componentProps.monospace ? 'font-mono text-xs' : '',
                ]"
                @compositionstart="onCompositionStart"
                @compositionend="onCompositionEnd"
                @keydown.enter="onEnterKeydown"
                @keydown.escape="onEscapeKeydown"
                @keydown.tab="onTabKeydown"
                @blur="onBlur"
            />
        </template>

        <template #display>
            <span>{{ isEmpty ? (componentProps.empty_text ?? componentProps.placeholder ?? '—') : rawText }}</span>
        </template>

        <template #readonly>
            <span
                :class="[
                    componentProps.monospace ? 'font-mono text-xs' : 'text-sm',
                    isEmpty ? 'text-tabula-muted' : 'text-tabula-text',
                ]"
            >
                {{ isEmpty ? (componentProps.empty_text ?? '—') : rawText }}
            </span>
        </template>

        <template #after-display>
            <CellCopyButton
                v-if="componentProps.copyable && !isEmpty"
                :text="rawText"
                :column-label="column.label"
            />
        </template>
    </InlineEditCellFrame>
</template>

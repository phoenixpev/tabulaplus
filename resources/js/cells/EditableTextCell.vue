<script setup lang="ts">
import { computed, nextTick, onScopeDispose, shallowRef, useTemplateRef } from 'vue'
import { resolveIcon } from '../icons'
import { TableHttpError } from '../transports/types'
import type { CellComponentProps } from '../types/components'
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

const isEditing = shallowRef(false)
const draft = shallowRef('')
const localError = shallowRef<string | null>(null)
const copied = shallowRef(false)
let copyTimer: ReturnType<typeof setTimeout> | undefined
let isComposing = false

const inputEl = useTemplateRef<HTMLInputElement>('inputEl')
const textareaEl = useTemplateRef<HTMLTextAreaElement>('textareaEl')
const triggerEl = useTemplateRef<HTMLButtonElement>('triggerEl')

onScopeDispose(() => {
    if (copyTimer !== undefined) {
        clearTimeout(copyTimer)
    }
})

const canEdit = computed(() => props.allowedInteractions.includes('update'))
const cellDirtyKey = computed(() => `${props.row._key}:${props.column.key}`)
const stagedEntry = computed(() => env.dirtyCells.value.get(cellDirtyKey.value))
const isDirty = computed(() => stagedEntry.value !== undefined)
const effectiveValue = computed(() =>
    stagedEntry.value !== undefined ? stagedEntry.value.value : props.value,
)
const rawText = computed(() => {
    if (effectiveValue.value === null || effectiveValue.value === undefined) {
        return ''
    }
    return String(effectiveValue.value)
})
const isEmpty = computed(() => rawText.value === '')
const displayError = computed(() => props.error ?? localError.value)

const pencilIcon = computed(() => resolveIcon('pencil', env.icons))
const checkIcon = computed(() => resolveIcon('check', env.icons))
const copyIcon = computed(() => resolveIcon('copy', env.icons))
const clearIcon = computed(() => resolveIcon('x', env.icons))

async function startEditing(): Promise<void> {
    if (!canEdit.value || props.isBusy) {
        return
    }
    isComposing = false
    localError.value = null
    draft.value = rawText.value
    isEditing.value = true
    await nextTick()
    if (props.componentProps.multiline) {
        textareaEl.value?.focus()
        textareaEl.value?.select()
    } else {
        inputEl.value?.focus()
        inputEl.value?.select()
    }
}

function cancelEditing(): void {
    isComposing = false
    isEditing.value = false
    localError.value = null
    void nextTick(() => triggerEl.value?.focus())
}

function onCompositionStart(): void {
    isComposing = true
}

function onCompositionEnd(event: CompositionEvent): void {
    isComposing = false
    const target = event.target
    if (target instanceof HTMLInputElement || target instanceof HTMLTextAreaElement) {
        draft.value = target.value
    }
}

function onInputEnterKeydown(event: KeyboardEvent): void {
    if (isComposing || event.isComposing) {
        return
    }
    event.preventDefault()
    void commitEditing()
}

function onEscapeKeydown(event: KeyboardEvent): void {
    if (isComposing || event.isComposing) {
        return
    }
    event.preventDefault()
    cancelEditing()
}

function onTextareaModifierEnterKeydown(event: KeyboardEvent): void {
    if (isComposing || event.isComposing) {
        return
    }
    event.preventDefault()
    void commitEditing()
}

function buildPayloadValue(): string | null {
    const trimmed = draft.value
    if (props.componentProps.nullable && trimmed.trim() === '') {
        return null
    }
    return trimmed
}

async function onBlur(): Promise<void> {
    if (!isEditing.value || !env.precognitionEnabled.value) {
        return
    }
    const payload = { value: buildPayloadValue() }
    if (props.validate) {
        await props.validate('update', payload, ['value'])
    } else if (env.validateCellInteraction) {
        await env.validateCellInteraction(props.row._key, props.column.key, 'update', payload, ['value'])
    }
}

async function commitEditing(): Promise<void> {
    if (!isEditing.value || props.isBusy) {
        return
    }
    localError.value = null
    const nextValue = buildPayloadValue()
    if (env.isBatchEditMode.value && env.stageCellChange) {
        env.stageCellChange(props.row._key, props.column.key, nextValue, {
            interaction: 'update',
            payload: { value: nextValue },
        })
        isEditing.value = false
        return
    }
    const currentComparable = effectiveValue.value === undefined ? null : effectiveValue.value
    if (nextValue === currentComparable || (nextValue === '' && currentComparable === null && !props.componentProps.nullable)) {
        // If unchanged string value, skip no-op request unless clearing to non-nullable empty string.
        if (nextValue === rawText.value && !isEmpty.value) {
            isEditing.value = false
            return
        }
    }

    try {
        const res = await props.invoke(
            'update',
            { value: nextValue },
            { optimisticValue: nextValue },
        )
        if (!res.ok && res.meta['cancelled'] === true) {
            isEditing.value = false
            return
        }
        isEditing.value = false
        void nextTick(() => triggerEl.value?.focus())
    } catch (err) {
        if (err instanceof TableHttpError && err.isVersionConflict) {
            isEditing.value = false
        }
    }
}

async function onTabKeydown(event: KeyboardEvent): Promise<void> {
    if (isComposing || event.isComposing) {
        return
    }
    if (!env.isBatchEditMode.value || !env.stageCellChange) {
        return
    }
    const rootTable =
        inputEl.value?.closest('[data-tabula-table]') ??
        textareaEl.value?.closest('[data-tabula-table]')
    await commitEditing()
    await nextTick()
    if (!rootTable || !triggerEl.value) {
        return
    }
    const triggers = Array.from(
        rootTable.querySelectorAll<HTMLElement>('[data-tabula-editable-trigger]'),
    )
    const idx = triggers.indexOf(triggerEl.value)
    const target = idx >= 0 ? triggers[idx + (event.shiftKey ? -1 : 1)] : undefined
    if (target) {
        event.preventDefault()
        target.focus()
    }
}

async function copyText(): Promise<void> {
    if (rawText.value === '' || typeof navigator === 'undefined' || !navigator.clipboard) {
        return
    }
    try {
        await navigator.clipboard.writeText(rawText.value)
        copied.value = true
        if (copyTimer !== undefined) {
            clearTimeout(copyTimer)
        }
        copyTimer = setTimeout(() => {
            copied.value = false
            copyTimer = undefined
        }, 1500)
    } catch {
        // Ignore clipboard denial errors gracefully.
    }
}
</script>

<template>
    <div
        class="flex flex-col gap-1 text-start"
        :data-tabula-cell-dirty="isDirty ? 'true' : undefined"
        :class="isDirty ? 'rounded ring-2 ring-amber-400/70 bg-amber-50/40 dark:bg-amber-950/20' : ''"
    >
        <div v-if="isEditing" class="flex items-start gap-1.5" data-tabula-stop-row-click>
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
                @keydown.ctrl.enter="onTextareaModifierEnterKeydown"
                @keydown.meta.enter="onTextareaModifierEnterKeydown"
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
                @keydown.enter="onInputEnterKeydown"
                @keydown.escape="onEscapeKeydown"
                @keydown.tab="onTabKeydown"
                @blur="onBlur"
            />

            <button
                type="button"
                data-tabula-stop-row-click
                :disabled="isBusy"
                :aria-label="`Save ${column.label}`"
                class="inline-flex min-h-7 min-w-7 shrink-0 items-center justify-center rounded-md border border-tabula-border bg-tabula-surface px-1.5 text-emerald-600 hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 dark:text-emerald-400"
                @mousedown.prevent
                @click.stop="commitEditing"
            >
                <component :is="checkIcon" class="h-3.5 w-3.5" />
            </button>

            <button
                type="button"
                data-tabula-stop-row-click
                :disabled="isBusy"
                :aria-label="`Cancel editing ${column.label}`"
                class="inline-flex min-h-7 min-w-7 shrink-0 items-center justify-center rounded-md border border-tabula-border bg-tabula-surface px-1.5 text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2"
                @mousedown.prevent
                @click.stop="cancelEditing"
            >
                <component :is="clearIcon" class="h-3.5 w-3.5" />
            </button>
        </div>

        <div v-else class="inline-flex items-center gap-1.5">
            <button
                v-if="canEdit"
                ref="triggerEl"
                type="button"
                data-tabula-stop-row-click
                data-tabula-editable-trigger
                :disabled="isBusy"
                :aria-label="`Edit ${column.label}`"
                class="group inline-flex min-h-7 min-w-6 items-center gap-1.5 rounded px-1.5 py-0.5 text-start transition-colors hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2"
                :class="[
                    componentProps.monospace ? 'font-mono text-xs' : 'text-sm',
                    isEmpty ? 'text-tabula-muted' : 'text-tabula-text',
                    isBusy ? 'opacity-60' : '',
                ]"
                @click.stop="startEditing"
            >
                <span>{{ isEmpty ? (componentProps.empty_text ?? componentProps.placeholder ?? '—') : rawText }}</span>
                <component
                    :is="pencilIcon"
                    class="h-3 w-3 shrink-0 text-tabula-muted opacity-60 transition-opacity group-hover:opacity-100"
                />
            </button>

            <span
                v-else
                :class="[
                    componentProps.monospace ? 'font-mono text-xs' : 'text-sm',
                    isEmpty ? 'text-tabula-muted' : 'text-tabula-text',
                ]"
            >
                {{ isEmpty ? (componentProps.empty_text ?? '—') : rawText }}
            </span>

            <button
                v-if="componentProps.copyable && !isEmpty"
                type="button"
                data-tabula-stop-row-click
                :aria-label="copied ? `Copied ${column.label}` : `Copy ${column.label}`"
                class="inline-flex min-h-6 min-w-6 items-center justify-center rounded border border-tabula-border px-1.5 py-0.5 text-xs text-tabula-muted transition-colors hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2"
                @click.stop="copyText"
            >
                <component
                    :is="checkIcon"
                    v-if="copied"
                    class="h-3 w-3 text-emerald-600 dark:text-emerald-400"
                />
                <component :is="copyIcon" v-else class="h-3 w-3" />
            </button>
        </div>

        <p v-if="displayError !== null" role="alert" class="text-xs text-tabula-danger">
            {{ displayError }}
        </p>
    </div>
</template>

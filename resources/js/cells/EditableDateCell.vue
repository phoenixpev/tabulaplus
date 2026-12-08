<script setup lang="ts">
import { computed, nextTick, shallowRef, useTemplateRef } from 'vue'
import { formatDate, getCachedDateFormatter } from '../formatters'
import { resolveIcon } from '../icons'
import { TableHttpError } from '../transports/types'
import type { CellComponentProps } from '../types/components'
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

const isEditing = shallowRef(false)
const draft = shallowRef('')
const localError = shallowRef<string | null>(null)

const inputEl = useTemplateRef<HTMLInputElement>('inputEl')
const triggerEl = useTemplateRef<HTMLButtonElement>('triggerEl')

const canEdit = computed(() => props.allowedInteractions.includes('update'))
const cellDirtyKey = computed(() => `${props.row._key}:${props.column.key}`)
const stagedEntry = computed(() => env.dirtyCells.value.get(cellDirtyKey.value))
const isDirty = computed(() => stagedEntry.value !== undefined)
const effectiveValue = computed<string | number | null>(() =>
    stagedEntry.value !== undefined
        ? (stagedEntry.value.value as string | number | null)
        : props.value,
)
const isEmpty = computed(
    () => effectiveValue.value === null || effectiveValue.value === undefined || effectiveValue.value === '',
)
const activeTimezone = computed(() => props.componentProps.timezone ?? env.timezone.value)
const withTime = computed(() => props.componentProps.with_time === true)
const displayError = computed(() => props.error ?? localError.value)

const formatted = computed(() =>
    formatDate(
        effectiveValue.value,
        {
            locale: env.locale.value,
            timezone: activeTimezone.value,
            column: props.column,
            row: props.row,
            format: props.componentProps.format ?? (withTime.value ? 'datetime' : 'date'),
            emptyText: props.componentProps.empty_text ?? undefined,
        },
        env.formatters,
    ),
)

const pencilIcon = computed(() => resolveIcon('pencil', env.icons))
const checkIcon = computed(() => resolveIcon('check', env.icons))
const clearIcon = computed(() => resolveIcon('x', env.icons))

const validTimezoneCache = new Map<string, boolean>()

function isValidTimeZone(tz: string): boolean {
    const cached = validTimezoneCache.get(tz)
    if (cached !== undefined) {
        return cached
    }
    let valid = false
    try {
        new Intl.DateTimeFormat('en-CA', { timeZone: tz })
        valid = true
    } catch {
        valid = false
    }
    validTimezoneCache.set(tz, valid)
    return valid
}

function toInputString(val: string | number | null): string {
    if (val === null || val === undefined || val === '') {
        return ''
    }
    const str = String(val).trim()
    if (!withTime.value && /^\d{4}-\d{2}-\d{2}$/.test(str)) {
        return str
    }
    if (withTime.value && /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/.test(str)) {
        return str
    }

    const parsed = new Date(str)
    if (Number.isNaN(parsed.getTime())) {
        return ''
    }

    const tz = activeTimezone.value
    if (!isValidTimeZone(tz)) {
        return parsed.toISOString().slice(0, withTime.value ? 16 : 10)
    }

    const includeTime = withTime.value
    const parts = getCachedDateFormatter(
        'en-CA',
        () => ({
            timeZone: tz,
            year: 'numeric',
            month: '2-digit',
            day: '2-digit',
            ...(includeTime
                ? {
                      hour: '2-digit',
                      minute: '2-digit',
                      hourCycle: 'h23' as const,
                  }
                : {}),
        }),
        `en-CA|edc|${tz}|${includeTime ? 1 : 0}`,
    ).formatToParts(parsed)

    const lookup: Record<string, string> = {}
    for (const part of parts) {
        lookup[part.type] = part.value
    }

    const datePart = `${lookup['year'] ?? '2026'}-${lookup['month'] ?? '01'}-${lookup['day'] ?? '01'}`
    if (!includeTime) {
        return datePart
    }
    const hour = lookup['hour'] === '24' ? '00' : (lookup['hour'] ?? '00')
    const minute = lookup['minute'] ?? '00'
    return `${datePart}T${hour}:${minute}`
}

async function startEditing(): Promise<void> {
    if (!canEdit.value || props.isBusy) {
        return
    }
    localError.value = null
    draft.value = toInputString(effectiveValue.value)
    isEditing.value = true
    await nextTick()
    inputEl.value?.focus()
}

function cancelEditing(): void {
    isEditing.value = false
    localError.value = null
    void nextTick(() => triggerEl.value?.focus())
}

function buildPayloadValue(): string | null {
    const trimmed = draft.value.trim()
    if (trimmed === '') {
        return props.componentProps.nullable ? null : ''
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
    if (!env.isBatchEditMode.value || !env.stageCellChange) {
        return
    }
    const rootTable = inputEl.value?.closest('[data-tabula-table]')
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
</script>

<template>
    <div
        class="flex flex-col gap-1"
        :data-tabula-cell-dirty="isDirty ? 'true' : undefined"
        :class="isDirty ? 'rounded ring-2 ring-amber-400/70 bg-amber-50/40 dark:bg-amber-950/20' : ''"
    >
        <div v-if="isEditing" class="flex items-center gap-1.5" data-tabula-stop-row-click>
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
                @keydown.enter.prevent="commitEditing"
                @keydown.escape.prevent="cancelEditing"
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

        <div v-else>
            <button
                v-if="canEdit"
                ref="triggerEl"
                type="button"
                data-tabula-stop-row-click
                data-tabula-editable-trigger
                :disabled="isBusy"
                :aria-label="`Edit ${column.label}`"
                class="group inline-flex min-h-7 min-w-6 items-center gap-1.5 rounded px-1.5 py-0.5 text-xs tabular-nums transition-colors hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2"
                :class="[
                    isEmpty ? 'text-tabula-muted' : 'text-tabula-text',
                    isBusy ? 'opacity-60' : '',
                ]"
                @click.stop="startEditing"
            >
                <time v-if="!isEmpty" :datetime="String(effectiveValue)">{{ formatted }}</time>
                <span v-else>{{ formatted }}</span>
                <component
                    :is="pencilIcon"
                    class="h-3 w-3 shrink-0 text-tabula-muted opacity-60 transition-opacity group-hover:opacity-100"
                />
            </button>

            <span v-else-if="isEmpty" class="text-xs text-tabula-muted">{{ formatted }}</span>
            <time
                v-else
                :datetime="String(effectiveValue)"
                class="whitespace-nowrap text-xs tabular-nums text-tabula-muted"
            >
                {{ formatted }}
            </time>
        </div>

        <p v-if="displayError !== null" role="alert" class="text-xs text-tabula-danger">
            {{ displayError }}
        </p>
    </div>
</template>

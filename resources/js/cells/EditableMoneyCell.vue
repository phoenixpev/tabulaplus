<script setup lang="ts">
import { computed, nextTick, shallowRef, useTemplateRef } from 'vue'
import {
    formatMoney,
    getCurrencyExponent,
    majorToMinorUnits,
    minorToMajorInputString,
} from '../formatters'
import { resolveIcon } from '../icons'
import { TableHttpError } from '../transports/types'
import type { CellComponentProps } from '../types/components'
import { useTabulaCellEnv } from './cellEnv'

interface EditableMoneyCellProps {
    decimals?: number | undefined
    prefix?: string | null | undefined
    suffix?: string | null | undefined
    locale?: string | null | undefined
    empty_text?: string | null | undefined
    currency?: string | undefined
    currency_column?: string | null | undefined
    in_cents?: boolean | undefined
    currency_exponent?: number | undefined
    min?: number | null | undefined
    max?: number | null | undefined
    allow_negative?: boolean | undefined
    nullable?: boolean | undefined
}

const props = defineProps<CellComponentProps<number | string | null, EditableMoneyCellProps>>()
const env = useTabulaCellEnv()

const isEditing = shallowRef(false)
const draft = shallowRef<string | number>('')
const localError = shallowRef<string | null>(null)

const inputEl = useTemplateRef<HTMLInputElement>('inputEl')
const triggerEl = useTemplateRef<HTMLButtonElement>('triggerEl')

const canEdit = computed(() => props.allowedInteractions.includes('update'))
const cellDirtyKey = computed(() => `${props.row._key}:${props.column.key}`)
const stagedEntry = computed(() => env.dirtyCells.value.get(cellDirtyKey.value))
const isDirty = computed(() => stagedEntry.value !== undefined)
const effectiveValue = computed<number | string | null>(() =>
    stagedEntry.value !== undefined
        ? (stagedEntry.value.value as number | string | null)
        : props.value,
)
const isEmpty = computed(
    () => effectiveValue.value === null || effectiveValue.value === undefined || effectiveValue.value === '',
)
const displayError = computed(() => props.error ?? localError.value)

const activeCurrency = computed(() => {
    const rowOverride = props.row._component_props?.[props.column.key]?.['currency']
    if (typeof rowOverride === 'string' && rowOverride.trim() !== '') {
        return rowOverride.trim().toUpperCase()
    }
    const currencyCol = props.componentProps.currency_column
    if (currencyCol) {
        const cellCurrency = props.row.cells[currencyCol]
        if (typeof cellCurrency === 'string' && cellCurrency.trim() !== '') {
            return cellCurrency.trim().toUpperCase()
        }
    }
    return (props.componentProps.currency ?? 'USD').trim().toUpperCase()
})
const inCents = computed(() => props.componentProps.in_cents ?? true)
const exponent = computed(() => {
    const rowExp = props.row._component_props?.[props.column.key]?.['currency_exponent']
    if (typeof rowExp === 'number' && Number.isFinite(rowExp)) {
        return rowExp
    }
    if (
        props.componentProps.currency_column &&
        typeof props.row.cells[props.componentProps.currency_column] === 'string'
    ) {
        return getCurrencyExponent(activeCurrency.value)
    }
    return props.componentProps.currency_exponent ?? getCurrencyExponent(activeCurrency.value)
})

const formatted = computed(() =>
    formatMoney(
        effectiveValue.value,
        activeCurrency.value,
        {
            locale: props.componentProps.locale ?? env.locale.value,
            timezone: env.timezone.value,
            column: props.column,
            row: props.row,
            inCents: inCents.value,
            emptyText: props.componentProps.empty_text ?? undefined,
        },
        env.formatters,
    ),
)

const inputStep = computed(() => {
    if (!inCents.value) {
        return 'any'
    }
    if (exponent.value <= 0) {
        return '1'
    }
    return (1 / 10 ** exponent.value).toFixed(exponent.value)
})

const inputMin = computed(() => {
    const rawMin = props.componentProps.min
    const effectiveMin =
        props.componentProps.allow_negative === true
            ? rawMin
            : rawMin !== null && rawMin !== undefined
              ? Math.max(0, rawMin)
              : 0

    if (effectiveMin === null || effectiveMin === undefined) {
        return undefined
    }
    return inCents.value
        ? minorToMajorInputString(effectiveMin, exponent.value)
        : String(effectiveMin)
})

const inputMax = computed(() => {
    const rawMax = props.componentProps.max
    if (rawMax === null || rawMax === undefined) {
        return undefined
    }
    return inCents.value ? minorToMajorInputString(rawMax, exponent.value) : String(rawMax)
})

const pencilIcon = computed(() => resolveIcon('pencil', env.icons))
const checkIcon = computed(() => resolveIcon('check', env.icons))
const clearIcon = computed(() => resolveIcon('x', env.icons))

async function startEditing(): Promise<void> {
    if (!canEdit.value || props.isBusy) {
        return
    }
    localError.value = null
    if (isEmpty.value) {
        draft.value = ''
    } else if (inCents.value) {
        draft.value = minorToMajorInputString(effectiveValue.value, exponent.value)
    } else {
        draft.value = String(effectiveValue.value)
    }
    isEditing.value = true
    await nextTick()
    inputEl.value?.focus()
    inputEl.value?.select()
}

function cancelEditing(): void {
    isEditing.value = false
    localError.value = null
    void nextTick(() => triggerEl.value?.focus())
}

function parseDraft(): { ok: true; value: number | null } | { ok: false; error: string } {
    const trimmed = String(draft.value ?? '').trim()
    if (trimmed === '') {
        return { ok: true, value: null }
    }

    if (inCents.value) {
        const minor = majorToMinorUnits(trimmed, exponent.value)
        if (minor === null) {
            return { ok: false, error: 'Enter a valid monetary amount.' }
        }
        return { ok: true, value: minor }
    }

    const parsed = Number(trimmed)
    if (!Number.isFinite(parsed)) {
        return { ok: false, error: 'Enter a valid monetary amount.' }
    }
    return { ok: true, value: parsed }
}

async function onBlur(): Promise<void> {
    if (!isEditing.value || !env.precognitionEnabled.value) {
        return
    }
    const parsed = parseDraft()
    if (!parsed.ok) {
        return
    }
    const payload = { value: parsed.value }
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
    const parsed = parseDraft()
    if (!parsed.ok) {
        localError.value = parsed.error
        return
    }

    if (env.isBatchEditMode.value && env.stageCellChange) {
        env.stageCellChange(props.row._key, props.column.key, parsed.value, {
            interaction: 'update',
            payload: { value: parsed.value },
        })
        isEditing.value = false
        return
    }

    try {
        const res = await props.invoke(
            'update',
            { value: parsed.value },
            { optimisticValue: parsed.value },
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
            <div class="relative flex items-center">
                <span
                    class="pointer-events-none ps-2 text-[11px] font-semibold text-tabula-muted"
                >
                    {{ activeCurrency }}
                </span>
                <input
                    ref="inputEl"
                    v-model="draft"
                    type="number"
                    :min="inputMin"
                    :max="inputMax"
                    :step="inputStep"
                    :disabled="isBusy"
                    :aria-label="`Edit ${column.label} (${activeCurrency})`"
                    :aria-invalid="displayError !== null ? 'true' : undefined"
                    data-tabula-stop-row-click
                    class="ms-1 min-h-8 w-28 rounded-md border bg-tabula-surface px-2 py-1 font-mono text-xs tabular-nums text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-0"
                    :class="displayError !== null ? 'border-tabula-danger' : 'border-tabula-border'"
                    @keydown.enter.prevent="commitEditing"
                    @keydown.escape.prevent="cancelEditing"
                    @keydown.tab="onTabKeydown"
                    @blur="onBlur"
                />
            </div>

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
                class="group inline-flex min-h-7 min-w-6 items-center gap-1.5 rounded px-1.5 py-0.5 font-mono text-sm font-medium tabular-nums transition-colors hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2"
                :class="[
                    isEmpty ? 'text-tabula-muted' : 'text-tabula-text',
                    isBusy ? 'opacity-60' : '',
                ]"
                @click.stop="startEditing"
            >
                <span>{{ formatted }}</span>
                <component
                    :is="pencilIcon"
                    class="h-3 w-3 shrink-0 text-tabula-muted opacity-60 transition-opacity group-hover:opacity-100"
                />
            </button>

            <span
                v-else
                class="font-mono text-sm font-medium tabular-nums"
                :class="isEmpty ? 'text-tabula-muted' : 'text-tabula-text'"
            >
                {{ formatted }}
            </span>
        </div>

        <p v-if="displayError !== null" role="alert" class="text-xs text-tabula-danger">
            {{ displayError }}
        </p>
    </div>
</template>

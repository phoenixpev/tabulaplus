<script setup lang="ts">
import { computed, useTemplateRef } from 'vue'
import { useEditableCell } from '../composables/useEditableCell'
import {
    formatMoney,
    getCurrencyExponent,
    majorToMinorUnits,
    minorToMajorInputString,
} from '../formatters'
import type { CellComponentProps } from '../types/components'
import { resolveMoneyCurrency } from '../utils/cellValues'
import InlineEditCellFrame from './InlineEditCellFrame.vue'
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

const inputEl = useTemplateRef<HTMLInputElement>('inputEl')
const frameRef = useTemplateRef<InstanceType<typeof InlineEditCellFrame>>('frameEl')

const activeCurrency = computed(() =>
    resolveMoneyCurrency(props.row, props.column, props.componentProps as Record<string, unknown>),
)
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
    toDraft: (value, empty) => {
        if (empty) {
            return ''
        }
        return inCents.value ? minorToMajorInputString(value, exponent.value) : String(value)
    },
    parseDraft: (currentDraft) => {
        const trimmed = String(currentDraft ?? '').trim()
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
    },
    isUnchanged: (nextValue, currentValue) =>
        nextValue !== null &&
        (nextValue === currentValue ||
            (typeof currentValue === 'string' &&
                currentValue.trim() !== '' &&
                Number(currentValue) === nextValue)),
})

function formatDisplayMoney(val: number | string | null | undefined): string {
    return formatMoney(
        val,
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
    )
}

const formatted = computed(() => formatDisplayMoney(effectiveValue.value))
const stagedOriginalValue = computed(
    () => env.dirtyCells.value.get(`${props.row._key}:${props.column.key}`)?.originalValue,
)
const fallbackBeforeDisplay = computed(() =>
    stagedOriginalValue.value !== undefined
        ? formatDisplayMoney(stagedOriginalValue.value as number | string | null)
        : '—',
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
            'font-mono text-sm font-medium tabular-nums',
            isEmpty ? 'text-tabula-muted' : 'text-tabula-text',
        ].join(' ')"
        @start="startEditing"
        @save="commitEditing"
        @cancel="cancelEditing"
    >
        <template #input>
            <div class="relative flex items-center">
                <span class="pointer-events-none ps-2 text-[11px] font-semibold text-tabula-muted">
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
                    @compositionstart="onCompositionStart"
                    @compositionend="onCompositionEnd"
                    @keydown.enter="onEnterKeydown"
                    @keydown.escape="onEscapeKeydown"
                    @keydown.tab="onTabKeydown"
                    @blur="onBlur"
                />
            </div>
        </template>

        <template #display>
            <span>{{ formatted }}</span>
        </template>

        <template #readonly>
            <span
                class="font-mono text-sm font-medium tabular-nums"
                :class="isEmpty ? 'text-tabula-muted' : 'text-tabula-text'"
            >
                {{ formatted }}
            </span>
        </template>
    </InlineEditCellFrame>
</template>

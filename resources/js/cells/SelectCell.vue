<script setup lang="ts">
import { computed } from 'vue'
import type { CellComponentProps } from '../types/components'
import type { SemanticTone } from '../types/schema'
import { useTabulaCellEnv } from './cellEnv'

interface SelectCellOption {
    value: string
    label: string
    tone?: SemanticTone | undefined
}

interface SelectCellProps {
    colors?: Record<string, SemanticTone> | undefined
    labels?: Record<string, string> | undefined
    default_tone?: SemanticTone | undefined
    nullable?: boolean | undefined
    placeholder?: string | null | undefined
    options?: readonly SelectCellOption[] | undefined
}

const TONE_CLASSES: Record<SemanticTone, string> = {
    neutral:
        'bg-slate-100 text-slate-800 ring-slate-300/80 dark:bg-slate-800 dark:text-slate-200 dark:ring-slate-600/70',
    info:
        'bg-sky-50 text-sky-800 ring-sky-200 dark:bg-sky-950/60 dark:text-sky-200 dark:ring-sky-700/60',
    success:
        'bg-emerald-50 text-emerald-800 ring-emerald-200 dark:bg-emerald-950/60 dark:text-emerald-200 dark:ring-emerald-700/60',
    warning:
        'bg-amber-50 text-amber-800 ring-amber-200 dark:bg-amber-950/60 dark:text-amber-200 dark:ring-amber-700/60',
    danger:
        'bg-rose-50 text-rose-800 ring-rose-200 dark:bg-rose-950/60 dark:text-rose-200 dark:ring-rose-700/60',
    muted:
        'bg-slate-100/70 text-slate-700 ring-slate-200 dark:bg-slate-800/70 dark:text-slate-300 dark:ring-slate-700',
}

const props = defineProps<CellComponentProps<string | number | null, SelectCellProps>>()
const env = useTabulaCellEnv()

const canUpdate = computed(() => props.allowedInteractions.includes('update'))
const cellDirtyKey = computed(() => `${props.row._key}:${props.column.key}`)
const stagedEntry = computed(() => env.dirtyCells.value.get(cellDirtyKey.value))
const isDirty = computed(() => stagedEntry.value !== undefined)
const effectiveValue = computed(() =>
    stagedEntry.value !== undefined ? stagedEntry.value.value : props.value,
)

const rawKey = computed(() => {
    if (effectiveValue.value === null || effectiveValue.value === undefined) {
        return ''
    }
    return String(effectiveValue.value)
})

const displayLabel = computed(() => {
    if (rawKey.value === '') {
        return props.componentProps.placeholder ?? '—'
    }
    return props.componentProps.labels?.[rawKey.value] ?? rawKey.value
})

const fallbackToneClass = computed(() => {
    if (rawKey.value === '') {
        return TONE_CLASSES.muted
    }
    const tone =
        props.componentProps.colors?.[rawKey.value] ??
        props.componentProps.default_tone ??
        'neutral'
    return TONE_CLASSES[tone] ?? TONE_CLASSES.neutral
})

async function onChange(event: Event): Promise<void> {
    if (!canUpdate.value || props.isBusy) {
        return
    }
    const target = event.target
    if (!(target instanceof HTMLSelectElement)) {
        return
    }
    const nextValue = target.value === '' && props.componentProps.nullable ? null : target.value
    if (env.isBatchEditMode.value && env.stageCellChange) {
        env.stageCellChange(props.row._key, props.column.key, nextValue, {
            interaction: 'update',
            payload: { value: nextValue },
        })
        return
    }
    try {
        const res = await props.invoke(
            'update',
            { value: nextValue },
            { optimisticValue: nextValue },
        )
        if (!res.ok && res.meta['cancelled'] === true) {
            target.value = rawKey.value
        }
    } catch {
        target.value = rawKey.value
    }
}
</script>

<template>
    <div
        class="flex flex-col gap-1"
        :data-tabula-cell-dirty="isDirty ? 'true' : undefined"
        :class="isDirty ? 'rounded ring-2 ring-amber-400/70 bg-amber-50/40 dark:bg-amber-950/20' : ''"
    >
        <select
            v-if="canUpdate"
            :value="rawKey"
            :disabled="isBusy"
            :aria-label="column.label"
            :aria-invalid="error !== null ? 'true' : undefined"
            data-tabula-stop-row-click
            data-tabula-editable-trigger
            class="min-h-8 rounded-md border bg-tabula-surface px-2 py-1 text-xs font-medium text-tabula-text transition-colors hover:border-slate-400 focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-0 disabled:cursor-not-allowed disabled:opacity-60"
            :class="error !== null ? 'border-tabula-danger' : 'border-tabula-border'"
            @click.stop
            @change="onChange"
        >
            <option
                v-if="componentProps.nullable || componentProps.placeholder || rawKey === ''"
                value=""
                :disabled="!componentProps.nullable"
            >
                {{ componentProps.placeholder ?? '—' }}
            </option>
            <option
                v-for="option in componentProps.options ?? []"
                :key="option.value"
                :value="option.value"
            >
                {{ option.label }}
            </option>
        </select>

        <span
            v-else-if="rawKey === ''"
            class="text-xs text-tabula-muted"
        >
            {{ displayLabel }}
        </span>
        <span
            v-else
            class="inline-flex w-fit items-center rounded-full px-2.5 py-0.5 text-xs font-medium ring-1 ring-inset"
            :class="fallbackToneClass"
        >
            {{ displayLabel }}
        </span>

        <p v-if="error !== null" role="alert" class="text-xs text-tabula-danger">
            {{ error }}
        </p>
    </div>
</template>

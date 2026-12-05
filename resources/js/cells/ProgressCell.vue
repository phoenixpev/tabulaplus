<script setup lang="ts">
import { computed } from 'vue'
import { formatNumber } from '../formatters'
import type { CellComponentProps } from '../types/components'
import type { SemanticTone } from '../types/schema'
import { useTabulaCellEnv } from './cellEnv'

interface ProgressThreshold {
    min: number
    tone: SemanticTone | string
}

interface ProgressCellProps {
    decimals?: number | undefined
    prefix?: string | null | undefined
    suffix?: string | null | undefined
    locale?: string | null | undefined
    min?: number | undefined
    max?: number | undefined
    show_value?: boolean | undefined
    as_percentage?: boolean | undefined
    thresholds?: readonly ProgressThreshold[] | undefined
}

const BAR_TONE_CLASSES: Record<string, string> = {
    neutral: 'bg-slate-500 dark:bg-slate-400',
    info: 'bg-sky-500 dark:bg-sky-400',
    success: 'bg-emerald-500 dark:bg-emerald-400',
    warning: 'bg-amber-500 dark:bg-amber-400',
    danger: 'bg-rose-500 dark:bg-rose-400',
    muted: 'bg-slate-400 dark:bg-slate-500',
}

const props = defineProps<CellComponentProps<number | string | null, ProgressCellProps>>()
const env = useTabulaCellEnv()

const numericValue = computed<number | null>(() => {
    if (props.value === null || props.value === undefined || props.value === '') {
        return null
    }
    const parsed = typeof props.value === 'number' ? props.value : Number(props.value)
    return Number.isFinite(parsed) ? parsed : null
})

const minBound = computed(() => props.componentProps.min ?? 0)
const maxBound = computed(() => props.componentProps.max ?? 100)

const percentage = computed(() => {
    if (numericValue.value === null) {
        return 0
    }
    const span = maxBound.value - minBound.value
    if (span <= 0) {
        return 0
    }
    const ratio = ((numericValue.value - minBound.value) / span) * 100
    return Math.min(100, Math.max(0, ratio))
})

const barToneClass = computed(() => {
    if (numericValue.value === null) {
        return BAR_TONE_CLASSES['muted'] ?? 'bg-tabula-accent'
    }

    const thresholds = props.componentProps.thresholds ?? []
    let matchedTone: string | null = null
    for (const entry of thresholds) {
        if (numericValue.value >= entry.min) {
            matchedTone = entry.tone
        }
    }

    if (matchedTone !== null && BAR_TONE_CLASSES[matchedTone]) {
        return BAR_TONE_CLASSES[matchedTone]
    }
    return 'bg-tabula-accent'
})

const formattedValue = computed(() => {
    if (numericValue.value === null) {
        return '—'
    }
    const locale = props.componentProps.locale ?? env.locale.value
    const decimals = props.componentProps.decimals ?? 0

    if (props.componentProps.as_percentage !== false) {
        const pctFormatted = formatNumber(
            percentage.value,
            {
                locale,
                timezone: env.timezone.value,
                decimals,
            },
            env.formatters,
        )
        return `${pctFormatted}%`
    }

    return formatNumber(
        numericValue.value,
        {
            locale,
            timezone: env.timezone.value,
            column: props.column,
            row: props.row,
            decimals,
            prefix: props.componentProps.prefix ?? undefined,
            suffix: props.componentProps.suffix ?? undefined,
        },
        env.formatters,
    )
})
</script>

<template>
    <span v-if="numericValue === null" class="text-xs text-tabula-muted">—</span>
    <div v-else class="flex min-w-28 items-center gap-2.5">
        <div
            role="progressbar"
            :aria-label="column.label"
            :aria-valuenow="numericValue"
            :aria-valuemin="minBound"
            :aria-valuemax="maxBound"
            class="h-2 flex-1 overflow-hidden rounded-full bg-slate-200 dark:bg-slate-700"
        >
            <div
                class="h-full rounded-full transition-[width] duration-200"
                :class="barToneClass"
                :style="{ width: `${percentage}%` }"
            />
        </div>
        <span
            v-if="componentProps.show_value !== false"
            class="shrink-0 font-mono text-xs tabular-nums text-tabula-text"
        >
            {{ formattedValue }}
        </span>
    </div>
</template>

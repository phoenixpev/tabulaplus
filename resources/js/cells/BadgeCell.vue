<script setup lang="ts">
import { computed } from 'vue'
import type { CellComponentProps } from '../types/components'
import type { SemanticTone } from '../types/schema'

interface BadgeCellProps {
    colors?: Record<string, SemanticTone> | undefined
    labels?: Record<string, string> | undefined
    default_tone?: SemanticTone | undefined
    empty_text?: string | undefined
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

const props = defineProps<CellComponentProps<string | number | null, BadgeCellProps>>()

const rawKey = computed(() => {
    if (props.value === null || props.value === undefined || props.value === '') {
        return null
    }
    return String(props.value)
})

const labelText = computed(() => {
    if (rawKey.value === null) {
        return props.componentProps.empty_text ?? '—'
    }
    return props.componentProps.labels?.[rawKey.value] ?? rawKey.value
})

const toneClass = computed(() => {
    if (rawKey.value === null) {
        return TONE_CLASSES.muted
    }
    const tone =
        props.componentProps.colors?.[rawKey.value] ??
        props.componentProps.default_tone ??
        'neutral'
    return TONE_CLASSES[tone] ?? TONE_CLASSES.neutral
})
</script>

<template>
    <span v-if="rawKey === null" class="text-xs text-tabula-muted">{{ labelText }}</span>
    <span
        v-else
        class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium ring-1 ring-inset"
        :class="toneClass"
    >
        {{ labelText }}
    </span>
</template>

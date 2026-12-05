<script setup lang="ts">
import { computed } from 'vue'
import type { CellComponentProps } from '../types/components'
import type { SemanticTone } from '../types/schema'

interface StatusDotCellProps {
    colors?: Record<string, SemanticTone | string> | undefined
    labels?: Record<string, string> | undefined
    default_tone?: SemanticTone | string | undefined
    pulse_values?: readonly string[] | undefined
    pulse?: boolean | undefined
    empty_text?: string | null | undefined
}

const DOT_TONE_CLASSES: Record<string, string> = {
    neutral: 'bg-slate-400 dark:bg-slate-500',
    info: 'bg-sky-500 dark:bg-sky-400',
    success: 'bg-emerald-500 dark:bg-emerald-400',
    warning: 'bg-amber-500 dark:bg-amber-400',
    danger: 'bg-rose-500 dark:bg-rose-400',
    muted: 'bg-slate-300 dark:bg-slate-600',
}

const props = defineProps<CellComponentProps<string | number | null, StatusDotCellProps>>()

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

const dotClass = computed(() => {
    if (rawKey.value === null) {
        return DOT_TONE_CLASSES['muted']
    }
    const tone =
        props.componentProps.colors?.[rawKey.value] ??
        props.componentProps.default_tone ??
        'neutral'
    return DOT_TONE_CLASSES[tone] ?? DOT_TONE_CLASSES['neutral']
})

const shouldPulse = computed(() => {
    if (rawKey.value === null) {
        return false
    }
    if (props.componentProps.pulse !== undefined) {
        return props.componentProps.pulse
    }
    return props.componentProps.pulse_values?.includes(rawKey.value) ?? false
})
</script>

<template>
    <span v-if="rawKey === null" class="text-xs text-tabula-muted">{{ labelText }}</span>
    <span v-else class="inline-flex items-center gap-2 text-xs font-medium text-tabula-text">
        <span class="relative flex h-2.5 w-2.5 shrink-0 items-center justify-center" aria-hidden="true">
            <span
                v-if="shouldPulse"
                class="absolute inline-flex h-full w-full animate-ping rounded-full opacity-65 motion-reduce:animate-none"
                :class="dotClass"
            />
            <span class="relative inline-flex h-2 w-2 rounded-full" :class="dotClass" />
        </span>
        <span>{{ labelText }}</span>
    </span>
</template>

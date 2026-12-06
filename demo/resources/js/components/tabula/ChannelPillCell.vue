<script setup lang="ts">
import { computed } from 'vue'
import type { CellComponentProps } from '@tabula'

interface ChannelPillComponentProps {
    tones?: Record<string, string> | undefined
}

const TONE_CLASSES: Record<string, string> = {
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

const CHANNEL_LABELS: Record<string, string> = {
    web: 'Web',
    api: 'API',
    sales: 'Sales',
    partner: 'Partner',
}

const props = defineProps<CellComponentProps<string | null, ChannelPillComponentProps>>()

const rawChannel = computed(() => {
    if (props.value === null || props.value === undefined) {
        return null
    }
    const trimmed = String(props.value).trim()
    return trimmed === '' ? null : trimmed
})

const channelLabel = computed(() => {
    if (rawChannel.value === null) {
        return '—'
    }
    return CHANNEL_LABELS[rawChannel.value] ?? rawChannel.value
})

const toneClass = computed(() => {
    if (rawChannel.value === null) {
        return TONE_CLASSES['muted']
    }
    const tone = props.componentProps.tones?.[rawChannel.value] ?? 'neutral'
    return TONE_CLASSES[tone] ?? TONE_CLASSES['neutral']
})
</script>

<template>
    <span v-if="rawChannel === null" class="text-xs text-tabula-muted">—</span>
    <span
        v-else
        class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium ring-1 ring-inset"
        :class="toneClass"
    >
        {{ channelLabel }}
    </span>
</template>

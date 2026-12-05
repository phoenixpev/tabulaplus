<script setup lang="ts">
import { computed } from 'vue'
import type { CellComponentProps } from '../types/components'
import type { SemanticTone } from '../types/schema'

export interface TagItem {
    value: string
    label: string
    tone?: SemanticTone | string | undefined
}

interface TagListCellProps {
    max_visible?: number | undefined
    default_tone?: SemanticTone | undefined
    empty_text?: string | null | undefined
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

const props = defineProps<CellComponentProps<readonly (TagItem | string)[] | null, TagListCellProps>>()

const tags = computed<readonly TagItem[]>(() => {
    if (!Array.isArray(props.value)) {
        return []
    }
    const defaultTone = props.componentProps.default_tone ?? 'neutral'
    return props.value.map((entry) => {
        if (typeof entry === 'string') {
            return { value: entry, label: entry, tone: defaultTone }
        }
        return {
            value: entry.value,
            label: entry.label,
            tone: entry.tone ?? defaultTone,
        }
    })
})

const maxVisible = computed(() => Math.max(1, props.componentProps.max_visible ?? 3))
const visibleTags = computed(() => tags.value.slice(0, maxVisible.value))
const overflowTags = computed(() => tags.value.slice(maxVisible.value))
const overflowTooltip = computed(() => overflowTags.value.map((tag) => tag.label).join(', '))

function resolveToneClass(tone: string | undefined): string {
    if (tone && TONE_CLASSES[tone]) {
        return TONE_CLASSES[tone]
    }
    const defaultTone = props.componentProps.default_tone ?? 'neutral'
    return TONE_CLASSES[defaultTone] ?? TONE_CLASSES['neutral'] ?? ''
}
</script>

<template>
    <span v-if="tags.length === 0" class="text-xs text-tabula-muted">
        {{ componentProps.empty_text ?? '—' }}
    </span>
    <div v-else class="flex flex-wrap items-center gap-1">
        <span
            v-for="tag in visibleTags"
            :key="tag.value"
            class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium ring-1 ring-inset"
            :class="resolveToneClass(tag.tone)"
        >
            {{ tag.label }}
        </span>
        <span
            v-if="overflowTags.length > 0"
            :title="overflowTooltip"
            class="inline-flex items-center rounded-full bg-tabula-surface-subtle px-2 py-0.5 text-xs font-medium text-tabula-muted ring-1 ring-inset ring-tabula-border"
        >
            +{{ overflowTags.length }}
        </span>
    </div>
</template>

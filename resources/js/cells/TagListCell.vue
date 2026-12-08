<script setup lang="ts">
import { computed } from 'vue'
import type { CellComponentProps } from '../types/components'
import type { SemanticTone } from '../types/schema'
import { BADGE_TONE_CLASSES, isSemanticTone } from '../utils/styles'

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
    if (isSemanticTone(tone)) {
        return BADGE_TONE_CLASSES[tone]
    }
    const defaultTone = props.componentProps.default_tone ?? 'neutral'
    return BADGE_TONE_CLASSES[defaultTone] ?? BADGE_TONE_CLASSES.neutral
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

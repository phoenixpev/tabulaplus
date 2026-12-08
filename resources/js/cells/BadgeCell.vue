<script setup lang="ts">
import { computed } from 'vue'
import type { CellComponentProps } from '../types/components'
import type { SemanticTone } from '../types/schema'
import { BADGE_TONE_CLASSES } from '../utils/styles'

interface BadgeCellProps {
    colors?: Record<string, SemanticTone> | undefined
    labels?: Record<string, string> | undefined
    default_tone?: SemanticTone | undefined
    empty_text?: string | undefined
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
        return BADGE_TONE_CLASSES.muted
    }
    const tone =
        props.componentProps.colors?.[rawKey.value] ??
        props.componentProps.default_tone ??
        'neutral'
    return BADGE_TONE_CLASSES[tone] ?? BADGE_TONE_CLASSES.neutral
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

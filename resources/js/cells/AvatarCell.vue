<script setup lang="ts">
import { computed, shallowRef, watch } from 'vue'
import type { CellComponentProps } from '../types/components'
import StackCell from './StackCell.vue'

interface AvatarCellProps {
    monospace?: boolean | undefined
    copyable?: boolean | undefined
    empty_text?: string | null | undefined
    subtitle_monospace?: boolean | undefined
    truncate?: boolean | undefined
    subtitle?: string | undefined
    size?: 'sm' | 'md' | 'lg' | undefined
    shape?: 'circle' | 'rounded' | undefined
    image_url?: string | null | undefined
    initials?: string | undefined
    alt?: string | undefined
}

const props = defineProps<CellComponentProps<unknown, AvatarCellProps>>()

const imageError = shallowRef(false)

watch(
    () => props.componentProps.image_url,
    () => {
        imageError.value = false
    },
)

const rawText = computed(() => {
    if (props.value === null || props.value === undefined) {
        return ''
    }
    return String(props.value)
})

const imageUrl = computed(() => props.componentProps.image_url ?? null)
const showImage = computed(() => Boolean(imageUrl.value) && !imageError.value)

const resolvedInitials = computed(() => {
    if (props.componentProps.initials && props.componentProps.initials !== '') {
        return props.componentProps.initials
    }
    const words = rawText.value.trim().split(/\s+/).filter(Boolean)
    return words
        .slice(0, 2)
        .map((word) => word.charAt(0).toUpperCase())
        .join('')
})

const altText = computed(() => props.componentProps.alt || rawText.value || props.column.label)

const sizeClass = computed(() => {
    switch (props.componentProps.size) {
        case 'sm':
            return 'h-7 w-7 text-[11px]'
        case 'lg':
            return 'h-11 w-11 text-sm'
        case 'md':
        default:
            return 'h-9 w-9 text-xs'
    }
})

const shapeClass = computed(() =>
    props.componentProps.shape === 'rounded' ? 'rounded-md' : 'rounded-full',
)
</script>

<template>
    <div class="flex min-w-0 items-center gap-2.5 text-start">
        <div
            class="relative inline-flex shrink-0 items-center justify-center overflow-hidden border border-tabula-border bg-tabula-surface-subtle font-semibold text-tabula-muted"
            :class="[sizeClass, shapeClass]"
        >
            <img
                v-if="showImage && imageUrl"
                :src="imageUrl"
                :alt="altText"
                loading="lazy"
                class="h-full w-full object-cover"
                @error="imageError = true"
            />
            <span v-else aria-hidden="true">{{ resolvedInitials || '?' }}</span>
        </div>

        <StackCell v-bind="props" class="flex-1" />
    </div>
</template>

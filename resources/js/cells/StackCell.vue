<script setup lang="ts">
import { computed } from 'vue'
import type { CellComponentProps } from '../types/components'
import CellCopyButton from './CellCopyButton.vue'

interface StackCellProps {
    monospace?: boolean | undefined
    copyable?: boolean | undefined
    empty_text?: string | null | undefined
    subtitle_monospace?: boolean | undefined
    truncate?: boolean | undefined
    subtitle?: string | undefined
}

const props = defineProps<CellComponentProps<unknown, StackCellProps>>()

const rawText = computed(() => {
    if (props.value === null || props.value === undefined) {
        return ''
    }
    return String(props.value)
})

const isEmpty = computed(() => rawText.value === '')
const shouldTruncate = computed(() => props.componentProps.truncate ?? true)
const subtitleText = computed(() => props.componentProps.subtitle ?? '')
const hasSubtitle = computed(() => subtitleText.value !== '')
</script>

<template>
    <div class="flex min-w-0 flex-col gap-0.5 text-start">
        <div class="flex min-w-0 items-center gap-1.5">
            <span
                :title="shouldTruncate && !isEmpty ? rawText : undefined"
                class="min-w-0 font-medium"
                :class="[
                    shouldTruncate ? 'truncate' : '',
                    componentProps.monospace ? 'font-mono text-xs' : 'text-sm',
                    isEmpty ? 'text-tabula-muted' : 'text-tabula-text',
                ]"
            >
                {{ isEmpty ? (componentProps.empty_text ?? '—') : rawText }}
            </span>

            <CellCopyButton
                v-if="componentProps.copyable && !isEmpty"
                :text="rawText"
                :column-label="column.label"
                shrink
            />
        </div>

        <span
            v-if="hasSubtitle"
            :title="shouldTruncate ? subtitleText : undefined"
            class="min-w-0 text-xs text-tabula-muted"
            :class="[
                shouldTruncate ? 'truncate' : '',
                componentProps.subtitle_monospace ? 'font-mono' : '',
            ]"
        >
            {{ subtitleText }}
        </span>
    </div>
</template>

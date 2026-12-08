<script setup lang="ts">
import { computed } from 'vue'
import type { CellComponentProps } from '../types/components'
import CellCopyButton from './CellCopyButton.vue'

interface CodeCellProps {
    monospace?: boolean | undefined
    copyable?: boolean | undefined
    empty_text?: string | null | undefined
    mask_tail?: number | null | undefined
    prefix?: string | null | undefined
    suffix?: string | null | undefined
}

const props = defineProps<CellComponentProps<unknown, CodeCellProps>>()

const rawText = computed(() => {
    if (props.value === null || props.value === undefined) {
        return ''
    }
    return String(props.value)
})

const isEmpty = computed(() => rawText.value === '')

const displayCode = computed(() => {
    if (isEmpty.value) {
        return props.componentProps.empty_text ?? '—'
    }

    const maskTail = props.componentProps.mask_tail
    let body = rawText.value
    if (typeof maskTail === 'number' && maskTail >= 0) {
        if (maskTail === 0) {
            body = '•'.repeat(Math.min(8, body.length))
        } else if (body.length > maskTail) {
            const hiddenCount = Math.min(8, body.length - maskTail)
            body = `${'•'.repeat(hiddenCount)}${body.slice(-maskTail)}`
        }
    }

    return `${props.componentProps.prefix ?? ''}${body}${props.componentProps.suffix ?? ''}`
})

const copyable = computed(() => props.componentProps.copyable ?? true)
const monospace = computed(() => props.componentProps.monospace ?? true)
</script>

<template>
    <span
        class="inline-flex items-center gap-1.5"
        :class="isEmpty ? 'text-tabula-muted' : 'text-tabula-text'"
    >
        <code
            v-if="!isEmpty"
            class="rounded bg-tabula-surface-subtle px-1.5 py-0.5 text-xs"
            :class="monospace ? 'font-mono' : 'font-sans'"
        >
            {{ displayCode }}
        </code>
        <span v-else class="text-xs">{{ displayCode }}</span>

        <CellCopyButton
            v-if="copyable && !isEmpty"
            :text="rawText"
            :column-label="column.label"
        />
    </span>
</template>

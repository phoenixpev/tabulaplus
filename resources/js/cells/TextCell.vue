<script setup lang="ts">
import { computed } from 'vue'
import type { CellComponentProps } from '../types/components'
import { useTabulaCellEnv } from './cellEnv'
import CellCopyButton from './CellCopyButton.vue'

interface TextCellProps {
    monospace?: boolean | undefined
    copyable?: boolean | undefined
    empty_text?: string | undefined
}

const props = defineProps<CellComponentProps<unknown, TextCellProps>>()
const env = useTabulaCellEnv()

const rawText = computed(() => {
    if (props.value === null || props.value === undefined) {
        return ''
    }
    return String(props.value)
})

const isEmpty = computed(() => rawText.value === '')
const displayEmptyText = computed(() => props.componentProps.empty_text ?? '—')

interface TextSegment {
    text: string
    match: boolean
}

const segments = computed<readonly TextSegment[]>(() => {
    const text = rawText.value
    if (text === '') {
        return []
    }

    const spec = props.column.searchable ? env.searchHighlightSpec.value : null
    if (!spec) {
        return [{ text, match: false }]
    }

    const pieces = text.split(spec.pattern)
    const result: TextSegment[] = []
    for (const part of pieces) {
        if (part.length === 0) {
            continue
        }
        result.push({
            text: part,
            match: spec.tokenSet.has(part.toLowerCase()),
        })
    }
    return result
})
</script>

<template>
    <span
        class="inline-flex items-center gap-1.5"
        :class="[
            componentProps.monospace ? 'font-mono text-xs' : '',
            isEmpty ? 'text-tabula-muted' : 'text-tabula-text',
        ]"
    >
        <span v-if="isEmpty">{{ displayEmptyText }}</span>
        <span v-else>
            <template v-for="(segment, index) in segments" :key="index">
                <mark
                    v-if="segment.match"
                    class="rounded-xs bg-amber-200/80 px-0.5 text-inherit dark:bg-amber-400/30"
                >{{ segment.text }}</mark>
                <template v-else>{{ segment.text }}</template>
            </template>
        </span>

        <CellCopyButton
            v-if="componentProps.copyable && !isEmpty"
            :text="rawText"
            :column-label="column.label"
            mode="label"
        />
    </span>
</template>

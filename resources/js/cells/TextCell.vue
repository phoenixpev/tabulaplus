<script setup lang="ts">
import { computed, onScopeDispose, shallowRef } from 'vue'
import { resolveIcon } from '../icons'
import type { CellComponentProps } from '../types/components'
import { useTabulaCellEnv } from './cellEnv'

interface TextCellProps {
    monospace?: boolean | undefined
    copyable?: boolean | undefined
    empty_text?: string | undefined
}

const props = defineProps<CellComponentProps<unknown, TextCellProps>>()
const env = useTabulaCellEnv()

const copied = shallowRef(false)
let copyTimer: ReturnType<typeof setTimeout> | undefined

onScopeDispose(() => {
    if (copyTimer !== undefined) {
        clearTimeout(copyTimer)
    }
})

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

    const search = env.searchTerm.value.trim()
    if (!env.highlightSearch.value || !props.column.searchable || search === '') {
        return [{ text, match: false }]
    }

    const tokens = search
        .split(/\s+/)
        .map((token) => token.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'))
        .filter((token) => token.length > 0)

    if (tokens.length === 0) {
        return [{ text, match: false }]
    }

    const pattern = new RegExp(`(${tokens.join('|')})`, 'gi')
    const pieces = text.split(pattern)
    const tokenSet = new Set(search.toLowerCase().split(/\s+/).filter(Boolean))

    return pieces
        .filter((part) => part.length > 0)
        .map((part) => ({
            text: part,
            match: tokenSet.has(part.toLowerCase()),
        }))
})

const copyIcon = computed(() => resolveIcon('check', env.icons))

async function copyText(): Promise<void> {
    if (rawText.value === '' || typeof navigator === 'undefined' || !navigator.clipboard) {
        return
    }

    try {
        await navigator.clipboard.writeText(rawText.value)
        copied.value = true
        if (copyTimer !== undefined) {
            clearTimeout(copyTimer)
        }
        copyTimer = setTimeout(() => {
            copied.value = false
            copyTimer = undefined
        }, 1500)
    } catch {
        // Ignore clipboard denial errors gracefully.
    }
}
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

        <button
            v-if="componentProps.copyable && !isEmpty"
            type="button"
            data-tabula-stop-row-click
            :aria-label="copied ? `Copied ${column.label}` : `Copy ${column.label}`"
            class="inline-flex min-h-6 min-w-6 items-center justify-center rounded border border-tabula-border px-1.5 py-0.5 text-xs text-tabula-muted transition-colors hover:bg-tabula-surface-subtle hover:text-tabula-text"
            @click.stop="copyText"
        >
            <component :is="copyIcon" v-if="copied" class="h-3 w-3 text-emerald-600 dark:text-emerald-400" />
            <span v-else>Copy</span>
        </button>
    </span>
</template>

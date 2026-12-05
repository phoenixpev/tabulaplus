<script setup lang="ts">
import { computed, onScopeDispose, shallowRef } from 'vue'
import { resolveIcon } from '../icons'
import type { CellComponentProps } from '../types/components'
import { useTabulaCellEnv } from './cellEnv'

interface TruncatedTextCellProps {
    monospace?: boolean | undefined
    copyable?: boolean | undefined
    empty_text?: string | null | undefined
    max_length?: number | undefined
    show_tooltip?: boolean | undefined
    expandable?: boolean | undefined
}

const props = defineProps<CellComponentProps<unknown, TruncatedTextCellProps>>()
const env = useTabulaCellEnv()

const expanded = shallowRef(false)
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
const maxLength = computed(() => Math.max(1, props.componentProps.max_length ?? 40))
const isTruncated = computed(() => !isEmpty.value && rawText.value.length > maxLength.value)

const displayedText = computed(() => {
    if (isEmpty.value) {
        return props.componentProps.empty_text ?? '—'
    }
    if (!isTruncated.value || expanded.value) {
        return rawText.value
    }
    return `${rawText.value.slice(0, maxLength.value)}…`
})

const tooltipText = computed(() => {
    if (isEmpty.value || props.componentProps.show_tooltip === false) {
        return undefined
    }
    return isTruncated.value ? rawText.value : undefined
})

const checkIcon = computed(() => resolveIcon('check', env.icons))
const copyIcon = computed(() => resolveIcon('copy', env.icons))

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
        class="inline-flex max-w-full flex-wrap items-center gap-1.5"
        :class="[
            componentProps.monospace ? 'font-mono text-xs' : '',
            isEmpty ? 'text-tabula-muted' : 'text-tabula-text',
        ]"
    >
        <span :title="tooltipText" class="break-words">{{ displayedText }}</span>

        <button
            v-if="componentProps.expandable && isTruncated"
            type="button"
            data-tabula-stop-row-click
            :aria-expanded="expanded"
            class="inline-flex min-h-6 min-w-6 items-center justify-center rounded px-1.5 text-xs font-medium text-tabula-accent hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2"
            @click.stop="expanded = !expanded"
        >
            {{ expanded ? 'Show less' : 'Show more' }}
        </button>

        <button
            v-if="componentProps.copyable && !isEmpty"
            type="button"
            data-tabula-stop-row-click
            :aria-label="copied ? `Copied ${column.label}` : `Copy ${column.label}`"
            class="inline-flex min-h-6 min-w-6 items-center justify-center rounded border border-tabula-border px-1.5 py-0.5 text-xs text-tabula-muted transition-colors hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2"
            @click.stop="copyText"
        >
            <component
                :is="checkIcon"
                v-if="copied"
                class="h-3 w-3 text-emerald-600 dark:text-emerald-400"
            />
            <component :is="copyIcon" v-else class="h-3 w-3" />
        </button>
    </span>
</template>

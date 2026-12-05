<script setup lang="ts">
import { computed, onScopeDispose, shallowRef } from 'vue'
import { resolveIcon } from '../icons'
import type { CellComponentProps } from '../types/components'
import { useTabulaCellEnv } from './cellEnv'

interface CodeCellProps {
    monospace?: boolean | undefined
    copyable?: boolean | undefined
    empty_text?: string | null | undefined
    mask_tail?: number | null | undefined
    prefix?: string | null | undefined
    suffix?: string | null | undefined
}

const props = defineProps<CellComponentProps<unknown, CodeCellProps>>()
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
const checkIcon = computed(() => resolveIcon('check', env.icons))
const copyIcon = computed(() => resolveIcon('copy', env.icons))

async function copyRawCode(): Promise<void> {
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

        <button
            v-if="copyable && !isEmpty"
            type="button"
            data-tabula-stop-row-click
            :aria-label="copied ? `Copied ${column.label}` : `Copy ${column.label}`"
            class="inline-flex min-h-6 min-w-6 items-center justify-center rounded border border-tabula-border px-1.5 py-0.5 text-xs text-tabula-muted transition-colors hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2"
            @click.stop="copyRawCode"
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

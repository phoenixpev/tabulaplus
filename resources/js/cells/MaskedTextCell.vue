<script setup lang="ts">
import { computed, onScopeDispose, shallowRef, watch } from 'vue'
import { resolveIcon } from '../icons'
import type { CellComponentProps } from '../types/components'
import { useTabulaCellEnv } from './cellEnv'

interface MaskedTextCellProps {
    monospace?: boolean | undefined
    copyable?: boolean | undefined
    empty_text?: string | null | undefined
    revealable?: boolean | undefined
    auto_hide_seconds?: number | undefined
}

const props = defineProps<CellComponentProps<string | null, MaskedTextCellProps>>()
const env = useTabulaCellEnv()

/**
 * ZERO-LEAK INVARIANT: revealed plaintext lives strictly inside this component-local
 * shallowRef and is never written into TableRow.cells, QueryClient, or Web Storage.
 */
const revealedValue = shallowRef<string | null>(null)
const copied = shallowRef(false)
let hideTimer: ReturnType<typeof setTimeout> | undefined
let copyTimer: ReturnType<typeof setTimeout> | undefined
let isDisposed = false
let revealSeq = 0

function clearRevealed(): void {
    revealSeq++
    if (hideTimer !== undefined) {
        clearTimeout(hideTimer)
        hideTimer = undefined
    }
    revealedValue.value = null
}

onScopeDispose(() => {
    isDisposed = true
    clearRevealed()
    if (copyTimer !== undefined) {
        clearTimeout(copyTimer)
        copyTimer = undefined
    }
})

watch(
    () => props.row._key,
    () => {
        clearRevealed()
    },
)

watch(
    () => props.allowedInteractions.includes('reveal'),
    (allowed) => {
        if (!allowed) {
            clearRevealed()
        }
    },
)

const maskedText = computed(() => {
    if (props.value === null || props.value === undefined) {
        return ''
    }
    return String(props.value)
})

const isEmpty = computed(() => maskedText.value === '')
const canReveal = computed(
    () => props.componentProps.revealable === true && props.allowedInteractions.includes('reveal'),
)
const isRevealed = computed(() => revealedValue.value !== null)
const displayedText = computed(() => {
    if (isEmpty.value) {
        return props.componentProps.empty_text ?? '—'
    }
    return revealedValue.value ?? maskedText.value
})

const eyeIcon = computed(() => resolveIcon('eye', env.icons))
const eyeOffIcon = computed(() => resolveIcon('eyeOff', env.icons))
const checkIcon = computed(() => resolveIcon('check', env.icons))
const copyIcon = computed(() => resolveIcon('copy', env.icons))

async function toggleReveal(): Promise<void> {
    if (isRevealed.value) {
        clearRevealed()
        return
    }
    if (!canReveal.value || props.isBusy || isEmpty.value) {
        return
    }

    const requestRowKey = props.row._key
    const seq = ++revealSeq

    try {
        const response = await props.invoke('reveal', {})
        if (isDisposed || seq !== revealSeq || props.row._key !== requestRowKey || !canReveal.value) {
            return
        }
        const secret = response.meta['revealed_value']
        if (typeof secret === 'string') {
            clearRevealed()
            revealedValue.value = secret
            const hideSeconds = Math.max(1, props.componentProps.auto_hide_seconds ?? 15)
            hideTimer = setTimeout(() => {
                clearRevealed()
            }, hideSeconds * 1000)
        }
    } catch {
        // Error surfaced via props.error by useComponentInteractions.
    }
}

async function copyText(): Promise<void> {
    const textToCopy = revealedValue.value ?? maskedText.value
    if (textToCopy === '' || typeof navigator === 'undefined' || !navigator.clipboard) {
        return
    }
    try {
        await navigator.clipboard.writeText(textToCopy)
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
    <div class="flex flex-col gap-1">
        <span
            class="inline-flex items-center gap-1.5"
            :class="[
                componentProps.monospace ? 'font-mono text-xs' : 'text-sm',
                isEmpty ? 'text-tabula-muted' : 'text-tabula-text',
            ]"
        >
            <span>{{ displayedText }}</span>

            <button
                v-if="canReveal && !isEmpty"
                type="button"
                data-tabula-stop-row-click
                :disabled="isBusy"
                :aria-label="isRevealed ? `Hide ${column.label}` : `Reveal ${column.label}`"
                :aria-pressed="isRevealed"
                class="inline-flex min-h-6 min-w-6 items-center justify-center rounded border border-tabula-border px-1.5 py-0.5 text-xs text-tabula-muted transition-colors hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 disabled:opacity-55"
                @click.stop="toggleReveal"
            >
                <component :is="eyeOffIcon" v-if="isRevealed" class="h-3.5 w-3.5" />
                <component :is="eyeIcon" v-else class="h-3.5 w-3.5" />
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

        <p v-if="error !== null" role="alert" class="text-xs text-tabula-danger">
            {{ error }}
        </p>
    </div>
</template>

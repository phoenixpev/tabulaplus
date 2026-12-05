<script setup lang="ts">
import { computed, onScopeDispose, shallowRef } from 'vue'
import { resolveIcon } from '../icons'
import type { CellComponentProps } from '../types/components'
import { useTabulaCellEnv } from './cellEnv'

interface StackCellProps {
    monospace?: boolean | undefined
    copyable?: boolean | undefined
    empty_text?: string | null | undefined
    subtitle_monospace?: boolean | undefined
    truncate?: boolean | undefined
    subtitle?: string | undefined
}

const props = defineProps<CellComponentProps<unknown, StackCellProps>>()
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
const shouldTruncate = computed(() => props.componentProps.truncate ?? true)
const subtitleText = computed(() => props.componentProps.subtitle ?? '')
const hasSubtitle = computed(() => subtitleText.value !== '')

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

            <button
                v-if="componentProps.copyable && !isEmpty"
                type="button"
                data-tabula-stop-row-click
                :aria-label="copied ? `Copied ${column.label}` : `Copy ${column.label}`"
                class="inline-flex min-h-6 min-w-6 shrink-0 items-center justify-center rounded border border-tabula-border px-1.5 py-0.5 text-xs text-tabula-muted transition-colors hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2"
                @click.stop="copyText"
            >
                <component
                    :is="checkIcon"
                    v-if="copied"
                    class="h-3 w-3 text-emerald-600 dark:text-emerald-400"
                />
                <component :is="copyIcon" v-else class="h-3 w-3" />
            </button>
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

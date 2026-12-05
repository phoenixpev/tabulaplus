<script setup lang="ts">
import { Link } from '@inertiajs/vue3'
import { computed, onScopeDispose, shallowRef } from 'vue'
import { resolveIcon } from '../icons'
import type { CellComponentProps } from '../types/components'
import { sanitizeSafeUrl } from '../utils/url'
import { useTabulaCellEnv } from './cellEnv'

interface LinkCellProps {
    monospace?: boolean | undefined
    copyable?: boolean | undefined
    empty_text?: string | null | undefined
    inertia?: boolean | undefined
    external?: boolean | undefined
    url?: string | undefined
}

const props = defineProps<CellComponentProps<unknown, LinkCellProps>>()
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
const targetUrl = computed(() =>
    sanitizeSafeUrl(props.componentProps.url, { allowMailtoTel: true }),
)
const hasUrl = computed(() => targetUrl.value !== '')
const isExternal = computed(() => props.componentProps.external === true)
const useInertia = computed(() => !isExternal.value && (props.componentProps.inertia ?? true))

const linkClass = computed(() => [
    'inline-flex min-h-6 items-center font-medium text-tabula-accent underline-offset-2 hover:underline focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 rounded-xs',
    props.componentProps.monospace ? 'font-mono text-xs' : '',
])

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
        class="inline-flex items-center gap-1.5"
        :class="isEmpty ? 'text-tabula-muted' : 'text-tabula-text'"
    >
        <span v-if="isEmpty">{{ componentProps.empty_text ?? '—' }}</span>

        <a
            v-else-if="hasUrl && isExternal"
            :href="targetUrl"
            target="_blank"
            rel="noopener noreferrer"
            data-tabula-stop-row-click
            :class="linkClass"
            @click.stop
        >
            {{ rawText }}
        </a>

        <Link
            v-else-if="hasUrl && useInertia"
            :href="targetUrl"
            data-tabula-stop-row-click
            :class="linkClass"
            @click.stop
        >
            {{ rawText }}
        </Link>

        <a
            v-else-if="hasUrl"
            :href="targetUrl"
            data-tabula-stop-row-click
            :class="linkClass"
            @click.stop
        >
            {{ rawText }}
        </a>

        <span v-else :class="componentProps.monospace ? 'font-mono text-xs' : ''">
            {{ rawText }}
        </span>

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

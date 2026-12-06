<script setup lang="ts">
import { computed, onScopeDispose, shallowRef } from 'vue'
import type { TableRow } from '@tabula'

const props = defineProps<{
    order_number?: string | undefined
    status?: string | undefined
    payload?: Record<string, unknown> | undefined
    row?: TableRow<Record<string, unknown>> | undefined
}>()

const emit = defineEmits<{
    close: []
}>()

const copied = shallowRef(false)
let copyTimer: ReturnType<typeof setTimeout> | undefined

onScopeDispose(() => {
    if (copyTimer !== undefined) {
        clearTimeout(copyTimer)
        copyTimer = undefined
    }
})

const resolvedOrderNumber = computed(() => {
    if (typeof props.order_number === 'string' && props.order_number !== '') {
        return props.order_number
    }
    const cellVal = props.row?.cells['order_number']
    return typeof cellVal === 'string' && cellVal !== '' ? cellVal : props.row?._key ?? 'Order'
})

const resolvedStatus = computed(() => {
    if (typeof props.status === 'string' && props.status !== '') {
        return props.status
    }
    const cellVal = props.row?.cells['status']
    return typeof cellVal === 'string' && cellVal !== '' ? cellVal : null
})

const formattedJson = computed(() =>
    JSON.stringify(props.payload ?? props.row?.cells ?? {}, null, 2),
)

async function copyPayload(): Promise<void> {
    if (typeof navigator === 'undefined' || !navigator.clipboard?.writeText) {
        return
    }
    try {
        await navigator.clipboard.writeText(formattedJson.value)
        copied.value = true
        if (copyTimer !== undefined) {
            clearTimeout(copyTimer)
        }
        copyTimer = setTimeout(() => {
            copied.value = false
            copyTimer = undefined
        }, 1800)
    } catch {
        // Ignore clipboard denial gracefully.
    }
}
</script>

<template>
    <div class="space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex flex-wrap items-center gap-2">
                <span class="rounded bg-tabula-surface-subtle px-2 py-0.5 font-mono text-xs font-semibold text-tabula-text ring-1 ring-tabula-border">
                    {{ resolvedOrderNumber }}
                </span>
                <span
                    v-if="resolvedStatus"
                    class="rounded-full bg-indigo-50 px-2.5 py-0.5 text-xs font-medium capitalize text-indigo-800 ring-1 ring-inset ring-indigo-200 dark:bg-indigo-950/60 dark:text-indigo-200 dark:ring-indigo-700/60"
                >
                    {{ resolvedStatus }}
                </span>
            </div>

            <button
                type="button"
                class="inline-flex min-h-8 items-center rounded-md border border-tabula-border bg-tabula-surface px-3 py-1 text-xs font-medium text-tabula-text transition-colors hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="copyPayload"
            >
                {{ copied ? 'Copied JSON' : 'Copy JSON' }}
            </button>
        </div>

        <pre class="max-h-96 overflow-auto rounded-lg border border-tabula-border bg-slate-950 p-4 font-mono text-xs leading-relaxed text-slate-100"><code>{{ formattedJson }}</code></pre>

        <div class="flex justify-end">
            <button
                type="button"
                class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3.5 py-1.5 text-xs font-medium text-tabula-text transition-colors hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="emit('close')"
            >
                Close
            </button>
        </div>
    </div>
</template>

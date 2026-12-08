<script setup lang="ts">
import { computed } from 'vue'
import { useClipboardCopy } from '../composables/useClipboardCopy'
import { resolveIcon } from '../icons'
import { useTabulaCellEnv } from './cellEnv'

const {
    text,
    columnLabel,
    mode = 'icon',
    shrink = false,
    buttonClass = 'inline-flex min-h-6 min-w-6 items-center justify-center rounded border border-tabula-border px-1.5 py-0.5 text-xs text-tabula-muted transition-colors hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2',
} = defineProps<{
    text: string
    columnLabel: string
    mode?: 'icon' | 'label' | 'icon-label' | undefined
    shrink?: boolean | undefined
    buttonClass?: string | undefined
}>()

const env = useTabulaCellEnv()
const { copied, copy } = useClipboardCopy()

const checkIcon = computed(() => resolveIcon('check', env.icons))
const copyIcon = computed(() => resolveIcon('copy', env.icons))
</script>

<template>
    <button
        type="button"
        data-tabula-stop-row-click
        :aria-label="copied ? `Copied ${columnLabel}` : `Copy ${columnLabel}`"
        :class="[buttonClass, shrink ? 'shrink-0' : '']"
        @click.stop="copy(text)"
    >
        <component
            :is="checkIcon"
            v-if="copied"
            class="h-3 w-3 text-emerald-600 dark:text-emerald-400"
            :class="mode === 'icon-label' ? '' : ''"
        />
        <span v-else-if="mode === 'label'">Copy</span>
        <component
            :is="copyIcon"
            v-else
            class="h-3 w-3"
        />
        <span v-if="mode === 'icon-label'" :class="copied ? 'ms-1' : 'ms-1'">
            {{ copied ? 'Copied' : 'Copy' }}
        </span>
    </button>
</template>

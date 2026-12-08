<script setup lang="ts">
import { computed, nextTick } from 'vue'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { ClipboardFormat } from '../types/components'
import type { TableSchema } from '../types/schema'
import { handleMenuKeydown, handleMenuTriggerKeydown } from '../utils/menuKeyboard'

const {
    schema,
    variant = 'toolbar',
} = defineProps<{
    schema: TableSchema
    variant?: 'toolbar' | 'bulk' | undefined
}>()

const open = defineModel<boolean>('open', { default: false })

const emit = defineEmits<{
    select: [format: ClipboardFormat]
}>()

const plugin = useTabulaContext()
const copyIcon = computed(() => resolveIcon('copy', plugin.icons))
const formats: readonly ClipboardFormat[] = ['tsv', 'markdown', 'json']

function onSelect(format: ClipboardFormat): void {
    open.value = false
    emit('select', format)
}
</script>

<template>
    <div
        :data-tabula-clipboard-root="variant === 'toolbar' ? '' : undefined"
        :data-tabula-bulk-clipboard="variant === 'bulk' ? '' : undefined"
        class="relative inline-block"
    >
        <button
            type="button"
            :data-tabula-clipboard-trigger="variant === 'toolbar' ? '' : undefined"
            :data-tabula-bulk-clipboard-trigger="variant === 'bulk' ? '' : undefined"
            aria-haspopup="menu"
            :aria-expanded="open"
            :class="
                variant === 'bulk'
                    ? 'inline-flex min-h-8 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent'
                    : 'inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text shadow-2xs transition-colors hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent'
            "
            @click.stop="open = !open"
            @keydown="
                handleMenuTriggerKeydown($event, {
                    isOpen: open,
                    open: () => (open = true),
                    close: () => (open = false),
                    waitForRender: nextTick,
                })
            "
        >
            <component :is="copyIcon" class="h-3.5 w-3.5 text-tabula-muted" />
            <span>{{ translate(schema, plugin.t, 'clipboard.copy') }}</span>
        </button>

        <div
            v-if="open"
            role="menu"
            class="absolute end-0 z-30 mt-1 min-w-40 rounded-md border border-tabula-border bg-tabula-surface py-1 shadow-lg"
            @keydown="handleMenuKeydown($event, () => (open = false))"
        >
            <button
                v-for="fmt in formats"
                :key="fmt"
                type="button"
                role="menuitem"
                :data-tabula-copy-format="variant === 'toolbar' ? fmt : undefined"
                :data-tabula-bulk-copy-format="variant === 'bulk' ? fmt : undefined"
                class="flex w-full items-center px-3 py-1.5 text-start text-xs text-tabula-text hover:bg-tabula-surface-subtle"
                @click="onSelect(fmt)"
            >
                {{ translate(schema, plugin.t, `clipboard.${fmt}`) }}
            </button>
        </div>
    </div>
</template>

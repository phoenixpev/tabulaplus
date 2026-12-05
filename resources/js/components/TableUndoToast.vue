<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed } from 'vue'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'

const {
    table: tableState,
    ui,
} = defineProps<{
    table: UseServerTableReturn<TCells>
    ui?: DataTableUiClasses | undefined
}>()

const plugin = useTabulaContext()
const undoIcon = computed(() => resolveIcon('arrowUturnLeft', plugin.icons))
const closeIcon = computed(() => resolveIcon('x', plugin.icons))
</script>

<template>
    <div
        v-if="tableState.undoToasts.value.length > 0"
        data-tabula-undo-toast
        role="status"
        aria-live="polite"
        class="fixed end-4 bottom-4 z-50 flex max-w-sm flex-col gap-2"
        :class="ui?.undoToast"
    >
        <div
            v-for="toast in tableState.undoToasts.value"
            :key="toast.token"
            :data-tabula-undo-token="toast.token"
            class="flex flex-col gap-1 rounded-tabula border border-tabula-border bg-tabula-surface px-4 py-3 text-sm text-tabula-text shadow-lg"
        >
            <div class="flex items-center justify-between gap-3">
                <div class="flex items-center gap-2">
                    <span class="font-medium">{{ toast.label }}</span>
                    <span class="font-mono text-xs tabular-nums text-tabula-muted">
                        {{ toast.remainingSeconds }}s
                    </span>
                </div>

                <div class="flex items-center gap-1.5">
                    <button
                        type="button"
                        :disabled="toast.isExecuting"
                        class="inline-flex min-h-7 items-center gap-1 rounded-md border border-tabula-border bg-tabula-surface-subtle px-2.5 py-1 text-xs font-medium text-tabula-accent hover:bg-tabula-accent/10 focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:opacity-60"
                        @click="tableState.executeUndo(toast.token)"
                    >
                        <component :is="undoIcon" class="h-3.5 w-3.5" />
                        <span>{{ translate(tableState.schema.value, plugin.t, 'actions.undo') }}</span>
                    </button>

                    <button
                        type="button"
                        :aria-label="translate(tableState.schema.value, plugin.t, 'actions.close')"
                        class="inline-flex min-h-7 min-w-7 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="tableState.dismissUndo(toast.token)"
                    >
                        <component :is="closeIcon" class="h-3.5 w-3.5" />
                    </button>
                </div>
            </div>

            <p v-if="toast.error !== null" role="alert" class="text-xs text-tabula-danger">
                {{ toast.error }}
            </p>
        </div>
    </div>
</template>

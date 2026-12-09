<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, type Component } from 'vue'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { ActionToastTone, DataTableUiClasses, UseServerTableReturn } from '../types/components'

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
const checkIcon = computed(() => resolveIcon('check', plugin.icons))
const infoIcon = computed(() => resolveIcon('info', plugin.icons))
const alertIcon = computed(() => resolveIcon('alertCircle', plugin.icons))

const undoToasts = computed(() => tableState.undoToasts?.value ?? [])
const actionToasts = computed(() => tableState.actionToasts?.value ?? [])

const TONE_CARD_CLASSES: Record<ActionToastTone, string> = {
    success: 'border-emerald-200 dark:border-emerald-800/60',
    info: 'border-sky-200 dark:border-sky-800/60',
    warning: 'border-amber-200 dark:border-amber-800/60',
    error: 'border-rose-200 dark:border-rose-800/60',
}

const TONE_ICON_CLASSES: Record<ActionToastTone, string> = {
    success: 'text-emerald-600 dark:text-emerald-400',
    info: 'text-sky-600 dark:text-sky-400',
    warning: 'text-amber-600 dark:text-amber-400',
    error: 'text-tabula-danger',
}

function resolveToneIcon(tone: ActionToastTone): Component {
    if (tone === 'success') {
        return checkIcon.value
    }
    if (tone === 'warning' || tone === 'error') {
        return alertIcon.value
    }
    return infoIcon.value
}
</script>

<template>
    <div
        v-if="undoToasts.length > 0 || actionToasts.length > 0"
        class="fixed end-4 bottom-4 z-50 flex max-w-sm flex-col gap-2"
        :class="ui?.undoToast"
    >
        <div
            v-if="undoToasts.length > 0"
            data-tabula-undo-toast
            role="status"
            aria-live="polite"
            class="flex flex-col gap-2"
        >
            <div
                v-for="toast in undoToasts"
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
                            @click="tableState.executeUndo?.(toast.token)"
                        >
                            <component :is="undoIcon" class="h-3.5 w-3.5" />
                            <span>{{ translate(tableState.schema?.value, plugin.t, 'actions.undo') }}</span>
                        </button>

                        <button
                            type="button"
                            :aria-label="translate(tableState.schema?.value, plugin.t, 'actions.close')"
                            class="inline-flex min-h-7 min-w-7 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click="tableState.dismissUndo?.(toast.token)"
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

        <div
            v-for="toast in actionToasts"
            :key="toast.id"
            data-tabula-action-toast
            :data-tabula-action-toast-id="toast.id"
            :data-tabula-toast-tone="toast.tone"
            :role="toast.tone === 'error' ? 'alert' : 'status'"
            :aria-live="toast.tone === 'error' ? 'assertive' : 'polite'"
            class="flex items-center justify-between gap-3 rounded-tabula border bg-tabula-surface px-4 py-3 text-sm text-tabula-text shadow-lg"
            :class="TONE_CARD_CLASSES[toast.tone]"
        >
            <div class="flex items-center gap-2">
                <component
                    :is="resolveToneIcon(toast.tone)"
                    class="h-4 w-4 shrink-0"
                    :class="TONE_ICON_CLASSES[toast.tone]"
                />
                <span class="font-medium">{{ toast.message }}</span>
            </div>

            <button
                type="button"
                data-tabula-action-toast-dismiss
                :aria-label="translate(tableState.schema?.value, plugin.t, 'actions.close')"
                class="inline-flex min-h-7 min-w-7 shrink-0 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="tableState.dismissActionToast?.(toast.id)"
            >
                <component :is="closeIcon" class="h-3.5 w-3.5" />
            </button>
        </div>
    </div>
</template>

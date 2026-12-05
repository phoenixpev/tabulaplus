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

const sparklesIcon = computed(() => resolveIcon('sparkles', plugin.icons))
const refreshIcon = computed(() => resolveIcon('refresh', plugin.icons))
const clearIcon = computed(() => resolveIcon('x', plugin.icons))

const pendingCount = computed(() => tableState.pendingUpdatesCount.value)

const bannerMessage = computed(() => {
    const key =
        pendingCount.value === 1
            ? 'realtime.new_update_single'
            : 'realtime.new_updates_count'
    return translate(tableState.schema.value, plugin.t, key, {
        count: pendingCount.value,
    })
})
</script>

<template>
    <div
        v-if="pendingCount > 0"
        data-tabula-realtime-banner
        role="status"
        aria-live="polite"
        class="flex flex-wrap items-center justify-between gap-2 border-b border-sky-200 bg-sky-50 px-4 py-2 text-xs text-sky-900 dark:border-sky-800 dark:bg-sky-950/40 dark:text-sky-200 sm:px-5"
        :class="ui?.realtimeBanner"
    >
        <div class="flex items-center gap-2 font-medium">
            <component :is="sparklesIcon" class="h-4 w-4 shrink-0 text-sky-600 dark:text-sky-400" />
            <span>{{ bannerMessage }}</span>
        </div>

        <div class="flex items-center gap-2">
            <button
                type="button"
                data-tabula-realtime-refresh
                class="inline-flex min-h-7 items-center gap-1 rounded border border-sky-300 bg-white px-2.5 py-0.5 font-medium text-sky-900 hover:bg-sky-100 focus-visible:outline-2 focus-visible:outline-tabula-accent dark:border-sky-700 dark:bg-sky-900 dark:text-sky-100"
                @click="tableState.applyRealtimeUpdates()"
            >
                <component :is="refreshIcon" class="h-3.5 w-3.5" />
                <span>{{ translate(tableState.schema.value, plugin.t, 'realtime.refresh') }}</span>
            </button>

            <button
                type="button"
                data-tabula-realtime-dismiss
                :aria-label="translate(tableState.schema.value, plugin.t, 'realtime.dismiss')"
                class="inline-flex min-h-7 min-w-7 items-center justify-center rounded text-sky-700 hover:bg-sky-100 dark:text-sky-300 dark:hover:bg-sky-900"
                @click="tableState.dismissRealtimeUpdates()"
            >
                <component :is="clearIcon" class="h-3.5 w-3.5" />
            </button>
        </div>
    </div>
</template>

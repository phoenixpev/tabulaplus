<script setup lang="ts">
import { computed } from 'vue'
import { resolveHttpErrorMessage, translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses } from '../types/components'
import type { TableSchema } from '../types/schema'

const {
    error,
    schema,
    ui,
} = defineProps<{
    error: Error
    schema?: TableSchema | undefined
    ui?: DataTableUiClasses | undefined
}>()

const emit = defineEmits<{
    retry: []
}>()

const plugin = useTabulaContext()

const alertIcon = computed(() => resolveIcon('alertCircle', plugin.icons))
const refreshIcon = computed(() => resolveIcon('refresh', plugin.icons))
const retryLabel = computed(() => translate(schema, plugin.t, 'actions.refresh'))
const errorMessage = computed(() =>
    resolveHttpErrorMessage(error, schema, plugin.t, 'errors.generic'),
)
</script>

<template>
    <div
        role="alert"
        class="flex flex-wrap items-center justify-between gap-3 border-b border-rose-200 bg-rose-50/90 px-4 py-3 text-sm text-rose-900 dark:border-rose-800/60 dark:bg-rose-950/50 dark:text-rose-100"
        :class="ui?.error"
    >
        <div class="flex items-center gap-2.5">
            <component :is="alertIcon" class="h-4 w-4 shrink-0 text-tabula-danger" />
            <span class="font-medium">{{ errorMessage }}</span>
        </div>

        <button
            type="button"
            class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-rose-300 bg-white px-3 py-1.5 text-xs font-medium text-rose-800 shadow-xs transition-colors hover:bg-rose-100 dark:border-rose-700 dark:bg-rose-900/60 dark:text-rose-100 dark:hover:bg-rose-900"
            @click="emit('retry')"
        >
            <component :is="refreshIcon" class="h-3.5 w-3.5" />
            <span>{{ retryLabel }}</span>
        </button>
    </div>
</template>

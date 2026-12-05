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

const checkIcon = computed(() => resolveIcon('check', plugin.icons))
const xIcon = computed(() => resolveIcon('x', plugin.icons))
const alertIcon = computed(() => resolveIcon('alertCircle', plugin.icons))

const dirtyCount = computed(() => tableState.dirtyCells.value.size)

const isVisible = computed(
    () =>
        tableState.isBatchEditMode.value ||
        tableState.hasUnsavedChanges.value ||
        tableState.isOffline.value ||
        tableState.batchCommitError.value !== null,
)

const unsavedLabel = computed(() => {
    if (dirtyCount.value === 0) {
        return translate(tableState.schema.value, plugin.t, 'batch.edit_mode')
    }
    const key = dirtyCount.value === 1 ? 'batch.unsaved_single' : 'batch.unsaved_count'
    return translate(tableState.schema.value, plugin.t, key, {
        count: dirtyCount.value,
    })
})
</script>

<template>
    <div
        v-if="isVisible"
        data-tabula-batch-bar
        role="region"
        aria-label="Batch editing controls"
        class="border-t border-amber-300/70 bg-amber-50/90 px-4 py-2.5 text-xs text-amber-950 dark:border-amber-800/70 dark:bg-amber-950/40 dark:text-amber-100 sm:px-5"
        :class="ui?.batchBar"
    >
        <div
            v-if="tableState.isOffline.value || tableState.batchCommitError.value !== null"
            data-tabula-offline-banner
            role="alert"
            class="mb-2 flex flex-wrap items-center justify-between gap-2 rounded-md border border-rose-300 bg-rose-50 px-3 py-2 text-xs text-rose-900 dark:border-rose-800 dark:bg-rose-950/50 dark:text-rose-200"
        >
            <div class="flex items-center gap-2">
                <component :is="alertIcon" class="h-4 w-4 shrink-0" />
                <span>
                    {{
                        tableState.batchCommitError.value ??
                        translate(tableState.schema.value, plugin.t, 'errors.offline')
                    }}
                </span>
            </div>

            <button
                v-if="dirtyCount > 0"
                type="button"
                data-tabula-batch-retry
                :disabled="tableState.isCommittingBatch.value"
                class="inline-flex min-h-7 items-center rounded border border-rose-400 bg-white px-2.5 py-0.5 font-medium text-rose-900 hover:bg-rose-100 disabled:opacity-50 dark:border-rose-700 dark:bg-rose-900 dark:text-rose-100"
                @click="tableState.commitBatchChanges()"
            >
                {{ translate(tableState.schema.value, plugin.t, 'errors.retry') }}
            </button>
        </div>

        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-2 font-medium">
                <span
                    data-tabula-batch-count
                    class="inline-flex items-center rounded-full bg-amber-500/20 px-2.5 py-0.5 font-semibold"
                >
                    {{ unsavedLabel }}
                </span>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <template v-if="dirtyCount > 0">
                    <button
                        type="button"
                        data-tabula-batch-discard
                        :disabled="tableState.isCommittingBatch.value"
                        class="inline-flex min-h-8 items-center gap-1 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1 font-medium text-tabula-text hover:bg-tabula-surface-subtle disabled:opacity-50"
                        @click="tableState.discardBatchChanges()"
                    >
                        <component :is="xIcon" class="h-3.5 w-3.5" />
                        <span>{{ translate(tableState.schema.value, plugin.t, 'batch.discard') }}</span>
                    </button>

                    <button
                        type="button"
                        data-tabula-batch-save
                        :disabled="tableState.isCommittingBatch.value"
                        class="inline-flex min-h-8 items-center gap-1 rounded-md bg-tabula-accent px-3 py-1 font-medium text-white hover:opacity-90 disabled:opacity-50"
                        @click="tableState.commitBatchChanges()"
                    >
                        <component :is="checkIcon" class="h-3.5 w-3.5" />
                        <span>
                            {{
                                tableState.isCommittingBatch.value
                                    ? translate(tableState.schema.value, plugin.t, 'actions.processing')
                                    : translate(tableState.schema.value, plugin.t, 'batch.save')
                            }}
                        </span>
                    </button>
                </template>

                <button
                    v-else-if="tableState.isBatchEditMode.value"
                    type="button"
                    data-tabula-batch-done
                    class="inline-flex min-h-8 items-center gap-1 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1 font-medium text-tabula-text hover:bg-tabula-surface-subtle"
                    @click="tableState.toggleBatchEditMode(false)"
                >
                    <span>{{ translate(tableState.schema.value, plugin.t, 'actions.close') }}</span>
                </button>
            </div>
        </div>
    </div>
</template>

<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, defineAsyncComponent, shallowRef, watch } from 'vue'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'

const TableAiBatchEditReview = defineAsyncComponent(
    () => import('@tabula/components/TableAiBatchEditReview.vue'),
)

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
const sparklesIcon = computed(() => resolveIcon('sparkles', plugin.icons))
const chevronDownIcon = computed(() => resolveIcon('chevronDown', plugin.icons))
const filterIcon = computed(() => resolveIcon('filter', plugin.icons))

const dirtyCount = computed(() => tableState.dirtyCells.value.size)
const aiStagedCount = computed(() => tableState.aiStagedCount.value)
const hasAiStaged = computed(() => aiStagedCount.value > 0)
const batchResult = computed(() => tableState.ai?.batchEditResult.value ?? null)
const isReviewExpanded = shallowRef(false)

watch(hasAiStaged, (active) => {
    if (!active) {
        isReviewExpanded.value = false
    }
})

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

const visibleRowKeys = computed(() => new Set(tableState.rows.value.map((row) => row._key)))

const offPageCount = computed(() => {
    if (!hasAiStaged.value) {
        return 0
    }
    let count = 0
    for (const entry of tableState.dirtyCells.value.values()) {
        if (!visibleRowKeys.value.has(entry.rowKey)) {
            count++
        }
    }
    return count
})

const skippedSummaryText = computed(() => {
    const summary = batchResult.value?.skipped_summary
    if (!summary) {
        return ''
    }
    const parts: string[] = []
    if (summary.unauthorized_count > 0) {
        parts.push(`${summary.unauthorized_count} unauthorized`)
    }
    if (summary.locked_count > 0) {
        parts.push(`${summary.locked_count} locked`)
    }
    if (summary.validation_failed_count > 0) {
        parts.push(`${summary.validation_failed_count} validation errors`)
    }
    if (summary.unchanged_count > 0) {
        parts.push(`${summary.unchanged_count} unchanged`)
    }
    if (parts.length === 0) {
        return ''
    }
    return translate(tableState.schema.value, plugin.t, 'ai.batch_edit_skipped_summary', {
        summary: parts.join(', '),
    })
})

const droppedEditsText = computed(() => {
    const dropped = batchResult.value?.dropped_edits ?? []
    if (dropped.length === 0) {
        return ''
    }
    return translate(tableState.schema.value, plugin.t, 'ai.batch_edit_dropped_edits', {
        columns: dropped.map((item) => item.column_key).join(', '),
    })
})

const canFilterAffected = computed(
    () =>
        hasAiStaged.value &&
        batchResult.value?.target_query_patch !== null &&
        batchResult.value?.target_query_patch !== undefined,
)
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
            <div class="flex flex-wrap items-center gap-2 font-medium">
                <span
                    data-tabula-batch-count
                    class="inline-flex items-center rounded-full bg-amber-500/20 px-2.5 py-0.5 font-semibold"
                >
                    {{ unsavedLabel }}
                </span>

                <span
                    v-if="hasAiStaged"
                    data-tabula-batch-ai-badge
                    class="inline-flex items-center gap-1 rounded-full border border-tabula-accent/40 bg-tabula-surface px-2.5 py-0.5 font-semibold text-tabula-accent"
                >
                    <component :is="sparklesIcon" class="h-3 w-3 shrink-0" />
                    <span>({{ aiStagedCount }} AI-staged)</span>
                </span>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <template v-if="hasAiStaged">
                    <button
                        type="button"
                        data-tabula-batch-review-toggle
                        :aria-expanded="isReviewExpanded ? 'true' : 'false'"
                        class="inline-flex min-h-8 items-center gap-1 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="isReviewExpanded = !isReviewExpanded"
                    >
                        <span>
                            {{
                                isReviewExpanded
                                    ? translate(
                                          tableState.schema.value,
                                          plugin.t,
                                          'ai.batch_edit_hide_diffs',
                                      )
                                    : translate(
                                          tableState.schema.value,
                                          plugin.t,
                                          'ai.batch_edit_review_diffs',
                                      )
                            }}
                        </span>
                        <component
                            :is="chevronDownIcon"
                            class="h-3.5 w-3.5 transition-transform"
                            :class="isReviewExpanded ? 'rotate-180' : ''"
                        />
                    </button>

                    <button
                        v-if="canFilterAffected"
                        type="button"
                        data-tabula-batch-filter-affected
                        class="inline-flex min-h-8 items-center gap-1 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="tableState.ai.applyBatchEditTargetFilter()"
                    >
                        <component :is="filterIcon" class="h-3.5 w-3.5 text-tabula-muted" />
                        <span>{{
                            translate(
                                tableState.schema.value,
                                plugin.t,
                                'ai.batch_edit_filter_affected',
                            )
                        }}</span>
                    </button>

                    <button
                        type="button"
                        data-tabula-batch-discard-ai
                        :disabled="tableState.isCommittingBatch.value"
                        class="inline-flex min-h-8 items-center gap-1 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 font-medium text-tabula-text hover:bg-tabula-surface-subtle disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="tableState.discardAiStagedChanges()"
                    >
                        <span>{{
                            translate(tableState.schema.value, plugin.t, 'ai.batch_edit_discard_ai')
                        }}</span>
                    </button>
                </template>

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

        <div
            v-if="
                hasAiStaged &&
                (offPageCount > 0 ||
                    batchResult?.truncated ||
                    skippedSummaryText !== '' ||
                    droppedEditsText !== '')
            "
            class="mt-2 flex flex-col gap-1 rounded-md border border-amber-300/80 bg-amber-100/70 px-3 py-2 text-[11px] text-amber-950 dark:border-amber-700/70 dark:bg-amber-950/60 dark:text-amber-100"
        >
            <p v-if="offPageCount > 0" data-tabula-batch-off-page-notice>
                {{
                    translate(tableState.schema.value, plugin.t, 'ai.batch_edit_off_page_notice', {
                        count: offPageCount,
                    })
                }}
            </p>
            <p v-if="batchResult?.truncated" data-tabula-batch-truncated-notice>
                {{
                    translate(
                        tableState.schema.value,
                        plugin.t,
                        'ai.batch_edit_truncated_notice',
                        {
                            max: batchResult.capped_at,
                            total: batchResult.total_matching_rows,
                        },
                    )
                }}
            </p>
            <p v-if="skippedSummaryText !== ''" data-tabula-batch-skipped-notice>
                {{ skippedSummaryText }}
            </p>
            <p v-if="droppedEditsText !== ''" data-tabula-batch-dropped-notice>
                {{ droppedEditsText }}
            </p>
        </div>

        <TableAiBatchEditReview
            v-if="hasAiStaged && isReviewExpanded"
            :table="tableState"
            :ui="ui"
        />
    </div>
</template>

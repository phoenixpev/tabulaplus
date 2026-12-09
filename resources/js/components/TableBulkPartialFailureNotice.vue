<script setup lang="ts">
import { computed } from 'vue'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses } from '../types/components'
import type { ActionPartialFailureMeta } from '../types/wire'
import { BADGE_TONE_CLASSES } from '../utils/styles'

const {
    failures,
    ui,
} = defineProps<{
    failures: ActionPartialFailureMeta
    ui?: DataTableUiClasses | undefined
}>()

const emit = defineEmits<{
    dismiss: []
}>()

const plugin = useTabulaContext()

const alertIcon = computed(() => resolveIcon('alertCircle', plugin.icons))
const closeIcon = computed(() => resolveIcon('x', plugin.icons))

const isAllFailed = computed(() => failures.succeeded_count === 0)

const summaryText = computed(
    () =>
        `${failures.succeeded_count} of ${failures.total_count} succeeded · ${failures.failed_count} skipped`,
)
</script>

<template>
    <div
        data-tabula-bulk-partial-failures
        :role="isAllFailed ? 'alert' : 'status'"
        :aria-live="isAllFailed ? undefined : 'polite'"
        class="border-b px-4 py-3 text-start text-xs sm:px-5"
        :class="[
            isAllFailed
                ? 'border-rose-200 bg-rose-50/90 text-rose-900 dark:border-rose-800/60 dark:bg-rose-950/50 dark:text-rose-100'
                : 'border-amber-200 bg-amber-50/90 text-amber-900 dark:border-amber-800/60 dark:bg-amber-950/40 dark:text-amber-100',
            ui?.bulkPartialFailureNotice,
        ]"
    >
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div class="flex items-center gap-2">
                <component :is="alertIcon" class="h-4 w-4 shrink-0" />
                <p class="font-semibold">{{ summaryText }}</p>
            </div>

            <button
                type="button"
                data-tabula-partial-failure-dismiss
                aria-label="Dismiss partial failure notice"
                class="inline-flex min-h-8 items-center gap-1 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="emit('dismiss')"
            >
                <component :is="closeIcon" class="h-3.5 w-3.5 shrink-0" />
                <span>Dismiss</span>
            </button>
        </div>

        <ul
            role="list"
            class="mt-2.5 max-h-56 space-y-1.5 overflow-y-auto"
        >
            <li
                v-for="item in failures.partial_failures"
                :key="`${item.row_key}:${item.code}`"
                :data-tabula-partial-failure-item="item.row_key"
                :data-tabula-partial-failure-code="item.code"
                class="flex flex-wrap items-baseline justify-between gap-2 rounded border border-tabula-border/80 bg-tabula-surface/90 px-2.5 py-1.5 text-tabula-text"
            >
                <div class="flex min-w-0 flex-wrap items-center gap-2">
                    <span class="font-medium">
                        {{ item.label || item.row_key }}
                    </span>
                    <span
                        class="inline-flex items-center rounded-full px-2 py-0.5 font-mono text-[10px] font-medium ring-1 ring-inset"
                        :class="BADGE_TONE_CLASSES[isAllFailed ? 'danger' : 'warning']"
                    >
                        {{ item.code }}
                    </span>
                </div>
                <span class="text-tabula-muted">{{ item.message }}</span>
            </li>
        </ul>

        <p
            v-if="(failures.truncated_failure_count ?? 0) > 0"
            class="mt-2 text-[11px] font-medium opacity-85"
        >
            +{{ failures.truncated_failure_count }} more skipped rows not shown.
        </p>
    </div>
</template>

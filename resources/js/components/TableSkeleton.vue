<script setup lang="ts">
import { computed } from 'vue'
import type { TableSkeletonProps } from '../types/components'
import { normalizeMaxHeight } from '../utils/layout'

const CELL_WIDTH_CLASSES = ['w-3/4', 'w-2/3', 'w-1/2'] as const

const {
    rows = 10,
    columns = 5,
    maxHeight = undefined,
    ui,
} = defineProps<TableSkeletonProps>()

const safeRows = computed<number>(() =>
    Number.isFinite(rows) ? Math.max(1, Math.floor(rows)) : 10,
)

const safeColumns = computed<number>(() =>
    Number.isFinite(columns) ? Math.max(1, Math.floor(columns)) : 5,
)

const normalizedMaxHeight = computed<string | null>(() => normalizeMaxHeight(maxHeight))

function cellWidthClass(rowIndex: number, colIndex: number): string {
    return CELL_WIDTH_CLASSES[(rowIndex + colIndex) % CELL_WIDTH_CLASSES.length] ?? 'w-2/3'
}
</script>

<template>
    <div
        role="status"
        aria-busy="true"
        aria-label="Loading table data"
        class="overflow-hidden rounded-tabula border border-tabula-border bg-tabula-surface shadow-xs"
        :class="ui?.skeleton"
    >
        <div
            data-tabula-skeleton-toolbar
            class="flex flex-wrap items-center justify-between gap-3 border-b border-tabula-border bg-tabula-surface-subtle/60 px-4 py-3"
        >
            <div class="h-9 w-56 animate-pulse motion-reduce:animate-none rounded-md bg-slate-200/80 dark:bg-slate-700/70" />
            <div class="flex items-center gap-2">
                <div class="h-9 w-24 animate-pulse motion-reduce:animate-none rounded-md bg-slate-200/80 dark:bg-slate-700/70" />
                <div class="h-9 w-24 animate-pulse motion-reduce:animate-none rounded-md bg-slate-200/80 dark:bg-slate-700/70" />
            </div>
        </div>

        <div
            :data-tabula-max-height="normalizedMaxHeight ?? undefined"
            :class="normalizedMaxHeight ? 'overflow-auto' : 'overflow-x-auto'"
            :style="normalizedMaxHeight ? { maxHeight: normalizedMaxHeight, overflowY: 'auto' } : undefined"
        >
            <table aria-hidden="true" class="w-full border-collapse">
                <thead
                    data-tabula-skeleton-header
                    class="border-b border-tabula-border bg-tabula-surface-subtle"
                    :class="normalizedMaxHeight ? 'sticky top-0 z-10' : ''"
                >
                    <tr>
                        <th
                            v-for="colIndex in safeColumns"
                            :key="`hdr-${colIndex}`"
                            class="px-4 py-3 text-start"
                        >
                            <div
                                class="h-3.5 animate-pulse motion-reduce:animate-none rounded bg-slate-200/80 dark:bg-slate-700/70"
                                :class="cellWidthClass(0, colIndex)"
                            />
                        </th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-tabula-border bg-tabula-surface">
                    <tr
                        v-for="rowIndex in safeRows"
                        :key="`row-${rowIndex}`"
                        data-tabula-skeleton-row
                        class="h-11"
                    >
                        <td
                            v-for="colIndex in safeColumns"
                            :key="`cell-${rowIndex}-${colIndex}`"
                            class="px-4 py-3"
                        >
                            <div
                                class="h-4 animate-pulse motion-reduce:animate-none rounded bg-slate-200/75 dark:bg-slate-700/60"
                                :class="cellWidthClass(rowIndex, colIndex)"
                            />
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div
            data-tabula-skeleton-pagination
            class="flex flex-wrap items-center justify-between gap-3 border-t border-tabula-border bg-tabula-surface-subtle/70 px-4 py-3"
        >
            <div class="h-4 w-40 animate-pulse motion-reduce:animate-none rounded bg-slate-200/75 dark:bg-slate-700/60" />
            <div class="flex items-center gap-2">
                <div class="h-9 w-20 animate-pulse motion-reduce:animate-none rounded-md bg-slate-200/75 dark:bg-slate-700/60" />
                <div class="h-9 w-28 animate-pulse motion-reduce:animate-none rounded-md bg-slate-200/75 dark:bg-slate-700/60" />
            </div>
        </div>
    </div>
</template>

<script setup lang="ts">
import type { DataTableUiClasses } from '../types/components'

const {
    rows = 5,
    columns = 4,
    ui,
} = defineProps<{
    rows?: number | undefined
    columns?: number | undefined
    ui?: DataTableUiClasses | undefined
}>()
</script>

<template>
    <div
        role="status"
        aria-busy="true"
        aria-label="Loading table data"
        class="overflow-hidden rounded-tabula border border-tabula-border bg-tabula-surface shadow-xs"
        :class="ui?.skeleton"
    >
        <div class="flex items-center justify-between border-b border-tabula-border bg-tabula-surface-subtle px-4 py-3">
            <div class="h-9 w-56 animate-pulse rounded-md bg-slate-200/80 dark:bg-slate-700/70" />
            <div class="flex items-center gap-2">
                <div class="h-9 w-24 animate-pulse rounded-md bg-slate-200/80 dark:bg-slate-700/70" />
                <div class="h-9 w-24 animate-pulse rounded-md bg-slate-200/80 dark:bg-slate-700/70" />
            </div>
        </div>
        <div class="divide-y divide-tabula-border">
            <div
                v-for="rowIndex in rows"
                :key="rowIndex"
                class="grid gap-4 px-4 py-3.5"
                :style="{ gridTemplateColumns: `repeat(${columns}, minmax(0, 1fr))` }"
            >
                <div
                    v-for="colIndex in columns"
                    :key="colIndex"
                    class="h-4 animate-pulse rounded bg-slate-200/75 dark:bg-slate-700/60"
                />
            </div>
        </div>
    </div>
</template>

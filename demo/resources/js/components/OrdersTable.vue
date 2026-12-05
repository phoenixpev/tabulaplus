<script setup lang="ts">
import { computed } from 'vue'
import { FlexRender, type Header, type VueTable } from '@tanstack/vue-table'
import type { ordersTableFeatures } from '@/composables/useOrdersTable'
import type { OrderRecord } from '@/types/orders'

const {
    table,
    isFetching,
    isPlaceholderData,
    hasActiveFilters,
} = defineProps<{
    table: VueTable<typeof ordersTableFeatures, OrderRecord>
    isFetching: boolean
    isPlaceholderData: boolean
    hasActiveFilters: boolean
}>()

const emit = defineEmits<{
    clearFilters: []
}>()

const headerGroups = computed(() => table.getHeaderGroups())
const rows = computed(() => table.getRowModel().rows)
const columnCount = computed(() => Math.max(1, table.getAllLeafColumns().length))
const isUpdating = computed(() => isFetching && isPlaceholderData)

function getAriaSort(
    header: Header<typeof ordersTableFeatures, OrderRecord, unknown>,
): 'ascending' | 'descending' | 'none' | undefined {
    if (!header.column.getCanSort()) {
        return undefined
    }

    const sorted = header.column.getIsSorted()
    if (sorted === 'asc') {
        return 'ascending'
    }
    if (sorted === 'desc') {
        return 'descending'
    }

    return 'none'
}

function isRightAligned(
    headerOrCell: { column: { columnDef: { meta?: { align?: 'left' | 'right' } } } },
): boolean {
    return headerOrCell.column.columnDef.meta?.align === 'right'
}
</script>

<template>
    <div class="relative overflow-x-auto">
        <div
            v-if="isUpdating"
            class="pointer-events-none absolute inset-x-0 top-0 z-10 h-0.5 bg-indigo-500/80 animate-pulse"
            aria-hidden="true"
        />

        <table class="min-w-full divide-y divide-slate-200 text-left text-sm">
            <thead class="bg-slate-50/90">
                <tr v-for="headerGroup in headerGroups" :key="headerGroup.id">
                    <th
                        v-for="header in headerGroup.headers"
                        :key="header.id"
                        scope="col"
                        :aria-sort="getAriaSort(header)"
                        class="px-4 py-3 text-xs font-semibold tracking-wide text-slate-600 select-none sm:px-5"
                        :class="isRightAligned(header) ? 'text-right' : 'text-left'"
                    >
                        <template v-if="!header.isPlaceholder">
                            <button
                                v-if="header.column.getCanSort()"
                                type="button"
                                class="group inline-flex min-h-7 items-center gap-1.5 rounded px-1 -mx-1 py-0.5 font-semibold text-slate-700 transition-colors hover:text-indigo-700"
                                :class="isRightAligned(header) ? 'flex-row-reverse' : ''"
                                @click="header.column.getToggleSortingHandler()?.($event)"
                            >
                                <span><FlexRender :header="header" /></span>
                                <span
                                    class="inline-flex size-4 items-center justify-center rounded transition-colors"
                                    :class="
                                        header.column.getIsSorted()
                                            ? 'text-indigo-600'
                                            : 'text-slate-600 group-hover:text-slate-800'
                                    "
                                    aria-hidden="true"
                                >
                                    <svg
                                        v-if="header.column.getIsSorted() === 'asc'"
                                        viewBox="0 0 16 16"
                                        fill="currentColor"
                                        class="size-3.5"
                                    >
                                        <path
                                            fill-rule="evenodd"
                                            d="M8 3.25a.75.75 0 0 1 .53.22l3.25 3.25a.75.75 0 1 1-1.06 1.06L8 5.06 5.28 7.78a.75.75 0 0 1-1.06-1.06l3.25-3.25A.75.75 0 0 1 8 3.25Z"
                                            clip-rule="evenodd"
                                        />
                                    </svg>
                                    <svg
                                        v-else-if="header.column.getIsSorted() === 'desc'"
                                        viewBox="0 0 16 16"
                                        fill="currentColor"
                                        class="size-3.5"
                                    >
                                        <path
                                            fill-rule="evenodd"
                                            d="M8 12.75a.75.75 0 0 1-.53-.22L4.22 9.28a.75.75 0 0 1 1.06-1.06L8 10.94l2.72-2.72a.75.75 0 1 1 1.06 1.06l-3.25 3.25a.75.75 0 0 1-.53.22Z"
                                            clip-rule="evenodd"
                                        />
                                    </svg>
                                    <svg
                                        v-else
                                        viewBox="0 0 16 16"
                                        fill="currentColor"
                                        class="size-3.5"
                                    >
                                        <path
                                            fill-rule="evenodd"
                                            d="M5.22 6.28a.75.75 0 0 1 0-1.06L7.47 2.97a.75.75 0 0 1 1.06 0l2.25 2.25a.75.75 0 1 1-1.06 1.06L8 4.56 6.28 6.28a.75.75 0 0 1-1.06 0Zm5.56 3.44a.75.75 0 0 1 0 1.06l-2.25 2.25a.75.75 0 0 1-1.06 0L5.22 10.78a.75.75 0 1 1 1.06-1.06L8 11.44l1.72-1.72a.75.75 0 0 1 1.06 0Z"
                                            clip-rule="evenodd"
                                        />
                                    </svg>
                                </span>
                            </button>

                            <FlexRender v-else :header="header" />
                        </template>
                    </th>
                </tr>
            </thead>

            <tbody
                class="divide-y divide-slate-200 bg-white transition-opacity duration-150"
                :class="isUpdating ? 'opacity-65' : 'opacity-100'"
            >
                <tr v-if="rows.length === 0">
                    <td :colspan="columnCount" class="px-6 py-14 text-center">
                        <div class="mx-auto max-w-md space-y-2">
                            <p class="text-sm font-semibold text-slate-900">
                                No matching orders
                            </p>
                            <p class="text-sm text-slate-600">
                                {{
                                    hasActiveFilters
                                        ? 'No orders matched your current search or filter criteria.'
                                        : 'No order records are available right now.'
                                }}
                            </p>
                            <div v-if="hasActiveFilters" class="pt-2">
                                <button
                                    type="button"
                                    class="inline-flex min-h-9 items-center justify-center rounded-md border border-slate-300 bg-white px-3.5 py-1.5 text-sm font-medium text-slate-700 shadow-xs transition-colors hover:bg-slate-50"
                                    @click="emit('clearFilters')"
                                >
                                    Clear filters
                                </button>
                            </div>
                        </div>
                    </td>
                </tr>

                <tr
                    v-for="row in rows"
                    v-else
                    :key="row.id"
                    class="transition-colors hover:bg-slate-50/80"
                >
                    <td
                        v-for="cell in row.getAllCells()"
                        :key="cell.id"
                        class="px-4 py-3.5 align-middle sm:px-5"
                        :class="isRightAligned(cell) ? 'text-right' : 'text-left'"
                    >
                        <FlexRender :cell="cell" />
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
</template>

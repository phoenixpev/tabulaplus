<script setup lang="ts">
import { computed } from 'vue'
import type { AllowedPerPage, OrdersPaginationMeta } from '@/types/orders'
import { formatInteger } from '@/utils/formatters'

const {
    meta,
    perPage,
    perPageOptions,
    canPreviousPage,
    canNextPage,
} = defineProps<{
    meta: OrdersPaginationMeta
    perPage: AllowedPerPage
    perPageOptions: ReadonlyArray<AllowedPerPage>
    canPreviousPage: boolean
    canNextPage: boolean
}>()

const emit = defineEmits<{
    firstPage: []
    previousPage: []
    nextPage: []
    lastPage: []
    'update:perPage': [value: AllowedPerPage]
}>()

const summaryText = computed(() => {
    if (meta.total === 0 || meta.from === null || meta.to === null) {
        return 'Showing 0 orders'
    }

    return `Showing ${formatInteger(meta.from)} to ${formatInteger(meta.to)} of ${formatInteger(meta.total)} orders`
})

function onPerPageChange(event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLSelectElement)) {
        return
    }

    const parsed = Number(target.value)
    if (parsed === 10 || parsed === 25 || parsed === 50) {
        emit('update:perPage', parsed)
    }
}
</script>

<template>
    <div
        class="flex flex-col gap-4 border-t border-slate-200 bg-slate-50/70 px-4 py-3.5 sm:flex-row sm:items-center sm:justify-between sm:px-6"
    >
        <p class="text-sm text-slate-600" role="status" aria-live="polite">
            {{ summaryText }}
        </p>

        <div class="flex flex-wrap items-center justify-between gap-4 sm:justify-end">
            <div class="flex items-center gap-2">
                <label for="orders-per-page" class="text-xs font-medium text-slate-600">
                    Rows per page
                </label>
                <select
                    id="orders-per-page"
                    :value="perPage"
                    class="min-h-9 rounded-md border border-slate-300 bg-white px-2.5 py-1.5 text-sm text-slate-900 shadow-xs transition-colors hover:border-slate-400"
                    @change="onPerPageChange"
                >
                    <option v-for="size in perPageOptions" :key="size" :value="size">
                        {{ size }}
                    </option>
                </select>
            </div>

            <nav aria-label="Orders pagination" class="flex items-center gap-1.5">
                <button
                    type="button"
                    aria-label="First page"
                    :disabled="!canPreviousPage"
                    class="inline-flex min-h-9 min-w-9 items-center justify-center rounded-md border border-slate-300 bg-white px-2.5 text-xs font-medium text-slate-700 shadow-xs transition-colors hover:bg-slate-100 disabled:cursor-not-allowed disabled:opacity-45 disabled:hover:bg-white"
                    @click="emit('firstPage')"
                >
                    First
                </button>
                <button
                    type="button"
                    aria-label="Previous page"
                    :disabled="!canPreviousPage"
                    class="inline-flex min-h-9 min-w-9 items-center justify-center rounded-md border border-slate-300 bg-white px-2.5 text-xs font-medium text-slate-700 shadow-xs transition-colors hover:bg-slate-100 disabled:cursor-not-allowed disabled:opacity-45 disabled:hover:bg-white"
                    @click="emit('previousPage')"
                >
                    Previous
                </button>

                <span class="px-2 text-xs font-medium tabular-nums text-slate-700">
                    Page {{ formatInteger(meta.current_page) }} of {{ formatInteger(meta.last_page) }}
                </span>

                <button
                    type="button"
                    aria-label="Next page"
                    :disabled="!canNextPage"
                    class="inline-flex min-h-9 min-w-9 items-center justify-center rounded-md border border-slate-300 bg-white px-2.5 text-xs font-medium text-slate-700 shadow-xs transition-colors hover:bg-slate-100 disabled:cursor-not-allowed disabled:opacity-45 disabled:hover:bg-white"
                    @click="emit('nextPage')"
                >
                    Next
                </button>
                <button
                    type="button"
                    aria-label="Last page"
                    :disabled="!canNextPage"
                    class="inline-flex min-h-9 min-w-9 items-center justify-center rounded-md border border-slate-300 bg-white px-2.5 text-xs font-medium text-slate-700 shadow-xs transition-colors hover:bg-slate-100 disabled:cursor-not-allowed disabled:opacity-45 disabled:hover:bg-white"
                    @click="emit('lastPage')"
                >
                    Last
                </button>
            </nav>
        </div>
    </div>
</template>

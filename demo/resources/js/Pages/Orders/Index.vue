<script setup lang="ts">
import { ref } from 'vue'
import { Head } from '@inertiajs/vue3'
import OrdersTable from '@/components/OrdersTable.vue'
import TablePagination from '@/components/TablePagination.vue'
import { useOrdersTable } from '@/composables/useOrdersTable'
import AppLayout from '@/Layouts/AppLayout.vue'
import type { OrdersIndexPageProps } from '@/types/orders'
import { formatInteger } from '@/utils/formatters'

defineOptions({
    layout: AppLayout,
})

const props = defineProps<OrdersIndexPageProps>()

const {
    table,
    meta,
    queryState,
    searchInput,
    hasActiveFilters,
    isFetching,
    isPlaceholderData,
    isError,
    error,
    setSearch,
    setStatusFilter,
    setCategoryFilter,
    setPerPage,
    clearFilters,
    retry,
} = useOrdersTable(() => props.initialData)

const searchInputRef = ref<HTMLInputElement | null>(null)

function onClearSearch(): void {
    setSearch('')
    searchInputRef.value?.focus()
}

function onClearFilters(): void {
    clearFilters()
    searchInputRef.value?.focus()
}

function onSearchInput(event: Event): void {
    const target = event.target
    if (target instanceof HTMLInputElement) {
        setSearch(target.value)
    }
}

function onStatusChange(event: Event): void {
    const target = event.target
    if (target instanceof HTMLSelectElement) {
        const matched = props.filterOptions.statuses.find((opt) => opt.value === target.value)
        setStatusFilter(matched ? matched.value : '')
    }
}

function onCategoryChange(event: Event): void {
    const target = event.target
    if (target instanceof HTMLSelectElement) {
        const matched = props.filterOptions.categories.find((opt) => opt.value === target.value)
        setCategoryFilter(matched ? matched.value : '')
    }
}
</script>

<template>
    <Head title="Orders Directory" />

    <section class="space-y-6">
        <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
            <div class="space-y-1">
                <h1 class="text-2xl font-semibold tracking-tight text-slate-900">
                    Orders Directory
                </h1>
                <p class="max-w-2xl text-sm text-slate-600">
                    Inspect customer orders with server-backed search, filtering, column sorting, and pagination.
                </p>
            </div>

            <div class="flex items-center gap-2.5" role="status" aria-live="polite">
                <span
                    v-if="isFetching"
                    class="inline-flex items-center gap-2 rounded-full border border-indigo-200 bg-indigo-50 px-3 py-1 text-xs font-medium text-indigo-800"
                >
                    <span
                        class="size-2 rounded-full bg-indigo-600 animate-pulse"
                        aria-hidden="true"
                    />
                    Updating…
                </span>
                <span
                    v-else
                    class="inline-flex items-center rounded-full border border-slate-200 bg-white px-3 py-1 text-xs font-medium tabular-nums text-slate-700 shadow-2xs"
                >
                    {{ formatInteger(meta.total) }} {{ meta.total === 1 ? 'order' : 'orders' }}
                </span>
            </div>
        </div>

        <div
            v-if="isError"
            role="alert"
            class="flex flex-col gap-3 rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-900 sm:flex-row sm:items-center sm:justify-between"
        >
            <div>
                <p class="font-medium">Unable to refresh orders</p>
                <p class="text-xs text-rose-800">
                    {{ error?.message ?? 'An unexpected network error occurred.' }}
                </p>
            </div>
            <button
                type="button"
                class="inline-flex min-h-9 shrink-0 items-center justify-center rounded-md border border-rose-300 bg-white px-3.5 py-1.5 text-xs font-semibold text-rose-900 shadow-xs transition-colors hover:bg-rose-100"
                @click="retry"
            >
                Retry
            </button>
        </div>

        <div class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-xs">
            <div class="border-b border-slate-200 bg-white px-4 py-4 sm:px-6">
                <div class="flex flex-col gap-3 md:flex-row md:items-end">
                    <div class="min-w-0 md:flex-1">
                        <label
                            for="orders-search"
                            class="mb-1.5 block text-xs font-medium text-slate-700"
                        >
                            Search orders
                        </label>
                        <div class="relative">
                            <input
                                id="orders-search"
                                ref="searchInputRef"
                                type="search"
                                :value="searchInput"
                                placeholder="Order #, customer name, or email..."
                                class="block min-h-9 w-full rounded-md border border-slate-300 bg-white py-1.5 pr-9 pl-3 text-sm text-slate-900 placeholder:text-slate-500 shadow-xs transition-colors hover:border-slate-400"
                                @input="onSearchInput"
                            />
                            <button
                                v-if="searchInput !== ''"
                                type="button"
                                aria-label="Clear search"
                                class="absolute inset-y-0 right-1.5 my-auto inline-flex size-7 items-center justify-center rounded text-slate-600 transition-colors hover:bg-slate-100 hover:text-slate-900"
                                @click="onClearSearch"
                            >
                                <svg
                                    viewBox="0 0 16 16"
                                    fill="currentColor"
                                    class="size-3.5"
                                    aria-hidden="true"
                                >
                                    <path
                                        d="M5.28 4.22a.75.75 0 0 0-1.06 1.06L6.94 8l-2.72 2.72a.75.75 0 1 0 1.06 1.06L8 9.06l2.72 2.72a.75.75 0 1 0 1.06-1.06L9.06 8l2.72-2.72a.75.75 0 0 0-1.06-1.06L8 6.94 5.28 4.22Z"
                                    />
                                </svg>
                            </button>
                        </div>
                    </div>

                    <div class="min-w-0 md:w-40 lg:w-48 md:shrink-0">
                        <label
                            for="orders-status"
                            class="mb-1.5 block text-xs font-medium text-slate-700"
                        >
                            Status
                        </label>
                        <select
                            id="orders-status"
                            :value="queryState.status"
                            class="block min-h-9 w-full rounded-md border border-slate-300 bg-white px-3 py-1.5 text-sm text-slate-900 shadow-xs transition-colors hover:border-slate-400"
                            @change="onStatusChange"
                        >
                            <option value="">All statuses</option>
                            <option
                                v-for="option in props.filterOptions.statuses"
                                :key="option.value"
                                :value="option.value"
                            >
                                {{ option.label }}
                            </option>
                        </select>
                    </div>

                    <div class="min-w-0 md:w-40 lg:w-48 md:shrink-0">
                        <label
                            for="orders-category"
                            class="mb-1.5 block text-xs font-medium text-slate-700"
                        >
                            Category
                        </label>
                        <select
                            id="orders-category"
                            :value="queryState.category"
                            class="block min-h-9 w-full rounded-md border border-slate-300 bg-white px-3 py-1.5 text-sm text-slate-900 shadow-xs transition-colors hover:border-slate-400"
                            @change="onCategoryChange"
                        >
                            <option value="">All categories</option>
                            <option
                                v-for="option in props.filterOptions.categories"
                                :key="option.value"
                                :value="option.value"
                            >
                                {{ option.label }}
                            </option>
                        </select>
                    </div>

                    <div v-if="hasActiveFilters" class="md:shrink-0">
                        <button
                            type="button"
                            class="inline-flex min-h-9 w-full items-center justify-center rounded-md border border-slate-300 bg-white px-3 py-1.5 text-xs font-medium whitespace-nowrap text-slate-700 shadow-xs transition-colors hover:bg-slate-50 md:w-auto"
                            @click="onClearFilters"
                        >
                            Clear filters
                        </button>
                    </div>
                </div>
            </div>

            <OrdersTable
                :table="table"
                :is-fetching="isFetching"
                :is-placeholder-data="isPlaceholderData"
                :has-active-filters="hasActiveFilters"
                @clear-filters="onClearFilters"
            />

            <TablePagination
                :meta="meta"
                :per-page="queryState.per_page"
                :per-page-options="props.filterOptions.per_page_options"
                :can-previous-page="table.getCanPreviousPage()"
                :can-next-page="table.getCanNextPage()"
                @first-page="table.firstPage()"
                @previous-page="table.previousPage()"
                @next-page="table.nextPage()"
                @last-page="table.lastPage()"
                @update:per-page="setPerPage"
            />
        </div>
    </section>
</template>

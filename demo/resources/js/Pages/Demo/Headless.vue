<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { computed, useTemplateRef } from 'vue'
import {
    formatDate,
    formatMoney,
    formatNumber,
    useServerTable,
} from '@tabula/headless'
import type {
    ColumnSchema,
    FilterOption,
    TableInitialPayload,
    TableRow,
    TableTransport,
} from '@tabula/headless'
import DemoFeatureChecklist from '@/components/DemoFeatureChecklist.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import type { HeadlessOrderCells } from '@/types/demo'
import type { OrderCategory, OrderStatus } from '@/types/orders'

defineOptions({
    layout: DemoLayout,
})

const props = defineProps<{
    headlessOrdersTable: TableInitialPayload<HeadlessOrderCells>
    transport?: TableTransport<TableRow<HeadlessOrderCells>> | undefined
}>()

const {
    rows,
    meta,
    schema,
    queryState,
    searchInput,
    hasActiveFilters,
    isFetching,
    isPlaceholderData,
    isError,
    error,
    setSearch,
    setFilter,
    resetAll,
    toggleSort,
    nextPage,
    previousPage,
    retry,
} = useServerTable<HeadlessOrderCells>(
    () => props.headlessOrdersTable,
    props.transport !== undefined ? { transport: props.transport } : {},
)

const searchInputRef = useTemplateRef<HTMLInputElement>('searchInputEl')

const DEFAULT_STATUS_OPTIONS: readonly FilterOption[] = [
    { value: 'pending', label: 'Pending' },
    { value: 'processing', label: 'Processing' },
    { value: 'completed', label: 'Completed' },
    { value: 'cancelled', label: 'Cancelled' },
]

const STATUS_PILL_STYLES: Record<OrderStatus, { container: string; dot: string; label: string }> = {
    pending: {
        container: 'bg-amber-50 text-amber-900 ring-amber-200/80',
        dot: 'bg-amber-600',
        label: 'Pending',
    },
    processing: {
        container: 'bg-sky-50 text-sky-900 ring-sky-200/80',
        dot: 'bg-sky-600',
        label: 'Processing',
    },
    completed: {
        container: 'bg-emerald-50 text-emerald-900 ring-emerald-200/80',
        dot: 'bg-emerald-600',
        label: 'Completed',
    },
    cancelled: {
        container: 'bg-rose-50 text-rose-900 ring-rose-200/80',
        dot: 'bg-rose-600',
        label: 'Cancelled',
    },
}

const CATEGORY_LABELS: Record<OrderCategory, string> = {
    electronics: 'Electronics',
    software: 'Software',
    furniture: 'Furniture',
    services: 'Services',
}

const statusOptions = computed<readonly FilterOption[]>(() => {
    const configured = schema.value.filters.find((filter) => filter.key === 'status')?.options
    return configured && configured.length > 0 ? configured : DEFAULT_STATUS_OPTIONS
})

const categoryOptions = computed<readonly FilterOption[]>(
    () => schema.value.filters.find((filter) => filter.key === 'category')?.options ?? [],
)

const activeStatus = computed<string | null>(() => {
    const val = queryState.value.filters['status']
    return typeof val === 'string' && val !== '' ? val : null
})

const activeCategory = computed<string>(() => {
    const val = queryState.value.filters['category']
    return typeof val === 'string' ? val : ''
})

const statusSummaryText = computed(() => {
    const total = meta.value.total
    if (total === null) {
        return `${formatNumber(rows.value.length, { locale: schema.value.locale })} orders`
    }

    const countLabel = formatNumber(total, { locale: schema.value.locale })
    return `${countLabel} ${total === 1 ? 'order' : 'orders'}`
})

const paginationSummaryText = computed(() => {
    const currentMeta = meta.value
    const locale = schema.value.locale

    if (currentMeta.from === null || currentMeta.to === null) {
        return 'Showing 0 results'
    }

    const from = formatNumber(currentMeta.from, { locale })
    const to = formatNumber(currentMeta.to, { locale })

    if (currentMeta.total !== null) {
        const total = formatNumber(currentMeta.total, { locale })
        return `Showing ${from} to ${to} of ${total} results`
    }

    return `Showing ${from} to ${to} results`
})

const pageIndicatorText = computed(() => {
    const currentMeta = meta.value
    const currentPage = currentMeta.current_page ?? 1

    if (currentMeta.mode === 'offset') {
        return `Page ${currentPage} of ${currentMeta.last_page}`
    }

    return `Page ${currentPage}`
})

function getSortDirection(columnKey: string): 'asc' | 'desc' | null {
    const match = queryState.value.sort.find((clause) => clause.column === columnKey)
    return match ? match.direction : null
}

function getAriaSort(column: ColumnSchema): 'ascending' | 'descending' | 'none' | undefined {
    if (!column.sortable) {
        return undefined
    }

    const direction = getSortDirection(column.key)
    if (direction === 'asc') {
        return 'ascending'
    }
    if (direction === 'desc') {
        return 'descending'
    }
    return 'none'
}

function resolveStatusStyle(status: unknown): { container: string; dot: string; label: string } {
    if (typeof status === 'string' && status in STATUS_PILL_STYLES) {
        return STATUS_PILL_STYLES[status as OrderStatus]
    }
    return {
        container: 'bg-slate-100 text-slate-800 ring-slate-200',
        dot: 'bg-slate-500',
        label: typeof status === 'string' && status !== '' ? status : 'Unknown',
    }
}

function resolveCategoryLabel(category: unknown): string {
    if (typeof category === 'string' && category in CATEGORY_LABELS) {
        return CATEGORY_LABELS[category as OrderCategory]
    }
    return typeof category === 'string' && category !== '' ? category : '—'
}

function resolveMetaString(row: TableRow<HeadlessOrderCells>, key: string): string | null {
    const value = row.meta[key]
    return typeof value === 'string' && value.trim() !== '' ? value : null
}

function resolveCurrency(row: TableRow<HeadlessOrderCells>): string {
    const fromMeta = resolveMetaString(row, 'currency')
    if (fromMeta !== null) {
        return fromMeta
    }

    const fromProps = row._component_props?.['amount_cents']?.['currency']
    return typeof fromProps === 'string' && fromProps.trim() !== '' ? fromProps : 'USD'
}

function formatFallbackValue(value: unknown): string {
    if (value === null || value === undefined || value === '') {
        return '—'
    }
    return String(value)
}

function onSearchInput(event: Event): void {
    const target = event.target
    if (target instanceof HTMLInputElement) {
        setSearch(target.value)
    }
}

function onClearSearch(): void {
    setSearch('')
    searchInputRef.value?.focus()
}

function onCategoryChange(event: Event): void {
    const target = event.target
    if (target instanceof HTMLSelectElement) {
        setFilter('category', target.value === '' ? null : target.value)
    }
}

function onResetAll(): void {
    resetAll()
    searchInputRef.value?.focus()
}
</script>

<template>
    <Head title="Headless Orders — Tabula Showcase" />

    <section class="space-y-6">
        <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
            <div class="space-y-1.5">
                <div class="flex flex-wrap items-center gap-2">
                    <span
                        class="inline-flex items-center rounded-md bg-indigo-50 px-2 py-0.5 font-mono text-xs font-medium text-indigo-800 ring-1 ring-inset ring-indigo-200/80"
                    >
                        @tabula/headless
                    </span>
                    <span class="text-xs font-medium text-slate-600">
                        Zero styled components
                    </span>
                </div>
                <h1 class="text-2xl font-semibold tracking-tight text-slate-900">
                    Headless Orders
                </h1>
                <p class="max-w-2xl text-sm text-slate-600">
                    Custom Tailwind CSS v4 table powered exclusively by
                    <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">useServerTable()</code>
                    and headless formatting utilities.
                </p>
            </div>

            <div class="flex items-center gap-2.5" role="status" aria-live="polite">
                <span
                    v-if="isFetching"
                    class="inline-flex items-center gap-2 rounded-full border border-indigo-200 bg-indigo-50 px-3 py-1 text-xs font-medium text-indigo-800"
                >
                    <span
                        class="size-2 animate-pulse rounded-full bg-indigo-600"
                        aria-hidden="true"
                    />
                    Fetching…
                </span>
                <span
                    v-else
                    class="inline-flex items-center rounded-full border border-slate-200 bg-white px-3 py-1 text-xs font-medium tabular-nums text-slate-700 shadow-2xs"
                >
                    {{ statusSummaryText }}
                </span>
            </div>
        </div>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.headless" />

        <div
            v-if="isError"
            role="alert"
            class="flex flex-col gap-3 rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-900 sm:flex-row sm:items-center sm:justify-between"
        >
            <div>
                <p class="font-medium">Unable to refresh headless orders</p>
                <p class="text-xs text-rose-800">
                    {{ error?.message ?? 'An unexpected error occurred while loading rows.' }}
                </p>
            </div>
            <button
                type="button"
                class="inline-flex min-h-9 shrink-0 items-center justify-center rounded-md border border-rose-300 bg-white px-3.5 py-1.5 text-xs font-semibold text-rose-900 shadow-2xs transition-colors hover:bg-rose-100"
                @click="retry()"
            >
                Retry
            </button>
        </div>

        <div class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-xs">
            <div class="space-y-4 border-b border-slate-200 bg-white px-4 py-4 sm:px-6">
                <div class="flex flex-col gap-3 lg:flex-row lg:items-end lg:justify-between">
                    <div class="min-w-0 flex-1 lg:max-w-md">
                        <label
                            for="headless-orders-search"
                            class="mb-1.5 block text-xs font-medium text-slate-700"
                        >
                            Search orders
                        </label>
                        <div class="relative">
                            <input
                                id="headless-orders-search"
                                ref="searchInputEl"
                                type="search"
                                :value="searchInput"
                                :placeholder="schema.search?.placeholder ?? 'Search orders...'"
                                class="block min-h-9 w-full rounded-md border border-slate-300 bg-white py-1.5 pr-9 pl-3 text-sm text-slate-900 placeholder:text-slate-500 shadow-2xs transition-colors hover:border-slate-400"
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

                    <div class="flex flex-wrap items-end gap-3">
                        <div v-if="categoryOptions.length > 0" class="min-w-40">
                            <label
                                for="headless-orders-category"
                                class="mb-1.5 block text-xs font-medium text-slate-700"
                            >
                                Category
                            </label>
                            <select
                                id="headless-orders-category"
                                :value="activeCategory"
                                class="block min-h-9 w-full rounded-md border border-slate-300 bg-white px-3 py-1.5 text-sm text-slate-900 shadow-2xs transition-colors hover:border-slate-400"
                                @change="onCategoryChange"
                            >
                                <option value="">All categories</option>
                                <option
                                    v-for="option in categoryOptions"
                                    :key="option.value"
                                    :value="option.value"
                                >
                                    {{ option.label }}
                                </option>
                            </select>
                        </div>

                        <button
                            type="button"
                            data-testid="headless-reset"
                            class="inline-flex min-h-9 items-center justify-center rounded-md border border-slate-300 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 shadow-2xs transition-colors hover:bg-slate-50 hover:text-slate-950"
                            @click="onResetAll"
                        >
                            Reset
                        </button>
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <span class="text-xs font-medium text-slate-600">Status</span>
                    <div
                        role="group"
                        aria-label="Filter by status"
                        class="flex flex-wrap items-center gap-1.5"
                    >
                        <button
                            type="button"
                            :aria-pressed="activeStatus === null"
                            class="inline-flex min-h-8 items-center rounded-full border px-3 py-1 text-xs font-medium transition-colors"
                            :class="
                                activeStatus === null
                                    ? 'border-indigo-600 bg-indigo-600 text-white shadow-2xs'
                                    : 'border-slate-200 bg-slate-50 text-slate-700 hover:border-slate-300 hover:bg-slate-100'
                            "
                            @click="setFilter('status', null)"
                        >
                            All
                        </button>
                        <button
                            v-for="option in statusOptions"
                            :key="option.value"
                            type="button"
                            :aria-pressed="activeStatus === option.value"
                            class="inline-flex min-h-8 items-center rounded-full border px-3 py-1 text-xs font-medium transition-colors"
                            :class="
                                activeStatus === option.value
                                    ? 'border-indigo-600 bg-indigo-600 text-white shadow-2xs'
                                    : 'border-slate-200 bg-slate-50 text-slate-700 hover:border-slate-300 hover:bg-slate-100'
                            "
                            @click="setFilter('status', option.value)"
                        >
                            {{ option.label }}
                        </button>
                    </div>
                </div>
            </div>

            <div
                class="overflow-x-auto transition-opacity"
                :class="isPlaceholderData ? 'opacity-70' : 'opacity-100'"
            >
                <table class="w-full border-collapse text-left text-sm text-slate-900">
                    <thead class="border-b border-slate-200 bg-slate-50/90 text-xs font-semibold uppercase tracking-wide text-slate-600">
                        <tr>
                            <th
                                v-for="col in schema.columns"
                                :key="col.key"
                                scope="col"
                                :aria-sort="getAriaSort(col)"
                                class="whitespace-nowrap px-4 py-3"
                                :class="col.align === 'right' ? 'text-right' : 'text-left'"
                            >
                                <button
                                    v-if="col.sortable"
                                    type="button"
                                    class="inline-flex min-h-8 items-center gap-1.5 rounded px-1 -mx-1 font-semibold text-slate-700 transition-colors hover:text-indigo-700"
                                    @click="toggleSort(col.key)"
                                >
                                    <span>{{ col.label }}</span>
                                    <span
                                        class="text-[11px] leading-none"
                                        :class="
                                            getSortDirection(col.key) !== null
                                                ? 'text-indigo-600'
                                                : 'text-slate-400'
                                        "
                                        aria-hidden="true"
                                    >
                                        {{
                                            getSortDirection(col.key) === 'asc'
                                                ? '↑'
                                                : getSortDirection(col.key) === 'desc'
                                                  ? '↓'
                                                  : '↕'
                                        }}
                                    </span>
                                </button>
                                <span v-else>{{ col.label }}</span>
                            </th>
                        </tr>
                    </thead>

                    <tbody class="divide-y divide-slate-200 bg-white">
                        <tr v-if="rows.length === 0">
                            <td :colspan="schema.columns.length" class="px-6 py-12 text-center">
                                <div class="mx-auto max-w-sm space-y-2">
                                    <p class="text-sm font-semibold text-slate-900">
                                        {{
                                            hasActiveFilters
                                                ? 'No matching orders'
                                                : 'No orders available'
                                        }}
                                    </p>
                                    <p class="text-xs text-slate-600">
                                        {{
                                            hasActiveFilters
                                                ? 'Adjust or reset your active search and filters to see results.'
                                                : 'Seed the demo database to populate sample orders.'
                                        }}
                                    </p>
                                    <div v-if="hasActiveFilters" class="pt-2">
                                        <button
                                            type="button"
                                            class="inline-flex min-h-9 items-center rounded-md border border-slate-300 bg-white px-3 py-1.5 text-xs font-medium text-slate-700 shadow-2xs transition-colors hover:bg-slate-50"
                                            @click="onResetAll"
                                        >
                                            Reset filters
                                        </button>
                                    </div>
                                </div>
                            </td>
                        </tr>

                        <tr
                            v-for="row in rows"
                            v-else
                            :key="row._key"
                            class="transition-colors hover:bg-slate-50/80"
                        >
                            <td
                                v-for="col in schema.columns"
                                :key="col.key"
                                class="px-4 py-3 align-middle"
                                :class="col.align === 'right' ? 'text-right' : 'text-left'"
                            >
                                <span
                                    v-if="col.key === 'order_number'"
                                    class="font-mono text-xs font-semibold text-slate-900"
                                >
                                    {{ row.cells.order_number }}
                                </span>

                                <div v-else-if="col.key === 'customer_name'" class="min-w-0">
                                    <div class="font-medium text-slate-900">
                                        {{ row.cells.customer_name }}
                                    </div>
                                    <div
                                        v-if="resolveMetaString(row, 'customer_email')"
                                        class="truncate text-xs text-slate-600"
                                    >
                                        {{ resolveMetaString(row, 'customer_email') }}
                                    </div>
                                </div>

                                <span
                                    v-else-if="col.key === 'status'"
                                    class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-xs font-medium ring-1 ring-inset"
                                    :class="resolveStatusStyle(row.cells.status).container"
                                >
                                    <span
                                        class="size-1.5 rounded-full"
                                        :class="resolveStatusStyle(row.cells.status).dot"
                                        aria-hidden="true"
                                    />
                                    <span>{{ resolveStatusStyle(row.cells.status).label }}</span>
                                </span>

                                <span
                                    v-else-if="col.key === 'category'"
                                    class="text-sm text-slate-700"
                                >
                                    {{ resolveCategoryLabel(row.cells.category) }}
                                </span>

                                <span
                                    v-else-if="col.key === 'items_count'"
                                    class="tabular-nums text-sm text-slate-700"
                                >
                                    {{ formatNumber(row.cells.items_count, { locale: schema.locale }) }}
                                </span>

                                <span
                                    v-else-if="col.key === 'amount_cents'"
                                    class="font-medium tabular-nums text-slate-900"
                                >
                                    {{
                                        formatMoney(row.cells.amount_cents, resolveCurrency(row), {
                                            locale: schema.locale,
                                            inCents: true,
                                        })
                                    }}
                                </span>

                                <span
                                    v-else-if="col.key === 'ordered_at'"
                                    class="whitespace-nowrap text-sm text-slate-700"
                                >
                                    {{
                                        formatDate(row.cells.ordered_at, {
                                            locale: schema.locale,
                                            timezone: schema.timezone,
                                        })
                                    }}
                                </span>

                                <span v-else class="text-sm text-slate-700">
                                    {{ formatFallbackValue(row.cells[col.key]) }}
                                </span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div
                class="flex flex-col gap-3 border-t border-slate-200 bg-slate-50/70 px-4 py-3 sm:flex-row sm:items-center sm:justify-between sm:px-6"
            >
                <p class="text-sm text-slate-600">
                    {{ paginationSummaryText }}
                </p>

                <nav
                    aria-label="Headless table pagination"
                    class="flex items-center gap-2"
                >
                    <button
                        type="button"
                        aria-label="Previous page"
                        :disabled="!meta.has_previous"
                        class="inline-flex min-h-9 items-center justify-center rounded-md border border-slate-300 bg-white px-3 py-1.5 text-xs font-medium text-slate-700 shadow-2xs transition-colors hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-45"
                        @click="previousPage()"
                    >
                        Previous
                    </button>

                    <span class="px-2 text-xs font-medium tabular-nums text-slate-700">
                        {{ pageIndicatorText }}
                    </span>

                    <button
                        type="button"
                        aria-label="Next page"
                        :disabled="!meta.has_more"
                        class="inline-flex min-h-9 items-center justify-center rounded-md border border-slate-300 bg-white px-3 py-1.5 text-xs font-medium text-slate-700 shadow-2xs transition-colors hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-45"
                        @click="nextPage()"
                    >
                        Next
                    </button>
                </nav>
            </div>
        </div>
    </section>
</template>

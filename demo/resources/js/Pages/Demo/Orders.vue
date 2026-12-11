<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3'
import { VUE_QUERY_CLIENT, useQueryClient, type QueryClient } from '@tanstack/vue-query'
import {
    DataTable,
    createDefaultHttpClient,
    type TableHttpRequest,
    type TableInitialPayload,
    type TableRow,
    type TableSchema,
    type TableTransport,
    type UseServerTableOptions,
} from '@tabula'
import { computed, inject, shallowRef } from 'vue'
import DemoFeatureChecklist from '@/components/DemoFeatureChecklist.vue'
import OrderStatusBadge from '@/components/OrderStatusBadge.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import type { DemoOrderCells, DemoOrdersShowcaseState } from '@/types/demo'
import type { OrderStatus } from '@/types/orders'

defineOptions({
    layout: DemoLayout,
})

interface OrdersDisplayState {
    search_mode: 'contains' | 'starts_with' | 'exact'
    multi_default_sort: boolean
}

const props = defineProps<{
    ordersTable: TableInitialPayload<DemoOrderCells>
    showcase: DemoOrdersShowcaseState
    transport?: TableTransport<TableRow<DemoOrderCells>> | undefined
}>()

const PAGINATION_OPTIONS: ReadonlyArray<{
    value: DemoOrdersShowcaseState['pagination_mode']
    label: string
}> = [
    { value: 'offset', label: 'Offset' },
    { value: 'simple', label: 'Simple' },
    { value: 'cursor', label: 'Cursor' },
    { value: 'load_more', label: 'Load More' },
]

const COUNT_STRATEGY_OPTIONS: ReadonlyArray<{
    value: DemoOrdersShowcaseState['count_strategy']
    label: string
}> = [
    { value: 'exact', label: 'Exact' },
    { value: 'estimated', label: 'Estimated' },
    { value: 'capped', label: 'Capped' },
    { value: 'cached', label: 'Cached' },
]

const TRANSPORT_OPTIONS: ReadonlyArray<{
    value: DemoOrdersShowcaseState['transport_mode']
    label: string
}> = [
    { value: 'tanstack-query', label: 'TanStack Query' },
    { value: 'inertia', label: 'Inertia' },
    { value: 'fetch', label: 'Fetch' },
]

const SEARCH_MODE_OPTIONS: ReadonlyArray<{
    value: OrdersDisplayState['search_mode']
    label: string
}> = [
    { value: 'contains', label: 'Contains' },
    { value: 'starts_with', label: 'Starts With' },
    { value: 'exact', label: 'Exact' },
]

const MULTI_SORT_OPTIONS: ReadonlyArray<{
    value: boolean
    valueAttr: 'true' | 'false'
    label: string
}> = [
    { value: false, valueAttr: 'false', label: 'Single Default' },
    { value: true, valueAttr: 'true', label: 'Multi-Column Default' },
]

const VALID_ORDER_STATUSES = new Set<OrderStatus>([
    'pending',
    'processing',
    'completed',
    'cancelled',
])

const queryClient: QueryClient | null =
    inject<QueryClient | null>(VUE_QUERY_CLIENT, null) !== null ? useQueryClient() : null

const isSwitchingShowcase = shallowRef(false)

const orderNumberMeta = computed<Record<string, unknown>>(() => {
    const col = props.ordersTable.schema.columns.find((c) => c.key === 'order_number')
    return (col?.meta ?? {}) as Record<string, unknown>
})

const activeSearchMode = computed<OrdersDisplayState['search_mode']>(() => {
    const raw = orderNumberMeta.value['search_mode']
    if (raw === 'starts_with' || raw === 'exact' || raw === 'contains') {
        return raw
    }
    return 'contains'
})

const activeMultiDefaultSort = computed<boolean>(
    () => orderNumberMeta.value['multi_default_sort'] === true,
)

const activeDisplayState = computed<OrdersDisplayState>(() => ({
    search_mode: activeSearchMode.value,
    multi_default_sort: activeMultiDefaultSort.value,
}))

const activeTransport = computed(() => props.transport ?? props.showcase.transport_mode)

const tableInstanceKey = computed(
    () =>
        `${props.showcase.pagination_mode}:${props.showcase.count_strategy}:${props.showcase.transport_mode}:${activeSearchMode.value}:${activeMultiDefaultSort.value ? '1' : '0'}`,
)

const defaultHttpClient = createDefaultHttpClient()

function appendShowcaseQueryParams(
    url: string,
    showcase: DemoOrdersShowcaseState,
    display: OrdersDisplayState,
): string {
    const hashIndex = url.indexOf('#')
    const base = hashIndex !== -1 ? url.slice(0, hashIndex) : url
    const hash = hashIndex !== -1 ? url.slice(hashIndex) : ''
    const queryIndex = base.indexOf('?')
    const path = queryIndex !== -1 ? base.slice(0, queryIndex) : base
    const rawQuery = queryIndex !== -1 ? base.slice(queryIndex + 1) : ''

    const params = new URLSearchParams(rawQuery)
    params.set('pagination_mode', showcase.pagination_mode)
    params.set('count_strategy', showcase.count_strategy)
    params.set('transport_mode', showcase.transport_mode)
    params.set('search_mode', display.search_mode)
    params.set('multi_default_sort', display.multi_default_sort ? '1' : '0')

    return `${path}?${params.toString().replace(/%5B/gi, '[').replace(/%5D/gi, ']')}${hash}`
}

const tableOptions: UseServerTableOptions<DemoOrderCells> = {
    httpClient: {
        async request<TResponse = unknown>(input: TableHttpRequest) {
            if (input.method !== 'GET') {
                return defaultHttpClient.request<TResponse>(input)
            }

            return defaultHttpClient.request<TResponse>({
                ...input,
                url: appendShowcaseQueryParams(input.url, props.showcase, activeDisplayState.value),
            })
        },
    },
}

function updateShowcase(patch: Partial<DemoOrdersShowcaseState>): void {
    if (isSwitchingShowcase.value) {
        return
    }

    const nextShowcase: DemoOrdersShowcaseState = {
        ...props.showcase,
        ...patch,
    }

    if (
        nextShowcase.pagination_mode === props.showcase.pagination_mode &&
        nextShowcase.count_strategy === props.showcase.count_strategy &&
        nextShowcase.transport_mode === props.showcase.transport_mode
    ) {
        return
    }

    queryClient?.removeQueries({
        queryKey: [props.ordersTable.endpoints.get],
    })

    isSwitchingShowcase.value = true
    router.post(
        '/demo/orders/showcase',
        {
            pagination_mode: nextShowcase.pagination_mode,
            count_strategy: nextShowcase.count_strategy,
            transport_mode: nextShowcase.transport_mode,
        },
        {
            preserveScroll: true,
            onFinish: () => {
                isSwitchingShowcase.value = false
            },
        },
    )
}

function updateDisplayShowcase<K extends keyof OrdersDisplayState>(
    key: K,
    value: OrdersDisplayState[K],
): void {
    if (isSwitchingShowcase.value || activeDisplayState.value[key] === value) {
        return
    }

    queryClient?.removeQueries({
        queryKey: [props.ordersTable.endpoints.get],
    })

    isSwitchingShowcase.value = true
    router.post(
        '/demo/orders/showcase',
        { [key]: value },
        {
            preserveScroll: true,
            onFinish: () => {
                isSwitchingShowcase.value = false
            },
        },
    )
}

function getSwitcherButtonClasses(active: boolean): string {
    const base =
        'inline-flex min-h-8 items-center justify-center rounded-md px-2.5 py-1 text-xs font-medium transition-colors disabled:cursor-wait disabled:opacity-60'

    if (active) {
        return `${base} bg-indigo-600 text-white shadow-2xs`
    }

    return `${base} bg-transparent text-slate-700 hover:bg-white hover:text-slate-950`
}

function asOrderStatus(value: unknown): OrderStatus {
    if (typeof value === 'string' && VALID_ORDER_STATUSES.has(value as OrderStatus)) {
        return value as OrderStatus
    }
    return 'pending'
}

function readMetaString(meta: Record<string, unknown>, key: string): string | null {
    const value = meta[key]
    return typeof value === 'string' && value.trim() !== '' ? value : null
}

function formatCellText(value: unknown): string {
    if (value === null || value === undefined || value === '') {
        return '—'
    }
    return String(value)
}

function isSimpleOrCursor(schema: TableSchema): boolean {
    return (
        schema.pagination_mode === 'cursor' ||
        schema.pagination_mode === 'simple' ||
        schema.pagination_mode === 'load_more'
    )
}
</script>

<template>
    <Head title="Core Orders & Pagination — Tabula Showcase" />

    <section class="space-y-5">
        <header class="space-y-1">
            <h1 class="text-xl font-semibold tracking-tight text-slate-900">
                Core Orders &amp; Pagination
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                Server-driven query engine combining live pagination modes, count strategies, transport adapters, multi-column sorting, search modes, and 7 filter types.
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.orders" />

        <div
            aria-label="Live query engine controls"
            class="flex flex-wrap items-center gap-3 rounded-xl border border-slate-200 bg-white px-4 py-2.5 shadow-2xs"
        >
            <div class="flex items-center gap-1.5">
                <span class="text-xs font-medium text-slate-600">Pagination:</span>
                <div
                    role="group"
                    aria-label="Pagination mode"
                    class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-0.5"
                >
                    <button
                        v-for="option in PAGINATION_OPTIONS"
                        :key="option.value"
                        type="button"
                        data-showcase-group="pagination_mode"
                        :data-showcase-value="option.value"
                        :aria-pressed="props.showcase.pagination_mode === option.value"
                        :disabled="isSwitchingShowcase"
                        :class="getSwitcherButtonClasses(props.showcase.pagination_mode === option.value)"
                        @click="updateShowcase({ pagination_mode: option.value })"
                    >
                        {{ option.label }}
                    </button>
                </div>
            </div>

            <div class="flex items-center gap-1.5">
                <span class="text-xs font-medium text-slate-600">Count:</span>
                <div
                    role="group"
                    aria-label="Count strategy"
                    class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-0.5"
                >
                    <button
                        v-for="option in COUNT_STRATEGY_OPTIONS"
                        :key="option.value"
                        type="button"
                        data-showcase-group="count_strategy"
                        :data-showcase-value="option.value"
                        :aria-pressed="props.showcase.count_strategy === option.value"
                        :disabled="isSwitchingShowcase"
                        :class="getSwitcherButtonClasses(props.showcase.count_strategy === option.value)"
                        @click="updateShowcase({ count_strategy: option.value })"
                    >
                        {{ option.label }}
                    </button>
                </div>
            </div>

            <div class="flex items-center gap-1.5">
                <span class="text-xs font-medium text-slate-600">Transport:</span>
                <div
                    role="group"
                    aria-label="Transport mode"
                    class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-0.5"
                >
                    <button
                        v-for="option in TRANSPORT_OPTIONS"
                        :key="option.value"
                        type="button"
                        data-showcase-group="transport_mode"
                        :data-showcase-value="option.value"
                        :aria-pressed="props.showcase.transport_mode === option.value"
                        :disabled="isSwitchingShowcase"
                        :class="getSwitcherButtonClasses(props.showcase.transport_mode === option.value)"
                        @click="updateShowcase({ transport_mode: option.value })"
                    >
                        {{ option.label }}
                    </button>
                </div>
            </div>

            <div class="flex items-center gap-1.5">
                <span class="text-xs font-medium text-slate-600">Search:</span>
                <div
                    role="group"
                    aria-label="Search mode"
                    class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-0.5"
                >
                    <button
                        v-for="option in SEARCH_MODE_OPTIONS"
                        :key="option.value"
                        type="button"
                        data-showcase-group="search_mode"
                        :data-showcase-value="option.value"
                        :aria-pressed="activeSearchMode === option.value"
                        :disabled="isSwitchingShowcase"
                        :class="getSwitcherButtonClasses(activeSearchMode === option.value)"
                        @click="updateDisplayShowcase('search_mode', option.value)"
                    >
                        {{ option.label }}
                    </button>
                </div>
            </div>

            <div class="flex items-center gap-1.5">
                <span class="text-xs font-medium text-slate-600">Sort:</span>
                <div
                    role="group"
                    aria-label="Multi-column default sort"
                    class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-0.5"
                >
                    <button
                        v-for="option in MULTI_SORT_OPTIONS"
                        :key="option.valueAttr"
                        type="button"
                        data-showcase-group="multi_default_sort"
                        :data-showcase-value="option.valueAttr"
                        :aria-pressed="activeMultiDefaultSort === option.value"
                        :disabled="isSwitchingShowcase"
                        :class="getSwitcherButtonClasses(activeMultiDefaultSort === option.value)"
                        @click="updateDisplayShowcase('multi_default_sort', option.value)"
                    >
                        {{ option.label }}
                    </button>
                </div>
            </div>
        </div>

        <DataTable
            :key="tableInstanceKey"
            :initial="props.ordersTable"
            :transport="activeTransport"
            :options="tableOptions"
        >
            <template #cell-status="{ value }">
                <OrderStatusBadge :status="asOrderStatus(value)" />
            </template>

            <template #cell-customer_name="{ row, value }">
                <div class="min-w-0">
                    <div class="font-medium text-tabula-text">
                        {{ formatCellText(value) }}
                    </div>
                    <div
                        v-if="readMetaString(row.meta, 'customer_email')"
                        class="truncate text-xs text-tabula-muted"
                    >
                        {{ readMetaString(row.meta, 'customer_email') }}
                    </div>
                </div>
            </template>
        </DataTable>

        <details class="rounded-xl border border-slate-200 bg-white shadow-2xs">
            <summary class="cursor-pointer select-none px-4 py-3 text-xs font-semibold text-slate-800 hover:bg-slate-50/80 sm:px-5">
                Pagination &amp; Query Guardrail Notes
            </summary>
            <div class="border-t border-slate-200 px-4 py-3 text-xs leading-relaxed text-slate-600 sm:px-5">
                <p v-if="isSimpleOrCursor(props.ordersTable.schema)">
                    <template v-if="props.showcase.pagination_mode === 'load_more'">
                        Load More mode appends cursor pages in place with <code class="font-mono text-slate-800">includeCursorTotal(true)</code> and <code class="font-mono text-slate-800">clampOutOfRangePage(true)</code>; see <strong>Infinite Scroll &amp; Skeletons</strong> for IntersectionObserver auto-loading.
                    </template>
                    <template v-else-if="props.showcase.pagination_mode === 'cursor'">
                        Cursor mode disables non-deterministic relation/count sorts for stable keyset navigation.
                    </template>
                    <template v-else>
                        Simple pagination skips <code class="font-mono text-slate-800">COUNT(*)</code> queries for faster page flips.
                    </template>
                </p>
                <p v-else>
                    Offset pagination pairs cleanly with Exact, Estimated, Capped, or Cached count strategies. See <strong>Paginated Pages &amp; History</strong> for push/replace history modes and <strong>Theming</strong> for density/theme tokens.
                </p>
            </div>
        </details>
    </section>
</template>

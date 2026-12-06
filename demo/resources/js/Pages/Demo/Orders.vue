<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3'
import { VUE_QUERY_CLIENT, useQueryClient, type QueryClient } from '@tanstack/vue-query'
import { computed, inject, shallowRef } from 'vue'
import {
    DataTable,
    createDefaultHttpClient,
    type TableHttpRequest,
    type TableInitialPayload,
    type TableRow,
    type TableTransport,
    type UseServerTableOptions,
} from '@tabula'
import DemoFeatureChecklist from '@/components/DemoFeatureChecklist.vue'
import OrderStatusBadge from '@/components/OrderStatusBadge.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import type { DemoOrderCells, DemoOrdersShowcaseState } from '@/types/demo'
import type { OrderStatus } from '@/types/orders'

defineOptions({
    layout: DemoLayout,
})

const props = defineProps<{
    ordersTable: TableInitialPayload<DemoOrderCells>
    showcase: DemoOrdersShowcaseState
    transport?: TableTransport<TableRow<DemoOrderCells>> | undefined
}>()

interface ShowcaseControlOption {
    value: string
    label: string
    patch: Partial<DemoOrdersShowcaseState>
}

interface ShowcaseControlGroup {
    key: keyof DemoOrdersShowcaseState
    label: string
    ariaLabel: string
    options: readonly ShowcaseControlOption[]
}

const SHOWCASE_CONTROL_GROUPS: readonly ShowcaseControlGroup[] = [
    {
        key: 'pagination_mode',
        label: 'Pagination mode',
        ariaLabel: 'Pagination mode',
        options: [
            { value: 'offset', label: 'Offset', patch: { pagination_mode: 'offset' } },
            { value: 'simple', label: 'Simple', patch: { pagination_mode: 'simple' } },
            { value: 'cursor', label: 'Cursor', patch: { pagination_mode: 'cursor' } },
        ],
    },
    {
        key: 'count_strategy',
        label: 'Count strategy',
        ariaLabel: 'Count strategy',
        options: [
            { value: 'exact', label: 'Exact', patch: { count_strategy: 'exact' } },
            { value: 'estimated', label: 'Estimated', patch: { count_strategy: 'estimated' } },
            { value: 'capped', label: 'Capped', patch: { count_strategy: 'capped' } },
            { value: 'cached', label: 'Cached', patch: { count_strategy: 'cached' } },
        ],
    },
    {
        key: 'transport_mode',
        label: 'Transport',
        ariaLabel: 'Transport mode',
        options: [
            { value: 'tanstack-query', label: 'TanStack Query', patch: { transport_mode: 'tanstack-query' } },
            { value: 'inertia', label: 'Inertia', patch: { transport_mode: 'inertia' } },
            { value: 'fetch', label: 'Fetch', patch: { transport_mode: 'fetch' } },
        ],
    },
    {
        key: 'url_history_mode',
        label: 'Page history',
        ariaLabel: 'Page history mode',
        options: [
            { value: 'replace', label: 'Replace URL', patch: { url_history_mode: 'replace' } },
            {
                value: 'push',
                label: 'Separate Web Pages (Push History)',
                patch: { url_history_mode: 'push' },
            },
        ],
    },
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
const defaultHttpClient = createDefaultHttpClient()

const tableInstanceKey = computed(
    () =>
        `${props.showcase.pagination_mode}:${props.showcase.count_strategy}:${props.showcase.transport_mode}:${props.showcase.url_history_mode}`,
)

const activeTransport = computed(() => props.transport ?? props.showcase.transport_mode)

function appendShowcaseQueryParams(url: string, showcase: DemoOrdersShowcaseState): string {
    const hashIndex = url.indexOf('#')
    const base = hashIndex !== -1 ? url.slice(0, hashIndex) : url
    const hash = hashIndex !== -1 ? url.slice(hashIndex) : ''
    const queryIndex = base.indexOf('?')
    const path = queryIndex !== -1 ? base.slice(0, queryIndex) : base
    const rawQuery = queryIndex !== -1 ? base.slice(queryIndex + 1) : ''

    const params = new URLSearchParams(rawQuery)
    params.set('pagination_mode', showcase.pagination_mode)
    params.set('count_strategy', showcase.count_strategy)
    params.set('url_history_mode', showcase.url_history_mode)

    const formatted = params.toString().replace(/%5B/gi, '[').replace(/%5D/gi, ']')
    return `${path}?${formatted}${hash}`
}

const tableOptions: UseServerTableOptions<DemoOrderCells> = {
    httpClient: {
        request<TResponse = unknown>(input: TableHttpRequest) {
            if (input.method !== 'GET') {
                return defaultHttpClient.request<TResponse>(input)
            }

            return defaultHttpClient.request<TResponse>({
                ...input,
                url: appendShowcaseQueryParams(input.url, props.showcase),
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
        nextShowcase.transport_mode === props.showcase.transport_mode &&
        nextShowcase.url_history_mode === props.showcase.url_history_mode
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
            url_history_mode: nextShowcase.url_history_mode,
        },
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
</script>

<template>
    <Head title="Core Orders — Tabula Showcase" />

    <section class="space-y-6">
        <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
            <div class="space-y-1.5">
                <div class="flex flex-wrap items-center gap-2">
                    <span
                        class="inline-flex items-center rounded-md bg-indigo-50 px-2 py-0.5 font-mono text-xs font-medium text-indigo-800 ring-1 ring-inset ring-indigo-200/80"
                    >
                        M1 Core
                    </span>
                    <span class="text-xs font-medium text-slate-600">
                        Multi-sort (Shift+Click up to 3 columns) · 7 Core Filters · Portable NULLS LAST
                    </span>
                </div>
                <h1 class="text-2xl font-semibold tracking-tight text-slate-900">
                    Core Orders
                </h1>
                <p class="max-w-3xl text-sm text-slate-600">
                    Server-driven <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">&lt;DataTable&gt;</code>
                    powered by <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">OrdersTable</code>.
                    Switch pagination mode, count strategy, transport, and page history live below.
                </p>
            </div>
        </div>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.orders" />

        <section
            aria-label="Live showcase controls"
            class="rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:px-5"
        >
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div class="flex flex-wrap items-center gap-x-6 gap-y-3">
                    <div
                        v-for="group in SHOWCASE_CONTROL_GROUPS"
                        :key="group.key"
                        class="space-y-1.5"
                    >
                        <span class="block text-xs font-medium text-slate-600">
                            {{ group.label }}
                        </span>
                        <div
                            role="group"
                            :aria-label="group.ariaLabel"
                            class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-1"
                        >
                            <button
                                v-for="option in group.options"
                                :key="option.value"
                                type="button"
                                :data-showcase-group="group.key"
                                :data-showcase-value="option.value"
                                :aria-pressed="props.showcase[group.key] === option.value"
                                :disabled="isSwitchingShowcase"
                                :class="
                                    getSwitcherButtonClasses(
                                        props.showcase[group.key] === option.value,
                                    )
                                "
                                @click="updateShowcase(option.patch)"
                            >
                                {{ option.label }}
                            </button>
                        </div>
                    </div>
                </div>

                <span
                    v-if="isSwitchingShowcase"
                    role="status"
                    aria-live="polite"
                    class="inline-flex items-center gap-2 rounded-full border border-indigo-200 bg-indigo-50 px-3 py-1 text-xs font-medium text-indigo-800"
                >
                    <span
                        class="size-2 animate-pulse rounded-full bg-indigo-600"
                        aria-hidden="true"
                    />
                    Switching mode…
                </span>
            </div>

            <p
                v-if="props.showcase.pagination_mode === 'cursor'"
                class="mt-3 border-t border-slate-100 pt-2.5 text-xs text-slate-600"
            >
                Cursor pagination enforces cursor-safe sorting: relation count (<code class="font-mono text-slate-800">items_count</code>) and JSON expression (<code class="font-mono text-slate-800">is_priority</code>) sorting are automatically disabled.
            </p>
        </section>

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
    </section>
</template>

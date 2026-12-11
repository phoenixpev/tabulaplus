<script lang="ts">
export { resetPaginatedPagesShowcaseState } from '@/composables/usePaginatedHistoryShowcase'
</script>

<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import {
    DataTable,
    TablePagination,
    type PaginationMeta,
    type TableInitialPayload,
    type TableQueryState,
    type TableRow,
    type TableTransport,
    type UseServerTableReturn,
} from '@tabula'
import { defineComponent, onMounted, watch, type PropType } from 'vue'
import DemoFeatureChecklist from '@/components/DemoFeatureChecklist.vue'
import OrderStatusBadge from '@/components/OrderStatusBadge.vue'
import {
    usePaginatedHistoryShowcase,
    type HistoryTrailSource,
    type PaginatedPagesCells,
} from '@/composables/usePaginatedHistoryShowcase'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import type { DemoPaginatedPagesMode } from '@/types/demo'
import type { OrderStatus } from '@/types/orders'

defineOptions({
    layout: DemoLayout,
})

const props = defineProps<{
    paginatedPagesTable: TableInitialPayload<PaginatedPagesCells>
    showcaseMode: DemoPaginatedPagesMode
    pageNumber: number
    transport?: TableTransport<TableRow<PaginatedPagesCells>> | undefined
}>()

const DIRECT_PAGE_NUMBERS = [1, 2, 3, 4] as const

const VALID_ORDER_STATUSES = new Set<OrderStatus>([
    'pending',
    'processing',
    'completed',
    'cancelled',
])

const HISTORY_MODE_OPTIONS: ReadonlyArray<{
    value: DemoPaginatedPagesMode['url_history_mode']
    label: string
}> = [
    { value: 'push', label: 'Separate Web Pages (push)' },
    { value: 'replace', label: 'Replace URL (replace)' },
]

const TRANSPORT_MODE_OPTIONS: ReadonlyArray<{
    value: DemoPaginatedPagesMode['transport']
    label: string
}> = [
    { value: 'inertia', label: 'Inertia' },
    { value: 'tanstack-query', label: 'TanStack Query' },
]

const SOURCE_BADGE_CLASSES: Record<HistoryTrailSource, string> = {
    initial: 'bg-slate-100 text-slate-800 ring-slate-200',
    push: 'bg-indigo-50 text-indigo-800 ring-indigo-200/80',
    replace: 'bg-amber-50 text-amber-900 ring-amber-200/80',
    popstate: 'bg-emerald-50 text-emerald-900 ring-emerald-200/80',
}

const PER_TABLE_CONFIG_SNIPPET = `public function configure(TableConfig $config): void
{
    $config
        ->paginationMode(PaginationMode::Offset)
        ->paginateAsPages(true) // or ->urlHistoryMode('push')
        ->transport(TransportMode::Inertia);
}`

const GLOBAL_CONFIG_SNIPPET = `// config/tabula.php
'defaults' => [
    // ...
    'url_history_mode' => 'push',
],`

const TablePaginationObserver = defineComponent({
    name: 'TablePaginationObserver',
    props: {
        meta: {
            type: Object as PropType<PaginationMeta>,
            required: true,
        },
        queryState: {
            type: Object as PropType<TableQueryState>,
            required: true,
        },
        table: {
            type: Object as PropType<UseServerTableReturn<PaginatedPagesCells>>,
            required: true,
        },
    },
    emits: {
        ready: (_table: UseServerTableReturn<PaginatedPagesCells>) => true,
        selectionChange: (_table: UseServerTableReturn<PaginatedPagesCells>) => true,
        update: (_payload: {
            meta: PaginationMeta
            queryState: TableQueryState
            table: UseServerTableReturn<PaginatedPagesCells>
        }) => true,
    },
    setup(observerProps, { emit }) {
        onMounted(() => {
            emit('ready', observerProps.table)
        })

        watch(
            () =>
                [
                    observerProps.meta,
                    observerProps.queryState,
                    observerProps.table.rows.value,
                    observerProps.table.isPlaceholderData.value,
                ] as const,
            ([nextMeta, nextQueryState]) => {
                emit('update', {
                    meta: nextMeta,
                    queryState: nextQueryState,
                    table: observerProps.table,
                })
            },
            { immediate: true },
        )

        watch(
            () =>
                [
                    observerProps.table.rowSelection.value,
                    observerProps.table.selectedRowCache.value,
                    observerProps.table.rowPinning.value,
                    observerProps.table.pinnedRowCache.value,
                ] as const,
            () => {
                emit('selectionChange', observerProps.table)
            },
        )

        return () => null
    },
})

const {
    activePageNumber,
    activeTransport,
    copiedPageUrl,
    copyCurrentPageUrl,
    directPageHref,
    documentTitle,
    effectiveInitialPayload,
    goBackInHistory,
    goForwardInHistory,
    handleTablePaginationUpdate,
    handleTableReady,
    handleTableSelectionChange,
    historyModePillLabel,
    historyTrail,
    isSwitchingMode,
    liveUrl,
    tableInstanceKey,
    totalPages,
    transportPillLabel,
    updateShowcaseMode,
} = usePaginatedHistoryShowcase({
    paginatedPagesTable: () => props.paginatedPagesTable,
    showcaseMode: () => props.showcaseMode,
    pageNumber: () => props.pageNumber,
    transport: () => props.transport,
})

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
    <Head :title="documentTitle" />

    <section class="space-y-5">
        <header class="space-y-1">
            <h1 class="text-xl font-semibold tracking-tight text-slate-900">
                Paginated Pages &amp; History
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                Inspect <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">url_history_mode</code> (<code class="font-mono text-xs">push</code> vs <code class="font-mono text-xs">replace</code>) with instant popstate cache restoration across Inertia and TanStack Query.
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.paginatedPages" />

        <div
            aria-label="Separate-page pagination controls"
            class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-4 py-2.5 shadow-2xs"
        >
            <div class="flex flex-wrap items-center gap-3">
                <div
                    role="group"
                    aria-label="Page history mode"
                    class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-0.5"
                >
                    <button
                        v-for="option in HISTORY_MODE_OPTIONS"
                        :key="option.value"
                        type="button"
                        data-mode-group="url_history_mode"
                        :data-mode-value="option.value"
                        :aria-pressed="props.showcaseMode.url_history_mode === option.value"
                        :disabled="isSwitchingMode"
                        :class="
                            getSwitcherButtonClasses(
                                props.showcaseMode.url_history_mode === option.value,
                            )
                        "
                        @click="updateShowcaseMode({ url_history_mode: option.value })"
                    >
                        {{ option.label }}
                    </button>
                </div>

                <div
                    role="group"
                    aria-label="Transport mode"
                    class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-0.5"
                >
                    <button
                        v-for="option in TRANSPORT_MODE_OPTIONS"
                        :key="option.value"
                        type="button"
                        data-mode-group="transport"
                        :data-mode-value="option.value"
                        :aria-pressed="props.showcaseMode.transport === option.value"
                        :disabled="isSwitchingMode"
                        :class="
                            getSwitcherButtonClasses(
                                props.showcaseMode.transport === option.value,
                            )
                        "
                        @click="updateShowcaseMode({ transport: option.value })"
                    >
                        {{ option.label }}
                    </button>
                </div>

                <div class="flex flex-wrap items-center gap-1.5">
                    <span
                        data-testid="active-page-badge"
                        class="inline-flex items-center rounded-full bg-indigo-50 px-2 py-0.5 text-xs font-semibold tabular-nums text-indigo-900 ring-1 ring-inset ring-indigo-200/80"
                    >
                        Page {{ activePageNumber }} of {{ totalPages }}
                    </span>
                    <span
                        data-testid="history-mode-pill"
                        class="inline-flex items-center rounded-full px-2 py-0.5 font-mono text-[11px] font-medium ring-1 ring-inset"
                        :class="
                            props.showcaseMode.url_history_mode === 'push'
                                ? 'bg-emerald-50 text-emerald-900 ring-emerald-200/80'
                                : 'bg-amber-50 text-amber-900 ring-amber-200/80'
                        "
                    >
                        {{ historyModePillLabel }}
                    </span>
                    <span
                        data-testid="transport-mode-pill"
                        class="inline-flex items-center rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-medium text-slate-800 ring-1 ring-inset ring-slate-200"
                    >
                        {{ transportPillLabel }}
                    </span>
                </div>
            </div>

            <div class="flex flex-wrap items-center gap-1.5">
                <button
                    type="button"
                    data-testid="history-back-button"
                    class="inline-flex min-h-8 items-center justify-center rounded-md border border-slate-300 bg-white px-2.5 py-1 text-xs font-medium text-slate-700 transition-colors hover:bg-slate-50"
                    @click="goBackInHistory"
                >
                    ← Back
                </button>
                <button
                    type="button"
                    data-testid="history-forward-button"
                    class="inline-flex min-h-8 items-center justify-center rounded-md border border-slate-300 bg-white px-2.5 py-1 text-xs font-medium text-slate-700 transition-colors hover:bg-slate-50"
                    @click="goForwardInHistory"
                >
                    Forward →
                </button>
                <button
                    type="button"
                    data-testid="copy-page-url-button"
                    class="inline-flex min-h-8 items-center justify-center rounded-md border border-indigo-200 bg-indigo-50 px-2.5 py-1 text-xs font-semibold text-indigo-800 transition-colors hover:bg-indigo-100"
                    @click="copyCurrentPageUrl"
                >
                    {{ copiedPageUrl ? 'Copied' : 'Copy Page URL' }}
                </button>
            </div>
        </div>

        <DataTable
            :key="tableInstanceKey"
            :initial="effectiveInitialPayload"
            :transport="activeTransport"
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

            <template #pagination="{ meta, table }">
                <TablePaginationObserver
                    :meta="meta"
                    :query-state="table.queryState.value"
                    :table="table"
                    @ready="handleTableReady"
                    @selection-change="handleTableSelectionChange"
                    @update="handleTablePaginationUpdate"
                />
                <TablePagination
                    :meta="meta"
                    :per-page="table.queryState.value.per_page"
                    :schema="table.schema.value"
                    :is-loading-more="table.isLoadingMore.value"
                    :date-paginated="table.isDatePaginated.value"
                    :query-state="table.queryState.value"
                    @first-page="table.firstPage()"
                    @previous-page="table.previousPage()"
                    @next-page="table.nextPage()"
                    @load-more="table.loadMore()"
                    @last-page="table.lastPage()"
                    @update:per-page="table.setPerPage($event)"
                    @previous-date-window="table.previousDateWindow()"
                    @next-date-window="table.nextDateWindow()"
                    @today-date-window="table.goToTodayDateWindow()"
                    @update:date-period="table.setDatePeriod($event)"
                />
            </template>
        </DataTable>

        <details class="rounded-xl border border-slate-200 bg-white shadow-xs">
            <summary class="cursor-pointer select-none px-4 py-3 text-sm font-semibold text-slate-900 hover:bg-slate-50/80 sm:px-5">
                Browser History Trail, Direct Links &amp; Config Snippets
            </summary>

            <div class="space-y-4 border-t border-slate-200 p-4 sm:p-5">
                <div
                    class="flex flex-col gap-3 rounded-lg border border-slate-200 bg-slate-50/80 p-3 sm:flex-row sm:items-center sm:justify-between"
                >
                    <div class="min-w-0 space-y-0.5">
                        <span class="block text-[11px] font-medium uppercase tracking-wide text-slate-600">
                            Live Paginated URL
                        </span>
                        <code
                            data-testid="live-page-url"
                            class="block truncate font-mono text-xs font-semibold text-slate-900"
                        >
                            {{ liveUrl }}
                        </code>
                    </div>

                    <nav
                        aria-label="Direct standalone page links"
                        class="flex flex-wrap items-center gap-1.5"
                    >
                        <span class="mr-1 text-xs font-medium text-slate-600">
                            Direct links:
                        </span>
                        <a
                            v-for="page in DIRECT_PAGE_NUMBERS"
                            :key="page"
                            :href="directPageHref(page)"
                            :aria-current="activePageNumber === page ? 'page' : undefined"
                            class="inline-flex min-h-8 items-center justify-center rounded-md border px-2.5 py-1 text-xs font-medium transition-colors"
                            :class="
                                activePageNumber === page
                                    ? 'border-indigo-600 bg-indigo-600 text-white shadow-2xs'
                                    : 'border-slate-300 bg-white text-slate-700 hover:bg-slate-100 hover:text-slate-950'
                            "
                        >
                            Page {{ page }}
                        </a>
                    </nav>
                </div>

                <div class="space-y-2">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-700">
                            Visited History Trail
                        </h3>
                        <span class="text-xs text-slate-600">
                            Pinned and selected rows persist across pagination and popstate navigation.
                        </span>
                    </div>

                    <ol
                        data-testid="visited-history-trail"
                        class="flex flex-wrap items-center gap-2"
                    >
                        <li
                            v-for="entry in historyTrail"
                            :key="entry.id"
                            :data-history-source="entry.source"
                            :data-history-page="entry.page"
                            class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-slate-50 px-2.5 py-1 text-xs"
                        >
                            <span class="font-semibold tabular-nums text-slate-900">
                                Page {{ entry.page }}
                            </span>
                            <code class="font-mono text-[11px] text-slate-700">
                                {{ entry.url }}
                            </code>
                            <span
                                class="rounded-full px-1.5 py-0.5 font-mono text-[10px] font-medium ring-1 ring-inset"
                                :class="SOURCE_BADGE_CLASSES[entry.source]"
                            >
                                {{ entry.source }}
                            </span>
                        </li>
                    </ol>
                </div>

                <section
                    aria-label="Configuration snippets for separate pages per pagination"
                    data-testid="paginated-pages-config-card"
                    class="grid grid-cols-1 gap-4 border-t border-slate-200 pt-4 lg:grid-cols-2"
                >
                    <div class="space-y-1.5">
                        <div class="flex items-center justify-between text-xs">
                            <span class="font-medium text-slate-800">Per-table configuration</span>
                            <span class="font-mono text-[11px] text-slate-500">AbstractTable::configure()</span>
                        </div>
                        <pre class="overflow-x-auto rounded-lg border border-slate-200 bg-slate-950 p-3.5 font-mono text-xs leading-relaxed text-slate-100"><code>{{ PER_TABLE_CONFIG_SNIPPET }}</code></pre>
                    </div>

                    <div class="space-y-1.5">
                        <div class="flex items-center justify-between text-xs">
                            <span class="font-medium text-slate-800">Global default configuration</span>
                            <span class="font-mono text-[11px] text-slate-500">config/tabula.php</span>
                        </div>
                        <pre class="overflow-x-auto rounded-lg border border-slate-200 bg-slate-950 p-3.5 font-mono text-xs leading-relaxed text-slate-100"><code>{{ GLOBAL_CONFIG_SNIPPET }}</code></pre>
                    </div>
                </section>
            </div>
        </details>
    </section>
</template>

<script setup lang="ts">
import { computed, shallowRef } from 'vue'
import {
    BadgeCell,
    MoneyCell,
    StatusDotCell,
    TableErrorBanner,
    TableFilterChips,
    TableFilters,
    TableGrid,
    TablePagination,
    TableSkeleton,
    TableToolbar,
    createDefaultHttpClient,
    provideTabulaCellEnv,
    useServerTable,
    useTabulaContext,
    type ColumnSchema,
    type ComponentInteractionResponse,
    type FilterOption,
    type FilterValue,
    type SemanticTone,
    type TableHttpClient,
    type TableHttpRequest,
    type TableHttpResponse,
    type TableInitialPayload,
    type TableRow,
    type TableSchema,
    type TableTransport,
    type TransportConnection,
    type TransportContext,
    type TransportMode,
    type UseServerTableOptions,
} from '@tabula'
import type { TabulaCellRecord } from '@/types/demo'
import type { ThemingShowcaseTableCells } from '@/types/tabula'

type ThemingCells = TabulaCellRecord<ThemingShowcaseTableCells>

const DEFAULT_STATUS_PILLS: readonly FilterOption[] = [
    { value: 'pending', label: 'Pending' },
    { value: 'processing', label: 'Processing' },
    { value: 'completed', label: 'Completed' },
    { value: 'cancelled', label: 'Cancelled' },
]

const STATUS_BADGE_COLORS: Record<string, SemanticTone> = {
    pending: 'warning',
    processing: 'info',
    completed: 'success',
    cancelled: 'danger',
}

const props = defineProps<{
    initial: TableInitialPayload<ThemingCells>
    transport?: TableTransport<TableRow<ThemingCells>> | TransportMode | undefined
}>()

const plugin = useTabulaContext()

function isPayloadWithSchema(
    value: unknown,
): value is { schema: TableSchema; [key: string]: unknown } {
    return (
        value !== null &&
        typeof value === 'object' &&
        'schema' in value &&
        value.schema !== null &&
        typeof value.schema === 'object'
    )
}

function withPreservedSchema(schema: TableSchema): TableSchema {
    return {
        ...schema,
        name: props.initial.schema.name,
        url_param_prefix: props.initial.schema.url_param_prefix,
    }
}

const baseHttpClient = plugin.httpClient ?? createDefaultHttpClient()
const composedHttpClient: TableHttpClient = {
    async request<TResponse = unknown>(
        input: TableHttpRequest,
    ): Promise<TableHttpResponse<TResponse>> {
        const response = await baseHttpClient.request<TResponse>(input)
        if (input.method !== 'GET' || !isPayloadWithSchema(response.data)) {
            return response
        }

        const normalized = {
            ...response.data,
            schema: withPreservedSchema(response.data.schema),
        }

        return {
            ...response,
            data: normalized as unknown as TResponse,
        }
    },
}

function wrapTransportSchemaIdentity(
    transport: TableTransport<TableRow<ThemingCells>>,
): TableTransport<TableRow<ThemingCells>> {
    return {
        ...transport,
        connect<TBoundRow extends TableRow = TableRow<ThemingCells>>(
            context: TransportContext<TBoundRow>,
        ): TransportConnection<TBoundRow> {
            return transport.connect({
                ...context,
                onPayload: context.onPayload
                    ? (payload) => {
                          context.onPayload?.(
                              payload.schema !== null
                                  ? { ...payload, schema: withPreservedSchema(payload.schema) }
                                  : payload,
                          )
                      }
                    : undefined,
            })
        },
    }
}

const serverTableOptions: UseServerTableOptions<ThemingCells> =
    props.transport === undefined
        ? { httpClient: composedHttpClient }
        : typeof props.transport === 'string'
          ? { transport: props.transport, httpClient: composedHttpClient }
          : { transport: wrapTransportSchemaIdentity(props.transport), httpClient: composedHttpClient }

const tableState = useServerTable<ThemingCells>(() => props.initial, serverTableOptions)

provideTabulaCellEnv({
    searchTerm: computed(() => tableState.queryState.value.search),
    highlightSearch: computed(() => tableState.schema.value.capabilities.highlight_search),
    locale: computed(() => tableState.schema.value.locale),
    timezone: computed(() => tableState.schema.value.timezone),
    precognitionEnabled: computed(() => tableState.schema.value.capabilities.precognition),
    formatters: plugin.formatters,
    icons: plugin.icons,
    validateCellInteraction: tableState.validateCellInteraction,
    isBatchEditMode: tableState.isBatchEditMode,
    dirtyCells: tableState.dirtyCells,
    stageCellChange: tableState.stageCellChange,
})

const isFilterDrawerOpen = shallowRef(true)

const statusPillOptions = computed<readonly FilterOption[]>(() => {
    const configured = tableState.schema.value.filters.find((f) => f.key === 'status')?.options
    return configured && configured.length > 0 ? configured : DEFAULT_STATUS_PILLS
})

const activeStatusFilter = computed<string | null>(() => {
    const val = tableState.queryState.value.filters['status']
    return typeof val === 'string' && val !== '' ? val : null
})

const activeFilterCount = computed(
    () => tableState.activeFilterChips.value.filter((chip) => chip.type === 'filter').length,
)

const pageRevenueCents = computed(() =>
    tableState.rows.value.reduce((sum, row) => {
        const amount = row.cells.amount_cents
        return typeof amount === 'number' && Number.isFinite(amount) ? sum + amount : sum
    }, 0),
)

const fallbackRow = computed<TableRow<ThemingCells>>(
    () =>
        tableState.rows.value[0] ?? {
            _key: 'summary-placeholder',
            cells: {
                order_number: null,
                customer_name: null,
                status: null,
                category: null,
                amount_cents: 0,
                items_count: 0,
                is_priority: false,
                ordered_at: null,
            },
            meta: { currency: 'USD' },
        },
)

function resolveColumnOrFallback(key: string): ColumnSchema {
    return (
        tableState.schema.value.columns.find((col) => col.key === key) ?? {
            key,
            label: key,
            description: null,
            unit: null,
            dynamic: false,
            align: 'left',
            sortable: false,
            nulls: null,
            searchable: false,
            toggleable: false,
            hidden_by_default: false,
            pinnable: false,
            default_pin: null,
            width: null,
            min_width: null,
            component: { name: 'tabula:text', props: {}, interactions: [] },
            meta: {},
        }
    )
}

const statusColumn = computed(() => resolveColumnOrFallback('status'))
const amountColumn = computed(() => resolveColumnOrFallback('amount_cents'))
const categoryColumn = computed(() => resolveColumnOrFallback('category'))

const kpiStatusBadgeProps = computed(() => ({
    colors: { ...STATUS_BADGE_COLORS, all: 'neutral' as SemanticTone },
    labels: {
        all: 'All Statuses',
        ...Object.fromEntries(statusPillOptions.value.map((opt) => [opt.value, opt.label])),
    },
    default_tone: 'neutral' as SemanticTone,
}))

const kpiSyncDotProps = computed(() => ({
    colors: { synced: 'success', syncing: 'info' },
    labels: { synced: 'Synced', syncing: 'Fetching…' },
    pulse: tableState.isFetching.value,
}))

const kpiMoneyProps = computed(() => ({
    currency: 'USD',
    in_cents: true,
}))

const formattedInspectorState = computed(() =>
    JSON.stringify(
        {
            page: tableState.queryState.value.page,
            per_page: tableState.queryState.value.per_page,
            search: tableState.queryState.value.search,
            sort: tableState.queryState.value.sort,
            filters: tableState.queryState.value.filters,
        },
        null,
        2,
    ),
)

async function noopInvoke(): Promise<ComponentInteractionResponse<ThemingCells>> {
    return { ok: true, status: 'success', refresh: 'none', meta: {} }
}

function selectStatusPill(status: string | null): void {
    const next = status !== null && activeStatusFilter.value === status ? null : status
    tableState.setFilter('status', next)
}

function onFilterUpdate(key: string, value: FilterValue): void {
    tableState.setFilter(key, value)
}
</script>

<template>
    <div
        data-testid="composed-table-shell"
        :data-tabula-table="tableState.schema.value.name"
        class="overflow-hidden rounded-xl border border-slate-200 bg-tabula-surface text-tabula-text shadow-sm"
    >
        <!-- Custom Branded KPI & Quick-Status Header -->
        <div class="space-y-4 border-b border-tabula-border bg-gradient-to-r from-slate-900 via-slate-900 to-indigo-950 px-4 py-4 text-white sm:px-5">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div class="space-y-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="rounded bg-indigo-500/25 px-2 py-0.5 font-mono text-[11px] font-semibold text-indigo-200 ring-1 ring-inset ring-indigo-400/30">
                            useServerTable() + @tabula Primitives
                        </span>
                        <span class="font-mono text-[11px] text-slate-300">
                            prefix: {{ tableState.schema.value.url_param_prefix ?? 'none' }}
                        </span>
                    </div>
                    <h3 class="text-base font-semibold tracking-tight text-white">
                        Custom Order Operations Console
                    </h3>
                    <p class="text-xs text-slate-300">
                        Assembled from exported <code class="font-mono text-indigo-200">TableToolbar</code>, <code class="font-mono text-indigo-200">TableFilters</code>, <code class="font-mono text-indigo-200">TableFilterChips</code>, <code class="font-mono text-indigo-200">TableGrid</code>, <code class="font-mono text-indigo-200">TablePagination</code>, and built-in cells.
                    </p>
                </div>

                <div
                    class="grid grid-cols-2 gap-2.5 sm:grid-cols-4"
                    style="--color-tabula-text: #ffffff; --color-tabula-muted: #cbd5e1"
                >
                    <div class="rounded-lg border border-white/10 bg-white/5 px-3 py-2">
                        <span class="block text-[10px] font-medium uppercase tracking-wide text-slate-300">
                            Total Matching
                        </span>
                        <strong
                            data-testid="composed-kpi-total"
                            class="font-mono text-sm font-semibold tabular-nums text-white"
                        >
                            {{ tableState.meta.value.total ?? tableState.rows.value.length }}
                        </strong>
                    </div>

                    <div
                        data-testid="composed-kpi-revenue"
                        class="rounded-lg border border-white/10 bg-white/5 px-3 py-2"
                    >
                        <span class="block text-[10px] font-medium uppercase tracking-wide text-slate-300">
                            Page Volume
                        </span>
                        <MoneyCell
                            :value="pageRevenueCents"
                            :row="fallbackRow"
                            :column="amountColumn"
                            :component-props="kpiMoneyProps"
                            :allowed-interactions="[]"
                            :is-busy="false"
                            :error="null"
                            :invoke="noopInvoke"
                        />
                    </div>

                    <div
                        data-testid="composed-kpi-status"
                        class="rounded-lg border border-white/10 bg-white/5 px-3 py-2"
                    >
                        <span class="mb-0.5 block text-[10px] font-medium uppercase tracking-wide text-slate-300">
                            Status Scope
                        </span>
                        <BadgeCell
                            :value="activeStatusFilter ?? 'all'"
                            :row="fallbackRow"
                            :column="statusColumn"
                            :component-props="kpiStatusBadgeProps"
                            :allowed-interactions="[]"
                            :is-busy="false"
                            :error="null"
                            :invoke="noopInvoke"
                        />
                    </div>

                    <div
                        data-testid="composed-kpi-sync"
                        class="rounded-lg border border-white/10 bg-white/5 px-3 py-2"
                    >
                        <span class="mb-0.5 block text-[10px] font-medium uppercase tracking-wide text-slate-300">
                            Query Status
                        </span>
                        <StatusDotCell
                            :value="tableState.isFetching.value ? 'syncing' : 'synced'"
                            :row="fallbackRow"
                            :column="categoryColumn"
                            :component-props="kpiSyncDotProps"
                            :allowed-interactions="[]"
                            :is-busy="false"
                            :error="null"
                            :invoke="noopInvoke"
                        />
                    </div>
                </div>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-3 border-t border-white/10 pt-3">
                <div
                    role="group"
                    aria-label="Quick status filter pills"
                    class="flex flex-wrap items-center gap-1.5"
                >
                    <button
                        type="button"
                        data-composed-status-pill="all"
                        :aria-pressed="activeStatusFilter === null"
                        class="inline-flex min-h-7 items-center rounded-full border px-3 py-0.5 text-xs font-medium transition-colors"
                        :class="
                            activeStatusFilter === null
                                ? 'border-indigo-400 bg-indigo-500 text-white'
                                : 'border-white/15 bg-white/5 text-slate-200 hover:bg-white/10'
                        "
                        @click="selectStatusPill(null)"
                    >
                        All
                    </button>
                    <button
                        v-for="pill in statusPillOptions"
                        :key="pill.value"
                        type="button"
                        :data-composed-status-pill="pill.value"
                        :aria-pressed="activeStatusFilter === pill.value"
                        class="inline-flex min-h-7 items-center rounded-full border px-3 py-0.5 text-xs font-medium transition-colors"
                        :class="
                            activeStatusFilter === pill.value
                                ? 'border-indigo-400 bg-indigo-500 text-white'
                                : 'border-white/15 bg-white/5 text-slate-200 hover:bg-white/10'
                        "
                        @click="selectStatusPill(pill.value)"
                    >
                        {{ pill.label }}
                    </button>
                </div>

                <span class="font-mono text-[11px] text-slate-300">
                    Showing {{ tableState.rows.value.length }} rows on page {{ tableState.meta.value.current_page ?? 1 }}
                </span>
            </div>
        </div>

        <TableToolbar :table="tableState">
            <template #filters />
            <template #toolbar-actions>
                <button
                    type="button"
                    data-testid="composed-toggle-filters-btn"
                    :aria-expanded="isFilterDrawerOpen"
                    aria-controls="composed-filter-drawer"
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text shadow-2xs transition-colors hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="isFilterDrawerOpen = !isFilterDrawerOpen"
                >
                    <span>{{ isFilterDrawerOpen ? 'Hide Filter Drawer' : 'Show Filter Drawer' }}</span>
                    <span
                        v-if="activeFilterCount > 0"
                        class="inline-flex h-4 min-w-4 items-center justify-center rounded-full bg-tabula-accent/15 px-1 text-[10px] font-bold text-tabula-accent"
                    >
                        {{ activeFilterCount }}
                    </span>
                </button>
            </template>
        </TableToolbar>

        <TableFilterChips
            :chips="tableState.activeFilterChips.value"
            :schema="tableState.schema.value"
            @clear-all="tableState.clearAllFilters()"
        />

        <TableErrorBanner
            v-if="tableState.isError.value && tableState.error.value !== null"
            :error="tableState.error.value"
            :schema="tableState.schema.value"
            @retry="tableState.retry()"
        />

        <div class="flex flex-col lg:flex-row">
            <aside
                v-if="isFilterDrawerOpen && tableState.schema.value.filters.length > 0"
                id="composed-filter-drawer"
                data-testid="composed-filter-drawer"
                aria-label="Composed table filter drawer"
                class="w-full shrink-0 border-b border-tabula-border bg-tabula-surface-subtle/60 p-4 lg:w-64 lg:border-b-0 lg:border-e"
            >
                <div class="mb-3 flex items-center justify-between gap-2">
                    <h4 class="text-xs font-semibold uppercase tracking-wide text-tabula-muted">
                        Filter Sidebar
                    </h4>
                    <button
                        v-if="tableState.hasActiveFilters.value"
                        type="button"
                        class="text-xs font-medium text-tabula-accent hover:underline"
                        @click="tableState.clearAllFilters()"
                    >
                        Reset
                    </button>
                </div>

                <TableFilters
                    :filters="tableState.schema.value.filters"
                    :values="tableState.queryState.value.filters"
                    :schema="tableState.schema.value"
                    :fetch-options="tableState.fetchFilterOptions"
                    :options-cache="tableState.filterOptionsCache.value"
                    :loading-options="tableState.loadingFilterOptions.value"
                    :options-has-more="tableState.filterOptionsHasMore.value"
                    :options-error="tableState.filterOptionsError.value"
                    @update:filter="onFilterUpdate"
                />
            </aside>

            <div class="min-w-0 flex-1">
                <TableSkeleton
                    v-if="tableState.isFetching.value && tableState.rows.value.length === 0"
                    :rows="4"
                    :columns="6"
                />
                <TableGrid
                    v-else
                    :table="tableState"
                />
            </div>
        </div>

        <TablePagination
            :meta="tableState.meta.value"
            :per-page="tableState.queryState.value.per_page"
            :schema="tableState.schema.value"
            :is-loading-more="tableState.isLoadingMore.value"
            :date-paginated="tableState.isDatePaginated.value"
            :query-state="tableState.queryState.value"
            @first-page="tableState.firstPage()"
            @previous-page="tableState.previousPage()"
            @next-page="tableState.nextPage()"
            @load-more="tableState.loadMore()"
            @last-page="tableState.lastPage()"
            @update:per-page="tableState.setPerPage($event)"
        />

        <!-- Live Headless State Inspector Footer -->
        <footer
            data-testid="composed-state-inspector"
            class="border-t border-tabula-border bg-slate-950 px-4 py-3.5 text-xs text-slate-200 sm:px-5"
        >
            <div class="flex flex-wrap items-center justify-between gap-2 pb-2">
                <span class="font-mono text-[11px] font-semibold text-indigo-300">
                    Live useServerTable() State Inspector
                </span>
                <div class="flex flex-wrap items-center gap-3 font-mono text-[11px]">
                    <span>
                        meta.total: <strong class="text-white">{{ tableState.meta.value.total ?? 'null' }}</strong>
                    </span>
                    <span>
                        isFetching: <strong class="text-white">{{ tableState.isFetching.value }}</strong>
                    </span>
                    <span>
                        rows.length: <strong class="text-white">{{ tableState.rows.value.length }}</strong>
                    </span>
                </div>
            </div>
            <pre class="overflow-x-auto rounded-lg border border-slate-800 bg-slate-900/90 p-3 font-mono text-[11px] leading-relaxed text-slate-200"><code>{{ formattedInspectorState }}</code></pre>
        </footer>
    </div>
</template>

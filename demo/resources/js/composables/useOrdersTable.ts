import { computed, h, onScopeDispose, readonly, shallowRef, toValue, watch, type MaybeRefOrGetter } from 'vue'
import { keepPreviousData, useQuery, useQueryClient } from '@tanstack/vue-query'
import {
    columnFilteringFeature,
    createColumnHelper,
    functionalUpdate,
    globalFilteringFeature,
    rowPaginationFeature,
    rowSortingFeature,
    tableFeatures,
    useTable,
    type ColumnFiltersState,
    type PaginationState,
    type SortingState,
} from '@tanstack/vue-table'
import { buildBrowserOrdersSearchParams, fetchOrders, ordersQueryKey } from '@/api/orders'
import OrderStatusBadge from '@/components/OrderStatusBadge.vue'
import type {
    AllowedPerPage,
    OrderCategory,
    OrderRecord,
    OrderSortColumn,
    OrdersPaginationMeta,
    OrdersQueryResponse,
    OrdersQueryState,
    OrderStatus,
    SortDirection,
} from '@/types/orders'
import {
    formatCurrencyCents,
    formatInteger,
    formatOrderCategory,
    formatOrderDate,
    formatOrderDateTime,
} from '@/utils/formatters'

export const SEARCH_DEBOUNCE_MS = 250

const ALLOWED_SORT_COLUMNS = new Set<string>([
    'order_number',
    'customer_name',
    'category',
    'status',
    'items_count',
    'amount_cents',
    'ordered_at',
])

const ALLOWED_STATUSES = new Set<string>(['pending', 'processing', 'completed', 'cancelled'])
const ALLOWED_CATEGORIES = new Set<string>(['electronics', 'software', 'furniture', 'services'])

function isOrderSortColumn(value: string): value is OrderSortColumn {
    return ALLOWED_SORT_COLUMNS.has(value)
}

function isOrderStatus(value: unknown): value is OrderStatus {
    return typeof value === 'string' && ALLOWED_STATUSES.has(value)
}

function isOrderCategory(value: unknown): value is OrderCategory {
    return typeof value === 'string' && ALLOWED_CATEGORIES.has(value)
}

function normalizePerPage(value: number): AllowedPerPage {
    if (value === 25 || value === 50) {
        return value
    }

    return 10
}

function syncBrowserUrl(query: OrdersQueryState): void {
    if (typeof window === 'undefined') {
        return
    }

    const params = buildBrowserOrdersSearchParams(query)
    const searchString = params.toString()
    const nextUrl = `${window.location.pathname}${searchString ? `?${searchString}` : ''}${window.location.hash}`
    const currentUrl = `${window.location.pathname}${window.location.search}${window.location.hash}`

    if (nextUrl !== currentUrl) {
        window.history.replaceState(window.history.state, '', nextUrl)
    }
}

export const ordersTableFeatures = tableFeatures({
    rowPaginationFeature,
    rowSortingFeature,
    columnFilteringFeature,
    globalFilteringFeature,
    columnMeta: {} as {
        align?: 'left' | 'right'
    },
})

const columnHelper = createColumnHelper<typeof ordersTableFeatures, OrderRecord>()

const orderColumns = columnHelper.columns([
    columnHelper.accessor('order_number', {
        header: 'Order #',
        sortDescFirst: false,
        enableColumnFilter: false,
        cell: (info) =>
            h('span', { class: 'font-mono text-xs font-medium text-slate-900' }, info.getValue()),
    }),
    columnHelper.accessor('customer_name', {
        header: 'Customer',
        sortDescFirst: false,
        enableColumnFilter: false,
        cell: (info) =>
            h('div', { class: 'min-w-0' }, [
                h('div', { class: 'truncate font-medium text-slate-900' }, info.getValue()),
                h(
                    'div',
                    { class: 'truncate text-xs text-slate-600' },
                    info.row.original.customer_email,
                ),
            ]),
    }),
    columnHelper.accessor('category', {
        header: 'Category',
        sortDescFirst: false,
        filterFn: () => true,
        cell: (info) =>
            h('span', { class: 'text-slate-700' }, formatOrderCategory(info.getValue())),
    }),
    columnHelper.accessor('status', {
        header: 'Status',
        sortDescFirst: false,
        filterFn: () => true,
        cell: (info) => h(OrderStatusBadge, { status: info.getValue() }),
    }),
    columnHelper.accessor('items_count', {
        header: 'Items',
        sortDescFirst: false,
        enableColumnFilter: false,
        meta: { align: 'right' },
        cell: (info) =>
            h(
                'span',
                { class: 'font-mono text-xs tabular-nums text-slate-700' },
                formatInteger(info.getValue()),
            ),
    }),
    columnHelper.accessor('amount_cents', {
        header: 'Amount',
        sortDescFirst: false,
        enableColumnFilter: false,
        meta: { align: 'right' },
        cell: (info) =>
            h(
                'span',
                { class: 'font-mono text-sm font-medium tabular-nums text-slate-900' },
                formatCurrencyCents(info.getValue()),
            ),
    }),
    columnHelper.accessor('ordered_at', {
        header: 'Ordered',
        sortDescFirst: false,
        enableColumnFilter: false,
        meta: { align: 'right' },
        cell: (info) =>
            h(
                'time',
                {
                    datetime: info.getValue(),
                    title: formatOrderDateTime(info.getValue()),
                    class: 'whitespace-nowrap text-xs tabular-nums text-slate-600',
                },
                formatOrderDate(info.getValue()),
            ),
    }),
])

/**
 * Coordinates server-backed orders state with TanStack Query v5 and TanStack Table v9.
 */
export function useOrdersTable(initialDataSource: MaybeRefOrGetter<OrdersQueryResponse>) {
    const queryClient = useQueryClient()
    const initialSnapshot = toValue(initialDataSource)

    // Seed only the exact initial Inertia key so subsequent filters/pages fetch from `/api/orders`.
    queryClient.setQueryData(ordersQueryKey(initialSnapshot.query), initialSnapshot)

    const queryState = shallowRef<OrdersQueryState>({ ...initialSnapshot.query })
    const searchInput = shallowRef<string>(initialSnapshot.query.search)

    let searchTimer: ReturnType<typeof setTimeout> | undefined

    function clearPendingSearchTimer(): void {
        if (searchTimer !== undefined) {
            clearTimeout(searchTimer)
            searchTimer = undefined
        }
    }

    onScopeDispose(clearPendingSearchTimer)

    watch(
        () => toValue(initialDataSource),
        (nextInitial) => {
            clearPendingSearchTimer()
            queryClient.setQueryData(ordersQueryKey(nextInitial.query), nextInitial)
            queryState.value = { ...nextInitial.query }
            searchInput.value = nextInitial.query.search
        },
    )

    function updateQueryState(patch: Partial<OrdersQueryState>): void {
        const next: OrdersQueryState = {
            ...queryState.value,
            ...patch,
        }

        if (
            next.page === queryState.value.page &&
            next.per_page === queryState.value.per_page &&
            next.sort === queryState.value.sort &&
            next.direction === queryState.value.direction &&
            next.search === queryState.value.search &&
            next.status === queryState.value.status &&
            next.category === queryState.value.category
        ) {
            return
        }

        queryState.value = next
        syncBrowserUrl(next)
    }

    const query = useQuery({
        queryKey: computed(() => ordersQueryKey(queryState.value)),
        queryFn: ({ signal }) => fetchOrders(queryState.value, signal),
        placeholderData: keepPreviousData,
        staleTime: 30_000,
    })

    const currentResponse = computed<OrdersQueryResponse>(
        () => query.data.value ?? toValue(initialDataSource),
    )

    const rows = computed<ReadonlyArray<OrderRecord>>(() => currentResponse.value.data)
    const meta = computed<OrdersPaginationMeta>(() => currentResponse.value.meta)
    const rowCount = computed<number>(() => meta.value.total)
    const pageCount = computed<number>(() => Math.max(1, meta.value.last_page))

    const paginationState = computed<PaginationState>(() => ({
        pageIndex: Math.max(0, queryState.value.page - 1),
        pageSize: queryState.value.per_page,
    }))

    const sortingState = computed<SortingState>(() => [
        {
            id: queryState.value.sort,
            desc: queryState.value.direction === 'desc',
        },
    ])

    const columnFiltersState = computed<ColumnFiltersState>(() => {
        const filters: ColumnFiltersState = []

        if (queryState.value.status !== '') {
            filters.push({ id: 'status', value: queryState.value.status })
        }

        if (queryState.value.category !== '') {
            filters.push({ id: 'category', value: queryState.value.category })
        }

        return filters
    })

    function setSearch(value: string): void {
        searchInput.value = value
        clearPendingSearchTimer()

        searchTimer = setTimeout(() => {
            searchTimer = undefined
            const normalizedSearch = value.trim()

            if (normalizedSearch !== queryState.value.search) {
                updateQueryState({
                    search: normalizedSearch,
                    page: 1,
                })
            }
        }, SEARCH_DEBOUNCE_MS)
    }

    const table = useTable({
        features: ordersTableFeatures,
        columns: orderColumns,
        data: rows,
        getRowId: (row: OrderRecord) => String(row.id),
        manualPagination: true,
        manualSorting: true,
        manualFiltering: true,
        enableMultiSort: false,
        enableSortingRemoval: false,
        sortDescFirst: false,
        rowCount,
        pageCount,
        state: {
            get pagination() {
                return paginationState.value
            },
            get sorting() {
                return sortingState.value
            },
            get columnFilters() {
                return columnFiltersState.value
            },
            get globalFilter() {
                return queryState.value.search
            },
        },
        onPaginationChange: (updater) => {
            const next = functionalUpdate(updater, paginationState.value)
            const nextPerPage = normalizePerPage(next.pageSize)
            const perPageChanged = nextPerPage !== queryState.value.per_page

            updateQueryState({
                page: perPageChanged ? 1 : Math.max(1, next.pageIndex + 1),
                per_page: nextPerPage,
            })
        },
        onSortingChange: (updater) => {
            const next = functionalUpdate(updater, sortingState.value)
            const primary = next[0]

            if (!primary) {
                return
            }

            const nextSort: OrderSortColumn = isOrderSortColumn(primary.id)
                ? primary.id
                : 'ordered_at'
            const nextDirection: SortDirection = primary.desc ? 'desc' : 'asc'

            updateQueryState({
                sort: nextSort,
                direction: nextDirection,
                page: 1,
            })
        },
        onColumnFiltersChange: (updater) => {
            const next = functionalUpdate(updater, columnFiltersState.value)
            const statusFilter = next.find((filter) => filter.id === 'status')
            const categoryFilter = next.find((filter) => filter.id === 'category')

            const nextStatus: OrderStatus | '' = isOrderStatus(statusFilter?.value)
                ? statusFilter.value
                : ''
            const nextCategory: OrderCategory | '' = isOrderCategory(categoryFilter?.value)
                ? categoryFilter.value
                : ''

            updateQueryState({
                status: nextStatus,
                category: nextCategory,
                page: 1,
            })
        },
        onGlobalFilterChange: (updater) => {
            const next = functionalUpdate(updater, searchInput.value)
            setSearch(typeof next === 'string' ? next : '')
        },
    })

    function setStatusFilter(status: OrderStatus | ''): void {
        table.getColumn('status')?.setFilterValue(status || undefined)
    }

    function setCategoryFilter(category: OrderCategory | ''): void {
        table.getColumn('category')?.setFilterValue(category || undefined)
    }

    function setPerPage(perPage: AllowedPerPage): void {
        table.setPageSize(normalizePerPage(perPage))
    }

    function clearFilters(): void {
        clearPendingSearchTimer()
        searchInput.value = ''
        updateQueryState({
            page: 1,
            search: '',
            status: '',
            category: '',
        })
    }

    const hasActiveFilters = computed<boolean>(
        () =>
            searchInput.value.trim() !== '' ||
            queryState.value.search !== '' ||
            queryState.value.status !== '' ||
            queryState.value.category !== '',
    )

    const error = computed<Error | null>(() => {
        const err = query.error.value
        if (!err) {
            return null
        }

        return err instanceof Error ? err : new Error(String(err))
    })

    function retry(): void {
        void query.refetch()
    }

    return {
        table,
        meta,
        queryState: readonly(queryState),
        searchInput: readonly(searchInput),
        hasActiveFilters,
        isFetching: query.isFetching,
        isPlaceholderData: query.isPlaceholderData,
        isError: query.isError,
        error,
        setSearch,
        setStatusFilter,
        setCategoryFilter,
        setPerPage,
        clearFilters,
        retry,
    }
}

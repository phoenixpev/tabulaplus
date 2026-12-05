import {
    computed,
    onScopeDispose,
    shallowRef,
    toValue,
    watch,
    type Component,
    type MaybeRefOrGetter,
} from 'vue'
import {
    columnFilteringFeature,
    columnOrderingFeature,
    columnPinningFeature,
    columnResizingFeature,
    columnSizingFeature,
    columnVisibilityFeature,
    createColumnHelper,
    functionalUpdate,
    globalFilteringFeature,
    rowExpandingFeature,
    rowPaginationFeature,
    rowPinningFeature,
    rowSelectionFeature,
    rowSortingFeature,
    tableFeatures,
    useTable,
    type ColumnDef,
    type ColumnFiltersState,
    type ColumnOrderState,
    type ColumnPinningState,
    type ColumnResizeDirection,
    type ColumnSizingState,
    type ColumnVisibilityState,
    type ExpandedState,
    type PaginationState,
    type RowPinningState,
    type RowSelectionState,
    type SortingState,
} from '@tanstack/vue-table'
import { formatDate, formatNumber, translate } from '../formatters'
import { useTabulaContext } from '../plugin'
import { resolveRegisteredCellComponent } from '../registry/componentRegistry'
import { createDefaultHttpClient } from '../transports/httpClient'
import { resolveTransport } from '../transports/resolveTransport'
import { generateIdempotencyKey, TableHttpError } from '../transports/types'
import type {
    InvokeInteractionOptions,
    ServerTableColumnMeta,
    ServerTableFeatures,
    UseServerTableOptions,
    UseServerTableReturn,
} from '../types/components'
import type {
    ColumnSchema,
    FilterSchema,
    PinPosition,
    TableDensity,
    TableSchema,
} from '../types/schema'
import type {
    ActiveFilterChip,
    FilterValue,
    SortClause,
    TableQueryState,
} from '../types/state'
import type {
    ColumnPinningPreference,
    ComponentInteractionError,
    ComponentInteractionResponse,
    TableInitialPayload,
    TableRow,
} from '../types/wire'
import { parseUrlQueryState, useUrlStateCoordinator } from './useUrlStateCoordinator'

export const serverTableFeatures: ServerTableFeatures = tableFeatures({
    rowPaginationFeature,
    rowSortingFeature,
    columnFilteringFeature,
    globalFilteringFeature,
    columnVisibilityFeature,
    columnOrderingFeature,
    columnPinningFeature,
    columnSizingFeature,
    columnResizingFeature,
    rowExpandingFeature,
    rowPinningFeature,
    rowSelectionFeature,
    columnMeta: {} as ServerTableColumnMeta,
})

function cloneQueryState(state: TableQueryState): TableQueryState {
    return {
        page: state.page,
        cursor: state.cursor,
        per_page: state.per_page,
        sort: state.sort.map((clause) => ({ ...clause })),
        search: state.search,
        filters: { ...state.filters },
        tab: state.tab,
        filter_presets: [...state.filter_presets],
        group_by: state.group_by,
        view: state.view,
        mode: state.mode,
        now: state.now,
        timezone: state.timezone,
    }
}

function isEmptyFilterValue(value: unknown): boolean {
    if (value === null || value === undefined || value === '') {
        return true
    }
    if (Array.isArray(value)) {
        return value.length === 0
    }
    if (typeof value === 'object') {
        return Object.values(value).every(
            (entry) => entry === null || entry === undefined || entry === '',
        )
    }
    return false
}

function cleanFilterMap(filters: Record<string, FilterValue>): Record<string, FilterValue> {
    const cleaned: Record<string, FilterValue> = {}
    for (const [key, val] of Object.entries(filters)) {
        if (!isEmptyFilterValue(val)) {
            cleaned[key] = val
        }
    }
    return cleaned
}

function toTanStackPinning(pinned: ColumnPinningPreference): ColumnPinningState {
    return {
        start: [...pinned.left],
        end: [...pinned.right],
    }
}

function resolveInitialVisibility(payload: TableInitialPayload): ColumnVisibilityState {
    const visibleList = payload.dynamic.preferences.columns.visible
    const hasPrefVisible = Array.isArray(visibleList) && visibleList.length > 0
    const visibleSet = new Set(visibleList)

    const map: ColumnVisibilityState = {}
    for (const col of payload.schema.columns) {
        map[col.key] = hasPrefVisible ? visibleSet.has(col.key) : !col.hidden_by_default
    }
    return map
}

function resolveInitialOrder(payload: TableInitialPayload): ColumnOrderState {
    const prefOrder = payload.dynamic.preferences.columns.order
    const schemaKeys = payload.schema.columns.map((col) => col.key)

    if (!Array.isArray(prefOrder) || prefOrder.length === 0) {
        return schemaKeys
    }

    const validSet = new Set(schemaKeys)
    const ordered = prefOrder.filter((key) => validSet.has(key))
    for (const key of schemaKeys) {
        if (!ordered.includes(key)) {
            ordered.push(key)
        }
    }
    return ordered
}

function resolveInitialPinning(payload: TableInitialPayload): ColumnPinningState {
    const prefPinned = payload.dynamic.preferences.columns.pinned
    if (prefPinned.left.length > 0 || prefPinned.right.length > 0) {
        return toTanStackPinning(prefPinned)
    }

    const start: string[] = []
    const end: string[] = []
    for (const col of payload.schema.columns) {
        if (col.default_pin === 'left') {
            start.push(col.key)
        } else if (col.default_pin === 'right') {
            end.push(col.key)
        }
    }
    return { start, end }
}

function parseNumericSize(value: string | null | undefined): number | undefined {
    if (!value) {
        return undefined
    }
    const match = /^(\d+(?:\.\d+)?)(?:px)?$/.exec(value.trim())
    if (!match?.[1]) {
        return undefined
    }
    const parsed = Number(match[1])
    return Number.isFinite(parsed) && parsed > 0 ? parsed : undefined
}

function formatFilterChipValue(
    filter: FilterSchema,
    value: FilterValue,
    schema: TableSchema,
): string {
    if (typeof value === 'boolean') {
        return value ? translate(schema, undefined, 'filters.yes') : translate(schema, undefined, 'filters.no')
    }

    if (typeof value === 'string' || typeof value === 'number') {
        const strVal = String(value)
        if (filter.type === 'boolean') {
            if (strVal === '1' || strVal === 'true') {
                return translate(schema, undefined, 'filters.yes')
            }
            if (strVal === '0' || strVal === 'false') {
                return translate(schema, undefined, 'filters.no')
            }
        }
        if (filter.type === 'trashed') {
            if (strVal === 'with') {
                return translate(schema, undefined, 'filters.with_trashed')
            }
            if (strVal === 'only') {
                return translate(schema, undefined, 'filters.only_trashed')
            }
        }
        if (filter.type === 'has_relation') {
            if (strVal === 'has') {
                return 'Has relation'
            }
            if (strVal === 'doesnt_have') {
                return 'Without relation'
            }
        }
        const matched = filter.options?.find((opt) => opt.value === strVal)
        return matched ? matched.label : strVal
    }

    if (Array.isArray(value)) {
        return value
            .map((entry) => {
                const matched = filter.options?.find((opt) => opt.value === entry)
                return matched ? matched.label : String(entry)
            })
            .join(', ')
    }

    if (value !== null && typeof value === 'object') {
        const obj = value as Record<string, unknown>
        if (typeof obj['preset'] === 'string') {
            return translate(schema, undefined, `filters.presets.${obj['preset']}`)
        }
        if ('from' in obj || 'to' in obj) {
            const from = typeof obj['from'] === 'string' && obj['from'] !== '' ? formatDate(obj['from'], { locale: schema.locale, timezone: schema.timezone }) : '…'
            const to = typeof obj['to'] === 'string' && obj['to'] !== '' ? formatDate(obj['to'], { locale: schema.locale, timezone: schema.timezone }) : '…'
            return `${from} → ${to}`
        }
        if ('min' in obj || 'max' in obj) {
            const min = obj['min'] !== undefined && obj['min'] !== '' ? formatNumber(Number(obj['min']), { locale: schema.locale }) : '…'
            const max = obj['max'] !== undefined && obj['max'] !== '' ? formatNumber(Number(obj['max']), { locale: schema.locale }) : '…'
            return `${min} – ${max}`
        }
        if ('op' in obj && 'count' in obj) {
            const opSymbol = obj['op'] === 'gte' ? '>=' : obj['op'] === 'lte' ? '<=' : '='
            return `${opSymbol} ${String(obj['count'])}`
        }
    }

    return String(value)
}

export function useServerTable<
    TCells extends Record<string, unknown> = Record<string, unknown>,
>(
    initialSource: MaybeRefOrGetter<TableInitialPayload<TCells>>,
    options: UseServerTableOptions<TCells> = {},
): UseServerTableReturn<TCells> {
    const pluginContext = useTabulaContext()
    const initialSnapshot = toValue(initialSource)

    const liveSchema = shallowRef<TableSchema>(initialSnapshot.schema)
    const liveEndpoints = shallowRef(initialSnapshot.endpoints)
    const schemaHash = shallowRef(initialSnapshot.schema_hash)
    const queryState = shallowRef<TableQueryState>(cloneQueryState(initialSnapshot.state))
    const searchInput = shallowRef<string>(initialSnapshot.state.search)

    const density = shallowRef<TableDensity>(
        initialSnapshot.dynamic.preferences.density ?? initialSnapshot.schema.default_density,
    )
    const columnVisibility = shallowRef<ColumnVisibilityState>(
        resolveInitialVisibility(initialSnapshot),
    )
    const columnOrder = shallowRef<ColumnOrderState>(resolveInitialOrder(initialSnapshot))
    const columnPinning = shallowRef<ColumnPinningState>(resolveInitialPinning(initialSnapshot))
    const columnSizing = shallowRef<ColumnSizingState>({
        ...(initialSnapshot.dynamic.preferences.columns.widths ?? {}),
    })
    const expanded = shallowRef<ExpandedState>({})
    const rowPinning = shallowRef<RowPinningState>({ top: [], bottom: [] })
    const rowSelection = shallowRef<RowSelectionState>({})

    const busyCells = shallowRef<ReadonlySet<string>>(new Set())
    const cellErrors = shallowRef<Record<string, string>>({})

    let searchTimer: ReturnType<typeof setTimeout> | undefined

    function clearPendingSearchTimer(): void {
        if (searchTimer !== undefined) {
            clearTimeout(searchTimer)
            searchTimer = undefined
        }
    }

    onScopeDispose(clearPendingSearchTimer)

    const httpClient = options.httpClient ?? pluginContext.httpClient ?? createDefaultHttpClient()
    const resolvedTransport = resolveTransport<TableRow<TCells>>({
        optionTransport: options.transport,
        pluginTransport: pluginContext.transport,
        schema: initialSnapshot.schema,
        httpClient,
        staleTime: options.staleTime,
        hasPageEndpoint: initialSnapshot.endpoints.page !== null,
    })

    const schema = computed(() => liveSchema.value)
    const endpoints = computed(() => liveEndpoints.value)
    const transportMode = computed(() => resolvedTransport.mode)
    const readonlyQueryState = computed(() => queryState.value)
    const readonlySearchInput = computed(() => searchInput.value)
    const readonlyBusyCells = computed(() => busyCells.value)
    const readonlyCellErrors = computed(() => cellErrors.value)

    const connection = resolvedTransport.connect<TableRow<TCells>>({
        initial: initialSource,
        queryState: readonlyQueryState,
        schema,
        endpoints,
        schemaHash,
        httpClient,
        ...(options.staleTime !== undefined ? { staleTime: options.staleTime } : {}),
        onPayload(payload) {
            if (payload.schema !== null) {
                liveSchema.value = payload.schema
            }
            liveEndpoints.value = payload.endpoints
            schemaHash.value = payload.schema_hash
        },
    })

    const urlCoordinator = useUrlStateCoordinator((search) => {
        if (options.syncUrl === false || resolvedTransport.mode === 'inertia') {
            return
        }
        const restored = parseUrlQueryState(search, liveSchema.value, queryState.value)
        clearPendingSearchTimer()
        searchInput.value = restored.search
        queryState.value = restored
    })

    watch(
        () => toValue(initialSource),
        (nextInitial) => {
            clearPendingSearchTimer()
            liveSchema.value = nextInitial.schema
            liveEndpoints.value = nextInitial.endpoints
            schemaHash.value = nextInitial.schema_hash
            queryState.value = cloneQueryState(nextInitial.state)
            searchInput.value = nextInitial.state.search
        },
    )

    function commitQueryState(patch: Partial<TableQueryState>): void {
        const next: TableQueryState = {
            ...queryState.value,
            ...patch,
        }

        if (JSON.stringify(next) === JSON.stringify(queryState.value)) {
            return
        }

        queryState.value = next

        if (options.syncUrl !== false && resolvedTransport.mode !== 'inertia') {
            urlCoordinator.sync(next, liveSchema.value, {
                historyMode: options.urlHistoryMode ?? 'replace',
            })
        }
    }

    const rows = connection.rows
    const dynamic = connection.dynamic
    const meta = connection.meta
    const isFetching = connection.isFetching
    const isPlaceholderData = connection.isPlaceholderData
    const isError = connection.isError
    const error = connection.error
    const debug = connection.debug

    watch(error, (nextErr) => {
        if (nextErr) {
            options.onError?.(nextErr)
        }
    })

    const columnHelper = createColumnHelper<ServerTableFeatures, TableRow<TCells>>()

    const tableColumns = computed<readonly ColumnDef<ServerTableFeatures, TableRow<TCells>, unknown>[]>(() => {
        const currentSchema = liveSchema.value
        const defs: ColumnDef<ServerTableFeatures, TableRow<TCells>, unknown>[] = []

        for (const col of currentSchema.columns) {
            const widthPx = parseNumericSize(col.width)
            const minWidthPx = parseNumericSize(col.min_width)
            const maxWidthPx = parseNumericSize(col.max_width)

            defs.push(
                columnHelper.accessor((row) => row.cells[col.key], {
                    id: col.key,
                    header: col.label,
                    enableSorting: col.sortable,
                    enableMultiSort: currentSchema.capabilities.multi_sort,
                    enableHiding: col.toggleable,
                    enablePinning: col.pinnable,
                    enableResizing: col.resizable ?? currentSchema.capabilities.column_resizing,
                    enableColumnFilter: false,
                    enableGlobalFilter: col.searchable,
                    ...(widthPx !== undefined ? { size: widthPx } : {}),
                    ...(minWidthPx !== undefined ? { minSize: minWidthPx } : {}),
                    ...(maxWidthPx !== undefined ? { maxSize: maxWidthPx } : {}),
                    meta: {
                        schema: col,
                        align: col.align,
                    },
                }),
            )
        }

        return defs
    })

    const paginationState = computed<PaginationState>(() => ({
        pageIndex: Math.max(0, queryState.value.page - 1),
        pageSize: queryState.value.per_page,
    }))

    const sortingState = computed<SortingState>(() =>
        queryState.value.sort.map((clause) => ({
            id: clause.column,
            desc: clause.direction === 'desc',
        })),
    )

    const columnFiltersState = computed<ColumnFiltersState>(() =>
        Object.entries(queryState.value.filters)
            .filter(([, val]) => !isEmptyFilterValue(val))
            .map(([id, value]) => ({ id, value })),
    )

    const pageCount = computed<number>(() => {
        const currentMeta = meta.value
        if (currentMeta.mode === 'offset') {
            return Math.max(1, currentMeta.last_page)
        }
        return -1
    })

    const rowCount = computed<number>(() => {
        const total = meta.value.total
        return typeof total === 'number' ? total : rows.value.length
    })

    const sortableColumnSet = computed<Set<string>>(
        () => new Set(liveSchema.value.columns.filter((col) => col.sortable).map((col) => col.key)),
    )

    const table = useTable<ServerTableFeatures, TableRow<TCells>>({
        features: serverTableFeatures,
        columns: tableColumns,
        data: rows,
        getRowId: (row) => row._key,
        manualPagination: true,
        manualSorting: true,
        manualFiltering: true,
        manualExpanding: true,
        enableMultiSort: computed(() => liveSchema.value.capabilities.multi_sort),
        maxMultiSortColCount: computed(() => liveSchema.value.capabilities.max_sort_columns),
        enableSortingRemoval: true,
        enableColumnPinning: computed(() => liveSchema.value.capabilities.column_pinning),
        enableColumnResizing: computed(() => liveSchema.value.capabilities.column_resizing),
        enableRowSelection: (row) => row.original._selectable !== false,
        columnResizeDirection: computed<ColumnResizeDirection>(() => liveSchema.value.dir),
        pageCount,
        rowCount,
        state: computed(() => ({
            pagination: paginationState.value,
            sorting: sortingState.value,
            columnFilters: columnFiltersState.value,
            globalFilter: queryState.value.search,
            columnVisibility: columnVisibility.value,
            columnOrder: columnOrder.value,
            columnPinning: columnPinning.value,
            columnSizing: columnSizing.value,
            expanded: expanded.value,
            rowPinning: rowPinning.value,
            rowSelection: rowSelection.value,
        })),
        onPaginationChange: (updater) => {
            const next = functionalUpdate(updater, paginationState.value)
            const allowedPerPage = liveSchema.value.per_page_options
            const normalizedSize =
                allowedPerPage.length === 0 || allowedPerPage.includes(next.pageSize)
                    ? next.pageSize
                    : queryState.value.per_page
            const perPageChanged = normalizedSize !== queryState.value.per_page

            commitQueryState({
                page: perPageChanged ? 1 : Math.max(1, next.pageIndex + 1),
                cursor: null,
                per_page: normalizedSize,
            })
        },
        onSortingChange: (updater) => {
            const next = functionalUpdate(updater, sortingState.value)
            const allowed = sortableColumnSet.value
            const maxCols = liveSchema.value.capabilities.multi_sort
                ? Math.max(1, liveSchema.value.capabilities.max_sort_columns)
                : 1

            const nextSorts: SortClause[] = next
                .filter((item) => allowed.has(item.id))
                .slice(0, maxCols)
                .map((item) => ({
                    column: item.id,
                    direction: item.desc ? 'desc' : 'asc',
                }))

            commitQueryState({
                sort: nextSorts,
                page: 1,
                cursor: null,
            })
        },
        onColumnFiltersChange: (updater) => {
            const next = functionalUpdate(updater, columnFiltersState.value)
            const nextFilters: Record<string, FilterValue> = {}
            for (const entry of next) {
                if (!isEmptyFilterValue(entry.value)) {
                    nextFilters[entry.id] = entry.value as FilterValue
                }
            }
            commitQueryState({
                filters: nextFilters,
                page: 1,
                cursor: null,
            })
        },
        onGlobalFilterChange: (updater) => {
            const next = functionalUpdate(updater, searchInput.value)
            setSearch(typeof next === 'string' ? next : '')
        },
        onColumnVisibilityChange: (updater) => {
            columnVisibility.value = functionalUpdate(updater, columnVisibility.value)
        },
        onColumnOrderChange: (updater) => {
            columnOrder.value = functionalUpdate(updater, columnOrder.value)
        },
        onColumnPinningChange: (updater) => {
            columnPinning.value = functionalUpdate(updater, columnPinning.value)
        },
        onColumnSizingChange: (updater) => {
            columnSizing.value = functionalUpdate(updater, columnSizing.value)
        },
        onExpandedChange: (updater) => {
            expanded.value = functionalUpdate(updater, expanded.value)
        },
        onRowPinningChange: (updater) => {
            rowPinning.value = functionalUpdate(updater, rowPinning.value)
        },
        onRowSelectionChange: (updater) => {
            rowSelection.value = functionalUpdate(updater, rowSelection.value)
        },
    })

    function setSearch(value: string): void {
        searchInput.value = value
        clearPendingSearchTimer()

        const searchCfg = liveSchema.value.search
        const debounceMs = searchCfg?.debounce_ms ?? 250
        const minLen = searchCfg?.min_length ?? 1
        const maxLen = searchCfg?.max_length ?? 100

        searchTimer = setTimeout(() => {
            searchTimer = undefined
            let normalized = value.trim()
            if (maxLen > 0 && normalized.length > maxLen) {
                normalized = normalized.slice(0, maxLen)
            }

            if (normalized !== '' && normalized.length < minLen) {
                return
            }

            if (normalized !== queryState.value.search) {
                commitQueryState({
                    search: normalized,
                    page: 1,
                    cursor: null,
                })
            }
        }, debounceMs)
    }

    function setTab(tabKey: string | null): void {
        commitQueryState({
            tab: tabKey,
            page: 1,
            cursor: null,
        })
    }

    function clearDependentChildren(
        parentKey: string,
        nextFilters: Record<string, FilterValue>,
    ): void {
        for (const filter of liveSchema.value.filters) {
            if (filter.depends_on === parentKey && filter.key in nextFilters) {
                delete nextFilters[filter.key]
                clearDependentChildren(filter.key, nextFilters)
            }
        }
    }

    function setFilter(key: string, value: FilterValue): void {
        const nextFilters: Record<string, FilterValue> = { ...queryState.value.filters }
        if (isEmptyFilterValue(value)) {
            delete nextFilters[key]
        } else {
            nextFilters[key] = value
        }

        clearDependentChildren(key, nextFilters)

        commitQueryState({
            filters: cleanFilterMap(nextFilters),
            page: 1,
            cursor: null,
        })
    }

    function clearFilter(key: string): void {
        if (!(key in queryState.value.filters)) {
            return
        }
        const nextFilters: Record<string, FilterValue> = { ...queryState.value.filters }
        delete nextFilters[key]
        clearDependentChildren(key, nextFilters)

        commitQueryState({
            filters: cleanFilterMap(nextFilters),
            page: 1,
            cursor: null,
        })
    }

    function clearAllFilters(): void {
        clearPendingSearchTimer()
        searchInput.value = ''
        const defaultTab = liveSchema.value.tabs[0]?.key ?? null
        commitQueryState({
            page: 1,
            cursor: null,
            search: '',
            filters: {},
            filter_presets: [],
            tab: defaultTab,
        })
    }

    function resetAll(): void {
        clearPendingSearchTimer()
        searchInput.value = ''
        const defaultTab = liveSchema.value.tabs[0]?.key ?? null
        commitQueryState({
            page: 1,
            cursor: null,
            per_page: liveSchema.value.default_per_page,
            sort: liveSchema.value.default_sort.map((clause) => ({ ...clause })),
            search: '',
            filters: {},
            filter_presets: [],
            tab: defaultTab,
            group_by: null,
        })
    }

    function toggleSort(columnKey: string, multi?: boolean): void {
        const column = table.getColumn(columnKey)
        if (!column || !column.getCanSort()) {
            return
        }

        const allowMulti = Boolean(multi && liveSchema.value.capabilities.multi_sort)
        column.toggleSorting(undefined, allowMulti)
    }

    function setPage(page: number): void {
        const safePage = Math.max(1, Math.floor(page))
        commitQueryState({
            page: safePage,
            cursor: null,
        })
    }

    function setCursor(cursor: string | null): void {
        commitQueryState({
            page: 1,
            cursor,
        })
    }

    function nextPage(): void {
        const currentMeta = meta.value
        if (!currentMeta.has_more) {
            return
        }

        if (currentMeta.mode === 'cursor' || currentMeta.mode === 'load_more') {
            if (currentMeta.next_cursor !== null) {
                setCursor(currentMeta.next_cursor)
            }
            return
        }

        setPage(queryState.value.page + 1)
    }

    function previousPage(): void {
        const currentMeta = meta.value
        if (!currentMeta.has_previous) {
            return
        }

        if (currentMeta.mode === 'cursor' || currentMeta.mode === 'load_more') {
            if (currentMeta.prev_cursor !== null) {
                setCursor(currentMeta.prev_cursor)
            }
            return
        }

        if (queryState.value.page > 1) {
            setPage(queryState.value.page - 1)
        }
    }

    function firstPage(): void {
        const currentMeta = meta.value
        if (currentMeta.mode === 'cursor' || currentMeta.mode === 'load_more') {
            setCursor(null)
            return
        }

        setPage(1)
    }

    function lastPage(): void {
        const currentMeta = meta.value
        if (currentMeta.mode === 'offset' && currentMeta.last_page >= 1) {
            setPage(currentMeta.last_page)
        }
    }

    function setPerPage(size: number): void {
        const allowed = liveSchema.value.per_page_options
        if (allowed.length > 0 && !allowed.includes(size)) {
            return
        }

        commitQueryState({
            page: 1,
            cursor: null,
            per_page: size,
        })
    }

    function prefetchNextPage(): void {
        const currentMeta = meta.value
        if (!currentMeta.has_more) {
            return
        }

        const nextState: TableQueryState =
            currentMeta.mode === 'cursor' || currentMeta.mode === 'load_more'
                ? {
                      ...cloneQueryState(queryState.value),
                      page: 1,
                      cursor: currentMeta.next_cursor,
                  }
                : {
                      ...cloneQueryState(queryState.value),
                      page: queryState.value.page + 1,
                      cursor: null,
                  }

        if (
            (currentMeta.mode === 'cursor' || currentMeta.mode === 'load_more') &&
            nextState.cursor === null
        ) {
            return
        }

        connection.prefetchPage?.(nextState)
    }

    watch(
        () => [options.prefetchNextPage, meta.value, queryState.value] as const,
        ([shouldPrefetch]) => {
            if (shouldPrefetch) {
                prefetchNextPage()
            }
        },
        { immediate: true },
    )

    function setColumnVisible(key: string, visible: boolean): void {
        columnVisibility.value = {
            ...columnVisibility.value,
            [key]: visible,
        }
    }

    function reorderColumns(keys: string[]): void {
        columnOrder.value = [...keys]
    }

    function pinColumn(key: string, position: PinPosition | false): void {
        const nextStart = columnPinning.value.start.filter((id) => id !== key)
        const nextEnd = columnPinning.value.end.filter((id) => id !== key)

        if (position === 'left') {
            nextStart.push(key)
        } else if (position === 'right') {
            nextEnd.push(key)
        }

        columnPinning.value = {
            start: nextStart,
            end: nextEnd,
        }
    }

    function setDensity(nextDensity: TableDensity): void {
        density.value = nextDensity
    }

    const hasActiveFilters = computed<boolean>(() => {
        if (searchInput.value.trim() !== '' || queryState.value.search !== '') {
            return true
        }
        if (queryState.value.filter_presets.length > 0) {
            return true
        }
        const defaultTab = liveSchema.value.tabs[0]?.key ?? null
        if (queryState.value.tab !== null && queryState.value.tab !== defaultTab) {
            return true
        }
        return Object.values(queryState.value.filters).some((val) => !isEmptyFilterValue(val))
    })

    const activeFilterChips = computed<ActiveFilterChip[]>(() => {
        const chips: ActiveFilterChip[] = []
        const currentSchema = liveSchema.value

        if (queryState.value.search !== '') {
            chips.push({
                key: '_search',
                label: 'Search',
                valueLabel: queryState.value.search,
                type: 'search',
                clear: () => {
                    clearPendingSearchTimer()
                    searchInput.value = ''
                    commitQueryState({ search: '', page: 1, cursor: null })
                },
            })
        }

        const defaultTab = currentSchema.tabs[0]?.key ?? null
        if (queryState.value.tab !== null && queryState.value.tab !== defaultTab) {
            const matchedTab = currentSchema.tabs.find((t) => t.key === queryState.value.tab)
            chips.push({
                key: '_tab',
                label: 'Tab',
                valueLabel: matchedTab ? matchedTab.label : queryState.value.tab,
                type: 'tab',
                clear: () => setTab(defaultTab),
            })
        }

        for (const presetKey of queryState.value.filter_presets) {
            const matchedPreset = currentSchema.filter_presets?.find((p) => p.key === presetKey)
            chips.push({
                key: `_preset_${presetKey}`,
                label: 'Preset',
                valueLabel: matchedPreset ? matchedPreset.label : presetKey,
                type: 'preset',
                clear: () => {
                    commitQueryState({
                        filter_presets: queryState.value.filter_presets.filter(
                            (k) => k !== presetKey,
                        ),
                        page: 1,
                        cursor: null,
                    })
                },
            })
        }

        for (const filter of currentSchema.filters) {
            const val = queryState.value.filters[filter.key]
            if (val === undefined || isEmptyFilterValue(val)) {
                continue
            }

            chips.push({
                key: filter.key,
                label: filter.label,
                valueLabel: formatFilterChipValue(filter, val, currentSchema),
                type: 'filter',
                clear: () => clearFilter(filter.key),
            })
        }

        return chips
    })

    function resolveCellComponent(column: ColumnSchema): Component {
        return resolveRegisteredCellComponent(
            column.component.name,
            options.components,
            pluginContext.components,
        )
    }

    function cellIdentity(rowKey: string, colKey: string): string {
        return `${rowKey}:${colKey}`
    }

    function clearCellError(rowKey: string, colKey: string): void {
        const id = cellIdentity(rowKey, colKey)
        if (!(id in cellErrors.value)) {
            return
        }
        const next = { ...cellErrors.value }
        delete next[id]
        cellErrors.value = next
    }

    async function invokeCellInteraction(
        rowKey: string,
        colKey: string,
        interaction: string,
        payload: Record<string, unknown> = {},
        interactionOptions: InvokeInteractionOptions = {},
    ): Promise<ComponentInteractionResponse<TCells>> {
        const setEndpoint = liveEndpoints.value.set
        if (!setEndpoint) {
            throw new Error('Table set endpoint is not configured.')
        }

        const id = cellIdentity(rowKey, colKey)
        const existingRow = rows.value.find((row) => row._key === rowKey)
        const nextBusy = new Set(busyCells.value)
        nextBusy.add(id)
        busyCells.value = nextBusy
        clearCellError(rowKey, colKey)

        if (existingRow && interactionOptions.optimisticValue !== undefined) {
            const optimisticRow: TableRow<TCells> = {
                ...existingRow,
                cells: {
                    ...existingRow.cells,
                    [colKey]: interactionOptions.optimisticValue,
                },
            }
            connection.patchRow(rowKey, optimisticRow)
        }

        try {
            const response = await resolvedTransport.mutateSet<ComponentInteractionResponse<TCells>>(
                setEndpoint,
                {
                    operation: 'component_interaction',
                    row_key: rowKey,
                    column: colKey,
                    interaction,
                    payload,
                    version: existingRow?._version ?? null,
                },
                { idempotencyKey: generateIdempotencyKey() },
            )

            if (response.refresh === 'row' && response.row) {
                connection.patchRow(rowKey, response.row)
            } else if (response.refresh === 'table') {
                await connection.refresh({ forceWriteConnection: true })
            }

            options.onInteractionResult?.(response)
            return response
        } catch (err) {
            if (existingRow && interactionOptions.optimisticValue !== undefined) {
                connection.patchRow(rowKey, existingRow)
            }

            let interactionError: ComponentInteractionError
            if (err instanceof TableHttpError) {
                const freshRow = err.payload?.row as TableRow<TCells> | undefined
                if (err.isVersionConflict && freshRow) {
                    connection.patchRow(rowKey, freshRow)
                }
                interactionError = {
                    rowKey,
                    column: colKey,
                    interaction,
                    status: err.status,
                    code: err.code,
                    message: err.message,
                    errors: err.errors,
                }
            } else {
                interactionError = {
                    rowKey,
                    column: colKey,
                    interaction,
                    status: 0,
                    code: null,
                    message: err instanceof Error ? err.message : String(err),
                    errors: {},
                }
            }

            cellErrors.value = {
                ...cellErrors.value,
                [id]: interactionError.message,
            }
            options.onInteractionError?.(interactionError)
            throw err
        } finally {
            const afterBusy = new Set(busyCells.value)
            afterBusy.delete(id)
            busyCells.value = afterBusy
        }
    }

    async function retry(): Promise<void> {
        await connection.refresh()
    }

    return {
        table,
        schema,
        dynamic,
        rows,
        meta,
        queryState: readonlyQueryState,
        searchInput: readonlySearchInput,
        isFetching,
        isPlaceholderData,
        isError,
        error,
        hasActiveFilters,
        activeFilterChips,
        debug,
        transportMode,
        density,
        columnVisibility,
        columnOrder,
        columnPinning,
        columnSizing,
        expanded,
        rowPinning,
        rowSelection,
        retry,
        setSearch,
        setTab,
        setFilter,
        clearFilter,
        clearAllFilters,
        resetAll,
        toggleSort,
        setPage,
        setCursor,
        nextPage,
        previousPage,
        firstPage,
        lastPage,
        setPerPage,
        prefetchNextPage,
        setColumnVisible,
        reorderColumns,
        pinColumn,
        setDensity,
        resolveCellComponent,
        invokeCellInteraction,
        busyCells: readonlyBusyCells,
        cellErrors: readonlyCellErrors,
        clearCellError,
    }
}

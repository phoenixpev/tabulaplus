import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, expectTypeOf, it, vi } from 'vitest'
import { computed, defineComponent, effectScope, nextTick, ref, type EffectScope } from 'vue'
import type { BuildQueryParamsOptions as MainBuildQueryParamsOptions } from '@tabula'
import type { BuildQueryParamsOptions as HeadlessBuildQueryParamsOptions } from '@tabula/headless'
import DataTable from '../../resources/js/components/DataTable.vue'
import TablePagination from '../../resources/js/components/TablePagination.vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import {
    formatQueryString,
    parseUrlQueryState,
    serializeUrlQueryParams,
} from '../../resources/js/composables/useUrlStateCoordinator'
import {
    createColumnSchema,
    createFilterSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import { createFetchTransport } from '../../resources/js/transports/fetchTransport'
import { createDefaultHttpClient } from '../../resources/js/transports/httpClient'
import { createInertiaTransport } from '../../resources/js/transports/inertiaTransport'
import {
    createTanStackQueryTransport,
    normalizeQueryStateForKey,
} from '../../resources/js/transports/tanstackQueryTransport'
import {
    buildFlatQueryParams,
    buildTableGetUrl,
    insertRowIntoPayload,
    serializeQueryStateKey,
    type BuildQueryParamsOptions,
} from '../../resources/js/transports/types'
import type { PaginationMode, TableViewModeSchema } from '../../resources/js/types/schema'
import type { TableHttpClient, TableHttpRequest, TableHttpResponse } from '../../resources/js/types/transport'
import type {
    NonePaginationMeta,
    PaginationMeta,
    SavedViewSchema,
    TableRefreshPayload,
} from '../../resources/js/types/wire'

const { mockRouter } = vi.hoisted(() => ({
    mockRouter: {
        get: vi.fn(),
        reload: vi.fn(),
        prefetch: vi.fn(),
        visit: vi.fn(),
    },
}))

vi.mock('@inertiajs/vue3', async () => {
    const vue = await import('vue')
    return {
        router: mockRouter,
        Link: vue.defineComponent({
            name: 'InertiaLinkStub',
            props: { href: { type: String, required: true } },
            setup(props, { attrs, slots }) {
                return () => vue.h('a', { ...attrs, href: props.href }, slots['default']?.())
            },
        }),
    }
})

vi.mock('virtual:tabula-env', () => ({
    hasTanStackQuery: false,
    createTanStackQueryTransport: undefined,
}))

describe('Unpaginated table mode (PaginationMode::None / "none")', () => {
    const activeScopes: EffectScope[] = []

    function createScopedTable(
        ...args: Parameters<typeof useServerTable>
    ): {
        scope: EffectScope
        table: ReturnType<typeof useServerTable>
    } {
        const scope = effectScope()
        activeScopes.push(scope)
        let instance: ReturnType<typeof useServerTable> | undefined
        scope.run(() => {
            instance = useServerTable(...args)
        })
        if (!instance) {
            throw new Error('Failed to create scoped table.')
        }
        return { scope, table: instance }
    }

    beforeEach(() => {
        window.history.replaceState(null, '', '/')
        localStorage.clear()
        mockRouter.get.mockReset()
        mockRouter.reload.mockReset()
        mockRouter.prefetch.mockReset()
        mockRouter.visit.mockReset()
    })

    afterEach(() => {
        while (activeScopes.length > 0) {
            activeScopes.pop()?.stop()
        }
        vi.useRealTimers()
        vi.restoreAllMocks()
        window.history.replaceState(null, '', '/')
        localStorage.clear()
    })

    it('exports types and builds NonePaginationMeta cleanly via createTablePayload', () => {
        expectTypeOf<'none'>().toMatchTypeOf<PaginationMode>()
        expectTypeOf<NonePaginationMeta>().toMatchTypeOf<PaginationMeta>()
        expectTypeOf<MainBuildQueryParamsOptions>().toEqualTypeOf<BuildQueryParamsOptions>()
        expectTypeOf<HeadlessBuildQueryParamsOptions>().toEqualTypeOf<BuildQueryParamsOptions>()

        const populated = createTablePayload({
            schema: { pagination_mode: 'none' },
            rows: [
                createTableRow({ _key: '1', cells: { id: 1, name: 'Alice' } }),
                createTableRow({ _key: '2', cells: { id: 2, name: 'Bob' } }),
                createTableRow({ _key: '3', cells: { id: 3, name: 'Carol' } }),
            ],
        })

        expect(populated.schema.pagination_mode).toBe('none')
        expect(populated.meta).toEqual({
            mode: 'none',
            current_page: 1,
            per_page: 3,
            total: 3,
            total_is_estimate: false,
            total_capped: false,
            last_page: 1,
            from: 1,
            to: 3,
            next_cursor: null,
            prev_cursor: null,
            has_more: false,
            has_previous: false,
        })

        const empty = createTablePayload({
            schema: { pagination_mode: 'none' },
            rows: [],
        })

        expect(empty.meta).toEqual({
            mode: 'none',
            current_page: 1,
            per_page: 0,
            total: 0,
            total_is_estimate: false,
            total_capped: false,
            last_page: 1,
            from: null,
            to: null,
            next_cursor: null,
            prev_cursor: null,
            has_more: false,
            has_previous: false,
        })
    })

    it('renders all rows in DataTable and shows "Showing all N results" (or "0 results") with zero pagination controls', () => {
        const transport = createMockTransport()
        const rows = [
            createTableRow({ _key: '1', cells: { id: 1, name: 'Alpha' } }),
            createTableRow({ _key: '2', cells: { id: 2, name: 'Beta' } }),
            createTableRow({ _key: '3', cells: { id: 3, name: 'Gamma' } }),
            createTableRow({ _key: '4', cells: { id: 4, name: 'Delta' } }),
        ]
        const payload = createTablePayload({
            schema: {
                name: 'unpaginated_orders',
                pagination_mode: 'none',
                default_per_page: 2,
                per_page_options: [2, 10, 25],
                locale: 'en-US',
            },
            rows,
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })

        expect(wrapper.findAll('tr[data-tabula-row]')).toHaveLength(4)
        const pagination = wrapper.find('[data-tabula-pagination]')
        expect(pagination.exists()).toBe(true)
        expect(pagination.text()).toContain('Showing all 4 results')
        expect(pagination.findAll('select')).toHaveLength(0)
        expect(pagination.findAll('nav')).toHaveLength(0)
        expect(pagination.findAll('button')).toHaveLength(0)
        expect(wrapper.find('[role="status"][aria-live="polite"]').text()).toBe('4 total results')
        wrapper.unmount()

        const emptyPayload = createTablePayload({
            schema: {
                name: 'unpaginated_empty',
                pagination_mode: 'none',
                per_page_options: [10, 25],
            },
            rows: [],
        })
        const emptyWrapper = mount(DataTable, {
            props: { initial: emptyPayload, transport: createMockTransport(), options: { syncUrl: false } },
        })
        expect(emptyWrapper.findAll('tr[data-tabula-row]')).toHaveLength(0)
        const emptyPagination = emptyWrapper.find('[data-tabula-pagination]')
        expect(emptyPagination.text()).toContain('0 results')
        expect(emptyPagination.findAll('select')).toHaveLength(0)
        expect(emptyPagination.findAll('nav')).toHaveLength(0)
        expect(emptyPagination.findAll('button')).toHaveLength(0)
        emptyWrapper.unmount()

        // Formatted large count, custom i18n, and date-paginated view compatibility
        const formattedPagination = mount(TablePagination, {
            props: {
                schema: {
                    ...payload.schema,
                    theme: 'minimal',
                    locale: 'en-US',
                },
                perPage: 1250,
                meta: {
                    mode: 'none',
                    current_page: 1,
                    per_page: 1250,
                    total: 1250,
                    total_is_estimate: false,
                    total_capped: false,
                    last_page: 1,
                    from: 1,
                    to: 1250,
                    next_cursor: null,
                    prev_cursor: null,
                    has_more: false,
                    has_previous: false,
                },
            },
        })
        expect(formattedPagination.text()).toContain('Showing all 1,250 results')
        expect(formattedPagination.findAll('select')).toHaveLength(0)
        expect(formattedPagination.findAll('button')).toHaveLength(0)
        formattedPagination.unmount()

        const i18nPagination = mount(TablePagination, {
            props: {
                schema: {
                    ...payload.schema,
                    i18n: { 'pagination.showing_all': 'All :total items' },
                },
                perPage: 4,
                meta: payload.meta,
            },
        })
        expect(i18nPagination.text()).toContain('All 4 items')
        i18nPagination.unmount()

        const datePaginatedWrapper = mount(TablePagination, {
            props: {
                schema: payload.schema,
                perPage: 4,
                meta: payload.meta,
                datePaginated: true,
            },
        })
        expect(datePaginatedWrapper.find('[data-tabula-date-pagination]').exists()).toBe(true)
        datePaginatedWrapper.unmount()
    })

    it('makes pagination mutations and prefetchNextPage no-ops in useServerTable while keeping sort/filter/search active', async () => {
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                name: 'unpaginated_server_table',
                pagination_mode: 'none',
                default_per_page: 15,
                per_page_options: [10, 15, 25],
            },
            columns: [
                createColumnSchema({ key: 'id', label: 'ID', sortable: true }),
                createColumnSchema({ key: 'name', label: 'Name', sortable: true, searchable: true }),
            ],
            filters: [
                createFilterSchema({
                    key: 'status',
                    label: 'Status',
                    type: 'select',
                    options: [{ value: 'active', label: 'Active' }],
                }),
            ],
            rows: [
                createTableRow({ _key: '1', cells: { id: 1, name: 'Alice' } }),
                createTableRow({ _key: '2', cells: { id: 2, name: 'Bob' } }),
            ],
        })

        const { table } = createScopedTable(payload, {
            transport,
            syncUrl: false,
            prefetchNextPage: true,
        })

        expect(table.table.getPageCount()).toBe(1)
        expect(table.canLoadMore.value).toBe(false)
        expect(table.hasMore.value).toBe(false)
        expect(transport.prefetchCalls).toHaveLength(0)

        table.setPage(3)
        table.setCursor('cursor-2')
        table.setPerPage(25)
        table.nextPage()
        table.previousPage()
        table.firstPage()
        table.lastPage()
        await table.loadMore()
        table.prefetchNextPage()
        table.table.setPageIndex(4)
        table.table.setPageSize(25)
        await flushPromises()

        expect(table.queryState.value.page).toBe(1)
        expect(table.queryState.value.cursor).toBeNull()
        expect(table.queryState.value.per_page).toBe(15)
        expect(transport.getCalls).toHaveLength(0)
        expect(transport.prefetchCalls).toHaveLength(0)

        // Sorting & filtering still trigger fetches cleanly without page/per_page/cursor noise
        table.toggleSort('name')
        await flushPromises()
        expect(transport.getCalls).toHaveLength(1)
        expect(transport.getCalls[0]?.state.sort).toEqual([{ column: 'name', direction: 'asc' }])
        expect(transport.getCalls[0]?.url).not.toContain('page=')
        expect(transport.getCalls[0]?.url).not.toContain('per_page=')
        expect(transport.getCalls[0]?.url).not.toContain('cursor=')

        table.setFilter('status', 'active')
        await flushPromises()
        expect(transport.getCalls).toHaveLength(2)
        expect(transport.getCalls[1]?.state.filters).toEqual({ status: 'active' })
        expect(transport.getCalls[1]?.url).not.toContain('page=')
        expect(transport.getCalls[1]?.url).not.toContain('per_page=')
    })

    it('skips per_page overrides in useClientPreferences when pagination_mode is "none"', async () => {
        localStorage.setItem(
            'tabula:unpaginated_prefs:unpaginated_prefs:v1',
            JSON.stringify({
                density: 'compact',
                per_page: 50,
                columns: {
                    visible: ['id', 'name'],
                    order: ['id', 'name'],
                    pinned: { left: [], right: [] },
                },
            }),
        )

        const clientPayload = createTablePayload({
            schema: {
                name: 'unpaginated_prefs',
                pagination_mode: 'none',
                preference_driver: 'client',
                default_per_page: 15,
                per_page_options: [10, 15, 25, 50],
            },
            dynamic: {
                client_storage_scope: 'unpaginated_prefs',
            },
        })

        let mountedTable: ReturnType<typeof useServerTable> | undefined
        const Host = defineComponent({
            setup() {
                mountedTable = useServerTable(clientPayload, {
                    transport: createMockTransport(),
                    syncUrl: false,
                })
                return () => null
            },
        })

        const wrapper = mount(Host)
        await flushPromises()

        expect(mountedTable?.density.value).toBe('compact')
        expect(mountedTable?.queryState.value.per_page).toBe(15)
        await mountedTable?.resetPreferences()
        await flushPromises()
        expect(mountedTable?.density.value).toBe('comfortable')
        expect(mountedTable?.queryState.value.per_page).toBe(15)
        wrapper.unmount()

        // Server preference save/reset also preserves per_page in "none" mode
        const serverTransport = createMockTransport()
        serverTransport.enqueueSetResponse({
            ok: true,
            columns: { visible: ['id', 'name'], order: ['id', 'name'], pinned: { left: [], right: [] } },
            density: 'spacious',
            per_page: 25,
        })
        const serverPayload = createTablePayload({
            schema: {
                name: 'unpaginated_server_prefs',
                pagination_mode: 'none',
                preference_driver: 'session',
                default_per_page: 15,
                per_page_options: [10, 15, 25],
            },
        })
        const { table: serverTable } = createScopedTable(serverPayload, {
            transport: serverTransport,
            syncUrl: false,
        })
        await serverTable.savePreferences()
        expect(serverTable.density.value).toBe('spacious')
        expect(serverTable.queryState.value.per_page).toBe(15)
    })

    it('omits page/per_page/cursor in useUrlStateCoordinator and strips stale scoped pagination params', () => {
        const unprefixed = createTablePayload({
            schema: {
                name: 'orders',
                pagination_mode: 'none',
                url_param_prefix: null,
                default_per_page: 15,
                per_page_options: [10, 15, 25],
            },
        })

        const qs = formatQueryString(
            serializeUrlQueryParams(
                {
                    ...unprefixed.state,
                    page: 4,
                    per_page: 25,
                    cursor: 'stale-cursor',
                    search: 'invoice',
                },
                unprefixed.schema,
                '?page=9&per_page=50&cursor=old&utm_source=email',
            ),
        )

        expect(qs).toContain('utm_source=email')
        expect(qs).toContain('search=invoice')
        expect(qs).not.toContain('page=')
        expect(qs).not.toContain('per_page=')
        expect(qs).not.toContain('cursor=')

        const parsed = parseUrlQueryState(
            '?page=4&per_page=25&cursor=abc&search=invoice',
            unprefixed.schema,
            unprefixed.state,
        )
        expect(parsed.page).toBe(1)
        expect(parsed.cursor).toBeNull()
        expect(parsed.per_page).toBe(15)
        expect(parsed.search).toBe('invoice')

        // Prefixed table strips only its own pagination params while preserving sibling table params
        const prefixed = createTablePayload({
            schema: {
                name: 'orders',
                pagination_mode: 'none',
                url_param_prefix: 'orders',
                default_per_page: 15,
            },
        })
        const prefixedQs = formatQueryString(
            serializeUrlQueryParams(
                { ...prefixed.state, page: 3, per_page: 50, search: 'widget' },
                prefixed.schema,
                '?orders[page]=7&orders[per_page]=50&orders[cursor]=c1&invoices[page]=2&keep=1',
            ),
        )
        expect(prefixedQs).toContain('invoices[page]=2')
        expect(prefixedQs).toContain('keep=1')
        expect(prefixedQs).toContain('orders[search]=widget')
        expect(prefixedQs).not.toContain('orders[page]')
        expect(prefixedQs).not.toContain('orders[per_page]')
        expect(prefixedQs).not.toContain('orders[cursor]')

        const parsedPrefixed = parseUrlQueryState(
            '?orders[page]=5&orders[per_page]=25&orders[cursor]=c2&orders[search]=widget',
            prefixed.schema,
            prefixed.state,
        )
        expect(parsedPrefixed.page).toBe(1)
        expect(parsedPrefixed.cursor).toBeNull()
        expect(parsedPrefixed.per_page).toBe(15)
        expect(parsedPrefixed.search).toBe('widget')
    })

    it('omits pagination params and disables prefetch across query helpers, fetch, tanstack-query, and inertia transports', async () => {
        const basePayload = createTablePayload({
            schema: {
                name: 'transport_none',
                pagination_mode: 'none',
                inertia_prop: 'ordersTable',
                url_param_prefix: 'orders',
            },
            rows: [],
            state: {
                page: 2,
                cursor: 'c2',
                per_page: 25,
                search: 'alpha',
                sort: [{ column: 'name', direction: 'asc' }],
            },
            endpoints: {
                page: '/orders',
                get: '/tabula/orders/data',
            },
        })

        // 1) buildFlatQueryParams / buildTableGetUrl / insertRowIntoPayload
        const params = buildFlatQueryParams(basePayload.state, undefined, { paginationMode: 'none' })
        expect(params.has('page')).toBe(false)
        expect(params.has('cursor')).toBe(false)
        expect(params.has('per_page')).toBe(false)
        expect(params.get('search')).toBe('alpha')
        expect(params.get('sort[0][column]')).toBe('name')

        const getUrl = buildTableGetUrl('/tabula/orders/data', basePayload.state, undefined, {
            paginationMode: 'none',
        })
        expect(getUrl).not.toContain('page=')
        expect(getUrl).not.toContain('cursor=')
        expect(getUrl).not.toContain('per_page=')
        expect(getUrl).toContain('search=alpha')

        const insertedFirst = insertRowIntoPayload(
            basePayload,
            createTableRow({ _key: 'r1', cells: { id: 1, name: 'First' } }),
        )
        expect(insertedFirst.meta).toMatchObject({
            mode: 'none',
            total: 1,
            per_page: 1,
            from: 1,
            to: 1,
        })
        const insertedSecond = insertRowIntoPayload(
            insertedFirst,
            createTableRow({ _key: 'r2', cells: { id: 2, name: 'Second' } }),
            'bottom',
        )
        expect(insertedSecond.meta).toMatchObject({
            mode: 'none',
            total: 2,
            per_page: 2,
            from: 1,
            to: 2,
        })
        const duplicateInsert = insertRowIntoPayload(
            insertedSecond,
            createTableRow({ _key: 'r2', cells: { id: 2, name: 'Second Updated' } }),
        )
        expect(duplicateInsert.meta).toMatchObject({
            mode: 'none',
            total: 2,
            per_page: 2,
            from: 1,
            to: 2,
        })

        // 2) FetchTransport
        const fetchRequests: TableHttpRequest[] = []
        const fetchHttpClient: TableHttpClient = {
            async request<TResponse = unknown>(
                input: TableHttpRequest,
            ): Promise<TableHttpResponse<TResponse>> {
                fetchRequests.push(input)
                const refreshPayload: TableRefreshPayload = {
                    ...basePayload,
                    schema: null,
                    state: { ...basePayload.state, search: 'beta' },
                }
                return { status: 200, headers: {}, data: refreshPayload as TResponse }
            },
        }
        const fetchTransport = createFetchTransport({ httpClient: fetchHttpClient })
        const fetchState = ref({ ...basePayload.state })
        const fetchSchemaHash = ref(basePayload.schema_hash)
        const fetchScope = effectScope()
        activeScopes.push(fetchScope)
        fetchScope.run(() => {
            fetchTransport.connect({
                initial: basePayload,
                queryState: fetchState,
                schema: computed(() => basePayload.schema),
                endpoints: computed(() => basePayload.endpoints),
                schemaHash: fetchSchemaHash,
                httpClient: fetchHttpClient,
            })
        })
        fetchState.value = { ...fetchState.value, search: 'beta' }
        await flushPromises()
        expect(fetchRequests).toHaveLength(1)
        expect(fetchRequests[0]?.url).toContain('search=beta')
        expect(fetchRequests[0]?.url).not.toContain('page=')
        expect(fetchRequests[0]?.url).not.toContain('cursor=')
        expect(fetchRequests[0]?.url).not.toContain('per_page=')

        // 3) TanStackQueryTransport
        const tqRequests: TableHttpRequest[] = []
        const tqHttpClient: TableHttpClient = {
            async request<TResponse = unknown>(
                input: TableHttpRequest,
            ): Promise<TableHttpResponse<TResponse>> {
                tqRequests.push(input)
                const refreshPayload: TableRefreshPayload = {
                    ...basePayload,
                    schema: null,
                }
                return { status: 200, headers: {}, data: refreshPayload as TResponse }
            },
        }
        const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
        const tqTransport = createTanStackQueryTransport({ httpClient: tqHttpClient, staleTime: 60_000 })
        const tqPayload = {
            ...basePayload,
            schema: { ...basePayload.schema, transport: 'tanstack-query' as const },
        }
        const tqState = ref({ ...tqPayload.state })
        const tqSchemaHash = ref(tqPayload.schema_hash)
        let tqConn: ReturnType<typeof tqTransport.connect> | undefined
        const TqHost = defineComponent({
            setup() {
                tqConn = tqTransport.connect({
                    initial: tqPayload,
                    queryState: tqState,
                    schema: computed(() => tqPayload.schema),
                    endpoints: computed(() => tqPayload.endpoints),
                    schemaHash: tqSchemaHash,
                    httpClient: tqHttpClient,
                })
                return () => null
            },
        })
        const tqWrapper = mount(TqHost, {
            global: { plugins: [[VueQueryPlugin, { queryClient }]] },
        })
        await flushPromises()
        tqConn?.prefetchPage?.({ ...tqPayload.state, page: 2 })
        await flushPromises()
        expect(tqRequests).toHaveLength(0)

        tqState.value = { ...tqState.value, search: 'gamma' }
        await flushPromises()
        expect(tqRequests).toHaveLength(1)
        expect(tqRequests[0]?.url).toContain('search=gamma')
        expect(tqRequests[0]?.url).not.toContain('page=')
        expect(tqRequests[0]?.url).not.toContain('cursor=')
        expect(tqRequests[0]?.url).not.toContain('per_page=')
        tqWrapper.unmount()
        queryClient.clear()

        // 4) InertiaTransport
        const inertiaTransport = createInertiaTransport()
        const inertiaPayload = {
            ...basePayload,
            schema: { ...basePayload.schema, transport: 'inertia' as const },
        }
        const inertiaState = ref({ ...inertiaPayload.state })
        const inertiaSchemaHash = ref(inertiaPayload.schema_hash)
        let inertiaConn: ReturnType<typeof inertiaTransport.connect> | undefined
        const InertiaHost = defineComponent({
            setup() {
                inertiaConn = inertiaTransport.connect({
                    initial: inertiaPayload,
                    queryState: inertiaState,
                    schema: computed(() => inertiaPayload.schema),
                    endpoints: computed(() => inertiaPayload.endpoints),
                    schemaHash: inertiaSchemaHash,
                    httpClient: createDefaultHttpClient(),
                })
                return () => null
            },
        })
        const inertiaWrapper = mount(InertiaHost)
        inertiaConn?.prefetchPage?.({ ...inertiaPayload.state, page: 3 })
        expect(mockRouter.prefetch).not.toHaveBeenCalled()

        inertiaState.value = { ...inertiaState.value, search: 'delta' }
        await nextTick()
        expect(mockRouter.get).toHaveBeenCalledWith(
            '/orders',
            {
                orders: expect.objectContaining({
                    search: 'delta',
                }),
            },
            expect.objectContaining({ only: ['ordersTable'] }),
        )
        const sentParams = mockRouter.get.mock.calls[0]?.[1]?.orders as Record<string, unknown>
        expect('page' in sentParams).toBe(false)
        expect('per_page' in sentParams).toBe(false)
        expect('cursor' in sentParams).toBe(false)
        inertiaWrapper.unmount()
    })

    it('keeps applyView() per_page pinned to default_per_page and cache keys aligned across TanStack Query and Fetch transports in "none" mode', async () => {
        const makeSavedView = (
            id: string,
            state: SavedViewSchema['state'],
        ): SavedViewSchema => ({
            id,
            name: id,
            group: null,
            is_preset: false,
            is_shared: false,
            is_locked: false,
            is_pinned: false,
            is_default: false,
            can_edit: true,
            state,
        })

        const viewModes: TableViewModeSchema[] = [
            {
                key: 'table',
                label: 'Table',
                icon: null,
                component: 'tabula:view-table',
                default: true,
                props: {},
            },
            {
                key: 'grid',
                label: 'Grid',
                icon: null,
                component: 'tabula:view-grid',
                default: false,
                props: {
                    columns: 4,
                    items_per_row: 4,
                    rows_per_page_options: [2, 3, 5],
                    default_rows_per_page: 3,
                },
            },
        ]

        const views: SavedViewSchema[] = [
            makeSavedView('view_stale_50', { per_page: 50 }),
            makeSavedView('view_stale_25', { per_page: 25, filters: { status: 'active' } }),
            makeSavedView('view_grid_stale', { mode: 'grid', per_page: 25 }),
        ]

        const statusFilter = createFilterSchema({
            key: 'status',
            label: 'Status',
            type: 'select',
            options: [{ value: 'active', label: 'Active' }],
        })

        // 1) TanStack Query transport: QueryClient cache key reuse & zero stale per_page refetch
        const tqRequests: TableHttpRequest[] = []
        const tqPayload = createTablePayload({
            schema: {
                name: 'unpaginated_saved_views_tq',
                pagination_mode: 'none',
                transport: 'tanstack-query',
                default_per_page: 15,
                per_page_options: [10, 15, 25, 50],
                capabilities: { saved_views: true },
                view_modes: viewModes,
            },
            filters: [statusFilter],
            dynamic: { views },
        })
        const tqHttpClient: TableHttpClient = {
            async request<TResponse = unknown>(
                input: TableHttpRequest,
            ): Promise<TableHttpResponse<TResponse>> {
                tqRequests.push(input)
                const refreshPayload: TableRefreshPayload = {
                    ...tqPayload,
                    schema: null,
                }
                return { status: 200, headers: {}, data: refreshPayload as TResponse }
            },
        }
        const queryClient = new QueryClient({
            defaultOptions: { queries: { retry: false } },
        })
        const tqTransport = createTanStackQueryTransport({
            httpClient: tqHttpClient,
            staleTime: 60_000,
        })

        let tqTable: ReturnType<typeof useServerTable> | undefined
        const TqHost = defineComponent({
            setup() {
                tqTable = useServerTable(tqPayload, {
                    transport: tqTransport,
                    httpClient: tqHttpClient,
                    staleTime: 60_000,
                    syncUrl: false,
                })
                return () => null
            },
        })
        const tqWrapper = mount(TqHost, {
            global: {
                plugins: [[VueQueryPlugin, { queryClient }]],
            },
        })
        await flushPromises()
        expect(tqRequests).toHaveLength(0)

        if (!tqTable) {
            throw new Error('Expected tqTable to be initialized.')
        }

        const initialNormalizedKey = normalizeQueryStateForKey(tqPayload.state)
        const initialSerializedKey = serializeQueryStateKey(tqPayload.state)
        expect(initialNormalizedKey.per_page).toBe(15)

        // Saved view with stale per_page=50 keeps per_page=15; applyView(null) hits seeded cache
        tqTable.applyView('view_stale_50')
        await flushPromises()
        expect(tqTable.queryState.value.view).toBe('view_stale_50')
        expect(tqTable.queryState.value.per_page).toBe(15)
        expect(normalizeQueryStateForKey(tqTable.queryState.value).per_page).toBe(15)
        expect(serializeQueryStateKey(tqTable.queryState.value)).toBe(
            serializeQueryStateKey({ ...tqPayload.state, view: 'view_stale_50', per_page: 15 }),
        )
        expect(tqRequests).toHaveLength(1)
        expect(tqRequests[0]?.url).toContain('view=view_stale_50')
        expect(tqRequests[0]?.url).not.toContain('page=')
        expect(tqRequests[0]?.url).not.toContain('per_page=')
        expect(tqRequests[0]?.url).not.toContain('cursor=')

        tqTable.applyView(null)
        await flushPromises()
        expect(tqTable.queryState.value.view).toBeNull()
        expect(tqTable.queryState.value.per_page).toBe(15)
        expect(normalizeQueryStateForKey(tqTable.queryState.value)).toEqual(initialNormalizedKey)
        expect(serializeQueryStateKey(tqTable.queryState.value)).toBe(initialSerializedKey)
        expect(tqRequests).toHaveLength(1)

        // Saved view with filters + stale per_page=25, then applyView(null) + clearAllFilters()
        tqTable.applyView('view_stale_25')
        await flushPromises()
        expect(tqTable.queryState.value.per_page).toBe(15)
        expect(tqTable.queryState.value.filters).toEqual({ status: 'active' })
        expect(normalizeQueryStateForKey(tqTable.queryState.value).per_page).toBe(15)
        expect(tqRequests).toHaveLength(2)
        expect(tqRequests[1]?.url).not.toContain('page=')
        expect(tqRequests[1]?.url).not.toContain('per_page=')
        expect(tqRequests[1]?.url).not.toContain('cursor=')

        tqTable.applyView(null)
        tqTable.clearAllFilters()
        await flushPromises()
        expect(tqTable.queryState.value.per_page).toBe(15)
        expect(normalizeQueryStateForKey(tqTable.queryState.value)).toEqual(initialNormalizedKey)
        expect(serializeQueryStateKey(tqTable.queryState.value)).toBe(initialSerializedKey)
        expect(tqRequests).toHaveLength(2)

        // Saved view switching to grid mode ignores grid default_rows_per_page*items_per_row and stale per_page
        tqTable.applyView('view_grid_stale')
        await flushPromises()
        expect(tqTable.queryState.value.mode).toBe('grid')
        expect(tqTable.queryState.value.per_page).toBe(15)
        expect(normalizeQueryStateForKey(tqTable.queryState.value).per_page).toBe(15)
        expect(tqRequests).toHaveLength(3)
        expect(tqRequests[2]?.url).toContain('mode=grid')
        expect(tqRequests[2]?.url).not.toContain('page=')
        expect(tqRequests[2]?.url).not.toContain('per_page=')
        expect(tqRequests[2]?.url).not.toContain('cursor=')

        tqTable.applyView(null)
        await flushPromises()
        expect(tqTable.queryState.value.per_page).toBe(15)
        expect(tqRequests).toHaveLength(4)
        expect(tqRequests[3]?.url).not.toContain('page=')
        expect(tqRequests[3]?.url).not.toContain('per_page=')
        expect(tqRequests[3]?.url).not.toContain('cursor=')

        tqWrapper.unmount()
        queryClient.clear()

        // 2) Fetch transport: serializeQueryStateKey stability across stale views & re-application
        const fetchRequests: TableHttpRequest[] = []
        const fetchPayload = createTablePayload({
            schema: {
                name: 'unpaginated_saved_views_fetch',
                pagination_mode: 'none',
                transport: 'fetch',
                default_per_page: 15,
                per_page_options: [10, 15, 25, 50],
                capabilities: { saved_views: true },
                view_modes: viewModes,
            },
            filters: [statusFilter],
            state: { view: 'view_stale_50' },
            dynamic: { views },
        })
        const fetchHttpClient: TableHttpClient = {
            async request<TResponse = unknown>(
                input: TableHttpRequest,
            ): Promise<TableHttpResponse<TResponse>> {
                fetchRequests.push(input)
                const refreshPayload: TableRefreshPayload = {
                    ...fetchPayload,
                    schema: null,
                }
                return { status: 200, headers: {}, data: refreshPayload as TResponse }
            },
        }
        const fetchTransport = createFetchTransport({ httpClient: fetchHttpClient })
        const { table: fetchTable } = createScopedTable(fetchPayload, {
            transport: fetchTransport,
            httpClient: fetchHttpClient,
            syncUrl: false,
        })

        // Re-applying active view with stale per_page=50 keeps exact key & skips redundant GET
        fetchTable.applyView('view_stale_50')
        await flushPromises()
        expect(fetchTable.queryState.value.per_page).toBe(15)
        expect(serializeQueryStateKey(fetchTable.queryState.value)).toBe(
            serializeQueryStateKey(fetchPayload.state),
        )
        expect(fetchRequests).toHaveLength(0)

        fetchTable.applyView('view_grid_stale')
        await flushPromises()
        expect(fetchTable.queryState.value.mode).toBe('grid')
        expect(fetchTable.queryState.value.per_page).toBe(15)
        expect(serializeQueryStateKey(fetchTable.queryState.value)).toBe(
            serializeQueryStateKey({
                ...fetchPayload.state,
                view: 'view_grid_stale',
                mode: 'grid',
                per_page: 15,
            }),
        )
        expect(fetchRequests).toHaveLength(1)
        expect(fetchRequests[0]?.url).toContain('mode=grid')
        expect(fetchRequests[0]?.url).not.toContain('page=')
        expect(fetchRequests[0]?.url).not.toContain('per_page=')
        expect(fetchRequests[0]?.url).not.toContain('cursor=')

        fetchTable.applyView(null)
        await flushPromises()
        expect(fetchTable.queryState.value.view).toBeNull()
        expect(fetchTable.queryState.value.per_page).toBe(15)
        expect(normalizeQueryStateForKey(fetchTable.queryState.value).per_page).toBe(15)
        expect(serializeQueryStateKey(fetchTable.queryState.value)).toBe(
            serializeQueryStateKey({
                ...fetchPayload.state,
                view: null,
                mode: 'grid',
                per_page: 15,
            }),
        )
        expect(fetchRequests).toHaveLength(2)
        expect(fetchRequests[1]?.url).not.toContain('page=')
        expect(fetchRequests[1]?.url).not.toContain('per_page=')
        expect(fetchRequests[1]?.url).not.toContain('cursor=')
    })
})

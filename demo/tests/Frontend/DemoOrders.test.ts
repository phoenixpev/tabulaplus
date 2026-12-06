import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent } from 'vue'
import { TabulaPlugin, type TableInitialPayload, type TableRow } from '@tabula'
import {
    createColumnSchema,
    createFilterSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '@tabula/testing'
import DemoOrdersPage from '@/Pages/Demo/Orders.vue'
import type { DemoOrderCells, DemoOrdersShowcaseState } from '@/types/demo'
import type { OrderCategory, OrderStatus } from '@/types/orders'

const inertiaMocks = vi.hoisted(() => ({
    post: vi.fn(),
    get: vi.fn(),
    replace: vi.fn(),
    push: vi.fn(),
    reload: vi.fn(),
}))

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({
        name: 'InertiaHeadStub',
        props: {
            title: {
                type: String,
                default: '',
            },
        },
        setup() {
            return () => null
        },
    }),
    router: {
        post: inertiaMocks.post,
        get: inertiaMocks.get,
        replace: inertiaMocks.replace,
        push: inertiaMocks.push,
        reload: inertiaMocks.reload,
    },
}))

function makeOrderRow(
    id: number,
    overrides: {
        cells?: Partial<DemoOrderCells>
        meta?: Record<string, unknown>
    } = {},
): TableRow<DemoOrderCells> {
    const currency = typeof overrides.meta?.['currency'] === 'string' ? overrides.meta['currency'] : 'USD'

    return createTableRow<DemoOrderCells>(
        {
            _key: String(id),
            cells: {
                order_number: `ORD-${String(id).padStart(4, '0')}`,
                customer_name: `Customer ${id}`,
                status: 'completed' satisfies OrderStatus,
                category: 'electronics' satisfies OrderCategory,
                amount_cents: 12500 + id * 100,
                items_count: 3,
                is_priority: id % 2 === 1,
                shipped_at: id % 3 === 0 ? null : '2026-11-16T10:00:00Z',
                ordered_at: '2026-11-15T14:30:00Z',
                ...overrides.cells,
            },
            _component_props: {
                amount_cents: {
                    currency,
                    in_cents: true,
                },
            },
            meta: {
                customer_email: `customer${id}@example.com`,
                currency,
                team_name: 'Core Platform',
                ...overrides.meta,
            },
        },
        id - 1,
    )
}

function makeOrdersPayload(
    rows: TableRow<DemoOrderCells>[],
    showcase: DemoOrdersShowcaseState,
    overrides: { total?: number; page?: number } = {},
): TableInitialPayload<DemoOrderCells> {
    const page = overrides.page ?? 1
    const total = overrides.total ?? rows.length

    return createTablePayload<DemoOrderCells>({
        schema: {
            name: 'orders',
            inertia_prop: 'ordersTable',
            transport: showcase.transport_mode,
            pagination_mode: showcase.pagination_mode,
            count_strategy: showcase.count_strategy,
            url_history_mode: showcase.url_history_mode,
            per_page_options: [10, 25, 50],
            default_per_page: 10,
            default_sort: [{ column: 'ordered_at', direction: 'desc' }],
            capabilities: {
                multi_sort: true,
                max_sort_columns: 3,
                highlight_search: true,
            },
        },
        columns: [
            createColumnSchema({
                key: 'order_number',
                label: 'Order #',
                sortable: true,
                searchable: true,
                component: { name: 'tabula:text', props: { monospace: true }, interactions: [] },
            }),
            createColumnSchema({
                key: 'customer_name',
                label: 'Customer',
                sortable: true,
                searchable: true,
                description: 'Primary order contact',
            }),
            createColumnSchema({
                key: 'status',
                label: 'Status',
                sortable: true,
                component: { name: 'tabula:badge', props: {}, interactions: [] },
            }),
            createColumnSchema({ key: 'category', label: 'Category', sortable: true }),
            createColumnSchema({
                key: 'amount_cents',
                label: 'Amount',
                sortable: true,
                align: 'right',
                component: { name: 'tabula:money', props: { in_cents: true }, interactions: [] },
            }),
            createColumnSchema({
                key: 'items_count',
                label: 'Items',
                sortable: showcase.pagination_mode !== 'cursor',
                component: { name: 'tabula:number', props: {}, interactions: [] },
            }),
            createColumnSchema({
                key: 'is_priority',
                label: 'Priority',
                sortable: showcase.pagination_mode !== 'cursor',
                component: { name: 'tabula:boolean', props: {}, interactions: [] },
            }),
            createColumnSchema({
                key: 'shipped_at',
                label: 'Shipped',
                sortable: true,
                nulls: 'last',
                component: { name: 'tabula:date', props: {}, interactions: [] },
            }),
            createColumnSchema({
                key: 'ordered_at',
                label: 'Ordered',
                sortable: true,
                component: { name: 'tabula:date', props: {}, interactions: [] },
            }),
        ],
        filters: [
            createFilterSchema({
                key: 'status',
                label: 'Status',
                type: 'select',
                options: [
                    { value: 'pending', label: 'Pending' },
                    { value: 'processing', label: 'Processing' },
                    { value: 'completed', label: 'Completed' },
                    { value: 'cancelled', label: 'Cancelled' },
                ],
            }),
        ],
        data: rows,
        state: {
            page,
            per_page: 10,
            sort: [{ column: 'ordered_at', direction: 'desc' }],
        },
        meta:
            showcase.pagination_mode === 'simple'
                ? {
                      mode: 'simple',
                      current_page: page,
                      per_page: 10,
                      from: 1,
                      to: rows.length,
                      has_more: total > rows.length,
                      has_previous: page > 1,
                  }
                : showcase.pagination_mode === 'cursor'
                  ? {
                        mode: 'cursor',
                        per_page: 10,
                        total: null,
                        next_cursor: total > rows.length ? 'cursor-page-2' : null,
                        prev_cursor: null,
                        has_more: total > rows.length,
                        has_previous: false,
                    }
                  : {
                        mode: 'offset',
                        current_page: page,
                        per_page: 10,
                        total,
                        last_page: Math.max(1, Math.ceil(total / 10)),
                        from: 1,
                        to: rows.length,
                        has_more: total > rows.length,
                        has_previous: page > 1,
                    },
        endpoints: {
            page: '/demo/orders',
            get: '/demo/orders/data',
            set: null,
            action: null,
        },
    })
}

function createTestQueryClient(): QueryClient {
    return new QueryClient({
        defaultOptions: {
            queries: {
                staleTime: 30_000,
                retry: false,
                gcTime: Infinity,
                refetchOnWindowFocus: false,
            },
        },
    })
}

describe('Demo/Orders.vue', () => {
    const defaultShowcase: DemoOrdersShowcaseState = {
        pagination_mode: 'offset',
        count_strategy: 'exact',
        transport_mode: 'tanstack-query',
        url_history_mode: 'replace',
    }

    const sampleRows = [
        makeOrderRow(1, {
            cells: {
                order_number: 'ORD-0001',
                customer_name: 'Ada Lovelace',
                status: 'processing',
                amount_cents: 42000,
            },
            meta: {
                customer_email: 'ada@analytical.io',
                currency: 'USD',
            },
        }),
        makeOrderRow(2, {
            cells: {
                order_number: 'ORD-0002',
                customer_name: 'Grace Hopper',
                status: 'completed',
                amount_cents: 12500,
            },
            meta: {
                customer_email: 'grace@compiler.org',
                currency: 'EUR',
            },
        }),
    ]

    beforeEach(() => {
        window.history.replaceState({}, '', '/demo/orders')
        inertiaMocks.post.mockReset()
        inertiaMocks.replace.mockReset()
        inertiaMocks.push.mockReset()
        inertiaMocks.post.mockImplementation((_url, _data, options?: { onFinish?: () => void }) => {
            options?.onFinish?.()
        })
    })

    afterEach(() => {
        vi.unstubAllGlobals()
    })

    it('renders Tabula DataTable with custom status badge and customer email subtitle slots', async () => {
        const queryClient = createTestQueryClient()
        const payload = makeOrdersPayload(sampleRows, defaultShowcase, { total: 25 })
        const transport = createMockTransport<TableRow<DemoOrderCells>>()

        const wrapper = mount(DemoOrdersPage, {
            props: {
                ordersTable: payload,
                showcase: defaultShowcase,
                transport,
            },
            global: {
                plugins: [[VueQueryPlugin, { queryClient }], TabulaPlugin],
            },
        })
        await flushPromises()

        const dataTable = wrapper.get('[data-tabula-table="orders"]')
        expect(dataTable.text()).toContain('ORD-0001')
        expect(dataTable.text()).toContain('Ada Lovelace')
        expect(dataTable.text()).toContain('ada@analytical.io')
        expect(dataTable.text()).toContain('Processing')
        expect(dataTable.text()).toContain('Grace Hopper')
        expect(dataTable.text()).toContain('grace@compiler.org')
        expect(dataTable.text()).toContain('Completed')

        const paginationGroup = wrapper.get('[role="group"][aria-label="Pagination mode"]')
        expect(
            paginationGroup
                .get('button[data-showcase-value="offset"]')
                .attributes('aria-pressed'),
        ).toBe('true')
        expect(
            paginationGroup
                .get('button[data-showcase-value="cursor"]')
                .attributes('aria-pressed'),
        ).toBe('false')

        const countGroup = wrapper.get('[role="group"][aria-label="Count strategy"]')
        expect(
            countGroup.get('button[data-showcase-value="exact"]').attributes('aria-pressed'),
        ).toBe('true')

        const transportGroup = wrapper.get('[role="group"][aria-label="Transport mode"]')
        expect(
            transportGroup
                .get('button[data-showcase-value="tanstack-query"]')
                .attributes('aria-pressed'),
        ).toBe('true')

        const historyGroup = wrapper.get('[role="group"][aria-label="Page history mode"]')
        expect(
            historyGroup.get('button[data-showcase-value="replace"]').attributes('aria-pressed'),
        ).toBe('true')
        expect(
            historyGroup.get('button[data-showcase-value="push"]').attributes('aria-pressed'),
        ).toBe('false')

        wrapper.unmount()
    })

    it('removes cached endpoint queries and posts showcase changes to /demo/orders/showcase', async () => {
        const queryClient = createTestQueryClient()
        const removeQueriesSpy = vi.spyOn(queryClient, 'removeQueries')
        const payload = makeOrdersPayload(sampleRows, defaultShowcase, { total: 25 })

        const wrapper = mount(DemoOrdersPage, {
            props: {
                ordersTable: payload,
                showcase: defaultShowcase,
            },
            global: {
                plugins: [[VueQueryPlugin, { queryClient }], TabulaPlugin],
            },
        })
        await flushPromises()

        await wrapper
            .get('button[data-showcase-group="pagination_mode"][data-showcase-value="cursor"]')
            .trigger('click')

        expect(removeQueriesSpy).toHaveBeenCalledWith({
            queryKey: ['/demo/orders/data'],
        })
        expect(inertiaMocks.post).toHaveBeenCalledWith(
            '/demo/orders/showcase',
            {
                pagination_mode: 'cursor',
                count_strategy: 'exact',
                transport_mode: 'tanstack-query',
                url_history_mode: 'replace',
            },
            expect.objectContaining({
                preserveScroll: true,
            }),
        )

        await wrapper
            .get('button[data-showcase-group="count_strategy"][data-showcase-value="capped"]')
            .trigger('click')

        expect(inertiaMocks.post).toHaveBeenLastCalledWith(
            '/demo/orders/showcase',
            {
                pagination_mode: 'offset',
                count_strategy: 'capped',
                transport_mode: 'tanstack-query',
                url_history_mode: 'replace',
            },
            expect.objectContaining({
                preserveScroll: true,
            }),
        )

        await wrapper
            .get('button[data-showcase-group="transport_mode"][data-showcase-value="fetch"]')
            .trigger('click')

        expect(inertiaMocks.post).toHaveBeenLastCalledWith(
            '/demo/orders/showcase',
            {
                pagination_mode: 'offset',
                count_strategy: 'exact',
                transport_mode: 'fetch',
                url_history_mode: 'replace',
            },
            expect.objectContaining({
                preserveScroll: true,
            }),
        )

        await wrapper
            .get('button[data-showcase-group="url_history_mode"][data-showcase-value="push"]')
            .trigger('click')

        expect(inertiaMocks.post).toHaveBeenLastCalledWith(
            '/demo/orders/showcase',
            {
                pagination_mode: 'offset',
                count_strategy: 'exact',
                transport_mode: 'tanstack-query',
                url_history_mode: 'push',
            },
            expect.objectContaining({
                preserveScroll: true,
            }),
        )

        const postCountBeforeNoop = inertiaMocks.post.mock.calls.length
        await wrapper
            .get('button[data-showcase-group="url_history_mode"][data-showcase-value="replace"]')
            .trigger('click')
        expect(inertiaMocks.post).toHaveBeenCalledTimes(postCountBeforeNoop)

        wrapper.unmount()
    })

    it('works cleanly when mounted without VueQueryPlugin and appends showcase params in fetch httpClient', async () => {
        const cursorCappedFetchShowcase: DemoOrdersShowcaseState = {
            pagination_mode: 'cursor',
            count_strategy: 'capped',
            transport_mode: 'fetch',
            url_history_mode: 'push',
        }
        const initialPayload = makeOrdersPayload(sampleRows, cursorCappedFetchShowcase, {
            total: 25,
        })
        const page2Payload = makeOrdersPayload(
            [
                makeOrderRow(3, {
                    cells: { order_number: 'ORD-0003', customer_name: 'Alan Turing' },
                    meta: { customer_email: 'alan@bletchley.uk', currency: 'USD' },
                }),
            ],
            cursorCappedFetchShowcase,
            { total: 25 },
        )

        const fetchMock = vi.fn<typeof fetch>().mockResolvedValue(
            new Response(JSON.stringify({ ...page2Payload, schema: null }), {
                status: 200,
                headers: { 'Content-Type': 'application/json' },
            }),
        )
        vi.stubGlobal('fetch', fetchMock)

        const wrapper = mount(DemoOrdersPage, {
            props: {
                ordersTable: initialPayload,
                showcase: cursorCappedFetchShowcase,
            },
            global: {
                plugins: [TabulaPlugin],
            },
        })
        await flushPromises()

        expect(wrapper.text()).toContain('Cursor pagination enforces cursor-safe sorting')

        await wrapper.get('button[aria-label="Next"]').trigger('click')
        await flushPromises()

        expect(fetchMock).toHaveBeenCalledTimes(1)
        const requestUrl = String(fetchMock.mock.calls[0]?.[0])
        expect(requestUrl).toContain('pagination_mode=cursor')
        expect(requestUrl).toContain('count_strategy=capped')
        expect(requestUrl).toContain('url_history_mode=push')
        expect(requestUrl).toContain('cursor=cursor-page-2')
        expect(inertiaMocks.push).toHaveBeenCalledTimes(1)
        expect(inertiaMocks.replace).not.toHaveBeenCalled()
        expect(wrapper.text()).toContain('Alan Turing')

        await wrapper
            .get('button[data-showcase-group="pagination_mode"][data-showcase-value="simple"]')
            .trigger('click')

        expect(inertiaMocks.post).toHaveBeenCalledWith(
            '/demo/orders/showcase',
            {
                pagination_mode: 'simple',
                count_strategy: 'capped',
                transport_mode: 'fetch',
                url_history_mode: 'push',
            },
            expect.objectContaining({
                preserveScroll: true,
            }),
        )

        wrapper.unmount()
    })
})

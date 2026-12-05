import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent } from 'vue'
import {
    createColumnSchema,
    createFilterSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '@tabula/testing'
import type { TableInitialPayload, TableRefreshPayload, TableRow } from '@tabula/headless'
import HeadlessPage from '@/Pages/Demo/Headless.vue'
import type { HeadlessOrderCells } from '@/types/demo'
import type { OrderCategory, OrderStatus } from '@/types/orders'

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
        replace: vi.fn(),
        push: vi.fn(),
        get: vi.fn(),
        post: vi.fn(),
        reload: vi.fn(),
    },
}))

function makeHeadlessOrderRow(
    id: number,
    overrides: {
        cells?: Partial<HeadlessOrderCells>
        meta?: Record<string, unknown>
    } = {},
): TableRow<HeadlessOrderCells> {
    const currency = typeof overrides.meta?.['currency'] === 'string' ? overrides.meta['currency'] : 'USD'

    return createTableRow<HeadlessOrderCells>(
        {
            _key: String(id),
            cells: {
                order_number: `ORD-${String(id).padStart(4, '0')}`,
                customer_name: `Customer ${id}`,
                status: 'completed' satisfies OrderStatus,
                category: 'electronics' satisfies OrderCategory,
                items_count: 2 + (id % 5),
                amount_cents: 12500 + id * 100,
                ordered_at: '2026-11-15T14:30:00Z',
                ...overrides.cells,
            },
            meta: {
                customer_email: `customer${id}@example.com`,
                currency,
                ...overrides.meta,
            },
        },
        id - 1,
    )
}

function makeHeadlessPayload(
    rows: TableRow<HeadlessOrderCells>[],
    overrides: {
        page?: number
        per_page?: number
        total?: number
        search?: string
        filters?: Record<string, string>
        sort?: Array<{ column: string; direction: 'asc' | 'desc' }>
    } = {},
): TableInitialPayload<HeadlessOrderCells> {
    const page = overrides.page ?? 1
    const perPage = overrides.per_page ?? 10
    const total = overrides.total ?? rows.length
    const lastPage = Math.max(1, Math.ceil(total / perPage))
    const from = rows.length > 0 ? (page - 1) * perPage + 1 : null
    const to = rows.length > 0 && from !== null ? from + rows.length - 1 : null

    return createTablePayload<HeadlessOrderCells>({
        schema: {
            name: 'headless_orders',
            inertia_prop: 'headlessOrdersTable',
            transport: 'fetch',
            pagination_mode: 'offset',
            per_page_options: [10, 25, 50],
            default_per_page: 10,
            default_sort: [{ column: 'ordered_at', direction: 'desc' }],
            capabilities: {
                multi_sort: false,
                highlight_search: false,
            },
            search: {
                placeholder: 'Search order #, customer, or email...',
                debounce_ms: 250,
                min_length: 1,
                max_length: 100,
            },
        },
        columns: [
            createColumnSchema({ key: 'order_number', label: 'Order #', sortable: true, searchable: true }),
            createColumnSchema({ key: 'customer_name', label: 'Customer', sortable: true, searchable: true }),
            createColumnSchema({ key: 'status', label: 'Status', sortable: true }),
            createColumnSchema({ key: 'category', label: 'Category', sortable: true }),
            createColumnSchema({ key: 'items_count', label: 'Items', sortable: true }),
            createColumnSchema({ key: 'amount_cents', label: 'Amount', sortable: true, align: 'right' }),
            createColumnSchema({ key: 'ordered_at', label: 'Ordered', sortable: true }),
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
            createFilterSchema({
                key: 'category',
                label: 'Category',
                type: 'select',
                options: [
                    { value: 'electronics', label: 'Electronics' },
                    { value: 'software', label: 'Software' },
                    { value: 'furniture', label: 'Furniture' },
                    { value: 'services', label: 'Services' },
                ],
            }),
        ],
        data: rows,
        state: {
            page,
            per_page: perPage,
            search: overrides.search ?? '',
            filters: overrides.filters ?? {},
            sort: overrides.sort ?? [{ column: 'ordered_at', direction: 'desc' }],
        },
        meta: {
            mode: 'offset',
            current_page: page,
            per_page: perPage,
            total,
            last_page: lastPage,
            from,
            to,
            has_more: page < lastPage,
            has_previous: page > 1,
        },
        endpoints: {
            page: '/demo/headless',
            get: '/demo/headless/data',
            set: null,
            action: null,
        },
    })
}

function toRefreshPayload(
    initial: TableInitialPayload<HeadlessOrderCells>,
): TableRefreshPayload<HeadlessOrderCells> {
    return {
        ...initial,
        schema: null,
    }
}

function deferredPromise<T>() {
    let resolve!: (value: T) => void
    let reject!: (reason?: unknown) => void
    const promise = new Promise<T>((res, rej) => {
        resolve = res
        reject = rej
    })
    return { promise, resolve, reject }
}

describe('Demo/Headless.vue', () => {
    const page1Rows = Array.from({ length: 10 }, (_, index) =>
        makeHeadlessOrderRow(index + 1, {
            cells: {
                customer_name: index === 0 ? 'Ada Lovelace' : `Customer ${index + 1}`,
                status: index === 0 ? 'processing' : 'completed',
                amount_cents: index === 0 ? 42000 : index === 1 ? 12500 : 15000 + index * 100,
            },
            meta: {
                customer_email: index === 0 ? 'ada@analytical.io' : `customer${index + 1}@example.com`,
                currency: index === 1 ? 'JPY' : 'USD',
            },
        }),
    )

    const initialPayload = makeHeadlessPayload(page1Rows, { total: 25 })

    beforeEach(() => {
        window.history.replaceState({}, '', '/demo/headless')
    })

    afterEach(() => {
        vi.useRealTimers()
    })

    it('imports only @tabula/headless and renders bespoke markup without DataTable', async () => {
        const sfcSource = readFileSync(
            resolve(process.cwd(), 'resources/js/Pages/Demo/Headless.vue'),
            'utf8',
        )

        expect(sfcSource).toContain("from '@tabula/headless'")
        expect(sfcSource).not.toMatch(/from\s+['"]@tabula['"]/)
        expect(sfcSource).not.toContain('@tabula/components')
        expect(sfcSource).not.toContain('@tabula/cells')
        expect(sfcSource).not.toContain('DataTable')

        const transport = createMockTransport<TableRow<HeadlessOrderCells>>()
        const wrapper = mount(HeadlessPage, {
            props: {
                headlessOrdersTable: initialPayload,
                transport,
            },
        })
        await flushPromises()

        expect(wrapper.find('[data-tabula-table]').exists()).toBe(false)
        expect(wrapper.find('table').exists()).toBe(true)
        expect(wrapper.text()).toContain('ORD-0001')
        expect(wrapper.text()).toContain('Ada Lovelace')
        expect(wrapper.text()).toContain('ada@analytical.io')
        expect(wrapper.text()).toContain('$420.00')
        expect(wrapper.text()).toContain('12,500')
        expect(wrapper.text()).toContain('Showing 1 to 10 of 25')

        const orderedHeader = wrapper
            .findAll('thead th[scope="col"]')
            .find((th) => th.text().includes('Ordered'))
        const customerHeader = wrapper
            .findAll('thead th[scope="col"]')
            .find((th) => th.text().includes('Customer'))

        expect(orderedHeader?.attributes('aria-sort')).toBe('descending')
        expect(customerHeader?.attributes('aria-sort')).toBe('none')

        wrapper.unmount()
    })

    it('debounces live search input and updates rendered rows from transport', async () => {
        vi.useFakeTimers()

        const matchedRow = makeHeadlessOrderRow(99, {
            cells: {
                order_number: 'ORD-0099',
                customer_name: 'Elena Rostova',
                status: 'completed',
            },
            meta: {
                customer_email: 'elena@example.com',
                currency: 'USD',
            },
        })

        const transport = createMockTransport<TableRow<HeadlessOrderCells>>({
            getHandler: ({ state }) =>
                toRefreshPayload(
                    makeHeadlessPayload([matchedRow], {
                        page: 1,
                        search: state.search,
                        total: 1,
                    }),
                ),
        })

        const wrapper = mount(HeadlessPage, {
            props: {
                headlessOrdersTable: initialPayload,
                transport,
            },
        })

        await wrapper.get('#headless-orders-search').setValue('elena')
        await vi.advanceTimersByTimeAsync(200)
        expect(transport.getCalls).toHaveLength(0)

        await vi.advanceTimersByTimeAsync(50)
        await flushPromises()

        expect(transport.getCalls).toHaveLength(1)
        expect(transport.getCalls[0]?.state.search).toBe('elena')
        expect(wrapper.text()).toContain('Elena Rostova')
        expect(wrapper.text()).toContain('ORD-0099')
        expect(wrapper.text()).not.toContain('ORD-0001')

        wrapper.unmount()
    })

    it('filters by status pills and clears status when clicking All', async () => {
        const completedRow = makeHeadlessOrderRow(41, {
            cells: {
                order_number: 'ORD-0041',
                status: 'completed',
            },
        })

        const transport = createMockTransport<TableRow<HeadlessOrderCells>>()
        transport.enqueueGetResponse(
            toRefreshPayload(
                makeHeadlessPayload([completedRow], {
                    filters: { status: 'completed' },
                    total: 1,
                }),
            ),
        )
        transport.enqueueGetResponse(toRefreshPayload(initialPayload))

        const wrapper = mount(HeadlessPage, {
            props: {
                headlessOrdersTable: initialPayload,
                transport,
            },
        })

        const statusGroup = wrapper.get('[role="group"][aria-label="Filter by status"]')
        const allButton = statusGroup.findAll('button').find((btn) => btn.text().trim() === 'All')
        const completedButton = statusGroup
            .findAll('button')
            .find((btn) => btn.text().trim() === 'Completed')

        expect(allButton?.attributes('aria-pressed')).toBe('true')
        expect(completedButton?.attributes('aria-pressed')).toBe('false')

        await completedButton!.trigger('click')
        await flushPromises()

        expect(transport.getCalls).toHaveLength(1)
        expect(transport.getCalls[0]?.state.filters).toEqual({ status: 'completed' })
        expect(completedButton?.attributes('aria-pressed')).toBe('true')
        expect(allButton?.attributes('aria-pressed')).toBe('false')
        expect(wrapper.text()).toContain('ORD-0041')

        await allButton!.trigger('click')
        await flushPromises()

        expect(transport.getCalls).toHaveLength(2)
        expect(transport.getCalls[1]?.state.filters).toEqual({})
        expect(allButton?.attributes('aria-pressed')).toBe('true')

        wrapper.unmount()
    })

    it('toggles column sorting and updates aria-sort attributes', async () => {
        const descRow = makeHeadlessOrderRow(8, {
            cells: { order_number: 'ORD-0008', amount_cents: 99500 },
        })
        const ascRow = makeHeadlessOrderRow(7, {
            cells: { order_number: 'ORD-0007', amount_cents: 500 },
        })

        const transport = createMockTransport<TableRow<HeadlessOrderCells>>()
        transport.enqueueGetResponse(
            toRefreshPayload(
                makeHeadlessPayload([descRow], {
                    sort: [{ column: 'amount_cents', direction: 'desc' }],
                    total: 25,
                }),
            ),
        )
        transport.enqueueGetResponse(
            toRefreshPayload(
                makeHeadlessPayload([ascRow], {
                    sort: [{ column: 'amount_cents', direction: 'asc' }],
                    total: 25,
                }),
            ),
        )

        const wrapper = mount(HeadlessPage, {
            props: {
                headlessOrdersTable: initialPayload,
                transport,
            },
        })

        const amountButton = wrapper
            .findAll('thead th button')
            .find((button) => button.text().includes('Amount'))
        expect(amountButton).toBeDefined()

        await amountButton!.trigger('click')
        await flushPromises()

        expect(transport.getCalls[0]?.state.sort).toEqual([
            { column: 'amount_cents', direction: 'desc' },
        ])
        const getAmountHeader = () =>
            wrapper.findAll('thead th[scope="col"]').find((th) => th.text().includes('Amount'))
        expect(getAmountHeader()?.attributes('aria-sort')).toBe('descending')
        expect(wrapper.text()).toContain('ORD-0008')

        await amountButton!.trigger('click')
        await flushPromises()

        expect(transport.getCalls[1]?.state.sort).toEqual([
            { column: 'amount_cents', direction: 'asc' },
        ])
        expect(getAmountHeader()?.attributes('aria-sort')).toBe('ascending')
        expect(wrapper.text()).toContain('ORD-0007')

        wrapper.unmount()
    })

    it('supports pagination controls, fetching indicator, error retry, and resetAll', async () => {
        vi.useFakeTimers()

        const page2Rows = Array.from({ length: 10 }, (_, index) =>
            makeHeadlessOrderRow(index + 11),
        )
        const pendingPage2 = deferredPromise<TableRefreshPayload<HeadlessOrderCells>>()

        const transport = createMockTransport<TableRow<HeadlessOrderCells>>({
            getHandler: ({ state }) => {
                if (state.page === 2 && transport.getCalls.length === 1) {
                    return pendingPage2.promise
                }
                if (state.page === 1 && state.filters['status'] === 'cancelled') {
                    if (transport.getCalls.filter((call) => call.state.filters['status'] === 'cancelled').length === 1) {
                        return Promise.reject(new Error('Gateway timeout'))
                    }
                    return toRefreshPayload(
                        makeHeadlessPayload([makeHeadlessOrderRow(50, { cells: { order_number: 'ORD-0050', status: 'cancelled' } })], {
                            page: 1,
                            filters: { status: 'cancelled' },
                            total: 1,
                        }),
                    )
                }
                return toRefreshPayload(initialPayload)
            },
        })

        const wrapper = mount(HeadlessPage, {
            props: {
                headlessOrdersTable: initialPayload,
                transport,
            },
        })

        const nextBtn = wrapper.get('button[aria-label="Next page"]')
        const prevBtn = wrapper.get('button[aria-label="Previous page"]')
        expect(prevBtn.attributes('disabled')).toBeDefined()
        expect(nextBtn.attributes('disabled')).toBeUndefined()

        await nextBtn.trigger('click')
        await flushPromises()

        expect(wrapper.text()).toContain('Fetching')

        pendingPage2.resolve(
            toRefreshPayload(makeHeadlessPayload(page2Rows, { page: 2, total: 25 })),
        )
        await flushPromises()

        expect(wrapper.text()).toContain('ORD-0011')
        expect(wrapper.text()).toContain('Page 2 of 3')
        expect(prevBtn.attributes('disabled')).toBeUndefined()

        // Go back to page 1 via Previous
        await prevBtn.trigger('click')
        await flushPromises()
        expect(wrapper.text()).toContain('ORD-0001')

        // Trigger error and retry
        const statusGroup = wrapper.get('[role="group"][aria-label="Filter by status"]')
        await statusGroup.findAll('button').find((b) => b.text().trim() === 'Cancelled')!.trigger('click')
        await flushPromises()

        const alert = wrapper.get('[role="alert"]')
        expect(alert.text()).toContain('Gateway timeout')

        await alert.get('button').trigger('click')
        await flushPromises()
        expect(wrapper.find('[role="alert"]').exists()).toBe(false)
        expect(wrapper.text()).toContain('ORD-0050')

        await wrapper.get('[data-testid="headless-reset"]').trigger('click')
        await flushPromises()

        const lastCall = transport.getCalls[transport.getCalls.length - 1]
        expect(lastCall?.state.filters).toEqual({})
        expect(lastCall?.state.search).toBe('')
        expect(lastCall?.state.page).toBe(1)
        expect(lastCall?.state.sort).toEqual([{ column: 'ordered_at', direction: 'desc' }])
        expect(wrapper.text()).toContain('ORD-0001')

        wrapper.unmount()
    })
})

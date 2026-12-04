import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent } from 'vue'
import OrdersIndex from '@/Pages/Orders/Index.vue'
import type {
    OrderFilterOptions,
    OrderRecord,
    OrdersQueryResponse,
    OrdersQueryState,
} from '@/types/orders'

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
}))

const filterOptions: OrderFilterOptions = {
    statuses: [
        { value: 'pending', label: 'Pending' },
        { value: 'processing', label: 'Processing' },
        { value: 'completed', label: 'Completed' },
        { value: 'cancelled', label: 'Cancelled' },
    ],
    categories: [
        { value: 'electronics', label: 'Electronics' },
        { value: 'software', label: 'Software' },
        { value: 'furniture', label: 'Furniture' },
        { value: 'services', label: 'Services' },
    ],
    per_page_options: [10, 25, 50],
}

function makeOrder(id: number, overrides: Partial<OrderRecord> = {}): OrderRecord {
    return {
        id,
        order_number: `ORD-${String(id).padStart(4, '0')}`,
        customer_name: `Customer ${id}`,
        customer_email: `customer${id}@example.com`,
        category: 'electronics',
        status: 'completed',
        items_count: 2,
        amount_cents: 12500 + id * 100,
        ordered_at: '2026-11-15T14:30:00+00:00',
        ...overrides,
    }
}

function makeResponse(
    rows: OrderRecord[],
    queryOverrides: Partial<OrdersQueryState> = {},
    metaOverrides: Partial<OrdersQueryResponse['meta']> = {},
): OrdersQueryResponse {
    const query: OrdersQueryState = {
        page: 1,
        per_page: 10,
        sort: 'ordered_at',
        direction: 'desc',
        search: '',
        status: '',
        category: '',
        ...queryOverrides,
    }

    const total = metaOverrides.total ?? rows.length
    const lastPage = metaOverrides.last_page ?? Math.max(1, Math.ceil(total / query.per_page))
    const from =
        metaOverrides.from !== undefined
            ? metaOverrides.from
            : rows.length > 0
              ? (query.page - 1) * query.per_page + 1
              : null
    const to =
        metaOverrides.to !== undefined
            ? metaOverrides.to
            : rows.length > 0 && from !== null
              ? from + rows.length - 1
              : null

    return {
        data: rows,
        meta: {
            current_page: query.page,
            per_page: query.per_page,
            total,
            last_page: lastPage,
            from,
            to,
        },
        query,
    }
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

function mountOrdersPage(
    initialData: OrdersQueryResponse,
    options: { attachTo?: HTMLElement } = {},
) {
    const queryClient = createTestQueryClient()
    return mount(OrdersIndex, {
        props: {
            initialData,
            filterOptions,
        },
        ...(options.attachTo ? { attachTo: options.attachTo } : {}),
        global: {
            plugins: [[VueQueryPlugin, { queryClient }]],
        },
    })
}

function jsonResponse(payload: unknown, status = 200): Response {
    return new Response(JSON.stringify(payload), {
        status,
        headers: { 'Content-Type': 'application/json' },
    })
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

describe('Orders/Index.vue', () => {
    const page1Rows = Array.from({ length: 10 }, (_, idx) =>
        makeOrder(idx + 1, {
            customer_name: idx === 0 ? 'Ada Lovelace' : `Customer ${idx + 1}`,
            customer_email: idx === 0 ? 'ada@analytical.io' : `customer${idx + 1}@example.com`,
            amount_cents: idx === 0 ? 42000 : 10000 + idx * 500,
            status: idx === 0 ? 'processing' : 'completed',
        }),
    )

    const initialPage1 = makeResponse(page1Rows, {}, { total: 25, last_page: 3, from: 1, to: 10 })

    let fetchMock: ReturnType<typeof vi.fn<typeof fetch>>

    beforeEach(() => {
        window.history.replaceState({ inertia: 'initial-state' }, '', '/')
        fetchMock = vi.fn<typeof fetch>()
        vi.stubGlobal('fetch', fetchMock)
    })

    afterEach(() => {
        vi.useRealTimers()
        vi.unstubAllGlobals()
    })

    it('seeds initial cache from Inertia props without triggering a mount fetch', async () => {
        const wrapper = mountOrdersPage(initialPage1)
        await flushPromises()

        expect(fetchMock).not.toHaveBeenCalled()
        expect(wrapper.text()).toContain('ORD-0001')
        expect(wrapper.text()).toContain('Ada Lovelace')
        expect(wrapper.text()).toContain('ada@analytical.io')
        expect(wrapper.text()).toContain('$420.00')
        expect(wrapper.text()).toContain('Showing 1 to 10 of 25 orders')

        const headers = wrapper.findAll('th[scope="col"]')
        const orderedHeader = headers.find((th) => th.text().includes('Ordered'))
        const customerHeader = headers.find((th) => th.text().includes('Customer'))

        expect(orderedHeader?.attributes('aria-sort')).toBe('descending')
        expect(customerHeader?.attributes('aria-sort')).toBe('none')

        wrapper.unmount()
    })

    it('debounces search input by 250ms, keeps previous rows while updating, and resets page to 1', async () => {
        vi.useFakeTimers()

        const page2Rows = Array.from({ length: 10 }, (_, idx) => makeOrder(idx + 11))
        const page2Response = makeResponse(
            page2Rows,
            { page: 2 },
            { total: 25, last_page: 3, from: 11, to: 20 },
        )

        const pendingSearch = deferredPromise<Response>()
        fetchMock
            .mockResolvedValueOnce(jsonResponse(page2Response))
            .mockReturnValueOnce(pendingSearch.promise)

        const wrapper = mountOrdersPage(initialPage1)

        await wrapper.get('button[aria-label="Next page"]').trigger('click')
        await flushPromises()
        expect(wrapper.text()).toContain('ORD-0011')
        expect(window.location.search).toBe('?page=2')

        await wrapper.get('#orders-search').setValue('elena')
        await vi.advanceTimersByTimeAsync(200)
        expect(fetchMock).toHaveBeenCalledTimes(1)

        await vi.advanceTimersByTimeAsync(50)
        await flushPromises()

        expect(fetchMock).toHaveBeenCalledTimes(2)
        const [requestUrl, requestInit] = fetchMock.mock.calls[1]
        expect(String(requestUrl)).toBe(
            '/api/orders?page=1&per_page=10&sort=ordered_at&direction=desc&search=elena',
        )
        expect(requestInit?.headers).toEqual({ Accept: 'application/json' })

        // Existing page 2 rows stay mounted while placeholder data is active.
        expect(wrapper.text()).toContain('ORD-0011')
        expect(wrapper.text()).toContain('Updating…')

        const searchMatch = makeOrder(99, {
            order_number: 'ORD-0099',
            customer_name: 'Elena Rostova',
            customer_email: 'elena@example.com',
        })
        pendingSearch.resolve(
            jsonResponse(
                makeResponse([searchMatch], { page: 1, search: 'elena' }, { total: 1, last_page: 1 }),
            ),
        )
        await flushPromises()

        expect(wrapper.text()).toContain('Elena Rostova')
        expect(wrapper.text()).not.toContain('ORD-0011')
        expect(window.location.search).toBe('?search=elena')

        wrapper.unmount()
    })

    it('filters by status and category while preserving history state', async () => {
        const replaceStateSpy = vi.spyOn(window.history, 'replaceState')

        const statusMatch = makeOrder(41, {
            order_number: 'ORD-0041',
            status: 'completed',
            category: 'furniture',
        })
        const combinedMatch = makeOrder(42, {
            order_number: 'ORD-0042',
            status: 'completed',
            category: 'electronics',
        })

        fetchMock
            .mockResolvedValueOnce(
                jsonResponse(
                    makeResponse(
                        [statusMatch],
                        { page: 1, status: 'completed' },
                        { total: 1, last_page: 1 },
                    ),
                ),
            )
            .mockResolvedValueOnce(
                jsonResponse(
                    makeResponse(
                        [combinedMatch],
                        { page: 1, status: 'completed', category: 'electronics' },
                        { total: 1, last_page: 1 },
                    ),
                ),
            )

        const wrapper = mountOrdersPage(initialPage1)

        await wrapper.get('#orders-status').setValue('completed')
        await flushPromises()

        expect(String(fetchMock.mock.calls[0][0])).toBe(
            '/api/orders?page=1&per_page=10&sort=ordered_at&direction=desc&status=completed',
        )
        expect(wrapper.text()).toContain('ORD-0041')
        expect(replaceStateSpy).toHaveBeenLastCalledWith(
            { inertia: 'initial-state' },
            '',
            '/?status=completed',
        )

        await wrapper.get('#orders-category').setValue('electronics')
        await flushPromises()

        expect(String(fetchMock.mock.calls[1][0])).toBe(
            '/api/orders?page=1&per_page=10&sort=ordered_at&direction=desc&status=completed&category=electronics',
        )
        expect(wrapper.text()).toContain('ORD-0042')
        expect(window.location.search).toBe('?status=completed&category=electronics')

        wrapper.unmount()
    })

    it('toggles single-column sorting and updates aria-sort attributes', async () => {
        const ascOrder = makeOrder(7, { order_number: 'ORD-0007', amount_cents: 500 })
        const descOrder = makeOrder(8, { order_number: 'ORD-0008', amount_cents: 99500 })

        fetchMock
            .mockResolvedValueOnce(
                jsonResponse(
                    makeResponse(
                        [ascOrder],
                        { page: 1, sort: 'amount_cents', direction: 'asc' },
                        { total: 25, last_page: 3, from: 1, to: 1 },
                    ),
                ),
            )
            .mockResolvedValueOnce(
                jsonResponse(
                    makeResponse(
                        [descOrder],
                        { page: 1, sort: 'amount_cents', direction: 'desc' },
                        { total: 25, last_page: 3, from: 1, to: 1 },
                    ),
                ),
            )

        const wrapper = mountOrdersPage(initialPage1)

        const amountButton = wrapper
            .findAll('thead th button')
            .find((button) => button.text().includes('Amount'))
        expect(amountButton).toBeDefined()

        await amountButton!.trigger('click')
        await flushPromises()

        expect(String(fetchMock.mock.calls[0][0])).toBe(
            '/api/orders?page=1&per_page=10&sort=amount_cents&direction=asc',
        )
        const amountHeader = () =>
            wrapper.findAll('th[scope="col"]').find((th) => th.text().includes('Amount'))
        const orderedHeader = () =>
            wrapper.findAll('th[scope="col"]').find((th) => th.text().includes('Ordered'))

        expect(amountHeader()?.attributes('aria-sort')).toBe('ascending')
        expect(orderedHeader()?.attributes('aria-sort')).toBe('none')
        expect(wrapper.text()).toContain('ORD-0007')

        await amountButton!.trigger('click')
        await flushPromises()

        expect(String(fetchMock.mock.calls[1][0])).toBe(
            '/api/orders?page=1&per_page=10&sort=amount_cents&direction=desc',
        )
        expect(amountHeader()?.attributes('aria-sort')).toBe('descending')
        expect(wrapper.text()).toContain('ORD-0008')

        wrapper.unmount()
    })

    it('supports pagination controls and resets page to 1 when page size changes', async () => {
        const page2Rows = Array.from({ length: 10 }, (_, idx) => makeOrder(idx + 11))
        const perPage25Rows = Array.from({ length: 25 }, (_, idx) => makeOrder(idx + 1))

        fetchMock
            .mockResolvedValueOnce(
                jsonResponse(
                    makeResponse(
                        page2Rows,
                        { page: 2, per_page: 10 },
                        { total: 25, last_page: 3, from: 11, to: 20 },
                    ),
                ),
            )
            .mockResolvedValueOnce(
                jsonResponse(
                    makeResponse(
                        perPage25Rows,
                        { page: 1, per_page: 25 },
                        { total: 25, last_page: 1, from: 1, to: 25 },
                    ),
                ),
            )

        const wrapper = mountOrdersPage(initialPage1)

        await wrapper.get('button[aria-label="Next page"]').trigger('click')
        await flushPromises()

        expect(String(fetchMock.mock.calls[0][0])).toBe(
            '/api/orders?page=2&per_page=10&sort=ordered_at&direction=desc',
        )
        expect(wrapper.text()).toContain('Showing 11 to 20 of 25 orders')
        expect(wrapper.text()).toContain('Page 2 of 3')

        await wrapper.get('#orders-per-page').setValue('25')
        await flushPromises()

        expect(String(fetchMock.mock.calls[1][0])).toBe(
            '/api/orders?page=1&per_page=25&sort=ordered_at&direction=desc',
        )
        expect(wrapper.text()).toContain('Showing 1 to 25 of 25 orders')
        expect(wrapper.text()).toContain('Page 1 of 1')

        wrapper.unmount()
    })

    it('supports First, Previous, and Last pagination buttons and Clear search button', async () => {
        vi.useFakeTimers()

        const page3Rows = Array.from({ length: 5 }, (_, idx) => makeOrder(idx + 21))
        const page2Rows = Array.from({ length: 10 }, (_, idx) => makeOrder(idx + 11))

        fetchMock
            .mockResolvedValueOnce(
                jsonResponse(
                    makeResponse(
                        page3Rows,
                        { page: 3, per_page: 10 },
                        { total: 25, last_page: 3, from: 21, to: 25 },
                    ),
                ),
            )
            .mockResolvedValueOnce(
                jsonResponse(
                    makeResponse(
                        page2Rows,
                        { page: 2, per_page: 10 },
                        { total: 25, last_page: 3, from: 11, to: 20 },
                    ),
                ),
            )
            .mockResolvedValueOnce(
                jsonResponse(
                    makeResponse(
                        [makeOrder(50, { order_number: 'ORD-0050' })],
                        { page: 1, search: 'alpha' },
                        { total: 1, last_page: 1 },
                    ),
                ),
            )

        const wrapper = mountOrdersPage(initialPage1)

        await wrapper.get('button[aria-label="Last page"]').trigger('click')
        await flushPromises()
        expect(wrapper.text()).toContain('ORD-0021')
        expect(wrapper.text()).toContain('Page 3 of 3')

        await wrapper.get('button[aria-label="Previous page"]').trigger('click')
        await flushPromises()
        expect(wrapper.text()).toContain('ORD-0011')
        expect(wrapper.text()).toContain('Page 2 of 3')

        await wrapper.get('button[aria-label="First page"]').trigger('click')
        await flushPromises()
        // Page 1 comes straight from seeded TanStack Query cache without extra fetch.
        expect(fetchMock).toHaveBeenCalledTimes(2)
        expect(wrapper.text()).toContain('ORD-0001')

        await wrapper.get('#orders-search').setValue('alpha')
        await vi.advanceTimersByTimeAsync(250)
        await flushPromises()
        expect(wrapper.text()).toContain('ORD-0050')

        await wrapper.get('button[aria-label="Clear search"]').trigger('click')
        await vi.advanceTimersByTimeAsync(250)
        await flushPromises()
        expect(wrapper.text()).toContain('ORD-0001')
        expect(window.location.search).toBe('')

        wrapper.unmount()
    })

    it('renders empty state with Clear filters button and restores initial rows on click', async () => {
        const emptyResponse = makeResponse(
            [],
            { page: 1, status: 'cancelled' },
            { total: 0, last_page: 1, from: null, to: null },
        )
        fetchMock.mockResolvedValueOnce(jsonResponse(emptyResponse))

        const wrapper = mountOrdersPage(initialPage1)

        await wrapper.get('#orders-status').setValue('cancelled')
        await flushPromises()

        expect(wrapper.text()).toContain('No matching orders')
        expect(wrapper.text()).toContain('Showing 0 orders')

        const clearButtons = wrapper
            .findAll('button')
            .filter((button) => button.text().includes('Clear filters'))
        expect(clearButtons.length).toBeGreaterThan(0)

        await clearButtons[clearButtons.length - 1].trigger('click')
        await flushPromises()

        // Restores cached initial page 1 immediately without discarding rows.
        expect(wrapper.text()).toContain('ORD-0001')
        expect(wrapper.text()).toContain('Showing 1 to 10 of 25 orders')
        expect(window.location.search).toBe('')

        wrapper.unmount()
    })

    it('shows error alert with Retry button on failure while preserving existing rows', async () => {
        const page2Rows = [makeOrder(15, { order_number: 'ORD-0015', customer_name: 'Grace Hopper' })]

        fetchMock
            .mockResolvedValueOnce(jsonResponse({ message: 'Database temporarily unavailable' }, 500))
            .mockResolvedValueOnce(
                jsonResponse(
                    makeResponse(
                        page2Rows,
                        { page: 2, per_page: 10 },
                        { total: 25, last_page: 3, from: 11, to: 20 },
                    ),
                ),
            )

        const wrapper = mountOrdersPage(initialPage1)

        await wrapper.get('button[aria-label="Next page"]').trigger('click')
        await flushPromises()

        const alert = wrapper.get('[role="alert"]')
        expect(alert.text()).toContain('Unable to refresh orders')
        expect(alert.text()).toContain('Database temporarily unavailable')
        // Existing cached page 1 rows remain visible during error state.
        expect(wrapper.text()).toContain('ORD-0001')

        await alert.get('button').trigger('click')
        await flushPromises()

        expect(fetchMock).toHaveBeenCalledTimes(2)
        expect(wrapper.find('[role="alert"]').exists()).toBe(false)
        expect(wrapper.text()).toContain('Grace Hopper')

        wrapper.unmount()
    })

    it('retains the newly selected per-page value while the request is in flight or fails', async () => {
        const pendingPerPage25 = deferredPromise<Response>()
        const perPage25Rows = Array.from({ length: 25 }, (_, idx) => makeOrder(idx + 1))

        fetchMock
            .mockReturnValueOnce(pendingPerPage25.promise)
            .mockResolvedValueOnce(jsonResponse({ message: 'Upstream timeout' }, 500))

        const wrapper = mountOrdersPage(initialPage1)
        const perPageSelect = wrapper.get('#orders-per-page')
        expect((perPageSelect.element as HTMLSelectElement).value).toBe('10')

        await perPageSelect.setValue('25')
        await flushPromises()

        expect(fetchMock).toHaveBeenCalledTimes(1)
        expect(String(fetchMock.mock.calls[0][0])).toBe(
            '/api/orders?page=1&per_page=25&sort=ordered_at&direction=desc',
        )
        expect(wrapper.text()).toContain('Updating…')
        expect((perPageSelect.element as HTMLSelectElement).value).toBe('25')

        pendingPerPage25.resolve(
            jsonResponse(
                makeResponse(
                    perPage25Rows,
                    { page: 1, per_page: 25 },
                    { total: 25, last_page: 1, from: 1, to: 25 },
                ),
            ),
        )
        await flushPromises()

        expect((perPageSelect.element as HTMLSelectElement).value).toBe('25')
        expect(wrapper.text()).toContain('Showing 1 to 25 of 25 orders')

        await perPageSelect.setValue('50')
        await flushPromises()

        expect(fetchMock).toHaveBeenCalledTimes(2)
        expect(wrapper.find('[role="alert"]').exists()).toBe(true)
        expect((perPageSelect.element as HTMLSelectElement).value).toBe('50')

        wrapper.unmount()
    })

    it('moves focus to #orders-search when Clear search or toolbar Clear filters is clicked', async () => {
        vi.useFakeTimers()

        fetchMock
            .mockResolvedValueOnce(
                jsonResponse(
                    makeResponse(
                        [makeOrder(50, { order_number: 'ORD-0050' })],
                        { page: 1, search: 'alpha' },
                        { total: 1, last_page: 1 },
                    ),
                ),
            )
            .mockResolvedValueOnce(
                jsonResponse(
                    makeResponse(
                        [makeOrder(41, { order_number: 'ORD-0041', status: 'completed' })],
                        { page: 1, status: 'completed' },
                        { total: 1, last_page: 1 },
                    ),
                ),
            )

        const wrapper = mountOrdersPage(initialPage1, { attachTo: document.body })

        try {
            await wrapper.get('#orders-search').setValue('alpha')
            await vi.advanceTimersByTimeAsync(250)
            await flushPromises()

            const clearSearchButton = wrapper.get('button[aria-label="Clear search"]')
            ;(clearSearchButton.element as HTMLButtonElement).focus()
            expect(document.activeElement).toBe(clearSearchButton.element)

            await clearSearchButton.trigger('click')
            await flushPromises()

            expect(wrapper.find('button[aria-label="Clear search"]').exists()).toBe(false)
            expect(document.activeElement).toBe(wrapper.get('#orders-search').element)

            await vi.advanceTimersByTimeAsync(250)
            await flushPromises()
            expect(wrapper.text()).toContain('ORD-0001')

            await wrapper.get('#orders-status').setValue('completed')
            await flushPromises()
            expect(wrapper.find('tbody button').exists()).toBe(false)

            const toolbarClearButton = wrapper
                .findAll('button')
                .find((button) => button.text().trim() === 'Clear filters')
            expect(toolbarClearButton).toBeDefined()

            ;(toolbarClearButton!.element as HTMLButtonElement).focus()
            expect(document.activeElement).toBe(toolbarClearButton!.element)

            await toolbarClearButton!.trigger('click')
            await flushPromises()

            expect(
                wrapper.findAll('button').filter((button) => button.text().trim() === 'Clear filters'),
            ).toHaveLength(0)
            expect(document.activeElement).toBe(wrapper.get('#orders-search').element)
        } finally {
            wrapper.unmount()
        }
    })

    it('moves focus to #orders-search when empty-state Clear filters is clicked', async () => {
        fetchMock.mockResolvedValueOnce(
            jsonResponse(
                makeResponse(
                    [],
                    { page: 1, status: 'cancelled' },
                    { total: 0, last_page: 1, from: null, to: null },
                ),
            ),
        )

        const wrapper = mountOrdersPage(initialPage1, { attachTo: document.body })

        try {
            await wrapper.get('#orders-status').setValue('cancelled')
            await flushPromises()

            const emptyStateClearButton = wrapper.get('tbody button')
            expect(emptyStateClearButton.text().trim()).toBe('Clear filters')

            ;(emptyStateClearButton.element as HTMLButtonElement).focus()
            expect(document.activeElement).toBe(emptyStateClearButton.element)

            await emptyStateClearButton.trigger('click')
            await flushPromises()

            expect(wrapper.find('tbody button').exists()).toBe(false)
            expect(wrapper.text()).toContain('ORD-0001')
            expect(document.activeElement).toBe(wrapper.get('#orders-search').element)
        } finally {
            wrapper.unmount()
        }
    })
})

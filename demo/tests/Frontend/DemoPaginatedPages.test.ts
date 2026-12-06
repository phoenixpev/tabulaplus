import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, nextTick } from 'vue'
import { TabulaPlugin, type TableInitialPayload, type TableRow } from '@tabula'
import {
    createColumnSchema,
    createFilterSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '@tabula/testing'
import PaginatedPagesPage, {
    resetPaginatedPagesShowcaseState,
} from '@/Pages/Demo/PaginatedPages.vue'
import type { DemoPaginatedPagesMode, TabulaCellRecord } from '@/types/demo'
import type { OrderCategory, OrderStatus } from '@/types/orders'
import type { PaginatedPagesOrdersTableCells } from '@/types/tabula'

type PaginatedPagesCells = TabulaCellRecord<PaginatedPagesOrdersTableCells>

interface NavigateEventPayload {
    detail?: {
        type?: 'initial' | 'visit' | 'history'
        page?: {
            url?: string
        }
    }
}

const inertiaMocks = vi.hoisted(() => ({
    post: vi.fn(),
    get: vi.fn(),
    replace: vi.fn(),
    push: vi.fn(),
    reload: vi.fn(),
    navigateUnsubscribe: vi.fn(),
    navigateCallbacks: new Set<(event: NavigateEventPayload) => void>(),
    on: vi.fn((eventName: string, callback: (event: NavigateEventPayload) => void) => {
        if (eventName === 'navigate') {
            inertiaMocks.navigateCallbacks.add(callback)
        }
        return () => {
            inertiaMocks.navigateCallbacks.delete(callback)
            inertiaMocks.navigateUnsubscribe()
        }
    }),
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
        on: inertiaMocks.on,
    },
}))

function makeOrderRow(
    id: number,
    overrides: {
        cells?: Partial<PaginatedPagesCells>
        meta?: Record<string, unknown>
    } = {},
): TableRow<PaginatedPagesCells> {
    const currency = typeof overrides.meta?.['currency'] === 'string' ? overrides.meta['currency'] : 'USD'

    return createTableRow<PaginatedPagesCells>(
        {
            _key: String(id),
            _selectable: true,
            cells: {
                order_number: `ORD-${String(id).padStart(4, '0')}`,
                customer_name: `Customer ${id}`,
                team_name: 'Core Platform',
                status: 'completed' satisfies OrderStatus,
                category: 'software' satisfies OrderCategory,
                amount_cents: 15000 + id * 100,
                ordered_at: '2026-12-01T10:00:00Z',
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
                ...overrides.meta,
            },
        },
        id - 1,
    )
}

function makePaginatedPayload(
    rows: TableRow<PaginatedPagesCells>[],
    mode: DemoPaginatedPagesMode,
    overrides: { page?: number; total?: number; perPage?: number } = {},
): TableInitialPayload<PaginatedPagesCells> {
    const page = overrides.page ?? 1
    const perPage = overrides.perPage ?? 10
    const total = overrides.total ?? 25
    const lastPage = Math.max(1, Math.ceil(total / perPage))

    return createTablePayload<PaginatedPagesCells>({
        schema: {
            name: 'paginated_pages_orders',
            inertia_prop: 'paginatedPagesTable',
            transport: mode.transport,
            pagination_mode: 'offset',
            url_history_mode: mode.url_history_mode,
            default_per_page: 10,
            per_page_options: [5, 10, 25],
            default_sort: [{ column: 'ordered_at', direction: 'desc' }],
            capabilities: {
                row_pinning: true,
                row_selection: true,
                multi_sort: true,
                max_sort_columns: 3,
            },
            selection: {
                enabled: true,
                pin_selected_rows: true,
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
            }),
            createColumnSchema({
                key: 'team_name',
                label: 'Team',
            }),
            createColumnSchema({
                key: 'status',
                label: 'Status',
                sortable: true,
                component: { name: 'tabula:badge', props: {}, interactions: [] },
            }),
            createColumnSchema({
                key: 'category',
                label: 'Category',
                sortable: true,
            }),
            createColumnSchema({
                key: 'amount_cents',
                label: 'Amount',
                sortable: true,
                align: 'right',
                component: { name: 'tabula:money', props: { in_cents: true }, interactions: [] },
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
            per_page: perPage,
            sort: [{ column: 'ordered_at', direction: 'desc' }],
        },
        meta: {
            mode: 'offset',
            current_page: page,
            per_page: perPage,
            total,
            last_page: lastPage,
            from: (page - 1) * perPage + 1,
            to: (page - 1) * perPage + rows.length,
            has_more: page < lastPage,
            has_previous: page > 1,
        },
        endpoints: {
            page: '/demo/paginated-pages',
            get: '/demo/paginated-pages/data',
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

describe('Demo/PaginatedPages.vue', () => {
    const defaultMode: DemoPaginatedPagesMode = {
        url_history_mode: 'push',
        transport: 'inertia',
    }

    const page1Rows = [
        makeOrderRow(1, {
            cells: {
                order_number: 'ORD-0001',
                customer_name: 'Ada Lovelace',
                status: 'processing',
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
            },
            meta: {
                customer_email: 'grace@compiler.org',
                currency: 'USD',
            },
        }),
    ]

    const page2Rows = [
        makeOrderRow(11, {
            cells: {
                order_number: 'ORD-0011',
                customer_name: 'Alan Turing',
                status: 'pending',
            },
            meta: {
                customer_email: 'alan@bletchley.uk',
                currency: 'GBP',
            },
        }),
    ]

    const page3Rows = [
        makeOrderRow(21, {
            cells: {
                order_number: 'ORD-0021',
                customer_name: 'Margaret Hamilton',
                status: 'completed',
            },
            meta: {
                customer_email: 'margaret@apollo.org',
                currency: 'USD',
            },
        }),
    ]

    function emitInertiaNavigate(event: NavigateEventPayload): void {
        for (const cb of inertiaMocks.navigateCallbacks) {
            cb(event)
        }
    }

    beforeEach(() => {
        resetPaginatedPagesShowcaseState()
        window.history.replaceState({}, '', '/demo/paginated-pages')
        document.title = ''
        inertiaMocks.post.mockReset()
        inertiaMocks.get.mockReset()
        inertiaMocks.replace.mockReset()
        inertiaMocks.push.mockReset()
        inertiaMocks.on.mockClear()
        inertiaMocks.navigateUnsubscribe.mockReset()
        inertiaMocks.navigateCallbacks.clear()
        inertiaMocks.post.mockImplementation((_url, _data, options?: { onFinish?: () => void }) => {
            options?.onFinish?.()
        })
    })

    afterEach(() => {
        vi.useRealTimers()
        vi.unstubAllGlobals()
    })

    it('renders inspector, paginateAsPages(true) pill, direct standalone page links, config snippets, and DataTable', async () => {
        const queryClient = createTestQueryClient()
        const payload = makePaginatedPayload(page1Rows, defaultMode, { page: 1, total: 25 })

        const wrapper = mount(PaginatedPagesPage, {
            props: {
                paginatedPagesTable: payload,
                showcaseMode: defaultMode,
                pageNumber: 1,
            },
            global: {
                plugins: [[VueQueryPlugin, { queryClient }], TabulaPlugin],
            },
        })
        await flushPromises()

        expect(document.title).toBe('Page 1 — Paginated Pages — Tabula Showcase')
        expect(wrapper.get('[data-testid="live-page-url"]').text()).toBe('/demo/paginated-pages')
        expect(wrapper.get('[data-testid="active-page-badge"]').text()).toBe('Page 1 of 3')
        expect(wrapper.get('[data-testid="history-mode-pill"]').text()).toBe(
            'paginateAsPages(true) · push',
        )
        expect(wrapper.get('[data-testid="transport-mode-pill"]').text()).toBe('Inertia')

        const directNav = wrapper.get('nav[aria-label="Direct standalone page links"]')
        const pageLinks = directNav.findAll('a')
        expect(pageLinks).toHaveLength(4)
        expect(pageLinks.map((link) => link.attributes('href'))).toEqual([
            '/demo/paginated-pages?page=1',
            '/demo/paginated-pages?page=2',
            '/demo/paginated-pages?page=3',
            '/demo/paginated-pages?page=4',
        ])
        expect(pageLinks[0]!.attributes('aria-current')).toBe('page')
        expect(pageLinks[1]!.attributes('aria-current')).toBeUndefined()

        const trail = wrapper.get('[data-testid="visited-history-trail"]')
        const initialEntries = trail.findAll('li')
        expect(initialEntries).toHaveLength(1)
        expect(initialEntries[0]!.attributes('data-history-source')).toBe('initial')
        expect(initialEntries[0]!.text()).toContain('Page 1')
        expect(initialEntries[0]!.text()).toContain('/demo/paginated-pages')

        const dataTable = wrapper.get('[data-tabula-table="paginated_pages_orders"]')
        expect(dataTable.text()).toContain('ORD-0001')
        expect(dataTable.text()).toContain('Ada Lovelace')
        expect(dataTable.text()).toContain('ada@analytical.io')
        expect(dataTable.text()).toContain('Processing')

        const configCard = wrapper.get('[data-testid="paginated-pages-config-card"]')
        expect(configCard.text()).toContain('paginateAsPages(true)')
        expect(configCard.text()).toContain('config/tabula.php')
        expect(configCard.text()).toContain("'url_history_mode' => 'push'")

        wrapper.unmount()
    })

    it('invokes window.history.back/forward and copies the current paginated URL with feedback', async () => {
        const backSpy = vi.spyOn(window.history, 'back').mockImplementation(() => {})
        const forwardSpy = vi.spyOn(window.history, 'forward').mockImplementation(() => {})
        const originalClipboard = Object.getOwnPropertyDescriptor(navigator, 'clipboard')
        const writeText = vi.fn().mockResolvedValue(undefined)
        Object.defineProperty(navigator, 'clipboard', {
            configurable: true,
            value: { writeText },
        })
        vi.useFakeTimers()

        window.history.replaceState({}, '', '/demo/paginated-pages?page=2')
        const payload = makePaginatedPayload(page2Rows, defaultMode, { page: 2, total: 25 })

        const wrapper = mount(PaginatedPagesPage, {
            props: {
                paginatedPagesTable: payload,
                showcaseMode: defaultMode,
                pageNumber: 2,
            },
            global: {
                plugins: [TabulaPlugin],
            },
        })
        await flushPromises()

        try {
            await wrapper.get('[data-testid="history-back-button"]').trigger('click')
            await wrapper.get('[data-testid="history-forward-button"]').trigger('click')
            expect(backSpy).toHaveBeenCalledTimes(1)
            expect(forwardSpy).toHaveBeenCalledTimes(1)

            const copyButton = wrapper.get('[data-testid="copy-page-url-button"]')
            expect(copyButton.text()).toBe('Copy Page URL')
            await copyButton.trigger('click')
            await flushPromises()

            expect(writeText).toHaveBeenCalledTimes(1)
            expect(writeText).toHaveBeenCalledWith(
                expect.stringContaining('/demo/paginated-pages?page=2'),
            )
            expect(copyButton.text()).toBe('Copied')

            vi.advanceTimersByTime(1800)
            await nextTick()
            expect(copyButton.text()).toBe('Copy Page URL')
        } finally {
            if (originalClipboard) {
                Object.defineProperty(navigator, 'clipboard', originalClipboard)
            } else {
                Reflect.deleteProperty(navigator, 'clipboard')
            }
            wrapper.unmount()
        }
    })

    it('uses Inertia router.get with replace=false in push mode and preserves pinned/selected rows across pages', async () => {
        const queryClient = createTestQueryClient()
        const page1Payload = makePaginatedPayload(page1Rows, defaultMode, { page: 1, total: 25 })
        const page2Payload = makePaginatedPayload(page2Rows, defaultMode, { page: 2, total: 25 })

        const wrapper = mount(PaginatedPagesPage, {
            props: {
                paginatedPagesTable: page1Payload,
                showcaseMode: defaultMode,
                pageNumber: 1,
            },
            global: {
                plugins: [[VueQueryPlugin, { queryClient }], TabulaPlugin],
            },
        })
        await flushPromises()

        // Select row 1 on Page 1 (pinSelectedRows is enabled so row 1 pins to top)
        const page1Checkbox = wrapper.get('[data-tabula-row="1"] input[type="checkbox"]')
        await page1Checkbox.setValue(true)
        await nextTick()
        expect(wrapper.text()).toContain('1 selected')

        // Paginate to Page 2 via DataTable pagination
        await wrapper.get('button[aria-label="Next"]').trigger('click')
        await flushPromises()

        expect(inertiaMocks.get).toHaveBeenCalledWith(
            '/demo/paginated-pages',
            { page: 2 },
            expect.objectContaining({
                only: ['paginatedPagesTable'],
                preserveState: true,
                preserveScroll: true,
                replace: false,
            }),
        )

        // Simulate partial Inertia response updating only paginatedPagesTable (pageNumber stays 1)
        await wrapper.setProps({
            paginatedPagesTable: page2Payload,
        })
        await flushPromises()

        expect(wrapper.get('[data-testid="active-page-badge"]').text()).toBe('Page 2 of 3')
        expect(wrapper.get('[data-testid="live-page-url"]').text()).toBe(
            '/demo/paginated-pages?page=2',
        )
        expect(document.title).toBe('Page 2 — Paginated Pages — Tabula Showcase')
        expect(
            wrapper
                .get('nav[aria-label="Direct standalone page links"] a[href="/demo/paginated-pages?page=2"]')
                .attributes('aria-current'),
        ).toBe('page')

        // Selected/pinned row from Page 1 stays visible alongside Page 2 rows
        const tableText = wrapper.get('[data-tabula-table="paginated_pages_orders"]').text()
        expect(tableText).toContain('Ada Lovelace')
        expect(tableText).toContain('Alan Turing')

        const trailItems = wrapper.get('[data-testid="visited-history-trail"]').findAll('li')
        expect(trailItems).toHaveLength(2)
        expect(trailItems[1]!.attributes('data-history-source')).toBe('push')
        expect(trailItems[1]!.text()).toContain('/demo/paginated-pages?page=2')

        wrapper.unmount()
    })

    it('updates live URL, page badge, title, and visited trail on TanStack Query pagination, popstate, and cleans up listeners', async () => {
        const queryClient = createTestQueryClient()
        const tqPushMode: DemoPaginatedPagesMode = {
            url_history_mode: 'push',
            transport: 'tanstack-query',
        }
        const page1Payload = makePaginatedPayload(page1Rows, tqPushMode, { page: 1, total: 25 })
        const page2Payload = makePaginatedPayload(page2Rows, tqPushMode, { page: 2, total: 25 })

        const transport = createMockTransport<TableRow<PaginatedPagesCells>>({
            mode: 'tanstack-query',
            getHandler: () => ({
                ...page2Payload,
                schema: null,
            }),
        })

        const wrapper = mount(PaginatedPagesPage, {
            props: {
                paginatedPagesTable: page1Payload,
                showcaseMode: tqPushMode,
                pageNumber: 1,
                transport,
            },
            global: {
                plugins: [[VueQueryPlugin, { queryClient }], TabulaPlugin],
            },
        })
        await flushPromises()

        expect(wrapper.get('[data-testid="transport-mode-pill"]').text()).toBe('TanStack Query')
        expect(inertiaMocks.on).toHaveBeenCalledWith('navigate', expect.any(Function))

        await wrapper.get('button[aria-label="Next"]').trigger('click')
        await flushPromises()

        expect(inertiaMocks.push).toHaveBeenCalledWith(
            expect.objectContaining({
                url: '/demo/paginated-pages?page=2',
                preserveState: true,
                preserveScroll: true,
            }),
        )
        expect(inertiaMocks.replace).not.toHaveBeenCalled()
        expect(wrapper.get('[data-testid="live-page-url"]').text()).toBe(
            '/demo/paginated-pages?page=2',
        )
        expect(wrapper.get('[data-testid="active-page-badge"]').text()).toBe('Page 2 of 3')
        expect(document.title).toBe('Page 2 — Paginated Pages — Tabula Showcase')
        expect(wrapper.get('[data-tabula-table="paginated_pages_orders"]').text()).toContain(
            'Alan Turing',
        )

        // Simulate browser Back/Forward popstate to Page 3
        window.history.replaceState({}, '', '/demo/paginated-pages?page=3')
        window.dispatchEvent(new PopStateEvent('popstate'))
        await flushPromises()

        expect(wrapper.get('[data-testid="live-page-url"]').text()).toBe(
            '/demo/paginated-pages?page=3',
        )
        expect(wrapper.get('[data-testid="active-page-badge"]').text()).toBe('Page 3 of 3')
        expect(document.title).toBe('Page 3 — Paginated Pages — Tabula Showcase')

        // Also test router.on('navigate') history event updates live URL cleanly
        const navigateEvent: NavigateEventPayload = {
            detail: {
                type: 'history',
                page: { url: '/demo/paginated-pages?page=2' },
            },
        }
        for (const cb of inertiaMocks.navigateCallbacks) {
            cb(navigateEvent)
        }
        await flushPromises()

        expect(wrapper.get('[data-testid="live-page-url"]').text()).toBe(
            '/demo/paginated-pages?page=2',
        )
        expect(wrapper.get('[data-testid="active-page-badge"]').text()).toBe('Page 2 of 3')

        const trailItems = wrapper.get('[data-testid="visited-history-trail"]').findAll('li')
        expect(trailItems.map((item) => item.attributes('data-history-source'))).toEqual([
            'initial',
            'push',
            'popstate',
            'popstate',
        ])

        wrapper.unmount()
        expect(inertiaMocks.navigateUnsubscribe).toHaveBeenCalledTimes(1)
    })

    it('switches history mode and transport via POST /demo/paginated-pages/mode and clears query cache', async () => {
        const queryClient = createTestQueryClient()
        const removeQueriesSpy = vi.spyOn(queryClient, 'removeQueries')
        const payload = makePaginatedPayload(page1Rows, defaultMode, { page: 1, total: 25 })
        const page2Payload = makePaginatedPayload(page2Rows, {
            url_history_mode: 'replace',
            transport: 'tanstack-query',
        }, { page: 2, total: 25 })
        const fetchMock = vi.fn<typeof fetch>().mockResolvedValue(
            new Response(JSON.stringify({ ...page2Payload, schema: null }), {
                status: 200,
                headers: { 'Content-Type': 'application/json' },
            }),
        )
        vi.stubGlobal('fetch', fetchMock)

        const wrapper = mount(PaginatedPagesPage, {
            props: {
                paginatedPagesTable: payload,
                showcaseMode: defaultMode,
                pageNumber: 1,
            },
            global: {
                plugins: [[VueQueryPlugin, { queryClient }], TabulaPlugin],
            },
        })
        await flushPromises()

        // Clicking currently active push option does not post
        await wrapper
            .get('button[data-mode-group="url_history_mode"][data-mode-value="push"]')
            .trigger('click')
        expect(inertiaMocks.post).not.toHaveBeenCalled()

        // Switching to replace clears query cache and posts
        await wrapper
            .get('button[data-mode-group="url_history_mode"][data-mode-value="replace"]')
            .trigger('click')

        expect(removeQueriesSpy).toHaveBeenCalledWith({
            queryKey: ['/demo/paginated-pages/data'],
        })
        expect(inertiaMocks.post).toHaveBeenCalledWith(
            '/demo/paginated-pages/mode',
            {
                url_history_mode: 'replace',
                transport: 'inertia',
            },
            expect.objectContaining({
                preserveScroll: true,
            }),
        )

        // Switching transport to TanStack Query posts updated mode
        await wrapper
            .get('button[data-mode-group="transport"][data-mode-value="tanstack-query"]')
            .trigger('click')

        expect(inertiaMocks.post).toHaveBeenLastCalledWith(
            '/demo/paginated-pages/mode',
            {
                url_history_mode: 'push',
                transport: 'tanstack-query',
            },
            expect.objectContaining({
                preserveScroll: true,
            }),
        )

        // Update props to reflect replace mode and verify pill text
        const replaceMode: DemoPaginatedPagesMode = {
            url_history_mode: 'replace',
            transport: 'tanstack-query',
        }
        await wrapper.setProps({
            showcaseMode: replaceMode,
            paginatedPagesTable: makePaginatedPayload(page1Rows, replaceMode, { page: 1, total: 25 }),
        })
        await flushPromises()

        expect(wrapper.get('[data-testid="history-mode-pill"]').text()).toBe(
            'paginateAsPages(false) · replace',
        )
        expect(wrapper.get('[data-testid="transport-mode-pill"]').text()).toBe('TanStack Query')

        // Paginating in replace mode logs 'replace' in trail and uses router.replace
        await wrapper.get('button[aria-label="Next"]').trigger('click')
        await flushPromises()

        expect(fetchMock).toHaveBeenCalledTimes(1)
        expect(inertiaMocks.replace).toHaveBeenCalledWith(
            expect.objectContaining({
                url: '/demo/paginated-pages?page=2',
            }),
        )
        const replaceTrail = wrapper.get('[data-testid="visited-history-trail"]').findAll('li')
        expect(replaceTrail[replaceTrail.length - 1]!.attributes('data-history-source')).toBe(
            'replace',
        )

        wrapper.unmount()
    })

    it('works cleanly without VueQueryPlugin and handles missing clipboard without throwing', async () => {
        const originalClipboard = Object.getOwnPropertyDescriptor(navigator, 'clipboard')
        Object.defineProperty(navigator, 'clipboard', {
            configurable: true,
            value: undefined,
        })

        const payload = makePaginatedPayload(page1Rows, defaultMode, { page: 1, total: 25 })
        const wrapper = mount(PaginatedPagesPage, {
            props: {
                paginatedPagesTable: payload,
                showcaseMode: defaultMode,
                pageNumber: 1,
            },
            global: {
                plugins: [TabulaPlugin],
            },
        })
        await flushPromises()

        try {
            const copyButton = wrapper.get('[data-testid="copy-page-url-button"]')
            await copyButton.trigger('click')
            await flushPromises()
            expect(copyButton.text()).toBe('Copy Page URL')
        } finally {
            if (originalClipboard) {
                Object.defineProperty(navigator, 'clipboard', originalClipboard)
            } else {
                Reflect.deleteProperty(navigator, 'clipboard')
            }
            wrapper.unmount()
        }
    })

    it('preserves selected/pinned rows and visited history trail across Inertia popstate component remounts', async () => {
        const queryClient = createTestQueryClient()
        const page1Payload = makePaginatedPayload(page1Rows, defaultMode, { page: 1, total: 25 })
        const page2Payload = makePaginatedPayload(page2Rows, defaultMode, { page: 2, total: 25 })
        const page3Payload = makePaginatedPayload(page3Rows, defaultMode, { page: 3, total: 25 })

        const wrapper1 = mount(PaginatedPagesPage, {
            props: {
                paginatedPagesTable: page1Payload,
                showcaseMode: defaultMode,
                pageNumber: 1,
            },
            global: {
                plugins: [[VueQueryPlugin, { queryClient }], TabulaPlugin],
            },
        })
        await flushPromises()

        // Select row 1 (ORD-0001) and pin row 2 (ORD-0002) on Page 1
        await wrapper1.get('[data-tabula-row="1"] input[type="checkbox"]').setValue(true)
        await wrapper1.get('[data-tabula-pin-btn="2"]').trigger('click')
        await nextTick()

        // Paginate Next -> Page 2
        await wrapper1.get('button[aria-label="Next"]').trigger('click')
        window.history.replaceState({}, '', '/demo/paginated-pages?page=2')
        await wrapper1.setProps({ paginatedPagesTable: page2Payload })
        await flushPromises()

        // Paginate Next -> Page 3
        await wrapper1.get('button[aria-label="Next"]').trigger('click')
        window.history.replaceState({}, '', '/demo/paginated-pages?page=3')
        await wrapper1.setProps({ paginatedPagesTable: page3Payload })
        await flushPromises()

        // Simulate browser Back popstate + Inertia preserveState:false unmount/remount to Page 2
        window.history.replaceState({}, '', '/demo/paginated-pages?page=2')
        window.dispatchEvent(new PopStateEvent('popstate'))
        wrapper1.unmount()

        const wrapper2 = mount(PaginatedPagesPage, {
            props: {
                paginatedPagesTable: page2Payload,
                showcaseMode: defaultMode,
                pageNumber: 2,
            },
            global: {
                plugins: [[VueQueryPlugin, { queryClient }], TabulaPlugin],
            },
        })
        emitInertiaNavigate({
            detail: {
                type: 'history',
                page: { url: '/demo/paginated-pages?page=2' },
            },
        })
        await flushPromises()

        expect(wrapper2.get('[data-testid="active-page-badge"]').text()).toBe('Page 2 of 3')
        expect(wrapper2.get('[data-testid="live-page-url"]').text()).toBe(
            '/demo/paginated-pages?page=2',
        )
        expect(document.title).toBe('Page 2 — Paginated Pages — Tabula Showcase')

        // Pinned and selected rows from Page 1 stay checked, pinned, and visible on Page 2
        const row1Checkbox = wrapper2.get('[data-tabula-row="1"] input[type="checkbox"]')
            .element as HTMLInputElement
        expect(row1Checkbox.checked).toBe(true)
        expect(wrapper2.get('[data-tabula-pin-btn="2"]').attributes('aria-pressed')).toBe('true')
        expect(wrapper2.text()).toContain('1 selected')

        const tableText = wrapper2.get('[data-tabula-table="paginated_pages_orders"]').text()
        expect(tableText).toContain('Ada Lovelace')
        expect(tableText).toContain('Grace Hopper')
        expect(tableText).toContain('Alan Turing')

        const trailItems = wrapper2.get('[data-testid="visited-history-trail"]').findAll('li')
        expect(
            trailItems.map((item) => ({
                page: item.attributes('data-history-page'),
                source: item.attributes('data-history-source'),
            })),
        ).toEqual([
            { page: '1', source: 'initial' },
            { page: '2', source: 'push' },
            { page: '3', source: 'push' },
            { page: '2', source: 'popstate' },
        ])

        wrapper2.unmount()
    })

    it('restores cached page payload, pinned/selected rows, and history trail on TanStack Query popstate remount even with stale Page 1 props', async () => {
        const queryClient = createTestQueryClient()
        const tqPushMode: DemoPaginatedPagesMode = {
            url_history_mode: 'push',
            transport: 'tanstack-query',
        }
        const page1Payload = makePaginatedPayload(page1Rows, tqPushMode, { page: 1, total: 25 })
        const page2Payload = makePaginatedPayload(page2Rows, tqPushMode, { page: 2, total: 25 })
        const page3Payload = makePaginatedPayload(page3Rows, tqPushMode, { page: 3, total: 25 })

        const transport = createMockTransport<TableRow<PaginatedPagesCells>>({
            mode: 'tanstack-query',
            getHandler: (call) => {
                if (call.state.page === 3) {
                    return { ...page3Payload, schema: null }
                }
                if (call.state.page === 2) {
                    return { ...page2Payload, schema: null }
                }
                return { ...page1Payload, schema: null }
            },
        })

        const wrapper1 = mount(PaginatedPagesPage, {
            props: {
                paginatedPagesTable: page1Payload,
                showcaseMode: tqPushMode,
                pageNumber: 1,
                transport,
            },
            global: {
                plugins: [[VueQueryPlugin, { queryClient }], TabulaPlugin],
            },
        })
        await flushPromises()

        // Select row 1 on Page 1
        await wrapper1.get('[data-tabula-row="1"] input[type="checkbox"]').setValue(true)
        await nextTick()

        // Paginate Next -> Page 2 -> Page 3
        await wrapper1.get('button[aria-label="Next"]').trigger('click')
        await flushPromises()
        expect(wrapper1.get('[data-tabula-table="paginated_pages_orders"]').text()).toContain(
            'Alan Turing',
        )

        await wrapper1.get('button[aria-label="Next"]').trigger('click')
        await flushPromises()
        expect(wrapper1.get('[data-tabula-table="paginated_pages_orders"]').text()).toContain(
            'Margaret Hamilton',
        )

        // Simulate browser Back popstate to ?page=2 where Inertia history.state held stale Page 1 props
        window.history.replaceState({}, '', '/demo/paginated-pages?page=2')
        window.dispatchEvent(new PopStateEvent('popstate'))
        wrapper1.unmount()

        const wrapper2 = mount(PaginatedPagesPage, {
            props: {
                paginatedPagesTable: page1Payload,
                showcaseMode: tqPushMode,
                pageNumber: 1,
                transport,
            },
            global: {
                plugins: [[VueQueryPlugin, { queryClient }], TabulaPlugin],
            },
        })
        emitInertiaNavigate({
            detail: {
                type: 'history',
                page: { url: '/demo/paginated-pages?page=2' },
            },
        })
        await flushPromises()

        expect(wrapper2.get('[data-testid="active-page-badge"]').text()).toBe('Page 2 of 3')
        expect(wrapper2.get('[data-testid="live-page-url"]').text()).toBe(
            '/demo/paginated-pages?page=2',
        )
        expect(document.title).toBe('Page 2 — Paginated Pages — Tabula Showcase')

        const tableText = wrapper2.get('[data-tabula-table="paginated_pages_orders"]').text()
        expect(tableText).toContain('Alan Turing')
        expect(tableText).toContain('Ada Lovelace')
        expect(tableText).not.toContain('Margaret Hamilton')
        expect(
            (wrapper2.get('[data-tabula-row="1"] input[type="checkbox"]').element as HTMLInputElement)
                .checked,
        ).toBe(true)

        const trailItems = wrapper2.get('[data-testid="visited-history-trail"]').findAll('li')
        expect(
            trailItems.map((item) => ({
                page: item.attributes('data-history-page'),
                source: item.attributes('data-history-source'),
            })),
        ).toEqual([
            { page: '1', source: 'initial' },
            { page: '2', source: 'push' },
            { page: '3', source: 'push' },
            { page: '2', source: 'popstate' },
        ])

        wrapper2.unmount()
    })

    it('restores cached page and selection on real TanStack Query transport (fetch + keepPreviousData) across popstate remount', async () => {
        const queryClient = createTestQueryClient()
        const tqPushMode: DemoPaginatedPagesMode = {
            url_history_mode: 'push',
            transport: 'tanstack-query',
        }
        const page1Payload = makePaginatedPayload(page1Rows, tqPushMode, { page: 1, total: 25 })
        const page2Payload = makePaginatedPayload(page2Rows, tqPushMode, { page: 2, total: 25 })
        const page3Payload = makePaginatedPayload(page3Rows, tqPushMode, { page: 3, total: 25 })

        const fetchMock = vi.fn<typeof fetch>().mockImplementation(async (input) => {
            const url = typeof input === 'string' ? input : input instanceof URL ? input.toString() : input.url
            const payload = url.includes('page=3')
                ? page3Payload
                : url.includes('page=2')
                  ? page2Payload
                  : page1Payload

            return new Response(JSON.stringify({ ...payload, schema: null }), {
                status: 200,
                headers: { 'Content-Type': 'application/json' },
            })
        })
        vi.stubGlobal('fetch', fetchMock)

        const wrapper1 = mount(PaginatedPagesPage, {
            props: {
                paginatedPagesTable: page1Payload,
                showcaseMode: tqPushMode,
                pageNumber: 1,
            },
            global: {
                plugins: [[VueQueryPlugin, { queryClient }], TabulaPlugin],
            },
        })
        await flushPromises()

        await wrapper1.get('[data-tabula-row="1"] input[type="checkbox"]').setValue(true)
        await nextTick()

        await wrapper1.get('button[aria-label="Next"]').trigger('click')
        await flushPromises()
        expect(wrapper1.get('[data-tabula-table="paginated_pages_orders"]').text()).toContain(
            'Alan Turing',
        )

        await wrapper1.get('button[aria-label="Next"]').trigger('click')
        await flushPromises()
        expect(wrapper1.get('[data-tabula-table="paginated_pages_orders"]').text()).toContain(
            'Margaret Hamilton',
        )

        // Browser Back to ?page=2 triggers Inertia popstate remount with stale Page 1 props
        window.history.replaceState({}, '', '/demo/paginated-pages?page=2')
        window.dispatchEvent(new PopStateEvent('popstate'))
        wrapper1.unmount()

        const wrapper2 = mount(PaginatedPagesPage, {
            props: {
                paginatedPagesTable: page1Payload,
                showcaseMode: tqPushMode,
                pageNumber: 1,
            },
            global: {
                plugins: [[VueQueryPlugin, { queryClient }], TabulaPlugin],
            },
        })
        emitInertiaNavigate({
            detail: {
                type: 'history',
                page: { url: '/demo/paginated-pages?page=2' },
            },
        })
        await flushPromises()

        expect(wrapper2.get('[data-testid="active-page-badge"]').text()).toBe('Page 2 of 3')
        expect(wrapper2.get('[data-testid="live-page-url"]').text()).toBe(
            '/demo/paginated-pages?page=2',
        )
        const tableText = wrapper2.get('[data-tabula-table="paginated_pages_orders"]').text()
        expect(tableText).toContain('Alan Turing')
        expect(tableText).toContain('Ada Lovelace')
        expect(tableText).not.toContain('Margaret Hamilton')
        expect(
            (wrapper2.get('[data-tabula-row="1"] input[type="checkbox"]').element as HTMLInputElement)
                .checked,
        ).toBe(true)

        wrapper2.unmount()
    })
})

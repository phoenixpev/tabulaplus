import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, nextTick } from 'vue'
import {
    TabulaPlugin,
    type TableInitialPayload,
    type TableRefreshPayload,
    type TableRow,
} from '@tabula'
import {
    createColumnSchema,
    createFilterSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '@tabula/testing'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import InfiniteScrollPage from '@/Pages/Demo/InfiniteScroll.vue'
import type { TabulaCellRecord } from '@/types/demo'
import type { InfiniteScrollOrdersTableCells } from '@/types/tabula'

type InfiniteCells = TabulaCellRecord<InfiniteScrollOrdersTableCells>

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
        get: vi.fn(),
        post: vi.fn(),
        replace: vi.fn(),
        push: vi.fn(),
        reload: vi.fn(),
    },
}))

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

function deferredPromise<T>() {
    let resolve!: (value: T) => void
    let reject!: (reason?: unknown) => void
    const promise = new Promise<T>((res, rej) => {
        resolve = res
        reject = rej
    })
    return { promise, resolve, reject }
}

function makeOrderRow(
    id: number,
    overrides: Partial<InfiniteCells> = {},
): TableRow<InfiniteCells> {
    const orderNumber = overrides.order_number ?? `ORD-2026-${String(id).padStart(4, '0')}`
    const status = overrides.status ?? 'processing'
    const category = overrides.category ?? 'electronics'

    return createTableRow<InfiniteCells>(
        {
            _key: `tb1_inf_${id}`,
            cells: {
                order_number: orderNumber,
                customer_name: `Customer ${id}`,
                team_name: `Team ${id}`,
                category,
                items_count: (id % 5) + 1,
                is_priority: id % 2 === 0,
                currency: 'USD',
                channel: 'web',
                region: 'NA-EAST',
                ordered_at: '2026-12-06T12:00:00Z',
                shipped_at: id % 3 === 0 ? null : '2026-12-07T08:00:00Z',
                notes: `Priority logistics order ${id} across regional warehouses.`,
                amount_cents: 125_000 + id * 100,
                status,
                ...overrides,
            },
            _action_meta: {
                copy_order_ref: { data: { value: orderNumber } },
                more_like_this: { filters: { status, category } },
            },
        },
        id - 1,
    )
}

function makeInfinitePayload(options?: {
    urlPrefix?: string
    rows?: TableRow<InfiniteCells>[]
    nextCursor?: string | null
    hasMore?: boolean
    total?: number | null
}): TableInitialPayload<InfiniteCells> {
    const rows = options?.rows ?? [makeOrderRow(1), makeOrderRow(2), makeOrderRow(3)]
    const hasMore = options?.hasMore ?? true
    const nextCursor = options?.nextCursor !== undefined ? options.nextCursor : 'cursor_page_2'

    return createTablePayload<InfiniteCells>({
        schema: {
            name: 'infinite_scroll_orders',
            inertia_prop: 'infiniteTable',
            url_param_prefix: options?.urlPrefix ?? 'inf',
            transport: 'tanstack-query',
            pagination_mode: 'load_more',
            preference_driver: 'client',
            auto_load_on_scroll: true,
            top_scrollbar: true,
            max_height: '460px',
            per_page_options: [15, 25, 50],
            default_per_page: 15,
            default_sort: [{ column: 'ordered_at', direction: 'desc' }],
            capabilities: {
                search: true,
                column_visibility: true,
                column_ordering: true,
                column_pinning: true,
                column_resizing: true,
                context_menu: true,
            },
            search: {
                placeholder: 'Search order # or customer...',
                debounce_ms: 250,
                min_length: 1,
                max_length: 100,
            },
            row_actions: [
                {
                    key: 'copy_order_ref',
                    label: 'Copy Ref',
                    type: 'frontend',
                    icon: null,
                    variant: 'default',
                    confirm: null,
                    fields: [],
                    route: null,
                    frontend: { event: 'tabula:copy', data: {} },
                },
                {
                    key: 'more_like_this',
                    label: 'More Like This',
                    type: 'frontend',
                    icon: null,
                    variant: 'default',
                    confirm: null,
                    fields: [],
                    route: null,
                    frontend: { event: 'tabula:filter-by-row', data: {} },
                },
            ],
        },
        columns: [
            createColumnSchema({
                key: 'order_number',
                label: 'Order #',
                width: '150px',
                sortable: true,
                searchable: true,
                pinnable: true,
                default_pin: 'left',
            }),
            createColumnSchema({
                key: 'customer_name',
                label: 'Customer',
                width: '180px',
                sortable: true,
                searchable: true,
                pinnable: true,
                default_pin: 'left',
            }),
            createColumnSchema({
                key: 'team_name',
                label: 'Team',
                width: '150px',
                pinnable: true,
            }),
            createColumnSchema({
                key: 'category',
                label: 'Category',
                width: '140px',
                sortable: true,
                pinnable: true,
            }),
            createColumnSchema({
                key: 'items_count',
                label: 'Items',
                width: '110px',
                align: 'right',
                sortable: true,
                pinnable: true,
            }),
            createColumnSchema({
                key: 'is_priority',
                label: 'Priority',
                width: '115px',
                pinnable: true,
            }),
            createColumnSchema({
                key: 'currency',
                label: 'Currency',
                width: '110px',
                sortable: true,
                pinnable: true,
            }),
            createColumnSchema({
                key: 'channel',
                label: 'Channel',
                width: '120px',
                pinnable: true,
            }),
            createColumnSchema({
                key: 'region',
                label: 'Region',
                width: '150px',
                pinnable: true,
            }),
            createColumnSchema({
                key: 'ordered_at',
                label: 'Ordered',
                width: '185px',
                sortable: true,
                pinnable: true,
            }),
            createColumnSchema({
                key: 'shipped_at',
                label: 'Shipped',
                width: '185px',
                sortable: true,
                pinnable: true,
            }),
            createColumnSchema({
                key: 'notes',
                label: 'Notes',
                width: '260px',
                pinnable: true,
            }),
            createColumnSchema({
                key: 'amount_cents',
                label: 'Amount',
                width: '130px',
                align: 'right',
                sortable: true,
                pinnable: true,
                default_pin: 'right',
            }),
            createColumnSchema({
                key: 'status',
                label: 'Status',
                width: '135px',
                sortable: true,
                pinnable: true,
                default_pin: 'right',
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
            per_page: 15,
            sort: [{ column: 'ordered_at', direction: 'desc' }],
        },
        meta: {
            mode: 'load_more',
            per_page: 15,
            total: options?.total !== undefined ? options.total : 238,
            next_cursor: hasMore ? nextCursor : null,
            prev_cursor: null,
            has_more: hasMore,
            has_previous: false,
        },
        endpoints: {
            page: '/demo/infinite-scroll',
            get: '/demo/infinite-scroll/orders',
            set: '/demo/infinite-scroll/orders/set',
            action: '/demo/infinite-scroll/orders/action',
        },
    })
}

describe('Demo/InfiniteScroll.vue', () => {
    beforeEach(() => {
        window.localStorage.clear()
        window.history.replaceState({}, '', '/demo/infinite-scroll')
    })

    afterEach(() => {
        vi.useRealTimers()
        vi.unstubAllGlobals()
        window.localStorage.clear()
    })

    it('renders 14 columns, multi-column left/right default pins, sticky row actions, and L1/L2/L3 + R1/R2/R3 customizer pinning', async () => {
        const queryClient = createTestQueryClient()
        const wrapper = mount(InfiniteScrollPage, {
            props: {
                infiniteTable: makeInfinitePayload(),
                transport: createMockTransport<TableRow<InfiniteCells>>(),
            },
            global: {
                plugins: [[VueQueryPlugin, { queryClient }], TabulaPlugin],
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        try {
            const checklist = wrapper.get('[data-testid="demo-feature-checklist"]')
            expect(checklist.get('[data-testid="demo-feature-checklist-toggle"]').attributes('aria-expanded')).toBe('false')
            await checklist.get('[data-testid="demo-feature-checklist-toggle"]').trigger('click')
            expect(checklist.get('[data-testid="demo-feature-checklist-panel"]').text()).toContain(
                DEMO_PAGE_FEATURES.infiniteScroll[0]!.category,
            )

            const primarySection = wrapper.get('[data-testid="infinite-scroll-primary-section"]')
            const table = primarySection.get('[data-tabula-table="infinite_scroll_orders"]')
            const colHeaders = table.findAll('th[data-tabula-col-header]')
            expect(colHeaders).toHaveLength(14)

            const headerByKey = (key: string) =>
                table.get(`th[data-tabula-col-header="${key}"]`)

            expect(headerByKey('order_number').classes()).toContain('sticky')
            expect(headerByKey('order_number').attributes('style')).toContain('inset-inline-start')
            expect(headerByKey('customer_name').classes()).toContain('sticky')
            expect(headerByKey('customer_name').attributes('data-tabula-pin-edge')).toBe('start')

            expect(headerByKey('amount_cents').classes()).toContain('sticky')
            expect(headerByKey('amount_cents').attributes('data-tabula-pin-edge')).toBe('end')
            expect(headerByKey('status').classes()).toContain('sticky')
            expect(headerByKey('status').attributes('style')).toContain('inset-inline-end')

            expect(headerByKey('team_name').classes()).not.toContain('sticky')
            expect(table.get('th[data-tabula-pin-util="rowActions"]').classes()).toContain('sticky')
            expect(table.get('[data-tabula-row-actions]').classes()).toContain('sticky')

            // Open Columns customizer and pin a 3rd column left (L3) and 3rd column right (R3)
            await table.get('[data-tabula-column-customizer-trigger]').trigger('click')
            await vi.dynamicImportSettled()
            await flushPromises()
            const customizer = table.get('[data-tabula-column-customizer]')

            expect(customizer.get('[data-tabula-col-pin-left="order_number"]').text()).toBe('L1')
            expect(customizer.get('[data-tabula-col-pin-left="customer_name"]').text()).toBe('L2')
            expect(customizer.get('[data-tabula-col-pin-right="amount_cents"]').text()).toBe('R1')
            expect(customizer.get('[data-tabula-col-pin-right="status"]').text()).toBe('R2')

            await customizer.get('[data-tabula-col-pin-left="team_name"]').trigger('click')
            await nextTick()

            expect(customizer.get('[data-tabula-col-pin-left="team_name"]').text()).toBe('L3')
            expect(headerByKey('team_name').classes()).toContain('sticky')
            expect(headerByKey('team_name').attributes('data-tabula-pin-edge')).toBe('start')

            await customizer.get('[data-tabula-col-pin-right="notes"]').trigger('click')
            await nextTick()

            expect(customizer.get('[data-tabula-col-pin-right="notes"]').text()).toBe('R3')
            expect(headerByKey('notes').classes()).toContain('sticky')
            expect(headerByKey('notes').attributes('style')).toContain('inset-inline-end')
            expect(headerByKey('amount_cents').attributes('data-tabula-pin-edge')).toBe('end')
        } finally {
            wrapper.unmount()
        }
    })

    it('switches maxHeight live including Unbounded (null) and toggles topScrollbar live', async () => {
        const queryClient = createTestQueryClient()
        const wrapper = mount(InfiniteScrollPage, {
            props: {
                infiniteTable: makeInfinitePayload(),
                transport: createMockTransport<TableRow<InfiniteCells>>(),
            },
            global: {
                plugins: [[VueQueryPlugin, { queryClient }], TabulaPlugin],
            },
        })
        await flushPromises()

        const primarySection = wrapper.get('[data-testid="infinite-scroll-primary-section"]')
        const scrollContainer = primarySection.get('[data-tabula-scroll-container]')
        const gridTable = primarySection.get('table')

        // Simulate horizontal overflow so TableGrid renders the top scrollbar row
        Object.defineProperty(scrollContainer.element, 'clientWidth', {
            configurable: true,
            get: () => 800,
        })
        Object.defineProperty(gridTable.element, 'scrollWidth', {
            configurable: true,
            get: () => 2120,
        })
        window.dispatchEvent(new Event('resize'))
        await nextTick()

        try {
            // Default maxHeight is 460px and topScrollbar is enabled
            expect(scrollContainer.attributes('data-tabula-max-height')).toBe('460px')
            expect(scrollContainer.attributes('style')).toContain('max-height: 460px')
            expect(primarySection.find('[data-tabula-top-scrollbar-row]').exists()).toBe(true)
            expect(primarySection.find('[data-tabula-top-scrollbar]').exists()).toBe(true)

            // Switch maxHeight to 360px, 460px, and Unbounded (null)
            await wrapper.get('[data-max-height-option="360px"]').trigger('click')
            expect(scrollContainer.attributes('data-tabula-max-height')).toBe('360px')
            expect(scrollContainer.attributes('style')).toContain('max-height: 360px')

            await wrapper.get('[data-max-height-option="460px"]').trigger('click')
            expect(scrollContainer.attributes('data-tabula-max-height')).toBe('460px')
            expect(scrollContainer.attributes('style')).toContain('max-height: 460px')

            const unboundedBtn = wrapper.get('[data-max-height-option="null"]')
            await unboundedBtn.trigger('click')
            expect(unboundedBtn.attributes('aria-pressed')).toBe('true')
            expect(scrollContainer.attributes('data-tabula-max-height')).toBeUndefined()
            expect(scrollContainer.attributes('style')).toBeUndefined()
            expect(scrollContainer.classes()).toContain('overflow-x-auto')

            // Toggle topScrollbar off and back on
            const topScrollbarToggle = wrapper.get('[data-testid="top-scrollbar-toggle"]')
            expect(topScrollbarToggle.attributes('aria-checked')).toBe('true')
            expect(topScrollbarToggle.text()).toContain('On')

            await topScrollbarToggle.trigger('click')
            await nextTick()
            expect(topScrollbarToggle.attributes('aria-checked')).toBe('false')
            expect(topScrollbarToggle.text()).toContain('Off')
            expect(primarySection.find('[data-tabula-top-scrollbar-row]').exists()).toBe(false)

            await topScrollbarToggle.trigger('click')
            await nextTick()
            expect(topScrollbarToggle.attributes('aria-checked')).toBe('true')
            expect(topScrollbarToggle.text()).toContain('On')
            expect(primarySection.find('[data-tabula-top-scrollbar-row]').exists()).toBe(true)
        } finally {
            wrapper.unmount()
        }
    })

    it('forwards delay_ms on GET requests via httpClient and renders append skeleton rows while loading more', async () => {
        const queryClient = createTestQueryClient()
        const page1 = makeInfinitePayload({
            rows: [makeOrderRow(1), makeOrderRow(2)],
            nextCursor: 'cursor_2',
            hasMore: true,
        })
        const page2Base = makeInfinitePayload({
            rows: [makeOrderRow(3, { order_number: 'ORD-2026-0003' })],
            nextCursor: null,
            hasMore: false,
        })
        const page2Refresh: TableRefreshPayload<InfiniteCells> = {
            ...page2Base,
            schema: null,
        }
        const filteredRefresh: TableRefreshPayload<InfiniteCells> = {
            ...makeInfinitePayload({
                rows: [makeOrderRow(4, { status: 'completed', order_number: 'ORD-2026-0004' })],
                nextCursor: null,
                hasMore: false,
                total: 1,
            }),
            schema: null,
        }
        const sortedRefresh: TableRefreshPayload<InfiniteCells> = {
            ...makeInfinitePayload({
                rows: [makeOrderRow(5, { order_number: 'ORD-2026-0005' })],
                nextCursor: null,
                hasMore: false,
                total: 1,
            }),
            schema: null,
        }

        const pendingPage2 = deferredPromise<Response>()
        const fetchSpy = vi
            .fn<typeof fetch>()
            .mockReturnValueOnce(pendingPage2.promise)
            .mockResolvedValueOnce(
                new Response(JSON.stringify(filteredRefresh), {
                    status: 200,
                    headers: { 'Content-Type': 'application/json' },
                }),
            )
            .mockResolvedValueOnce(
                new Response(JSON.stringify(sortedRefresh), {
                    status: 200,
                    headers: { 'Content-Type': 'application/json' },
                }),
            )
        vi.stubGlobal('fetch', fetchSpy)

        const wrapper = mount(InfiniteScrollPage, {
            props: {
                infiniteTable: page1,
            },
            global: {
                plugins: [[VueQueryPlugin, { queryClient }], TabulaPlugin],
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        try {
            const primarySection = wrapper.get('[data-testid="infinite-scroll-primary-section"]')

            // Select 400 ms latency and trigger Load more
            await wrapper.get('[data-delay-ms="400"]').trigger('click')
            await primarySection.get('[data-tabula-load-more="true"]').trigger('click')
            await nextTick()

            expect(fetchSpy).toHaveBeenCalledTimes(1)
            expect(String(fetchSpy.mock.calls[0]?.[0])).toContain('delay_ms=400')
            expect(String(fetchSpy.mock.calls[0]?.[0])).toContain('cursor=cursor_2')

            // While LoadMore fetch is pending, 4 bottom append skeleton rows are displayed
            expect(primarySection.findAll('tr[data-tabula-load-more-skeleton="true"]')).toHaveLength(4)

            pendingPage2.resolve(
                new Response(JSON.stringify(page2Refresh), {
                    status: 200,
                    headers: { 'Content-Type': 'application/json' },
                }),
            )
            await flushPromises()

            expect(primarySection.findAll('tr[data-tabula-load-more-skeleton="true"]')).toHaveLength(0)
            expect(primarySection.text()).toContain('ORD-2026-0003')

            // Select 800 ms latency and change status filter
            await wrapper.get('[data-delay-ms="800"]').trigger('click')
            const statusSelect = primarySection.get('[data-tabula-filter="status"] select')
            await statusSelect.setValue('completed')
            await flushPromises()

            expect(fetchSpy).toHaveBeenCalledTimes(2)
            expect(String(fetchSpy.mock.calls[1]?.[0])).toContain('delay_ms=800')

            // Reset latency to 0 ms and sort by Order # -> omits delay_ms
            await wrapper.get('[data-delay-ms="0"]').trigger('click')
            const orderHeaderBtn = primarySection.get('th[data-tabula-col-header="order_number"] button')
            await orderHeaderBtn.trigger('click')
            await flushPromises()

            expect(fetchSpy).toHaveBeenCalledTimes(3)
            expect(String(fetchSpy.mock.calls[2]?.[0])).not.toContain('delay_ms=')
        } finally {
            wrapper.unmount()
        }
    })

    it('replays initial <TableSkeleton> with 8 rows and 7 columns for 1200ms then restores <DataTable>', async () => {
        vi.useFakeTimers()
        const queryClient = createTestQueryClient()
        const wrapper = mount(InfiniteScrollPage, {
            props: {
                infiniteTable: makeInfinitePayload(),
                transport: createMockTransport<TableRow<InfiniteCells>>(),
            },
            global: {
                plugins: [[VueQueryPlugin, { queryClient }], TabulaPlugin],
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        try {
            const primarySection = wrapper.get('[data-testid="infinite-scroll-primary-section"]')
            expect(primarySection.find('[data-tabula-table="infinite_scroll_orders"]').exists()).toBe(true)

            const replayBtn = wrapper.get('[data-testid="replay-skeleton-button"]')
            expect(replayBtn.text()).toBe('Replay Initial Skeleton (1.2s)')

            await replayBtn.trigger('click')
            await nextTick()

            expect(replayBtn.attributes('disabled')).toBeDefined()
            expect(wrapper.find('[data-testid="replay-skeleton-status"]').exists()).toBe(true)
            expect(primarySection.find('[data-tabula-table="infinite_scroll_orders"]').exists()).toBe(false)

            const skeleton = primarySection.get('[role="status"][aria-busy="true"][aria-label="Loading table data"]')
            expect(skeleton.findAll('tr[data-tabula-skeleton-row]')).toHaveLength(8)
            expect(skeleton.findAll('[data-tabula-skeleton-header] th')).toHaveLength(7)
            expect(skeleton.get('[data-tabula-max-height]').attributes('data-tabula-max-height')).toBe('460px')

            vi.advanceTimersByTime(1199)
            await nextTick()
            expect(primarySection.find('[data-tabula-table="infinite_scroll_orders"]').exists()).toBe(false)

            vi.advanceTimersByTime(1)
            await flushPromises()
            await nextTick()

            expect(primarySection.find('[data-tabula-table="infinite_scroll_orders"]').exists()).toBe(true)
            expect(primarySection.find('[aria-label="Loading table data"]').exists()).toBe(false)
            expect(replayBtn.attributes('disabled')).toBeUndefined()
            expect(replayBtn.text()).toBe('Replay Initial Skeleton (1.2s)')
        } finally {
            wrapper.unmount()
        }
    })

    it('renders deferred Section 2 <TableSkeleton> when undefined and hydrates into isolated <DataTable> when resolved', async () => {
        const queryClient = createTestQueryClient()
        const wrapper = mount(InfiniteScrollPage, {
            attachTo: document.body,
            props: {
                infiniteTable: makeInfinitePayload({
                    rows: [makeOrderRow(1, { order_number: 'ORD-2026-PRIMARY' })],
                }),
                deferredSkeletonTable: undefined,
                transport: createMockTransport<TableRow<InfiniteCells>>(),
            },
            global: {
                plugins: [[VueQueryPlugin, { queryClient }], TabulaPlugin],
            },
        })
        await flushPromises()

        try {
            const primaryTab = wrapper.get('[data-testid="infinite-tab-primary"]')
            const deferredTab = wrapper.get('[data-testid="infinite-tab-deferred"]')
            expect(primaryTab.attributes('id')).toBe('infinite-tab-primary')
            expect(primaryTab.attributes('aria-controls')).toBe('infinite-panel-primary')
            expect(primaryTab.attributes('tabindex')).toBe('0')
            expect(deferredTab.attributes('id')).toBe('infinite-tab-deferred')
            expect(deferredTab.attributes('aria-controls')).toBe('infinite-panel-deferred')
            expect(deferredTab.attributes('tabindex')).toBe('-1')
            expect(
                wrapper.get('[data-testid="infinite-scroll-primary-section"]').attributes('role'),
            ).toBe('tabpanel')
            expect(
                wrapper
                    .get('[data-testid="infinite-scroll-primary-section"]')
                    .attributes('aria-labelledby'),
            ).toBe('infinite-tab-primary')

            await primaryTab.trigger('keydown', { key: 'ArrowRight' })
            await flushPromises()
            expect(deferredTab.attributes('aria-selected')).toBe('true')
            expect(deferredTab.attributes('tabindex')).toBe('0')
            expect(document.activeElement).toBe(deferredTab.element)

            await deferredTab.trigger('keydown', { key: 'Home' })
            await flushPromises()
            expect(primaryTab.attributes('aria-selected')).toBe('true')
            expect(document.activeElement).toBe(primaryTab.element)

            const autoLoadToggle = wrapper.get('[data-testid="auto-load-on-scroll-toggle"]')
            expect(autoLoadToggle.text()).toContain('On')
            await autoLoadToggle.trigger('click')
            await flushPromises()
            expect(autoLoadToggle.text()).toContain('Off')

            await deferredTab.trigger('click')
            await flushPromises()

            const deferredSection = wrapper.get('[data-testid="infinite-scroll-deferred-section"]')
            expect(deferredSection.attributes('role')).toBe('tabpanel')
            expect(deferredSection.attributes('aria-labelledby')).toBe('infinite-tab-deferred')
            expect(deferredSection.attributes('id')).toBe('infinite-panel-deferred')
            const statusBadge = wrapper.get('[data-testid="deferred-skeleton-status"]')
            expect(statusBadge.text()).toContain('Streaming Deferred Prop')

            const skeleton = deferredSection.get('[role="status"][aria-busy="true"][aria-label="Loading table data"]')
            expect(skeleton.findAll('tr[data-tabula-skeleton-row]')).toHaveLength(6)
            expect(skeleton.findAll('[data-tabula-skeleton-header] th')).toHaveLength(7)
            expect(skeleton.get('[data-tabula-max-height]').attributes('data-tabula-max-height')).toBe('320px')
            expect(deferredSection.find('[data-tabula-table="infinite_scroll_deferred"]').exists()).toBe(false)

            const resolvedPayload = makeInfinitePayload({
                urlPrefix: 'inf_def',
                rows: [makeOrderRow(99, { order_number: 'ORD-2026-DEFERRED' })],
            })

            await wrapper.setProps({
                deferredSkeletonTable: resolvedPayload,
                deferredTransport: createMockTransport<TableRow<InfiniteCells>>(),
            })
            await vi.dynamicImportSettled()
            await flushPromises()

            expect(statusBadge.text()).toContain('Hydrated (inf_def)')
            expect(deferredSection.find('[aria-label="Loading table data"]').exists()).toBe(false)

            const deferredTable = deferredSection.get('[data-tabula-table="infinite_scroll_deferred"]')
            expect(deferredTable.text()).toContain('ORD-2026-DEFERRED')
            expect(deferredTable.get('[data-tabula-scroll-container]').attributes('data-tabula-max-height')).toBe('320px')

            // Ensure Section 2 uses an isolated storage scope from Section 1 (after 200ms client preference debounce)
            await deferredTable.get('[data-tabula-column-customizer-trigger]').trigger('click')
            await vi.dynamicImportSettled()
            await flushPromises()
            vi.useFakeTimers()
            await deferredTable.get('[data-tabula-wrap-option="wrap"]').trigger('click')
            await nextTick()
            vi.advanceTimersByTime(250)
            vi.useRealTimers()

            const deferredStorageKeys = Object.keys(window.localStorage).filter((key) =>
                key.includes('infinite_scroll_deferred'),
            )
            expect(deferredStorageKeys.length).toBeGreaterThan(0)
            expect(window.localStorage.getItem('tabula:infinite_scroll_deferred:infinite_scroll_deferred:v1')).toContain(
                '"wrap_mode":"wrap"',
            )
            expect(window.localStorage.getItem('tabula:infinite_scroll_orders:infinite_scroll_orders:v1')).toBeNull()
        } finally {
            wrapper.unmount()
        }
    })
})

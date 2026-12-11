import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, nextTick } from 'vue'
import {
    TabulaPlugin,
    type TableInitialPayload,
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
import UnpaginatedPage from '@/Pages/Demo/Unpaginated.vue'
import type { TabulaCellRecord } from '@/types/demo'
import type { UnpaginatedOrdersTableCells } from '@/types/tabula'

type OrderCells = TabulaCellRecord<UnpaginatedOrdersTableCells>

const inertiaMocks = vi.hoisted(() => ({
    get: vi.fn(),
    post: vi.fn(),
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
        get: inertiaMocks.get,
        post: inertiaMocks.post,
        replace: inertiaMocks.replace,
        push: inertiaMocks.push,
        reload: inertiaMocks.reload,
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

function makeOrderRow(
    id: number,
    overrides: Partial<OrderCells> = {},
): TableRow<OrderCells> {
    const orderNumber = overrides.order_number ?? `ORD-2026-${String(id).padStart(4, '0')}`
    const status = overrides.status ?? 'processing'
    const category = overrides.category ?? 'electronics'

    return createTableRow<OrderCells>(
        {
            _key: `tb1_unpag_${id}`,
            cells: {
                order_number: orderNumber,
                customer_name: `Customer ${id}`,
                customer_email: `customer${id}@example.test`,
                team_name: `Team ${id}`,
                category,
                is_priority: id % 2 === 0,
                items_count: (id % 5) + 1,
                amount_cents: 45_000 + id * 100,
                channel: 'web',
                ordered_at: '2026-12-06T12:00:00Z',
                notes: `Unpaginated order ${id} across regional fulfillment centers.`,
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

function makeOrdersPayload(options?: {
    rows?: TableRow<OrderCells>[]
    durationMs?: number
    queryCount?: number
}): TableInitialPayload<OrderCells> {
    const rows = options?.rows ?? [
        makeOrderRow(1),
        makeOrderRow(2),
        makeOrderRow(3),
        makeOrderRow(4),
        makeOrderRow(5),
    ]
    const total = rows.length

    return createTablePayload<OrderCells>({
        schema: {
            name: 'unpaginated_orders',
            inertia_prop: 'unpaginatedTable',
            url_param_prefix: 'unpag',
            transport: 'tanstack-query',
            pagination_mode: 'none',
            top_scrollbar: true,
            max_height: '540px',
            default_sort: [{ column: 'ordered_at', direction: 'desc' }],
            capabilities: {
                search: true,
                multi_sort: true,
                max_sort_columns: 3,
                column_visibility: true,
                column_ordering: true,
                column_pinning: true,
                column_resizing: true,
                row_selection: true,
                select_all_matching: false,
                clipboard_copy: true,
                context_menu: true,
            },
            selection: {
                enabled: true,
                select_all_matching: false,
                pin_selected_rows: true,
                summaries: [],
                match_columns: [],
                match_reason: null,
            },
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
                key: 'customer_email',
                label: 'Email',
                width: '210px',
                sortable: true,
                searchable: true,
                pinnable: true,
            }),
            createColumnSchema({
                key: 'team_name',
                label: 'Team',
                width: '145px',
                pinnable: true,
            }),
            createColumnSchema({
                key: 'category',
                label: 'Category',
                width: '135px',
                sortable: true,
                pinnable: true,
            }),
            createColumnSchema({
                key: 'is_priority',
                label: 'Priority',
                width: '120px',
                sortable: true,
                pinnable: true,
            }),
            createColumnSchema({
                key: 'items_count',
                label: 'Items',
                width: '105px',
                align: 'right',
                sortable: true,
                pinnable: true,
            }),
            createColumnSchema({
                key: 'amount_cents',
                label: 'Amount',
                width: '135px',
                align: 'right',
                sortable: true,
                pinnable: true,
            }),
            createColumnSchema({
                key: 'channel',
                label: 'Channel',
                width: '115px',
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
                key: 'notes',
                label: 'Notes',
                width: '260px',
                pinnable: true,
            }),
            createColumnSchema({
                key: 'status',
                label: 'Status',
                width: '150px',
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
                ],
            }),
            createFilterSchema({
                key: 'is_priority',
                label: 'Priority',
                type: 'boolean',
            }),
        ],
        data: rows,
        state: {
            per_page: total,
            sort: [{ column: 'ordered_at', direction: 'desc' }],
        },
        meta: {
            mode: 'none',
            current_page: 1,
            per_page: total,
            total,
            total_is_estimate: false,
            total_capped: false,
            last_page: 1,
            from: total > 0 ? 1 : null,
            to: total > 0 ? total : null,
            next_cursor: null,
            prev_cursor: null,
            has_more: false,
            has_previous: false,
        },
        endpoints: {
            page: '/demo/unpaginated',
            get: '/demo/unpaginated/orders',
            set: '/demo/unpaginated/orders/set',
            action: '/demo/unpaginated/orders/action',
        },
        debug: {
            query_count: options?.queryCount ?? 3,
            duration_ms: options?.durationMs ?? 4.25,
            sql: ['SELECT * FROM "orders" ORDER BY "ordered_at" DESC'],
        },
    })
}

function mountUnpaginated(options?: {
    ordersPayload?: TableInitialPayload<OrderCells>
    totalOrdersCount?: number
    withTransport?: boolean
    queryClient?: QueryClient
    attachTo?: HTMLElement
}) {
    const queryClient = options?.queryClient ?? createTestQueryClient()
    const ordersPayload = options?.ordersPayload ?? makeOrdersPayload()

    return {
        queryClient,
        wrapper: mount(UnpaginatedPage, {
            ...(options?.attachTo ? { attachTo: options.attachTo } : {}),
            props: {
                unpaginatedTable: ordersPayload,
                totalOrdersCount: options?.totalOrdersCount ?? ordersPayload.data.length,
                ...(options?.withTransport !== false
                    ? {
                          transport: createMockTransport<TableRow<OrderCells>>(),
                      }
                    : {}),
            },
            global: {
                plugins: [[VueQueryPlugin, { queryClient }], TabulaPlugin],
            },
        }),
    }
}

describe('Demo/Unpaginated.vue', () => {
    beforeEach(() => {
        window.localStorage.clear()
        window.history.replaceState({}, '', '/demo/unpaginated')
        inertiaMocks.get.mockReset()
        inertiaMocks.post.mockReset()
        inertiaMocks.replace.mockReset()
        inertiaMocks.push.mockReset()
        inertiaMocks.reload.mockReset()
    })

    afterEach(() => {
        vi.unstubAllGlobals()
        window.localStorage.clear()
        document.body.innerHTML = ''
    })

    it('renders all unpaginated rows with Showing all N results, zero pagination nav/select, live metrics, and retracted checklist', async () => {
        const rows = Array.from({ length: 8 }, (_, index) => makeOrderRow(index + 1))
        const { wrapper } = mountUnpaginated({
            ordersPayload: makeOrdersPayload({ rows, durationMs: 3.45, queryCount: 3 }),
            totalOrdersCount: 8,
            attachTo: document.body,
        })
        await flushPromises()
        await nextTick()

        try {
            const checklist = wrapper.get('[data-testid="demo-feature-checklist"]')
            expect(
                checklist
                    .get('[data-testid="demo-feature-checklist-toggle"]')
                    .attributes('aria-expanded'),
            ).toBe('false')
            await checklist.get('[data-testid="demo-feature-checklist-toggle"]').trigger('click')
            expect(checklist.get('[data-testid="demo-feature-checklist-panel"]').text()).toContain(
                DEMO_PAGE_FEATURES.unpaginated[0]!.category,
            )

            const panel = wrapper.get('[data-testid="unpaginated-orders-panel"]')
            const table = panel.get('[data-tabula-table="unpaginated_orders"]')

            expect(table.findAll('th[data-tabula-col-header]')).toHaveLength(12)
            expect(table.get('th[data-tabula-col-header="order_number"]').classes()).toContain('sticky')
            expect(table.get('th[data-tabula-col-header="customer_name"]').classes()).toContain('sticky')
            expect(table.get('th[data-tabula-col-header="status"]').classes()).toContain('sticky')

            for (const row of rows) {
                expect(table.text()).toContain(String(row.cells.order_number))
            }

            const pagination = table.get('[data-tabula-pagination]')
            expect(pagination.text()).toContain('Showing all 8 results')
            expect(pagination.find('select').exists()).toBe(false)
            expect(pagination.find('nav').exists()).toBe(false)
            expect(pagination.findAll('button')).toHaveLength(0)

            const metrics = panel.get('[data-testid="unpaginated-orders-metrics"]')
            expect(metrics.text()).toContain('Loaded Rows')
            expect(metrics.text()).toContain('8 / 8')
            expect(metrics.text()).toContain('Pagination Mode')
            expect(metrics.text()).toContain('none')
            expect(metrics.text()).toContain('Page DOM Nodes')
            expect(metrics.text()).toContain('Server Query Time')
            expect(metrics.text()).toContain('3.5 ms')
        } finally {
            wrapper.unmount()
        }
    })

    it('switches maxHeight (540px / 720px / Unbounded) and toggles topScrollbar live', async () => {
        const { wrapper } = mountUnpaginated()
        await flushPromises()

        try {
            const panel = wrapper.get('[data-testid="unpaginated-orders-panel"]')
            const scrollContainer = panel.get('[data-tabula-scroll-container]')
            const gridTable = panel.get('table')

            Object.defineProperty(scrollContainer.element, 'clientWidth', {
                configurable: true,
                get: () => 800,
            })
            Object.defineProperty(gridTable.element, 'scrollWidth', {
                configurable: true,
                get: () => 2000,
            })
            window.dispatchEvent(new Event('resize'))
            await nextTick()

            expect(scrollContainer.attributes('data-tabula-max-height')).toBe('540px')
            expect(scrollContainer.attributes('style')).toContain('max-height: 540px')
            expect(panel.find('[data-tabula-top-scrollbar-row]').exists()).toBe(true)

            await wrapper.get('[data-max-height-option="720px"]').trigger('click')
            await nextTick()
            expect(
                wrapper.get('[data-max-height-option="720px"]').attributes('aria-pressed'),
            ).toBe('true')
            expect(scrollContainer.attributes('data-tabula-max-height')).toBe('720px')
            expect(scrollContainer.attributes('style')).toContain('max-height: 720px')

            await wrapper.get('[data-max-height-option="null"]').trigger('click')
            await nextTick()
            expect(
                wrapper.get('[data-max-height-option="null"]').attributes('aria-pressed'),
            ).toBe('true')
            expect(scrollContainer.attributes('data-tabula-max-height')).toBeUndefined()
            expect(scrollContainer.attributes('style')).toBeUndefined()

            const topToggle = wrapper.get('[data-testid="top-scrollbar-toggle"]')
            expect(topToggle.attributes('aria-checked')).toBe('true')
            expect(topToggle.text()).toContain('On')

            await topToggle.trigger('click')
            await nextTick()
            expect(topToggle.attributes('aria-checked')).toBe('false')
            expect(topToggle.text()).toContain('Off')
            expect(panel.find('[data-tabula-top-scrollbar-row]').exists()).toBe(false)

            await topToggle.trigger('click')
            await nextTick()
            expect(topToggle.attributes('aria-checked')).toBe('true')
            expect(panel.find('[data-tabula-top-scrollbar-row]').exists()).toBe(true)
        } finally {
            wrapper.unmount()
        }
    })

    it('supports selecting across all loaded rows without rendering Select all matching banner, and handles 0 results cleanly', async () => {
        const rows = [makeOrderRow(1), makeOrderRow(2), makeOrderRow(3), makeOrderRow(4)]
        const { wrapper } = mountUnpaginated({
            ordersPayload: makeOrdersPayload({ rows }),
            totalOrdersCount: 4,
        })
        await flushPromises()

        try {
            const table = wrapper.get('[data-tabula-table="unpaginated_orders"]')
            const selectAllCheckbox = table.get('input[data-tabula-select-all-page]')
            await selectAllCheckbox.setValue(true)
            await nextTick()

            const bulkBar = table.get('[data-tabula-bulk-bar]')
            expect(bulkBar.text()).toContain('4 selected')
            expect(bulkBar.find('[data-tabula-select-all-matching]').exists()).toBe(false)
            expect(bulkBar.text()).not.toContain('Select all matching')

            await wrapper.setProps({
                unpaginatedTable: makeOrdersPayload({ rows: [] }),
                totalOrdersCount: 0,
            })
            await flushPromises()

            const pagination = wrapper.get('[data-tabula-pagination]')
            expect(pagination.text()).toContain('0 results')
            expect(pagination.find('select').exists()).toBe(false)
            expect(pagination.find('nav').exists()).toBe(false)
        } finally {
            wrapper.unmount()
        }
    })

    it('renders single unpaginated orders view without multi-table stress slice tabs', async () => {
        const { wrapper } = mountUnpaginated({
            totalOrdersCount: 40,
        })
        await flushPromises()

        try {
            expect(wrapper.find('[data-unpaginated-tab="stress"]').exists()).toBe(false)
            expect(wrapper.find('[data-testid="unpaginated-stress-panel"]').exists()).toBe(false)
            expect(wrapper.find('[data-testid="unpaginated-orders-panel"]').exists()).toBe(true)
            expect(wrapper.get('[data-testid="unpaginated-orders-metrics"]').text()).toContain('40')
        } finally {
            wrapper.unmount()
        }
    })
})

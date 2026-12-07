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
import UnpaginatedPage from '@/Pages/Demo/Unpaginated.vue'
import type { TabulaCellRecord, UnpaginatedSliceSize } from '@/types/demo'
import type {
    UnpaginatedOrdersTableCells,
    UnpaginatedStressSliceTableCells,
} from '@/types/tabula'

type OrderCells = TabulaCellRecord<UnpaginatedOrdersTableCells>
type StressCells = TabulaCellRecord<UnpaginatedStressSliceTableCells>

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

function makeStressRow(
    id: number,
    overrides: Partial<StressCells> = {},
): TableRow<StressCells> {
    return createTableRow<StressCells>(
        {
            _key: `tb1_stress_${id}`,
            cells: {
                id,
                reference_code: `SHP-${String(id).padStart(7, '0')}`,
                organization_name: `Org ${id}`,
                region_code: 'NA-EAST',
                warehouse_code: 'WH-JFK',
                carrier_name: 'Atlas Air',
                priority: 'express',
                declared_value_cents: 120_000 + id * 50,
                is_insured: id % 2 === 0,
                status: 'in_transit',
                ...overrides,
            },
        },
        id - 1,
    )
}

function makeStressPayload(options?: {
    rows?: TableRow<StressCells>[]
    durationMs?: number
    queryCount?: number
}): TableInitialPayload<StressCells> {
    const rows = options?.rows ?? [makeStressRow(1), makeStressRow(2), makeStressRow(3)]
    const total = rows.length

    return createTablePayload<StressCells>({
        schema: {
            name: 'unpaginated_stress_slice',
            inertia_prop: 'unpaginatedStressTable',
            url_param_prefix: 'unpag_stress',
            transport: 'tanstack-query',
            pagination_mode: 'none',
            top_scrollbar: true,
            max_height: '520px',
            default_sort: [{ column: 'id', direction: 'asc' }],
            capabilities: {
                search: true,
                multi_sort: true,
                max_sort_columns: 3,
                column_visibility: true,
                column_pinning: true,
                column_resizing: true,
            },
        },
        columns: [
            createColumnSchema({
                key: 'id',
                label: 'ID',
                width: '96px',
                sortable: true,
                pinnable: true,
                default_pin: 'left',
            }),
            createColumnSchema({
                key: 'reference_code',
                label: 'Reference',
                width: '155px',
                sortable: true,
                searchable: true,
                pinnable: true,
                default_pin: 'left',
            }),
            createColumnSchema({ key: 'organization_name', label: 'Organization', pinnable: true }),
            createColumnSchema({ key: 'region_code', label: 'Region', pinnable: true }),
            createColumnSchema({ key: 'warehouse_code', label: 'Warehouse', pinnable: true }),
            createColumnSchema({ key: 'carrier_name', label: 'Carrier', pinnable: true }),
            createColumnSchema({ key: 'priority', label: 'Priority', sortable: true, pinnable: true }),
            createColumnSchema({
                key: 'declared_value_cents',
                label: 'Declared Value',
                sortable: true,
                pinnable: true,
            }),
            createColumnSchema({ key: 'is_insured', label: 'Insured', pinnable: true }),
            createColumnSchema({
                key: 'status',
                label: 'Status',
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
                    { value: 'in_transit', label: 'In Transit' },
                    { value: 'delivered', label: 'Delivered' },
                ],
            }),
            createFilterSchema({
                key: 'priority',
                label: 'Priority',
                type: 'select',
                options: [
                    { value: 'express', label: 'Express' },
                    { value: 'critical', label: 'Critical' },
                ],
            }),
            createFilterSchema({
                key: 'is_insured',
                label: 'Insured',
                type: 'boolean',
            }),
        ],
        data: rows,
        state: {
            per_page: total,
            sort: [{ column: 'id', direction: 'asc' }],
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
            get: '/demo/unpaginated/stress-slice',
            set: '/demo/unpaginated/stress-slice/set',
            action: null,
        },
        debug: {
            query_count: options?.queryCount ?? 5,
            duration_ms: options?.durationMs ?? 7.89,
            sql: ['SELECT * FROM "stress_shipments" WHERE "id" <= 500 ORDER BY "id" ASC'],
        },
    })
}

function mountUnpaginated(options?: {
    ordersPayload?: TableInitialPayload<OrderCells>
    stressPayload?: TableInitialPayload<StressCells> | undefined
    activeSlice?: UnpaginatedSliceSize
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
                unpaginatedStressTable: options?.stressPayload,
                activeSlice: options?.activeSlice ?? 500,
                totalOrdersCount: options?.totalOrdersCount ?? ordersPayload.data.length,
                ...(options?.withTransport !== false
                    ? {
                          transport: createMockTransport<TableRow<OrderCells>>(),
                          stressTransport: createMockTransport<TableRow<StressCells>>(),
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
            expect(metrics.text()).toContain('Loaded Rows (100% of table)')
            expect(metrics.text()).toContain('8 / 8')
            expect(metrics.text()).toContain('100%')
            expect(metrics.text()).toContain('Pagination Mode')
            expect(metrics.text()).toContain('none')
            expect(metrics.text()).toContain('DOM Node Count')
            expect(metrics.text()).toContain('Server SQL Duration (ms)')
            expect(metrics.text()).toContain('3.45 ms')

            const domNodeValue = Number(
                metrics
                    .get('[data-metric-key="dom_nodes"] dd')
                    .text()
                    .replace(/,/g, ''),
            )
            expect(domNodeValue).toBeGreaterThan(100)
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

    it('switches to Stress tab, renders 10x7 TableSkeleton while deferred prop is undefined, hydrates, and handles empty stress DB banner', async () => {
        const { wrapper } = mountUnpaginated({
            stressPayload: undefined,
            activeSlice: 500,
        })
        await flushPromises()

        try {
            const ordersTab = wrapper.get('[data-unpaginated-tab="orders"]')
            const stressTab = wrapper.get('[data-unpaginated-tab="stress"]')
            expect(ordersTab.attributes('aria-selected')).toBe('true')
            expect(stressTab.attributes('aria-selected')).toBe('false')

            await stressTab.trigger('click')
            await flushPromises()

            expect(stressTab.attributes('aria-selected')).toBe('true')
            const stressPanel = wrapper.get('[data-testid="unpaginated-stress-panel"]')
            expect(
                wrapper.get('[data-testid="unpaginated-stress-deferred-status"]').text(),
            ).toContain('Streaming Deferred Prop')

            const skeleton = stressPanel.get(
                '[role="status"][aria-busy="true"][aria-label="Loading table data"]',
            )
            expect(skeleton.findAll('tr[data-tabula-skeleton-row]')).toHaveLength(10)
            expect(skeleton.findAll('[data-tabula-skeleton-header] th')).toHaveLength(7)
            expect(skeleton.get('[data-tabula-max-height]').attributes('data-tabula-max-height')).toBe(
                '520px',
            )

            // Hydrate deferred prop with 3 rows
            await wrapper.setProps({
                unpaginatedStressTable: makeStressPayload({
                    rows: [makeStressRow(1), makeStressRow(2), makeStressRow(3)],
                    durationMs: 6.75,
                    queryCount: 5,
                }),
            })
            await flushPromises()

            expect(
                wrapper.get('[data-testid="unpaginated-stress-deferred-status"]').text(),
            ).toContain('Slice <= 500 Hydrated')
            expect(stressPanel.find('[aria-label="Loading table data"]').exists()).toBe(false)
            const stressTable = stressPanel.get('[data-tabula-table="unpaginated_stress_slice"]')
            expect(stressTable.text()).toContain('SHP-0000001')
            expect(stressTable.text()).toContain('SHP-0000003')
            expect(stressTable.get('[data-tabula-pagination]').text()).toContain(
                'Showing all 3 results',
            )
            expect(stressTable.get('[data-tabula-pagination]').find('nav').exists()).toBe(false)
            expect(stressTable.get('[data-tabula-pagination]').find('select').exists()).toBe(false)

            const stressMetrics = stressPanel.get('[data-testid="unpaginated-stress-metrics"]')
            expect(stressMetrics.text()).toContain('Loaded Rows')
            expect(stressMetrics.text()).toContain('3')
            expect(stressMetrics.text()).toContain('none')
            expect(stressMetrics.text()).toContain('6.75 ms')
            expect(stressPanel.find('[data-testid="unpaginated-stress-empty-banner"]').exists()).toBe(
                false,
            )

            // Empty stress DB degrades cleanly with guidance banner
            await wrapper.setProps({
                unpaginatedStressTable: makeStressPayload({ rows: [] }),
            })
            await flushPromises()

            const emptyBanner = stressPanel.get('[data-testid="unpaginated-stress-empty-banner"]')
            expect(emptyBanner.text()).toContain('php artisan demo:seed-stress --rows=5000')
            expect(stressPanel.get('[data-tabula-pagination]').text()).toContain('0 results')
        } finally {
            wrapper.unmount()
        }
    })

    it('supports keyboard tab navigation, initializes Stress tab from URL query, triggers router.get on slice pills, and forwards slice= via httpClient', async () => {
        window.history.replaceState({}, '', '/demo/unpaginated?slice=1000')

        const queryClient = createTestQueryClient()
        const removeQueriesSpy = vi.spyOn(queryClient, 'removeQueries')

        const stressPayload = makeStressPayload({
            rows: [makeStressRow(1), makeStressRow(2)],
            durationMs: 5.5,
            queryCount: 5,
        })
        const refreshedStressPayload: TableRefreshPayload<StressCells> = {
            ...makeStressPayload({
                rows: [makeStressRow(10, { reference_code: 'SHP-0000010' })],
                durationMs: 8.12,
                queryCount: 5,
            }),
            schema: null,
        }

        const fetchSpy = vi.fn<typeof fetch>().mockResolvedValue(
            new Response(JSON.stringify(refreshedStressPayload), {
                status: 200,
                headers: { 'Content-Type': 'application/json' },
            }),
        )
        vi.stubGlobal('fetch', fetchSpy)

        const { wrapper } = mountUnpaginated({
            stressPayload,
            activeSlice: 1000,
            withTransport: false,
            queryClient,
        })
        await flushPromises()

        try {
            // Starts on stress tab because URL includes ?slice=1000
            const stressTab = wrapper.get('[data-unpaginated-tab="stress"]')
            expect(stressTab.attributes('aria-selected')).toBe('true')
            expect(
                wrapper.get('[data-slice-option="1000"]').attributes('aria-pressed'),
            ).toBe('true')

            // Sorting stress table triggers stressTableOptions.httpClient appending ?slice=1000 & updating SQL duration
            const idHeaderBtn = wrapper
                .get('[data-tabula-table="unpaginated_stress_slice"]')
                .get('th[data-tabula-col-header="id"] button')
            await idHeaderBtn.trigger('click')
            await flushPromises()

            expect(fetchSpy).toHaveBeenCalledTimes(1)
            const requestedUrl = String(fetchSpy.mock.calls[0]?.[0])
            expect(requestedUrl).toContain('slice=1000')
            expect(wrapper.get('[data-testid="unpaginated-stress-metrics"]').text()).toContain(
                '8.12 ms',
            )

            // Clicking active slice 1000 is a no-op
            await wrapper.get('[data-slice-option="1000"]').trigger('click')
            expect(inertiaMocks.get).not.toHaveBeenCalled()

            // Clicking 2,500 and 5,000 invalidates cache and calls router.get with preserveState: true
            for (const targetSlice of [2500, 5000] as const) {
                await wrapper.get(`[data-slice-option="${targetSlice}"]`).trigger('click')
                expect(removeQueriesSpy).toHaveBeenCalledWith({
                    queryKey: ['/demo/unpaginated/stress-slice'],
                })
                expect(inertiaMocks.get).toHaveBeenLastCalledWith(
                    '/demo/unpaginated',
                    { slice: targetSlice },
                    expect.objectContaining({
                        preserveState: true,
                        preserveScroll: true,
                        only: ['unpaginatedStressTable', 'activeSlice'],
                    }),
                )
            }

            // Keyboard Left/Home/End navigation across tabs
            await stressTab.trigger('keydown', { key: 'ArrowLeft' })
            expect(
                wrapper.get('[data-unpaginated-tab="orders"]').attributes('aria-selected'),
            ).toBe('true')

            await wrapper.get('[data-unpaginated-tab="orders"]').trigger('keydown', { key: 'End' })
            expect(
                wrapper.get('[data-unpaginated-tab="stress"]').attributes('aria-selected'),
            ).toBe('true')

            await stressTab.trigger('keydown', { key: 'Home' })
            expect(
                wrapper.get('[data-unpaginated-tab="orders"]').attributes('aria-selected'),
            ).toBe('true')
        } finally {
            wrapper.unmount()
        }
    })
})

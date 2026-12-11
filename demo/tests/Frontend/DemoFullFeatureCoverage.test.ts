import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, type ComponentPublicInstance } from 'vue'
import {
    DataTable,
    TabulaPlugin,
    type ComponentInteractionResponse,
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
import { DEFAULT_DEMO_NAV } from '@/types/demo'
import ChannelPillCell from '@/components/tabula/ChannelPillCell.vue'
import ActionsPage from '@/Pages/Demo/Actions.vue'
import ComponentsPage from '@/Pages/Demo/Components.vue'
import DetailsAndQueryingPage from '@/Pages/Demo/DetailsAndQuerying.vue'
import OrdersPage from '@/Pages/Demo/Orders.vue'
import ViewModesPage from '@/Pages/Demo/ViewModes.vue'
import ViewsAndIoPage from '@/Pages/Demo/ViewsAndIo.vue'
import {
    DEMO_THEME_PRESETS,
    type DemoOrderCells,
    type DemoTeamSummary,
    type TabulaCellRecord,
} from '@/types/demo'
import type {
    ActionsShowcaseTableCells,
    ComponentsCatalogTableCells,
    CustomersDashboardTableCells,
    DetailsAndQueryingTableCells,
    InvoicesDashboardTableCells,
    ProductsCollectionTableCells,
    ProductsQueryBuilderTableCells,
    ViewModesShowcaseTableCells,
    ViewsAndIoOrdersTableCells,
} from '@/types/tabula'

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
    Link: defineComponent({
        name: 'InertiaLinkStub',
        props: {
            href: {
                type: String,
                required: true,
            },
        },
        setup(props, { slots }) {
            return () => h('a', { href: props.href }, slots.default?.())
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

type InvokeMock = (
    interaction: string,
    payload?: Record<string, unknown>,
) => Promise<ComponentInteractionResponse<Record<string, unknown>>>

describe('Demo full feature coverage (frontend)', () => {
    beforeEach(() => {
        window.history.replaceState({}, '', '/demo/orders')
        inertiaMocks.post.mockReset()
        inertiaMocks.get.mockReset()
        inertiaMocks.replace.mockReset()
        inertiaMocks.push.mockReset()
        inertiaMocks.reload.mockReset()
        inertiaMocks.post.mockImplementation((_url, _data, options?: { onFinish?: () => void }) => {
            options?.onFinish?.()
        })
        inertiaMocks.get.mockImplementation((_url, _data, options?: { onFinish?: () => void }) => {
            options?.onFinish?.()
        })
    })

    afterEach(() => {
        vi.useRealTimers()
        vi.unstubAllGlobals()
    })

    it('supports LoadMore pagination and extended display switchers on Orders.vue while keeping 4-key core posts', async () => {
        const queryClient = createTestQueryClient()
        const removeQueriesSpy = vi.spyOn(queryClient, 'removeQueries')
        const observeSpy = vi.fn()
        const disconnectSpy = vi.fn()

        class MockIntersectionObserver {
            readonly root: Element | Document | null = null
            readonly rootMargin = ''
            readonly thresholds: readonly number[] = []
            constructor(_callback: IntersectionObserverCallback) {}
            observe = observeSpy
            unobserve = vi.fn()
            disconnect = disconnectSpy
            takeRecords = vi.fn(() => [])
        }

        vi.stubGlobal('IntersectionObserver', MockIntersectionObserver)

        const payload = createTablePayload<DemoOrderCells>({
            schema: {
                name: 'orders',
                inertia_prop: 'ordersTable',
                transport: 'tanstack-query',
                pagination_mode: 'load_more',
                count_strategy: 'exact',
                url_history_mode: 'replace',
                default_density: 'spacious',
                default_sort: [
                    { column: 'status', direction: 'desc' },
                    { column: 'ordered_at', direction: 'asc' },
                ],
                search: {
                    placeholder: 'Search order #...',
                    debounce_ms: 250,
                    min_length: 1,
                    max_length: 100,
                    mode: 'starts_with',
                } as NonNullable<TableInitialPayload<DemoOrderCells>['schema']['search']> & {
                    mode: string
                },
            },
            columns: [
                createColumnSchema({
                    key: 'order_number',
                    label: 'Order #',
                    sortable: true,
                    default_pin: 'left',
                    meta: {
                        theme: 'minimal',
                        auto_load_on_scroll: true,
                        multi_default_sort: true,
                    },
                }),
                createColumnSchema({
                    key: 'customer_name',
                    label: 'Customer',
                    sortable: false,
                }),
            ],
            data: [
                createTableRow<DemoOrderCells>({
                    _key: 'ord-1',
                    cells: {
                        order_number: 'ORD-5001',
                        customer_name: 'Ada Lovelace',
                        status: 'processing',
                        category: 'software',
                        amount_cents: 25000,
                        items_count: 3,
                        is_priority: true,
                        shipped_at: null,
                        ordered_at: '2026-12-01T10:00:00Z',
                    },
                }),
            ],
            meta: {
                mode: 'load_more',
                per_page: 10,
                total: 240,
                next_cursor: 'cursor-next-1',
                prev_cursor: null,
                has_more: true,
                has_previous: false,
            },
            endpoints: {
                page: '/demo/orders',
                get: '/demo/orders/data',
                set: null,
                action: null,
            },
        })

        const wrapper = mount(OrdersPage, {
            props: {
                ordersTable: payload,
                showcase: {
                    pagination_mode: 'load_more',
                    count_strategy: 'exact',
                    transport_mode: 'tanstack-query',
                    url_history_mode: 'replace',
                },
                transport: createMockTransport<TableRow<DemoOrderCells>>(),
            },
            global: {
                plugins: [[VueQueryPlugin, { queryClient }], TabulaPlugin],
            },
        })
        await flushPromises()

        try {
            expect(
                wrapper
                    .get('button[data-showcase-group="pagination_mode"][data-showcase-value="load_more"]')
                    .attributes('aria-pressed'),
            ).toBe('true')
            expect(
                wrapper
                    .get('button[data-showcase-group="search_mode"][data-showcase-value="starts_with"]')
                    .attributes('aria-pressed'),
            ).toBe('true')
            expect(
                wrapper
                    .get('button[data-showcase-group="density"][data-showcase-value="spacious"]')
                    .attributes('aria-pressed'),
            ).toBe('true')
            expect(
                wrapper
                    .get('button[data-showcase-group="theme"][data-showcase-value="minimal"]')
                    .attributes('aria-pressed'),
            ).toBe('true')
            expect(
                wrapper
                    .get('button[data-showcase-group="auto_load_on_scroll"][data-showcase-value="true"]')
                    .attributes('aria-pressed'),
            ).toBe('true')
            expect(
                wrapper
                    .get('button[data-showcase-group="multi_default_sort"][data-showcase-value="true"]')
                    .attributes('aria-pressed'),
            ).toBe('true')

            expect(wrapper.get('[data-tabula-table="orders"]').attributes('data-tabula-theme')).toBe(
                'minimal',
            )
            const loadMoreButton = wrapper.get('[data-tabula-load-more="true"]')
            expect(observeSpy).toHaveBeenCalledTimes(1)
            expect(observeSpy).toHaveBeenCalledWith(loadMoreButton.element)

            // Display switchers post ONLY the changed display key
            await wrapper
                .get('button[data-showcase-group="search_mode"][data-showcase-value="exact"]')
                .trigger('click')
            expect(removeQueriesSpy).toHaveBeenCalledWith({
                queryKey: ['/demo/orders/data'],
            })
            expect(inertiaMocks.post).toHaveBeenLastCalledWith(
                '/demo/orders/showcase',
                { search_mode: 'exact' },
                expect.objectContaining({ preserveScroll: true }),
            )

            await wrapper
                .get('button[data-showcase-group="density"][data-showcase-value="compact"]')
                .trigger('click')
            expect(inertiaMocks.post).toHaveBeenLastCalledWith(
                '/demo/orders/showcase',
                { density: 'compact' },
                expect.objectContaining({ preserveScroll: true }),
            )

            await wrapper
                .get('button[data-showcase-group="auto_load_on_scroll"][data-showcase-value="false"]')
                .trigger('click')
            expect(inertiaMocks.post).toHaveBeenLastCalledWith(
                '/demo/orders/showcase',
                { auto_load_on_scroll: false },
                expect.objectContaining({ preserveScroll: true }),
            )

            // Core pagination switcher still posts ONLY the 4 core keys
            await wrapper
                .get('button[data-showcase-group="pagination_mode"][data-showcase-value="offset"]')
                .trigger('click')
            expect(inertiaMocks.post).toHaveBeenLastCalledWith(
                '/demo/orders/showcase',
                {
                    pagination_mode: 'offset',
                    count_strategy: 'exact',
                    transport_mode: 'tanstack-query',
                    url_history_mode: 'replace',
                },
                expect.objectContaining({ preserveScroll: true }),
            )
        } finally {
            wrapper.unmount()
        }

        expect(disconnectSpy).toHaveBeenCalledTimes(1)
    })

    it('renders ChannelPillCell as an interactive cycler when cycle_channel is allowed and read-only otherwise', async () => {
        const invoke = vi.fn<InvokeMock>().mockResolvedValue({
            ok: true,
            status: 'success',
            refresh: 'row',
            meta: { channel: 'api' },
        })
        const column = createColumnSchema({
            key: 'channel_pill',
            label: 'Channel',
            component: {
                name: 'demo:channel-pill',
                props: {
                    tones: {
                        web: 'info',
                        api: 'success',
                        sales: 'warning',
                        partner: 'neutral',
                    },
                },
                interactions: [{ name: 'cycle_channel' }],
            },
        })
        const row = createTableRow({
            _key: 'row-1',
            cells: { channel_pill: 'web' },
        })

        const interactive = mount(ChannelPillCell, {
            props: {
                value: 'web',
                row,
                column,
                componentProps: {
                    tones: { web: 'info', api: 'success', sales: 'warning', partner: 'neutral' },
                },
                allowedInteractions: ['cycle_channel'],
                isBusy: false,
                error: null,
                invoke,
            },
        })

        try {
            const btn = interactive.get('button[data-channel-cycle]')
            expect(btn.text()).toBe('Web')
            await btn.trigger('click')
            await flushPromises()
            expect(invoke).toHaveBeenCalledWith('cycle_channel', { value: 'api' })
        } finally {
            interactive.unmount()
        }

        const readonly = mount(ChannelPillCell, {
            props: {
                value: 'sales',
                row,
                column,
                componentProps: {
                    tones: { web: 'info', api: 'success', sales: 'warning', partner: 'neutral' },
                },
                allowedInteractions: [],
                isBusy: false,
                error: 'Permission denied',
                invoke,
            },
        })

        try {
            expect(readonly.find('button[data-channel-cycle]').exists()).toBe(false)
            expect(readonly.text()).toContain('Sales')
            expect(readonly.get('[role="alert"]').text()).toBe('Permission denied')
        } finally {
            readonly.unmount()
        }
    })

    it('surfaces confirm/undo, step(5), and channel cycling highlights on Components.vue', async () => {
        type ComponentsCells = TabulaCellRecord<ComponentsCatalogTableCells>
        const queryClient = createTestQueryClient()
        const payload = createTablePayload<ComponentsCells>({
            schema: {
                name: 'components_catalog',
                inertia_prop: 'componentsCatalogTable',
                transport: 'fetch',
                pagination_mode: 'offset',
                per_page_options: [10],
                default_per_page: 10,
            },
            columns: [createColumnSchema({ key: 'order_number', label: 'Order #' })],
            data: [],
            endpoints: {
                page: '/demo/components',
                get: '/demo/components/data',
                set: null,
                action: null,
            },
        })

        const wrapper = mount(ComponentsPage, {
            props: {
                componentsCatalogTable: payload,
                recentRevealLogs: [],
                transport: createMockTransport<TableRow<ComponentsCells>>(),
            },
            global: {
                plugins: [
                    [VueQueryPlugin, { queryClient }],
                    [TabulaPlugin, { themes: DEMO_THEME_PRESETS }],
                ],
            },
        })
        await flushPromises()

        try {
            const callout = wrapper.get('[data-testid="components-ux-callout"]').text()
            expect(callout).toContain('step(5)')
            expect(callout).toContain("undo('revert_amount')")
            expect(callout).toContain('Channel')
        } finally {
            wrapper.unmount()
        }
    })

    it('switches quick_create_position, row_actions_menu, and cohort rule on Actions.vue via router.get', async () => {
        type ActionsCells = TabulaCellRecord<ActionsShowcaseTableCells>
        window.history.replaceState({}, '', '/demo/actions')
        const queryClient = createTestQueryClient()

        const payload = createTablePayload<ActionsCells>({
            schema: {
                name: 'actions_showcase',
                inertia_prop: 'actionsTable',
                transport: 'tanstack-query',
                pagination_mode: 'offset',
                per_page_options: [10],
                default_per_page: 10,
                quick_create: {
                    position: 'top',
                    trigger_label: 'Quick add order',
                    fields: [],
                },
                row_actions_menu: {
                    enabled: true,
                    label: 'Row Actions',
                    trigger_style: 'button',
                },
                selection: {
                    enabled: true,
                    select_all_matching: true,
                    summaries: ['amount_cents'],
                    match_columns: [],
                    match_reason: 'Closure cohort',
                    pin_selected_rows: true,
                },
            },
            columns: [createColumnSchema({ key: 'order_number', label: 'Order #' })],
            data: [],
            endpoints: {
                page: '/demo/actions',
                get: '/demo/actions/data',
                set: '/demo/actions/set',
                action: '/demo/actions/action',
            },
        })

        const wrapper = mount(ActionsPage, {
            props: {
                actionsTable: payload,
                transport: createMockTransport<TableRow<ActionsCells>>(),
            },
            global: {
                plugins: [
                    [VueQueryPlugin, { queryClient }],
                    [TabulaPlugin, { themes: DEMO_THEME_PRESETS }],
                ],
            },
        })
        await flushPromises()

        try {
            expect(wrapper.text()).toContain('Workflow ActionGroup')
            expect(wrapper.text()).toContain('Queued Bulk Audit')

            expect(
                wrapper
                    .get('button[data-action-control="quick_create_position"][data-action-value="top"]')
                    .attributes('aria-pressed'),
            ).toBe('true')
            expect(
                wrapper
                    .get('button[data-action-control="row_actions_menu"][data-action-value="1"]')
                    .attributes('aria-pressed'),
            ).toBe('true')
            expect(
                wrapper
                    .get('button[data-action-control="cohort"][data-action-value="closure"]')
                    .attributes('aria-pressed'),
            ).toBe('true')

            await wrapper
                .get('button[data-action-control="quick_create_position"][data-action-value="bottom"]')
                .trigger('click')

            expect(inertiaMocks.get).toHaveBeenCalledWith(
                '/demo/actions',
                {
                    quick_create_position: 'bottom',
                    row_actions_menu: '1',
                    cohort: 'closure',
                },
                expect.objectContaining({ preserveScroll: true }),
            )
        } finally {
            wrapper.unmount()
        }
    })

    it('switches preference_driver, state_driver, export_mode, and default_view on ViewsAndIo.vue', async () => {
        type OrdersCells = TabulaCellRecord<ViewsAndIoOrdersTableCells>
        type CustomersCells = TabulaCellRecord<CustomersDashboardTableCells>
        type InvoicesCells = TabulaCellRecord<InvoicesDashboardTableCells>
        window.history.replaceState({}, '', '/demo/views-and-io?export_mode=queued')
        const queryClient = createTestQueryClient()

        const viewsOrdersTable = createTablePayload<OrdersCells>({
            schema: {
                name: 'views_and_io_orders',
                inertia_prop: 'viewsOrdersTable',
                url_param_prefix: 'orders',
                transport: 'tanstack-query',
                pagination_mode: 'offset',
                per_page_options: [10],
                default_per_page: 10,
                preference_driver: 'session',
                state_driver: 'database',
            },
            columns: [createColumnSchema({ key: 'order_number', label: 'Order #' })],
            data: [],
            state: {
                view: 'preset:high_value_usd',
            },
            endpoints: {
                page: '/demo/views-and-io',
                get: '/demo/views-and-io/data',
                set: null,
                action: null,
            },
        })

        const customersTable = createTablePayload<CustomersCells>({
            schema: { name: 'customers', inertia_prop: 'customersTable', transport: 'fetch' },
            columns: [createColumnSchema({ key: 'name', label: 'Name' })],
            data: [],
            endpoints: {
                page: '/demo/views-and-io',
                get: '/demo/views-and-io/customers',
                set: null,
                action: null,
            },
        })

        const invoicesTable = createTablePayload<InvoicesCells>({
            schema: { name: 'invoices', inertia_prop: 'invoicesTable', transport: 'fetch' },
            columns: [createColumnSchema({ key: 'invoice_number', label: 'Invoice #' })],
            data: [],
            endpoints: {
                page: '/demo/views-and-io',
                get: '/demo/views-and-io/invoices',
                set: null,
                action: null,
            },
        })

        const wrapper = mount(ViewsAndIoPage, {
            props: {
                viewsOrdersTable,
                customersTable,
                invoicesTable,
                filterLayout: 'toolbar',
                transport: createMockTransport<TableRow<OrdersCells>>(),
            },
            global: {
                plugins: [
                    [VueQueryPlugin, { queryClient }],
                    [TabulaPlugin, { themes: DEMO_THEME_PRESETS }],
                ],
            },
        })
        await flushPromises()

        try {
            expect(
                wrapper.get('button[data-preference-driver="session"]').attributes('aria-pressed'),
            ).toBe('true')
            expect(
                wrapper.get('button[data-state-driver="database"]').attributes('aria-pressed'),
            ).toBe('true')
            expect(
                wrapper.get('button[data-export-mode="queued"]').attributes('aria-pressed'),
            ).toBe('true')
            expect(
                wrapper.get('button[data-default-view="high_value_usd"]').attributes('aria-pressed'),
            ).toBe('true')

            await wrapper.get('button[data-preference-driver="client"]').trigger('click')
            expect(inertiaMocks.get).toHaveBeenCalledWith(
                '/demo/views-and-io',
                {
                    filter_layout: 'toolbar',
                    preference_driver: 'client',
                    state_driver: 'database',
                    export_mode: 'queued',
                    default_view: 'high_value_usd',
                },
                expect.objectContaining({ preserveScroll: true }),
            )
        } finally {
            wrapper.unmount()
        }
    })

    it('switches expand_mode and grouped on DetailsAndQuerying.vue and applies structured search chips', async () => {
        type DetailsCells = TabulaCellRecord<DetailsAndQueryingTableCells>
        vi.useFakeTimers()
        window.history.replaceState({}, '', '/demo/details-and-querying')
        const queryClient = createTestQueryClient()
        const transport = createMockTransport<TableRow<DetailsCells>>()

        const payload = createTablePayload<DetailsCells>({
            schema: {
                name: 'details_and_querying',
                inertia_prop: 'detailsTable',
                transport: 'fetch',
                pagination_mode: 'offset',
                per_page_options: [10],
                default_per_page: 10,
                search: {
                    placeholder: 'Structured search...',
                    debounce_ms: 50,
                    min_length: 1,
                    max_length: 100,
                    structured: true,
                },
                row_component: {
                    name: 'tabula:expandable-row',
                    props: { mode: 'eager', presentation: 'inline' },
                    interactions: [],
                },
            },
            columns: [createColumnSchema({ key: 'order_number', label: 'Order #' })],
            data: [],
            state: {
                group_by: 'status',
            },
            endpoints: {
                page: '/demo/details-and-querying',
                get: '/demo/details-and-querying/data',
                set: null,
                action: null,
            },
        })

        const teams: DemoTeamSummary[] = [
            { id: 1, name: 'North America Ops', slug: 'north-america', region: 'NA' },
        ]

        const wrapper = mount(DetailsAndQueryingPage, {
            props: {
                detailsTable: payload,
                presentation: 'inline',
                teams,
                transport,
            },
            global: {
                plugins: [
                    [VueQueryPlugin, { queryClient }],
                    [TabulaPlugin, { themes: DEMO_THEME_PRESETS }],
                ],
            },
        })
        await flushPromises()

        try {
            expect(
                wrapper.get('button[data-expand-mode="eager"]').attributes('aria-pressed'),
            ).toBe('true')
            expect(
                wrapper.get('button[data-grouped-toggle="1"]').attributes('aria-pressed'),
            ).toBe('true')

            for (const chip of ['status:completed', '-status:cancelled', 'amount_cents:>=50000']) {
                await wrapper.get(`button[data-structured-search-chip="${chip}"]`).trigger('click')
                const input = wrapper.get('input[type="search"]').element as HTMLInputElement
                expect(input.value).toBe(chip)
                vi.advanceTimersByTime(60)
                await flushPromises()
            }

            expect(transport.getCalls.map((call) => call.state.search)).toEqual([
                'status:completed',
                '-status:cancelled',
                'amount_cents:>=50000',
            ])

            await wrapper.get('button[data-structured-search-clear]').trigger('click')
            expect((wrapper.get('input[type="search"]').element as HTMLInputElement).value).toBe('')

            await wrapper.get('button[data-grouped-toggle="0"]').trigger('click')
            expect(inertiaMocks.get).toHaveBeenCalledWith(
                '/demo/details-and-querying',
                {
                    presentation: 'inline',
                    expand_mode: 'eager',
                    grouped: '0',
                },
                expect.objectContaining({ preserveScroll: true }),
            )
        } finally {
            wrapper.unmount()
        }
    })

    it('renders #filter-min_line_items callback filter slot on DetailsAndQuerying.vue and updates or clears state.filters', async () => {
        type DetailsCells = TabulaCellRecord<DetailsAndQueryingTableCells>
        window.history.replaceState({}, '', '/demo/details-and-querying')
        const queryClient = createTestQueryClient()
        const transport = createMockTransport<TableRow<DetailsCells>>()

        const payload = createTablePayload<DetailsCells>({
            schema: {
                name: 'details_and_querying',
                inertia_prop: 'detailsTable',
                transport: 'fetch',
                pagination_mode: 'offset',
                per_page_options: [10],
                default_per_page: 10,
                filters: [
                    createFilterSchema({
                        key: 'min_line_items',
                        label: 'Min Line Items',
                        type: 'callback',
                        placeholder: 'e.g. 3',
                    }),
                ],
            },
            columns: [createColumnSchema({ key: 'order_number', label: 'Order #' })],
            data: [],
            state: {
                filters: { min_line_items: 2 },
            },
            endpoints: {
                page: '/demo/details-and-querying',
                get: '/demo/details-and-querying/data',
                set: null,
                action: null,
            },
        })

        const wrapper = mount(DetailsAndQueryingPage, {
            props: {
                detailsTable: payload,
                presentation: 'inline',
                teams: [],
                transport,
            },
            global: {
                plugins: [
                    [VueQueryPlugin, { queryClient }],
                    [TabulaPlugin, { themes: DEMO_THEME_PRESETS }],
                ],
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        try {
            const filterContainer = wrapper.get('[data-tabula-filter="min_line_items"]')
            const label = filterContainer.get('label')
            const input = filterContainer.get('input[type="number"]')

            expect(label.text()).toBe('Min Line Items')
            expect(label.attributes('for')).toBe('tabula-filter-details_and_querying-min_line_items')
            expect(input.attributes('id')).toBe('tabula-filter-details_and_querying-min_line_items')
            expect(input.attributes('min')).toBe('0')
            expect(input.attributes('max')).toBe('50')
            expect(input.attributes('step')).toBe('1')
            expect(input.attributes('placeholder')).toBe('e.g. 3')
            expect((input.element as HTMLInputElement).value).toBe('2')

            await input.setValue('4')
            await flushPromises()
            expect(transport.getCalls.at(-1)?.state.filters).toEqual({ min_line_items: 4 })

            await input.setValue('75')
            await flushPromises()
            expect(transport.getCalls.at(-1)?.state.filters).toEqual({ min_line_items: 50 })

            await input.setValue('')
            await flushPromises()
            expect(transport.getCalls.at(-1)?.state.filters).toEqual({})
        } finally {
            wrapper.unmount()
        }
    })

    it('reads active schema controls and switches grid_cols, timeline_orientation, mobile_cards, and hard_lock on ViewModes.vue', async () => {
        type MainCells = TabulaCellRecord<ViewModesShowcaseTableCells>
        type ColCells = TabulaCellRecord<ProductsCollectionTableCells>
        type QbCells = TabulaCellRecord<ProductsQueryBuilderTableCells>
        window.history.replaceState({}, '', '/demo/view-modes?mode=grid')
        const queryClient = createTestQueryClient()

        const baseViewModesTable = createTablePayload<MainCells>({
            schema: {
                name: 'view_modes',
                inertia_prop: 'viewModesTable',
                transport: 'fetch',
                pagination_mode: 'offset',
                per_page_options: [10],
                default_per_page: 10,
                mobile_layout: { mode: 'cards', breakpoint: 'md' },
                view_modes: [
                    {
                        key: 'table',
                        label: 'Table',
                        icon: 'table',
                        component: 'tabula:view-table',
                        default: true,
                        props: {},
                    },
                    {
                        key: 'grid',
                        label: 'Grid',
                        icon: 'squares',
                        component: 'tabula:view-grid',
                        default: false,
                        props: {
                            items_per_row: 4,
                            rows_per_page_options: [2, 3, 4, 6],
                            default_rows_per_page: 3,
                        },
                    },
                    {
                        key: 'timeline',
                        label: 'Timeline',
                        icon: 'bars',
                        component: 'tabula:view-timeline',
                        default: false,
                        props: {
                            orientation: 'vertical',
                        },
                    },
                ],
                lock_config: {
                    ttl_seconds: 60,
                    heartbeat_seconds: 20,
                    block_other_editors: true,
                },
            },
            columns: [createColumnSchema({ key: 'order_number', label: 'Order #' })],
            data: [],
            endpoints: {
                page: '/demo/view-modes',
                get: '/demo/view-modes/data',
                set: null,
                action: null,
            },
        })

        // Also mirror backend TablePayloadSerializer `schema.locking` key alongside `lock_config`
        const viewModesTable = {
            ...baseViewModesTable,
            schema: {
                ...baseViewModesTable.schema,
                lock_config: undefined,
                locking: {
                    enabled: true,
                    ttl_seconds: 60,
                    heartbeat_seconds: 20,
                    block_other_editors: true,
                },
            },
        } as unknown as TableInitialPayload<MainCells>

        const collectionProductsTable = createTablePayload<ColCells>({
            schema: {
                name: 'products_collection',
                inertia_prop: 'collectionProductsTable',
                transport: 'fetch',
            },
            columns: [createColumnSchema({ key: 'sku', label: 'SKU' })],
            data: [],
            endpoints: {
                page: '/demo/view-modes',
                get: '/demo/view-modes/products-collection',
                set: null,
                action: null,
            },
        })

        const queryBuilderProductsTable = createTablePayload<QbCells>({
            schema: {
                name: 'products_query_builder',
                inertia_prop: 'queryBuilderProductsTable',
                transport: 'fetch',
            },
            columns: [createColumnSchema({ key: 'sku', label: 'SKU' })],
            data: [],
            endpoints: {
                page: '/demo/view-modes',
                get: '/demo/view-modes/products-query-builder',
                set: null,
                action: null,
            },
        })

        const wrapper = mount(ViewModesPage, {
            props: {
                viewModesTable,
                collectionProductsTable,
                queryBuilderProductsTable,
                transport: createMockTransport<TableRow<MainCells>>(),
            },
            global: {
                plugins: [
                    [VueQueryPlugin, { queryClient }],
                    [TabulaPlugin, { themes: DEMO_THEME_PRESETS }],
                ],
            },
        })
        await flushPromises()

        try {
            expect(wrapper.get('button[data-grid-cols="4"]').attributes('aria-pressed')).toBe(
                'true',
            )
            expect(
                wrapper
                    .get('button[data-timeline-orientation="vertical"]')
                    .attributes('aria-pressed'),
            ).toBe('true')
            expect(wrapper.get('button[data-mobile-cards="1"]').attributes('aria-pressed')).toBe(
                'true',
            )
            expect(wrapper.get('button[data-hard-lock="1"]').attributes('aria-pressed')).toBe(
                'true',
            )

            const mainDataTable = wrapper
                .findAllComponents<
                    ComponentPublicInstance<{
                        initial?: TableInitialPayload<MainCells> | undefined
                    }>
                >(DataTable)
                .find((component) => component.props('initial')?.schema.name === 'view_modes')
            expect(mainDataTable?.props('initial')).toMatchObject({
                schema_hash: viewModesTable.schema_hash,
                schema: {
                    name: 'view_modes',
                    lock_config: {
                        ttl_seconds: 60,
                        heartbeat_seconds: 20,
                        block_other_editors: true,
                    },
                },
            })

            await wrapper.get('button[data-grid-cols="5"]').trigger('click')
            expect(inertiaMocks.get).toHaveBeenCalledWith(
                '/demo/view-modes',
                {
                    grid_cols: 5,
                    timeline_orientation: 'vertical',
                    mobile_cards: '1',
                    hard_lock: '1',
                    mode: 'grid',
                },
                expect.objectContaining({ preserveScroll: true }),
            )
        } finally {
            wrapper.unmount()
        }
    })

    it('exposes all 23 showcase routes and FEAT-01..FEAT-48 checklist entries across demo navigation and feature catalog', () => {
        expect(DEFAULT_DEMO_NAV).toHaveLength(23)
        expect(DEFAULT_DEMO_NAV.map((item) => item.href)).toEqual(
            expect.arrayContaining([
                '/demo/governance',
                '/demo/automation-and-schema',
                '/demo/planning',
                '/demo/enterprise',
                '/demo/relationships',
                '/demo/ai-assistant',
                '/demo/audit-and-collaboration',
                '/demo/analytics-and-ingestion',
            ]),
        )

        const catalogText = JSON.stringify(DEMO_PAGE_FEATURES)
        for (const featCode of [
            'FEAT-01',
            'FEAT-02',
            'FEAT-03',
            'FEAT-04',
            'FEAT-05',
            'FEAT-06',
            'FEAT-07',
            'FEAT-08',
            'FEAT-09',
            'FEAT-10',
            'FEAT-11',
            'FEAT-12',
            'FEAT-13',
            'FEAT-14',
            'FEAT-15',
            'FEAT-16',
            'FEAT-17',
            'FEAT-18',
            'FEAT-19',
            'FEAT-20',
            'FEAT-21',
            'FEAT-22',
            'FEAT-23',
            'FEAT-24',
            'FEAT-25',
            'FEAT-26',
            'FEAT-27',
            'FEAT-28',
            'FEAT-29',
            'FEAT-30',
            'FEAT-31',
            'FEAT-32',
            'FEAT-33',
            'FEAT-34',
            'FEAT-35',
            'FEAT-36',
            'FEAT-37',
            'FEAT-38',
            'FEAT-39',
            'FEAT-40',
            'FEAT-41',
            'FEAT-42',
            'FEAT-43',
            'FEAT-44',
            'FEAT-45',
            'FEAT-46',
            'FEAT-47',
            'FEAT-48',
        ]) {
            expect(catalogText).toContain(featCode)
        }
    })
})

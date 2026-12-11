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
import BatchEditingPage from '@/Pages/Demo/BatchEditing.vue'
import BulkWorkflowsPage from '@/Pages/Demo/BulkWorkflows.vue'
import DetailsPage from '@/Pages/Demo/Details.vue'
import ImportExportPage from '@/Pages/Demo/ImportExport.vue'
import InlineEditingPage from '@/Pages/Demo/InlineEditing.vue'
import OrdersPage from '@/Pages/Demo/Orders.vue'
import QueryingPage from '@/Pages/Demo/Querying.vue'
import SavedViewsPage from '@/Pages/Demo/SavedViews.vue'
import ViewModesPage from '@/Pages/Demo/ViewModes.vue'
import {
    DEMO_THEME_PRESETS,
    type DemoOrderCells,
    type DemoTeamSummary,
    type TabulaCellRecord,
} from '@/types/demo'
import type {
    ActionsShowcaseTableCells,
    BatchEditingOrdersTableCells,
    BulkWorkflowsShowcaseTableCells,
    DetailsAndQueryingTableCells,
    ImportExportOrdersTableCells,
    InlineEditingCatalogTableCells,
    QueryingShowcaseTableCells,
    RelationshipsXlsxModesTableCells,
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
    usePage: () => ({
        url: '/demo/orders',
        props: {
            appName: 'Tabula Showcase',
            demoPersona: {
                role: 'manager',
                name: 'Manager User',
                email: 'manager@tabula.test',
            },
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
                        search_mode: 'starts_with',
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
                    .get('button[data-showcase-group="multi_default_sort"][data-showcase-value="true"]')
                    .attributes('aria-pressed'),
            ).toBe('true')
            expect(wrapper.find('button[data-showcase-group="density"]').exists()).toBe(false)
            expect(wrapper.find('button[data-showcase-group="theme"]').exists()).toBe(false)
            expect(wrapper.find('button[data-showcase-group="auto_load_on_scroll"]').exists()).toBe(false)
            const loadMoreButton = wrapper.find('[data-tabula-load-more="true"]')
            expect(loadMoreButton.exists()).toBe(true)
            expect(observeSpy).not.toHaveBeenCalled()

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
                .get('button[data-showcase-group="multi_default_sort"][data-showcase-value="false"]')
                .trigger('click')
            expect(inertiaMocks.post).toHaveBeenLastCalledWith(
                '/demo/orders/showcase',
                { multi_default_sort: false },
                expect.objectContaining({ preserveScroll: true }),
            )

            // Core pagination switcher posts ONLY core pagination/count/transport keys
            await wrapper
                .get('button[data-showcase-group="pagination_mode"][data-showcase-value="offset"]')
                .trigger('click')
            expect(inertiaMocks.post).toHaveBeenLastCalledWith(
                '/demo/orders/showcase',
                {
                    pagination_mode: 'offset',
                    count_strategy: 'exact',
                    transport_mode: 'tanstack-query',
                },
                expect.objectContaining({ preserveScroll: true }),
            )
        } finally {
            wrapper.unmount()
        }

        expect(disconnectSpy).not.toHaveBeenCalled()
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

    it('surfaces confirm/undo, step(5), and channel cycling highlights on InlineEditing.vue', async () => {
        type InlineCells = TabulaCellRecord<InlineEditingCatalogTableCells>
        const queryClient = createTestQueryClient()
        const payload = createTablePayload<InlineCells>({
            schema: {
                name: 'inline_editing_catalog',
                inertia_prop: 'inlineEditingTable',
                transport: 'fetch',
                pagination_mode: 'offset',
                per_page_options: [10],
                default_per_page: 10,
            },
            columns: [createColumnSchema({ key: 'order_number', label: 'Order #' })],
            data: [],
            endpoints: {
                page: '/demo/inline-editing',
                get: '/demo/inline-editing/data',
                set: null,
                action: null,
            },
        })

        const wrapper = mount(InlineEditingPage, {
            props: {
                inlineEditingTable: payload,
                recentRevealLogs: [],
                transport: createMockTransport<TableRow<InlineCells>>(),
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

    it('switches quick_create_position and row_actions_menu on Actions.vue and cohort rule on BulkWorkflows.vue via router.get', async () => {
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

            await wrapper
                .get('button[data-action-control="quick_create_position"][data-action-value="bottom"]')
                .trigger('click')

            expect(inertiaMocks.get).toHaveBeenCalledWith(
                '/demo/actions',
                {
                    quick_create_position: 'bottom',
                    row_actions_menu: '1',
                },
                expect.objectContaining({ preserveScroll: true }),
            )
        } finally {
            wrapper.unmount()
        }

        // Verify BulkWorkflows.vue cohort switcher and Queued Bulk Audit / Workflow ActionGroup
        type BulkCells = TabulaCellRecord<BulkWorkflowsShowcaseTableCells>
        window.history.replaceState({}, '', '/demo/bulk-workflows')
        const bulkPayload = createTablePayload<BulkCells>({
            schema: {
                name: 'bulk_workflows_showcase',
                inertia_prop: 'bulkWorkflowsTable',
                transport: 'tanstack-query',
                pagination_mode: 'offset',
                per_page_options: [10],
                default_per_page: 10,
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
                page: '/demo/bulk-workflows',
                get: '/demo/bulk-workflows/data',
                set: '/demo/bulk-workflows/set',
                action: '/demo/bulk-workflows/action',
            },
        })

        const bulkWrapper = mount(BulkWorkflowsPage, {
            props: {
                bulkWorkflowsTable: bulkPayload,
                transport: createMockTransport<TableRow<BulkCells>>(),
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
            expect(bulkWrapper.text()).toContain('workflow ActionGroup')
            expect(bulkWrapper.text()).toContain('Queued Bulk, BulkEdit & Workflow Presets')
            expect(
                bulkWrapper
                    .get('button[data-action-control="cohort"][data-action-value="closure"]')
                    .attributes('aria-pressed'),
            ).toBe('true')

            await bulkWrapper
                .get('button[data-action-control="cohort"][data-action-value="columns"]')
                .trigger('click')
            expect(inertiaMocks.get).toHaveBeenLastCalledWith(
                '/demo/bulk-workflows',
                { cohort: 'columns' },
                expect.objectContaining({ preserveScroll: true }),
            )
        } finally {
            bulkWrapper.unmount()
        }
    })

    it('switches preference_driver, state_driver, and default_view on SavedViews.vue and export_mode on ImportExport.vue', async () => {
        type OrdersCells = TabulaCellRecord<ViewsAndIoOrdersTableCells>
        window.history.replaceState({}, '', '/demo/saved-views')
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
                page: '/demo/saved-views',
                get: '/demo/saved-views/data',
                set: null,
                action: null,
            },
        })

        const wrapper = mount(SavedViewsPage, {
            props: {
                viewsOrdersTable,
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
                wrapper.get('button[data-default-view="high_value_usd"]').attributes('aria-pressed'),
            ).toBe('true')

            await wrapper.get('button[data-preference-driver="client"]').trigger('click')
            expect(inertiaMocks.get).toHaveBeenCalledWith(
                '/demo/saved-views',
                {
                    preference_driver: 'client',
                    state_driver: 'database',
                    default_view: 'high_value_usd',
                },
                expect.objectContaining({ preserveScroll: true }),
            )
        } finally {
            wrapper.unmount()
        }

        // Verify ImportExport.vue owns export_mode
        type ImportExportCells = TabulaCellRecord<ImportExportOrdersTableCells>
        type XlsxModesCells = TabulaCellRecord<RelationshipsXlsxModesTableCells>
        window.history.replaceState({}, '', '/demo/import-export?export_mode=queued')
        const importExportTable = createTablePayload<ImportExportCells>({
            schema: {
                name: 'import_export_orders',
                inertia_prop: 'importExportTable',
                url_param_prefix: 'import_export',
                transport: 'tanstack-query',
            },
            columns: [createColumnSchema({ key: 'order_number', label: 'Order #' })],
            data: [],
            endpoints: {
                page: '/demo/import-export',
                get: '/demo/import-export/data',
                set: null,
                action: null,
            },
        })
        const xlsxModesTable = createTablePayload<XlsxModesCells>({
            schema: { name: 'relationships_xlsx_modes', inertia_prop: 'relationshipsXlsxModesTable', transport: 'fetch' },
            columns: [createColumnSchema({ key: 'name', label: 'Product' })],
            data: [],
            endpoints: {
                page: '/demo/import-export',
                get: '/demo/relationships/xlsx-modes',
                set: null,
                action: null,
            },
        })
        const importWrapper = mount(ImportExportPage, {
            props: {
                importExportTable,
                relationshipsXlsxModesTable: xlsxModesTable,
                importSummary: {
                    mapping_profiles: [],
                    ingestion_pipeline: {
                        pipeline_key: 'analytics_orders_erp_dropin',
                        driver: 'local',
                        disk: 'local',
                        inbox: 'imports/inbox',
                        processed: 'imports/processed',
                        failed: 'imports/failed',
                        patterns: ['*.csv'],
                        profile_id: null,
                        command: 'php artisan tabula:ingest',
                    },
                },
                transport: createMockTransport<TableRow<ImportExportCells>>(),
                xlsxModesTransport: createMockTransport<TableRow<XlsxModesCells>>(),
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
                importWrapper.get('button[data-export-mode="queued"]').attributes('aria-pressed'),
            ).toBe('true')
            await importWrapper.get('button[data-export-mode="auto"]').trigger('click')
            expect(inertiaMocks.get).toHaveBeenLastCalledWith(
                '/demo/import-export',
                { export_mode: 'auto' },
                expect.objectContaining({ preserveScroll: true }),
            )
        } finally {
            importWrapper.unmount()
        }
    })

    it('switches presentation and expand_mode on Details.vue, and switches grouped + applies structured search chips on Querying.vue', async () => {
        type DetailsCells = TabulaCellRecord<DetailsAndQueryingTableCells>
        type QueryingCells = TabulaCellRecord<QueryingShowcaseTableCells>
        vi.useFakeTimers()
        window.history.replaceState({}, '', '/demo/details')
        const queryClient = createTestQueryClient()
        const detailsTransport = createMockTransport<TableRow<DetailsCells>>()

        const detailsPayload = createTablePayload<DetailsCells>({
            schema: {
                name: 'details_and_querying',
                inertia_prop: 'detailsTable',
                transport: 'fetch',
                pagination_mode: 'offset',
                per_page_options: [10],
                default_per_page: 10,
                row_component: {
                    name: 'tabula:expandable-row',
                    props: { mode: 'eager', presentation: 'inline' },
                    interactions: [],
                },
            },
            columns: [createColumnSchema({ key: 'order_number', label: 'Order #' })],
            data: [],
            endpoints: {
                page: '/demo/details',
                get: '/demo/details/data',
                set: null,
                action: null,
            },
        })

        const teams: DemoTeamSummary[] = [
            { id: 1, name: 'North America Ops', slug: 'north-america', region: 'NA' },
        ]

        const detailsWrapper = mount(DetailsPage, {
            props: {
                detailsTable: detailsPayload,
                presentation: 'inline',
                expandMode: 'eager',
                teams,
                transport: detailsTransport,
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
                detailsWrapper.get('button[data-expand-mode="eager"]').attributes('aria-pressed'),
            ).toBe('true')
            await detailsWrapper.get('button[data-presentation="slide_over"]').trigger('click')
            expect(inertiaMocks.get).toHaveBeenCalledWith(
                '/demo/details',
                {
                    presentation: 'slide_over',
                    expand_mode: 'eager',
                },
                expect.objectContaining({ preserveScroll: true }),
            )
        } finally {
            detailsWrapper.unmount()
        }

        window.history.replaceState({}, '', '/demo/querying')
        const queryingTransport = createMockTransport<TableRow<QueryingCells>>()
        const queryingPayload = createTablePayload<QueryingCells>({
            schema: {
                name: 'querying_showcase',
                inertia_prop: 'queryingTable',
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
            },
            columns: [createColumnSchema({ key: 'order_number', label: 'Order #' })],
            data: [],
            state: {
                group_by: 'status',
            },
            endpoints: {
                page: '/demo/querying',
                get: '/demo/querying/data',
                set: null,
                action: null,
            },
        })

        const queryingWrapper = mount(QueryingPage, {
            props: {
                queryingTable: queryingPayload,
                groupedDefault: true,
                transport: queryingTransport,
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
                queryingWrapper.get('button[data-grouped-toggle="1"]').attributes('aria-pressed'),
            ).toBe('true')

            for (const chip of ['status:completed', '-status:cancelled', 'amount_cents:>=50000']) {
                await queryingWrapper
                    .get(`button[data-structured-search-chip="${chip}"]`)
                    .trigger('click')
                const input = queryingWrapper.get('input[type="search"]').element as HTMLInputElement
                expect(input.value).toBe(chip)
                vi.advanceTimersByTime(60)
                await flushPromises()
            }

            expect(queryingTransport.getCalls.map((call) => call.state.search)).toEqual([
                'status:completed',
                '-status:cancelled',
                'amount_cents:>=50000',
            ])

            await queryingWrapper.get('button[data-structured-search-clear]').trigger('click')
            expect(
                (queryingWrapper.get('input[type="search"]').element as HTMLInputElement).value,
            ).toBe('')

            await queryingWrapper.get('button[data-grouped-toggle="0"]').trigger('click')
            expect(inertiaMocks.get).toHaveBeenLastCalledWith(
                '/demo/querying',
                { grouped: '0' },
                expect.objectContaining({ preserveScroll: true }),
            )
        } finally {
            queryingWrapper.unmount()
        }
    })

    it('renders #filter-min_line_items callback filter slot on Querying.vue and updates or clears state.filters', async () => {
        type QueryingCells = TabulaCellRecord<QueryingShowcaseTableCells>
        window.history.replaceState({}, '', '/demo/querying')
        const queryClient = createTestQueryClient()
        const transport = createMockTransport<TableRow<QueryingCells>>()

        const payload = createTablePayload<QueryingCells>({
            schema: {
                name: 'querying_showcase',
                inertia_prop: 'queryingTable',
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
                page: '/demo/querying',
                get: '/demo/querying/data',
                set: null,
                action: null,
            },
        })

        const wrapper = mount(QueryingPage, {
            props: {
                queryingTable: payload,
                groupedDefault: false,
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
            expect(label.attributes('for')).toBe('tabula-filter-querying_showcase-min_line_items')
            expect(input.attributes('id')).toBe('tabula-filter-querying_showcase-min_line_items')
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

    it('switches grid_cols, timeline_orientation, and mobile_cards on ViewModes.vue and hard_lock on BatchEditing.vue', async () => {
        type MainCells = TabulaCellRecord<ViewModesShowcaseTableCells>
        type BatchCells = TabulaCellRecord<BatchEditingOrdersTableCells>
        window.history.replaceState({}, '', '/demo/view-modes?mode=grid')
        const queryClient = createTestQueryClient()

        const viewModesTable = createTablePayload<MainCells>({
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

        const wrapper = mount(ViewModesPage, {
            props: {
                viewModesTable,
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
            expect(wrapper.find('button[data-hard-lock]').exists()).toBe(false)

            await wrapper.get('button[data-grid-cols="5"]').trigger('click')
            expect(inertiaMocks.get).toHaveBeenCalledWith(
                '/demo/view-modes',
                {
                    grid_cols: 5,
                    timeline_orientation: 'vertical',
                    mobile_cards: '1',
                    mode: 'grid',
                },
                expect.objectContaining({ preserveScroll: true }),
            )
        } finally {
            wrapper.unmount()
        }

        // BatchEditing.vue mirrors schema.locking -> lock_config and owns hard_lock
        window.history.replaceState({}, '', '/demo/batch-editing')
        const baseBatchTable = createTablePayload<BatchCells>({
            schema: {
                name: 'batch_editing_orders',
                inertia_prop: 'batchEditingTable',
                transport: 'fetch',
                pagination_mode: 'offset',
                per_page_options: [10],
                default_per_page: 10,
                lock_config: {
                    ttl_seconds: 60,
                    heartbeat_seconds: 20,
                    block_other_editors: true,
                },
            },
            columns: [createColumnSchema({ key: 'order_number', label: 'Order #' })],
            data: [],
            endpoints: {
                page: '/demo/batch-editing',
                get: '/demo/batch-editing/data',
                set: null,
                action: null,
            },
        })
        const batchEditingTable = {
            ...baseBatchTable,
            schema: {
                ...baseBatchTable.schema,
                lock_config: undefined,
                locking: {
                    enabled: true,
                    ttl_seconds: 60,
                    heartbeat_seconds: 20,
                    block_other_editors: true,
                },
            },
        } as unknown as TableInitialPayload<BatchCells>

        const batchWrapper = mount(BatchEditingPage, {
            props: {
                batchEditingTable,
                transport: createMockTransport<TableRow<BatchCells>>(),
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
                batchWrapper.get('button[data-hard-lock="1"]').attributes('aria-pressed'),
            ).toBe('true')
            const mainDataTable = batchWrapper
                .findAllComponents<
                    ComponentPublicInstance<{
                        initial?: TableInitialPayload<BatchCells> | undefined
                    }>
                >(DataTable)
                .find(
                    (component) =>
                        component.props('initial')?.schema.name === 'batch_editing_orders',
                )
            expect(mainDataTable?.props('initial')).toMatchObject({
                schema_hash: batchEditingTable.schema_hash,
                schema: {
                    name: 'batch_editing_orders',
                    lock_config: {
                        ttl_seconds: 60,
                        heartbeat_seconds: 20,
                        block_other_editors: true,
                    },
                },
            })

            await batchWrapper.get('button[data-hard-lock="0"]').trigger('click')
            expect(inertiaMocks.get).toHaveBeenLastCalledWith(
                '/demo/batch-editing',
                { hard_lock: '0' },
                expect.objectContaining({ preserveScroll: true }),
            )
        } finally {
            batchWrapper.unmount()
        }
    })

    it('exposes all 43 showcase routes and FEAT-01..FEAT-48 checklist entries across demo navigation and feature catalog', () => {
        expect(DEFAULT_DEMO_NAV).toHaveLength(43)
        expect(DEFAULT_DEMO_NAV.map((item) => item.href)).toEqual(
            expect.arrayContaining([
                '/demo/governance',
                '/demo/approvals',
                '/demo/automation',
                '/demo/dynamic-schema',
                '/demo/planning',
                '/demo/security',
                '/demo/realtime-and-hooks',
                '/demo/relationships',
                '/demo/import-export',
                '/demo/ai-assistant',
                '/demo/ai-observability',
                '/demo/audit',
                '/demo/collaboration',
                '/demo/analytics',
                '/demo/saved-views',
                '/demo/details',
                '/demo/querying',
                '/demo/inline-editing',
                '/demo/bulk-workflows',
                '/demo/batch-editing',
                '/demo/scale/wide-matrix',
                '/demo/scale/chaos-lab',
                '/demo/scale/virtualized',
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

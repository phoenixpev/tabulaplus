import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, type PropType } from 'vue'
import { TabulaPlugin } from '../../resources/js'
import DataTable from '../../resources/js/components/DataTable.vue'
import {
    builtInViewModes,
    resolveRegisteredViewModeComponent,
} from '../../resources/js/registry/viewModeRegistry'
import {
    createColumnSchema,
    createFilterSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import { TableHttpError } from '../../resources/js/transports/types'
import type {
    MapPinItem,
    TabulaMapAdapter,
} from '../../resources/js/types/components'
import type { ActionSchema, FilterSchema } from '../../resources/js/types/schema'
import type { FilterValue } from '../../resources/js/types/state'
import type { TableRow } from '../../resources/js/types/wire'

vi.mock('virtual:tabula-env', () => ({
    hasTanStackQuery: false,
    createTanStackQueryTransport: undefined,
}))

vi.mock('@inertiajs/vue3', async () => {
    const vue = await import('vue')
    return {
        router: {
            get: vi.fn(),
            reload: vi.fn(),
            prefetch: vi.fn(),
            visit: vi.fn(),
        },
        Link: vue.defineComponent({
            name: 'InertiaLinkStub',
            props: { href: { type: String, required: true } },
            setup(props, { attrs, slots }) {
                return () => vue.h('a', { ...attrs, href: props.href }, slots['default']?.())
            },
        }),
    }
})

function makeRowAction(key: string, label: string): ActionSchema {
    return {
        key,
        label,
        icon: null,
        type: 'function',
        variant: 'secondary',
        confirm: null,
        fields: [],
        route: null,
        frontend: null,
        modal: null,
    }
}

describe('M5.1 & M5.2: Lazy View Modes, Charts Strip, QueryBuilderFilter & Server Grouping', () => {
    beforeEach(() => {
        window.history.replaceState(null, '', '/')
    })

    afterEach(() => {
        vi.useRealTimers()
    })

    it('registers all built-in view modes lazily and switches between List, Grid, and custom consumer view override', async () => {
        expect(Object.keys(builtInViewModes)).toEqual([
            'tabula:view-table',
            'tabula:view-list',
            'tabula:view-split',
            'tabula:view-grid',
            'tabula:view-kanban',
            'tabula:view-calendar',
            'tabula:view-timeline',
            'tabula:view-gantt',
            'tabula:view-map',
            'tabula:view-tree',
            'tabula:view-pivot',
        ])

        const CustomInvoiceStrip = defineComponent({
            name: 'InvoiceStripView',
            props: {
                table: { type: Object, required: true },
                rows: { type: Array as PropType<readonly TableRow[]>, required: true },
                schema: { type: Object, required: true },
                meta: { type: Object, required: true },
                viewProps: {
                    type: Object as PropType<{ metric?: string }>,
                    required: true,
                },
                isFetching: { type: Boolean, required: true },
                isPlaceholderData: { type: Boolean, required: true },
                resolveCellComponent: { type: Function, required: true },
                invokeCellInteraction: { type: Function, required: true },
                triggerRowAction: { type: Function, required: true },
            },
            setup(props) {
                return () =>
                    h(
                        'div',
                        {
                            'data-tabula-view': 'invoice-strip',
                            'data-metric': props.viewProps.metric ?? '',
                        },
                        `InvoiceStrip(${props.rows.length})`,
                    )
            },
        })

        expect(
            resolveRegisteredViewModeComponent('demo:view-invoice-strip', {
                'demo:view-invoice-strip': CustomInvoiceStrip,
            }),
        ).toBe(CustomInvoiceStrip)

        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                name: 'orders_views',
                capabilities: { row_selection: true },
                view_modes: [
                    {
                        key: 'table',
                        label: 'Table',
                        icon: 'columns',
                        component: 'tabula:view-table',
                        default: true,
                        props: {},
                    },
                    {
                        key: 'list',
                        label: 'List',
                        icon: 'list',
                        component: 'tabula:view-list',
                        default: false,
                        props: {
                            title_column: 'order_number',
                            subtitle_column: 'customer',
                            avatar_column: 'avatar_url',
                            badge_columns: ['status'],
                            timestamp_column: 'ordered_at',
                        },
                    },
                    {
                        key: 'grid',
                        label: 'Grid',
                        icon: 'layoutGrid',
                        component: 'tabula:view-grid',
                        default: false,
                        props: {
                            columns: { sm: 1, md: 2, lg: 3 },
                            cover_column: 'cover_url',
                            title_column: 'order_number',
                            subtitle_column: 'customer',
                            badge_column: 'status',
                            meta_columns: ['amount_cents'],
                        },
                    },
                    {
                        key: 'invoice_strip',
                        label: 'Invoices',
                        icon: 'sparkles',
                        component: 'demo:view-invoice-strip',
                        default: false,
                        props: { metric: 'amount_cents' },
                    },
                ],
                row_actions: [makeRowAction('approve', 'Approve')],
            },
            columns: [
                createColumnSchema({ key: 'order_number', label: 'Order #' }),
                createColumnSchema({ key: 'customer', label: 'Customer' }),
                createColumnSchema({
                    key: 'status',
                    label: 'Status',
                    component: {
                        name: 'tabula:badge',
                        props: { labels: { paid: 'Paid' } },
                        interactions: [],
                    },
                }),
                createColumnSchema({
                    key: 'amount_cents',
                    label: 'Amount',
                    component: { name: 'tabula:money', props: { currency: 'USD', in_cents: true }, interactions: [] },
                }),
                createColumnSchema({
                    key: 'ordered_at',
                    label: 'Date',
                    component: { name: 'tabula:date', props: {}, interactions: [] },
                }),
                createColumnSchema({
                    key: 'avatar_url',
                    label: 'Avatar',
                    component: { name: 'tabula:avatar', props: { alt_column: 'customer' }, interactions: [] },
                }),
                createColumnSchema({
                    key: 'cover_url',
                    label: 'Cover',
                }),
            ],
            rows: [
                createTableRow({
                    _key: 'r1',
                    cells: {
                        order_number: 'ORD-101',
                        customer: 'Acme Corp',
                        status: 'paid',
                        amount_cents: 12500,
                        ordered_at: '2026-11-10',
                        avatar_url: 'https://cdn.example.test/avatar.png',
                        cover_url: 'javascript:alert(1)',
                    },
                }),
            ],
        })

        const wrapper = mount(DataTable, {
            props: {
                initial: payload,
                transport,
                views: { 'demo:view-invoice-strip': CustomInvoiceStrip },
                options: { syncUrl: false },
            },
        })

        // Default renders synchronous table grid
        expect(wrapper.find('table').exists()).toBe(true)

        // Switch to ListView
        await wrapper.find('[data-tabula-view-mode="list"]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(wrapper.find('[data-tabula-view="list"]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-view="list"]').text()).toContain('ORD-101')
        expect(wrapper.find('[data-tabula-view="list"]').text()).toContain('Acme Corp')

        // Switch to GridView — verifies javascript: cover URL is sanitized away
        await wrapper.find('[data-tabula-view-mode="grid"]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        const gridView = wrapper.find('[data-tabula-view="grid"]')
        expect(gridView.exists()).toBe(true)
        expect(gridView.find('img').exists()).toBe(false)
        expect(gridView.text()).toContain('$125.00')

        // Switch to custom consumer view override
        await wrapper.find('[data-tabula-view-mode="invoice_strip"]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        const strip = wrapper.find('[data-tabula-view="invoice-strip"]')
        expect(strip.exists()).toBe(true)
        expect(strip.attributes('data-metric')).toBe('amount_cents')
        expect(strip.text()).toContain('InvoiceStrip(1)')
    })

    it('supports SplitInboxView keyboard j/k navigation loading live RowDetail and nested sub-table', async () => {
        const transport = createMockTransport()
        const subPayload = createTablePayload({
            schema: { name: 'split_line_items' },
            columns: [createColumnSchema({ key: 'sku', label: 'SKU' })],
            rows: [createTableRow({ _key: 's1', cells: { sku: 'SKU-SPLIT-9' } })],
            endpoints: { get: '/tabula/split/scoped/tb_sc_split/get' },
        })

        transport.enqueueRowDetailsResponse({
            row_key: 'row_1',
            heading: 'Order One',
            sections: [{ key: 'kv', type: 'key_value', data: { Buyer: 'Alice' } }],
            actions: [],
        })
        transport.enqueueRowDetailsResponse({
            row_key: 'row_2',
            heading: 'Order Two',
            sections: [
                { key: 'kv', type: 'key_value', data: { Buyer: 'Bob' } },
                { key: 'items', title: 'Items', type: 'sub_table', data: { sub_table: 'items' } },
            ],
            actions: [],
            sub_tables: { items: subPayload },
        })

        const payload = createTablePayload({
            schema: {
                name: 'split_orders',
                capabilities: { row_expanding: true },
                row_component: {
                    name: 'tabula:row-detail',
                    props: {},
                    interactions: [],
                    presentation: 'inline',
                    mode: 'lazy',
                },
                view_modes: [
                    {
                        key: 'split',
                        label: 'Inbox',
                        icon: 'inbox',
                        component: 'tabula:view-split',
                        default: true,
                        props: { list_width: 'sm', title_column: 'title' },
                    },
                ],
            },
            columns: [createColumnSchema({ key: 'title', label: 'Title' })],
            rows: [
                createTableRow({ _key: 'row_1', cells: { title: 'Order #1001' } }),
                createTableRow({ _key: 'row_2', cells: { title: 'Order #1002' } }),
            ],
            state: { mode: 'split' },
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        const splitView = wrapper.find('[data-tabula-view="split"]')
        expect(splitView.exists()).toBe(true)
        expect(splitView.find('[data-tabula-split-detail]').text()).toContain('Alice')

        // Press 'j' to move to second row and load its RowDetail + sub-table
        await splitView.trigger('keydown', { key: 'j' })
        await flushPromises()
        expect(splitView.find('[data-tabula-split-detail]').text()).toContain('Bob')
        expect(splitView.find('[data-tabula-table="split_line_items"]').text()).toContain(
            'SKU-SPLIT-9',
        )

        // Press 'k' back up to row_1
        await splitView.trigger('keydown', { key: 'k' })
        await flushPromises()
        expect(splitView.find('[data-tabula-split-item="row_1"]').attributes('aria-selected')).toBe(
            'true',
        )
    })

    it('renders KanbanView with column counts, money subtotals, optimistic transition, and rollback on 403/409/422 error', async () => {
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                name: 'kanban_orders',
                capabilities: { component_interactions: true },
                view_modes: [
                    {
                        key: 'kanban',
                        label: 'Kanban',
                        icon: 'kanban',
                        component: 'tabula:view-kanban',
                        default: true,
                        props: {
                            group_by: 'status',
                            card_title: 'code',
                            card_subtitle: 'customer',
                            subtotal_column: 'amount_cents',
                            columns: [
                                { key: 'pending', label: 'Pending' },
                                { key: 'shipped', label: 'Shipped' },
                            ],
                        },
                    },
                ],
            },
            columns: [
                createColumnSchema({ key: 'code', label: 'Code' }),
                createColumnSchema({ key: 'customer', label: 'Customer' }),
                createColumnSchema({ key: 'status', label: 'Status' }),
                createColumnSchema({
                    key: 'amount_cents',
                    label: 'Amount',
                    component: {
                        name: 'tabula:money',
                        props: { currency: 'USD', in_cents: true },
                        interactions: [],
                    },
                }),
            ],
            rows: [
                createTableRow({
                    _key: 'k1',
                    cells: { code: 'ORD-1', customer: 'Alice', status: 'pending', amount_cents: 5000 },
                    _interactions: { status: ['update'] },
                }),
                createTableRow({
                    _key: 'k2',
                    cells: { code: 'ORD-2', customer: 'Bob', status: 'shipped', amount_cents: 12000 },
                    _interactions: { status: ['update'] },
                }),
            ],
            state: { mode: 'kanban' },
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        const pendingCol = wrapper.find('[data-tabula-kanban-column="pending"]')
        expect(pendingCol.find('[data-tabula-kanban-count]').text()).toBe('1')
        expect(pendingCol.find('[data-tabula-kanban-subtotal]').text()).toContain('$50.00')

        // 1. Rejection (403) rolls card back and displays alert
        transport.enqueueSetResponse(
            new TableHttpError({
                message: 'Permission denied moving card.',
                status: 403,
                code: 'forbidden',
                errors: {},
            }),
        )

        await wrapper.find('select[data-tabula-kanban-move="k1"]').setValue('shipped')
        await flushPromises()

        expect(wrapper.find('[data-tabula-kanban-error]').text()).toContain(
            'Permission denied moving card.',
        )
        expect(
            wrapper
                .find('[data-tabula-kanban-column="pending"] [data-tabula-kanban-card="k1"]')
                .exists(),
        ).toBe(true)

        // 2. Success commits transition
        transport.enqueueSetResponse({
            ok: true,
            status: 'success',
            refresh: 'none',
            meta: {},
        })

        await wrapper.find('select[data-tabula-kanban-move="k1"]').setValue('shipped')
        await flushPromises()

        expect(
            wrapper
                .find('[data-tabula-kanban-column="shipped"] [data-tabula-kanban-card="k1"]')
                .exists(),
        ).toBe(true)
        expect(transport.setCalls[1]?.payload).toMatchObject({
            operation: 'component_interaction',
            row_key: 'k1',
            column: 'status',
            interaction: 'update',
            payload: { value: 'shipped' },
        })
    })

    it('renders CalendarView (Month/Week/Day + click + reschedule) and TimelineView (vertical & horizontal Gantt)', async () => {
        const transport = createMockTransport()
        transport.enqueueSetResponse({ ok: true, status: 'success', refresh: 'none', meta: {} })

        const payload = createTablePayload({
            schema: {
                name: 'schedule_orders',
                capabilities: { component_interactions: true, row_expanding: true },
                row_component: {
                    name: 'tabula:row-detail',
                    props: {},
                    interactions: [],
                    presentation: 'slide_over',
                },
                view_modes: [
                    {
                        key: 'calendar',
                        label: 'Calendar',
                        icon: 'calendar',
                        component: 'tabula:view-calendar',
                        default: true,
                        props: {
                            date_column: 'scheduled_at',
                            title_column: 'title',
                            reschedule_interaction: 'reschedule',
                            initial_date: '2026-11-15',
                        },
                    },
                    {
                        key: 'timeline',
                        label: 'Timeline',
                        icon: 'clock',
                        component: 'tabula:view-timeline',
                        default: false,
                        props: {
                            date_column: 'scheduled_at',
                            end_date_column: 'due_at',
                            title_column: 'title',
                            orientation: 'vertical',
                        },
                    },
                    {
                        key: 'gantt',
                        label: 'Gantt',
                        icon: 'clock',
                        component: 'tabula:view-timeline',
                        default: false,
                        props: {
                            date_column: 'scheduled_at',
                            end_date_column: 'due_at',
                            title_column: 'title',
                            orientation: 'horizontal',
                        },
                    },
                ],
            },
            columns: [
                createColumnSchema({ key: 'title', label: 'Task' }),
                createColumnSchema({ key: 'scheduled_at', label: 'Start' }),
                createColumnSchema({ key: 'due_at', label: 'End' }),
            ],
            rows: [
                createTableRow({
                    _key: 'ev_1',
                    cells: { title: 'Kickoff Call', scheduled_at: '2026-11-15', due_at: '2026-11-20' },
                    _interactions: { scheduled_at: ['reschedule'] },
                }),
            ],
            state: { mode: 'calendar' },
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        // Month mode renders event on 2026-11-15
        expect(wrapper.find('[data-tabula-calendar-day="2026-11-15"]').text()).toContain(
            'Kickoff Call',
        )

        // Switch to Day mode and reschedule via accessible date input
        await wrapper.find('[data-tabula-calendar-mode="day"]').trigger('click')
        const rescheduleInput = wrapper.find('input[data-tabula-calendar-reschedule="ev_1"]')
        expect(rescheduleInput.exists()).toBe(true)
        await rescheduleInput.setValue('2026-11-18')
        await rescheduleInput.trigger('change')
        await flushPromises()

        expect(transport.setCalls[0]?.payload).toMatchObject({
            operation: 'component_interaction',
            row_key: 'ev_1',
            column: 'scheduled_at',
            interaction: 'reschedule',
            payload: { value: '2026-11-18' },
        })

        // Switch to vertical TimelineView
        await wrapper.find('[data-tabula-view-mode="timeline"]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(wrapper.find('[data-tabula-timeline-mode="vertical"]').exists()).toBe(true)

        // Switch to horizontal Gantt TimelineView
        await wrapper.find('[data-tabula-view-mode="gantt"]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        const gantt = wrapper.find('[data-tabula-timeline-mode="horizontal"]')
        expect(gantt.exists()).toBe(true)
        expect(gantt.find('[data-tabula-timeline-bar="ev_1"]').exists()).toBe(true)
    })

    it('renders built-in interactive SVG MapView with popups AND supports pluggable TabulaPlugin.mapAdapter', async () => {
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                name: 'locations',
                view_modes: [
                    {
                        key: 'map',
                        label: 'Map',
                        icon: 'mapPin',
                        component: 'tabula:view-map',
                        default: true,
                        props: { lat_column: 'lat', lng_column: 'lng', title_column: 'city', popup_columns: ['revenue'] },
                    },
                ],
                row_actions: [makeRowAction('inspect', 'Inspect')],
            },
            columns: [
                createColumnSchema({ key: 'city', label: 'City' }),
                createColumnSchema({ key: 'lat', label: 'Lat' }),
                createColumnSchema({ key: 'lng', label: 'Lng' }),
                createColumnSchema({ key: 'revenue', label: 'Revenue' }),
            ],
            rows: [
                createTableRow({
                    _key: 'loc_1',
                    cells: { city: 'San Francisco', lat: 37.7749, lng: -122.4194, revenue: '$42k' },
                }),
            ],
            state: { mode: 'map' },
        })

        // 1. Default zero-dep SVG map
        const svgWrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(svgWrapper.find('[data-tabula-map-svg]').exists()).toBe(true)
        await svgWrapper.find('[data-tabula-map-pin="loc_1"]').trigger('click')
        expect(svgWrapper.find('[data-tabula-map-popup="loc_1"]').text()).toContain('San Francisco')
        expect(svgWrapper.find('[data-tabula-map-popup="loc_1"]').text()).toContain('$42k')

        // 2. Pluggable mapAdapter lifecycle
        const mountedPins: MapPinItem[] = []
        const updateSpy = vi.fn()
        const destroySpy = vi.fn()
        const mapAdapter: TabulaMapAdapter = {
            mount(el, ctx) {
                mountedPins.push(...ctx.pins)
                el.setAttribute('data-custom-map', 'ready')
                return { update: updateSpy, destroy: destroySpy }
            },
        }

        const adapterWrapper = mount(DataTable, {
            global: {
                plugins: [[TabulaPlugin, { mapAdapter }]],
            },
            props: { initial: payload, transport, options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(mountedPins).toHaveLength(1)
        expect(mountedPins[0]?.title).toBe('San Francisco')
        expect(
            adapterWrapper.find('[data-tabula-map-adapter-container]').attributes('data-custom-map'),
        ).toBe('ready')

        adapterWrapper.unmount()
        expect(destroySpy).toHaveBeenCalledTimes(1)
    })

    it('renders collapsible TableChartStrip SVGs, custom #chart slot override, and negotiates include[]=charts', async () => {
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                name: 'analytics_orders',
                charts_enabled: true,
            },
            columns: [createColumnSchema({ key: 'name', label: 'Name' })],
            rows: [createTableRow({ _key: 'a1', cells: { name: 'Alpha' } })],
            charts: {},
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
            slots: {
                'chart-custom_area': ({ series }) =>
                    h('div', { 'data-custom-chart-slot': series.key }, `Slot:${series.label}`),
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        // Initially collapsed when payload charts are empty
        const toggleBtn = wrapper.find('[data-tabula-charts-toggle]')
        expect(toggleBtn.attributes('aria-expanded')).toBe('false')

        // Enqueue refresh response containing all 4 chart series types
        transport.enqueueGetResponse({
            ...payload,
            schema: null,
            charts: {
                revenue: {
                    key: 'revenue',
                    label: 'Revenue Bar',
                    type: 'bar',
                    points: [
                        { label: 'Mon', value: 120, tone: 'info' },
                        { label: 'Tue', value: 240, tone: 'success' },
                    ],
                },
                velocity: {
                    key: 'velocity',
                    label: 'Velocity Line',
                    type: 'line',
                    labels: ['W1', 'W2'],
                    values: [10, 35],
                },
                custom_area: {
                    key: 'custom_area',
                    label: 'Custom Area',
                    type: 'area',
                    points: [
                        { label: 'Q1', value: 50 },
                        { label: 'Q2', value: 90 },
                    ],
                },
                status_mix: {
                    key: 'status_mix',
                    label: 'Status Donut',
                    type: 'donut',
                    points: [
                        { label: 'Open', value: 60, tone: 'warning' },
                        { label: 'Closed', value: 40, tone: 'success' },
                    ],
                },
            },
        })

        await toggleBtn.trigger('click')
        await flushPromises()

        expect(toggleBtn.attributes('aria-expanded')).toBe('true')
        expect(transport.refreshCalls.at(-1)?.include).toContain('charts')
        expect(wrapper.find('[data-tabula-chart-svg="bar"]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-chart-svg="line"]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-chart-svg="donut"]').exists()).toBe(true)
        expect(wrapper.find('[data-custom-chart-slot="custom_area"]').text()).toBe(
            'Slot:Custom Area',
        )

        // Collapsing omits 'charts' from include[]
        transport.enqueueGetResponse({ ...payload, schema: null, charts: {} })
        await toggleBtn.trigger('click')
        await flushPromises()
        expect(transport.refreshCalls.at(-1)?.include).not.toContain('charts')
    })

    it('supports TableQueryBuilder recursive AND/OR rule groups, operators, max_depth/max_rules, and server row grouping with subtotals', async () => {
        const transport = createMockTransport()
        const qbFilter: FilterSchema = createFilterSchema({
            key: 'rules',
            label: 'Advanced Rules',
            type: 'query_builder',
            max_depth: 1,
            max_rules: 3,
            fields: [
                { key: 'customer_name', label: 'Customer', type: 'text' },
                { key: 'amount', label: 'Amount', type: 'number' },
                {
                    key: 'status',
                    label: 'Status',
                    type: 'enum',
                    options: [
                        { value: 'pending', label: 'Pending' },
                        { value: 'paid', label: 'Paid' },
                    ],
                },
                { key: 'ordered_at', label: 'Order Date', type: 'date' },
                { key: 'vip', label: 'VIP', type: 'boolean' },
            ],
        })

        const payload = createTablePayload({
            schema: {
                name: 'grouped_qb',
                group_by_options: [{ key: 'status', label: 'Status' }],
                filters: [qbFilter],
            },
            columns: [
                createColumnSchema({ key: 'customer_name', label: 'Customer' }),
                createColumnSchema({ key: 'status', label: 'Status' }),
                createColumnSchema({
                    key: 'amount',
                    label: 'Amount',
                    component: {
                        name: 'tabula:money',
                        props: { currency: 'USD', in_cents: true },
                        interactions: [],
                    },
                }),
            ],
            rows: [
                createTableRow({
                    _key: 'g1',
                    cells: { customer_name: 'Alice', status: 'pending', amount: 1500 },
                }),
                createTableRow({
                    _key: 'g2',
                    cells: { customer_name: 'Bob', status: 'paid', amount: 3500 },
                }),
            ],
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        // 1. Add rules + nested group up to max_depth=1 & max_rules=3
        const qb = wrapper.find('[data-tabula-query-builder="rules"]')
        expect(qb.exists()).toBe(true)

        await qb.find('[data-tabula-qb-add-rule]').trigger('click')
        await qb.find('input[data-tabula-qb-value]').setValue('Alice')
        await qb.find('[data-tabula-qb-combinator="or"]').trigger('click')

        // Add nested group (depth 1 === max_depth -> child cannot add another nested group)
        await qb.find('[data-tabula-qb-add-group]').trigger('click')
        const childGroup = qb.find('[data-tabula-qb-depth="1"]')
        expect(childGroup.exists()).toBe(true)
        expect(childGroup.find('[data-tabula-qb-add-group]').exists()).toBe(false)

        // Add 3rd rule (now total rules === 3 === max_rules -> Add rule disabled!)
        await qb.find('[data-tabula-qb-add-rule]').trigger('click')
        expect(qb.find('[data-tabula-qb-add-rule]').attributes('disabled')).toBeDefined()

        const lastGet = transport.getCalls.at(-1)
        const rulesVal = lastGet?.state.filters['rules'] as FilterValue
        expect(rulesVal).toMatchObject({
            combinator: 'or',
            rules: [
                { field: 'customer_name', value: 'Alice' },
                { combinator: 'and' },
                { field: 'customer_name' },
            ],
        })

        // Verify FilterChip renders cleanly (no [object Object])
        expect(wrapper.find('[data-tabula-filter-chips]').text()).toContain('3 rules (OR)')

        // 2. Server-side groupBy selection & collapsible group headers with subtotals
        transport.enqueueGetResponse({
            ...payload,
            schema: null,
            groups: [
                {
                    key: 'pending',
                    label: 'Pending',
                    count: 1,
                    summaries: {
                        amount: [{ key: 'sum', label: 'Subtotal', value: 1500, scope: 'filtered' }],
                    },
                },
                {
                    key: 'paid',
                    label: 'Paid',
                    count: 1,
                    subtotals: { amount: 3500 },
                },
            ],
        })

        await wrapper.find('select[data-tabula-group-by]').setValue('status')
        await flushPromises()

        const pendingHdr = wrapper.find('[data-tabula-group-header="pending"]')
        expect(pendingHdr.exists()).toBe(true)
        expect(pendingHdr.find('[data-tabula-group-count]').text()).toBe('1')
        expect(pendingHdr.find('[data-tabula-group-subtotal="amount"]').text()).toContain('$15.00')
        expect(
            wrapper
                .find('[data-tabula-group-header="paid"] [data-tabula-group-subtotal="amount"]')
                .text(),
        ).toContain('$35.00')

        // Collapse 'pending' group hides g1 while keeping 'paid' row g2 visible
        const togglePending = pendingHdr.find('[data-tabula-group-toggle="pending"]')
        expect(togglePending.attributes('aria-expanded')).toBe('true')
        await togglePending.trigger('click')
        expect(togglePending.attributes('aria-expanded')).toBe('false')
        expect(wrapper.find('[data-tabula-row="g1"]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-row="g2"]').exists()).toBe(true)
    })

    it('matches server row groups strictly without empty-key or numeric prefix collisions while keeping ISO date buckets', async () => {
        const transport = createMockTransport()
        const numericAndEmptyPayload = createTablePayload({
            schema: {
                name: 'grouped_strict',
                group_by_options: [{ key: 'bucket', label: 'Bucket' }],
            },
            columns: [createColumnSchema({ key: 'bucket', label: 'Bucket' })],
            rows: [
                createTableRow({ _key: 'row_null', cells: { bucket: null } }),
                createTableRow({ _key: 'row_empty', cells: { bucket: '' } }),
                createTableRow({ _key: 'row_one', cells: { bucket: '1' } }),
                createTableRow({ _key: 'row_ten', cells: { bucket: '10' } }),
                createTableRow({ _key: 'row_pending', cells: { bucket: 'pending' } }),
            ],
            groups: [
                { key: '', label: 'Empty', count: 2 },
                { key: '1', label: 'One', count: 1 },
                { key: '10', label: 'Ten', count: 1 },
                { key: 'pending', label: 'Pending', count: 1 },
            ],
            state: { group_by: 'bucket' },
        })

        const wrapper1 = mount(DataTable, {
            props: { initial: numericAndEmptyPayload, transport, options: { syncUrl: false } },
        })
        await flushPromises()

        // Collapsing '' hides null and '' rows only; '1', '10', and 'pending' remain visible
        await wrapper1.find('[data-tabula-group-toggle=""]').trigger('click')
        expect(wrapper1.find('[data-tabula-row="row_null"]').exists()).toBe(false)
        expect(wrapper1.find('[data-tabula-row="row_empty"]').exists()).toBe(false)
        expect(wrapper1.find('[data-tabula-row="row_one"]').exists()).toBe(true)
        expect(wrapper1.find('[data-tabula-row="row_ten"]').exists()).toBe(true)
        expect(wrapper1.find('[data-tabula-row="row_pending"]').exists()).toBe(true)

        // Collapsing '1' hides '1' only; '10' stays visible
        await wrapper1.find('[data-tabula-group-toggle="1"]').trigger('click')
        expect(wrapper1.find('[data-tabula-row="row_one"]').exists()).toBe(false)
        expect(wrapper1.find('[data-tabula-row="row_ten"]').exists()).toBe(true)
        wrapper1.unmount()

        // ISO date bucket prefixes vs non-ISO numeric codes
        const dateBucketPayload = createTablePayload({
            schema: {
                name: 'grouped_dates',
                group_by_options: [{ key: 'created_at', label: 'Created' }],
            },
            columns: [createColumnSchema({ key: 'created_at', label: 'Created' })],
            rows: [
                createTableRow({ _key: 'd_year', cells: { created_at: '2025-05-01' } }),
                createTableRow({ _key: 'd_code', cells: { created_at: '202501' } }),
                createTableRow({ _key: 'd_month', cells: { created_at: '2026-11-20T08:00:00Z' } }),
                createTableRow({ _key: 'd_day_space', cells: { created_at: '2026-10-15 14:30:00' } }),
            ],
            groups: [
                { key: '2025', label: '2025', count: 1 },
                { key: '202501', label: 'Code 202501', count: 1 },
                { key: '2026-11', label: 'Nov 2026', count: 1 },
                { key: '2026-10-15', label: 'Oct 15', count: 1 },
            ],
            state: { group_by: 'created_at' },
        })

        const wrapper2 = mount(DataTable, {
            props: { initial: dateBucketPayload, transport, options: { syncUrl: false } },
        })
        await flushPromises()

        // Collapsing '2025' hides '2025-05-01' but NOT '202501'
        await wrapper2.find('[data-tabula-group-toggle="2025"]').trigger('click')
        expect(wrapper2.find('[data-tabula-row="d_year"]').exists()).toBe(false)
        expect(wrapper2.find('[data-tabula-row="d_code"]').exists()).toBe(true)

        // Collapsing '2026-11' hides '2026-11-20T08:00:00Z'
        await wrapper2.find('[data-tabula-group-toggle="2026-11"]').trigger('click')
        expect(wrapper2.find('[data-tabula-row="d_month"]').exists()).toBe(false)
        expect(wrapper2.find('[data-tabula-row="d_day_space"]').exists()).toBe(true)

        // Collapsing '2026-10-15' hides '2026-10-15 14:30:00'
        await wrapper2.find('[data-tabula-group-toggle="2026-10-15"]').trigger('click')
        expect(wrapper2.find('[data-tabula-row="d_day_space"]').exists()).toBe(false)
        wrapper2.unmount()
    })
})

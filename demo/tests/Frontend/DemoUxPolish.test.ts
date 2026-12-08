import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent } from 'vue'
import {
    TabulaPlugin,
    type ActionSchema,
    type TableInitialPayload,
    type TableRow,
} from '@tabula'
import {
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '@tabula/testing'
import DemoActionsPage from '@/Pages/Demo/Actions.vue'
import DemoComponentsPage from '@/Pages/Demo/Components.vue'
import DemoViewsAndIoPage from '@/Pages/Demo/ViewsAndIo.vue'
import { DEMO_THEME_PRESETS, type TabulaCellRecord } from '@/types/demo'
import type {
    ActionsShowcaseTableCells,
    ComponentsCatalogTableCells,
    CustomersDashboardTableCells,
    InvoicesDashboardTableCells,
    ViewsAndIoOrdersTableCells,
} from '@/types/tabula'

type ViewsOrdersCells = TabulaCellRecord<ViewsAndIoOrdersTableCells>
type CustomersCells = TabulaCellRecord<CustomersDashboardTableCells>
type InvoicesCells = TabulaCellRecord<InvoicesDashboardTableCells>
type ComponentsCells = TabulaCellRecord<ComponentsCatalogTableCells>
type ActionsCells = TabulaCellRecord<ActionsShowcaseTableCells>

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

function makeViewsOrdersPayload(): TableInitialPayload<ViewsOrdersCells> {
    return createTablePayload<ViewsOrdersCells>({
        schema: {
            name: 'views_and_io_orders',
            inertia_prop: 'viewsOrdersTable',
            url_param_prefix: 'orders',
            transport: 'tanstack-query',
            pagination_mode: 'offset',
            count_strategy: 'exact',
            per_page_options: [10, 25, 50],
            default_per_page: 10,
            default_sort: [{ column: 'ordered_at', direction: 'desc' }],
            capabilities: {
                column_resizing: true,
                column_ordering: true,
            },
        },
        columns: [
            createColumnSchema({
                key: 'order_number',
                label: 'Order #',
                sortable: true,
                resizable: true,
            }),
            createColumnSchema({
                key: 'customer_name',
                label: 'Customer',
                sortable: true,
                resizable: true,
            }),
            createColumnSchema({
                key: 'ordered_at',
                label: 'Ordered',
                sortable: true,
            }),
        ],
        data: [
            createTableRow<ViewsOrdersCells>({
                _key: '1',
                cells: {
                    order_number: 'ORD-1001',
                    customer_name: 'Ada Lovelace',
                    status: 'processing',
                    category: 'software',
                    items_count: 3,
                    amount_cents: 42000,
                    currency: 'USD',
                    shipped_at: null,
                    ordered_at: '2026-12-01T10:00:00Z',
                    notes: 'Handle with priority SLA',
                },
            }),
        ],
        endpoints: {
            page: '/demo/views-and-io',
            get: '/demo/views-and-io/data',
            set: null,
            action: null,
        },
    })
}

function makeCustomersPayload(): TableInitialPayload<CustomersCells> {
    return createTablePayload<CustomersCells>({
        schema: {
            name: 'customers',
            inertia_prop: 'customersTable',
            url_param_prefix: 'customers',
            transport: 'fetch',
            pagination_mode: 'offset',
            per_page_options: [10],
            default_per_page: 10,
        },
        columns: [
            createColumnSchema({ key: 'name', label: 'Name', sortable: true }),
            createColumnSchema({ key: 'company', label: 'Company', sortable: true }),
        ],
        data: [
            createTableRow<CustomersCells>({
                _key: 'cust-1',
                cells: {
                    id: '1',
                    name: 'Ada Lovelace',
                    email: 'ada@analytical.io',
                    company: 'Analytical Engines Ltd',
                    country: 'UK',
                    team_name: 'Core Platform',
                    orders_count: 5,
                    created_at: '2026-11-01T09:00:00Z',
                },
            }),
        ],
        endpoints: {
            page: '/demo/views-and-io',
            get: '/demo/views-and-io/customers',
            set: null,
            action: null,
        },
    })
}

function makeInvoicesPayload(): TableInitialPayload<InvoicesCells> {
    return createTablePayload<InvoicesCells>({
        schema: {
            name: 'invoices',
            inertia_prop: 'invoicesTable',
            url_param_prefix: 'invoices',
            transport: 'fetch',
            pagination_mode: 'offset',
            per_page_options: [10],
            default_per_page: 10,
        },
        columns: [
            createColumnSchema({ key: 'invoice_number', label: 'Invoice #', sortable: true }),
            createColumnSchema({ key: 'status', label: 'Status', sortable: true }),
        ],
        data: [],
        endpoints: {
            page: '/demo/views-and-io',
            get: '/demo/views-and-io/invoices',
            set: null,
            action: null,
        },
    })
}

function makeComponentsPayload(): TableInitialPayload<ComponentsCells> {
    return createTablePayload<ComponentsCells>({
        schema: {
            name: 'components_catalog',
            inertia_prop: 'componentsCatalogTable',
            transport: 'tanstack-query',
            pagination_mode: 'offset',
            per_page_options: [10, 25],
            default_per_page: 10,
            capabilities: {
                component_interactions: true,
            },
        },
        columns: [
            createColumnSchema({
                key: 'order_number',
                label: 'Order #',
                component: { name: 'tabula:code', props: { copyable: true }, interactions: [] },
            }),
            createColumnSchema({
                key: 'notes',
                label: 'Notes (Hover)',
                component: {
                    name: 'tabula:truncated-text',
                    props: {
                        max_length: 28,
                        tooltip: true,
                        info_button: true,
                        full_text_display: 'hover',
                    },
                    interactions: [],
                },
            }),
            createColumnSchema({
                key: 'shipping_instructions',
                label: 'Shipping (Popover)',
                component: {
                    name: 'tabula:truncated-text',
                    props: {
                        max_length: 28,
                        info_button: true,
                        full_text_display: 'popover',
                        modal_title: 'Shipping Instructions',
                    },
                    interactions: [],
                },
            }),
            createColumnSchema({
                key: 'contract_terms',
                label: 'Terms (Modal)',
                component: {
                    name: 'tabula:truncated-text',
                    props: {
                        max_length: 28,
                        info_button: true,
                        full_text_display: 'modal',
                        modal_title: 'Full Order Details',
                    },
                    interactions: [],
                },
            }),
            createColumnSchema({
                key: 'customer_company',
                label: 'Customer Company',
                component: {
                    name: 'tabula:editable-text',
                    props: { placeholder: 'Company name' },
                    interactions: [{ name: 'update' }],
                },
            }),
        ],
        data: [
            createTableRow<ComponentsCells>({
                _key: 'comp-1',
                _interactions: {
                    customer_company: ['update'],
                },
                cells: {
                    order_number: 'ORD-2001',
                    items_count: 4,
                    tax_id: '••-•••4321',
                    customer_avatar: 'Ada Lovelace',
                    customer_stack: 'Ada Lovelace',
                    team_region: 'EU-West',
                    notes: 'Priority fulfillment memo for ORD-2001: verify customs clearance and SLA.',
                    shipping_instructions:
                        'Route ORD-2001 via eu-central-1 hub: palletize fragile items and require signature.',
                    contract_terms:
                        'Master supply agreement for ORD-2001: Net-30 invoicing in USD with dedicated escalation.',
                    team_link: 'Core Platform',
                    sort_order: 1,
                    amount_display: 42000,
                    fulfillment_pct: 75,
                    ordered_at: '2026-12-02T11:00:00Z',
                    has_shipped: true,
                    warehouse: 'eu-central-1',
                    category: 'software',
                    status_dot: 'processing',
                    tags: ['vip'],
                    channel_pill: 'web',
                    customer_name: 'Ada Lovelace',
                    customer_company: 'Analytical Engines Ltd',
                    items_count_edit: 4,
                    amount_cents: 42000,
                    shipped_at: '2026-12-03T12:00:00Z',
                    vip_toggle: true,
                    express_check: false,
                    status: 'processing',
                    quick_complete: 'processing',
                },
            }),
        ],
        endpoints: {
            page: '/demo/components',
            get: '/demo/components/data',
            set: '/demo/components/set',
            action: null,
        },
    })
}

function makeActionsPayload(): TableInitialPayload<ActionsCells> {
    const rowActions: ActionSchema[] = [
        {
            key: 'more',
            label: 'More',
            icon: null,
            type: 'group',
            variant: 'default',
            confirm: null,
            fields: [],
            trigger_style: 'ellipsis',
            icon_only: true,
            actions: [
                {
                    key: 'copy_order_number',
                    label: 'Copy Order #',
                    icon: 'clipboard',
                    type: 'frontend',
                    variant: 'default',
                    confirm: null,
                    fields: [],
                    route: null,
                    frontend: {
                        event: 'copy',
                        data: { value: 'ORD-3001' },
                    },
                },
                {
                    key: 'toggle_shipped',
                    label: 'Mark Shipped',
                    icon: null,
                    type: 'function',
                    variant: 'secondary',
                    confirm: null,
                    fields: [],
                    route: null,
                    frontend: null,
                },
            ],
        },
    ]

    return createTablePayload<ActionsCells>({
        schema: {
            name: 'actions_showcase',
            inertia_prop: 'actionsTable',
            transport: 'tanstack-query',
            pagination_mode: 'offset',
            per_page_options: [10, 25],
            default_per_page: 10,
            capabilities: {
                row_selection: true,
                select_all_matching: true,
                selection_summaries: true,
            },
            selection: {
                enabled: true,
                select_all_matching: true,
                summaries: ['amount_cents'],
                match_columns: ['status', 'currency'],
                match_reason: 'Selected orders must share the same status and currency.',
                pin_selected_rows: true,
            },
            row_actions: rowActions,
        },
        columns: [
            createColumnSchema({ key: 'order_number', label: 'Order #' }),
            createColumnSchema({ key: 'customer_name', label: 'Customer' }),
            createColumnSchema({ key: 'status', label: 'Status' }),
        ],
        data: [
            createTableRow<ActionsCells>({
                _key: 'act-1',
                _selectable: true,
                _selection_cohort: { status: 'pending', currency: 'USD' },
                _actions: ['copy_order_number', 'toggle_shipped'],
                cells: {
                    order_number: 'ORD-3001',
                    customer_name: 'Grace Hopper',
                    status: 'pending',
                    category: 'software',
                    priority_tier: 'vip',
                    amount_cents: 19500,
                    currency: 'USD',
                    shipped_at: null,
                    ordered_at: '2026-12-03T10:00:00Z',
                    deleted_at: null,
                },
            }),
        ],
        endpoints: {
            page: '/demo/actions',
            get: '/demo/actions/data',
            set: '/demo/actions/set',
            action: '/demo/actions/action',
        },
    })
}

describe('Demo UX Polish showcase pages', () => {
    beforeEach(() => {
        inertiaMocks.post.mockReset()
        inertiaMocks.get.mockReset()
        inertiaMocks.replace.mockReset()
        inertiaMocks.push.mockReset()
        inertiaMocks.reload.mockReset()
    })

    afterEach(() => {
        vi.unstubAllGlobals()
    })

    it('activates data-tabula-theme="minimal" cleanly and displays the column drag/minimal banner on ViewsAndIo.vue', async () => {
        window.history.replaceState({}, '', '/demo/views-and-io')
        const queryClient = createTestQueryClient()
        const transport = createMockTransport<TableRow<ViewsOrdersCells>>()

        expect(DEMO_THEME_PRESETS.minimal).toEqual({})

        const wrapper = mount(DemoViewsAndIoPage, {
            props: {
                viewsOrdersTable: makeViewsOrdersPayload(),
                customersTable: makeCustomersPayload(),
                invoicesTable: makeInvoicesPayload(),
                filterLayout: 'toolbar',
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

        const banner = wrapper.get('[data-testid="views-and-io-ux-banner"]')
        expect(banner.text()).toBe(
            'Drag any column header to reorder, drag the column edge grip to resize (double-click to auto-fit), or switch to the Minimal theme for ultra-compact spacing.',
        )

        const primaryTable = wrapper.get('[data-tabula-table="views_and_io_orders"]')
        expect(primaryTable.attributes('data-tabula-theme')).toBe('default')
        expect(primaryTable.findAll('[data-tabula-draggable-column]').length).toBeGreaterThan(0)
        expect(primaryTable.findAll('[data-tabula-resize-handle]').length).toBeGreaterThan(0)

        const minimalBtn = wrapper.get('button[data-theme-preset="minimal"]')
        await minimalBtn.trigger('click')
        await flushPromises()

        expect(minimalBtn.attributes('aria-pressed')).toBe('true')
        expect(primaryTable.attributes('data-tabula-theme')).toBe('minimal')
        expect(primaryTable.classes()).toContain('p-0')
        expect(primaryTable.classes()).toContain('border-0')
        expect(primaryTable.classes()).toContain('shadow-none')
        expect(primaryTable.classes()).toContain('bg-transparent')
        expect(primaryTable.classes()).not.toContain('rounded-lg')
        expect(primaryTable.classes()).not.toContain('border-transparent')

        wrapper.unmount()
    })

    it('renders the TruncatedTextCell info-mode and customer.company edit callout alongside all 3 info triggers on Components.vue', async () => {
        window.history.replaceState({}, '', '/demo/components')
        const queryClient = createTestQueryClient()
        const transport = createMockTransport<TableRow<ComponentsCells>>()

        const wrapper = mount(DemoComponentsPage, {
            props: {
                componentsCatalogTable: makeComponentsPayload(),
                recentRevealLogs: [],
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

        const callout = wrapper.get('[data-testid="components-ux-callout"]')
        expect(callout.text()).toContain('Hover')
        expect(callout.text()).toContain('Popover')
        expect(callout.text()).toContain('Modal')
        expect(callout.text()).toContain('Customer Company')
        expect(callout.text()).toContain('customer.company')
        expect(callout.text()).toContain('Admin')
        expect(callout.text()).toContain('Manager')

        const infoButtons = wrapper.findAll('[data-tabula-truncated-info]')
        expect(infoButtons).toHaveLength(3)

        // Popover mode (2nd column)
        await infoButtons[1]!.trigger('click')
        await flushPromises()
        const popover = wrapper.get('[data-tabula-truncated-popover]')
        expect(popover.text()).toContain('Shipping Instructions')
        expect(popover.text()).toContain('palletize fragile items')

        // Modal mode (3rd column)
        await infoButtons[2]!.trigger('click')
        await flushPromises()
        const modal = wrapper.get('[data-tabula-truncated-modal]')
        expect(modal.text()).toContain('Full Order Details')
        expect(modal.text()).toContain('Net-30 invoicing in USD')

        wrapper.unmount()
    })

    it('renders the ellipsis menu and auto-pinned selection callout alongside the More ellipsis dropdown on Actions.vue', async () => {
        window.history.replaceState({}, '', '/demo/actions')
        const queryClient = createTestQueryClient()
        const transport = createMockTransport<TableRow<ActionsCells>>({
            setHandler: (call) =>
                call.payload.operation === 'selection_summary'
                    ? { ok: true, count: 1, summaries: {} }
                    : { ok: true },
        })

        const wrapper = mount(DemoActionsPage, {
            props: {
                actionsTable: makeActionsPayload(),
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

        const callout = wrapper.get('[data-testid="actions-ux-callout"]')
        expect(callout.text()).toContain('ellipsis')
        expect(callout.text()).toContain('pinSelectedRows')

        const ellipsisButton = wrapper.get('button[aria-haspopup="menu"][aria-label="More"]')
        await ellipsisButton.trigger('click')
        await flushPromises()

        const menu = wrapper.get('[role="menu"]')
        expect(menu.text()).toContain('Copy Order #')
        expect(menu.text()).toContain('Mark Shipped')

        const rowCheckbox = wrapper.get('[data-tabula-select-cell] input[type="checkbox"]')
        await rowCheckbox.trigger('change')
        await flushPromises()

        expect(wrapper.get('[data-tabula-row="act-1"]').attributes('data-tabula-row-pinned')).toBe(
            'top',
        )

        wrapper.unmount()
    })
})

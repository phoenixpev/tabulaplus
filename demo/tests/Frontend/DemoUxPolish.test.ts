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
import DemoBulkWorkflowsPage from '@/Pages/Demo/BulkWorkflows.vue'
import DemoComponentsPage from '@/Pages/Demo/Components.vue'
import DemoInlineEditingPage from '@/Pages/Demo/InlineEditing.vue'
import DemoThemingPage from '@/Pages/Demo/Theming.vue'
import { DEMO_THEME_PRESETS, type TabulaCellRecord } from '@/types/demo'
import type {
    ActionsShowcaseTableCells,
    BulkWorkflowsShowcaseTableCells,
    ComponentsCatalogTableCells,
    InlineEditingCatalogTableCells,
    ThemingShowcaseTableCells,
} from '@/types/tabula'

type ThemingCells = TabulaCellRecord<ThemingShowcaseTableCells>
type ComponentsCells = TabulaCellRecord<ComponentsCatalogTableCells>
type InlineEditingCells = TabulaCellRecord<InlineEditingCatalogTableCells>
type ActionsCells = TabulaCellRecord<ActionsShowcaseTableCells>
type BulkWorkflowsCells = TabulaCellRecord<BulkWorkflowsShowcaseTableCells>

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
        ],
        data: [
            createTableRow<ComponentsCells>({
                _key: 'comp-1',
                cells: {
                    order_number: 'ORD-2001',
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

function makeInlineEditingPayload(): TableInitialPayload<InlineEditingCells> {
    return createTablePayload<InlineEditingCells>({
        schema: {
            name: 'inline_editing_catalog',
            inertia_prop: 'inlineEditingTable',
            transport: 'tanstack-query',
            pagination_mode: 'offset',
            per_page_options: [10, 25],
            default_per_page: 10,
        },
        columns: [
            createColumnSchema({ key: 'order_number', label: 'Order #' }),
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
            createTableRow<InlineEditingCells>({
                _key: 'inline-1',
                _interactions: {
                    customer_company: ['update'],
                },
                cells: {
                    order_number: 'ORD-2001',
                    items_count: 4,
                    tax_id: '••-•••4321',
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
            page: '/demo/inline-editing',
            get: '/demo/inline-editing/data',
            set: '/demo/inline-editing/set',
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

    it('activates data-tabula-theme="minimal" cleanly on Theming.vue', async () => {
        window.history.replaceState({}, '', '/demo/theming')
        const queryClient = createTestQueryClient()
        const transport = createMockTransport<TableRow<ThemingCells>>()

        expect(DEMO_THEME_PRESETS.minimal).toEqual({})

        const themingPayload = createTablePayload<ThemingCells>({
            schema: {
                name: 'theming_showcase',
                inertia_prop: 'themingTable',
                transport: 'tanstack-query',
                pagination_mode: 'offset',
                per_page_options: [10, 25],
                default_per_page: 10,
                capabilities: {
                    column_ordering: true,
                    column_resizing: true,
                },
            },
            columns: [
                createColumnSchema({ key: 'order_number', label: 'Order #', resizable: true }),
                createColumnSchema({ key: 'customer_name', label: 'Customer', resizable: true }),
            ],
            data: [
                createTableRow<ThemingCells>({
                    _key: 'thm-1',
                    cells: {
                        order_number: 'ORD-5001',
                        customer_name: 'Ada Lovelace',
                        status: 'processing',
                        category: 'software',
                        amount_cents: 42000,
                        items_count: 3,
                        is_priority: true,
                        ordered_at: '2026-12-02T11:00:00Z',
                    },
                }),
            ],
            endpoints: {
                page: '/demo/theming',
                get: '/demo/theming/table',
                set: '/demo/theming/table/set',
                action: null,
            },
        })

        const wrapper = mount(DemoThemingPage, {
            props: {
                themingTable: themingPayload,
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

        const primaryTable = wrapper.get('[data-tabula-table="theming_showcase"]')
        expect(primaryTable.attributes('data-tabula-theme')).toBe('default')

        const minimalBtn = wrapper.get('button[data-theme-preset="minimal"]')
        await minimalBtn.trigger('click')
        await flushPromises()

        expect(minimalBtn.attributes('aria-pressed')).toBe('true')
        expect(primaryTable.attributes('data-tabula-theme')).toBe('minimal')
        expect(primaryTable.classes()).toContain('p-0')
        expect(primaryTable.classes()).toContain('border-0')
        expect(primaryTable.classes()).toContain('shadow-none')
        expect(primaryTable.classes()).toContain('bg-transparent')

        wrapper.unmount()
    })

    it('renders the TruncatedTextCell info-mode callout on Components.vue and customer.company edit callout on InlineEditing.vue', async () => {
        window.history.replaceState({}, '', '/demo/components')
        const queryClient = createTestQueryClient()
        const transport = createMockTransport<TableRow<ComponentsCells>>()

        const wrapper = mount(DemoComponentsPage, {
            props: {
                componentsCatalogTable: makeComponentsPayload(),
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

        window.history.replaceState({}, '', '/demo/inline-editing')
        const inlineWrapper = mount(DemoInlineEditingPage, {
            props: {
                inlineEditingTable: makeInlineEditingPayload(),
                recentRevealLogs: [],
                transport: createMockTransport<TableRow<InlineEditingCells>>(),
            },
            global: {
                plugins: [
                    [VueQueryPlugin, { queryClient }],
                    [TabulaPlugin, { themes: DEMO_THEME_PRESETS }],
                ],
            },
        })
        await flushPromises()

        const inlineCallout = inlineWrapper.get('[data-testid="components-ux-callout"]')
        expect(inlineCallout.text()).toContain('Customer Company')
        expect(inlineCallout.text()).toContain('customer.company')
        expect(inlineCallout.text()).toContain('Admin')
        expect(inlineCallout.text()).toContain('Manager')

        inlineWrapper.unmount()
    })

    it('renders the ellipsis menu on Actions.vue and auto-pinned selection on BulkWorkflows.vue', async () => {
        window.history.replaceState({}, '', '/demo/actions')
        const queryClient = createTestQueryClient()
        const actionsTransport = createMockTransport<TableRow<ActionsCells>>()

        const wrapper = mount(DemoActionsPage, {
            props: {
                actionsTable: makeActionsPayload(),
                transport: actionsTransport,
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

        const ellipsisButton = wrapper.get('button[aria-haspopup="menu"][aria-label="More"]')
        await ellipsisButton.trigger('click')
        await flushPromises()

        const menu = wrapper.get('[role="menu"]')
        expect(menu.text()).toContain('Copy Order #')
        expect(menu.text()).toContain('Mark Shipped')

        const copyItem = menu.findAll('button, [role="menuitem"]').find((el) =>
            el.text().includes('Copy Order #'),
        )
        expect(copyItem).toBeDefined()
        await copyItem!.trigger('click')
        await flushPromises()

        // Announcements go through a dedicated sr-only live region; the strip that
        // holds interactive Clear/Dismiss controls must NOT itself be a live region.
        const announcer = wrapper.get('[data-testid="frontend-action-announcer"]')
        expect(announcer.attributes('role')).toBe('status')
        expect(announcer.attributes('aria-live')).toBe('polite')
        expect(announcer.classes()).toContain('sr-only')
        expect(announcer.text()).toContain('Frontend action event copy recorded')
        expect(announcer.findAll('button, a, summary, input, select, textarea')).toHaveLength(0)

        const actionStrip = wrapper.get('[data-testid="frontend-action-strip"]')
        expect(actionStrip.attributes('role')).toBeUndefined()
        expect(actionStrip.attributes('aria-live')).toBeUndefined()
        expect(actionStrip.attributes('aria-labelledby')).toBe('frontend-action-strip-heading')
        expect(actionStrip.get('#frontend-action-strip-heading').element.tagName).toBe('SUMMARY')
        expect(actionStrip.findAll('summary button')).toHaveLength(0)
        for (const control of actionStrip.findAll('button')) {
            expect(control.element.parentElement?.closest('button, a, summary')).toBeNull()
        }

        const clearBtn = actionStrip
            .findAll('button')
            .find((btn) => btn.text().trim() === 'Clear')
        expect(clearBtn).toBeDefined()
        expect(clearBtn!.classes()).toContain('min-h-7')

        const dismissBtn = actionStrip.get('[data-testid="dismiss-frontend-action-event"]')
        expect(dismissBtn.attributes('aria-label')).toBe('Dismiss copy event')
        expect(dismissBtn.classes()).toContain('min-h-6')
        await dismissBtn.trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-testid="frontend-action-strip"]').exists()).toBe(false)
        expect(wrapper.find('[data-testid="frontend-action-announcer"]').exists()).toBe(true)

        wrapper.unmount()

        window.history.replaceState({}, '', '/demo/bulk-workflows')
        const bulkPayload = createTablePayload<BulkWorkflowsCells>({
            schema: {
                name: 'bulk_workflows_showcase',
                inertia_prop: 'bulkWorkflowsTable',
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
            },
            columns: [
                createColumnSchema({ key: 'order_number', label: 'Order #' }),
                createColumnSchema({ key: 'customer_name', label: 'Customer' }),
                createColumnSchema({ key: 'status', label: 'Status' }),
            ],
            data: [
                createTableRow<BulkWorkflowsCells>({
                    _key: 'bulk-1',
                    _selectable: true,
                    _selection_cohort: { status: 'pending', currency: 'USD' },
                    cells: {
                        order_number: 'ORD-3001',
                        customer_name: 'Grace Hopper',
                        team_name: 'Core Platform',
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
                page: '/demo/bulk-workflows',
                get: '/demo/bulk-workflows/data',
                set: '/demo/bulk-workflows/set',
                action: '/demo/bulk-workflows/action',
            },
        })

        const bulkWrapper = mount(DemoBulkWorkflowsPage, {
            props: {
                bulkWorkflowsTable: bulkPayload,
                transport: createMockTransport<TableRow<BulkWorkflowsCells>>({
                    setHandler: (call) =>
                        call.payload.operation === 'selection_summary'
                            ? { ok: true, count: 1, summaries: {} }
                            : { ok: true },
                }),
            },
            global: {
                plugins: [
                    [VueQueryPlugin, { queryClient }],
                    [TabulaPlugin, { themes: DEMO_THEME_PRESETS }],
                ],
            },
        })
        await flushPromises()

        const bulkCallout = bulkWrapper.get('[data-testid="actions-ux-callout"]')
        expect(bulkCallout.text()).toContain('pinSelectedRows')

        const rowCheckbox = bulkWrapper.get('[data-tabula-select-cell] input[type="checkbox"]')
        await rowCheckbox.trigger('change')
        await flushPromises()

        expect(bulkWrapper.get('[data-tabula-row="bulk-1"]').attributes('data-tabula-row-pinned')).toBe(
            'top',
        )

        bulkWrapper.unmount()
    })
})

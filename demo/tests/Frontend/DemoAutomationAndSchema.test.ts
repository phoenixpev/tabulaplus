import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent } from 'vue'
import { TabulaPlugin, type TableInitialPayload, type TableRow } from '@tabula'
import {
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '@tabula/testing'
import DemoAutomationPage from '@/Pages/Demo/Automation.vue'
import DemoDynamicSchemaPage from '@/Pages/Demo/DynamicSchema.vue'
import {
    DEMO_THEME_PRESETS,
    type DemoAutomationSummary,
    type DemoDynamicSchemaSummary,
    type DemoPersonaRole,
    type DemoSharedPageProps,
    type TabulaCellRecord,
} from '@/types/demo'
import type {
    AutomationOrdersTableCells,
    DynamicSchemaOrdersTableCells,
} from '@/types/tabula'

type AutomationCells = TabulaCellRecord<AutomationOrdersTableCells>
type DynamicSchemaCells = TabulaCellRecord<DynamicSchemaOrdersTableCells>

const inertiaMocks = vi.hoisted(() => ({
    page: {
        url: '/demo/automation',
        props: {
            appName: 'Tabula Showcase',
            demoPersona: {
                role: 'manager' as DemoPersonaRole,
                name: 'Manager User',
                email: 'manager@tabula.test',
            },
        } as DemoSharedPageProps,
    },
    reload: vi.fn(),
}))

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({
        name: 'InertiaHeadStub',
        props: { title: { type: String, default: '' } },
        setup() {
            return () => null
        },
    }),
    usePage: () => inertiaMocks.page,
    router: {
        post: vi.fn(),
        get: vi.fn(),
        replace: vi.fn(),
        push: vi.fn(),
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

function makeAutomationPayload(): TableInitialPayload<AutomationCells> {
    return createTablePayload<AutomationCells>({
        schema: {
            name: 'automation_orders',
            inertia_prop: 'automationTable',
            url_param_prefix: 'auto',
            transport: 'tanstack-query',
            pagination_mode: 'offset',
            per_page_options: [10, 25],
            default_per_page: 10,
        },
        columns: [
            createColumnSchema({ key: 'order_number', label: 'Order #', sortable: true }),
            createColumnSchema({ key: 'customer_name', label: 'Customer', sortable: true }),
            createColumnSchema({ key: 'status', label: 'Status', sortable: true }),
            createColumnSchema({ key: 'amount_cents', label: 'Amount', sortable: true }),
        ],
        data: [
            createTableRow<AutomationCells>({
                _key: '1',
                cells: {
                    order_number: 'ORD-8001',
                    customer_name: 'Ada Lovelace',
                    team_name: 'Core',
                    status: 'processing',
                    category: 'electronics',
                    currency: 'USD',
                    amount_cents: 52000,
                    items_count: 4,
                    ordered_at: '2026-11-12T09:00:00Z',
                },
                meta: {},
            }),
        ],
        state: { page: 1, per_page: 10 },
        meta: {
            mode: 'offset',
            current_page: 1,
            per_page: 10,
            total: 1,
            last_page: 1,
            from: 1,
            to: 1,
            has_more: false,
            has_previous: false,
        },
        endpoints: {
            page: '/demo/automation',
            get: '/demo/automation/data',
            set: null,
            action: null,
        },
    })
}

function makeDynamicSchemaPayload(): TableInitialPayload<DynamicSchemaCells> {
    return createTablePayload<DynamicSchemaCells>({
        schema: {
            name: 'dynamic_schema_orders',
            inertia_prop: 'dynamicSchemaTable',
            url_param_prefix: 'dyn_schema',
            transport: 'tanstack-query',
            pagination_mode: 'offset',
            per_page_options: [10, 25],
            default_per_page: 10,
        },
        columns: [
            createColumnSchema({ key: 'order_number', label: 'Order #', sortable: true }),
            createColumnSchema({ key: 'customer_name', label: 'Customer', sortable: true }),
            createColumnSchema({ key: 'status', label: 'Status', sortable: true }),
            createColumnSchema({ key: 'amount_cents', label: 'Amount', sortable: true }),
        ],
        data: [
            createTableRow<DynamicSchemaCells>({
                _key: '2',
                cells: {
                    order_number: 'ORD-8102',
                    customer_name: 'Grace Hopper',
                    team_name: 'Ops',
                    status: 'completed',
                    category: 'hardware',
                    currency: 'USD',
                    amount_cents: 34000,
                    items_count: 2,
                    ordered_at: '2026-11-13T09:00:00Z',
                },
                meta: {},
            }),
        ],
        state: { page: 1, per_page: 10 },
        meta: {
            mode: 'offset',
            current_page: 1,
            per_page: 10,
            total: 1,
            last_page: 1,
            from: 1,
            to: 1,
            has_more: false,
            has_previous: false,
        },
        endpoints: {
            page: '/demo/dynamic-schema',
            get: '/demo/dynamic-schema/data',
            set: null,
            action: null,
        },
    })
}

describe('Demo/Automation.vue', () => {
    beforeEach(() => {
        window.history.replaceState({}, '', '/demo/automation')
        inertiaMocks.page.url = '/demo/automation'
        inertiaMocks.page.props.demoPersona = {
            role: 'manager',
            name: 'Manager User',
            email: 'manager@tabula.test',
        }
        inertiaMocks.reload.mockReset()
    })

    it('renders automation_orders, persona banner, alert runs, and refreshes automationSummary', async () => {
        const automationSummary: DemoAutomationSummary = {
            scheduled_exports_count: 2,
            alerts_count: 3,
            recent_alert_runs: [
                {
                    id: 'run-1',
                    alert_name: 'High Pending Value',
                    metric_key: 'sum(amount_cents)',
                    outcome: 'triggered',
                    value: 950000,
                    evaluated_at: '2026-11-15T08:00:00Z',
                },
            ],
        }

        const wrapper = mount(DemoAutomationPage, {
            props: {
                automationTable: makeAutomationPayload(),
                automationSummary,
                transport: createMockTransport<TableRow<AutomationCells>>(),
            },
            global: {
                plugins: [
                    [VueQueryPlugin, { queryClient: createTestQueryClient() }],
                    [TabulaPlugin, { themes: DEMO_THEME_PRESETS }],
                ],
            },
        })
        await flushPromises()

        expect(wrapper.find('[data-tabula-table="automation_orders"]').exists()).toBe(true)
        expect(wrapper.get('[data-testid="automation-persona-banner"]').text()).toContain(
            'Schedule & Alert Creation Enabled',
        )
        expect(wrapper.get('[data-testid="scheduled-exports-count"]').text()).toContain('2')
        expect(wrapper.get('[data-testid="alerts-count"]').text()).toContain('3')
        expect(wrapper.get('[data-testid="alert-runs-panel"]').text()).toContain('High Pending Value')

        await wrapper.get('[data-testid="refresh-automation-summary-btn"]').trigger('click')
        expect(inertiaMocks.reload).toHaveBeenCalledWith(
            expect.objectContaining({
                only: ['automationSummary'],
            }),
        )

        wrapper.unmount()
    })

    it('shows read-only persona scope and empty alert runs notice when viewer active', async () => {
        inertiaMocks.page.props.demoPersona = {
            role: 'viewer',
            name: 'Viewer User',
            email: 'viewer@tabula.test',
        }

        const wrapper = mount(DemoAutomationPage, {
            props: {
                automationTable: makeAutomationPayload(),
                automationSummary: {
                    scheduled_exports_count: 0,
                    alerts_count: 0,
                    recent_alert_runs: [],
                },
                transport: createMockTransport<TableRow<AutomationCells>>(),
            },
            global: {
                plugins: [
                    [VueQueryPlugin, { queryClient: createTestQueryClient() }],
                    [TabulaPlugin, { themes: DEMO_THEME_PRESETS }],
                ],
            },
        })
        await flushPromises()

        expect(wrapper.get('[data-testid="automation-persona-banner"]').text()).toContain(
            'Read-Only Preview',
        )
        expect(wrapper.get('[data-testid="alert-runs-panel"]').text()).toContain(
            'No alert runs recorded yet.',
        )

        wrapper.unmount()
    })
})

describe('Demo/DynamicSchema.vue', () => {
    beforeEach(() => {
        window.history.replaceState({}, '', '/demo/dynamic-schema')
        inertiaMocks.page.url = '/demo/dynamic-schema'
        inertiaMocks.reload.mockReset()
    })

    it('renders dynamic_schema_orders, custom fields, formula columns, and refreshes dynamicSchemaSummary', async () => {
        const dynamicSchemaSummary: DemoDynamicSchemaSummary = {
            custom_fields: [
                {
                    id: 'cf-1',
                    key: 'erp_cost_center',
                    label: 'Cost Center',
                    type: 'string',
                    storage_mode: 'json',
                    storage_target: 'meta->erp_cost_center',
                    filterable: true,
                    editable: true,
                },
            ],
            formula_columns: [
                {
                    id: 'fc-1',
                    key: 'unit_average_cents',
                    label: 'Unit Average',
                    expression: 'amount_cents / items_count',
                    format: 'money',
                    sql_sortable: true,
                },
            ],
        }

        const wrapper = mount(DemoDynamicSchemaPage, {
            props: {
                dynamicSchemaTable: makeDynamicSchemaPayload(),
                dynamicSchemaSummary,
                transport: createMockTransport<TableRow<DynamicSchemaCells>>(),
            },
            global: {
                plugins: [
                    [VueQueryPlugin, { queryClient: createTestQueryClient() }],
                    [TabulaPlugin, { themes: DEMO_THEME_PRESETS }],
                ],
            },
        })
        await flushPromises()

        expect(wrapper.find('[data-tabula-table="dynamic_schema_orders"]').exists()).toBe(true)
        expect(wrapper.get('[data-testid="custom-fields-panel"]').text()).toContain('Cost Center')
        expect(wrapper.get('[data-testid="formula-columns-panel"]').text()).toContain('Unit Average')

        await wrapper.get('[data-testid="refresh-dynamic-schema-btn"]').trigger('click')
        expect(inertiaMocks.reload).toHaveBeenCalledWith(
            expect.objectContaining({
                only: ['dynamicSchemaSummary'],
            }),
        )

        wrapper.unmount()
    })

    it('renders empty state notices when no custom fields or formula columns are defined', async () => {
        const wrapper = mount(DemoDynamicSchemaPage, {
            props: {
                dynamicSchemaTable: makeDynamicSchemaPayload(),
                dynamicSchemaSummary: {
                    custom_fields: [],
                    formula_columns: [],
                },
                transport: createMockTransport<TableRow<DynamicSchemaCells>>(),
            },
            global: {
                plugins: [
                    [VueQueryPlugin, { queryClient: createTestQueryClient() }],
                    [TabulaPlugin, { themes: DEMO_THEME_PRESETS }],
                ],
            },
        })
        await flushPromises()

        expect(wrapper.get('[data-testid="custom-fields-panel"]').text()).toContain(
            'No custom fields defined yet.',
        )
        expect(wrapper.get('[data-testid="formula-columns-panel"]').text()).toContain(
            'No formula columns defined yet.',
        )

        wrapper.unmount()
    })
})

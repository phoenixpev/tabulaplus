import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent } from 'vue'
import { TabulaPlugin, type TableInitialPayload, type TableRow } from '@tabula'
import {
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '@tabula/testing'
import DemoAutomationAndSchemaPage from '@/Pages/Demo/AutomationAndSchema.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import {
    DEMO_THEME_PRESETS,
    type DemoAutomationAndSchemaSummary,
    type DemoPersonaRole,
    type DemoSharedPageProps,
    type TabulaCellRecord,
} from '@/types/demo'
import type { AutomationAndSchemaOrdersTableCells } from '@/types/tabula'

type AutomationCells = TabulaCellRecord<AutomationAndSchemaOrdersTableCells>

const inertiaMocks = vi.hoisted(() => ({
    page: {
        url: '/demo/automation-and-schema',
        props: {
            appName: 'Tabula Showcase',
            demoPersona: {
                role: 'admin' as DemoPersonaRole,
                name: 'Admin User',
                email: 'admin@tabula.test',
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

const SAMPLE_SUMMARY: DemoAutomationAndSchemaSummary = {
    custom_fields: [
        {
            id: 'cf-1',
            key: 'po_reference',
            label: 'PO Reference',
            type: 'text',
            storage_mode: 'json',
            storage_target: 'metadata',
            filterable: true,
            editable: true,
        },
    ],
    formula_columns: [
        {
            id: 'fc-1',
            key: 'avg_item_value',
            label: 'Avg Item Value',
            expression: 'ROUND((amount_cents / MAX(items_count, 1)) / 100, 2)',
            format: 'money',
            sql_sortable: true,
        },
    ],
    scheduled_exports_count: 2,
    alerts_count: 2,
    recent_alert_runs: [
        {
            id: 'ar-1',
            alert_name: 'High Pending Backlog Alert',
            metric_key: 'row_count',
            outcome: 'triggered',
            value: 64,
            evaluated_at: '2026-12-06T12:00:00Z',
        },
    ],
}

function makePayload(): TableInitialPayload<AutomationCells> {
    return createTablePayload<AutomationCells>({
        schema: {
            name: 'automation_schema_orders',
            inertia_prop: 'automationAndSchemaTable',
            transport: 'tanstack-query',
            pagination_mode: 'offset',
            per_page_options: [10, 25],
            default_per_page: 10,
            capabilities: {
                exports: true,
                saved_views: true,
                scheduled_reports: true,
                table_alerts: true,
                conditional_formatting: true,
                formula_columns_manage: true,
            },
            scheduled_reports: {
                presets: ['daily', 'weekly'],
                allow_custom_time: true,
                allow_column_selection: true,
                allow_team_recipients: true,
                allow_run_now: true,
                allowed_recipient_domains: ['tabula.test'],
                max_per_user: 10,
                max_recipients: 5,
                min_interval_minutes: 60,
                formats: [{ key: 'csv', label: 'CSV' }],
                channels: [{ key: 'mail', label: 'Email', target_mode: 'emails' }],
                default_timezone: 'UTC',
            },
            alerts: {
                metrics: [{ key: 'row_count', label: 'Active Orders', aggregate: 'count', column: null }],
                operators: ['gt', 'gte', 'lt'],
                presets: ['hourly', 'daily'],
                allow_delta_conditions: true,
                allow_recovery_notification: true,
                allow_team_recipients: true,
                allowed_recipient_domains: ['tabula.test'],
                default_cooldown_minutes: 60,
                min_cooldown_minutes: 15,
                max_per_user: 10,
                max_recipients: 5,
                min_interval_minutes: 60,
                channels: [{ key: 'notification', label: 'In-App', target_mode: 'self_only' }],
                default_timezone: 'UTC',
            },
            conditional_formatting: {
                can_manage: true,
                max_rules: 20,
                max_condition_depth: 2,
                max_predicates_per_rule: 5,
                max_in_values: 10,
                precedence: 'user_wins',
                merge_strategy: 'merge',
                allow_row_scope: true,
                allow_cell_scope: true,
                allow_column_comparison: true,
                allow_curated_palette: true,
                allow_export_styling: true,
                fields: [],
            },
        },
        columns: [
            createColumnSchema({ key: 'order_number', label: 'Order #', sortable: true }),
            createColumnSchema({ key: 'customer_name', label: 'Customer', sortable: true }),
            createColumnSchema({ key: 'amount_cents', label: 'Amount', sortable: true }),
            createColumnSchema({ key: 'avg_item_value', label: 'Avg Item Value', sortable: true }),
        ],
        data: [
            createTableRow<AutomationCells>({
                _key: 'auto-1',
                cells: {
                    order_number: 'ORD-2026-0001',
                    customer_name: 'Ada Lovelace',
                    team_name: 'Core Platform',
                    status: 'pending',
                    category: 'software',
                    currency: 'USD',
                    amount_cents: 120000,
                    items_count: 3,
                    ordered_at: '2026-12-01T10:00:00Z',
                    avg_item_value: '$400.00',
                    priority_score: '120.0',
                },
            }),
        ],
        endpoints: {
            page: '/demo/automation-and-schema',
            get: '/demo/automation-and-schema/data',
            set: '/demo/automation-and-schema/set',
            action: '/demo/automation-and-schema/action',
            export: '/demo/automation-and-schema/export',
        },
    })
}

describe('Demo/AutomationAndSchema.vue', () => {
    beforeEach(() => {
        window.history.replaceState({}, '', '/demo/automation-and-schema')
        inertiaMocks.reload.mockReset()
        inertiaMocks.reload.mockImplementation((options?: { onFinish?: () => void }) => {
            options?.onFinish?.()
        })
    })

    afterEach(() => {
        document.body.innerHTML = ''
    })

    it('renders checklist, custom fields, formulas, alert runs, toolbar automation buttons, and reloads schemaSummary', async () => {
        const queryClient = createTestQueryClient()
        const wrapper = mount(DemoAutomationAndSchemaPage, {
            props: {
                automationAndSchemaTable: makePayload(),
                schemaSummary: SAMPLE_SUMMARY,
                transport: createMockTransport<TableRow<AutomationCells>>(),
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
            const checklist = wrapper.get('[data-testid="demo-feature-checklist"]')
            await checklist.get('[data-testid="demo-feature-checklist-toggle"]').trigger('click')
            for (const group of DEMO_PAGE_FEATURES.automationAndSchema) {
                expect(checklist.text()).toContain(group.category)
            }

            expect(wrapper.get('[data-testid="scheduled-exports-count"]').text()).toBe('2')
            expect(wrapper.get('[data-testid="alerts-count"]').text()).toBe('2')
            expect(wrapper.get('[data-testid="custom-fields-panel"]').text()).toContain('po_reference')
            expect(wrapper.get('[data-testid="formula-columns-panel"]').text()).toContain('avg_item_value')
            expect(wrapper.get('[data-testid="alert-runs-panel"]').text()).toContain('High Pending Backlog Alert')

            expect(wrapper.find('[data-tabula-table="automation_schema_orders"]').exists()).toBe(true)
            expect(wrapper.find('[data-tabula-schedule-btn]').exists()).toBe(true)
            expect(wrapper.find('[data-tabula-alerts-btn]').exists()).toBe(true)
            expect(wrapper.find('[data-tabula-formatting-trigger]').exists()).toBe(true)

            await wrapper.get('[data-testid="refresh-schema-summary-btn"]').trigger('click')
            expect(inertiaMocks.reload).toHaveBeenCalledWith(
                expect.objectContaining({
                    only: ['schemaSummary'],
                }),
            )
        } finally {
            wrapper.unmount()
        }
    })

    it('renders Guest and Viewer persona guidance and falls back safely when schemaSummary is omitted', async () => {
        inertiaMocks.page.props.demoPersona = {
            role: 'guest',
            name: 'Guest User',
            email: null,
        }

        const guestClient = createTestQueryClient()
        const guestWrapper = mount(DemoAutomationAndSchemaPage, {
            props: {
                automationAndSchemaTable: makePayload(),
                transport: createMockTransport<TableRow<AutomationCells>>(),
            },
            global: {
                plugins: [
                    [VueQueryPlugin, { queryClient: guestClient }],
                    [TabulaPlugin, { themes: DEMO_THEME_PRESETS }],
                ],
            },
        })
        await flushPromises()

        try {
            expect(guestWrapper.get('[data-testid="automation-persona-banner"]').text()).toContain(
                'Guest: read-only view.',
            )
            expect(guestWrapper.get('[data-testid="scheduled-exports-count"]').text()).toBe('0')
            expect(guestWrapper.get('[data-testid="alerts-count"]').text()).toBe('0')
            expect(guestWrapper.get('[data-testid="custom-fields-panel"]').text()).toContain(
                'No custom fields configured.',
            )
            expect(guestWrapper.get('[data-testid="formula-columns-panel"]').text()).toContain(
                'No formula columns configured.',
            )
            expect(guestWrapper.get('[data-testid="alert-runs-panel"]').text()).toContain(
                'No alert evaluations recorded yet.',
            )
        } finally {
            guestWrapper.unmount()
        }

        inertiaMocks.page.props.demoPersona = {
            role: 'viewer',
            name: 'Viewer User',
            email: 'viewer@tabula.test',
        }
        const viewerClient = createTestQueryClient()
        const viewerWrapper = mount(DemoAutomationAndSchemaPage, {
            props: {
                automationAndSchemaTable: makePayload(),
                schemaSummary: SAMPLE_SUMMARY,
                transport: createMockTransport<TableRow<AutomationCells>>(),
            },
            global: {
                plugins: [
                    [VueQueryPlugin, { queryClient: viewerClient }],
                    [TabulaPlugin, { themes: DEMO_THEME_PRESETS }],
                ],
            },
        })
        await flushPromises()

        try {
            expect(viewerWrapper.get('[data-testid="automation-persona-banner"]').text()).toContain(
                'Viewer: create self-service schedules & alerts',
            )
        } finally {
            viewerWrapper.unmount()
        }
    })

    it('guards against double-click refresh while reloading and styles all alert outcomes including null values', async () => {
        let capturedFinish: (() => void) | undefined
        inertiaMocks.reload.mockImplementation((options?: { onFinish?: () => void }) => {
            capturedFinish = options?.onFinish
        })

        const edgeSummary: DemoAutomationAndSchemaSummary = {
            ...SAMPLE_SUMMARY,
            recent_alert_runs: [
                {
                    id: 'ar-ok',
                    alert_name: 'Healthy Queue Alert',
                    metric_key: 'row_count',
                    outcome: 'ok',
                    value: 12,
                    evaluated_at: '2026-12-06T12:00:00Z',
                },
                {
                    id: 'ar-fail',
                    alert_name: 'Broken Threshold Alert',
                    metric_key: 'sum_amount',
                    outcome: 'failed',
                    value: null,
                    evaluated_at: '2026-12-06T12:05:00Z',
                },
                {
                    id: 'ar-paused',
                    alert_name: 'Paused Unauthorized Alert',
                    metric_key: 'row_count',
                    outcome: 'paused_unauthorized',
                    value: 0,
                    evaluated_at: '2026-12-06T12:10:00Z',
                },
            ],
        }

        const queryClient = createTestQueryClient()
        const wrapper = mount(DemoAutomationAndSchemaPage, {
            props: {
                automationAndSchemaTable: makePayload(),
                schemaSummary: edgeSummary,
                transport: createMockTransport<TableRow<AutomationCells>>(),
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
            const refreshBtn = wrapper.get('[data-testid="refresh-schema-summary-btn"]')
            await refreshBtn.trigger('click')
            expect(refreshBtn.attributes('disabled')).toBeDefined()
            expect(refreshBtn.text()).toContain('Refreshing')

            // Duplicate click while in-flight is ignored
            await refreshBtn.trigger('click')
            expect(inertiaMocks.reload).toHaveBeenCalledTimes(1)

            capturedFinish?.()
            await flushPromises()
            expect(refreshBtn.attributes('disabled')).toBeUndefined()
            expect(refreshBtn.text()).toContain('Refresh Summary')

            const runsPanel = wrapper.get('[data-testid="alert-runs-panel"]')
            const runsHtml = runsPanel.html()
            expect(runsHtml).toContain('bg-emerald-50')
            expect(runsHtml).toContain('bg-rose-50')
            expect(runsPanel.text()).toContain('Broken Threshold Alert')
            expect(runsPanel.text()).not.toContain('sum_amount · Value:')
        } finally {
            wrapper.unmount()
        }
    })
})

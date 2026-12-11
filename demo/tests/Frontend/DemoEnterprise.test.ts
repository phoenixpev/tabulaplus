import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, nextTick } from 'vue'
import { TabulaPlugin, type TableInitialPayload, type TableRow } from '@tabula'
import {
    createColumnSchema,
    createFilterSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '@tabula/testing'
import DemoCliReferencePage from '@/Pages/Demo/CliReference.vue'
import DemoRealtimeAndHooksPage from '@/Pages/Demo/RealtimeAndHooks.vue'
import DemoSecurityPage from '@/Pages/Demo/Security.vue'
import {
    DEMO_THEME_PRESETS,
    type DemoCliCommandRef,
    type DemoEnterpriseEncoderMode,
    type DemoGeneratorExample,
    type DemoGuardrailsConfig,
    type DemoHookTelemetry,
    type DemoObservabilityEvent,
    type DemoPersonaRole,
    type DemoSharedPageProps,
    type TabulaCellRecord,
} from '@/types/demo'
import type {
    AutoColumnsOrdersTableCells,
    PolicyOrdersTableCells,
} from '@/types/tabula'

type PolicyCells = TabulaCellRecord<PolicyOrdersTableCells>
type AutoColumnsCells = TabulaCellRecord<AutoColumnsOrdersTableCells>

const inertiaMocks = vi.hoisted(() => ({
    page: {
        url: '/demo/security',
        props: {
            appName: 'Tabula Showcase',
            demoPersona: {
                role: 'manager' as DemoPersonaRole,
                name: 'Manager User',
                email: 'manager@tabula.test',
            },
        } as DemoSharedPageProps,
    },
    get: vi.fn(),
    post: vi.fn(),
    replace: vi.fn(),
    push: vi.fn(),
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

function makePolicyPayload(overrides: {
    data?: TableRow<PolicyCells>[]
    total?: number
} = {}): TableInitialPayload<PolicyCells> {
    const rows = overrides.data ?? [
        createTableRow<PolicyCells>({
            _key: '101',
            cells: {
                order_number: 'ORD-5101',
                customer_name: 'Ada Lovelace',
                status: 'processing',
                category: 'electronics',
                amount_cents: 24500,
                items_count: 3,
                is_priority: true,
                ordered_at: '2026-11-10T09:00:00Z',
            },
            meta: {},
        }),
        createTableRow<PolicyCells>({
            _key: '102',
            cells: {
                order_number: 'ORD-5102',
                customer_name: 'Grace Hopper',
                status: 'completed',
                category: 'software',
                amount_cents: 8900,
                items_count: 1,
                is_priority: false,
                ordered_at: '2026-11-11T10:00:00Z',
            },
            meta: {},
        }),
    ]
    const total = overrides.total ?? rows.length

    return createTablePayload<PolicyCells>({
        schema: {
            name: 'policy_orders',
            inertia_prop: 'policyTable',
            url_param_prefix: 'ent_policy',
            transport: 'tanstack-query',
            pagination_mode: 'offset',
            per_page_options: [10, 25],
            default_per_page: 10,
            broadcast: {
                channel: 'orders',
                events: ['.OrderUpdated'],
                mode: 'banner',
            },
        },
        columns: [
            createColumnSchema({ key: 'order_number', label: 'Order #', sortable: true, searchable: true }),
            createColumnSchema({ key: 'customer_name', label: 'Customer', sortable: true, searchable: true }),
            createColumnSchema({ key: 'status', label: 'Status', sortable: true }),
            createColumnSchema({ key: 'amount_cents', label: 'Amount', sortable: true }),
        ],
        data: rows,
        state: { page: 1, per_page: 10 },
        meta: {
            mode: 'offset',
            current_page: 1,
            per_page: 10,
            total,
            last_page: Math.max(1, Math.ceil(total / 10)),
            from: rows.length > 0 ? 1 : null,
            to: rows.length > 0 ? rows.length : null,
            has_more: total > rows.length,
            has_previous: false,
        },
        endpoints: {
            page: '/demo/security',
            get: '/demo/security/data',
            set: '/demo/security/data',
            action: '/demo/security/action',
        },
    })
}

function makeAutoColumnsPayload(rows?: TableRow<AutoColumnsCells>[]): TableInitialPayload<AutoColumnsCells> {
    const data = rows ?? [
        createTableRow<AutoColumnsCells>({
            _key: '201',
            cells: {
                order_number: 'ORD-6201',
                customer_name: 'Alan Turing',
                customer_email: 'alan@bletchley.uk',
                category: 'hardware',
                status: 'processing',
                items_count: 2,
                amount_cents: 56000,
                ordered_at: '2026-11-12T08:00:00Z',
                created_at: '2026-11-12T08:00:00Z',
                currency: 'USD',
                shipped_at: null,
                sort_order: 1,
            },
            meta: {},
        }),
    ]

    return createTablePayload<AutoColumnsCells>({
        schema: {
            name: 'auto_columns_orders',
            inertia_prop: 'autoColumnsTable',
            url_param_prefix: 'auto_cols',
            transport: 'tanstack-query',
            pagination_mode: 'offset',
            per_page_options: [10, 25],
            default_per_page: 10,
            broadcast: {
                channel: 'orders',
                events: ['.OrderUpdated'],
                mode: 'banner',
            },
        },
        columns: [
            createColumnSchema({ key: 'order_number', label: 'Order #', sortable: true }),
            createColumnSchema({ key: 'customer_name', label: 'Customer', sortable: true }),
            createColumnSchema({ key: 'status', label: 'Status', sortable: true }),
            createColumnSchema({ key: 'amount_cents', label: 'Amount', sortable: true }),
        ],
        filters: [
            createFilterSchema({
                key: 'status',
                label: 'Status',
                type: 'select',
                options: [{ value: 'processing', label: 'Processing' }],
            }),
        ],
        data,
        state: { page: 1, per_page: 10 },
        meta: {
            mode: 'offset',
            current_page: 1,
            per_page: 10,
            total: data.length,
            last_page: 1,
            from: data.length > 0 ? 1 : null,
            to: data.length > 0 ? data.length : null,
            has_more: false,
            has_previous: false,
        },
        endpoints: {
            page: '/demo/enterprise/auto-columns',
            get: '/demo/enterprise/auto-columns/data',
            set: null,
            action: null,
        },
    })
}

const sampleHookTelemetry: DemoHookTelemetry = {
    hooks_executed: ['authorize', 'beforeQuery', 'afterQuery'],
    last_run_at: '2026-11-15T12:00:00Z',
    last_endpoint: '/demo/security',
    before_query_filters: 2,
    page_row_count: 10,
    page_total_cents: 125000,
    updatable_rows_in_page: 4,
    request_hooks: [
        { hook: 'beforeQuery', detail: 'Scoped to visible tenant orders' },
    ],
}

const sampleGuardrails: DemoGuardrailsConfig = {
    max_execution_ms: 2500,
    max_filter_count: 12,
    max_search_terms: 5,
    throttle: '60 requests / minute',
}

describe('Demo/Security.vue', () => {
    beforeEach(() => {
        window.history.replaceState({}, '', '/demo/security')
        inertiaMocks.page.url = '/demo/security'
        inertiaMocks.page.props.demoPersona = {
            role: 'manager',
            name: 'Manager User',
            email: 'manager@tabula.test',
        }
        inertiaMocks.get.mockReset()
        inertiaMocks.get.mockImplementation((_url, _params, opts?: { onFinish?: () => void }) => {
            opts?.onFinish?.()
        })
    })

    afterEach(() => {
        vi.unstubAllGlobals()
    })

    it('renders policy_orders above the fold without a static policy matrix wall and reflects active persona', async () => {
        const transport = createMockTransport<TableRow<PolicyCells>>()
        const wrapper = mount(DemoSecurityPage, {
            props: {
                policyTable: makePolicyPayload(),
                encoderMode: 'encrypted',
                guardrailsConfig: sampleGuardrails,
                hookTelemetry: sampleHookTelemetry,
                transport,
            },
            global: {
                plugins: [
                    [VueQueryPlugin, { queryClient: createTestQueryClient() }],
                    [TabulaPlugin, { themes: DEMO_THEME_PRESETS }],
                ],
            },
        })
        await flushPromises()

        expect(wrapper.find('[data-tabula-table="policy_orders"]').exists()).toBe(true)
        expect(wrapper.find('[data-testid="policy-matrix"]').exists()).toBe(false)
        expect(wrapper.get('[data-testid="security-persona-callout"]').text()).toContain('Manager:')
        expect(wrapper.get('[data-testid="sample-row-key"]').text()).toContain('101')
        expect(wrapper.get('[data-testid="guardrails-summary"]').text()).toContain('2500 ms')

        const legendText = wrapper.get('[data-testid="keyboard-legend"]').text()
        expect(legendText).toContain('↑ / ↓')
        expect(legendText).toContain('Enter / Space')
        expect(legendText).toContain('Cmd / Ctrl + K')
        expect(legendText).toContain('Esc')

        wrapper.unmount()
    })

    it('toggles encrypted vs plain URL encoder mode via Inertia and forwards encoder=plain on table GET requests', async () => {
        const fetchMock = vi.fn<typeof fetch>().mockResolvedValue(
            new Response(
                JSON.stringify({
                    ...makePolicyPayload({
                        data: [
                            createTableRow<PolicyCells>({
                                _key: '103',
                                cells: {
                                    order_number: 'ORD-5103',
                                    customer_name: 'Margaret Hamilton',
                                    status: 'completed',
                                    category: 'aerospace',
                                    amount_cents: 99000,
                                    items_count: 5,
                                    is_priority: true,
                                    ordered_at: '2026-11-12T09:00:00Z',
                                },
                                meta: {},
                            }),
                        ],
                        total: 25,
                    }),
                    schema: null,
                }),
                { status: 200, headers: { 'Content-Type': 'application/json' } },
            ),
        )
        vi.stubGlobal('fetch', fetchMock)

        const wrapper = mount(DemoSecurityPage, {
            props: {
                policyTable: makePolicyPayload({ total: 25 }),
                encoderMode: 'plain' as DemoEnterpriseEncoderMode,
                guardrailsConfig: sampleGuardrails,
                hookTelemetry: sampleHookTelemetry,
            },
            global: {
                plugins: [
                    [VueQueryPlugin, { queryClient: createTestQueryClient() }],
                    [TabulaPlugin, { themes: DEMO_THEME_PRESETS }],
                ],
            },
        })
        await flushPromises()

        await wrapper.get('button[aria-label="Next"]').trigger('click')
        await flushPromises()

        expect(fetchMock).toHaveBeenCalled()
        const requestUrl = String(fetchMock.mock.calls[0]?.[0])
        expect(requestUrl).toContain('encoder=plain')

        await wrapper.get('[data-testid="encoder-toggle"]').trigger('click')
        expect(inertiaMocks.get).toHaveBeenCalledWith(
            '/demo/security',
            { encoder: 'encrypted' },
            expect.objectContaining({ preserveScroll: true }),
        )

        wrapper.unmount()
    })

    it('runs idempotency replay and mismatch checks against /demo/security/idempotency-test', async () => {
        const fetchMock = vi.fn<typeof fetch>().mockImplementation(async (_input, init) => {
            const rawBody = typeof init?.body === 'string' ? init.body : '{}'
            const parsed = JSON.parse(rawBody) as { reference?: string }
            if (parsed.reference === 'ORD-IDEMP-02') {
                return new Response(JSON.stringify({ code: 'idempotency_key_reused' }), {
                    status: 422,
                    headers: { 'Content-Type': 'application/json' },
                })
            }
            return new Response(JSON.stringify({ ok: true, idempotent_replay: true }), {
                status: 200,
                headers: { 'Content-Type': 'application/json' },
            })
        })
        vi.stubGlobal('fetch', fetchMock)

        const wrapper = mount(DemoSecurityPage, {
            props: {
                policyTable: makePolicyPayload(),
                encoderMode: 'encrypted',
                guardrailsConfig: sampleGuardrails,
                hookTelemetry: sampleHookTelemetry,
                transport: createMockTransport<TableRow<PolicyCells>>(),
            },
            global: {
                plugins: [
                    [VueQueryPlugin, { queryClient: createTestQueryClient() }],
                    [TabulaPlugin, { themes: DEMO_THEME_PRESETS }],
                ],
            },
        })
        await flushPromises()

        await wrapper.get('[data-testid="run-idempotency-test-btn"]').trigger('click')
        await flushPromises()
        expect(String(fetchMock.mock.calls[0]?.[0])).toBe('/demo/security/idempotency-test')
        expect(wrapper.get('[data-testid="idempotency-panel"]').text()).toContain('Replay check HTTP 200')

        await wrapper.get('[data-testid="test-idempotency-mismatch-btn"]').trigger('click')
        await flushPromises()
        expect(wrapper.get('[data-testid="idempotency-panel"]').text()).toContain(
            'Mismatch blocked (HTTP 422: idempotency_key_reused)',
        )

        wrapper.unmount()
    })
})

describe('Demo/RealtimeAndHooks.vue', () => {
    beforeEach(() => {
        window.history.replaceState({}, '', '/demo/realtime-and-hooks')
        inertiaMocks.page.url = '/demo/realtime-and-hooks'
    })

    afterEach(() => {
        vi.unstubAllGlobals()
    })

    it('renders auto_columns_orders with scoped slots, hook telemetry, observability feed refresh, and blueprints', async () => {
        const initialEvent: DemoObservabilityEvent = {
            id: 'evt-1',
            event_type: 'TableQueryExecuted',
            table_name: 'auto_columns_orders',
            table_class: 'AutoColumnsOrdersTable',
            actor: 'Manager User',
            summary: 'Loaded 10 rows',
            details: {},
            occurred_at: '2026-11-15T12:00:00Z',
        }
        const refreshedEvent: DemoObservabilityEvent = {
            ...initialEvent,
            id: 'evt-2',
            event_type: 'TableActionExecuted',
            summary: 'Bulk status transitioned',
        }

        const fetchMock = vi.fn<typeof fetch>().mockResolvedValue(
            new Response(
                JSON.stringify({
                    events: [refreshedEvent, initialEvent],
                    hookTelemetry: sampleHookTelemetry,
                }),
                { status: 200, headers: { 'Content-Type': 'application/json' } },
            ),
        )
        vi.stubGlobal('fetch', fetchMock)

        const writeTextMock = vi.fn().mockResolvedValue(undefined)
        vi.stubGlobal('navigator', { clipboard: { writeText: writeTextMock } })

        const wrapper = mount(DemoRealtimeAndHooksPage, {
            props: {
                autoColumnsTable: makeAutoColumnsPayload(),
                hookTelemetry: sampleHookTelemetry,
                recentEvents: [initialEvent],
                autoColumnsTransport: createMockTransport<TableRow<AutoColumnsCells>>(),
            },
            global: {
                plugins: [
                    [VueQueryPlugin, { queryClient: createTestQueryClient() }],
                    [TabulaPlugin, { themes: DEMO_THEME_PRESETS }],
                ],
            },
        })
        await flushPromises()

        expect(wrapper.find('[data-tabula-table="auto_columns_orders"]').exists()).toBe(true)
        expect(wrapper.find('[data-testid="slot-toolbar-actions"]').exists()).toBe(true)
        expect(wrapper.find('[data-testid="slot-header-order-number"]').exists()).toBe(true)
        expect(wrapper.get('[data-testid="hook-telemetry"]').text()).toContain('beforeQuery')
        expect(wrapper.get('[data-testid="observability-feed"]').text()).toContain('Loaded 10 rows')

        await wrapper.get('[data-testid="simulate-realtime-btn"]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(wrapper.find('[data-tabula-realtime-banner]').exists()).toBe(true)

        await wrapper.get('[data-testid="refresh-observability-btn"]').trigger('click')
        await flushPromises()
        expect(String(fetchMock.mock.calls[0]?.[0])).toBe('/demo/realtime-and-hooks/observability')
        expect(wrapper.get('[data-testid="observability-feed"]').text()).toContain('Bulk status transitioned')

        const blueprintCards = wrapper.findAll('[data-testid="enterprise-blueprints-panel"] [data-blueprint-card]')
        expect(blueprintCards).toHaveLength(3)
        expect(wrapper.get('[data-testid="enterprise-blueprints-panel"]').text()).toContain('ScoutDataSource')

        const copyBtn = wrapper
            .findAll('[data-testid="enterprise-blueprints-panel"] button')
            .find((b) => b.text().includes('Copy ScoutDataSource'))
        expect(copyBtn).toBeDefined()
        await copyBtn!.trigger('click')
        expect(writeTextMock).toHaveBeenCalledTimes(1)

        wrapper.unmount()
    })
})

describe('Demo/CliReference.vue', () => {
    it('filters Artisan commands and renders generator snippets', async () => {
        const commands: DemoCliCommandRef[] = [
            {
                command: 'php artisan tabula:types',
                signature: 'tabula:types {--check}',
                category: 'TypeScript',
                description: 'Generate strict TypeScript interfaces for tables.',
            },
            {
                command: 'php artisan tabula:table',
                signature: 'tabula:table {name}',
                category: 'Scaffolding',
                description: 'Scaffold a new AbstractTable class.',
            },
        ]
        const examples: DemoGeneratorExample[] = [
            {
                title: 'Orders DataTable',
                command: 'php artisan tabula:table OrdersTable --model=Order',
                summary: 'Generates typed columns, filters, and search hooks.',
                generated_snippet: 'class OrdersTable extends AbstractTable {}',
            },
        ]

        const wrapper = mount(DemoCliReferencePage, {
            props: {
                cliCommands: commands,
                generatorExamples: examples,
            },
            global: {
                plugins: [
                    [VueQueryPlugin, { queryClient: createTestQueryClient() }],
                    [TabulaPlugin, { themes: DEMO_THEME_PRESETS }],
                ],
            },
        })
        await flushPromises()

        expect(wrapper.findAll('[data-testid="cli-commands-panel"] tbody tr')).toHaveLength(2)
        expect(wrapper.findAll('[data-testid="generator-examples-panel"] article')).toHaveLength(1)
        expect(wrapper.get('[data-testid="generator-examples-panel"]').text()).toContain(
            'class OrdersTable extends AbstractTable {}',
        )

        const searchInput = wrapper.get('input[aria-label="Filter Artisan commands"]')
        await searchInput.setValue('tabula:types')
        await nextTick()

        const visibleRows = wrapper.findAll('[data-testid="cli-commands-panel"] tbody tr')
        expect(visibleRows).toHaveLength(1)
        expect(visibleRows[0]?.text()).toContain('tabula:types')

        wrapper.unmount()
    })
})

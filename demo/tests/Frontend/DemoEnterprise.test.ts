import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent } from 'vue'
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
import DemoEnterprisePage from '@/Pages/Demo/Enterprise.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import {
    DEMO_THEME_PRESETS,
    type DemoCliCommandRef,
    type DemoEnterpriseEncoderMode,
    type DemoGeneratorExample,
    type DemoHookTelemetry,
    type DemoObservabilityEvent,
    type DemoPersonaRole,
    type DemoPolicyMatrixRow,
    type DemoSharedPageProps,
    type TabulaCellRecord,
} from '@/types/demo'
import type { AutoColumnsOrdersTableCells, PolicyOrdersTableCells } from '@/types/tabula'

type PolicyCells = TabulaCellRecord<PolicyOrdersTableCells>
type AutoCells = TabulaCellRecord<AutoColumnsOrdersTableCells>

const inertiaMocks = vi.hoisted(() => ({
    page: {
        url: '/demo/enterprise',
        props: {
            appName: 'Tabula Showcase',
            demoPersona: {
                role: 'guest' as DemoPersonaRole,
                name: 'Guest Visitor',
                email: null,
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
    usePage: () => inertiaMocks.page,
    router: {
        get: inertiaMocks.get,
        post: inertiaMocks.post,
        replace: inertiaMocks.replace,
        push: inertiaMocks.push,
        reload: inertiaMocks.reload,
    },
}))

const SAMPLE_CLI_COMMANDS: DemoCliCommandRef[] = [
    { command: 'tabula:install', signature: 'php artisan tabula:install', category: 'Setup', description: 'Install Tabula' },
    { command: 'make:table', signature: 'php artisan make:table {name} {--table=} {--from-table=}', category: 'Scaffolding', description: 'Create table' },
    { command: 'make:table-component', signature: 'php artisan make:table-component {name}', category: 'Scaffolding', description: 'Create cell' },
    { command: 'make:table-view', signature: 'php artisan make:table-view {name}', category: 'Scaffolding', description: 'Create view' },
    { command: 'tabula:types', signature: 'php artisan tabula:types', category: 'Contracts', description: 'Generate TS types' },
    { command: 'tabula:doctor', signature: 'php artisan tabula:doctor', category: 'Diagnostics', description: 'Inspect tables' },
    { command: 'tabula:inspect', signature: 'php artisan tabula:inspect {table}', category: 'Diagnostics', description: 'Inspect SQL' },
    { command: 'tabula:diff-components', signature: 'php artisan tabula:diff-components', category: 'Diagnostics', description: 'Diff components' },
    { command: 'tabula:schema', signature: 'php artisan tabula:schema', category: 'Contracts', description: 'Export JSON schema' },
    { command: 'tabula:fixtures', signature: 'php artisan tabula:fixtures {table}', category: 'Testing', description: 'Export fixture' },
    { command: 'tabula:prune', signature: 'php artisan tabula:prune', category: 'Maintenance', description: 'Prune exports' },
    { command: 'tabula:run-scheduled-exports', signature: 'php artisan tabula:run-scheduled-exports', category: 'Maintenance', description: 'Run scheduled exports' },
    { command: 'tabula:generate', signature: 'php artisan tabula:generate {table}', category: 'Scaffolding', description: 'Generate table from schema' },
    { command: 'tabula:run-alerts', signature: 'php artisan tabula:run-alerts', category: 'Automations', description: 'Evaluate threshold alerts' },
    { command: 'tabula:approvals:check-sla', signature: 'php artisan tabula:approvals:check-sla', category: 'Governance', description: 'Check approval SLAs' },
    { command: 'tabula:run-import-ingestion', signature: 'php artisan tabula:run-import-ingestion', category: 'Ingestion', description: 'Run import ingestion pipeline' },
    { command: 'tabula:ai-eval', signature: 'php artisan tabula:ai-eval', category: 'AI', description: 'Run AI evaluation suite' },
]

const SAMPLE_GENERATOR_EXAMPLES: DemoGeneratorExample[] = [
    {
        title: 'Generate OrdersTable from live SQLite schema',
        command: 'php artisan tabula:generate orders --with-relations --dry-run',
        summary: 'Introspects columns, foreign keys, and starter filters.',
        generated_snippet: "TextColumn::make('order_number', 'Order Number')->sortable(),",
    },
    {
        title: 'Scaffold PlanningTasks table with make:table --table=',
        command: 'php artisan make:table PlanningTasksTable --table=demo_planning_tasks --dry-run',
        summary: 'Emits Table class and Vue page stub.',
        generated_snippet: "Route::table('/planning-tasks', PlanningTasksTable::class);",
    },
]

const SAMPLE_POLICY_MATRIX: DemoPolicyMatrixRow[] = [
    {
        role: 'admin',
        label: 'Admin',
        permissions: {
            viewAny: true,
            view: true,
            create: true,
            update: true,
            delete: true,
            restore: true,
            forceDelete: true,
            export: true,
            import: true,
        },
    },
    {
        role: 'manager',
        label: 'Manager',
        permissions: {
            viewAny: true,
            view: true,
            create: true,
            update: true,
            delete: true,
            restore: true,
            forceDelete: false,
            export: true,
            import: true,
        },
    },
    {
        role: 'viewer',
        label: 'Viewer',
        permissions: {
            viewAny: true,
            view: true,
            create: false,
            update: false,
            delete: false,
            restore: false,
            forceDelete: false,
            export: true,
            import: false,
        },
    },
    {
        role: 'guest',
        label: 'Guest',
        permissions: {
            viewAny: true,
            view: true,
            create: false,
            update: false,
            delete: false,
            restore: false,
            forceDelete: false,
            export: false,
            import: false,
        },
    },
]

const SAMPLE_HOOK_TELEMETRY: DemoHookTelemetry = {
    hooks_executed: ['beforeQuery', 'afterPaginate', 'authorizeMany', 'transformRow'],
    last_run_at: '2026-12-06T22:00:00Z',
    last_endpoint: 'inertia',
    before_query_filters: 0,
    page_row_count: 10,
    page_total_cents: 125000,
    updatable_rows_in_page: 10,
    request_hooks: [
        { hook: 'beforeQuery', detail: 'Endpoint [inertia] prepared query with 0 active filter(s)' },
        { hook: 'afterPaginate', detail: 'Hydrated 10 page row(s) totaling 125000 cents' },
        { hook: 'authorizeMany', detail: 'Batch-checked update ability across 10/10 page row(s)' },
        { hook: 'transformRow', detail: 'Annotated row meta.lifecycle_hooks (encoder: encrypted)' },
    ],
}

const SAMPLE_EVENTS: DemoObservabilityEvent[] = [
    {
        id: 'evt-1',
        event_type: 'TableQueryExecuted',
        table_name: 'policy_orders',
        table_class: 'PolicyOrdersTable',
        actor: 'Admin User (admin)',
        summary: 'Query [inertia] returned 10 row(s) in 3.21 ms (4 SQL)',
        details: {},
        occurred_at: '2026-12-06T22:00:00Z',
    },
]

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

function makePolicyPayload(encoderMode: DemoEnterpriseEncoderMode = 'encrypted'): TableInitialPayload<PolicyCells> {
    const rowKey = encoderMode === 'plain' ? '42' : 'tb1_abc123encryptedkey'

    return createTablePayload<PolicyCells>({
        schema: {
            name: 'policy_orders',
            inertia_prop: 'policyTable',
            url_param_prefix: 'ent_policy',
            transport: 'tanstack-query',
            pagination_mode: 'offset',
            per_page_options: [10, 25, 50],
            default_per_page: 10,
            command_palette: true,
            capabilities: {
                keyboard_navigation: true,
                row_selection: true,
                multi_sort: true,
                row_expanding: true,
            },
        },
        columns: [
            createColumnSchema({ key: 'order_number', label: 'Order #', sortable: true }),
            createColumnSchema({ key: 'customer_name', label: 'Customer', sortable: true }),
            createColumnSchema({ key: 'status', label: 'Status', sortable: true }),
            createColumnSchema({ key: 'amount_cents', label: 'Amount', sortable: true }),
        ],
        data: [
            createTableRow<PolicyCells>({
                _key: rowKey,
                meta: {
                    lifecycle_hooks: {
                        beforeQuery: true,
                        afterPaginate: true,
                        authorizeMany: true,
                        transformRow: true,
                        encoder_mode: encoderMode,
                    },
                },
                cells: {
                    order_number: 'ORD-2026-1001',
                    customer_name: 'Ada Lovelace',
                    status: 'processing',
                    category: 'software',
                    amount_cents: 125000,
                    items_count: 3,
                    is_priority: true,
                    ordered_at: '2026-12-01T10:00:00Z',
                },
            }),
        ],
        endpoints: {
            page: '/demo/enterprise',
            get: '/demo/enterprise/data',
            set: '/demo/enterprise/set',
            action: '/demo/enterprise/action',
        },
    })
}

function makeAutoColumnsPayload(options: {
    empty?: boolean
    search?: string
    filterStatus?: string
} = {}): TableInitialPayload<AutoCells> {
    const rows = options.empty
        ? []
        : [
              createTableRow<AutoCells>({
                  _key: '10',
                  cells: {
                      order_number: 'ORD-2026-2002',
                      customer_name: 'Grace Hopper',
                      customer_email: 'grace@cobol.test',
                      category: 'software',
                      status: 'pending',
                      items_count: 2,
                      amount_cents: 64000,
                      currency: 'USD',
                      ordered_at: '2026-12-02T12:00:00Z',
                      shipped_at: null,
                      sort_order: 1,
                      created_at: '2026-12-02T12:00:00Z',
                  },
              }),
          ]

    return createTablePayload<AutoCells>({
        schema: {
            name: 'auto_columns_orders',
            inertia_prop: 'autoColumnsTable',
            url_param_prefix: 'ent_auto',
            transport: 'tanstack-query',
            pagination_mode: 'offset',
            default_density: 'compact',
            broadcast: {
                channel: 'orders.demo',
                events: ['OrderUpdated'],
                mode: 'banner',
            },
            capabilities: {
                exports: false,
                imports: false,
                search: true,
            },
            search: {
                placeholder: 'Search auto-derived orders...',
                debounce_ms: 250,
                min_length: 1,
                max_length: 120,
            },
            empty_state: {
                heading: 'No orders found',
                description: 'No auto-columns rows available.',
                icon: null,
                action: null,
                filtered_heading: 'No matching auto-columns orders',
                filtered_description: 'Try clearing active filters.',
            },
        },
        columns: [
            createColumnSchema({ key: 'order_number', label: 'Order Number', sortable: true, searchable: true }),
            createColumnSchema({ key: 'customer_name', label: 'Customer Name', searchable: true }),
            createColumnSchema({ key: 'status', label: 'Status' }),
        ],
        filters: [
            createFilterSchema({
                key: 'status',
                label: 'Status',
                type: 'select',
                options: [{ value: 'pending', label: 'Pending' }],
            }),
        ],
        state: {
            search: options.search ?? '',
            filters: options.filterStatus ? { status: options.filterStatus } : {},
        },
        data: rows,
        endpoints: {
            page: '/demo/enterprise/auto-columns',
            get: '/demo/enterprise/auto-columns/data',
            set: null,
            action: null,
            export: null,
            import: null,
            import_template: null,
        },
    })
}

function mountEnterprisePage(options: {
    encoderMode?: DemoEnterpriseEncoderMode
    autoColumnsEmpty?: boolean
    autoColumnsFilterStatus?: string
    useRealPolicyTransport?: boolean
    queryClient?: QueryClient
} = {}) {
    const queryClient = options.queryClient ?? createTestQueryClient()
    const encoderMode = options.encoderMode ?? 'encrypted'

    return mount(DemoEnterprisePage, {
        attachTo: document.body,
        props: {
            policyTable: makePolicyPayload(encoderMode),
            autoColumnsTable: makeAutoColumnsPayload({
                empty: options.autoColumnsEmpty,
                filterStatus: options.autoColumnsFilterStatus,
            }),
            encoderMode,
            guardrailsConfig: {
                max_execution_ms: 5000,
                max_filter_count: 12,
                max_search_terms: 6,
                throttle: '120,1',
            },
            hookTelemetry: SAMPLE_HOOK_TELEMETRY,
            policyMatrix: SAMPLE_POLICY_MATRIX,
            recentEvents: SAMPLE_EVENTS,
            cliCommands: SAMPLE_CLI_COMMANDS,
            generatorExamples: SAMPLE_GENERATOR_EXAMPLES,
            ...(options.useRealPolicyTransport
                ? {}
                : { transport: createMockTransport<TableRow<PolicyCells>>() }),
            autoColumnsTransport: createMockTransport<TableRow<AutoCells>>(),
        },
        global: {
            plugins: [
                [VueQueryPlugin, { queryClient }],
                [TabulaPlugin, { themes: DEMO_THEME_PRESETS }],
            ],
        },
    })
}

describe('Demo/Enterprise.vue', () => {
    beforeEach(() => {
        window.history.replaceState({}, '', '/demo/enterprise')
        inertiaMocks.page.props = {
            appName: 'Tabula Showcase',
            demoPersona: {
                role: 'guest',
                name: 'Guest Visitor',
                email: null,
            },
        }
        inertiaMocks.get.mockReset()
        inertiaMocks.get.mockImplementation((_url, _data, options?: { onFinish?: () => void }) => {
            options?.onFinish?.()
        })
        document.cookie = 'XSRF-TOKEN=test-xsrf-token'
    })

    afterEach(() => {
        vi.unstubAllGlobals()
        document.body.innerHTML = ''
    })

    it('renders retracted DemoFeatureChecklist, policy matrix highlighting active persona, guardrails, hooks, and keyboard legend', async () => {
        inertiaMocks.page.props.demoPersona = {
            role: 'manager',
            name: 'Manager User',
            email: 'manager@tabula.test',
        }

        const wrapper = mountEnterprisePage()
        try {
            await flushPromises()

            const checklist = wrapper.get('[data-testid="demo-feature-checklist"]')
            const toggle = checklist.get('[data-testid="demo-feature-checklist-toggle"]')
            expect(toggle.attributes('aria-expanded')).toBe('false')
            await toggle.trigger('click')
            const checklistPanel = checklist.get('[data-testid="demo-feature-checklist-panel"]')
            for (const group of DEMO_PAGE_FEATURES.enterprise) {
                expect(checklistPanel.text()).toContain(group.category)
            }

            const matrix = wrapper.get('[data-testid="policy-matrix"]')
            expect(matrix.text()).toContain('Active role: manager')
            expect(matrix.get('tr[data-policy-role="manager"]').attributes('data-active-role')).toBe('true')
            expect(matrix.get('tr[data-policy-role="manager"]').text()).toContain('Active')
            expect(matrix.get('tr[data-policy-role="admin"]').attributes('data-active-role')).toBeUndefined()

            const guardrails = wrapper.get('[data-testid="guardrails-summary"]')
            expect(guardrails.text()).toContain('5000 ms')
            expect(guardrails.text()).toContain('12 filters')
            expect(guardrails.text()).toContain('6 terms')
            expect(guardrails.text()).toContain('120,1')

            const hooks = wrapper.get('[data-testid="hook-telemetry"]')
            expect(hooks.text()).toContain('beforeQuery')
            expect(hooks.text()).toContain('afterPaginate')
            expect(hooks.text()).toContain('authorizeMany')
            expect(hooks.text()).toContain('transformRow')
            expect(hooks.text()).toContain('$1,250.00')

            const legend = wrapper.get('[data-testid="keyboard-legend"]')
            expect(legend.text()).toContain('ArrowDown')
            expect(legend.text()).toContain('ArrowUp')
            expect(legend.text()).toContain('Space')
            expect(legend.text()).toContain('Enter')
            expect(legend.text()).toContain('Esc')
            expect(legend.text()).toContain('Cmd/Ctrl')

            const policyTable = wrapper.get('[data-tabula-table="policy_orders"]')
            await policyTable.trigger('keydown', { key: 'j' })
            await flushPromises()
            expect(policyTable.get('tr[data-tabula-row="tb1_abc123encryptedkey"]').attributes('data-tabula-focused')).toBe('true')
        } finally {
            wrapper.unmount()
        }
    })

    it('displays encrypted vs plain sample row keys, toggles encoder via router.get, and appends encoder=plain in httpClient', async () => {
        const queryClient = createTestQueryClient()
        const removeQueriesSpy = vi.spyOn(queryClient, 'removeQueries')
        const encryptedWrapper = mountEnterprisePage({ encoderMode: 'encrypted', queryClient })

        try {
            await flushPromises()
            expect(encryptedWrapper.get('[data-testid="sample-row-key"]').text()).toBe(
                'tb1_abc123encryptedkey',
            )

            const encoderToggle = encryptedWrapper.get('[data-testid="encoder-toggle"]')
            const encryptedBtn = encoderToggle.get('button[data-encoder-mode="encrypted"]')
            const plainBtn = encoderToggle.get('button[data-encoder-mode="plain"]')

            expect(encryptedBtn.attributes('aria-pressed')).toBe('true')
            expect(plainBtn.attributes('aria-pressed')).toBe('false')

            await plainBtn.trigger('click')
            expect(removeQueriesSpy).toHaveBeenCalledWith({ queryKey: ['/demo/enterprise/data'] })
            expect(inertiaMocks.get).toHaveBeenCalledWith(
                '/demo/enterprise',
                { encoder: 'plain' },
                expect.objectContaining({ preserveScroll: true }),
            )
        } finally {
            encryptedWrapper.unmount()
        }

        const fetchSpy = vi.fn().mockResolvedValue(
            new Response(
                JSON.stringify({
                    ...makePolicyPayload('plain'),
                }),
                { status: 200, headers: { 'Content-Type': 'application/json' } },
            ),
        )
        vi.stubGlobal('fetch', fetchSpy)

        const plainWrapper = mountEnterprisePage({
            encoderMode: 'plain',
            useRealPolicyTransport: true,
        })

        try {
            await flushPromises()
            expect(plainWrapper.get('[data-testid="sample-row-key"]').text()).toBe('42')

            const policyTable = plainWrapper.get('[data-tabula-table="policy_orders"]')
            const sortBtn = policyTable.findAll('thead button').find((btn) => btn.text().includes('Order #'))
            expect(sortBtn).toBeDefined()
            await sortBtn!.trigger('click')
            await flushPromises()

            const dataCalls = fetchSpy.mock.calls.filter(([url]) =>
                String(url).includes('/demo/enterprise/data'),
            )
            expect(dataCalls.length).toBeGreaterThanOrEqual(1)
            expect(String(dataCalls[0]![0])).toContain('encoder=plain')
        } finally {
            plainWrapper.unmount()
        }
    })

    it('renders embedded AutoColumns table with scoped slots and reveals TableRealtimeBanner on simulate button click', async () => {
        const wrapper = mountEnterprisePage()
        try {
            await flushPromises()

            const autoTable = wrapper.get('[data-tabula-table="auto_columns_orders"]')
            expect(autoTable.attributes('data-tabula-density')).toBe('compact')
            expect(autoTable.classes()).not.toContain('rounded-tabula')

            expect(autoTable.get('[data-testid="slot-toolbar-actions"]').text()).toContain(
                '#toolbar-actions',
            )
            const customHeader = autoTable.get('[data-testid="slot-header-order-number"]')
            expect(customHeader.text()).toContain('Order Number')
            expect(customHeader.text()).toContain('Auto')

            expect(autoTable.find('[data-tabula-realtime-banner]').exists()).toBe(false)

            await autoTable.get('[data-testid="simulate-realtime-btn"]').trigger('click')
            await vi.dynamicImportSettled()
            await flushPromises()

            const banner = autoTable.get('[data-tabula-realtime-banner]')
            expect(banner.text()).toContain('1 new update available')

            await banner.get('[data-tabula-realtime-refresh]').trigger('click')
            await flushPromises()
            expect(autoTable.find('[data-tabula-realtime-banner]').exists()).toBe(false)
        } finally {
            wrapper.unmount()
        }
    })

    it('renders custom #empty scoped slot with Clear Filters button when autoColumnsTable has no rows and active filter', async () => {
        const wrapper = mountEnterprisePage({
            autoColumnsEmpty: true,
            autoColumnsFilterStatus: 'pending',
        })
        try {
            await flushPromises()

            const autoTable = wrapper.get('[data-tabula-table="auto_columns_orders"]')
            const emptySlot = autoTable.get('[data-testid="slot-empty-state"]')
            expect(emptySlot.text()).toContain('No matching auto-columns orders')
            expect(emptySlot.text()).toContain('#empty')

            const clearBtn = emptySlot.get('[data-testid="slot-empty-clear-filters"]')
            await clearBtn.trigger('click')
            await flushPromises()

            expect(emptySlot.text()).toContain('No orders found')
        } finally {
            wrapper.unmount()
        }
    })

    it('refreshes observability feed, runs idempotency replay and mismatch checks, and displays 17 CLI commands, FEAT-10 generator examples, and blueprints', async () => {
        const refreshedEvent: DemoObservabilityEvent = {
            id: 'evt-2',
            event_type: 'TableComponentInteracted',
            table_name: 'policy_orders',
            table_class: 'PolicyOrdersTable',
            actor: 'Manager User (manager)',
            summary: 'Interaction [toggle] on [is_priority]',
            details: {},
            occurred_at: '2026-12-06T22:05:00Z',
        }

        const fetchSpy = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
            const url = String(input)
            if (url.endsWith('/demo/enterprise/observability')) {
                return new Response(JSON.stringify({ events: [refreshedEvent, ...SAMPLE_EVENTS] }), {
                    status: 200,
                    headers: { 'Content-Type': 'application/json' },
                })
            }
            if (url.endsWith('/demo/enterprise/idempotency-test')) {
                const body = JSON.parse(String(init?.body ?? '{}')) as { reference?: string }
                if (body.reference?.includes('MODIFIED')) {
                    return new Response(
                        JSON.stringify({
                            message: 'Idempotency key reused with a different payload.',
                            code: 'idempotency_key_reused',
                            errors: { idempotency_key: ['Idempotency key reused with a different payload.'] },
                        }),
                        { status: 422, headers: { 'Content-Type': 'application/json' } },
                    )
                }

                const priorCalls = fetchSpy.mock.calls.filter(([reqUrl]) =>
                    String(reqUrl).endsWith('/demo/enterprise/idempotency-test'),
                ).length
                const isReplay = priorCalls > 1
                return new Response(
                    JSON.stringify({
                        ok: true,
                        execution_id: 'exec-uuid-1',
                        reference: body.reference ?? 'ENT-PING',
                        actor_role: 'guest',
                        processed_at: '2026-12-06T22:05:00Z',
                        payload_digest: 'sha256-abc',
                    }),
                    {
                        status: 200,
                        headers: {
                            'Content-Type': 'application/json',
                            ...(isReplay ? { 'Idempotent-Replayed': 'true' } : {}),
                        },
                    },
                )
            }
            return new Response('{}', { status: 404 })
        })
        vi.stubGlobal('fetch', fetchSpy)

        const wrapper = mountEnterprisePage()
        try {
            await flushPromises()

            const obsFeed = wrapper.get('[data-testid="observability-feed"]')
            expect(obsFeed.text()).toContain('TableQueryExecuted')
            await obsFeed.get('[data-testid="refresh-observability-btn"]').trigger('click')
            await flushPromises()
            expect(obsFeed.text()).toContain('TableComponentInteracted')
            expect(obsFeed.text()).toContain('Interaction [toggle] on [is_priority]')

            const idempPanel = wrapper.get('[data-testid="idempotency-panel"]')
            await idempPanel.get('[data-testid="run-idempotency-test-btn"]').trigger('click')
            await flushPromises()

            const postCalls = fetchSpy.mock.calls.filter(([url]) =>
                String(url).endsWith('/demo/enterprise/idempotency-test'),
            )
            expect(postCalls).toHaveLength(2)
            expect(postCalls[0]![1]?.headers).toMatchObject({
                'X-XSRF-TOKEN': 'test-xsrf-token',
                'Idempotency-Key': expect.any(String),
            })
            expect(idempPanel.text()).toContain('HTTP 200')
            expect(idempPanel.text()).toContain('Idempotent-Replayed: true')
            expect(idempPanel.text()).toContain('exec-uuid-1')

            await idempPanel.get('[data-testid="test-idempotency-mismatch-btn"]').trigger('click')
            await flushPromises()
            expect(idempPanel.text()).toContain('HTTP 422')
            expect(idempPanel.text()).toContain('idempotency_key_reused')

            const cliPanel = wrapper.get('[data-testid="cli-commands-panel"]')
            expect(cliPanel.findAll('[data-cli-command]')).toHaveLength(17)
            expect(cliPanel.text()).toContain('tabula:doctor')
            expect(cliPanel.text()).toContain('tabula:run-scheduled-exports')
            expect(cliPanel.text()).toContain('tabula:generate')
            expect(cliPanel.text()).toContain('tabula:run-alerts')
            expect(cliPanel.text()).toContain('tabula:approvals:check-sla')
            expect(cliPanel.text()).toContain('tabula:run-import-ingestion')
            expect(cliPanel.text()).toContain('tabula:ai-eval')

            const generatorPanel = wrapper.get('[data-testid="generator-examples-panel"]')
            expect(generatorPanel.findAll('[data-generator-example]')).toHaveLength(2)
            expect(generatorPanel.text()).toContain('php artisan tabula:generate orders')
            expect(generatorPanel.text()).toContain('make:table PlanningTasksTable --table=demo_planning_tasks')

            const blueprints = wrapper.get('[data-testid="enterprise-blueprints-panel"]')
            expect(blueprints.text()).toContain('ScoutDataSource')
            expect(blueprints.text()).toContain('forceWriteAfterMutation')
            expect(blueprints.text()).toContain('TabulaPlugin')

            const blueprintCopyLabels = blueprints
                .findAll('[data-blueprint-card] button')
                .map((button) => button.attributes('aria-label'))
            expect(blueprintCopyLabels).toEqual([
                'Copy ScoutDataSource + Bounded Eloquent Hydration snippet',
                'Copy Read-Replica Connection & X-Tabula-Fresh Fallback snippet',
                'Copy TabulaPlugin Global Registration Options snippet',
            ])
        } finally {
            wrapper.unmount()
        }
    })

    it('falls back to DEFAULT_GENERATOR_EXAMPLES when omitted and handles generator copy success and clipboard denial cleanly', async () => {
        const originalClipboard = Object.getOwnPropertyDescriptor(navigator, 'clipboard')
        const writeText = vi
            .fn()
            .mockResolvedValueOnce(undefined)
            .mockResolvedValueOnce(undefined)
            .mockRejectedValueOnce(new Error('Clipboard write blocked'))

        Object.defineProperty(navigator, 'clipboard', {
            configurable: true,
            value: { writeText },
        })
        vi.useFakeTimers()

        const queryClient = createTestQueryClient()
        const wrapper = mount(DemoEnterprisePage, {
            attachTo: document.body,
            props: {
                policyTable: makePolicyPayload('encrypted'),
                autoColumnsTable: makeAutoColumnsPayload(),
                transport: createMockTransport<TableRow<PolicyCells>>(),
                autoColumnsTransport: createMockTransport<TableRow<AutoCells>>(),
            },
            global: {
                plugins: [
                    [VueQueryPlugin, { queryClient }],
                    [TabulaPlugin, { themes: DEMO_THEME_PRESETS }],
                ],
            },
        })

        try {
            await flushPromises()

            const generatorPanel = wrapper.get('[data-testid="generator-examples-panel"]')
            expect(generatorPanel.findAll('[data-generator-example]')).toHaveLength(2)
            expect(generatorPanel.text()).toContain('tabula:generate orders')

            const copyCmdBtn = generatorPanel.get('button[data-copy-generator-cmd="0"]')
            await copyCmdBtn.trigger('click')
            await flushPromises()
            expect(writeText).toHaveBeenCalledWith(
                'php artisan tabula:generate orders --with-relations --with-filters --with-actions --dry-run',
            )
            expect(copyCmdBtn.text()).toBe('Copied CMD')

            const copySnippetBtn = generatorPanel.get('button[data-copy-generator-snippet="1"]')
            await copySnippetBtn.trigger('click')
            await flushPromises()
            expect(copySnippetBtn.text()).toBe('Copied')
            expect(copyCmdBtn.text()).toBe('Copy CMD')

            // Subsequent clipboard rejection does not throw or leave a dangling timer
            vi.runOnlyPendingTimers()
            await copyCmdBtn.trigger('click')
            await flushPromises()
            expect(copyCmdBtn.text()).toBe('Copy CMD')
        } finally {
            wrapper.unmount()
            expect(vi.getTimerCount()).toBe(0)
            vi.useRealTimers()
            if (originalClipboard) {
                Object.defineProperty(navigator, 'clipboard', originalClipboard)
            } else {
                Reflect.deleteProperty(navigator, 'clipboard')
            }
        }
    })
})

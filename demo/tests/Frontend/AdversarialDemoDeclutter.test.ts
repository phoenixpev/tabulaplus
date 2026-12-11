import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, nextTick, reactive } from 'vue'
import { TabulaPlugin, type TableRow } from '@tabula'
import {
    createColumnSchema,
    createFilterSchema,
    createMockTransport,
    createTablePayload,
} from '@tabula/testing'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import DemoAuditPage from '@/Pages/Demo/Audit.vue'
import DemoAutomationPage from '@/Pages/Demo/Automation.vue'
import DemoBatchEditingPage from '@/Pages/Demo/BatchEditing.vue'
import DemoCliReferencePage from '@/Pages/Demo/CliReference.vue'
import DemoDetailsPage from '@/Pages/Demo/Details.vue'
import DemoImportExportPage from '@/Pages/Demo/ImportExport.vue'
import DemoOrdersPage from '@/Pages/Demo/Orders.vue'
import DemoPublicEmbedPage from '@/Pages/Demo/PublicEmbed.vue'
import DemoQueryingPage from '@/Pages/Demo/Querying.vue'
import DemoRealtimeAndHooksPage from '@/Pages/Demo/RealtimeAndHooks.vue'
import DemoScaleChaosLabPage from '@/Pages/Demo/Scale/ChaosLab.vue'
import DemoScaleVirtualizedPage from '@/Pages/Demo/Scale/Virtualized.vue'
import DemoScaleWideMatrixPage from '@/Pages/Demo/Scale/WideMatrix.vue'
import DemoScheduledExportsPage from '@/Pages/Demo/ScheduledExports.vue'
import DemoSecurityPage from '@/Pages/Demo/Security.vue'
import DemoTeamOrdersPage from '@/Pages/Demo/TeamOrders.vue'
import DemoUnpaginatedPage from '@/Pages/Demo/Unpaginated.vue'
import DemoViewModesPage from '@/Pages/Demo/ViewModes.vue'
import {
    DEFAULT_DEMO_NAV,
    DEMO_NAV_GROUPS,
    DEMO_THEME_PRESETS,
    type DemoAuditTelemetry,
    type DemoAutomationSummary,
    type DemoCliCommandRef,
    type DemoGeneratorExample,
    type DemoGuardrailsConfig,
    type DemoHookTelemetry,
    type DemoImportExportSummary,
    type DemoNavItem,
    type DemoObservabilityEvent,
    type DemoOrderCells,
    type DemoOrdersShowcaseState,
    type DemoPersonaRole,
    type DemoSharedPageProps,
    type DemoStressDatasetStats,
    type DemoTeamSummary,
    type TabulaCellRecord,
} from '@/types/demo'
import type {
    AuditAndCollaborationOrdersTableCells,
    AutoColumnsOrdersTableCells,
    AutomationOrdersTableCells,
    BatchEditingOrdersTableCells,
    DetailsAndQueryingTableCells,
    ImportExportOrdersTableCells,
    PolicyOrdersTableCells,
    QueryingShowcaseTableCells,
    RelationshipsXlsxModesTableCells,
    StressVirtualizedShipmentsTableCells,
    TeamScopedOrdersTableCells,
    UnpaginatedOrdersTableCells,
    UnpaginatedStressSliceTableCells,
    ViewModesShowcaseTableCells,
} from '@/types/tabula'

type VisitOptions = {
    onFinish?: () => void
    onSuccess?: () => void
    onError?: () => void
    preserveState?: boolean
    preserveScroll?: boolean
    only?: string[]
}

function cloneNavForActiveKey(activeKey: string | null): DemoNavItem[] {
    return DEFAULT_DEMO_NAV.map((item) => ({
        ...item,
        active: item.key === activeKey,
    }))
}

const inertiaMocks = vi.hoisted(() => ({
    page: {
        url: '/demo/orders',
        props: {
            appName: 'Tabula Showcase',
            demoNav: [] as DemoNavItem[],
            demoPersona: {
                role: 'manager' as DemoPersonaRole,
                name: 'Manager User',
                email: 'manager@tabula.test',
            },
        } as DemoSharedPageProps,
    },
    get: vi.fn<(url: string, data?: Record<string, unknown>, options?: VisitOptions) => void>(),
    post: vi.fn<(url: string, data?: Record<string, unknown>, options?: VisitOptions) => void>(),
    replace: vi.fn(),
    push: vi.fn(),
    reload: vi.fn<(options?: VisitOptions) => void>(),
}))

const reactivePage = reactive(inertiaMocks.page)

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({
        name: 'InertiaHeadStub',
        props: { title: { type: String, default: '' } },
        setup() {
            return () => null
        },
    }),
    Link: defineComponent({
        name: 'InertiaLinkStub',
        props: {
            href: { type: String, required: true },
        },
        setup(props, { attrs, slots }) {
            return () => h('a', { href: props.href, ...attrs }, slots.default?.())
        },
    }),
    usePage: () => reactivePage,
    router: {
        get: inertiaMocks.get,
        post: inertiaMocks.post,
        replace: inertiaMocks.replace,
        push: inertiaMocks.push,
        reload: inertiaMocks.reload,
        on: vi.fn(() => vi.fn()),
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

function mountWithPlugins<TComponent>(
    component: TComponent,
    props: Record<string, unknown>,
    slots?: Record<string, () => unknown>,
) {
    return mount(component as Parameters<typeof mount>[0], {
        props: props as never,
        slots: slots as never,
        global: {
            plugins: [
                [VueQueryPlugin, { queryClient: createTestQueryClient() }],
                [TabulaPlugin, { themes: DEMO_THEME_PRESETS }],
            ],
        },
    })
}

function setInertiaContext(url: string, activeKey: string | null): void {
    window.history.replaceState({}, '', url)
    reactivePage.url = url
    reactivePage.props.demoNav = cloneNavForActiveKey(activeKey)
    reactivePage.props.demoPersona = {
        role: 'manager',
        name: 'Manager User',
        email: 'manager@tabula.test',
    }
}

const UNSEEDED_STATS: DemoStressDatasetStats = {
    ready: false,
    seeded: false,
    connection: 'stress',
    total_rows: 0,
    shipments_total: 0,
    shipments_active: 0,
    shipments_trashed: 0,
    legs: 0,
    tag_assignments: 0,
    customs_declarations: 0,
    audit_notes: 0,
    organizations: 0,
    warehouses: 0,
    carriers: 0,
    regions: 0,
    tag_definitions: 0,
    db_size_bytes: null,
}

const SEEDED_STATS: DemoStressDatasetStats = {
    ready: true,
    seeded: true,
    connection: 'stress',
    total_rows: 5_355_406,
    shipments_total: 1_050_000,
    shipments_active: 1_029_000,
    shipments_trashed: 21_000,
    legs: 2_100_000,
    tag_assignments: 1_575_000,
    customs_declarations: 367_500,
    audit_notes: 262_500,
    organizations: 250,
    warehouses: 80,
    carriers: 40,
    regions: 12,
    tag_definitions: 24,
    db_size_bytes: 1_342_177_280,
}

describe('Adversarial DemoLayout navigation & persistence boundaries', () => {
    beforeEach(() => {
        setInertiaContext('/demo/orders', 'orders')
        inertiaMocks.get.mockReset()
        inertiaMocks.post.mockReset()
        inertiaMocks.reload.mockReset()
    })

    afterEach(() => {
        vi.restoreAllMocks()
        vi.unstubAllGlobals()
    })

    it('auto-expands newly navigated sidebar groups across persistent transitions and preserves manual collapse', async () => {
        const wrapper = mountWithPlugins(DemoLayout, {}, { default: () => h('div', 'Showcase Body') })
        await flushPromises()

        // Initially only core is expanded while all 43 links stay mounted under v-show
        expect((wrapper.get('[data-testid="demo-nav-group-core"]').element as HTMLElement).style.display).not.toBe('none')
        expect((wrapper.get('[data-testid="demo-nav-group-enterprise-gov"]').element as HTMLElement).style.display).toBe('none')
        expect(wrapper.findAll('nav[aria-label="Showcase navigation"] a')).toHaveLength(43)

        // Brand links to /demo/orders; footer links to /orders (strict split)
        expect(wrapper.find('aside a[href="/orders"]').exists()).toBe(true)
        expect(wrapper.find('aside a[href="/demo/orders"]').exists()).toBe(true)

        // Navigate across groups to /demo/security (enterprise-gov)
        setInertiaContext('/demo/security', 'security')
        await nextTick()
        await flushPromises()

        expect((wrapper.get('[data-testid="demo-nav-group-enterprise-gov"]').element as HTMLElement).style.display).not.toBe('none')
        expect(wrapper.get('a[href="/demo/security"]').attributes('aria-current')).toBe('page')

        // Manual toggle collapses active group
        await wrapper.get('[data-testid="demo-nav-group-toggle-enterprise-gov"]').trigger('click')
        await nextTick()
        expect((wrapper.get('[data-testid="demo-nav-group-enterprise-gov"]').element as HTMLElement).style.display).toBe('none')

        // Trailing-slash nested route /demo/teams/europe/orders/ keeps Details highlighted in core
        setInertiaContext('/demo/teams/europe/orders/', null)
        await nextTick()
        await flushPromises()
        expect((wrapper.get('[data-testid="demo-nav-group-core"]').element as HTMLElement).style.display).not.toBe('none')
        expect(wrapper.get('a[href="/demo/details"]').attributes('aria-current')).toBe('page')

        wrapper.unmount()
    })

    it('normalizes malformed demoNav safely and survives clipboard writeText rejection in install modal', async () => {
        reactivePage.props.demoNav = null as unknown as DemoNavItem[]
        const writeText = vi.fn().mockRejectedValue(new Error('Clipboard blocked'))
        vi.stubGlobal('navigator', { clipboard: { writeText } })

        const wrapper = mountWithPlugins(DemoLayout, {}, { default: () => h('div', 'Fallback Body') })
        await flushPromises()

        for (const group of DEMO_NAV_GROUPS) {
            expect(wrapper.find(`[data-testid="demo-nav-group-${group.key}"]`).exists()).toBe(true)
        }
        expect(wrapper.findAll('nav[aria-label="Showcase navigation"] a')).toHaveLength(43)

        // Open install modal and trigger copy with rejecting clipboard API
        await wrapper.get('[data-testid="install-package-button"]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        await nextTick()
        const modalCopyBtn = wrapper.find('[data-testid="copy-snippet-composer"]')
        expect(modalCopyBtn.exists()).toBe(true)
        await modalCopyBtn.trigger('click')
        await flushPromises()
        expect(writeText).toHaveBeenCalledTimes(1)

        wrapper.unmount()
    })
})

describe('Adversarial cross-page control deduplication, input clamping & in-flight guards', () => {
    beforeEach(() => {
        inertiaMocks.get.mockReset()
        inertiaMocks.post.mockReset()
        inertiaMocks.reload.mockReset()
    })

    afterEach(() => {
        vi.restoreAllMocks()
        vi.unstubAllGlobals()
    })

    it('Orders.vue omits duplicated theming/history/infinite controls and guards concurrent transport posts', async () => {
        setInertiaContext('/demo/orders', 'orders')

        const showcase: DemoOrdersShowcaseState = {
            pagination_mode: 'offset',
            count_strategy: 'exact',
            transport_mode: 'tanstack-query',
        }

        const ordersTable = createTablePayload<DemoOrderCells>({
            schema: {
                name: 'orders',
                inertia_prop: 'ordersTable',
                transport: 'tanstack-query',
                pagination_mode: 'offset',
                count_strategy: 'exact',
                url_history_mode: 'replace',
                per_page_options: [10, 25],
                default_per_page: 10,
            },
            columns: [createColumnSchema({ key: 'order_number', label: 'Order #', sortable: true })],
            data: [],
            state: { page: 1, per_page: 10 },
            endpoints: { page: '/demo/orders', get: '/demo/orders/data', set: null, action: null },
        })

        // Hold onFinish so we verify in-flight protection
        let pendingFinish: (() => void) | undefined
        inertiaMocks.post.mockImplementation((_url, _data, opts) => {
            pendingFinish = opts?.onFinish
        })

        const wrapper = mountWithPlugins(DemoOrdersPage, {
            ordersTable,
            showcase,
            transport: createMockTransport<TableRow<DemoOrderCells>>(),
        })
        await flushPromises()

        // Cross-page duplicated controls must NOT appear on Orders.vue
        expect(wrapper.find('[aria-label="URL history mode"]').exists()).toBe(false)
        expect(wrapper.text()).not.toContain('Auto-load on scroll')
        expect(wrapper.text()).not.toContain('Light Slate')

        // Clicking active TanStack Query button is a no-op
        const transportGroup = wrapper.get('[aria-label="Transport mode"]')
        const tqBtn = transportGroup.findAll('button').find((b) => b.text().includes('TanStack'))!
        const fetchBtn = transportGroup.findAll('button').find((b) => b.text().includes('Fetch'))!
        await tqBtn.trigger('click')
        expect(inertiaMocks.post).toHaveBeenCalledTimes(0)

        // Rapid double click triggers only 1 POST while in-flight
        await fetchBtn.trigger('click')
        await fetchBtn.trigger('click')
        expect(inertiaMocks.post).toHaveBeenCalledTimes(1)
        // Showcase POST carries only the 3 remaining Orders knobs (no history/theme/density/infinite keys).
        expect(Object.keys(inertiaMocks.post.mock.calls[0]?.[1] ?? {}).sort()).toEqual([
            'count_strategy',
            'pagination_mode',
            'transport_mode',
        ])
        pendingFinish?.()

        wrapper.unmount()
    })

    it('Unpaginated.vue excludes stress slices and handles empty rows cleanly', async () => {
        setInertiaContext('/demo/unpaginated', 'unpaginated')
        type UnpagCells = TabulaCellRecord<UnpaginatedOrdersTableCells>

        const unpaginatedTable = createTablePayload<UnpagCells>({
            schema: {
                name: 'unpaginated_orders',
                inertia_prop: 'unpaginatedTable',
                url_param_prefix: 'unpag',
                transport: 'tanstack-query',
                pagination_mode: 'none',
            },
            columns: [createColumnSchema({ key: 'order_number', label: 'Order #', sortable: true })],
            data: [],
            state: {},
            endpoints: { page: '/demo/unpaginated', get: '/demo/unpaginated/orders', set: null, action: null },
        })

        const wrapper = mountWithPlugins(DemoUnpaginatedPage, {
            unpaginatedTable,
            totalOrdersCount: 0,
            transport: createMockTransport<TableRow<UnpagCells>>(),
        })
        await flushPromises()

        expect(wrapper.find('[data-testid="unpaginated-orders-panel"]').exists()).toBe(true)
        expect(wrapper.find('[data-testid="unpaginated-stress-controls"]').exists()).toBe(false)
        expect(wrapper.find('[aria-label="Stress slice row count"]').exists()).toBe(false)

        wrapper.unmount()
    })

    it('Details.vue skips no-op toggles & blocks concurrent clicks; TeamOrders.vue links back to /demo/details', async () => {
        setInertiaContext('/demo/details', 'details')
        type DetailsCells = TabulaCellRecord<DetailsAndQueryingTableCells>

        const detailsTable = createTablePayload<DetailsCells>({
            schema: {
                name: 'details_and_querying',
                inertia_prop: 'detailsTable',
                transport: 'tanstack-query',
                pagination_mode: 'offset',
                per_page_options: [10],
                default_per_page: 10,
            },
            columns: [createColumnSchema({ key: 'order_number', label: 'Order #', sortable: true })],
            data: [],
            state: { page: 1, per_page: 10 },
            endpoints: { page: '/demo/details', get: '/demo/details/data', set: null, action: null },
        })

        const teams: DemoTeamSummary[] = [
            { id: 1, name: 'Europe Hub', slug: 'europe', region: 'EU' },
            { id: 2, name: 'North America', slug: 'na', region: 'US' },
        ]

        let pendingFinish: (() => void) | undefined
        inertiaMocks.get.mockImplementation((_url, _data, opts) => {
            pendingFinish = opts?.onFinish
        })

        const detailsWrapper = mountWithPlugins(DemoDetailsPage, {
            detailsTable,
            presentation: 'inline',
            expandMode: 'lazy',
            teams,
            transport: createMockTransport<TableRow<DetailsCells>>(),
        })
        await flushPromises()

        const presBtns = detailsWrapper.get('[aria-label="Detail presentation mode"]').findAll('button')
        await presBtns[0]!.trigger('click') // already 'inline' -> no-op
        expect(inertiaMocks.get).toHaveBeenCalledTimes(0)

        await presBtns[1]!.trigger('click') // switch to 'slide_over'
        const expandBtns = detailsWrapper.get('[aria-label="Detail expand mode"]').findAll('button')
        await expandBtns[1]!.trigger('click') // blocked while in-flight
        expect(inertiaMocks.get).toHaveBeenCalledTimes(1)
        pendingFinish?.()
        detailsWrapper.unmount()

        // TeamOrders.vue uses /demo/details back link and marks active team chip aria-current="page"
        setInertiaContext('/demo/teams/europe/orders', null)
        type TeamCells = TabulaCellRecord<TeamScopedOrdersTableCells>
        const teamOrdersTable = createTablePayload<TeamCells>({
            schema: {
                name: 'team_scoped_orders',
                inertia_prop: 'teamOrdersTable',
                transport: 'tanstack-query',
                pagination_mode: 'offset',
                per_page_options: [10],
                default_per_page: 10,
            },
            columns: [createColumnSchema({ key: 'order_number', label: 'Order #', sortable: true })],
            data: [],
            state: { page: 1, per_page: 10 },
            endpoints: {
                page: '/demo/teams/europe/orders',
                get: '/demo/teams/europe/orders/data',
                set: null,
                action: null,
            },
        })

        const teamWrapper = mountWithPlugins(DemoTeamOrdersPage, {
            teamOrdersTable,
            team: teams[0]!,
            allTeams: teams,
            transport: createMockTransport<TableRow<TeamCells>>(),
        })
        await flushPromises()

        expect(teamWrapper.find('a[href="/demo/details"]').exists()).toBe(true)
        expect(teamWrapper.find('a[href="/demo/details-and-querying"]').exists()).toBe(false)
        expect(teamWrapper.get('nav[aria-label="Switch team portal"] a[href="/demo/teams/europe/orders"]').attributes('aria-current')).toBe('page')
        teamWrapper.unmount()
    })

    it('Querying.vue clamps invalid min_line_items input and avoids NaN requests', async () => {
        setInertiaContext('/demo/querying', 'querying')
        type QCells = TabulaCellRecord<QueryingShowcaseTableCells>

        const transport = createMockTransport<TableRow<QCells>>()
        const queryingTable = createTablePayload<QCells>({
            schema: {
                name: 'querying_showcase',
                inertia_prop: 'queryingTable',
                url_param_prefix: 'querying',
                transport: 'tanstack-query',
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
            columns: [createColumnSchema({ key: 'order_number', label: 'Order #', sortable: true })],
            data: [],
            state: { page: 1, per_page: 10 },
            endpoints: { page: '/demo/querying', get: '/demo/querying/data', set: null, action: null },
        })

        const wrapper = mountWithPlugins(DemoQueryingPage, {
            queryingTable,
            groupedDefault: false,
            transport,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        const minItemsInput = wrapper.get('#tabula-filter-querying_showcase-min_line_items')

        await minItemsInput.setValue('-5')
        await minItemsInput.setValue('abc')
        await flushPromises()

        for (const call of transport.getCalls) {
            const rawVal = call.state.filters?.min_line_items
            if (rawVal !== undefined && rawVal !== null && rawVal !== '') {
                const numeric = Number(rawVal)
                expect(Number.isNaN(numeric)).toBe(false)
                expect(numeric).toBeGreaterThanOrEqual(0)
                expect(numeric).toBeLessThanOrEqual(50)
            }
        }

        wrapper.unmount()
    })

    it('BatchEditing.vue survives missing schema.locking and ViewModes.vue omits collaborative lock controls', async () => {
        setInertiaContext('/demo/batch-editing', 'batch-editing')
        type BatchCells = TabulaCellRecord<BatchEditingOrdersTableCells>
        type ViewCells = TabulaCellRecord<ViewModesShowcaseTableCells>

        const batchEditingTable = createTablePayload<BatchCells>({
            schema: {
                name: 'batch_editing_orders',
                inertia_prop: 'batchEditingTable',
                url_param_prefix: 'batch_edit',
                transport: 'tanstack-query',
                pagination_mode: 'offset',
                per_page_options: [10],
                default_per_page: 10,
            },
            columns: [createColumnSchema({ key: 'order_number', label: 'Order #' })],
            data: [],
            state: { page: 1, per_page: 10 },
            endpoints: { page: '/demo/batch-editing', get: '/demo/batch-editing/data', set: null, action: null },
        })

        let finishGet: (() => void) | undefined
        inertiaMocks.get.mockImplementation((_url, _data, opts) => {
            finishGet = opts?.onFinish
        })

        const batchWrapper = mountWithPlugins(DemoBatchEditingPage, {
            batchEditingTable,
            transport: createMockTransport<TableRow<BatchCells>>(),
        })
        await flushPromises()

        const lockBtns = batchWrapper.get('[aria-label="Collaborative edit lock mode"]').findAll('button')
        await lockBtns[0]!.trigger('click') // default soft lock already active
        expect(inertiaMocks.get).toHaveBeenCalledTimes(0)

        await lockBtns[1]!.trigger('click')
        await lockBtns[1]!.trigger('click')
        expect(inertiaMocks.get).toHaveBeenCalledTimes(1)
        finishGet?.()
        batchWrapper.unmount()

        setInertiaContext('/demo/view-modes', 'view-modes')
        const viewModesTable = createTablePayload<ViewCells>({
            schema: {
                name: 'view_modes_orders',
                inertia_prop: 'viewModesTable',
                transport: 'tanstack-query',
                pagination_mode: 'offset',
                per_page_options: [10],
                default_per_page: 10,
            },
            columns: [createColumnSchema({ key: 'order_number', label: 'Order #' })],
            data: [],
            state: { page: 1, per_page: 10 },
            endpoints: { page: '/demo/view-modes', get: '/demo/view-modes/data', set: null, action: null },
        })

        const vmWrapper = mountWithPlugins(DemoViewModesPage, {
            viewModesTable,
            transport: createMockTransport<TableRow<ViewCells>>(),
        })
        await flushPromises()

        expect(vmWrapper.find('[aria-label="Collaborative edit lock mode"]').exists()).toBe(false)
        vmWrapper.unmount()
    })
})

describe('Adversarial Security, Telemetry, Reference, Embed, Automation & Scale edge states', () => {
    beforeEach(() => {
        inertiaMocks.get.mockReset()
        inertiaMocks.post.mockReset()
        inertiaMocks.reload.mockReset()
    })

    afterEach(() => {
        vi.restoreAllMocks()
        vi.unstubAllGlobals()
    })

    it('Security.vue guards idempotency double-clicks and survives rejected fetch cleanly', async () => {
        setInertiaContext('/demo/security', 'security')
        type PolicyCells = TabulaCellRecord<PolicyOrdersTableCells>

        let rejectPending!: (reason?: unknown) => void
        const fetchMock = vi.fn().mockImplementation(
            () =>
                new Promise((_resolve, reject) => {
                    rejectPending = reject
                }),
        )
        vi.stubGlobal('fetch', fetchMock)

        const policyTable = createTablePayload<PolicyCells>({
            schema: {
                name: 'policy_orders',
                inertia_prop: 'policyTable',
                url_param_prefix: 'ent_policy',
                transport: 'tanstack-query',
                pagination_mode: 'offset',
                per_page_options: [10],
                default_per_page: 10,
            },
            columns: [createColumnSchema({ key: 'order_number', label: 'Order #' })],
            data: [],
            state: { page: 1, per_page: 10 },
            endpoints: { page: '/demo/security', get: '/demo/security/data', set: null, action: null },
        })

        const guardrailsConfig: DemoGuardrailsConfig = {
            max_execution_ms: 2500,
            max_filter_count: 12,
            max_search_terms: 5,
            throttle: '60 requests / minute',
        }
        const hookTelemetry: DemoHookTelemetry = {
            hooks_executed: ['authorize'],
            last_run_at: '2026-11-15T12:00:00Z',
            last_endpoint: '/demo/security',
            before_query_filters: 0,
            page_row_count: 0,
            page_total_cents: 0,
            updatable_rows_in_page: 0,
            request_hooks: [],
        }

        const wrapper = mountWithPlugins(DemoSecurityPage, {
            policyTable,
            encoderMode: 'encrypted',
            guardrailsConfig,
            hookTelemetry,
            transport: createMockTransport<TableRow<PolicyCells>>(),
        })
        await flushPromises()

        expect(wrapper.find('[data-testid="policy-matrix"]').exists()).toBe(false)

        const idempBtn = wrapper.get('[data-testid="run-idempotency-test-btn"]')
        await idempBtn.trigger('click')
        await idempBtn.trigger('click')
        expect(fetchMock).toHaveBeenCalledTimes(1)
        expect((idempBtn.element as HTMLButtonElement).disabled).toBe(true)

        rejectPending(new Error('Network down'))
        await flushPromises()
        expect((idempBtn.element as HTMLButtonElement).disabled).toBe(false)
        expect(wrapper.get('[data-testid="idempotency-panel"]').text()).toContain(
            'Network request failed while testing idempotency.',
        )

        wrapper.unmount()
    })

    it('RealtimeAndHooks.vue handles HTTP 500 observability failure without crashing UI', async () => {
        setInertiaContext('/demo/realtime-and-hooks', 'realtime-and-hooks')
        type AutoCells = TabulaCellRecord<AutoColumnsOrdersTableCells>

        vi.stubGlobal(
            'fetch',
            vi.fn().mockResolvedValue({
                ok: false,
                status: 500,
                json: async () => ({ message: 'Server error' }),
            }),
        )

        const autoColumnsTable = createTablePayload<AutoCells>({
            schema: {
                name: 'auto_columns_orders',
                inertia_prop: 'autoColumnsTable',
                transport: 'tanstack-query',
                pagination_mode: 'offset',
                per_page_options: [10],
                default_per_page: 10,
            },
            columns: [createColumnSchema({ key: 'order_number', label: 'Order #' })],
            data: [],
            state: { page: 1, per_page: 10 },
            endpoints: { page: '/demo/realtime-and-hooks', get: '/demo/enterprise/auto-columns', set: null, action: null },
        })

        const wrapper = mountWithPlugins(DemoRealtimeAndHooksPage, {
            autoColumnsTable,
            hookTelemetry: {
                hooks_executed: [],
                last_run_at: '2026-11-15T12:00:00Z',
                last_endpoint: '/demo/realtime-and-hooks',
                before_query_filters: 0,
                page_row_count: 0,
                page_total_cents: 0,
                updatable_rows_in_page: 0,
                request_hooks: [],
            } satisfies DemoHookTelemetry,
            recentEvents: [] as DemoObservabilityEvent[],
            autoColumnsTransport: createMockTransport<TableRow<AutoCells>>(),
        })
        await flushPromises()

        const refreshBtn = wrapper.get('[data-testid="refresh-observability-btn"]')
        await refreshBtn.trigger('click')
        await flushPromises()

        expect((refreshBtn.element as HTMLButtonElement).disabled).toBe(false)
        expect(wrapper.find('[data-testid="observability-feed"]').exists()).toBe(true)

        wrapper.unmount()
    })

    it('CliReference.vue zero-match search, PublicEmbed clipboard error, ScheduledExports empty list, Audit unknown persona & Automation null alert value render safely', async () => {
        // CliReference zero-match
        setInertiaContext('/demo/cli-reference', 'cli-reference')
        const cliCommands: DemoCliCommandRef[] = [
            { command: 'php artisan tabula:types', signature: 'tabula:types', category: 'TS', description: 'Types' },
        ]
        const generatorExamples: DemoGeneratorExample[] = []
        const cliWrapper = mountWithPlugins(DemoCliReferencePage, { cliCommands, generatorExamples })
        await cliWrapper.get('input[aria-label="Filter Artisan commands"]').setValue('___nomatch___')
        await nextTick()
        expect(cliWrapper.findAll('[data-testid="cli-commands-panel"] tbody tr')).toHaveLength(0)
        cliWrapper.unmount()

        // PublicEmbed clipboard failure resilience
        setInertiaContext('/demo/public-embed', 'public-embed')
        const rejectCopy = vi.fn().mockRejectedValue(new Error('Denied'))
        vi.stubGlobal('navigator', { clipboard: { writeText: rejectCopy } })
        const embedWrapper = mountWithPlugins(DemoPublicEmbedPage, {
            embedUrl: 'https://tabula.test/demo/extensions/embed?signature=abc',
        })
        await embedWrapper.get('[data-testid="copy-embed-url"]').trigger('click')
        await flushPromises()
        expect(rejectCopy).toHaveBeenCalledTimes(1)
        embedWrapper.unmount()

        // ScheduledExports empty preview
        setInertiaContext('/demo/scheduled-exports', 'scheduled-exports')
        const schedWrapper = mountWithPlugins(DemoScheduledExportsPage, { scheduledExportsPreview: [] })
        expect(schedWrapper.get('[data-testid="scheduled-exports-table"] tbody').text()).toContain(
            'No scheduled exports registered.',
        )
        schedWrapper.unmount()

        // Audit unknown persona + concurrent refresh guard
        setInertiaContext('/demo/audit', 'audit')
        reactivePage.props.demoPersona = {
            role: 'unknown_role' as DemoPersonaRole,
            name: 'Unknown',
            email: 'unknown@tabula.test',
        }
        type AuditCells = TabulaCellRecord<AuditAndCollaborationOrdersTableCells>
        let auditFinish: (() => void) | undefined
        inertiaMocks.reload.mockImplementation((opts) => {
            auditFinish = opts?.onFinish
        })
        const auditWrapper = mountWithPlugins(DemoAuditPage, {
            auditTable: createTablePayload<AuditCells>({
                schema: {
                    name: 'audit_orders',
                    inertia_prop: 'auditTable',
                    url_param_prefix: 'audit_orders',
                    transport: 'tanstack-query',
                    pagination_mode: 'offset',
                    per_page_options: [10],
                    default_per_page: 10,
                },
                columns: [createColumnSchema({ key: 'order_number', label: 'Order #' })],
                data: [],
                state: { page: 1, per_page: 10 },
                endpoints: { page: '/demo/audit', get: '/demo/audit/data', set: null, action: null },
            }),
            auditTelemetry: {
                change_history_count: 0,
                recent_change_history: [],
                frozen_snapshots: [],
                pii_reveal_audits: [],
            } satisfies DemoAuditTelemetry,
            transport: createMockTransport<TableRow<AuditCells>>(),
        })
        await flushPromises()
        expect(auditWrapper.find('[data-testid="policy-matrix"]').exists()).toBe(false)
        const auditRefresh = auditWrapper.get('[data-testid="refresh-audit-telemetry-btn"]')
        await auditRefresh.trigger('click')
        await auditRefresh.trigger('click')
        expect(inertiaMocks.reload).toHaveBeenCalledTimes(1)
        auditFinish?.()
        auditWrapper.unmount()

        // Automation null alert run value
        setInertiaContext('/demo/automation', 'automation')
        type AutoOrderCells = TabulaCellRecord<AutomationOrdersTableCells>
        const autoWrapper = mountWithPlugins(DemoAutomationPage, {
            automationTable: createTablePayload<AutoOrderCells>({
                schema: {
                    name: 'automation_orders',
                    inertia_prop: 'automationTable',
                    url_param_prefix: 'auto',
                    transport: 'tanstack-query',
                    pagination_mode: 'offset',
                    per_page_options: [10],
                    default_per_page: 10,
                },
                columns: [createColumnSchema({ key: 'order_number', label: 'Order #' })],
                data: [],
                state: { page: 1, per_page: 10 },
                endpoints: { page: '/demo/automation', get: '/demo/automation/data', set: null, action: null },
            }),
            automationSummary: {
                scheduled_exports_count: 0,
                alerts_count: 1,
                recent_alert_runs: [
                    {
                        id: 'run-null',
                        alert_name: 'Null Threshold Check',
                        metric_key: 'count(*)',
                        outcome: 'ok',
                        value: null,
                        evaluated_at: '2026-11-15T08:00:00Z',
                    },
                ],
            } satisfies DemoAutomationSummary,
            transport: createMockTransport<TableRow<AutoOrderCells>>(),
        })
        await flushPromises()
        expect(autoWrapper.get('[data-testid="alert-runs-panel"]').text()).not.toContain('NaN')
        autoWrapper.unmount()
    })

    it('ImportExport.vue switches active tab template link between orders and xlsxModes cleanly', async () => {
        setInertiaContext('/demo/import-export', 'import-export')
        type IEOrderCells = TabulaCellRecord<ImportExportOrdersTableCells>
        type XlsxCells = TabulaCellRecord<RelationshipsXlsxModesTableCells>

        const importExportTable = createTablePayload<IEOrderCells>({
            schema: {
                name: 'import_export_orders',
                inertia_prop: 'importExportTable',
                url_param_prefix: 'import_export',
                transport: 'tanstack-query',
                pagination_mode: 'offset',
                per_page_options: [10],
                default_per_page: 10,
            },
            columns: [createColumnSchema({ key: 'order_number', label: 'Order #' })],
            data: [],
            state: { page: 1, per_page: 10 },
            endpoints: {
                page: '/demo/import-export',
                get: '/demo/import-export/data',
                set: null,
                action: null,
                import_template: '/demo/import-export/import/template',
            },
        })

        const relationshipsXlsxModesTable = createTablePayload<XlsxCells>({
            schema: {
                name: 'relationships_xlsx_modes',
                inertia_prop: 'relationshipsXlsxModesTable',
                transport: 'tanstack-query',
                pagination_mode: 'offset',
                per_page_options: [10],
                default_per_page: 10,
            },
            columns: [createColumnSchema({ key: 'order_number', label: 'Order #' })],
            data: [],
            state: { page: 1, per_page: 10 },
            endpoints: {
                page: '/demo/import-export',
                get: '/demo/relationships/xlsx-modes',
                set: null,
                action: null,
                import_template: null,
            },
        })

        const importSummary: DemoImportExportSummary = {
            mapping_profiles: [],
            ingestion_pipeline: {
                pipeline_key: 'analytics_orders_erp_dropin',
                driver: 'filesystem',
                disk: 'local',
                inbox: 'tabula/inbox',
                processed: 'tabula/processed',
                failed: 'tabula/failed',
                patterns: ['*.csv'],
                profile_id: null,
                command: 'php artisan tabula:ingest analytics_orders_erp_dropin',
            },
        }

        const wrapper = mountWithPlugins(DemoImportExportPage, {
            importExportTable,
            relationshipsXlsxModesTable,
            importSummary,
            transport: createMockTransport<TableRow<IEOrderCells>>(),
            xlsxModesTransport: createMockTransport<TableRow<XlsxCells>>(),
        })
        await flushPromises()

        expect(wrapper.get('[data-testid="xlsx-import-template-link"]').attributes('href')).toBe(
            '/demo/import-export/import/template',
        )

        const xlsxTab = wrapper.get('button[data-import-export-tab="xlsxModes"]')
        await xlsxTab.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        await nextTick()
        expect(wrapper.find('[data-testid="xlsx-modes-explainer"]').exists()).toBe(true)
        expect(wrapper.find('[data-testid="xlsx-import-template-readonly"]').exists()).toBe(true)
        wrapper.unmount()
    })

    it('Scale split pages handle unseeded null tables, invalid jump inputs, guarded slice reload & ChaosLab independence', async () => {
        // 1. Virtualized unseeded
        setInertiaContext('/demo/scale/virtualized', 'scale-virtualized')
        const unseededVirt = mountWithPlugins(DemoScaleVirtualizedPage, {
            virtualizedTable: null,
            unpaginatedStressTable: undefined,
            datasetStats: UNSEEDED_STATS,
            activeSlice: 500,
            seedCommand: 'php artisan demo:seed-stress --rows=1050000',
        })
        await flushPromises()
        expect(unseededVirt.find('[data-testid="stress-unseeded-banner"]').exists()).toBe(true)
        expect(unseededVirt.find('[data-testid="virtualized-not-ready"]').exists()).toBe(true)
        unseededVirt.unmount()

        // 2. Virtualized seeded invalid jump + guarded slice switch
        type VirtCells = TabulaCellRecord<StressVirtualizedShipmentsTableCells>
        type SliceCells = TabulaCellRecord<UnpaginatedStressSliceTableCells>

        let sliceFinish: (() => void) | undefined
        inertiaMocks.get.mockImplementation((_url, _data, opts) => {
            sliceFinish = opts?.onFinish
        })

        const virtualizedTable = createTablePayload<VirtCells>({
            schema: {
                name: 'stress_virtualized_shipments',
                inertia_prop: 'virtualizedTable',
                url_param_prefix: 'stress_virt',
                transport: 'tanstack-query',
                pagination_mode: 'none',
            },
            columns: [createColumnSchema({ key: 'reference_code', label: 'Ref' })],
            data: [],
            state: {},
            endpoints: { page: '/demo/scale/virtualized', get: '/demo/stress-test/virtualized', set: null, action: null },
        })
        const unpaginatedStressTable = createTablePayload<SliceCells>({
            schema: {
                name: 'unpaginated_stress_slice',
                inertia_prop: 'unpaginatedStressTable',
                transport: 'tanstack-query',
                pagination_mode: 'none',
            },
            columns: [createColumnSchema({ key: 'reference_code', label: 'Ref' })],
            data: [],
            state: {},
            endpoints: { page: '/demo/scale/virtualized', get: '/demo/unpaginated/stress-slice', set: null, action: null },
        })

        const seededVirt = mountWithPlugins(DemoScaleVirtualizedPage, {
            virtualizedTable,
            unpaginatedStressTable,
            datasetStats: SEEDED_STATS,
            activeSlice: 500,
            seedCommand: 'php artisan demo:seed-stress --rows=1050000',
            virtualizedTransport: createMockTransport<TableRow<VirtCells>>(),
            stressTransport: createMockTransport<TableRow<SliceCells>>(),
        })
        await flushPromises()

        // Invalid jump inputs do not corrupt telemetry
        const jumpInput = seededVirt.get('[data-testid="virtual-jump-input"]')
        const jumpGo = seededVirt.get('[data-testid="virtual-jump-go"]')
        for (const bad of ['0', '-15', 'abc']) {
            await jumpInput.setValue(bad)
            await jumpGo.trigger('click')
            expect(seededVirt.get('[data-testid="virtual-telemetry"]').text()).not.toContain('NaN')
        }

        // Switch mode to unpaginated stress slice to test slice button in-flight guard
        const unpagModeBtn = seededVirt
            .get('[aria-label="Scale high-volume table mode"]')
            .findAll('button[role="tab"]')
            .find((b) => b.text().includes('500'))!
        await unpagModeBtn.trigger('click')
        await nextTick()

        const slice1kBtn = seededVirt
            .get('[aria-label="Stress slice row count"]')
            .findAll('button')
            .find((b) => b.text().includes('1,000'))!
        await slice1kBtn.trigger('click')
        await slice1kBtn.trigger('click')
        expect(inertiaMocks.get).toHaveBeenCalledTimes(1)
        expect(inertiaMocks.get).toHaveBeenCalledWith(
            '/demo/scale/virtualized',
            { slice: 1000 },
            expect.any(Object),
        )
        sliceFinish?.()
        seededVirt.unmount()

        // 3. WideMatrix unseeded + clipboard rejection
        setInertiaContext('/demo/scale/wide-matrix', 'scale-wide-matrix')
        vi.stubGlobal('navigator', { clipboard: { writeText: vi.fn().mockRejectedValue(new Error('No clipboard')) } })
        const wideWrapper = mountWithPlugins(DemoScaleWideMatrixPage, {
            wideMatrixTable: null,
            datasetStats: UNSEEDED_STATS,
            seedCommand: 'php artisan demo:seed-stress --rows=1050000',
        })
        await flushPromises()
        expect(wideWrapper.find('[data-testid="wide-matrix-not-ready"]').exists()).toBe(true)
        await wideWrapper.get('[data-testid="copy-seed-command"]').trigger('click')
        await flushPromises()
        wideWrapper.unmount()

        // 4. ChaosLab unseeded without any table props
        setInertiaContext('/demo/scale/chaos-lab', 'scale-chaos-lab')
        const chaosWrapper = mountWithPlugins(DemoScaleChaosLabPage, {
            datasetStats: UNSEEDED_STATS,
            seedCommand: 'php artisan demo:seed-stress --rows=1050000',
        })
        await flushPromises()
        expect(chaosWrapper.find('[data-testid="stress-unseeded-banner"]').exists()).toBe(true)
        chaosWrapper.unmount()
    })
})

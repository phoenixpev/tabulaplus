import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, type Component } from 'vue'
import {
    TabulaPlugin,
    type TableInitialPayload,
    type TableRow,
} from '@tabula'
import {
    createColumnSchema,
    createMockTransport,
    createTablePayload,
} from '@tabula/testing'
import DemoFeatureChecklist, {
    type DemoFeatureGroup,
} from '@/components/DemoFeatureChecklist.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import ActionsPage from '@/Pages/Demo/Actions.vue'
import AiAssistantPage from '@/Pages/Demo/AiAssistant.vue'
import AnalyticsAndIngestionPage from '@/Pages/Demo/AnalyticsAndIngestion.vue'
import AuditAndCollaborationPage from '@/Pages/Demo/AuditAndCollaboration.vue'
import AutomationAndSchemaPage from '@/Pages/Demo/AutomationAndSchema.vue'
import ComponentsPage from '@/Pages/Demo/Components.vue'
import DetailsAndQueryingPage from '@/Pages/Demo/DetailsAndQuerying.vue'
import EnterprisePage from '@/Pages/Demo/Enterprise.vue'
import ExtendingPage from '@/Pages/Demo/Extending.vue'
import ExtensionsPage from '@/Pages/Demo/Extensions.vue'
import GovernancePage from '@/Pages/Demo/Governance.vue'
import HeadlessPage from '@/Pages/Demo/Headless.vue'
import InfiniteScrollPage from '@/Pages/Demo/InfiniteScroll.vue'
import OrdersPage from '@/Pages/Demo/Orders.vue'
import PaginatedPagesPage, {
    resetPaginatedPagesShowcaseState,
} from '@/Pages/Demo/PaginatedPages.vue'
import PlanningPage from '@/Pages/Demo/Planning.vue'
import PrefillPage from '@/Pages/Demo/Prefill.vue'
import RelationshipsPage from '@/Pages/Demo/Relationships.vue'
import StressTestPage from '@/Pages/Demo/StressTest.vue'
import TeamOrdersPage from '@/Pages/Demo/TeamOrders.vue'
import ThemingPage from '@/Pages/Demo/Theming.vue'
import UnpaginatedPage from '@/Pages/Demo/Unpaginated.vue'
import ViewModesPage from '@/Pages/Demo/ViewModes.vue'
import ViewsAndIoPage from '@/Pages/Demo/ViewsAndIo.vue'
import {
    DEMO_THEME_PRESETS,
    type DemoOrderCells,
    type DemoPageKey,
    type DemoStressConfigState,
    type DemoStressDatasetStats,
    type DemoTeamSummary,
    type HeadlessOrderCells,
    type TabulaCellRecord,
} from '@/types/demo'
import type {
    ActionsShowcaseTableCells,
    AiAssistantShowcaseTableCells,
    AnalyticsAndIngestionOrdersTableCells,
    AuditAndCollaborationOrdersTableCells,
    AutoColumnsOrdersTableCells,
    AutomationAndSchemaOrdersTableCells,
    ComponentsCatalogTableCells,
    CustomersDashboardTableCells,
    DetailsAndQueryingTableCells,
    ExtendingShowcaseTableCells,
    ExtensionsShowcaseTableCells,
    GovernanceApprovalsTableCells,
    GovernanceOrdersTableCells,
    InfiniteScrollOrdersTableCells,
    InvoicesDashboardTableCells,
    PaginatedPagesOrdersTableCells,
    PlanningWbsTableCells,
    PolicyOrdersTableCells,
    PrefillShowcaseTableCells,
    ProductsCollectionTableCells,
    ProductsQueryBuilderTableCells,
    RelationshipsLabelsTableCells,
    RelationshipsNestedProductsTableCells,
    RelationshipsNotesTableCells,
    RelationshipsOrdersTableCells,
    StressShipmentsTableCells,
    TeamScopedOrdersTableCells,
    ThemingShowcaseTableCells,
    UnpaginatedOrdersTableCells,
    ViewModesShowcaseTableCells,
    ViewsAndIoOrdersTableCells,
} from '@/types/tabula'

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
    usePage: () => ({ url: '/', props: {} }),
    router: {
        post: vi.fn(),
        get: vi.fn(),
        replace: vi.fn(),
        push: vi.fn(),
        reload: vi.fn(),
        on: vi.fn(() => vi.fn()),
    },
}))

const SAMPLE_GROUPS: readonly DemoFeatureGroup[] = [
    {
        category: 'Pagination & Transports',
        items: [
            {
                name: 'Pagination Modes',
                api: 'PaginationMode::Offset | Cursor',
                description: 'Switch between Offset and Cursor pagination live.',
            },
            {
                name: 'Simple Mode Without API Chip',
                description: 'Exercises optional api field rendering.',
            },
        ],
    },
    {
        category: 'Filtering & Search',
        items: [
            {
                name: 'Search Highlighting',
                api: 'highlightSearch(true)',
                description: 'Highlights matching terms in table cells.',
            },
        ],
    },
]

const ALL_DEMO_PAGE_KEYS: readonly DemoPageKey[] = [
    'orders',
    'components',
    'actions',
    'viewsAndIo',
    'detailsAndQuerying',
    'viewModes',
    'extensions',
    'headless',
    'prefill',
    'extending',
    'paginatedPages',
    'teamOrders',
    'relationships',
    'enterprise',
    'theming',
    'stressTest',
    'infiniteScroll',
    'unpaginated',
    'aiAssistant',
    'governance',
    'automationAndSchema',
    'planning',
    'auditAndCollaboration',
    'analyticsAndIngestion',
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

function makeSmokePayload<TCells extends Record<string, unknown>>(
    name: string,
    inertiaProp: string,
    endpointBase: string,
): TableInitialPayload<TCells> {
    return createTablePayload<TCells>({
        schema: {
            name,
            inertia_prop: inertiaProp,
            transport: 'fetch',
            pagination_mode: 'offset',
            per_page_options: [10],
            default_per_page: 10,
        },
        columns: [
            createColumnSchema({ key: 'order_number', label: 'Order #', sortable: true }),
        ],
        data: [],
        endpoints: {
            page: endpointBase,
            get: `${endpointBase}/data`,
            set: null,
            action: null,
        },
    })
}

function expectedFeatureCountLabel(pageKey: DemoPageKey): string {
    const total = DEMO_PAGE_FEATURES[pageKey].reduce((sum, group) => sum + group.items.length, 0)
    return `${total} ${total === 1 ? 'feature' : 'features'}`
}

describe('DemoFeatureChecklist.vue', () => {
    it('starts retracted by default with accurate feature count badge and preview pills', () => {
        const wrapper = mount(DemoFeatureChecklist, {
            props: {
                groups: SAMPLE_GROUPS,
            },
        })

        const container = wrapper.get('[data-testid="demo-feature-checklist"]')
        expect(container.attributes('aria-label')).toBe('Features Demonstrated')

        const toggle = wrapper.get('[data-testid="demo-feature-checklist-toggle"]')
        expect(toggle.attributes('type')).toBe('button')
        expect(toggle.attributes('aria-expanded')).toBe('false')
        expect(toggle.attributes('aria-controls')).toMatch(/^demo-feature-checklist-panel-/)
        expect(toggle.text()).toContain('Features Demonstrated')
        expect(toggle.text()).toContain('Show list')

        const countBadge = wrapper.get('[data-testid="demo-feature-checklist-count"]')
        expect(countBadge.text()).toBe('3 features')

        const previewPills = wrapper.findAll('[data-testid="demo-feature-checklist-preview-pill"]')
        expect(previewPills.map((pill) => pill.text())).toEqual([
            'Pagination & Transports',
            'Filtering & Search',
        ])

        expect(wrapper.find('[data-testid="demo-feature-checklist-panel"]').exists()).toBe(false)

        wrapper.unmount()
    })

    it('uses singular feature grammar when total count is 1', () => {
        const singleGroup: readonly DemoFeatureGroup[] = [
            {
                category: 'Core',
                items: [
                    {
                        name: 'Single Feature',
                        description: 'Verifies singular count label.',
                    },
                ],
            },
        ]

        const wrapper = mount(DemoFeatureChecklist, {
            props: {
                groups: singleGroup,
            },
        })

        expect(wrapper.get('[data-testid="demo-feature-checklist-count"]').text()).toBe('1 feature')

        wrapper.unmount()
    })

    it('expands on click, links aria-controls to panel id, renders groups/chips/descriptions, and retracts on second click', async () => {
        const wrapper = mount(DemoFeatureChecklist, {
            props: {
                groups: SAMPLE_GROUPS,
            },
        })

        const toggle = wrapper.get('[data-testid="demo-feature-checklist-toggle"]')
        const controlsId = toggle.attributes('aria-controls')

        await toggle.trigger('click')

        expect(toggle.attributes('aria-expanded')).toBe('true')
        expect(toggle.text()).toContain('Hide list')
        expect(wrapper.findAll('[data-testid="demo-feature-checklist-preview-pill"]')).toHaveLength(0)

        const panel = wrapper.get('[data-testid="demo-feature-checklist-panel"]')
        expect(panel.attributes('id')).toBe(controlsId)

        const grid = panel.get('div.grid')
        expect(grid.classes()).toContain('grid-cols-1')
        expect(grid.classes()).toContain('md:grid-cols-2')
        expect(grid.classes()).toContain('gap-4')

        const headings = panel.findAll('h3')
        expect(headings.map((h3) => h3.text())).toEqual([
            'Pagination & Transports',
            'Filtering & Search',
        ])

        const items = panel.findAll('li')
        expect(items).toHaveLength(3)

        expect(items[0]!.get('strong').text()).toBe('Pagination Modes')
        expect(items[0]!.get('code').text()).toBe('PaginationMode::Offset | Cursor')
        expect(items[0]!.get('p').text()).toBe('Switch between Offset and Cursor pagination live.')

        // Omit monospace code chip when api is undefined
        expect(items[1]!.get('strong').text()).toBe('Simple Mode Without API Chip')
        expect(items[1]!.find('code').exists()).toBe(false)
        expect(items[1]!.get('p').text()).toBe('Exercises optional api field rendering.')

        expect(items[2]!.get('strong').text()).toBe('Search Highlighting')
        expect(items[2]!.get('code').text()).toBe('highlightSearch(true)')

        // Second click retracts panel
        await toggle.trigger('click')

        expect(toggle.attributes('aria-expanded')).toBe('false')
        expect(toggle.text()).toContain('Show list')
        expect(wrapper.find('[data-testid="demo-feature-checklist-panel"]').exists()).toBe(false)

        wrapper.unmount()
    })

    it('renders expanded on mount when defaultOpen is true and respects custom title', () => {
        const wrapper = mount(DemoFeatureChecklist, {
            props: {
                title: 'Custom Checklist Title',
                groups: SAMPLE_GROUPS,
                defaultOpen: true,
            },
        })

        const container = wrapper.get('[data-testid="demo-feature-checklist"]')
        expect(container.attributes('aria-label')).toBe('Custom Checklist Title')

        const toggle = wrapper.get('[data-testid="demo-feature-checklist-toggle"]')
        expect(toggle.attributes('aria-expanded')).toBe('true')
        expect(toggle.text()).toContain('Custom Checklist Title')
        expect(toggle.text()).toContain('Hide list')

        const panel = wrapper.get('[data-testid="demo-feature-checklist-panel"]')
        expect(panel.text()).toContain('Pagination Modes')
        expect(panel.text()).toContain('Search Highlighting')

        wrapper.unmount()
    })
})

describe('DEMO_PAGE_FEATURES catalog and Headless isolation', () => {
    it('defines non-empty verified feature groups for all 24 demo pages', () => {
        expect(Object.keys(DEMO_PAGE_FEATURES).sort()).toEqual([...ALL_DEMO_PAGE_KEYS].sort())

        for (const key of ALL_DEMO_PAGE_KEYS) {
            const groups = DEMO_PAGE_FEATURES[key]
            expect(groups.length, `${key} should have at least 2 groups`).toBeGreaterThanOrEqual(2)

            for (const group of groups) {
                expect(group.category.trim().length).toBeGreaterThan(0)
                expect(group.items.length).toBeGreaterThan(0)
                for (const item of group.items) {
                    expect(item.name.trim().length).toBeGreaterThan(0)
                    expect(item.description.trim().length).toBeGreaterThan(0)
                }
            }
        }
    })

    it('keeps DemoFeatureChecklist.vue, DEMO_PAGE_FEATURES.headless, and Headless.vue free of DataTable and @tabula component imports', () => {
        const checklistSource = readFileSync(
            resolve(process.cwd(), 'resources/js/components/DemoFeatureChecklist.vue'),
            'utf8',
        )
        expect(checklistSource).not.toContain('@tabula')

        const headlessSource = readFileSync(
            resolve(process.cwd(), 'resources/js/Pages/Demo/Headless.vue'),
            'utf8',
        )
        expect(headlessSource).toContain("from '@tabula/headless'")
        expect(headlessSource).not.toMatch(/from\s+['"]@tabula['"]/)
        expect(headlessSource).not.toContain('@tabula/components')
        expect(headlessSource).not.toContain('@tabula/cells')
        expect(headlessSource).not.toContain('DataTable')

        const serializedHeadlessFeatures = JSON.stringify(DEMO_PAGE_FEATURES.headless)
        expect(serializedHeadlessFeatures).not.toContain('DataTable')
        expect(serializedHeadlessFeatures).not.toContain('@tabula/components')
        expect(serializedHeadlessFeatures).not.toContain('@tabula/cells')
        expect(serializedHeadlessFeatures).not.toMatch(/from\s+['"]@tabula['"]/)
    })
})

describe('All 24 Demo pages render DemoFeatureChecklist', () => {
    beforeEach(() => {
        window.history.replaceState({}, '', '/demo/orders')
        resetPaginatedPagesShowcaseState()
    })

    afterEach(() => {
        vi.unstubAllGlobals()
    })

    function mountWithPlugins(component: Component, props: Record<string, unknown>) {
        const queryClient = createTestQueryClient()
        return mount(component, {
            props,
            global: {
                plugins: [
                    [VueQueryPlugin, { queryClient }],
                    [TabulaPlugin, { themes: DEMO_THEME_PRESETS }],
                ],
            },
        })
    }

    async function assertChecklistMountedAndExpandable(
        wrapper: ReturnType<typeof mount>,
        pageKey: DemoPageKey,
        tableSelector: string,
    ): Promise<void> {
        await flushPromises()

        const checklist = wrapper.get('[data-testid="demo-feature-checklist"]')
        const toggle = checklist.get('[data-testid="demo-feature-checklist-toggle"]')
        expect(toggle.attributes('aria-expanded')).toBe('false')
        expect(checklist.get('[data-testid="demo-feature-checklist-count"]').text()).toBe(
            expectedFeatureCountLabel(pageKey),
        )
        expect(checklist.find('[data-testid="demo-feature-checklist-panel"]').exists()).toBe(false)

        const tableEl = wrapper.get(tableSelector)
        expect(
            Boolean(
                checklist.element.compareDocumentPosition(tableEl.element) &
                    Node.DOCUMENT_POSITION_FOLLOWING,
            ),
        ).toBe(true)

        await toggle.trigger('click')
        expect(toggle.attributes('aria-expanded')).toBe('true')
        const panel = checklist.get('[data-testid="demo-feature-checklist-panel"]')
        expect(panel.text()).toContain(DEMO_PAGE_FEATURES[pageKey][0]!.category)
        expect(panel.text()).toContain(DEMO_PAGE_FEATURES[pageKey][0]!.items[0]!.name)

        wrapper.unmount()
    }

    it('renders retracted checklist on Orders.vue', async () => {
        const wrapper = mountWithPlugins(OrdersPage, {
            ordersTable: makeSmokePayload<DemoOrderCells>('orders', 'ordersTable', '/demo/orders'),
            showcase: {
                pagination_mode: 'offset',
                count_strategy: 'exact',
                transport_mode: 'fetch',
                url_history_mode: 'replace',
            },
            transport: createMockTransport<TableRow<DemoOrderCells>>(),
        })
        await assertChecklistMountedAndExpandable(wrapper, 'orders', '[data-tabula-table="orders"]')
    })

    it('renders retracted checklist on Components.vue', async () => {
        type Cells = TabulaCellRecord<ComponentsCatalogTableCells>
        const wrapper = mountWithPlugins(ComponentsPage, {
            componentsCatalogTable: makeSmokePayload<Cells>(
                'components_catalog',
                'componentsCatalogTable',
                '/demo/components',
            ),
            recentRevealLogs: [],
            transport: createMockTransport<TableRow<Cells>>(),
        })
        await assertChecklistMountedAndExpandable(
            wrapper,
            'components',
            '[data-tabula-table="components_catalog"]',
        )
    })

    it('renders retracted checklist on Actions.vue', async () => {
        type Cells = TabulaCellRecord<ActionsShowcaseTableCells>
        const wrapper = mountWithPlugins(ActionsPage, {
            actionsTable: makeSmokePayload<Cells>(
                'actions_showcase',
                'actionsTable',
                '/demo/actions',
            ),
            transport: createMockTransport<TableRow<Cells>>(),
        })
        await assertChecklistMountedAndExpandable(
            wrapper,
            'actions',
            '[data-tabula-table="actions_showcase"]',
        )
    })

    it('renders retracted checklist on ViewsAndIo.vue', async () => {
        type OrdersCells = TabulaCellRecord<ViewsAndIoOrdersTableCells>
        type CustomersCells = TabulaCellRecord<CustomersDashboardTableCells>
        type InvoicesCells = TabulaCellRecord<InvoicesDashboardTableCells>
        const wrapper = mountWithPlugins(ViewsAndIoPage, {
            viewsOrdersTable: makeSmokePayload<OrdersCells>(
                'views_and_io_orders',
                'viewsOrdersTable',
                '/demo/views-and-io',
            ),
            customersTable: makeSmokePayload<CustomersCells>(
                'customers',
                'customersTable',
                '/demo/views-and-io/customers',
            ),
            invoicesTable: makeSmokePayload<InvoicesCells>(
                'invoices',
                'invoicesTable',
                '/demo/views-and-io/invoices',
            ),
            filterLayout: 'toolbar',
            transport: createMockTransport<TableRow<OrdersCells>>(),
        })
        await assertChecklistMountedAndExpandable(
            wrapper,
            'viewsAndIo',
            '[data-tabula-table="views_and_io_orders"]',
        )
    })

    it('renders retracted checklist on DetailsAndQuerying.vue', async () => {
        type Cells = TabulaCellRecord<DetailsAndQueryingTableCells>
        const teams: DemoTeamSummary[] = [
            { id: 1, name: 'Core Platform', slug: 'core-platform', region: 'NA' },
        ]
        const wrapper = mountWithPlugins(DetailsAndQueryingPage, {
            detailsTable: makeSmokePayload<Cells>(
                'details_and_querying',
                'detailsTable',
                '/demo/details-and-querying',
            ),
            presentation: 'inline',
            teams,
            transport: createMockTransport<TableRow<Cells>>(),
        })
        await assertChecklistMountedAndExpandable(
            wrapper,
            'detailsAndQuerying',
            '[data-tabula-table="details_and_querying"]',
        )
    })

    it('renders retracted checklist on ViewModes.vue', async () => {
        type MainCells = TabulaCellRecord<ViewModesShowcaseTableCells>
        type ColCells = TabulaCellRecord<ProductsCollectionTableCells>
        type QbCells = TabulaCellRecord<ProductsQueryBuilderTableCells>
        const wrapper = mountWithPlugins(ViewModesPage, {
            viewModesTable: makeSmokePayload<MainCells>(
                'view_modes',
                'viewModesTable',
                '/demo/view-modes',
            ),
            collectionProductsTable: makeSmokePayload<ColCells>(
                'products_collection',
                'collectionProductsTable',
                '/demo/view-modes/products-collection',
            ),
            queryBuilderProductsTable: makeSmokePayload<QbCells>(
                'products_query_builder',
                'queryBuilderProductsTable',
                '/demo/view-modes/products-query-builder',
            ),
            transport: createMockTransport<TableRow<MainCells>>(),
        })
        await assertChecklistMountedAndExpandable(
            wrapper,
            'viewModes',
            '[data-tabula-table="view_modes"]',
        )
    })

    it('renders retracted checklist on Extensions.vue', async () => {
        type Cells = TabulaCellRecord<ExtensionsShowcaseTableCells>
        const wrapper = mountWithPlugins(ExtensionsPage, {
            extensionsTable: makeSmokePayload<Cells>(
                'extensions',
                'extensionsTable',
                '/demo/extensions',
            ),
            embedUrl: 'https://example.test/embed/demo-token',
            scheduledExportsPreview: [],
            transport: createMockTransport<TableRow<Cells>>(),
        })
        await assertChecklistMountedAndExpandable(
            wrapper,
            'extensions',
            '[data-tabula-table="extensions"]',
        )
    })

    it('renders retracted checklist on Headless.vue', async () => {
        const wrapper = mount(HeadlessPage, {
            props: {
                headlessOrdersTable: makeSmokePayload<HeadlessOrderCells>(
                    'headless_orders',
                    'headlessOrdersTable',
                    '/demo/headless',
                ),
                transport: createMockTransport<TableRow<HeadlessOrderCells>>(),
            },
        })
        await assertChecklistMountedAndExpandable(wrapper, 'headless', 'table')
    })

    it('renders retracted checklist on Prefill.vue', async () => {
        type Cells = TabulaCellRecord<PrefillShowcaseTableCells>
        const wrapper = mountWithPlugins(PrefillPage, {
            prefillTable: makeSmokePayload<Cells>(
                'prefill_showcase',
                'prefillTable',
                '/demo/prefill',
            ),
            preset: 'all',
            transport: createMockTransport<TableRow<Cells>>(),
        })
        await assertChecklistMountedAndExpandable(
            wrapper,
            'prefill',
            '[data-tabula-table="prefill_showcase"]',
        )
    })

    it('renders retracted checklist on Extending.vue', async () => {
        type Cells = TabulaCellRecord<ExtendingShowcaseTableCells>
        const wrapper = mountWithPlugins(ExtendingPage, {
            extendingTable: makeSmokePayload<Cells>(
                'extending_showcase',
                'extendingTable',
                '/demo/extending',
            ),
            transport: createMockTransport<TableRow<Cells>>(),
        })
        await assertChecklistMountedAndExpandable(
            wrapper,
            'extending',
            '[data-tabula-table="extending_showcase"]',
        )
    })

    it('renders retracted checklist on PaginatedPages.vue', async () => {
        type Cells = TabulaCellRecord<PaginatedPagesOrdersTableCells>
        window.history.replaceState({}, '', '/demo/paginated-pages')
        const wrapper = mountWithPlugins(PaginatedPagesPage, {
            paginatedPagesTable: makeSmokePayload<Cells>(
                'paginated_pages_orders',
                'paginatedPagesTable',
                '/demo/paginated-pages',
            ),
            showcaseMode: {
                url_history_mode: 'push',
                transport: 'inertia',
            },
            pageNumber: 1,
            transport: createMockTransport<TableRow<Cells>>(),
        })
        await assertChecklistMountedAndExpandable(
            wrapper,
            'paginatedPages',
            '[data-tabula-table="paginated_pages_orders"]',
        )
    })

    it('renders retracted checklist on TeamOrders.vue', async () => {
        type Cells = TabulaCellRecord<TeamScopedOrdersTableCells>
        const activeTeam: DemoTeamSummary = {
            id: 1,
            name: 'North America Ops',
            slug: 'north-america',
            region: 'NA',
        }
        const wrapper = mountWithPlugins(TeamOrdersPage, {
            teamOrdersTable: makeSmokePayload<Cells>(
                'team_scoped_orders',
                'teamOrdersTable',
                '/demo/teams/north-america/orders',
            ),
            team: activeTeam,
            allTeams: [activeTeam],
            transport: createMockTransport<TableRow<Cells>>(),
        })
        await assertChecklistMountedAndExpandable(
            wrapper,
            'teamOrders',
            '[data-tabula-table="team_scoped_orders"]',
        )
    })

    it('renders retracted checklist on Relationships.vue', async () => {
        type OrdersCells = TabulaCellRecord<RelationshipsOrdersTableCells>
        type NotesCells = TabulaCellRecord<RelationshipsNotesTableCells>
        type LabelsCells = TabulaCellRecord<RelationshipsLabelsTableCells>
        type NestedCells = TabulaCellRecord<RelationshipsNestedProductsTableCells>
        const wrapper = mountWithPlugins(RelationshipsPage, {
            relationshipsOrdersTable: makeSmokePayload<OrdersCells>(
                'relationships_orders',
                'relationshipsOrdersTable',
                '/demo/relationships',
            ),
            notesTable: makeSmokePayload<NotesCells>(
                'relationships_notes',
                'relationshipsNotesTable',
                '/demo/relationships/notes',
            ),
            labelsTable: makeSmokePayload<LabelsCells>(
                'relationships_labels',
                'relationshipsLabelsTable',
                '/demo/relationships/labels',
            ),
            nestedProductsTable: makeSmokePayload<NestedCells>(
                'relationships_nested_products',
                'relationshipsNestedProductsTable',
                '/demo/relationships/nested-products',
            ),
            transport: createMockTransport<TableRow<OrdersCells>>(),
        })
        await assertChecklistMountedAndExpandable(
            wrapper,
            'relationships',
            '[data-tabula-table="relationships_orders"]',
        )
    })

    it('renders retracted checklist on Enterprise.vue', async () => {
        type PolicyCells = TabulaCellRecord<PolicyOrdersTableCells>
        type AutoCells = TabulaCellRecord<AutoColumnsOrdersTableCells>
        const wrapper = mountWithPlugins(EnterprisePage, {
            policyTable: makeSmokePayload<PolicyCells>(
                'policy_orders',
                'policyTable',
                '/demo/enterprise',
            ),
            autoColumnsTable: makeSmokePayload<AutoCells>(
                'auto_columns_orders',
                'autoColumnsTable',
                '/demo/enterprise/auto-columns',
            ),
            transport: createMockTransport<TableRow<PolicyCells>>(),
            autoColumnsTransport: createMockTransport<TableRow<AutoCells>>(),
        })
        await assertChecklistMountedAndExpandable(
            wrapper,
            'enterprise',
            '[data-tabula-table="policy_orders"]',
        )
    })

    it('renders retracted checklist on Theming.vue', async () => {
        type Cells = TabulaCellRecord<ThemingShowcaseTableCells>
        const wrapper = mountWithPlugins(ThemingPage, {
            themingTable: makeSmokePayload<Cells>(
                'theming_showcase',
                'themingTable',
                '/demo/theming/table',
            ),
            composedTable: {
                ...makeSmokePayload<Cells>(
                    'theming_showcase',
                    'composedTable',
                    '/demo/theming/table',
                ),
                schema: {
                    ...makeSmokePayload<Cells>(
                        'theming_showcase',
                        'composedTable',
                        '/demo/theming/table',
                    ).schema,
                    url_param_prefix: 'composed',
                },
            },
            transport: createMockTransport<TableRow<Cells>>(),
            composedTransport: createMockTransport<TableRow<Cells>>(),
        })
        await assertChecklistMountedAndExpandable(
            wrapper,
            'theming',
            '[data-tabula-table="theming_showcase"]',
        )
    })

    it('renders retracted checklist on StressTest.vue', async () => {
        type Cells = TabulaCellRecord<StressShipmentsTableCells>
        const datasetStats: DemoStressDatasetStats = {
            ready: true,
            seeded: true,
            connection: 'stress',
            total_rows: 1018,
            shipments_total: 120,
            shipments_active: 118,
            shipments_trashed: 2,
            legs: 240,
            tag_assignments: 180,
            customs_declarations: 42,
            audit_notes: 30,
            organizations: 250,
            warehouses: 80,
            carriers: 40,
            regions: 12,
            tag_definitions: 24,
            db_size_bytes: null,
        }
        const stressConfig: DemoStressConfigState = {
            pagination_mode: 'cursor',
            count_strategy: 'capped',
            allowed_pagination_modes: ['cursor', 'simple', 'offset'],
            allowed_count_strategies: ['capped', 'estimated', 'cached', 'exact'],
        }
        const wrapper = mountWithPlugins(StressTestPage, {
            stressTable: makeSmokePayload<Cells>(
                'stress_shipments',
                'stressTable',
                '/demo/stress-test/shipments',
            ),
            datasetStats,
            stressConfig,
            seedCommand: 'php artisan demo:seed-stress --rows=1050000',
            transport: createMockTransport<TableRow<Cells>>(),
        })
        await assertChecklistMountedAndExpandable(
            wrapper,
            'stressTest',
            '[data-tabula-table="stress_shipments"]',
        )
    })

    it('renders retracted checklist on InfiniteScroll.vue', async () => {
        type Cells = TabulaCellRecord<InfiniteScrollOrdersTableCells>
        const wrapper = mountWithPlugins(InfiniteScrollPage, {
            infiniteTable: makeSmokePayload<Cells>(
                'infinite_scroll_orders',
                'infiniteTable',
                '/demo/infinite-scroll/orders',
            ),
            transport: createMockTransport<TableRow<Cells>>(),
        })
        await assertChecklistMountedAndExpandable(
            wrapper,
            'infiniteScroll',
            '[data-tabula-table="infinite_scroll_orders"]',
        )
    })

    it('renders retracted checklist on Unpaginated.vue', async () => {
        type Cells = TabulaCellRecord<UnpaginatedOrdersTableCells>
        const wrapper = mountWithPlugins(UnpaginatedPage, {
            unpaginatedTable: makeSmokePayload<Cells>(
                'unpaginated_orders',
                'unpaginatedTable',
                '/demo/unpaginated/orders',
            ),
            activeSlice: 500,
            totalOrdersCount: 0,
            transport: createMockTransport<TableRow<Cells>>(),
        })
        await assertChecklistMountedAndExpandable(
            wrapper,
            'unpaginated',
            '[data-tabula-table="unpaginated_orders"]',
        )
    })

    it('renders retracted checklist on AiAssistant.vue', async () => {
        type Cells = TabulaCellRecord<AiAssistantShowcaseTableCells>
        const wrapper = mountWithPlugins(AiAssistantPage, {
            aiAssistantTable: makeSmokePayload<Cells>(
                'ai_assistant_showcase',
                'aiAssistantTable',
                '/demo/ai-assistant',
            ),
            transport: createMockTransport<TableRow<Cells>>(),
        })
        await assertChecklistMountedAndExpandable(
            wrapper,
            'aiAssistant',
            '[data-tabula-table="ai_assistant_showcase"]',
        )
    })

    it('renders retracted checklist on Governance.vue', async () => {
        type OrdersCells = TabulaCellRecord<GovernanceOrdersTableCells>
        type ApprovalsCells = TabulaCellRecord<GovernanceApprovalsTableCells>
        const wrapper = mountWithPlugins(GovernancePage, {
            governanceOrdersTable: makeSmokePayload<OrdersCells>(
                'governance_orders',
                'governanceOrdersTable',
                '/demo/governance',
            ),
            governanceApprovalsTable: makeSmokePayload<ApprovalsCells>(
                'governance_approvals',
                'governanceApprovalsTable',
                '/demo/governance/approvals',
            ),
            governanceTelemetry: {
                export_audits: [],
                export_approvals: [],
                approval_requests: [],
                quota_events_count: 0,
            },
            transport: createMockTransport<TableRow<OrdersCells>>(),
        })
        await assertChecklistMountedAndExpandable(
            wrapper,
            'governance',
            '[data-tabula-table="governance_orders"]',
        )
    })

    it('renders retracted checklist on AutomationAndSchema.vue', async () => {
        type Cells = TabulaCellRecord<AutomationAndSchemaOrdersTableCells>
        const wrapper = mountWithPlugins(AutomationAndSchemaPage, {
            automationAndSchemaTable: makeSmokePayload<Cells>(
                'automation_schema_orders',
                'automationAndSchemaTable',
                '/demo/automation-and-schema',
            ),
            schemaSummary: {
                custom_fields: [],
                formula_columns: [],
                scheduled_exports_count: 0,
                alerts_count: 0,
                recent_alert_runs: [],
            },
            transport: createMockTransport<TableRow<Cells>>(),
        })
        await assertChecklistMountedAndExpandable(
            wrapper,
            'automationAndSchema',
            '[data-tabula-table="automation_schema_orders"]',
        )
    })

    it('renders retracted checklist on Planning.vue', async () => {
        type Cells = TabulaCellRecord<PlanningWbsTableCells>
        const wrapper = mountWithPlugins(PlanningPage, {
            planningWbsTable: makeSmokePayload<Cells>(
                'planning_wbs',
                'planningWbsTable',
                '/demo/planning',
            ),
            transport: createMockTransport<TableRow<Cells>>(),
        })
        await assertChecklistMountedAndExpandable(
            wrapper,
            'planning',
            '[data-tabula-table="planning_wbs"]',
        )
    })

    it('renders retracted checklist on AuditAndCollaboration.vue', async () => {
        type Cells = TabulaCellRecord<AuditAndCollaborationOrdersTableCells>
        const wrapper = mountWithPlugins(AuditAndCollaborationPage, {
            auditCollaborationTable: makeSmokePayload<Cells>(
                'audit_collab_orders',
                'auditCollaborationTable',
                '/demo/audit-and-collaboration',
            ),
            transport: createMockTransport<TableRow<Cells>>(),
        })
        await assertChecklistMountedAndExpandable(
            wrapper,
            'auditAndCollaboration',
            '[data-tabula-table="audit_collab_orders"]',
        )
    })

    it('renders retracted checklist on AnalyticsAndIngestion.vue', async () => {
        type Cells = TabulaCellRecord<AnalyticsAndIngestionOrdersTableCells>
        const wrapper = mountWithPlugins(AnalyticsAndIngestionPage, {
            analyticsIngestionTable: makeSmokePayload<Cells>(
                'analytics_ingestion_orders',
                'analyticsIngestionTable',
                '/demo/analytics-and-ingestion',
            ),
            transport: createMockTransport<TableRow<Cells>>(),
        })
        await assertChecklistMountedAndExpandable(
            wrapper,
            'analyticsAndIngestion',
            '[data-tabula-table="analytics_ingestion_orders"]',
        )
    })
})

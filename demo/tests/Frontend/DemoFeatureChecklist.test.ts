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
import AiObservabilityPage from '@/Pages/Demo/AiObservability.vue'
import AnalyticsPage from '@/Pages/Demo/Analytics.vue'
import ApprovalsPage from '@/Pages/Demo/Approvals.vue'
import AuditPage from '@/Pages/Demo/Audit.vue'
import AutomationPage from '@/Pages/Demo/Automation.vue'
import BatchEditingPage from '@/Pages/Demo/BatchEditing.vue'
import BulkWorkflowsPage from '@/Pages/Demo/BulkWorkflows.vue'
import CliReferencePage from '@/Pages/Demo/CliReference.vue'
import CollaborationPage from '@/Pages/Demo/Collaboration.vue'
import ComponentsPage from '@/Pages/Demo/Components.vue'
import DataSourcesPage from '@/Pages/Demo/DataSources.vue'
import DetailsPage from '@/Pages/Demo/Details.vue'
import DynamicSchemaPage from '@/Pages/Demo/DynamicSchema.vue'
import EjectingPage from '@/Pages/Demo/Ejecting.vue'
import ExtendingPage from '@/Pages/Demo/Extending.vue'
import ExtensionsPage from '@/Pages/Demo/Extensions.vue'
import GovernancePage from '@/Pages/Demo/Governance.vue'
import HeadlessPage from '@/Pages/Demo/Headless.vue'
import ImportExportPage from '@/Pages/Demo/ImportExport.vue'
import InfiniteScrollPage from '@/Pages/Demo/InfiniteScroll.vue'
import InlineEditingPage from '@/Pages/Demo/InlineEditing.vue'
import LinkedTablesPage from '@/Pages/Demo/LinkedTables.vue'
import OrdersPage from '@/Pages/Demo/Orders.vue'
import PaginatedPagesPage, {
    resetPaginatedPagesShowcaseState,
} from '@/Pages/Demo/PaginatedPages.vue'
import PlanningPage from '@/Pages/Demo/Planning.vue'
import PluginCustomizationPage from '@/Pages/Demo/PluginCustomization.vue'
import PrefillPage from '@/Pages/Demo/Prefill.vue'
import PublicEmbedPage from '@/Pages/Demo/PublicEmbed.vue'
import QueryingPage from '@/Pages/Demo/Querying.vue'
import RealtimeAndHooksPage from '@/Pages/Demo/RealtimeAndHooks.vue'
import RelationshipsPage from '@/Pages/Demo/Relationships.vue'
import SavedViewsPage from '@/Pages/Demo/SavedViews.vue'
import ScaleChaosLabPage from '@/Pages/Demo/Scale/ChaosLab.vue'
import ScaleVirtualizedPage from '@/Pages/Demo/Scale/Virtualized.vue'
import ScaleWideMatrixPage from '@/Pages/Demo/Scale/WideMatrix.vue'
import ScheduledExportsPage from '@/Pages/Demo/ScheduledExports.vue'
import SecurityPage from '@/Pages/Demo/Security.vue'
import StressTestPage from '@/Pages/Demo/StressTest.vue'
import TeamOrdersPage from '@/Pages/Demo/TeamOrders.vue'
import ThemingPage from '@/Pages/Demo/Theming.vue'
import UnpaginatedPage from '@/Pages/Demo/Unpaginated.vue'
import ViewModesPage from '@/Pages/Demo/ViewModes.vue'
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
    AutomationOrdersTableCells,
    BatchEditingOrdersTableCells,
    BulkWorkflowsShowcaseTableCells,
    CollaborationOrdersTableCells,
    ComponentsCatalogTableCells,
    CustomersDashboardTableCells,
    DetailsAndQueryingTableCells,
    DynamicSchemaOrdersTableCells,
    ExtendingShowcaseTableCells,
    ExtensionsShowcaseTableCells,
    GovernanceApprovalsTableCells,
    GovernanceOrdersTableCells,
    ImportExportOrdersTableCells,
    InfiniteScrollOrdersTableCells,
    InlineEditingCatalogTableCells,
    InvoicesDashboardTableCells,
    PaginatedPagesOrdersTableCells,
    PlanningWbsTableCells,
    PolicyOrdersTableCells,
    PrefillShowcaseTableCells,
    ProductsCollectionTableCells,
    ProductsQueryBuilderTableCells,
    QueryingShowcaseTableCells,
    RelationshipsLabelsTableCells,
    RelationshipsNestedProductsTableCells,
    RelationshipsNotesTableCells,
    RelationshipsOrdersTableCells,
    RelationshipsXlsxModesTableCells,
    StressShipmentsTableCells,
    StressVirtualizedShipmentsTableCells,
    StressWideMatrixTableCells,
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
    'infiniteScroll',
    'paginatedPages',
    'unpaginated',
    'details',
    'teamOrders',
    'querying',
    'dataSources',
    'prefill',
    'headless',
    'components',
    'inlineEditing',
    'actions',
    'bulkWorkflows',
    'viewModes',
    'batchEditing',
    'savedViews',
    'linkedTables',
    'planning',
    'relationships',
    'importExport',
    'theming',
    'pluginCustomization',
    'ejecting',
    'extending',
    'security',
    'realtimeAndHooks',
    'extensions',
    'publicEmbed',
    'scheduledExports',
    'cliReference',
    'governance',
    'approvals',
    'audit',
    'collaboration',
    'automation',
    'dynamicSchema',
    'analytics',
    'aiAssistant',
    'aiObservability',
    'stressTest',
    'scaleWideMatrix',
    'scaleChaosLab',
    'scaleVirtualized',
]

const SAMPLE_STRESS_STATS: DemoStressDatasetStats = {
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
    it('defines non-empty verified feature groups for all 44 demo pages', () => {
        expect(Object.keys(DEMO_PAGE_FEATURES).sort()).toEqual([...ALL_DEMO_PAGE_KEYS].sort())

        for (const key of ALL_DEMO_PAGE_KEYS) {
            const groups = DEMO_PAGE_FEATURES[key]
            expect(groups.length, `${key} should have at least 1 group`).toBeGreaterThanOrEqual(1)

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

describe('All 44 Demo pages render DemoFeatureChecklist', () => {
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
            transport: createMockTransport<TableRow<Cells>>(),
        })
        await assertChecklistMountedAndExpandable(
            wrapper,
            'components',
            '[data-tabula-table="components_catalog"]',
        )
    })

    it('renders retracted checklist on InlineEditing.vue', async () => {
        type Cells = TabulaCellRecord<InlineEditingCatalogTableCells>
        const wrapper = mountWithPlugins(InlineEditingPage, {
            inlineEditingTable: makeSmokePayload<Cells>(
                'inline_editing_catalog',
                'inlineEditingTable',
                '/demo/inline-editing',
            ),
            recentRevealLogs: [],
            transport: createMockTransport<TableRow<Cells>>(),
        })
        await assertChecklistMountedAndExpandable(
            wrapper,
            'inlineEditing',
            '[data-tabula-table="inline_editing_catalog"]',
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

    it('renders retracted checklist on BulkWorkflows.vue', async () => {
        type Cells = TabulaCellRecord<BulkWorkflowsShowcaseTableCells>
        const wrapper = mountWithPlugins(BulkWorkflowsPage, {
            bulkWorkflowsTable: makeSmokePayload<Cells>(
                'bulk_workflows_showcase',
                'bulkWorkflowsTable',
                '/demo/bulk-workflows',
            ),
            transport: createMockTransport<TableRow<Cells>>(),
        })
        await assertChecklistMountedAndExpandable(
            wrapper,
            'bulkWorkflows',
            '[data-tabula-table="bulk_workflows_showcase"]',
        )
    })

    it('renders retracted checklist on SavedViews.vue', async () => {
        type OrdersCells = TabulaCellRecord<ViewsAndIoOrdersTableCells>
        const wrapper = mountWithPlugins(SavedViewsPage, {
            viewsOrdersTable: makeSmokePayload<OrdersCells>(
                'views_and_io_orders',
                'viewsOrdersTable',
                '/demo/saved-views',
            ),
            transport: createMockTransport<TableRow<OrdersCells>>(),
        })
        await assertChecklistMountedAndExpandable(
            wrapper,
            'savedViews',
            '[data-tabula-table="views_and_io_orders"]',
        )
    })

    it('renders retracted checklist on LinkedTables.vue', async () => {
        type CustomersCells = TabulaCellRecord<CustomersDashboardTableCells>
        type InvoicesCells = TabulaCellRecord<InvoicesDashboardTableCells>
        const wrapper = mountWithPlugins(LinkedTablesPage, {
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
            customersTransport: createMockTransport<TableRow<CustomersCells>>(),
            invoicesTransport: createMockTransport<TableRow<InvoicesCells>>(),
        })
        await assertChecklistMountedAndExpandable(
            wrapper,
            'linkedTables',
            '[data-tabula-table="customers"]',
        )
    })

    it('renders retracted checklist on Details.vue', async () => {
        type Cells = TabulaCellRecord<DetailsAndQueryingTableCells>
        const teams: DemoTeamSummary[] = [
            { id: 1, name: 'Core Platform', slug: 'core-platform', region: 'NA' },
        ]
        const wrapper = mountWithPlugins(DetailsPage, {
            detailsTable: makeSmokePayload<Cells>(
                'details_and_querying',
                'detailsTable',
                '/demo/details',
            ),
            presentation: 'inline',
            expandMode: 'lazy',
            teams,
            transport: createMockTransport<TableRow<Cells>>(),
        })
        await assertChecklistMountedAndExpandable(
            wrapper,
            'details',
            '[data-tabula-table="details_and_querying"]',
        )
    })

    it('renders retracted checklist on Querying.vue', async () => {
        type Cells = TabulaCellRecord<QueryingShowcaseTableCells>
        const wrapper = mountWithPlugins(QueryingPage, {
            queryingTable: makeSmokePayload<Cells>(
                'querying_showcase',
                'queryingTable',
                '/demo/querying',
            ),
            groupedDefault: false,
            transport: createMockTransport<TableRow<Cells>>(),
        })
        await assertChecklistMountedAndExpandable(
            wrapper,
            'querying',
            '[data-tabula-table="querying_showcase"]',
        )
    })

    it('renders retracted checklist on DataSources.vue', async () => {
        type ColCells = TabulaCellRecord<ProductsCollectionTableCells>
        type QbCells = TabulaCellRecord<ProductsQueryBuilderTableCells>
        const wrapper = mountWithPlugins(DataSourcesPage, {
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
            transport: createMockTransport<TableRow<ColCells>>(),
            queryBuilderTransport: createMockTransport<TableRow<QbCells>>(),
        })
        await assertChecklistMountedAndExpandable(
            wrapper,
            'dataSources',
            '[data-tabula-table="products_collection"]',
        )
    })

    it('renders retracted checklist on ViewModes.vue', async () => {
        type MainCells = TabulaCellRecord<ViewModesShowcaseTableCells>
        const wrapper = mountWithPlugins(ViewModesPage, {
            viewModesTable: makeSmokePayload<MainCells>(
                'view_modes',
                'viewModesTable',
                '/demo/view-modes',
            ),
            transport: createMockTransport<TableRow<MainCells>>(),
        })
        await assertChecklistMountedAndExpandable(
            wrapper,
            'viewModes',
            '[data-tabula-table="view_modes"]',
        )
    })

    it('renders retracted checklist on BatchEditing.vue', async () => {
        type Cells = TabulaCellRecord<BatchEditingOrdersTableCells>
        const wrapper = mountWithPlugins(BatchEditingPage, {
            batchEditingTable: makeSmokePayload<Cells>(
                'batch_editing_orders',
                'batchEditingTable',
                '/demo/batch-editing',
            ),
            transport: createMockTransport<TableRow<Cells>>(),
        })
        await assertChecklistMountedAndExpandable(
            wrapper,
            'batchEditing',
            '[data-tabula-table="batch_editing_orders"]',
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
            transport: createMockTransport<TableRow<Cells>>(),
        })
        await assertChecklistMountedAndExpandable(
            wrapper,
            'extensions',
            '[data-tabula-table="extensions"]',
        )
    })

    it('renders retracted checklist on PublicEmbed.vue and ScheduledExports.vue', async () => {
        const embedWrapper = mountWithPlugins(PublicEmbedPage, {
            embedUrl: 'https://example.test/embed/demo-token',
        })
        await assertChecklistMountedAndExpandable(embedWrapper, 'publicEmbed', 'iframe')

        const scheduleWrapper = mountWithPlugins(ScheduledExportsPage, {
            scheduledExportsPreview: [],
        })
        await assertChecklistMountedAndExpandable(scheduleWrapper, 'scheduledExports', 'table')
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

    it('renders retracted checklist on ImportExport.vue', async () => {
        type OrdersCells = TabulaCellRecord<ImportExportOrdersTableCells>
        type XlsxCells = TabulaCellRecord<RelationshipsXlsxModesTableCells>
        const wrapper = mountWithPlugins(ImportExportPage, {
            importExportTable: makeSmokePayload<OrdersCells>(
                'import_export_orders',
                'importExportTable',
                '/demo/import-export',
            ),
            relationshipsXlsxModesTable: makeSmokePayload<XlsxCells>(
                'relationships_xlsx_modes',
                'relationshipsXlsxModesTable',
                '/demo/relationships/xlsx-modes',
            ),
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
            transport: createMockTransport<TableRow<OrdersCells>>(),
            xlsxModesTransport: createMockTransport<TableRow<XlsxCells>>(),
        })
        await assertChecklistMountedAndExpandable(
            wrapper,
            'importExport',
            '[data-tabula-table="import_export_orders"]',
        )
    })

    it('renders retracted checklist on Security.vue, RealtimeAndHooks.vue, and CliReference.vue', async () => {
        type PolicyCells = TabulaCellRecord<PolicyOrdersTableCells>
        const securityWrapper = mountWithPlugins(SecurityPage, {
            policyTable: makeSmokePayload<PolicyCells>(
                'policy_orders',
                'policyTable',
                '/demo/security',
            ),
            encoderMode: 'encrypted',
            transport: createMockTransport<TableRow<PolicyCells>>(),
        })
        await assertChecklistMountedAndExpandable(
            securityWrapper,
            'security',
            '[data-tabula-table="policy_orders"]',
        )

        type AutoCells = TabulaCellRecord<AutoColumnsOrdersTableCells>
        const realtimeWrapper = mountWithPlugins(RealtimeAndHooksPage, {
            autoColumnsTable: makeSmokePayload<AutoCells>(
                'auto_columns_orders',
                'autoColumnsTable',
                '/demo/enterprise/auto-columns',
            ),
            autoColumnsTransport: createMockTransport<TableRow<AutoCells>>(),
        })
        await assertChecklistMountedAndExpandable(
            realtimeWrapper,
            'realtimeAndHooks',
            '[data-tabula-table="auto_columns_orders"]',
        )

        const cliWrapper = mountWithPlugins(CliReferencePage, {
            cliCommands: [],
            generatorExamples: [],
        })
        await assertChecklistMountedAndExpandable(
            cliWrapper,
            'cliReference',
            '[data-testid="cli-commands-panel"]',
        )
    })

    it('renders retracted checklist on Theming.vue, PluginCustomization.vue, and Ejecting.vue', async () => {
        type Cells = TabulaCellRecord<ThemingShowcaseTableCells>
        const themingWrapper = mountWithPlugins(ThemingPage, {
            themingTable: makeSmokePayload<Cells>(
                'theming_showcase',
                'themingTable',
                '/demo/theming/table',
            ),
            filterLayout: 'toolbar',
            transport: createMockTransport<TableRow<Cells>>(),
        })
        await assertChecklistMountedAndExpandable(
            themingWrapper,
            'theming',
            '[data-tabula-table="theming_showcase"]',
        )

        const pluginWrapper = mountWithPlugins(PluginCustomizationPage, {
            themingTable: makeSmokePayload<Cells>(
                'theming_showcase',
                'themingTable',
                '/demo/theming/table',
            ),
            transport: createMockTransport<TableRow<Cells>>(),
        })
        await assertChecklistMountedAndExpandable(
            pluginWrapper,
            'pluginCustomization',
            '[data-testid="plugin-preview-container"]',
        )

        const ejectingWrapper = mountWithPlugins(EjectingPage, {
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
            ejectionReference: {
                publishCommand: 'php artisan vendor:publish --tag=tabula-components',
                diffCommand: 'php artisan tabula:diff-components --stat',
                diffComponentExample: 'php artisan tabula:diff-components DataTable',
                defaultEjectedDir: 'resources/js/vendor/tabula/components',
                packageComponentsAlias: '@tabula/components',
                viteConfigSnippet: 'tabula()',
                steps: [],
            },
            composedTransport: createMockTransport<TableRow<Cells>>(),
        })
        await assertChecklistMountedAndExpandable(
            ejectingWrapper,
            'ejecting',
            '[data-tabula-table="theming_composed"]',
        )
    })

    it('renders retracted checklist on StressTest.vue and Scale/* split pages', async () => {
        type Cells = TabulaCellRecord<StressShipmentsTableCells>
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
            datasetStats: SAMPLE_STRESS_STATS,
            stressConfig,
            seedCommand: 'php artisan demo:seed-stress --rows=1050000',
            transport: createMockTransport<TableRow<Cells>>(),
        })
        await assertChecklistMountedAndExpandable(
            wrapper,
            'stressTest',
            '[data-tabula-table="stress_shipments"]',
        )

        type WideCells = TabulaCellRecord<StressWideMatrixTableCells>
        const wideWrapper = mountWithPlugins(ScaleWideMatrixPage, {
            wideMatrixTable: makeSmokePayload<WideCells>(
                'stress_wide_matrix',
                'wideMatrixTable',
                '/demo/stress-test/wide-matrix',
            ),
            datasetStats: SAMPLE_STRESS_STATS,
            seedCommand: 'php artisan demo:seed-stress --rows=1050000',
            wideTransport: createMockTransport<TableRow<WideCells>>(),
        })
        await assertChecklistMountedAndExpandable(
            wideWrapper,
            'scaleWideMatrix',
            '[data-tabula-table="stress_wide_matrix"]',
        )

        const chaosWrapper = mountWithPlugins(ScaleChaosLabPage, {
            datasetStats: SAMPLE_STRESS_STATS,
            seedCommand: 'php artisan demo:seed-stress --rows=1050000',
        })
        await assertChecklistMountedAndExpandable(
            chaosWrapper,
            'scaleChaosLab',
            '[data-testid="stress-chaos-lab"]',
        )

        type VirtCells = TabulaCellRecord<StressVirtualizedShipmentsTableCells>
        const virtWrapper = mountWithPlugins(ScaleVirtualizedPage, {
            virtualizedTable: makeSmokePayload<VirtCells>(
                'stress_virtualized_shipments',
                'virtualizedTable',
                '/demo/stress-test/virtualized',
            ),
            datasetStats: SAMPLE_STRESS_STATS,
            activeSlice: 500,
            seedCommand: 'php artisan demo:seed-stress --rows=1050000',
            virtualizedTransport: createMockTransport<TableRow<VirtCells>>(),
        })
        await assertChecklistMountedAndExpandable(
            virtWrapper,
            'scaleVirtualized',
            '[data-tabula-table="stress_virtualized_shipments"]',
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
            totalOrdersCount: 0,
            transport: createMockTransport<TableRow<Cells>>(),
        })
        await assertChecklistMountedAndExpandable(
            wrapper,
            'unpaginated',
            '[data-tabula-table="unpaginated_orders"]',
        )
    })

    it('renders retracted checklist on AiAssistant.vue and AiObservability.vue', async () => {
        type Cells = TabulaCellRecord<AiAssistantShowcaseTableCells>
        const assistantWrapper = mountWithPlugins(AiAssistantPage, {
            aiAssistantTable: makeSmokePayload<Cells>(
                'ai_assistant_showcase',
                'aiAssistantTable',
                '/demo/ai-assistant',
            ),
            transport: createMockTransport<TableRow<Cells>>(),
        })
        await assertChecklistMountedAndExpandable(
            assistantWrapper,
            'aiAssistant',
            '[data-tabula-table="ai_assistant_showcase"]',
        )

        const obsWrapper = mountWithPlugins(AiObservabilityPage, {
            aiTokenUsageSummary: {
                enabled: true,
                tenant_scope: 'team:1',
                user_daily_limit: 50_000,
                user_daily_used: 1200,
                tenant_daily_limit: 250_000,
                tenant_daily_used: 4800,
                request_count: 14,
                warning_threshold_percent: 80,
            },
            aiObservabilitySummary: {
                telemetry_enabled: true,
                feedback_enabled: true,
                model_tiers: { fast: 'gemini-4-hydrogen-low' },
                eval_command: 'php artisan tabula:ai-eval',
                eval_dataset_path: 'tabula/ai-evals/golden.json',
                eval_cases_count: 18,
            },
            aiCapabilityConfig: {
                ai: null,
                capabilities: {},
            },
        })
        await assertChecklistMountedAndExpandable(
            obsWrapper,
            'aiObservability',
            '[data-testid="ai-token-budget-panel"]',
        )
    })

    it('renders retracted checklist on Governance.vue and Approvals.vue', async () => {
        type OrdersCells = TabulaCellRecord<GovernanceOrdersTableCells>
        const govWrapper = mountWithPlugins(GovernancePage, {
            governanceOrdersTable: makeSmokePayload<OrdersCells>(
                'governance_orders',
                'governanceOrdersTable',
                '/demo/governance',
            ),
            exportTelemetry: {
                export_audits: [],
                export_approvals: [],
                quota_events_count: 0,
            },
            transport: createMockTransport<TableRow<OrdersCells>>(),
        })
        await assertChecklistMountedAndExpandable(
            govWrapper,
            'governance',
            '[data-tabula-table="governance_orders"]',
        )

        type ApprovalsCells = TabulaCellRecord<GovernanceApprovalsTableCells>
        const approvalsWrapper = mountWithPlugins(ApprovalsPage, {
            governanceApprovalsTable: makeSmokePayload<ApprovalsCells>(
                'governance_approvals',
                'governanceApprovalsTable',
                '/demo/governance/approvals',
            ),
            approvalTelemetry: {
                approval_requests: [],
            },
            approvalsTransport: createMockTransport<TableRow<ApprovalsCells>>(),
        })
        await assertChecklistMountedAndExpandable(
            approvalsWrapper,
            'approvals',
            '[data-tabula-table="governance_approvals"]',
        )
    })

    it('renders retracted checklist on Automation.vue and DynamicSchema.vue', async () => {
        type AutoCells = TabulaCellRecord<AutomationOrdersTableCells>
        const automationWrapper = mountWithPlugins(AutomationPage, {
            automationTable: makeSmokePayload<AutoCells>(
                'automation_orders',
                'automationTable',
                '/demo/automation',
            ),
            automationSummary: {
                scheduled_exports_count: 0,
                alerts_count: 0,
                recent_alert_runs: [],
            },
            transport: createMockTransport<TableRow<AutoCells>>(),
        })
        await assertChecklistMountedAndExpandable(
            automationWrapper,
            'automation',
            '[data-tabula-table="automation_orders"]',
        )

        type DynCells = TabulaCellRecord<DynamicSchemaOrdersTableCells>
        const dynWrapper = mountWithPlugins(DynamicSchemaPage, {
            dynamicSchemaTable: makeSmokePayload<DynCells>(
                'dynamic_schema_orders',
                'dynamicSchemaTable',
                '/demo/dynamic-schema',
            ),
            dynamicSchemaSummary: {
                custom_fields: [],
                formula_columns: [],
            },
            transport: createMockTransport<TableRow<DynCells>>(),
        })
        await assertChecklistMountedAndExpandable(
            dynWrapper,
            'dynamicSchema',
            '[data-tabula-table="dynamic_schema_orders"]',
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

    it('renders retracted checklist on Audit.vue and Collaboration.vue', async () => {
        type AuditCells = TabulaCellRecord<AuditAndCollaborationOrdersTableCells>
        const auditWrapper = mountWithPlugins(AuditPage, {
            auditTable: makeSmokePayload<AuditCells>(
                'audit_orders',
                'auditTable',
                '/demo/audit',
            ),
            auditTelemetry: {
                change_history_count: 0,
                recent_change_history: [],
                frozen_snapshots: [],
                pii_reveal_audits: [],
            },
            transport: createMockTransport<TableRow<AuditCells>>(),
        })
        await assertChecklistMountedAndExpandable(
            auditWrapper,
            'audit',
            '[data-tabula-table="audit_orders"]',
        )

        type CollabCells = TabulaCellRecord<CollaborationOrdersTableCells>
        const collabWrapper = mountWithPlugins(CollaborationPage, {
            collaborationTable: makeSmokePayload<CollabCells>(
                'collaboration_orders',
                'collaborationTable',
                '/demo/collaboration',
            ),
            collaborationTelemetry: {
                comments_total: 0,
                comments_unresolved: 0,
                comment_mentions_count: 0,
            },
            transport: createMockTransport<TableRow<CollabCells>>(),
        })
        await assertChecklistMountedAndExpandable(
            collabWrapper,
            'collaboration',
            '[data-tabula-table="collaboration_orders"]',
        )
    })

    it('renders retracted checklist on Analytics.vue', async () => {
        type Cells = TabulaCellRecord<AnalyticsAndIngestionOrdersTableCells>
        const wrapper = mountWithPlugins(AnalyticsPage, {
            analyticsTable: makeSmokePayload<Cells>(
                'analytics_orders',
                'analyticsTable',
                '/demo/analytics',
            ),
            analyticsSummary: {
                seeded_documents_orders_count: 0,
                seeded_documents_files_count: 0,
            },
            transport: createMockTransport<TableRow<Cells>>(),
        })
        await assertChecklistMountedAndExpandable(
            wrapper,
            'analytics',
            '[data-tabula-table="analytics_orders"]',
        )
    })
})

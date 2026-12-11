import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, nextTick } from 'vue'
import {
    TabulaPlugin,
    type TableInitialPayload,
    type TableRow,
} from '@tabula'
import {
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
    type MockTableTransport,
} from '@tabula/testing'
import DemoImportExportPage from '@/Pages/Demo/ImportExport.vue'
import DemoRelationshipsPage from '@/Pages/Demo/Relationships.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import { DEMO_THEME_PRESETS, type DemoImportExportSummary, type TabulaCellRecord } from '@/types/demo'
import type {
    ImportExportOrdersTableCells,
    RelationshipsLabelsTableCells,
    RelationshipsNestedProductsTableCells,
    RelationshipsNotesTableCells,
    RelationshipsOrdersTableCells,
    RelationshipsXlsxModesTableCells,
} from '@/types/tabula'

type OrdersCells = TabulaCellRecord<RelationshipsOrdersTableCells>
type ImportExportCells = TabulaCellRecord<ImportExportOrdersTableCells>
type NotesCells = TabulaCellRecord<RelationshipsNotesTableCells>
type LabelsCells = TabulaCellRecord<RelationshipsLabelsTableCells>
type NestedCells = TabulaCellRecord<RelationshipsNestedProductsTableCells>
type XlsxModesCells = TabulaCellRecord<RelationshipsXlsxModesTableCells>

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
    usePage: () => ({
        url: '/demo/import-export',
        props: {
            appName: 'Tabula Showcase',
            demoPersona: {
                role: 'manager',
                name: 'Manager User',
                email: 'manager@tabula.test',
            },
        },
    }),
    router: {
        post: vi.fn(),
        get: vi.fn(),
        replace: vi.fn(),
        push: vi.fn(),
        reload: vi.fn(),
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

function makeOrdersPayload(options: {
    importTemplate?: string | null
    importsNull?: boolean
} = {}): TableInitialPayload<OrdersCells> {
    const importTemplate =
        options.importTemplate !== undefined
            ? options.importTemplate
            : '/demo/relationships/import/template'

    return createTablePayload<OrdersCells>({
        schema: {
            name: 'relationships_orders',
            inertia_prop: 'relationshipsOrdersTable',
            url_param_prefix: 'rel_orders',
            transport: 'tanstack-query',
            pagination_mode: 'offset',
            per_page_options: [10, 25, 50],
            default_per_page: 10,
            capabilities: {
                exports: true,
                imports: !options.importsNull && importTemplate !== null,
                component_interactions: true,
            },
            imports: options.importsNull
                ? null
                : {
                      formats: ['csv', 'xlsx'],
                      max_rows: 1000,
                      max_file_size_kb: 2048,
                      columns: [{ key: 'order_number', label: 'Order #', required: true, default: null }],
                  },
        },
        columns: [
            createColumnSchema({ key: 'order_number', label: 'Order #', sortable: true }),
            createColumnSchema({ key: 'shipment_tracking', label: 'Tracking Code' }),
            createColumnSchema({ key: 'customer_company', label: 'Customer Company' }),
            createColumnSchema({ key: 'team_name', label: 'Team' }),
            createColumnSchema({ key: 'manager_name', label: 'Account Manager' }),
            createColumnSchema({ key: 'attachment_label', label: 'Attachment Label' }),
        ],
        data: [
            createTableRow<OrdersCells>({
                _key: 'ord-1',
                cells: {
                    order_number: 'ORD-2026-0001',
                    shipment_tracking: 'TRK-UPS-1001',
                    shipment_eta: '2026-12-10',
                    shipment_signature: true,
                    customer_company: 'Northwind Freight',
                    team_name: 'north-america',
                    customer_email_rel: 'ops@northwind.test',
                    primary_item_qty: 3,
                    quick_add_item_sku: '',
                    item_skus: ['SKU-0001'],
                    tags: ['vip'],
                    primary_tag_role: 'priority',
                    tag_pivot_roles: ['priority'],
                    manager_name: 'Elena Vance',
                    manager_region: 'North America',
                    manager_vip: true,
                    primary_product_name: 'Gateway Hub',
                    primary_product_price: 19900,
                    product_skus: ['SKU-0001'],
                    attachment_label: 'Packing Slip',
                    attachment_url: 'https://example.test/slip.pdf',
                    attachment_public: true,
                    latest_comment: 'Cleared customs',
                    quick_add_comment: '',
                    all_comments: ['Cleared customs'],
                    morph_labels: ['express-sla'],
                    primary_label_priority: 2,
                    morph_label_priorities: ['2'],
                },
            }),
        ],
        endpoints: {
            page: '/demo/relationships',
            get: '/demo/relationships/data',
            set: '/demo/relationships/set',
            export: '/demo/relationships/export',
            import_template: importTemplate,
            import_preview: '/demo/relationships/import/preview',
            import: '/demo/relationships/import',
        },
    })
}

function makeNotesPayload(options: {
    importTemplate?: string | null
    importsNull?: boolean
} = {}): TableInitialPayload<NotesCells> {
    const importTemplate =
        options.importTemplate !== undefined
            ? options.importTemplate
            : '/demo/relationships/notes/import/template'

    return createTablePayload<NotesCells>({
        schema: {
            name: 'relationships_notes',
            inertia_prop: 'relationshipsNotesTable',
            url_param_prefix: 'rel_notes',
            transport: 'tanstack-query',
            pagination_mode: 'offset',
            imports: options.importsNull
                ? null
                : {
                      formats: ['csv', 'xlsx'],
                      max_rows: 1000,
                      max_file_size_kb: 2048,
                      columns: [{ key: 'title', label: 'Title', required: true, default: null }],
                  },
        },
        columns: [
            createColumnSchema({ key: 'title', label: 'Title', sortable: true }),
            createColumnSchema({ key: 'notable', label: 'Notable Target' }),
            createColumnSchema({ key: 'notable_summary', label: 'Target Summary' }),
            createColumnSchema({ key: 'notable_customer_company', label: 'Notable Order Customer Company' }),
        ],
        data: [
            createTableRow<NotesCells>({
                _key: 'note-1',
                cells: {
                    title: 'Note-001: Customs Verified',
                    body: 'Polymorphic check note',
                    notable: 'order:1',
                    notable_summary: 'Hold for inspection',
                    notable_customer_company: 'Northwind Freight',
                },
            }),
        ],
        endpoints: {
            page: '/demo/relationships',
            get: '/demo/relationships/notes',
            set: '/demo/relationships/notes/set',
            export: '/demo/relationships/notes/export',
            import_template: importTemplate,
            import_preview: '/demo/relationships/notes/import/preview',
            import: '/demo/relationships/notes/import',
        },
    })
}

function makeLabelsPayload(options: {
    importTemplate?: string | null
    importsNull?: boolean
} = {}): TableInitialPayload<LabelsCells> {
    const importTemplate =
        options.importTemplate !== undefined
            ? options.importTemplate
            : '/demo/relationships/labels/import/template'

    return createTablePayload<LabelsCells>({
        schema: {
            name: 'relationships_labels',
            inertia_prop: 'relationshipsLabelsTable',
            url_param_prefix: 'rel_labels',
            transport: 'tanstack-query',
            pagination_mode: 'offset',
            imports: options.importsNull
                ? null
                : {
                      formats: ['csv', 'xlsx'],
                      max_rows: 1000,
                      max_file_size_kb: 2048,
                      columns: [{ key: 'slug', label: 'Slug', required: true, default: null }],
                  },
        },
        columns: [
            createColumnSchema({ key: 'slug', label: 'Slug', sortable: true }),
            createColumnSchema({ key: 'name', label: 'Label Name' }),
            createColumnSchema({ key: 'labeled_orders_count', label: 'Orders Count' }),
            createColumnSchema({ key: 'labeled_orders', label: 'Labeled Orders' }),
            createColumnSchema({ key: 'first_labeled_priority', label: 'First Label Priority' }),
            createColumnSchema({ key: 'order_numbers', label: 'Order Numbers' }),
        ],
        data: [
            createTableRow<LabelsCells>({
                _key: 'label-1',
                cells: {
                    slug: 'express-sla',
                    name: 'Express SLA',
                    labeled_orders_count: 4,
                    labeled_orders: ['ORD-2026-0001'],
                    first_labeled_priority: 2,
                    order_numbers: ['ORD-2026-0001'],
                },
            }),
        ],
        endpoints: {
            page: '/demo/relationships',
            get: '/demo/relationships/labels',
            set: '/demo/relationships/labels/set',
            export: '/demo/relationships/labels/export',
            import_template: importTemplate,
            import_preview: '/demo/relationships/labels/import/preview',
            import: '/demo/relationships/labels/import',
        },
    })
}

function makeNestedProductsPayload(options: {
    importTemplate?: string | null
    importsNull?: boolean
} = {}): TableInitialPayload<NestedCells> {
    const importTemplate =
        options.importTemplate !== undefined
            ? options.importTemplate
            : '/demo/relationships/nested-products/import/template'

    return createTablePayload<NestedCells>({
        schema: {
            name: 'relationships_nested_products',
            inertia_prop: 'relationshipsNestedProductsTable',
            url_param_prefix: 'rel_products',
            transport: 'tanstack-query',
            pagination_mode: 'offset',
            imports: options.importsNull
                ? null
                : {
                      formats: ['csv', 'xlsx'],
                      max_rows: 1000,
                      max_file_size_kb: 2048,
                      columns: [{ key: 'sku', label: 'SKU', required: true, default: null }],
                  },
        },
        columns: [
            createColumnSchema({ key: 'sku', label: 'SKU', sortable: true }),
            createColumnSchema({ key: 'name', label: 'Product Name' }),
            createColumnSchema({ key: 'categories', label: 'Categories' }),
            createColumnSchema({ key: 'category_subcategories', label: 'Category > Subcategory' }),
            createColumnSchema({ key: 'hierarchy_path', label: 'Hierarchy Path' }),
        ],
        data: [
            createTableRow<NestedCells>({
                _key: 'prod-1',
                cells: {
                    sku: 'SKU-0001',
                    name: 'Edge Switch Pro',
                    categories: ['Electronics'],
                    category_subcategories: ['Electronics > Phones'],
                    hierarchy_path: ['Electronics > Phones'],
                },
            }),
        ],
        endpoints: {
            page: '/demo/relationships',
            get: '/demo/relationships/nested-products',
            set: '/demo/relationships/nested-products/set',
            export: '/demo/relationships/nested-products/export',
            import_template: importTemplate,
            import_preview: '/demo/relationships/nested-products/import/preview',
            import: '/demo/relationships/nested-products/import',
        },
    })
}

function makeXlsxModesPayload(options: {
    importTemplate?: string | null
    importsNull?: boolean
} = {}): TableInitialPayload<XlsxModesCells> {
    const importTemplate =
        options.importTemplate !== undefined
            ? options.importTemplate
            : '/demo/relationships/xlsx-modes/import/template'

    return createTablePayload<XlsxModesCells>({
        schema: {
            name: 'relationships_xlsx_modes',
            inertia_prop: 'relationshipsXlsxModesTable',
            url_param_prefix: 'rel_xlsx',
            transport: 'tanstack-query',
            pagination_mode: 'offset',
            imports: options.importsNull
                ? null
                : {
                      formats: ['csv', 'xlsx'],
                      max_rows: 1000,
                      max_file_size_kb: 2048,
                      columns: [{ key: 'order_number', label: 'Order #', required: true, default: null }],
                  },
        },
        columns: [
            createColumnSchema({ key: 'order_number', label: 'Order #', sortable: true }),
            createColumnSchema({ key: 'team_id', label: 'Team' }),
            createColumnSchema({ key: 'customer.name', label: 'Customer' }),
            createColumnSchema({ key: 'status', label: 'Status' }),
            createColumnSchema({ key: 'amount_cents', label: 'Amount' }),
            createColumnSchema({ key: 'tags', label: 'Order Tags' }),
        ],
        data: [
            createTableRow<XlsxModesCells>({
                _key: 'xlsx-1',
                cells: {
                    order_number: 'ORD-XLSX-0001',
                    team_id: 'north-america',
                    'customer.name': 'Ada Lovelace',
                    status: 'processing',
                    amount_cents: 45000,
                    tags: ['vip', 'urgent'],
                },
            }),
        ],
        endpoints: {
            page: '/demo/relationships',
            get: '/demo/relationships/xlsx-modes',
            set: '/demo/relationships/xlsx-modes/set',
            export: '/demo/relationships/xlsx-modes/export',
            import_template: importTemplate,
            import_preview: '/demo/relationships/xlsx-modes/import/preview',
            import: '/demo/relationships/xlsx-modes/import',
        },
    })
}

function mountRelationshipsPage(options: {
    importTemplate?: string | null
    importsNull?: boolean
    omitNotesTable?: boolean
    transport?: MockTableTransport<TableRow<Record<string, unknown>>>
    nestedProductsPayload?: TableInitialPayload<NestedCells>
} = {}) {
    const queryClient = createTestQueryClient()
    const transport = options.transport ?? createMockTransport<TableRow<Record<string, unknown>>>()
    const nestedPayload = options.nestedProductsPayload ?? makeNestedProductsPayload(options)
    // Prop names mirror DemoRelationshipsController@extraProps exactly.
    const secondaryProps = {
        ...(options.omitNotesTable ? {} : { notesTable: makeNotesPayload(options) }),
        labelsTable: makeLabelsPayload(options),
        nestedProductsTable: nestedPayload,
    }

    return mount(DemoRelationshipsPage, {
        attachTo: document.body,
        props: {
            relationshipsOrdersTable: makeOrdersPayload(options),
            ...secondaryProps,
            transport,
        },
        global: {
            plugins: [
                [VueQueryPlugin, { queryClient }],
                [TabulaPlugin, { themes: DEMO_THEME_PRESETS }],
            ],
        },
    })
}

describe('Demo/Relationships.vue', () => {
    afterEach(() => {
        document.body.innerHTML = ''
    })

    it('renders retracted DemoFeatureChecklist covering all 12 relationship types and defaults to Orders Matrix', async () => {
        const wrapper = mountRelationshipsPage()

        try {
            await flushPromises()

            expect(wrapper.text()).toContain('Eloquent Relationships')

            const checklist = wrapper.get('[data-testid="demo-feature-checklist"]')
            const toggle = checklist.get('[data-testid="demo-feature-checklist-toggle"]')
            expect(toggle.attributes('aria-expanded')).toBe('false')

            await toggle.trigger('click')
            const panel = checklist.get('[data-testid="demo-feature-checklist-panel"]')
            for (const group of DEMO_PAGE_FEATURES.relationships) {
                expect(panel.text()).toContain(group.category)
            }
            expect(panel.text()).toContain('All 12 Eloquent Relationships')
            expect(panel.text()).toContain('Eager Loading Zero-N+1 Enforcement')
            expect(panel.text()).toContain('Interactive Relation Sub-Tables')
            expect(panel.text()).toContain('RelationshipsNotesTable')

            const ordersTable = wrapper.get('[data-tabula-table="relationships_orders"]')
            expect(ordersTable.text()).toContain('ORD-2026-0001')
            expect(ordersTable.text()).toContain('TRK-UPS-1001')
            expect(ordersTable.text()).toContain('Northwind Freight')
        } finally {
            wrapper.unmount()
        }
    })

    it('switches cleanly across all 4 relationship tables via click and keyboard navigation', async () => {
        const wrapper = mountRelationshipsPage()

        try {
            await flushPromises()

            const tablist = wrapper.get('[data-testid="relationships-tablist"]')
            const tabs = tablist.findAll('button[role="tab"]')
            expect(tabs).toHaveLength(4)

            const expectedCases = [
                {
                    key: 'orders',
                    tableName: 'relationships_orders',
                    rowMarker: 'ORD-2026-0001',
                    relationMarker: 'HasOneThrough',
                },
                {
                    key: 'notes',
                    tableName: 'relationships_notes',
                    rowMarker: 'Note-001: Customs Verified',
                    relationMarker: 'notable (MorphTo)',
                },
                {
                    key: 'labels',
                    tableName: 'relationships_labels',
                    rowMarker: 'express-sla',
                    relationMarker: 'orders (MorphedByMany)',
                },
                {
                    key: 'nested',
                    tableName: 'relationships_nested_products',
                    rowMarker: 'SKU-0001',
                    relationMarker: 'product.subcategory.category (BelongsTo chain)',
                },
            ] as const

            for (const testCase of expectedCases) {
                const tabBtn = tablist.get(`button[data-relationship-tab="${testCase.key}"]`)
                await tabBtn.trigger('click')
                await flushPromises()
                await nextTick()

                expect(tabBtn.attributes('aria-selected')).toBe('true')
                expect(tabBtn.attributes('tabindex')).toBe('0')

                const tabPanel = wrapper.get('[role="tabpanel"]')
                expect(tabPanel.attributes('aria-labelledby')).toBe(`relationship-tab-${testCase.key}`)
                expect(tabPanel.get('[data-testid="relationships-active-info"]').text()).toContain(
                    testCase.relationMarker,
                )

                const tableEl = wrapper.get(`[data-tabula-table="${testCase.tableName}"]`)
                expect(tableEl.text()).toContain(testCase.rowMarker)
            }

            // Keyboard navigation: Home -> ArrowRight -> End -> ArrowLeft
            const nestedTab = tablist.get('button[data-relationship-tab="nested"]')
            await nestedTab.trigger('keydown', { key: 'Home' })
            await flushPromises()
            expect(
                tablist.get('button[data-relationship-tab="orders"]').attributes('aria-selected'),
            ).toBe('true')
            expect(document.activeElement).toBe(
                tablist.get('button[data-relationship-tab="orders"]').element,
            )

            await tablist.get('button[data-relationship-tab="orders"]').trigger('keydown', {
                key: 'ArrowRight',
            })
            await flushPromises()
            expect(
                tablist.get('button[data-relationship-tab="notes"]').attributes('aria-selected'),
            ).toBe('true')
            expect(wrapper.find('[data-tabula-table="relationships_notes"]').exists()).toBe(true)

            await tablist.get('button[data-relationship-tab="notes"]').trigger('keydown', {
                key: 'End',
            })
            await flushPromises()
            expect(
                tablist.get('button[data-relationship-tab="nested"]').attributes('aria-selected'),
            ).toBe('true')

            await tablist.get('button[data-relationship-tab="nested"]').trigger('keydown', {
                key: 'ArrowLeft',
            })
            await flushPromises()
            expect(
                tablist.get('button[data-relationship-tab="labels"]').attributes('aria-selected'),
            ).toBe('true')
        } finally {
            wrapper.unmount()
        }
    })

    it('renders XLSX template link, XLSX multi-select layout explainers, and read-only guard on ImportExport.vue', async () => {
        const importExportTable = createTablePayload<ImportExportCells>({
            schema: {
                name: 'import_export_orders',
                inertia_prop: 'importExportTable',
                url_param_prefix: 'import_export',
                transport: 'tanstack-query',
                exports: {
                    formats: [
                        { key: 'csv', label: 'CSV' },
                        { key: 'xlsx', label: 'XLSX' },
                    ],
                    allow_column_selection: true,
                    allow_scope_selection: true,
                },
                imports: {
                    formats: ['csv', 'xlsx'],
                    max_rows: 1000,
                    max_file_size_kb: 5120,
                    columns: [{ key: 'order_number', label: 'Order #', required: true, default: null }],
                },
            },
            columns: [createColumnSchema({ key: 'order_number', label: 'Order #' })],
            data: [],
            endpoints: {
                page: '/demo/import-export',
                get: '/demo/import-export/data',
                set: null,
                action: null,
                import_template: '/demo/import-export/import/template?format=xlsx',
            },
        })
        const importSummary: DemoImportExportSummary = {
            mapping_profiles: [
                {
                    id: 'prof-1',
                    name: 'ERP Orders Standard CSV',
                    description: 'Preset mapping ERP export headers',
                    visibility: 'preset',
                    match_mode: 'upsert',
                    is_default: true,
                    created_at: null,
                },
            ],
            ingestion_pipeline: {
                pipeline_key: 'analytics_orders_erp_dropin',
                driver: 'local',
                disk: 'local',
                inbox: 'imports/inbox',
                processed: 'imports/processed',
                failed: 'imports/failed',
                patterns: ['*.csv'],
                profile_id: 'prof-1',
                command: 'php artisan tabula:run-import-ingestion',
            },
        }
        const transport = createMockTransport<TableRow<Record<string, unknown>>>()

        const wrapper = mount(DemoImportExportPage, {
            attachTo: document.body,
            props: {
                importExportTable,
                relationshipsXlsxModesTable: makeXlsxModesPayload(),
                importSummary,
                transport: transport as MockTableTransport<TableRow<ImportExportCells>>,
                xlsxModesTransport: transport as MockTableTransport<TableRow<XlsxModesCells>>,
            },
            global: {
                plugins: [
                    [VueQueryPlugin, { queryClient: createTestQueryClient() }],
                    [TabulaPlugin, { themes: DEMO_THEME_PRESETS }],
                ],
            },
        })
        await flushPromises()

        try {
            const ordersTab = wrapper.get('button[data-import-export-tab="orders"]')
            const xlsxTab = wrapper.get('button[data-import-export-tab="xlsxModes"]')
            expect(ordersTab.attributes('id')).toBe('import-export-tab-orders')
            expect(ordersTab.attributes('aria-controls')).toBe('import-export-panel-orders')
            expect(ordersTab.attributes('tabindex')).toBe('0')
            expect(xlsxTab.attributes('id')).toBe('import-export-tab-xlsxModes')
            expect(xlsxTab.attributes('aria-controls')).toBe('import-export-panel-xlsxModes')
            expect(xlsxTab.attributes('tabindex')).toBe('-1')
            expect(wrapper.get('[role="tabpanel"]').attributes('aria-labelledby')).toBe(
                'import-export-tab-orders',
            )

            const templateLink = wrapper.get('[data-testid="xlsx-import-template-link"]')
            expect(templateLink.attributes('href')).toBe('/demo/import-export/import/template?format=xlsx')

            await ordersTab.trigger('keydown', { key: 'ArrowRight' })
            await flushPromises()
            expect(xlsxTab.attributes('aria-selected')).toBe('true')
            expect(xlsxTab.attributes('tabindex')).toBe('0')
            expect(document.activeElement).toBe(xlsxTab.element)
            expect(wrapper.get('[role="tabpanel"]').attributes('id')).toBe(
                'import-export-panel-xlsxModes',
            )
            expect(wrapper.get('[role="tabpanel"]').attributes('aria-labelledby')).toBe(
                'import-export-tab-xlsxModes',
            )
            expect(wrapper.get('[data-testid="xlsx-modes-explainer"]').text()).toContain(
                'XlsxMultiSelectMode::Slots',
            )
            expect(wrapper.get('[data-testid="xlsx-modes-explainer"]').text()).toContain(
                'XlsxMultiSelectMode::ChildSheet',
            )
            expect(wrapper.get('[data-testid="xlsx-modes-explainer"]').text()).toContain(
                'XlsxMultiSelectMode::Matrix',
            )
            expect(wrapper.get('[data-tabula-table="relationships_xlsx_modes"]').text()).toContain(
                'ORD-XLSX-0001',
            )
            expect(wrapper.get('[data-testid="ingestion-pipeline-card"]').text()).toContain(
                'ERP Orders Standard CSV',
            )

            await xlsxTab.trigger('keydown', { key: 'ArrowLeft' })
            await flushPromises()
            expect(ordersTab.attributes('aria-selected')).toBe('true')
            expect(document.activeElement).toBe(ordersTab.element)
        } finally {
            wrapper.unmount()
        }

        const guestWrapper = mount(DemoImportExportPage, {
            attachTo: document.body,
            props: {
                importExportTable: {
                    ...importExportTable,
                    schema: { ...importExportTable.schema, imports: null },
                    endpoints: { ...importExportTable.endpoints, import_template: null },
                },
                relationshipsXlsxModesTable: makeXlsxModesPayload({ importsNull: true, importTemplate: null }),
                importSummary,
            },
            global: {
                plugins: [
                    [VueQueryPlugin, { queryClient: createTestQueryClient() }],
                    [TabulaPlugin, { themes: DEMO_THEME_PRESETS }],
                ],
            },
        })
        await flushPromises()

        try {
            expect(guestWrapper.find('[data-testid="xlsx-import-template-link"]').exists()).toBe(false)
            expect(guestWrapper.get('[data-testid="xlsx-import-template-readonly"]').text()).toContain(
                'switch to Manager/Admin to import',
            )
        } finally {
            guestWrapper.unmount()
        }
    })

    it('only accepts the backend sub-table prop names and shows a fallback when a sub-table payload is missing', async () => {
        const wrapper = mountRelationshipsPage({ omitNotesTable: true })

        try {
            await flushPromises()
            const propNames = Object.keys(wrapper.vm.$props)
            expect(propNames).toEqual(
                expect.arrayContaining(['notesTable', 'labelsTable', 'nestedProductsTable']),
            )
            expect(propNames).not.toContain('relationshipsNotesTable')
            expect(propNames).not.toContain('relationshipsLabelsTable')
            expect(propNames).not.toContain('relationshipsNestedProductsTable')

            await wrapper.get('button[data-relationship-tab="notes"]').trigger('click')
            await flushPromises()
            expect(wrapper.find('[data-tabula-table="relationships_notes"]').exists()).toBe(false)
            expect(wrapper.get('[role="tabpanel"]').text()).toContain('Sub-table payload unavailable')
        } finally {
            wrapper.unmount()
        }
    })

    it('documents optionsForRow, maxVisibleTags, modalTitle, and per-product subcategories in the checklist and renders category-scoped options + overflow modal on Nested Products', async () => {
        const transport = createMockTransport<TableRow<Record<string, unknown>>>()
        const nestedPayload = createTablePayload<NestedCells>({
            schema: {
                name: 'relationships_nested_products',
                inertia_prop: 'relationshipsNestedProductsTable',
                url_param_prefix: 'rel_products',
                transport: 'tanstack-query',
                pagination_mode: 'offset',
                capabilities: {
                    exports: true,
                    imports: true,
                    component_interactions: true,
                },
                imports: {
                    formats: ['csv', 'xlsx'],
                    max_rows: 1000,
                    max_file_size_kb: 2048,
                    columns: [{ key: 'sku', label: 'SKU', required: true, default: null }],
                },
            },
            columns: [
                createColumnSchema({ key: 'sku', label: 'SKU', sortable: true }),
                createColumnSchema({ key: 'name', label: 'Product Name' }),
                createColumnSchema({
                    key: 'categories',
                    label: 'Categories',
                    component: {
                        name: 'tabula:select',
                        props: {
                            multiple: true,
                            max_visible_tags: 2,
                            modal_title: 'Assigned Categories',
                            options: [
                                { value: 'Electronics', label: 'Electronics' },
                                { value: 'Home', label: 'Home' },
                            ],
                        },
                        interactions: [{ name: 'update' }],
                    },
                }),
                createColumnSchema({
                    key: 'category_subcategories',
                    label: 'Category > Subcategory',
                    component: {
                        name: 'tabula:select',
                        props: {
                            multiple: true,
                            max_visible_tags: 2,
                            modal_title: 'Assigned Subcategories',
                            options: [],
                        },
                        interactions: [{ name: 'update' }],
                    },
                }),
                createColumnSchema({ key: 'hierarchy_path', label: 'Hierarchy Path' }),
            ],
            data: [
                createTableRow<NestedCells>({
                    _key: 'prod-1',
                    _interactions: {
                        categories: ['update'],
                        category_subcategories: ['update'],
                    },
                    _component_props: {
                        category_subcategories: {
                            options: [
                                { value: 'Electronics > Phones', label: 'Electronics > Phones' },
                                { value: 'Electronics > Laptops', label: 'Electronics > Laptops' },
                                { value: 'Electronics > Audio', label: 'Electronics > Audio' },
                                { value: 'Electronics > Monitors', label: 'Electronics > Monitors' },
                            ],
                        },
                    },
                    cells: {
                        sku: 'SKU-0001',
                        name: 'Edge Switch Pro',
                        categories: ['Electronics'],
                        category_subcategories: [
                            'Electronics > Phones',
                            'Electronics > Laptops',
                            'Electronics > Audio',
                        ],
                        hierarchy_path: [
                            'Electronics > Phones',
                            'Electronics > Laptops',
                            'Electronics > Audio',
                        ],
                    },
                }),
                createTableRow<NestedCells>({
                    _key: 'prod-2',
                    _interactions: {
                        categories: ['update'],
                        category_subcategories: ['update'],
                    },
                    _component_props: {
                        category_subcategories: {
                            options: [
                                { value: 'Home > Lighting', label: 'Home > Lighting' },
                                { value: 'Home > Furniture', label: 'Home > Furniture' },
                            ],
                        },
                    },
                    cells: {
                        sku: 'SKU-0002',
                        name: 'Desk Lamp',
                        categories: ['Home'],
                        category_subcategories: ['Home > Lighting'],
                        hierarchy_path: ['Home > Lighting'],
                    },
                }),
                createTableRow<NestedCells>({
                    _key: 'prod-3',
                    _interactions: {},
                    cells: {
                        sku: 'SKU-0003',
                        name: 'Studio Bundle',
                        categories: ['Electronics'],
                        category_subcategories: [
                            'Electronics > Phones',
                            'Electronics > Laptops',
                            'Electronics > Audio',
                        ],
                        hierarchy_path: [
                            'Electronics > Phones',
                            'Electronics > Laptops',
                            'Electronics > Audio',
                        ],
                    },
                }),
            ],
            endpoints: {
                page: '/demo/relationships',
                get: '/demo/relationships/nested-products',
                set: '/demo/relationships/nested-products/set',
                export: '/demo/relationships/nested-products/export',
                import_template: '/demo/relationships/nested-products/import/template',
                import_preview: '/demo/relationships/nested-products/import/preview',
                import: '/demo/relationships/nested-products/import',
            },
        })

        const wrapper = mountRelationshipsPage({
            transport,
            nestedProductsPayload: nestedPayload,
        })

        try {
            await flushPromises()

            // Verify updated checklist entry highlights optionsForRow, maxVisibleTags, modalTitle, and per-product subcategories
            await wrapper.get('[data-testid="demo-feature-checklist-toggle"]').trigger('click')
            const panelText = wrapper.get('[data-testid="demo-feature-checklist-panel"]').text()
            expect(panelText).toContain('Dedicated Notes, Labels & Nested Products Tables')
            expect(panelText).toContain('RelationshipsNotesTable')

            // Switch to Nested Products tab
            await wrapper.get('button[data-relationship-tab="nested"]').trigger('click')
            await vi.dynamicImportSettled()
            await flushPromises()
            await nextTick()

            const row1 = wrapper.get('[data-tabula-row="prod-1"]')
            const row2 = wrapper.get('[data-tabula-row="prod-2"]')

            // Row 1 has 3 subcategories with max_visible_tags: 2 -> shows +1 more overflow trigger
            const row1SubcatCell = row1.get('[data-tabula-cell="category_subcategories"]')
            expect(row1SubcatCell.text()).toContain('Electronics > Phones')
            expect(row1SubcatCell.text()).toContain('Electronics > Laptops')
            expect(row1SubcatCell.text()).not.toContain('Electronics > Audio')
            const overflowBtn = row1SubcatCell.get('[data-tabula-multiselect-overflow-trigger]')
            expect(overflowBtn.text()).toBe('+1 more')

            // Per-row options scoping: Row 1 dropdown shows Electronics only; Row 2 dropdown shows Home only
            await row1SubcatCell.get('[data-tabula-editable-trigger]').trigger('click')
            const row1Options = row1SubcatCell
                .findAll('[role="listbox"] [role="option"]')
                .map((el) => el.text().trim())
            expect(row1Options).toEqual([
                'Electronics > Phones',
                'Electronics > Laptops',
                'Electronics > Audio',
                'Electronics > Monitors',
            ])
            expect(row1Options).not.toContain('Home > Lighting')

            const row2SubcatCell = row2.get('[data-tabula-cell="category_subcategories"]')
            await row2SubcatCell.get('[data-tabula-editable-trigger]').trigger('click')
            const row2Options = row2SubcatCell
                .findAll('[role="listbox"] [role="option"]')
                .map((el) => el.text().trim())
            expect(row2Options).toEqual(['Home > Lighting', 'Home > Furniture'])
            expect(row2Options).not.toContain('Electronics > Phones')

            // Open Row 1's View All modal -> verify modalTitle and unsetting a subcategory via transport.set
            await overflowBtn.trigger('click')
            await nextTick()

            const modal = document.querySelector('[data-tabula-multiselect-modal]') as HTMLElement | null
            expect(modal).not.toBeNull()
            const modalTitleId = modal?.getAttribute('aria-labelledby')
            expect(document.getElementById(modalTitleId!)?.textContent?.trim()).toBe(
                'Assigned Subcategories',
            )
            expect(modal?.textContent).toContain('Electronics > Audio')
            expect(modal?.textContent).not.toContain('Home > Lighting')

            const removeAudioBtn = modal?.querySelector<HTMLButtonElement>(
                'button[aria-label="Remove Electronics > Audio"]',
            )
            expect(removeAudioBtn).not.toBeNull()
            removeAudioBtn?.click()
            await flushPromises()

            expect(transport.setCalls).toHaveLength(1)
            expect(transport.setCalls[0]).toMatchObject({
                endpoint: '/demo/relationships/nested-products/set',
                payload: {
                    operation: 'component_interaction',
                    row_key: 'prod-1',
                    column: 'category_subcategories',
                    interaction: 'update',
                    payload: {
                        value: ['Electronics > Phones', 'Electronics > Laptops'],
                    },
                },
            })

            document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))
            await nextTick()
            await nextTick()
            expect(document.querySelector('[data-tabula-multiselect-modal]')).toBeNull()

            // Read-only Row 3 also truncates >2 items and opens View All modal without edit controls
            const row3 = wrapper.get('[data-tabula-row="prod-3"]')
            const row3OverflowBtn = row3
                .get('[data-tabula-cell="category_subcategories"]')
                .get('[data-tabula-multiselect-overflow-trigger]')
            expect(row3OverflowBtn.text()).toBe('+1 more')
            await row3OverflowBtn.trigger('click')
            await nextTick()

            const readonlyModal = document.querySelector('[data-tabula-multiselect-modal]')
            expect(readonlyModal).not.toBeNull()
            expect(readonlyModal?.textContent).toContain('Electronics > Audio')
            expect(readonlyModal?.querySelector('button[aria-label^="Remove "]')).toBeNull()
            expect(readonlyModal?.querySelector('[data-tabula-multiselect-modal-option]')).toBeNull()
        } finally {
            wrapper.unmount()
        }
    })
})

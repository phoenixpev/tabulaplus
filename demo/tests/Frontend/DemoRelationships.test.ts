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
} from '@tabula/testing'
import DemoRelationshipsPage from '@/Pages/Demo/Relationships.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import { DEMO_THEME_PRESETS, type TabulaCellRecord } from '@/types/demo'
import type {
    RelationshipsLabelsTableCells,
    RelationshipsNestedProductsTableCells,
    RelationshipsNotesTableCells,
    RelationshipsOrdersTableCells,
} from '@/types/tabula'

type OrdersCells = TabulaCellRecord<RelationshipsOrdersTableCells>
type NotesCells = TabulaCellRecord<RelationshipsNotesTableCells>
type LabelsCells = TabulaCellRecord<RelationshipsLabelsTableCells>
type NestedCells = TabulaCellRecord<RelationshipsNestedProductsTableCells>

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

function mountRelationshipsPage(options: {
    importTemplate?: string | null
    importsNull?: boolean
    useAliasPropNames?: boolean
} = {}) {
    const queryClient = createTestQueryClient()
    const transport = createMockTransport<TableRow<Record<string, unknown>>>()
    const notesPayload = makeNotesPayload(options)
    const labelsPayload = makeLabelsPayload(options)
    const nestedPayload = makeNestedProductsPayload(options)

    const secondaryProps = options.useAliasPropNames
        ? {
              relationshipsNotesTable: notesPayload,
              relationshipsLabelsTable: labelsPayload,
              relationshipsNestedProductsTable: nestedPayload,
          }
        : {
              notesTable: notesPayload,
              labelsTable: labelsPayload,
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

            expect(wrapper.text()).toContain('Eloquent & Hierarchical Relationships')

            const checklist = wrapper.get('[data-testid="demo-feature-checklist"]')
            const toggle = checklist.get('[data-testid="demo-feature-checklist-toggle"]')
            expect(toggle.attributes('aria-expanded')).toBe('false')

            await toggle.trigger('click')
            const panel = checklist.get('[data-testid="demo-feature-checklist-panel"]')
            for (const group of DEMO_PAGE_FEATURES.relationships) {
                expect(panel.text()).toContain(group.category)
            }
            expect(panel.text()).toContain('HasOne with Auto-Create')
            expect(panel.text()).toContain('MorphTo & Nested withMorph')
            expect(panel.text()).toContain('MorphedByMany Inverse Poly')
            expect(panel.text()).toContain('Nested Categories -> Subcategories')
            expect(panel.text()).toContain('Multi-Sheet XLSX Exports & Lookups')

            const ordersTable = wrapper.get('[data-tabula-table="relationships_orders"]')
            expect(ordersTable.text()).toContain('ORD-2026-0001')
            expect(ordersTable.text()).toContain('TRK-UPS-1001')
            expect(ordersTable.text()).toContain('Northwind Freight')
        } finally {
            wrapper.unmount()
        }
    })

    it('switches cleanly across all 4 relationship tables via click and keyboard and updates XLSX template links', async () => {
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
                    templateHref: '/demo/relationships/import/template?format=xlsx',
                    relationMarker: 'HasOneThrough',
                },
                {
                    key: 'notes',
                    tableName: 'relationships_notes',
                    rowMarker: 'Note-001: Customs Verified',
                    templateHref: '/demo/relationships/notes/import/template?format=xlsx',
                    relationMarker: 'MorphTo (notable -> Order | Customer)',
                },
                {
                    key: 'labels',
                    tableName: 'relationships_labels',
                    rowMarker: 'express-sla',
                    templateHref: '/demo/relationships/labels/import/template?format=xlsx',
                    relationMarker: 'MorphedByMany (labeledOrders)',
                },
                {
                    key: 'nested',
                    tableName: 'relationships_nested_products',
                    rowMarker: 'SKU-0001',
                    templateHref: '/demo/relationships/nested-products/import/template?format=xlsx',
                    relationMarker: 'Nested (categories.subcategories)',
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
                expect(tabPanel.attributes('aria-labelledby')).toBe(`relationships-tab-${testCase.key}`)
                expect(tabPanel.get('[data-testid="relationships-active-info"]').text()).toContain(
                    testCase.relationMarker,
                )

                const tableEl = wrapper.get(`[data-tabula-table="${testCase.tableName}"]`)
                expect(tableEl.text()).toContain(testCase.rowMarker)

                const templateLink = wrapper.get('[data-testid="xlsx-import-template-link"]')
                expect(templateLink.attributes('href')).toBe(testCase.templateHref)
                expect(templateLink.attributes('download')).toBeDefined()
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

    it('hides XLSX template link and renders read-only hint when endpoints.import_template is null or schema.imports is null', async () => {
        const nullEndpointWrapper = mountRelationshipsPage({ importTemplate: null })

        try {
            await flushPromises()
            expect(nullEndpointWrapper.find('[data-testid="xlsx-import-template-link"]').exists()).toBe(
                false,
            )
            expect(nullEndpointWrapper.get('[data-testid="relationships-persona-badge"]').text()).toContain(
                'Read-Only Mode (Viewer / Guest)',
            )
            expect(nullEndpointWrapper.get('[data-testid="xlsx-import-template-readonly"]').text()).toContain(
                'Switch to Admin or Manager',
            )
        } finally {
            nullEndpointWrapper.unmount()
        }

        const guestServerWrapper = mountRelationshipsPage({
            importTemplate: '/demo/relationships/import/template',
            importsNull: true,
        })

        try {
            await flushPromises()
            expect(guestServerWrapper.find('[data-testid="xlsx-import-template-link"]').exists()).toBe(
                false,
            )
            expect(guestServerWrapper.get('[data-testid="relationships-persona-badge"]').text()).toContain(
                'Read-Only Mode (Viewer / Guest)',
            )
            expect(guestServerWrapper.get('[data-testid="xlsx-import-template-readonly"]').text()).toContain(
                'Switch to Admin or Manager',
            )
        } finally {
            guestServerWrapper.unmount()
        }
    })

    it('supports alias secondary prop names seamlessly alongside backend Inertia prop names', async () => {
        const wrapper = mountRelationshipsPage({ useAliasPropNames: true })

        try {
            await flushPromises()
            await wrapper.get('button[data-relationship-tab="notes"]').trigger('click')
            await flushPromises()
            expect(wrapper.get('[data-tabula-table="relationships_notes"]').text()).toContain(
                'Note-001: Customs Verified',
            )
        } finally {
            wrapper.unmount()
        }
    })
})

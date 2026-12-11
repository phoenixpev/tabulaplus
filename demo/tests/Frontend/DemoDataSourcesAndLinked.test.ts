import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import { defineComponent, nextTick } from 'vue'
import { TabulaPlugin, type TableInitialPayload, type TableRow } from '@tabula'
import {
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '@tabula/testing'
import DemoDataSourcesPage from '@/Pages/Demo/DataSources.vue'
import DemoLinkedTablesPage from '@/Pages/Demo/LinkedTables.vue'
import { DEMO_THEME_PRESETS, type TabulaCellRecord } from '@/types/demo'
import type {
    CustomersDashboardTableCells,
    InvoicesDashboardTableCells,
    ProductsCollectionTableCells,
    ProductsQueryBuilderTableCells,
} from '@/types/tabula'

type CollectionCells = TabulaCellRecord<ProductsCollectionTableCells>
type QueryBuilderCells = TabulaCellRecord<ProductsQueryBuilderTableCells>
type CustomersCells = TabulaCellRecord<CustomersDashboardTableCells>
type InvoicesCells = TabulaCellRecord<InvoicesDashboardTableCells>

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({
        name: 'InertiaHeadStub',
        props: { title: { type: String, default: '' } },
        setup() {
            return () => null
        },
    }),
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

function makeCollectionPayload(): TableInitialPayload<CollectionCells> {
    return createTablePayload<CollectionCells>({
        schema: {
            name: 'products_collection',
            inertia_prop: 'collectionProductsTable',
            url_param_prefix: 'prod_coll',
            transport: 'tanstack-query',
            pagination_mode: 'offset',
            per_page_options: [10],
            default_per_page: 10,
        },
        columns: [
            createColumnSchema({ key: 'sku', label: 'SKU', sortable: true }),
            createColumnSchema({ key: 'name', label: 'Product', sortable: true }),
            createColumnSchema({ key: 'unit_price_cents', label: 'Price', sortable: true }),
        ],
        data: [
            createTableRow<CollectionCells>({
                _key: 'SKU-1',
                cells: {
                    sku: 'SKU-001',
                    name: 'Mechanical Switch Pack',
                    category: 'hardware',
                    unit_price_cents: 4900,
                    stock_qty: 120,
                    is_active: true,
                    tier: 'pro',
                    sort_order: 1,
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
            page: '/demo/view-modes/products-collection',
            get: '/demo/view-modes/products-collection/data',
            set: null,
            action: null,
        },
    })
}

function makeQueryBuilderPayload(): TableInitialPayload<QueryBuilderCells> {
    return createTablePayload<QueryBuilderCells>({
        schema: {
            name: 'products_query_builder',
            inertia_prop: 'queryBuilderProductsTable',
            url_param_prefix: 'prod_qb',
            transport: 'tanstack-query',
            pagination_mode: 'offset',
            per_page_options: [10],
            default_per_page: 10,
        },
        columns: [
            createColumnSchema({ key: 'sku', label: 'SKU', sortable: true }),
            createColumnSchema({ key: 'name', label: 'Product', sortable: true }),
            createColumnSchema({ key: 'stock_qty', label: 'Stock', sortable: true }),
        ],
        data: [
            createTableRow<QueryBuilderCells>({
                _key: 'SKU-2',
                cells: {
                    sku: 'SKU-002',
                    name: 'Optical Encoder',
                    category: 'sensors',
                    unit_price_cents: 8900,
                    stock_qty: 42,
                    is_active: true,
                    tier: 'enterprise',
                    sort_order: 2,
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
            page: '/demo/view-modes/products-query-builder',
            get: '/demo/view-modes/products-query-builder/data',
            set: null,
            action: null,
        },
    })
}

function makeCustomersPayload(): TableInitialPayload<CustomersCells> {
    return createTablePayload<CustomersCells>({
        schema: {
            name: 'customers_dashboard',
            inertia_prop: 'customersTable',
            url_param_prefix: 'cust',
            transport: 'tanstack-query',
            pagination_mode: 'offset',
            per_page_options: [10],
            default_per_page: 10,
        },
        columns: [
            createColumnSchema({ key: 'name', label: 'Customer', sortable: true }),
            createColumnSchema({ key: 'company', label: 'Company', sortable: true }),
        ],
        data: [
            createTableRow<CustomersCells>({
                _key: '10',
                cells: {
                    id: '10',
                    name: 'Ada Lovelace',
                    email: 'ada@analytical.io',
                    company: 'Analytical Engines Ltd',
                    country: 'UK',
                    team_name: 'Core',
                    orders_count: 5,
                    created_at: '2026-10-01T10:00:00Z',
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
            page: '/demo/views-and-io/customers',
            get: '/demo/views-and-io/customers/data',
            set: null,
            action: null,
        },
    })
}

function makeInvoicesPayload(): TableInitialPayload<InvoicesCells> {
    return createTablePayload<InvoicesCells>({
        schema: {
            name: 'invoices_dashboard',
            inertia_prop: 'invoicesTable',
            url_param_prefix: 'inv',
            transport: 'tanstack-query',
            pagination_mode: 'offset',
            per_page_options: [10],
            default_per_page: 10,
        },
        columns: [
            createColumnSchema({ key: 'invoice_number', label: 'Invoice #', sortable: true }),
            createColumnSchema({ key: 'amount_cents', label: 'Amount', sortable: true }),
        ],
        data: [
            createTableRow<InvoicesCells>({
                _key: 'INV-1',
                cells: {
                    invoice_number: 'INV-2026-001',
                    customer_name: 'Ada Lovelace',
                    order_number: 'ORD-0001',
                    status: 'paid',
                    amount_cents: 45000,
                    issued_at: '2026-11-01T00:00:00Z',
                    due_at: '2026-11-30T00:00:00Z',
                    paid_at: '2026-11-05T12:00:00Z',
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
            page: '/demo/views-and-io/invoices',
            get: '/demo/views-and-io/invoices/data',
            set: null,
            action: null,
        },
    })
}

describe('Demo/DataSources.vue', () => {
    it('switches cleanly between CollectionDataSource and deferred QueryBuilderDataSource tabs', async () => {
        const wrapper = mount(DemoDataSourcesPage, {
            attachTo: document.body,
            props: {
                collectionProductsTable: makeCollectionPayload(),
                queryBuilderProductsTable: makeQueryBuilderPayload(),
                transport: createMockTransport<TableRow<CollectionCells>>(),
                queryBuilderTransport: createMockTransport<TableRow<QueryBuilderCells>>(),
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
            const collectionTab = wrapper.get('[data-datasource-tab="collection"]')
            const qbTab = wrapper.get('[data-datasource-tab="query-builder"]')
            expect(collectionTab.attributes('id')).toBe('datasource-tab-collection')
            expect(collectionTab.attributes('aria-controls')).toBe('datasource-panel-collection')
            expect(collectionTab.attributes('tabindex')).toBe('0')
            expect(qbTab.attributes('id')).toBe('datasource-tab-query-builder')
            expect(qbTab.attributes('aria-controls')).toBe('datasource-panel-query-builder')
            expect(qbTab.attributes('tabindex')).toBe('-1')

            const initialPanel = wrapper.get('[role="tabpanel"]')
            expect(initialPanel.attributes('id')).toBe('datasource-panel-collection')
            expect(initialPanel.attributes('aria-labelledby')).toBe('datasource-tab-collection')
            expect(wrapper.find('[data-testid="collection-datasource-table"]').exists()).toBe(true)
            expect(wrapper.text()).toContain('Mechanical Switch Pack')

            await collectionTab.trigger('keydown', { key: 'ArrowRight' })
            await nextTick()
            expect(qbTab.attributes('aria-selected')).toBe('true')
            expect(qbTab.attributes('tabindex')).toBe('0')
            expect(document.activeElement).toBe(qbTab.element)

            const qbPanel = wrapper.get('[role="tabpanel"]')
            expect(qbPanel.attributes('id')).toBe('datasource-panel-query-builder')
            expect(qbPanel.attributes('aria-labelledby')).toBe('datasource-tab-query-builder')
            expect(wrapper.find('[data-testid="query-builder-datasource-table"]').exists()).toBe(true)
            expect(wrapper.text()).toContain('Optical Encoder')

            await qbTab.trigger('keydown', { key: 'Home' })
            await nextTick()
            expect(collectionTab.attributes('aria-selected')).toBe('true')
            expect(document.activeElement).toBe(collectionTab.element)
        } finally {
            wrapper.unmount()
        }
    })
})

describe('Demo/LinkedTables.vue', () => {
    it('renders Customers and Invoices DataTables side by side with shared link bus', async () => {
        const wrapper = mount(DemoLinkedTablesPage, {
            props: {
                customersTable: makeCustomersPayload(),
                invoicesTable: makeInvoicesPayload(),
                customersTransport: createMockTransport<TableRow<CustomersCells>>(),
                invoicesTransport: createMockTransport<TableRow<InvoicesCells>>(),
            },
            global: {
                plugins: [
                    [VueQueryPlugin, { queryClient: createTestQueryClient() }],
                    [TabulaPlugin, { themes: DEMO_THEME_PRESETS }],
                ],
            },
        })
        await flushPromises()

        expect(wrapper.find('[data-testid="linked-customers-table"]').exists()).toBe(true)
        expect(wrapper.find('[data-testid="linked-invoices-table"]').exists()).toBe(true)
        expect(wrapper.text()).toContain('Analytical Engines Ltd')
        expect(wrapper.text()).toContain('INV-2026-001')

        wrapper.unmount()
    })
})

import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, nextTick } from 'vue'
import { TabulaPlugin, type TableInitialPayload, type TableRow } from '@tabula'
import {
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '@tabula/testing'
import DemoAnalyticsPage from '@/Pages/Demo/Analytics.vue'
import DemoImportExportPage from '@/Pages/Demo/ImportExport.vue'
import {
    DEMO_THEME_PRESETS,
    type DemoAnalyticsSummary,
    type DemoImportExportSummary,
    type DemoPersonaRole,
    type DemoSharedPageProps,
    type TabulaCellRecord,
} from '@/types/demo'
import type {
    AnalyticsAndIngestionOrdersTableCells,
    ImportExportOrdersTableCells,
    RelationshipsXlsxModesTableCells,
} from '@/types/tabula'

type AnalyticsCells = TabulaCellRecord<AnalyticsAndIngestionOrdersTableCells>
type ImportExportCells = TabulaCellRecord<ImportExportOrdersTableCells>
type XlsxModesCells = TabulaCellRecord<RelationshipsXlsxModesTableCells>

const inertiaMocks = vi.hoisted(() => ({
    page: {
        url: '/demo/analytics',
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

function makeAnalyticsPayload(): TableInitialPayload<AnalyticsCells> {
    return createTablePayload<AnalyticsCells>({
        schema: {
            name: 'analytics_orders',
            inertia_prop: 'analyticsTable',
            url_param_prefix: 'analytics',
            transport: 'tanstack-query',
            pagination_mode: 'offset',
            per_page_options: [10, 25],
            default_per_page: 10,
        },
        columns: [
            createColumnSchema({ key: 'order_number', label: 'Order #', sortable: true }),
            createColumnSchema({ key: 'customer_name', label: 'Customer', sortable: true }),
            createColumnSchema({ key: 'documents', label: 'Documents' }),
            createColumnSchema({ key: 'amount_cents', label: 'Amount', sortable: true }),
        ],
        data: [
            createTableRow<AnalyticsCells>({
                _key: '1',
                cells: {
                    order_number: 'ORD-9001',
                    customer_name: 'Ada Lovelace',
                    team_name: 'Core',
                    status: 'completed',
                    category: 'electronics',
                    currency: 'USD',
                    amount_cents: 64000,
                    items_count: 3,
                    documents: null,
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
            page: '/demo/analytics',
            get: '/demo/analytics/data',
            set: null,
            action: null,
        },
    })
}

function makeImportExportPayload(): TableInitialPayload<ImportExportCells> {
    return createTablePayload<ImportExportCells>({
        schema: {
            name: 'import_export_orders',
            inertia_prop: 'importExportTable',
            url_param_prefix: 'import_export',
            transport: 'tanstack-query',
            pagination_mode: 'offset',
            per_page_options: [10, 25],
            default_per_page: 10,
            capabilities: {
                exports: true,
                imports: true,
            },
        },
        columns: [
            createColumnSchema({ key: 'order_number', label: 'Order #', sortable: true }),
            createColumnSchema({ key: 'customer_name', label: 'Customer', sortable: true }),
            createColumnSchema({ key: 'status', label: 'Status', sortable: true }),
            createColumnSchema({ key: 'amount_cents', label: 'Amount', sortable: true }),
        ],
        data: [
            createTableRow<ImportExportCells>({
                _key: '2',
                cells: {
                    order_number: 'ORD-9102',
                    customer_name: 'Grace Hopper',
                    team_name: 'Ops',
                    status: 'processing',
                    category: 'software',
                    items_count: 2,
                    amount_cents: 29000,
                    currency: 'USD',
                    shipped_at: null,
                    ordered_at: '2026-11-14T10:00:00Z',
                    notes: 'Sample note',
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
            page: '/demo/import-export',
            get: '/demo/import-export/data',
            set: '/demo/import-export/data',
            action: '/demo/import-export/action',
        },
    })
}

function makeXlsxModesPayload(): TableInitialPayload<XlsxModesCells> {
    return createTablePayload<XlsxModesCells>({
        schema: {
            name: 'relationships_xlsx_modes',
            inertia_prop: 'relationshipsXlsxModesTable',
            url_param_prefix: 'xlsx_modes',
            transport: 'tanstack-query',
            pagination_mode: 'offset',
            per_page_options: [10],
            default_per_page: 10,
        },
        columns: [
            createColumnSchema({ key: 'order_number', label: 'Order #' }),
            createColumnSchema({ key: 'customer_name', label: 'Customer' }),
        ],
        data: [],
        state: { page: 1, per_page: 10 },
        meta: {
            mode: 'offset',
            current_page: 1,
            per_page: 10,
            total: 0,
            last_page: 1,
            from: null,
            to: null,
            has_more: false,
            has_previous: false,
        },
        endpoints: {
            page: '/demo/relationships/xlsx-modes',
            get: '/demo/relationships/xlsx-modes/data',
            set: null,
            action: null,
        },
    })
}

describe('Demo/Analytics.vue', () => {
    beforeEach(() => {
        window.history.replaceState({}, '', '/demo/analytics')
        inertiaMocks.page.url = '/demo/analytics'
        inertiaMocks.page.props.demoPersona = {
            role: 'manager',
            name: 'Manager User',
            email: 'manager@tabula.test',
        }
        inertiaMocks.reload.mockReset()
    })

    it('renders analytics_orders, attachment persona banner, period comparison guide, and refreshes analyticsSummary', async () => {
        const analyticsSummary: DemoAnalyticsSummary = {
            seeded_documents_orders_count: 14,
            seeded_documents_files_count: 28,
        }

        const wrapper = mount(DemoAnalyticsPage, {
            props: {
                analyticsTable: makeAnalyticsPayload(),
                analyticsSummary,
                transport: createMockTransport<TableRow<AnalyticsCells>>(),
            },
            global: {
                plugins: [
                    [VueQueryPlugin, { queryClient: createTestQueryClient() }],
                    [TabulaPlugin, { themes: DEMO_THEME_PRESETS }],
                ],
            },
        })
        await flushPromises()

        expect(wrapper.find('[data-tabula-table="analytics_orders"]').exists()).toBe(true)
        expect(wrapper.get('[data-testid="analytics-persona-banner"]').text()).toContain(
            'Attachment Upload & Delete Enabled',
        )
        expect(wrapper.find('[data-testid="analytics-summary"]').exists()).toBe(true)
        expect(wrapper.get('[data-testid="seeded-documents-orders-count"]').text()).toContain('14')
        expect(wrapper.get('[data-testid="seeded-documents-files-count"]').text()).toContain('28')
        expect(wrapper.find('[data-testid="period-comparison-guide-card"]').exists()).toBe(true)

        await wrapper.get('[data-testid="refresh-analytics-summary-btn"]').trigger('click')
        expect(inertiaMocks.reload).toHaveBeenCalledWith(
            expect.objectContaining({
                only: ['analyticsSummary'],
            }),
        )

        wrapper.unmount()
    })

    it('shows read-only attachment scope when viewer persona is active', async () => {
        inertiaMocks.page.props.demoPersona = {
            role: 'viewer',
            name: 'Viewer User',
            email: 'viewer@tabula.test',
        }

        const wrapper = mount(DemoAnalyticsPage, {
            props: {
                analyticsTable: makeAnalyticsPayload(),
                analyticsSummary: {
                    seeded_documents_orders_count: 0,
                    seeded_documents_files_count: 0,
                },
                transport: createMockTransport<TableRow<AnalyticsCells>>(),
            },
            global: {
                plugins: [
                    [VueQueryPlugin, { queryClient: createTestQueryClient() }],
                    [TabulaPlugin, { themes: DEMO_THEME_PRESETS }],
                ],
            },
        })
        await flushPromises()

        expect(wrapper.get('[data-testid="analytics-persona-banner"]').text()).toContain(
            'Read / Download Preview Scope',
        )

        wrapper.unmount()
    })
})

describe('Demo/ImportExport.vue (ERP ingestion & sample CSV helpers)', () => {
    beforeEach(() => {
        vi.useFakeTimers()
        window.history.replaceState({}, '', '/demo/import-export')
        inertiaMocks.page.url = '/demo/import-export'
    })

    afterEach(() => {
        vi.useRealTimers()
        vi.restoreAllMocks()
        vi.unstubAllGlobals()
    })

    const sampleImportSummary: DemoImportExportSummary = {
        mapping_profiles: [
            {
                id: 'prof-1',
                name: 'ERP Orders Drop-In',
                description: 'Standard ERP columns mapping',
                visibility: 'team',
                match_mode: 'header',
                is_default: true,
                created_at: '2026-11-10T10:00:00Z',
            },
        ],
        ingestion_pipeline: {
            pipeline_key: 'analytics_orders_erp_dropin',
            driver: 'filesystem',
            disk: 'local',
            inbox: 'tabula/inbox',
            processed: 'tabula/processed',
            failed: 'tabula/failed',
            patterns: ['*.csv', '*.xlsx'],
            profile_id: 'prof-1',
            command: 'php artisan tabula:ingest analytics_orders_erp_dropin',
        },
    }

    it('copies sample ERP CSV, downloads CSV blob, and clears helper notice timers on unmount', async () => {
        const writeTextMock = vi.fn().mockResolvedValue(undefined)
        vi.stubGlobal('navigator', { clipboard: { writeText: writeTextMock } })

        const createObjectUrlMock = vi
            .spyOn(URL, 'createObjectURL')
            .mockReturnValue('blob:mock-erp-csv')
        const revokeObjectUrlMock = vi
            .spyOn(URL, 'revokeObjectURL')
            .mockImplementation(() => undefined)

        const clearTimeoutSpy = vi.spyOn(globalThis, 'clearTimeout')

        const wrapper = mount(DemoImportExportPage, {
            props: {
                importExportTable: makeImportExportPayload(),
                relationshipsXlsxModesTable: makeXlsxModesPayload(),
                importSummary: sampleImportSummary,
                transport: createMockTransport<TableRow<ImportExportCells>>(),
                xlsxModesTransport: createMockTransport<TableRow<XlsxModesCells>>(),
            },
            global: {
                plugins: [
                    [VueQueryPlugin, { queryClient: createTestQueryClient() }],
                    [TabulaPlugin, { themes: DEMO_THEME_PRESETS }],
                ],
            },
        })
        await flushPromises()

        await wrapper.get('[data-testid="copy-erp-sample-csv"]').trigger('click')
        await flushPromises()
        expect(writeTextMock).toHaveBeenCalledTimes(1)
        expect(wrapper.get('[data-testid="copy-erp-sample-csv"]').text()).toBe('Copied CSV')

        await wrapper.get('[data-testid="download-erp-sample-csv"]').trigger('click')
        await nextTick()
        expect(createObjectUrlMock).toHaveBeenCalledTimes(1)
        expect(revokeObjectUrlMock).toHaveBeenCalledWith('blob:mock-erp-csv')

        // Open details section and verify fallback notice when clipboard API is absent
        vi.stubGlobal('navigator', {})
        await wrapper.get('[data-testid="copy-erp-sample-csv"]').trigger('click')
        await flushPromises()
        expect(wrapper.get('[data-testid="import-helper-notice"]').text()).toContain(
            'Clipboard API is unavailable',
        )

        wrapper.unmount()
        expect(clearTimeoutSpy).toHaveBeenCalled()
    })
})

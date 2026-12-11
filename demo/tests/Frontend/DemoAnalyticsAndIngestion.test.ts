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
import AnalyticsAndIngestionPage from '@/Pages/Demo/AnalyticsAndIngestion.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import {
    DEMO_THEME_PRESETS,
    type DemoAnalyticsAndIngestionSummary,
    type DemoPersonaRole,
    type DemoSharedPageProps,
    type TabulaCellRecord,
} from '@/types/demo'
import type { AnalyticsAndIngestionOrdersTableCells } from '@/types/tabula'

type AnalyticsCells = TabulaCellRecord<AnalyticsAndIngestionOrdersTableCells>

const inertiaMocks = vi.hoisted(() => ({
    page: {
        url: '/demo/analytics-and-ingestion',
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
        post: vi.fn(),
        get: vi.fn(),
        replace: vi.fn(),
        push: vi.fn(),
        reload: inertiaMocks.reload,
        on: vi.fn(() => vi.fn()),
    },
}))

function makeAnalyticsPayload(): TableInitialPayload<AnalyticsCells> {
    return createTablePayload<AnalyticsCells>({
        schema: {
            name: 'analytics_ingestion_orders',
            inertia_prop: 'analyticsIngestionTable',
            url_param_prefix: 'analytics_ingest',
            transport: 'tanstack-query',
            pagination_mode: 'offset',
            per_page_options: [10, 25, 50],
            default_per_page: 10,
            capabilities: {
                imports: true,
                period_comparison: true,
            },
        },
        columns: [
            createColumnSchema({ key: 'order_number', label: 'Order #', sortable: true }),
            createColumnSchema({ key: 'customer_name', label: 'Customer', sortable: true }),
            createColumnSchema({ key: 'amount_cents', label: 'Amount', sortable: true }),
            createColumnSchema({ key: 'documents', label: 'Documents', sortable: false }),
        ],
        data: [
            createTableRow<AnalyticsCells>({
                _key: '201',
                cells: {
                    order_number: 'ORD-2026-4101',
                    customer_name: 'Grace Hopper',
                    team_name: 'Core Platform',
                    status: 'completed',
                    category: 'software',
                    currency: 'USD',
                    amount_cents: 128500,
                    items_count: 4,
                    documents: null,
                    ordered_at: '2026-12-01T10:00:00Z',
                },
            }),
        ],
        endpoints: {
            page: '/demo/analytics-and-ingestion',
            get: '/demo/analytics-and-ingestion/data',
            set: '/demo/analytics-and-ingestion/set',
            action: '/demo/analytics-and-ingestion/action',
            import: '/demo/analytics-and-ingestion/import',
            import_preview: '/demo/analytics-and-ingestion/import/preview',
            import_template: '/demo/analytics-and-ingestion/import/template',
        },
    })
}

const SAMPLE_SUMMARY: DemoAnalyticsAndIngestionSummary = {
    seeded_documents_orders_count: 6,
    seeded_documents_files_count: 11,
    mapping_profiles: [
        {
            id: 'prof-1',
            name: 'ERP Orders Standard CSV',
            description: 'Maps ERP export headers with trim & uppercase transforms.',
            visibility: 'team',
            match_mode: 'upsert',
            is_default: true,
            created_at: '2026-12-01T09:00:00Z',
        },
    ],
    ingestion_pipeline: {
        pipeline_key: 'analytics_orders_erp_dropin',
        driver: 'filesystem',
        disk: 'local',
        inbox: 'tabula/demo-ingestion/inbox',
        processed: 'tabula/demo-ingestion/processed',
        failed: 'tabula/demo-ingestion/failed',
        patterns: ['*.csv', '*.xlsx'],
        profile_id: 'preset:erp_orders_csv',
        command: 'php artisan tabula:run-import-ingestion --table=analytics_ingestion_orders --dry-run',
    },
}

function mountAnalyticsPage(analyticsSummary?: DemoAnalyticsAndIngestionSummary) {
    const queryClient = new QueryClient({
        defaultOptions: {
            queries: {
                staleTime: 30_000,
                retry: false,
                gcTime: Infinity,
                refetchOnWindowFocus: false,
            },
        },
    })

    return mount(AnalyticsAndIngestionPage, {
        props: {
            analyticsIngestionTable: makeAnalyticsPayload(),
            ...(analyticsSummary !== undefined ? { analyticsSummary } : {}),
            transport: createMockTransport<TableRow<AnalyticsCells>>(),
        },
        global: {
            plugins: [
                [VueQueryPlugin, { queryClient }],
                [TabulaPlugin, { themes: DEMO_THEME_PRESETS }],
            ],
        },
    })
}

describe('Demo/AnalyticsAndIngestion.vue', () => {
    const originalClipboard = Object.getOwnPropertyDescriptor(navigator, 'clipboard')

    beforeEach(() => {
        window.history.replaceState({}, '', '/demo/analytics-and-ingestion')
        inertiaMocks.page.props = {
            appName: 'Tabula Showcase',
            demoPersona: {
                role: 'manager',
                name: 'Manager User',
                email: 'manager@tabula.test',
            },
        }
        inertiaMocks.reload.mockReset()
        inertiaMocks.reload.mockImplementation((options?: { onFinish?: () => void }) => {
            options?.onFinish?.()
        })
    })

    afterEach(() => {
        vi.useRealTimers()
        vi.restoreAllMocks()
        if (originalClipboard) {
            Object.defineProperty(navigator, 'clipboard', originalClipboard)
        } else {
            Reflect.deleteProperty(navigator, 'clipboard')
        }
    })

    it('renders checklist, persona banner, attachments/comparison/ingestion summary cards, and DataTable', async () => {
        const wrapper = mountAnalyticsPage(SAMPLE_SUMMARY)
        await flushPromises()

        try {
            expect(wrapper.text()).toContain('Inline Attachments, Period Comparison & Import Pipelines')
            expect(wrapper.find('[data-tabula-table="analytics_ingestion_orders"]').exists()).toBe(true)

            const checklist = wrapper.get('[data-testid="demo-feature-checklist"]')
            const toggle = checklist.get('[data-testid="demo-feature-checklist-toggle"]')
            expect(toggle.attributes('aria-expanded')).toBe('false')
            await toggle.trigger('click')
            const panel = checklist.get('[data-testid="demo-feature-checklist-panel"]')
            for (const group of DEMO_PAGE_FEATURES.analyticsAndIngestion) {
                expect(panel.text()).toContain(group.category)
            }

            const banner = wrapper.get('[data-testid="analytics-ingestion-persona-banner"]')
            expect(banner.text()).toContain('manager')
            expect(banner.text()).toContain('Upload, Profile & Import Enabled')

            const summary = wrapper.get('[data-testid="analytics-ingestion-summary"]')
            expect(summary.get('[data-testid="seeded-documents-orders-count"]').text()).toBe('6')
            expect(summary.get('[data-testid="seeded-documents-files-count"]').text()).toBe('11')
            expect(summary.get('[data-testid="period-comparison-guide-card"]').text()).toContain(
                'Period-over-Period Comparison Overlay',
            )

            const pipelineCard = summary.get('[data-testid="ingestion-pipeline-card"]')
            expect(pipelineCard.text()).toContain('ERP Orders Standard CSV')
            expect(pipelineCard.text()).toContain('analytics_orders_erp_dropin')
            expect(pipelineCard.text()).toContain('tabula:run-import-ingestion')

            await banner.get('[data-testid="refresh-analytics-summary-btn"]').trigger('click')
            expect(inertiaMocks.reload).toHaveBeenCalledWith(
                expect.objectContaining({
                    only: ['analyticsSummary'],
                }),
            )
        } finally {
            wrapper.unmount()
        }
    })

    it('copies sample ERP CSV with timer cleanup on unmount and downloads CSV via Blob', async () => {
        const writeText = vi.fn().mockResolvedValue(undefined)
        Object.defineProperty(navigator, 'clipboard', {
            configurable: true,
            value: { writeText },
        })
        vi.useFakeTimers()

        const createObjectURL = vi.spyOn(URL, 'createObjectURL').mockReturnValue('blob:mock-erp-csv')
        const revokeObjectURL = vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => {})
        const anchorClick = vi
            .spyOn(HTMLAnchorElement.prototype, 'click')
            .mockImplementation(() => {})

        const wrapper = mountAnalyticsPage(SAMPLE_SUMMARY)
        await flushPromises()

        const copyBtn = wrapper.get('[data-testid="copy-erp-sample-csv"]')
        expect(copyBtn.text()).toBe('Copy CSV')

        await copyBtn.trigger('click')
        await flushPromises()
        expect(writeText).toHaveBeenCalledWith(
            expect.stringContaining('ERP Order #,Account Name,Billing Email'),
        )
        expect(copyBtn.text()).toBe('Copied CSV')

        vi.advanceTimersByTime(1800)
        await nextTick()
        expect(copyBtn.text()).toBe('Copy CSV')

        await wrapper.get('[data-testid="download-erp-sample-csv"]').trigger('click')
        expect(createObjectURL).toHaveBeenCalledTimes(1)
        expect(anchorClick).toHaveBeenCalledTimes(1)
        expect(revokeObjectURL).toHaveBeenCalledWith('blob:mock-erp-csv')

        // Re-trigger copy and unmount early to verify onScopeDispose clears timeout
        await copyBtn.trigger('click')
        await flushPromises()
        expect(vi.getTimerCount()).toBeGreaterThan(0)

        wrapper.unmount()
        expect(vi.getTimerCount()).toBe(0)
    })

    it('handles missing clipboard API gracefully and displays Read / Preview Scope for guest persona', async () => {
        inertiaMocks.page.props.demoPersona = {
            role: 'guest',
            name: 'Guest Visitor',
            email: null,
        }
        Object.defineProperty(navigator, 'clipboard', {
            configurable: true,
            value: undefined,
        })

        const wrapper = mountAnalyticsPage()
        await flushPromises()

        try {
            const banner = wrapper.get('[data-testid="analytics-ingestion-persona-banner"]')
            expect(banner.text()).toContain('Read / Preview Scope')

            await wrapper.get('[data-testid="copy-erp-sample-csv"]').trigger('click')
            await flushPromises()
            expect(wrapper.get('[data-testid="analytics-helper-notice"]').text()).toContain(
                'Clipboard API is unavailable',
            )
        } finally {
            wrapper.unmount()
        }
    })
})

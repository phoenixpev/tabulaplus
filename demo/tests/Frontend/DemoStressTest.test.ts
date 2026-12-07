import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, nextTick } from 'vue'
import {
    TabulaPlugin,
    type TableDebugTelemetry,
    type TableInitialPayload,
    type TableRow,
} from '@tabula'
import {
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '@tabula/testing'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import StressTestPage from '@/Pages/Demo/StressTest.vue'
import type {
    DemoStressBenchmarkReport,
    DemoStressConfigState,
    DemoStressDatasetStats,
    TabulaCellRecord,
} from '@/types/demo'
import type { StressShipmentsTableCells } from '@/types/tabula'

type StressCells = TabulaCellRecord<StressShipmentsTableCells>

const inertiaMocks = vi.hoisted(() => ({
    post: vi.fn(),
    get: vi.fn(),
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
    router: {
        post: inertiaMocks.post,
        get: inertiaMocks.get,
        replace: inertiaMocks.replace,
        push: inertiaMocks.push,
        reload: inertiaMocks.reload,
    },
}))

const DEFAULT_CONFIG: DemoStressConfigState = {
    pagination_mode: 'cursor',
    count_strategy: 'capped',
    allowed_pagination_modes: ['cursor', 'simple', 'offset'],
    allowed_count_strategies: ['capped', 'estimated', 'cached', 'exact'],
}

const MILLION_SCALE_STATS: DemoStressDatasetStats = {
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
    db_size_bytes: 1_342_177_280, // 1.25 GB
}

const UNMIGRATED_STATS: DemoStressDatasetStats = {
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

const SAMPLE_BENCHMARK_REPORT: DemoStressBenchmarkReport = {
    ran_at: '2026-12-07T01:20:00+00:00',
    total_duration_ms: 42.15,
    total_queries: 31,
    benchmarks: [
        {
            key: 'cursor_first_page',
            label: 'First Page (Cursor)',
            description: 'Keyset pagination (id DESC, perPage=25) with 5 eager-loaded relations.',
            duration_ms: 8.42,
            query_count: 8,
            rows_returned: 25,
        },
        {
            key: 'filtered_multi_column',
            label: 'Filtered Multi-Column',
            description: 'Composite index scan for status=in_transit, priority=express, is_insured=true.',
            duration_ms: 7.15,
            query_count: 8,
            rows_returned: 25,
        },
        {
            key: 'prefix_reference_search',
            label: 'Prefix Reference Search',
            description: "Starts-with index range search on reference_code='SHP-0000'.",
            duration_ms: 4.91,
            query_count: 7,
            rows_returned: 25,
        },
        {
            key: 'sorted_high_value',
            label: 'High-Value Sorted',
            description: 'Reverse index scan ordered by declared_value_cents DESC.',
            duration_ms: 9.67,
            query_count: 8,
            rows_returned: 25,
        },
        {
            key: 'row_detail_hydration',
            label: 'Row Detail Hydration',
            description: 'Full ExpandableRow SlideOver hydration across all 7 relations.',
            duration_ms: 12.0,
            query_count: 8,
            rows_returned: 1,
        },
    ],
}

function makeShipmentRow(
    id: number,
    overrides: Partial<StressCells> = {},
): TableRow<StressCells> {
    return createTableRow<StressCells>(
        {
            _key: `tb1_stress_${id}`,
            cells: {
                id,
                reference_code: `SHP-${String(id).padStart(7, '0')}`,
                organization_name: `Global Freight ${id}`,
                region_code: 'NA-EAST',
                warehouse_code: 'WH-JFK',
                carrier_id: '1',
                status: 'in_transit',
                priority: 'express',
                declared_value_cents: 450_000,
                risk_score: 64,
                tags: ['cold-chain', 'vip-sla'],
                is_insured: true,
                customs_status: 'cleared',
                legs_count: 2,
                audit_notes_count: 1,
                dispatched_at: '2026-12-06T14:30:00Z',
                incoterms: 'CIF',
                ...overrides,
            },
        },
        id - 1,
    )
}

function makeStressPayload(
    rows: TableRow<StressCells>[],
    config: DemoStressConfigState = DEFAULT_CONFIG,
    overrides: { queryCount?: number; durationMs?: number } = {},
): TableInitialPayload<StressCells> {
    return createTablePayload<StressCells>({
        schema: {
            name: 'stress_shipments',
            inertia_prop: 'stressTable',
            url_param_prefix: 'stress',
            transport: 'tanstack-query',
            pagination_mode: config.pagination_mode,
            count_strategy: config.count_strategy,
            per_page_options: [15, 25, 50, 100],
            default_per_page: 25,
            default_sort: [{ column: 'id', direction: 'desc' }],
            capabilities: {
                multi_sort: true,
                max_sort_columns: 3,
                row_selection: true,
                select_all_matching: true,
                row_expanding: true,
                exports: true,
            },
        },
        columns: [
            createColumnSchema({ key: 'id', label: 'ID', sortable: true }),
            createColumnSchema({ key: 'reference_code', label: 'Reference', sortable: true, searchable: true }),
            createColumnSchema({ key: 'organization_name', label: 'Organization' }),
            createColumnSchema({ key: 'status', label: 'Status', sortable: true }),
            createColumnSchema({ key: 'priority', label: 'Priority', sortable: true }),
            createColumnSchema({ key: 'declared_value_cents', label: 'Declared Value', sortable: true }),
        ],
        data: rows,
        state: {
            per_page: 25,
            sort: [{ column: 'id', direction: 'desc' }],
        },
        meta:
            config.pagination_mode === 'cursor'
                ? {
                      mode: 'cursor',
                      per_page: 25,
                      total: null,
                      next_cursor: rows.length > 0 ? 'cursor-next-1049975' : null,
                      prev_cursor: null,
                      has_more: rows.length > 0,
                      has_previous: false,
                  }
                : config.pagination_mode === 'simple'
                  ? {
                        mode: 'simple',
                        current_page: 1,
                        per_page: 25,
                        from: rows.length > 0 ? 1 : 0,
                        to: rows.length,
                        has_more: rows.length > 0,
                        has_previous: false,
                    }
                  : {
                        mode: 'offset',
                        current_page: 1,
                        per_page: 25,
                        total: rows.length,
                        last_page: 1,
                        from: rows.length > 0 ? 1 : 0,
                        to: rows.length,
                        has_more: false,
                        has_previous: false,
                    },
        endpoints: {
            page: '/demo/stress-test',
            get: '/demo/stress-test/shipments',
            set: '/demo/stress-test/shipments/set',
            action: '/demo/stress-test/shipments/action',
        },
        debug: {
            query_count: overrides.queryCount ?? 8,
            duration_ms: overrides.durationMs ?? 6.45,
            sql: ['SELECT * FROM "stress_shipments" ORDER BY "id" DESC LIMIT 26'],
        },
    })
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

describe('Demo/StressTest.vue', () => {
    beforeEach(() => {
        window.history.replaceState({}, '', '/demo/stress-test')
        document.cookie = 'XSRF-TOKEN=stress-xsrf-token'
        inertiaMocks.post.mockReset()
        inertiaMocks.get.mockReset()
        inertiaMocks.replace.mockReset()
        inertiaMocks.push.mockReset()
        inertiaMocks.reload.mockReset()
        inertiaMocks.post.mockImplementation((_url, _data, options?: { onFinish?: () => void }) => {
            options?.onFinish?.()
        })
    })

    afterEach(() => {
        vi.useRealTimers()
        vi.unstubAllGlobals()
    })

    it('renders 5.35M+ dataset stats cards, SQLite DB size, DataTable rows, and debug telemetry', async () => {
        const queryClient = createTestQueryClient()
        const payload = makeStressPayload([
            makeShipmentRow(1_050_000, { reference_code: 'SHP-1050000' }),
            makeShipmentRow(1_049_999, { reference_code: 'SHP-1049999' }),
        ])

        const wrapper = mount(StressTestPage, {
            props: {
                stressTable: payload,
                datasetStats: MILLION_SCALE_STATS,
                stressConfig: DEFAULT_CONFIG,
                seedCommand: 'php artisan demo:seed-stress --rows=1050000',
                transport: createMockTransport<TableRow<StressCells>>(),
            },
            global: {
                plugins: [[VueQueryPlugin, { queryClient }], TabulaPlugin],
            },
        })
        await flushPromises()

        try {
            expect(wrapper.find('[data-testid="stress-unseeded-banner"]').exists()).toBe(false)
            expect(wrapper.get('[data-testid="stress-scale-badge"]').text()).toContain('1M+ Scale Verified')

            const stats = wrapper.get('[data-testid="stress-dataset-stats"]')
            expect(stats.text()).toContain('5,355,406')
            expect(stats.text()).toContain('1,050,000')
            expect(stats.text()).toContain('1,029,000 active · 21,000 trashed')
            expect(stats.text()).toContain('2,100,000')
            expect(stats.text()).toContain('1,575,000')
            expect(stats.text()).toContain('367,500')
            expect(stats.text()).toContain('262,500')
            expect(stats.text()).toContain('1.25 GB')

            const telemetry = wrapper.get('[data-testid="stress-live-telemetry"]')
            expect(telemetry.text()).toContain('6.45 ms')
            expect(telemetry.text()).toContain('8')

            const table = wrapper.get('[data-tabula-table="stress_shipments"]')
            expect(table.text()).toContain('SHP-1050000')
            expect(table.text()).toContain('SHP-1049999')
            expect(table.get('[data-tabula-debug]').text()).toContain('queries: 8')
            expect(table.get('[data-tabula-debug]').text()).toContain('duration: 6.45ms')

            const checklist = wrapper.get('[data-testid="demo-feature-checklist"]')
            const toggle = checklist.get('[data-testid="demo-feature-checklist-toggle"]')
            expect(toggle.attributes('aria-expanded')).toBe('false')
            await toggle.trigger('click')
            const panel = checklist.get('[data-testid="demo-feature-checklist-panel"]')
            for (const group of DEMO_PAGE_FEATURES.stressTest) {
                expect(panel.text()).toContain(group.category)
            }
        } finally {
            wrapper.unmount()
        }
    })

    it('switches pagination_mode and count_strategy via router.post, invalidates QueryClient, and appends mode params on GET', async () => {
        const queryClient = createTestQueryClient()
        const removeQueriesSpy = vi.spyOn(queryClient, 'removeQueries')
        const page1Payload = makeStressPayload(
            [makeShipmentRow(1_050_000, { reference_code: 'SHP-1050000' })],
            DEFAULT_CONFIG,
            { queryCount: 8, durationMs: 5.12 },
        )
        const page2Payload = makeStressPayload(
            [makeShipmentRow(1_049_975, { reference_code: 'SHP-1049975' })],
            DEFAULT_CONFIG,
            { queryCount: 7, durationMs: 4.33 },
        )

        const fetchSpy = vi.fn<typeof fetch>().mockResolvedValue(
            new Response(JSON.stringify({ ...page2Payload, schema: null }), {
                status: 200,
                headers: { 'Content-Type': 'application/json' },
            }),
        )
        vi.stubGlobal('fetch', fetchSpy)

        const wrapper = mount(StressTestPage, {
            props: {
                stressTable: page1Payload,
                datasetStats: MILLION_SCALE_STATS,
                stressConfig: DEFAULT_CONFIG,
                seedCommand: 'php artisan demo:seed-stress --rows=1050000',
            },
            global: {
                plugins: [[VueQueryPlugin, { queryClient }], TabulaPlugin],
            },
        })
        await flushPromises()

        try {
            const controls = wrapper.get('[data-testid="stress-mode-controls"]')
            expect(
                controls
                    .get('button[data-stress-control="pagination_mode"][data-stress-value="cursor"]')
                    .attributes('aria-pressed'),
            ).toBe('true')
            expect(
                controls
                    .get('button[data-stress-control="count_strategy"][data-stress-value="capped"]')
                    .attributes('aria-pressed'),
            ).toBe('true')
            expect(wrapper.get('[data-testid="stress-mode-guidance"]').text()).toContain(
                'Sub-10ms O(log N) Path',
            )

            // Fetch next cursor page without mock transport -> httpClient appends mode params & updates live telemetry
            await wrapper.get('button[aria-label="Next"]').trigger('click')
            await flushPromises()

            expect(fetchSpy).toHaveBeenCalledTimes(1)
            const requestedUrl = String(fetchSpy.mock.calls[0]?.[0])
            expect(requestedUrl).toContain('pagination_mode=cursor')
            expect(requestedUrl).toContain('count_strategy=capped')
            expect(requestedUrl).toContain('cursor=cursor-next-1049975')
            expect(wrapper.text()).toContain('SHP-1049975')
            expect(wrapper.get('[data-testid="stress-live-telemetry"]').text()).toContain('4.33 ms')
            expect(wrapper.get('[data-testid="stress-live-telemetry"]').text()).toContain('7')

            // Click already-active button -> no-op
            await controls
                .get('button[data-stress-control="pagination_mode"][data-stress-value="cursor"]')
                .trigger('click')
            expect(inertiaMocks.post).not.toHaveBeenCalled()

            // Switch to offset -> removes query cache & posts to /demo/stress-test/mode
            await controls
                .get('button[data-stress-control="pagination_mode"][data-stress-value="offset"]')
                .trigger('click')

            expect(removeQueriesSpy).toHaveBeenCalledWith({
                queryKey: ['/demo/stress-test/shipments'],
            })
            expect(inertiaMocks.post).toHaveBeenLastCalledWith(
                '/demo/stress-test/mode',
                {
                    pagination_mode: 'offset',
                    count_strategy: 'capped',
                },
                expect.objectContaining({
                    preserveScroll: true,
                }),
            )

            // Update props to offset + exact -> warning callout reflects full-scan alert
            await wrapper.setProps({
                stressConfig: {
                    ...DEFAULT_CONFIG,
                    pagination_mode: 'offset',
                    count_strategy: 'exact',
                },
                stressTable: makeStressPayload(
                    [makeShipmentRow(1_050_000)],
                    {
                        ...DEFAULT_CONFIG,
                        pagination_mode: 'offset',
                        count_strategy: 'exact',
                    },
                ),
            })
            await flushPromises()

            expect(wrapper.get('[data-testid="stress-mode-guidance"]').text()).toContain(
                'Full-Scan Alert (Offset + Exact)',
            )
            expect(
                controls
                    .get('button[data-stress-control="count_strategy"][data-stress-value="exact"]')
                    .attributes('aria-pressed'),
            ).toBe('true')
        } finally {
            wrapper.unmount()
        }
    })

    it('executes POST /demo/stress-test/benchmark, renders all 5 workloads, and handles server errors cleanly', async () => {
        const queryClient = createTestQueryClient()
        const payload = makeStressPayload([makeShipmentRow(1_050_000)])

        const fetchSpy = vi
            .fn<typeof fetch>()
            .mockResolvedValueOnce(
                new Response(JSON.stringify(SAMPLE_BENCHMARK_REPORT), {
                    status: 200,
                    headers: { 'Content-Type': 'application/json' },
                }),
            )
            .mockResolvedValueOnce(
                new Response(
                    JSON.stringify({ message: 'Stress connection busy.' }),
                    {
                        status: 500,
                        headers: { 'Content-Type': 'application/json' },
                    },
                ),
            )
        vi.stubGlobal('fetch', fetchSpy)

        const wrapper = mount(StressTestPage, {
            props: {
                stressTable: payload,
                datasetStats: MILLION_SCALE_STATS,
                stressConfig: DEFAULT_CONFIG,
                seedCommand: 'php artisan demo:seed-stress --rows=1050000',
                transport: createMockTransport<TableRow<StressCells>>(),
            },
            global: {
                plugins: [[VueQueryPlugin, { queryClient }], TabulaPlugin],
            },
        })
        await flushPromises()

        try {
            const runBtn = wrapper.get('[data-testid="run-stress-benchmark"]')
            expect(runBtn.attributes('disabled')).toBeUndefined()

            await runBtn.trigger('click')
            await flushPromises()

            expect(fetchSpy).toHaveBeenCalledWith(
                '/demo/stress-test/benchmark',
                expect.objectContaining({
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: expect.objectContaining({
                        Accept: 'application/json',
                        'X-XSRF-TOKEN': 'stress-xsrf-token',
                    }),
                }),
            )

            const results = wrapper.get('[data-testid="stress-benchmark-results"]')
            expect(results.text()).toContain('42.15 ms')
            expect(results.text()).toContain('31')
            expect(results.text()).toContain('2026-12-07T01:20:00+00:00')

            for (const item of SAMPLE_BENCHMARK_REPORT.benchmarks) {
                const card = results.get(`[data-benchmark-key="${item.key}"]`)
                expect(card.text()).toContain(item.label)
                expect(card.text()).toContain(`${item.query_count} SQL`)
                expect(card.text()).toContain(`${item.rows_returned} row`)
            }

            // Second run returns 500 -> error banner displays message
            await runBtn.trigger('click')
            await flushPromises()

            const errorAlert = wrapper.get('[data-testid="stress-benchmark-error"]')
            expect(errorAlert.attributes('role')).toBe('alert')
            expect(errorAlert.text()).toContain('Stress connection busy.')
        } finally {
            wrapper.unmount()
        }
    })

    it('renders unseeded setup banner with clipboard copy and disables benchmark when unmigrated or empty', async () => {
        const originalClipboard = Object.getOwnPropertyDescriptor(navigator, 'clipboard')
        const writeText = vi.fn().mockResolvedValue(undefined)
        Object.defineProperty(navigator, 'clipboard', {
            configurable: true,
            value: { writeText },
        })
        vi.useFakeTimers()

        const queryClient = createTestQueryClient()
        const wrapper = mount(StressTestPage, {
            props: {
                stressTable: null,
                datasetStats: UNMIGRATED_STATS,
                stressConfig: DEFAULT_CONFIG,
                seedCommand: 'php artisan demo:seed-stress --rows=1050000',
            },
            global: {
                plugins: [[VueQueryPlugin, { queryClient }], TabulaPlugin],
            },
        })
        await flushPromises()

        try {
            const banner = wrapper.get('[data-testid="stress-unseeded-banner"]')
            expect(banner.text()).toContain('php artisan demo:seed-stress --rows=1050000')
            expect(wrapper.get('[data-testid="stress-scale-badge"]').text()).toContain('Awaiting Seed')
            expect(wrapper.get('[data-testid="stress-dataset-stats"]').text()).toContain('in-memory')

            const copyBtn = wrapper.get('[data-testid="copy-seed-command"]')
            expect(copyBtn.text()).toBe('Copy Seed Command')
            await copyBtn.trigger('click')
            await flushPromises()
            expect(writeText).toHaveBeenCalledWith('php artisan demo:seed-stress --rows=1050000')
            expect(copyBtn.text()).toBe('Copied command')

            vi.advanceTimersByTime(1800)
            await nextTick()
            expect(copyBtn.text()).toBe('Copy Seed Command')

            const runBtn = wrapper.get('[data-testid="run-stress-benchmark"]')
            expect(runBtn.attributes('disabled')).toBeDefined()
            expect(wrapper.find('[data-testid="stress-table-not-ready"]').exists()).toBe(true)
            expect(wrapper.find('[data-tabula-table="stress_shipments"]').exists()).toBe(false)

            // Migrated with 0 rows -> shows DataTable, still keeps unseeded banner and disabled benchmark
            await wrapper.setProps({
                datasetStats: {
                    ...UNMIGRATED_STATS,
                    ready: true,
                    seeded: false,
                },
                stressTable: makeStressPayload([]),
                transport: createMockTransport<TableRow<StressCells>>(),
            })
            await flushPromises()

            expect(wrapper.find('[data-testid="stress-unseeded-banner"]').exists()).toBe(true)
            expect(wrapper.find('[data-testid="stress-table-not-ready"]').exists()).toBe(false)
            expect(wrapper.find('[data-tabula-table="stress_shipments"]').exists()).toBe(true)
            expect(wrapper.get('[data-testid="run-stress-benchmark"]').attributes('disabled')).toBeDefined()
        } finally {
            vi.useRealTimers()
            if (originalClipboard) {
                Object.defineProperty(navigator, 'clipboard', originalClipboard)
            } else {
                Reflect.deleteProperty(navigator, 'clipboard')
            }
            wrapper.unmount()
        }
    })

    it('rejects malformed HTTP 200 benchmark payloads without throwing or rendering results', async () => {
        const queryClient = createTestQueryClient()
        const payload = makeStressPayload([makeShipmentRow(1_050_000)])
        const malformedPayloads: unknown[] = [
            { ok: true },
            {
                ran_at: SAMPLE_BENCHMARK_REPORT.ran_at,
                total_queries: 31,
                benchmarks: SAMPLE_BENCHMARK_REPORT.benchmarks,
            },
            {
                ...SAMPLE_BENCHMARK_REPORT,
                benchmarks: 'not-an-array',
            },
            {
                ...SAMPLE_BENCHMARK_REPORT,
                benchmarks: [
                    {
                        ...SAMPLE_BENCHMARK_REPORT.benchmarks[0],
                        duration_ms: 'bad',
                    },
                ],
            },
            null,
        ]

        const fetchSpy = vi.fn<typeof fetch>()
        for (const malformed of malformedPayloads) {
            fetchSpy.mockResolvedValueOnce(
                new Response(JSON.stringify(malformed), {
                    status: 200,
                    headers: { 'Content-Type': 'application/json' },
                }),
            )
        }
        vi.stubGlobal('fetch', fetchSpy)

        const wrapper = mount(StressTestPage, {
            props: {
                stressTable: payload,
                datasetStats: MILLION_SCALE_STATS,
                stressConfig: DEFAULT_CONFIG,
                seedCommand: 'php artisan demo:seed-stress --rows=1050000',
                transport: createMockTransport<TableRow<StressCells>>(),
            },
            global: {
                plugins: [[VueQueryPlugin, { queryClient }], TabulaPlugin],
            },
        })
        await flushPromises()

        try {
            const runBtn = wrapper.get('[data-testid="run-stress-benchmark"]')

            for (let index = 0; index < malformedPayloads.length; index += 1) {
                await runBtn.trigger('click')
                await flushPromises()

                const errorAlert = wrapper.get('[data-testid="stress-benchmark-error"]')
                expect(errorAlert.attributes('role')).toBe('alert')
                expect(errorAlert.text()).toContain('Invalid benchmark response payload.')
                expect(wrapper.find('[data-testid="stress-benchmark-results"]').exists()).toBe(false)
            }
        } finally {
            wrapper.unmount()
        }
    })

    it('guards live telemetry rendering against malformed debug payloads in initial and refreshed responses', async () => {
        const queryClient = createTestQueryClient()
        const initialInvalidPayload: TableInitialPayload<StressCells> = {
            ...makeStressPayload([makeShipmentRow(1_050_000)]),
            debug: {
                duration_ms: null,
                query_count: 'bad',
            } as unknown as TableDebugTelemetry,
        }

        const wrapper = mount(StressTestPage, {
            props: {
                stressTable: initialInvalidPayload,
                datasetStats: MILLION_SCALE_STATS,
                stressConfig: DEFAULT_CONFIG,
                seedCommand: 'php artisan demo:seed-stress --rows=1050000',
                transport: createMockTransport<TableRow<StressCells>>(),
            },
            global: {
                plugins: [[VueQueryPlugin, { queryClient }], TabulaPlugin],
            },
        })
        await flushPromises()

        try {
            expect(wrapper.find('[data-testid="stress-live-telemetry"]').exists()).toBe(false)

            // Updated initial prop with non-numeric duration_ms and valid query_count preserves SQL count only
            const partialInvalidPayload: TableInitialPayload<StressCells> = {
                ...makeStressPayload([makeShipmentRow(1_049_999)]),
                debug: {
                    duration_ms: 'NaN',
                    query_count: 5,
                } as unknown as TableDebugTelemetry,
            }

            await wrapper.setProps({ stressTable: partialInvalidPayload })
            await flushPromises()

            const telemetryAfterProp = wrapper.get('[data-testid="stress-live-telemetry"]')
            expect(telemetryAfterProp.text()).not.toContain('last query')
            expect(telemetryAfterProp.text()).toContain('SQL: 5')
        } finally {
            wrapper.unmount()
        }

        // Also verify refreshed GET payloads through tableOptions.httpClient
        const refreshQueryClient = createTestQueryClient()
        const page1Payload = makeStressPayload(
            [makeShipmentRow(1_050_000, { reference_code: 'SHP-1050000' })],
            DEFAULT_CONFIG,
            { queryCount: 8, durationMs: 6.45 },
        )
        const page2Base = makeStressPayload([makeShipmentRow(1_049_975, { reference_code: 'SHP-1049975' })])
        const page2Payload = {
            ...page2Base,
            schema: null,
            meta: {
                ...page2Base.meta,
                next_cursor: 'cursor-next-1049950',
                has_more: true,
            },
            debug: {
                duration_ms: 'NaN',
                query_count: 5,
            },
        }
        const page3Base = makeStressPayload([makeShipmentRow(1_049_950, { reference_code: 'SHP-1049950' })])
        const page3Payload = {
            ...page3Base,
            schema: null,
            debug: {
                duration_ms: null,
                query_count: 'bad',
            },
        }

        const fetchSpy = vi
            .fn<typeof fetch>()
            .mockResolvedValueOnce(
                new Response(JSON.stringify(page2Payload), {
                    status: 200,
                    headers: { 'Content-Type': 'application/json' },
                }),
            )
            .mockResolvedValueOnce(
                new Response(JSON.stringify(page3Payload), {
                    status: 200,
                    headers: { 'Content-Type': 'application/json' },
                }),
            )
        vi.stubGlobal('fetch', fetchSpy)

        const refreshWrapper = mount(StressTestPage, {
            props: {
                stressTable: page1Payload,
                datasetStats: MILLION_SCALE_STATS,
                stressConfig: DEFAULT_CONFIG,
                seedCommand: 'php artisan demo:seed-stress --rows=1050000',
            },
            global: {
                plugins: [[VueQueryPlugin, { queryClient: refreshQueryClient }], TabulaPlugin],
            },
        })
        await flushPromises()

        try {
            expect(refreshWrapper.get('[data-testid="stress-live-telemetry"]').text()).toContain('6.45 ms')

            await refreshWrapper.get('button[aria-label="Next"]').trigger('click')
            await flushPromises()

            const telemetryPage2 = refreshWrapper.get('[data-testid="stress-live-telemetry"]')
            expect(telemetryPage2.text()).not.toContain('last query')
            expect(telemetryPage2.text()).toContain('SQL: 5')

            await refreshWrapper.get('button[aria-label="Next"]').trigger('click')
            await flushPromises()

            expect(refreshWrapper.find('[data-testid="stress-live-telemetry"]').exists()).toBe(false)
        } finally {
            refreshWrapper.unmount()
        }
    })
})

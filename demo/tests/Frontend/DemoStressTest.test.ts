import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, nextTick } from 'vue'
import {
    TabulaPlugin,
    type FilterValue,
    type TableInitialPayload,
    type TableRow,
} from '@tabula'
import {
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '@tabula/testing'
import {
    cleanActiveFilters,
    isEmptyFilterValue,
    isValidExplainResponse,
} from '@/components/stress/stressGuards'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import ScaleChaosLabPage from '@/Pages/Demo/Scale/ChaosLab.vue'
import ScaleVirtualizedPage from '@/Pages/Demo/Scale/Virtualized.vue'
import ScaleWideMatrixPage from '@/Pages/Demo/Scale/WideMatrix.vue'
import StressTestPage from '@/Pages/Demo/StressTest.vue'
import type {
    DemoStressBenchmarkReport,
    DemoStressChaosBurstResponse,
    DemoStressConfigState,
    DemoStressDatasetStats,
    DemoStressExplainResponse,
    DemoStressStreamMutationsResponse,
    TabulaCellRecord,
} from '@/types/demo'
import type {
    StressShipmentsTableCells,
    StressVirtualizedShipmentsTableCells,
    StressWideMatrixTableCells,
    UnpaginatedStressSliceTableCells,
} from '@/types/tabula'

type StressCells = TabulaCellRecord<StressShipmentsTableCells>
type WideCells = TabulaCellRecord<StressWideMatrixTableCells>
type VirtualizedCells = TabulaCellRecord<StressVirtualizedShipmentsTableCells>
type StressSliceCells = TabulaCellRecord<UnpaginatedStressSliceTableCells>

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
            top_scrollbar: true,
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

function makeWideRow(
    id: number,
    overrides: Partial<WideCells> = {},
): TableRow<WideCells> {
    return createTableRow<WideCells>(
        {
            _key: `tb1_wide_${id}`,
            cells: {
                reference_code: `SHP-${String(id).padStart(7, '0')}`,
                organization_name: `Global Freight ${id}`,
                id,
                priority: 'express',
                service_tier: 'cold_chain',
                weight_grams: 12000,
                risk_score: 72,
                is_insured: true,
                requires_signature: false,
                dispatched_at: '2026-12-06T14:30:00Z',
                eta_at: '2026-12-08T14:30:00Z',
                delivered_at: null,
                created_at: '2026-12-06T10:00:00Z',
                updated_at: '2026-12-06T14:30:00Z',
                organization_code: `ORG-${id}`,
                organization_tier: 'enterprise',
                organization_sla_hours: 24,
                region_code: 'NA-EAST',
                region_name: 'North America East',
                region_timezone: 'America/New_York',
                warehouse_code: 'WH-JFK',
                warehouse_name: 'JFK Hub',
                warehouse_city: 'New York',
                warehouse_country: 'US',
                carrier_id: '1',
                carrier_code: 'AIR-01',
                carrier_service_class: 'air',
                carrier_on_time_pct: 98.5,
                customs_declaration_number: `CD-${id}`,
                customs_status: 'cleared',
                customs_duty_cents: 15000,
                customs_broker: 'Apex Customs',
                tags: ['cold-chain', 'vip-sla'],
                tags_count: 2,
                legs_count: 2,
                audit_notes_count: 1,
                primary_leg_route: 'JFK -> LHR',
                primary_leg_mode: 'air',
                total_distance_km: 5540,
                incoterms: 'CIF',
                hs_code: '8471.30',
                temperature_c: 2.5,
                broker_code: 'BRK-01',
                sla_breach_risk: 'low',
                weight_kg: 12,
                value_per_kg_usd: 375,
                duty_ratio_pct: 3.33,
                transit_window_hours: 48,
                declared_value_cents: 450_000,
                status: 'in_transit',
                ...overrides,
            },
        },
        id - 1,
    )
}

function makeWidePayload(rows: TableRow<WideCells>[]): TableInitialPayload<WideCells> {
    const sampleKeys: Array<keyof WideCells> = [
        'reference_code',
        'organization_name',
        'id',
        'priority',
        'service_tier',
        'weight_grams',
        'risk_score',
        'is_insured',
        'requires_signature',
        'dispatched_at',
        'eta_at',
        'delivered_at',
        'created_at',
        'updated_at',
        'organization_code',
        'organization_tier',
        'organization_sla_hours',
        'region_code',
        'region_name',
        'region_timezone',
        'warehouse_code',
        'warehouse_name',
        'warehouse_city',
        'warehouse_country',
        'carrier_id',
        'carrier_code',
        'carrier_service_class',
        'carrier_on_time_pct',
        'customs_declaration_number',
        'customs_status',
        'customs_duty_cents',
        'customs_broker',
        'tags',
        'tags_count',
        'legs_count',
        'audit_notes_count',
        'primary_leg_route',
        'primary_leg_mode',
        'total_distance_km',
        'incoterms',
        'hs_code',
        'temperature_c',
        'broker_code',
        'sla_breach_risk',
        'weight_kg',
        'value_per_kg_usd',
        'duty_ratio_pct',
        'transit_window_hours',
        'declared_value_cents',
        'status',
    ]

    return createTablePayload<WideCells>({
        schema: {
            name: 'stress_wide_matrix',
            inertia_prop: 'wideMatrixTable',
            url_param_prefix: 'stress_wide',
            transport: 'tanstack-query',
            pagination_mode: 'cursor',
            count_strategy: 'capped',
            per_page_options: [15, 20, 25, 50],
            default_per_page: 20,
            default_sort: [{ column: 'id', direction: 'desc' }],
            top_scrollbar: true,
            max_height: '520px',
            capabilities: {
                column_pinning: true,
                column_ordering: true,
                column_visibility: true,
                column_resizing: true,
            },
        },
        columns: sampleKeys.map((key) =>
            createColumnSchema({
                key: String(key),
                label: String(key),
                pinnable: true,
                default_pin:
                    key === 'reference_code' || key === 'organization_name'
                        ? 'left'
                        : key === 'declared_value_cents' || key === 'status'
                          ? 'right'
                          : null,
            }),
        ),
        data: rows,
        state: {
            per_page: 20,
            sort: [{ column: 'id', direction: 'desc' }],
        },
        meta: {
            mode: 'cursor',
            per_page: 20,
            total: null,
            next_cursor: null,
            prev_cursor: null,
            has_more: false,
            has_previous: false,
        },
        endpoints: {
            page: '/demo/stress-test',
            get: '/demo/stress-test/wide-matrix',
            set: null,
            action: null,
        },
        debug: {
            query_count: 9,
            duration_ms: 9.12,
            sql: ['SELECT * FROM "stress_shipments" ORDER BY "id" DESC LIMIT 21'],
        },
    })
}

function makeExplainResponse(
    overrides: Partial<DemoStressExplainResponse> = {},
): DemoStressExplainResponse {
    return {
        ok: true,
        table: 'shipments',
        telemetry: {
            wall_ms: 8.4,
            sql_total_ms: 5.2,
            query_count: 7,
            memory_peak_mb: 24.5,
            worst_plan: 'INDEX_SEEK',
            primary_plan: 'COVERING_INDEX',
            waterfall: {
                validate_ms: 0.4,
                query_ms: 4.1,
                count_ms: 1.1,
                hydrate_ms: 1.9,
                serialize_ms: 0.9,
                total_ms: 8.4,
            },
            queries: [
                {
                    sql: 'select * from "stress_shipments" where "deleted_at" is null order by "id" desc limit 26',
                    bindings: ['active', 26],
                    time_ms: 2.35,
                    plan_badge: 'INDEX_SEEK',
                    plan_lines: [
                        'SEARCH stress_shipments USING INDEX stress_shipments_deleted_id_idx (deleted_at=?)',
                    ],
                    plan_scope: 'primary',
                    uses_index: true,
                },
            ],
        },
        meta: { mode: 'cursor', per_page: 25 },
        row_count: 25,
        ...overrides,
    }
}

function withRawDebug(
    payload: TableInitialPayload<StressCells>,
    rawDebug: unknown,
): TableInitialPayload<StressCells> {
    return JSON.parse(JSON.stringify({ ...payload, debug: rawDebug }))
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
        const initialInvalidPayload = withRawDebug(makeStressPayload([makeShipmentRow(1_050_000)]), {
            duration_ms: null,
            query_count: 'bad',
        })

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
            const partialInvalidPayload = withRawDebug(
                makeStressPayload([makeShipmentRow(1_049_999)]),
                {
                    duration_ms: 'NaN',
                    query_count: 5,
                },
            )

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

    it('renders Scale/WideMatrix 50-Column Matrix hydration, null fallback, and live telemetry', async () => {
        const queryClient = createTestQueryClient()
        const wrapper = mount(ScaleWideMatrixPage, {
            props: {
                wideMatrixTable: makeWidePayload([makeWideRow(1_050_000)]),
                datasetStats: MILLION_SCALE_STATS,
                seedCommand: 'php artisan demo:seed-stress --rows=1050000',
                wideTransport: createMockTransport<TableRow<WideCells>>(),
            },
            global: {
                plugins: [[VueQueryPlugin, { queryClient }], TabulaPlugin],
            },
        })
        await flushPromises()

        try {
            expect(wrapper.get('[data-testid="wide-matrix-deferred-status"]').text()).toContain(
                '50-Column Matrix Hydrated',
            )
            const wideTable = wrapper.get('[data-tabula-table="stress_wide_matrix"]')
            expect(wideTable.text()).toContain('SHP-1050000')
            expect(wideTable.findAll('thead th').length).toBeGreaterThanOrEqual(50)
            expect(wrapper.get('[data-testid="stress-live-telemetry"]').text()).toContain('9.12 ms')

            await wrapper.setProps({ wideMatrixTable: null })
            await flushPromises()
            expect(wrapper.get('[data-testid="wide-matrix-deferred-status"]').text()).toContain(
                'Not Ready',
            )
            expect(wrapper.find('[data-testid="wide-matrix-not-ready"]').exists()).toBe(true)
        } finally {
            wrapper.unmount()
        }
    })

    it('renders Scale/Virtualized with Quick Jump controls, live telemetry, and deferred slice scaling navigation', async () => {
        const queryClient = createTestQueryClient()
        const total = 1_050_012
        const rows = [
            makeShipmentRow(total),
            makeShipmentRow(total - 1),
            makeShipmentRow(total - 2),
        ] as unknown as TableRow<VirtualizedCells>[]
        const virtualPayload = createTablePayload<VirtualizedCells>({
            schema: {
                name: 'stress_virtualized_shipments',
                inertia_prop: 'virtualizedTable',
                url_param_prefix: 'stress_virt',
                transport: 'tanstack-query',
                pagination_mode: 'none',
                max_height: '600px',
                virtualization: { enabled: true, chunk_size: 200, row_height: 60 },
            },
            columns: [
                createColumnSchema({ key: 'id', label: 'ID', sortable: true }),
                createColumnSchema({ key: 'reference_code', label: 'Reference', sortable: true }),
            ],
            data: rows,
            meta: {
                mode: 'none',
                total,
                per_page: 200,
                virtual: { offset: 0, limit: 200, total },
            },
        })
        const slicePayload = createTablePayload<StressSliceCells>({
            schema: {
                name: 'unpaginated_stress_slice',
                inertia_prop: 'unpaginatedStressTable',
                url_param_prefix: 'unpag_stress',
                transport: 'tanstack-query',
                pagination_mode: 'none',
            },
            columns: [
                createColumnSchema({ key: 'id', label: 'ID', sortable: true }),
                createColumnSchema({ key: 'reference_code', label: 'Reference', sortable: true }),
            ],
            data: [
                createTableRow<StressSliceCells>({
                    _key: 'slice-1',
                    cells: {
                        id: 500,
                        reference_code: 'SHP-000500',
                        organization_name: 'Atlas Freight',
                        region_code: 'US',
                        warehouse_code: 'WH-01',
                        carrier_name: 'FastCargo',
                        priority: 'normal',
                        declared_value_cents: 12000,
                        is_insured: true,
                        status: 'delivered',
                    },
                }),
            ],
            meta: {
                mode: 'none',
                current_page: 1,
                per_page: 500,
                total: 500,
                last_page: 1,
                from: 1,
                to: 1,
                has_more: false,
                has_previous: false,
            },
        })

        const wrapper = mount(ScaleVirtualizedPage, {
            attachTo: document.body,
            props: {
                virtualizedTable: undefined,
                unpaginatedStressTable: undefined,
                datasetStats: MILLION_SCALE_STATS,
                activeSlice: 500,
                seedCommand: 'php artisan demo:seed-stress --rows=1050000',
                virtualizedTransport: createMockTransport<TableRow<VirtualizedCells>>(),
                stressTransport: createMockTransport<TableRow<StressSliceCells>>(),
            },
            global: {
                plugins: [[VueQueryPlugin, { queryClient }], TabulaPlugin],
            },
        })
        await flushPromises()

        try {
            const tabs = wrapper.findAll('[data-virtualized-tab]')
            expect(tabs.map((tab) => tab.attributes('data-virtualized-tab'))).toEqual([
                'virtualized',
                'slice',
            ])
            const virtualizedTab = wrapper.get('[data-virtualized-tab="virtualized"]')
            const sliceTab = wrapper.get('[data-virtualized-tab="slice"]')
            expect(virtualizedTab.attributes('id')).toBe('virtualized-tab-virtualized')
            expect(virtualizedTab.attributes('aria-controls')).toBe('virtualized-panel-virtualized')
            expect(virtualizedTab.attributes('tabindex')).toBe('0')
            expect(virtualizedTab.attributes('aria-selected')).toBe('true')
            expect(sliceTab.attributes('id')).toBe('virtualized-tab-slice')
            expect(sliceTab.attributes('aria-controls')).toBe('virtualized-panel-slice')
            expect(sliceTab.attributes('tabindex')).toBe('-1')
            const virtPanel = wrapper.get('[data-testid="stress-tabpanel-virtualized"]')
            expect(virtPanel.attributes('role')).toBe('tabpanel')
            expect(virtPanel.attributes('aria-labelledby')).toBe('virtualized-tab-virtualized')

            // Undefined deferred prop renders the 10-row skeleton and disabled jump controls.
            expect(wrapper.findAll('[data-tabula-skeleton-row]')).toHaveLength(10)
            expect(wrapper.get('[data-virtual-jump="top"]').attributes('disabled')).toBeDefined()
            expect(wrapper.get('[data-testid="virtual-telemetry-max-height"]').text()).toBe('600px')

            await wrapper.setProps({ virtualizedTable: virtualPayload })
            await flushPromises()

            const handle = wrapper
                .findAllComponents({ name: 'StressTableBridge' })
                .map(
                    (bridge) =>
                        bridge.props('table') as {
                            scrollToRow: (index: number) => void
                            remeasure: () => void
                        },
                )
                .find((table) => typeof table.scrollToRow === 'function')
            expect(handle).toBeDefined()
            expect(typeof handle!.remeasure).toBe('function')
            expect(
                (window as unknown as { __tabulaVirtualTable?: unknown }).__tabulaVirtualTable,
            ).toBe(handle)
            const scrollToRow = vi.spyOn(handle!, 'scrollToRow').mockImplementation(() => undefined)

            const telemetry = wrapper.get('[data-testid="virtual-telemetry"]')
            expect(telemetry.text()).toContain('1,050,012')
            expect(wrapper.get('[data-testid="virtual-telemetry-chunks"]').text()).toContain('loaded')
            expect(wrapper.find('[data-testid="virtual-telemetry-dom-rows"]').exists()).toBe(true)

            const expectations: Array<[string, number]> = [
                ['top', 0],
                ['quarter', Math.floor(total * 0.25)],
                ['middle', Math.floor(total / 2)],
                ['ninety', Math.floor(total * 0.9)],
                ['last', total - 1],
            ]
            for (const [key, index] of expectations) {
                await wrapper.get(`[data-virtual-jump="${key}"]`).trigger('click')
                expect(scrollToRow).toHaveBeenLastCalledWith(index)
            }

            await wrapper.get('[data-testid="virtual-jump-input"]').setValue('500000')
            await wrapper.get('[data-testid="virtual-jump-go"]').trigger('click')
            await wrapper.get('form').trigger('submit')
            expect(scrollToRow).toHaveBeenLastCalledWith(499_999)

            // Switch to Deferred Slice Scaling tab via keyboard and verify ARIA + router.get('/demo/scale/virtualized', ...)
            await wrapper.get('[data-virtualized-tab="virtualized"]').trigger('keydown', {
                key: 'ArrowRight',
            })
            await flushPromises()
            expect(wrapper.get('[data-virtualized-tab="slice"]').attributes('aria-selected')).toBe('true')
            expect(wrapper.get('[data-virtualized-tab="slice"]').attributes('tabindex')).toBe('0')
            expect(document.activeElement).toBe(wrapper.get('[data-virtualized-tab="slice"]').element)
            const slicePanel = wrapper.get('[data-testid="unpaginated-stress-panel"]')
            expect(slicePanel.attributes('role')).toBe('tabpanel')
            expect(slicePanel.attributes('aria-labelledby')).toBe('virtualized-tab-slice')
            expect(wrapper.find('[data-testid="unpaginated-stress-controls"]').exists()).toBe(true)
            expect(wrapper.get('[data-testid="unpaginated-stress-deferred-status"]').text()).toContain(
                'Streaming Deferred Prop',
            )

            await wrapper.setProps({ unpaginatedStressTable: slicePayload })
            await flushPromises()
            expect(wrapper.get('[data-testid="unpaginated-stress-deferred-status"]').text()).toContain(
                'Slice <= 500 Hydrated',
            )

            await wrapper.get('[data-slice-option="2500"]').trigger('click')
            expect(inertiaMocks.get).toHaveBeenCalledWith(
                '/demo/scale/virtualized',
                { slice: 2500 },
                expect.objectContaining({
                    only: ['unpaginatedStressTable', 'activeSlice'],
                    preserveState: true,
                    preserveScroll: true,
                }),
            )
        } finally {
            wrapper.unmount()
            expect(
                (window as unknown as { __tabulaVirtualTable?: unknown }).__tabulaVirtualTable,
            ).toBeUndefined()
        }
    })

    it('renders Telemetry HUD pulse/waterfall and opens/closes StressExplainDrawer on Inspect SQL & EXPLAIN', async () => {
        const queryClient = createTestQueryClient()
        const explainPayload = makeExplainResponse()
        const fetchSpy = vi.fn<typeof fetch>().mockResolvedValueOnce(
            new Response(JSON.stringify(explainPayload), {
                status: 200,
                headers: { 'Content-Type': 'application/json' },
            }),
        )
        vi.stubGlobal('fetch', fetchSpy)

        const wrapper = mount(StressTestPage, {
            props: {
                stressTable: makeStressPayload([makeShipmentRow(1_050_000)]),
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
            const hud = wrapper.get('[data-testid="stress-telemetry-hud"]')
            const domCountText = hud.get('[data-testid="stress-pulse-dom"]').text()
            expect(domCountText).toMatch(/DOM:\s*[1-9]\d*/)
            expect(hud.get('[data-testid="stress-pulse-cls"]').text()).toContain('0.000')

            await hud.get('[data-testid="inspect-sql-explain-btn"]').trigger('click')
            await flushPromises()

            expect(fetchSpy).toHaveBeenCalledWith(
                '/demo/stress-test/explain',
                expect.objectContaining({
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: expect.objectContaining({
                        Accept: 'application/json',
                        'X-XSRF-TOKEN': 'stress-xsrf-token',
                    }),
                }),
            )

            expect(hud.get('[data-testid="stress-hud-sql-ms"]').text()).toContain('5.20 ms')
            expect(hud.get('[data-testid="stress-hud-query-count"]').text()).toContain('7')
            expect(hud.get('[data-testid="stress-hud-memory"]').text()).toContain('24.50 MB')
            expect(hud.get('[data-testid="stress-hud-explain-badge"]').text()).toContain(
                'INDEX_SEEK',
            )
            expect(hud.find('[data-testid="stress-stage-waterfall"]').exists()).toBe(true)

            const drawer = wrapper.get('[data-testid="stress-explain-drawer"]')
            expect(drawer.attributes('role')).toBe('dialog')
            expect(drawer.attributes('aria-modal')).toBe('true')
            expect(drawer.text()).toContain('stress_shipments_deleted_id_idx')
            expect(drawer.text()).toContain('SELECT'.toLowerCase())

            // Escape key closes drawer cleanly
            document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
            await flushPromises()
            expect(wrapper.find('[data-testid="stress-explain-drawer"]').exists()).toBe(false)
        } finally {
            wrapper.unmount()
        }
    })

    it('applies 1-Click Torture Presets across modes, toggles maxHeight/topScrollbar, and sends EXPLAIN profiles', async () => {
        vi.useFakeTimers()
        const queryClient = createTestQueryClient()
        const page1Payload = makeStressPayload([makeShipmentRow(1_050_000)], DEFAULT_CONFIG)

        const explainRequests: Array<Record<string, unknown>> = []
        const tableGetUrls: string[] = []

        const fetchSpy = vi.fn<typeof fetch>().mockImplementation(async (input, init) => {
            const url = String(input)
            if (url === '/demo/stress-test/explain') {
                const parsed: unknown = JSON.parse(String(init?.body ?? '{}'))
                if (typeof parsed === 'object' && parsed !== null && !Array.isArray(parsed)) {
                    explainRequests.push(Object.fromEntries(Object.entries(parsed)))
                }
                return new Response(JSON.stringify(makeExplainResponse()), {
                    status: 200,
                    headers: { 'Content-Type': 'application/json' },
                })
            }

            tableGetUrls.push(url)
            const nextPayload = makeStressPayload(
                [makeShipmentRow(1_049_500, { reference_code: 'SHP-ADV-0001' })],
                url.includes('pagination_mode=offset')
                    ? { ...DEFAULT_CONFIG, pagination_mode: 'offset', count_strategy: 'exact' }
                    : DEFAULT_CONFIG,
            )
            return new Response(JSON.stringify({ ...nextPayload, schema: null }), {
                status: 200,
                headers: { 'Content-Type': 'application/json' },
            })
        })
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
            // Layout toggles
            const topScrollbarBtn = wrapper.get('[data-testid="stress-top-scrollbar-toggle"]')
            expect(topScrollbarBtn.attributes('aria-checked')).toBe('true')
            await topScrollbarBtn.trigger('click')
            expect(topScrollbarBtn.attributes('aria-checked')).toBe('false')

            const unboundedBtn = wrapper.get('[data-stress-max-height="null"]')
            await unboundedBtn.trigger('click')
            expect(unboundedBtn.attributes('aria-pressed')).toBe('true')

            // 5-Relation Fan-Out preset
            await wrapper.get('[data-torture-preset="relation_fanout"]').trigger('click')
            await flushPromises()

            expect(explainRequests[0]).toMatchObject({
                table: 'shipments',
                pagination_mode: 'cursor',
                count_strategy: 'capped',
                filters: {
                    status: 'in_transit',
                    priority: 'critical',
                    tags: ['cold-chain'],
                    risk_score: { min: 70 },
                },
            })
            expect(tableGetUrls.some((url) => url.includes('filters[status]=in_transit'))).toBe(true)

            // Adversarial Edge Rows preset
            await wrapper.get('[data-torture-preset="adversarial_rows"]').trigger('click')
            vi.advanceTimersByTime(300)
            await flushPromises()

            expect(explainRequests[1]).toMatchObject({
                search: 'SHP-ADV-',
                filters: { trashed: 'with' },
            })
            expect(
                tableGetUrls.some(
                    (url) =>
                        url.includes('search=SHP-ADV-') && url.includes('filters[trashed]=with'),
                ),
            ).toBe(true)

            // Deep Offset Torture triggers mode switch & applies pending page=40000 after props update
            await wrapper.get('[data-torture-preset="deep_offset"]').trigger('click')
            await flushPromises()

            expect(inertiaMocks.post).toHaveBeenCalledWith(
                '/demo/stress-test/mode',
                {
                    pagination_mode: 'offset',
                    count_strategy: 'exact',
                },
                expect.objectContaining({ preserveScroll: true }),
            )
            expect(explainRequests[2]).toMatchObject({
                pagination_mode: 'offset',
                count_strategy: 'exact',
                page: 40000,
                per_page: 25,
            })

            const offsetConfig: DemoStressConfigState = {
                ...DEFAULT_CONFIG,
                pagination_mode: 'offset',
                count_strategy: 'exact',
            }
            await wrapper.setProps({
                stressConfig: offsetConfig,
                stressTable: makeStressPayload([makeShipmentRow(50_000)], offsetConfig),
            })
            await flushPromises()

            expect(
                tableGetUrls.some(
                    (url) => url.includes('pagination_mode=offset') && url.includes('page=40000'),
                ),
            ).toBe(true)
        } finally {
            vi.useRealTimers()
            wrapper.unmount()
        }
    })

    it('runs Slow-vs-Tuned Race, Offset Drift Visualizer, Chaos Burst, Stale-Request Race, and SLA Scorecard Export on Tab 3', async () => {
        const originalClipboard = Object.getOwnPropertyDescriptor(navigator, 'clipboard')
        const writeText = vi.fn().mockResolvedValue(undefined)
        Object.defineProperty(navigator, 'clipboard', {
            configurable: true,
            value: { writeText },
        })

        const createObjectUrlSpy = vi.fn().mockReturnValue('blob:mock-scorecard-url')
        const revokeObjectUrlSpy = vi.fn()
        const originalCreateObjectUrl = Object.getOwnPropertyDescriptor(URL, 'createObjectURL')
        const originalRevokeObjectUrl = Object.getOwnPropertyDescriptor(URL, 'revokeObjectURL')
        Object.defineProperty(URL, 'createObjectURL', {
            configurable: true,
            value: createObjectUrlSpy,
        })
        Object.defineProperty(URL, 'revokeObjectURL', {
            configurable: true,
            value: revokeObjectUrlSpy,
        })

        const queryClient = createTestQueryClient()
        let activeDriftCount = 0
        let streamInsertRound = 0

        const burstResponse: DemoStressChaosBurstResponse = {
            ok: true,
            preset: 'fanout',
            iterations: 8,
            percentiles: {
                p50: 11.2,
                p90: 16.8,
                p95: 19.4,
                p99: 21.1,
                min: 9.8,
                max: 22.0,
            },
            samples: [10, 11, 11.2, 12, 14, 16.8, 19.4, 22],
            runs: [
                {
                    iteration: 1,
                    wall_ms: 10,
                    sql_total_ms: 6,
                    query_count: 8,
                    worst_plan: 'INDEX_SEEK',
                },
            ],
            sla_budget_ms: 150,
            sla_passed: true,
            worst_plan: 'INDEX_SEEK',
            memory_peak_mb: 28.75,
        }

        const fetchSpy = vi.fn<typeof fetch>().mockImplementation(async (input, init) => {
            const url = String(input)
            if (url === '/demo/stress-test/benchmark') {
                return new Response(JSON.stringify(SAMPLE_BENCHMARK_REPORT), {
                    status: 200,
                    headers: { 'Content-Type': 'application/json' },
                })
            }

            if (url === '/demo/stress-test/explain') {
                const raw: unknown = JSON.parse(String(init?.body ?? '{}'))
                const isOffset =
                    typeof raw === 'object' &&
                    raw !== null &&
                    !Array.isArray(raw) &&
                    Reflect.get(raw, 'pagination_mode') === 'offset'

                const payload = makeExplainResponse({
                    telemetry: {
                        ...makeExplainResponse().telemetry,
                        wall_ms: isOffset ? 36.0 : 9.0,
                        sql_total_ms: isOffset ? 30.0 : 5.0,
                        query_count: isOffset ? 9 : 7,
                        worst_plan: isOffset ? 'TEMP_BTREE' : 'COVERING_INDEX',
                    },
                })
                return new Response(JSON.stringify(payload), {
                    status: 200,
                    headers: { 'Content-Type': 'application/json' },
                })
            }

            if (url === '/demo/stress-test/stream-mutations') {
                const raw: unknown = JSON.parse(String(init?.body ?? '{}'))
                const action =
                    typeof raw === 'object' && raw !== null && !Array.isArray(raw)
                        ? Reflect.get(raw, 'action')
                        : 'insert'

                if (action === 'cleanup') {
                    const deleted = activeDriftCount
                    activeDriftCount = 0
                    const res: DemoStressStreamMutationsResponse = {
                        ok: true,
                        action: 'cleanup',
                        inserted_count: 0,
                        deleted_count: deleted,
                        inserted_references: [],
                        active_drift_count: 0,
                    }
                    return new Response(JSON.stringify(res), {
                        status: 200,
                        headers: { 'Content-Type': 'application/json' },
                    })
                }

                streamInsertRound += 1
                activeDriftCount += 3
                const res: DemoStressStreamMutationsResponse = {
                    ok: true,
                    action: 'insert',
                    inserted_count: 3,
                    deleted_count: 0,
                    inserted_references: [
                        `SHP-DRIFT-${streamInsertRound}A`,
                        `SHP-DRIFT-${streamInsertRound}B`,
                        `SHP-DRIFT-${streamInsertRound}C`,
                    ],
                    active_drift_count: activeDriftCount,
                }
                return new Response(JSON.stringify(res), {
                    status: 200,
                    headers: { 'Content-Type': 'application/json' },
                })
            }

            if (url === '/demo/stress-test/chaos/burst') {
                return new Response(JSON.stringify(burstResponse), {
                    status: 200,
                    headers: { 'Content-Type': 'application/json' },
                })
            }

            // Drift check & stale-race GET /demo/stress-test/shipments
            if (url.includes('pagination_mode=offset') && url.includes('stress[page]=1')) {
                const rows = Array.from({ length: 15 }, (_, idx) => makeShipmentRow(100 - idx))
                return new Response(
                    JSON.stringify(
                        makeStressPayload(rows, {
                            ...DEFAULT_CONFIG,
                            pagination_mode: 'offset',
                        }),
                    ),
                    { status: 200, headers: { 'Content-Type': 'application/json' } },
                )
            }

            if (url.includes('pagination_mode=offset') && url.includes('stress[page]=2')) {
                // Shifted down by 3 inserted top rows -> overlaps IDs 88, 87, 86 from page 1!
                const rows = Array.from({ length: 15 }, (_, idx) => makeShipmentRow(88 - idx))
                return new Response(
                    JSON.stringify(
                        makeStressPayload(rows, {
                            ...DEFAULT_CONFIG,
                            pagination_mode: 'offset',
                        }),
                    ),
                    { status: 200, headers: { 'Content-Type': 'application/json' } },
                )
            }

            if (url.includes('pagination_mode=cursor') && url.includes('stress[cursor]=')) {
                // Keyset seeks cleanly past ID 86 -> 0 overlap!
                const rows = Array.from({ length: 15 }, (_, idx) => makeShipmentRow(85 - idx))
                return new Response(JSON.stringify(makeStressPayload(rows, DEFAULT_CONFIG)), {
                    status: 200,
                    headers: { 'Content-Type': 'application/json' },
                })
            }

            const rows = Array.from({ length: 15 }, (_, idx) => makeShipmentRow(100 - idx))
            return new Response(
                JSON.stringify({
                    ...makeStressPayload(rows, DEFAULT_CONFIG),
                    meta: {
                        mode: 'cursor',
                        per_page: 15,
                        total: null,
                        next_cursor: 'cursor-after-86',
                        prev_cursor: null,
                        has_more: true,
                        has_previous: false,
                    },
                }),
                { status: 200, headers: { 'Content-Type': 'application/json' } },
            )
        })
        vi.stubGlobal('fetch', fetchSpy)

        const wrapper = mount(ScaleChaosLabPage, {
            props: {
                datasetStats: MILLION_SCALE_STATS,
                seedCommand: 'php artisan demo:seed-stress --rows=1050000',
            },
            global: {
                plugins: [[VueQueryPlugin, { queryClient }], TabulaPlugin],
            },
        })
        await flushPromises()

        try {
            // 1. Live Race
            await wrapper.get('[data-testid="run-live-race"]').trigger('click')
            await flushPromises()
            expect(wrapper.get('[data-testid="stress-race-speedup"]').text()).toContain(
                '4.0× faster',
            )
            expect(wrapper.get('[data-race-lane="untuned"]').text()).toContain('TEMP_BTREE')
            expect(wrapper.get('[data-race-lane="tuned"]').text()).toContain('COVERING_INDEX')

            // 2. Insert & Cleanup Drift Rows + Page 1 -> Page 2 Drift Check
            await wrapper.get('[data-testid="drift-insert-btn"]').trigger('click')
            await flushPromises()
            expect(wrapper.get('[data-testid="drift-active-count"]').text()).toContain('3')

            await wrapper.get('[data-testid="drift-cleanup-btn"]').trigger('click')
            await flushPromises()
            expect(wrapper.get('[data-testid="drift-active-count"]').text()).toContain('0')

            await wrapper.get('[data-testid="drift-check-btn"]').trigger('click')
            await flushPromises()
            expect(wrapper.get('[data-testid="drift-offset-summary"]').text()).toContain(
                'Offset: 3 duplicates',
            )
            expect(wrapper.get('[data-testid="drift-cursor-summary"]').text()).toContain(
                'Cursor: 0 duplicates',
            )

            // 3. Concurrent Burst & Percentiles
            await wrapper.get('[data-testid="burst-preset-select"]').setValue('fanout')
            await wrapper.get('[data-testid="burst-iterations-slider"]').setValue('8')
            await wrapper.get('[data-testid="run-chaos-burst"]').trigger('click')
            await flushPromises()

            const burstResults = wrapper.get('[data-testid="stress-burst-results"]')
            expect(burstResults.get('[data-testid="burst-sla-status"]').text()).toContain(
                'SLA Passed',
            )
            expect(burstResults.get('[data-testid="burst-memory-peak"]').text()).toContain(
                '28.75 MB',
            )
            expect(burstResults.get('[data-percentile-bar="p95"]').text()).toContain('19.40 ms')

            // 4. Stale-Request Race Test
            await wrapper.get('[data-testid="run-stale-race-test"]').trigger('click')
            await flushPromises()
            expect(wrapper.get('[data-testid="stress-stale-race-results"]').text()).toContain(
                '4 aborted / 1 applied in order',
            )

            // 5. SLA Scorecard + Copy Markdown + Download JSON
            const scorecard = wrapper.get('[data-testid="stress-sla-scorecard"]')
            expect(
                scorecard.find('[data-scorecard-check="benchmark_suite"]').exists(),
            ).toBe(true)
            expect(
                scorecard.get('[data-scorecard-check="burst_sla"]').text().toLowerCase(),
            ).toContain('pass')
            expect(
                scorecard.get('[data-scorecard-check="drift_stability"]').text().toLowerCase(),
            ).toContain('pass')
            expect(
                scorecard.get('[data-scorecard-check="stale_race"]').text().toLowerCase(),
            ).toContain('pass')

            await wrapper.get('[data-testid="copy-scorecard-markdown"]').trigger('click')
            await flushPromises()
            expect(writeText).toHaveBeenCalledTimes(1)
            expect(String(writeText.mock.calls[0]?.[0])).toContain(
                'Tabula Stress-Testing Lab SLA Scorecard',
            )

            await wrapper.get('[data-testid="download-scorecard-json"]').trigger('click')
            expect(createObjectUrlSpy).toHaveBeenCalledTimes(1)
            expect(revokeObjectUrlSpy).toHaveBeenCalledWith('blob:mock-scorecard-url')
        } finally {
            if (originalClipboard) {
                Object.defineProperty(navigator, 'clipboard', originalClipboard)
            } else {
                Reflect.deleteProperty(navigator, 'clipboard')
            }
            if (originalCreateObjectUrl) {
                Object.defineProperty(URL, 'createObjectURL', originalCreateObjectUrl)
            }
            if (originalRevokeObjectUrl) {
                Object.defineProperty(URL, 'revokeObjectURL', originalRevokeObjectUrl)
            }
            wrapper.unmount()
        }
    })

    it('rejects malformed HTTP 200 payloads on explain, stream-mutations, and chaos/burst without throwing', async () => {
        const queryClient = createTestQueryClient()
        const fetchSpy = vi
            .fn<typeof fetch>()
            .mockResolvedValueOnce(
                new Response(JSON.stringify({ ok: true, table: 'shipments' }), {
                    status: 200,
                    headers: { 'Content-Type': 'application/json' },
                }),
            )
            .mockResolvedValueOnce(
                new Response(JSON.stringify({ ok: true, action: 'insert' }), {
                    status: 200,
                    headers: { 'Content-Type': 'application/json' },
                }),
            )
            .mockResolvedValueOnce(
                new Response(JSON.stringify({ ok: true, preset: 'cursor' }), {
                    status: 200,
                    headers: { 'Content-Type': 'application/json' },
                }),
            )
        vi.stubGlobal('fetch', fetchSpy)

        const wrapper = mount(StressTestPage, {
            props: {
                stressTable: makeStressPayload([makeShipmentRow(1_050_000)]),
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
            await wrapper.get('[data-testid="inspect-sql-explain-btn"]').trigger('click')
            await flushPromises()
            expect(wrapper.get('[data-testid="stress-explain-error"]').text()).toContain(
                'Invalid SQL EXPLAIN response payload.',
            )
            document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
            await flushPromises()

            const chaosWrapper = mount(ScaleChaosLabPage, {
                props: {
                    datasetStats: MILLION_SCALE_STATS,
                    seedCommand: 'php artisan demo:seed-stress --rows=1050000',
                },
                global: {
                    plugins: [[VueQueryPlugin, { queryClient }], TabulaPlugin],
                },
            })
            await flushPromises()
            try {
                await chaosWrapper.get('[data-testid="drift-insert-btn"]').trigger('click')
                await flushPromises()
                expect(chaosWrapper.get('[data-testid="stress-drift-error"]').text()).toContain(
                    'Invalid stream mutation response payload.',
                )

                await chaosWrapper.get('[data-testid="run-chaos-burst"]').trigger('click')
                await flushPromises()
                expect(chaosWrapper.get('[data-testid="stress-burst-error"]').text()).toContain(
                    'Invalid chaos burst response payload.',
                )
            } finally {
                chaosWrapper.unmount()
            }
        } finally {
            wrapper.unmount()
        }
    })

    it('strips empty entries from serialized 10-key state.filters on Tab 1 and Tab 2 explain requests while preserving active and falsy filters', async () => {
        expect(isEmptyFilterValue(null)).toBe(true)
        expect(isEmptyFilterValue(undefined)).toBe(true)
        expect(isEmptyFilterValue('')).toBe(true)
        expect(isEmptyFilterValue([])).toBe(true)
        expect(isEmptyFilterValue([''])).toBe(true)
        expect(isEmptyFilterValue({ min: null, max: null })).toBe(true)
        expect(isEmptyFilterValue({ combinator: 'and', rules: [] })).toBe(true)
        expect(isEmptyFilterValue(false)).toBe(false)
        expect(isEmptyFilterValue(0)).toBe(false)
        expect(isEmptyFilterValue({ min: 0 })).toBe(false)
        expect(cleanActiveFilters(null)).toBeNull()

        const serializedTenFilters: Record<string, FilterValue> = {
            status: null,
            priority: null,
            service_tier: null,
            organization_id: null,
            warehouse_id: null,
            carrier_id: null,
            tags: [],
            risk_score: { min: null, max: null },
            is_insured: null,
            trashed: null,
        }

        const queryClient = createTestQueryClient()
        const shipmentsInitial: TableInitialPayload<StressCells> = {
            ...makeStressPayload([makeShipmentRow(1_050_000)]),
            state: {
                ...makeStressPayload([makeShipmentRow(1_050_000)]).state,
                filters: serializedTenFilters,
            },
        }
        const wideInitial: TableInitialPayload<WideCells> = {
            ...makeWidePayload([makeWideRow(1_050_000)]),
            state: {
                ...makeWidePayload([makeWideRow(1_050_000)]).state,
                filters: serializedTenFilters,
            },
        }

        const longBinding = 'X'.repeat(120)
        const explainBodies: Array<Record<string, unknown>> = []

        const fetchSpy = vi.fn<typeof fetch>().mockImplementation(async (input, init) => {
            const url = String(input)
            if (url === '/demo/stress-test/explain') {
                const parsed: unknown = JSON.parse(String(init?.body ?? '{}'))
                if (typeof parsed === 'object' && parsed !== null && !Array.isArray(parsed)) {
                    explainBodies.push(Object.fromEntries(Object.entries(parsed)))
                }
                const requestedTable =
                    typeof parsed === 'object' &&
                    parsed !== null &&
                    !Array.isArray(parsed) &&
                    Reflect.get(parsed, 'table') === 'wide'
                        ? 'wide'
                        : 'shipments'

                const baseExplain = makeExplainResponse({ table: requestedTable })
                return new Response(
                    JSON.stringify({
                        ...baseExplain,
                        telemetry: {
                            ...baseExplain.telemetry,
                            queries: [
                                {
                                    ...baseExplain.telemetry.queries[0]!,
                                    bindings: [longBinding, 25],
                                },
                            ],
                        },
                    }),
                    { status: 200, headers: { 'Content-Type': 'application/json' } },
                )
            }
            return new Response(
                JSON.stringify({ ...shipmentsInitial, schema: null }),
                { status: 200, headers: { 'Content-Type': 'application/json' } },
            )
        })
        vi.stubGlobal('fetch', fetchSpy)

        const wrapper = mount(StressTestPage, {
            props: {
                stressTable: shipmentsInitial,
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
            // 1. Shipments initial load with 10-key serialized empty filters -> sends filters: null
            await wrapper.get('[data-testid="inspect-sql-explain-btn"]').trigger('click')
            await flushPromises()

            expect(explainBodies[0]).toMatchObject({
                table: 'shipments',
                filters: null,
            })

            // Drawer truncates oversized string bindings cleanly
            const drawerText = wrapper.get('[data-testid="stress-explain-drawer"]').text()
            expect(drawerText).toContain('(120 chars)')
            expect(drawerText).not.toContain(longBinding)

            document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
            await flushPromises()

            // 2. Active + falsy filters merged into 10-key state.filters -> sends only active keys
            const falsyAndFanoutFilters: Record<string, FilterValue> = {
                ...serializedTenFilters,
                status: 'in_transit',
                priority: 'critical',
                tags: ['cold-chain'],
                risk_score: { min: 0 },
                is_insured: false,
            }
            const mixedShipmentsInitial: TableInitialPayload<StressCells> = {
                ...shipmentsInitial,
                state: {
                    ...shipmentsInitial.state,
                    filters: falsyAndFanoutFilters,
                },
            }

            await wrapper.setProps({
                stressTable: mixedShipmentsInitial,
                stressConfig: {
                    ...DEFAULT_CONFIG,
                    pagination_mode: 'simple',
                },
            })
            await flushPromises()

            await wrapper.get('[data-testid="inspect-sql-explain-btn"]').trigger('click')
            await flushPromises()

            expect(explainBodies[1]?.filters).toEqual({
                status: 'in_transit',
                priority: 'critical',
                tags: ['cold-chain'],
                risk_score: { min: 0 },
                is_insured: false,
            })
        } finally {
            wrapper.unmount()
        }

        // 3. Wide 50-Column Matrix on Scale/WideMatrix with 10-key serialized empty filters -> sends filters: null
        const wideWrapper = mount(ScaleWideMatrixPage, {
            props: {
                wideMatrixTable: wideInitial,
                datasetStats: MILLION_SCALE_STATS,
                seedCommand: 'php artisan demo:seed-stress --rows=1050000',
                wideTransport: createMockTransport<TableRow<WideCells>>(),
            },
            global: {
                plugins: [[VueQueryPlugin, { queryClient }], TabulaPlugin],
            },
        })
        await flushPromises()

        try {
            await wideWrapper.get('[data-testid="inspect-sql-explain-btn"]').trigger('click')
            await flushPromises()

            expect(explainBodies[2]).toMatchObject({
                table: 'wide',
                per_page: 20,
                filters: null,
            })
        } finally {
            wideWrapper.unmount()
        }
    })

    it('validates explain responses for shipments, wide, and virtualized tables and rejects unknown tables', () => {
        expect(isValidExplainResponse(makeExplainResponse({ table: 'shipments' }))).toBe(true)
        expect(isValidExplainResponse(makeExplainResponse({ table: 'wide' }))).toBe(true)
        expect(isValidExplainResponse(makeExplainResponse({ table: 'virtualized' }))).toBe(true)
        expect(isValidExplainResponse({ ...makeExplainResponse(), table: 'unknown' })).toBe(false)
    })
})

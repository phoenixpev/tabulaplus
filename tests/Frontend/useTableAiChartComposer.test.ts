import { flushPromises } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, nextTick, type EffectScope } from 'vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import {
    createColumnSchema,
    createFilterSchema,
    createMockTransport,
    createTablePayload,
} from '../../resources/js/testing'
import type {
    TableHttpClient,
    TableHttpRequest,
    TableHttpResponse,
} from '../../resources/js/types/transport'
import type {
    AiChartPreviewPayload,
    AiChartProposalSpec,
    AiChartResolveRequestPayload,
    AiChartResolveResponse,
    AiQueryProposalResponse,
    TableChartSeries,
} from '../../resources/js/types/wire'
import {
    DEFAULT_PALETTE,
    PIE_CIRCUMFERENCE,
    computeDonutSlices,
    computeGroupedBarGroups,
    computeMultiLineSeries,
    formatChartMetricValue,
} from '../../resources/js/utils/chartGeometry'

vi.mock('virtual:tabula-env', () => ({
    hasTanStackQuery: false,
    createTanStackQueryTransport: undefined,
}))

function createStubHttpClient(
    handler: (
        req: TableHttpRequest,
    ) => TableHttpResponse | Promise<TableHttpResponse>,
): {
    client: TableHttpClient
    calls: TableHttpRequest[]
} {
    const calls: TableHttpRequest[] = []
    const client: TableHttpClient = {
        async request<TResponse = unknown>(
            input: TableHttpRequest,
        ): Promise<TableHttpResponse<TResponse>> {
            calls.push(input)
            const response = await handler(input)
            return response as TableHttpResponse<TResponse>
        },
    }
    return { client, calls }
}

function createAbortablePromise<T>(signal?: AbortSignal): {
    promise: Promise<T>
    resolve: (value: T) => void
    reject: (reason?: unknown) => void
} {
    let resolveFn!: (value: T) => void
    let rejectFn!: (reason?: unknown) => void
    const promise = new Promise<T>((resolve, reject) => {
        resolveFn = resolve
        rejectFn = reject
        if (signal) {
            if (signal.aborted) {
                reject(new DOMException('Aborted', 'AbortError'))
                return
            }
            signal.addEventListener(
                'abort',
                () => reject(new DOMException('Aborted', 'AbortError')),
                { once: true },
            )
        }
    })
    return { promise, resolve: resolveFn, reject: rejectFn }
}

function createChartComposerPayload(overrides?: Parameters<typeof createTablePayload>[0]) {
    return createTablePayload({
        ...overrides,
        schema: {
            name: 'orders_chart',
            capabilities: {
                ai_query: true,
                ai_chart_composer: true,
                ...(overrides?.schema?.capabilities ?? {}),
            },
            ai: {
                query: true,
                summarize: false,
                import_assist: false,
                chart_composer: true,
                chart_types: ['bar', 'line', 'area', 'donut'],
                max_prompt_length: 500,
                merge_mode: 'merge',
                example_prompts: [],
                allow_row_sample: false,
                ...(overrides?.schema?.ai ?? {}),
            },
            group_by_options: overrides?.schema?.group_by_options ?? [
                { key: 'region', label: 'Region' },
                { key: 'status', label: 'Status' },
            ],
            ...(overrides?.schema ?? {}),
        },
        columns: overrides?.columns ?? [
            createColumnSchema({ key: 'region', label: 'Region' }),
            createColumnSchema({ key: 'status', label: 'Status' }),
            createColumnSchema({ key: 'total', label: 'Total' }),
        ],
        filters: overrides?.filters ?? [
            createFilterSchema({
                key: 'status',
                label: 'Status',
                type: 'select',
                options: [
                    { value: 'paid', label: 'Paid' },
                    { value: 'pending', label: 'Pending' },
                ],
            }),
            createFilterSchema({
                key: 'region',
                label: 'Region',
                type: 'select',
                options: [
                    { value: 'NA', label: 'North America' },
                    { value: 'EMEA', label: 'EMEA' },
                ],
            }),
            createFilterSchema({
                key: 'currency',
                label: 'Currency',
                type: 'select',
                options: [
                    { value: 'USD', label: 'USD' },
                    { value: 'EUR', label: 'EUR' },
                ],
            }),
        ],
    })
}

function makeChartSpec(overrides: Partial<AiChartProposalSpec> = {}): AiChartProposalSpec {
    return {
        key: 'ai_chart_rev_region',
        chart_type: 'bar',
        pie_style: false,
        title: 'Revenue by Region',
        x_column: 'region',
        date_bucket: null,
        aggregate: 'sum',
        metric_column: 'total',
        series_column: null,
        limit: 25,
        include_other: true,
        sort_direction: 'desc',
        matched_row_group_key: 'region',
        ...overrides,
    }
}

function makePreview(
    spec: AiChartProposalSpec,
    overrides: Partial<AiChartPreviewPayload> = {},
): AiChartPreviewPayload {
    return {
        series: {
            key: spec.key,
            label: spec.title,
            type: spec.chart_type,
            points: [
                { label: 'North America', value: 420000, formatted: '$4,200.00' },
                { label: 'EMEA', value: 185000, formatted: '$1,850.00' },
            ],
            meta: { format: 'money', currency: 'USD', exponent: 2, in_cents: true },
        },
        multi_series: [],
        currency_status: 'single',
        currency_warning: null,
        truncated: false,
        bucket_count: 2,
        based_on_row_count: 24,
        ...overrides,
    }
}

describe('FEAT-32: useTableAi Chart Composer & chartGeometry', () => {
    const activeScopes: EffectScope[] = []

    function createScopedTable(...args: Parameters<typeof useServerTable>) {
        const scope = effectScope()
        activeScopes.push(scope)
        let instance: ReturnType<typeof useServerTable> | undefined
        scope.run(() => {
            instance = useServerTable(...args)
        })
        if (!instance) {
            throw new Error('Failed to create scoped table.')
        }
        return { scope, table: instance }
    }

    beforeEach(() => {
        window.history.replaceState(null, '', '/')
    })

    afterEach(() => {
        while (activeScopes.length > 0) {
            activeScopes.pop()?.stop()
        }
    })

    it('gates canChartComposer strictly on canQuery, schema.ai.chart_composer, capabilities.ai_chart_composer, and endpoints.ai_chart_resolve', async () => {
        const transport = createMockTransport()
        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: {},
        }))

        const disabledCases = [
            createChartComposerPayload({ schema: { ai: { chart_composer: false } } }),
            createChartComposerPayload({ schema: { capabilities: { ai_chart_composer: false } } }),
            createChartComposerPayload({ endpoints: { ai_chart_resolve: null } }),
            createChartComposerPayload({
                schema: { capabilities: { ai_query: false, ai_chart_composer: true } },
            }),
        ]

        for (const payload of disabledCases) {
            const { table } = createScopedTable(payload, {
                transport,
                httpClient: client,
                syncUrl: false,
            })
            expect(table.ai.canChartComposer.value).toBe(false)
            expect(await table.ai.resolveChartForState(makeChartSpec(), {})).toBeNull()
        }
        expect(calls).toHaveLength(0)

        const enabledPayload = createChartComposerPayload()
        const { table: enabledTable } = createScopedTable(enabledPayload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })
        expect(enabledTable.ai.canChartComposer.value).toBe(true)
    })

    it('computes grouped bars, synchronized multi-lines, pie_style slices, and money/number formatting in chartGeometry.ts', () => {
        expect(computeGroupedBarGroups([])).toEqual([])
        expect(computeMultiLineSeries([])).toEqual([])

        const usdSeries: TableChartSeries = {
            key: 'rev_usd',
            label: 'USD',
            type: 'bar',
            points: [
                { label: 'North America', value: 4000 },
                { label: 'EMEA', value: 1000 },
            ],
            meta: { format: 'money', currency: 'USD', in_cents: true },
        }
        const eurSeries: TableChartSeries = {
            key: 'rev_eur',
            label: 'EUR',
            type: 'bar',
            points: [
                { label: 'EMEA', value: 3000 },
                { label: 'APAC', value: 2000 },
            ],
            meta: { format: 'money', currency: 'EUR', in_cents: true },
        }

        const groups = computeGroupedBarGroups([usdSeries, eurSeries])
        expect(groups.map((g) => g.label)).toEqual(['North America', 'EMEA', 'APAC'])
        expect(groups[0]?.bars).toHaveLength(2)
        expect(groups[0]?.bars[0]?.color).toBe(DEFAULT_PALETTE[0])
        expect(groups[0]?.bars[1]?.color).toBe(DEFAULT_PALETTE[1])
        // Missing APAC for USD defaults to 0 height
        expect(groups[2]?.bars[0]?.point.value).toBe(0)
        expect(groups[2]?.bars[0]?.height).toBe(0)
        // EMEA USD (1000) should be shorter than EMEA EUR (3000) on the shared maxVal=4000 scale
        expect(groups[1]!.bars[0]!.height).toBeLessThan(groups[1]!.bars[1]!.height)

        const multiLines = computeMultiLineSeries([
            { ...usdSeries, type: 'line' },
            { ...eurSeries, type: 'line' },
        ])
        expect(multiLines).toHaveLength(2)
        expect(multiLines[0]?.coords).toHaveLength(3)
        expect(multiLines[1]?.coords).toHaveLength(3)
        // North America USD peak (4000) sits at topY=12 across synchronized scale
        expect(multiLines[0]?.coords[0]?.y).toBe(12)
        expect(multiLines[1]?.coords[1]?.y).toBeLessThan(multiLines[0]!.coords[1]!.y)
        expect(multiLines[0]?.areaPath).toContain('M 12.0,104')

        // pie_style donut slices use radius=20 circumference
        const pieSlices = computeDonutSlices(
            [
                { label: 'A', value: 25 },
                { label: 'B', value: 75 },
            ],
            true,
        )
        expect(pieSlices).toHaveLength(2)
        expect(pieSlices[0]?.percent).toBe(25)
        expect(pieSlices[1]?.dashOffset).toBe((-0.25 * PIE_CIRCUMFERENCE).toFixed(2))

        // formatChartMetricValue across USD (2dp), JPY (0dp), KWD (3dp), and plain/unit numbers
        expect(formatChartMetricValue(12550, { format: 'money', currency: 'USD', in_cents: true })).toBe(
            '$125.50',
        )
        const jpyFormatted = formatChartMetricValue(1250, {
            format: 'money',
            currency: 'JPY',
            in_cents: true,
        })
        expect(jpyFormatted).toContain('1,250')
        expect(jpyFormatted).not.toContain('.00')
        const kwdFormatted = formatChartMetricValue(12500, {
            format: 'money',
            currency: 'KWD',
            in_cents: true,
        })
        expect(kwdFormatted).toContain('12.500')
        expect(formatChartMetricValue(1250)).toBe('1,250')
        expect(formatChartMetricValue(420, { unit: 'ms' })).toBe('420 ms')
    })

    it('applies and undoes pure chart-only proposals with zero table row refetches', async () => {
        const transport = createMockTransport()
        const spec = makeChartSpec({ key: 'ai_chart_pure_1' })
        const preview = makePreview(spec)
        const payload = createChartComposerPayload()

        const proposal: AiQueryProposalResponse = {
            proposal_id: 'p_chart_only',
            schema_hash: payload.schema_hash,
            patch: {},
            chart_proposal: spec,
            chart_preview: preview,
            validated_state: payload.state,
            applied_chips: [
                {
                    type: 'chart',
                    key: spec.key,
                    label: 'Chart',
                    value_label: 'Bar — Sum of Total by Region',
                },
            ],
            explanation: 'Charting revenue by region.',
            confidence: 0.95,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }

        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: proposal,
        }))

        const { table } = createScopedTable(payload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        expect(table.isChartsExpanded.value).toBe(false)
        expect(table.composedCharts.value).toEqual([])

        await table.ai.submitAiQuery('Chart revenue by region')
        expect(calls).toHaveLength(1)
        expect(table.composedCharts.value).toEqual([])
        expect(table.isChartsExpanded.value).toBe(false)

        table.ai.applyAiProposal()
        await flushPromises()

        expect(table.ai.queryStatus.value).toBe('applied')
        expect(table.ai.previousStateSnapshot.value).toBeNull()
        expect(table.ai.previousChartSnapshot.value).toEqual({
            composedCharts: [],
            isChartsExpanded: false,
        })
        expect(table.composedCharts.value).toHaveLength(1)
        expect(table.composedCharts.value[0]?.spec.key).toBe('ai_chart_pure_1')
        expect(table.isChartsExpanded.value).toBe(true)
        // Zero table row refetches and zero extra /ai/chart-resolve calls
        expect(transport.getCalls).toHaveLength(0)
        expect(calls).toHaveLength(1)

        table.ai.undoLastAiQuery()
        await flushPromises()

        expect(table.ai.queryStatus.value).toBe('idle')
        expect(table.composedCharts.value).toEqual([])
        expect(table.isChartsExpanded.value).toBe(false)
        expect(transport.getCalls).toHaveLength(0)
        expect(calls).toHaveLength(1)
    })

    it('re-resolves preview when toggling non-chart chips and atomically applies/undoes combined group_by + filter + chart proposals', async () => {
        const transport = createMockTransport()
        const payload = createChartComposerPayload({
            state: {
                filters: { region: 'NA' },
                group_by: null,
            },
        })

        const spec = makeChartSpec({
            key: 'ai_chart_combined',
            x_column: 'status',
            aggregate: 'avg',
            matched_row_group_key: 'status',
            title: 'Average Order Value by Status',
        })
        const initialPreview = makePreview(spec, { based_on_row_count: 10 })
        const toggledPreview = makePreview(spec, { based_on_row_count: 25 })

        const proposal: AiQueryProposalResponse = {
            proposal_id: 'p_combined',
            schema_hash: payload.schema_hash,
            patch: {
                filters: { status: 'paid' },
                group_by: 'status',
            },
            chart_proposal: spec,
            chart_preview: initialPreview,
            validated_state: {
                ...payload.state,
                filters: { region: 'NA', status: 'paid' },
                group_by: 'status',
            },
            applied_chips: [
                { type: 'filter', key: 'status', label: 'Status', value_label: 'Paid' },
                { type: 'group_by', key: 'status', label: 'Group', value_label: 'Status' },
                {
                    type: 'chart',
                    key: spec.key,
                    label: 'Chart',
                    value_label: 'Bar — Avg of Total by Status',
                },
            ],
            explanation: 'Grouping by status and charting average order value.',
            confidence: 0.92,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }

        const resolveBodies: AiChartResolveRequestPayload[] = []
        const { client } = createStubHttpClient((req) => {
            if (req.url.endsWith('/ai/chart-resolve')) {
                const body = req.body as AiChartResolveRequestPayload
                resolveBodies.push(body)
                return {
                    status: 200,
                    headers: {},
                    data: {
                        chart_proposal: spec,
                        chart_preview:
                            body.state.filters?.['status'] === 'paid'
                                ? initialPreview
                                : toggledPreview,
                    } satisfies AiChartResolveResponse,
                }
            }
            return { status: 200, headers: {}, data: proposal }
        })

        const { table } = createScopedTable(payload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        await table.ai.submitAiQuery('Group by status and show average order value for paid')
        // Toggle off filter:status -> re-resolves preview without status filter
        table.ai.toggleProposalChip('filter:status')
        await flushPromises()

        expect(resolveBodies).toHaveLength(1)
        expect(resolveBodies[0]?.state.filters).toEqual({ region: 'NA' })
        expect(resolveBodies[0]?.state.group_by).toBe('status')
        expect(table.ai.chartPreviewOverride.value?.chart_preview.based_on_row_count).toBe(25)

        // Toggle filter:status back on -> re-resolves with status='paid'
        table.ai.toggleProposalChip('filter:status')
        await flushPromises()
        expect(resolveBodies).toHaveLength(2)
        expect(resolveBodies[1]?.state.filters).toEqual({ region: 'NA', status: 'paid' })

        // Apply combined proposal -> updates queryState AND composedCharts with zero redundant resolve calls
        const resolveCountBeforeApply = resolveBodies.length
        table.ai.applyAiProposal()
        await flushPromises()

        expect(table.queryState.value.filters).toEqual({ region: 'NA', status: 'paid' })
        expect(table.queryState.value.group_by).toBe('status')
        expect(table.composedCharts.value).toHaveLength(1)
        expect(table.isChartsExpanded.value).toBe(true)
        expect(transport.getCalls).toHaveLength(1)
        expect(resolveBodies).toHaveLength(resolveCountBeforeApply)

        // Undo reverts queryState, group_by, and composedCharts atomically
        table.ai.undoLastAiQuery()
        await flushPromises()

        expect(table.queryState.value.filters).toEqual({ region: 'NA' })
        expect(table.queryState.value.group_by).toBeNull()
        expect(table.composedCharts.value).toEqual([])
        expect(table.isChartsExpanded.value).toBe(false)
        expect(transport.getCalls).toHaveLength(2)
    })

    it('stages currency quick-filters via updateProposedChartSpec, maps pie_style to chart_type pie, and caps composedCharts at 4', async () => {
        const transport = createMockTransport()
        const payload = createChartComposerPayload()

        const pieSpec = makeChartSpec({
            key: 'ai_chart_pie_blocked',
            chart_type: 'donut',
            pie_style: true,
        })
        const blockedPreview = makePreview(pieSpec, {
            series: null,
            currency_status: 'blocked',
            currency_warning: {
                code: 'mixed_currencies_blocked',
                message: 'Cannot combine EUR, USD in a single donut chart.',
                detected_currencies: ['EUR', 'USD'],
                currency_column: 'currency',
                currency_filter_key: 'currency',
            },
        })
        const resolvedUsdPreview = makePreview(pieSpec, {
            currency_status: 'single',
            currency_warning: null,
        })

        const resolveRequests: AiChartResolveRequestPayload[] = []
        let nextQueryProposal: AiQueryProposalResponse = {
            proposal_id: 'p_pie',
            schema_hash: payload.schema_hash,
            patch: {},
            chart_proposal: pieSpec,
            chart_preview: blockedPreview,
            validated_state: payload.state,
            applied_chips: [
                { type: 'chart', key: pieSpec.key, label: 'Chart', value_label: 'Donut' },
            ],
            explanation: 'Pie chart.',
            confidence: 0.9,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }

        const { client } = createStubHttpClient((req) => {
            if (req.url.endsWith('/ai/chart-resolve')) {
                const body = req.body as AiChartResolveRequestPayload
                resolveRequests.push(body)
                return {
                    status: 200,
                    headers: {},
                    data: {
                        chart_proposal: { ...pieSpec, key: 'ai_chart_usd_pie' },
                        chart_preview: resolvedUsdPreview,
                    },
                }
            }
            return { status: 200, headers: {}, data: nextQueryProposal }
        })

        const { table } = createScopedTable(payload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        await table.ai.submitAiQuery('Pie chart of revenue by region')
        // Blocked chart cannot apply on its own
        table.ai.applyAiProposal()
        expect(table.ai.queryStatus.value).toBe('proposal')
        expect(table.composedCharts.value).toHaveLength(0)

        // Click currency pill -> sends chart_type: 'pie', strips key/matched_row_group_key/pie_style, stages filter
        await table.ai.updateProposedChartSpec({}, { currency: 'USD' })
        expect(resolveRequests).toHaveLength(1)
        expect(resolveRequests[0]?.spec.chart_type).toBe('pie')
        expect('key' in (resolveRequests[0]?.spec ?? {})).toBe(false)
        expect('matched_row_group_key' in (resolveRequests[0]?.spec ?? {})).toBe(false)
        expect('pie_style' in (resolveRequests[0]?.spec ?? {})).toBe(false)
        expect(resolveRequests[0]?.state.filters).toEqual({ currency: 'USD' })
        expect(table.ai.stagedChartFilters.value).toEqual({ currency: 'USD' })

        // Apply now applies BOTH currency filter and resolved chart
        table.ai.applyAiProposal()
        await flushPromises()
        expect(table.queryState.value.filters).toEqual({ currency: 'USD' })
        expect(table.composedCharts.value).toHaveLength(1)

        // Apply 4 more charts -> total capped at 4 (oldest evicted)
        for (let i = 2; i <= 5; i++) {
            const extraSpec = makeChartSpec({ key: `ai_chart_${i}`, title: `Chart ${i}` })
            nextQueryProposal = {
                proposal_id: `p_${i}`,
                schema_hash: payload.schema_hash,
                patch: {},
                chart_proposal: extraSpec,
                chart_preview: makePreview(extraSpec),
                validated_state: table.queryState.value,
                applied_chips: [
                    { type: 'chart', key: extraSpec.key, label: 'Chart', value_label: `Chart ${i}` },
                ],
                explanation: `Chart ${i}`,
                confidence: 0.9,
                ambiguities: [],
                dropped_fields: [],
                cached: false,
            }
            await table.ai.submitAiQuery(`Chart ${i}`)
            table.ai.applyAiProposal()
            await flushPromises()
        }

        expect(table.composedCharts.value.map((c) => c.spec.key)).toEqual([
            'ai_chart_2',
            'ai_chart_3',
            'ai_chart_4',
            'ai_chart_5',
        ])
    })

    it('keeps applied composedCharts reactive to post-Apply filter changes while ignoring pagination and aborting stale refreshes', async () => {
        const transport = createMockTransport()
        const payload = createChartComposerPayload()
        const spec = makeChartSpec({ key: 'ai_chart_live' })
        const initialPreview = makePreview(spec, { based_on_row_count: 50 })

        const proposal: AiQueryProposalResponse = {
            proposal_id: 'p_live',
            schema_hash: payload.schema_hash,
            patch: {},
            chart_proposal: spec,
            chart_preview: initialPreview,
            validated_state: payload.state,
            applied_chips: [
                { type: 'chart', key: spec.key, label: 'Chart', value_label: 'Revenue by Region' },
            ],
            explanation: 'Charting revenue.',
            confidence: 0.95,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }

        const resolveSignals: AbortSignal[] = []
        const resolveDeferreds: Array<
            ReturnType<typeof createAbortablePromise<TableHttpResponse<AiChartResolveResponse>>>
        > = []

        const { client, calls } = createStubHttpClient((req) => {
            if (req.url.endsWith('/ai/chart-resolve')) {
                if (req.signal) {
                    resolveSignals.push(req.signal)
                }
                const d = createAbortablePromise<TableHttpResponse<AiChartResolveResponse>>(req.signal)
                resolveDeferreds.push(d)
                return d.promise
            }
            return { status: 200, headers: {}, data: proposal }
        })

        const { table } = createScopedTable(payload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        await table.ai.submitAiQuery('Chart revenue by region')
        table.ai.applyAiProposal()
        await flushPromises()
        expect(calls.filter((c) => c.url.endsWith('/ai/chart-resolve'))).toHaveLength(0)

        // Pagination should NOT re-resolve composed charts
        table.setPage(2)
        await flushPromises()
        expect(calls.filter((c) => c.url.endsWith('/ai/chart-resolve'))).toHaveLength(0)

        // Filter change triggers live re-resolution
        table.setFilter('status', 'paid')
        await nextTick()
        await flushPromises()
        expect(resolveDeferreds).toHaveLength(1)
        expect(table.composedCharts.value[0]?.isRefreshing).toBe(true)

        // Rapid second filter change aborts first request
        table.setFilter('region', 'EMEA')
        await nextTick()
        await flushPromises()
        expect(resolveDeferreds).toHaveLength(2)
        expect(resolveSignals[0]?.aborted).toBe(true)
        expect(resolveSignals[1]?.aborted).toBe(false)

        resolveDeferreds[1]?.resolve({
            status: 200,
            headers: {},
            data: {
                chart_proposal: { ...spec, key: 'server_new_key_ignored' },
                chart_preview: makePreview(spec, { based_on_row_count: 7 }),
            },
        })
        await flushPromises()

        // Preserves original key and reflects latest preview
        expect(table.composedCharts.value[0]?.spec.key).toBe('ai_chart_live')
        expect(table.composedCharts.value[0]?.preview.based_on_row_count).toBe(7)
        expect(table.composedCharts.value[0]?.isRefreshing).toBeUndefined()

        // Switching chart type preserves original key
        const typePromise = table.updateComposedChartType('ai_chart_live', 'line')
        await nextTick()
        expect(resolveDeferreds).toHaveLength(3)
        const lineSpec = makeChartSpec({ key: 'server_line_key', chart_type: 'line' })
        resolveDeferreds[2]?.resolve({
            status: 200,
            headers: {},
            data: {
                chart_proposal: lineSpec,
                chart_preview: makePreview(lineSpec, { based_on_row_count: 7 }),
            },
        })
        await typePromise
        await flushPromises()

        expect(table.composedCharts.value[0]?.spec.key).toBe('ai_chart_live')
        expect(table.composedCharts.value[0]?.spec.chart_type).toBe('line')

        // Collapsing skips refresh; re-expanding catches up on stale filter
        await table.toggleCharts(false)
        table.setFilter('region', 'NA')
        await flushPromises()
        expect(resolveDeferreds).toHaveLength(3)

        await table.toggleCharts(true)
        await flushPromises()
        expect(resolveDeferreds).toHaveLength(4)
        resolveDeferreds[3]?.resolve({
            status: 200,
            headers: {},
            data: {
                chart_proposal: lineSpec,
                chart_preview: makePreview(lineSpec, { based_on_row_count: 15 }),
            },
        })
        await flushPromises()
        expect(table.composedCharts.value[0]?.preview.based_on_row_count).toBe(15)
    })
})

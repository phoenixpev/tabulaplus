import fs from 'node:fs'
import os from 'node:os'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { flushPromises, mount } from '@vue/test-utils'
import vue from '@vitejs/plugin-vue'
import { build } from 'vite'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import DataTable from '../../resources/js/components/DataTable.vue'
import {
    createColumnSchema,
    createFilterSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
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
} from '../../resources/js/types/wire'
import tabula from '../../resources/js/vite-plugin.mjs'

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

function createComposerTablePayload(overrides?: Parameters<typeof createTablePayload>[0]) {
    return createTablePayload({
        ...overrides,
        schema: {
            name: 'orders_composer',
            charts_enabled: false,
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
                max_prompt_length: 250,
                merge_mode: 'merge',
                example_prompts: [],
                allow_row_sample: false,
                ...(overrides?.schema?.ai ?? {}),
            },
            ...(overrides?.schema ?? {}),
        },
        columns: overrides?.columns ?? [
            createColumnSchema({ key: 'region', label: 'Region' }),
            createColumnSchema({ key: 'total', label: 'Total' }),
        ],
        filters: overrides?.filters ?? [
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
        rows: overrides?.rows ?? [
            createTableRow({ _key: '1', cells: { region: 'North America', total: 425000 } }),
        ],
    })
}

describe('FEAT-32: TableAiChartPreview, TableChartRenderer & TableChartStrip Integration', () => {
    const tempDirs: string[] = []

    beforeEach(() => {
        window.history.replaceState(null, '', '/')
    })

    afterEach(() => {
        while (tempDirs.length > 0) {
            const dir = tempDirs.pop()
            if (dir) {
                fs.rmSync(dir, { recursive: true, force: true })
            }
        }
    })

    it('keeps TableAiChartPreview and TableChartRenderer out of the DataTable entry bundle', async () => {
        const projectRoot = fs.mkdtempSync(path.join(os.tmpdir(), 'tabula-chart-vite-'))
        tempDirs.push(projectRoot)
        const currentDir = path.dirname(fileURLToPath(import.meta.url))
        const packageRoot = path.resolve(currentDir, '../..')

        const vendorPkgParent = path.join(projectRoot, 'vendor', 'resurgencebird')
        fs.mkdirSync(vendorPkgParent, { recursive: true })
        fs.symlinkSync(packageRoot, path.join(vendorPkgParent, 'tabulaplus'), 'dir')
        fs.symlinkSync(
            path.join(packageRoot, 'node_modules'),
            path.join(projectRoot, 'node_modules'),
            'dir',
        )
        const entryPath = path.join(projectRoot, 'entry.ts')
        fs.writeFileSync(
            entryPath,
            `import { DataTable } from '@tabula'\nexport { DataTable }\n`,
            'utf8',
        )

        const result = await build({
            root: projectRoot,
            logLevel: 'silent',
            plugins: [tabula({ hasTanStackQuery: false }), vue()],
            build: {
                write: false,
                minify: true,
                rollupOptions: { input: entryPath },
            },
        })
        const rawOutputs = Array.isArray(result) ? result : [result]
        const chunks = rawOutputs
            .flatMap((item) => ('output' in item ? item.output : []))
            .filter(
                (chunk): chunk is Extract<typeof chunk, { type: 'chunk' }> =>
                    chunk.type === 'chunk',
            )

        const entryChunk = chunks.find((c) => c.isEntry)
        expect(entryChunk).toBeDefined()
        const entryModules = entryChunk?.moduleIds ?? []
        const asyncModules = chunks.filter((c) => !c.isEntry).flatMap((c) => c.moduleIds)

        for (const lazyFile of [
            'TableAiChartPreview.vue',
            'TableChartRenderer.vue',
            'TableChartStrip.vue',
            'TableAiAssistantBar.vue',
        ]) {
            expect(entryModules.some((id) => id.endsWith(`/${lazyFile}`))).toBe(false)
            expect(asyncModules.some((id) => id.endsWith(`/${lazyFile}`))).toBe(true)
        }
    }, 30_000)

    it('renders lazy TableAiChartPreview with accessible sr-only table, switches chart type & date bucket via POST /ai/chart-resolve, and mounts/removes in TableChartStrip', async () => {
        const transport = createMockTransport()
        const payload = createComposerTablePayload()

        const lineSpec: AiChartProposalSpec = {
            key: 'ai_chart_orders_monthly',
            chart_type: 'line',
            pie_style: false,
            title: 'Monthly Order Volume',
            x_column: 'created_at',
            date_bucket: 'month',
            aggregate: 'count',
            metric_column: null,
            series_column: null,
            limit: 25,
            include_other: false,
            sort_direction: 'asc',
            matched_row_group_key: null,
        }
        const linePreview: AiChartPreviewPayload = {
            series: {
                key: lineSpec.key,
                label: lineSpec.title,
                type: 'line',
                points: [
                    { label: 'Oct 2026', value: 120 },
                    { label: 'Nov 2026', value: 240 },
                ],
                meta: { composed_by_ai: true },
            },
            multi_series: [],
            currency_status: 'not_applicable',
            currency_warning: null,
            truncated: false,
            bucket_count: 2,
            based_on_row_count: 360,
        }

        const queryProposal: AiQueryProposalResponse = {
            proposal_id: 'p_line_chart',
            schema_hash: payload.schema_hash,
            patch: {},
            chart_proposal: lineSpec,
            chart_preview: linePreview,
            validated_state: payload.state,
            applied_chips: [
                {
                    type: 'chart',
                    key: lineSpec.key,
                    label: 'Chart',
                    value_label: 'Line — Count by Created At (Monthly)',
                },
            ],
            explanation: 'Plotting monthly order volume as a line chart.',
            confidence: 0.94,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }

        const { client, calls } = createStubHttpClient((req) => {
            if (req.url.endsWith('/ai/chart-resolve')) {
                const body = req.body as AiChartResolveRequestPayload
                const resolvedType = body.spec.chart_type === 'pie' ? 'donut' : body.spec.chart_type
                const resolvedSpec: AiChartProposalSpec = {
                    ...lineSpec,
                    chart_type: resolvedType,
                    pie_style: body.spec.chart_type === 'pie',
                    date_bucket: body.spec.date_bucket,
                }
                return {
                    status: 200,
                    headers: {},
                    data: {
                        chart_proposal: resolvedSpec,
                        chart_preview: {
                            ...linePreview,
                            series: {
                                ...linePreview.series!,
                                type: resolvedType,
                                points:
                                    body.spec.date_bucket === 'week'
                                        ? [
                                              { label: 'Week 44', value: 55 },
                                              { label: 'Week 45', value: 88 },
                                          ]
                                        : linePreview.series!.points,
                            },
                        },
                    } satisfies AiChartResolveResponse,
                }
            }
            return { status: 200, headers: {}, data: queryProposal }
        })

        const wrapper = mount(DataTable, {
            props: {
                initial: payload,
                transport,
                options: { syncUrl: false, httpClient: client },
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        // Strip is NOT mounted when charts_enabled is false and composedCharts is empty
        expect(wrapper.find('[data-tabula-charts]').exists()).toBe(false)

        await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const input = wrapper.find<HTMLInputElement>('[data-tabula-ai-prompt-input]')
        expect(input.attributes('placeholder')).toBe(
            'Ask AI to filter, sort, group, or chart data...',
        )

        await input.setValue('Plot monthly order volume')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await vi.dynamicImportSettled()
        await flushPromises()

        const chartChip = wrapper.find(`[data-tabula-ai-proposal-chip="chart:${lineSpec.key}"]`)
        expect(chartChip.exists()).toBe(true)
        expect(chartChip.attributes('data-tabula-ai-chip-kind')).toBe('chart')

        const previewEl = wrapper.find('[data-tabula-ai-chart-preview]')
        expect(previewEl.exists()).toBe(true)
        expect(previewEl.find('[data-tabula-chart-svg="line"]').exists()).toBe(true)
        const srRows = previewEl.findAll('[data-tabula-chart-sr-table] tbody tr')
        expect(srRows).toHaveLength(2)
        expect(srRows[0]?.text()).toContain('Oct 2026')
        expect(srRows[0]?.text()).toContain('120')

        // Switch chart type Line -> Bar via zero-LLM /ai/chart-resolve
        await previewEl.find('[data-tabula-ai-chart-type="bar"]').trigger('click')
        await flushPromises()
        expect(calls.filter((c) => c.url.endsWith('/ai/query'))).toHaveLength(1)
        expect(calls.filter((c) => c.url.endsWith('/ai/chart-resolve'))).toHaveLength(1)
        expect(previewEl.find('[data-tabula-chart-svg="bar"]').exists()).toBe(true)

        // Switch date_bucket Month -> Week
        await previewEl.find('[data-tabula-ai-chart-bucket="week"]').trigger('click')
        await flushPromises()
        expect(calls.filter((c) => c.url.endsWith('/ai/chart-resolve'))).toHaveLength(2)
        expect(previewEl.find('[data-tabula-chart-sr-table]').text()).toContain('Week 44')

        // Apply mounts TableChartStrip with zero table row refetches
        await wrapper.find('[data-tabula-ai-apply]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(transport.getCalls).toHaveLength(0)
        const strip = wrapper.find('[data-tabula-charts]')
        expect(strip.exists()).toBe(true)
        const card = strip.find(`[data-tabula-chart-card="${lineSpec.key}"]`)
        expect(card.exists()).toBe(true)
        expect(card.attributes('data-tabula-chart-composed')).toBe('true')
        expect(card.find('[data-tabula-chart-ai-badge]').text()).toBe('AI')
        expect(card.find('[data-tabula-chart-svg="bar"]').exists()).toBe(true)

        // Switch chart type directly inside TableChartStrip card
        await card.find('select[data-tabula-chart-type-switch]').setValue('area')
        await flushPromises()
        expect(card.find('[data-tabula-chart-svg="area"]').exists()).toBe(true)

        // Remove card hides strip when charts_enabled is false
        await card.find('[data-tabula-chart-remove]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-charts]').exists()).toBe(false)

        // Undo restores idle state cleanly
        await wrapper.find('[data-tabula-ai-undo]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-applied-banner]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-charts]').exists()).toBe(false)

        wrapper.unmount()
    })

    it('formats per_bucket native currency points in TableChartRenderer sr-only table and disables Apply when chart chip is excluded on chart-only proposal', async () => {
        const transport = createMockTransport()
        const payload = createComposerTablePayload()

        const perBucketSpec: AiChartProposalSpec = {
            key: 'ai_chart_per_bucket',
            chart_type: 'bar',
            pie_style: false,
            title: 'Revenue by Currency',
            x_column: 'currency',
            date_bucket: null,
            aggregate: 'sum',
            metric_column: 'total',
            series_column: null,
            limit: 25,
            include_other: false,
            sort_direction: 'desc',
        }
        const perBucketPreview: AiChartPreviewPayload = {
            series: {
                key: perBucketSpec.key,
                label: perBucketSpec.title,
                type: 'bar',
                points: [
                    { label: 'USD', value: 50000, currency: 'USD' },
                    { label: 'JPY', value: 10000, currency: 'JPY' },
                ],
                meta: { format: 'money', in_cents: true, composed_by_ai: true },
            },
            multi_series: [],
            currency_status: 'per_bucket',
            currency_warning: {
                code: 'mixed_currencies_per_bucket',
                message: 'Values are displayed in their native currencies.',
                detected_currencies: ['JPY', 'USD'],
                currency_column: 'currency',
                currency_filter_key: 'currency',
            },
            truncated: false,
            bucket_count: 2,
            based_on_row_count: 10,
        }

        const queryProposal: AiQueryProposalResponse = {
            proposal_id: 'p_per_bucket',
            schema_hash: payload.schema_hash,
            patch: {},
            chart_proposal: perBucketSpec,
            chart_preview: perBucketPreview,
            validated_state: payload.state,
            applied_chips: [
                {
                    type: 'chart',
                    key: perBucketSpec.key,
                    label: 'Chart',
                    value_label: 'Bar — Sum of Total by Currency',
                },
            ],
            explanation: 'Showing totals per currency.',
            confidence: 0.91,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }

        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: queryProposal,
        }))

        const wrapper = mount(DataTable, {
            props: {
                initial: payload,
                transport,
                options: { syncUrl: false, httpClient: client },
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('Revenue by currency')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await vi.dynamicImportSettled()
        await flushPromises()

        const srTableText = wrapper.find('[data-tabula-chart-sr-table]').text()
        expect(srTableText).toContain('$500.00')
        expect(srTableText).toContain('10,000')
        expect(srTableText).not.toContain('10,000.00')
        expect(wrapper.find('[data-tabula-ai-chart-currency-warning]').text()).toContain(
            'Values are displayed in their native currencies.',
        )

        // Toggling off the only chip disables Apply
        const chip = wrapper.find(`[data-tabula-ai-proposal-chip="chart:${perBucketSpec.key}"]`)
        await chip.trigger('click')
        expect(wrapper.find('[data-tabula-ai-apply]').attributes('disabled')).toBeDefined()

        wrapper.unmount()
    })

    it('handles multi-currency blocked donut, 1-click currency filter pill, Switch to Bar split, and XSS escaping', async () => {
        const transport = createMockTransport()
        const payload = createComposerTablePayload()
        const xssText = '<img src=x onerror=alert(1)><script>window.__chartXss=1</script>'

        const blockedPieSpec: AiChartProposalSpec = {
            key: 'ai_chart_currency_mix',
            chart_type: 'donut',
            pie_style: true,
            title: `Revenue ${xssText}`,
            x_column: 'region',
            date_bucket: null,
            aggregate: 'sum',
            metric_column: 'total',
            series_column: null,
            limit: 25,
            include_other: true,
            sort_direction: 'desc',
        }
        const blockedPreview: AiChartPreviewPayload = {
            series: null,
            multi_series: [],
            currency_status: 'blocked',
            currency_warning: {
                code: 'mixed_currencies_blocked',
                message: `Cannot combine EUR, USD in a single donut chart. ${xssText}`,
                detected_currencies: ['EUR', 'USD'],
                currency_column: 'currency',
                currency_filter_key: 'currency',
            },
            truncated: false,
            bucket_count: 0,
            based_on_row_count: 15,
        }

        const initialProposal: AiQueryProposalResponse = {
            proposal_id: 'p_blocked_pie',
            schema_hash: payload.schema_hash,
            patch: {},
            chart_proposal: blockedPieSpec,
            chart_preview: blockedPreview,
            validated_state: payload.state,
            applied_chips: [
                { type: 'chart', key: blockedPieSpec.key, label: 'Chart', value_label: xssText },
            ],
            explanation: 'Revenue mix by region.',
            confidence: 0.9,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }

        const { client } = createStubHttpClient((req) => {
            if (req.url.endsWith('/ai/chart-resolve')) {
                const body = req.body as AiChartResolveRequestPayload
                if (body.spec.chart_type === 'bar') {
                    const barSpec: AiChartProposalSpec = {
                        ...blockedPieSpec,
                        chart_type: 'bar',
                        pie_style: false,
                    }
                    return {
                        status: 200,
                        headers: {},
                        data: {
                            chart_proposal: barSpec,
                            chart_preview: {
                                series: null,
                                multi_series: [
                                    {
                                        key: 's_usd',
                                        label: 'USD',
                                        type: 'bar',
                                        points: [{ label: 'North America', value: 50000 }],
                                        meta: { format: 'money', currency: 'USD', in_cents: true },
                                    },
                                    {
                                        key: 's_eur',
                                        label: 'EUR',
                                        type: 'bar',
                                        points: [{ label: 'EMEA', value: 30000 }],
                                        meta: { format: 'money', currency: 'EUR', in_cents: true },
                                    },
                                ],
                                currency_status: 'split',
                                currency_warning: {
                                    code: 'mixed_currencies_split',
                                    message: 'Split into USD, EUR series.',
                                    detected_currencies: ['EUR', 'USD'],
                                    currency_column: 'currency',
                                    currency_filter_key: 'currency',
                                },
                                truncated: false,
                                bucket_count: 2,
                                based_on_row_count: 15,
                            },
                        } satisfies AiChartResolveResponse,
                    }
                }

                if (
                    (body.spec.chart_type === 'donut' || body.spec.chart_type === 'pie') &&
                    !body.state.filters?.['currency']
                ) {
                    return {
                        status: 200,
                        headers: {},
                        data: {
                            chart_proposal: blockedPieSpec,
                            chart_preview: blockedPreview,
                        } satisfies AiChartResolveResponse,
                    }
                }

                return {
                    status: 200,
                    headers: {},
                    data: {
                        chart_proposal: blockedPieSpec,
                        chart_preview: {
                            series: {
                                key: blockedPieSpec.key,
                                label: blockedPieSpec.title,
                                type: 'donut',
                                points: [
                                    {
                                        label: `NA ${xssText}`,
                                        value: 50000,
                                        formatted: '$500.00',
                                    },
                                ],
                                meta: {
                                    format: 'money',
                                    currency: 'USD',
                                    in_cents: true,
                                    pie_style: true,
                                },
                            },
                            multi_series: [],
                            currency_status: 'single',
                            currency_warning: null,
                            truncated: true,
                            bucket_count: 1,
                            based_on_row_count: 8,
                        },
                    } satisfies AiChartResolveResponse,
                }
            }
            return { status: 200, headers: {}, data: initialProposal }
        })

        const wrapper = mount(DataTable, {
            props: {
                initial: payload,
                transport,
                options: { syncUrl: false, httpClient: client },
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('Pie chart of revenue')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await vi.dynamicImportSettled()
        await flushPromises()

        // Blocked chart warning + XSS escaped text + Apply disabled
        const warningBanner = wrapper.find('[data-tabula-ai-chart-currency-warning]')
        expect(warningBanner.exists()).toBe(true)
        expect(warningBanner.text()).toContain(xssText)
        expect(wrapper.find('[data-tabula-ai-assistant-bar]').findAll('script')).toHaveLength(0)
        expect(wrapper.find('[data-tabula-ai-assistant-bar]').findAll('img')).toHaveLength(0)

        const applyBtn = wrapper.find('[data-tabula-ai-apply]')
        expect(applyBtn.attributes('disabled')).toBeDefined()

        // Clicking Switch to Bar (split by currency) directly unblocks and renders multi-series grouped bars
        await wrapper.find('[data-tabula-ai-chart-switch-split]').trigger('click')
        await flushPromises()
        expect(applyBtn.attributes('disabled')).toBeUndefined()
        expect(wrapper.find('[data-tabula-ai-chart-preview] [data-tabula-chart-svg="bar"]').exists()).toBe(
            true,
        )
        expect(wrapper.find('[data-tabula-ai-chart-preview] [data-tabula-chart-legend]').text()).toContain(
            'USD',
        )
        expect(wrapper.find('[data-tabula-ai-chart-preview] [data-tabula-chart-legend]').text()).toContain(
            'EUR',
        )

        // Switching back to donut and clicking currency pill resolves single-currency filled pie and re-enables Apply
        await wrapper.find('[data-tabula-ai-chart-type="donut"]').trigger('click')
        await flushPromises()
        await wrapper.find('[data-tabula-ai-chart-currency-option="USD"]').trigger('click')
        await flushPromises()

        expect(applyBtn.attributes('disabled')).toBeUndefined()
        const donutSvg = wrapper.find('[data-tabula-ai-chart-preview] [data-tabula-chart-svg="donut"]')
        expect(donutSvg.exists()).toBe(true)
        expect(donutSvg.find('circle')?.attributes('stroke-width')).toBe('40')
        expect(donutSvg.find('circle')?.attributes('r')).toBe('20')
        expect(wrapper.find('[data-tabula-ai-chart-truncated]').text()).toContain('Showing top 1 buckets')
        expect(wrapper.find('[data-tabula-ai-chart-preview]').findAll('script')).toHaveLength(0)
        expect(wrapper.find('[data-tabula-ai-chart-preview]').findAll('img')).toHaveLength(0)

        // Toggling off the chart chip hides the lazy preview card
        await wrapper.find(`[data-tabula-ai-proposal-chip="chart:${blockedPieSpec.key}"]`).trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-chart-preview]').exists()).toBe(false)

        wrapper.unmount()
    })
})

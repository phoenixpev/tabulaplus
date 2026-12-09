import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, type EffectScope } from 'vue'
import DataTable from '../../resources/js/components/DataTable.vue'
import TableAiOutlierCards from '../../resources/js/components/TableAiOutlierCards.vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import {
    TableHttpError,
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
    AiOutlierInvestigationResponse,
    AiSummaryResponse,
} from '../../resources/js/types/wire'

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

function createOutlierPayload(overrides?: Parameters<typeof createTablePayload>[0]) {
    return createTablePayload({
        ...overrides,
        schema: {
            name: 'orders_outliers',
            command_palette: true,
            capabilities: {
                ai_query: true,
                ai_summarize: true,
                ai_outlier_investigation: true,
                ...(overrides?.schema?.capabilities ?? {}),
            },
            ai: {
                query: true,
                summarize: true,
                import_assist: false,
                outlier_investigation: true,
                max_prompt_length: 200,
                merge_mode: 'merge',
                example_prompts: ['Find unusually high orders'],
                allow_row_sample: false,
                ...(overrides?.schema?.ai ?? {}),
            },
            ...(overrides?.schema ?? {}),
        },
        columns: overrides?.columns ?? [
            createColumnSchema({ key: 'id', label: 'ID', sortable: true }),
            createColumnSchema({ key: 'amount_cents', label: 'Amount', sortable: true }),
            createColumnSchema({ key: 'status', label: 'Status' }),
        ],
        filters: overrides?.filters ?? [
            createFilterSchema({
                key: 'amount',
                label: 'Amount',
                type: 'number_range',
            }),
            createFilterSchema({
                key: 'status',
                label: 'Status',
                type: 'select',
                options: [
                    { value: 'completed', label: 'Completed' },
                    { value: 'pending', label: 'Pending' },
                ],
            }),
        ],
        rows: overrides?.rows ?? [
            createTableRow({
                _key: '1',
                cells: { id: 1, amount_cents: 500000, status: 'completed' },
            }),
        ],
    })
}

function createFindingsResponse(
    overrides?: Partial<AiOutlierInvestigationResponse>,
): AiOutlierInvestigationResponse {
    const baseState = createOutlierPayload().state
    return {
        investigation_id: 'inv_res_1',
        schema_hash: 'mock-schema-hash',
        status: 'findings',
        summary: 'Detected 14 extreme high-value orders and 19 missing shipping dates.',
        cards: [
            {
                id: 'inv_1',
                category: 'numeric_outlier',
                severity: 'warning',
                title: 'High amount outliers (> $4,250)',
                explanation: '14 orders exceed the upper outlier fence.',
                column_keys: ['amount_cents'],
                metric_badge: '> $4,250 · 14 rows',
                estimated_row_count: 14,
                estimated_row_count_is_exact: true,
                confidence: 0.94,
                patch: {
                    filters: { amount: { min: 4250 } },
                    sort: [{ column: 'amount_cents', direction: 'desc' }],
                },
                validated_state: {
                    ...baseState,
                    filters: { amount: { min: 4250 } },
                    sort: [{ column: 'amount_cents', direction: 'desc' }],
                },
                applied_chips: [
                    { type: 'filter', key: 'amount', label: 'Amount', value_label: '>= 4250' },
                    { type: 'sort', key: 'amount_cents', label: 'Amount', value_label: 'Descending' },
                ],
            },
            {
                id: 'inv_2',
                category: 'cross_column_inconsistency',
                severity: 'critical',
                title: 'Completed orders missing shipped_at',
                explanation: '19 of 226 completed orders have a null shipped_at timestamp.',
                column_keys: ['status'],
                metric_badge: '19 rows · 8.4% missing',
                estimated_row_count: 19,
                estimated_row_count_is_exact: true,
                confidence: 0.96,
                patch: {
                    filters: { status: 'completed' },
                },
                validated_state: {
                    ...baseState,
                    filters: { status: 'completed' },
                },
                applied_chips: [
                    { type: 'filter', key: 'status', label: 'Status', value_label: 'Completed' },
                ],
            },
            {
                id: 'inv_3',
                category: 'date_anomaly',
                severity: 'info',
                title: 'Future-dated order timestamps',
                explanation: '2 orders have dates in the future.',
                column_keys: ['created_at'],
                metric_badge: null,
                estimated_row_count: 2,
                estimated_row_count_is_exact: false,
                confidence: 0.81,
                patch: { search: 'future' },
                validated_state: { ...baseState, search: 'future' },
                applied_chips: [
                    { type: 'search', key: 'search', label: 'Search', value_label: 'future' },
                ],
            },
        ],
        profiled_row_count: 4820,
        profiled_column_count: 9,
        profile_truncated: false,
        dropped_cards: [],
        cached: false,
        generated_at: '2026-12-09T01:15:00Z',
        ...overrides,
    }
}

describe('TableAiOutlierCards & FEAT-24 UI Integration', () => {
    const activeScopes: EffectScope[] = []

    function createScopedTable(
        ...args: Parameters<typeof useServerTable>
    ): ReturnType<typeof useServerTable> {
        const scope = effectScope()
        activeScopes.push(scope)
        let instance: ReturnType<typeof useServerTable> | undefined
        scope.run(() => {
            instance = useServerTable(...args)
        })
        if (!instance) {
            throw new Error('Failed to create scoped table.')
        }
        return instance
    }

    beforeEach(() => {
        window.history.replaceState(null, '', '/')
    })

    afterEach(() => {
        while (activeScopes.length > 0) {
            activeScopes.pop()?.stop()
        }
    })

    it('renders privacy badge, loading state, 1-3 severity cards, applied chips, truncated notice, clean state, errors, and escapes XSS safely', async () => {
        const transport = createMockTransport()
        let nextError: TableHttpError | null = null
        let resolvePending: ((res: TableHttpResponse<AiOutlierInvestigationResponse>) => void) | null =
            null
        const xssString = '<img src=x onerror=alert(1)><script>window.__outlierXss=1</script>'
        let nextData: AiOutlierInvestigationResponse = createFindingsResponse({
            summary: `Summary ${xssString}`,
            profile_truncated: true,
            cards: [
                {
                    ...createFindingsResponse().cards[0]!,
                    title: `Title ${xssString}`,
                    explanation: `Explain ${xssString}`,
                    metric_badge: `Badge ${xssString}`,
                    applied_chips: [
                        { type: 'filter', key: 'amount', label: 'Amount', value_label: xssString },
                    ],
                },
                createFindingsResponse().cards[1]!,
                createFindingsResponse().cards[2]!,
            ],
        })

        const { client } = createStubHttpClient(() => {
            if (nextError) {
                return Promise.reject(nextError)
            }
            if (resolvePending !== null) {
                return new Promise<TableHttpResponse<AiOutlierInvestigationResponse>>((resolve) => {
                    resolvePending = resolve
                })
            }
            return Promise.resolve({ status: 200, headers: {}, data: nextData })
        })

        const table = createScopedTable(createOutlierPayload(), {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        const wrapper = mount(TableAiOutlierCards, {
            props: {
                table,
                ui: { aiOutlierCards: 'custom-outlier-cards-class' },
            },
        })

        // Hidden while idle
        expect(wrapper.find('[data-tabula-ai-outlier-cards]').exists()).toBe(false)

        // Trigger loading state and verify role="status"
        resolvePending = () => {}
        const reqPromise = table.ai.requestOutlierInvestigation(null)
        await flushPromises()
        const loadingEl = wrapper.find('[data-tabula-ai-outlier-loading]')
        expect(loadingEl.exists()).toBe(true)
        expect(loadingEl.attributes('role')).toBe('status')
        expect(loadingEl.text()).toBe('Scanning column distributions for outliers...')

        resolvePending({ status: 200, headers: {}, data: nextData })
        resolvePending = null
        await reqPromise
        await flushPromises()

        const root = wrapper.find('[data-tabula-ai-outlier-cards]')
        expect(root.exists()).toBe(true)
        expect(root.classes()).toContain('custom-outlier-cards-class')
        expect(wrapper.find('[data-tabula-ai-outlier-privacy-badge]').text()).toBe(
            'Distribution stats only — 0 raw rows sent',
        )
        expect(root.text()).toContain('Based on bounded statistical profile')

        const cards = wrapper.findAll('[data-tabula-ai-outlier-card]')
        expect(cards).toHaveLength(3)
        expect(cards[0]?.attributes('data-tabula-ai-outlier-severity')).toBe('warning')
        expect(cards[1]?.attributes('data-tabula-ai-outlier-severity')).toBe('critical')
        expect(cards[2]?.attributes('data-tabula-ai-outlier-severity')).toBe('info')
        expect(cards[2]?.text()).toContain('~2 rows')

        // Strict XSS escaping (no raw HTML nodes injected)
        expect(root.text()).toContain(xssString)
        expect(root.findAll('img')).toHaveLength(0)
        expect(root.findAll('script')).toHaveLength(0)

        // Inspect emits 'inspect' with clicked card
        await cards[0]!.find('[data-tabula-ai-outlier-inspect]').trigger('click')
        expect(wrapper.emitted('inspect')).toEqual([[nextData.cards[0]]])

        // Clean state & empty dataset state
        nextData = createFindingsResponse({
            status: 'clean',
            summary: 'All clear.',
            cards: [],
            profile_truncated: false,
        })
        await table.ai.requestOutlierInvestigation(null)
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-outlier-clean]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-ai-outlier-clean]').text()).toContain(
            'No significant outliers or data-quality issues detected in the current view.',
        )

        nextData = createFindingsResponse({
            status: 'clean',
            summary: '',
            cards: [],
            profiled_row_count: 0,
            profile_truncated: false,
        })
        await table.ai.requestOutlierInvestigation(null)
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-outlier-clean]').text()).toContain(
            'No matching rows to investigate.',
        )

        // 504 timeout error state with role="alert"
        nextError = new TableHttpError({
            message: 'Gateway Timeout',
            status: 504,
            code: 'query_timeout',
            detail: 'SQL execution exceeded 3000ms',
        })
        await table.ai.requestOutlierInvestigation(null)
        await flushPromises()
        const errEl = wrapper.find('[data-tabula-ai-outlier-error]')
        expect(errEl.exists()).toBe(true)
        expect(errEl.attributes('role')).toBe('alert')
        expect(errEl.text()).toContain('This query took too long. Try narrowing your filters.')
        expect(wrapper.find('[data-tabula-ai-outlier-error-detail]').text()).toBe(
            'SQL execution exceeded 3000ms',
        )

        // Dismiss clears cards and hides container
        await wrapper.find('[data-tabula-ai-outlier-dismiss]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-outlier-cards]').exists()).toBe(false)
        expect(table.ai.outlierStatus.value).toBe('idle')

        wrapper.unmount()
    })

    it('supports outlier-only mode in DataTable (toolbar, command palette, assistant bar, 1-click inspect + undo, and Escape focus restore)', async () => {
        const transport = createMockTransport()
        const findings = createFindingsResponse()
        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: findings,
        }))

        const payload = createOutlierPayload({
            schema: {
                capabilities: {
                    ai_query: false,
                    ai_summarize: false,
                    ai_outlier_investigation: true,
                },
                ai: {
                    query: false,
                    summarize: false,
                    import_assist: false,
                    outlier_investigation: true,
                    max_prompt_length: 200,
                    merge_mode: 'merge',
                    example_prompts: ['Find unusually high orders'],
                    allow_row_sample: false,
                },
            },
            state: {
                page: 2,
                filters: {},
            },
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

        // Query trigger is hidden, investigate trigger is visible
        expect(wrapper.find('[data-tabula-ai-query-trigger]').exists()).toBe(false)
        const trigger = wrapper.find('[data-tabula-ai-investigate-trigger]')
        expect(trigger.exists()).toBe(true)
        ;(trigger.element as HTMLElement).focus()

        // Command palette exposes ai:investigate
        await wrapper.find('[data-tabula-command-palette-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        const cmdItem = wrapper.find('[data-tabula-command-item="ai:investigate"]')
        expect(cmdItem.exists()).toBe(true)
        await cmdItem.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        // Assistant bar opens in outlier-only mode (no query submit button, investigate button visible)
        const bar = wrapper.find('[data-tabula-ai-assistant-bar]')
        expect(bar.exists()).toBe(true)
        expect(wrapper.find('[data-tabula-ai-submit]').exists()).toBe(false)
        const investigateBtn = wrapper.find('[data-tabula-ai-investigate-outliers]')
        expect(investigateBtn.exists()).toBe(true)

        // Clicking an example prompt in outlier-only mode triggers /ai/investigate
        const exampleBtn = wrapper.find('[data-tabula-ai-example-prompt]')
        expect(exampleBtn.exists()).toBe(true)
        await exampleBtn.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(calls).toHaveLength(1)
        expect(calls[0]?.url).toBe('/tabula/test-table/ai/investigate')
        expect(calls[0]?.body).toMatchObject({ prompt: 'Find unusually high orders' })

        // Submitting the form directly (e.g. pressing Enter) in outlier-only mode also calls /ai/investigate
        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('Check shipping delays')
        await bar.find('form').trigger('submit')
        await flushPromises()
        expect(calls).toHaveLength(2)
        expect(calls[1]?.body).toMatchObject({ prompt: 'Check shipping delays' })

        // Clicking Investigate Outliers explicitly calls /ai/investigate too
        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('Find unusually high orders')
        await investigateBtn.trigger('click')
        await flushPromises()

        expect(calls).toHaveLength(3)
        expect(calls[2]?.url).toBe('/tabula/test-table/ai/investigate')
        expect(calls[2]?.body).toMatchObject({ prompt: 'Find unusually high orders' })

        const cards = wrapper.findAll('[data-tabula-ai-outlier-card]')
        expect(cards).toHaveLength(3)

        // Click Inspect in Table on first card -> applies filter & sort, resets page: 1, shows Active & Undo banner
        await cards[0]!.find('[data-tabula-ai-outlier-inspect]').trigger('click')
        await flushPromises()

        expect(transport.getCalls.at(-1)?.state.filters).toEqual({ amount: { min: 4250 } })
        expect(transport.getCalls.at(-1)?.state.sort).toEqual([
            { column: 'amount_cents', direction: 'desc' },
        ])
        expect(transport.getCalls.at(-1)?.state.page).toBe(1)
        expect(cards[0]!.text()).toContain('Active')

        const appliedBanner = wrapper.find('[data-tabula-ai-applied-banner]')
        expect(appliedBanner.exists()).toBe(true)
        expect(appliedBanner.text()).toContain('Inspecting: High amount outliers (> $4,250)')

        // 1-Click Undo restores exact pre-inspection state (page: 2, empty filters)
        await wrapper.find('[data-tabula-ai-undo]').trigger('click')
        await flushPromises()
        expect(transport.getCalls.at(-1)?.state.filters).toEqual({})
        expect(transport.getCalls.at(-1)?.state.sort).toEqual([])
        expect(transport.getCalls.at(-1)?.state.page).toBe(2)

        // Escape dismisses bar and restores focus to investigate trigger
        const input = wrapper.find('[data-tabula-ai-prompt-input]')
        ;(input.element as HTMLElement).focus()
        await bar.trigger('keydown.escape')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-assistant-bar]').exists()).toBe(false)
        expect(document.activeElement).toBe(trigger.element)

        wrapper.unmount()
    })

    it('integrates with TableAiSummaryDrawer without double-applying card state on inspect', async () => {
        const transport = createMockTransport()
        const summaryRes: AiSummaryResponse = {
            headline: 'Order volume steady',
            bullets: ['14 high-value orders'],
            anomalies: [],
            suggested_follow_ups: [],
            based_on_row_count: 100,
            included_row_sample: false,
            cached: false,
            generated_at: '2026-12-09T01:10:00Z',
        }
        const findings = createFindingsResponse()

        const { client, calls } = createStubHttpClient((req) => {
            if (req.url.endsWith('/ai/summarize')) {
                return { status: 200, headers: {}, data: summaryRes }
            }
            return { status: 200, headers: {}, data: findings }
        })

        const payload = createOutlierPayload({
            state: {
                page: 4,
                filters: { status: 'pending' },
            },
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

        // Open summary drawer (when assistant bar has never been opened yet)
        await wrapper.find('[data-tabula-ai-summarize-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const drawer = wrapper.find('[data-tabula-ai-summary-drawer]')
        expect(drawer.exists()).toBe(true)

        const drawerInvestigateBtn = wrapper.find('[data-tabula-ai-summary-investigate]')
        expect(drawerInvestigateBtn.exists()).toBe(true)
        await drawerInvestigateBtn.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(calls.some((c) => c.url.endsWith('/ai/investigate'))).toBe(true)
        expect(drawer.findAll('[data-tabula-ai-outlier-card]')).toHaveLength(3)

        const getCallsBeforeInspect = transport.getCalls.length

        // Click Inspect on first card inside drawer -> applies ONCE, closes drawer, opens assistant bar with Undo
        await drawer.find('[data-tabula-ai-outlier-inspect]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        // Exactly ONE transport fetch triggered (proves no double-apply!)
        expect(transport.getCalls.length - getCallsBeforeInspect).toBe(1)
        expect(transport.getCalls.at(-1)?.state.filters).toEqual({
            status: 'pending',
            amount: { min: 4250 },
        })
        expect(transport.getCalls.at(-1)?.state.page).toBe(1)

        // Drawer closed and assistant bar opened with undo banner
        expect(wrapper.find('[data-tabula-ai-summary-drawer]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-ai-assistant-bar]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-ai-applied-banner]').text()).toContain(
            'Inspecting: High amount outliers (> $4,250)',
        )

        // 1-Click Undo MUST restore exact pre-inspect state (page: 4, filters: { status: 'pending' })
        // If applyOutlierCard had been called twice, Undo would revert to { status: 'pending', amount: { min: 4250 } }!
        await wrapper.find('[data-tabula-ai-undo]').trigger('click')
        await flushPromises()
        expect(transport.getCalls.at(-1)?.state.filters).toEqual({ status: 'pending' })
        expect(transport.getCalls.at(-1)?.state.sort).toEqual([])
        expect(transport.getCalls.at(-1)?.state.page).toBe(4)

        wrapper.unmount()
    })

    it('hides summary investigate button and never mounts TableAiOutlierCards when ai_outlier_investigation is false', async () => {
        const transport = createMockTransport()
        const summaryRes: AiSummaryResponse = {
            headline: 'Order volume steady',
            bullets: [],
            anomalies: [],
            suggested_follow_ups: [],
            based_on_row_count: 10,
            included_row_sample: false,
            cached: false,
            generated_at: '2026-12-09T01:10:00Z',
        }
        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: summaryRes,
        }))

        const payload = createOutlierPayload({
            schema: {
                capabilities: {
                    ai_query: true,
                    ai_summarize: true,
                    ai_outlier_investigation: false,
                },
                ai: {
                    query: true,
                    summarize: true,
                    import_assist: false,
                    outlier_investigation: false,
                    max_prompt_length: 200,
                    merge_mode: 'merge',
                    example_prompts: [],
                    allow_row_sample: false,
                },
            },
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
        expect(wrapper.find('[data-tabula-ai-investigate-outliers]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-ai-outlier-cards]').exists()).toBe(false)

        await wrapper.find('[data-tabula-ai-summarize-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-summary-investigate]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-ai-outlier-cards]').exists()).toBe(false)

        wrapper.unmount()
    })
})

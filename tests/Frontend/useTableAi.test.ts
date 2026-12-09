import { flushPromises } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, nextTick, type EffectScope } from 'vue'
import { useTableAi } from '../../resources/js/composables/useTableAi'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import { TabulaPlugin } from '../../resources/js/plugin'
import {
    TableHttpError,
    createColumnSchema,
    createFilterSchema,
    createMockTransport,
    createTablePayload,
} from '../../resources/js/testing'
import type { TableHttpClient, TableHttpRequest, TableHttpResponse } from '../../resources/js/types/transport'
import type {
    AiFormulaProposalResponse,
    AiImportAssistResponse,
    AiOutlierInvestigationResponse,
    AiQueryProposalResponse,
    AiSummaryResponse,
} from '../../resources/js/types/wire'
import { computed, defineComponent, h, ref } from 'vue'
import { mount } from '@vue/test-utils'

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

function createAiEnabledPayload(overrides?: Parameters<typeof createTablePayload>[0]) {
    return createTablePayload({
        ...overrides,
        schema: {
            name: 'orders',
            capabilities: {
                ai_query: true,
                ai_summarize: true,
                ai_import_assist: true,
                ai_outlier_investigation: true,
                imports: true,
                ...(overrides?.schema?.capabilities ?? {}),
            },
            ai: {
                query: true,
                summarize: true,
                import_assist: true,
                outlier_investigation: true,
                max_prompt_length: 500,
                merge_mode: 'merge',
                example_prompts: ['Paid orders over $10k'],
                allow_row_sample: false,
                ...(overrides?.schema?.ai ?? {}),
            },
            tabs: overrides?.schema?.tabs ?? [
                { key: 'all', label: 'All', badge_tone: 'neutral', defaults: null },
                { key: 'open', label: 'Open', badge_tone: 'info', defaults: null },
            ],
            filter_presets: overrides?.schema?.filter_presets ?? [
                { key: 'vip', label: 'VIP Accounts' },
            ],
            group_by_options: overrides?.schema?.group_by_options ?? [
                { key: 'region', label: 'Region' },
            ],
            ...(overrides?.schema ?? {}),
        },
        columns: overrides?.columns ?? [
            createColumnSchema({ key: 'id', label: 'ID', sortable: true }),
            createColumnSchema({ key: 'name', label: 'Customer', sortable: true, searchable: true }),
            createColumnSchema({ key: 'total', label: 'Total', sortable: true }),
        ],
        filters: overrides?.filters ?? [
            createFilterSchema({
                key: 'status',
                label: 'Status',
                type: 'select',
                options: [
                    { value: 'paid', label: 'Paid' },
                    { value: 'unpaid', label: 'Unpaid' },
                ],
            }),
            createFilterSchema({
                key: 'country',
                label: 'Country',
                type: 'select',
                options: [{ value: 'US', label: 'United States' }],
            }),
        ],
    })
}

describe('useTableAi', () => {
    const activeScopes: EffectScope[] = []

    function createScopedTable(
        ...args: Parameters<typeof useServerTable>
    ): {
        scope: EffectScope
        table: ReturnType<typeof useServerTable>
    } {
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

    it('makes zero HTTP requests on initialization and guards disabled capabilities', async () => {
        const transport = createMockTransport()
        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: {},
        }))

        const disabledPayload = createTablePayload()
        const { table: disabledTable } = createScopedTable(disabledPayload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        expect(disabledTable.ai.canQuery.value).toBe(false)
        expect(disabledTable.ai.canSummarize.value).toBe(false)
        expect(disabledTable.ai.canImportAssist.value).toBe(false)
        expect(disabledTable.ai.canAuthorFormula.value).toBe(false)
        expect(disabledTable.ai.canInvestigateOutliers.value).toBe(false)
        expect(disabledTable.ai.queryStatus.value).toBe('idle')
        expect(disabledTable.ai.formulaStatus.value).toBe('idle')
        expect(disabledTable.ai.outlierStatus.value).toBe('idle')
        expect(calls).toHaveLength(0)

        expect(await disabledTable.ai.submitAiQuery('paid orders')).toBeNull()
        expect(await disabledTable.ai.requestAiSummary()).toBeNull()
        expect(await disabledTable.ai.requestAiImportAssist('tok_1')).toBeNull()
        expect(await disabledTable.ai.authorFormula('average price')).toBeNull()
        expect(await disabledTable.ai.requestOutlierInvestigation('outliers')).toBeNull()
        expect(calls).toHaveLength(0)

        const enabledPayload = createAiEnabledPayload()
        const { table: enabledTable } = createScopedTable(enabledPayload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })
        expect(enabledTable.ai.canQuery.value).toBe(true)
        expect(enabledTable.ai.canSummarize.value).toBe(true)
        expect(enabledTable.ai.canImportAssist.value).toBe(true)
        expect(enabledTable.ai.canInvestigateOutliers.value).toBe(true)
        expect(calls).toHaveLength(0)
        expect(transport.getCalls).toHaveLength(0)
    })

    it('transitions loading -> proposal without mutating queryState, applies atomically, and restores exact state on Undo', async () => {
        const transport = createMockTransport()
        const deferred = createAbortablePromise<TableHttpResponse<AiQueryProposalResponse>>()
        const { client, calls } = createStubHttpClient(() => deferred.promise)

        const payload = createAiEnabledPayload({
            state: {
                page: 3,
                search: 'alice',
                filters: { country: 'US' },
                sort: [{ column: 'name', direction: 'asc' }],
                tab: 'all',
            },
        })

        const { table } = createScopedTable(payload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        const beforeState = JSON.parse(JSON.stringify(table.queryState.value))

        const submitPromise = table.ai.submitAiQuery('  unpaid orders sorted by total  ')
        expect(table.ai.queryStatus.value).toBe('loading')
        expect(table.queryState.value).toEqual(beforeState)
        expect(transport.getCalls).toHaveLength(0)
        expect(calls).toHaveLength(1)
        expect(calls[0]?.url).toBe('/tabula/test-table/ai/query')
        expect(calls[0]?.method).toBe('POST')
        expect(calls[0]?.body).toMatchObject({
            prompt: 'unpaid orders sorted by total',
            merge_mode: 'merge',
        })

        const proposalResponse: AiQueryProposalResponse = {
            proposal_id: '01HQAI00000000000000000001',
            schema_hash: 'mock-schema-hash',
            patch: {
                search: 'enterprise',
                filters: { status: 'unpaid' },
                sort: [{ column: 'total', direction: 'desc' }],
                date_start: '2026-01-01',
                date_end: '2026-01-31',
                date_period: 'month',
            },
            validated_state: {
                ...beforeState,
                page: 1,
                cursor: null,
                search: 'enterprise',
                filters: { country: 'US', status: 'unpaid' },
                sort: [{ column: 'total', direction: 'desc' }],
                date_start: '2026-01-01',
                date_end: '2026-01-31',
                date_period: 'month',
            },
            applied_chips: [
                { type: 'search', key: 'search', label: 'Search', value_label: 'enterprise' },
                { type: 'filter', key: 'status', label: 'Status', value_label: 'Unpaid' },
                { type: 'sort', key: 'total', label: 'Sort', value_label: 'Total desc' },
                { type: 'date_window', key: 'date_window', label: 'Date', value_label: 'Jan 2026' },
            ],
            explanation: 'Filtered unpaid enterprise orders sorted by total descending.',
            confidence: 0.94,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }

        deferred.resolve({ status: 200, headers: {}, data: proposalResponse })
        await submitPromise

        expect(table.ai.queryStatus.value).toBe('proposal')
        expect(table.ai.proposal.value).toEqual(proposalResponse)
        // queryState MUST NOT mutate prior to applyAiProposal()
        expect(table.queryState.value).toEqual(beforeState)
        expect(transport.getCalls).toHaveLength(0)

        table.ai.applyAiProposal()
        await flushPromises()

        expect(table.ai.queryStatus.value).toBe('applied')
        expect(table.ai.lastAppliedExplanation.value).toBe(proposalResponse.explanation)
        expect(table.queryState.value.page).toBe(1)
        expect(table.queryState.value.cursor).toBeNull()
        expect(table.queryState.value.search).toBe('enterprise')
        expect(table.searchInput.value).toBe('enterprise')
        expect(table.queryState.value.filters).toEqual({ country: 'US', status: 'unpaid' })
        expect(table.queryState.value.sort).toEqual([{ column: 'total', direction: 'desc' }])
        expect(table.queryState.value.date_start).toBe('2026-01-01')
        expect(transport.getCalls).toHaveLength(1)

        table.ai.undoLastAiQuery()
        await flushPromises()

        expect(table.ai.queryStatus.value).toBe('idle')
        expect(table.ai.lastAppliedExplanation.value).toBeNull()
        expect(table.ai.previousStateSnapshot.value).toBeNull()
        expect(table.searchInput.value).toBe('alice')
        expect(table.queryState.value).toEqual(beforeState)
        expect(transport.getCalls).toHaveLength(2)
    })

    it('supports toggleProposalChip and merge_mode replace without committing excluded chips', async () => {
        const transport = createMockTransport()
        const proposal: AiQueryProposalResponse = {
            proposal_id: '01HQAI00000000000000000002',
            schema_hash: 'mock-schema-hash',
            patch: {
                search: 'acme',
                filters: { status: 'paid' },
                sort: [{ column: 'total', direction: 'desc' }],
                tab: 'open',
                filter_presets: ['vip'],
                group_by: 'region',
            },
            validated_state: createAiEnabledPayload().state,
            applied_chips: [
                { type: 'search', key: 'search', label: 'Search', value_label: 'acme' },
                { type: 'filter', key: 'status', label: 'Status', value_label: 'Paid' },
                { type: 'sort', key: 'total', label: 'Sort', value_label: 'Total desc' },
                { type: 'tab', key: 'open', label: 'Tab', value_label: 'Open' },
                { type: 'preset', key: 'vip', label: 'Preset', value_label: 'VIP Accounts' },
                { type: 'group_by', key: 'region', label: 'Group', value_label: 'Region' },
            ],
            explanation: 'Applied replace query.',
            confidence: 0.9,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }

        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: proposal,
        }))

        const payload = createAiEnabledPayload({
            state: {
                filters: { country: 'US' },
                search: 'old',
            },
        })

        const { table } = createScopedTable(payload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        await table.ai.submitAiQuery('acme paid orders', { mergeMode: 'replace' })
        table.ai.toggleProposalChip('filter:status')
        table.ai.toggleProposalChip('group_by:region')
        expect(table.ai.excludedChipKeys.value.has('filter:status')).toBe(true)

        // Toggling twice re-enables the chip
        table.ai.toggleProposalChip('group_by:region')
        expect(table.ai.excludedChipKeys.value.has('group_by:region')).toBe(false)

        table.ai.applyAiProposal()
        await nextTick()

        expect(table.queryState.value.search).toBe('acme')
        // Replace mode drops old 'country' filter and excluded 'status' filter is omitted
        expect(table.queryState.value.filters).toEqual({})
        expect(table.queryState.value.tab).toBe('open')
        expect(table.queryState.value.filter_presets).toEqual(['vip'])
        expect(table.queryState.value.group_by).toBe('region')
    })

    it('aborts stale in-flight requests on re-submit, cancelAiRequests, and scope disposal', async () => {
        const transport = createMockTransport()
        const signals: AbortSignal[] = []
        const deferreds: Array<ReturnType<typeof createAbortablePromise<TableHttpResponse>>> = []

        const { client } = createStubHttpClient((req) => {
            if (req.signal) {
                signals.push(req.signal)
            }
            const d = createAbortablePromise<TableHttpResponse>(req.signal)
            deferreds.push(d)
            return d.promise
        })

        const payload = createAiEnabledPayload()
        const { scope, table } = createScopedTable(payload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        const firstReq = table.ai.submitAiQuery('first prompt')
        expect(signals).toHaveLength(1)
        expect(signals[0]?.aborted).toBe(false)

        const secondReq = table.ai.submitAiQuery('second prompt')
        expect(signals[0]?.aborted).toBe(true)
        expect(signals[1]?.aborted).toBe(false)

        await firstReq
        expect(table.ai.queryStatus.value).toBe('loading')

        const secondProposal: AiQueryProposalResponse = {
            proposal_id: 'p2',
            schema_hash: 'h',
            patch: { search: 'second' },
            validated_state: payload.state,
            applied_chips: [{ type: 'search', key: 'search', label: 'Search', value_label: 'second' }],
            explanation: 'Second prompt result',
            confidence: 0.9,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }
        deferreds[1]?.resolve({ status: 200, headers: {}, data: secondProposal })
        await secondReq
        expect(table.ai.queryStatus.value).toBe('proposal')
        expect(table.ai.proposal.value?.explanation).toBe('Second prompt result')

        // Manual cancellation during loading
        const thirdReq = table.ai.submitAiQuery('third prompt')
        expect(signals[2]?.aborted).toBe(false)
        table.ai.cancelAiRequests()
        expect(signals[2]?.aborted).toBe(true)
        await thirdReq
        expect(table.ai.queryStatus.value).toBe('proposal')

        // Scope disposal aborts active query, summary, import assist, and outlier requests
        const q4 = table.ai.submitAiQuery('fourth prompt')
        const s1 = table.ai.requestAiSummary()
        const i1 = table.ai.requestAiImportAssist('imp_1')
        const o1 = table.ai.requestOutlierInvestigation('outliers')
        expect(signals).toHaveLength(7)
        scope.stop()
        expect(signals[3]?.aborted).toBe(true)
        expect(signals[4]?.aborted).toBe(true)
        expect(signals[5]?.aborted).toBe(true)
        expect(signals[6]?.aborted).toBe(true)
        await Promise.all([q4, s1, i1, o1])
    })

    it('surfaces detailed 422, 429, 502, and 503 server error messages and debug details, and clears details on transitions', async () => {
        const transport = createMockTransport()
        let nextError: TableHttpError | null = null
        let nextData: unknown = null
        const { client } = createStubHttpClient(() => {
            if (nextError) {
                return Promise.reject(nextError)
            }
            return Promise.resolve({ status: 200, headers: {}, data: nextData })
        })

        const payload = createAiEnabledPayload()
        const { table } = createScopedTable(payload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        nextError = new TableHttpError({
            message:
                'Gemini (gemini-2.5-flash) rejected the request: billing or prepayment credits are depleted or inactive. Check your Google AI Studio billing settings.',
            status: 502,
            code: 'ai_driver_error',
            provider: 'gemini',
            model: 'gemini-2.5-flash',
            reason: 'billing_depleted',
            detail: 'Upstream status 402: prepayment credits depleted',
        })
        await table.ai.submitAiQuery('paid orders')
        expect(table.ai.queryStatus.value).toBe('error')
        expect(table.ai.queryError.value).toBe(
            'Gemini (gemini-2.5-flash) rejected the request: billing or prepayment credits are depleted or inactive. Check your Google AI Studio billing settings.',
        )
        expect(table.ai.queryErrorDetail.value).toBe(
            'Upstream status 402: prepayment credits depleted',
        )

        // Subsequent successful proposal clears error + detail, and discard/apply/undo keep detail null
        nextError = null
        const proposalResponse: AiQueryProposalResponse = {
            proposal_id: 'p_clear_detail',
            schema_hash: 'mock-schema-hash',
            patch: { search: 'paid' },
            validated_state: payload.state,
            applied_chips: [{ type: 'search', key: 'search', label: 'Search', value_label: 'paid' }],
            explanation: 'Searching paid',
            confidence: 0.9,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }
        nextData = proposalResponse
        await table.ai.submitAiQuery('paid')
        expect(table.ai.queryError.value).toBeNull()
        expect(table.ai.queryErrorDetail.value).toBeNull()

        table.ai.applyAiProposal()
        expect(table.ai.queryErrorDetail.value).toBeNull()
        table.ai.undoLastAiQuery()
        expect(table.ai.queryErrorDetail.value).toBeNull()

        // Duplicate detail matching primaryMessage is suppressed
        nextError = new TableHttpError({
            message: "AI assistant is disabled: no AI driver is configured (active driver: 'null').",
            status: 503,
            code: 'ai_driver_unavailable',
            provider: 'null',
            reason: 'unconfigured_driver',
            detail: "AI assistant is disabled: no AI driver is configured (active driver: 'null').",
        })
        await table.ai.requestAiSummary()
        expect(table.ai.summaryStatus.value).toBe('error')
        expect(table.ai.summaryError.value).toBe(
            "AI assistant is disabled: no AI driver is configured (active driver: 'null').",
        )
        expect(table.ai.summaryErrorDetail.value).toBeNull()

        // Summary error + detail surfacing and clearAiSummary() clearing
        nextError = new TableHttpError({
            message: 'Gemini (gemini-2.5-flash) authentication failed: verify GEMINI_API_KEY and API permissions.',
            status: 502,
            code: 'ai_driver_error',
            data: {
                provider: 'gemini',
                model: 'gemini-2.5-flash',
                reason: 'auth_failed',
                detail: 'HTTP 401 API_KEY_INVALID',
            },
        })
        await table.ai.requestAiSummary()
        expect(table.ai.summaryError.value).toBe(
            'Gemini (gemini-2.5-flash) authentication failed: verify GEMINI_API_KEY and API permissions.',
        )
        expect(table.ai.summaryErrorDetail.value).toBe('HTTP 401 API_KEY_INVALID')

        table.ai.clearAiSummary()
        expect(table.ai.summaryError.value).toBeNull()
        expect(table.ai.summaryErrorDetail.value).toBeNull()

        // 429 detailed rate-limit message on import assist
        nextError = new TableHttpError({
            message: 'Gemini (gemini-2.5-flash) rate limit exceeded. Please retry in 15s.',
            status: 429,
            code: 'ai_rate_limited',
            provider: 'gemini',
            model: 'gemini-2.5-flash',
            reason: 'rate_limited',
            detail: 'Quota bucket: requests_per_minute',
        })
        await table.ai.requestAiImportAssist('tok_1')
        expect(table.ai.importAssistStatus.value).toBe('error')
        expect(table.ai.importAssistError.value).toBe(
            'Gemini (gemini-2.5-flash) rate limit exceeded. Please retry in 15s.',
        )
        expect(table.ai.importAssistErrorDetail.value).toBe('Quota bucket: requests_per_minute')

        // 422 prefers first field validation error when present, or shows non-generic 422 message
        nextError = new TableHttpError({
            message: 'The given data was invalid.',
            status: 422,
            errors: { prompt: ['The prompt field is required.'] },
        })
        await table.ai.submitAiQuery('x')
        expect(table.ai.queryError.value).toBe('The prompt field is required.')
        expect(table.ai.queryErrorDetail.value).toBeNull()

        nextError = new TableHttpError({
            message: 'Could not map prompt to any known filter on orders.',
            status: 422,
            code: 'ai_proposal_empty',
        })
        await table.ai.submitAiQuery('unknown filter')
        expect(table.ai.queryError.value).toBe(
            'Could not map prompt to any known filter on orders.',
        )

        // discardAiProposal clears queryError & queryErrorDetail
        table.ai.discardAiProposal()
        expect(table.ai.queryError.value).toBeNull()
        expect(table.ai.queryErrorDetail.value).toBeNull()
    })

    it('falls back to localized ai.* keys only when no genuine server message is returned', async () => {
        const transport = createMockTransport()
        let nextError: TableHttpError | null = null
        const { client } = createStubHttpClient(() => {
            if (nextError) {
                return Promise.reject(nextError)
            }
            return Promise.resolve({ status: 200, headers: {}, data: {} })
        })

        const payload = createAiEnabledPayload()
        let table!: ReturnType<typeof useServerTable>
        const Harness = defineComponent({
            setup() {
                table = useServerTable(payload, {
                    transport,
                    httpClient: client,
                    syncUrl: false,
                })
                return () => h('div')
            },
        })
        const wrapper = mount(Harness, {
            global: {
                plugins: [
                    [
                        TabulaPlugin,
                        {
                            t: (key: string) =>
                                key === 'ai.rate_limited' ? 'Custom rate limit msg' : key,
                        },
                    ],
                ],
            },
        })

        nextError = new TableHttpError({
            message: '',
            status: 422,
            code: 'ai_proposal_empty',
        })
        await table.ai.submitAiQuery('unknown filter')
        expect(table.ai.queryStatus.value).toBe('error')
        expect(table.ai.queryError.value).toBe(
            'No valid filters or sorting options matched your request.',
        )

        nextError = new TableHttpError({
            message: 'Too Many Requests',
            status: 429,
            code: 'ai_rate_limited',
        })
        await table.ai.submitAiQuery('test')
        expect(table.ai.queryError.value).toBe('Custom rate limit msg')

        nextError = new TableHttpError({
            message: 'Bad Gateway',
            status: 502,
            code: 'ai_driver_error',
        })
        await table.ai.requestAiSummary()
        expect(table.ai.summaryStatus.value).toBe('error')
        expect(table.ai.summaryError.value).toBe(
            'AI assistant encountered an upstream error. Please try again.',
        )

        nextError = new TableHttpError({
            message: '<html><body>502 Bad Gateway</body></html>',
            status: 502,
            code: 'ai_driver_error',
            data: { message: '<html><body>502 Bad Gateway</body></html>' },
        })
        await table.ai.requestAiSummary()
        expect(table.ai.summaryError.value).toBe(
            'AI assistant encountered an upstream error. Please try again.',
        )

        nextError = new TableHttpError({
            message: 'HTTP 503',
            status: 503,
            code: 'ai_driver_unavailable',
        })
        await table.ai.requestAiImportAssist('tok_1')
        expect(table.ai.importAssistStatus.value).toBe('error')
        expect(table.ai.importAssistError.value).toBe(
            'AI assistant is currently unavailable for this table.',
        )

        // Uses payload.error when payload.message is absent and err.message is generic
        nextError = new TableHttpError({
            message: 'HTTP 502',
            status: 502,
            code: 'ai_driver_error',
            data: { error: 'Gemini (gemini-2.5-flash) returned HTTP 500.' },
        })
        await table.ai.submitAiQuery('test')
        expect(table.ai.queryError.value).toBe('Gemini (gemini-2.5-flash) returned HTTP 500.')

        wrapper.unmount()
    })

    it('handles summarize and import assist mapping merges without committing import', async () => {
        const transport = createMockTransport()
        const summaryRes: AiSummaryResponse = {
            headline: 'Total order volume up 18%',
            bullets: ['Enterprise segment leads revenue'],
            anomalies: [
                {
                    severity: 'warning',
                    title: 'Refund spike',
                    detail: '3 refunds above $2,000',
                    metric: '+12%',
                },
            ],
            suggested_follow_ups: ['Show refunded orders'],
            based_on_row_count: 42,
            included_row_sample: false,
            cached: false,
            generated_at: '2026-01-01T00:00:00Z',
        }
        const importRes: AiImportAssistResponse = {
            import_token: 'tok_imp_1',
            suggestions: [
                {
                    column_key: 'email',
                    suggested_header: 'Cust. E-Mail',
                    confidence: 0.95,
                    reason: 'Header matches email aliases',
                    source: 'ai',
                },
                {
                    column_key: 'notes',
                    suggested_header: 'Comments',
                    confidence: 0.55,
                    reason: 'Low confidence guess',
                    source: 'ai',
                },
            ],
            normalizations: [
                {
                    column_key: 'amount',
                    header: 'Total (USD)',
                    kind: 'currency_strip',
                    description: 'Strip currency symbols and commas',
                    example_before: '$1,250.00',
                    example_after: '1250.00',
                },
            ],
            unmapped_headers: [],
            warnings: [],
            cached: false,
        }

        const { client } = createStubHttpClient((req) => {
            if (req.url.endsWith('/ai/summarize')) {
                return { status: 200, headers: {}, data: summaryRes }
            }
            return { status: 200, headers: {}, data: importRes }
        })

        const payload = createAiEnabledPayload({
            schema: {
                imports: {
                    formats: ['csv'],
                    max_rows: 100,
                    max_file_size_kb: 1024,
                    columns: [
                        { key: 'email', label: 'Email', required: true, default: null },
                        { key: 'name', label: 'Name', required: false, default: null },
                        { key: 'notes', label: 'Notes', required: false, default: null },
                    ],
                },
            },
        })

        const { table } = createScopedTable(payload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        await table.ai.requestAiSummary('focus on refunds')
        expect(table.ai.summaryStatus.value).toBe('ready')
        expect(table.ai.summary.value).toEqual(summaryRes)

        table.ai.clearAiSummary()
        expect(table.ai.summaryStatus.value).toBe('idle')
        expect(table.ai.summary.value).toBeNull()

        table.setImportMapping({ name: 'Customer Name' })
        await table.ai.requestAiImportAssist('tok_imp_1')
        expect(table.ai.importAssistStatus.value).toBe('ready')

        const merged = table.ai.applyAiImportSuggestions(0.8)
        expect(merged).toEqual({
            name: 'Customer Name',
            email: 'Cust. E-Mail',
        })
        expect(table.importState.value.mapping).toEqual(merged)
        expect(transport.importCommitCalls).toHaveLength(0)
    })

    it('authors safe formula proposals with AbortController cancellation, non-paginated+page state, error codes, and clearFormulaProposal', async () => {
        const transport = createMockTransport()
        const signals: AbortSignal[] = []
        const deferreds: Array<ReturnType<typeof createAbortablePromise<TableHttpResponse<AiFormulaProposalResponse>>>> = []

        const { client, calls } = createStubHttpClient((req) => {
            if (req.signal) {
                signals.push(req.signal)
            }
            const d = createAbortablePromise<TableHttpResponse<AiFormulaProposalResponse>>(req.signal)
            deferreds.push(d)
            return d.promise
        })

        const payload = createAiEnabledPayload({
            schema: {
                capabilities: {
                    formula_columns_manage: true,
                    ai_formula_columns: true,
                },
                ai: {
                    query: true,
                    summarize: false,
                    import_assist: false,
                    formula_columns: true,
                    max_prompt_length: 500,
                    merge_mode: 'merge',
                    example_prompts: [],
                    formula_example_prompts: ['Average price per item'],
                    allow_row_sample: false,
                },
            },
            state: {
                page: 2,
                per_page: 25,
                search: 'acme',
                filters: { status: 'paid' },
            },
        })

        const { scope, table } = createScopedTable(payload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        expect(table.ai.canAuthorFormula.value).toBe(true)
        const beforeState = JSON.parse(JSON.stringify(table.queryState.value))

        const firstPromise = table.ai.authorFormula('  average price per item  ', {
            existingFormula: {
                label: 'Draft Avg',
                expression: 'total / quantity',
                format: 'number',
                decimals: 2,
            },
        })
        expect(table.ai.formulaStatus.value).toBe('loading')
        expect(calls).toHaveLength(1)
        expect(calls[0]?.url).toBe('/tabula/test-table/ai/formula')
        expect(calls[0]?.method).toBe('POST')
        expect(calls[0]?.body).toMatchObject({
            prompt: 'average price per item',
            state: {
                page: 2,
                per_page: 25,
                search: 'acme',
                filters: { status: 'paid' },
            },
            existing_formula: {
                label: 'Draft Avg',
                expression: 'total / quantity',
                format: 'number',
                decimals: 2,
            },
        })

        // Superseding request aborts the first one
        const secondPromise = table.ai.authorFormula('gross margin percentage')
        expect(signals[0]?.aborted).toBe(true)
        expect(signals[1]?.aborted).toBe(false)
        await firstPromise

        const proposalRes: AiFormulaProposalResponse = {
            proposal_id: 'prop_formula_1',
            label: 'Gross Margin %',
            expression: 'ROUND(IF(total > 0, (total - cost) / total * 100, 0), 1)',
            format: 'number',
            decimals: 1,
            currency_code: null,
            prefix: null,
            suffix: '%',
            sql_sortable: true,
            sql_compilable: true,
            sql_non_compilable_reason: null,
            referenced_columns: ['total', 'cost'],
            explanation: 'Computes gross margin percentage safely.',
            confidence: 0.95,
            ambiguities: [],
            warnings: [],
            preview_rows: [
                {
                    row_key: '1',
                    inputs: { total: 200, cost: 120 },
                    value: 40,
                    formatted: '40.0%',
                },
            ],
            cached: false,
            schema_hash: 'mock-schema-hash',
        }

        deferreds[1]?.resolve({ status: 200, headers: {}, data: proposalRes })
        const returned = await secondPromise
        expect(returned).toEqual(proposalRes)
        expect(table.ai.formulaStatus.value).toBe('ready')
        expect(table.ai.formulaProposal.value).toEqual(proposalRes)
        // Must never mutate query state or call POST /set
        expect(table.queryState.value).toEqual(beforeState)
        expect(transport.setCalls).toHaveLength(0)

        // Manual cancel during in-flight request reverts loading to 'ready' (since proposal exists)
        const thirdPromise = table.ai.authorFormula('cancelled request')
        expect(signals[2]?.aborted).toBe(false)
        table.ai.cancelAiRequests()
        expect(signals[2]?.aborted).toBe(true)
        await thirdPromise
        expect(table.ai.formulaStatus.value).toBe('ready')

        // Clear resets state to idle
        table.ai.clearFormulaProposal()
        expect(table.ai.formulaProposal.value).toBeNull()
        expect(table.ai.formulaError.value).toBeNull()
        expect(table.ai.formulaErrorDetail.value).toBeNull()
        expect(table.ai.formulaStatus.value).toBe('idle')

        // Scope disposal aborts active formula request
        const fourthPromise = table.ai.authorFormula('disposed request')
        expect(signals[3]?.aborted).toBe(false)
        scope.stop()
        expect(signals[3]?.aborted).toBe(true)
        await fourthPromise
    })

    it('handles formula error codes (422/429/503) and saves via useServerTable or direct httpClient fallback', async () => {
        const transport = createMockTransport()
        let nextErr: TableHttpError | null = null
        const { client, calls } = createStubHttpClient(() => {
            if (nextErr) {
                return Promise.reject(nextErr)
            }
            return Promise.resolve({ status: 200, headers: {}, data: { ok: true } })
        })

        const payload = createAiEnabledPayload({
            schema: {
                capabilities: {
                    formula_columns_manage: true,
                    ai_formula_columns: true,
                },
                ai: {
                    query: false,
                    summarize: false,
                    import_assist: false,
                    formula_columns: true,
                    max_prompt_length: 500,
                    merge_mode: 'merge',
                    example_prompts: [],
                    allow_row_sample: false,
                },
            },
        })

        const { table } = createScopedTable(payload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        nextErr = new TableHttpError({
            message: '',
            status: 422,
            code: 'no_referenceable_columns',
        })
        await table.ai.authorFormula('price per unit')
        expect(table.ai.formulaStatus.value).toBe('error')
        expect(table.ai.formulaError.value).toBe(
            'No columns on this table can be referenced in formulas.',
        )

        nextErr = new TableHttpError({
            message: 'The suggested formula references a column that is not available for formulas.',
            status: 422,
            code: 'ai_formula_invalid',
            detail: 'Column validation failed',
        })
        await table.ai.authorFormula('secret')
        expect(table.ai.formulaError.value).toBe(
            'The suggested formula references a column that is not available for formulas.',
        )
        expect(table.ai.formulaErrorDetail.value).toBe('Column validation failed')

        nextErr = new TableHttpError({
            message: 'Too Many Requests',
            status: 429,
            code: 'ai_rate_limited',
        })
        await table.ai.authorFormula('rate limited')
        expect(table.ai.formulaError.value).toBe(
            'Too many AI requests. Please wait a moment and try again.',
        )

        nextErr = new TableHttpError({
            message: 'Service Unavailable',
            status: 503,
            code: 'ai_driver_unavailable',
        })
        await table.ai.authorFormula('unavailable')
        expect(table.ai.formulaError.value).toBe(
            'AI assistant is currently unavailable for this table.',
        )

        // saveFormulaProposal delegates to transport.mutateSet + refresh(['schema', 'rows', 'summaries'])
        const savedOk = await table.ai.saveFormulaProposal({
            label: 'Unit Price',
            expression: 'total / 2',
            format: 'money',
            decimals: 2,
            currency: 'USD',
            prefix: null,
            suffix: null,
            sql_sortable: true,
        })
        expect(savedOk).toBe(true)
        expect(transport.setCalls).toHaveLength(1)
        expect(transport.setCalls[0]?.payload).toEqual({
            operation: 'save_formula_column',
            label: 'Unit Price',
            expression: 'total / 2',
            format: 'money',
            decimals: 2,
            currency: 'USD',
            prefix: null,
            suffix: null,
            sql_sortable: true,
        })
        expect(transport.refreshCalls.at(-1)).toEqual({
            forceWriteConnection: true,
            include: ['schema', 'rows', 'summaries'],
        })

        // Failed mutateSet returns false and populates formulaError
        transport.enqueueSetResponse(
            new TableHttpError({
                message: 'Expression syntax error near +',
                status: 422,
                errors: { expression: ['Expression syntax error near +'] },
            }),
        )
        const savedFail = await table.ai.saveFormulaProposal({
            operation: 'save_formula_column',
            label: 'Bad',
            expression: '1 +',
            format: 'number',
        })
        expect(savedFail).toBe(false)
        expect(table.ai.formulaError.value).toBe('Expression syntax error near +')

        // Direct useTableAi without useServerTable falls back to httpClient.request for saveFormulaProposal
        nextErr = null
        const callsBefore = calls.length
        const directScope = effectScope()
        activeScopes.push(directScope)
        let directAi!: ReturnType<typeof useTableAi>
        directScope.run(() => {
            directAi = useTableAi({
                schema: computed(() => payload.schema),
                endpoints: computed(() => payload.endpoints),
                queryState: ref(payload.state),
                httpClient: client,
                applyQueryState: () => {},
            })
        })
        const directSaved = await directAi.saveFormulaProposal({
            operation: 'update_formula_column',
            formula_id: 'f_1',
            label: 'Updated Formula',
            expression: 'total * 1.1',
            format: 'number',
            decimals: 2,
            sql_sortable: true,
        })
        expect(directSaved).toBe(true)
        expect(calls.length).toBe(callsBefore + 1)
        expect(calls.at(-1)?.url).toBe('/tabula/test-table/set')
        expect(calls.at(-1)?.method).toBe('POST')
        expect(calls.at(-1)?.body).toMatchObject({
            operation: 'update_formula_column',
            formula_id: 'f_1',
            label: 'Updated Formula',
        })
    })

    it('supports outlier investigation lifecycle, abort, 504 timeout fallback, applyOutlierCard, and 1-click undo', async () => {
        const transport = createMockTransport()
        const signals: AbortSignal[] = []
        const deferreds: Array<ReturnType<typeof createAbortablePromise<TableHttpResponse>>> = []
        let nextError: TableHttpError | null = null
        let immediateResponse: AiOutlierInvestigationResponse | null = null

        const { client, calls } = createStubHttpClient((req) => {
            if (req.signal) {
                signals.push(req.signal)
            }
            if (nextError) {
                return Promise.reject(nextError)
            }
            if (immediateResponse) {
                return Promise.resolve({ status: 200, headers: {}, data: immediateResponse })
            }
            const d = createAbortablePromise<TableHttpResponse>(req.signal)
            deferreds.push(d)
            return d.promise
        })

        const payload = createAiEnabledPayload({
            schema: {
                capabilities: {
                    ai_query: false,
                    ai_summarize: false,
                    ai_import_assist: false,
                    ai_outlier_investigation: true,
                },
                ai: {
                    query: false,
                    summarize: false,
                    import_assist: false,
                    outlier_investigation: true,
                    max_prompt_length: 500,
                    merge_mode: 'merge',
                    example_prompts: [],
                    allow_row_sample: false,
                },
            },
            state: {
                page: 3,
                search: 'alice',
                filters: { country: 'US' },
                sort: [{ column: 'name', direction: 'asc' }],
                tab: 'all',
            },
        })

        const { table } = createScopedTable(payload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        expect(table.ai.canQuery.value).toBe(false)
        expect(table.ai.canInvestigateOutliers.value).toBe(true)

        const beforeState = JSON.parse(JSON.stringify(table.queryState.value))

        // 1. In-flight abort on re-submit
        const firstPromise = table.ai.requestOutlierInvestigation('  high totals  ')
        expect(table.ai.outlierStatus.value).toBe('loading')
        expect(calls[0]?.url).toBe('/tabula/test-table/ai/investigate')
        expect(calls[0]?.method).toBe('POST')
        expect(calls[0]?.body).toEqual({
            state: {
                sort: [{ column: 'name', direction: 'asc' }],
                search: 'alice',
                filters: { country: 'US' },
                tab: 'all',
                filter_presets: [],
                group_by: null,
                view: null,
                mode: 'table',
                now: '2026-01-01T00:00:00.000Z',
                timezone: 'UTC',
            },
            prompt: 'high totals',
        })
        expect(signals[0]?.aborted).toBe(false)

        const secondPromise = table.ai.requestOutlierInvestigation('   ')
        expect(signals[0]?.aborted).toBe(true)
        expect(calls[1]?.body).toMatchObject({ prompt: null })
        await firstPromise

        const investigationResponse: AiOutlierInvestigationResponse = {
            investigation_id: 'inv_resp_1',
            schema_hash: 'mock-schema-hash',
            status: 'findings',
            summary: 'Found 4 high-value orders above $4,250.',
            cards: [
                {
                    id: 'inv_1',
                    category: 'numeric_outlier',
                    severity: 'warning',
                    title: 'High amount outliers (> $4,250)',
                    explanation: '4 orders exceed upper fence.',
                    column_keys: ['total'],
                    metric_badge: '> $4,250 · 4 rows',
                    estimated_row_count: 4,
                    estimated_row_count_is_exact: true,
                    confidence: 0.94,
                    patch: {
                        filters: { status: 'paid' },
                        sort: [{ column: 'total', direction: 'desc' }],
                    },
                    validated_state: {
                        ...beforeState,
                        page: 1,
                        cursor: null,
                        filters: { country: 'US', status: 'paid' },
                        sort: [{ column: 'total', direction: 'desc' }],
                    },
                    applied_chips: [
                        { type: 'filter', key: 'status', label: 'Status', value_label: 'Paid' },
                        { type: 'sort', key: 'total', label: 'Sort', value_label: 'Total desc' },
                    ],
                },
            ],
            profiled_row_count: 100,
            profiled_column_count: 3,
            profile_truncated: false,
            dropped_cards: [],
            cached: false,
            generated_at: '2026-12-09T01:15:00Z',
        }

        deferreds[1]?.resolve({ status: 200, headers: {}, data: investigationResponse })
        await secondPromise

        expect(table.ai.outlierStatus.value).toBe('ready')
        expect(table.ai.outlierInvestigation.value).toEqual(investigationResponse)
        expect(table.ai.activeOutlierCardId.value).toBeNull()

        // 2. Apply card -> snapshots pre-apply state, merges patch, resets page: 1
        table.ai.applyOutlierCard(investigationResponse.cards[0]!)
        await flushPromises()

        expect(table.ai.activeOutlierCardId.value).toBe('inv_1')
        expect(table.ai.lastAppliedExplanation.value).toBe('High amount outliers (> $4,250)')
        expect(table.ai.queryStatus.value).toBe('applied')
        expect(table.queryState.value.page).toBe(1)
        expect(table.queryState.value.cursor).toBeNull()
        expect(table.queryState.value.filters).toEqual({ country: 'US', status: 'paid' })
        expect(table.queryState.value.sort).toEqual([{ column: 'total', direction: 'desc' }])
        expect(transport.getCalls).toHaveLength(1)

        // 3. 1-Click Undo restores exact pre-apply state and clears activeOutlierCardId
        table.ai.undoLastAiQuery()
        await flushPromises()

        expect(table.ai.activeOutlierCardId.value).toBeNull()
        expect(table.ai.queryStatus.value).toBe('idle')
        expect(table.queryState.value).toEqual(beforeState)
        expect(transport.getCalls).toHaveLength(2)

        // 4. Cancel during loading reverts to 'ready' if prior investigation exists
        const thirdPromise = table.ai.requestOutlierInvestigation(null)
        expect(table.ai.outlierStatus.value).toBe('loading')
        table.ai.cancelAiRequests()
        expect(signals[2]?.aborted).toBe(true)
        await thirdPromise
        expect(table.ai.outlierStatus.value).toBe('ready')

        // 5. 504 query_timeout fallback & clearOutlierInvestigation()
        nextError = new TableHttpError({
            message: 'Gateway Timeout',
            status: 504,
            code: 'query_timeout',
            detail: 'SQL execution exceeded 3000ms',
        })
        await table.ai.requestOutlierInvestigation(null)
        expect(table.ai.outlierStatus.value).toBe('error')
        expect(table.ai.outlierError.value).toBe(
            'This query took too long. Try narrowing your filters.',
        )
        expect(table.ai.outlierErrorDetail.value).toBe('SQL execution exceeded 3000ms')

        table.ai.clearOutlierInvestigation()
        expect(table.ai.outlierStatus.value).toBe('idle')
        expect(table.ai.outlierInvestigation.value).toBeNull()
        expect(table.ai.outlierError.value).toBeNull()
        expect(table.ai.outlierErrorDetail.value).toBeNull()
        expect(table.ai.activeOutlierCardId.value).toBeNull()

        // 6. Successful response clears prior error
        nextError = null
        immediateResponse = investigationResponse
        await table.ai.requestOutlierInvestigation(null)
        expect(table.ai.outlierStatus.value).toBe('ready')
        expect(table.ai.outlierError.value).toBeNull()
        expect(table.ai.outlierErrorDetail.value).toBeNull()
    })
})

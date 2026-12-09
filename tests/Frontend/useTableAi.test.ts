import { flushPromises } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { computed, effectScope, nextTick, shallowRef, type EffectScope } from 'vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import { useTableAi } from '../../resources/js/composables/useTableAi'
import { TabulaPlugin } from '../../resources/js/plugin'
import {
    TableHttpError,
    createColumnSchema,
    createFilterSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import type { RowDrillDownExecutionResult, RowDrillDownUndoSnapshot } from '../../resources/js/types/components'
import type { TableHttpClient, TableHttpRequest, TableHttpResponse } from '../../resources/js/types/transport'
import type {
    AiApprovalFilterChip,
    AiApprovalReviewHandoff,
    AiImportAssistResponse,
    AiQueryProposalResponse,
    AiSummaryResponse,
} from '../../resources/js/types/wire'
import { defineComponent, h } from 'vue'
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
                imports: true,
                ...(overrides?.schema?.capabilities ?? {}),
            },
            ai: {
                query: true,
                summarize: true,
                import_assist: true,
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
        expect(disabledTable.ai.queryStatus.value).toBe('idle')
        expect(calls).toHaveLength(0)

        expect(await disabledTable.ai.submitAiQuery('paid orders')).toBeNull()
        expect(await disabledTable.ai.requestAiSummary()).toBeNull()
        expect(await disabledTable.ai.requestAiImportAssist('tok_1')).toBeNull()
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

        // Scope disposal aborts active query, summary, and import assist requests
        const q4 = table.ai.submitAiQuery('fourth prompt')
        const s1 = table.ai.requestAiSummary()
        const i1 = table.ai.requestAiImportAssist('imp_1')
        expect(signals).toHaveLength(6)
        scope.stop()
        expect(signals[3]?.aborted).toBe(true)
        expect(signals[4]?.aborted).toBe(true)
        expect(signals[5]?.aborted).toBe(true)
        await Promise.all([q4, s1, i1])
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

    it('coordinates row drill-down and approval triage state cleanly when both capabilities coexist', async () => {
        const transport = createMockTransport()
        const targetRow = createTableRow({
            _key: 'row_42',
            _expandable: true,
            cells: { id: 42, name: 'Acme Expense', total: 15000 },
        })
        const payload = createAiEnabledPayload({
            schema: {
                capabilities: {
                    row_expanding: true,
                    ai_query: false,
                    ai_summarize: false,
                    ai_row_drill_down: true,
                    ai_approval_triage: true,
                },
                ai: {
                    query: false,
                    summarize: false,
                    import_assist: false,
                    max_prompt_length: 500,
                    merge_mode: 'replace',
                    example_prompts: [],
                    allow_row_sample: false,
                    row_drill_down: {
                        enabled: true,
                        can_open_detail: true,
                        link_bus_mode: 'enabled',
                        presentation: 'slide_over',
                        detail_tabs: [{ key: 'overview', label: 'Overview' }],
                        sub_tables: [],
                        linked_tables: [{ key: 'invoices', label: 'Invoices' }],
                    },
                    approval_triage: true,
                    approval_triage_chain_key: 'expense_approval',
                    approval_triage_handoff_mode: 'feat03_filter_and_select',
                },
            },
            rows: [targetRow],
            state: { tab: 'open' },
        })

        const drillDownProposal: AiQueryProposalResponse = {
            proposal_id: 'prop_coexist_1',
            schema_hash: 'mock-schema-hash',
            patch: { search: 'acme' },
            validated_state: { ...payload.state, tab: 'all', search: 'acme' },
            applied_chips: [{ type: 'search', key: 'search', label: 'Search', value_label: 'acme' }],
            row_drill_down: {
                matched: true,
                has_more_matches: false,
                rule: {
                    action: 'both',
                    detail_tab: 'overview',
                    sub_table_key: null,
                    target_linked_tables: ['invoices'],
                    rule_chips: [],
                },
                target: {
                    key: targetRow._key,
                    primary_label: 'Acme Expense',
                    summary_cells: [],
                    presentation: 'slide_over',
                    detail_tab: 'overview',
                    detail_tab_label: 'Overview',
                    sub_table_key: null,
                    sub_table_label: null,
                    linked_tables: [{ key: 'invoices', label: 'Invoices' }],
                    row: targetRow,
                },
            },
            explanation: 'Opened Acme Expense.',
            confidence: 0.95,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }

        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: drillDownProposal,
        }))

        // 1. useServerTable exposes both capabilities even when ai_query and ai_summarize are false
        const { table } = createScopedTable(payload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })
        expect(table.ai.canQuery.value).toBe(false)
        expect(table.ai.canRowDrillDown.value).toBe(true)
        expect(table.ai.canOpenAssistant.value).toBe(true)
        expect(table.ai.canTriageApprovals.value).toBe(true)

        // 2. Direct useTableAi test for async applySeq race + state clearing across triage and drill-down
        const schemaRef = computed(() => payload.schema)
        const endpointsRef = shallowRef(payload.endpoints)
        const queryStateRef = shallowRef(payload.state)
        const pendingDrillDown = createAbortablePromise<RowDrillDownExecutionResult>()
        const restoreSpy = vi.fn()
        const emptyDrillSnapshot: RowDrillDownUndoSnapshot = {
            expanded: {},
            activeDrawerRowKey: null,
            focusedRowKey: null,
            detailFocusTarget: null,
            linkBusSelection: null,
            explicitLinkBusRow: null,
            openedViaFallbackDrawer: false,
        }

        const scope = effectScope()
        activeScopes.push(scope)
        let ai!: ReturnType<typeof useTableAi>
        scope.run(() => {
            ai = useTableAi({
                schema: schemaRef,
                endpoints: endpointsRef,
                queryState: queryStateRef,
                httpClient: client,
                applyQueryState: (patch) => {
                    queryStateRef.value = { ...queryStateRef.value, ...patch }
                },
                getLinkedTargetTables: () => ['invoices'],
                captureRowDrillDownSnapshot: () => emptyDrillSnapshot,
                executeRowDrillDown: () => pendingDrillDown.promise,
                restoreRowDrillDownSnapshot: restoreSpy,
            })
        })

        const handoff: AiApprovalReviewHandoff = {
            mode: 'feat03_filter_and_select',
            action_key: 'approve',
            action_label: 'Approve',
            scope: 'bulk',
            cta_label: 'Review overdue',
            eligible_count_estimate: 2,
            allows_partial_failures: true,
            maker_checker_enforced: true,
            target_query: { filters: { status: 'unpaid' } },
            triage_handoff_token: null,
        }
        const triageChip: AiApprovalFilterChip = {
            id: 'chip_overdue',
            label: 'Overdue',
            description: 'Overdue items',
            tone: 'danger',
            estimated_count: 2,
            merge_mode: 'merge',
            patch: { filters: { status: 'unpaid' } },
            applied_chips: [],
        }

        // Handoff sets triageHandoffNotice; subsequent applyAiProposal clears it and applies defaultTab ('all')
        await ai.handoffApprovalTriageToBulkReview(handoff)
        expect(ai.triageHandoffNotice.value).toContain('Approve')

        await ai.submitAiQuery('open acme')
        const applyPromise = ai.applyAiProposal()
        expect(ai.lastAppliedTriageChipId.value).toBeNull()
        expect(ai.triageHandoffNotice.value).toBeNull()
        expect(queryStateRef.value.tab).toBe('all')
        expect(ai.previousRowDrillDownSnapshot.value).toEqual(emptyDrillSnapshot)
        expect(ai.lastAppliedDrillDownSummary.value?.primaryLabel).toBe('Acme Expense')

        // Applying a triage chip while executeRowDrillDown is still pending bumps applySeq & clears drill-down state
        const staleDrillDownPromise = pendingDrillDown
        ai.applyApprovalTriageChip(triageChip)
        expect(ai.lastAppliedTriageChipId.value).toBe('chip_overdue')
        expect(ai.previousRowDrillDownSnapshot.value).toBeNull()
        expect(ai.lastAppliedDrillDownSummary.value).toBeNull()

        staleDrillDownPromise.resolve({
            openedDetail: true,
            openedMode: 'slide_over',
            openedViaFallbackDrawer: false,
            publishedLinkBus: true,
            linkedTargets: ['invoices'],
        })
        await applyPromise
        expect(ai.lastAppliedDrillDownSummary.value).toBeNull()

        // undoLastAiQuery resets both triage & drill-down state cleanly
        ai.undoLastAiQuery()
        expect(ai.lastAppliedTriageChipId.value).toBeNull()
        expect(ai.triageHandoffNotice.value).toBeNull()
        expect(ai.lastAppliedDrillDownSummary.value).toBeNull()
        expect(ai.previousRowDrillDownSnapshot.value).toBeNull()
    })
})

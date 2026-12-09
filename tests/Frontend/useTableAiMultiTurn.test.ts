import { flushPromises } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, type EffectScope } from 'vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import {
    TableHttpError,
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
    AiQueryPatch,
    AiQueryProposalResponse,
    AiQueryRequestPayload,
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

function createMultiTurnPayload(
    overrides?: Parameters<typeof createTablePayload>[0],
) {
    return createTablePayload({
        ...overrides,
        schema: {
            name: 'orders',
            capabilities: {
                ai_query: true,
                ai_multi_turn: true,
                ...(overrides?.schema?.capabilities ?? {}),
            },
            ai: {
                query: true,
                summarize: false,
                import_assist: false,
                max_prompt_length: 500,
                merge_mode: 'merge',
                example_prompts: ['Show pending USD orders over $500'],
                allow_row_sample: false,
                multi_turn: true,
                max_turns: 5,
                ...(overrides?.schema?.ai ?? {}),
            },
            tabs: overrides?.schema?.tabs ?? [
                { key: 'all', label: 'All', badge_tone: 'neutral', defaults: null },
                { key: 'open', label: 'Open', badge_tone: 'info', defaults: null },
            ],
            filter_presets: overrides?.schema?.filter_presets ?? [
                { key: 'vip', label: 'VIP' },
            ],
            group_by_options: overrides?.schema?.group_by_options ?? [
                { key: 'team', label: 'Team' },
            ],
            ...(overrides?.schema ?? {}),
        },
        columns: overrides?.columns ?? [
            createColumnSchema({ key: 'id', label: 'ID', sortable: true }),
            createColumnSchema({ key: 'created_at', label: 'Created At', sortable: true }),
            createColumnSchema({ key: 'total', label: 'Total', sortable: true }),
        ],
        filters: overrides?.filters ?? [
            createFilterSchema({
                key: 'status',
                label: 'Status',
                type: 'select',
                options: [
                    { value: 'pending', label: 'Pending' },
                    { value: 'paid', label: 'Paid' },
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
            createFilterSchema({
                key: 'category',
                label: 'Category',
                type: 'multi_select',
                options: [
                    { value: 'hardware', label: 'Hardware' },
                    { value: 'services', label: 'Services' },
                    { value: 'software', label: 'Software' },
                ],
            }),
        ],
    })
}

function makeProposal(
    id: string,
    patch: AiQueryPatch,
    explanation: string,
    chips: AiQueryProposalResponse['applied_chips'] = [],
): AiQueryProposalResponse {
    return {
        proposal_id: id,
        schema_hash: 'mock-schema-hash',
        patch,
        validated_state: createMultiTurnPayload().state,
        applied_chips: chips,
        explanation,
        confidence: 0.92,
        ambiguities: [],
        dropped_fields: [],
        cached: false,
    }
}

describe('useTableAi multi-turn refinement', () => {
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

    it('gates canMultiTurn and maxTurns strictly and omits history when disabled', async () => {
        const transport = createMockTransport()
        const proposal = makeProposal(
            'p1',
            { filters: { status: 'pending' } },
            'Filtered to pending orders.',
            [{ type: 'filter', key: 'status', label: 'Status', value_label: 'Pending' }],
        )
        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: proposal,
        }))

        const disabledCases = [
            createMultiTurnPayload({
                schema: {
                    capabilities: { ai_query: true, ai_multi_turn: false },
                    ai: {
                        query: true,
                        summarize: false,
                        import_assist: false,
                        max_prompt_length: 500,
                        merge_mode: 'merge',
                        example_prompts: [],
                        allow_row_sample: false,
                        multi_turn: true,
                        max_turns: 5,
                    },
                },
            }),
            createMultiTurnPayload({
                schema: {
                    capabilities: { ai_query: true, ai_multi_turn: true },
                    ai: {
                        query: true,
                        summarize: false,
                        import_assist: false,
                        max_prompt_length: 500,
                        merge_mode: 'merge',
                        example_prompts: [],
                        allow_row_sample: false,
                        multi_turn: false,
                        max_turns: 5,
                    },
                },
            }),
            createMultiTurnPayload({
                schema: {
                    capabilities: { ai_query: true, ai_multi_turn: true },
                    ai: {
                        query: true,
                        summarize: false,
                        import_assist: false,
                        max_prompt_length: 500,
                        merge_mode: 'merge',
                        example_prompts: [],
                        allow_row_sample: false,
                        multi_turn: true,
                        max_turns: 0,
                    },
                },
            }),
        ]

        for (const payload of disabledCases) {
            const { table } = createScopedTable(payload, {
                transport,
                httpClient: client,
                syncUrl: false,
            })
            expect(table.ai.canMultiTurn.value).toBe(false)
            expect(table.ai.maxTurns.value).toBe(0)
            expect(table.ai.turnCount.value).toBe(0)
            expect(table.ai.conversationHistory.value).toEqual([])
        }

        // Disabled multi-turn omits history across multiple queries and leaves prompt untouched on Apply
        const { table: singleTurnTable } = createScopedTable(disabledCases[1]!, {
            transport,
            httpClient: client,
            syncUrl: false,
        })
        await singleTurnTable.ai.submitAiQuery('pending orders')
        singleTurnTable.ai.applyAiProposal()
        expect(singleTurnTable.ai.turnCount.value).toBe(0)
        expect(singleTurnTable.ai.prompt.value).toBe('pending orders')

        await singleTurnTable.ai.submitAiQuery('follow up')
        const body = calls[1]?.body as AiQueryRequestPayload
        expect('history' in body).toBe(false)

        // Clamps max_turns > 10 down to 10
        const clampedPayload = createMultiTurnPayload({
            schema: {
                capabilities: { ai_query: true, ai_multi_turn: true },
                ai: {
                    query: true,
                    summarize: false,
                    import_assist: false,
                    max_prompt_length: 500,
                    merge_mode: 'merge',
                    example_prompts: [],
                    allow_row_sample: false,
                    multi_turn: true,
                    max_turns: 99,
                },
            },
        })
        const { table: clampedTable } = createScopedTable(clampedPayload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })
        expect(clampedTable.ai.canMultiTurn.value).toBe(true)
        expect(clampedTable.ai.maxTurns.value).toBe(10)
    })

    it('tracks 3-turn refinement flow, transmits bounded PII-free wire history, and clears prompt on Apply', async () => {
        const transport = createMockTransport()
        const proposals = [
            makeProposal(
                'p1',
                { filters: { status: 'pending', currency: 'USD' } },
                'Filtered to pending USD orders.',
                [
                    { type: 'filter', key: 'status', label: 'Status', value_label: 'Pending' },
                    { type: 'filter', key: 'currency', label: 'Currency', value_label: 'USD' },
                ],
            ),
            makeProposal(
                'p2',
                { filters: { category: ['hardware', 'services'] }, group_by: 'team' },
                'Excluded software and grouped by team.',
                [
                    { type: 'filter', key: 'category', label: 'Category', value_label: 'Hardware, Services' },
                    { type: 'group_by', key: 'team', label: 'Group', value_label: 'Team' },
                ],
            ),
            makeProposal(
                'p3',
                { sort: [{ column: 'created_at', direction: 'desc' }] },
                'Sorted newest first.',
                [{ type: 'sort', key: 'created_at', label: 'Sort', value_label: 'Newest' }],
            ),
        ]

        let idx = 0
        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: proposals[idx++]!,
        }))

        const { table } = createScopedTable(createMultiTurnPayload(), {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        // Turn 1: no history sent
        await table.ai.submitAiQuery('  Show pending USD orders over $500  ')
        const body1 = calls[0]?.body as AiQueryRequestPayload
        expect('history' in body1).toBe(false)
        expect(table.ai.turnCount.value).toBe(0)

        // Mutating prompt draft before clicking Apply still records submitted prompt
        table.ai.setPrompt('unrelated draft text')
        table.ai.applyAiProposal()
        await flushPromises()

        expect(table.ai.turnCount.value).toBe(1)
        expect(table.ai.prompt.value).toBe('')
        expect(table.ai.conversationHistory.value[0]?.prompt).toBe(
            'Show pending USD orders over $500',
        )

        // Turn 2: history has length 1 with strictly { prompt, applied_explanation, applied_patch }
        await table.ai.submitAiQuery('Actually exclude software and group by team')
        const body2 = calls[1]?.body as AiQueryRequestPayload
        expect(body2.history).toEqual([
            {
                prompt: 'Show pending USD orders over $500',
                applied_explanation: 'Filtered to pending USD orders.',
                applied_patch: { filters: { status: 'pending', currency: 'USD' } },
            },
        ])
        expect('previous_state' in (body2.history?.[0] ?? {})).toBe(false)
        expect('id' in (body2.history?.[0] ?? {})).toBe(false)
        expect('applied_at' in (body2.history?.[0] ?? {})).toBe(false)

        table.ai.applyAiProposal()
        await flushPromises()
        expect(table.ai.turnCount.value).toBe(2)

        // Turn 3: history has length 2
        await table.ai.submitAiQuery('Sort by newest first')
        const body3 = calls[2]?.body as AiQueryRequestPayload
        expect(body3.history).toHaveLength(2)
        expect(body3.history?.[1]).toEqual({
            prompt: 'Actually exclude software and group by team',
            applied_explanation: 'Excluded software and grouped by team.',
            applied_patch: {
                filters: { category: ['hardware', 'services'] },
                group_by: 'team',
            },
        })

        table.ai.applyAiProposal()
        await flushPromises()
        expect(table.ai.turnCount.value).toBe(3)
        expect(table.queryState.value.filters).toEqual({
            status: 'pending',
            currency: 'USD',
            category: ['hardware', 'services'],
        })
        expect(table.queryState.value.group_by).toBe('team')
        expect(table.queryState.value.sort).toEqual([{ column: 'created_at', direction: 'desc' }])
    })

    it('caps conversationHistory to sliding window of max_turns', async () => {
        const transport = createMockTransport()
        let callNum = 0
        const { client, calls } = createStubHttpClient(() => {
            callNum++
            return {
                status: 200,
                headers: {},
                data: makeProposal(
                    `p-${callNum}`,
                    { search: `term-${callNum}` },
                    `Applied term ${callNum}`,
                ),
            }
        })

        const payload = createMultiTurnPayload({
            schema: {
                capabilities: { ai_query: true, ai_multi_turn: true },
                ai: {
                    query: true,
                    summarize: false,
                    import_assist: false,
                    max_prompt_length: 500,
                    merge_mode: 'merge',
                    example_prompts: [],
                    allow_row_sample: false,
                    multi_turn: true,
                    max_turns: 3,
                },
            },
        })

        const { table } = createScopedTable(payload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        for (let i = 1; i <= 4; i++) {
            await table.ai.submitAiQuery(`Turn ${i}`)
            table.ai.applyAiProposal()
        }

        expect(table.ai.turnCount.value).toBe(3)
        expect(table.ai.conversationHistory.value.map((t) => t.prompt)).toEqual([
            'Turn 2',
            'Turn 3',
            'Turn 4',
        ])

        await table.ai.submitAiQuery('Turn 5')
        const body5 = calls[4]?.body as AiQueryRequestPayload
        expect(body5.history?.map((t) => t.prompt)).toEqual(['Turn 2', 'Turn 3', 'Turn 4'])
    })

    it('records effective applied_patch reflecting excluded proposal chips', async () => {
        const transport = createMockTransport()
        const proposals = [
            makeProposal(
                'p1',
                {
                    search: 'enterprise',
                    filters: { status: 'pending', currency: 'USD' },
                    sort: [{ column: 'total', direction: 'desc' }],
                    tab: 'open',
                    filter_presets: ['vip'],
                    group_by: 'team',
                    date_start: '2026-01-01',
                    date_end: '2026-01-31',
                    date_period: 'month',
                },
                'Broad query',
                [
                    { type: 'search', key: 'search', label: 'Search', value_label: 'enterprise' },
                    { type: 'filter', key: 'status', label: 'Status', value_label: 'Pending' },
                    { type: 'filter', key: 'currency', label: 'Currency', value_label: 'USD' },
                    { type: 'sort', key: 'total', label: 'Sort', value_label: 'Total desc' },
                    { type: 'tab', key: 'open', label: 'Tab', value_label: 'Open' },
                    { type: 'preset', key: 'vip', label: 'Preset', value_label: 'VIP' },
                    { type: 'group_by', key: 'team', label: 'Group', value_label: 'Team' },
                    { type: 'date_window', key: 'date_window', label: 'Date', value_label: 'Jan' },
                ],
            ),
            makeProposal(
                'p2',
                { sort: [] },
                'Cleared sorting',
            ),
        ]

        let idx = 0
        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: proposals[idx++]!,
        }))

        const { table } = createScopedTable(createMultiTurnPayload(), {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        await table.ai.submitAiQuery('broad query')
        table.ai.toggleProposalChip('filter:currency')
        table.ai.toggleProposalChip('sort:total')
        table.ai.toggleProposalChip('preset:vip')
        table.ai.toggleProposalChip('date_window:date_window')
        table.ai.applyAiProposal()

        expect(table.ai.conversationHistory.value[0]?.applied_patch).toEqual({
            search: 'enterprise',
            filters: { status: 'pending' },
            tab: 'open',
            group_by: 'team',
        })

        // Next turn transmits effective patch; explicit empty sort [] is preserved when not excluded
        await table.ai.submitAiQuery('clear sorting')
        const body2 = calls[1]?.body as AiQueryRequestPayload
        expect(body2.history?.[0]?.applied_patch).toEqual({
            search: 'enterprise',
            filters: { status: 'pending' },
            tab: 'open',
            group_by: 'team',
        })

        table.ai.applyAiProposal()
        expect(table.ai.conversationHistory.value[1]?.applied_patch).toEqual({
            sort: [],
        })
    })

    it('preserves conversationHistory when follow-up query fails or proposal is discarded', async () => {
        const transport = createMockTransport()
        let mode: 'ok' | 'fail' = 'ok'
        const { client } = createStubHttpClient(() => {
            if (mode === 'fail') {
                return Promise.reject(
                    new TableHttpError({
                        message: 'Validation failed',
                        status: 422,
                        code: 'validation_failed',
                    }),
                )
            }
            return Promise.resolve({
                status: 200,
                headers: {},
                data: makeProposal('p1', { filters: { status: 'pending' } }, 'Pending orders'),
            })
        })

        const { table } = createScopedTable(createMultiTurnPayload(), {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        await table.ai.submitAiQuery('pending orders')
        table.ai.applyAiProposal()
        expect(table.ai.turnCount.value).toBe(1)

        // Failed follow-up leaves history intact
        mode = 'fail'
        await table.ai.submitAiQuery('bad follow-up')
        expect(table.ai.queryStatus.value).toBe('error')
        expect(table.ai.turnCount.value).toBe(1)

        // Discarded follow-up proposal leaves history intact and status returns to applied
        mode = 'ok'
        await table.ai.submitAiQuery('another follow-up')
        expect(table.ai.queryStatus.value).toBe('proposal')
        table.ai.discardAiProposal()
        expect(table.ai.queryStatus.value).toBe('applied')
        expect(table.ai.turnCount.value).toBe(1)
    })

    it('supports step-by-step undoLastAiQuery(), jump-back stepBackToTurn(), and resetConversation()', async () => {
        const transport = createMockTransport()
        const proposals = [
            makeProposal(
                'p1',
                {
                    filters: { status: 'pending' },
                    date_start: '2026-01-01',
                    date_end: '2026-01-31',
                    date_period: 'month',
                },
                'Turn 1: pending in Jan',
            ),
            makeProposal(
                'p2',
                { filters: { currency: 'USD' }, group_by: 'team' },
                'Turn 2: USD & grouped by team',
            ),
            makeProposal(
                'p3',
                { sort: [{ column: 'total', direction: 'desc' }] },
                'Turn 3: sorted by total desc',
            ),
        ]

        let idx = 0
        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: proposals[idx++]!,
        }))

        const initialPayload = createMultiTurnPayload({
            state: {
                page: 2,
                filters: {},
                group_by: null,
                sort: [],
            },
        })
        const initialSnapshot = JSON.parse(JSON.stringify(initialPayload.state))

        const { table } = createScopedTable(initialPayload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        await table.ai.submitAiQuery('pending jan')
        table.ai.applyAiProposal()
        await table.ai.submitAiQuery('usd team')
        table.ai.applyAiProposal()
        await table.ai.submitAiQuery('sort total')
        table.ai.applyAiProposal()
        await flushPromises()

        expect(table.ai.turnCount.value).toBe(3)
        expect(table.queryState.value.sort).toEqual([{ column: 'total', direction: 'desc' }])

        // Step back Turn 3 -> restores state after Turn 2
        table.ai.undoLastAiQuery()
        await flushPromises()
        expect(table.ai.turnCount.value).toBe(2)
        expect(table.ai.queryStatus.value).toBe('applied')
        expect(table.ai.lastAppliedExplanation.value).toBe('Turn 2: USD & grouped by team')
        expect(table.queryState.value.sort).toEqual([])
        expect(table.queryState.value.group_by).toBe('team')
        expect(table.queryState.value.filters).toEqual({ status: 'pending', currency: 'USD' })

        // Step back Turn 2 -> restores state after Turn 1
        table.ai.undoLastAiQuery()
        await flushPromises()
        expect(table.ai.turnCount.value).toBe(1)
        expect(table.ai.queryStatus.value).toBe('applied')
        expect(table.ai.lastAppliedExplanation.value).toBe('Turn 1: pending in Jan')
        expect(table.queryState.value.group_by).toBeNull()
        expect(table.queryState.value.filters).toEqual({ status: 'pending' })
        expect(table.queryState.value.date_start).toBe('2026-01-01')

        // Step back Turn 1 -> restores pre-AI initial state (and clears undefined date keys)
        table.ai.undoLastAiQuery()
        await flushPromises()
        expect(table.ai.turnCount.value).toBe(0)
        expect(table.ai.queryStatus.value).toBe('idle')
        expect(table.ai.lastAppliedExplanation.value).toBeNull()
        expect(table.ai.previousStateSnapshot.value).toBeNull()
        expect(table.queryState.value).toEqual(initialSnapshot)

        // Re-apply 3 turns to test jump-back stepBackToTurn() & resetConversation()
        idx = 0
        await table.ai.submitAiQuery('pending jan')
        table.ai.applyAiProposal()
        await table.ai.submitAiQuery('usd team')
        table.ai.applyAiProposal()
        await table.ai.submitAiQuery('sort total')
        table.ai.applyAiProposal()
        await flushPromises()

        // Out-of-bounds indices are safe no-ops
        table.ai.stepBackToTurn(-1)
        table.ai.stepBackToTurn(3)
        table.ai.stepBackToTurn(1.5)
        expect(table.ai.turnCount.value).toBe(3)

        // Jump back to before turn index 1 -> keeps Turn 1 (index 0) intact
        table.ai.stepBackToTurn(1)
        await flushPromises()
        expect(table.ai.turnCount.value).toBe(1)
        expect(table.ai.queryStatus.value).toBe('applied')
        expect(table.queryState.value.filters).toEqual({ status: 'pending' })
        expect(table.queryState.value.group_by).toBeNull()

        // resetConversation() clears thread WITHOUT mutating active table filters
        table.ai.setPrompt('draft')
        table.ai.resetConversation()
        await flushPromises()
        expect(table.ai.turnCount.value).toBe(0)
        expect(table.ai.queryStatus.value).toBe('idle')
        expect(table.ai.prompt.value).toBe('')
        expect(table.queryState.value.filters).toEqual({ status: 'pending' })

        // Re-apply 2 turns and call resetConversation({ restoreInitialState: true })
        idx = 0
        await table.ai.submitAiQuery('pending jan')
        table.ai.applyAiProposal()
        await table.ai.submitAiQuery('usd team')
        table.ai.applyAiProposal()
        await flushPromises()

        table.ai.resetConversation({ restoreInitialState: true })
        await flushPromises()
        expect(table.ai.turnCount.value).toBe(0)
        expect(table.ai.queryStatus.value).toBe('idle')
        expect(table.queryState.value.filters).toEqual({ status: 'pending' })
    })

    it('restores initial state on resetConversation({ restoreInitialState: true }) from clean baseline', async () => {
        const transport = createMockTransport()
        const proposals = [
            makeProposal('p1', { filters: { status: 'pending' } }, 'Turn 1'),
            makeProposal('p2', { filters: { currency: 'USD' } }, 'Turn 2'),
        ]
        let idx = 0
        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: proposals[idx++]!,
        }))

        const payload = createMultiTurnPayload({
            state: { filters: {}, page: 4 },
        })
        const initialSnapshot = JSON.parse(JSON.stringify(payload.state))

        const { table } = createScopedTable(payload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        await table.ai.submitAiQuery('t1')
        table.ai.applyAiProposal()
        await table.ai.submitAiQuery('t2')
        table.ai.applyAiProposal()
        await flushPromises()
        expect(table.queryState.value.filters).toEqual({ status: 'pending', currency: 'USD' })

        table.ai.resetConversation({ restoreInitialState: true })
        await flushPromises()
        expect(table.ai.turnCount.value).toBe(0)
        expect(table.ai.queryStatus.value).toBe('idle')
        expect(table.queryState.value).toEqual(initialSnapshot)
    })

    it('preserves explicit null clears in applied_patch and aborts in-flight requests on stepBackToTurn/resetConversation', async () => {
        const transport = createMockTransport()
        const signals: AbortSignal[] = []
        let mode: 'clear' | 'hang' = 'clear'

        const { client } = createStubHttpClient((req) => {
            if (req.signal) {
                signals.push(req.signal)
            }
            if (mode === 'hang') {
                return new Promise((_resolve, reject) => {
                    req.signal?.addEventListener(
                        'abort',
                        () => reject(new DOMException('Aborted', 'AbortError')),
                        { once: true },
                    )
                })
            }
            return {
                status: 200,
                headers: {},
                data: makeProposal(
                    'p_null',
                    {
                        search: null,
                        filters: { status: null },
                        tab: null,
                        group_by: null,
                    },
                    'Cleared search, status, tab, and grouping',
                ),
            }
        })

        const { table } = createScopedTable(createMultiTurnPayload(), {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        await table.ai.submitAiQuery('clear filters')
        table.ai.applyAiProposal()

        expect(table.ai.conversationHistory.value[0]?.applied_patch).toEqual({
            search: null,
            filters: { status: null },
            tab: null,
            group_by: null,
        })

        // In-flight follow-up aborted by stepBackToTurn(0)
        mode = 'hang'
        const req1 = table.ai.submitAiQuery('hanging follow-up 1')
        expect(signals[1]?.aborted).toBe(false)
        table.ai.stepBackToTurn(0)
        expect(signals[1]?.aborted).toBe(true)
        await req1
        expect(table.ai.queryStatus.value).toBe('idle')
        expect(table.ai.turnCount.value).toBe(0)

        // In-flight request aborted by resetConversation()
        const req2 = table.ai.submitAiQuery('hanging follow-up 2')
        expect(signals[2]?.aborted).toBe(false)
        table.ai.resetConversation()
        expect(signals[2]?.aborted).toBe(true)
        await req2
        expect(table.ai.queryStatus.value).toBe('idle')
    })
})

import { afterEach, describe, expect, it, vi } from 'vitest'
import { computed, effectScope, ref, type EffectScope } from 'vue'
import {
    buildClarificationChoiceKey,
    mergeClarificationState,
    useTableAi,
} from '../../resources/js/composables/useTableAi'
import { createColumnSchema, createFilterSchema, createTablePayload } from '../../resources/js/testing'
import type { TableQueryState } from '../../resources/js/types/state'
import type { TableHttpClient, TableHttpRequest, TableHttpResponse } from '../../resources/js/types/transport'
import type {
    AiClarificationPrompt,
    AiQueryProposalResponse,
    AiQueryRequestPayload,
} from '../../resources/js/types/wire'

vi.mock('virtual:tabula-env', () => ({
    hasTanStackQuery: false,
    createTanStackQueryTransport: undefined,
}))

function createStubHttpClient(
    handler: (req: TableHttpRequest) => TableHttpResponse | Promise<TableHttpResponse>,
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

function makeBaseState(overrides?: Partial<TableQueryState>): TableQueryState {
    return {
        page: 2,
        cursor: 'cur-2',
        per_page: 25,
        sort: [{ column: 'id', direction: 'asc' }],
        search: 'initial',
        filters: { status: 'paid', region: 'EU' },
        tab: 'all',
        filter_presets: ['recent'],
        group_by: null,
        view: null,
        mode: 'table',
        now: '2026-01-01T00:00:00.000Z',
        timezone: 'UTC',
        ...overrides,
    }
}

function makeProposal(overrides?: Partial<AiQueryProposalResponse>): AiQueryProposalResponse {
    return {
        proposal_id: 'prop-1',
        schema_hash: 'mock-schema-hash',
        patch: { filters: { amount: { min: 3000, max: null } } },
        validated_state: makeBaseState(),
        applied_chips: [],
        explanation: 'Filtered by amount',
        confidence: 0.45,
        ambiguities: ['Whether 3,000 means cents or dollars'],
        dropped_fields: [],
        cached: false,
        clarifications: [],
        ...overrides,
    }
}

const sampleClarifications: AiClarificationPrompt[] = [
    {
        id: 'clar-1',
        question: 'Compare Amount against stored minor units or display units?',
        options: [
            {
                id: 'clar-1-a',
                label: 'Use stored minor units: 3,000 → 300000',
                prompt_patch: null,
                state_override: {
                    filters: {
                        amount: { min: 300000, max: null },
                    },
                },
            },
            {
                id: 'clar-1-b',
                label: 'Keep 3,000 as the stored value',
                prompt_patch: 'the stored values in amount are already in major units',
                state_override: null,
            },
        ],
    },
]

describe('FEAT-46: mergeClarificationState & useTableAi clarifications', () => {
    const scopes: EffectScope[] = []

    afterEach(() => {
        while (scopes.length > 0) {
            scopes.pop()?.stop()
        }
        delete (Object.prototype as Record<string, unknown>)['polluted']
    })

    it('mergeClarificationState shallow-merges filters, replaces scalars, and ignores prototype keys', () => {
        const base = makeBaseState({
            filters: { status: 'paid', region: 'EU', amount: { min: 100 } },
        })

        const override = JSON.parse(
            JSON.stringify({
                search: 'acme',
                tab: 'open',
                per_page: 50,
                sort: [{ column: 'amount', direction: 'desc' }],
                filters: {
                    amount: { min: 300000, max: null },
                    status: null,
                    __proto__: { polluted: true },
                    constructor: { polluted: true },
                    prototype: { polluted: true },
                },
                __proto__: { polluted: true },
                constructor: { polluted: true },
                prototype: { polluted: true },
            }),
        ) as Partial<TableQueryState>

        const merged = mergeClarificationState(base, override)

        expect(merged.search).toBe('acme')
        expect(merged.tab).toBe('open')
        expect(merged.per_page).toBe(50)
        expect(merged.sort).toEqual([{ column: 'amount', direction: 'desc' }])
        expect(merged.filters).toEqual({
            region: 'EU',
            amount: { min: 300000, max: null },
        })
        expect(Object.hasOwn(merged, 'constructor')).toBe(false)
        expect(Object.hasOwn(merged, 'prototype')).toBe(false)
        expect(Object.hasOwn(merged.filters, 'constructor')).toBe(false)
        expect(Object.hasOwn(merged.filters, 'prototype')).toBe(false)
        expect(({} as Record<string, unknown>)['polluted']).toBeUndefined()

        // Base state remains unmutated
        expect(base.search).toBe('initial')
        expect(base.filters).toEqual({ status: 'paid', region: 'EU', amount: { min: 100 } })
    })

    it('gates canUnitGrounding, canValueHints, and canClarificationChips on query + schema.ai + capabilities', () => {
        const payload = createTablePayload({
            schema: {
                capabilities: {
                    ai_query: true,
                    ai_unit_grounding: true,
                    ai_value_hints: false,
                    ai_clarification_chips: true,
                },
                ai: {
                    query: true,
                    unit_grounding: true,
                    value_hints: true,
                    clarification_chips: false,
                    clarification_confidence_threshold: 0.6,
                },
                columns: [
                    createColumnSchema({
                        key: 'amount',
                        label: 'Amount',
                    }),
                    createColumnSchema({
                        key: 'status',
                        label: 'Status',
                    }),
                ],
            },
        })
        const schemaRef = ref(payload.schema)
        const endpointsRef = computed(() => payload.endpoints)
        const queryStateRef = ref(payload.state)
        const { client } = createStubHttpClient(async () => ({
            status: 200,
            headers: {},
            data: makeProposal(),
        }))

        const scope = effectScope()
        scopes.push(scope)
        const ai = scope.run(() =>
            useTableAi({
                schema: schemaRef,
                endpoints: endpointsRef,
                queryState: queryStateRef,
                httpClient: client,
                applyQueryState: vi.fn(),
            }),
        )!

        expect(ai.canUnitGrounding.value).toBe(true)
        expect(ai.canValueHints.value).toBe(false)
        expect(ai.canClarificationChips.value).toBe(false)

        schemaRef.value = {
            ...schemaRef.value,
            capabilities: {
                ...schemaRef.value.capabilities,
                ai_value_hints: true,
                ai_clarification_chips: true,
            },
            ai: {
                ...schemaRef.value.ai!,
                clarification_chips: true,
            },
        }

        expect(ai.canValueHints.value).toBe(true)
        expect(ai.canClarificationChips.value).toBe(true)
    })

    it('pendingClarifications returns [] when disabled, when gate fails, and when all option ids are chosen', async () => {
        const payload = createTablePayload({
            schema: {
                capabilities: {
                    ai_query: true,
                    ai_clarification_chips: false,
                },
                ai: {
                    query: true,
                    clarification_chips: true,
                    clarification_confidence_threshold: 0.6,
                },
                filters: [createFilterSchema({ key: 'amount', label: 'Amount', type: 'number_range' })],
            },
        })
        const schemaRef = ref(payload.schema)
        const endpointsRef = computed(() => payload.endpoints)
        const queryStateRef = ref(payload.state)

        let nextResponse = makeProposal({
            confidence: 0.4,
            ambiguities: ['Ambiguous scale'],
            clarifications: sampleClarifications,
        })
        const { client } = createStubHttpClient(async () => ({
            status: 200,
            headers: {},
            data: nextResponse,
        }))

        const scope = effectScope()
        scopes.push(scope)
        const ai = scope.run(() =>
            useTableAi({
                schema: schemaRef,
                endpoints: endpointsRef,
                queryState: queryStateRef,
                httpClient: client,
                applyQueryState: vi.fn(),
            }),
        )!

        // 1. Disabled capability -> []
        await ai.submitAiQuery('orders over 3000')
        expect(ai.pendingClarifications.value).toEqual([])

        // 2. Enable capability, but gate fails (confidence >= threshold and ambiguities empty) -> []
        schemaRef.value = {
            ...schemaRef.value,
            capabilities: { ...schemaRef.value.capabilities, ai_clarification_chips: true },
        }
        nextResponse = makeProposal({
            confidence: 0.85,
            ambiguities: [],
            clarifications: sampleClarifications,
        })
        await ai.submitAiQuery('orders over 3000')
        expect(ai.pendingClarifications.value).toEqual([])

        // 3. Gate passes via low confidence -> shows prompt
        nextResponse = makeProposal({
            confidence: 0.55,
            ambiguities: [],
            clarifications: sampleClarifications,
        })
        await ai.submitAiQuery('orders over 3000')
        expect(ai.pendingClarifications.value).toHaveLength(1)

        // 4. Choosing first option leaves second option unchosen, so prompt remains visible
        await ai.resolveClarification(sampleClarifications[0]!.options[0]!)
        expect(ai.pendingClarifications.value).toHaveLength(1)

        // 5. Choosing every remaining option hides the prompt
        await ai.resolveClarification(sampleClarifications[0]!.options[1]!)
        expect(ai.pendingClarifications.value).toEqual([])
    })

    it('resolveClarification sends appended prompt_patch + merged stateOverride, deduplicates clicks, clamps max_prompt_length, and resets on next submission', async () => {
        const payload = createTablePayload({
            schema: {
                capabilities: {
                    ai_query: true,
                    ai_clarification_chips: true,
                },
                ai: {
                    query: true,
                    clarification_chips: true,
                    clarification_confidence_threshold: 0.6,
                    max_prompt_length: 45,
                },
            },
            state: makeBaseState({
                filters: { status: 'paid' },
            }),
        })
        const schemaRef = ref(payload.schema)
        const endpointsRef = computed(() => payload.endpoints)
        const queryStateRef = ref(payload.state)

        const { client, calls } = createStubHttpClient(async () => ({
            status: 200,
            headers: {},
            data: makeProposal({
                confidence: 0.4,
                ambiguities: ['Which scale?'],
                clarifications: sampleClarifications,
            }),
        }))

        const scope = effectScope()
        scopes.push(scope)
        const ai = scope.run(() =>
            useTableAi({
                schema: schemaRef,
                endpoints: endpointsRef,
                queryState: queryStateRef,
                httpClient: client,
                applyQueryState: vi.fn(),
            }),
        )!

        await ai.submitAiQuery('orders over 3000')
        expect(calls).toHaveLength(1)

        // Click option A (state_override only, prompt_patch null)
        await ai.resolveClarification(sampleClarifications[0]!.options[0]!)
        expect(calls).toHaveLength(2)
        const bodyA = calls[1]!.body as AiQueryRequestPayload
        expect(bodyA.prompt).toBe('orders over 3000')
        expect(bodyA.state.filters).toEqual({
            status: 'paid',
            amount: { min: 300000, max: null },
        })

        // Second click on same option A is a no-op
        const secondAttempt = await ai.resolveClarification(sampleClarifications[0]!.options[0]!)
        expect(secondAttempt).toBeNull()
        expect(calls).toHaveLength(2)

        // Click option B (prompt_patch appended & clamped to max_prompt_length = 45)
        await ai.resolveClarification(sampleClarifications[0]!.options[1]!)
        expect(calls).toHaveLength(3)
        const bodyB = calls[2]!.body as AiQueryRequestPayload
        expect(bodyB.prompt!.length).toBeLessThanOrEqual(45)
        expect(bodyB.prompt).toBe(
            'orders over 3000 the stored values in amount are already in major units'
                .slice(0, 45)
                .trim(),
        )
        expect(bodyB.state.filters).toEqual({ status: 'paid' })

        // Next direct submitAiQuery resets chosenClarificationOptionIds
        expect(ai.chosenClarificationOptionIds.value.size).toBe(2)
        await ai.submitAiQuery('fresh query')
        expect(ai.chosenClarificationOptionIds.value.size).toBe(0)
        expect(calls).toHaveLength(4)
    })

    it('mergeClarificationState restricts to allowlisted TableQueryState keys and normalizes search: null to empty string', () => {
        const base = makeBaseState({
            search: 'existing search',
            date_start: '2026-01-01',
            date_end: '2026-01-31',
            date_period: 'month',
        })

        const override = {
            search: null,
            date_start: null,
            date_end: null,
            date_period: null,
            per_page: 50,
            injected_unknown: 'should-not-copy',
        } as unknown as Parameters<typeof mergeClarificationState>[1]

        const merged = mergeClarificationState(base, override)

        expect(merged.search).toBe('')
        expect(merged.date_start).toBeNull()
        expect(merged.date_end).toBeNull()
        expect(merged.date_period).toBeNull()
        expect(merged.per_page).toBe(50)
        expect(Object.hasOwn(merged, 'injected_unknown')).toBe(false)
    })

    it('preserves per_page and explicit null date_start/date_end/date_period overrides past toNonPaginatedQueryState', async () => {
        const payload = createTablePayload({
            schema: {
                capabilities: { ai_query: true, ai_clarification_chips: true },
                ai: { query: true, clarification_chips: true, clarification_confidence_threshold: 0.6 },
            },
            state: makeBaseState({
                per_page: 25,
                date_start: '2026-01-01',
                date_end: '2026-01-31',
                date_period: 'month',
            }),
        })
        const { client, calls } = createStubHttpClient(async () => ({
            status: 200,
            headers: {},
            data: makeProposal({
                confidence: 0.4,
                ambiguities: ['Date ambiguity'],
                clarifications: [
                    {
                        id: 'clar-date',
                        question: 'Clear date window and show 50 rows?',
                        options: [
                            {
                                id: 'clar-date-a',
                                label: 'All dates, 50 per page, clear search',
                                prompt_patch: 'across all dates',
                                state_override: {
                                    search: null,
                                    per_page: 50,
                                    date_start: null,
                                    date_end: null,
                                    date_period: null,
                                },
                            },
                        ],
                    },
                ],
            }),
        }))

        const scope = effectScope()
        scopes.push(scope)
        const ai = scope.run(() =>
            useTableAi({
                schema: ref(payload.schema),
                endpoints: computed(() => payload.endpoints),
                queryState: ref(payload.state),
                httpClient: client,
                applyQueryState: vi.fn(),
            }),
        )!

        await ai.submitAiQuery('show orders')
        await ai.resolveClarification(ai.pendingClarifications.value[0]!.options[0]!)

        expect(calls).toHaveLength(2)
        const reqBody = calls[1]!.body as AiQueryRequestPayload
        expect(reqBody.state.search).toBe('')
        expect(reqBody.state.per_page).toBe(50)
        expect(reqBody.state.date_start).toBeNull()
        expect(reqBody.state.date_end).toBeNull()
        expect(reqBody.state.date_period).toBeNull()
    })

    it('guards loading state, keys choices by question::optionId across follow-up questions, and rolls back on failure or early return', async () => {
        const payload = createTablePayload({
            schema: {
                capabilities: { ai_query: true, ai_clarification_chips: true },
                ai: { query: true, clarification_chips: true, clarification_confidence_threshold: 0.6 },
            },
        })

        let mode: 'q1' | 'pending' | 'fail' | 'q2' = 'q1'
        let resolvePending!: (res: TableHttpResponse) => void
        const { client, calls } = createStubHttpClient(() => {
            if (mode === 'pending') {
                return new Promise<TableHttpResponse>((resolve) => {
                    resolvePending = resolve
                })
            }
            if (mode === 'fail') {
                return Promise.reject(new Error('Network failure'))
            }
            if (mode === 'q2') {
                return Promise.resolve({
                    status: 200,
                    headers: {},
                    data: makeProposal({
                        proposal_id: 'prop-2',
                        confidence: 0.45,
                        ambiguities: ['Currency unclear'],
                        clarifications: [
                            {
                                id: 'clar-1',
                                question: 'Which currency did you mean?',
                                options: [
                                    { id: 'clar-1-a', label: 'USD', prompt_patch: 'in USD', state_override: null },
                                    { id: 'clar-1-b', label: 'EUR', prompt_patch: 'in EUR', state_override: null },
                                ],
                            },
                        ],
                    }),
                })
            }
            return Promise.resolve({
                status: 200,
                headers: {},
                data: makeProposal({
                    proposal_id: 'prop-1',
                    confidence: 0.4,
                    ambiguities: ['Scale unclear'],
                    clarifications: sampleClarifications,
                }),
            })
        })

        const endpointsRef = ref(payload.endpoints)
        const scope = effectScope()
        scopes.push(scope)
        const ai = scope.run(() =>
            useTableAi({
                schema: ref(payload.schema),
                endpoints: computed(() => endpointsRef.value),
                queryState: ref(payload.state),
                httpClient: client,
                applyQueryState: vi.fn(),
                onError: vi.fn(),
            }),
        )!

        await ai.submitAiQuery('orders over 3000')
        expect(calls).toHaveLength(1)

        // While loading, calling resolveClarification on another option is guarded (returns null, no extra call)
        mode = 'pending'
        const pendingPromise = ai.resolveClarification(sampleClarifications[0]!.options[0]!)
        expect(ai.queryStatus.value).toBe('loading')
        const concurrentAttempt = await ai.resolveClarification(sampleClarifications[0]!.options[1]!)
        expect(concurrentAttempt).toBeNull()
        expect(calls).toHaveLength(2)

        // Resolve first clarification into a distinct follow-up question that reuses positional id 'clar-1-a'
        mode = 'q2'
        resolvePending({
            status: 200,
            headers: {},
            data: makeProposal({
                proposal_id: 'prop-2',
                confidence: 0.45,
                ambiguities: ['Currency unclear'],
                clarifications: [
                    {
                        id: 'clar-1',
                        question: 'Which currency did you mean?',
                        options: [
                            { id: 'clar-1-a', label: 'USD', prompt_patch: 'in USD', state_override: null },
                            { id: 'clar-1-b', label: 'EUR', prompt_patch: 'in EUR', state_override: null },
                        ],
                    },
                ],
            }),
        })
        await pendingPromise

        const q1Key = buildClarificationChoiceKey(sampleClarifications[0]!.question, 'clar-1-a')
        const q2Key = buildClarificationChoiceKey('Which currency did you mean?', 'clar-1-a')
        expect(ai.chosenClarificationOptionIds.value.has(q1Key)).toBe(true)
        expect(ai.chosenClarificationOptionIds.value.has(q2Key)).toBe(false)
        expect(ai.pendingClarifications.value).toHaveLength(1)

        // Failing request rolls back q2Key so it can be retried
        mode = 'fail'
        const failedRes = await ai.resolveClarification(ai.pendingClarifications.value[0]!.options[0]!)
        expect(failedRes).toBeNull()
        expect(ai.chosenClarificationOptionIds.value.has(q2Key)).toBe(false)

        // Early return (missing endpoint) also rolls back key
        endpointsRef.value = { ...endpointsRef.value, ai_query: null }
        const earlyRes = await ai.resolveClarification({
            id: 'clar-1-a',
            label: 'USD',
            prompt_patch: 'in USD',
            state_override: null,
        }, 'Which currency did you mean?')
        expect(earlyRes).toBeNull()
        expect(ai.chosenClarificationOptionIds.value.has(q2Key)).toBe(false)
    })
})

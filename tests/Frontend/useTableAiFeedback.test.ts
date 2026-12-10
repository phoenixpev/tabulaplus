import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, effectScope, h, type EffectScope } from 'vue'
import TableAiAssistantBar from '../../resources/js/components/TableAiAssistantBar.vue'
import TableAiFormattingPreviewBanner from '../../resources/js/components/TableAiFormattingPreviewBanner.vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import { TabulaPlugin } from '../../resources/js/plugin'
import {
    createColumnSchema,
    createFilterSchema,
    createMockTransport,
    createTablePayload,
} from '../../resources/js/testing'
import type { TableHttpClient, TableHttpRequest, TableHttpResponse } from '../../resources/js/types/transport'
import type {
    AiFormattingProposalResponse,
    AiProposalOutcome,
    AiQueryProposalResponse,
    ConditionalFormattingRule,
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

function createFeedbackPayload(
    options: {
        aiFeedback?: boolean
        feedbackEndpoint?: string | null
        formatting?: boolean
        multiTurn?: boolean
        preferenceDriver?: string
    } = {},
) {
    const aiFeedback = options.aiFeedback ?? true
    const feedbackEndpoint =
        options.feedbackEndpoint !== undefined
            ? options.feedbackEndpoint
            : aiFeedback
              ? '/tabula/test-table/ai/feedback'
              : null

    return createTablePayload({
        schema: {
            name: 'orders',
            ...(options.preferenceDriver !== undefined
                ? { preference_driver: options.preferenceDriver }
                : {}),
            capabilities: {
                ai_query: true,
                ai_export_prefill: true,
                exports: true,
                ai_feedback: aiFeedback,
                ...(options.multiTurn ? { ai_multi_turn: true } : {}),
                ...(options.formatting
                    ? {
                          conditional_formatting: true,
                          ai_conditional_formatting: true,
                      }
                    : {}),
            },
            conditional_formatting: options.formatting ? { can_manage: true } : null,
            ai: {
                query: true,
                export_prefill: true,
                conditional_formatting: options.formatting ?? false,
                max_prompt_length: 500,
                merge_mode: 'merge',
                example_prompts: ['Pending orders'],
                allow_row_sample: false,
                ...(options.multiTurn ? { multi_turn: true, max_turns: 3 } : {}),
            },
        },
        columns: [
            createColumnSchema({ key: 'id', label: 'ID', sortable: true }),
            createColumnSchema({ key: 'status', label: 'Status', sortable: true }),
            createColumnSchema({ key: 'total', label: 'Total', sortable: true }),
        ],
        filters: [
            createFilterSchema({
                key: 'status',
                label: 'Status',
                type: 'select',
                options: [{ value: 'pending', label: 'Pending' }],
            }),
        ],
        endpoints: {
            ai_feedback: feedbackEndpoint,
        },
    })
}

function createQueryProposal(
    overrides: Partial<AiQueryProposalResponse> = {},
): AiQueryProposalResponse {
    return {
        proposal_id: '01JXZ8N2K9Q4M7B6W3V5Y1R8TP',
        schema_hash: 'mock-schema-hash',
        patch: {
            filters: { status: 'pending' },
        },
        validated_state: createFeedbackPayload().state,
        applied_chips: [{ type: 'filter', key: 'status', label: 'Status', value_label: 'Pending' }],
        explanation: 'Filtered to pending orders.',
        confidence: 0.94,
        ambiguities: [],
        dropped_fields: [],
        cached: false,
        ...overrides,
    }
}

function createFormattingRule(): ConditionalFormattingRule {
    return {
        id: 'ai_rule_1',
        name: 'Pending over 3k',
        enabled: true,
        priority: 0,
        scope: 'row',
        target_column: null,
        condition: {
            combinator: 'and',
            rules: [{ field: 'status', operator: 'equals', value_type: 'literal', value: 'pending' }],
        },
        style: {
            tone: 'warning',
            palette: 'amber',
            emphasis: 'tinted',
            font_weight: 'semibold',
            text_decoration: null,
            indicator: { type: 'badge', icon: null, label: 'Pending' },
            tooltip: null,
        },
    }
}

function createFormattingProposal(
    overrides: Partial<AiFormattingProposalResponse> = {},
): AiFormattingProposalResponse {
    return {
        proposal_id: '01JXZ8N2K9Q4M7B6W3V5Y1R8TQ',
        schema_hash: 'mock-schema-hash',
        merge_mode: 'merge',
        proposed_rules: [createFormattingRule()],
        explanation: 'Highlights pending orders.',
        confidence: 0.93,
        ambiguities: [],
        dropped_rules: [],
        cached: false,
        ...overrides,
    }
}

describe('useTableAi feedback telemetry (FEAT-48)', () => {
    const activeScopes: EffectScope[] = []
    const mountedWrappers: Array<{ unmount: () => void }> = []

    function createScopedTable(
        ...args: Parameters<typeof useServerTable>
    ): ReturnType<typeof useServerTable> {
        const scope = effectScope()
        activeScopes.push(scope)
        const table = scope.run(() => useServerTable(...args))
        if (!table) {
            throw new Error('Failed to create table inside effectScope')
        }
        return table
    }

    afterEach(() => {
        for (const wrapper of mountedWrappers.splice(0)) {
            wrapper.unmount()
        }
        for (const scope of activeScopes.splice(0)) {
            scope.stop()
        }
    })

    it('makes zero network calls when capabilities.ai_feedback is false or endpoints.ai_feedback is null', () => {
        const transport = createMockTransport()
        const { client, calls } = createStubHttpClient(() => ({
            status: 204,
            headers: {},
            data: null,
        }))

        const disabledCapTable = createScopedTable(
            createFeedbackPayload({
                aiFeedback: false,
                feedbackEndpoint: '/tabula/test-table/ai/feedback',
            }),
            { transport, httpClient: client, syncUrl: false },
        )
        disabledCapTable.ai.sendAiFeedback('01JXZ8N2K9Q4M7B6W3V5Y1R8TP', 'applied')
        disabledCapTable.ai.sendAiFeedback('01JXZ8N2K9Q4M7B6W3V5Y1R8TP', 'undone')
        disabledCapTable.ai.sendAiFeedback('01JXZ8N2K9Q4M7B6W3V5Y1R8TP', 'discarded')
        expect(calls).toHaveLength(0)

        const nullEndpointTable = createScopedTable(
            createFeedbackPayload({
                aiFeedback: true,
                feedbackEndpoint: null,
            }),
            { transport, httpClient: client, syncUrl: false },
        )
        nullEndpointTable.ai.sendAiFeedback('01JXZ8N2K9Q4M7B6W3V5Y1R8TP', 'applied')
        expect(calls).toHaveLength(0)

        const enabledTable = createScopedTable(createFeedbackPayload(), {
            transport,
            httpClient: client,
            syncUrl: false,
        })
        enabledTable.ai.sendAiFeedback(null, 'applied')
        enabledTable.ai.sendAiFeedback(undefined, 'discarded')
        enabledTable.ai.sendAiFeedback('   ', 'undone')
        expect(calls).toHaveLength(0)
    })

    it('sends fire-and-forget POST without idempotencyKey and swallows rejected promises without surfacing errors', async () => {
        const transport = createMockTransport()
        const onError = vi.fn()
        const { client, calls } = createStubHttpClient(() =>
            Promise.reject(new Error('Network down')),
        )

        const table = createScopedTable(createFeedbackPayload(), {
            transport,
            httpClient: client,
            syncUrl: false,
            onError,
        })

        const outcomes: AiProposalOutcome[] = ['applied', 'undone', 'discarded']
        for (const outcome of outcomes) {
            table.ai.sendAiFeedback('01JXZ8N2K9Q4M7B6W3V5Y1R8TP', outcome)
        }
        await flushPromises()

        expect(calls).toHaveLength(3)
        expect(calls.map((c) => c.body)).toEqual([
            { proposal_id: '01JXZ8N2K9Q4M7B6W3V5Y1R8TP', outcome: 'applied' },
            { proposal_id: '01JXZ8N2K9Q4M7B6W3V5Y1R8TP', outcome: 'undone' },
            { proposal_id: '01JXZ8N2K9Q4M7B6W3V5Y1R8TP', outcome: 'discarded' },
        ])
        for (const call of calls) {
            expect(call.url).toBe('/tabula/test-table/ai/feedback')
            expect(call.method).toBe('POST')
            expect(call.idempotencyKey).toBeUndefined()
        }
        expect(table.ai.queryError.value).toBeNull()
        expect(table.ai.formattingError.value).toBeNull()
        expect(onError).not.toHaveBeenCalled()
    })

    it('emits applied and undone pings in TableAiAssistantBar without blocking apply, and never re-pings', async () => {
        const transport = createMockTransport()
        const proposal = createQueryProposal()
        let rejectFeedback = false
        const pendingFeedback: { resolve: (() => void) | null } = { resolve: null }

        const { client, calls } = createStubHttpClient((req) => {
            if (req.url.endsWith('/ai/feedback')) {
                if (rejectFeedback) {
                    return Promise.reject(new Error('Feedback 500'))
                }
                return new Promise<TableHttpResponse>((resolve) => {
                    pendingFeedback.resolve = () =>
                        resolve({ status: 204, headers: {}, data: null })
                })
            }
            return { status: 200, headers: {}, data: proposal }
        })

        const table = createScopedTable(createFeedbackPayload(), {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        const wrapper = mount(TableAiAssistantBar, {
            props: { table, open: true },
            global: { plugins: [[TabulaPlugin, {}]] },
            attachTo: document.body,
        })
        mountedWrappers.push(wrapper)

        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('Pending orders')
        await wrapper.find('form').trigger('submit')
        await flushPromises()

        // Ensure no model selector, tier label, or cost UI leaked into markup
        expect(wrapper.html()).not.toMatch(/model[_-]?tier|cost|gemini/i)

        // Apply while feedback promise is still pending: apply completes immediately
        await wrapper.find('[data-tabula-ai-apply]').trigger('click')
        await flushPromises()

        expect(table.ai.queryStatus.value).toBe('applied')
        expect(table.ai.proposal.value).toBeNull()

        const feedbackCallsAfterApply = calls.filter((c) => c.url.endsWith('/ai/feedback'))
        expect(feedbackCallsAfterApply).toHaveLength(1)
        expect(feedbackCallsAfterApply[0]?.body).toEqual({
            proposal_id: proposal.proposal_id,
            outcome: 'applied',
        })

        // Resolve pending feedback
        pendingFeedback.resolve?.()
        await flushPromises()

        // Undo emits undone once; rejected feedback produces no error banner
        rejectFeedback = true
        await wrapper.find('[data-tabula-ai-undo]').trigger('click')
        await flushPromises()

        const feedbackCallsAfterUndo = calls.filter((c) => c.url.endsWith('/ai/feedback'))
        expect(feedbackCallsAfterUndo).toHaveLength(2)
        expect(feedbackCallsAfterUndo[1]?.body).toEqual({
            proposal_id: proposal.proposal_id,
            outcome: 'undone',
        })
        expect(wrapper.find('[data-tabula-ai-error]').exists()).toBe(false)
    })

    it('emits applied for prefill apply and discarded for dismiss/close in TableAiAssistantBar', async () => {
        const transport = createMockTransport()
        const prefillProposal = createQueryProposal({
            proposal_id: '01JXZ8N2K9Q4M7B6W3V5Y1R8AA',
            patch: {},
            applied_chips: [],
            prefill: {
                kind: 'export',
                chips: [{ key: 'format', label: 'Format', value_label: 'CSV' }],
                export: { format: 'csv', scope: 'filtered' },
            },
        })
        const dismissProposal = createQueryProposal({
            proposal_id: '01JXZ8N2K9Q4M7B6W3V5Y1R8BB',
        })
        const closeProposal = createQueryProposal({
            proposal_id: '01JXZ8N2K9Q4M7B6W3V5Y1R8CC',
        })
        const queue = [prefillProposal, dismissProposal, closeProposal]

        const { client, calls } = createStubHttpClient((req) => {
            if (req.url.endsWith('/ai/feedback')) {
                return { status: 204, headers: {}, data: null }
            }
            return { status: 200, headers: {}, data: queue.shift() }
        })

        const table = createScopedTable(createFeedbackPayload(), {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        const wrapper = mount(TableAiAssistantBar, {
            props: { table, open: true },
            global: { plugins: [[TabulaPlugin, {}]] },
            attachTo: document.body,
        })
        mountedWrappers.push(wrapper)

        // 1. Prefill apply
        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('Export csv')
        await wrapper.find('form').trigger('submit')
        await flushPromises()
        await wrapper.find('[data-tabula-ai-apply-prefill="export"]').trigger('click')
        await flushPromises()

        // 2. Dismiss proposal
        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('Pending')
        await wrapper.find('form').trigger('submit')
        await flushPromises()
        await wrapper.find('[data-tabula-ai-dismiss]').trigger('click')
        await flushPromises()

        // 3. Close while proposal open
        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('Pending again')
        await wrapper.find('form').trigger('submit')
        await flushPromises()
        await wrapper.find('[data-tabula-ai-close]').trigger('click')
        await flushPromises()

        const feedbackBodies = calls
            .filter((c) => c.url.endsWith('/ai/feedback'))
            .map((c) => c.body)

        expect(feedbackBodies).toEqual([
            { proposal_id: '01JXZ8N2K9Q4M7B6W3V5Y1R8AA', outcome: 'applied' },
            { proposal_id: '01JXZ8N2K9Q4M7B6W3V5Y1R8BB', outcome: 'discarded' },
            { proposal_id: '01JXZ8N2K9Q4M7B6W3V5Y1R8CC', outcome: 'discarded' },
        ])
    })

    it('emits zero feedback pings in TableAiAssistantBar when capabilities.ai_feedback is false', async () => {
        const transport = createMockTransport()
        const proposal = createQueryProposal()
        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: proposal,
        }))

        const table = createScopedTable(
            createFeedbackPayload({
                aiFeedback: false,
                feedbackEndpoint: '/tabula/test-table/ai/feedback',
            }),
            { transport, httpClient: client, syncUrl: false },
        )

        const wrapper = mount(TableAiAssistantBar, {
            props: { table, open: true },
            global: { plugins: [[TabulaPlugin, {}]] },
            attachTo: document.body,
        })
        mountedWrappers.push(wrapper)

        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('Pending')
        await wrapper.find('form').trigger('submit')
        await flushPromises()
        await wrapper.find('[data-tabula-ai-apply]').trigger('click')
        await flushPromises()
        await wrapper.find('[data-tabula-ai-undo]').trigger('click')
        await flushPromises()

        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('Pending 2')
        await wrapper.find('form').trigger('submit')
        await flushPromises()
        await wrapper.find('[data-tabula-ai-dismiss]').trigger('click')
        await flushPromises()

        expect(calls.filter((c) => c.url.endsWith('/ai/feedback'))).toHaveLength(0)
    })

    it('emits applied, undone, and discarded pings in TableAiFormattingPreviewBanner', async () => {
        const transport = createMockTransport()
        const p1 = createFormattingProposal({ proposal_id: '01JXZ8N2K9Q4M7B6W3V5Y1R8D1' })
        const p2 = createFormattingProposal({ proposal_id: '01JXZ8N2K9Q4M7B6W3V5Y1R8D2' })
        const p3 = createFormattingProposal({ proposal_id: '01JXZ8N2K9Q4M7B6W3V5Y1R8D3' })
        const queue = [p1, p2, p3]

        const { client, calls } = createStubHttpClient((req) => {
            if (req.url.endsWith('/ai/feedback')) {
                return Promise.reject(new Error('Ignored feedback error'))
            }
            return { status: 200, headers: {}, data: queue.shift() }
        })

        const table = createScopedTable(createFeedbackPayload({ formatting: true }), {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        const wrapper = mount(TableAiFormattingPreviewBanner, {
            props: { table },
            global: { plugins: [[TabulaPlugin, {}]] },
            attachTo: document.body,
        })
        mountedWrappers.push(wrapper)

        // 1. Save -> applied, then Undo -> undone
        await table.ai.submitAiFormatting('Highlight pending')
        await flushPromises()
        expect(wrapper.html()).not.toMatch(/model[_-]?tier|cost|gemini/i)

        await wrapper.find('[data-tabula-ai-formatting-save]').trigger('click')
        await flushPromises()

        await wrapper.find('[data-tabula-ai-formatting-undo]').trigger('click')
        await flushPromises()

        // 2. Discard button -> discarded
        await table.ai.submitAiFormatting('Highlight pending 2')
        await flushPromises()
        await wrapper.find('[data-tabula-ai-formatting-discard]').trigger('click')
        await flushPromises()

        // 3. Escape key in preview mode -> discarded
        await table.ai.submitAiFormatting('Highlight pending 3')
        await flushPromises()
        await wrapper.find('[data-tabula-ai-formatting-preview]').trigger('keydown.escape')
        await flushPromises()

        const feedbackBodies = calls
            .filter((c) => c.url.endsWith('/ai/feedback'))
            .map((c) => c.body)

        expect(feedbackBodies).toEqual([
            { proposal_id: '01JXZ8N2K9Q4M7B6W3V5Y1R8D1', outcome: 'applied' },
            { proposal_id: '01JXZ8N2K9Q4M7B6W3V5Y1R8D1', outcome: 'undone' },
            { proposal_id: '01JXZ8N2K9Q4M7B6W3V5Y1R8D2', outcome: 'discarded' },
            { proposal_id: '01JXZ8N2K9Q4M7B6W3V5Y1R8D3', outcome: 'discarded' },
        ])
        expect(table.ai.formattingError.value).toBeNull()
    })

    it('does not emit applied in TableAiFormattingPreviewBanner when save fails or when ai_feedback is disabled', async () => {
        const transport = createMockTransport({
            setHandler: () => Promise.reject(new Error('Save failed')),
        })

        const p1 = createFormattingProposal({ proposal_id: '01JXZ8N2K9Q4M7B6W3V5Y1R8E1' })
        const { client, calls } = createStubHttpClient((req) => {
            if (req.url.endsWith('/ai/feedback')) {
                return { status: 204, headers: {}, data: null }
            }
            return { status: 200, headers: {}, data: p1 }
        })

        const table = createScopedTable(
            createFeedbackPayload({ formatting: true, preferenceDriver: 'session' }),
            {
                transport,
                httpClient: client,
                syncUrl: false,
            },
        )

        const wrapper = mount(TableAiFormattingPreviewBanner, {
            props: { table },
            global: { plugins: [[TabulaPlugin, {}]] },
            attachTo: document.body,
        })
        mountedWrappers.push(wrapper)

        await table.ai.submitAiFormatting('Highlight pending')
        await flushPromises()
        await wrapper.find('[data-tabula-ai-formatting-save]').trigger('click')
        await flushPromises()

        // Save failed -> no applied ping
        expect(calls.filter((c) => c.url.endsWith('/ai/feedback'))).toHaveLength(0)

        // Disabled capability -> zero pings on save/undo/discard
        const disabledTable = createScopedTable(
            createFeedbackPayload({
                formatting: true,
                aiFeedback: false,
                feedbackEndpoint: '/tabula/test-table/ai/feedback',
            }),
            { transport: createMockTransport(), httpClient: client, syncUrl: false },
        )
        const disabledWrapper = mount(TableAiFormattingPreviewBanner, {
            props: { table: disabledTable },
            global: { plugins: [[TabulaPlugin, {}]] },
            attachTo: document.body,
        })
        mountedWrappers.push(disabledWrapper)

        await disabledTable.ai.submitAiFormatting('Highlight pending')
        await flushPromises()
        await disabledWrapper.find('[data-tabula-ai-formatting-save]').trigger('click')
        await flushPromises()
        await disabledWrapper.find('[data-tabula-ai-formatting-undo]').trigger('click')
        await flushPromises()

        expect(calls.filter((c) => c.url.endsWith('/ai/feedback'))).toHaveLength(0)
    })

    it('clears lastAppliedProposalId in onStepBackTurn and does not emit stale undone on subsequent undo', async () => {
        const transport = createMockTransport()
        const p1 = createQueryProposal({
            proposal_id: '01JXZ8N2K9Q4M7B6W3V5Y1R8F1',
            patch: { filters: { status: 'pending' } },
        })
        const p2 = createQueryProposal({
            proposal_id: '01JXZ8N2K9Q4M7B6W3V5Y1R8F2',
            patch: { sort: [{ column: 'total', direction: 'desc' }] },
        })
        const queue = [p1, p2]

        const { client, calls } = createStubHttpClient((req) => {
            if (req.url.endsWith('/ai/feedback')) {
                return { status: 204, headers: {}, data: null }
            }
            return { status: 200, headers: {}, data: queue.shift() }
        })

        const table = createScopedTable(createFeedbackPayload({ multiTurn: true }), {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        const wrapper = mount(TableAiAssistantBar, {
            props: { table, open: true },
            global: { plugins: [[TabulaPlugin, {}]] },
            attachTo: document.body,
        })
        mountedWrappers.push(wrapper)

        // Apply Turn 1
        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('Pending orders')
        await wrapper.find('form').trigger('submit')
        await flushPromises()
        await wrapper.find('[data-tabula-ai-apply]').trigger('click')
        await flushPromises()

        // Apply Turn 2
        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('Sort by total desc')
        await wrapper.find('form').trigger('submit')
        await flushPromises()
        await wrapper.find('[data-tabula-ai-apply]').trigger('click')
        await flushPromises()

        expect(table.ai.conversationHistory.value).toHaveLength(2)

        // Step back Turn 2 via thread UI
        await wrapper.find('[data-tabula-ai-thread-toggle]').trigger('click')
        await flushPromises()
        await wrapper.find('[data-tabula-ai-turn-undo="1"]').trigger('click')
        await flushPromises()

        expect(table.ai.conversationHistory.value).toHaveLength(1)
        expect(table.ai.queryStatus.value).toBe('applied')

        // Subsequent Undo of remaining Turn 1 must not emit stale undone for Turn 2
        await wrapper.find('[data-tabula-ai-undo]').trigger('click')
        await flushPromises()

        expect(table.ai.conversationHistory.value).toHaveLength(0)

        const feedbackBodies = calls
            .filter((c) => c.url.endsWith('/ai/feedback'))
            .map((c) => c.body)

        expect(feedbackBodies).toEqual([
            { proposal_id: p1.proposal_id, outcome: 'applied' },
            { proposal_id: p2.proposal_id, outcome: 'applied' },
        ])
    })

    it('does not leak lastAppliedProposalId on pure-prefill apply and preserves an earlier query undo ID', async () => {
        const transport = createMockTransport()
        const purePrefillOnly = createQueryProposal({
            proposal_id: '01JXZ8N2K9Q4M7B6W3V5Y1R8G1',
            patch: {},
            applied_chips: [],
            prefill: {
                kind: 'export',
                chips: [{ key: 'format', label: 'Format', value_label: 'CSV' }],
                export: { format: 'csv', scope: 'filtered' },
            },
        })
        const queryProposal = createQueryProposal({
            proposal_id: '01JXZ8N2K9Q4M7B6W3V5Y1R8G2',
            patch: { filters: { status: 'pending' } },
        })
        const purePrefillAfterQuery = createQueryProposal({
            proposal_id: '01JXZ8N2K9Q4M7B6W3V5Y1R8G3',
            patch: {},
            applied_chips: [],
            prefill: {
                kind: 'export',
                chips: [{ key: 'format', label: 'Format', value_label: 'CSV' }],
                export: { format: 'csv', scope: 'filtered' },
            },
        })
        const queue = [purePrefillOnly, queryProposal, purePrefillAfterQuery]

        const { client, calls } = createStubHttpClient((req) => {
            if (req.url.endsWith('/ai/feedback')) {
                return { status: 204, headers: {}, data: null }
            }
            return { status: 200, headers: {}, data: queue.shift() }
        })

        const table = createScopedTable(createFeedbackPayload(), {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        const wrapper = mount(TableAiAssistantBar, {
            props: { table, open: true },
            global: { plugins: [[TabulaPlugin, {}]] },
            attachTo: document.body,
        })
        mountedWrappers.push(wrapper)

        // 1. Pure prefill with no prior applied query -> emits applied, leaves lastAppliedProposalId null
        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('Export csv')
        await wrapper.find('form').trigger('submit')
        await flushPromises()
        await wrapper.find('[data-tabula-ai-apply-prefill="export"]').trigger('click')
        await flushPromises()

        expect(table.ai.queryStatus.value).toBe('idle')
        expect(table.ai.lastAppliedProposalId.value).toBeNull()

        // 2. Apply real query proposal -> sets lastAppliedProposalId
        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('Pending orders')
        await wrapper.find('form').trigger('submit')
        await flushPromises()
        await wrapper.find('[data-tabula-ai-apply]').trigger('click')
        await flushPromises()

        expect(table.ai.queryStatus.value).toBe('applied')
        expect(table.ai.lastAppliedProposalId.value).toBe(queryProposal.proposal_id)

        // 3. Pure prefill after an applied query -> emits applied for prefill, preserves query's undo ID
        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('Export csv again')
        await wrapper.find('form').trigger('submit')
        await flushPromises()
        await wrapper.find('[data-tabula-ai-apply-prefill="export"]').trigger('click')
        await flushPromises()

        expect(table.ai.queryStatus.value).toBe('applied')
        expect(table.ai.lastAppliedProposalId.value).toBe(queryProposal.proposal_id)

        // 4. Undo still attributes undone to the earlier query proposal, not the pure prefill
        await wrapper.find('[data-tabula-ai-undo]').trigger('click')
        await flushPromises()

        expect(table.ai.lastAppliedProposalId.value).toBeNull()

        const feedbackBodies = calls
            .filter((c) => c.url.endsWith('/ai/feedback'))
            .map((c) => c.body)

        expect(feedbackBodies).toEqual([
            { proposal_id: purePrefillOnly.proposal_id, outcome: 'applied' },
            { proposal_id: queryProposal.proposal_id, outcome: 'applied' },
            { proposal_id: purePrefillAfterQuery.proposal_id, outcome: 'applied' },
            { proposal_id: queryProposal.proposal_id, outcome: 'undone' },
        ])
    })

    it('clears lastAppliedProposalId on non-proposal applies and external undoLastAiQuery calls', async () => {
        const transport = createMockTransport()
        const p1 = createQueryProposal({
            proposal_id: '01JXZ8N2K9Q4M7B6W3V5Y1R8H1',
            patch: { filters: { status: 'pending' } },
        })
        const p2 = createQueryProposal({
            proposal_id: '01JXZ8N2K9Q4M7B6W3V5Y1R8H2',
            patch: { filters: { status: 'pending' } },
        })
        const p3 = createQueryProposal({
            proposal_id: '01JXZ8N2K9Q4M7B6W3V5Y1R8H3',
            patch: { sort: [{ column: 'total', direction: 'desc' }] },
        })
        const queue = [p1, p2, p3]

        const { client, calls } = createStubHttpClient((req) => {
            if (req.url.endsWith('/ai/feedback')) {
                return { status: 204, headers: {}, data: null }
            }
            return { status: 200, headers: {}, data: queue.shift() }
        })

        const table = createScopedTable(createFeedbackPayload({ multiTurn: true }), {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        const wrapper = mount(TableAiAssistantBar, {
            props: { table, open: true },
            global: { plugins: [[TabulaPlugin, {}]] },
            attachTo: document.body,
        })
        mountedWrappers.push(wrapper)

        // 1. Apply p1, then apply a non-proposal outlier card -> clears lastAppliedProposalId
        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('Pending orders')
        await wrapper.find('form').trigger('submit')
        await flushPromises()
        await wrapper.find('[data-tabula-ai-apply]').trigger('click')
        await flushPromises()

        expect(table.ai.lastAppliedProposalId.value).toBe(p1.proposal_id)

        table.ai.applyOutlierCard({
            id: 'outlier_1',
            category: 'numeric_outlier',
            severity: 'warning',
            title: 'High total spike',
            explanation: 'Outlier spike detected.',
            column_keys: ['total'],
            metric_badge: null,
            estimated_row_count: 1,
            estimated_row_count_is_exact: true,
            confidence: 0.9,
            patch: { search: 'outlier' },
            validated_state: table.queryState.value,
            applied_chips: [],
        })

        expect(table.ai.lastAppliedProposalId.value).toBeNull()

        // Undoing the outlier card must not send stale undone for p1
        await wrapper.find('[data-tabula-ai-undo]').trigger('click')
        await flushPromises()

        // Undo the underlying Turn 1 (p1) via external undoLastAiQuery or start fresh
        table.ai.resetConversation()
        expect(table.ai.lastAppliedProposalId.value).toBeNull()

        // 2. Apply p2 and p3 in multi-turn, then call external undoLastAiQuery() directly
        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('Pending orders')
        await wrapper.find('form').trigger('submit')
        await flushPromises()
        await wrapper.find('[data-tabula-ai-apply]').trigger('click')
        await flushPromises()

        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('Sort by total desc')
        await wrapper.find('form').trigger('submit')
        await flushPromises()
        await wrapper.find('[data-tabula-ai-apply]').trigger('click')
        await flushPromises()

        expect(table.ai.lastAppliedProposalId.value).toBe(p3.proposal_id)
        expect(table.ai.conversationHistory.value).toHaveLength(2)

        // External undo steps back p3 while queryStatus remains 'applied' (p2 still active)
        table.ai.undoLastAiQuery()
        expect(table.ai.queryStatus.value).toBe('applied')
        expect(table.ai.lastAppliedProposalId.value).toBeNull()

        // Subsequent UI undo of p2 must not emit stale undone for p3
        await wrapper.find('[data-tabula-ai-undo]').trigger('click')
        await flushPromises()

        // Diagnostic remediation non-proposal apply also clears lastAppliedProposalId
        table.ai.applyDiagnosticRemediation({
            id: 'diag_1',
            kind: 'query_patch',
            label: 'Clear search',
            primary: true,
            verified: true,
            query_patch: { search: '' },
            validated_state: table.queryState.value,
            selection_patch: null,
        })
        expect(table.ai.lastAppliedProposalId.value).toBeNull()

        const feedbackBodies = calls
            .filter((c) => c.url.endsWith('/ai/feedback'))
            .map((c) => c.body)

        expect(feedbackBodies).toEqual([
            { proposal_id: p1.proposal_id, outcome: 'applied' },
            { proposal_id: p2.proposal_id, outcome: 'applied' },
            { proposal_id: p3.proposal_id, outcome: 'applied' },
        ])
    })

    it('preserves lastSavedFormattingProposalId across banner unmount/remount on saved -> loading -> preview -> discard -> undo', async () => {
        const transport = createMockTransport()
        const p1 = createFormattingProposal({ proposal_id: '01JXZ8N2K9Q4M7B6W3V5Y1R8J1' })
        const p2 = createFormattingProposal({ proposal_id: '01JXZ8N2K9Q4M7B6W3V5Y1R8J2' })

        const pendingSecond: { resolve: ((res: TableHttpResponse) => void) | null } = {
            resolve: null,
        }
        let formattingCallCount = 0

        const { client, calls } = createStubHttpClient((req) => {
            if (req.url.endsWith('/ai/feedback')) {
                return { status: 204, headers: {}, data: null }
            }
            formattingCallCount += 1
            if (formattingCallCount === 1) {
                return { status: 200, headers: {}, data: p1 }
            }
            return new Promise<TableHttpResponse>((resolve) => {
                pendingSecond.resolve = resolve
            })
        })

        const table = createScopedTable(createFeedbackPayload({ formatting: true }), {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        // Mirror DataTableContent.vue v-if visibility so 'loading' unmounts the banner
        const HostBanner = defineComponent({
            setup() {
                return () => {
                    const status = table.ai.formattingStatus.value
                    const show = status === 'preview' || status === 'saving' || status === 'saved'
                    return show ? h(TableAiFormattingPreviewBanner, { table }) : null
                }
            },
        })

        const wrapper = mount(HostBanner, {
            global: { plugins: [[TabulaPlugin, {}]] },
            attachTo: document.body,
        })
        mountedWrappers.push(wrapper)

        // 1. Generate and save formatting proposal p1 -> status = 'saved'
        await table.ai.submitAiFormatting('Highlight pending')
        await flushPromises()
        await wrapper.find('[data-tabula-ai-formatting-save]').trigger('click')
        await flushPromises()

        expect(table.ai.formattingStatus.value).toBe('saved')
        expect(table.ai.lastSavedFormattingProposalId.value).toBe(p1.proposal_id)

        // 2. Submit second formatting prompt -> status = 'loading' -> banner unmounts!
        const secondPromptPromise = table.ai.submitAiFormatting('Highlight high value')
        await flushPromises()

        expect(table.ai.formattingStatus.value).toBe('loading')
        expect(wrapper.findComponent(TableAiFormattingPreviewBanner).exists()).toBe(false)
        expect(table.ai.lastSavedFormattingProposalId.value).toBe(p1.proposal_id)

        // 3. Resolve second prompt -> status = 'preview' -> banner remounts
        pendingSecond.resolve?.({ status: 200, headers: {}, data: p2 })
        await secondPromptPromise
        await flushPromises()

        expect(table.ai.formattingStatus.value).toBe('preview')
        expect(wrapper.findComponent(TableAiFormattingPreviewBanner).exists()).toBe(true)
        expect(table.ai.lastSavedFormattingProposalId.value).toBe(p1.proposal_id)

        // 4. Discard second proposal -> status returns to 'saved', lastSavedFormattingProposalId still p1
        await wrapper.find('[data-tabula-ai-formatting-discard]').trigger('click')
        await flushPromises()

        expect(table.ai.formattingStatus.value).toBe('saved')
        expect(table.ai.lastSavedFormattingProposalId.value).toBe(p1.proposal_id)

        // 5. Undo saved p1 -> emits 'undone' with p1.proposal_id and clears lastSavedFormattingProposalId
        await wrapper.find('[data-tabula-ai-formatting-undo]').trigger('click')
        await flushPromises()

        expect(table.ai.formattingStatus.value).toBe('idle')
        expect(table.ai.lastSavedFormattingProposalId.value).toBeNull()

        const feedbackBodies = calls
            .filter((c) => c.url.endsWith('/ai/feedback'))
            .map((c) => c.body)

        expect(feedbackBodies).toEqual([
            { proposal_id: p1.proposal_id, outcome: 'applied' },
            { proposal_id: p2.proposal_id, outcome: 'discarded' },
            { proposal_id: p1.proposal_id, outcome: 'undone' },
        ])
    })
})

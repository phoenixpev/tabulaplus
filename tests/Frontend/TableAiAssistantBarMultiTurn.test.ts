import { flushPromises, mount } from '@vue/test-utils'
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

function createMultiTurnTablePayload(
    overrides?: Parameters<typeof createTablePayload>[0],
) {
    return createTablePayload({
        ...overrides,
        schema: {
            name: 'orders_ai_thread',
            capabilities: {
                ai_query: true,
                ai_multi_turn: true,
                ...(overrides?.schema?.capabilities ?? {}),
            },
            ai: {
                query: true,
                summarize: false,
                import_assist: false,
                max_prompt_length: 200,
                merge_mode: 'merge',
                example_prompts: ['Pending USD orders'],
                allow_row_sample: false,
                multi_turn: true,
                max_turns: 3,
                ...(overrides?.schema?.ai ?? {}),
            },
            ...(overrides?.schema ?? {}),
        },
        columns: overrides?.columns ?? [
            createColumnSchema({ key: 'id', label: 'ID', sortable: true }),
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
        ],
        rows: overrides?.rows ?? [
            createTableRow({ _key: '1', cells: { id: 1, total: 5000 } }),
        ],
    })
}

function makeProposal(
    id: string,
    patch: AiQueryPatch,
    explanation: string,
): AiQueryProposalResponse {
    return {
        proposal_id: id,
        schema_hash: 'mock-schema-hash',
        patch,
        validated_state: createMultiTurnTablePayload().state,
        applied_chips: [{ type: 'filter', key: 'status', label: 'Status', value_label: 'Pending' }],
        explanation,
        confidence: 0.9,
        ambiguities: [],
        dropped_fields: [],
        cached: false,
    }
}

describe('TableAiAssistantBar multi-turn refinement UI', () => {
    beforeEach(() => {
        window.history.replaceState(null, '', '/')
    })

    afterEach(() => {
        document.body.innerHTML = ''
    })

    async function openBarAndSubmitAndApply(
        wrapper: ReturnType<typeof mount>,
        promptText: string,
    ): Promise<void> {
        await wrapper.find('[data-tabula-ai-prompt-input]').setValue(promptText)
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await flushPromises()
        await wrapper.find('[data-tabula-ai-apply]').trigger('click')
        await flushPromises()
    }

    it('hides refinement thread when multi-turn is disabled or turnCount is 0', async () => {
        const transport = createMockTransport()
        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: makeProposal('p1', { filters: { status: 'pending' } }, 'Pending only'),
        }))

        const disabledPayload = createMultiTurnTablePayload({
            schema: {
                capabilities: { ai_query: true, ai_multi_turn: false },
                ai: {
                    query: true,
                    summarize: false,
                    import_assist: false,
                    max_prompt_length: 200,
                    merge_mode: 'merge',
                    example_prompts: ['Pending USD orders'],
                    allow_row_sample: false,
                    multi_turn: false,
                    max_turns: 0,
                },
            },
        })

        const wrapper = mount(DataTable, {
            props: {
                initial: disabledPayload,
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

        expect(wrapper.find('[data-tabula-ai-thread]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-ai-example-prompt]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-ai-prompt-input]').attributes('placeholder')).toBe(
            'Ask a question to filter, sort, or group this table...',
        )

        await openBarAndSubmitAndApply(wrapper, 'Pending orders')
        expect(wrapper.find('[data-tabula-ai-thread]').exists()).toBe(false)
        wrapper.unmount()

        // Enabled multi-turn with 0 turns also hides thread until turn 1 is applied
        const enabledWrapper = mount(DataTable, {
            props: {
                initial: createMultiTurnTablePayload(),
                transport,
                options: { syncUrl: false, httpClient: client },
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await enabledWrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(enabledWrapper.find('[data-tabula-ai-thread]').exists()).toBe(false)
        expect(enabledWrapper.find('[data-tabula-ai-example-prompt]').exists()).toBe(true)
        enabledWrapper.unmount()
    })

    it('renders collapsible pill, expands turn list, supports step-back undo, reset conversation, cap notice, and ui.aiThread', async () => {
        const transport = createMockTransport()
        const proposals = [
            makeProposal('p1', { filters: { status: 'pending' } }, 'Filtered to pending orders.'),
            makeProposal('p2', { filters: { currency: 'USD' } }, 'Restricted currency to USD.'),
            makeProposal('p3', { sort: [{ column: 'total', direction: 'desc' }] }, 'Sorted by total descending.'),
        ]
        let idx = 0
        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: proposals[idx++]!,
        }))

        const wrapper = mount(DataTable, {
            props: {
                initial: createMultiTurnTablePayload(),
                transport,
                options: { syncUrl: false, httpClient: client },
                ui: { aiThread: 'custom-ai-thread-class' },
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        await openBarAndSubmitAndApply(wrapper, 'Show pending orders')
        await openBarAndSubmitAndApply(wrapper, 'Only USD currency')

        const thread = wrapper.find('[data-tabula-ai-thread]')
        expect(thread.exists()).toBe(true)
        expect(thread.classes()).toContain('custom-ai-thread-class')

        const toggle = wrapper.find('[data-tabula-ai-thread-toggle]')
        expect(toggle.exists()).toBe(true)
        expect(toggle.attributes('aria-expanded')).toBe('false')
        expect(toggle.text()).toContain('2 turns')
        const controlsId = toggle.attributes('aria-controls')
        expect(controlsId).toBeTruthy()

        const resetBtn = wrapper.find('[data-tabula-ai-reset-conversation]')
        expect(resetBtn.exists()).toBe(true)
        expect(resetBtn.text()).toContain('Reset conversation')

        const input = wrapper.find<HTMLInputElement>('[data-tabula-ai-prompt-input]')
        expect(input.attributes('placeholder')).toBe(
            'Refine results (e.g., exclude a category or change sorting)...',
        )
        expect(wrapper.find('[data-tabula-ai-example-prompt]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-ai-thread-list]').exists()).toBe(false)

        // Expand turn list
        await toggle.trigger('click')
        await flushPromises()
        expect(toggle.attributes('aria-expanded')).toBe('true')

        const list = wrapper.find('[data-tabula-ai-thread-list]')
        expect(list.exists()).toBe(true)
        expect(list.attributes('id')).toBe(controlsId)

        const turn0 = wrapper.find('[data-tabula-ai-thread-turn="0"]')
        const turn1 = wrapper.find('[data-tabula-ai-thread-turn="1"]')
        expect(turn0.text()).toContain('#1')
        expect(turn0.text()).toContain('Show pending orders')
        expect(turn0.text()).toContain('Filtered to pending orders.')
        expect(turn1.text()).toContain('#2')
        expect(turn1.text()).toContain('Only USD currency')
        expect(turn1.text()).toContain('Restricted currency to USD.')
        expect(wrapper.find('[data-tabula-ai-thread-limit-notice]').exists()).toBe(false)

        // Apply 3rd turn -> hits max_turns (3) and reveals limit notice
        await openBarAndSubmitAndApply(wrapper, 'Sort by total desc')
        expect(toggle.text()).toContain('3 turns')
        const limitNotice = wrapper.find('[data-tabula-ai-thread-limit-notice]')
        expect(limitNotice.exists()).toBe(true)
        expect(limitNotice.text()).toContain('Keeping the last 3 turns in context.')

        // Step back turn 2 (index 1) -> reverts Turn 2 & Turn 3, keeping Turn 1
        const undoTurn1Btn = wrapper.find('[data-tabula-ai-turn-undo="1"]')
        expect(undoTurn1Btn.attributes('aria-label')).toBe('Undo to before turn 2')
        await undoTurn1Btn.trigger('click')
        await flushPromises()

        expect(toggle.text()).toContain('1 turn')
        expect(wrapper.findAll('[data-tabula-ai-thread-turn]')).toHaveLength(1)
        expect(wrapper.find('[data-tabula-ai-thread-limit-notice]').exists()).toBe(false)
        expect(transport.getCalls.at(-1)?.state.filters).toEqual({ status: 'pending' })
        expect(transport.getCalls.at(-1)?.state.sort).toEqual([])
        expect(wrapper.find('[data-tabula-ai-assistant-bar] [aria-live="polite"]').text()).toBe(
            'Reverted AI refinement turn.',
        )

        // Closing and reopening bar preserves conversationHistory and collapse toggle works
        await wrapper.find('[data-tabula-ai-close]').trigger('click')
        await flushPromises()
        await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-thread]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-ai-thread-toggle]').text()).toContain('1 turn')
        await wrapper.find('[data-tabula-ai-thread-toggle]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-thread-toggle]').attributes('aria-expanded')).toBe('false')
        expect(wrapper.find('[data-tabula-ai-thread-list]').exists()).toBe(false)
        await wrapper.find('[data-tabula-ai-thread-toggle]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-thread-list]').exists()).toBe(true)

        // Reset conversation clears thread, preserves active filters, re-shows examples, announces & focuses input
        await wrapper.find('[data-tabula-ai-reset-conversation]').trigger('click')
        await flushPromises()

        const reopenedInput = wrapper.find<HTMLInputElement>('[data-tabula-ai-prompt-input]')
        expect(wrapper.find('[data-tabula-ai-thread]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-ai-example-prompt]').exists()).toBe(true)
        expect(reopenedInput.attributes('placeholder')).toBe(
            'Ask a question to filter, sort, or group this table...',
        )
        expect(document.activeElement).toBe(reopenedInput.element)
        expect(wrapper.find('[data-tabula-ai-assistant-bar] [aria-live="polite"]').text()).toBe(
            'Started a new AI conversation.',
        )

        // Subsequent query sends zero history after reset
        idx = 0
        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('Fresh query')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await flushPromises()
        const postResetBody = calls.at(-1)?.body as AiQueryRequestPayload
        expect('history' in postResetBody).toBe(false)

        wrapper.unmount()
    })

    it('escapes XSS payloads in thread turn prompts and explanations without v-html', async () => {
        const transport = createMockTransport()
        const xssPrompt = '<img src=x onerror=alert(1)>'
        const xssExplanation = '<script>window.__threadXss=1</script>Applied safe filter'
        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: makeProposal('p_xss', { filters: { status: 'pending' } }, xssExplanation),
        }))

        const wrapper = mount(DataTable, {
            props: {
                initial: createMultiTurnTablePayload(),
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

        await openBarAndSubmitAndApply(wrapper, xssPrompt)
        await wrapper.find('[data-tabula-ai-thread-toggle]').trigger('click')
        await flushPromises()

        const list = wrapper.find('[data-tabula-ai-thread-list]')
        expect(list.exists()).toBe(true)
        expect(list.text()).toContain(xssPrompt)
        expect(list.text()).toContain(xssExplanation)
        expect(list.findAll('img')).toHaveLength(0)
        expect(list.findAll('script')).toHaveLength(0)

        // Stepping back to turn 0 hides thread and resets expansion
        await wrapper.find('[data-tabula-ai-turn-undo="0"]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-thread]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-ai-assistant-bar] [aria-live="polite"]').text()).toBe(
            'Reverted AI refinement turn.',
        )

        wrapper.unmount()
    })
})

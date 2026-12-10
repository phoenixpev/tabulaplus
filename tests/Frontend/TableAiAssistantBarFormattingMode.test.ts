import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, nextTick, type EffectScope } from 'vue'
import DataTableContent from '../../resources/js/components/DataTableContent.vue'
import TableAiAssistantBar from '../../resources/js/components/TableAiAssistantBar.vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import {
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import type { TableHttpClient, TableHttpRequest, TableHttpResponse } from '../../resources/js/types/transport'
import type {
    AiFormattingProposalResponse,
    AiQueryProposalResponse,
    AiRoutedProposalResponse,
    AiWhatIfSimulationResponse,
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

function createBarPayload(overrides?: Parameters<typeof createTablePayload>[0]) {
    const {
        capabilities: capOverrides,
        conditional_formatting: cfOverrides,
        ai: aiOverrides,
        ...restSchema
    } = overrides?.schema ?? {}

    return createTablePayload({
        ...overrides,
        schema: {
            name: 'orders',
            preference_driver: 'database',
            ...restSchema,
            capabilities: {
                conditional_formatting: true,
                ai_query: true,
                ai_conditional_formatting: true,
                ai_actions: true,
                ai_intent_routing: true,
                ...(capOverrides ?? {}),
            },
            conditional_formatting:
                cfOverrides === null
                    ? null
                    : {
                          can_manage: true,
                          max_rules: 20,
                          max_condition_depth: 2,
                          max_predicates_per_rule: 10,
                          precedence: 'php_wins',
                          merge_strategy: 'first_match',
                          allow_row_scope: true,
                          allow_cell_scope: true,
                          allow_column_comparison: true,
                          allow_curated_palette: true,
                          allow_export_styling: false,
                          fields: [
                              {
                                  key: 'status',
                                  label: 'Status',
                                  type: 'enum',
                                  operators: ['equals'],
                                  column_compare_operators: ['equals'],
                              },
                          ],
                          ...(cfOverrides ?? {}),
                      },
            ai:
                aiOverrides === null
                    ? null
                    : {
                          query: true,
                          summarize: false,
                          import_assist: false,
                          conditional_formatting: true,
                          actions: true,
                          intent_routing: true,
                          intent_routing_max_capabilities: 2,
                          two_stage_schemas: true,
                          max_prompt_length: 300,
                          merge_mode: 'merge',
                          formatting_merge_mode: 'merge',
                          example_prompts: ['Show pending orders'],
                          formatting_example_prompts: ['Highlight pending orders in amber'],
                          allow_row_sample: false,
                          ...(aiOverrides ?? {}),
                      },
        },
        columns: overrides?.columns ?? [
            createColumnSchema({ key: 'id', label: 'ID' }),
            createColumnSchema({ key: 'status', label: 'Status' }),
        ],
        rows: overrides?.rows ?? [
            createTableRow({ _key: '1', cells: { id: 1, status: 'pending' } }),
        ],
        endpoints: {
            action: '/tabula/orders/action',
            ai_query: '/tabula/orders/ai/query',
            ai_conditional_formatting: '/tabula/orders/ai/conditional-formatting',
            ai_action_propose: '/tabula/orders/ai/action/propose',
            ai_action_items: '/tabula/orders/ai/action/items',
            ai_route: '/tabula/orders/ai/route',
            ...(overrides?.endpoints ?? {}),
        },
    })
}

describe('FEAT-44: TableAiAssistantBar Formatting Mode & Routed Chip', () => {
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

    it('renders formatting tab only when canFormatRules is true and supports roving keyboard tab navigation', async () => {
        const transport = createMockTransport()
        const { client } = createStubHttpClient(() => ({ status: 200, headers: {}, data: {} }))

        const withoutFmtTable = createScopedTable(
            createBarPayload({
                schema: {
                    capabilities: { ai_conditional_formatting: false },
                    ai: { conditional_formatting: false },
                },
            }),
            { transport, httpClient: client, syncUrl: false },
        )
        const noFmtBar = mount(TableAiAssistantBar, {
            props: { table: withoutFmtTable, open: true },
        })
        expect(noFmtBar.find('[data-tabula-ai-mode-option="formatting"]').exists()).toBe(false)
        expect(noFmtBar.find('[data-tabula-ai-mode-option="query"]').exists()).toBe(true)
        expect(noFmtBar.find('[data-tabula-ai-mode-option="action"]').exists()).toBe(true)
        noFmtBar.unmount()

        const withFmtTable = createScopedTable(createBarPayload(), {
            transport,
            httpClient: client,
            syncUrl: false,
        })
        const fmtBar = mount(TableAiAssistantBar, {
            props: { table: withFmtTable, open: true },
            attachTo: document.body,
        })
        await flushPromises()

        const tabs = fmtBar.findAll('[role="tab"]')
        expect(tabs.map((el) => el.attributes('data-tabula-ai-mode-option'))).toEqual([
            'query',
            'formatting',
            'action',
        ])

        const queryTab = tabs[0]!
        const formattingTab = tabs[1]!
        const actionTab = tabs[2]!
        expect(queryTab.attributes('aria-selected')).toBe('true')
        expect(formattingTab.attributes('aria-selected')).toBe('false')
        expect(formattingTab.attributes('aria-controls')).toBe(
            fmtBar.find('[role="tabpanel"]').attributes('id'),
        )

        // ArrowRight moves query -> formatting -> action
        await queryTab.trigger('keydown', { key: 'ArrowRight' })
        await nextTick()
        expect(formattingTab.attributes('aria-selected')).toBe('true')
        expect(document.activeElement).toBe(formattingTab.element)

        await formattingTab.trigger('keydown', { key: 'ArrowRight' })
        await nextTick()
        expect(actionTab.attributes('aria-selected')).toBe('true')
        expect(document.activeElement).toBe(actionTab.element)

        await actionTab.trigger('keydown', { key: 'ArrowLeft' })
        await nextTick()
        expect(formattingTab.attributes('aria-selected')).toBe('true')

        // Formatting-mode example strip shows formatting_example_prompts
        expect(fmtBar.find('[data-tabula-ai-example-prompt]').text()).toBe(
            'Highlight pending orders in amber',
        )
        fmtBar.unmount()
    })

    it('submits formatting mode directly to ai_conditional_formatting without touching ai_query or ai_route', async () => {
        const transport = createMockTransport()
        const formattingProposal: AiFormattingProposalResponse = {
            proposal_id: 'fmt_mode_1',
            schema_hash: 'h',
            merge_mode: 'merge',
            proposed_rules: [],
            explanation: 'Created formatting rules.',
            confidence: 0.9,
            ambiguities: [],
            dropped_rules: [],
            cached: false,
        }
        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: formattingProposal,
        }))

        const table = createScopedTable(createBarPayload(), {
            transport,
            httpClient: client,
            syncUrl: false,
        })
        const wrapper = mount(TableAiAssistantBar, {
            props: { table, open: true },
        })
        await flushPromises()

        await wrapper.find('[data-tabula-ai-mode-option="formatting"]').trigger('click')
        await nextTick()

        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('Highlight pending in amber')
        await wrapper.find('form').trigger('submit')
        await flushPromises()

        expect(calls).toHaveLength(1)
        expect(calls[0]?.url).toBe('/tabula/orders/ai/conditional-formatting')
        expect(calls[0]?.body).toMatchObject({
            prompt: 'Highlight pending in amber',
            merge_mode: 'merge',
        })
        expect(wrapper.find('[data-tabula-ai-route-chip]').exists()).toBe(false)
        wrapper.unmount()
    })

    it('routes query-mode submits via ai_route when canRouteIntents is true, and falls back to ai_query when false', async () => {
        const transport = createMockTransport()
        const queryProposal: AiQueryProposalResponse = {
            proposal_id: 'q_1',
            schema_hash: 'h',
            patch: { search: 'pending' },
            validated_state: createBarPayload().state,
            applied_chips: [
                { type: 'search', key: 'search', label: 'Search', value_label: 'pending' },
            ],
            explanation: 'Filtered by search.',
            confidence: 0.9,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }
        const routedResp: AiRoutedProposalResponse = {
            route: {
                route_id: 'rt_1',
                capabilities: ['conditional_formatting'],
                alternatives: ['query'],
                excluded: [],
                primary: 'conditional_formatting',
                confidence: 0.94,
                reason: 'Visual highlight requested',
                routed_by: 'driver',
                dispatch: 'server',
                degraded: null,
                schema_hash: 'h',
                cached: false,
            },
            dispatch: 'server',
            proposals: {
                conditional_formatting: {
                    proposal_id: 'fmt_routed_1',
                    schema_hash: 'h',
                    merge_mode: 'merge',
                    proposed_rules: [],
                    explanation: 'Highlighted pending orders.',
                    confidence: 0.94,
                    ambiguities: [],
                    dropped_rules: [],
                    cached: false,
                },
            },
            partial_failures: [
                {
                    capability: 'query',
                    status: 422,
                    code: 'ai_proposal_empty',
                    message: 'No query changes matched.',
                },
            ],
        }

        const { client, calls } = createStubHttpClient((req) => {
            if (req.url === '/tabula/orders/ai/route') {
                return { status: 200, headers: {}, data: routedResp }
            }
            return { status: 200, headers: {}, data: queryProposal }
        })

        // 1. With routing enabled -> calls ai_route, renders route chip & partial failure line
        const routedTable = createScopedTable(createBarPayload(), {
            transport,
            httpClient: client,
            syncUrl: false,
        })
        const routedBar = mount(TableAiAssistantBar, {
            props: { table: routedTable, open: true },
        })
        await flushPromises()

        expect(routedBar.find('[data-tabula-ai-route-chip]').exists()).toBe(false)
        expect(routedBar.find('[data-tabula-ai-route-partial-failures]').exists()).toBe(false)

        await routedBar
            .find('[data-tabula-ai-prompt-input]')
            .setValue('Highlight pending orders in amber')
        await routedBar.find('form').trigger('submit')
        await flushPromises()

        expect(calls).toHaveLength(1)
        expect(calls[0]?.url).toBe('/tabula/orders/ai/route')

        const chip = routedBar.find('[data-tabula-ai-route-chip]')
        expect(chip.exists()).toBe(true)
        expect(chip.attributes('role')).toBe('status')
        expect(chip.attributes('aria-live')).toBe('polite')
        expect(chip.attributes('aria-atomic')).toBe('true')
        expect(chip.text()).toBe(
            'Routed to Conditional formatting. 1 alternative capability available',
        )

        const partialNotice = routedBar.find('[data-tabula-ai-route-partial-failures]')
        expect(partialNotice.exists()).toBe(true)
        expect(partialNotice.attributes('role')).toBe('status')
        expect(partialNotice.attributes('aria-atomic')).toBe('true')
        expect(partialNotice.text()).toContain('Some results are unavailable')
        expect(partialNotice.text()).toContain('Query')

        const liveRegion = routedBar.find('p.sr-only[aria-live="polite"]')
        expect(liveRegion.text()).toContain('Routed to Conditional formatting')
        expect(liveRegion.text()).toContain('Some results are unavailable')

        const tablist = routedBar.find('[role="tablist"]')
        expect(tablist.classes()).toContain('max-w-full')
        expect(tablist.classes()).toContain('flex-wrap')

        // Switching to action or formatting tab hides the query/diagnose-mode route chip & partial-failure banner
        await routedBar.find('[data-tabula-ai-mode-option="action"]').trigger('click')
        await nextTick()
        expect(routedBar.find('[data-tabula-ai-route-chip]').exists()).toBe(false)
        expect(routedBar.find('[data-tabula-ai-route-partial-failures]').exists()).toBe(false)

        await routedBar.find('[data-tabula-ai-mode-option="formatting"]').trigger('click')
        await nextTick()
        expect(routedBar.find('[data-tabula-ai-route-chip]').exists()).toBe(false)
        expect(routedBar.find('[data-tabula-ai-route-partial-failures]').exists()).toBe(false)
        routedBar.unmount()

        // 2. With routing disabled -> calls ai_query directly
        calls.length = 0
        const legacyTable = createScopedTable(
            createBarPayload({
                schema: {
                    capabilities: { ai_intent_routing: false },
                    ai: { intent_routing: false },
                },
                endpoints: { ai_route: null },
            }),
            { transport, httpClient: client, syncUrl: false },
        )
        const legacyBar = mount(TableAiAssistantBar, {
            props: { table: legacyTable, open: true },
        })
        await flushPromises()

        await legacyBar.find('[data-tabula-ai-prompt-input]').setValue('Show pending')
        await legacyBar.find('form').trigger('submit')
        await flushPromises()

        expect(calls).toHaveLength(1)
        expect(calls[0]?.url).toBe('/tabula/orders/ai/query')
        expect(legacyBar.find('[data-tabula-ai-route-chip]').exists()).toBe(false)
        legacyBar.unmount()
    })

    it('pluralizes alternatives, formats partial failures via Intl.ListFormat, uses tablist when formula+formatting coexist, and opens what-if drawer from routed results', async () => {
        const transport = createMockTransport()
        const whatIfResp: AiWhatIfSimulationResponse = {
            simulation_id: 'wi_routed_1',
            read_only: true,
            target_column: 'id',
            target_column_label: 'ID',
            target_kind: 'number',
            target_format: {
                in_cents: false,
                decimals: 0,
                prefix: null,
                suffix: null,
                unit: null,
                locale: 'en',
            },
            spec: {
                target_column: 'id',
                operation: 'discount_percent',
                value: 10,
                scope_application: 'active_view',
                scope_patch: {},
                scope_chips: [],
                group_by: null,
                available_dimensions: [],
            },
            multi_currency: false,
            combined_total_omitted_reason: null,
            summary: null,
            currencies: [],
            group_by: null,
            truncated: false,
            evaluated_rows: 1,
            truncation_cap: null,
            execution_mode: 'sql',
            scenario_label: '10% discount',
            explanation: 'Simulated 10% discount.',
            confidence: 0.93,
            ambiguities: [],
            dropped_fields: [],
            handoffs: {
                filter_view: { available: false },
                batch_edit: { available: false, prompt: null },
                bulk_action: { available: false, prompt: null },
            },
            cached: false,
            computed_at: '2026-12-10T00:00:00Z',
        }

        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: {
                route: {
                    route_id: 'rt_wi',
                    capabilities: ['what_if'],
                    alternatives: ['query', 'summarize'],
                    excluded: [],
                    primary: 'what_if',
                    confidence: 0.93,
                    reason: 'What-if scenario requested',
                    routed_by: 'driver',
                    dispatch: 'server',
                    degraded: null,
                    schema_hash: 'h',
                    cached: false,
                },
                dispatch: 'server',
                proposals: { what_if: whatIfResp },
                partial_failures: [
                    { capability: 'query', status: 422, code: 'ai_proposal_empty', message: 'No query' },
                    { capability: 'summarize', status: 503, code: 'unavailable', message: 'Down' },
                ],
            } satisfies AiRoutedProposalResponse,
        }))

        // 1. Formula + Formatting without action/batch/quick-create/diagnose uses role="tablist" (not group)
        const formulaFmtTable = createScopedTable(
            createBarPayload({
                schema: {
                    capabilities: {
                        ai_actions: false,
                        ai_formula_columns: true,
                    },
                    ai: {
                        actions: false,
                        formula_columns: true,
                    },
                },
                endpoints: {
                    ai_formula: '/tabula/orders/ai/formula',
                },
            }),
            { transport, httpClient: client, syncUrl: false },
        )
        const formulaFmtBar = mount(TableAiAssistantBar, {
            props: { table: formulaFmtTable, open: true },
        })
        await flushPromises()
        expect(formulaFmtBar.find('[role="tablist"]').exists()).toBe(true)
        expect(formulaFmtBar.find('[role="group"][aria-label="AI mode"]').exists()).toBe(false)
        formulaFmtBar.unmount()

        // 2. DataTableContent opens TableAiWhatIfDrawer when routed what_if produces whatIfResult
        const dtPayload = createBarPayload({
            schema: {
                capabilities: {
                    ai_what_if_simulation: true,
                },
                ai: {
                    what_if_simulation: true,
                },
            },
            endpoints: {
                ai_what_if: '/tabula/orders/ai/what-if',
            },
        })
        const dtWrapper = mount(DataTableContent, {
            props: {
                initial: dtPayload,
                transport,
                options: { syncUrl: false, httpClient: client },
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await dtWrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        await dtWrapper.find('[data-tabula-ai-prompt-input]').setValue('What if 10% discount?')
        await dtWrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await vi.dynamicImportSettled()
        await flushPromises()

        const chip = dtWrapper.find('[data-tabula-ai-route-chip]')
        expect(chip.text()).toBe(
            'Routed to What-if simulation. 2 alternative capabilities available',
        )
        const partialNotice = dtWrapper.find('[data-tabula-ai-route-partial-failures]')
        expect(partialNotice.text()).toContain('Some results are unavailable:')
        expect(partialNotice.text()).toContain('Query')
        expect(partialNotice.text()).toContain('Summary')

        expect(dtWrapper.find('[data-tabula-ai-what-if-drawer]').exists()).toBe(true)
        dtWrapper.unmount()

        // 3. openAiAssistantBar default fallback resolves to 'formatting' when only formatting is enabled
        const fmtOnlyPayload = createBarPayload({
            schema: {
                capabilities: {
                    ai_query: false,
                    ai_actions: false,
                    ai_intent_routing: false,
                    ai_conditional_formatting: true,
                },
                ai: {
                    query: false,
                    actions: false,
                    intent_routing: false,
                    conditional_formatting: true,
                },
            },
            endpoints: {
                ai_query: null,
                ai_route: null,
            },
        })
        const fmtOnlyWrapper = mount(DataTableContent, {
            props: {
                initial: fmtOnlyPayload,
                transport,
                options: { syncUrl: false, httpClient: client },
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        // Formatting-only fallback sets assistantMode to 'formatting' when opened via toolbar
        const toolbar = fmtOnlyWrapper.findComponent({ name: 'TableToolbar' })
        toolbar.vm.$emit('open-ai-query')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(fmtOnlyWrapper.find('[data-tabula-ai-assistant-bar]').exists()).toBe(true)
        expect(fmtOnlyWrapper.find('[data-tabula-ai-submit]').text()).toBe('Generate Rules')
        fmtOnlyWrapper.unmount()
    })

    it('allows tables with canRouteIntents and no ai_query to open the assistant bar and submit to ai_route', async () => {
        const transport = createMockTransport()
        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: {
                route: {
                    route_id: 'rt_no_query',
                    capabilities: ['conditional_formatting'],
                    alternatives: [],
                    excluded: [],
                    primary: 'conditional_formatting',
                    confidence: 0.92,
                    reason: 'Highlight requested',
                    routed_by: 'driver',
                    dispatch: 'server',
                    degraded: null,
                    schema_hash: 'h',
                    cached: false,
                },
                dispatch: 'server',
                proposals: {
                    conditional_formatting: {
                        proposal_id: 'fmt_no_query',
                        schema_hash: 'h',
                        merge_mode: 'merge',
                        proposed_rules: [],
                        explanation: 'Highlighted pending orders.',
                        confidence: 0.92,
                        ambiguities: [],
                        dropped_rules: [],
                        cached: false,
                    },
                },
                partial_failures: [],
            } satisfies AiRoutedProposalResponse,
        }))

        const routeOnlyPayload = createBarPayload({
            schema: {
                capabilities: {
                    ai_query: false,
                    ai_actions: false,
                    ai_conditional_formatting: true,
                    ai_intent_routing: true,
                },
                ai: {
                    query: false,
                    actions: false,
                    conditional_formatting: true,
                    intent_routing: true,
                },
            },
            endpoints: {
                ai_query: null,
                ai_action_propose: null,
                ai_route: '/tabula/orders/ai/route',
            },
        })

        const wrapper = mount(DataTableContent, {
            props: {
                initial: routeOnlyPayload,
                transport,
                options: { syncUrl: false, httpClient: client },
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        const trigger = wrapper.find('[data-tabula-ai-query-trigger]')
        expect(trigger.exists()).toBe(true)
        await trigger.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find('[data-tabula-ai-assistant-bar]').exists()).toBe(true)
        const promptInput = wrapper.find('[data-tabula-ai-prompt-input]')
        expect(promptInput.exists()).toBe(true)
        expect(wrapper.find('[data-tabula-ai-submit]').exists()).toBe(true)

        await promptInput.setValue('Highlight pending orders')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await flushPromises()

        expect(calls).toHaveLength(1)
        expect(calls[0]?.url).toBe('/tabula/orders/ai/route')
        expect(wrapper.find('[data-tabula-ai-route-chip]').text()).toContain(
            'Routed to Conditional formatting',
        )
        wrapper.unmount()
    })
})

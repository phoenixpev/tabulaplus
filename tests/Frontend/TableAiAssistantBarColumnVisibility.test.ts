import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import DataTable from '../../resources/js/components/DataTable.vue'
import {
    createColumnSchema,
    createFilterSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import type { TableHttpClient, TableHttpRequest, TableHttpResponse } from '../../resources/js/types/transport'
import type { AiQueryProposalResponse } from '../../resources/js/types/wire'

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

function createBarColumnVisibilityPayload(overrides?: Parameters<typeof createTablePayload>[0]) {
    const {
        capabilities: capOverrides,
        ai: aiOverrides,
        ...restSchemaOverrides
    } = overrides?.schema ?? {}

    return createTablePayload({
        ...overrides,
        schema: {
            name: 'orders_ai_cols',
            column_sets: [
                {
                    key: 'finance',
                    label: 'Finance',
                    columns: ['order_number', 'currency', 'total'],
                },
            ],
            ...restSchemaOverrides,
            capabilities: {
                column_visibility: true,
                column_ordering: true,
                ai_query: true,
                ai_column_visibility: true,
                ...(capOverrides ?? {}),
            },
            ai:
                aiOverrides === null
                    ? null
                    : {
                          query: true,
                          summarize: false,
                          import_assist: false,
                          column_visibility: true,
                          max_prompt_length: 200,
                          merge_mode: 'merge',
                          example_prompts: [],
                          allow_row_sample: false,
                          ...(aiOverrides ?? {}),
                      },
        },
        columns: overrides?.columns ?? [
            createColumnSchema({
                key: 'order_number',
                label: 'Order Number',
                toggleable: false,
                hidden_by_default: false,
            }),
            createColumnSchema({
                key: 'customer',
                label: 'Customer',
                toggleable: true,
                hidden_by_default: false,
            }),
            createColumnSchema({
                key: 'notes',
                label: 'Notes',
                toggleable: true,
                hidden_by_default: false,
            }),
            createColumnSchema({
                key: 'currency',
                label: 'Currency',
                toggleable: true,
                hidden_by_default: true,
            }),
            createColumnSchema({
                key: 'total',
                label: 'Total',
                toggleable: true,
                hidden_by_default: false,
            }),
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
        ],
        rows: overrides?.rows ?? [
            createTableRow({
                _key: '1',
                cells: {
                    order_number: 'ORD-101',
                    customer: 'Acme Corp',
                    notes: 'Leave at reception',
                    currency: 'USD',
                    total: 12000,
                },
            }),
        ],
    })
}

describe('TableAiAssistantBar column visibility UX (FEAT-12)', () => {
    beforeEach(() => {
        window.history.replaceState(null, '', '/')
    })

    it('uses column-aware prompt placeholder only when canColumnVisibility is enabled', async () => {
        const transport = createMockTransport()

        const disabledPayload = createBarColumnVisibilityPayload({
            schema: {
                capabilities: { ai_column_visibility: false },
                ai: { column_visibility: false },
            },
        })
        const disabledWrap = mount(DataTable, {
            props: { initial: disabledPayload, transport, options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()
        await disabledWrap.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(
            disabledWrap.find('[data-tabula-ai-prompt-input]').attributes('placeholder'),
        ).toBe('Ask a question to filter, sort, or group this table...')
        disabledWrap.unmount()

        const enabledPayload = createBarColumnVisibilityPayload()
        const enabledWrap = mount(DataTable, {
            props: { initial: enabledPayload, transport, options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()
        await enabledWrap.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(
            enabledWrap.find('[data-tabula-ai-prompt-input]').attributes('placeholder'),
        ).toBe('Ask AI to filter, sort, group, or show/hide columns...')
        enabledWrap.unmount()
    })

    it('renders UI chips with icons, data-tabula-ai-chip-kind, toggle exclusion, disabled Apply, pure-UI Apply/Undo, and dropped warnings', async () => {
        const transport = createMockTransport()
        const proposal: AiQueryProposalResponse = {
            proposal_id: '01HQ_UI_CHIPS_1',
            schema_hash: 'mock-schema-hash',
            patch: {},
            ui_patch: {
                show_columns: ['currency'],
                hide_columns: ['notes'],
            },
            validated_state: createBarColumnVisibilityPayload().state,
            applied_chips: [
                { type: 'show_column', key: 'currency', label: 'Show', value_label: 'Currency' },
                { type: 'hide_column', key: 'notes', label: 'Hide', value_label: 'Notes' },
            ],
            explanation: 'Showing Currency and hiding Notes.',
            confidence: 0.96,
            ambiguities: ['At least one column must remain visible.'],
            dropped_fields: ['ui_patch.hide_columns.order_number'],
            cached: false,
        }

        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: proposal,
        }))

        const payload = createBarColumnVisibilityPayload()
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

        expect(wrapper.findAll('th').map((th) => th.text().trim())).toEqual([
            'Order Number',
            'Customer',
            'Notes',
            'Total',
        ])

        await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('Hide Notes and show Currency')
        await wrapper.find('form').trigger('submit')
        await flushPromises()

        const showChip = wrapper.find('[data-tabula-ai-proposal-chip="show_column:currency"]')
        const hideChip = wrapper.find('[data-tabula-ai-proposal-chip="hide_column:notes"]')

        expect(showChip.exists()).toBe(true)
        expect(showChip.text()).toContain('Show:Currency')
        expect(showChip.attributes('data-tabula-ai-chip-kind')).toBe('ui')
        expect(showChip.attributes('aria-pressed')).toBe('true')
        expect(showChip.find('svg').exists()).toBe(true)
        expect(showChip.classes()).toContain('border-tabula-accent/70')
        expect(showChip.classes()).toContain('bg-tabula-surface-subtle')

        expect(hideChip.exists()).toBe(true)
        expect(hideChip.text()).toContain('Hide:Notes')
        expect(hideChip.attributes('data-tabula-ai-chip-kind')).toBe('ui')
        expect(hideChip.attributes('aria-pressed')).toBe('true')
        expect(hideChip.find('svg').exists()).toBe(true)

        const warning = wrapper.find('[data-tabula-ai-dropped-warning]')
        expect(warning.exists()).toBe(true)
        expect(warning.text()).toContain('ui_patch.hide_columns.order_number')
        expect(warning.text()).toContain('At least one column must remain visible.')

        const liveRegion = wrapper.find('[data-tabula-ai-assistant-bar] [aria-live="polite"]')
        expect(liveRegion.text()).toBe('Showing Currency and hiding Notes.')

        const applyBtn = wrapper.find<HTMLButtonElement>('[data-tabula-ai-apply]')
        expect(applyBtn.element.disabled).toBe(false)

        // Exclude both UI chips -> Apply becomes disabled
        await showChip.trigger('click')
        await hideChip.trigger('click')
        expect(showChip.attributes('aria-pressed')).toBe('false')
        expect(hideChip.attributes('aria-pressed')).toBe('false')
        expect(hideChip.classes()).toContain('line-through')
        expect(applyBtn.element.disabled).toBe(true)

        // Re-enable both chips -> Apply re-enabled and updates visible columns with 0 GET calls
        await showChip.trigger('click')
        await hideChip.trigger('click')
        expect(applyBtn.element.disabled).toBe(false)

        await applyBtn.trigger('click')
        await flushPromises()

        expect(liveRegion.text()).toBe('Applied from AI query')
        expect(wrapper.find('[data-tabula-ai-applied-banner]').exists()).toBe(true)
        expect(wrapper.findAll('th').map((th) => th.text().trim())).toEqual([
            'Order Number',
            'Customer',
            'Currency',
            'Total',
        ])
        expect(transport.getCalls).toHaveLength(0)

        // Undo restores original columns with 0 GET calls
        await wrapper.find('[data-tabula-ai-undo]').trigger('click')
        await flushPromises()

        expect(wrapper.find('[data-tabula-ai-applied-banner]').exists()).toBe(false)
        expect(wrapper.findAll('th').map((th) => th.text().trim())).toEqual([
            'Order Number',
            'Customer',
            'Notes',
            'Total',
        ])
        expect(transport.getCalls).toHaveLength(0)

        wrapper.unmount()
    })

    it('renders Column Set, Visible Columns, and Query chips together, reorders on Apply, and escapes XSS payloads', async () => {
        const transport = createMockTransport()
        const xssString = '<img src=x onerror=alert(1)><script>window.__xss=1</script>'
        let currentProposal: AiQueryProposalResponse = {
            proposal_id: '01HQ_UI_CHIPS_2',
            schema_hash: 'mock-schema-hash',
            patch: { filters: { status: 'unpaid' } },
            ui_patch: { column_set: 'finance' },
            validated_state: {
                ...createBarColumnVisibilityPayload().state,
                filters: { status: 'unpaid' },
            },
            applied_chips: [
                { type: 'filter', key: 'status', label: 'Status', value_label: 'Unpaid' },
                { type: 'column_set', key: 'finance', label: 'Column Set', value_label: 'Finance' },
                {
                    type: 'visible_columns',
                    key: 'visible_columns',
                    label: 'Visible Columns',
                    value_label: 'Order Number, Currency, Total',
                },
            ],
            explanation: 'Filtered unpaid orders and switched to Finance columns.',
            confidence: 0.93,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }

        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: currentProposal,
        }))

        const payload = createBarColumnVisibilityPayload()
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

        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('Unpaid orders in Finance columns')
        await wrapper.find('form').trigger('submit')
        await flushPromises()

        const queryChip = wrapper.find('[data-tabula-ai-proposal-chip="filter:status"]')
        const colSetChip = wrapper.find('[data-tabula-ai-proposal-chip="column_set:finance"]')
        const visColsChip = wrapper.find('[data-tabula-ai-proposal-chip="visible_columns:visible_columns"]')

        expect(queryChip.attributes('data-tabula-ai-chip-kind')).toBe('query')
        expect(queryChip.find('svg').exists()).toBe(false)
        expect(queryChip.classes()).toContain('bg-tabula-accent/10')

        expect(colSetChip.attributes('data-tabula-ai-chip-kind')).toBe('ui')
        expect(colSetChip.text()).toContain('Column Set:Finance')
        expect(colSetChip.find('svg').exists()).toBe(true)

        expect(visColsChip.attributes('data-tabula-ai-chip-kind')).toBe('ui')
        expect(visColsChip.find('svg').exists()).toBe(true)

        await wrapper.find('[data-tabula-ai-apply]').trigger('click')
        await flushPromises()

        expect(wrapper.findAll('th').map((th) => th.text().trim())).toEqual([
            'Order Number',
            'Currency',
            'Total',
        ])
        expect(transport.getCalls).toHaveLength(1)
        expect(transport.getCalls[0]?.state.filters).toEqual({ status: 'unpaid' })

        // Undo restores pre-AI columns, order, and filters
        await wrapper.find('[data-tabula-ai-undo]').trigger('click')
        await flushPromises()

        expect(wrapper.findAll('th').map((th) => th.text().trim())).toEqual([
            'Order Number',
            'Customer',
            'Notes',
            'Total',
        ])
        expect(transport.getCalls).toHaveLength(2)
        expect(transport.getCalls[1]?.state.filters).toEqual({})

        // XSS safety check on UI chip labels & explanation
        currentProposal = {
            proposal_id: '01HQ_UI_XSS',
            schema_hash: 'mock-schema-hash',
            patch: {},
            ui_patch: { hide_columns: ['notes'] },
            validated_state: createBarColumnVisibilityPayload().state,
            applied_chips: [
                { type: 'hide_column', key: 'notes', label: xssString, value_label: xssString },
            ],
            explanation: xssString,
            confidence: 0.9,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }

        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('xss test')
        await wrapper.find('form').trigger('submit')
        await flushPromises()

        const bar = wrapper.find('[data-tabula-ai-assistant-bar]')
        expect(bar.text()).toContain(xssString)
        expect(bar.findAll('img')).toHaveLength(0)
        expect(bar.findAll('script')).toHaveLength(0)

        wrapper.unmount()
    })
})

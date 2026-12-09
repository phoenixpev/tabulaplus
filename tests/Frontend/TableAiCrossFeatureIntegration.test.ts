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

function createAllFeaturesPayload(mergeMode: 'merge' | 'replace' = 'merge') {
    return createTablePayload({
        schema: {
            name: 'orders_all_ai',
            default_density: 'comfortable',
            column_sets: [
                {
                    key: 'finance',
                    label: 'Finance',
                    columns: ['order_number', 'total'],
                },
            ],
            capabilities: {
                column_visibility: true,
                column_ordering: true,
                column_pinning: true,
                density_toggle: true,
                wrap_toggle: true,
                row_pinning: true,
                ai_query: true,
                ai_column_visibility: true,
                ai_column_layout: true,
                ai_pin_rows: true,
                ai_compare_rows: true,
            },
            ai: {
                query: true,
                summarize: false,
                import_assist: false,
                column_visibility: true,
                column_layout: true,
                pin_rows: true,
                pin_rows_max: 5,
                compare_rows: true,
                compare_rows_min: 2,
                compare_rows_max: 4,
                max_prompt_length: 300,
                merge_mode: mergeMode,
                example_prompts: [],
                allow_row_sample: false,
            },
        },
        columns: [
            createColumnSchema({
                key: 'order_number',
                label: 'Order #',
                toggleable: false,
                pinnable: true,
            }),
            createColumnSchema({
                key: 'customer',
                label: 'Customer',
                toggleable: true,
                pinnable: true,
            }),
            createColumnSchema({
                key: 'total',
                label: 'Total',
                toggleable: true,
                pinnable: true,
            }),
        ],
        filters: [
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
        state: {
            filters: { status: 'paid' },
            search: 'existing',
        },
        rows: [
            createTableRow({
                _key: 'tb1_1',
                _pinned: 'top',
                cells: { order_number: 'ORD-1', customer: 'Acme', total: 10000 },
            }),
            createTableRow({
                _key: 'tb1_2',
                cells: { order_number: 'ORD-2', customer: 'Globex', total: 20000 },
            }),
        ],
    })
}

describe('AI Cross-Feature Integration (FEAT-12 + FEAT-25 + FEAT-13 + FEAT-21)', () => {
    beforeEach(() => {
        window.history.replaceState(null, '', '/')
        window.localStorage.clear()
    })

    afterEach(() => {
        vi.restoreAllMocks()
    })

    it('sends both ui_state and pinned_rows, skips query GET when query chip is excluded in replace mode, and applies/undoes all 4 channels', async () => {
        const transport = createMockTransport()
        const row2 = createTableRow({
            _key: 'tb1_2',
            cells: { order_number: 'ORD-2', customer: 'Globex', total: 20000 },
        })
        const row3 = createTableRow({
            _key: 'tb1_3',
            cells: { order_number: 'ORD-3', customer: 'Initech', total: 35000 },
        })

        const proposal: AiQueryProposalResponse = {
            proposal_id: 'p_all_4',
            schema_hash: 'mock-schema-hash',
            patch: {
                filters: { status: 'unpaid' },
            },
            ui_patch: {
                column_set: 'finance',
                density: 'compact',
            },
            validated_state: {
                ...createAllFeaturesPayload('replace').state,
                filters: { status: 'unpaid' },
            },
            applied_chips: [
                { type: 'filter', key: 'status', label: 'Status', value_label: 'Unpaid' },
                { type: 'column_set', key: 'finance', label: 'Column Set', value_label: 'Finance' },
                { type: 'density', key: 'compact', label: 'Density', value_label: 'Compact' },
            ],
            row_pinning: {
                action: 'pin',
                position: 'top',
                rule: {
                    unpin: false,
                    unpin_all: false,
                    position: 'top',
                    limit: 1,
                    requested_limit: 1,
                    clamped: false,
                    rule_chips: [],
                },
                rows: [
                    {
                        key: 'tb1_3',
                        primary_label: 'Initech',
                        summary_cells: [{ key: 'total', label: 'Total', value: '$350.00' }],
                        current_pin: null,
                        row: row3,
                    },
                ],
                matched_count: 1,
                has_more_matches: false,
                max_rows: 5,
            },
            compare_rows: {
                status: 'ready',
                rule: {
                    filter_state: {},
                    search: null,
                    search_terms: [],
                    sort: [],
                    tab: null,
                    filter_presets: [],
                    date_start: null,
                    date_end: null,
                    date_period: null,
                    limit: 2,
                    requested_limit: 2,
                    min_rows: 2,
                    max_rows: 4,
                    clamped: false,
                    highlight_differences_only: false,
                    focus_columns: [],
                    rule_chips: [],
                },
                rows: [
                    {
                        key: 'tb1_2',
                        primary_label: 'ORD-2',
                        summary_cells: [{ key: 'customer', label: 'Customer', value: 'Globex' }],
                        row: row2,
                    },
                    {
                        key: 'tb1_3',
                        primary_label: 'ORD-3',
                        summary_cells: [{ key: 'customer', label: 'Customer', value: 'Initech' }],
                        row: row3,
                    },
                ],
                matched_count: 2,
                has_more_matches: false,
                compare_columns: ['order_number', 'customer', 'total'],
                resolution_notes: [],
            },
            explanation: 'Combined query, column set, density, row pin, and compare.',
            confidence: 0.95,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }

        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: proposal,
        }))

        const wrapper = mount(DataTable, {
            props: {
                initial: createAllFeaturesPayload('replace'),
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

        const input = wrapper.find<HTMLInputElement>('[data-tabula-ai-prompt-input]')
        expect(input.attributes('placeholder')).toBe(
            'Ask AI to filter, sort, reorder/pin columns, or change density...',
        )

        await input.setValue('apply all channels')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(calls).toHaveLength(1)
        expect(calls[0]?.body).toMatchObject({
            ui_state: {
                column_visibility: { order_number: true, customer: true, total: true },
                column_order: ['order_number', 'customer', 'total'],
                column_pinning: { left: [], right: [] },
                density: 'comfortable',
                wrap: 'truncate',
                column_wrap: {},
            },
            pinned_rows: {
                top: ['tb1_1'],
                bottom: [],
            },
        })

        expect(wrapper.find('[data-tabula-ai-proposal-chip="filter:status"]').attributes('data-tabula-ai-chip-kind')).toBe('query')
        expect(wrapper.find('[data-tabula-ai-proposal-chip="column_set:finance"]').attributes('data-tabula-ai-chip-kind')).toBe('ui')
        expect(wrapper.find('[data-tabula-ai-pin-preview]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-ai-compare-preview]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-ai-apply]').text()).toContain('Apply & Compare (2)')

        // Exclude ONLY the query chip in replace mode -> UI + row pinning + compare apply with ZERO GET refetches!
        await wrapper.find('[data-tabula-ai-proposal-chip="filter:status"]').trigger('click')
        await wrapper.find('[data-tabula-ai-apply]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(transport.getCalls).toHaveLength(0)
        expect(wrapper.findAll('th[data-tabula-col-header]').map((th) => th.attributes('data-tabula-col-header'))).toEqual([
            'order_number',
            'total',
        ])
        expect(wrapper.find('[data-tabula-row="tb1_3"]').attributes('data-tabula-row-pinned')).toBe('top')
        expect(wrapper.find('[data-tabula-compare-modal]').exists()).toBe(true)

        // Close compare modal -> both Re-open comparison and Undo are shown
        await wrapper.find('[data-tabula-compare-close]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-reopen-compare]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-ai-undo]').exists()).toBe(true)

        // Undo restores UI columns/density and row pinning with 0 GET refetches, and announces pin restoration
        await wrapper.find('[data-tabula-ai-undo]').trigger('click')
        await flushPromises()
        expect(transport.getCalls).toHaveLength(0)
        expect(wrapper.findAll('th[data-tabula-col-header]').map((th) => th.attributes('data-tabula-col-header'))).toEqual([
            'order_number',
            'customer',
            'total',
        ])
        expect(wrapper.find('[data-tabula-row="tb1_3"]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-ai-reopen-compare]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-ai-assistant-bar] [aria-live="polite"]').text()).toBe(
            'Restored previous pinned rows',
        )

        // Now apply ALL 4 channels (without excluding query chip) -> 1 GET refetch + all 4 applied -> 1-click Undo restores query + UI + pin
        await input.setValue('apply all channels')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-apply]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(transport.getCalls).toHaveLength(1)
        expect(transport.getCalls[0]?.state.filters).toEqual({ status: 'unpaid' })
        expect(wrapper.find('[data-tabula-compare-modal]').exists()).toBe(true)
        await wrapper.find('[data-tabula-compare-close]').trigger('click')
        await flushPromises()

        await wrapper.find('[data-tabula-ai-undo]').trigger('click')
        await flushPromises()
        expect(transport.getCalls).toHaveLength(2)
        expect(transport.getCalls[1]?.state.filters).toEqual({ status: 'paid' })
        expect(transport.getCalls[1]?.state.search).toBe('existing')
        expect(wrapper.findAll('th[data-tabula-col-header]').map((th) => th.attributes('data-tabula-col-header'))).toEqual([
            'order_number',
            'customer',
            'total',
        ])
        expect(wrapper.find('[data-tabula-row="tb1_3"]').exists()).toBe(false)

        wrapper.unmount()
    })
})

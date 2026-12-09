import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, nextTick, type EffectScope } from 'vue'
import DataTable from '../../resources/js/components/DataTable.vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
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
    AiQueryProposalResponse,
    AiRowPinProposalPayload,
    TableRow,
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

function createPinEnabledPayload(overrides?: Parameters<typeof createTablePayload>[0]) {
    return createTablePayload({
        ...overrides,
        schema: {
            name: 'orders_pin_ai',
            command_palette: true,
            capabilities: {
                row_pinning: true,
                keyboard_navigation: true,
                ai_query: true,
                ai_pin_rows: true,
                ...(overrides?.schema?.capabilities ?? {}),
            },
            ai: {
                query: true,
                summarize: false,
                import_assist: false,
                pin_rows: true,
                pin_rows_max: 10,
                max_prompt_length: 200,
                merge_mode: 'merge',
                example_prompts: ['Pin top 3 unpaid orders'],
                allow_row_sample: false,
                ...(overrides?.schema?.ai ?? {}),
            },
            ...(overrides?.schema ?? {}),
        },
        columns: overrides?.columns ?? [
            createColumnSchema({ key: 'id', label: 'ID', sortable: true }),
            createColumnSchema({ key: 'customer', label: 'Customer', sortable: true, searchable: true }),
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
        ],
        rows: overrides?.rows ?? [
            createTableRow({ _key: 'tb1_1', cells: { id: 1, customer: 'Acme Corp', total: 15000 } }),
            createTableRow({ _key: 'tb1_2', cells: { id: 2, customer: 'Globex', total: 9500 } }),
            createTableRow({ _key: 'tb1_3', cells: { id: 3, customer: 'Initech', total: 4200 } }),
        ],
    })
}

function makePinProposal(
    rowPinning: AiRowPinProposalPayload,
    overrides?: Partial<AiQueryProposalResponse>,
): AiQueryProposalResponse {
    return {
        proposal_id: '01HQAIPIN_1',
        schema_hash: 'mock-schema-hash',
        patch: {},
        validated_state: createPinEnabledPayload().state,
        applied_chips: [],
        row_pinning: rowPinning,
        explanation: 'Matched rows for pinning.',
        confidence: 0.93,
        ambiguities: [],
        dropped_fields: [],
        cached: false,
        ...overrides,
    }
}

describe('FEAT-13 AI Row Pinning', () => {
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

    it('keeps AI row pinning strictly opt-in and never sends pinned_rows when disabled', async () => {
        const transport = createMockTransport()
        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: {
                proposal_id: 'p_query_only',
                schema_hash: 'mock-schema-hash',
                patch: { search: 'acme' },
                validated_state: createTablePayload().state,
                applied_chips: [{ type: 'search', key: 'search', label: 'Search', value_label: 'acme' }],
                explanation: 'Search acme',
                confidence: 0.9,
                ambiguities: [],
                dropped_fields: [],
                cached: false,
            } satisfies AiQueryProposalResponse,
        }))

        // Query enabled, ai_pin_rows disabled (default)
        const queryOnlyPayload = createTablePayload({
            schema: {
                command_palette: true,
                capabilities: { row_pinning: true, ai_query: true },
                ai: { query: true },
            },
            rows: [
                createTableRow({ _key: 'tb1_1', _pinned: 'top', cells: { id: 1, name: 'Acme' } }),
            ],
        })

        const { table: queryOnlyTable } = createScopedTable(queryOnlyPayload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })
        expect(queryOnlyTable.ai.canPinRows.value).toBe(false)
        expect(queryOnlyTable.ai.canOpenAssistant.value).toBe(true)

        await queryOnlyTable.ai.submitAiQuery('acme')
        expect(calls).toHaveLength(1)
        expect((calls[0]?.body as Record<string, unknown>)['pinned_rows']).toBeUndefined()

        // ai_pin_rows: true WITHOUT row_pinning: true remains fail-closed
        const missingRowPinCap = createPinEnabledPayload({
            schema: {
                capabilities: { row_pinning: false, ai_query: false, ai_pin_rows: true },
                ai: { query: false, pin_rows: true },
            },
        })
        const { table: failClosedTable } = createScopedTable(missingRowPinCap, {
            transport,
            httpClient: client,
            syncUrl: false,
        })
        expect(failClosedTable.ai.canPinRows.value).toBe(false)
        expect(failClosedTable.ai.canOpenAssistant.value).toBe(false)

        // TableAiRowPinPreview is never mounted when query-only proposal arrives
        const wrapper = mount(DataTable, {
            props: {
                initial: queryOnlyPayload,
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
        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('acme')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-pin-preview]').exists()).toBe(false)

        await wrapper.find('[data-tabula-command-palette-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(wrapper.find('[data-tabula-command-item="ai:pin-rows"]').exists()).toBe(false)

        wrapper.unmount()
    })

    it('supports pin-only tables (ai_query: false, ai_pin_rows: true) in toolbar, assistant bar, and command palette', async () => {
        const transport = createMockTransport()
        const proposal = makePinProposal({
            action: 'pin',
            position: 'top',
            rule: {
                unpin: false,
                unpin_all: false,
                position: 'top',
                limit: 2,
                requested_limit: 2,
                clamped: false,
                rule_chips: [{ type: 'filter', key: 'status', label: 'Status', value_label: 'Unpaid' }],
            },
            rows: [
                {
                    key: 'tb1_1',
                    primary_label: 'Acme Corp',
                    summary_cells: [{ key: 'total', label: 'Total', value: '$150.00' }],
                    current_pin: null,
                    row: createTableRow({ _key: 'tb1_1', cells: { id: 1, customer: 'Acme Corp', total: 15000 } }),
                },
            ],
            matched_count: 1,
            has_more_matches: false,
            max_rows: 5,
        })

        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: proposal,
        }))

        const pinOnlyPayload = createPinEnabledPayload({
            schema: {
                capabilities: { row_pinning: true, ai_query: false, ai_pin_rows: true },
                ai: { query: false, pin_rows: true, pin_rows_max: 5 },
            },
        })

        const wrapper = mount(DataTable, {
            props: {
                initial: pinOnlyPayload,
                transport,
                options: { syncUrl: false, httpClient: client },
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        // Toolbar shows Ask AI trigger even though ai_query is false
        expect(wrapper.find('[data-tabula-ai-query-trigger]').exists()).toBe(true)

        // Command palette shows ai:pin-rows (not ai:query) and fallback executes prompt
        await wrapper.find('[data-tabula-command-palette-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find('[data-tabula-command-item="ai:query"]').exists()).toBe(false)
        const pinCmd = wrapper.find('[data-tabula-command-item="ai:pin-rows"]')
        expect(pinCmd.exists()).toBe(true)
        expect(pinCmd.text()).toContain('Pin or unpin rows with AI')

        const paletteInput = wrapper.find('[data-tabula-command-palette-input]')
        await paletteInput.setValue('pin unpaid orders to top')
        await paletteInput.trigger('keydown', { key: 'Enter' })
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(calls).toHaveLength(1)
        expect(wrapper.find('[data-tabula-ai-assistant-bar]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-ai-prompt-input]').attributes('placeholder')).toBe(
            'Pin or unpin rows with AI',
        )
        expect(wrapper.find('[data-tabula-ai-pin-preview]').exists()).toBe(true)

        wrapper.unmount()
    })

    it('previews rows without mutating rowPinning, supports per-row toggle, hydrates off-page rows on top/bottom Apply, and skips extra GET requests', async () => {
        const transport = createMockTransport()
        const offPageRow: TableRow = createTableRow({
            _key: 'tb1_offpage',
            cells: { id: 99, customer: 'Wayne Enterprises', total: 49000 },
        })
        const topProposal = makePinProposal({
            action: 'pin',
            position: 'top',
            rule: {
                unpin: false,
                unpin_all: false,
                position: 'top',
                limit: 3,
                requested_limit: 3,
                clamped: false,
                rule_chips: [
                    { type: 'filter', key: 'status', label: 'Status', value_label: 'Unpaid' },
                    { type: 'sort', key: 'total', label: 'Sort', value_label: 'Total desc' },
                ],
            },
            rows: [
                {
                    key: 'tb1_1',
                    primary_label: 'Acme Corp',
                    summary_cells: [{ key: 'total', label: 'Total', value: '$150.00' }],
                    current_pin: null,
                    row: createTableRow({ _key: 'tb1_1', cells: { id: 1, customer: 'Acme Corp', total: 15000 } }),
                },
                {
                    key: 'tb1_2',
                    primary_label: 'Globex',
                    summary_cells: [{ key: 'total', label: 'Total', value: '$95.00' }],
                    current_pin: null,
                    row: createTableRow({ _key: 'tb1_2', cells: { id: 2, customer: 'Globex', total: 9500 } }),
                },
                {
                    key: 'tb1_offpage',
                    primary_label: 'Wayne Enterprises',
                    summary_cells: [{ key: 'total', label: 'Total', value: '$490.00' }],
                    current_pin: null,
                    row: offPageRow,
                },
            ],
            matched_count: 3,
            has_more_matches: false,
            max_rows: 10,
        })

        let currentProposal: AiQueryProposalResponse = topProposal
        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: currentProposal,
        }))

        // Test replace mode on pin-only proposal too -> MUST NOT wipe filters or fire table GET
        const payload = createPinEnabledPayload({
            schema: {
                ai: { merge_mode: 'replace' },
            },
            state: {
                filters: { status: 'unpaid' },
                page: 2,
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

        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('pin top 3 unpaid orders')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await vi.dynamicImportSettled()
        await flushPromises()

        // Preview rendered; rows NOT pinned before Apply
        expect(wrapper.find('[data-tabula-ai-pin-header]').text()).toContain('Pin 3 of 3 rows to top')
        expect(wrapper.find('[data-tabula-ai-pin-rule-chips]').text()).toContain('Status: Unpaid')
        expect(wrapper.find('[data-tabula-ai-pin-list]').attributes('role')).toBe('list')
        expect(wrapper.findAll('[data-tabula-ai-pin-row]')).toHaveLength(3)
        expect(wrapper.find('[data-tabula-row="tb1_1"]').attributes('data-tabula-row-pinned')).toBeUndefined()
        expect(wrapper.find('[data-tabula-row="tb1_offpage"]').exists()).toBe(false)

        const toggleAllBtn = wrapper.find('[data-tabula-ai-pin-toggle-all]')
        expect(toggleAllBtn.text()).toBe('Deselect all')

        // Toggle row #2 (Globex) off -> partial selection offers Select all
        const row2Checkbox = wrapper.find<HTMLInputElement>(
            '[data-tabula-ai-pin-row="tb1_2"] input[type="checkbox"]',
        )
        expect(row2Checkbox.element.checked).toBe(true)
        await row2Checkbox.setValue(false)
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-pin-header]').text()).toContain('Pin 2 of 3 rows to top')
        expect(toggleAllBtn.text()).toBe('Select all')

        // Select all -> 3 of 3, then Deselect all -> 0 of 3 and disables Apply
        await toggleAllBtn.trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-pin-header]').text()).toContain('Pin 3 of 3 rows to top')
        expect(toggleAllBtn.text()).toBe('Deselect all')

        await toggleAllBtn.trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-pin-header]').text()).toContain('Pin 0 of 3 rows to top')
        expect(wrapper.find<HTMLButtonElement>('[data-tabula-ai-apply]').element.disabled).toBe(true)

        // Toggle all back on, then uncheck row #2 again
        await wrapper.find('[data-tabula-ai-pin-toggle-all]').trigger('click')
        await wrapper
            .find<HTMLInputElement>('[data-tabula-ai-pin-row="tb1_2"] input[type="checkbox"]')
            .setValue(false)
        await flushPromises()
        expect(wrapper.find<HTMLButtonElement>('[data-tabula-ai-apply]').element.disabled).toBe(false)

        // Apply -> pins tb1_1 and off-page tb1_offpage to top; skips tb1_2; ZERO GET calls!
        await wrapper.find('[data-tabula-ai-apply]').trigger('click')
        await flushPromises()

        expect(transport.getCalls).toHaveLength(0)
        expect(wrapper.find('[data-tabula-row="tb1_1"]').attributes('data-tabula-row-pinned')).toBe('top')
        expect(wrapper.find('[data-tabula-row="tb1_offpage"]').attributes('data-tabula-row-pinned')).toBe('top')
        expect(wrapper.find('[data-tabula-row="tb1_offpage"]').text()).toContain('Wayne Enterprises')
        expect(wrapper.find('[data-tabula-row="tb1_2"]').attributes('data-tabula-row-pinned')).toBeUndefined()
        expect(wrapper.find('[data-tabula-ai-applied-banner]').text()).toContain('Pinned 2 rows to top via AI')

        // Now verify bottom pinning via headless table.getBottomRows()
        currentProposal = makePinProposal({
            action: 'pin',
            position: 'bottom',
            rule: {
                unpin: false,
                unpin_all: false,
                position: 'bottom',
                limit: 1,
                requested_limit: 1,
                clamped: false,
                rule_chips: [],
            },
            rows: [
                {
                    key: 'tb1_bottom_offpage',
                    primary_label: 'Soylent Corp',
                    summary_cells: [],
                    current_pin: null,
                    row: createTableRow({
                        _key: 'tb1_bottom_offpage',
                        cells: { id: 100, customer: 'Soylent Corp', total: 200 },
                    }),
                },
            ],
            matched_count: 1,
            has_more_matches: false,
            max_rows: 10,
        })

        const { table: bottomTable } = createScopedTable(payload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })
        await bottomTable.ai.submitAiQuery('pin lowest order to bottom')
        bottomTable.ai.applyAiProposal()
        await nextTick()

        expect(transport.getCalls).toHaveLength(0)
        expect(bottomTable.rowPinning.value.bottom).toEqual(['tb1_bottom_offpage'])
        expect(bottomTable.table.getBottomRows().map((r) => r.original._key)).toEqual([
            'tb1_bottom_offpage',
        ])
        expect(bottomTable.ai.lastAppliedPinSummary.value).toEqual({
            action: 'pin',
            position: 'bottom',
            count: 1,
        })

        wrapper.unmount()
    })

    it('sends capped pinned_rows on unpin queries, respects per-row unpin toggles, and records manuallyUnpinnedKeys', async () => {
        const transport = createMockTransport()
        const unpinProposal = makePinProposal({
            action: 'unpin',
            position: null,
            rule: {
                unpin: true,
                unpin_all: false,
                position: null,
                limit: 10,
                requested_limit: 10,
                clamped: false,
                rule_chips: [{ type: 'filter', key: 'status', label: 'Status', value_label: 'Paid' }],
            },
            rows: [
                {
                    key: 'tb1_top_1',
                    primary_label: 'Top Pinned Paid',
                    summary_cells: [],
                    current_pin: 'top',
                    row: null,
                },
                {
                    key: 'tb1_bot_1',
                    primary_label: 'Bottom Pinned Paid',
                    summary_cells: [],
                    current_pin: 'bottom',
                    row: null,
                },
            ],
            matched_count: 2,
            has_more_matches: false,
            max_rows: 10,
        })

        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: unpinProposal,
        }))

        const payload = createPinEnabledPayload({
            rows: [
                createTableRow({ _key: 'tb1_top_1', _pinned: 'top', cells: { id: 1, customer: 'Top Pinned Paid', total: 100 } }),
                createTableRow({ _key: 'tb1_bot_1', _pinned: 'bottom', cells: { id: 2, customer: 'Bottom Pinned Paid', total: 200 } }),
                createTableRow({ _key: 'tb1_3', cells: { id: 3, customer: 'Normal Row', total: 300 } }),
            ],
        })

        const { table } = createScopedTable(payload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        // Also pin 55 extra rows to verify 50-per-band client cap
        const extraTop = Array.from({ length: 55 }, (_, i) => `tb1_extra_${i}`)
        table.rowPinning.value = {
            top: ['tb1_top_1', ...extraTop],
            bottom: ['tb1_bot_1'],
        }

        await table.ai.submitAiQuery('unpin paid orders')
        expect(calls).toHaveLength(1)
        const sentPinned = (calls[0]?.body as { pinned_rows?: { top: string[]; bottom: string[] } }).pinned_rows
        expect(sentPinned).toBeDefined()
        expect(sentPinned?.top).toHaveLength(50)
        expect(sentPinned?.bottom).toEqual(['tb1_bot_1'])

        // Reset pinned rows to the 2 real rows and uncheck tb1_bot_1 before applying unpin
        table.rowPinning.value = { top: ['tb1_top_1'], bottom: ['tb1_bot_1'] }
        table.ai.toggleProposalPinRow('tb1_bot_1')
        table.ai.applyAiProposal()
        await flushPromises()

        expect(table.rowPinning.value).toEqual({ top: [], bottom: ['tb1_bot_1'] })
        expect(table.pinnedRowCache.value['tb1_top_1']).toBeUndefined()
        expect(table.pinnedRowCache.value['tb1_bot_1']).toBeDefined()
        expect(table.ai.lastAppliedPinSummary.value).toEqual({
            action: 'unpin',
            position: null,
            count: 1,
        })

        // Refresh returning _pinned: 'top' on tb1_top_1 MUST NOT re-pin it because it is in manuallyUnpinnedKeys
        transport.setGetHandler(({ state }) => ({
            ...createPinEnabledPayload({
                state,
                rows: [
                    createTableRow({ _key: 'tb1_top_1', _pinned: 'top', cells: { id: 1, customer: 'Top Pinned Paid', total: 100 } }),
                    createTableRow({ _key: 'tb1_bot_1', _pinned: 'bottom', cells: { id: 2, customer: 'Bottom Pinned Paid', total: 200 } }),
                ],
            }),
            schema: null,
        }))
        table.setPage(2)
        await flushPromises()
        expect(table.rowPinning.value.top).toEqual([])
        expect(table.rowPinning.value.bottom).toEqual(['tb1_bot_1'])

        // When no rows are pinned, pinned_rows is omitted completely
        table.pinRow('tb1_bot_1', false)
        await table.ai.submitAiQuery('unpin everything')
        expect('pinned_rows' in ((calls[1]?.body as Record<string, unknown>) ?? {})).toBe(false)
    })

    it('restores exact rowPinning, pinnedRowCache, manuallyUnpinnedKeys, and queryState on 1-click Undo for compound and pin-only proposals', async () => {
        const transport = createMockTransport()
        transport.setGetHandler(({ state }) => ({
            ...createPinEnabledPayload({
                state,
                rows: [
                    createTableRow({ _key: 'tb1_a', _pinned: 'top', cells: { id: 1, customer: 'Row A', total: 100 } }),
                    createTableRow({ _key: 'tb1_x', _pinned: 'top', cells: { id: 9, customer: 'Row X', total: 900 } }),
                    createTableRow({ _key: 'tb1_b', _pinned: 'bottom', cells: { id: 2, customer: 'Row B', total: 200 } }),
                ],
            }),
            schema: null,
        }))

        const offPageC = createTableRow({
            _key: 'tb1_c',
            cells: { id: 3, customer: 'Row C (Off-page)', total: 5000 },
        })
        const compoundProposal = makePinProposal(
            {
                action: 'pin',
                position: 'top',
                rule: {
                    unpin: false,
                    unpin_all: false,
                    position: 'top',
                    limit: 2,
                    requested_limit: 2,
                    clamped: false,
                    rule_chips: [],
                },
                rows: [
                    {
                        key: 'tb1_b',
                        primary_label: 'Row B',
                        summary_cells: [],
                        current_pin: 'bottom',
                        row: createTableRow({ _key: 'tb1_b', cells: { id: 2, customer: 'Row B', total: 200 } }),
                    },
                    {
                        key: 'tb1_c',
                        primary_label: 'Row C (Off-page)',
                        summary_cells: [],
                        current_pin: null,
                        row: offPageC,
                    },
                ],
                matched_count: 2,
                has_more_matches: false,
                max_rows: 10,
            },
            {
                patch: { filters: { status: 'unpaid' } },
                applied_chips: [
                    { type: 'filter', key: 'status', label: 'Status', value_label: 'Unpaid' },
                ],
                explanation: 'Filtered unpaid and pinned B & C to top.',
            },
        )

        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: compoundProposal,
        }))

        const initialPayload = createPinEnabledPayload({
            rows: [
                createTableRow({ _key: 'tb1_a', _pinned: 'top', cells: { id: 1, customer: 'Row A', total: 100 } }),
                createTableRow({ _key: 'tb1_x', _pinned: 'top', cells: { id: 9, customer: 'Row X', total: 900 } }),
                createTableRow({ _key: 'tb1_b', _pinned: 'bottom', cells: { id: 2, customer: 'Row B', total: 200 } }),
            ],
        })

        const wrapper = mount(DataTable, {
            props: {
                initial: initialPayload,
                transport,
                options: { syncUrl: false, httpClient: client },
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        // User manually unpins tb1_x beforehand -> enters manuallyUnpinnedKeys
        const unpinXBtn = wrapper.find('[data-tabula-pin-btn="tb1_x"]')
        await unpinXBtn.trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-row="tb1_x"]').attributes('data-tabula-row-pinned')).toBeUndefined()

        // Submit & apply compound proposal
        await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('filter unpaid and pin B & C')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-apply]').trigger('click')
        await flushPromises()

        expect(transport.getCalls).toHaveLength(1)
        expect(transport.getCalls[0]?.state.filters).toEqual({ status: 'unpaid' })
        expect(wrapper.find('[data-tabula-row="tb1_a"]').attributes('data-tabula-row-pinned')).toBe('top')
        expect(wrapper.find('[data-tabula-row="tb1_b"]').attributes('data-tabula-row-pinned')).toBe('top')
        expect(wrapper.find('[data-tabula-row="tb1_c"]').attributes('data-tabula-row-pinned')).toBe('top')
        expect(wrapper.find('[data-tabula-row="tb1_x"]').attributes('data-tabula-row-pinned')).toBeUndefined()

        // Click 1-click Undo -> restores queryState, rowPinning ({ top: ['tb1_a'], bottom: ['tb1_b'] }),
        // pinnedRowCache (drops tb1_c), and manuallyUnpinnedKeys (keeps tb1_x unpinned despite server _pinned)
        await wrapper.find('[data-tabula-ai-undo]').trigger('click')
        await flushPromises()

        expect(transport.getCalls).toHaveLength(2)
        expect(transport.getCalls[1]?.state.filters).toEqual({})
        expect(wrapper.find('[data-tabula-row="tb1_a"]').attributes('data-tabula-row-pinned')).toBe('top')
        expect(wrapper.find('[data-tabula-row="tb1_b"]').attributes('data-tabula-row-pinned')).toBe('bottom')
        expect(wrapper.find('[data-tabula-row="tb1_c"]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-row="tb1_x"]').attributes('data-tabula-row-pinned')).toBeUndefined()
        expect(wrapper.find('[data-tabula-ai-assistant-bar] [aria-live="polite"]').text()).toBe(
            'Restored previous pinned rows',
        )

        wrapper.unmount()

        // Compound proposal where user unchecks all query chips -> skips table GET fetch
        const compoundScope = createScopedTable(initialPayload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })
        const prevCalls = transport.getCalls.length
        await compoundScope.table.ai.submitAiQuery('filter unpaid and pin B & C')
        compoundScope.table.ai.toggleProposalChip('filter:status')
        compoundScope.table.ai.applyAiProposal()
        await flushPromises()
        expect(transport.getCalls).toHaveLength(prevCalls)
        expect(compoundScope.table.queryState.value.filters).toEqual({})
        expect(compoundScope.table.rowPinning.value.top).toContain('tb1_c')
        compoundScope.table.ai.undoLastAiQuery()
        await flushPromises()
        expect(transport.getCalls).toHaveLength(prevCalls)
        expect(compoundScope.table.rowPinning.value.top).not.toContain('tb1_c')
    })

    it('renders cap notice, empty-match state, ui.aiPinPreview class, and safely escapes XSS in preview text', async () => {
        const transport = createMockTransport()
        const xss = '<img src=x onerror=alert(1)><script>window.__pinXss=1</script>'
        let proposal: AiQueryProposalResponse = makePinProposal({
            action: 'pin',
            position: 'top',
            rule: {
                unpin: false,
                unpin_all: false,
                position: 'top',
                limit: 5,
                requested_limit: 50,
                clamped: true,
                rule_chips: [{ type: 'search', key: 'search', label: 'Search', value_label: xss }],
            },
            rows: [
                {
                    key: 'tb1_1',
                    primary_label: xss,
                    summary_cells: [{ key: 'note', label: xss, value: xss }],
                    current_pin: null,
                    row: createTableRow({ _key: 'tb1_1', cells: { id: 1, customer: xss, total: 100 } }),
                },
            ],
            matched_count: 5,
            has_more_matches: true,
            max_rows: 10,
        })

        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: proposal,
        }))

        const wrapper = mount(DataTable, {
            props: {
                initial: createPinEnabledPayload(),
                transport,
                options: { syncUrl: false, httpClient: client },
                ui: { aiPinPreview: 'custom-ai-pin-preview' },
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('pin 50 matching rows')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await vi.dynamicImportSettled()
        await flushPromises()

        const preview = wrapper.find('[data-tabula-ai-pin-preview]')
        expect(preview.exists()).toBe(true)
        expect(preview.classes()).toContain('custom-ai-pin-preview')
        expect(wrapper.find('[data-tabula-ai-pin-cap-notice]').text()).toBe(
            'Showing first 5 matches (table maximum: 10)',
        )
        expect(preview.text()).toContain(xss)
        expect(preview.findAll('img')).toHaveLength(0)
        expect(preview.findAll('script')).toHaveLength(0)

        // Empty-match state disables Apply when no query chips exist
        proposal = makePinProposal({
            action: 'pin',
            position: 'top',
            rule: {
                unpin: false,
                unpin_all: false,
                position: 'top',
                limit: 5,
                requested_limit: 5,
                clamped: false,
                rule_chips: [],
            },
            rows: [],
            matched_count: 0,
            has_more_matches: false,
            max_rows: 10,
        })
        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('pin nonexistent rows')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await flushPromises()

        expect(wrapper.find('[data-tabula-ai-pin-empty]').text()).toBe(
            'No authorized rows matched this pinning rule.',
        )
        expect(wrapper.find<HTMLButtonElement>('[data-tabula-ai-apply]').element.disabled).toBe(true)

        wrapper.unmount()
    })

    it('deduplicates re-pinned rows across bands and ignores rogue patch changes on pin-only tables', async () => {
        const transport = createMockTransport()
        const rogueCompoundProposal = makePinProposal(
            {
                action: 'pin',
                position: 'bottom',
                rule: {
                    unpin: false,
                    unpin_all: false,
                    position: 'bottom',
                    limit: 2,
                    requested_limit: 2,
                    clamped: false,
                    rule_chips: [],
                },
                rows: [
                    {
                        key: 'tb1_1',
                        primary_label: 'Acme Corp',
                        summary_cells: [],
                        current_pin: 'top',
                        row: createTableRow({ _key: 'tb1_1', cells: { id: 1, customer: 'Acme Corp', total: 15000 } }),
                    },
                    {
                        key: 'tb1_1',
                        primary_label: 'Acme Corp',
                        summary_cells: [],
                        current_pin: 'top',
                        row: createTableRow({ _key: 'tb1_1', cells: { id: 1, customer: 'Acme Corp', total: 15000 } }),
                    },
                ],
                matched_count: 1,
                has_more_matches: false,
                max_rows: 10,
            },
            {
                patch: { filters: { status: 'paid' }, search: 'rogue' },
                applied_chips: [
                    { type: 'filter', key: 'status', label: 'Status', value_label: 'Paid' },
                ],
            },
        )

        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: rogueCompoundProposal,
        }))

        const pinOnlyPayload = createPinEnabledPayload({
            schema: {
                capabilities: { row_pinning: true, ai_query: false, ai_pin_rows: true },
                ai: { query: false, pin_rows: true, pin_rows_max: 10 },
            },
            rows: [
                createTableRow({ _key: 'tb1_1', _pinned: 'top', cells: { id: 1, customer: 'Acme Corp', total: 15000 } }),
            ],
        })

        const { table } = createScopedTable(pinOnlyPayload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        expect(table.rowPinning.value).toEqual({ top: ['tb1_1'], bottom: [] })
        await table.ai.submitAiQuery('move acme to bottom')
        table.ai.applyAiProposal()
        await flushPromises()

        expect(transport.getCalls).toHaveLength(0)
        expect(table.queryState.value.filters).toEqual({})
        expect(table.queryState.value.search).toBe('')
        expect(table.rowPinning.value).toEqual({ top: [], bottom: ['tb1_1'] })
        expect(table.ai.previousStateSnapshot.value).toBeNull()

        table.ai.undoLastAiQuery()
        await flushPromises()
        expect(transport.getCalls).toHaveLength(0)
        expect(table.rowPinning.value).toEqual({ top: ['tb1_1'], bottom: [] })
    })
})

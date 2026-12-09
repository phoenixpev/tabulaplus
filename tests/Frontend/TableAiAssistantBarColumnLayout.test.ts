import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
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
import { parseStoredPreferences } from '../../resources/js/utils/columnPreferences'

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

function createLayoutComponentPayload(overrides?: Parameters<typeof createTablePayload>[0]) {
    const {
        capabilities: capsOverride,
        ai: aiOverride,
        ...restSchema
    } = overrides?.schema ?? {}

    return createTablePayload({
        ...overrides,
        schema: {
            name: 'orders_layout_ui',
            default_density: 'comfortable',
            ...restSchema,
            capabilities: {
                column_visibility: true,
                column_ordering: true,
                column_pinning: true,
                density_toggle: true,
                wrap_toggle: true,
                ai_query: true,
                ai_column_layout: true,
                ...(capsOverride ?? {}),
            },
            ai: aiOverride === null
                ? null
                : {
                      query: true,
                      summarize: false,
                      import_assist: false,
                      column_layout: true,
                      max_prompt_length: 250,
                      merge_mode: 'merge',
                      example_prompts: [],
                      allow_row_sample: false,
                      ...(aiOverride ?? {}),
                  },
        },
        columns: overrides?.columns ?? [
            createColumnSchema({ key: 'status', label: 'Status', pinnable: true }),
            createColumnSchema({ key: 'order_number', label: 'Order #', pinnable: true }),
            createColumnSchema({ key: 'customer', label: 'Customer', pinnable: true }),
            createColumnSchema({ key: 'amount', label: 'Amount', pinnable: true }),
            createColumnSchema({ key: 'notes', label: 'Notes', pinnable: false }),
        ],
        filters: overrides?.filters ?? [
            createFilterSchema({
                key: 'status',
                label: 'Status',
                type: 'select',
                options: [{ value: 'open', label: 'Open' }],
            }),
        ],
        rows: overrides?.rows ?? [
            createTableRow({
                _key: '1',
                cells: {
                    status: 'Open',
                    order_number: 'ORD-101',
                    customer: 'Acme Corp',
                    amount: '$1,250',
                    notes: 'Long customer delivery note that wraps across lines',
                },
            }),
        ],
    })
}

describe('TableAiAssistantBar & TableGrid column layout presets (FEAT-25)', () => {
    beforeEach(() => {
        window.history.replaceState(null, '', '/')
        window.localStorage.clear()
    })

    afterEach(() => {
        vi.restoreAllMocks()
        vi.useRealTimers()
    })

    it('renders layout chips with icons, data-tabula-ai-chip-kind="ui", toggle exclusion, zero-refetch Apply/Undo, and per-column wrap classes in TableGrid', async () => {
        const transport = createMockTransport()
        const proposal: AiQueryProposalResponse = {
            proposal_id: 'p_layout_ui_1',
            schema_hash: 'mock-schema-hash',
            patch: {},
            ui_patch: {
                move_columns_first: ['order_number', 'customer', 'amount'],
                pin_left: ['order_number'],
                density: 'compact',
                column_wrap: { notes: 'wrap' },
            },
            validated_state: createLayoutComponentPayload().state,
            applied_chips: [
                {
                    type: 'move_columns_first',
                    key: 'move_columns_first',
                    label: 'Move first',
                    value_label: 'Order #, Customer, Amount',
                },
                {
                    type: 'pin_left',
                    key: 'order_number',
                    label: 'Pin left',
                    value_label: 'Order #',
                },
                {
                    type: 'density',
                    key: 'compact',
                    label: 'Density',
                    value_label: 'Compact',
                },
                {
                    type: 'column_wrap',
                    key: 'notes',
                    label: 'Wrap',
                    value_label: 'Notes',
                },
            ],
            explanation: 'Reordering columns, pinning Order # left, compact density, and wrapping Notes.',
            confidence: 0.97,
            ambiguities: [],
            dropped_fields: ['ui_patch.pin_left.notes'],
            cached: false,
        }

        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: proposal,
        }))

        const payload = createLayoutComponentPayload()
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

        const input = wrapper.find<HTMLInputElement>('[data-tabula-ai-prompt-input]')
        expect(input.attributes('placeholder')).toBe(
            'Ask AI to filter, sort, reorder/pin columns, or change density...',
        )

        await input.setValue('Put Order #, Customer, and Amount first, pin Order # left, compact density, wrap notes')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await flushPromises()

        // Verify all 4 layout chips render with exact text, data attributes, icons, semantic classes, and aria-pressed
        const chips = wrapper.findAll('[data-tabula-ai-proposal-chip]')
        expect(chips).toHaveLength(4)
        expect(chips.map((c) => c.attributes('data-tabula-ai-chip-kind'))).toEqual([
            'ui',
            'ui',
            'ui',
            'ui',
        ])
        expect(
            chips.map((c) =>
                c
                    .findAll('span')
                    .map((s) => s.text())
                    .join(' '),
            ),
        ).toEqual([
            'Move first: Order #, Customer, Amount',
            'Pin left: Order #',
            'Density: Compact',
            'Wrap: Notes',
        ])
        for (const chip of chips) {
            expect(chip.attributes('aria-pressed')).toBe('true')
            expect(chip.find('svg').exists()).toBe(true)
            expect(chip.classes()).toContain('border-tabula-accent/70')
        }

        expect(wrapper.find('[data-tabula-ai-dropped-warning]').text()).toContain(
            'ui_patch.pin_left.notes',
        )

        // Toggle off all chips disables Apply; re-enabling keeps Apply active
        for (const chip of chips) {
            await chip.trigger('click')
            expect(chip.attributes('aria-pressed')).toBe('false')
        }
        expect(
            (wrapper.find('[data-tabula-ai-apply]').element as HTMLButtonElement).disabled,
        ).toBe(true)

        // Re-enable all chips
        for (const chip of chips) {
            await chip.trigger('click')
            expect(chip.attributes('aria-pressed')).toBe('true')
        }
        expect(
            (wrapper.find('[data-tabula-ai-apply]').element as HTMLButtonElement).disabled,
        ).toBe(false)

        // Apply layout proposal -> 0 GET refetches, TableGrid updates order/pinning/density/wrap
        await wrapper.find('[data-tabula-ai-apply]').trigger('click')
        await flushPromises()

        expect(transport.getCalls).toHaveLength(0)
        expect(wrapper.find('[data-tabula-ai-applied-banner]').exists()).toBe(true)

        const headerKeysAfterApply = wrapper
            .findAll('th[data-tabula-col-header]')
            .map((th) => th.attributes('data-tabula-col-header'))
        expect(headerKeysAfterApply).toEqual([
            'order_number',
            'customer',
            'amount',
            'status',
            'notes',
        ])
        expect(
            wrapper.find('th[data-tabula-col-header="order_number"]').attributes('data-tabula-pin-edge'),
        ).toBe('start')
        expect(wrapper.find('[data-tabula-cell="notes"]').classes()).toContain('whitespace-normal')
        expect(wrapper.find('[data-tabula-cell="notes"]').classes()).toContain('break-words')
        expect(wrapper.find('[data-tabula-cell="customer"]').classes()).not.toContain(
            'whitespace-normal',
        )

        // Undo restores initial column order, unpins, restores density & wrap class with 0 GET refetches
        await wrapper.find('[data-tabula-ai-undo]').trigger('click')
        await flushPromises()

        expect(transport.getCalls).toHaveLength(0)
        const headerKeysAfterUndo = wrapper
            .findAll('th[data-tabula-col-header]')
            .map((th) => th.attributes('data-tabula-col-header'))
        expect(headerKeysAfterUndo).toEqual([
            'status',
            'order_number',
            'customer',
            'amount',
            'notes',
        ])
        expect(
            wrapper.find('th[data-tabula-col-header="order_number"]').attributes('data-tabula-pin-edge'),
        ).toBeUndefined()
        expect(wrapper.find('[data-tabula-cell="notes"]').classes()).not.toContain(
            'whitespace-normal',
        )
        expect(
            wrapper.find('[data-tabula-ai-assistant-bar] [aria-live="polite"]').text(),
        ).toBe('Undo')

        wrapper.unmount()
    })

    it('renders reset_layout chip, escapes XSS in chip labels, and cleans up localStorage wrap_modes on database-driver Undo', async () => {
        const transport = createMockTransport()
        const xss = '<img src=x onerror=alert(1)><script>window.__xss=1</script>'
        let proposal: AiQueryProposalResponse = {
            proposal_id: 'p_wrap_db_ui',
            schema_hash: 'mock-schema-hash',
            patch: {},
            ui_patch: { column_wrap: { notes: 'wrap' } },
            validated_state: createLayoutComponentPayload().state,
            applied_chips: [
                { type: 'column_wrap', key: 'notes', label: 'Wrap', value_label: xss },
            ],
            explanation: `Wrapping ${xss}`,
            confidence: 0.99,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }
        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: proposal,
        }))

        const dbPayload = createLayoutComponentPayload({
            schema: {
                name: 'orders_db_wrap_sync',
                preference_driver: 'database',
            },
        })
        const wrapper = mount(DataTable, {
            props: {
                initial: dbPayload,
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

        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('wrap notes')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await flushPromises()

        // XSS safely escaped inside bar & chip
        const bar = wrapper.find('[data-tabula-ai-assistant-bar]')
        expect(bar.text()).toContain(xss)
        expect(bar.findAll('img')).toHaveLength(0)
        expect(bar.findAll('script')).toHaveLength(0)

        // Apply wrap-only on database driver: 0 POST /set, persists columns.wrap_modes to localStorage
        await wrapper.find('[data-tabula-ai-apply]').trigger('click')
        await flushPromises()
        await nextTick()

        expect(transport.setCalls).toHaveLength(0)
        const storageKey = 'tabula:orders_db_wrap_sync:orders_db_wrap_sync:v1'
        const storedApply = parseStoredPreferences(window.localStorage.getItem(storageKey) ?? '')
        expect(storedApply?.columns?.wrap_modes).toEqual({ notes: 'wrap' })

        // Undo deletes columns.wrap_modes from localStorage with 0 POST /set
        await wrapper.find('[data-tabula-ai-undo]').trigger('click')
        await flushPromises()
        await nextTick()

        expect(transport.setCalls).toHaveLength(0)
        const storedUndoRaw = JSON.parse(window.localStorage.getItem(storageKey) ?? '{}') as {
            columns?: Record<string, unknown>
        }
        expect(storedUndoRaw.columns?.['wrap_modes']).toBeUndefined()

        // Reset layout chip renders cleanly
        proposal = {
            proposal_id: 'p_reset_ui',
            schema_hash: 'mock-schema-hash',
            patch: {},
            ui_patch: { reset_layout: true },
            validated_state: createLayoutComponentPayload().state,
            applied_chips: [
                {
                    type: 'reset_layout',
                    key: 'reset_layout',
                    label: 'Layout',
                    value_label: 'Reset to defaults',
                },
            ],
            explanation: 'Resetting column layout to defaults.',
            confidence: 0.99,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }
        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('reset layout')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await flushPromises()

        const resetChip = wrapper.find('[data-tabula-ai-proposal-chip="reset_layout:reset_layout"]')
        expect(resetChip.exists()).toBe(true)
        expect(resetChip.attributes('data-tabula-ai-chip-kind')).toBe('ui')
        expect(
            resetChip
                .findAll('span')
                .map((s) => s.text())
                .join(' '),
        ).toBe('Layout: Reset to defaults')

        wrapper.unmount()
    })

    it('re-measures virtualized rows and updates spacer geometry when column_wrap changes in TableGrid', async () => {
        const transport = createMockTransport()
        let notesWrapHeight = 48
        vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(function (
            this: HTMLElement,
        ) {
            if (this.hasAttribute('data-tabula-row') && this.hasAttribute('data-tabula-virtual-index')) {
                const notesCell = this.querySelector('[data-tabula-cell="notes"]')
                const isWrapped = notesCell?.classList.contains('whitespace-normal') ?? false
                const h = isWrapped ? notesWrapHeight : 48
                return { height: h, width: 600, top: 0, bottom: h, left: 0, right: 600 } as DOMRect
            }
            return { height: 0, width: 0, top: 0, bottom: 0, left: 0, right: 0 } as DOMRect
        })

        const proposal: AiQueryProposalResponse = {
            proposal_id: 'p_virt_wrap',
            schema_hash: 'mock-schema-hash',
            patch: {},
            ui_patch: { column_wrap: { notes: 'wrap' } },
            validated_state: createLayoutComponentPayload().state,
            applied_chips: [
                { type: 'column_wrap', key: 'notes', label: 'Wrap', value_label: 'Notes' },
            ],
            explanation: 'Wrap notes',
            confidence: 0.96,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }
        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: proposal,
        }))

        const rows = Array.from({ length: 40 }, (_, i) =>
            createTableRow({
                _key: String(i + 1),
                cells: {
                    status: 'Open',
                    order_number: `ORD-${i + 1}`,
                    customer: `Customer ${i + 1}`,
                    amount: '$100',
                    notes: `Long note row ${i + 1}`,
                },
            }),
        )

        const virtPayload = createLayoutComponentPayload({
            schema: {
                name: 'orders_virt_wrap',
                pagination_mode: 'none',
                max_height: '400px',
                virtualization: {
                    enabled: true,
                    chunk_size: 50,
                    row_height: 48,
                },
            },
            meta: {
                mode: 'none',
                total: 40,
                virtual: { offset: 0, limit: 50, total: 40 },
            },
            rows,
        })

        const wrapper = mount(DataTable, {
            props: {
                initial: virtPayload,
                transport,
                options: { syncUrl: false, httpClient: client },
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()
        await nextTick()

        const bottomSpacerBefore = Number.parseInt(
            (wrapper.find('[data-tabula-virtual-spacer="bottom"]').element as HTMLElement).style
                .height,
            10,
        )

        // Apply per-column wrap on virtualized grid -> row height expands -> bottom spacer re-measures
        notesWrapHeight = 96
        await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('wrap notes')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await flushPromises()

        await wrapper.find('[data-tabula-ai-apply]').trigger('click')
        await flushPromises()
        await new Promise((resolve) => setTimeout(resolve, 40))
        await flushPromises()

        const notesCell = wrapper.find('[data-tabula-row="1"] [data-tabula-cell="notes"]')
        expect(notesCell.classes()).toContain('whitespace-normal')
        expect(notesCell.classes()).toContain('break-words')

        const bottomSpacerAfter = Number.parseInt(
            (wrapper.find('[data-tabula-virtual-spacer="bottom"]').element as HTMLElement).style
                .height,
            10,
        )
        expect(bottomSpacerAfter).toBeGreaterThan(bottomSpacerBefore)

        // Undo reverts wrap class and re-measures spacer height back down
        await wrapper.find('[data-tabula-ai-undo]').trigger('click')
        await flushPromises()
        await new Promise((resolve) => setTimeout(resolve, 40))
        await flushPromises()

        expect(
            wrapper.find('[data-tabula-row="1"] [data-tabula-cell="notes"]').classes(),
        ).not.toContain('whitespace-normal')
        const bottomSpacerUndo = Number.parseInt(
            (wrapper.find('[data-tabula-virtual-spacer="bottom"]').element as HTMLElement).style
                .height,
            10,
        )
        expect(bottomSpacerUndo).toBeLessThan(bottomSpacerAfter)

        wrapper.unmount()
    })
})

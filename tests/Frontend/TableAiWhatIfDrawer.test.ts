import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import DataTable from '../../resources/js/components/DataTable.vue'
import TableAiWhatIfDrawer from '../../resources/js/components/TableAiWhatIfDrawer.vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import {
    TableHttpError,
    createColumnSchema,
    createFilterSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import type { TableHttpClient, TableHttpRequest, TableHttpResponse } from '../../resources/js/types/transport'
import type { AiWhatIfSimulationResponse } from '../../resources/js/types/wire'
import { defineComponent, h } from 'vue'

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

function createWhatIfTablePayload(overrides?: Parameters<typeof createTablePayload>[0]) {
    return createTablePayload({
        ...overrides,
        schema: {
            name: 'orders_what_if',
            command_palette: true,
            capabilities: {
                batch_cell_editing: true,
                ai_what_if_simulation: true,
                ...(overrides?.schema?.capabilities ?? {}),
            },
            ai: {
                query: false,
                summarize: false,
                import_assist: false,
                what_if_simulation: true,
                max_prompt_length: 120,
                merge_mode: 'merge',
                example_prompts: [],
                what_if_example_prompts: [
                    '10% discount on Enterprise orders',
                    'Add $5 shipping fee to pending orders',
                ],
                allow_row_sample: false,
                ...(overrides?.schema?.ai ?? {}),
            },
            ...(overrides?.schema ?? {}),
        },
        columns: overrides?.columns ?? [
            createColumnSchema({ key: 'id', label: 'ID', sortable: true }),
            createColumnSchema({ key: 'total_cents', label: 'Total', sortable: true }),
        ],
        filters: overrides?.filters ?? [
            createFilterSchema({
                key: 'plan',
                label: 'Plan',
                type: 'select',
                options: [{ value: 'enterprise', label: 'Enterprise' }],
            }),
        ],
        rows: overrides?.rows ?? [
            createTableRow({ _key: '1', cells: { id: 1, total_cents: 10000 } }),
        ],
    })
}

function createMultiCurrencyResponse(
    overrides?: Partial<AiWhatIfSimulationResponse>,
): AiWhatIfSimulationResponse {
    return {
        simulation_id: 'sim_01MULTI',
        read_only: true,
        target_column: 'total_cents',
        target_column_label: 'Total',
        target_kind: 'money',
        target_format: {
            in_cents: true,
            decimals: 2,
            prefix: null,
            suffix: null,
            unit: null,
            locale: null,
        },
        spec: {
            target_column: 'total_cents',
            operation: 'discount_percent',
            value: 10,
            clamp_min: null,
            clamp_max: null,
            scope_application: 'active_view',
            scope_patch: { filters: { plan: 'enterprise' } },
            scope_chips: [
                { type: 'filter', key: 'plan', label: 'Plan', value_label: 'Enterprise' },
            ],
            group_by: 'region',
            available_dimensions: [
                { key: 'region', label: 'Region' },
                { key: 'status', label: 'Status' },
            ],
        },
        multi_currency: true,
        combined_total_omitted_reason: 'heterogeneous_currencies',
        summary: null,
        currencies: [
            {
                currency: 'USD',
                exponent: 2,
                in_cents: true,
                total_rows: 150,
                affected_rows: 60,
                unaffected_rows: 90,
                null_target_rows: 2,
                overall: {
                    before: '100000.00',
                    after: '94000.00',
                    delta: '-6000.00',
                    delta_percent: -6.0,
                    before_raw: 10000000,
                    after_raw: 9400000,
                    delta_raw: -600000,
                },
                affected_subset: {
                    before: '60000.00',
                    after: '54000.00',
                    delta: '-6000.00',
                    delta_percent: -10.0,
                    before_raw: 6000000,
                    after_raw: 5400000,
                    delta_raw: -600000,
                },
                groups: [
                    {
                        key: 'na',
                        label: 'North America',
                        is_other: false,
                        total_rows: 100,
                        affected_rows: 45,
                        unaffected_rows: 55,
                        overall: {
                            before: '70000.00',
                            after: '65500.00',
                            delta: '-4500.00',
                            delta_percent: -6.43,
                            before_raw: 7000000,
                            after_raw: 6550000,
                            delta_raw: -450000,
                        },
                        affected_subset: {
                            before: '45000.00',
                            after: '40500.00',
                            delta: '-4500.00',
                            delta_percent: -10.0,
                            before_raw: 4500000,
                            after_raw: 4050000,
                            delta_raw: -450000,
                        },
                    },
                    {
                        key: '__tabula_other__',
                        label: 'Other',
                        is_other: true,
                        total_rows: 50,
                        affected_rows: 15,
                        unaffected_rows: 35,
                        overall: {
                            before: '30000.00',
                            after: '28500.00',
                            delta: '-1500.00',
                            delta_percent: -5.0,
                            before_raw: 3000000,
                            after_raw: 2850000,
                            delta_raw: -150000,
                        },
                        affected_subset: {
                            before: '15000.00',
                            after: '13500.00',
                            delta: '-1500.00',
                            delta_percent: -10.0,
                            before_raw: 1500000,
                            after_raw: 1350000,
                            delta_raw: -150000,
                        },
                    },
                ],
            },
            {
                currency: 'JPY',
                exponent: 0,
                in_cents: true,
                total_rows: 40,
                affected_rows: 15,
                unaffected_rows: 25,
                null_target_rows: 0,
                overall: {
                    before: '2000000',
                    after: '1925000',
                    delta: '-75000',
                    delta_percent: -3.75,
                    before_raw: 2000000,
                    after_raw: 1925000,
                    delta_raw: -75000,
                },
                affected_subset: {
                    before: '750000',
                    after: '675000',
                    delta: '-75000',
                    delta_percent: -10.0,
                    before_raw: 750000,
                    after_raw: 675000,
                    delta_raw: -75000,
                },
                groups: [],
            },
        ],
        group_by: { key: 'region', label: 'Region' },
        truncated: false,
        evaluated_rows: 190,
        truncation_cap: null,
        execution_mode: 'sql',
        scenario_label: '10% discount on Enterprise orders',
        explanation: 'Applies a 10% discount to Total for Enterprise orders.',
        confidence: 0.96,
        ambiguities: [],
        dropped_fields: [],
        handoffs: {
            filter_view: { available: true },
            batch_edit: { available: false, prompt: null, reason_unavailable: 'not_enabled' },
            bulk_action: { available: false, prompt: null, reason_unavailable: 'not_enabled' },
        },
        cached: false,
        computed_at: '2026-12-09T01:20:00Z',
        ...overrides,
    }
}

describe('TableAiWhatIfDrawer', () => {
    beforeEach(() => {
        window.history.replaceState(null, '', '/')
    })

    it('renders read-only badge, example pills, multi-currency cards without combined total, breakdown with Other, and tweak recalculation', async () => {
        const transport = createMockTransport()
        const initialRes = createMultiCurrencyResponse({
            truncated: true,
            truncation_cap: 25000,
            ambiguities: ['Assumed standard Enterprise plan'],
            dropped_fields: ['secret_cost'],
        })
        const recalculatedRes = createMultiCurrencyResponse({
            scenario_label: '15% discount on Enterprise orders',
            spec: {
                ...initialRes.spec,
                value: 15,
                group_by: 'status',
            },
            group_by: { key: 'status', label: 'Status' },
        })

        let callCount = 0
        const { client, calls } = createStubHttpClient(() => {
            callCount++
            return {
                status: 200,
                headers: {},
                data: callCount === 1 ? initialRes : recalculatedRes,
            }
        })

        const payload = createWhatIfTablePayload()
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

        const trigger = wrapper.find('[data-tabula-ai-what-if-trigger]')
        expect(trigger.exists()).toBe(true)
        ;(trigger.element as HTMLElement).focus()
        await trigger.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const drawer = wrapper.find('[data-tabula-ai-what-if-drawer]')
        expect(drawer.exists()).toBe(true)
        expect(drawer.attributes('role')).toBe('dialog')
        expect(drawer.attributes('aria-modal')).toBe('true')
        expect(drawer.attributes('aria-labelledby')).toBe('tabula-ai-what-if-title')
        expect(drawer.element.contains(document.activeElement)).toBe(true)

        expect(wrapper.find('[data-tabula-ai-what-if-live]').attributes('aria-live')).toBe('polite')
        expect(wrapper.find('[data-tabula-ai-what-if-readonly-badge]').text()).toContain(
            'Read-only preview — 0 rows modified, 0 raw rows sent',
        )

        const promptInput = wrapper.find<HTMLInputElement>('[data-tabula-ai-what-if-prompt-input]')
        expect(promptInput.attributes('maxlength')).toBe('120')
        expect(wrapper.find('[data-tabula-ai-what-if-char-count]').text()).toBe('0/120')

        // Example pills
        const examples = wrapper.findAll('[data-tabula-ai-what-if-example]')
        expect(examples).toHaveLength(2)
        await examples[0]!.trigger('click')
        await flushPromises()

        expect(calls).toHaveLength(1)
        expect(calls[0]?.url).toBe('/tabula/test-table/ai/what-if')

        // Truncated & dropped/ambiguities banners
        expect(wrapper.find('[data-tabula-ai-what-if-truncated-warning]').text()).toContain('25000')
        expect(drawer.text()).toContain('secret_cost')
        expect(drawer.text()).toContain('Assumed standard Enterprise plan')

        // Multi-currency notice & per-currency cards (never summed together)
        expect(wrapper.find('[data-tabula-ai-what-if-multi-currency-notice]').text()).toContain(
            'Grouped by currency — totals are never summed across different currencies.',
        )
        const cards = wrapper.findAll('[data-tabula-ai-what-if-currency-card]')
        expect(cards).toHaveLength(2)
        expect(cards[0]!.text()).toContain('$100,000.00')
        expect(cards[0]!.text()).toContain('$94,000.00')
        expect(cards[0]!.text()).toContain('-$6,000.00')
        expect(cards[0]!.text()).toContain('2 null')
        expect(cards[1]!.text()).toContain('¥2,000,000')
        expect(cards[1]!.text()).toContain('¥1,925,000')
        // Verify no naive sum (100000 + 2000000 = 2,100,000) ever appears
        expect(drawer.text()).not.toContain('2,100,000')

        // Dimension breakdown table including Other bucket without duplicate "Other Other"
        const breakdownTable = wrapper.find('[data-tabula-ai-what-if-breakdown-table]')
        expect(breakdownTable.exists()).toBe(true)
        const otherRow = wrapper.find('[data-tabula-ai-what-if-group-row="__tabula_other__"]')
        expect(otherRow.exists()).toBe(true)
        expect(otherRow.text()).toContain('Other')
        expect(otherRow.text()).not.toContain('Other Other')

        // Handoff buttons hidden when unavailable
        expect(wrapper.find('[data-tabula-ai-what-if-apply-scope]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-ai-what-if-handoff-batch-edit]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-ai-what-if-handoff-bulk-action]').exists()).toBe(false)

        // Tweak operand + group_by and Recalculate -> sends spec_override without prompt
        const valueInput = wrapper.find('[data-tabula-ai-what-if-value-input]')
        const groupSelect = wrapper.find('[data-tabula-ai-what-if-group-select]')
        await valueInput.setValue('15')
        await groupSelect.setValue('status')
        await wrapper.find('[data-tabula-ai-what-if-tweak-bar]').trigger('submit')
        await flushPromises()

        expect(calls).toHaveLength(2)
        expect(calls[1]?.body).toMatchObject({
            spec_override: {
                target_column: 'total_cents',
                operation: 'discount_percent',
                value: 15,
                group_by: 'status',
            },
        })
        expect((calls[1]?.body as Record<string, unknown>)['prompt']).toBeUndefined()
        expect(drawer.text()).toContain('15% discount on Enterprise orders')

        // Apply scope read-only -> filters table and allows Undo inside drawer
        await wrapper.find('[data-tabula-ai-what-if-apply-scope]').trigger('click')
        await flushPromises()
        expect(transport.getCalls.at(-1)?.state.filters).toEqual({ plan: 'enterprise' })
        expect(transport.setCalls).toHaveLength(0)
        expect(transport.actionCalls).toHaveLength(0)

        await wrapper.find('[data-tabula-ai-what-if-undo]').trigger('click')
        await flushPromises()
        expect(transport.getCalls.at(-1)?.state.filters).toEqual({})

        // Escape closes drawer and restores focus to trigger
        await wrapper.find('[data-tabula-ai-what-if-backdrop]').trigger('keydown.escape')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-what-if-drawer]').exists()).toBe(false)
        expect(document.activeElement).toBe(trigger.element)

        wrapper.unmount()
    })

    it('renders numeric target formatting, zero-before delta_percent null safety, and conditional handoffs without mutating directly', async () => {
        const transport = createMockTransport()
        const numericBucket = {
            currency: null,
            exponent: 0,
            in_cents: false,
            total_rows: 10,
            affected_rows: 10,
            unaffected_rows: 0,
            null_target_rows: 0,
            overall: {
                before: '0',
                after: '50',
                delta: '50',
                delta_percent: null,
                before_raw: 0,
                after_raw: 50,
                delta_raw: 50,
            },
            affected_subset: {
                before: '0',
                after: '50',
                delta: '50',
                delta_percent: null,
                before_raw: 0,
                after_raw: 50,
                delta_raw: 50,
            },
            groups: [],
        }

        const response = createMultiCurrencyResponse({
            target_column: 'quantity',
            target_column_label: 'Quantity',
            target_kind: 'number',
            target_format: {
                in_cents: false,
                decimals: 1,
                prefix: null,
                suffix: null,
                unit: 'hrs',
                locale: 'en',
            },
            spec: {
                target_column: 'quantity',
                operation: 'add_constant',
                value: 5,
                clamp_min: null,
                clamp_max: null,
                scope_application: 'active_view',
                scope_patch: { filters: { plan: 'enterprise' } },
                scope_chips: [],
                group_by: null,
                available_dimensions: [],
            },
            multi_currency: false,
            combined_total_omitted_reason: null,
            summary: numericBucket,
            currencies: [numericBucket],
            group_by: null,
            handoffs: {
                filter_view: { available: true },
                batch_edit: { available: true, prompt: 'Add 5 hrs to Quantity' },
                bulk_action: { available: true, prompt: 'Run bulk update' },
            },
        })

        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: response,
        }))

        const payload = createWhatIfTablePayload()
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

        await wrapper.find('[data-tabula-ai-what-if-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-what-if-prompt-input]').setValue('Add 5 hrs')
        await wrapper.find('[data-tabula-ai-what-if-drawer] form').trigger('submit')
        await flushPromises()

        // No multi-currency banner & no group select when available_dimensions is empty
        expect(wrapper.find('[data-tabula-ai-what-if-multi-currency-notice]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-ai-what-if-group-select]').exists()).toBe(false)

        const card = wrapper.find('[data-tabula-ai-what-if-currency-card="numeric"]')
        expect(card.exists()).toBe(true)
        expect(card.text()).toContain('0.0 hrs')
        expect(card.text()).toContain('50.0 hrs')
        expect(card.text()).toContain('+50.0 hrs')
        expect(card.text()).toContain('—')

        // Both handoff buttons visible when available === true
        const batchBtn = wrapper.find('[data-tabula-ai-what-if-handoff-batch-edit]')
        const bulkBtn = wrapper.find('[data-tabula-ai-what-if-handoff-bulk-action]')
        expect(batchBtn.exists()).toBe(true)
        expect(bulkBtn.exists()).toBe(true)

        // Clicking bulk action handoff closes drawer & filters view without calling POST /action directly
        await bulkBtn.trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-what-if-drawer]').exists()).toBe(false)
        expect(transport.actionCalls).toHaveLength(0)

        // Re-open via command palette 'ai:what-if', then click batch edit handoff -> opens batch edit mode, zero direct POST /set
        await wrapper.find('[data-tabula-command-palette-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        const cmdItem = wrapper.find('[data-tabula-command-item="ai:what-if"]')
        expect(cmdItem.exists()).toBe(true)
        expect(cmdItem.text()).toContain('Run AI What-If simulation')
        await cmdItem.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-what-if-drawer]').exists()).toBe(true)

        await wrapper.find('[data-tabula-ai-what-if-handoff-batch-edit]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(wrapper.find('[data-tabula-batch-bar]').exists()).toBe(true)
        expect(transport.setCalls).toHaveLength(0)
        expect(transport.actionCalls).toHaveLength(0)

        wrapper.unmount()
    })

    it('supports cancelling an in-flight simulation from the drawer cancel button', async () => {
        const transport = createMockTransport()
        let capturedSignal: AbortSignal | undefined
        const { client } = createStubHttpClient((req) => {
            capturedSignal = req.signal
            return new Promise((_resolve, reject) => {
                req.signal?.addEventListener(
                    'abort',
                    () => reject(new DOMException('Aborted', 'AbortError')),
                    { once: true },
                )
            })
        })

        const payload = createWhatIfTablePayload()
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

        await wrapper.find('[data-tabula-ai-what-if-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-what-if-prompt-input]').setValue('10% discount')
        await wrapper.find('[data-tabula-ai-what-if-drawer] form').trigger('submit')
        await flushPromises()

        expect(wrapper.find('[data-tabula-ai-what-if-loading]').exists()).toBe(true)
        const cancelBtn = wrapper.find('[data-tabula-ai-what-if-cancel]')
        expect(cancelBtn.exists()).toBe(true)
        expect(capturedSignal?.aborted).toBe(false)

        await cancelBtn.trigger('click')
        await flushPromises()

        expect(capturedSignal?.aborted).toBe(true)
        expect(wrapper.find('[data-tabula-ai-what-if-loading]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-ai-what-if-submit]').exists()).toBe(true)

        wrapper.unmount()
    })

    it('emits handoff events cleanly when mounted standalone and escapes XSS payloads in results and errors', async () => {
        const transport = createMockTransport()
        const xss = '<img src=x onerror=alert(1)><script>window.__whatIfXss=1</script>'
        let shouldFail = false

        const { client } = createStubHttpClient(() => {
            if (shouldFail) {
                return Promise.reject(
                    new TableHttpError({
                        message: `Error: ${xss}`,
                        status: 422,
                        code: 'ai_simulation_invalid_target',
                        detail: xss,
                    }),
                )
            }
            return Promise.resolve({
                status: 200,
                headers: {},
                data: createMultiCurrencyResponse({
                    scenario_label: xss,
                    explanation: xss,
                    ambiguities: [xss],
                    handoffs: {
                        filter_view: { available: true },
                        batch_edit: { available: true, prompt: 'Stage edit' },
                        bulk_action: { available: true, prompt: 'Run bulk' },
                    },
                }),
            })
        })

        const payload = createWhatIfTablePayload()
        let table!: ReturnType<typeof useServerTable>
        const Harness = defineComponent({
            setup() {
                table = useServerTable(payload, {
                    transport,
                    httpClient: client,
                    syncUrl: false,
                })
                return () =>
                    h(TableAiWhatIfDrawer, {
                        table,
                        open: true,
                        ui: { aiWhatIfDrawer: 'custom-what-if-drawer' },
                    })
            },
        })

        const wrapper = mount(Harness, { attachTo: document.body })
        await table.ai.submitWhatIfSimulation('10% discount')
        await flushPromises()

        const drawerComp = wrapper.findComponent(TableAiWhatIfDrawer)
        const drawerEl = wrapper.find('[data-tabula-ai-what-if-drawer]')
        expect(drawerEl.classes()).toContain('custom-what-if-drawer')
        expect(drawerEl.text()).toContain(xss)
        expect(drawerEl.findAll('img')).toHaveLength(0)
        expect(drawerEl.findAll('script')).toHaveLength(0)

        await wrapper.find('[data-tabula-ai-what-if-handoff-batch-edit]').trigger('click')
        await wrapper.find('[data-tabula-ai-what-if-handoff-bulk-action]').trigger('click')
        expect(drawerComp.emitted('handoff-batch-edit')?.[0]).toEqual([
            {
                prompt: 'Stage edit',
                spec: table.ai.whatIfResult.value?.spec,
            },
        ])
        expect(drawerComp.emitted('handoff-bulk-action')?.[0]).toEqual([
            {
                prompt: 'Run bulk',
                spec: table.ai.whatIfResult.value?.spec,
            },
        ])

        // Error XSS escaping
        shouldFail = true
        await table.ai.submitWhatIfSimulation('broken')
        await flushPromises()
        const errEl = wrapper.find('[data-tabula-ai-what-if-error]')
        expect(errEl.text()).toContain(xss)
        expect(wrapper.find('[data-tabula-ai-what-if-error-detail]').text()).toBe(xss)
        expect(errEl.findAll('img')).toHaveLength(0)
        expect(errEl.findAll('script')).toHaveLength(0)

        wrapper.unmount()
    })
})

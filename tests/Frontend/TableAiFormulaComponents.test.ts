import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, type EffectScope } from 'vue'
import DataTable from '../../resources/js/components/DataTable.vue'
import TableAiFormulaModal from '../../resources/js/components/TableAiFormulaModal.vue'
import TableAiFormulaPrompt from '../../resources/js/components/TableAiFormulaPrompt.vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import {
    TableHttpError,
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import type { TableHttpClient, TableHttpRequest, TableHttpResponse } from '../../resources/js/types/transport'
import type { AiFormulaProposalResponse } from '../../resources/js/types/wire'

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

function createDeferred<T>() {
    let resolveFn!: (value: T) => void
    let rejectFn!: (reason?: unknown) => void
    const promise = new Promise<T>((resolve, reject) => {
        resolveFn = resolve
        rejectFn = reject
    })
    return { promise, resolve: resolveFn, reject: rejectFn }
}

function createFormulaProposal(
    overrides: Partial<AiFormulaProposalResponse> = {},
): AiFormulaProposalResponse {
    return {
        proposal_id: '01JQX7W2B9V8K4M5N6P7Q8R9ST',
        label: 'Average Price per Item',
        expression: 'ROUND(IF(quantity > 0, total_price / quantity, NULL), 2)',
        format: 'money',
        decimals: 2,
        currency_code: 'USD',
        prefix: null,
        suffix: '/unit',
        sql_sortable: true,
        sql_compilable: true,
        sql_non_compilable_reason: null,
        referenced_columns: ['quantity', 'total_price'],
        explanation: 'Divides total_price by quantity when positive, rounded to 2 decimals.',
        confidence: 0.96,
        ambiguities: [],
        warnings: [],
        preview_rows: [
            {
                row_key: '1042',
                inputs: { quantity: 5, total_price: 249.5 },
                value: 49.9,
                formatted: '$49.90/unit',
            },
            {
                row_key: '1043',
                inputs: { quantity: 0, total_price: 0 },
                value: null,
                formatted: null,
            },
        ],
        cached: false,
        schema_hash: 'mock-schema-hash',
        ...overrides,
    }
}

function createFormulaAiPayload(overrides?: Parameters<typeof createTablePayload>[0]) {
    return createTablePayload({
        ...overrides,
        schema: {
            name: 'orders_formula',
            command_palette: true,
            capabilities: {
                formula_columns_manage: true,
                ai_query: true,
                ai_formula_columns: true,
                ...(overrides?.schema?.capabilities ?? {}),
            },
            ai: {
                query: true,
                summarize: false,
                import_assist: false,
                formula_columns: true,
                max_prompt_length: 200,
                merge_mode: 'merge',
                example_prompts: ['Paid orders'],
                formula_example_prompts: ['Average price per item in USD'],
                allow_row_sample: false,
                ...(overrides?.schema?.ai ?? {}),
            },
            formulas: overrides?.schema?.formulas ?? {
                max_columns: 5,
                max_expression_length: 1024,
                allow_sql_sort: true,
                referenceable_columns: [
                    {
                        key: 'quantity',
                        label: 'Item Qty',
                        value_type: 'number',
                        sql_compilable: true,
                    },
                    {
                        key: 'total_price',
                        label: 'Total Price (USD)',
                        value_type: 'money',
                        sql_compilable: true,
                    },
                ],
                functions: [
                    {
                        name: 'IF',
                        signature: 'IF(cond, a, b)',
                        description: 'Conditional branch',
                        sql_compilable: true,
                    },
                ],
                definitions: [],
            },
            ...(overrides?.schema ?? {}),
        },
        columns: overrides?.columns ?? [
            createColumnSchema({ key: 'id', label: 'ID', sortable: true }),
            createColumnSchema({ key: 'quantity', label: 'Quantity', sortable: true }),
            createColumnSchema({ key: 'total_price', label: 'Total Price', sortable: true }),
        ],
        rows: overrides?.rows ?? [
            createTableRow({ _key: '1042', cells: { id: 1042, quantity: 5, total_price: 249.5 } }),
            createTableRow({ _key: '1043', cells: { id: 1043, quantity: 0, total_price: 0 } }),
        ],
    })
}

describe('AI Formula Authoring Components', () => {
    const activeScopes: EffectScope[] = []

    function createScopedTable(
        ...args: Parameters<typeof useServerTable>
    ): ReturnType<typeof useServerTable> {
        const scope = effectScope()
        activeScopes.push(scope)
        let instance!: ReturnType<typeof useServerTable>
        scope.run(() => {
            instance = useServerTable(...args)
        })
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

    it('hides mode switch, formula trigger, and formula command when ai_formula_columns is falsy', async () => {
        const transport = createMockTransport()
        const payload = createFormulaAiPayload({
            schema: {
                capabilities: {
                    formula_columns_manage: false,
                    ai_query: true,
                    ai_formula_columns: false,
                },
                ai: {
                    query: true,
                    summarize: false,
                    import_assist: false,
                    formula_columns: false,
                    max_prompt_length: 200,
                    merge_mode: 'merge',
                    example_prompts: ['Paid orders'],
                    allow_row_sample: false,
                },
            },
            endpoints: { ai_formula: null },
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find('[data-tabula-ai-formula-trigger]').exists()).toBe(false)
        await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find('[data-tabula-ai-assistant-bar]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-ai-mode]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-formula-modal]').exists()).toBe(false)

        await wrapper.find('[data-tabula-command-palette-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(wrapper.find('[data-tabula-command-item="ai:query"]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-command-item="ai:formula"]').exists()).toBe(false)

        wrapper.unmount()
    })

    it('switches TableAiAssistantBar to formula mode, shows loading/error, opens lazy modal on 200, and leaves query state untouched', async () => {
        const transport = createMockTransport()
        const deferred = createDeferred<TableHttpResponse<AiFormulaProposalResponse>>()
        let failNext = true

        const { client, calls } = createStubHttpClient(() => {
            if (failNext) {
                return Promise.reject(
                    new TableHttpError({
                        message: 'The suggested formula references a column that is not available for formulas.',
                        status: 422,
                        code: 'ai_formula_invalid',
                    }),
                )
            }
            return deferred.promise
        })

        const payload = createFormulaAiPayload({
            state: {
                search: 'alice',
                filters: { status: 'paid' },
                sort: [{ column: 'quantity', direction: 'desc' }],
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

        // Command palette includes ai:formula and opens assistant bar in formula mode
        await wrapper.find('[data-tabula-command-palette-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        const formulaCmd = wrapper.find('[data-tabula-command-item="ai:formula"]')
        expect(formulaCmd.exists()).toBe(true)
        await formulaCmd.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-assistant-bar]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-ai-mode]').attributes('data-tabula-ai-mode')).toBe('formula')

        // Switching back to query mode and then to formula mode preserves mode switching
        await wrapper.find('[data-tabula-ai-mode-option="query"]').trigger('click')
        expect(wrapper.find('[data-tabula-ai-mode]').attributes('data-tabula-ai-mode')).toBe('query')
        await wrapper.find('[data-tabula-ai-mode-option="formula"]').trigger('click')
        expect(wrapper.find('[data-tabula-ai-mode]').attributes('data-tabula-ai-mode')).toBe('formula')

        // Example prompt pill switches to formula_example_prompts
        expect(wrapper.find('[data-tabula-ai-example-prompt]').text()).toBe(
            'Average price per item in USD',
        )

        // Error surfaces inside data-tabula-ai-formula-error
        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('use secret column')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-formula-error]').text()).toContain(
            'The suggested formula references a column that is not available for formulas.',
        )
        expect(wrapper.find('[data-tabula-formula-modal]').exists()).toBe(false)

        // Next request shows aria-busy="true" while pending, then opens lazy modal on 200
        failNext = false
        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('average price per item')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        expect(wrapper.find('[data-tabula-ai-assistant-bar]').attributes('aria-busy')).toBe('true')

        const proposal = createFormulaProposal()
        deferred.resolve({ status: 200, headers: {}, data: proposal })
        await flushPromises()
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(calls.at(-1)?.url).toBe('/tabula/test-table/ai/formula')
        expect(wrapper.find('[data-tabula-ai-assistant-bar]').attributes('aria-busy')).toBeUndefined()
        // Query state and POST /set were not touched
        expect(transport.getCalls).toHaveLength(0)
        expect(transport.setCalls).toHaveLength(0)

        const modal = wrapper.find('[data-tabula-formula-modal]')
        expect(modal.exists()).toBe(true)
        expect(wrapper.find<HTMLInputElement>('[data-tabula-formula-label]').element.value).toBe(
            'Average Price per Item',
        )
        expect(wrapper.find<HTMLTextAreaElement>('[data-tabula-formula-editor]').element.value).toBe(
            proposal.expression,
        )

        // Save submits save_formula_column to POST /set and refreshes schema/rows/summaries
        await wrapper.find('[data-tabula-formula-save]').trigger('click')
        await flushPromises()

        expect(transport.setCalls).toHaveLength(1)
        expect(transport.setCalls[0]?.payload).toEqual({
            operation: 'save_formula_column',
            label: 'Average Price per Item',
            expression: proposal.expression,
            format: 'money',
            decimals: 2,
            currency: 'USD',
            currency_code: 'USD',
            prefix: null,
            suffix: '/unit',
            sql_sortable: true,
        })
        expect(transport.refreshCalls.at(-1)).toEqual({
            forceWriteConnection: true,
            include: ['schema', 'rows', 'summaries'],
        })
        expect(wrapper.find('[data-tabula-formula-modal]').exists()).toBe(false)

        wrapper.unmount()
    })

    it('renders data-tabula-ai-formula-trigger when !canQuery && canAuthorFormula and restores focus on Escape', async () => {
        const transport = createMockTransport()
        const payload = createFormulaAiPayload({
            schema: {
                capabilities: {
                    formula_columns_manage: true,
                    ai_query: false,
                    ai_formula_columns: true,
                },
                ai: {
                    query: false,
                    summarize: false,
                    import_assist: false,
                    formula_columns: true,
                    max_prompt_length: 200,
                    merge_mode: 'merge',
                    example_prompts: [],
                    formula_example_prompts: ['Margin %'],
                    allow_row_sample: false,
                },
            },
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find('[data-tabula-ai-query-trigger]').exists()).toBe(false)
        const trigger = wrapper.find('[data-tabula-ai-formula-trigger]')
        expect(trigger.exists()).toBe(true)
        ;(trigger.element as HTMLElement).focus()
        await trigger.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const bar = wrapper.find('[data-tabula-ai-assistant-bar]')
        expect(bar.exists()).toBe(true)
        expect(wrapper.find('[data-tabula-ai-mode]').attributes('data-tabula-ai-mode')).toBe('formula')
        expect(wrapper.find('[data-tabula-ai-mode-option="query"]').exists()).toBe(false)

        await bar.trigger('keydown.escape')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-assistant-bar]').exists()).toBe(false)
        expect(document.activeElement).toBe(trigger.element)

        wrapper.unmount()
    })

    it('pre-fills TableAiFormulaModal, resolves preview headers, detects manual edits, enforces SQL/max_columns guards, and discards on Cancel/Escape', async () => {
        const transport = createMockTransport()
        const payload = createFormulaAiPayload()
        const table = createScopedTable(payload, { transport, syncUrl: false })

        const proposal = createFormulaProposal({
            sql_sortable: false,
            sql_compilable: false,
            sql_non_compilable_reason: 'References EAV custom field.',
            warnings: ['SQL sorting disabled for this column.'],
            ambiguities: ['Assumed USD currency.'],
        })

        const wrapper = mount(TableAiFormulaModal, {
            props: {
                table,
                open: true,
                initialProposal: proposal,
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        const modal = wrapper.find('[data-tabula-formula-modal]')
        expect(modal.exists()).toBe(true)
        const dialog = modal.find('[role="dialog"]')
        expect(dialog.attributes('aria-modal')).toBe('true')
        expect(dialog.element.contains(document.activeElement)).toBe(true)
        expect(modal.text()).toContain('AI proposed formula ready for review')

        expect(wrapper.find('[data-tabula-ai-formula-explanation]').text()).toContain(
            proposal.explanation,
        )
        expect(wrapper.find('[data-tabula-ai-formula-warnings]').text()).toContain(
            'SQL sorting disabled for this column.',
        )
        expect(wrapper.find('[data-tabula-ai-formula-warnings]').text()).toContain(
            'Assumed USD currency.',
        )

        // Preview table resolves labels from schema.formulas.referenceable_columns
        const preview = wrapper.find('[data-tabula-ai-formula-preview]')
        expect(preview.text()).toContain('Item Qty')
        expect(preview.text()).toContain('Total Price (USD)')
        expect(preview.find('[data-tabula-ai-formula-preview-row="1042"]').text()).toContain('$49.90/unit')
        expect(preview.find('[data-tabula-ai-formula-preview-row="1043"]').text()).toContain('—')

        // SQL sortable checkbox disabled when sql_compilable is false
        const sqlCheckbox = wrapper.find<HTMLInputElement>('[data-tabula-formula-sql-sortable]')
        expect(sqlCheckbox.element.disabled).toBe(true)
        expect(sqlCheckbox.element.checked).toBe(false)

        // Manual modification shows modified indicator
        expect(wrapper.find('[data-tabula-ai-formula-modified]').exists()).toBe(false)
        await wrapper.find('[data-tabula-formula-editor]').setValue('total_price / 2')
        expect(wrapper.find('[data-tabula-ai-formula-modified]').exists()).toBe(true)

        // Cancel emits close without calling POST /set
        await wrapper.find('[data-tabula-formula-cancel]').trigger('click')
        expect(wrapper.emitted('close')).toHaveLength(1)
        expect(transport.setCalls).toHaveLength(0)

        // Escape also emits close without calling POST /set
        await modal.trigger('keydown.escape')
        expect(wrapper.emitted('close')).toHaveLength(2)
        expect(transport.setCalls).toHaveLength(0)

        wrapper.unmount()
    })

    it('supports Refine with AI sending existing_formula, disables Save at max_columns, and keeps modal open on Save error', async () => {
        const transport = createMockTransport()
        const refinedProposal = createFormulaProposal({
            proposal_id: 'refined_1',
            label: 'Rounded Margin',
            expression: 'ROUND(total_price - quantity, 0)',
            format: 'money',
            decimals: 0,
            currency_code: 'EUR',
            prefix: '~',
            suffix: null,
        })

        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: refinedProposal,
        }))

        const payload = createFormulaAiPayload()
        const table = createScopedTable(payload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        const wrapper = mount(TableAiFormulaModal, {
            props: {
                table,
                open: true,
                initialProposal: createFormulaProposal(),
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-formula-label]').setValue('Custom Draft Label')
        await wrapper.find('[data-tabula-ai-formula-input]').setValue('Format as EUR with 0 decimals')
        await wrapper.find('[data-tabula-ai-formula-prompt] form').trigger('submit')
        await flushPromises()

        expect(calls).toHaveLength(1)
        expect(calls[0]?.body).toMatchObject({
            prompt: 'Format as EUR with 0 decimals',
            existing_formula: {
                label: 'Custom Draft Label',
                expression: 'ROUND(IF(quantity > 0, total_price / quantity, NULL), 2)',
                format: 'money',
                decimals: 2,
                currency_code: 'USD',
                suffix: '/unit',
                sql_sortable: true,
            },
        })

        expect(wrapper.find<HTMLInputElement>('[data-tabula-formula-label]').element.value).toBe(
            'Rounded Margin',
        )
        expect(wrapper.find<HTMLInputElement>('[data-tabula-formula-currency]').element.value).toBe(
            'EUR',
        )
        expect(wrapper.find<HTMLInputElement>('[data-tabula-formula-prefix]').element.value).toBe('~')

        // Keep modal open when POST /set fails
        transport.enqueueSetResponse(
            new TableHttpError({
                message: 'Invalid expression on save',
                status: 422,
                errors: { expression: ['Invalid expression on save'] },
            }),
        )
        await wrapper.find('[data-tabula-formula-save]').trigger('click')
        await flushPromises()

        expect(wrapper.emitted('saved')).toBeUndefined()
        expect(wrapper.emitted('close')).toBeUndefined()
        expect(wrapper.find('[data-tabula-ai-formula-error]').text()).toContain(
            'Invalid expression on save',
        )

        wrapper.unmount()

        // Disables Save when at max_columns
        const maxPayload = createFormulaAiPayload({
            schema: {
                formulas: {
                    max_columns: 1,
                    max_expression_length: 1024,
                    allow_sql_sort: true,
                    referenceable_columns: [],
                    functions: [],
                    definitions: [
                        {
                            id: 'f1',
                            key: 'existing',
                            label: 'Existing',
                            expression: 'quantity',
                            format: 'number',
                            sql_sortable: true,
                            can_edit: true,
                            can_delete: true,
                        },
                    ],
                },
            },
        })
        const maxTable = createScopedTable(maxPayload, { transport, syncUrl: false })
        const maxWrapper = mount(TableAiFormulaModal, {
            props: {
                table: maxTable,
                open: true,
                initialProposal: createFormulaProposal(),
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(
            maxWrapper.find<HTMLButtonElement>('[data-tabula-formula-save]').element.disabled,
        ).toBe(true)
        maxWrapper.unmount()

        // Updating an existing formula submits update_formula_column with formula_id even at max_columns
        const editWrapper = mount(TableAiFormulaModal, {
            props: {
                table: maxTable,
                open: true,
                formulaId: 'f1',
                initialProposal: createFormulaProposal(),
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()
        const editSaveBtn = editWrapper.find<HTMLButtonElement>('[data-tabula-formula-save]')
        expect(editSaveBtn.element.disabled).toBe(false)
        await editSaveBtn.trigger('click')
        await flushPromises()
        expect(transport.setCalls.at(-1)?.payload).toMatchObject({
            operation: 'update_formula_column',
            formula_id: 'f1',
            label: 'Average Price per Item',
        })
        editWrapper.unmount()
    })

    it('escapes all XSS payloads in proposal fields, warnings, preview table, and errors, and handles empty preview rows', async () => {
        const transport = createMockTransport()
        const xss = '<img src=x onerror=alert(1)><script>window.__formulaXss=1</script>'
        const { client } = createStubHttpClient(() =>
            Promise.reject(
                new TableHttpError({
                    message: `Err: ${xss}`,
                    status: 422,
                    code: 'ai_formula_invalid',
                }),
            ),
        )

        const payload = createFormulaAiPayload({
            schema: {
                formulas: null,
            },
        })
        const table = createScopedTable(payload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        // Trigger error to populate formulaError
        await table.ai.authorFormula('test')

        const xssProposal = createFormulaProposal({
            label: xss,
            prefix: xss.slice(0, 16),
            suffix: xss.slice(0, 16),
            explanation: xss,
            warnings: [xss],
            ambiguities: [xss],
            sql_sortable: false,
            sql_compilable: false,
            sql_non_compilable_reason: xss,
            preview_rows: [
                {
                    row_key: '1',
                    inputs: { quantity: xss, total_price: 100 },
                    value: xss,
                    formatted: xss,
                },
            ],
        })

        const wrapper = mount(TableAiFormulaPrompt, {
            props: {
                table,
                proposal: xssProposal,
                draftLabel: xss,
            },
        })
        await flushPromises()

        // Falls back to schema.columns when schema.formulas is null
        expect(wrapper.find('[data-tabula-ai-formula-preview]').text()).toContain('Quantity')
        expect(wrapper.find('[data-tabula-ai-formula-preview]').text()).toContain('Total Price')
        expect(wrapper.find('[data-tabula-ai-formula-explanation]').text()).toContain(xss)
        expect(wrapper.find('[data-tabula-ai-formula-warnings]').text()).toContain(xss)
        expect(wrapper.find('[data-tabula-ai-formula-error]').text()).toContain(xss)
        expect(wrapper.find('[data-tabula-ai-formula-preview-row="1"]').text()).toContain(xss)
        expect(wrapper.findAll('img')).toHaveLength(0)
        expect(wrapper.findAll('script')).toHaveLength(0)

        // Empty preview rows renders empty state text
        await wrapper.setProps({
            proposal: createFormulaProposal({ preview_rows: [] }),
        })
        expect(wrapper.find('[data-tabula-ai-formula-preview]').text()).toContain(
            'No rows on the current page to preview.',
        )

        wrapper.unmount()
    })
})

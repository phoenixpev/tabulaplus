import fs from 'node:fs'
import os from 'node:os'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { flushPromises, mount } from '@vue/test-utils'
import vue from '@vitejs/plugin-vue'
import { build } from 'vite'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, nextTick, type EffectScope } from 'vue'
import {
    DataTable,
    TableFormulaBuilderModal as IndexFormulaBuilderModal,
    useFormulaColumns as indexUseFormulaColumns,
} from '../../resources/js/index'
import {
    useFormulaColumns as headlessUseFormulaColumns,
    useServerTable,
} from '../../resources/js/headless'
import {
    TableHttpError,
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import { createFetchTransport } from '../../resources/js/transports/fetchTransport'
import type {
    FormulaColumnMetaSchema,
    TableFormulasSchema,
} from '../../resources/js/types/schema'
import type {
    DeleteFormulaColumnResponse,
    SaveFormulaColumnResponse,
    TableInitialPayload,
    ValidateFormulaResponse,
} from '../../resources/js/types/wire'
import tabula from '../../resources/js/vite-plugin.mjs'

vi.mock('virtual:tabula-env', () => ({
    hasTanStackQuery: false,
    createTanStackQueryTransport: undefined,
}))

function buildDefaultFormulasSchema(
    overrides: Partial<TableFormulasSchema> = {},
): TableFormulasSchema {
    return {
        max_columns: 10,
        max_expression_length: 1024,
        allow_sql_sort: true,
        referenceable_columns: [
            {
                key: 'revenue',
                label: 'Revenue',
                value_type: 'money',
                sql_compilable: true,
            },
            {
                key: 'cost',
                label: 'Cost',
                value_type: 'money',
                sql_compilable: true,
            },
            {
                key: 'customer_name',
                label: 'Customer Name',
                value_type: 'text',
                sql_compilable: true,
            },
        ],
        functions: [
            {
                name: 'IF',
                signature: 'IF(condition, thenValue, elseValue)',
                description: 'Returns thenValue when condition is truthy, otherwise elseValue.',
                sql_compilable: true,
            },
            {
                name: 'ROUND',
                signature: 'ROUND(number[, decimals])',
                description: 'Rounds a number to 0–6 decimal places.',
                sql_compilable: true,
            },
            {
                name: 'CONCAT',
                signature: 'CONCAT(a, b, ...)',
                description: 'Concatenates values into a bounded UTF-8 string.',
                sql_compilable: false,
            },
        ],
        definitions: [],
        ...overrides,
    }
}

function createFormulaPayload(
    options: {
        manageable?: boolean
        formulas?: Partial<TableFormulasSchema>
        columns?: ReturnType<typeof createColumnSchema>[]
        precognition?: boolean
        onlyFormulaCapability?: boolean
    } = {},
): TableInitialPayload {
    const manageable = options.manageable ?? true
    const payload = createTablePayload({
        schema: {
            name: 'deals',
            capabilities: {
                column_visibility: options.onlyFormulaCapability ? false : true,
                column_ordering: options.onlyFormulaCapability ? false : true,
                column_pinning: options.onlyFormulaCapability ? false : true,
                precognition: options.precognition ?? true,
                ...(manageable ? { formula_columns_manage: true } : {}),
            },
        },
        columns: options.columns ?? [
            createColumnSchema({ key: 'revenue', label: 'Revenue', sortable: true }),
            createColumnSchema({ key: 'cost', label: 'Cost', sortable: true }),
            createColumnSchema({
                key: 'cf_tier',
                label: 'Tier',
                meta: {
                    origin: 'custom_field',
                    custom_field_type: 'select',
                    custom_field_storage: 'json',
                },
            }),
        ],
        rows: [
            createTableRow({
                _key: '1',
                cells: { revenue: 1000, cost: 575, cf_tier: 'enterprise' },
            }),
        ],
    })

    if (manageable) {
        payload.schema.formulas = buildDefaultFormulasSchema(options.formulas)
    }

    return payload
}

async function openCustomizer(wrapper: ReturnType<typeof mount>): Promise<void> {
    await wrapper.find('[data-tabula-column-customizer-trigger]').trigger('click')
    await vi.dynamicImportSettled()
    await flushPromises()
}

describe('FEAT-08: Formula columns UX, TableColumnCustomizer badges, and useFormulaColumns', () => {
    const activeScopes: EffectScope[] = []
    const tempDirs: string[] = []

    function createScopedTable(...args: Parameters<typeof useServerTable>) {
        const scope = effectScope()
        activeScopes.push(scope)
        let table: ReturnType<typeof useServerTable> | undefined
        scope.run(() => {
            table = useServerTable(...args)
        })
        if (!table) {
            throw new Error('Failed to create scoped table.')
        }
        return { scope, table }
    }

    beforeEach(() => {
        window.history.replaceState(null, '', '/')
    })

    afterEach(() => {
        while (activeScopes.length > 0) {
            activeScopes.pop()?.stop()
        }
        while (tempDirs.length > 0) {
            const dir = tempDirs.pop()
            if (dir) {
                fs.rmSync(dir, { recursive: true, force: true })
            }
        }
        vi.useRealTimers()
        vi.restoreAllMocks()
    })

    it('renders zero formula controls or origin badges when disabled, and renders Custom/fx badges + management actions when enabled', async () => {
        // 1. Disabled baseline: zero origin badges and zero formula controls
        const disabledTransport = createMockTransport()
        const disabledPayload = createFormulaPayload({
            manageable: false,
            columns: [
                createColumnSchema({ key: 'revenue', label: 'Revenue' }),
                createColumnSchema({ key: 'cost', label: 'Cost' }),
            ],
        })
        const disabledWrapper = mount(DataTable, {
            props: { initial: disabledPayload, transport: disabledTransport, options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()
        await openCustomizer(disabledWrapper)

        expect(disabledWrapper.find('[data-tabula-col-origin]').exists()).toBe(false)
        expect(disabledWrapper.find('[data-tabula-add-formula-btn]').exists()).toBe(false)
        expect(disabledWrapper.find('[data-tabula-formula-edit]').exists()).toBe(false)
        expect(disabledWrapper.find('[data-tabula-formula-delete]').exists()).toBe(false)
        disabledWrapper.unmount()

        // 2. Enabled with Custom + fx badges, gated edit/delete, and max_columns disablement
        const editableFormula: FormulaColumnMetaSchema = {
            id: 'f_1',
            key: 'formula_margin',
            label: 'Gross Margin %',
            expression: 'ROUND(((revenue - cost) / revenue) * 100, 1)',
            format: 'number',
            decimals: 1,
            currency: null,
            suffix: '%',
            sql_sortable: true,
            can_edit: true,
            can_delete: true,
        }
        const readOnlyFormula: FormulaColumnMetaSchema = {
            id: 'f_2',
            key: 'formula_shared',
            label: 'Shared Profit',
            expression: 'revenue - cost',
            format: 'money',
            decimals: 2,
            currency: 'USD',
            suffix: null,
            sql_sortable: true,
            can_edit: false,
            can_delete: false,
        }

        const transport = createMockTransport()
        const enabledPayload = createFormulaPayload({
            onlyFormulaCapability: true,
            formulas: {
                max_columns: 2,
                definitions: [editableFormula, readOnlyFormula],
            },
            columns: [
                createColumnSchema({ key: 'revenue', label: 'Revenue' }),
                createColumnSchema({
                    key: 'cf_tier',
                    label: 'Tier',
                    meta: {
                        origin: 'custom_field',
                        custom_field_type: 'select',
                        custom_field_storage: 'json',
                    },
                }),
                createColumnSchema({
                    key: 'formula_margin',
                    label: 'Gross Margin %',
                    meta: {
                        origin: 'formula',
                        formula_id: 'f_1',
                        formula_expression: editableFormula.expression,
                        formula_format: 'number',
                        formula_sql_compiled: true,
                    },
                }),
                createColumnSchema({
                    key: 'formula_shared',
                    label: 'Shared Profit',
                    meta: {
                        origin: 'formula',
                        formula_id: 'f_2',
                        formula_expression: readOnlyFormula.expression,
                        formula_format: 'money',
                        formula_sql_compiled: true,
                    },
                }),
            ],
        })

        const wrapper = mount(DataTable, {
            props: { initial: enabledPayload, transport, options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()
        // Trigger still renders even when only formula_columns_manage is true
        await openCustomizer(wrapper)

        const cfBadge = wrapper.find('[data-tabula-customizer-col="cf_tier"] [data-tabula-col-origin="custom_field"]')
        expect(cfBadge.exists()).toBe(true)
        expect(cfBadge.text()).toBe('Custom')

        const fxBadge = wrapper.find('[data-tabula-customizer-col="formula_margin"] [data-tabula-col-origin="formula"]')
        expect(fxBadge.exists()).toBe(true)
        expect(fxBadge.text()).toBe('fx')

        expect(wrapper.find('[data-tabula-formula-edit="formula_margin"]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-formula-delete="formula_margin"]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-formula-edit="formula_shared"]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-formula-delete="formula_shared"]').exists()).toBe(false)

        const addBtn = wrapper.find('[data-tabula-add-formula-btn]')
        expect(addBtn.exists()).toBe(true)
        expect(addBtn.attributes('disabled')).toBeDefined()
        expect(addBtn.attributes('title')).toContain('Maximum of 2')

        // Clicking delete removes formula and triggers schema+rows+summaries refresh
        transport.enqueueGetResponse({
            ...enabledPayload,
            schema: {
                ...enabledPayload.schema,
                columns: enabledPayload.schema.columns.filter((c) => c.key !== 'formula_margin'),
                formulas: buildDefaultFormulasSchema({
                    max_columns: 2,
                    definitions: [readOnlyFormula],
                }),
            },
            schema_hash: 'after-delete-hash',
        })
        await wrapper.find('[data-tabula-formula-delete="formula_margin"]').trigger('click')
        await flushPromises()

        const deleteCall = transport.setCalls.find(
            (call) => call.payload.operation === 'delete_formula_column',
        )
        expect(deleteCall).toBeDefined()
        if (deleteCall?.payload.operation === 'delete_formula_column') {
            expect(deleteCall.payload.formula_id).toBe('f_1')
        }
        expect(transport.refreshCalls[0]).toEqual({
            forceWriteConnection: true,
            include: ['schema', 'rows', 'summaries'],
        })
        expect(wrapper.find('[data-tabula-customizer-col="formula_margin"]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-add-formula-btn]').attributes('disabled')).toBeUndefined()

        wrapper.unmount()
    })

    it('supports autocomplete filtering, keyboard navigation, function template insertion, chip insert, and Escape precedence', async () => {
        const transport = createMockTransport()
        const payload = createFormulaPayload()
        const wrapper = mount(DataTable, {
            attachTo: document.body,
            props: { initial: payload, transport, options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await openCustomizer(wrapper)
        await wrapper.find('[data-tabula-add-formula-btn]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const modal = wrapper.find('[data-tabula-formula-modal]')
        expect(modal.exists()).toBe(true)
        const dialog = modal.find('[role="dialog"]')
        expect(dialog.attributes('aria-modal')).toBe('true')

        const editor = wrapper.find<HTMLTextAreaElement>('[data-tabula-formula-editor]')

        // Typing identifier prefix filters columns & functions
        await editor.setValue('ro')
        await nextTick()
        const autocomplete = wrapper.find('[data-tabula-formula-autocomplete]')
        expect(autocomplete.exists()).toBe(true)
        expect(wrapper.find('[data-tabula-formula-suggestion="ROUND"]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-formula-suggestion="revenue"]').exists()).toBe(false)

        // Pressing Enter inserts ROUND() and places caret inside parentheses
        await editor.trigger('keydown', { key: 'Enter' })
        await flushPromises()
        expect(editor.element.value).toBe('ROUND()')
        expect(editor.element.selectionStart).toBe(6)
        expect(wrapper.find('[data-tabula-formula-autocomplete]').exists()).toBe(false)

        // Pressing Escape while autocomplete is open closes autocomplete ONLY (not modal)
        await editor.trigger('keydown', { key: ' ', ctrlKey: true, code: 'Space' })
        await nextTick()
        expect(wrapper.find('[data-tabula-formula-autocomplete]').exists()).toBe(true)

        // Navigate suggestions with ArrowDown / ArrowUp and pick 'cost'
        const secondSuggestion = wrapper.findAll('[data-tabula-formula-suggestion]')[1]
        expect(secondSuggestion?.attributes('data-tabula-formula-suggestion')).toBe('cost')
        await editor.trigger('keydown', { key: 'ArrowDown' })
        expect(secondSuggestion?.attributes('aria-selected')).toBe('true')
        await editor.trigger('keydown', { key: 'ArrowUp' })
        expect(
            wrapper.findAll('[data-tabula-formula-suggestion]')[0]?.attributes('aria-selected'),
        ).toBe('true')

        // Escape closes autocomplete without dismissing modal
        await editor.trigger('keydown', { key: 'Escape' })
        await nextTick()
        expect(wrapper.find('[data-tabula-formula-autocomplete]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-formula-modal]').exists()).toBe(true)

        // Re-open with "Insert column" button and click suggestion 'revenue'
        await wrapper.find('[data-tabula-formula-insert-col-btn]').trigger('click')
        await nextTick()
        expect(wrapper.find('[data-tabula-formula-autocomplete]').exists()).toBe(true)
        await wrapper.find('[data-tabula-formula-suggestion="revenue"]').trigger('click')
        await flushPromises()
        expect(editor.element.value).toBe('ROUND(revenue)')

        // Quick-insert function chip inserts at caret inside parentheses
        await editor.setValue('')
        editor.element.setSelectionRange(0, 0)
        await wrapper.find('[data-tabula-formula-fn-chip="IF"]').trigger('click')
        await flushPromises()
        expect(editor.element.value).toBe('IF()')
        expect(editor.element.selectionStart).toBe(3)

        // Submitting with empty label keeps modal open and shows accessible alert without mutating
        await wrapper.find('[data-tabula-formula-label]').setValue('')
        await editor.setValue('revenue - cost')
        await wrapper.find('form').trigger('submit')
        await flushPromises()
        expect(wrapper.find('[data-tabula-formula-modal]').exists()).toBe(true)
        expect(wrapper.text()).toContain('Please enter a column label.')
        expect(
            transport.setCalls.some((call) => call.payload.operation === 'save_formula_column'),
        ).toBe(false)

        // Tab wraps focus from last to first inside modal dialog (focus trap)
        const saveBtnEl = wrapper.find<HTMLButtonElement>('[data-tabula-formula-save]').element
        saveBtnEl.focus()
        const tabEvent = new KeyboardEvent('keydown', { key: 'Tab', bubbles: true, cancelable: true })
        document.dispatchEvent(tabEvent)
        expect(tabEvent.defaultPrevented).toBe(true)
        expect(wrapper.find('[role="dialog"]').element.contains(document.activeElement)).toBe(true)

        // Shift+Tab from first focusable element wraps back to Save button
        const shiftTabEvent = new KeyboardEvent('keydown', {
            key: 'Tab',
            shiftKey: true,
            bubbles: true,
            cancelable: true,
        })
        document.dispatchEvent(shiftTabEvent)
        expect(shiftTabEvent.defaultPrevented).toBe(true)
        expect(document.activeElement).toBe(saveBtnEl)

        // First Escape closes the autocomplete opened by typing 'cost'; second Escape closes the modal
        expect(wrapper.find('[data-tabula-formula-autocomplete]').exists()).toBe(true)
        await editor.trigger('keydown', { key: 'Escape' })
        await nextTick()
        expect(wrapper.find('[data-tabula-formula-autocomplete]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-formula-modal]').exists()).toBe(true)

        await editor.trigger('keydown', { key: 'Escape' })
        await flushPromises()
        expect(wrapper.find('[data-tabula-formula-modal]').exists()).toBe(false)

        wrapper.unmount()
    })

    it('runs 300ms debounced Precognition validation, displays 422 diagnostic ranges, shows 204 live preview, and updates SQL sort state', async () => {
        const fetchMock = vi.fn<typeof fetch>()
        vi.stubGlobal('fetch', fetchMock)

        const fetchTransport = createFetchTransport()
        const payload = createFormulaPayload({
            precognition: true,
            formulas: { allow_sql_sort: true },
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport: fetchTransport, options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await openCustomizer(wrapper)
        await wrapper.find('[data-tabula-add-formula-btn]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        vi.useFakeTimers()

        const labelInput = wrapper.find('[data-tabula-formula-label]')
        const editor = wrapper.find('[data-tabula-formula-editor]')
        const saveBtn = wrapper.find('[data-tabula-formula-save]')
        const sqlSortCheckbox = wrapper.find<HTMLInputElement>('[data-tabula-formula-sql-sort]')
        expect(sqlSortCheckbox.exists()).toBe(true)
        expect(sqlSortCheckbox.element.disabled).toBe(false)

        // 1. Trigger 422 diagnostic via debounced Precognition request
        fetchMock.mockResolvedValueOnce(
            new Response(
                JSON.stringify({
                    message: 'Column [ssn] cannot be referenced in formulas.',
                    errors: {
                        expression: ['Column [ssn] cannot be referenced in formulas.'],
                    },
                    formula_diagnostic: {
                        code: 'disallowed_column',
                        offset: 7,
                        length: 3,
                        sql_compilable: false,
                    },
                }),
                {
                    status: 422,
                    headers: { 'content-type': 'application/json' },
                },
            ),
        )

        await labelInput.setValue('Leaked SSN')
        await editor.setValue('CONCAT(ssn, "")')

        // Not fired before 300ms
        vi.advanceTimersByTime(299)
        await flushPromises()
        expect(fetchMock).toHaveBeenCalledTimes(0)

        // Fires at 300ms with Precognition: true header
        vi.advanceTimersByTime(1)
        await flushPromises()
        expect(fetchMock).toHaveBeenCalledTimes(1)

        const firstReqInit = fetchMock.mock.calls[0]?.[1]
        const firstHeaders = (firstReqInit?.headers ?? {}) as Record<string, string>
        expect(firstHeaders['Precognition']).toBe('true')
        expect(JSON.parse(String(firstReqInit?.body))).toMatchObject({
            operation: 'save_formula_column',
            label: 'Leaked SSN',
            expression: 'CONCAT(ssn, "")',
        })

        const errorBox = wrapper.find('[data-tabula-formula-error]')
        expect(errorBox.exists()).toBe(true)
        expect(errorBox.text()).toContain('Column [ssn] cannot be referenced in formulas.')
        expect(errorBox.text()).toContain('Range 7..10')
        expect(errorBox.find('mark').text()).toBe('ssn')
        expect(saveBtn.attributes('disabled')).toBeDefined()

        // 2. Valid expression -> Precognition 204 then validate_formula returns non-SQL-compilable preview
        fetchMock
            .mockResolvedValueOnce(
                new Response(null, {
                    status: 204,
                    headers: { 'Precognition-Success': 'true' },
                }),
            )
            .mockResolvedValueOnce(
                new Response(
                    JSON.stringify({
                        ok: true,
                        valid: true,
                        referenced_columns: ['customer_name'],
                        sql_compilable: false,
                        sql_non_compilable_reason: 'CONCAT() is evaluated in PHP only.',
                        preview_value: 'ACME!',
                        preview_formatted: 'ACME!',
                        diagnostic: null,
                    } satisfies ValidateFormulaResponse),
                    {
                        status: 200,
                        headers: { 'content-type': 'application/json' },
                    },
                ),
            )

        await editor.setValue('CONCAT(customer_name, "!")')
        vi.advanceTimersByTime(300)
        await flushPromises()

        expect(fetchMock).toHaveBeenCalledTimes(3)
        expect(wrapper.find('[data-tabula-formula-error]').exists()).toBe(false)
        const previewBadge = wrapper.find('[data-tabula-formula-preview]')
        expect(previewBadge.exists()).toBe(true)
        expect(previewBadge.text()).toContain('Preview: ACME!')
        expect(saveBtn.attributes('disabled')).toBeUndefined()

        // SQL sort checkbox is disabled and displays explanatory hint
        expect(sqlSortCheckbox.element.disabled).toBe(true)
        expect(wrapper.text()).toContain('CONCAT() is evaluated in PHP only.')

        // 3. Submit persists formula, refreshes table, and closes modal
        fetchMock
            .mockResolvedValueOnce(
                new Response(
                    JSON.stringify({
                        ok: true,
                        formula: {
                            id: 'f_new',
                            key: 'formula_leaked_ssn',
                            label: 'Leaked SSN',
                            expression: 'CONCAT(customer_name, "!")',
                            format: 'number',
                            currency: null,
                            suffix: null,
                            sql_sortable: false,
                            can_edit: true,
                            can_delete: true,
                        },
                        schema_hash: 'new-hash-1',
                    }),
                    { status: 200, headers: { 'content-type': 'application/json' } },
                ),
            )
            .mockResolvedValueOnce(
                new Response(
                    JSON.stringify({
                        ...payload,
                        schema_hash: 'new-hash-1',
                        schema: {
                            ...payload.schema,
                            columns: [
                                ...payload.schema.columns,
                                createColumnSchema({
                                    key: 'formula_leaked_ssn',
                                    label: 'Leaked SSN',
                                    meta: { origin: 'formula', formula_id: 'f_new' },
                                }),
                            ],
                        },
                    }),
                    { status: 200, headers: { 'content-type': 'application/json' } },
                ),
            )

        await wrapper.find('form').trigger('submit')
        await flushPromises()

        expect(fetchMock).toHaveBeenCalledTimes(5)
        const saveReqBody = JSON.parse(String(fetchMock.mock.calls[3]?.[1]?.body))
        expect(saveReqBody).toMatchObject({
            operation: 'save_formula_column',
            label: 'Leaked SSN',
            expression: 'CONCAT(customer_name, "!")',
            sql_sortable: false,
        })
        const refreshUrl = String(fetchMock.mock.calls[4]?.[0])
        expect(refreshUrl).toContain('include%5B%5D=schema')
        expect(refreshUrl).toContain('include%5B%5D=rows')
        expect(refreshUrl).toContain('include%5B%5D=summaries')
        expect(wrapper.find('[data-tabula-formula-modal]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-col-header="formula_leaked_ssn"]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-cell="formula_leaked_ssn"]').exists()).toBe(true)

        wrapper.unmount()
    })

    it('hides SQL sort toggle when allow_sql_sort is false and supports editing an existing formula', async () => {
        const transport = createMockTransport()
        const existingFormula: FormulaColumnMetaSchema = {
            id: 'f_margin',
            key: 'formula_margin',
            label: 'Margin',
            expression: 'revenue - cost',
            format: 'money',
            decimals: 2,
            currency: 'EUR',
            suffix: null,
            sql_sortable: false,
            can_edit: true,
            can_delete: true,
        }
        const payload = createFormulaPayload({
            formulas: {
                allow_sql_sort: false,
                definitions: [existingFormula],
            },
            columns: [
                createColumnSchema({ key: 'revenue', label: 'Revenue' }),
                createColumnSchema({
                    key: 'formula_margin',
                    label: 'Margin',
                    meta: { origin: 'formula', formula_id: 'f_margin' },
                }),
            ],
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await openCustomizer(wrapper)
        await wrapper.find('[data-tabula-formula-edit="formula_margin"]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find('[data-tabula-formula-sql-sort]').exists()).toBe(false)
        const labelInput = wrapper.find<HTMLInputElement>('[data-tabula-formula-label]')
        const editor = wrapper.find<HTMLTextAreaElement>('[data-tabula-formula-editor]')
        expect(labelInput.element.value).toBe('Margin')
        expect(editor.element.value).toBe('revenue - cost')

        await labelInput.setValue('Net Margin')
        await wrapper.find('form').trigger('submit')
        await flushPromises()

        const updateCall = transport.setCalls.find(
            (call) => call.payload.operation === 'update_formula_column',
        )
        expect(updateCall).toBeDefined()
        if (updateCall?.payload.operation === 'update_formula_column') {
            expect(updateCall.payload.formula_id).toBe('f_margin')
            expect(updateCall.payload.label).toBe('Net Margin')
            expect(updateCall.payload.format).toBe('money')
            expect(updateCall.payload.currency).toBe('EUR')
            expect(updateCall.payload.decimals).toBe(2)
        }
        expect(wrapper.find('[data-tabula-formula-modal]').exists()).toBe(false)

        wrapper.unmount()
    })

    it('normalizes numeric decimals input during live Precognition validation and submission', async () => {
        const transport = createMockTransport()
        const payload = createFormulaPayload({ precognition: true })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await openCustomizer(wrapper)
        await wrapper.find('[data-tabula-add-formula-btn]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        vi.useFakeTimers()

        const labelInput = wrapper.find('[data-tabula-formula-label]')
        const editor = wrapper.find('[data-tabula-formula-editor]')
        const decimalsInput = wrapper.find('[data-tabula-formula-decimals]')

        await labelInput.setValue('Rounded Margin')
        await editor.setValue('revenue - cost')
        await decimalsInput.setValue('2')

        vi.advanceTimersByTime(300)
        await flushPromises()

        const precogTwoCall = transport.setCalls.find(
            (call) =>
                call.payload.operation === 'save_formula_column' &&
                call.options?.precognition !== undefined,
        )
        expect(precogTwoCall).toBeDefined()
        if (precogTwoCall?.payload.operation === 'save_formula_column') {
            expect(precogTwoCall.payload.decimals).toBe(2)
        }

        const validateTwoCall = transport.setCalls.find(
            (call) => call.payload.operation === 'validate_formula',
        )
        expect(validateTwoCall).toBeDefined()
        if (validateTwoCall?.payload.operation === 'validate_formula') {
            expect(validateTwoCall.payload.decimals).toBe(2)
        }
        expect(wrapper.find('[data-tabula-formula-preview]').exists()).toBe(true)

        // Setting 0 preserves integer 0 (does not coerce falsy 0 to undefined)
        transport.resetCalls()
        await decimalsInput.setValue('0')
        vi.advanceTimersByTime(300)
        await flushPromises()

        const precogZeroCall = transport.setCalls.find(
            (call) =>
                call.payload.operation === 'save_formula_column' &&
                call.options?.precognition !== undefined,
        )
        expect(precogZeroCall).toBeDefined()
        if (precogZeroCall?.payload.operation === 'save_formula_column') {
            expect(precogZeroCall.payload.decimals).toBe(0)
        }

        // Clearing back to empty omits decimals cleanly on submission
        transport.resetCalls()
        await decimalsInput.setValue('')
        vi.advanceTimersByTime(300)
        await flushPromises()

        const validateClearedCall = transport.setCalls.find(
            (call) => call.payload.operation === 'validate_formula',
        )
        expect(validateClearedCall).toBeDefined()
        if (validateClearedCall?.payload.operation === 'validate_formula') {
            expect('decimals' in validateClearedCall.payload).toBe(false)
        }

        await decimalsInput.setValue('3')
        await wrapper.find('form').trigger('submit')
        await flushPromises()

        const saveCall = transport.setCalls.find(
            (call) =>
                call.payload.operation === 'save_formula_column' &&
                call.options?.precognition === undefined,
        )
        expect(saveCall).toBeDefined()
        if (saveCall?.payload.operation === 'save_formula_column') {
            expect(saveCall.payload.decimals).toBe(3)
        }
        expect(wrapper.find('[data-tabula-formula-modal]').exists()).toBe(false)

        wrapper.unmount()
    })

    it('aborts superseded validations via AbortController in useFormulaColumns and exports from @tabula and @tabula/headless', async () => {
        expect(headlessUseFormulaColumns).toBe(indexUseFormulaColumns)
        expect(IndexFormulaBuilderModal).toBeDefined()

        const transport = createMockTransport()
        const payload = createFormulaPayload({ precognition: false })
        const { table } = createScopedTable(payload, { transport, syncUrl: false })

        const abortedSignals: AbortSignal[] = []
        let resolveFirst: ((val: ValidateFormulaResponse) => void) | undefined
        let callIndex = 0

        transport.setSetHandler((call) => {
            callIndex++
            if (call.options?.signal) {
                abortedSignals.push(call.options.signal)
            }
            if (callIndex === 1) {
                return new Promise<ValidateFormulaResponse>((resolve) => {
                    resolveFirst = resolve
                })
            }
            return Promise.resolve({
                ok: true,
                valid: true,
                referenced_columns: ['revenue'],
                sql_compilable: true,
                sql_non_compilable_reason: null,
                preview_value: 200,
                preview_formatted: '200',
                diagnostic: null,
            } satisfies ValidateFormulaResponse)
        })

        const formulaApi = headlessUseFormulaColumns(table)

        const firstPromise = formulaApi.validateExpression({
            label: 'Test',
            expression: 'revenue * 1',
            format: 'number',
        })
        expect(formulaApi.isValidating.value).toBe(true)

        const secondPromise = formulaApi.validateExpression({
            label: 'Test',
            expression: 'revenue * 2',
            format: 'number',
        })

        expect(abortedSignals[0]?.aborted).toBe(true)
        expect(abortedSignals[1]?.aborted).toBe(false)

        // Resolve first (already aborted) with bogus error to ensure stale response is ignored
        resolveFirst?.({
            ok: true,
            valid: false,
            referenced_columns: [],
            sql_compilable: false,
            sql_non_compilable_reason: null,
            preview_value: null,
            preview_formatted: null,
            diagnostic: { code: 'syntax_error', offset: 0, length: 1, message: 'Stale error' },
        })

        const [firstResult, secondResult] = await Promise.all([firstPromise, secondPromise])
        expect(firstResult).toBeNull()
        expect(secondResult?.preview_formatted).toBe('200')
        expect(formulaApi.validationError.value).toBeNull()
        expect(formulaApi.previewResult.value?.preview_formatted).toBe('200')
        expect(formulaApi.isValidating.value).toBe(false)

        // Also verifies invalid 422 TableHttpError extraction without Precognition
        transport.setSetHandler(() => {
            throw new TableHttpError({
                status: 422,
                message: 'Validation failed',
                errors: { expression: ['Unknown function [FOO].'] },
                data: {
                    formula_diagnostic: {
                        code: 'unknown_function',
                        offset: 0,
                        length: 3,
                        sql_compilable: false,
                    },
                },
            })
        })
        await formulaApi.validateExpression({
            label: 'Bad',
            expression: 'FOO(revenue)',
            format: 'number',
        })
        expect(formulaApi.validationError.value).toBe('Unknown function [FOO].')
        expect(formulaApi.diagnostic.value).toEqual({
            code: 'unknown_function',
            offset: 0,
            length: 3,
            sql_compilable: false,
        })
    })

    it('emits TableFormulaBuilderModal in a separate async chunk excluded from initial @tabula entry bundle', async () => {
        const currentDir = path.dirname(fileURLToPath(import.meta.url))
        const packageRoot = path.resolve(currentDir, '../..')
        const projectRoot = fs.mkdtempSync(path.join(os.tmpdir(), 'tabula-formula-chunk-'))
        tempDirs.push(projectRoot)

        const vendorPkgParent = path.join(projectRoot, 'vendor', 'resurgencebird')
        fs.mkdirSync(vendorPkgParent, { recursive: true })
        fs.symlinkSync(packageRoot, path.join(vendorPkgParent, 'tabulaplus'), 'dir')
        fs.symlinkSync(
            path.join(packageRoot, 'node_modules'),
            path.join(projectRoot, 'node_modules'),
            'dir',
        )

        const entryPath = path.join(projectRoot, 'entry.ts')
        fs.writeFileSync(entryPath, `import { DataTable } from '@tabula'\nexport { DataTable }\n`, 'utf8')

        const result = await build({
            root: projectRoot,
            logLevel: 'silent',
            plugins: [tabula({ hasTanStackQuery: false }), vue()],
            build: {
                write: false,
                minify: true,
                rollupOptions: { input: entryPath },
            },
        })

        const rawOutputs = Array.isArray(result) ? result : [result]
        const outputs = rawOutputs.flatMap((item) => ('output' in item ? item.output : []))
        const chunks = outputs.filter(
            (chunk): chunk is Extract<(typeof outputs)[number], { type: 'chunk' }> =>
                chunk.type === 'chunk',
        )

        const entryChunk = chunks.find((chunk) => chunk.isEntry)
        expect(entryChunk).toBeDefined()
        expect(
            entryChunk?.moduleIds.some((id) => id.endsWith('/TableFormulaBuilderModal.vue')),
        ).toBe(false)

        const asyncChunks = chunks.filter((chunk) => !chunk.isEntry)
        expect(
            asyncChunks.some((chunk) =>
                chunk.moduleIds.some((id) => id.endsWith('/TableFormulaBuilderModal.vue')),
            ),
        ).toBe(true)
    })

    it('strips stale sort key from queryState before refreshing on deleteFormula without triggering 422', async () => {
        const marginFormula: FormulaColumnMetaSchema = {
            id: 'f_margin',
            key: 'formula_margin',
            label: 'Margin',
            expression: 'revenue - cost',
            format: 'money',
            decimals: 2,
            currency: 'USD',
            suffix: null,
            sql_sortable: true,
            can_edit: true,
            can_delete: true,
        }

        const createSortedDeletePayload = (includeDefinitionInFormulas: boolean): TableInitialPayload => {
            const payload = createFormulaPayload({
                formulas: {
                    allow_sql_sort: true,
                    definitions: includeDefinitionInFormulas ? [marginFormula] : [],
                },
                columns: [
                    createColumnSchema({ key: 'revenue', label: 'Revenue', sortable: true }),
                    createColumnSchema({
                        key: 'formula_margin',
                        label: 'Margin',
                        sortable: true,
                        meta: { origin: 'formula', formula_id: 'f_margin' },
                    }),
                ],
            })
            payload.state.sort = [
                { column: 'formula_margin', direction: 'asc' },
                { column: 'revenue', direction: 'desc' },
            ]
            payload.state.page = 2
            return payload
        }

        // Primary resolution via formulas.definitions
        const transport = createMockTransport()
        const payload = createSortedDeletePayload(true)
        transport.setGetHandler(async (call) => {
            await Promise.resolve()
            if (call.state.sort.some((clause) => clause.column === 'formula_margin')) {
                throw new TableHttpError({
                    status: 422,
                    message: 'Cannot sort by unknown column [formula_margin].',
                })
            }
            return {
                ...payload,
                state: call.state,
                schema: {
                    ...payload.schema,
                    columns: payload.schema.columns.filter((c) => c.key !== 'formula_margin'),
                    formulas: buildDefaultFormulasSchema({ definitions: [] }),
                },
                schema_hash: 'after-delete-sort-hash',
            }
        })
        transport.setSetHandler(
            () =>
                ({
                    ok: true,
                    deleted_id: 'f_margin',
                    schema_hash: 'after-delete-sort-hash',
                }) satisfies DeleteFormulaColumnResponse,
        )

        const { table } = createScopedTable(payload, { transport, syncUrl: false })
        const formulaApi = headlessUseFormulaColumns(table)

        const deleted = await formulaApi.deleteFormula('f_margin')
        expect(deleted?.deleted_id).toBe('f_margin')
        expect(table.queryState.value.sort).toEqual([{ column: 'revenue', direction: 'desc' }])
        expect(table.queryState.value.page).toBe(1)
        expect(table.error.value).toBeNull()
        expect(transport.getCalls.length).toBeGreaterThan(0)
        expect(
            transport.getCalls.every(
                (call) => !call.state.sort.some((clause) => clause.column === 'formula_margin'),
            ),
        ).toBe(true)
        const lastGet = transport.getCalls.at(-1)
        expect(lastGet?.forceWriteConnection).toBe(true)
        expect(lastGet?.include).toEqual(['schema', 'rows', 'summaries'])
        expect(transport.refreshCalls[0]).toEqual({
            forceWriteConnection: true,
            include: ['schema', 'rows', 'summaries'],
        })

        // Fallback resolution via schema.columns meta.formula_id when definitions lacks the entry
        const fallbackTransport = createMockTransport()
        const fallbackPayload = createSortedDeletePayload(false)
        fallbackTransport.setGetHandler((call) => {
            if (call.state.sort.some((clause) => clause.column === 'formula_margin')) {
                throw new TableHttpError({
                    status: 422,
                    message: 'Cannot sort by unknown column [formula_margin].',
                })
            }
            return {
                ...fallbackPayload,
                state: call.state,
                schema: {
                    ...fallbackPayload.schema,
                    columns: fallbackPayload.schema.columns.filter((c) => c.key !== 'formula_margin'),
                },
                schema_hash: 'after-fallback-delete-hash',
            }
        })
        const { table: fallbackTable } = createScopedTable(fallbackPayload, {
            transport: fallbackTransport,
            syncUrl: false,
        })
        const fallbackFormulaApi = headlessUseFormulaColumns(fallbackTable)

        const fallbackDeleted = await fallbackFormulaApi.deleteFormula('f_margin')
        expect(fallbackDeleted?.deleted_id).toBe('f_margin')
        expect(fallbackTable.queryState.value.sort).toEqual([
            { column: 'revenue', direction: 'desc' },
        ])
        expect(fallbackTable.error.value).toBeNull()
        expect(
            fallbackTransport.getCalls.every(
                (call) => !call.state.sort.some((clause) => clause.column === 'formula_margin'),
            ),
        ).toBe(true)
    })

    it('strips sort key before refreshing when updateFormula sets sql_sortable to false, and retains it when true', async () => {
        const marginFormula: FormulaColumnMetaSchema = {
            id: 'f_margin',
            key: 'formula_margin',
            label: 'Margin',
            expression: 'revenue - cost',
            format: 'money',
            decimals: 2,
            currency: 'USD',
            suffix: null,
            sql_sortable: true,
            can_edit: true,
            can_delete: true,
        }

        // Case A: sql_sortable becomes false -> strips formula_margin before refresh
        const unsortableTransport = createMockTransport()
        const unsortablePayload = createFormulaPayload({
            formulas: { allow_sql_sort: true, definitions: [marginFormula] },
            columns: [
                createColumnSchema({ key: 'revenue', label: 'Revenue', sortable: true }),
                createColumnSchema({
                    key: 'formula_margin',
                    label: 'Margin',
                    sortable: true,
                    meta: { origin: 'formula', formula_id: 'f_margin' },
                }),
            ],
        })
        unsortablePayload.state.sort = [
            { column: 'formula_margin', direction: 'desc' },
            { column: 'revenue', direction: 'asc' },
        ]
        unsortableTransport.setGetHandler(async (call) => {
            await Promise.resolve()
            if (call.state.sort.some((clause) => clause.column === 'formula_margin')) {
                throw new TableHttpError({
                    status: 422,
                    message: 'Column [formula_margin] is not sortable.',
                })
            }
            return {
                ...unsortablePayload,
                state: call.state,
                schema_hash: 'after-update-unsortable',
            }
        })
        unsortableTransport.setSetHandler(
            () =>
                ({
                    ok: true,
                    formula: {
                        ...marginFormula,
                        expression: 'CONCAT(customer_name, "!")',
                        format: 'text',
                        sql_sortable: false,
                    },
                    schema_hash: 'after-update-unsortable',
                }) satisfies SaveFormulaColumnResponse,
        )

        const { table: unsortableTable } = createScopedTable(unsortablePayload, {
            transport: unsortableTransport,
            syncUrl: false,
        })
        const unsortableApi = headlessUseFormulaColumns(unsortableTable)

        const updatedUnsortable = await unsortableApi.updateFormula('f_margin', {
            label: 'Margin',
            expression: 'CONCAT(customer_name, "!")',
            format: 'text',
            sql_sortable: false,
        })
        expect(updatedUnsortable?.formula.sql_sortable).toBe(false)
        expect(unsortableTable.queryState.value.sort).toEqual([
            { column: 'revenue', direction: 'asc' },
        ])
        expect(unsortableTable.error.value).toBeNull()
        expect(
            unsortableTransport.getCalls.every(
                (call) => !call.state.sort.some((clause) => clause.column === 'formula_margin'),
            ),
        ).toBe(true)
        expect(unsortableTransport.getCalls.at(-1)?.forceWriteConnection).toBe(true)
        expect(unsortableTransport.getCalls.at(-1)?.include).toEqual([
            'schema',
            'rows',
            'summaries',
        ])

        // Case B: sql_sortable remains true -> retains formula_margin in queryState.sort
        const sortableTransport = createMockTransport()
        const sortablePayload = createFormulaPayload({
            formulas: { allow_sql_sort: true, definitions: [marginFormula] },
            columns: [
                createColumnSchema({ key: 'revenue', label: 'Revenue', sortable: true }),
                createColumnSchema({
                    key: 'formula_margin',
                    label: 'Margin',
                    sortable: true,
                    meta: { origin: 'formula', formula_id: 'f_margin' },
                }),
            ],
        })
        sortablePayload.state.sort = [
            { column: 'formula_margin', direction: 'desc' },
            { column: 'revenue', direction: 'asc' },
        ]
        sortableTransport.setSetHandler(
            () =>
                ({
                    ok: true,
                    formula: {
                        ...marginFormula,
                        expression: 'revenue - cost + 10',
                        sql_sortable: true,
                    },
                    schema_hash: 'after-update-sortable',
                }) satisfies SaveFormulaColumnResponse,
        )

        const { table: sortableTable } = createScopedTable(sortablePayload, {
            transport: sortableTransport,
            syncUrl: false,
        })
        const sortableApi = headlessUseFormulaColumns(sortableTable)

        const updatedSortable = await sortableApi.updateFormula('f_margin', {
            label: 'Margin',
            expression: 'revenue - cost + 10',
            format: 'money',
            sql_sortable: true,
        })
        expect(updatedSortable?.formula.sql_sortable).toBe(true)
        expect(sortableTable.queryState.value.sort).toEqual([
            { column: 'formula_margin', direction: 'desc' },
            { column: 'revenue', direction: 'asc' },
        ])
        expect(sortableTransport.getCalls.at(-1)?.state.sort).toEqual([
            { column: 'formula_margin', direction: 'desc' },
            { column: 'revenue', direction: 'asc' },
        ])
    })

    it('never mutates queryState.sort when updateFormula or deleteFormula fails with 422 or 404', async () => {
        const marginFormula: FormulaColumnMetaSchema = {
            id: 'f_margin',
            key: 'formula_margin',
            label: 'Margin',
            expression: 'revenue - cost',
            format: 'money',
            decimals: 2,
            currency: 'USD',
            suffix: null,
            sql_sortable: true,
            can_edit: true,
            can_delete: true,
        }

        const transport = createMockTransport()
        const payload = createFormulaPayload({
            formulas: { allow_sql_sort: true, definitions: [marginFormula] },
            columns: [
                createColumnSchema({ key: 'revenue', label: 'Revenue', sortable: true }),
                createColumnSchema({
                    key: 'formula_margin',
                    label: 'Margin',
                    sortable: true,
                    meta: { origin: 'formula', formula_id: 'f_margin' },
                }),
            ],
        })
        const initialSort = [
            { column: 'formula_margin', direction: 'asc' as const },
            { column: 'revenue', direction: 'desc' as const },
        ]
        payload.state.sort = initialSort.map((clause) => ({ ...clause }))

        const { table } = createScopedTable(payload, { transport, syncUrl: false })
        const formulaApi = headlessUseFormulaColumns(table)

        transport.setSetHandler(() => {
            throw new TableHttpError({
                status: 422,
                message: 'Invalid expression.',
                errors: { expression: ['Syntax error in formula.'] },
            })
        })
        const failedUpdate = await formulaApi.updateFormula('f_margin', {
            label: 'Margin',
            expression: 'revenue +',
            format: 'money',
            sql_sortable: false,
        })
        expect(failedUpdate).toBeNull()
        expect(table.queryState.value.sort).toEqual(initialSort)
        expect(transport.refreshCalls).toHaveLength(0)

        transport.setSetHandler(() => {
            throw new TableHttpError({
                status: 404,
                message: 'Formula column not found.',
            })
        })
        const failedDelete = await formulaApi.deleteFormula('f_margin')
        expect(failedDelete).toBeNull()
        expect(table.queryState.value.sort).toEqual(initialSort)
        expect(transport.refreshCalls).toHaveLength(0)
    })
})

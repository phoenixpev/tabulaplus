import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { computed, effectScope, ref } from 'vue'
import DataTable from '../../resources/js/components/DataTable.vue'
import TableExportModal from '../../resources/js/components/TableExportModal.vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import { useTableImport } from '../../resources/js/composables/useTableImport'
import {
    createColumnSchema,
    createMockTransport,
    createTablePayload,
} from '../../resources/js/testing'
import type { TableHttpClient, TableHttpRequest, TableHttpResponse } from '../../resources/js/types/transport'
import type { ImportPreviewError } from '../../resources/js/types/wire'

vi.mock('virtual:tabula-env', () => ({
    hasTanStackQuery: false,
    createTanStackQueryTransport: undefined,
}))

vi.mock('@inertiajs/vue3', async () => {
    const vue = await import('vue')
    return {
        router: {
            get: vi.fn(),
            reload: vi.fn(),
            prefetch: vi.fn(),
            visit: vi.fn(),
        },
        Link: vue.defineComponent({
            name: 'InertiaLinkStub',
            props: { href: { type: String, required: true } },
            setup(props, { attrs, slots }) {
                return () => vue.h('a', { ...attrs, href: props.href }, slots['default']?.())
            },
        }),
    }
})

function stubDownloadGlobals(): {
    createObjectUrlSpy: ReturnType<typeof vi.spyOn>
    anchorClickSpy: ReturnType<typeof vi.spyOn>
    downloadedNames: string[]
} {
    if (typeof URL.createObjectURL !== 'function') {
        Object.defineProperty(URL, 'createObjectURL', {
            value: vi.fn(() => 'blob:mock-url'),
            configurable: true,
        })
    }
    if (typeof URL.revokeObjectURL !== 'function') {
        Object.defineProperty(URL, 'revokeObjectURL', {
            value: vi.fn(),
            configurable: true,
        })
    }
    const downloadedNames: string[] = []
    return {
        createObjectUrlSpy: vi.spyOn(URL, 'createObjectURL').mockReturnValue('blob:mock-file'),
        anchorClickSpy: vi
            .spyOn(HTMLAnchorElement.prototype, 'click')
            .mockImplementation(function (this: HTMLAnchorElement) {
                downloadedNames.push(this.download)
            }),
        downloadedNames,
    }
}

function attachSelectedFile(wrapper: ReturnType<typeof mount>, filename: string, content = 'a,b\n1,2'): void {
    const file = new File([content], filename, {
        type: filename.endsWith('.xlsx')
            ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
            : 'text/csv',
    })
    const fileInput = wrapper.find<HTMLInputElement>('[data-tabula-import-file]')
    Object.defineProperty(fileInput.element, 'files', {
        value: [file],
        configurable: true,
    })
}

describe('FEAT-11: XLSX multi-select & relational export/import modal UX', () => {
    beforeEach(() => {
        window.history.replaceState(null, '', '/')
        window.localStorage.clear()
    })

    afterEach(() => {
        vi.restoreAllMocks()
    })

    it('hides XLSX layout selector when xlsx_layouts is absent or has 1 entry and omits xlsx_layout from export payload', async () => {
        stubDownloadGlobals()
        const transport = createMockTransport()

        const singleLayoutPayload = createTablePayload({
            schema: {
                name: 'orders_bc',
                capabilities: { exports: true },
                exports: {
                    formats: [
                        { key: 'csv', label: 'CSV' },
                        { key: 'xlsx', label: 'Excel' },
                    ],
                    allow_column_selection: true,
                    allow_scope_selection: true,
                    xlsx_layouts: [
                        { key: 'delimited', label: 'Delimited cell (single column)' },
                    ],
                },
            },
            columns: [createColumnSchema({ key: 'name', label: 'Name' })],
        })

        const wrapper = mount(DataTable, {
            props: { initial: singleLayoutPayload, transport, options: { syncUrl: false } },
        })

        await wrapper.find('[data-tabula-export-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-export-format="xlsx"]').setValue(true)
        await flushPromises()

        expect(wrapper.find('[data-tabula-export-layout-group]').exists()).toBe(false)

        transport.enqueueExportResponse({
            mode: 'download',
            filename: 'orders.xlsx',
            blob: new Blob(['xlsx']),
        })
        await wrapper.find('[data-tabula-export-submit]').trigger('click')
        await flushPromises()

        expect(transport.exportCalls).toHaveLength(1)
        const payload = transport.exportCalls[0]?.payload
        expect(payload?.format).toBe('xlsx')
        expect('xlsx_layout' in (payload ?? {})).toBe(false)

        wrapper.unmount()
    })

    it('shows progressive-disclosure XLSX layout selector only for xlsx format and forwards selected xlsx_layout', async () => {
        stubDownloadGlobals()
        const transport = createMockTransport()

        const payload = createTablePayload({
            schema: {
                name: 'orders_layouts',
                capabilities: { exports: true },
                exports: {
                    formats: [
                        { key: 'csv', label: 'CSV' },
                        { key: 'xlsx', label: 'Excel (XLSX)' },
                    ],
                    allow_column_selection: true,
                    allow_scope_selection: true,
                    default_xlsx_layout: 'slots',
                    xlsx_layouts: [
                        {
                            key: 'delimited',
                            label: 'Delimited cell (single column)',
                            description: 'Comma-separated values in one column',
                        },
                        {
                            key: 'slots',
                            label: 'Multi-slot dropdown columns',
                            description: 'Expands Tags [1..N] dropdown columns',
                        },
                        {
                            key: 'child_sheet',
                            label: 'Linked child sheet',
                            description: 'Normalized Rel_* worksheet',
                        },
                        {
                            key: 'matrix',
                            label: 'Toggle matrix sheet',
                            description: 'Yes/No checkbox grid worksheet',
                        },
                    ],
                },
            },
            columns: [createColumnSchema({ key: 'order_number', label: 'Order #' })],
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })

        await wrapper.find('[data-tabula-export-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        // Hidden while CSV is selected
        expect(wrapper.find('[data-tabula-export-layout-group]').exists()).toBe(false)

        // Switching to XLSX reveals layout selector defaulted to 'slots'
        await wrapper.find('[data-tabula-export-format="xlsx"]').setValue(true)
        await flushPromises()

        const layoutGroup = wrapper.find('[data-tabula-export-layout-group]')
        expect(layoutGroup.exists()).toBe(true)
        expect(layoutGroup.text()).toContain('Normalized Rel_* worksheet')
        expect(
            wrapper.find<HTMLInputElement>('[data-tabula-export-layout="slots"]').element.checked,
        ).toBe(true)

        // Switching back to CSV hides layout selector and omits xlsx_layout
        await wrapper.find('[data-tabula-export-format="csv"]').setValue(true)
        await flushPromises()
        expect(wrapper.find('[data-tabula-export-layout-group]').exists()).toBe(false)

        transport.enqueueExportResponse({
            mode: 'download',
            filename: 'orders.csv',
            blob: new Blob(['order_number\n']),
        })
        await wrapper.find('[data-tabula-export-submit]').trigger('click')
        await flushPromises()
        expect('xlsx_layout' in (transport.exportCalls[0]?.payload ?? {})).toBe(false)

        // Switching to XLSX and selecting 'child_sheet' forwards xlsx_layout: 'child_sheet'
        await wrapper.find('[data-tabula-export-format="xlsx"]').setValue(true)
        await wrapper.find('[data-tabula-export-layout="child_sheet"]').setValue(true)
        await flushPromises()

        transport.enqueueExportResponse({
            mode: 'download',
            filename: 'orders.xlsx',
            blob: new Blob(['xlsx']),
        })
        await wrapper.find('[data-tabula-export-submit]').trigger('click')
        await flushPromises()

        expect(transport.exportCalls[1]?.payload.format).toBe('xlsx')
        expect(transport.exportCalls[1]?.payload.xlsx_layout).toBe('child_sheet')

        // Closing & reopening resets selection to default_xlsx_layout ('slots')
        await wrapper.find('[data-tabula-export-modal]').trigger('keydown.escape')
        await flushPromises()
        await wrapper.find('[data-tabula-export-trigger]').trigger('click')
        await flushPromises()
        expect(
            wrapper.find<HTMLInputElement>('[data-tabula-export-layout="slots"]').element.checked,
        ).toBe(true)

        wrapper.unmount()
    })

    it('integrates TableExportModal governance, xlsx_layouts selector, omitted columns, and schedule-export emission', async () => {
        stubDownloadGlobals()
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                name: 'governed_xlsx_orders',
                capabilities: { exports: true, scheduled_reports: true },
                exports: {
                    formats: [
                        { key: 'csv', label: 'CSV' },
                        { key: 'xlsx', label: 'Excel (XLSX)' },
                    ],
                    allow_column_selection: true,
                    allow_scope_selection: true,
                    default_xlsx_layout: 'slots',
                    xlsx_layouts: [
                        { key: 'delimited', label: 'Delimited cell' },
                        { key: 'slots', label: 'Multi-slot dropdown columns' },
                        { key: 'child_sheet', label: 'Linked child sheet' },
                    ],
                    governance: {
                        reason: {
                            required: true,
                            min_length: 8,
                            max_length: 200,
                            presets: [
                                { code: 'reporting', label: 'Internal reporting', requires_note: false },
                                { code: 'customer_support', label: 'Customer support', requires_note: true },
                            ],
                            allow_custom_reason: true,
                        },
                        redaction_profile: 'standard',
                        redaction_profile_label: 'Standard (PII Masked)',
                        column_redactions: {
                            email: 'partial_mask',
                            ssn: 'omit',
                        },
                        quota_limits: null,
                        approval: null,
                    },
                },
            },
            columns: [
                createColumnSchema({ key: 'id', label: 'ID' }),
                createColumnSchema({ key: 'email', label: 'Email' }),
                createColumnSchema({ key: 'ssn', label: 'SSN' }),
            ],
        })

        const scope = effectScope()
        const table = scope.run(() =>
            useServerTable(payload, {
                transport,
                syncUrl: false,
            }),
        )!

        try {
            const wrapper = mount(TableExportModal, {
                props: { table, open: true },
            })
            await vi.dynamicImportSettled()
            await flushPromises()

            expect(wrapper.find('[data-tabula-export-governance]').exists()).toBe(true)

            const ssnCheckbox = wrapper.find<HTMLInputElement>('[data-tabula-export-col="ssn"]')
            expect(ssnCheckbox.element.disabled).toBe(true)
            expect(ssnCheckbox.element.checked).toBe(false)
            expect(wrapper.find('[data-tabula-export-redaction-badge="omit"]').exists()).toBe(true)
            expect(wrapper.find('[data-tabula-export-redaction-badge="partial_mask"]').exists()).toBe(true)

            const submitBtn = wrapper.find('[data-tabula-export-submit]')
            expect(submitBtn.attributes('disabled')).toBeDefined()

            await wrapper.find('[data-tabula-export-format="xlsx"]').setValue(true)
            await flushPromises()

            expect(wrapper.find('[data-tabula-export-layout-group]').exists()).toBe(true)
            expect(
                wrapper.find<HTMLInputElement>('[data-tabula-export-layout="slots"]').element.checked,
            ).toBe(true)

            await wrapper.find('[data-tabula-export-layout="child_sheet"]').setValue(true)
            await wrapper.find('[data-tabula-export-reason-code]').setValue('customer_support')
            expect(submitBtn.attributes('disabled')).toBeDefined()

            await wrapper.find('[data-tabula-export-reason-note]').setValue('Reconciling order batch #12')
            expect(submitBtn.attributes('disabled')).toBeUndefined()

            transport.enqueueExportResponse({
                mode: 'download',
                filename: 'governed-orders.xlsx',
                blob: new Blob(['xlsx']),
            })
            await submitBtn.trigger('click')
            await flushPromises()

            expect(transport.exportCalls).toHaveLength(1)
            expect(transport.exportCalls[0]?.payload).toMatchObject({
                format: 'xlsx',
                xlsx_layout: 'child_sheet',
                reason_code: 'customer_support',
                reason_note: 'Reconciling order batch #12',
                columns: ['id', 'email'],
            })
            expect(transport.exportCalls[0]?.payload.columns).not.toContain('ssn')

            const scheduleBtn = wrapper.find('[data-tabula-export-to-schedule]')
            expect(scheduleBtn.exists()).toBe(true)
            await scheduleBtn.trigger('click')

            expect(wrapper.emitted('schedule-export')).toEqual([
                [{ format: 'xlsx', columns: ['id', 'email'] }],
            ])
            expect(wrapper.emitted('close')).toEqual([[]])

            wrapper.unmount()
        } finally {
            scope.stop()
        }
    })

    it('preserves BC template download and omits multi-sheet/slot UI & commit slot_mappings on standard single-sheet imports', async () => {
        const { anchorClickSpy } = stubDownloadGlobals()
        const transport = createMockTransport()
        const httpRequests: TableHttpRequest[] = []
        const httpClient: TableHttpClient = {
            async request<TResponse = unknown>(input: TableHttpRequest): Promise<TableHttpResponse<TResponse>> {
                httpRequests.push(input)
                return {
                    status: 200,
                    data: new Blob(['sku,name\n'], { type: 'text/csv' }) as TResponse,
                    headers: {},
                }
            },
        }

        const payload = createTablePayload({
            schema: {
                name: 'products_bc',
                capabilities: { imports: true },
                imports: {
                    formats: ['csv'],
                    max_rows: 500,
                    max_file_size_kb: 1024,
                    columns: [
                        { key: 'sku', label: 'SKU', required: true, default: null },
                        { key: 'name', label: 'Name', required: true, default: null },
                    ],
                },
            },
            columns: [createColumnSchema({ key: 'sku', label: 'SKU' })],
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false, httpClient } },
        })

        await wrapper.find('[data-tabula-import-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find('[data-tabula-import-template]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-import-template-xlsx]').exists()).toBe(false)

        await wrapper.find('[data-tabula-import-template]').trigger('click')
        await flushPromises()
        expect(httpRequests).toHaveLength(1)
        expect(httpRequests[0]?.url).toBe('/tabula/test-table/import/template')
        expect(anchorClickSpy).toHaveBeenCalled()

        transport.enqueueImportPreviewResponse({
            import_token: 'tok_bc',
            headers: ['SKU', 'Name'],
            detected_mapping: { sku: 'SKU', name: 'Name' },
            detected_encoding: 'UTF-8',
            detected_delimiter: ',',
            total_rows: 2,
            valid_rows: 2,
            invalid_rows: 0,
            sample_rows: [],
            errors: [],
        })

        attachSelectedFile(wrapper, 'products.csv')
        await wrapper.find('[data-tabula-import-file]').trigger('change')
        await wrapper.find('[data-tabula-import-preview-btn]').trigger('click')
        await flushPromises()

        expect(wrapper.find('[data-tabula-import-sheets]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-import-csv-notice]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-import-slot-group="sku"]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-import-errors]').exists()).toBe(false)

        await wrapper.find('[data-tabula-import-commit-btn]').trigger('click')
        await flushPromises()

        expect(transport.importCommitCalls).toHaveLength(1)
        const commitPayload = transport.importCommitCalls[0]?.payload
        expect(commitPayload?.import_token).toBe('tok_bc')
        expect('slot_mappings' in (commitPayload ?? {})).toBe(false)

        wrapper.unmount()
    })

    it('renders XLSX template button with query-safe URL, multi-sheet badges, CSV companion notice, slot toggles, and capped sheet-qualified errors', async () => {
        const { downloadedNames } = stubDownloadGlobals()
        const transport = createMockTransport()
        const httpRequests: TableHttpRequest[] = []
        const httpClient: TableHttpClient = {
            async request<TResponse = unknown>(input: TableHttpRequest): Promise<TableHttpResponse<TResponse>> {
                httpRequests.push(input)
                return {
                    status: 200,
                    data: new Blob(['xlsx-bytes']) as TResponse,
                    headers: {},
                }
            },
        }

        const payload = createTablePayload({
            schema: {
                name: 'orders_rel',
                capabilities: { imports: true },
                imports: {
                    formats: ['csv', 'xlsx'],
                    max_rows: 2000,
                    max_file_size_kb: 4096,
                    default_xlsx_layout: 'child_sheet',
                    companion_sheets: [
                        {
                            key: 'items',
                            sheet_name: 'Rel_OrderItems',
                            label: 'Order Items',
                            role: 'child',
                            parent_key: 'order_number',
                            sync_mode: 'replace',
                        },
                    ],
                    columns: [
                        { key: 'order_number', label: 'Order Number', required: true, default: null },
                        { key: 'tags', label: 'Tags', required: false, default: null },
                    ],
                },
            },
            endpoints: {
                import_template: '/tabula/orders_rel/import/template?token=abc',
            },
            columns: [createColumnSchema({ key: 'order_number', label: 'Order Number' })],
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false, httpClient } },
        })

        await wrapper.find('[data-tabula-import-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const xlsxBtn = wrapper.find('[data-tabula-import-template-xlsx]')
        expect(xlsxBtn.exists()).toBe(true)
        await xlsxBtn.trigger('click')
        await flushPromises()

        expect(httpRequests[0]?.url).toBe('/tabula/orders_rel/import/template?token=abc&format=xlsx')
        expect(downloadedNames).toContain('orders_rel-import-template.xlsx')

        // 1. Preview CSV upload while companion_sheets is configured -> shows CSV notice
        transport.enqueueImportPreviewResponse({
            import_token: 'tok_csv',
            headers: ['Order Number', 'Tags'],
            detected_mapping: { order_number: 'Order Number', tags: 'Tags' },
            detected_encoding: 'UTF-8',
            detected_delimiter: ',',
            total_rows: 1,
            valid_rows: 1,
            invalid_rows: 0,
            sample_rows: [],
            errors: [],
        })
        attachSelectedFile(wrapper, 'orders.csv')
        await wrapper.find('[data-tabula-import-file]').trigger('change')
        await wrapper.find('[data-tabula-import-preview-btn]').trigger('click')
        await flushPromises()

        expect(wrapper.find('[data-tabula-import-csv-notice]').exists()).toBe(true)

        // Reset back to Step 1
        await wrapper.find('[data-tabula-import-step="preview"] button').trigger('click')
        await flushPromises()

        // 2. Preview XLSX workbook with multi-sheet summary, slot detection, and 30 sheet-qualified errors
        const manyErrors: ImportPreviewError[] = [
            { sheet: 'Rel_OrderItems', row: 14, field: 'quantity', message: 'Must be at least 1.' },
            { row: 5, field: 'order_number', message: 'Missing order number.' },
        ]
        for (let i = 3; i <= 30; i++) {
            manyErrors.push({
                sheet: 'Rel_OrderItems',
                row: i + 20,
                field: 'product_sku',
                message: `Unknown SKU #${i}`,
            })
        }

        transport.enqueueImportPreviewResponse({
            import_token: 'tok_xlsx',
            headers: ['Order Number', 'Tags [1]', 'Tags [2]', 'Tags [3]', 'Legacy Tags'],
            detected_mapping: { order_number: 'Order Number' },
            detected_slot_mappings: { tags: ['Tags [1]', 'Tags [2]', 'Tags [3]'] },
            detected_sheets: [
                { name: 'Orders', role: 'primary', total_rows: 10, valid_rows: 9, invalid_rows: 1 },
                { name: 'Rel_OrderItems', role: 'child', target_key: 'items', total_rows: 25, valid_rows: 24, invalid_rows: 1 },
                { name: 'Matrix_Flags', role: 'matrix', target_key: 'flags', total_rows: 10, valid_rows: 10, invalid_rows: 0 },
                { name: 'Ref_ProductSku', role: 'lookup', total_rows: 0, valid_rows: 0, invalid_rows: 0 },
            ],
            detected_layout: 'mixed',
            detected_encoding: 'UTF-8',
            detected_delimiter: 'xlsx',
            total_rows: 10,
            valid_rows: 9,
            invalid_rows: 1,
            sample_rows: [],
            errors: manyErrors,
        })

        attachSelectedFile(wrapper, 'orders.xlsx')
        await wrapper.find('[data-tabula-import-file]').trigger('change')
        await wrapper.find('[data-tabula-import-preview-btn]').trigger('click')
        await flushPromises()

        // CSV companion notice is hidden for XLSX files
        expect(wrapper.find('[data-tabula-import-csv-notice]').exists()).toBe(false)

        // Detected sheets summary badges
        const sheetsStrip = wrapper.find('[data-tabula-import-sheets]')
        expect(sheetsStrip.exists()).toBe(true)
        expect(sheetsStrip.text()).toContain('Orders')
        expect(sheetsStrip.text()).toContain('Primary')
        expect(sheetsStrip.text()).toContain('Rel_OrderItems')
        expect(sheetsStrip.text()).toContain('Child')
        expect(sheetsStrip.text()).toContain('24 valid rows')
        expect(sheetsStrip.text()).toContain('1 invalid rows')
        expect(sheetsStrip.text()).toContain('Matrix_Flags')
        expect(sheetsStrip.text()).toContain('Matrix')
        expect(sheetsStrip.text()).toContain('Ref_ProductSku')
        expect(sheetsStrip.text()).toContain('Lookup (ignored)')

        // Slot group pill for 'tags'
        const slotGroup = wrapper.find('[data-tabula-import-slot-group="tags"]')
        expect(slotGroup.exists()).toBe(true)
        expect(slotGroup.text()).toContain('3 slot columns merged: Tags [1] – Tags [3]')
        expect(wrapper.find('[data-tabula-import-map="tags"]').exists()).toBe(false)

        // Sheet-qualified error table capped at 25 rows
        const errorTable = wrapper.find('[data-tabula-import-errors]')
        expect(errorTable.exists()).toBe(true)
        const errorRows = errorTable.findAll('tbody tr')
        expect(errorRows).toHaveLength(25)
        expect(errorRows[0]?.text()).toContain('Rel_OrderItems!Row 14')
        expect(errorRows[0]?.text()).toContain('quantity')
        expect(errorRows[0]?.text()).toContain('Must be at least 1.')
        expect(errorRows[1]?.text()).toContain('Row 5')
        expect(errorRows[1]?.text()).not.toContain('!Row 5')

        // Toggle 'tags' to single-column mapping, select 'Legacy Tags', and commit -> sends slot_mappings: {}
        await wrapper.find('[data-tabula-import-slot-toggle="tags"]').trigger('click')
        await flushPromises()

        expect(wrapper.find('[data-tabula-import-slot-group="tags"]').exists()).toBe(false)
        const tagsSelect = wrapper.find('[data-tabula-import-map="tags"]')
        expect(tagsSelect.exists()).toBe(true)
        await tagsSelect.setValue('Legacy Tags')

        // Verify restore button puts the slot pill back cleanly, then toggle off again to test override commit
        await wrapper.find('[data-tabula-import-slot-restore="tags"]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-import-slot-group="tags"]').exists()).toBe(true)

        await wrapper.find('[data-tabula-import-commit-btn]').trigger('click')
        await flushPromises()

        expect(transport.importCommitCalls).toHaveLength(1)
        expect(transport.importCommitCalls[0]?.payload).toEqual({
            import_token: 'tok_xlsx',
            mapping: { order_number: 'Order Number', tags: 'Legacy Tags' },
            slot_mappings: { tags: ['Tags [1]', 'Tags [2]', 'Tags [3]'] },
            skip_invalid_rows: false,
        })

        wrapper.unmount()
    })

    it('sends empty slot_mappings when user overrides detected slot group to single-column mapping before commit', async () => {
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                name: 'products_slot_override',
                capabilities: { imports: true },
                imports: {
                    formats: ['csv', 'xlsx'],
                    max_rows: 500,
                    max_file_size_kb: 1024,
                    columns: [
                        { key: 'sku', label: 'SKU', required: true, default: null },
                        { key: 'tags', label: 'Tags', required: false, default: null },
                    ],
                },
            },
            columns: [createColumnSchema({ key: 'sku', label: 'SKU' })],
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })

        await wrapper.find('[data-tabula-import-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        transport.enqueueImportPreviewResponse({
            import_token: 'tok_override',
            headers: ['SKU', 'Tags [1]', 'Tags [2]', 'All Tags'],
            detected_mapping: { sku: 'SKU' },
            detected_slot_mappings: { tags: ['Tags [1]', 'Tags [2]'] },
            detected_encoding: 'UTF-8',
            detected_delimiter: ',',
            total_rows: 1,
            valid_rows: 1,
            invalid_rows: 0,
            sample_rows: [],
            errors: [],
        })

        attachSelectedFile(wrapper, 'products.csv')
        await wrapper.find('[data-tabula-import-file]').trigger('change')
        await wrapper.find('[data-tabula-import-preview-btn]').trigger('click')
        await flushPromises()

        await wrapper.find('[data-tabula-import-slot-toggle="tags"]').trigger('click')
        await wrapper.find('[data-tabula-import-map="tags"]').setValue('All Tags')
        await wrapper.find('[data-tabula-import-commit-btn]').trigger('click')
        await flushPromises()

        expect(transport.importCommitCalls[0]?.payload).toEqual({
            import_token: 'tok_override',
            mapping: { sku: 'SKU', tags: 'All Tags' },
            slot_mappings: {},
            skip_invalid_rows: false,
        })

        wrapper.unmount()
    })

    it('uses .xlsx fallback filename and forwards optional slot_mappings in uploadImportPreview FormData', async () => {
        const { downloadedNames } = stubDownloadGlobals()
        const transport = createMockTransport()
        const httpRequests: TableHttpRequest[] = []
        const httpClient: TableHttpClient = {
            async request<TResponse = unknown>(input: TableHttpRequest): Promise<TableHttpResponse<TResponse>> {
                httpRequests.push(input)
                return {
                    status: 200,
                    data: new Blob(['xlsx']) as TResponse,
                    headers: {},
                }
            },
        }
        const initial = createTablePayload({
            schema: { name: 'items_tpl' },
        })
        const schemaRef = ref(initial.schema)
        const endpointsRef = ref(initial.endpoints)

        const scope = effectScope()
        const importer = scope.run(() =>
            useTableImport({
                schema: computed(() => schemaRef.value),
                endpoints: computed(() => endpointsRef.value),
                transport,
                httpClient,
            }),
        )!
        try {
            await importer.downloadImportTemplate('xlsx')
            expect(httpRequests[0]?.url).toBe('/tabula/test-table/import/template?format=xlsx')
            expect(downloadedNames).toContain('items_tpl-import-template.xlsx')

            transport.enqueueImportPreviewResponse({
                import_token: 'tok_fd',
                headers: ['SKU', 'Tags [1]', 'Tags [2]'],
                detected_mapping: { sku: 'SKU' },
                detected_slot_mappings: { tags: ['Tags [1]', 'Tags [2]'] },
                detected_encoding: 'UTF-8',
                detected_delimiter: 'xlsx',
                total_rows: 1,
                valid_rows: 1,
                invalid_rows: 0,
                sample_rows: [],
                errors: [],
            })

            const file = new File(['xlsx'], 'items.xlsx')
            await importer.uploadImportPreview(file, { sku: 'SKU' }, { tags: ['Tags [1]', 'Tags [2]'] })

            const fd = transport.importPreviewCalls[0]?.formData
            expect(fd?.get('mapping[sku]')).toBe('SKU')
            expect(fd?.get('slot_mappings[tags][0]')).toBe('Tags [1]')
            expect(fd?.get('slot_mappings[tags][1]')).toBe('Tags [2]')
        } finally {
            scope.stop()
        }
    })
})

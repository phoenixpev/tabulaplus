import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, nextTick } from 'vue'
import DataTable from '../../resources/js/components/DataTable.vue'
import { tableLinkBus } from '../../resources/js/composables/useTableLinkBus'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import {
    createColumnSchema,
    createFilterSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import type { TableHttpClient, TableHttpRequest, TableHttpResponse } from '../../resources/js/types/transport'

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

describe('M3: client/server preferences, saved & locked views, export, import, link bus, and filter layouts', () => {
    beforeEach(() => {
        window.history.replaceState(null, '', '/')
        window.localStorage.clear()
        tableLinkBus.reset()
    })

    afterEach(() => {
        vi.useRealTimers()
    })

    it('hydrates client preferences SSR-safely with user+tenant scope isolation, schema_version keys, and server driver sync', async () => {
        const scopeA = 'tenant_1:user_7'
        const scopeB = 'tenant_2:user_9'

        window.localStorage.setItem(
            `tabula:${scopeA}:orders:v2`,
            JSON.stringify({
                density: 'spacious',
                wrap_mode: 'wrap',
                per_page: 50,
                columns: {
                    visible: ['code', 'name'],
                    order: ['code', 'name'],
                    pinned: { left: ['code'], right: [] },
                    widths: { code: 220 },
                },
            }),
        )
        // Stale v1 entry and different tenant/user entry must be ignored.
        window.localStorage.setItem(
            `tabula:${scopeA}:orders:v1`,
            JSON.stringify({ density: 'compact' }),
        )
        window.localStorage.setItem(
            `tabula:${scopeB}:orders:v2`,
            JSON.stringify({ density: 'compact' }),
        )

        const payload = createTablePayload({
            schema: {
                name: 'orders',
                schema_version: 2,
                preference_driver: 'client',
                default_density: 'comfortable',
                per_page_options: [15, 25, 50],
                column_sets: [
                    { key: 'compact_set', label: 'Compact Set', columns: ['name'] },
                ],
                capabilities: {
                    column_visibility: true,
                    column_ordering: true,
                    column_pinning: true,
                    density_toggle: true,
                },
            },
            columns: [
                createColumnSchema({ key: 'name', label: 'Name', toggleable: true, pinnable: true }),
                createColumnSchema({ key: 'code', label: 'Code', toggleable: true, pinnable: true }),
                createColumnSchema({ key: 'new_col', label: 'Added Later', toggleable: true }),
            ],
            dynamic: {
                client_storage_scope: scopeA,
            },
        })

        // Inspect setup()-phase SSR values before onMounted runs.
        let setupDensity = ''
        const SsrCheck = defineComponent({
            setup() {
                const state = useServerTable(payload, { syncUrl: false })
                setupDensity = state.density.value
                return () => h('div', { 'data-density': state.density.value }, state.density.value)
            },
        })
        const ssrWrap = mount(SsrCheck)
        expect(setupDensity).toBe('comfortable')
        await flushPromises()
        expect(ssrWrap.find('div').attributes('data-density')).toBe('spacious')
        ssrWrap.unmount()

        // Full DataTable with <TableColumnCustomizer> interaction
        const transport = createMockTransport()
        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        // Hydrated columns follow ['code', 'name', 'new_col'] (new schema col reconciled visible)
        await wrapper.find('[data-tabula-column-customizer-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(wrapper.find('[data-tabula-column-customizer]').exists()).toBe(true)

        const colRows = wrapper
            .findAll('[data-tabula-customizer-col]')
            .map((el) => el.attributes('data-tabula-customizer-col'))
        expect(colRows).toEqual(['code', 'name', 'new_col'])

        const codeCheckbox = wrapper.find<HTMLInputElement>('[data-tabula-col-toggle="code"]')
        expect(codeCheckbox.element.checked).toBe(true)

        vi.useFakeTimers()

        // Move 'new_col' up cleanly via keyboard-accessible button
        await wrapper.find('[data-tabula-col-up="new_col"]').trigger('click')
        const reorderedCols = wrapper
            .findAll('[data-tabula-customizer-col]')
            .map((el) => el.attributes('data-tabula-customizer-col'))
        expect(reorderedCols).toEqual(['code', 'new_col', 'name'])

        // Apply ColumnSet quick button
        await wrapper.find('[data-tabula-column-set="compact_set"]').trigger('click')
        expect(wrapper.find<HTMLInputElement>('[data-tabula-col-toggle="code"]').element.checked).toBe(false)
        expect(wrapper.find<HTMLInputElement>('[data-tabula-col-toggle="name"]').element.checked).toBe(true)

        // Wrap mode toggle persists locally (debounced)
        await wrapper.find('[data-tabula-wrap-option="wrap"]').trigger('click')
        await nextTick()
        vi.advanceTimersByTime(250)
        const updatedRaw = window.localStorage.getItem(`tabula:${scopeA}:orders:v2`)
        expect(updatedRaw).not.toBeNull()
        const parsedStored = JSON.parse(updatedRaw ?? '{}') as { wrap_mode?: string }
        expect(parsedStored.wrap_mode).toBe('wrap')

        // Reset restores schema defaults and does NOT re-persist defaults into localStorage
        await wrapper.find('[data-tabula-columns-reset]').trigger('click')
        await flushPromises()
        vi.advanceTimersByTime(250)
        vi.useRealTimers()
        expect(wrapper.findAll('[data-tabula-customizer-col]').map((el) => el.attributes('data-tabula-customizer-col'))).toEqual([
            'name',
            'code',
            'new_col',
        ])
        expect(window.localStorage.getItem(`tabula:${scopeA}:orders:v2`)).toBeNull()
        wrapper.unmount()

        // Server-backed preference driver ('database') delegates save & reset without wrap_mode and keeps localStorage cleared after reset
        const serverTransport = createMockTransport()
        const serverPayload = createTablePayload({
            schema: {
                name: 'orders_db',
                preference_driver: 'database',
                capabilities: {
                    column_visibility: true,
                    density_toggle: true,
                },
            },
            columns: [
                createColumnSchema({ key: 'name', label: 'Name', toggleable: true }),
                createColumnSchema({ key: 'code', label: 'Code', toggleable: true }),
            ],
        })
        const serverWrapper = mount(DataTable, {
            props: { initial: serverPayload, transport: serverTransport, options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()
        await serverWrapper.find('[data-tabula-column-customizer-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        await serverWrapper.find('[data-tabula-density-option="compact"]').trigger('click')
        vi.useFakeTimers()
        await serverWrapper.find('[data-tabula-wrap-option="wrap"]').trigger('click')
        await flushPromises()
        vi.advanceTimersByTime(250)

        expect(window.localStorage.getItem('tabula:orders_db:orders_db:v1')).not.toBeNull()

        const saveCall = serverTransport.setCalls.find(
            (call) => call.payload.operation === 'save_preferences',
        )
        expect(saveCall).toBeDefined()
        if (saveCall && saveCall.payload.operation === 'save_preferences') {
            expect(saveCall.payload.density).toBe('compact')
            expect('wrap_mode' in saveCall.payload).toBe(false)
        }

        await serverWrapper.find('[data-tabula-columns-reset]').trigger('click')
        await flushPromises()
        vi.advanceTimersByTime(250)
        vi.useRealTimers()
        expect(
            serverTransport.setCalls.some((call) => call.payload.operation === 'reset_preferences'),
        ).toBe(true)
        expect(window.localStorage.getItem('tabula:orders_db:orders_db:v1')).toBeNull()

        serverWrapper.unmount()
    })

    it('renders saved/locked team views in TableViewsBar, blocks edit/delete on locked view, allows duplicate_view, and creates shareable snapshots', async () => {
        const transport = createMockTransport()
        const writeText = vi.fn().mockResolvedValue(undefined)
        Object.defineProperty(navigator, 'clipboard', {
            value: { writeText },
            configurable: true,
        })

        const payload = createTablePayload({
            schema: {
                name: 'invoices',
                preference_driver: 'database',
                capabilities: {
                    saved_views: true,
                    shared_views: true,
                    shareable_snapshots: true,
                },
            },
            columns: [createColumnSchema({ key: 'number', label: 'Invoice #' })],
            filters: [
                createFilterSchema({
                    key: 'status',
                    label: 'Status',
                    type: 'select',
                    options: [{ value: 'overdue', label: 'Overdue' }],
                }),
            ],
            dynamic: {
                views: [
                    {
                        id: 'preset:overdue',
                        name: 'Overdue Invoices',
                        group: 'Presets',
                        is_preset: true,
                        is_shared: false,
                        is_locked: false,
                        is_pinned: true,
                        is_default: false,
                        can_edit: false,
                        state: { filters: { status: 'overdue' } },
                    },
                    {
                        id: 'team_locked_1',
                        name: 'Finance Q4 Locked',
                        group: 'Finance',
                        is_preset: false,
                        is_shared: true,
                        is_locked: true,
                        is_pinned: false,
                        is_default: false,
                        can_edit: false,
                        state: { sort: [{ column: 'number', direction: 'desc' }] },
                    },
                    {
                        id: 'personal_1',
                        name: 'My Personal View',
                        group: null,
                        is_preset: false,
                        is_shared: false,
                        is_locked: false,
                        is_pinned: false,
                        is_default: false,
                        can_edit: true,
                        state: { search: 'acme' },
                    },
                ],
            },
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find('[data-tabula-views-bar]').exists()).toBe(true)

        // Locked team view renders lock badge and disables edit & delete buttons
        const lockedItem = wrapper.find('[data-tabula-view-item="team_locked_1"]')
        expect(lockedItem.find('[data-tabula-view-locked]').exists()).toBe(true)
        expect(lockedItem.find('[data-tabula-view-edit="team_locked_1"]').attributes('disabled')).toBeDefined()
        expect(lockedItem.find('[data-tabula-view-delete="team_locked_1"]').attributes('disabled')).toBeDefined()

        // Duplicate locked team view calls operation: 'duplicate_view'
        await lockedItem.find('[data-tabula-view-duplicate="team_locked_1"]').trigger('click')
        await flushPromises()
        const dupCall = transport.setCalls.find((call) => call.payload.operation === 'duplicate_view')
        expect(dupCall).toBeDefined()
        if (dupCall && dupCall.payload.operation === 'duplicate_view') {
            expect(dupCall.payload.view_id).toBe('team_locked_1')
        }

        // Personal view delete works when can_edit is true
        await wrapper.find('[data-tabula-view-delete="personal_1"]').trigger('click')
        await flushPromises()
        expect(
            transport.setCalls.some(
                (call) =>
                    call.payload.operation === 'delete_view' &&
                    call.payload.view_id === 'personal_1',
            ),
        ).toBe(true)
        expect(wrapper.find('[data-tabula-view-item="personal_1"]').exists()).toBe(false)

        // Save View modal opens with focus trap, saves new shared view cleanly
        await wrapper.find('[data-tabula-save-view-btn]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-views-modal]').exists()).toBe(true)

        await wrapper.find('#tabula-view-name-invoices').setValue('Weekly Operations')
        await wrapper.find('#tabula-view-group-invoices').setValue('Ops')
        await wrapper.find('[data-tabula-save-view-submit]').trigger('submit')
        await flushPromises()

        const saveViewCall = transport.setCalls.find((call) => call.payload.operation === 'save_view')
        expect(saveViewCall).toBeDefined()
        if (saveViewCall && saveViewCall.payload.operation === 'save_view') {
            expect(saveViewCall.payload.name).toBe('Weekly Operations')
            expect(saveViewCall.payload.group).toBe('Ops')
        }
        expect(wrapper.find('[data-tabula-views-modal]').exists()).toBe(false)

        // ShareableSnapshot "Copy link" triggers create_snapshot & copies to clipboard
        transport.enqueueSetResponse({
            ok: true,
            snapshot_id: 'snap_99',
            url: 'https://app.test/orders?tb_s=snap_99',
        })
        await wrapper.find('[data-tabula-copy-snapshot-btn]').trigger('click')
        await flushPromises()

        expect(
            transport.setCalls.some((call) => call.payload.operation === 'create_snapshot'),
        ).toBe(true)
        expect(writeText).toHaveBeenCalledWith('https://app.test/orders?tb_s=snap_99')
        expect(wrapper.find('[data-tabula-snapshot-copied]').exists()).toBe(true)

        wrapper.unmount()
    })

    it('handles sync blob downloads and queued 202 export status polling in TableExportModal', async () => {
        vi.useFakeTimers()
        const transport = createMockTransport()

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
        const createObjectUrlSpy = vi.spyOn(URL, 'createObjectURL').mockReturnValue('blob:mock-export')
        const anchorClickSpy = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {})

        const payload = createTablePayload({
            schema: {
                name: 'export_orders',
                capabilities: { exports: true },
                exports: {
                    formats: [
                        { key: 'csv', label: 'CSV' },
                        { key: 'xlsx', label: 'Excel' },
                    ],
                    allow_column_selection: true,
                    allow_scope_selection: true,
                },
            },
            columns: [
                createColumnSchema({ key: 'name', label: 'Customer' }),
                createColumnSchema({ key: 'total', label: 'Total' }),
            ],
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
            attachTo: document.body,
        })

        const exportTrigger = wrapper.find('[data-tabula-export-trigger]')
        ;(exportTrigger.element as HTMLElement).focus()
        await exportTrigger.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        const exportModal = wrapper.find('[data-tabula-export-modal]')
        expect(exportModal.exists()).toBe(true)
        expect(exportModal.element.contains(document.activeElement)).toBe(true)

        // 1. Sync download response
        const blob = new Blob(['name,total\nAlice,100'], { type: 'text/csv' })
        transport.enqueueExportResponse({
            mode: 'download',
            filename: 'orders-sync.csv',
            blob,
        })
        await wrapper.find('[data-tabula-export-submit]').trigger('click')
        await flushPromises()
        expect(createObjectUrlSpy).toHaveBeenCalledWith(blob)
        expect(anchorClickSpy).toHaveBeenCalled()

        // 2. Queued 202 response + polling until completed
        transport.enqueueExportResponse({
            mode: 'queued',
            export_id: 'exp_42',
            status: 'processing',
            status_url: '/tabula/export_orders/export/exp_42',
            poll_interval_ms: 200,
        })
        transport.enqueueExportStatusResponse({
            export_id: 'exp_42',
            status: 'processing',
            processed_rows: 50,
            total_rows: 100,
            download_url: null,
            error: null,
        })
        transport.enqueueExportStatusResponse({
            export_id: 'exp_42',
            status: 'completed',
            processed_rows: 100,
            total_rows: 100,
            download_url: 'https://app.test/downloads/orders-42.xlsx',
            error: null,
        })

        await wrapper.find('[data-tabula-export-format="xlsx"]').setValue(true)
        await wrapper.find('[data-tabula-export-submit]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-export-progress]').exists()).toBe(true)

        vi.advanceTimersByTime(220)
        await flushPromises()
        expect(wrapper.find('[data-tabula-export-progress]').text()).toContain('50 / 100')

        vi.advanceTimersByTime(220)
        await flushPromises()
        expect(wrapper.find('[data-tabula-export-ready]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-export-download]').exists()).toBe(true)

        // Closing export modal restores focus to trigger element
        await wrapper.find('[data-tabula-export-modal]').trigger('keydown.escape')
        await flushPromises()
        expect(wrapper.find('[data-tabula-export-modal]').exists()).toBe(false)
        expect(document.activeElement).toBe(exportTrigger.element)

        wrapper.unmount()
    })

    it('completes 3-step import wizard (preview metadata, mapping, error report, idempotent commit, and status polling)', async () => {
        vi.useFakeTimers()
        const transport = createMockTransport()
        const httpRequestSpy = vi.fn()
        const httpClient: TableHttpClient = {
            async request<TResponse = unknown>(
                input: TableHttpRequest,
            ): Promise<TableHttpResponse<TResponse>> {
                httpRequestSpy(input)
                return {
                    status: 200,
                    data: new Blob(['email,name\n'], { type: 'text/csv' }) as TResponse,
                    headers: {
                        'content-disposition': 'attachment; filename="orders-template.csv"',
                    },
                }
            },
        }

        if (typeof URL.createObjectURL !== 'function') {
            Object.defineProperty(URL, 'createObjectURL', {
                value: vi.fn(() => 'blob:template'),
                configurable: true,
            })
        }
        const blobSpy = vi.spyOn(URL, 'createObjectURL').mockReturnValue('blob:template')
        const anchorClickSpy = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {})

        const payload = createTablePayload({
            schema: {
                name: 'users_import',
                capabilities: { imports: true },
                imports: {
                    formats: ['csv'],
                    max_rows: 500,
                    max_file_size_kb: 2048,
                    columns: [
                        { key: 'email', label: 'Email Address', required: true, default: null },
                        { key: 'name', label: 'Full Name', required: false, default: '' },
                    ],
                },
            },
            columns: [createColumnSchema({ key: 'email', label: 'Email' })],
        })

        const wrapper = mount(DataTable, {
            props: {
                initial: payload,
                transport,
                options: { syncUrl: false, httpClient },
            },
            attachTo: document.body,
        })

        const importTrigger = wrapper.find('[data-tabula-import-trigger]')
        ;(importTrigger.element as HTMLElement).focus()
        await importTrigger.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        const importModal = wrapper.find('[data-tabula-import-modal]')
        expect(importModal.exists()).toBe(true)
        expect(importModal.element.contains(document.activeElement)).toBe(true)

        // Download template
        await wrapper.find('[data-tabula-import-template]').trigger('click')
        await flushPromises()
        expect(httpRequestSpy).toHaveBeenCalledTimes(1)
        expect(blobSpy).toHaveBeenCalled()
        expect(anchorClickSpy).toHaveBeenCalled()

        // Upload & preview
        transport.enqueueImportPreviewResponse({
            import_token: 'imp_tok_1',
            headers: ['EmailCol', 'NameCol'],
            detected_mapping: { email: 'EmailCol', name: 'NameCol' },
            detected_encoding: 'UTF-8',
            detected_delimiter: ',',
            total_rows: 10,
            valid_rows: 8,
            invalid_rows: 2,
            sample_rows: [{ EmailCol: 'a@test.com', NameCol: 'Alice' }],
            errors: [{ row: 4, field: 'email', message: 'Invalid email' }],
            error_report_url: 'https://app.test/imports/rejected-1.csv',
        })

        const file = new File(['EmailCol,NameCol\na@test.com,Alice'], 'users.csv', {
            type: 'text/csv',
        })
        const fileInput = wrapper.find<HTMLInputElement>('[data-tabula-import-file]')
        Object.defineProperty(fileInput.element, 'files', {
            value: [file],
            configurable: true,
        })
        await fileInput.trigger('change')
        await wrapper.find('[data-tabula-import-preview-btn]').trigger('click')
        await flushPromises()

        const summary = wrapper.find('[data-tabula-import-summary]')
        expect(summary.exists()).toBe(true)
        expect(summary.text()).toContain('8 valid rows')
        expect(summary.text()).toContain('2 invalid rows')
        expect(summary.text()).toContain('UTF-8')
        expect(wrapper.find('[data-tabula-import-error-report]').exists()).toBe(true)

        // Update mapping
        await wrapper.find('[data-tabula-import-map="name"]').setValue('NameCol')

        // Enqueue queued commit + status polling
        transport.enqueueImportCommitResponse({
            mode: 'queued',
            import_id: 'imp_run_99',
            status: 'processing',
            status_url: '/tabula/users_import/import/imp_run_99',
            poll_interval_ms: 150,
        })
        transport.enqueueImportStatusResponse({
            import_id: 'imp_run_99',
            status: 'completed',
            processed_rows: 8,
            total_rows: 8,
            imported: 6,
            updated: 2,
            skipped: 2,
            error_report_url: 'https://app.test/imports/rejected-1.csv',
            error: null,
        })

        await wrapper.find('[data-tabula-import-commit-btn]').trigger('click')
        await flushPromises()

        expect(transport.importCommitCalls).toHaveLength(1)
        expect(transport.importCommitCalls[0]?.options?.idempotencyKey).toBeTruthy()
        expect(transport.importCommitCalls[0]?.payload.import_token).toBe('imp_tok_1')

        vi.advanceTimersByTime(170)
        await flushPromises()
        const completed = wrapper.find('[data-tabula-import-completed]')
        expect(completed.exists()).toBe(true)
        expect(completed.text()).toContain('Imported: 6')
        expect(completed.text()).toContain('Updated: 2')

        // Closing import modal restores focus to trigger element
        await wrapper.find('[data-tabula-import-modal]').trigger('keydown.escape')
        await flushPromises()
        expect(wrapper.find('[data-tabula-import-modal]').exists()).toBe(false)
        expect(document.activeElement).toBe(importTrigger.element)

        wrapper.unmount()
    })

    it('synchronizes linkedFrom master-detail tables through useTableLinkBus', async () => {
        const masterTransport = createMockTransport()
        const childTransport = createMockTransport()

        const masterPayload = createTablePayload({
            schema: {
                name: 'customers',
                selection: { enabled: true, select_all_matching: false, summaries: [], match_columns: [], match_reason: null },
            },
            columns: [createColumnSchema({ key: 'name', label: 'Customer' })],
            rows: [
                createTableRow({ _key: 'cust_10', cells: { name: 'Acme Corp', customer_code: 'ACME-10' } }),
                createTableRow({ _key: 'cust_20', cells: { name: 'Beta Ltd', customer_code: 'BETA-20' } }),
            ],
        })

        const childPayload = createTablePayload({
            schema: {
                name: 'customer_orders',
                linked_from: {
                    source_table: 'customers',
                    target_filter: 'customer_code',
                    source_key: 'customer_code',
                    empty_behavior: 'show_empty',
                },
            },
            columns: [createColumnSchema({ key: 'order_number', label: 'Order #' })],
            filters: [
                createFilterSchema({
                    key: 'customer_code',
                    label: 'Customer',
                    type: 'select',
                    options: [
                        { value: 'ACME-10', label: 'Acme Corp' },
                        { value: 'BETA-20', label: 'Beta Ltd' },
                    ],
                }),
            ],
            rows: [createTableRow({ _key: 'ord_1', cells: { order_number: 'ORD-100' } })],
        })

        const masterWrapper = mount(DataTable, {
            props: { initial: masterPayload, transport: masterTransport, options: { syncUrl: false } },
        })
        const childWrapper = mount(DataTable, {
            props: { initial: childPayload, transport: childTransport, options: { syncUrl: false } },
        })

        // Initially no customer is selected -> linked child displays selection prompt
        expect(childWrapper.find('[data-tabula-linked-empty]').exists()).toBe(true)

        // Clicking row in master table publishes to TableLinkBus and filters child table
        await masterWrapper.find('[data-tabula-row="cust_10"]').trigger('click')
        await flushPromises()

        expect(childWrapper.find('[data-tabula-linked-empty]').exists()).toBe(false)
        expect(
            childTransport.getCalls.some(
                (call) => call.state.filters['customer_code'] === 'ACME-10',
            ),
        ).toBe(true)

        // Switching master selection updates child filter automatically
        await masterWrapper.find('[data-tabula-row="cust_20"]').trigger('click')
        await flushPromises()
        expect(
            childTransport.getCalls.some(
                (call) => call.state.filters['customer_code'] === 'BETA-20',
            ),
        ).toBe(true)

        masterWrapper.unmount()
        childWrapper.unmount()
    })

    it('renders FilterLayout modes (toolbar, popover, header_row, sidebar)', async () => {
        const baseFilters = [
            createFilterSchema({
                key: 'status',
                label: 'Status',
                type: 'select',
                options: [{ value: 'open', label: 'Open' }],
            }),
        ]
        const baseCols = [createColumnSchema({ key: 'status', label: 'Status' })]

        // 1. Popover layout
        const popoverWrapper = mount(DataTable, {
            props: {
                initial: createTablePayload({
                    schema: { filter_layout: 'popover' },
                    columns: baseCols,
                    filters: baseFilters,
                }),
                transport: createMockTransport(),
                options: { syncUrl: false },
            },
        })
        expect(popoverWrapper.find('[data-tabula-filters-popover-trigger]').exists()).toBe(true)
        expect(popoverWrapper.find('[data-tabula-filters-popover]').exists()).toBe(false)
        await popoverWrapper.find('[data-tabula-filters-popover-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(popoverWrapper.find('[data-tabula-filters-popover] [data-tabula-filter="status"]').exists()).toBe(true)
        popoverWrapper.unmount()

        // 2. Header row layout
        const headerRowWrapper = mount(DataTable, {
            props: {
                initial: createTablePayload({
                    schema: { filter_layout: 'header_row' },
                    columns: baseCols,
                    filters: baseFilters,
                }),
                transport: createMockTransport(),
                options: { syncUrl: false },
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(headerRowWrapper.find('thead tr[data-tabula-filter-header-row] [data-tabula-filter="status"]').exists()).toBe(true)
        expect(headerRowWrapper.find('[data-tabula-toolbar] [data-tabula-filter="status"]').exists()).toBe(false)
        headerRowWrapper.unmount()

        // 3. Sidebar layout
        const sidebarWrapper = mount(DataTable, {
            props: {
                initial: createTablePayload({
                    schema: { filter_layout: 'sidebar' },
                    columns: baseCols,
                    filters: baseFilters,
                }),
                transport: createMockTransport(),
                options: { syncUrl: false },
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(sidebarWrapper.find('aside[data-tabula-filter-sidebar] [data-tabula-filter="status"]').exists()).toBe(true)
        await sidebarWrapper.find('[data-tabula-filters-sidebar-trigger]').trigger('click')
        expect(sidebarWrapper.find('aside[data-tabula-filter-sidebar]').exists()).toBe(false)
        sidebarWrapper.unmount()
    })

    it('sends columns: [] when allow_column_selection is false, preserves page/per_page when scope is page, and disables submit with 0 selected columns', async () => {
        const transport = createMockTransport()
        if (typeof URL.createObjectURL !== 'function') {
            Object.defineProperty(URL, 'createObjectURL', {
                value: vi.fn(() => 'blob:mock-export'),
                configurable: true,
            })
        }
        if (typeof URL.revokeObjectURL !== 'function') {
            Object.defineProperty(URL, 'revokeObjectURL', {
                value: vi.fn(),
                configurable: true,
            })
        }
        vi.spyOn(URL, 'createObjectURL').mockReturnValue('blob:mock-export')
        vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {})

        // 1. allow_column_selection: false + scope: 'page' vs 'filtered'
        const fixedColPayload = createTablePayload({
            schema: {
                name: 'export_contract_fixed',
                capabilities: { exports: true },
                exports: {
                    formats: [{ key: 'csv', label: 'CSV' }],
                    allow_column_selection: false,
                    allow_scope_selection: true,
                },
            },
            columns: [
                createColumnSchema({ key: 'name', label: 'Customer' }),
                createColumnSchema({ key: 'total', label: 'Total' }),
            ],
            state: {
                page: 3,
                per_page: 25,
            },
            meta: {
                mode: 'offset',
                current_page: 3,
                per_page: 25,
                total: 100,
                last_page: 4,
            },
        })

        const fixedWrapper = mount(DataTable, {
            props: { initial: fixedColPayload, transport, options: { syncUrl: false } },
        })
        await fixedWrapper.find('[data-tabula-export-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(fixedWrapper.findAll('[data-tabula-export-col]')).toHaveLength(0)
        expect(fixedWrapper.find('[data-tabula-export-submit]').attributes('disabled')).toBeUndefined()

        // Export current page -> columns: [], query.page: 3, query.per_page: 25
        transport.enqueueExportResponse({
            mode: 'download',
            filename: 'page-3.csv',
            blob: new Blob(['csv']),
        })
        await fixedWrapper.find('[data-tabula-export-scope="page"]').setValue(true)
        await fixedWrapper.find('[data-tabula-export-submit]').trigger('click')
        await flushPromises()

        const pageCall = transport.exportCalls[0]
        expect(pageCall?.payload.scope).toBe('page')
        expect(pageCall?.payload.columns).toEqual([])
        expect(pageCall?.payload.query.page).toBe(3)
        expect(pageCall?.payload.query.per_page).toBe(25)
        expect('cursor' in (pageCall?.payload.query ?? {})).toBe(false)

        // Export filtered -> columns: [], pagination keys omitted
        transport.enqueueExportResponse({
            mode: 'download',
            filename: 'filtered.csv',
            blob: new Blob(['csv']),
        })
        await fixedWrapper.find('[data-tabula-export-scope="filtered"]').setValue(true)
        await fixedWrapper.find('[data-tabula-export-submit]').trigger('click')
        await flushPromises()

        const filteredCall = transport.exportCalls[1]
        expect(filteredCall?.payload.scope).toBe('filtered')
        expect(filteredCall?.payload.columns).toEqual([])
        expect('page' in (filteredCall?.payload.query ?? {})).toBe(false)
        expect('per_page' in (filteredCall?.payload.query ?? {})).toBe(false)
        expect('cursor' in (filteredCall?.payload.query ?? {})).toBe(false)
        fixedWrapper.unmount()

        // 2. allow_column_selection: true -> disables submit when 0 columns are selected; scope: 'selected' omits page/per_page
        const selectablePayload = createTablePayload({
            schema: {
                name: 'export_contract_selectable',
                capabilities: { exports: true, row_selection: true },
                exports: {
                    formats: [{ key: 'csv', label: 'CSV' }],
                    allow_column_selection: true,
                    allow_scope_selection: true,
                },
            },
            columns: [
                createColumnSchema({ key: 'name', label: 'Customer' }),
                createColumnSchema({ key: 'total', label: 'Total' }),
            ],
            rows: [createTableRow({ _key: 'r1', cells: { name: 'Alice', total: 100 } })],
            state: { page: 2, per_page: 10 },
        })

        const selWrapper = mount(DataTable, {
            props: { initial: selectablePayload, transport, options: { syncUrl: false } },
        })
        await selWrapper.find('[data-tabula-row="r1"] input[type="checkbox"]').setValue(true)
        await selWrapper.find('[data-tabula-export-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const nameCheckbox = selWrapper.find<HTMLInputElement>('[data-tabula-export-col="name"]')
        const totalCheckbox = selWrapper.find<HTMLInputElement>('[data-tabula-export-col="total"]')
        await nameCheckbox.setValue(false)
        await totalCheckbox.setValue(false)
        expect(selWrapper.find('[data-tabula-export-submit]').attributes('disabled')).toBeDefined()

        await nameCheckbox.setValue(true)
        expect(selWrapper.find('[data-tabula-export-submit]').attributes('disabled')).toBeUndefined()

        transport.enqueueExportResponse({
            mode: 'download',
            filename: 'selected.csv',
            blob: new Blob(['csv']),
        })
        await selWrapper.find('[data-tabula-export-scope="selected"]').setValue(true)
        await selWrapper.find('[data-tabula-export-submit]').trigger('click')
        await flushPromises()

        const selectedCall = transport.exportCalls[2]
        expect(selectedCall?.payload.scope).toBe('selected')
        expect(selectedCall?.payload.columns).toEqual(['name'])
        expect(selectedCall?.payload.keys).toEqual(['r1'])
        expect('page' in (selectedCall?.payload.query ?? {})).toBe(false)
        expect('per_page' in (selectedCall?.payload.query ?? {})).toBe(false)

        selWrapper.unmount()
    })
})

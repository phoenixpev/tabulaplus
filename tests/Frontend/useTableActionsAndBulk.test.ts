import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, nextTick, ref } from 'vue'
import DataTable from '../../resources/js/components/DataTable.vue'
import TableUndoToast from '../../resources/js/components/TableUndoToast.vue'
import {
    TableHttpError,
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import type { UndoToastItem, UseServerTableReturn } from '../../resources/js/types/components'
import type { ActionSchema } from '../../resources/js/types/schema'
import type { TableHttpClient, TableHttpRequest, TableHttpResponse } from '../../resources/js/types/transport'

const { mockRouter } = vi.hoisted(() => ({
    mockRouter: {
        get: vi.fn(),
        reload: vi.fn(),
        prefetch: vi.fn(),
        visit: vi.fn(),
    },
}))

vi.mock('@inertiajs/vue3', async () => {
    const vue = await import('vue')
    return {
        router: mockRouter,
        Link: vue.defineComponent({
            name: 'InertiaLinkStub',
            props: {
                href: { type: String, required: true },
            },
            setup(props, { attrs, slots }) {
                return () =>
                    vue.h('a', { ...attrs, href: props.href }, slots['default']?.())
            },
        }),
    }
})

vi.mock('virtual:tabula-env', () => ({
    hasTanStackQuery: false,
    createTanStackQueryTransport: undefined,
}))

type SampleActionInput =
    | (Partial<Extract<ActionSchema, { type: 'function' }>> & { key: string; type?: 'function' })
    | (Partial<Extract<ActionSchema, { type: 'download' }>> & { key: string; type: 'download' })
    | (Partial<Extract<ActionSchema, { type: 'frontend' }>> & { key: string; type: 'frontend' })
    | (Partial<Extract<ActionSchema, { type: 'route' }>> & { key: string; type: 'route' })
    | (Partial<Extract<ActionSchema, { type: 'modal' }>> & { key: string; type: 'modal' })
    | (Partial<Extract<ActionSchema, { type: 'group' }>> & { key: string; type: 'group' })

function createSampleAction(overrides: SampleActionInput): ActionSchema {
    const base = {
        key: overrides.key,
        label: overrides.label ?? overrides.key,
        icon: overrides.icon ?? null,
        variant: overrides.variant ?? 'default',
        confirm: overrides.confirm ?? null,
        fields: overrides.fields ?? [],
        ...(overrides.bulk_edit !== undefined ? { bulk_edit: overrides.bulk_edit } : {}),
        ...(overrides.max_records !== undefined ? { max_records: overrides.max_records } : {}),
        ...(overrides.match_columns !== undefined ? { match_columns: overrides.match_columns } : {}),
        ...(overrides.match_reason !== undefined ? { match_reason: overrides.match_reason } : {}),
    }

    if (overrides.type === 'frontend') {
        return {
            ...base,
            type: 'frontend',
            route: null,
            frontend: overrides.frontend ?? { event: overrides.key, data: {} },
        }
    }
    if (overrides.type === 'route') {
        return {
            ...base,
            type: 'route',
            frontend: null,
            route: overrides.route ?? {
                url: '/',
                method: 'GET',
                dispatch: 'inertia',
                open_in_new_tab: false,
                payload: {},
                refresh_after: false,
            },
        }
    }
    if (overrides.type === 'modal') {
        return {
            ...base,
            type: 'modal',
            route: null,
            frontend: null,
            modal: overrides.modal ?? {
                component: 'CustomModal',
                presentation: 'modal',
                drawer_width: 'lg',
                props: {},
                lazy: false,
            },
        }
    }
    if (overrides.type === 'group') {
        return {
            ...base,
            type: 'group',
            actions: overrides.actions ?? [],
        }
    }
    if (overrides.type === 'download') {
        return {
            ...base,
            type: 'download',
            route: null,
            frontend: null,
        }
    }
    return {
        ...base,
        type: 'function',
        route: null,
        frontend: null,
    }
}

describe('useTableActions, TableBulkBar, TableActionModal, TableManagedModal, TableQuickCreateRow & TableUndoToast', () => {
    beforeEach(() => {
        window.history.replaceState(null, '', '/')
        mockRouter.visit.mockReset()
        mockRouter.get.mockReset()
    })

    afterEach(() => {
        vi.useRealTimers()
        vi.unstubAllGlobals()
        vi.restoreAllMocks()
    })

    it('enforces SelectionConfig unselectable rows, cross-page cohort locking, and page-local vs server selection_summary', async () => {
        const transport = createMockTransport()
        const page1Payload = createTablePayload({
            schema: {
                name: 'invoices',
                default_per_page: 3,
                capabilities: {
                    row_selection: true,
                    select_all_matching: true,
                    selection_summaries: true,
                },
                selection: {
                    enabled: true,
                    select_all_matching: true,
                    summaries: ['total_cents'],
                    match_columns: ['currency'],
                    match_reason: 'All selected invoices must share the same currency.',
                },
                bulk_actions: [
                    createSampleAction({ key: 'export_batch', label: 'Export Batch' }),
                ],
            },
            columns: [
                createColumnSchema({ key: 'number', label: 'Invoice #' }),
                createColumnSchema({
                    key: 'total_cents',
                    label: 'Total',
                    component: { name: 'tabula:number', props: {}, interactions: [] },
                }),
            ],
            rows: [
                createTableRow({
                    _key: 'inv_1',
                    cells: { number: 'INV-1', total_cents: 1000 },
                    _selectable: true,
                    _selection_cohort: { currency: 'USD' },
                }),
                createTableRow({
                    _key: 'inv_2',
                    cells: { number: 'INV-2', total_cents: 2500 },
                    _selectable: true,
                    _selection_cohort: { currency: 'EUR' },
                }),
                createTableRow({
                    _key: 'inv_3',
                    cells: { number: 'INV-3', total_cents: 500 },
                    _selectable: false,
                    _unselectable_reason: 'Locked by audit.',
                    _selection_cohort: { currency: 'USD' },
                }),
            ],
            summaries: {
                total_cents: [{ key: 'sum', label: 'Sum Total', value: 4000, scope: 'filtered' }],
            },
            meta: {
                mode: 'offset',
                current_page: 1,
                per_page: 3,
                total: 6,
                last_page: 2,
                has_more: true,
            },
        })

        const wrapper = mount(DataTable, {
            props: { initial: page1Payload, transport, options: { syncUrl: false } },
        })

        const row3Checkbox = wrapper.find('[data-tabula-row="inv_3"] [data-tabula-select-cell] input')
        expect((row3Checkbox.element as HTMLInputElement).disabled).toBe(true)
        expect(row3Checkbox.attributes('title')).toBe('Locked by audit.')

        // Check inv_1 (USD): EUR row (inv_2) immediately becomes disabled with match_reason
        const row1Checkbox = wrapper.find('[data-tabula-row="inv_1"] [data-tabula-select-cell] input')
        await row1Checkbox.setValue(true)
        await flushPromises()

        const row2Checkbox = wrapper.find('[data-tabula-row="inv_2"] [data-tabula-select-cell] input')
        expect((row2Checkbox.element as HTMLInputElement).disabled).toBe(true)
        expect(row2Checkbox.attributes('title')).toBe(
            'All selected invoices must share the same currency.',
        )

        // Single-page selectedTotals computes client-side without calling server selection_summary
        expect(transport.setCalls).toHaveLength(0)
        const bulkBar = wrapper.find('[data-tabula-bulk-bar]')
        expect(bulkBar.exists()).toBe(true)
        expect(bulkBar.text()).toContain('1 selected')
        expect(bulkBar.text()).toContain('1,000')

        // Paginate to page 2 (enqueue page 2 rows): USD cohort remains locked across pages!
        transport.enqueueGetResponse({
            contract_version: 1,
            schema_hash: 'mock-schema-hash',
            schema: null,
            dynamic: page1Payload.dynamic,
            data: [
                createTableRow({
                    _key: 'inv_4',
                    cells: { number: 'INV-4', total_cents: 1500 },
                    _selectable: true,
                    _selection_cohort: { currency: 'USD' },
                }),
                createTableRow({
                    _key: 'inv_5',
                    cells: { number: 'INV-5', total_cents: 900 },
                    _selectable: true,
                    _selection_cohort: { currency: 'EUR' },
                }),
            ],
            summaries: page1Payload.summaries,
            groups: [],
            charts: {},
            meta: {
                mode: 'offset',
                current_page: 2,
                per_page: 3,
                total: 6,
                total_is_estimate: false,
                total_capped: false,
                last_page: 2,
                from: 4,
                to: 5,
                next_cursor: null,
                prev_cursor: null,
                has_more: false,
                has_previous: true,
            },
            state: { ...page1Payload.state, page: 2 },
            endpoints: page1Payload.endpoints,
            debug: null,
        })

        // Multi-page selection triggers server selection_summary immediately when inv_1 becomes off-page
        transport.enqueueSetResponse({
            count: 1,
            summaries: {
                total_cents: [{ key: 'sum', label: 'Sum Total', value: 1000, scope: 'filtered' }],
            },
        })
        transport.enqueueSetResponse({
            count: 2,
            summaries: {
                total_cents: [{ key: 'sum', label: 'Sum Total', value: 2500, scope: 'filtered' }],
            },
        })

        await wrapper.find('[data-tabula-pagination]').findAll('button')[2]!.trigger('click')
        await flushPromises()

        expect(transport.setCalls).toHaveLength(1)
        expect(transport.setCalls[0]?.payload).toMatchObject({
            operation: 'selection_summary',
            select_all_matching: false,
            keys: ['inv_1'],
            excluded_keys: [],
        })
        expect(bulkBar.text()).toContain('1 selected')
        expect(bulkBar.text()).toContain('1,000')

        // EUR row on page 2 is still disabled due to USD cohort lock from page 1
        const page2Eur = wrapper.find('[data-tabula-row="inv_5"] [data-tabula-select-cell] input')
        expect((page2Eur.element as HTMLInputElement).disabled).toBe(true)

        // "Select all on page" selects only inv_4 (USD), not inv_5 (EUR)
        await wrapper.find('input[data-tabula-select-all-page]').setValue(true)
        await flushPromises()
        expect((wrapper.find('[data-tabula-row="inv_4"] [data-tabula-select-cell] input').element as HTMLInputElement).checked).toBe(true)
        expect((wrapper.find('[data-tabula-row="inv_5"] [data-tabula-select-cell] input').element as HTMLInputElement).checked).toBe(false)

        expect(transport.setCalls).toHaveLength(2)
        expect(transport.setCalls[1]?.payload).toMatchObject({
            operation: 'selection_summary',
            keys: ['inv_1', 'inv_4'],
        })
        expect(bulkBar.text()).toContain('2 selected')
        expect(bulkBar.text()).toContain('2,500')

        // Unselect inv_4, then navigate back to page 1 -> returns to client-side single-page summary
        transport.enqueueSetResponse({
            count: 1,
            summaries: {
                total_cents: [{ key: 'sum', label: 'Sum Total', value: 1000, scope: 'filtered' }],
            },
        })
        await wrapper.find('[data-tabula-row="inv_4"] [data-tabula-select-cell] input').setValue(false)
        await flushPromises()
        expect(transport.setCalls).toHaveLength(3)

        transport.enqueueGetResponse({
            contract_version: 1,
            schema_hash: 'mock-schema-hash',
            schema: null,
            dynamic: page1Payload.dynamic,
            data: page1Payload.data,
            summaries: page1Payload.summaries,
            groups: [],
            charts: {},
            meta: page1Payload.meta,
            state: { ...page1Payload.state, page: 1 },
            endpoints: page1Payload.endpoints,
            debug: null,
        })
        await wrapper.find('[data-tabula-pagination]').findAll('button')[1]!.trigger('click')
        await flushPromises()

        expect(transport.setCalls).toHaveLength(3)
        expect(bulkBar.text()).toContain('1 selected')
        expect(bulkBar.text()).toContain('1,000')
        wrapper.unmount()
    })

    it('handles BulkEditAction checked fields, reactive ActionField rules, Precognition, EditAction prefill, and 409 selection_drift', async () => {
        const transport = createMockTransport()
        const bulkEditAction = createSampleAction({
            key: 'bulk_edit',
            label: 'Bulk Edit',
            type: 'function',
            bulk_edit: true,
            max_records: 2,
            fields: [
                {
                    name: 'status',
                    label: 'Status',
                    type: 'select',
                    required: true,
                    bulk_edit: true,
                    options: [
                        { value: 'open', label: 'Open' },
                        { value: 'priority', label: 'Priority' },
                    ],
                },
                {
                    name: 'reason',
                    label: 'Escalation Reason',
                    type: 'text',
                    required: false,
                    bulk_edit: true,
                    visible_when: { field: 'status', operator: '=', value: 'priority' },
                    required_when: { field: 'status', operator: '=', value: 'priority' },
                },
                {
                    name: 'sub_reason',
                    label: 'Sub Reason',
                    type: 'select',
                    bulk_edit: true,
                    options_map: {
                        field: 'status',
                        options: {
                            open: [{ value: 'triage', label: 'Needs Triage' }],
                            priority: [{ value: 'vip', label: 'VIP SLA' }],
                        },
                    },
                },
            ],
        })

        const rowEditAction = createSampleAction({
            key: 'edit',
            label: 'Edit Ticket',
            type: 'function',
            fields: [
                { name: 'subject', label: 'Subject', type: 'text', required: true },
            ],
        })

        const bulkCloseAction = createSampleAction({
            key: 'bulk_close',
            label: 'Close Matching',
            type: 'function',
            max_records: 100,
            confirm: {
                title: 'Close matching tickets',
                message: 'Close all matching tickets?',
                confirm_label: 'Confirm Close',
            },
        })

        const payload = createTablePayload({
            schema: {
                name: 'tickets',
                capabilities: {
                    row_selection: true,
                    select_all_matching: true,
                    precognition: true,
                },
                selection: {
                    enabled: true,
                    select_all_matching: true,
                },
                bulk_actions: [bulkEditAction, bulkCloseAction],
                row_actions: [rowEditAction],
            },
            columns: [createColumnSchema({ key: 'subject', label: 'Subject' })],
            rows: [
                createTableRow({
                    _key: 't1',
                    cells: { subject: 'Broken login' },
                    _actions: ['edit'],
                    _bulk_actions: ['bulk_edit', 'bulk_close'],
                }),
                createTableRow({
                    _key: 't2',
                    cells: { subject: 'Billing typo' },
                    _actions: ['edit'],
                    _bulk_actions: ['bulk_edit', 'bulk_close'],
                }),
                createTableRow({
                    _key: 't3',
                    cells: { subject: 'Third ticket' },
                    _actions: ['edit'],
                    _bulk_actions: ['bulk_edit', 'bulk_close'],
                }),
            ],
            meta: {
                mode: 'offset',
                current_page: 1,
                per_page: 15,
                total: 5,
                last_page: 1,
            },
            endpoints: {
                action_modal: '/tabula/tickets/action/{action}/modal',
            },
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })

        // 1) Row EditAction prefill via GET action_modal
        transport.enqueueActionModalPropsResponse({
            values: { subject: 'Prefilled login bug' },
        })
        await wrapper.find('[data-tabula-row="t1"] [data-tabula-action="edit"]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(transport.actionModalCalls[0]?.endpoint).toBe(
            '/tabula/tickets/action/edit/modal?row_key=t1',
        )
        const subjectInput = wrapper.find('#tabula-action-field-subject')
        expect((subjectInput.element as HTMLInputElement).value).toBe('Prefilled login bug')
        await wrapper.find('[data-tabula-action="action-modal"] button[aria-label="Close"]').trigger('click')
        await nextTick()

        // 2) Select 3 rows -> exceeds max_records: 2 -> Bulk Edit disabled; unselect t3 -> enabled
        await wrapper.find('[data-tabula-row="t1"] [data-tabula-select-cell] input').setValue(true)
        await wrapper.find('[data-tabula-row="t2"] [data-tabula-select-cell] input').setValue(true)
        await wrapper.find('[data-tabula-row="t3"] [data-tabula-select-cell] input').setValue(true)
        await nextTick()
        const bulkEditBtn = wrapper.find('[data-tabula-bulk-bar] [data-tabula-action="bulk_edit"]')
        expect((bulkEditBtn.element as HTMLButtonElement).disabled).toBe(true)

        await wrapper.find('[data-tabula-row="t3"] [data-tabula-select-cell] input').setValue(false)
        await nextTick()
        expect((bulkEditBtn.element as HTMLButtonElement).disabled).toBe(false)

        // Open Bulk Edit modal -> 'reason' is initially hidden; checking + selecting 'priority' reveals 'reason' and updates sub_reason options
        await bulkEditBtn.trigger('click')
        await nextTick()
        expect(wrapper.find('[data-tabula-action-field="reason"]').exists()).toBe(false)

        const statusCheckbox = wrapper.find('[data-tabula-action-field="status"] input[type="checkbox"]')
        expect(statusCheckbox.attributes('aria-label')).toBeUndefined()
        expect(statusCheckbox.element.parentElement?.textContent?.trim()).toBe(
            'Update this field (Status)',
        )
        await statusCheckbox.setValue(true)
        transport.enqueueActionResponse({
            ok: true,
            status: 'success',
            message: null,
            refresh: 'none',
            clear_selection: false,
            redirect: null,
            download: null,
            undo: null,
            row: null,
            meta: {},
        })
        const statusSelect = wrapper.find('#tabula-action-field-status')
        await statusSelect.setValue('priority')
        await flushPromises()

        // Precognition sent validateOnly: ['input.fields.status']
        expect(transport.actionCalls[0]?.options?.precognition?.validateOnly).toEqual([
            'input.fields.status',
        ])
        expect(wrapper.find('[data-tabula-action-field="reason"]').exists()).toBe(true)
        expect(wrapper.find('#tabula-action-field-reason').attributes('required')).toBeDefined()
        expect(wrapper.find('#tabula-action-field-sub_reason').text()).toContain('VIP SLA')

        // Enable Select-all-matching, then hit 409 selection_drift and retry with actual_count
        await wrapper.find('[data-tabula-action="action-modal"] button[type="submit"]').trigger('submit')
        // Wait: submit was actually explicit 2 keys first; verify only checked field ('status') is sent!
        expect(transport.actionCalls[1]?.payload).toMatchObject({
            scope: 'bulk',
            action: 'bulk_edit',
            select_all_matching: false,
            keys: ['t1', 't2'],
            input: { fields: { status: 'priority' } },
        })
        await flushPromises()

        // Now test Select All Matching + 409 selection_drift flow (bulk_edit disabled because total 5 > max_records 2)
        transport.resetCalls()
        await wrapper.find('[data-tabula-select-all-matching]').trigger('click')
        await nextTick()
        expect(
            (wrapper.find('[data-tabula-bulk-bar] [data-tabula-action="bulk_edit"]').element as HTMLButtonElement)
                .disabled,
        ).toBe(true)

        await wrapper.find('[data-tabula-bulk-bar] [data-tabula-action="bulk_close"]').trigger('click')
        await nextTick()

        transport.enqueueActionResponse(
            new TableHttpError({
                message: 'Selection drifted',
                status: 409,
                code: 'selection_drift',
                data: {
                    message: 'Selection count changed from 5 to 7.',
                    code: 'selection_drift',
                    expected_count: 5,
                    actual_count: 7,
                },
            }),
        )
        await wrapper.find('[data-tabula-action="action-modal"] form').trigger('submit')
        await flushPromises()

        const driftBanner = wrapper.find('[data-tabula-selection-drift]')
        expect(driftBanner.exists()).toBe(true)
        expect(driftBanner.text()).toContain('Expected 5 rows, found 7 matching rows.')
        expect(wrapper.find('[data-tabula-action="action-modal"] button[type="submit"]').text()).toContain(
            'Continue with 7 rows',
        )

        transport.enqueueActionResponse({
            ok: true,
            status: 'success',
            message: null,
            refresh: 'table',
            clear_selection: true,
            redirect: null,
            download: null,
            undo: null,
            row: null,
            meta: {},
        })
        await wrapper.find('[data-tabula-action="action-modal"] form').trigger('submit')
        await flushPromises()

        const retried = transport.actionCalls[transport.actionCalls.length - 1]
        expect(retried?.payload).toMatchObject({
            scope: 'bulk',
            action: 'bulk_close',
            select_all_matching: true,
            expected_count: 7,
        })

        wrapper.unmount()
    })

    it('supports all 5 action primitives (route/frontend/modal/table_modal/download) + ActionGroup + queued 202 polling + undo toasts', async () => {
        vi.useFakeTimers()
        const transport = createMockTransport()
        const onActionEmitted = vi.fn()
        const createObjectUrl = vi
            .spyOn(URL, 'createObjectURL')
            .mockReturnValue('blob:mock-download')
        const revokeObjectUrl = vi
            .spyOn(URL, 'revokeObjectURL')
            .mockImplementation(() => {})
        const anchorClick = vi
            .spyOn(HTMLAnchorElement.prototype, 'click')
            .mockImplementation(() => {})

        const CustomModal = defineComponent({
            props: { note: { type: String, default: '' } },
            emits: ['close'],
            setup(props, { emit }) {
                return () =>
                    h('div', { class: 'custom-modal-body' }, [
                        h('span', `ModalNote:${props.note}`),
                        h('button', { type: 'button', onClick: () => emit('close') }, 'Done'),
                    ])
            },
        })

        const embeddedTablePayload = createTablePayload({
            schema: { name: 'child_items' },
            columns: [createColumnSchema({ key: 'sku', label: 'SKU' })],
            rows: [createTableRow({ _key: 'c1', cells: { sku: 'SKU-101' } })],
        })

        const payload = createTablePayload({
            schema: {
                name: 'orders',
                capabilities: { row_selection: true },
                selection: { enabled: true },
                header_actions: [
                    createSampleAction({
                        key: 'notify_ui',
                        label: 'Notify UI',
                        type: 'frontend',
                        frontend: { event: 'orders:notify', data: { channel: 'banner' } },
                    }),
                    createSampleAction({
                        key: 'tools_group',
                        label: 'Tools',
                        type: 'group',
                        actions: [
                            createSampleAction({
                                key: 'inspect_slideover',
                                label: 'Inspect Slideover',
                                type: 'modal',
                                modal: {
                                    component: 'CustomModal',
                                    presentation: 'slide_over',
                                    drawer_width: 'xl',
                                    props: { note: 'Hello' },
                                    lazy: false,
                                },
                            }),
                            createSampleAction({
                                key: 'nested_items',
                                label: 'Nested Items',
                                type: 'modal',
                                modal: {
                                    component: 'tabula:table-modal',
                                    presentation: 'modal',
                                    drawer_width: '2xl',
                                    props: {},
                                    lazy: true,
                                },
                            }),
                        ],
                    }),
                ],
                row_actions: [
                    createSampleAction({
                        key: 'view_route',
                        label: 'View',
                        type: 'route',
                        route: {
                            url: '/orders/{row}',
                            method: 'GET',
                            dispatch: 'inertia',
                            open_in_new_tab: false,
                            payload: { source: 'table' },
                            refresh_after: false,
                        },
                    }),
                    createSampleAction({
                        key: 'pdf_export',
                        label: 'PDF',
                        type: 'download',
                    }),
                ],
                bulk_actions: [
                    createSampleAction({
                        key: 'archive_batch',
                        label: 'Archive Batch',
                        type: 'function',
                    }),
                ],
            },
            columns: [
                createColumnSchema({ key: 'ref', label: 'Order Ref' }),
            ],
            rows: [
                createTableRow({
                    _key: 'o1',
                    cells: { ref: 'ORD-001' },
                    _cell_meta: { ref: { tone: 'warning', tooltip: 'Flagged order' } },
                    _actions: ['view_route', 'pdf_export'],
                    _action_meta: {
                        view_route: { label: 'Inspect ORD-001', url: '/orders/o1', payload: { tab: 'items' } },
                    },
                }),
            ],
            endpoints: {
                action_modal: '/tabula/orders/action/{action}/modal',
            },
        })

        const wrapper = mount(DataTable, {
            props: {
                initial: payload,
                transport,
                options: { syncUrl: false },
                components: { CustomModal },
                onAction: onActionEmitted,
            },
        })

        // Verify _cell_meta tone & tooltip + _action_meta custom label
        const refCell = wrapper.find('[data-tabula-row="o1"] [data-tabula-cell="ref"]')
        expect(refCell.attributes('title')).toBe('Flagged order')
        expect(refCell.classes()).toContain('bg-amber-50/70')
        expect(wrapper.find('[data-tabula-row="o1"] [data-tabula-action="view_route"]').text()).toBe(
            'Inspect ORD-001',
        )

        // 1) Frontend action emits @action event
        await wrapper.find('[data-tabula-toolbar] [data-tabula-action="notify_ui"]').trigger('click')
        await flushPromises()
        expect(onActionEmitted).toHaveBeenCalledWith(
            expect.objectContaining({
                action: 'notify_ui',
                event: 'orders:notify',
                scope: 'table',
                data: { channel: 'banner' },
            }),
        )

        // 2) Inertia route action
        await wrapper.find('[data-tabula-row="o1"] [data-tabula-action="view_route"]').trigger('click')
        expect(mockRouter.visit).toHaveBeenCalledWith(
            '/orders/o1',
            expect.objectContaining({
                method: 'get',
                data: { source: 'table', tab: 'items' },
            }),
        )

        // 3) Download action triggers blob URL download
        transport.enqueueActionResponse({
            mode: 'download',
            blob: new Blob(['%PDF-1.4'], { type: 'application/pdf' }),
            filename: 'order-o1.pdf',
        })
        await wrapper.find('[data-tabula-row="o1"] [data-tabula-action="pdf_export"]').trigger('click')
        await flushPromises()
        expect(createObjectUrl).toHaveBeenCalledTimes(1)
        expect(anchorClick).toHaveBeenCalled()
        vi.advanceTimersByTime(1000)
        expect(revokeObjectUrl).toHaveBeenCalledWith('blob:mock-download')

        // 4) ActionGroup dropdown opens custom slide-over modal + tabula:table-modal lazy embedded table
        await wrapper.find('[data-tabula-toolbar] [data-tabula-action="tools_group"]').trigger('click')
        await nextTick()
        await wrapper.find('[data-tabula-action="inspect_slideover"]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(wrapper.find('[data-tabula-managed-modal]').text()).toContain('ModalNote:Hello')
        await wrapper.find('[data-tabula-managed-modal] button').trigger('click')
        await nextTick()

        transport.enqueueActionModalPropsResponse(embeddedTablePayload)
        await wrapper.find('[data-tabula-toolbar] [data-tabula-action="tools_group"]').trigger('click')
        await nextTick()
        await wrapper.find('[data-tabula-action="nested_items"]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(wrapper.find('[data-tabula-managed-modal]').text()).toContain('SKU-101')
        await wrapper.find('[data-tabula-managed-modal] button[aria-label="Close dialog"]').trigger('click')
        await nextTick()

        // 5) Queued 202 bulk polling -> completed -> undo toast + executeUndo
        await wrapper.find('[data-tabula-row="o1"] [data-tabula-select-cell] input').setValue(true)
        await nextTick()

        transport.enqueueActionResponse({
            mode: 'queued',
            batch_id: 'batch_99',
            status: 'pending',
            status_url: '/tabula/orders/action/batch_99',
            total_rows: 100,
            poll_interval_ms: 500,
        })
        transport.enqueueActionStatusResponse({
            batch_id: 'batch_99',
            status: 'processing',
            processed_rows: 40,
            total_rows: 100,
            message: 'Archiving…',
            error: null,
            result: null,
        })
        transport.enqueueActionStatusResponse({
            batch_id: 'batch_99',
            status: 'completed',
            processed_rows: 100,
            total_rows: 100,
            message: 'Done',
            error: null,
            result: {
                ok: true,
                status: 'success',
                message: 'Archived 100 orders',
                refresh: 'table',
                clear_selection: true,
                redirect: null,
                download: null,
                undo: {
                    token: 'undo_batch_1',
                    label: 'Archived 100 orders',
                    expires_at: new Date(Date.now() + 30_000).toISOString(),
                },
                row: null,
                meta: {},
            },
        })

        await wrapper.find('[data-tabula-bulk-bar] [data-tabula-action="archive_batch"]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[role="progressbar"][aria-valuenow="0"]').exists()).toBe(true)

        vi.advanceTimersByTime(500)
        await flushPromises()
        expect(wrapper.find('[role="progressbar"][aria-valuenow="40"]').exists()).toBe(true)

        vi.advanceTimersByTime(500)
        await flushPromises()
        expect(wrapper.find('[role="progressbar"][aria-valuenow="100"]').exists()).toBe(true)
        expect(transport.refreshCalls.some((c) => c.forceWriteConnection === true)).toBe(true)

        // Undo toast appeared -> click Undo
        const undoToast = wrapper.find('[data-tabula-undo-toast] [data-tabula-undo-token="undo_batch_1"]')
        expect(undoToast.exists()).toBe(true)
        expect(undoToast.text()).toContain('Archived 100 orders')

        transport.enqueueActionResponse({
            ok: true,
            status: 'success',
            message: 'Reverted',
            refresh: 'table',
            clear_selection: false,
            redirect: null,
            download: null,
            undo: null,
            row: null,
            meta: {},
        })
        await undoToast.findAll('button')[0]!.trigger('click')
        await flushPromises()

        expect(transport.actionCalls[transport.actionCalls.length - 1]?.payload).toEqual({
            scope: 'undo',
            token: 'undo_batch_1',
        })
        expect(wrapper.find('[data-tabula-undo-token="undo_batch_1"]').exists()).toBe(false)

        // Re-select o1 (previous queued action cleared selection) and trigger expired undo token error
        await wrapper.find('[data-tabula-row="o1"] [data-tabula-select-cell] input').setValue(true)
        await nextTick()

        transport.enqueueActionResponse({
            ok: true,
            status: 'success',
            message: 'Completed',
            refresh: 'none',
            clear_selection: false,
            redirect: null,
            download: null,
            undo: {
                token: 'undo_expired',
                label: 'Reversible change',
                expires_at: new Date(Date.now() + 10_000).toISOString(),
            },
            row: null,
            meta: {},
        })
        await wrapper.find('[data-tabula-bulk-bar] [data-tabula-action="archive_batch"]').trigger('click')
        await flushPromises()
        const expToast = wrapper.find('[data-tabula-undo-token="undo_expired"]')
        expect(expToast.exists()).toBe(true)

        transport.enqueueActionResponse(
            new TableHttpError({
                message: 'Undo token expired.',
                status: 410,
                code: 'undo_expired',
            }),
        )
        await expToast.findAll('button')[0]!.trigger('click')
        await flushPromises()
        expect(expToast.find('[role="alert"]').text()).toContain('Undo token expired.')
        await expToast.find('button[aria-label="Close"]').trigger('click')
        expect(wrapper.find('[data-tabula-undo-token="undo_expired"]').exists()).toBe(false)

        wrapper.unmount()
    })

    it('renders QuickCreateConfig row with Precognition, inserts created row, resets form, and renders EmptyState CTA', async () => {
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                name: 'contacts',
                capabilities: { precognition: true },
                quick_create: {
                    position: 'top',
                    trigger_label: 'Add Contact',
                    fields: [
                        { name: 'name', label: 'Full Name', type: 'text', required: true },
                        { name: 'email', label: 'Email', type: 'text', required: true },
                    ],
                },
                empty_state: {
                    heading: 'No contacts yet',
                    description: 'Create your first contact below.',
                    action: createSampleAction({
                        key: 'import_contacts',
                        label: 'Run Sync',
                        type: 'frontend',
                        frontend: { event: 'contacts:sync', data: {} },
                    }),
                },
            },
            columns: [
                createColumnSchema({ key: 'name', label: 'Full Name' }),
                createColumnSchema({ key: 'email', label: 'Email' }),
            ],
            rows: [],
        })

        const onActionEmitted = vi.fn()
        const wrapper = mount(DataTable, {
            props: {
                initial: payload,
                transport,
                options: { syncUrl: false },
                onAction: onActionEmitted,
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        // EmptyState CTA triggers table action
        const emptyCta = wrapper.find('tbody [data-tabula-action="import_contacts"]')
        expect(emptyCta.exists()).toBe(true)
        await emptyCta.trigger('click')
        expect(onActionEmitted).toHaveBeenCalledWith(
            expect.objectContaining({ action: 'import_contacts', event: 'contacts:sync' }),
        )

        const qcForm = wrapper.find('[data-tabula-quick-create]')
        expect(qcForm.exists()).toBe(true)

        const nameInput = qcForm.find('#tabula-qc-contacts-name')
        const emailInput = qcForm.find('#tabula-qc-contacts-email')

        // Precognition live error on blur
        await nameInput.setValue('Alice')
        await emailInput.setValue('bad-email')
        transport.enqueueSetResponse(
            new TableHttpError({
                message: 'Validation failed',
                status: 422,
                code: 'validation_failed',
                errors: {
                    'values.email': ['Must be a valid email.'],
                },
            }),
        )
        await emailInput.trigger('blur')
        await flushPromises()
        expect(transport.setCalls[0]?.options?.precognition?.validateOnly).toEqual([
            'values.email',
        ])
        expect(qcForm.text()).toContain('Must be a valid email.')

        // Fix email and submit create_row -> inserts new row and resets form
        await emailInput.setValue('alice@example.test')
        transport.enqueueSetResponse({
            ok: true,
            status: 'success',
            message: 'Contact added',
            refresh: 'row',
            row: createTableRow({
                _key: 'c_new',
                cells: { name: 'Alice', email: 'alice@example.test' },
            }),
            meta: {},
        })
        await qcForm.trigger('submit')
        await flushPromises()

        expect(transport.setCalls[1]?.payload).toEqual({
            operation: 'create_row',
            values: { name: 'Alice', email: 'alice@example.test' },
        })
        expect(wrapper.find('[data-tabula-row="c_new"]').exists()).toBe(true)
        expect((nameInput.element as HTMLInputElement).value).toBe('')
        expect((emailInput.element as HTMLInputElement).value).toBe('')

        wrapper.unmount()
    })

    it('blocks unsafe javascript: URLs in ActionResult redirect/download and all RouteAction dispatch modes', async () => {
        const transport = createMockTransport()
        const windowOpenSpy = vi.spyOn(window, 'open').mockImplementation(() => null)
        const assignSpy = vi.spyOn(window.location, 'assign').mockImplementation(() => {})
        const anchorClickSpy = vi
            .spyOn(HTMLAnchorElement.prototype, 'click')
            .mockImplementation(() => {})
        const httpRequestSpy = vi.fn((_input: TableHttpRequest) => {})
        const customHttpClient: TableHttpClient = {
            async request<TResponse = unknown>(
                input: TableHttpRequest,
            ): Promise<TableHttpResponse<TResponse>> {
                httpRequestSpy(input)
                return {
                    status: 200,
                    headers: {},
                    data: undefined as TResponse,
                }
            },
        }

        const payload = createTablePayload({
            schema: {
                name: 'security_actions',
                transport: 'fetch',
                header_actions: [
                    createSampleAction({
                        key: 'bad_redirect',
                        label: 'Bad Redirect',
                        type: 'function',
                    }),
                    createSampleAction({
                        key: 'bad_download',
                        label: 'Bad Download',
                        type: 'function',
                    }),
                    createSampleAction({
                        key: 'route_inertia',
                        label: 'Route Inertia',
                        type: 'route',
                        route: {
                            url: 'javascript:alert(1)',
                            method: 'GET',
                            dispatch: 'inertia',
                            open_in_new_tab: false,
                            payload: {},
                            refresh_after: false,
                        },
                    }),
                    createSampleAction({
                        key: 'route_browser',
                        label: 'Route Browser',
                        type: 'route',
                        route: {
                            url: 'java\tscript:alert(2)',
                            method: 'GET',
                            dispatch: 'browser',
                            open_in_new_tab: false,
                            payload: {},
                            refresh_after: false,
                        },
                    }),
                    createSampleAction({
                        key: 'route_tab',
                        label: 'Route New Tab',
                        type: 'route',
                        route: {
                            url: 'vbscript:msgbox(1)',
                            method: 'GET',
                            dispatch: 'inertia',
                            open_in_new_tab: true,
                            payload: {},
                            refresh_after: false,
                        },
                    }),
                    createSampleAction({
                        key: 'route_fetch',
                        label: 'Route Fetch',
                        type: 'route',
                        route: {
                            url: 'javascript:alert(3)',
                            method: 'POST',
                            dispatch: 'fetch',
                            open_in_new_tab: false,
                            payload: {},
                            refresh_after: false,
                        },
                    }),
                ],
            },
            columns: [createColumnSchema({ key: 'name', label: 'Name' })],
            rows: [createTableRow({ _key: 'r1', cells: { name: 'Row 1' } })],
        })

        const wrapper = mount(DataTable, {
            props: {
                initial: payload,
                transport,
                options: { syncUrl: false, httpClient: customHttpClient },
            },
        })

        transport.enqueueActionResponse({
            ok: true,
            status: 'success',
            message: null,
            refresh: 'none',
            clear_selection: false,
            redirect: 'javascript:alert("xss")',
            download: null,
            undo: null,
            row: null,
            meta: {},
        })
        await wrapper.find('[data-tabula-toolbar] [data-tabula-action="bad_redirect"]').trigger('click')
        await flushPromises()
        expect(assignSpy).not.toHaveBeenCalled()
        expect(mockRouter.visit).not.toHaveBeenCalled()

        transport.enqueueActionResponse({
            ok: true,
            status: 'success',
            message: null,
            refresh: 'none',
            clear_selection: false,
            redirect: null,
            download: 'javascript:alert("dl")',
            undo: null,
            row: null,
            meta: {},
        })
        await wrapper.find('[data-tabula-toolbar] [data-tabula-action="bad_download"]').trigger('click')
        await flushPromises()
        expect(anchorClickSpy).not.toHaveBeenCalled()

        await wrapper.find('[data-tabula-toolbar] [data-tabula-action="route_inertia"]').trigger('click')
        await wrapper.find('[data-tabula-toolbar] [data-tabula-action="route_browser"]').trigger('click')
        await wrapper.find('[data-tabula-toolbar] [data-tabula-action="route_tab"]').trigger('click')
        await wrapper.find('[data-tabula-toolbar] [data-tabula-action="route_fetch"]').trigger('click')
        await flushPromises()

        expect(mockRouter.visit).not.toHaveBeenCalled()
        expect(assignSpy).not.toHaveBeenCalled()
        expect(windowOpenSpy).not.toHaveBeenCalled()
        expect(httpRequestSpy).not.toHaveBeenCalled()

        wrapper.unmount()

        // Also verify ActionResult.redirect in inertia transport mode does not call router.visit
        const inertiaPayload = createTablePayload({
            schema: {
                name: 'inertia_security',
                transport: 'inertia',
                header_actions: [
                    createSampleAction({
                        key: 'bad_inertia_redirect',
                        label: 'Bad Inertia Redirect',
                        type: 'function',
                    }),
                ],
            },
            columns: [createColumnSchema({ key: 'name', label: 'Name' })],
            rows: [],
        })
        const inertiaWrap = mount(DataTable, {
            props: { initial: inertiaPayload, transport, options: { syncUrl: false } },
        })
        transport.enqueueActionResponse({
            ok: true,
            status: 'success',
            message: null,
            refresh: 'none',
            clear_selection: false,
            redirect: 'javascript:alert("inertia")',
            download: null,
            undo: null,
            row: null,
            meta: {},
        })
        await inertiaWrap
            .find('[data-tabula-toolbar] [data-tabula-action="bad_inertia_redirect"]')
            .trigger('click')
        await flushPromises()
        expect(mockRouter.visit).not.toHaveBeenCalled()

        inertiaWrap.unmount()
    })

    it('traps focus, handles document Escape, restores trigger focus, and cleans up listeners in TableActionModal and TableManagedModal', async () => {
        const transport = createMockTransport()
        const CustomModal = defineComponent({
            emits: ['close'],
            setup(_, { emit }) {
                return () =>
                    h('div', { class: 'managed-body' }, [
                        h('input', { type: 'text', 'aria-label': 'Modal input' }),
                        h('button', { type: 'button', onClick: () => emit('close') }, 'Save'),
                    ])
            },
        })

        const payload = createTablePayload({
            schema: {
                name: 'modal_a11y',
                capabilities: { component_interactions: true },
                header_actions: [
                    createSampleAction({
                        key: 'open_managed',
                        label: 'Open Managed',
                        type: 'modal',
                        modal: {
                            component: 'CustomModal',
                            presentation: 'modal',
                            drawer_width: 'lg',
                            props: {},
                            lazy: false,
                        },
                    }),
                    createSampleAction({
                        key: 'open_action_form',
                        label: 'Open Form',
                        type: 'function',
                        fields: [
                            { name: 'note', label: 'Note', type: 'text', required: true },
                        ],
                    }),
                ],
            },
            columns: [
                createColumnSchema({
                    key: 'active',
                    label: 'Active',
                    component: {
                        name: 'tabula:toggle',
                        props: {},
                        interactions: [
                            {
                                name: 'toggle',
                                confirm: {
                                    title: 'Confirm toggle',
                                    message: 'Proceed?',
                                },
                            },
                        ],
                    },
                }),
            ],
            rows: [
                createTableRow({
                    _key: 'r1',
                    cells: { active: true },
                    _interactions: { active: ['toggle'] },
                }),
            ],
        })

        const removeListenerSpy = vi.spyOn(document, 'removeEventListener')
        const wrapper = mount(DataTable, {
            attachTo: document.body,
            props: {
                initial: payload,
                transport,
                options: { syncUrl: false },
                components: { CustomModal },
            },
        })

        // 1) TableActionModal interaction confirm: focus moves in, Tab/Shift+Tab wrap, Escape closes & restores focus
        const toggleSwitch = wrapper.find('button[role="switch"]')
        ;(toggleSwitch.element as HTMLElement).focus()
        expect(document.activeElement).toBe(toggleSwitch.element)

        await toggleSwitch.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        await nextTick()

        const confirmDialog = wrapper.find('[data-tabula-action="confirm-interaction"] [role="dialog"]')
        expect(confirmDialog.exists()).toBe(true)
        const confirmButtons = confirmDialog.findAll('button')
        expect(confirmButtons.length).toBeGreaterThanOrEqual(3)
        expect(document.activeElement).toBe(confirmButtons[0]!.element)

        document.dispatchEvent(
            new KeyboardEvent('keydown', { key: 'Tab', shiftKey: true, bubbles: true, cancelable: true }),
        )
        expect(document.activeElement).toBe(confirmButtons[confirmButtons.length - 1]!.element)

        document.dispatchEvent(
            new KeyboardEvent('keydown', { key: 'Tab', bubbles: true, cancelable: true }),
        )
        expect(document.activeElement).toBe(confirmButtons[0]!.element)

        document.dispatchEvent(
            new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }),
        )
        await flushPromises()
        await nextTick()
        expect(wrapper.find('[data-tabula-action="confirm-interaction"]').exists()).toBe(false)
        expect(document.activeElement).toBe(toggleSwitch.element)

        // 2) TableActionModal action dialog: focus moves in, Tab wraps, Escape closes & restores focus
        const formTrigger = wrapper.find('[data-tabula-toolbar] [data-tabula-action="open_action_form"]')
        ;(formTrigger.element as HTMLElement).focus()
        await formTrigger.trigger('click')
        await flushPromises()
        await nextTick()

        const actionDialog = wrapper.find('[data-tabula-action="action-modal"] [role="dialog"]')
        expect(actionDialog.exists()).toBe(true)
        expect(actionDialog.element.contains(document.activeElement)).toBe(true)

        const actionFocusables = actionDialog.findAll('button, input')
        const firstActionEl = actionFocusables[0]!.element as HTMLElement
        const lastActionEl = actionFocusables[actionFocusables.length - 1]!.element as HTMLElement
        expect(document.activeElement).toBe(firstActionEl)

        document.dispatchEvent(
            new KeyboardEvent('keydown', { key: 'Tab', shiftKey: true, bubbles: true, cancelable: true }),
        )
        expect(document.activeElement).toBe(lastActionEl)

        document.dispatchEvent(
            new KeyboardEvent('keydown', { key: 'Tab', bubbles: true, cancelable: true }),
        )
        expect(document.activeElement).toBe(firstActionEl)

        document.dispatchEvent(
            new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }),
        )
        await flushPromises()
        await nextTick()
        expect(wrapper.find('[data-tabula-action="action-modal"]').exists()).toBe(false)
        expect(document.activeElement).toBe(formTrigger.element)

        // 3) TableManagedModal: focus moves in, Tab/Shift+Tab wrap, Escape closes & restores focus
        const managedTrigger = wrapper.find('[data-tabula-toolbar] [data-tabula-action="open_managed"]')
        ;(managedTrigger.element as HTMLElement).focus()
        await managedTrigger.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        await nextTick()

        const managedDialog = wrapper.find('[data-tabula-managed-modal] [role="dialog"]')
        expect(managedDialog.exists()).toBe(true)
        const managedFocusables = managedDialog.findAll('button, input')
        expect(managedFocusables.length).toBeGreaterThanOrEqual(3)
        expect(document.activeElement).toBe(managedFocusables[0]!.element)

        document.dispatchEvent(
            new KeyboardEvent('keydown', { key: 'Tab', shiftKey: true, bubbles: true, cancelable: true }),
        )
        expect(document.activeElement).toBe(managedFocusables[managedFocusables.length - 1]!.element)

        document.dispatchEvent(
            new KeyboardEvent('keydown', { key: 'Tab', bubbles: true, cancelable: true }),
        )
        expect(document.activeElement).toBe(managedFocusables[0]!.element)

        document.dispatchEvent(
            new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }),
        )
        await flushPromises()
        await nextTick()
        expect(wrapper.find('[data-tabula-managed-modal]').exists()).toBe(false)
        expect(document.activeElement).toBe(managedTrigger.element)

        // 4) Unmounting while modal is open cleans up document keydown listener via onScopeDispose
        await managedTrigger.trigger('click')
        await flushPromises()
        await nextTick()
        expect(wrapper.find('[data-tabula-managed-modal]').exists()).toBe(true)

        const removeCountBeforeUnmount = removeListenerSpy.mock.calls.filter(
            ([eventName]) => eventName === 'keydown',
        ).length
        wrapper.unmount()
        const removeCountAfterUnmount = removeListenerSpy.mock.calls.filter(
            ([eventName]) => eventName === 'keydown',
        ).length
        expect(removeCountAfterUnmount).toBeGreaterThan(removeCountBeforeUnmount)

        // 5) Nested TableActionModal inside EmbeddedDataTable inside TableManagedModal handles Escape first
        const nestedTablePayload = createTablePayload({
            schema: {
                name: 'nested_orders',
                capabilities: { component_interactions: true },
                header_actions: [
                    createSampleAction({
                        key: 'nested_form',
                        label: 'Nested Form',
                        type: 'function',
                        fields: [{ name: 'reason', label: 'Reason', type: 'text', required: true }],
                    }),
                ],
            },
            columns: [createColumnSchema({ key: 'sku', label: 'SKU' })],
            rows: [createTableRow({ _key: 'n1', cells: { sku: 'SKU-1' } })],
        })
        const outerPayload = createTablePayload({
            schema: {
                name: 'outer_orders',
                header_actions: [
                    createSampleAction({
                        key: 'open_nested_table',
                        label: 'Open Nested Table',
                        type: 'modal',
                        modal: {
                            component: 'tabula:table-modal',
                            presentation: 'modal',
                            drawer_width: 'xl',
                            props: { tableInitial: nestedTablePayload },
                            lazy: false,
                        },
                    }),
                ],
            },
            columns: [createColumnSchema({ key: 'id', label: 'ID' })],
            rows: [],
        })
        const nestedWrap = mount(DataTable, {
            attachTo: document.body,
            props: {
                initial: outerPayload,
                transport,
                options: { syncUrl: false },
            },
        })
        await nestedWrap.find('[data-tabula-toolbar] [data-tabula-action="open_nested_table"]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        await nextTick()
        expect(nestedWrap.find('[data-tabula-managed-modal]').exists()).toBe(true)

        await nestedWrap.find('[data-tabula-managed-modal] [data-tabula-action="nested_form"]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        await nextTick()
        expect(nestedWrap.find('[data-tabula-action="action-modal"]').exists()).toBe(true)

        // First Escape closes only the inner TableActionModal, keeping TableManagedModal open
        document.dispatchEvent(
            new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }),
        )
        await flushPromises()
        await nextTick()
        expect(nestedWrap.find('[data-tabula-action="action-modal"]').exists()).toBe(false)
        expect(nestedWrap.find('[data-tabula-managed-modal]').exists()).toBe(true)

        // Second Escape closes the outer TableManagedModal
        document.dispatchEvent(
            new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }),
        )
        await flushPromises()
        await nextTick()
        expect(nestedWrap.find('[data-tabula-managed-modal]').exists()).toBe(false)

        nestedWrap.unmount()
    })

    it('handles ClipboardAction (tabula:copy-to-clipboard) via TableRowContextMenu, emits onActionResult, and shows auto-dismissing action toast', async () => {
        const originalClipboard = Object.getOwnPropertyDescriptor(window.navigator, 'clipboard')
        const writeText = vi.fn().mockResolvedValue(undefined)
        Object.defineProperty(window.navigator, 'clipboard', {
            configurable: true,
            value: { writeText },
        })

        const transport = createMockTransport()
        const onActionResult = vi.fn()
        const payload = createTablePayload({
            schema: {
                name: 'orders_clipboard',
                capabilities: { context_menu: true },
                row_actions: [
                    createSampleAction({
                        key: 'copy_order_ref',
                        label: 'Copy Order Ref',
                        icon: 'clipboard',
                        type: 'frontend',
                        frontend: { event: 'tabula:copy-to-clipboard', data: {} },
                    }),
                ],
            },
            columns: [createColumnSchema({ key: 'reference', label: 'Order Ref' })],
            rows: [
                createTableRow({
                    _key: 'ord_1',
                    cells: { reference: 'ORD-2026-0001' },
                    _action_meta: {
                        copy_order_ref: {
                            data: {
                                value: 'ORD-2026-0001',
                                message: 'Order reference copied.',
                            },
                        },
                    },
                }),
            ],
        })

        const wrapper = mount(DataTable, {
            attachTo: document.body,
            props: {
                initial: payload,
                transport,
                options: { syncUrl: false, onActionResult },
            },
        })

        try {
            await wrapper.find('[data-tabula-row="ord_1"]').trigger('contextmenu', { clientX: 40, clientY: 50 })
            await vi.dynamicImportSettled()
            await flushPromises()

            vi.useFakeTimers()

            await wrapper.find('[data-tabula-context-item="copy_order_ref"]').trigger('click')
            await flushPromises()

            expect(writeText).toHaveBeenCalledTimes(1)
            expect(writeText).toHaveBeenCalledWith('ORD-2026-0001')
            expect(onActionResult).toHaveBeenCalledWith({
                ok: true,
                status: 'success',
                message: 'Order reference copied.',
                refresh: 'none',
                clear_selection: false,
                redirect: null,
                download: null,
                undo: null,
                row: null,
                meta: {},
            })

            const toast = wrapper.find('[data-tabula-action-toast]')
            expect(toast.exists()).toBe(true)
            expect(toast.attributes('role')).toBe('status')
            expect(toast.attributes('aria-live')).toBe('polite')
            expect(toast.attributes('data-tabula-toast-tone')).toBe('success')
            expect(toast.text()).toContain('Order reference copied.')

            // Auto-dismisses after 3500ms
            vi.advanceTimersByTime(3499)
            await nextTick()
            expect(wrapper.find('[data-tabula-action-toast]').exists()).toBe(true)

            vi.advanceTimersByTime(1)
            await nextTick()
            expect(wrapper.find('[data-tabula-action-toast]').exists()).toBe(false)

            // Re-trigger and test manual dismiss button
            await wrapper.find('[data-tabula-row="ord_1"]').trigger('contextmenu', { clientX: 40, clientY: 50 })
            await flushPromises()
            await wrapper.find('[data-tabula-context-item="copy_order_ref"]').trigger('click')
            await flushPromises()

            const secondToast = wrapper.find('[data-tabula-action-toast]')
            expect(secondToast.exists()).toBe(true)
            await secondToast.find('[data-tabula-action-toast-dismiss]').trigger('click')
            await nextTick()
            expect(wrapper.find('[data-tabula-action-toast]').exists()).toBe(false)
        } finally {
            wrapper.unmount()
            if (originalClipboard) {
                Object.defineProperty(window.navigator, 'clipboard', originalClipboard)
            } else {
                Reflect.deleteProperty(window.navigator, 'clipboard')
            }
        }
    })

    it('falls back to readonly offscreen textarea + document.execCommand(copy), cleans up on throw, restores focus, and suppresses toast on failure', async () => {
        const originalClipboard = Object.getOwnPropertyDescriptor(window.navigator, 'clipboard')
        const originalExecCommand = Object.getOwnPropertyDescriptor(document, 'execCommand')

        const makeClipboardPayload = () =>
            createTablePayload({
                schema: {
                    name: 'orders_fallback',
                    row_actions: [
                        createSampleAction({
                            key: 'copy_order_ref',
                            label: 'Copy Order Ref',
                            type: 'frontend',
                            frontend: { event: 'tabula:copy-to-clipboard', data: {} },
                        }),
                        createSampleAction({
                            key: 'copy_col_default',
                            label: 'Copy Col Default',
                            type: 'frontend',
                            frontend: {
                                event: 'tabula:copy-to-clipboard',
                                data: { column: 'reference', text: 'FROM-TEXT' },
                            },
                        }),
                    ],
                },
                columns: [createColumnSchema({ key: 'reference', label: 'Order Ref' })],
                rows: [
                    createTableRow({
                        _key: 'ord_1',
                        cells: { reference: 'ORD-2026-0001' },
                        _action_meta: {
                            copy_order_ref: {
                                data: {
                                    value: 'ORD-2026-0001',
                                    text: 'FALLBACK-TEXT',
                                    message: 'Order reference copied.',
                                },
                            },
                            copy_col_default: {
                                data: {
                                    message: '   ',
                                },
                            },
                        },
                    }),
                ],
            })

        try {
            // 1) navigator.clipboard is undefined -> execCommand('copy') succeeds, restores connected focus, removes textarea
            Object.defineProperty(window.navigator, 'clipboard', {
                configurable: true,
                value: undefined,
            })

            const observedSnapshots: Array<{
                value: string
                readonlyAttr: boolean
                ariaHidden: string | null
                position: string
                left: string
                activeDuringExec: boolean
            }> = []
            const execCommandSpy = vi.fn((command: string) => {
                const textarea = document.body.querySelector('textarea')
                if (textarea) {
                    observedSnapshots.push({
                        value: textarea.value,
                        readonlyAttr: textarea.hasAttribute('readonly'),
                        ariaHidden: textarea.getAttribute('aria-hidden'),
                        position: textarea.style.position,
                        left: textarea.style.left,
                        activeDuringExec: document.activeElement === textarea,
                    })
                }
                return command === 'copy'
            })
            Object.defineProperty(document, 'execCommand', {
                configurable: true,
                value: execCommandSpy,
            })

            const onActionResult = vi.fn()
            const wrapper = mount(DataTable, {
                attachTo: document.body,
                props: {
                    initial: makeClipboardPayload(),
                    transport: createMockTransport(),
                    options: { syncUrl: false, onActionResult },
                },
            })

            const rowCopyBtn = wrapper.find('[data-tabula-row="ord_1"] [data-tabula-action="copy_order_ref"]')
            ;(rowCopyBtn.element as HTMLElement).focus()
            expect(document.activeElement).toBe(rowCopyBtn.element)

            await rowCopyBtn.trigger('click')
            await flushPromises()

            expect(execCommandSpy).toHaveBeenCalledWith('copy')
            expect(observedSnapshots).toHaveLength(1)
            expect(observedSnapshots[0]).toEqual({
                value: 'ORD-2026-0001',
                readonlyAttr: true,
                ariaHidden: 'true',
                position: 'fixed',
                left: '-9999px',
                activeDuringExec: true,
            })
            expect(document.body.querySelector('textarea')).toBeNull()
            expect(document.activeElement).toBe(rowCopyBtn.element)
            expect(wrapper.find('[data-tabula-action-toast]').text()).toContain('Order reference copied.')
            expect(onActionResult).toHaveBeenCalledTimes(1)

            // Blank message falls back to default 'Copied to clipboard.' and event.data['text'] resolves when value/copy absent
            await wrapper.find('[data-tabula-row="ord_1"] [data-tabula-action="copy_col_default"]').trigger('click')
            await flushPromises()
            const toasts = wrapper.findAll('[data-tabula-action-toast]')
            expect(toasts).toHaveLength(2)
            expect(toasts[1]?.text()).toContain('Copied to clipboard.')
            expect(observedSnapshots[1]?.value).toBe('FROM-TEXT')
            expect(execCommandSpy).toHaveBeenCalledTimes(2)
            wrapper.unmount()

            // 2) navigator.clipboard.writeText rejects -> falls back to execCommand('copy') and succeeds
            const rejectingWrite = vi.fn().mockRejectedValue(new Error('NotAllowedError'))
            Object.defineProperty(window.navigator, 'clipboard', {
                configurable: true,
                value: { writeText: rejectingWrite },
            })
            execCommandSpy.mockClear()

            const rejectFallbackResult = vi.fn()
            const rejectWrapper = mount(DataTable, {
                attachTo: document.body,
                props: {
                    initial: makeClipboardPayload(),
                    transport: createMockTransport(),
                    options: { syncUrl: false, onActionResult: rejectFallbackResult },
                },
            })

            await rejectWrapper.find('[data-tabula-row="ord_1"] [data-tabula-action="copy_order_ref"]').trigger('click')
            await flushPromises()

            expect(rejectingWrite).toHaveBeenCalledWith('ORD-2026-0001')
            expect(execCommandSpy).toHaveBeenCalledWith('copy')
            expect(document.body.querySelector('textarea')).toBeNull()
            expect(rejectWrapper.find('[data-tabula-action-toast]').text()).toContain('Order reference copied.')
            expect(rejectFallbackResult).toHaveBeenCalledTimes(1)
            rejectWrapper.unmount()

            // 3) execCommand throws -> textarea cleaned up in finally, no toast, no onActionResult
            Object.defineProperty(document, 'execCommand', {
                configurable: true,
                value: vi.fn(() => {
                    throw new Error('Copy blocked')
                }),
            })
            const throwResult = vi.fn()
            const throwWrapper = mount(DataTable, {
                attachTo: document.body,
                props: {
                    initial: makeClipboardPayload(),
                    transport: createMockTransport(),
                    options: { syncUrl: false, onActionResult: throwResult },
                },
            })

            await throwWrapper.find('[data-tabula-row="ord_1"] [data-tabula-action="copy_order_ref"]').trigger('click')
            await flushPromises()

            expect(document.body.querySelector('textarea')).toBeNull()
            expect(throwWrapper.find('[data-tabula-action-toast]').exists()).toBe(false)
            expect(throwResult).not.toHaveBeenCalled()
            throwWrapper.unmount()

            // 4) execCommand returns false -> no toast, no onActionResult
            Object.defineProperty(document, 'execCommand', {
                configurable: true,
                value: vi.fn(() => false),
            })
            const falseResult = vi.fn()
            const falseWrapper = mount(DataTable, {
                attachTo: document.body,
                props: {
                    initial: makeClipboardPayload(),
                    transport: createMockTransport(),
                    options: { syncUrl: false, onActionResult: falseResult },
                },
            })

            await falseWrapper.find('[data-tabula-row="ord_1"] [data-tabula-action="copy_order_ref"]').trigger('click')
            await flushPromises()

            expect(document.body.querySelector('textarea')).toBeNull()
            expect(falseWrapper.find('[data-tabula-action-toast]').exists()).toBe(false)
            expect(falseResult).not.toHaveBeenCalled()
            falseWrapper.unmount()

            // 5) navigator.clipboard undefined AND execCommand unavailable -> no toast, no onActionResult
            Object.defineProperty(window.navigator, 'clipboard', {
                configurable: true,
                value: undefined,
            })
            Object.defineProperty(document, 'execCommand', {
                configurable: true,
                value: undefined,
            })
            const unavailResult = vi.fn()
            const unavailWrapper = mount(DataTable, {
                attachTo: document.body,
                props: {
                    initial: makeClipboardPayload(),
                    transport: createMockTransport(),
                    options: { syncUrl: false, onActionResult: unavailResult },
                },
            })

            await unavailWrapper.find('[data-tabula-row="ord_1"] [data-tabula-action="copy_order_ref"]').trigger('click')
            await flushPromises()

            expect(unavailWrapper.find('[data-tabula-action-toast]').exists()).toBe(false)
            expect(unavailResult).not.toHaveBeenCalled()
            unavailWrapper.unmount()
        } finally {
            if (originalClipboard) {
                Object.defineProperty(window.navigator, 'clipboard', originalClipboard)
            } else {
                Reflect.deleteProperty(window.navigator, 'clipboard')
            }
            if (originalExecCommand) {
                Object.defineProperty(document, 'execCommand', originalExecCommand)
            } else {
                Reflect.deleteProperty(document, 'execCommand')
            }
        }
    })

    it('renders undo and action toasts together and keeps TableUndoToast compatible with partial mocks', async () => {
        const executeUndo = vi.fn().mockResolvedValue(undefined)
        const dismissUndo = vi.fn()
        const undoToasts = ref<readonly UndoToastItem[]>([
            {
                token: 'undo_partial_1',
                label: 'Archived item',
                expiresAt: new Date(Date.now() + 30_000).toISOString(),
                expiresAtMs: Date.now() + 30_000,
                remainingSeconds: 30,
                isExecuting: false,
                error: null,
            },
        ])

        const partialMock = {
            undoToasts,
            executeUndo,
            dismissUndo,
        } as unknown as UseServerTableReturn

        const partialWrapper = mount(TableUndoToast, {
            props: { table: partialMock },
        })

        const undoCard = partialWrapper.find('[data-tabula-undo-toast] [data-tabula-undo-token="undo_partial_1"]')
        expect(undoCard.exists()).toBe(true)
        expect(undoCard.text()).toContain('Archived item')
        expect(partialWrapper.find('[data-tabula-action-toast]').exists()).toBe(false)

        await undoCard.find('button[aria-label="Close"]').trigger('click')
        expect(dismissUndo).toHaveBeenCalledWith('undo_partial_1')
        partialWrapper.unmount()

        // Full mock with both undoToasts and actionToasts simultaneously
        const dismissActionToast = vi.fn()
        const fullMock = {
            undoToasts,
            executeUndo,
            dismissUndo,
            actionToasts: ref([
                { id: 'action-toast-1', message: 'Order reference copied.', tone: 'success' as const },
            ]),
            dismissActionToast,
        } as unknown as UseServerTableReturn

        const bothWrapper = mount(TableUndoToast, {
            props: { table: fullMock },
        })
        expect(bothWrapper.find('[data-tabula-undo-toast] [data-tabula-undo-token="undo_partial_1"]').exists()).toBe(true)
        const actionToast = bothWrapper.find('[data-tabula-action-toast][data-tabula-action-toast-id="action-toast-1"]')
        expect(actionToast.exists()).toBe(true)
        expect(actionToast.text()).toContain('Order reference copied.')
        await actionToast.find('[data-tabula-action-toast-dismiss]').trigger('click')
        expect(dismissActionToast).toHaveBeenCalledWith('action-toast-1')
        bothWrapper.unmount()
    })

    it('renders role="alert" and aria-live="assertive" for error action toasts and role="status" and aria-live="polite" for non-error tones', () => {
        const mockTable = {
            undoToasts: ref([]),
            actionToasts: ref([
                { id: 'toast-success', message: 'Saved', tone: 'success' as const },
                { id: 'toast-info', message: 'Syncing', tone: 'info' as const },
                { id: 'toast-warning', message: 'Conflict refreshed', tone: 'warning' as const },
                { id: 'toast-error', message: 'Submission rejected', tone: 'error' as const },
            ]),
            dismissActionToast: vi.fn(),
        } as unknown as UseServerTableReturn

        const wrapper = mount(TableUndoToast, {
            props: { table: mockTable },
        })

        for (const [id, tone, role, ariaLive] of [
            ['toast-success', 'success', 'status', 'polite'],
            ['toast-info', 'info', 'status', 'polite'],
            ['toast-warning', 'warning', 'status', 'polite'],
            ['toast-error', 'error', 'alert', 'assertive'],
        ] as const) {
            const toast = wrapper.find(`[data-tabula-action-toast][data-tabula-action-toast-id="${id}"]`)
            expect(toast.exists()).toBe(true)
            expect(toast.attributes('data-tabula-toast-tone')).toBe(tone)
            expect(toast.attributes('role')).toBe(role)
            expect(toast.attributes('aria-live')).toBe(ariaLive)
        }

        wrapper.unmount()
    })

    it('resolves rawCopy in priority order across clipboard event aliases and clears toast timers on unmount', async () => {
        const originalClipboard = Object.getOwnPropertyDescriptor(window.navigator, 'clipboard')
        const writeText = vi.fn().mockResolvedValue(undefined)
        Object.defineProperty(window.navigator, 'clipboard', {
            configurable: true,
            value: { writeText },
        })

        const payload = createTablePayload({
            schema: {
                name: 'orders_priority',
                row_actions: [
                    createSampleAction({
                        key: 'copy_meta',
                        label: 'Copy Meta',
                        type: 'frontend',
                        frontend: {
                            event: 'tabula:copy-to-clipboard',
                            data: { copy: 'FROM-DATA-COPY', value: 'FROM-DATA-VALUE', text: 'FROM-DATA-TEXT' },
                        },
                    }),
                    createSampleAction({
                        key: 'copy_data_copy',
                        label: 'Copy Data Copy',
                        type: 'frontend',
                        frontend: {
                            event: 'tabula:clipboard',
                            data: { copy: 'FROM-DATA-COPY', value: 'FROM-DATA-VALUE', text: 'FROM-DATA-TEXT' },
                        },
                    }),
                    createSampleAction({
                        key: 'copy_col_only',
                        label: 'Copy Col Only',
                        type: 'frontend',
                        frontend: {
                            event: 'clipboard',
                            data: { column: 'reference' },
                        },
                    }),
                ],
            },
            columns: [createColumnSchema({ key: 'reference', label: 'Order Ref' })],
            rows: [
                createTableRow({
                    _key: 'ord_1',
                    cells: { reference: 'CELL-REF-1' },
                    _action_meta: {
                        copy_meta: { copy: 'META-COPY-1' },
                    },
                }),
            ],
        })

        vi.useFakeTimers()
        const wrapper = mount(DataTable, {
            attachTo: document.body,
            props: {
                initial: payload,
                transport: createMockTransport(),
                options: { syncUrl: false },
            },
        })

        try {
            await wrapper.find('[data-tabula-row="ord_1"] [data-tabula-action="copy_meta"]').trigger('click')
            await flushPromises()
            expect(writeText).toHaveBeenNthCalledWith(1, 'META-COPY-1')

            await wrapper.find('[data-tabula-row="ord_1"] [data-tabula-action="copy_data_copy"]').trigger('click')
            await flushPromises()
            expect(writeText).toHaveBeenNthCalledWith(2, 'FROM-DATA-COPY')

            await wrapper.find('[data-tabula-row="ord_1"] [data-tabula-action="copy_col_only"]').trigger('click')
            await flushPromises()
            expect(writeText).toHaveBeenNthCalledWith(3, 'CELL-REF-1')

            expect(vi.getTimerCount()).toBeGreaterThanOrEqual(3)
            wrapper.unmount()
            expect(vi.getTimerCount()).toBe(0)
        } finally {
            if (originalClipboard) {
                Object.defineProperty(window.navigator, 'clipboard', originalClipboard)
            } else {
                Reflect.deleteProperty(window.navigator, 'clipboard')
            }
        }
    })
})

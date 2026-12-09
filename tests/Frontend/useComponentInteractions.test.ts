import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, effectScope, h, nextTick, type EffectScope } from 'vue'
import DataTable from '../../resources/js/components/DataTable.vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import { getServerTableRuntimeBridge } from '../../resources/js/transports/types'
import type { TableRow } from '../../resources/js/types/wire'
import {
    TableHttpError,
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'

vi.mock('virtual:tabula-env', () => ({
    hasTanStackQuery: false,
    createTanStackQueryTransport: undefined,
}))

describe('useComponentInteractions & inline cell mutation pipeline', () => {
    const activeScopes: EffectScope[] = []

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
        vi.useRealTimers()
        vi.restoreAllMocks()
    })

    it('patches row optimistically, sends Idempotency-Key & version, registers undo token, and handles refresh=table', async () => {
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                capabilities: { component_interactions: true },
            },
            columns: [
                createColumnSchema({
                    key: 'status',
                    label: 'Status',
                    component: {
                        name: 'tabula:toggle',
                        props: {},
                        interactions: [{ name: 'toggle', confirm: null }],
                    },
                }),
            ],
            rows: [
                createTableRow({
                    _key: 'row_1',
                    _version: 'v1',
                    cells: { status: false },
                    _interactions: { status: ['toggle'] },
                }),
            ],
        })

        const { table } = createScopedTable(payload, { transport, syncUrl: false })

        let observedOptimisticValue: unknown = undefined
        let observedBusy = false
        transport.setSetHandler((call) => {
            observedOptimisticValue = table.rows.value[0]?.cells['status']
            observedBusy = table.busyCells.value.has('row_1:status')
            return {
                ok: true,
                status: 'success',
                refresh: 'row',
                row: createTableRow({
                    _key: 'row_1',
                    _version: 'v2',
                    cells: { status: true },
                    _interactions: { status: ['toggle'] },
                }),
                undo: {
                    token: 'undo_tok_1',
                    label: 'Status toggled',
                    expires_at: new Date(Date.now() + 20_000).toISOString(),
                },
                meta: { value: call.payload },
            }
        })

        const res = await table.invokeCellInteraction(
            'row_1',
            'status',
            'toggle',
            { value: true },
            { optimisticValue: true },
        )

        expect(observedOptimisticValue).toBe(true)
        expect(observedBusy).toBe(true)
        expect(res.ok).toBe(true)
        expect(table.rows.value[0]?._version).toBe('v2')
        expect(table.busyCells.value.has('row_1:status')).toBe(false)
        expect(table.undoToasts.value).toHaveLength(1)
        expect(table.undoToasts.value[0]?.token).toBe('undo_tok_1')

        const sent = transport.setCalls[0]
        expect(sent?.payload).toEqual({
            operation: 'component_interaction',
            row_key: 'row_1',
            column: 'status',
            interaction: 'toggle',
            payload: { value: true },
            version: 'v1',
        })
        expect(sent?.options?.idempotencyKey).toBeTruthy()

        // refresh: 'table' forces write connection refresh
        transport.enqueueSetResponse({
            ok: true,
            status: 'success',
            refresh: 'table',
            meta: {},
        })
        await table.invokeCellInteraction('row_1', 'status', 'toggle', { value: false })
        expect(transport.refreshCalls.some((c) => c.forceWriteConnection === true)).toBe(true)
    })

    it('gates confirmed interactions through TableActionModal before mutating', async () => {
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                capabilities: { component_interactions: true },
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
                                    message: 'Toggle this account status?',
                                    confirm_label: 'Yes, toggle',
                                    cancel_label: 'Keep as-is',
                                },
                            },
                        ],
                    },
                }),
            ],
            rows: [
                createTableRow({
                    _key: 'row_1',
                    cells: { active: true },
                    _interactions: { active: ['toggle'] },
                }),
            ],
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })

        // Cancel first click
        await wrapper.find('button[role="switch"]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        const confirmDialog = wrapper.find('[data-tabula-action="confirm-interaction"]')
        expect(confirmDialog.exists()).toBe(true)
        expect(confirmDialog.text()).toContain('Confirm toggle')
        expect(transport.setCalls).toHaveLength(0)

        const buttons = confirmDialog.findAll('button')
        const cancelBtn = buttons.find((b) => b.text().includes('Keep as-is'))
        await cancelBtn?.trigger('click')
        await flushPromises()
        expect(transport.setCalls).toHaveLength(0)
        expect(wrapper.find('[data-tabula-action="confirm-interaction"]').exists()).toBe(false)

        // Confirm second click
        transport.enqueueSetResponse({
            ok: true,
            status: 'success',
            refresh: 'row',
            row: createTableRow({
                _key: 'row_1',
                cells: { active: false },
                _interactions: { active: ['toggle'] },
            }),
            meta: {},
        })
        await wrapper.find('button[role="switch"]').trigger('click')
        await nextTick()
        const confirmBtn = wrapper
            .find('[data-tabula-action="confirm-interaction"]')
            .findAll('button')
            .find((b) => b.text().includes('Yes, toggle'))
        await confirmBtn?.trigger('click')
        await flushPromises()

        expect(transport.setCalls).toHaveLength(1)
        expect(wrapper.find('button[role="switch"]').attributes('aria-checked')).toBe('false')
        wrapper.unmount()
    })

    it('rolls back optimistic value on 422 and patches fresh row on 409 version_conflict', async () => {
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                capabilities: { component_interactions: true },
            },
            columns: [
                createColumnSchema({
                    key: 'name',
                    label: 'Name',
                    component: {
                        name: 'tabula:editable-text',
                        props: {},
                        interactions: [{ name: 'update', confirm: null }],
                    },
                }),
            ],
            rows: [
                createTableRow({
                    _key: 'row_1',
                    _version: 'v1',
                    cells: { name: 'Initial' },
                    _interactions: { name: ['update'] },
                }),
            ],
        })

        const { table } = createScopedTable(payload, { transport, syncUrl: false })

        // 422 rolls back optimistic value and stores cell error
        transport.enqueueSetResponse(
            new TableHttpError({
                message: 'Name must be at least 3 chars',
                status: 422,
                code: 'validation_failed',
                errors: {
                    'payload.value': ['Name must be at least 3 chars'],
                },
            }),
        )

        await expect(
            table.invokeCellInteraction(
                'row_1',
                'name',
                'update',
                { value: 'No' },
                { optimisticValue: 'No' },
            ),
        ).rejects.toThrow()

        expect(table.rows.value[0]?.cells['name']).toBe('Initial')
        expect(table.cellErrors.value['row_1:name']).toBe('Name must be at least 3 chars')
        table.clearCellError('row_1', 'name')
        expect(table.cellErrors.value['row_1:name']).toBeUndefined()

        // 409 version_conflict rolls back and then patches fresh server row
        const freshServerRow = createTableRow({
            _key: 'row_1',
            _version: 'v9',
            cells: { name: 'Updated by colleague' },
            _interactions: { name: ['update'] },
        })
        transport.enqueueSetResponse(
            new TableHttpError({
                message: 'Row changed on server',
                status: 409,
                code: 'version_conflict',
                data: { message: 'Row changed on server', code: 'version_conflict', row: freshServerRow },
            }),
        )

        await expect(
            table.invokeCellInteraction(
                'row_1',
                'name',
                'update',
                { value: 'Stale edit' },
                { optimisticValue: 'Stale edit' },
            ),
        ).rejects.toThrow()

        expect(table.rows.value[0]?.cells['name']).toBe('Updated by colleague')
        expect(table.rows.value[0]?._version).toBe('v9')
        expect(table.cellErrors.value['row_1:name']).toBe('Row changed on server')
    })

    it('supports Precognition live cell validation and batch_component_interaction conflicts/422 mapping', async () => {
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                capabilities: {
                    component_interactions: true,
                    precognition: true,
                    batch_cell_editing: true,
                },
            },
            columns: [
                createColumnSchema({
                    key: 'price',
                    label: 'Price',
                    component: {
                        name: 'tabula:editable-number',
                        props: {},
                        interactions: [{ name: 'update', confirm: null }],
                    },
                }),
            ],
            rows: [
                createTableRow({ _key: 'r1', _version: 'v1', cells: { price: 100 } }),
                createTableRow({ _key: 'r2', _version: 'v1', cells: { price: 200 } }),
            ],
        })

        const { table } = createScopedTable(payload, { transport, syncUrl: false })

        // Precognition failure sets cellErrors
        transport.enqueueSetResponse(
            new TableHttpError({
                message: 'Validation failed',
                status: 422,
                code: 'validation_failed',
                errors: {
                    value: ['Price must be positive'],
                },
            }),
        )
        const invalid = await table.validateCellInteraction(
            'r1',
            'price',
            'update',
            { value: -5 },
            ['value'],
        )
        expect(invalid).toBe(false)
        expect(transport.setCalls[0]?.options?.precognition?.validateOnly).toEqual(['value'])
        expect(table.cellErrors.value['r1:price']).toBe('Price must be positive')

        // Precognition success clears error
        transport.enqueueSetResponse({})
        const valid = await table.validateCellInteraction(
            'r1',
            'price',
            'update',
            { value: 150 },
            ['value'],
        )
        expect(valid).toBe(true)
        expect(table.cellErrors.value['r1:price']).toBeUndefined()

        // Batch 422 error mapping
        transport.enqueueSetResponse(
            new TableHttpError({
                message: 'Validation error',
                status: 422,
                code: 'validation_failed',
                errors: {
                    'changes.1.payload.value': ['Second row invalid'],
                },
            }),
        )
        await expect(
            table.invokeBatchCellInteractions([
                { row_key: 'r1', column: 'price', interaction: 'update', payload: { value: 110 } },
                { row_key: 'r2', column: 'price', interaction: 'update', payload: { value: -1 } },
            ]),
        ).rejects.toThrow()
        expect(table.cellErrors.value['r2:price']).toBe('Second row invalid')

        // Batch 409 conflicts array patches row + sets cellError
        transport.enqueueSetResponse(
            new TableHttpError({
                message: 'Batch conflict',
                status: 409,
                code: 'version_conflict',
                data: {
                    message: 'Batch conflict',
                    code: 'version_conflict',
                    conflicts: [
                        {
                            index: 0,
                            row_key: 'r1',
                            column: 'price',
                            row: createTableRow({
                                _key: 'r1',
                                _version: 'v3',
                                cells: { price: 999 },
                            }),
                        },
                    ],
                },
            }),
        )
        await expect(
            table.invokeBatchCellInteractions([
                { row_key: 'r1', column: 'price', interaction: 'update', payload: { value: 120 } },
            ]),
        ).rejects.toThrow()
        expect(table.rows.value[0]?.cells['price']).toBe(999)
        expect(table.rows.value[0]?._version).toBe('v3')
        expect(table.cellErrors.value['r1:price']).toBe('Batch conflict')
    })

    it('resolves external rows, propagates affected_rows, rolls back, and patches 409 conflicts in invokeViewModeAction and forwards view-mode props/slots', async () => {
        const transport = createMockTransport()
        const parentRow = createTableRow({
            _key: 'parent_1',
            _version: 'v1',
            cells: { title: 'Epic', starts_at: '2026-06-01', effort: 5 },
        })
        const payload = createTablePayload({
            columns: [createColumnSchema({ key: 'title', label: 'Title' })],
            rows: [parentRow],
            state: { mode: 'gantt' },
            schema: {
                view_modes: [
                    {
                        key: 'gantt',
                        label: 'Gantt',
                        icon: 'gantt',
                        component: 'tabula:view-gantt',
                        default: true,
                        props: { start_date_column: 'starts_at' },
                    },
                ],
            },
        })

        const { table } = createScopedTable(payload, { transport, syncUrl: false })
        const externalRows = new Map<string, TableRow<Record<string, unknown>>>([
            [
                'ext_1',
                createTableRow({
                    _key: 'ext_1',
                    _version: 'v4',
                    cells: { title: 'Lazy child', starts_at: '2026-06-02', effort: 2 },
                }),
            ],
        ])
        const bridge = getServerTableRuntimeBridge(table)
        if (!bridge) {
            throw new Error('Expected server table runtime bridge.')
        }
        const unregister = bridge.registerExternalRowSource({
            findRow: (key) => externalRows.get(key),
            patchRows: (nextRows) => {
                for (const row of nextRows) {
                    if (externalRows.has(row._key)) {
                        externalRows.set(row._key, row)
                    }
                }
            },
        })

        let optimisticStart: unknown = undefined
        transport.setSetHandler(() => {
            optimisticStart = externalRows.get('ext_1')?.cells['starts_at']
            return {
                ok: true,
                status: 'success',
                refresh: 'row',
                row: createTableRow({
                    _key: 'ext_1',
                    _version: 'v5',
                    cells: { title: 'Lazy child', starts_at: '2026-06-05', effort: 2 },
                }),
                affected_rows: [
                    createTableRow({
                        _key: 'parent_1',
                        _version: 'v2',
                        cells: { title: 'Epic', starts_at: '2026-06-01', effort: 8 },
                    }),
                ],
                meta: {},
            }
        })

        await table.invokeViewModeAction(
            'gantt',
            'ext_1',
            'reschedule',
            { start_date: '2026-06-05' },
            {
                optimisticPatch: (row) => ({
                    ...row,
                    cells: { ...row.cells, starts_at: '2026-06-05' },
                }),
            },
        )

        expect(optimisticStart).toBe('2026-06-05')
        expect(transport.setCalls[0]?.payload).toMatchObject({
            operation: 'view_mode_action',
            row_key: 'ext_1',
            version: 'v4',
        })
        expect(externalRows.get('ext_1')?._version).toBe('v5')
        expect(table.rows.value[0]?.cells['effort']).toBe(8)

        // Error rolls back external optimistic patch
        transport.enqueueSetResponse(
            new TableHttpError({
                message: 'Invalid date range',
                status: 422,
                code: 'validation_failed',
            }),
        )
        await expect(
            table.invokeViewModeAction(
                'gantt',
                'ext_1',
                'reschedule',
                { start_date: '2026-06-09' },
                {
                    optimisticPatch: (row) => ({
                        ...row,
                        cells: { ...row.cells, starts_at: '2026-06-09' },
                    }),
                },
            ),
        ).rejects.toThrow()
        expect(externalRows.get('ext_1')?.cells['starts_at']).toBe('2026-06-05')

        // 409 version_conflict patches freshRow into external source
        transport.enqueueSetResponse(
            new TableHttpError({
                message: 'Conflict',
                status: 409,
                code: 'version_conflict',
                data: {
                    message: 'Conflict',
                    code: 'version_conflict',
                    row: createTableRow({
                        _key: 'ext_1',
                        _version: 'v9',
                        cells: { title: 'Lazy child', starts_at: '2026-06-11', effort: 2 },
                    }),
                },
            }),
        )
        await expect(
            table.invokeViewModeAction('gantt', 'ext_1', 'reschedule', { start_date: '2026-06-10' }),
        ).rejects.toThrow()
        expect(externalRows.get('ext_1')?._version).toBe('v9')
        expect(externalRows.get('ext_1')?.cells['starts_at']).toBe('2026-06-11')
        unregister()

        // DataTableContent forwards invokeViewModeAction alongside ui, components, topScrollbar, maxHeight, and slots
        const receivedProps: Record<string, unknown> = {}
        const CustomView = defineComponent({
            props: [
                'invokeViewModeAction',
                'ui',
                'components',
                'topScrollbar',
                'maxHeight',
            ],
            setup(viewProps, { slots: viewSlots }) {
                Object.assign(receivedProps, viewProps)
                return () => h('div', { 'data-custom-view': '1' }, viewSlots['empty']?.({}))
            },
        })
        const wrapper = mount(DataTable, {
            props: {
                initial: payload,
                transport,
                options: { syncUrl: false },
                views: { 'tabula:view-gantt': CustomView },
                ui: { root: 'custom-ui-root' },
                topScrollbar: true,
                maxHeight: '420px',
            },
            slots: {
                empty: () => h('span', { 'data-forwarded-empty': '1' }, 'Empty slot'),
            },
        })
        await flushPromises()
        expect(typeof receivedProps['invokeViewModeAction']).toBe('function')
        expect(receivedProps['topScrollbar']).toBe(true)
        expect(receivedProps['maxHeight']).toBe('420px')
        expect((receivedProps['ui'] as Record<string, unknown> | undefined)?.['root']).toBe(
            'custom-ui-root',
        )
        expect(wrapper.find('[data-forwarded-empty="1"]').exists()).toBe(true)
        wrapper.unmount()
    })
})

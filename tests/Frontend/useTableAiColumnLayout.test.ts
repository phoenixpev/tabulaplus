import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, effectScope, h, nextTick, type EffectScope } from 'vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import { buildAppliedUiSnapshot } from '../../resources/js/composables/useTableAi'
import {
    createColumnSchema,
    createFilterSchema,
    createMockTransport,
    createTablePayload,
} from '../../resources/js/testing'
import type { AiUiSnapshot } from '../../resources/js/types/components'
import type { TableHttpClient, TableHttpRequest, TableHttpResponse } from '../../resources/js/types/transport'
import type { AiQueryProposalResponse, AiUiPatch } from '../../resources/js/types/wire'
import {
    parseStoredPreferences,
    reconcileColumnPreferences,
} from '../../resources/js/utils/columnPreferences'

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

function createLayoutAiPayload(overrides?: Parameters<typeof createTablePayload>[0]) {
    const {
        capabilities: capsOverride,
        ai: aiOverride,
        tabs: tabsOverride,
        filter_presets: presetsOverride,
        group_by_options: groupByOverride,
        column_sets: colSetsOverride,
        ...restSchema
    } = overrides?.schema ?? {}

    return createTablePayload({
        ...overrides,
        schema: {
            name: 'orders',
            schema_version: 1,
            default_density: 'comfortable',
            default_per_page: 25,
            per_page_options: [10, 25, 50],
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
                      max_prompt_length: 500,
                      merge_mode: 'merge',
                      example_prompts: [],
                      allow_row_sample: false,
                      ...(aiOverride ?? {}),
                  },
            column_sets: colSetsOverride ?? [
                { key: 'finance', label: 'Finance', columns: ['order_number', 'amount'] },
            ],
            ...(tabsOverride !== undefined ? { tabs: tabsOverride } : {}),
            ...(presetsOverride !== undefined ? { filter_presets: presetsOverride } : {}),
            ...(groupByOverride !== undefined ? { group_by_options: groupByOverride } : {}),
        },
        columns: overrides?.columns ?? [
            createColumnSchema({
                key: 'id',
                label: 'ID',
                toggleable: false,
                pinnable: false,
                meta: { locked: true },
            }),
            createColumnSchema({
                key: 'status',
                label: 'Status',
                pinnable: true,
            }),
            createColumnSchema({
                key: 'order_number',
                label: 'Order #',
                pinnable: true,
                default_pin: 'left',
            }),
            createColumnSchema({
                key: 'customer',
                label: 'Customer',
                pinnable: true,
            }),
            createColumnSchema({
                key: 'amount',
                label: 'Amount',
                pinnable: true,
            }),
            createColumnSchema({
                key: 'notes',
                label: 'Notes',
                pinnable: false,
            }),
        ],
        filters: overrides?.filters ?? [
            createFilterSchema({
                key: 'status',
                label: 'Status',
                type: 'select',
                options: [{ value: 'overdue', label: 'Overdue' }],
            }),
        ],
    })
}

describe('useTableAi column layout presets (FEAT-25)', () => {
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

    function mountTableHarness(
        ...args: Parameters<typeof useServerTable>
    ): {
        table: ReturnType<typeof useServerTable>
        unmount: () => void
    } {
        let table!: ReturnType<typeof useServerTable>
        const Harness = defineComponent({
            setup() {
                table = useServerTable(...args)
                return () => h('div')
            },
        })
        const wrapper = mount(Harness)
        return {
            table,
            unmount: () => wrapper.unmount(),
        }
    }

    beforeEach(() => {
        window.history.replaceState(null, '', '/')
        window.localStorage.clear()
    })

    afterEach(() => {
        while (activeScopes.length > 0) {
            activeScopes.pop()?.stop()
        }
        vi.useRealTimers()
    })

    it('gates canColumnLayout per capability and omits/filters ui_state appropriately', async () => {
        const transport = createMockTransport()
        const proposal: AiQueryProposalResponse = {
            proposal_id: 'p1',
            schema_hash: 'h1',
            patch: {},
            ui_patch: { density: 'compact' },
            validated_state: createLayoutAiPayload().state,
            applied_chips: [
                { type: 'density', key: 'compact', label: 'Density', value_label: 'Compact' },
            ],
            explanation: 'Compact density',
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

        // Disabled when ai.column_layout is false
        const disabledPayload = createLayoutAiPayload({
            schema: {
                ai: { column_layout: false },
                capabilities: { ai_column_layout: false },
            },
        })
        const { table: disabledTable } = createScopedTable(disabledPayload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })
        expect(disabledTable.ai.canColumnLayout.value).toBe(false)
        await disabledTable.ai.submitAiQuery('compact density')
        expect(calls[0]?.body).not.toHaveProperty('ui_state')

        // Disabled if all four table layout capabilities are false
        const allOffPayload = createLayoutAiPayload({
            schema: {
                capabilities: {
                    ai_column_layout: true,
                    column_ordering: false,
                    column_pinning: false,
                    density_toggle: false,
                    wrap_toggle: false,
                },
            },
        })
        const { table: allOffTable } = createScopedTable(allOffPayload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })
        expect(allOffTable.ai.canColumnLayout.value).toBe(false)

        // Enabled with partial capabilities (ordering off, pinning on, density on, wrap off)
        const partialPayload = createLayoutAiPayload({
            schema: {
                capabilities: {
                    column_ordering: false,
                    column_pinning: true,
                    density_toggle: true,
                    wrap_toggle: false,
                },
            },
        })
        const { table: partialTable } = createScopedTable(partialPayload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })
        expect(partialTable.ai.canColumnLayout.value).toBe(true)
        // Force non-pinnable/unknown keys into columnPinning to verify ui_state filtering
        partialTable.columnPinning.value = {
            start: ['customer', 'notes', 'unknown_col'],
            end: ['customer', 'amount'],
        }
        await partialTable.ai.submitAiQuery('compact density')
        const sentBody = calls[1]?.body as { ui_state?: Record<string, unknown> }
        expect(sentBody.ui_state).toEqual({
            column_pinning: { left: ['customer'], right: ['amount'] },
            density: 'comfortable',
        })
    })

    it('buildAppliedUiSnapshot handles ordering, locked guards, pinning conflict/pinnable guards, density, wrap, reset_layout, and FEAT-12 composition', () => {
        const payload = createLayoutAiPayload({
            schema: {
                capabilities: {
                    ai_column_visibility: true,
                },
                ai: {
                    column_visibility: true,
                },
            },
        })
        const schema = payload.schema
        const currentSnapshot: AiUiSnapshot = {
            columnVisibility: {
                id: true,
                status: true,
                order_number: true,
                customer: true,
                amount: true,
                notes: true,
            },
            columnOrder: ['id', 'status', 'order_number', 'customer', 'amount', 'notes'],
            columnPinning: { start: ['order_number'], end: [] },
            density: 'comfortable',
            wrapMode: 'truncate',
            columnWrapModes: { status: 'nowrap' },
        }

        // 1. move_columns_first + move_columns_last overlap + locked column anchor + 0 lost columns
        const orderRes = buildAppliedUiSnapshot(
            {
                move_columns_first: ['customer', 'amount', 'id', 'non_existent'],
                move_columns_last: ['amount', 'notes'],
            },
            currentSnapshot,
            schema,
            new Set(),
        )
        expect(orderRes).toEqual({
            columnOrder: ['id', 'customer', 'amount', 'status', 'order_number', 'notes'],
        })
        expect(orderRes?.columnOrder).toHaveLength(schema.columns.length)

        // Locked-only column_order is rejected (returns null)
        expect(
            buildAppliedUiSnapshot({ column_order: ['id'] }, currentSnapshot, schema, new Set()),
        ).toBeNull()

        // Partial column_order preserves locked 'id' at index 0 and appends remaining columns
        const partialOrderRes = buildAppliedUiSnapshot(
            { column_order: ['notes', 'amount'] },
            currentSnapshot,
            schema,
            new Set(),
        )
        expect(partialOrderRes).toEqual({
            columnOrder: ['id', 'notes', 'amount', 'status', 'order_number', 'customer'],
        })

        // 2. Pinning: non-pinnable ('notes') rejected, pin_left beats pin_right, pins beat unpin_columns
        const pinRes = buildAppliedUiSnapshot(
            {
                pin_left: ['customer', 'notes'],
                pin_right: ['customer', 'status'],
                unpin_columns: ['order_number', 'customer'],
            },
            currentSnapshot,
            schema,
            new Set(),
        )
        expect(pinRes).toEqual({
            columnPinning: {
                start: ['customer'],
                end: ['status'],
            },
        })
        expect(
            buildAppliedUiSnapshot({ pin_left: ['notes'] }, currentSnapshot, schema, new Set()),
        ).toBeNull()

        // 3. Density, wrap, column_wrap with prototype pollution and unknown keys rejected
        const maliciousColumnWrap = JSON.parse(
            '{"__proto__":"wrap","constructor":"wrap","prototype":"wrap","notes":"wrap","secret":"wrap","amount":"bogus"}',
        ) as AiUiPatch['column_wrap']
        const wrapRes = buildAppliedUiSnapshot(
            {
                density: 'compact',
                wrap: 'nowrap',
                column_wrap: maliciousColumnWrap,
            },
            currentSnapshot,
            schema,
            new Set(),
        )
        expect(wrapRes).toEqual({
            density: 'compact',
            wrapMode: 'nowrap',
            columnWrapModes: { status: 'nowrap', notes: 'wrap' },
        })
        expect(Object.prototype.hasOwnProperty.call(wrapRes?.columnWrapModes ?? {}, '__proto__')).toBe(
            false,
        )

        // 4. reset_layout resets allowed layout capabilities without resetting columnVisibility, and composes with sibling overrides
        const resetRes = buildAppliedUiSnapshot(
            { reset_layout: true, density: 'spacious' },
            {
                ...currentSnapshot,
                columnVisibility: { ...currentSnapshot.columnVisibility, notes: false },
                columnOrder: ['id', 'notes', 'amount', 'customer', 'order_number', 'status'],
                columnPinning: { start: ['customer'], end: ['status'] },
                density: 'compact',
                wrapMode: 'wrap',
                columnWrapModes: { notes: 'wrap' },
            },
            schema,
            new Set(),
        )
        expect(resetRes).toEqual({
            columnOrder: ['id', 'status', 'order_number', 'customer', 'amount', 'notes'],
            columnPinning: { start: ['order_number'], end: [] },
            density: 'spacious',
            wrapMode: 'truncate',
            columnWrapModes: {},
        })
        expect(resetRes?.columnVisibility).toBeUndefined()

        // 5. FEAT-12 + FEAT-25 composition (column_set + pin_left + density + column_wrap)
        const composedRes = buildAppliedUiSnapshot(
            {
                column_set: 'finance',
                pin_left: ['amount'],
                density: 'compact',
                column_wrap: { notes: 'wrap' },
            },
            currentSnapshot,
            schema,
            new Set(),
        )
        expect(composedRes).toEqual({
            columnVisibility: {
                id: true,
                status: false,
                order_number: true,
                customer: false,
                amount: true,
                notes: false,
            },
            columnOrder: ['order_number', 'amount', 'id', 'status', 'customer', 'notes'],
            columnPinning: { start: ['order_number', 'amount'], end: [] },
            density: 'compact',
            columnWrapModes: { status: 'nowrap', notes: 'wrap' },
        })
    })

    it('applies pure layout proposals with 0 data refetches (even in replace mode), supports chip exclusion, and restores full snapshot on Undo', async () => {
        const transport = createMockTransport()
        const proposal: AiQueryProposalResponse = {
            proposal_id: 'p_layout',
            schema_hash: 'mock-schema-hash',
            patch: {},
            ui_patch: {
                move_columns_first: ['order_number', 'customer', 'amount'],
                pin_left: ['customer'],
                density: 'compact',
                column_wrap: { notes: 'wrap' },
            },
            validated_state: createLayoutAiPayload().state,
            applied_chips: [
                {
                    type: 'move_columns_first',
                    key: 'move_columns_first',
                    label: 'Move first',
                    value_label: 'Order #, Customer, Amount',
                },
                { type: 'pin_left', key: 'customer', label: 'Pin left', value_label: 'Customer' },
                { type: 'density', key: 'compact', label: 'Density', value_label: 'Compact' },
                { type: 'column_wrap', key: 'notes', label: 'Wrap', value_label: 'Notes' },
            ],
            explanation: 'Applied layout preset.',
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

        const payload = createLayoutAiPayload({
            schema: {
                ai: { merge_mode: 'replace' },
            },
            state: {
                page: 2,
                per_page: 25,
                filters: { status: 'overdue' },
            },
        })
        const { table } = createScopedTable(payload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        const initialOrder = [...table.columnOrder.value]
        const initialPinning = {
            start: [...table.columnPinning.value.start],
            end: [...table.columnPinning.value.end],
        }
        const initialDensity = table.density.value
        const initialWrapMode = table.wrapMode.value
        const initialColWraps = { ...(table.columnWrapModes?.value ?? {}) }

        await table.ai.submitAiQuery('put order_number, customer, amount first, pin customer left, compact, wrap notes')
        // Exclude pin_left:customer chip only
        table.ai.toggleProposalChip('pin_left:customer')
        table.ai.applyAiProposal()
        await flushPromises()

        // 0 redundant table GET refetches even with merge_mode: 'replace'
        expect(transport.getCalls).toHaveLength(0)
        expect(table.queryState.value.filters).toEqual({ status: 'overdue' })
        expect(table.queryState.value.page).toBe(2)
        expect(table.ai.queryStatus.value).toBe('applied')
        expect(table.ai.previousStateSnapshot.value).toBeNull()
        expect(table.ai.previousUiSnapshot.value).not.toBeNull()

        expect(table.columnOrder.value).toEqual([
            'id',
            'order_number',
            'customer',
            'amount',
            'status',
            'notes',
        ])
        expect(table.columnPinning.value).toEqual(initialPinning)
        expect(table.density.value).toBe('compact')
        expect(table.columnWrapModes?.value).toEqual({ notes: 'wrap' })

        // 1-click Undo restores full pre-AI layout with 0 GET refetches
        table.ai.undoLastAiQuery()
        await flushPromises()

        expect(transport.getCalls).toHaveLength(0)
        expect(table.ai.queryStatus.value).toBe('idle')
        expect(table.ai.previousUiSnapshot.value).toBeNull()
        expect(table.columnOrder.value).toEqual(initialOrder)
        expect(table.columnPinning.value).toEqual(initialPinning)
        expect(table.density.value).toBe(initialDensity)
        expect(table.wrapMode.value).toBe(initialWrapMode)
        expect(table.columnWrapModes?.value).toEqual(initialColWraps)
    })

    it('handles combined query + layout proposals and skips refetch when all query chips are excluded', async () => {
        const transport = createMockTransport()
        const combinedProposal: AiQueryProposalResponse = {
            proposal_id: 'p_combined',
            schema_hash: 'mock-schema-hash',
            patch: {
                filters: { status: 'overdue' },
                sort: [{ column: 'amount', direction: 'desc' }],
            },
            ui_patch: {
                move_columns_first: ['customer', 'amount'],
                density: 'compact',
            },
            validated_state: createLayoutAiPayload().state,
            applied_chips: [
                { type: 'filter', key: 'status', label: 'Status', value_label: 'Overdue' },
                { type: 'sort', key: 'amount', label: 'Amount', value_label: 'Desc' },
                {
                    type: 'move_columns_first',
                    key: 'move_columns_first',
                    label: 'Move first',
                    value_label: 'Customer, Amount',
                },
                { type: 'density', key: 'compact', label: 'Density', value_label: 'Compact' },
            ],
            explanation: 'Combined filter + layout.',
            confidence: 0.94,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }
        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: combinedProposal,
        }))

        const { table } = createScopedTable(createLayoutAiPayload(), {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        // Exclude all query chips -> only layout chips apply -> 0 GET refetches
        await table.ai.submitAiQuery('overdue orders, move customer and amount first, compact')
        table.ai.toggleProposalChip('filter:status')
        table.ai.toggleProposalChip('sort:amount')
        table.ai.applyAiProposal()
        await flushPromises()

        expect(transport.getCalls).toHaveLength(0)
        expect(table.density.value).toBe('compact')
        expect(table.columnOrder.value.slice(0, 3)).toEqual(['id', 'customer', 'amount'])
        table.ai.undoLastAiQuery()
        await flushPromises()
        expect(transport.getCalls).toHaveLength(0)

        // Apply full combined proposal -> 1 GET refetch, Undo restores both query + layout
        await table.ai.submitAiQuery('overdue orders, move customer and amount first, compact')
        table.ai.applyAiProposal()
        await flushPromises()

        expect(transport.getCalls).toHaveLength(1)
        expect(table.queryState.value.filters).toEqual({ status: 'overdue' })
        expect(table.queryState.value.sort).toEqual([{ column: 'amount', direction: 'desc' }])
        expect(table.density.value).toBe('compact')

        // discardAiProposal when in 'proposal' after prior apply returns to 'applied'
        await table.ai.submitAiQuery('another query')
        table.ai.discardAiProposal()
        expect(table.ai.queryStatus.value).toBe('applied')

        table.ai.undoLastAiQuery()
        await flushPromises()
        expect(transport.getCalls).toHaveLength(2)
        expect(table.queryState.value.filters).toEqual({})
        expect(table.queryState.value.sort).toEqual([])
        expect(table.density.value).toBe('comfortable')
    })

    it('persists layout Apply & Undo across client, database (no POST /set on wrap-only, suppressedWrapTuple check), and null PreferenceStore drivers', async () => {
        // 1. preference_driver: 'client'
        vi.useFakeTimers()
        const clientTransport = createMockTransport()
        const layoutProposal: AiQueryProposalResponse = {
            proposal_id: 'p_client',
            schema_hash: 'h',
            patch: {},
            ui_patch: {
                pin_left: ['customer'],
                density: 'compact',
                wrap: 'wrap',
                column_wrap: { notes: 'nowrap' },
            },
            validated_state: createLayoutAiPayload().state,
            applied_chips: [
                { type: 'pin_left', key: 'customer', label: 'Pin left', value_label: 'Customer' },
                { type: 'density', key: 'compact', label: 'Density', value_label: 'Compact' },
                { type: 'wrap', key: 'wrap', label: 'Text wrap', value_label: 'Wrap' },
                { type: 'column_wrap', key: 'notes', label: 'No wrap', value_label: 'Notes' },
            ],
            explanation: 'Layout updated',
            confidence: 0.95,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }
        const { client: clientHttp } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: layoutProposal,
        }))
        const clientPayload = createLayoutAiPayload({
            schema: { name: 'orders_client', preference_driver: 'client' },
        })
        const mountedClient = mountTableHarness(clientPayload, {
            transport: clientTransport,
            httpClient: clientHttp,
            syncUrl: false,
        })
        await flushPromises()

        await mountedClient.table.ai.submitAiQuery('layout')
        mountedClient.table.ai.applyAiProposal()
        await nextTick()
        vi.advanceTimersByTime(250)

        const storageKey = 'tabula:orders_client:orders_client:v1'
        const storedAfterApply = parseStoredPreferences(
            window.localStorage.getItem(storageKey) ?? '',
        )
        expect(storedAfterApply?.density).toBe('compact')
        expect(storedAfterApply?.wrap_mode).toBe('wrap')
        expect(storedAfterApply?.columns?.pinned?.left).toEqual(['order_number', 'customer'])
        expect(storedAfterApply?.columns?.wrap_modes).toEqual({ notes: 'nowrap' })

        // Undo reverts localStorage
        mountedClient.table.ai.undoLastAiQuery()
        await nextTick()
        vi.advanceTimersByTime(250)
        const storedAfterUndo = parseStoredPreferences(
            window.localStorage.getItem(storageKey) ?? '',
        )
        expect(storedAfterUndo?.density).toBe('comfortable')
        expect(storedAfterUndo?.wrap_mode).toBe('truncate')
        expect(storedAfterUndo?.columns?.pinned?.left).toEqual(['order_number'])
        expect(storedAfterUndo?.columns?.wrap_modes).toBeUndefined()

        // resetPreferences clears columnWrapModes and deletes storage
        mountedClient.table.setColumnWrapMode?.('notes', 'wrap')
        await nextTick()
        vi.advanceTimersByTime(250)
        expect(window.localStorage.getItem(storageKey)).not.toBeNull()
        await mountedClient.table.resetPreferences()
        await flushPromises()
        vi.advanceTimersByTime(250)
        expect(mountedClient.table.columnWrapModes?.value).toEqual({})
        expect(window.localStorage.getItem(storageKey)).toBeNull()
        mountedClient.unmount()
        vi.useRealTimers()

        // 2. preference_driver: 'database' — wrap-only sends 0 POST /set, updates localStorage even when wrapMode stays equal, and deletes columns.wrap_modes on Undo
        window.localStorage.clear()
        const dbTransport = createMockTransport()
        let nextProposal: AiQueryProposalResponse = {
            proposal_id: 'p_wrap_only',
            schema_hash: 'h',
            patch: {},
            ui_patch: { column_wrap: { notes: 'wrap' } },
            validated_state: createLayoutAiPayload().state,
            applied_chips: [
                { type: 'column_wrap', key: 'notes', label: 'Wrap', value_label: 'Notes' },
            ],
            explanation: 'Wrap notes',
            confidence: 0.97,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }
        const { client: dbHttp } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: nextProposal,
        }))
        const dbPayload = createLayoutAiPayload({
            schema: { name: 'orders_db', preference_driver: 'database' },
        })
        const mountedDb = mountTableHarness(dbPayload, {
            transport: dbTransport,
            httpClient: dbHttp,
            syncUrl: false,
        })
        await flushPromises()

        await mountedDb.table.ai.submitAiQuery('wrap notes')
        mountedDb.table.ai.applyAiProposal()
        await flushPromises()
        await nextTick()

        expect(dbTransport.setCalls).toHaveLength(0)
        expect(mountedDb.table.columnWrapModes?.value).toEqual({ notes: 'wrap' })
        const dbStorageKey = 'tabula:orders_db:orders_db:v1'
        const dbStoredAfterWrap = parseStoredPreferences(
            window.localStorage.getItem(dbStorageKey) ?? '',
        )
        expect(dbStoredAfterWrap?.columns?.wrap_modes).toEqual({ notes: 'wrap' })

        mountedDb.table.ai.undoLastAiQuery()
        await flushPromises()
        await nextTick()
        expect(dbTransport.setCalls).toHaveLength(0)
        expect(mountedDb.table.columnWrapModes?.value).toEqual({})
        const dbRawAfterUndo = JSON.parse(window.localStorage.getItem(dbStorageKey) ?? '{}') as {
            columns?: Record<string, unknown>
        }
        expect(dbRawAfterUndo.columns?.['wrap_modes']).toBeUndefined()

        // Reset layout on database driver sends save_preferences (NOT reset_preferences) and preserves per_page
        nextProposal = {
            proposal_id: 'p_reset_db',
            schema_hash: 'h',
            patch: {},
            ui_patch: { reset_layout: true },
            validated_state: createLayoutAiPayload().state,
            applied_chips: [
                {
                    type: 'reset_layout',
                    key: 'reset_layout',
                    label: 'Layout',
                    value_label: 'Reset to defaults',
                },
            ],
            explanation: 'Reset layout',
            confidence: 0.99,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }
        mountedDb.table.setDensity('compact')
        await mountedDb.table.ai.submitAiQuery('reset layout')
        mountedDb.table.ai.applyAiProposal()
        await flushPromises()
        expect(dbTransport.setCalls).toHaveLength(1)
        expect(dbTransport.setCalls[0]?.payload.operation).toBe('save_preferences')
        expect(mountedDb.table.density.value).toBe('comfortable')
        expect(mountedDb.table.queryState.value.per_page).toBe(25)

        mountedDb.table.ai.undoLastAiQuery()
        await flushPromises()
        expect(dbTransport.setCalls).toHaveLength(2)
        expect(dbTransport.setCalls[1]?.payload.operation).toBe('save_preferences')
        expect(mountedDb.table.density.value).toBe('compact')
        mountedDb.unmount()

        // 3. preference_driver: 'null' performs 0 localStorage writes and 0 POST /set
        window.localStorage.clear()
        const nullTransport = createMockTransport()
        const { client: nullHttp } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: layoutProposal,
        }))
        const nullPayload = createLayoutAiPayload({
            schema: { name: 'orders_null', preference_driver: 'null' },
        })
        const mountedNull = mountTableHarness(nullPayload, {
            transport: nullTransport,
            httpClient: nullHttp,
            syncUrl: false,
        })
        await flushPromises()
        await mountedNull.table.ai.submitAiQuery('layout')
        mountedNull.table.ai.applyAiProposal()
        await flushPromises()
        expect(nullTransport.setCalls).toHaveLength(0)
        expect(window.localStorage.length).toBe(0)
        mountedNull.unmount()
    })

    it('reconciles wrap_modes safely in parseStoredPreferences and reconcileColumnPreferences', () => {
        const rawJson = JSON.stringify({
            wrap_mode: 'truncate',
            columns: {
                visible: ['id', 'notes'],
                order: ['id', 'notes'],
                pinned: { left: [], right: [] },
                widths: {},
                wrap_modes: {
                    notes: 'wrap',
                    removed_col: 'nowrap',
                    status: 'invalid_mode',
                },
            },
        }).replace('"notes":"wrap"', '"__proto__":"wrap","constructor":"wrap","notes":"wrap"')

        const parsed = parseStoredPreferences(rawJson)
        expect(parsed?.columns?.wrap_modes).toEqual({
            notes: 'wrap',
            removed_col: 'nowrap',
        })
        expect(
            Object.prototype.hasOwnProperty.call(parsed?.columns?.wrap_modes ?? {}, '__proto__'),
        ).toBe(false)

        const payload = createLayoutAiPayload()
        const reconciled = reconcileColumnPreferences(parsed!, payload.schema)
        expect(reconciled.wrapModes).toEqual({ notes: 'wrap' })
    })
})

import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, effectScope, h, nextTick, type EffectScope } from 'vue'
import DataTable from '../../resources/js/components/DataTable.vue'
import {
    buildAppliedUiSnapshot,
    useServerTable,
} from '../../resources/js/headless'
import {
    createColumnSchema,
    createFilterSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import type { AiUiSnapshot } from '../../resources/js/types/components'
import type { TableHttpClient, TableHttpRequest, TableHttpResponse } from '../../resources/js/types/transport'
import type { AiQueryProposalResponse } from '../../resources/js/types/wire'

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

function createColumnVisibilityAiPayload(overrides?: Parameters<typeof createTablePayload>[0]) {
    const {
        capabilities: capOverrides,
        ai: aiOverrides,
        ...restSchemaOverrides
    } = overrides?.schema ?? {}

    return createTablePayload({
        ...overrides,
        schema: {
            name: 'orders',
            schema_version: 1,
            column_sets: [
                {
                    key: 'finance',
                    label: 'Finance',
                    columns: ['order_number', 'currency', 'total', 'tax'],
                },
                {
                    key: 'compact',
                    label: 'Compact',
                    columns: ['order_number', 'total'],
                },
            ],
            ...restSchemaOverrides,
            capabilities: {
                column_visibility: true,
                column_ordering: true,
                ai_query: true,
                ai_column_visibility: true,
                ...(capOverrides ?? {}),
            },
            ai:
                aiOverrides === null
                    ? null
                    : {
                          query: true,
                          summarize: false,
                          import_assist: false,
                          column_visibility: true,
                          max_prompt_length: 500,
                          merge_mode: 'merge',
                          example_prompts: ['Hide Notes and show Currency'],
                          allow_row_sample: false,
                          ...(aiOverrides ?? {}),
                      },
        },
        columns: overrides?.columns ?? [
            createColumnSchema({
                key: 'order_number',
                label: 'Order Number',
                toggleable: false,
                hidden_by_default: false,
            }),
            createColumnSchema({
                key: 'customer',
                label: 'Customer',
                toggleable: true,
                hidden_by_default: false,
            }),
            createColumnSchema({
                key: 'notes',
                label: 'Notes',
                toggleable: true,
                hidden_by_default: false,
            }),
            createColumnSchema({
                key: 'currency',
                label: 'Currency',
                toggleable: true,
                hidden_by_default: true,
            }),
            createColumnSchema({
                key: 'total',
                label: 'Total',
                toggleable: true,
                hidden_by_default: false,
            }),
            createColumnSchema({
                key: 'tax',
                label: 'Tax',
                toggleable: true,
                hidden_by_default: true,
            }),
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
            createTableRow({
                _key: '1',
                cells: {
                    order_number: 'ORD-1001',
                    customer: 'Acme Corp',
                    notes: 'VIP delivery',
                    currency: 'USD',
                    total: 15000,
                    tax: 1500,
                },
            }),
        ],
    })
}

describe('useTableAi column visibility (FEAT-12)', () => {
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
        window.localStorage.clear()
    })

    afterEach(() => {
        vi.useRealTimers()
        while (activeScopes.length > 0) {
            activeScopes.pop()?.stop()
        }
    })

    it('gates canColumnVisibility across schema.ai, capabilities.ai_column_visibility, and capabilities.column_visibility and omits ui_state when disabled', async () => {
        const transport = createMockTransport()
        const proposal: AiQueryProposalResponse = {
            proposal_id: 'p_gate',
            schema_hash: 'mock-schema-hash',
            patch: { search: 'acme' },
            validated_state: createColumnVisibilityAiPayload().state,
            applied_chips: [{ type: 'search', key: 'search', label: 'Search', value_label: 'acme' }],
            explanation: 'Search acme',
            confidence: 0.9,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }
        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: proposal,
        }))

        const aiFlagOff = createColumnVisibilityAiPayload({
            schema: { ai: { column_visibility: false } },
        })
        const { table: t1 } = createScopedTable(aiFlagOff, {
            transport,
            httpClient: client,
            syncUrl: false,
        })
        expect(t1.ai.canColumnVisibility.value).toBe(false)
        await t1.ai.submitAiQuery('acme')
        expect(calls[0]?.body).toBeDefined()
        expect('ui_state' in (calls[0]?.body as Record<string, unknown>)).toBe(false)

        const capAiOff = createColumnVisibilityAiPayload({
            schema: { capabilities: { ai_column_visibility: false } },
        })
        const { table: t2 } = createScopedTable(capAiOff, {
            transport,
            httpClient: client,
            syncUrl: false,
        })
        expect(t2.ai.canColumnVisibility.value).toBe(false)

        const capTableOff = createColumnVisibilityAiPayload({
            schema: { capabilities: { column_visibility: false } },
        })
        const { table: t3 } = createScopedTable(capTableOff, {
            transport,
            httpClient: client,
            syncUrl: false,
        })
        expect(t3.ai.canColumnVisibility.value).toBe(false)
        await t3.ai.submitAiQuery('acme')
        expect('ui_state' in (calls[1]?.body as Record<string, unknown>)).toBe(false)

        const enabledPayload = createColumnVisibilityAiPayload()
        const { table: t4 } = createScopedTable(enabledPayload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })
        expect(t4.ai.canColumnVisibility.value).toBe(true)
        // Inject an unrelated stale key into columnVisibility to confirm filtering to schema.columns
        t4.columnVisibility.value = {
            ...t4.columnVisibility.value,
            secret_hidden_col: false,
        }
        await t4.ai.submitAiQuery('hide notes')
        expect(calls[2]?.body).toMatchObject({
            ui_state: {
                column_visibility: {
                    order_number: true,
                    customer: true,
                    notes: true,
                    currency: false,
                    total: true,
                    tax: false,
                },
            },
        })
        const sentUiState = (
            calls[2]?.body as { ui_state?: { column_visibility?: Record<string, boolean> } }
        ).ui_state?.column_visibility
        expect(sentUiState).not.toHaveProperty('secret_hidden_col')
    })

    it('resolves hide_columns, show_columns, visible_columns, column_set, conflicts, Layer 3 locks, min-1 guard, and prototype pollution in buildAppliedUiSnapshot', () => {
        const payload = createColumnVisibilityAiPayload()
        const schema = payload.schema
        const initialSnapshot: AiUiSnapshot = {
            columnVisibility: {
                order_number: true,
                customer: true,
                notes: true,
                currency: false,
                total: true,
                tax: false,
            },
            columnOrder: ['order_number', 'customer', 'notes', 'currency', 'total', 'tax'],
        }

        expect(buildAppliedUiSnapshot(null, initialSnapshot, schema, new Set())).toBeNull()
        expect(buildAppliedUiSnapshot({}, initialSnapshot, schema, new Set())).toBeNull()

        // Incremental hide + show
        const inc = buildAppliedUiSnapshot(
            { hide_columns: ['notes'], show_columns: ['currency'] },
            initialSnapshot,
            schema,
            new Set(),
        )
        expect(inc?.columnVisibility).toEqual({
            order_number: true,
            customer: true,
            notes: false,
            currency: true,
            total: true,
            tax: false,
        })
        expect(inc?.columnOrder).toBeUndefined()

        // Explicit visible_columns keeps non-toggleable order_number visible even if omitted
        const visOnly = buildAppliedUiSnapshot(
            { visible_columns: ['total'] },
            initialSnapshot,
            schema,
            new Set(),
        )
        expect(visOnly?.columnVisibility).toEqual({
            order_number: true,
            customer: false,
            notes: false,
            currency: false,
            total: true,
            tax: false,
        })

        // column_set beats visible_columns and composes with show_columns/hide_columns + mergeColumnOrder
        const setAndInc = buildAppliedUiSnapshot(
            {
                column_set: 'finance',
                visible_columns: ['customer'],
                show_columns: ['notes'],
                hide_columns: ['tax'],
            },
            initialSnapshot,
            schema,
            new Set(),
        )
        expect(setAndInc?.columnVisibility).toEqual({
            order_number: true,
            customer: false,
            notes: true,
            currency: true,
            total: true,
            tax: false,
        })
        expect(setAndInc?.columnOrder).toEqual([
            'order_number',
            'currency',
            'total',
            'tax',
            'customer',
            'notes',
        ])

        // Conflict resolution: show_columns beats hide_columns for the same column
        const showBeatsHide = buildAppliedUiSnapshot(
            { show_columns: ['currency'], hide_columns: ['currency'] },
            initialSnapshot,
            schema,
            new Set(),
        )
        expect(showBeatsHide?.columnVisibility?.['currency']).toBe(true)

        // Layer 3 non-toggleable guard rejects hiding order_number alone and forces true even if snapshot was false
        expect(
            buildAppliedUiSnapshot(
                { hide_columns: ['order_number'] },
                initialSnapshot,
                schema,
                new Set(),
            ),
        ).toBeNull()

        const corruptedSnapshot: AiUiSnapshot = {
            columnVisibility: { ...initialSnapshot.columnVisibility, order_number: false },
        }
        const forcedTrue = buildAppliedUiSnapshot(
            { hide_columns: ['notes'] },
            corruptedSnapshot,
            schema,
            new Set(),
        )
        expect(forcedTrue?.columnVisibility?.['order_number']).toBe(true)
        expect(forcedTrue?.columnVisibility?.['notes']).toBe(false)

        // Minimum-1-visible-column guard when every column is toggleable
        const allToggleableSchema = createColumnVisibilityAiPayload({
            columns: [
                createColumnSchema({ key: 'a', toggleable: true, hidden_by_default: false }),
                createColumnSchema({ key: 'b', toggleable: true, hidden_by_default: true }),
            ],
        }).schema
        expect(
            buildAppliedUiSnapshot(
                { hide_columns: ['a'] },
                { columnVisibility: { a: true } },
                allToggleableSchema,
                new Set(),
            ),
        ).toBeNull()

        // Prototype-pollution keys are ignored without mutating Object.prototype
        const polluted = buildAppliedUiSnapshot(
            {
                show_columns: ['__proto__', 'constructor', 'prototype'],
                hide_columns: ['__proto__', 'constructor', 'prototype'],
                visible_columns: ['__proto__'],
                column_set: '__proto__',
            },
            initialSnapshot,
            schema,
            new Set(),
        )
        expect(polluted).toBeNull()
        expect(({} as Record<string, unknown>)['polluted']).toBeUndefined()
    })

    it('applies and undoes pure UI-only proposals with zero table GET refetches even in replace mode', async () => {
        const transport = createMockTransport()
        const proposal: AiQueryProposalResponse = {
            proposal_id: 'p_pure_ui',
            schema_hash: 'mock-schema-hash',
            patch: {},
            ui_patch: {
                column_set: 'finance',
                hide_columns: ['tax'],
                show_columns: ['notes'],
            },
            validated_state: createColumnVisibilityAiPayload().state,
            applied_chips: [
                { type: 'column_set', key: 'finance', label: 'Column Set', value_label: 'Finance' },
                { type: 'show_column', key: 'notes', label: 'Show', value_label: 'Notes' },
                { type: 'hide_column', key: 'tax', label: 'Hide', value_label: 'Tax' },
            ],
            explanation: 'Switched to Finance columns with Notes shown and Tax hidden.',
            confidence: 0.95,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }

        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: proposal,
        }))

        const payload = createColumnVisibilityAiPayload({
            schema: { ai: { merge_mode: 'replace' } },
            state: { search: 'enterprise', filters: { status: 'unpaid' } },
        })

        const { table } = createScopedTable(payload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        const initialVisibility = { ...table.columnVisibility.value }
        const initialOrder = [...table.columnOrder.value]
        const initialQueryState = JSON.parse(JSON.stringify(table.queryState.value))

        await table.ai.submitAiQuery('switch to finance columns', { mergeMode: 'replace' })
        expect(table.ai.queryStatus.value).toBe('proposal')
        // Must not mutate prior to Apply
        expect(table.columnVisibility.value).toEqual(initialVisibility)
        expect(table.columnOrder.value).toEqual(initialOrder)
        expect(transport.getCalls).toHaveLength(0)

        table.ai.applyAiProposal()
        await flushPromises()

        expect(table.ai.queryStatus.value).toBe('applied')
        expect(table.ai.previousStateSnapshot.value).toBeNull()
        expect(table.ai.previousUiSnapshot.value).toEqual({
            columnVisibility: initialVisibility,
            columnOrder: initialOrder,
        })
        expect(table.columnVisibility.value).toEqual({
            order_number: true,
            customer: false,
            notes: true,
            currency: true,
            total: true,
            tax: false,
        })
        expect(table.columnOrder.value).toEqual([
            'order_number',
            'currency',
            'total',
            'tax',
            'customer',
            'notes',
        ])
        // Zero GET refetches and existing search/filters preserved even in replace mode
        expect(transport.getCalls).toHaveLength(0)
        expect(table.queryState.value).toEqual(initialQueryState)

        // Discarding or cancelling a subsequent query preserves applied status because previousUiSnapshot is non-null
        table.ai.discardAiProposal()
        expect(table.ai.queryStatus.value).toBe('applied')

        const pending = table.ai.submitAiQuery('another prompt')
        expect(table.ai.queryStatus.value).toBe('loading')
        table.ai.cancelAiRequests()
        await pending
        expect(table.ai.queryStatus.value).toBe('applied')

        table.ai.undoLastAiQuery()
        await flushPromises()

        expect(table.ai.queryStatus.value).toBe('idle')
        expect(table.ai.previousUiSnapshot.value).toBeNull()
        expect(table.columnVisibility.value).toEqual(initialVisibility)
        expect(table.columnOrder.value).toEqual(initialOrder)
        expect(transport.getCalls).toHaveLength(0)
    })

    it('applies and undoes combined query + UI proposals atomically and supports chip exclusion', async () => {
        const transport = createMockTransport()
        const proposal: AiQueryProposalResponse = {
            proposal_id: 'p_combined',
            schema_hash: 'mock-schema-hash',
            patch: {
                filters: { status: 'unpaid' },
            },
            ui_patch: {
                show_columns: ['currency'],
                hide_columns: ['notes'],
            },
            validated_state: {
                ...createColumnVisibilityAiPayload().state,
                filters: { status: 'unpaid' },
            },
            applied_chips: [
                { type: 'filter', key: 'status', label: 'Status', value_label: 'Unpaid' },
                { type: 'show_column', key: 'currency', label: 'Show', value_label: 'Currency' },
                { type: 'hide_column', key: 'notes', label: 'Hide', value_label: 'Notes' },
            ],
            explanation: 'Filtered unpaid orders, showed Currency, hid Notes.',
            confidence: 0.92,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }

        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: proposal,
        }))

        const payload = createColumnVisibilityAiPayload()
        const { table } = createScopedTable(payload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        const initialVisibility = { ...table.columnVisibility.value }
        const initialFilters = { ...table.queryState.value.filters }

        await table.ai.submitAiQuery('unpaid orders, show currency, hide notes')
        // Exclude hide_column:notes before Apply
        table.ai.toggleProposalChip('hide_column:notes')
        table.ai.applyAiProposal()
        await flushPromises()

        expect(table.ai.queryStatus.value).toBe('applied')
        expect(table.queryState.value.filters).toEqual({ status: 'unpaid' })
        expect(table.columnVisibility.value['currency']).toBe(true)
        expect(table.columnVisibility.value['notes']).toBe(true)
        expect(transport.getCalls).toHaveLength(1)

        table.ai.undoLastAiQuery()
        await flushPromises()

        expect(table.ai.queryStatus.value).toBe('idle')
        expect(table.queryState.value.filters).toEqual(initialFilters)
        expect(table.columnVisibility.value).toEqual(initialVisibility)
        expect(transport.getCalls).toHaveLength(2)

        // Excluding ALL chips prevents applyAiProposal() from mutating state
        await table.ai.submitAiQuery('unpaid orders, show currency, hide notes')
        table.ai.toggleProposalChip('filter:status')
        table.ai.toggleProposalChip('show_column:currency')
        table.ai.toggleProposalChip('hide_column:notes')
        table.ai.applyAiProposal()
        expect(table.ai.queryStatus.value).toBe('proposal')
        expect(table.columnVisibility.value).toEqual(initialVisibility)

        // Excluding all query chips while keeping a UI chip applies UI without GET refetch
        table.ai.toggleProposalChip('show_column:currency')
        table.ai.applyAiProposal()
        await flushPromises()
        expect(table.ai.queryStatus.value).toBe('applied')
        expect(table.columnVisibility.value['currency']).toBe(true)
        expect(transport.getCalls).toHaveLength(2)
    })

    it('persists UI patches across client (localStorage), server (session/database), and null PreferenceStore drivers on Apply and Undo', async () => {
        const uiProposal: AiQueryProposalResponse = {
            proposal_id: 'p_persist',
            schema_hash: 'mock-schema-hash',
            patch: {},
            ui_patch: {
                column_set: 'compact',
            },
            validated_state: createColumnVisibilityAiPayload().state,
            applied_chips: [
                { type: 'column_set', key: 'compact', label: 'Column Set', value_label: 'Compact' },
            ],
            explanation: 'Switched to Compact columns.',
            confidence: 0.96,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }

        // 1. client driver -> debounced localStorage writes on Apply and Undo
        vi.useFakeTimers()
        const clientTransport = createMockTransport()
        const { client: clientHttp } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: uiProposal,
        }))
        const clientPayload = createColumnVisibilityAiPayload({
            schema: { preference_driver: 'client' },
            dynamic: { client_storage_scope: 'tenant_1:user_1' },
        })

        let mountedTable!: ReturnType<typeof useServerTable>
        const Harness = defineComponent({
            setup() {
                mountedTable = useServerTable(clientPayload, {
                    transport: clientTransport,
                    httpClient: clientHttp,
                    syncUrl: false,
                })
                return () => h('div')
            },
        })
        const clientWrap = mount(Harness)
        await flushPromises()

        const storageKey = 'tabula:tenant_1:user_1:orders:v1'
        await mountedTable.ai.submitAiQuery('compact columns')
        mountedTable.ai.applyAiProposal()
        await nextTick()
        vi.advanceTimersByTime(250)

        const afterApplyRaw = window.localStorage.getItem(storageKey)
        expect(afterApplyRaw).not.toBeNull()
        const afterApply = JSON.parse(afterApplyRaw ?? '{}') as {
            columns?: { visible?: string[]; order?: string[] }
        }
        expect(afterApply.columns?.visible).toEqual(['order_number', 'total'])
        expect(afterApply.columns?.order?.slice(0, 2)).toEqual(['order_number', 'total'])
        expect(clientTransport.setCalls).toHaveLength(0)

        mountedTable.ai.undoLastAiQuery()
        await nextTick()
        vi.advanceTimersByTime(250)

        const afterUndo = JSON.parse(window.localStorage.getItem(storageKey) ?? '{}') as {
            columns?: { visible?: string[]; order?: string[] }
        }
        expect(afterUndo.columns?.visible).toEqual(['order_number', 'customer', 'notes', 'total'])
        expect(afterUndo.columns?.order).toEqual([
            'order_number',
            'customer',
            'notes',
            'currency',
            'total',
            'tax',
        ])
        clientWrap.unmount()
        vi.useRealTimers()

        // 2. session & database server drivers -> POST /set save_preferences on Apply & Undo
        for (const serverDriver of ['session', 'database'] as const) {
            const serverTransport = createMockTransport()
            const { client: serverHttp } = createStubHttpClient(() => ({
                status: 200,
                headers: {},
                data: uiProposal,
            }))
            const serverPayload = createColumnVisibilityAiPayload({
                schema: { preference_driver: serverDriver },
            })
            const serverWrapper = mount(DataTable, {
                props: {
                    initial: serverPayload,
                    transport: serverTransport,
                    options: { syncUrl: false, httpClient: serverHttp },
                },
            })
            await vi.dynamicImportSettled()
            await flushPromises()

            const vmTable = (serverWrapper.vm as unknown as {
                table?: ReturnType<typeof useServerTable>
            }).table
            if (vmTable) {
                await vmTable.ai.submitAiQuery('compact columns')
                vmTable.ai.applyAiProposal()
                await flushPromises()
            } else {
                await serverWrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
                await vi.dynamicImportSettled()
                await flushPromises()
                await serverWrapper.find('[data-tabula-ai-prompt-input]').setValue('compact columns')
                await serverWrapper.find('form').trigger('submit')
                await flushPromises()
                await serverWrapper.find('[data-tabula-ai-apply]').trigger('click')
                await flushPromises()
            }

            expect(serverTransport.setCalls).toHaveLength(1)
            expect(serverTransport.setCalls[0]?.payload).toMatchObject({
                operation: 'save_preferences',
                columns: {
                    visible: ['order_number', 'total'],
                },
            })

            await serverWrapper.find('[data-tabula-ai-undo]').trigger('click')
            await flushPromises()

            expect(serverTransport.setCalls).toHaveLength(2)
            expect(serverTransport.setCalls[1]?.payload).toMatchObject({
                operation: 'save_preferences',
                columns: {
                    visible: ['order_number', 'customer', 'notes', 'total'],
                },
            })
            expect(serverTransport.getCalls).toHaveLength(0)
            serverWrapper.unmount()
        }

        // 3. null driver -> zero localStorage writes and zero POST /set calls
        window.localStorage.clear()
        const setItemSpy = vi.spyOn(Storage.prototype, 'setItem')
        const nullTransport = createMockTransport()
        const { client: nullHttp } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: uiProposal,
        }))
        const nullPayload = createColumnVisibilityAiPayload({
            schema: { preference_driver: 'null' },
        })
        const { table: nullTable } = createScopedTable(nullPayload, {
            transport: nullTransport,
            httpClient: nullHttp,
            syncUrl: false,
        })

        await nullTable.ai.submitAiQuery('compact columns')
        nullTable.ai.applyAiProposal()
        await flushPromises()
        nullTable.ai.undoLastAiQuery()
        await flushPromises()

        expect(nullTransport.setCalls).toHaveLength(0)
        expect(nullTransport.getCalls).toHaveLength(0)
        expect(setItemSpy).not.toHaveBeenCalled()
    })
})

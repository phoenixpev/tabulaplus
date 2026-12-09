import { flushPromises } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, type EffectScope } from 'vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import {
    TableHttpError,
    createColumnSchema,
    createFilterSchema,
    createMockTransport,
    createTablePayload,
} from '../../resources/js/testing'
import type {
    TableHttpClient,
    TableHttpRequest,
    TableHttpResponse,
} from '../../resources/js/types/transport'
import type {
    AiSavedViewProposalResponse,
    SavedViewSchema,
} from '../../resources/js/types/wire'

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

function createAbortablePromise<T>(signal?: AbortSignal): {
    promise: Promise<T>
    resolve: (value: T) => void
    reject: (reason?: unknown) => void
} {
    let resolveFn!: (value: T) => void
    let rejectFn!: (reason?: unknown) => void
    const promise = new Promise<T>((resolve, reject) => {
        resolveFn = resolve
        rejectFn = reject
        if (signal) {
            if (signal.aborted) {
                reject(new DOMException('Aborted', 'AbortError'))
                return
            }
            signal.addEventListener(
                'abort',
                () => reject(new DOMException('Aborted', 'AbortError')),
                { once: true },
            )
        }
    })
    return { promise, resolve: resolveFn, reject: rejectFn }
}

function createSavedViewAiPayload(overrides?: Parameters<typeof createTablePayload>[0]) {
    return createTablePayload({
        ...overrides,
        schema: {
            name: 'orders',
            preference_driver: overrides?.schema?.preference_driver ?? 'database',
            capabilities: {
                saved_views: true,
                shared_views: true,
                ai_query: true,
                ai_saved_views: true,
                ...(overrides?.schema?.capabilities ?? {}),
            },
            ai: {
                query: true,
                summarize: false,
                import_assist: false,
                saved_views: true,
                max_prompt_length: 500,
                merge_mode: 'merge',
                example_prompts: [],
                allow_row_sample: false,
                ...(overrides?.schema?.ai ?? {}),
            },
            tabs: overrides?.schema?.tabs ?? [
                { key: 'all', label: 'All', badge_tone: 'neutral', defaults: null },
                { key: 'open', label: 'Open', badge_tone: 'info', defaults: null },
            ],
            filter_presets: overrides?.schema?.filter_presets ?? [
                { key: 'vip', label: 'VIP Accounts' },
                { key: 'recent', label: 'Recent' },
            ],
            group_by_options: overrides?.schema?.group_by_options ?? [
                { key: 'region', label: 'Region' },
            ],
            ...(overrides?.schema ?? {}),
        },
        columns: overrides?.columns ?? [
            createColumnSchema({ key: 'order_number', label: 'Order #', pinnable: true, sortable: true }),
            createColumnSchema({ key: 'customer_name', label: 'Customer', sortable: true }),
            createColumnSchema({ key: 'email', label: 'Email', sortable: false }),
            createColumnSchema({ key: 'amount', label: 'Amount', sortable: true }),
            createColumnSchema({ key: 'status', label: 'Status', pinnable: true, sortable: true }),
        ],
        filters: overrides?.filters ?? [
            createFilterSchema({
                key: 'status',
                label: 'Status',
                type: 'select',
                options: [
                    { value: 'pending', label: 'Pending' },
                    { value: 'paid', label: 'Paid' },
                ],
            }),
            createFilterSchema({
                key: 'currency',
                label: 'Currency',
                type: 'select',
                options: [
                    { value: 'USD', label: 'USD' },
                    { value: 'EUR', label: 'EUR' },
                ],
            }),
        ],
    })
}

function createProposalResponse(
    overrides: Partial<AiSavedViewProposalResponse> = {},
): AiSavedViewProposalResponse {
    return {
        proposal_id: 'aisv_01TESTPROPOSAL001',
        schema_hash: 'mock-schema-hash',
        operation: 'create',
        target_view_id: null,
        converted_from_update: false,
        blocked_target: null,
        duplicate_source_view_id: null,
        name: 'Q4 High-Value Pending',
        group: 'Finance',
        is_shared: false,
        is_default: false,
        is_pinned: false,
        is_locked: false,
        state_patch: {
            search: 'enterprise',
            filters: { status: 'pending' },
            sort: [{ column: 'amount', direction: 'desc' }],
            tab: 'open',
            filter_presets: ['vip'],
            group_by: 'region',
            mode: 'table',
            per_page: 25,
        },
        ui_patch: {
            columns: {
                visible: ['order_number', 'customer_name', 'amount', 'status'],
                order: ['order_number', 'amount', 'customer_name', 'status', 'email'],
                pinned: { left: ['order_number'], right: ['status'] },
                widths: { amount: 180 },
            },
        },
        proposed_state: {
            filters: { status: 'pending' },
            search: 'enterprise',
            sort: [{ column: 'amount', direction: 'desc' }],
            per_page: 25,
            tab: 'open',
            filter_presets: ['vip'],
            group_by: 'region',
            mode: 'table',
            columns: {
                visible: ['order_number', 'customer_name', 'amount', 'status'],
                order: ['order_number', 'amount', 'customer_name', 'status', 'email'],
                pinned: { left: ['order_number'], right: ['status'] },
                widths: { amount: 180 },
            },
        },
        applied_chips: [
            { type: 'search', key: 'search', label: 'Search', value_label: 'enterprise' },
            { type: 'filter', key: 'status', label: 'Status', value_label: 'Pending' },
            { type: 'sort', key: 'amount', label: 'Sort', value_label: 'Amount desc' },
            { type: 'tab', key: 'open', label: 'Tab', value_label: 'Open' },
            { type: 'preset', key: 'vip', label: 'Preset', value_label: 'VIP Accounts' },
            { type: 'group_by', key: 'region', label: 'Group', value_label: 'Region' },
            { type: 'per_page', key: 'per_page', label: 'Per page', value_label: '25' },
        ],
        column_chips: [
            {
                type: 'columns_visible',
                key: 'columns.visible',
                label: 'Visible columns',
                value_label: 'Order #, Customer, Amount, Status',
            },
            {
                type: 'columns_order',
                key: 'columns.order',
                label: 'Column order',
                value_label: 'Order # → Amount → Customer → Status → Email',
            },
            {
                type: 'columns_pinned',
                key: 'columns.pinned.left',
                label: 'Pinned left',
                value_label: 'Order #',
            },
            {
                type: 'columns_pinned',
                key: 'columns.pinned.right',
                label: 'Pinned right',
                value_label: 'Status',
            },
            {
                type: 'columns_widths',
                key: 'columns.widths',
                label: 'Column widths',
                value_label: '1 column resized',
            },
        ],
        permissions: {
            can_share: true,
            can_lock: true,
        },
        quota: {
            used: 2,
            max: 25,
            remaining: 23,
        },
        explanation: 'Creates Q4 High-Value Pending in Finance.',
        confidence: 0.94,
        ambiguities: [],
        dropped_fields: [],
        warnings: [],
        cached: false,
        ...overrides,
    }
}

describe('useTableAi Saved Views (FEAT-17)', () => {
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
        localStorage.clear()
    })

    afterEach(() => {
        while (activeScopes.length > 0) {
            activeScopes.pop()?.stop()
        }
    })

    it('makes zero HTTP requests on initialization and guards disabled ai_saved_views capability', async () => {
        const transport = createMockTransport()
        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: {},
        }))

        const disabledPayload = createTablePayload()
        const { table: disabledTable } = createScopedTable(disabledPayload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        expect(disabledTable.ai.canSavedViews.value).toBe(false)
        expect(disabledTable.ai.savedViewStatus.value).toBe('idle')
        expect(disabledTable.ai.savedViewProposal.value).toBeNull()
        expect(disabledTable.ai.savedViewDraft.value).toBeNull()
        expect(calls).toHaveLength(0)

        expect(await disabledTable.ai.submitAiSavedView('Save this view')).toBeNull()
        expect(calls).toHaveLength(0)
        expect(transport.setCalls).toHaveLength(0)

        const enabledPayload = createSavedViewAiPayload()
        const { table: enabledTable } = createScopedTable(enabledPayload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        expect(enabledTable.ai.canSavedViews.value).toBe(true)
        expect(calls).toHaveLength(0)
        expect(transport.getCalls).toHaveLength(0)
        expect(transport.setCalls).toHaveLength(0)
    })

    it('transitions idle -> loading -> proposal without mutating queryState or calling POST /set, and sends client_views only for client preference driver', async () => {
        const transport = createMockTransport()
        const deferred = createAbortablePromise<TableHttpResponse<AiSavedViewProposalResponse>>()
        const { client, calls } = createStubHttpClient(() => deferred.promise)

        const payload = createSavedViewAiPayload({
            state: {
                search: 'acme',
                filters: { currency: 'USD' },
                sort: [{ column: 'order_number', direction: 'asc' }],
                per_page: 15,
                tab: 'all',
            },
        })

        const { table } = createScopedTable(payload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        const beforeState = JSON.parse(JSON.stringify(table.queryState.value))
        const promise = table.ai.submitAiSavedView('  Save as Q4 High-Value Pending  ')

        expect(table.ai.savedViewStatus.value).toBe('loading')
        expect(table.queryState.value).toEqual(beforeState)
        expect(transport.setCalls).toHaveLength(0)
        expect(calls).toHaveLength(1)
        expect(calls[0]?.url).toBe('/tabula/test-table/ai/saved-views')
        expect(calls[0]?.method).toBe('POST')
        expect(calls[0]?.body).toMatchObject({
            prompt: 'Save as Q4 High-Value Pending',
            active_view_id: null,
            state: {
                search: 'acme',
                filters: { currency: 'USD' },
            },
            ui_state: {
                columns: {
                    visible: ['order_number', 'customer_name', 'email', 'amount', 'status'],
                },
            },
        })
        expect((calls[0]?.body as Record<string, unknown>)['client_views']).toBeUndefined()

        const proposal = createProposalResponse()
        deferred.resolve({ status: 200, headers: {}, data: proposal })
        await promise

        expect(table.ai.savedViewStatus.value).toBe('proposal')
        expect(table.ai.savedViewProposal.value).toEqual(proposal)
        expect(table.ai.savedViewDraft.value).toEqual({
            name: 'Q4 High-Value Pending',
            group: 'Finance',
            is_default: false,
            is_pinned: false,
            is_shared: false,
            is_locked: false,
            apply_after_save: true,
        })
        expect(table.queryState.value).toEqual(beforeState)
        expect(transport.setCalls).toHaveLength(0)

        // Client preference driver sends non-preset client_views summaries only
        const clientDriverPayload = createSavedViewAiPayload({
            schema: { preference_driver: 'client' },
            dynamic: {
                views: [
                    {
                        id: 'preset:all',
                        name: 'All Preset',
                        group: null,
                        is_preset: true,
                        is_shared: false,
                        is_locked: true,
                        is_pinned: false,
                        is_default: false,
                        can_edit: false,
                        state: {},
                    },
                ],
            },
        })
        const { client: clientDriverHttp, calls: clientCalls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: createProposalResponse(),
        }))
        const { table: clientTable } = createScopedTable(clientDriverPayload, {
            transport,
            httpClient: clientDriverHttp,
            syncUrl: false,
        })
        await clientTable.saveView({ name: 'My Local View', group: 'Ops' })
        await clientTable.ai.submitAiSavedView('Update my local view')
        expect(clientCalls).toHaveLength(1)
        expect((clientCalls[0]?.body as { client_views?: unknown }).client_views).toEqual([
            {
                id: expect.stringMatching(/^client_/),
                name: 'My Local View',
                group: 'Ops',
            },
        ])
    })

    it('updates draft locally, clamps is_locked when is_shared becomes false, and reverts toggled-off chips on confirmAiSavedView', async () => {
        const transport = createMockTransport()
        const savedView: SavedViewSchema = {
            id: 'view_new_1',
            name: 'Q4 Edited Name',
            group: 'Executive',
            is_preset: false,
            is_shared: true,
            is_locked: false,
            is_pinned: false,
            is_default: true,
            can_edit: true,
            state: {
                filters: { currency: 'USD' },
                search: 'acme',
                sort: [{ column: 'order_number', direction: 'asc' }],
                per_page: 25,
                tab: 'open',
                filter_presets: ['vip'],
                group_by: 'region',
                mode: 'table',
                columns: {
                    visible: ['order_number', 'customer_name', 'email', 'amount', 'status'],
                    order: ['order_number', 'amount', 'customer_name', 'status', 'email'],
                    pinned: { left: [], right: ['status'] },
                    widths: { amount: 180 },
                },
            },
        }
        transport.setSetHandler(() => ({ ok: true, view: savedView }))

        const proposal = createProposalResponse()
        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: proposal,
        }))

        const payload = createSavedViewAiPayload({
            state: {
                search: 'acme',
                filters: { currency: 'USD' },
                sort: [{ column: 'order_number', direction: 'asc' }],
                per_page: 15,
                tab: 'all',
            },
        })

        const { table } = createScopedTable(payload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        await table.ai.submitAiSavedView('Create Q4 view')

        // Update draft and test lock clamping when share turns false
        table.ai.updateSavedViewDraft({
            name: 'Q4 Edited Name',
            group: 'Executive',
            is_default: true,
            is_shared: true,
            is_locked: true,
        })
        expect(table.ai.savedViewDraft.value?.is_locked).toBe(true)

        table.ai.updateSavedViewDraft({ is_shared: false })
        expect(table.ai.savedViewDraft.value?.is_shared).toBe(false)
        expect(table.ai.savedViewDraft.value?.is_locked).toBe(false)

        // Toggle off several chips across query and column dimensions
        table.ai.toggleSavedViewProposalChip('search:search')
        table.ai.toggleSavedViewProposalChip('filter:status')
        table.ai.toggleSavedViewProposalChip('sort:amount')
        table.ai.toggleSavedViewProposalChip('columns_visible:columns.visible')
        table.ai.toggleSavedViewProposalChip('columns_pinned:columns.pinned.left')

        // Toggle one back on to verify reversibility
        table.ai.toggleSavedViewProposalChip('tab:open')
        table.ai.toggleSavedViewProposalChip('tab:open')
        expect(table.ai.excludedSavedViewChipKeys.value.has('tab:open')).toBe(false)
        expect(table.ai.excludedSavedViewChipKeys.value.has('filter:status')).toBe(true)

        const result = await table.ai.confirmAiSavedView()
        await flushPromises()

        expect(result).toEqual(savedView)
        expect(table.ai.savedViewStatus.value).toBe('saved')
        expect(table.ai.lastSavedView.value).toEqual(savedView)
        expect(table.ai.savedViewProposal.value).toBeNull()
        expect(table.activeViewId.value).toBe('view_new_1')

        expect(transport.setCalls).toHaveLength(1)
        const setPayload = transport.setCalls[0]?.payload
        expect(setPayload).toMatchObject({
            operation: 'save_view',
            name: 'Q4 Edited Name',
            group: 'Executive',
            is_default: true,
            is_shared: false,
            is_locked: false,
            state: {
                search: 'acme',
                filters: {},
                sort: [{ column: 'order_number', direction: 'asc' }],
                per_page: 25,
                tab: 'open',
                filter_presets: ['vip'],
                group_by: 'region',
                mode: 'table',
                columns: {
                    visible: ['order_number', 'customer_name', 'email', 'amount', 'status'],
                    order: ['order_number', 'amount', 'customer_name', 'status', 'email'],
                    pinned: { left: [], right: ['status'] },
                    widths: { amount: 180 },
                },
            },
        })
        // applyView ran because apply_after_save defaults to true
        expect(table.queryState.value.view).toBe('view_new_1')
        expect(table.queryState.value.tab).toBe('open')
    })

    it('routes update proposals to updateView and converted duplicate-to-personal proposals to saveView using source view base state', async () => {
        const transport = createMockTransport()
        const existingOwnedView: SavedViewSchema = {
            id: 'view_owned_1',
            name: 'My Finance View',
            group: 'Finance',
            is_preset: false,
            is_shared: false,
            is_locked: false,
            is_pinned: false,
            is_default: false,
            can_edit: true,
            state: {
                filters: { status: 'paid' },
                search: 'north',
                sort: [{ column: 'order_number', direction: 'asc' }],
                per_page: 15,
                tab: 'all',
            },
        }
        const lockedView: SavedViewSchema = {
            id: 'view_locked_1',
            name: 'Baseline',
            group: 'Ops',
            is_preset: false,
            is_shared: true,
            is_locked: true,
            is_pinned: false,
            is_default: false,
            can_edit: false,
            state: {
                filters: { status: 'pending' },
                search: 'baseline',
                sort: [{ column: 'amount', direction: 'desc' }],
                per_page: 25,
                tab: 'all',
            },
        }

        const updatedReturn: SavedViewSchema = { ...existingOwnedView, state: { filters: { status: 'paid' } } }
        const copiedReturn: SavedViewSchema = {
            ...lockedView,
            id: 'view_copy_1',
            name: 'Baseline (Copy)',
            is_shared: false,
            is_locked: false,
            can_edit: true,
        }

        transport.setSetHandler(({ payload }) => {
            if (payload.operation === 'update_view') {
                return { ok: true, view: updatedReturn }
            }
            return { ok: true, view: copiedReturn }
        })

        let nextProposal!: AiSavedViewProposalResponse
        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: nextProposal,
        }))

        const payload = createSavedViewAiPayload({
            dynamic: { views: [existingOwnedView, lockedView] },
        })
        const { table } = createScopedTable(payload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        // 1. Update owned view with apply_after_save = false
        nextProposal = createProposalResponse({
            operation: 'update',
            target_view_id: 'view_owned_1',
            name: 'My Finance View Updated',
            group: 'Finance',
            state_patch: { filters: { currency: 'EUR' } },
            ui_patch: {},
            proposed_state: {
                filters: { status: 'paid', currency: 'EUR' },
                search: 'north',
                sort: [{ column: 'order_number', direction: 'asc' }],
                per_page: 15,
                tab: 'all',
            },
            applied_chips: [
                { type: 'filter', key: 'currency', label: 'Currency', value_label: 'EUR' },
            ],
            column_chips: [],
        })

        await table.ai.submitAiSavedView('Update my finance view to add EUR')
        table.ai.updateSavedViewDraft({ apply_after_save: false })
        const resUpdate = await table.ai.confirmAiSavedView()
        expect(resUpdate).toEqual(updatedReturn)
        expect(transport.setCalls[0]?.payload).toMatchObject({
            operation: 'update_view',
            view_id: 'view_owned_1',
            name: 'My Finance View Updated',
        })
        expect(table.queryState.value.view).toBeNull()

        // 2. Converted duplicate-to-personal reverts toggled-off chip to lockedView base state
        nextProposal = createProposalResponse({
            operation: 'create',
            target_view_id: null,
            converted_from_update: true,
            blocked_target: { view_id: 'view_locked_1', name: 'Baseline', reason: 'locked' },
            duplicate_source_view_id: 'view_locked_1',
            name: 'Baseline (Copy)',
            group: 'Ops',
            state_patch: { filters: { currency: 'EUR' } },
            ui_patch: {},
            proposed_state: {
                filters: { status: 'pending', currency: 'EUR' },
                search: 'baseline',
                sort: [{ column: 'amount', direction: 'desc' }],
                per_page: 25,
                tab: 'all',
            },
            applied_chips: [
                { type: 'filter', key: 'currency', label: 'Currency', value_label: 'EUR' },
            ],
            column_chips: [],
            permissions: { can_share: false, can_lock: false },
        })

        await table.ai.submitAiSavedView('Add EUR to Baseline')
        table.ai.toggleSavedViewProposalChip('filter:currency')
        const resCopy = await table.ai.confirmAiSavedView()
        expect(resCopy).toEqual(copiedReturn)
        expect(transport.setCalls[1]?.payload).toMatchObject({
            operation: 'save_view',
            name: 'Baseline (Copy)',
            state: {
                filters: { status: 'pending' },
                search: 'baseline',
            },
        })
        expect((transport.setCalls[1]?.payload as { is_shared?: boolean }).is_shared).toBeUndefined()
    })

    it('validates non-empty name and preserves proposal/draft when saveView fails so user can edit and retry', async () => {
        const transport = createMockTransport()
        let failSave = true
        const savedView: SavedViewSchema = {
            id: 'view_retry_ok',
            name: 'Recovered Name',
            group: null,
            is_preset: false,
            is_shared: false,
            is_locked: false,
            is_pinned: false,
            is_default: false,
            can_edit: true,
            state: {},
        }
        transport.setSetHandler(() => {
            if (failSave) {
                throw new TableHttpError({
                    message: 'View name is already taken.',
                    status: 422,
                    code: 'validation_failed',
                })
            }
            return { ok: true, view: savedView }
        })

        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: createProposalResponse(),
        }))
        const payload = createSavedViewAiPayload()
        const { table } = createScopedTable(payload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        await table.ai.submitAiSavedView('Create view')

        // Blank name fails client-side validation without calling POST /set
        table.ai.updateSavedViewDraft({ name: '   ' })
        expect(await table.ai.confirmAiSavedView()).toBeNull()
        expect(table.ai.savedViewError.value).toBeTruthy()
        expect(table.ai.savedViewProposal.value).not.toBeNull()
        expect(transport.setCalls).toHaveLength(0)

        // POST /set failure preserves proposal & draft for retry
        table.ai.updateSavedViewDraft({ name: 'Duplicate Name' })
        expect(await table.ai.confirmAiSavedView()).toBeNull()
        expect(table.ai.savedViewError.value).toBe('View name is already taken.')
        expect(table.ai.savedViewStatus.value).toBe('proposal')
        expect(table.ai.savedViewProposal.value).not.toBeNull()
        expect(table.ai.savedViewDraft.value?.name).toBe('Duplicate Name')

        // Retry with fixed name succeeds
        failSave = false
        table.ai.updateSavedViewDraft({ name: 'Recovered Name' })
        const res = await table.ai.confirmAiSavedView()
        expect(res).toEqual(savedView)
        expect(table.ai.savedViewStatus.value).toBe('saved')
        expect(table.ai.savedViewError.value).toBeNull()
    })

    it('handles 422 quota/empty, 429, 502, 503 errors and aborts stale requests on re-submit, discard, cancel, and scope dispose', async () => {
        const transport = createMockTransport()
        let nextError: TableHttpError | null = null
        const signals: AbortSignal[] = []
        const deferreds: Array<ReturnType<typeof createAbortablePromise<TableHttpResponse>>> = []

        const { client } = createStubHttpClient((req) => {
            if (nextError) {
                return Promise.reject(nextError)
            }
            if (req.signal) {
                signals.push(req.signal)
            }
            const d = createAbortablePromise<TableHttpResponse>(req.signal)
            deferreds.push(d)
            return d.promise
        })

        const payload = createSavedViewAiPayload()
        const { scope, table } = createScopedTable(payload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        nextError = new TableHttpError({
            message: 'Unprocessable Entity',
            status: 422,
            code: 'ai_view_quota_exceeded',
            data: { code: 'ai_view_quota_exceeded', quota: { used: 25, max: 25 } },
        })
        await table.ai.submitAiSavedView('Create 26th view')
        expect(table.ai.savedViewStatus.value).toBe('error')
        expect(table.ai.savedViewError.value).toBe(
            'Saved view limit reached (25 / 25). Delete or update an existing view to continue.',
        )

        nextError = new TableHttpError({
            message: '',
            status: 422,
            code: 'ai_proposal_empty',
        })
        await table.ai.submitAiSavedView('Unknown column view')
        expect(table.ai.savedViewError.value).toBe(
            'No valid filters or sorting options matched your request.',
        )

        nextError = new TableHttpError({
            message: 'Too Many Requests',
            status: 429,
            code: 'ai_rate_limited',
        })
        await table.ai.submitAiSavedView('Test 429')
        expect(table.ai.savedViewError.value).toBe(
            'Too many AI requests. Please wait a moment and try again.',
        )

        nextError = new TableHttpError({
            message: 'HTTP 502',
            status: 502,
            code: 'ai_driver_error',
            detail: 'Upstream failure',
        })
        await table.ai.submitAiSavedView('Test 502')
        expect(table.ai.savedViewError.value).toBe(
            'AI assistant encountered an upstream error. Please try again.',
        )
        expect(table.ai.savedViewErrorDetail.value).toBe('Upstream failure')

        nextError = new TableHttpError({
            message: 'HTTP 503',
            status: 503,
            code: 'ai_driver_unavailable',
        })
        await table.ai.submitAiSavedView('Test 503')
        expect(table.ai.savedViewError.value).toBe(
            'AI assistant is currently unavailable for this table.',
        )

        // Abort on re-submit, discard, cancelAiRequests, and scope dispose
        nextError = null
        const p1 = table.ai.submitAiSavedView('first')
        const p2 = table.ai.submitAiSavedView('second')
        expect(signals[0]?.aborted).toBe(true)
        expect(signals[1]?.aborted).toBe(false)
        await p1

        table.ai.discardAiSavedViewProposal()
        expect(signals[1]?.aborted).toBe(true)
        expect(table.ai.savedViewStatus.value).toBe('idle')
        await p2

        const p3 = table.ai.submitAiSavedView('third')
        table.ai.cancelAiRequests()
        expect(signals[2]?.aborted).toBe(true)
        expect(table.ai.savedViewStatus.value).toBe('idle')
        await p3

        const p4 = table.ai.submitAiSavedView('fourth')
        scope.stop()
        expect(signals[3]?.aborted).toBe(true)
        await p4
    })
})

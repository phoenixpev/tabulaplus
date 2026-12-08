import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, expectTypeOf, it, vi } from 'vitest'
import { defineComponent, effectScope, type EffectScope } from 'vue'
import type {
    TablePrefillDraftEdit as MainPrefillDraftEdit,
    TablePrefillPayload as MainPrefillPayload,
} from '@tabula'
import type {
    TablePrefillDraftEdit as HeadlessPrefillDraftEdit,
    TablePrefillPayload as HeadlessPrefillPayload,
} from '@tabula/headless'
import DataTable from '../../resources/js/components/DataTable.vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import {
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import { createFetchTransport } from '../../resources/js/transports/fetchTransport'
import { createInertiaTransport } from '../../resources/js/transports/inertiaTransport'
import { createTanStackQueryTransport } from '../../resources/js/transports/tanstackQueryTransport'
import type {
    TablePrefillDraftEdit,
    TablePrefillPayload,
} from '../../resources/js/types/index'
import type { ActionSchema } from '../../resources/js/types/schema'
import type {
    TableHttpClient,
    TableHttpRequest,
    TableHttpResponse,
} from '../../resources/js/types/transport'
import type {
    BatchComponentInteractionResponse,
    TableDynamicPayload,
    TableInitialPayload,
    TableRefreshPayload,
} from '../../resources/js/types/wire'

const { mockRouter, inertiaBeforeListeners } = vi.hoisted(() => ({
    mockRouter: {
        get: vi.fn(),
        reload: vi.fn(),
        prefetch: vi.fn(),
        visit: vi.fn(),
        on: vi.fn(),
    },
    inertiaBeforeListeners: new Set<() => boolean | void>(),
}))

vi.mock('virtual:tabula-env', () => ({
    hasTanStackQuery: false,
    createTanStackQueryTransport: undefined,
}))

vi.mock('@inertiajs/vue3', async () => {
    const vue = await import('vue')
    mockRouter.on.mockImplementation((eventName: string, callback: () => boolean | void) => {
        if (eventName === 'before') {
            inertiaBeforeListeners.add(callback)
        }
        return () => {
            inertiaBeforeListeners.delete(callback)
        }
    })
    return {
        router: mockRouter,
        Link: vue.defineComponent({
            name: 'InertiaLinkStub',
            props: { href: { type: String, required: true } },
            setup(props, { attrs, slots }) {
                return () => vue.h('a', { ...attrs, href: props.href }, slots['default']?.())
            },
        }),
    }
})

function makeBulkAction(key: string, label: string): ActionSchema {
    return {
        key,
        label,
        icon: null,
        type: 'function',
        variant: 'secondary',
        confirm: null,
        fields: [],
        route: null,
        frontend: null,
        modal: null,
    }
}

describe('Pre-filled tables (dynamic.prefill & Vue option overrides)', () => {
    const activeScopes: EffectScope[] = []

    function createScopedTable<TCells extends Record<string, unknown> = Record<string, unknown>>(
        ...args: Parameters<typeof useServerTable<TCells>>
    ): {
        scope: EffectScope
        table: ReturnType<typeof useServerTable<TCells>>
    } {
        const scope = effectScope()
        activeScopes.push(scope)
        let instance: ReturnType<typeof useServerTable<TCells>> | undefined
        scope.run(() => {
            instance = useServerTable<TCells>(...args)
        })
        if (!instance) {
            throw new Error('Failed to create scoped table.')
        }
        return { scope, table: instance }
    }

    beforeEach(() => {
        window.history.replaceState(null, '', '/')
        window.localStorage.clear()
        inertiaBeforeListeners.clear()
        mockRouter.get.mockReset()
        mockRouter.reload.mockReset()
        mockRouter.prefetch.mockReset()
        mockRouter.visit.mockReset()
        mockRouter.on.mockClear()
    })

    afterEach(() => {
        while (activeScopes.length > 0) {
            activeScopes.pop()?.stop()
        }
        vi.useRealTimers()
        vi.restoreAllMocks()
        window.history.replaceState(null, '', '/')
        window.localStorage.clear()
    })

    it('exports TablePrefillPayload and TablePrefillDraftEdit and preserves dynamic.prefill in createTablePayload', () => {
        expectTypeOf<MainPrefillPayload>().toEqualTypeOf<TablePrefillPayload>()
        expectTypeOf<HeadlessPrefillPayload>().toEqualTypeOf<TablePrefillPayload>()
        expectTypeOf<MainPrefillDraftEdit>().toEqualTypeOf<TablePrefillDraftEdit>()
        expectTypeOf<HeadlessPrefillDraftEdit>().toEqualTypeOf<TablePrefillDraftEdit>()
        expectTypeOf<TableDynamicPayload['prefill']>().toEqualTypeOf<
            TablePrefillPayload | null | undefined
        >()

        const prefill: TablePrefillPayload = {
            selected_keys: ['r1', 'r2'],
            selection_cohort: { currency: 'USD' },
            quick_create: { name: 'Prefilled Row' },
            draft_edits: [
                {
                    row_key: 'r1',
                    column: 'name',
                    interaction: 'update',
                    value: 'Updated Name',
                },
            ],
            rows_prefilled: true,
        }

        const payload = createTablePayload({
            dynamic: { prefill },
        })
        expect(payload.dynamic.prefill).toEqual(prefill)

        const nullPrefillPayload = createTablePayload({
            dynamic: { prefill: null },
        })
        expect(nullPrefillPayload.dynamic.prefill).toBeNull()
    })

    it('hydrates pre-filled state and rows with 0 GETs, protects initial.state from UrlStateCoordinator & client preferences, and updates isPrefilledRows reactively', async () => {
        // Seed stale URL query params AND cached localStorage per_page that differ from prefill
        window.history.replaceState(null, '', '/orders?page=9&search=stale&filters[status]=closed')
        window.localStorage.setItem(
            'tabula:orders_prefill:orders_prefill:v1',
            JSON.stringify({
                density: 'compact',
                per_page: 50,
                columns: {
                    visible: ['id', 'name'],
                    order: ['id', 'name'],
                    pinned: { left: [], right: [] },
                },
            }),
        )

        const transport = createMockTransport()
        const initial = createTablePayload({
            schema: {
                name: 'orders_prefill',
                preference_driver: 'client',
                default_per_page: 15,
                per_page_options: [10, 15, 25, 50],
            },
            rows: [
                createTableRow({ _key: 'p1', cells: { id: 101, name: 'Prefilled Order A' } }),
                createTableRow({ _key: 'p2', cells: { id: 102, name: 'Prefilled Order B' } }),
            ],
            meta: {
                mode: 'offset',
                current_page: 2,
                per_page: 10,
                total: 25,
                last_page: 3,
                from: 11,
                to: 12,
                has_more: true,
                has_previous: true,
            },
            state: {
                page: 2,
                per_page: 10,
                search: 'acme',
                sort: [{ column: 'name', direction: 'desc' }],
                filters: {
                    range: { to: '2026-02-01', from: '2026-01-01' },
                    status: 'paid',
                },
            },
            dynamic: {
                client_storage_scope: 'orders_prefill',
                prefill: { rows_prefilled: true },
            },
        })

        // Mount with syncUrl: true (default) and verify 0 GET calls + untouched initial.state + untouched URL
        let capturedReturn: ReturnType<typeof useServerTable> | undefined
        const Host = defineComponent({
            props: {
                initial: {
                    type: Object as () => TableInitialPayload,
                    required: true,
                },
            },
            setup(props) {
                capturedReturn = useServerTable(() => props.initial, {
                    transport,
                    syncUrl: true,
                })
                return () => null
            },
        })

        const hostWrapper = mount(Host, {
            props: { initial },
        })
        await flushPromises()

        expect(transport.getCalls).toHaveLength(0)
        expect(capturedReturn?.isPrefilledRows.value).toBe(true)
        expect(capturedReturn?.rows.value.map((r) => r._key)).toEqual(['p1', 'p2'])
        expect(capturedReturn?.queryState.value.page).toBe(2)
        expect(capturedReturn?.queryState.value.per_page).toBe(10)
        expect(capturedReturn?.queryState.value.search).toBe('acme')
        expect(capturedReturn?.queryState.value.filters).toEqual({
            range: { to: '2026-02-01', from: '2026-01-01' },
            status: 'paid',
        })
        expect(window.location.search).toBe('?page=9&search=stale&filters[status]=closed')

        // Reactive initial update with differing key order must NOT trigger a GET
        await hostWrapper.setProps({
            initial: {
                ...initial,
                state: {
                    ...initial.state,
                    filters: {
                        status: 'paid',
                        range: { from: '2026-01-01', to: '2026-02-01' },
                    },
                },
                dynamic: {
                    ...initial.dynamic,
                    prefill: { rows_prefilled: false },
                },
            },
        })
        await flushPromises()
        expect(transport.getCalls).toHaveLength(0)
        expect(capturedReturn?.isPrefilledRows.value).toBe(false)

        // Reactive initial update back to rows_prefilled: true, then user pagination clears it on server GET response
        await hostWrapper.setProps({
            initial: {
                ...initial,
                dynamic: {
                    ...initial.dynamic,
                    prefill: { rows_prefilled: true },
                },
            },
        })
        expect(capturedReturn?.isPrefilledRows.value).toBe(true)

        transport.enqueueGetResponse({
            ...initial,
            schema: null,
            dynamic: {
                ...initial.dynamic,
                prefill: null,
            },
            data: [createTableRow({ _key: 'p3', cells: { id: 103, name: 'Server Page 3' } })],
            state: { ...initial.state, page: 3 },
        })
        capturedReturn?.setPage(3)
        await flushPromises()
        expect(transport.getCalls).toHaveLength(1)
        expect(capturedReturn?.isPrefilledRows.value).toBe(false)
        expect(capturedReturn?.rows.value[0]?._key).toBe('p3')
        hostWrapper.unmount()

        // Also verify DataTable renders pre-filled rows on mount with 0 mock transport GETs
        const dtTransport = createMockTransport()
        const dtWrapper = mount(DataTable, {
            props: { initial, transport: dtTransport },
        })
        await flushPromises()
        expect(dtTransport.getCalls).toHaveLength(0)
        expect(dtWrapper.find('[data-tabula-row="p1"]').exists()).toBe(true)
        expect(dtWrapper.text()).toContain('Prefilled Order A')
        dtWrapper.unmount()
    })

    it('emits 0 GET requests on mount across FetchTransport, TanStackQueryTransport (staleTime: 0), and InertiaTransport', async () => {
        const prefilledPayload = createTablePayload({
            schema: {
                name: 'multi_transport',
                inertia_prop: 'ordersTable',
                url_param_prefix: 'orders',
            },
            rows: [
                createTableRow({ _key: 'm1', cells: { id: 1, name: 'Preloaded Row' } }),
            ],
            state: {
                page: 2,
                per_page: 25,
                search: 'preloaded',
                filters: {
                    range: { to: '2026-03-01', from: '2026-02-01' },
                    status: 'open',
                },
            },
            dynamic: {
                prefill: { rows_prefilled: true },
            },
            endpoints: {
                page: '/orders',
                get: '/tabula/orders/data',
            },
        })

        // 1) FetchTransport (including key-order differences on reactive initial updates)
        const fetchRequests: TableHttpRequest[] = []
        const fetchHttpClient: TableHttpClient = {
            async request<TResponse = unknown>(
                input: TableHttpRequest,
            ): Promise<TableHttpResponse<TResponse>> {
                fetchRequests.push(input)
                const refreshData: TableRefreshPayload = {
                    ...prefilledPayload,
                    schema: null,
                    dynamic: { ...prefilledPayload.dynamic, prefill: null },
                    data: [createTableRow({ _key: 'm2', cells: { id: 2, name: 'Fetched Row' } })],
                    state: { ...prefilledPayload.state, page: 3 },
                }
                return {
                    status: 200,
                    headers: {},
                    data: refreshData as TResponse,
                }
            },
        }
        const fetchTransport = createFetchTransport({ httpClient: fetchHttpClient })
        const fetchWrapper = mount(DataTable, {
            props: {
                initial: prefilledPayload,
                transport: fetchTransport,
                options: { syncUrl: false, httpClient: fetchHttpClient },
            },
        })
        await flushPromises()
        expect(fetchRequests).toHaveLength(0)
        expect(fetchWrapper.text()).toContain('Preloaded Row')

        // Update initial prop with reordered filter keys -> still 0 GETs
        await fetchWrapper.setProps({
            initial: {
                ...prefilledPayload,
                state: {
                    ...prefilledPayload.state,
                    filters: {
                        status: 'open',
                        range: { from: '2026-02-01', to: '2026-03-01' },
                    },
                },
            },
        })
        await flushPromises()
        expect(fetchRequests).toHaveLength(0)
        fetchWrapper.unmount()

        // 2) TanStackQueryTransport with staleTime: 0
        const tqRequests: TableHttpRequest[] = []
        const tqHttpClient: TableHttpClient = {
            async request<TResponse = unknown>(
                input: TableHttpRequest,
            ): Promise<TableHttpResponse<TResponse>> {
                tqRequests.push(input)
                const refreshData: TableRefreshPayload = {
                    ...prefilledPayload,
                    schema: null,
                    dynamic: { ...prefilledPayload.dynamic, prefill: null },
                    data: [createTableRow({ _key: 'tq2', cells: { id: 2, name: 'Refetched TQ' } })],
                }
                return {
                    status: 200,
                    headers: {},
                    data: refreshData as TResponse,
                }
            },
        }
        const queryClient = new QueryClient({
            defaultOptions: { queries: { retry: false } },
        })
        const tqTransport = createTanStackQueryTransport({
            httpClient: tqHttpClient,
            staleTime: 0,
        })

        let tqTable: ReturnType<typeof useServerTable> | undefined
        const TqHost = defineComponent({
            setup() {
                tqTable = useServerTable(
                    {
                        ...prefilledPayload,
                        schema: { ...prefilledPayload.schema, transport: 'tanstack-query' },
                    },
                    {
                        transport: tqTransport,
                        httpClient: tqHttpClient,
                        staleTime: 0,
                        syncUrl: false,
                    },
                )
                return () => null
            },
        })
        const tqWrapper = mount(TqHost, {
            global: {
                plugins: [[VueQueryPlugin, { queryClient }]],
            },
        })
        await flushPromises()
        expect(tqRequests).toHaveLength(0)
        expect(tqTable?.isPrefilledRows.value).toBe(true)
        expect(tqTable?.rows.value[0]?.cells['name']).toBe('Preloaded Row')

        // Explicit refresh still works and clears isPrefilledRows
        await tqTable?.retry()
        await flushPromises()
        expect(tqRequests).toHaveLength(1)
        expect(tqTable?.isPrefilledRows.value).toBe(false)
        expect(tqTable?.rows.value[0]?.cells['name']).toBe('Refetched TQ')
        tqWrapper.unmount()
        queryClient.clear()

        // 3) InertiaTransport
        const inertiaTransport = createInertiaTransport()
        const inertiaPayload: TableInitialPayload = {
            ...prefilledPayload,
            schema: { ...prefilledPayload.schema, transport: 'inertia' },
        }
        const inertiaWrapper = mount(DataTable, {
            props: {
                initial: inertiaPayload,
                transport: inertiaTransport,
                options: { syncUrl: false },
            },
        })
        await flushPromises()
        expect(mockRouter.get).not.toHaveBeenCalled()
        expect(inertiaWrapper.text()).toContain('Preloaded Row')

        // Reactive initial prop update with different key order -> still 0 router.get calls
        await inertiaWrapper.setProps({
            initial: {
                ...inertiaPayload,
                state: {
                    ...inertiaPayload.state,
                    filters: {
                        status: 'open',
                        range: { from: '2026-02-01', to: '2026-03-01' },
                    },
                },
            },
        })
        await flushPromises()
        expect(mockRouter.get).not.toHaveBeenCalled()
        inertiaWrapper.unmount()
    })

    it('seeds selected_keys once on setup, respects _selectable and cohort locking, supports off-page keys, renders TableBulkBar on first paint, and honors initialSelectedKeys override', async () => {
        const transport = createMockTransport()
        const baseInvoices = createTablePayload({
            schema: {
                name: 'invoices_prefill',
                default_per_page: 4,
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
                    makeBulkAction('approve_batch', 'Approve Batch'),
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
                    _selection_cohort: { currency: 'USD', tenant: 'acme' },
                    _bulk_actions: ['approve_batch'],
                }),
                createTableRow({
                    _key: 'inv_2',
                    cells: { number: 'INV-2', total_cents: 2000 },
                    _selectable: true,
                    _selection_cohort: { currency: 'EUR', tenant: 'acme' },
                    _bulk_actions: ['approve_batch'],
                }),
                createTableRow({
                    _key: 'inv_3',
                    cells: { number: 'INV-3', total_cents: 500 },
                    _selectable: false,
                    _unselectable_reason: 'Locked by audit.',
                    _selection_cohort: { currency: 'USD', tenant: 'acme' },
                }),
                createTableRow({
                    _key: 'inv_4',
                    cells: { number: 'INV-4', total_cents: 2500 },
                    _selectable: true,
                    _selection_cohort: { currency: 'USD', tenant: 'acme' },
                    _bulk_actions: ['approve_batch'],
                }),
            ],
            summaries: {
                total_cents: [{ key: 'sum', label: 'Sum Total', value: 6000, scope: 'filtered' }],
            },
            meta: {
                mode: 'offset',
                current_page: 1,
                per_page: 4,
                total: 8,
                last_page: 2,
                has_more: true,
            },
            dynamic: {
                prefill: {
                    // inv_3 is unselectable; inv_1 locks USD; inv_2 is EUR (incompatible); inv_4 matches USD
                    selected_keys: ['inv_3', 'inv_1', 'inv_1', '', 'inv_2', 'inv_4'],
                },
            },
        })

        // First paint check: TableBulkBar renders immediately without waiting for async work
        const wrapper = mount(DataTable, {
            props: { initial: baseInvoices, transport, options: { syncUrl: false } },
        })

        const bulkBar = wrapper.find('[data-tabula-bulk-bar]')
        expect(bulkBar.exists()).toBe(true)
        expect(bulkBar.text()).toContain('2 selected')
        expect(bulkBar.text()).toContain('3,500')
        const approveBtn = bulkBar.find('[data-tabula-action="approve_batch"]')
        expect(approveBtn.exists()).toBe(true)
        expect((approveBtn.element as HTMLButtonElement).disabled).toBe(false)
        // Single-page pre-selection computes totals client-side with 0 server summary calls
        expect(transport.setCalls).toHaveLength(0)

        // Incompatible EUR row (inv_2) and _selectable: false row (inv_3) are disabled
        expect(
            (wrapper.find('[data-tabula-row="inv_2"] [data-tabula-select-cell] input').element as HTMLInputElement)
                .disabled,
        ).toBe(true)
        expect(
            (wrapper.find('[data-tabula-row="inv_3"] [data-tabula-select-cell] input').element as HTMLInputElement)
                .disabled,
        ).toBe(true)
        expect(
            (wrapper.find('[data-tabula-row="inv_1"] [data-tabula-select-cell] input').element as HTMLInputElement)
                .checked,
        ).toBe(true)
        expect(
            (wrapper.find('[data-tabula-row="inv_4"] [data-tabula-select-cell] input').element as HTMLInputElement)
                .checked,
        ).toBe(true)

        // Subsequent user interaction & pagination must NOT be clobbered by initial prefill
        await wrapper.find('[data-tabula-row="inv_4"] [data-tabula-select-cell] input').setValue(false)
        await flushPromises()
        expect(bulkBar.text()).toContain('1 selected')
        expect(bulkBar.text()).toContain('1,000')

        if (baseInvoices.meta.mode !== 'offset') {
            throw new Error('Expected offset pagination meta.')
        }

        transport.enqueueGetResponse({
            ...baseInvoices,
            schema: null,
            data: [
                createTableRow({
                    _key: 'inv_5',
                    cells: { number: 'INV-5', total_cents: 400 },
                    _selectable: true,
                    _selection_cohort: { currency: 'USD', tenant: 'acme' },
                }),
            ],
            state: { ...baseInvoices.state, page: 2 },
            meta: { ...baseInvoices.meta, current_page: 2, has_more: false, has_previous: true },
        })
        transport.enqueueSetResponse({
            ok: true,
            count: 1,
            summaries: {
                total_cents: [{ key: 'sum', label: 'Sum Total', value: 1000, scope: 'filtered' }],
            },
        })
        await wrapper.find('[data-tabula-pagination]').findAll('button')[2]!.trigger('click')
        await flushPromises()
        expect(bulkBar.text()).toContain('1 selected')
        wrapper.unmount()

        // Explicit dynamic.prefill.selection_cohort + off-page key triggers immediate selection_summary
        const offPageTransport = createMockTransport()
        offPageTransport.enqueueSetResponse({
            ok: true,
            count: 2,
            summaries: {
                total_cents: [{ key: 'sum', label: 'Sum Total', value: 9900, scope: 'filtered' }],
            },
        })
        const cohortPayload: TableInitialPayload = {
            ...baseInvoices,
            dynamic: {
                ...baseInvoices.dynamic,
                prefill: {
                    // inv_1 is USD (excluded by EUR cohort), inv_2 is EUR (kept), inv_99 is off-page (kept)
                    selected_keys: ['inv_1', 'inv_2', 'inv_99'],
                    selection_cohort: { currency: 'EUR', extra_ignored: 'x' },
                },
            },
        }
        const { table: cohortTable } = createScopedTable(cohortPayload, {
            transport: offPageTransport,
            syncUrl: false,
        })
        expect(cohortTable.selectedKeys.value).toEqual(['inv_2', 'inv_99'])
        expect(cohortTable.activeSelectionCohort.value).toEqual({ currency: 'EUR' })
        await flushPromises()
        expect(offPageTransport.setCalls).toHaveLength(1)
        expect(offPageTransport.setCalls[0]?.payload).toMatchObject({
            operation: 'selection_summary',
            keys: ['inv_2', 'inv_99'],
            cohort: { currency: 'EUR' },
        })
        expect(cohortTable.selectedTotals.value['total_cents']?.[0]?.value).toBe(9900)

        // Vue option initialSelectedKeys overrides dynamic.prefill.selected_keys and ignores dynamic.prefill.selection_cohort
        const { table: overrideTable } = createScopedTable(cohortPayload, {
            transport: createMockTransport(),
            syncUrl: false,
            initialSelectedKeys: ['inv_1', 'inv_2'],
        })
        expect(overrideTable.selectedKeys.value).toEqual(['inv_1'])
        expect(overrideTable.activeSelectionCohort.value).toEqual({ currency: 'USD' })

        // Empty array override clears pre-filled keys
        const { table: emptyOverrideTable } = createScopedTable(cohortPayload, {
            transport: createMockTransport(),
            syncUrl: false,
            initialSelectedKeys: [],
        })
        expect(emptyOverrideTable.selectedKeys.value).toEqual([])
        expect(emptyOverrideTable.activeSelectionCohort.value).toBeNull()
    })

    it('pre-populates quick_create over field defaults, filters unknown keys, submits create_row, supports resetQuickCreate({ restorePrefill }), and honors initialQuickCreateValues override', async () => {
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                name: 'contacts_prefill',
                quick_create: {
                    position: 'top',
                    trigger_label: 'Add Contact',
                    fields: [
                        { name: 'name', label: 'Name', type: 'text', default: 'Default Name' },
                        { name: 'role', label: 'Role', type: 'select', default: 'member', options: [
                            { value: 'member', label: 'Member' },
                            { value: 'admin', label: 'Admin' },
                        ] },
                        { name: 'qty', label: 'Seats', type: 'number', default: 1 },
                        { name: 'active', label: 'Active', type: 'checkbox', default: false },
                    ],
                },
            },
            columns: [
                createColumnSchema({ key: 'name', label: 'Name' }),
                createColumnSchema({ key: 'role', label: 'Role' }),
            ],
            rows: [],
            dynamic: {
                prefill: {
                    quick_create: {
                        name: 'Acme Corp',
                        role: 'admin',
                        active: true,
                        unknown_extra_key: 'should_be_ignored',
                    },
                },
            },
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        const qcForm = wrapper.find('[data-tabula-quick-create]')
        expect(qcForm.exists()).toBe(true)
        const nameInput = qcForm.find('#tabula-qc-contacts_prefill-name')
        const roleSelect = qcForm.find('#tabula-qc-contacts_prefill-role')
        const qtyInput = qcForm.find('#tabula-qc-contacts_prefill-qty')
        const activeCheckbox = qcForm.find('#tabula-qc-contacts_prefill-active')

        expect((nameInput.element as HTMLInputElement).value).toBe('Acme Corp')
        expect((roleSelect.element as HTMLSelectElement).value).toBe('admin')
        expect((qtyInput.element as HTMLInputElement).value).toBe('1')
        expect((activeCheckbox.element as HTMLInputElement).checked).toBe(true)

        // Submit immediately without typing
        transport.enqueueSetResponse({
            ok: true,
            status: 'success',
            message: 'Created',
            refresh: 'row',
            row: createTableRow({
                _key: 'c1',
                cells: { name: 'Acme Corp', role: 'admin' },
            }),
            meta: {},
        })
        await qcForm.trigger('submit')
        await flushPromises()

        expect(transport.setCalls).toHaveLength(1)
        expect(transport.setCalls[0]?.payload).toEqual({
            operation: 'create_row',
            values: {
                name: 'Acme Corp',
                role: 'admin',
                qty: 1,
                active: true,
            },
        })
        expect(
            'unknown_extra_key' in (transport.setCalls[0]?.payload as { values: Record<string, unknown> }).values,
        ).toBe(false)

        // Submission resets cleanly back to schema defaults
        expect((nameInput.element as HTMLInputElement).value).toBe('Default Name')
        expect((roleSelect.element as HTMLSelectElement).value).toBe('member')
        expect((qtyInput.element as HTMLInputElement).value).toBe('1')
        expect((activeCheckbox.element as HTMLInputElement).checked).toBe(false)
        wrapper.unmount()

        // Test resetQuickCreate() vs resetQuickCreate({ restorePrefill: true }) and initialQuickCreateValues override
        const { table: qcTable } = createScopedTable(payload, {
            transport: createMockTransport(),
            syncUrl: false,
            initialQuickCreateValues: {
                name: 'Vue Override Name',
                qty: 5,
                extra_ignored: 'nope',
            },
        })

        expect(qcTable.quickCreateValues.value).toEqual({
            name: 'Vue Override Name',
            role: 'member',
            qty: 5,
            active: false,
        })

        qcTable.resetQuickCreate()
        expect(qcTable.quickCreateValues.value).toEqual({
            name: 'Default Name',
            role: 'member',
            qty: 1,
            active: false,
        })

        qcTable.resetQuickCreate({ restorePrefill: true })
        expect(qcTable.quickCreateValues.value).toEqual({
            name: 'Vue Override Name',
            role: 'member',
            qty: 5,
            active: false,
        })
    })

    it('auto-activates batch edit mode from draft_edits, renders dirty cells and TableBatchEditBar on first paint, commits with _version, discards cleanly, and respects initialDraftEdits override', async () => {
        const transport = createMockTransport()
        const confirmMock = vi.fn().mockReturnValue(false)
        Object.defineProperty(window, 'confirm', {
            configurable: true,
            value: confirmMock,
        })

        const payload = createTablePayload({
            schema: {
                name: 'batch_prefill',
                capabilities: { batch_cell_editing: true },
            },
            columns: [
                createColumnSchema({
                    key: 'customer',
                    label: 'Customer',
                    component: {
                        name: 'tabula:editable-text',
                        props: { nullable: true },
                        interactions: [{ name: 'update' }],
                    },
                }),
                createColumnSchema({
                    key: 'status',
                    label: 'Status',
                    component: {
                        name: 'tabula:select',
                        props: {
                            options: [
                                { value: 'pending', label: 'Pending' },
                                { value: 'approved', label: 'Approved' },
                            ],
                        },
                        interactions: [{ name: 'update' }],
                    },
                }),
            ],
            rows: [
                createTableRow({
                    _key: 'b1',
                    _version: 'v7',
                    cells: { customer: 'Acme', status: 'pending' },
                    _interactions: { customer: ['update'], status: ['update'] },
                }),
                createTableRow({
                    _key: 'b2',
                    _version: 'v3',
                    cells: { customer: 'Beta', status: 'pending' },
                    _interactions: { customer: ['update'], status: ['update'] },
                }),
            ],
            dynamic: {
                prefill: {
                    draft_edits: [
                        {
                            row_key: 'b1',
                            column: 'customer',
                            interaction: 'update',
                            value: 'Acme Drafted',
                        },
                        {
                            row_key: 'b2',
                            column: 'status',
                            interaction: 'update',
                            value: 'approved',
                        },
                        // Unknown column & empty row_key must be filtered out cleanly
                        {
                            row_key: 'b1',
                            column: 'non_existent_col',
                            interaction: 'update',
                            value: 'ignore',
                        },
                        {
                            row_key: '',
                            column: 'customer',
                            interaction: 'update',
                            value: 'ignore',
                        },
                    ],
                },
            },
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
            attachTo: document.body,
        })

        // Navigation guards & staged draft state attach synchronously on setup with 0 GETs
        expect(transport.getCalls).toHaveLength(0)
        expect(inertiaBeforeListeners.size).toBe(1)

        await vi.dynamicImportSettled()
        await flushPromises()

        // First paint assertions after async bar/cell chunks resolve — NO user click or GET fetch
        const batchBar = wrapper.find('[data-tabula-batch-bar]')
        expect(batchBar.exists()).toBe(true)
        expect(batchBar.text()).toContain('2 unsaved changes')
        expect(
            wrapper.find('[data-tabula-row="b1"] [data-tabula-cell-dirty="true"]').exists(),
        ).toBe(true)
        expect(wrapper.find('[data-tabula-row="b1"]').text()).toContain('Acme Drafted')
        expect(
            wrapper.find('[data-tabula-row="b2"] [data-tabula-cell-dirty="true"]').exists(),
        ).toBe(true)
        expect(
            (wrapper.find('[data-tabula-row="b2"] select').element as HTMLSelectElement).value,
        ).toBe('approved')

        // Navigation guards attached synchronously on setup
        expect(inertiaBeforeListeners.size).toBe(1)
        const hook = Array.from(inertiaBeforeListeners)[0]
        expect(hook?.()).toBe(false)
        expect(confirmMock).toHaveBeenCalledTimes(1)

        const unloadEvent = new Event('beforeunload', { cancelable: true })
        window.dispatchEvent(unloadEvent)
        expect(unloadEvent.defaultPrevented).toBe(true)

        // One-click "Save changes" commits batch_component_interaction with row _version
        const batchResponse: BatchComponentInteractionResponse = {
            ok: true,
            count: 2,
            updated_rows: [
                createTableRow({
                    _key: 'b1',
                    _version: 'v8',
                    cells: { customer: 'Acme Drafted', status: 'pending' },
                    _interactions: { customer: ['update'], status: ['update'] },
                }),
                createTableRow({
                    _key: 'b2',
                    _version: 'v4',
                    cells: { customer: 'Beta', status: 'approved' },
                    _interactions: { customer: ['update'], status: ['update'] },
                }),
            ],
        }
        transport.enqueueSetResponse(batchResponse)

        await wrapper.find('[data-tabula-batch-save]').trigger('click')
        await flushPromises()

        expect(transport.setCalls).toHaveLength(1)
        expect(transport.setCalls[0]?.payload).toEqual({
            operation: 'batch_component_interaction',
            changes: [
                {
                    row_key: 'b1',
                    column: 'customer',
                    interaction: 'update',
                    payload: { value: 'Acme Drafted' },
                    version: 'v7',
                },
                {
                    row_key: 'b2',
                    column: 'status',
                    interaction: 'update',
                    payload: { value: 'approved' },
                    version: 'v3',
                },
            ],
        })
        expect(wrapper.find('[data-tabula-batch-count]').text()).toBe('Batch edit')
        expect(wrapper.find('[data-tabula-batch-save]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-batch-done]').exists()).toBe(true)
        expect(inertiaBeforeListeners.size).toBe(0)
        wrapper.unmount()

        // Test Discard flow + off-page nullable null draft + capabilities guard + initialDraftEdits override
        const discardWrapper = mount(DataTable, {
            props: { initial: payload, transport: createMockTransport(), options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(discardWrapper.find('[data-tabula-batch-count]').text()).toContain('2 unsaved changes')
        await discardWrapper.find('[data-tabula-batch-discard]').trigger('click')
        await flushPromises()
        expect(discardWrapper.find('[data-tabula-row="b1"]').text()).toContain('Acme')
        expect(discardWrapper.find('[data-tabula-row="b1"] [data-tabula-cell-dirty="true"]').exists()).toBe(
            false,
        )
        expect(inertiaBeforeListeners.size).toBe(0)
        discardWrapper.unmount()

        // Disabled capability must NOT activate batch edit mode
        const disabledCapPayload: TableInitialPayload = {
            ...payload,
            schema: {
                ...payload.schema,
                capabilities: { ...payload.schema.capabilities, batch_cell_editing: false },
            },
        }
        const { table: disabledTable } = createScopedTable(disabledCapPayload, {
            transport: createMockTransport(),
            syncUrl: false,
        })
        expect(disabledTable.isBatchEditMode.value).toBe(false)
        expect(disabledTable.hasUnsavedChanges.value).toBe(false)

        // Vue option initialDraftEdits overrides dynamic.prefill.draft_edits and preserves off-page null draft
        const { table: overrideDraftTable } = createScopedTable(payload, {
            transport: createMockTransport(),
            syncUrl: false,
            initialDraftEdits: [
                {
                    row_key: 'b_off_page',
                    column: 'customer',
                    interaction: 'update',
                    value: null,
                },
            ],
        })
        expect(overrideDraftTable.isBatchEditMode.value).toBe(true)
        expect(overrideDraftTable.hasUnsavedChanges.value).toBe(true)
        expect(overrideDraftTable.dirtyCells.value.size).toBe(1)
        const offPageEntry = overrideDraftTable.dirtyCells.value.get('b_off_page:customer')
        expect(offPageEntry).toEqual({
            rowKey: 'b_off_page',
            column: 'customer',
            interaction: 'update',
            value: null,
            originalValue: undefined,
            payload: { value: null },
            version: null,
        })

        // Empty array initialDraftEdits overrides dynamic.prefill.draft_edits cleanly
        const { table: emptyOverrideDraftTable } = createScopedTable(payload, {
            transport: createMockTransport(),
            syncUrl: false,
            initialDraftEdits: [],
        })
        expect(emptyOverrideDraftTable.isBatchEditMode.value).toBe(false)
        expect(emptyOverrideDraftTable.hasUnsavedChanges.value).toBe(false)
        expect(emptyOverrideDraftTable.dirtyCells.value.size).toBe(0)
    })
})

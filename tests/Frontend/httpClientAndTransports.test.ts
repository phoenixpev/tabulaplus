import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { computed, defineComponent, effectScope, nextTick, ref } from 'vue'
import { createTablePayload, createTableRow } from '../../resources/js/testing'
import { createFetchTransport } from '../../resources/js/transports/fetchTransport'
import { createDefaultHttpClient } from '../../resources/js/transports/httpClient'
import { createInertiaTransport } from '../../resources/js/transports/inertiaTransport'
import {
    buildTanStackQueryKey,
    createTanStackQueryTransport,
} from '../../resources/js/transports/tanstackQueryTransport'
import {
    buildActionModalUrl,
    buildFlatQueryParams,
    buildTableGetUrl,
    TableHttpError,
} from '../../resources/js/transports/types'
import type { QueryBuilderRuleGroup, TableQueryState } from '../../resources/js/types/state'
import type { TableHttpClient, TableHttpRequest, TableHttpResponse } from '../../resources/js/types/transport'
import type { ActionDownloadResponse, TableInitialPayload, TableRefreshPayload } from '../../resources/js/types/wire'

const { mockRouter } = vi.hoisted(() => ({
    mockRouter: {
        get: vi.fn(),
        reload: vi.fn(),
        prefetch: vi.fn(),
    },
}))

vi.mock('@inertiajs/vue3', () => ({
    router: mockRouter,
}))

vi.mock('virtual:tabula-env', () => ({
    hasTanStackQuery: false,
    createTanStackQueryTransport: undefined,
}))

describe('httpClientAndTransports', () => {
    beforeEach(() => {
        document.cookie = 'XSRF-TOKEN=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/'
        window.history.replaceState(null, '', '/')
        document.body.innerHTML = ''
    })

    afterEach(() => {
        vi.unstubAllGlobals()
    })

    describe('createDefaultHttpClient', () => {
        it('attaches Tabula, XSRF, freshness, idempotency, and Precognition headers', async () => {
            document.cookie = 'XSRF-TOKEN=csrf%2Btoken%3D123'
            const fetchSpy = vi.fn<typeof fetch>().mockResolvedValue(
                new Response(JSON.stringify({ ok: true }), {
                    status: 200,
                    headers: { 'Content-Type': 'application/json' },
                }),
            )
            vi.stubGlobal('fetch', fetchSpy)

            const client = createDefaultHttpClient()
            const res = await client.request<{ ok: boolean }>({
                url: '/tabula/orders/set',
                method: 'POST',
                body: { operation: 'reset_state' },
                idempotencyKey: 'idem-uuid-1',
                forceWriteConnection: true,
                precognition: { validateOnly: ['email', 'name'] },
            })

            expect(res.status).toBe(200)
            expect(res.data).toEqual({ ok: true })
            expect(fetchSpy).toHaveBeenCalledTimes(1)

            const init = fetchSpy.mock.calls[0]?.[1]
            const headers = init?.headers as Record<string, string> | undefined
            expect(init?.credentials).toBe('same-origin')
            expect(headers?.['Accept']).toBe('application/json')
            expect(headers?.['X-Requested-With']).toBe('XMLHttpRequest')
            expect(headers?.['X-Tabula-Contract']).toBe('1')
            expect(headers?.['X-XSRF-TOKEN']).toBe('csrf+token=123')
            expect(headers?.['X-Tabula-Fresh']).toBe('1')
            expect(headers?.['Idempotency-Key']).toBe('idem-uuid-1')
            expect(headers?.['Precognition']).toBe('true')
            expect(headers?.['Precognition-Validate-Only']).toBe('email,name')
            expect(headers?.['Content-Type']).toBe('application/json')
        })

        it('parses 409 contract_mismatch and 422 validation errors into TableHttpError', async () => {
            const fetchSpy = vi
                .fn<typeof fetch>()
                .mockResolvedValueOnce(
                    new Response(
                        JSON.stringify({
                            code: 'contract_mismatch',
                        }),
                        {
                            status: 409,
                            headers: { 'Content-Type': 'application/json' },
                        },
                    ),
                )
                .mockResolvedValueOnce(
                    new Response(
                        JSON.stringify({
                            message: 'Validation failed',
                            errors: { amount: ['Must be positive'] },
                        }),
                        {
                            status: 422,
                            headers: { 'Content-Type': 'application/json' },
                        },
                    ),
                )
            vi.stubGlobal('fetch', fetchSpy)

            const client = createDefaultHttpClient()

            let mismatchErr: unknown
            try {
                await client.request({ url: '/tabula/orders/data', method: 'GET' })
            } catch (err) {
                mismatchErr = err
            }
            expect(mismatchErr).toBeInstanceOf(TableHttpError)
            const typedMismatch = mismatchErr as TableHttpError
            expect(typedMismatch.status).toBe(409)
            expect(typedMismatch.isContractMismatch).toBe(true)
            expect(typedMismatch.message).toContain('contract version mismatch')

            let validationErr: unknown
            try {
                await client.request({ url: '/tabula/orders/set', method: 'POST', body: {} })
            } catch (err) {
                validationErr = err
            }
            expect(validationErr).toBeInstanceOf(TableHttpError)
            const typedValidation = validationErr as TableHttpError
            expect(typedValidation.status).toBe(422)
            expect(typedValidation.message).toBe('Validation failed')
            expect(typedValidation.errors).toEqual({ amount: ['Must be positive'] })
        })

        it('handles 204 empty responses cleanly', async () => {
            vi.stubGlobal(
                'fetch',
                vi.fn<typeof fetch>().mockResolvedValue(new Response(null, { status: 204 })),
            )

            const client = createDefaultHttpClient()
            const res = await client.request({
                url: '/tabula/orders/set',
                method: 'POST',
                precognition: { validateOnly: ['name'] },
            })

            expect(res.status).toBe(204)
            expect(res.data).toBeUndefined()
        })

        it('sends X-XSRF-TOKEN only to same-origin URLs and suppresses it on cross-origin URLs', async () => {
            document.cookie = 'XSRF-TOKEN=secret-csrf-token'
            const fetchSpy = vi.fn<typeof fetch>().mockImplementation(async () =>
                new Response(JSON.stringify({ ok: true }), {
                    status: 200,
                    headers: { 'Content-Type': 'application/json' },
                }),
            )
            vi.stubGlobal('fetch', fetchSpy)

            const client = createDefaultHttpClient()

            const sameOriginUrls = [
                '/tabula/orders/set',
                'orders/set',
                `${window.location.origin}/tabula/orders/set`,
            ]

            for (const url of sameOriginUrls) {
                await client.request({ url, method: 'POST', body: {} })
                const lastInit = fetchSpy.mock.calls[fetchSpy.mock.calls.length - 1]?.[1]
                const headers = lastInit?.headers as Record<string, string> | undefined
                expect(headers?.['X-XSRF-TOKEN']).toBe('secret-csrf-token')
            }

            const altPort = window.location.port === '8080' ? '8081' : '8080'
            const altScheme = window.location.protocol === 'https:' ? 'http:' : 'https:'
            const crossOriginUrls = [
                'https://evil.example/tabula/orders/set',
                `${window.location.protocol}//${window.location.hostname}:${altPort}/tabula/orders/set`,
                `${altScheme}//${window.location.host}/tabula/orders/set`,
                '//evil.example/tabula/orders/set',
                '/\\evil.example/tabula/orders/set',
            ]

            for (const url of crossOriginUrls) {
                await client.request({ url, method: 'POST', body: {} })
                const lastInit = fetchSpy.mock.calls[fetchSpy.mock.calls.length - 1]?.[1]
                const headers = lastInit?.headers as Record<string, string> | undefined
                expect(headers?.['X-XSRF-TOKEN']).toBeUndefined()
            }
        })
    })

    describe('createFetchTransport', () => {
        it('avoids duplicate initial fetch, aborts superseded requests, and sends If-None-Match-Schema', async () => {
            const initial = createTablePayload({
                schema_hash: 'hash-v1',
                endpoints: { get: '/api/orders/data' },
            })
            const signals: AbortSignal[] = []
            const requests: TableHttpRequest[] = []
            const pendingResolvers: Array<(value: TableHttpResponse<unknown>) => void> = []

            const httpClient: TableHttpClient = {
                request<TResponse = unknown>(
                    input: TableHttpRequest,
                ): Promise<TableHttpResponse<TResponse>> {
                    requests.push(input)
                    if (input.signal) {
                        signals.push(input.signal)
                    }
                    return new Promise((resolve) => {
                        pendingResolvers.push(
                            resolve as (value: TableHttpResponse<unknown>) => void,
                        )
                    })
                },
            }

            const queryState = ref({ ...initial.state })
            const schemaHash = ref(initial.schema_hash)
            const transport = createFetchTransport({ httpClient })

            let connection: ReturnType<typeof transport.connect> | undefined
            const Host = defineComponent({
                setup() {
                    connection = transport.connect({
                        initial,
                        queryState,
                        schema: computed(() => initial.schema),
                        endpoints: computed(() => initial.endpoints),
                        schemaHash,
                        httpClient,
                    })
                    return () => null
                },
            })

            const wrapper = mount(Host)
            expect(requests).toHaveLength(0)

            queryState.value = { ...queryState.value, page: 2 }
            await nextTick()
            expect(requests).toHaveLength(1)
            expect(requests[0]?.headers?.['If-None-Match-Schema']).toBe('hash-v1')
            expect(signals[0]?.aborted).toBe(false)

            queryState.value = { ...queryState.value, page: 3 }
            await nextTick()
            expect(requests).toHaveLength(2)
            expect(signals[0]?.aborted).toBe(true)
            expect(signals[1]?.aborted).toBe(false)

            const page3Refresh: TableRefreshPayload = {
                ...initial,
                schema: null,
                schema_hash: 'hash-v2',
                data: [createTableRow({ _key: '30', cells: { id: 30, name: 'Page 3 Row' } })],
                state: { ...queryState.value },
            }
            pendingResolvers[1]?.({
                status: 200,
                headers: {},
                data: page3Refresh,
            })
            await flushPromises()

            expect(connection?.rows.value[0]?.cells['name']).toBe('Page 3 Row')
            expect(schemaHash.value).toBe('hash-v2')

            void transport.refresh({ forceWriteConnection: true })
            expect(requests).toHaveLength(3)
            expect(requests[2]?.forceWriteConnection).toBe(true)
            pendingResolvers[2]?.({
                status: 200,
                headers: {},
                data: page3Refresh,
            })
            await flushPromises()

            wrapper.unmount()
        })
    })

    describe('createTanStackQueryTransport', () => {
        it('seeds initial cache, builds collision-free query keys, and prefetches pages', async () => {
            const initial = createTablePayload({
                schema: { url_param_prefix: 'orders', transport: 'tanstack-query' },
                endpoints: { get: '/api/shared/data' },
            })
            const requests: TableHttpRequest[] = []

            const httpClient: TableHttpClient = {
                async request<TResponse = unknown>(
                    input: TableHttpRequest,
                ): Promise<TableHttpResponse<TResponse>> {
                    requests.push(input)
                    const nextPage = input.url.includes('page=3') ? 3 : 2
                    const refreshPayload: TableRefreshPayload = {
                        ...initial,
                        schema: null,
                        data: [
                            createTableRow({
                                _key: String(nextPage),
                                cells: { id: nextPage, name: `Row P${nextPage}` },
                            }),
                        ],
                        state: { ...initial.state, page: nextPage },
                    }
                    const responseData: unknown = refreshPayload
                    return {
                        status: 200,
                        headers: {},
                        data: responseData as TResponse,
                    }
                },
            }

            const keyOrders = buildTanStackQueryKey('/api/shared/data', 'orders', initial.state)
            const keyInvoices = buildTanStackQueryKey('/api/shared/data', 'invoices', initial.state)
            expect(keyOrders[0]).toBe('/api/shared/data')
            expect(keyOrders[1]).toBe('orders')
            expect(keyInvoices[1]).toBe('invoices')
            expect(keyOrders).not.toEqual(keyInvoices)

            const queryClient = new QueryClient({
                defaultOptions: {
                    queries: { retry: false },
                },
            })

            const queryState = ref({ ...initial.state })
            const schemaHash = ref(initial.schema_hash)
            const transport = createTanStackQueryTransport({ httpClient, staleTime: 60_000 })

            let connection: ReturnType<typeof transport.connect> | undefined
            const Host = defineComponent({
                setup() {
                    connection = transport.connect({
                        initial,
                        queryState,
                        schema: computed(() => initial.schema),
                        endpoints: computed(() => initial.endpoints),
                        schemaHash,
                        httpClient,
                        staleTime: 60_000,
                    })
                    return () => null
                },
            })

            const wrapper = mount(Host, {
                global: {
                    plugins: [[VueQueryPlugin, { queryClient }]],
                },
            })

            await flushPromises()
            expect(requests).toHaveLength(0)
            expect(queryClient.getQueryData(keyOrders)).toEqual(initial)

            const page3State = { ...initial.state, page: 3 }
            connection?.prefetchPage?.(page3State)
            await flushPromises()
            expect(requests).toHaveLength(1)
            expect(requests[0]?.url).toContain('page=3')
            const cachedPage3 = queryClient.getQueryData<TableRefreshPayload>(
                buildTanStackQueryKey('/api/shared/data', 'orders', page3State),
            )
            expect(cachedPage3?.data[0]?.cells['name']).toBe('Row P3')

            await connection?.refresh({ forceWriteConnection: true })
            await flushPromises()
            expect(requests.some((req) => req.forceWriteConnection === true)).toBe(true)

            wrapper.unmount()
            queryClient.clear()
        })
    })

    describe('createInertiaTransport', () => {
        it('dispatches partial router.get reloads, reload, and prefetch with inertia_prop', async () => {
            const initial = createTablePayload({
                schema: {
                    transport: 'inertia',
                    inertia_prop: 'ordersTable',
                    url_param_prefix: 'orders',
                },
                endpoints: { page: '/orders' },
            })

            const queryState = ref({ ...initial.state })
            const schemaHash = ref(initial.schema_hash)
            const transport = createInertiaTransport()
            const httpClient = createDefaultHttpClient()

            let connection: ReturnType<typeof transport.connect> | undefined
            const Host = defineComponent({
                setup() {
                    connection = transport.connect({
                        initial,
                        queryState,
                        schema: computed(() => initial.schema),
                        endpoints: computed(() => initial.endpoints),
                        schemaHash,
                        httpClient,
                    })
                    return () => null
                },
            })

            const wrapper = mount(Host)
            expect(mockRouter.get).not.toHaveBeenCalled()

            queryState.value = { ...queryState.value, page: 2, search: 'widget' }
            await nextTick()

            expect(mockRouter.get).toHaveBeenCalledWith(
                '/orders',
                { orders: { page: 2, search: 'widget' } },
                expect.objectContaining({
                    only: ['ordersTable'],
                    preserveState: true,
                    preserveScroll: true,
                    replace: true,
                }),
            )

            void connection?.refresh({ forceWriteConnection: true })
            expect(mockRouter.reload).toHaveBeenCalledWith(
                expect.objectContaining({
                    only: ['ordersTable'],
                    headers: { 'X-Tabula-Fresh': '1' },
                }),
            )

            connection?.prefetchPage?.({ ...initial.state, page: 3 })
            expect(mockRouter.prefetch).toHaveBeenCalledWith(
                '/orders',
                expect.objectContaining({
                    method: 'get',
                    data: { orders: { page: 3 } },
                    only: ['ordersTable'],
                    preserveState: true,
                    preserveScroll: true,
                }),
            )

            wrapper.unmount()
        })

        it('ignores key ordering differences in initial and queryState comparisons', async () => {
            const base = createTablePayload({
                schema: {
                    transport: 'inertia',
                    inertia_prop: 'ordersTable',
                    url_param_prefix: 'orders',
                },
                endpoints: { page: '/orders' },
            })

            const initial = ref<TableInitialPayload>({
                ...base,
                state: {
                    timezone: base.state.timezone,
                    now: base.state.now,
                    mode: base.state.mode,
                    view: base.state.view,
                    group_by: base.state.group_by,
                    filter_presets: [...base.state.filter_presets],
                    tab: base.state.tab,
                    filters: {
                        created_at: { to: '2026-01-31', from: '2026-01-01' },
                        status: 'paid',
                    },
                    search: 'acme',
                    sort: [{ direction: 'desc', column: 'created_at' }],
                    per_page: 25,
                    cursor: null,
                    page: 1,
                },
            })

            const queryState = ref<TableQueryState>({
                page: 1,
                cursor: null,
                per_page: 25,
                sort: [{ column: 'created_at', direction: 'desc' }],
                search: 'acme',
                filters: {
                    status: 'paid',
                    created_at: { from: '2026-01-01', to: '2026-01-31' },
                },
                tab: base.state.tab,
                filter_presets: [...base.state.filter_presets],
                group_by: base.state.group_by,
                view: base.state.view,
                mode: base.state.mode,
                now: base.state.now,
                timezone: base.state.timezone,
            })

            const schemaHash = ref(initial.value.schema_hash)
            const transport = createInertiaTransport()
            const httpClient = createDefaultHttpClient()

            const Host = defineComponent({
                setup() {
                    transport.connect({
                        initial,
                        queryState,
                        schema: computed(() => initial.value.schema),
                        endpoints: computed(() => initial.value.endpoints),
                        schemaHash,
                        httpClient,
                    })
                    return () => null
                },
            })

            const wrapper = mount(Host)

            queryState.value = {
                search: 'acme',
                page: 1,
                sort: [{ direction: 'desc', column: 'created_at' }],
                filters: {
                    created_at: { from: '2026-01-01', to: '2026-01-31' },
                    status: 'paid',
                },
                per_page: 25,
                cursor: null,
                tab: base.state.tab,
                filter_presets: [...base.state.filter_presets],
                group_by: base.state.group_by,
                view: base.state.view,
                mode: base.state.mode,
                now: base.state.now,
                timezone: base.state.timezone,
            }
            await nextTick()
            expect(mockRouter.get).not.toHaveBeenCalled()

            initial.value = {
                ...initial.value,
                state: {
                    timezone: base.state.timezone,
                    now: base.state.now,
                    mode: base.state.mode,
                    view: base.state.view,
                    group_by: base.state.group_by,
                    filter_presets: [...base.state.filter_presets],
                    tab: base.state.tab,
                    filters: {
                        created_at: { to: '2026-02-28', from: '2026-02-01' },
                        status: 'open',
                    },
                    search: 'acme',
                    sort: [{ direction: 'asc', column: 'id' }],
                    per_page: 25,
                    cursor: null,
                    page: 2,
                },
            }
            queryState.value = {
                page: 2,
                cursor: null,
                per_page: 25,
                sort: [{ column: 'id', direction: 'asc' }],
                search: 'acme',
                filters: {
                    status: 'open',
                    created_at: { from: '2026-02-01', to: '2026-02-28' },
                },
                tab: base.state.tab,
                filter_presets: [...base.state.filter_presets],
                group_by: base.state.group_by,
                view: base.state.view,
                mode: base.state.mode,
                now: base.state.now,
                timezone: base.state.timezone,
            }
            await nextTick()
            expect(mockRouter.get).not.toHaveBeenCalled()

            queryState.value = { ...queryState.value, page: 3 }
            await nextTick()
            expect(mockRouter.get).toHaveBeenCalledTimes(1)

            wrapper.unmount()
        })
    })

    describe('resolveTransport', () => {
        it('resolves explicit transport precedence and falls back cleanly when TanStack Query is absent', async () => {
            const payload = createTablePayload({
                schema: { transport: 'tanstack-query' },
            })
            const warnSpy = vi.spyOn(console, 'warn').mockImplementation(() => {})

            vi.resetModules()
            vi.doMock('virtual:tabula-env', () => ({
                hasTanStackQuery: false,
                createTanStackQueryTransport: undefined,
            }))
            const { resolveTransport: resolveWithoutQuery } = await import(
                '../../resources/js/transports/resolveTransport'
            )

            const fetchFallback = resolveWithoutQuery({
                schema: payload.schema,
                hasPageEndpoint: false,
            })
            expect(fetchFallback.mode).toBe('fetch')
            expect(warnSpy).toHaveBeenCalledTimes(1)

            window.history.replaceState({ page: { component: 'Orders' } }, '', '/orders')
            const inertiaFallback = resolveWithoutQuery({
                schema: payload.schema,
                hasPageEndpoint: true,
            })
            expect(inertiaFallback.mode).toBe('inertia')

            const customTransport = createFetchTransport()
            expect(
                resolveWithoutQuery({
                    optionTransport: customTransport,
                    pluginTransport: 'inertia',
                    schema: payload.schema,
                }),
            ).toBe(customTransport)

            expect(
                resolveWithoutQuery({
                    optionTransport: 'fetch',
                    pluginTransport: 'inertia',
                    schema: payload.schema,
                }).mode,
            ).toBe('fetch')

            expect(
                resolveWithoutQuery({
                    pluginTransport: 'inertia',
                    schema: payload.schema,
                }).mode,
            ).toBe('inertia')

            vi.resetModules()
            vi.doMock('virtual:tabula-env', () => ({
                hasTanStackQuery: true,
                createTanStackQueryTransport,
            }))
            const { resolveTransport: resolveWithQuery } = await import(
                '../../resources/js/transports/resolveTransport'
            )
            expect(resolveWithQuery({ schema: payload.schema }).mode).toBe('tanstack-query')
        })
    })

    describe('M2 download auto-detection, modal URL helper & insertRow', () => {
        it('returns ActionDownloadResponse for attachment streams and supports buildActionModalUrl & insertRow', async () => {
            const fetchSpy = vi
                .fn<typeof fetch>()
                .mockResolvedValueOnce(
                    new Response('id,name\n1,Alice\n', {
                        status: 200,
                        headers: {
                            'Content-Type': 'text/csv',
                            'Content-Disposition': 'attachment; filename="orders-export.csv"',
                        },
                    }),
                )
                .mockResolvedValueOnce(
                    new Response(
                        JSON.stringify({ ok: true, status: 'success', message: 'Saved' }),
                        {
                            status: 200,
                            headers: { 'Content-Type': 'application/json' },
                        },
                    ),
                )
            vi.stubGlobal('fetch', fetchSpy)

            const client = createDefaultHttpClient()
            const dlRes = await client.request<ActionDownloadResponse>({
                url: '/tabula/orders/action',
                method: 'POST',
                body: { scope: 'table', action: 'export_csv', input: {} },
                responseType: 'auto',
            })
            expect(dlRes.data.mode).toBe('download')
            expect(dlRes.data.filename).toBe('orders-export.csv')
            expect(dlRes.data.blob).toBeInstanceOf(Blob)

            const jsonRes = await client.request<{ ok: boolean; status: string }>({
                url: '/tabula/orders/action',
                method: 'POST',
                body: { scope: 'table', action: 'sync', input: {} },
                responseType: 'auto',
            })
            expect(jsonRes.data).toEqual({ ok: true, status: 'success', message: 'Saved' })

            expect(
                buildActionModalUrl('/tabula/orders/action/{action}/modal', 'edit_row', 'r_1'),
            ).toBe('/tabula/orders/action/edit_row/modal?row_key=r_1')
            expect(
                buildActionModalUrl('/tabula/orders/action/%7Baction%7D/modal', 'edit_row'),
            ).toBe('/tabula/orders/action/edit_row/modal')

            const transport = createFetchTransport({ httpClient: client })
            const initial = createTablePayload({
                rows: [createTableRow({ _key: 'r1', cells: { id: 1 } })],
                meta: { mode: 'offset', current_page: 1, per_page: 15, total: 1, last_page: 1 },
            })
            const queryState = ref<TableQueryState>({ ...initial.state })
            const schemaHash = ref(initial.schema_hash)
            const scope = effectScope()
            let conn!: ReturnType<typeof transport.connect>
            scope.run(() => {
                conn = transport.connect({
                    initial,
                    queryState,
                    schema: computed(() => initial.schema),
                    endpoints: computed(() => initial.endpoints),
                    schemaHash,
                    httpClient: client,
                })
            })

            conn.insertRow?.(createTableRow({ _key: 'r_top', cells: { id: 2 } }), 'top')
            expect(conn.rows.value.map((r) => r._key)).toEqual(['r_top', 'r1'])
            expect(conn.meta.value.total).toBe(2)

            conn.insertRow?.(createTableRow({ _key: 'r_top', cells: { id: 20 } }), 'bottom')
            expect(conn.rows.value.map((r) => r._key)).toEqual(['r_top', 'r1'])
            expect(conn.rows.value[0]?.cells['id']).toBe(20)

            conn.insertRow?.(createTableRow({ _key: 'r_end', cells: { id: 30 } }), 'bottom')
            expect(conn.rows.value.map((r) => r._key)).toEqual(['r_top', 'r1', 'r_end'])
            expect(conn.meta.value.total).toBe(3)
            scope.stop()
        })
    })

    describe('QueryBuilderFilter flat query param serialization', () => {
        it('serializes nested QueryBuilderRuleGroup with indexed keys, preserves primitive arrays, and omits empty groups', () => {
            const nestedQueryBuilder: QueryBuilderRuleGroup = {
                combinator: 'and',
                rules: [
                    { field: 'status', operator: 'equals', value: 'pending' },
                    {
                        combinator: 'or',
                        rules: [
                            { field: 'tags', operator: 'in', value: ['vip', 'urgent'] },
                            { field: 'amount', operator: 'between', value: [100, 500] },
                            { field: 'discount', operator: 'between', value: [0, 50] },
                            { field: 'active', operator: 'equals', value: false },
                        ],
                    },
                ],
            }

            const basePayload = createTablePayload({
                state: {
                    filters: {
                        rules: nestedQueryBuilder,
                    },
                },
            })

            const params = buildFlatQueryParams(basePayload.state)
            const serialized = params.toString()

            expect(serialized).not.toContain('object%20Object')
            expect(decodeURIComponent(serialized)).not.toContain('[object Object]')
            expect(params.get('filters[rules][combinator]')).toBe('and')
            expect(params.get('filters[rules][rules][0][field]')).toBe('status')
            expect(params.get('filters[rules][rules][0][operator]')).toBe('equals')
            expect(params.get('filters[rules][rules][0][value]')).toBe('pending')
            expect(params.get('filters[rules][rules][1][combinator]')).toBe('or')
            expect(params.get('filters[rules][rules][1][rules][0][field]')).toBe('tags')
            expect(params.getAll('filters[rules][rules][1][rules][0][value][]')).toEqual([
                'vip',
                'urgent',
            ])
            expect(params.getAll('filters[rules][rules][1][rules][1][value][]')).toEqual([
                '100',
                '500',
            ])
            expect(params.getAll('filters[rules][rules][1][rules][2][value][]')).toEqual([
                '0',
                '50',
            ])
            expect(params.get('filters[rules][rules][1][rules][3][value]')).toBe('0')

            const getUrl = buildTableGetUrl('/api/orders/data', basePayload.state)
            expect(getUrl).toContain('/api/orders/data?')
            expect(decodeURIComponent(getUrl)).not.toContain('[object Object]')

            const emptyGroupPayload = createTablePayload({
                state: {
                    filters: {
                        empty_root: { combinator: 'and', rules: [] },
                        empty_nested: {
                            combinator: 'and',
                            rules: [{ combinator: 'or', rules: [] }],
                        },
                        partial: {
                            combinator: 'and',
                            rules: [
                                { combinator: 'or', rules: [] },
                                { field: 'status', operator: 'equals', value: 'paid' },
                            ],
                        },
                    },
                },
            })

            const emptyParams = buildFlatQueryParams(emptyGroupPayload.state)
            const keys = Array.from(emptyParams.keys())
            expect(keys.some((k) => k.startsWith('filters[empty_root]'))).toBe(false)
            expect(keys.some((k) => k.startsWith('filters[empty_nested]'))).toBe(false)
            expect(emptyParams.get('filters[partial][combinator]')).toBe('and')
            expect(emptyParams.get('filters[partial][rules][0][field]')).toBe('status')
            expect(emptyParams.get('filters[partial][rules][0][value]')).toBe('paid')
            expect(emptyParams.get('filters[partial][rules][1][combinator]')).toBeNull()
        })
    })
})

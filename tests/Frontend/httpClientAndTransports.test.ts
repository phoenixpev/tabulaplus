import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { computed, defineComponent, effectScope, nextTick, ref, watch } from 'vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import { createColumnSchema, createTablePayload, createTableRow } from '../../resources/js/testing'
import { createFetchTransport } from '../../resources/js/transports/fetchTransport'
import { createDefaultHttpClient } from '../../resources/js/transports/httpClient'
import { createInertiaTransport } from '../../resources/js/transports/inertiaTransport'
import {
    buildTanStackQueryKey,
    createTanStackQueryTransport,
    normalizeQueryStateForKey,
} from '../../resources/js/transports/tanstackQueryTransport'
import {
    buildActionModalUrl,
    buildFlatQueryParams,
    buildTableGetUrl,
    patchRowsInPayload,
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

        it('preserves structured AI error metadata and falls back to error field when message is missing', async () => {
            const fetchSpy = vi
                .fn<typeof fetch>()
                .mockResolvedValueOnce(
                    new Response(
                        JSON.stringify({
                            error: 'Gemini (gemini-2.5-flash) rejected the request: billing or prepayment credits are depleted or inactive. Check your Google AI Studio billing settings.',
                            code: 'ai_driver_error',
                            message:
                                'Gemini (gemini-2.5-flash) rejected the request: billing or prepayment credits are depleted or inactive. Check your Google AI Studio billing settings.',
                            provider: 'gemini',
                            model: 'gemini-2.5-flash',
                            reason: 'billing_depleted',
                            detail: 'Upstream status 402: prepayment credits depleted',
                        }),
                        {
                            status: 502,
                            headers: { 'Content-Type': 'application/json' },
                        },
                    ),
                )
                .mockResolvedValueOnce(
                    new Response(
                        JSON.stringify({
                            error: "AI assistant is disabled: no AI driver is configured (active driver: 'null').",
                            code: 'ai_driver_unavailable',
                            provider: 'null',
                            model: null,
                            reason: 'unconfigured_driver',
                        }),
                        {
                            status: 503,
                            headers: { 'Content-Type': 'application/json' },
                        },
                    ),
                )
            vi.stubGlobal('fetch', fetchSpy)

            const client = createDefaultHttpClient()

            let billingErr: unknown
            try {
                await client.request({ url: '/tabula/orders/ai/query', method: 'POST', body: {} })
            } catch (err) {
                billingErr = err
            }
            expect(billingErr).toBeInstanceOf(TableHttpError)
            const typedBilling = billingErr as TableHttpError
            expect(typedBilling.status).toBe(502)
            expect(typedBilling.code).toBe('ai_driver_error')
            expect(typedBilling.provider).toBe('gemini')
            expect(typedBilling.model).toBe('gemini-2.5-flash')
            expect(typedBilling.reason).toBe('billing_depleted')
            expect(typedBilling.detail).toBe('Upstream status 402: prepayment credits depleted')
            expect(typedBilling.payload?.error).toContain('Gemini (gemini-2.5-flash)')

            let unavailableErr: unknown
            try {
                await client.request({ url: '/tabula/orders/ai/summarize', method: 'POST', body: {} })
            } catch (err) {
                unavailableErr = err
            }
            expect(unavailableErr).toBeInstanceOf(TableHttpError)
            const typedUnavailable = unavailableErr as TableHttpError
            expect(typedUnavailable.status).toBe(503)
            expect(typedUnavailable.code).toBe('ai_driver_unavailable')
            expect(typedUnavailable.message).toBe(
                "AI assistant is disabled: no AI driver is configured (active driver: 'null').",
            )
            expect(typedUnavailable.provider).toBe('null')
            expect(typedUnavailable.model).toBeNull()
            expect(typedUnavailable.reason).toBe('unconfigured_driver')
            expect(typedUnavailable.detail).toBeNull()

            const fromDataFallback = new TableHttpError({
                message: 'Fallback test',
                status: 502,
                code: 'ai_driver_error',
                data: {
                    provider: 'gemini',
                    model: 'gemini-2.5-flash',
                    reason: 'auth_failed',
                    detail: '  ',
                },
            })
            expect(fromDataFallback.provider).toBe('gemini')
            expect(fromDataFallback.model).toBe('gemini-2.5-flash')
            expect(fromDataFallback.reason).toBe('auth_failed')
            expect(fromDataFallback.detail).toBeNull()

            const explicitOverride = new TableHttpError({
                message: 'Override test',
                status: 503,
                provider: 'custom',
                model: null,
                data: {
                    provider: 'gemini',
                    model: 'gemini-2.5-flash',
                    reason: 'missing_api_key',
                },
            })
            expect(explicitOverride.provider).toBe('custom')
            expect(explicitOverride.model).toBeNull()
            expect(explicitOverride.reason).toBe('missing_api_key')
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

        it('isolates query keys and refetches across comparison modes and custom ranges while leaving baseline keys unchanged', async () => {
            const initial = createTablePayload({
                schema: {
                    url_param_prefix: 'orders',
                    transport: 'tanstack-query',
                    capabilities: { period_comparison: true },
                    period_comparison: {
                        allowed_modes: ['previous_period', 'mom', 'yoy', 'custom'],
                        default_mode: 'off',
                        allow_custom_range: true,
                    },
                },
                endpoints: { get: '/api/orders/data' },
            })

            // Non-comparison query key leaves comparison keys completely absent
            const baselineNormalized = normalizeQueryStateForKey(initial.state)
            expect(Object.hasOwn(baselineNormalized, 'compare')).toBe(false)
            expect(Object.hasOwn(baselineNormalized, 'compare_start')).toBe(false)
            expect(Object.hasOwn(baselineNormalized, 'compare_end')).toBe(false)

            // Non-custom mode omits stale custom dates; custom mode distinguishes date ranges
            const momNormalized = normalizeQueryStateForKey({
                ...initial.state,
                compare: 'mom',
                compare_start: '2026-01-01',
                compare_end: '2026-01-31',
            })
            expect(momNormalized.compare).toBe('mom')
            expect(Object.hasOwn(momNormalized, 'compare_start')).toBe(false)
            expect(Object.hasOwn(momNormalized, 'compare_end')).toBe(false)

            const keyDefault = buildTanStackQueryKey('/api/orders/data', 'orders', initial.state)
            const keyMom = buildTanStackQueryKey('/api/orders/data', 'orders', {
                ...initial.state,
                compare: 'mom',
            })
            const keyOff = buildTanStackQueryKey('/api/orders/data', 'orders', {
                ...initial.state,
                compare: 'off',
            })
            const keyCustomJan = buildTanStackQueryKey('/api/orders/data', 'orders', {
                ...initial.state,
                compare: 'custom',
                compare_start: '2026-01-01',
                compare_end: '2026-01-31',
            })
            const keyCustomFeb = buildTanStackQueryKey('/api/orders/data', 'orders', {
                ...initial.state,
                compare: 'custom',
                compare_start: '2026-02-01',
                compare_end: '2026-02-28',
            })
            expect(keyMom).not.toEqual(keyDefault)
            expect(keyOff).not.toEqual(keyDefault)
            expect(keyMom).not.toEqual(keyOff)
            expect(keyCustomJan).not.toEqual(keyCustomFeb)
            expect(keyCustomJan).not.toEqual(keyMom)

            const requests: TableHttpRequest[] = []
            const httpClient: TableHttpClient = {
                async request<TResponse = unknown>(
                    input: TableHttpRequest,
                ): Promise<TableHttpResponse<TResponse>> {
                    requests.push(input)
                    const urlObj = new URL(input.url, 'https://example.test')
                    const cmp = urlObj.searchParams.get('compare')
                    const cStart = urlObj.searchParams.get('compare_start')
                    const cEnd = urlObj.searchParams.get('compare_end')
                    const refreshPayload: TableRefreshPayload = {
                        ...initial,
                        schema: null,
                        data: [
                            createTableRow({
                                _key: '1',
                                cells: {
                                    id: 1,
                                    name: `Mode:${cmp ?? 'none'}:${cStart ?? ''}:${cEnd ?? ''}`,
                                },
                            }),
                        ],
                        meta: {
                            mode: 'offset',
                            current_page: 1,
                            per_page: 15,
                            total: 1,
                            total_is_estimate: false,
                            total_capped: false,
                            last_page: 1,
                            from: 1,
                            to: 1,
                            next_cursor: null,
                            prev_cursor: null,
                            has_more: false,
                            has_previous: false,
                            comparison:
                                cmp && cmp !== 'off'
                                    ? {
                                          active: true,
                                          mode: cmp as NonNullable<TableQueryState['compare']>,
                                          inactive_reason: null,
                                          source: 'date_filter',
                                          compare_start: cStart,
                                          compare_end: cEnd,
                                      }
                                    : null,
                        },
                        state: {
                            ...initial.state,
                            ...(cmp ? { compare: cmp as NonNullable<TableQueryState['compare']> } : {}),
                            ...(cStart ? { compare_start: cStart } : {}),
                            ...(cEnd ? { compare_end: cEnd } : {}),
                        },
                    }
                    return {
                        status: 200,
                        headers: {},
                        data: refreshPayload as TResponse,
                    }
                },
            }

            const queryClient = new QueryClient({
                defaultOptions: { queries: { retry: false } },
            })
            const queryState = ref<TableQueryState>({ ...initial.state })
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
                global: { plugins: [[VueQueryPlugin, { queryClient }]] },
            })
            await flushPromises()
            expect(requests).toHaveLength(0)

            // Switch to MoM -> triggers fetch with compare=mom
            queryState.value = { ...initial.state, compare: 'mom' }
            await flushPromises()
            expect(requests).toHaveLength(1)
            expect(requests[0]?.url).toContain('compare=mom')
            expect(connection?.rows.value[0]?.cells['name']).toBe('Mode:mom::')

            // Switch to custom Jan -> triggers fetch with custom bounds
            queryState.value = {
                ...initial.state,
                compare: 'custom',
                compare_start: '2026-01-01',
                compare_end: '2026-01-31',
            }
            await flushPromises()
            expect(requests).toHaveLength(2)
            expect(requests[1]?.url).toContain('compare=custom')
            expect(requests[1]?.url).toContain('compare_start=2026-01-01')
            expect(requests[1]?.url).toContain('compare_end=2026-01-31')
            expect(connection?.rows.value[0]?.cells['name']).toBe('Mode:custom:2026-01-01:2026-01-31')

            // Switch to custom Feb -> new cache key triggers another fetch without collision
            queryState.value = {
                ...initial.state,
                compare: 'custom',
                compare_start: '2026-02-01',
                compare_end: '2026-02-28',
            }
            await flushPromises()
            expect(requests).toHaveLength(3)
            expect(connection?.rows.value[0]?.cells['name']).toBe('Mode:custom:2026-02-01:2026-02-28')

            // Returning to MoM hits isolated cache within staleTime (no extra fetch)
            queryState.value = { ...initial.state, compare: 'mom' }
            await flushPromises()
            expect(requests).toHaveLength(3)
            expect(connection?.rows.value[0]?.cells['name']).toBe('Mode:mom::')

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
                    queryStringArrayFormat: 'indices',
                }),
            )

            void connection?.refresh({ forceWriteConnection: true })
            expect(mockRouter.reload).toHaveBeenCalledWith(
                expect.objectContaining({
                    only: ['ordersTable'],
                    queryStringArrayFormat: 'indices',
                    headers: { 'X-Tabula-Fresh': '1' },
                    onCancelToken: expect.any(Function),
                }),
            )

            // Subsequent refresh cancels the active visit token captured via onCancelToken
            mockRouter.get.mockReset()
            mockRouter.reload.mockReset()
            const cancelFirst = vi.fn()
            mockRouter.reload
                .mockImplementationOnce((opts) => {
                    opts?.onCancelToken?.({ cancel: cancelFirst })
                })
                .mockImplementationOnce((opts) => {
                    opts?.onFinish?.()
                })
            const firstRefresh = connection?.refresh()
            const secondRefresh = connection?.refresh()
            expect(cancelFirst).toHaveBeenCalledTimes(1)
            await secondRefresh
            void firstRefresh

            connection?.prefetchPage?.({ ...initial.state, page: 3 })
            expect(mockRouter.prefetch).toHaveBeenCalledWith(
                '/orders',
                expect.objectContaining({
                    method: 'get',
                    data: { orders: { page: 3 } },
                    only: ['ordersTable'],
                    preserveState: true,
                    preserveScroll: true,
                    queryStringArrayFormat: 'indices',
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

        it('serializes compare, compare_start, compare_end, and explicit off overrides in Inertia visits and prefetch', async () => {
            mockRouter.get.mockReset()
            mockRouter.reload.mockReset()
            mockRouter.prefetch.mockReset()

            const initial = createTablePayload({
                schema: {
                    transport: 'inertia',
                    inertia_prop: 'ordersTable',
                    url_param_prefix: 'orders',
                    capabilities: { period_comparison: true },
                    period_comparison: {
                        allowed_modes: ['previous_period', 'mom', 'custom'],
                        default_mode: 'off',
                        allow_custom_range: true,
                    },
                },
                endpoints: { page: '/orders' },
            })

            const queryState = ref<TableQueryState>({ ...initial.state })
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

            // Switching to MoM emits orders[compare]=mom without custom range keys
            queryState.value = { ...initial.state, compare: 'mom' }
            await nextTick()
            expect(mockRouter.get).toHaveBeenLastCalledWith(
                '/orders',
                { orders: { compare: 'mom' } },
                expect.objectContaining({ only: ['ordersTable'] }),
            )

            // Switching to custom emits compare + compare_start + compare_end
            queryState.value = {
                ...initial.state,
                compare: 'custom',
                compare_start: '2026-01-01',
                compare_end: '2026-01-31',
            }
            await nextTick()
            expect(mockRouter.get).toHaveBeenLastCalledWith(
                '/orders',
                {
                    orders: {
                        compare: 'custom',
                        compare_start: '2026-01-01',
                        compare_end: '2026-01-31',
                    },
                },
                expect.objectContaining({ only: ['ordersTable'] }),
            )

            // Prefetch forwards comparison params cleanly
            connection?.prefetchPage?.({
                ...initial.state,
                page: 2,
                compare: 'custom',
                compare_start: '2026-01-01',
                compare_end: '2026-01-31',
            })
            expect(mockRouter.prefetch).toHaveBeenLastCalledWith(
                '/orders',
                expect.objectContaining({
                    data: {
                        orders: {
                            page: 2,
                            compare: 'custom',
                            compare_start: '2026-01-01',
                            compare_end: '2026-01-31',
                        },
                    },
                    only: ['ordersTable'],
                }),
            )

            // Explicit 'off' when default_mode === 'off' omits compare cleanly
            queryState.value = { ...initial.state, compare: 'off' }
            await nextTick()
            expect(mockRouter.get).toHaveBeenLastCalledWith(
                '/orders',
                {},
                expect.objectContaining({ only: ['ordersTable'] }),
            )

            wrapper.unmount()

            // Non-off default_mode emits explicit compare='off' override and omits custom bounds when allow_custom_range=false
            mockRouter.get.mockReset()
            mockRouter.prefetch.mockReset()
            const defaultMomInitial = createTablePayload({
                schema: {
                    transport: 'inertia',
                    inertia_prop: 'ordersTable',
                    url_param_prefix: 'orders',
                    capabilities: { period_comparison: true },
                    period_comparison: {
                        allowed_modes: ['mom', 'yoy'],
                        default_mode: 'mom',
                        allow_custom_range: false,
                    },
                },
                endpoints: { page: '/orders' },
                state: { compare: 'mom' },
            })
            const momState = ref<TableQueryState>({ ...defaultMomInitial.state })
            const momHash = ref(defaultMomInitial.schema_hash)
            let momConn: ReturnType<typeof transport.connect> | undefined
            const MomHost = defineComponent({
                setup() {
                    momConn = transport.connect({
                        initial: defaultMomInitial,
                        queryState: momState,
                        schema: computed(() => defaultMomInitial.schema),
                        endpoints: computed(() => defaultMomInitial.endpoints),
                        schemaHash: momHash,
                        httpClient,
                    })
                    return () => null
                },
            })
            const momWrapper = mount(MomHost)

            // Pagination while keeping default_mode omits redundant compare=mom
            momState.value = { ...defaultMomInitial.state, page: 2 }
            await nextTick()
            expect(mockRouter.get).toHaveBeenLastCalledWith(
                '/orders',
                { orders: { page: 2 } },
                expect.objectContaining({ only: ['ordersTable'] }),
            )

            // Explicit 'off' override MUST be serialized when default_mode !== 'off'
            momState.value = { ...defaultMomInitial.state, compare: 'off' }
            await nextTick()
            expect(mockRouter.get).toHaveBeenLastCalledWith(
                '/orders',
                { orders: { compare: 'off' } },
                expect.objectContaining({ only: ['ordersTable'] }),
            )
            momConn?.prefetchPage?.({ ...defaultMomInitial.state, page: 2, compare: 'off' })
            expect(mockRouter.prefetch).toHaveBeenLastCalledWith(
                '/orders',
                expect.objectContaining({
                    data: { orders: { page: 2, compare: 'off' } },
                }),
            )

            // Custom dates are omitted when allow_custom_range is false
            momState.value = {
                ...defaultMomInitial.state,
                compare: 'custom',
                compare_start: '2026-01-01',
                compare_end: '2026-01-31',
            }
            await nextTick()
            const lastCallParams = mockRouter.get.mock.calls.at(-1)?.[1] as {
                orders?: Record<string, unknown>
            }
            expect(lastCallParams?.orders?.['compare_start']).toBeUndefined()
            expect(lastCallParams?.orders?.['compare_end']).toBeUndefined()

            momWrapper.unmount()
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

    describe('SPEC-07 transport caching, multi-table isolation & batched patchRows', () => {
        it('caches row details in TanStackQueryTransport so prefetch + expand issues 1 HTTP GET and force bypasses cache', async () => {
            const requests: TableHttpRequest[] = []
            let detailCallCount = 0

            const httpClient: TableHttpClient = {
                async request<TResponse = unknown>(
                    input: TableHttpRequest,
                ): Promise<TableHttpResponse<TResponse>> {
                    requests.push(input)
                    detailCallCount++
                    return {
                        status: 200,
                        headers: {},
                        data: {
                            row_key: 'ord_1',
                            heading: `Order Details #${detailCallCount}`,
                            sections: [],
                            actions: [],
                        } as TResponse,
                    }
                },
            }

            const queryClient = new QueryClient({
                defaultOptions: { queries: { retry: false } },
            })
            const transport = createTanStackQueryTransport({ httpClient, staleTime: 60_000 })

            const payload = createTablePayload({
                schema: {
                    transport: 'tanstack-query',
                    capabilities: { row_expanding: true },
                    row_component: {
                        name: 'tabula:row-detail',
                        props: {},
                        interactions: [],
                        presentation: 'inline',
                        mode: 'lazy',
                    },
                },
                columns: [createColumnSchema({ key: 'name', label: 'Order' })],
                rows: [createTableRow({ _key: 'ord_1', cells: { name: 'Order #1' } })],
                endpoints: {
                    get: '/api/orders/data',
                    row_details: '/api/orders/row/{rowKey}',
                },
            })

            let table!: ReturnType<typeof useServerTable>
            const Host = defineComponent({
                setup() {
                    table = useServerTable(payload, {
                        transport,
                        httpClient,
                        staleTime: 60_000,
                        syncUrl: false,
                    })
                    return () => null
                },
            })

            const wrapper = mount(Host, {
                global: { plugins: [[VueQueryPlugin, { queryClient }]] },
            })

            // 1. Hover prefetches into queryClient cache
            table.prefetchRowDetails('ord_1')
            await flushPromises()
            expect(requests).toHaveLength(1)
            expect(requests[0]?.url).toBe('/api/orders/row/ord_1')

            // 2. Click expand hits cached entry -> still 1 HTTP GET
            await table.toggleRowExpanded('ord_1')
            await flushPromises()
            expect(requests).toHaveLength(1)
            expect(table.rowDetailsCache.value['ord_1']?.heading).toBe('Order Details #1')

            // 3. Forced retry bypasses staleTime -> 2nd HTTP GET
            await table.retryRowDetails('ord_1')
            await flushPromises()
            expect(requests).toHaveLength(2)
            expect(table.rowDetailsCache.value['ord_1']?.heading).toBe('Order Details #2')

            wrapper.unmount()
            queryClient.clear()
        })

        it('invalidates cached and hover-prefetched row details within staleTime when row._version changes', async () => {
            const getRequests: TableHttpRequest[] = []
            const versionsByKey: Record<string, string> = { ord_1: 'v1', ord_2: 'v1' }
            const headingsByKey: Record<string, string> = {
                'ord_1:v1': 'Order 1 Detail v1',
                'ord_1:v2': 'Order 1 Detail v2',
                'ord_2:v1': 'Order 2 Prefetched v1',
                'ord_2:v2': 'Order 2 Fresh v2',
            }

            const httpClient: TableHttpClient = {
                async request<TResponse = unknown>(
                    input: TableHttpRequest,
                ): Promise<TableHttpResponse<TResponse>> {
                    if (input.method === 'POST') {
                        const body = input.body as { row_key: string }
                        const rowKey = body.row_key
                        versionsByKey[rowKey] = 'v2'
                        return {
                            status: 200,
                            headers: {},
                            data: {
                                ok: true,
                                status: 'success',
                                refresh: 'row',
                                row: createTableRow({
                                    _key: rowKey,
                                    _version: 'v2',
                                    cells: { name: `${rowKey} Updated` },
                                    _interactions: { name: ['rename'] },
                                }),
                            } as TResponse,
                        }
                    }

                    getRequests.push(input)
                    const rowKey = input.url.endsWith('/ord_2') ? 'ord_2' : 'ord_1'
                    const ver = versionsByKey[rowKey] ?? 'v1'
                    return {
                        status: 200,
                        headers: {},
                        data: {
                            row_key: rowKey,
                            version: ver,
                            heading: headingsByKey[`${rowKey}:${ver}`] ?? `${rowKey} ${ver}`,
                            sections: [],
                            actions: [],
                        } as TResponse,
                    }
                },
            }

            const queryClient = new QueryClient({
                defaultOptions: { queries: { retry: false } },
            })
            const transport = createTanStackQueryTransport({ httpClient, staleTime: 60_000 })

            const payload = createTablePayload({
                schema: {
                    transport: 'tanstack-query',
                    capabilities: { row_expanding: true, component_interactions: true },
                    row_component: {
                        name: 'tabula:row-detail',
                        props: {},
                        interactions: [],
                        presentation: 'inline',
                        allow_multiple: true,
                        mode: 'lazy',
                    },
                },
                columns: [createColumnSchema({ key: 'name', label: 'Order' })],
                rows: [
                    createTableRow({
                        _key: 'ord_1',
                        _version: 'v1',
                        cells: { name: 'Order #1' },
                        _interactions: { name: ['rename'] },
                    }),
                    createTableRow({
                        _key: 'ord_2',
                        _version: 'v1',
                        cells: { name: 'Order #2' },
                        _interactions: { name: ['rename'] },
                    }),
                ],
                endpoints: {
                    get: '/api/orders/data',
                    set: '/api/orders/set',
                    row_details: '/api/orders/row/{rowKey}',
                },
            })

            let table!: ReturnType<typeof useServerTable>
            const Host = defineComponent({
                setup() {
                    table = useServerTable(payload, {
                        transport,
                        httpClient,
                        staleTime: 60_000,
                        syncUrl: false,
                    })
                    return () => null
                },
            })

            const wrapper = mount(Host, {
                global: { plugins: [[VueQueryPlugin, { queryClient }]] },
            })

            // 1. Expand ord_1 at v1 (populates rowDetailsCache + TQ cache)
            await table.toggleRowExpanded('ord_1')
            await flushPromises()
            expect(getRequests).toHaveLength(1)
            expect(table.rowDetailsCache.value['ord_1']?.heading).toBe('Order 1 Detail v1')

            // Re-expanding at same v1 reuses cache without issuing HTTP GET
            await table.toggleRowExpanded('ord_1')
            await table.toggleRowExpanded('ord_1')
            await flushPromises()
            expect(getRequests).toHaveLength(1)

            // Mutate ord_1 -> _version becomes v2; collapsing & re-expanding bypasses staleTime: 60_000
            await table.invokeCellInteraction('ord_1', 'name', 'rename', { value: 'Updated 1' })
            await table.toggleRowExpanded('ord_1')
            await table.toggleRowExpanded('ord_1')
            await flushPromises()
            expect(getRequests).toHaveLength(2)
            expect(table.rowDetailsCache.value['ord_1']?.version).toBe('v2')
            expect(table.rowDetailsCache.value['ord_1']?.heading).toBe('Order 1 Detail v2')

            // 2. Hover-prefetch ord_2 at v1 (seeds TQ cache ONLY, not rowDetailsCache)
            table.prefetchRowDetails('ord_2')
            await flushPromises()
            expect(getRequests).toHaveLength(3)
            expect(table.rowDetailsCache.value['ord_2']).toBeUndefined()

            // Mutate ord_2 -> _version becomes v2 before first click expand
            await table.invokeCellInteraction('ord_2', 'name', 'rename', { value: 'Updated 2' })
            await table.toggleRowExpanded('ord_2')
            await flushPromises()

            // First non-forced fetch detects prefetched v1 !== v2 and re-fetches v2 once
            expect(getRequests).toHaveLength(4)
            expect(table.rowDetailsCache.value['ord_2']?.version).toBe('v2')
            expect(table.rowDetailsCache.value['ord_2']?.heading).toBe('Order 2 Fresh v2')

            wrapper.unmount()
            queryClient.clear()
        })

        it('cancels in-flight non-forced detail fetches on retryRowDetails and isolates caller AbortSignals from shared QueryClient cache', async () => {
            const detailSignals: Array<AbortSignal | undefined> = []
            const deferredResponses: Array<{
                resolve: (value: TableHttpResponse<unknown>) => void
                reject: (reason?: unknown) => void
                signal?: AbortSignal | undefined
                url: string
            }> = []

            const httpClient: TableHttpClient = {
                request<TResponse = unknown>(
                    input: TableHttpRequest,
                ): Promise<TableHttpResponse<TResponse>> {
                    detailSignals.push(input.signal)
                    return new Promise<TableHttpResponse<TResponse>>((resolve, reject) => {
                        deferredResponses.push({
                            resolve: resolve as (value: TableHttpResponse<unknown>) => void,
                            reject,
                            signal: input.signal,
                            url: input.url,
                        })
                    })
                },
            }

            const queryClient = new QueryClient({
                defaultOptions: { queries: { retry: false } },
            })
            const transport = createTanStackQueryTransport({ httpClient, staleTime: 60_000 })

            const payload = createTablePayload({
                schema: {
                    transport: 'tanstack-query',
                    capabilities: { row_expanding: true },
                    row_component: {
                        name: 'tabula:row-detail',
                        props: {},
                        interactions: [],
                        presentation: 'inline',
                        mode: 'lazy',
                    },
                },
                columns: [createColumnSchema({ key: 'name', label: 'Order' })],
                rows: [createTableRow({ _key: 'ord_1', cells: { name: 'Order #1' } })],
                endpoints: {
                    get: '/api/orders/data',
                    row_details: '/api/orders/row/{rowKey}',
                },
            })

            let table!: ReturnType<typeof useServerTable>
            let connA!: ReturnType<typeof transport.connect>
            let connB!: ReturnType<typeof transport.connect>
            const Host = defineComponent({
                setup() {
                    table = useServerTable(payload, {
                        transport,
                        httpClient,
                        staleTime: 60_000,
                        syncUrl: false,
                    })
                    connA = transport.connect({
                        initial: payload,
                        queryState: ref({ ...payload.state }),
                        schema: computed(() => payload.schema),
                        endpoints: computed(() => payload.endpoints),
                        schemaHash: ref(payload.schema_hash),
                        httpClient,
                        staleTime: 60_000,
                    })
                    connB = transport.connect({
                        initial: payload,
                        queryState: ref({ ...payload.state }),
                        schema: computed(() => payload.schema),
                        endpoints: computed(() => payload.endpoints),
                        schemaHash: ref(payload.schema_hash),
                        httpClient,
                        staleTime: 60_000,
                    })
                    return () => null
                },
            })

            const wrapper = mount(Host, {
                global: { plugins: [[VueQueryPlugin, { queryClient }]] },
            })

            // 1. Synchronous loadRowDetails followed immediately by retryRowDetails (forced) while GET #1 is still pending
            const initialPromise = table.loadRowDetails('ord_1')
            const retryPromise = table.retryRowDetails('ord_1')
            await flushPromises()

            expect(deferredResponses).toHaveLength(2)
            expect(detailSignals[0]?.aborted).toBe(true)
            expect(detailSignals[1]?.aborted).toBe(false)

            // Even when deferred #1 rejects late with AbortError, retry (#2) must not be dropped
            deferredResponses[0]?.reject(new DOMException('Aborted', 'AbortError'))
            deferredResponses[1]?.resolve({
                status: 200,
                headers: {},
                data: {
                    row_key: 'ord_1',
                    heading: 'Retry Fresh Detail',
                    sections: [],
                    actions: [],
                },
            })

            await Promise.all([initialPromise, retryPromise])
            await flushPromises()
            expect(table.rowDetailsCache.value['ord_1']?.heading).toBe('Retry Fresh Detail')
            expect(table.detailErrors.value['ord_1']).toBeUndefined()

            // 2. Concurrent callers sharing QueryClient: aborting caller A must NOT abort shared HTTP GET or reject caller B
            const ctrlA = new AbortController()
            const ctrlB = new AbortController()
            const sharedEndpoint = '/api/shared/row/ord_9'

            const promiseA = connA.fetchRowDetails?.(sharedEndpoint, ctrlA.signal)
            const promiseB = connB.fetchRowDetails?.(sharedEndpoint, ctrlB.signal)
            await nextTick()

            expect(deferredResponses).toHaveLength(3)
            const sharedSignal = detailSignals[2]
            expect(sharedSignal?.aborted).toBe(false)

            ctrlA.abort()
            await expect(promiseA).rejects.toMatchObject({ name: 'AbortError' })
            expect(sharedSignal?.aborted).toBe(false)

            deferredResponses[2]?.resolve({
                status: 200,
                headers: {},
                data: {
                    row_key: 'ord_9',
                    heading: 'Shared Detail',
                    sections: [],
                    actions: [],
                },
            })

            await expect(promiseB).resolves.toMatchObject({
                row_key: 'ord_9',
                heading: 'Shared Detail',
            })
            expect(
                queryClient.getQueryState(['tabula-row-details', sharedEndpoint])?.status,
            ).toBe('success')

            wrapper.unmount()
            queryClient.clear()
        })

        it('isolates refresh, prefetchPage, and prefetchRowDetails when multiple tables share one transport instance', async () => {
            // 1. Shared createTanStackQueryTransport
            const tqRequests: TableHttpRequest[] = []
            const tqClient: TableHttpClient = {
                async request<TResponse = unknown>(
                    input: TableHttpRequest,
                ): Promise<TableHttpResponse<TResponse>> {
                    tqRequests.push(input)
                    if (input.url.includes('/details')) {
                        return {
                            status: 200,
                            headers: {},
                            data: { row_key: 'r1', heading: input.url, sections: [], actions: [] } as TResponse,
                        }
                    }
                    const isTableA = input.url.startsWith('/api/orders')
                    return {
                        status: 200,
                        headers: {},
                        data: {
                            contract_version: 1,
                            schema_hash: 'h1',
                            schema: null,
                            dynamic: {
                                views: [],
                                tab_counts: {},
                                storage_driver: 'client',
                                client_storage_scope: 'default',
                            },
                            data: [
                                createTableRow({
                                    _key: isTableA ? 'a2' : 'b2',
                                    cells: { name: isTableA ? 'Order Refresh' : 'Invoice Refresh' },
                                }),
                            ],
                            summaries: {},
                            groups: [],
                            charts: {},
                            meta: {
                                mode: 'offset',
                                current_page: 1,
                                per_page: 15,
                                total: 1,
                                total_is_estimate: false,
                                total_capped: false,
                                last_page: 1,
                                from: 1,
                                to: 1,
                                next_cursor: null,
                                prev_cursor: null,
                                has_more: false,
                                has_previous: false,
                            },
                            state: createTablePayload().state,
                            endpoints: { get: isTableA ? '/api/orders' : '/api/invoices' },
                            debug: null,
                        } as TResponse,
                    }
                },
            }

            const queryClient = new QueryClient({
                defaultOptions: { queries: { retry: false } },
            })
            const sharedTqTransport = createTanStackQueryTransport({
                httpClient: tqClient,
                staleTime: 60_000,
            })

            const initialA = createTablePayload({
                schema: { name: 'orders', url_param_prefix: 'orders', transport: 'tanstack-query' },
                rows: [createTableRow({ _key: 'a1', cells: { name: 'Order 1' } })],
                endpoints: { get: '/api/orders', row_details: '/api/orders/details' },
            })
            const initialB = createTablePayload({
                schema: { name: 'invoices', url_param_prefix: 'invoices', transport: 'tanstack-query' },
                rows: [createTableRow({ _key: 'b1', cells: { name: 'Invoice 1' } })],
                endpoints: { get: '/api/invoices', row_details: '/api/invoices/details' },
            })

            let connA!: ReturnType<typeof sharedTqTransport.connect>
            let connB!: ReturnType<typeof sharedTqTransport.connect>
            const DualHost = defineComponent({
                setup() {
                    connA = sharedTqTransport.connect({
                        initial: initialA,
                        queryState: ref({ ...initialA.state }),
                        schema: computed(() => initialA.schema),
                        endpoints: computed(() => initialA.endpoints),
                        schemaHash: ref(initialA.schema_hash),
                        httpClient: tqClient,
                        staleTime: 60_000,
                    })
                    connB = sharedTqTransport.connect({
                        initial: initialB,
                        queryState: ref({ ...initialB.state }),
                        schema: computed(() => initialB.schema),
                        endpoints: computed(() => initialB.endpoints),
                        schemaHash: ref(initialB.schema_hash),
                        httpClient: tqClient,
                        staleTime: 60_000,
                    })
                    return () => null
                },
            })

            const dualWrap = mount(DualHost, {
                global: { plugins: [[VueQueryPlugin, { queryClient }]] },
            })
            await flushPromises()

            await connA.refresh()
            await connB.refresh()
            connA.prefetchPage?.({ ...initialA.state, page: 3 })
            connB.prefetchPage?.({ ...initialB.state, page: 4 })
            await connA.prefetchRowDetails?.('/api/orders/details?row_key=a1')
            await connB.prefetchRowDetails?.('/api/invoices/details?row_key=b1')
            await flushPromises()

            expect(tqRequests.some((r) => r.url.startsWith('/api/orders?'))).toBe(true)
            expect(tqRequests.some((r) => r.url.startsWith('/api/invoices?'))).toBe(true)
            expect(tqRequests.some((r) => r.url.includes('/api/orders?') && r.url.includes('page=3'))).toBe(true)
            expect(tqRequests.some((r) => r.url.includes('/api/invoices?') && r.url.includes('page=4'))).toBe(true)
            expect(tqRequests.some((r) => r.url === '/api/orders/details?row_key=a1')).toBe(true)
            expect(tqRequests.some((r) => r.url === '/api/invoices/details?row_key=b1')).toBe(true)
            expect(connA.rows.value[0]?.cells['name']).toBe('Order Refresh')
            expect(connB.rows.value[0]?.cells['name']).toBe('Invoice Refresh')

            dualWrap.unmount()
            queryClient.clear()

            // 2. Shared createFetchTransport + 3. Shared createInertiaTransport
            const fetchUrls: string[] = []
            const fetchClient: TableHttpClient = {
                async request<TResponse = unknown>(input: TableHttpRequest): Promise<TableHttpResponse<TResponse>> {
                    fetchUrls.push(input.url)
                    return { status: 200, headers: {}, data: { ...initialA, schema: null, data: [] } as TResponse }
                },
            }
            const sharedFetch = createFetchTransport({ httpClient: fetchClient })
            const scope1 = effectScope()
            const scope2 = effectScope()
            let fConnA!: ReturnType<typeof sharedFetch.connect>
            let fConnB!: ReturnType<typeof sharedFetch.connect>

            scope1.run(() => {
                fConnA = sharedFetch.connect({
                    initial: initialA,
                    queryState: ref({ ...initialA.state }),
                    schema: computed(() => initialA.schema),
                    endpoints: computed(() => initialA.endpoints),
                    schemaHash: ref(initialA.schema_hash),
                    httpClient: fetchClient,
                })
            })
            scope2.run(() => {
                fConnB = sharedFetch.connect({
                    initial: initialB,
                    queryState: ref({ ...initialB.state }),
                    schema: computed(() => initialB.schema),
                    endpoints: computed(() => initialB.endpoints),
                    schemaHash: ref(initialB.schema_hash),
                    httpClient: fetchClient,
                })
            })

            await fConnA.refresh()
            await fConnB.refresh()
            expect(fetchUrls[0]).toContain('/api/orders?')
            expect(fetchUrls[1]).toContain('/api/invoices?')

            // Disposing table A does not affect table B
            scope1.stop()
            fetchUrls.length = 0
            await fConnB.refresh()
            expect(fetchUrls).toHaveLength(1)
            expect(fetchUrls[0]).toContain('/api/invoices?')
            scope2.stop()

            mockRouter.reload.mockReset()
            mockRouter.prefetch.mockReset()
            const sharedInertia = createInertiaTransport()
            const inertiaA = createTablePayload({
                schema: { name: 'alpha', transport: 'inertia', inertia_prop: 'alphaTable', url_param_prefix: 'a' },
                endpoints: { page: '/alpha' },
            })
            const inertiaB = createTablePayload({
                schema: { name: 'beta', transport: 'inertia', inertia_prop: 'betaTable', url_param_prefix: 'b' },
                endpoints: { page: '/beta' },
            })
            const iScope = effectScope()
            let iConnA!: ReturnType<typeof sharedInertia.connect>
            let iConnB!: ReturnType<typeof sharedInertia.connect>
            iScope.run(() => {
                iConnA = sharedInertia.connect({
                    initial: inertiaA,
                    queryState: ref({ ...inertiaA.state }),
                    schema: computed(() => inertiaA.schema),
                    endpoints: computed(() => inertiaA.endpoints),
                    schemaHash: ref(inertiaA.schema_hash),
                    httpClient: fetchClient,
                })
                iConnB = sharedInertia.connect({
                    initial: inertiaB,
                    queryState: ref({ ...inertiaB.state }),
                    schema: computed(() => inertiaB.schema),
                    endpoints: computed(() => inertiaB.endpoints),
                    schemaHash: ref(inertiaB.schema_hash),
                    httpClient: fetchClient,
                })
            })

            void iConnA.refresh()
            void iConnB.refresh()
            expect(mockRouter.reload).toHaveBeenNthCalledWith(
                1,
                expect.objectContaining({ only: ['alphaTable'] }),
            )
            expect(mockRouter.reload).toHaveBeenNthCalledWith(
                2,
                expect.objectContaining({ only: ['betaTable'] }),
            )
            iConnA.prefetchPage?.({ ...inertiaA.state, page: 2 })
            iConnB.prefetchPage?.({ ...inertiaB.state, page: 2 })
            expect(mockRouter.prefetch).toHaveBeenNthCalledWith(
                1,
                '/alpha',
                expect.objectContaining({ only: ['alphaTable'] }),
            )
            expect(mockRouter.prefetch).toHaveBeenNthCalledWith(
                2,
                '/beta',
                expect.objectContaining({ only: ['betaTable'] }),
            )
            iScope.stop()
        })

        it('batches 50 updated rows through patchRowsInPayload and triggers 1 reactive rows update', async () => {
            const baseRows = Array.from({ length: 50 }, (_, index) =>
                createTableRow({
                    _key: `row_${index + 1}`,
                    _version: 'v1',
                    cells: { label: `Original ${index + 1}` },
                    _interactions: { label: ['update'] },
                }),
            )
            const basePayload = createTablePayload()
            const wirePayload: TableRefreshPayload = {
                ...basePayload,
                schema: null,
                data: baseRows,
                meta: {
                    mode: 'offset',
                    current_page: 1,
                    per_page: 50,
                    total: 50,
                    total_is_estimate: false,
                    total_capped: false,
                    last_page: 1,
                    from: 1,
                    to: 50,
                    next_cursor: null,
                    prev_cursor: null,
                    has_more: false,
                    has_previous: false,
                },
                debug: null,
            }

            // No-op inputs preserve payload reference identity
            expect(patchRowsInPayload(wirePayload, [])).toBe(wirePayload)
            expect(
                patchRowsInPayload(wirePayload, [createTableRow({ _key: 'missing', cells: {} })]),
            ).toBe(wirePayload)

            const updatedRows = baseRows.map((row, index) =>
                createTableRow({
                    _key: row._key,
                    _version: 'v2',
                    cells: { label: `Patched ${index + 1}` },
                    _interactions: { label: ['update'] },
                }),
            )

            const httpClient: TableHttpClient = {
                async request<TResponse = unknown>(input: TableHttpRequest): Promise<TableHttpResponse<TResponse>> {
                    if (input.method === 'POST') {
                        return {
                            status: 200,
                            headers: {},
                            data: {
                                ok: true,
                                updated_rows: updatedRows,
                                count: updatedRows.length,
                            } as TResponse,
                        }
                    }
                    return { status: 200, headers: {}, data: wirePayload as TResponse }
                },
            }

            const fetchTransport = createFetchTransport({ httpClient })
            const tablePayload = createTablePayload({
                schema: {
                    name: 'batch_perf',
                    transport: 'fetch',
                    capabilities: { batch_cell_editing: true, component_interactions: true },
                },
                columns: [createColumnSchema({ key: 'label', label: 'Label' })],
                rows: baseRows,
                meta: wirePayload.meta,
                endpoints: { set: '/api/batch/set' },
            })

            const scope = effectScope()
            let table!: ReturnType<typeof useServerTable>
            let rowWatchTriggers = 0

            scope.run(() => {
                table = useServerTable(tablePayload, {
                    transport: fetchTransport,
                    httpClient,
                    syncUrl: false,
                })
                watch(
                    () => table.rows.value,
                    () => {
                        rowWatchTriggers++
                    },
                    { flush: 'sync' },
                )
            })

            const changes = baseRows.map((row, index) => ({
                row_key: row._key,
                column: 'label',
                interaction: 'update',
                payload: { value: `Patched ${index + 1}` },
                version: 'v1',
            }))

            await table.invokeBatchCellInteractions(changes)

            expect(rowWatchTriggers).toBe(1)
            expect(table.rows.value).toHaveLength(50)
            expect(table.rows.value[0]?.cells['label']).toBe('Patched 1')
            expect(table.rows.value[49]?.cells['label']).toBe('Patched 50')
            expect(table.rows.value[49]?._version).toBe('v2')

            scope.stop()
        })
    })
})

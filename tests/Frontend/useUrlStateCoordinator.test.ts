import { effectScope } from 'vue'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import {
    UrlStateCoordinator,
    formatQueryString,
    parseUrlQueryState,
    serializeUrlQueryParams,
    useUrlStateCoordinator,
    type InertiaRouterAdapter,
} from '../../resources/js/composables/useUrlStateCoordinator'
import { createTablePayload } from '../../resources/js/testing'

describe('useUrlStateCoordinator', () => {
    beforeEach(() => {
        window.history.replaceState(null, '', '/')
    })

    afterEach(() => {
        delete (Object.prototype as Record<string, unknown>)['polluted']
        window.history.replaceState(null, '', '/')
    })

    it('serializes and parses flat query parameters while preserving unrelated params', () => {
        const payload = createTablePayload({
            schema: {
                url_param_prefix: null,
                default_per_page: 15,
                per_page_options: [10, 15, 25, 50],
                default_sort: [{ column: 'id', direction: 'asc' }],
                tabs: [
                    { key: 'all', label: 'All', badge_tone: 'neutral', defaults: null },
                    { key: 'archived', label: 'Archived', badge_tone: 'muted', defaults: null },
                ],
            },
        })

        const modifiedState = {
            ...payload.state,
            page: 3,
            per_page: 25,
            search: 'invoice',
            sort: [{ column: 'name', direction: 'desc' as const }],
            filters: {
                status: 'paid',
                tags: ['vip', 'urgent'],
            },
            tab: 'archived',
            filter_presets: ['overdue'],
        }

        const params = serializeUrlQueryParams(
            modifiedState,
            payload.schema,
            '?utm_source=email&custom=1&page=1',
        )
        const qs = formatQueryString(params)

        expect(qs).toContain('utm_source=email')
        expect(qs).toContain('custom=1')
        expect(qs).toContain('page=3')
        expect(qs).toContain('per_page=25')
        expect(qs).toContain('search=invoice')
        expect(qs).toContain('sort[0][column]=name')
        expect(qs).toContain('sort[0][direction]=desc')
        expect(qs).toContain('filters[status]=paid')
        expect(qs).toContain('filters[tags][]=vip')
        expect(qs).toContain('filters[tags][]=urgent')
        expect(qs).toContain('tab=archived')
        expect(qs).toContain('presets[]=overdue')

        const restored = parseUrlQueryState(qs, payload.schema, payload.state)
        expect(restored.page).toBe(3)
        expect(restored.per_page).toBe(25)
        expect(restored.search).toBe('invoice')
        expect(restored.sort).toEqual([{ column: 'name', direction: 'desc' }])
        expect(restored.filters).toEqual({
            status: 'paid',
            tags: ['vip', 'urgent'],
        })
        expect(restored.tab).toBe('archived')
        expect(restored.filter_presets).toEqual(['overdue'])
    })

    it('isolates bracket-prefixed sibling tables and unrelated query params', () => {
        const orders = createTablePayload({
            schema: { name: 'orders', url_param_prefix: 'orders' },
        })
        const invoices = createTablePayload({
            schema: { name: 'invoices', url_param_prefix: 'invoices' },
        })

        const initialSearch = '?invoices[page]=4&invoices[search]=acme&other=keep'
        const ordersParams = serializeUrlQueryParams(
            { ...orders.state, page: 2, search: 'widget', filters: { status: 'open' } },
            orders.schema,
            initialSearch,
        )
        const query = formatQueryString(ordersParams)

        expect(query).toContain('invoices[page]=4')
        expect(query).toContain('invoices[search]=acme')
        expect(query).toContain('other=keep')
        expect(query).toContain('orders[page]=2')
        expect(query).toContain('orders[search]=widget')
        expect(query).toContain('orders[filters][status]=open')

        const parsedOrders = parseUrlQueryState(query, orders.schema, orders.state)
        const parsedInvoices = parseUrlQueryState(query, invoices.schema, invoices.state)
        expect(parsedOrders.page).toBe(2)
        expect(parsedOrders.search).toBe('widget')
        expect(parsedOrders.filters).toEqual({ status: 'open' })
        expect(parsedInvoices.page).toBe(4)
        expect(parsedInvoices.search).toBe('acme')
        expect(parsedInvoices.filters).toEqual({})
    })

    it('preserves Inertia history.state.page when syncing browser history', () => {
        const inertiaPageState = {
            page: { component: 'Orders/Index', url: '/orders', version: 'abc123' },
            scrollRegions: [{ top: 120, left: 0 }],
        }
        window.history.replaceState(inertiaPageState, '', '/orders?keep=1')

        const replaceSpy = vi.spyOn(window.history, 'replaceState')
        const pushSpy = vi.spyOn(window.history, 'pushState')

        const coordinator = new UrlStateCoordinator()
        const payload = createTablePayload({
            schema: { url_param_prefix: 'orders' },
        })

        const nextUrl = coordinator.sync(
            { ...payload.state, page: 2 },
            payload.schema,
            { historyMode: 'replace' },
        )

        expect(nextUrl).toBe('/orders?keep=1&orders[page]=2')
        expect(replaceSpy).toHaveBeenCalledWith(
            inertiaPageState,
            '',
            '/orders?keep=1&orders[page]=2',
        )
        expect(window.history.state).toEqual(inertiaPageState)

        const pushedUrl = coordinator.sync(
            { ...payload.state, page: 3 },
            payload.schema,
            { historyMode: 'push' },
        )

        expect(pushedUrl).toBe('/orders?keep=1&orders[page]=3')
        expect(pushSpy).toHaveBeenCalledWith(
            inertiaPageState,
            '',
            '/orders?keep=1&orders[page]=3',
        )
        expect(window.history.state).toEqual(inertiaPageState)
    })

    it('supports explicit inertiaRouter adapter and cleans up popstate listeners on scope dispose', () => {
        window.history.replaceState(null, '', '/orders')
        const coordinator = new UrlStateCoordinator()
        const payload = createTablePayload({
            schema: { url_param_prefix: 'orders' },
        })

        const inertiaAdapter: InertiaRouterAdapter = {
            replace: vi.fn(),
            push: vi.fn(),
        }

        coordinator.sync(
            { ...payload.state, page: 5 },
            payload.schema,
            { historyMode: 'push', inertiaRouter: inertiaAdapter },
        )

        expect(inertiaAdapter.push).toHaveBeenCalledWith({
            url: '/orders?orders[page]=5',
            preserveState: true,
            preserveScroll: true,
        })

        const listener = vi.fn()
        const scope = effectScope()
        scope.run(() => {
            useUrlStateCoordinator(listener)
        })

        window.history.replaceState(null, '', '/orders?orders[page]=6')
        window.dispatchEvent(new PopStateEvent('popstate'))
        expect(listener).toHaveBeenCalledTimes(1)
        expect(listener).toHaveBeenCalledWith('?orders[page]=6')

        scope.stop()
        window.dispatchEvent(new PopStateEvent('popstate'))
        expect(listener).toHaveBeenCalledTimes(1)
    })

    it('rejects prototype-pollution keys when parsing URL query parameters', () => {
        const unprefixedPayload = createTablePayload({
            schema: { url_param_prefix: null },
        })
        const restored = parseUrlQueryState(
            '?filters[__proto__][polluted]=1&filters[constructor][prototype][polluted]=1&filters[status]=paid',
            unprefixedPayload.schema,
            unprefixedPayload.state,
        )

        expect(Reflect.get({}, 'polluted')).toBeUndefined()
        expect(Object.hasOwn(Object.prototype, 'polluted')).toBe(false)
        expect(restored.filters).toEqual({ status: 'paid' })

        const ordersPayload = createTablePayload({
            schema: { name: 'orders', url_param_prefix: 'orders' },
        })
        const restoredOrders = parseUrlQueryState(
            '?orders[__proto__][polluted]=1&orders[filters][__proto__][polluted]=1&orders[filters][prototype][polluted]=1&orders[filters][status]=open',
            ordersPayload.schema,
            ordersPayload.state,
        )

        expect(Reflect.get({}, 'polluted')).toBeUndefined()
        expect(Object.hasOwn(Object.prototype, 'polluted')).toBe(false)
        expect(restoredOrders.filters).toEqual({ status: 'open' })
    })
})

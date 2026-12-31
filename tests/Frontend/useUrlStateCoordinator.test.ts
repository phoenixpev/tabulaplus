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
import type { QueryBuilderRuleGroup } from '../../resources/js/types/state'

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

    it('serializes nested QueryBuilderRuleGroup without [object Object] and round-trips arrays via parseUrlQueryState', () => {
        const nestedQb: QueryBuilderRuleGroup = {
            combinator: 'and',
            rules: [
                { field: 'status', operator: 'equals', value: 'pending' },
                {
                    combinator: 'or',
                    rules: [
                        { field: 'tags', operator: 'in', value: ['vip', 'urgent'] },
                        { field: 'amount', operator: 'between', value: ['100', '500'] },
                    ],
                },
            ],
        }

        const unprefixed = createTablePayload({
            schema: { url_param_prefix: null },
        })
        const params = serializeUrlQueryParams(
            { ...unprefixed.state, filters: { rules: nestedQb } },
            unprefixed.schema,
        )
        const qs = formatQueryString(params)

        expect(qs).not.toContain('object%20Object')
        expect(qs).not.toContain('[object Object]')
        expect(qs).toContain('filters[rules][combinator]=and')
        expect(qs).toContain('filters[rules][rules][0][field]=status')
        expect(qs).toContain('filters[rules][rules][1][combinator]=or')
        expect(qs).toContain('filters[rules][rules][1][rules][0][value][]=vip')
        expect(qs).toContain('filters[rules][rules][1][rules][0][value][]=urgent')

        const restored = parseUrlQueryState(qs, unprefixed.schema, unprefixed.state)
        expect(restored.filters['rules']).toEqual(nestedQb)
        const restoredGroup = restored.filters['rules'] as QueryBuilderRuleGroup
        expect(Array.isArray(restoredGroup.rules)).toBe(true)
        const nestedGroup = restoredGroup.rules[1] as QueryBuilderRuleGroup
        expect(Array.isArray(nestedGroup.rules)).toBe(true)

        // Prefixed table round-trip + out-of-order numeric indices + nested array inside rules
        const prefixed = createTablePayload({
            schema: { name: 'orders', url_param_prefix: 'orders' },
        })
        const prefixedQs = formatQueryString(
            serializeUrlQueryParams(
                { ...prefixed.state, filters: { qb: nestedQb } },
                prefixed.schema,
            ),
        )
        const restoredPrefixed = parseUrlQueryState(prefixedQs, prefixed.schema, prefixed.state)
        expect(restoredPrefixed.filters['qb']).toEqual(nestedQb)

        const outOfOrderQs =
            '?filters[qb][combinator]=and' +
            '&filters[qb][rules][1][field]=country&filters[qb][rules][1][operator]=equals&filters[qb][rules][1][value]=US' +
            '&filters[qb][rules][0][field]=status&filters[qb][rules][0][operator]=equals&filters[qb][rules][0][value]=pending' +
            '&filters[qb][rules][0][extra][0][code]=A&filters[qb][rules][0][extra][1][code]=B'
        const restoredOrdered = parseUrlQueryState(outOfOrderQs, unprefixed.schema, unprefixed.state)
        expect(restoredOrdered.filters['qb']).toEqual({
            combinator: 'and',
            rules: [
                {
                    field: 'status',
                    operator: 'equals',
                    value: 'pending',
                    extra: [{ code: 'A' }, { code: 'B' }],
                },
                {
                    field: 'country',
                    operator: 'equals',
                    value: 'US',
                },
            ],
        })
    })

    it('omits empty QueryBuilderRuleGroup filters and keeps non-contiguous keys, non-rules records, and sort untouched', () => {
        const payload = createTablePayload({
            schema: { url_param_prefix: null },
        })

        const emptyQs = formatQueryString(
            serializeUrlQueryParams(
                {
                    ...payload.state,
                    filters: {
                        empty_root: { combinator: 'and', rules: [] },
                        empty_nested: {
                            combinator: 'or',
                            rules: [{ combinator: 'and', rules: [] }],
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
                payload.schema,
            ),
        )

        expect(emptyQs).not.toContain('empty_root')
        expect(emptyQs).not.toContain('empty_nested')
        expect(emptyQs).toContain('filters[partial][combinator]=and')
        expect(emptyQs).toContain('filters[partial][rules][0][field]=status')
        expect(emptyQs).not.toContain('filters[partial][rules][1]')

        const nonContiguous = parseUrlQueryState(
            '?filters[rules][combinator]=and' +
                '&filters[rules][rules][0][field]=status' +
                '&filters[rules][rules][2][field]=total' +
                '&filters[gapped][combinator]=and' +
                '&filters[gapped][rules][1][field]=only_one' +
                '&filters[status_map][0]=open' +
                '&filters[status_map][1]=closed' +
                '&sort[0][column]=name&sort[0][direction]=desc' +
                '&sort[1][column]=id&sort[1][direction]=asc',
            payload.schema,
            payload.state,
        )

        expect(Array.isArray((nonContiguous.filters['rules'] as { rules: unknown }).rules)).toBe(false)
        expect(nonContiguous.filters['rules']).toEqual({
            combinator: 'and',
            rules: {
                '0': { field: 'status' },
                '2': { field: 'total' },
            },
        })
        expect(Array.isArray((nonContiguous.filters['gapped'] as { rules: unknown }).rules)).toBe(false)
        expect(nonContiguous.filters['gapped']).toEqual({
            combinator: 'and',
            rules: {
                '1': { field: 'only_one' },
            },
        })
        expect(Array.isArray(nonContiguous.filters['status_map'])).toBe(false)
        expect(nonContiguous.filters['status_map']).toEqual({
            '0': 'open',
            '1': 'closed',
        })
        expect(nonContiguous.sort).toEqual([
            { column: 'name', direction: 'desc' },
            { column: 'id', direction: 'asc' },
        ])
    })

    it('round-trips sort, multi-value filters, and indexed filter_presets from Inertia indices format', () => {
        const payload = createTablePayload({
            schema: {
                url_param_prefix: 'orders',
                default_sort: [{ column: 'id', direction: 'asc' }],
            },
        })

        const qs =
            '?orders[sort][0][column]=total&orders[sort][0][direction]=desc' +
            '&orders[sort][1][column]=created_at&orders[sort][1][direction]=asc' +
            '&orders[filters][tags][]=vip&orders[filters][tags][]=urgent' +
            '&orders[filter_presets][0]=overdue&orders[filter_presets][1]=high_value'

        const restored = parseUrlQueryState(qs, payload.schema, payload.state)
        expect(restored.sort).toEqual([
            { column: 'total', direction: 'desc' },
            { column: 'created_at', direction: 'asc' },
        ])
        expect(restored.filters).toEqual({
            tags: ['vip', 'urgent'],
        })
        expect(restored.filter_presets).toEqual(['overdue', 'high_value'])

        const reserialized = formatQueryString(
            serializeUrlQueryParams(restored, payload.schema),
        )
        const reparsed = parseUrlQueryState(reserialized, payload.schema, payload.state)
        expect(reparsed.sort).toEqual(restored.sort)
        expect(reparsed.filters).toEqual(restored.filters)
        expect(reparsed.filter_presets).toEqual(restored.filter_presets)
    })
})

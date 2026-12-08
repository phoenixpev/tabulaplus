// @vitest-environment node
import { describe, expect, it } from 'vitest'
import { createTablePayload } from '../../../resources/js/testing'
import type { TableQueryState } from '../../../resources/js/types/state'
import {
    belongsToTableScope,
    formatQueryString,
    parseUrlQueryState,
    scopedKey,
    serializeUrlQueryParams,
} from '../../../resources/js/utils/urlQueryState'

function makeBaseState(overrides: Partial<TableQueryState> = {}): TableQueryState {
    return {
        page: 1,
        cursor: null,
        per_page: 15,
        sort: [{ column: 'id', direction: 'asc' }],
        search: '',
        filters: {},
        tab: null,
        filter_presets: [],
        group_by: null,
        view: null,
        mode: 'table',
        now: '2026-06-15T00:00:00Z',
        timezone: 'UTC',
        ...overrides,
    }
}

describe('utils/urlQueryState', () => {
    it('identifies table-scoped keys and builds bracket keys cleanly', () => {
        expect(belongsToTableScope('page', null)).toBe(true)
        expect(belongsToTableScope('filters[status]', null)).toBe(true)
        expect(belongsToTableScope('utm_source', null)).toBe(false)
        expect(belongsToTableScope('orders[page]', 'orders')).toBe(true)
        expect(belongsToTableScope('page', 'orders')).toBe(false)

        expect(scopedKey(null, ['search'])).toBe('search')
        expect(scopedKey('orders', ['filters', 'status'])).toBe('orders[filters][status]')
    })

    it('round-trips multi-sort, nested query-builder filters, presets, and unrelated host params', () => {
        const payload = createTablePayload({
            schema: {
                url_param_prefix: 'orders',
                default_per_page: 15,
                per_page_options: [10, 15, 25, 50],
                default_sort: [{ column: 'id', direction: 'asc' }],
                tabs: [
                    { key: 'all', label: 'All', badge_tone: 'neutral', defaults: null },
                    {
                        key: 'open',
                        label: 'Open',
                        badge_tone: 'info',
                        defaults: { view_mode: 'kanban' },
                    },
                ],
                view_modes: [
                    { key: 'table', label: 'Table', icon: null, component: 'table', default: true, props: {} },
                    { key: 'kanban', label: 'Board', icon: null, component: 'kanban', default: false, props: {} },
                ],
            },
        })

        const state = makeBaseState({
            page: 3,
            per_page: 25,
            sort: [
                { column: 'total', direction: 'desc' },
                { column: 'name', direction: 'asc' },
            ],
            search: 'acme',
            tab: 'open',
            filter_presets: ['vip', 'overdue'],
            filters: {
                qb: {
                    combinator: 'or',
                    rules: [
                        { field: 'status', operator: 'equals', value: 'paid' },
                    ],
                },
            },
            mode: 'kanban',
            date_start: '2026-06-01',
            date_end: '2026-06-30',
            date_period: 'month',
        })

        const params = serializeUrlQueryParams(state, payload.schema, '?utm_medium=cpc&orders[page]=9')
        const formatted = formatQueryString(params)

        expect(formatted).toContain('utm_medium=cpc')
        expect(formatted).not.toContain('%5B')

        const parsed = parseUrlQueryState(formatted, payload.schema, makeBaseState())
        expect(parsed.page).toBe(3)
        expect(parsed.per_page).toBe(25)
        expect(parsed.search).toBe('acme')
        expect(parsed.tab).toBe('open')
        expect(parsed.mode).toBe('kanban')
        expect(parsed.filter_presets).toEqual(['vip', 'overdue'])
        expect(parsed.sort).toEqual([
            { column: 'total', direction: 'desc' },
            { column: 'name', direction: 'asc' },
        ])
        expect(parsed.filters['qb']).toEqual({
            combinator: 'or',
            rules: [{ field: 'status', operator: 'equals', value: 'paid' }],
        })
        expect(parsed.date_start).toBe('2026-06-01')
        expect(parsed.date_end).toBe('2026-06-30')
        expect(parsed.date_period).toBe('month')
    })

    it('blocks prototype pollution keys and clamps invalid page/per_page/date_period inputs', () => {
        const payload = createTablePayload({
            schema: {
                default_per_page: 15,
                per_page_options: [10, 15, 25],
            },
        })

        const parsed = parseUrlQueryState(
            '?filters[__proto__][polluted]=yes&filters[constructor][prototype]=bad&filters[safe]=ok&page=notanumber&per_page=999&date_period=century',
            payload.schema,
            makeBaseState(),
        )

        expect(({} as Record<string, unknown>)['polluted']).toBeUndefined()
        expect(Object.prototype.hasOwnProperty.call(parsed.filters, '__proto__')).toBe(false)
        expect(Object.prototype.hasOwnProperty.call(parsed.filters, 'constructor')).toBe(false)
        expect(parsed.filters['safe']).toBe('ok')
        expect(parsed.page).toBe(1)
        expect(parsed.per_page).toBe(15)
        expect(parsed.date_period).toBeUndefined()
    })
})

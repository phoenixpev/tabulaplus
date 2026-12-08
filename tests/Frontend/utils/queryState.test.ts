// @vitest-environment node
import { describe, expect, it } from 'vitest'
import { createTablePayload } from '../../../resources/js/testing'
import { buildFlatQueryParams } from '../../../resources/js/transports/types'
import {
    appendSerializedQueryEntry,
    areSortsEqual,
    cleanFilterMap,
    cloneQueryState,
    isEmptyFilterValue,
    resetFingerprint,
    toNonPaginatedQueryState,
} from '../../../resources/js/utils/queryState'
import { serializeUrlQueryParams } from '../../../resources/js/utils/urlQueryState'
import type { TableQueryState } from '../../../resources/js/types/state'

function makeState(overrides: Partial<TableQueryState> = {}): TableQueryState {
    return {
        page: 2,
        cursor: null,
        per_page: 25,
        sort: [{ column: 'name', direction: 'asc' }],
        search: 'alice',
        filters: {},
        tab: null,
        filter_presets: [],
        group_by: null,
        view: null,
        mode: 'table',
        now: '2026-06-15T12:00:00Z',
        timezone: 'UTC',
        ...overrides,
    }
}

describe('utils/queryState', () => {
    it('recognizes nested empty QueryBuilder rules recursively alongside scalar, array, and range empties', () => {
        expect(isEmptyFilterValue(null)).toBe(true)
        expect(isEmptyFilterValue(undefined)).toBe(true)
        expect(isEmptyFilterValue('')).toBe(true)
        expect(isEmptyFilterValue(false)).toBe(false)
        expect(isEmptyFilterValue(0)).toBe(false)
        expect(isEmptyFilterValue([])).toBe(true)
        expect(isEmptyFilterValue(['', null, undefined])).toBe(true)
        expect(isEmptyFilterValue(['active'])).toBe(false)

        expect(isEmptyFilterValue({ from: '', to: null })).toBe(true)
        expect(isEmptyFilterValue({ min: null, max: '' })).toBe(true)
        expect(isEmptyFilterValue({ min: 0, max: '' })).toBe(false)
        expect(isEmptyFilterValue({ op: '', count: '' })).toBe(true)
        expect(isEmptyFilterValue({ op: 'gte', count: 3 })).toBe(false)
        expect(isEmptyFilterValue({ preset: '' })).toBe(true)
        expect(isEmptyFilterValue({ preset: 'this_month' })).toBe(false)

        const nestedEmptyQb = {
            combinator: 'and',
            rules: [
                {
                    combinator: 'or',
                    rules: [
                        { combinator: 'and', rules: [] },
                    ],
                },
            ],
        }
        expect(isEmptyFilterValue(nestedEmptyQb)).toBe(true)

        const nestedPopulatedQb = {
            combinator: 'and',
            rules: [
                { combinator: 'or', rules: [] },
                {
                    combinator: 'or',
                    rules: [{ field: 'status', operator: 'equals', value: 'paid' }],
                },
            ],
        }
        expect(isEmptyFilterValue(nestedPopulatedQb)).toBe(false)
    })

    it('drops nested empty filters consistently across cleanFilterMap, flat params, and URL serialization', () => {
        const payload = createTablePayload()
        const nestedEmptyQb = {
            combinator: 'and' as const,
            rules: [
                {
                    combinator: 'or' as const,
                    rules: [],
                },
            ],
        }
        const state = makeState({
            filters: {
                query: nestedEmptyQb,
                range: { min: '', max: '' },
                status: 'open',
            },
        })

        expect(cleanFilterMap(state.filters)).toEqual({ status: 'open' })

        const flat = buildFlatQueryParams(state)
        expect(flat.has('filters[status]')).toBe(true)
        expect(Array.from(flat.keys()).some((k) => k.startsWith('filters[query]'))).toBe(false)
        expect(Array.from(flat.keys()).some((k) => k.startsWith('filters[range]'))).toBe(false)

        const urlParams = serializeUrlQueryParams(state, payload.schema)
        expect(urlParams.get('filters[status]')).toBe('open')
        expect(Array.from(urlParams.keys()).some((k) => k.startsWith('filters[query]'))).toBe(false)
    })

    it('clones query state cleanly without sharing sort, filter map, or preset arrays', () => {
        const original = makeState({
            filters: {
                status: 'open',
            },
            filter_presets: ['vip'],
        })

        const cloned = cloneQueryState(original)
        expect(cloned).toEqual(original)

        cloned.sort.push({ column: 'id', direction: 'desc' })
        cloned.filter_presets.push('recent')
        cloned.filters['extra'] = 'new'
        delete cloned.filters['status']

        expect(original.sort).toHaveLength(1)
        expect(original.filter_presets).toEqual(['vip'])
        expect(original.filters).toEqual({ status: 'open' })
    })

    it('compares sort arrays and builds non-paginated state and reset fingerprints', () => {
        expect(
            areSortsEqual(
                [{ column: 'id', direction: 'asc' }],
                [{ column: 'id', direction: 'asc' }],
            ),
        ).toBe(true)
        expect(
            areSortsEqual(
                [{ column: 'id', direction: 'asc' }],
                [{ column: 'id', direction: 'desc' }],
            ),
        ).toBe(false)
        expect(areSortsEqual([], [{ column: 'id', direction: 'asc' }])).toBe(false)

        const base = makeState({ page: 5, cursor: 'abc', per_page: 50 })
        const nonPaginated = toNonPaginatedQueryState(base)
        expect('page' in nonPaginated).toBe(false)
        expect('cursor' in nonPaginated).toBe(false)
        expect('per_page' in nonPaginated).toBe(false)
        expect(nonPaginated.search).toBe('alice')

        const params = new URLSearchParams()
        appendSerializedQueryEntry(params, 'filters[qb]', {
            combinator: 'and',
            rules: [{ field: 'status', operator: 'in', value: ['open', 'pending'] }],
        })
        expect(params.get('filters[qb][combinator]')).toBe('and')
        expect(params.get('filters[qb][rules][0][field]')).toBe('status')
        expect(params.getAll('filters[qb][rules][0][value][]')).toEqual(['open', 'pending'])

        const fpA = resetFingerprint(makeState({ page: 1 }))
        const fpB = resetFingerprint(makeState({ page: 9, cursor: 'next' }))
        const fpC = resetFingerprint(makeState({ page: 1, search: 'bob' }))
        expect(fpA).toBe(fpB)
        expect(fpA).not.toBe(fpC)
    })
})

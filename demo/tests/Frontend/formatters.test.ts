import { describe, expect, it } from 'vitest'
import {
    buildBrowserOrdersSearchParams,
    buildOrdersSearchParams,
    ordersQueryKey,
} from '@/api/orders'
import type { OrdersQueryState } from '@/types/orders'
import {
    formatCurrencyCents,
    formatInteger,
    formatOrderCategory,
    formatOrderDate,
    formatOrderDateTime,
    formatOrderStatus,
} from '@/utils/formatters'

describe('formatters', () => {
    it('formats USD cents into currency strings without floating-point drift', () => {
        expect(formatCurrencyCents(0)).toBe('$0.00')
        expect(formatCurrencyCents(5)).toBe('$0.05')
        expect(formatCurrencyCents(42000)).toBe('$420.00')
        expect(formatCurrencyCents(1234567)).toBe('$12,345.67')
    })

    it('formats integer counts with US thousands separators', () => {
        expect(formatInteger(0)).toBe('0')
        expect(formatInteger(1250)).toBe('1,250')
    })

    it('formats ISO-8601 timestamps in UTC and falls back safely on invalid input', () => {
        expect(formatOrderDate('2026-11-15T14:30:00+00:00')).toBe('Nov 15, 2026')
        expect(formatOrderDateTime('2026-11-15T14:30:00+00:00')).toContain('Nov 15, 2026')
        expect(formatOrderDateTime('2026-11-15T14:30:00+00:00')).toContain('UTC')
        expect(formatOrderDate('not-a-date')).toBe('not-a-date')
    })

    it('maps order categories and statuses to display labels', () => {
        expect(formatOrderCategory('electronics')).toBe('Electronics')
        expect(formatOrderCategory('software')).toBe('Software')
        expect(formatOrderCategory('furniture')).toBe('Furniture')
        expect(formatOrderCategory('services')).toBe('Services')

        expect(formatOrderStatus('pending')).toBe('Pending')
        expect(formatOrderStatus('processing')).toBe('Processing')
        expect(formatOrderStatus('completed')).toBe('Completed')
        expect(formatOrderStatus('cancelled')).toBe('Cancelled')
    })
})

describe('orders query helpers', () => {
    const baseQuery: OrdersQueryState = {
        page: 1,
        per_page: 10,
        sort: 'ordered_at',
        direction: 'desc',
        search: '',
        status: '',
        category: '',
    }

    it('builds stable query keys matching exact query parameters', () => {
        expect(ordersQueryKey(baseQuery)).toEqual(['orders', baseQuery])
    })

    it('serializes API search params while omitting empty filters and trimming search', () => {
        const defaultParams = buildOrdersSearchParams(baseQuery)
        expect(defaultParams.toString()).toBe('page=1&per_page=10&sort=ordered_at&direction=desc')

        const filteredParams = buildOrdersSearchParams({
            page: 2,
            per_page: 25,
            sort: 'amount_cents',
            direction: 'asc',
            search: '  elena  ',
            status: 'completed',
            category: 'electronics',
        })
        expect(filteredParams.toString()).toBe(
            'page=2&per_page=25&sort=amount_cents&direction=asc&search=elena&status=completed&category=electronics',
        )
    })

    it('serializes only non-default parameters for browser URL synchronization', () => {
        expect(buildBrowserOrdersSearchParams(baseQuery).toString()).toBe('')

        const modified = buildBrowserOrdersSearchParams({
            page: 3,
            per_page: 25,
            sort: 'customer_name',
            direction: 'asc',
            search: 'nord',
            status: 'processing',
            category: '',
        })
        expect(modified.toString()).toBe(
            'page=3&per_page=25&sort=customer_name&direction=asc&search=nord&status=processing',
        )
    })
})

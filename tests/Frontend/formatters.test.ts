import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import DateCell from '../../resources/js/cells/DateCell.vue'
import MoneyCell from '../../resources/js/cells/MoneyCell.vue'
import {
    formatDate,
    formatMoney,
    formatNumber,
    getCurrencyExponent,
    translate,
} from '../../resources/js/formatters'
import { TabulaPlugin } from '../../resources/js/plugin'
import {
    createColumnSchema,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import type { TabulaPluginOptions } from '../../resources/js/types/components'

describe('formatters', () => {
    it('resolves ISO-4217 minor unit exponents accurately', () => {
        expect(getCurrencyExponent('USD')).toBe(2)
        expect(getCurrencyExponent('eur')).toBe(2)
        expect(getCurrencyExponent(' jpy ')).toBe(0)
        expect(getCurrencyExponent('KRW')).toBe(0)
        expect(getCurrencyExponent('VND')).toBe(0)
        expect(getCurrencyExponent('KWD')).toBe(3)
        expect(getCurrencyExponent('BHD')).toBe(3)
        expect(getCurrencyExponent('CLF')).toBe(4)
    })

    it('formats numbers with locale, decimals, affixes, and empty fallbacks', () => {
        expect(formatNumber(12345.678, { locale: 'en-US', decimals: 2 })).toBe('12,345.68')
        expect(formatNumber(1234.5, { locale: 'de-DE', decimals: 1 })).toBe('1.234,5')
        expect(formatNumber(42, { locale: 'en-US', prefix: '~', suffix: ' items' })).toBe(
            '~42 items',
        )
        expect(formatNumber(null, { emptyText: 'N/A' })).toBe('N/A')
        expect(formatNumber(undefined)).toBe('—')
        expect(formatNumber('')).toBe('—')
        expect(formatNumber('not-a-number')).toBe('not-a-number')
    })

    it('formats multi-currency amounts using minor unit scaling and respects inCents', () => {
        expect(formatMoney(1299, 'USD', { locale: 'en-US' })).toBe('$12.99')
        expect(formatMoney(1500, 'JPY', { locale: 'en-US' })).toBe('¥1,500')

        const kwd = formatMoney(12345, 'KWD', { locale: 'en-US' })
        expect(kwd).toContain('12.345')
        expect(kwd).toMatch(/KWD/)

        const eurDe = formatMoney(1299, 'EUR', { locale: 'de-DE' })
        expect(eurDe).toContain('12,99')
        expect(eurDe).toContain('€')

        expect(formatMoney(12.99, 'USD', { locale: 'en-US', inCents: false })).toBe('$12.99')
        expect(formatMoney(null, 'USD', { emptyText: 'Free' })).toBe('Free')

        expect(formatMoney(1500, 'UNKNOWN', { locale: 'en-US', inCents: true })).toBe('UNKNOWN 15.00')
        expect(formatMoney(15.5, 'unknown', { locale: 'en-US', inCents: false })).toBe('UNKNOWN 15.50')
        expect(formatMoney(2500, 'USDT', { locale: 'en-US', inCents: true })).toBe('USDT 25.00')
        expect(formatMoney(1299, '   ', { locale: 'en-US', inCents: true })).toBe('$12.99')
    })

    it('formats dates, datetimes, and relative times with timezone awareness', () => {
        const utcDate = formatDate('2026-01-15T03:00:00Z', {
            locale: 'en-US',
            timezone: 'UTC',
            format: 'date',
        })
        const nyDate = formatDate('2026-01-15T03:00:00Z', {
            locale: 'en-US',
            timezone: 'America/New_York',
            format: 'date',
        })
        expect(utcDate).toContain('Jan 15, 2026')
        expect(nyDate).toContain('Jan 14, 2026')

        const dt = formatDate('2026-01-15T14:30:00Z', {
            locale: 'en-US',
            timezone: 'UTC',
            format: 'datetime',
        })
        expect(dt).toContain('Jan 15, 2026')
        expect(dt).toMatch(/02:30|14:30/)

        const referenceNow = new Date('2026-01-15T12:00:00Z')
        expect(
            formatDate('2026-01-15T11:59:30Z', {
                locale: 'en',
                format: 'relative',
                now: referenceNow,
            }),
        ).toBe('30 seconds ago')
        expect(
            formatDate('2026-01-15T10:00:00Z', {
                locale: 'en',
                format: 'relative',
                now: referenceNow,
            }),
        ).toBe('2 hours ago')
        expect(
            formatDate('2026-01-18T12:00:00Z', {
                locale: 'en',
                format: 'relative',
                now: referenceNow,
            }),
        ).toBe('in 3 days')

        expect(formatDate(null, { emptyText: 'Unscheduled' })).toBe('Unscheduled')
        expect(formatDate('invalid-date')).toBe('invalid-date')
    })

    it('resolves translations in plugin > schema.i18n > default > raw key order', () => {
        const payload = createTablePayload({
            schema: {
                i18n: {
                    pagination: {
                        showing: 'Items :from-:to of :total',
                    },
                    'custom.flat': 'Flat value :name',
                },
            },
        })

        expect(
            translate(payload.schema, undefined, 'pagination.showing', {
                from: 1,
                to: 10,
                total: 50,
            }),
        ).toBe('Items 1-10 of 50')

        expect(
            translate(payload.schema, undefined, 'custom.flat', { name: 'Orders' }),
        ).toBe('Flat value Orders')

        expect(
            translate(
                payload.schema,
                (key, params) =>
                    key === 'pagination.showing' ? `Plugin ${params?.['total']}` : key,
                'pagination.showing',
                { from: 1, to: 10, total: 50 },
            ),
        ).toBe('Plugin 50')

        expect(translate(null, undefined, 'pagination.next')).toBe('Next')
        expect(translate(null, undefined, 'missing.key')).toBe('missing.key')
    })

    it('supports custom TabulaPlugin formatter overrides inside mounted cells', () => {
        const moneyColumn = createColumnSchema({
            key: 'total',
            label: 'Total',
            component: { name: 'tabula:money', props: { currency: 'USD' }, interactions: [] },
        })
        const dateColumn = createColumnSchema({
            key: 'created_at',
            label: 'Created',
            component: { name: 'tabula:date', props: { format: 'date' }, interactions: [] },
        })
        const row = createTableRow({
            _key: '1',
            cells: { total: 5000, created_at: '2026-03-01T10:00:00Z' },
        })
        const noopInvoke = async () => ({
            ok: true,
            status: 'success' as const,
            refresh: 'none' as const,
            meta: {},
        })

        const moneyPluginOptions: TabulaPluginOptions = {
            formatters: {
                money: (amount, currency) => `CUSTOM ${currency} ${amount}`,
            },
        }

        const moneyWrapper = mount(MoneyCell, {
            props: {
                value: 5000,
                row,
                column: moneyColumn,
                componentProps: { currency: 'USD' },
                allowedInteractions: [],
                isBusy: false,
                error: null,
                invoke: noopInvoke,
            },
            global: {
                plugins: [[TabulaPlugin, moneyPluginOptions]],
            },
        })

        expect(moneyWrapper.text()).toBe('CUSTOM USD 5000')
        moneyWrapper.unmount()

        const datePluginOptions: TabulaPluginOptions = {
            formatters: {
                date: (value) => `DATE[${String(value)}]`,
            },
        }

        const dateWrapper = mount(DateCell, {
            props: {
                value: '2026-03-01T10:00:00Z',
                row,
                column: dateColumn,
                componentProps: { format: 'date' },
                allowedInteractions: [],
                isBusy: false,
                error: null,
                invoke: noopInvoke,
            },
            global: {
                plugins: [[TabulaPlugin, datePluginOptions]],
            },
        })

        expect(dateWrapper.find('time').text()).toBe('DATE[2026-03-01T10:00:00Z]')
        dateWrapper.unmount()
    })
})

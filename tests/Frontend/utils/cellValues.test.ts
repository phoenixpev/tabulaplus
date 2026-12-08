// @vitest-environment node
import { describe, expect, it } from 'vitest'
import { createColumnSchema, createTableRow } from '../../../resources/js/testing'
import {
    isTruthyCellValue,
    resolveMoneyCurrency,
    toDateInputString,
} from '../../../resources/js/utils/cellValues'

describe('utils/cellValues', () => {
    it('normalizes boolean, numeric, and string truthy/falsy cell values uniformly', () => {
        expect(isTruthyCellValue(true)).toBe(true)
        expect(isTruthyCellValue(1)).toBe(true)
        expect(isTruthyCellValue(-1)).toBe(true)
        expect(isTruthyCellValue('1')).toBe(true)
        expect(isTruthyCellValue('true')).toBe(true)
        expect(isTruthyCellValue('TRUE')).toBe(true)
        expect(isTruthyCellValue('yes')).toBe(true)
        expect(isTruthyCellValue('Yes')).toBe(true)

        expect(isTruthyCellValue(false)).toBe(false)
        expect(isTruthyCellValue(0)).toBe(false)
        expect(isTruthyCellValue('0')).toBe(false)
        expect(isTruthyCellValue('false')).toBe(false)
        expect(isTruthyCellValue('no')).toBe(false)
        expect(isTruthyCellValue('')).toBe(false)
        expect(isTruthyCellValue(null)).toBe(false)
        expect(isTruthyCellValue(undefined)).toBe(false)
    })

    it('resolves money currency in exact precedence: row _component_props > currency_column cell > componentProps.currency > USD', () => {
        const col = createColumnSchema({ key: 'amount' })
        const rowWithAll = createTableRow({
            _key: '1',
            cells: { amount: 1000, currency_code: 'jpy' },
            _component_props: { amount: { currency: 'gbp' } },
        })
        expect(
            resolveMoneyCurrency(rowWithAll, col, { currency_column: 'currency_code', currency: 'eur' }),
        ).toBe('GBP')

        const rowWithCellCol = createTableRow({
            _key: '2',
            cells: { amount: 1000, currency_code: 'eur' },
        })
        expect(
            resolveMoneyCurrency(rowWithCellCol, col, {
                currency_column: 'currency_code',
                currency: 'cad',
            }),
        ).toBe('EUR')

        const rowWithFallbackCol = createTableRow({
            _key: '3',
            cells: { amount: 1000, currency_code: '' },
        })
        expect(
            resolveMoneyCurrency(rowWithFallbackCol, col, {
                currency_column: 'currency_code',
                currency: ' cad ',
            }),
        ).toBe('CAD')

        expect(resolveMoneyCurrency(rowWithFallbackCol, col, {})).toBe('USD')
    })

    it('formats date and datetime values to HTML input strings in target timezone', () => {
        expect(toDateInputString(null, false, 'UTC')).toBe('')
        expect(toDateInputString('', true, 'UTC')).toBe('')
        expect(toDateInputString('2026-06-15', false, 'UTC')).toBe('2026-06-15')
        expect(toDateInputString('2026-06-15T14:30', true, 'UTC')).toBe('2026-06-15T14:30')
        expect(toDateInputString('2026-06-15T14:30:00Z', true, 'UTC')).toBe('2026-06-15T14:30')
        expect(toDateInputString('2026-06-15T14:30:00Z', false, 'UTC')).toBe('2026-06-15')
        expect(toDateInputString('not-a-date', false, 'UTC')).toBe('')
    })
})

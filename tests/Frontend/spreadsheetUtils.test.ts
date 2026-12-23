import { computed, effectScope, shallowRef } from 'vue'
import { describe, expect, it, vi } from 'vitest'
import { useGridRangeSelection } from '../../resources/js/composables/useGridRangeSelection'
import { useSpreadsheetEditing } from '../../resources/js/composables/useSpreadsheetEditing'
import { createColumnSchema, createTablePayload, createTableRow } from '../../resources/js/testing'
import type { DirtyCellChange, StageCellChangeOptions } from '../../resources/js/types/components'
import type { ColumnSchema, TableSchema } from '../../resources/js/types/schema'
import type { TableRow } from '../../resources/js/types/wire'
import {
    MAX_SAFE_REGEX_LENGTH,
    applyCellReplacement,
    coerceCellInput,
    detectFillSeries,
    findCellMatches,
    isCellEditableForRow,
    normalizeCellRange,
    parseTsvClipboard,
    serializeRangeToTsv,
    serializeTsv,
    serializeTsvCell,
    validateSafeRegex,
} from '../../resources/js/utils/spreadsheet'

function makeSchema(columns: ColumnSchema[], overrides?: Partial<TableSchema>): TableSchema {
    const base = createTablePayload().schema
    return {
        ...base,
        locale: 'en-US',
        timezone: 'UTC',
        columns,
        capabilities: {
            ...base.capabilities,
            component_interactions: true,
            batch_cell_editing: true,
            range_selection: true,
            fill_handle: true,
            multi_cell_paste: true,
            find_replace: true,
            find_replace_edit: true,
        },
        batch_editing: {
            max_changes_per_batch: 200,
            transactional: true,
        },
        ...overrides,
    }
}

function makeDirtyEntry(
    rowKey: string,
    column: string,
    value: unknown,
    originalValue: unknown,
): DirtyCellChange {
    return {
        rowKey,
        column,
        interaction: 'update',
        value,
        originalValue,
        payload: { value },
        version: 'v1',
        source: 'user',
    }
}

describe('spreadsheet TSV RFC-4180 parse & serialize', () => {
    it('parses basic tab-delimited rows with LF and CRLF', () => {
        expect(parseTsvClipboard('a\tb\nc\td')).toEqual([
            ['a', 'b'],
            ['c', 'd'],
        ])
        expect(parseTsvClipboard('a\tb\r\nc\td\r\n')).toEqual([
            ['a', 'b'],
            ['c', 'd'],
        ])
    })

    it('preserves quoted multiline cells, escaped quotes, and embedded tabs', () => {
        const raw = '"Line 1\nLine 2\r\nLine 3"\t"He said ""hello"""\t"a\tb"\r\nplain\tvalue\tend\r\n'
        expect(parseTsvClipboard(raw)).toEqual([
            ['Line 1\nLine 2\r\nLine 3', 'He said "hello"', 'a\tb'],
            ['plain', 'value', 'end'],
        ])
    })

    it('strips trailing empty lines while keeping middle empty rows and explicit tab blanks', () => {
        expect(parseTsvClipboard('')).toEqual([])
        expect(parseTsvClipboard('\r\n')).toEqual([])
        expect(parseTsvClipboard('a\tb\n\n\n')).toEqual([['a', 'b']])
        expect(parseTsvClipboard('a\n\nb\n')).toEqual([['a'], [''], ['b']])
        expect(parseTsvClipboard('a\tb\n\t\n')).toEqual([
            ['a', 'b'],
            ['', ''],
        ])
    })

    it('round-trips arbitrary matrices through serializeTsv and serializeTsvCell', () => {
        expect(serializeTsvCell('simple')).toBe('simple')
        expect(serializeTsvCell('has\ttab')).toBe('"has\ttab"')
        expect(serializeTsvCell('has\nnewline')).toBe('"has\nnewline"')
        expect(serializeTsvCell('say "hi"')).toBe('"say ""hi"""')

        const matrix = [
            ['Name', 'Notes', 'Quote'],
            ['Alice', 'Line 1\nLine 2', 'Said "ok"\tnow'],
            ['Bob', '', 'Plain'],
        ]
        expect(parseTsvClipboard(serializeTsv(matrix, '\r\n'))).toEqual(matrix)
    })
})

describe('serializeRangeToTsv masked zero-leak invariant', () => {
    it('never leaks unmasked plaintext or tampered dirty values for tabula:masked-text columns', () => {
        const nameCol = createColumnSchema({
            key: 'name',
            label: 'Name',
            component: { name: 'tabula:editable-text', props: {}, interactions: [{ name: 'update' }] },
        })
        const ssnCol = createColumnSchema({
            key: 'ssn',
            label: 'SSN',
            component: {
                name: 'tabula:masked-text',
                props: { revealable: true, empty_text: '—' },
                interactions: [{ name: 'break_glass_reveal' }],
            },
        })
        const notesCol = createColumnSchema({
            key: 'notes',
            label: 'Notes',
            component: { name: 'tabula:editable-text', props: {}, interactions: [{ name: 'update' }] },
        })
        const schema = makeSchema([nameCol, ssnCol, notesCol])

        const rows: TableRow[] = [
            createTableRow({
                _key: 'r1',
                cells: { name: 'Alice', ssn: '•••-••-6789', notes: 'First\nSecond' },
            }),
            createTableRow({
                _key: 'r2',
                cells: { name: 'Bob', ssn: null, notes: '' },
            }),
        ]

        const dirtyCells = new Map<string, DirtyCellChange>([
            ['r1:name', makeDirtyEntry('r1', 'name', 'Alice Updated', 'Alice')],
            // Simulated tampered dirty entry trying to inject unmasked SSN plaintext:
            ['r1:ssn', makeDirtyEntry('r1', 'ssn', '123-45-6789', '•••-••-6789')],
        ])

        const range = normalizeCellRange(
            { rowKey: 'r1', colKey: 'name' },
            { rowKey: 'r2', colKey: 'notes' },
            ['r1', 'r2'],
            ['name', 'ssn', 'notes'],
        )!

        const tsv = serializeRangeToTsv(rows, [nameCol, ssnCol, notesCol], range, schema, dirtyCells)

        expect(tsv).not.toContain('123-45-6789')
        expect(tsv).toBe('Alice Updated\t•••-••-6789\t"First\nSecond"\nBob\t—\t')
    })
})

describe('detectFillSeries', () => {
    const numberCol = createColumnSchema({
        key: 'qty',
        label: 'Qty',
        component: { name: 'tabula:editable-number', props: {}, interactions: [{ name: 'update' }] },
    })
    const moneyCol = createColumnSchema({
        key: 'amount',
        label: 'Amount',
        component: {
            name: 'tabula:editable-money',
            props: { currency: 'USD', in_cents: true },
            interactions: [{ name: 'update' }],
        },
    })
    const dateCol = createColumnSchema({
        key: 'due_date',
        label: 'Due',
        component: { name: 'tabula:editable-date', props: {}, interactions: [{ name: 'update' }] },
    })
    const textCol = createColumnSchema({
        key: 'label',
        label: 'Label',
        component: { name: 'tabula:editable-text', props: {}, interactions: [{ name: 'update' }] },
    })
    const selectCol = createColumnSchema({
        key: 'tier',
        label: 'Tier',
        component: {
            name: 'tabula:select',
            props: {
                multiple: true,
                options: [
                    { value: '1', label: 'Tier 1' },
                    { value: '2', label: 'Tier 2' },
                ],
            },
            interactions: [{ name: 'update' }],
        },
    })

    it('repeats a single seed value', () => {
        const series = detectFillSeries([42], numberCol)
        expect(series.kind).toBe('repeat')
        expect(series.generate(1)).toBe(42)
        expect(series.generate(3)).toBe(42)
    })

    it('extrapolates linear numeric progressions including decimals, negatives, and integer money cents', () => {
        const intSeries = detectFillSeries([100, 200, 300], numberCol)
        expect(intSeries.kind).toBe('linear_number')
        expect(intSeries.generate(1)).toBe(400)
        expect(intSeries.generate(2)).toBe(500)
        expect(intSeries.generate(-3)).toBe(0)

        const decSeries = detectFillSeries([0.1, 0.2], numberCol)
        expect(decSeries.kind).toBe('linear_number')
        expect(decSeries.generate(1)).toBe(0.3)
        expect(decSeries.generate(2)).toBe(0.4)

        const moneySeries = detectFillSeries([1000, 1500], moneyCol)
        expect(moneySeries.kind).toBe('linear_number')
        expect(moneySeries.generate(1)).toBe(2000)
    })

    it('extrapolates linear ISO date and datetime progressions preserving format across leap years', () => {
        const leapSeries = detectFillSeries(['2024-02-28', '2024-02-29'], dateCol)
        expect(leapSeries.kind).toBe('linear_date')
        expect(leapSeries.generate(1)).toBe('2024-03-01')
        expect(leapSeries.generate(2)).toBe('2024-03-02')

        const weeklySeries = detectFillSeries(['2026-01-01', '2026-01-08'], dateCol)
        expect(weeklySeries.generate(1)).toBe('2026-01-15')

        const dtSeries = detectFillSeries(['2026-05-01T09:00', '2026-05-02T09:00'], dateCol)
        expect(dtSeries.kind).toBe('linear_date')
        expect(dtSeries.generate(1)).toBe('2026-05-03T09:00')
    })

    it('falls back to safe cyclic repeat for non-linear numbers, text, and select columns', () => {
        const nonLinear = detectFillSeries([1, 2, 4], numberCol)
        expect(nonLinear.kind).toBe('repeat')
        expect(nonLinear.generate(1)).toBe(1)
        expect(nonLinear.generate(2)).toBe(2)
        expect(nonLinear.generate(3)).toBe(4)
        expect(nonLinear.generate(4)).toBe(1)

        const textSeries = detectFillSeries(['Alpha', 'Beta'], textCol)
        expect(textSeries.kind).toBe('repeat')
        expect(textSeries.generate(1)).toBe('Alpha')
        expect(textSeries.generate(2)).toBe('Beta')
        expect(textSeries.generate(3)).toBe('Alpha')

        // Discrete select columns must cycle instead of treating codes '1','2' as math.
        const selectSeries = detectFillSeries(['1', '2'], selectCol)
        expect(selectSeries.kind).toBe('repeat')
        expect(selectSeries.generate(1)).toBe('1')
        expect(selectSeries.generate(2)).toBe('2')

        // Clones array values so multi-select cells never share mutable references.
        const multiSeries = detectFillSeries([['1', '2']], selectCol)
        const first = multiSeries.generate(1) as string[]
        const second = multiSeries.generate(2) as string[]
        first.push('mutated')
        expect(second).toEqual(['1', '2'])
    })
})

describe('coerceCellInput & isCellEditableForRow', () => {
    const textCol = createColumnSchema({
        key: 'title',
        label: 'Title',
        component: {
            name: 'tabula:editable-text',
            props: { nullable: true },
            interactions: [{ name: 'update' }],
        },
    })
    const numCol = createColumnSchema({
        key: 'count',
        label: 'Count',
        component: { name: 'tabula:editable-number', props: {}, interactions: [{ name: 'update' }] },
    })
    const usdCol = createColumnSchema({
        key: 'total',
        label: 'Total',
        component: {
            name: 'tabula:editable-money',
            props: { currency: 'USD', in_cents: true },
            interactions: [{ name: 'update' }],
        },
    })
    const multiCurrencyCol = createColumnSchema({
        key: 'amount',
        label: 'Amount',
        component: {
            name: 'tabula:editable-money',
            props: { currency: 'USD', currency_column: 'currency', in_cents: true },
            interactions: [{ name: 'update' }],
        },
    })
    const majorMoneyCol = createColumnSchema({
        key: 'major',
        label: 'Major',
        component: {
            name: 'tabula:editable-money',
            props: { currency: 'USD', in_cents: false },
            interactions: [{ name: 'update' }],
        },
    })
    const dateCol = createColumnSchema({
        key: 'date',
        label: 'Date',
        component: { name: 'tabula:editable-date', props: {}, interactions: [{ name: 'update' }] },
    })
    const dtCol = createColumnSchema({
        key: 'scheduled_at',
        label: 'Scheduled',
        component: {
            name: 'tabula:editable-date',
            props: { with_time: true },
            interactions: [{ name: 'update' }],
        },
    })
    const boolCol = createColumnSchema({
        key: 'active',
        label: 'Active',
        component: {
            name: 'tabula:checkbox',
            props: { true_label: 'Enabled', false_label: 'Disabled' },
            interactions: [{ name: 'toggle' }],
        },
    })
    const selectCol = createColumnSchema({
        key: 'status',
        label: 'Status',
        component: {
            name: 'tabula:select',
            props: {
                nullable: true,
                options: [
                    { value: 'open', label: 'Open Case' },
                    { value: 'closed', label: 'Closed Case' },
                ],
            },
            interactions: [{ name: 'update' }],
        },
    })
    const multiSelectCol = createColumnSchema({
        key: 'tags',
        label: 'Tags',
        component: {
            name: 'tabula:select',
            props: {
                multiple: true,
                options: [
                    { value: 'vip', label: 'VIP' },
                    { value: 'urgent', label: 'Urgent' },
                ],
            },
            interactions: [{ name: 'update' }],
        },
    })
    const maskedCol = createColumnSchema({
        key: 'ssn',
        label: 'SSN',
        component: {
            name: 'tabula:masked-text',
            props: {},
            interactions: [{ name: 'break_glass_reveal' }],
        },
    })
    const readonlyCol = createColumnSchema({
        key: 'id',
        label: 'ID',
        component: { name: 'tabula:text', props: {}, interactions: [] },
    })

    const schema = makeSchema([
        textCol,
        numCol,
        usdCol,
        multiCurrencyCol,
        majorMoneyCol,
        dateCol,
        dtCol,
        boolCol,
        selectCol,
        multiSelectCol,
        maskedCol,
        readonlyCol,
    ])
    const baseRow = createTableRow({ _key: 'r1', cells: { currency: 'USD' } })

    it('coerces text, numbers, booleans, dates, and select options cleanly', () => {
        expect(coerceCellInput('hello\nworld', textCol, baseRow, schema)).toEqual({
            ok: true,
            value: 'hello\nworld',
            interaction: 'update',
        })
        expect(coerceCellInput('   ', textCol, baseRow, schema)).toEqual({
            ok: true,
            value: null,
            interaction: 'update',
        })

        expect(coerceCellInput('1,234.56', numCol, baseRow, schema)).toEqual({
            ok: true,
            value: 1234.56,
            interaction: 'update',
        })
        expect(coerceCellInput('not-a-number', numCol, baseRow, schema)).toEqual({
            ok: false,
            reason: 'invalid_coercion',
        })

        expect(coerceCellInput('2026-04-15', dateCol, baseRow, schema)).toEqual({
            ok: true,
            value: '2026-04-15',
            interaction: 'update',
        })
        expect(coerceCellInput('2026/04/15', dateCol, baseRow, schema)).toEqual({
            ok: true,
            value: '2026-04-15',
            interaction: 'update',
        })
        expect(coerceCellInput('2026-02-30', dateCol, baseRow, schema)).toEqual({
            ok: false,
            reason: 'invalid_coercion',
        })
        expect(coerceCellInput('123', dateCol, baseRow, schema)).toEqual({
            ok: false,
            reason: 'invalid_coercion',
        })
        expect(coerceCellInput('2026-04-15 14:30', dtCol, baseRow, schema)).toEqual({
            ok: true,
            value: '2026-04-15T14:30',
            interaction: 'update',
        })

        expect(coerceCellInput('Enabled', boolCol, baseRow, schema)).toEqual({
            ok: true,
            value: true,
            interaction: 'toggle',
        })
        expect(coerceCellInput('disabled', boolCol, baseRow, schema)).toEqual({
            ok: true,
            value: false,
            interaction: 'toggle',
        })
        expect(coerceCellInput('', boolCol, baseRow, schema)).toEqual({
            ok: false,
            reason: 'invalid_coercion',
        })

        expect(coerceCellInput('open case', selectCol, baseRow, schema)).toEqual({
            ok: true,
            value: 'open',
            interaction: 'update',
        })
        expect(coerceCellInput('unknown', selectCol, baseRow, schema)).toEqual({
            ok: false,
            reason: 'invalid_coercion',
        })
        expect(coerceCellInput('VIP, urgent', multiSelectCol, baseRow, schema)).toEqual({
            ok: true,
            value: ['vip', 'urgent'],
            interaction: 'update',
        })
    })

    it('respects in_cents and ISO-4217 currency exponents (USD, JPY, UYI, KWD)', () => {
        expect(coerceCellInput('$1,250.50', usdCol, baseRow, schema)).toEqual({
            ok: true,
            value: 125050,
            interaction: 'update',
        })
        expect(coerceCellInput('($42.10)', usdCol, baseRow, schema)).toEqual({
            ok: true,
            value: -4210,
            interaction: 'update',
        })
        expect(coerceCellInput('1.250,50', usdCol, baseRow, schema)).toEqual({
            ok: true,
            value: 125050,
            interaction: 'update',
        })
        expect(coerceCellInput('1.250.000', usdCol, baseRow, schema)).toEqual({
            ok: true,
            value: 125000000,
            interaction: 'update',
        })
        expect(coerceCellInput('12,50', usdCol, baseRow, schema)).toEqual({
            ok: true,
            value: 1250,
            interaction: 'update',
        })
        expect(coerceCellInput('$1,250.50', majorMoneyCol, baseRow, schema)).toEqual({
            ok: true,
            value: 1250.5,
            interaction: 'update',
        })

        const jpyRow = createTableRow({ _key: 'r-jpy', cells: { currency: 'JPY' } })
        expect(coerceCellInput('¥1,500', multiCurrencyCol, jpyRow, schema)).toEqual({
            ok: true,
            value: 1500,
            interaction: 'update',
        })
        expect(coerceCellInput('12.50', multiCurrencyCol, jpyRow, schema)).toEqual({
            ok: false,
            reason: 'invalid_coercion',
        })

        const uyiRow = createTableRow({ _key: 'r-uyi', cells: { currency: 'UYI' } })
        expect(coerceCellInput('10.5', multiCurrencyCol, uyiRow, schema)).toEqual({
            ok: false,
            reason: 'invalid_coercion',
        })

        const kwdRow = createTableRow({ _key: 'r-kwd', cells: { currency: 'KWD' } })
        expect(coerceCellInput('KWD 12.345', multiCurrencyCol, kwdRow, schema)).toEqual({
            ok: true,
            value: 12345,
            interaction: 'update',
        })
    })

    it('enforces editability priority (masked > locked > non_editable > unauthorized)', () => {
        const lockedSet = new Set(['r-locked'])
        const maskedRow = createTableRow({
            _key: 'r-locked',
            _interactions: { title: ['update'], ssn: ['break_glass_reveal'] },
            cells: {},
        })
        expect(isCellEditableForRow(maskedRow, maskedCol, lockedSet)).toEqual({
            editable: false,
            reason: 'masked',
        })
        expect(coerceCellInput('secret', maskedCol, maskedRow, schema)).toEqual({
            ok: false,
            reason: 'masked',
        })
        expect(isCellEditableForRow(maskedRow, textCol, lockedSet)).toEqual({
            editable: false,
            reason: 'locked',
        })
        expect(isCellEditableForRow(maskedRow, readonlyCol)).toEqual({
            editable: false,
            reason: 'non_editable',
        })
        expect(isCellEditableForRow(baseRow, textCol)).toEqual({
            editable: false,
            reason: 'unauthorized',
        })
        const authorizedRow = createTableRow({
            _key: 'r-ok',
            _interactions: { title: ['update'], active: ['toggle'] },
            cells: {},
        })
        expect(isCellEditableForRow(authorizedRow, textCol)).toEqual({
            editable: true,
            interaction: 'update',
        })
        expect(isCellEditableForRow(authorizedRow, boolCol)).toEqual({
            editable: true,
            interaction: 'toggle',
        })
    })
})

describe('validateSafeRegex (ReDoS guard)', () => {
    it('accepts safe patterns including character classes and escaped literals', () => {
        expect(validateSafeRegex('^INV-\\d{4}$').ok).toBe(true)
        expect(validateSafeRegex('foo|bar', 'i').ok).toBe(true)
        expect(validateSafeRegex('[a+]+').ok).toBe(true)
        expect(validateSafeRegex('\\(a+\\)+').ok).toBe(true)
        expect(validateSafeRegex('a{1,5}').ok).toBe(true)
        expect(validateSafeRegex('.*?').ok).toBe(true)
        expect(validateSafeRegex('(abc)+').ok).toBe(true)
    })

    it('rejects empty, over-long (>128 chars), and syntactically broken patterns', () => {
        expect(validateSafeRegex('').ok).toBe(false)
        expect(validateSafeRegex('a'.repeat(MAX_SAFE_REGEX_LENGTH + 1)).ok).toBe(false)
        expect(validateSafeRegex('a'.repeat(MAX_SAFE_REGEX_LENGTH)).ok).toBe(true)
        expect(validateSafeRegex('(abc').ok).toBe(false)
        expect(validateSafeRegex('[abc').ok).toBe(false)
        expect(validateSafeRegex('a{200}').ok).toBe(false)
        expect(validateSafeRegex('abc\\').ok).toBe(false)
    })

    it('rejects nested quantifiers, repeated alternation groups, stacked quantifiers, backreferences, and lookbehinds', () => {
        const unsafe = [
            '(a+)+',
            '(a+)*',
            '(.*)*',
            '(.*)+',
            '(.+)+',
            '(\\d+)+',
            '((a)+)+',
            '(?:a+)+',
            '(a{1,5})+',
            '(a|aa)+',
            '((a|b))+',
            'a++',
            'a*+',
            'a+*',
            '(a)\\1',
            '(?<name>a)\\k<name>',
            '(?<=foo)bar',
            '(?<!foo)bar',
        ]
        for (const pattern of unsafe) {
            const result = validateSafeRegex(pattern)
            expect(result.ok, `Expected "${pattern}" to be rejected`).toBe(false)
            if (!result.ok) {
                expect(result.error.length).toBeGreaterThan(0)
            }
        }
    })
})

describe('findCellMatches & applyCellReplacement', () => {
    const titleCol = createColumnSchema({
        key: 'title',
        label: 'Title',
        component: { name: 'tabula:editable-text', props: {}, interactions: [{ name: 'update' }] },
    })
    const codeCol = createColumnSchema({
        key: 'code',
        label: 'Code',
        component: { name: 'tabula:editable-text', props: {}, interactions: [{ name: 'update' }] },
    })
    const ssnCol = createColumnSchema({
        key: 'ssn',
        label: 'SSN',
        component: {
            name: 'tabula:masked-text',
            props: {},
            interactions: [{ name: 'break_glass_reveal' }],
        },
    })
    const cols = [titleCol, codeCol, ssnCol]
    const schema = makeSchema(cols)
    const rows: TableRow[] = [
        createTableRow({
            _key: 'r1',
            cells: { title: 'Alpha Widget', code: 'INV-1001', ssn: '•••-••-1001' },
        }),
        createTableRow({
            _key: 'r2',
            cells: { title: 'alpha', code: 'INV-2002', ssn: '•••-••-2002' },
        }),
    ]

    it('honors matchCase, wholeCell, dirtyCells, and safe regex mode while excluding masked columns', () => {
        const dirty = new Map<string, DirtyCellChange>([
            ['r1:code', makeDirtyEntry('r1', 'code', 'INV-9999', 'INV-1001')],
            ['r1:ssn', makeDirtyEntry('r1', 'ssn', 'alpha-secret', '•••-••-1001')],
        ])

        expect(
            findCellMatches(rows, cols, dirty, { query: 'alpha' }).map((m) => `${m.rowKey}:${m.colKey}`),
        ).toEqual(['r1:title', 'r2:title'])

        expect(
            findCellMatches(rows, cols, dirty, { query: 'alpha', matchCase: true }).map(
                (m) => `${m.rowKey}:${m.colKey}`,
            ),
        ).toEqual(['r2:title'])

        expect(
            findCellMatches(rows, cols, dirty, { query: 'alpha', wholeCell: true }).map(
                (m) => `${m.rowKey}:${m.colKey}`,
            ),
        ).toEqual(['r2:title'])

        expect(
            findCellMatches(rows, cols, dirty, {
                query: '^INV-\\d{4}$',
                useRegex: true,
                wholeCell: true,
            }),
        ).toEqual([
            { rowKey: 'r1', colKey: 'code', rowIdx: 0, colIdx: 1, text: 'INV-9999' },
            { rowKey: 'r2', colKey: 'code', rowIdx: 1, colIdx: 1, text: 'INV-2002' },
        ])

        // Masked column cannot be searched even via regex or tampered dirtyCells.
        expect(findCellMatches(rows, cols, dirty, { query: '1001', useRegex: true })).toEqual([])
        expect(findCellMatches(rows, cols, dirty, { query: 'secret' })).toEqual([])

        // Unsafe regex returns empty array safely without throwing.
        expect(findCellMatches(rows, cols, dirty, { query: '(a+)+', useRegex: true })).toEqual([])

        // Selection scope restricts matches to range bounds.
        const range = normalizeCellRange(
            { rowKey: 'r2', colKey: 'code' },
            { rowKey: 'r2', colKey: 'code' },
            ['r1', 'r2'],
            ['title', 'code', 'ssn'],
        )!
        expect(
            findCellMatches(rows, cols, dirty, { query: 'INV', scope: 'selection', range }).map(
                (m) => `${m.rowKey}:${m.colKey}`,
            ),
        ).toEqual(['r2:code'])
    })

    it('inserts replacement verbatim in literal mode and handles safe regex replacement', () => {
        expect(
            applyCellReplacement('Alpha alpha', 'alpha', '$&', {
                matchCase: false,
                wholeCell: false,
                useRegex: false,
            }),
        ).toBe('$& $&')
        expect(
            applyCellReplacement('INV-1001', 'INV-(\\d+)', 'PO-$1', {
                matchCase: true,
                wholeCell: true,
                useRegex: true,
            }),
        ).toBe('PO-1001')
        expect(
            applyCellReplacement('INV-1001', '(a+)+', 'X', {
                matchCase: false,
                wholeCell: false,
                useRegex: true,
            }),
        ).toBe('INV-1001')
        expect(schema.capabilities.find_replace).toBe(true)
    })
})

describe('useSpreadsheetEditing staging invariants', () => {
    it('enforces max_changes_per_batch refusal before staging, skips restricted cells, preserves row.cells, and supports single-step undo', () => {
        const scope = effectScope()
        scope.run(() => {
            const titleCol = createColumnSchema({
                key: 'title',
                label: 'Title',
                component: {
                    name: 'tabula:editable-text',
                    props: {},
                    interactions: [{ name: 'update' }],
                },
            })
            const ssnCol = createColumnSchema({
                key: 'ssn',
                label: 'SSN',
                component: {
                    name: 'tabula:masked-text',
                    props: {},
                    interactions: [{ name: 'break_glass_reveal' }],
                },
            })
            const cols = [titleCol, ssnCol]
            const rowsData: TableRow[] = [
                createTableRow({
                    _key: 'r1',
                    _version: 'v1',
                    _interactions: { title: ['update'] },
                    cells: { title: 'One', ssn: '•••-1111' },
                }),
                createTableRow({
                    _key: 'r2',
                    _version: 'v1',
                    _interactions: { title: ['update'] },
                    cells: { title: 'Two', ssn: '•••-2222' },
                }),
                createTableRow({
                    _key: 'r3',
                    _version: 'v1',
                    _interactions: { title: ['update'] },
                    cells: { title: 'Three', ssn: '•••-3333' },
                }),
            ]
            const schema = computed(() =>
                makeSchema(cols, {
                    batch_editing: { max_changes_per_batch: 2, transactional: true },
                }),
            )
            const rows = computed(() => rowsData)
            const columns = computed(() => cols)
            const dirtyCells = shallowRef<ReadonlyMap<string, DirtyCellChange>>(new Map())
            const lockedByOtherKeys = shallowRef<ReadonlySet<string>>(new Set(['r2']))
            const toggleBatchEditMode = vi.fn()
            const stageCellChange = vi.fn(
                (
                    rowKey: string,
                    columnKey: string,
                    value: unknown,
                    opts?: StageCellChangeOptions,
                ) => {
                    const next = new Map(dirtyCells.value)
                    next.set(`${rowKey}:${columnKey}`, {
                        rowKey,
                        column: columnKey,
                        interaction: opts?.interaction ?? 'update',
                        value,
                        originalValue: rowsData.find((r) => r._key === rowKey)?.cells[columnKey],
                        payload: opts?.payload ?? { value },
                        version: opts?.version ?? null,
                        source: opts?.source,
                    })
                    dirtyCells.value = next
                },
            )
            const revertCellChange = vi.fn((rowKey: string, columnKey: string) => {
                const next = new Map(dirtyCells.value)
                next.delete(`${rowKey}:${columnKey}`)
                dirtyCells.value = next
            })
            const onNotify = vi.fn()

            const rangeSelection = useGridRangeSelection({
                rowKeys: () => rowsData.map((r) => r._key),
                colKeys: () => cols.map((c) => c.key),
            })
            const editing = useSpreadsheetEditing({
                schema,
                rows,
                columns,
                rangeSelection,
                dirtyCells,
                lockedByOtherKeys,
                toggleBatchEditMode,
                stageCellChange,
                revertCellChange,
                onNotify,
            })

            // Unlock r2 temporarily to verify strict batch cap (3 > 2) refuses BEFORE staging any cell.
            lockedByOtherKeys.value = new Set()
            const refused = editing.stageSpreadsheetMutations([
                { rowKey: 'r1', colKey: 'title', value: 'A' },
                { rowKey: 'r2', colKey: 'title', value: 'B' },
                { rowKey: 'r3', colKey: 'title', value: 'C' },
            ])
            expect(refused.stagedCount).toBe(0)
            expect(stageCellChange).not.toHaveBeenCalled()
            expect(toggleBatchEditMode).not.toHaveBeenCalled()
            expect(dirtyCells.value.size).toBe(0)

            // Re-lock r2 and include masked cell: stages r1 only, skips locked r2 + masked r1:ssn.
            lockedByOtherKeys.value = new Set(['r2'])
            const summary = editing.stageSpreadsheetMutations([
                { rowKey: 'r1', colKey: 'title', value: 'Updated One' },
                { rowKey: 'r2', colKey: 'title', value: 'Blocked Locked' },
                { rowKey: 'r1', colKey: 'ssn', value: 'Leak' },
            ])
            expect(summary.stagedCount).toBe(1)
            expect(summary.skippedCount).toBe(2)
            expect(summary.skippedByReason.locked).toBe(1)
            expect(summary.skippedByReason.masked).toBe(1)
            expect(editing.statusMessage.value).toContain('1 locked')
            expect(editing.statusMessage.value).toContain('1 masked')
            // Source row.cells must NEVER be mutated directly.
            expect(rowsData[0]!.cells['title']).toBe('One')
            expect(dirtyCells.value.get('r1:title')?.value).toBe('Updated One')

            // Single-step undo reverts the staged change cleanly.
            expect(editing.canUndoSpreadsheet.value).toBe(true)
            expect(editing.undoLastSpreadsheetOp()).toBe(true)
            expect(dirtyCells.value.size).toBe(0)
            expect(editing.canUndoSpreadsheet.value).toBe(false)
        })
        scope.stop()
    })
})

import {
    getCurrencyExponent,
    majorToMinorUnits,
    minorToMajorInputString,
} from '../formatters'
import type {
    DirtyCellChange,
    GridCellCoord,
    GridFindMatch,
    GridFindScope,
    NormalizedGridCellRange,
    SkippedCellReason,
    TabulaFormatters,
} from '../types/components'
import type { ColumnSchema, TableSchema } from '../types/schema'
import type { TableRow } from '../types/wire'
import { normalizeSelectOptions, type SelectCellOption } from './cellOptions'
import { resolveMoneyCurrency, toDateInputString } from './cellValues'
import { formatCellDisplayValue } from './clipboard'

export type {
    GridCellCoord,
    GridFindMatch,
    GridFindScope,
    NormalizedGridCellRange,
    SkippedCellReason,
}

export const MAX_SAFE_REGEX_LENGTH = 128
export const MAX_SAFE_REGEX_QUANTIFIERS = 6
export const MAX_SAFE_REGEX_INPUT_LENGTH = 1024
const MAX_REGEX_QUANTIFIER_BOUND = 100

const MASKED_COMPONENT_NAME = 'tabula:masked-text'
const TOGGLE_COMPONENTS: ReadonlySet<string> = new Set([
    'tabula:checkbox',
    'tabula:toggle',
])
const UPDATE_COMPONENTS: ReadonlySet<string> = new Set([
    'tabula:editable-text',
    'tabula:editable-number',
    'tabula:editable-money',
    'tabula:editable-date',
    'tabula:select',
])
const DISPLAY_FORMATTED_FIND_COMPONENTS: ReadonlySet<string> = new Set([
    'tabula:money',
    'tabula:editable-money',
    'tabula:date',
    'tabula:editable-date',
    'tabula:select',
    'tabula:badge',
    'tabula:boolean',
    'tabula:checkbox',
    'tabula:toggle',
])

const BASE_TRUTHY_TOKENS: ReadonlySet<string> = new Set([
    'true',
    '1',
    'yes',
    'y',
    'on',
    'checked',
    '✓',
    '✔',
])
const BASE_FALSY_TOKENS: ReadonlySet<string> = new Set([
    'false',
    '0',
    'no',
    'n',
    'off',
    'unchecked',
])

const ISO_DATE_ONLY_RE = /^(\d{4})-(\d{2})-(\d{2})$/
const SLASH_DATE_ONLY_RE = /^(\d{4})\/(\d{2})\/(\d{2})$/
const ISO_DATETIME_RE =
    /^(\d{4})-(\d{2})-(\d{2})([T ])(\d{2}):(\d{2})(?::(\d{2})(?:\.\d{1,6})?)?(Z|[+-]\d{2}:\d{2})?$/
const HUMAN_DATE_HINT_RE = /[A-Za-z]{3,}|\b\d{4}\b/

const CURRENCY_SYMBOL_RE =
    /(?:US\$|CA\$|A\$|HK\$|NZ\$|S\$|R\$|CHF|kr|[$€£¥₹₩₺₫₱₪฿])/giu
const US_THOUSANDS_RE = /^[+-]?\d{1,3}(?:,\d{3})+(?:\.\d+)?$/
const MULTI_EU_THOUSANDS_RE = /^[+-]?\d{1,3}(?:\.\d{3}){2,}(?:,\d+)?$/
const EU_DECIMAL_RE = /^[+-]?\d+,\d{1,4}$/
const DECIMAL_NUMBER_RE = /^[+-]?(?:\d+(?:\.\d*)?|\.\d+)$/
const NUMERIC_SEED_STRING_RE = /^[+-]?(?:\d+(?:\.\d+)?|\.\d+)$/

export type CellEditabilityResult =
    | { editable: true; interaction: 'update' | 'toggle' }
    | { editable: false; reason: SkippedCellReason }

export type CoerceCellResult =
    | { ok: true; value: unknown; interaction: 'update' | 'toggle' }
    | { ok: false; reason: SkippedCellReason }

export type FillSeriesKind = 'repeat' | 'linear_number' | 'linear_date'

export interface FillSeriesGenerator {
    kind: FillSeriesKind
    step?: number | undefined
    generate: (offsetFromSeedEnd: number) => unknown
}

export type SafeRegexResult =
    | { ok: true; regex: RegExp }
    | { ok: false; error: string }

export interface SerializeRangeToTsvOptions {
    includeHeaders?: boolean | undefined
    lineEnding?: '\n' | '\r\n' | undefined
}

export interface FindCellMatchesOptions {
    query: string
    matchCase?: boolean | undefined
    wholeCell?: boolean | undefined
    useRegex?: boolean | undefined
    scope?: GridFindScope | undefined
    range?: NormalizedGridCellRange | null | undefined
    schema?: TableSchema | undefined
    formatters?: TabulaFormatters | undefined
}

export function createEmptySkippedCounts(): Record<SkippedCellReason, number> {
    return {
        locked: 0,
        masked: 0,
        unauthorized: 0,
        non_editable: 0,
        invalid_coercion: 0,
        out_of_bounds: 0,
    }
}

export function gridCellCoordKey(rowKey: string, colKey: string): string {
    return `${rowKey}:${colKey}`
}

export function normalizeCellRange(
    anchor: GridCellCoord | null,
    focus: GridCellCoord | null,
    rowKeys: readonly string[],
    colKeys: readonly string[],
    rowIndexMap?: ReadonlyMap<string, number>,
    colIndexMap?: ReadonlyMap<string, number>,
): NormalizedGridCellRange | null {
    if (!anchor || !focus) {
        return null
    }
    const anchorRowIdx = rowIndexMap ? (rowIndexMap.get(anchor.rowKey) ?? -1) : rowKeys.indexOf(anchor.rowKey)
    const focusRowIdx = rowIndexMap ? (rowIndexMap.get(focus.rowKey) ?? -1) : rowKeys.indexOf(focus.rowKey)
    const anchorColIdx = colIndexMap ? (colIndexMap.get(anchor.colKey) ?? -1) : colKeys.indexOf(anchor.colKey)
    const focusColIdx = colIndexMap ? (colIndexMap.get(focus.colKey) ?? -1) : colKeys.indexOf(focus.colKey)

    if (anchorRowIdx < 0 || focusRowIdx < 0 || anchorColIdx < 0 || focusColIdx < 0) {
        return null
    }

    const startRowIdx = Math.min(anchorRowIdx, focusRowIdx)
    const endRowIdx = Math.max(anchorRowIdx, focusRowIdx)
    const startColIdx = Math.min(anchorColIdx, focusColIdx)
    const endColIdx = Math.max(anchorColIdx, focusColIdx)

    const sliceRows = rowKeys.slice(startRowIdx, endRowIdx + 1)
    const sliceCols = colKeys.slice(startColIdx, endColIdx + 1)

    return {
        startRowIdx,
        endRowIdx,
        startColIdx,
        endColIdx,
        rowKeys: sliceRows,
        colKeys: sliceCols,
        cellCount: sliceRows.length * sliceCols.length,
    }
}

/**
 * Streams an RFC-4180 style TSV clipboard payload row by row in a single linear pass,
 * preserving quoted multiline cells and escaped quotes while stripping trailing empty
 * single-cell lines emitted by spreadsheet apps. Returning `false` from `onRow` stops parsing early.
 */
export function streamTsvClipboard(
    raw: string,
    onRow: (row: string[], rowIndex: number) => boolean | void,
): void {
    if (raw === '') {
        return
    }

    let currentRow: string[] = []
    let currentField = ''
    let inQuotes = false
    let fieldStarted = false
    let pendingEmptyRows = 0
    let emittedRowIndex = 0

    const flushCompletedRow = (row: string[]): boolean => {
        if (row.length === 1 && row[0] === '') {
            pendingEmptyRows++
            return true
        }
        while (pendingEmptyRows > 0) {
            pendingEmptyRows--
            if (onRow([''], emittedRowIndex++) === false) {
                return false
            }
        }
        return onRow(row, emittedRowIndex++) !== false
    }

    const len = raw.length
    for (let i = 0; i < len; i++) {
        const ch = raw[i]!

        if (inQuotes) {
            if (ch === '"') {
                if (i + 1 < len && raw[i + 1] === '"') {
                    currentField += '"'
                    i++
                } else {
                    inQuotes = false
                }
            } else {
                currentField += ch
            }
            continue
        }

        if (ch === '"' && !fieldStarted) {
            inQuotes = true
            fieldStarted = true
            continue
        }

        if (ch === '\t') {
            currentRow.push(currentField)
            currentField = ''
            fieldStarted = false
            continue
        }

        if (ch === '\r') {
            if (i + 1 < len && raw[i + 1] === '\n') {
                i++
            }
            currentRow.push(currentField)
            if (!flushCompletedRow(currentRow)) {
                return
            }
            currentRow = []
            currentField = ''
            fieldStarted = false
            continue
        }

        if (ch === '\n') {
            currentRow.push(currentField)
            if (!flushCompletedRow(currentRow)) {
                return
            }
            currentRow = []
            currentField = ''
            fieldStarted = false
            continue
        }

        currentField += ch
        fieldStarted = true
    }

    if (fieldStarted || currentRow.length > 0 || currentField !== '') {
        currentRow.push(currentField)
        flushCompletedRow(currentRow)
    }
}

/**
 * Parses an RFC-4180 style TSV clipboard payload in a single linear pass,
 * preserving quoted multiline cells and escaped quotes while stripping
 * trailing empty lines emitted by spreadsheet apps.
 */
export function parseTsvClipboard(raw: string): string[][] {
    const rows: string[][] = []
    streamTsvClipboard(raw, (row) => {
        rows.push(row)
    })
    return rows
}

/**
 * Escapes a single cell value according to RFC-4180 quoting rules for TSV output.
 */
export function serializeTsvCell(value: string): string {
    if (/["\t\r\n]/.test(value)) {
        return `"${value.replace(/"/g, '""')}"`
    }
    return value
}

/**
 * Serializes a 2D string matrix into RFC-4180 quoted TSV text.
 */
export function serializeTsv(
    matrix: readonly (readonly string[])[],
    lineEnding: '\n' | '\r\n' = '\n',
): string {
    return matrix
        .map((row) => row.map((cell) => serializeTsvCell(cell)).join('\t'))
        .join(lineEnding)
}

/**
 * Serializes a rectangular cell range to RFC-4180 TSV text, reusing
 * `formatCellDisplayValue` from `clipboard.ts` and strictly enforcing the
 * `tabula:masked-text` zero-leak invariant (never overlays dirty or revealed values).
 */
export function serializeRangeToTsv(
    rows: readonly TableRow[],
    columns: readonly ColumnSchema[],
    range: NormalizedGridCellRange,
    schema: TableSchema,
    dirtyCells?: ReadonlyMap<string, DirtyCellChange>,
    formatters?: TabulaFormatters,
    options?: SerializeRangeToTsvOptions,
): string {
    const rowMap = new Map<string, TableRow>()
    for (const row of rows) {
        rowMap.set(row._key, row)
    }
    const colMap = new Map<string, ColumnSchema>()
    for (const col of columns) {
        colMap.set(col.key, col)
    }

    const activeCols: ColumnSchema[] = []
    for (const colKey of range.colKeys) {
        const col = colMap.get(colKey)
        if (col) {
            activeCols.push(col)
        }
    }

    const matrix: string[][] = []
    if (options?.includeHeaders && activeCols.length > 0) {
        matrix.push(activeCols.map((col) => col.label))
    }

    for (const rowKey of range.rowKeys) {
        const row = rowMap.get(rowKey)
        if (!row) {
            continue
        }
        const line: string[] = []
        for (const col of activeCols) {
            if (col.component.name === MASKED_COMPONENT_NAME) {
                // Zero-leak invariant: always delegate the untouched server row to clipboard.ts.
                line.push(formatCellDisplayValue(row, col, schema, formatters))
                continue
            }

            const dirty = dirtyCells?.get(gridCellCoordKey(rowKey, col.key))
            const effectiveRow: TableRow =
                dirty !== undefined
                    ? { ...row, cells: { ...row.cells, [col.key]: dirty.value } }
                    : row
            const rawValue = effectiveRow.cells[col.key]

            if (rawValue === null || rawValue === undefined || rawValue === '') {
                line.push('')
                continue
            }

            line.push(formatCellDisplayValue(effectiveRow, col, schema, formatters))
        }
        matrix.push(line)
    }

    return serializeTsv(matrix, options?.lineEnding ?? '\n')
}

function getMergedComponentProps(
    row: TableRow,
    column: ColumnSchema,
): Record<string, unknown> {
    return {
        ...column.component.props,
        ...(row._component_props?.[column.key] ?? {}),
    }
}

function resolveExpectedInteraction(column: ColumnSchema): 'update' | 'toggle' | null {
    const name = column.component.name
    if (TOGGLE_COMPONENTS.has(name)) {
        return 'toggle'
    }
    if (UPDATE_COMPONENTS.has(name)) {
        return 'update'
    }
    return null
}

/**
 * Checks whether a single grid cell can be edited via spreadsheet operations.
 * Prioritizes privacy (`masked`) and concurrency (`locked`) before editability/authorization.
 */
export function isCellEditableForRow(
    row: TableRow,
    column: ColumnSchema,
    lockedByOtherKeys?: ReadonlySet<string>,
): CellEditabilityResult {
    if (column.component.name === MASKED_COMPONENT_NAME) {
        return { editable: false, reason: 'masked' }
    }

    if (lockedByOtherKeys?.has(row._key)) {
        return { editable: false, reason: 'locked' }
    }

    const expected = resolveExpectedInteraction(column)
    if (expected === null) {
        return { editable: false, reason: 'non_editable' }
    }

    const schemaDeclaresInteraction = column.component.interactions.some(
        (entry) => entry.name === expected,
    )
    if (!schemaDeclaresInteraction) {
        return { editable: false, reason: 'non_editable' }
    }

    const rowAllowed = row._interactions?.[column.key]
    if (!rowAllowed || !rowAllowed.includes(expected)) {
        return { editable: false, reason: 'unauthorized' }
    }

    return { editable: true, interaction: expected }
}

function isValidCalendarDate(year: number, month: number, day: number): boolean {
    if (!Number.isInteger(year) || !Number.isInteger(month) || !Number.isInteger(day)) {
        return false
    }
    if (year < 1 || month < 1 || month > 12 || day < 1 || day > 31) {
        return false
    }
    const dt = new Date(Date.UTC(year, month - 1, day))
    return (
        dt.getUTCFullYear() === year &&
        dt.getUTCMonth() === month - 1 &&
        dt.getUTCDate() === day
    )
}

function isValidClockTime(hour: number, minute: number, second: number): boolean {
    return (
        Number.isInteger(hour) &&
        hour >= 0 &&
        hour <= 23 &&
        Number.isInteger(minute) &&
        minute >= 0 &&
        minute <= 59 &&
        Number.isInteger(second) &&
        second >= 0 &&
        second <= 59
    )
}

function stripOptionalAffix(value: string, affix: unknown, side: 'prefix' | 'suffix'): string {
    if (typeof affix !== 'string' || affix === '') {
        return value
    }
    if (side === 'prefix' && value.startsWith(affix)) {
        return value.slice(affix.length)
    }
    if (side === 'suffix' && value.endsWith(affix)) {
        return value.slice(0, -affix.length)
    }
    return value
}

function normalizeNumericString(raw: string): string | null {
    let cleaned = raw.trim().replace(/[\s\u00A0\u202F]/g, '')
    if (cleaned === '') {
        return null
    }
    const lastComma = cleaned.lastIndexOf(',')
    const lastDot = cleaned.lastIndexOf('.')

    if (lastComma >= 0 && lastDot >= 0) {
        if (lastDot > lastComma) {
            // US/standard: 1,250.50
            cleaned = cleaned.replace(/,/g, '')
        } else {
            // EU: 1.250,50
            cleaned = cleaned.replace(/\./g, '').replace(',', '.')
        }
    } else if (lastComma >= 0) {
        if (US_THOUSANDS_RE.test(cleaned)) {
            cleaned = cleaned.replace(/,/g, '')
        } else if (EU_DECIMAL_RE.test(cleaned)) {
            cleaned = cleaned.replace(',', '.')
        }
    } else if (MULTI_EU_THOUSANDS_RE.test(cleaned)) {
        // Multi-dot grouping (e.g. 1.250.000); keep single dot as decimal (e.g. KWD 12.345).
        cleaned = cleaned.replace(/\./g, '')
    }
    return DECIMAL_NUMBER_RE.test(cleaned) ? cleaned : null
}

function resolveMoneyExponent(
    row: TableRow,
    column: ColumnSchema,
    componentProps: Record<string, unknown>,
    currency: string,
): number {
    const rowExp = row._component_props?.[column.key]?.['currency_exponent']
    if (typeof rowExp === 'number' && Number.isFinite(rowExp)) {
        return Math.max(0, Math.trunc(rowExp))
    }
    if (
        typeof componentProps['currency_column'] === 'string' &&
        componentProps['currency_column'] !== '' &&
        typeof row.cells[componentProps['currency_column']] === 'string'
    ) {
        return getCurrencyExponent(currency)
    }
    if (
        typeof componentProps['currency_exponent'] === 'number' &&
        Number.isFinite(componentProps['currency_exponent'])
    ) {
        return Math.max(0, Math.trunc(componentProps['currency_exponent']))
    }
    return getCurrencyExponent(currency)
}

function normalizeMoneyString(raw: string, currency: string): string | null {
    let working = raw.trim()
    if (working === '') {
        return null
    }

    let negativeFromParens = false
    if (working.startsWith('(') && working.endsWith(')')) {
        negativeFromParens = true
        working = working.slice(1, -1).trim()
    }

    const escapedCurrency = currency.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')
    if (/^[A-Z]{3}$/.test(currency)) {
        working = working.replace(new RegExp(`\\b${escapedCurrency}\\b`, 'gi'), '')
    }
    working = working.replace(CURRENCY_SYMBOL_RE, '')
    working = working.replace(/[\s\u00A0\u202F]/g, '')

    if (negativeFromParens) {
        if (working.startsWith('-') || working.startsWith('+')) {
            return null
        }
        working = `-${working}`
    }

    return normalizeNumericString(working)
}

function matchSelectToken(
    token: string,
    optionsList: readonly SelectCellOption[],
    labelsRecord: Record<string, unknown> | null,
): string | null {
    const exactValue = optionsList.find((opt) => opt.value === token)
    if (exactValue) {
        return exactValue.value
    }

    const lower = token.toLowerCase()
    const ciValue = optionsList.find((opt) => opt.value.toLowerCase() === lower)
    if (ciValue) {
        return ciValue.value
    }

    const exactLabel = optionsList.find((opt) => opt.label === token)
    if (exactLabel) {
        return exactLabel.value
    }

    const ciLabel = optionsList.find((opt) => opt.label.toLowerCase() === lower)
    if (ciLabel) {
        return ciLabel.value
    }

    if (labelsRecord) {
        for (const [key, label] of Object.entries(labelsRecord)) {
            if (typeof label === 'string' && label.toLowerCase() === lower) {
                return key
            }
        }
        if (Object.hasOwn(labelsRecord, token)) {
            return token
        }
    }

    return null
}

/**
 * Coerces raw pasted or replaced text into a typed cell value matching the
 * target column component, currency exponents (`in_cents` + ISO-4217), dates,
 * booleans, and select options.
 */
export function coerceCellInput(
    rawText: string,
    column: ColumnSchema,
    row: TableRow,
    schema: TableSchema,
): CoerceCellResult {
    const componentName = column.component.name
    if (componentName === MASKED_COMPONENT_NAME) {
        return { ok: false, reason: 'masked' }
    }

    const componentProps = getMergedComponentProps(row, column)
    const trimmed = rawText.trim()
    const isNullable = componentProps['nullable'] === true

    if (componentName === 'tabula:editable-text') {
        if (trimmed === '' && isNullable) {
            return { ok: true, value: null, interaction: 'update' }
        }
        return { ok: true, value: rawText, interaction: 'update' }
    }

    if (componentName === 'tabula:editable-number') {
        if (trimmed === '') {
            return componentProps['nullable'] === false
                ? { ok: false, reason: 'invalid_coercion' }
                : { ok: true, value: null, interaction: 'update' }
        }
        let cleaned = stripOptionalAffix(trimmed, componentProps['prefix'], 'prefix')
        cleaned = stripOptionalAffix(cleaned.trim(), componentProps['suffix'], 'suffix')
        const normalized = normalizeNumericString(cleaned)
        if (normalized === null) {
            return { ok: false, reason: 'invalid_coercion' }
        }
        const parsed = Number(normalized)
        if (!Number.isFinite(parsed)) {
            return { ok: false, reason: 'invalid_coercion' }
        }
        return { ok: true, value: parsed, interaction: 'update' }
    }

    if (componentName === 'tabula:editable-money') {
        if (trimmed === '') {
            return componentProps['nullable'] === false
                ? { ok: false, reason: 'invalid_coercion' }
                : { ok: true, value: null, interaction: 'update' }
        }
        const currency = resolveMoneyCurrency(row, column, componentProps)
        const inCents =
            typeof componentProps['in_cents'] === 'boolean' ? componentProps['in_cents'] : true
        const exponent = resolveMoneyExponent(row, column, componentProps, currency)
        const normalized = normalizeMoneyString(trimmed, currency)
        if (normalized === null) {
            return { ok: false, reason: 'invalid_coercion' }
        }
        const parsedMajor = Number(normalized)
        if (!Number.isFinite(parsedMajor)) {
            return { ok: false, reason: 'invalid_coercion' }
        }
        if (componentProps['allow_negative'] === false && parsedMajor < 0) {
            return { ok: false, reason: 'invalid_coercion' }
        }
        if (!inCents) {
            return { ok: true, value: parsedMajor, interaction: 'update' }
        }
        // Reject non-zero fractional decimals pasted into zero-exponent currencies (e.g., JPY, UYI).
        if (exponent === 0) {
            const dotIdx = normalized.indexOf('.')
            if (dotIdx >= 0) {
                const frac = normalized.slice(dotIdx + 1)
                if (frac !== '' && !/^0+$/.test(frac)) {
                    return { ok: false, reason: 'invalid_coercion' }
                }
            }
        }
        const minor = majorToMinorUnits(normalized, exponent)
        if (minor === null) {
            return { ok: false, reason: 'invalid_coercion' }
        }
        return { ok: true, value: minor, interaction: 'update' }
    }

    if (componentName === 'tabula:editable-date') {
        const withTime = componentProps['with_time'] === true
        if (trimmed === '') {
            return componentProps['nullable'] === false
                ? { ok: false, reason: 'invalid_coercion' }
                : { ok: true, value: null, interaction: 'update' }
        }

        const isoDate = ISO_DATE_ONLY_RE.exec(trimmed)
        if (isoDate) {
            const y = Number(isoDate[1])
            const m = Number(isoDate[2])
            const d = Number(isoDate[3])
            if (!isValidCalendarDate(y, m, d)) {
                return { ok: false, reason: 'invalid_coercion' }
            }
            return {
                ok: true,
                value: withTime ? `${trimmed}T00:00` : trimmed,
                interaction: 'update',
            }
        }

        const slashDate = SLASH_DATE_ONLY_RE.exec(trimmed)
        if (slashDate) {
            const y = Number(slashDate[1])
            const m = Number(slashDate[2])
            const d = Number(slashDate[3])
            if (!isValidCalendarDate(y, m, d)) {
                return { ok: false, reason: 'invalid_coercion' }
            }
            const iso = `${slashDate[1]}-${slashDate[2]}-${slashDate[3]}`
            return {
                ok: true,
                value: withTime ? `${iso}T00:00` : iso,
                interaction: 'update',
            }
        }

        const isoDateTime = ISO_DATETIME_RE.exec(trimmed)
        if (isoDateTime) {
            const y = Number(isoDateTime[1])
            const m = Number(isoDateTime[2])
            const d = Number(isoDateTime[3])
            const hh = Number(isoDateTime[5])
            const mm = Number(isoDateTime[6])
            const ss = isoDateTime[7] !== undefined ? Number(isoDateTime[7]) : 0
            if (!isValidCalendarDate(y, m, d) || !isValidClockTime(hh, mm, ss)) {
                return { ok: false, reason: 'invalid_coercion' }
            }
            const datePart = `${isoDateTime[1]}-${isoDateTime[2]}-${isoDateTime[3]}`
            if (!withTime) {
                return { ok: true, value: datePart, interaction: 'update' }
            }
            if (isoDateTime[8]) {
                const timezone =
                    typeof componentProps['timezone'] === 'string'
                        ? componentProps['timezone']
                        : schema.timezone
                const formatted = toDateInputString(trimmed, true, timezone)
                return formatted !== ''
                    ? { ok: true, value: formatted, interaction: 'update' }
                    : { ok: false, reason: 'invalid_coercion' }
            }
            return {
                ok: true,
                value: `${datePart}T${isoDateTime[5]}:${isoDateTime[6]}`,
                interaction: 'update',
            }
        }

        if (HUMAN_DATE_HINT_RE.test(trimmed)) {
            const parsedMs = Date.parse(trimmed)
            if (!Number.isNaN(parsedMs)) {
                const timezone =
                    typeof componentProps['timezone'] === 'string'
                        ? componentProps['timezone']
                        : schema.timezone
                const formatted = toDateInputString(parsedMs, withTime, timezone)
                if (formatted !== '') {
                    return { ok: true, value: formatted, interaction: 'update' }
                }
            }
        }

        return { ok: false, reason: 'invalid_coercion' }
    }

    if (TOGGLE_COMPONENTS.has(componentName)) {
        if (trimmed === '') {
            return { ok: false, reason: 'invalid_coercion' }
        }
        const lower = trimmed.toLowerCase()
        const trueLabel = componentProps['true_label']
        const onLabel = componentProps['on_label']
        const falseLabel = componentProps['false_label']
        const offLabel = componentProps['off_label']

        if (
            BASE_TRUTHY_TOKENS.has(lower) ||
            (typeof trueLabel === 'string' && trueLabel.trim().toLowerCase() === lower) ||
            (typeof onLabel === 'string' && onLabel.trim().toLowerCase() === lower)
        ) {
            return { ok: true, value: true, interaction: 'toggle' }
        }
        if (
            BASE_FALSY_TOKENS.has(lower) ||
            (typeof falseLabel === 'string' && falseLabel.trim().toLowerCase() === lower) ||
            (typeof offLabel === 'string' && offLabel.trim().toLowerCase() === lower)
        ) {
            return { ok: true, value: false, interaction: 'toggle' }
        }
        return { ok: false, reason: 'invalid_coercion' }
    }

    if (componentName === 'tabula:select') {
        const isMultiple = componentProps['multiple'] === true
        const hasRowOptions = row._component_props?.[column.key]?.['options'] !== undefined
        const optionsList = normalizeSelectOptions(
            hasRowOptions
                ? row._component_props?.[column.key]?.['options']
                : componentProps['options'],
        )
        const labelsRecord =
            componentProps['labels'] !== null &&
            typeof componentProps['labels'] === 'object' &&
            !Array.isArray(componentProps['labels'])
                ? (componentProps['labels'] as Record<string, unknown>)
                : null

        if (trimmed === '') {
            if (isMultiple) {
                return { ok: true, value: [], interaction: 'update' }
            }
            return isNullable
                ? { ok: true, value: null, interaction: 'update' }
                : { ok: false, reason: 'invalid_coercion' }
        }

        if (isMultiple) {
            const tokens = trimmed
                .split(',')
                .map((part) => part.trim())
                .filter((part) => part !== '')
            const resolved: string[] = []
            const seen = new Set<string>()
            for (const token of tokens) {
                const match = matchSelectToken(token, optionsList, labelsRecord)
                if (match === null) {
                    return { ok: false, reason: 'invalid_coercion' }
                }
                if (!seen.has(match)) {
                    seen.add(match)
                    resolved.push(match)
                }
            }
            return { ok: true, value: resolved, interaction: 'update' }
        }

        const matched = matchSelectToken(trimmed, optionsList, labelsRecord)
        if (matched === null) {
            return { ok: false, reason: 'invalid_coercion' }
        }
        return { ok: true, value: matched, interaction: 'update' }
    }

    return { ok: false, reason: 'non_editable' }
}

function cloneFillValue(value: unknown): unknown {
    if (Array.isArray(value)) {
        return [...value]
    }
    if (value !== null && typeof value === 'object') {
        return { ...(value as Record<string, unknown>) }
    }
    return value
}

function parseFiniteNumericSeed(value: unknown): { num: number; decimals: number } | null {
    if (typeof value === 'number') {
        if (!Number.isFinite(value)) {
            return null
        }
        const str = String(value)
        const dotIdx = str.indexOf('.')
        return { num: value, decimals: dotIdx >= 0 ? str.length - dotIdx - 1 : 0 }
    }
    if (typeof value === 'string') {
        const trimmed = value.trim()
        if (!NUMERIC_SEED_STRING_RE.test(trimmed)) {
            return null
        }
        const num = Number(trimmed)
        if (!Number.isFinite(num)) {
            return null
        }
        const dotIdx = trimmed.indexOf('.')
        return { num, decimals: dotIdx >= 0 ? trimmed.length - dotIdx - 1 : 0 }
    }
    return null
}

interface ParsedDateSeed {
    kind: 'date' | 'datetime'
    ms: number
    separator: 'T' | ' '
    hasSeconds: boolean
    hasUtcSuffix: boolean
}

function parseDateSeed(value: unknown): ParsedDateSeed | null {
    if (typeof value !== 'string') {
        return null
    }
    const trimmed = value.trim()
    const dateOnly = ISO_DATE_ONLY_RE.exec(trimmed)
    if (dateOnly) {
        const y = Number(dateOnly[1])
        const m = Number(dateOnly[2])
        const d = Number(dateOnly[3])
        if (!isValidCalendarDate(y, m, d)) {
            return null
        }
        return {
            kind: 'date',
            ms: Date.UTC(y, m - 1, d),
            separator: 'T',
            hasSeconds: false,
            hasUtcSuffix: false,
        }
    }

    const dtMatch = ISO_DATETIME_RE.exec(trimmed)
    if (!dtMatch || (dtMatch[8] && dtMatch[8] !== 'Z')) {
        return null
    }
    const y = Number(dtMatch[1])
    const m = Number(dtMatch[2])
    const d = Number(dtMatch[3])
    const hh = Number(dtMatch[5])
    const mm = Number(dtMatch[6])
    const ss = dtMatch[7] !== undefined ? Number(dtMatch[7]) : 0
    if (!isValidCalendarDate(y, m, d) || !isValidClockTime(hh, mm, ss)) {
        return null
    }
    return {
        kind: 'datetime',
        ms: Date.UTC(y, m - 1, d, hh, mm, ss),
        separator: dtMatch[4] === ' ' ? ' ' : 'T',
        hasSeconds: dtMatch[7] !== undefined,
        hasUtcSuffix: dtMatch[8] === 'Z',
    }
}

function formatDateSeed(ms: number, template: ParsedDateSeed): string {
    const dt = new Date(ms)
    const yyyy = String(dt.getUTCFullYear()).padStart(4, '0')
    const mm = String(dt.getUTCMonth() + 1).padStart(2, '0')
    const dd = String(dt.getUTCDate()).padStart(2, '0')
    const datePart = `${yyyy}-${mm}-${dd}`
    if (template.kind === 'date') {
        return datePart
    }
    const hh = String(dt.getUTCHours()).padStart(2, '0')
    const min = String(dt.getUTCMinutes()).padStart(2, '0')
    const sec = template.hasSeconds ? `:${String(dt.getUTCSeconds()).padStart(2, '0')}` : ''
    const suffix = template.hasUtcSuffix ? 'Z' : ''
    return `${datePart}${template.separator}${hh}:${min}${sec}${suffix}`
}

function makeCycleGenerator(seedValues: readonly unknown[]): FillSeriesGenerator {
    const len = seedValues.length
    return {
        kind: 'repeat',
        generate: (offsetFromSeedEnd: number) => {
            const idx = (((offsetFromSeedEnd - 1) % len) + len) % len
            return cloneFillValue(seedValues[idx])
        },
    }
}

/**
 * Detects a drag-fill progression from seed cell values:
 * - 1 seed: constant repeat
 * - 2+ numeric seeds (excluding booleans/selects): linear numeric progression
 * - 2+ ISO date/datetime seeds: linear date progression preserving format
 * - otherwise: safe cyclic repeat
 */
export function detectFillSeries(
    seedValues: readonly unknown[],
    column: ColumnSchema,
): FillSeriesGenerator {
    if (seedValues.length === 0) {
        return { kind: 'repeat', generate: () => null }
    }
    if (seedValues.length === 1) {
        return { kind: 'repeat', generate: () => cloneFillValue(seedValues[0]) }
    }

    const componentName = column.component.name
    const isDiscreteNonSeriesColumn =
        TOGGLE_COMPONENTS.has(componentName) || componentName === 'tabula:select'

    if (!isDiscreteNonSeriesColumn) {
        // Attempt linear numeric series.
        const numericSeeds = seedValues.map((val) => parseFiniteNumericSeed(val))
        if (numericSeeds.every((item): item is { num: number; decimals: number } => item !== null)) {
            const first = numericSeeds[0]!
            const second = numericSeeds[1]!
            const step = second.num - first.num
            const tolerance = 1e-9 * Math.max(1, Math.abs(step))
            let isLinear = true
            let maxDecimals = Math.max(first.decimals, second.decimals)
            for (let i = 2; i < numericSeeds.length; i++) {
                const diff = numericSeeds[i]!.num - numericSeeds[i - 1]!.num
                if (Math.abs(diff - step) > tolerance) {
                    isLinear = false
                    break
                }
                if (numericSeeds[i]!.decimals > maxDecimals) {
                    maxDecimals = numericSeeds[i]!.decimals
                }
            }
            if (isLinear) {
                const last = numericSeeds[numericSeeds.length - 1]!.num
                const isMoneyInCents =
                    componentName === 'tabula:editable-money' &&
                    column.component.props['in_cents'] !== false
                const factor = 10 ** Math.min(maxDecimals, 10)
                return {
                    kind: 'linear_number',
                    step,
                    generate: (offsetFromSeedEnd: number) => {
                        const raw = last + step * offsetFromSeedEnd
                        if (isMoneyInCents) {
                            const rounded = Math.round(raw)
                            return rounded === 0 ? 0 : rounded
                        }
                        if (maxDecimals === 0 && Number.isInteger(step) && Number.isInteger(last)) {
                            return raw === 0 ? 0 : raw
                        }
                        const rounded = Math.round(raw * factor) / factor
                        return rounded === 0 ? 0 : rounded
                    },
                }
            }
        }

        // Attempt linear ISO date / datetime series.
        const dateSeeds = seedValues.map((val) => parseDateSeed(val))
        if (dateSeeds.every((item): item is ParsedDateSeed => item !== null)) {
            const template = dateSeeds[0]!
            const allSameKind = dateSeeds.every((item) => item.kind === template.kind)
            if (allSameKind) {
                const stepMs = dateSeeds[1]!.ms - dateSeeds[0]!.ms
                let isLinear = true
                for (let i = 2; i < dateSeeds.length; i++) {
                    if (dateSeeds[i]!.ms - dateSeeds[i - 1]!.ms !== stepMs) {
                        isLinear = false
                        break
                    }
                }
                if (isLinear) {
                    const lastSeed = dateSeeds[dateSeeds.length - 1]!
                    const DAY_MS = 86_400_000
                    return {
                        kind: 'linear_date',
                        step: template.kind === 'date' ? stepMs / DAY_MS : stepMs,
                        generate: (offsetFromSeedEnd: number) =>
                            formatDateSeed(lastSeed.ms + stepMs * offsetFromSeedEnd, lastSeed),
                    }
                }
            }
        }
    }

    return makeCycleGenerator(seedValues)
}

interface RegexGroupFrame {
    hasRepeatingQuantifier: boolean
    hasVariableLengthQuantifier: boolean
    hasAlternation: boolean
}

function readBraceQuantifier(
    pattern: string,
    startIdx: number,
): { endIdx: number; repeatsMultiple: boolean; isVariableLength: boolean; error: string | null } | null {
    const closeIdx = pattern.indexOf('}', startIdx + 1)
    if (closeIdx < 0) {
        return null
    }
    const inner = pattern.slice(startIdx + 1, closeIdx)
    const match = /^(\d+)(?:,(\d*))?$/.exec(inner)
    if (!match) {
        return null
    }
    const min = Number(match[1])
    const hasComma = match[2] !== undefined
    const maxStr = match[2] ?? ''
    const unbounded = hasComma && maxStr === ''
    const max = unbounded ? Infinity : hasComma ? Number(maxStr) : min

    if (min > MAX_REGEX_QUANTIFIER_BOUND || (Number.isFinite(max) && max > MAX_REGEX_QUANTIFIER_BOUND)) {
        return {
            endIdx: closeIdx,
            repeatsMultiple: true,
            isVariableLength: true,
            error: `Regex quantifier bound exceeds maximum of ${MAX_REGEX_QUANTIFIER_BOUND}.`,
        }
    }
    if (Number.isFinite(max) && max < min) {
        return {
            endIdx: closeIdx,
            repeatsMultiple: true,
            isVariableLength: true,
            error: 'Invalid regex quantifier range.',
        }
    }
    const repeatsMultiple = unbounded || max > 1
    const isVariableLength = unbounded || max !== min
    return { endIdx: closeIdx, repeatsMultiple, isVariableLength, error: null }
}

function sanitizeRegexFlags(flags: string): string {
    let result = ''
    for (const flag of flags) {
        if ((flag === 'g' || flag === 'i' || flag === 'm' || flag === 's' || flag === 'u') && !result.includes(flag)) {
            result += flag
        }
    }
    return result
}

/**
 * Validates a user-supplied regex pattern against ReDoS and unsupported features:
 * - max 128 characters
 * - max 6 repeating quantifiers per pattern
 * - rejects nested quantifiers (e.g. `(a+)+`, `(.*)*`, `(a?)+`, `(a{0,1})+`, `(a{1,3})+`)
 * - rejects alternation inside repeating groups (e.g. `(a|aa)+`)
 * - rejects adjacent/stacked quantifiers (e.g. `a++`, `a+*`)
 * - rejects backreferences (`\1`..`\9`, `\k<name>`)
 * - rejects lookbehinds (`(?<=`, `(?<!`)
 */
export function validateSafeRegex(pattern: string, flags = ''): SafeRegexResult {
    if (pattern === '') {
        return { ok: false, error: 'Regex pattern cannot be empty.' }
    }
    if (pattern.length > MAX_SAFE_REGEX_LENGTH) {
        return {
            ok: false,
            error: `Regex pattern exceeds maximum length of ${MAX_SAFE_REGEX_LENGTH} characters.`,
        }
    }

    const stack: RegexGroupFrame[] = [
        { hasRepeatingQuantifier: false, hasVariableLengthQuantifier: false, hasAlternation: false },
    ]
    let inCharClass = false
    let prevWasQuantifier = false
    let prevAtomWasGroup: RegexGroupFrame | null = null
    let repeatingQuantifierCount = 0

    for (let i = 0; i < pattern.length; i++) {
        const ch = pattern[i]!

        if (ch === '\\') {
            if (i + 1 >= pattern.length) {
                return { ok: false, error: 'Trailing backslash in regex pattern.' }
            }
            const next = pattern[i + 1]!
            if (!inCharClass && next >= '1' && next <= '9') {
                return { ok: false, error: 'Backreferences are not allowed in regex search.' }
            }
            if (!inCharClass && next === 'k' && pattern[i + 2] === '<') {
                return { ok: false, error: 'Named backreferences are not allowed in regex search.' }
            }
            prevWasQuantifier = false
            prevAtomWasGroup = null
            i++
            continue
        }

        if (inCharClass) {
            if (ch === ']') {
                inCharClass = false
            }
            continue
        }

        if (ch === '[') {
            inCharClass = true
            prevWasQuantifier = false
            prevAtomWasGroup = null
            continue
        }

        if (ch === '(') {
            if (pattern[i + 1] === '?') {
                if (pattern[i + 2] === '<' && (pattern[i + 3] === '=' || pattern[i + 3] === '!')) {
                    return { ok: false, error: 'Lookbehind assertions are not allowed in regex search.' }
                }
                if (pattern[i + 2] === ':') {
                    i += 2
                } else if (pattern[i + 2] === '=' || pattern[i + 2] === '!') {
                    i += 2
                } else if (pattern[i + 2] === '<') {
                    const nameEnd = pattern.indexOf('>', i + 3)
                    if (nameEnd < 0) {
                        return { ok: false, error: 'Invalid named capturing group.' }
                    }
                    i = nameEnd
                }
            }
            stack.push({
                hasRepeatingQuantifier: false,
                hasVariableLengthQuantifier: false,
                hasAlternation: false,
            })
            prevWasQuantifier = false
            prevAtomWasGroup = null
            continue
        }

        if (ch === ')') {
            if (stack.length <= 1) {
                return { ok: false, error: 'Unbalanced closing parenthesis in regex pattern.' }
            }
            const closed = stack.pop()!
            const parent = stack[stack.length - 1]!
            if (closed.hasRepeatingQuantifier) {
                parent.hasRepeatingQuantifier = true
            }
            if (closed.hasVariableLengthQuantifier) {
                parent.hasVariableLengthQuantifier = true
            }
            if (closed.hasAlternation) {
                parent.hasAlternation = true
            }
            prevAtomWasGroup = closed
            prevWasQuantifier = false
            continue
        }

        if (ch === '|') {
            stack[stack.length - 1]!.hasAlternation = true
            prevWasQuantifier = false
            prevAtomWasGroup = null
            continue
        }

        if (ch === '+' || ch === '*' || ch === '?' || ch === '{') {
            let repeatsMultiple = ch === '+' || ch === '*'
            let isVariableLength = ch === '?' || ch === '+' || ch === '*'
            let consumesTo = i
            if (ch === '{') {
                const brace = readBraceQuantifier(pattern, i)
                if (brace === null) {
                    prevWasQuantifier = false
                    prevAtomWasGroup = null
                    continue
                }
                if (brace.error !== null) {
                    return { ok: false, error: brace.error }
                }
                repeatsMultiple = brace.repeatsMultiple
                isVariableLength = brace.isVariableLength
                consumesTo = brace.endIdx
            }

            if (prevWasQuantifier) {
                // Single trailing lazy `?` after a quantifier (e.g. `+?`, `*?`) is safe.
                if (ch === '?') {
                    prevWasQuantifier = false
                    prevAtomWasGroup = null
                    continue
                }
                return { ok: false, error: 'Nested or stacked quantifiers are not allowed.' }
            }

            if (isVariableLength) {
                stack[stack.length - 1]!.hasVariableLengthQuantifier = true
            }

            if (repeatsMultiple) {
                repeatingQuantifierCount++
                if (repeatingQuantifierCount > MAX_SAFE_REGEX_QUANTIFIERS) {
                    return {
                        ok: false,
                        error: `Regex pattern exceeds maximum of ${MAX_SAFE_REGEX_QUANTIFIERS} repeating quantifiers.`,
                    }
                }
                if (prevAtomWasGroup) {
                    if (
                        prevAtomWasGroup.hasRepeatingQuantifier ||
                        prevAtomWasGroup.hasVariableLengthQuantifier
                    ) {
                        return {
                            ok: false,
                            error: 'Nested quantifiers are not allowed in regex search.',
                        }
                    }
                    if (prevAtomWasGroup.hasAlternation) {
                        return {
                            ok: false,
                            error: 'Repeated alternation groups are not allowed in regex search.',
                        }
                    }
                }
                stack[stack.length - 1]!.hasRepeatingQuantifier = true
            }

            i = consumesTo
            prevWasQuantifier = true
            prevAtomWasGroup = null
            continue
        }

        prevWasQuantifier = false
        prevAtomWasGroup = null
    }

    if (inCharClass) {
        return { ok: false, error: 'Unclosed character class in regex pattern.' }
    }
    if (stack.length !== 1) {
        return { ok: false, error: 'Unbalanced opening parenthesis in regex pattern.' }
    }

    try {
        return { ok: true, regex: new RegExp(pattern, sanitizeRegexFlags(flags)) }
    } catch {
        return { ok: false, error: 'Invalid regular expression syntax.' }
    }
}

function getSearchableCellText(
    row: TableRow,
    column: ColumnSchema,
    dirtyCells: ReadonlyMap<string, DirtyCellChange>,
    schema?: TableSchema,
    formatters?: TabulaFormatters,
): string {
    const dirty = dirtyCells.get(gridCellCoordKey(row._key, column.key))
    const effectiveRow: TableRow =
        dirty !== undefined
            ? { ...row, cells: { ...row.cells, [column.key]: dirty.value } }
            : row
    const rawValue = effectiveRow.cells[column.key]
    if (rawValue === null || rawValue === undefined || rawValue === '') {
        return ''
    }
    if (schema && DISPLAY_FORMATTED_FIND_COMPONENTS.has(column.component.name)) {
        return formatCellDisplayValue(effectiveRow, column, schema, formatters)
    }
    if (Array.isArray(rawValue)) {
        return rawValue.map((item) => String(item)).join(', ')
    }
    if (typeof rawValue === 'object') {
        return JSON.stringify(rawValue)
    }
    return String(rawValue)
}

/**
 * Finds all matching cells across loaded rows in row-major order.
 * Enforces the `tabula:masked-text` zero-leak invariant (never searches masked columns)
 * and uses `validateSafeRegex()` when `useRegex` is enabled.
 */
export function findCellMatches(
    rows: readonly TableRow[],
    columns: readonly ColumnSchema[],
    dirtyCells: ReadonlyMap<string, DirtyCellChange>,
    options: FindCellMatchesOptions,
): GridFindMatch[] {
    if (options.query === '') {
        return []
    }

    const matchCase = options.matchCase === true
    const wholeCell = options.wholeCell === true
    const useRegex = options.useRegex === true
    const scope = options.scope ?? 'all_visible'

    let compiledRegex: RegExp | null = null
    if (useRegex) {
        const validated = validateSafeRegex(options.query, matchCase ? '' : 'i')
        if (!validated.ok) {
            return []
        }
        compiledRegex = validated.regex
    }

    let allowedRowKeys: Set<string> | null = null
    let allowedColKeys: Set<string> | null = null
    if (scope === 'selection') {
        if (!options.range) {
            return []
        }
        allowedRowKeys = new Set(options.range.rowKeys)
        allowedColKeys = new Set(options.range.colKeys)
    }

    const needle = matchCase ? options.query : options.query.toLowerCase()
    const matches: GridFindMatch[] = []

    for (let rowIdx = 0; rowIdx < rows.length; rowIdx++) {
        const row = rows[rowIdx]!
        if (allowedRowKeys && !allowedRowKeys.has(row._key)) {
            continue
        }
        for (let colIdx = 0; colIdx < columns.length; colIdx++) {
            const col = columns[colIdx]!
            // Zero-leak invariant: never search or match masked columns.
            if (col.component.name === MASKED_COMPONENT_NAME) {
                continue
            }
            if (allowedColKeys && !allowedColKeys.has(col.key)) {
                continue
            }
            const text = getSearchableCellText(
                row,
                col,
                dirtyCells,
                options.schema,
                options.formatters,
            )
            let matched = false
            if (compiledRegex) {
                if (text.length > MAX_SAFE_REGEX_INPUT_LENGTH) {
                    continue
                }
                if (wholeCell) {
                    const hit = compiledRegex.exec(text)
                    matched = hit !== null && hit.index === 0 && hit[0].length === text.length
                } else {
                    matched = compiledRegex.test(text)
                }
            } else {
                const haystack = matchCase ? text : text.toLowerCase()
                matched = wholeCell ? haystack === needle : haystack.includes(needle)
            }

            if (matched) {
                matches.push({
                    rowKey: row._key,
                    colKey: col.key,
                    rowIdx,
                    colIdx,
                    text,
                })
            }
        }
    }

    return matches
}

function escapeLiteralRegex(value: string): string {
    return value.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')
}

/**
 * Applies a literal or ReDoS-guarded regex replacement against a single cell's text.
 * Literal mode inserts `replacement` verbatim without interpreting `$` patterns.
 */
export function applyCellReplacement(
    text: string,
    query: string,
    replacement: string,
    options: Pick<FindCellMatchesOptions, 'matchCase' | 'wholeCell' | 'useRegex'>,
): string {
    if (query === '') {
        return text
    }

    const matchCase = options.matchCase === true
    const wholeCell = options.wholeCell === true
    const useRegex = options.useRegex === true

    if (useRegex) {
        if (text.length > MAX_SAFE_REGEX_INPUT_LENGTH) {
            return text
        }
        const validated = validateSafeRegex(
            query,
            `${matchCase ? '' : 'i'}${wholeCell ? '' : 'g'}`,
        )
        if (!validated.ok) {
            return text
        }
        if (wholeCell) {
            const hit = validated.regex.exec(text)
            if (hit !== null && hit.index === 0 && hit[0].length === text.length) {
                return text.replace(validated.regex, replacement)
            }
            return text
        }
        return text.replace(validated.regex, replacement)
    }

    if (wholeCell) {
        const left = matchCase ? text : text.toLowerCase()
        const right = matchCase ? query : query.toLowerCase()
        return left === right ? replacement : text
    }

    if (matchCase) {
        return text.split(query).join(replacement)
    }

    return text.replace(new RegExp(escapeLiteralRegex(query), 'gi'), () => replacement)
}

export function formatMoneyDraftValue(
    minorAmount: number | string | null | undefined,
    currency: string,
): string {
    return minorToMajorInputString(minorAmount, getCurrencyExponent(currency))
}

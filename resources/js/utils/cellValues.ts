import { getCachedDateFormatter } from '../formatters'
import type { ColumnSchema } from '../types/schema'
import type { TableRow } from '../types/wire'

const SIGNED_KEY_RE = /^tb\d+_/

/**
 * Resolves a concise, human-readable label for a row from its columns,
 * avoiding exposure of internal signed row keys (e.g. `tb1_...`) in accessibility labels.
 */
export function resolveRowDisplayLabel(
    row: Pick<TableRow, '_key' | 'cells'>,
    columns: readonly ColumnSchema[],
): string {
    const cells = row.cells ?? {}
    const eligible = columns.filter(
        (col) =>
            col.hidden_by_default !== true &&
            col.meta?.['hidden'] !== true &&
            col.meta?.['sensitive'] !== true,
    )
    const ordered = [
        ...eligible.filter((col) => col.mobile_primary === true),
        ...eligible.filter((col) => col.mobile_primary !== true),
    ]
    for (const col of ordered) {
        const raw = cells[col.key]
        if (typeof raw === 'string') {
            const trimmed = raw.trim()
            if (trimmed !== '' && !SIGNED_KEY_RE.test(trimmed)) {
                return trimmed.length > 80 ? `${trimmed.slice(0, 77)}...` : trimmed
            }
        }
    }
    for (const col of ordered) {
        const raw = cells[col.key]
        if (typeof raw === 'number' && Number.isFinite(raw)) {
            return String(raw)
        }
    }
    return row._key && !SIGNED_KEY_RE.test(row._key) ? row._key : 'record'
}

const validTimezoneCache = new Map<string, boolean>()

function isValidTimeZone(tz: string): boolean {
    const cached = validTimezoneCache.get(tz)
    if (cached !== undefined) {
        return cached
    }
    let valid = false
    try {
        new Intl.DateTimeFormat('en-CA', { timeZone: tz })
        valid = true
    } catch {
        valid = false
    }
    validTimezoneCache.set(tz, valid)
    return valid
}

/**
 * Normalizes boolean/numeric/string cell values (`true`, non-zero numbers,
 * `'1'`, `'true'`, `'yes'` case-insensitively) to a strict boolean.
 */
export function isTruthyCellValue(value: unknown): boolean {
    if (typeof value === 'boolean') {
        return value
    }
    if (typeof value === 'number') {
        return value !== 0
    }
    if (typeof value === 'string') {
        const lower = value.toLowerCase()
        return lower === '1' || lower === 'true' || lower === 'yes'
    }
    return false
}

/**
 * Resolves the active uppercase ISO currency code for a money cell, honoring
 * per-row `_component_props` override -> `currency_column` cell -> column `currency` -> `'USD'`.
 */
export function resolveMoneyCurrency(
    row: TableRow,
    column: ColumnSchema,
    componentProps: Record<string, unknown>,
): string {
    const rowOverride = row._component_props?.[column.key]?.['currency']
    if (typeof rowOverride === 'string' && rowOverride.trim() !== '') {
        return rowOverride.trim().toUpperCase()
    }
    const currencyCol = componentProps['currency_column']
    if (typeof currencyCol === 'string' && currencyCol !== '') {
        const cellCurrency = row.cells[currencyCol]
        if (typeof cellCurrency === 'string' && cellCurrency.trim() !== '') {
            return cellCurrency.trim().toUpperCase()
        }
    }
    return typeof componentProps['currency'] === 'string' && componentProps['currency'].trim() !== ''
        ? componentProps['currency'].trim().toUpperCase()
        : 'USD'
}

/**
 * Formats a raw cell date/datetime value into the string expected by HTML
 * `<input type="date">` (`YYYY-MM-DD`) or `<input type="datetime-local">` (`YYYY-MM-DDTHH:mm`).
 */
export function toDateInputString(
    val: string | number | null | undefined,
    withTime: boolean,
    timezone: string,
): string {
    if (val === null || val === undefined || val === '') {
        return ''
    }
    const str = String(val).trim()
    if (!withTime && /^\d{4}-\d{2}-\d{2}$/.test(str)) {
        return str
    }
    if (withTime && /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/.test(str)) {
        return str
    }

    const parsed = new Date(str)
    if (Number.isNaN(parsed.getTime())) {
        return ''
    }

    if (!isValidTimeZone(timezone)) {
        return parsed.toISOString().slice(0, withTime ? 16 : 10)
    }

    const parts = getCachedDateFormatter(
        'en-CA',
        () => ({
            timeZone: timezone,
            year: 'numeric',
            month: '2-digit',
            day: '2-digit',
            ...(withTime
                ? {
                      hour: '2-digit',
                      minute: '2-digit',
                      hourCycle: 'h23' as const,
                  }
                : {}),
        }),
        `en-CA|edc|${timezone}|${withTime ? 1 : 0}`,
    ).formatToParts(parsed)

    const lookup: Record<string, string> = {}
    for (const part of parts) {
        lookup[part.type] = part.value
    }

    const datePart = `${lookup['year'] ?? '2026'}-${lookup['month'] ?? '01'}-${lookup['day'] ?? '01'}`
    if (!withTime) {
        return datePart
    }
    const hour = lookup['hour'] === '24' ? '00' : (lookup['hour'] ?? '00')
    const minute = lookup['minute'] ?? '00'
    return `${datePart}T${hour}:${minute}`
}

import type { TableSchema } from './types/schema'
import type {
    TabulaFormatterContext,
    TabulaFormatters,
    TabulaTranslator,
} from './types/components'

const ISO_4217_MINOR_UNITS: Record<string, number> = {
    BIF: 0,
    CLP: 0,
    DJF: 0,
    GNF: 0,
    ISK: 0,
    JPY: 0,
    KMF: 0,
    KRW: 0,
    PYG: 0,
    RWF: 0,
    UGX: 0,
    VND: 0,
    VUV: 0,
    XAF: 0,
    XOF: 0,
    XPF: 0,
    BHD: 3,
    IQD: 3,
    JOD: 3,
    KWD: 3,
    LYD: 3,
    OMR: 3,
    TND: 3,
    CLF: 4,
    UYW: 4,
}

const numberFormatCache = new Map<string, Intl.NumberFormat>()
const dateFormatCache = new Map<string, Intl.DateTimeFormat>()
const relativeFormatCache = new Map<string, Intl.RelativeTimeFormat>()

const DEFAULT_I18N: Record<string, string> = {
    'pagination.showing': 'Showing :from to :to of :total results',
    'pagination.showing_estimated': 'Showing :from to :to of ~:total results',
    'pagination.showing_capped': 'Showing :from to :to of :total+ results',
    'pagination.showing_simple': 'Showing :from to :to',
    'pagination.page_of': 'Page :page of :last_page',
    'pagination.page': 'Page :page',
    'pagination.rows_per_page': 'Rows per page',
    'pagination.previous': 'Previous',
    'pagination.next': 'Next',
    'pagination.first': 'First',
    'pagination.last': 'Last',
    'pagination.load_more': 'Load more',
    'pagination.loading_more': 'Loading more...',
    'pagination.no_results': '0 results',
    'search.placeholder': 'Search...',
    'search.clear': 'Clear search',
    'search.searching': 'Searching...',
    'filters.label': 'Filters',
    'filters.apply': 'Apply',
    'filters.reset': 'Reset',
    'filters.clear_all': 'Clear all',
    'filters.active_count': ':count active',
    'filters.all': 'All',
    'filters.from': 'From',
    'filters.to': 'To',
    'filters.min': 'Min',
    'filters.max': 'Max',
    'filters.yes': 'Yes',
    'filters.no': 'No',
    'filters.any': 'Any',
    'filters.with_trashed': 'With deleted',
    'filters.only_trashed': 'Only deleted',
    'filters.without_trashed': 'Without deleted',
    'filters.presets.today': 'Today',
    'filters.presets.yesterday': 'Yesterday',
    'filters.presets.last_7_days': 'Last 7 days',
    'filters.presets.last_30_days': 'Last 30 days',
    'filters.presets.this_month': 'This month',
    'filters.presets.last_month': 'Last month',
    'filters.presets.this_quarter': 'This quarter',
    'filters.presets.year_to_date': 'Year to date',
    'sorting.sort_by': 'Sort by :column',
    'sorting.sort_asc': 'Sort :column ascending',
    'sorting.sort_desc': 'Sort :column descending',
    'empty.heading': 'No records found',
    'empty.description': 'There are no records to display yet.',
    'empty.filtered_heading': 'No matching records',
    'empty.filtered_description': 'Try adjusting or clearing your search and filters.',
    'empty.clear_filters': 'Clear filters',
    'errors.generic': 'Something went wrong. Please try again.',
    'errors.version_conflict': 'This record was modified by someone else. Refreshing with the latest data.',
    'errors.selection_drift': 'The matching rows changed before confirmation. Please review and try again.',
    'selection.selected_count': ':count selected',
    'selection.select_all_page': 'Select all on page',
    'selection.select_all_matching': 'Select all :count matching',
    'selection.clear': 'Clear selection',
    'selection.select_row': 'Select row',
    'selection.deselect_row': 'Deselect row',
    'selection.incompatible': 'Incompatible with current selection',
    'actions.confirm': 'Confirm',
    'actions.cancel': 'Cancel',
    'actions.submit': 'Submit',
    'actions.processing': 'Processing...',
    'actions.undo': 'Undo',
    'actions.success': 'Action completed.',
    'actions.error': 'Action failed.',
    'actions.close': 'Close',
    'actions.refresh': 'Refresh',
    'quick_create.trigger': 'Quick add',
    'quick_create.submit': 'Add',
    'quick_create.reset': 'Reset',
    'accessibility.table_label': 'Data table',
    'accessibility.loading': 'Loading table data',
    'accessibility.sort_ascending': 'Sorted ascending',
    'accessibility.sort_descending': 'Sorted descending',
    'accessibility.sort_none': 'Not sorted',
    'accessibility.select_all_rows': 'Select all rows on this page',
    'accessibility.select_row': 'Select row :key',
    'accessibility.row_actions': 'Row actions',
    'accessibility.pagination_nav': 'Table pagination',
    'accessibility.close_modal': 'Close dialog',
    'accessibility.close_drawer': 'Close detail drawer',
}

function getCachedNumberFormatter(
    locale: string,
    options: Intl.NumberFormatOptions,
): Intl.NumberFormat {
    const key = `${locale}|${JSON.stringify(options)}`
    const existing = numberFormatCache.get(key)
    if (existing) {
        return existing
    }

    const created = new Intl.NumberFormat(locale, options)
    numberFormatCache.set(key, created)
    return created
}

function getCachedDateFormatter(
    locale: string,
    options: Intl.DateTimeFormatOptions,
): Intl.DateTimeFormat {
    const key = `${locale}|${JSON.stringify(options)}`
    const existing = dateFormatCache.get(key)
    if (existing) {
        return existing
    }

    let created: Intl.DateTimeFormat
    try {
        created = new Intl.DateTimeFormat(locale, options)
    } catch {
        const { timeZone: _ignored, ...rest } = options
        created = new Intl.DateTimeFormat(locale, rest)
    }
    dateFormatCache.set(key, created)
    return created
}

function getCachedRelativeFormatter(locale: string): Intl.RelativeTimeFormat {
    const existing = relativeFormatCache.get(locale)
    if (existing) {
        return existing
    }

    const created = new Intl.RelativeTimeFormat(locale, { numeric: 'auto' })
    relativeFormatCache.set(locale, created)
    return created
}

export function getCurrencyExponent(currency: string): number {
    const normalized = currency.trim().toUpperCase()
    return ISO_4217_MINOR_UNITS[normalized] ?? 2
}

export function majorToMinorUnits(input: string | number, exponent: number): number | null {
    const safeExp = Math.max(0, Math.trunc(exponent))
    let raw: string
    if (typeof input === 'number') {
        if (!Number.isFinite(input)) {
            return null
        }
        raw = String(input)
    } else {
        raw = input.trim()
    }

    if (raw === '') {
        return null
    }

    if (/[eE]/.test(raw)) {
        const parsed = Number(raw)
        if (!Number.isFinite(parsed)) {
            return null
        }
        raw = parsed.toFixed(safeExp + 4)
    }

    const match = /^([+-]?)(?:(\d+)(?:\.(\d*))?|\.(\d+))$/.exec(raw)
    if (!match) {
        return null
    }

    const sign = match[1] === '-' ? -1 : 1
    const intPart = match[2] ?? '0'
    const fracPart = match[3] ?? match[4] ?? ''

    if (safeExp === 0) {
        const num = Number(`${intPart}${fracPart !== '' ? `.${fracPart}` : ''}`)
        if (!Number.isFinite(num)) {
            return null
        }
        const rounded = sign * Math.round(num)
        return rounded === 0 ? 0 : rounded
    }

    const paddedFrac = fracPart.padEnd(safeExp, '0')
    const wholeMinor = intPart + paddedFrac.slice(0, safeExp)
    const remainder = paddedFrac.slice(safeExp)

    if (remainder === '' || /^0+$/.test(remainder)) {
        const intVal = Number(wholeMinor)
        if (!Number.isFinite(intVal)) {
            return null
        }
        const signed = sign * intVal
        return signed === 0 ? 0 : signed
    }

    const shifted = Number(`${wholeMinor}.${remainder}`)
    if (!Number.isFinite(shifted)) {
        return null
    }
    const rounded = sign * Math.round(shifted)
    return rounded === 0 ? 0 : rounded
}

export function minorToMajorInputString(
    minorAmount: number | string | null | undefined,
    exponent: number,
): string {
    if (minorAmount === null || minorAmount === undefined || minorAmount === '') {
        return ''
    }

    const numeric = typeof minorAmount === 'number' ? minorAmount : Number(minorAmount)
    if (!Number.isFinite(numeric)) {
        return ''
    }

    const safeExp = Math.max(0, Math.trunc(exponent))
    if (safeExp === 0) {
        const rounded = Math.round(numeric)
        return String(rounded === 0 ? 0 : rounded)
    }

    const negative = numeric < 0
    const absInt = Math.round(Math.abs(numeric))
    const digits = String(absInt).padStart(safeExp + 1, '0')
    const splitAt = digits.length - safeExp
    const whole = digits.slice(0, splitAt)
    const frac = digits.slice(splitAt)

    return `${negative && absInt !== 0 ? '-' : ''}${whole}.${frac}`
}

export function formatNumber(
    value: number | string | null | undefined,
    ctx: Partial<TabulaFormatterContext> & {
        decimals?: number | undefined
        prefix?: string | undefined
        suffix?: string | undefined
        emptyText?: string | undefined
    } = {},
    overrides?: TabulaFormatters,
): string {
    const locale = ctx.locale || 'en'
    const timezone = ctx.timezone || 'UTC'

    if (overrides?.number) {
        return overrides.number(value, {
            locale,
            timezone,
            ...(ctx.column !== undefined ? { column: ctx.column } : {}),
            ...(ctx.row !== undefined ? { row: ctx.row } : {}),
            ...(ctx.format !== undefined ? { format: ctx.format } : {}),
        })
    }

    if (value === null || value === undefined || value === '') {
        return ctx.emptyText ?? '—'
    }

    const numeric = typeof value === 'number' ? value : Number(value)
    if (!Number.isFinite(numeric)) {
        return String(value)
    }

    const options: Intl.NumberFormatOptions = {}
    if (typeof ctx.decimals === 'number' && ctx.decimals >= 0) {
        options.minimumFractionDigits = ctx.decimals
        options.maximumFractionDigits = ctx.decimals
    }

    const formatted = getCachedNumberFormatter(locale, options).format(numeric)
    return `${ctx.prefix ?? ''}${formatted}${ctx.suffix ?? ''}`
}

export function formatMoney(
    amount: number | string | null | undefined,
    currency = 'USD',
    ctx: Partial<TabulaFormatterContext> & {
        inCents?: boolean | undefined
        emptyText?: string | undefined
    } = {},
    overrides?: TabulaFormatters,
): string {
    const locale = ctx.locale || 'en'
    const timezone = ctx.timezone || 'UTC'
    const normalizedCurrency = (currency || 'USD').trim().toUpperCase()
    const inCents = ctx.inCents ?? true

    if (overrides?.money) {
        return overrides.money(amount, normalizedCurrency, {
            locale,
            timezone,
            inCents,
            ...(ctx.column !== undefined ? { column: ctx.column } : {}),
            ...(ctx.row !== undefined ? { row: ctx.row } : {}),
            ...(ctx.format !== undefined ? { format: ctx.format } : {}),
        })
    }

    if (amount === null || amount === undefined || amount === '') {
        return ctx.emptyText ?? '—'
    }

    const numeric = typeof amount === 'number' ? amount : Number(amount)
    if (!Number.isFinite(numeric)) {
        return String(amount)
    }

    const exponent = getCurrencyExponent(normalizedCurrency)
    const majorAmount = inCents ? numeric / 10 ** exponent : numeric

    return getCachedNumberFormatter(locale, {
        style: 'currency',
        currency: normalizedCurrency,
        minimumFractionDigits: exponent,
        maximumFractionDigits: exponent,
    }).format(majorAmount)
}

function parseDateValue(value: string | number | Date | null | undefined): Date | null {
    if (value === null || value === undefined || value === '') {
        return null
    }

    if (value instanceof Date) {
        return Number.isNaN(value.getTime()) ? null : value
    }

    const parsed = new Date(value)
    return Number.isNaN(parsed.getTime()) ? null : parsed
}

function formatRelativeTime(parsed: Date, locale: string, referenceNow: Date): string {
    const diffSeconds = Math.round((parsed.getTime() - referenceNow.getTime()) / 1000)
    const absSeconds = Math.abs(diffSeconds)
    const formatter = getCachedRelativeFormatter(locale)

    if (absSeconds < 60) {
        return formatter.format(diffSeconds, 'second')
    }

    const diffMinutes = Math.round(diffSeconds / 60)
    if (Math.abs(diffMinutes) < 60) {
        return formatter.format(diffMinutes, 'minute')
    }

    const diffHours = Math.round(diffSeconds / 3600)
    if (Math.abs(diffHours) < 24) {
        return formatter.format(diffHours, 'hour')
    }

    const diffDays = Math.round(diffSeconds / 86400)
    if (Math.abs(diffDays) < 7) {
        return formatter.format(diffDays, 'day')
    }

    const diffWeeks = Math.round(diffDays / 7)
    if (Math.abs(diffWeeks) < 5) {
        return formatter.format(diffWeeks, 'week')
    }

    const diffMonths = Math.round(diffDays / 30)
    if (Math.abs(diffMonths) < 12) {
        return formatter.format(diffMonths, 'month')
    }

    const diffYears = Math.round(diffDays / 365)
    return formatter.format(diffYears, 'year')
}

export function formatDate(
    value: string | number | Date | null | undefined,
    ctx: Partial<TabulaFormatterContext> & {
        format?: 'date' | 'datetime' | 'relative' | (string & {}) | undefined
        emptyText?: string | undefined
        now?: Date | undefined
    } = {},
    overrides?: TabulaFormatters,
): string {
    const locale = ctx.locale || 'en'
    const timezone = ctx.timezone || 'UTC'
    const format = ctx.format ?? 'date'

    if (format === 'relative' && overrides?.relativeDate) {
        return overrides.relativeDate(value, {
            locale,
            timezone,
            format,
            ...(ctx.column !== undefined ? { column: ctx.column } : {}),
            ...(ctx.row !== undefined ? { row: ctx.row } : {}),
        })
    }

    if (format !== 'relative' && overrides?.date) {
        return overrides.date(value, {
            locale,
            timezone,
            format,
            ...(ctx.column !== undefined ? { column: ctx.column } : {}),
            ...(ctx.row !== undefined ? { row: ctx.row } : {}),
        })
    }

    if (value === null || value === undefined || value === '') {
        return ctx.emptyText ?? '—'
    }

    const parsed = parseDateValue(value)
    if (!parsed) {
        return String(value)
    }

    if (format === 'relative') {
        return formatRelativeTime(parsed, locale, ctx.now ?? new Date())
    }

    if (format === 'datetime') {
        return getCachedDateFormatter(locale, {
            month: 'short',
            day: 'numeric',
            year: 'numeric',
            hour: '2-digit',
            minute: '2-digit',
            timeZone: timezone,
        }).format(parsed)
    }

    return getCachedDateFormatter(locale, {
        month: 'short',
        day: 'numeric',
        year: 'numeric',
        timeZone: timezone,
    }).format(parsed)
}

function lookupNestedTranslation(
    source: Record<string, unknown>,
    key: string,
): string | undefined {
    const direct = source[key]
    if (typeof direct === 'string') {
        return direct
    }

    const segments = key.split('.')
    let cursor: unknown = source
    for (const segment of segments) {
        if (cursor === null || typeof cursor !== 'object' || Array.isArray(cursor)) {
            return undefined
        }
        cursor = (cursor as Record<string, unknown>)[segment]
    }

    return typeof cursor === 'string' ? cursor : undefined
}

function interpolateParams(
    template: string,
    params?: Record<string, string | number>,
): string {
    if (!params) {
        return template
    }

    return template.replace(/:([A-Za-z0-9_]+)/g, (match: string, key: string) => {
        if (!Object.hasOwn(params, key)) {
            return match
        }
        const value = params[key]
        return value !== undefined ? String(value) : match
    })
}

export function translate(
    schema: TableSchema | null | undefined,
    pluginTranslator: TabulaTranslator | undefined,
    key: string,
    params?: Record<string, string | number>,
): string {
    if (pluginTranslator) {
        const translated = pluginTranslator(key, params)
        if (translated !== key) {
            return translated
        }
    }

    if (schema?.i18n) {
        const fromSchema = lookupNestedTranslation(schema.i18n, key)
        if (fromSchema !== undefined) {
            return interpolateParams(fromSchema, params)
        }
    }

    const fallback = DEFAULT_I18N[key] ?? key
    return interpolateParams(fallback, params)
}

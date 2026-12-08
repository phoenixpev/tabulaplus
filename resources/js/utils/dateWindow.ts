import {
    computeDateWindowRange,
    formatDateWindowLabel,
    formatUtcIsoDate,
    getCachedDateFormatter,
    parseUtcIsoDate,
    toIsoDateString,
} from '../formatters'
import type { DatePeriod } from '../types/schema'
import type { DateWindowMeta } from '../types/wire'

export const DATE_PERIOD_VALUES: readonly DatePeriod[] = ['month', 'week', 'day', 'quarter']

export const DATE_PERIOD_OPTIONS: ReadonlyArray<{ value: DatePeriod; i18nKey: string }> = [
    { value: 'month', i18nKey: 'pagination.period_month' },
    { value: 'week', i18nKey: 'pagination.period_week' },
    { value: 'day', i18nKey: 'pagination.period_day' },
    { value: 'quarter', i18nKey: 'pagination.period_quarter' },
]

export interface CalendarDayCell {
    iso: string
    dayNumber: number
    inCurrentMonth: boolean
}

export interface ResolveDateWindowLabelOptions {
    metaWindow?: DateWindowMeta | null | undefined
    queryDateStart?: string | null | undefined
    queryDateEnd?: string | null | undefined
    queryDatePeriod?: DatePeriod | null | undefined
    queryNow?: string | null | undefined
    activePeriod: DatePeriod
    locale: string
    fallbackAnchorIso?: string | undefined
}

/** Resolves a formatted date-window header label from wire metadata and active query bounds. */
export function resolveDateWindowLabel(options: ResolveDateWindowLabelOptions): string {
    const win = options.metaWindow
    const qStart = toIsoDateString(options.queryDateStart)
    const qEnd = toIsoDateString(options.queryDateEnd)

    if (
        win &&
        win.label !== '' &&
        (!qStart || qStart === win.start) &&
        (!options.queryDatePeriod || options.queryDatePeriod === win.period)
    ) {
        return win.label
    }

    if (qStart) {
        const range = qEnd
            ? { start: qStart, end: qEnd }
            : computeDateWindowRange(options.activePeriod, qStart)
        return formatDateWindowLabel(
            range.start,
            range.end,
            options.activePeriod,
            options.locale || 'en',
        )
    }

    if (win?.start) {
        return formatDateWindowLabel(
            win.start,
            win.end,
            options.activePeriod,
            options.locale || 'en',
        )
    }

    const anchor =
        options.fallbackAnchorIso ??
        toIsoDateString(options.queryNow) ??
        formatUtcIsoDate(new Date())
    const fallbackRange = computeDateWindowRange(options.activePeriod, anchor)
    return formatDateWindowLabel(
        fallbackRange.start,
        fallbackRange.end,
        options.activePeriod,
        options.locale || 'en',
    )
}

/** Resolves the calendar header title for `day`, `week`, or `month` mode using UTC formatting. */
export function resolveCalendarPeriodTitle(options: {
    mode: 'day' | 'week' | 'month'
    anchorDay: string
    locale: string
    metaWindow?: DateWindowMeta | null | undefined
    queryDateStart?: string | null | undefined
}): string {
    const win = options.metaWindow
    if (
        win &&
        win.label &&
        (!options.queryDateStart || options.queryDateStart === win.start) &&
        win.period === options.mode
    ) {
        return win.label
    }
    const date = parseUtcIsoDate(options.anchorDay)
    const locale = options.locale || 'en'
    if (options.mode === 'day') {
        return getCachedDateFormatter(
            locale,
            () => ({
                weekday: 'short',
                month: 'short',
                day: 'numeric',
                year: 'numeric',
                timeZone: 'UTC',
            }),
            `${locale}|cal:day|UTC`,
        ).format(date)
    }
    return getCachedDateFormatter(
        locale,
        () => ({
            month: 'long',
            year: 'numeric',
            timeZone: 'UTC',
        }),
        `${locale}|cal:month|UTC`,
    ).format(date)
}

/** Shifts a UTC ISO anchor date backward or forward by one calendar day, week, or month. */
export function stepCalendarAnchor(
    mode: 'day' | 'week' | 'month',
    anchorIso: string,
    delta: -1 | 1,
): string {
    const current = parseUtcIsoDate(anchorIso)
    if (mode === 'day') {
        current.setUTCDate(current.getUTCDate() + delta)
    } else if (mode === 'week') {
        current.setUTCDate(current.getUTCDate() + delta * 7)
    } else {
        current.setUTCMonth(current.getUTCMonth() + delta, 1)
    }
    return formatUtcIsoDate(current)
}

/** Builds localized weekday column headers starting on Sunday. */
export function buildWeekdayHeaders(locale: string): string[] {
    const baseSunday = new Date(Date.UTC(2026, 0, 4))
    const resolvedLocale = locale || 'en'
    const fmt = getCachedDateFormatter(
        resolvedLocale,
        () => ({
            weekday: 'short',
            timeZone: 'UTC',
        }),
        `${resolvedLocale}|cal:weekday|UTC`,
    )
    return Array.from({ length: 7 }, (_, i) => {
        const d = new Date(baseSunday)
        d.setUTCDate(baseSunday.getUTCDate() + i)
        return fmt.format(d)
    })
}

/** Builds the grid of visible calendar day cells (1 day, 7-day week, or 42-cell month matrix). */
export function buildCalendarVisibleDays(
    mode: 'day' | 'week' | 'month',
    anchorIso: string,
): CalendarDayCell[] {
    const current = parseUtcIsoDate(anchorIso)
    if (mode === 'day') {
        return [
            {
                iso: formatUtcIsoDate(current),
                dayNumber: current.getUTCDate(),
                inCurrentMonth: true,
            },
        ]
    }

    if (mode === 'week') {
        const sunday = new Date(current)
        sunday.setUTCDate(current.getUTCDate() - current.getUTCDay())
        return Array.from({ length: 7 }, (_, i) => {
            const d = new Date(sunday)
            d.setUTCDate(sunday.getUTCDate() + i)
            return {
                iso: formatUtcIsoDate(d),
                dayNumber: d.getUTCDate(),
                inCurrentMonth: d.getUTCMonth() === current.getUTCMonth(),
            }
        })
    }

    const firstOfMonth = new Date(Date.UTC(current.getUTCFullYear(), current.getUTCMonth(), 1))
    const startOffset = firstOfMonth.getUTCDay()
    const gridStart = new Date(firstOfMonth)
    gridStart.setUTCDate(firstOfMonth.getUTCDate() - startOffset)

    return Array.from({ length: 42 }, (_, i) => {
        const d = new Date(gridStart)
        d.setUTCDate(gridStart.getUTCDate() + i)
        return {
            iso: formatUtcIsoDate(d),
            dayNumber: d.getUTCDate(),
            inCurrentMonth: d.getUTCMonth() === current.getUTCMonth(),
        }
    })
}

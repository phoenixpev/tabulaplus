import type { FilterValue } from '../types/state'
import type {
    ChartCrossFilterMeta,
    ChartSeriesCrossFilterMeta,
    TableChartPoint,
    TableChartSeries,
} from '../types/wire'
import { normalizeChartPoints } from './chartGeometry'

export const OTHER_BUCKET_KEY = '__tabula_other__'

export type ChartDateBucket = 'day' | 'week' | 'month' | 'quarter' | 'year'

export interface DateBucketRange {
    from: string
    to: string
}

const DAY_RE = /^(\d{4})-(\d{2})-(\d{2})$/
const WEEK_RE = /^(\d{4})-W(\d{2})$/
const MONTH_RE = /^(\d{4})-(\d{2})$/
const QUARTER_RE = /^(\d{4})-Q([1-4])$/
const YEAR_RE = /^(\d{4})$/

function pad2(value: number): string {
    return String(value).padStart(2, '0')
}

function pad4(value: number): string {
    return String(value).padStart(4, '0')
}

function formatUtcIsoDate(date: Date): string {
    return `${pad4(date.getUTCFullYear())}-${pad2(date.getUTCMonth() + 1)}-${pad2(date.getUTCDate())}`
}

function isValidCalendarDate(year: number, month: number, day: number): boolean {
    if (year < 1 || month < 1 || month > 12 || day < 1 || day > 31) {
        return false
    }
    const check = new Date(Date.UTC(year, month - 1, day))
    return (
        check.getUTCFullYear() === year &&
        check.getUTCMonth() === month - 1 &&
        check.getUTCDate() === day
    )
}

/**
 * Converts a server-emitted chart/pivot date bucket key into an exact inclusive
 * ISO-8601 `{ from, to }` calendar range (UTC). Returns `null` for malformed or
 * out-of-range keys (including invalid ISO week 53 and non-leap Feb 29).
 */
export function dateBucketKeyToRange(
    bucketKey: string,
    bucket: ChartDateBucket,
): DateBucketRange | null {
    const trimmed = bucketKey.trim()
    if (trimmed === '') {
        return null
    }

    switch (bucket) {
        case 'day': {
            const match = DAY_RE.exec(trimmed)
            if (!match) {
                return null
            }
            const year = Number(match[1])
            const month = Number(match[2])
            const day = Number(match[3])
            if (!isValidCalendarDate(year, month, day)) {
                return null
            }
            return { from: trimmed, to: trimmed }
        }
        case 'week': {
            const match = WEEK_RE.exec(trimmed)
            if (!match) {
                return null
            }
            const isoYear = Number(match[1])
            const isoWeek = Number(match[2])
            if (isoYear < 1 || isoWeek < 1 || isoWeek > 53) {
                return null
            }
            // Jan 4 is always inside ISO week 1 of isoYear.
            const jan4 = new Date(Date.UTC(isoYear, 0, 4))
            const jan4Weekday = jan4.getUTCDay() === 0 ? 7 : jan4.getUTCDay()
            const monday = new Date(jan4)
            monday.setUTCDate(jan4.getUTCDate() - (jan4Weekday - 1) + (isoWeek - 1) * 7)

            // Verify ISO week 53 belongs to isoYear (its Thursday falls in isoYear).
            if (isoWeek === 53) {
                const thursday = new Date(monday)
                thursday.setUTCDate(monday.getUTCDate() + 3)
                if (thursday.getUTCFullYear() !== isoYear) {
                    return null
                }
            }

            const sunday = new Date(monday)
            sunday.setUTCDate(monday.getUTCDate() + 6)
            return {
                from: formatUtcIsoDate(monday),
                to: formatUtcIsoDate(sunday),
            }
        }
        case 'month': {
            const match = MONTH_RE.exec(trimmed)
            if (!match) {
                return null
            }
            const year = Number(match[1])
            const month = Number(match[2])
            if (year < 1 || month < 1 || month > 12) {
                return null
            }
            const lastDay = new Date(Date.UTC(year, month, 0)).getUTCDate()
            return {
                from: `${pad4(year)}-${pad2(month)}-01`,
                to: `${pad4(year)}-${pad2(month)}-${pad2(lastDay)}`,
            }
        }
        case 'quarter': {
            const match = QUARTER_RE.exec(trimmed)
            if (!match) {
                return null
            }
            const year = Number(match[1])
            const quarter = Number(match[2])
            if (year < 1 || quarter < 1 || quarter > 4) {
                return null
            }
            const startMonth = (quarter - 1) * 3 + 1
            const endMonth = startMonth + 2
            const endDay = new Date(Date.UTC(year, endMonth, 0)).getUTCDate()
            return {
                from: `${pad4(year)}-${pad2(startMonth)}-01`,
                to: `${pad4(year)}-${pad2(endMonth)}-${pad2(endDay)}`,
            }
        }
        case 'year': {
            const match = YEAR_RE.exec(trimmed)
            if (!match) {
                return null
            }
            const year = Number(match[1])
            if (year < 1) {
                return null
            }
            return {
                from: `${pad4(year)}-01-01`,
                to: `${pad4(year)}-12-31`,
            }
        }
    }
}

/**
 * Parses a boolean filter token from a chart/pivot bucket key or transformed value.
 * Returns `null` for unrecognized tokens (fail-closed).
 */
export function parseCrossFilterBoolean(raw: unknown): boolean | null {
    if (typeof raw === 'boolean') {
        return raw
    }
    if (typeof raw === 'number') {
        if (raw === 1) return true
        if (raw === 0) return false
        return null
    }
    if (typeof raw === 'string') {
        const normalized = raw.trim().toLowerCase()
        if (normalized === '1' || normalized === 'true' || normalized === 'yes') {
            return true
        }
        if (normalized === '0' || normalized === 'false' || normalized === 'no') {
            return false
        }
    }
    return null
}

function isNonEmptyDateRange(value: unknown): value is DateBucketRange {
    if (value === null || typeof value !== 'object' || Array.isArray(value)) {
        return false
    }
    const record = value as Record<string, unknown>
    return (
        typeof record['from'] === 'string' &&
        record['from'].trim() !== '' &&
        typeof record['to'] === 'string' &&
        record['to'].trim() !== ''
    )
}

function isSameDateRange(current: FilterValue | undefined, target: DateBucketRange): boolean {
    if (current === null || current === undefined || typeof current !== 'object' || Array.isArray(current)) {
        return false
    }
    const record = current as Record<string, unknown>
    return record['from'] === target.from && record['to'] === target.to
}

function toStringArray(current: FilterValue | undefined): string[] {
    if (Array.isArray(current)) {
        return current.map((item) => String(item)).filter((item) => item !== '')
    }
    if (typeof current === 'string' && current !== '') {
        return [current]
    }
    return []
}

function resolvePointFilterValue(
    meta: ChartCrossFilterMeta,
    point: TableChartPoint,
): FilterValue | undefined {
    if (point.key === OTHER_BUCKET_KEY) {
        return undefined
    }

    const hasExplicitTransformValue = Object.hasOwn(point, 'filter_value')
    if (meta.has_transform === true || hasExplicitTransformValue) {
        if (!hasExplicitTransformValue) {
            return undefined
        }
        const transformed = point.filter_value
        if (transformed === undefined || transformed === null) {
            return undefined
        }
        if (meta.filter_type === 'boolean') {
            const parsed = parseCrossFilterBoolean(transformed)
            return parsed === null ? undefined : parsed
        }
        if (meta.filter_type === 'date_range') {
            return isNonEmptyDateRange(transformed) ? { from: transformed.from, to: transformed.to } : undefined
        }
        if (Array.isArray(transformed)) {
            const normalized = transformed
                .filter((entry): entry is string | number => typeof entry === 'string' || typeof entry === 'number')
                .map(String)
                .filter((entry) => entry !== '')
            return normalized.length > 0 ? normalized : undefined
        }
        if (typeof transformed === 'string') {
            return transformed !== '' ? transformed : undefined
        }
        if (typeof transformed === 'number') {
            return Number.isFinite(transformed) ? transformed : undefined
        }
        return undefined
    }

    if (point.key === undefined || point.key === null || point.key === '') {
        return undefined
    }

    switch (meta.filter_type) {
        case 'date_range': {
            if (!meta.date_bucket) {
                return undefined
            }
            return dateBucketKeyToRange(point.key, meta.date_bucket) ?? undefined
        }
        case 'boolean': {
            const parsed = parseCrossFilterBoolean(point.key)
            return parsed === null ? undefined : parsed
        }
        case 'select':
        case 'multi_select':
            return point.key
    }
}

function isSingleFilterActive(
    meta: ChartCrossFilterMeta | ChartSeriesCrossFilterMeta,
    targetValue: FilterValue,
    currentFilters: Record<string, FilterValue>,
): boolean {
    const current = currentFilters[meta.filter_key]
    if (current === undefined || current === null) {
        return false
    }

    switch (meta.filter_type) {
        case 'multi_select': {
            const activeList = toStringArray(current)
            if (activeList.length === 0) {
                return false
            }
            if (Array.isArray(targetValue)) {
                const targets = targetValue.map(String)
                return targets.length > 0 && targets.every((item) => activeList.includes(item))
            }
            return activeList.includes(String(targetValue))
        }
        case 'boolean': {
            const currentBool = parseCrossFilterBoolean(current)
            const targetBool = parseCrossFilterBoolean(targetValue)
            return currentBool !== null && targetBool !== null && currentBool === targetBool
        }
        case 'date_range':
            return isNonEmptyDateRange(targetValue) && isSameDateRange(current, targetValue)
        case 'select':
            return String(current) === String(targetValue)
    }
}

function applyOrToggleFilterValue(
    meta: ChartCrossFilterMeta | ChartSeriesCrossFilterMeta,
    targetValue: FilterValue,
    currentFilters: Record<string, FilterValue>,
    mode: 'toggle' | 'ensure_on' | 'ensure_off',
): FilterValue | undefined {
    const current = currentFilters[meta.filter_key]

    if (meta.filter_type === 'multi_select') {
        const activeList = toStringArray(current)
        const targetItems = Array.isArray(targetValue)
            ? targetValue.map(String).filter((item) => item !== '')
            : [String(targetValue)].filter((item) => item !== '')
        if (targetItems.length === 0) {
            return activeList.length > 0 ? activeList : undefined
        }
        const allPresent = targetItems.every((item) => activeList.includes(item))
        if (mode === 'ensure_on' || (mode === 'toggle' && !allPresent)) {
            const merged = [...activeList]
            for (const item of targetItems) {
                if (!merged.includes(item)) {
                    merged.push(item)
                }
            }
            return merged.length > 0 ? merged : undefined
        }
        const removed = activeList.filter((item) => !targetItems.includes(item))
        return removed.length > 0 ? removed : undefined
    }

    const active = isSingleFilterActive(meta, targetValue, currentFilters)
    if (mode === 'ensure_on') {
        return targetValue
    }
    if (mode === 'ensure_off') {
        return active ? undefined : current === null ? undefined : current
    }
    return active ? undefined : targetValue
}

/** Encodes a collision-free `(seriesKey, pointKey)` key for multi-series active state matching. */
export function toChartCompositeKey(seriesKey: string, pointKey: string): string {
    return `${encodeURIComponent(seriesKey)}::${encodeURIComponent(pointKey)}`
}

/**
 * Returns `true` strictly when a chart point can safely cross-filter the table.
 * Fails closed for missing `cross_filter` meta, `__tabula_other__`, empty/null keys,
 * unresolved transformed values, and invalid date/boolean tokens.
 */
export function isChartPointInteractive(
    series: TableChartSeries,
    point: TableChartPoint,
): boolean {
    const cf = series.meta?.cross_filter
    if (!cf || cf.enabled !== true || cf.filter_key.trim() === '') {
        return false
    }
    const seriesCf = series.meta?.series_cross_filter
    if (seriesCf && seriesCf.enabled === true) {
        if (seriesCf.filter_key.trim() === '' || seriesCf.series_value === '') {
            return false
        }
        if (
            seriesCf.filter_type === 'boolean' &&
            parseCrossFilterBoolean(seriesCf.series_value) === null
        ) {
            return false
        }
    }
    return resolvePointFilterValue(cf, point) !== undefined
}

function resolveSeriesCrossFilterValue(meta: ChartSeriesCrossFilterMeta): FilterValue | undefined {
    if (meta.enabled !== true || meta.filter_key.trim() === '' || meta.series_value === '') {
        return undefined
    }
    if (meta.filter_type === 'boolean') {
        const parsed = parseCrossFilterBoolean(meta.series_value)
        return parsed === null ? undefined : parsed
    }
    return meta.series_value
}

/**
 * Returns `true` when the given point's cross-filter value (and optional series
 * cross-filter value on multi-series charts) is currently active in `currentFilters`.
 */
export function isChartPointActive(
    series: TableChartSeries,
    point: TableChartPoint,
    currentFilters: Record<string, FilterValue>,
): boolean {
    const cf = series.meta?.cross_filter
    if (!cf || cf.enabled !== true) {
        return false
    }
    const bucketVal = resolvePointFilterValue(cf, point)
    if (bucketVal === undefined) {
        return false
    }
    if (!isSingleFilterActive(cf, bucketVal, currentFilters)) {
        return false
    }

    const seriesCf = series.meta?.series_cross_filter
    if (seriesCf && seriesCf.enabled === true) {
        const seriesVal = resolveSeriesCrossFilterValue(seriesCf)
        if (seriesVal === undefined) {
            return false
        }
        return isSingleFilterActive(seriesCf, seriesVal, currentFilters)
    }

    return true
}

/** Returns the active bucket keys for a chart series against `currentFilters`. */
export function resolveActiveChartBucketKeys(
    series: TableChartSeries,
    currentFilters: Record<string, FilterValue>,
): string[] {
    const keys: string[] = []
    for (const point of normalizeChartPoints(series)) {
        if (
            point.key !== undefined &&
            point.key !== OTHER_BUCKET_KEY &&
            isChartPointActive(series, point, currentFilters)
        ) {
            keys.push(point.key)
        }
    }
    return keys
}

/** Returns composite `toChartCompositeKey(seriesKey, pointKey)` keys active across multiple series. */
export function resolveActiveChartCompositeKeys(
    seriesList: readonly TableChartSeries[],
    currentFilters: Record<string, FilterValue>,
): string[] {
    const active: string[] = []
    for (const series of seriesList) {
        for (const point of normalizeChartPoints(series)) {
            if (
                point.key !== undefined &&
                point.key !== OTHER_BUCKET_KEY &&
                isChartPointActive(series, point, currentFilters)
            ) {
                active.push(toChartCompositeKey(series.key, point.key))
            }
        }
    }
    return active
}

/** Returns unique filter keys governed by a chart's bucket and series cross-filters. */
export function getChartCrossFilterKeys(series: TableChartSeries): string[] {
    const keys: string[] = []
    const cf = series.meta?.cross_filter
    if (cf?.enabled === true && cf.filter_key.trim() !== '') {
        keys.push(cf.filter_key)
    }
    const seriesCf = series.meta?.series_cross_filter
    if (
        seriesCf?.enabled === true &&
        seriesCf.filter_key.trim() !== '' &&
        !keys.includes(seriesCf.filter_key)
    ) {
        keys.push(seriesCf.filter_key)
    }
    return keys
}

/** Returns `true` if any filter key bound by `series` currently has an active filter value. */
export function isChartCrossFilterActive(
    series: TableChartSeries,
    currentFilters: Record<string, FilterValue>,
): boolean {
    const keys = getChartCrossFilterKeys(series)
    return keys.some((key) => {
        const val = currentFilters[key]
        if (val === undefined || val === null || val === '') {
            return false
        }
        if (Array.isArray(val)) {
            return val.length > 0
        }
        return true
    })
}

/** Returns a single-commit patch clearing every filter key bound by the given series list. */
export function buildClearChartCrossFilterPatch(
    seriesOrList: TableChartSeries | readonly TableChartSeries[],
): Record<string, undefined> {
    const list = Array.isArray(seriesOrList) ? seriesOrList : [seriesOrList]
    const patch: Record<string, undefined> = {}
    for (const series of list) {
        for (const key of getChartCrossFilterKeys(series)) {
            patch[key] = undefined
        }
    }
    return patch
}

/**
 * Computes an atomic filter patch for clicking a single-series or multi-series
 * composite chart point. `MultiSelectFilter` plain clicks toggle membership in
 * the selected array; scalar filters toggle on/off.
 */
export function resolveCompositeChartPointFilterPatch(
    series: TableChartSeries,
    point: TableChartPoint,
    currentFilters: Record<string, FilterValue>,
): Record<string, FilterValue | undefined> | null {
    const cf = series.meta?.cross_filter
    if (!cf || cf.enabled !== true || cf.filter_key.trim() === '') {
        return null
    }
    const bucketVal = resolvePointFilterValue(cf, point)
    if (bucketVal === undefined) {
        return null
    }

    const seriesCf = series.meta?.series_cross_filter
    if (!seriesCf || seriesCf.enabled !== true) {
        return {
            [cf.filter_key]: applyOrToggleFilterValue(cf, bucketVal, currentFilters, 'toggle'),
        }
    }

    const seriesVal = resolveSeriesCrossFilterValue(seriesCf)
    if (seriesVal === undefined) {
        return null
    }

    // Degenerate case: both bucket and series target the same filter key.
    if (seriesCf.filter_key === cf.filter_key) {
        if (cf.filter_type === 'multi_select') {
            const combined = Array.from(
                new Set([
                    ...(Array.isArray(bucketVal) ? bucketVal.map(String) : [String(bucketVal)]),
                    String(seriesVal),
                ]),
            )
            return {
                [cf.filter_key]: applyOrToggleFilterValue(cf, combined, currentFilters, 'toggle'),
            }
        }
        return {
            [cf.filter_key]: applyOrToggleFilterValue(cf, bucketVal, currentFilters, 'toggle'),
        }
    }

    const bucketActive = isSingleFilterActive(cf, bucketVal, currentFilters)
    const seriesActive = isSingleFilterActive(seriesCf, seriesVal, currentFilters)

    if (bucketActive && seriesActive) {
        const nextBucket = applyOrToggleFilterValue(cf, bucketVal, currentFilters, 'ensure_off')
        // Keep series filter active if other buckets remain selected in a multi-select bucket filter.
        const nextSeries =
            nextBucket === undefined
                ? applyOrToggleFilterValue(seriesCf, seriesVal, currentFilters, 'ensure_off')
                : applyOrToggleFilterValue(seriesCf, seriesVal, currentFilters, 'ensure_on')
        return {
            [cf.filter_key]: nextBucket,
            [seriesCf.filter_key]: nextSeries,
        }
    }

    return {
        [cf.filter_key]: applyOrToggleFilterValue(cf, bucketVal, currentFilters, 'ensure_on'),
        [seriesCf.filter_key]: applyOrToggleFilterValue(
            seriesCf,
            seriesVal,
            currentFilters,
            'ensure_on',
        ),
    }
}

/**
 * Computes the filter patch (`{ [filterKey]: nextValue | undefined }`) produced
 * by clicking a chart point. Returns `null` when the point is non-interactive.
 */
export function resolveChartPointFilterPatch(
    series: TableChartSeries,
    point: TableChartPoint,
    currentFilters: Record<string, FilterValue>,
): Record<string, FilterValue | undefined> | null {
    return resolveCompositeChartPointFilterPatch(series, point, currentFilters)
}

import type {
    FilterValue,
    NonPaginatedTableQueryState,
    SortClause,
    TableQueryState,
} from '../types/state'

const VALID_ISO_DATE_RE = /^\d{4}-\d{2}-\d{2}$/

/**
 * Returns true if `value` is a valid calendar ISO date string (`YYYY-MM-DD`).
 */
export function isValidCalendarIsoDate(value: unknown): value is string {
    if (typeof value !== 'string' || !VALID_ISO_DATE_RE.test(value)) {
        return false
    }
    const [yStr, mStr, dStr] = value.split('-')
    const year = Number(yStr)
    const month = Number(mStr)
    const day = Number(dStr)
    const date = new Date(Date.UTC(year, month - 1, day))
    return (
        date.getUTCFullYear() === year &&
        date.getUTCMonth() === month - 1 &&
        date.getUTCDate() === day
    )
}

/**
 * Recursively checks whether a filter/query value is logically empty.
 * Handles scalars, nested arrays, Query Builder `{ combinator, rules }` AST nodes,
 * and nested plain objects.
 */
export function isEmptyFilterValue(value: unknown): boolean {
    if (value === null || value === undefined || value === '') {
        return true
    }

    if (Array.isArray(value)) {
        return value.length === 0 || value.every(isEmptyFilterValue)
    }

    if (typeof value === 'object') {
        if (
            'combinator' in value &&
            'rules' in value &&
            Array.isArray((value as { rules: unknown }).rules)
        ) {
            const rules = (value as { rules: unknown[] }).rules
            return rules.length === 0 || rules.every(isEmptyFilterValue)
        }
        return Object.values(value).every(isEmptyFilterValue)
    }

    return false
}

/**
 * Returns a new filter map omitting all logically empty entries.
 */
export function cleanFilterMap(
    filters: Record<string, FilterValue>,
): Record<string, FilterValue> {
    const cleaned: Record<string, FilterValue> = {}
    for (const [key, val] of Object.entries(filters)) {
        if (!isEmptyFilterValue(val)) {
            cleaned[key] = val
        }
    }
    return cleaned
}

const UNSAFE_VIEW_OPTION_KEYS = new Set(['__proto__', 'constructor', 'prototype'])

/**
 * Normalizes `view_options` by sorting keys, stripping prototype-pollution keys and
 * empty (`''` / `undefined`) entries, and returning `undefined` when nothing remains.
 */
export function sanitizeViewOptions(
    viewOptions: Readonly<Record<string, unknown>> | null | undefined,
): Record<string, string | number | boolean | null> | undefined {
    if (
        viewOptions === null ||
        viewOptions === undefined ||
        typeof viewOptions !== 'object' ||
        Array.isArray(viewOptions)
    ) {
        return undefined
    }
    const cleaned: Record<string, string | number | boolean | null> = {}
    let count = 0
    for (const key of Object.keys(viewOptions).sort()) {
        if (UNSAFE_VIEW_OPTION_KEYS.has(key)) {
            continue
        }
        const value = viewOptions[key]
        if (
            value === null ||
            typeof value === 'string' ||
            typeof value === 'number' ||
            typeof value === 'boolean'
        ) {
            if (typeof value === 'number' && !Number.isFinite(value)) {
                continue
            }
            if (value === '') {
                continue
            }
            cleaned[key] = value
            count++
        }
    }
    return count > 0 ? cleaned : undefined
}

/**
 * Creates a shallow-isolated copy of a `TableQueryState` (cloning sort clauses,
 * filter map, filter presets, and non-empty view_options).
 */
export function cloneQueryState(state: TableQueryState): TableQueryState {
    const viewOptions = sanitizeViewOptions(state.view_options)
    return {
        page: state.page,
        cursor: state.cursor,
        per_page: state.per_page,
        sort: state.sort.map((clause) => ({ ...clause })),
        search: state.search,
        filters: { ...state.filters },
        tab: state.tab,
        filter_presets: [...state.filter_presets],
        group_by: state.group_by,
        view: state.view,
        mode: state.mode,
        now: state.now,
        timezone: state.timezone,
        ...(state.date_start !== undefined ? { date_start: state.date_start } : {}),
        ...(state.date_end !== undefined ? { date_end: state.date_end } : {}),
        ...(state.date_period !== undefined ? { date_period: state.date_period } : {}),
        ...(state.compare !== undefined ? { compare: state.compare } : {}),
        ...(state.compare_start !== undefined ? { compare_start: state.compare_start } : {}),
        ...(state.compare_end !== undefined ? { compare_end: state.compare_end } : {}),
        ...(viewOptions !== undefined ? { view_options: viewOptions } : {}),
    }
}

/**
 * Strips pagination fields (`page`, `cursor`, `per_page`) from a `TableQueryState`
 * for action/export payloads operating across filtered cohorts.
 */
export function toNonPaginatedQueryState(state: TableQueryState): NonPaginatedTableQueryState {
    const viewOptions = sanitizeViewOptions(state.view_options)
    return {
        sort: state.sort.map((clause) => ({ ...clause })),
        search: state.search,
        filters: { ...state.filters },
        tab: state.tab,
        filter_presets: [...state.filter_presets],
        group_by: state.group_by,
        view: state.view,
        mode: state.mode,
        now: state.now,
        timezone: state.timezone,
        ...(state.date_start ? { date_start: state.date_start } : {}),
        ...(state.date_end ? { date_end: state.date_end } : {}),
        ...(state.date_period ? { date_period: state.date_period } : {}),
        ...(state.compare ? { compare: state.compare } : {}),
        ...(state.compare === 'custom' && state.compare_start
            ? { compare_start: state.compare_start }
            : {}),
        ...(state.compare === 'custom' && state.compare_end
            ? { compare_end: state.compare_end }
            : {}),
        ...(viewOptions !== undefined ? { view_options: viewOptions } : {}),
    }
}

/**
 * Compares two sort clause lists by ordered column and direction.
 */
export function areSortsEqual(
    a: readonly SortClause[],
    b: readonly SortClause[],
): boolean {
    if (a.length !== b.length) {
        return false
    }
    return a.every(
        (entry, index) =>
            entry.column === b[index]?.column && entry.direction === b[index]?.direction,
    )
}

/**
 * Appends a filter or nested query parameter entry into `URLSearchParams`
 * using Laravel bracket notation (`key[]`, `key[index][subKey]`, `1`/`0` booleans),
 * skipping logically empty values.
 */
export function appendSerializedQueryEntry(
    params: URLSearchParams,
    key: string,
    value: unknown,
): void {
    if (isEmptyFilterValue(value)) {
        return
    }

    if (Array.isArray(value)) {
        const nonEmpty = value.filter((item) => !isEmptyFilterValue(item))
        if (nonEmpty.length === 0) {
            return
        }
        if (nonEmpty.some((item) => item !== null && typeof item === 'object')) {
            nonEmpty.forEach((item, index) => {
                appendSerializedQueryEntry(params, `${key}[${index}]`, item)
            })
            return
        }
        for (const item of nonEmpty) {
            params.append(`${key}[]`, String(item))
        }
        return
    }

    if (typeof value === 'object' && value !== null) {
        for (const [nestedKey, nestedVal] of Object.entries(value)) {
            appendSerializedQueryEntry(params, `${key}[${nestedKey}]`, nestedVal)
        }
        return
    }

    if (typeof value === 'boolean') {
        params.set(key, value ? '1' : '0')
        return
    }

    params.set(key, String(value))
}

/**
 * Builds a deterministic fingerprint of the non-pagination fields in `TableQueryState`
 * to detect when selection/expansion resets are needed.
 */
export function resetFingerprint(state: TableQueryState): string {
    const viewOptions = sanitizeViewOptions(state.view_options)
    return JSON.stringify({
        per_page: state.per_page,
        sort: state.sort,
        search: state.search,
        filters: state.filters,
        tab: state.tab,
        filter_presets: state.filter_presets,
        group_by: state.group_by,
        view: state.view,
        mode: state.mode,
        date_start: state.date_start ?? null,
        date_end: state.date_end ?? null,
        date_period: state.date_period ?? null,
        compare: state.compare ?? null,
        compare_start: state.compare_start ?? null,
        compare_end: state.compare_end ?? null,
        ...(viewOptions !== undefined ? { view_options: viewOptions } : {}),
    })
}

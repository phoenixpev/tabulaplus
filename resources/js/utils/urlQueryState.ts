import type { ComparisonMode, DatePeriod, TableSchema } from '../types/schema'
import type { FilterValue, SortClause, TableQueryState, ViewOptionValue } from '../types/state'
import { resolveDefaultViewModeKey, resolveModePerPageConfig } from './gridPagination'
import { isPlainRecord } from './guards'
import {
    appendSerializedQueryEntry,
    areSortsEqual,
    isValidCalendarIsoDate,
    normalizeCurrencyParam,
    normalizeGroupByLevels,
    sanitizeViewOptions,
    shouldPreserveEmptyViewOptionArray,
} from './queryState'

export const UNPREFIXED_TABLE_KEYS = new Set([
    'page',
    'cursor',
    'per_page',
    'sort',
    'direction',
    'search',
    'tab',
    'presets',
    'filter_presets',
    'filters',
    'view',
    'mode',
    'group_by',
    'date_start',
    'date_end',
    'date_period',
    'compare',
    'compare_start',
    'compare_end',
    'view_options',
    'currency',
])

const UNSAFE_OBJECT_KEYS = new Set(['__proto__', 'constructor', 'prototype'])
const VALID_DATE_PERIODS = new Set<string>(['day', 'week', 'month', 'quarter'])

/** Returns true if a query parameter key belongs to this table's prefix scope (or unprefixed table keys). */
export function belongsToTableScope(paramKey: string, prefix: string | null): boolean {
    if (prefix !== null && prefix !== '') {
        return paramKey === prefix || paramKey.startsWith(`${prefix}[`)
    }

    const bracketIndex = paramKey.indexOf('[')
    const rootKey = bracketIndex === -1 ? paramKey : paramKey.slice(0, bracketIndex)
    return UNPREFIXED_TABLE_KEYS.has(rootKey)
}

/** Builds a bracket-notation parameter key scoped under an optional table prefix. */
export function scopedKey(prefix: string | null, segments: readonly string[]): string {
    const start = prefix !== null && prefix !== '' ? [prefix, ...segments] : segments
    const first = start[0] ?? ''
    if (start.length === 1) {
        return first
    }
    return `${first}${start
        .slice(1)
        .map((segment) => `[${segment}]`)
        .join('')}`
}

/** Returns true if a property name is unsafe against prototype pollution. */
export function isUnsafeObjectKey(key: string): boolean {
    return UNSAFE_OBJECT_KEYS.has(key)
}

/** Returns true if an object has contiguous zero-based integer keys ('0', '1', ...). */
export function isContiguousNumericRecord(value: unknown): value is Record<string, unknown> {
    if (!isPlainRecord(value)) {
        return false
    }
    const keys = Object.keys(value)
    if (keys.length === 0) {
        return false
    }
    for (let i = 0; i < keys.length; i++) {
        if (!Object.hasOwn(value, String(i))) {
            return false
        }
    }
    return true
}

/** Recursively normalizes bracket-parsed query structures while stripping unsafe keys. */
export function normalizeParsedFilterValue(
    value: unknown,
    key: string,
    inRules = false,
): unknown {
    const underRules = inRules || key === 'rules'

    if (Array.isArray(value)) {
        return value.map((item, index) =>
            normalizeParsedFilterValue(item, String(index), underRules),
        )
    }

    if (!isPlainRecord(value)) {
        return value
    }

    if (underRules && isContiguousNumericRecord(value)) {
        const length = Object.keys(value).length
        const items: unknown[] = []
        for (let i = 0; i < length; i++) {
            items.push(normalizeParsedFilterValue(value[String(i)], String(i), true))
        }
        return items
    }

    const normalized: Record<string, unknown> = {}
    for (const [subKey, subVal] of Object.entries(value)) {
        if (isUnsafeObjectKey(subKey)) {
            continue
        }
        normalized[subKey] = normalizeParsedFilterValue(subVal, subKey, underRules)
    }
    return normalized
}

/** Safely assigns a parsed query leaf into a nested object without prototype pollution. */
export function setNestedObjectValue(
    target: Record<string, unknown>,
    path: readonly string[],
    rawValue: string,
    isArrayAppend: boolean,
): void {
    if (path.length === 0 || path.some(isUnsafeObjectKey)) {
        return
    }

    let cursor: Record<string, unknown> = target
    for (let i = 0; i < path.length - 1; i++) {
        const segment = path[i]
        if (segment === undefined || isUnsafeObjectKey(segment)) {
            return
        }
        const existing = Object.hasOwn(cursor, segment) ? cursor[segment] : undefined
        if (!isPlainRecord(existing)) {
            cursor[segment] = {}
        }
        const nextCursor = Object.hasOwn(cursor, segment) ? cursor[segment] : undefined
        if (!isPlainRecord(nextCursor)) {
            return
        }
        cursor = nextCursor
    }

    const leaf = path[path.length - 1]
    if (leaf === undefined || isUnsafeObjectKey(leaf)) {
        return
    }

    if (isArrayAppend) {
        const current = Object.hasOwn(cursor, leaf) ? cursor[leaf] : undefined
        if (Array.isArray(current)) {
            current.push(rawValue)
        } else {
            cursor[leaf] = [rawValue]
        }
        return
    }

    cursor[leaf] = rawValue
}

/** Splits a bracketed parameter name such as `users[filters][status][]` into path segments. */
export function extractBracketSegments(paramKey: string): {
    segments: string[]
    isArrayAppend: boolean
} {
    const isArrayAppend = paramKey.endsWith('[]')
    const trimmed = isArrayAppend ? paramKey.slice(0, -2) : paramKey
    const firstBracket = trimmed.indexOf('[')

    if (firstBracket === -1) {
        return { segments: [trimmed], isArrayAppend }
    }

    const segments = [trimmed.slice(0, firstBracket)]
    const rest = trimmed.slice(firstBracket)
    const matcher = /\[([^\]]*)\]/g
    let match: RegExpExecArray | null
    while ((match = matcher.exec(rest)) !== null) {
        if (match[1] !== undefined) {
            segments.push(match[1])
        }
    }

    return { segments, isArrayAppend }
}

/** Serializes table query state into URLSearchParams while preserving unrelated host params. */
export function serializeUrlQueryParams(
    state: TableQueryState,
    schema: TableSchema,
    currentSearch = '',
): URLSearchParams {
    const params = new URLSearchParams(
        currentSearch.startsWith('?') ? currentSearch.slice(1) : currentSearch,
    )
    const prefix =
        schema.url_param_prefix !== null && schema.url_param_prefix !== ''
            ? schema.url_param_prefix
            : null

    const preserved = new URLSearchParams()
    for (const [key, value] of params.entries()) {
        if (!belongsToTableScope(key, prefix)) {
            preserved.append(key, value)
        }
    }

    if (schema.pagination_mode !== 'none') {
        if (state.cursor !== null && state.cursor !== '') {
            preserved.set(scopedKey(prefix, ['cursor']), state.cursor)
        } else if (state.page > 1) {
            preserved.set(scopedKey(prefix, ['page']), String(state.page))
        }

        const { defaultPerPage } = resolveModePerPageConfig(schema, state.mode)
        if (state.per_page !== defaultPerPage) {
            preserved.set(scopedKey(prefix, ['per_page']), String(state.per_page))
        }
    }

    if (state.search !== '') {
        preserved.set(scopedKey(prefix, ['search']), state.search)
    }

    if (!areSortsEqual(state.sort, schema.default_sort)) {
        state.sort.forEach((clause, index) => {
            preserved.set(scopedKey(prefix, ['sort', String(index), 'column']), clause.column)
            preserved.set(
                scopedKey(prefix, ['sort', String(index), 'direction']),
                clause.direction,
            )
        })
    }

    for (const [filterKey, filterVal] of Object.entries(state.filters)) {
        appendSerializedQueryEntry(preserved, scopedKey(prefix, ['filters', filterKey]), filterVal)
    }

    const defaultTab = schema.tabs[0]?.key ?? null
    if (state.tab !== null && state.tab !== '' && state.tab !== defaultTab) {
        preserved.set(scopedKey(prefix, ['tab']), state.tab)
    }

    for (const preset of state.filter_presets) {
        if (preset !== '') {
            preserved.append(`${scopedKey(prefix, ['presets'])}[]`, preset)
        }
    }

    const normalizedGroupLevels =
        state.group_by !== null && state.group_by !== ''
            ? normalizeGroupByLevels(state.group_by)
            : normalizeGroupByLevels(state.group_by_levels)
    if (normalizedGroupLevels.length > 0) {
        preserved.set(scopedKey(prefix, ['group_by']), normalizedGroupLevels.join(','))
    }

    if (state.view !== null && state.view !== '') {
        preserved.set(scopedKey(prefix, ['view']), state.view)
    }

    const defaultMode = resolveDefaultViewModeKey(schema)
    if (state.mode !== '' && state.mode !== defaultMode) {
        preserved.set(scopedKey(prefix, ['mode']), state.mode)
    }

    if (state.date_start !== undefined && state.date_start !== null && state.date_start !== '') {
        preserved.set(scopedKey(prefix, ['date_start']), state.date_start)
    }

    if (state.date_end !== undefined && state.date_end !== null && state.date_end !== '') {
        preserved.set(scopedKey(prefix, ['date_end']), state.date_end)
    }

    if (state.date_period !== undefined && state.date_period !== null) {
        preserved.set(scopedKey(prefix, ['date_period']), state.date_period)
    }

    const comparisonSchema =
        schema.capabilities.period_comparison === true && schema.period_comparison?.enabled === true
            ? schema.period_comparison
            : null
    if (comparisonSchema !== null) {
        const defaultComparisonMode = comparisonSchema.default_mode
        const compareVal = state.compare
        if (compareVal !== undefined && compareVal !== null) {
            if (compareVal === 'off') {
                if (defaultComparisonMode !== 'off') {
                    preserved.set(scopedKey(prefix, ['compare']), 'off')
                }
            } else if (compareVal === 'custom' || compareVal !== defaultComparisonMode) {
                preserved.set(scopedKey(prefix, ['compare']), compareVal)
            }
        }
        if (compareVal === 'custom' && comparisonSchema.allow_custom_range) {
            if (isValidCalendarIsoDate(state.compare_start)) {
                preserved.set(scopedKey(prefix, ['compare_start']), state.compare_start)
            }
            if (isValidCalendarIsoDate(state.compare_end)) {
                preserved.set(scopedKey(prefix, ['compare_end']), state.compare_end)
            }
        }
    }

    const fxSchema =
        schema.capabilities.fx_normalization === true && schema.fx?.enabled === true
            ? schema.fx
            : null
    if (fxSchema !== null && fxSchema.allow_user_toggle) {
        const normalizedCurrency = normalizeCurrencyParam(state.currency)
        const hasActiveView = state.view !== null && state.view !== ''
        if (normalizedCurrency !== undefined) {
            const defaultCurrency =
                fxSchema.default_currency !== null
                    ? normalizeCurrencyParam(fxSchema.default_currency)
                    : fxSchema.allow_native
                      ? 'native'
                      : undefined
            const isAllowed =
                normalizedCurrency === 'native'
                    ? fxSchema.allow_native
                    : fxSchema.allowed_currencies.some(
                          (code) => code.toUpperCase() === normalizedCurrency,
                      )
            if (isAllowed && (normalizedCurrency !== defaultCurrency || hasActiveView)) {
                preserved.set(scopedKey(prefix, ['currency']), normalizedCurrency)
            }
        }
    }

    const sanitizedViewOptions = sanitizeViewOptions(state.view_options)
    if (sanitizedViewOptions !== undefined) {
        for (const [optKey, optVal] of Object.entries(sanitizedViewOptions)) {
            appendSerializedQueryEntry(
                preserved,
                scopedKey(prefix, ['view_options', optKey]),
                optVal,
                {
                    preserveEmptyArray: shouldPreserveEmptyViewOptionArray(optKey),
                },
            )
        }
    }

    return preserved
}

/** Formats URLSearchParams into a clean query string with unescaped square brackets. */
export function formatQueryString(params: URLSearchParams): string {
    const raw = params.toString()
    if (raw === '') {
        return ''
    }
    return raw.replace(/%5B/gi, '[').replace(/%5D/gi, ']')
}

/** Parses URL search parameters scoped for a table into a normalized TableQueryState. */
export function parseUrlQueryState(
    search: string,
    schema: TableSchema,
    baseState: TableQueryState,
): TableQueryState {
    const params = new URLSearchParams(search.startsWith('?') ? search.slice(1) : search)
    const prefix =
        schema.url_param_prefix !== null && schema.url_param_prefix !== ''
            ? schema.url_param_prefix
            : null

    const parsedBag: Record<string, unknown> = Object.create(null)

    for (const [key, value] of params.entries()) {
        if (!belongsToTableScope(key, prefix)) {
            continue
        }

        const { segments, isArrayAppend } = extractBracketSegments(key)
        const scopedSegments = prefix !== null ? segments.slice(1) : segments
        if (scopedSegments.length === 0) {
            continue
        }

        setNestedObjectValue(parsedBag, scopedSegments, value, isArrayAppend)
    }

    const isUnpaginated = schema.pagination_mode === 'none'

    const rawPage = parsedBag['page']
    const parsedPage = isUnpaginated
        ? 1
        : typeof rawPage === 'string' && /^\d+$/.test(rawPage)
          ? Math.max(1, Number(rawPage))
          : 1

    const rawCursor = parsedBag['cursor']
    const parsedCursor = isUnpaginated
        ? null
        : typeof rawCursor === 'string' && rawCursor !== ''
          ? rawCursor
          : null

    const rawTab = parsedBag['tab']
    const defaultTab = schema.tabs[0]?.key ?? null
    const parsedTab = typeof rawTab === 'string' && rawTab !== '' ? rawTab : defaultTab

    const matchedTab =
        parsedTab !== null ? schema.tabs.find((tab) => tab.key === parsedTab) : undefined
    const rawTabMode = matchedTab?.defaults?.view_mode
    const tabMode =
        typeof rawTabMode === 'string' &&
        rawTabMode !== '' &&
        (schema.view_modes.length === 0 || schema.view_modes.some((mode) => mode.key === rawTabMode))
            ? rawTabMode
            : undefined

    const defaultMode = resolveDefaultViewModeKey(schema)
    const explicitMode =
        typeof parsedBag['mode'] === 'string' && parsedBag['mode'] !== ''
            ? parsedBag['mode']
            : undefined
    const parsedMode = explicitMode ?? tabMode ?? defaultMode

    const modePerPageConfig = resolveModePerPageConfig(schema, parsedMode)
    const rawPerPage = parsedBag['per_page']
    const parsedPerPageNum =
        typeof rawPerPage === 'string' && /^\d+$/.test(rawPerPage)
            ? Number(rawPerPage)
            : modePerPageConfig.defaultPerPage
    const parsedPerPage = isUnpaginated
        ? modePerPageConfig.defaultPerPage
        : modePerPageConfig.allowed.length === 0 ||
            modePerPageConfig.allowed.includes(parsedPerPageNum)
          ? parsedPerPageNum
          : modePerPageConfig.defaultPerPage

    const parsedSearch = typeof parsedBag['search'] === 'string' ? parsedBag['search'] : ''

    let parsedSort: SortClause[] = schema.default_sort.map((clause) => ({ ...clause }))
    const rawSort = parsedBag['sort']
    if (typeof rawSort === 'string' && rawSort !== '') {
        const rawDir = parsedBag['direction'] === 'desc' ? 'desc' : 'asc'
        parsedSort = [{ column: rawSort, direction: rawDir }]
    } else if (rawSort !== null && typeof rawSort === 'object' && !Array.isArray(rawSort)) {
        const entries = Object.keys(rawSort)
            .sort((a, b) => Number(a) - Number(b))
            .map((idx) => (rawSort as Record<string, unknown>)[idx])
            .filter(
                (item): item is { column: string; direction?: unknown } =>
                    item !== null &&
                    typeof item === 'object' &&
                    typeof (item as Record<string, unknown>)['column'] === 'string',
            )
            .map((item) => ({
                column: item.column,
                direction: (item.direction === 'desc' ? 'desc' : 'asc') as 'asc' | 'desc',
            }))

        if (entries.length > 0) {
            parsedSort = entries
        }
    }

    const parsedFilters: Record<string, FilterValue> = {}
    const rawFilters = Object.hasOwn(parsedBag, 'filters') ? parsedBag['filters'] : undefined
    if (isPlainRecord(rawFilters)) {
        for (const [filterKey, filterVal] of Object.entries(rawFilters)) {
            if (isUnsafeObjectKey(filterKey)) {
                continue
            }
            if (filterVal !== undefined) {
                parsedFilters[filterKey] = normalizeParsedFilterValue(
                    filterVal,
                    filterKey,
                    false,
                ) as FilterValue
            }
        }
    }

    const rawPresets = parsedBag['presets'] ?? parsedBag['filter_presets']
    const parsedPresets = Array.isArray(rawPresets)
        ? rawPresets.filter((item): item is string => typeof item === 'string' && item !== '')
        : isContiguousNumericRecord(rawPresets)
          ? Object.keys(rawPresets)
                .sort((a, b) => Number(a) - Number(b))
                .map((idx) => rawPresets[idx])
                .filter((item): item is string => typeof item === 'string' && item !== '')
          : []

    const rawGroupBy = isContiguousNumericRecord(parsedBag['group_by'])
        ? Object.keys(parsedBag['group_by'])
              .sort((a, b) => Number(a) - Number(b))
              .map((idx) => (parsedBag['group_by'] as Record<string, unknown>)[idx])
        : parsedBag['group_by']
    const parsedGroupByLevels = normalizeGroupByLevels(rawGroupBy)
    const parsedGroupBy =
        parsedGroupByLevels.length > 0 ? parsedGroupByLevels.join(',') : null

    const parsedView =
        typeof parsedBag['view'] === 'string' && parsedBag['view'] !== ''
            ? parsedBag['view']
            : null

    const rawDateStart = parsedBag['date_start']
    const parsedDateStart =
        typeof rawDateStart === 'string' && rawDateStart !== '' ? rawDateStart : undefined
    const rawDateEnd = parsedBag['date_end']
    const parsedDateEnd =
        typeof rawDateEnd === 'string' && rawDateEnd !== '' ? rawDateEnd : undefined
    const rawDatePeriod = parsedBag['date_period']
    const parsedDatePeriod =
        typeof rawDatePeriod === 'string' && VALID_DATE_PERIODS.has(rawDatePeriod)
            ? (rawDatePeriod as DatePeriod)
            : undefined

    const comparisonSchema =
        schema.capabilities.period_comparison === true && schema.period_comparison?.enabled === true
            ? schema.period_comparison
            : null
    let parsedCompare: ComparisonMode | undefined
    let parsedCompareStart: string | undefined
    let parsedCompareEnd: string | undefined

    if (comparisonSchema !== null) {
        const rawCompare = parsedBag['compare']
        const defaultComparisonMode = comparisonSchema.default_mode
        const allowedModes = new Set<string>(comparisonSchema.allowed_modes)
        const isExplicitValid =
            typeof rawCompare === 'string' &&
            (rawCompare === 'off' ||
                (allowedModes.has(rawCompare) &&
                    (rawCompare !== 'custom' || comparisonSchema.allow_custom_range)))
        const resolvedCompare = isExplicitValid
            ? (rawCompare as ComparisonMode)
            : defaultComparisonMode

        if (resolvedCompare === 'off') {
            if (rawCompare === 'off' && defaultComparisonMode !== 'off') {
                parsedCompare = 'off'
            }
        } else {
            parsedCompare = resolvedCompare
        }

        if (parsedCompare === 'custom' && comparisonSchema.allow_custom_range) {
            const rawCompareStart = parsedBag['compare_start']
            const rawCompareEnd = parsedBag['compare_end']
            if (
                isValidCalendarIsoDate(rawCompareStart) &&
                isValidCalendarIsoDate(rawCompareEnd) &&
                rawCompareEnd >= rawCompareStart
            ) {
                parsedCompareStart = rawCompareStart
                parsedCompareEnd = rawCompareEnd
            }
        }
    }

    let parsedCurrency: string | undefined
    const fxSchema =
        schema.capabilities.fx_normalization === true && schema.fx?.enabled === true
            ? schema.fx
            : null
    if (fxSchema !== null && fxSchema.allow_user_toggle) {
        const rawCurrency = normalizeCurrencyParam(parsedBag['currency'])
        if (rawCurrency !== undefined) {
            const isAllowed =
                rawCurrency === 'native'
                    ? fxSchema.allow_native
                    : fxSchema.allowed_currencies.some((code) => code.toUpperCase() === rawCurrency)
            if (isAllowed) {
                parsedCurrency = rawCurrency
            }
        }
    }

    const parsedViewOptions: Record<string, ViewOptionValue> = {}
    const rawViewOptions = Object.hasOwn(parsedBag, 'view_options')
        ? parsedBag['view_options']
        : undefined
    if (isPlainRecord(rawViewOptions)) {
        for (const [optKey, optVal] of Object.entries(rawViewOptions)) {
            if (isUnsafeObjectKey(optKey)) {
                continue
            }
            if (typeof optVal === 'string') {
                if (optVal !== '') {
                    parsedViewOptions[optKey] = optVal
                } else if (shouldPreserveEmptyViewOptionArray(optKey)) {
                    parsedViewOptions[optKey] = []
                }
            } else if (Array.isArray(optVal)) {
                const items = optVal.filter(
                    (item): item is string => typeof item === 'string' && item !== '',
                )
                if (items.length > 0) {
                    parsedViewOptions[optKey] = items
                }
            } else if (isContiguousNumericRecord(optVal)) {
                const items = Object.keys(optVal)
                    .sort((a, b) => Number(a) - Number(b))
                    .map((idx) => optVal[idx])
                    .filter((item): item is string => typeof item === 'string' && item !== '')
                if (items.length > 0) {
                    parsedViewOptions[optKey] = items
                }
            }
        }
    }

    return {
        page: parsedPage,
        cursor: parsedCursor,
        per_page: parsedPerPage,
        sort: parsedSort,
        search: parsedSearch,
        filters: parsedFilters,
        tab: parsedTab,
        filter_presets: parsedPresets,
        group_by: parsedGroupBy,
        ...(parsedGroupByLevels.length > 1 ? { group_by_levels: parsedGroupByLevels } : {}),
        view: parsedView,
        mode: parsedMode,
        now: baseState.now,
        timezone: baseState.timezone,
        ...(parsedDateStart !== undefined ? { date_start: parsedDateStart } : {}),
        ...(parsedDateEnd !== undefined ? { date_end: parsedDateEnd } : {}),
        ...(parsedDatePeriod !== undefined ? { date_period: parsedDatePeriod } : {}),
        ...(parsedCompare !== undefined ? { compare: parsedCompare } : {}),
        ...(parsedCompareStart !== undefined ? { compare_start: parsedCompareStart } : {}),
        ...(parsedCompareEnd !== undefined ? { compare_end: parsedCompareEnd } : {}),
        ...(parsedCurrency !== undefined ? { currency: parsedCurrency } : {}),
        ...(Object.keys(parsedViewOptions).length > 0 ? { view_options: parsedViewOptions } : {}),
    }
}

import { getCurrentInstance, onScopeDispose } from 'vue'
import { router } from '@inertiajs/vue3'
import type { DatePeriod, TableSchema } from '../types/schema'
import type { FilterValue, SortClause, TableQueryState } from '../types/state'
import { resolveDefaultViewModeKey, resolveModePerPageConfig } from '../utils/gridPagination'

const UNPREFIXED_TABLE_KEYS = new Set([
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
])

export interface InertiaRouterAdapter {
    replace: (params: {
        url: string
        preserveState?: boolean | undefined
        preserveScroll?: boolean | undefined
    }) => void
    push: (params: {
        url: string
        preserveState?: boolean | undefined
        preserveScroll?: boolean | undefined
    }) => void
}

export interface UrlSyncOptions {
    historyMode?: 'replace' | 'push' | undefined
    inertiaRouter?: InertiaRouterAdapter | undefined
}

function isEmptyFilterValue(value: unknown): boolean {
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

function areSortsEqual(a: readonly SortClause[], b: readonly SortClause[]): boolean {
    if (a.length !== b.length) {
        return false
    }
    return a.every(
        (entry, index) =>
            entry.column === b[index]?.column && entry.direction === b[index]?.direction,
    )
}

function belongsToTableScope(paramKey: string, prefix: string | null): boolean {
    if (prefix !== null && prefix !== '') {
        return paramKey === prefix || paramKey.startsWith(`${prefix}[`)
    }

    const bracketIndex = paramKey.indexOf('[')
    const rootKey = bracketIndex === -1 ? paramKey : paramKey.slice(0, bracketIndex)
    return UNPREFIXED_TABLE_KEYS.has(rootKey)
}

function scopedKey(prefix: string | null, segments: readonly string[]): string {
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

function appendSerializedValue(
    params: URLSearchParams,
    prefix: string | null,
    segments: readonly string[],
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
                appendSerializedValue(params, prefix, [...segments, String(index)], item)
            })
            return
        }
        const key = `${scopedKey(prefix, segments)}[]`
        for (const item of nonEmpty) {
            params.append(key, String(item))
        }
        return
    }

    if (typeof value === 'object' && value !== null) {
        for (const [subKey, subVal] of Object.entries(value)) {
            appendSerializedValue(params, prefix, [...segments, subKey], subVal)
        }
        return
    }

    if (typeof value === 'boolean') {
        params.set(scopedKey(prefix, segments), value ? '1' : '0')
        return
    }

    params.set(scopedKey(prefix, segments), String(value))
}

export function serializeUrlQueryParams(
    state: TableQueryState,
    schema: TableSchema,
    currentSearch = '',
): URLSearchParams {
    const params = new URLSearchParams(currentSearch.startsWith('?') ? currentSearch.slice(1) : currentSearch)
    const prefix = schema.url_param_prefix !== null && schema.url_param_prefix !== ''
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
        appendSerializedValue(preserved, prefix, ['filters', filterKey], filterVal)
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

    if (state.group_by !== null && state.group_by !== '') {
        preserved.set(scopedKey(prefix, ['group_by']), state.group_by)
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

    return preserved
}

export function formatQueryString(params: URLSearchParams): string {
    const raw = params.toString()
    if (raw === '') {
        return ''
    }
    return raw.replace(/%5B/gi, '[').replace(/%5D/gi, ']')
}

const UNSAFE_OBJECT_KEYS = new Set(['__proto__', 'constructor', 'prototype'])

function isUnsafeObjectKey(key: string): boolean {
    return UNSAFE_OBJECT_KEYS.has(key)
}

function isPlainRecord(value: unknown): value is Record<string, unknown> {
    return value !== null && typeof value === 'object' && !Array.isArray(value)
}

function isContiguousNumericRecord(value: unknown): value is Record<string, unknown> {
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

function normalizeParsedFilterValue(value: unknown, key: string, inRules = false): unknown {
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

function setNestedObjectValue(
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

function extractBracketSegments(paramKey: string): {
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
        : modePerPageConfig.allowed.length === 0 || modePerPageConfig.allowed.includes(parsedPerPageNum)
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
        : []

    const parsedGroupBy =
        typeof parsedBag['group_by'] === 'string' && parsedBag['group_by'] !== ''
            ? parsedBag['group_by']
            : null

    const parsedView =
        typeof parsedBag['view'] === 'string' && parsedBag['view'] !== ''
            ? parsedBag['view']
            : null

    const validPeriods = new Set<string>(['day', 'week', 'month', 'quarter'])
    const rawDateStart = parsedBag['date_start']
    const parsedDateStart =
        typeof rawDateStart === 'string' && rawDateStart !== '' ? rawDateStart : undefined
    const rawDateEnd = parsedBag['date_end']
    const parsedDateEnd =
        typeof rawDateEnd === 'string' && rawDateEnd !== '' ? rawDateEnd : undefined
    const rawDatePeriod = parsedBag['date_period']
    const parsedDatePeriod =
        typeof rawDatePeriod === 'string' && validPeriods.has(rawDatePeriod)
            ? (rawDatePeriod as DatePeriod)
            : undefined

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
        view: parsedView,
        mode: parsedMode,
        now: baseState.now,
        timezone: baseState.timezone,
        ...(parsedDateStart !== undefined ? { date_start: parsedDateStart } : {}),
        ...(parsedDateEnd !== undefined ? { date_end: parsedDateEnd } : {}),
        ...(parsedDatePeriod !== undefined ? { date_period: parsedDatePeriod } : {}),
    }
}

function isMockedRouterMethod(fn: unknown): boolean {
    return typeof fn === 'function' && 'mock' in fn
}

export class UrlStateCoordinator {
    private readonly popstateListeners = new Set<(search: string) => void>()
    private isListeningPopstate = false

    private readonly handlePopstate = (): void => {
        if (typeof window === 'undefined') {
            return
        }
        const search = window.location.search
        for (const listener of this.popstateListeners) {
            listener(search)
        }
    }

    sync(
        state: TableQueryState,
        schema: TableSchema,
        options: UrlSyncOptions = {},
    ): string {
        if (typeof window === 'undefined') {
            return ''
        }

        const params = serializeUrlQueryParams(state, schema, window.location.search)
        const queryString = formatQueryString(params)
        const nextUrl = `${window.location.pathname}${queryString ? `?${queryString}` : ''}${window.location.hash}`
        const currentUrl = `${window.location.pathname}${window.location.search}${window.location.hash}`

        if (nextUrl === currentUrl) {
            return nextUrl
        }

        const mode = options.historyMode ?? 'replace'

        if (options.inertiaRouter) {
            if (mode === 'push') {
                options.inertiaRouter.push({
                    url: nextUrl,
                    preserveState: true,
                    preserveScroll: true,
                })
            } else {
                options.inertiaRouter.replace({
                    url: nextUrl,
                    preserveState: true,
                    preserveScroll: true,
                })
            }
            return nextUrl
        }

        if (this.canUseInertiaRouter()) {
            if (mode === 'push') {
                router.push({
                    url: nextUrl,
                    preserveState: true,
                    preserveScroll: true,
                })
            } else {
                router.replace({
                    url: nextUrl,
                    preserveState: true,
                    preserveScroll: true,
                })
            }
            return nextUrl
        }

        const preservedState: unknown = window.history.state
        if (mode === 'push') {
            window.history.pushState(preservedState, '', nextUrl)
        } else {
            window.history.replaceState(preservedState, '', nextUrl)
        }

        return nextUrl
    }

    subscribePopstate(listener: (search: string) => void): () => void {
        if (typeof window === 'undefined') {
            return () => {}
        }

        this.popstateListeners.add(listener)
        if (!this.isListeningPopstate) {
            window.addEventListener('popstate', this.handlePopstate)
            this.isListeningPopstate = true
        }

        return () => {
            this.popstateListeners.delete(listener)
            if (this.popstateListeners.size === 0 && this.isListeningPopstate) {
                window.removeEventListener('popstate', this.handlePopstate)
                this.isListeningPopstate = false
            }
        }
    }

    private canUseInertiaRouter(): boolean {
        if (typeof router === 'undefined' || router === null) {
            return false
        }

        if (isMockedRouterMethod(router.replace) || isMockedRouterMethod(router.push)) {
            return true
        }

        const instance = getCurrentInstance()
        const globalProps = instance?.appContext.config.globalProperties as
            | Record<string, unknown>
            | undefined
        return globalProps?.['$page'] !== undefined
    }
}

export const urlStateCoordinator = new UrlStateCoordinator()

export function useUrlStateCoordinator(
    onPopstate?: (search: string) => void,
): UrlStateCoordinator {
    if (onPopstate) {
        const unsubscribe = urlStateCoordinator.subscribePopstate(onPopstate)
        onScopeDispose(unsubscribe)
    }

    return urlStateCoordinator
}

import { computed, onScopeDispose, shallowRef, toValue, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import type { TableQueryState } from '../types/state'
import type { TableSchema } from '../types/schema'
import type {
    InertiaTransportOptions,
    TableTransport,
    TransportConnection,
    TransportContext,
} from '../types/transport'
import type {
    IncludeSection,
    RowDetailPayload,
    TableInitialPayload,
    TableRow,
} from '../types/wire'
import { resolveDefaultViewModeKey, resolveModePerPageConfig } from '../utils/gridPagination'
import {
    areSortsEqual,
    isEmptyFilterValue,
    isValidCalendarIsoDate,
    normalizeCurrencyParam,
    normalizeGroupByLevels,
    sanitizeViewOptions,
    shouldPreserveEmptyViewOptionArray,
} from '../utils/queryState'
import { createDefaultHttpClient } from './httpClient'
import {
    createBaseTransportWriteMethods,
    createConnectionFetchRange,
    createPayloadBindings,
    patchRowsInPayload,
    serializeQueryStateKey,
} from './types'

type CancelHandle = { cancel: () => void }

type QueryParamValue =
    | string
    | number
    | boolean
    | null
    | undefined
    | QueryParamValue[]
    | { [key: string]: QueryParamValue }

function toFormDataValue(value: unknown): QueryParamValue {
    if (
        value === null ||
        value === undefined ||
        typeof value === 'string' ||
        typeof value === 'number' ||
        typeof value === 'boolean'
    ) {
        return value
    }

    if (Array.isArray(value)) {
        return value.map(toFormDataValue)
    }

    if (typeof value === 'object') {
        const record: Record<string, QueryParamValue> = {}
        for (const [k, v] of Object.entries(value)) {
            record[k] = toFormDataValue(v)
        }
        return record
    }

    return String(value)
}

function buildInertiaVisitParams(
    state: TableQueryState,
    schema: TableSchema,
): Record<string, QueryParamValue> {
    const inner: Record<string, QueryParamValue> = {}

    if (schema.pagination_mode !== 'none') {
        if (state.cursor !== null && state.cursor !== '') {
            inner['cursor'] = state.cursor
        } else if (state.page > 1) {
            inner['page'] = state.page
        }

        const { defaultPerPage } = resolveModePerPageConfig(schema, state.mode)
        if (state.per_page !== defaultPerPage) {
            inner['per_page'] = state.per_page
        }
    }

    if (state.search !== '') {
        inner['search'] = state.search
    }

    if (!areSortsEqual(state.sort, schema.default_sort)) {
        inner['sort'] = state.sort.map((clause) => ({
            column: clause.column,
            direction: clause.direction,
        }))
    }

    const activeFilters: Record<string, QueryParamValue> = {}
    for (const [key, val] of Object.entries(state.filters)) {
        if (isEmptyFilterValue(val)) {
            continue
        }
        activeFilters[key] = toFormDataValue(val)
    }
    if (Object.keys(activeFilters).length > 0) {
        inner['filters'] = activeFilters
    }

    const defaultTab = schema.tabs[0]?.key ?? null
    if (state.tab !== null && state.tab !== '' && state.tab !== defaultTab) {
        inner['tab'] = state.tab
    }

    if (state.filter_presets.length > 0) {
        inner['filter_presets'] = [...state.filter_presets]
    }

    const normalizedGroupLevels =
        state.group_by !== null && state.group_by !== ''
            ? normalizeGroupByLevels(state.group_by)
            : normalizeGroupByLevels(state.group_by_levels)
    if (normalizedGroupLevels.length > 0) {
        inner['group_by'] = normalizedGroupLevels.join(',')
    }

    if (state.view !== null && state.view !== '') {
        inner['view'] = state.view
    }

    const defaultMode = resolveDefaultViewModeKey(schema)
    if (state.mode !== '' && state.mode !== defaultMode) {
        inner['mode'] = state.mode
    }

    if (state.date_start !== undefined && state.date_start !== null && state.date_start !== '') {
        inner['date_start'] = state.date_start
    }

    if (state.date_end !== undefined && state.date_end !== null && state.date_end !== '') {
        inner['date_end'] = state.date_end
    }

    if (state.date_period !== undefined && state.date_period !== null) {
        inner['date_period'] = state.date_period
    }

    const comparisonSchema =
        schema.capabilities.period_comparison === true && schema.period_comparison?.enabled === true
            ? schema.period_comparison
            : null
    if (comparisonSchema !== null) {
        const defaultComparisonMode = comparisonSchema.default_mode
        const compareVal = state.compare
        const hasActiveView = state.view !== null && state.view !== ''
        if (compareVal !== undefined && compareVal !== null) {
            if (compareVal === 'off') {
                if (defaultComparisonMode !== 'off' || hasActiveView) {
                    inner['compare'] = 'off'
                }
            } else if (
                compareVal === 'custom' ||
                compareVal !== defaultComparisonMode ||
                hasActiveView
            ) {
                inner['compare'] = compareVal
            }
        }
        if (compareVal === 'custom' && comparisonSchema.allow_custom_range) {
            if (isValidCalendarIsoDate(state.compare_start)) {
                inner['compare_start'] = state.compare_start
            }
            if (isValidCalendarIsoDate(state.compare_end)) {
                inner['compare_end'] = state.compare_end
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
                inner['currency'] = normalizedCurrency
            }
        }
    }

    const sanitizedViewOptions = sanitizeViewOptions(state.view_options)
    if (sanitizedViewOptions !== undefined) {
        const activeViewOptions: Record<string, QueryParamValue> = {}
        for (const [optKey, optVal] of Object.entries(sanitizedViewOptions)) {
            if (
                Array.isArray(optVal) &&
                optVal.length === 0 &&
                shouldPreserveEmptyViewOptionArray(optKey)
            ) {
                activeViewOptions[optKey] = ''
            } else if (!isEmptyFilterValue(optVal)) {
                activeViewOptions[optKey] = toFormDataValue(optVal)
            }
        }
        if (Object.keys(activeViewOptions).length > 0) {
            inner['view_options'] = activeViewOptions
        }
    }

    if (schema.url_param_prefix !== null && schema.url_param_prefix !== '') {
        return Object.keys(inner).length > 0
            ? { [schema.url_param_prefix]: inner }
            : {}
    }

    return inner
}

interface ConnectedInertiaHandle {
    refresh: (opts?: {
        forceWriteConnection?: boolean | undefined
        include?: readonly IncludeSection[] | undefined
    }) => Promise<void>
    prefetchPage: (state: TableQueryState) => void
}

export function createInertiaTransport(
    options: InertiaTransportOptions = {},
): TableTransport {
    const defaultClient = options.httpClient ?? createDefaultHttpClient()
    const activeConnections = new Set<ConnectedInertiaHandle>()

    return {
        mode: 'inertia',
        ...createBaseTransportWriteMethods(defaultClient),

        connect<TBoundRow extends TableRow = TableRow>(
            context: TransportContext<TBoundRow>,
        ): TransportConnection<TBoundRow> {
            const initialPayload = toValue(context.initial)
            const currentPayload = shallowRef<TableInitialPayload<TBoundRow['cells'], TBoundRow>>(
                initialPayload,
            )
            const isFetching = shallowRef(false)
            const error = shallowRef<Error | null>(null)
            const lastLoadedStateKey = shallowRef(serializeQueryStateKey(initialPayload.state))

            let requestSeq = 0
            let activeCancelToken: CancelHandle | null = null

            function cancelCurrentVisit(): void {
                if (activeCancelToken !== null) {
                    activeCancelToken.cancel()
                    activeCancelToken = null
                }
            }

            watch(
                () => toValue(context.initial),
                (nextInitial) => {
                    currentPayload.value = nextInitial
                    context.schemaHash.value = nextInitial.schema_hash
                    lastLoadedStateKey.value = serializeQueryStateKey(nextInitial.state)
                    isFetching.value = false
                    error.value = null
                },
            )

            function resolvePageUrl(): string {
                const configured = context.endpoints.value.page
                if (configured !== null && configured !== '') {
                    return configured
                }
                if (typeof window !== 'undefined') {
                    return window.location.pathname
                }
                return '/'
            }

            function visitState(state: TableQueryState): void {
                cancelCurrentVisit()
                const seq = ++requestSeq
                const params = buildInertiaVisitParams(state, context.schema.value)
                const inertiaProp = context.schema.value.inertia_prop
                const historyMode =
                    toValue(context.urlHistoryMode) ??
                    options.urlHistoryMode ??
                    context.schema.value.url_history_mode ??
                    'replace'

                router.get(resolvePageUrl(), params, {
                    only: [inertiaProp],
                    preserveState: true,
                    preserveScroll: true,
                    replace: historyMode !== 'push',
                    queryStringArrayFormat: 'indices',
                    onCancelToken: (token) => {
                        if (seq === requestSeq) {
                            activeCancelToken = token
                        } else {
                            token.cancel()
                        }
                    },
                    onStart: () => {
                        if (seq === requestSeq) {
                            isFetching.value = true
                            error.value = null
                        }
                    },
                    onError: (errors) => {
                        if (seq === requestSeq) {
                            const firstErr = Object.values(errors)[0]
                            error.value = new Error(
                                typeof firstErr === 'string' && firstErr !== ''
                                    ? firstErr
                                    : 'Failed to load table data.',
                            )
                        }
                    },
                    onFinish: () => {
                        if (seq === requestSeq) {
                            isFetching.value = false
                            activeCancelToken = null
                        }
                    },
                })
            }

            watch(
                () => serializeQueryStateKey(context.queryState.value),
                (nextKey) => {
                    if (nextKey === lastLoadedStateKey.value) {
                        return
                    }
                    visitState(context.queryState.value)
                },
            )

            function refresh(refreshOptions?: {
                forceWriteConnection?: boolean | undefined
                include?: readonly IncludeSection[] | undefined
            }): Promise<void> {
                cancelCurrentVisit()
                const seq = ++requestSeq
                const inertiaProp = context.schema.value.inertia_prop
                const includeData =
                    refreshOptions?.include !== undefined
                        ? refreshOptions.include.length === 0
                            ? { include_schema: 0, include_charts: 0 }
                            : { include: [...refreshOptions.include] }
                        : undefined

                return new Promise<void>((resolve) => {
                    router.reload({
                        only: [inertiaProp],
                        queryStringArrayFormat: 'indices',
                        ...(includeData !== undefined ? { data: includeData } : {}),
                        ...(refreshOptions?.forceWriteConnection
                            ? { headers: { 'X-Tabula-Fresh': '1' } }
                            : {}),
                        onCancelToken: (token) => {
                            if (seq === requestSeq) {
                                activeCancelToken = token
                            } else {
                                token.cancel()
                            }
                        },
                        onStart: () => {
                            if (seq === requestSeq) {
                                isFetching.value = true
                                error.value = null
                            }
                        },
                        onError: (errors) => {
                            if (seq === requestSeq) {
                                const firstErr = Object.values(errors)[0]
                                error.value = new Error(
                                    typeof firstErr === 'string' && firstErr !== ''
                                        ? firstErr
                                        : 'Failed to refresh table data.',
                                )
                            }
                        },
                        onFinish: () => {
                            if (seq === requestSeq) {
                                isFetching.value = false
                                activeCancelToken = null
                            }
                            resolve()
                        },
                    })
                })
            }

            function prefetchPage(state: TableQueryState): void {
                if (context.schema.value.pagination_mode === 'none') {
                    return
                }
                const params = buildInertiaVisitParams(state, context.schema.value)
                router.prefetch?.(resolvePageUrl(), {
                    method: 'get',
                    data: params,
                    only: [context.schema.value.inertia_prop],
                    preserveState: true,
                    preserveScroll: true,
                    queryStringArrayFormat: 'indices',
                })
            }

            const connectionHandle: ConnectedInertiaHandle = {
                refresh,
                prefetchPage,
            }
            activeConnections.add(connectionHandle)

            function dispose(): void {
                cancelCurrentVisit()
                activeConnections.delete(connectionHandle)
            }

            onScopeDispose(dispose)

            function patchRows(nextRows: readonly TBoundRow[]): void {
                currentPayload.value = patchRowsInPayload(currentPayload.value, nextRows)
            }

            async function fetchRowDetails(
                endpoint: string,
                signal?: AbortSignal,
            ): Promise<RowDetailPayload> {
                const response = await context.httpClient.request<RowDetailPayload>({
                    url: endpoint,
                    method: 'GET',
                    ...(signal !== undefined ? { signal } : {}),
                })
                return response.data
            }

            return {
                ...createPayloadBindings(currentPayload),
                isFetching: computed(() => isFetching.value),
                isPlaceholderData: computed(
                    () => isFetching.value && currentPayload.value.data.length > 0,
                ),
                isError: computed(() => error.value !== null),
                error: computed(() => error.value),
                patchRow(rowKey, nextRow) {
                    if (nextRow._key === rowKey) {
                        patchRows([nextRow])
                        return
                    }
                    currentPayload.value = {
                        ...currentPayload.value,
                        data: currentPayload.value.data.map((row) =>
                            row._key === rowKey ? nextRow : row,
                        ),
                    }
                },
                patchRows,
                insertRow() {
                    void refresh({ forceWriteConnection: true })
                },
                refresh,
                fetchRange: createConnectionFetchRange(context),
                prefetchPage,
                fetchRowDetails,
                dispose,
            }
        },

        prefetchPage(state: TableQueryState): void {
            for (const conn of activeConnections) {
                conn.prefetchPage(state)
            }
        },

        async refresh(refreshOptions?: {
            forceWriteConnection?: boolean | undefined
            include?: readonly IncludeSection[] | undefined
        }): Promise<void> {
            await Promise.all(
                Array.from(activeConnections, (conn) => conn.refresh(refreshOptions)),
            )
        },
    }
}

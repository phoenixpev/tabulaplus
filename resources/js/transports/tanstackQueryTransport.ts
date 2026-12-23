import { computed, onScopeDispose, shallowRef, toValue, watch } from 'vue'
import { keepPreviousData, useQuery, useQueryClient } from '@tanstack/vue-query'
import type { TableQueryState } from '../types/state'
import type {
    TableTransport,
    TanStackQueryTransportOptions,
    TransportConnection,
    TransportContext,
} from '../types/transport'
import type {
    IncludeSection,
    RowDetailPayload,
    TableInitialPayload,
    TableRefreshPayload,
    TableRow,
} from '../types/wire'
import {
    isEmptyFilterValue,
    normalizeCurrencyParam,
    normalizeGroupByLevels,
    sanitizeViewOptions,
} from '../utils/queryState'
import { createDefaultHttpClient } from './httpClient'
import {
    buildTableGetUrl,
    createBaseTransportWriteMethods,
    createConnectionFetchRange,
    createPayloadBindings,
    insertRowIntoPayload,
    patchRowsInPayload,
} from './types'

export function normalizeQueryStateForKey(state: TableQueryState): TableQueryState {
    const sortedFilters: TableQueryState['filters'] = {}
    for (const key of Object.keys(state.filters).sort()) {
        const value = state.filters[key]
        if (value !== undefined && !isEmptyFilterValue(value)) {
            sortedFilters[key] = value
        }
    }

    const viewOptions = sanitizeViewOptions(state.view_options)
    const normalizedGroupLevels =
        state.group_by !== null && state.group_by !== ''
            ? normalizeGroupByLevels(state.group_by)
            : normalizeGroupByLevels(state.group_by_levels)
    const groupBy = normalizedGroupLevels.length > 0 ? normalizedGroupLevels.join(',') : null
    const currency = normalizeCurrencyParam(state.currency)
    const compare =
        typeof state.compare === 'string' && state.compare.length > 0 ? state.compare : undefined
    const compareStart =
        compare === 'custom' &&
        typeof state.compare_start === 'string' &&
        state.compare_start !== ''
            ? state.compare_start
            : undefined
    const compareEnd =
        compare === 'custom' &&
        typeof state.compare_end === 'string' &&
        state.compare_end !== ''
            ? state.compare_end
            : undefined

    return {
        page: state.page,
        cursor: state.cursor,
        per_page: state.per_page,
        sort: state.sort.map((clause) => ({
            column: clause.column,
            direction: clause.direction,
        })),
        search: state.search,
        filters: sortedFilters,
        tab: state.tab,
        filter_presets: [...state.filter_presets],
        group_by: groupBy,
        ...(normalizedGroupLevels.length > 1 ? { group_by_levels: normalizedGroupLevels } : {}),
        view: state.view,
        mode: state.mode,
        now: state.now,
        timezone: state.timezone,
        ...(state.date_start ? { date_start: state.date_start } : {}),
        ...(state.date_end ? { date_end: state.date_end } : {}),
        ...(state.date_period ? { date_period: state.date_period } : {}),
        ...(compare !== undefined ? { compare } : {}),
        ...(compareStart !== undefined ? { compare_start: compareStart } : {}),
        ...(compareEnd !== undefined ? { compare_end: compareEnd } : {}),
        ...(currency !== undefined ? { currency } : {}),
        ...(viewOptions !== undefined ? { view_options: viewOptions } : {}),
    }
}

export function buildTanStackQueryKey(
    endpoint: string,
    urlParamPrefix: string | null,
    state: TableQueryState,
): readonly [string, string, TableQueryState] {
    return [endpoint, urlParamPrefix ?? '_default', normalizeQueryStateForKey(state)] as const
}

interface ConnectedTanStackHandle {
    refresh: (opts?: {
        forceWriteConnection?: boolean | undefined
        include?: readonly IncludeSection[] | undefined
    }) => Promise<void>
    prefetchPage: (state: TableQueryState) => void
    prefetchRowDetails: (endpoint: string) => void
}

export function createTanStackQueryTransport(
    options: TanStackQueryTransportOptions = {},
): TableTransport {
    const defaultClient = options.httpClient ?? createDefaultHttpClient()
    const activeConnections = new Set<ConnectedTanStackHandle>()

    return {
        mode: 'tanstack-query',
        ...createBaseTransportWriteMethods(defaultClient),

        connect<TBoundRow extends TableRow = TableRow>(
            context: TransportContext<TBoundRow>,
        ): TransportConnection<TBoundRow> {
            const queryClient = useQueryClient()
            const initialSnapshot = toValue(context.initial)
            const lastValidSchema = shallowRef(initialSnapshot.schema)
            let forceNextWriteConnection = false
            let nextRefreshInclude: readonly IncludeSection[] | undefined = undefined

            function makeKey(state: TableQueryState) {
                return buildTanStackQueryKey(
                    context.endpoints.value.get,
                    context.schema.value.url_param_prefix,
                    state,
                )
            }

            queryClient.setQueryData<TableInitialPayload<TBoundRow['cells'], TBoundRow>>(
                makeKey(initialSnapshot.state),
                initialSnapshot,
                { updatedAt: Date.now() },
            )

            watch(
                () => toValue(context.initial),
                (nextInitial) => {
                    lastValidSchema.value = nextInitial.schema
                    context.schemaHash.value = nextInitial.schema_hash
                    queryClient.setQueryData<TableInitialPayload<TBoundRow['cells'], TBoundRow>>(
                        makeKey(nextInitial.state),
                        nextInitial,
                        { updatedAt: Date.now() },
                    )
                },
            )

            async function fetchStatePayload(
                state: TableQueryState,
                signal?: AbortSignal,
            ): Promise<TableInitialPayload<TBoundRow['cells'], TBoundRow>> {
                const includeOverride = nextRefreshInclude
                nextRefreshInclude = undefined
                const include =
                    includeOverride !== undefined
                        ? includeOverride
                        : context.include
                          ? toValue(context.include)
                          : undefined
                const url = buildTableGetUrl(context.endpoints.value.get, state, include, {
                    paginationMode: context.schema.value.pagination_mode,
                })
                const forceWrite = forceNextWriteConnection
                forceNextWriteConnection = false

                const response = await context.httpClient.request<
                    TableRefreshPayload<TBoundRow['cells'], TBoundRow>
                >({
                    url,
                    method: 'GET',
                    headers: {
                        'If-None-Match-Schema': context.schemaHash.value,
                    },
                    ...(signal !== undefined ? { signal } : {}),
                    ...(forceWrite ? { forceWriteConnection: true } : {}),
                })

                const payload = response.data
                const resolvedSchema = payload.schema ?? lastValidSchema.value
                lastValidSchema.value = resolvedSchema
                context.schemaHash.value = payload.schema_hash
                context.onPayload?.(payload)

                return {
                    ...payload,
                    schema: resolvedSchema,
                }
            }

            const staleTime = context.staleTime ?? options.staleTime ?? 30_000

            const query = useQuery<TableInitialPayload<TBoundRow['cells'], TBoundRow>, Error>({
                queryKey: computed(() => makeKey(context.queryState.value)),
                queryFn: ({ signal }) => fetchStatePayload(context.queryState.value, signal),
                placeholderData: keepPreviousData,
                staleTime,
                ...(initialSnapshot.dynamic.prefill?.rows_prefilled === true
                    ? { refetchOnMount: false }
                    : {}),
            })

            const activePayload = computed<TableInitialPayload<TBoundRow['cells'], TBoundRow>>(
                () => query.data.value ?? toValue(context.initial),
            )

            async function refresh(refreshOptions?: {
                forceWriteConnection?: boolean | undefined
                include?: readonly IncludeSection[] | undefined
            }): Promise<void> {
                if (refreshOptions?.forceWriteConnection) {
                    forceNextWriteConnection = true
                }
                if (refreshOptions?.include !== undefined) {
                    nextRefreshInclude = refreshOptions.include
                }
                await queryClient.invalidateQueries({
                    queryKey: [
                        context.endpoints.value.get,
                        context.schema.value.url_param_prefix ?? '_default',
                    ],
                })
            }

            function prefetchPage(state: TableQueryState): void {
                if (context.schema.value.pagination_mode === 'none') {
                    return
                }
                void queryClient.prefetchQuery({
                    queryKey: makeKey(state),
                    queryFn: ({ signal }) => fetchStatePayload(state, signal),
                    staleTime,
                })
            }

            async function requestRowDetails(
                endpoint: string,
                signal?: AbortSignal,
            ): Promise<RowDetailPayload> {
                const res = await context.httpClient.request<RowDetailPayload>({
                    url: endpoint,
                    method: 'GET',
                    ...(signal !== undefined ? { signal } : {}),
                })
                return res.data
            }

            async function fetchRowDetails(
                endpoint: string,
                signal?: AbortSignal,
                requestOptions?: { force?: boolean | undefined },
            ): Promise<RowDetailPayload> {
                if (signal?.aborted) {
                    throw new DOMException('Aborted', 'AbortError')
                }

                if (requestOptions?.force) {
                    await queryClient.cancelQueries({
                        queryKey: ['tabula-row-details', endpoint],
                        exact: true,
                    })
                    if (signal?.aborted) {
                        throw new DOMException('Aborted', 'AbortError')
                    }
                }

                const fetchPromise = queryClient.fetchQuery({
                    queryKey: ['tabula-row-details', endpoint],
                    queryFn: ({ signal: querySignal }) =>
                        requestRowDetails(endpoint, querySignal),
                    staleTime: requestOptions?.force ? 0 : staleTime,
                })

                if (!signal) {
                    return await fetchPromise
                }

                let abortHandler: (() => void) | undefined
                try {
                    return await Promise.race([
                        fetchPromise,
                        new Promise<never>((_, reject) => {
                            abortHandler = () => {
                                reject(new DOMException('Aborted', 'AbortError'))
                            }
                            if (signal.aborted) {
                                abortHandler()
                                return
                            }
                            signal.addEventListener('abort', abortHandler, { once: true })
                        }),
                    ])
                } finally {
                    if (abortHandler) {
                        signal.removeEventListener('abort', abortHandler)
                    }
                }
            }

            function prefetchRowDetails(endpoint: string): void {
                void queryClient.prefetchQuery({
                    queryKey: ['tabula-row-details', endpoint],
                    queryFn: ({ signal }) => requestRowDetails(endpoint, signal),
                    staleTime,
                })
            }

            const connectionHandle: ConnectedTanStackHandle = {
                refresh,
                prefetchPage,
                prefetchRowDetails,
            }
            activeConnections.add(connectionHandle)

            function dispose(): void {
                activeConnections.delete(connectionHandle)
            }

            onScopeDispose(dispose)

            function patchRows(nextRows: readonly TBoundRow[]): void {
                if (nextRows.length === 0) {
                    return
                }
                const key = makeKey(context.queryState.value)
                queryClient.setQueryData<TableInitialPayload<TBoundRow['cells'], TBoundRow>>(
                    key,
                    (existing) =>
                        patchRowsInPayload(existing ?? toValue(context.initial), nextRows),
                )
            }

            return {
                ...createPayloadBindings(activePayload),
                isFetching: computed(() => query.isFetching.value),
                isPlaceholderData: computed(() => query.isPlaceholderData.value),
                isError: computed(() => query.isError.value),
                error: computed(() => {
                    const err = query.error.value
                    if (!err) {
                        return null
                    }
                    return err instanceof Error ? err : new Error(String(err))
                }),
                patchRow(rowKey, nextRow) {
                    if (nextRow._key === rowKey) {
                        patchRows([nextRow])
                        return
                    }
                    const key = makeKey(context.queryState.value)
                    queryClient.setQueryData<TableInitialPayload<TBoundRow['cells'], TBoundRow>>(
                        key,
                        (existing) => {
                            const source = existing ?? toValue(context.initial)
                            return {
                                ...source,
                                data: source.data.map((row) =>
                                    row._key === rowKey ? nextRow : row,
                                ),
                            }
                        },
                    )
                },
                patchRows,
                insertRow(row, position = 'top') {
                    const key = makeKey(context.queryState.value)
                    queryClient.setQueryData<TableInitialPayload<TBoundRow['cells'], TBoundRow>>(
                        key,
                        (existing) =>
                            insertRowIntoPayload(
                                existing ?? toValue(context.initial),
                                row,
                                position,
                            ),
                    )
                },
                refresh,
                fetchRange: createConnectionFetchRange(context),
                prefetchPage,
                fetchRowDetails,
                prefetchRowDetails,
                dispose,
            }
        },

        prefetchPage(state: TableQueryState): void {
            for (const conn of activeConnections) {
                conn.prefetchPage(state)
            }
        },

        prefetchRowDetails(endpoint: string): void {
            for (const conn of activeConnections) {
                conn.prefetchRowDetails(endpoint)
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

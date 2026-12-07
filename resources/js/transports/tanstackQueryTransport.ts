import { computed, shallowRef, toValue, watch } from 'vue'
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
import { createDefaultHttpClient } from './httpClient'
import {
    buildTableGetUrl,
    createBaseTransportWriteMethods,
    createConnectionFetchRange,
    insertRowIntoPayload,
} from './types'

function isEmptyFilterValue(value: unknown): boolean {
    if (value === null || value === undefined || value === '') {
        return true
    }
    if (Array.isArray(value)) {
        return value.length === 0
    }
    if (typeof value === 'object') {
        return Object.values(value).every((entry) => entry === null || entry === undefined || entry === '')
    }
    return false
}

export function normalizeQueryStateForKey(state: TableQueryState): TableQueryState {
    const sortedFilters: TableQueryState['filters'] = {}
    for (const key of Object.keys(state.filters).sort()) {
        const value = state.filters[key]
        if (value !== undefined && !isEmptyFilterValue(value)) {
            sortedFilters[key] = value
        }
    }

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
        group_by: state.group_by,
        view: state.view,
        mode: state.mode,
        now: state.now,
        timezone: state.timezone,
        ...(state.date_start ? { date_start: state.date_start } : {}),
        ...(state.date_end ? { date_end: state.date_end } : {}),
        ...(state.date_period ? { date_period: state.date_period } : {}),
    }
}

export function buildTanStackQueryKey(
    endpoint: string,
    urlParamPrefix: string | null,
    state: TableQueryState,
): readonly [string, string, TableQueryState] {
    return [endpoint, urlParamPrefix ?? '_default', normalizeQueryStateForKey(state)] as const
}

export function createTanStackQueryTransport(
    options: TanStackQueryTransportOptions = {},
): TableTransport {
    const defaultClient = options.httpClient ?? createDefaultHttpClient()
    let activeRefresh:
        | ((opts?: {
              forceWriteConnection?: boolean | undefined
              include?: readonly IncludeSection[] | undefined
          }) => Promise<void>)
        | null = null
    let activePrefetch: ((state: TableQueryState) => void) | null = null
    let activePrefetchRowDetails: ((endpoint: string) => void) | null = null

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

            function prefetchRowDetails(endpoint: string): void {
                void queryClient.prefetchQuery({
                    queryKey: ['tabula-row-details', endpoint],
                    queryFn: async ({ signal }) => {
                        const res = await context.httpClient.request<RowDetailPayload>({
                            url: endpoint,
                            method: 'GET',
                            signal,
                        })
                        return res.data
                    },
                    staleTime,
                })
            }

            activeRefresh = refresh
            activePrefetch = prefetchPage
            activePrefetchRowDetails = prefetchRowDetails

            return {
                rows: computed(() => activePayload.value.data),
                dynamic: computed(() => activePayload.value.dynamic),
                meta: computed(() => activePayload.value.meta),
                summaries: computed(() => activePayload.value.summaries),
                groups: computed(() => activePayload.value.groups),
                charts: computed(() => activePayload.value.charts),
                debug: computed(() => activePayload.value.debug),
                serverState: computed(() => activePayload.value.state),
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
            }
        },

        prefetchPage(state: TableQueryState): void {
            activePrefetch?.(state)
        },

        prefetchRowDetails(endpoint: string): void {
            activePrefetchRowDetails?.(endpoint)
        },

        async refresh(refreshOptions?: {
            forceWriteConnection?: boolean | undefined
            include?: readonly IncludeSection[] | undefined
        }): Promise<void> {
            if (activeRefresh) {
                await activeRefresh(refreshOptions)
            }
        },
    }
}

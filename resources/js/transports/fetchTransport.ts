import { computed, onScopeDispose, shallowRef, toValue, watch } from 'vue'
import type {
    FetchTransportOptions,
    TableTransport,
    TransportConnection,
    TransportContext,
} from '../types/transport'
import type { TableQueryState } from '../types/state'
import type {
    IncludeSection,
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
    serializeQueryStateKey,
} from './types'

function isAbortError(error: unknown): boolean {
    if (error instanceof DOMException && error.name === 'AbortError') {
        return true
    }
    return error instanceof Error && error.name === 'AbortError'
}

export function createFetchTransport(options: FetchTransportOptions = {}): TableTransport {
    const defaultClient = options.httpClient ?? createDefaultHttpClient()
    let activeRefresh:
        | ((opts?: {
              forceWriteConnection?: boolean | undefined
              include?: readonly IncludeSection[] | undefined
          }) => Promise<void>)
        | null = null

    return {
        mode: 'fetch',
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

            let activeController: AbortController | null = null
            let requestCounter = 0

            function cancelInFlight(): void {
                if (activeController !== null) {
                    activeController.abort()
                    activeController = null
                }
            }

            onScopeDispose(cancelInFlight)

            watch(
                () => toValue(context.initial),
                (nextInitial) => {
                    cancelInFlight()
                    currentPayload.value = nextInitial
                    context.schemaHash.value = nextInitial.schema_hash
                    lastLoadedStateKey.value = serializeQueryStateKey(nextInitial.state)
                    error.value = null
                    isFetching.value = false
                },
            )

            async function executeGet(
                state: TableQueryState,
                forceWriteConnection = false,
                includeOverride?: readonly IncludeSection[],
            ): Promise<void> {
                cancelInFlight()
                const controller = new AbortController()
                activeController = controller
                const seq = ++requestCounter

                isFetching.value = true
                error.value = null
                // Only a successful response marks a state as loaded; until then reverting to the
                // previous state must refetch (virtual caches may already have been cleared).
                lastLoadedStateKey.value = ''

                try {
                    const include =
                        includeOverride !== undefined
                            ? includeOverride
                            : context.include
                              ? toValue(context.include)
                              : undefined
                    const url = buildTableGetUrl(context.endpoints.value.get, state, include, {
                        paginationMode: context.schema.value.pagination_mode,
                    })
                    const response = await context.httpClient.request<
                        TableRefreshPayload<TBoundRow['cells'], TBoundRow>
                    >({
                        url,
                        method: 'GET',
                        headers: {
                            'If-None-Match-Schema': context.schemaHash.value,
                        },
                        signal: controller.signal,
                        ...(forceWriteConnection ? { forceWriteConnection: true } : {}),
                    })

                    if (seq !== requestCounter) {
                        return
                    }

                    const payload = response.data
                    const mergedPayload: TableInitialPayload<TBoundRow['cells'], TBoundRow> = {
                        ...payload,
                        schema: payload.schema ?? currentPayload.value.schema,
                    }

                    currentPayload.value = mergedPayload
                    context.schemaHash.value = mergedPayload.schema_hash
                    lastLoadedStateKey.value = serializeQueryStateKey(state)
                    context.onPayload?.(payload)
                } catch (err) {
                    if (seq !== requestCounter || isAbortError(err)) {
                        return
                    }
                    error.value = err instanceof Error ? err : new Error(String(err))
                } finally {
                    if (seq === requestCounter) {
                        activeController = null
                        isFetching.value = false
                    }
                }
            }

            watch(
                () => serializeQueryStateKey(context.queryState.value),
                (nextKey) => {
                    if (nextKey === lastLoadedStateKey.value) {
                        return
                    }
                    void executeGet(context.queryState.value)
                },
            )

            async function refresh(refreshOptions?: {
                forceWriteConnection?: boolean | undefined
                include?: readonly IncludeSection[] | undefined
            }): Promise<void> {
                await executeGet(
                    context.queryState.value,
                    refreshOptions?.forceWriteConnection ?? false,
                    refreshOptions?.include,
                )
            }

            activeRefresh = refresh

            return {
                rows: computed(() => currentPayload.value.data),
                dynamic: computed(() => currentPayload.value.dynamic),
                meta: computed(() => currentPayload.value.meta),
                summaries: computed(() => currentPayload.value.summaries),
                groups: computed(() => currentPayload.value.groups),
                charts: computed(() => currentPayload.value.charts),
                debug: computed(() => currentPayload.value.debug),
                serverState: computed(() => currentPayload.value.state),
                isFetching: computed(() => isFetching.value),
                isPlaceholderData: computed(
                    () => isFetching.value && currentPayload.value.data.length > 0,
                ),
                isError: computed(() => error.value !== null),
                error: computed(() => error.value),
                patchRow(rowKey, nextRow) {
                    currentPayload.value = {
                        ...currentPayload.value,
                        data: currentPayload.value.data.map((row) =>
                            row._key === rowKey ? nextRow : row,
                        ),
                    }
                },
                insertRow(row, position = 'top') {
                    currentPayload.value = insertRowIntoPayload(currentPayload.value, row, position)
                },
                refresh,
                fetchRange: createConnectionFetchRange(context),
                dispose: cancelInFlight,
            }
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

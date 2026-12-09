import { computed, onScopeDispose, shallowRef, toValue, watch } from 'vue'
import {
    buildTableGetUrl,
    createPayloadBindings,
    insertRowIntoPayload,
    patchRowsInPayload,
    serializeQueryStateKey,
} from '../transports/types'
import { cloneQueryState } from '../utils/queryState'
import type { TransportMode } from '../types/schema'
import type { TableQueryState } from '../types/state'
import type {
    TableTransport,
    TransportConnection,
    TransportContext,
    WriteRequestOptions,
} from '../types/transport'
import type {
    ActionExecutionPayload,
    ActionExecutionResponse,
    AiActionItemsRequestPayload,
    AiActionItemsResponse,
    AiActionProposalResponse,
    AiActionProposeRequestPayload,
    BulkActionStatusResponse,
    ComponentInteractionResponse,
    ExportInitResponse,
    ExportRequestPayload,
    ExportStatusResponse,
    FilterOptionsResponse,
    ImportCommitPayload,
    ImportCommitResponse,
    ImportPreviewResponse,
    ImportStatusResponse,
    IncludeSection,
    RowDetailPayload,
    SetOperationPayload,
    TableInitialPayload,
    TableRefreshPayload,
    TableRow,
} from '../types/wire'

export interface MockGetCall {
    url: string
    state: TableQueryState
    forceWriteConnection: boolean
    include?: readonly IncludeSection[] | undefined
    rangeOffset?: number | undefined
    rangeLimit?: number | undefined
    signal?: AbortSignal | undefined
}

export interface MockSetCall {
    endpoint: string
    payload: SetOperationPayload
    options?: WriteRequestOptions | undefined
}

export interface MockActionCall {
    endpoint: string
    payload: ActionExecutionPayload
    options?: WriteRequestOptions | undefined
}

export interface MockActionModalCall {
    endpoint: string
}

export interface MockActionStatusCall {
    statusUrl: string
}

export interface MockRefreshCall {
    forceWriteConnection: boolean
    include?: readonly IncludeSection[] | undefined
}

export interface MockPrefetchCall {
    state: TableQueryState
    url: string
}

export interface MockExportCall {
    endpoint: string
    payload: ExportRequestPayload
    options?: WriteRequestOptions | undefined
}

export interface MockExportStatusCall {
    statusUrl: string
}

export interface MockFilterOptionsCall {
    endpoint: string
    params: {
        q?: string | undefined
        page?: number | undefined
        depends?: Record<string, unknown> | undefined
    }
}

export interface MockRowDetailsCall {
    endpoint: string
}

export interface MockImportPreviewCall {
    endpoint: string
    formData: FormData
    options?: WriteRequestOptions | undefined
}

export interface MockImportCommitCall {
    endpoint: string
    payload: ImportCommitPayload
    options?: WriteRequestOptions | undefined
}

export interface MockImportStatusCall {
    statusUrl: string
}

export interface MockAiProposeActionCall {
    endpoint: string
    payload: AiActionProposeRequestPayload
    options?: Pick<WriteRequestOptions, 'signal'> | undefined
}

export interface MockAiActionItemsCall {
    endpoint: string
    payload: AiActionItemsRequestPayload
    options?: Pick<WriteRequestOptions, 'signal'> | undefined
}

export type MockGetHandler<TRow extends TableRow = TableRow> = (
    call: MockGetCall,
) => TableRefreshPayload<TRow['cells'], TRow> | Promise<TableRefreshPayload<TRow['cells'], TRow>>

export type MockSetHandler = (call: MockSetCall) => unknown | Promise<unknown>

export type MockActionHandler = (
    call: MockActionCall,
) => ActionExecutionResponse | Promise<ActionExecutionResponse>

export type MockActionModalHandler = (
    endpoint: string,
) =>
    | Record<string, unknown>
    | TableInitialPayload
    | Promise<Record<string, unknown> | TableInitialPayload>

export type MockActionStatusHandler = (
    statusUrl: string,
) => BulkActionStatusResponse | Promise<BulkActionStatusResponse>

export type MockExportHandler = (
    call: MockExportCall,
) => ExportInitResponse | Promise<ExportInitResponse>

export type MockExportStatusHandler = (
    statusUrl: string,
) => ExportStatusResponse | Promise<ExportStatusResponse>

export type MockRowDetailsHandler = (
    endpoint: string,
) => RowDetailPayload | Promise<RowDetailPayload>

export type MockImportPreviewHandler = (
    call: MockImportPreviewCall,
) => ImportPreviewResponse | Promise<ImportPreviewResponse>

export type MockImportCommitHandler = (
    call: MockImportCommitCall,
) => ImportCommitResponse | Promise<ImportCommitResponse>

export type MockImportStatusHandler = (
    statusUrl: string,
) => ImportStatusResponse | Promise<ImportStatusResponse>

export type MockAiProposeActionHandler = (
    call: MockAiProposeActionCall,
) => AiActionProposalResponse | Promise<AiActionProposalResponse>

export type MockAiActionItemsHandler = (
    call: MockAiActionItemsCall,
) => AiActionItemsResponse | Promise<AiActionItemsResponse>

export interface CreateMockTransportOptions<TRow extends TableRow = TableRow> {
    mode?: TransportMode | (string & {}) | undefined
    getHandler?: MockGetHandler<TRow> | undefined
    setHandler?: MockSetHandler | undefined
    actionHandler?: MockActionHandler | undefined
    actionModalHandler?: MockActionModalHandler | undefined
    actionStatusHandler?: MockActionStatusHandler | undefined
    exportHandler?: MockExportHandler | undefined
    exportStatusHandler?: MockExportStatusHandler | undefined
    rowDetailsHandler?: MockRowDetailsHandler | undefined
    importPreviewHandler?: MockImportPreviewHandler | undefined
    importCommitHandler?: MockImportCommitHandler | undefined
    importStatusHandler?: MockImportStatusHandler | undefined
    aiProposeActionHandler?: MockAiProposeActionHandler | undefined
    aiActionItemsHandler?: MockAiActionItemsHandler | undefined
    filterOptionsHandler?:
        | ((
              endpoint: string,
              params: {
                  q?: string | undefined
                  page?: number | undefined
                  depends?: Record<string, unknown> | undefined
              },
          ) => FilterOptionsResponse | Promise<FilterOptionsResponse>)
        | undefined
}

export interface MockTableTransport<TRow extends TableRow = TableRow> extends TableTransport<TRow> {
    readonly getCalls: readonly MockGetCall[]
    readonly setCalls: readonly MockSetCall[]
    readonly actionCalls: readonly MockActionCall[]
    readonly actionModalCalls: readonly MockActionModalCall[]
    readonly actionStatusCalls: readonly MockActionStatusCall[]
    readonly refreshCalls: readonly MockRefreshCall[]
    readonly prefetchCalls: readonly MockPrefetchCall[]
    readonly exportCalls: readonly MockExportCall[]
    readonly exportStatusCalls: readonly MockExportStatusCall[]
    readonly filterOptionsCalls: readonly MockFilterOptionsCall[]
    readonly rowDetailsCalls: readonly MockRowDetailsCall[]
    readonly importPreviewCalls: readonly MockImportPreviewCall[]
    readonly importCommitCalls: readonly MockImportCommitCall[]
    readonly importStatusCalls: readonly MockImportStatusCall[]
    readonly aiProposeActionCalls: readonly MockAiProposeActionCall[]
    readonly aiActionItemsCalls: readonly MockAiActionItemsCall[]
    readonly prefetchRowDetailsCalls: readonly string[]
    resetCalls(): void
    setGetHandler(handler: MockGetHandler<TRow> | undefined): void
    setSetHandler(handler: MockSetHandler | undefined): void
    setActionHandler(handler: MockActionHandler | undefined): void
    setActionModalPropsHandler(handler: MockActionModalHandler | undefined): void
    setActionStatusHandler(handler: MockActionStatusHandler | undefined): void
    setExportHandler(handler: MockExportHandler | undefined): void
    setExportStatusHandler(handler: MockExportStatusHandler | undefined): void
    setRowDetailsHandler(handler: MockRowDetailsHandler | undefined): void
    setImportPreviewHandler(handler: MockImportPreviewHandler | undefined): void
    setImportCommitHandler(handler: MockImportCommitHandler | undefined): void
    setImportStatusHandler(handler: MockImportStatusHandler | undefined): void
    setAiProposeActionHandler(handler: MockAiProposeActionHandler | undefined): void
    setAiActionItemsHandler(handler: MockAiActionItemsHandler | undefined): void
    enqueueGetResponse(response: TableRefreshPayload<TRow['cells'], TRow> | Error): void
    enqueueSetResponse(response: unknown | Error): void
    enqueueActionResponse(response: ActionExecutionResponse | Error): void
    enqueueActionModalPropsResponse(
        response: Record<string, unknown> | TableInitialPayload | Error,
    ): void
    enqueueActionStatusResponse(response: BulkActionStatusResponse | Error): void
    enqueueExportResponse(response: ExportInitResponse | Error): void
    enqueueExportStatusResponse(response: ExportStatusResponse | Error): void
    enqueueFilterOptionsResponse(response: FilterOptionsResponse | Error): void
    enqueueRowDetailsResponse(response: RowDetailPayload | Error): void
    enqueueImportPreviewResponse(response: ImportPreviewResponse | Error): void
    enqueueImportCommitResponse(response: ImportCommitResponse | Error): void
    enqueueImportStatusResponse(response: ImportStatusResponse | Error): void
    enqueueAiProposeActionResponse(response: AiActionProposalResponse | Error): void
    enqueueAiActionItemsResponse(response: AiActionItemsResponse | Error): void
}

function awaitWithAbort<T>(promise: Promise<T>, signal?: AbortSignal): Promise<T> {
    if (!signal) {
        return promise
    }
    if (signal.aborted) {
        return Promise.reject(new DOMException('Aborted', 'AbortError'))
    }
    return new Promise<T>((resolve, reject) => {
        const onAbort = () => {
            signal.removeEventListener('abort', onAbort)
            reject(new DOMException('Aborted', 'AbortError'))
        }
        signal.addEventListener('abort', onAbort, { once: true })
        promise.then(
            (val) => {
                signal.removeEventListener('abort', onAbort)
                resolve(val)
            },
            (err) => {
                signal.removeEventListener('abort', onAbort)
                reject(err)
            },
        )
    })
}

export function createMockTransport<TRow extends TableRow = TableRow>(
    options: CreateMockTransportOptions<TRow> = {},
): MockTableTransport<TRow> {
    const getCalls: MockGetCall[] = []
    const setCalls: MockSetCall[] = []
    const actionCalls: MockActionCall[] = []
    const actionModalCalls: MockActionModalCall[] = []
    const actionStatusCalls: MockActionStatusCall[] = []
    const refreshCalls: MockRefreshCall[] = []
    const prefetchCalls: MockPrefetchCall[] = []
    const exportCalls: MockExportCall[] = []
    const exportStatusCalls: MockExportStatusCall[] = []
    const filterOptionsCalls: MockFilterOptionsCall[] = []
    const rowDetailsCalls: MockRowDetailsCall[] = []
    const importPreviewCalls: MockImportPreviewCall[] = []
    const importCommitCalls: MockImportCommitCall[] = []
    const importStatusCalls: MockImportStatusCall[] = []
    const aiProposeActionCalls: MockAiProposeActionCall[] = []
    const aiActionItemsCalls: MockAiActionItemsCall[] = []
    const prefetchRowDetailsCalls: string[] = []

    const getQueue: Array<TableRefreshPayload | Error> = []
    const setQueue: Array<unknown> = []
    const actionQueue: Array<ActionExecutionResponse | Error> = []
    const actionModalQueue: Array<Record<string, unknown> | TableInitialPayload | Error> = []
    const actionStatusQueue: Array<BulkActionStatusResponse | Error> = []
    const exportQueue: Array<ExportInitResponse | Error> = []
    const exportStatusQueue: Array<ExportStatusResponse | Error> = []
    const filterOptionsQueue: Array<FilterOptionsResponse | Error> = []
    const rowDetailsQueue: Array<RowDetailPayload | Error> = []
    const importPreviewQueue: Array<ImportPreviewResponse | Error> = []
    const importCommitQueue: Array<ImportCommitResponse | Error> = []
    const importStatusQueue: Array<ImportStatusResponse | Error> = []
    const aiProposeActionQueue: Array<AiActionProposalResponse | Error> = []
    const aiActionItemsQueue: Array<AiActionItemsResponse | Error> = []

    let activeGetHandler: MockGetHandler | undefined = options.getHandler
    let activeSetHandler: MockSetHandler | undefined = options.setHandler
    let activeActionHandler: MockActionHandler | undefined = options.actionHandler
    let activeActionModalHandler: MockActionModalHandler | undefined = options.actionModalHandler
    let activeActionStatusHandler: MockActionStatusHandler | undefined = options.actionStatusHandler
    let activeExportHandler: MockExportHandler | undefined = options.exportHandler
    let activeExportStatusHandler: MockExportStatusHandler | undefined = options.exportStatusHandler
    let activeRowDetailsHandler: MockRowDetailsHandler | undefined = options.rowDetailsHandler
    let activeImportPreviewHandler: MockImportPreviewHandler | undefined =
        options.importPreviewHandler
    let activeImportCommitHandler: MockImportCommitHandler | undefined = options.importCommitHandler
    let activeImportStatusHandler: MockImportStatusHandler | undefined = options.importStatusHandler
    let activeAiProposeActionHandler: MockAiProposeActionHandler | undefined =
        options.aiProposeActionHandler
    let activeAiActionItemsHandler: MockAiActionItemsHandler | undefined =
        options.aiActionItemsHandler

    const activeConnections = new Set<{
        refresh: (refreshOptions?: {
            forceWriteConnection?: boolean | undefined
            include?: readonly IncludeSection[] | undefined
        }) => Promise<void>
        prefetchPage: (state: TableQueryState) => void
        prefetchRowDetails: (endpoint: string) => void
    }>()
    let activeEndpoint = '/tabula/mock/data'

    async function resolveRowDetails(
        endpoint: string,
        signal?: AbortSignal,
    ): Promise<RowDetailPayload> {
        rowDetailsCalls.push({ endpoint })

        if (signal?.aborted) {
            throw new DOMException('Aborted', 'AbortError')
        }

        if (rowDetailsQueue.length > 0) {
            const queued = rowDetailsQueue.shift()
            if (queued instanceof Error) {
                throw queued
            }
            if (queued !== undefined) {
                return queued
            }
        }

        if (activeRowDetailsHandler !== undefined) {
            return await awaitWithAbort(Promise.resolve(activeRowDetailsHandler(endpoint)), signal)
        }

        return {
            row_key: '1',
            sections: [],
            actions: [],
        }
    }

    return {
        mode: options.mode ?? 'fetch',
        getCalls,
        setCalls,
        actionCalls,
        actionModalCalls,
        actionStatusCalls,
        refreshCalls,
        prefetchCalls,
        exportCalls,
        exportStatusCalls,
        filterOptionsCalls,
        rowDetailsCalls,
        importPreviewCalls,
        importCommitCalls,
        importStatusCalls,
        aiProposeActionCalls,
        aiActionItemsCalls,
        prefetchRowDetailsCalls,

        resetCalls(): void {
            getCalls.length = 0
            setCalls.length = 0
            actionCalls.length = 0
            actionModalCalls.length = 0
            actionStatusCalls.length = 0
            refreshCalls.length = 0
            prefetchCalls.length = 0
            exportCalls.length = 0
            exportStatusCalls.length = 0
            filterOptionsCalls.length = 0
            rowDetailsCalls.length = 0
            importPreviewCalls.length = 0
            importCommitCalls.length = 0
            importStatusCalls.length = 0
            aiProposeActionCalls.length = 0
            aiActionItemsCalls.length = 0
            prefetchRowDetailsCalls.length = 0
        },

        setGetHandler(handler: MockGetHandler<TRow> | undefined): void {
            activeGetHandler = handler
        },

        setSetHandler(handler: MockSetHandler | undefined): void {
            activeSetHandler = handler
        },

        setActionHandler(handler: MockActionHandler | undefined): void {
            activeActionHandler = handler
        },

        setActionModalPropsHandler(handler: MockActionModalHandler | undefined): void {
            activeActionModalHandler = handler
        },

        setActionStatusHandler(handler: MockActionStatusHandler | undefined): void {
            activeActionStatusHandler = handler
        },

        setExportHandler(handler: MockExportHandler | undefined): void {
            activeExportHandler = handler
        },

        setExportStatusHandler(handler: MockExportStatusHandler | undefined): void {
            activeExportStatusHandler = handler
        },

        setRowDetailsHandler(handler: MockRowDetailsHandler | undefined): void {
            activeRowDetailsHandler = handler
        },

        setImportPreviewHandler(handler: MockImportPreviewHandler | undefined): void {
            activeImportPreviewHandler = handler
        },

        setImportCommitHandler(handler: MockImportCommitHandler | undefined): void {
            activeImportCommitHandler = handler
        },

        setImportStatusHandler(handler: MockImportStatusHandler | undefined): void {
            activeImportStatusHandler = handler
        },

        setAiProposeActionHandler(handler: MockAiProposeActionHandler | undefined): void {
            activeAiProposeActionHandler = handler
        },

        setAiActionItemsHandler(handler: MockAiActionItemsHandler | undefined): void {
            activeAiActionItemsHandler = handler
        },

        enqueueGetResponse(response: TableRefreshPayload<TRow['cells'], TRow> | Error): void {
            getQueue.push(response)
        },

        enqueueSetResponse(response: unknown | Error): void {
            setQueue.push(response)
        },

        enqueueActionResponse(response: ActionExecutionResponse | Error): void {
            actionQueue.push(response)
        },

        enqueueActionModalPropsResponse(
            response: Record<string, unknown> | TableInitialPayload | Error,
        ): void {
            actionModalQueue.push(response)
        },

        enqueueActionStatusResponse(response: BulkActionStatusResponse | Error): void {
            actionStatusQueue.push(response)
        },

        enqueueExportResponse(response: ExportInitResponse | Error): void {
            exportQueue.push(response)
        },

        enqueueExportStatusResponse(response: ExportStatusResponse | Error): void {
            exportStatusQueue.push(response)
        },

        enqueueFilterOptionsResponse(response: FilterOptionsResponse | Error): void {
            filterOptionsQueue.push(response)
        },

        enqueueRowDetailsResponse(response: RowDetailPayload | Error): void {
            rowDetailsQueue.push(response)
        },

        enqueueImportPreviewResponse(response: ImportPreviewResponse | Error): void {
            importPreviewQueue.push(response)
        },

        enqueueImportCommitResponse(response: ImportCommitResponse | Error): void {
            importCommitQueue.push(response)
        },

        enqueueImportStatusResponse(response: ImportStatusResponse | Error): void {
            importStatusQueue.push(response)
        },

        enqueueAiProposeActionResponse(response: AiActionProposalResponse | Error): void {
            aiProposeActionQueue.push(response)
        },

        enqueueAiActionItemsResponse(response: AiActionItemsResponse | Error): void {
            aiActionItemsQueue.push(response)
        },

        connect<TBoundRow extends TableRow = TRow>(
            context: TransportContext<TBoundRow>,
        ): TransportConnection<TBoundRow> {
            const initialPayload = toValue(context.initial)
            const currentPayload = shallowRef<TableInitialPayload<TBoundRow['cells'], TBoundRow>>(
                initialPayload,
            )
            const isFetching = shallowRef(false)
            const error = shallowRef<Error | null>(null)
            const lastLoadedStateKey = shallowRef(serializeQueryStateKey(initialPayload.state))
            let disposed = false
            let requestCounter = 0

            activeEndpoint = context.endpoints.value.get

            watch(
                () => toValue(context.initial),
                (nextInitial) => {
                    currentPayload.value = nextInitial
                    context.schemaHash.value = nextInitial.schema_hash
                    lastLoadedStateKey.value = serializeQueryStateKey(nextInitial.state)
                    error.value = null
                    isFetching.value = false
                    activeEndpoint = nextInitial.endpoints.get
                },
            )

            async function executeGet(
                state: TableQueryState,
                forceWriteConnection = false,
                includeOverride?: readonly IncludeSection[],
            ): Promise<void> {
                const seq = ++requestCounter
                const snapshotState = cloneQueryState(state)
                const include =
                    includeOverride !== undefined
                        ? includeOverride
                        : context.include
                          ? toValue(context.include)
                          : undefined
                const url = buildTableGetUrl(context.endpoints.value.get, snapshotState, include, {
                    paginationMode: context.schema.value.pagination_mode,
                })
                const call: MockGetCall = {
                    url,
                    state: snapshotState,
                    forceWriteConnection,
                    ...(include !== undefined ? { include } : {}),
                }
                getCalls.push(call)

                isFetching.value = true
                error.value = null

                try {
                    let nextPayload: TableRefreshPayload

                    if (getQueue.length > 0) {
                        const queued = getQueue.shift()
                        if (queued instanceof Error) {
                            throw queued
                        }
                        if (queued === undefined) {
                            throw new Error('Unexpected empty mock response.')
                        }
                        nextPayload = queued
                    } else if (activeGetHandler !== undefined) {
                        nextPayload = await activeGetHandler(call)
                    } else {
                        nextPayload = {
                            ...currentPayload.value,
                            schema: null,
                            state: snapshotState,
                        }
                    }

                    if (disposed || seq !== requestCounter) {
                        return
                    }

                    const typedPayload = nextPayload as TableRefreshPayload<
                        TBoundRow['cells'],
                        TBoundRow
                    >
                    const mergedPayload: TableInitialPayload<TBoundRow['cells'], TBoundRow> = {
                        ...typedPayload,
                        schema: typedPayload.schema ?? currentPayload.value.schema,
                    }

                    currentPayload.value = mergedPayload
                    context.schemaHash.value = mergedPayload.schema_hash
                    lastLoadedStateKey.value = serializeQueryStateKey(snapshotState)
                    context.onPayload?.(typedPayload)
                } catch (err) {
                    if (disposed || seq !== requestCounter) {
                        return
                    }
                    error.value = err instanceof Error ? err : new Error(String(err))
                } finally {
                    if (!disposed && seq === requestCounter) {
                        isFetching.value = false
                    }
                }
            }

            watch(
                () => serializeQueryStateKey(context.queryState.value),
                (nextKey) => {
                    if (disposed || nextKey === lastLoadedStateKey.value) {
                        return
                    }
                    void executeGet(context.queryState.value)
                },
            )

            async function refresh(refreshOptions?: {
                forceWriteConnection?: boolean | undefined
                include?: readonly IncludeSection[] | undefined
            }): Promise<void> {
                const forceWriteConnection = refreshOptions?.forceWriteConnection ?? false
                refreshCalls.push({
                    forceWriteConnection,
                    ...(refreshOptions?.include !== undefined
                        ? { include: refreshOptions.include }
                        : {}),
                })
                await executeGet(
                    context.queryState.value,
                    forceWriteConnection,
                    refreshOptions?.include,
                )
            }

            function prefetchPage(state: TableQueryState): void {
                if (context.schema.value.pagination_mode === 'none') {
                    return
                }
                const snapshotState = cloneQueryState(state)
                const include = context.include ? toValue(context.include) : undefined
                const url = buildTableGetUrl(context.endpoints.value.get, snapshotState, include, {
                    paginationMode: context.schema.value.pagination_mode,
                })
                prefetchCalls.push({ state: snapshotState, url })
            }

            function prefetchRowDetails(endpoint: string): void {
                prefetchRowDetailsCalls.push(endpoint)
            }

            const connectionHandle = {
                refresh,
                prefetchPage,
                prefetchRowDetails,
            }
            activeConnections.add(connectionHandle)

            function dispose(): void {
                disposed = true
                activeConnections.delete(connectionHandle)
            }

            onScopeDispose(dispose)

            function patchRows(nextRows: readonly TBoundRow[]): void {
                currentPayload.value = patchRowsInPayload(currentPayload.value, nextRows)
            }

            async function fetchRange(
                range: { offset: number; limit: number },
                rangeOptions?: {
                    signal?: AbortSignal | undefined
                    include?: readonly IncludeSection[] | undefined
                },
            ): Promise<TableRefreshPayload<TBoundRow['cells'], TBoundRow>> {
                const snapshotState = cloneQueryState(context.queryState.value)
                const include = rangeOptions?.include ?? ['rows']
                const url = buildTableGetUrl(context.endpoints.value.get, snapshotState, include, {
                    paginationMode: context.schema.value.pagination_mode,
                    rangeOffset: range.offset,
                    rangeLimit: range.limit,
                })
                const call: MockGetCall = {
                    url,
                    state: snapshotState,
                    forceWriteConnection: false,
                    include,
                    rangeOffset: range.offset,
                    rangeLimit: range.limit,
                    ...(rangeOptions?.signal !== undefined ? { signal: rangeOptions.signal } : {}),
                }
                getCalls.push(call)

                if (rangeOptions?.signal?.aborted) {
                    throw new DOMException('Aborted', 'AbortError')
                }

                let nextPayload: TableRefreshPayload
                if (getQueue.length > 0) {
                    const queued = getQueue.shift()
                    if (queued instanceof Error) {
                        throw queued
                    }
                    if (queued === undefined) {
                        throw new Error('Unexpected empty mock response.')
                    }
                    nextPayload = queued
                } else if (activeGetHandler !== undefined) {
                    nextPayload = await awaitWithAbort(
                        Promise.resolve(activeGetHandler(call)),
                        rangeOptions?.signal,
                    )
                } else {
                    nextPayload = {
                        ...currentPayload.value,
                        schema: null,
                        data: [],
                        state: snapshotState,
                    }
                }

                if (disposed || rangeOptions?.signal?.aborted) {
                    throw new DOMException('Aborted', 'AbortError')
                }

                return nextPayload as TableRefreshPayload<TBoundRow['cells'], TBoundRow>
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
                insertRow(row, position = 'top') {
                    currentPayload.value = insertRowIntoPayload(currentPayload.value, row, position)
                },
                refresh,
                fetchRange,
                prefetchPage,
                fetchRowDetails: resolveRowDetails,
                prefetchRowDetails,
                dispose,
            }
        },

        async mutateSet<TResponse = unknown>(
            endpoint: string,
            payload: SetOperationPayload,
            writeOptions?: WriteRequestOptions,
        ): Promise<TResponse> {
            const call: MockSetCall = {
                endpoint,
                payload,
                ...(writeOptions !== undefined ? { options: writeOptions } : {}),
            }
            setCalls.push(call)

            if (setQueue.length > 0) {
                const queued = setQueue.shift()
                if (queued instanceof Error) {
                    throw queued
                }
                return queued as TResponse
            }

            if (activeSetHandler !== undefined) {
                return (await activeSetHandler(call)) as TResponse
            }

            if (payload.operation === 'save_preferences') {
                return {
                    ok: true,
                    columns: payload.columns,
                    density: payload.density,
                    per_page: payload.per_page,
                } as TResponse
            }

            if (payload.operation === 'reset_preferences') {
                return { ok: true } as TResponse
            }

            if (payload.operation === 'save_view') {
                return {
                    ok: true,
                    view: {
                        id: `mock_view_${setCalls.length}`,
                        name: payload.name,
                        group: payload.group ?? null,
                        is_preset: false,
                        is_shared: payload.is_shared ?? false,
                        is_locked: payload.is_locked ?? false,
                        is_pinned: payload.is_pinned ?? false,
                        is_default: payload.is_default ?? false,
                        can_edit: true,
                        state: payload.state,
                    },
                } as TResponse
            }

            if (payload.operation === 'update_view') {
                return {
                    ok: true,
                    view: {
                        id: payload.view_id,
                        name: payload.name ?? payload.view_id,
                        group: payload.group ?? null,
                        is_preset: false,
                        is_shared: payload.is_shared ?? false,
                        is_locked: payload.is_locked ?? false,
                        is_pinned: payload.is_pinned ?? false,
                        is_default: payload.is_default ?? false,
                        can_edit: true,
                        state: payload.state ?? {},
                    },
                } as TResponse
            }

            if (payload.operation === 'duplicate_view') {
                return {
                    ok: true,
                    view: {
                        id: `mock_dup_${setCalls.length}`,
                        name: payload.name ?? `${payload.view_id} (Copy)`,
                        group: null,
                        is_preset: false,
                        is_shared: false,
                        is_locked: false,
                        is_pinned: false,
                        is_default: false,
                        can_edit: true,
                        state: {},
                    },
                } as TResponse
            }

            if (payload.operation === 'delete_view') {
                return {
                    ok: true,
                    deleted_id: payload.view_id,
                } as TResponse
            }

            if (payload.operation === 'create_snapshot') {
                const snapshotId = `01JMOCKSNAP${String(setCalls.length).padStart(15, '0')}`
                return {
                    ok: true,
                    snapshot_id: snapshotId,
                    url: `/tabula/test-table?snapshot=${snapshotId}`,
                    expires_at: '2026-12-23T01:15:50Z',
                    ttl_days: 14,
                } as TResponse
            }

            if (payload.operation === 'audit_ai_brief_copy') {
                return { ok: true } as TResponse
            }

            const defaultResponse: ComponentInteractionResponse = {
                ok: true,
                status: 'success',
                refresh: 'none',
                meta: {},
            }
            const result: unknown = defaultResponse
            return result as TResponse
        },

        async executeAction(
            endpoint: string,
            payload: ActionExecutionPayload,
            writeOptions?: WriteRequestOptions,
        ): Promise<ActionExecutionResponse> {
            const call: MockActionCall = {
                endpoint,
                payload,
                ...(writeOptions !== undefined ? { options: writeOptions } : {}),
            }
            actionCalls.push(call)

            if (actionQueue.length > 0) {
                const queued = actionQueue.shift()
                if (queued instanceof Error) {
                    throw queued
                }
                if (queued === undefined) {
                    throw new Error('Unexpected empty mock action response.')
                }
                return queued
            }

            if (activeActionHandler !== undefined) {
                return await activeActionHandler(call)
            }

            return {
                ok: true,
                status: 'success',
                message: null,
                refresh: 'none',
                clear_selection: false,
                redirect: null,
                download: null,
                undo: null,
                row: null,
                meta: {},
            }
        },

        async fetchActionModalProps<TProps = Record<string, unknown>>(
            endpoint: string,
        ): Promise<TProps> {
            actionModalCalls.push({ endpoint })

            if (actionModalQueue.length > 0) {
                const queued = actionModalQueue.shift()
                if (queued instanceof Error) {
                    throw queued
                }
                return (queued ?? {}) as TProps
            }

            if (activeActionModalHandler !== undefined) {
                return (await activeActionModalHandler(endpoint)) as TProps
            }

            return {} as TProps
        },

        async pollActionStatus(statusUrl: string): Promise<BulkActionStatusResponse> {
            actionStatusCalls.push({ statusUrl })

            if (actionStatusQueue.length > 0) {
                const queued = actionStatusQueue.shift()
                if (queued instanceof Error) {
                    throw queued
                }
                if (queued === undefined) {
                    throw new Error('Unexpected empty mock action status response.')
                }
                return queued
            }

            if (activeActionStatusHandler !== undefined) {
                return await activeActionStatusHandler(statusUrl)
            }

            return {
                batch_id: 'mock-batch',
                status: 'completed',
                processed_rows: 0,
                total_rows: 0,
                message: null,
                error: null,
                result: null,
            }
        },

        async requestExport(
            endpoint: string,
            payload: ExportRequestPayload,
            writeOptions?: WriteRequestOptions,
        ): Promise<ExportInitResponse> {
            const call: MockExportCall = {
                endpoint,
                payload,
                ...(writeOptions !== undefined ? { options: writeOptions } : {}),
            }
            exportCalls.push(call)

            if (exportQueue.length > 0) {
                const queued = exportQueue.shift()
                if (queued instanceof Error) {
                    throw queued
                }
                if (queued !== undefined) {
                    return queued
                }
            }

            if (activeExportHandler !== undefined) {
                return await activeExportHandler(call)
            }

            return {
                mode: 'sync',
                filename: 'export.csv',
                download_url: '/export.csv',
            }
        },

        async pollExportStatus(statusUrl: string): Promise<ExportStatusResponse> {
            exportStatusCalls.push({ statusUrl })

            if (exportStatusQueue.length > 0) {
                const queued = exportStatusQueue.shift()
                if (queued instanceof Error) {
                    throw queued
                }
                if (queued !== undefined) {
                    return queued
                }
            }

            if (activeExportStatusHandler !== undefined) {
                return await activeExportStatusHandler(statusUrl)
            }

            return {
                export_id: 'mock-export',
                status: 'completed',
                processed_rows: 0,
                total_rows: 0,
                download_url: '/export.csv',
                error: null,
            }
        },

        async fetchFilterOptions(
            endpoint: string,
            params: {
                q?: string | undefined
                page?: number | undefined
                depends?: Record<string, unknown> | undefined
            },
            _signal?: AbortSignal,
        ): Promise<FilterOptionsResponse> {
            filterOptionsCalls.push({ endpoint, params })

            if (filterOptionsQueue.length > 0) {
                const queued = filterOptionsQueue.shift()
                if (queued instanceof Error) {
                    throw queued
                }
                if (queued !== undefined) {
                    return queued
                }
            }

            if (options.filterOptionsHandler) {
                return await options.filterOptionsHandler(endpoint, params)
            }
            return { options: [], has_more: false }
        },

        async fetchRowDetails(endpoint: string, signal?: AbortSignal): Promise<RowDetailPayload> {
            return await resolveRowDetails(endpoint, signal)
        },

        async importPreview(
            endpoint: string,
            formData: FormData,
            writeOptions?: WriteRequestOptions,
        ): Promise<ImportPreviewResponse> {
            const call: MockImportPreviewCall = {
                endpoint,
                formData,
                ...(writeOptions !== undefined ? { options: writeOptions } : {}),
            }
            importPreviewCalls.push(call)

            if (importPreviewQueue.length > 0) {
                const queued = importPreviewQueue.shift()
                if (queued instanceof Error) {
                    throw queued
                }
                if (queued !== undefined) {
                    return queued
                }
            }

            if (activeImportPreviewHandler !== undefined) {
                return await activeImportPreviewHandler(call)
            }

            return {
                import_token: 'mock-import-token',
                headers: [],
                detected_mapping: {},
                detected_encoding: 'utf-8',
                detected_delimiter: ',',
                total_rows: 0,
                valid_rows: 0,
                invalid_rows: 0,
                sample_rows: [],
                errors: [],
            }
        },

        async importCommit(
            endpoint: string,
            payload: ImportCommitPayload,
            writeOptions?: WriteRequestOptions,
        ): Promise<ImportCommitResponse> {
            const call: MockImportCommitCall = {
                endpoint,
                payload,
                ...(writeOptions !== undefined ? { options: writeOptions } : {}),
            }
            importCommitCalls.push(call)

            if (importCommitQueue.length > 0) {
                const queued = importCommitQueue.shift()
                if (queued instanceof Error) {
                    throw queued
                }
                if (queued !== undefined) {
                    return queued
                }
            }

            if (activeImportCommitHandler !== undefined) {
                return await activeImportCommitHandler(call)
            }

            return {
                ok: true,
                mode: 'sync',
                imported: 0,
                updated: 0,
                skipped: 0,
            }
        },

        async pollImportStatus(statusUrl: string): Promise<ImportStatusResponse> {
            importStatusCalls.push({ statusUrl })

            if (importStatusQueue.length > 0) {
                const queued = importStatusQueue.shift()
                if (queued instanceof Error) {
                    throw queued
                }
                if (queued !== undefined) {
                    return queued
                }
            }

            if (activeImportStatusHandler !== undefined) {
                return await activeImportStatusHandler(statusUrl)
            }

            return {
                import_id: 'mock-import',
                status: 'completed',
                processed_rows: 0,
                total_rows: 0,
                imported: 0,
                updated: 0,
                skipped: 0,
                error_report_url: null,
                error: null,
            }
        },

        async aiProposeAction(
            endpoint: string,
            payload: AiActionProposeRequestPayload,
            writeOptions?: Pick<WriteRequestOptions, 'signal'>,
        ): Promise<AiActionProposalResponse> {
            const call: MockAiProposeActionCall = {
                endpoint,
                payload,
                ...(writeOptions !== undefined ? { options: writeOptions } : {}),
            }
            aiProposeActionCalls.push(call)

            if (writeOptions?.signal?.aborted) {
                throw new DOMException('Aborted', 'AbortError')
            }

            if (aiProposeActionQueue.length > 0) {
                const queued = aiProposeActionQueue.shift()
                if (queued instanceof Error) {
                    throw queued
                }
                if (queued !== undefined) {
                    return await awaitWithAbort(Promise.resolve(queued), writeOptions?.signal)
                }
            }

            if (activeAiProposeActionHandler !== undefined) {
                return await awaitWithAbort(
                    Promise.resolve(activeAiProposeActionHandler(call)),
                    writeOptions?.signal,
                )
            }

            return {
                proposal_id: 'mock_ai_action_prop_1',
                action_key: 'mock_action',
                action_label: 'Mock Action',
                action_description: null,
                action_variant: 'default',
                scope: 'bulk',
                is_bulk_edit: false,
                fields: [],
                confirm: null,
                target_mode: 'query',
                selection_mode: 'matching',
                explanation: 'Mock AI action proposal.',
                confidence: 0.9,
                ambiguities: [],
                dropped_fields: [],
                input_values: {},
                checked_fields: [],
                input_errors: {},
                has_input_dependent_rules: false,
                requires_danger_ack: false,
                danger_confirm_phrase: null,
                requires_row_choice: false,
                can_execute: true,
                will_queue: false,
                eligible_count: 0,
                skipped_count: 0,
                skipped_reasons: [],
                impacts: [],
                warnings: [],
                blockers: [],
                affected_items: {
                    columns: [],
                    rows: [],
                    meta: {
                        page: payload.page ?? 1,
                        per_page: payload.per_page ?? 25,
                        total: 0,
                        last_page: 1,
                        search: '',
                        has_more: false,
                    },
                },
                ai_action_token: 'tb_ai_act_mock',
                impact_token: null,
                expires_at: '2026-12-09T02:00:00Z',
                state_hash: 'mock_state_hash',
            }
        },

        async aiActionItems(
            endpoint: string,
            payload: AiActionItemsRequestPayload,
            writeOptions?: Pick<WriteRequestOptions, 'signal'>,
        ): Promise<AiActionItemsResponse> {
            const call: MockAiActionItemsCall = {
                endpoint,
                payload,
                ...(writeOptions !== undefined ? { options: writeOptions } : {}),
            }
            aiActionItemsCalls.push(call)

            if (writeOptions?.signal?.aborted) {
                throw new DOMException('Aborted', 'AbortError')
            }

            if (aiActionItemsQueue.length > 0) {
                const queued = aiActionItemsQueue.shift()
                if (queued instanceof Error) {
                    throw queued
                }
                if (queued !== undefined) {
                    return await awaitWithAbort(Promise.resolve(queued), writeOptions?.signal)
                }
            }

            if (activeAiActionItemsHandler !== undefined) {
                return await awaitWithAbort(
                    Promise.resolve(activeAiActionItemsHandler(call)),
                    writeOptions?.signal,
                )
            }

            return {
                affected_items: {
                    columns: [],
                    rows: [],
                    meta: {
                        page: payload.page ?? 1,
                        per_page: payload.per_page ?? 25,
                        total: 0,
                        last_page: 1,
                        search: payload.search ?? '',
                        has_more: false,
                    },
                },
                ...(payload.refresh && payload.excluded_keys !== undefined
                    ? { excluded_keys: [] }
                    : {}),
                ...(payload.refresh && payload.selected_row_key
                    ? { selected_row_valid: false }
                    : {}),
            }
        },

        prefetchPage(state: TableQueryState): void {
            if (activeConnections.size > 0) {
                for (const conn of activeConnections) {
                    conn.prefetchPage(state)
                }
                return
            }
            const snapshotState = cloneQueryState(state)
            prefetchCalls.push({
                state: snapshotState,
                url: buildTableGetUrl(activeEndpoint, snapshotState),
            })
        },

        prefetchRowDetails(endpoint: string): void {
            if (activeConnections.size > 0) {
                for (const conn of activeConnections) {
                    conn.prefetchRowDetails(endpoint)
                }
                return
            }
            prefetchRowDetailsCalls.push(endpoint)
        },

        async refresh(refreshOptions?: {
            forceWriteConnection?: boolean | undefined
            include?: readonly IncludeSection[] | undefined
        }): Promise<void> {
            if (activeConnections.size > 0) {
                await Promise.all(
                    Array.from(activeConnections, (conn) => conn.refresh(refreshOptions)),
                )
                return
            }
            refreshCalls.push({
                forceWriteConnection: refreshOptions?.forceWriteConnection ?? false,
                ...(refreshOptions?.include !== undefined
                    ? { include: refreshOptions.include }
                    : {}),
            })
        },
    }
}

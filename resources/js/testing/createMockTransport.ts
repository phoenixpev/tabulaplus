import { computed, shallowRef, toValue, watch } from 'vue'
import { buildTableGetUrl, insertRowIntoPayload } from '../transports/types'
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
}

export interface MockPrefetchCall {
    state: TableQueryState
    url: string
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

export interface CreateMockTransportOptions<TRow extends TableRow = TableRow> {
    mode?: TransportMode | (string & {}) | undefined
    getHandler?: MockGetHandler<TRow> | undefined
    setHandler?: MockSetHandler | undefined
    actionHandler?: MockActionHandler | undefined
    actionModalHandler?: MockActionModalHandler | undefined
    actionStatusHandler?: MockActionStatusHandler | undefined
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
    resetCalls(): void
    setGetHandler(handler: MockGetHandler<TRow> | undefined): void
    setSetHandler(handler: MockSetHandler | undefined): void
    setActionHandler(handler: MockActionHandler | undefined): void
    setActionModalPropsHandler(handler: MockActionModalHandler | undefined): void
    setActionStatusHandler(handler: MockActionStatusHandler | undefined): void
    enqueueGetResponse(response: TableRefreshPayload<TRow['cells'], TRow> | Error): void
    enqueueSetResponse(response: unknown | Error): void
    enqueueActionResponse(response: ActionExecutionResponse | Error): void
    enqueueActionModalPropsResponse(
        response: Record<string, unknown> | TableInitialPayload | Error,
    ): void
    enqueueActionStatusResponse(response: BulkActionStatusResponse | Error): void
}

function cloneQueryState(state: TableQueryState): TableQueryState {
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
    }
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

    const getQueue: Array<TableRefreshPayload | Error> = []
    const setQueue: Array<unknown> = []
    const actionQueue: Array<ActionExecutionResponse | Error> = []
    const actionModalQueue: Array<Record<string, unknown> | TableInitialPayload | Error> = []
    const actionStatusQueue: Array<BulkActionStatusResponse | Error> = []

    let activeGetHandler: MockGetHandler | undefined = options.getHandler
    let activeSetHandler: MockSetHandler | undefined = options.setHandler
    let activeActionHandler: MockActionHandler | undefined = options.actionHandler
    let activeActionModalHandler: MockActionModalHandler | undefined = options.actionModalHandler
    let activeActionStatusHandler: MockActionStatusHandler | undefined = options.actionStatusHandler

    let activeRefresh:
        | ((refreshOptions?: { forceWriteConnection?: boolean | undefined }) => Promise<void>)
        | null = null
    let activePrefetch: ((state: TableQueryState) => void) | null = null
    let activeEndpoint = '/tabula/mock/data'

    return {
        mode: options.mode ?? 'fetch',
        getCalls,
        setCalls,
        actionCalls,
        actionModalCalls,
        actionStatusCalls,
        refreshCalls,
        prefetchCalls,

        resetCalls(): void {
            getCalls.length = 0
            setCalls.length = 0
            actionCalls.length = 0
            actionModalCalls.length = 0
            actionStatusCalls.length = 0
            refreshCalls.length = 0
            prefetchCalls.length = 0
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

        connect<TBoundRow extends TableRow = TRow>(
            context: TransportContext<TBoundRow>,
        ): TransportConnection<TBoundRow> {
            const initialPayload = toValue(context.initial)
            const currentPayload = shallowRef<TableInitialPayload<TBoundRow['cells'], TBoundRow>>(
                initialPayload,
            )
            const isFetching = shallowRef(false)
            const error = shallowRef<Error | null>(null)
            const lastLoadedStateKey = shallowRef(JSON.stringify(context.queryState.value))
            let disposed = false
            let requestCounter = 0

            activeEndpoint = context.endpoints.value.get

            watch(
                () => toValue(context.initial),
                (nextInitial) => {
                    currentPayload.value = nextInitial
                    context.schemaHash.value = nextInitial.schema_hash
                    lastLoadedStateKey.value = JSON.stringify(nextInitial.state)
                    error.value = null
                    isFetching.value = false
                    activeEndpoint = nextInitial.endpoints.get
                },
            )

            async function executeGet(
                state: TableQueryState,
                forceWriteConnection = false,
            ): Promise<void> {
                const seq = ++requestCounter
                const snapshotState = cloneQueryState(state)
                const include = context.include ? toValue(context.include) : undefined
                const url = buildTableGetUrl(context.endpoints.value.get, snapshotState, include)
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
                    lastLoadedStateKey.value = JSON.stringify(snapshotState)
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
                () => JSON.stringify(context.queryState.value),
                (nextKey) => {
                    if (disposed || nextKey === lastLoadedStateKey.value) {
                        return
                    }
                    void executeGet(context.queryState.value)
                },
            )

            async function refresh(refreshOptions?: {
                forceWriteConnection?: boolean | undefined
            }): Promise<void> {
                const forceWriteConnection = refreshOptions?.forceWriteConnection ?? false
                refreshCalls.push({ forceWriteConnection })
                await executeGet(context.queryState.value, forceWriteConnection)
            }

            function prefetchPage(state: TableQueryState): void {
                const snapshotState = cloneQueryState(state)
                const include = context.include ? toValue(context.include) : undefined
                const url = buildTableGetUrl(context.endpoints.value.get, snapshotState, include)
                prefetchCalls.push({ state: snapshotState, url })
            }

            activeRefresh = refresh
            activePrefetch = prefetchPage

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
                prefetchPage,
                dispose() {
                    disposed = true
                    if (activeRefresh === refresh) {
                        activeRefresh = null
                    }
                    if (activePrefetch === prefetchPage) {
                        activePrefetch = null
                    }
                },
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
            _endpoint: string,
            _payload: ExportRequestPayload,
            _writeOptions?: WriteRequestOptions,
        ): Promise<ExportInitResponse> {
            return {
                mode: 'sync',
                filename: 'export.csv',
                download_url: '/export.csv',
            }
        },

        async pollExportStatus(_statusUrl: string): Promise<ExportStatusResponse> {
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
            if (options.filterOptionsHandler) {
                return await options.filterOptionsHandler(endpoint, params)
            }
            return { options: [], has_more: false }
        },

        async fetchRowDetails(_endpoint: string, _signal?: AbortSignal): Promise<RowDetailPayload> {
            return {
                row_key: '1',
                sections: [],
                actions: [],
            }
        },

        async importPreview(
            _endpoint: string,
            _formData: FormData,
            _writeOptions?: WriteRequestOptions,
        ): Promise<ImportPreviewResponse> {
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
            _endpoint: string,
            _payload: ImportCommitPayload,
            _writeOptions?: WriteRequestOptions,
        ): Promise<ImportCommitResponse> {
            return {
                ok: true,
                mode: 'sync',
                imported: 0,
                updated: 0,
                skipped: 0,
            }
        },

        async pollImportStatus(_statusUrl: string): Promise<ImportStatusResponse> {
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

        prefetchPage(state: TableQueryState): void {
            if (activePrefetch) {
                activePrefetch(state)
                return
            }
            const snapshotState = cloneQueryState(state)
            prefetchCalls.push({
                state: snapshotState,
                url: buildTableGetUrl(activeEndpoint, snapshotState),
            })
        },

        prefetchRowDetails(_endpoint: string): void {},

        async refresh(refreshOptions?: {
            forceWriteConnection?: boolean | undefined
        }): Promise<void> {
            if (activeRefresh) {
                await activeRefresh(refreshOptions)
                return
            }
            refreshCalls.push({
                forceWriteConnection: refreshOptions?.forceWriteConnection ?? false,
            })
        },
    }
}

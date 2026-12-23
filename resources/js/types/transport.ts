import type { ComputedRef, MaybeRefOrGetter, Ref } from 'vue'
import type { TransportMode } from './schema'
import type { TableSchema } from './schema'
import type { TableQueryState } from './state'
import type {
    ActionExecutionPayload,
    ActionExecutionResponse,
    AttachmentDeleteResponse,
    AttachmentListResponse,
    AttachmentUploadResponse,
    BulkActionDryRunPayload,
    BulkActionDryRunResponse,
    AiActionItemsRequestPayload,
    AiActionItemsResponse,
    AiActionProposalResponse,
    AiActionProposeRequestPayload,
    BulkActionStatusResponse,
    ExportInitResponse,
    ExportRequestPayload,
    ExportStatusResponse,
    FilterOptionsResponse,
    ImportCommitPayload,
    ImportCommitResponse,
    ImportPreviewResponse,
    ImportRepreviewPayload,
    ImportStatusResponse,
    IncludeSection,
    MergeRecordsPreviewPayload,
    MergeRecordsPreviewResponse,
    PaginationMeta,
    PivotPayload,
    RowDetailPayload,
    SetOperationPayload,
    TableChartSeries,
    TableDebugTelemetry,
    TableDynamicPayload,
    TableEndpoints,
    TableGroupItem,
    TableInitialPayload,
    TableRefreshPayload,
    TableRow,
    TableSummaries,
} from './wire'

export type TableHttpMethod = 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE'

export interface TableHttpRequest {
    url: string
    method: TableHttpMethod
    headers?: Record<string, string> | undefined
    body?: unknown
    signal?: AbortSignal | undefined
    /** Attaches `Idempotency-Key` UUID on POST set/action/import/export. */
    idempotencyKey?: string | undefined
    /** Optional Laravel Precognition live-validation headers (`Precognition: true` -> 204/422). */
    precognition?: { validateOnly?: string[] | undefined } | undefined
    /** Attaches `X-Tabula-Fresh: 1` to route read refreshes to primary write DB connection. */
    forceWriteConnection?: boolean | undefined
    /** Response parsing mode (defaults to `'json'`). */
    responseType?: 'json' | 'blob' | 'auto' | undefined
}

export interface TableHttpResponse<TResponse = unknown> {
    status: number
    headers: Headers | Record<string, string>
    data: TResponse
}

export interface TableHttpClient {
    request<TResponse = unknown>(input: TableHttpRequest): Promise<TableHttpResponse<TResponse>>
}

export interface DefaultHttpClientOptions {
    /** When set, attaches `X-Tabula-Portal-Csrf` and omits host `X-XSRF-TOKEN`. */
    portalCsrfToken?: string | (() => string | null) | undefined
}

export interface KeydownDelegateOptions {
    priority?: number | undefined
    /** When true, handler still runs even if capabilities.keyboard_navigation is false */
    allowWithoutKeyboardNav?: boolean | undefined
}

export interface WriteRequestOptions {
    idempotencyKey?: string | undefined
    precognition?: { validateOnly?: string[] | undefined } | undefined
    signal?: AbortSignal | undefined
}

export interface AttachmentUploadOptions extends WriteRequestOptions {
    onProgress?: ((percent: number) => void) | undefined
}

export interface TanStackQueryTransportOptions {
    httpClient?: TableHttpClient | undefined
    staleTime?: number | undefined
}

export interface FetchTransportOptions {
    httpClient?: TableHttpClient | undefined
}

export interface InertiaTransportOptions {
    httpClient?: TableHttpClient | undefined
    urlHistoryMode?: 'push' | 'replace' | undefined
}

export interface TransportContext<TRow extends TableRow = TableRow> {
    initial: MaybeRefOrGetter<TableInitialPayload<TRow['cells'], TRow>>
    queryState: Readonly<Ref<TableQueryState>>
    schema: ComputedRef<TableSchema>
    endpoints: ComputedRef<TableEndpoints>
    schemaHash: Ref<string>
    httpClient: TableHttpClient
    staleTime?: number | undefined
    urlHistoryMode?: ComputedRef<'push' | 'replace'> | 'push' | 'replace' | undefined
    include?: MaybeRefOrGetter<readonly IncludeSection[] | undefined> | undefined
    onPayload?: ((payload: TableRefreshPayload<TRow['cells'], TRow>) => void) | undefined
}

export interface TransportConnection<TRow extends TableRow = TableRow> {
    rows: ComputedRef<readonly TRow[]>
    dynamic: ComputedRef<TableDynamicPayload>
    meta: ComputedRef<PaginationMeta>
    summaries: ComputedRef<TableSummaries>
    groups: ComputedRef<readonly TableGroupItem[]>
    charts: ComputedRef<Record<string, TableChartSeries>>
    pivot: ComputedRef<PivotPayload | null>
    debug: ComputedRef<TableDebugTelemetry | null>
    serverState: ComputedRef<TableQueryState>
    isFetching: ComputedRef<boolean>
    isPlaceholderData: ComputedRef<boolean>
    isError: ComputedRef<boolean>
    error: ComputedRef<Error | null>
    patchRow: (rowKey: string, nextRow: TRow) => void
    patchRows?: ((rows: readonly TRow[]) => void) | undefined
    insertRow?: ((row: TRow, position?: 'top' | 'bottom') => void) | undefined
    refresh: (options?: {
        forceWriteConnection?: boolean | undefined
        include?: readonly IncludeSection[] | undefined
    }) => Promise<void>
    fetchRange?:
        | ((
              range: { offset: number; limit: number },
              options?: {
                  signal?: AbortSignal | undefined
                  include?: readonly IncludeSection[] | undefined
              },
          ) => Promise<TableRefreshPayload<TRow['cells'], TRow>>)
        | undefined
    prefetchPage?: ((state: TableQueryState) => void) | undefined
    fetchRowDetails?:
        | ((
              endpoint: string,
              signal?: AbortSignal,
              options?: { force?: boolean | undefined },
          ) => Promise<RowDetailPayload>)
        | undefined
    prefetchRowDetails?: ((endpoint: string) => void) | undefined
    dispose?: (() => void) | undefined
}

export interface TableTransport<TRow extends TableRow = TableRow> {
    readonly mode: TransportMode | (string & {})

    connect<TBoundRow extends TableRow = TRow>(
        context: TransportContext<TBoundRow>,
    ): TransportConnection<TBoundRow>

    mutateSet<TResponse = unknown>(
        endpoint: string,
        payload: SetOperationPayload,
        options?: WriteRequestOptions,
    ): Promise<TResponse>

    executeAction(
        endpoint: string,
        payload: ActionExecutionPayload,
        options?: WriteRequestOptions,
    ): Promise<ActionExecutionResponse>

    previewAction?(
        endpoint: string,
        payload: BulkActionDryRunPayload,
        options?: Pick<WriteRequestOptions, 'precognition' | 'signal'>,
    ): Promise<BulkActionDryRunResponse>
    previewAction?(
        endpoint: string,
        payload: MergeRecordsPreviewPayload,
        options?: Pick<WriteRequestOptions, 'precognition' | 'signal'>,
    ): Promise<MergeRecordsPreviewResponse>

    fetchActionModalProps<TProps = Record<string, unknown>>(endpoint: string): Promise<TProps>

    pollActionStatus(statusUrl: string): Promise<BulkActionStatusResponse>

    requestExport(
        endpoint: string,
        payload: ExportRequestPayload,
        options?: WriteRequestOptions,
    ): Promise<ExportInitResponse>

    pollExportStatus(statusUrl: string): Promise<ExportStatusResponse>

    fetchFilterOptions(
        endpoint: string,
        params: { q?: string | undefined; page?: number | undefined; depends?: Record<string, unknown> | undefined },
        signal?: AbortSignal,
    ): Promise<FilterOptionsResponse>

    fetchRowDetails(endpoint: string, signal?: AbortSignal): Promise<RowDetailPayload>

    importPreview(
        endpoint: string,
        payload: FormData | ImportRepreviewPayload,
        options?: WriteRequestOptions,
    ): Promise<ImportPreviewResponse>

    importCommit(
        endpoint: string,
        payload: ImportCommitPayload,
        options?: WriteRequestOptions,
    ): Promise<ImportCommitResponse>

    pollImportStatus(statusUrl: string): Promise<ImportStatusResponse>

    prefetchPage?(state: TableQueryState): void

    prefetchRowDetails?(endpoint: string): void

    aiProposeAction?(
        endpoint: string,
        payload: AiActionProposeRequestPayload,
        options?: Pick<WriteRequestOptions, 'signal'>,
    ): Promise<AiActionProposalResponse>

    aiActionItems?(
        endpoint: string,
        payload: AiActionItemsRequestPayload,
        options?: Pick<WriteRequestOptions, 'signal'>,
    ): Promise<AiActionItemsResponse>

    listAttachments?(
        endpoint: string,
        signal?: AbortSignal,
    ): Promise<AttachmentListResponse>

    uploadAttachment?(
        endpoint: string,
        formData: FormData,
        options?: AttachmentUploadOptions,
    ): Promise<AttachmentUploadResponse>

    deleteAttachment?(
        endpoint: string,
        options?: WriteRequestOptions,
    ): Promise<AttachmentDeleteResponse>

    refresh(options?: {
        forceWriteConnection?: boolean | undefined
        include?: readonly IncludeSection[] | undefined
    }): Promise<void>
}

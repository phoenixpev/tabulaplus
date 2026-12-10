import { computed, onScopeDispose, shallowRef, toValue, watch } from 'vue'
import {
    buildTableGetUrl,
    createPayloadBindings,
    insertRowIntoPayload,
    patchRowsInPayload,
    serializeQueryStateKey,
} from '../transports/types'
import { cloneQueryState } from '../utils/queryState'
import type {
    ScheduledReportRecordSchema,
    TableAlertRecordSchema,
} from '../types/automations'
import type { TransportMode } from '../types/schema'
import type { TableQueryState } from '../types/state'
import type {
    AttachmentUploadOptions,
    TableTransport,
    TransportConnection,
    TransportContext,
    WriteRequestOptions,
} from '../types/transport'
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
    ComponentInteractionResponse,
    DeleteFormulaColumnResponse,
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
    RowDetailPayload,
    SaveFormulaColumnResponse,
    SetOperationPayload,
    TableInitialPayload,
    TableRefreshPayload,
    TableRow,
    ValidateFormulaResponse,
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

export interface MockActionPreviewCall {
    endpoint: string
    payload: BulkActionDryRunPayload
    options?: Pick<WriteRequestOptions, 'precognition' | 'signal'> | undefined
}

export interface MockMergePreviewCall {
    endpoint: string
    payload: MergeRecordsPreviewPayload
    options?: Pick<WriteRequestOptions, 'precognition' | 'signal'> | undefined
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
    formData?: FormData | undefined
    payload?: ImportRepreviewPayload | undefined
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

export interface MockAttachmentsListCall {
    endpoint: string
    signal?: AbortSignal | undefined
}

export interface MockAttachmentUploadCall {
    endpoint: string
    formData: FormData
    options?: AttachmentUploadOptions | undefined
}

export interface MockAttachmentDeleteCall {
    endpoint: string
    options?: WriteRequestOptions | undefined
}

export type MockGetHandler<TRow extends TableRow = TableRow> = (
    call: MockGetCall,
) => TableRefreshPayload<TRow['cells'], TRow> | Promise<TableRefreshPayload<TRow['cells'], TRow>>

export type MockSetHandler = (call: MockSetCall) => unknown | Promise<unknown>

export type MockActionHandler = (
    call: MockActionCall,
) => ActionExecutionResponse | Promise<ActionExecutionResponse>

export type MockActionPreviewHandler = (
    call: MockActionPreviewCall,
) => BulkActionDryRunResponse | Promise<BulkActionDryRunResponse>

export type MockMergePreviewHandler = (
    call: MockMergePreviewCall,
) => MergeRecordsPreviewResponse | Promise<MergeRecordsPreviewResponse>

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

export type MockAttachmentsListHandler = (
    call: MockAttachmentsListCall,
) => AttachmentListResponse | Promise<AttachmentListResponse>

export type MockAttachmentUploadHandler = (
    call: MockAttachmentUploadCall,
) => AttachmentUploadResponse | Promise<AttachmentUploadResponse>

export type MockAttachmentDeleteHandler = (
    call: MockAttachmentDeleteCall,
) => AttachmentDeleteResponse | Promise<AttachmentDeleteResponse>

export interface CreateMockTransportOptions<TRow extends TableRow = TableRow> {
    mode?: TransportMode | (string & {}) | undefined
    getHandler?: MockGetHandler<TRow> | undefined
    setHandler?: MockSetHandler | undefined
    actionHandler?: MockActionHandler | undefined
    actionPreviewHandler?: MockActionPreviewHandler | undefined
    mergePreviewHandler?: MockMergePreviewHandler | undefined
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
    attachmentsListHandler?: MockAttachmentsListHandler | undefined
    attachmentUploadHandler?: MockAttachmentUploadHandler | undefined
    attachmentDeleteHandler?: MockAttachmentDeleteHandler | undefined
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
    readonly actionPreviewCalls: readonly MockActionPreviewCall[]
    readonly mergePreviewCalls: readonly MockMergePreviewCall[]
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
    readonly attachmentsListCalls: readonly MockAttachmentsListCall[]
    readonly attachmentUploadCalls: readonly MockAttachmentUploadCall[]
    readonly attachmentDeleteCalls: readonly MockAttachmentDeleteCall[]
    readonly prefetchRowDetailsCalls: readonly string[]
    resetCalls(): void
    setGetHandler(handler: MockGetHandler<TRow> | undefined): void
    setSetHandler(handler: MockSetHandler | undefined): void
    setActionHandler(handler: MockActionHandler | undefined): void
    setActionPreviewHandler(handler: MockActionPreviewHandler | undefined): void
    setMergePreviewHandler(handler: MockMergePreviewHandler | undefined): void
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
    setAttachmentsListHandler(handler: MockAttachmentsListHandler | undefined): void
    setAttachmentUploadHandler(handler: MockAttachmentUploadHandler | undefined): void
    setAttachmentDeleteHandler(handler: MockAttachmentDeleteHandler | undefined): void
    enqueueGetResponse(response: TableRefreshPayload<TRow['cells'], TRow> | Error): void
    enqueueSetResponse(response: unknown | Error): void
    enqueueActionResponse(response: ActionExecutionResponse | Error): void
    enqueueActionPreviewResponse(response: BulkActionDryRunResponse | Error): void
    enqueueMergePreviewResponse(response: MergeRecordsPreviewResponse | Error): void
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
    enqueueAttachmentsListResponse(response: AttachmentListResponse | Error): void
    enqueueAttachmentUploadResponse(response: AttachmentUploadResponse | Error): void
    enqueueAttachmentDeleteResponse(response: AttachmentDeleteResponse | Error): void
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

function createMockPreviewAction(
    actionPreviewCalls: MockActionPreviewCall[],
    mergePreviewCalls: MockMergePreviewCall[],
    actionPreviewQueue: Array<BulkActionDryRunResponse | Error>,
    mergePreviewQueue: Array<MergeRecordsPreviewResponse | Error>,
    getActionPreviewHandler: () => MockActionPreviewHandler | undefined,
    getMergePreviewHandler: () => MockMergePreviewHandler | undefined,
): NonNullable<TableTransport['previewAction']> {
    function previewAction(
        endpoint: string,
        payload: BulkActionDryRunPayload,
        writeOptions?: Pick<WriteRequestOptions, 'precognition' | 'signal'>,
    ): Promise<BulkActionDryRunResponse>
    function previewAction(
        endpoint: string,
        payload: MergeRecordsPreviewPayload,
        writeOptions?: Pick<WriteRequestOptions, 'precognition' | 'signal'>,
    ): Promise<MergeRecordsPreviewResponse>
    async function previewAction(
        endpoint: string,
        payload: BulkActionDryRunPayload | MergeRecordsPreviewPayload,
        writeOptions?: Pick<WriteRequestOptions, 'precognition' | 'signal'>,
    ): Promise<BulkActionDryRunResponse | MergeRecordsPreviewResponse> {
        if (!('select_all_matching' in payload)) {
            const call: MockMergePreviewCall = {
                endpoint,
                payload,
                ...(writeOptions !== undefined ? { options: writeOptions } : {}),
            }
            mergePreviewCalls.push(call)

            if (writeOptions?.signal?.aborted) {
                throw new DOMException('Aborted', 'AbortError')
            }

            if (mergePreviewQueue.length > 0) {
                const queued = mergePreviewQueue.shift()
                if (queued instanceof Error) {
                    throw queued
                }
                if (queued === undefined) {
                    throw new Error('Unexpected empty mock merge preview response.')
                }
                return await awaitWithAbort(Promise.resolve(queued), writeOptions?.signal)
            }

            const mergeHandler = getMergePreviewHandler()
            if (mergeHandler !== undefined) {
                return await awaitWithAbort(
                    Promise.resolve(mergeHandler(call)),
                    writeOptions?.signal,
                )
            }

            const masterKey = payload.master_key ?? payload.keys[0] ?? ''
            const duplicateKeys = payload.keys.filter((key) => key !== masterKey)
            return await awaitWithAbort(
                Promise.resolve({
                    ok: true,
                    kind: 'record_merge',
                    action: payload.action,
                    merge_token: `tb_mrg_mock_token_${mergePreviewCalls.length}`,
                    expires_at: '2026-12-09T20:00:00+00:00',
                    recommended_master_key: payload.keys[0] ?? '',
                    master_key: masterKey,
                    duplicate_keys: duplicateKeys,
                    records: payload.keys.map((key, idx) => ({
                        _key: key,
                        _version: payload.row_versions?.[key] ?? null,
                        display_label: key,
                        is_master: key === masterKey,
                        is_recommended_master: idx === 0,
                        lock_holder: null,
                    })),
                    fields: [],
                    relation_impacts: [],
                    disposition: {
                        mode: 'soft_delete',
                        summary: `${duplicateKeys.length} duplicate record(s) will be soft-deleted.`,
                    },
                    conflicts: [],
                    locks: [],
                    requires_approval: false,
                    approval_chain: null,
                    danger_confirm: null,
                    can_commit: payload.keys.length >= 2,
                }),
                writeOptions?.signal,
            )
        }

        const call: MockActionPreviewCall = {
            endpoint,
            payload,
            ...(writeOptions !== undefined ? { options: writeOptions } : {}),
        }
        actionPreviewCalls.push(call)

        if (writeOptions?.signal?.aborted) {
            throw new DOMException('Aborted', 'AbortError')
        }

        if (actionPreviewQueue.length > 0) {
            const queued = actionPreviewQueue.shift()
            if (queued instanceof Error) {
                throw queued
            }
            if (queued === undefined) {
                throw new Error('Unexpected empty mock action preview response.')
            }
            return queued
        }

        const actionHandler = getActionPreviewHandler()
        if (actionHandler !== undefined) {
            return await awaitWithAbort(
                Promise.resolve(actionHandler(call)),
                writeOptions?.signal,
            )
        }

        return await awaitWithAbort(
            Promise.resolve({
                ok: true,
                action: payload.action,
                eligible_count: payload.keys.length,
                skipped_count: 0,
                total_matched_count: payload.keys.length,
                evaluated_count: payload.keys.length,
                is_sampled: false,
                evaluation_mode: 'row_scan_exact',
                will_queue: false,
                can_execute: payload.keys.length > 0,
                skipped_reasons: [],
                impacts: [],
                sample_columns: [],
                sample_rows: [],
                warnings: [],
                blockers: [],
                impact_token: 'tb_dr_mock_token',
                expires_at: '2026-12-08T20:00:00+00:00',
                state_hash: 'mock-state-hash',
            }),
            writeOptions?.signal,
        )
    }

    return previewAction
}

export function createMockTransport<TRow extends TableRow = TableRow>(
    options: CreateMockTransportOptions<TRow> = {},
): MockTableTransport<TRow> {
    const getCalls: MockGetCall[] = []
    const setCalls: MockSetCall[] = []
    const actionCalls: MockActionCall[] = []
    const actionPreviewCalls: MockActionPreviewCall[] = []
    const mergePreviewCalls: MockMergePreviewCall[] = []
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
    const attachmentsListCalls: MockAttachmentsListCall[] = []
    const attachmentUploadCalls: MockAttachmentUploadCall[] = []
    const attachmentDeleteCalls: MockAttachmentDeleteCall[] = []
    const prefetchRowDetailsCalls: string[] = []
    const mockSchedules: ScheduledReportRecordSchema[] = []
    const mockAlerts: TableAlertRecordSchema[] = []

    const getQueue: Array<TableRefreshPayload | Error> = []
    const setQueue: Array<unknown> = []
    const actionQueue: Array<ActionExecutionResponse | Error> = []
    const actionPreviewQueue: Array<BulkActionDryRunResponse | Error> = []
    const mergePreviewQueue: Array<MergeRecordsPreviewResponse | Error> = []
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
    const attachmentsListQueue: Array<AttachmentListResponse | Error> = []
    const attachmentUploadQueue: Array<AttachmentUploadResponse | Error> = []
    const attachmentDeleteQueue: Array<AttachmentDeleteResponse | Error> = []

    let activeGetHandler: MockGetHandler | undefined = options.getHandler
    let activeSetHandler: MockSetHandler | undefined = options.setHandler
    let activeActionHandler: MockActionHandler | undefined = options.actionHandler
    let activeActionPreviewHandler: MockActionPreviewHandler | undefined =
        options.actionPreviewHandler
    let activeMergePreviewHandler: MockMergePreviewHandler | undefined =
        options.mergePreviewHandler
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
    let activeAttachmentsListHandler: MockAttachmentsListHandler | undefined =
        options.attachmentsListHandler
    let activeAttachmentUploadHandler: MockAttachmentUploadHandler | undefined =
        options.attachmentUploadHandler
    let activeAttachmentDeleteHandler: MockAttachmentDeleteHandler | undefined =
        options.attachmentDeleteHandler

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
        actionPreviewCalls,
        mergePreviewCalls,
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
        attachmentsListCalls,
        attachmentUploadCalls,
        attachmentDeleteCalls,
        prefetchRowDetailsCalls,

        resetCalls(): void {
            getCalls.length = 0
            setCalls.length = 0
            actionCalls.length = 0
            actionPreviewCalls.length = 0
            mergePreviewCalls.length = 0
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
            attachmentsListCalls.length = 0
            attachmentUploadCalls.length = 0
            attachmentDeleteCalls.length = 0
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

        setActionPreviewHandler(handler: MockActionPreviewHandler | undefined): void {
            activeActionPreviewHandler = handler
        },

        setMergePreviewHandler(handler: MockMergePreviewHandler | undefined): void {
            activeMergePreviewHandler = handler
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

        setAttachmentsListHandler(handler: MockAttachmentsListHandler | undefined): void {
            activeAttachmentsListHandler = handler
        },

        setAttachmentUploadHandler(handler: MockAttachmentUploadHandler | undefined): void {
            activeAttachmentUploadHandler = handler
        },

        setAttachmentDeleteHandler(handler: MockAttachmentDeleteHandler | undefined): void {
            activeAttachmentDeleteHandler = handler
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

        enqueueActionPreviewResponse(response: BulkActionDryRunResponse | Error): void {
            actionPreviewQueue.push(response)
        },

        enqueueMergePreviewResponse(response: MergeRecordsPreviewResponse | Error): void {
            mergePreviewQueue.push(response)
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

        enqueueAttachmentsListResponse(response: AttachmentListResponse | Error): void {
            attachmentsListQueue.push(response)
        },

        enqueueAttachmentUploadResponse(response: AttachmentUploadResponse | Error): void {
            attachmentUploadQueue.push(response)
        },

        enqueueAttachmentDeleteResponse(response: AttachmentDeleteResponse | Error): void {
            attachmentDeleteQueue.push(response)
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

            if (writeOptions?.signal?.aborted) {
                throw new DOMException('Aborted', 'AbortError')
            }

            if (setQueue.length > 0) {
                const queued = setQueue.shift()
                if (queued instanceof Error) {
                    throw queued
                }
                return (await awaitWithAbort(
                    Promise.resolve(queued),
                    writeOptions?.signal,
                )) as TResponse
            }

            if (activeSetHandler !== undefined) {
                return (await awaitWithAbort(
                    Promise.resolve(activeSetHandler(call)),
                    writeOptions?.signal,
                )) as TResponse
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

            if (payload.operation === 'list_schedules') {
                return {
                    ok: true,
                    schedules: [...mockSchedules],
                    quota: { used: mockSchedules.length, max: 5 },
                } as TResponse
            }

            if (payload.operation === 'create_schedule') {
                const nowIso = new Date().toISOString()
                const created: ScheduledReportRecordSchema = {
                    id: `sched_${setCalls.length}`,
                    name: payload.name,
                    saved_view_id: payload.saved_view_id ?? null,
                    saved_view_name: null,
                    state: payload.state,
                    format: payload.format,
                    columns: payload.columns ? [...payload.columns] : [],
                    cadence: payload.cadence,
                    timezone: payload.timezone,
                    channel: payload.channel,
                    recipients:
                        payload.recipients && payload.recipients.length > 0
                            ? [...payload.recipients]
                            : ['self'],
                    is_enabled: true,
                    status: 'active',
                    paused_reason: null,
                    last_run_at: null,
                    last_status: null,
                    last_error: null,
                    next_run_at: nowIso,
                    created_at: nowIso,
                    updated_at: nowIso,
                }
                mockSchedules.push(created)
                return { ok: true, schedule: created } as TResponse
            }

            if (payload.operation === 'update_schedule') {
                const nowIso = new Date().toISOString()
                const idx = mockSchedules.findIndex((item) => item.id === payload.schedule_id)
                const existing = idx >= 0 ? mockSchedules[idx] : undefined
                const nextSavedViewId =
                    payload.detached_from_view === true
                        ? null
                        : payload.saved_view_id !== undefined
                          ? payload.saved_view_id
                          : (existing?.saved_view_id ?? null)
                const updated: ScheduledReportRecordSchema = {
                    id: payload.schedule_id,
                    name: payload.name ?? existing?.name ?? `Schedule ${payload.schedule_id}`,
                    saved_view_id: nextSavedViewId,
                    saved_view_name: nextSavedViewId === null ? null : (existing?.saved_view_name ?? null),
                    state: payload.state ?? existing?.state ?? {},
                    format: payload.format ?? existing?.format ?? 'csv',
                    columns: payload.columns ? [...payload.columns] : (existing?.columns ?? []),
                    cadence: payload.cadence ?? existing?.cadence ?? { preset: 'daily', hour: 9, minute: 0 },
                    timezone: payload.timezone ?? existing?.timezone ?? 'UTC',
                    channel: payload.channel ?? existing?.channel ?? 'mail',
                    recipients: payload.recipients
                        ? [...payload.recipients]
                        : (existing?.recipients ?? ['self']),
                    is_enabled: existing?.is_enabled ?? true,
                    status: existing?.status ?? 'active',
                    paused_reason: existing?.paused_reason ?? null,
                    last_run_at: existing?.last_run_at ?? null,
                    last_status: existing?.last_status ?? null,
                    last_error: existing?.last_error ?? null,
                    next_run_at: existing?.next_run_at ?? nowIso,
                    created_at: existing?.created_at ?? nowIso,
                    updated_at: nowIso,
                }
                if (idx >= 0) {
                    mockSchedules[idx] = updated
                }
                return { ok: true, schedule: updated } as TResponse
            }

            if (payload.operation === 'delete_schedule') {
                const idx = mockSchedules.findIndex((item) => item.id === payload.schedule_id)
                if (idx >= 0) {
                    mockSchedules.splice(idx, 1)
                }
                return { ok: true, deleted_id: payload.schedule_id } as TResponse
            }

            if (payload.operation === 'toggle_schedule') {
                const nowIso = new Date().toISOString()
                const idx = mockSchedules.findIndex((item) => item.id === payload.schedule_id)
                const existing = idx >= 0 ? mockSchedules[idx] : undefined
                const toggled: ScheduledReportRecordSchema = {
                    id: payload.schedule_id,
                    name: existing?.name ?? `Schedule ${payload.schedule_id}`,
                    saved_view_id: existing?.saved_view_id ?? null,
                    saved_view_name: existing?.saved_view_name ?? null,
                    state: existing?.state ?? {},
                    format: existing?.format ?? 'csv',
                    columns: existing?.columns ?? [],
                    cadence: existing?.cadence ?? { preset: 'daily', hour: 9, minute: 0 },
                    timezone: existing?.timezone ?? 'UTC',
                    channel: existing?.channel ?? 'mail',
                    recipients: existing?.recipients ?? ['self'],
                    is_enabled: payload.is_enabled,
                    status: payload.is_enabled ? 'active' : 'paused_user',
                    paused_reason: null,
                    last_run_at: existing?.last_run_at ?? null,
                    last_status: existing?.last_status ?? null,
                    last_error: existing?.last_error ?? null,
                    next_run_at: payload.is_enabled ? (existing?.next_run_at ?? nowIso) : null,
                    created_at: existing?.created_at ?? nowIso,
                    updated_at: nowIso,
                }
                if (idx >= 0) {
                    mockSchedules[idx] = toggled
                }
                return { ok: true, schedule: toggled } as TResponse
            }

            if (payload.operation === 'run_schedule_now') {
                return {
                    ok: true,
                    export_id: `exp_${setCalls.length}`,
                    queued: true,
                } as TResponse
            }

            if (payload.operation === 'list_alerts') {
                return {
                    ok: true,
                    alerts: [...mockAlerts],
                    quota: { used: mockAlerts.length, max: 10 },
                } as TResponse
            }

            if (payload.operation === 'create_alert') {
                const nowIso = new Date().toISOString()
                const created: TableAlertRecordSchema = {
                    id: `alert_${setCalls.length}`,
                    name: payload.name,
                    saved_view_id: payload.saved_view_id ?? null,
                    saved_view_name: null,
                    state: payload.state,
                    condition: payload.condition,
                    cadence: payload.cadence,
                    timezone: payload.timezone,
                    channel: payload.channel,
                    recipients:
                        payload.recipients && payload.recipients.length > 0
                            ? [...payload.recipients]
                            : ['self'],
                    is_enabled: true,
                    status: 'active',
                    paused_reason: null,
                    is_in_alert_state: false,
                    last_value: null,
                    last_evaluated_at: null,
                    last_triggered_at: null,
                    next_run_at: nowIso,
                    recent_runs: [],
                    created_at: nowIso,
                    updated_at: nowIso,
                }
                mockAlerts.push(created)
                return { ok: true, alert: created } as TResponse
            }

            if (payload.operation === 'update_alert') {
                const nowIso = new Date().toISOString()
                const idx = mockAlerts.findIndex((item) => item.id === payload.alert_id)
                const existing = idx >= 0 ? mockAlerts[idx] : undefined
                const nextSavedViewId =
                    payload.detached_from_view === true
                        ? null
                        : payload.saved_view_id !== undefined
                          ? payload.saved_view_id
                          : (existing?.saved_view_id ?? null)
                const updated: TableAlertRecordSchema = {
                    id: payload.alert_id,
                    name: payload.name ?? existing?.name ?? `Alert ${payload.alert_id}`,
                    saved_view_id: nextSavedViewId,
                    saved_view_name: nextSavedViewId === null ? null : (existing?.saved_view_name ?? null),
                    state: payload.state ?? existing?.state ?? {},
                    condition: payload.condition ??
                        existing?.condition ?? {
                            metric: 'row_count',
                            operator: 'gt',
                            threshold: 10,
                            only_on_state_change: true,
                            cooldown_minutes: 60,
                        },
                    cadence: payload.cadence ?? existing?.cadence ?? { preset: 'hourly', hour: null, minute: 0 },
                    timezone: payload.timezone ?? existing?.timezone ?? 'UTC',
                    channel: payload.channel ?? existing?.channel ?? 'mail',
                    recipients: payload.recipients
                        ? [...payload.recipients]
                        : (existing?.recipients ?? ['self']),
                    is_enabled: existing?.is_enabled ?? true,
                    status: existing?.status ?? 'active',
                    paused_reason: existing?.paused_reason ?? null,
                    is_in_alert_state: existing?.is_in_alert_state ?? false,
                    last_value: existing?.last_value ?? null,
                    last_evaluated_at: existing?.last_evaluated_at ?? null,
                    last_triggered_at: existing?.last_triggered_at ?? null,
                    next_run_at: existing?.next_run_at ?? nowIso,
                    recent_runs: existing?.recent_runs ?? [],
                    created_at: existing?.created_at ?? nowIso,
                    updated_at: nowIso,
                }
                if (idx >= 0) {
                    mockAlerts[idx] = updated
                }
                return { ok: true, alert: updated } as TResponse
            }

            if (payload.operation === 'delete_alert') {
                const idx = mockAlerts.findIndex((item) => item.id === payload.alert_id)
                if (idx >= 0) {
                    mockAlerts.splice(idx, 1)
                }
                return { ok: true, deleted_id: payload.alert_id } as TResponse
            }

            if (payload.operation === 'toggle_alert') {
                const nowIso = new Date().toISOString()
                const idx = mockAlerts.findIndex((item) => item.id === payload.alert_id)
                const existing = idx >= 0 ? mockAlerts[idx] : undefined
                const toggled: TableAlertRecordSchema = {
                    id: payload.alert_id,
                    name: existing?.name ?? `Alert ${payload.alert_id}`,
                    saved_view_id: existing?.saved_view_id ?? null,
                    saved_view_name: existing?.saved_view_name ?? null,
                    state: existing?.state ?? {},
                    condition: existing?.condition ?? {
                        metric: 'row_count',
                        operator: 'gt',
                        threshold: 10,
                        only_on_state_change: true,
                        cooldown_minutes: 60,
                    },
                    cadence: existing?.cadence ?? { preset: 'hourly', hour: null, minute: 0 },
                    timezone: existing?.timezone ?? 'UTC',
                    channel: existing?.channel ?? 'mail',
                    recipients: existing?.recipients ?? ['self'],
                    is_enabled: payload.is_enabled,
                    status: payload.is_enabled ? 'active' : 'paused_user',
                    paused_reason: null,
                    is_in_alert_state: existing?.is_in_alert_state ?? false,
                    last_value: existing?.last_value ?? null,
                    last_evaluated_at: existing?.last_evaluated_at ?? null,
                    last_triggered_at: existing?.last_triggered_at ?? null,
                    next_run_at: payload.is_enabled ? (existing?.next_run_at ?? nowIso) : null,
                    recent_runs: existing?.recent_runs ?? [],
                    created_at: existing?.created_at ?? nowIso,
                    updated_at: nowIso,
                }
                if (idx >= 0) {
                    mockAlerts[idx] = toggled
                }
                return { ok: true, alert: toggled } as TResponse
            }

            if (payload.operation === 'test_alert') {
                return {
                    ok: true,
                    metric: payload.condition.metric,
                    current_value: 0,
                    formatted_value: '0',
                    would_trigger: false,
                    requires_baseline: false,
                } as TResponse
            }

            if (payload.operation === 'validate_formula') {
                const formatted =
                    payload.format === 'money'
                        ? `${payload.currency ?? 'USD'} 42.50`
                        : payload.format === 'boolean'
                          ? 'Yes'
                          : payload.format === 'date'
                            ? '2026-01-01'
                            : `42.5${payload.suffix ?? ''}`
                const response: ValidateFormulaResponse = {
                    ok: true,
                    valid: true,
                    referenced_columns: [],
                    sql_compilable: true,
                    sql_non_compilable_reason: null,
                    preview_value: 42.5,
                    preview_formatted: formatted,
                    diagnostic: null,
                }
                return response as TResponse
            }

            if (payload.operation === 'save_formula_column') {
                if (writeOptions?.precognition !== undefined) {
                    return undefined as TResponse
                }
                const key = payload.key ?? `formula_${setCalls.length}`
                const response: SaveFormulaColumnResponse = {
                    ok: true,
                    formula: {
                        id: `mock_formula_${setCalls.length}`,
                        key,
                        label: payload.label,
                        expression: payload.expression,
                        format: payload.format,
                        ...(payload.decimals !== undefined ? { decimals: payload.decimals } : {}),
                        currency: payload.currency ?? null,
                        suffix: payload.suffix ?? null,
                        sql_sortable: payload.sql_sortable ?? false,
                        can_edit: true,
                        can_delete: true,
                    },
                    schema_hash: `mock-schema-hash-formula-${setCalls.length}`,
                }
                return response as TResponse
            }

            if (payload.operation === 'update_formula_column') {
                if (writeOptions?.precognition !== undefined) {
                    return undefined as TResponse
                }
                const response: SaveFormulaColumnResponse = {
                    ok: true,
                    formula: {
                        id: payload.formula_id,
                        key: `formula_${payload.formula_id}`,
                        label: payload.label,
                        expression: payload.expression,
                        format: payload.format,
                        ...(payload.decimals !== undefined ? { decimals: payload.decimals } : {}),
                        currency: payload.currency ?? null,
                        suffix: payload.suffix ?? null,
                        sql_sortable: payload.sql_sortable ?? false,
                        can_edit: true,
                        can_delete: true,
                    },
                    schema_hash: `mock-schema-hash-formula-${setCalls.length}`,
                }
                return response as TResponse
            }

            if (payload.operation === 'delete_formula_column') {
                const response: DeleteFormulaColumnResponse = {
                    ok: true,
                    deleted_id: payload.formula_id,
                    schema_hash: `mock-schema-hash-formula-${setCalls.length}`,
                }
                return response as TResponse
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

        previewAction: createMockPreviewAction(
            actionPreviewCalls,
            mergePreviewCalls,
            actionPreviewQueue,
            mergePreviewQueue,
            () => activeActionPreviewHandler,
            () => activeMergePreviewHandler,
        ),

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
            payload: FormData | ImportRepreviewPayload,
            writeOptions?: WriteRequestOptions,
        ): Promise<ImportPreviewResponse> {
            const call: MockImportPreviewCall = {
                endpoint,
                ...(payload instanceof FormData ? { formData: payload } : { payload }),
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

        async listAttachments(
            endpoint: string,
            signal?: AbortSignal,
        ): Promise<AttachmentListResponse> {
            const call: MockAttachmentsListCall = {
                endpoint,
                ...(signal !== undefined ? { signal } : {}),
            }
            attachmentsListCalls.push(call)

            if (signal?.aborted) {
                throw new DOMException('Aborted', 'AbortError')
            }

            if (attachmentsListQueue.length > 0) {
                const queued = attachmentsListQueue.shift()
                if (queued instanceof Error) {
                    throw queued
                }
                if (queued !== undefined) {
                    return await awaitWithAbort(Promise.resolve(queued), signal)
                }
            }

            if (activeAttachmentsListHandler !== undefined) {
                return await awaitWithAbort(
                    Promise.resolve(activeAttachmentsListHandler(call)),
                    signal,
                )
            }

            return {
                row_key: '1',
                column: 'attachments',
                can_upload: true,
                can_delete: true,
                items: [],
            }
        },

        async uploadAttachment(
            endpoint: string,
            formData: FormData,
            writeOptions?: AttachmentUploadOptions,
        ): Promise<AttachmentUploadResponse> {
            const call: MockAttachmentUploadCall = {
                endpoint,
                formData,
                ...(writeOptions !== undefined ? { options: writeOptions } : {}),
            }
            attachmentUploadCalls.push(call)

            if (writeOptions?.signal?.aborted) {
                throw new DOMException('Aborted', 'AbortError')
            }

            writeOptions?.onProgress?.(0)

            let result: AttachmentUploadResponse
            if (attachmentUploadQueue.length > 0) {
                const queued = attachmentUploadQueue.shift()
                if (queued instanceof Error) {
                    throw queued
                }
                if (queued === undefined) {
                    throw new Error('Unexpected empty mock attachment upload response.')
                }
                result = await awaitWithAbort(Promise.resolve(queued), writeOptions?.signal)
            } else if (activeAttachmentUploadHandler !== undefined) {
                result = await awaitWithAbort(
                    Promise.resolve(activeAttachmentUploadHandler(call)),
                    writeOptions?.signal,
                )
            } else {
                result = {
                    ok: true,
                    row_key: '1',
                    column: 'attachments',
                    uploaded: [],
                    cell_value: {
                        count: 0,
                        can_upload: true,
                        can_delete: true,
                        items: [],
                    },
                }
            }

            writeOptions?.onProgress?.(100)
            return result
        },

        async deleteAttachment(
            endpoint: string,
            writeOptions?: WriteRequestOptions,
        ): Promise<AttachmentDeleteResponse> {
            const call: MockAttachmentDeleteCall = {
                endpoint,
                ...(writeOptions !== undefined ? { options: writeOptions } : {}),
            }
            attachmentDeleteCalls.push(call)

            if (writeOptions?.signal?.aborted) {
                throw new DOMException('Aborted', 'AbortError')
            }

            if (attachmentDeleteQueue.length > 0) {
                const queued = attachmentDeleteQueue.shift()
                if (queued instanceof Error) {
                    throw queued
                }
                if (queued === undefined) {
                    throw new Error('Unexpected empty mock attachment delete response.')
                }
                return await awaitWithAbort(Promise.resolve(queued), writeOptions?.signal)
            }

            if (activeAttachmentDeleteHandler !== undefined) {
                return await awaitWithAbort(
                    Promise.resolve(activeAttachmentDeleteHandler(call)),
                    writeOptions?.signal,
                )
            }

            return {
                ok: true,
                deleted_id: 'att_1',
                row_key: '1',
                column: 'attachments',
                cell_value: {
                    count: 0,
                    can_upload: true,
                    can_delete: true,
                    items: [],
                },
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

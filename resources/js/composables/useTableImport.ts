import { shallowRef, type ComputedRef, type Ref } from 'vue'
import {
    TableHttpError,
    generateIdempotencyKey,
    triggerBlobDownload,
    triggerUrlDownload,
} from '../transports/types'
import { sanitizeSafeUrl } from '../utils/url'
import { useStatusPoller } from './useStatusPoller'
import type { TableImportState } from '../types/components'
import type { TableSchema } from '../types/schema'
import type { TableHttpClient, TableTransport } from '../types/transport'
import type {
    ActionDownloadResponse,
    ImportCommitPayload,
    ImportPreviewResponse,
    TableEndpoints,
} from '../types/wire'

export interface UseTableImportOptions {
    schema: ComputedRef<TableSchema>
    endpoints: ComputedRef<TableEndpoints>
    transport: TableTransport
    httpClient: TableHttpClient
    onCompleted?: (() => Promise<void>) | undefined
    onError?: ((error: Error) => void) | undefined
}

export interface UseTableImportReturn {
    importState: Readonly<Ref<TableImportState>>
    downloadImportTemplate: (format?: 'csv' | 'xlsx') => Promise<void>
    uploadImportPreview: (
        file: File,
        mapping?: Record<string, string>,
        slotMappings?: Record<string, string[]>,
    ) => Promise<ImportPreviewResponse | null>
    setImportMapping: (mapping: Record<string, string>) => void
    setImportSlotMappings: (slotMappings: Record<string, string[]>) => void
    downloadImportErrorReport: () => void
    commitImport: (skipInvalidRows?: boolean) => Promise<void>
    cancelImportPolling: () => void
    resetImport: () => void
}

function cloneSlotMappings(source: Record<string, string[]>): Record<string, string[]> {
    const cloned: Record<string, string[]> = {}
    for (const [colKey, headers] of Object.entries(source)) {
        cloned[colKey] = [...headers]
    }
    return cloned
}

function createInitialImportState(): TableImportState {
    return {
        step: 'upload',
        status: 'idle',
        file: null,
        preview: null,
        mapping: {},
        slotMappings: {},
        skipInvalidRows: false,
        importId: null,
        processedRows: 0,
        totalRows: null,
        imported: 0,
        updated: 0,
        skipped: 0,
        errorReportUrl: null,
        error: null,
        validationErrors: {},
    }
}

export function useTableImport(options: UseTableImportOptions): UseTableImportReturn {
    const importState = shallowRef<TableImportState>(createInitialImportState())

    const poller = useStatusPoller({
        fetchStatus: (statusUrl) => options.transport.pollImportStatus(statusUrl),
        isTerminal: (status) => status.status === 'completed' || status.status === 'failed',
        onProgress: (status) => {
            const safeErrorReport = sanitizeSafeUrl(status.error_report_url)
            importState.value = {
                ...importState.value,
                status: 'queued',
                importId: status.import_id,
                processedRows: status.processed_rows,
                totalRows: status.total_rows,
                imported: status.imported,
                updated: status.updated,
                skipped: status.skipped,
                errorReportUrl: safeErrorReport || importState.value.errorReportUrl,
            }
        },
        onTerminal: async (status) => {
            const safeErrorReport = sanitizeSafeUrl(status.error_report_url)
            if (status.status === 'completed') {
                importState.value = {
                    ...importState.value,
                    step: 'completed',
                    status: 'completed',
                    importId: status.import_id,
                    processedRows: status.processed_rows,
                    totalRows: status.total_rows,
                    imported: status.imported,
                    updated: status.updated,
                    skipped: status.skipped,
                    errorReportUrl: safeErrorReport || importState.value.errorReportUrl,
                    error: null,
                }
                await options.onCompleted?.()
                return
            }

            importState.value = {
                ...importState.value,
                step: 'failed',
                status: 'failed',
                importId: status.import_id,
                processedRows: status.processed_rows,
                totalRows: status.total_rows,
                errorReportUrl: safeErrorReport || importState.value.errorReportUrl,
                error: status.error ?? 'Import failed.',
            }
        },
        onError: (errObj) => {
            importState.value = {
                ...importState.value,
                step: 'failed',
                status: 'failed',
                error: errObj.message,
            }
            options.onError?.(errObj)
        },
    })

    function cancelImportPolling(): void {
        poller.cancelPolling()
    }

    function resetImport(): void {
        cancelImportPolling()
        importState.value = createInitialImportState()
    }

    async function downloadImportTemplate(format?: 'csv' | 'xlsx'): Promise<void> {
        const endpoint = options.endpoints.value.import_template
        if (!endpoint) {
            return
        }

        const safeUrl = sanitizeSafeUrl(endpoint)
        if (!safeUrl) {
            return
        }

        const requestUrl =
            format === 'xlsx'
                ? `${safeUrl}${safeUrl.includes('?') ? '&' : '?'}format=xlsx`
                : format === 'csv'
                  ? `${safeUrl}${safeUrl.includes('?') ? '&' : '?'}format=csv`
                  : safeUrl
        const fallbackFilename = `${options.schema.value.name}-import-template.${format === 'xlsx' ? 'xlsx' : 'csv'}`

        try {
            const response = await options.httpClient.request<ActionDownloadResponse | Blob>({
                url: requestUrl,
                method: 'GET',
                responseType: 'auto',
            })

            const data = response.data
            if (data instanceof Blob) {
                triggerBlobDownload(data, fallbackFilename)
                return
            }
            if (
                data !== null &&
                typeof data === 'object' &&
                'mode' in data &&
                data.mode === 'download'
            ) {
                triggerBlobDownload(data.blob, data.filename ?? fallbackFilename)
            }
        } catch (err) {
            const errObj = err instanceof Error ? err : new Error(String(err))
            importState.value = {
                ...importState.value,
                error: errObj.message,
            }
            options.onError?.(errObj)
        }
    }

    async function uploadImportPreview(
        file: File,
        mapping?: Record<string, string>,
        slotMappings?: Record<string, string[]>,
    ): Promise<ImportPreviewResponse | null> {
        const endpoint = options.endpoints.value.import_preview
        if (!endpoint) {
            throw new Error('Table import preview endpoint is not configured.')
        }

        const formData = new FormData()
        formData.append('file', file)
        if (mapping) {
            for (const [colKey, headerName] of Object.entries(mapping)) {
                formData.append(`mapping[${colKey}]`, headerName)
            }
        }
        if (slotMappings) {
            for (const [colKey, headers] of Object.entries(slotMappings)) {
                headers.forEach((headerName, idx) => {
                    formData.append(`slot_mappings[${colKey}][${idx}]`, headerName)
                })
            }
        }

        importState.value = {
            ...importState.value,
            file,
            status: 'uploading',
            error: null,
            validationErrors: {},
        }

        try {
            const preview = await options.transport.importPreview(endpoint, formData)
            const safeErrorReport = sanitizeSafeUrl(preview.error_report_url)
            importState.value = {
                ...importState.value,
                step: 'preview',
                status: 'previewed',
                file,
                preview,
                mapping: { ...preview.detected_mapping },
                slotMappings: preview.detected_slot_mappings
                    ? cloneSlotMappings(preview.detected_slot_mappings)
                    : {},
                totalRows: preview.total_rows,
                errorReportUrl: safeErrorReport || null,
                error: null,
                validationErrors: {},
            }
            return preview
        } catch (err) {
            const validationErrors =
                err instanceof TableHttpError && err.status === 422 ? err.errors : {}
            const errObj = err instanceof Error ? err : new Error(String(err))
            importState.value = {
                ...importState.value,
                status: 'failed',
                error: errObj.message,
                validationErrors,
            }
            options.onError?.(errObj)
            return null
        }
    }

    function setImportMapping(mapping: Record<string, string>): void {
        importState.value = {
            ...importState.value,
            mapping: { ...mapping },
        }
    }

    function setImportSlotMappings(slotMappings: Record<string, string[]>): void {
        importState.value = {
            ...importState.value,
            slotMappings: cloneSlotMappings(slotMappings),
        }
    }

    function downloadImportErrorReport(): void {
        const safeUrl = sanitizeSafeUrl(importState.value.errorReportUrl)
        if (safeUrl) {
            triggerUrlDownload(safeUrl)
        }
    }

    async function commitImport(skipInvalidRows?: boolean): Promise<void> {
        const endpoint = options.endpoints.value.import
        const preview = importState.value.preview
        if (!endpoint || !preview) {
            return
        }

        const seq = poller.cancelPolling()
        const skipInvalid = skipInvalidRows ?? importState.value.skipInvalidRows

        importState.value = {
            ...importState.value,
            step: 'committing',
            status: 'committing',
            skipInvalidRows: skipInvalid,
            error: null,
            validationErrors: {},
        }

        try {
            const includeSlotMappings =
                preview.detected_slot_mappings !== undefined ||
                Object.keys(importState.value.slotMappings).length > 0

            const commitPayload: ImportCommitPayload = {
                import_token: preview.import_token,
                mapping: { ...importState.value.mapping },
                ...(includeSlotMappings
                    ? { slot_mappings: cloneSlotMappings(importState.value.slotMappings) }
                    : {}),
                skip_invalid_rows: skipInvalid,
            }

            const response = await options.transport.importCommit(
                endpoint,
                commitPayload,
                { idempotencyKey: generateIdempotencyKey() },
            )

            if (!poller.isCurrentToken(seq)) {
                return
            }

            if ('mode' in response && response.mode === 'queued') {
                importState.value = {
                    ...importState.value,
                    step: 'committing',
                    status: 'queued',
                    importId: response.import_id,
                }
                poller.startPolling(response.status_url, response.poll_interval_ms)
                return
            }

            const safeErrorReport = sanitizeSafeUrl(response.error_report_url)
            importState.value = {
                ...importState.value,
                step: 'completed',
                status: 'completed',
                imported: response.imported,
                updated: response.updated,
                skipped: response.skipped,
                errorReportUrl: safeErrorReport || importState.value.errorReportUrl,
            }
            await options.onCompleted?.()
        } catch (err) {
            if (!poller.isCurrentToken(seq)) {
                return
            }
            const validationErrors =
                err instanceof TableHttpError && err.status === 422 ? err.errors : {}
            const errObj = err instanceof Error ? err : new Error(String(err))
            importState.value = {
                ...importState.value,
                step: 'failed',
                status: 'failed',
                error: errObj.message,
                validationErrors,
            }
            options.onError?.(errObj)
        }
    }

    return {
        importState: importState as Readonly<Ref<TableImportState>>,
        downloadImportTemplate,
        uploadImportPreview,
        setImportMapping,
        setImportSlotMappings,
        downloadImportErrorReport,
        commitImport,
        cancelImportPolling,
        resetImport,
    }
}

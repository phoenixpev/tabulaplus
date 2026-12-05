import { onScopeDispose, shallowRef, type ComputedRef, type Ref } from 'vue'
import {
    TableHttpError,
    generateIdempotencyKey,
    triggerBlobDownload,
    triggerUrlDownload,
} from '../transports/types'
import { sanitizeSafeUrl } from '../utils/url'
import type { TableImportState } from '../types/components'
import type { TableSchema } from '../types/schema'
import type { TableHttpClient, TableTransport } from '../types/transport'
import type {
    ActionDownloadResponse,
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
    downloadImportTemplate: () => Promise<void>
    uploadImportPreview: (
        file: File,
        mapping?: Record<string, string>,
    ) => Promise<ImportPreviewResponse | null>
    setImportMapping: (mapping: Record<string, string>) => void
    downloadImportErrorReport: () => void
    commitImport: (skipInvalidRows?: boolean) => Promise<void>
    cancelImportPolling: () => void
    resetImport: () => void
}

function createInitialImportState(): TableImportState {
    return {
        step: 'upload',
        status: 'idle',
        file: null,
        preview: null,
        mapping: {},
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
    let pollTimer: ReturnType<typeof setTimeout> | undefined
    let pollSeq = 0

    function clearPollTimer(): void {
        if (pollTimer !== undefined) {
            clearTimeout(pollTimer)
            pollTimer = undefined
        }
    }

    function cancelImportPolling(): void {
        clearPollTimer()
        pollSeq++
    }

    function resetImport(): void {
        cancelImportPolling()
        importState.value = createInitialImportState()
    }

    onScopeDispose(cancelImportPolling)

    async function downloadImportTemplate(): Promise<void> {
        const endpoint = options.endpoints.value.import_template
        if (!endpoint) {
            return
        }

        const safeUrl = sanitizeSafeUrl(endpoint)
        if (!safeUrl) {
            return
        }

        try {
            const response = await options.httpClient.request<ActionDownloadResponse | Blob>({
                url: safeUrl,
                method: 'GET',
                responseType: 'auto',
            })

            const data = response.data
            if (data instanceof Blob) {
                triggerBlobDownload(data, `${options.schema.value.name}-import-template.csv`)
                return
            }
            if (
                data !== null &&
                typeof data === 'object' &&
                'mode' in data &&
                data.mode === 'download'
            ) {
                triggerBlobDownload(
                    data.blob,
                    data.filename ?? `${options.schema.value.name}-import-template.csv`,
                )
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

    function downloadImportErrorReport(): void {
        const safeUrl = sanitizeSafeUrl(importState.value.errorReportUrl)
        if (safeUrl) {
            triggerUrlDownload(safeUrl)
        }
    }

    function schedulePoll(statusUrl: string, intervalMs: number, seq: number): void {
        clearPollTimer()
        const delay = Math.max(50, intervalMs)
        pollTimer = setTimeout(async () => {
            if (seq !== pollSeq) {
                return
            }
            try {
                const status = await options.transport.pollImportStatus(statusUrl)
                if (seq !== pollSeq) {
                    return
                }

                const safeErrorReport = sanitizeSafeUrl(status.error_report_url)

                if (status.status === 'completed') {
                    clearPollTimer()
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

                if (status.status === 'failed') {
                    clearPollTimer()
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
                    return
                }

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
                schedulePoll(statusUrl, intervalMs, seq)
            } catch (err) {
                if (seq !== pollSeq) {
                    return
                }
                clearPollTimer()
                const errObj = err instanceof Error ? err : new Error(String(err))
                importState.value = {
                    ...importState.value,
                    step: 'failed',
                    status: 'failed',
                    error: errObj.message,
                }
                options.onError?.(errObj)
            }
        }, delay)
    }

    async function commitImport(skipInvalidRows?: boolean): Promise<void> {
        const endpoint = options.endpoints.value.import
        const preview = importState.value.preview
        if (!endpoint || !preview) {
            return
        }

        cancelImportPolling()
        const seq = ++pollSeq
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
            const response = await options.transport.importCommit(
                endpoint,
                {
                    import_token: preview.import_token,
                    mapping: { ...importState.value.mapping },
                    skip_invalid_rows: skipInvalid,
                },
                { idempotencyKey: generateIdempotencyKey() },
            )

            if (seq !== pollSeq) {
                return
            }

            if ('mode' in response && response.mode === 'queued') {
                importState.value = {
                    ...importState.value,
                    step: 'committing',
                    status: 'queued',
                    importId: response.import_id,
                }
                schedulePoll(response.status_url, response.poll_interval_ms, seq)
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
            if (seq !== pollSeq) {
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
        downloadImportErrorReport,
        commitImport,
        cancelImportPolling,
        resetImport,
    }
}

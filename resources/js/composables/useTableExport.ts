import { shallowRef, type ComputedRef, type Ref } from 'vue'
import { resolveHttpErrorMessage } from '../formatters'
import {
    TableHttpError,
    generateIdempotencyKey,
    triggerBlobDownload,
    triggerUrlDownload,
} from '../transports/types'
import { toNonPaginatedQueryState } from '../utils/queryState'
import { sanitizeSafeUrl } from '../utils/url'
import { useStatusPoller } from './useStatusPoller'
import type { StartExportOptions, TableExportState, TabulaTranslator } from '../types/components'
import type { ExportReasonSchema, TableSchema } from '../types/schema'
import type { TableQueryState } from '../types/state'
import type { TableTransport } from '../types/transport'
import type {
    ExportQuotaExceededDetail,
    ExportQuotaExceededPayload,
    ExportRequestPayload,
    ExportStatusResponse,
    PaginationMeta,
    TableEndpoints,
} from '../types/wire'

export interface UseTableExportOptions {
    schema: ComputedRef<TableSchema>
    endpoints: ComputedRef<TableEndpoints>
    queryState: Readonly<Ref<TableQueryState>>
    meta: ComputedRef<PaginationMeta>
    selectedKeys: ComputedRef<string[]>
    excludedKeys: ComputedRef<string[]>
    selectAllMatching: Readonly<Ref<boolean>>
    selectedCount: ComputedRef<number>
    visibleColumnKeys: ComputedRef<string[]>
    transport: TableTransport
    pluginTranslator?: TabulaTranslator | undefined
    onError?: ((error: Error) => void) | undefined
}

export interface UseTableExportReturn {
    exportState: Readonly<Ref<TableExportState>>
    startExport: (exportOptions: StartExportOptions) => Promise<void>
    cancelExportPolling: () => void
    resetExport: () => void
    downloadReadyExport: () => void
    checkExportStatus: () => Promise<void>
}

export function isExportReasonNoteRequired(
    reason: ExportReasonSchema,
    reasonCode: string,
): boolean {
    if (reason.presets.length === 0) {
        return reason.required
    }
    const selectedPreset = reason.presets.find((preset) => preset.code === reasonCode)
    if (selectedPreset?.requires_note) {
        return true
    }
    return reason.required && (reasonCode === '' || reasonCode === 'other')
}

export function isExportReasonSatisfied(
    reason: ExportReasonSchema,
    reasonCode: string,
    reasonNote: string,
): boolean {
    if (reason.presets.length > 0 && reason.required && reasonCode === '') {
        return false
    }
    const trimmedLen = reasonNote.trim().length
    if (reason.max_length > 0 && trimmedLen > reason.max_length) {
        return false
    }
    if (isExportReasonNoteRequired(reason, reasonCode)) {
        return trimmedLen >= Math.max(1, reason.min_length)
    }
    if (trimmedLen > 0 && reason.min_length > 0 && trimmedLen < reason.min_length) {
        return false
    }
    return true
}

function isQuotaExceededDetail(value: unknown): value is ExportQuotaExceededDetail {
    if (value === null || typeof value !== 'object' || Array.isArray(value)) {
        return false
    }
    const candidate = value as Record<string, unknown>
    return (
        (candidate['scope'] === 'actor' || candidate['scope'] === 'tenant') &&
        (candidate['metric'] === 'rows' || candidate['metric'] === 'jobs') &&
        typeof candidate['window_seconds'] === 'number' &&
        typeof candidate['limit'] === 'number' &&
        typeof candidate['used'] === 'number' &&
        typeof candidate['remaining'] === 'number' &&
        typeof candidate['requested'] === 'number' &&
        typeof candidate['reset_at'] === 'string'
    )
}

function extractQuotaExceededPayload(
    err: TableHttpError,
    fallbackMessage: string,
): ExportQuotaExceededPayload | null {
    const raw = err.payload
    if (!raw || !isQuotaExceededDetail(raw.quota)) {
        return null
    }
    return {
        message: typeof raw.message === 'string' && raw.message !== '' ? raw.message : fallbackMessage,
        code: 'export_quota_exceeded',
        retry_after: typeof raw.retry_after === 'number' ? raw.retry_after : 0,
        quota: raw.quota,
    }
}

function isTerminalExportStatus(status: ExportStatusResponse): boolean {
    return (
        status.status === 'completed' ||
        status.status === 'failed' ||
        status.status === 'rejected' ||
        status.status === 'expired'
    )
}

function createInitialExportState(): TableExportState {
    return {
        status: 'idle',
        exportId: null,
        processedRows: 0,
        totalRows: null,
        downloadUrl: null,
        filename: null,
        error: null,
        fieldErrors: undefined,
        fingerprint: null,
        approval: null,
        quotaExceeded: null,
    }
}

export function useTableExport(options: UseTableExportOptions): UseTableExportReturn {
    const exportState = shallowRef<TableExportState>(createInitialExportState())
    let activeStatusUrl: string | null = null
    let requestEpoch = 0
    let checkingStatusEpoch: number | null = null

    function applyProgressStatus(status: ExportStatusResponse): void {
        exportState.value = {
            ...exportState.value,
            status: status.status === 'pending_approval' ? 'pending_approval' : 'queued',
            exportId: status.export_id,
            processedRows: status.processed_rows,
            totalRows: status.total_rows,
            ...(status.fingerprint !== undefined ? { fingerprint: status.fingerprint } : {}),
            ...(status.approval !== undefined ? { approval: status.approval } : {}),
        }
    }

    function applyTerminalStatus(status: ExportStatusResponse): void {
        activeStatusUrl = null
        const metaPatch = {
            ...(status.fingerprint !== undefined ? { fingerprint: status.fingerprint } : {}),
            ...(status.approval !== undefined ? { approval: status.approval } : {}),
        }

        if (status.status === 'completed') {
            const safeUrl = sanitizeSafeUrl(status.download_url)
            exportState.value = {
                ...exportState.value,
                status: 'ready',
                exportId: status.export_id,
                processedRows: status.processed_rows,
                totalRows: status.total_rows,
                downloadUrl: safeUrl || null,
                error: null,
                ...metaPatch,
            }
            if (safeUrl) {
                triggerUrlDownload(safeUrl)
            }
            return
        }

        if (status.status === 'rejected' || status.status === 'expired') {
            exportState.value = {
                ...exportState.value,
                status: status.status,
                exportId: status.export_id,
                processedRows: status.processed_rows,
                totalRows: status.total_rows,
                downloadUrl: null,
                error: status.approval?.rejection_reason ?? status.error ?? null,
                ...metaPatch,
            }
            return
        }

        exportState.value = {
            ...exportState.value,
            status: 'failed',
            exportId: status.export_id,
            processedRows: status.processed_rows,
            totalRows: status.total_rows,
            error: status.error ?? 'Export failed.',
            ...metaPatch,
        }
    }

    const poller = useStatusPoller({
        fetchStatus: (statusUrl) => options.transport.pollExportStatus(statusUrl),
        isTerminal: isTerminalExportStatus,
        onProgress: applyProgressStatus,
        onTerminal: applyTerminalStatus,
        onError: (errObj) => {
            exportState.value = {
                ...exportState.value,
                status: 'failed',
                error: resolveHttpErrorMessage(
                    errObj,
                    options.schema.value,
                    options.pluginTranslator,
                    'exports.failed',
                ),
            }
            options.onError?.(errObj)
        },
    })

    function cancelExportPolling(): void {
        poller.cancelPolling()
    }

    function resetExport(): void {
        requestEpoch++
        activeStatusUrl = null
        cancelExportPolling()
        exportState.value = createInitialExportState()
    }

    async function checkExportStatus(): Promise<void> {
        const statusUrl = activeStatusUrl
        const epoch = requestEpoch
        if (!statusUrl || checkingStatusEpoch === epoch) {
            return
        }
        checkingStatusEpoch = epoch
        try {
            const status = await options.transport.pollExportStatus(statusUrl)
            if (epoch !== requestEpoch) {
                return
            }
            if (isTerminalExportStatus(status)) {
                poller.cancelPolling()
                applyTerminalStatus(status)
                return
            }
            applyProgressStatus(status)
        } catch (err) {
            if (epoch !== requestEpoch) {
                return
            }
            poller.cancelPolling()
            activeStatusUrl = null
            const errObj = err instanceof Error ? err : new Error(String(err))
            exportState.value = {
                ...exportState.value,
                status: 'failed',
                error: resolveHttpErrorMessage(
                    err,
                    options.schema.value,
                    options.pluginTranslator,
                    'exports.failed',
                ),
            }
            options.onError?.(errObj)
        } finally {
            if (checkingStatusEpoch === epoch) {
                checkingStatusEpoch = null
            }
        }
    }

    async function startExport(exportOptions: StartExportOptions): Promise<void> {
        const endpoint = options.endpoints.value.export
        if (!endpoint) {
            throw new Error('Table export endpoint is not configured.')
        }

        const epoch = ++requestEpoch
        activeStatusUrl = null
        const seq = poller.cancelPolling()

        const effectiveScope: 'filtered' | 'selected' | 'page' =
            exportOptions.scope === 'selected' && options.selectAllMatching.value
                ? 'filtered'
                : exportOptions.scope

        const governance = options.schema.value.exports?.governance ?? null
        const rawColumnRedactions =
            governance && 'column_redactions' in governance
                ? governance.column_redactions
                : undefined
        const columnRedactions =
            rawColumnRedactions !== null &&
            rawColumnRedactions !== undefined &&
            typeof rawColumnRedactions === 'object' &&
            !Array.isArray(rawColumnRedactions)
                ? (rawColumnRedactions as Record<string, unknown>)
                : undefined
        const allowColumnSelection = options.schema.value.exports?.allow_column_selection !== false
        const columns = allowColumnSelection
            ? exportOptions.columns && exportOptions.columns.length > 0
                ? [...exportOptions.columns]
                : options.visibleColumnKeys.value.filter(
                      (key) => columnRedactions?.[key] !== 'omit',
                  )
            : []

        const baseQuery = toNonPaginatedQueryState(options.queryState.value)
        const query: ExportRequestPayload['query'] =
            effectiveScope === 'page'
                ? {
                      ...baseQuery,
                      page: options.queryState.value.page,
                      per_page: options.queryState.value.per_page,
                  }
                : baseQuery

        const resolvedXlsxLayout = exportOptions.xlsxLayout ?? exportOptions.xlsx_layout
        const hasReasonGovernance = Boolean(governance?.reason)
        const payload: ExportRequestPayload = {
            format: exportOptions.format,
            scope: effectiveScope,
            columns,
            keys:
                effectiveScope === 'selected' ? [...options.selectedKeys.value] : [],
            excluded_keys:
                effectiveScope === 'filtered' && options.selectAllMatching.value
                    ? [...options.excludedKeys.value]
                    : [],
            ...(exportOptions.scope === 'selected' && options.selectAllMatching.value
                ? { expected_count: options.selectedCount.value }
                : {}),
            ...(exportOptions.format === 'xlsx' && resolvedXlsxLayout !== undefined
                ? { xlsx_layout: resolvedXlsxLayout }
                : {}),
            ...(exportOptions.format === 'pdf' && exportOptions.pdfPaper !== undefined
                ? { pdf_paper: exportOptions.pdfPaper }
                : {}),
            ...(exportOptions.format === 'pdf' && exportOptions.pdfOrientation !== undefined
                ? { pdf_orientation: exportOptions.pdfOrientation }
                : {}),
            query,
            ...(hasReasonGovernance && exportOptions.reasonCode !== undefined
                ? {
                      reason_code:
                          exportOptions.reasonCode === '' ? null : exportOptions.reasonCode,
                  }
                : {}),
            ...(hasReasonGovernance && exportOptions.reasonNote !== undefined
                ? {
                      reason_note:
                          exportOptions.reasonNote === '' ? null : exportOptions.reasonNote,
                  }
                : {}),
        }

        exportState.value = {
            status: 'downloading',
            exportId: null,
            processedRows: 0,
            totalRows:
                exportOptions.scope === 'selected'
                    ? options.selectedCount.value
                    : options.meta.value.total,
            downloadUrl: null,
            filename: null,
            error: null,
            fieldErrors: undefined,
            fingerprint: null,
            approval: null,
            quotaExceeded: null,
        }

        try {
            const response = await options.transport.requestExport(endpoint, payload, {
                idempotencyKey: generateIdempotencyKey(),
            })

            if (epoch !== requestEpoch || !poller.isCurrentToken(seq)) {
                return
            }

            if (response.mode === 'download') {
                const filename =
                    response.filename ?? `${options.schema.value.name}.${exportOptions.format}`
                triggerBlobDownload(response.blob, filename)
                exportState.value = {
                    ...exportState.value,
                    status: 'ready',
                    filename,
                }
                return
            }

            if (response.mode === 'sync') {
                const filename =
                    response.filename ?? `${options.schema.value.name}.${exportOptions.format}`
                const safeUrl = sanitizeSafeUrl(response.download_url)
                if (response.blob) {
                    triggerBlobDownload(response.blob, filename)
                } else if (safeUrl) {
                    triggerUrlDownload(safeUrl)
                }
                exportState.value = {
                    ...exportState.value,
                    status: 'ready',
                    filename,
                    downloadUrl: safeUrl || null,
                }
                return
            }

            activeStatusUrl = response.status_url

            if (response.mode === 'pending_approval') {
                exportState.value = {
                    ...exportState.value,
                    status: 'pending_approval',
                    exportId: response.export_id,
                    fingerprint: response.fingerprint ?? null,
                    approval: response.approval,
                }
                poller.startPolling(response.status_url, response.poll_interval_ms)
                return
            }

            exportState.value = {
                ...exportState.value,
                status: 'queued',
                exportId: response.export_id,
                ...(response.fingerprint !== undefined
                    ? { fingerprint: response.fingerprint }
                    : {}),
            }
            poller.startPolling(response.status_url, response.poll_interval_ms)
        } catch (err) {
            if (epoch !== requestEpoch || !poller.isCurrentToken(seq)) {
                return
            }
            const errObj = err instanceof Error ? err : new Error(String(err))
            const resolvedMessage = resolveHttpErrorMessage(
                err,
                options.schema.value,
                options.pluginTranslator,
                'exports.failed',
            )
            if (err instanceof TableHttpError) {
                if (err.status === 422) {
                    exportState.value = {
                        ...exportState.value,
                        status: 'failed',
                        error: resolvedMessage,
                        fieldErrors: err.errors,
                        quotaExceeded: null,
                    }
                    options.onError?.(errObj)
                    return
                }
                if (err.status === 429 && err.code === 'export_quota_exceeded') {
                    const quotaExceeded = extractQuotaExceededPayload(err, resolvedMessage)
                    exportState.value = {
                        ...exportState.value,
                        status: 'failed',
                        error: quotaExceeded?.message ?? resolvedMessage,
                        fieldErrors: undefined,
                        quotaExceeded,
                    }
                    options.onError?.(errObj)
                    return
                }
            }
            exportState.value = {
                ...exportState.value,
                status: 'failed',
                error: resolvedMessage,
            }
            options.onError?.(errObj)
        }
    }

    function downloadReadyExport(): void {
        const safeUrl = sanitizeSafeUrl(exportState.value.downloadUrl)
        if (safeUrl) {
            triggerUrlDownload(safeUrl)
        }
    }

    return {
        exportState: exportState as Readonly<Ref<TableExportState>>,
        startExport,
        cancelExportPolling,
        resetExport,
        downloadReadyExport,
        checkExportStatus,
    }
}

import { onScopeDispose, shallowRef, type ComputedRef, type Ref } from 'vue'
import {
    generateIdempotencyKey,
    triggerBlobDownload,
    triggerUrlDownload,
} from '../transports/types'
import { sanitizeSafeUrl } from '../utils/url'
import type { StartExportOptions, TableExportState } from '../types/components'
import type { TableSchema } from '../types/schema'
import type { NonPaginatedTableQueryState, TableQueryState } from '../types/state'
import type { TableTransport } from '../types/transport'
import type { ExportRequestPayload, PaginationMeta, TableEndpoints } from '../types/wire'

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
    onError?: ((error: Error) => void) | undefined
}

export interface UseTableExportReturn {
    exportState: Readonly<Ref<TableExportState>>
    startExport: (exportOptions: StartExportOptions) => Promise<void>
    cancelExportPolling: () => void
    resetExport: () => void
    downloadReadyExport: () => void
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
    }
}

function toNonPaginatedExportQuery(
    state: TableQueryState,
): NonPaginatedTableQueryState & { sort: TableQueryState['sort'] } {
    return {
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
        ...(state.date_start ? { date_start: state.date_start } : {}),
        ...(state.date_end ? { date_end: state.date_end } : {}),
        ...(state.date_period ? { date_period: state.date_period } : {}),
    }
}

export function useTableExport(options: UseTableExportOptions): UseTableExportReturn {
    const exportState = shallowRef<TableExportState>(createInitialExportState())
    let pollTimer: ReturnType<typeof setTimeout> | undefined
    let pollSeq = 0

    function clearPollTimer(): void {
        if (pollTimer !== undefined) {
            clearTimeout(pollTimer)
            pollTimer = undefined
        }
    }

    function cancelExportPolling(): void {
        clearPollTimer()
        pollSeq++
    }

    function resetExport(): void {
        cancelExportPolling()
        exportState.value = createInitialExportState()
    }

    onScopeDispose(cancelExportPolling)

    function schedulePoll(statusUrl: string, intervalMs: number, seq: number): void {
        clearPollTimer()
        const delay = Math.max(50, intervalMs)
        pollTimer = setTimeout(async () => {
            if (seq !== pollSeq) {
                return
            }
            try {
                const status = await options.transport.pollExportStatus(statusUrl)
                if (seq !== pollSeq) {
                    return
                }

                if (status.status === 'completed') {
                    clearPollTimer()
                    const safeUrl = sanitizeSafeUrl(status.download_url)
                    exportState.value = {
                        ...exportState.value,
                        status: 'ready',
                        exportId: status.export_id,
                        processedRows: status.processed_rows,
                        totalRows: status.total_rows,
                        downloadUrl: safeUrl || null,
                        error: null,
                    }
                    if (safeUrl) {
                        triggerUrlDownload(safeUrl)
                    }
                    return
                }

                if (status.status === 'failed') {
                    clearPollTimer()
                    exportState.value = {
                        ...exportState.value,
                        status: 'failed',
                        exportId: status.export_id,
                        processedRows: status.processed_rows,
                        totalRows: status.total_rows,
                        error: status.error ?? 'Export failed.',
                    }
                    return
                }

                exportState.value = {
                    ...exportState.value,
                    status: 'queued',
                    exportId: status.export_id,
                    processedRows: status.processed_rows,
                    totalRows: status.total_rows,
                }
                schedulePoll(statusUrl, intervalMs, seq)
            } catch (err) {
                if (seq !== pollSeq) {
                    return
                }
                clearPollTimer()
                const errObj = err instanceof Error ? err : new Error(String(err))
                exportState.value = {
                    ...exportState.value,
                    status: 'failed',
                    error: errObj.message,
                }
                options.onError?.(errObj)
            }
        }, delay)
    }

    async function startExport(exportOptions: StartExportOptions): Promise<void> {
        const endpoint = options.endpoints.value.export
        if (!endpoint) {
            throw new Error('Table export endpoint is not configured.')
        }

        cancelExportPolling()
        const seq = ++pollSeq

        const effectiveScope: 'filtered' | 'selected' | 'page' =
            exportOptions.scope === 'selected' && options.selectAllMatching.value
                ? 'filtered'
                : exportOptions.scope

        const allowColumnSelection = options.schema.value.exports?.allow_column_selection !== false
        const columns = allowColumnSelection
            ? exportOptions.columns && exportOptions.columns.length > 0
                ? [...exportOptions.columns]
                : [...options.visibleColumnKeys.value]
            : []

        const baseQuery = toNonPaginatedExportQuery(options.queryState.value)
        const query: ExportRequestPayload['query'] =
            effectiveScope === 'page'
                ? {
                      ...baseQuery,
                      page: options.queryState.value.page,
                      per_page: options.queryState.value.per_page,
                  }
                : baseQuery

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
            query,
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
        }

        try {
            const response = await options.transport.requestExport(endpoint, payload, {
                idempotencyKey: generateIdempotencyKey(),
            })

            if (seq !== pollSeq) {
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

            exportState.value = {
                ...exportState.value,
                status: 'queued',
                exportId: response.export_id,
            }
            schedulePoll(response.status_url, response.poll_interval_ms, seq)
        } catch (err) {
            if (seq !== pollSeq) {
                return
            }
            const errObj = err instanceof Error ? err : new Error(String(err))
            exportState.value = {
                ...exportState.value,
                status: 'failed',
                error: errObj.message,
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
    }
}

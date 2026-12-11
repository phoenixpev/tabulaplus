import { computed, getCurrentScope, onScopeDispose, shallowRef, type ComputedRef, type Ref } from 'vue'
import { resolveHttpErrorMessage } from '../formatters'
import { TableHttpError, generateIdempotencyKey, triggerBlobDownload } from '../transports/types'
import { isAbortError } from '../utils/http'
import { cloneQueryState } from '../utils/queryState'
import { useStatusPoller, type UseStatusPollerReturn } from './useStatusPoller'
import type {
    FrozenSnapshotArchiveQuery,
    TabulaTranslator,
    UseFrozenSnapshotsReturn,
} from '../types/components'
import type { TableSchema } from '../types/schema'
import type { TableQueryState } from '../types/state'
import type { TableHttpClient } from '../types/transport'
import type {
    ActionDownloadResponse,
    FrozenSnapshotCaptureQueuedResponse,
    FrozenSnapshotCaptureSyncResponse,
    FrozenSnapshotDeleteResponse,
    FrozenSnapshotDiffResponse,
    FrozenSnapshotIntegrity,
    FrozenSnapshotListResponse,
    FrozenSnapshotSignOffResponse,
    FrozenSnapshotStatus,
    FrozenSnapshotStatusResponse,
    FrozenSnapshotSummary,
    FrozenSnapshotViewPayload,
    OffsetPaginationMeta,
    TableEndpoints,
    TableRow,
    TableSummaries,
} from '../types/wire'

export interface UseFrozenSnapshotsOptions {
    schema: ComputedRef<TableSchema>
    endpoints: ComputedRef<TableEndpoints>
    liveQueryState: Readonly<Ref<TableQueryState>>
    httpClient: TableHttpClient
    pluginTranslator?: TabulaTranslator | undefined
    onError?: ((error: Error) => void) | undefined
}

/**
 * Safely appends `/{snapshotId}{suffix}` to a frozen-snapshots endpoint URL while preserving any query parameters.
 */
export function buildFrozenSnapshotUrl(
    baseEndpoint: string,
    snapshotId?: string,
    suffix?: string,
): string {
    const queryIndex = baseEndpoint.indexOf('?')
    const basePath = queryIndex >= 0 ? baseEndpoint.slice(0, queryIndex) : baseEndpoint
    const query = queryIndex >= 0 ? baseEndpoint.slice(queryIndex) : ''
    const trimmedBase = basePath.endsWith('/') ? basePath.slice(0, -1) : basePath
    const encodedId =
        snapshotId !== undefined && snapshotId !== ''
            ? `/${encodeURIComponent(snapshotId)}`
            : ''
    const normalizedSuffix =
        suffix !== undefined && suffix !== ''
            ? suffix.startsWith('/')
                ? suffix
                : `/${suffix}`
            : ''

    return `${trimmedBase}${encodedId}${normalizedSuffix}${query}`
}

function appendQueryParams(url: string, params: URLSearchParams): string {
    const queryString = params.toString()
    if (queryString === '') {
        return url
    }
    return `${url}${url.includes('?') ? '&' : '?'}${queryString}`
}

function extractErrorMessage(
    err: unknown,
    schema?: TableSchema | null,
    pluginTranslator?: TabulaTranslator,
): string {
    if (err instanceof TableHttpError) {
        const firstFieldError = Object.values(err.errors)
            .flat()
            .find((msg) => typeof msg === 'string' && msg.trim() !== '')
        if (firstFieldError) {
            return firstFieldError
        }
        return resolveHttpErrorMessage(err, schema, pluginTranslator, 'errors.generic')
    }
    return resolveHttpErrorMessage(err, schema, pluginTranslator, 'errors.generic')
}

function isTerminalSnapshotStatus(status: FrozenSnapshotStatus): boolean {
    return (
        status === 'ready' ||
        status === 'partially_signed' ||
        status === 'signed_off' ||
        status === 'failed'
    )
}

export function useFrozenSnapshots<
    TCells extends Record<string, unknown> = Record<string, unknown>,
>(options: UseFrozenSnapshotsOptions): UseFrozenSnapshotsReturn<TCells> {
    const isEnabled = computed<boolean>(
        () => options.schema.value.capabilities.frozen_snapshots === true,
    )

    const activeViewPayload = shallowRef<FrozenSnapshotViewPayload<TCells> | null>(null)
    const activeSnapshot = shallowRef<FrozenSnapshotSummary | null>(null)
    const activeIntegrity = shallowRef<FrozenSnapshotIntegrity | null>(null)
    const snapshots = shallowRef<readonly FrozenSnapshotSummary[]>([])
    const listMeta = shallowRef<FrozenSnapshotListResponse['meta'] | null>(null)
    const isLoadingList = shallowRef(false)
    const isCapturing = shallowRef(false)
    const captureJobStatus = shallowRef<FrozenSnapshotStatus | null>(null)
    const isLoadingArchive = shallowRef(false)
    const isSigningOff = shallowRef(false)
    const isExporting = shallowRef(false)
    const isLoadingDiff = shallowRef(false)
    const isDeleting = shallowRef(false)
    const diffResult = shallowRef<FrozenSnapshotDiffResponse | null>(null)
    const error = shallowRef<string | null>(null)

    const archiveRows = shallowRef<readonly TableRow<TCells>[]>([])
    const archiveSummaries = shallowRef<TableSummaries>({})
    const archiveMeta = shallowRef<OffsetPaginationMeta | null>(null)
    const archiveQuery = shallowRef<FrozenSnapshotArchiveQuery>({
        page: 1,
        per_page: options.liveQueryState.value.per_page || 25,
        search: '',
        sort: [],
    })

    const isArchiveMode = computed<boolean>(
        () =>
            isEnabled.value &&
            activeViewPayload.value !== null &&
            activeSnapshot.value !== null,
    )

    const callerScope = getCurrentScope()
    let capturePoller: UseStatusPollerReturn | null = null
    let isDisposed = false
    let listController: AbortController | null = null
    let archiveController: AbortController | null = null
    let diffController: AbortController | null = null
    let listSeq = 0
    let archiveSeq = 0
    let diffSeq = 0
    let captureEpoch = 0
    let activePollerEpoch = 0

    function getEndpoint(): string | null {
        if (!isEnabled.value) {
            return null
        }
        const endpoint = options.endpoints.value.frozen_snapshots
        return typeof endpoint === 'string' && endpoint !== '' ? endpoint : null
    }

    function recordError(err: unknown): string {
        const message = extractErrorMessage(err, options.schema.value, options.pluginTranslator)
        error.value = message
        options.onError?.(err instanceof Error ? err : new Error(message))
        return message
    }

    function upsertSnapshotInList(next: FrozenSnapshotSummary): void {
        const idx = snapshots.value.findIndex((item) => item.id === next.id)
        if (idx === -1) {
            snapshots.value = [next, ...snapshots.value]
            return
        }
        snapshots.value = snapshots.value.map((item) => (item.id === next.id ? next : item))
    }

    function getCapturePoller(): UseStatusPollerReturn {
        if (capturePoller !== null) {
            return capturePoller
        }
        const createPoller = (): UseStatusPollerReturn =>
            useStatusPoller<FrozenSnapshotStatusResponse>({
                fetchStatus: async (statusUrl) => {
                    const response = await options.httpClient.request<FrozenSnapshotStatusResponse>({
                        url: statusUrl,
                        method: 'GET',
                    })
                    return response.data
                },
                isTerminal: (res) => isTerminalSnapshotStatus(res.status),
                onProgress: (res) => {
                    if (isDisposed || activePollerEpoch !== captureEpoch) {
                        return
                    }
                    captureJobStatus.value = res.status
                },
                onTerminal: async (res) => {
                    if (isDisposed || activePollerEpoch !== captureEpoch) {
                        return
                    }
                    captureJobStatus.value = res.status
                    isCapturing.value = false
                    if (res.status === 'failed') {
                        error.value = res.error_message || 'Frozen snapshot capture failed.'
                        return
                    }
                    if (res.snapshot !== null) {
                        upsertSnapshotInList(res.snapshot)
                    }
                    if (options.schema.value.frozen_snapshots?.can_view !== false) {
                        await fetchSnapshots()
                    }
                },
                onError: (errObj) => {
                    if (isDisposed || activePollerEpoch !== captureEpoch) {
                        return
                    }
                    isCapturing.value = false
                    captureJobStatus.value = 'failed'
                    recordError(errObj)
                },
            })

        capturePoller =
            callerScope && callerScope.active ? (callerScope.run(createPoller) ?? createPoller()) : createPoller()
        return capturePoller
    }

    onScopeDispose(() => {
        isDisposed = true
        captureEpoch++
        capturePoller?.cancelPolling()
        listController?.abort()
        archiveController?.abort()
        diffController?.abort()
        listController = null
        archiveController = null
        diffController = null
    })

    function clearError(): void {
        error.value = null
    }

    async function fetchSnapshots(filters?: {
        status?: string | undefined
        search?: string | undefined
        page?: number | undefined
        per_page?: number | undefined
    }): Promise<void> {
        if (options.schema.value.frozen_snapshots?.can_view === false) {
            return
        }
        const endpoint = getEndpoint()
        if (!endpoint) {
            return
        }

        listController?.abort()
        const controller = new AbortController()
        listController = controller
        const seq = ++listSeq

        isLoadingList.value = true
        error.value = null

        try {
            const params = new URLSearchParams()
            if (filters?.status !== undefined && filters.status !== '') {
                params.set('status', filters.status)
            }
            if (filters?.search !== undefined && filters.search !== '') {
                params.set('search', filters.search)
            }
            if (filters?.page !== undefined && Number.isFinite(filters.page) && filters.page >= 1) {
                params.set('page', String(Math.floor(filters.page)))
            }
            if (
                filters?.per_page !== undefined &&
                Number.isFinite(filters.per_page) &&
                filters.per_page >= 1
            ) {
                params.set('per_page', String(Math.floor(filters.per_page)))
            }

            const response = await options.httpClient.request<FrozenSnapshotListResponse>({
                url: appendQueryParams(endpoint, params),
                method: 'GET',
                signal: controller.signal,
            })

            if (isDisposed || seq !== listSeq) {
                return
            }

            snapshots.value = response.data.data
            listMeta.value = response.data.meta
        } catch (err) {
            if (isDisposed || isAbortError(err) || seq !== listSeq) {
                return
            }
            recordError(err)
        } finally {
            if (!isDisposed && seq === listSeq) {
                listController = null
                isLoadingList.value = false
            }
        }
    }

    async function captureSnapshot(input: {
        period_label: string
        description?: string | null | undefined
        retention_days?: number | null | undefined
        state?: Partial<TableQueryState> | undefined
    }): Promise<FrozenSnapshotSummary | null> {
        const endpoint = getEndpoint()
        if (!endpoint) {
            return null
        }

        const epoch = ++captureEpoch
        capturePoller?.cancelPolling()
        isCapturing.value = true
        captureJobStatus.value = null
        error.value = null

        try {
            const statePayload = input.state ?? cloneQueryState(options.liveQueryState.value)
            const response = await options.httpClient.request<
                FrozenSnapshotCaptureSyncResponse | FrozenSnapshotCaptureQueuedResponse
            >({
                url: endpoint,
                method: 'POST',
                idempotencyKey: generateIdempotencyKey(),
                body: {
                    period_label: input.period_label,
                    ...(input.description !== undefined ? { description: input.description } : {}),
                    ...(input.retention_days !== undefined
                        ? { retention_days: input.retention_days }
                        : {}),
                    state: statePayload,
                },
            })

            if (isDisposed || epoch !== captureEpoch) {
                return null
            }

            const data = response.data
            if ('snapshot' in data && data.snapshot) {
                upsertSnapshotInList(data.snapshot)
                captureJobStatus.value = data.snapshot.status
                isCapturing.value = false
                return data.snapshot
            }

            if ('status_url' in data && data.status_url) {
                captureJobStatus.value = data.status
                if (options.schema.value.frozen_snapshots?.can_view === false) {
                    isCapturing.value = false
                    return null
                }
                activePollerEpoch = epoch
                getCapturePoller().startPolling(data.status_url, data.poll_interval_ms || 1500)
                return null
            }

            isCapturing.value = false
            return null
        } catch (err) {
            if (!isDisposed && epoch === captureEpoch) {
                isCapturing.value = false
                captureJobStatus.value = null
                recordError(err)
            }
            return null
        }
    }

    async function openSnapshot(
        snapshotId: string,
        query?: Partial<FrozenSnapshotArchiveQuery>,
    ): Promise<void> {
        if (options.schema.value.frozen_snapshots?.can_view === false) {
            return
        }
        const endpoint = getEndpoint()
        if (!endpoint || snapshotId === '') {
            return
        }

        const isSameSnapshot = activeSnapshot.value?.id === snapshotId
        const baseQuery: FrozenSnapshotArchiveQuery = isSameSnapshot
            ? archiveQuery.value
            : {
                  page: 1,
                  per_page: options.liveQueryState.value.per_page || 25,
                  search: '',
                  sort: [],
              }

        const nextQuery: FrozenSnapshotArchiveQuery = {
            page: query?.page ?? baseQuery.page,
            per_page: query?.per_page ?? baseQuery.per_page,
            search: query?.search ?? baseQuery.search,
            sort: (query?.sort ?? baseQuery.sort).map((clause) => ({ ...clause })),
        }

        archiveController?.abort()
        const controller = new AbortController()
        archiveController = controller
        const seq = ++archiveSeq

        isLoadingArchive.value = true
        error.value = null

        try {
            const params = new URLSearchParams()
            params.set('page', String(Math.max(1, Math.floor(nextQuery.page))))
            params.set('per_page', String(Math.max(1, Math.floor(nextQuery.per_page))))
            if (nextQuery.search !== '') {
                params.set('search', nextQuery.search)
            }
            if (nextQuery.sort.length > 0) {
                params.set(
                    'sort',
                    nextQuery.sort.map((clause) => `${clause.column}:${clause.direction}`).join(','),
                )
            }

            const baseUrl = buildFrozenSnapshotUrl(endpoint, snapshotId)
            const response = await options.httpClient.request<FrozenSnapshotViewPayload<TCells>>({
                url: appendQueryParams(baseUrl, params),
                method: 'GET',
                signal: controller.signal,
            })

            if (isDisposed || seq !== archiveSeq) {
                return
            }

            const payload = response.data
            activeViewPayload.value = payload
            activeSnapshot.value = payload.frozen_snapshot
            activeIntegrity.value = payload.integrity
            archiveRows.value = payload.data
            archiveSummaries.value = payload.summaries
            archiveMeta.value = payload.meta
            archiveQuery.value = {
                page: payload.meta.current_page,
                per_page: payload.meta.per_page,
                search: nextQuery.search,
                sort: nextQuery.sort.map((clause) => ({ ...clause })),
            }

            if (snapshots.value.some((item) => item.id === payload.frozen_snapshot.id)) {
                upsertSnapshotInList(payload.frozen_snapshot)
            }
        } catch (err) {
            if (isDisposed || isAbortError(err) || seq !== archiveSeq) {
                return
            }
            recordError(err)
        } finally {
            if (!isDisposed && seq === archiveSeq) {
                archiveController = null
                isLoadingArchive.value = false
            }
        }
    }

    function exitArchiveMode(): void {
        archiveSeq++
        archiveController?.abort()
        archiveController = null
        diffSeq++
        diffController?.abort()
        diffController = null

        activeViewPayload.value = null
        activeSnapshot.value = null
        activeIntegrity.value = null
        archiveRows.value = []
        archiveSummaries.value = {}
        archiveMeta.value = null
        archiveQuery.value = {
            page: 1,
            per_page: options.liveQueryState.value.per_page || 25,
            search: '',
            sort: [],
        }
        diffResult.value = null
        isLoadingArchive.value = false
    }

    async function signOffSnapshot(
        snapshotId: string,
        input: {
            sign_off_role?: string | null | undefined
            attestation_note?: string | null | undefined
            break_glass?: boolean | undefined
            break_glass_reason?: string | null | undefined
        },
    ): Promise<FrozenSnapshotSummary | null> {
        const endpoint = getEndpoint()
        if (!endpoint || snapshotId === '') {
            return null
        }

        isSigningOff.value = true
        error.value = null

        try {
            const response = await options.httpClient.request<FrozenSnapshotSignOffResponse>({
                url: buildFrozenSnapshotUrl(endpoint, snapshotId, '/sign-off'),
                method: 'POST',
                idempotencyKey: generateIdempotencyKey(),
                body: {
                    ...(input.sign_off_role !== undefined
                        ? { sign_off_role: input.sign_off_role }
                        : {}),
                    ...(input.attestation_note !== undefined
                        ? { attestation_note: input.attestation_note }
                        : {}),
                    ...(input.break_glass !== undefined ? { break_glass: input.break_glass } : {}),
                    ...(input.break_glass_reason !== undefined
                        ? { break_glass_reason: input.break_glass_reason }
                        : {}),
                },
            })

            if (isDisposed) {
                return null
            }

            const updated = response.data.snapshot
            upsertSnapshotInList(updated)

            if (activeSnapshot.value?.id === updated.id) {
                activeSnapshot.value = updated
                activeIntegrity.value = response.data.integrity
                if (activeViewPayload.value !== null) {
                    activeViewPayload.value = {
                        ...activeViewPayload.value,
                        frozen_snapshot: updated,
                        integrity: response.data.integrity,
                    }
                }
            }

            return updated
        } catch (err) {
            if (!isDisposed) {
                recordError(err)
            }
            return null
        } finally {
            if (!isDisposed) {
                isSigningOff.value = false
            }
        }
    }

    async function exportSnapshot(snapshotId: string, format: string): Promise<void> {
        const endpoint = getEndpoint()
        if (!endpoint || snapshotId === '') {
            return
        }

        isExporting.value = true
        error.value = null

        try {
            const response = await options.httpClient.request<ActionDownloadResponse | Blob>({
                url: buildFrozenSnapshotUrl(endpoint, snapshotId, '/export'),
                method: 'POST',
                responseType: 'auto',
                idempotencyKey: generateIdempotencyKey(),
                body: { format },
            })

            if (isDisposed) {
                return
            }

            const data = response.data
            if (typeof Blob !== 'undefined' && data instanceof Blob) {
                const ext = data.type.includes('text/html') ? 'html' : format
                triggerBlobDownload(data, `frozen-snapshot-${snapshotId}.${ext}`)
                return
            }

            if (data !== null && typeof data === 'object' && 'mode' in data && data.mode === 'download') {
                const ext = data.blob.type.includes('text/html') ? 'html' : format
                triggerBlobDownload(
                    data.blob,
                    data.filename ?? `frozen-snapshot-${snapshotId}.${ext}`,
                )
            }
        } catch (err) {
            if (!isDisposed) {
                recordError(err)
            }
        } finally {
            if (!isDisposed) {
                isExporting.value = false
            }
        }
    }

    async function loadLiveDiff(
        snapshotId: string,
        page = 1,
        filter?: 'all' | 'modified' | 'added' | 'removed',
    ): Promise<void> {
        if (options.schema.value.frozen_snapshots?.can_view === false) {
            return
        }
        const endpoint = getEndpoint()
        if (!endpoint || snapshotId === '') {
            return
        }

        diffController?.abort()
        const controller = new AbortController()
        diffController = controller
        const seq = ++diffSeq

        isLoadingDiff.value = true
        error.value = null

        try {
            const params = new URLSearchParams()
            params.set('page', String(Math.max(1, Math.floor(page))))
            if (filter !== undefined) {
                params.set('filter', filter)
            }

            const baseUrl = buildFrozenSnapshotUrl(endpoint, snapshotId, '/diff')
            const response = await options.httpClient.request<FrozenSnapshotDiffResponse>({
                url: appendQueryParams(baseUrl, params),
                method: 'GET',
                signal: controller.signal,
            })

            if (isDisposed || seq !== diffSeq) {
                return
            }

            diffResult.value = response.data
        } catch (err) {
            if (isDisposed || isAbortError(err) || seq !== diffSeq) {
                return
            }
            recordError(err)
        } finally {
            if (!isDisposed && seq === diffSeq) {
                diffController = null
                isLoadingDiff.value = false
            }
        }
    }

    async function deleteSnapshot(snapshotId: string): Promise<boolean> {
        const endpoint = getEndpoint()
        if (!endpoint || snapshotId === '') {
            return false
        }

        isDeleting.value = true
        error.value = null

        try {
            const response = await options.httpClient.request<FrozenSnapshotDeleteResponse>({
                url: buildFrozenSnapshotUrl(endpoint, snapshotId),
                method: 'DELETE',
            })

            if (isDisposed) {
                return false
            }

            if (response.data.deleted === false) {
                return false
            }

            snapshots.value = snapshots.value.filter((item) => item.id !== snapshotId)
            if (activeSnapshot.value?.id === snapshotId) {
                exitArchiveMode()
            }
            return true
        } catch (err) {
            if (!isDisposed) {
                recordError(err)
            }
            return false
        } finally {
            if (!isDisposed) {
                isDeleting.value = false
            }
        }
    }

    return {
        isEnabled,
        isArchiveMode,
        activeSnapshot: activeSnapshot as Readonly<Ref<FrozenSnapshotSummary | null>>,
        activeIntegrity: activeIntegrity as Readonly<Ref<FrozenSnapshotIntegrity | null>>,
        activeViewPayload: activeViewPayload as Readonly<Ref<FrozenSnapshotViewPayload<TCells> | null>>,
        snapshots: snapshots as Readonly<Ref<readonly FrozenSnapshotSummary[]>>,
        listMeta: listMeta as Readonly<Ref<FrozenSnapshotListResponse['meta'] | null>>,
        isLoadingList: isLoadingList as Readonly<Ref<boolean>>,
        isCapturing: isCapturing as Readonly<Ref<boolean>>,
        captureJobStatus: captureJobStatus as Readonly<Ref<FrozenSnapshotStatus | null>>,
        isLoadingArchive: isLoadingArchive as Readonly<Ref<boolean>>,
        isSigningOff: isSigningOff as Readonly<Ref<boolean>>,
        isExporting: isExporting as Readonly<Ref<boolean>>,
        isLoadingDiff: isLoadingDiff as Readonly<Ref<boolean>>,
        isDeleting: isDeleting as Readonly<Ref<boolean>>,
        diffResult: diffResult as Readonly<Ref<FrozenSnapshotDiffResponse | null>>,
        error: error as Readonly<Ref<string | null>>,
        archiveRows: archiveRows as Readonly<Ref<readonly TableRow<TCells>[]>>,
        archiveSummaries: archiveSummaries as Readonly<Ref<TableSummaries>>,
        archiveMeta: archiveMeta as Readonly<Ref<OffsetPaginationMeta | null>>,
        archiveQuery: archiveQuery as Readonly<Ref<FrozenSnapshotArchiveQuery>>,
        clearError,
        fetchSnapshots,
        captureSnapshot,
        openSnapshot,
        exitArchiveMode,
        signOffSnapshot,
        exportSnapshot,
        loadLiveDiff,
        deleteSnapshot,
    }
}

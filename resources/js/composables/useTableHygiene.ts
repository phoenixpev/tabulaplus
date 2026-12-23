import {
    computed,
    onScopeDispose,
    shallowRef,
    watch,
    type ComputedRef,
    type Ref,
} from 'vue'
import { resolveHttpErrorMessage, translate } from '../formatters'
import { TableHttpError, generateIdempotencyKey } from '../transports/types'
import { isAbortError } from '../utils/http'
import { isSameOriginSafeUrl, sanitizeSafeUrl } from '../utils/url'
import type {
    TabulaTranslator,
    TableHygieneScanProgress,
    UseTableHygieneReturn,
} from '../types/components'
import type {
    DuplicateClusterItem,
    HygieneIssueItem,
    HygieneIssuesPagePayload,
    HygieneRuleSummaryItem,
    HygieneScanScope,
    HygieneTab,
    TableHygieneDismissResponse,
    TableHygieneListParams,
    TableHygieneListResponse,
    TableHygieneRestoreResponse,
    TableHygieneScanResponse,
    TableHygieneScanStatusResponse,
    TableHygieneSummaryPayload,
} from '../types/hygiene'
import type { TableSchema } from '../types/schema'
import type { TableHttpClient } from '../types/transport'
import type { TableEndpoints } from '../types/wire'

const DEFAULT_INITIAL_POLL_DELAY_MS = 500
const DEFAULT_MAX_POLL_DELAY_MS = 8000
const DEFAULT_BACKOFF_FACTOR = 2
const DEFAULT_MAX_POLL_ATTEMPTS = 60
const DEFAULT_MAX_CONSECUTIVE_POLL_ERRORS = 3
const MIN_POLL_DELAY_MS = 50
const MAX_DISMISS_REASON_LENGTH = 255

export interface UseTableHygieneOptions {
    schema: ComputedRef<TableSchema>
    endpoints: ComputedRef<TableEndpoints>
    httpClient: TableHttpClient
    dynamicSummary?: ComputedRef<TableHygieneSummaryPayload | null | undefined> | undefined
    pluginTranslator?: TabulaTranslator | undefined
    initialPollDelayMs?: number | undefined
    maxPollDelayMs?: number | undefined
    backoffFactor?: number | undefined
    maxPollAttempts?: number | undefined
    onSummaryUpdated?: ((summary: TableHygieneSummaryPayload) => void) | undefined
    onError?: ((error: Error) => void) | undefined
}

export interface UseTableHygieneExtendedReturn extends UseTableHygieneReturn {
    refresh: () => Promise<void>
}

/**
 * Builds the duplicate-cluster dismiss/restore endpoint URL for `clusterKey`,
 * supporting `{clusterKey}` URL templates (raw or URL-encoded) and base URLs
 * while preserving query parameters.
 */
export function buildHygieneDuplicateDismissUrl(
    baseEndpoint: string,
    clusterKey: string,
): string {
    const queryIndex = baseEndpoint.indexOf('?')
    const basePath = queryIndex >= 0 ? baseEndpoint.slice(0, queryIndex) : baseEndpoint
    const query = queryIndex >= 0 ? baseEndpoint.slice(queryIndex) : ''
    const encodedKey = encodeURIComponent(clusterKey)

    if (basePath.includes('{clusterKey}')) {
        return `${basePath.replace('{clusterKey}', () => encodedKey)}${query}`
    }

    if (/%7BclusterKey%7D/i.test(basePath)) {
        return `${basePath.replace(/%7BclusterKey%7D/gi, () => encodedKey)}${query}`
    }

    const trimmedBase = basePath.endsWith('/') ? basePath.slice(0, -1) : basePath
    if (trimmedBase.endsWith('/dismiss')) {
        const withoutDismiss = trimmedBase.slice(0, -'/dismiss'.length)
        return `${withoutDismiss}/${encodedKey}/dismiss${query}`
    }

    if (trimmedBase.endsWith('/duplicates')) {
        return `${trimmedBase}/${encodedKey}/dismiss${query}`
    }

    return `${trimmedBase}/duplicates/${encodedKey}/dismiss${query}`
}

function appendQueryParams(url: string, params: URLSearchParams): string {
    const queryString = params.toString()
    if (queryString === '') {
        return url
    }
    return `${url}${url.includes('?') ? '&' : '?'}${queryString}`
}

function resolveSafeScanStatusUrl(
    scanEndpoint: string,
    scanId: string,
    rawStatusUrl?: string | null,
): string | null {
    if (typeof rawStatusUrl === 'string' && rawStatusUrl.trim() !== '') {
        const safe = sanitizeSafeUrl(rawStatusUrl)
        if (safe === '') {
            return null
        }
        if (isSameOriginSafeUrl(safe)) {
            return safe
        }
        try {
            const candidate = new URL(safe)
            const endpointOrigin = new URL(scanEndpoint).origin
            if (
                (candidate.protocol === 'http:' || candidate.protocol === 'https:') &&
                candidate.origin === endpointOrigin
            ) {
                return safe
            }
        } catch {
            return null
        }
        return null
    }

    const queryIndex = scanEndpoint.indexOf('?')
    const basePath = queryIndex >= 0 ? scanEndpoint.slice(0, queryIndex) : scanEndpoint
    const query = queryIndex >= 0 ? scanEndpoint.slice(queryIndex) : ''
    const trimmedBase = basePath.endsWith('/') ? basePath.slice(0, -1) : basePath
    return `${trimmedBase}/${encodeURIComponent(scanId)}${query}`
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
    }
    return resolveHttpErrorMessage(err, schema, pluginTranslator, 'errors.generic')
}

export function useTableHygiene(
    options: UseTableHygieneOptions,
): UseTableHygieneExtendedReturn {
    const isEnabled = computed<boolean>(
        () =>
            options.schema.value.capabilities.data_hygiene === true ||
            options.schema.value.capabilities.duplicate_detection === true ||
            options.schema.value.hygiene?.enabled === true,
    )

    function resolveInitialTab(): HygieneTab {
        if (options.schema.value.capabilities.data_hygiene === true) {
            return 'issues'
        }
        if (options.schema.value.capabilities.duplicate_detection === true) {
            return 'duplicates'
        }
        return 'issues'
    }

    const isDrawerOpen = shallowRef(false)
    const activeTab = shallowRef<HygieneTab>(resolveInitialTab())
    const localSummary = shallowRef<TableHygieneSummaryPayload | null>(null)
    const rules = shallowRef<readonly HygieneRuleSummaryItem[]>([])
    const issues = shallowRef<readonly HygieneIssueItem[]>([])
    const issuesMeta = shallowRef<Omit<HygieneIssuesPagePayload, 'data'> | null>(null)
    const clusters = shallowRef<readonly DuplicateClusterItem[]>([])
    const isLoading = shallowRef(false)
    const isScanning = shallowRef(false)
    const scanProgress = shallowRef<TableHygieneScanProgress | null>(null)
    const error = shallowRef<string | null>(null)

    const summary = computed<TableHygieneSummaryPayload | null>(
        () => localSummary.value ?? options.dynamicSummary?.value ?? null,
    )

    const initialPollDelayMs = Math.max(
        MIN_POLL_DELAY_MS,
        options.initialPollDelayMs ?? DEFAULT_INITIAL_POLL_DELAY_MS,
    )
    const maxPollDelayMs = Math.max(
        initialPollDelayMs,
        options.maxPollDelayMs ?? DEFAULT_MAX_POLL_DELAY_MS,
    )
    const backoffFactor = Math.max(1, options.backoffFactor ?? DEFAULT_BACKOFF_FACTOR)
    const maxPollAttempts = Math.max(1, options.maxPollAttempts ?? DEFAULT_MAX_POLL_ATTEMPTS)

    let isDisposed = false
    let listSeq = 0
    let scanEpoch = 0
    let lastParams: TableHygieneListParams = {}
    let listController: AbortController | null = null
    let scanStartController: AbortController | null = null
    let pollController: AbortController | null = null
    let pollTimer: ReturnType<typeof setTimeout> | undefined
    const mutationControllers = new Set<AbortController>()

    function isTransientPollError(err: unknown): boolean {
        if (err instanceof TableHttpError) {
            return err.status >= 500 || err.status === 408 || err.status === 429 || err.status === 0
        }
        return true
    }

    if (options.dynamicSummary !== undefined) {
        watch(
            () => options.dynamicSummary?.value,
            () => {
                localSummary.value = null
            },
        )
    }

    watch(
        () => options.schema.value.name,
        () => {
            cancelActiveScan()
            listSeq++
            listController?.abort()
            listController = null
            for (const controller of mutationControllers) {
                controller.abort()
            }
            mutationControllers.clear()
            isLoading.value = false
            isScanning.value = false
            scanProgress.value = null
            localSummary.value = null
            rules.value = []
            issues.value = []
            issuesMeta.value = null
            clusters.value = []
            error.value = null
            lastParams = {}
            activeTab.value = resolveInitialTab()
        },
    )

    function clearPollTimer(): void {
        if (pollTimer !== undefined) {
            clearTimeout(pollTimer)
            pollTimer = undefined
        }
    }

    function cancelActiveScan(): void {
        scanEpoch++
        clearPollTimer()
        scanStartController?.abort()
        scanStartController = null
        pollController?.abort()
        pollController = null
    }

    function recordError(err: unknown): string {
        const message = extractErrorMessage(err, options.schema.value, options.pluginTranslator)
        error.value = message
        options.onError?.(err instanceof Error ? err : new Error(message))
        return message
    }

    function applySummary(next: TableHygieneSummaryPayload): void {
        localSummary.value = next
        options.onSummaryUpdated?.(next)
    }

    function adjustSummaryForClusterToggle(
        cluster: DuplicateClusterItem,
        nextDismissed: boolean,
    ): void {
        const current = summary.value
        if (!current) {
            return
        }
        const delta = nextDismissed ? -1 : 1
        const rowsDelta = delta * cluster.members.length
        applySummary({
            ...current,
            duplicate_clusters_count: Math.max(0, current.duplicate_clusters_count + delta),
            duplicate_rows_count: Math.max(0, current.duplicate_rows_count + rowsDelta),
        })
    }

    function clearError(): void {
        error.value = null
    }

    async function fetchHygiene(params?: TableHygieneListParams): Promise<void> {
        if (!isEnabled.value) {
            return
        }
        const endpoint = options.endpoints.value.hygiene
        if (typeof endpoint !== 'string' || endpoint === '') {
            return
        }

        if (params !== undefined) {
            lastParams = { ...params }
        }
        const effectiveParams = lastParams

        listController?.abort()
        const controller = new AbortController()
        listController = controller
        const seq = ++listSeq

        isLoading.value = true
        error.value = null

        try {
            const search = new URLSearchParams()
            if (effectiveParams.tab !== undefined) {
                search.set('tab', effectiveParams.tab)
            }
            if (effectiveParams.severity !== undefined) {
                search.set('severity', effectiveParams.severity)
            }
            if (effectiveParams.rule !== undefined && effectiveParams.rule !== '') {
                search.set('rule', effectiveParams.rule)
            }
            if (effectiveParams.include_dismissed !== undefined) {
                search.set('include_dismissed', effectiveParams.include_dismissed ? '1' : '0')
            }
            if (
                effectiveParams.page !== undefined &&
                Number.isFinite(effectiveParams.page) &&
                effectiveParams.page >= 1
            ) {
                search.set('page', String(Math.floor(effectiveParams.page)))
            }
            if (
                effectiveParams.per_page !== undefined &&
                Number.isFinite(effectiveParams.per_page) &&
                effectiveParams.per_page >= 1
            ) {
                search.set('per_page', String(Math.floor(effectiveParams.per_page)))
            }

            const response = await options.httpClient.request<TableHygieneListResponse>({
                url: appendQueryParams(endpoint, search),
                method: 'GET',
                signal: controller.signal,
            })

            if (isDisposed || seq !== listSeq) {
                return
            }

            const payload = response.data
            applySummary(payload.summary)
            rules.value = payload.rules
            issues.value = payload.issues.data
            issuesMeta.value = {
                current_page: payload.issues.current_page,
                per_page: payload.issues.per_page,
                total: payload.issues.total,
                has_more: payload.issues.has_more,
            }
            clusters.value = payload.clusters
        } catch (err) {
            if (isDisposed || isAbortError(err) || seq !== listSeq) {
                return
            }
            recordError(err)
        } finally {
            if (!isDisposed && seq === listSeq) {
                listController = null
                isLoading.value = false
            }
        }
    }

    async function refresh(): Promise<void> {
        await fetchHygiene(lastParams)
    }

    function scheduleScanPoll(
        statusUrl: string,
        epoch: number,
        delayMs: number,
        attempt: number,
        consecutiveErrors = 0,
    ): void {
        clearPollTimer()
        pollTimer = setTimeout(async () => {
            if (isDisposed || epoch !== scanEpoch) {
                return
            }

            pollController?.abort()
            const controller = new AbortController()
            pollController = controller

            try {
                const response = await options.httpClient.request<TableHygieneScanStatusResponse>({
                    url: statusUrl,
                    method: 'GET',
                    signal: controller.signal,
                })

                if (isDisposed || epoch !== scanEpoch) {
                    return
                }

                const statusPayload = response.data
                scanProgress.value = {
                    scanId: statusPayload.scan_id,
                    status: statusPayload.status,
                    processedRows: statusPayload.processed_rows,
                    totalRows: statusPayload.total_rows,
                    error: statusPayload.error,
                }

                if (statusPayload.status === 'completed') {
                    clearPollTimer()
                    pollController = null
                    isScanning.value = false
                    if (statusPayload.summary !== null) {
                        applySummary(statusPayload.summary)
                    }
                    await fetchHygiene(lastParams)
                    return
                }

                if (statusPayload.status === 'failed') {
                    clearPollTimer()
                    pollController = null
                    isScanning.value = false
                    error.value =
                        statusPayload.error ||
                        translate(options.schema.value, options.pluginTranslator, 'errors.generic')
                    return
                }

                if (attempt + 1 >= maxPollAttempts) {
                    clearPollTimer()
                    pollController = null
                    isScanning.value = false
                    const timeoutMessage = translate(
                        options.schema.value,
                        options.pluginTranslator,
                        'errors.generic',
                    )
                    error.value = timeoutMessage
                    options.onError?.(new Error(timeoutMessage))
                    return
                }

                const nextDelay = Math.min(maxPollDelayMs, Math.round(delayMs * backoffFactor))
                scheduleScanPoll(statusUrl, epoch, nextDelay, attempt + 1, 0)
            } catch (err) {
                if (isDisposed || isAbortError(err) || epoch !== scanEpoch) {
                    return
                }
                const nextConsecutiveErrors = consecutiveErrors + 1
                if (
                    isTransientPollError(err) &&
                    nextConsecutiveErrors < DEFAULT_MAX_CONSECUTIVE_POLL_ERRORS &&
                    attempt + 1 < maxPollAttempts
                ) {
                    const nextDelay = Math.min(maxPollDelayMs, Math.round(delayMs * backoffFactor))
                    scheduleScanPoll(statusUrl, epoch, nextDelay, attempt + 1, nextConsecutiveErrors)
                    return
                }
                clearPollTimer()
                pollController = null
                isScanning.value = false
                recordError(err)
            }
        }, Math.max(MIN_POLL_DELAY_MS, delayMs))
    }

    async function triggerScan(scope: HygieneScanScope = 'all'): Promise<void> {
        if (!isEnabled.value) {
            return
        }
        const endpoint = options.endpoints.value.hygiene_scan
        if (typeof endpoint !== 'string' || endpoint === '') {
            return
        }

        cancelActiveScan()
        const epoch = scanEpoch
        const controller = new AbortController()
        scanStartController = controller

        isScanning.value = true
        scanProgress.value = null
        error.value = null

        try {
            const response = await options.httpClient.request<TableHygieneScanResponse>({
                url: endpoint,
                method: 'POST',
                idempotencyKey: generateIdempotencyKey(),
                body: { scope },
                signal: controller.signal,
            })

            if (isDisposed || epoch !== scanEpoch) {
                return
            }

            const data = response.data
            if (data.mode === 'sync') {
                applySummary(data.summary)
                scanStartController = null
                isScanning.value = false
                scanProgress.value = null
                await fetchHygiene(lastParams)
                return
            }

            const statusUrl = resolveSafeScanStatusUrl(endpoint, data.scan_id, data.status_url)
            if (statusUrl === null) {
                scanStartController = null
                isScanning.value = false
                const invalidMessage = translate(
                    options.schema.value,
                    options.pluginTranslator,
                    'errors.generic',
                )
                error.value = invalidMessage
                options.onError?.(new Error(invalidMessage))
                return
            }

            scanStartController = null
            scanProgress.value = {
                scanId: data.scan_id,
                status: 'queued',
                processedRows: 0,
                totalRows: 0,
                error: null,
            }
            scheduleScanPoll(statusUrl, epoch, initialPollDelayMs, 0)
        } catch (err) {
            if (isDisposed || isAbortError(err) || epoch !== scanEpoch) {
                return
            }
            scanStartController = null
            isScanning.value = false
            scanProgress.value = null
            recordError(err)
        }
    }

    async function dismissCluster(clusterKey: string, reason?: string): Promise<boolean> {
        if (!isEnabled.value || options.schema.value.hygiene?.can_dismiss_duplicates === false) {
            return false
        }
        const endpoint = options.endpoints.value.hygiene_duplicate_dismiss
        if (typeof endpoint !== 'string' || endpoint === '' || clusterKey.trim() === '') {
            return false
        }

        const controller = new AbortController()
        mutationControllers.add(controller)
        error.value = null

        try {
            const trimmedReason =
                typeof reason === 'string' && reason.trim() !== ''
                    ? reason.trim().slice(0, MAX_DISMISS_REASON_LENGTH)
                    : undefined

            const response = await options.httpClient.request<TableHygieneDismissResponse>({
                url: buildHygieneDuplicateDismissUrl(endpoint, clusterKey),
                method: 'POST',
                idempotencyKey: generateIdempotencyKey(),
                body: trimmedReason !== undefined ? { reason: trimmedReason } : {},
                signal: controller.signal,
            })

            if (isDisposed) {
                return false
            }

            const existing = clusters.value.find((item) => item.cluster_key === clusterKey)
            clusters.value = clusters.value.map((item) =>
                item.cluster_key === clusterKey
                    ? {
                          ...item,
                          dismissed: true,
                          dismissed_at: response.data.dismissed_at,
                      }
                    : item,
            )
            if (existing && !existing.dismissed) {
                adjustSummaryForClusterToggle(existing, true)
            }
            return true
        } catch (err) {
            if (isDisposed || isAbortError(err)) {
                return false
            }
            recordError(err)
            return false
        } finally {
            mutationControllers.delete(controller)
        }
    }

    async function restoreCluster(clusterKey: string): Promise<boolean> {
        if (!isEnabled.value || options.schema.value.hygiene?.can_dismiss_duplicates === false) {
            return false
        }
        const endpoint = options.endpoints.value.hygiene_duplicate_dismiss
        if (typeof endpoint !== 'string' || endpoint === '' || clusterKey.trim() === '') {
            return false
        }

        const controller = new AbortController()
        mutationControllers.add(controller)
        error.value = null

        try {
            await options.httpClient.request<TableHygieneRestoreResponse>({
                url: buildHygieneDuplicateDismissUrl(endpoint, clusterKey),
                method: 'DELETE',
                idempotencyKey: generateIdempotencyKey(),
                signal: controller.signal,
            })

            if (isDisposed) {
                return false
            }

            const existing = clusters.value.find((item) => item.cluster_key === clusterKey)
            clusters.value = clusters.value.map((item) =>
                item.cluster_key === clusterKey
                    ? {
                          ...item,
                          dismissed: false,
                          dismissed_at: null,
                      }
                    : item,
            )
            if (existing && existing.dismissed) {
                adjustSummaryForClusterToggle(existing, false)
            }
            return true
        } catch (err) {
            if (isDisposed || isAbortError(err)) {
                return false
            }
            recordError(err)
            return false
        } finally {
            mutationControllers.delete(controller)
        }
    }

    async function openDrawer(tab?: HygieneTab): Promise<void> {
        if (!isEnabled.value) {
            return
        }
        if (tab !== undefined) {
            activeTab.value = tab
        } else if (activeTab.value === 'all') {
            activeTab.value = resolveInitialTab()
        }
        isDrawerOpen.value = true
        await fetchHygiene({ tab: activeTab.value, page: 1 })
    }

    function closeDrawer(): void {
        isDrawerOpen.value = false
    }

    onScopeDispose(() => {
        isDisposed = true
        cancelActiveScan()
        listController?.abort()
        listController = null
        for (const controller of mutationControllers) {
            controller.abort()
        }
        mutationControllers.clear()
    })

    return {
        isEnabled,
        isDrawerOpen: isDrawerOpen as Readonly<Ref<boolean>>,
        activeTab,
        summary,
        rules: rules as Readonly<Ref<readonly HygieneRuleSummaryItem[]>>,
        issues: issues as Readonly<Ref<readonly HygieneIssueItem[]>>,
        issuesMeta: issuesMeta as Readonly<Ref<Omit<HygieneIssuesPagePayload, 'data'> | null>>,
        clusters: clusters as Readonly<Ref<readonly DuplicateClusterItem[]>>,
        isLoading: isLoading as Readonly<Ref<boolean>>,
        isScanning: isScanning as Readonly<Ref<boolean>>,
        scanProgress: scanProgress as Readonly<Ref<TableHygieneScanProgress | null>>,
        error: error as Readonly<Ref<string | null>>,
        openDrawer,
        closeDrawer,
        fetchHygiene,
        refresh,
        triggerScan,
        dismissCluster,
        restoreCluster,
        clearError,
    }
}

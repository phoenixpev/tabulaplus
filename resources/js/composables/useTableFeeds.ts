import { computed, onScopeDispose, shallowRef, toValue, type MaybeRefOrGetter, type Ref } from 'vue'
import { resolveHttpErrorMessage } from '../formatters'
import { generateIdempotencyKey, TableHttpError } from '../transports/types'
import { isAbortError } from '../utils/http'
import type { TabulaTranslator } from '../types/components'
import type { FeedFormat, TableSchema } from '../types/schema'
import type { TableHttpClient } from '../types/transport'
import type {
    FeedCreatePayload,
    FeedCreateResponse,
    FeedListResponse,
    FeedRevokeResponse,
    FeedSubscriptionItem,
    TableEndpoints,
} from '../types/wire'

const ASCII_CONTROL_CHARS = /[\u0000-\u001F\u007F]/g
const ALLOWED_FEED_PROTOCOLS = new Set(['http:', 'https:', 'webcal:'])

/**
 * Sanitizes a feed subscription URL so only `http://`, `https://`, `webcal://`,
 * or root-relative `/...` paths (excluding protocol-relative `//...`) are permitted.
 */
export function sanitizeFeedUrl(url: string | null | undefined): string {
    if (typeof url !== 'string') {
        return ''
    }

    const cleaned = url.replace(ASCII_CONTROL_CHARS, '').trim()
    if (
        cleaned === '' ||
        cleaned.startsWith('//') ||
        cleaned.startsWith('/\\') ||
        cleaned.startsWith('\\')
    ) {
        return ''
    }

    if (cleaned.startsWith('/')) {
        return cleaned
    }

    try {
        const parsed = new URL(cleaned)
        if (!ALLOWED_FEED_PROTOCOLS.has(parsed.protocol)) {
            return ''
        }
        if (!cleaned.toLowerCase().startsWith(`${parsed.protocol}//`)) {
            return ''
        }
        return cleaned
    } catch {
        return ''
    }
}

/**
 * Safely appends `/{feedId}` to a feeds management endpoint URL while preserving query parameters.
 */
export function buildFeedItemUrl(baseEndpoint: string, feedId: string): string {
    const queryIndex = baseEndpoint.indexOf('?')
    const basePath = queryIndex >= 0 ? baseEndpoint.slice(0, queryIndex) : baseEndpoint
    const query = queryIndex >= 0 ? baseEndpoint.slice(queryIndex) : ''
    const trimmedBase = basePath.endsWith('/') ? basePath.slice(0, -1) : basePath
    return `${trimmedBase}/${encodeURIComponent(feedId)}${query}`
}

export interface CreatedFeedSecret {
    feedId: string
    name: string
    format: FeedFormat
    feedUrl: string
    webcalUrl: string | null
}

export interface UseTableFeedsOptions {
    endpoints: MaybeRefOrGetter<TableEndpoints>
    schema?: MaybeRefOrGetter<TableSchema> | undefined
    httpClient: MaybeRefOrGetter<TableHttpClient>
    pluginTranslator?: TabulaTranslator | undefined
    onError?: ((error: Error) => void) | undefined
}

export interface UseTableFeedsReturn {
    feeds: Readonly<Ref<readonly FeedSubscriptionItem[]>>
    isLoading: Readonly<Ref<boolean>>
    isCreating: Readonly<Ref<boolean>>
    revokingId: Readonly<Ref<string | null>>
    revokingIds: Readonly<Ref<ReadonlySet<string>>>
    error: Readonly<Ref<string | null>>
    fieldErrors: Readonly<Ref<Record<string, string[]>>>
    lastCreated: Readonly<Ref<CreatedFeedSecret | null>>
    fetchFeeds: () => Promise<readonly FeedSubscriptionItem[] | null>
    createFeed: (payload: FeedCreatePayload) => Promise<CreatedFeedSecret | null>
    revokeFeed: (feedId: string) => Promise<boolean>
    clearLastCreated: () => void
    clearError: () => void
}

function extractFirstErrorMessage(
    err: unknown,
    schema: TableSchema | null | undefined,
    pluginTranslator?: TabulaTranslator,
): string {
    if (err instanceof TableHttpError && err.status === 422) {
        const firstFieldError = Object.values(err.errors)
            .flat()
            .find((msg) => typeof msg === 'string' && msg.trim() !== '')
        if (firstFieldError) {
            return firstFieldError
        }
    }
    return resolveHttpErrorMessage(err, schema, pluginTranslator, 'errors.generic')
}

export function useTableFeeds(options: UseTableFeedsOptions): UseTableFeedsReturn {
    const feeds = shallowRef<readonly FeedSubscriptionItem[]>([])
    const isLoading = shallowRef(false)
    const isCreating = shallowRef(false)
    const revokingIds = shallowRef<ReadonlySet<string>>(new Set())
    const revokingId = computed<string | null>(() => {
        for (const id of revokingIds.value) {
            return id
        }
        return null
    })
    const error = shallowRef<string | null>(null)
    const fieldErrors = shallowRef<Record<string, string[]>>({})
    const lastCreated = shallowRef<CreatedFeedSecret | null>(null)

    let disposed = false
    let fetchSeq = 0
    let fetchController: AbortController | null = null
    const mutationControllers = new Set<AbortController>()

    function clearError(): void {
        error.value = null
        fieldErrors.value = {}
    }

    function clearLastCreated(): void {
        lastCreated.value = null
    }

    function recordError(err: unknown): void {
        const errObj = err instanceof Error ? err : new Error(String(err))
        error.value = extractFirstErrorMessage(
            err,
            options.schema ? toValue(options.schema) : null,
            options.pluginTranslator,
        )
        fieldErrors.value =
            err instanceof TableHttpError && err.status === 422 ? { ...err.errors } : {}
        options.onError?.(errObj)
    }

    async function fetchFeeds(): Promise<readonly FeedSubscriptionItem[] | null> {
        const endpoint = toValue(options.endpoints).feeds
        if (!endpoint) {
            const err = new Error('Table feeds endpoint is not configured.')
            error.value = resolveHttpErrorMessage(
                err,
                options.schema ? toValue(options.schema) : null,
                options.pluginTranslator,
                'errors.generic',
            )
            options.onError?.(err)
            return null
        }

        if (fetchController !== null) {
            fetchController.abort()
            fetchController = null
        }

        const controller = new AbortController()
        fetchController = controller
        const seq = ++fetchSeq

        isLoading.value = true
        clearError()

        try {
            const response = await toValue(options.httpClient).request<FeedListResponse>({
                url: endpoint,
                method: 'GET',
                signal: controller.signal,
            })

            if (disposed || seq !== fetchSeq) {
                return null
            }

            const list = Array.isArray(response.data?.feeds) ? response.data.feeds : []
            feeds.value = list
            return list
        } catch (err) {
            if (disposed || seq !== fetchSeq || isAbortError(err)) {
                return null
            }
            recordError(err)
            return null
        } finally {
            if (fetchController === controller) {
                fetchController = null
            }
            if (!disposed && seq === fetchSeq) {
                isLoading.value = false
            }
        }
    }

    async function createFeed(payload: FeedCreatePayload): Promise<CreatedFeedSecret | null> {
        if (isCreating.value) {
            return null
        }
        const endpoint = toValue(options.endpoints).feeds
        if (!endpoint) {
            const err = new Error('Table feeds endpoint is not configured.')
            recordError(err)
            return null
        }

        const controller = new AbortController()
        mutationControllers.add(controller)
        isCreating.value = true
        clearError()

        try {
            const response = await toValue(options.httpClient).request<FeedCreateResponse>({
                url: endpoint,
                method: 'POST',
                body: payload,
                idempotencyKey: generateIdempotencyKey(),
                signal: controller.signal,
            })

            if (disposed) {
                return null
            }

            const item = response.data.feed
            feeds.value = [item, ...feeds.value.filter((existing) => existing.id !== item.id)]

            const safeFeedUrl = sanitizeFeedUrl(response.data.feed_url)
            const rawWebcal = sanitizeFeedUrl(response.data.webcal_url)
            const safeWebcalUrl =
                rawWebcal !== '' && rawWebcal.toLowerCase().startsWith('webcal://')
                    ? rawWebcal
                    : null

            if (safeFeedUrl === '') {
                lastCreated.value = null
                return null
            }

            const created: CreatedFeedSecret = {
                feedId: item.id,
                name: item.name,
                format: item.format,
                feedUrl: safeFeedUrl,
                webcalUrl: safeWebcalUrl,
            }
            lastCreated.value = created
            return created
        } catch (err) {
            if (disposed || isAbortError(err)) {
                return null
            }
            recordError(err)
            return null
        } finally {
            mutationControllers.delete(controller)
            if (!disposed) {
                isCreating.value = false
            }
        }
    }

    async function revokeFeed(feedId: string): Promise<boolean> {
        if (revokingIds.value.has(feedId)) {
            return false
        }
        const endpoint = toValue(options.endpoints).feeds
        if (!endpoint) {
            const err = new Error('Table feeds endpoint is not configured.')
            recordError(err)
            return false
        }

        const controller = new AbortController()
        mutationControllers.add(controller)
        const nextRevoking = new Set(revokingIds.value)
        nextRevoking.add(feedId)
        revokingIds.value = nextRevoking
        clearError()

        try {
            const response = await toValue(options.httpClient).request<FeedRevokeResponse>({
                url: buildFeedItemUrl(endpoint, feedId),
                method: 'DELETE',
                idempotencyKey: generateIdempotencyKey(),
                signal: controller.signal,
            })

            if (disposed) {
                return false
            }

            const revokedAt = response.data?.revoked_at ?? new Date().toISOString()
            feeds.value = feeds.value.map((item) =>
                item.id === feedId
                    ? { ...item, status: 'revoked', revoked_at: revokedAt }
                    : item,
            )

            if (lastCreated.value?.feedId === feedId) {
                lastCreated.value = null
            }

            return true
        } catch (err) {
            if (disposed || isAbortError(err)) {
                return false
            }
            recordError(err)
            return false
        } finally {
            mutationControllers.delete(controller)
            if (!disposed) {
                const nextDone = new Set(revokingIds.value)
                nextDone.delete(feedId)
                revokingIds.value = nextDone
            }
        }
    }

    onScopeDispose(() => {
        disposed = true
        fetchSeq++
        if (fetchController !== null) {
            fetchController.abort()
            fetchController = null
        }
        for (const controller of mutationControllers) {
            controller.abort()
        }
        mutationControllers.clear()
        revokingIds.value = new Set()
        lastCreated.value = null
    })

    return {
        feeds: feeds as Readonly<Ref<readonly FeedSubscriptionItem[]>>,
        isLoading: isLoading as Readonly<Ref<boolean>>,
        isCreating: isCreating as Readonly<Ref<boolean>>,
        revokingId: revokingId as Readonly<Ref<string | null>>,
        revokingIds: revokingIds as Readonly<Ref<ReadonlySet<string>>>,
        error: error as Readonly<Ref<string | null>>,
        fieldErrors: fieldErrors as Readonly<Ref<Record<string, string[]>>>,
        lastCreated: lastCreated as Readonly<Ref<CreatedFeedSecret | null>>,
        fetchFeeds,
        createFeed,
        revokeFeed,
        clearLastCreated,
        clearError,
    }
}

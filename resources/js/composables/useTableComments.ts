import { computed, getCurrentScope, onScopeDispose, shallowRef, watch, type ComputedRef, type Ref } from 'vue'
import { resolveHttpErrorMessage } from '../formatters'
import { buildRowDetailsUrl, generateIdempotencyKey, TableHttpError } from '../transports/types'
import { isAbortError } from '../utils/http'
import type {
    ActiveCommentPopoverState,
    CommentPopoverAnchorRect,
    CommentsStatusFilter,
    CreateCommentInput,
    TabulaTranslator,
    UseTableCommentsReturn,
} from '../types/components'
import type { TableCommentsSchema, TableSchema } from '../types/schema'
import type { TableHttpClient, WriteRequestOptions } from '../types/transport'
import type {
    CommentItem,
    CommentMutationResponse,
    CommentThreadsResponse,
    DeleteCommentResponse,
    MarkCommentsReadResponse,
    MentionCandidateItem,
    MentionCandidatesResponse,
    RowCommentsSummary,
    SetOperationPayload,
    TableEndpoints,
    TableRow,
} from '../types/wire'

export interface UseTableCommentsOptions<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    schema: ComputedRef<TableSchema> | Readonly<Ref<TableSchema>>
    endpoints: ComputedRef<TableEndpoints> | Readonly<Ref<TableEndpoints>>
    httpClient: TableHttpClient
    mutateSet: <TResponse = unknown>(
        payload: SetOperationPayload,
        options?: WriteRequestOptions,
    ) => Promise<TResponse>
    findRow?: ((rowKey: string) => TableRow<TCells> | undefined) | undefined
    patchRow?: ((rowKey: string, nextRow: TableRow<TCells>) => void) | undefined
    registerActiveOverlay?: ((id: string, isOpen: boolean) => void) | undefined
    pluginTranslator?: TabulaTranslator | undefined
    onError?: ((error: Error) => void) | undefined
}

function appendQueryParams(baseUrl: string, params: URLSearchParams): string {
    const query = params.toString()
    if (query === '') {
        return baseUrl
    }
    const separator = baseUrl.includes('?') ? '&' : '?'
    return `${baseUrl}${separator}${query}`
}

function hasBoundingClientRect(
    anchor: HTMLElement | CommentPopoverAnchorRect,
): anchor is HTMLElement {
    return 'getBoundingClientRect' in anchor && typeof anchor.getBoundingClientRect === 'function'
}

function resolveAnchorRect(anchor: HTMLElement | CommentPopoverAnchorRect): CommentPopoverAnchorRect {
    if (hasBoundingClientRect(anchor)) {
        const rect = anchor.getBoundingClientRect()
        return {
            top: rect.top,
            left: rect.left,
            width: rect.width,
            height: rect.height,
        }
    }
    return {
        top: anchor.top,
        left: anchor.left,
        width: anchor.width,
        height: anchor.height,
    }
}

function extractCommentError(
    err: unknown,
    schema?: TableSchema | null,
    pluginTranslator?: TabulaTranslator,
): {
    message: string
    fieldErrors: Record<string, string[]>
} {
    if (err instanceof TableHttpError) {
        const firstField = Object.values(err.errors)
            .flat()
            .find((msg) => typeof msg === 'string' && msg.trim() !== '')
        return {
            message: firstField ?? resolveHttpErrorMessage(err, schema, pluginTranslator, 'errors.generic'),
            fieldErrors: err.errors,
        }
    }
    return {
        message: resolveHttpErrorMessage(err, schema, pluginTranslator, 'errors.generic'),
        fieldErrors: {},
    }
}

export function useTableComments<
    TCells extends Record<string, unknown> = Record<string, unknown>,
>(options: UseTableCommentsOptions<TCells>): UseTableCommentsReturn {
    const isEnabled = computed<boolean>(() =>
        Boolean(options.schema.value.capabilities.comments && options.schema.value.comments?.enabled),
    )

    const config = computed<TableCommentsSchema | null>(() =>
        isEnabled.value ? (options.schema.value.comments ?? null) : null,
    )

    const activeDrawerRowKey = shallowRef<string | null>(null)
    const activeColumnFilter = shallowRef<string | null>(null)
    const activeStatusFilter = shallowRef<CommentsStatusFilter>('all')
    const activePopover = shallowRef<ActiveCommentPopoverState | null>(null)
    const threads = shallowRef<readonly CommentItem[]>([])
    const nextCursor = shallowRef<string | null>(null)
    const hasMore = shallowRef(false)
    const isLoading = shallowRef(false)
    const isLoadingMore = shallowRef(false)
    const isSubmitting = shallowRef(false)
    const error = shallowRef<string | null>(null)
    const fieldErrors = shallowRef<Record<string, string[]>>({})

    let threadsController: AbortController | null = null
    let mentionsController: AbortController | null = null
    let threadsSeq = 0
    let mentionsSeq = 0
    let viewSessionSeq = 0
    let inFlightMutations = 0

    function abortThreads(): void {
        if (threadsController !== null) {
            threadsController.abort()
            threadsController = null
        }
    }

    function abortMentions(): void {
        if (mentionsController !== null) {
            mentionsController.abort()
            mentionsController = null
        }
    }

    function clearError(): void {
        error.value = null
        fieldErrors.value = {}
    }

    function captureError(err: unknown): void {
        const parsed = extractCommentError(err, options.schema.value, options.pluginTranslator)
        error.value = parsed.message
        fieldErrors.value = parsed.fieldErrors
        options.onError?.(err instanceof Error ? err : new Error(parsed.message))
    }

    function patchRowCommentsSummary(
        rowKey: string,
        summary: RowCommentsSummary | null,
    ): void {
        const existing = options.findRow?.(rowKey)
        if (!existing || !options.patchRow) {
            return
        }
        if (summary === null) {
            const { _comments: _removed, ...rest } = existing
            options.patchRow(rowKey, rest as TableRow<TCells>)
            return
        }
        options.patchRow(rowKey, {
            ...existing,
            _comments: summary,
        })
    }

    function matchesActiveFilters(comment: CommentItem): boolean {
        if (comment.parent_id !== null) {
            return true
        }
        const colFilter = activeColumnFilter.value
        if (colFilter === '__row__') {
            if (comment.column_key !== null) {
                return false
            }
        } else if (colFilter !== null && comment.column_key !== colFilter) {
            return false
        }

        const statusFilter = activeStatusFilter.value
        if (statusFilter === 'unresolved') {
            return !comment.is_resolved
        }
        if (statusFilter === 'resolved') {
            return comment.is_resolved
        }
        return true
    }

    function insertCreatedComment(comment: CommentItem): void {
        if (comment.parent_id !== null) {
            threads.value = threads.value.map((thread) => {
                if (thread.id !== comment.parent_id) {
                    return thread
                }
                if (thread.replies.some((reply) => reply.id === comment.id)) {
                    return thread
                }
                return {
                    ...thread,
                    replies: [...thread.replies, comment],
                }
            })
            return
        }

        if (!matchesActiveFilters(comment)) {
            return
        }
        if (threads.value.some((thread) => thread.id === comment.id)) {
            return
        }
        threads.value = [...threads.value, comment]
    }

    function replaceComment(updated: CommentItem): void {
        if (updated.parent_id === null) {
            if (!matchesActiveFilters(updated)) {
                threads.value = threads.value.filter((thread) => thread.id !== updated.id)
                return
            }
            let replaced = false
            const next = threads.value.map((thread) => {
                if (thread.id !== updated.id) {
                    return thread
                }
                replaced = true
                return {
                    ...updated,
                    replies:
                        updated.replies.length > 0 || thread.replies.length === 0
                            ? updated.replies
                            : thread.replies,
                }
            })
            threads.value = replaced ? next : [...next, updated]
            return
        }

        threads.value = threads.value.map((thread) => {
            if (thread.id !== updated.parent_id) {
                return thread
            }
            return {
                ...thread,
                replies: thread.replies.map((reply) => (reply.id === updated.id ? updated : reply)),
            }
        })
    }

    function removeComment(commentId: string): void {
        if (threads.value.some((thread) => thread.id === commentId)) {
            threads.value = threads.value.filter((thread) => thread.id !== commentId)
            return
        }
        threads.value = threads.value.map((thread) => {
            if (!thread.replies.some((reply) => reply.id === commentId)) {
                return thread
            }
            return {
                ...thread,
                replies: thread.replies.filter((reply) => reply.id !== commentId),
            }
        })
    }

    async function fetchThreads(fetchOptions: {
        rowKey: string
        columnKey: string | null
        status: CommentsStatusFilter
        cursor?: string | null
        markRead?: boolean
        append?: boolean
    }): Promise<void> {
        const template = options.endpoints.value.comments
        if (!isEnabled.value || !template) {
            return
        }

        abortThreads()
        const controller = new AbortController()
        threadsController = controller
        const seq = ++threadsSeq

        clearError()
        if (fetchOptions.append) {
            isLoadingMore.value = true
        } else {
            isLoading.value = true
        }

        try {
            const base = buildRowDetailsUrl(template, fetchOptions.rowKey)
            const params = new URLSearchParams()
            if (fetchOptions.columnKey !== null && fetchOptions.columnKey !== '') {
                params.set('column_key', fetchOptions.columnKey)
            }
            if (fetchOptions.status !== 'all') {
                params.set('status', fetchOptions.status)
            }
            if (fetchOptions.cursor !== null && fetchOptions.cursor !== undefined && fetchOptions.cursor !== '') {
                params.set('cursor', fetchOptions.cursor)
            }
            if (fetchOptions.markRead === true) {
                params.set('mark_read', '1')
            }

            const response = await options.httpClient.request<CommentThreadsResponse>({
                url: appendQueryParams(base, params),
                method: 'GET',
                signal: controller.signal,
            })

            if (seq !== threadsSeq || controller.signal.aborted) {
                return
            }

            const data = response.data
            const incomingThreads = Array.isArray(data.threads) ? data.threads : []
            if (fetchOptions.append) {
                const seenIds = new Set(threads.value.map((item) => item.id))
                const merged = [...threads.value]
                for (const item of incomingThreads) {
                    if (!seenIds.has(item.id)) {
                        seenIds.add(item.id)
                        merged.push(item)
                    }
                }
                threads.value = merged
            } else {
                threads.value = incomingThreads
            }
            nextCursor.value = data.next_cursor ?? null
            hasMore.value = Boolean(data.has_more)
            patchRowCommentsSummary(fetchOptions.rowKey, data.row_summary ?? null)
        } catch (err) {
            if (isAbortError(err) || seq !== threadsSeq) {
                return
            }
            captureError(err)
        } finally {
            if (threadsController === controller) {
                threadsController = null
            }
            if (seq === threadsSeq) {
                isLoading.value = false
                isLoadingMore.value = false
            }
        }
    }

    function activeRowKey(): string | null {
        return activeDrawerRowKey.value ?? activePopover.value?.rowKey ?? null
    }

    async function openRowComments(rowKey: string, columnKey: string | null = null): Promise<void> {
        if (!isEnabled.value || !options.endpoints.value.comments || rowKey === '') {
            return
        }
        viewSessionSeq++
        activePopover.value = null
        activeDrawerRowKey.value = rowKey
        activeColumnFilter.value = columnKey
        activeStatusFilter.value = 'all'
        threads.value = []
        nextCursor.value = null
        hasMore.value = false

        await fetchThreads({
            rowKey,
            columnKey,
            status: 'all',
            markRead: Boolean(config.value?.track_unread),
        })
    }

    async function openCellPopover(
        rowKey: string,
        columnKey: string,
        anchorEl: HTMLElement | CommentPopoverAnchorRect,
    ): Promise<void> {
        const cfg = config.value
        if (
            !isEnabled.value ||
            !cfg ||
            !cfg.allow_cell_comments ||
            !cfg.commentable_columns.includes(columnKey) ||
            !options.endpoints.value.comments ||
            rowKey === ''
        ) {
            return
        }

        viewSessionSeq++
        activeDrawerRowKey.value = null
        activePopover.value = {
            rowKey,
            columnKey,
            anchorRect: resolveAnchorRect(anchorEl),
        }
        activeColumnFilter.value = columnKey
        activeStatusFilter.value = 'all'
        threads.value = []
        nextCursor.value = null
        hasMore.value = false

        await fetchThreads({
            rowKey,
            columnKey,
            status: 'all',
            markRead: Boolean(cfg.track_unread),
        })
    }

    async function promotePopoverToDrawer(columnKey: string | null = null): Promise<void> {
        const currentPopover = activePopover.value
        if (!currentPopover) {
            return
        }
        viewSessionSeq++
        await openRowComments(currentPopover.rowKey, columnKey)
    }

    async function setColumnFilter(columnKey: string | null): Promise<void> {
        viewSessionSeq++
        activeColumnFilter.value = columnKey
        const rowKey = activeRowKey()
        if (!rowKey || !isEnabled.value) {
            return
        }
        await fetchThreads({
            rowKey,
            columnKey,
            status: activeStatusFilter.value,
        })
    }

    async function setStatusFilter(status: CommentsStatusFilter): Promise<void> {
        viewSessionSeq++
        activeStatusFilter.value = status
        const rowKey = activeRowKey()
        if (!rowKey || !isEnabled.value) {
            return
        }
        await fetchThreads({
            rowKey,
            columnKey: activeColumnFilter.value,
            status,
        })
    }

    async function loadMore(): Promise<void> {
        const rowKey = activeRowKey()
        if (
            !isEnabled.value ||
            !rowKey ||
            !hasMore.value ||
            !nextCursor.value ||
            isLoading.value ||
            isLoadingMore.value
        ) {
            return
        }
        await fetchThreads({
            rowKey,
            columnKey: activeColumnFilter.value,
            status: activeStatusFilter.value,
            cursor: nextCursor.value,
            append: true,
        })
    }

    async function refresh(): Promise<void> {
        const rowKey = activeRowKey()
        if (!rowKey || !isEnabled.value) {
            return
        }
        await fetchThreads({
            rowKey,
            columnKey: activeColumnFilter.value,
            status: activeStatusFilter.value,
        })
    }

    function closeComments(): void {
        viewSessionSeq++
        threadsSeq++
        mentionsSeq++
        abortThreads()
        abortMentions()
        activeDrawerRowKey.value = null
        activePopover.value = null
        activeColumnFilter.value = null
        activeStatusFilter.value = 'all'
        threads.value = []
        nextCursor.value = null
        hasMore.value = false
        isLoading.value = false
        isLoadingMore.value = false
        clearError()
    }

    async function runCommentMutation<TResult>(
        rowKey: string,
        task: (isCurrentView: () => boolean) => Promise<TResult>,
    ): Promise<TResult | null> {
        if (!isEnabled.value || !options.endpoints.value.set) {
            return null
        }
        const capturedSeq = viewSessionSeq
        const startedHeadless = activeRowKey() === null
        const isCurrentView = (): boolean =>
            capturedSeq === viewSessionSeq &&
            (activeRowKey() === rowKey || (startedHeadless && activeRowKey() === null))

        if (isCurrentView()) {
            clearError()
        }
        inFlightMutations++
        isSubmitting.value = true
        try {
            return await task(isCurrentView)
        } catch (err) {
            if (isCurrentView()) {
                captureError(err)
            }
            return null
        } finally {
            inFlightMutations = Math.max(0, inFlightMutations - 1)
            isSubmitting.value = inFlightMutations > 0
        }
    }

    async function createComment(input: CreateCommentInput): Promise<CommentItem | null> {
        if (!config.value?.can_create) {
            return null
        }
        return await runCommentMutation(input.rowKey, async (isCurrentView) => {
            const response = await options.mutateSet<CommentMutationResponse>(
                {
                    operation: 'create_comment',
                    row_key: input.rowKey,
                    column_key: input.columnKey ?? null,
                    parent_id: input.parentId ?? null,
                    body: input.body,
                    ...(input.mentionIds && input.mentionIds.length > 0
                        ? { mention_ids: [...input.mentionIds] }
                        : {}),
                },
                { idempotencyKey: generateIdempotencyKey() },
            )
            if (isCurrentView()) {
                insertCreatedComment(response.comment)
            }
            patchRowCommentsSummary(input.rowKey, response.row_summary)
            return response.comment
        })
    }

    async function updateComment(
        rowKey: string,
        commentId: string,
        body: string,
        mentionIds?: readonly string[],
    ): Promise<CommentItem | null> {
        return await runCommentMutation(rowKey, async (isCurrentView) => {
            const response = await options.mutateSet<CommentMutationResponse>(
                {
                    operation: 'update_comment',
                    row_key: rowKey,
                    comment_id: commentId,
                    body,
                    ...(mentionIds !== undefined ? { mention_ids: [...mentionIds] } : {}),
                },
                { idempotencyKey: generateIdempotencyKey() },
            )
            if (isCurrentView()) {
                replaceComment(response.comment)
            }
            patchRowCommentsSummary(rowKey, response.row_summary)
            return response.comment
        })
    }

    async function deleteComment(rowKey: string, commentId: string): Promise<boolean> {
        const result = await runCommentMutation(rowKey, async (isCurrentView) => {
            const response = await options.mutateSet<DeleteCommentResponse>(
                {
                    operation: 'delete_comment',
                    row_key: rowKey,
                    comment_id: commentId,
                },
                { idempotencyKey: generateIdempotencyKey() },
            )
            if (isCurrentView()) {
                removeComment(response.deleted_id || commentId)
            }
            patchRowCommentsSummary(rowKey, response.row_summary)
            return true
        })
        return result === true
    }

    async function setThreadResolved(
        rowKey: string,
        commentId: string,
        resolved: boolean,
    ): Promise<CommentItem | null> {
        if (!config.value?.allow_resolve) {
            return null
        }
        return await runCommentMutation(rowKey, async (isCurrentView) => {
            const response = await options.mutateSet<CommentMutationResponse>(
                {
                    operation: resolved ? 'resolve_comment' : 'reopen_comment',
                    row_key: rowKey,
                    comment_id: commentId,
                },
                { idempotencyKey: generateIdempotencyKey() },
            )
            if (isCurrentView()) {
                replaceComment(response.comment)
            }
            patchRowCommentsSummary(rowKey, response.row_summary)
            return response.comment
        })
    }

    async function resolveThread(rowKey: string, commentId: string): Promise<CommentItem | null> {
        return await setThreadResolved(rowKey, commentId, true)
    }

    async function reopenThread(rowKey: string, commentId: string): Promise<CommentItem | null> {
        return await setThreadResolved(rowKey, commentId, false)
    }

    async function markRowRead(rowKey: string): Promise<void> {
        if (!config.value?.track_unread) {
            return
        }
        await runCommentMutation(rowKey, async () => {
            const response = await options.mutateSet<MarkCommentsReadResponse>(
                {
                    operation: 'mark_comments_read',
                    row_key: rowKey,
                },
                { idempotencyKey: generateIdempotencyKey() },
            )
            patchRowCommentsSummary(rowKey, response.row_summary)
        })
    }

    async function searchMentionCandidates(
        rowKey: string,
        query: string,
        externalSignal?: AbortSignal,
    ): Promise<readonly MentionCandidateItem[]> {
        const endpoint = options.endpoints.value.comment_mentions
        if (!isEnabled.value || !config.value?.mentions_enabled || !endpoint || rowKey === '') {
            return []
        }
        if (externalSignal?.aborted) {
            return []
        }

        abortMentions()
        const controller = new AbortController()
        mentionsController = controller
        const seq = ++mentionsSeq

        const onExternalAbort = () => controller.abort()
        externalSignal?.addEventListener('abort', onExternalAbort, { once: true })

        try {
            const params = new URLSearchParams()
            params.set('row_key', rowKey)
            if (query !== '') {
                params.set('q', query.slice(0, 80))
            }

            const response = await options.httpClient.request<MentionCandidatesResponse>({
                url: appendQueryParams(endpoint, params),
                method: 'GET',
                signal: controller.signal,
            })

            if (seq !== mentionsSeq || controller.signal.aborted) {
                return []
            }
            return response.data.candidates
        } catch (err) {
            if (isAbortError(err) || seq !== mentionsSeq) {
                return []
            }
            return []
        } finally {
            externalSignal?.removeEventListener('abort', onExternalAbort)
            if (mentionsController === controller) {
                mentionsController = null
            }
        }
    }

    watch(
        () => activeDrawerRowKey.value !== null || activePopover.value !== null,
        (isOpen) => {
            options.registerActiveOverlay?.('comments', isOpen)
        },
        { flush: 'sync' },
    )

    watch(isEnabled, (enabled) => {
        if (!enabled) {
            closeComments()
        }
    })

    if (getCurrentScope() !== undefined) {
        onScopeDispose(() => {
            viewSessionSeq++
            threadsSeq++
            mentionsSeq++
            abortThreads()
            abortMentions()
            options.registerActiveOverlay?.('comments', false)
        })
    }

    return {
        isEnabled,
        config,
        activeDrawerRowKey: activeDrawerRowKey as Readonly<typeof activeDrawerRowKey>,
        activeColumnFilter: activeColumnFilter as Readonly<typeof activeColumnFilter>,
        activeStatusFilter: activeStatusFilter as Readonly<typeof activeStatusFilter>,
        activePopover: activePopover as Readonly<typeof activePopover>,
        threads: threads as Readonly<typeof threads>,
        nextCursor: nextCursor as Readonly<typeof nextCursor>,
        hasMore: hasMore as Readonly<typeof hasMore>,
        isLoading: isLoading as Readonly<typeof isLoading>,
        isLoadingMore: isLoadingMore as Readonly<typeof isLoadingMore>,
        isSubmitting: isSubmitting as Readonly<typeof isSubmitting>,
        error: error as Readonly<typeof error>,
        fieldErrors: fieldErrors as Readonly<typeof fieldErrors>,
        openRowComments,
        openCellPopover,
        promotePopoverToDrawer,
        setColumnFilter,
        setStatusFilter,
        loadMore,
        refresh,
        closeComments,
        createComment,
        updateComment,
        deleteComment,
        resolveThread,
        reopenThread,
        markRowRead,
        searchMentionCandidates,
        clearError,
    }
}

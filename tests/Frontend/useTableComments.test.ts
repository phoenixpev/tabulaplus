import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { TableHttpError, useServerTable } from '../../resources/js/headless'
import { createColumnSchema, createMockTransport, createTablePayload, createTableRow } from '../../resources/js/testing'
import type { TableHttpClient, TableHttpRequest, TableHttpResponse } from '../../resources/js/types/transport'
import type {
    CommentItem,
    CommentThreadsResponse,
    MentionCandidateItem,
    RowCommentsSummary,
} from '../../resources/js/types/wire'
import {
    applyMentionSelection,
    extractActiveMentionIds,
    extractMentionTrigger,
    getAuthorInitials,
    parseCommentSegments,
    sanitizeCommentAvatarUrl,
} from '../../resources/js/utils/commentMentions'

vi.mock('virtual:tabula-env', () => ({
    hasTanStackQuery: false,
    createTanStackQueryTransport: undefined,
}))

function createStubHttpClient(
    handler: (req: TableHttpRequest) => TableHttpResponse | Promise<TableHttpResponse>,
): {
    client: TableHttpClient
    calls: TableHttpRequest[]
} {
    const calls: TableHttpRequest[] = []
    const client: TableHttpClient = {
        async request<TResponse = unknown>(
            input: TableHttpRequest,
        ): Promise<TableHttpResponse<TResponse>> {
            calls.push(input)
            const response = await handler(input)
            return response as TableHttpResponse<TResponse>
        },
    }
    return { client, calls }
}

function makeComment(overrides: Partial<CommentItem> = {}): CommentItem {
    return {
        id: '01JCOMMENT1',
        column_key: null,
        column_label: null,
        parent_id: null,
        author: {
            id: '12',
            label: 'Alex Rivera',
            handle: 'alex',
            avatar_url: 'https://cdn.example.test/avatars/12.png',
        },
        body: 'Initial note',
        mentions: [],
        is_resolved: false,
        resolved_at: null,
        resolved_by: null,
        edited_at: null,
        created_at: '2026-12-09T14:20:00Z',
        can_edit: true,
        can_delete: true,
        can_resolve: true,
        replies: [],
        ...overrides,
    }
}

function makeCommentsPayload(overrides?: {
    enabled?: boolean
    trackUnread?: boolean
    summary?: RowCommentsSummary | null
    extraRows?: ReturnType<typeof createTableRow>[]
}) {
    const enabled = overrides?.enabled ?? true
    return createTablePayload({
        schema: {
            name: 'orders',
            capabilities: {
                comments: enabled,
                keyboard_navigation: true,
            },
            poll_interval_ms: 30_000,
            comments: enabled
                ? {
                      enabled: true,
                      allow_cell_comments: true,
                      allow_replies: true,
                      allow_resolve: true,
                      track_unread: overrides?.trackUnread ?? true,
                      mentions_enabled: true,
                      show_row_indicator: true,
                      show_cell_indicators: true,
                      can_create: true,
                      can_resolve: true,
                      can_moderate: false,
                      max_body_length: 2000,
                      max_mentions: 10,
                      edit_window_minutes: 15,
                      drawer_width: 'lg',
                      commentable_columns: ['total', 'status'],
                  }
                : null,
        },
        columns: [
            createColumnSchema({ key: 'id', label: 'ID' }),
            createColumnSchema({ key: 'total', label: 'Total' }),
            createColumnSchema({ key: 'status', label: 'Status' }),
            createColumnSchema({
                key: 'tax_id',
                label: 'Tax ID',
                component: { name: 'tabula:masked-text', props: {}, interactions: [] },
            }),
        ],
        rows: [
            createTableRow({
                _key: 'tb1_row1',
                cells: { id: 1, total: '$120.00', status: 'Pending', tax_id: '•••-••-1234' },
                ...(overrides?.summary !== undefined ? { _comments: overrides.summary } : {}),
            }),
            ...(overrides?.extraRows ?? []),
        ],
        endpoints: {
            comments: enabled ? '/tabula/orders/row/{rowKey}/comments' : null,
            comment_mentions: enabled ? '/tabula/orders/comments/mentions' : null,
        },
    })
}

function mountTableWithComments(
    payload: ReturnType<typeof createTablePayload>,
    httpHandler: (req: TableHttpRequest) => TableHttpResponse | Promise<TableHttpResponse> = async () => ({
        status: 200,
        data: {},
        headers: {},
    }),
) {
    const transport = createMockTransport()
    const { client, calls } = createStubHttpClient(httpHandler)
    let tableApi!: ReturnType<typeof useServerTable>

    const Host = defineComponent({
        setup() {
            tableApi = useServerTable(payload, {
                transport,
                httpClient: client,
                syncUrl: false,
            })
            return () => h('div')
        },
    })

    const wrapper = mount(Host)
    return { wrapper, transport, httpCalls: calls, tableApi }
}

describe('useTableComments headless composable', () => {
    it('stays completely idle with zero HTTP calls when comments are disabled', async () => {
        const { wrapper, transport, httpCalls, tableApi } = mountTableWithComments(
            makeCommentsPayload({ enabled: false }),
        )

        expect(tableApi.comments.isEnabled.value).toBe(false)
        expect(tableApi.comments.config.value).toBeNull()
        expect(httpCalls).toHaveLength(0)
        expect(transport.setCalls).toHaveLength(0)

        await tableApi.comments.openRowComments('tb1_row1')
        await tableApi.comments.openCellPopover('tb1_row1', 'total', {
            top: 0,
            left: 0,
            width: 50,
            height: 20,
        })
        const created = await tableApi.comments.createComment({
            rowKey: 'tb1_row1',
            body: 'Should not fire',
        })
        const updated = await tableApi.comments.updateComment('tb1_row1', 'c1', 'Edit')
        const deleted = await tableApi.comments.deleteComment('tb1_row1', 'c1')
        const resolved = await tableApi.comments.resolveThread('tb1_row1', 'c1')
        const reopened = await tableApi.comments.reopenThread('tb1_row1', 'c1')
        await tableApi.comments.markRowRead('tb1_row1')
        const candidates = await tableApi.comments.searchMentionCandidates('tb1_row1', 'maya')

        expect(created).toBeNull()
        expect(updated).toBeNull()
        expect(deleted).toBe(false)
        expect(resolved).toBeNull()
        expect(reopened).toBeNull()
        expect(candidates).toEqual([])
        expect(httpCalls).toHaveLength(0)
        expect(transport.setCalls).toHaveLength(0)
        expect(tableApi.comments.activeDrawerRowKey.value).toBeNull()

        wrapper.unmount()
    })

    it('loads row threads with mark_read=1, patches row._comments in place without table refetch, and pauses polling', async () => {
        const initialSummary: RowCommentsSummary = {
            total: 2,
            unresolved: 1,
            resolved: 1,
            unread: true,
            row_unresolved: 1,
        }
        const updatedSummary: RowCommentsSummary = {
            ...initialSummary,
            unread: false,
        }

        const responsePayload: CommentThreadsResponse = {
            row_key: 'tb1_row1',
            threads: [makeComment({ id: 'c_1', body: 'Row note' })],
            next_cursor: 'cur_2',
            has_more: true,
            row_summary: updatedSummary,
        }

        const { wrapper, transport, httpCalls, tableApi } = mountTableWithComments(
            makeCommentsPayload({ enabled: true, trackUnread: true, summary: initialSummary }),
            async () => ({
                status: 200,
                data: responsePayload,
                headers: {},
            }),
        )

        expect(tableApi.isPollingPaused.value).toBe(false)

        await tableApi.comments.openRowComments('tb1_row1')

        expect(httpCalls).toHaveLength(1)
        expect(httpCalls[0]?.method).toBe('GET')
        expect(httpCalls[0]?.url).toContain('/tabula/orders/row/tb1_row1/comments')
        expect(httpCalls[0]?.url).toContain('mark_read=1')
        expect(transport.getCalls).toHaveLength(0)
        expect(transport.refreshCalls).toHaveLength(0)

        expect(tableApi.comments.activeDrawerRowKey.value).toBe('tb1_row1')
        expect(tableApi.comments.threads.value).toHaveLength(1)
        expect(tableApi.comments.hasMore.value).toBe(true)
        expect(tableApi.comments.nextCursor.value).toBe('cur_2')
        expect(tableApi.rows.value[0]?._comments?.unread).toBe(false)
        expect(tableApi.isPollingPaused.value).toBe(true)

        tableApi.comments.closeComments()
        expect(tableApi.isPollingPaused.value).toBe(false)
        expect(tableApi.comments.activeDrawerRowKey.value).toBeNull()

        wrapper.unmount()
    })

    it('rejects un-commentable columns on openCellPopover and promotes valid cell popovers to drawer', async () => {
        const page2: CommentThreadsResponse = {
            row_key: 'tb1_row1',
            threads: [makeComment({ id: 'c_cell', column_key: 'total', column_label: 'Total' })],
            next_cursor: null,
            has_more: false,
            row_summary: {
                total: 1,
                unresolved: 1,
                resolved: 0,
                unread: false,
                row_unresolved: 0,
                cells: {
                    total: { total: 1, unresolved: 1, resolved: 0, unread: false },
                },
            },
        }

        const { wrapper, httpCalls, tableApi } = mountTableWithComments(
            makeCommentsPayload({ enabled: true }),
            async () => ({ status: 200, data: page2, headers: {} }),
        )

        // Blocked/guarded column not in commentable_columns
        await tableApi.comments.openCellPopover('tb1_row1', 'tax_id', {
            top: 10,
            left: 20,
            width: 80,
            height: 24,
        })
        expect(tableApi.comments.activePopover.value).toBeNull()
        expect(httpCalls).toHaveLength(0)

        // Commentable column opens popover
        await tableApi.comments.openCellPopover('tb1_row1', 'total', {
            top: 40,
            left: 120,
            width: 90,
            height: 30,
        })
        expect(tableApi.comments.activePopover.value).toEqual({
            rowKey: 'tb1_row1',
            columnKey: 'total',
            anchorRect: { top: 40, left: 120, width: 90, height: 30 },
        })
        expect(httpCalls[0]?.url).toContain('column_key=total')

        await tableApi.comments.promotePopoverToDrawer(null)
        expect(tableApi.comments.activePopover.value).toBeNull()
        expect(tableApi.comments.activeDrawerRowKey.value).toBe('tb1_row1')
        expect(tableApi.comments.activeColumnFilter.value).toBeNull()
        expect(httpCalls).toHaveLength(2)

        wrapper.unmount()
    })

    it('executes all /set mutations with Idempotency-Key and syncs threads + row._comments via patchRow', async () => {
        const { wrapper, transport, tableApi } = mountTableWithComments(
            makeCommentsPayload({ enabled: true }),
            async () => ({
                status: 200,
                data: {
                    row_key: 'tb1_row1',
                    threads: [],
                    next_cursor: null,
                    has_more: false,
                    row_summary: null,
                },
                headers: {},
            }),
        )

        const rootComment = makeComment({ id: 'c_root', body: 'Verify tax exemption' })
        const replyComment = makeComment({
            id: 'c_reply',
            parent_id: 'c_root',
            body: 'Verified with CFO',
        })
        const updatedRoot = makeComment({
            id: 'c_root',
            body: 'Verify tax exemption @maya',
            edited_at: '2026-12-09T14:22:00Z',
            mentions: [{ actor_id: '42', handle: 'maya', label: 'Maya Lin' }],
        })
        const resolvedRoot = makeComment({
            ...updatedRoot,
            is_resolved: true,
            resolved_at: '2026-12-09T14:25:00Z',
            resolved_by: { id: '42', label: 'Maya Lin' },
        })
        const reopenedRoot = makeComment({
            ...resolvedRoot,
            is_resolved: false,
            resolved_at: null,
            resolved_by: null,
        })

        const summary1: RowCommentsSummary = {
            total: 1,
            unresolved: 1,
            resolved: 0,
            unread: false,
            row_unresolved: 1,
        }
        const summary2: RowCommentsSummary = {
            total: 2,
            unresolved: 1,
            resolved: 0,
            unread: false,
            row_unresolved: 1,
        }
        const summaryResolved: RowCommentsSummary = {
            total: 2,
            unresolved: 0,
            resolved: 1,
            unread: false,
            row_unresolved: 0,
        }

        await tableApi.comments.openRowComments('tb1_row1')

        // 1. create_comment (root)
        transport.enqueueSetResponse({ comment: rootComment, row_summary: summary1 })
        const created = await tableApi.comments.createComment({
            rowKey: 'tb1_row1',
            body: 'Verify tax exemption',
        })
        expect(created?.id).toBe('c_root')
        expect(tableApi.comments.threads.value).toHaveLength(1)
        expect(tableApi.rows.value[0]?._comments?.total).toBe(1)

        // 2. create_comment (reply)
        transport.enqueueSetResponse({ comment: replyComment, row_summary: summary2 })
        const reply = await tableApi.comments.createComment({
            rowKey: 'tb1_row1',
            parentId: 'c_root',
            body: 'Verified with CFO',
        })
        expect(reply?.parent_id).toBe('c_root')
        expect(tableApi.comments.threads.value[0]?.replies).toHaveLength(1)
        expect(tableApi.rows.value[0]?._comments?.total).toBe(2)

        // 3. update_comment
        transport.enqueueSetResponse({ comment: updatedRoot, row_summary: summary2 })
        const updated = await tableApi.comments.updateComment(
            'tb1_row1',
            'c_root',
            'Verify tax exemption @maya',
            ['42'],
        )
        expect(updated?.mentions).toHaveLength(1)
        expect(tableApi.comments.threads.value[0]?.replies).toHaveLength(1)

        // 4. resolve_comment & reopen_comment
        transport.enqueueSetResponse({ comment: resolvedRoot, row_summary: summaryResolved })
        const resolved = await tableApi.comments.resolveThread('tb1_row1', 'c_root')
        expect(resolved?.is_resolved).toBe(true)
        expect(tableApi.rows.value[0]?._comments?.unresolved).toBe(0)

        transport.enqueueSetResponse({ comment: reopenedRoot, row_summary: summary2 })
        const reopened = await tableApi.comments.reopenThread('tb1_row1', 'c_root')
        expect(reopened?.is_resolved).toBe(false)

        // 5. mark_comments_read
        transport.enqueueSetResponse({ row_summary: summary2 })
        await tableApi.comments.markRowRead('tb1_row1')

        // 6. delete_comment (last root -> row_summary === null strips _comments)
        transport.enqueueSetResponse({
            deleted_id: 'c_root',
            deleted_count: 2,
            row_summary: null,
        })
        const deleted = await tableApi.comments.deleteComment('tb1_row1', 'c_root')
        expect(deleted).toBe(true)
        expect(tableApi.comments.threads.value).toHaveLength(0)
        expect(tableApi.rows.value[0]?._comments).toBeUndefined()

        // Verify all 7 mutations sent an Idempotency-Key & ZERO table get/refresh happened
        expect(transport.setCalls).toHaveLength(7)
        for (const call of transport.setCalls) {
            expect(call.options?.idempotencyKey).toBeTruthy()
        }
        expect(transport.getCalls).toHaveLength(0)
        expect(transport.refreshCalls).toHaveLength(0)

        wrapper.unmount()
    })

    it('maps 422 TableHttpError payloads into error and fieldErrors cleanly', async () => {
        const { wrapper, transport, tableApi } = mountTableWithComments(
            makeCommentsPayload({ enabled: true }),
        )

        transport.enqueueSetResponse(
            new TableHttpError({
                message: 'The given data was invalid.',
                status: 422,
                errors: {
                    mention_ids: ['One or more mentioned users cannot access this table.'],
                },
            }),
        )

        const result = await tableApi.comments.createComment({
            rowKey: 'tb1_row1',
            body: 'Hello @outsider',
            mentionIds: ['999'],
        })

        expect(result).toBeNull()
        expect(tableApi.comments.error.value).toBe(
            'One or more mentioned users cannot access this table.',
        )
        expect(tableApi.comments.fieldErrors.value).toEqual({
            mention_ids: ['One or more mentioned users cannot access this table.'],
        })

        wrapper.unmount()
    })

    it('aborts superseded mention searches and discards late stale responses', async () => {
        const signals: AbortSignal[] = []
        let resolveFirst!: (val: TableHttpResponse<{ candidates: MentionCandidateItem[] }>) => void

        const { wrapper, httpCalls, tableApi } = mountTableWithComments(
            makeCommentsPayload({ enabled: true }),
            (req) => {
                if (req.signal) {
                    signals.push(req.signal)
                }
                if (req.url.includes('q=a') && !req.url.includes('q=ab')) {
                    return new Promise((resolve) => {
                        resolveFirst = resolve as (
                            val: TableHttpResponse<{ candidates: MentionCandidateItem[] }>,
                        ) => void
                    })
                }
                return Promise.resolve({
                    status: 200,
                    data: {
                        candidates: [
                            { id: '2', label: 'Abi Rao', handle: 'abi', avatar_url: null, subtitle: null },
                        ],
                    },
                    headers: {},
                })
            },
        )

        const firstPromise = tableApi.comments.searchMentionCandidates('tb1_row1', 'a')
        const secondPromise = tableApi.comments.searchMentionCandidates('tb1_row1', 'ab')

        expect(httpCalls).toHaveLength(2)
        expect(signals[0]?.aborted).toBe(true)
        expect(signals[1]?.aborted).toBe(false)

        // Resolve stale first request after second already fired
        resolveFirst({
            status: 200,
            data: {
                candidates: [
                    { id: '1', label: 'Alex', handle: 'alex', avatar_url: null, subtitle: null },
                ],
            },
            headers: {},
        })

        const [firstResult, secondResult] = await Promise.all([firstPromise, secondPromise])
        expect(firstResult).toEqual([])
        expect(secondResult).toHaveLength(1)
        expect(secondResult[0]?.handle).toBe('abi')

        wrapper.unmount()
    })

    it('loads additional pages on loadMore without duplicating existing threads', async () => {
        let callIdx = 0
        const { wrapper, tableApi } = mountTableWithComments(
            makeCommentsPayload({ enabled: true }),
            async () => {
                callIdx++
                if (callIdx === 1) {
                    return {
                        status: 200,
                        data: {
                            row_key: 'tb1_row1',
                            threads: [makeComment({ id: 'c_1' })],
                            next_cursor: 'cur_2',
                            has_more: true,
                            row_summary: null,
                        },
                        headers: {},
                    }
                }
                return {
                    status: 200,
                    data: {
                        row_key: 'tb1_row1',
                        threads: [makeComment({ id: 'c_1' }), makeComment({ id: 'c_2' })],
                        next_cursor: null,
                        has_more: false,
                        row_summary: null,
                    },
                    headers: {},
                }
            },
        )

        await tableApi.comments.openRowComments('tb1_row1')
        expect(tableApi.comments.threads.value.map((t) => t.id)).toEqual(['c_1'])

        await tableApi.comments.loadMore()
        expect(tableApi.comments.threads.value.map((t) => t.id)).toEqual(['c_1', 'c_2'])
        expect(tableApi.comments.hasMore.value).toBe(false)

        wrapper.unmount()
    })

    it('parses comment mention segments safely without interpreting HTML and sanitizes mention triggers & URLs', () => {
        const body = '<script>alert(1)</script> Hello @maya <img src=x onerror=alert(1)>'
        const segments = parseCommentSegments(body, [
            { actor_id: '42', handle: 'maya', label: 'Maya Lin' },
        ])

        expect(segments).toEqual([
            { type: 'text', text: '<script>alert(1)</script> Hello ' },
            {
                type: 'mention',
                text: '@maya',
                mention: { actor_id: '42', handle: 'maya', label: 'Maya Lin' },
            },
            { type: 'text', text: ' <img src=x onerror=alert(1)>' },
        ])

        // Trigger detection at word boundaries only (ignores email addresses)
        expect(extractMentionTrigger('user@example.com', 16)).toBeNull()
        const trigger = extractMentionTrigger('Ping @ma', 8)
        expect(trigger).toEqual({ query: 'ma', start: 5, end: 8 })

        const selected = applyMentionSelection('Ping @ma', trigger!, 'maya')
        expect(selected).toEqual({
            nextText: 'Ping @maya ',
            nextCaret: 11,
        })

        // Active mention ID pruning
        const map = new Map([
            ['maya', { id: '42', handle: 'maya' }],
            ['alex', { id: '12', handle: 'alex' }],
        ])
        expect(extractActiveMentionIds('Check with @maya please', map, 10)).toEqual(['42'])
        expect(extractActiveMentionIds('@alex and @maya', map, 1)).toEqual(['12'])

        // Avatar URL sanitization & initials
        expect(sanitizeCommentAvatarUrl('javascript:alert(1)')).toBeNull()
        expect(sanitizeCommentAvatarUrl('data:text/html,<svg>')).toBeNull()
        expect(sanitizeCommentAvatarUrl('//evil.example.test/a.png')).toBeNull()
        expect(sanitizeCommentAvatarUrl('https://cdn.example.test/a.png')).toBe(
            'https://cdn.example.test/a.png',
        )
        expect(sanitizeCommentAvatarUrl('/storage/avatars/1.png')).toBe('/storage/avatars/1.png')
        expect(getAuthorInitials('Maya Lin')).toBe('ML')
    })

    it('guards threads, error, and fieldErrors against stale mutations across row switches, filter changes, and closeComments while keeping row_summary patched', async () => {
        const row2Thread = makeComment({ id: 'c_row2', body: 'Row 2 existing thread' })
        const { wrapper, transport, tableApi } = mountTableWithComments(
            makeCommentsPayload({
                enabled: true,
                extraRows: [
                    createTableRow({
                        _key: 'tb1_row2',
                        cells: { id: 2, total: '$240.00', status: 'Paid', tax_id: '•••-••-5678' },
                    }),
                ],
            }),
            async (req) => {
                if (req.url.includes('/row/tb1_row2/')) {
                    return {
                        status: 200,
                        data: {
                            row_key: 'tb1_row2',
                            threads: [row2Thread],
                            next_cursor: null,
                            has_more: false,
                            row_summary: null,
                        },
                        headers: {},
                    }
                }
                return {
                    status: 200,
                    data: {
                        row_key: 'tb1_row1',
                        threads: [],
                        next_cursor: null,
                        has_more: false,
                        row_summary: null,
                    },
                    headers: {},
                }
            },
        )

        // 1. Row switch while createComment is in flight
        let resolveRow1Mutation!: (value: unknown) => void
        transport.setSetHandler(
            () =>
                new Promise((resolve) => {
                    resolveRow1Mutation = resolve
                }),
        )

        await tableApi.comments.openRowComments('tb1_row1')
        const row1CreatePromise = tableApi.comments.createComment({
            rowKey: 'tb1_row1',
            body: 'Row 1 delayed note',
        })

        // User switches to tb1_row2 before Row 1's mutation finishes
        await tableApi.comments.openRowComments('tb1_row2')
        expect(tableApi.comments.threads.value.map((t) => t.id)).toEqual(['c_row2'])

        const row1Summary: RowCommentsSummary = {
            total: 1,
            unresolved: 1,
            resolved: 0,
            unread: false,
            row_unresolved: 1,
        }
        resolveRow1Mutation({
            comment: makeComment({ id: 'c_row1_late', body: 'Row 1 delayed note' }),
            row_summary: row1Summary,
        })
        await row1CreatePromise

        // Row 2 threads untouched, while Row 1 badge summary still updated
        expect(tableApi.comments.threads.value.map((t) => t.id)).toEqual(['c_row2'])
        expect(tableApi.rows.value[0]?._comments).toEqual(row1Summary)

        // 2. Stale 422 failure after row switch does not overwrite new row's error/fieldErrors
        let rejectRow2Mutation!: (reason?: unknown) => void
        transport.setSetHandler(
            () =>
                new Promise((_resolve, reject) => {
                    rejectRow2Mutation = reject
                }),
        )

        const row2ErrorPromise = tableApi.comments.createComment({
            rowKey: 'tb1_row2',
            body: 'Will fail later',
        })
        await tableApi.comments.openRowComments('tb1_row1')

        rejectRow2Mutation(
            new TableHttpError({
                message: 'The given data was invalid.',
                status: 422,
                errors: { body: ['Stale row 2 error'] },
            }),
        )
        await row2ErrorPromise

        expect(tableApi.comments.error.value).toBeNull()
        expect(tableApi.comments.fieldErrors.value).toEqual({})

        // 3. Changing filter on the same row invalidates in-flight mutation thread injection
        let resolveFilterRace!: (value: unknown) => void
        transport.setSetHandler(
            () =>
                new Promise((resolve) => {
                    resolveFilterRace = resolve
                }),
        )
        const filterRacePromise = tableApi.comments.createComment({
            rowKey: 'tb1_row1',
            body: 'Before filter change',
        })
        await tableApi.comments.setStatusFilter('resolved')
        const filteredSummary: RowCommentsSummary = {
            total: 2,
            unresolved: 2,
            resolved: 0,
            unread: false,
            row_unresolved: 2,
        }
        resolveFilterRace({
            comment: makeComment({ id: 'c_filter_race', body: 'Before filter change', is_resolved: true }),
            row_summary: filteredSummary,
        })
        await filterRacePromise

        expect(tableApi.comments.threads.value).toEqual([])
        expect(tableApi.rows.value[0]?._comments).toEqual(filteredSummary)

        // 4. closeComments invalidates in-flight mutation thread & error updates
        let rejectAfterClose!: (reason?: unknown) => void
        transport.setSetHandler(
            () =>
                new Promise((_resolve, reject) => {
                    rejectAfterClose = reject
                }),
        )
        const closeRacePromise = tableApi.comments.createComment({
            rowKey: 'tb1_row1',
            body: 'Before close',
        })
        tableApi.comments.closeComments()
        rejectAfterClose(
            new TableHttpError({
                message: 'Should be ignored after close',
                status: 422,
                errors: { body: ['Closed session error'] },
            }),
        )
        await closeRacePromise

        expect(tableApi.comments.threads.value).toEqual([])
        expect(tableApi.comments.error.value).toBeNull()
        expect(tableApi.comments.fieldErrors.value).toEqual({})

        wrapper.unmount()
    })

    it('tracks overlapping in-flight mutations so isSubmitting remains true until all settle', async () => {
        const existingThread = makeComment({ id: 'c_1', body: 'Initial' })
        const { wrapper, transport, tableApi } = mountTableWithComments(
            makeCommentsPayload({ enabled: true }),
            async () => ({
                status: 200,
                data: {
                    row_key: 'tb1_row1',
                    threads: [existingThread],
                    next_cursor: null,
                    has_more: false,
                    row_summary: null,
                },
                headers: {},
            }),
        )

        const resolvers: Array<(value: unknown) => void> = []
        transport.setSetHandler(
            () =>
                new Promise((resolve) => {
                    resolvers.push(resolve)
                }),
        )

        await tableApi.comments.openRowComments('tb1_row1')

        const editPromise = tableApi.comments.updateComment('tb1_row1', 'c_1', 'Edited body')
        const resolvePromise = tableApi.comments.resolveThread('tb1_row1', 'c_1')

        expect(resolvers).toHaveLength(2)
        expect(tableApi.comments.isSubmitting.value).toBe(true)

        const summary: RowCommentsSummary = {
            total: 1,
            unresolved: 0,
            resolved: 1,
            unread: false,
            row_unresolved: 0,
        }
        resolvers[0]!({
            comment: { ...existingThread, body: 'Edited body' },
            row_summary: summary,
        })
        await editPromise

        expect(tableApi.comments.isSubmitting.value).toBe(true)

        resolvers[1]!({
            comment: { ...existingThread, body: 'Edited body', is_resolved: true },
            row_summary: summary,
        })
        await resolvePromise

        expect(tableApi.comments.isSubmitting.value).toBe(false)

        wrapper.unmount()
    })
})

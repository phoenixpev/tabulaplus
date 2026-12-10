import { describe, expect, it, vi } from 'vitest'
import { computed, effectScope, shallowRef } from 'vue'
import { useChangeHistory, useServerTable } from '../../resources/js/headless'
import { createMockTransport, createTablePayload, createTableRow } from '../../resources/js/testing'
import { TableHttpError } from '../../resources/js/transports/types'
import type { TableChangeHistorySchema } from '../../resources/js/types/schema'
import type { TableHttpClient, TableHttpRequest, TableHttpResponse } from '../../resources/js/types/transport'
import type {
    ChangeHistoryEntryPayload,
    ChangeHistoryListResponse,
    ChangeHistoryRevertResponse,
    ChangeHistorySnapshotResponse,
    TableRow,
} from '../../resources/js/types/wire'

function makeHistoryConfig(overrides: Partial<TableChangeHistorySchema> = {}): TableChangeHistorySchema {
    return {
        enabled: true,
        per_page: 20,
        drawer_width: 'xl',
        point_in_time_diff: true,
        show_ip: false,
        show_user_agent: false,
        show_in_row_actions_menu: true,
        show_in_context_menu: true,
        can_revert_field: true,
        can_restore_version: true,
        require_revert_reason: false,
        revert_reason_min_length: 5,
        revert_uses_approval: false,
        tracked_columns: [
            { key: 'discount_bps', label: 'Discount', revertible: true, redacted: false },
            { key: 'status', label: 'Status', revertible: true, redacted: false },
            { key: 'tax_id', label: 'Tax ID', revertible: false, redacted: true },
        ],
        ...overrides,
    }
}

function makeEntry(overrides: Partial<ChangeHistoryEntryPayload> = {}): ChangeHistoryEntryPayload {
    return {
        id: '01JENTRY0001',
        event: 'inline_edit',
        occurred_at: '2026-12-09T14:22:10Z',
        actor: { id: '42', label: 'Sarah Chen' },
        reason: 'Volume adjustment',
        ticket_id: 'FIN-992',
        changes: [
            {
                field: 'discount_bps',
                label: 'Discount',
                old_value: 500,
                new_value: 1500,
                old_display: '5.00%',
                new_display: '15.00%',
                redacted: false,
                redacted_label: null,
                revertible: true,
            },
        ],
        can_restore_snapshot: true,
        ...overrides,
    }
}

function makeListResponse(overrides: Partial<ChangeHistoryListResponse> = {}): ChangeHistoryListResponse {
    return {
        row_key: 'tb1_row1',
        version: 'v1',
        heading: 'Order #ORD-2041',
        entries: [makeEntry()],
        next_cursor: null,
        has_more: false,
        available_actors: [{ id: '42', label: 'Sarah Chen' }],
        available_events: ['inline_edit'],
        permissions: {
            can_revert_field: true,
            can_restore_version: true,
        },
        ...overrides,
    }
}

function makeSnapshotResponse(
    overrides: Partial<ChangeHistorySnapshotResponse> = {},
): ChangeHistorySnapshotResponse {
    return {
        row_key: 'tb1_row1',
        version: 'v1',
        target_entry_id: '01JENTRY0001',
        target_occurred_at: '2026-12-09T14:22:10Z',
        compare_entry_id: null,
        compare_occurred_at: '2026-12-09T14:30:01Z',
        truncated: false,
        walked_entries: 1,
        can_restore_snapshot: true,
        fields: [
            {
                field: 'discount_bps',
                label: 'Discount',
                snapshot_value: 500,
                snapshot_display: '5.00%',
                compare_value: 1500,
                compare_display: '15.00%',
                changed: true,
                redacted: false,
                redacted_label: null,
                revertible: true,
                reconstructed: true,
            },
        ],
        ...overrides,
    }
}

function createQueueHttpClient() {
    const calls: TableHttpRequest[] = []
    const handlers: Array<(req: TableHttpRequest) => Promise<TableHttpResponse<unknown>> | TableHttpResponse<unknown>> = []

    const client: TableHttpClient = {
        async request<TResponse = unknown>(input: TableHttpRequest): Promise<TableHttpResponse<TResponse>> {
            calls.push(input)
            const handler = handlers.shift()
            if (!handler) {
                throw new Error(`Unexpected HTTP request to ${input.method} ${input.url}`)
            }
            return (await handler(input)) as TableHttpResponse<TResponse>
        },
    }

    return {
        client,
        calls,
        enqueue(
            handler: (req: TableHttpRequest) => Promise<TableHttpResponse<unknown>> | TableHttpResponse<unknown>,
        ) {
            handlers.push(handler)
        },
        enqueueJson(data: unknown, status = 200) {
            handlers.push(() => ({ status, headers: {}, data }))
        },
    }
}

describe('useChangeHistory composable', () => {
    it('stays dormant and performs 0 HTTP requests when change_history is null/disabled', async () => {
        const mockHttp = createQueueHttpClient()
        const payload = createTablePayload({
            rows: [createTableRow({ _key: 'tb1_row1', _version: 'v1', cells: { discount_bps: 1500 } })],
        })

        const scope = effectScope()
        const history = scope.run(() =>
            useChangeHistory({
                schema: computed(() => payload.schema),
                endpoints: computed(() => payload.endpoints),
                httpClient: mockHttp.client,
                rows: computed(() => payload.data),
            }),
        )!

        expect(history.isEnabled.value).toBe(false)
        expect(history.canRevertField.value).toBe(false)
        expect(history.canRestoreVersion.value).toBe(false)

        await history.openDrawer('tb1_row1')
        await history.loadForRow('tb1_row1')
        await history.loadMore()
        await history.setFilter({ column: 'discount_bps' })
        await history.loadPointInTimeDiff('01JENTRY0001')

        await expect(
            history.revertField({ entryId: '01JENTRY0001', field: 'discount_bps' }),
        ).rejects.toThrow('Field revert is not permitted.')
        await expect(history.restoreSnapshot({ entryId: '01JENTRY0001' })).rejects.toThrow(
            'Snapshot restore is not permitted.',
        )

        expect(mockHttp.calls).toHaveLength(0)
        scope.stop()
    })

    it('loads paginated timeline, appends deduplicated entries via next_cursor, filters and resets', async () => {
        const mockHttp = createQueueHttpClient()
        const payload = createTablePayload({
            schema: {
                capabilities: { change_history: true },
                change_history: makeHistoryConfig({ per_page: 10 }),
            },
            endpoints: {
                row_history: '/tabula/orders/row/{rowKey}/history',
                row_history_snapshot: '/tabula/orders/row/{rowKey}/history/snapshot',
                row_history_revert: '/tabula/orders/row/{rowKey}/history/revert',
            },
            rows: [createTableRow({ _key: 'tb1_row1', _version: 'v1', cells: { discount_bps: 1500 } })],
        })

        const scope = effectScope()
        const history = scope.run(() =>
            useChangeHistory({
                schema: computed(() => payload.schema),
                endpoints: computed(() => payload.endpoints),
                httpClient: mockHttp.client,
                rows: computed(() => payload.data),
            }),
        )!

        mockHttp.enqueueJson(
            makeListResponse({
                entries: [makeEntry({ id: 'e2' })],
                next_cursor: 'cur_2',
                has_more: true,
                available_actors: [
                    { id: '42', label: 'Sarah Chen' },
                    { id: '99', label: 'Jordan Lee' },
                ],
                available_events: ['inline_edit', 'created'],
            }),
        )

        await history.openDrawer('tb1_row1')

        expect(mockHttp.calls[0]?.url).toBe('/tabula/orders/row/tb1_row1/history?per_page=10')
        expect(history.activeRowKey.value).toBe('tb1_row1')
        expect(history.entries.value.map((e) => e.id)).toEqual(['e2'])
        expect(history.hasMore.value).toBe(true)

        // loadMore sends next_cursor and deduplicates repeated entry ids
        mockHttp.enqueueJson(
            makeListResponse({
                entries: [makeEntry({ id: 'e2' }), makeEntry({ id: 'e1', event: 'created' })],
                next_cursor: null,
                has_more: false,
            }),
        )

        await history.loadMore()

        expect(mockHttp.calls[1]?.url).toBe(
            '/tabula/orders/row/tb1_row1/history?cursor=cur_2&per_page=10',
        )
        expect(history.entries.value.map((e) => e.id)).toEqual(['e2', 'e1'])
        expect(history.hasMore.value).toBe(false)

        // Applying filters hits backend with exact query params and clears cursor
        mockHttp.enqueueJson(
            makeListResponse({
                entries: [makeEntry({ id: 'e1', event: 'created' })],
            }),
        )

        await history.setFilter({
            column: 'discount_bps',
            actorId: '42',
            event: 'created',
            from: '2026-12-01',
            to: '2026-12-10',
        })

        expect(mockHttp.calls[2]?.url).toBe(
            '/tabula/orders/row/tb1_row1/history?column=discount_bps&actor=42&event=created&from=2026-12-01&to=2026-12-10&per_page=10',
        )
        expect(history.entries.value.map((e) => e.id)).toEqual(['e1'])

        // resetFilters restores defaults and reloads page 1
        mockHttp.enqueueJson(makeListResponse({ entries: [makeEntry({ id: 'e2' })] }))
        await history.resetFilters()

        expect(mockHttp.calls[3]?.url).toBe('/tabula/orders/row/tb1_row1/history?per_page=10')
        expect(history.filters.value).toEqual({
            column: null,
            actorId: null,
            event: null,
            from: null,
            to: null,
        })
        scope.stop()
    })

    it('aborts in-flight timeline requests when switching rows or closing drawer and discards stale responses', async () => {
        const mockHttp = createQueueHttpClient()
        const payload = createTablePayload({
            schema: {
                capabilities: { change_history: true },
                change_history: makeHistoryConfig(),
            },
            endpoints: {
                row_history: '/tabula/orders/row/{rowKey}/history',
                row_history_snapshot: '/tabula/orders/row/{rowKey}/history/snapshot',
            },
        })

        let resolveFirst!: (val: TableHttpResponse<unknown>) => void
        const firstSignals: AbortSignal[] = []

        mockHttp.enqueue(
            (req) =>
                new Promise((resolve) => {
                    if (req.signal) {
                        firstSignals.push(req.signal)
                    }
                    resolveFirst = resolve
                }),
        )
        mockHttp.enqueueJson(
            makeListResponse({
                row_key: 'tb1_row2',
                heading: 'Row 2',
                entries: [makeEntry({ id: 'entry_row_2' })],
            }),
        )

        const scope = effectScope()
        const history = scope.run(() =>
            useChangeHistory({
                schema: computed(() => payload.schema),
                endpoints: computed(() => payload.endpoints),
                httpClient: mockHttp.client,
            }),
        )!

        const firstPromise = history.openDrawer('tb1_row1')
        const secondPromise = history.openDrawer('tb1_row2')

        expect(firstSignals[0]?.aborted).toBe(true)

        await secondPromise
        expect(history.activeRowKey.value).toBe('tb1_row2')
        expect(history.entries.value.map((e) => e.id)).toEqual(['entry_row_2'])

        // Stale resolution from aborted first request must NOT overwrite row2
        resolveFirst({
            status: 200,
            headers: {},
            data: makeListResponse({
                row_key: 'tb1_row1',
                entries: [makeEntry({ id: 'stale_entry' })],
            }),
        })
        await firstPromise

        expect(history.entries.value.map((e) => e.id)).toEqual(['entry_row_2'])

        // Closing while a point-in-time diff request is pending aborts it too
        const snapshotSignals: AbortSignal[] = []
        let resolveSnapshot!: (val: TableHttpResponse<unknown>) => void
        mockHttp.enqueue(
            (req) =>
                new Promise((resolve) => {
                    if (req.signal) {
                        snapshotSignals.push(req.signal)
                    }
                    resolveSnapshot = resolve
                }),
        )

        const snapPromise = history.loadPointInTimeDiff('entry_row_2')
        expect(history.isLoadingSnapshot.value).toBe(true)

        history.closeDrawer()
        expect(snapshotSignals[0]?.aborted).toBe(true)

        resolveSnapshot({
            status: 200,
            headers: {},
            data: makeSnapshotResponse(),
        })
        await snapPromise
        expect(history.activeRowKey.value).toBeNull()
        expect(history.activeSnapshot.value).toBeNull()
        scope.stop()
    })

    it('loads point-in-time snapshot diff with optional compare_entry_id', async () => {
        const mockHttp = createQueueHttpClient()
        const payload = createTablePayload({
            schema: {
                capabilities: { change_history: true },
                change_history: makeHistoryConfig(),
            },
            endpoints: {
                row_history: '/tabula/orders/row/{rowKey}/history',
                row_history_snapshot: '/tabula/orders/row/{rowKey}/history/snapshot',
            },
        })

        mockHttp.enqueueJson(makeListResponse())
        mockHttp.enqueueJson(makeSnapshotResponse({ truncated: false, walked_entries: 2 }))
        mockHttp.enqueueJson(makeSnapshotResponse({ compare_entry_id: 'e_prev', truncated: true, walked_entries: 500 }))

        const scope = effectScope()
        const history = scope.run(() =>
            useChangeHistory({
                schema: computed(() => payload.schema),
                endpoints: computed(() => payload.endpoints),
                httpClient: mockHttp.client,
            }),
        )!

        await history.openDrawer('tb1_row1')
        await history.loadPointInTimeDiff('01JENTRY0001')

        expect(mockHttp.calls[1]?.url).toBe(
            '/tabula/orders/row/tb1_row1/history/snapshot?entry_id=01JENTRY0001',
        )
        expect(history.activeSnapshot.value?.walked_entries).toBe(2)
        expect(history.activeSnapshot.value?.truncated).toBe(false)

        await history.loadPointInTimeDiff('01JENTRY0001', 'e_prev')
        expect(mockHttp.calls[2]?.url).toBe(
            '/tabula/orders/row/tb1_row1/history/snapshot?entry_id=01JENTRY0001&compare_entry_id=e_prev',
        )
        expect(history.activeSnapshot.value?.truncated).toBe(true)
        scope.stop()
    })

    it('sends Idempotency-Key & version on revertField/restoreSnapshot and handles 200, 202, 409, 423, and 422', async () => {
        const mockHttp = createQueueHttpClient()
        const patchRows = vi.fn()
        const rowRef = shallowRef<readonly TableRow[]>([
            createTableRow({ _key: 'tb1_row1', _version: 'v1', cells: { discount_bps: 1500 } }),
        ])
        const payload = createTablePayload({
            schema: {
                capabilities: { change_history: true },
                change_history: makeHistoryConfig({ require_revert_reason: true }),
            },
            endpoints: {
                row_history: '/tabula/orders/row/{rowKey}/history',
                row_history_snapshot: '/tabula/orders/row/{rowKey}/history/snapshot',
                row_history_revert: '/tabula/orders/row/{rowKey}/history/revert',
            },
        })

        const scope = effectScope()
        const history = scope.run(() =>
            useChangeHistory({
                schema: computed(() => payload.schema),
                endpoints: computed(() => payload.endpoints),
                httpClient: mockHttp.client,
                rows: rowRef,
                patchRows,
            }),
        )!

        // Open timeline + load snapshot
        mockHttp.enqueueJson(makeListResponse({ version: 'v1' }))
        await history.openDrawer('tb1_row1')
        mockHttp.enqueueJson(makeSnapshotResponse())
        await history.loadPointInTimeDiff('01JENTRY0001')

        // 1. 200 OK field revert patches row, updates version, prepends entry, and clears activeSnapshot
        const updatedRowV2 = createTableRow({
            _key: 'tb1_row1',
            _version: 'v2',
            cells: { discount_bps: 500 },
        })
        const revertEntry = makeEntry({
            id: '01JENTRY_REV1',
            event: 'revert_field',
            reverted_from_entry_id: '01JENTRY0001',
        })
        mockHttp.enqueueJson({
            status: 'reverted',
            message: 'Discount reverted.',
            row: updatedRowV2,
            entry: revertEntry,
        } satisfies ChangeHistoryRevertResponse)

        const res200 = await history.revertField({
            entryId: '01JENTRY0001',
            field: 'discount_bps',
            reason: 'Wrong tier applied',
            ticketId: 'SUP-88',
        })

        const revertReq = mockHttp.calls[2]!
        expect(revertReq.method).toBe('POST')
        expect(revertReq.url).toBe('/tabula/orders/row/tb1_row1/history/revert')
        expect(revertReq.idempotencyKey).toBeTruthy()
        expect(revertReq.body).toEqual({
            entry_id: '01JENTRY0001',
            mode: 'field',
            field: 'discount_bps',
            target: 'before',
            version: 'v1',
            reason: 'Wrong tier applied',
            ticket_id: 'SUP-88',
        })
        expect(res200.status).toBe('reverted')
        expect(patchRows).toHaveBeenCalledWith([updatedRowV2])
        expect(history.rowVersion.value).toBe('v2')
        expect(history.entries.value.map((e) => e.id)).toEqual(['01JENTRY_REV1', '01JENTRY0001'])
        expect(history.activeSnapshot.value).toBeNull()
        expect(history.statusAnnouncement.value).toBe('Discount reverted.')

        // 2. 202 Accepted pending approval via restoreSnapshot with selected fields
        mockHttp.enqueueJson({
            status: 'pending_approval',
            message: 'Snapshot restore submitted for finance approval.',
            approval_request_id: '01JREQ_99',
            approval_chain_key: 'discount_approval',
            row: updatedRowV2,
        } satisfies ChangeHistoryRevertResponse)

        const res202 = await history.restoreSnapshot({
            entryId: '01JENTRY0001',
            fields: ['discount_bps'],
            reason: 'Restore prior discount',
        })

        expect(mockHttp.calls[3]?.idempotencyKey).toBeTruthy()
        expect(mockHttp.calls[3]?.body).toEqual({
            entry_id: '01JENTRY0001',
            mode: 'snapshot',
            fields: ['discount_bps'],
            version: 'v2',
            reason: 'Restore prior discount',
        })
        expect(res202.status).toBe('pending_approval')
        expect(history.statusAnnouncement.value).toBe('Snapshot restore submitted for finance approval.')

        // 3. 409 Conflict patches fresh row, refreshes timeline, and keeps conflictMessage visible
        const freshRowV3 = createTableRow({
            _key: 'tb1_row1',
            _version: 'v3',
            cells: { discount_bps: 2000 },
        })
        mockHttp.enqueue(() => {
            throw new TableHttpError({
                message: 'Row changed by another editor.',
                status: 409,
                code: 'version_conflict',
                data: { code: 'version_conflict', row: freshRowV3 },
            })
        })
        mockHttp.enqueueJson(
            makeListResponse({
                version: 'v3',
                entries: [makeEntry({ id: '01JENTRY_CONCURRENT' }), makeEntry({ id: '01JENTRY0001' })],
            }),
        )

        await expect(
            history.revertField({
                entryId: '01JENTRY0001',
                field: 'discount_bps',
                reason: 'Concurrent attempt',
            }),
        ).rejects.toThrow('Row changed by another editor.')

        expect(patchRows).toHaveBeenLastCalledWith([freshRowV3])
        expect(history.rowVersion.value).toBe('v3')
        expect(history.conflictMessage.value).toBe('Row changed by another editor.')
        expect(history.entries.value.map((e) => e.id)).toEqual(['01JENTRY_CONCURRENT', '01JENTRY0001'])

        // 4. 423 Locked surfaces lock holder info & isRowLocked works for both 423 and 409 row_locked
        const locked423 = new TableHttpError({
            message: 'Row is locked by Jordan Lee.',
            status: 423,
            code: 'row_locked',
            data: {
                code: 'row_locked',
                locked_by: {
                    user_id: 99,
                    name: 'Jordan Lee',
                    expires_at: '2026-12-09T15:00:00Z',
                },
            },
        })
        expect(locked423.isRowLocked).toBe(true)
        expect(
            new TableHttpError({ message: 'Locked', status: 409, code: 'row_locked' }).isRowLocked,
        ).toBe(true)

        mockHttp.enqueue(() => {
            throw locked423
        })

        await expect(
            history.revertField({
                entryId: '01JENTRY0001',
                field: 'discount_bps',
                reason: 'While locked',
            }),
        ).rejects.toThrow('Row is locked by Jordan Lee.')

        expect(history.lockedBy.value).toEqual({
            user_id: 99,
            name: 'Jordan Lee',
            expires_at: '2026-12-09T15:00:00Z',
        })
        expect(history.revertError.value).toBe('Row is locked by Jordan Lee.')

        // 5. 422 validation error exposes revertFieldErrors
        mockHttp.enqueue(() => {
            throw new TableHttpError({
                message: 'Validation failed.',
                status: 422,
                code: 'validation_failed',
                errors: { reason: ['The reason field must be at least 5 characters.'] },
            })
        })

        await expect(
            history.revertField({
                entryId: '01JENTRY0001',
                field: 'discount_bps',
                reason: 'ok',
            }),
        ).rejects.toThrow('Validation failed.')

        expect(history.revertFieldErrors.value['reason']).toEqual([
            'The reason field must be at least 5 characters.',
        ])
        expect(history.revertError.value).toBe('The reason field must be at least 5 characters.')
        scope.stop()
    })

    it('wires changeHistory on useServerTable, pauses polling while drawer is open, and aborts on scope dispose', async () => {
        const transport = createMockTransport()
        const mockHttp = createQueueHttpClient()
        const activeSignals: AbortSignal[] = []

        const payload = createTablePayload({
            schema: {
                capabilities: { change_history: true },
                change_history: makeHistoryConfig(),
            },
            endpoints: {
                row_history: '/tabula/orders/row/{rowKey}/history',
            },
            rows: [createTableRow({ _key: 'tb1_1', _version: 'v1', cells: { name: 'Order 1' } })],
        })

        const scope = effectScope()
        const table = scope.run(() =>
            useServerTable(payload, {
                transport,
                httpClient: mockHttp.client,
                syncUrl: false,
            }),
        )!

        expect(table.changeHistory.isEnabled.value).toBe(true)
        expect(table.isPollingPaused.value).toBe(false)

        mockHttp.enqueue((req) => {
            if (req.signal) {
                activeSignals.push(req.signal)
            }
            return new Promise(() => {
                // Keep pending until scope stops
            })
        })

        void table.changeHistory.openDrawer('tb1_1')
        expect(table.changeHistory.activeRowKey.value).toBe('tb1_1')
        expect(table.isPollingPaused.value).toBe(true)

        scope.stop()
        expect(activeSignals[0]?.aborted).toBe(true)
    })

    it('clears activeSnapshot on 409 Conflict when still viewing the originating row', async () => {
        const mockHttp = createQueueHttpClient()
        const patchRows = vi.fn()
        const onError = vi.fn()
        const payload = createTablePayload({
            schema: {
                capabilities: { change_history: true },
                change_history: makeHistoryConfig(),
            },
            endpoints: {
                row_history: '/tabula/orders/row/{rowKey}/history',
                row_history_snapshot: '/tabula/orders/row/{rowKey}/history/snapshot',
                row_history_revert: '/tabula/orders/row/{rowKey}/history/revert',
            },
        })

        const scope = effectScope()
        const history = scope.run(() =>
            useChangeHistory({
                schema: computed(() => payload.schema),
                endpoints: computed(() => payload.endpoints),
                httpClient: mockHttp.client,
                patchRows,
                onError,
            }),
        )!

        mockHttp.enqueueJson(makeListResponse({ row_key: 'tb1_row1', version: 'v1' }))
        await history.openDrawer('tb1_row1')

        mockHttp.enqueueJson(makeSnapshotResponse({ row_key: 'tb1_row1', version: 'v1' }))
        await history.loadPointInTimeDiff('01JENTRY0001')
        expect(history.activeSnapshot.value).not.toBeNull()

        const freshRowV3 = createTableRow({
            _key: 'tb1_row1',
            _version: 'v3',
            cells: { discount_bps: 2200 },
        })
        mockHttp.enqueue(() => {
            throw new TableHttpError({
                message: 'Stale row version.',
                status: 409,
                code: 'version_conflict',
                data: { code: 'version_conflict', row: freshRowV3 },
            })
        })
        mockHttp.enqueueJson(
            makeListResponse({
                row_key: 'tb1_row1',
                version: 'v3',
                entries: [makeEntry({ id: '01JENTRY_NEW' })],
            }),
        )

        await expect(
            history.revertField({
                entryId: '01JENTRY0001',
                field: 'discount_bps',
            }),
        ).rejects.toThrow('Stale row version.')

        expect(patchRows).toHaveBeenCalledWith([freshRowV3])
        expect(history.activeSnapshot.value).toBeNull()
        expect(history.rowVersion.value).toBe('v3')
        expect(history.conflictMessage.value).toBe('Stale row version.')
        expect(history.revertError.value).toBe('Stale row version.')
        expect(onError).toHaveBeenCalledTimes(1)
        scope.stop()
    })

    it('discards stale 200 and 409 revert mutations on row switch or drawer close while preserving patchRows', async () => {
        const mockHttp = createQueueHttpClient()
        const patchRows = vi.fn()
        const onError = vi.fn()
        const payload = createTablePayload({
            schema: {
                capabilities: { change_history: true },
                change_history: makeHistoryConfig(),
            },
            endpoints: {
                row_history: '/tabula/orders/row/{rowKey}/history',
                row_history_snapshot: '/tabula/orders/row/{rowKey}/history/snapshot',
                row_history_revert: '/tabula/orders/row/{rowKey}/history/revert',
            },
        })

        const scope = effectScope()
        const history = scope.run(() =>
            useChangeHistory({
                schema: computed(() => payload.schema),
                endpoints: computed(() => payload.endpoints),
                httpClient: mockHttp.client,
                patchRows,
                onError,
            }),
        )!

        // 1. Row switch while 200 OK revert is in flight
        mockHttp.enqueueJson(makeListResponse({ row_key: 'tb1_row1', version: 'v1', entries: [makeEntry({ id: 'e_row1' })] }))
        await history.openDrawer('tb1_row1')

        let resolveFirstRevert!: (val: TableHttpResponse<unknown>) => void
        const firstRevertSignals: AbortSignal[] = []
        mockHttp.enqueue(
            (req) =>
                new Promise((resolve) => {
                    if (req.signal) {
                        firstRevertSignals.push(req.signal)
                    }
                    resolveFirstRevert = resolve
                }),
        )

        const firstRevertPromise = history.revertField({
            entryId: 'e_row1',
            field: 'discount_bps',
        })
        expect(history.isReverting.value).toBe(true)

        // Switch to row 2 and load a snapshot for row 2
        mockHttp.enqueueJson(
            makeListResponse({
                row_key: 'tb1_row2',
                version: 'v2_row2',
                entries: [makeEntry({ id: 'e_row2' })],
            }),
        )
        await history.openDrawer('tb1_row2')
        expect(firstRevertSignals[0]?.aborted).toBe(true)
        expect(history.isReverting.value).toBe(false)

        mockHttp.enqueueJson(makeSnapshotResponse({ row_key: 'tb1_row2', version: 'v2_row2' }))
        await history.loadPointInTimeDiff('e_row2')
        const row2Snapshot = history.activeSnapshot.value
        const row2Announcement = history.statusAnnouncement.value

        const row1Patched = createTableRow({ _key: 'tb1_row1', _version: 'v2', cells: { discount_bps: 500 } })
        resolveFirstRevert({
            status: 200,
            headers: {},
            data: {
                status: 'reverted',
                message: 'Row 1 reverted.',
                row: row1Patched,
                entry: makeEntry({ id: 'e_row1_rev', event: 'revert_field' }),
            } satisfies ChangeHistoryRevertResponse,
        })
        await firstRevertPromise

        expect(patchRows).toHaveBeenCalledWith([row1Patched])
        expect(history.activeRowKey.value).toBe('tb1_row2')
        expect(history.rowVersion.value).toBe('v2_row2')
        expect(history.entries.value.map((e) => e.id)).toEqual(['e_row2'])
        expect(history.activeSnapshot.value).toEqual(row2Snapshot)
        expect(history.statusAnnouncement.value).toBe(row2Announcement)
        expect(history.isReverting.value).toBe(false)

        // 2. Drawer close while 200 OK revert is in flight still patches row, leaves closed state clean
        let resolveClosedRevert!: (val: TableHttpResponse<unknown>) => void
        mockHttp.enqueue(
            () =>
                new Promise((resolve) => {
                    resolveClosedRevert = resolve
                }),
        )
        const closedRevertPromise = history.revertField({
            entryId: 'e_row2',
            field: 'discount_bps',
        })
        history.closeDrawer()
        const row2Patched = createTableRow({ _key: 'tb1_row2', _version: 'v3_row2', cells: { discount_bps: 100 } })
        resolveClosedRevert({
            status: 200,
            headers: {},
            data: {
                status: 'reverted',
                message: 'Row 2 reverted.',
                row: row2Patched,
                entry: makeEntry({ id: 'e_row2_rev', event: 'revert_field' }),
            } satisfies ChangeHistoryRevertResponse,
        })
        await closedRevertPromise
        expect(patchRows).toHaveBeenLastCalledWith([row2Patched])
        expect(history.activeRowKey.value).toBeNull()
        expect(history.rowVersion.value).toBeNull()
        expect(history.entries.value).toEqual([])
        expect(history.isReverting.value).toBe(false)

        // 3. Row switch during 409 Conflict's pending loadForRowInternal refresh GET
        mockHttp.enqueueJson(makeListResponse({ row_key: 'tb1_row1', version: 'v3', entries: [makeEntry({ id: 'e_row1_b' })] }))
        await history.openDrawer('tb1_row1')

        const row1ConflictV4 = createTableRow({ _key: 'tb1_row1', _version: 'v4', cells: { discount_bps: 3000 } })
        mockHttp.enqueue(() => {
            throw new TableHttpError({
                message: 'Row 1 conflict.',
                status: 409,
                code: 'version_conflict',
                data: { code: 'version_conflict', row: row1ConflictV4 },
            })
        })

        let resolveRow1Refresh!: (val: TableHttpResponse<unknown>) => void
        const refreshSignals: AbortSignal[] = []
        mockHttp.enqueue(
            (req) =>
                new Promise((resolve) => {
                    if (req.signal) {
                        refreshSignals.push(req.signal)
                    }
                    resolveRow1Refresh = resolve
                }),
        )

        const conflictPromise = history.revertField({
            entryId: 'e_row1_b',
            field: 'discount_bps',
        })

        // Wait a tick so the 409 catch reaches loadForRowInternal's refresh GET
        await vi.waitFor(() => {
            expect(refreshSignals).toHaveLength(1)
        })

        // Switch to row 3 while row 1's 409 refresh GET is still pending
        mockHttp.enqueueJson(
            makeListResponse({
                row_key: 'tb1_row3',
                version: 'v1_row3',
                entries: [makeEntry({ id: 'e_row3' })],
            }),
        )
        await history.openDrawer('tb1_row3')
        expect(refreshSignals[0]?.aborted).toBe(true)

        // Resolve the stale refresh GET for row 1
        resolveRow1Refresh({
            status: 200,
            headers: {},
            data: makeListResponse({
                row_key: 'tb1_row1',
                version: 'v4',
                entries: [makeEntry({ id: 'e_row1_refreshed' })],
            }),
        })

        await expect(conflictPromise).rejects.toThrow('Row 1 conflict.')

        expect(patchRows).toHaveBeenLastCalledWith([row1ConflictV4])
        expect(history.activeRowKey.value).toBe('tb1_row3')
        expect(history.rowVersion.value).toBe('v1_row3')
        expect(history.entries.value.map((e) => e.id)).toEqual(['e_row3'])
        expect(history.conflictMessage.value).toBeNull()
        expect(history.lockedBy.value).toBeNull()
        expect(history.revertError.value).toBeNull()
        expect(history.isReverting.value).toBe(false)
        expect(onError).not.toHaveBeenCalled()

        // 4. Row switch while 409 Conflict POST itself is in flight still patches freshRow without polluting new row
        let rejectRow3Conflict!: (err: unknown) => void
        mockHttp.enqueue(
            () =>
                new Promise((_resolve, reject) => {
                    rejectRow3Conflict = reject
                }),
        )
        const pending409Promise = history.revertField({
            entryId: 'e_row3',
            field: 'discount_bps',
        })
        expect(history.isReverting.value).toBe(true)

        mockHttp.enqueueJson(
            makeListResponse({
                row_key: 'tb1_row4',
                version: 'v1_row4',
                entries: [makeEntry({ id: 'e_row4' })],
            }),
        )
        await history.openDrawer('tb1_row4')
        expect(history.isReverting.value).toBe(false)

        mockHttp.enqueueJson(makeSnapshotResponse({ row_key: 'tb1_row4', version: 'v1_row4' }))
        await history.loadPointInTimeDiff('e_row4')
        const row4Snapshot = history.activeSnapshot.value

        const row3ConflictV2 = createTableRow({ _key: 'tb1_row3', _version: 'v2_row3', cells: { discount_bps: 900 } })
        rejectRow3Conflict(
            new TableHttpError({
                message: 'Row 3 conflict.',
                status: 409,
                code: 'version_conflict',
                data: { code: 'version_conflict', row: row3ConflictV2 },
            }),
        )
        await expect(pending409Promise).rejects.toThrow('Row 3 conflict.')

        expect(patchRows).toHaveBeenLastCalledWith([row3ConflictV2])
        expect(history.activeRowKey.value).toBe('tb1_row4')
        expect(history.rowVersion.value).toBe('v1_row4')
        expect(history.activeSnapshot.value).toEqual(row4Snapshot)
        expect(history.conflictMessage.value).toBeNull()
        expect(history.revertError.value).toBeNull()
        expect(history.isReverting.value).toBe(false)
        expect(onError).not.toHaveBeenCalled()

        scope.stop()
    })
})

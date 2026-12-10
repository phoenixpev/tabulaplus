import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { computed, defineComponent, effectScope, h, nextTick, shallowRef } from 'vue'
import {
    buildFrozenSnapshotUrl,
    useClientPreferences,
    useFrozenSnapshots,
    useServerTable,
} from '../../resources/js/headless'
import { TableHttpError } from '../../resources/js/transports/types'
import {
    createColumnSchema,
    createFilterSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import type { TableHttpClient, TableHttpRequest, TableHttpResponse } from '../../resources/js/types/transport'
import type {
    FrozenSnapshotDiffResponse,
    FrozenSnapshotSummary,
    FrozenSnapshotViewPayload,
} from '../../resources/js/types/wire'

vi.mock('virtual:tabula-env', () => ({
    hasTanStackQuery: false,
    createTanStackQueryTransport: undefined,
}))

interface MockHttpCall {
    config: TableHttpRequest
}

interface MockHttpResult {
    status: number
    headers?: Headers | Record<string, string> | undefined
    data: unknown
}

function createMockHttpClient(
    responder: (config: TableHttpRequest) => Promise<MockHttpResult> | MockHttpResult,
) {
    const calls: MockHttpCall[] = []
    const client: TableHttpClient = {
        async request<TResponse = unknown>(
            config: TableHttpRequest,
        ): Promise<TableHttpResponse<TResponse>> {
            calls.push({ config })
            const res = await responder(config)
            return {
                status: res.status,
                headers: res.headers ?? {},
                data: res.data,
            } as TableHttpResponse<TResponse>
        },
    }
    return { client, calls }
}

function makeSnapshotSummary(
    overrides: Partial<FrozenSnapshotSummary> = {},
): FrozenSnapshotSummary {
    return {
        id: 'snap_01JXYZ',
        table_name: 'orders',
        period_label: 'Q3 2026 Close',
        description: 'Quarter-end ledger close',
        status: 'ready',
        frozen_at: '2026-09-30T23:59:59Z',
        row_count: 42,
        blob_size_bytes: 2048,
        compression: 'gzip',
        masked_mode: 'redacted',
        content_hash: 'abcdef1234567890abcdef1234567890',
        signing_key_id: 'v1',
        signature_fingerprint: 'sigfp1234567890',
        created_by_name: 'Alice Controller',
        required_sign_offs: 1,
        sign_offs: [],
        signed_off_at: null,
        is_permanently_locked: false,
        locked_until: null,
        is_locked: false,
        can_sign_off: true,
        can_delete: true,
        query_state: {
            filters: { status: 'closed' },
            search: '',
            sort: [{ column: 'id', direction: 'asc' }],
        },
        ...overrides,
    }
}

function makeViewPayload(
    overrides: Partial<FrozenSnapshotViewPayload> = {},
): FrozenSnapshotViewPayload {
    const summary = makeSnapshotSummary(overrides.frozen_snapshot)
    return {
        contract_version: 1,
        frozen_snapshot: summary,
        integrity: {
            status: 'verified',
            checked_at: '2026-10-01T00:05:00Z',
            reason: null,
        },
        read_only: true,
        columns: [
            {
                key: 'id',
                label: 'ID',
                component: 'tabula:number',
                align: 'right',
                sortable: true,
                masked: false,
            },
            {
                key: 'amount',
                label: 'Amount',
                component: 'tabula:money',
                align: 'right',
                sortable: true,
                masked: false,
            },
            {
                key: 'tax_id',
                label: 'Tax ID',
                component: 'tabula:masked-text',
                align: 'left',
                sortable: false,
                masked: true,
            },
        ],
        data: [
            createTableRow({
                _key: '101',
                cells: { id: 101, amount: 50000, tax_id: '***-**-1234' },
            }),
        ],
        summaries: {
            amount: [{ key: 'sum', label: 'Total', value: 50000, scope: 'filtered' }],
        },
        meta: {
            mode: 'offset',
            current_page: 1,
            per_page: 25,
            total: 42,
            total_is_estimate: false,
            total_capped: false,
            from: 1,
            to: 25,
            last_page: 2,
            next_cursor: null,
            prev_cursor: null,
            has_more: true,
            has_previous: false,
        },
        ...overrides,
    }
}

describe('useFrozenSnapshots & useServerTable Archive Mode', () => {
    beforeEach(() => {
        window.history.replaceState(null, '', '/')
        window.localStorage.clear()
    })

    afterEach(() => {
        vi.useRealTimers()
        vi.restoreAllMocks()
    })

    it('buildFrozenSnapshotUrl appends paths cleanly before query parameters', () => {
        expect(buildFrozenSnapshotUrl('/tables/orders/frozen-snapshots/')).toBe(
            '/tables/orders/frozen-snapshots',
        )
        expect(
            buildFrozenSnapshotUrl(
                '/tables/orders/scoped/items?tenant=acme&tab=open',
                'snap/01',
                'sign-off',
            ),
        ).toBe('/tables/orders/scoped/items/snap%2F01/sign-off?tenant=acme&tab=open')
    })

    it('performs zero HTTP requests and creates zero timers when disabled', async () => {
        const payload = createTablePayload({
            schema: { capabilities: { frozen_snapshots: false } },
            endpoints: { frozen_snapshots: null },
        })
        const { client, calls } = createMockHttpClient(() => ({ status: 200, data: {} }))

        const scope = effectScope()
        const state = scope.run(() =>
            useFrozenSnapshots({
                schema: computed(() => payload.schema),
                endpoints: computed(() => payload.endpoints),
                liveQueryState: shallowRef(payload.state),
                httpClient: client,
            }),
        )!

        expect(state.isEnabled.value).toBe(false)
        expect(state.isArchiveMode.value).toBe(false)

        await state.fetchSnapshots()
        await state.captureSnapshot({ period_label: 'Q1' })
        await state.openSnapshot('snap_1')
        await state.signOffSnapshot('snap_1', { attestation_note: 'ok' })
        await state.exportSnapshot('snap_1', 'csv')
        await state.loadLiveDiff('snap_1')
        const deleted = await state.deleteSnapshot('snap_1')

        expect(deleted).toBe(false)
        expect(calls).toHaveLength(0)

        scope.stop()
    })

    it('captures sync 201 and polls queued 202 capture until terminal ready and cleans up on dispose', async () => {
        vi.useFakeTimers()

        const syncSnap = makeSnapshotSummary({ id: 'snap_sync', period_label: 'Sept Close' })
        const queuedSnap = makeSnapshotSummary({
            id: 'snap_queued',
            period_label: 'Annual Close',
            status: 'ready',
        })
        let statusPollCount = 0

        const { client, calls } = createMockHttpClient((config) => {
            if (config.method === 'POST' && config.url === '/tables/orders/frozen-snapshots') {
                const body = config.body as { period_label: string }
                if (body.period_label === 'Sept Close') {
                    return {
                        status: 201,
                        data: {
                            snapshot: syncSnap,
                            integrity: { status: 'verified', checked_at: '2026-10-01T00:00:00Z', reason: null },
                        },
                    }
                }
                return {
                    status: 202,
                    data: {
                        snapshot_id: 'snap_queued',
                        status: 'pending',
                        status_url: '/tables/orders/frozen-snapshots/snap_queued/status',
                        poll_interval_ms: 1500,
                    },
                }
            }

            if (
                config.method === 'GET' &&
                config.url === '/tables/orders/frozen-snapshots/snap_queued/status'
            ) {
                statusPollCount++
                if (statusPollCount === 1) {
                    return {
                        status: 200,
                        data: {
                            snapshot_id: 'snap_queued',
                            status: 'capturing',
                            row_count: 1000,
                            error_message: null,
                            snapshot: null,
                        },
                    }
                }
                return {
                    status: 200,
                    data: {
                        snapshot_id: 'snap_queued',
                        status: 'ready',
                        row_count: 5000,
                        error_message: null,
                        snapshot: queuedSnap,
                    },
                }
            }

            if (config.method === 'GET' && config.url.startsWith('/tables/orders/frozen-snapshots')) {
                return {
                    status: 200,
                    data: {
                        data: [queuedSnap, syncSnap],
                        meta: { current_page: 1, per_page: 20, total: 2, last_page: 1 },
                    },
                }
            }

            return { status: 404, data: {} }
        })

        const payload = createTablePayload({
            schema: { capabilities: { frozen_snapshots: true } },
            endpoints: { frozen_snapshots: '/tables/orders/frozen-snapshots' },
        })

        const scope = effectScope()
        const state = scope.run(() =>
            useFrozenSnapshots({
                schema: computed(() => payload.schema),
                endpoints: computed(() => payload.endpoints),
                liveQueryState: shallowRef(payload.state),
                httpClient: client,
            }),
        )!

        // 1. Sync 201 capture
        const created = await state.captureSnapshot({
            period_label: 'Sept Close',
            description: 'Monthly',
            retention_days: 90,
        })
        expect(created?.id).toBe('snap_sync')
        expect(state.snapshots.value).toHaveLength(1)
        expect(state.isCapturing.value).toBe(false)
        expect(calls[0]?.config.idempotencyKey).toBeTruthy()

        // 2. Queued 202 capture + polling
        const queued = await state.captureSnapshot({ period_label: 'Annual Close' })
        expect(queued).toBeNull()
        expect(state.isCapturing.value).toBe(true)
        expect(state.captureJobStatus.value).toBe('pending')

        await vi.advanceTimersByTimeAsync(1500)
        expect(statusPollCount).toBe(1)
        expect(state.captureJobStatus.value).toBe('capturing')

        await vi.advanceTimersByTimeAsync(1500)
        expect(statusPollCount).toBe(2)
        expect(state.captureJobStatus.value).toBe('ready')
        expect(state.isCapturing.value).toBe(false)
        expect(state.snapshots.value[0]?.id).toBe('snap_queued')

        // 3. Scope disposal cancels active timers
        await state.captureSnapshot({ period_label: 'Annual Close' })
        const callsBeforeDispose = calls.length
        scope.stop()
        await vi.advanceTimersByTimeAsync(5000)
        expect(calls.length).toBe(callsBeforeDispose)
    })

    it('polls two consecutive 202 queued captures to completion without stale poller epoch lockouts', async () => {
        vi.useFakeTimers()

        const snap1 = makeSnapshotSummary({ id: 'snap_q1', period_label: 'Q1 Close', status: 'ready' })
        const snap2 = makeSnapshotSummary({ id: 'snap_q2', period_label: 'Q2 Close', status: 'ready' })
        const pollsById: Record<string, number> = { snap_q1: 0, snap_q2: 0 }

        const { client } = createMockHttpClient((config) => {
            if (config.method === 'POST' && config.url === '/tables/orders/frozen-snapshots') {
                const body = config.body as { period_label: string }
                const id = body.period_label === 'Q1 Close' ? 'snap_q1' : 'snap_q2'
                return {
                    status: 202,
                    data: {
                        snapshot_id: id,
                        status: 'pending',
                        status_url: `/tables/orders/frozen-snapshots/${id}/status`,
                        poll_interval_ms: 1000,
                    },
                }
            }

            if (config.method === 'GET' && config.url.endsWith('/status')) {
                const id = config.url.includes('snap_q1') ? 'snap_q1' : 'snap_q2'
                pollsById[id] = (pollsById[id] ?? 0) + 1
                if (pollsById[id] === 1) {
                    return {
                        status: 200,
                        data: {
                            snapshot_id: id,
                            status: 'capturing',
                            row_count: 100,
                            error_message: null,
                            snapshot: null,
                        },
                    }
                }
                return {
                    status: 200,
                    data: {
                        snapshot_id: id,
                        status: 'ready',
                        row_count: 250,
                        error_message: null,
                        snapshot: id === 'snap_q1' ? snap1 : snap2,
                    },
                }
            }

            if (config.method === 'GET' && config.url.startsWith('/tables/orders/frozen-snapshots')) {
                const list = (pollsById['snap_q2'] ?? 0) >= 2 ? [snap2, snap1] : [snap1]
                return {
                    status: 200,
                    data: {
                        data: list,
                        meta: { current_page: 1, per_page: 20, total: list.length, last_page: 1 },
                    },
                }
            }

            return { status: 404, data: {} }
        })

        const payload = createTablePayload({
            schema: { capabilities: { frozen_snapshots: true } },
            endpoints: { frozen_snapshots: '/tables/orders/frozen-snapshots' },
        })

        const scope = effectScope()
        const state = scope.run(() =>
            useFrozenSnapshots({
                schema: computed(() => payload.schema),
                endpoints: computed(() => payload.endpoints),
                liveQueryState: shallowRef(payload.state),
                httpClient: client,
            }),
        )!

        // First queued capture
        await state.captureSnapshot({ period_label: 'Q1 Close' })
        expect(state.isCapturing.value).toBe(true)
        await vi.advanceTimersByTimeAsync(1000)
        expect(state.captureJobStatus.value).toBe('capturing')
        await vi.advanceTimersByTimeAsync(1000)
        expect(state.captureJobStatus.value).toBe('ready')
        expect(state.isCapturing.value).toBe(false)
        expect(state.snapshots.value.map((s) => s.id)).toEqual(['snap_q1'])

        // Second consecutive queued capture reuses cached capturePoller
        await state.captureSnapshot({ period_label: 'Q2 Close' })
        expect(state.isCapturing.value).toBe(true)
        expect(state.captureJobStatus.value).toBe('pending')

        await vi.advanceTimersByTimeAsync(1000)
        expect(pollsById['snap_q2']).toBe(1)
        expect(state.captureJobStatus.value).toBe('capturing')

        await vi.advanceTimersByTimeAsync(1000)
        expect(pollsById['snap_q2']).toBe(2)
        expect(state.captureJobStatus.value).toBe('ready')
        expect(state.isCapturing.value).toBe(false)
        expect(state.snapshots.value.map((s) => s.id)).toEqual(['snap_q2', 'snap_q1'])

        scope.stop()
    })

    it('handles signOffSnapshot, exportSnapshot download, loadLiveDiff, and 423 Locked delete', async () => {
        const snap = makeSnapshotSummary({ id: 'snap_1', is_locked: true, can_delete: true })
        const signed = makeSnapshotSummary({
            id: 'snap_1',
            status: 'signed_off',
            can_sign_off: false,
            sign_offs: [
                {
                    id: 'so_1',
                    signer_name: 'Bob CFO',
                    sign_off_role: 'cfo',
                    attestation_note: 'Verified tie-out',
                    signed_at: '2026-10-01T01:00:00Z',
                },
            ],
        })
        const diffRes: FrozenSnapshotDiffResponse = {
            snapshot_id: 'snap_1',
            integrity: { status: 'verified', checked_at: '2026-10-01T01:05:00Z', reason: null },
            frozen_row_count: 10,
            live_row_count: 11,
            added_count: 1,
            removed_count: 0,
            modified_count: 1,
            unchanged_count: 9,
            summary_deltas: {
                amount: [{ key: 'sum', label: 'Total', frozen: 1000, live: 1500, delta: 500, delta_percent: 50 }],
            },
            changes: [],
            meta: {
                mode: 'offset',
                current_page: 1,
                per_page: 25,
                total: 2,
                total_is_estimate: false,
                total_capped: false,
                from: 1,
                to: 2,
                last_page: 1,
                next_cursor: null,
                prev_cursor: null,
                has_more: false,
                has_previous: false,
            },
        }

        if (typeof URL.createObjectURL !== 'function') {
            Object.defineProperty(URL, 'createObjectURL', {
                value: vi.fn(() => 'blob:mock-url'),
                configurable: true,
                writable: true,
            })
        }
        if (typeof URL.revokeObjectURL !== 'function') {
            Object.defineProperty(URL, 'revokeObjectURL', {
                value: vi.fn(),
                configurable: true,
                writable: true,
            })
        }
        const createObjectUrlSpy = vi.spyOn(URL, 'createObjectURL').mockReturnValue('blob:mock-url')
        vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => {})
        vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {})

        const { client } = createMockHttpClient((config) => {
            if (config.method === 'GET' && config.url === '/tables/orders/frozen-snapshots') {
                return {
                    status: 200,
                    data: {
                        data: [snap],
                        meta: { current_page: 1, per_page: 20, total: 1, last_page: 1 },
                    },
                }
            }
            if (config.method === 'POST' && config.url === '/tables/orders/frozen-snapshots/snap_1/sign-off') {
                return {
                    status: 200,
                    data: {
                        snapshot: signed,
                        integrity: { status: 'verified', checked_at: '2026-10-01T01:00:00Z', reason: null },
                    },
                }
            }
            if (config.method === 'POST' && config.url === '/tables/orders/frozen-snapshots/snap_1/export') {
                return {
                    status: 200,
                    data: {
                        mode: 'download',
                        blob: new Blob(['id,amount\n1,500'], { type: 'text/csv' }),
                        filename: 'orders-snap_1.csv',
                    },
                }
            }
            if (config.method === 'GET' && config.url.startsWith('/tables/orders/frozen-snapshots/snap_1/diff')) {
                return { status: 200, data: diffRes }
            }
            if (config.method === 'DELETE' && config.url === '/tables/orders/frozen-snapshots/snap_1') {
                throw new TableHttpError({
                    status: 423,
                    message: 'Snapshot is under an immutable retention hold until 2033.',
                    code: 'frozen_snapshot_locked',
                    data: {
                        message: 'Snapshot is under an immutable retention hold until 2033.',
                        code: 'frozen_snapshot_locked',
                        error_code: 'frozen_snapshot_locked',
                        is_permanently_locked: false,
                        locked_until: '2033-10-01T00:00:00Z',
                    },
                })
            }
            return { status: 404, data: {} }
        })

        const payload = createTablePayload({
            schema: { capabilities: { frozen_snapshots: true } },
            endpoints: { frozen_snapshots: '/tables/orders/frozen-snapshots' },
        })

        const scope = effectScope()
        const state = scope.run(() =>
            useFrozenSnapshots({
                schema: computed(() => payload.schema),
                endpoints: computed(() => payload.endpoints),
                liveQueryState: shallowRef(payload.state),
                httpClient: client,
            }),
        )!

        await state.fetchSnapshots()
        expect(state.snapshots.value).toHaveLength(1)

        const updated = await state.signOffSnapshot('snap_1', {
            sign_off_role: 'cfo',
            attestation_note: 'Verified tie-out',
        })
        expect(updated?.status).toBe('signed_off')
        expect(state.snapshots.value[0]?.sign_offs).toHaveLength(1)

        await state.exportSnapshot('snap_1', 'csv')
        expect(createObjectUrlSpy).toHaveBeenCalledTimes(1)

        await state.loadLiveDiff('snap_1', 1, 'modified')
        expect(state.diffResult.value?.added_count).toBe(1)

        const deleted = await state.deleteSnapshot('snap_1')
        expect(deleted).toBe(false)
        expect(state.error.value).toContain('immutable retention hold')
        expect(state.snapshots.value).toHaveLength(1)

        scope.stop()
    })

    it('projects Archive Mode in useServerTable, routes search/sort/page to archive, blocks live mutations, and restores live state on exit', async () => {
        vi.useFakeTimers()

        const transport = createMockTransport()
        const requestedUrls: string[] = []
        const { client } = createMockHttpClient((config) => {
            requestedUrls.push(`${config.method} ${config.url}`)
            if (config.url.includes('/frozen-snapshots/snap_q3')) {
                const urlObj = new URL(config.url, 'http://localhost')
                const page = Number(urlObj.searchParams.get('page') ?? '1')
                const search = urlObj.searchParams.get('search') ?? ''
                return {
                    status: 200,
                    data: makeViewPayload({
                        frozen_snapshot: makeSnapshotSummary({ id: 'snap_q3' }),
                        data: [
                            createTableRow({
                                _key: `frozen_${page}_${search || 'all'}`,
                                cells: { id: 999, amount: 12345, tax_id: '***' },
                            }),
                        ],
                        meta: {
                            mode: 'offset',
                            current_page: page,
                            per_page: Number(urlObj.searchParams.get('per_page') ?? '25'),
                            total: 42,
                            total_is_estimate: false,
                            total_capped: false,
                            from: 1,
                            to: 25,
                            last_page: 2,
                            next_cursor: null,
                            prev_cursor: null,
                            has_more: page < 2,
                            has_previous: page > 1,
                        },
                    }),
                }
            }
            return { status: 404, data: {} }
        })

        const payload = createTablePayload({
            schema: {
                name: 'orders',
                capabilities: {
                    frozen_snapshots: true,
                    batch_cell_editing: true,
                    row_selection: true,
                    component_interactions: true,
                    exports: true,
                    imports: true,
                    reorderable: true,
                    saved_views: true,
                    search: true,
                },
                search: { placeholder: 'Search...', debounce_ms: 150, min_length: 1, max_length: 100 },
                row_actions: [
                    {
                        key: 'approve',
                        label: 'Approve',
                        type: 'function',
                        icon: null,
                        variant: 'default',
                        confirm: null,
                        fields: [],
                        route: null,
                        frontend: null,
                    },
                ],
                bulk_actions: [
                    {
                        key: 'bulk_pay',
                        label: 'Pay',
                        type: 'function',
                        icon: null,
                        variant: 'default',
                        confirm: null,
                        fields: [],
                        route: null,
                        frontend: null,
                    },
                ],
                quick_create: { position: 'top', fields: [] },
                tabs: [{ key: 'open', label: 'Open', badge_tone: 'neutral', defaults: null }],
            },
            columns: [
                createColumnSchema({ key: 'id', label: 'ID', sortable: true }),
                createColumnSchema({
                    key: 'tax_id',
                    label: 'Tax ID',
                    component: { name: 'tabula:masked-text', props: { revealable: true } },
                }),
            ],
            filters: [createFilterSchema({ key: 'status', label: 'Status', type: 'select', options: [] })],
            rows: [createTableRow({ _key: 'live_1', cells: { id: 1, tax_id: '12-34' } })],
            state: {
                page: 2,
                per_page: 25,
                search: 'live-term',
                filters: { status: 'open' },
                tab: 'open',
            },
            endpoints: {
                frozen_snapshots: '/tables/orders/frozen-snapshots',
                set: '/tables/orders/set',
                export: '/tables/orders/export',
            },
        })

        const scope = effectScope()
        const tableState = scope.run(() =>
            useServerTable(() => payload, {
                transport,
                httpClient: client,
                syncUrl: false,
            }),
        )!

        expect(tableState.rows.value[0]?._key).toBe('live_1')

        // Enter Archive Mode
        await tableState.frozenSnapshots!.openSnapshot('snap_q3')

        expect(tableState.frozenSnapshots!.isArchiveMode.value).toBe(true)
        expect(tableState.rows.value[0]?._key).toBe('frozen_1_all')
        expect(tableState.summaries.value['amount']?.[0]?.value).toBe(50000)

        // Capabilities & PII reveal stripped in archive overlay
        expect(tableState.schema.value.capabilities.batch_cell_editing).toBe(false)
        expect(tableState.schema.value.capabilities.row_selection).toBe(false)
        expect(tableState.schema.value.capabilities.component_interactions).toBe(false)
        expect(tableState.schema.value.capabilities.exports).toBe(false)
        expect(tableState.schema.value.row_actions).toHaveLength(0)
        expect(tableState.schema.value.bulk_actions).toHaveLength(0)
        expect(tableState.schema.value.quick_create).toBeNull()
        const maskedCol = tableState.schema.value.columns.find((c) => c.key === 'tax_id')
        expect(maskedCol?.component.props['revealable']).toBe(false)
        expect(maskedCol?.component.interactions).toEqual([])

        const getCallsBeforeNav = transport.getCalls.length
        const setCallsBeforeNav = transport.setCalls.length

        // Route pagination, search, sort to frozen endpoint
        tableState.setPage(2)
        await vi.runAllTimersAsync()
        expect(tableState.queryState.value.page).toBe(2)
        expect(requestedUrls.some((u) => u.includes('/frozen-snapshots/snap_q3?page=2'))).toBe(true)

        tableState.toggleSort('amount')
        await vi.runAllTimersAsync()
        expect(
            requestedUrls.some(
                (u) => u.includes('sort=amount%3Adesc') || u.includes('sort=amount:desc'),
            ),
        ).toBe(true)

        tableState.setSearch('inv-99')
        await vi.advanceTimersByTimeAsync(200)
        expect(requestedUrls.some((u) => u.includes('search=inv-99'))).toBe(true)

        // Live mutations short-circuit cleanly
        tableState.setFilter('status', 'paid')
        tableState.clearAllFilters()
        tableState.setTab('open')
        tableState.setViewMode('kanban')
        tableState.applyView('any')
        tableState.stageCellChange('frozen_1_all', 'amount', 0)
        await tableState.commitBatchChanges()
        await tableState.invokeCellInteraction('frozen_1_all', 'amount', 'edit', {})
        await tableState.triggerAction(
            {
                key: 'bulk_pay',
                label: 'Pay',
                type: 'function',
                icon: null,
                variant: 'default',
                confirm: null,
                fields: [],
                route: null,
                frontend: null,
            },
            'bulk',
        )
        await tableState.reorderRows(['frozen_1_all'])
        tableState.toggleRowSelection(tableState.rows.value[0]!)
        await tableState.saveView({ name: 'hack' })

        expect(transport.getCalls.length).toBe(getCallsBeforeNav)
        expect(transport.setCalls.length).toBe(setCallsBeforeNav)

        // Exit Archive Mode restores untouched live state
        tableState.frozenSnapshots!.exitArchiveMode()
        expect(tableState.frozenSnapshots!.isArchiveMode.value).toBe(false)
        expect(tableState.rows.value[0]?._key).toBe('live_1')
        expect(tableState.queryState.value.page).toBe(2)
        expect(tableState.queryState.value.search).toBe('live-term')
        expect(tableState.queryState.value.filters).toEqual({ status: 'open' })
        expect(tableState.schema.value.capabilities.batch_cell_editing).toBe(true)

        scope.stop()
    })

    it('skips archive list, view, diff, and status-polling requests when can_view is false', async () => {
        const { client, calls } = createMockHttpClient((config) => {
            if (config.method === 'POST' && config.url === '/tables/orders/frozen-snapshots') {
                const body = config.body as { period_label: string }
                if (body.period_label === 'Sync Blind') {
                    return {
                        status: 201,
                        data: {
                            snapshot: makeSnapshotSummary({ id: 'snap_sync_blind', period_label: 'Sync Blind' }),
                            integrity: { status: 'verified', checked_at: '2026-11-01T00:00:00Z', reason: null },
                        },
                    }
                }
                return {
                    status: 202,
                    data: {
                        snapshot_id: 'snap_queued_blind',
                        status: 'pending',
                        status_url: '/tables/orders/frozen-snapshots/snap_queued_blind/status',
                        poll_interval_ms: 1500,
                    },
                }
            }
            return { status: 403, data: { message: 'This action is unauthorized.' } }
        })

        const payload = createTablePayload({
            schema: {
                capabilities: { frozen_snapshots: true },
            },
            endpoints: { frozen_snapshots: '/tables/orders/frozen-snapshots' },
        })
        payload.schema.frozen_snapshots = {
            can_create: true,
            can_view: false,
            can_sign_off: false,
            can_delete: false,
            can_export: false,
            export_formats: [],
            can_diff_live: false,
            require_period_label: true,
            require_attestation_note: false,
            sign_off_roles: [],
            required_sign_offs: 1,
            disallow_creator_sign_off: false,
            default_retention_days: 30,
            is_permanently_locked: false,
            max_rows: 50000,
        }

        const scope = effectScope()
        const state = scope.run(() =>
            useFrozenSnapshots({
                schema: computed(() => payload.schema),
                endpoints: computed(() => payload.endpoints),
                liveQueryState: shallowRef(payload.state),
                httpClient: client,
            }),
        )!

        await state.fetchSnapshots()
        await state.openSnapshot('snap_1')
        await state.loadLiveDiff('snap_1')
        expect(calls).toHaveLength(0)

        const syncResult = await state.captureSnapshot({ period_label: 'Sync Blind' })
        expect(syncResult?.id).toBe('snap_sync_blind')
        expect(state.captureJobStatus.value).toBe('ready')
        expect(state.error.value).toBeNull()

        const queuedResult = await state.captureSnapshot({ period_label: 'Queued Blind' })
        expect(queuedResult).toBeNull()
        expect(state.captureJobStatus.value).toBe('pending')
        expect(state.isCapturing.value).toBe(false)
        expect(state.error.value).toBeNull()
        expect(calls.filter((c) => c.config.method === 'GET')).toHaveLength(0)

        scope.stop()
    })

    it('preserves live client preferences in localStorage when paused or in Archive Mode', async () => {
        vi.useFakeTimers()

        const storageKey = 'tabula:orders:orders:v1'
        const initialEnvelope = {
            density: 'spacious',
            per_page: 50,
            wrap_mode: 'wrap',
            formatting_rules: [
                {
                    id: 'rule_1',
                    column: 'amount',
                    operator: 'gt',
                    value: 1000,
                    style: 'highlight',
                    tone: 'warning',
                },
            ],
            columns: {
                visible: ['id', 'amount'],
                order: ['id', 'amount'],
                pinned: { left: ['id'], right: [] },
                widths: { id: 180 },
            },
        }
        window.localStorage.setItem(storageKey, JSON.stringify(initialEnvelope))

        const transport = createMockTransport()
        const { client } = createMockHttpClient((config) => {
            if (config.url.includes('/frozen-snapshots/snap_prefs')) {
                return {
                    status: 200,
                    data: makeViewPayload({
                        frozen_snapshot: makeSnapshotSummary({ id: 'snap_prefs' }),
                    }),
                }
            }
            return { status: 404, data: {} }
        })

        const payload = createTablePayload({
            schema: {
                name: 'orders',
                schema_version: 1,
                preference_driver: 'client',
                default_density: 'comfortable',
                per_page_options: [15, 25, 50],
                capabilities: {
                    frozen_snapshots: true,
                    conditional_formatting: true,
                    column_visibility: true,
                    column_ordering: true,
                    column_pinning: true,
                    column_resizing: true,
                    density_toggle: true,
                },
            },
            columns: [
                createColumnSchema({ key: 'id', label: 'ID', toggleable: true, pinnable: true }),
                createColumnSchema({ key: 'amount', label: 'Amount', toggleable: true, pinnable: true }),
            ],
            rows: [createTableRow({ _key: 'live_1', cells: { id: 1, amount: 500 } })],
            endpoints: {
                frozen_snapshots: '/tables/orders/frozen-snapshots',
                set: '/tables/orders/set',
            },
        })

        let tableState!: ReturnType<typeof useServerTable>
        const Harness = defineComponent({
            setup() {
                tableState = useServerTable(() => payload, {
                    transport,
                    httpClient: client,
                    syncUrl: false,
                })
                return () => h('div', { 'data-density': tableState.density.value })
            },
        })

        const wrapper = mount(Harness)
        await flushPromises()

        expect(tableState.density.value).toBe('spacious')
        expect(tableState.wrapMode.value).toBe('wrap')

        // Enter Archive Mode — live preferences must be untouched during mutations and unmount
        await tableState.frozenSnapshots!.openSnapshot('snap_prefs')
        expect(tableState.frozenSnapshots!.isArchiveMode.value).toBe(true)

        tableState.setDensity('compact')
        tableState.setWrapMode('truncate')
        tableState.setColumnWrapMode?.('id', 'wrap')
        tableState.autoFitColumn('id', 320)
        await tableState.savePreferences()
        await tableState.resetPreferences()
        await vi.advanceTimersByTimeAsync(500)

        // Even unmounting while still in Archive Mode must not flush overwritten preferences
        wrapper.unmount()

        const persistedRaw = window.localStorage.getItem(storageKey)
        expect(persistedRaw).not.toBeNull()
        const persisted = JSON.parse(persistedRaw!) as typeof initialEnvelope
        expect(persisted.density).toBe('spacious')
        expect(persisted.per_page).toBe(50)
        expect(persisted.wrap_mode).toBe('wrap')
        expect(persisted.formatting_rules).toHaveLength(1)
        expect(persisted.columns.visible).toEqual(['id', 'amount'])

        // Direct useClientPreferences paused test (including wrap watch + save/reset early-return)
        const paused = shallowRef(false)
        const sessionPayload = createTablePayload({
            schema: {
                name: 'orders_session',
                schema_version: 1,
                preference_driver: 'session',
            },
            columns: [createColumnSchema({ key: 'id', label: 'ID' })],
        })
        const wrapMode = shallowRef<'truncate' | 'wrap'>('truncate')
        const columnVisibility = shallowRef({ id: true })
        const columnOrder = shallowRef(['id'])
        const columnPinning = shallowRef({ start: [], end: [] })
        const columnSizing = shallowRef({})
        const density = shallowRef<'compact' | 'comfortable' | 'spacious'>('comfortable')
        const columnWrapModes = shallowRef<Record<string, 'truncate' | 'wrap'>>({})

        let prefs!: ReturnType<typeof useClientPreferences>
        const DirectHarness = defineComponent({
            setup() {
                prefs = useClientPreferences({
                    schema: computed(() => sessionPayload.schema),
                    dynamic: computed(() => sessionPayload.dynamic),
                    endpoints: computed(() => sessionPayload.endpoints),
                    transport,
                    paused,
                    columnVisibility,
                    columnOrder,
                    columnPinning,
                    columnSizing,
                    density,
                    wrapMode,
                    columnWrapModes,
                    perPage: computed(() => 25),
                    onPerPageChange: vi.fn(),
                })
                return () => h('div')
            },
        })
        const directWrapper = mount(DirectHarness)
        await flushPromises()

        const sessionKey = prefs.getStorageKey()
        window.localStorage.setItem(sessionKey, JSON.stringify({ wrap_mode: 'truncate' }))
        paused.value = true
        wrapMode.value = 'wrap'
        await nextTick()
        await prefs.savePreferences()
        await prefs.resetPreferences()
        expect(JSON.parse(window.localStorage.getItem(sessionKey)!).wrap_mode).toBe('truncate')
        expect(transport.setCalls).toHaveLength(0)

        directWrapper.unmount()
    })

    it('isolates command_palette, broadcast, empty_state.action, Cmd+K, and initialSource reload in Archive Mode', async () => {
        const transport = createMockTransport()
        const { client } = createMockHttpClient((config) => {
            if (config.url.includes('/frozen-snapshots/snap_overlay')) {
                return {
                    status: 200,
                    data: makeViewPayload({
                        frozen_snapshot: makeSnapshotSummary({ id: 'snap_overlay' }),
                    }),
                }
            }
            return { status: 404, data: {} }
        })

        const basePayload = createTablePayload({
            schema: {
                name: 'orders',
                command_palette: true,
                broadcast: {
                    channel: 'orders.1',
                    mode: 'auto_refresh',
                    events: ['OrderUpdated'],
                },
                empty_state: {
                    heading: 'No orders yet',
                    description: 'Create your first order.',
                    icon: null,
                    action: {
                        key: 'create_order',
                        label: 'Create Order',
                        type: 'function',
                        icon: null,
                        variant: 'primary',
                        confirm: null,
                        fields: [],
                        route: null,
                        frontend: null,
                    },
                    filtered_heading: 'No matching orders',
                    filtered_description: 'Adjust filters.',
                },
                capabilities: {
                    frozen_snapshots: true,
                    keyboard_navigation: true,
                    search: true,
                },
            },
            columns: [createColumnSchema({ key: 'id', label: 'ID' })],
            rows: [createTableRow({ _key: 'live_1', cells: { id: 1 } })],
            endpoints: {
                frozen_snapshots: '/tables/orders/frozen-snapshots',
            },
        })

        const initialSource = shallowRef(basePayload)
        const scope = effectScope()
        const tableState = scope.run(() =>
            useServerTable(initialSource, {
                transport,
                httpClient: client,
                syncUrl: false,
            }),
        )!

        // Live mode: command_palette, broadcast, empty_state.action active, Cmd+K toggles palette
        expect(tableState.schema.value.command_palette).toBe(true)
        expect(tableState.schema.value.broadcast).not.toBeNull()
        expect(tableState.schema.value.empty_state.action).not.toBeNull()

        const liveCmdK = new KeyboardEvent('keydown', { key: 'k', metaKey: true, cancelable: true })
        tableState.handleTableKeydown(liveCmdK)
        expect(liveCmdK.defaultPrevented).toBe(true)
        expect(tableState.isCommandPaletteOpen.value).toBe(true)

        // Entering Archive Mode clears open palette & strips command_palette, broadcast, empty_state.action
        await tableState.frozenSnapshots!.openSnapshot('snap_overlay')
        expect(tableState.frozenSnapshots!.isArchiveMode.value).toBe(true)
        expect(tableState.isCommandPaletteOpen.value).toBe(false)
        expect(tableState.schema.value.command_palette).toBe(false)
        expect(tableState.schema.value.broadcast).toBeNull()
        expect(tableState.schema.value.empty_state.action).toBeNull()
        expect(tableState.schema.value.empty_state.heading).toBe('No orders yet')

        // Cmd+K, Ctrl+K, and openCommandPalette() are suppressed in Archive Mode
        const archiveMetaK = new KeyboardEvent('keydown', { key: 'k', metaKey: true, cancelable: true })
        tableState.handleTableKeydown(archiveMetaK)
        expect(archiveMetaK.defaultPrevented).toBe(false)
        expect(tableState.isCommandPaletteOpen.value).toBe(false)

        const archiveCtrlK = new KeyboardEvent('keydown', { key: 'k', ctrlKey: true, cancelable: true })
        tableState.handleTableKeydown(archiveCtrlK)
        expect(archiveCtrlK.defaultPrevented).toBe(false)
        expect(tableState.isCommandPaletteOpen.value).toBe(false)

        tableState.openCommandPalette()
        expect(tableState.isCommandPaletteOpen.value).toBe(false)

        // Archive search input is populated, then initialSource reloads -> exits Archive Mode & clears archiveSearchInput
        tableState.setSearch('inv-404')
        expect(tableState.searchInput.value).toBe('inv-404')

        initialSource.value = createTablePayload({
            schema: basePayload.schema,
            columns: basePayload.schema.columns,
            rows: [createTableRow({ _key: 'live_2', cells: { id: 2 } })],
            endpoints: basePayload.endpoints,
        })
        await nextTick()

        expect(tableState.frozenSnapshots!.isArchiveMode.value).toBe(false)
        expect(tableState.rows.value[0]?._key).toBe('live_2')
        expect(tableState.searchInput.value).toBe('')
        expect(tableState.schema.value.command_palette).toBe(true)
        expect(tableState.schema.value.broadcast).not.toBeNull()
        expect(tableState.schema.value.empty_state.action).not.toBeNull()

        scope.stop()
    })
})

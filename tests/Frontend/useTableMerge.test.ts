import { flushPromises } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, nextTick, type EffectScope } from 'vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import { createMockTransport } from '../../resources/js/testing/createMockTransport'
import {
    createColumnSchema,
    createMergeAction,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing/createTablePayload'
import { createFetchTransport } from '../../resources/js/transports/fetchTransport'
import { TableHttpError } from '../../resources/js/transports/types'
import type {
    TableHttpClient,
    TableHttpRequest,
    TableHttpResponse,
} from '../../resources/js/types/transport'
import type { MergeRecordsPreviewResponse } from '../../resources/js/types/wire'

const { mockRouter } = vi.hoisted(() => ({
    mockRouter: {
        get: vi.fn(),
        reload: vi.fn(),
        prefetch: vi.fn(),
        visit: vi.fn(),
    },
}))

vi.mock('@inertiajs/vue3', async () => {
    const vue = await import('vue')
    return {
        router: mockRouter,
        Link: vue.defineComponent({
            name: 'InertiaLinkStub',
            props: {
                href: { type: String, required: true },
            },
            setup(props, { attrs, slots }) {
                return () => vue.h('a', { ...attrs, href: props.href }, slots['default']?.())
            },
        }),
    }
})

vi.mock('virtual:tabula-env', () => ({
    hasTanStackQuery: false,
    createTanStackQueryTransport: undefined,
}))

function buildMergePreview(
    overrides: Partial<MergeRecordsPreviewResponse> = {},
): MergeRecordsPreviewResponse {
    return {
        ok: true,
        kind: 'record_merge',
        action: 'merge_records',
        merge_token: 'tb_mrg_token_1',
        expires_at: '2026-12-09T20:30:00+00:00',
        recommended_master_key: 'tb1_c1',
        master_key: 'tb1_c1',
        duplicate_keys: ['tb1_c2'],
        records: [
            {
                _key: 'tb1_c1',
                _version: 'v1_a',
                display_label: 'Alice Primary',
                is_master: true,
                is_recommended_master: true,
                lock_holder: null,
            },
            {
                _key: 'tb1_c2',
                _version: 'v1_b',
                display_label: 'Alice Duplicate',
                is_master: false,
                is_recommended_master: false,
                lock_holder: null,
            },
        ],
        fields: [
            {
                key: 'name',
                label: 'Full Name',
                strategy: 'pick',
                allow_custom_input: false,
                has_difference: true,
                values_by_row: {
                    tb1_c1: { raw: 'Alice Primary', display: 'Alice Primary', is_empty: false },
                    tb1_c2: { raw: 'Alice Dup', display: 'Alice Dup', is_empty: false },
                },
                resolved_value: 'Alice Primary',
                resolved_display: 'Alice Primary',
                selected_source: 'row',
                selected_row_key: 'tb1_c1',
                validation_errors: [],
            },
            {
                key: 'email',
                label: 'Email',
                strategy: 'pick',
                allow_custom_input: true,
                has_difference: true,
                values_by_row: {
                    tb1_c1: { raw: 'alice@example.com', display: 'alice@example.com', is_empty: false },
                    tb1_c2: { raw: 'dup@example.com', display: 'dup@example.com', is_empty: false },
                },
                resolved_value: 'alice@example.com',
                resolved_display: 'alice@example.com',
                selected_source: 'row',
                selected_row_key: 'tb1_c1',
                validation_errors: [],
            },
            {
                key: 'tags',
                label: 'Tags',
                strategy: 'concat_unique',
                allow_custom_input: false,
                has_difference: true,
                values_by_row: {
                    tb1_c1: { raw: ['vip'], display: 'vip', is_empty: false },
                    tb1_c2: { raw: ['enterprise'], display: 'enterprise', is_empty: false },
                },
                resolved_value: ['vip', 'enterprise'],
                resolved_display: 'vip, enterprise',
                selected_source: 'strategy',
                selected_row_key: null,
                validation_errors: [],
            },
        ],
        relation_impacts: [
            {
                relation: 'orders',
                label: 'Orders',
                count: 5,
                overlap_count: 0,
                description: null,
                counts_by_row: { tb1_c2: 5 },
            },
        ],
        disposition: {
            mode: 'soft_delete',
            summary: '1 duplicate record(s) will be soft-deleted.',
        },
        conflicts: [],
        locks: [],
        requires_approval: false,
        approval_chain: null,
        danger_confirm: null,
        can_commit: true,
        ...overrides,
    }
}

describe('useTableMerge composable & bulk action gating (FEAT-43)', () => {
    const activeScopes: EffectScope[] = []

    function createScopedTable(...args: Parameters<typeof useServerTable>) {
        const scope = effectScope()
        activeScopes.push(scope)
        let instance: ReturnType<typeof useServerTable> | undefined
        scope.run(() => {
            instance = useServerTable(...args)
        })
        if (!instance) {
            throw new Error('Failed to create scoped table instance.')
        }
        return { scope, table: instance }
    }

    beforeEach(() => {
        window.history.replaceState(null, '', '/')
        mockRouter.get.mockReset()
        mockRouter.visit.mockReset()
    })

    afterEach(() => {
        while (activeScopes.length > 0) {
            activeScopes.pop()?.stop()
        }
        vi.useRealTimers()
        vi.restoreAllMocks()
    })

    it('keeps capabilities.record_merge disabled by default and omits Idempotency-Key on previewAction', async () => {
        const baselinePayload = createTablePayload()
        expect(baselinePayload.schema.capabilities.record_merge).toBe(false)

        const requests: TableHttpRequest[] = []
        const httpClient: TableHttpClient = {
            async request<TResponse = unknown>(
                input: TableHttpRequest,
            ): Promise<TableHttpResponse<TResponse>> {
                requests.push(input)
                return {
                    status: 200,
                    headers: {},
                    data: buildMergePreview() as TResponse,
                }
            },
        }
        const fetchTransport = createFetchTransport({ httpClient })
        const previewRes = await fetchTransport.previewAction?.('/tabula/contacts/action/preview', {
            scope: 'bulk',
            action: 'merge_records',
            keys: ['tb1_c1', 'tb1_c2'],
            row_versions: { tb1_c1: 'v1_a', tb1_c2: 'v1_b' },
        })
        expect(previewRes?.kind).toBe('record_merge')
        expect(requests).toHaveLength(1)
        expect(requests[0]?.method).toBe('POST')
        expect(requests[0]?.idempotencyKey).toBeUndefined()
    })

    it('enforces min_rows, max_records, select_all_matching, and cohort matching in canRunBulkAction / getBulkActionDisabledReason', async () => {
        const mergeAction = createMergeAction({
            min_rows: 2,
            max_rows: 3,
            max_records: 3,
            match_columns: ['tenant_id'],
            match_reason: 'All selected contacts must belong to the same tenant.',
        })

        const payload = createTablePayload({
            schema: {
                name: 'contacts',
                capabilities: {
                    row_selection: true,
                    select_all_matching: true,
                    record_merge: true,
                },
                selection: {
                    enabled: true,
                    select_all_matching: true,
                },
                bulk_actions: [mergeAction],
            },
            columns: [
                createColumnSchema({ key: 'id', label: 'ID' }),
                createColumnSchema({ key: 'name', label: 'Name' }),
            ],
            rows: [
                createTableRow({
                    _key: 'tb1_1',
                    _version: 'v1',
                    _selection_cohort: { tenant_id: 10 },
                    cells: { id: 1, name: 'Contact 1' },
                }),
                createTableRow({
                    _key: 'tb1_2',
                    _version: 'v2',
                    _selection_cohort: { tenant_id: 10 },
                    cells: { id: 2, name: 'Contact 2' },
                }),
                createTableRow({
                    _key: 'tb1_3',
                    _version: 'v3',
                    _selection_cohort: { tenant_id: 10 },
                    cells: { id: 3, name: 'Contact 3' },
                }),
                createTableRow({
                    _key: 'tb1_4',
                    _version: 'v4',
                    _selection_cohort: { tenant_id: 10 },
                    cells: { id: 4, name: 'Contact 4' },
                }),
                createTableRow({
                    _key: 'tb1_5',
                    _version: 'v5',
                    _selection_cohort: { tenant_id: 99 },
                    cells: { id: 5, name: 'Other Tenant' },
                }),
            ],
        })

        const transport = createMockTransport()
        const { table } = createScopedTable(payload, { transport, syncUrl: false })

        // 0 rows
        expect(table.canRunBulkAction(mergeAction)).toBe(false)
        expect(table.getBulkActionDisabledReason(mergeAction)).toBe('Select at least one row.')

        // 1 row (< min_rows)
        table.toggleRowSelection(payload.data[0]!, true)
        expect(table.canRunBulkAction(mergeAction)).toBe(false)
        expect(table.getBulkActionDisabledReason(mergeAction)).toBe('Select at least 2 rows.')

        // 2 rows (valid!)
        table.toggleRowSelection(payload.data[1]!, true)
        expect(table.canRunBulkAction(mergeAction)).toBe(true)
        expect(table.getBulkActionDisabledReason(mergeAction)).toBeNull()

        // 4 rows (> max_records = 3)
        table.toggleRowSelection(payload.data[2]!, true)
        table.toggleRowSelection(payload.data[3]!, true)
        expect(table.canRunBulkAction(mergeAction)).toBe(false)
        expect(table.getBulkActionDisabledReason(mergeAction)).toBe('Maximum 3 records allowed.')

        // Cohort mismatch across selected rows
        table.toggleRowSelection(payload.data[2]!, false)
        table.toggleRowSelection(payload.data[3]!, false)
        table.toggleRowSelection(payload.data[4]!, true)
        expect(table.canRunBulkAction(mergeAction)).toBe(false)
        expect(table.getBulkActionDisabledReason(mergeAction)).toBe(
            'All selected contacts must belong to the same tenant.',
        )

        // select_all_matching === true is rejected for MergeRecordsAction
        table.clearSelection()
        table.enableSelectAllMatching()
        expect(table.selectAllMatching.value).toBe(true)
        expect(table.canRunBulkAction(mergeAction)).toBe(false)
        expect(table.getBulkActionDisabledReason(mergeAction)).toBe(
            'Select specific records to merge.',
        )
    })

    it('opens via triggerAction with explicit keys/row_versions (including cross-page cache), debounces master/field re-preview, and preserves manual overrides', async () => {
        vi.useFakeTimers()

        const mergeAction = createMergeAction({
            merge_config: { differences_only_default: true },
        })
        const transport = createMockTransport()
        transport.setMergePreviewHandler(async (call) =>
            buildMergePreview({
                merge_token: `tb_mrg_seq_${transport.mergePreviewCalls.length}`,
                master_key: call.payload.master_key ?? 'tb1_c1',
                duplicate_keys: call.payload.keys.filter(
                    (k) => k !== (call.payload.master_key ?? 'tb1_c1'),
                ),
            }),
        )

        const page1Row = createTableRow({
            _key: 'tb1_c1',
            _version: 'ver_page1',
            cells: { id: 1, name: 'Alice Primary' },
        })
        const page2Row = createTableRow({
            _key: 'tb1_c2',
            _version: 'ver_page2',
            cells: { id: 2, name: 'Alice Duplicate' },
        })

        const payload = createTablePayload({
            schema: {
                name: 'contacts',
                capabilities: { row_selection: true, record_merge: true },
                selection: { enabled: true },
                bulk_actions: [mergeAction],
            },
            rows: [page1Row],
            meta: { mode: 'offset', current_page: 1, per_page: 1, total: 2, last_page: 2 },
        })

        transport.enqueueGetResponse({
            ...payload,
            data: [page2Row],
            meta: {
                mode: 'offset',
                current_page: 2,
                per_page: 1,
                total: 2,
                total_is_estimate: false,
                total_capped: false,
                last_page: 2,
                from: 2,
                to: 2,
                next_cursor: null,
                prev_cursor: null,
                has_more: false,
                has_previous: true,
            },
            state: { ...payload.state, page: 2 },
            summaries: {},
            groups: [],
            charts: {},
        })

        const { table } = createScopedTable(payload, { transport, syncUrl: false })
        table.toggleRowSelection(page1Row, true)
        table.setPage(2)
        await flushPromises()
        await nextTick()
        table.toggleRowSelection(page2Row, true)

        await table.triggerAction(mergeAction, 'bulk')
        await flushPromises()

        expect(table.merge?.isOpen.value).toBe(true)
        expect(table.merge?.differencesOnly.value).toBe(true)
        expect(transport.mergePreviewCalls).toHaveLength(1)
        expect(transport.mergePreviewCalls[0]?.payload).toEqual({
            scope: 'bulk',
            action: 'merge_records',
            keys: ['tb1_c1', 'tb1_c2'],
            row_versions: {
                tb1_c1: 'ver_page1',
                tb1_c2: 'ver_page2',
            },
        })

        // Initial defaults populated from preview
        expect(table.merge?.masterKey.value).toBe('tb1_c1')
        expect(table.merge?.fieldChoices.value['name']).toEqual({ source: 'row', row_key: 'tb1_c1' })
        expect(table.merge?.fieldChoices.value['email']).toEqual({ source: 'row', row_key: 'tb1_c1' })
        expect(table.merge?.fieldChoices.value['tags']).toEqual({ source: 'strategy' })

        // User explicitly overrides `email` to pick from duplicate tb1_c2
        table.merge?.pickFieldFromRow('email', 'tb1_c2')
        expect(transport.mergePreviewCalls).toHaveLength(1)

        // Advance only 150ms -> still debounced
        await vi.advanceTimersByTimeAsync(150)
        expect(transport.mergePreviewCalls).toHaveLength(1)

        // Switch master before debounce fires -> cancels timer and reschedules another 250ms
        table.merge?.setConfirmPhrase('MERGE')
        table.merge?.selectMaster('tb1_c2')
        expect(table.merge?.masterKey.value).toBe('tb1_c2')
        // Untouched pick field `name` tracks new master; explicit override `email` stays tb1_c2; strategy `tags` stays strategy
        expect(table.merge?.fieldChoices.value['name']).toEqual({ source: 'row', row_key: 'tb1_c2' })
        expect(table.merge?.fieldChoices.value['email']).toEqual({ source: 'row', row_key: 'tb1_c2' })
        expect(table.merge?.fieldChoices.value['tags']).toEqual({ source: 'strategy' })
        // Changing master resets typed confirmPhrase when record labels differ
        expect(table.merge?.confirmPhrase.value).toBe('')

        await vi.advanceTimersByTimeAsync(249)
        expect(transport.mergePreviewCalls).toHaveLength(1)

        await vi.advanceTimersByTimeAsync(1)
        await flushPromises()
        expect(transport.mergePreviewCalls).toHaveLength(2)
        expect(transport.mergePreviewCalls[1]?.payload.master_key).toBe('tb1_c2')
        expect(transport.mergePreviewCalls[1]?.payload.field_choices).toEqual({
            name: { source: 'row', row_key: 'tb1_c2' },
            email: { source: 'row', row_key: 'tb1_c2' },
            tags: { source: 'strategy' },
        })
    })

    it('aborts superseded in-flight previews so slow stale responses never overwrite newer merge_token', async () => {
        vi.useFakeTimers()

        const mergeAction = createMergeAction()
        const transport = createMockTransport()
        let firstSignal: AbortSignal | undefined
        let resolveFirstPreview: ((res: MergeRecordsPreviewResponse) => void) | undefined

        transport.setMergePreviewHandler(async (call) => {
            const idx = transport.mergePreviewCalls.length
            if (idx === 1) {
                return buildMergePreview({ merge_token: 'tb_mrg_initial' })
            }
            if (idx === 2) {
                firstSignal = call.options?.signal
                return await new Promise<MergeRecordsPreviewResponse>((resolve) => {
                    resolveFirstPreview = resolve
                })
            }
            return buildMergePreview({
                merge_token: 'tb_mrg_newest',
                master_key: 'tb1_c2',
            })
        })

        const row1 = createTableRow({ _key: 'tb1_c1', cells: { id: 1, name: 'One' } })
        const row2 = createTableRow({ _key: 'tb1_c2', cells: { id: 2, name: 'Two' } })
        const payload = createTablePayload({
            schema: {
                name: 'contacts',
                capabilities: { row_selection: true, record_merge: true },
                selection: { enabled: true },
                bulk_actions: [mergeAction],
            },
            rows: [row1, row2],
        })

        const { scope, table } = createScopedTable(payload, { transport, syncUrl: false })
        table.toggleRowSelection(row1, true)
        table.toggleRowSelection(row2, true)
        await table.openMergeModal?.(mergeAction)
        await flushPromises()
        expect(table.merge?.preview.value?.merge_token).toBe('tb_mrg_initial')

        // Trigger slow preview #2
        table.merge?.pickFieldFromRow('name', 'tb1_c2')
        await vi.advanceTimersByTimeAsync(250)
        expect(transport.mergePreviewCalls).toHaveLength(2)
        expect(firstSignal?.aborted).toBe(false)

        // Trigger newer preview #3 while #2 is in-flight
        table.merge?.selectMaster('tb1_c2')
        await vi.advanceTimersByTimeAsync(250)
        await flushPromises()

        expect(firstSignal?.aborted).toBe(true)
        expect(transport.mergePreviewCalls).toHaveLength(3)
        expect(table.merge?.preview.value?.merge_token).toBe('tb_mrg_newest')

        // Resolve stale #2 late -> must NOT overwrite tb_mrg_newest
        resolveFirstPreview?.(buildMergePreview({ merge_token: 'tb_mrg_stale_slow' }))
        await flushPromises()
        expect(table.merge?.preview.value?.merge_token).toBe('tb_mrg_newest')

        // Schedule another debounced preview and dispose scope before timer fires
        table.merge?.setCustomFieldValue('email', 'custom@example.com')
        scope.stop()
        await vi.advanceTimersByTimeAsync(300)
        expect(transport.mergePreviewCalls).toHaveLength(3)
    })

    it('reuses Idempotency-Key across retries for unchanged merge_token, rotates after refreshPreviewNow, and completes 200 OK', async () => {
        const mergeAction = createMergeAction()
        const onActionResult = vi.fn()
        const transport = createMockTransport()
        transport.enqueueMergePreviewResponse(buildMergePreview({ merge_token: 'tb_mrg_attempt_1' }))
        transport.enqueueMergePreviewResponse(buildMergePreview({ merge_token: 'tb_mrg_attempt_2' }))

        // First commit attempt fails with 500
        transport.enqueueActionResponse(
            new TableHttpError({ status: 500, message: 'Temporary database outage' }),
        )
        // Retry succeeds
        transport.enqueueActionResponse({
            ok: true,
            status: 'success',
            message: 'Merged 2 records.',
            refresh: 'table',
            clear_selection: true,
            redirect: null,
            download: null,
            undo: null,
            row: null,
            meta: {
                merge: {
                    master_key: 'tb1_c1',
                    absorbed_keys: ['tb1_c2'],
                    disposition: 'soft_delete',
                    reparented_counts: { orders: 5 },
                    approval_status: null,
                },
            },
        })

        const row1 = createTableRow({ _key: 'tb1_c1', _version: 'v1_a', cells: { id: 1, name: 'A' } })
        const row2 = createTableRow({ _key: 'tb1_c2', _version: 'v1_b', cells: { id: 2, name: 'B' } })
        const payload = createTablePayload({
            schema: {
                name: 'contacts',
                capabilities: { row_selection: true, record_merge: true },
                selection: { enabled: true },
                bulk_actions: [mergeAction],
            },
            rows: [row1, row2],
        })

        const { table } = createScopedTable(payload, {
            transport,
            syncUrl: false,
            onActionResult,
        })
        table.toggleRowSelection(row1, true)
        table.toggleRowSelection(row2, true)
        await table.triggerAction(mergeAction, 'bulk')
        await flushPromises()

        // First commit attempt -> fails transiently
        const failedRes = await table.merge?.commitMerge()
        await flushPromises()
        expect(failedRes).toBeNull()
        expect(table.merge?.commitError.value).toBe('Temporary database outage')
        expect(table.merge?.isOpen.value).toBe(true)

        const firstKey = transport.actionCalls[0]?.options?.idempotencyKey
        expect(typeof firstKey).toBe('string')
        expect(firstKey?.length).toBeGreaterThan(0)

        // Retrying same merge_token reuses the exact same Idempotency-Key
        const successRes = await table.merge?.commitMerge()
        await flushPromises()
        expect(successRes?.ok).toBe(true)
        expect(transport.actionCalls).toHaveLength(2)
        expect(transport.actionCalls[1]?.options?.idempotencyKey).toBe(firstKey)
        expect(transport.actionCalls[1]?.payload).toEqual({
            scope: 'bulk',
            action: 'merge_records',
            select_all_matching: false,
            keys: ['tb1_c1', 'tb1_c2'],
            excluded_keys: [],
            input: {
                merge_token: 'tb_mrg_attempt_1',
                master_key: 'tb1_c1',
                field_choices: {
                    name: { source: 'row', row_key: 'tb1_c1' },
                    email: { source: 'row', row_key: 'tb1_c1' },
                    tags: { source: 'strategy' },
                },
                row_versions: {
                    tb1_c1: 'v1_a',
                    tb1_c2: 'v1_b',
                },
            },
        })

        expect(table.selectedCount.value).toBe(0)
        expect(table.merge?.isOpen.value).toBe(false)
        expect(transport.refreshCalls.some((c) => c.forceWriteConnection === true)).toBe(true)
        expect(table.actionToasts.value.some((t) => t.message === 'Merged 2 records.' && t.tone === 'success')).toBe(true)
        expect(onActionResult).toHaveBeenCalledTimes(1)

        // Open a second merge and refresh preview -> generates a new Idempotency-Key
        transport.resetCalls()
        transport.enqueueMergePreviewResponse(buildMergePreview({ merge_token: 'tb_mrg_attempt_3' }))
        transport.enqueueActionResponse({
            ok: true,
            status: 'info',
            message: 'Merge submitted for approval.',
            refresh: 'table',
            clear_selection: true,
            redirect: null,
            download: null,
            undo: null,
            row: null,
            meta: { merge: { approval_status: 'pending' } },
        })
        table.toggleRowSelection(row1, true)
        table.toggleRowSelection(row2, true)
        await table.triggerAction(mergeAction, 'bulk')
        await flushPromises()

        await table.merge?.refreshPreviewNow()
        await flushPromises()
        expect(table.merge?.preview.value?.merge_token).toBe('tb_mrg_attempt_3')

        table.merge?.setApprovalNote('Verified customer accounts')
        await table.merge?.commitMerge()
        await flushPromises()

        // Need requires_approval to send approval_note -> verify info toast and key rotation
        expect(transport.actionCalls[0]?.options?.idempotencyKey).not.toBe(firstKey)
        expect(table.actionToasts.value.some((t) => t.tone === 'info')).toBe(true)
    })

    it('handles 409 Conflict recovery via refreshPreviewNow and maps 422 field/confirmation errors safely', async () => {
        vi.useFakeTimers()
        const mergeAction = createMergeAction({
            merge_config: {
                has_danger_confirm: true,
                danger_confirm_phrase: 'MERGE',
                has_approval_gate: true,
            },
        })
        const transport = createMockTransport()
        transport.enqueueMergePreviewResponse(
            buildMergePreview({
                merge_token: 'tb_mrg_v1',
                requires_approval: true,
                approval_chain: { key: 'merge_contacts', stages_count: 2, maker_checker: true },
                danger_confirm: {
                    phrase: 'MERGE',
                    title: 'Confirm Merge',
                    message: 'Type MERGE to confirm.',
                },
            }),
        )

        const row1 = createTableRow({ _key: 'tb1_c1', _version: 'v1_a', cells: { id: 1, name: 'A' } })
        const row2 = createTableRow({ _key: 'tb1_c2', _version: 'v1_b', cells: { id: 2, name: 'B' } })
        const payload = createTablePayload({
            schema: {
                name: 'contacts',
                capabilities: { row_selection: true, record_merge: true },
                selection: { enabled: true },
                bulk_actions: [mergeAction],
            },
            rows: [row1, row2],
        })

        const { table } = createScopedTable(payload, { transport, syncUrl: false })
        table.toggleRowSelection(row1, true)
        table.toggleRowSelection(row2, true)
        await table.triggerAction(mergeAction, 'bulk')
        await flushPromises()

        // Confirm phrase gates canSubmitCommit
        expect(table.merge?.canSubmitCommit.value).toBe(false)
        table.merge?.setConfirmPhrase('WRONG')
        await table.merge?.commitMerge()
        expect(transport.actionCalls).toHaveLength(0)
        expect(table.merge?.fieldErrors.value['confirm_phrase']).toEqual([
            'Please enter the exact confirmation phrase to proceed.',
        ])

        // Type exact confirmation phrase & approval note
        table.merge?.setConfirmPhrase('MERGE')
        table.merge?.setApprovalNote('High-value VIP merge')
        expect(table.merge?.canSubmitCommit.value).toBe(true)

        // Simulate 422 validation error on email field (ignores __proto__ if sent)
        transport.enqueueActionResponse(
            new TableHttpError({
                status: 422,
                message: 'The given data was invalid.',
                errors: {
                    'input.field_choices.email': ['The email must be a valid email address.'],
                    'input.field_choices.__proto__': ['Poison'],
                },
            }),
        )
        await table.merge?.commitMerge()
        await flushPromises()
        expect(table.merge?.fieldErrors.value['email']).toEqual([
            'The email must be a valid email address.',
        ])
        expect(Object.prototype).not.toHaveProperty('polluted')
        expect(Object.hasOwn(table.merge?.fieldErrors.value ?? {}, '__proto__')).toBe(false)
        expect(table.merge?.isOpen.value).toBe(true)

        // Editing the field clears its validation error and settles debounced preview
        transport.enqueueMergePreviewResponse(
            buildMergePreview({
                merge_token: 'tb_mrg_v1_after_fix',
                requires_approval: true,
                approval_chain: { key: 'merge_contacts', stages_count: 2, maker_checker: true },
                danger_confirm: {
                    phrase: 'MERGE',
                    title: 'Confirm Merge',
                    message: 'Type MERGE to confirm.',
                },
            }),
        )
        table.merge?.setCustomFieldValue('email', 'fixed@example.com')
        expect(table.merge?.fieldErrors.value['email']).toBeUndefined()
        await vi.advanceTimersByTimeAsync(250)
        await flushPromises()

        // Simulate 409 version conflict on commit
        transport.enqueueActionResponse(
            new TableHttpError({
                status: 409,
                code: 'merge_version_conflict',
                message: 'Record tb1_c2 was modified while previewing.',
                data: {
                    conflict_keys: ['tb1_c2'],
                    rows: [createTableRow({ _key: 'tb1_c2', _version: 'v2_b', cells: { id: 2, name: 'B Updated' } })],
                },
            }),
        )
        await table.merge?.commitMerge()
        await flushPromises()

        expect(table.merge?.isOpen.value).toBe(true)
        expect(table.merge?.conflictState.value).toEqual({
            code: 'merge_version_conflict',
            message: 'Record tb1_c2 was modified while previewing.',
            conflictKeys: ['tb1_c2'],
            rows: [createTableRow({ _key: 'tb1_c2', _version: 'v2_b', cells: { id: 2, name: 'B Updated' } })],
        })
        expect(table.merge?.canSubmitCommit.value).toBe(false)

        // Refresh preview clears 409 state, sends updated _version v2_b, and enables commit with approval note
        transport.enqueueMergePreviewResponse(
            buildMergePreview({
                merge_token: 'tb_mrg_v2_refreshed',
                requires_approval: true,
                approval_chain: { key: 'merge_contacts', stages_count: 2, maker_checker: true },
                danger_confirm: {
                    phrase: 'MERGE',
                    title: 'Confirm Merge',
                    message: 'Type MERGE to confirm.',
                },
                records: [
                    {
                        _key: 'tb1_c1',
                        _version: 'v1_a',
                        display_label: 'Alice Primary',
                        is_master: true,
                        is_recommended_master: true,
                        lock_holder: null,
                    },
                    {
                        _key: 'tb1_c2',
                        _version: 'v2_b',
                        display_label: 'B Updated',
                        is_master: false,
                        is_recommended_master: false,
                        lock_holder: null,
                    },
                ],
            }),
        )
        await table.merge?.refreshPreviewNow()
        await flushPromises()

        expect(table.merge?.conflictState.value).toBeNull()
        expect(table.merge?.preview.value?.merge_token).toBe('tb_mrg_v2_refreshed')
        const lastPreview = transport.mergePreviewCalls[transport.mergePreviewCalls.length - 1]
        expect(lastPreview?.payload.row_versions?.['tb1_c2']).toBe('v2_b')

        transport.enqueueActionResponse({
            ok: true,
            status: 'info',
            message: 'Submitted for approval.',
            refresh: 'table',
            clear_selection: true,
            redirect: null,
            download: null,
            undo: null,
            row: null,
            meta: { merge: { approval_status: 'pending' } },
        })
        await table.merge?.commitMerge()
        await flushPromises()

        const lastCommit = transport.actionCalls[transport.actionCalls.length - 1]
        expect(lastCommit?.payload.scope).toBe('bulk')
        if (lastCommit?.payload.scope === 'bulk') {
            expect(lastCommit.payload.input['confirm_phrase']).toBe('MERGE')
            expect(lastCommit.payload.input['approval_note']).toBe('High-value VIP merge')
            expect(lastCommit.payload.input['merge_token']).toBe('tb_mrg_v2_refreshed')
        }
    })

    it('blocks stale merge_token submission when a debounced re-preview fails and recovers via refreshPreviewNow', async () => {
        vi.useFakeTimers()

        const mergeAction = createMergeAction()
        const transport = createMockTransport()
        transport.enqueueMergePreviewResponse(buildMergePreview({ merge_token: 'tb_mrg_initial_ok' }))
        transport.enqueueMergePreviewResponse(
            new TableHttpError({
                status: 500,
                message: 'Temporary preview calculation failure',
            }),
        )
        transport.enqueueMergePreviewResponse(buildMergePreview({ merge_token: 'tb_mrg_recovered_2' }))
        transport.enqueueActionResponse({
            ok: true,
            status: 'success',
            message: 'Merged 2 records.',
            refresh: 'table',
            clear_selection: true,
            redirect: null,
            download: null,
            undo: null,
            row: null,
            meta: { merge: { approval_status: null } },
        })

        const row1 = createTableRow({ _key: 'tb1_c1', _version: 'v1_a', cells: { id: 1, name: 'A' } })
        const row2 = createTableRow({ _key: 'tb1_c2', _version: 'v1_b', cells: { id: 2, name: 'B' } })
        const payload = createTablePayload({
            schema: {
                name: 'contacts',
                capabilities: { row_selection: true, record_merge: true },
                selection: { enabled: true },
                bulk_actions: [mergeAction],
            },
            rows: [row1, row2],
        })

        const { table } = createScopedTable(payload, { transport, syncUrl: false })
        table.toggleRowSelection(row1, true)
        table.toggleRowSelection(row2, true)
        await table.triggerAction(mergeAction, 'bulk')
        await flushPromises()

        expect(table.merge?.canSubmitCommit.value).toBe(true)

        // Trigger a debounced re-preview that fails -> stale preview stays non-null, previewError is set
        table.merge?.pickFieldFromRow('name', 'tb1_c2')
        await vi.advanceTimersByTimeAsync(250)
        await flushPromises()

        expect(table.merge?.preview.value?.merge_token).toBe('tb_mrg_initial_ok')
        expect(table.merge?.previewError.value).toBe('Temporary preview calculation failure')
        expect(table.merge?.isLoadingPreview.value).toBe(false)
        expect(table.merge?.canSubmitCommit.value).toBe(false)

        // Programmatic commitMerge must refuse to send the stale merge_token
        const blockedCommit = await table.merge?.commitMerge()
        expect(blockedCommit).toBeNull()
        expect(transport.actionCalls).toHaveLength(0)

        // Recover via refreshPreviewNow -> fresh token clears error and allows commit
        await table.merge?.refreshPreviewNow()
        await flushPromises()

        expect(table.merge?.previewError.value).toBeNull()
        expect(table.merge?.preview.value?.merge_token).toBe('tb_mrg_recovered_2')
        expect(table.merge?.canSubmitCommit.value).toBe(true)

        const commitRes = await table.merge?.commitMerge()
        await flushPromises()
        expect(commitRes?.ok).toBe(true)
        expect(transport.actionCalls).toHaveLength(1)
        const submitted = transport.actionCalls[0]
        if (submitted?.payload.scope === 'bulk') {
            expect(submitted.payload.input['merge_token']).toBe('tb_mrg_recovered_2')
        }
    })
})

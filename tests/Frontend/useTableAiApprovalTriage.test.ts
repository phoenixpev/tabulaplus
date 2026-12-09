import { flushPromises } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { computed, effectScope, nextTick, shallowRef, type EffectScope } from 'vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import { useTableAi } from '../../resources/js/composables/useTableAi'
import { formatTriageCurrencyTotals, formatTriageHours } from '../../resources/js/headless'
import { resolveTriageCalloutClasses } from '../../resources/js/utils/aiApprovalTriage'
import {
    TableHttpError,
    createColumnSchema,
    createFilterSchema,
    createMockTransport,
    createTablePayload,
} from '../../resources/js/testing'
import type { TableQueryState } from '../../resources/js/types/state'
import type { TableHttpClient, TableHttpRequest, TableHttpResponse } from '../../resources/js/types/transport'
import type {
    AiApprovalFilterChip,
    AiApprovalReviewHandoff,
    AiApprovalTriageResponse,
} from '../../resources/js/types/wire'

vi.mock('virtual:tabula-env', () => ({
    hasTanStackQuery: false,
    createTanStackQueryTransport: undefined,
}))

function createStubHttpClient(
    handler: (
        req: TableHttpRequest,
    ) => TableHttpResponse | Promise<TableHttpResponse>,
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

function createAbortablePromise<T>(signal?: AbortSignal): {
    promise: Promise<T>
    resolve: (value: T) => void
    reject: (reason?: unknown) => void
} {
    let resolveFn!: (value: T) => void
    let rejectFn!: (reason?: unknown) => void
    const promise = new Promise<T>((resolve, reject) => {
        resolveFn = resolve
        rejectFn = reject
        if (signal) {
            if (signal.aborted) {
                reject(new DOMException('Aborted', 'AbortError'))
                return
            }
            signal.addEventListener(
                'abort',
                () => reject(new DOMException('Aborted', 'AbortError')),
                { once: true },
            )
        }
    })
    return { promise, resolve: resolveFn, reject: rejectFn }
}

function createSampleTriageResponse(
    overrides?: Partial<AiApprovalTriageResponse>,
): AiApprovalTriageResponse {
    return {
        chain_key: 'expense_approval',
        headline: '4 overdue expenses ($87,450 USD) over $10k need your review.',
        bullets: [
            '12 approvals are currently waiting on your action.',
            '3 items in your stages are excluded by maker-checker controls.',
        ],
        priority_callouts: [
            {
                id: 'callout_sla_1',
                category: 'sla_breach',
                severity: 'critical',
                title: '4 SLA breaches up to 38.5h overdue',
                detail: '3 overdue items sit in Finance Review.',
                metric: '4 overdue · $87,450 USD',
                filter_chip_id: 'chip_overdue_mine',
            },
        ],
        filter_chips: [
            {
                id: 'chip_overdue_mine',
                label: 'Pending My Approval & Overdue',
                description: 'Focus on 4 SLA-breached items awaiting your decision',
                tone: 'danger',
                estimated_count: 4,
                merge_mode: 'merge',
                patch: {
                    tab: 'pending_my_approval',
                    filters: { approval_status: 'overdue' },
                },
                applied_chips: [
                    { type: 'tab', key: 'pending_my_approval', label: 'Tab', value_label: 'Pending My Approval' },
                    { type: 'filter', key: 'approval_status', label: 'Approval Status', value_label: 'Overdue' },
                ],
            },
            {
                id: 'chip_reset_mine',
                label: 'Only Pending My Approval',
                description: 'Replace filters with pending my approval tab',
                tone: 'info',
                estimated_count: 12,
                merge_mode: 'replace',
                patch: {
                    tab: 'pending_my_approval',
                },
                applied_chips: [
                    { type: 'tab', key: 'pending_my_approval', label: 'Tab', value_label: 'Pending My Approval' },
                ],
            },
        ],
        handoff: {
            mode: 'feat03_filter_and_select',
            action_key: 'review_approval',
            action_label: 'Review Approval',
            scope: 'bulk',
            cta_label: 'Review 4 Overdue Items…',
            eligible_count_estimate: 4,
            allows_partial_failures: true,
            maker_checker_enforced: true,
            target_query: {
                tab: 'pending_my_approval',
                filters: { approval_status: 'overdue' },
            },
            triage_handoff_token: null,
        },
        metrics: {
            pending_my_approval: 12,
            overdue_sla_count: 4,
            due_soon_sla_count: 3,
            due_soon_window_hours: 24,
            max_overdue_hours: 38.5,
            oldest_pending_hours: 62,
            blocked_by_maker_checker_count: 3,
            break_glass_eligible_count: 0,
            already_voted_by_actor_count: 2,
            delegated_actionable_count: 1,
            quorum_in_progress_count: 2,
            total_pending_visible: 25,
            evaluated_pending_rows: 25,
            is_truncated: false,
            amount_totals_by_currency: [
                {
                    currency: 'USD',
                    count: 10,
                    sum: 142800,
                    overdue_count: 4,
                    overdue_sum: 87450,
                    high_value_count: 4,
                    high_value_threshold: 10000,
                },
                {
                    currency: 'EUR',
                    count: 2,
                    sum: 14200,
                    overdue_count: 0,
                    overdue_sum: 0,
                    high_value_count: 1,
                    high_value_threshold: 10000,
                },
            ],
            stage_breakdown: [
                {
                    stage_key: 'finance',
                    stage_label: 'Finance Review',
                    actionable_count: 9,
                    overdue_count: 3,
                    due_soon_count: 2,
                    quorum_in_progress_count: 2,
                    maker_blocked_count: 2,
                    already_voted_count: 2,
                    amount_by_currency: [
                        {
                            currency: 'USD',
                            count: 7,
                            sum: 94800,
                            overdue_count: 3,
                            overdue_sum: 62450,
                            high_value_count: 3,
                            high_value_threshold: 10000,
                        },
                    ],
                },
            ],
        },
        dropped_fields: [],
        pii_free_aggregates_only: true,
        cached: false,
        generated_at: '2026-12-09T01:15:00Z',
        ...overrides,
    }
}

function createTriageEnabledPayload(overrides?: Parameters<typeof createTablePayload>[0]) {
    return createTablePayload({
        ...overrides,
        schema: {
            name: 'expenses',
            capabilities: {
                ai_query: true,
                ai_summarize: true,
                ai_approval_triage: true,
                ...(overrides?.schema?.capabilities ?? {}),
            },
            ai: {
                query: true,
                summarize: true,
                import_assist: false,
                max_prompt_length: 500,
                merge_mode: 'merge',
                example_prompts: [],
                allow_row_sample: false,
                approval_triage: true,
                approval_triage_chain_key: 'expense_approval',
                approval_triage_handoff_mode: 'feat03_filter_and_select',
                approval_triage_example_prompts: [
                    'Summarize my overdue approvals over $10k',
                ],
                ...(overrides?.schema?.ai ?? {}),
            },
            tabs: overrides?.schema?.tabs ?? [
                { key: 'all', label: 'All', badge_tone: 'neutral', defaults: null },
                {
                    key: 'pending_my_approval',
                    label: 'Pending My Approval',
                    badge_tone: 'warning',
                    defaults: null,
                },
            ],
            ...(overrides?.schema ?? {}),
        },
        columns: overrides?.columns ?? [
            createColumnSchema({ key: 'id', label: 'ID', sortable: true }),
            createColumnSchema({ key: 'title', label: 'Expense', sortable: true, searchable: true }),
            createColumnSchema({ key: 'amount_cents', label: 'Amount', sortable: true }),
        ],
        filters: overrides?.filters ?? [
            createFilterSchema({
                key: 'approval_status',
                label: 'Approval Status',
                type: 'select',
                options: [
                    { value: 'pending_my_approval', label: 'Pending My Approval' },
                    { value: 'overdue', label: 'SLA Overdue' },
                ],
            }),
            createFilterSchema({
                key: 'department',
                label: 'Department',
                type: 'select',
                options: [{ value: 'engineering', label: 'Engineering' }],
            }),
        ],
    })
}

describe('useTableAi approval triage', () => {
    const activeScopes: EffectScope[] = []

    function createScopedTable(...args: Parameters<typeof useServerTable>) {
        const scope = effectScope()
        activeScopes.push(scope)
        let instance: ReturnType<typeof useServerTable> | undefined
        scope.run(() => {
            instance = useServerTable(...args)
        })
        if (!instance) {
            throw new Error('Failed to create scoped table.')
        }
        return { scope, table: instance }
    }

    beforeEach(() => {
        window.history.replaceState(null, '', '/')
    })

    afterEach(() => {
        while (activeScopes.length > 0) {
            activeScopes.pop()?.stop()
        }
    })

    it('formats multi-currency totals, SLA durations, and severity callout classes cleanly', () => {
        expect(formatTriageCurrencyTotals([])).toBe('—')
        expect(
            formatTriageCurrencyTotals(
                [
                    {
                        currency: 'USD',
                        count: 3,
                        sum: 142800,
                        overdue_count: 1,
                        overdue_sum: 50000,
                        high_value_count: 2,
                        high_value_threshold: 10000,
                    },
                    {
                        currency: 'JPY',
                        count: 1,
                        sum: 50000,
                        overdue_count: 0,
                        overdue_sum: 0,
                        high_value_count: 0,
                        high_value_threshold: null,
                    },
                ],
                'en-US',
            ),
        ).toBe('$142,800.00 · ¥50,000')

        expect(
            formatTriageCurrencyTotals(
                [
                    {
                        currency: 'UNKNOWN',
                        count: 1,
                        sum: 1200,
                        overdue_count: 0,
                        overdue_sum: 0,
                        high_value_count: 0,
                        high_value_threshold: null,
                    },
                ],
                'en-US',
            ),
        ).toBe('UNKNOWN 1,200')

        expect(formatTriageHours(null)).toBe('—')
        expect(formatTriageHours(undefined)).toBe('—')
        expect(formatTriageHours(-2)).toBe('—')
        expect(formatTriageHours(0)).toBe('0h')
        expect(formatTriageHours(0.5)).toBe('30m')
        expect(formatTriageHours(38.5)).toBe('38.5h')
        expect(formatTriageHours(48)).toBe('2d')
        expect(formatTriageHours(62)).toBe('2d 14h')

        expect(resolveTriageCalloutClasses('critical')).toContain('rose')
        expect(resolveTriageCalloutClasses('warning')).toContain('amber')
        expect(resolveTriageCalloutClasses('info')).toContain('sky')
    })

    it('keeps canTriageApprovals false and performs 0 requests when disabled or missing endpoint', async () => {
        const transport = createMockTransport()
        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: createSampleTriageResponse(),
        }))

        const disabledPayload = createTablePayload()
        const { table: disabledTable } = createScopedTable(disabledPayload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })
        expect(disabledTable.ai.canTriageApprovals.value).toBe(false)
        expect(disabledTable.ai.triageStatus.value).toBe('idle')
        expect(await disabledTable.ai.requestApprovalTriage('overdue')).toBeNull()
        expect(calls).toHaveLength(0)

        const missingEndpointPayload = createTriageEnabledPayload({
            endpoints: { ai_approval_triage: null },
        })
        const { table: noEndpointTable } = createScopedTable(missingEndpointPayload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })
        expect(noEndpointTable.ai.canTriageApprovals.value).toBe(false)
        expect(await noEndpointTable.ai.requestApprovalTriage()).toBeNull()
        expect(calls).toHaveLength(0)
        expect(transport.getCalls).toHaveLength(0)
    })

    it('posts non-paginated state with optional prompt & force_refresh, and aborts stale/cancelled/disposed requests', async () => {
        const transport = createMockTransport()
        const signals: AbortSignal[] = []
        const deferreds: Array<ReturnType<typeof createAbortablePromise<TableHttpResponse>>> = []

        const { client, calls } = createStubHttpClient((req) => {
            if (req.signal) {
                signals.push(req.signal)
            }
            const d = createAbortablePromise<TableHttpResponse>(req.signal)
            deferreds.push(d)
            return d.promise
        })

        const payload = createTriageEnabledPayload({
            state: {
                page: 4,
                per_page: 25,
                cursor: 'cur_4',
                filters: { department: 'engineering' },
                tab: 'all',
            },
        })

        const { scope, table } = createScopedTable(payload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        expect(table.ai.canTriageApprovals.value).toBe(true)

        const firstPromise = table.ai.requestApprovalTriage('  overdue > $10k  ', {
            forceRefresh: true,
        })
        expect(table.ai.triageStatus.value).toBe('loading')
        expect(calls[0]?.url).toBe('/tabula/test-table/ai/approval-triage')
        expect(calls[0]?.method).toBe('POST')
        expect(calls[0]?.body).toEqual({
            prompt: 'overdue > $10k',
            force_refresh: true,
            state: {
                sort: [],
                search: '',
                filters: { department: 'engineering' },
                tab: 'all',
                filter_presets: [],
                group_by: null,
                view: null,
                mode: 'table',
                now: '2026-01-01T00:00:00.000Z',
                timezone: 'UTC',
            },
        })
        expect(signals[0]?.aborted).toBe(false)

        const secondPromise = table.ai.requestApprovalTriage()
        expect(signals[0]?.aborted).toBe(true)
        expect(signals[1]?.aborted).toBe(false)
        expect(calls[1]?.body).not.toHaveProperty('prompt')
        expect(calls[1]?.body).not.toHaveProperty('force_refresh')

        await firstPromise
        expect(table.ai.triageStatus.value).toBe('loading')

        const readyResponse = createSampleTriageResponse()
        deferreds[1]?.resolve({ status: 200, headers: {}, data: readyResponse })
        const resolved = await secondPromise
        expect(resolved).toEqual(readyResponse)
        expect(table.ai.triageStatus.value).toBe('ready')
        expect(table.ai.triage.value).toEqual(readyResponse)

        // Manual cancel during reload preserves ready status and existing triage payload
        const thirdPromise = table.ai.requestApprovalTriage('another focus')
        expect(signals[2]?.aborted).toBe(false)
        table.ai.cancelAiRequests()
        expect(signals[2]?.aborted).toBe(true)
        await thirdPromise
        expect(table.ai.triageStatus.value).toBe('ready')

        // Scope disposal aborts in-flight triage request
        const fourthPromise = table.ai.requestApprovalTriage('on dispose')
        expect(signals[3]?.aborted).toBe(false)
        scope.stop()
        expect(signals[3]?.aborted).toBe(true)
        await fourthPromise
    })

    it('surfaces 403/404/429/503 errors with details and resets cleanly via clearApprovalTriage', async () => {
        const transport = createMockTransport()
        const onError = vi.fn()
        let nextError: TableHttpError | null = new TableHttpError({
            message: 'Too many approval triage requests.',
            status: 429,
            code: 'ai_rate_limited',
            detail: 'Retry after 15 seconds',
        })
        const { client } = createStubHttpClient(() => {
            if (nextError) {
                return Promise.reject(nextError)
            }
            return Promise.resolve({
                status: 200,
                headers: {},
                data: createSampleTriageResponse(),
            })
        })

        const { table } = createScopedTable(createTriageEnabledPayload(), {
            transport,
            httpClient: client,
            syncUrl: false,
            onError,
        })

        expect(await table.ai.requestApprovalTriage()).toBeNull()
        expect(table.ai.triageStatus.value).toBe('error')
        expect(table.ai.triageError.value).toBe('Too many approval triage requests.')
        expect(table.ai.triageErrorDetail.value).toBe('Retry after 15 seconds')
        expect(onError).toHaveBeenCalledTimes(1)

        nextError = new TableHttpError({
            message: 'HTTP 503',
            status: 503,
            code: 'ai_driver_unavailable',
        })
        await table.ai.requestApprovalTriage()
        expect(table.ai.triageError.value).toBe(
            'AI assistant is currently unavailable for this table.',
        )
        expect(table.ai.triageErrorDetail.value).toBeNull()

        table.ai.clearApprovalTriage()
        expect(table.ai.triageStatus.value).toBe('idle')
        expect(table.ai.triage.value).toBeNull()
        expect(table.ai.triageError.value).toBeNull()
        expect(table.ai.triageErrorDetail.value).toBeNull()
    })

    it('applies triage filter chips with merge/replace, resets page/cursor, and supports 1-click undo', async () => {
        const transport = createMockTransport()
        const payload = createTriageEnabledPayload({
            state: {
                page: 3,
                cursor: 'cur_3',
                tab: 'all',
                filters: { department: 'engineering' },
            },
        })
        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: createSampleTriageResponse(),
        }))
        const { table } = createScopedTable(payload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        const beforeState = JSON.parse(JSON.stringify(table.queryState.value))
        const res = await table.ai.requestApprovalTriage()
        const mergeChip: AiApprovalFilterChip = res!.filter_chips[0]!
        const replaceChip: AiApprovalFilterChip = res!.filter_chips[1]!

        table.ai.applyApprovalTriageChip(mergeChip)
        await flushPromises()

        expect(table.ai.queryStatus.value).toBe('applied')
        expect(table.ai.lastAppliedTriageChipId.value).toBe('chip_overdue_mine')
        expect(table.ai.lastAppliedExplanation.value).toBe(mergeChip.label)
        expect(table.queryState.value.page).toBe(1)
        expect(table.queryState.value.cursor).toBeNull()
        expect(table.queryState.value.tab).toBe('pending_my_approval')
        expect(table.queryState.value.filters).toEqual({
            department: 'engineering',
            approval_status: 'overdue',
        })

        table.ai.undoLastAiQuery()
        await flushPromises()

        expect(table.ai.queryStatus.value).toBe('idle')
        expect(table.ai.lastAppliedTriageChipId.value).toBeNull()
        expect(table.ai.previousStateSnapshot.value).toBeNull()
        expect(table.queryState.value).toEqual(beforeState)

        // Replace mode drops prior filters
        table.ai.applyApprovalTriageChip(replaceChip)
        await flushPromises()
        expect(table.queryState.value.filters).toEqual({})
        expect(table.queryState.value.tab).toBe('pending_my_approval')
    })

    it('handles feat03_filter_and_select and feat14_confirm_modal handoffs without ever calling POST /action', async () => {
        const transport = createMockTransport()
        const payload = createTriageEnabledPayload({
            state: {
                page: 2,
                filters: { department: 'engineering' },
            },
            endpoints: {
                ai_action_propose: '/tabula/test-table/ai/action/propose',
            } as Record<string, string>,
        })

        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: { proposal_token: 'tb_ai_act_1' },
        }))

        const { table } = createScopedTable(payload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        const feat03Handoff: AiApprovalReviewHandoff = {
            mode: 'feat03_filter_and_select',
            action_key: 'review_approval',
            action_label: 'Review Approval',
            scope: 'bulk',
            cta_label: 'Review 4 Overdue Items…',
            eligible_count_estimate: 4,
            allows_partial_failures: true,
            maker_checker_enforced: true,
            target_query: {
                tab: 'pending_my_approval',
                filters: { approval_status: 'overdue' },
            },
            triage_handoff_token: null,
        }

        await table.ai.handoffApprovalTriageToBulkReview(feat03Handoff)
        await flushPromises()

        expect(table.queryState.value.page).toBe(1)
        expect(table.queryState.value.tab).toBe('pending_my_approval')
        expect(table.queryState.value.filters).toEqual({
            department: 'engineering',
            approval_status: 'overdue',
        })
        expect(table.ai.triageHandoffNotice.value).toContain('Review Approval')
        expect(transport.actionCalls).toHaveLength(0)
        expect(calls).toHaveLength(0)

        // Undo restores state & clears handoff notice
        table.ai.undoLastAiQuery()
        await flushPromises()
        expect(table.ai.triageHandoffNotice.value).toBeNull()
        expect(table.queryState.value.page).toBe(2)

        // FEAT-14 handoff via dynamic ai_action_propose endpoint
        const feat14Handoff: AiApprovalReviewHandoff = {
            ...feat03Handoff,
            mode: 'feat14_confirm_modal',
            triage_handoff_token: 'tb_ai_trg_signed_token',
        }
        await table.ai.handoffApprovalTriageToBulkReview(feat14Handoff)
        await flushPromises()

        expect(calls).toHaveLength(1)
        expect(calls[0]?.url).toBe('/tabula/test-table/ai/action/propose')
        expect(calls[0]?.method).toBe('POST')
        expect(calls[0]?.body).toEqual({
            triage_handoff_token: 'tb_ai_trg_signed_token',
            target_query: feat14Handoff.target_query,
        })
        expect(table.ai.triageHandoffNotice.value).toContain('Review Approval')
        expect(transport.actionCalls).toHaveLength(0)
    })

    it('supports requestActionProposalFromTriage callback, fallback when FEAT-14 endpoint absent, and surfaces invalid token errors', async () => {
        const appliedPatches: Array<Partial<TableQueryState>> = []
        let nextError: TableHttpError | null = null
        const { client, calls } = createStubHttpClient(() => {
            if (nextError) {
                return Promise.reject(nextError)
            }
            return Promise.resolve({ status: 200, headers: {}, data: {} })
        })

        const payload = createTriageEnabledPayload()
        const schema = computed(() => payload.schema)
        const endpoints = shallowRef(payload.endpoints)
        const queryState = shallowRef(payload.state)
        const requestActionProposalFromTriage = vi.fn(async () => {})

        const scope = effectScope()
        activeScopes.push(scope)
        let ai!: ReturnType<typeof useTableAi>
        scope.run(() => {
            ai = useTableAi({
                schema,
                endpoints,
                queryState,
                httpClient: client,
                applyQueryState: (patch) => {
                    appliedPatches.push(patch)
                    queryState.value = { ...queryState.value, ...patch }
                },
                requestActionProposalFromTriage,
            })
        })

        const feat14Handoff: AiApprovalReviewHandoff = {
            mode: 'feat14_confirm_modal',
            action_key: 'review_approval',
            action_label: 'Review Approval',
            scope: 'bulk',
            cta_label: 'Review 4 Overdue Items…',
            eligible_count_estimate: 4,
            allows_partial_failures: true,
            maker_checker_enforced: true,
            target_query: {
                tab: 'pending_my_approval',
                filters: { approval_status: 'overdue' },
            },
            triage_handoff_token: 'tb_ai_trg_123',
        }

        // 1. Uses callback when provided
        await ai.handoffApprovalTriageToBulkReview(feat14Handoff)
        expect(requestActionProposalFromTriage).toHaveBeenCalledTimes(1)
        expect(requestActionProposalFromTriage).toHaveBeenCalledWith(feat14Handoff)
        expect(ai.triageHandoffNotice.value).toContain('Review Approval')
        expect(calls).toHaveLength(0)

        // 2. When neither callback nor ai_action_propose endpoint exists, falls back to filter-and-select
        let aiFallback!: ReturnType<typeof useTableAi>
        scope.run(() => {
            aiFallback = useTableAi({
                schema,
                endpoints,
                queryState,
                httpClient: client,
                applyQueryState: (patch) => {
                    appliedPatches.push(patch)
                },
            })
        })
        await aiFallback.handoffApprovalTriageToBulkReview(feat14Handoff)
        expect(appliedPatches.length).toBeGreaterThan(0)
        expect(aiFallback.triageHandoffNotice.value).toContain('Review Approval')

        // 3. Invalid token error (403) surfaces triageError without applying fallback filter
        const endpointsWithPropose = shallowRef({
            ...payload.endpoints,
            ai_action_propose: '/tabula/test-table/ai/action/propose',
        })
        nextError = new TableHttpError({
            message: 'Approval triage handoff token is invalid or expired.',
            status: 403,
            code: 'invalid_ai_triage_handoff_token',
        })
        let aiWithPropose!: ReturnType<typeof useTableAi>
        const beforePatchCount = appliedPatches.length
        scope.run(() => {
            aiWithPropose = useTableAi({
                schema,
                endpoints: endpointsWithPropose,
                queryState,
                httpClient: client,
                applyQueryState: (patch) => {
                    appliedPatches.push(patch)
                },
            })
        })
        await aiWithPropose.handoffApprovalTriageToBulkReview(feat14Handoff)
        await nextTick()
        expect(aiWithPropose.triageError.value).toBe(
            'Approval triage handoff token is invalid or expired.',
        )
        expect(aiWithPropose.triageHandoffNotice.value).toBeNull()
        expect(appliedPatches.length).toBe(beforePatchCount)
    })
})

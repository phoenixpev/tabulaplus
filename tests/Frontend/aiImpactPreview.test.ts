import { describe, expect, it, vi } from 'vitest'
import { effectScope, type EffectScope } from 'vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import { TableHttpError } from '../../resources/js/transports/types'
import {
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import {
    applyImpactDelta,
    buildActionImpactPreview,
    buildBatchEditImpactPreview,
} from '../../resources/js/utils/aiImpactPreview'
import type { FormattingEvaluatorAdapter } from '../../resources/js/types/components'
import type { TableHttpClient, TableHttpRequest, TableHttpResponse } from '../../resources/js/types/transport'
import type {
    AiActionProposalResponse,
    AiBatchEditStagingResponse,
    AiFormattingProposalResponse,
    AiImpactPreviewResponse,
    AiProposalImpactPreview,
    AiQueryProposalResponse,
    ConditionalFormattingRule,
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

function createSampleFormattingRule(id = 'rule_1', name = 'Low margin'): ConditionalFormattingRule {
    return {
        id,
        name,
        enabled: true,
        priority: 0,
        scope: 'row',
        target_column: null,
        condition: {
            combinator: 'and',
            rules: [{ field: 'status', operator: 'equals', value_type: 'literal', value: 'overdue' }],
        },
        style: {
            tone: 'danger',
            palette: null,
            emphasis: 'tinted',
            font_weight: 'semibold',
            text_decoration: null,
            indicator: { type: 'dot', icon: null, label: null },
            tooltip: null,
        },
    }
}

function createImpactEnabledPayload(overrides?: Parameters<typeof createTablePayload>[0]) {
    return createTablePayload({
        ...overrides,
        schema: {
            name: 'invoices',
            ...(overrides?.schema ?? {}),
            capabilities: {
                batch_cell_editing: true,
                conditional_formatting: true,
                ai_query: true,
                ai_batch_edits: true,
                ai_actions: true,
                ai_bulk_actions: true,
                ai_conditional_formatting: true,
                ai_dry_run_preview: true,
                ...(overrides?.schema?.capabilities ?? {}),
            },
            ai:
                overrides?.schema?.ai === null
                    ? null
                    : {
                          query: true,
                          batch_edits: true,
                          actions: true,
                          bulk_actions: true,
                          conditional_formatting: true,
                          dry_run_preview: true,
                          dry_run_preview_max_scan_rows: 5000,
                          max_prompt_length: 200,
                          merge_mode: 'merge',
                          example_prompts: [],
                          allow_row_sample: false,
                          ...(overrides?.schema?.ai ?? {}),
                      },
        },
        columns: overrides?.columns ?? [
            createColumnSchema({ key: 'id', label: 'ID' }),
            createColumnSchema({
                key: 'status',
                label: 'Status',
                component: { name: 'tabula:select', props: {}, interactions: [{ name: 'update' }] },
            }),
            createColumnSchema({
                key: 'priority',
                label: 'Priority',
                component: { name: 'tabula:text', props: {}, interactions: [{ name: 'update' }] },
            }),
        ],
        rows: overrides?.rows ?? [
            createTableRow({ _key: '1', cells: { id: 1, status: 'overdue', priority: 'low' } }),
            createTableRow({ _key: '2', cells: { id: 2, status: 'paid', priority: 'normal' } }),
        ],
        endpoints: {
            ai_action_propose: '/tabula/test-table/ai/action/propose',
            ai_action_items: '/tabula/test-table/ai/action/items',
            ...(overrides?.endpoints ?? {}),
        },
    })
}

describe('aiImpactPreview utilities and useTableAi integration', () => {
    it('enforces delta_vs_current = matched_count - total_count in applyImpactDelta', () => {
        const base: AiProposalImpactPreview = {
            kind: 'query',
            status: 'ready',
            matched_count: 412,
            total_count: 1873,
            delta_vs_current: 999,
            per_rule_counts: [],
            affected_column_summary: [],
            truncated: false,
            unavailable_reason: null,
            computed_at: '2026-12-10T09:14:02Z',
            cached: false,
        }

        expect(applyImpactDelta(base).delta_vs_current).toBe(-1461)
        expect(applyImpactDelta({ ...base, matched_count: 0, total_count: 50 }).delta_vs_current).toBe(-50)
        expect(applyImpactDelta({ ...base, matched_count: 10, total_count: 10 }).delta_vs_current).toBe(0)
        expect(applyImpactDelta({ ...base, matched_count: null }).delta_vs_current).toBeNull()
        expect(applyImpactDelta({ ...base, total_count: null }).delta_vs_current).toBeNull()
    })

    it('derives batch_edits preview from AiBatchEditStagingResponse', () => {
        const staging: AiBatchEditStagingResponse = {
            proposal_id: 'prop_batch_1',
            schema_hash: 'mock-schema-hash',
            target_scope: 'query',
            target_query_patch: null,
            target_chips: [],
            drafts: [
                {
                    row_key: '1',
                    row_label: 'INV-1',
                    column: 'priority',
                    column_label: 'Priority',
                    interaction: 'update',
                    current_value: 'low',
                    proposed_value: 'high',
                    current_display: 'Low',
                    proposed_display: 'High',
                    _version: '1',
                },
                {
                    row_key: '2',
                    row_label: 'INV-2',
                    column: 'priority',
                    column_label: 'Priority',
                    interaction: 'update',
                    current_value: 'normal',
                    proposed_value: 'high',
                    current_display: 'Normal',
                    proposed_display: 'High',
                    _version: '1',
                },
                {
                    row_key: '1',
                    row_label: 'INV-1',
                    column: 'status',
                    column_label: 'Status',
                    interaction: 'update',
                    current_value: 'draft',
                    proposed_value: 'needs_review',
                    current_display: 'Draft',
                    proposed_display: 'Needs review',
                    _version: '1',
                },
            ],
            explanation: 'Updated priority and status.',
            confidence: 0.9,
            ambiguities: [],
            dropped_edits: [],
            dropped_fields: [],
            skipped_summary: {
                unauthorized_count: 0,
                locked_count: 0,
                validation_failed_count: 0,
                unchanged_count: 0,
            },
            validation_skipped: [],
            total_matching_rows: 400,
            affected_row_count: 12,
            truncated: true,
            capped_at: 50,
        }

        const preview = buildBatchEditImpactPreview(staging)
        expect(preview.kind).toBe('batch_edits')
        expect(preview.status).toBe('ready')
        expect(preview.matched_count).toBe(12)
        expect(preview.total_count).toBe(400)
        expect(preview.delta_vs_current).toBe(-388)
        expect(preview.truncated).toBe(true)
        expect(preview.unavailable_reason).toBeNull()
        expect(preview.per_rule_counts).toEqual([
            { key: 'priority', label: 'Priority', matched: 2, total: 3 },
            { key: 'status', label: 'Status', matched: 1, total: 3 },
        ])
        expect(preview.affected_column_summary).toEqual([
            { key: 'priority', label: 'Priority', kind: 'column', changed: true },
            { key: 'status', label: 'Status', kind: 'column', changed: true },
        ])

        const emptyPreview = buildBatchEditImpactPreview({
            ...staging,
            drafts: [],
            affected_row_count: 0,
            truncated: false,
        })
        expect(emptyPreview.per_rule_counts).toEqual([])
        expect(emptyPreview.affected_column_summary).toEqual([])
        expect(emptyPreview.delta_vs_current).toBe(-400)
    })

    it('derives action preview from AiActionProposalResponse', () => {
        const proposal: AiActionProposalResponse = {
            proposal_id: 'prop_act_1',
            action_key: 'escalate',
            action_label: 'Escalate',
            action_description: null,
            action_variant: 'primary',
            scope: 'bulk',
            is_bulk_edit: false,
            fields: [
                { name: 'reason', label: 'Reason', type: 'text' },
                { name: 'note', label: 'Note', type: 'textarea' },
            ],
            confirm: null,
            target_mode: 'query',
            selection_mode: 'matching',
            explanation: 'Escalate eligible invoices.',
            confidence: 0.95,
            ambiguities: [],
            dropped_fields: [],
            input_values: {},
            checked_fields: [],
            input_errors: {},
            has_input_dependent_rules: false,
            requires_danger_ack: false,
            danger_confirm_phrase: null,
            requires_row_choice: false,
            can_execute: true,
            will_queue: false,
            eligible_count: 12,
            skipped_count: 3,
            skipped_reasons: [
                { code: 'unauthorized', label: 'Not authorized', count: 2 },
                { code: 'row_locked', label: 'Row locked', count: 1 },
            ],
            impacts: [],
            warnings: [],
            blockers: [],
            affected_items: {
                columns: [],
                rows: [],
                meta: {
                    page: 1,
                    per_page: 25,
                    total: 12,
                    last_page: 1,
                    search: '',
                    has_more: false,
                },
            },
            ai_action_token: 'tok_1',
            impact_token: null,
            expires_at: '2026-12-10T10:00:00Z',
            state_hash: 'hash_1',
        }

        const preview = buildActionImpactPreview(proposal)
        expect(preview.kind).toBe('action')
        expect(preview.status).toBe('ready')
        expect(preview.matched_count).toBe(12)
        expect(preview.total_count).toBe(15)
        expect(preview.delta_vs_current).toBe(-3)
        expect(preview.truncated).toBe(false)
        expect(preview.unavailable_reason).toBeNull()
        expect(preview.per_rule_counts).toEqual([
            { key: 'unauthorized', label: 'Not authorized', matched: 2, total: 15 },
            { key: 'row_locked', label: 'Row locked', matched: 1, total: 15 },
        ])
        expect(preview.affected_column_summary).toEqual([
            { key: 'reason', label: 'Reason', kind: 'field', changed: true },
            { key: 'note', label: 'Note', kind: 'field', changed: true },
        ])
    })

    it('returns null for all impact previews when dryRunPreview is disabled', async () => {
        const transport = createMockTransport()
        const { client, calls } = createStubHttpClient(async (req) => {
            if (req.url.endsWith('/ai/query')) {
                const data: AiQueryProposalResponse = {
                    proposal_id: 'q1',
                    schema_hash: 'mock-schema-hash',
                    patch: { search: 'overdue' },
                    validated_state: createTablePayload().state,
                    applied_chips: [{ type: 'search', key: 'search', label: 'Search', value_label: 'overdue' }],
                    explanation: 'Search overdue',
                    confidence: 0.9,
                    ambiguities: [],
                    dropped_fields: [],
                    cached: false,
                    impact_preview: {
                        kind: 'query',
                        status: 'ready',
                        matched_count: 1,
                        total_count: 2,
                        delta_vs_current: -1,
                        per_rule_counts: [],
                        affected_column_summary: [],
                        truncated: false,
                        unavailable_reason: null,
                        computed_at: '2026-12-10T09:14:02Z',
                        cached: false,
                    },
                }
                return { status: 200, data, headers: new Headers() }
            }
            return { status: 200, data: {}, headers: new Headers() }
        })

        const payload = createImpactEnabledPayload({
            schema: {
                capabilities: { ai_dry_run_preview: false },
                ai: { dry_run_preview: false },
            },
        })

        let scope: EffectScope | null = effectScope()
        const table = scope.run(() =>
            useServerTable(payload, { transport, httpClient: client, syncUrl: false }),
        )!

        expect(table.ai.canImpactPreview.value).toBe(false)
        await table.ai.submitAiQuery('overdue')
        expect(table.ai.queryImpactPreview.value).toBeNull()
        expect(table.ai.batchEditImpactPreview.value).toBeNull()
        expect(table.ai.actionImpactPreview.value).toBeNull()
        expect(table.ai.formattingImpactPreview.value).toBeNull()

        const recount = await table.ai.recountFormattingImpact([createSampleFormattingRule()])
        expect(recount).toBeNull()
        expect(calls).toHaveLength(1) // only /ai/query, never /ai/impact-preview
        scope.stop()
    })

    it('exposes query, batch_edits, action, and formatting previews and executes recountFormattingImpact', async () => {
        const actionProposalData: AiActionProposalResponse = {
            proposal_id: 'a1',
            action_key: 'escalate',
            action_label: 'Escalate',
            action_description: null,
            action_variant: 'primary',
            scope: 'bulk',
            is_bulk_edit: false,
            fields: [],
            confirm: null,
            target_mode: 'query',
            selection_mode: 'matching',
            explanation: 'Escalate',
            confidence: 0.9,
            ambiguities: [],
            dropped_fields: [],
            input_values: {},
            checked_fields: [],
            input_errors: {},
            has_input_dependent_rules: false,
            requires_danger_ack: false,
            danger_confirm_phrase: null,
            requires_row_choice: false,
            can_execute: true,
            will_queue: false,
            eligible_count: 12,
            skipped_count: 3,
            skipped_reasons: [{ code: 'ineligible', label: 'Ineligible', count: 3 }],
            impacts: [],
            warnings: [],
            blockers: [],
            affected_items: {
                columns: [],
                rows: [],
                meta: { page: 1, per_page: 25, total: 12, last_page: 1, search: '', has_more: false },
            },
            ai_action_token: 'tok',
            impact_token: null,
            expires_at: '2026-12-10T10:00:00Z',
            state_hash: 'h1',
        }
        const transport = createMockTransport({
            aiProposeActionHandler: () => actionProposalData,
        })
        const rule1 = createSampleFormattingRule('cf_1', 'Overdue')
        const evaluator: FormattingEvaluatorAdapter = {
            evaluateFormattingForRows: (rows) =>
                new Map(
                    rows
                        .filter((r) => r.cells['status'] === 'overdue')
                        .map((r) => [r._key, { row: null, cells: new Map() }]),
                ),
            countRuleMatches: (rows) => rows.filter((r) => r.cells['status'] === 'overdue').length,
        }

        const { client, calls } = createStubHttpClient(async (req) => {
            if (req.url.endsWith('/ai/query')) {
                const data: AiQueryProposalResponse = {
                    proposal_id: 'q1',
                    schema_hash: 'mock-schema-hash',
                    patch: { filters: { status: ['overdue'] } },
                    validated_state: createTablePayload().state,
                    applied_chips: [{ type: 'filter', key: 'status', label: 'Status', value_label: 'Overdue' }],
                    explanation: 'Overdue invoices',
                    confidence: 0.92,
                    ambiguities: [],
                    dropped_fields: [],
                    cached: false,
                    impact_preview: {
                        kind: 'query',
                        status: 'ready',
                        matched_count: 412,
                        total_count: 1873,
                        delta_vs_current: -1461,
                        per_rule_counts: [],
                        affected_column_summary: [],
                        truncated: false,
                        unavailable_reason: null,
                        computed_at: '2026-12-10T09:14:02Z',
                        cached: false,
                    },
                }
                return { status: 200, data, headers: new Headers() }
            }
            if (req.url.endsWith('/ai/batch-edits')) {
                const data: AiBatchEditStagingResponse = {
                    proposal_id: 'b1',
                    schema_hash: 'mock-schema-hash',
                    target_scope: 'query',
                    target_query_patch: null,
                    target_chips: [],
                    drafts: [
                        {
                            row_key: '1',
                            row_label: 'INV-1',
                            column: 'priority',
                            column_label: 'Priority',
                            interaction: 'update',
                            current_value: 'low',
                            proposed_value: 'high',
                            current_display: 'low',
                            proposed_display: 'high',
                            _version: null,
                        },
                    ],
                    explanation: 'Set priority high',
                    confidence: 0.9,
                    ambiguities: [],
                    dropped_edits: [],
                    dropped_fields: [],
                    skipped_summary: {
                        unauthorized_count: 0,
                        locked_count: 0,
                        validation_failed_count: 0,
                        unchanged_count: 0,
                    },
                    validation_skipped: [],
                    total_matching_rows: 400,
                    affected_row_count: 12,
                    truncated: false,
                    capped_at: 50,
                }
                return { status: 200, data, headers: new Headers() }
            }
            if (req.url.endsWith('/ai/action/propose')) {
                const data: AiActionProposalResponse = {
                    proposal_id: 'a1',
                    action_key: 'escalate',
                    action_label: 'Escalate',
                    action_description: null,
                    action_variant: 'primary',
                    scope: 'bulk',
                    is_bulk_edit: false,
                    fields: [],
                    confirm: null,
                    target_mode: 'query',
                    selection_mode: 'matching',
                    explanation: 'Escalate',
                    confidence: 0.9,
                    ambiguities: [],
                    dropped_fields: [],
                    input_values: {},
                    checked_fields: [],
                    input_errors: {},
                    has_input_dependent_rules: false,
                    requires_danger_ack: false,
                    danger_confirm_phrase: null,
                    requires_row_choice: false,
                    can_execute: true,
                    will_queue: false,
                    eligible_count: 12,
                    skipped_count: 3,
                    skipped_reasons: [{ code: 'ineligible', label: 'Ineligible', count: 3 }],
                    impacts: [],
                    warnings: [],
                    blockers: [],
                    affected_items: {
                        columns: [],
                        rows: [],
                        meta: { page: 1, per_page: 25, total: 12, last_page: 1, search: '', has_more: false },
                    },
                    ai_action_token: 'tok',
                    impact_token: null,
                    expires_at: '2026-12-10T10:00:00Z',
                    state_hash: 'h1',
                }
                return { status: 200, data, headers: new Headers() }
            }
            if (req.url.endsWith('/ai/conditional-formatting')) {
                const data: AiFormattingProposalResponse = {
                    proposal_id: 'f1',
                    schema_hash: 'mock-schema-hash',
                    merge_mode: 'merge',
                    proposed_rules: [rule1],
                    explanation: 'Highlight overdue',
                    confidence: 0.9,
                    ambiguities: [],
                    dropped_rules: [],
                    cached: false,
                }
                return { status: 200, data, headers: new Headers() }
            }
            if (req.url.endsWith('/ai/impact-preview')) {
                const data: AiImpactPreviewResponse = {
                    impact_preview: {
                        kind: 'conditional_formatting',
                        status: 'ready',
                        matched_count: 87,
                        total_count: 5000,
                        delta_vs_current: -4913,
                        per_rule_counts: [{ key: 'cf_1', label: 'Overdue', matched: 87, total: 5000 }],
                        affected_column_summary: [],
                        truncated: true,
                        unavailable_reason: null,
                        computed_at: '2026-12-10T09:16:44Z',
                        cached: false,
                    },
                }
                return { status: 200, data, headers: new Headers() }
            }
            throw new Error(`Unexpected request: ${req.url}`)
        })

        const scope = effectScope()
        const table = scope.run(() =>
            useServerTable(createImpactEnabledPayload(), {
                transport,
                httpClient: client,
                syncUrl: false,
                formattingEvaluator: evaluator,
            }),
        )!

        expect(table.ai.canImpactPreview.value).toBe(true)

        // 1. Query proposal + chip toggle does not refetch
        await table.ai.submitAiQuery('overdue')
        expect(table.ai.queryImpactPreview.value?.matched_count).toBe(412)
        expect(calls).toHaveLength(1)
        table.ai.toggleProposalChip('filter:status')
        expect(table.ai.queryImpactPreview.value?.matched_count).toBe(412)
        expect(calls).toHaveLength(1)

        // 2. Batch edit preview (0 extra requests)
        await table.ai.requestAiBatchEdits('set priority high')
        expect(calls).toHaveLength(2)
        expect(table.ai.batchEditImpactPreview.value?.matched_count).toBe(12)
        expect(table.ai.batchEditImpactPreview.value?.delta_vs_current).toBe(-388)

        // 3. Action preview (0 extra requests, headless-only)
        await table.ai.proposeAiAction('escalate')
        expect(transport.aiProposeActionCalls).toHaveLength(1)
        expect(calls).toHaveLength(2)
        expect(table.ai.actionImpactPreview.value?.matched_count).toBe(12)
        expect(table.ai.actionImpactPreview.value?.total_count).toBe(15)
        expect(table.ai.actionImpactPreview.value?.delta_vs_current).toBe(-3)

        // 4. Formatting preview + server recount
        await table.ai.submitAiFormatting('highlight overdue')
        expect(calls).toHaveLength(3)
        expect(table.ai.formattingImpactPreview.value).toMatchObject({
            kind: 'conditional_formatting',
            status: 'ready',
            matched_count: 1,
            total_count: 2,
            delta_vs_current: null,
        })

        const recounted = await table.ai.recountFormattingImpact([rule1])
        expect(calls).toHaveLength(4)
        expect(calls[3]?.method).toBe('POST')
        expect(calls[3]?.url).toBe('/tabula/test-table/ai/impact-preview')
        expect(calls[3]?.body).toMatchObject({
            kind: 'conditional_formatting',
            rules: [rule1],
        })
        expect(recounted?.matched_count).toBe(87)
        expect(table.ai.impactPreviewStatus.value).toBe('ready')
        expect(table.ai.formattingImpactRecount.value?.truncated).toBe(true)

        // Toggling a rule clears stale recount
        table.ai.toggleProposedFormattingRule('cf_1')
        expect(table.ai.formattingImpactRecount.value).toBeNull()
        expect(table.ai.impactPreviewStatus.value).toBe('idle')

        scope.stop()
    })

    it('omits formattingImpactPreview when evaluator is not loaded yet (countFormattingRuleMatches returns null)', async () => {
        const transport = createMockTransport()
        const { client } = createStubHttpClient(async () => ({
            status: 200,
            data: {
                proposal_id: 'f1',
                schema_hash: 'mock-schema-hash',
                merge_mode: 'merge',
                proposed_rules: [createSampleFormattingRule()],
                explanation: 'Highlight overdue',
                confidence: 0.9,
                ambiguities: [],
                dropped_rules: [],
                cached: false,
            } satisfies AiFormattingProposalResponse,
            headers: new Headers(),
        }))

        const scope = effectScope()
        const table = scope.run(() =>
            useServerTable(createImpactEnabledPayload(), {
                transport,
                httpClient: client,
                syncUrl: false,
            }),
        )!

        await table.ai.submitAiFormatting('highlight overdue')
        expect(table.ai.formattingImpactPreview.value).toBeNull()
        scope.stop()
    })

    it('gates canImpactPreview on both flags and canRecountFormattingImpact on endpoint/canFormatRules', () => {
        const transport = createMockTransport()

        const scope1 = effectScope()
        const onlyCapTable = scope1.run(() =>
            useServerTable(
                createImpactEnabledPayload({
                    schema: {
                        capabilities: { ai_dry_run_preview: true },
                        ai: { dry_run_preview: false },
                    },
                }),
                { transport, syncUrl: false },
            ),
        )!
        expect(onlyCapTable.ai.canImpactPreview.value).toBe(false)
        expect(onlyCapTable.ai.canRecountFormattingImpact.value).toBe(false)
        scope1.stop()

        const scope2 = effectScope()
        const onlyAiFlagTable = scope2.run(() =>
            useServerTable(
                createImpactEnabledPayload({
                    schema: {
                        capabilities: { ai_dry_run_preview: false },
                        ai: { dry_run_preview: true },
                    },
                }),
                { transport, syncUrl: false },
            ),
        )!
        expect(onlyAiFlagTable.ai.canImpactPreview.value).toBe(false)
        expect(onlyAiFlagTable.ai.canRecountFormattingImpact.value).toBe(false)
        scope2.stop()

        const scope3 = effectScope()
        const noEndpointTable = scope3.run(() =>
            useServerTable(
                createImpactEnabledPayload({
                    endpoints: { ai_impact_preview: null },
                }),
                { transport, syncUrl: false },
            ),
        )!
        expect(noEndpointTable.ai.canImpactPreview.value).toBe(true)
        expect(noEndpointTable.ai.canRecountFormattingImpact.value).toBe(false)
        scope3.stop()
    })

    it('seeds formattingImpactRecount from submitAiFormatting, aborts overlapping recounts, clears on query change, and transitions to error on HTTP failure', async () => {
        const transport = createMockTransport()
        const rule1 = createSampleFormattingRule('cf_1', 'Overdue')

        interface DeferredImpact {
            signal: AbortSignal | undefined
            resolve: (res: TableHttpResponse) => void
            reject: (err: unknown) => void
        }
        const pendingImpacts: DeferredImpact[] = []
        let failNextImpact = false

        const { client } = createStubHttpClient(async (req) => {
            if (req.url.endsWith('/ai/conditional-formatting')) {
                const data: AiFormattingProposalResponse = {
                    proposal_id: 'f1',
                    schema_hash: 'mock-schema-hash',
                    merge_mode: 'merge',
                    proposed_rules: [rule1],
                    explanation: 'Highlight overdue',
                    confidence: 0.9,
                    ambiguities: [],
                    dropped_rules: [],
                    cached: false,
                    impact_preview: {
                        kind: 'conditional_formatting',
                        status: 'ready',
                        matched_count: 20,
                        total_count: 100,
                        delta_vs_current: -80,
                        per_rule_counts: [{ key: 'cf_1', label: 'Overdue', matched: 20, total: 100 }],
                        affected_column_summary: [],
                        truncated: false,
                        unavailable_reason: null,
                        computed_at: '2026-12-10T09:15:00Z',
                        cached: false,
                    },
                }
                return { status: 200, data, headers: new Headers() }
            }
            if (req.url.endsWith('/ai/impact-preview')) {
                if (failNextImpact) {
                    failNextImpact = false
                    throw new TableHttpError({
                        message: 'Server error',
                        status: 500,
                    })
                }
                return new Promise<TableHttpResponse>((resolve, reject) => {
                    pendingImpacts.push({ signal: req.signal, resolve, reject })
                })
            }
            throw new Error(`Unexpected: ${req.url}`)
        })

        const scope = effectScope()
        const table = scope.run(() =>
            useServerTable(createImpactEnabledPayload(), {
                transport,
                httpClient: client,
                syncUrl: false,
            }),
        )!

        expect(table.ai.canRecountFormattingImpact.value).toBe(true)

        // Seeded from submitAiFormatting response.data.impact_preview
        await table.ai.submitAiFormatting('highlight overdue')
        expect(table.ai.formattingImpactRecount.value?.matched_count).toBe(20)
        expect(table.ai.impactPreviewStatus.value).toBe('ready')

        // Overlapping recounts: second call aborts first
        const p1 = table.ai.recountFormattingImpact([rule1])
        expect(table.ai.impactPreviewStatus.value).toBe('loading')
        expect(pendingImpacts).toHaveLength(1)
        expect(pendingImpacts[0]?.signal?.aborted).toBe(false)

        const p2 = table.ai.recountFormattingImpact([rule1])
        expect(pendingImpacts).toHaveLength(2)
        expect(pendingImpacts[0]?.signal?.aborted).toBe(true)
        expect(pendingImpacts[1]?.signal?.aborted).toBe(false)

        // Even if first resolves late (without rejecting on abort), it is ignored
        pendingImpacts[0]!.resolve({
            status: 200,
            data: {
                impact_preview: {
                    kind: 'conditional_formatting',
                    status: 'ready',
                    matched_count: 1,
                    total_count: 10,
                    delta_vs_current: -9,
                    per_rule_counts: [],
                    affected_column_summary: [],
                    truncated: false,
                    unavailable_reason: null,
                    computed_at: '2026-12-10T09:15:05Z',
                    cached: false,
                },
            } satisfies AiImpactPreviewResponse,
            headers: new Headers(),
        })
        expect(await p1).toBeNull()
        expect(table.ai.impactPreviewStatus.value).toBe('loading')

        // Second resolves cleanly
        pendingImpacts[1]!.resolve({
            status: 200,
            data: {
                impact_preview: {
                    kind: 'conditional_formatting',
                    status: 'ready',
                    matched_count: 42,
                    total_count: 200,
                    delta_vs_current: -158,
                    per_rule_counts: [],
                    affected_column_summary: [],
                    truncated: false,
                    unavailable_reason: null,
                    computed_at: '2026-12-10T09:15:10Z',
                    cached: false,
                },
            } satisfies AiImpactPreviewResponse,
            headers: new Headers(),
        })
        const r2 = await p2
        expect(r2?.matched_count).toBe(42)
        expect(table.ai.formattingImpactRecount.value?.matched_count).toBe(42)
        expect(table.ai.impactPreviewStatus.value).toBe('ready')

        // Paginated state change (page) preserves recount; non-paginated change (filter) clears it
        await table.setPage(2)
        expect(table.ai.formattingImpactRecount.value?.matched_count).toBe(42)
        table.setFilter('status', 'paid')
        expect(table.ai.formattingImpactRecount.value).toBeNull()
        expect(table.ai.impactPreviewStatus.value).toBe('idle')

        // In-flight recount aborted when non-paginated query state changes
        const p3 = table.ai.recountFormattingImpact([rule1])
        expect(pendingImpacts).toHaveLength(3)
        table.setFilter('status', 'overdue')
        expect(pendingImpacts[2]?.signal?.aborted).toBe(true)
        pendingImpacts[2]!.reject(new DOMException('Aborted', 'AbortError'))
        expect(await p3).toBeNull()
        expect(table.ai.impactPreviewStatus.value).toBe('idle')

        // HTTP error -> impactPreviewStatus === 'error' and formattingImpactRecount === null
        failNextImpact = true
        const errResult = await table.ai.recountFormattingImpact([rule1])
        expect(errResult).toBeNull()
        expect(table.ai.impactPreviewStatus.value).toBe('error')
        expect(table.ai.formattingImpactRecount.value).toBeNull()

        scope.stop()
    })
})

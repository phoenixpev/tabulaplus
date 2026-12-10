import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, type EffectScope } from 'vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import {
    TableHttpError,
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import type { TableHttpClient, TableHttpRequest, TableHttpResponse } from '../../resources/js/types/transport'
import type {
    AiActionProposalResponse,
    AiApprovalTriageResponse,
    AiBatchEditStagingResponse,
    AiDiagnosticResponse,
    AiFormattingProposalResponse,
    AiFormulaProposalResponse,
    AiIntentRouteWire,
    AiOutlierInvestigationResponse,
    AiQueryProposalResponse,
    AiQuickCreateProposalResponse,
    AiRoutedCapabilityToken,
    AiRoutedProposalResponse,
    AiSavedViewProposalResponse,
    AiSummaryResponse,
    AiWhatIfSimulationResponse,
    ConditionalFormattingRule,
} from '../../resources/js/types/wire'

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

function createSampleRule(
    overrides: Partial<ConditionalFormattingRule> = {},
): ConditionalFormattingRule {
    return {
        id: 'ai_fmt_1',
        name: 'Amber pending over $3k',
        enabled: true,
        priority: 0,
        scope: 'row',
        target_column: null,
        condition: {
            combinator: 'and',
            rules: [
                { field: 'status', operator: 'equals', value_type: 'literal', value: 'pending' },
                { field: 'total', operator: 'gt', value_type: 'literal', value: 3000 },
            ],
        },
        style: {
            tone: null,
            palette: 'amber',
            emphasis: 'tinted',
            indicator: { type: 'badge', icon: null, label: 'High' },
        },
        ...overrides,
    }
}

function createRoutedPayload(overrides?: Parameters<typeof createTablePayload>[0]) {
    const {
        capabilities: capOverrides,
        conditional_formatting: cfOverrides,
        ai: aiOverrides,
        ...restSchema
    } = overrides?.schema ?? {}

    return createTablePayload({
        ...overrides,
        schema: {
            name: 'orders',
            preference_driver: 'database',
            ...restSchema,
            capabilities: {
                conditional_formatting: true,
                batch_cell_editing: true,
                saved_views: true,
                formula_columns_manage: true,
                ai_query: true,
                ai_conditional_formatting: true,
                ai_actions: true,
                ai_bulk_actions: true,
                ai_batch_edits: true,
                ai_formula_columns: true,
                ai_saved_views: true,
                ai_quick_create: true,
                ai_summarize: true,
                ai_outlier_investigation: true,
                ai_approval_triage: true,
                ai_diagnostics: true,
                ai_what_if_simulation: true,
                ai_multi_turn: true,
                ai_view_navigation: true,
                ai_intent_routing: true,
                ...(capOverrides ?? {}),
            },
            conditional_formatting:
                cfOverrides === null
                    ? null
                    : {
                          can_manage: true,
                          max_rules: 20,
                          max_condition_depth: 2,
                          max_predicates_per_rule: 10,
                          precedence: 'php_wins',
                          merge_strategy: 'first_match',
                          allow_row_scope: true,
                          allow_cell_scope: true,
                          allow_column_comparison: true,
                          allow_curated_palette: true,
                          allow_export_styling: false,
                          fields: [
                              {
                                  key: 'status',
                                  label: 'Status',
                                  type: 'enum',
                                  operators: ['equals'],
                                  column_compare_operators: ['equals'],
                              },
                              {
                                  key: 'total',
                                  label: 'Total',
                                  type: 'number',
                                  operators: ['gt'],
                                  column_compare_operators: ['gt'],
                              },
                          ],
                          ...(cfOverrides ?? {}),
                      },
            quick_create:
                overrides?.schema?.quick_create === null
                    ? null
                    : {
                          position: 'top',
                          fields: [
                              {
                                  name: 'status',
                                  label: 'Status',
                                  type: 'text',
                              },
                          ],
                      },
            ai:
                aiOverrides === null
                    ? null
                    : {
                          query: true,
                          summarize: true,
                          import_assist: false,
                          conditional_formatting: true,
                          actions: true,
                          bulk_actions: true,
                          batch_edits: true,
                          formula_columns: true,
                          saved_views: true,
                          quick_create: true,
                          outlier_investigation: true,
                          approval_triage: true,
                          diagnostics: true,
                          what_if_simulation: true,
                          multi_turn: true,
                          max_turns: 5,
                          view_navigation: true,
                          intent_routing: true,
                          intent_routing_max_capabilities: 2,
                          two_stage_schemas: true,
                          max_prompt_length: 500,
                          merge_mode: 'merge',
                          formatting_merge_mode: 'merge',
                          example_prompts: [],
                          allow_row_sample: false,
                          ...(aiOverrides ?? {}),
                      },
        },
        columns: overrides?.columns ?? [
            createColumnSchema({ key: 'id', label: 'ID' }),
            createColumnSchema({ key: 'status', label: 'Status' }),
            createColumnSchema({ key: 'total', label: 'Total' }),
        ],
        rows: overrides?.rows ?? [
            createTableRow({ _key: '1', cells: { id: 1, status: 'pending', total: 4500 } }),
        ],
        endpoints: {
            action: '/tabula/orders/action',
            ai_query: '/tabula/orders/ai/query',
            ai_conditional_formatting: '/tabula/orders/ai/conditional-formatting',
            ai_action_propose: '/tabula/orders/ai/action/propose',
            ai_action_items: '/tabula/orders/ai/action/items',
            ai_batch_edits: '/tabula/orders/ai/batch-edits',
            ai_formula: '/tabula/orders/ai/formula',
            ai_saved_views: '/tabula/orders/ai/saved-views',
            ai_quick_create: '/tabula/orders/ai/quick-create',
            ai_summarize: '/tabula/orders/ai/summarize',
            ai_investigate: '/tabula/orders/ai/investigate',
            ai_approval_triage: '/tabula/orders/ai/approval-triage',
            ai_diagnose: '/tabula/orders/ai/diagnose',
            ai_what_if: '/tabula/orders/ai/what-if',
            ai_route: '/tabula/orders/ai/route',
            ...(overrides?.endpoints ?? {}),
        },
    })
}

function makeRoute(
    primary: AiRoutedCapabilityToken,
    overrides: Partial<AiIntentRouteWire> = {},
): AiIntentRouteWire {
    return {
        route_id: `rt_${primary}`,
        capabilities: [primary],
        alternatives: [],
        excluded: [],
        primary,
        confidence: 0.94,
        reason: `Routed to ${primary}`,
        routed_by: 'driver',
        dispatch: 'server',
        degraded: null,
        schema_hash: 'hash_1',
        cached: false,
        ...overrides,
    }
}

describe('FEAT-44: AI Intent Router Composable (useTableAi)', () => {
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
        return instance
    }

    beforeEach(() => {
        localStorage.clear()
        window.history.replaceState(null, '', '/')
    })

    afterEach(() => {
        while (activeScopes.length > 0) {
            activeScopes.pop()?.stop()
        }
        localStorage.clear()
    })

    it('gates canRouteIntents strictly on schema.ai.intent_routing, capabilities.ai_intent_routing, and endpoints.ai_route', async () => {
        const transport = createMockTransport()
        const { client, calls } = createStubHttpClient(() => ({ status: 200, headers: {}, data: {} }))

        const disabledCases = [
            createRoutedPayload({ schema: { ai: { intent_routing: false } } }),
            createRoutedPayload({ schema: { capabilities: { ai_intent_routing: false } } }),
            createRoutedPayload({ endpoints: { ai_route: null } }),
            createTablePayload(),
        ]

        for (const payload of disabledCases) {
            const table = createScopedTable(payload, { transport, httpClient: client, syncUrl: false })
            expect(table.ai.canRouteIntents.value).toBe(false)
            expect(await table.ai.submitAiRoutedPrompt('Highlight pending')).toBeNull()
        }

        const enabledTable = createScopedTable(createRoutedPayload(), {
            transport,
            httpClient: client,
            syncUrl: false,
        })
        expect(enabledTable.ai.canRouteIntents.value).toBe(true)
        expect(await enabledTable.ai.submitAiRoutedPrompt('   ')).toBeNull()
        expect(calls).toHaveLength(0)

        const defaults = createTablePayload({ schema: { ai: {} } })
        expect(defaults.schema.capabilities.ai_intent_routing).toBe(false)
        expect(defaults.schema.ai?.intent_routing).toBe(false)
        expect(defaults.schema.ai?.intent_routing_max_capabilities).toBe(0)
        expect(defaults.schema.ai?.two_stage_schemas).toBe(false)
        expect(defaults.endpoints.ai_route).toBeNull()
    })

    it('posts prompt, state (without stale now), merge_mode, existing_rules, and history to ai_route and populates intentRoute', async () => {
        const transport = createMockTransport()
        const savedRule = createSampleRule({ id: 'saved_1', name: 'Saved' })
        const queryProposal: AiQueryProposalResponse = {
            proposal_id: 'q_1',
            schema_hash: 'h',
            patch: { filters: { status: 'pending' } },
            validated_state: createRoutedPayload().state,
            applied_chips: [
                { type: 'filter', key: 'status', label: 'Status', value_label: 'Pending' },
            ],
            explanation: 'Filtered to pending orders.',
            confidence: 0.9,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }
        const routedResponse: AiRoutedProposalResponse = {
            route: makeRoute('query'),
            dispatch: 'server',
            proposals: { query: queryProposal },
            partial_failures: [],
        }

        const { client, calls } = createStubHttpClient((req) => {
            if (req.url === '/tabula/orders/ai/query') {
                return { status: 200, headers: {}, data: queryProposal }
            }
            return { status: 200, headers: {}, data: routedResponse }
        })

        const payload = createRoutedPayload({
            dynamic: { preferences: { formatting_rules: [savedRule] } },
            state: { now: '2026-01-01T00:00:00Z' },
        })
        const table = createScopedTable(payload, { transport, httpClient: client, syncUrl: false })

        // First apply a query turn so conversationHistory has 1 turn
        await table.ai.submitAiQuery('Pending orders')
        await table.ai.applyAiProposal()

        const result = await table.ai.submitAiRoutedPrompt('Only over 500', { mergeMode: 'replace' })
        expect(result).toEqual(routedResponse)

        const routeCall = calls.find((c) => c.url === '/tabula/orders/ai/route')
        expect(routeCall).toBeDefined()
        expect(routeCall?.method).toBe('POST')
        expect(routeCall?.body).toMatchObject({
            prompt: 'Only over 500',
            merge_mode: 'replace',
            existing_rules: [savedRule],
            history: [
                {
                    prompt: 'Pending orders',
                    applied_explanation: 'Filtered to pending orders.',
                },
            ],
        })
        expect((routeCall?.body as { state: Record<string, unknown> }).state).not.toHaveProperty('now')
        expect(table.ai.intentRoute.value).toEqual(routedResponse.route)
        expect(table.ai.intentRouteStatus.value).toBe('ready')
        expect(table.ai.intentRoutePartialFailures.value).toEqual([])
    })

    it('hydrates conditional_formatting, query, and both together without clobbering each other', async () => {
        const transport = createMockTransport()
        const savedRule = createSampleRule({ id: 'saved_1', name: 'Existing saved', priority: 0 })
        const proposedRule = createSampleRule({ id: 'ai_fmt_new', name: 'Amber over $3k', priority: 0 })
        const formattingProposal: AiFormattingProposalResponse = {
            proposal_id: 'fmt_1',
            schema_hash: 'h',
            merge_mode: 'merge',
            proposed_rules: [proposedRule],
            explanation: 'Highlighted pending orders over $3,000.',
            confidence: 0.95,
            ambiguities: [],
            dropped_rules: [],
            cached: false,
        }
        const queryProposal: AiQueryProposalResponse = {
            proposal_id: 'q_2',
            schema_hash: 'h',
            patch: { filters: { status: 'pending' } },
            validated_state: createRoutedPayload().state,
            applied_chips: [
                { type: 'filter', key: 'status', label: 'Status', value_label: 'Pending' },
            ],
            explanation: 'Filtered to pending orders.',
            confidence: 0.91,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }

        let mode: 'fmt' | 'query' | 'both' = 'fmt'
        const { client } = createStubHttpClient(() => {
            if (mode === 'fmt') {
                return {
                    status: 200,
                    headers: {},
                    data: {
                        route: makeRoute('conditional_formatting'),
                        dispatch: 'server',
                        proposals: { conditional_formatting: formattingProposal },
                        partial_failures: [],
                    } satisfies AiRoutedProposalResponse,
                }
            }
            if (mode === 'query') {
                return {
                    status: 200,
                    headers: {},
                    data: {
                        route: makeRoute('query'),
                        dispatch: 'server',
                        proposals: { query: queryProposal },
                        partial_failures: [],
                    } satisfies AiRoutedProposalResponse,
                }
            }
            return {
                status: 200,
                headers: {},
                data: {
                    route: makeRoute('conditional_formatting', {
                        capabilities: ['conditional_formatting', 'query'],
                    }),
                    dispatch: 'server',
                    proposals: {
                        conditional_formatting: { ...formattingProposal, merge_mode: 'replace' },
                        query: queryProposal,
                    },
                    partial_failures: [],
                } satisfies AiRoutedProposalResponse,
            }
        })

        const table = createScopedTable(
            createRoutedPayload({
                dynamic: { preferences: { formatting_rules: [savedRule] } },
            }),
            { transport, httpClient: client, syncUrl: false },
        )

        // 1. Formatting-only server dispatch (merge base preserves saved_1)
        mode = 'fmt'
        await table.ai.submitAiRoutedPrompt('Highlight pending orders over $3,000')
        expect(table.ai.formattingStatus.value).toBe('preview')
        expect(table.ai.formattingProposal.value).toEqual(formattingProposal)
        expect(table.draftFormattingRules.value?.map((r) => r.id)).toEqual([
            'saved_1',
            'ai_fmt_new',
        ])
        expect(table.ai.queryStatus.value).toBe('idle')

        // 2. Query-only server dispatch sets proposal and clears stale unapplied proposal state cleanly
        mode = 'query'
        await table.ai.submitAiRoutedPrompt('Show pending orders')
        expect(table.ai.queryStatus.value).toBe('proposal')
        expect(table.ai.proposal.value).toEqual(queryProposal)

        // 3. Both proposals hydrate together in one response (with replace base for formatting)
        mode = 'both'
        await table.ai.submitAiRoutedPrompt('Filter and highlight pending orders over $3,000')
        expect(table.ai.queryStatus.value).toBe('proposal')
        expect(table.ai.proposal.value).toEqual(queryProposal)
        expect(table.ai.formattingStatus.value).toBe('preview')
        expect(table.draftFormattingRules.value?.map((r) => r.id)).toEqual(['ai_fmt_new'])
    })

    it('hydrates remaining server-dispatched capability proposals across all tokens', async () => {
        const transport = createMockTransport()
        let nextResponse!: AiRoutedProposalResponse
        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: nextResponse,
        }))
        const table = createScopedTable(createRoutedPayload(), {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        const actionProp: AiActionProposalResponse = {
            proposal_id: 'act_1',
            action_key: 'archive',
            action_label: 'Archive',
            action_description: null,
            action_variant: 'default',
            scope: 'bulk',
            is_bulk_edit: false,
            fields: [],
            confirm: null,
            target_mode: 'query',
            selection_mode: 'matching',
            explanation: 'Archive matching',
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
            eligible_count: 1,
            skipped_count: 0,
            skipped_reasons: [],
            impacts: [],
            warnings: [],
            blockers: [],
            affected_items: {
                columns: [],
                rows: [{ _key: '1', cells: { status: 'pending' } }],
                meta: { page: 1, per_page: 25, total: 1, last_page: 1, search: '', has_more: false },
            },
            ai_action_token: 'tok_1',
            impact_token: null,
            expires_at: '2026-12-31T00:00:00Z',
            state_hash: 'h',
        }
        nextResponse = {
            route: makeRoute('action'),
            dispatch: 'server',
            proposals: { action: actionProp },
            partial_failures: [],
        }
        await table.ai.submitAiRoutedPrompt('Archive pending')
        expect(table.ai.actionProposalStatus.value).toBe('ready')
        expect(table.ai.actionProposal.value?.action_key).toBe('archive')

        const batchProp: AiBatchEditStagingResponse = {
            proposal_id: 'be_1',
            schema_hash: 'h',
            target_scope: 'current_view',
            target_query_patch: null,
            target_chips: [],
            drafts: [
                {
                    row_key: '1',
                    row_label: '#1',
                    column: 'status',
                    column_label: 'Status',
                    interaction: 'update',
                    current_value: 'pending',
                    proposed_value: 'review',
                    current_display: 'pending',
                    proposed_display: 'review',
                    _version: null,
                },
            ],
            explanation: 'Stage status to review',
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
            total_matching_rows: 1,
            affected_row_count: 1,
            truncated: false,
            capped_at: 100,
        }
        nextResponse = {
            route: makeRoute('batch_edits'),
            dispatch: 'server',
            proposals: { batch_edits: batchProp },
            partial_failures: [],
        }
        await table.ai.submitAiRoutedPrompt('Set status to review')
        expect(table.ai.batchEditStatus.value).toBe('staged')
        expect(table.isBatchEditMode.value).toBe(true)

        const formulaProp: AiFormulaProposalResponse = {
            proposal_id: 'f_1',
            label: 'Tax',
            expression: 'total * 0.1',
            format: 'number',
            decimals: 2,
            currency_code: null,
            prefix: null,
            suffix: null,
            sql_sortable: true,
            sql_compilable: true,
            sql_non_compilable_reason: null,
            referenced_columns: ['total'],
            explanation: '10% tax',
            confidence: 0.9,
            ambiguities: [],
            warnings: [],
            preview_rows: [],
            cached: false,
            schema_hash: 'h',
        }
        nextResponse = {
            route: makeRoute('formula'),
            dispatch: 'server',
            proposals: { formula: formulaProp },
            partial_failures: [],
        }
        await table.ai.submitAiRoutedPrompt('Add tax formula')
        expect(table.ai.formulaStatus.value).toBe('ready')
        expect(table.ai.formulaProposal.value?.expression).toBe('total * 0.1')

        const savedViewProp: AiSavedViewProposalResponse = {
            proposal_id: 'sv_1',
            schema_hash: 'h',
            operation: 'create',
            target_view_id: null,
            converted_from_update: false,
            blocked_target: null,
            duplicate_source_view_id: null,
            name: 'High Value',
            group: null,
            is_shared: false,
            is_default: false,
            is_pinned: false,
            is_locked: false,
            state_patch: {},
            ui_patch: {},
            proposed_state: {},
            applied_chips: [],
            column_chips: [],
            permissions: { can_share: false, can_lock: false },
            quota: { used: 0, max: 10, remaining: 10 },
            explanation: 'Create saved view',
            confidence: 0.9,
            ambiguities: [],
            dropped_fields: [],
            warnings: [],
            cached: false,
        }
        nextResponse = {
            route: makeRoute('saved_view'),
            dispatch: 'server',
            proposals: { saved_view: savedViewProp },
            partial_failures: [],
        }
        await table.ai.submitAiRoutedPrompt('Save this view')
        expect(table.ai.savedViewStatus.value).toBe('proposal')
        expect(table.ai.savedViewProposal.value?.name).toBe('High Value')

        const qcProp: AiQuickCreateProposalResponse = {
            proposal_id: 'qc_1',
            schema_hash: 'h',
            merge_mode: 'fill_empty',
            values: { status: 'pending' },
            fields: {},
            validation_errors: {},
            missing_required_fields: [],
            dropped_fields: [],
            warnings: [],
            explanation: 'Prefill order',
            confidence: 0.9,
            ready_to_create: true,
            cached: false,
        }
        nextResponse = {
            route: makeRoute('quick_create'),
            dispatch: 'server',
            proposals: { quick_create: qcProp },
            partial_failures: [],
        }
        await table.ai.submitAiRoutedPrompt('New pending order')
        expect(table.ai.quickCreateStatus.value).toBe('ready')
        expect(table.ai.quickCreateProposal.value?.values).toEqual({ status: 'pending' })

        const summaryProp: AiSummaryResponse = {
            headline: 'Pending orders summary',
            bullets: ['Total $4,500'],
            anomalies: [],
            suggested_follow_ups: [],
            based_on_row_count: 1,
            included_row_sample: false,
            cached: false,
            generated_at: '2026-12-10T00:00:00Z',
        }
        nextResponse = {
            route: makeRoute('summarize'),
            dispatch: 'server',
            proposals: { summarize: summaryProp },
            partial_failures: [],
        }
        await table.ai.submitAiRoutedPrompt('Summarize this view')
        expect(table.ai.summaryStatus.value).toBe('ready')
        expect(table.ai.summary.value?.headline).toBe('Pending orders summary')

        const invProp: AiOutlierInvestigationResponse = {
            investigation_id: 'inv_1',
            schema_hash: 'h',
            status: 'clean',
            summary: 'No outliers',
            cards: [],
            profiled_row_count: 1,
            profiled_column_count: 3,
            profile_truncated: false,
            dropped_cards: [],
            cached: false,
            generated_at: '2026-12-10T00:00:00Z',
        }
        nextResponse = {
            route: makeRoute('investigate'),
            dispatch: 'server',
            proposals: { investigate: invProp },
            partial_failures: [],
        }
        await table.ai.submitAiRoutedPrompt('Find outliers')
        expect(table.ai.outlierStatus.value).toBe('ready')
        expect(table.ai.outlierInvestigation.value?.investigation_id).toBe('inv_1')

        const triageProp: AiApprovalTriageResponse = {
            chain_key: 'orders',
            headline: '1 pending approval',
            bullets: [],
            priority_callouts: [],
            filter_chips: [],
            handoff: null,
            metrics: {
                pending_my_approval: 1,
                overdue_sla_count: 0,
                due_soon_sla_count: 0,
                due_soon_window_hours: 24,
                max_overdue_hours: null,
                oldest_pending_hours: 2,
                blocked_by_maker_checker_count: 0,
                break_glass_eligible_count: 0,
                already_voted_by_actor_count: 0,
                delegated_actionable_count: 0,
                quorum_in_progress_count: 0,
                total_pending_visible: 1,
                evaluated_pending_rows: 1,
                is_truncated: false,
                amount_totals_by_currency: [],
                stage_breakdown: [],
            },
            dropped_fields: [],
            pii_free_aggregates_only: true,
            cached: false,
            generated_at: '2026-12-10T00:00:00Z',
        }
        nextResponse = {
            route: makeRoute('approval_triage'),
            dispatch: 'server',
            proposals: { approval_triage: triageProp },
            partial_failures: [],
        }
        await table.ai.submitAiRoutedPrompt('Triage approvals')
        expect(table.ai.triageStatus.value).toBe('ready')
        expect(table.ai.triage.value?.headline).toBe('1 pending approval')

        const diagProp: AiDiagnosticResponse = {
            diagnostic_id: 'diag_1',
            mode: 'missing_record',
            status: 'not_found_in_scope',
            headline: 'Not found',
            summary: 'Record missing',
            resolved_lookup: [],
            resolved_action: null,
            matched_count: 0,
            blockers: [],
            remediations: [],
            row_diagnostics: [],
            used_ai: false,
            cached: false,
            generated_at: '2026-12-10T00:00:00Z',
        }
        nextResponse = {
            route: makeRoute('diagnose'),
            dispatch: 'server',
            proposals: { diagnose: diagProp },
            partial_failures: [],
        }
        await table.ai.submitAiRoutedPrompt('Why is order #99 missing?')
        expect(table.ai.diagnosticStatus.value).toBe('ready')
        expect(table.ai.diagnosticResult.value?.diagnostic_id).toBe('diag_1')

        const whatIfProp: AiWhatIfSimulationResponse = {
            simulation_id: 'wi_1',
            read_only: true,
            target_column: 'total',
            target_column_label: 'Total',
            target_kind: 'number',
            target_format: {
                in_cents: false,
                decimals: 2,
                prefix: null,
                suffix: null,
                unit: null,
                locale: 'en',
            },
            spec: {
                target_column: 'total',
                operation: 'discount_percent',
                value: 10,
                scope_application: 'active_view',
                scope_patch: {},
                scope_chips: [],
                group_by: null,
                available_dimensions: [],
            },
            multi_currency: false,
            combined_total_omitted_reason: null,
            summary: null,
            currencies: [],
            group_by: null,
            truncated: false,
            evaluated_rows: 1,
            truncation_cap: null,
            execution_mode: 'sql',
            scenario_label: '10% discount',
            explanation: 'Simulated 10% discount',
            confidence: 0.9,
            ambiguities: [],
            dropped_fields: [],
            handoffs: {
                filter_view: { available: false },
                batch_edit: { available: false, prompt: null },
                bulk_action: { available: false, prompt: null },
            },
            cached: false,
            computed_at: '2026-12-10T00:00:00Z',
        }
        nextResponse = {
            route: makeRoute('what_if'),
            dispatch: 'server',
            proposals: { what_if: whatIfProp },
            partial_failures: [],
        }
        await table.ai.submitAiRoutedPrompt('What if 10% discount?')
        expect(table.ai.whatIfStatus.value).toBe('ready')
        expect(table.ai.whatIfResult.value?.simulation_id).toBe('wi_1')
    })

    it('client dispatch delegates once to the mapped endpoint for every capability token', async () => {
        const { aiProposeAction: _omit, ...transport } = createMockTransport()
        const expectedEndpoints: Record<AiRoutedCapabilityToken, string> = {
            query: '/tabula/orders/ai/query',
            conditional_formatting: '/tabula/orders/ai/conditional-formatting',
            action: '/tabula/orders/ai/action/propose',
            batch_edits: '/tabula/orders/ai/batch-edits',
            formula: '/tabula/orders/ai/formula',
            saved_view: '/tabula/orders/ai/saved-views',
            quick_create: '/tabula/orders/ai/quick-create',
            summarize: '/tabula/orders/ai/summarize',
            investigate: '/tabula/orders/ai/investigate',
            approval_triage: '/tabula/orders/ai/approval-triage',
            diagnose: '/tabula/orders/ai/diagnose',
            what_if: '/tabula/orders/ai/what-if',
        }

        let currentPrimary: AiRoutedCapabilityToken = 'query'
        const { client, calls } = createStubHttpClient((req) => {
            if (req.url === '/tabula/orders/ai/route') {
                return {
                    status: 200,
                    headers: {},
                    data: {
                        route: makeRoute(currentPrimary, { dispatch: 'client' }),
                        dispatch: 'client',
                        proposals: {},
                        partial_failures: [],
                    } satisfies AiRoutedProposalResponse,
                }
            }
            if (req.url === '/tabula/orders/ai/action/propose') {
                return {
                    status: 200,
                    headers: {},
                    data: {
                        proposal_id: 'a',
                        action_key: 'x',
                        action_label: 'X',
                        action_description: null,
                        action_variant: 'default',
                        scope: 'bulk',
                        is_bulk_edit: false,
                        fields: [],
                        confirm: null,
                        target_mode: 'query',
                        selection_mode: 'matching',
                        explanation: 'X',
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
                        eligible_count: 0,
                        skipped_count: 0,
                        skipped_reasons: [],
                        impacts: [],
                        warnings: [],
                        blockers: [],
                        affected_items: {
                            columns: [],
                            rows: [],
                            meta: {
                                page: 1,
                                per_page: 25,
                                total: 0,
                                last_page: 1,
                                search: '',
                                has_more: false,
                            },
                        },
                        ai_action_token: 't',
                        impact_token: null,
                        expires_at: '2026-12-31T00:00:00Z',
                        state_hash: 'h',
                    } satisfies AiActionProposalResponse,
                }
            }
            if (req.url === '/tabula/orders/ai/batch-edits') {
                return {
                    status: 200,
                    headers: {},
                    data: {
                        proposal_id: 'b',
                        schema_hash: 'h',
                        target_scope: 'current_view',
                        target_query_patch: null,
                        target_chips: [],
                        drafts: [],
                        explanation: 'None',
                        confidence: 0.8,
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
                        total_matching_rows: 0,
                        affected_row_count: 0,
                        truncated: false,
                        capped_at: 100,
                    } satisfies AiBatchEditStagingResponse,
                }
            }
            if (req.url === '/tabula/orders/ai/saved-views') {
                return {
                    status: 200,
                    headers: {},
                    data: {
                        proposal_id: 'sv',
                        schema_hash: 'h',
                        operation: 'create',
                        target_view_id: null,
                        converted_from_update: false,
                        blocked_target: null,
                        duplicate_source_view_id: null,
                        name: 'View',
                        group: null,
                        is_shared: false,
                        is_default: false,
                        is_pinned: false,
                        is_locked: false,
                        state_patch: {},
                        ui_patch: {},
                        proposed_state: {},
                        applied_chips: [],
                        column_chips: [],
                        permissions: { can_share: false, can_lock: false },
                        quota: { used: 0, max: 10, remaining: 10 },
                        explanation: 'View',
                        confidence: 0.9,
                        ambiguities: [],
                        dropped_fields: [],
                        warnings: [],
                        cached: false,
                    } satisfies AiSavedViewProposalResponse,
                }
            }
            return {
                status: 200,
                headers: {},
                data: {
                    proposal_id: 'generic',
                    proposed_rules: [],
                    merge_mode: 'merge',
                    explanation: 'ok',
                    confidence: 0.9,
                    ambiguities: [],
                    dropped_rules: [],
                    dropped_fields: [],
                    applied_chips: [],
                    patch: {},
                    validated_state: {},
                    values: {},
                    fields: {},
                    validation_errors: {},
                    missing_required_fields: [],
                    warnings: [],
                },
            }
        })

        const table = createScopedTable(createRoutedPayload(), {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        for (const [token, targetUrl] of Object.entries(expectedEndpoints) as Array<
            [AiRoutedCapabilityToken, string]
        >) {
            calls.length = 0
            currentPrimary = token
            await table.ai.submitAiRoutedPrompt(`Prompt for ${token}`)
            expect(calls.map((c) => c.url)).toEqual(['/tabula/orders/ai/route', targetUrl])
            if (token === 'summarize' || token === 'investigate') {
                expect(calls[1]?.body).toMatchObject({ prompt: `Prompt for ${token}` })
            }
        }
    })

    it('omits merge_mode unless explicitly passed and forwards selected_row_keys, ui_state, and active_view_id when present', async () => {
        const transport = createMockTransport()
        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: {
                route: makeRoute('query'),
                dispatch: 'server',
                proposals: {},
                partial_failures: [],
            } satisfies AiRoutedProposalResponse,
        }))

        const baseTable = createScopedTable(
            createRoutedPayload({
                schema: {
                    capabilities: {
                        ai_saved_views: false,
                        ai_diagnostics: false,
                    },
                    ai: {
                        saved_views: false,
                        diagnostics: false,
                    },
                },
            }),
            {
                transport,
                httpClient: client,
                syncUrl: false,
            },
        )

        await baseTable.ai.submitAiRoutedPrompt('Filter pending')
        const firstRouteBody = calls[0]?.body as Record<string, unknown>
        expect(firstRouteBody).not.toHaveProperty('merge_mode')
        expect(firstRouteBody).not.toHaveProperty('selected_row_keys')
        expect(firstRouteBody).not.toHaveProperty('ui_state')
        expect(firstRouteBody).not.toHaveProperty('active_view_id')
        expect(firstRouteBody).not.toHaveProperty('diagnostics')
        expect(firstRouteBody).not.toHaveProperty('current_views')

        calls.length = 0
        const contextPayload = createRoutedPayload({
            schema: {
                capabilities: {
                    row_selection: true,
                    column_visibility: true,
                    ai_column_visibility: true,
                    column_ordering: true,
                    ai_column_layout: true,
                },
                ai: {
                    column_visibility: true,
                    column_layout: true,
                },
            },
            dynamic: {
                views: [
                    {
                        id: 'view_finance',
                        name: 'Finance',
                        group: null,
                        is_preset: false,
                        is_shared: false,
                        is_locked: false,
                        is_pinned: false,
                        is_default: false,
                        can_edit: true,
                        state: {},
                    },
                ],
            },
            state: { view: 'view_finance' },
        })
        const contextTable = createScopedTable(contextPayload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })
        contextTable.toggleRowSelection(contextTable.rows.value[0]!, true)

        await contextTable.ai.submitAiRoutedPrompt('Stage updates', { mergeMode: 'replace' })
        const secondRouteBody = calls[0]?.body as Record<string, unknown>
        expect(secondRouteBody.merge_mode).toBe('replace')
        expect(secondRouteBody.selected_row_keys).toEqual(['1'])
        expect(secondRouteBody.active_view_id).toBe('view_finance')
        expect(secondRouteBody.ui_state).toMatchObject({
            column_visibility: { id: true, status: true, total: true },
        })
    })

    it('maps route errors to intentRouteStatus=error, preserves queryBudgetExceeded, and calls onError', async () => {
        const transport = createMockTransport()
        const onError = vi.fn()
        const { client } = createStubHttpClient(() =>
            Promise.reject(
                new TableHttpError({
                    message: 'Token budget exceeded',
                    status: 429,
                    code: 'ai_token_budget_exceeded',
                    budgetScope: 'user_daily',
                    resetAt: '2026-12-11T00:00:00Z',
                    retryAfter: 3600,
                }),
            ),
        )

        const table = createScopedTable(createRoutedPayload(), {
            transport,
            httpClient: client,
            syncUrl: false,
            onError,
        })

        const result = await table.ai.submitAiRoutedPrompt('Highlight pending')
        expect(result).toBeNull()
        expect(table.ai.intentRouteStatus.value).toBe('error')
        expect(table.ai.intentRouteError.value).toBeTruthy()
        expect(table.ai.queryError.value).toBe(table.ai.intentRouteError.value)
        expect(table.ai.queryBudgetExceeded.value).toMatchObject({
            scope: 'user_daily',
            resetAt: '2026-12-11T00:00:00Z',
            retryAfter: 3600,
        })
        expect(onError).toHaveBeenCalledTimes(1)
    })

    it('forwards diagnostics (respecting diagnostics_max_row_keys) and stage-2 saved_view context (ui_state.columns + client current_views)', async () => {
        const transport = createMockTransport()
        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: {
                route: makeRoute('diagnose'),
                dispatch: 'server',
                proposals: {},
                partial_failures: [],
            } satisfies AiRoutedProposalResponse,
        }))

        const payload = createRoutedPayload({
            schema: {
                preference_driver: 'client',
                capabilities: {
                    row_selection: true,
                    column_visibility: true,
                    ai_column_visibility: true,
                    saved_views: true,
                    ai_saved_views: true,
                    ai_diagnostics: true,
                },
                ai: {
                    column_visibility: true,
                    saved_views: true,
                    diagnostics: true,
                    diagnostics_max_row_keys: 2,
                },
            },
            rows: [
                createTableRow({ _key: 'r1', cells: { id: 1, status: 'pending', total: 100 } }),
                createTableRow({ _key: 'r2', cells: { id: 2, status: 'pending', total: 200 } }),
                createTableRow({ _key: 'r3', cells: { id: 3, status: 'pending', total: 300 } }),
            ],
            dynamic: {
                views: [
                    {
                        id: 'preset_all',
                        name: 'All Preset',
                        group: null,
                        is_preset: true,
                        is_shared: true,
                        is_locked: true,
                        is_pinned: false,
                        is_default: false,
                        can_edit: false,
                        state: {},
                    },
                ],
            },
        })

        const table = createScopedTable(payload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })
        await table.saveView({ name: 'Pending Big', group: 'Ops' })
        table.toggleRowSelection(table.rows.value[0]!, true)
        table.toggleRowSelection(table.rows.value[1]!, true)
        table.toggleRowSelection(table.rows.value[2]!, true)

        await table.ai.submitAiRoutedPrompt('Why are rows blocked?')
        const routeBody = calls[0]?.body as Record<string, unknown>
        expect(routeBody.diagnostics).toEqual({
            prompt: 'Why are rows blocked?',
            state: expect.objectContaining({ search: '' }),
            row_keys: ['r1', 'r2'],
        })
        expect(routeBody.ui_state).toMatchObject({
            column_visibility: { id: true, status: true, total: true },
            columns: {
                visible: ['id', 'status', 'total'],
                order: ['id', 'status', 'total'],
                pinned: { left: [], right: [] },
            },
        })
        expect(routeBody.current_views).toEqual([
            {
                id: expect.stringMatching(/^client_/),
                name: 'Pending Big',
                group: 'Ops',
            },
        ])

        // Database preference_driver omits current_views while still forwarding ui_state.columns
        calls.length = 0
        const dbPayload = createRoutedPayload({
            schema: {
                preference_driver: 'database',
                capabilities: {
                    saved_views: true,
                    ai_saved_views: true,
                    ai_diagnostics: true,
                },
                ai: {
                    saved_views: true,
                    diagnostics: true,
                },
            },
            dynamic: {
                views: [
                    {
                        id: 'view_db',
                        name: 'DB View',
                        group: null,
                        is_preset: false,
                        is_shared: false,
                        is_locked: false,
                        is_pinned: false,
                        is_default: false,
                        can_edit: true,
                        state: {},
                    },
                ],
            },
        })
        const dbTable = createScopedTable(dbPayload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })
        await dbTable.ai.submitAiRoutedPrompt('Save this view')
        const dbBody = calls[0]?.body as Record<string, unknown>
        expect(dbBody).not.toHaveProperty('current_views')
        expect(dbBody.ui_state).toMatchObject({
            columns: {
                visible: ['id', 'status', 'total'],
            },
        })
        expect(dbBody.diagnostics).toEqual({
            prompt: 'Save this view',
            state: expect.objectContaining({ search: '' }),
        })
    })

    it('resets lastProposedQueryState and lastProposedSelection when hydrating server-dispatched proposals.action', async () => {
        const transport = createMockTransport()

        const makeActionProposal = (
            overrides: Partial<AiActionProposalResponse> = {},
        ): AiActionProposalResponse => ({
            proposal_id: 'act_reset_1',
            action_key: 'archive',
            action_label: 'Archive',
            action_description: null,
            action_variant: 'default',
            scope: 'bulk',
            is_bulk_edit: false,
            fields: [],
            confirm: null,
            target_mode: 'query',
            selection_mode: 'matching',
            explanation: 'Archive matching',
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
            eligible_count: 1,
            skipped_count: 0,
            skipped_reasons: [],
            impacts: [],
            warnings: [],
            blockers: [],
            affected_items: {
                columns: [],
                rows: [{ _key: '1', cells: { status: 'pending' } }],
                meta: { page: 1, per_page: 25, total: 1, last_page: 1, search: '', has_more: false },
            },
            ai_action_token: 'tok_reset',
            impact_token: null,
            expires_at: '2026-12-31T00:00:00Z',
            state_hash: 'h',
            ...overrides,
        })

        let routedSelectionMode: 'keys' | 'matching' = 'keys'
        const { client } = createStubHttpClient((req) => {
            if (req.url === '/tabula/orders/ai/action/propose') {
                return {
                    status: 200,
                    headers: {},
                    data: makeActionProposal({
                        proposal_id: 'act_direct',
                        target_mode: 'current_selection',
                        selection_mode: 'keys',
                    }),
                }
            }
            return {
                status: 200,
                headers: {},
                data: {
                    route: makeRoute('action'),
                    dispatch: 'server',
                    proposals: {
                        action: makeActionProposal({
                            proposal_id: `act_routed_${routedSelectionMode}`,
                            selection_mode: routedSelectionMode,
                        }),
                    },
                    partial_failures: [],
                } satisfies AiRoutedProposalResponse,
            }
        })

        const payload = createRoutedPayload({
            schema: {
                capabilities: { row_selection: true },
            },
        })

        const table = createScopedTable(payload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })
        table.toggleRowSelection(table.rows.value[0]!, true)

        // 1. Direct proposeAiAction populates lastProposedSelection = ['1'] and lastProposedQueryState (filters: {})
        await table.ai.proposeAiAction('Archive selected', { includeSelection: true })

        // 2. Update queryState, then submit via ai_route returning server-dispatched proposals.action (selection_mode: 'keys')
        table.setFilter('status', 'urgent')
        routedSelectionMode = 'keys'
        await table.ai.submitAiRoutedPrompt('Archive urgent')
        await table.ai.confirmAiAction()

        expect(transport.actionCalls).toHaveLength(1)
        expect(transport.actionCalls[0]?.payload).toMatchObject({
            scope: 'bulk',
            select_all_matching: false,
            keys: [],
        })

        // 3. Server-dispatched proposals.action with selection_mode: 'matching' uses rawState at route time (filters: { status: 'urgent' })
        routedSelectionMode = 'matching'
        await table.ai.submitAiRoutedPrompt('Archive urgent matching')
        await table.ai.confirmAiAction()

        expect(transport.actionCalls).toHaveLength(2)
        expect(transport.actionCalls[1]?.payload).toMatchObject({
            scope: 'bulk',
            select_all_matching: true,
            query: expect.objectContaining({ filters: { status: 'urgent' } }),
        })
    })
})

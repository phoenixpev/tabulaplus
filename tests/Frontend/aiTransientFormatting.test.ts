import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { effectScope, type EffectScope } from 'vue'
import TableAiFormattingPreviewBanner from '../../resources/js/components/TableAiFormattingPreviewBanner.vue'
import TableFormattingRulesModal from '../../resources/js/components/TableFormattingRulesModal.vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import {
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import type { TableHttpClient, TableHttpRequest, TableHttpResponse } from '../../resources/js/types/transport'
import type {
    AiFormattingProposalResponse,
    ConditionalFormattingRule,
    SetOperationPayload,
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

function createSampleRule(
    id: string,
    overrides: Partial<ConditionalFormattingRule> = {},
): ConditionalFormattingRule {
    return {
        id,
        name: `Rule ${id}`,
        enabled: true,
        priority: 0,
        scope: 'row',
        target_column: null,
        condition: {
            combinator: 'and',
            rules: [{ field: 'status', operator: 'equals', value_type: 'literal', value: 'overdue' }],
        },
        style: {
            tone: 'warning',
            palette: null,
            emphasis: 'tinted',
        },
        ...overrides,
    }
}

function createTransientPayload(overrides?: Parameters<typeof createTablePayload>[0]) {
    return createTablePayload({
        ...overrides,
        schema: {
            name: 'orders',
            preference_driver: overrides?.schema?.preference_driver ?? 'database',
            capabilities: {
                conditional_formatting: true,
                saved_views: true,
                ai_query: true,
                ai_conditional_formatting: true,
                ai_transient_highlights: true,
                ...(overrides?.schema?.capabilities ?? {}),
            },
            conditional_formatting: {
                can_manage: true,
                max_rules: 20,
                fields: [
                    {
                        key: 'status',
                        label: 'Status',
                        type: 'enum',
                        operators: ['equals'],
                        column_compare_operators: [],
                    },
                    {
                        key: 'amount',
                        label: 'Amount',
                        type: 'number',
                        operators: ['gt'],
                        column_compare_operators: [],
                    },
                ],
                ...(overrides?.schema?.conditional_formatting ?? {}),
            },
            ai: {
                query: true,
                conditional_formatting: true,
                transient_highlights: true,
                ...(overrides?.schema?.ai ?? {}),
            },
        },
        columns: overrides?.columns ?? [
            createColumnSchema({ key: 'id', label: 'ID' }),
            createColumnSchema({ key: 'status', label: 'Status' }),
            createColumnSchema({ key: 'amount', label: 'Amount' }),
        ],
        rows: overrides?.rows ?? [
            createTableRow({ _key: '1', cells: { id: 1, status: 'overdue', amount: 6000 } }),
            createTableRow({ _key: '2', cells: { id: 2, status: 'paid', amount: 500 } }),
        ],
    })
}

describe('FEAT-45 Transient Formatting Highlights', () => {
    const scopes: EffectScope[] = []

    afterEach(() => {
        while (scopes.length > 0) {
            scopes.pop()?.stop()
        }
    })

    it('prepends ephemeral rules to effectiveFormattingRules, passes them to evaluator, and caps at 5 rules', () => {
        const persisted = createSampleRule('persisted_1', { name: 'Persisted' })
        const draft = createSampleRule('draft_1', { name: 'Draft' })
        const evaluatedCalls: Array<readonly ConditionalFormattingRule[]> = []
        const countCalls: ConditionalFormattingRule[] = []

        const payload = createTransientPayload({
            dynamic: { preferences: { formatting_rules: [persisted] } },
        })
        const transport = createMockTransport()
        const { client } = createStubHttpClient(() => ({ status: 200, headers: {}, data: {} }))

        let table!: ReturnType<typeof useServerTable>
        const scope = effectScope()
        scope.run(() => {
            table = useServerTable(payload, {
                transport,
                httpClient: client,
                syncUrl: false,
                formattingEvaluator: {
                    evaluateFormattingForRows: (_rows, rules) => {
                        evaluatedCalls.push(rules)
                        return new Map()
                    },
                    countRuleMatches: (_rows, rule) => {
                        countCalls.push(rule)
                        return 1
                    },
                },
            })
        })
        scopes.push(scope)

        // Cap at max 5 transient rules
        const sevenRules = Array.from({ length: 7 }, (_, i) => createSampleRule(`eph_${i}`))
        table.setEphemeralFormattingRules(sevenRules)

        expect(table.ephemeralFormattingRules.value).toHaveLength(5)
        expect(table.ephemeralFormattingRules.value.every((r) => r.transient === true)).toBe(true)

        // Ephemeral prepended ahead of persisted
        expect(table.effectiveFormattingRules.value.map((r) => r.id)).toEqual([
            'eph_0',
            'eph_1',
            'eph_2',
            'eph_3',
            'eph_4',
            'persisted_1',
        ])

        // Evaluated formatting receives combined list with ephemeral first
        void table.evaluatedFormatting.value
        expect(evaluatedCalls.at(-1)?.[0]?.id).toBe('eph_0')

        // Draft and ephemeral coexist: draft replaces persisted, ephemeral still on top
        table.setDraftFormattingRules([draft])
        expect(table.effectiveFormattingRules.value.map((r) => r.id)).toEqual([
            'eph_0',
            'eph_1',
            'eph_2',
            'eph_3',
            'eph_4',
            'draft_1',
        ])

        // Match count calls countFormattingRuleMatches with ephemeral rule
        expect(table.countFormattingRuleMatches(table.ephemeralFormattingRules.value[0]!)).toBe(1)
        expect(countCalls[0]?.id).toBe('eph_0')
    })

    it('strips transient markers in saveFormattingRules and excludes ephemeral rules from savePreferences and saveView', async () => {
        const persisted = createSampleRule('persisted_1')
        const ephemeral = createSampleRule('eph_1')
        const sentPayloads: SetOperationPayload[] = []

        const payload = createTransientPayload({
            dynamic: { preferences: { formatting_rules: [persisted] } },
        })
        const transport = createMockTransport({
            async setHandler(call) {
                sentPayloads.push(call.payload)
                if (call.payload.operation === 'save_view') {
                    return {
                        ok: true,
                        view: {
                            id: 'v_new',
                            name: call.payload.name,
                            group: null,
                            is_preset: false,
                            is_shared: false,
                            is_locked: false,
                            is_pinned: false,
                            is_default: false,
                            can_edit: true,
                            state: call.payload.state,
                        },
                    }
                }
                if (call.payload.operation === 'update_view') {
                    return {
                        ok: true,
                        view: {
                            id: call.payload.view_id,
                            name: call.payload.name ?? 'My View',
                            group: null,
                            is_preset: false,
                            is_shared: false,
                            is_locked: false,
                            is_pinned: false,
                            is_default: false,
                            can_edit: true,
                            state: call.payload.state ?? {},
                        },
                    }
                }
                return { ok: true }
            },
        })
        const { client } = createStubHttpClient(() => ({ status: 200, headers: {}, data: {} }))

        let table!: ReturnType<typeof useServerTable>
        const scope = effectScope()
        scope.run(() => {
            table = useServerTable(payload, {
                transport,
                httpClient: client,
                syncUrl: false,
            })
        })
        scopes.push(scope)

        table.setEphemeralFormattingRules([ephemeral])

        // savePreferences excludes ephemeral rules
        await table.savePreferences()
        const prefCall = sentPayloads.find((p) => p.operation === 'save_preferences')
        expect(prefCall && 'formatting_rules' in prefCall ? prefCall.formatting_rules : []).toEqual([
            expect.objectContaining({ id: 'persisted_1' }),
        ])

        // saveView excludes ephemeral rules
        await table.saveView({ name: 'My View' })
        const viewCall = sentPayloads.find((p) => p.operation === 'save_view')
        expect(viewCall && 'state' in viewCall ? viewCall.state.formatting_rules : []).toEqual([
            expect.objectContaining({ id: 'persisted_1' }),
        ])

        // saveFormattingRules strips accidental transient marker (on active view & personal preferences)
        await table.saveFormattingRules([
            { ...ephemeral, transient: true } as unknown as ConditionalFormattingRule,
        ])
        const updateViewCall = sentPayloads.find((p) => p.operation === 'update_view')
        const savedViewRules =
            updateViewCall && 'state' in updateViewCall
                ? updateViewCall.state?.formatting_rules ?? []
                : []
        expect(savedViewRules).toHaveLength(1)
        expect('transient' in (savedViewRules[0] as unknown as Record<string, unknown>)).toBe(false)

        table.applyView(null)
        await table.saveFormattingRules([
            { ...ephemeral, transient: true } as unknown as ConditionalFormattingRule,
        ])
        const savedPrefCall = sentPayloads.filter((p) => p.operation === 'save_preferences').at(-1)
        const savedRules =
            savedPrefCall && 'formatting_rules' in savedPrefCall
                ? savedPrefCall.formatting_rules ?? []
                : []
        expect(savedRules).toHaveLength(1)
        expect('transient' in (savedRules[0] as unknown as Record<string, unknown>)).toBe(false)
    })

    it('reconciles ephemeral rules on schema refresh and clears bucket when conditional_formatting disables', async () => {
        const statusRule = createSampleRule('r_status')
        const amountRule = createSampleRule('r_amount', {
            condition: {
                combinator: 'and',
                rules: [{ field: 'amount', operator: 'gt', value_type: 'literal', value: 100 }],
            },
        })

        const payload = createTransientPayload()
        const refreshedWithoutAmount = createTransientPayload({
            schema: {
                conditional_formatting: {
                    fields: [
                        {
                            key: 'status',
                            label: 'Status',
                            type: 'enum',
                            operators: ['equals'],
                            column_compare_operators: [],
                        },
                    ],
                },
            },
        })
        const refreshedDisabled = createTransientPayload({
            schema: {
                capabilities: { conditional_formatting: false },
                conditional_formatting: null,
            },
        })

        let nextRefreshPayload = refreshedWithoutAmount
        const transport = createMockTransport({
            async getHandler() {
                return nextRefreshPayload
            },
        })
        const { client } = createStubHttpClient(() => ({ status: 200, headers: {}, data: {} }))

        let table!: ReturnType<typeof useServerTable>
        const scope = effectScope()
        scope.run(() => {
            table = useServerTable(payload, {
                transport,
                httpClient: client,
                syncUrl: false,
            })
        })
        scopes.push(scope)

        table.setEphemeralFormattingRules([statusRule, amountRule])
        expect(table.ephemeralFormattingRules.value).toHaveLength(2)

        await table.retry()
        expect(table.ephemeralFormattingRules.value.map((r) => r.id)).toEqual(['r_status'])
        expect(table.ephemeralFormattingRules.value[0]?.transient).toBe(true)

        nextRefreshPayload = refreshedDisabled
        await table.retry()
        expect(table.ephemeralFormattingRules.value).toEqual([])
    })

    it('renders transient preview label and promotes transient rules via Save Rule on TableAiFormattingPreviewBanner', async () => {
        const ephemeralRule = createSampleRule('eph_promo')
        const proposal: AiFormattingProposalResponse = {
            proposal_id: 'tb_ai_fmt_2',
            schema_hash: 'mock-schema-hash',
            merge_mode: 'merge',
            proposed_rules: [ephemeralRule],
            explanation: 'Highlight overdue orders.',
            confidence: 0.91,
            ambiguities: [],
            dropped_rules: [],
            cached: false,
            transient: true,
            max_transient_rules: 5,
        }

        const payload = createTransientPayload()
        const transport = createMockTransport()
        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: proposal,
        }))

        let table!: ReturnType<typeof useServerTable>
        const scope = effectScope()
        scope.run(() => {
            table = useServerTable(payload, {
                transport,
                httpClient: client,
                syncUrl: false,
                formattingEvaluator: {
                    evaluateFormattingForRows: () => new Map(),
                    countRuleMatches: () => 1,
                },
            })
        })
        scopes.push(scope)

        await table.ai.submitAiFormatting('Highlight overdue orders')
        expect(table.ephemeralFormattingRules.value).toHaveLength(1)
        expect(table.draftFormattingRules.value).toBeNull()

        const banner = mount(TableAiFormattingPreviewBanner, {
            props: { table },
        })
        await flushPromises()

        expect(banner.find('[data-tabula-ai-formatting-transient="true"]').text()).toContain(
            'Preview highlights (not saved)',
        )

        // Promote to persisted rules via Save Rules button
        await banner.find('[data-tabula-ai-formatting-save]').trigger('click')
        await flushPromises()
        expect(table.ephemeralFormattingRules.value).toHaveLength(0)
        expect(table.formattingRules.value.map((r) => r.id)).toEqual(['eph_promo'])
        banner.unmount()

        // Also verify banner renders ephemeral-only state (e.g. after compound apply) and promotes via promoteTransientFormattingRules
        table.setEphemeralFormattingRules([createSampleRule('eph_after_cmp')])
        const banner2 = mount(TableAiFormattingPreviewBanner, {
            props: { table },
        })
        await flushPromises()

        expect(banner2.find('[data-tabula-ai-formatting-transient="true"]').text()).toContain(
            'Preview highlights (not saved)',
        )
        await banner2.find('[data-tabula-ai-formatting-save]').trigger('click')
        await flushPromises()
        expect(table.ephemeralFormattingRules.value).toHaveLength(0)
        expect(table.formattingRules.value.map((r) => r.id)).toEqual([
            'eph_promo',
            'eph_after_cmp',
        ])
        banner2.unmount()
    })

    it('excludes ephemeral rules and strips transient markers in createShareableSnapshot()', async () => {
        const persisted = createSampleRule('persisted_snap')
        const ephemeral = createSampleRule('eph_snap')
        const sentPayloads: SetOperationPayload[] = []

        const payload = createTransientPayload({
            schema: {
                capabilities: { shareable_snapshots: true },
            },
            dynamic: { preferences: { formatting_rules: [persisted] } },
        })
        const transport = createMockTransport({
            async setHandler(call) {
                sentPayloads.push(call.payload)
                if (call.payload.operation === 'create_snapshot') {
                    return {
                        ok: true,
                        snapshot_id: 'snap_1',
                        url: 'https://example.test/snap/tok_1',
                        expires_at: '2026-12-31T00:00:00Z',
                    }
                }
                return { ok: true }
            },
        })
        const { client } = createStubHttpClient(() => ({ status: 200, headers: {}, data: {} }))

        let table!: ReturnType<typeof useServerTable>
        const scope = effectScope()
        scope.run(() => {
            table = useServerTable(payload, {
                transport,
                httpClient: client,
                syncUrl: false,
            })
        })
        scopes.push(scope)

        table.setEphemeralFormattingRules([ephemeral])
        const res = await table.createShareableSnapshot({ copy: false })
        expect(res?.snapshot_id).toBe('snap_1')

        const snapCall = sentPayloads.find((p) => p.operation === 'create_snapshot')
        const snapRules =
            snapCall && 'state' in snapCall
                ? ((snapCall.state as { formatting_rules?: ConditionalFormattingRule[] }).formatting_rules ?? [])
                : []
        expect(snapRules.map((r) => r.id)).toEqual(['persisted_snap'])

        // Also strip accidental transient marker on draftFormattingRules
        table.setDraftFormattingRules([
            { ...persisted, transient: true } as unknown as ConditionalFormattingRule,
        ])
        await table.createShareableSnapshot({ copy: false })
        const snapCall2 = sentPayloads.filter((p) => p.operation === 'create_snapshot').at(-1)
        const snapRules2 =
            snapCall2 && 'state' in snapCall2
                ? ((snapCall2.state as { formatting_rules?: ConditionalFormattingRule[] }).formatting_rules ?? [])
                : []
        expect(snapRules2).toHaveLength(1)
        expect('transient' in (snapRules2[0] as unknown as Record<string, unknown>)).toBe(false)
    })

    it('isolates ephemeral rules from direct TableFormattingRulesModal open, merges on Edit in Rule Builder, and clears ephemeral on save', async () => {
        const persisted = createSampleRule('persisted_1', { priority: 0 })
        const ephemeral = createSampleRule('eph_1', { priority: 0 })
        const sentPayloads: SetOperationPayload[] = []

        const payload = createTransientPayload({
            schema: {
                conditional_formatting: { max_rules: 2 },
                ai: { formatting_merge_mode: 'merge' },
            },
            dynamic: { preferences: { formatting_rules: [persisted] } },
        })
        const transport = createMockTransport({
            async setHandler(call) {
                sentPayloads.push(call.payload)
                return { ok: true }
            },
        })
        const { client } = createStubHttpClient(() => ({ status: 200, headers: {}, data: {} }))

        let table!: ReturnType<typeof useServerTable>
        const scope = effectScope()
        scope.run(() => {
            table = useServerTable(payload, {
                transport,
                httpClient: client,
                syncUrl: false,
                formattingEvaluator: {
                    evaluateFormattingForRows: () => new Map(),
                    countRuleMatches: () => 1,
                },
            })
        })
        scopes.push(scope)

        table.setEphemeralFormattingRules([ephemeral])

        // 1. Direct modal open does NOT pull ephemeral rules into draftRules
        const directModal = mount(TableFormattingRulesModal, {
            props: { table, open: true },
        })
        await flushPromises()
        expect(
            directModal
                .findAll('[data-tabula-formatting-rule]')
                .map((el) => el.attributes('data-tabula-formatting-rule')),
        ).toEqual(['persisted_1'])
        directModal.unmount()

        // 2. Edit in Rule Builder from ephemeral-only banner merges respecting merge_mode & max_rules
        table.setEphemeralFormattingRules([ephemeral, createSampleRule('eph_over_cap')])
        const banner = mount(TableAiFormattingPreviewBanner, {
            props: { table },
        })
        await flushPromises()
        await banner.find('[data-tabula-ai-formatting-edit]').trigger('click')
        expect(table.draftFormattingRules.value?.map((r) => r.id)).toEqual(['persisted_1', 'eph_1'])
        expect('transient' in (table.draftFormattingRules.value?.[1] as unknown as Record<string, unknown>)).toBe(false)

        const modal = mount(TableFormattingRulesModal, {
            props: { table, open: true },
        })
        await flushPromises()
        expect(
            modal
                .findAll('[data-tabula-formatting-rule]')
                .map((el) => el.attributes('data-tabula-formatting-rule')),
        ).toEqual(['persisted_1', 'eph_1'])

        // Save in modal clears ephemeralFormattingRules
        await modal.find('[data-tabula-formatting-save]').trigger('click')
        await flushPromises()
        expect(table.ephemeralFormattingRules.value).toEqual([])
        expect(table.formattingRules.value.map((r) => r.id)).toEqual(['persisted_1', 'eph_1'])
        modal.unmount()
        banner.unmount()
    })

    it('skips setDraftFormattingRules in restoreOrClearDraftRules when transient preview proposal is canceled', async () => {
        const proposal: AiFormattingProposalResponse = {
            proposal_id: 'tb_ai_fmt_tr_cancel',
            schema_hash: 'mock-schema-hash',
            merge_mode: 'merge',
            proposed_rules: [createSampleRule('eph_tr_1')],
            explanation: 'Transient preview.',
            confidence: 0.9,
            ambiguities: [],
            dropped_rules: [],
            cached: false,
            transient: true,
            max_transient_rules: 5,
        }
        const payload = createTransientPayload()
        const transport = createMockTransport()
        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: proposal,
        }))

        let table!: ReturnType<typeof useServerTable>
        const scope = effectScope()
        scope.run(() => {
            table = useServerTable(payload, {
                transport,
                httpClient: client,
                syncUrl: false,
                formattingEvaluator: {
                    evaluateFormattingForRows: () => new Map(),
                    countRuleMatches: () => 1,
                },
            })
        })
        scopes.push(scope)

        await table.ai.submitAiFormatting('Highlight overdue')
        const banner = mount(TableAiFormattingPreviewBanner, {
            props: { table },
        })
        await flushPromises()
        await banner.find('[data-tabula-ai-formatting-edit]').trigger('click')
        expect(table.draftFormattingRules.value?.map((r) => r.id)).toEqual(['eph_tr_1'])

        const modal = mount(TableFormattingRulesModal, {
            props: { table, open: true },
        })
        await flushPromises()
        await modal.find('[data-tabula-formatting-cancel]').trigger('click')
        await flushPromises()

        // Must revert draftFormattingRules to null (not non-transient formattingPreviewRules)
        expect(table.draftFormattingRules.value).toBeNull()
        expect(table.ephemeralFormattingRules.value.map((r) => r.id)).toEqual(['eph_tr_1'])
        modal.unmount()
        banner.unmount()
    })
})

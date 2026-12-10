import fs from 'node:fs'
import os from 'node:os'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { flushPromises, mount } from '@vue/test-utils'
import vue from '@vitejs/plugin-vue'
import { build } from 'vite'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { effectScope, nextTick, type EffectScope } from 'vue'
import DataTableContent from '../../resources/js/components/DataTableContent.vue'
import TableAiAssistantBar from '../../resources/js/components/TableAiAssistantBar.vue'
import TableAiCompoundCard from '../../resources/js/components/TableAiCompoundCard.vue'
import TableAiSavedViewPreview from '../../resources/js/components/TableAiSavedViewPreview.vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import {
    buildAppliedUiSnapshot,
    buildEffectiveSavedViewState,
    cloneSavedViewState,
} from '../../resources/js/composables/useTableAi'
import {
    createColumnSchema,
    createFilterSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import tabula from '../../resources/js/vite-plugin.mjs'
import type { AiUiSnapshot } from '../../resources/js/types/components'
import type { TableHttpClient, TableHttpRequest, TableHttpResponse } from '../../resources/js/types/transport'
import type {
    AiCompoundProposalResponse,
    AiFormattingProposalResponse,
    AiQueryProposalResponse,
    AiSavedViewProposalResponse,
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

function createSampleRule(
    overrides: Partial<ConditionalFormattingRule> = {},
): ConditionalFormattingRule {
    return {
        id: 'tb_ai_fmt_01TESTRULE1',
        name: 'Overdue amber',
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

function createCompoundPayload(overrides?: Parameters<typeof createTablePayload>[0]) {
    const {
        capabilities: capsOverride,
        ai: aiOverride,
        conditional_formatting: cfOverride,
        ...restSchema
    } = overrides?.schema ?? {}

    return createTablePayload({
        ...overrides,
        schema: {
            name: 'orders',
            preference_driver: restSchema.preference_driver ?? 'client',
            ...restSchema,
            capabilities: {
                saved_views: true,
                conditional_formatting: true,
                column_resizing: true,
                ai_query: true,
                ai_column_layout: true,
                ai_column_resize: true,
                ai_conditional_formatting: true,
                ai_saved_views: true,
                ai_compound_proposals: true,
                ai_transient_highlights: true,
                ai_multi_turn: true,
                ...(capsOverride ?? {}),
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
                ],
                ...(cfOverride ?? {}),
            },
            ai: {
                query: true,
                column_layout: true,
                conditional_formatting: true,
                saved_views: true,
                multi_turn: true,
                max_turns: 5,
                compound_proposals: true,
                transient_highlights: true,
                ...(aiOverride ?? {}),
            },
        },
        columns: overrides?.columns ?? [
            createColumnSchema({
                key: 'order_number',
                label: 'Order #',
                min_width: '80px',
                max_width: '400px',
                resizable: true,
            }),
            createColumnSchema({
                key: 'status',
                label: 'Status',
                min_width: '60px',
                max_width: '300px',
                resizable: true,
            }),
            createColumnSchema({
                key: 'amount',
                label: 'Amount',
                resizable: false,
            }),
        ],
        filters: overrides?.filters ?? [
            createFilterSchema({
                key: 'status',
                label: 'Status',
                type: 'select',
                options: [
                    { value: 'overdue', label: 'Overdue' },
                    { value: 'paid', label: 'Paid' },
                ],
            }),
        ],
        rows: overrides?.rows ?? [
            createTableRow({ _key: '1', cells: { order_number: 'ORD-1', status: 'overdue', amount: 7500 } }),
            createTableRow({ _key: '2', cells: { order_number: 'ORD-2', status: 'paid', amount: 1200 } }),
        ],
    })
}

function createQuerySection(
    overrides: Partial<AiQueryProposalResponse> = {},
): AiQueryProposalResponse {
    return {
        proposal_id: 'tb_ai_qry_1',
        schema_hash: 'mock-schema-hash',
        patch: { filters: { status: 'overdue' } },
        ui_patch: { column_widths: { order_number: 240 } },
        validated_state: {
            page: 1,
            cursor: null,
            per_page: 15,
            sort: [],
            search: '',
            filters: { status: 'overdue' },
            tab: null,
            filter_presets: [],
            group_by: null,
            view: null,
            mode: 'table',
            now: '2026-01-01T00:00:00.000Z',
            timezone: 'UTC',
        },
        applied_chips: [
            { type: 'filter', key: 'status', label: 'Status', value_label: 'Overdue' },
            { type: 'columns_widths', key: 'columns.widths', label: 'Column widths', value_label: '1 column resized' },
        ],
        explanation: 'Filtered to overdue orders and widened Order #.',
        confidence: 0.93,
        ambiguities: [],
        dropped_fields: [],
        cached: false,
        ...overrides,
    }
}

function createFormattingSection(
    overrides: Partial<AiFormattingProposalResponse> = {},
): AiFormattingProposalResponse {
    return {
        proposal_id: 'tb_ai_fmt_p1',
        schema_hash: 'mock-schema-hash',
        merge_mode: 'merge',
        proposed_rules: [createSampleRule()],
        explanation: 'Amber highlight for overdue rows.',
        confidence: 0.9,
        ambiguities: [],
        dropped_rules: [],
        cached: false,
        transient: true,
        max_transient_rules: 5,
        ...overrides,
    }
}

function createSavedViewSection(
    overrides: Partial<AiSavedViewProposalResponse> = {},
): AiSavedViewProposalResponse {
    const rule = createSampleRule()
    return {
        proposal_id: 'tb_ai_sv_1',
        schema_hash: 'mock-schema-hash',
        operation: 'create',
        target_view_id: null,
        converted_from_update: false,
        blocked_target: null,
        duplicate_source_view_id: null,
        name: 'Overdue Risk',
        group: 'Finance',
        is_shared: false,
        is_default: false,
        is_pinned: false,
        is_locked: false,
        state_patch: { filters: { status: 'overdue' } },
        ui_patch: { formatting_rules: [rule] },
        proposed_state: {
            filters: { status: 'overdue' },
            formatting_rules: [rule],
        },
        applied_chips: [
            { type: 'filter', key: 'status', label: 'Status', value_label: 'Overdue' },
        ],
        column_chips: [],
        formatting_rules: [rule],
        formatting_merge_mode: 'merge',
        formatting_chips: [
            {
                type: 'formatting_rules',
                key: 'formatting_rules',
                label: 'Conditional formatting',
                value_label: '1 rule',
            },
        ],
        formatting_dropped_rules: [],
        permissions: { can_share: false, can_lock: false },
        quota: { used: 0, max: 20, remaining: 20 },
        explanation: 'Create view Overdue Risk with overdue filter and amber highlight.',
        confidence: 0.88,
        ambiguities: [],
        dropped_fields: [],
        warnings: [],
        cached: false,
        ...overrides,
    }
}

function createCompoundEnvelope(
    overrides: Partial<AiCompoundProposalResponse> = {},
): { compound_proposal: AiCompoundProposalResponse } {
    return {
        compound_proposal: {
            proposal_id: 'tb_ai_cmp_1',
            schema_hash: 'mock-schema-hash',
            available_sections: ['query', 'formatting', 'saved_view'],
            skipped_sections: [],
            sections: {
                query: createQuerySection(),
                formatting: createFormattingSection(),
                saved_view: createSavedViewSection(),
            },
            explanation: 'Filtered overdue orders, highlighted in amber, and prepared Overdue Risk view.',
            confidence: 0.88,
            warnings: [],
            dropped_fields: [],
            cached: false,
            ...overrides,
        },
    }
}

describe('FEAT-45 Compound Proposals, Saved-View Formatting Parity, and Column Widths', () => {
    const scopes: EffectScope[] = []
    const tempDirs: string[] = []

    afterEach(() => {
        while (scopes.length > 0) {
            scopes.pop()?.stop()
        }
        while (tempDirs.length > 0) {
            const dir = tempDirs.pop()
            if (dir) {
                fs.rmSync(dir, { recursive: true, force: true })
            }
        }
    })

    function mountScopedTable(
        payload: ReturnType<typeof createTablePayload>,
        httpClient: TableHttpClient,
    ) {
        const transport = createMockTransport()
        let table!: ReturnType<typeof useServerTable>
        const scope = effectScope()
        scope.run(() => {
            table = useServerTable(payload, {
                transport,
                httpClient,
                syncUrl: false,
                formattingEvaluator: {
                    evaluateFormattingForRows: () => new Map(),
                    countRuleMatches: () => 1,
                },
            })
        })
        scopes.push(scope)
        return { table, transport }
    }

    it('gates canCompoundProposals on capability, endpoint, and at least one enabled sub-capability', () => {
        const { client } = createStubHttpClient(() => ({ status: 200, headers: {}, data: {} }))

        const disabledPayload = createCompoundPayload({
            schema: { capabilities: { ai_compound_proposals: false } },
            endpoints: { ai_compound: null },
        })
        expect(mountScopedTable(disabledPayload, client).table.ai.canCompoundProposals.value).toBe(false)

        const missingEndpoint = createCompoundPayload({
            endpoints: { ai_compound: null },
        })
        expect(mountScopedTable(missingEndpoint, client).table.ai.canCompoundProposals.value).toBe(false)

        const noneEnabled = createCompoundPayload({
            schema: {
                capabilities: {
                    ai_query: false,
                    ai_conditional_formatting: false,
                    ai_saved_views: false,
                },
            },
        })
        expect(mountScopedTable(noneEnabled, client).table.ai.canCompoundProposals.value).toBe(false)

        const formattingOnly = createCompoundPayload({
            schema: {
                capabilities: {
                    ai_query: false,
                    ai_conditional_formatting: true,
                    ai_saved_views: false,
                },
            },
        })
        expect(mountScopedTable(formattingOnly, client).table.ai.canCompoundProposals.value).toBe(true)

        const savedViewOnly = createCompoundPayload({
            schema: {
                capabilities: {
                    ai_query: false,
                    ai_conditional_formatting: false,
                    ai_saved_views: true,
                },
            },
        })
        expect(mountScopedTable(savedViewOnly, client).table.ai.canCompoundProposals.value).toBe(true)

        const enabled = createCompoundPayload()
        expect(mountScopedTable(enabled, client).table.ai.canCompoundProposals.value).toBe(true)
    })

    it('submits compound prompt, defaults section toggles to true, applies in order without persisting saved view, and resets toggles', async () => {
        const envelope = createCompoundEnvelope()
        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: envelope,
        }))

        const payload = createCompoundPayload()
        const { table, transport } = mountScopedTable(payload, client)
        const mutateSpy = vi.spyOn(transport, 'mutateSet')

        expect(table.ai.compoundSectionIncluded.value).toEqual({
            query: true,
            formatting: true,
            saved_view: true,
        })

        const result = await table.ai.submitAiCompound(
            'Show overdue orders, highlight amber, save as Overdue Risk',
            { sections: ['query', 'formatting', 'saved_view'], formattingMergeMode: 'replace' },
        )

        expect(result?.proposal_id).toBe('tb_ai_cmp_1')
        expect(calls[0]?.url).toBe('/tabula/test-table/ai/compound')
        expect(calls[0]?.body).toMatchObject({
            prompt: 'Show overdue orders, highlight amber, save as Overdue Risk',
            sections: ['query', 'formatting', 'saved_view'],
            formatting_merge_mode: 'replace',
        })
        expect(table.ai.compoundStatus.value).toBe('proposal')

        await table.ai.applyAiCompoundProposal()
        await flushPromises()

        // 1. Query + column widths applied
        expect(table.queryState.value.filters).toEqual({ status: 'overdue' })
        expect(table.columnSizing.value).toEqual({ order_number: 240 })

        // 2. Transient formatting layered into ephemeral bucket without persisting
        expect(table.ephemeralFormattingRules.value).toHaveLength(1)
        expect(table.ephemeralFormattingRules.value[0]?.transient).toBe(true)
        expect(table.formattingRules.value).toHaveLength(0)

        // 3. Saved view staged only (zero persistence calls)
        expect(table.ai.savedViewStatus.value).toBe('proposal')
        expect(table.ai.savedViewProposal.value?.name).toBe('Overdue Risk')
        expect(mutateSpy).not.toHaveBeenCalled()

        // Toggles reset after apply
        expect(table.ai.compoundSectionIncluded.value).toEqual({
            query: true,
            formatting: true,
            saved_view: true,
        })
        expect(table.ai.compoundProposal.value).toBeNull()
        expect(table.ai.lastAppliedCompound.value).toEqual({
            proposalId: 'tb_ai_cmp_1',
            included: { query: true, formatting: true, saved_view: true },
            transientApplied: true,
            stagedSavedView: true,
        })
    })

    it('supports selective apply, no-op when all sections excluded, and unified undo', async () => {
        const envelope = createCompoundEnvelope()
        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: envelope,
        }))

        const payload = createCompoundPayload()
        const { table } = mountScopedTable(payload, client)

        // All excluded -> no-op, no phantom undo snapshot
        await table.ai.submitAiCompound('Show overdue')
        table.ai.toggleCompoundSection('query')
        table.ai.toggleCompoundSection('formatting')
        table.ai.toggleCompoundSection('saved_view')
        await table.ai.applyAiCompoundProposal()
        expect(table.ai.compoundProposal.value).not.toBeNull()
        expect(table.ai.lastAppliedCompound.value).toBeNull()
        expect(table.queryState.value.filters).toEqual({})

        // Re-enable only formatting + saved_view (skip query)
        table.ai.toggleCompoundSection('formatting')
        table.ai.toggleCompoundSection('saved_view')
        await table.ai.applyAiCompoundProposal()

        expect(table.queryState.value.filters).toEqual({})
        expect(table.ephemeralFormattingRules.value).toHaveLength(1)
        expect(table.ai.savedViewStatus.value).toBe('proposal')

        // Unified undo on formatting-only compound clears ephemeral + staged view without touching conversation
        table.ai.undoLastAiQuery()
        expect(table.ephemeralFormattingRules.value).toHaveLength(0)
        expect(table.ai.savedViewStatus.value).toBe('idle')
        expect(table.ai.lastAppliedCompound.value).toBeNull()
        expect(table.ai.compoundStatus.value).toBe('idle')

        // Full compound apply + unified undo restores query, widths, ephemeral, and staged view
        await table.ai.submitAiCompound('Show overdue')
        await table.ai.applyAiCompoundProposal()
        expect(table.queryState.value.filters).toEqual({ status: 'overdue' })
        expect(table.columnSizing.value).toEqual({ order_number: 240 })
        expect(table.ephemeralFormattingRules.value).toHaveLength(1)
        expect(table.ai.savedViewStatus.value).toBe('proposal')

        table.ai.undoLastAiQuery()
        expect(table.queryState.value.filters).toEqual({})
        expect(table.columnSizing.value).toEqual({})
        expect(table.ephemeralFormattingRules.value).toHaveLength(0)
        expect(table.ai.savedViewStatus.value).toBe('idle')
        expect(table.ai.lastAppliedCompound.value).toBeNull()
    })

    it('clears ephemeral highlights and compound state on resetConversation and discardAiCompoundProposal', async () => {
        const envelope = createCompoundEnvelope()
        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: envelope,
        }))

        const payload = createCompoundPayload()
        const { table } = mountScopedTable(payload, client)

        await table.ai.submitAiCompound('Show overdue')
        await table.ai.applyAiCompoundProposal()
        expect(table.ephemeralFormattingRules.value).toHaveLength(1)

        table.ai.discardAiCompoundProposal()
        expect(table.ephemeralFormattingRules.value).toHaveLength(0)

        await table.ai.submitAiCompound('Show overdue')
        await table.ai.applyAiCompoundProposal()
        expect(table.ephemeralFormattingRules.value).toHaveLength(1)

        table.ai.resetConversation()
        expect(table.ephemeralFormattingRules.value).toHaveLength(0)
        expect(table.ai.compoundProposal.value).toBeNull()
        expect(table.ai.compoundStatus.value).toBe('idle')
        expect(table.ai.lastAppliedCompound.value).toBeNull()
    })

    it('handles null sections gracefully, promotes formatting via Save Rule, and satisfies TableAiCompoundCard a11y', async () => {
        const envelope = createCompoundEnvelope({
            available_sections: ['formatting'],
            skipped_sections: [{ key: 'query', reason: 'empty' }],
            sections: {
                query: null,
                formatting: createFormattingSection(),
                saved_view: null,
            },
        })
        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: envelope,
        }))

        const payload = createCompoundPayload()
        const { table } = mountScopedTable(payload, client)

        await table.ai.submitAiCompound('Highlight overdue')

        const wrapper = mount(TableAiCompoundCard, {
            props: { table },
        })
        await flushPromises()

        // Only formatting section rendered
        expect(wrapper.find('[data-tabula-ai-compound]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-ai-compound-section="query"]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-ai-compound-section="formatting"]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-ai-compound-section="saved_view"]').exists()).toBe(false)

        // Native checkbox keyboard toggle
        const checkbox = wrapper.find<HTMLInputElement>('[data-tabula-ai-compound-checkbox="formatting"]')
        expect(checkbox.element.checked).toBe(true)
        await checkbox.setValue(false)
        expect(table.ai.compoundSectionIncluded.value.formatting).toBe(false)
        expect(
            wrapper.find<HTMLButtonElement>('[data-tabula-ai-compound-apply]').element.disabled,
        ).toBe(true)

        // Re-enable and Save Rule directly from compound card
        await checkbox.setValue(true)
        await wrapper.find('[data-tabula-ai-compound-save-formatting]').trigger('click')
        await flushPromises()
        expect(table.formattingRules.value).toHaveLength(1)
        expect(table.ephemeralFormattingRules.value).toHaveLength(0)

        // Escape discards
        await table.ai.submitAiCompound('Highlight overdue')
        await flushPromises()
        await wrapper.find('[data-tabula-ai-compound]').trigger('keydown', { key: 'Escape' })
        expect(table.ai.compoundProposal.value).toBeNull()

        // Live region exists with aria-live="polite"
        expect(wrapper.find('[aria-live="polite"]').exists()).toBe(true)

        wrapper.unmount()
    })

    it('preserves formatting_rules in cloneSavedViewState(), handles chip exclusion, and renders formatting_chips in TableAiSavedViewPreview', async () => {
        const rule = createSampleRule()
        const cloned = cloneSavedViewState({
            filters: { status: 'overdue' },
            formatting_rules: [
                { ...rule, transient: true } as unknown as ConditionalFormattingRule,
            ],
        })
        expect(cloned.formatting_rules).toHaveLength(1)
        expect(cloned.formatting_rules?.[0]?.name).toBe('Overdue amber')
        expect('transient' in (cloned.formatting_rules?.[0] as unknown as Record<string, unknown>)).toBe(
            false,
        )

        const svProposal = createSavedViewSection()
        const baseState = { filters: {} }
        const withRules = buildEffectiveSavedViewState(svProposal, baseState, new Set())
        expect(withRules.formatting_rules).toHaveLength(1)

        const excludedRules = buildEffectiveSavedViewState(
            svProposal,
            baseState,
            new Set(['formatting_rules:formatting_rules']),
        )
        expect(excludedRules.formatting_rules).toBeUndefined()

        // Mount TableAiSavedViewPreview and verify formatting_chips toggle
        const { client } = createStubHttpClient(() => ({ status: 200, headers: {}, data: {} }))
        const payload = createCompoundPayload()
        const { table } = mountScopedTable(payload, client)
        table.ai.stageCompoundSavedViewSection(svProposal)

        const wrapper = mount(TableAiSavedViewPreview, {
            props: { table, open: true },
        })
        await flushPromises()

        const chip = wrapper.find('[data-tabula-ai-saved-view-chip="formatting_rules:formatting_rules"]')
        expect(chip.exists()).toBe(true)
        await chip.trigger('click')
        expect(table.ai.excludedSavedViewChipKeys.value.has('formatting_rules:formatting_rules')).toBe(true)
        wrapper.unmount()
    })

    it('clamps column_widths in buildAppliedUiSnapshot and restores columnSizing on undoLastAiQuery', () => {
        const payload = createCompoundPayload()
        const currentSnapshot: AiUiSnapshot = {
            columnWidths: { order_number: 150, status: 120 },
        }

        const maliciousWidths = JSON.parse(
            '{"__proto__":200,"order_number":9999,"status":10,"amount":200,"unknown":200}',
        ) as Record<string, number>

        const next = buildAppliedUiSnapshot(
            { column_widths: maliciousWidths },
            currentSnapshot,
            payload.schema,
            new Set(),
        )
        // order_number max_width=400, status min_width=60, amount resizable=false, unknown dropped
        expect(next).toEqual({
            columnWidths: {
                order_number: 400,
                status: 60,
            },
        })

        // Excluded via columns_widths:columns.widths chip
        expect(
            buildAppliedUiSnapshot(
                { column_widths: { order_number: 250 } },
                currentSnapshot,
                payload.schema,
                new Set(['columns_widths:columns.widths']),
            ),
        ).toBeNull()
    })

    it('isolates TableAiCompoundCard in a separate async Vite chunk (0 KB unused footprint)', async () => {
        const { client } = createStubHttpClient(() => ({ status: 200, headers: {}, data: {} }))
        const disabledPayload = createCompoundPayload({
            schema: {
                capabilities: { ai_compound_proposals: false },
                ai: { compound_proposals: false },
            },
            endpoints: { ai_compound: null },
        })
        const wrapper = mount(DataTableContent, {
            props: {
                initial: disabledPayload,
                options: {
                    transport: createMockTransport(),
                    httpClient: client,
                    syncUrl: false,
                },
            },
        })
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-compound]').exists()).toBe(false)
        wrapper.unmount()

        const projectRoot = fs.mkdtempSync(path.join(os.tmpdir(), 'tabula-ai-cmp-vite-'))
        tempDirs.push(projectRoot)
        const currentDir = path.dirname(fileURLToPath(import.meta.url))
        const packageRoot = path.resolve(currentDir, '../..')

        const vendorPkgParent = path.join(projectRoot, 'vendor', 'resurgencebird')
        fs.mkdirSync(vendorPkgParent, { recursive: true })
        fs.symlinkSync(packageRoot, path.join(vendorPkgParent, 'tabulaplus'), 'dir')
        fs.symlinkSync(
            path.join(packageRoot, 'node_modules'),
            path.join(projectRoot, 'node_modules'),
            'dir',
        )
        const entryPath = path.join(projectRoot, 'entry.ts')
        fs.writeFileSync(entryPath, `import { DataTable } from '@tabula'\nexport { DataTable }\n`, 'utf8')

        const result = await build({
            root: projectRoot,
            logLevel: 'silent',
            plugins: [tabula({ hasTanStackQuery: false }), vue()],
            build: {
                write: false,
                minify: true,
                rollupOptions: { input: entryPath },
            },
        })
        const rawOutputs = Array.isArray(result) ? result : [result]
        const chunks = rawOutputs
            .flatMap((item) => ('output' in item ? item.output : []))
            .filter(
                (chunk): chunk is Extract<typeof chunk, { type: 'chunk' }> =>
                    chunk.type === 'chunk',
            )

        const entryChunk = chunks.find((c) => c.isEntry)
        expect(entryChunk).toBeDefined()
        const entryModules = entryChunk?.moduleIds ?? []
        const asyncModules = chunks.filter((c) => !c.isEntry).flatMap((c) => c.moduleIds)

        expect(entryModules.some((id) => id.endsWith('/TableAiCompoundCard.vue'))).toBe(false)
        expect(asyncModules.some((id) => id.endsWith('/TableAiCompoundCard.vue'))).toBe(true)
    }, 30_000)

    it('routes TableAiAssistantBar query submit to ai_compound when enabled and ai_query when disabled', async () => {
        const envelope = createCompoundEnvelope()
        const { client, calls } = createStubHttpClient((req) => ({
            status: 200,
            headers: {},
            data: req.url.endsWith('/ai/compound') ? envelope : createQuerySection(),
        }))

        const enabledPayload = createCompoundPayload()
        const { table: cmpTable } = mountScopedTable(enabledPayload, client)
        const cmpBar = mount(TableAiAssistantBar, {
            props: { table: cmpTable, open: true },
        })
        await cmpBar.find('[data-tabula-ai-prompt-input]').setValue('Show overdue and highlight')
        await cmpBar.find('form').trigger('submit')
        await flushPromises()
        expect(calls[0]?.url).toBe('/tabula/test-table/ai/compound')
        expect(cmpTable.ai.compoundProposal.value?.proposal_id).toBe('tb_ai_cmp_1')
        cmpBar.unmount()

        const disabledPayload = createCompoundPayload({
            schema: {
                capabilities: { ai_compound_proposals: false },
                ai: { compound_proposals: false },
            },
            endpoints: { ai_compound: null },
        })
        const { table: qryTable } = mountScopedTable(disabledPayload, client)
        const qryBar = mount(TableAiAssistantBar, {
            props: { table: qryTable, open: true },
        })
        await qryBar.find('[data-tabula-ai-prompt-input]').setValue('Show overdue')
        await qryBar.find('form').trigger('submit')
        await flushPromises()
        expect(calls[1]?.url).toBe('/tabula/test-table/ai/query')
        expect(qryTable.ai.proposal.value?.proposal_id).toBe('tb_ai_qry_1')
        qryBar.unmount()
    })

    it('clears stale single-query exclusions in submitAiCompound, unchecks formatting on Save Rule, and supports deselecting all formatting_rule chips', async () => {
        const envelope = createCompoundEnvelope({
            sections: {
                query: createQuerySection(),
                formatting: createFormattingSection({ merge_mode: 'merge' }),
                saved_view: null,
            },
        })
        const { client } = createStubHttpClient((req) => ({
            status: 200,
            headers: {},
            data: req.url.endsWith('/ai/query') ? createQuerySection() : envelope,
        }))

        const payload = createCompoundPayload({
            schema: {
                conditional_formatting: { max_rules: 2 },
            },
            dynamic: {
                preferences: {
                    formatting_rules: [createSampleRule({ id: 'existing_1', name: 'Existing' })],
                },
            },
        })
        const { table } = mountScopedTable(payload, client)

        // Seed single-query proposal state & exclusions
        await table.ai.submitAiQuery('Show overdue')
        table.ai.toggleProposalChip('filter:status')
        expect(table.ai.excludedChipKeys.value.has('filter:status')).toBe(true)

        // submitAiCompound clears stale single-query exclusions
        await table.ai.submitAiCompound('Show overdue and highlight')
        expect(table.ai.excludedChipKeys.value.size).toBe(0)
        expect(table.ai.excludedPinRowKeys.value.size).toBe(0)
        expect(table.ai.excludedCompareRowKeys.value.size).toBe(0)
        expect(table.ai.compareDifferencesOnly.value).toBe(false)

        // saveCompoundFormattingSection sets compoundSectionIncluded.formatting = false
        expect(await table.ai.saveCompoundFormattingSection()).toBe(true)
        expect(table.ai.compoundSectionIncluded.value.formatting).toBe(false)

        // Deselecting all formatting_rule:<id> chips yields formatting_rules: []
        const rule1 = createSampleRule({ id: 'r1' })
        const svProposal = createSavedViewSection({
            proposed_state: {
                filters: { status: 'overdue' },
                formatting_rules: [rule1],
            },
            formatting_chips: [
                {
                    type: 'formatting_rule',
                    key: 'r1',
                    label: 'Rule',
                    value_label: 'Overdue amber',
                },
            ],
        })
        const effective = buildEffectiveSavedViewState(
            svProposal,
            { filters: {}, formatting_rules: [createSampleRule({ id: 'base_rule' })] },
            new Set(['formatting_rule:r1']),
        )
        expect(effective.formatting_rules).toEqual([])
    })

    it('enforces compound card a11y, i18n, focus restore, and AI bar close discard', async () => {
        const envelope = createCompoundEnvelope({
            skipped_sections: [{ key: 'saved_view', reason: 'capacity_exceeded' }],
            sections: {
                query: createQuerySection({
                    applied_chips: [
                        { type: 'filter', key: 'status', label: 'Status', value_label: 'Overdue' },
                    ],
                }),
                formatting: createFormattingSection({ merge_mode: 'merge' }),
                saved_view: null,
            },
        })
        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: envelope,
        }))

        const payload = createCompoundPayload({
            schema: { conditional_formatting: { max_rules: 2 } },
            dynamic: {
                preferences: {
                    formatting_rules: [createSampleRule({ id: 'existing_rule', name: 'Existing' })],
                },
            },
        })
        const { table } = mountScopedTable(payload, client)

        await table.ai.submitAiCompound('Show overdue and highlight')
        const wrapper = mount(TableAiCompoundCard, {
            props: { table },
            attachTo: document.body,
        })
        await flushPromises()

        // Distinct region vs group labels, bdi explanation, singular change, formatted skipped section, sr-only match context
        const region = wrapper.find('[data-tabula-ai-compound]')
        const group = wrapper.find('[role="group"]')
        expect(region.attributes('aria-label')).toBe('Prepared compound table changes.')
        expect(group.attributes('aria-label')).toBe('Apply selected')
        expect(wrapper.find('[data-tabula-ai-compound-explanation] bdi').attributes('dir')).toBe('auto')
        expect(wrapper.text()).toContain('1 change')
        expect(wrapper.text()).toContain('Skipped Saved view (capacity exceeded).')
        expect(wrapper.find('[data-tabula-ai-compound-section="formatting"] .sr-only').text()).toContain(
            'Matches 1 of 2 rows',
        )
        expect(wrapper.find('[data-tabula-ai-compound-discard]').text()).toBe('Discard')

        // Edit in Rule Builder merges respecting merge_mode & max_rules
        await wrapper.find('[data-tabula-ai-compound-edit-formatting]').trigger('click')
        expect(table.draftFormattingRules.value?.map((r) => r.id)).toEqual([
            'existing_rule',
            'tb_ai_fmt_01TESTRULE1',
        ])

        // Error state omits error text from polite live region while role="alert" is shown
        let resolveDelayed: ((val: TableHttpResponse) => void) | null = null
        const { client: delayedClient } = createStubHttpClient(
            () =>
                new Promise<TableHttpResponse>((resolve) => {
                    resolveDelayed = resolve
                }),
        )
        const { table: delayedTable } = mountScopedTable(payload, delayedClient)
        const delayedWrapper = mount(TableAiCompoundCard, {
            props: { table: delayedTable },
            attachTo: document.body,
        })
        const loadingPromise = delayedTable.ai.submitAiCompound('Show loading')
        await nextTick()
        const loadingEl = delayedWrapper.find('[data-tabula-ai-compound-loading]')
        expect(loadingEl.exists()).toBe(true)
        expect(loadingEl.attributes('aria-label')).toBe('Translating request...')
        expect(loadingEl.html()).toContain('motion-reduce:animate-none')
        resolveDelayed!({ status: 200, headers: {}, data: envelope })
        await loadingPromise
        await flushPromises()
        delayedWrapper.unmount()

        // Focus restores to prompt input on Escape / Discard
        const promptInput = document.createElement('input')
        promptInput.setAttribute('data-tabula-ai-prompt-input', '')
        wrapper.find('[data-tabula-ai-compound]').element.parentElement?.appendChild(promptInput)
        promptInput.focus()
        const discardBtn = wrapper.find<HTMLButtonElement>('[data-tabula-ai-compound-discard]')
        discardBtn.element.focus()
        await discardBtn.trigger('click')
        await flushPromises()
        expect(table.ai.compoundProposal.value).toBeNull()
        expect(document.activeElement).toBe(promptInput)
        promptInput.remove()
        wrapper.unmount()

        // Error state omits error text from polite live region while role="alert" is visible
        const { client: errClient } = createStubHttpClient(() => {
            throw new Error('Compound request failed')
        })
        const { table: errTable } = mountScopedTable(payload, errClient)
        await errTable.ai.submitAiCompound('Trigger error')
        const errWrapper = mount(TableAiCompoundCard, {
            props: { table: errTable },
        })
        await flushPromises()
        expect(errWrapper.find('[role="alert"][data-tabula-ai-compound-error]').exists()).toBe(true)
        expect(errWrapper.find('[aria-live="polite"]').text()).toBe('')
        errWrapper.unmount()

        // TableAiSavedViewPreview renders invalid_subset_warning when formatting_dropped_rules is non-empty
        const svWithDropped = createSavedViewSection({
            formatting_dropped_rules: [
                { index: 0, name: 'Bad rule', reason: 'disallowed_field' },
            ],
        })
        table.ai.stageCompoundSavedViewSection(svWithDropped)
        const svModal = mount(TableAiSavedViewPreview, {
            props: { table, open: true },
        })
        await flushPromises()
        expect(svModal.find('[data-tabula-ai-saved-view-warnings]').text()).toContain(
            'Some proposed formatting rules could not be applied to this view.',
        )
        svModal.unmount()

        // Bar onClose discards open compoundProposal
        const bar = mount(TableAiAssistantBar, {
            props: { table, open: true },
            attachTo: document.body,
        })
        await bar.find('[data-tabula-ai-prompt-input]').setValue('Show overdue')
        await bar.find('form').trigger('submit')
        await flushPromises()
        expect(table.ai.compoundProposal.value).not.toBeNull()

        await bar.find('[data-tabula-ai-close]').trigger('click')
        expect(table.ai.compoundProposal.value).toBeNull()
        bar.unmount()
    })

    it('includes ui_state in submitAiCompound when sections includes saved_view without ai_column_layout', async () => {
        const envelope = createCompoundEnvelope({
            available_sections: ['saved_view'],
            sections: {
                query: null,
                formatting: null,
                saved_view: createSavedViewSection(),
            },
        })
        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: envelope,
        }))

        const payload = createCompoundPayload({
            schema: {
                capabilities: {
                    ai_column_visibility: false,
                    ai_column_layout: false,
                    ai_column_resize: false,
                },
                ai: {
                    column_visibility: false,
                    column_layout: false,
                },
            },
        })
        const { table } = mountScopedTable(payload, client)

        await table.ai.submitAiCompound('Save current view', {
            sections: ['saved_view'],
        })

        expect(calls[0]?.body).toMatchObject({
            sections: ['saved_view'],
            ui_state: {
                columns: {
                    visible: ['order_number', 'status', 'amount'],
                    order: ['order_number', 'status', 'amount'],
                    pinned: { left: [], right: [] },
                },
            },
        })
    })

    it('merges ui_state.columns in submitAiCompound when baseBody.ui_state already contains partial query ui_state', async () => {
        const envelope = createCompoundEnvelope({
            available_sections: ['saved_view'],
            sections: {
                query: null,
                formatting: null,
                saved_view: createSavedViewSection(),
            },
        })
        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: envelope,
        }))

        const payload = createCompoundPayload({
            schema: {
                capabilities: {
                    column_ordering: true,
                    ai_column_visibility: false,
                    ai_column_layout: true,
                    ai_column_resize: false,
                },
                ai: {
                    column_visibility: false,
                    column_layout: true,
                },
            },
        })
        const { table } = mountScopedTable(payload, client)

        await table.ai.submitAiCompound('Save current view', {
            sections: ['saved_view'],
        })

        const sentBody = calls[0]?.body as { ui_state?: Record<string, unknown> } | undefined
        expect(sentBody?.ui_state).toMatchObject({
            column_order: ['order_number', 'status', 'amount'],
            columns: {
                visible: ['order_number', 'status', 'amount'],
                order: ['order_number', 'status', 'amount'],
                pinned: { left: [], right: [] },
            },
        })
        expect(sentBody?.ui_state?.column_visibility).toBeUndefined()
    })
})

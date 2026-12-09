import fs from 'node:fs'
import os from 'node:os'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { flushPromises, mount } from '@vue/test-utils'
import vue from '@vitejs/plugin-vue'
import { build } from 'vite'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, type EffectScope } from 'vue'
import DataTable from '../../resources/js/components/DataTable.vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import { resolveIcon } from '../../resources/js/icons'
import {
    TableHttpError,
    createColumnSchema,
    createFilterSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import type { TableHttpClient, TableHttpRequest, TableHttpResponse } from '../../resources/js/types/transport'
import type { AiCompareRowsPreviewRow, AiQueryProposalResponse, TableRow } from '../../resources/js/types/wire'
import tabula from '../../resources/js/vite-plugin.mjs'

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

function createCompareAiPayload(overrides?: Parameters<typeof createTablePayload>[0]) {
    const {
        capabilities: capOverrides,
        ai: aiOverrides,
        ...restSchema
    } = overrides?.schema ?? {}

    return createTablePayload({
        ...overrides,
        schema: {
            name: 'orders_compare',
            command_palette: true,
            ...restSchema,
            capabilities: {
                keyboard_navigation: true,
                ai_query: true,
                ai_compare_rows: true,
                ...(capOverrides ?? {}),
            },
            ai:
                aiOverrides === null
                    ? null
                    : {
                          query: true,
                          summarize: false,
                          import_assist: false,
                          compare_rows: true,
                          compare_rows_min: 2,
                          compare_rows_max: 4,
                          max_prompt_length: 200,
                          merge_mode: 'merge',
                          example_prompts: ['Compare the 3 largest pending orders'],
                          allow_row_sample: false,
                          ...(aiOverrides ?? {}),
                      },
        },
        columns: overrides?.columns ?? [
            createColumnSchema({ key: 'order_number', label: 'Order #', sortable: true, searchable: true }),
            createColumnSchema({ key: 'customer', label: 'Customer', sortable: true }),
            createColumnSchema({ key: 'status', label: 'Status', sortable: true }),
            createColumnSchema({ key: 'total', label: 'Total', sortable: true }),
            createColumnSchema({
                key: 'tax_id',
                label: 'Tax ID',
                component: { name: 'tabula:masked-text', props: {}, interactions: [] },
            }),
        ],
        filters: overrides?.filters ?? [
            createFilterSchema({
                key: 'status',
                label: 'Status',
                type: 'select',
                options: [
                    { value: 'pending', label: 'Pending' },
                    { value: 'paid', label: 'Paid' },
                ],
            }),
        ],
        rows: overrides?.rows ?? [
            createTableRow({
                _key: 'tb1_row_base',
                cells: {
                    order_number: 'ORD-0001',
                    customer: 'Base Co',
                    status: 'paid',
                    total: 1000,
                    tax_id: '•••-••-0001',
                },
            }),
        ],
    })
}

function buildPreviewRows(): AiCompareRowsPreviewRow[] {
    const rowA = createTableRow({
        _key: 'tb1_alpha',
        cells: {
            order_number: 'ORD-2026-0194',
            customer: 'Acme Corp',
            status: 'pending',
            total: 48920,
            tax_id: '•••-••-4821',
        },
    })
    const rowB = createTableRow({
        _key: 'tb1_beta',
        cells: {
            order_number: 'ORD-2026-0188',
            customer: 'Acme Corp',
            status: 'escalated',
            total: 39100,
            tax_id: '•••-••-9910',
        },
    })
    const rowC = createTableRow({
        _key: 'tb1_gamma',
        cells: {
            order_number: 'ORD-2026-0175',
            customer: 'Globex',
            status: 'pending',
            total: 24500,
            tax_id: '•••-••-1204',
        },
    })

    return [
        {
            key: 'tb1_alpha',
            primary_label: 'ORD-2026-0194',
            summary_cells: [
                { key: 'customer', label: 'Customer', value: 'Acme Corp' },
                { key: 'total', label: 'Total', value: '48920' },
            ],
            row: rowA,
            matched_term: 'ORD-2026-0194',
        },
        {
            key: 'tb1_beta',
            primary_label: 'ORD-2026-0188',
            summary_cells: [
                { key: 'customer', label: 'Customer', value: 'Acme Corp' },
                { key: 'total', label: 'Total', value: '39100' },
            ],
            row: rowB,
            matched_term: 'ORD-2026-0188',
        },
        {
            key: 'tb1_gamma',
            primary_label: 'ORD-2026-0175',
            summary_cells: [
                { key: 'customer', label: 'Customer', value: 'Globex' },
                { key: 'total', label: 'Total', value: '24500' },
            ],
            row: rowC,
        },
    ]
}

describe('FEAT-21: AI Compare Rows Frontend', () => {
    const tempDirs: string[] = []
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
        while (tempDirs.length > 0) {
            const dir = tempDirs.pop()
            if (dir) {
                fs.rmSync(dir, { recursive: true, force: true })
            }
        }
    })

    it('emits TableAiComparePreview.vue and TableCompareRowsModal.vue in separate lazy Vite chunks (0 KB unused impact)', async () => {
        const projectRoot = fs.mkdtempSync(path.join(os.tmpdir(), 'tabula-ai-compare-vite-'))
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
        fs.writeFileSync(
            entryPath,
            `import { DataTable } from '@tabula'\nexport { DataTable }\n`,
            'utf8',
        )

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

        const entryChunk = chunks.find((chunk) => chunk.isEntry)
        expect(entryChunk).toBeDefined()
        const asyncChunks = chunks.filter((chunk) => !chunk.isEntry)

        expect(
            entryChunk?.moduleIds.some((id) => id.endsWith('/TableAiComparePreview.vue')),
        ).toBe(false)
        expect(
            entryChunk?.moduleIds.some((id) => id.endsWith('/TableCompareRowsModal.vue')),
        ).toBe(false)

        const previewChunk = asyncChunks.find((chunk) =>
            chunk.moduleIds.some((id) => id.endsWith('/TableAiComparePreview.vue')),
        )
        const modalChunk = asyncChunks.find((chunk) =>
            chunk.moduleIds.some((id) => id.endsWith('/TableCompareRowsModal.vue')),
        )

        expect(previewChunk).toBeDefined()
        expect(modalChunk).toBeDefined()
        expect(previewChunk?.fileName).not.toBe(modalChunk?.fileName)
    }, 30_000)

    it('keeps AI compare strictly opt-in and supports compare-only tables (ai_query: false, ai_compare_rows: true)', async () => {
        const ScaleIcon = resolveIcon('scale') as { name?: string }
        expect(ScaleIcon.name).toBe('TabulaIconScale')

        const transport = createMockTransport()
        const queryOnlyPayload = createCompareAiPayload({
            schema: {
                capabilities: { ai_query: true, ai_compare_rows: false },
                ai: {
                    query: true,
                    summarize: false,
                    import_assist: false,
                    compare_rows: false,
                    max_prompt_length: 200,
                    merge_mode: 'merge',
                    example_prompts: [],
                    allow_row_sample: false,
                },
            },
        })

        const { table: queryOnlyTable } = createScopedTable(queryOnlyPayload, {
            transport,
            syncUrl: false,
        })
        expect(queryOnlyTable.ai.canQuery.value).toBe(true)
        expect(queryOnlyTable.ai.canCompareRows.value).toBe(false)
        expect(queryOnlyTable.ai.canOpenAssistant.value).toBe(true)

        const disabledWrapper = mount(DataTable, {
            props: {
                initial: queryOnlyPayload,
                transport,
                options: { syncUrl: false },
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await disabledWrapper.find('[data-tabula-command-palette-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(disabledWrapper.find('[data-tabula-command-item="ai:query"]').exists()).toBe(true)
        expect(disabledWrapper.find('[data-tabula-command-item="ai:compare-rows"]').exists()).toBe(false)
        expect(disabledWrapper.find('[data-tabula-ai-compare-preview]').exists()).toBe(false)
        disabledWrapper.unmount()

        // Compare-only mode (ai_query: false, ai_compare_rows: true)
        const compareOnlyProposal: AiQueryProposalResponse = {
            proposal_id: 'p_cmp_only',
            schema_hash: 'mock-schema-hash',
            patch: {},
            validated_state: queryOnlyPayload.state,
            applied_chips: [],
            compare_rows: {
                status: 'ready',
                rule: {
                    filter_state: {},
                    search: null,
                    search_terms: ['ORD-2026-0194', 'ORD-2026-0188'],
                    sort: [],
                    tab: null,
                    filter_presets: [],
                    date_start: null,
                    date_end: null,
                    date_period: null,
                    limit: 2,
                    requested_limit: 2,
                    min_rows: 2,
                    max_rows: 4,
                    clamped: false,
                    highlight_differences_only: false,
                    focus_columns: [],
                    rule_chips: [],
                },
                rows: buildPreviewRows().slice(0, 2),
                matched_count: 2,
                has_more_matches: false,
                compare_columns: null,
                resolution_notes: [],
            },
            explanation: 'Comparing the 2 named orders.',
            confidence: 0.95,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }
        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: compareOnlyProposal,
        }))

        const compareOnlyPayload = createCompareAiPayload({
            schema: {
                capabilities: { ai_query: false, ai_compare_rows: true },
                ai: {
                    query: false,
                    summarize: false,
                    import_assist: false,
                    compare_rows: true,
                    compare_rows_min: 2,
                    compare_rows_max: 4,
                    max_prompt_length: 200,
                    merge_mode: 'replace',
                    example_prompts: ['Compare ORD-2026-0194 and ORD-2026-0188'],
                    allow_row_sample: false,
                },
            },
        })

        const compareOnlyWrapper = mount(DataTable, {
            props: {
                initial: compareOnlyPayload,
                transport,
                options: { syncUrl: false, httpClient: client },
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        // Command palette shows ai:compare-rows (not ai:query) and fallback works
        await compareOnlyWrapper.find('[data-tabula-command-palette-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(compareOnlyWrapper.find('[data-tabula-command-item="ai:query"]').exists()).toBe(false)
        expect(compareOnlyWrapper.find('[data-tabula-command-item="ai:compare-rows"]').exists()).toBe(true)

        await compareOnlyWrapper.find('[data-tabula-command-palette-input]').setValue('compare two orders')
        await flushPromises()
        expect(compareOnlyWrapper.find('[data-tabula-command-item="ai:ask-fallback"]').exists()).toBe(true)
        await compareOnlyWrapper.find('[data-tabula-command-palette-close]').trigger('click')
        await flushPromises()

        // Toolbar trigger opens assistant bar and submits query
        const trigger = compareOnlyWrapper.find('[data-tabula-ai-query-trigger]')
        expect(trigger.exists()).toBe(true)
        await trigger.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(compareOnlyWrapper.find('[data-tabula-ai-assistant-bar]').exists()).toBe(true)
        await compareOnlyWrapper.find('[data-tabula-ai-example-prompt]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(calls).toHaveLength(1)
        expect(compareOnlyWrapper.find('[data-tabula-ai-compare-preview]').exists()).toBe(true)
        // Rows length === min_rows (2) -> no per-row checkboxes
        expect(compareOnlyWrapper.findAll('[data-tabula-ai-compare-row] input[type="checkbox"]')).toHaveLength(0)

        compareOnlyWrapper.unmount()
    })

    it('never calls applyQueryState or snapshots previousStateSnapshot on compare-only or all-chips-excluded proposals even in replace mode', async () => {
        const transport = createMockTransport()
        const rows = buildPreviewRows()

        let currentProposal: AiQueryProposalResponse = {
            proposal_id: 'p_replace_cmp_only',
            schema_hash: 'mock-schema-hash',
            patch: {},
            validated_state: createCompareAiPayload().state,
            applied_chips: [],
            compare_rows: {
                status: 'ready',
                rule: {
                    filter_state: {},
                    search: null,
                    search_terms: [],
                    sort: [{ column: 'total', direction: 'desc' }],
                    tab: null,
                    filter_presets: [],
                    date_start: null,
                    date_end: null,
                    date_period: null,
                    limit: 2,
                    requested_limit: 2,
                    min_rows: 2,
                    max_rows: 4,
                    clamped: false,
                    highlight_differences_only: true,
                    focus_columns: [],
                    rule_chips: [],
                },
                rows: rows.slice(0, 2),
                matched_count: 2,
                has_more_matches: false,
                compare_columns: null,
                resolution_notes: [],
            },
            explanation: 'Compare top 2 rows.',
            confidence: 0.9,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }

        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: currentProposal,
        }))

        const payload = createCompareAiPayload({
            schema: {
                ai: {
                    query: true,
                    summarize: false,
                    import_assist: false,
                    compare_rows: true,
                    compare_rows_min: 2,
                    compare_rows_max: 6,
                    max_prompt_length: 200,
                    merge_mode: 'replace',
                    example_prompts: [],
                    allow_row_sample: false,
                },
            },
            state: {
                search: 'existing-search',
                filters: { status: 'paid' },
            },
        })

        const { table } = createScopedTable(payload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        const beforeState = JSON.parse(JSON.stringify(table.queryState.value))
        await table.ai.submitAiQuery('compare top 2', { mergeMode: 'replace' })
        expect(table.ai.compareDifferencesOnly.value).toBe(true)

        table.ai.applyAiProposal()
        await flushPromises()

        expect(table.queryState.value).toEqual(beforeState)
        expect(transport.getCalls).toHaveLength(0)
        expect(table.ai.previousStateSnapshot.value).toBeNull()
        expect(table.compareModalRows.value).toHaveLength(2)
        expect(table.compareModalOptions.value?.highlightDifferencesOnly).toBe(true)

        // Close modal clears both rows and options
        table.closeCompareModal()
        expect(table.compareModalRows.value).toBeNull()
        expect(table.compareModalOptions.value).toBeNull()

        // openCompareModal clamps maxRows to 2..6 (default 4)
        const sevenRows: TableRow[] = Array.from({ length: 7 }, (_, i) =>
            createTableRow({ _key: `tb1_k${i}`, cells: { order_number: `ORD-${i}` } }),
        )
        table.openCompareModal(sevenRows, { maxRows: 10 })
        expect(table.compareModalRows.value).toHaveLength(6)
        table.openCompareModal(sevenRows)
        expect(table.compareModalRows.value).toHaveLength(4)
        table.closeCompareModal()

        // Proposal with patch + chip, where all query chips are excluded, also never calls applyQueryState in replace mode
        currentProposal = {
            ...currentProposal,
            proposal_id: 'p_excluded_chips',
            patch: { filters: { status: 'pending' } },
            applied_chips: [
                { type: 'filter', key: 'status', label: 'Status', value_label: 'Pending' },
            ],
        }
        await table.ai.submitAiQuery('filter pending and compare', { mergeMode: 'replace' })
        table.ai.toggleProposalChip('filter:status')
        table.ai.applyAiProposal()
        await flushPromises()

        expect(table.queryState.value).toEqual(beforeState)
        expect(transport.getCalls).toHaveLength(0)
        expect(table.ai.previousStateSnapshot.value).toBeNull()
        expect(table.compareModalRows.value).toHaveLength(2)

        // discardAiProposal clears excludedCompareRowKeys & compareDifferencesOnly
        await table.ai.submitAiQuery('another prompt')
        table.ai.toggleProposalCompareRow('tb1_alpha')
        table.ai.setCompareDifferencesOnly(false)
        table.ai.discardAiProposal()
        expect(table.ai.excludedCompareRowKeys.value.size).toBe(0)
        expect(table.ai.compareDifferencesOnly.value).toBe(false)
    })

    it('previews matched rows, supports row toggling, opens pre-loaded TableCompareRowsModal with differencesOnly + focusColumns + Show all fields + Re-open', async () => {
        const transport = createMockTransport()
        const rows = buildPreviewRows()
        const proposal: AiQueryProposalResponse = {
            proposal_id: 'p_preview_full',
            schema_hash: 'mock-schema-hash',
            patch: {},
            validated_state: createCompareAiPayload().state,
            applied_chips: [],
            compare_rows: {
                status: 'ready',
                rule: {
                    filter_state: { status: 'pending' },
                    search: null,
                    search_terms: [],
                    sort: [{ column: 'total', direction: 'desc' }],
                    tab: null,
                    filter_presets: [],
                    date_start: null,
                    date_end: null,
                    date_period: null,
                    limit: 3,
                    requested_limit: 5,
                    min_rows: 2,
                    max_rows: 4,
                    clamped: true,
                    highlight_differences_only: true,
                    focus_columns: ['customer', 'total'],
                    rule_chips: [
                        { type: 'filter', key: 'status', label: 'Status', value_label: 'Pending' },
                        { type: 'sort', key: 'total', label: 'Total', value_label: 'Descending' },
                    ],
                },
                rows,
                matched_count: 3,
                has_more_matches: true,
                compare_columns: ['order_number', 'customer', 'status', 'total', 'tax_id'],
                resolution_notes: ["No authorized row matched 'ORD-2026-9999'."],
            },
            explanation: 'Found top 3 orders to compare.',
            confidence: 0.96,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }

        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: proposal,
        }))

        const payload = createCompareAiPayload()
        const wrapper = mount(DataTable, {
            props: {
                initial: payload,
                transport,
                options: { syncUrl: false, httpClient: client },
                ui: { aiComparePreview: 'custom-ai-compare-preview' },
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('Compare top 3 orders')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await vi.dynamicImportSettled()
        await flushPromises()

        const preview = wrapper.find('[data-tabula-ai-compare-preview]')
        expect(preview.exists()).toBe(true)
        expect(preview.classes()).toContain('custom-ai-compare-preview')
        expect(preview.find('[data-tabula-ai-compare-header]').text()).toContain('Compare 3 rows')
        expect(preview.find('[data-tabula-ai-compare-focus-pill]').text()).toBe('Focus: Customer, Total')
        expect(preview.find('[data-tabula-ai-compare-cap-notice]').text()).toContain(
            'Showing top 3 matches (maximum: 4)',
        )
        expect(preview.find('[data-tabula-ai-compare-rule-chips]').text()).toContain('Status:')
        expect(preview.find('[data-tabula-ai-compare-notes]').text()).toContain('ORD-2026-9999')

        // Modal MUST NOT open prior to explicit click
        expect(wrapper.find('[data-tabula-compare-modal]').exists()).toBe(false)

        // Pre-toggled differencesOnly checkbox
        const diffToggle = preview.find<HTMLInputElement>('[data-tabula-ai-compare-diff-toggle]')
        expect(diffToggle.element.checked).toBe(true)

        // 3 rows > min_rows (2) -> checkboxes rendered
        const rowCheckboxes = preview.findAll<HTMLInputElement>(
            '[data-tabula-ai-compare-list] input[type="checkbox"]',
        )
        expect(rowCheckboxes).toHaveLength(3)
        expect(wrapper.find('[data-tabula-ai-apply]').text()).toContain('Compare 3 rows')

        // Uncheck 3rd row (tb1_gamma) -> 2 remain ('Acme Corp' matches on customer in tb1_alpha & tb1_beta!)
        await wrapper
            .find('[data-tabula-ai-compare-row="tb1_gamma"] input[type="checkbox"]')
            .setValue(false)
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-apply]').text()).toContain('Compare 2 rows')
        expect(wrapper.find('[data-tabula-ai-apply]').attributes('disabled')).toBeUndefined()

        // Uncheck 2nd row -> 1 remains (< min_rows) -> inline helper + disabled CTA
        await wrapper
            .find('[data-tabula-ai-compare-row="tb1_beta"] input[type="checkbox"]')
            .setValue(false)
        await flushPromises()
        expect(preview.find('[data-tabula-ai-compare-min-helper]').text()).toBe(
            'Select at least 2 rows to compare.',
        )
        expect(wrapper.find('[data-tabula-ai-apply]').attributes('disabled')).toBeDefined()

        // Re-check 2nd row
        await wrapper
            .find('[data-tabula-ai-compare-row="tb1_beta"] input[type="checkbox"]')
            .setValue(true)
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-apply]').attributes('disabled')).toBeUndefined()

        // Click Compare 2 rows -> opens TableCompareRowsModal
        await wrapper.find('[data-tabula-ai-apply]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const modal = wrapper.find('[data-tabula-compare-modal]')
        expect(modal.exists()).toBe(true)
        const modalDiffToggle = modal.find<HTMLInputElement>('[data-tabula-compare-diff-toggle]')
        expect(modalDiffToggle.element.checked).toBe(true)

        // Focused columns: ['customer', 'total']; customer is identical ('Acme Corp') on alpha & beta, so only 'total' differs!
        expect(modal.find('[data-tabula-compare-focus-bar]').exists()).toBe(true)
        expect(modal.find('[data-tabula-compare-col="total"]').exists()).toBe(true)
        expect(modal.find('[data-tabula-compare-col="customer"]').exists()).toBe(false)
        expect(modal.find('[data-tabula-compare-col="order_number"]').exists()).toBe(false)

        // Click Show all fields -> expands to all differing visible columns while keeping differencesOnly=true
        await modal.find('[data-tabula-compare-show-all-cols]').trigger('click')
        await flushPromises()
        expect(modalDiffToggle.element.checked).toBe(true)
        expect(modal.find('[data-tabula-compare-col="order_number"]').exists()).toBe(true)
        expect(modal.find('[data-tabula-compare-col="status"]').exists()).toBe(true)
        // MaskedTextCell preserves redaction
        expect(modal.find('[data-tabula-compare-col="tax_id"]').text()).toContain('•••-••-4821')
        expect(modal.find('[data-tabula-compare-col="tax_id"]').text()).toContain('•••-••-9910')

        // Toggle differencesOnly off -> shows 'customer' as well
        await modalDiffToggle.setValue(false)
        await flushPromises()
        expect(modal.find('[data-tabula-compare-col="customer"]').exists()).toBe(true)

        // Close modal -> compare-only banner shows Re-open comparison (and hides Undo since query didn't change)
        await modal.find('[data-tabula-compare-close]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-compare-modal]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-ai-undo]').exists()).toBe(false)

        const reopenBtn = wrapper.find('[data-tabula-ai-reopen-compare]')
        expect(reopenBtn.exists()).toBe(true)
        await reopenBtn.trigger('click')
        await flushPromises()

        // Re-opened modal retains pre-loaded rows and original options
        const reopenedModal = wrapper.find('[data-tabula-compare-modal]')
        expect(reopenedModal.exists()).toBe(true)
        expect(
            reopenedModal.find<HTMLInputElement>('[data-tabula-compare-diff-toggle]').element
                .checked,
        ).toBe(true)
        expect(reopenedModal.find('[data-tabula-compare-col="total"]').exists()).toBe(true)

        wrapper.unmount()
    })

    it('supports compound query + compare proposals with 1-click Undo and built-in tabula:compare-rows modal/frontend actions', async () => {
        const transport = createMockTransport()
        const rows = buildPreviewRows().slice(0, 2)
        const compoundProposal: AiQueryProposalResponse = {
            proposal_id: 'p_compound',
            schema_hash: 'mock-schema-hash',
            patch: { filters: { status: 'pending' } },
            validated_state: { ...createCompareAiPayload().state, filters: { status: 'pending' } },
            applied_chips: [
                { type: 'filter', key: 'status', label: 'Status', value_label: 'Pending' },
            ],
            compare_rows: {
                status: 'ready',
                rule: {
                    filter_state: { status: 'pending' },
                    search: null,
                    search_terms: [],
                    sort: [{ column: 'total', direction: 'desc' }],
                    tab: null,
                    filter_presets: [],
                    date_start: null,
                    date_end: null,
                    date_period: null,
                    limit: 2,
                    requested_limit: 2,
                    min_rows: 2,
                    max_rows: 4,
                    clamped: false,
                    highlight_differences_only: false,
                    focus_columns: [],
                    rule_chips: [],
                },
                rows,
                matched_count: 2,
                has_more_matches: false,
                compare_columns: null,
                resolution_notes: [],
            },
            explanation: 'Filtered pending orders and prepared top 2 for comparison.',
            confidence: 0.92,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }

        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: compoundProposal,
        }))

        const payload = createCompareAiPayload({
            schema: {
                capabilities: { row_selection: true },
                selection: { enabled: true },
                bulk_actions: [
                    {
                        key: 'compare',
                        label: 'Compare',
                        icon: 'scale',
                        variant: 'default',
                        type: 'modal',
                        confirm: null,
                        fields: [],
                        route: null,
                        frontend: null,
                        modal: {
                            component: 'tabula:compare-rows',
                            presentation: 'modal',
                            drawer_width: 'xl',
                            props: {
                                min_rows: 2,
                                max_rows: 4,
                                compare_columns: ['order_number', 'total'],
                                differences_only: true,
                            },
                        },
                    },
                ],
            },
            rows: [
                rows[0]!.row,
                rows[1]!.row,
            ],
        })

        const wrapper = mount(DataTable, {
            props: {
                initial: payload,
                transport,
                options: { syncUrl: false, httpClient: client },
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('Filter pending and compare 2')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find('[data-tabula-ai-apply]').text()).toContain('Apply & Compare (2)')
        await wrapper.find('[data-tabula-ai-apply]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(transport.getCalls.at(-1)?.state.filters).toEqual({ status: 'pending' })
        expect(wrapper.find('[data-tabula-compare-modal]').exists()).toBe(true)

        // Close modal -> both Re-open comparison and Undo are shown
        await wrapper.find('[data-tabula-compare-close]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-reopen-compare]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-ai-undo]').exists()).toBe(true)

        // Undo restores queryState and clears lastAppliedCompare
        await wrapper.find('[data-tabula-ai-undo]').trigger('click')
        await flushPromises()
        expect(transport.getCalls.at(-1)?.state.filters).toEqual({})
        expect(wrapper.find('[data-tabula-ai-reopen-compare]').exists()).toBe(false)

        // Also test manual bulk CompareRowsAction (modal.component = 'tabula:compare-rows')
        const checkboxes = wrapper.findAll('[data-tabula-select-cell] input')
        await checkboxes[0]!.setValue(true)
        await checkboxes[1]!.setValue(true)
        await wrapper.find('[data-tabula-bulk-bar] [data-tabula-action="compare"]').trigger('click')
        await flushPromises()

        const manualModal = wrapper.find('[data-tabula-compare-modal]')
        expect(manualModal.exists()).toBe(true)
        expect(
            manualModal.find<HTMLInputElement>('[data-tabula-compare-diff-toggle]').element.checked,
        ).toBe(true)
        expect(manualModal.find('[data-tabula-compare-col="order_number"]').exists()).toBe(true)
        expect(manualModal.find('[data-tabula-compare-col="customer"]').exists()).toBe(false)

        wrapper.unmount()
    })

    it('handles 422 ai_compare_insufficient_rows, compound insufficient_rows, and escapes XSS payloads safely', async () => {
        const transport = createMockTransport()
        const xss = '<img src=x onerror=alert(1)><script>window.__cmpXss=1</script>'
        let mode: '422_server' | '422_fallback' | 'compound_insufficient' | 'xss_ready' = '422_server'

        const { client } = createStubHttpClient(() => {
            if (mode === '422_server') {
                return Promise.reject(
                    new TableHttpError({
                        message: 'Found only 1 matching row — at least 2 rows are required to compare.',
                        status: 422,
                        code: 'ai_compare_insufficient_rows',
                        data: { matched_count: 1, min_rows: 2 },
                    }),
                )
            }
            if (mode === '422_fallback') {
                return Promise.reject(
                    new TableHttpError({
                        message: 'Unprocessable Content',
                        status: 422,
                        code: 'ai_compare_insufficient_rows',
                        data: { matched_count: 0, min_rows: 2 },
                    }),
                )
            }
            if (mode === 'compound_insufficient') {
                const res: AiQueryProposalResponse = {
                    proposal_id: 'p_compound_insuff',
                    schema_hash: 'mock-schema-hash',
                    patch: { filters: { status: 'pending' } },
                    validated_state: {
                        ...createCompareAiPayload().state,
                        filters: { status: 'pending' },
                    },
                    applied_chips: [
                        { type: 'filter', key: 'status', label: 'Status', value_label: 'Pending' },
                    ],
                    compare_rows: {
                        status: 'insufficient_rows',
                        rule: {
                            filter_state: { status: 'pending' },
                            search: null,
                            search_terms: [],
                            sort: [],
                            tab: null,
                            filter_presets: [],
                            date_start: null,
                            date_end: null,
                            date_period: null,
                            limit: 2,
                            requested_limit: 2,
                            min_rows: 2,
                            max_rows: 4,
                            clamped: false,
                            highlight_differences_only: false,
                            focus_columns: [],
                            rule_chips: [],
                        },
                        rows: [],
                        matched_count: 1,
                        has_more_matches: false,
                        compare_columns: null,
                        resolution_notes: [],
                        error: 'Found only 1 matching row — at least 2 rows are required to compare.',
                    },
                    explanation: 'Applied status filter, but not enough rows matched to compare.',
                    confidence: 0.85,
                    ambiguities: [],
                    dropped_fields: [],
                    cached: false,
                }
                return { status: 200, headers: {}, data: res }
            }

            const baseRows = buildPreviewRows().slice(0, 2)
            const xssRows: AiCompareRowsPreviewRow[] = baseRows.map((item, idx) => ({
                ...item,
                primary_label: `${xss} #${idx}`,
                matched_term: xss,
                summary_cells: [{ key: 'customer', label: xss, value: xss }],
                row: {
                    ...item.row,
                    cells: {
                        ...item.row.cells,
                        order_number: `${xss} ${idx}`,
                        customer: `${xss} cust`,
                    },
                },
            }))
            const xssProposal: AiQueryProposalResponse = {
                proposal_id: 'p_xss',
                schema_hash: 'mock-schema-hash',
                patch: {},
                validated_state: createCompareAiPayload().state,
                applied_chips: [],
                compare_rows: {
                    status: 'ready',
                    rule: {
                        filter_state: {},
                        search: null,
                        search_terms: [],
                        sort: [],
                        tab: null,
                        filter_presets: [],
                        date_start: null,
                        date_end: null,
                        date_period: null,
                        limit: 2,
                        requested_limit: 2,
                        min_rows: 2,
                        max_rows: 4,
                        clamped: false,
                        highlight_differences_only: false,
                        focus_columns: [],
                        rule_chips: [
                            { type: 'search', key: 'search', label: xss, value_label: xss },
                        ],
                    },
                    rows: xssRows,
                    matched_count: 2,
                    has_more_matches: false,
                    compare_columns: null,
                    resolution_notes: [xss],
                },
                explanation: xss,
                confidence: 0.9,
                ambiguities: [],
                dropped_fields: [],
                cached: false,
            }
            return { status: 200, headers: {}, data: xssProposal }
        })

        const payload = createCompareAiPayload()
        const wrapper = mount(DataTable, {
            props: {
                initial: payload,
                transport,
                options: { syncUrl: false, httpClient: client },
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const promptInput = wrapper.find<HTMLInputElement>('[data-tabula-ai-prompt-input]')
        await promptInput.setValue('Compare cancelled orders')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await flushPromises()

        // 422 server message rendered in [data-tabula-ai-error] and prompt kept for refinement
        const errEl = wrapper.find('[data-tabula-ai-error]')
        expect(errEl.exists()).toBe(true)
        expect(errEl.attributes('role')).toBe('alert')
        expect(errEl.text()).toContain('Found only 1 matching row')
        expect(promptInput.element.value).toBe('Compare cancelled orders')
        expect(wrapper.find('[data-tabula-compare-modal]').exists()).toBe(false)

        // 422 fallback localization when generic HTTP message returned
        mode = '422_fallback'
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-error]').text()).toContain(
            'No matching rows found — at least 2 rows are required to compare.',
        )

        // Compound 200 insufficient_rows: renders notice AND allows applying query filter
        mode = 'compound_insufficient'
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find('[data-tabula-ai-compare-insufficient]').text()).toContain(
            'Found only 1 matching row',
        )
        const applyBtn = wrapper.find('[data-tabula-ai-apply]')
        expect(applyBtn.attributes('disabled')).toBeUndefined()
        expect(applyBtn.text()).toBe('Apply')
        await applyBtn.trigger('click')
        await flushPromises()
        expect(transport.getCalls.at(-1)?.state.filters).toEqual({ status: 'pending' })
        expect(wrapper.find('[data-tabula-compare-modal]').exists()).toBe(false)

        // XSS safety inside TableAiComparePreview and TableCompareRowsModal
        mode = 'xss_ready'
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await vi.dynamicImportSettled()
        await flushPromises()

        const preview = wrapper.find('[data-tabula-ai-compare-preview]')
        expect(preview.text()).toContain(xss)
        expect(preview.findAll('img')).toHaveLength(0)
        expect(preview.findAll('script')).toHaveLength(0)

        await wrapper.find('[data-tabula-ai-apply]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const modal = wrapper.find('[data-tabula-compare-modal]')
        expect(modal.text()).toContain(xss)
        expect(modal.findAll('img')).toHaveLength(0)
        expect(modal.findAll('script')).toHaveLength(0)

        wrapper.unmount()
    })
})

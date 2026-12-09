import fs from 'node:fs'
import os from 'node:os'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { flushPromises, mount } from '@vue/test-utils'
import vue from '@vitejs/plugin-vue'
import { build } from 'vite'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { h } from 'vue'
import DataTable from '../../resources/js/components/DataTable.vue'
import {
    TableHttpError,
    createColumnSchema,
    createFilterSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import type { TableHttpClient, TableHttpRequest, TableHttpResponse } from '../../resources/js/types/transport'
import type {
    AiImportAssistResponse,
    AiQueryProposalResponse,
    AiSummaryResponse,
    ImportPreviewResponse,
} from '../../resources/js/types/wire'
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

function createEnabledAiTablePayload(overrides?: Parameters<typeof createTablePayload>[0]) {
    return createTablePayload({
        ...overrides,
        schema: {
            name: 'orders_ai',
            command_palette: true,
            capabilities: {
                keyboard_navigation: true,
                imports: true,
                ai_query: true,
                ai_summarize: true,
                ai_import_assist: true,
                ...(overrides?.schema?.capabilities ?? {}),
            },
            ai: {
                query: true,
                summarize: true,
                import_assist: true,
                max_prompt_length: 120,
                merge_mode: 'merge',
                example_prompts: ['Unpaid orders over $10k'],
                allow_row_sample: false,
                ...(overrides?.schema?.ai ?? {}),
            },
            imports: overrides?.schema?.imports ?? {
                formats: ['csv'],
                max_rows: 500,
                max_file_size_kb: 2048,
                columns: [
                    { key: 'email', label: 'Email Address', required: true, default: null },
                    { key: 'total', label: 'Total', required: false, default: null },
                ],
            },
            ...(overrides?.schema ?? {}),
        },
        columns: overrides?.columns ?? [
            createColumnSchema({ key: 'id', label: 'ID', sortable: true }),
            createColumnSchema({ key: 'customer', label: 'Customer', sortable: true, searchable: true }),
            createColumnSchema({ key: 'total', label: 'Total', sortable: true }),
        ],
        filters: overrides?.filters ?? [
            createFilterSchema({
                key: 'status',
                label: 'Status',
                type: 'select',
                options: [
                    { value: 'paid', label: 'Paid' },
                    { value: 'unpaid', label: 'Unpaid' },
                ],
            }),
        ],
        rows: overrides?.rows ?? [
            createTableRow({ _key: '1', cells: { id: 1, customer: 'Acme Corp', total: 15000 } }),
        ],
    })
}

describe('AI Assistant Vue Components & Lazy Chunking', () => {
    const tempDirs: string[] = []

    beforeEach(() => {
        window.history.replaceState(null, '', '/')
    })

    afterEach(() => {
        while (tempDirs.length > 0) {
            const dir = tempDirs.pop()
            if (dir) {
                fs.rmSync(dir, { recursive: true, force: true })
            }
        }
    })

    it('renders zero AI triggers or components when schema.ai is null', async () => {
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: { name: 'plain_orders', command_palette: true },
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find('[data-tabula-ai-query-trigger]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-ai-formula-trigger]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-ai-summarize-trigger]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-ai-investigate-trigger]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-ai-what-if-trigger]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-ai-assistant-bar]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-ai-summary-drawer]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-formula-modal]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-ai-outlier-cards]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-ai-what-if-drawer]').exists()).toBe(false)

        // Command palette hides AI entries when disabled
        await wrapper.find('[data-tabula-command-palette-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(wrapper.find('[data-tabula-command-item="ai:query"]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-command-item="ai:summarize"]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-command-item="ai:formula"]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-command-item="ai:investigate"]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-command-item="ai:what-if"]').exists()).toBe(false)
        wrapper.unmount()
    })

    it('emits lazy AI chunks separated from the DataTable entry chunk', async () => {
        const projectRoot = fs.mkdtempSync(path.join(os.tmpdir(), 'tabula-ai-vite-'))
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

        const entryChunk = chunks.find((c) => c.isEntry)
        expect(entryChunk).toBeDefined()
        const entryModules = entryChunk?.moduleIds ?? []
        const asyncModules = chunks.filter((c) => !c.isEntry).flatMap((c) => c.moduleIds)

        for (const aiFile of [
            'TableAiAssistantBar.vue',
            'TableAiRowPinPreview.vue',
            'TableAiComparePreview.vue',
            'TableAiSummaryDrawer.vue',
            'TableAiImportSuggestions.vue',
            'TableAiFormulaPrompt.vue',
            'TableAiFormulaModal.vue',
            'TableAiOutlierCards.vue',
            'TableAiWhatIfDrawer.vue',
        ]) {
            expect(entryModules.some((id) => id.endsWith(`/${aiFile}`))).toBe(false)
            expect(asyncModules.some((id) => id.endsWith(`/${aiFile}`))).toBe(true)
        }
    }, 30_000)

    it('supports TableAiAssistantBar example prompts, max_prompt_length, chip toggle, dropped warning, Apply, Undo, and Escape focus restore', async () => {
        const transport = createMockTransport()
        const proposal: AiQueryProposalResponse = {
            proposal_id: '01HQAI_BAR_1',
            schema_hash: 'mock-schema-hash',
            patch: {
                filters: { status: 'unpaid' },
                sort: [{ column: 'total', direction: 'desc' }],
            },
            validated_state: createEnabledAiTablePayload().state,
            applied_chips: [
                { type: 'filter', key: 'status', label: 'Status', value_label: 'Unpaid' },
                { type: 'sort', key: 'total', label: 'Sort', value_label: 'Total desc' },
            ],
            explanation: 'Showing unpaid orders sorted by total.',
            confidence: 0.91,
            ambiguities: ['Assumed USD currency.'],
            dropped_fields: ['secret_margin'],
            cached: false,
        }

        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: proposal,
        }))

        const payload = createEnabledAiTablePayload({
            state: {
                page: 2,
                filters: {},
            },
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

        const trigger = wrapper.find('[data-tabula-ai-query-trigger]')
        expect(trigger.exists()).toBe(true)
        ;(trigger.element as HTMLElement).focus()
        await trigger.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const bar = wrapper.find('[data-tabula-ai-assistant-bar]')
        expect(bar.exists()).toBe(true)
        expect(bar.attributes('role')).toBe('region')
        expect(bar.attributes('data-tabula-no-print')).toBeDefined()

        const input = wrapper.find<HTMLInputElement>('[data-tabula-ai-prompt-input]')
        expect(input.attributes('maxlength')).toBe('120')

        // Example prompt pill is shown when empty and triggers query
        const examplePill = wrapper.find('[data-tabula-ai-example-prompt]')
        expect(examplePill.exists()).toBe(true)
        expect(examplePill.text()).toBe('Unpaid orders over $10k')
        await examplePill.trigger('click')
        await flushPromises()

        expect(calls).toHaveLength(1)
        const proposalCard = wrapper.find('[data-tabula-ai-proposal]')
        expect(proposalCard.exists()).toBe(true)
        expect(proposalCard.text()).toContain('Showing unpaid orders sorted by total.')
        expect(proposalCard.text()).toContain('91% confidence')

        const warning = wrapper.find('[data-tabula-ai-dropped-warning]')
        expect(warning.exists()).toBe(true)
        expect(warning.text()).toContain('secret_margin')
        expect(warning.text()).toContain('Assumed USD currency.')

        // Toggle off sort chip before applying
        const sortChip = wrapper.find('[data-tabula-ai-proposal-chip="sort:total"]')
        expect(sortChip.attributes('aria-pressed')).toBe('true')
        await sortChip.trigger('click')
        expect(sortChip.attributes('aria-pressed')).toBe('false')

        // Apply proposal -> shows filter chips + applied undo banner
        await wrapper.find('[data-tabula-ai-apply]').trigger('click')
        await flushPromises()

        expect(wrapper.find('[data-tabula-filter-chips]').text()).toContain('Unpaid')
        expect(wrapper.find('[data-tabula-ai-applied-banner]').exists()).toBe(true)
        expect(transport.getCalls.at(-1)?.state.filters).toEqual({ status: 'unpaid' })
        expect(transport.getCalls.at(-1)?.state.sort).toEqual([])

        // Undo restores prior state
        await wrapper.find('[data-tabula-ai-undo]').trigger('click')
        await flushPromises()
        expect(transport.getCalls.at(-1)?.state.filters).toEqual({})
        expect(transport.getCalls.at(-1)?.state.page).toBe(2)

        // Escape dismisses bar and restores focus to trigger
        ;(input.element as HTMLElement).focus()
        await bar.trigger('keydown.escape')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-assistant-bar]').exists()).toBe(false)
        expect(document.activeElement).toBe(trigger.element)

        wrapper.unmount()
    })

    it('opens TableAiSummaryDrawer with aggregates badge, anomalies, focus trap, Escape restore, and follow-up handoff', async () => {
        const transport = createMockTransport()
        const summary: AiSummaryResponse = {
            headline: 'Q1 pipeline concentrated in Enterprise',
            bullets: ['42 matching orders totaling $420k'],
            anomalies: [
                {
                    severity: 'critical',
                    title: 'Overdue balances',
                    detail: '4 invoices past 60 days',
                    metric: '$48,000',
                },
            ],
            suggested_follow_ups: ['Show overdue invoices'],
            based_on_row_count: 42,
            included_row_sample: false,
            cached: false,
            generated_at: '2026-01-01T00:00:00Z',
        }
        const followUpProposal: AiQueryProposalResponse = {
            proposal_id: '01HQAI_FOLLOWUP',
            schema_hash: 'mock-schema-hash',
            patch: { search: 'overdue' },
            validated_state: createEnabledAiTablePayload().state,
            applied_chips: [{ type: 'search', key: 'search', label: 'Search', value_label: 'overdue' }],
            explanation: 'Searching overdue invoices',
            confidence: 0.9,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }

        const { client, calls } = createStubHttpClient((req) => {
            if (req.url.endsWith('/ai/summarize')) {
                return { status: 200, headers: {}, data: summary }
            }
            return { status: 200, headers: {}, data: followUpProposal }
        })

        const payload = createEnabledAiTablePayload()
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

        const trigger = wrapper.find('[data-tabula-ai-summarize-trigger]')
        ;(trigger.element as HTMLElement).focus()
        await trigger.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const drawer = wrapper.find('[data-tabula-ai-summary-drawer]')
        expect(drawer.exists()).toBe(true)
        expect(drawer.attributes('role')).toBe('dialog')
        expect(drawer.attributes('aria-modal')).toBe('true')
        expect(drawer.element.contains(document.activeElement)).toBe(true)

        expect(wrapper.find('[data-tabula-ai-privacy-badge]').text()).toBe(
            'Aggregates only — 0 raw rows sent',
        )
        expect(drawer.text()).toContain('Q1 pipeline concentrated in Enterprise')
        expect(wrapper.find('[data-tabula-ai-anomaly="critical"]').text()).toContain('$48,000')

        // Escape closes drawer and restores focus to trigger
        await wrapper.find('[data-tabula-ai-summary-backdrop]').trigger('keydown.escape')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-summary-drawer]').exists()).toBe(false)
        expect(document.activeElement).toBe(trigger.element)

        // Re-open, click follow-up -> opens AI assistant bar with follow-up prompt
        await trigger.trigger('click')
        await flushPromises()
        await wrapper.find('[data-tabula-ai-follow-up]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find('[data-tabula-ai-summary-drawer]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-ai-assistant-bar]').exists()).toBe(true)
        expect(calls.some((c) => c.url.endsWith('/ai/query'))).toBe(true)
        expect(wrapper.find('[data-tabula-ai-proposal]').text()).toContain(
            'Searching overdue invoices',
        )

        wrapper.unmount()
    })

    it('renders TableAiImportSuggestions in Step 2, applies high-confidence mappings, re-runs preview, and never commits', async () => {
        const transport = createMockTransport()
        const initialPreview: ImportPreviewResponse = {
            import_token: 'imp_tok_ai',
            headers: ['Cust. E-Mail', 'Order Total', 'Misc'],
            detected_mapping: {},
            detected_encoding: 'UTF-8',
            detected_delimiter: ',',
            total_rows: 5,
            valid_rows: 0,
            invalid_rows: 5,
            sample_rows: [],
            errors: [],
        }
        const rePreview: ImportPreviewResponse = {
            ...initialPreview,
            detected_mapping: { email: 'Cust. E-Mail', total: 'Order Total' },
            valid_rows: 5,
            invalid_rows: 0,
        }
        transport.enqueueImportPreviewResponse(initialPreview)
        transport.enqueueImportPreviewResponse(rePreview)

        const assistResponse: AiImportAssistResponse = {
            import_token: 'imp_tok_ai',
            suggestions: [
                {
                    column_key: 'email',
                    suggested_header: 'Cust. E-Mail',
                    confidence: 0.94,
                    reason: 'Matched email alias',
                    source: 'ai',
                },
                {
                    column_key: 'total',
                    suggested_header: 'Order Total',
                    confidence: 0.85,
                    reason: 'Numeric total match',
                    source: 'ai',
                },
            ],
            normalizations: [
                {
                    column_key: 'total',
                    header: 'Order Total',
                    kind: 'currency_strip',
                    description: 'Remove $ prefix',
                    example_before: '$100.00',
                    example_after: '100.00',
                },
            ],
            unmapped_headers: ['Misc'],
            warnings: [],
            cached: false,
        }

        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: assistResponse,
        }))

        const payload = createEnabledAiTablePayload()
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

        await wrapper.find('[data-tabula-import-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const file = new File(['Cust. E-Mail,Order Total\na@b.com,$100.00'], 'orders.csv', {
            type: 'text/csv',
        })
        const fileInput = wrapper.find<HTMLInputElement>('[data-tabula-import-file]')
        Object.defineProperty(fileInput.element, 'files', {
            value: [file],
            configurable: true,
        })
        await fileInput.trigger('change')
        await wrapper.find('[data-tabula-import-preview-btn]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const assistTrigger = wrapper.find('[data-tabula-ai-import-assist-trigger]')
        expect(assistTrigger.exists()).toBe(true)
        await assistTrigger.trigger('click')
        await flushPromises()

        expect(wrapper.findAll('[data-tabula-ai-import-confidence]').map((n) => n.text())).toEqual([
            '94%',
            '85%',
        ])
        expect(wrapper.find('[data-tabula-ai-import-normalizations]').text()).toContain(
            '$100.00 → 100.00',
        )

        await wrapper.find('[data-tabula-ai-import-apply-all]').trigger('click')
        await flushPromises()

        expect(wrapper.find<HTMLSelectElement>('[data-tabula-import-map="email"]').element.value).toBe(
            'Cust. E-Mail',
        )
        expect(wrapper.find<HTMLSelectElement>('[data-tabula-import-map="total"]').element.value).toBe(
            'Order Total',
        )
        expect(transport.importPreviewCalls).toHaveLength(2)
        expect(transport.importCommitCalls).toHaveLength(0)

        wrapper.unmount()
    })

    it('exposes AI commands and Ask AI fallback in TableCommandPalette and escapes XSS payloads', async () => {
        const transport = createMockTransport()
        const xssString = '<img src=x onerror=alert(1)><script>window.__xss=1</script>'
        const xssProposal: AiQueryProposalResponse = {
            proposal_id: '01HQAI_XSS',
            schema_hash: 'mock-schema-hash',
            patch: { search: 'acme' },
            validated_state: createEnabledAiTablePayload().state,
            applied_chips: [
                { type: 'search', key: 'search', label: 'Search', value_label: xssString },
            ],
            explanation: xssString,
            confidence: 0.9,
            ambiguities: [xssString],
            dropped_fields: [],
            cached: false,
        }
        const xssSummary: AiSummaryResponse = {
            headline: xssString,
            bullets: [xssString],
            anomalies: [{ severity: 'info', title: xssString, detail: xssString }],
            suggested_follow_ups: [],
            based_on_row_count: 1,
            included_row_sample: true,
            cached: false,
            generated_at: '2026-01-01T00:00:00Z',
        }

        const { client } = createStubHttpClient((req) => {
            if (req.url.endsWith('/ai/summarize')) {
                return { status: 200, headers: {}, data: xssSummary }
            }
            return { status: 200, headers: {}, data: xssProposal }
        })

        const payload = createEnabledAiTablePayload()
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

        // Open Command Palette
        await wrapper.find('[data-tabula-command-palette-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find('[data-tabula-command-item="ai:query"]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-command-item="ai:summarize"]').exists()).toBe(true)

        const paletteInput = wrapper.find('[data-tabula-command-palette-input]')
        await paletteInput.setValue('high value unpaid orders')
        await flushPromises()

        const fallbackItem = wrapper.find('[data-tabula-command-item="ai:ask-fallback"]')
        expect(fallbackItem.exists()).toBe(true)
        expect(fallbackItem.text()).toContain('Ask AI: "high value unpaid orders"')

        await paletteInput.trigger('keydown', { key: 'Enter' })
        await vi.dynamicImportSettled()
        await flushPromises()

        // Assistant bar opens with proposal and escaped XSS text only
        const bar = wrapper.find('[data-tabula-ai-assistant-bar]')
        expect(bar.exists()).toBe(true)
        expect(bar.text()).toContain(xssString)
        expect(bar.findAll('img')).toHaveLength(0)
        expect(bar.findAll('script')).toHaveLength(0)

        // Open Summary drawer -> verify escaped XSS & row sample badge
        await wrapper.find('[data-tabula-ai-summarize-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const drawer = wrapper.find('[data-tabula-ai-summary-drawer]')
        expect(drawer.text()).toContain(xssString)
        expect(wrapper.find('[data-tabula-ai-privacy-badge]').text()).toBe(
            'Includes redacted sample rows',
        )
        expect(drawer.findAll('img')).toHaveLength(0)
        expect(drawer.findAll('script')).toHaveLength(0)

        wrapper.unmount()
    })

    it('supports #ai-bar and #ai-summary slots, ui overrides, and hides AI import suggestions when disabled', async () => {
        const transport = createMockTransport()
        const payload = createEnabledAiTablePayload({
            schema: {
                capabilities: {
                    imports: true,
                    ai_query: true,
                    ai_summarize: true,
                    ai_import_assist: false,
                    ai_what_if_simulation: true,
                },
                ai: {
                    query: true,
                    summarize: true,
                    import_assist: false,
                    what_if_simulation: true,
                    max_prompt_length: 120,
                    merge_mode: 'merge',
                    example_prompts: [],
                    allow_row_sample: false,
                },
            },
        })

        const slotted = mount(DataTable, {
            props: {
                initial: payload,
                transport,
                options: { syncUrl: false },
            },
            slots: {
                'ai-bar': ({ ai }) =>
                    h('div', { 'data-custom-ai-bar': 'true' }, String(ai.canQuery.value)),
                'ai-summary': ({ ai }) =>
                    h('div', { 'data-custom-ai-summary': 'true' }, String(ai.canSummarize.value)),
                'ai-what-if': ({ ai }) =>
                    h('div', { 'data-custom-ai-what-if': 'true' }, String(ai.canWhatIfSimulation.value)),
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(slotted.find('[data-custom-ai-bar="true"]').text()).toBe('true')
        expect(slotted.find('[data-custom-ai-summary="true"]').text()).toBe('true')
        expect(slotted.find('[data-custom-ai-what-if="true"]').text()).toBe('true')

        // Import Step 2 should NOT mount TableAiImportSuggestions when ai_import_assist is false
        transport.enqueueImportPreviewResponse({
            import_token: 'imp_no_ai',
            headers: ['Email'],
            detected_mapping: {},
            detected_encoding: 'UTF-8',
            detected_delimiter: ',',
            total_rows: 1,
            valid_rows: 1,
            invalid_rows: 0,
            sample_rows: [],
            errors: [],
        })
        await slotted.find('[data-tabula-import-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const file = new File(['Email\na@b.com'], 'users.csv', { type: 'text/csv' })
        const fileInput = slotted.find<HTMLInputElement>('[data-tabula-import-file]')
        Object.defineProperty(fileInput.element, 'files', { value: [file], configurable: true })
        await fileInput.trigger('change')
        await slotted.find('[data-tabula-import-preview-btn]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(slotted.find('[data-tabula-ai-import-suggestions]').exists()).toBe(false)
        slotted.unmount()

        // Verify ui.aiBar / ui.aiProposal / ui.aiSummaryDrawer classes
        const proposal: AiQueryProposalResponse = {
            proposal_id: 'p_ui',
            schema_hash: 'h',
            patch: { search: 'acme' },
            validated_state: payload.state,
            applied_chips: [{ type: 'search', key: 'search', label: 'Search', value_label: 'acme' }],
            explanation: 'Search acme',
            confidence: 0.9,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }
        const summary: AiSummaryResponse = {
            headline: 'Summary',
            bullets: [],
            anomalies: [],
            suggested_follow_ups: [],
            based_on_row_count: 1,
            included_row_sample: false,
            cached: false,
            generated_at: '2026-01-01T00:00:00Z',
        }
        const { client } = createStubHttpClient((req) => ({
            status: 200,
            headers: {},
            data: req.url.endsWith('/ai/summarize') ? summary : proposal,
        }))

        const styled = mount(DataTable, {
            props: {
                initial: payload,
                transport,
                options: { syncUrl: false, httpClient: client },
                ui: {
                    aiBar: 'custom-ai-bar-class',
                    aiProposal: 'custom-ai-proposal-class',
                    aiSummaryDrawer: 'custom-ai-drawer-class',
                },
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await styled.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(styled.find('[data-tabula-ai-assistant-bar]').classes()).toContain(
            'custom-ai-bar-class',
        )

        await styled.find('[data-tabula-ai-prompt-input]').setValue('acme')
        await styled.find('form').trigger('submit')
        await flushPromises()
        expect(styled.find('[data-tabula-ai-proposal]').classes()).toContain(
            'custom-ai-proposal-class',
        )

        await styled.find('[data-tabula-ai-summarize-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(styled.find('[data-tabula-ai-summary-drawer]').classes()).toContain(
            'custom-ai-drawer-class',
        )

        styled.unmount()
    })

    it('renders detailed provider/model/reason error messages, optional debug detail, and escapes XSS in error alerts', async () => {
        const transport = createMockTransport()
        transport.enqueueImportPreviewResponse({
            import_token: 'imp_err_tok',
            headers: ['Email', 'Total'],
            detected_mapping: {},
            detected_encoding: 'UTF-8',
            detected_delimiter: ',',
            total_rows: 2,
            valid_rows: 2,
            invalid_rows: 0,
            sample_rows: [],
            errors: [],
        })

        let nextQueryErr: TableHttpError = new TableHttpError({
            message:
                'Gemini (gemini-2.5-flash) rejected the request: billing or prepayment credits are depleted or inactive. Check your Google AI Studio billing settings.',
            status: 502,
            code: 'ai_driver_error',
            provider: 'gemini',
            model: 'gemini-2.5-flash',
            reason: 'billing_depleted',
            detail: 'HTTP 402: billing credits depleted',
        })
        let nextSummaryErr: TableHttpError = new TableHttpError({
            message:
                'Gemini (gemini-2.5-flash) authentication failed: verify GEMINI_API_KEY and API permissions.',
            status: 502,
            code: 'ai_driver_error',
            provider: 'gemini',
            model: 'gemini-2.5-flash',
            reason: 'auth_failed',
            detail: 'HTTP 401 UNAUTHENTICATED',
        })
        let nextImportErr: TableHttpError = new TableHttpError({
            message: 'Gemini (gemini-2.5-flash) rate limit exceeded. Please retry in 10s.',
            status: 429,
            code: 'ai_rate_limited',
            provider: 'gemini',
            model: 'gemini-2.5-flash',
            reason: 'rate_limited',
            detail: 'Quota bucket: generate_content',
        })

        const { client } = createStubHttpClient((req) => {
            if (req.url.endsWith('/ai/summarize')) {
                return Promise.reject(nextSummaryErr)
            }
            if (req.url.endsWith('/ai/import-assist')) {
                return Promise.reject(nextImportErr)
            }
            return Promise.reject(nextQueryErr)
        })

        const payload = createEnabledAiTablePayload()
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

        // 1. TableAiAssistantBar error + detail
        await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('paid orders')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await flushPromises()

        const queryErrorEl = wrapper.find('[data-tabula-ai-error]')
        expect(queryErrorEl.exists()).toBe(true)
        expect(queryErrorEl.attributes('role')).toBe('alert')
        expect(queryErrorEl.text()).toContain('Gemini (gemini-2.5-flash)')
        expect(queryErrorEl.text()).toContain('billing or prepayment credits are depleted')
        expect(wrapper.find('[data-tabula-ai-error-detail]').text()).toBe(
            'HTTP 402: billing credits depleted',
        )

        // Omit detail when null and verify XSS escaping in message & detail
        const xssErr = '<img src=x onerror=alert(1)><script>window.__errXss=1</script>'
        nextQueryErr = new TableHttpError({
            message: `Query failed: ${xssErr}`,
            status: 503,
            code: 'ai_driver_unavailable',
            detail: xssErr,
        })
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await flushPromises()

        const xssQueryEl = wrapper.find('[data-tabula-ai-error]')
        expect(xssQueryEl.text()).toContain(xssErr)
        expect(wrapper.find('[data-tabula-ai-error-detail]').text()).toBe(xssErr)
        expect(xssQueryEl.findAll('img')).toHaveLength(0)
        expect(xssQueryEl.findAll('script')).toHaveLength(0)

        nextQueryErr = new TableHttpError({
            message: "AI assistant is disabled: no AI driver is configured (active driver: 'null').",
            status: 503,
            code: 'ai_driver_unavailable',
        })
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-error]').text()).toContain(
            "AI assistant is disabled: no AI driver is configured (active driver: 'null').",
        )
        expect(wrapper.find('[data-tabula-ai-error-detail]').exists()).toBe(false)

        // 2. TableAiSummaryDrawer error + detail, then omit detail
        await wrapper.find('[data-tabula-ai-summarize-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const summaryErrorEl = wrapper.find('[data-tabula-ai-summary-error]')
        expect(summaryErrorEl.exists()).toBe(true)
        expect(summaryErrorEl.attributes('role')).toBe('alert')
        expect(summaryErrorEl.text()).toContain('Gemini (gemini-2.5-flash) authentication failed')
        expect(wrapper.find('[data-tabula-ai-summary-error-detail]').text()).toBe(
            'HTTP 401 UNAUTHENTICATED',
        )

        nextSummaryErr = new TableHttpError({
            message: `Summary failed: ${xssErr}`,
            status: 502,
            code: 'ai_driver_error',
            detail: xssErr,
        })
        await wrapper.find('[data-tabula-ai-summary-regenerate]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-summary-error]').text()).toContain(xssErr)
        expect(wrapper.find('[data-tabula-ai-summary-error-detail]').text()).toBe(xssErr)
        expect(wrapper.find('[data-tabula-ai-summary-error]').findAll('img')).toHaveLength(0)
        expect(wrapper.find('[data-tabula-ai-summary-error]').findAll('script')).toHaveLength(0)

        nextSummaryErr = new TableHttpError({
            message: "AI assistant is disabled: no AI driver is configured (active driver: 'null').",
            status: 503,
            code: 'ai_driver_unavailable',
        })
        await wrapper.find('[data-tabula-ai-summary-regenerate]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-summary-error-detail]').exists()).toBe(false)

        await wrapper.find('[data-tabula-ai-summary-close]').trigger('click')
        await flushPromises()

        // 3. TableAiImportSuggestions error + detail, then omit detail
        await wrapper.find('[data-tabula-import-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const file = new File(['Email,Total\na@b.com,10'], 'orders.csv', { type: 'text/csv' })
        const fileInput = wrapper.find<HTMLInputElement>('[data-tabula-import-file]')
        Object.defineProperty(fileInput.element, 'files', { value: [file], configurable: true })
        await fileInput.trigger('change')
        await wrapper.find('[data-tabula-import-preview-btn]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-import-assist-trigger]').trigger('click')
        await flushPromises()

        const importErrorEl = wrapper.find('[data-tabula-ai-import-error]')
        expect(importErrorEl.exists()).toBe(true)
        expect(importErrorEl.attributes('role')).toBe('alert')
        expect(importErrorEl.text()).toContain('Gemini (gemini-2.5-flash) rate limit exceeded')
        expect(wrapper.find('[data-tabula-ai-import-error-detail]').text()).toBe(
            'Quota bucket: generate_content',
        )

        nextImportErr = new TableHttpError({
            message: `Import failed: ${xssErr}`,
            status: 503,
            code: 'ai_driver_unavailable',
        })
        await wrapper.find('[data-tabula-ai-import-assist-trigger]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-import-error]').text()).toContain(xssErr)
        expect(wrapper.find('[data-tabula-ai-import-error]').findAll('img')).toHaveLength(0)
        expect(wrapper.find('[data-tabula-ai-import-error]').findAll('script')).toHaveLength(0)
        expect(wrapper.find('[data-tabula-ai-import-error-detail]').exists()).toBe(false)

        wrapper.unmount()
    })
})

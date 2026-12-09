import fs from 'node:fs'
import os from 'node:os'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { flushPromises, mount } from '@vue/test-utils'
import tailwindcss from '@tailwindcss/vite'
import vue from '@vitejs/plugin-vue'
import { build } from 'vite'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import DataTable from '../../resources/js/components/DataTable.vue'
import TableAiSummaryDrawer from '../../resources/js/components/TableAiSummaryDrawer.vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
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
    AiApprovalTriageResponse,
    AiSummaryResponse,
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

function createTriagePayload(overrides?: Parameters<typeof createTablePayload>[0]) {
    return createTablePayload({
        ...overrides,
        schema: {
            name: 'expenses_triage',
            command_palette: true,
            capabilities: {
                keyboard_navigation: true,
                ai_query: true,
                ai_summarize: true,
                ai_approval_triage: true,
                ...(overrides?.schema?.capabilities ?? {}),
            },
            ai: {
                query: true,
                summarize: true,
                import_assist: false,
                max_prompt_length: 200,
                merge_mode: 'merge',
                example_prompts: ['Show expenses over $5k'],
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
            createColumnSchema({ key: 'title', label: 'Title', sortable: true, searchable: true }),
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
        ],
        rows: overrides?.rows ?? [
            createTableRow({ _key: '1', cells: { id: 1, title: 'Cloud Bill', amount_cents: 1500000 } }),
        ],
    })
}

function createTriageResponse(
    overrides?: Partial<AiApprovalTriageResponse>,
): AiApprovalTriageResponse {
    return {
        chain_key: 'expense_approval',
        headline: '4 overdue expenses ($87,450 USD) need your review.',
        bullets: [
            '12 approvals waiting on you (4 overdue SLA, 3 due within 24h).',
            '3 items excluded by maker-checker controls; 2 already voted.',
        ],
        priority_callouts: [
            {
                id: 'callout_sla_1',
                category: 'sla_breach',
                severity: 'critical',
                title: '4 SLA breaches up to 38.5h overdue',
                detail: '3 overdue items sit in Finance Review.',
                metric: '4 overdue',
                filter_chip_id: 'chip_overdue_mine',
            },
            {
                id: 'callout_mc_1',
                category: 'maker_checker_blocked',
                severity: 'info',
                title: '3 items excluded by four-eyes controls',
                detail: 'Records you created cannot be self-approved.',
                metric: '3 excluded',
                filter_chip_id: null,
            },
        ],
        filter_chips: [
            {
                id: 'chip_overdue_mine',
                label: 'Filter: Pending My Approval & Overdue',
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
            break_glass_eligible_count: 1,
            already_voted_by_actor_count: 2,
            delegated_actionable_count: 1,
            quorum_in_progress_count: 2,
            total_pending_visible: 50,
            evaluated_pending_rows: 25,
            is_truncated: true,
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
            prompt_threshold_bucket: {
                operator: 'gte',
                min_or_max_amount: 10000,
                currency: 'USD',
                actionable_count: 4,
                overdue_count: 2,
                sum: 87450,
            },
        },
        dropped_fields: [],
        pii_free_aggregates_only: true,
        cached: false,
        generated_at: '2026-12-09T01:15:00Z',
        ...overrides,
    }
}

describe('TableAiApprovalTriagePanel & UI Integration', () => {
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

    it('emits TableAiApprovalTriagePanel.vue in an isolated async chunk (0 KB in entry)', async () => {
        const projectRoot = fs.mkdtempSync(path.join(os.tmpdir(), 'tabula-triage-vite-'))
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
        const asyncChunks = chunks.filter((c) => !c.isEntry)
        const asyncModules = asyncChunks.flatMap((c) => c.moduleIds)

        expect(entryModules.some((id) => id.endsWith('/TableAiApprovalTriagePanel.vue'))).toBe(false)
        expect(asyncModules.some((id) => id.endsWith('/TableAiApprovalTriagePanel.vue'))).toBe(true)

        const summaryDrawerChunk = asyncChunks.find((c) =>
            c.moduleIds.some((id) => id.endsWith('/TableAiSummaryDrawer.vue')),
        )
        const triagePanelChunk = asyncChunks.find((c) =>
            c.moduleIds.some((id) => id.endsWith('/TableAiApprovalTriagePanel.vue')),
        )
        expect(summaryDrawerChunk).toBeDefined()
        expect(triagePanelChunk).toBeDefined()
        expect(triagePanelChunk?.fileName).not.toBe(summaryDrawerChunk?.fileName)
    }, 30_000)

    it('emits Tailwind v4 CSS rules for TRIAGE_CHIP_TONE_CLASSES and ring-offset-1 from resources/css/tabula.css', async () => {
        const projectRoot = fs.mkdtempSync(path.join(os.tmpdir(), 'tabula-triage-css-'))
        tempDirs.push(projectRoot)
        const currentDir = path.dirname(fileURLToPath(import.meta.url))
        const packageRoot = path.resolve(currentDir, '../..')
        const tabulaCssPath = path.join(packageRoot, 'resources', 'css', 'tabula.css')

        fs.symlinkSync(
            path.join(packageRoot, 'node_modules'),
            path.join(projectRoot, 'node_modules'),
            'dir',
        )
        const appCssPath = path.join(projectRoot, 'app.css')
        fs.writeFileSync(
            appCssPath,
            `@import "tailwindcss";\n@import ${JSON.stringify(tabulaCssPath)};\n`,
            'utf8',
        )

        const result = await build({
            root: projectRoot,
            logLevel: 'silent',
            plugins: [tailwindcss()],
            build: {
                write: false,
                cssMinify: false,
                rollupOptions: { input: appCssPath },
            },
        })

        const rawOutputs = Array.isArray(result) ? result : [result]
        const compiledCss = rawOutputs
            .flatMap((item) => ('output' in item ? item.output : []))
            .filter(
                (asset): asset is Extract<typeof asset, { type: 'asset' }> =>
                    asset.type === 'asset' && asset.fileName.endsWith('.css'),
            )
            .map((asset) =>
                typeof asset.source === 'string'
                    ? asset.source
                    : Buffer.from(asset.source).toString('utf8'),
            )
            .join('\n')

        const expectedSelectors = [
            '.bg-rose-50\\/80',
            '.hover\\:bg-rose-100\\/80',
            '.dark\\:hover\\:bg-rose-950\\/50',
            '.bg-amber-50\\/80',
            '.hover\\:bg-amber-100\\/80',
            '.dark\\:hover\\:bg-amber-950\\/50',
            '.bg-sky-50\\/80',
            '.hover\\:bg-sky-100\\/80',
            '.dark\\:hover\\:bg-sky-950\\/50',
            '.ring-2',
            '.ring-tabula-accent',
            '.ring-offset-1',
        ]
        for (const selector of expectedSelectors) {
            expect(
                compiledCss.includes(selector),
                `Expected compiled CSS to include ${selector}`,
            ).toBe(true)
        }
    }, 30_000)

    it('renders zero triage triggers or tabs when ai_approval_triage is disabled', async () => {
        const transport = createMockTransport()
        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: {
                headline: 'Summary',
                bullets: [],
                anomalies: [],
                suggested_follow_ups: [],
                based_on_row_count: 1,
                included_row_sample: false,
                cached: false,
                generated_at: '2026-12-09T01:00:00Z',
            } satisfies AiSummaryResponse,
        }))

        const payload = createTriagePayload({
            schema: {
                capabilities: {
                    ai_query: true,
                    ai_summarize: true,
                    ai_approval_triage: false,
                },
                ai: {
                    query: true,
                    summarize: true,
                    import_assist: false,
                    max_prompt_length: 200,
                    merge_mode: 'merge',
                    example_prompts: ['Show expenses over $5k'],
                    allow_row_sample: false,
                    approval_triage: false,
                },
            },
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false, httpClient: client } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find('[data-tabula-ai-triage-trigger]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-ai-triage-handoff-notice]').exists()).toBe(false)

        await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-triage-trigger]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-ai-triage-example-prompt]').exists()).toBe(false)

        await wrapper.find('[data-tabula-command-palette-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(wrapper.find('[data-tabula-command-item="ai:approval-triage"]').exists()).toBe(false)

        await wrapper.find('[data-tabula-ai-summarize-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-drawer-tab="approval_triage"]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-ai-triage-panel]').exists()).toBe(false)

        wrapper.unmount()
    })

    it('opens triage from toolbar, AI assistant bar, and command palette without firing summary request, and supports WAI-ARIA tab switching', async () => {
        const transport = createMockTransport()
        const triageRes = createTriageResponse()
        const summaryRes: AiSummaryResponse = {
            headline: 'Executive Summary',
            bullets: ['Total spend up 12%'],
            anomalies: [],
            suggested_follow_ups: [],
            based_on_row_count: 10,
            included_row_sample: true,
            cached: false,
            generated_at: '2026-12-09T01:00:00Z',
        }

        const { client, calls } = createStubHttpClient((req) => {
            if (req.url.endsWith('/ai/summarize')) {
                return { status: 200, headers: {}, data: summaryRes }
            }
            return { status: 200, headers: {}, data: triageRes }
        })

        // allow_row_sample: true tests that triage panel STILL shows strict zero-PII badge!
        const payload = createTriagePayload({
            schema: {
                ai: {
                    query: true,
                    summarize: true,
                    import_assist: false,
                    max_prompt_length: 200,
                    merge_mode: 'merge',
                    example_prompts: [],
                    allow_row_sample: true,
                    approval_triage: true,
                    approval_triage_example_prompts: ['Overdue USD over $10k'],
                },
            },
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false, httpClient: client } },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        // 1. Trigger from toolbar opens drawer directly in approval_triage mode (0 /ai/summarize calls)
        await wrapper.find('[data-tabula-ai-triage-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(calls.filter((c) => c.url.endsWith('/ai/approval-triage'))).toHaveLength(1)
        expect(calls.filter((c) => c.url.endsWith('/ai/summarize'))).toHaveLength(0)

        const triageTab = wrapper.find('[data-tabula-ai-drawer-tab="approval_triage"]')
        const summaryTab = wrapper.find('[data-tabula-ai-drawer-tab="summary"]')
        expect(triageTab.attributes('role')).toBe('tab')
        expect(triageTab.attributes('aria-selected')).toBe('true')
        expect(summaryTab.attributes('aria-selected')).toBe('false')

        const panel = wrapper.find('[data-tabula-ai-triage-panel]')
        expect(panel.exists()).toBe(true)
        expect(panel.find('[data-tabula-ai-triage-privacy-badge]').text()).toBe(
            'Actor-scoped aggregates only — zero row PII sent to AI',
        )

        // Keyboard ArrowLeft moves to summary tab and lazily loads summary
        await triageTab.trigger('keydown', { key: 'ArrowLeft' })
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(summaryTab.attributes('aria-selected')).toBe('true')
        expect(calls.filter((c) => c.url.endsWith('/ai/summarize'))).toHaveLength(1)
        expect(wrapper.find('[data-tabula-ai-privacy-badge]').text()).toBe(
            'Includes redacted sample rows',
        )

        await wrapper.find('[data-tabula-ai-summary-close]').trigger('click')
        await flushPromises()

        // 2. Trigger from AI assistant bar triage example prompt passes prompt to /ai/approval-triage
        await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const triageExample = wrapper.find('[data-tabula-ai-triage-example-prompt]')
        expect(triageExample.text()).toBe('Overdue USD over $10k')
        await triageExample.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(calls.at(-1)?.url).toBe('/tabula/test-table/ai/approval-triage')
        expect(calls.at(-1)?.body).toMatchObject({ prompt: 'Overdue USD over $10k' })
        expect(wrapper.find('[data-tabula-ai-drawer-tab="approval_triage"]').attributes('aria-selected')).toBe(
            'true',
        )

        await wrapper.find('[data-tabula-ai-summary-close]').trigger('click')
        await flushPromises()

        // 3. Command palette item opens triage
        await wrapper.find('[data-tabula-command-palette-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const cmdItem = wrapper.find('[data-tabula-command-item="ai:approval-triage"]')
        expect(cmdItem.exists()).toBe(true)
        await cmdItem.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find('[data-tabula-ai-triage-panel]').exists()).toBe(true)
        wrapper.unmount()
    })

    it('renders KPIs, callouts, chips, stages, refine force_refresh, inline undo, and feat03/feat14 handoffs', async () => {
        const transport = createMockTransport()
        const triageRes = createTriageResponse()
        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: triageRes,
        }))

        // Standalone triage without summarize enabled
        const payload = createTriagePayload({
            schema: {
                capabilities: {
                    ai_query: false,
                    ai_summarize: false,
                    ai_approval_triage: true,
                },
                ai: {
                    query: false,
                    summarize: false,
                    import_assist: false,
                    max_prompt_length: 200,
                    merge_mode: 'merge',
                    example_prompts: [],
                    allow_row_sample: false,
                    approval_triage: true,
                },
            },
        })

        const wrapper = mount(DataTable, {
            props: {
                initial: payload,
                transport,
                options: { syncUrl: false, httpClient: client },
                ui: { aiTriagePanel: 'custom-triage-panel-class' },
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-triage-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        // No tablist inside AI drawer when summarize is disabled
        const drawer = wrapper.find('[data-tabula-ai-summary-drawer]')
        expect(drawer.find('[role="tablist"]').exists()).toBe(false)
        expect(drawer.find('[data-tabula-ai-drawer-tab]').exists()).toBe(false)

        const panel = wrapper.find('[data-tabula-ai-triage-panel]')
        expect(panel.classes()).toContain('custom-triage-panel-class')
        expect(panel.find('[data-tabula-ai-triage-metric="pending_my_approval"]').text()).toContain('12')
        expect(panel.find('[data-tabula-ai-triage-metric="overdue_sla_count"]').text()).toContain('4')
        expect(panel.find('[data-tabula-ai-triage-metric="blocked_by_maker_checker_count"]').text()).toContain('3')
        expect(panel.find('[data-tabula-ai-triage-metric="already_voted_by_actor_count"]').text()).toContain('2')
        expect(panel.find('[data-tabula-ai-triage-currency-totals]').text()).toContain('$142,800.00')
        expect(panel.find('[data-tabula-ai-triage-currency-totals]').text()).toContain('€14,200.00')
        expect(panel.find('[data-tabula-ai-triage-truncated]').exists()).toBe(true)
        expect(panel.find('[data-tabula-ai-triage-threshold-bucket]').exists()).toBe(true)

        expect(panel.find('[data-tabula-ai-triage-brief]').text()).toContain(triageRes.headline)
        expect(panel.find('[data-tabula-ai-triage-callout="sla_breach"]').text()).toContain('Critical')
        expect(panel.find('[data-tabula-ai-triage-callout="maker_checker_blocked"]').text()).toContain('Info')
        expect(panel.find('[data-tabula-ai-triage-stages]').text()).toContain('Finance Review')

        // Refine submit passes force_refresh: true
        await panel.find('[data-tabula-ai-triage-focus-input]').setValue('Focus Finance')
        await panel.find('[data-tabula-ai-triage-refresh]').trigger('submit')
        await flushPromises()
        expect(calls.at(-1)?.body).toMatchObject({
            prompt: 'Focus Finance',
            force_refresh: true,
        })

        // Clicking callout's "Apply filter" button slices table and shows undo
        await panel.find('[data-tabula-ai-triage-callout-apply]').trigger('click')
        await flushPromises()

        expect(transport.getCalls.at(-1)?.state.tab).toBe('pending_my_approval')
        expect(transport.getCalls.at(-1)?.state.filters).toEqual({ approval_status: 'overdue' })
        expect(panel.find('[data-tabula-ai-triage-chip="chip_overdue_mine"]').attributes('aria-pressed')).toBe('true')
        expect(panel.find('[data-tabula-ai-triage-chip-applied]').exists()).toBe(true)

        // Undo restores prior state
        await panel.find('[data-tabula-ai-triage-undo]').trigger('click')
        await flushPromises()
        expect(transport.getCalls.at(-1)?.state.filters).toEqual({})
        expect(transport.getCalls.at(-1)?.state.tab).toBe('all')

        // Clicking feat03_filter_and_select handoff applies filter, closes drawer, announces notice, never calls /action
        await panel.find('[data-tabula-ai-triage-handoff-cta]').trigger('click')
        await flushPromises()

        expect(wrapper.find('[data-tabula-ai-summary-drawer]').exists()).toBe(false)
        expect(transport.actionCalls).toHaveLength(0)
        expect(transport.getCalls.at(-1)?.state.filters).toEqual({ approval_status: 'overdue' })
        const noticeEl = wrapper.find('[data-tabula-ai-triage-handoff-notice]')
        expect(noticeEl.attributes('role')).toBe('status')
        expect(noticeEl.attributes('aria-live')).toBe('polite')
        expect(noticeEl.text()).toContain('Review Approval')

        wrapper.unmount()
    })

    it('routes feat14_confirm_modal handoff to ai_action_propose, surfaces 403 token errors, hides handoff when null, and escapes XSS', async () => {
        const transport = createMockTransport()
        const xss = '<img src=x onerror=alert(1)><script>window.__triageXss=1</script>'
        let proposeErr: TableHttpError | null = null
        let currentTriage = createTriageResponse({
            headline: `Headline ${xss}`,
            bullets: [`Bullet ${xss}`],
            priority_callouts: [
                {
                    id: 'c_xss',
                    category: 'high_value',
                    severity: 'warning',
                    title: `Title ${xss}`,
                    detail: `Detail ${xss}`,
                    metric: xss,
                    filter_chip_id: 'chip_xss',
                },
            ],
            filter_chips: [
                {
                    id: 'chip_xss',
                    label: `Chip ${xss}`,
                    description: xss,
                    tone: 'warning',
                    estimated_count: 2,
                    merge_mode: 'merge',
                    patch: { tab: 'pending_my_approval' },
                    applied_chips: [],
                },
            ],
            handoff: {
                mode: 'feat14_confirm_modal',
                action_key: 'review_approval',
                action_label: 'Review Approval',
                scope: 'bulk',
                cta_label: 'Confirm Bulk Review…',
                eligible_count_estimate: 4,
                allows_partial_failures: false,
                maker_checker_enforced: true,
                target_query: { tab: 'pending_my_approval' },
                triage_handoff_token: 'tb_ai_trg_abc123',
            },
        })

        const { client, calls } = createStubHttpClient((req) => {
            if (req.url.endsWith('/ai/action/propose')) {
                if (proposeErr) {
                    return Promise.reject(proposeErr)
                }
                return { status: 200, headers: {}, data: { proposal_token: 'tb_ai_act_ok' } }
            }
            return { status: 200, headers: {}, data: currentTriage }
        })

        const payload = createTriagePayload({
            endpoints: {
                ai_action_propose: '/tabula/test-table/ai/action/propose',
            } as Record<string, string>,
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false, httpClient: client } },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-triage-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const panel = wrapper.find('[data-tabula-ai-triage-panel]')
        expect(panel.text()).toContain(xss)
        expect(panel.findAll('img')).toHaveLength(0)
        expect(panel.findAll('script')).toHaveLength(0)

        // 1. Token tamper error keeps drawer open and displays alert
        proposeErr = new TableHttpError({
            message: `Invalid token ${xss}`,
            status: 403,
            code: 'invalid_ai_triage_handoff_token',
            detail: xss,
        })
        await panel.find('[data-tabula-ai-triage-handoff-cta]').trigger('click')
        await flushPromises()

        expect(wrapper.find('[data-tabula-ai-summary-drawer]').exists()).toBe(true)
        const errorEl = panel.find('[data-tabula-ai-triage-error]')
        expect(errorEl.attributes('role')).toBe('alert')
        expect(errorEl.text()).toContain(xss)
        expect(errorEl.findAll('img')).toHaveLength(0)
        expect(errorEl.findAll('script')).toHaveLength(0)

        // 2. Valid handoff posts token and closes drawer cleanly
        proposeErr = null
        await panel.find('[data-tabula-ai-triage-handoff-cta]').trigger('click')
        await flushPromises()

        expect(calls.at(-1)?.url).toBe('/tabula/test-table/ai/action/propose')
        expect(calls.at(-1)?.body).toEqual({
            triage_handoff_token: 'tb_ai_trg_abc123',
            target_query: { tab: 'pending_my_approval' },
        })
        expect(wrapper.find('[data-tabula-ai-summary-drawer]').exists()).toBe(false)
        expect(transport.actionCalls).toHaveLength(0)

        // 3. Re-open with handoff: null -> handoff card omitted
        currentTriage = createTriageResponse({ handoff: null })
        await wrapper.find('[data-tabula-ai-triage-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        await wrapper.find('[data-tabula-ai-triage-refresh]').trigger('submit')
        await flushPromises()

        expect(wrapper.find('[data-tabula-ai-triage-handoff]').exists()).toBe(false)
        wrapper.unmount()
    })

    it('auto-selects approval_triage when summarize is disabled, supports RTL keyboard tabs, and renders dropped_fields & empty state', async () => {
        const transport = createMockTransport()
        const emptyTriage = createTriageResponse({
            headline: 'Your approval queue is clear.',
            bullets: [],
            priority_callouts: [],
            filter_chips: [],
            handoff: null,
            dropped_fields: ['secret_notes'],
            metrics: {
                pending_my_approval: 0,
                overdue_sla_count: 0,
                due_soon_sla_count: 0,
                due_soon_window_hours: 24,
                max_overdue_hours: null,
                oldest_pending_hours: null,
                blocked_by_maker_checker_count: 0,
                break_glass_eligible_count: 0,
                already_voted_by_actor_count: 0,
                delegated_actionable_count: 0,
                quorum_in_progress_count: 0,
                total_pending_visible: 0,
                evaluated_pending_rows: 0,
                is_truncated: false,
                amount_totals_by_currency: [],
                stage_breakdown: [],
            },
        })

        const summaryRes: AiSummaryResponse = {
            headline: 'RTL Summary',
            bullets: ['Total spend steady'],
            anomalies: [],
            suggested_follow_ups: [],
            based_on_row_count: 1,
            included_row_sample: false,
            cached: false,
            generated_at: '2026-12-09T01:00:00Z',
        }

        const { client, calls } = createStubHttpClient((req) => {
            if (req.url.endsWith('/ai/summarize')) {
                return { status: 200, headers: {}, data: summaryRes }
            }
            return {
                status: 200,
                headers: {},
                data: emptyTriage,
            }
        })

        const payloadOnlyTriage = createTriagePayload({
            schema: {
                dir: 'rtl',
                capabilities: {
                    ai_query: false,
                    ai_summarize: false,
                    ai_approval_triage: true,
                },
                ai: {
                    query: false,
                    summarize: false,
                    import_assist: false,
                    max_prompt_length: 200,
                    merge_mode: 'merge',
                    example_prompts: [],
                    allow_row_sample: false,
                    approval_triage: true,
                },
            },
        })

        let tableOnlyTriage!: ReturnType<typeof useServerTable>
        const standaloneWrapper = mount(
            {
                components: { TableAiSummaryDrawer },
                setup() {
                    tableOnlyTriage = useServerTable(payloadOnlyTriage, {
                        transport,
                        httpClient: client,
                        syncUrl: false,
                    })
                    return { tableOnlyTriage }
                },
                template: `<TableAiSummaryDrawer :table="tableOnlyTriage" :open="true" />`,
            },
            { attachTo: document.body },
        )
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(calls.filter((c) => c.url.endsWith('/ai/approval-triage'))).toHaveLength(1)
        expect(calls.filter((c) => c.url.endsWith('/ai/summarize'))).toHaveLength(0)
        expect(standaloneWrapper.find('[data-tabula-ai-triage-panel]').exists()).toBe(true)
        expect(standaloneWrapper.find('[data-tabula-ai-triage-dropped-warning]').text()).toContain(
            'secret_notes',
        )
        expect(standaloneWrapper.find('[data-tabula-ai-triage-empty]').exists()).toBe(true)
        standaloneWrapper.unmount()

        // RTL keyboard navigation (ArrowLeft moves summary -> approval_triage, Home moves back to summary)
        const rtlBothPayload = createTriagePayload({ schema: { dir: 'rtl' } })
        let rtlTable!: ReturnType<typeof useServerTable>
        const rtlWrapper = mount(
            {
                components: { TableAiSummaryDrawer },
                setup() {
                    rtlTable = useServerTable(rtlBothPayload, {
                        transport,
                        httpClient: client,
                        syncUrl: false,
                    })
                    return { rtlTable }
                },
                template: `<TableAiSummaryDrawer :table="rtlTable" :open="true" />`,
            },
            { attachTo: document.body },
        )
        await vi.dynamicImportSettled()
        await flushPromises()

        const summaryTab = rtlWrapper.find('[data-tabula-ai-drawer-tab="summary"]')
        const triageTab = rtlWrapper.find('[data-tabula-ai-drawer-tab="approval_triage"]')
        expect(summaryTab.attributes('aria-selected')).toBe('true')

        await summaryTab.trigger('keydown', { key: 'ArrowLeft' })
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(triageTab.attributes('aria-selected')).toBe('true')
        expect(rtlWrapper.find('[data-tabula-ai-triage-panel]').exists()).toBe(true)

        await triageTab.trigger('keydown', { key: 'Home' })
        await flushPromises()
        expect(summaryTab.attributes('aria-selected')).toBe('true')

        rtlWrapper.unmount()
    })
})

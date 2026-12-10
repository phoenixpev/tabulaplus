import fs from 'node:fs'
import os from 'node:os'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { flushPromises, mount } from '@vue/test-utils'
import vue from '@vitejs/plugin-vue'
import { build } from 'vite'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, nextTick } from 'vue'
import DataTable from '../../resources/js/components/DataTable.vue'
import TableAiAssistantBar from '../../resources/js/components/TableAiAssistantBar.vue'
import TableAiFormattingPreviewBanner from '../../resources/js/components/TableAiFormattingPreviewBanner.vue'
import TableAiImpactSummary from '../../resources/js/components/TableAiImpactSummary.vue'
import { TableAiImpactSummary as LazyTableAiImpactSummary } from '../../resources/js'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import { TabulaPlugin } from '../../resources/js/plugin'
import { TableHttpError } from '../../resources/js/transports/types'
import {
    createColumnSchema,
    createFilterSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import tabula from '../../resources/js/vite-plugin.mjs'
import type { FormattingEvaluatorAdapter } from '../../resources/js/types/components'
import type { TableHttpClient, TableHttpRequest, TableHttpResponse } from '../../resources/js/types/transport'
import type {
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

function createSampleRule(id = 'cf_rule_1', name = 'Low margin'): ConditionalFormattingRule {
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

function createEnabledUiPayload(overrides?: Parameters<typeof createTablePayload>[0]) {
    return createTablePayload({
        ...overrides,
        schema: {
            name: 'invoices',
            command_palette: true,
            ...(overrides?.schema ?? {}),
            capabilities: {
                batch_cell_editing: true,
                conditional_formatting: true,
                ai_query: true,
                ai_batch_edits: true,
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
            createTableRow({ _key: '1', cells: { id: 1, status: 'overdue' } }),
            createTableRow({ _key: '2', cells: { id: 2, status: 'paid' } }),
        ],
    })
}

const tempDirs: string[] = []

afterEach(() => {
    while (tempDirs.length > 0) {
        const dir = tempDirs.pop()!
        fs.rmSync(dir, { recursive: true, force: true })
    }
})

describe('aiImpactPreview UI components', () => {
    it('renders zero badge DOM when ai_dry_run_preview is absent and isolates badge from entry Vite chunk', async () => {
        const transport = createMockTransport()
        const { client } = createStubHttpClient(async (req) => {
            if (req.url.endsWith('/ai/query')) {
                const data: AiQueryProposalResponse = {
                    proposal_id: 'q1',
                    schema_hash: 'mock-schema-hash',
                    patch: { search: 'overdue' },
                    validated_state: createTablePayload().state,
                    applied_chips: [
                        { type: 'search', key: 'search', label: 'Search', value_label: 'overdue' },
                    ],
                    explanation: 'Search overdue',
                    confidence: 0.9,
                    ambiguities: [],
                    dropped_fields: [],
                    cached: false,
                }
                return { status: 200, data, headers: new Headers() }
            }
            if (req.url.endsWith('/ai/conditional-formatting')) {
                const data: AiFormattingProposalResponse = {
                    proposal_id: 'f1',
                    schema_hash: 'mock-schema-hash',
                    merge_mode: 'merge',
                    proposed_rules: [createSampleRule()],
                    explanation: 'Highlight overdue',
                    confidence: 0.9,
                    ambiguities: [],
                    dropped_rules: [],
                    cached: false,
                }
                return { status: 200, data, headers: new Headers() }
            }
            return { status: 200, data: {}, headers: new Headers() }
        })

        const disabledPayload = createEnabledUiPayload({
            schema: {
                capabilities: { ai_dry_run_preview: false },
                ai: { dry_run_preview: false },
            },
        })

        const Host = defineComponent({
            setup() {
                const table = useServerTable(disabledPayload, {
                    transport,
                    httpClient: client,
                    syncUrl: false,
                })
                return { table }
            },
            render() {
                return h('div', [
                    h(TableAiAssistantBar, { table: this.table, open: true }),
                    h(TableAiFormattingPreviewBanner, { table: this.table }),
                ])
            },
        })

        const wrapper = mount(Host)
        const vm = wrapper.vm as unknown as { table: ReturnType<typeof useServerTable> }
        await vm.table.ai.submitAiQuery('overdue')
        await vm.table.ai.submitAiFormatting('highlight overdue')
        await flushPromises()
        await nextTick()

        expect(wrapper.find('[data-tabula-ai-impact-preview]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-ai-formatting-recount]').exists()).toBe(false)
        wrapper.unmount()

        // Vite build chunk isolation check: TableAiImpactSummary must NOT be in entry chunk
        const projectRoot = fs.mkdtempSync(path.join(os.tmpdir(), 'tabula-ai-impact-vite-'))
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

        expect(entryModules.some((id) => id.endsWith('/TableAiImpactSummary.vue'))).toBe(false)
        expect(asyncModules.some((id) => id.endsWith('/TableAiImpactSummary.vue'))).toBe(true)
    }, 30_000)

    it('renders ready, redacted, timeout, unavailable, loading, and zero-match states and never blocks Apply', async () => {
        const transport = createMockTransport()
        let nextPreview: AiProposalImpactPreview = {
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
        }

        const { client } = createStubHttpClient(async (req) => {
            if (req.url.endsWith('/ai/query')) {
                const data: AiQueryProposalResponse = {
                    proposal_id: 'q1',
                    schema_hash: 'mock-schema-hash',
                    patch: { filters: { status: ['overdue'] } },
                    validated_state: createTablePayload().state,
                    applied_chips: [
                        { type: 'filter', key: 'status', label: 'Status', value_label: 'Overdue' },
                    ],
                    explanation: 'Overdue invoices',
                    confidence: 0.9,
                    ambiguities: [],
                    dropped_fields: [],
                    cached: false,
                    impact_preview: nextPreview,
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
                            column: 'status',
                            column_label: 'Status',
                            interaction: 'update',
                            current_value: 'paid',
                            proposed_value: 'overdue',
                            current_display: 'Paid',
                            proposed_display: 'Overdue',
                            _version: '1',
                        },
                    ],
                    explanation: 'Updated status',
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
            return { status: 200, data: {}, headers: new Headers() }
        })

        const payload = createEnabledUiPayload()
        const Host = defineComponent({
            setup() {
                const table = useServerTable(payload, {
                    transport,
                    httpClient: client,
                    syncUrl: false,
                })
                return { table }
            },
            render() {
                return h(TableAiAssistantBar, { table: this.table, open: true })
            },
        })

        const wrapper = mount(Host)
        const vm = wrapper.vm as unknown as { table: ReturnType<typeof useServerTable> }

        // 1. Ready with delta < 0
        await vm.table.ai.submitAiQuery('overdue')
        await flushPromises()
        let badge = wrapper.find('[data-tabula-ai-impact-preview]')
        expect(badge.exists()).toBe(true)
        expect(badge.attributes('data-tabula-ai-impact-kind')).toBe('query')
        expect(badge.attributes('data-tabula-ai-impact-status')).toBe('ready')
        expect(badge.attributes('role')).toBe('status')
        expect(badge.attributes('aria-live')).toBe('polite')
        expect(badge.classes()).toContain('tabular-nums')
        expect(badge.text()).toContain('412 rows match · 1,461 fewer than now')

        // 2. Redacted -> alert icon + protected-column copy, NO numeric text
        nextPreview = {
            ...nextPreview,
            status: 'redacted',
            matched_count: null,
            total_count: null,
            delta_vs_current: null,
            unavailable_reason: 'sensitive_predicate',
        }
        await vm.table.ai.submitAiQuery('ssn')
        await flushPromises()
        badge = wrapper.find('[data-tabula-ai-impact-preview]')
        expect(badge.attributes('data-tabula-ai-impact-status')).toBe('redacted')
        expect(badge.text()).toContain('Row count hidden: this filter targets a protected column')
        expect(/\d/.test(badge.text())).toBe(false)
        expect(badge.find('svg').exists()).toBe(true)
        expect(
            wrapper.find<HTMLButtonElement>('[data-tabula-ai-apply]').element.disabled,
        ).toBe(false)

        // 3. Timeout -> timeout copy, Apply still enabled
        nextPreview = {
            ...nextPreview,
            status: 'timeout',
            unavailable_reason: 'timeout',
        }
        await vm.table.ai.submitAiQuery('slow query')
        await flushPromises()
        badge = wrapper.find('[data-tabula-ai-impact-preview]')
        expect(badge.attributes('data-tabula-ai-impact-status')).toBe('timeout')
        expect(badge.text()).toContain('Row count skipped (query timeout)')
        expect(
            wrapper.find<HTMLButtonElement>('[data-tabula-ai-apply]').element.disabled,
        ).toBe(false)

        // 4. matched_count: 0 -> renders "0 ..." (no falsy hole)
        nextPreview = {
            ...nextPreview,
            status: 'ready',
            matched_count: 0,
            total_count: 50,
            delta_vs_current: -50,
            unavailable_reason: null,
        }
        await vm.table.ai.submitAiQuery('none')
        await flushPromises()
        badge = wrapper.find('[data-tabula-ai-impact-preview]')
        expect(badge.text()).toContain('0 rows match · 50 fewer than now')

        // 5. delta > 0 -> "more than now"
        nextPreview = {
            ...nextPreview,
            status: 'ready',
            matched_count: 100,
            total_count: 40,
            delta_vs_current: 60,
            unavailable_reason: null,
        }
        await vm.table.ai.submitAiQuery('more')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-impact-preview]').text()).toContain(
            '100 rows match · 60 more than now',
        )

        // 6. Batch-edits staged banner renders compact derived badge
        vm.table.ai.setAssistantMode('batch_edits')
        await vm.table.ai.requestAiBatchEdits('mark overdue')
        await flushPromises()
        const batchBanner = wrapper.find('[data-tabula-ai-batch-staged-banner]')
        expect(batchBanner.exists()).toBe(true)
        const batchBadge = batchBanner.find('[data-tabula-ai-impact-preview]')
        expect(batchBadge.exists()).toBe(true)
        expect(batchBadge.attributes('data-tabula-ai-impact-kind')).toBe('batch_edits')
        expect(batchBadge.text()).toContain('12 rows match · 388 fewer than now')

        wrapper.unmount()
    })

    it('renders formatting aggregate badge, handles Count all rows loading/truncated/redacted without duplicate aria-live', async () => {
        const transport = createMockTransport()
        const rule1 = createSampleRule('cf_rule_1', 'Overdue')
        const rows = Array.from({ length: 25 }, (_, i) =>
            createTableRow({
                _key: String(i + 1),
                cells: { id: i + 1, status: i < 12 ? 'overdue' : 'paid' },
            }),
        )
        const evaluator: FormattingEvaluatorAdapter = {
            evaluateFormattingForRows: (inputRows) =>
                new Map(
                    inputRows
                        .filter((r) => r.cells['status'] === 'overdue')
                        .map((r) => [r._key, { row: null, cells: new Map() }]),
                ),
            countRuleMatches: (inputRows) =>
                inputRows.filter((r) => r.cells['status'] === 'overdue').length,
        }

        let pendingImpactDeferred: ReturnType<typeof createAbortablePromise<TableHttpResponse>> | null = null

        const { client, calls } = createStubHttpClient(async (req) => {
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
                pendingImpactDeferred = createAbortablePromise(req.signal)
                return pendingImpactDeferred.promise
            }
            throw new Error(`Unexpected: ${req.url}`)
        })

        const payload = createEnabledUiPayload({ rows })
        const Host = defineComponent({
            setup() {
                const table = useServerTable(payload, {
                    transport,
                    httpClient: client,
                    syncUrl: false,
                    formattingEvaluator: evaluator,
                })
                return { table }
            },
            render() {
                return h(TableAiFormattingPreviewBanner, { table: this.table })
            },
        })

        const wrapper = mount(Host)
        const vm = wrapper.vm as unknown as { table: ReturnType<typeof useServerTable> }
        await vm.table.ai.submitAiFormatting('highlight overdue')
        await flushPromises()

        // Client aggregate badge: 12 of 25 rows match (delta_vs_current === null)
        let badges = wrapper.findAll('[data-tabula-ai-impact-preview]')
        expect(badges).toHaveLength(1)
        expect(badges[0]?.text()).toContain('12 of 25 rows match')

        // Recount button is visible when capabilities.ai_dry_run_preview === true
        const recountBtn = wrapper.find('[data-tabula-ai-formatting-recount]')
        expect(recountBtn.exists()).toBe(true)

        // Click Count all rows -> shows loading state on the same persistent badge element
        const initialBadgeEl = badges[0]?.element
        await recountBtn.trigger('click')
        await nextTick()
        badges = wrapper.findAll('[data-tabula-ai-impact-preview]')
        expect(badges).toHaveLength(1)
        expect(badges[0]?.element).toBe(initialBadgeEl)
        expect(badges[0]?.attributes('data-tabula-ai-impact-status')).toBe('loading')
        expect(badges[0]?.text()).toContain('Counting rows…')

        // Resolve with truncated ready response
        expect(pendingImpactDeferred).not.toBeNull()
        pendingImpactDeferred!.resolve({
            status: 200,
            data: {
                impact_preview: {
                    kind: 'conditional_formatting',
                    status: 'ready',
                    matched_count: 87,
                    total_count: 5000,
                    delta_vs_current: -4913,
                    per_rule_counts: [{ key: 'cf_rule_1', label: 'Overdue', matched: 87, total: 5000 }],
                    affected_column_summary: [],
                    truncated: true,
                    unavailable_reason: null,
                    computed_at: '2026-12-10T09:16:44Z',
                    cached: false,
                },
            } satisfies AiImpactPreviewResponse,
            headers: new Headers(),
        })
        await flushPromises()

        badges = wrapper.findAll('[data-tabula-ai-impact-preview]')
        expect(badges).toHaveLength(1)
        expect(badges[0]?.element).toBe(initialBadgeEl)
        expect(badges[0]?.attributes('data-tabula-ai-impact-truncated')).toBe('true')
        const truncatedNote = badges[0]!.find('[data-tabula-ai-impact-truncated-note]')
        expect(truncatedNote.text()).toContain('Counted the first 5,000 rows')
        expect(truncatedNote.classes()).not.toContain('opacity-80')

        // Trigger recount again and resolve with redacted -> redacted badge + client aggregate stays visible, no duplicate aria-live
        await recountBtn.trigger('click')
        await nextTick()
        pendingImpactDeferred!.resolve({
            status: 200,
            data: {
                impact_preview: {
                    kind: 'conditional_formatting',
                    status: 'redacted',
                    matched_count: null,
                    total_count: null,
                    delta_vs_current: null,
                    per_rule_counts: [],
                    affected_column_summary: [],
                    truncated: false,
                    unavailable_reason: 'sensitive_predicate',
                    computed_at: '2026-12-10T09:16:50Z',
                    cached: false,
                },
            } satisfies AiImpactPreviewResponse,
            headers: new Headers(),
        })
        await flushPromises()

        badges = wrapper.findAll('[data-tabula-ai-impact-preview]')
        expect(badges).toHaveLength(2)
        expect(badges[0]?.attributes('data-tabula-ai-impact-status')).toBe('redacted')
        expect(badges[1]?.text()).toContain('12 of 25 rows match')
        expect(wrapper.findAll('[data-tabula-ai-impact-preview][aria-live="polite"]')).toHaveLength(1)

        // Trigger recount again and reject with HTTP error -> visible unavailable fallback feedback
        await recountBtn.trigger('click')
        await nextTick()
        pendingImpactDeferred!.reject(new TableHttpError({ message: 'HTTP 500', status: 500 }))
        await flushPromises()

        badges = wrapper.findAll('[data-tabula-ai-impact-preview]')
        expect(badges).toHaveLength(1)
        expect(badges[0]?.element).toBe(initialBadgeEl)
        expect(badges[0]?.attributes('data-tabula-ai-impact-status')).toBe('unavailable')
        expect(badges[0]?.text()).toContain('Row count unavailable')

        // Excluding all proposed rules disables Count all rows even if existing rules remain in merge mode
        await wrapper.find('[data-tabula-ai-formatting-rule-chip="cf_rule_1"]').trigger('click')
        await nextTick()
        expect(
            wrapper.find<HTMLButtonElement>('[data-tabula-ai-formatting-recount]').element.disabled,
        ).toBe(true)

        expect(calls.filter((c) => c.url.endsWith('/ai/impact-preview'))).toHaveLength(3)

        wrapper.unmount()
    })

    it('formats RTL / localized numbers inside <bdi> with tabular-nums and zero <div> inside badge', () => {
        const numberSpy = vi.fn((val: number | string | null | undefined, ctx: { locale: string }) =>
            new Intl.NumberFormat(ctx.locale).format(Number(val)),
        )
        const rtlPayload = createEnabledUiPayload({
            schema: {
                dir: 'rtl',
                locale: 'ar',
            },
        })
        const preview: AiProposalImpactPreview = {
            kind: 'query',
            status: 'ready',
            matched_count: 1200,
            total_count: 1500,
            delta_vs_current: -300,
            per_rule_counts: [],
            affected_column_summary: [],
            truncated: false,
            unavailable_reason: null,
            computed_at: '2026-12-10T09:14:02Z',
            cached: false,
        }

        const Host = defineComponent({
            render() {
                return h('p', { dir: 'rtl' }, [
                    h(TableAiImpactSummary, {
                        preview,
                        schema: rtlPayload.schema,
                    }),
                ])
            },
        })

        const wrapper = mount(Host, {
            global: {
                plugins: [
                    [
                        TabulaPlugin,
                        {
                            formatters: {
                                number: numberSpy,
                            },
                        },
                    ],
                ],
            },
        })

        const badge = wrapper.find('[data-tabula-ai-impact-preview]')
        expect(badge.exists()).toBe(true)
        expect(badge.element.tagName).toBe('SPAN')
        expect(badge.classes()).toContain('tabular-nums')
        expect(badge.classes()).toContain('max-w-full')
        expect(badge.classes()).toContain('flex-wrap')
        expect(badge.classes()).toContain('border-emerald-300')
        expect(badge.classes()).not.toContain('border-tabula-border')
        expect(badge.classes()).not.toContain('text-tabula-muted')
        expect(badge.find('div').exists()).toBe(false)
        expect(badge.find('bdi').exists()).toBe(true)
        expect(badge.find('bdi').attributes('dir')).toBe('auto')
        expect(numberSpy).toHaveBeenCalledWith(1200, expect.objectContaining({ locale: 'ar' }))
        expect(numberSpy).toHaveBeenCalledWith(300, expect.objectContaining({ locale: 'ar' }))
        expect(LazyTableAiImpactSummary).toBeDefined()

        // Also verify DataTable renders cleanly without errors when dryRunPreview is off
        const dtWrapper = mount(DataTable, {
            props: {
                initial: createTablePayload(),
                transport: createMockTransport(),
                options: { syncUrl: false },
            },
        })
        expect(dtWrapper.find('[data-tabula-ai-impact-preview]').exists()).toBe(false)
        dtWrapper.unmount()
        wrapper.unmount()
    })
})

import fs from 'node:fs'
import os from 'node:os'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { flushPromises, mount } from '@vue/test-utils'
import vue from '@vitejs/plugin-vue'
import { build } from 'vite'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, h, type EffectScope } from 'vue'
import DataTable from '../../resources/js/components/DataTable.vue'
import TableAiActionConfirmModal from '../../resources/js/components/TableAiActionConfirmModal.vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import { TabulaPlugin } from '../../resources/js/plugin'
import {
    TableHttpError,
    createColumnSchema,
    createFilterSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import { createFetchTransport } from '../../resources/js/transports/fetchTransport'
import type { ActionFieldSchema, ActionSchema } from '../../resources/js/types/schema'
import type {
    TableHttpClient,
    TableHttpRequest,
    TableHttpResponse,
} from '../../resources/js/types/transport'
import type {
    AiActionAffectedRow,
    AiActionItemsResponse,
    AiActionProposalResponse,
    BulkActionStatusResponse,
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

function createSampleFunctionAction(
    key: string,
    overrides: Partial<Extract<ActionSchema, { type: 'function' }>> = {},
): Extract<ActionSchema, { type: 'function' }> {
    return {
        key,
        label: overrides.label ?? key,
        type: 'function',
        icon: overrides.icon ?? null,
        variant: overrides.variant ?? 'default',
        confirm: overrides.confirm ?? null,
        fields: overrides.fields ?? [],
        route: null,
        frontend: null,
        ...(overrides.ai_callable !== undefined ? { ai_callable: overrides.ai_callable } : {}),
        ...(overrides.bulk_edit !== undefined ? { bulk_edit: overrides.bulk_edit } : {}),
        ...(overrides.max_records !== undefined ? { max_records: overrides.max_records } : {}),
    }
}

function createAiActionTablePayload(overrides?: Parameters<typeof createTablePayload>[0]) {
    const schemaOverrides = overrides?.schema
    return createTablePayload({
        endpoints: {
            get: '/tables/orders/data',
            action: '/tables/orders/action',
            ai_action_propose: '/tables/orders/ai/action/propose',
            ai_action_items: '/tables/orders/ai/action/items',
            ...(overrides?.endpoints ?? {}),
        },
        schema: {
            name: 'orders',
            command_palette: true,
            bulk_actions: schemaOverrides?.bulk_actions ?? [
                createSampleFunctionAction('bulk_refund', {
                    label: 'Issue Refund',
                    ai_callable: true,
                }),
            ],
            ...(schemaOverrides ?? {}),
            capabilities: {
                row_selection: true,
                select_all_matching: true,
                keyboard_navigation: true,
                precognition: true,
                ai_query: true,
                ai_actions: true,
                ai_bulk_actions: true,
                ...(schemaOverrides?.capabilities ?? {}),
            },
            ai: {
                query: true,
                summarize: false,
                import_assist: false,
                actions: true,
                bulk_actions: true,
                require_typed_confirm_for_danger: true,
                max_prompt_length: 500,
                merge_mode: 'merge',
                example_prompts: ['Refund unpaid orders over 60 days'],
                allow_row_sample: false,
                ...(schemaOverrides?.ai ?? {}),
            },
            selection: {
                enabled: true,
                select_all_matching: true,
                ...(schemaOverrides?.selection ?? {}),
            },
        },
        columns: overrides?.columns ?? [
            createColumnSchema({ key: 'id', label: 'ID', sortable: true }),
            createColumnSchema({ key: 'order_number', label: 'Order #', searchable: true }),
            createColumnSchema({ key: 'customer', label: 'Customer', searchable: true }),
            createColumnSchema({ key: 'status', label: 'Status' }),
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
            createTableRow({
                _key: 'tb1_row1',
                cells: { id: 1, order_number: 'ORD-101', customer: 'Acme Ltd', status: 'unpaid' },
            }),
            createTableRow({
                _key: 'tb1_row2',
                cells: { id: 2, order_number: 'ORD-102', customer: 'Beta Co', status: 'unpaid' },
            }),
            createTableRow({
                _key: 'tb1_row3',
                cells: { id: 3, order_number: 'ORD-103', customer: 'Gamma LLC', status: 'paid' },
            }),
        ],
        ...(overrides?.state !== undefined ? { state: overrides.state } : {}),
        ...(overrides?.meta !== undefined ? { meta: overrides.meta } : {}),
    })
}

function createSampleProposal(
    overrides: Partial<AiActionProposalResponse> = {},
): AiActionProposalResponse {
    const defaultRows: readonly AiActionAffectedRow[] = [
        { _key: 'tb1_row1', cells: { order_number: 'ORD-101', customer: 'Acme Ltd', status: 'unpaid' } },
        { _key: 'tb1_row2', cells: { order_number: 'ORD-102', customer: 'Beta Co', status: 'unpaid' } },
    ]
    return {
        proposal_id: 'prop_01',
        action_key: 'bulk_refund',
        action_label: 'Issue Refund',
        action_description: 'Refund matching unpaid orders.',
        action_variant: 'default',
        scope: 'bulk',
        is_bulk_edit: false,
        fields: [],
        confirm: null,
        target_mode: 'query',
        selection_mode: 'matching',
        explanation: 'Proposing Issue Refund on 2 overdue unpaid orders.',
        confidence: 0.94,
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
        eligible_count: 2,
        skipped_count: 0,
        skipped_reasons: [],
        impacts: [],
        warnings: [],
        blockers: [],
        affected_items: {
            columns: [
                { key: 'order_number', label: 'Order #' },
                { key: 'customer', label: 'Customer' },
                { key: 'status', label: 'Status' },
            ],
            rows: defaultRows,
            meta: {
                page: 1,
                per_page: 25,
                total: 2,
                last_page: 1,
                search: '',
                has_more: false,
            },
        },
        ai_action_token: 'tb_ai_act_tok1',
        impact_token: null,
        expires_at: '2026-12-09T02:00:00Z',
        state_hash: 'hash_01',
        ...overrides,
    }
}

describe('FEAT-14: AI Confirmed Row & Bulk Actions Frontend', () => {
    const activeScopes: EffectScope[] = []
    const tempDirs: string[] = []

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
        vi.useRealTimers()
        vi.restoreAllMocks()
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

    it('keeps AI action capabilities opt-in and preserves mode-switch separation across UI surfaces', async () => {
        const transport = createMockTransport()

        // 1. Default payload -> everything opt-out
        const disabledPayload = createTablePayload({
            schema: { name: 'plain', command_palette: true },
        })
        expect(disabledPayload.schema.capabilities.ai_actions).toBe(false)
        expect(disabledPayload.schema.capabilities.ai_bulk_actions).toBe(false)
        expect(disabledPayload.endpoints.ai_action_propose).toBeNull()
        expect(disabledPayload.endpoints.ai_action_items).toBeNull()

        const disabledWrapper = mount(DataTable, {
            props: { initial: disabledPayload, transport, options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(disabledWrapper.find('[data-tabula-ai-query-trigger]').exists()).toBe(false)
        expect(disabledWrapper.find('[data-tabula-ai-assistant-bar]').exists()).toBe(false)
        expect(disabledWrapper.find('[data-tabula-ai-action-modal]').exists()).toBe(false)
        await disabledWrapper.find('[data-tabula-command-palette-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(disabledWrapper.find('[data-tabula-command-item="ai:action"]').exists()).toBe(false)
        disabledWrapper.unmount()

        // 2. Query-only payload -> NO mode-switch markup rendered
        const queryOnlyPayload = createAiActionTablePayload({
            schema: {
                capabilities: { ai_query: true, ai_actions: false, ai_bulk_actions: false },
                ai: {
                    query: true,
                    summarize: false,
                    import_assist: false,
                    actions: false,
                    bulk_actions: false,
                    require_typed_confirm_for_danger: true,
                    max_prompt_length: 200,
                    merge_mode: 'merge',
                    example_prompts: [],
                    allow_row_sample: false,
                },
            },
        })
        const queryOnlyWrapper = mount(DataTable, {
            props: { initial: queryOnlyPayload, transport, options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await queryOnlyWrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(queryOnlyWrapper.find('[data-tabula-ai-assistant-bar]').exists()).toBe(true)
        expect(queryOnlyWrapper.find('[data-tabula-ai-mode="query"]').exists()).toBe(false)
        expect(queryOnlyWrapper.find('[data-tabula-ai-mode="action"]').exists()).toBe(false)
        queryOnlyWrapper.unmount()

        // 3. Action-only payload (query disabled) -> opens directly in action mode without toggle
        transport.setAiProposeActionHandler(() => createSampleProposal())
        const actionOnlyPayload = createAiActionTablePayload({
            schema: {
                capabilities: { ai_query: false, ai_actions: true, ai_bulk_actions: true },
                ai: {
                    query: false,
                    summarize: false,
                    import_assist: false,
                    actions: true,
                    bulk_actions: true,
                    require_typed_confirm_for_danger: true,
                    max_prompt_length: 200,
                    merge_mode: 'merge',
                    example_prompts: [],
                    allow_row_sample: false,
                },
            },
        })
        const actionOnlyWrapper = mount(DataTable, {
            props: { initial: actionOnlyPayload, transport, options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        const trigger = actionOnlyWrapper.find('[data-tabula-ai-query-trigger]')
        expect(trigger.exists()).toBe(true)
        expect(trigger.text()).toContain('AI Actions')
        await trigger.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(actionOnlyWrapper.find('[data-tabula-ai-mode="query"]').exists()).toBe(false)
        await actionOnlyWrapper.find('[data-tabula-ai-prompt-input]').setValue('refund overdue')
        await actionOnlyWrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(transport.aiProposeActionCalls).toHaveLength(1)
        expect(transport.actionCalls).toHaveLength(0)
        expect(actionOnlyWrapper.find('[data-tabula-ai-action-modal]').exists()).toBe(true)
        actionOnlyWrapper.unmount()

        // 4. Both query & bulk actions enabled -> segmented toggle, bulk bar trigger, and command palette trigger
        transport.resetCalls()
        const dualWrapper = mount(DataTable, {
            props: { initial: createAiActionTablePayload(), transport, options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        // Select row 1 -> TableBulkBar exposes [data-tabula-bulk-ai-action]
        await dualWrapper.find('tbody input[type="checkbox"]').setValue(true)
        await flushPromises()
        const bulkAiBtn = dualWrapper.find('[data-tabula-bulk-ai-action]')
        expect(bulkAiBtn.exists()).toBe(true)
        await bulkAiBtn.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const actionModeBtn = dualWrapper.find('[data-tabula-ai-mode="action"]')
        expect(actionModeBtn.exists()).toBe(true)
        expect(actionModeBtn.attributes('aria-selected')).toBe('true')
        const includeSel = dualWrapper.find<HTMLInputElement>('[data-tabula-ai-include-selection]')
        expect(includeSel.exists()).toBe(true)
        expect(includeSel.element.checked).toBe(true)

        // Close bar and open via Command Palette
        await dualWrapper.find('[data-tabula-ai-close]').trigger('click')
        await flushPromises()
        await dualWrapper.find('[data-tabula-command-palette-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const cmdItem = dualWrapper.find('[data-tabula-command-item="ai:action"]')
        expect(cmdItem.exists()).toBe(true)
        await cmdItem.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(dualWrapper.find('[data-tabula-ai-mode="action"]').attributes('aria-selected')).toBe(
            'true',
        )

        dualWrapper.unmount()
    })

    it('splits TableAiActionConfirmModal out of the initial entry chunk and excludes .vue from @tabula/headless', async () => {
        const projectRoot = fs.mkdtempSync(path.join(os.tmpdir(), 'tabula-ai-action-vite-'))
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
        const entryModules: readonly string[] = entryChunk?.moduleIds ?? []
        const asyncModules: readonly string[] = chunks
            .filter((c) => !c.isEntry)
            .flatMap((c) => c.moduleIds)

        expect(entryModules.some((id) => id.endsWith('/TableAiActionConfirmModal.vue'))).toBe(false)
        expect(asyncModules.some((id) => id.endsWith('/TableAiActionConfirmModal.vue'))).toBe(true)

        const headlessEntry = path.join(projectRoot, 'headless-entry.ts')
        fs.writeFileSync(
            headlessEntry,
            `import { useServerTable } from '@tabula/headless'\nexport { useServerTable }\n`,
            'utf8',
        )
        const headlessResult = await build({
            root: projectRoot,
            logLevel: 'silent',
            plugins: [tabula({ hasTanStackQuery: false }), vue()],
            build: {
                write: false,
                minify: true,
                rollupOptions: { input: headlessEntry },
            },
        })
        const headlessChunks = (Array.isArray(headlessResult) ? headlessResult : [headlessResult])
            .flatMap((item) => ('output' in item ? item.output : []))
            .filter((chunk): chunk is Extract<typeof chunk, { type: 'chunk' }> => chunk.type === 'chunk')
        const headlessModules = headlessChunks.flatMap((c) => c.moduleIds)
        expect(headlessModules.some((id) => id.endsWith('.vue'))).toBe(false)
        expect(headlessModules.some((id) => id.includes('TableAiActionConfirmModal'))).toBe(false)
    }, 30_000)

    it('sends propose and items without Idempotency-Key and commit with Idempotency-Key via HTTP transport', async () => {
        const proposal = createSampleProposal()
        const itemsRes: AiActionItemsResponse = {
            affected_items: {
                ...proposal.affected_items,
                meta: { ...proposal.affected_items.meta, page: 2, last_page: 2 },
            },
        }

        const payload = createAiActionTablePayload()
        const { client, calls } = createStubHttpClient((req) => {
            if (req.method === 'GET') {
                return {
                    status: 200,
                    headers: {},
                    data: {
                        contract_version: 1,
                        schema_hash: payload.schema_hash,
                        schema: null,
                        data: payload.data,
                        meta: payload.meta,
                        dynamic: payload.dynamic,
                        summaries: payload.summaries,
                        groups: payload.groups,
                        charts: payload.charts,
                        state: payload.state,
                        endpoints: payload.endpoints,
                    },
                }
            }
            if (req.url.endsWith('/ai/action/propose')) {
                return { status: 200, headers: {}, data: proposal }
            }
            if (req.url.endsWith('/ai/action/items')) {
                return { status: 200, headers: {}, data: itemsRes }
            }
            return {
                status: 200,
                headers: {},
                data: {
                    ok: true,
                    status: 'success',
                    message: 'Done',
                    refresh: 'table',
                    clear_selection: true,
                    redirect: null,
                    download: null,
                    undo: null,
                    row: null,
                    meta: {},
                },
            }
        })

        const transport = createFetchTransport({ httpClient: client })
        const { table } = createScopedTable(payload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        await table.ai.proposeAiAction('refund unpaid')
        expect(calls).toHaveLength(1)
        const proposeReq = calls[0]!
        expect(proposeReq.url).toBe('/tables/orders/ai/action/propose')
        expect(proposeReq.method).toBe('POST')
        expect(proposeReq.idempotencyKey).toBeUndefined()

        await table.ai.fetchAiActionItemsPage(2, { search: 'Acme' })
        expect(calls).toHaveLength(2)
        const itemsReq = calls[1]!
        expect(itemsReq.url).toBe('/tables/orders/ai/action/items')
        expect(itemsReq.method).toBe('POST')
        expect(itemsReq.idempotencyKey).toBeUndefined()

        await table.ai.confirmAiAction()
        const actionCalls = calls.filter((c) => c.url === '/tables/orders/action')
        expect(actionCalls).toHaveLength(1)
        const commitReq = actionCalls[0]!
        expect(commitReq.url).toBe('/tables/orders/action')
        expect(commitReq.method).toBe('POST')
        expect(typeof commitReq.idempotencyKey).toBe('string')
        expect((commitReq.idempotencyKey ?? '').length).toBeGreaterThan(8)
    })

    it('renders modal sections, editable pre-filled fields, BulkEdit checkboxes, Precognition validation, and debounced input-dependent refresh', async () => {
        vi.useFakeTimers()

        const transport = createMockTransport()
        const fields: readonly ActionFieldSchema[] = [
            {
                name: 'reason',
                label: 'Reason',
                type: 'text',
                required: true,
                placeholder: 'Enter reason',
                default: '',
                options: [],
            },
            {
                name: 'status',
                label: 'New Status',
                type: 'select',
                required: false,
                placeholder: 'Choose status',
                default: null,
                options: [
                    { value: 'refunded', label: 'Refunded' },
                    { value: 'pending', label: 'Pending Review' },
                ],
            },
        ]

        const initialProposal = createSampleProposal({
            is_bulk_edit: true,
            fields,
            input_values: { reason: '', status: 'refunded' },
            checked_fields: ['status'],
            has_input_dependent_rules: true,
            will_queue: true,
            skipped_count: 1,
            skipped_reasons: [{ code: 'ineligible', label: 'Already refunded', count: 1 }],
            impacts: [
                {
                    key: 'refund_total',
                    label: 'Total Refund',
                    value: 12500,
                    format: 'money',
                    currency: 'USD',
                    in_cents: true,
                    tone: 'warning',
                },
                {
                    key: 'pct',
                    label: 'Share',
                    value: 50,
                    format: 'percent',
                    tone: 'info',
                },
            ],
            warnings: [{ code: 'w1', message: 'Check ledger balance.' }],
            ambiguities: ['Multiple currencies matched.'],
            dropped_fields: ['internal_flag'],
        })

        transport.setAiProposeActionHandler(() => initialProposal)
        transport.setAiActionItemsHandler((call) => ({
            affected_items: initialProposal.affected_items,
            ai_action_token: 'tb_ai_act_refreshed_input',
            impact_token: 'imp_tok_2',
            impacts: [
                {
                    key: 'refund_total',
                    label: 'Total Refund',
                    value: 9900,
                    format: 'money',
                    currency: 'USD',
                    in_cents: true,
                    tone: 'neutral',
                },
            ],
            warnings: [],
            blockers: [],
            can_execute: call.payload.refresh ? true : undefined,
        }))

        let precogAttempt = 0
        transport.setActionHandler((call) => {
            if (call.options?.precognition) {
                precogAttempt++
                if (precogAttempt === 1) {
                    throw new TableHttpError({
                        message: 'Validation error',
                        status: 422,
                        code: 'validation_failed',
                        errors: { 'input.fields.reason': ['Reason is too short.'] },
                    })
                }
                return {
                    ok: true,
                    status: 'success',
                    message: null,
                    refresh: 'none',
                    clear_selection: false,
                    redirect: null,
                    download: null,
                    undo: null,
                    row: null,
                    meta: {},
                }
            }
            return {
                mode: 'queued',
                batch_id: 'batch_99',
                status: 'pending',
                total_rows: 2,
                poll_interval_ms: 1000,
                status_url: '/tables/orders/actions/batches/batch_99',
            }
        })

        transport.setActionStatusHandler((): BulkActionStatusResponse => ({
            batch_id: 'batch_99',
            status: 'completed',
            total_rows: 2,
            processed_rows: 2,
            message: 'Completed 2 updates',
            error: null,
        }))

        const payload = createAiActionTablePayload()
        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
            global: {
                plugins: [TabulaPlugin],
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-mode="action"]').trigger('click')
        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('mark status refunded')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(transport.aiProposeActionCalls).toHaveLength(1)
        expect(transport.actionCalls).toHaveLength(0)

        const modal = wrapper.find('[data-tabula-ai-action-modal]')
        expect(modal.exists()).toBe(true)
        expect(wrapper.find('[data-tabula-ai-action-badge]').text()).toBe(
            'AI Proposed — Review Required',
        )
        expect(wrapper.find('[data-tabula-ai-action-queued-badge]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-ai-action-skipped-kpi]').text()).toContain('Skipped 1')
        expect(wrapper.find('[data-tabula-ai-action-impact="refund_total"]').text()).toContain(
            '$125.00',
        )
        expect(wrapper.find('[data-tabula-ai-action-impact="pct"]').text()).toContain('50%')
        expect(wrapper.find('[data-tabula-ai-action-warnings]').text()).toContain(
            'Check ledger balance.',
        )
        expect(wrapper.find('[data-tabula-ai-action-explanation]').text()).toContain(
            'internal_flag',
        )

        // Reason checkbox starts unchecked (not in checked_fields) -> Confirm stays enabled until reason is checked;
        // once checked with empty value -> Confirm disables.
        const reasonSection = wrapper.find('[data-tabula-ai-action-field="reason"]')
        const reasonToggle = reasonSection.find<HTMLInputElement>('input[type="checkbox"]')
        expect(reasonToggle.element.checked).toBe(false)

        await reasonToggle.setValue(true)
        await flushPromises()
        const confirmBtn = wrapper.find<HTMLButtonElement>('[data-tabula-ai-action-confirm]')
        expect(confirmBtn.element.disabled).toBe(true)

        // Blur empty reason input -> Precognition returns 422 inline field error under input.fields.reason
        const reasonInput = reasonSection.find<HTMLInputElement>('#tabula-ai-action-field-reason')
        await reasonInput.setValue('abc')
        await reasonInput.trigger('blur')
        await flushPromises()

        expect(transport.actionCalls.at(-1)?.options?.precognition?.validateOnly).toEqual([
            'input.fields.reason',
        ])
        expect(reasonSection.find('[role="alert"]').text()).toBe('Reason is too short.')
        expect(confirmBtn.element.disabled).toBe(true)

        // Fix value -> clears field error immediately & schedules 300ms input-dependent refresh
        await reasonInput.setValue('Customer requested full cancellation refund')
        await flushPromises()
        expect(reasonSection.find('[role="alert"]').exists()).toBe(false)
        expect(transport.aiActionItemsCalls).toHaveLength(0)

        await vi.advanceTimersByTimeAsync(300)
        await flushPromises()
        expect(transport.aiActionItemsCalls).toHaveLength(1)
        expect(transport.aiActionItemsCalls[0]?.payload.refresh).toBe(true)
        expect(transport.aiActionItemsCalls[0]?.payload.input).toEqual({
            fields: {
                reason: 'Customer requested full cancellation refund',
                status: 'refunded',
            },
        })
        expect(wrapper.find('[data-tabula-ai-action-impact="refund_total"]').text()).toContain(
            '$99.00',
        )

        // Re-blur passes Precognition, then clicking Confirm dispatches real POST /action
        await reasonInput.trigger('blur')
        await flushPromises()
        expect(confirmBtn.element.disabled).toBe(false)

        await confirmBtn.trigger('click')
        await flushPromises()

        const finalCommit = transport.actionCalls.at(-1)
        expect(finalCommit?.options?.precognition).toBeUndefined()
        expect(finalCommit?.options?.idempotencyKey).toBeTruthy()
        expect(finalCommit?.payload).toMatchObject({
            scope: 'bulk',
            action: 'bulk_refund',
            ai_action_token: 'tb_ai_act_refreshed_input',
            input: {
                fields: {
                    reason: 'Customer requested full cancellation refund',
                    status: 'refunded',
                },
            },
        })
        expect(wrapper.find('[data-tabula-ai-action-modal]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-bulk-batch]').exists()).toBe(true)

        wrapper.unmount()
    })

    it('supports cross-page affected items pagination, 250ms search, per-page changes, multi-page deselections, and row radio selection', async () => {
        vi.useFakeTimers()

        const transport = createMockTransport()
        const page1Rows: readonly AiActionAffectedRow[] = [
            { _key: 'tb1_1', cells: { order_number: 'ORD-001', customer: 'Alice', status: 'unpaid' } },
            { _key: 'tb1_2', cells: { order_number: 'ORD-002', customer: 'Bob', status: 'unpaid' } },
        ]
        const page2Rows: readonly AiActionAffectedRow[] = [
            { _key: 'tb1_3', cells: { order_number: 'ORD-003', customer: 'Charlie', status: 'unpaid' } },
            { _key: 'tb1_4', cells: { order_number: 'ORD-004', customer: 'Dana', status: 'unpaid' } },
        ]

        const bulkProposal = createSampleProposal({
            eligible_count: 4,
            affected_items: {
                columns: [
                    { key: 'order_number', label: 'Order #' },
                    { key: 'customer', label: 'Customer' },
                    { key: 'status', label: 'Status' },
                ],
                rows: page1Rows,
                meta: {
                    page: 1,
                    per_page: 25,
                    total: 4,
                    last_page: 2,
                    search: '',
                    has_more: true,
                },
            },
        })

        transport.setAiProposeActionHandler(() => bulkProposal)
        transport.setAiActionItemsHandler((call) => {
            const p = call.payload.page ?? 1
            const q = call.payload.search ?? ''
            const rows =
                q === 'Dana'
                    ? [page2Rows[1]!]
                    : p === 2
                      ? page2Rows
                      : page1Rows
            return {
                affected_items: {
                    columns: bulkProposal.affected_items.columns,
                    rows,
                    meta: {
                        page: p,
                        per_page: call.payload.per_page ?? 25,
                        total: q === 'Dana' ? 1 : 4,
                        last_page: q === 'Dana' ? 1 : 2,
                        search: q,
                        has_more: p < 2 && q === '',
                    },
                },
            }
        })
        transport.setActionHandler(() => ({
            ok: true,
            status: 'success',
            message: 'Refunded 2 rows',
            refresh: 'table',
            clear_selection: true,
            redirect: null,
            download: null,
            undo: null,
            row: null,
            meta: {},
        }))

        const payload = createAiActionTablePayload()
        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        await wrapper.find('[data-tabula-ai-mode="action"]').trigger('click')
        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('refund unpaid')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await vi.dynamicImportSettled()
        await flushPromises()

        // Deselect tb1_1 on Page 1
        await wrapper
            .find('[data-tabula-ai-affected-row="tb1_1"] input[type="checkbox"]')
            .setValue(false)
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-action-deselected-count]').text()).toBe('1 deselected')

        // Paginate to Page 2
        await wrapper.find('[data-tabula-ai-action-next-page]').trigger('click')
        await flushPromises()
        expect(transport.aiActionItemsCalls[0]?.payload).toMatchObject({
            ai_action_token: 'tb_ai_act_tok1',
            page: 2,
            per_page: 25,
            search: '',
        })
        expect(wrapper.find('[data-tabula-ai-affected-row="tb1_3"]').exists()).toBe(true)

        // Deselect Page 2 entirely (2 rows) -> total 3 excluded across pages!
        await wrapper.find('[data-tabula-ai-action-deselect-page]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-action-deselected-count]').text()).toBe('3 deselected')

        // Re-select Page 2 via Select page -> keeps Page 1 exclusion (1 deselected)
        await wrapper.find('[data-tabula-ai-action-select-page]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-action-deselected-count]').text()).toBe('1 deselected')

        // Per-page selector changes per_page to 50
        await wrapper.find('[data-tabula-ai-action-per-page]').setValue('50')
        await flushPromises()
        expect(transport.aiActionItemsCalls.at(-1)?.payload.per_page).toBe(50)

        // Reset exclusions restores 0 excluded, then search debounces at 250ms
        await wrapper.find('[data-tabula-ai-action-reset-deselections]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-action-deselected-count]').exists()).toBe(false)

        await wrapper.find('[data-tabula-ai-action-items-search]').setValue('Dana')
        expect(transport.aiActionItemsCalls).toHaveLength(2)
        await vi.advanceTimersByTimeAsync(250)
        await flushPromises()
        expect(transport.aiActionItemsCalls.at(-1)?.payload).toMatchObject({
            page: 1,
            search: 'Dana',
        })
        expect(wrapper.findAll('[data-tabula-ai-affected-row]')).toHaveLength(1)

        // Re-exclude tb1_4 & tb1_1 via toggle then confirm -> sends excluded_keys & adjusted expected_count
        await wrapper
            .find('[data-tabula-ai-affected-row="tb1_4"] input[type="checkbox"]')
            .setValue(false)
        await flushPromises()
        await wrapper.find('[data-tabula-ai-action-confirm]').trigger('click')
        await flushPromises()

        expect(transport.actionCalls.at(-1)?.payload).toMatchObject({
            scope: 'bulk',
            excluded_keys: ['tb1_4'],
            expected_count: 3,
            ai_action_token: 'tb_ai_act_tok1',
        })

        // Row-scope ambiguity (`requires_row_choice: true`): disabled until radio selected
        transport.setAiProposeActionHandler(() =>
            createSampleProposal({
                scope: 'row',
                action_key: 'cancel_order',
                action_label: 'Cancel Order',
                target_mode: 'query',
                selection_mode: 'single_row',
                requires_row_choice: true,
                eligible_count: 2,
                affected_items: {
                    columns: [{ key: 'order_number', label: 'Order #' }],
                    rows: [
                        { _key: 'tb1_opt_a', cells: { order_number: 'ORD-A' } },
                        { _key: 'tb1_opt_b', cells: { order_number: 'ORD-B' } },
                    ],
                    meta: { page: 1, per_page: 25, total: 2, last_page: 1, search: '', has_more: false },
                },
            }),
        )

        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('cancel duplicate order')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await flushPromises()

        const rowConfirmBtn = wrapper.find<HTMLButtonElement>('[data-tabula-ai-action-confirm]')
        expect(rowConfirmBtn.element.disabled).toBe(true)
        const radios = wrapper.findAll('input[type="radio"][name="tabula-ai-target-row"]')
        expect(radios).toHaveLength(2)

        await radios[1]!.setValue(true)
        await flushPromises()
        expect(rowConfirmBtn.element.disabled).toBe(false)

        await rowConfirmBtn.trigger('click')
        await flushPromises()
        expect(transport.actionCalls.at(-1)?.payload).toMatchObject({
            scope: 'row',
            action: 'cancel_order',
            row_key: 'tb1_opt_b',
            ai_action_token: 'tb_ai_act_tok1',
        })

        wrapper.unmount()
    })

    it('enforces danger acknowledgment & typed confirmation phrase and blocks execution when blockers exist', async () => {
        const transport = createMockTransport()
        const blockedProposal = createSampleProposal({
            can_execute: false,
            eligible_count: 0,
            blockers: [{ code: 'eligible_zero', message: 'No eligible rows remain.' }],
        })
        transport.setAiProposeActionHandler(() => blockedProposal)

        const payload = createAiActionTablePayload()
        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        await wrapper.find('[data-tabula-ai-mode="action"]').trigger('click')
        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('delete all')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await vi.dynamicImportSettled()
        await flushPromises()

        const blockersEl = wrapper.find('[data-tabula-ai-action-blockers]')
        expect(blockersEl.attributes('role')).toBe('alert')
        expect(blockersEl.text()).toContain('No eligible rows remain.')
        expect(wrapper.find<HTMLButtonElement>('[data-tabula-ai-action-confirm]').element.disabled).toBe(
            true,
        )

        // Danger action proposal
        const dangerProposal = createSampleProposal({
            action_key: 'force_delete',
            action_label: 'Force Delete',
            action_variant: 'danger',
            requires_danger_ack: true,
            danger_confirm_phrase: 'DELETE',
        })
        transport.setAiProposeActionHandler(() => dangerProposal)
        transport.setActionHandler(() => ({
            ok: true,
            status: 'success',
            message: 'Force deleted',
            refresh: 'table',
            clear_selection: true,
            redirect: null,
            download: null,
            undo: null,
            row: null,
            meta: {},
        }))

        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('permanently delete unpaid')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await flushPromises()

        expect(wrapper.find('[data-tabula-ai-action-danger-banner]').exists()).toBe(true)
        const confirmBtn = wrapper.find<HTMLButtonElement>('[data-tabula-ai-action-confirm]')
        expect(confirmBtn.element.disabled).toBe(true)

        // Only checkbox -> still disabled
        await wrapper.find('[data-tabula-ai-action-danger-checkbox]').setValue(true)
        await flushPromises()
        expect(confirmBtn.element.disabled).toBe(true)

        // Wrong phrase -> still disabled
        await wrapper.find('[data-tabula-ai-action-danger-phrase]').setValue('delete')
        await flushPromises()
        expect(confirmBtn.element.disabled).toBe(true)

        // Exact phrase -> enabled & sends danger confirmation flags
        await wrapper.find('[data-tabula-ai-action-danger-phrase]').setValue('DELETE')
        await flushPromises()
        expect(confirmBtn.element.disabled).toBe(false)

        await confirmBtn.trigger('click')
        await flushPromises()

        expect(transport.actionCalls.at(-1)?.payload).toMatchObject({
            action: 'force_delete',
            danger_confirmed: true,
            danger_confirm_phrase: 'DELETE',
        })
        expect(wrapper.find('[data-tabula-ai-action-modal]').exists()).toBe(false)

        wrapper.unmount()
    })

    it('recovers from 409 TOCTOU conflicts (drift/expired/stale/locked) preserving edits & deselections, and renders UndoToast on commit', async () => {
        const transport = createMockTransport()
        const baseProposal = createSampleProposal({
            eligible_count: 3,
            fields: [
                {
                    name: 'note',
                    label: 'Note',
                    type: 'text',
                    required: false,
                    placeholder: null,
                    default: '',
                    options: [],
                },
            ],
            input_values: { note: 'Initial AI note' },
            affected_items: {
                columns: [
                    { key: 'order_number', label: 'Order #' },
                    { key: 'customer', label: 'Customer' },
                    { key: 'status', label: 'Status' },
                ],
                rows: [
                    { _key: 'tb1_1', cells: { order_number: 'ORD-1', customer: 'Acme', status: 'unpaid' } },
                    { _key: 'tb1_2', cells: { order_number: 'ORD-2', customer: 'Beta', status: 'unpaid' } },
                    { _key: 'tb1_3', cells: { order_number: 'ORD-3', customer: 'Gamma', status: 'unpaid' } },
                ],
                meta: { page: 1, per_page: 25, total: 3, last_page: 1, search: '', has_more: false },
            },
        })

        transport.setAiProposeActionHandler(() => baseProposal)
        transport.setAiActionItemsHandler(() => ({
            affected_items: {
                ...baseProposal.affected_items,
                rows: baseProposal.affected_items.rows.slice(0, 2),
                meta: { page: 1, per_page: 25, total: 2, last_page: 1, search: '', has_more: false },
            },
            ai_action_token: 'tb_ai_act_tok_refreshed',
            eligible_count: 2,
            can_execute: true,
        }))

        // 1st commit returns 409 selection_drift; 2nd commit succeeds with undo toast
        transport.enqueueActionResponse(
            new TableHttpError({
                message: 'Affected rows changed since preview.',
                status: 409,
                code: 'selection_drift',
                data: {
                    message: 'Affected rows changed since preview.',
                    code: 'selection_drift',
                    expected_count: 2,
                    actual_count: 1,
                    drift_reason: 'Row state updated',
                    refresh_required: true,
                },
            }),
        )
        transport.enqueueActionResponse({
            ok: true,
            status: 'success',
            message: 'Refunded 1 order.',
            refresh: 'table',
            clear_selection: true,
            redirect: null,
            download: null,
            undo: {
                token: 'undo_tok_1',
                label: 'Undo refund',
                expires_at: new Date(Date.now() + 600_000).toISOString(),
            },
            row: null,
            meta: {},
        })

        const payload = createAiActionTablePayload()
        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        await wrapper.find('[data-tabula-ai-mode="action"]').trigger('click')
        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('refund unpaid')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await vi.dynamicImportSettled()
        await flushPromises()

        // User edits field & excludes tb1_1 before confirming
        await wrapper.find('#tabula-ai-action-field-note').setValue('Manual override note')
        await wrapper
            .find('[data-tabula-ai-affected-row="tb1_1"] input[type="checkbox"]')
            .setValue(false)
        await flushPromises()

        await wrapper.find('[data-tabula-ai-action-confirm]').trigger('click')
        await flushPromises()

        // Modal stays open with 409 drift banner & disabled Confirm button
        const driftBanner = wrapper.find('[data-tabula-ai-action-drift]')
        expect(driftBanner.exists()).toBe(true)
        expect(driftBanner.attributes('role')).toBe('alert')
        expect(driftBanner.text()).toContain('Affected rows changed since preview.')
        expect(driftBanner.text()).toContain('Expected 2 rows, found 1 matching rows.')
        expect(wrapper.find<HTMLButtonElement>('[data-tabula-ai-action-confirm]').element.disabled).toBe(
            true,
        )

        // Click Refresh -> calls aiActionItems with refresh: true and preserves user edits + deselections
        await wrapper.find('[data-tabula-ai-action-refresh]').trigger('click')
        await flushPromises()
        expect(transport.aiActionItemsCalls.at(-1)?.payload.refresh).toBe(true)
        expect(wrapper.find('[data-tabula-ai-action-drift]').exists()).toBe(false)
        expect(wrapper.find<HTMLInputElement>('#tabula-ai-action-field-note').element.value).toBe(
            'Manual override note',
        )
        expect(wrapper.find('[data-tabula-ai-action-deselected-count]').text()).toBe('1 deselected')

        // Re-confirm succeeds -> dismisses modal, refreshes table, shows UndoToast, and Undo works
        await wrapper.find('[data-tabula-ai-action-confirm]').trigger('click')
        await flushPromises()

        expect(wrapper.find('[data-tabula-ai-action-modal]').exists()).toBe(false)
        expect(transport.refreshCalls.length).toBeGreaterThanOrEqual(1)
        const undoToast = wrapper.find('[data-tabula-undo-toast]')
        expect(undoToast.text()).toContain('Undo refund')

        transport.enqueueActionResponse({
            ok: true,
            status: 'success',
            message: 'Undone',
            refresh: 'table',
            clear_selection: false,
            redirect: null,
            download: null,
            undo: null,
            row: null,
            meta: {},
        })
        await undoToast.find('button').trigger('click')
        await flushPromises()
        expect(transport.actionCalls.at(-1)?.payload).toEqual({
            scope: 'undo',
            token: 'undo_tok_1',
        })

        wrapper.unmount()

        // Also test target_mode === 'current_selection' merges base table excluded_keys with modal deselections
        const selPayload = createAiActionTablePayload()
        const { table: selTable } = createScopedTable(selPayload, { transport, syncUrl: false })
        selTable.enableSelectAllMatching()
        const firstRow = selTable.rows.value[0]
        if (firstRow) {
            selTable.toggleRowSelection(firstRow, false)
        }
        transport.setAiProposeActionHandler(() =>
            createSampleProposal({
                target_mode: 'current_selection',
                selection_mode: 'matching',
                eligible_count: 2,
                affected_items: {
                    columns: [{ key: 'order_number', label: 'Order #' }],
                    rows: [
                        { _key: 'tb1_row2', cells: { order_number: 'ORD-102' } },
                        { _key: 'tb1_row3', cells: { order_number: 'ORD-103' } },
                    ],
                    meta: { page: 1, per_page: 25, total: 2, last_page: 1, search: '', has_more: false },
                },
            }),
        )
        await selTable.ai.proposeAiAction('refund selected')
        selTable.ai.toggleAiActionRow('tb1_row2')
        transport.enqueueActionResponse({
            ok: true,
            status: 'success',
            message: 'Done',
            refresh: 'none',
            clear_selection: true,
            redirect: null,
            download: null,
            undo: null,
            row: null,
            meta: {},
        })
        await selTable.ai.confirmAiAction()
        expect(transport.actionCalls.at(-1)?.payload).toMatchObject({
            scope: 'bulk',
            select_all_matching: true,
            excluded_keys: ['tb1_row1', 'tb1_row2'],
            expected_count: 1,
        })

        // Also test ai_action_expired, preview_stale, row_locked, and 422 commit error helpers in composable
        const { table } = createScopedTable(payload, { transport, syncUrl: false })
        transport.setAiProposeActionHandler(() => createSampleProposal())
        await table.ai.proposeAiAction('refund')

        for (const conflict of [
            { status: 409, code: 'ai_action_expired', msg: 'Proposal expired.' },
            { status: 409, code: 'preview_stale', msg: 'Preview stale.' },
            { status: 409, code: 'row_locked', msg: 'Locked by Alice.' },
        ] as const) {
            transport.enqueueActionResponse(
                new TableHttpError({
                    message: conflict.msg,
                    status: conflict.status,
                    code: conflict.code,
                }),
            )
            await table.ai.confirmAiAction()
            expect(table.ai.actionDrift.value?.code).toBe(conflict.code)
            expect(table.ai.actionDrift.value?.message).toBe(conflict.msg)
            await table.ai.refreshAiActionProposal()
            expect(table.ai.actionDrift.value).toBeNull()
        }

        // 422 commit error
        transport.enqueueActionResponse(
            new TableHttpError({
                message: 'Invalid commit input',
                status: 422,
                code: 'validation_failed',
                errors: { _form: ['Cannot execute today.'] },
            }),
        )
        await table.ai.confirmAiAction()
        expect(table.ai.actionInputErrors.value['_form']).toEqual(['Cannot execute today.'])
    })

    it('escapes XSS payloads, blocks Escape while submitting, supports #ai-action-confirm-modal slot & ui override, and aborts stale requests', async () => {
        const transport = createMockTransport()
        const xssString = '<img src=x onerror=alert(1)><script>window.__aiActionXss=1</script>'

        const xssProposal = createSampleProposal({
            explanation: xssString,
            ambiguities: [xssString],
            warnings: [{ code: 'w_xss', message: xssString }],
            blockers: [{ code: 'b_xss', message: xssString }],
            can_execute: false,
            affected_items: {
                columns: [{ key: 'customer', label: 'Customer' }],
                rows: [{ _key: 'tb1_xss', cells: { customer: xssString } }],
                meta: { page: 1, per_page: 25, total: 1, last_page: 1, search: '', has_more: false },
            },
        })
        transport.setAiProposeActionHandler(() => xssProposal)

        const payload = createAiActionTablePayload()
        const wrapper = mount(DataTable, {
            props: {
                initial: payload,
                transport,
                ui: { aiActionModal: 'custom-ai-action-modal-class' },
                options: { syncUrl: false },
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        const trigger = wrapper.find<HTMLElement>('[data-tabula-ai-query-trigger]')
        trigger.element.focus()
        await trigger.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        await wrapper.find('[data-tabula-ai-mode="action"]').trigger('click')
        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('test xss')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await vi.dynamicImportSettled()
        await flushPromises()

        const modal = wrapper.find('[data-tabula-ai-action-modal]')
        expect(modal.exists()).toBe(true)
        const dialog = modal.find('[role="dialog"]')
        expect(dialog.attributes('aria-modal')).toBe('true')
        expect(dialog.classes()).toContain('custom-ai-action-modal-class')
        expect(modal.text()).toContain(xssString)
        expect(modal.findAll('img')).toHaveLength(0)
        expect(modal.findAll('script')).toHaveLength(0)

        // Escape dismisses when idle/ready
        await modal.trigger('keydown.escape')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-action-modal]').exists()).toBe(false)

        // Escape blocked while submitting
        const commitDeferred = createAbortablePromise<never>()
        transport.setAiProposeActionHandler(() => createSampleProposal())
        transport.setActionHandler(() => commitDeferred.promise)

        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('slow action')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await flushPromises()

        await wrapper.find('[data-tabula-ai-action-confirm]').trigger('click')
        await wrapper.find('[data-tabula-ai-action-modal]').trigger('keydown.escape')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-action-modal]').exists()).toBe(true)
        commitDeferred.reject(new DOMException('Cancelled', 'AbortError'))
        await flushPromises()
        wrapper.unmount()

        // Custom #ai-action-confirm-modal slot override
        const slotted = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
            slots: {
                'ai-action-confirm-modal': ({ proposal: slotProposal, ai }) =>
                    h(
                        'div',
                        { 'data-custom-ai-action-modal': 'true' },
                        `${slotProposal?.action_key ?? 'none'}:${String(ai.canProposeAction.value)}`,
                    ),
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(slotted.find('[data-custom-ai-action-modal="true"]').text()).toBe('none:true')
        slotted.unmount()

        // Abort previous propose/items requests on rapid calls & scope disposal
        const { scope, table } = createScopedTable(payload, { transport, syncUrl: false })
        const seenSignals: AbortSignal[] = []
        let proposeCallCount = 0
        transport.setAiProposeActionHandler((call) => {
            proposeCallCount++
            if (call.options?.signal) {
                seenSignals.push(call.options.signal)
            }
            if (proposeCallCount === 1) {
                return createAbortablePromise<AiActionProposalResponse>(call.options?.signal).promise
            }
            return createSampleProposal({ proposal_id: 'second_fast' })
        })

        const p1 = table.ai.proposeAiAction('first slow')
        const p2 = table.ai.proposeAiAction('second fast')
        const [r1, r2] = await Promise.all([p1, p2])
        expect(r1).toBeNull()
        expect(r2?.proposal_id).toBe('second_fast')
        expect(seenSignals[0]?.aborted).toBe(true)

        // Rapid pagination aborts earlier items request & stops on scope dispose
        const itemSignals: AbortSignal[] = []
        transport.setAiActionItemsHandler((call) => {
            if (call.options?.signal) {
                itemSignals.push(call.options.signal)
            }
            return createAbortablePromise<AiActionItemsResponse>(call.options?.signal).promise
        })
        const itemsPromise = table.ai.fetchAiActionItemsPage(2)
        scope.stop()
        await itemsPromise
        expect(itemSignals[0]?.aborted).toBe(true)
    })

    it('prunes vanished deselections on refresh (server excluded_keys & single-page fallback) and clears stale row choices across pages', async () => {
        const transport = createMockTransport()
        const payload = createAiActionTablePayload()

        // 1. Multi-page bulk mode: user deselects tb1_1 (page 1) and tb1_4 (page 2); tb1_4 drifts out before refresh
        const multiPageBulk = createSampleProposal({
            eligible_count: 4,
            affected_items: {
                columns: [{ key: 'order_number', label: 'Order #' }],
                rows: [
                    { _key: 'tb1_1', cells: { order_number: 'ORD-1' } },
                    { _key: 'tb1_2', cells: { order_number: 'ORD-2' } },
                ],
                meta: { page: 1, per_page: 2, total: 4, last_page: 2, search: '', has_more: true },
            },
        })

        const { table: bulkTable } = createScopedTable(payload, { transport, syncUrl: false })
        transport.setAiProposeActionHandler(() => multiPageBulk)
        await bulkTable.ai.proposeAiAction('refund pending')

        bulkTable.ai.toggleAiActionRow('tb1_1')
        transport.enqueueAiActionItemsResponse({
            affected_items: {
                columns: [{ key: 'order_number', label: 'Order #' }],
                rows: [
                    { _key: 'tb1_3', cells: { order_number: 'ORD-3' } },
                    { _key: 'tb1_4', cells: { order_number: 'ORD-4' } },
                ],
                meta: { page: 2, per_page: 2, total: 4, last_page: 2, search: '', has_more: false },
            },
        })
        await bulkTable.ai.fetchAiActionItemsPage(2)
        bulkTable.ai.toggleAiActionRow('tb1_4')
        expect(bulkTable.ai.actionDeselectedKeys.value.size).toBe(2)
        expect(bulkTable.ai.actionSelectedCount.value).toBe(2)

        // Simulate drift leaving only 3 eligible rows (tb1_4 became locked/ineligible, tb1_1 remains eligible)
        transport.enqueueAiActionItemsResponse({
            affected_items: {
                columns: [{ key: 'order_number', label: 'Order #' }],
                rows: [{ _key: 'tb1_3', cells: { order_number: 'ORD-3' } }],
                meta: { page: 2, per_page: 2, total: 3, last_page: 2, search: '', has_more: false },
            },
            ai_action_token: 'tb_ai_act_pruned_bulk',
            eligible_count: 3,
            excluded_keys: ['tb1_1'],
            can_execute: true,
        })

        await bulkTable.ai.refreshAiActionProposal()
        const refreshBulkCall = transport.aiActionItemsCalls.at(-1)
        expect(refreshBulkCall?.payload.refresh).toBe(true)
        expect(refreshBulkCall?.payload.excluded_keys).toEqual(['tb1_1', 'tb1_4'])

        // Vanished tb1_4 dropped -> tb1_1 retained -> actionSelectedCount is 3 - 1 = 2 & confirm succeeds
        expect(Array.from(bulkTable.ai.actionDeselectedKeys.value)).toEqual(['tb1_1'])
        expect(bulkTable.ai.actionSelectedCount.value).toBe(2)
        expect(bulkTable.ai.canConfirmAiAction.value).toBe(true)

        transport.enqueueActionResponse({
            ok: true,
            status: 'success',
            message: 'Refunded 2 rows',
            refresh: 'none',
            clear_selection: true,
            redirect: null,
            download: null,
            undo: null,
            row: null,
            meta: {},
        })
        await bulkTable.ai.confirmAiAction()
        expect(transport.actionCalls.at(-1)?.payload).toMatchObject({
            scope: 'bulk',
            ai_action_token: 'tb_ai_act_pruned_bulk',
            excluded_keys: ['tb1_1'],
            expected_count: 2,
        })

        // 2. Single-page unsearched client fallback (no excluded_keys returned by server) AND active search preservation
        const { table: singlePageTable } = createScopedTable(payload, { transport, syncUrl: false })
        transport.setAiProposeActionHandler(() =>
            createSampleProposal({
                eligible_count: 3,
                affected_items: {
                    columns: [{ key: 'order_number', label: 'Order #' }],
                    rows: [
                        { _key: 'tb1_a', cells: { order_number: 'ORD-A' } },
                        { _key: 'tb1_b', cells: { order_number: 'ORD-B' } },
                        { _key: 'tb1_c', cells: { order_number: 'ORD-C' } },
                    ],
                    meta: { page: 1, per_page: 25, total: 3, last_page: 1, search: '', has_more: false },
                },
            }),
        )
        await singlePageTable.ai.proposeAiAction('refund all')
        singlePageTable.ai.toggleAiActionRow('tb1_a')
        singlePageTable.ai.toggleAiActionRow('tb1_c')
        expect(singlePageTable.ai.actionSelectedCount.value).toBe(1)

        // When active search is non-empty, client fallback must NOT drop non-matching deselections
        transport.enqueueAiActionItemsResponse({
            affected_items: {
                columns: [{ key: 'order_number', label: 'Order #' }],
                rows: [{ _key: 'tb1_a', cells: { order_number: 'ORD-A' } }],
                meta: { page: 1, per_page: 25, total: 1, last_page: 1, search: 'ORD-A', has_more: false },
            },
        })
        await singlePageTable.ai.fetchAiActionItemsPage(1, { search: 'ORD-A' })

        transport.enqueueAiActionItemsResponse({
            affected_items: {
                columns: [{ key: 'order_number', label: 'Order #' }],
                rows: [{ _key: 'tb1_a', cells: { order_number: 'ORD-A' } }],
                meta: { page: 1, per_page: 25, total: 1, last_page: 1, search: 'ORD-A', has_more: false },
            },
            eligible_count: 3,
            excluded_keys: ['tb1_a', 'tb1_c'],
        })
        await singlePageTable.ai.refreshAiActionProposal()
        expect(Array.from(singlePageTable.ai.actionDeselectedKeys.value)).toEqual(['tb1_a', 'tb1_c'])

        // Clear search; now tb1_c vanishes and response omits excluded_keys -> client prunes tb1_c against full page 1 rows
        transport.enqueueAiActionItemsResponse({
            affected_items: {
                columns: [{ key: 'order_number', label: 'Order #' }],
                rows: [
                    { _key: 'tb1_a', cells: { order_number: 'ORD-A' } },
                    { _key: 'tb1_b', cells: { order_number: 'ORD-B' } },
                    { _key: 'tb1_c', cells: { order_number: 'ORD-C' } },
                ],
                meta: { page: 1, per_page: 25, total: 3, last_page: 1, search: '', has_more: false },
            },
        })
        await singlePageTable.ai.fetchAiActionItemsPage(1, { search: '' })

        transport.enqueueAiActionItemsResponse({
            affected_items: {
                columns: [{ key: 'order_number', label: 'Order #' }],
                rows: [
                    { _key: 'tb1_a', cells: { order_number: 'ORD-A' } },
                    { _key: 'tb1_b', cells: { order_number: 'ORD-B' } },
                ],
                meta: { page: 1, per_page: 25, total: 2, last_page: 1, search: '', has_more: false },
            },
            eligible_count: 2,
        })
        await singlePageTable.ai.refreshAiActionProposal()
        expect(Array.from(singlePageTable.ai.actionDeselectedKeys.value)).toEqual(['tb1_a'])
        expect(singlePageTable.ai.actionSelectedCount.value).toBe(1)

        // 3. Multi-page row mode: selected_row_key validated across pages via selected_row_valid
        const { table: rowTable } = createScopedTable(payload, { transport, syncUrl: false })
        transport.setAiProposeActionHandler(() =>
            createSampleProposal({
                scope: 'row',
                action_key: 'approve_row',
                action_label: 'Approve Order',
                target_mode: 'query',
                selection_mode: 'single_row',
                requires_row_choice: true,
                eligible_count: 4,
                affected_items: {
                    columns: [{ key: 'order_number', label: 'Order #' }],
                    rows: [
                        { _key: 'tb1_mp1', cells: { order_number: 'MP-1' } },
                        { _key: 'tb1_mp2', cells: { order_number: 'MP-2' } },
                    ],
                    meta: { page: 1, per_page: 2, total: 4, last_page: 2, search: '', has_more: true },
                },
            }),
        )
        await rowTable.ai.proposeAiAction('approve one MP order')

        // Pick tb1_mp4 on page 2, then return to page 1
        transport.enqueueAiActionItemsResponse({
            affected_items: {
                columns: [{ key: 'order_number', label: 'Order #' }],
                rows: [
                    { _key: 'tb1_mp3', cells: { order_number: 'MP-3' } },
                    { _key: 'tb1_mp4', cells: { order_number: 'MP-4' } },
                ],
                meta: { page: 2, per_page: 2, total: 4, last_page: 2, search: '', has_more: false },
            },
        })
        await rowTable.ai.fetchAiActionItemsPage(2)
        rowTable.ai.selectAiActionSingleRow('tb1_mp4')

        transport.enqueueAiActionItemsResponse({
            affected_items: {
                columns: [{ key: 'order_number', label: 'Order #' }],
                rows: [
                    { _key: 'tb1_mp1', cells: { order_number: 'MP-1' } },
                    { _key: 'tb1_mp2', cells: { order_number: 'MP-2' } },
                ],
                meta: { page: 1, per_page: 2, total: 4, last_page: 2, search: '', has_more: true },
            },
        })
        await rowTable.ai.fetchAiActionItemsPage(1)
        expect(rowTable.ai.actionSelectedRowKey.value).toBe('tb1_mp4')
        expect(rowTable.ai.canConfirmAiAction.value).toBe(true)

        // Refresh while tb1_mp4 is still eligible across pages -> preserved
        transport.enqueueAiActionItemsResponse({
            affected_items: {
                columns: [{ key: 'order_number', label: 'Order #' }],
                rows: [
                    { _key: 'tb1_mp1', cells: { order_number: 'MP-1' } },
                    { _key: 'tb1_mp2', cells: { order_number: 'MP-2' } },
                ],
                meta: { page: 1, per_page: 2, total: 4, last_page: 2, search: '', has_more: true },
            },
            eligible_count: 4,
            selected_row_valid: true,
        })
        await rowTable.ai.refreshAiActionProposal()
        expect(transport.aiActionItemsCalls.at(-1)?.payload.selected_row_key).toBe('tb1_mp4')
        expect(rowTable.ai.actionSelectedRowKey.value).toBe('tb1_mp4')
        expect(rowTable.ai.canConfirmAiAction.value).toBe(true)

        // Refresh while searching preserves valid cross-page row choice even when search narrows to 1 page
        transport.enqueueAiActionItemsResponse({
            affected_items: {
                columns: [{ key: 'order_number', label: 'Order #' }],
                rows: [{ _key: 'tb1_mp1', cells: { order_number: 'MP-1' } }],
                meta: { page: 1, per_page: 2, total: 1, last_page: 1, search: 'MP-1', has_more: false },
            },
        })
        await rowTable.ai.fetchAiActionItemsPage(1, { search: 'MP-1' })

        transport.enqueueAiActionItemsResponse({
            affected_items: {
                columns: [{ key: 'order_number', label: 'Order #' }],
                rows: [{ _key: 'tb1_mp1', cells: { order_number: 'MP-1' } }],
                meta: { page: 1, per_page: 2, total: 1, last_page: 1, search: 'MP-1', has_more: false },
            },
            eligible_count: 4,
            selected_row_valid: true,
        })
        await rowTable.ai.refreshAiActionProposal()
        expect(rowTable.ai.actionSelectedRowKey.value).toBe('tb1_mp4')

        // Clear search back to unsearched page 1
        transport.enqueueAiActionItemsResponse({
            affected_items: {
                columns: [{ key: 'order_number', label: 'Order #' }],
                rows: [
                    { _key: 'tb1_mp1', cells: { order_number: 'MP-1' } },
                    { _key: 'tb1_mp2', cells: { order_number: 'MP-2' } },
                ],
                meta: { page: 1, per_page: 2, total: 4, last_page: 2, search: '', has_more: true },
            },
        })
        await rowTable.ai.fetchAiActionItemsPage(1, { search: '' })

        // Refresh once tb1_mp4 becomes ineligible on page 2 -> cleared to null & Confirm disabled
        transport.enqueueAiActionItemsResponse({
            affected_items: {
                columns: [{ key: 'order_number', label: 'Order #' }],
                rows: [
                    { _key: 'tb1_mp1', cells: { order_number: 'MP-1' } },
                    { _key: 'tb1_mp2', cells: { order_number: 'MP-2' } },
                ],
                meta: { page: 1, per_page: 2, total: 3, last_page: 2, search: '', has_more: true },
            },
            eligible_count: 3,
            selected_row_valid: false,
        })
        await rowTable.ai.refreshAiActionProposal()
        expect(transport.aiActionItemsCalls.at(-1)?.payload.selected_row_key).toBe('tb1_mp4')
        expect(rowTable.ai.actionSelectedRowKey.value).toBeNull()
        expect(rowTable.ai.canConfirmAiAction.value).toBe(false)

        // Single-page unsearched row mode client fallback (no selected_row_valid) clears vanished row
        rowTable.ai.selectAiActionSingleRow('tb1_mp2')
        expect(rowTable.ai.actionSelectedRowKey.value).toBe('tb1_mp2')
        transport.enqueueAiActionItemsResponse({
            affected_items: {
                columns: [{ key: 'order_number', label: 'Order #' }],
                rows: [
                    { _key: 'tb1_mp1', cells: { order_number: 'MP-1' } },
                    { _key: 'tb1_mp3', cells: { order_number: 'MP-3' } },
                ],
                meta: { page: 1, per_page: 25, total: 2, last_page: 1, search: '', has_more: false },
            },
            eligible_count: 2,
        })
        await rowTable.ai.refreshAiActionProposal()
        expect(rowTable.ai.actionSelectedRowKey.value).toBeNull()
        expect(rowTable.ai.canConfirmAiAction.value).toBe(false)
    })

    it('cancels pending search/input timers on submitting or proposal change and ignores items/refresh calls while submitting', async () => {
        vi.useFakeTimers()

        const transport = createMockTransport()
        const editableFields: readonly ActionFieldSchema[] = [
            {
                name: 'note',
                label: 'Note',
                type: 'text',
                required: true,
                placeholder: 'Enter note',
                default: '',
                options: [],
            },
        ]

        const firstProposal = createSampleProposal({
            proposal_id: 'prop_timer_01',
            has_input_dependent_rules: true,
            fields: editableFields,
            input_values: { note: 'Initial note' },
        })
        const secondProposal = createSampleProposal({
            proposal_id: 'prop_timer_02',
            has_input_dependent_rules: true,
            fields: editableFields,
            input_values: { note: 'Second note' },
        })

        let proposeCount = 0
        transport.setAiProposeActionHandler(() => {
            proposeCount++
            return proposeCount === 1 ? firstProposal : secondProposal
        })
        transport.setAiActionItemsHandler(() => ({
            affected_items: firstProposal.affected_items,
            ai_action_token: 'tb_ai_act_unexpected_refresh',
        }))

        const commitDeferred = createAbortablePromise<{
            ok: boolean
            status: 'success'
            message: string
            refresh: 'none'
            clear_selection: boolean
            redirect: null
            download: null
            undo: null
            row: null
            meta: Record<string, unknown>
        }>()
        transport.setActionHandler(() => commitDeferred.promise)

        const payload = createAiActionTablePayload()
        const { table } = createScopedTable(payload, { transport, syncUrl: false })
        const wrapper = mount(TableAiActionConfirmModal, {
            props: { table },
            global: { plugins: [TabulaPlugin] },
            attachTo: document.body,
        })
        await flushPromises()

        await table.ai.proposeAiAction('refund with note')
        await flushPromises()

        const searchInput = wrapper.find<HTMLInputElement>('[data-tabula-ai-action-items-search]')
        const noteInput = wrapper.find<HTMLInputElement>('#tabula-ai-action-field-note')
        const confirmBtn = wrapper.find<HTMLButtonElement>('[data-tabula-ai-action-confirm]')

        // Schedule both 250ms searchDebounceTimer and 300ms inputRefreshTimer
        await searchInput.setValue('Acme')
        await noteInput.setValue('Updated note before commit')
        await flushPromises()

        const clearSearchBtn = wrapper.find<HTMLButtonElement>('button[aria-label="Clear search"]')
        expect(clearSearchBtn.exists()).toBe(true)

        // Immediately trigger Confirm while both timers are still pending
        await confirmBtn.trigger('click')
        await flushPromises()

        expect(table.ai.actionProposalStatus.value).toBe('submitting')
        expect(confirmBtn.element.disabled).toBe(true)
        expect(searchInput.element.disabled).toBe(true)
        expect(clearSearchBtn.element.disabled).toBe(true)

        // Direct programmatic items/refresh calls while submitting must return early without requests or status mutation
        await table.ai.fetchAiActionItemsPage(1, { search: 'programmatic' })
        await table.ai.refreshAiActionProposal()
        expect(transport.aiActionItemsCalls).toHaveLength(0)
        expect(table.ai.actionProposalStatus.value).toBe('submitting')

        // Advance timers past both 250ms and 300ms thresholds
        await vi.advanceTimersByTimeAsync(500)
        await flushPromises()

        expect(transport.aiActionItemsCalls).toHaveLength(0)
        expect(table.ai.actionProposalStatus.value).toBe('submitting')
        expect(confirmBtn.element.disabled).toBe(true)

        // Settle the commit promise cleanly
        commitDeferred.resolve({
            ok: true,
            status: 'success',
            message: 'Completed',
            refresh: 'none',
            clear_selection: true,
            redirect: null,
            download: null,
            undo: null,
            row: null,
            meta: {},
        })
        await flushPromises()
        expect(table.ai.actionProposalStatus.value).toBe('idle')

        // Switching proposal_id while modal remains open must cancel pending timers from previous proposal
        transport.setAiProposeActionHandler(() => firstProposal)
        await table.ai.proposeAiAction('open first proposal')
        await flushPromises()

        await wrapper.find<HTMLInputElement>('[data-tabula-ai-action-items-search]').setValue('stale')
        await wrapper.find<HTMLInputElement>('#tabula-ai-action-field-note').setValue('stale edit')
        await flushPromises()

        transport.setAiProposeActionHandler(() => secondProposal)
        await table.ai.proposeAiAction('open second proposal')
        await flushPromises()

        await vi.advanceTimersByTimeAsync(500)
        await flushPromises()

        expect(transport.aiActionItemsCalls).toHaveLength(0)
        expect(table.ai.actionProposal.value?.proposal_id).toBe('prop_timer_02')

        wrapper.unmount()
    })

    it('unifies query, action, and batch_edits modes in WAI-ARIA tablist and falls back across modes cleanly', async () => {
        const transport = createMockTransport()
        const triModePayload = createAiActionTablePayload({
            endpoints: {
                ai_query: '/tables/orders/ai/query',
                ai_batch_edits: '/tables/orders/ai/batch-edits',
            },
            schema: {
                capabilities: {
                    batch_cell_editing: true,
                    ai_query: true,
                    ai_actions: true,
                    ai_bulk_actions: true,
                    ai_batch_edits: true,
                },
                ai: {
                    query: true,
                    summarize: false,
                    import_assist: false,
                    actions: true,
                    bulk_actions: true,
                    batch_edits: true,
                    batch_edit_max_changes: 50,
                    batch_edit_example_prompts: ['Set status to pending'],
                    require_typed_confirm_for_danger: true,
                    max_prompt_length: 500,
                    merge_mode: 'merge',
                    example_prompts: ['Show unpaid orders'],
                    allow_row_sample: false,
                },
            },
        })

        const wrapper = mount(DataTable, {
            props: { initial: triModePayload, transport, options: { syncUrl: false } },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const tablist = wrapper.find('[data-tabula-ai-mode-switch]')
        expect(tablist.attributes('role')).toBe('tablist')
        const tabs = tablist.findAll('[role="tab"]')
        expect(tabs.map((tab) => tab.attributes('data-tabula-ai-mode'))).toEqual([
            'query',
            'action',
            'batch_edits',
        ])

        const [queryTab, actionTab, batchTab] = tabs
        expect(queryTab?.attributes('aria-selected')).toBe('true')
        expect(queryTab?.attributes('tabindex')).toBe('0')
        expect(actionTab?.attributes('tabindex')).toBe('-1')
        expect(batchTab?.attributes('tabindex')).toBe('-1')

        ;(queryTab!.element as HTMLElement).focus()
        await queryTab!.trigger('keydown', { key: 'ArrowRight' })
        await flushPromises()
        expect(actionTab?.attributes('aria-selected')).toBe('true')
        expect(document.activeElement).toBe(actionTab?.element)

        await actionTab!.trigger('keydown', { key: 'ArrowRight' })
        await flushPromises()
        expect(batchTab?.attributes('aria-selected')).toBe('true')
        expect(document.activeElement).toBe(batchTab?.element)

        await batchTab!.trigger('keydown', { key: 'ArrowRight' })
        await flushPromises()
        expect(queryTab?.attributes('aria-selected')).toBe('true')
        expect(document.activeElement).toBe(queryTab?.element)

        await queryTab!.trigger('keydown', { key: 'ArrowLeft' })
        await flushPromises()
        expect(batchTab?.attributes('aria-selected')).toBe('true')
        expect(document.activeElement).toBe(batchTab?.element)

        await batchTab!.trigger('keydown', { key: 'Home' })
        await flushPromises()
        expect(queryTab?.attributes('aria-selected')).toBe('true')

        await queryTab!.trigger('keydown', { key: 'End' })
        await flushPromises()
        expect(batchTab?.attributes('aria-selected')).toBe('true')
        expect(wrapper.find('[data-tabula-ai-batch-safety-note]').exists()).toBe(true)

        wrapper.unmount()

        // Action + batch_edits without query -> 2 tabs, opens directly in action mode via AI Actions trigger
        const actionAndBatchPayload = createAiActionTablePayload({
            endpoints: {
                ai_query: null,
                ai_batch_edits: '/tables/orders/ai/batch-edits',
            },
            schema: {
                capabilities: {
                    batch_cell_editing: true,
                    ai_query: false,
                    ai_actions: true,
                    ai_bulk_actions: true,
                    ai_batch_edits: true,
                },
                ai: {
                    query: false,
                    summarize: false,
                    import_assist: false,
                    actions: true,
                    bulk_actions: true,
                    batch_edits: true,
                    require_typed_confirm_for_danger: true,
                    max_prompt_length: 500,
                    merge_mode: 'merge',
                    example_prompts: [],
                    allow_row_sample: false,
                },
            },
        })
        const twoModeWrapper = mount(DataTable, {
            props: { initial: actionAndBatchPayload, transport, options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await twoModeWrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const twoTabs = twoModeWrapper.findAll('[data-tabula-ai-mode-switch] [role="tab"]')
        expect(twoTabs.map((tab) => tab.attributes('data-tabula-ai-mode'))).toEqual([
            'action',
            'batch_edits',
        ])
        expect(twoTabs[0]?.attributes('aria-selected')).toBe('true')
        twoModeWrapper.unmount()
    })
})

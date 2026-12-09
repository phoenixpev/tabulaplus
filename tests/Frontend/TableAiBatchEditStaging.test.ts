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
import {
    TableHttpError,
    createColumnSchema,
    createFilterSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import type {
    TableHttpClient,
    TableHttpRequest,
    TableHttpResponse,
} from '../../resources/js/types/transport'
import type {
    AiBatchEditStagingResponse,
    BatchComponentInteractionResponse,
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

function createBatchEditEnabledPayload(overrides?: Parameters<typeof createTablePayload>[0]) {
    const baseAi = {
        query: true,
        summarize: false,
        import_assist: false,
        batch_edits: true,
        batch_edit_max_changes: 50,
        batch_edit_example_prompts: [
            'Mark overdue draft orders as needs_review',
            'Enable urgent flag on selected rows',
        ],
        max_prompt_length: 200,
        merge_mode: 'merge' as const,
        example_prompts: ['Show unpaid orders'],
        allow_row_sample: false,
    }
    return createTablePayload({
        ...overrides,
        schema: {
            name: 'orders_batch_ai',
            command_palette: true,
            ...(overrides?.schema ?? {}),
            capabilities: {
                batch_cell_editing: true,
                row_selection: true,
                ai_query: true,
                ai_batch_edits: true,
                ...(overrides?.schema?.capabilities ?? {}),
            },
            selection: {
                enabled: true,
                ...(overrides?.schema?.selection ?? {}),
            },
            ai:
                overrides?.schema?.ai === null
                    ? null
                    : {
                          ...baseAi,
                          ...(overrides?.schema?.ai ?? {}),
                      },
        },
        columns: overrides?.columns ?? [
            createColumnSchema({
                key: 'customer',
                label: 'Customer',
                component: {
                    name: 'tabula:editable-text',
                    props: { nullable: true },
                    interactions: [{ name: 'update' }],
                },
            }),
            createColumnSchema({
                key: 'status',
                label: 'Status',
                component: {
                    name: 'tabula:select',
                    props: {
                        options: [
                            { value: 'draft', label: 'Draft' },
                            { value: 'needs_review', label: 'Needs review' },
                            { value: 'approved', label: 'Approved' },
                        ],
                    },
                    interactions: [{ name: 'update' }],
                },
            }),
            createColumnSchema({
                key: 'is_urgent',
                label: 'Urgent',
                component: {
                    name: 'tabula:toggle',
                    props: { on_label: 'On', off_label: 'Off' },
                    interactions: [{ name: 'toggle' }],
                },
            }),
        ],
        filters: overrides?.filters ?? [
            createFilterSchema({
                key: 'status',
                label: 'Status',
                type: 'select',
                options: [
                    { value: 'draft', label: 'Draft' },
                    { value: 'needs_review', label: 'Needs review' },
                ],
            }),
        ],
        rows: overrides?.rows ?? [
            createTableRow({
                _key: 'row_1',
                _version: 'v1',
                _selectable: true,
                cells: { customer: 'Acme Corp', status: 'draft', is_urgent: false },
                _interactions: {
                    customer: ['update'],
                    status: ['update'],
                    is_urgent: ['toggle'],
                },
            }),
            createTableRow({
                _key: 'row_2',
                _version: 'v2',
                _selectable: true,
                cells: { customer: 'Beta LLC', status: 'draft', is_urgent: false },
                _interactions: {
                    customer: ['update'],
                    status: ['update'],
                    is_urgent: ['toggle'],
                },
            }),
        ],
    })
}

describe('FEAT-15 AI Batch Cell Edit Staging', () => {
    const activeScopes: EffectScope[] = []
    const tempDirs: string[] = []

    function createScopedTable(
        ...args: Parameters<typeof useServerTable>
    ): {
        scope: EffectScope
        table: ReturnType<typeof useServerTable>
    } {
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
        vi.restoreAllMocks()
    })

    it('gates opt-in strictly across capabilities/endpoints and isolates TableAiBatchEditReview from entry chunk', async () => {
        const transport = createMockTransport()
        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: {},
        }))

        // 1. Default disabled payload
        const defaultPayload = createTablePayload({
            schema: { command_palette: true },
        })
        const { table: defaultTable } = createScopedTable(defaultPayload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })
        expect(defaultTable.ai.canBatchEdit.value).toBe(false)
        expect(await defaultTable.ai.requestAiBatchEdits('mark urgent')).toBeNull()
        expect(calls).toHaveLength(0)

        // 2. Requires BOTH batch_cell_editing AND ai_batch_edits AND ai.batch_edits AND endpoints.ai_batch_edits
        const missingBatchEditingPayload = createBatchEditEnabledPayload({
            schema: { capabilities: { batch_cell_editing: false, ai_batch_edits: true } },
        })
        const { table: missingBatchTable } = createScopedTable(missingBatchEditingPayload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })
        expect(missingBatchTable.ai.canBatchEdit.value).toBe(false)

        const missingEndpointPayload = createBatchEditEnabledPayload({
            endpoints: { ai_batch_edits: null },
        })
        const { table: missingEndpointTable } = createScopedTable(missingEndpointPayload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })
        expect(missingEndpointTable.ai.canBatchEdit.value).toBe(false)

        // 3. UI hides Stage Edits trigger, mode switcher, command palette item, and review panel when disabled
        const queryOnlyPayload = createBatchEditEnabledPayload({
            schema: {
                capabilities: { ai_query: true, ai_batch_edits: false, batch_cell_editing: true },
                ai: { query: true, batch_edits: false },
            },
            endpoints: { ai_batch_edits: null },
        })
        const wrapper = mount(DataTable, {
            props: { initial: queryOnlyPayload, transport, options: { syncUrl: false, httpClient: client } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find('[data-tabula-ai-query-trigger]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-ai-batch-trigger]').exists()).toBe(false)

        await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-mode-switch]').exists()).toBe(false)

        await wrapper.find('[data-tabula-command-palette-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(wrapper.find('[data-tabula-command-item="ai:query"]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-command-item="ai:batch_edits"]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-batch-diff-panel]').exists()).toBe(false)
        wrapper.unmount()

        // 4. Bundle isolation: TableAiBatchEditReview.vue & TableAiAssistantBar.vue emit as async chunks only
        const projectRoot = fs.mkdtempSync(path.join(os.tmpdir(), 'tabula-ai-batch-vite-'))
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
        const entryModules = entryChunk?.moduleIds ?? []
        const asyncModules = chunks.filter((c) => !c.isEntry).flatMap((c) => c.moduleIds)

        for (const lazyFile of ['TableAiBatchEditReview.vue', 'TableAiAssistantBar.vue']) {
            expect(entryModules.some((id) => id.endsWith(`/${lazyFile}`))).toBe(false)
            expect(asyncModules.some((id) => id.endsWith(`/${lazyFile}`))).toBe(true)
        }
    }, 30_000)

    it('stages drafts into useBatchCellEditing without POST /set, preserves manual edits, clears stale proposedDisplay on manual edit, and aborts stale requests', async () => {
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

        const payload = createBatchEditEnabledPayload({
            state: { search: 'acme', page: 2 },
        })
        const { scope, table } = createScopedTable(payload, {
            transport,
            httpClient: client,
            syncUrl: false,
            initialSelectedKeys: ['row_1'],
        })

        expect(table.ai.canBatchEdit.value).toBe(true)

        // Stage a manual dirty cell on row_1:status
        table.toggleBatchEditMode(true)
        table.stageCellChange('row_1', 'status', 'approved', {
            interaction: 'update',
            payload: { value: 'approved' },
        })
        expect(table.dirtyCells.value.get('row_1:status')?.source).toBe('user')
        expect(table.aiStagedCount.value).toBe(0)

        // Re-submit aborts prior in-flight batch-edit request
        const firstPromise = table.ai.requestAiBatchEdits('  mark urgent  ')
        expect(table.ai.batchEditStatus.value).toBe('loading')
        expect(signals).toHaveLength(1)
        expect(signals[0]?.aborted).toBe(false)

        const secondPromise = table.ai.requestAiBatchEdits('  stage status and urgent  ')
        expect(signals[0]?.aborted).toBe(true)
        expect(signals[1]?.aborted).toBe(false)
        await firstPromise

        expect(calls[1]?.url).toBe('/tabula/test-table/ai/batch-edits')
        expect(calls[1]?.method).toBe('POST')
        expect(calls[1]?.body).toMatchObject({
            prompt: 'stage status and urgent',
            selected_row_keys: ['row_1'],
        })
        expect(transport.setCalls).toHaveLength(0)

        const stagingResponse: AiBatchEditStagingResponse = {
            proposal_id: 'prop_batch_1',
            schema_hash: 'mock-schema-hash',
            target_scope: 'selected',
            target_query_patch: null,
            target_chips: [],
            drafts: [
                {
                    row_key: 'row_1',
                    row_label: 'Acme Corp',
                    column: 'status',
                    column_label: 'Status',
                    interaction: 'update',
                    current_value: 'draft',
                    proposed_value: 'needs_review',
                    current_display: 'Draft',
                    proposed_display: 'Needs review',
                    _version: 'v1',
                    requires_confirm: false,
                },
                {
                    row_key: 'row_1',
                    row_label: 'Acme Corp',
                    column: 'is_urgent',
                    column_label: 'Urgent',
                    interaction: 'toggle',
                    current_value: false,
                    proposed_value: true,
                    current_display: 'Off',
                    proposed_display: 'On',
                    _version: 'v1',
                    requires_confirm: true,
                },
            ],
            explanation: 'Staged urgent flag; skipped manual override on status.',
            confidence: 0.92,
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
            capped_at: 50,
        }

        deferreds[1]?.resolve({ status: 200, headers: {}, data: stagingResponse })
        await secondPromise

        expect(table.ai.batchEditStatus.value).toBe('staged')
        expect(table.ai.batchEditPreservedManualCount.value).toBe(1)
        expect(table.dirtyCells.value.get('row_1:status')?.value).toBe('approved')
        expect(table.dirtyCells.value.get('row_1:status')?.source).toBe('user')

        const urgentDraft = table.dirtyCells.value.get('row_1:is_urgent')
        expect(urgentDraft).toMatchObject({
            rowKey: 'row_1',
            column: 'is_urgent',
            interaction: 'toggle',
            value: true,
            originalValue: false,
            payload: { value: true },
            version: 'v1',
            source: 'ai',
            rowLabel: 'Acme Corp',
            columnLabel: 'Urgent',
            currentDisplay: 'Off',
            proposedDisplay: 'On',
            requiresConfirm: true,
        })
        expect(table.aiStagedCount.value).toBe(1)
        expect(transport.setCalls).toHaveLength(0)

        // Manually editing an AI-staged cell overwrites source -> 'user', keeps currentDisplay, and clears stale proposedDisplay
        table.stageCellChange('row_1', 'is_urgent', false, {
            interaction: 'toggle',
            payload: { value: false },
        })
        // Reverting back to originalValue (false) deletes the dirty cell completely
        expect(table.dirtyCells.value.has('row_1:is_urgent')).toBe(false)

        // Stage AI edit on row_2:status, then manually change row_2:status to 'approved'
        await (async () => {
            const p = table.ai.requestAiBatchEdits('set row 2', { useSelection: false })
            deferreds[2]?.resolve({
                status: 200,
                headers: {},
                data: {
                    ...stagingResponse,
                    drafts: [
                        {
                            row_key: 'row_2',
                            row_label: 'Beta LLC',
                            column: 'status',
                            column_label: 'Status',
                            interaction: 'update',
                            current_value: 'draft',
                            proposed_value: 'needs_review',
                            current_display: 'Draft',
                            proposed_display: 'Needs review',
                            _version: 'v2',
                        },
                    ],
                },
            })
            await p
        })()
        expect(calls[2]?.body).not.toHaveProperty('selected_row_keys')
        expect(table.dirtyCells.value.get('row_2:status')?.proposedDisplay).toBe('Needs review')

        table.stageCellChange('row_2', 'status', 'approved', {
            interaction: 'update',
            payload: { value: 'approved' },
        })
        const manuallyOverwritten = table.dirtyCells.value.get('row_2:status')
        expect(manuallyOverwritten?.source).toBe('user')
        expect(manuallyOverwritten?.currentDisplay).toBe('Draft')
        expect(manuallyOverwritten?.proposedDisplay).toBeUndefined()
        expect(manuallyOverwritten?.originalValue).toBe('draft')

        // Manual edit overwrite when overwriteManual: true
        const overwriteReq = table.ai.requestAiBatchEdits('force overwrite', {
            overwriteManual: true,
        })
        deferreds[3]?.resolve({
            status: 200,
            headers: {},
            data: {
                ...stagingResponse,
                drafts: [
                    {
                        row_key: 'row_1',
                        row_label: 'Acme Corp',
                        column: 'status',
                        column_label: 'Status',
                        interaction: 'update',
                        current_value: 'draft',
                        proposed_value: 'needs_review',
                        current_display: 'Draft',
                        proposed_display: 'Needs review',
                        _version: 'v1',
                    },
                ],
            },
        })
        await overwriteReq
        expect(table.dirtyCells.value.get('row_1:status')?.source).toBe('ai')
        expect(table.dirtyCells.value.get('row_1:status')?.value).toBe('needs_review')

        // cancelAiRequests and scope disposal abort in-flight requests
        const cancelReq = table.ai.requestAiBatchEdits('in-flight cancel')
        expect(signals[4]?.aborted).toBe(false)
        table.ai.cancelAiRequests()
        expect(signals[4]?.aborted).toBe(true)
        await cancelReq
        expect(table.ai.batchEditStatus.value).toBe('staged')

        const disposeReq = table.ai.requestAiBatchEdits('in-flight dispose')
        scope.stop()
        expect(signals[5]?.aborted).toBe(true)
        await disposeReq
    })

    it('renders mode switcher, safety note, selection toggle, empty notice, command palette item, and restores focus', async () => {
        const transport = createMockTransport()
        const emptyResponse: AiBatchEditStagingResponse = {
            proposal_id: 'prop_empty',
            schema_hash: 'mock-schema-hash',
            target_scope: 'selected',
            target_query_patch: null,
            target_chips: [],
            drafts: [],
            explanation: 'All selected rows already matched.',
            confidence: 0.95,
            ambiguities: [],
            dropped_edits: [],
            dropped_fields: [],
            skipped_summary: {
                unauthorized_count: 1,
                locked_count: 0,
                validation_failed_count: 0,
                unchanged_count: 4,
            },
            validation_skipped: [],
            total_matching_rows: 5,
            affected_row_count: 0,
            truncated: false,
            capped_at: 50,
        }

        let rejectWithError: TableHttpError | null = null
        const { client, calls } = createStubHttpClient(() => {
            if (rejectWithError) {
                return Promise.reject(rejectWithError)
            }
            return { status: 200, headers: {}, data: emptyResponse }
        })

        const payload = createBatchEditEnabledPayload()
        const wrapper = mount(DataTable, {
            props: {
                initial: payload,
                transport,
                options: {
                    syncUrl: false,
                    httpClient: client,
                    initialSelectedKeys: ['row_1'],
                },
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        // Open via toolbar trigger
        const batchTrigger = wrapper.find('[data-tabula-ai-batch-trigger]')
        expect(batchTrigger.exists()).toBe(true)
        ;(batchTrigger.element as HTMLElement).focus()
        await batchTrigger.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const bar = wrapper.find('[data-tabula-ai-assistant-bar]')
        expect(bar.exists()).toBe(true)
        const modeSwitch = bar.find('[data-tabula-ai-mode-switch]')
        expect(modeSwitch.attributes('role')).toBe('tablist')
        expect(bar.find('[data-tabula-ai-mode="batch_edits"]').attributes('aria-selected')).toBe(
            'true',
        )
        expect(bar.find('[data-tabula-ai-batch-safety-note]').text()).toContain(
            'Drafts only — nothing is saved until you click Save changes.',
        )

        // Selection toggle is shown and checked by default when rows are selected
        const selectionToggle = bar.find<HTMLInputElement>(
            '[data-tabula-ai-limit-selection-checkbox]',
        )
        expect(selectionToggle.exists()).toBe(true)
        expect(selectionToggle.element.checked).toBe(true)
        expect(bar.find('[data-tabula-ai-limit-selection]').text()).toContain(
            'Limit to 1 selected rows',
        )

        // Example prompt submits batch edit with selected_row_keys
        const examplePills = bar.findAll('[data-tabula-ai-example-prompt]')
        expect(examplePills.length).toBeGreaterThan(0)
        await examplePills[0]!.trigger('click')
        await flushPromises()

        expect(calls).toHaveLength(1)
        expect(calls[0]?.url).toBe('/tabula/test-table/ai/batch-edits')
        expect(calls[0]?.body).toMatchObject({
            selected_row_keys: ['row_1'],
        })

        // Informative empty notice renders when drafts.length === 0
        const emptyNotice = bar.find('[data-tabula-ai-batch-empty-notice]')
        expect(emptyNotice.exists()).toBe(true)
        expect(emptyNotice.text()).toContain('4 already matched')
        expect(emptyNotice.text()).toContain('1 skipped due to permissions')

        // Uncheck selection toggle and submit custom prompt -> omits selected_row_keys
        await selectionToggle.setValue(false)
        await bar.find('[data-tabula-ai-prompt-input]').setValue('Mark all draft rows urgent')
        await bar.find('form').trigger('submit')
        await flushPromises()
        expect(calls[1]?.body).not.toHaveProperty('selected_row_keys')

        // Error surfacing on 422 ai_batch_edit_target_required
        rejectWithError = new TableHttpError({
            message: '',
            status: 422,
            code: 'ai_batch_edit_target_required',
            detail: 'Provide a filter or select rows',
        })
        await bar.find('form').trigger('submit')
        await flushPromises()
        expect(bar.find('[data-tabula-ai-error]').text()).toContain(
            'Please specify which rows to edit',
        )
        expect(bar.find('[data-tabula-ai-error-detail]').text()).toBe(
            'Provide a filter or select rows',
        )

        // Keyboard tab switch back to query mode preserves focus on tabs, manages roving tabindex + aria-controls/tabpanel, and supports Home/End
        const queryTab = bar.find('[data-tabula-ai-mode="query"]')
        const batchTab = bar.find('[data-tabula-ai-mode="batch_edits"]')
        const tabPanel = bar.find('[role="tabpanel"]')
        expect(tabPanel.exists()).toBe(true)
        expect(queryTab.attributes('aria-controls')).toBe(tabPanel.attributes('id'))
        expect(batchTab.attributes('aria-controls')).toBe(tabPanel.attributes('id'))
        expect(tabPanel.attributes('aria-labelledby')).toBe(batchTab.attributes('id'))
        expect(batchTab.attributes('tabindex')).toBe('0')
        expect(queryTab.attributes('tabindex')).toBe('-1')

        ;(batchTab.element as HTMLElement).focus()
        await batchTab.trigger('keydown', { key: 'ArrowLeft' })
        await flushPromises()
        expect(queryTab.attributes('aria-selected')).toBe('true')
        expect(queryTab.attributes('tabindex')).toBe('0')
        expect(batchTab.attributes('tabindex')).toBe('-1')
        expect(tabPanel.attributes('aria-labelledby')).toBe(queryTab.attributes('id'))
        expect(document.activeElement).toBe(queryTab.element)

        await queryTab.trigger('keydown', { key: 'ArrowRight' })
        await flushPromises()
        expect(batchTab.attributes('aria-selected')).toBe('true')
        expect(batchTab.attributes('tabindex')).toBe('0')
        expect(queryTab.attributes('tabindex')).toBe('-1')
        expect(document.activeElement).toBe(batchTab.element)

        await batchTab.trigger('keydown', { key: 'Home' })
        await flushPromises()
        expect(queryTab.attributes('aria-selected')).toBe('true')
        expect(document.activeElement).toBe(queryTab.element)

        await queryTab.trigger('keydown', { key: 'End' })
        await flushPromises()
        expect(batchTab.attributes('aria-selected')).toBe('true')
        expect(document.activeElement).toBe(batchTab.element)

        // Explicit pointer click focuses prompt input
        await queryTab.trigger('click')
        await flushPromises()
        expect(queryTab.attributes('aria-selected')).toBe('true')
        expect(document.activeElement).toBe(bar.find('[data-tabula-ai-prompt-input]').element)
        await batchTab.trigger('click')
        await flushPromises()

        ;(bar.find('[data-tabula-ai-prompt-input]').element as HTMLElement).focus()
        await bar.trigger('keydown.escape')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-assistant-bar]').exists()).toBe(false)
        expect(document.activeElement).toBe(batchTrigger.element)

        // Command palette exposes ai:batch_edits and opens bar in batch_edits mode
        await wrapper.find('[data-tabula-command-palette-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        const cmdItem = wrapper.find('[data-tabula-command-item="ai:batch_edits"]')
        expect(cmdItem.exists()).toBe(true)
        await cmdItem.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-mode="batch_edits"]').attributes('aria-selected')).toBe(
            'true',
        )
        wrapper.unmount()

        // When ONLY ai_batch_edits is enabled (ai_query = false), bar opens directly in batch_edits mode without tablist
        const batchOnlyPayload = createBatchEditEnabledPayload({
            schema: {
                capabilities: { ai_query: false, ai_batch_edits: true, batch_cell_editing: true },
                ai: { query: false, batch_edits: true },
            },
        })
        const batchOnlyWrapper = mount(DataTable, {
            props: { initial: batchOnlyPayload, transport, options: { syncUrl: false, httpClient: client } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(batchOnlyWrapper.find('[data-tabula-ai-query-trigger]').exists()).toBe(false)
        await batchOnlyWrapper.find('[data-tabula-ai-batch-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(batchOnlyWrapper.find('[data-tabula-ai-mode-switch]').exists()).toBe(false)
        expect(batchOnlyWrapper.find('[role="tabpanel"]').exists()).toBe(false)
        expect(batchOnlyWrapper.find('[data-tabula-ai-batch-safety-note]').exists()).toBe(true)
        batchOnlyWrapper.unmount()

        // RTL keyboard navigation reverses ArrowLeft/ArrowRight on mode tablist
        const rtlPayload = createBatchEditEnabledPayload({
            schema: { dir: 'rtl' },
        })
        const rtlWrapper = mount(DataTable, {
            props: { initial: rtlPayload, transport, options: { syncUrl: false, httpClient: client } },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()
        await rtlWrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        const rtlQueryTab = rtlWrapper.find('[data-tabula-ai-mode="query"]')
        const rtlBatchTab = rtlWrapper.find('[data-tabula-ai-mode="batch_edits"]')
        ;(rtlQueryTab.element as HTMLElement).focus()
        await rtlQueryTab.trigger('keydown', { key: 'ArrowLeft' })
        await flushPromises()
        expect(rtlBatchTab.attributes('aria-selected')).toBe('true')
        expect(document.activeElement).toBe(rtlBatchTab.element)
        await rtlBatchTab.trigger('keydown', { key: 'ArrowRight' })
        await flushPromises()
        expect(rtlQueryTab.attributes('aria-selected')).toBe('true')
        expect(document.activeElement).toBe(rtlQueryTab.element)
        rtlWrapper.unmount()
    })

    it('gates selection toggle on explicit selectedKeys, handles selectAllMatching safely, and enforces batch_edit_max_changes cap notice', async () => {
        const transport = createMockTransport()
        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: {
                proposal_id: 'prop_sel',
                schema_hash: 'mock-schema-hash',
                target_scope: 'current_view',
                target_query_patch: null,
                target_chips: [],
                drafts: [],
                explanation: 'No drafts.',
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
                total_matching_rows: 2,
                affected_row_count: 0,
                truncated: false,
                capped_at: 1,
            } satisfies AiBatchEditStagingResponse,
        }))

        // 1. selectAllMatching active -> selectedCount > 0 but selectedKeys === [] -> hide limit checkbox, show hint, omit selected_row_keys
        const allMatchingPayload = createBatchEditEnabledPayload({
            schema: {
                capabilities: {
                    batch_cell_editing: true,
                    row_selection: true,
                    select_all_matching: true,
                    ai_query: true,
                    ai_batch_edits: true,
                },
                selection: { enabled: true, select_all_matching: true },
                ai: { batch_edit_max_changes: 50 },
            },
            meta: { total: 120 },
        })
        const allMatchingWrapper = mount(DataTable, {
            props: { initial: allMatchingPayload, transport, options: { syncUrl: false, httpClient: client } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await allMatchingWrapper.find('input[data-tabula-select-all-page]').setValue(true)
        await flushPromises()
        const selectAllMatchingBtn = allMatchingWrapper.find('[data-tabula-select-all-matching]')
        expect(selectAllMatchingBtn.exists()).toBe(true)
        await selectAllMatchingBtn.trigger('click')
        await flushPromises()

        await allMatchingWrapper.find('[data-tabula-ai-batch-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const bar1 = allMatchingWrapper.find('[data-tabula-ai-assistant-bar]')
        expect(bar1.find('[data-tabula-ai-limit-selection]').exists()).toBe(false)
        expect(bar1.find('[data-tabula-ai-select-all-notice]').exists()).toBe(true)
        expect(bar1.find('[data-tabula-ai-select-all-notice]').text()).toContain('Select all matching')

        await bar1.find('[data-tabula-ai-prompt-input]').setValue('Mark draft rows urgent')
        await bar1.find('form').trigger('submit')
        await flushPromises()
        expect(calls).toHaveLength(1)
        expect(calls[0]?.body).not.toHaveProperty('selected_row_keys')
        allMatchingWrapper.unmount()

        // 2. Explicit selection exceeding batch_edit_max_changes -> show cap notice, disable submit while checked, allow submit when unchecked
        const cappedPayload = createBatchEditEnabledPayload({
            schema: {
                ai: { batch_edit_max_changes: 1 },
            },
        })
        const cappedWrapper = mount(DataTable, {
            props: {
                initial: cappedPayload,
                transport,
                options: {
                    syncUrl: false,
                    httpClient: client,
                    initialSelectedKeys: ['row_1', 'row_2'],
                },
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await cappedWrapper.find('[data-tabula-ai-batch-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const bar2 = cappedWrapper.find('[data-tabula-ai-assistant-bar]')
        expect(bar2.find('[data-tabula-ai-limit-selection]').text()).toContain(
            'Limit to 2 selected rows',
        )
        const capNotice = bar2.find('[data-tabula-ai-selection-cap-notice]')
        expect(capNotice.exists()).toBe(true)
        expect(capNotice.text()).toContain('2 rows exceeds the 1-change')

        await bar2.find('[data-tabula-ai-prompt-input]').setValue('Mark urgent')
        const submitBtn = bar2.find<HTMLButtonElement>('[data-tabula-ai-submit]')
        expect(submitBtn.element.disabled).toBe(true)
        await bar2.find('form').trigger('submit')
        await flushPromises()
        expect(calls).toHaveLength(1)

        // Example pills are also blocked while oversized selection is checked
        await bar2.find('[data-tabula-ai-prompt-input]').setValue('')
        const pill = bar2.find<HTMLButtonElement>('[data-tabula-ai-example-prompt]')
        expect(pill.element.disabled).toBe(true)
        await pill.trigger('click')
        await flushPromises()
        expect(calls).toHaveLength(1)

        // Uncheck selection limit -> submit enables once prompt is non-empty and omits selected_row_keys
        await bar2.find('[data-tabula-ai-limit-selection-checkbox]').setValue(false)
        await bar2.find('[data-tabula-ai-prompt-input]').setValue('Mark urgent')
        await flushPromises()
        expect(submitBtn.element.disabled).toBe(false)
        expect(bar2.find('[data-tabula-ai-selection-cap-notice]').text()).toContain(
            'Selection limit unchecked',
        )
        await bar2.find('form').trigger('submit')
        await flushPromises()
        expect(calls).toHaveLength(2)
        expect(calls[1]?.body).not.toHaveProperty('selected_row_keys')
        cappedWrapper.unmount()
    })

    it('renders before -> after diffs and 1-click single-cell revert across all 7 editable cell types', async () => {
        const transport = createMockTransport()
        const stagingResponse: AiBatchEditStagingResponse = {
            proposal_id: 'prop_7_cells',
            schema_hash: 'mock-schema-hash',
            target_scope: 'current_view',
            target_query_patch: null,
            target_chips: [],
            drafts: [
                {
                    row_key: 'r1',
                    row_label: 'INV-100',
                    column: 'notes',
                    column_label: 'Notes',
                    interaction: 'update',
                    current_value: 'Old note',
                    proposed_value: 'Escalated',
                    current_display: 'Old note',
                    proposed_display: 'Escalated',
                    _version: 'v1',
                },
                {
                    row_key: 'r1',
                    row_label: 'INV-100',
                    column: 'qty',
                    column_label: 'Quantity',
                    interaction: 'update',
                    current_value: 2,
                    proposed_value: 5,
                    current_display: '2',
                    proposed_display: '5',
                    _version: 'v1',
                },
                {
                    row_key: 'r1',
                    row_label: 'INV-100',
                    column: 'amount_cents',
                    column_label: 'Amount',
                    interaction: 'update',
                    current_value: 1000,
                    proposed_value: 2500,
                    current_display: '$10.00',
                    proposed_display: '$25.00',
                    _version: 'v1',
                },
                {
                    row_key: 'r1',
                    row_label: 'INV-100',
                    column: 'due_date',
                    column_label: 'Due Date',
                    interaction: 'update',
                    current_value: '2026-01-10',
                    proposed_value: '2026-05-01',
                    current_display: 'Jan 10, 2026',
                    proposed_display: 'May 1, 2026',
                    _version: 'v1',
                },
                {
                    row_key: 'r1',
                    row_label: 'INV-100',
                    column: 'status',
                    column_label: 'Status',
                    interaction: 'update',
                    current_value: 'draft',
                    proposed_value: 'needs_review',
                    current_display: 'Draft',
                    proposed_display: 'Needs review',
                    _version: 'v1',
                },
                {
                    row_key: 'r1',
                    row_label: 'INV-100',
                    column: 'is_urgent',
                    column_label: 'Urgent',
                    interaction: 'toggle',
                    current_value: false,
                    proposed_value: true,
                    current_display: 'Off',
                    proposed_display: 'On',
                    _version: 'v1',
                },
                {
                    row_key: 'r1',
                    row_label: 'INV-100',
                    column: 'approved_flag',
                    column_label: 'Approved',
                    interaction: 'toggle',
                    current_value: false,
                    proposed_value: true,
                    current_display: 'No',
                    proposed_display: 'Yes',
                    _version: 'v1',
                },
            ],
            explanation: 'Updated all 7 editable cell types.',
            confidence: 0.99,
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
            capped_at: 50,
        }

        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: stagingResponse,
        }))

        const payload = createBatchEditEnabledPayload({
            columns: [
                createColumnSchema({
                    key: 'notes',
                    label: 'Notes',
                    component: { name: 'tabula:editable-text', props: {}, interactions: [{ name: 'update' }] },
                }),
                createColumnSchema({
                    key: 'qty',
                    label: 'Quantity',
                    component: { name: 'tabula:editable-number', props: {}, interactions: [{ name: 'update' }] },
                }),
                createColumnSchema({
                    key: 'amount_cents',
                    label: 'Amount',
                    component: {
                        name: 'tabula:editable-money',
                        props: { currency: 'USD', in_cents: true },
                        interactions: [{ name: 'update' }],
                    },
                }),
                createColumnSchema({
                    key: 'due_date',
                    label: 'Due Date',
                    component: { name: 'tabula:editable-date', props: {}, interactions: [{ name: 'update' }] },
                }),
                createColumnSchema({
                    key: 'status',
                    label: 'Status',
                    component: {
                        name: 'tabula:select',
                        props: {
                            options: [
                                { value: 'draft', label: 'Draft' },
                                { value: 'needs_review', label: 'Needs review' },
                            ],
                        },
                        interactions: [{ name: 'update' }],
                    },
                }),
                createColumnSchema({
                    key: 'is_urgent',
                    label: 'Urgent',
                    component: {
                        name: 'tabula:toggle',
                        props: { on_label: 'On', off_label: 'Off' },
                        interactions: [{ name: 'toggle' }],
                    },
                }),
                createColumnSchema({
                    key: 'approved_flag',
                    label: 'Approved',
                    component: {
                        name: 'tabula:checkbox',
                        props: { label: 'Confirmed', true_label: 'Yes', false_label: 'No' },
                        interactions: [{ name: 'toggle' }],
                    },
                }),
            ],
            rows: [
                createTableRow({
                    _key: 'r1',
                    _version: 'v1',
                    cells: {
                        notes: 'Old note',
                        qty: 2,
                        amount_cents: 1000,
                        due_date: '2026-01-10',
                        status: 'draft',
                        is_urgent: false,
                        approved_flag: false,
                    },
                    _interactions: {
                        notes: ['update'],
                        qty: ['update'],
                        amount_cents: ['update'],
                        due_date: ['update'],
                        status: ['update'],
                        is_urgent: ['toggle'],
                        approved_flag: ['toggle'],
                    },
                }),
            ],
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false, httpClient: client } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-batch-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('update everything')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await vi.dynamicImportSettled()
        await flushPromises()

        // All 7 cells are marked dirty + ai-staged and display before -> after diffs
        const dirtyCells = wrapper.findAll('[data-tabula-cell-dirty="true"]')
        expect(dirtyCells).toHaveLength(7)
        const aiStagedCells = wrapper.findAll('[data-tabula-cell-ai-staged="true"]')
        expect(aiStagedCells).toHaveLength(7)
        const diffStrips = wrapper.findAll('[data-tabula-cell-diff]')
        expect(diffStrips).toHaveLength(7)

        const expectedPairs: Array<[string, string]> = [
            ['Old note', 'Escalated'],
            ['2', '5'],
            ['$10.00', '$25.00'],
            ['Jan 10, 2026', 'May 1, 2026'],
            ['Draft', 'Needs review'],
            ['Off', 'On'],
            ['No', 'Yes'],
        ]
        for (const [idx, [before, after]] of expectedPairs.entries()) {
            const text = diffStrips[idx]!.text()
            expect(text).toContain(before)
            expect(text).toContain(after)
            expect(diffStrips[idx]!.find('.sr-only').text()).toBe(
                `Changed from ${before} to ${after}`,
            )
        }

        // 1-click inline single-cell revert removes only that cell
        await diffStrips[0]!.find('[data-tabula-cell-revert]').trigger('click')
        await flushPromises()
        expect(wrapper.findAll('[data-tabula-cell-dirty="true"]')).toHaveLength(6)
        expect(wrapper.find('[data-tabula-batch-count]').text()).toContain('6 unsaved changes')

        // Manual edit fallback diff formatting (without server currentDisplay / proposedDisplay)
        await wrapper.find('[data-tabula-row="r1"] [data-tabula-editable-trigger]').trigger('click')
        const notesInput = wrapper.find('[data-tabula-row="r1"] input[type="text"]')
        await notesInput.setValue('Manual note')
        await notesInput.trigger('keydown', { key: 'Enter' })
        await flushPromises()
        const notesCell = wrapper.find('[data-tabula-row="r1"] [data-tabula-cell-dirty="true"]')
        expect(notesCell.attributes('data-tabula-cell-ai-staged')).toBeUndefined()
        expect(notesCell.find('[data-tabula-cell-diff]').text()).toContain('Old note')
        expect(notesCell.find('[data-tabula-cell-diff]').text()).toContain('Manual note')
        wrapper.unmount()
    })

    it('supports off-page drafts, lazy TableAiBatchEditReview, filter-to-affected without clearing drafts, Discard AI drafts, commit, 409 conflict, and XSS escaping', async () => {
        const transport = createMockTransport()
        const xssPayload = '<img src=x onerror=alert(1)><script>window.__xss=1</script>'
        const stagingResponse: AiBatchEditStagingResponse = {
            proposal_id: 'prop_offpage_1',
            schema_hash: 'mock-schema-hash',
            target_scope: 'query',
            target_query_patch: {
                filters: { status: 'draft' },
            },
            target_chips: [{ type: 'filter', key: 'status', label: 'Status', value_label: 'Draft' }],
            drafts: [
                {
                    row_key: 'row_1',
                    row_label: `Acme ${xssPayload}`,
                    column: 'status',
                    column_label: 'Status',
                    interaction: 'update',
                    current_value: 'draft',
                    proposed_value: 'needs_review',
                    current_display: `Draft ${xssPayload}`,
                    proposed_display: `Needs review ${xssPayload}`,
                    _version: 'v1',
                    requires_confirm: false,
                },
                {
                    row_key: 'row_off_page',
                    row_label: 'OffPage-99',
                    column: 'is_urgent',
                    column_label: 'Urgent',
                    interaction: 'toggle',
                    current_value: false,
                    proposed_value: true,
                    current_display: 'Off',
                    proposed_display: 'On',
                    _version: 'v9',
                    requires_confirm: true,
                },
            ],
            explanation: `Staged edits ${xssPayload}`,
            confidence: 0.9,
            ambiguities: [`Check threshold ${xssPayload}`],
            dropped_edits: [{ column_key: 'secret_ssn', reason: 'column_not_editable' }],
            dropped_fields: ['secret_ssn'],
            skipped_summary: {
                unauthorized_count: 2,
                locked_count: 1,
                validation_failed_count: 1,
                unchanged_count: 3,
            },
            validation_skipped: [
                {
                    row_key: 'row_bad',
                    row_label: `Bad Row ${xssPayload}`,
                    column: 'status',
                    column_label: 'Status',
                    messages: [`Invalid status ${xssPayload}`],
                },
            ],
            total_matching_rows: 100,
            affected_row_count: 2,
            truncated: true,
            capped_at: 50,
        }

        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: stagingResponse,
        }))

        const payload = createBatchEditEnabledPayload({
            schema: {
                default_sort: [{ column: 'customer', direction: 'asc' }],
                tabs: [
                    { key: 'all', label: 'All', badge_tone: 'neutral', defaults: null },
                    { key: 'archived', label: 'Archived', badge_tone: 'muted', defaults: null },
                ],
                filter_presets: [{ key: 'last_7_days', label: 'Last 7 days' }],
            },
            state: {
                search: 'stale search',
                filters: { status: 'approved', legacy_filter: 'old' },
                sort: [{ column: 'customer', direction: 'desc' }],
                tab: 'archived',
                filter_presets: ['last_7_days'],
                group_by: 'status',
                date_start: '2026-01-01',
                date_end: '2026-01-31',
                date_period: 'month',
                page: 3,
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

        // Add one manual edit on row_2:customer first
        await wrapper.find('[data-tabula-batch-toggle]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(wrapper.find('[data-tabula-batch-ai-badge]').exists()).toBe(false)

        await wrapper.find('[data-tabula-row="row_2"] [data-tabula-editable-trigger]').trigger('click')
        const customerInput = wrapper.find('[data-tabula-row="row_2"] input[type="text"]')
        await customerInput.setValue('Beta Updated')
        await customerInput.trigger('keydown', { key: 'Enter' })
        await flushPromises()

        // Trigger AI batch edit staging
        await wrapper.find('[data-tabula-ai-batch-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('stage edits')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await vi.dynamicImportSettled()
        await flushPromises()

        // Verify notices in TableBatchEditBar and that TableAiBatchEditReview is NOT mounted until expanded
        expect(wrapper.find('[data-tabula-batch-count]').text()).toContain('3 unsaved changes')
        expect(wrapper.find('[data-tabula-batch-ai-badge]').text()).toContain('2 AI-staged')
        expect(wrapper.find('[data-tabula-batch-off-page-notice]').text()).toContain(
            '1 staged changes are on other pages',
        )
        expect(wrapper.find('[data-tabula-batch-truncated-notice]').text()).toContain(
            'Capped at 50 changes (100 rows matched)',
        )
        expect(wrapper.find('[data-tabula-batch-skipped-notice]').text()).toContain(
            '2 unauthorized, 1 locked, 1 validation errors, 3 unchanged',
        )
        expect(wrapper.find('[data-tabula-batch-dropped-notice]').text()).toContain('secret_ssn')
        expect(wrapper.find('[data-tabula-batch-diff-panel]').exists()).toBe(false)

        // Filter to affected rows -> uses replace semantics (clears stale search/filters/tab/presets/group_by/date window) without clearing dirtyCells
        await wrapper.find('[data-tabula-batch-filter-affected]').trigger('click')
        await flushPromises()
        expect(transport.getCalls.at(-1)?.state).toMatchObject({
            search: '',
            filters: { status: 'draft' },
            sort: [{ column: 'customer', direction: 'asc' }],
            tab: 'all',
            filter_presets: [],
            group_by: null,
            date_start: null,
            date_end: null,
            date_period: null,
            page: 1,
            cursor: null,
        })
        expect(wrapper.find('[data-tabula-batch-count]').text()).toContain('3 unsaved changes')

        // Expand lazy TableAiBatchEditReview
        const reviewToggle = wrapper.find('[data-tabula-batch-review-toggle]')
        expect(reviewToggle.attributes('aria-expanded')).toBe('false')
        await reviewToggle.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(reviewToggle.attributes('aria-expanded')).toBe('true')

        const diffPanel = wrapper.find('[data-tabula-batch-diff-panel]')
        expect(diffPanel.exists()).toBe(true)
        expect(diffPanel.find('[data-tabula-batch-diff-list]').exists()).toBe(true)
        expect(diffPanel.text()).toContain('OffPage-99')
        expect(diffPanel.find('[data-tabula-batch-confirm-warning]').exists()).toBe(true)
        expect(diffPanel.find('[data-tabula-batch-validation-skipped]').text()).toContain(
            'Invalid status',
        )

        // XSS payload is escaped everywhere (zero raw img or script tags)
        expect(wrapper.findAll('img')).toHaveLength(0)
        expect(wrapper.findAll('script')).toHaveLength(0)
        expect(diffPanel.text()).toContain(xssPayload)
        expect(wrapper.find('[data-tabula-ai-assistant-bar]').text()).toContain(xssPayload)

        // Revert single off-page draft inside TableAiBatchEditReview
        await diffPanel
            .find('[data-tabula-batch-revert-key="row_off_page:is_urgent"]')
            .trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-batch-count]').text()).toContain('2 unsaved changes')
        expect(wrapper.find('[data-tabula-batch-ai-badge]').text()).toContain('1 AI-staged')

        // Discard AI drafts preserves manual edit on row_2:customer
        await wrapper.find('[data-tabula-batch-discard-ai]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-batch-count]').text()).toContain('1 unsaved change')
        expect(wrapper.find('[data-tabula-batch-ai-badge]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-batch-diff-panel]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-row="row_2"] [data-tabula-cell-dirty="true"]').exists()).toBe(
            true,
        )

        // Re-stage AI drafts, test 409 version_conflict preservation + refreshed _version, then successful Save
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(wrapper.find('[data-tabula-batch-count]').text()).toContain('3 unsaved changes')

        transport.enqueueSetResponse(
            new TableHttpError({
                message: 'Version conflict detected',
                status: 409,
                code: 'version_conflict',
                data: {
                    message: 'Version conflict detected',
                    code: 'version_conflict',
                    conflicts: [
                        {
                            index: 1,
                            row_key: 'row_1',
                            column: 'status',
                            row: createTableRow({
                                _key: 'row_1',
                                _version: 'v10',
                                cells: { customer: 'Acme Corp', status: 'draft', is_urgent: false },
                            }),
                        },
                    ],
                },
            }),
        )

        await wrapper.find('[data-tabula-batch-save]').trigger('click')
        await flushPromises()

        // 409 preserves drafts + AI state and updates _version to v10
        expect(wrapper.find('[data-tabula-offline-banner]').text()).toContain(
            'Version conflict detected',
        )
        expect(wrapper.find('[data-tabula-batch-count]').text()).toContain('3 unsaved changes')
        expect(wrapper.find('[data-tabula-batch-ai-badge]').text()).toContain('2 AI-staged')

        const successResponse: BatchComponentInteractionResponse = {
            ok: true,
            count: 3,
            updated_rows: [
                createTableRow({
                    _key: 'row_2',
                    _version: 'v3',
                    cells: { customer: 'Beta Updated', status: 'draft', is_urgent: false },
                }),
                createTableRow({
                    _key: 'row_1',
                    _version: 'v11',
                    cells: { customer: 'Acme Corp', status: 'needs_review', is_urgent: false },
                }),
                createTableRow({
                    _key: 'row_off_page',
                    _version: 'v10',
                    cells: { customer: 'OffPage-99', status: 'draft', is_urgent: true },
                }),
            ],
        }
        transport.enqueueSetResponse(successResponse)

        await wrapper.find('[data-tabula-batch-save]').trigger('click')
        await flushPromises()

        const lastSetCall = transport.setCalls.at(-1)
        expect(lastSetCall?.payload).toEqual({
            operation: 'batch_component_interaction',
            changes: [
                {
                    row_key: 'row_2',
                    column: 'customer',
                    interaction: 'update',
                    payload: { value: 'Beta Updated' },
                    version: 'v2',
                },
                {
                    row_key: 'row_1',
                    column: 'status',
                    interaction: 'update',
                    payload: { value: 'needs_review' },
                    version: 'v10',
                },
                {
                    row_key: 'row_off_page',
                    column: 'is_urgent',
                    interaction: 'toggle',
                    payload: { value: true },
                    version: 'v9',
                },
            ],
        })
        expect(wrapper.find('[data-tabula-batch-count]').text()).toBe('Batch edit')
        expect(wrapper.find('[data-tabula-batch-ai-badge]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-ai-batch-staged-banner]').exists()).toBe(false)
        wrapper.unmount()
    })
})

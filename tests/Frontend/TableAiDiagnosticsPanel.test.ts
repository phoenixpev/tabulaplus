import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, type EffectScope } from 'vue'
import TableAiDiagnosticsPanel from '../../resources/js/components/TableAiDiagnosticsPanel.vue'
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
import type { AiDiagnosticResponse } from '../../resources/js/types/wire'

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

function createDiagnosticsPayload(overrides?: Parameters<typeof createTablePayload>[0]) {
    return createTablePayload({
        ...overrides,
        schema: {
            name: 'orders_diag',
            capabilities: {
                row_selection: true,
                ai_diagnostics: true,
                ...(overrides?.schema?.capabilities ?? {}),
            },
            ai: {
                query: false,
                summarize: false,
                import_assist: false,
                diagnostics: true,
                max_prompt_length: 500,
                merge_mode: 'merge',
                example_prompts: [],
                allow_row_sample: false,
                ...(overrides?.schema?.ai ?? {}),
            },
            tabs: overrides?.schema?.tabs ?? [
                { key: 'all', label: 'All Orders', badge_tone: 'neutral', defaults: null },
                { key: 'pending', label: 'Pending', badge_tone: 'info', defaults: null },
            ],
            ...(overrides?.schema ?? {}),
        },
        columns: overrides?.columns ?? [
            createColumnSchema({ key: 'id', label: 'ID' }),
            createColumnSchema({ key: 'order_number', label: 'Order #', searchable: true }),
            createColumnSchema({ key: 'currency', label: 'Currency' }),
        ],
        filters: overrides?.filters ?? [
            createFilterSchema({
                key: 'currency',
                label: 'Currency',
                type: 'select',
                options: [
                    { value: 'USD', label: 'USD' },
                    { value: 'EUR', label: 'EUR' },
                ],
            }),
        ],
        rows: overrides?.rows ?? [
            createTableRow({ _key: 'tb1_rowA', cells: { id: 1, order_number: 'ORD-101', currency: 'USD' } }),
            createTableRow({ _key: 'tb1_rowB', cells: { id: 2, order_number: 'ORD-102', currency: 'EUR' } }),
        ],
    })
}

describe('TableAiDiagnosticsPanel', () => {
    const activeScopes: EffectScope[] = []

    function createScopedTable(
        ...args: Parameters<typeof useServerTable>
    ): ReturnType<typeof useServerTable> {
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
        window.history.replaceState(null, '', '/')
    })

    afterEach(() => {
        while (activeScopes.length > 0) {
            activeScopes.pop()?.stop()
        }
        vi.restoreAllMocks()
    })

    it('renders privacy badge, blockers, redacted markers, 1-click query_patch remediation with fallback Undo, and dismiss/Escape', async () => {
        const transport = createMockTransport()
        const response: AiDiagnosticResponse = {
            diagnostic_id: 'diag_panel_1',
            mode: 'missing_record',
            status: 'blocked',
            headline: 'Order ORD-2026-0099 is excluded by 2 active view constraints.',
            summary: 'Clearing Currency and switching to All Orders reveals the record.',
            resolved_lookup: [{ column: 'order_number', operator: 'eq', value: 'ORD-2026-0099' }],
            resolved_action: null,
            matched_count: 1,
            blockers: [
                {
                    id: 'blk_filter_currency',
                    category: 'filter',
                    severity: 'blocking',
                    title: 'Active filter: Currency = USD',
                    reason: 'Excluded by active filter Currency = USD.',
                    remediation_hint: 'Clear the Currency filter.',
                    target_key: 'currency',
                    expected_value: 'USD',
                    actual_value: '••••6789',
                    redacted: true,
                    affected_row_keys: [],
                    meta: {},
                },
            ],
            remediations: [
                {
                    id: 'rem_clear_all',
                    kind: 'query_patch',
                    label: 'Clear all blocking constraints',
                    primary: true,
                    verified: true,
                    query_patch: {
                        tab: 'all',
                        filters: { currency: null },
                    },
                    validated_state: null,
                    selection_patch: null,
                },
            ],
            row_diagnostics: [],
            used_ai: true,
            cached: false,
            generated_at: '2026-12-09T01:20:00Z',
        }

        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: response,
        }))

        const payload = createDiagnosticsPayload({
            state: {
                page: 3,
                tab: 'pending',
                filters: { currency: 'USD' },
            },
        })

        const table = createScopedTable(payload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        const wrapper = mount(TableAiDiagnosticsPanel, {
            props: {
                table,
                showUndoFallback: true,
                ui: { aiDiagnosticsPanel: 'custom-diag-panel' },
            },
        })

        // Idle renders nothing
        expect(wrapper.find('[data-tabula-ai-diagnostics-panel]').exists()).toBe(false)

        await table.ai.diagnoseMissingRecord('Why is ORD-2026-0099 missing?')
        await flushPromises()

        const panel = wrapper.find('[data-tabula-ai-diagnostics-panel]')
        expect(panel.exists()).toBe(true)
        expect(panel.attributes('role')).toBe('region')
        expect(panel.attributes('data-tabula-no-print')).toBeDefined()
        expect(panel.classes()).toContain('custom-diag-panel')

        expect(wrapper.find('[data-tabula-ai-diagnostics-privacy-badge]').text()).toBe(
            'Checked inside your authorized view — 0 row values sent to AI',
        )

        const statusEl = wrapper.find('[data-tabula-ai-diagnostics-status]')
        expect(statusEl.attributes('aria-live')).toBe('polite')
        expect(statusEl.attributes('data-tabula-ai-diagnostics-status')).toBe('blocked')
        expect(statusEl.text()).toContain('Order ORD-2026-0099 is excluded')

        const blockerEl = wrapper.find('[data-tabula-ai-diagnostics-blocker]')
        expect(blockerEl.exists()).toBe(true)
        expect(blockerEl.text()).toContain('Active filter: Currency = USD')
        expect(blockerEl.text()).toContain('••••6789')
        expect(wrapper.find('[data-tabula-ai-diagnostics-redacted]').text()).toBe('Redacted')

        // Click 1-click query_patch remediation -> resets page to 1 & exposes fallback Undo
        const remBtn = wrapper.find('[data-tabula-ai-diagnostics-remediate]')
        expect(remBtn.attributes('data-tabula-ai-remediation-id')).toBe('rem_clear_all')
        expect(remBtn.text()).toContain('Verified')
        await remBtn.trigger('click')
        await flushPromises()

        expect(table.queryState.value.tab).toBe('all')
        expect(table.queryState.value.filters).toEqual({})
        expect(table.queryState.value.page).toBe(1)

        const undoBtn = wrapper.find('[data-tabula-ai-undo]')
        expect(undoBtn.exists()).toBe(true)
        await undoBtn.trigger('click')
        await flushPromises()

        expect(table.queryState.value.tab).toBe('pending')
        expect(table.queryState.value.filters).toEqual({ currency: 'USD' })
        expect(table.queryState.value.page).toBe(3)

        // Escape dismisses panel
        await panel.trigger('keydown.escape')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-diagnostics-panel]').exists()).toBe(false)

        // Dismiss button clears diagnostics
        await table.ai.diagnoseMissingRecord('check again')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-diagnostics-panel]').exists()).toBe(true)
        await wrapper.find('[data-tabula-ai-diagnostics-dismiss]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-diagnostics-panel]').exists()).toBe(false)

        wrapper.unmount()
    })

    it('renders Mode 2 row_diagnostics, applies selection_patch remediation, renders opaque not_found_in_scope, and escapes XSS payloads', async () => {
        const transport = createMockTransport()
        const xss = '<img src=x onerror=alert(1)><script>window.__diagXss=1</script>'
        let modeResponse: AiDiagnosticResponse = {
            diagnostic_id: 'diag_mode2',
            mode: 'action_eligibility',
            status: 'blocked',
            headline: `Approve cannot run: ${xss}`,
            summary: `Summary ${xss}`,
            resolved_lookup: [],
            resolved_action: { key: 'approve', label: 'Approve', scope: 'bulk' },
            matched_count: 2,
            blockers: [
                {
                    id: 'blk_mc',
                    category: 'maker_checker_blocked',
                    severity: 'blocking',
                    title: `Maker-checker ${xss}`,
                    reason: `Self-approval denied ${xss}`,
                    remediation_hint: `Deselect row ${xss}`,
                    target_key: 'created_by',
                    expected_value: xss,
                    actual_value: xss,
                    redacted: false,
                    affected_row_keys: ['tb1_rowB'],
                    meta: {},
                },
            ],
            remediations: [
                {
                    id: 'rem_deselect_blocked',
                    kind: 'selection_patch',
                    label: `Deselect blocked row ${xss}`,
                    primary: true,
                    verified: true,
                    query_patch: null,
                    validated_state: null,
                    selection_patch: {
                        operation: 'deselect_rows',
                        row_keys: ['tb1_rowB'],
                    },
                },
            ],
            row_diagnostics: [
                {
                    row_key: 'tb1_rowA',
                    row_label: 'ORD-101',
                    eligible: true,
                    blocker_ids: [],
                    reasons: [],
                },
                {
                    row_key: 'tb1_rowB',
                    row_label: `ORD-102 ${xss}`,
                    eligible: false,
                    blocker_ids: ['blk_mc'],
                    reasons: [`Maker-checker blocked ${xss}`],
                },
            ],
            used_ai: false,
            cached: false,
            generated_at: '2026-12-09T01:20:00Z',
        }
        let nextError: TableHttpError | null = null

        const { client } = createStubHttpClient(() => {
            if (nextError) {
                return Promise.reject(nextError)
            }
            return { status: 200, headers: {}, data: modeResponse }
        })

        const payload = createDiagnosticsPayload()
        const table = createScopedTable(payload, {
            transport,
            httpClient: client,
            syncUrl: false,
            initialSelectedKeys: ['tb1_rowA', 'tb1_rowB'],
        })

        const wrapper = mount(TableAiDiagnosticsPanel, {
            props: { table },
        })

        await table.ai.diagnoseActionEligibility({
            rowKeys: ['tb1_rowA', 'tb1_rowB'],
            actionKey: 'approve',
            actionScope: 'bulk',
        })
        await flushPromises()

        const panel = wrapper.find('[data-tabula-ai-diagnostics-panel]')
        expect(panel.text()).toContain(xss)
        expect(panel.findAll('img')).toHaveLength(0)
        expect(panel.findAll('script')).toHaveLength(0)

        const rowEls = wrapper.findAll('[data-tabula-ai-diagnostics-row]')
        expect(rowEls).toHaveLength(2)
        expect(rowEls[1]?.text()).toContain('Blocked')
        expect(rowEls[1]?.text()).toContain('ORD-102')

        // Toggle row accordion closed & open
        await wrapper.find('[data-tabula-ai-diagnostics-rows-toggle]').trigger('click')
        expect(wrapper.findAll('[data-tabula-ai-diagnostics-row]')).toHaveLength(0)
        await wrapper.find('[data-tabula-ai-diagnostics-rows-toggle]').trigger('click')
        expect(wrapper.findAll('[data-tabula-ai-diagnostics-row]')).toHaveLength(2)

        // Selection patch removes tb1_rowB
        await wrapper.find('[data-tabula-ai-diagnostics-remediate]').trigger('click')
        await flushPromises()
        expect(table.selectedKeys.value).toEqual(['tb1_rowA'])

        // Opaque not_found_in_scope response renders zero blockers/remediations/rows
        modeResponse = {
            diagnostic_id: 'diag_not_found',
            mode: 'missing_record',
            status: 'not_found_in_scope',
            headline: 'No matching record was found in your accessible view.',
            summary: 'No matching record exists in your accessible scope.',
            resolved_lookup: [],
            resolved_action: null,
            matched_count: 0,
            blockers: [],
            remediations: [],
            row_diagnostics: [],
            used_ai: true,
            cached: false,
            generated_at: '2026-12-09T01:20:05Z',
        }
        await table.ai.diagnoseMissingRecord('ORD-OTHER')
        await flushPromises()

        expect(
            wrapper.find('[data-tabula-ai-diagnostics-status]').attributes('data-tabula-ai-diagnostics-status'),
        ).toBe('not_found_in_scope')
        expect(wrapper.findAll('[data-tabula-ai-diagnostics-blocker]')).toHaveLength(0)
        expect(wrapper.findAll('[data-tabula-ai-diagnostics-remediate]')).toHaveLength(0)
        expect(wrapper.findAll('[data-tabula-ai-diagnostics-row]')).toHaveLength(0)

        // Error alert escapes XSS
        nextError = new TableHttpError({
            message: `Error ${xss}`,
            status: 503,
            code: 'ai_driver_unavailable',
            detail: `Detail ${xss}`,
        })
        await table.ai.diagnoseMissingRecord('fail')
        await flushPromises()

        const errAlert = wrapper.find('[data-tabula-ai-diagnostics-error]')
        expect(errAlert.attributes('role')).toBe('alert')
        expect(errAlert.text()).toContain(xss)
        expect(wrapper.find('[data-tabula-ai-diagnostics-error-detail]').text()).toContain(xss)
        expect(errAlert.findAll('img')).toHaveLength(0)
        expect(errAlert.findAll('script')).toHaveLength(0)

        wrapper.unmount()
    })

    it('renders loading/cancel state, already_visible/eligible cards, and hides fallback Undo unless showUndoFallback is true', async () => {
        const transport = createMockTransport()
        const deferreds: Array<ReturnType<typeof createAbortablePromise<TableHttpResponse<AiDiagnosticResponse>>>> = []
        const { client } = createStubHttpClient((req) => {
            const d = createAbortablePromise<TableHttpResponse<AiDiagnosticResponse>>(req.signal)
            deferreds.push(d)
            return d.promise
        })

        const payload = createDiagnosticsPayload({
            state: { filters: { currency: 'USD' } },
        })
        const table = createScopedTable(payload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        const wrapper = mount(TableAiDiagnosticsPanel, {
            props: { table },
        })

        const pendingReq = table.ai.diagnoseMissingRecord('ORD-101')
        await flushPromises()

        expect(wrapper.find('[data-tabula-ai-diagnostics-status]').text()).toBe('Running diagnostics...')
        const cancelBtn = wrapper.find('[data-tabula-ai-diagnostics-cancel]')
        expect(cancelBtn.exists()).toBe(true)
        await cancelBtn.trigger('click')
        await pendingReq
        expect(wrapper.find('[data-tabula-ai-diagnostics-panel]').exists()).toBe(false)

        const visibleReq = table.ai.diagnoseMissingRecord('ORD-101')
        await flushPromises()
        deferreds[1]?.resolve({
            status: 200,
            headers: {},
            data: {
                diagnostic_id: 'diag_vis',
                mode: 'missing_record',
                status: 'already_visible',
                headline: 'ORD-101 is already in your current view.',
                summary: 'No blocking constraints found.',
                resolved_lookup: [],
                resolved_action: null,
                matched_count: 1,
                blockers: [],
                remediations: [
                    {
                        id: 'rem_focus',
                        kind: 'query_patch',
                        label: 'Isolate ORD-101',
                        primary: true,
                        verified: true,
                        query_patch: { search: 'ORD-101' },
                        validated_state: null,
                        selection_patch: null,
                    },
                ],
                row_diagnostics: [],
                used_ai: false,
                cached: false,
                generated_at: '2026-12-09T01:20:00Z',
            },
        })
        await visibleReq
        await flushPromises()

        const statusCard = wrapper.find('[data-tabula-ai-diagnostics-status]')
        expect(statusCard.attributes('data-tabula-ai-diagnostics-status')).toBe('already_visible')
        expect(statusCard.classes()).toContain('border-emerald-300')

        // Applying query_patch with showUndoFallback: false does NOT mount duplicate data-tabula-ai-undo
        await wrapper.find('[data-tabula-ai-diagnostics-remediate]').trigger('click')
        await flushPromises()
        expect(table.ai.queryStatus.value).toBe('applied')
        expect(wrapper.find('[data-tabula-ai-undo]').exists()).toBe(false)

        wrapper.unmount()
    })
})

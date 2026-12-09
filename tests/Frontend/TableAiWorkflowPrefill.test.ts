import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, effectScope, h, nextTick, type EffectScope } from 'vue'
import DataTable from '../../resources/js/components/DataTable.vue'
import TableAiAssistantBar from '../../resources/js/components/TableAiAssistantBar.vue'
import TableExportModal from '../../resources/js/components/TableExportModal.vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import { TabulaPlugin } from '../../resources/js/plugin'
import {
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
    AiAlertPrefill,
    AiExportPrefill,
    AiQueryProposalResponse,
    AiSchedulePrefill,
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

function createPrefillEnabledPayload(overrides?: Parameters<typeof createTablePayload>[0]) {
    const {
        capabilities: capOverrides,
        ai: aiOverrides,
        exports: exportsOverride,
        ...restSchemaOverrides
    } = overrides?.schema ?? {}

    return createTablePayload({
        ...overrides,
        schema: {
            name: 'orders_prefill',
            command_palette: true,
            ...restSchemaOverrides,
            capabilities: {
                row_selection: true,
                exports: true,
                scheduled_reports: true,
                table_alerts: true,
                ai_query: true,
                ai_export_prefill: true,
                ai_schedule_prefill: true,
                ai_alert_prefill: true,
                ...(capOverrides ?? {}),
            },
            ai: {
                query: true,
                summarize: false,
                import_assist: false,
                export_prefill: true,
                schedule_prefill: true,
                alert_prefill: true,
                max_prompt_length: 200,
                merge_mode: 'merge',
                example_prompts: [],
                allow_row_sample: false,
                ...(aiOverrides ?? {}),
            },
            exports:
                exportsOverride !== undefined
                    ? exportsOverride
                    : {
                          formats: [
                              { key: 'csv', label: 'CSV' },
                              { key: 'xlsx', label: 'Excel (.xlsx)' },
                          ],
                          allow_column_selection: true,
                          allow_scope_selection: true,
                          xlsx_layouts: [
                              { key: 'delimited', label: 'Comma-separated' },
                              { key: 'child_sheet', label: 'Separate sheet' },
                              { key: 'slots', label: 'Columns' },
                          ],
                          default_xlsx_layout: 'delimited',
                          governance: null,
                      },
        },
        columns: overrides?.columns ?? [
            createColumnSchema({ key: 'order_number', label: 'Order #' }),
            createColumnSchema({ key: 'status', label: 'Status' }),
            createColumnSchema({ key: 'currency', label: 'Currency' }),
            createColumnSchema({ key: 'total_cents', label: 'Total' }),
        ],
        filters: overrides?.filters ?? [
            createFilterSchema({
                key: 'status',
                label: 'Status',
                type: 'select',
                options: [
                    { value: 'completed', label: 'Completed' },
                    { value: 'unpaid', label: 'Unpaid' },
                    { value: 'pending', label: 'Pending' },
                ],
            }),
            createFilterSchema({
                key: 'currency',
                label: 'Currency',
                type: 'select',
                options: [
                    { value: 'EUR', label: 'EUR' },
                    { value: 'USD', label: 'USD' },
                ],
            }),
        ],
        rows: overrides?.rows ?? [
            createTableRow({
                _key: '101',
                cells: {
                    order_number: 'ORD-101',
                    status: 'completed',
                    currency: 'EUR',
                    total_cents: 12500,
                },
            }),
            createTableRow({
                _key: '102',
                cells: {
                    order_number: 'ORD-102',
                    status: 'unpaid',
                    currency: 'USD',
                    total_cents: 2500000,
                },
            }),
        ],
    })
}

function makeExportProposal(
    overrides: Partial<AiQueryProposalResponse> = {},
): AiQueryProposalResponse {
    const baseState = createPrefillEnabledPayload().state
    return {
        proposal_id: 'prop-export-1',
        schema_hash: 'hash-1',
        patch: {
            filters: { status: 'completed', currency: 'EUR' },
        },
        validated_state: {
            ...baseState,
            filters: { status: 'completed', currency: 'EUR' },
        },
        applied_chips: [
            { type: 'filter', key: 'status', label: 'Status', value_label: 'Completed' },
            { type: 'filter', key: 'currency', label: 'Currency', value_label: 'EUR' },
        ],
        explanation: 'Filter completed EUR orders and prepare an Excel export with child sheet.',
        confidence: 0.96,
        ambiguities: [],
        dropped_fields: [],
        cached: false,
        prefill: {
            kind: 'export',
            chips: [
                { key: 'format', label: 'Format', value_label: 'Excel (.xlsx)' },
                { key: 'scope', label: 'Rows', value_label: 'All filtered rows' },
                { key: 'xlsx_layout', label: 'Excel layout', value_label: 'Separate sheet' },
            ],
            export: {
                format: 'xlsx',
                scope: 'filtered',
                columns: ['order_number', 'status', 'total_cents'],
                xlsx_layout: 'child_sheet',
            },
        },
        ...overrides,
    }
}

describe('FEAT-19 AI Workflow Pre-Fill Frontend', () => {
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
    })

    describe('useTableAi pre-fill capabilities, intent forwarding & staging', () => {
        it('computes canExportPrefill, canSchedulePrefill, and canAlertPrefill strictly from AI and underlying capabilities', () => {
            const transport = createMockTransport()
            const { client } = createStubHttpClient(() => ({
                status: 200,
                headers: {},
                data: {},
            }))

            const disabledTable = createScopedTable(createTablePayload(), {
                transport,
                httpClient: client,
                syncUrl: false,
            }).table

            expect(disabledTable.ai.canExportPrefill.value).toBe(false)
            expect(disabledTable.ai.canSchedulePrefill.value).toBe(false)
            expect(disabledTable.ai.canAlertPrefill.value).toBe(false)

            const missingUnderlying = createScopedTable(
                createPrefillEnabledPayload({
                    schema: {
                        capabilities: {
                            exports: false,
                            scheduled_reports: false,
                            table_alerts: false,
                            ai_export_prefill: true,
                            ai_schedule_prefill: true,
                            ai_alert_prefill: true,
                        },
                    },
                }),
                { transport, httpClient: client, syncUrl: false },
            ).table

            expect(missingUnderlying.ai.canExportPrefill.value).toBe(false)
            expect(missingUnderlying.ai.canSchedulePrefill.value).toBe(false)
            expect(missingUnderlying.ai.canAlertPrefill.value).toBe(false)

            const missingEndpoint = createScopedTable(
                createPrefillEnabledPayload({ endpoints: { ai_query: null } }),
                { transport, httpClient: client, syncUrl: false },
            ).table

            expect(missingEndpoint.ai.canExportPrefill.value).toBe(false)
            expect(missingEndpoint.ai.canSchedulePrefill.value).toBe(false)
            expect(missingEndpoint.ai.canAlertPrefill.value).toBe(false)

            const fullEnabled = createScopedTable(createPrefillEnabledPayload(), {
                transport,
                httpClient: client,
                syncUrl: false,
            }).table

            expect(fullEnabled.ai.canExportPrefill.value).toBe(true)
            expect(fullEnabled.ai.canSchedulePrefill.value).toBe(true)
            expect(fullEnabled.ai.canAlertPrefill.value).toBe(true)
        })

        it('forwards intent only when provided and guards targeted intent submission', async () => {
            const transport = createMockTransport()
            const proposal = makeExportProposal()
            const { client, calls } = createStubHttpClient(() => ({
                status: 200,
                headers: {},
                data: proposal,
            }))

            const payload = createPrefillEnabledPayload({
                schema: {
                    capabilities: {
                        ai_query: false,
                        ai_export_prefill: true,
                        ai_schedule_prefill: false,
                        ai_alert_prefill: false,
                    },
                    ai: {
                        query: false,
                        summarize: false,
                        import_assist: false,
                        export_prefill: true,
                        schedule_prefill: false,
                        alert_prefill: false,
                    },
                },
            })

            const { table } = createScopedTable(payload, {
                transport,
                httpClient: client,
                syncUrl: false,
            })

            expect(table.ai.canQuery.value).toBe(false)
            expect(table.ai.canExportPrefill.value).toBe(true)

            // Blocked targeted intents make zero HTTP requests
            expect(await table.ai.submitAiQuery('filter rows', { intent: 'query' })).toBeNull()
            expect(await table.ai.submitAiQuery('weekly email', { intent: 'schedule' })).toBeNull()
            expect(await table.ai.submitAiQuery('alert me', { intent: 'alert' })).toBeNull()
            expect(calls).toHaveLength(0)

            // Allowed default submission omits 'intent' key
            await table.ai.submitAiQuery('export completed orders')
            expect(calls).toHaveLength(1)
            expect(calls[0]?.body).not.toHaveProperty('intent')

            // Targeted export intent forwards 'intent'
            await table.ai.submitAiQuery('export as xlsx', { intent: 'export' })
            expect(calls).toHaveLength(2)
            expect(calls[1]?.body).toMatchObject({
                prompt: 'export as xlsx',
                intent: 'export',
            })
        })

        it('stages export prefill, applies non-excluded chips, preserves undo, and never auto-executes export/set', async () => {
            const transport = createMockTransport()
            const proposal = makeExportProposal()
            const { client } = createStubHttpClient(() => ({
                status: 200,
                headers: {},
                data: proposal,
            }))

            const payload = createPrefillEnabledPayload({
                state: { page: 2, filters: { currency: 'USD' } },
            })
            const { table } = createScopedTable(payload, {
                transport,
                httpClient: client,
                syncUrl: false,
            })

            const beforeState = JSON.parse(JSON.stringify(table.queryState.value))

            // Empty proposal returns null
            expect(table.ai.applyAiProposalAndStagePrefill()).toBeNull()

            await table.ai.submitAiQuery('export completed eur orders as excel')
            expect(table.ai.pendingExportPrefill.value).toBeNull()
            expect(table.queryState.value).toEqual(beforeState)

            // Exclude currency chip before applying
            table.ai.toggleProposalChip('filter:currency')
            const staged = table.ai.applyAiProposalAndStagePrefill()
            await flushPromises()

            expect(staged?.kind).toBe('export')
            expect(table.ai.pendingExportPrefill.value).toEqual({
                format: 'xlsx',
                scope: 'filtered',
                columns: ['order_number', 'status', 'total_cents'],
                xlsx_layout: 'child_sheet',
            })
            expect(table.ai.proposal.value).toBeNull()
            expect(table.ai.queryStatus.value).toBe('applied')
            expect(table.queryState.value.filters).toEqual({
                currency: 'USD',
                status: 'completed',
            })
            expect(table.ai.previousStateSnapshot.value).toEqual(beforeState)
            expect(transport.exportCalls).toHaveLength(0)
            expect(transport.setCalls).toHaveLength(0)

            table.ai.clearPendingPrefill('export')
            expect(table.ai.pendingExportPrefill.value).toBeNull()

            // Undo still restores exact queryState snapshot
            table.ai.undoLastAiQuery()
            await flushPromises()
            expect(table.queryState.value).toEqual(beforeState)
        })

        it('does not mutate queryState or overwrite previousStateSnapshot on prefill-only or all-excluded proposals', async () => {
            const transport = createMockTransport()
            let nextProposal = makeExportProposal({
                patch: {},
                applied_chips: [],
                explanation: 'Export current rows as CSV.',
                prefill: {
                    kind: 'export',
                    chips: [{ key: 'format', label: 'Format', value_label: 'CSV' }],
                    export: { format: 'csv', scope: 'filtered' },
                },
            })

            const { client } = createStubHttpClient(() => ({
                status: 200,
                headers: {},
                data: nextProposal,
            }))

            const payload = createPrefillEnabledPayload({
                state: { page: 3, search: 'urgent' },
            })
            const { table } = createScopedTable(payload, {
                transport,
                httpClient: client,
                syncUrl: false,
            })

            const initialState = JSON.parse(JSON.stringify(table.queryState.value))

            await table.ai.submitAiQuery('export current view as csv')
            const stagedEmptyPatch = table.ai.applyAiProposalAndStagePrefill()
            await flushPromises()

            expect(stagedEmptyPatch?.kind).toBe('export')
            expect(table.ai.pendingExportPrefill.value).toEqual({
                format: 'csv',
                scope: 'filtered',
            })
            expect(table.queryState.value).toEqual(initialState)
            expect(table.ai.previousStateSnapshot.value).toBeNull()
            expect(table.ai.queryStatus.value).toBe('idle')
            expect(transport.getCalls).toHaveLength(0)

            // Now test all query chips excluded with an existing previousStateSnapshot
            nextProposal = makeExportProposal()
            await table.ai.submitAiQuery('filter completed eur')
            table.ai.applyAiProposal()
            await flushPromises()
            const snapshotBeforeSecond = JSON.parse(
                JSON.stringify(table.ai.previousStateSnapshot.value),
            )
            const stateAfterFirst = JSON.parse(JSON.stringify(table.queryState.value))

            nextProposal = makeExportProposal({
                patch: { filters: { status: 'unpaid' } },
                applied_chips: [
                    { type: 'filter', key: 'status', label: 'Status', value_label: 'Unpaid' },
                ],
                prefill: {
                    kind: 'schedule',
                    chips: [{ key: 'cadence', label: 'Cadence', value_label: 'Daily' }],
                    schedule: {
                        name: 'Daily Orders',
                        format: 'csv',
                        cadence: { preset: 'daily', hour: 9, minute: 0 },
                        timezone: 'UTC',
                        channel: 'mail',
                        recipients: ['self'],
                    },
                },
            })
            await table.ai.submitAiQuery('schedule daily unpaid')
            table.ai.toggleProposalChip('filter:status')
            const stagedSchedule = table.ai.applyAiProposalAndStagePrefill()
            await flushPromises()

            expect(stagedSchedule?.kind).toBe('schedule')
            expect(table.ai.pendingSchedulePrefill.value?.name).toBe('Daily Orders')
            expect(table.queryState.value).toEqual(stateAfterFirst)
            expect(table.ai.previousStateSnapshot.value).toEqual(snapshotBeforeSecond)
            expect(table.ai.queryStatus.value).toBe('applied')
            expect(transport.getCalls).toHaveLength(1)

            table.ai.clearPendingPrefill()
            expect(table.ai.pendingExportPrefill.value).toBeNull()
            expect(table.ai.pendingSchedulePrefill.value).toBeNull()
            expect(table.ai.pendingAlertPrefill.value).toBeNull()
        })

        it('does not wipe active filters, sort, or search on a merge_mode replace prefill-only proposal', async () => {
            const transport = createMockTransport()
            const prefillOnlyProposal = makeExportProposal({
                patch: {},
                applied_chips: [],
                explanation: 'Export current filtered and sorted orders as CSV.',
                prefill: {
                    kind: 'export',
                    chips: [{ key: 'format', label: 'Format', value_label: 'CSV' }],
                    export: { format: 'csv', scope: 'filtered' },
                },
            })

            const { client } = createStubHttpClient(() => ({
                status: 200,
                headers: {},
                data: prefillOnlyProposal,
            }))

            const payload = createPrefillEnabledPayload({
                schema: {
                    ai: {
                        merge_mode: 'replace',
                    },
                },
                state: {
                    page: 2,
                    search: 'priority',
                    filters: { status: 'completed', currency: 'EUR' },
                    sort: [{ column: 'total_cents', direction: 'desc' }],
                },
            })

            const { table } = createScopedTable(payload, {
                transport,
                httpClient: client,
                syncUrl: false,
            })

            const initialState = JSON.parse(JSON.stringify(table.queryState.value))

            await table.ai.submitAiQuery('export current view as csv', { mergeMode: 'replace' })
            const staged = table.ai.applyAiProposalAndStagePrefill()
            await flushPromises()

            expect(staged?.kind).toBe('export')
            expect(table.ai.pendingExportPrefill.value).toEqual({
                format: 'csv',
                scope: 'filtered',
            })
            expect(table.queryState.value).toEqual(initialState)
            expect(table.queryState.value.filters).toEqual({
                status: 'completed',
                currency: 'EUR',
            })
            expect(table.queryState.value.sort).toEqual([
                { column: 'total_cents', direction: 'desc' },
            ])
            expect(table.queryState.value.search).toBe('priority')
            expect(table.ai.previousStateSnapshot.value).toBeNull()
            expect(table.ai.queryStatus.value).toBe('idle')
            expect(transport.getCalls).toHaveLength(0)

            table.ai.clearPendingPrefill('export')
        })

        it('forwards xlsx_layout in useTableExport only when provided', async () => {
            const transport = createMockTransport()
            const blob = new Blob(['ok'], { type: 'application/octet-stream' })
            if (typeof URL.createObjectURL !== 'function') {
                Object.defineProperty(URL, 'createObjectURL', {
                    value: vi.fn(() => 'blob:mock'),
                    configurable: true,
                })
            }
            if (typeof URL.revokeObjectURL !== 'function') {
                Object.defineProperty(URL, 'revokeObjectURL', {
                    value: vi.fn(),
                    configurable: true,
                })
            }
            vi.spyOn(URL, 'createObjectURL').mockReturnValue('blob:mock')
            vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {})

            const { table } = createScopedTable(createPrefillEnabledPayload(), {
                transport,
                syncUrl: false,
            })

            transport.enqueueExportResponse({ mode: 'download', filename: 'a.csv', blob })
            await table.startExport({ format: 'csv', scope: 'filtered' })
            expect('xlsx_layout' in (transport.exportCalls[0]?.payload ?? {})).toBe(false)

            transport.enqueueExportResponse({ mode: 'download', filename: 'b.xlsx', blob })
            await table.startExport({
                format: 'xlsx',
                scope: 'filtered',
                xlsx_layout: 'child_sheet',
            })
            expect(transport.exportCalls[1]?.payload.xlsx_layout).toBe('child_sheet')
        })
    })

    describe('TableAiAssistantBar pre-fill preview, adaptive CTAs & XSS escaping', () => {
        it('renders pre-fill strip, adaptive buttons, emits open-prefill, and escapes XSS payloads', async () => {
            const transport = createMockTransport()
            const xssPayload = '<img src=x onerror=alert(1)><script>window.__xss=1</script>'
            let currentProposal: AiQueryProposalResponse = makeExportProposal()

            const { client } = createStubHttpClient(() => ({
                status: 200,
                headers: {},
                data: currentProposal,
            }))

            const { table } = createScopedTable(createPrefillEnabledPayload(), {
                transport,
                httpClient: client,
                syncUrl: false,
            })

            const wrapper = mount(TableAiAssistantBar, {
                props: { table, open: true },
                global: { plugins: [TabulaPlugin] },
            })

            await table.ai.submitAiQuery('export completed eur')
            await flushPromises()

            const preview = wrapper.find('[data-tabula-ai-prefill-preview]')
            expect(preview.exists()).toBe(true)
            expect(preview.attributes('data-tabula-ai-prefill-kind')).toBe('export')
            expect(wrapper.find('[data-tabula-ai-prefill-chip="format"]').text()).toContain(
                'Excel (.xlsx)',
            )
            expect(wrapper.find('[data-tabula-ai-prefill-chip="xlsx_layout"]').text()).toContain(
                'Separate sheet',
            )
            expect(preview.text()).toContain(
                'Opens the review modal — nothing is exported or saved until you confirm.',
            )

            const primaryBtn = wrapper.find('[data-tabula-ai-apply-prefill="export"]')
            const filtersOnlyBtn = wrapper.find('[data-tabula-ai-apply-filters-only]')
            expect(primaryBtn.exists()).toBe(true)
            expect(primaryBtn.text()).toBe('Apply filters & review export…')
            expect(filtersOnlyBtn.exists()).toBe(true)
            expect(filtersOnlyBtn.text()).toBe('Apply filters only')

            // Live region announces readiness
            expect(wrapper.find('[aria-live="polite"]').text()).toContain('Export')

            // Excluding all query chips disables "Apply filters only" and switches primary CTA to "Review export…"
            await wrapper.find('[data-tabula-ai-proposal-chip="filter:status"]').trigger('click')
            await wrapper.find('[data-tabula-ai-proposal-chip="filter:currency"]').trigger('click')
            await flushPromises()
            expect(filtersOnlyBtn.attributes('disabled')).toBeDefined()
            expect(primaryBtn.text()).toBe('Review export…')

            // Re-enable chips before testing "Apply filters only"
            await wrapper.find('[data-tabula-ai-proposal-chip="filter:status"]').trigger('click')
            await wrapper.find('[data-tabula-ai-proposal-chip="filter:currency"]').trigger('click')
            await flushPromises()
            expect(primaryBtn.text()).toBe('Apply filters & review export…')

            // Clicking "Apply filters only" mutates queryState without emitting open-prefill or staging prefill
            await filtersOnlyBtn.trigger('click')
            await flushPromises()
            expect(wrapper.emitted('open-prefill')).toBeUndefined()
            expect(table.ai.pendingExportPrefill.value).toBeNull()
            expect(table.queryState.value.filters).toEqual({
                status: 'completed',
                currency: 'EUR',
            })

            // Re-submit schedule proposal containing XSS in schedule name & chips, with zero query chips
            currentProposal = {
                proposal_id: 'prop-sched-xss',
                schema_hash: 'hash-1',
                patch: {},
                validated_state: table.queryState.value,
                applied_chips: [],
                explanation: 'Review weekly schedule.',
                confidence: 0.9,
                ambiguities: [],
                dropped_fields: [],
                cached: false,
                prefill: {
                    kind: 'schedule',
                    chips: [{ key: 'cadence', label: 'Cadence', value_label: xssPayload }],
                    schedule: {
                        name: xssPayload,
                        format: 'xlsx',
                        cadence: { preset: 'weekly', day_of_week: 1, hour: 8, minute: 0 },
                        timezone: 'UTC',
                        channel: 'mail',
                        recipients: ['self'],
                    },
                },
            }

            await table.ai.submitAiQuery('schedule xss test')
            await flushPromises()

            const schedPreview = wrapper.find('[data-tabula-ai-prefill-preview]')
            expect(schedPreview.attributes('data-tabula-ai-prefill-kind')).toBe('schedule')
            expect(wrapper.find('[data-tabula-ai-prefill-name]').text()).toBe(xssPayload)
            expect(wrapper.find('[data-tabula-ai-prefill-chip="cadence"]').text()).toContain(
                xssPayload,
            )
            expect(schedPreview.findAll('img')).toHaveLength(0)
            expect(schedPreview.findAll('script')).toHaveLength(0)
            expect(wrapper.find('[data-tabula-ai-apply-filters-only]').exists()).toBe(false)

            const reviewBtn = wrapper.find('[data-tabula-ai-apply-prefill="schedule"]')
            expect(reviewBtn.text()).toBe('Review schedule…')
            await reviewBtn.trigger('click')
            await flushPromises()

            expect(wrapper.emitted('open-prefill')).toEqual([['schedule']])
            expect(table.ai.pendingSchedulePrefill.value?.name).toBe(xssPayload)
            expect(wrapper.find('[aria-live="polite"]').text()).toContain('Scheduled Report')

            wrapper.unmount()
        })

        it('keeps coupled-mode exclusion parity with prefill and announces undo cleanly after open-prefill', async () => {
            const transport = createMockTransport()
            const viewPrefillPayload = createPrefillEnabledPayload({
                schema: {
                    capabilities: {
                        ai_view_navigation: true,
                    },
                    ai: {
                        view_navigation: true,
                    },
                    view_modes: [
                        {
                            key: 'table',
                            label: 'Table',
                            icon: 'list',
                            component: 'tabula:view-table',
                            default: true,
                            date_paginated: false,
                            props: {},
                        },
                        {
                            key: 'gantt',
                            label: 'Gantt',
                            icon: 'clock',
                            component: 'tabula:view-timeline',
                            default: false,
                            date_paginated: true,
                            props: { orientation: 'horizontal' },
                        },
                    ],
                },
            })

            const proposal: AiQueryProposalResponse = makeExportProposal({
                proposal_id: 'prop-view-prefill-1',
                patch: {
                    mode: 'gantt',
                    date_start: '2026-11-01',
                    date_end: '2026-11-30',
                    date_period: 'month',
                    view_options: { orientation: 'horizontal' },
                },
                validated_state: {
                    ...viewPrefillPayload.state,
                    mode: 'gantt',
                    date_start: '2026-11-01',
                    date_end: '2026-11-30',
                    date_period: 'month',
                    view_options: { orientation: 'horizontal' },
                },
                applied_chips: [
                    {
                        type: 'mode',
                        key: 'gantt',
                        label: 'View',
                        value_label: 'Gantt',
                        meta: { view_type: 'gantt', date_paginated: true },
                    },
                    {
                        type: 'date_window',
                        key: 'date_window',
                        label: 'Date window',
                        value_label: 'Nov 2026',
                        meta: { mode: 'gantt' },
                    },
                    {
                        type: 'view_option',
                        key: 'orientation',
                        label: 'Layout',
                        value_label: 'Horizontal',
                        meta: { mode: 'gantt' },
                    },
                ],
                explanation: 'Switch to Gantt for November 2026 and export Excel.',
            })

            const { client } = createStubHttpClient(() => ({
                status: 200,
                headers: {},
                data: proposal,
            }))

            const { table } = createScopedTable(viewPrefillPayload, {
                transport,
                httpClient: client,
                syncUrl: false,
            })

            expect(table.ai.canViewNavigation.value).toBe(true)
            expect(table.ai.canExportPrefill.value).toBe(true)

            const wrapper = mount(TableAiAssistantBar, {
                props: { table, open: true },
                global: { plugins: [TabulaPlugin] },
            })

            const initialState = JSON.parse(JSON.stringify(table.queryState.value))

            // 1. Excluding mode:gantt coupled-disables date_window & view_option, leaving zero applicable query patch
            await table.ai.submitAiQuery('gantt nov 2026 export')
            await flushPromises()

            await wrapper.find('[data-tabula-ai-proposal-chip="mode:gantt"]').trigger('click')
            await flushPromises()

            const primaryBtn = wrapper.find('[data-tabula-ai-apply-prefill="export"]')
            const filtersOnlyBtn = wrapper.find('[data-tabula-ai-apply-filters-only]')
            expect(filtersOnlyBtn.attributes('disabled')).toBeDefined()
            expect(primaryBtn.text()).toBe('Review export…')

            await primaryBtn.trigger('click')
            await flushPromises()

            expect(wrapper.emitted('open-prefill')).toEqual([['export']])
            expect(table.ai.pendingExportPrefill.value?.format).toBe('xlsx')
            expect(table.queryState.value).toEqual(initialState)
            expect(table.ai.previousStateSnapshot.value).toBeNull()
            expect(table.ai.queryStatus.value).toBe('idle')
            expect(transport.getCalls).toHaveLength(0)

            // 2. Applying with chips enabled sets transitionAnnouncement, and Undo clears it so undone_notice announces
            table.ai.clearPendingPrefill('export')
            await table.ai.submitAiQuery('gantt nov 2026 export')
            await flushPromises()

            await wrapper.find('[data-tabula-ai-apply-prefill="export"]').trigger('click')
            await flushPromises()

            const liveRegion = wrapper.find('[aria-live="polite"]')
            expect(liveRegion.text()).toContain('Export:')
            expect(table.ai.queryStatus.value).toBe('applied')
            expect(table.queryState.value.mode).toBe('gantt')

            await wrapper.find('[data-tabula-ai-undo]').trigger('click')
            await flushPromises()

            expect(table.ai.queryStatus.value).toBe('idle')
            expect(table.queryState.value.mode).toBe('table')
            expect(liveRegion.text()).toBe('Reverted last AI query')

            wrapper.unmount()
        })
    })

    describe('TableExportModal prefill hydration, layout selector, DLP notice, fallback & reset', () => {
        it('hydrates format, scope, columns, xlsx_layout, shows DLP reminder, never auto-submits, and resets cleanly', async () => {
            const transport = createMockTransport()
            const payload = createPrefillEnabledPayload({
                schema: {
                    exports: {
                        formats: [
                            { key: 'csv', label: 'CSV' },
                            { key: 'xlsx', label: 'Excel (.xlsx)' },
                        ],
                        allow_column_selection: true,
                        allow_scope_selection: true,
                        xlsx_layouts: [
                            { key: 'delimited', label: 'Comma-separated' },
                            { key: 'child_sheet', label: 'Separate sheet' },
                        ],
                        default_xlsx_layout: 'delimited',
                        governance: {
                            reason: { required: true },
                        },
                    },
                },
            })

            const { table } = createScopedTable(payload, {
                transport,
                syncUrl: false,
            })

            const startExportSpy = vi.spyOn(table, 'startExport')
            const prefill: AiExportPrefill = {
                format: 'xlsx',
                scope: 'selected',
                columns: ['order_number', 'total_cents', 'unknown_secret_col'],
                xlsx_layout: 'child_sheet',
            }

            const wrapper = mount(TableExportModal, {
                props: {
                    table,
                    open: true,
                    prefill,
                },
                global: { plugins: [TabulaPlugin] },
                attachTo: document.body,
            })
            await flushPromises()

            // Never auto-submits on hydration
            expect(startExportSpy).not.toHaveBeenCalled()
            expect(transport.exportCalls).toHaveLength(0)

            // Banner & DLP reminder
            const banner = wrapper.find('[data-tabula-ai-prefill-banner]')
            expect(banner.exists()).toBe(true)
            expect(banner.text()).toContain('Pre-filled by AI — review before exporting')
            expect(wrapper.find('[data-tabula-ai-prefill-dlp-notice]').text()).toContain(
                'Please select or enter an export justification before exporting.',
            )

            // Format, layout, columns, and selected->filtered fallback when selectedCount === 0
            expect(
                wrapper.find<HTMLInputElement>('[data-tabula-export-format="xlsx"]').element.checked,
            ).toBe(true)
            expect(wrapper.find('[data-tabula-export-layout-group]').exists()).toBe(true)
            expect(
                wrapper.find<HTMLInputElement>('[data-tabula-export-layout="child_sheet"]').element
                    .checked,
            ).toBe(true)
            expect(
                wrapper.find<HTMLInputElement>('[data-tabula-export-scope="filtered"]').element
                    .checked,
            ).toBe(true)
            expect(wrapper.find('[data-tabula-ai-prefill-scope-fallback]').exists()).toBe(true)

            expect(
                wrapper.find<HTMLInputElement>('[data-tabula-export-col="order_number"]').element
                    .checked,
            ).toBe(true)
            expect(
                wrapper.find<HTMLInputElement>('[data-tabula-export-col="total_cents"]').element
                    .checked,
            ).toBe(true)
            expect(
                wrapper.find<HTMLInputElement>('[data-tabula-export-col="status"]').element.checked,
            ).toBe(false)

            // Explicit human click submits hydrated export payload
            const blob = new Blob(['xlsx'], { type: 'application/octet-stream' })
            transport.enqueueExportResponse({ mode: 'download', filename: 'orders.xlsx', blob })
            if (typeof URL.createObjectURL !== 'function') {
                Object.defineProperty(URL, 'createObjectURL', {
                    value: vi.fn(() => 'blob:mock'),
                    configurable: true,
                })
            }
            if (typeof URL.revokeObjectURL !== 'function') {
                Object.defineProperty(URL, 'revokeObjectURL', {
                    value: vi.fn(),
                    configurable: true,
                })
            }
            vi.spyOn(URL, 'createObjectURL').mockReturnValue('blob:mock')
            vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {})

            await wrapper.find('[data-tabula-export-submit]').trigger('click')
            await flushPromises()

            expect(transport.exportCalls).toHaveLength(1)
            expect(transport.exportCalls[0]?.payload).toMatchObject({
                format: 'xlsx',
                scope: 'filtered',
                columns: ['order_number', 'total_cents'],
                xlsx_layout: 'child_sheet',
            })

            // Reset restores schema defaults and emits clear-prefill
            await wrapper.find('[data-tabula-ai-prefill-reset]').trigger('click')
            await flushPromises()

            expect(wrapper.emitted('clear-prefill')).toHaveLength(1)
            expect(wrapper.find('[data-tabula-ai-prefill-banner]').exists()).toBe(false)
            expect(wrapper.find('[data-tabula-ai-prefill-scope-fallback]').exists()).toBe(false)
            expect(
                wrapper.find<HTMLInputElement>('[data-tabula-export-format="csv"]').element.checked,
            ).toBe(true)
            expect(wrapper.find('[data-tabula-export-layout-group]').exists()).toBe(false)
            expect(
                wrapper.find<HTMLInputElement>('[data-tabula-export-col="status"]').element.checked,
            ).toBe(true)

            wrapper.unmount()
        })

        it('keeps selected scope when rows are selected and hides xlsx layout group for single layout', async () => {
            const transport = createMockTransport()
            const payload = createPrefillEnabledPayload({
                schema: {
                    exports: {
                        formats: [{ key: 'xlsx', label: 'Excel (.xlsx)' }],
                        allow_column_selection: true,
                        allow_scope_selection: true,
                        xlsx_layouts: [{ key: 'child_sheet', label: 'Separate sheet' }],
                        default_xlsx_layout: 'child_sheet',
                    },
                },
            })

            const { table } = createScopedTable(payload, {
                transport,
                syncUrl: false,
                initialSelectedKeys: ['101'],
            })

            const wrapper = mount(TableExportModal, {
                props: {
                    table,
                    open: true,
                    prefill: {
                        format: 'xlsx',
                        scope: 'selected',
                        xlsx_layout: 'child_sheet',
                    },
                },
                global: { plugins: [TabulaPlugin] },
            })
            await flushPromises()

            expect(
                wrapper.find<HTMLInputElement>('[data-tabula-export-scope="selected"]').element
                    .checked,
            ).toBe(true)
            expect(wrapper.find('[data-tabula-ai-prefill-scope-fallback]').exists()).toBe(false)
            expect(wrapper.find('[data-tabula-export-layout-group]').exists()).toBe(false)

            // Closing via Escape emits clear-prefill and close
            await wrapper.find('[data-tabula-export-modal]').trigger('keydown.escape')
            await flushPromises()
            expect(wrapper.emitted('clear-prefill')).toHaveLength(1)
            expect(wrapper.emitted('close')).toHaveLength(1)

            wrapper.unmount()
        })
    })

    describe('DataTable end-to-end orchestration, FEAT-04 optional bridges & zero-overhead disabled mode', () => {
        it('renders zero prefill UI and skips lazy chunks when AI is disabled', async () => {
            const transport = createMockTransport()
            const payload = createTablePayload({
                schema: {
                    name: 'plain_table',
                    command_palette: true,
                    capabilities: { exports: true },
                    exports: {
                        formats: [{ key: 'csv', label: 'CSV' }],
                        allow_column_selection: true,
                        allow_scope_selection: true,
                    },
                },
            })

            const wrapper = mount(DataTable, {
                props: { initial: payload, transport, options: { syncUrl: false } },
            })
            await vi.dynamicImportSettled()
            await flushPromises()

            expect(wrapper.find('[data-tabula-ai-query-trigger]').exists()).toBe(false)
            expect(wrapper.find('[data-tabula-ai-assistant-bar]').exists()).toBe(false)
            expect(wrapper.find('[data-tabula-export-modal]').exists()).toBe(false)
            expect(wrapper.find('[data-tabula-ai-prefill-preview]').exists()).toBe(false)
            expect(transport.getCalls).toHaveLength(0)

            wrapper.unmount()
        })

        it('allows opening AI bar when query=false and only export_prefill=true, and opens hydrated TableExportModal', async () => {
            const transport = createMockTransport()
            const proposal = makeExportProposal()
            const { client, calls } = createStubHttpClient(() => ({
                status: 200,
                headers: {},
                data: proposal,
            }))

            const payload = createPrefillEnabledPayload({
                schema: {
                    capabilities: {
                        ai_query: false,
                        ai_export_prefill: true,
                        ai_schedule_prefill: false,
                        ai_alert_prefill: false,
                        scheduled_reports: false,
                        table_alerts: false,
                    },
                    ai: {
                        query: false,
                        summarize: false,
                        import_assist: false,
                        export_prefill: true,
                        schedule_prefill: false,
                        alert_prefill: false,
                    },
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

            // Command palette exposes AI entry and Ask AI fallback even when query=false and export_prefill=true
            await wrapper.find('[data-tabula-command-palette-trigger]').trigger('click')
            await vi.dynamicImportSettled()
            await flushPromises()
            expect(wrapper.find('[data-tabula-command-item="ai:query"]').exists()).toBe(true)
            await wrapper
                .find('[data-tabula-command-palette-input]')
                .setValue('export completed euro orders')
            await flushPromises()
            expect(wrapper.find('[data-tabula-command-item="ai:ask-fallback"]').exists()).toBe(true)
            await wrapper.find('[data-tabula-command-palette-close]').trigger('click')
            await flushPromises()

            // Toolbar trigger opens AI bar
            await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
            await vi.dynamicImportSettled()
            await flushPromises()

            await wrapper
                .find('[data-tabula-ai-prompt-input]')
                .setValue('Export completed EUR orders as Excel with child sheet')
            await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
            await flushPromises()

            expect(calls).toHaveLength(1)
            expect(wrapper.find('[data-tabula-ai-prefill-preview]').exists()).toBe(true)

            // Clicking Apply & review export opens TableExportModal hydrated (zero auto-export!)
            await wrapper.find('[data-tabula-ai-apply-prefill="export"]').trigger('click')
            await vi.dynamicImportSettled()
            await flushPromises()

            const modal = wrapper.find('[data-tabula-export-modal]')
            expect(modal.exists()).toBe(true)
            expect(modal.find('[data-tabula-ai-prefill-banner]').exists()).toBe(true)
            expect(
                modal.find<HTMLInputElement>('[data-tabula-export-format="xlsx"]').element.checked,
            ).toBe(true)
            expect(
                modal.find<HTMLInputElement>('[data-tabula-export-layout="child_sheet"]').element
                    .checked,
            ).toBe(true)
            expect(transport.exportCalls).toHaveLength(0)

            // Closing modal clears pendingExportPrefill so re-opening via Export button has no banner
            await modal.trigger('keydown.escape')
            await flushPromises()
            expect(wrapper.find('[data-tabula-export-modal]').exists()).toBe(false)

            await wrapper.find('[data-tabula-export-trigger]').trigger('click')
            await flushPromises()
            expect(wrapper.find('[data-tabula-export-modal]').exists()).toBe(true)
            expect(wrapper.find('[data-tabula-ai-prefill-banner]').exists()).toBe(false)

            wrapper.unmount()
        })

        it('bridges schedule and alert pre-fills to optional registered tabula:schedule-modal and tabula:alerts-modal without auto-submit', async () => {
            const transport = createMockTransport()

            const schedulePrefill: AiSchedulePrefill = {
                name: 'Weekly Unpaid EMEA Invoices',
                format: 'xlsx',
                cadence: { preset: 'weekly', day_of_week: 1, hour: 8, minute: 0 },
                timezone: 'Europe/London',
                channel: 'mail',
                recipients: ['self'],
            }
            const alertPrefill: AiAlertPrefill = {
                name: 'Overdue Pending Orders > $25,000',
                condition: {
                    metric: 'sum:amount_cents',
                    operator: 'gt',
                    threshold: 2500000,
                    only_on_state_change: true,
                    notify_on_recovery: false,
                    cooldown_minutes: 60,
                },
                cadence: { preset: 'hourly', minute: 0 },
                timezone: 'UTC',
                channel: 'mail',
                recipients: ['self'],
            }

            let mode: 'schedule' | 'alert' = 'schedule'
            const { client } = createStubHttpClient(() => {
                const baseState = createPrefillEnabledPayload().state
                const data: AiQueryProposalResponse =
                    mode === 'schedule'
                        ? {
                              proposal_id: 'prop-sched-1',
                              schema_hash: 'hash-1',
                              patch: { filters: { status: 'unpaid' } },
                              validated_state: baseState,
                              applied_chips: [
                                  {
                                      type: 'filter',
                                      key: 'status',
                                      label: 'Status',
                                      value_label: 'Unpaid',
                                  },
                              ],
                              explanation: 'Prepare weekly Excel email report.',
                              confidence: 0.94,
                              ambiguities: [],
                              dropped_fields: [],
                              cached: false,
                              prefill: {
                                  kind: 'schedule',
                                  chips: [
                                      {
                                          key: 'cadence',
                                          label: 'Cadence',
                                          value_label: 'Weekly (Mon 08:00)',
                                      },
                                  ],
                                  schedule: schedulePrefill,
                              },
                          }
                        : {
                              proposal_id: 'prop-alert-1',
                              schema_hash: 'hash-1',
                              patch: { filters: { status: 'pending' } },
                              validated_state: baseState,
                              applied_chips: [
                                  {
                                      type: 'filter',
                                      key: 'status',
                                      label: 'Status',
                                      value_label: 'Pending',
                                  },
                              ],
                              explanation: 'Prepare threshold alert.',
                              confidence: 0.93,
                              ambiguities: [],
                              dropped_fields: [],
                              cached: false,
                              prefill: {
                                  kind: 'alert',
                                  chips: [
                                      {
                                          key: 'condition',
                                          label: 'Condition',
                                          value_label: 'Total > $25,000.00',
                                      },
                                  ],
                                  alert: alertPrefill,
                              },
                          }
                return { status: 200, headers: {}, data }
            })

            const StubScheduleModal = defineComponent({
                name: 'StubScheduleModal',
                props: {
                    table: { type: Object, required: true },
                    open: { type: Boolean, required: true },
                    prefill: { type: Object, default: null },
                    ui: { type: Object, default: undefined },
                },
                emits: ['close', 'clear-prefill'],
                setup(modalProps, { emit }) {
                    return () =>
                        modalProps.open
                            ? h('div', { 'data-tabula-stub-schedule-modal': 'true' }, [
                                  h(
                                      'div',
                                      { 'data-tabula-ai-prefill-banner': 'true' },
                                      String(
                                          (modalProps.prefill as AiSchedulePrefill | null)?.name ??
                                              '',
                                      ),
                                  ),
                                  h(
                                      'span',
                                      { 'data-stub-schedule-tz': 'true' },
                                      String(
                                          (modalProps.prefill as AiSchedulePrefill | null)
                                              ?.timezone ?? '',
                                      ),
                                  ),
                                  h(
                                      'button',
                                      {
                                          type: 'button',
                                          'data-stub-schedule-clear': 'true',
                                          onClick: () => emit('clear-prefill'),
                                      },
                                      'Clear',
                                  ),
                                  h(
                                      'button',
                                      {
                                          type: 'button',
                                          'data-stub-schedule-close': 'true',
                                          onClick: () => emit('close'),
                                      },
                                      'Close',
                                  ),
                              ])
                            : null
                },
            })

            const StubAlertsModal = defineComponent({
                name: 'StubAlertsModal',
                props: {
                    table: { type: Object, required: true },
                    open: { type: Boolean, required: true },
                    prefill: { type: Object, default: null },
                    ui: { type: Object, default: undefined },
                },
                emits: ['close', 'clear-prefill'],
                setup(modalProps, { emit }) {
                    return () =>
                        modalProps.open
                            ? h('div', { 'data-tabula-stub-alerts-modal': 'true' }, [
                                  h(
                                      'div',
                                      { 'data-tabula-ai-prefill-banner': 'true' },
                                      String(
                                          (modalProps.prefill as AiAlertPrefill | null)?.name ?? '',
                                      ),
                                  ),
                                  h(
                                      'span',
                                      { 'data-stub-alert-threshold': 'true' },
                                      String(
                                          (modalProps.prefill as AiAlertPrefill | null)?.condition
                                              .threshold ?? '',
                                      ),
                                  ),
                                  h(
                                      'button',
                                      {
                                          type: 'button',
                                          'data-stub-alert-close': 'true',
                                          onClick: () => emit('close'),
                                      },
                                      'Close',
                                  ),
                              ])
                            : null
                },
            })

            const payload = createPrefillEnabledPayload()
            const wrapper = mount(DataTable, {
                props: {
                    initial: payload,
                    transport,
                    components: {
                        'tabula:schedule-modal': StubScheduleModal,
                        'tabula:alerts-modal': StubAlertsModal,
                    },
                    options: { syncUrl: false, httpClient: client },
                },
                attachTo: document.body,
            })
            await vi.dynamicImportSettled()
            await flushPromises()

            await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
            await vi.dynamicImportSettled()
            await flushPromises()

            // 1. Schedule prefill bridge
            mode = 'schedule'
            await wrapper
                .find('[data-tabula-ai-prompt-input]')
                .setValue('Email me a weekly Excel report every Monday at 8 AM')
            await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
            await flushPromises()

            await wrapper.find('[data-tabula-ai-apply-prefill="schedule"]').trigger('click')
            await nextTick()
            await flushPromises()

            const schedModal = wrapper.find('[data-tabula-stub-schedule-modal]')
            expect(schedModal.exists()).toBe(true)
            expect(schedModal.find('[data-tabula-ai-prefill-banner]').text()).toBe(
                'Weekly Unpaid EMEA Invoices',
            )
            expect(schedModal.find('[data-stub-schedule-tz]').text()).toBe('Europe/London')
            expect(transport.setCalls).toHaveLength(0)

            await schedModal.find('[data-stub-schedule-clear]').trigger('click')
            await flushPromises()
            expect(schedModal.find('[data-tabula-ai-prefill-banner]').text()).toBe('')

            await schedModal.find('[data-stub-schedule-close]').trigger('click')
            await flushPromises()
            expect(wrapper.find('[data-tabula-stub-schedule-modal]').exists()).toBe(false)

            // 2. Alert prefill bridge
            mode = 'alert'
            await wrapper
                .find('[data-tabula-ai-prompt-input]')
                .setValue('Alert me when overdue pending orders exceed $25,000')
            await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
            await flushPromises()

            await wrapper.find('[data-tabula-ai-apply-prefill="alert"]').trigger('click')
            await nextTick()
            await flushPromises()

            const alertsModal = wrapper.find('[data-tabula-stub-alerts-modal]')
            expect(alertsModal.exists()).toBe(true)
            expect(alertsModal.find('[data-tabula-ai-prefill-banner]').text()).toBe(
                'Overdue Pending Orders > $25,000',
            )
            expect(alertsModal.find('[data-stub-alert-threshold]').text()).toBe('2500000')
            expect(transport.setCalls).toHaveLength(0)

            await alertsModal.find('[data-stub-alert-close]').trigger('click')
            await flushPromises()
            expect(wrapper.find('[data-tabula-stub-alerts-modal]').exists()).toBe(false)

            wrapper.unmount()
        })

        it('resolves optional FEAT-04 modals from TabulaPlugin global components registry', async () => {
            const transport = createMockTransport()
            const schedulePrefill: AiSchedulePrefill = {
                name: 'Plugin Bridge Schedule',
                format: 'csv',
                cadence: { preset: 'daily', hour: 7, minute: 30 },
                timezone: 'UTC',
                channel: 'mail',
                recipients: ['self'],
            }
            const { client } = createStubHttpClient(() => ({
                status: 200,
                headers: {},
                data: {
                    proposal_id: 'prop-plugin-sched',
                    schema_hash: 'hash-1',
                    patch: {},
                    validated_state: createPrefillEnabledPayload().state,
                    applied_chips: [],
                    explanation: 'Schedule via plugin registry.',
                    confidence: 0.9,
                    ambiguities: [],
                    dropped_fields: [],
                    cached: false,
                    prefill: {
                        kind: 'schedule',
                        chips: [{ key: 'cadence', label: 'Cadence', value_label: 'Daily 07:30' }],
                        schedule: schedulePrefill,
                    },
                },
            }))

            const PluginScheduleModal = defineComponent({
                name: 'PluginScheduleModal',
                props: {
                    table: { type: Object, required: true },
                    open: { type: Boolean, required: true },
                    prefill: { type: Object, default: null },
                    ui: { type: Object, default: undefined },
                },
                emits: ['close', 'clear-prefill'],
                setup(modalProps) {
                    return () =>
                        modalProps.open
                            ? h(
                                  'div',
                                  { 'data-plugin-schedule-modal': 'true' },
                                  String((modalProps.prefill as AiSchedulePrefill | null)?.name ?? ''),
                              )
                            : null
                },
            })

            const wrapper = mount(DataTable, {
                props: {
                    initial: createPrefillEnabledPayload(),
                    transport,
                    options: { syncUrl: false, httpClient: client },
                },
                global: {
                    plugins: [
                        [
                            TabulaPlugin,
                            {
                                components: {
                                    'tabula:schedule-modal': PluginScheduleModal,
                                },
                            },
                        ],
                    ],
                },
                attachTo: document.body,
            })
            await vi.dynamicImportSettled()
            await flushPromises()

            await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
            await vi.dynamicImportSettled()
            await flushPromises()

            await wrapper.find('[data-tabula-ai-prompt-input]').setValue('daily report')
            await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
            await flushPromises()

            await wrapper.find('[data-tabula-ai-apply-prefill="schedule"]').trigger('click')
            await nextTick()
            await flushPromises()

            const modal = wrapper.find('[data-plugin-schedule-modal]')
            expect(modal.exists()).toBe(true)
            expect(modal.text()).toBe('Plugin Bridge Schedule')

            wrapper.unmount()
        })
    })
})

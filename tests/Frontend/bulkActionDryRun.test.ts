import { flushPromises, mount } from '@vue/test-utils'
import vue from '@vitejs/plugin-vue'
import fs from 'node:fs'
import os from 'node:os'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { build } from 'vite'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, effectScope, h, nextTick } from 'vue'
import DataTable from '../../resources/js/components/DataTable.vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import tabulaVitePlugin from '../../resources/js/vite-plugin.mjs'
import {
    TableHttpError,
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import { createFetchTransport } from '../../resources/js/transports/fetchTransport'
import type { ActionDryRunState } from '../../resources/js/types/components'
import type { ActionDryRunSchema, ActionSchema } from '../../resources/js/types/schema'
import type { TableHttpClient, TableHttpRequest, TableHttpResponse } from '../../resources/js/types/transport'
import type { BulkActionDryRunResponse } from '../../resources/js/types/wire'

const { mockRouter } = vi.hoisted(() => ({
    mockRouter: {
        get: vi.fn(),
        reload: vi.fn(),
        prefetch: vi.fn(),
        visit: vi.fn(),
    },
}))

vi.mock('@inertiajs/vue3', async () => {
    const vue = await import('vue')
    return {
        router: mockRouter,
        Link: vue.defineComponent({
            name: 'InertiaLinkStub',
            props: {
                href: { type: String, required: true },
            },
            setup(props, { attrs, slots }) {
                return () =>
                    vue.h('a', { ...attrs, href: props.href }, slots['default']?.())
            },
        }),
    }
})

vi.mock('virtual:tabula-env', () => ({
    hasTanStackQuery: false,
    createTanStackQueryTransport: undefined,
}))

function createBulkAction(
    overrides: Partial<Extract<ActionSchema, { type: 'function' }>> & { key: string },
): ActionSchema {
    return {
        key: overrides.key,
        label: overrides.label ?? overrides.key,
        icon: overrides.icon ?? null,
        variant: overrides.variant ?? 'default',
        confirm: overrides.confirm ?? null,
        fields: overrides.fields ?? [],
        type: 'function',
        route: null,
        frontend: null,
        ...(overrides.bulk_edit !== undefined ? { bulk_edit: overrides.bulk_edit } : {}),
        ...(overrides.max_records !== undefined ? { max_records: overrides.max_records } : {}),
        ...(overrides.match_columns !== undefined ? { match_columns: overrides.match_columns } : {}),
        ...(overrides.match_reason !== undefined ? { match_reason: overrides.match_reason } : {}),
        ...(overrides.dry_run !== undefined ? { dry_run: overrides.dry_run } : {}),
    }
}

function createDryRunConfig(overrides: Partial<ActionDryRunSchema> = {}): ActionDryRunSchema {
    return {
        enabled: true,
        auto_preview: true,
        live_preview: false,
        live_preview_debounce_ms: 300,
        require_preview: true,
        skip_ineligible: false,
        ...overrides,
    }
}

function createDryRunResponse(
    overrides: Partial<BulkActionDryRunResponse> = {},
): BulkActionDryRunResponse {
    return {
        ok: true,
        action: 'refund',
        eligible_count: 1240,
        skipped_count: 38,
        total_matched_count: 1278,
        evaluated_count: 1278,
        is_sampled: false,
        evaluation_mode: 'row_scan_exact',
        will_queue: false,
        can_execute: true,
        skipped_reasons: [
            { code: 'ineligible:already_refunded', label: 'Already refunded', count: 24 },
            { code: 'unauthorized', label: 'Not authorized for this action', count: 14 },
        ],
        impacts: [
            {
                key: 'amount_cents.sum',
                label: 'Total Refund',
                value: { USD: 4825000, EUR: 1290000 },
                format: 'money',
                in_cents: true,
                tone: 'warning',
            },
            {
                key: 'line_items_count.avg',
                label: 'Avg. Line Items',
                value: 3.4,
                format: 'number',
                tone: 'neutral',
            },
            {
                key: 'refund_rate',
                label: 'Eligible Share',
                value: 97.03,
                format: 'percent',
                tone: 'info',
            },
        ],
        sample_columns: [
            { key: 'invoice_number', label: 'Invoice #' },
            { key: 'customer_name', label: 'Customer' },
            { key: 'amount_cents', label: 'Amount' },
        ],
        sample_rows: [
            {
                _key: 'tb1_row1',
                cells: {
                    invoice_number: 'INV-1042',
                    customer_name: 'Acme Corp',
                    amount_cents: '$125.00',
                },
            },
        ],
        warnings: [],
        blockers: [],
        impact_token: 'tb_dr_fresh_token_1',
        expires_at: '2026-12-08T22:00:00+00:00',
        state_hash: 'hash-1',
        ...overrides,
    }
}

async function settleModal(): Promise<void> {
    await vi.dynamicImportSettled()
    await flushPromises()
    await nextTick()
    await vi.dynamicImportSettled()
    await flushPromises()
}

describe('Bulk Action Dry-Run & Impact Summary Preview (FEAT-02)', () => {
    beforeEach(() => {
        window.history.replaceState(null, '', '/')
        mockRouter.visit.mockReset()
        mockRouter.get.mockReset()
    })

    afterEach(() => {
        vi.useRealTimers()
        vi.restoreAllMocks()
    })

    it('keeps zero-overhead path for actions without dry_run and omits Idempotency-Key on transport.previewAction', async () => {
        const requests: TableHttpRequest[] = []
        const httpClient: TableHttpClient = {
            async request<TResponse = unknown>(
                input: TableHttpRequest,
            ): Promise<TableHttpResponse<TResponse>> {
                requests.push(input)
                return {
                    status: 200,
                    headers: {},
                    data: createDryRunResponse() as TResponse,
                }
            },
        }
        const fetchTransport = createFetchTransport({ httpClient })
        await fetchTransport.previewAction?.('/tabula/orders/action/preview', {
            scope: 'bulk',
            action: 'refund',
            select_all_matching: false,
            keys: ['inv_1'],
            excluded_keys: [],
            input: {},
        })
        expect(requests).toHaveLength(1)
        expect(requests[0]?.method).toBe('POST')
        expect(requests[0]?.idempotencyKey).toBeUndefined()

        const errDrift = new TableHttpError({ status: 409, message: 'Drift', code: 'selection_drift' })
        const errExpired = new TableHttpError({
            status: 409,
            message: 'Expired',
            code: 'preview_expired',
        })
        const errStale = new TableHttpError({ status: 409, message: 'Stale', code: 'preview_stale' })
        expect(errDrift.isSelectionDrift).toBe(true)
        expect(errDrift.isPreviewExpired).toBe(false)
        expect(errExpired.isSelectionDrift).toBe(true)
        expect(errExpired.isPreviewExpired).toBe(true)
        expect(errStale.isSelectionDrift).toBe(true)
        expect(errStale.isPreviewStale).toBe(true)

        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                name: 'orders',
                capabilities: { row_selection: true },
                selection: { enabled: true },
                bulk_actions: [
                    createBulkAction({
                        key: 'archive',
                        label: 'Archive',
                        confirm: { title: 'Archive orders', message: 'Proceed?' },
                    }),
                ],
            },
            rows: [
                createTableRow({ _key: 'o1', cells: { id: 1, name: 'Order 1' }, _bulk_actions: ['archive'] }),
            ],
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })
        await wrapper.find('[data-tabula-row="o1"] [data-tabula-select-cell] input').setValue(true)
        await nextTick()

        await wrapper.find('[data-tabula-bulk-bar] [data-tabula-action="archive"]').trigger('click')
        await settleModal()

        expect(transport.actionPreviewCalls).toHaveLength(0)
        expect(wrapper.find('[data-tabula-dry-run]').exists()).toBe(false)

        await wrapper.find('[data-tabula-action="action-modal"] form').trigger('submit')
        await flushPromises()
        expect(transport.actionCalls).toHaveLength(1)
        expect(transport.actionCalls[0]?.payload).toEqual({
            scope: 'bulk',
            action: 'archive',
            select_all_matching: false,
            keys: ['o1'],
            excluded_keys: [],
            input: {},
        })
        wrapper.unmount()
    })

    it('auto-previews fieldless bulk action, renders formatted KPIs/reasons/samples/warnings, honors skip_ineligible, and commits impact_token without expected_count', async () => {
        const transport = createMockTransport()
        let resolvePreview!: (res: BulkActionDryRunResponse) => void
        transport.setActionPreviewHandler(
            () =>
                new Promise((resolve) => {
                    resolvePreview = resolve
                }),
        )

        const payload = createTablePayload({
            schema: {
                name: 'invoices',
                capabilities: { row_selection: true, select_all_matching: true },
                selection: { enabled: true, select_all_matching: true },
                bulk_actions: [
                    createBulkAction({
                        key: 'refund',
                        label: 'Issue Refunds',
                        variant: 'danger',
                        dry_run: createDryRunConfig({
                            auto_preview: true,
                            skip_ineligible: true,
                        }),
                    }),
                    createBulkAction({
                        key: 'strict_refund',
                        label: 'Strict Refund',
                        dry_run: createDryRunConfig({
                            auto_preview: true,
                            skip_ineligible: false,
                        }),
                    }),
                ],
            },
            columns: [createColumnSchema({ key: 'invoice_number', label: 'Invoice #' })],
            rows: [
                createTableRow({
                    _key: 'inv_1',
                    cells: { invoice_number: 'INV-1042' },
                    _bulk_actions: ['refund', 'strict_refund'],
                }),
                createTableRow({
                    _key: 'inv_2',
                    cells: { invoice_number: 'INV-1043' },
                    _bulk_actions: [],
                }),
            ],
            meta: { mode: 'offset', current_page: 1, per_page: 15, total: 1278, last_page: 86 },
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })

        await wrapper.find('[data-tabula-row="inv_1"] [data-tabula-select-cell] input').setValue(true)
        await wrapper.find('[data-tabula-row="inv_2"] [data-tabula-select-cell] input').setValue(true)
        await nextTick()

        // strict_refund disabled because inv_2 lacks strict_refund in _bulk_actions,
        // while refund remains enabled because skip_ineligible === true
        const strictBtn = wrapper.find('[data-tabula-bulk-bar] [data-tabula-action="strict_refund"]')
        const skipBtn = wrapper.find('[data-tabula-bulk-bar] [data-tabula-action="refund"]')
        expect((strictBtn.element as HTMLButtonElement).disabled).toBe(true)
        expect((skipBtn.element as HTMLButtonElement).disabled).toBe(false)

        await wrapper.find('[data-tabula-select-all-matching]').trigger('click')
        await nextTick()

        await skipBtn.trigger('click')
        await settleModal()

        expect(transport.actionPreviewCalls).toHaveLength(1)
        expect(transport.actionPreviewCalls[0]?.endpoint).toBe('/tabula/test-table/action/preview')
        expect(transport.actionPreviewCalls[0]?.payload).toMatchObject({
            scope: 'bulk',
            action: 'refund',
            select_all_matching: true,
            keys: [],
            excluded_keys: [],
            input: {},
        })

        // Loading skeleton visible while in-flight, Confirm disabled
        const previewEl = wrapper.find('[data-tabula-dry-run]')
        expect(previewEl.exists()).toBe(true)
        expect(previewEl.attributes('data-status')).toBe('loading')
        expect(previewEl.find('[role="status"][aria-busy="true"]').exists()).toBe(true)
        const submitBtn = wrapper.find('[data-tabula-action="action-modal"] button[type="submit"]')
        expect((submitBtn.element as HTMLButtonElement).disabled).toBe(true)

        resolvePreview(
            createDryRunResponse({
                is_sampled: true,
                evaluated_count: 500,
                total_matched_count: 1278,
                will_queue: true,
                warnings: [
                    {
                        code: 'queued_execution',
                        severity: 'warning',
                        message: 'This will run asynchronously in the background for 1,240 invoices.',
                    },
                ],
            }),
        )
        await settleModal()

        expect(previewEl.attributes('data-status')).toBe('ready')
        const countsBar = previewEl.find('[data-tabula-dry-run-counts]')
        expect(countsBar.attributes('data-eligible')).toBe('1240')
        expect(countsBar.attributes('data-skipped')).toBe('38')
        expect(countsBar.text()).toContain('1,240 eligible')
        expect(countsBar.text()).toContain('38 skipped')
        expect(countsBar.text()).toContain('Will run in background queue')

        // Sampling notice & warning
        expect(previewEl.text()).toContain('Evaluated first 500 of 1,278 matching rows')
        expect(previewEl.find('[data-tabula-dry-run-warnings]').text()).toContain(
            'This will run asynchronously in the background for 1,240 invoices.',
        )

        // Multi-currency KPI card & numeric/percent KPI cards
        const moneyImpact = previewEl.find('[data-tabula-dry-run-impact="amount_cents.sum"]')
        expect(moneyImpact.text()).toContain('$48,250.00')
        expect(moneyImpact.text()).toContain('€12,900.00')
        expect(previewEl.find('[data-tabula-dry-run-impact="line_items_count.avg"]').text()).toContain('3.4')
        expect(previewEl.find('[data-tabula-dry-run-impact="refund_rate"]').text()).toContain('97.03%')

        // Skipped breakdown open by default when <= 4 reasons
        const skippedDetails = previewEl.find('[data-tabula-dry-run-skipped-reasons]')
        expect(skippedDetails.attributes('open')).toBeDefined()
        expect(
            skippedDetails.find('[data-tabula-dry-run-skipped-reason="ineligible:already_refunded"]').text(),
        ).toContain('24')

        // Sample rows table
        const samplesEl = previewEl.find('[data-tabula-dry-run-samples]')
        expect(samplesEl.find('caption').text()).toContain('Sample affected rows (showing 1 of 1,240)')
        expect(samplesEl.text()).toContain('INV-1042')
        expect(samplesEl.text()).toContain('Acme Corp')
        expect(samplesEl.text()).toContain('$125.00')

        // Confirm enabled and sends impact_token WITHOUT expected_count
        expect((submitBtn.element as HTMLButtonElement).disabled).toBe(false)
        await wrapper.find('[data-tabula-action="action-modal"] form').trigger('submit')
        await flushPromises()

        expect(transport.actionCalls).toHaveLength(1)
        const commitPayload = transport.actionCalls[0]?.payload
        expect(commitPayload).toMatchObject({
            scope: 'bulk',
            action: 'refund',
            select_all_matching: true,
            impact_token: 'tb_dr_fresh_token_1',
        })
        if (commitPayload?.scope === 'bulk') {
            expect(commitPayload.expected_count).toBeUndefined()
        }

        wrapper.unmount()
    })

    it('handles two-step configure -> preview -> confirm flow with Precognition, 422 errors, Back preserving inputs, and fallback Precognition', async () => {
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                name: 'invoices',
                capabilities: { row_selection: true, precognition: true },
                selection: { enabled: true },
                bulk_actions: [
                    createBulkAction({
                        key: 'refund',
                        label: 'Issue Refunds',
                        fields: [
                            {
                                name: 'reason',
                                label: 'Refund Reason',
                                type: 'text',
                                required: true,
                            },
                            {
                                name: 'percent',
                                label: 'Refund %',
                                type: 'number',
                                default: 100,
                            },
                        ],
                        dry_run: createDryRunConfig({
                            auto_preview: false,
                            live_preview: false,
                            preview_label: 'Calculate Impact',
                        }),
                    }),
                ],
            },
            rows: [
                createTableRow({ _key: 'inv_1', cells: { id: 1, name: 'INV-1' }, _bulk_actions: ['refund'] }),
            ],
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })

        await wrapper.find('[data-tabula-row="inv_1"] [data-tabula-select-cell] input').setValue(true)
        await nextTick()
        await wrapper.find('[data-tabula-bulk-bar] [data-tabula-action="refund"]').trigger('click')
        await settleModal()

        // Step 1: configure -> 0 preview requests on open
        expect(transport.actionPreviewCalls).toHaveLength(0)
        expect(wrapper.find('[data-tabula-dry-run]').exists()).toBe(false)
        const previewBtn = wrapper.find('[data-tabula-dry-run-trigger]')
        expect(previewBtn.exists()).toBe(true)
        expect(previewBtn.text()).toBe('Calculate Impact')

        // Blur triggers Precognition via previewAction (not executeAction)
        const reasonInput = wrapper.find('#tabula-action-field-reason')
        await reasonInput.setValue('duplicate')
        await reasonInput.trigger('blur')
        await flushPromises()
        expect(transport.actionPreviewCalls).toHaveLength(1)
        expect(transport.actionPreviewCalls[0]?.options?.precognition?.validateOnly).toEqual([
            'input.reason',
        ])
        expect(transport.actionCalls).toHaveLength(0)

        // Submit Step 1 -> 422 keeps step in configure and shows field error
        transport.enqueueActionPreviewResponse(
            new TableHttpError({
                status: 422,
                message: 'The given data was invalid.',
                errors: { 'input.percent': ['Percent must not exceed 100.'] },
            }),
        )
        await wrapper.find('[data-tabula-action="action-modal"] form').trigger('submit')
        await flushPromises()

        expect(wrapper.find('[data-tabula-dry-run]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-action-field="percent"]').text()).toContain(
            'Percent must not exceed 100.',
        )

        // Submit Step 1 -> 500 surfaces modal alert without advancing to Step 2
        transport.enqueueActionPreviewResponse(
            new TableHttpError({
                status: 500,
                message: 'Dry-run preview timed out.',
            }),
        )
        await wrapper.find('[data-tabula-action="action-modal"] form').trigger('submit')
        await flushPromises()

        expect(wrapper.find('[data-tabula-dry-run]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-action="action-modal"] [role="alert"]').text()).toContain(
            'Dry-run preview timed out.',
        )

        // Submit Step 1 -> 200 advances to Step 2 preview
        transport.enqueueActionPreviewResponse(
            createDryRunResponse({
                eligible_count: 1,
                skipped_count: 0,
                skipped_reasons: [],
                impact_token: 'tb_dr_step2_token',
            }),
        )
        await wrapper.find('[data-tabula-action="action-modal"] form').trigger('submit')
        await settleModal()

        expect(wrapper.find('[data-tabula-dry-run]').attributes('data-status')).toBe('ready')
        expect(wrapper.find('#tabula-action-field-reason').exists()).toBe(false)

        // Back button returns to configure preserving entered values & clears token readiness
        await wrapper.find('[data-tabula-dry-run-back]').trigger('click')
        await nextTick()
        expect(wrapper.find('[data-tabula-dry-run]').exists()).toBe(false)
        expect((wrapper.find('#tabula-action-field-reason').element as HTMLInputElement).value).toBe(
            'duplicate',
        )

        // Re-preview & confirm
        transport.enqueueActionPreviewResponse(
            createDryRunResponse({
                eligible_count: 1,
                skipped_count: 0,
                skipped_reasons: [],
                impact_token: 'tb_dr_step2_token_2',
            }),
        )
        await wrapper.find('[data-tabula-action="action-modal"] form').trigger('submit')
        await settleModal()

        await wrapper.find('[data-tabula-action="action-modal"] form').trigger('submit')
        await flushPromises()

        expect(transport.actionCalls).toHaveLength(1)
        expect(transport.actionCalls[0]?.payload).toMatchObject({
            scope: 'bulk',
            action: 'refund',
            keys: ['inv_1'],
            impact_token: 'tb_dr_step2_token_2',
            input: { reason: 'duplicate', percent: 100 },
        })
        wrapper.unmount()

        // Precognition fallback to actionEndpoint when action_preview endpoint is null
        const fallbackTransport = createMockTransport()
        const noPreviewPayload = createTablePayload({
            schema: {
                name: 'invoices',
                capabilities: { row_selection: true, precognition: true },
                selection: { enabled: true },
                bulk_actions: [
                    createBulkAction({
                        key: 'refund',
                        label: 'Issue Refunds',
                        fields: [{ name: 'reason', label: 'Reason', type: 'text' }],
                        dry_run: createDryRunConfig({ auto_preview: false, live_preview: false }),
                    }),
                ],
            },
            rows: [createTableRow({ _key: 'inv_1', cells: { id: 1 }, _bulk_actions: ['refund'] })],
            endpoints: { action_preview: null },
        })
        const fallbackWrapper = mount(DataTable, {
            props: { initial: noPreviewPayload, transport: fallbackTransport, options: { syncUrl: false } },
        })
        await fallbackWrapper.find('[data-tabula-row="inv_1"] [data-tabula-select-cell] input').setValue(true)
        await nextTick()
        await fallbackWrapper.find('[data-tabula-bulk-bar] [data-tabula-action="refund"]').trigger('click')
        await settleModal()
        await fallbackWrapper.find('#tabula-action-field-reason').trigger('blur')
        await flushPromises()
        expect(fallbackTransport.actionCalls).toHaveLength(1)
        expect(fallbackTransport.actionCalls[0]?.options?.precognition?.validateOnly).toEqual([
            'input.reason',
        ])
        fallbackWrapper.unmount()
    })

    it('debounces live preview, marks stale immediately, aborts superseded in-flight requests, and cleans up on unmount', async () => {
        vi.useFakeTimers()
        const transport = createMockTransport()
        const capturedSignals: AbortSignal[] = []
        const resolvers: Array<(value: BulkActionDryRunResponse) => void> = []

        transport.setActionPreviewHandler((call) => {
            if (call.options?.signal) {
                capturedSignals.push(call.options.signal)
            }
            return new Promise((resolve) => {
                resolvers.push(resolve)
            })
        })

        const payload = createTablePayload({
            schema: {
                name: 'orders',
                capabilities: { row_selection: true },
                selection: { enabled: true },
                bulk_actions: [
                    createBulkAction({
                        key: 'bulk_discount',
                        label: 'Bulk Discount',
                        bulk_edit: true,
                        fields: [
                            {
                                name: 'percent',
                                label: 'Discount %',
                                type: 'number',
                                default: 10,
                                bulk_edit: true,
                            },
                        ],
                        dry_run: createDryRunConfig({
                            auto_preview: true,
                            live_preview: true,
                            live_preview_debounce_ms: 250,
                        }),
                    }),
                ],
            },
            rows: [
                createTableRow({ _key: 'o1', cells: { id: 1 }, _bulk_actions: ['bulk_discount'] }),
            ],
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })

        await wrapper.find('[data-tabula-row="o1"] [data-tabula-select-cell] input').setValue(true)
        await nextTick()
        await wrapper.find('[data-tabula-bulk-bar] [data-tabula-action="bulk_discount"]').trigger('click')
        await settleModal()

        // Initial auto-preview in flight -> resolve it
        expect(transport.actionPreviewCalls).toHaveLength(1)
        resolvers[0]!(createDryRunResponse({ action: 'bulk_discount', eligible_count: 1, impact_token: 'tb_dr_1' }))
        await settleModal()

        const previewEl = wrapper.find('[data-tabula-dry-run]')
        const confirmBtn = wrapper.find('[data-tabula-action="action-modal"] button[type="submit"]')
        expect(previewEl.attributes('data-status')).toBe('ready')
        expect((confirmBtn.element as HTMLButtonElement).disabled).toBe(false)

        // Check bulk-edit field -> immediately marks stale (Confirm disabled)
        await wrapper.find('[data-tabula-action-field="percent"] input[type="checkbox"]').setValue(true)
        await nextTick()
        expect(previewEl.attributes('data-status')).toBe('stale')
        expect((confirmBtn.element as HTMLButtonElement).disabled).toBe(true)

        // Change value before debounce expires -> only 1 debounced call after 250ms
        await wrapper.find('#tabula-action-field-percent').setValue('20')
        vi.advanceTimersByTime(200)
        expect(transport.actionPreviewCalls).toHaveLength(1)

        vi.advanceTimersByTime(50)
        await nextTick()
        expect(transport.actionPreviewCalls).toHaveLength(2)
        expect(transport.actionPreviewCalls[1]?.payload.input).toEqual({ fields: { percent: '20' } })

        // Type again while request #2 is still in flight -> aborts request #2 immediately!
        await wrapper.find('#tabula-action-field-percent').setValue('35')
        await nextTick()
        expect(capturedSignals[1]?.aborted).toBe(true)
        expect(previewEl.attributes('data-status')).toBe('stale')

        // Even if request #2's stale promise somehow resolves after abort, state stays stale until #3 resolves
        resolvers[1]!(createDryRunResponse({ action: 'bulk_discount', eligible_count: 1, impact_token: 'tb_dr_stale' }))
        await flushPromises()
        expect(previewEl.attributes('data-status')).toBe('stale')

        vi.advanceTimersByTime(250)
        await nextTick()
        expect(transport.actionPreviewCalls).toHaveLength(3)
        expect(transport.actionPreviewCalls[2]?.payload.input).toEqual({ fields: { percent: '35' } })

        resolvers[2]!(createDryRunResponse({ action: 'bulk_discount', eligible_count: 1, impact_token: 'tb_dr_latest' }))
        await settleModal()
        expect(previewEl.attributes('data-status')).toBe('ready')
        expect((confirmBtn.element as HTMLButtonElement).disabled).toBe(false)

        // Typing another change then unmounting cancels pending timer / aborts cleanly
        await wrapper.find('#tabula-action-field-percent').setValue('40')
        wrapper.unmount()
        vi.advanceTimersByTime(500)
        await flushPromises()
        expect(transport.actionPreviewCalls).toHaveLength(3)
    })

    it('disables Confirm when can_execute is false or eligible_count is 0 and retries on preview error', async () => {
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                name: 'orders',
                capabilities: { row_selection: true },
                selection: { enabled: true },
                bulk_actions: [
                    createBulkAction({
                        key: 'refund',
                        label: 'Refund',
                        dry_run: createDryRunConfig({ auto_preview: true }),
                    }),
                ],
            },
            rows: [createTableRow({ _key: 'o1', cells: { id: 1 }, _bulk_actions: ['refund'] })],
        })

        // 1) Error state + Retry button recovery
        transport.enqueueActionPreviewResponse(
            new TableHttpError({ status: 500, message: 'Preview failed temporarily.' }),
        )
        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false, onError: () => {} } },
        })

        await wrapper.find('[data-tabula-row="o1"] [data-tabula-select-cell] input').setValue(true)
        await nextTick()
        await wrapper.find('[data-tabula-bulk-bar] [data-tabula-action="refund"]').trigger('click')
        await settleModal()

        const previewEl = wrapper.find('[data-tabula-dry-run]')
        expect(previewEl.attributes('data-status')).toBe('error')
        expect(previewEl.find('[role="alert"]').text()).toContain('Preview failed temporarily.')
        const confirmBtn = wrapper.find('[data-tabula-action="action-modal"] button[type="submit"]')
        expect((confirmBtn.element as HTMLButtonElement).disabled).toBe(true)

        // Retry with blocker -> Confirm stays disabled
        transport.enqueueActionPreviewResponse(
            createDryRunResponse({
                eligible_count: 1,
                can_execute: false,
                blockers: [
                    {
                        code: 'ineligible_rows_selected',
                        severity: 'blocker',
                        message: 'Deselect ineligible rows before continuing.',
                    },
                ],
            }),
        )
        await previewEl.find('[data-tabula-dry-run-refresh]').trigger('click')
        await settleModal()

        expect(previewEl.attributes('data-status')).toBe('ready')
        const blockers = previewEl.find('[data-tabula-dry-run-blockers]')
        expect(blockers.attributes('role')).toBe('alert')
        expect(blockers.text()).toContain('Deselect ineligible rows before continuing.')
        expect((confirmBtn.element as HTMLButtonElement).disabled).toBe(true)

        // Zero eligible count also disables Confirm
        transport.enqueueActionPreviewResponse(
            createDryRunResponse({
                eligible_count: 0,
                can_execute: true,
                blockers: [],
            }),
        )
        await wrapper.find('[data-tabula-action="action-modal"] button[aria-label="Close"]').trigger('click')
        await nextTick()
        await wrapper.find('[data-tabula-bulk-bar] [data-tabula-action="refund"]').trigger('click')
        await settleModal()

        expect((wrapper.find('[data-tabula-action="action-modal"] button[type="submit"]').element as HTMLButtonElement).disabled).toBe(true)
        wrapper.unmount()
    })

    it('recovers from 409 selection_drift, preview_expired, and preview_stale without blind retry', async () => {
        for (const conflictCase of [
            {
                code: 'selection_drift' as const,
                message: 'The matching rows changed before confirmation.',
                expected_count: 5,
                actual_count: 4,
                drift_reason: 'count_changed' as const,
            },
            {
                code: 'preview_expired' as const,
                message: 'This impact preview has expired.',
                expected_count: 5,
                actual_count: 5,
                drift_reason: 'preview_expired' as const,
            },
            {
                code: 'preview_stale' as const,
                message: 'Action inputs changed after preview.',
                expected_count: 5,
                actual_count: 5,
                drift_reason: 'input_changed' as const,
            },
        ]) {
            const transport = createMockTransport()
            const payload = createTablePayload({
                schema: {
                    name: 'orders',
                    capabilities: { row_selection: true },
                    selection: { enabled: true },
                    bulk_actions: [
                        createBulkAction({
                            key: 'refund',
                            label: 'Refund',
                            dry_run: createDryRunConfig({ auto_preview: true }),
                        }),
                    ],
                },
                rows: [createTableRow({ _key: 'o1', cells: { id: 1 }, _bulk_actions: ['refund'] })],
            })

            const wrapper = mount(DataTable, {
                props: { initial: payload, transport, options: { syncUrl: false } },
            })
            await wrapper.find('[data-tabula-row="o1"] [data-tabula-select-cell] input').setValue(true)
            await nextTick()

            transport.enqueueActionPreviewResponse(
                createDryRunResponse({ eligible_count: 5, impact_token: 'tb_dr_initial' }),
            )
            await wrapper.find('[data-tabula-bulk-bar] [data-tabula-action="refund"]').trigger('click')
            await settleModal()

            transport.enqueueActionResponse(
                new TableHttpError({
                    status: 409,
                    code: conflictCase.code,
                    message: conflictCase.message,
                    data: {
                        ...conflictCase,
                        preview_required: true,
                    },
                }),
            )

            await wrapper.find('[data-tabula-action="action-modal"] form').trigger('submit')
            await flushPromises()

            const driftAlert = wrapper.find('[data-tabula-selection-drift]')
            expect(driftAlert.exists()).toBe(true)
            expect(driftAlert.attributes('role')).toBe('alert')
            expect(driftAlert.text()).toContain(conflictCase.message)
            expect(wrapper.find('[data-tabula-dry-run]').attributes('data-status')).toBe('stale')

            const confirmBtn = wrapper.find('[data-tabula-action="action-modal"] button[type="submit"]')
            expect((confirmBtn.element as HTMLButtonElement).disabled).toBe(true)

            // Refresh Preview CTA obtains a fresh token and clears drift
            transport.enqueueActionPreviewResponse(
                createDryRunResponse({
                    eligible_count: conflictCase.actual_count,
                    impact_token: 'tb_dr_refreshed',
                }),
            )
            await wrapper.find('[data-tabula-dry-run-refresh]').trigger('click')
            await settleModal()

            expect(wrapper.find('[data-tabula-selection-drift]').exists()).toBe(false)
            expect(wrapper.find('[data-tabula-dry-run]').attributes('data-status')).toBe('ready')
            expect((confirmBtn.element as HTMLButtonElement).disabled).toBe(false)

            await wrapper.find('[data-tabula-action="action-modal"] form').trigger('submit')
            await flushPromises()
            expect(transport.actionCalls[1]?.payload).toMatchObject({
                impact_token: 'tb_dr_refreshed',
            })

            wrapper.unmount()
        }
    })

    it('supports WCAG 2.2 AA attributes, RTL logical classes, ui.dryRunPreview, and custom #action-dry-run-preview slot', async () => {
        const transport = createMockTransport()
        const rtlPayload = createTablePayload({
            schema: {
                name: 'orders',
                dir: 'rtl',
                capabilities: { row_selection: true },
                selection: { enabled: true },
                bulk_actions: [
                    createBulkAction({
                        key: 'refund',
                        label: 'Refund',
                        dry_run: createDryRunConfig({ auto_preview: true }),
                    }),
                ],
            },
            rows: [createTableRow({ _key: 'o1', cells: { id: 1 }, _bulk_actions: ['refund'] })],
        })

        // 1) Built-in component with RTL + ui.dryRunPreview
        transport.enqueueActionPreviewResponse(
            createDryRunResponse({
                eligible_count: 1,
                skipped_count: 2,
                skipped_reasons: [
                    { code: 'r1', label: 'Reason 1', count: 1 },
                    { code: 'r2', label: 'Reason 2', count: 1 },
                    { code: 'r3', label: 'Reason 3', count: 0 },
                    { code: 'r4', label: 'Reason 4', count: 0 },
                    { code: 'r5', label: 'Reason 5', count: 0 },
                ],
            }),
        )

        const rtlWrapper = mount(DataTable, {
            props: {
                initial: rtlPayload,
                transport,
                ui: { dryRunPreview: 'custom-dry-run-class' },
                options: { syncUrl: false },
            },
        })
        await rtlWrapper.find('[data-tabula-row="o1"] [data-tabula-select-cell] input').setValue(true)
        await nextTick()
        await rtlWrapper.find('[data-tabula-bulk-bar] [data-tabula-action="refund"]').trigger('click')
        await settleModal()

        expect(rtlWrapper.find('section[data-tabula-table="orders"]').attributes('dir')).toBe('rtl')
        const dialog = rtlWrapper.find('[role="dialog"]')
        expect(dialog.exists()).toBe(true)
        expect(dialog.attributes('aria-modal')).toBe('true')

        const previewEl = rtlWrapper.find('[data-tabula-dry-run]')
        expect(previewEl.classes()).toContain('custom-dry-run-class')
        expect(previewEl.classes()).toContain('text-start')
        expect(previewEl.find('[aria-live="polite"]').text()).toContain('1 eligible')

        // > 4 reasons collapses details by default
        expect(previewEl.find('[data-tabula-dry-run-skipped-reasons]').attributes('open')).toBeUndefined()
        rtlWrapper.unmount()

        // 2) Custom #action-dry-run-preview slot forwarded through DataTable -> DataTableContent -> TableActionModal
        const slotTransport = createMockTransport()
        slotTransport.enqueueActionPreviewResponse(
            createDryRunResponse({ eligible_count: 1, impact_token: 'tb_dr_slot' }),
        )
        const SlotHost = defineComponent({
            setup() {
                return () =>
                    h(
                        DataTable,
                        { initial: rtlPayload, transport: slotTransport, options: { syncUrl: false } },
                        {
                            'action-dry-run-preview': ({
                                dialog: slotDialog,
                                dryRun,
                                refreshPreview,
                            }: {
                                dialog: { action: ActionSchema }
                                dryRun: ActionDryRunState
                                refreshPreview: () => Promise<BulkActionDryRunResponse | null>
                            }) =>
                                h('div', { class: 'custom-dry-run-slot' }, [
                                    h('span', `Slot:${slotDialog.action.key}:${dryRun.status}`),
                                    h(
                                        'button',
                                        {
                                            type: 'button',
                                            class: 'slot-refresh-btn',
                                            onClick: () => void refreshPreview(),
                                        },
                                        'Slot Refresh',
                                    ),
                                ]),
                        },
                    )
            },
        })

        const slotWrapper = mount(SlotHost)
        await slotWrapper.find('[data-tabula-row="o1"] [data-tabula-select-cell] input').setValue(true)
        await nextTick()
        await slotWrapper.find('[data-tabula-bulk-bar] [data-tabula-action="refund"]').trigger('click')
        await settleModal()

        expect(slotWrapper.find('.custom-dry-run-slot').text()).toContain('Slot:refund:ready')
        slotTransport.enqueueActionPreviewResponse(
            createDryRunResponse({ eligible_count: 2, impact_token: 'tb_dr_slot_2' }),
        )
        await slotWrapper.find('.slot-refresh-btn').trigger('click')
        await settleModal()
        expect(slotTransport.actionPreviewCalls).toHaveLength(2)
        slotWrapper.unmount()
    })

    it('formats scalar money, formatted overrides, help text, sql_exact without clutter, explicit-key skip_ineligible, and blocks blind acceptDrift on 409', async () => {
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                name: 'orders',
                capabilities: { row_selection: true },
                selection: { enabled: true },
                bulk_actions: [
                    createBulkAction({
                        key: 'refund',
                        label: 'Refund',
                        dry_run: createDryRunConfig({
                            auto_preview: true,
                            skip_ineligible: true,
                        }),
                    }),
                ],
            },
            rows: [
                createTableRow({ _key: 'o1', cells: { id: 1 }, _bulk_actions: ['refund'] }),
                createTableRow({ _key: 'o2', cells: { id: 2 }, _bulk_actions: [] }),
            ],
        })

        const scope = effectScope()
        const table = scope.run(() => useServerTable(payload, { transport, syncUrl: false }))!
        table.toggleRowSelection(payload.data[0]!, true)
        table.toggleRowSelection(payload.data[1]!, true)

        transport.enqueueActionPreviewResponse(
            createDryRunResponse({
                evaluation_mode: 'sql_exact',
                eligible_count: 1,
                skipped_count: 1,
                skipped_reasons: [{ code: 'ineligible', label: 'Not eligible', count: 1 }],
                impacts: [
                    {
                        key: 'fee',
                        label: 'Processing Fee',
                        value: 1250,
                        format: 'money',
                        currency: 'EUR',
                        in_cents: true,
                        help: 'Estimated processor fee',
                    },
                    {
                        key: 'custom',
                        label: 'Override Metric',
                        value: 42,
                        formatted: '42 batches',
                    },
                ],
                sample_rows: [],
                warnings: [],
                blockers: [],
                impact_token: 'tb_dr_explicit_1',
            }),
        )

        await table.triggerAction(payload.schema.bulk_actions[0]!, 'bulk')
        await flushPromises()

        expect(transport.actionPreviewCalls[0]?.payload).toMatchObject({
            scope: 'bulk',
            select_all_matching: false,
            keys: ['o1', 'o2'],
        })

        // Simulated 409 -> even direct submitActionDialog(true) is blocked until refreshed
        transport.enqueueActionResponse(
            new TableHttpError({
                status: 409,
                code: 'selection_drift',
                message: 'Rows changed.',
                data: {
                    message: 'Rows changed.',
                    code: 'selection_drift',
                    expected_count: 1,
                    actual_count: 2,
                    preview_required: true,
                },
            }),
        )
        await table.submitActionDialog()
        expect(transport.actionCalls).toHaveLength(1)
        expect(table.actionDryRun.value?.status).toBe('stale')
        expect(table.selectionDrift.value?.code).toBe('selection_drift')

        await table.submitActionDialog(true)
        expect(transport.actionCalls).toHaveLength(1)

        scope.stop()

        // Scalar money, formatted override, help text, and empty skipped/samples rendering in DataTable
        const uiTransport = createMockTransport()
        uiTransport.enqueueActionPreviewResponse(
            createDryRunResponse({
                evaluation_mode: 'sql_exact',
                eligible_count: 2,
                skipped_count: 0,
                skipped_reasons: [],
                impacts: [
                    {
                        key: 'fee',
                        label: 'Processing Fee',
                        value: 1250,
                        format: 'money',
                        currency: 'EUR',
                        in_cents: true,
                        help: 'Estimated processor fee',
                    },
                    {
                        key: 'custom',
                        label: 'Override Metric',
                        value: 42,
                        formatted: '42 batches',
                    },
                    {
                        key: 'amount_with_unknown_currency',
                        label: 'Refunds with Missing Currency',
                        value: { USD: 4825000, UNKNOWN: 1500 },
                        format: 'money',
                        in_cents: true,
                    },
                    {
                        key: 'status_breakdown',
                        label: 'By Status',
                        value: { pending: 4, paid: 1200, USD: 12 },
                    },
                    {
                        key: 'tier_share',
                        label: 'Share by Tier',
                        value: { free: 62.5, pro: 37.5 },
                        format: 'percent',
                    },
                    {
                        key: 'empty_map',
                        label: 'Empty Breakdown',
                        value: {},
                    },
                ],
                sample_rows: [],
                warnings: [],
                blockers: [],
            }),
        )
        const wrapper = mount(DataTable, {
            props: { initial: payload, transport: uiTransport, options: { syncUrl: false } },
        })
        await wrapper.find('[data-tabula-row="o1"] [data-tabula-select-cell] input').setValue(true)
        await nextTick()
        await wrapper.find('[data-tabula-bulk-bar] [data-tabula-action="refund"]').trigger('click')
        await settleModal()

        const previewEl = wrapper.find('[data-tabula-dry-run]')
        expect(previewEl.find('[data-tabula-dry-run-impact="fee"]').text()).toContain('€12.50')
        expect(previewEl.find('[data-tabula-dry-run-impact="fee"]').text()).toContain('Estimated processor fee')
        expect(previewEl.find('[data-tabula-dry-run-impact="custom"]').text()).toContain('42 batches')
        const unknownCurrencyText = previewEl
            .find('[data-tabula-dry-run-impact="amount_with_unknown_currency"]')
            .text()
        expect(unknownCurrencyText).toContain('$48,250.00')
        expect(unknownCurrencyText).toContain('UNKNOWN 15.00')
        const statusBreakdownText = previewEl.find('[data-tabula-dry-run-impact="status_breakdown"]').text()
        expect(statusBreakdownText).toContain('pending: 4')
        expect(statusBreakdownText).toContain('paid: 1,200')
        expect(statusBreakdownText).toContain('USD: 12')
        expect(statusBreakdownText).not.toContain('$')
        const tierShareText = previewEl.find('[data-tabula-dry-run-impact="tier_share"]').text()
        expect(tierShareText).toContain('free: 62.5%')
        expect(tierShareText).toContain('pro: 37.5%')
        expect(previewEl.find('[data-tabula-dry-run-impact="empty_map"]').text()).toContain('—')
        expect(previewEl.find('[data-tabula-dry-run-skipped-reasons]').exists()).toBe(false)
        expect(previewEl.find('[data-tabula-dry-run-samples]').exists()).toBe(false)
        expect(previewEl.find('[data-tabula-dry-run-warnings]').exists()).toBe(false)
        expect(previewEl.find('[data-tabula-dry-run-blockers]').exists()).toBe(false)
        wrapper.unmount()
    })

    it(
        'emits TableActionDryRunPreview.vue in a separate lazy Vite chunk (0 KB initial bundle impact)',
        { timeout: 15_000 },
        async () => {
        const repoRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', '..')
        const tempDir = fs.mkdtempSync(path.join(os.tmpdir(), 'tabula-dry-run-chunk-'))
        try {
            const vendorLink = path.join(tempDir, 'vendor', 'resurgencebird', 'tabulaplus')
            fs.mkdirSync(path.dirname(vendorLink), { recursive: true })
            fs.symlinkSync(repoRoot, vendorLink, 'dir')

            const entryFile = path.join(tempDir, 'entry.ts')
            fs.writeFileSync(entryFile, `import { DataTable } from '@tabula'\nexport { DataTable }\n`, 'utf8')

            const output = await build({
                root: tempDir,
                logLevel: 'silent',
                plugins: [tabulaVitePlugin(), vue()],
                build: {
                    write: false,
                    lib: {
                        entry: entryFile,
                        formats: ['es'],
                    },
                    rollupOptions: {
                        external: ['vue', '@inertiajs/vue3', '@tanstack/vue-table', '@tanstack/vue-query'],
                    },
                },
            })

            const bundleList = Array.isArray(output) ? output : [output]
            const chunks = bundleList.flatMap((b) =>
                'output' in b ? b.output.filter((item) => item.type === 'chunk') : [],
            )
            const entryChunk = chunks.find((c) => c.isEntry)
            const asyncChunks = chunks.filter((c) => !c.isEntry)

            expect(entryChunk).toBeDefined()
            expect(
                entryChunk?.moduleIds.some((id) => id.endsWith('/TableActionDryRunPreview.vue')),
            ).toBe(false)
            expect(
                asyncChunks.some((c) =>
                    c.moduleIds.some((id) => id.endsWith('/TableActionDryRunPreview.vue')),
                ),
            ).toBe(true)
        } finally {
            fs.rmSync(tempDir, { recursive: true, force: true })
        }
    })
})

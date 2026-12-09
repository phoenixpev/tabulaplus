import fs from 'node:fs'
import os from 'node:os'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, type EffectScope } from 'vue'
import {
    TableHttpError,
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '@tabula/testing'
import { build } from 'vite'
import vue from '@vitejs/plugin-vue'
import tabula from '../../resources/js/vite-plugin.mjs'
import DataTable from '../../resources/js/components/DataTable.vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import { TabulaPlugin } from '../../resources/js/plugin'
import type { ExportGovernanceSchema } from '../../resources/js/types/schema'

vi.mock('virtual:tabula-env', () => ({
    hasTanStackQuery: false,
    createTanStackQueryTransport: undefined,
}))

vi.mock('@inertiajs/vue3', async () => {
    const vue = await import('vue')
    return {
        router: {
            get: vi.fn(),
            reload: vi.fn(),
            prefetch: vi.fn(),
            visit: vi.fn(),
        },
        Link: vue.defineComponent({
            name: 'InertiaLinkStub',
            props: { href: { type: String, required: true } },
            setup(props, { attrs, slots }) {
                return () => vue.h('a', { ...attrs, href: props.href }, slots['default']?.())
            },
        }),
    }
})

describe('FEAT-01: Export Governance & DLP frontend', () => {
    const activeScopes: EffectScope[] = []

    function stubBrowserDownload(): void {
        if (typeof URL.createObjectURL !== 'function') {
            Object.defineProperty(URL, 'createObjectURL', {
                value: vi.fn(() => 'blob:mock-export'),
                configurable: true,
            })
        }
        if (typeof URL.revokeObjectURL !== 'function') {
            Object.defineProperty(URL, 'revokeObjectURL', {
                value: vi.fn(),
                configurable: true,
            })
        }
        vi.spyOn(URL, 'createObjectURL').mockReturnValue('blob:mock-export')
        vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {})
    }

    async function openExportModal(wrapper: ReturnType<typeof mount>): Promise<void> {
        await wrapper.find('[data-tabula-export-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        await vi.dynamicImportSettled()
        await flushPromises()
    }

    function buildGovernedPayload(governanceOverrides?: Partial<ExportGovernanceSchema>) {
        const defaultGovernance: ExportGovernanceSchema = {
            reason: {
                required: true,
                min_length: 12,
                max_length: 500,
                presets: [
                    { code: 'reporting', label: 'Internal reporting', requires_note: false },
                    { code: 'customer_support', label: 'Customer support', requires_note: true },
                ],
                allow_custom_reason: true,
            },
            redaction_profile: 'standard',
            redaction_profile_label: 'Standard (PII Masked)',
            column_redactions: {
                email: 'partial_mask',
                ssn: 'omit',
                customer_ref: 'hash',
                secret_token: 'mask',
                notes: 'static',
            },
            quota_limits: {
                actor_rows_per_hour: 25000,
            },
            approval: null,
            ...governanceOverrides,
        }

        const payload = createTablePayload({
            schema: {
                name: 'governed_customers',
                capabilities: { exports: true },
                exports: {
                    formats: [
                        { key: 'csv', label: 'CSV' },
                        { key: 'xlsx', label: 'Excel' },
                    ],
                    allow_column_selection: true,
                    allow_scope_selection: true,
                    governance: defaultGovernance,
                },
            },
            columns: [
                createColumnSchema({ key: 'id', label: 'ID' }),
                createColumnSchema({ key: 'email', label: 'Email' }),
                createColumnSchema({
                    key: 'ssn',
                    label: 'SSN',
                    component: { name: 'tabula:masked-text', props: {}, interactions: [] },
                }),
                createColumnSchema({ key: 'customer_ref', label: 'Customer Ref' }),
                createColumnSchema({ key: 'secret_token', label: 'Token' }),
                createColumnSchema({ key: 'notes', label: 'Notes' }),
            ],
            rows: [
                createTableRow({
                    _key: '1',
                    cells: {
                        id: 1,
                        email: 'alice@example.com',
                        ssn: '***-**-1234',
                        customer_ref: 'CUST-1',
                        secret_token: 'tok_1',
                        notes: 'vip',
                    },
                }),
            ],
            meta: {
                mode: 'offset',
                current_page: 1,
                per_page: 15,
                total: 500,
                last_page: 34,
            },
        })

        payload.dynamic.export_quota = [
            {
                scope: 'actor',
                metric: 'rows',
                window_seconds: 3600,
                limit: 25000,
                used: 5000,
                remaining: 20000,
                reset_at: '2026-12-08T20:00:00Z',
            },
        ]

        return payload
    }

    beforeEach(() => {
        window.history.replaceState(null, '', '/')
        window.localStorage.clear()
        stubBrowserDownload()
    })

    afterEach(() => {
        while (activeScopes.length > 0) {
            activeScopes.pop()?.stop()
        }
        vi.useRealTimers()
        vi.restoreAllMocks()
    })

    it('renders zero governance DOM nodes and omits reason_code/reason_note when governance is disabled', async () => {
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                name: 'plain_orders',
                capabilities: { exports: true },
                exports: {
                    formats: [{ key: 'csv', label: 'CSV' }],
                    allow_column_selection: true,
                    allow_scope_selection: true,
                },
            },
            columns: [
                createColumnSchema({ key: 'id', label: 'ID' }),
                createColumnSchema({ key: 'name', label: 'Customer' }),
            ],
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })
        await openExportModal(wrapper)

        expect(wrapper.find('[data-tabula-export-modal]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-export-governance]').exists()).toBe(false)
        expect(wrapper.findAll('[data-tabula-export-redaction-badge]')).toHaveLength(0)

        const idCheckbox = wrapper.find<HTMLInputElement>('[data-tabula-export-col="id"]')
        const nameCheckbox = wrapper.find<HTMLInputElement>('[data-tabula-export-col="name"]')
        expect(idCheckbox.element.checked).toBe(true)
        expect(idCheckbox.element.disabled).toBe(false)
        expect(nameCheckbox.element.checked).toBe(true)
        expect(nameCheckbox.element.disabled).toBe(false)

        transport.enqueueExportResponse({
            mode: 'download',
            filename: 'plain.csv',
            blob: new Blob(['id,name\n1,Alice'], { type: 'text/csv' }),
        })

        await wrapper.find('[data-tabula-export-submit]').trigger('click')
        await flushPromises()

        expect(transport.exportCalls).toHaveLength(1)
        const exportPayload = transport.exportCalls[0]!.payload
        expect(exportPayload.columns).toEqual(['id', 'name'])
        expect('reason_code' in exportPayload).toBe(false)
        expect('reason_note' in exportPayload).toBe(false)

        wrapper.unmount()

        // Import hygiene: TableExportGovernancePanel must never be statically pulled into index, headless, or useServerTable.
        const currentDir = path.dirname(fileURLToPath(import.meta.url))
        const jsDir = path.resolve(currentDir, '../../resources/js')
        expect(fs.readFileSync(path.join(jsDir, 'index.ts'), 'utf8')).not.toContain(
            'TableExportGovernancePanel',
        )
        expect(fs.readFileSync(path.join(jsDir, 'headless.ts'), 'utf8')).not.toContain(
            'TableExportGovernancePanel',
        )
        expect(
            fs.readFileSync(path.join(jsDir, 'composables', 'useServerTable.ts'), 'utf8'),
        ).not.toContain('TableExportGovernancePanel')
        expect(
            fs.readFileSync(path.join(jsDir, 'components', 'TableExportModal.vue'), 'utf8'),
        ).toContain('defineAsyncComponent')
    })

    it('renders redaction badges, disables omitted columns, enforces min-length guard, and transmits reason_code/reason_note', async () => {
        const transport = createMockTransport()
        const payload = buildGovernedPayload()

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })
        await openExportModal(wrapper)

        expect(wrapper.find('[data-tabula-export-governance]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-export-redaction-profile]').text()).toContain(
            'Standard (PII Masked)',
        )
        expect(wrapper.find('[data-tabula-export-quota]').text()).toContain(
            '20,000 of 25,000 remaining',
        )

        // Omitted column checkbox is unchecked & disabled with omit badge
        const ssnCheckbox = wrapper.find<HTMLInputElement>('[data-tabula-export-col="ssn"]')
        expect(ssnCheckbox.element.disabled).toBe(true)
        expect(ssnCheckbox.element.checked).toBe(false)
        expect(wrapper.find('[data-tabula-export-redaction-badge="omit"]').exists()).toBe(true)

        // Redacted non-omitted columns remain enabled & checked with badges
        expect(wrapper.find('[data-tabula-export-redaction-badge="partial_mask"]').exists()).toBe(
            true,
        )
        expect(wrapper.find('[data-tabula-export-redaction-badge="hash"]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-export-redaction-badge="mask"]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-export-redaction-badge="static"]').exists()).toBe(true)
        expect(wrapper.find<HTMLInputElement>('[data-tabula-export-col="email"]').element.checked).toBe(
            true,
        )

        const submitBtn = wrapper.find('[data-tabula-export-submit]')
        expect(submitBtn.attributes('disabled')).toBeDefined()

        // Selecting a preset that requires note keeps submit disabled until min_length is satisfied
        const reasonSelect = wrapper.find('[data-tabula-export-reason-code]')
        const reasonNote = wrapper.find('[data-tabula-export-reason-note]')
        await reasonSelect.setValue('customer_support')
        expect(submitBtn.attributes('disabled')).toBeDefined()

        await reasonNote.setValue('short')
        expect(submitBtn.attributes('disabled')).toBeDefined()

        // Preset without required note enables submit when note is empty
        await reasonNote.setValue('')
        await reasonSelect.setValue('reporting')
        expect(submitBtn.attributes('disabled')).toBeUndefined()

        // Custom 'other' reason requires min_length note
        await reasonSelect.setValue('other')
        expect(submitBtn.attributes('disabled')).toBeDefined()

        await reasonNote.setValue('Investigating ticket #4812 for customer')
        expect(submitBtn.attributes('disabled')).toBeUndefined()

        transport.enqueueExportResponse({
            mode: 'download',
            filename: 'governed.csv',
            blob: new Blob(['id,email\n1,a***@e***.com'], { type: 'text/csv' }),
        })

        await submitBtn.trigger('click')
        await flushPromises()

        expect(transport.exportCalls).toHaveLength(1)
        const callPayload = transport.exportCalls[0]!.payload
        expect(callPayload.columns).not.toContain('ssn')
        expect(callPayload.columns).toEqual([
            'id',
            'email',
            'customer_ref',
            'secret_token',
            'notes',
        ])
        expect(callPayload.reason_code).toBe('other')
        expect(callPayload.reason_note).toBe('Investigating ticket #4812 for customer')

        wrapper.unmount()

        // Headless startExport() without explicit columns also filters out 'omit' columns automatically
        const scope = effectScope()
        activeScopes.push(scope)
        const headlessTransport = createMockTransport()
        headlessTransport.enqueueExportResponse({
            mode: 'sync',
            filename: 'headless.csv',
            download_url: '/headless.csv',
        })
        let tableApi: ReturnType<typeof useServerTable> | undefined
        scope.run(() => {
            tableApi = useServerTable(buildGovernedPayload(), {
                transport: headlessTransport,
                syncUrl: false,
            })
        })
        await tableApi!.startExport({
            format: 'csv',
            scope: 'filtered',
            reasonCode: 'reporting',
        })
        expect(headlessTransport.exportCalls[0]!.payload.columns).not.toContain('ssn')
        expect(headlessTransport.exportCalls[0]!.payload.reason_code).toBe('reporting')

        // checkExportStatus() is a no-op once terminal, and cancels polling on status fetch error
        headlessTransport.enqueueExportResponse({
            mode: 'pending_approval',
            export_id: 'exp_hl_1',
            status: 'pending_approval',
            status_url: '/tabula/governed_customers/export/exp_hl_1',
            poll_interval_ms: 10000,
            approval: { status: 'pending_approval', expires_at: '2026-12-09T20:00:00Z' },
        })
        headlessTransport.enqueueExportStatusResponse({
            export_id: 'exp_hl_1',
            status: 'completed',
            processed_rows: 10,
            total_rows: 10,
            download_url: '/hl.csv',
            error: null,
        })
        await tableApi!.startExport({
            format: 'csv',
            scope: 'filtered',
            reasonCode: 'reporting',
        })
        await tableApi!.checkExportStatus()
        expect(tableApi!.exportState.value.status).toBe('ready')
        const statusCallsAtReady = headlessTransport.exportStatusCalls.length
        await tableApi!.checkExportStatus()
        expect(headlessTransport.exportStatusCalls).toHaveLength(statusCallsAtReady)
    })

    it('displays inline 422 fieldErrors on reason_code and reason_note without clearing user input', async () => {
        const transport = createMockTransport()
        const payload = buildGovernedPayload()

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })
        await openExportModal(wrapper)

        const reasonSelect = wrapper.find<HTMLSelectElement>('[data-tabula-export-reason-code]')
        const reasonNote = wrapper.find<HTMLTextAreaElement>('[data-tabula-export-reason-note]')
        await reasonSelect.setValue('customer_support')
        await reasonNote.setValue('Reconciling billing dispute #991')

        transport.enqueueExportResponse(
            new TableHttpError({
                message: 'The given data was invalid.',
                status: 422,
                code: 'validation_failed',
                errors: {
                    reason_code: ['This reason preset is not allowed for your role.'],
                    reason_note: ['Please include a valid CRM ticket reference.'],
                },
            }),
        )

        await wrapper.find('[data-tabula-export-submit]').trigger('click')
        await flushPromises()

        expect(reasonSelect.attributes('aria-invalid')).toBe('true')
        expect(reasonSelect.attributes('aria-describedby')).toBeTruthy()
        expect(reasonNote.attributes('aria-invalid')).toBe('true')
        expect(reasonNote.attributes('aria-describedby')).toContain('reason-note-error')

        const alerts = wrapper.findAll('[role="alert"]')
        const alertText = alerts.map((el) => el.text()).join(' | ')
        expect(alertText).toContain('This reason preset is not allowed for your role.')
        expect(alertText).toContain('Please include a valid CRM ticket reference.')
        // User input preserved on 422
        expect(reasonSelect.element.value).toBe('customer_support')
        expect(reasonNote.element.value).toBe('Reconciling billing dispute #991')

        wrapper.unmount()
    })

    it('displays structured 429 export_quota_exceeded alert banner with usage and reset timestamp', async () => {
        const transport = createMockTransport()
        const payload = buildGovernedPayload({ reason: null })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })
        await openExportModal(wrapper)

        transport.enqueueExportResponse(
            new TableHttpError({
                message: 'Export quota exceeded. Try again after 2026-12-08T20:00:00Z.',
                status: 429,
                code: 'export_quota_exceeded',
                data: {
                    message: 'Export quota exceeded. Try again after 2026-12-08T20:00:00Z.',
                    code: 'export_quota_exceeded',
                    retry_after: 1842,
                    quota: {
                        scope: 'actor',
                        metric: 'rows',
                        window_seconds: 3600,
                        limit: 25000,
                        used: 21000,
                        remaining: 4000,
                        requested: 8500,
                        reset_at: '2026-12-08T20:00:00Z',
                    },
                },
            }),
        )

        await wrapper.find('[data-tabula-export-submit]').trigger('click')
        await flushPromises()

        const quotaAlert = wrapper.find('[data-tabula-export-quota-exceeded]')
        expect(quotaAlert.exists()).toBe(true)
        expect(quotaAlert.attributes('role')).toBe('alert')
        expect(quotaAlert.text()).toContain('Export quota exceeded')
        expect(quotaAlert.text()).toContain('21,000 / 25,000')
        expect(quotaAlert.text()).toContain('4,000 of 25,000 remaining')
        expect(quotaAlert.text()).toContain('Resets at')

        wrapper.unmount()
    })

    it('handles approval notice, 202 pending_approval polling, manual checkExportStatus, ready download, rejected, and expired transitions', async () => {
        vi.useFakeTimers()
        const transport = createMockTransport()
        const payload = buildGovernedPayload({
            reason: null,
            approval: {
                enabled: true,
                row_threshold: 100,
                triggers_on_sensitive_columns: false,
                triggers_on_unmasked_columns: false,
                ttl_minutes: 1440,
            },
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })
        await openExportModal(wrapper)

        // Pre-submit notice shows when filtered total (500) > row_threshold (100), hides on page (1 row <= 100)
        expect(wrapper.find('[data-tabula-export-approval-notice]').exists()).toBe(true)
        await wrapper.find('[data-tabula-export-scope="page"]').setValue(true)
        expect(wrapper.find('[data-tabula-export-approval-notice]').exists()).toBe(false)
        await wrapper.find('[data-tabula-export-scope="filtered"]').setValue(true)
        expect(wrapper.find('[data-tabula-export-approval-notice]').exists()).toBe(true)

        // 1. 202 pending_approval -> pending_approval poll -> processing -> completed
        transport.enqueueExportResponse({
            mode: 'pending_approval',
            export_id: 'exp_appr_1',
            status: 'pending_approval',
            status_url: '/tabula/governed_customers/export/exp_appr_1',
            poll_interval_ms: 500,
            fingerprint: 'fp_sha256_abc',
            approval: {
                status: 'pending_approval',
                expires_at: '2026-12-09T20:00:00Z',
            },
        })
        transport.enqueueExportStatusResponse({
            export_id: 'exp_appr_1',
            status: 'pending_approval',
            processed_rows: 0,
            total_rows: 500,
            download_url: null,
            error: null,
            approval: {
                status: 'pending_approval',
                expires_at: '2026-12-09T20:00:00Z',
            },
        })
        transport.enqueueExportStatusResponse({
            export_id: 'exp_appr_1',
            status: 'processing',
            processed_rows: 250,
            total_rows: 500,
            download_url: null,
            error: null,
        })
        transport.enqueueExportStatusResponse({
            export_id: 'exp_appr_1',
            status: 'completed',
            processed_rows: 500,
            total_rows: 500,
            download_url: 'https://app.test/downloads/exp_appr_1.csv',
            error: null,
        })

        await wrapper.find('[data-tabula-export-submit]').trigger('click')
        await flushPromises()

        const pendingEl = wrapper.find('[data-tabula-export-pending-approval]')
        expect(pendingEl.exists()).toBe(true)
        expect(pendingEl.attributes('role')).toBe('status')
        expect(pendingEl.text()).toContain('Awaiting approval')
        expect(pendingEl.text()).toContain('#exp_appr_1')

        // First poll stays pending_approval
        vi.advanceTimersByTime(520)
        await flushPromises()
        expect(wrapper.find('[data-tabula-export-pending-approval]').exists()).toBe(true)

        // Second poll (after approver approves) transitions to queued progress
        vi.advanceTimersByTime(520)
        await flushPromises()
        expect(wrapper.find('[data-tabula-export-progress]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-export-progress]').text()).toContain('250 / 500')

        // Third poll completes and stops polling
        vi.advanceTimersByTime(520)
        await flushPromises()
        expect(wrapper.find('[data-tabula-export-ready]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-export-download]').exists()).toBe(true)
        const callsAfterComplete = transport.exportStatusCalls.length
        vi.advanceTimersByTime(2000)
        await flushPromises()
        expect(transport.exportStatusCalls).toHaveLength(callsAfterComplete)

        // 2. Manual Check status button triggers immediate poll and transitions to rejected
        transport.enqueueExportResponse({
            mode: 'pending_approval',
            export_id: 'exp_appr_2',
            status: 'pending_approval',
            status_url: '/tabula/governed_customers/export/exp_appr_2',
            poll_interval_ms: 10000,
            approval: {
                status: 'pending_approval',
                expires_at: '2026-12-09T20:00:00Z',
            },
        })
        transport.enqueueExportStatusResponse({
            export_id: 'exp_appr_2',
            status: 'rejected',
            processed_rows: 0,
            total_rows: 500,
            download_url: null,
            error: null,
            approval: {
                status: 'rejected',
                expires_at: '2026-12-09T20:00:00Z',
                decided_at: '2026-12-08T21:05:00Z',
                rejection_reason: 'Scope too broad; filter by region.',
            },
        })

        await wrapper.find('[data-tabula-export-submit]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-export-pending-approval]').exists()).toBe(true)

        await wrapper.find('[data-tabula-export-check-status]').trigger('click')
        await flushPromises()

        const rejectedEl = wrapper.find('[data-tabula-export-rejected]')
        expect(rejectedEl.exists()).toBe(true)
        expect(rejectedEl.attributes('role')).toBe('alert')
        expect(rejectedEl.text()).toContain('Export request rejected')
        expect(rejectedEl.text()).toContain('Scope too broad; filter by region.')

        // Polling must stop after rejection
        const callsAfterReject = transport.exportStatusCalls.length
        vi.advanceTimersByTime(15000)
        await flushPromises()
        expect(transport.exportStatusCalls).toHaveLength(callsAfterReject)

        // 3. Expired approval state stops polling and renders expired title
        transport.enqueueExportResponse({
            mode: 'pending_approval',
            export_id: 'exp_appr_3',
            status: 'pending_approval',
            status_url: '/tabula/governed_customers/export/exp_appr_3',
            poll_interval_ms: 500,
            approval: {
                status: 'pending_approval',
                expires_at: '2026-12-08T22:00:00Z',
            },
        })
        transport.enqueueExportStatusResponse({
            export_id: 'exp_appr_3',
            status: 'expired',
            processed_rows: 0,
            total_rows: 500,
            download_url: null,
            error: 'Approval request expired before decision.',
            approval: {
                status: 'expired',
                expires_at: '2026-12-08T22:00:00Z',
            },
        })

        await wrapper.find('[data-tabula-export-submit]').trigger('click')
        await flushPromises()
        vi.advanceTimersByTime(520)
        await flushPromises()

        const expiredEl = wrapper.find('[data-tabula-export-rejected]')
        expect(expiredEl.exists()).toBe(true)
        expect(expiredEl.text()).toContain('Export approval expired')
        expect(expiredEl.text()).toContain('Approval request expired before decision.')

        wrapper.unmount()
    })

    it('supports RTL dir="rtl", dark mode classes, custom date formatter, and WCAG 2.2 AA attributes', async () => {
        const transport = createMockTransport()
        const dateFormatter = vi.fn(() => 'CUSTOM-FMT-EXPIRY')
        const payload = buildGovernedPayload()
        payload.schema.dir = 'rtl'

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
            global: {
                plugins: [
                    [
                        TabulaPlugin,
                        {
                            formatters: {
                                date: dateFormatter,
                            },
                        },
                    ],
                ],
            },
        })
        await openExportModal(wrapper)

        const modalEl = wrapper.find('[data-tabula-export-modal]')
        expect(modalEl.attributes('dir')).toBe('rtl')
        expect(wrapper.find('[role="dialog"]').classes()).toContain('text-start')

        // Programmatic labels & aria-required on reason inputs
        const reasonCodeEl = wrapper.find('[data-tabula-export-reason-code]')
        const reasonNoteEl = wrapper.find('[data-tabula-export-reason-note]')
        const reasonCodeId = reasonCodeEl.attributes('id')
        const reasonNoteId = reasonNoteEl.attributes('id')
        expect(reasonCodeId).toBeTruthy()
        expect(reasonNoteId).toBeTruthy()
        expect(wrapper.find(`label[for="${reasonCodeId}"]`).exists()).toBe(true)
        expect(wrapper.find(`label[for="${reasonNoteId}"]`).exists()).toBe(true)
        expect(reasonCodeEl.attributes('aria-required')).toBe('true')

        // Dark mode classes & RTL logical CSS check on governance panel source
        const currentDir = path.dirname(fileURLToPath(import.meta.url))
        const panelSource = fs.readFileSync(
            path.resolve(currentDir, '../../resources/js/components/TableExportGovernancePanel.vue'),
            'utf8',
        )
        expect(panelSource).toContain('dark:')
        expect(panelSource).not.toMatch(/\b(text-left|text-right|ml-|mr-|pl-|pr-)\b/)

        // Pending approval expiry uses plugin.formatters.date
        await reasonCodeEl.setValue('reporting')
        transport.enqueueExportResponse({
            mode: 'pending_approval',
            export_id: 'exp_rtl_1',
            status: 'pending_approval',
            status_url: '/tabula/governed_customers/export/exp_rtl_1',
            poll_interval_ms: 10000,
            approval: {
                status: 'pending_approval',
                expires_at: '2026-12-09T20:00:00Z',
            },
        })
        await wrapper.find('[data-tabula-export-submit]').trigger('click')
        await flushPromises()

        expect(dateFormatter).toHaveBeenCalled()
        expect(wrapper.find('[data-tabula-export-pending-approval]').text()).toContain(
            'CUSTOM-FMT-EXPIRY',
        )

        wrapper.unmount()
    })

    it('supports free-text-only reason mode and column-level approval notice triggers', async () => {
        const transport = createMockTransport()
        const payload = buildGovernedPayload({
            reason: {
                required: true,
                min_length: 8,
                max_length: 200,
                presets: [],
                allow_custom_reason: true,
            },
            column_redactions: {
                email: 'partial_mask',
                ssn: 'omit',
            },
            approval: {
                enabled: true,
                row_threshold: null,
                triggers_on_sensitive_columns: true,
                triggers_on_unmasked_columns: false,
                ttl_minutes: 1440,
            },
        })
        if (payload.meta.mode === 'offset') {
            payload.meta.total = 10
        }

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })
        await openExportModal(wrapper)

        // No presets -> reason_code select is omitted, note textarea is required
        expect(wrapper.find('[data-tabula-export-reason-code]').exists()).toBe(false)
        const noteEl = wrapper.find('[data-tabula-export-reason-note]')
        expect(noteEl.attributes('aria-required')).toBe('true')
        expect(wrapper.find('[data-tabula-export-submit]').attributes('disabled')).toBeDefined()

        // Approval notice triggers because 'email' (redacted sensitive column) is selected; unchecking hides it
        expect(wrapper.find('[data-tabula-export-approval-notice]').exists()).toBe(true)
        await wrapper.find('[data-tabula-export-col="email"]').setValue(false)
        expect(wrapper.find('[data-tabula-export-approval-notice]').exists()).toBe(false)
        await wrapper.find('[data-tabula-export-col="email"]').setValue(true)
        expect(wrapper.find('[data-tabula-export-approval-notice]').exists()).toBe(true)

        await noteEl.setValue('Q4 audit check')
        expect(wrapper.find('[data-tabula-export-submit]').attributes('disabled')).toBeUndefined()

        transport.enqueueExportResponse({
            mode: 'download',
            filename: 'audit.csv',
            blob: new Blob(['id\n1'], { type: 'text/csv' }),
        })
        await wrapper.find('[data-tabula-export-submit]').trigger('click')
        await flushPromises()

        expect(transport.exportCalls[0]!.payload.reason_note).toBe('Q4 audit check')
        expect(transport.exportCalls[0]!.payload.reason_code).toBeUndefined()
        wrapper.unmount()
    })

    it(
        'splits TableExportGovernancePanel into its own async Vite chunk with zero entry-chunk overhead',
        async () => {
            const currentDir = path.dirname(fileURLToPath(import.meta.url))
            const packageRoot = path.resolve(currentDir, '../..')
            const tmpRoot = fs.mkdtempSync(path.join(os.tmpdir(), 'tabula-gov-vite-'))
            try {
                const vendorPkgParent = path.join(tmpRoot, 'vendor', 'resurgencebird')
                fs.mkdirSync(vendorPkgParent, { recursive: true })
                fs.symlinkSync(packageRoot, path.join(vendorPkgParent, 'tabulaplus'), 'dir')
                fs.symlinkSync(
                    path.join(packageRoot, 'node_modules'),
                    path.join(tmpRoot, 'node_modules'),
                    'dir',
                )
                const entryPath = path.join(tmpRoot, 'entry.ts')
                fs.writeFileSync(
                    entryPath,
                    `import { DataTable } from '@tabula'\nexport { DataTable }\n`,
                    'utf8',
                )

                const buildResult = await build({
                    root: tmpRoot,
                    logLevel: 'silent',
                    plugins: [tabula({ hasTanStackQuery: false }), vue()],
                    build: {
                        write: false,
                        minify: false,
                        rollupOptions: { input: entryPath },
                    },
                })

                const outputs = (Array.isArray(buildResult) ? buildResult : [buildResult]).flatMap(
                    (item) => ('output' in item ? item.output : []),
                )
                const chunks = outputs.filter(
                    (chunk): chunk is Extract<(typeof outputs)[number], { type: 'chunk' }> =>
                        chunk.type === 'chunk',
                )
                const entryChunk = chunks.find((c) => c.isEntry)
                const modalChunk = chunks.find(
                    (c) => !c.isEntry && c.moduleIds.some((id) => id.endsWith('/TableExportModal.vue')),
                )
                const governanceChunk = chunks.find(
                    (c) =>
                        !c.isEntry &&
                        c.moduleIds.some((id) => id.endsWith('/TableExportGovernancePanel.vue')),
                )

                expect(entryChunk).toBeDefined()
                expect(
                    entryChunk?.moduleIds.some((id) => id.endsWith('/TableExportGovernancePanel.vue')),
                ).toBe(false)
                expect(entryChunk?.code).not.toContain('data-tabula-export-governance')
                expect(modalChunk).toBeDefined()
                expect(modalChunk?.code).not.toContain('data-tabula-export-governance')
                expect(governanceChunk).toBeDefined()
                expect(governanceChunk?.code).toContain('data-tabula-export-governance')
                expect(governanceChunk?.fileName).not.toBe(modalChunk?.fileName)
            } finally {
                fs.rmSync(tmpRoot, { recursive: true, force: true })
            }
        },
        20_000,
    )
})

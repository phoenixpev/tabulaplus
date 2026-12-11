import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, nextTick } from 'vue'
import { TabulaPlugin, type TableInitialPayload, type TableRow } from '@tabula'
import {
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '@tabula/testing'
import DemoApprovalsPage from '@/Pages/Demo/Approvals.vue'
import DemoGovernancePage from '@/Pages/Demo/Governance.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import {
    DEMO_THEME_PRESETS,
    type DemoApprovalTelemetry,
    type DemoExportGovernanceTelemetry,
    type DemoGovernanceTelemetry,
    type DemoPersonaRole,
    type DemoSharedPageProps,
    type TabulaCellRecord,
} from '@/types/demo'
import type {
    GovernanceApprovalsTableCells,
    GovernanceOrdersTableCells,
} from '@/types/tabula'

type OrdersCells = TabulaCellRecord<GovernanceOrdersTableCells>
type ApprovalsCells = TabulaCellRecord<GovernanceApprovalsTableCells>

const inertiaMocks = vi.hoisted(() => ({
    page: {
        url: '/demo/governance',
        props: {
            appName: 'Tabula Showcase',
            demoPersona: {
                role: 'manager' as DemoPersonaRole,
                name: 'Manager User',
                email: 'manager@tabula.test',
            },
        } as DemoSharedPageProps,
    },
    reload: vi.fn(),
}))

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({
        name: 'InertiaHeadStub',
        props: { title: { type: String, default: '' } },
        setup() {
            return () => null
        },
    }),
    usePage: () => inertiaMocks.page,
    router: {
        post: vi.fn(),
        get: vi.fn(),
        replace: vi.fn(),
        push: vi.fn(),
        reload: inertiaMocks.reload,
    },
}))

function createTestQueryClient(): QueryClient {
    return new QueryClient({
        defaultOptions: {
            queries: {
                staleTime: 30_000,
                retry: false,
                gcTime: Infinity,
                refetchOnWindowFocus: false,
            },
        },
    })
}

function makeOrdersPayload(): TableInitialPayload<OrdersCells> {
    return createTablePayload<OrdersCells>({
        schema: {
            name: 'governance_orders',
            inertia_prop: 'governanceOrdersTable',
            url_param_prefix: 'gov_orders',
            transport: 'tanstack-query',
            pagination_mode: 'offset',
            per_page_options: [10, 25],
            default_per_page: 10,
            capabilities: {
                exports: true,
                row_selection: true,
            },
        },
        columns: [
            createColumnSchema({ key: 'order_number', label: 'Order #', sortable: true }),
            createColumnSchema({ key: 'customer_name', label: 'Customer', sortable: true }),
            createColumnSchema({ key: 'status', label: 'Status', sortable: true }),
            createColumnSchema({ key: 'amount_cents', label: 'Amount', sortable: true }),
        ],
        data: [
            createTableRow<OrdersCells>({
                _key: 'gov-ord-1',
                cells: {
                    order_number: 'ORD-2026-0001',
                    customer_name: 'Ada Lovelace',
                    team_name: 'North America Ops',
                    status: 'pending',
                    category: 'software',
                    currency: 'USD',
                    amount_cents: 125000,
                    items_count: 3,
                    customer_email: 'a••@example.test',
                    'customer.tax_id': '••-•••1234',
                    ordered_at: '2026-12-01T10:00:00Z',
                },
            }),
        ],
        endpoints: {
            page: '/demo/governance',
            get: '/demo/governance/data',
            set: '/demo/governance/set',
            action: '/demo/governance/action',
            action_preview: '/demo/governance/action/preview',
            export: '/demo/governance/export',
        },
    })
}

function makeApprovalsPayload(): TableInitialPayload<ApprovalsCells> {
    return createTablePayload<ApprovalsCells>({
        schema: {
            name: 'governance_approvals',
            inertia_prop: 'governanceApprovalsTable',
            url_param_prefix: 'gov_approvals',
            transport: 'tanstack-query',
            pagination_mode: 'offset',
            per_page_options: [10, 25],
            default_per_page: 10,
        },
        columns: [
            createColumnSchema({ key: 'order_number', label: 'Order #', sortable: true }),
            createColumnSchema({ key: 'status', label: 'Status', sortable: true }),
            createColumnSchema({ key: 'approval_status', label: 'Approval' }),
        ],
        data: [
            createTableRow<ApprovalsCells>({
                _key: 'gov-app-1',
                cells: {
                    order_number: 'ORD-2026-0002',
                    customer_name: 'Grace Hopper',
                    team_name: 'Europe Ops',
                    status: 'pending',
                    ordered_at: '2026-12-02T10:00:00Z',
                    approval_status: 'pending',
                },
            }),
        ],
        endpoints: {
            page: '/demo/governance',
            get: '/demo/governance/approvals/data',
            set: '/demo/governance/approvals/set',
            action: '/demo/governance/approvals/action',
        },
    })
}

const SAMPLE_TELEMETRY: DemoGovernanceTelemetry = {
    export_audits: [
        {
            id: 'aud-1',
            table_name: 'governance_orders',
            actor_id: 'user:3',
            format: 'csv',
            status: 'completed',
            row_count: 10,
            redaction_profile: 'standard',
            redacted_columns: ['customer_email', 'customer.tax_id'],
            reason_code: 'customer_support',
            reason_note: 'Escalated support check',
            approval_status: 'not_required',
            created_at: '2026-12-06T12:00:00Z',
        },
    ],
    export_approvals: [
        {
            id: 'exp-pending-1',
            table_name: 'governance_orders',
            owner_id: 'user:3',
            status: 'pending_approval',
            row_count: 120,
            format: 'xlsx',
            reason_code: 'finance_close',
            reason_note: 'Quarterly close dump',
            decided_by: null,
            decision_note: null,
            decided_at: null,
            expires_at: '2026-12-12T12:00:00Z',
            created_at: '2026-12-06T12:05:00Z',
        },
    ],
    approval_requests: [
        {
            id: 'req-1',
            chain_key: 'order_discount_approval',
            subject_type: 'Order',
            subject_id: '14',
            status: 'pending',
            current_stage_key: 'manager_review',
            submitted_by_label: 'Viewer User',
            submission_note: 'Enterprise discount review',
            stage_due_at: '2026-12-10T18:00:00Z',
            steps_count: 1,
            latest_decision: 'submitted',
            created_at: '2026-12-06T11:00:00Z',
        },
    ],
    quota_events_count: 2,
}

function mountGovernancePage(
    telemetry: DemoExportGovernanceTelemetry = SAMPLE_TELEMETRY,
) {
    const queryClient = createTestQueryClient()
    return mount(DemoGovernancePage, {
        attachTo: document.body,
        props: {
            governanceOrdersTable: makeOrdersPayload(),
            exportTelemetry: telemetry,
            transport: createMockTransport<TableRow<OrdersCells>>(),
        },
        global: {
            plugins: [
                [VueQueryPlugin, { queryClient }],
                [TabulaPlugin, { themes: DEMO_THEME_PRESETS }],
            ],
        },
    })
}

describe('Demo/Governance.vue', () => {
    beforeEach(() => {
        window.history.replaceState({}, '', '/demo/governance')
        inertiaMocks.page.props.demoPersona = {
            role: 'manager',
            name: 'Manager User',
            email: 'manager@tabula.test',
        }
        inertiaMocks.reload.mockReset()
        document.cookie = 'XSRF-TOKEN=gov-xsrf-token'
    })

    afterEach(() => {
        vi.unstubAllGlobals()
        document.body.innerHTML = ''
    })

    it('renders DemoFeatureChecklist, persona banner, and export governance telemetry on Governance.vue', async () => {
        const wrapper = mountGovernancePage()
        await flushPromises()

        try {
            const checklist = wrapper.get('[data-testid="demo-feature-checklist"]')
            await checklist.get('[data-testid="demo-feature-checklist-toggle"]').trigger('click')
            for (const group of DEMO_PAGE_FEATURES.governance) {
                expect(checklist.text()).toContain(group.category)
            }

            expect(wrapper.get('[data-testid="governance-persona-banner"]').text()).toContain('manager')
            expect(wrapper.get('[data-testid="governance-quota-events-count"]').text()).toBe('2')
            expect(wrapper.get('[data-testid="export-audits-panel"]').text()).toContain('customer.tax_id')
            expect(wrapper.find('[data-tabula-table="governance_orders"]').exists()).toBe(true)
            expect(wrapper.find('[data-governance-tab="approvals"]').exists()).toBe(false)
        } finally {
            wrapper.unmount()
        }
    })

    it('approves and rejects pending export approvals with required rejection reason and reloads telemetry', async () => {
        const fetchSpy = vi.fn(async () =>
            new Response(JSON.stringify({ ok: true, status: 'approved' }), {
                status: 200,
                headers: { 'Content-Type': 'application/json' },
            }),
        )
        vi.stubGlobal('fetch', fetchSpy)

        const wrapper = mountGovernancePage()
        await flushPromises()

        try {
            const approveBtn = wrapper.get('[data-export-approve-btn="exp-pending-1"]')
            expect(approveBtn.classes()).toContain('bg-emerald-700')
            expect(approveBtn.classes()).toContain('hover:bg-emerald-800')

            await approveBtn.trigger('click')
            await flushPromises()

            expect(fetchSpy).toHaveBeenCalledWith(
                '/demo/governance/export/exp-pending-1/approve',
                expect.objectContaining({
                    method: 'POST',
                    headers: expect.objectContaining({
                        'X-XSRF-TOKEN': 'gov-xsrf-token',
                    }),
                }),
            )
            const notice = wrapper.get('[data-testid="export-decision-notice"]')
            expect(notice.text()).toContain('exp-pending-1 approved')
            expect(notice.attributes('role')).toBe('status')
            expect(notice.attributes('aria-live')).toBe('polite')
            expect(inertiaMocks.reload).toHaveBeenCalledTimes(1)

            // Reject flow focuses input on open, links sr-only label, validates empty reason with aria-invalid/aria-describedby + focus, then posts
            await wrapper.get('[data-export-reject-open="exp-pending-1"]').trigger('click')
            await flushPromises()

            const rejectInput = wrapper.get('[data-export-reject-reason="exp-pending-1"]')
            expect(rejectInput.attributes('id')).toBe('reject-reason-exp-pending-1')
            const rejectLabel = wrapper.get('label[for="reject-reason-exp-pending-1"]')
            expect(rejectLabel.classes()).toContain('sr-only')
            expect(rejectLabel.text().trim()).toBe('Rejection reason')
            expect(document.activeElement).toBe(rejectInput.element)
            expect(rejectInput.attributes('aria-invalid')).toBeUndefined()
            expect(rejectInput.attributes('aria-describedby')).toBeUndefined()

            const confirmRejectBtn = wrapper.get('[data-export-reject-confirm="exp-pending-1"]')
            expect(confirmRejectBtn.classes()).toContain('bg-rose-700')
            expect(confirmRejectBtn.classes()).toContain('hover:bg-rose-800')
            const confirmRejectElement = confirmRejectBtn.element as HTMLButtonElement
            confirmRejectElement.focus()
            await confirmRejectBtn.trigger('click')
            await flushPromises()

            const errorBanner = wrapper.get('[data-testid="export-decision-error"]')
            expect(errorBanner.text()).toContain('Please enter a rejection reason before submitting.')
            expect(errorBanner.attributes('id')).toBe('governance-decision-error')
            expect(rejectInput.attributes('aria-invalid')).toBe('true')
            expect(rejectInput.attributes('aria-describedby')).toBe('governance-decision-error')
            expect(document.activeElement).toBe(rejectInput.element)
            expect(fetchSpy).toHaveBeenCalledTimes(1)

            await rejectInput.setValue('Superseded by Q4 close')
            await confirmRejectBtn.trigger('click')
            await flushPromises()

            expect(fetchSpy).toHaveBeenLastCalledWith(
                '/demo/governance/export/exp-pending-1/reject',
                expect.objectContaining({
                    method: 'POST',
                    body: JSON.stringify({ reason: 'Superseded by Q4 close' }),
                }),
            )
            expect(wrapper.get('[data-testid="export-decision-notice"]').text()).toContain('exp-pending-1 rejected')
            expect(inertiaMocks.reload).toHaveBeenCalledTimes(2)
        } finally {
            wrapper.unmount()
        }
    })

    it('hides approval decision buttons for Viewer persona', async () => {
        inertiaMocks.page.props.demoPersona = {
            role: 'viewer',
            name: 'Viewer User',
            email: 'viewer@tabula.test',
        }

        const wrapper = mountGovernancePage()
        await flushPromises()

        try {
            expect(wrapper.find('[data-export-approve-btn="exp-pending-1"]').exists()).toBe(false)
            expect(wrapper.get('[data-testid="export-approvals-panel"]').text()).toContain(
                'Switch to Manager or Admin',
            )
        } finally {
            wrapper.unmount()
        }
    })

    it('handles in-flight double-click guard, server JSON errors, non-JSON 500s, network failures, and cancelReject', async () => {
        let resolveFirst!: (res: Response) => void
        const fetchSpy = vi
            .fn<() => Promise<Response>>()
            .mockImplementationOnce(
                () =>
                    new Promise<Response>((resolve) => {
                        resolveFirst = resolve
                    }),
            )
            .mockResolvedValueOnce(new Response('<html>Gateway Timeout</html>', { status: 500 }))
            .mockRejectedValueOnce(new Error('Network connection reset'))

        vi.stubGlobal('fetch', fetchSpy)

        const wrapper = mountGovernancePage()
        await flushPromises()

        try {
            const approveBtn = wrapper.get('[data-export-approve-btn="exp-pending-1"]')
            await approveBtn.trigger('click')
            await nextTick()

            // In-flight guard disables controls and blocks duplicate submission
            expect(approveBtn.attributes('disabled')).toBeDefined()
            await approveBtn.trigger('click')
            expect(fetchSpy).toHaveBeenCalledTimes(1)

            // 1) Server 422 JSON { message }
            resolveFirst(
                new Response(
                    JSON.stringify({ message: 'Maker-checker violation: cannot self-approve.' }),
                    { status: 422, headers: { 'Content-Type': 'application/json' } },
                ),
            )
            await flushPromises()
            expect(wrapper.get('[data-testid="export-decision-error"]').text()).toContain(
                'Maker-checker violation: cannot self-approve.',
            )
            expect(inertiaMocks.reload).not.toHaveBeenCalled()
            expect(approveBtn.attributes('disabled')).toBeUndefined()

            // 2) Non-JSON 500 fallback message
            await approveBtn.trigger('click')
            await flushPromises()
            expect(wrapper.get('[data-testid="export-decision-error"]').text()).toContain(
                'Unable to approve export (500).',
            )

            // 3) Network rejection resets button lock
            await approveBtn.trigger('click')
            await flushPromises()
            expect(wrapper.get('[data-testid="export-decision-error"]').text()).toContain(
                'Network failure while submitting approve decision.',
            )
            expect(approveBtn.attributes('disabled')).toBeUndefined()

            // 4) cancelReject resets inline reject input cleanly and restores focus to Reject… button
            await wrapper.get('[data-export-reject-open="exp-pending-1"]').trigger('click')
            await flushPromises()
            expect(document.activeElement).toBe(
                wrapper.get('[data-export-reject-reason="exp-pending-1"]').element,
            )
            await wrapper.get('[data-export-reject-reason="exp-pending-1"]').setValue('Temporary draft')
            const cancelBtn = wrapper
                .findAll('[data-export-approval-id="exp-pending-1"] button')
                .find((btn) => btn.text().trim() === 'Cancel')
            expect(cancelBtn).toBeDefined()
            await cancelBtn!.trigger('click')
            await flushPromises()
            expect(wrapper.find('[data-export-reject-reason="exp-pending-1"]').exists()).toBe(false)
            expect(document.activeElement).toBe(
                wrapper.get('[data-export-reject-open="exp-pending-1"]').element,
            )

            // 5) Confirm Reject is disabled during an in-flight reject submission
            let resolveReject!: (res: Response) => void
            fetchSpy.mockImplementationOnce(
                () =>
                    new Promise<Response>((resolve) => {
                        resolveReject = resolve
                    }),
            )
            await wrapper.get('[data-export-reject-open="exp-pending-1"]').trigger('click')
            await flushPromises()
            await wrapper.get('[data-export-reject-reason="exp-pending-1"]').setValue('Policy breach')
            const confirmRejectBtn = wrapper.get('[data-export-reject-confirm="exp-pending-1"]')
            await confirmRejectBtn.trigger('click')
            await nextTick()
            expect(confirmRejectBtn.attributes('disabled')).toBeDefined()
            resolveReject(
                new Response(JSON.stringify({ ok: true, status: 'rejected' }), {
                    status: 200,
                    headers: { 'Content-Type': 'application/json' },
                }),
            )
            await flushPromises()
        } finally {
            wrapper.unmount()
        }
    })

    it('supports Guest persona on Governance.vue and renders multi-stage approvals queue on Approvals.vue', async () => {
        inertiaMocks.page.props.demoPersona = {
            role: 'guest',
            name: 'Guest Visitor',
            email: null,
        }

        const queryClient = createTestQueryClient()
        const wrapper = mount(DemoGovernancePage, {
            attachTo: document.body,
            props: {
                governanceOrdersTable: makeOrdersPayload(),
                exportTelemetry: {
                    export_audits: [],
                    export_approvals: [],
                    quota_events_count: 0,
                },
                transport: createMockTransport<TableRow<OrdersCells>>(),
            },
            global: {
                plugins: [
                    [VueQueryPlugin, { queryClient }],
                    [TabulaPlugin, { themes: DEMO_THEME_PRESETS }],
                ],
            },
        })
        await flushPromises()

        try {
            const banner = wrapper.get('[data-testid="governance-persona-banner"]')
            expect(banner.text()).toContain('guest')
            expect(banner.text()).toContain('Read / Submit Only')
            expect(wrapper.get('[data-testid="governance-quota-events-count"]').text()).toBe('0')
            expect(wrapper.get('[data-testid="export-approvals-panel"]').text()).toContain(
                'No export approval records found.',
            )
            expect(wrapper.get('[data-testid="export-audits-panel"]').text()).toContain(
                'No export audit entries recorded yet.',
            )
        } finally {
            wrapper.unmount()
        }

        const approvalTelemetry: DemoApprovalTelemetry = {
            approval_requests: SAMPLE_TELEMETRY.approval_requests,
        }
        const approvalsWrapper = mount(DemoApprovalsPage, {
            attachTo: document.body,
            props: {
                governanceApprovalsTable: makeApprovalsPayload(),
                approvalTelemetry,
                approvalsTransport: createMockTransport<TableRow<ApprovalsCells>>(),
            },
            global: {
                plugins: [
                    [VueQueryPlugin, { queryClient }],
                    [TabulaPlugin, { themes: DEMO_THEME_PRESETS }],
                ],
            },
        })
        await flushPromises()

        try {
            expect(approvalsWrapper.find('[data-tabula-table="governance_approvals"]').exists()).toBe(true)
            expect(approvalsWrapper.text()).toContain('ORD-2026-0002')
            expect(approvalsWrapper.get('[data-testid="approval-requests-panel"]').text()).toContain(
                'manager_review',
            )
            await approvalsWrapper.get('[data-testid="refresh-approval-telemetry-btn"]').trigger('click')
            expect(inertiaMocks.reload).toHaveBeenCalledWith(
                expect.objectContaining({ only: ['approvalTelemetry'] }),
            )
        } finally {
            approvalsWrapper.unmount()
        }
    })
})

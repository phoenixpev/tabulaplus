import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import DataTable from '../../resources/js/components/DataTable.vue'
import TableApprovalTrail from '../../resources/js/components/TableApprovalTrail.vue'
import { extractApprovalTrailData } from '../../resources/js/headless'
import {
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import type { ApprovalTrailSectionData } from '../../resources/js/types/wire'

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

function makeTrailData(
    overrides: Partial<ApprovalTrailSectionData> = {},
): ApprovalTrailSectionData {
    return {
        chain_key: 'expense_approval',
        status: 'pending',
        submission_attempt: 2,
        submitted_by_label: 'Alex Rivera',
        submitted_at: '2026-12-08T10:30:00.000Z',
        submission_note: 'Q4 conference travel receipts attached',
        external_driver: 'Jira',
        external_reference_id: 'FIN-412',
        external_reference_url: 'https://jira.example.test/browse/FIN-412',
        current_stage_key: 'finance',
        show_pending_stages: true,
        show_sla: true,
        stages: [
            {
                key: 'manager',
                label: 'Line Manager',
                state: 'approved',
                quorum_current: 1,
                quorum_required: 1,
                started_at: '2026-12-08T10:30:00.000Z',
                due_at: '2026-12-09T10:30:00.000Z',
                completed_at: '2026-12-08T11:15:00.000Z',
                is_overdue: false,
                overdue_seconds: 0,
                can_act: false,
            },
            {
                key: 'audit_precheck',
                label: 'Audit Precheck',
                state: 'skipped',
                quorum_current: 0,
                quorum_required: 1,
                started_at: null,
                due_at: null,
                completed_at: '2026-12-08T11:15:00.000Z',
                is_overdue: false,
                overdue_seconds: 0,
                can_act: false,
            },
            {
                key: 'finance',
                label: 'Finance Review',
                state: 'active',
                quorum_current: 1,
                quorum_required: 2,
                started_at: '2026-12-08T11:15:00.000Z',
                due_at: '2026-12-08T09:00:00.000Z',
                completed_at: null,
                is_overdue: true,
                overdue_seconds: 3 * 3600 + 20 * 60,
                can_act: true,
            },
            {
                key: 'vp',
                label: 'VP Sign-Off',
                state: 'pending',
                quorum_current: 0,
                quorum_required: 1,
                started_at: null,
                due_at: null,
                completed_at: null,
                is_overdue: false,
                overdue_seconds: 0,
                can_act: false,
            },
        ],
        steps: [
            {
                id: 'step_1',
                submission_attempt: 1,
                stage_key: 'manager',
                stage_label: 'Line Manager',
                stage_attempt: 1,
                decision: 'submit',
                actor_label: 'Alex Rivera',
                delegated_from_label: null,
                is_break_glass: false,
                break_glass_reason: null,
                comment: 'Initial submission',
                decided_at: '2026-12-07T09:00:00.000Z',
            },
            {
                id: 'step_2',
                submission_attempt: 1,
                stage_key: 'manager',
                stage_label: 'Line Manager',
                stage_attempt: 1,
                decision: 'reject',
                actor_label: 'Sam Lee',
                delegated_from_label: null,
                is_break_glass: false,
                break_glass_reason: null,
                comment: 'Missing hotel receipt',
                decided_at: '2026-12-07T14:00:00.000Z',
            },
            {
                id: 'step_3',
                submission_attempt: 2,
                stage_key: 'manager',
                stage_label: 'Line Manager',
                stage_attempt: 1,
                decision: 'approve',
                actor_label: 'Dana Kim',
                delegated_from_label: 'Sam Lee',
                is_break_glass: false,
                break_glass_reason: null,
                comment: 'Verified updated invoice',
                decided_at: '2026-12-08T11:15:00.000Z',
            },
            {
                id: 'step_4',
                submission_attempt: 2,
                stage_key: 'finance',
                stage_label: 'Finance Review',
                stage_attempt: 1,
                decision: 'approve',
                actor_label: 'Morgan CFO',
                delegated_from_label: null,
                is_break_glass: true,
                break_glass_reason: 'Month-end close deadline emergency override',
                comment: 'Emergency release',
                decided_at: '2026-12-08T12:00:00.000Z',
            },
        ],
        maker_checker: {
            blocked: true,
            can_break_glass: true,
            reason: 'You submitted this expense and cannot approve without break-glass.',
        },
        ...overrides,
    }
}

describe('TableApprovalTrail & extractApprovalTrailData', () => {
    it('extracts and validates approval_trail RowDetailSection payloads', () => {
        expect(extractApprovalTrailData(null)).toBeNull()
        expect(
            extractApprovalTrailData({
                key: 'kpis',
                type: 'stats',
                data: { items: [] },
            }),
        ).toBeNull()

        const parsed = extractApprovalTrailData({
            key: 'approval',
            title: 'Approval History',
            type: 'approval_trail',
            data: makeTrailData() as unknown as Record<string, unknown>,
        })
        expect(parsed).not.toBeNull()
        expect(parsed?.chain_key).toBe('expense_approval')
        expect(parsed?.stages).toHaveLength(4)
        expect(parsed?.steps).toHaveLength(4)
    })

    it('renders submission summary, external link, stage stepper, maker-checker notice, delegation and break-glass audit trail', () => {
        const wrapper = mount(TableApprovalTrail, {
            props: {
                data: makeTrailData(),
                locale: 'en-US',
                timezone: 'UTC',
            },
        })

        const root = wrapper.find('[data-tabula-approval-trail="expense_approval"]')
        expect(root.exists()).toBe(true)
        expect(root.attributes('data-tabula-approval-attempt')).toBe('2')
        expect(root.text()).toContain('Attempt #2')
        expect(root.text()).toContain('Alex Rivera')
        expect(root.text()).toContain('Q4 conference travel receipts attached')

        const extLink = wrapper.find('a[data-tabula-approval-external-link]')
        expect(extLink.exists()).toBe(true)
        expect(extLink.attributes('href')).toBe('https://jira.example.test/browse/FIN-412')
        expect(extLink.attributes('target')).toBe('_blank')
        expect(extLink.attributes('rel')).toBe('noopener noreferrer')
        expect(extLink.text()).toContain('Open in Jira (FIN-412)')

        // Maker-checker banner
        const makerNote = wrapper.find('[role="note"]')
        expect(makerNote.exists()).toBe(true)
        expect(makerNote.text()).toContain('You submitted this expense')
        expect(makerNote.text()).toContain('Break-glass override is permitted')

        // Stepper list & aria-current
        const stepper = wrapper.find('ol[role="list"][aria-label="Approval stages"]')
        expect(stepper.exists()).toBe(true)

        const managerStep = wrapper.find('[data-tabula-approval-step="manager"]')
        expect(managerStep.attributes('data-tabula-approval-step-state')).toBe('approved')
        expect(managerStep.attributes('aria-current')).toBeUndefined()

        const skippedStep = wrapper.find('[data-tabula-approval-step="audit_precheck"]')
        expect(skippedStep.attributes('data-tabula-approval-step-state')).toBe('skipped')

        const activeStep = wrapper.find('[data-tabula-approval-step="finance"]')
        expect(activeStep.attributes('data-tabula-approval-step-state')).toBe('active')
        expect(activeStep.attributes('aria-current')).toBe('step')
        expect(activeStep.text()).toContain('1 / 2 approvals')
        expect(activeStep.text()).toContain('Overdue 3h 20m')

        const pendingStep = wrapper.find('[data-tabula-approval-step="vp"]')
        expect(pendingStep.attributes('data-tabula-approval-step-state')).toBe('pending')

        // Timeline items with delegation & break-glass pills + RTL logical timeline connector
        const timeline = wrapper.find('ol[aria-label="Approval audit log"]')
        expect(timeline.classes()).toContain('border-s-2')
        expect(timeline.classes()).toContain('ps-4')

        const step3 = wrapper.find('[data-tabula-approval-history-item="step_3"]')
        expect(step3.find('[data-tabula-approval-delegated="true"]').text()).toBe(
            'Acting for Sam Lee',
        )

        const step4 = wrapper.find('[data-tabula-approval-history-item="step_4"]')
        expect(step4.find('[data-tabula-approval-break-glass="true"]').text()).toBe(
            'Break-glass override',
        )
        expect(step4.text()).toContain('Month-end close deadline emergency override')

        wrapper.unmount()
    })

    it('blocks unsafe javascript: external URLs and hides pending stages when show_pending_stages is false', () => {
        const wrapper = mount(TableApprovalTrail, {
            props: {
                data: makeTrailData({
                    show_pending_stages: false,
                    external_reference_url: 'javascript:alert("xss")',
                }),
            },
        })

        expect(wrapper.find('a').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-approval-external-link]').exists()).toBe(false)
        expect(wrapper.text()).toContain('Jira · FIN-412')
        expect(wrapper.find('[data-tabula-approval-step="vp"]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-approval-step="finance"]').exists()).toBe(true)
        wrapper.unmount()

        const hiddenSlaWrapper = mount(TableApprovalTrail, {
            props: {
                data: makeTrailData({
                    show_sla: false,
                    steps: [
                        {
                            id: 'step_w',
                            submission_attempt: 1,
                            stage_key: 'manager',
                            stage_label: 'Line Manager',
                            stage_attempt: 1,
                            decision: 'withdraw',
                            actor_label: 'Alex Rivera',
                            delegated_from_label: null,
                            is_break_glass: false,
                            break_glass_reason: null,
                            comment: 'Recalled for correction',
                            decided_at: '2026-12-08T10:00:00.000Z',
                        },
                        {
                            id: 'step_r',
                            submission_attempt: 2,
                            stage_key: 'finance',
                            stage_label: 'Finance Review',
                            stage_attempt: 1,
                            decision: 'return',
                            actor_label: 'Pat Lee',
                            delegated_from_label: null,
                            is_break_glass: false,
                            break_glass_reason: null,
                            comment: 'Send back to manager',
                            decided_at: '2026-12-08T12:30:00.000Z',
                        },
                    ],
                }),
            },
        })
        expect(hiddenSlaWrapper.text()).not.toContain('Overdue')
        expect(hiddenSlaWrapper.text()).toContain('Withdrawn')
        expect(hiddenSlaWrapper.text()).toContain('Returned')
        hiddenSlaWrapper.unmount()
    })

    it('lazy-loads TableApprovalTrail inside TableExpandableRow when section type is approval_trail', async () => {
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                name: 'expenses_detail',
                capabilities: { row_expanding: true },
                row_component: {
                    name: 'tabula:row-detail',
                    props: {},
                    interactions: [],
                    presentation: 'inline',
                    mode: 'lazy',
                },
            },
            columns: [createColumnSchema({ key: 'title', label: 'Expense' })],
            rows: [createTableRow({ _key: 'exp_1', cells: { title: 'Conference Flight' } })],
        })

        transport.enqueueRowDetailsResponse({
            row_key: 'exp_1',
            heading: 'Expense #1',
            sections: [
                {
                    key: 'approval_history',
                    title: 'Approval History',
                    type: 'approval_trail',
                    data: makeTrailData() as unknown as Record<string, unknown>,
                },
            ],
            actions: [],
        })

        const wrapper = mount(DataTable, {
            props: {
                initial: payload,
                transport,
                options: { syncUrl: false },
            },
        })

        await wrapper.find('[data-tabula-expand-btn="exp_1"]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const trail = wrapper.find('[data-tabula-approval-trail="expense_approval"]')
        expect(trail.exists()).toBe(true)
        expect(trail.find('[data-tabula-approval-step="finance"]').exists()).toBe(true)
        wrapper.unmount()
    })
})

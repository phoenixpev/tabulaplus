import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { computed, defineComponent, h } from 'vue'
import ApprovalStatusCell from '../../resources/js/cells/ApprovalStatusCell.vue'
import { provideTabulaCellEnv } from '../../resources/js/cells/cellEnv'
import DataTable from '../../resources/js/components/DataTable.vue'
import { formatApprovalProgress, formatSlaRemaining } from '../../resources/js/headless'
import { builtInCellComponents } from '../../resources/js/registry/componentRegistry'
import {
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import type { ApprovalStatusCellSchemaProps } from '../../resources/js/types/schema'
import type { ApprovalStatusCellValue } from '../../resources/js/types/wire'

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

function makeApprovalValue(
    overrides: Partial<ApprovalStatusCellValue> = {},
): ApprovalStatusCellValue {
    return {
        status: 'pending',
        submission_attempt: 1,
        current_stage_key: 'finance',
        current_stage_label: 'Finance',
        stage_index: 2,
        total_stages: 3,
        quorum_current: 1,
        quorum_required: 2,
        due_at: new Date(Date.now() + 6 * 3600 * 1000).toISOString(),
        is_overdue: false,
        overdue_seconds: 0,
        can_act: true,
        maker_blocked: false,
        tone: 'warning',
        ...overrides,
    }
}

function mountApprovalCell(options: {
    value?: ApprovalStatusCellValue | string | null | undefined
    rowProps?: ApprovalStatusCellValue | Record<string, unknown> | undefined
    componentProps?: Partial<ApprovalStatusCellSchemaProps>
}) {
    const column = createColumnSchema({
        key: 'approval_status',
        label: 'Approval',
        component: {
            name: 'tabula:approval-status',
            props: options.componentProps ?? {
                show_sla_badge: true,
                show_quorum_count: true,
                compact: false,
                stage_count: 3,
            },
            interactions: [],
        },
    })
    const row = createTableRow({
        _key: 'exp_1',
        cells: { approval_status: options.value ?? null },
        ...(options.rowProps !== undefined
            ? { _component_props: { approval_status: options.rowProps as Record<string, unknown> } }
            : {}),
    })

    const Host = defineComponent({
        setup() {
            provideTabulaCellEnv({
                searchTerm: computed(() => ''),
                highlightSearch: computed(() => false),
                locale: computed(() => 'en'),
                timezone: computed(() => 'UTC'),
                precognitionEnabled: computed(() => false),
                formatters: {},
                icons: {},
            })

            return () =>
                h(ApprovalStatusCell, {
                    value: options.value ?? null,
                    row,
                    column,
                    componentProps: options.componentProps ?? {
                        show_sla_badge: true,
                        show_quorum_count: true,
                        compact: false,
                        stage_count: 3,
                    },
                    rowProps: options.rowProps as Record<string, unknown> | undefined,
                    allowedInteractions: [],
                    isBusy: false,
                    error: null,
                    invoke: vi.fn(),
                })
        },
    })

    return mount(Host)
}

describe('ApprovalStatusCell & headless approval progress helpers', () => {
    afterEach(() => {
        vi.useRealTimers()
    })

    it('formats progress and SLA remaining cleanly via headless helpers', () => {
        const now = new Date('2026-12-08T12:00:00.000Z')
        expect(
            formatApprovalProgress(
                makeApprovalValue({
                    status: 'pending',
                    stage_index: 2,
                    total_stages: 3,
                    current_stage_label: 'Finance',
                }),
            ),
        ).toBe('Stage 2/3 · Finance')

        expect(
            formatApprovalProgress(
                makeApprovalValue({ status: 'approved', stage_index: 3, total_stages: 3 }),
            ),
        ).toBe('Approved (3/3)')
        expect(
            formatApprovalProgress(
                makeApprovalValue({ status: 'rejected', current_stage_label: 'VP Sign-Off' }),
            ),
        ).toBe('Rejected · VP Sign-Off')
        expect(formatApprovalProgress(makeApprovalValue({ status: 'cancelled' }))).toBe(
            'Cancelled',
        )

        expect(
            formatSlaRemaining(
                {
                    due_at: '2026-12-08T18:00:00.000Z',
                    is_overdue: false,
                    overdue_seconds: 0,
                },
                { now },
            ),
        ).toBe('Due in 6h')

        expect(
            formatSlaRemaining(
                {
                    due_at: '2026-12-08T08:00:00.000Z',
                    is_overdue: true,
                    overdue_seconds: 4 * 3600,
                },
                { now },
            ),
        ).toBe('Overdue 4h')

        expect(
            formatSlaRemaining(
                { due_at: null, is_overdue: false, overdue_seconds: 0 },
                { now },
            ),
        ).toBeNull()
    })

    it('renders unsubmitted empty state, full stage progress, quorum, actionable ring, and SLA badge', () => {
        const emptyWrapper = mountApprovalCell({ value: null })
        expect(emptyWrapper.text()).toBe('—')
        expect(emptyWrapper.find('[data-tabula-approval-status]').exists()).toBe(false)
        emptyWrapper.unmount()

        vi.useFakeTimers()
        vi.setSystemTime(new Date('2026-12-08T12:00:00.000Z'))

        const wrapper = mountApprovalCell({
            value: 'pending',
            rowProps: makeApprovalValue({
                due_at: '2026-12-08T18:00:00.000Z',
                is_overdue: false,
                quorum_current: 1,
                quorum_required: 2,
                can_act: true,
            }),
        })

        const root = wrapper.find('[data-tabula-approval-status]')
        expect(root.attributes('data-tabula-approval-status')).toBe('pending')
        expect(root.attributes('data-tabula-approval-stage')).toBe('finance')
        expect(root.attributes('data-tabula-approval-overdue')).toBe('false')
        expect(root.attributes('data-tabula-approval-actionable')).toBe('true')
        expect(wrapper.text()).toContain('Stage 2/3 · Finance')
        expect(wrapper.text()).toContain('1/2')
        expect(wrapper.text()).toContain('Action needed')
        expect(wrapper.text()).toContain('Due in 6h')
        expect(wrapper.find('.ring-tabula-accent\\/70').exists()).toBe(true)
        expect(wrapper.find('.motion-reduce\\:animate-none').exists()).toBe(true)
        wrapper.unmount()
    })

    it('renders overdue indicator, compact mode, and respects show_sla_badge / show_quorum_count flags', () => {
        const overdueWrapper = mountApprovalCell({
            value: makeApprovalValue({
                is_overdue: true,
                overdue_seconds: 3 * 3600 + 20 * 60,
                can_act: false,
                tone: 'danger',
            }),
            componentProps: {
                show_sla_badge: true,
                show_quorum_count: false,
                compact: false,
                stage_count: 3,
            },
        })
        expect(
            overdueWrapper.find('[data-tabula-approval-status]').attributes('data-tabula-approval-overdue'),
        ).toBe('true')
        expect(overdueWrapper.text()).toContain('Overdue 3h 20m')
        expect(overdueWrapper.text()).not.toContain('1/2')
        expect(overdueWrapper.text()).not.toContain('Action needed')
        overdueWrapper.unmount()

        const compactWrapper = mountApprovalCell({
            value: makeApprovalValue({
                is_overdue: true,
                overdue_seconds: 7200,
                tone: 'danger',
            }),
            componentProps: {
                show_sla_badge: true,
                show_quorum_count: true,
                compact: true,
                stage_count: 3,
            },
        })
        const root = compactWrapper.find('[data-tabula-approval-status]')
        expect(root.text()).toContain('2/3')
        expect(root.attributes('title')).toContain('Stage 2/3 · Finance')
        expect(root.attributes('title')).toContain('Overdue 2h')
        expect(compactWrapper.find('.sr-only').text()).toContain('Overdue 2h')
        compactWrapper.unmount()
    })

    it('sanitizes external reference URLs and rejects unsafe javascript: payloads', () => {
        const safeWrapper = mountApprovalCell({
            value: makeApprovalValue({
                external_driver: 'Jira',
                external_reference_id: 'FIN-412',
                external_reference_url: 'https://jira.example.test/browse/FIN-412',
            }),
        })
        const extLink = safeWrapper.find('a[data-tabula-approval-external-link]')
        expect(extLink.exists()).toBe(true)
        expect(extLink.attributes('href')).toBe('https://jira.example.test/browse/FIN-412')
        expect(extLink.attributes('target')).toBe('_blank')
        expect(extLink.attributes('rel')).toBe('noopener noreferrer')
        expect(extLink.attributes('data-tabula-stop-row-click')).toBeDefined()
        expect(extLink.text()).toContain('Jira · FIN-412')
        safeWrapper.unmount()

        const unsafeWrapper = mountApprovalCell({
            value: makeApprovalValue({
                external_driver: 'Jira',
                external_reference_id: 'FIN-999',
                external_reference_url: 'javascript:alert(1)',
            }),
        })
        expect(unsafeWrapper.find('a').exists()).toBe(false)
        expect(unsafeWrapper.find('[data-tabula-approval-external-link]').exists()).toBe(false)
        expect(unsafeWrapper.text()).toContain('Jira · FIN-999')
        unsafeWrapper.unmount()
    })

    it('lazy-loads tabula:approval-status inside DataTable with RTL dir support', async () => {
        expect(builtInCellComponents['tabula:approval-status']).toBeDefined()

        const payload = createTablePayload({
            schema: {
                name: 'expenses',
                dir: 'rtl',
            },
            columns: [
                createColumnSchema({ key: 'title', label: 'Expense' }),
                createColumnSchema({
                    key: 'approval_status',
                    label: 'Approval',
                    component: {
                        name: 'tabula:approval-status',
                        props: {
                            show_sla_badge: true,
                            show_quorum_count: true,
                            compact: false,
                            stage_count: 2,
                        },
                        interactions: [],
                    },
                }),
            ],
            rows: [
                createTableRow({
                    _key: 'e1',
                    cells: { title: 'Travel', approval_status: 'pending' },
                    _component_props: {
                        approval_status: makeApprovalValue({
                            stage_index: 1,
                            total_stages: 2,
                            current_stage_key: 'manager',
                            current_stage_label: 'Line Manager',
                            quorum_current: 0,
                            quorum_required: 1,
                        }) as unknown as Record<string, unknown>,
                    },
                }),
            ],
        })

        const wrapper = mount(DataTable, {
            props: {
                initial: payload,
                transport: createMockTransport(),
                options: { syncUrl: false },
            },
        })

        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find('[data-tabula-table="expenses"]').attributes('dir')).toBe('rtl')
        const cellStatus = wrapper.find('[data-tabula-approval-status="pending"]')
        expect(cellStatus.exists()).toBe(true)
        expect(cellStatus.attributes('data-tabula-approval-stage')).toBe('manager')
        expect(cellStatus.text()).toContain('Stage 1/2 · Line Manager')
        wrapper.unmount()
    })

    it('renders terminal approved/rejected/cancelled states and suppresses SLA badge when show_sla_badge is false', () => {
        const approvedWrap = mountApprovalCell({
            value: makeApprovalValue({
                status: 'approved',
                stage_index: 3,
                total_stages: 3,
                current_stage_key: null,
                current_stage_label: null,
                can_act: false,
                tone: 'success',
            }),
        })
        expect(
            approvedWrap.find('[data-tabula-approval-status]').attributes('data-tabula-approval-status'),
        ).toBe('approved')
        expect(
            approvedWrap.find('[data-tabula-approval-status]').attributes('data-tabula-approval-stage'),
        ).toBeUndefined()
        expect(approvedWrap.text()).toContain('Approved (3/3)')
        approvedWrap.unmount()

        const hiddenSlaWrap = mountApprovalCell({
            value: makeApprovalValue({
                status: 'pending',
                is_overdue: true,
                overdue_seconds: 3600,
                tone: 'danger',
            }),
            componentProps: {
                show_sla_badge: false,
                show_quorum_count: true,
                compact: false,
                stage_count: 3,
            },
        })
        expect(hiddenSlaWrap.text()).not.toContain('Overdue')
        expect(hiddenSlaWrap.text()).not.toContain('Due in')
        hiddenSlaWrap.unmount()
    })
})

import fs from 'node:fs'
import os from 'node:os'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { flushPromises, mount } from '@vue/test-utils'
import vue from '@vitejs/plugin-vue'
import { build } from 'vite'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import DataTable from '../../resources/js/components/DataTable.vue'
import TableBulkPartialFailureNotice from '../../resources/js/components/TableBulkPartialFailureNotice.vue'
import { extractPartialFailures } from '../../resources/js/headless'
import {
    TableHttpError,
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import type { UseServerTableReturn } from '../../resources/js/types/components'
import type { ActionSchema } from '../../resources/js/types/schema'
import type { ActionPartialFailureMeta } from '../../resources/js/types/wire'
import tabula from '../../resources/js/vite-plugin.mjs'

vi.mock('virtual:tabula-env', () => ({
    hasTanStackQuery: false,
    createTanStackQueryTransport: undefined,
}))

vi.mock('@inertiajs/vue3', async () => {
    const vueLib = await import('vue')
    return {
        router: {
            get: vi.fn(),
            reload: vi.fn(),
            prefetch: vi.fn(),
            visit: vi.fn(),
        },
        Link: vueLib.defineComponent({
            name: 'InertiaLinkStub',
            props: { href: { type: String, required: true } },
            setup(props, { attrs, slots }) {
                return () => vueLib.h('a', { ...attrs, href: props.href }, slots['default']?.())
            },
        }),
    }
})

function makeAction(
    overrides: Partial<Extract<ActionSchema, { type: 'function' }>> & { key: string },
): ActionSchema {
    return {
        key: overrides.key,
        type: 'function',
        label: overrides.label ?? overrides.key,
        icon: overrides.icon ?? null,
        variant: overrides.variant ?? 'default',
        confirm: overrides.confirm ?? null,
        fields: overrides.fields ?? [],
        route: null,
        frontend: null,
        ...(overrides.icon_only !== undefined ? { icon_only: overrides.icon_only } : {}),
        ...(overrides.max_records !== undefined ? { max_records: overrides.max_records } : {}),
        ...(overrides.match_columns !== undefined ? { match_columns: overrides.match_columns } : {}),
        ...(overrides.match_reason !== undefined ? { match_reason: overrides.match_reason } : {}),
        ...(overrides.allow_partial_failures !== undefined
            ? { allow_partial_failures: overrides.allow_partial_failures }
            : {}),
    }
}

describe('TableBulkPartialFailureNotice, approval conflict handling, disabled_reason & lazy bundle splitting', () => {
    const tempDirs: string[] = []

    beforeEach(() => {
        window.history.replaceState(null, '', '/')
    })

    afterEach(() => {
        vi.useRealTimers()
        vi.restoreAllMocks()
        while (tempDirs.length > 0) {
            const dir = tempDirs.pop()
            if (dir) {
                fs.rmSync(dir, { recursive: true, force: true })
            }
        }
    })

    it('extracts structured partial failures via extractPartialFailures helper', () => {
        expect(extractPartialFailures(null)).toBeNull()
        expect(extractPartialFailures({ meta: {} })).toBeNull()
        expect(
            extractPartialFailures({
                meta: {
                    succeeded_count: 2,
                    failed_count: 2,
                    total_count: 4,
                    truncated_failure_count: 5,
                    partial_failures: [
                        {
                            row_key: 'exp_2',
                            label: 'EXP-002',
                            code: 'maker_checker_violation',
                            message: 'Cannot approve your own record.',
                        },
                        {
                            row_key: 'exp_4',
                            code: 'external_driver_error',
                            message: 'Jira unreachable',
                        },
                    ],
                },
            }),
        ).toEqual({
            succeeded_count: 2,
            failed_count: 2,
            total_count: 4,
            truncated_failure_count: 5,
            partial_failures: [
                {
                    row_key: 'exp_2',
                    label: 'EXP-002',
                    code: 'maker_checker_violation',
                    message: 'Cannot approve your own record.',
                },
                {
                    row_key: 'exp_4',
                    code: 'external_driver_error',
                    message: 'Jira unreachable',
                },
            ],
        })
    })

    it('renders partial and all-failed notices with proper ARIA live roles, truncation text, and dismiss emit', async () => {
        const partialPayload: ActionPartialFailureMeta = {
            succeeded_count: 3,
            failed_count: 2,
            total_count: 5,
            truncated_failure_count: 10,
            partial_failures: [
                {
                    row_key: 'r2',
                    label: 'EXP-102',
                    code: 'already_submitted',
                    message: 'Already pending approval.',
                },
                {
                    row_key: 'r5',
                    label: 'EXP-105',
                    code: 'external_driver_error',
                    message: 'Upstream API returned 503.',
                },
            ],
        }

        const partialWrapper = mount(TableBulkPartialFailureNotice, {
            props: { failures: partialPayload },
        })
        const partialRoot = partialWrapper.find('[data-tabula-bulk-partial-failures]')
        expect(partialRoot.attributes('role')).toBe('status')
        expect(partialRoot.attributes('aria-live')).toBe('polite')
        expect(partialRoot.text()).toContain('3 of 5 succeeded · 2 skipped')
        expect(partialRoot.text()).toContain('+10 more skipped rows not shown.')

        const item2 = partialWrapper.find('[data-tabula-partial-failure-item="r2"]')
        expect(item2.attributes('data-tabula-partial-failure-code')).toBe('already_submitted')
        expect(item2.text()).toContain('EXP-102')
        expect(item2.text()).toContain('Already pending approval.')

        const dismissBtn = partialWrapper.find('[data-tabula-partial-failure-dismiss]')
        expect(dismissBtn.classes()).toContain('min-h-8')
        await dismissBtn.trigger('click')
        expect(partialWrapper.emitted('dismiss')).toHaveLength(1)
        partialWrapper.unmount()

        const allFailedWrapper = mount(TableBulkPartialFailureNotice, {
            props: {
                failures: {
                    succeeded_count: 0,
                    failed_count: 2,
                    total_count: 2,
                    partial_failures: [
                        {
                            row_key: 'r1',
                            code: 'maker_checker_violation',
                            message: 'Self-approval blocked.',
                        },
                    ],
                },
            },
        })
        const alertRoot = allFailedWrapper.find('[data-tabula-bulk-partial-failures]')
        expect(alertRoot.attributes('role')).toBe('alert')
        expect(alertRoot.attributes('aria-live')).toBeUndefined()
        expect(alertRoot.text()).toContain('0 of 2 succeeded · 2 skipped')
        allFailedWrapper.unmount()
    })

    it('keeps allow_partial_failures bulk buttons enabled across mixed eligibility, renders notice on partial failures, and clears on dismiss or clean bulk', async () => {
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                name: 'bulk_approvals',
                capabilities: { row_selection: true },
                selection: { enabled: true },
                bulk_actions: [
                    makeAction({
                        key: 'bulk_approve',
                        label: 'Approve Selected',
                        allow_partial_failures: true,
                    }),
                    makeAction({
                        key: 'strict_archive',
                        label: 'Strict Archive',
                        allow_partial_failures: false,
                    }),
                ],
            },
            columns: [createColumnSchema({ key: 'title', label: 'Expense' })],
            rows: [
                createTableRow({
                    _key: 'e1',
                    cells: { title: 'Hotel' },
                    _bulk_actions: ['bulk_approve', 'strict_archive'],
                }),
                createTableRow({
                    _key: 'e2',
                    cells: { title: 'Own Submission' },
                    _bulk_actions: [], // lacks both actions
                }),
            ],
        })

        let exposedTable!: UseServerTableReturn
        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
            slots: {
                toolbar: ({ table }: { table: UseServerTableReturn }) => {
                    exposedTable = table
                    return ''
                },
            },
        })

        // Select both rows (e1 eligible, e2 ineligible)
        await wrapper.find('[data-tabula-row="e1"] [data-tabula-select-cell] input').setValue(true)
        await wrapper.find('[data-tabula-row="e2"] [data-tabula-select-cell] input').setValue(true)
        await nextTick()

        const partialBtn = wrapper.find('[data-tabula-bulk-bar] [data-tabula-action="bulk_approve"]')
        const strictBtn = wrapper.find('[data-tabula-bulk-bar] [data-tabula-action="strict_archive"]')
        expect((partialBtn.element as HTMLButtonElement).disabled).toBe(false)
        expect((strictBtn.element as HTMLButtonElement).disabled).toBe(true)

        // Execute bulk_approve -> returns partial_failures -> mounts notice
        transport.enqueueActionResponse({
            ok: true,
            status: 'warning',
            message: 'Approved 1 of 2 records; 1 skipped.',
            refresh: 'none',
            clear_selection: false,
            redirect: null,
            download: null,
            undo: null,
            row: null,
            meta: {
                succeeded_count: 1,
                failed_count: 1,
                total_count: 2,
                partial_failures: [
                    {
                        row_key: 'e2',
                        label: 'Own Submission',
                        code: 'maker_checker_violation',
                        message: 'You cannot approve your own submission.',
                    },
                ],
            },
        })

        await partialBtn.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(exposedTable.lastBulkPartialFailures.value?.failed_count).toBe(1)
        const notice = wrapper.find('[data-tabula-bulk-partial-failures]')
        expect(notice.exists()).toBe(true)
        expect(notice.text()).toContain('1 of 2 succeeded · 1 skipped')
        expect(notice.text()).toContain('Own Submission')

        // Dismiss button clears the notice
        await notice.find('[data-tabula-partial-failure-dismiss]').trigger('click')
        await nextTick()
        expect(exposedTable.lastBulkPartialFailures.value).toBeNull()
        expect(wrapper.find('[data-tabula-bulk-partial-failures]').exists()).toBe(false)

        // Queued 202 bulk polling completing with partial_failures populates notice again
        vi.useFakeTimers()
        transport.enqueueActionResponse({
            mode: 'queued',
            batch_id: 'batch_partial_1',
            status: 'pending',
            status_url: '/tabula/bulk_approvals/action/batch_partial_1',
            total_rows: 2,
            poll_interval_ms: 250,
        })
        transport.enqueueActionStatusResponse({
            batch_id: 'batch_partial_1',
            status: 'completed',
            processed_rows: 2,
            total_rows: 2,
            message: 'Completed with warnings',
            error: null,
            result: {
                ok: true,
                status: 'warning',
                message: 'Approved 1 of 2 records; 1 skipped.',
                refresh: 'none',
                clear_selection: false,
                redirect: null,
                download: null,
                undo: null,
                row: null,
                meta: {
                    succeeded_count: 1,
                    failed_count: 1,
                    total_count: 2,
                    partial_failures: [
                        {
                            row_key: 'e2',
                            label: 'Own Submission',
                            code: 'maker_checker_violation',
                            message: 'Self-approval blocked.',
                        },
                    ],
                },
            },
        })
        await partialBtn.trigger('click')
        await flushPromises()
        vi.advanceTimersByTime(250)
        await flushPromises()
        vi.useRealTimers()
        expect(wrapper.find('[data-tabula-bulk-partial-failures]').exists()).toBe(true)

        // Clean bulk run clears lastBulkPartialFailures
        transport.enqueueActionResponse({
            ok: true,
            status: 'success',
            message: 'Approved 2 records.',
            refresh: 'none',
            clear_selection: true,
            redirect: null,
            download: null,
            undo: null,
            row: null,
            meta: {},
        })
        await partialBtn.trigger('click')
        await flushPromises()
        expect(exposedTable.lastBulkPartialFailures.value).toBeNull()
        expect(wrapper.find('[data-tabula-bulk-partial-failures]').exists()).toBe(false)

        wrapper.unmount()
    })

    it('handles 409 approval_state_conflict (row patch, detail refresh, warning toast) and 422 fallback form error', async () => {
        const transport = createMockTransport()
        const onError = vi.fn()
        const payload = createTablePayload({
            schema: {
                name: 'conflict_approvals',
                capabilities: { row_expanding: true },
                row_component: {
                    name: 'tabula:row-detail',
                    props: {},
                    interactions: [],
                    presentation: 'inline',
                    mode: 'lazy',
                },
                row_actions: [
                    makeAction({
                        key: 'review',
                        label: 'Review',
                        fields: [
                            { name: 'comment', label: 'Comment', type: 'textarea', required: false },
                        ],
                    }),
                ],
            },
            columns: [createColumnSchema({ key: 'status', label: 'Status' })],
            rows: [
                createTableRow({
                    _key: 'exp_1',
                    cells: { status: 'Pending' },
                    _actions: ['review'],
                }),
            ],
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false, onError } },
        })

        // 1) Open review dialog -> 422 with empty errors -> sets _form error
        await wrapper.find('[data-tabula-row="exp_1"] [data-tabula-action="review"]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        transport.enqueueActionResponse(
            new TableHttpError({
                message: 'External approval endpoint rejected submission.',
                status: 422,
                code: 'external_driver_error',
                errors: {},
            }),
        )
        await wrapper.find('[data-tabula-action="action-modal"] form').trigger('submit')
        await flushPromises()

        const modalAlert = wrapper.find('[data-tabula-action="action-modal"] [role="alert"]')
        expect(modalAlert.exists()).toBe(true)
        expect(modalAlert.text()).toContain('External approval endpoint rejected submission.')
        expect(wrapper.find('[data-tabula-action-toast]').exists()).toBe(false)
        expect(onError).not.toHaveBeenCalled()

        // 2) Submit again -> 409 approval_state_conflict with fresh row -> closes modal, patches row, shows warning toast
        transport.enqueueActionResponse(
            new TableHttpError({
                message: 'This approval stage was already updated by another user.',
                status: 409,
                code: 'approval_state_conflict',
                data: {
                    message: 'This approval stage was already updated by another user.',
                    code: 'approval_state_conflict',
                    row: createTableRow({
                        _key: 'exp_1',
                        cells: { status: 'Approved' },
                        _actions: [],
                    }),
                },
            }),
        )
        await wrapper.find('[data-tabula-action="action-modal"] form').trigger('submit')
        await flushPromises()

        expect(wrapper.find('[data-tabula-action="action-modal"]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-row="exp_1"]').text()).toContain('Approved')
        const toast = wrapper.find('[data-tabula-action-toast]')
        expect(toast.exists()).toBe(true)
        expect(toast.text()).toContain('This approval stage was already updated by another user.')
        expect(onError).not.toHaveBeenCalled()

        // 3) Detail scope 409 conflict without row payload triggers table refresh AND detail refresh
        transport.enqueueRowDetailsResponse({
            row_key: 'exp_1',
            heading: 'Expense 1',
            sections: [],
            actions: [makeAction({ key: 'detail_approve', label: 'Approve Detail' })],
        })
        await wrapper.find('[data-tabula-expand-btn="exp_1"]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        transport.enqueueActionResponse(
            new TableHttpError({
                message: 'Stage updated concurrently.',
                status: 409,
                code: 'approval_state_conflict',
                data: { message: 'Stage updated concurrently.', code: 'approval_state_conflict' },
            }),
        )
        transport.enqueueRowDetailsResponse({
            row_key: 'exp_1',
            heading: 'Expense 1 Refreshed',
            sections: [],
            actions: [],
        })
        await wrapper.find('[data-tabula-detail-action="detail_approve"]').trigger('click')
        await flushPromises()

        expect(transport.refreshCalls.some((c) => c.forceWriteConnection === true)).toBe(true)
        expect(wrapper.find('[data-tabula-expanded-row="exp_1"]').text()).toContain(
            'Expense 1 Refreshed',
        )

        wrapper.unmount()
    })

    it('pushes assertive error action toast alongside onError for inline (non-dialog) 422 and fallback errors without duplicating when dialog is open', async () => {
        const transport = createMockTransport()
        const onError = vi.fn()
        const payload = createTablePayload({
            schema: {
                name: 'inline_error_approvals',
                row_actions: [
                    makeAction({
                        key: 'submit_inline',
                        label: 'Submit Inline',
                    }),
                    makeAction({
                        key: 'approve_dialog',
                        label: 'Approve Dialog',
                        confirm: {
                            title: 'Confirm approval',
                            message: 'Proceed with approval?',
                            confirm_label: 'Confirm',
                            cancel_label: 'Cancel',
                        },
                    }),
                ],
            },
            columns: [createColumnSchema({ key: 'status', label: 'Status' })],
            rows: [
                createTableRow({
                    _key: 'exp_1',
                    cells: { status: 'Draft' },
                    _actions: ['submit_inline', 'approve_dialog'],
                }),
            ],
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false, onError } },
        })

        // 1) Inline 422 pushes assertive error toast and invokes onError
        transport.enqueueActionResponse(
            new TableHttpError({
                message: 'Record is already submitted for approval.',
                status: 422,
                code: 'already_submitted',
                errors: {},
            }),
        )
        await wrapper.find('[data-tabula-row="exp_1"] [data-tabula-action="submit_inline"]').trigger('click')
        await flushPromises()

        expect(onError).toHaveBeenCalledTimes(1)
        expect(onError.mock.calls[0]?.[0]).toBeInstanceOf(TableHttpError)
        expect(onError.mock.calls[0]?.[0]?.message).toBe('Record is already submitted for approval.')

        const toast422 = wrapper.find('[data-tabula-action-toast][data-tabula-toast-tone="error"]')
        expect(toast422.exists()).toBe(true)
        expect(toast422.attributes('role')).toBe('alert')
        expect(toast422.attributes('aria-live')).toBe('assertive')
        expect(toast422.text()).toContain('Record is already submitted for approval.')

        await toast422.find('[data-tabula-action-toast-dismiss]').trigger('click')
        await nextTick()
        expect(wrapper.find('[data-tabula-action-toast]').exists()).toBe(false)

        // 2) Inline 403 fallback pushes assertive error toast and invokes onError
        transport.enqueueActionResponse(
            new TableHttpError({
                message: 'Maker cannot approve their own submission.',
                status: 403,
                code: 'maker_checker_violation',
            }),
        )
        await wrapper.find('[data-tabula-row="exp_1"] [data-tabula-action="submit_inline"]').trigger('click')
        await flushPromises()

        expect(onError).toHaveBeenCalledTimes(2)
        expect(onError.mock.calls[1]?.[0]?.message).toBe('Maker cannot approve their own submission.')

        const toast403 = wrapper.find('[data-tabula-action-toast][data-tabula-toast-tone="error"]')
        expect(toast403.exists()).toBe(true)
        expect(toast403.attributes('role')).toBe('alert')
        expect(toast403.attributes('aria-live')).toBe('assertive')
        expect(toast403.text()).toContain('Maker cannot approve their own submission.')

        await toast403.find('[data-tabula-action-toast-dismiss]').trigger('click')
        await nextTick()

        // 3) Inline 500 fallback pushes assertive error toast and invokes onError
        transport.enqueueActionResponse(
            new TableHttpError({
                message: 'Upstream approval service unavailable.',
                status: 500,
            }),
        )
        await wrapper.find('[data-tabula-row="exp_1"] [data-tabula-action="submit_inline"]').trigger('click')
        await flushPromises()

        expect(onError).toHaveBeenCalledTimes(3)
        expect(onError.mock.calls[2]?.[0]?.message).toBe('Upstream approval service unavailable.')

        const toast500 = wrapper.find('[data-tabula-action-toast][data-tabula-toast-tone="error"]')
        expect(toast500.exists()).toBe(true)
        expect(toast500.attributes('role')).toBe('alert')
        expect(toast500.attributes('aria-live')).toBe('assertive')
        expect(toast500.text()).toContain('Upstream approval service unavailable.')

        await toast500.find('[data-tabula-action-toast-dismiss]').trigger('click')
        await nextTick()

        // 4) Dialog-open 500 fallback keeps error in modal without pushing duplicate error toast
        await wrapper.find('[data-tabula-row="exp_1"] [data-tabula-action="approve_dialog"]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        transport.enqueueActionResponse(
            new TableHttpError({
                message: 'Server error during approval.',
                status: 500,
            }),
        )
        await wrapper.find('[data-tabula-action="action-modal"] form').trigger('submit')
        await flushPromises()

        expect(onError).toHaveBeenCalledTimes(4)
        expect(wrapper.find('[data-tabula-action="action-modal"] [role="alert"]').text()).toContain(
            'Server error during approval.',
        )
        expect(wrapper.find('[data-tabula-action-toast]').exists()).toBe(false)

        wrapper.unmount()
    })

    it('disables row and detail action buttons with tooltip and blocks invocation when disabled_reason is set', async () => {
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                name: 'disabled_reasons',
                capabilities: { row_expanding: true },
                row_component: {
                    name: 'tabula:row-detail',
                    props: {},
                    interactions: [],
                    presentation: 'inline',
                    mode: 'lazy',
                },
                row_actions: [makeAction({ key: 'approve', label: 'Approve' })],
            },
            columns: [createColumnSchema({ key: 'title', label: 'Title' })],
            rows: [
                createTableRow({
                    _key: 'r1',
                    cells: { title: 'My Expense' },
                    _actions: ['approve'],
                    _action_meta: {
                        approve: {
                            disabled_reason: 'Self-approval is disabled for records you created.',
                        },
                    },
                }),
            ],
        })

        let exposedTable!: UseServerTableReturn
        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
            slots: {
                toolbar: ({ table }: { table: UseServerTableReturn }) => {
                    exposedTable = table
                    return ''
                },
            },
        })

        const rowBtn = wrapper.find('[data-tabula-row="r1"] [data-tabula-action="approve"]')
        expect((rowBtn.element as HTMLButtonElement).disabled).toBe(true)
        expect(rowBtn.attributes('title')).toBe(
            'Self-approval is disabled for records you created.',
        )

        // Programmatic triggerAction also refuses to fire when disabled_reason is present
        await exposedTable.triggerAction(payload.schema.row_actions[0]!, 'row', payload.data[0]!)
        expect(transport.actionCalls).toHaveLength(0)

        // Detail action button also respects row._action_meta[key].disabled_reason
        transport.enqueueRowDetailsResponse({
            row_key: 'r1',
            heading: 'My Expense',
            sections: [],
            actions: [makeAction({ key: 'approve', label: 'Approve' })],
        })
        await wrapper.find('[data-tabula-expand-btn="r1"]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const detailBtn = wrapper.find('[data-tabula-detail-action="approve"]')
        expect((detailBtn.element as HTMLButtonElement).disabled).toBe(true)
        expect(detailBtn.attributes('title')).toBe(
            'Self-approval is disabled for records you created.',
        )
        await exposedTable.triggerAction(payload.schema.row_actions[0]!, 'detail', payload.data[0]!)
        expect(transport.actionCalls).toHaveLength(0)

        wrapper.unmount()

        // Also verify row_actions_menu dropdown & mobile cards render disabled_reason
        const mobilePayload = createTablePayload({
            schema: {
                name: 'mobile_disabled',
                mobile_layout: { mode: 'cards', breakpoint: '640px' },
                row_actions: [makeAction({ key: 'approve', label: 'Approve' })],
            },
            columns: [createColumnSchema({ key: 'title', label: 'Title' })],
            rows: [
                createTableRow({
                    _key: 'm1',
                    cells: { title: 'Card Row' },
                    _actions: ['approve'],
                    _action_meta: {
                        approve: { disabled_reason: 'Blocked on mobile too.' },
                    },
                }),
            ],
        })
        const mobileWrapper = mount(DataTable, {
            props: { initial: mobilePayload, transport, options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()
        const mobileBtn = mobileWrapper.find('[data-tabula-mobile-card="m1"] [data-tabula-action="approve"]')
        expect((mobileBtn.element as HTMLButtonElement).disabled).toBe(true)
        expect(mobileBtn.attributes('title')).toBe('Blocked on mobile too.')
        mobileWrapper.unmount()
    })

    it('disables row actions with tooltip across TableRowContextMenu and all view modes when disabled_reason is set', async () => {
        const transport = createMockTransport()
        const reason = 'Maker cannot approve their own submission.'
        const disabledRow = createTableRow({
            _key: 'v1',
            cells: {
                title: 'Flight Ticket',
                status: 'pending',
                created_at: '2026-12-08',
                lat: 37.7749,
                lng: -122.4194,
            },
            _actions: ['approve'],
            _action_meta: {
                approve: { disabled_reason: reason },
            },
        })
        const baseColumns = [
            createColumnSchema({ key: 'title', label: 'Title' }),
            createColumnSchema({ key: 'status', label: 'Status' }),
            createColumnSchema({ key: 'created_at', label: 'Date' }),
            createColumnSchema({ key: 'lat', label: 'Lat' }),
            createColumnSchema({ key: 'lng', label: 'Lng' }),
        ]

        // 1) TableRowContextMenu
        const ctxPayload = createTablePayload({
            schema: {
                name: 'context_menu_disabled',
                capabilities: { context_menu: true },
                row_actions: [makeAction({ key: 'approve', label: 'Approve' })],
            },
            columns: baseColumns,
            rows: [disabledRow],
        })
        const ctxWrapper = mount(DataTable, {
            props: { initial: ctxPayload, transport, options: { syncUrl: false } },
        })
        await ctxWrapper.find('[data-tabula-row="v1"]').trigger('contextmenu', { clientX: 20, clientY: 30 })
        await vi.dynamicImportSettled()
        await flushPromises()

        const ctxItem = ctxWrapper.find('[data-tabula-context-item="approve"]')
        expect(ctxItem.exists()).toBe(true)
        expect((ctxItem.element as HTMLButtonElement).disabled).toBe(true)
        expect(ctxItem.attributes('title')).toBe(reason)
        expect(ctxItem.classes()).toContain('disabled:cursor-not-allowed')
        expect(ctxItem.classes()).toContain('disabled:opacity-45')
        await ctxItem.trigger('click')
        expect(transport.actionCalls).toHaveLength(0)
        ctxWrapper.unmount()

        // 2) All 6 view modes rendering row action buttons
        const viewSpecs: Array<{
            key: string
            component: string
            props: Record<string, unknown>
            beforeCheck?: (wrapper: ReturnType<typeof mount>) => Promise<void>
            selector: string
        }> = [
            {
                key: 'list',
                component: 'tabula:view-list',
                props: { title_column: 'title' },
                selector: '[data-tabula-view="list"] [data-tabula-action="approve"]',
            },
            {
                key: 'grid',
                component: 'tabula:view-grid',
                props: { title_column: 'title' },
                selector: '[data-tabula-view="grid"] [data-tabula-action="approve"]',
            },
            {
                key: 'split',
                component: 'tabula:view-split',
                props: { title_column: 'title' },
                selector: '[data-tabula-view="split"] [data-tabula-action="approve"]',
            },
            {
                key: 'kanban',
                component: 'tabula:view-kanban',
                props: {
                    group_by: 'status',
                    card_title: 'title',
                    columns: [{ key: 'pending', label: 'Pending' }],
                },
                selector: '[data-tabula-view="kanban"] [data-tabula-action="approve"]',
            },
            {
                key: 'timeline',
                component: 'tabula:view-timeline',
                props: { date_column: 'created_at', title_column: 'title', orientation: 'vertical' },
                selector: '[data-tabula-view="timeline"] [data-tabula-action="approve"]',
            },
            {
                key: 'map',
                component: 'tabula:view-map',
                props: { lat_column: 'lat', lng_column: 'lng', title_column: 'title' },
                beforeCheck: async (wrapper) => {
                    await wrapper.find('[data-tabula-map-pin="v1"]').trigger('click')
                    await nextTick()
                },
                selector: '[data-tabula-view="map"] [data-tabula-action="approve"]',
            },
            {
                key: 'tree',
                component: 'tabula:view-tree',
                props: { hierarchy_column: 'title' },
                selector: '[data-tabula-view="tree"] [data-tabula-action="approve"]',
            },
        ]

        for (const spec of viewSpecs) {
            const viewPayload = createTablePayload({
                state: { mode: spec.key },
                schema: {
                    name: `view_${spec.key}_disabled`,
                    row_actions: [makeAction({ key: 'approve', label: 'Approve' })],
                    view_modes: [
                        {
                            key: spec.key,
                            label: spec.key,
                            icon: 'list',
                            component: spec.component,
                            default: true,
                            props: spec.props,
                        },
                    ],
                },
                columns: baseColumns,
                rows: [disabledRow],
            })
            const viewWrapper = mount(DataTable, {
                props: { initial: viewPayload, transport, options: { syncUrl: false } },
            })
            await vi.dynamicImportSettled()
            await flushPromises()
            if (spec.beforeCheck) {
                await spec.beforeCheck(viewWrapper)
            }

            const btn = viewWrapper.find(spec.selector)
            expect(btn.exists(), `${spec.key} action button should render`).toBe(true)
            expect((btn.element as HTMLButtonElement).disabled).toBe(true)
            expect(btn.attributes('title')).toBe(reason)
            expect(btn.classes()).toContain('disabled:cursor-not-allowed')
            expect(btn.classes()).toContain('disabled:opacity-45')
            await btn.trigger('click')
            expect(transport.actionCalls).toHaveLength(0)
            viewWrapper.unmount()
        }
    })

    it('disables row actions across all TableTreeGridView surfaces (inline icon_only, row_actions_menu, and group menu) when disabled_reason is set', async () => {
        const transport = createMockTransport()
        const reason = 'Maker cannot approve their own submission.'
        const disabledRow = createTableRow({
            _key: 'v1',
            cells: { title: 'Flight Ticket' },
            _actions: ['approve'],
            _action_meta: {
                approve: { disabled_reason: reason },
            },
        })
        const baseColumns = [createColumnSchema({ key: 'title', label: 'Title' })]
        const treeViewModes = [
            {
                key: 'tree',
                label: 'Tree',
                icon: 'list',
                component: 'tabula:view-tree',
                default: true,
                props: { hierarchy_column: 'title' },
            },
        ]

        // 1) Inline icon_only button: disabled_reason takes precedence over icon_only label in title while keeping aria-label
        const inlineWrapper = mount(DataTable, {
            props: {
                initial: createTablePayload({
                    state: { mode: 'tree' },
                    schema: {
                        name: 'tree_inline_disabled',
                        row_actions: [makeAction({ key: 'approve', label: 'Approve', icon_only: true })],
                        view_modes: treeViewModes,
                    },
                    columns: baseColumns,
                    rows: [disabledRow],
                }),
                transport,
                options: { syncUrl: false },
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        const inlineBtn = inlineWrapper.find('[data-tabula-view="tree"] [data-tabula-action="approve"]')
        expect(inlineBtn.exists()).toBe(true)
        expect((inlineBtn.element as HTMLButtonElement).disabled).toBe(true)
        expect(inlineBtn.attributes('disabled')).toBeDefined()
        expect(inlineBtn.attributes('title')).toBe(reason)
        expect(inlineBtn.attributes('aria-label')).toBe('Approve')
        expect(inlineBtn.classes()).toContain('disabled:cursor-not-allowed')
        expect(inlineBtn.classes()).toContain('disabled:opacity-45')
        await inlineBtn.trigger('click')
        expect(transport.actionCalls).toHaveLength(0)
        inlineWrapper.unmount()

        // 2) row_actions_menu dropdown item
        const menuWrapper = mount(DataTable, {
            props: {
                initial: createTablePayload({
                    state: { mode: 'tree' },
                    schema: {
                        name: 'tree_menu_disabled',
                        row_actions_menu: { enabled: true },
                        row_actions: [makeAction({ key: 'approve', label: 'Approve' })],
                        view_modes: treeViewModes,
                    },
                    columns: baseColumns,
                    rows: [disabledRow],
                }),
                transport,
                options: { syncUrl: false },
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await menuWrapper.find('[data-tabula-view="tree"] [data-tabula-row-actions-menu="v1"]').trigger('click')
        await nextTick()
        const menuItem = menuWrapper.find('[data-tabula-view="tree"] [role="menuitem"][data-tabula-action="approve"]')
        expect(menuItem.exists()).toBe(true)
        expect((menuItem.element as HTMLButtonElement).disabled).toBe(true)
        expect(menuItem.attributes('disabled')).toBeDefined()
        expect(menuItem.attributes('title')).toBe(reason)
        expect(menuItem.classes()).toContain('disabled:cursor-not-allowed')
        expect(menuItem.classes()).toContain('disabled:opacity-45')
        await menuItem.trigger('click')
        expect(transport.actionCalls).toHaveLength(0)
        menuWrapper.unmount()

        // 3) Action group menu item
        const groupWrapper = mount(DataTable, {
            props: {
                initial: createTablePayload({
                    state: { mode: 'tree' },
                    schema: {
                        name: 'tree_group_disabled',
                        row_actions: [
                            {
                                key: 'more',
                                type: 'group',
                                label: 'More',
                                icon: null,
                                variant: 'default',
                                confirm: null,
                                fields: [],
                                actions: [makeAction({ key: 'approve', label: 'Approve' })],
                            },
                        ],
                        view_modes: treeViewModes,
                    },
                    columns: baseColumns,
                    rows: [disabledRow],
                }),
                transport,
                options: { syncUrl: false },
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await groupWrapper
            .find('[data-tabula-view="tree"] [data-tabula-row-action-group] [data-tabula-action-menu]')
            .trigger('click')
        await nextTick()
        const groupItem = groupWrapper.find('[data-tabula-view="tree"] [role="menuitem"][data-tabula-action="approve"]')
        expect(groupItem.exists()).toBe(true)
        expect((groupItem.element as HTMLButtonElement).disabled).toBe(true)
        expect(groupItem.attributes('disabled')).toBeDefined()
        expect(groupItem.attributes('title')).toBe(reason)
        expect(groupItem.classes()).toContain('disabled:cursor-not-allowed')
        expect(groupItem.classes()).toContain('disabled:opacity-45')
        await groupItem.trigger('click')
        expect(transport.actionCalls).toHaveLength(0)
        groupWrapper.unmount()
    })

    it('keeps ApprovalStatusCell, TableApprovalTrail, and TableBulkPartialFailureNotice out of the initial DataTable entry bundle', async () => {
        const currentDir = path.dirname(fileURLToPath(import.meta.url))
        const packageRoot = path.resolve(currentDir, '../..')
        const projectRoot = fs.mkdtempSync(path.join(os.tmpdir(), 'tabula-approvals-bundle-'))
        tempDirs.push(projectRoot)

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
            .filter((chunk) => chunk.type === 'chunk')

        const entryChunk = chunks.find((chunk) => chunk.isEntry)
        expect(entryChunk).toBeDefined()
        const entryModules = entryChunk?.moduleIds ?? []
        const asyncModules = chunks.filter((chunk) => !chunk.isEntry).flatMap((chunk) => chunk.moduleIds)

        for (const lazyFile of [
            'ApprovalStatusCell.vue',
            'TableApprovalTrail.vue',
            'TableBulkPartialFailureNotice.vue',
        ]) {
            expect(entryModules.some((id) => id.endsWith(`/${lazyFile}`))).toBe(false)
            expect(asyncModules.some((id) => id.endsWith(`/${lazyFile}`))).toBe(true)
        }
    }, 20_000)
})

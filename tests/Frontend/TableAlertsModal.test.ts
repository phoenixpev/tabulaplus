import { type DOMWrapper, flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import DataTable from '../../resources/js/components/DataTable.vue'
import {
    createColumnSchema,
    createMockTransport,
    createTablePayload,
} from '../../resources/js/testing'

vi.mock('virtual:tabula-env', () => ({
    hasTanStackQuery: false,
    createTanStackQueryTransport: undefined,
}))

function findFieldByLabel(
    wrapper: Pick<VueWrapper, 'find'>,
    containerSelector: string,
    labelText: string,
): DOMWrapper<Element> {
    const container = wrapper.find(containerSelector)
    expect(container.exists()).toBe(true)
    const label = container.findAll('label').find((el) => el.text().trim() === labelText)
    expect(label).toBeDefined()
    const forId = label!.attributes('for')
    expect(forId).toBeTruthy()
    const control = container.find(`[id="${forId}"]`)
    expect(control.exists()).toBe(true)
    return control
}

describe('TableAlertsModal & DataTable lazy alert triggers', () => {
    beforeEach(() => {
        window.history.replaceState(null, '', '/')
    })

    it('renders zero alert triggers, zero modal DOM, and makes zero list_alerts calls when disabled', async () => {
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                name: 'orders',
                capabilities: {
                    saved_views: true,
                    table_alerts: false,
                },
            },
            dynamic: {
                views: [
                    {
                        id: 'v1',
                        name: 'Open Orders',
                        group: null,
                        is_preset: false,
                        is_shared: false,
                        is_locked: false,
                        is_pinned: false,
                        is_default: false,
                        can_edit: true,
                        state: {},
                    },
                ],
            },
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find('[data-tabula-alerts-btn]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-alerts-modal]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-view-alert="v1"]').exists()).toBe(false)
        expect(transport.setCalls.some((call) => call.payload.operation === 'list_alerts')).toBe(
            false,
        )

        wrapper.unmount()
    })

    it('lazily mounts TableAlertsModal, evaluates live dry-run tests, toggles run history, and creates/toggles/deletes alerts', async () => {
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                name: 'payouts',
                capabilities: {
                    saved_views: true,
                    table_alerts: true,
                },
                alerts: {
                    metrics: [
                        {
                            key: 'row_count',
                            label: 'Failed payouts',
                            aggregate: 'count',
                            column: null,
                        },
                        {
                            key: 'sum:amount_cents',
                            label: 'Total overdue amount',
                            aggregate: 'sum',
                            column: 'amount_cents',
                            format: { type: 'money', currency: 'USD', divisor: 100 },
                        },
                    ],
                    operators: [
                        'gt',
                        'gte',
                        'lt',
                        'lte',
                        'eq',
                        'neq',
                        'delta_gt',
                        'delta_pct_lt',
                    ],
                    presets: ['hourly', 'daily', 'weekdays', 'weekly'],
                    allow_delta_conditions: true,
                    allow_recovery_notification: true,
                    allow_team_recipients: false,
                    allowed_recipient_domains: [],
                    default_cooldown_minutes: 120,
                    min_cooldown_minutes: 15,
                    max_per_user: 10,
                    max_recipients: 5,
                    min_interval_minutes: 60,
                    channels: [
                        { key: 'mail', label: 'Email', target_mode: 'self_only' },
                    ],
                    default_timezone: 'UTC',
                },
            },
            columns: [createColumnSchema({ key: 'amount_cents', label: 'Amount' })],
            dynamic: {
                views: [
                    {
                        id: 'view_failed',
                        name: 'Failed Payouts',
                        group: null,
                        is_preset: false,
                        is_shared: false,
                        is_locked: false,
                        is_pinned: false,
                        is_default: false,
                        can_edit: true,
                        state: { filters: { status: 'failed' } },
                    },
                ],
            },
        })

        transport.enqueueSetResponse({
            ok: true,
            alerts: [
                {
                    id: 'alert_existing_1',
                    name: 'High Payout Volume',
                    saved_view_id: 'view_failed',
                    saved_view_name: 'Failed Payouts',
                    state: { filters: { status: 'failed' } },
                    condition: {
                        metric: 'sum:amount_cents',
                        operator: 'gte',
                        threshold: 500000,
                        only_on_state_change: true,
                        notify_on_recovery: true,
                        cooldown_minutes: 120,
                    },
                    cadence: { preset: 'hourly', hour: null, minute: 0 },
                    timezone: 'UTC',
                    channel: 'mail',
                    recipients: ['self'],
                    is_enabled: true,
                    status: 'active',
                    paused_reason: null,
                    is_in_alert_state: true,
                    last_value: 750000,
                    last_evaluated_at: '2026-01-01T12:00:00Z',
                    last_triggered_at: '2026-01-01T12:00:00Z',
                    next_run_at: '2026-01-01T13:00:00Z',
                    recent_runs: [
                        {
                            id: 'run_1',
                            outcome: 'triggered',
                            value: 750000,
                            previous_value: 100000,
                            error: null,
                            evaluated_at: '2026-01-01T12:00:00Z',
                        },
                        {
                            id: 'run_2',
                            outcome: 'ok',
                            value: 100000,
                            previous_value: null,
                            error: null,
                            evaluated_at: '2026-01-01T11:00:00Z',
                        },
                    ],
                    created_at: '2026-01-01T00:00:00Z',
                    updated_at: '2026-01-01T12:00:00Z',
                },
            ],
            quota: { used: 1, max: 10 },
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(transport.setCalls.some((c) => c.payload.operation === 'list_alerts')).toBe(false)

        const trigger = wrapper.find('[data-tabula-alerts-btn]')
        expect(trigger.exists()).toBe(true)
        ;(trigger.element as HTMLElement).focus()
        await trigger.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const modal = wrapper.find('[data-tabula-alerts-modal]')
        expect(modal.exists()).toBe(true)
        expect(modal.find('[role="dialog"]').attributes('aria-modal')).toBe('true')
        expect(modal.element.contains(document.activeElement)).toBe(true)

        // Existing triggered alert + collapsible runs history
        const existingItem = wrapper.find('[data-tabula-alert-item="alert_existing_1"]')
        expect(existingItem.text()).toContain('Triggered')
        expect(existingItem.find('[data-tabula-alert-runs="alert_existing_1"]').exists()).toBe(true)
        expect(existingItem.text()).not.toContain('run_1')

        await existingItem.find('[data-tabula-alert-runs-toggle="alert_existing_1"]').trigger('click')
        expect(existingItem.text()).toContain('triggered')
        expect(existingItem.text()).toContain('750000')

        // Switch to Create Alert form
        await wrapper.find('[data-tabula-alerts-tab="form"]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-alert-form]').exists()).toBe(true)

        await findFieldByLabel(wrapper, '[data-tabula-alert-form]', 'Alert name').setValue(
            'Signups Dropped',
        )
        await wrapper.find('[data-tabula-alert-metric]').setValue('row_count')
        await wrapper.find('[data-tabula-alert-operator]').setValue('gt')
        await wrapper.find('[data-tabula-alert-threshold]').setValue('20')

        // Test live preview: would_trigger = true
        transport.enqueueSetResponse({
            ok: true,
            metric: 'row_count',
            current_value: 25,
            formatted_value: '25',
            would_trigger: true,
            requires_baseline: false,
        })
        await wrapper.find('[data-tabula-alert-test-btn]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-alert-test-result]').text()).toContain(
            'Current value: 25 — would trigger immediately',
        )

        // Test live preview for delta condition: requires_baseline = true
        await wrapper.find('[data-tabula-alert-operator]').setValue('delta_pct_lt')
        await wrapper.find('[data-tabula-alert-threshold]').setValue('-25')
        transport.enqueueSetResponse({
            ok: true,
            metric: 'row_count',
            current_value: 18,
            formatted_value: '18',
            would_trigger: false,
            requires_baseline: true,
        })
        await wrapper.find('[data-tabula-alert-test-btn]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-alert-test-result]').text()).toContain(
            'baseline required on first scheduled run',
        )

        await wrapper.find('[data-tabula-alert-cooldown]').setValue('90')
        await wrapper.find('[data-tabula-alert-recovery]').setValue(true)
        await wrapper.find('[data-tabula-alert-form]').trigger('submit')
        await flushPromises()

        const createCall = transport.setCalls.find((c) => c.payload.operation === 'create_alert')
        expect(createCall).toBeDefined()
        if (createCall && createCall.payload.operation === 'create_alert') {
            expect(createCall.payload.name).toBe('Signups Dropped')
            expect(createCall.payload.condition).toEqual({
                metric: 'row_count',
                operator: 'delta_pct_lt',
                threshold: -25,
                only_on_state_change: true,
                notify_on_recovery: true,
                cooldown_minutes: 90,
            })
        }

        // Verify created alert appears in list and can be edited/toggled/deleted
        const createdAlertId = 'alert_4'
        expect(wrapper.find(`[data-tabula-alert-item="${createdAlertId}"]`).exists()).toBe(true)

        await wrapper.find(`[data-tabula-alert-edit="${createdAlertId}"]`).trigger('click')
        await flushPromises()
        await findFieldByLabel(wrapper, '[data-tabula-alert-form]', 'Alert name').setValue(
            'Signups Dropped (Edited)',
        )
        await wrapper.find('[data-tabula-alert-form]').trigger('submit')
        await flushPromises()
        const updateCall = transport.setCalls.find((c) => c.payload.operation === 'update_alert')
        expect(updateCall).toBeDefined()
        if (updateCall && updateCall.payload.operation === 'update_alert') {
            expect(updateCall.payload.name).toBe('Signups Dropped (Edited)')
        }

        await wrapper.find(`[data-tabula-alert-toggle="${createdAlertId}"]`).trigger('click')
        await flushPromises()
        expect(
            transport.setCalls.some(
                (c) =>
                    c.payload.operation === 'toggle_alert' &&
                    c.payload.alert_id === createdAlertId &&
                    c.payload.is_enabled === false,
            ),
        ).toBe(true)

        await wrapper.find(`[data-tabula-alert-delete="${createdAlertId}"]`).trigger('click')
        await flushPromises()
        expect(wrapper.find(`[data-tabula-alert-item="${createdAlertId}"]`).exists()).toBe(true)
        const confirmDeleteBtn = wrapper.find(
            `[data-tabula-alert-confirm-delete="${createdAlertId}"]`,
        )
        expect(confirmDeleteBtn.exists()).toBe(true)
        await confirmDeleteBtn.trigger('click')
        await flushPromises()
        expect(wrapper.find(`[data-tabula-alert-item="${createdAlertId}"]`).exists()).toBe(false)

        // Escape closes modal and restores focus
        await wrapper.find('[data-tabula-alerts-modal]').trigger('keydown.escape')
        await flushPromises()
        expect(wrapper.find('[data-tabula-alerts-modal]').exists()).toBe(false)
        expect(document.activeElement).toBe(trigger.element)

        // Quick-subscribe trigger in TableViewsBar pre-binds saved_view_id
        await wrapper.find('[data-tabula-view-alert="view_failed"]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        const viewSelect = findFieldByLabel(wrapper, '[data-tabula-alert-form]', 'Filters & view')
        expect((viewSelect.element as HTMLSelectElement).value).toBe('view_failed')

        wrapper.unmount()
    }, 15_000)

    it('hides delta operators and recovery checkbox when disabled and supports paused_unauthorized re-verify', async () => {
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                name: 'signups',
                capabilities: { table_alerts: true },
                alerts: {
                    metrics: [{ key: 'row_count', label: 'Row count', aggregate: 'count', column: null }],
                    operators: ['gt', 'lt'],
                    presets: ['daily'],
                    allow_delta_conditions: false,
                    allow_recovery_notification: false,
                    allow_team_recipients: false,
                    allowed_recipient_domains: [],
                    default_cooldown_minutes: 60,
                    min_cooldown_minutes: 15,
                    max_per_user: 10,
                    max_recipients: 5,
                    min_interval_minutes: 60,
                    channels: [{ key: 'mail', label: 'Email', target_mode: 'self_only' }],
                    default_timezone: 'UTC',
                },
            },
        })

        transport.enqueueSetResponse({
            ok: true,
            alerts: [
                {
                    id: 'alert_paused_1',
                    name: 'Revoked Alert',
                    saved_view_id: null,
                    saved_view_name: null,
                    state: {},
                    condition: {
                        metric: 'row_count',
                        operator: 'gt',
                        threshold: 5,
                        only_on_state_change: true,
                        cooldown_minutes: 60,
                    },
                    cadence: { preset: 'daily', hour: 9, minute: 0 },
                    timezone: 'UTC',
                    channel: 'mail',
                    recipients: ['self'],
                    is_enabled: false,
                    status: 'paused_unauthorized',
                    paused_reason: 'alert_unauthorized',
                    is_in_alert_state: false,
                    last_value: null,
                    last_evaluated_at: null,
                    last_triggered_at: null,
                    next_run_at: null,
                    recent_runs: [],
                    created_at: '2026-01-01T00:00:00Z',
                    updated_at: '2026-01-01T00:00:00Z',
                },
            ],
            quota: { used: 1, max: 10 },
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-alerts-btn]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const pausedItem = wrapper.find('[data-tabula-alert-item="alert_paused_1"]')
        expect(pausedItem.find('[data-tabula-alert-paused-banner]').exists()).toBe(true)
        expect(pausedItem.text()).toContain('Paused — permission changed')
        expect(pausedItem.text()).toContain('alert_unauthorized')

        await wrapper.find('[data-tabula-alerts-tab="form"]').trigger('click')
        await flushPromises()

        expect(wrapper.find('optgroup[label="Change vs. previous check"]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-alert-recovery]').exists()).toBe(false)

        // Clearing threshold prevents silent submission as 0
        await findFieldByLabel(wrapper, '[data-tabula-alert-form]', 'Alert name').setValue(
            'Empty Threshold Test',
        )
        await wrapper.find('[data-tabula-alert-threshold]').setValue('')
        await wrapper.find('[data-tabula-alert-form]').trigger('submit')
        await flushPromises()

        expect(wrapper.text()).toContain('Please enter a numeric threshold.')
        expect(transport.setCalls.some((c) => c.payload.operation === 'create_alert')).toBe(false)

        wrapper.unmount()
    })

    it('preserves stored custom filter state when testing/editing an alert and displays paused_failed error', async () => {
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                name: 'signups',
                capabilities: { table_alerts: true },
                alerts: {
                    metrics: [{ key: 'row_count', label: 'Row count', aggregate: 'count', column: null }],
                    operators: ['gt', 'lt'],
                    presets: ['daily'],
                    allow_delta_conditions: false,
                    allow_recovery_notification: false,
                    allow_team_recipients: false,
                    allowed_recipient_domains: [],
                    default_cooldown_minutes: 60,
                    min_cooldown_minutes: 15,
                    max_per_user: 10,
                    max_recipients: 5,
                    min_interval_minutes: 60,
                    channels: [{ key: 'mail', label: 'Email', target_mode: 'self_only' }],
                    default_timezone: 'UTC',
                },
            },
            state: { search: '' },
        })

        transport.enqueueSetResponse({
            ok: true,
            alerts: [
                {
                    id: 'alert_failed_custom',
                    name: 'Failed Custom Alert',
                    saved_view_id: null,
                    saved_view_name: null,
                    state: { search: 'vip_accounts' },
                    condition: {
                        metric: 'row_count',
                        operator: 'gt',
                        threshold: 3,
                        only_on_state_change: true,
                        cooldown_minutes: 60,
                    },
                    cadence: { preset: 'daily', hour: 9, minute: 0 },
                    timezone: 'UTC',
                    channel: 'mail',
                    recipients: ['self'],
                    is_enabled: false,
                    status: 'paused_failed',
                    paused_reason: 'max_consecutive_failures',
                    is_in_alert_state: false,
                    last_value: null,
                    last_evaluated_at: '2026-01-01T12:00:00Z',
                    last_triggered_at: null,
                    next_run_at: null,
                    recent_runs: [
                        {
                            id: 'run_err_1',
                            outcome: 'failed',
                            value: null,
                            previous_value: null,
                            error: 'SQL timeout exceeded',
                            evaluated_at: '2026-01-01T12:00:00Z',
                        },
                    ],
                    created_at: '2026-01-01T00:00:00Z',
                    updated_at: '2026-01-01T12:00:00Z',
                },
            ],
            quota: { used: 1, max: 10 },
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-alerts-btn]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const failedItem = wrapper.find('[data-tabula-alert-item="alert_failed_custom"]')
        expect(failedItem.text()).toContain('SQL timeout exceeded')

        await wrapper.find('[data-tabula-alert-edit="alert_failed_custom"]').trigger('click')
        await flushPromises()

        await wrapper.find('[data-tabula-alert-test-btn]').trigger('click')
        await flushPromises()

        const testCall = transport.setCalls.find((c) => c.payload.operation === 'test_alert')
        expect(testCall).toBeDefined()
        if (testCall && testCall.payload.operation === 'test_alert') {
            expect(testCall.payload.state).toEqual({ search: 'vip_accounts' })
        }

        await findFieldByLabel(wrapper, '[data-tabula-alert-form]', 'Alert name').setValue(
            'Custom Alert Renamed',
        )
        await wrapper.find('[data-tabula-alert-form]').trigger('submit')
        await flushPromises()

        const updateCall = transport.setCalls.find((c) => c.payload.operation === 'update_alert')
        expect(updateCall).toBeDefined()
        if (updateCall && updateCall.payload.operation === 'update_alert') {
            expect(updateCall.payload.state).toBeUndefined()
            expect(updateCall.payload.name).toBe('Custom Alert Renamed')
        }

        wrapper.unmount()
    })
})

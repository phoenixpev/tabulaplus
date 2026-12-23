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

describe('TableScheduleModal & DataTable lazy schedule triggers', () => {
    beforeEach(() => {
        window.history.replaceState(null, '', '/')
    })

    it('renders zero schedule triggers, zero modal DOM, and makes zero list_schedules calls when disabled', async () => {
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                name: 'orders',
                capabilities: {
                    exports: true,
                    saved_views: true,
                    scheduled_reports: false,
                },
                exports: {
                    formats: [{ key: 'csv', label: 'CSV' }],
                    allow_column_selection: true,
                    allow_scope_selection: true,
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

        expect(wrapper.find('[data-tabula-schedule-btn]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-schedule-modal]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-view-schedule="v1"]').exists()).toBe(false)

        await wrapper.find('[data-tabula-export-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(wrapper.find('[data-tabula-export-to-schedule]').exists()).toBe(false)
        expect(
            transport.setCalls.some((call) => call.payload.operation === 'list_schedules'),
        ).toBe(false)

        wrapper.unmount()
    })

    it('lazily mounts TableScheduleModal on trigger, creates/edits/toggles/runs/deletes schedules, and shows paused_unauthorized banner', async () => {
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                name: 'invoices',
                dir: 'rtl',
                capabilities: {
                    exports: true,
                    saved_views: true,
                    scheduled_reports: true,
                },
                exports: {
                    formats: [
                        { key: 'csv', label: 'CSV' },
                        { key: 'xlsx', label: 'Excel' },
                    ],
                    allow_column_selection: true,
                    allow_scope_selection: true,
                },
                scheduled_reports: {
                    presets: ['hourly', 'daily', 'weekdays', 'weekly', 'monthly'],
                    allow_custom_time: true,
                    allow_column_selection: true,
                    allow_team_recipients: true,
                    allow_run_now: true,
                    allowed_recipient_domains: ['acme.com'],
                    max_per_user: 5,
                    max_recipients: 3,
                    min_interval_minutes: 60,
                    formats: [
                        { key: 'csv', label: 'CSV' },
                        { key: 'xlsx', label: 'Excel' },
                    ],
                    channels: [
                        {
                            key: 'mail',
                            label: 'Email',
                            target_mode: 'emails',
                            placeholder: 'colleague@acme.com',
                        },
                        {
                            key: 'slack',
                            label: 'Slack',
                            target_mode: 'select_targets',
                            targets: [
                                { key: '#finance', label: '#finance' },
                                { key: '#ops', label: '#ops' },
                            ],
                        },
                    ],
                    default_timezone: 'America/New_York',
                },
            },
            columns: [
                createColumnSchema({ key: 'number', label: 'Invoice #' }),
                createColumnSchema({ key: 'amount', label: 'Amount' }),
            ],
            dynamic: {
                views: [
                    {
                        id: 'view_overdue',
                        name: 'Overdue Invoices',
                        group: null,
                        is_preset: false,
                        is_shared: false,
                        is_locked: false,
                        is_pinned: false,
                        is_default: false,
                        can_edit: true,
                        state: { search: 'overdue' },
                    },
                ],
            },
        })

        // Seed list_schedules with one paused_unauthorized schedule on first open
        transport.enqueueSetResponse({
            ok: true,
            schedules: [
                {
                    id: 'sched_paused_1',
                    name: 'Legacy Report',
                    saved_view_id: 'view_overdue',
                    saved_view_name: 'Overdue Invoices',
                    state: { search: 'overdue' },
                    format: 'csv',
                    columns: ['number'],
                    cadence: { preset: 'daily', hour: 8, minute: 0 },
                    timezone: 'America/New_York',
                    channel: 'mail',
                    recipients: ['self'],
                    is_enabled: false,
                    status: 'paused_unauthorized',
                    paused_reason: 'view_inaccessible',
                    last_run_at: null,
                    last_status: null,
                    last_error: null,
                    next_run_at: null,
                    created_at: '2026-01-01T00:00:00Z',
                    updated_at: '2026-01-01T00:00:00Z',
                },
            ],
            quota: { used: 1, max: 5 },
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        // Zero list_schedules calls before modal is opened
        expect(
            transport.setCalls.some((call) => call.payload.operation === 'list_schedules'),
        ).toBe(false)
        expect(wrapper.find('[data-tabula-schedule-modal]').exists()).toBe(false)

        const trigger = wrapper.find('[data-tabula-schedule-btn]')
        expect(trigger.exists()).toBe(true)
        ;(trigger.element as HTMLElement).focus()
        await trigger.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const modal = wrapper.find('[data-tabula-schedule-modal]')
        expect(modal.exists()).toBe(true)
        expect(modal.find('[role="dialog"]').attributes('aria-modal')).toBe('true')
        expect(modal.element.contains(document.activeElement)).toBe(true)

        // Paused unauthorized warning banner is displayed
        const pausedItem = wrapper.find('[data-tabula-schedule-item="sched_paused_1"]')
        expect(pausedItem.exists()).toBe(true)
        expect(pausedItem.find('[data-tabula-schedule-paused-banner]').exists()).toBe(true)

        // Switch to create form
        await wrapper.find('[data-tabula-schedule-tab="form"]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-schedule-form]').exists()).toBe(true)

        await findFieldByLabel(wrapper, '[data-tabula-schedule-form]', 'Schedule name').setValue(
            'Monday Finance Digest',
        )
        await wrapper.find('[data-tabula-schedule-format="xlsx"]').setValue(true)
        await wrapper.find('[data-tabula-schedule-preset]').setValue('weekly')
        await flushPromises()
        expect(wrapper.find('[data-tabula-schedule-dow]').exists()).toBe(true)

        await wrapper.find('[data-tabula-schedule-preset]').setValue('monthly')
        await flushPromises()
        expect(wrapper.find('[data-tabula-schedule-dom]').exists()).toBe(true)

        await wrapper.find('[data-tabula-schedule-preset]').setValue('hourly')
        await flushPromises()
        expect(wrapper.find('[data-tabula-schedule-hour]').exists()).toBe(false)

        // Disallowed recipient domain shows inline alert
        await wrapper.find('[data-tabula-recipient-input]').setValue('outsider@gmail.com')
        await wrapper.find('[data-tabula-recipient-add]').trigger('click')
        expect(wrapper.find('[role="alert"]').text()).toContain('not allowed')

        // Valid domain chip added cleanly
        await wrapper.find('[data-tabula-recipient-input]').setValue('cfo@ACME.com')
        await wrapper.find('[data-tabula-recipient-add]').trigger('click')
        expect(wrapper.find('[data-tabula-recipient-chip="cfo@ACME.com"]').exists()).toBe(true)

        await wrapper.find('[data-tabula-schedule-form]').trigger('submit')
        await flushPromises()

        const createCall = transport.setCalls.find((c) => c.payload.operation === 'create_schedule')
        expect(createCall).toBeDefined()
        if (createCall && createCall.payload.operation === 'create_schedule') {
            expect(createCall.payload.name).toBe('Monday Finance Digest')
            expect(createCall.payload.format).toBe('xlsx')
            expect(createCall.payload.cadence).toEqual({
                preset: 'hourly',
                hour: null,
                minute: 0,
            })
            expect(createCall.payload.recipients).toEqual(['cfo@ACME.com'])
        }

        // Returned to list tab; trigger run now and delete on newly created item
        const newId = 'sched_2'
        expect(wrapper.find(`[data-tabula-schedule-item="${newId}"]`).exists()).toBe(true)

        await wrapper.find(`[data-tabula-schedule-run-now="${newId}"]`).trigger('click')
        await flushPromises()
        expect(
            transport.setCalls.some(
                (c) => c.payload.operation === 'run_schedule_now' && c.payload.schedule_id === newId,
            ),
        ).toBe(true)
        expect(wrapper.find('[data-tabula-schedule-modal] [role="status"]').text()).toContain(
            'Scheduled export queued',
        )

        // Edit existing schedule & switch to Slack select_targets channel
        await wrapper.find(`[data-tabula-schedule-edit="${newId}"]`).trigger('click')
        await flushPromises()
        await wrapper.find('[data-tabula-schedule-channel]').setValue('slack')
        await flushPromises()
        await wrapper.find('[data-tabula-target-option="#finance"]').setValue(true)
        await findFieldByLabel(wrapper, '[data-tabula-schedule-form]', 'Schedule name').setValue(
            'Monday Slack Digest',
        )
        await wrapper.find('[data-tabula-schedule-form]').trigger('submit')
        await flushPromises()

        const updateCall = transport.setCalls.find((c) => c.payload.operation === 'update_schedule')
        expect(updateCall).toBeDefined()
        if (updateCall && updateCall.payload.operation === 'update_schedule') {
            expect(updateCall.payload.channel).toBe('slack')
            expect(updateCall.payload.recipients).toEqual(['#finance'])
        }

        await wrapper.find(`[data-tabula-schedule-toggle="${newId}"]`).trigger('click')
        await flushPromises()
        expect(
            transport.setCalls.some(
                (c) =>
                    c.payload.operation === 'toggle_schedule' &&
                    c.payload.schedule_id === newId &&
                    c.payload.is_enabled === false,
            ),
        ).toBe(true)

        await wrapper.find(`[data-tabula-schedule-delete="${newId}"]`).trigger('click')
        await flushPromises()
        expect(wrapper.find(`[data-tabula-schedule-item="${newId}"]`).exists()).toBe(true)
        const confirmDeleteBtn = wrapper.find(`[data-tabula-schedule-confirm-delete="${newId}"]`)
        expect(confirmDeleteBtn.exists()).toBe(true)
        await confirmDeleteBtn.trigger('click')
        await flushPromises()
        expect(wrapper.find(`[data-tabula-schedule-item="${newId}"]`).exists()).toBe(false)

        // Escape closes modal and restores focus to trigger button
        await wrapper.find('[data-tabula-schedule-modal]').trigger('keydown.escape')
        await flushPromises()
        expect(wrapper.find('[data-tabula-schedule-modal]').exists()).toBe(false)
        expect(document.activeElement).toBe(trigger.element)

        // Export modal secondary CTA transitions into pre-filled Schedule modal
        await wrapper.find('[data-tabula-export-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        await wrapper.find('[data-tabula-export-format="xlsx"]').setValue(true)
        await wrapper.find('[data-tabula-export-to-schedule]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find('[data-tabula-export-modal]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-schedule-modal]').exists()).toBe(true)
        expect(wrapper.find<HTMLInputElement>('[data-tabula-schedule-format="xlsx"]').element.checked).toBe(
            true,
        )

        // Close and open via TableViewsBar quick-subscribe button
        await wrapper.find('[data-tabula-schedule-modal]').trigger('keydown.escape')
        await flushPromises()
        await wrapper.find('[data-tabula-view-schedule="view_overdue"]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        const viewSelect = findFieldByLabel(
            wrapper,
            '[data-tabula-schedule-form]',
            'Filters & view',
        )
        expect((viewSelect.element as HTMLSelectElement).value).toBe('view_overdue')

        // Verify RTL direction inherited on root table container and self-only/non-custom-time mode
        expect(wrapper.find('section[data-tabula-table="invoices"]').attributes('dir')).toBe('rtl')

        wrapper.unmount()
    }, 15_000)

    it('preserves stored custom filter state when editing a custom-filter schedule and resets edit mode on cancel', async () => {
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                name: 'invoices',
                capabilities: { scheduled_reports: true },
                scheduled_reports: {
                    presets: ['daily'],
                    allow_custom_time: true,
                    allow_column_selection: false,
                    allow_team_recipients: false,
                    allow_run_now: false,
                    allowed_recipient_domains: [],
                    max_per_user: 5,
                    max_recipients: 1,
                    min_interval_minutes: 60,
                    formats: [{ key: 'csv', label: 'CSV' }],
                    channels: [{ key: 'mail', label: 'Email', target_mode: 'self_only' }],
                    default_timezone: 'UTC',
                },
            },
            state: { search: '' },
        })

        transport.enqueueSetResponse({
            ok: true,
            schedules: [
                {
                    id: 'sched_custom_1',
                    name: 'Custom Overdue',
                    saved_view_id: null,
                    saved_view_name: null,
                    state: { search: 'overdue_only' },
                    format: 'csv',
                    columns: [],
                    cadence: { preset: 'daily', hour: 9, minute: 0 },
                    timezone: 'UTC',
                    channel: 'mail',
                    recipients: ['self'],
                    is_enabled: true,
                    status: 'active',
                    paused_reason: null,
                    last_run_at: null,
                    last_status: null,
                    last_error: null,
                    next_run_at: null,
                    created_at: '2026-01-01T00:00:00Z',
                    updated_at: '2026-01-01T00:00:00Z',
                },
            ],
            quota: { used: 1, max: 5 },
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-schedule-btn]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-schedule-edit="sched_custom_1"]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-schedule-tab="form"]').text()).toContain('Edit schedule')

        // Cancel clears edit mode back to "New schedule"
        await wrapper.find('[data-tabula-schedule-form] button[type="button"]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-schedule-tab="form"]').text()).toContain('New schedule')

        // Edit again and save: custom filter state must not be overwritten with table's empty search
        await wrapper.find('[data-tabula-schedule-edit="sched_custom_1"]').trigger('click')
        await flushPromises()
        await findFieldByLabel(wrapper, '[data-tabula-schedule-form]', 'Schedule name').setValue(
            'Custom Overdue Renamed',
        )
        await wrapper.find('[data-tabula-schedule-form]').trigger('submit')
        await flushPromises()

        const updateCall = transport.setCalls.find((c) => c.payload.operation === 'update_schedule')
        expect(updateCall).toBeDefined()
        if (updateCall && updateCall.payload.operation === 'update_schedule') {
            expect(updateCall.payload.state).toBeUndefined()
            expect(updateCall.payload.name).toBe('Custom Overdue Renamed')
        }

        wrapper.unmount()
    })

    it('renders self-only notice, hides custom time inputs when disabled, and displays 422 field errors', async () => {
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                name: 'reports',
                capabilities: { scheduled_reports: true },
                scheduled_reports: {
                    presets: ['daily', 'weekly'],
                    allow_custom_time: false,
                    allow_column_selection: false,
                    allow_team_recipients: false,
                    allow_run_now: false,
                    allowed_recipient_domains: [],
                    max_per_user: 5,
                    max_recipients: 5,
                    min_interval_minutes: 60,
                    formats: [{ key: 'csv', label: 'CSV' }],
                    channels: [{ key: 'mail', label: 'Email', target_mode: 'self_only' }],
                    default_timezone: 'UTC',
                },
            },
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-schedule-btn]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-schedule-tab="form"]').trigger('click')
        await flushPromises()

        expect(wrapper.find('[data-tabula-recipients-self-only]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-schedule-hour]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-schedule-minute]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-schedule-col="id"]').exists()).toBe(false)

        const { TableHttpError } = await import('../../resources/js/testing')
        transport.enqueueSetResponse(
            new TableHttpError({
                message: 'Validation failed',
                status: 422,
                errors: { name: ['Name already taken.'] },
            }),
        )

        await findFieldByLabel(wrapper, '[data-tabula-schedule-form]', 'Schedule name').setValue(
            'Duplicate',
        )
        await wrapper.find('[data-tabula-schedule-form]').trigger('submit')
        await flushPromises()

        expect(wrapper.text()).toContain('Name already taken.')
        wrapper.unmount()
    })
})

import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import {
    TableHttpError,
    applyCadencePresetChange,
    buildDefaultCadence,
    collectRemainingFieldErrors,
    formatCadenceSummary,
    normalizeCadenceForSubmit,
    parseRecipientDraftTokens,
    resolveEffectiveTargetMode,
    useServerTable,
    useTableAutomations,
    validateRecipientsLocally,
} from '../../resources/js/headless'
import { createMockTransport, createTablePayload } from '../../resources/js/testing'

vi.mock('virtual:tabula-env', () => ({
    hasTanStackQuery: false,
    createTanStackQueryTransport: undefined,
}))

describe('useTableAutomations headless composable', () => {
    function mountWithAutomations() {
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                name: 'invoices',
                capabilities: {
                    scheduled_reports: true,
                    table_alerts: true,
                },
            },
        })

        let tableApi!: ReturnType<typeof useServerTable>
        let automations!: ReturnType<typeof useTableAutomations>

        const Host = defineComponent({
            setup() {
                tableApi = useServerTable(payload, { transport, syncUrl: false })
                automations = useTableAutomations(tableApi)
                return () => h('div')
            },
        })

        const wrapper = mount(Host)
        return { wrapper, transport, tableApi, automations }
    }

    it('fetches, creates, updates, toggles, runs now, and deletes schedules with idempotency keys', async () => {
        const { wrapper, transport, automations } = mountWithAutomations()

        expect(transport.setCalls).toHaveLength(0)

        const list = await automations.fetchSchedules()
        expect(list).toEqual([])
        expect(automations.scheduleQuota.value).toEqual({ used: 0, max: 5 })
        expect(transport.setCalls[0]?.payload.operation).toBe('list_schedules')
        expect(transport.setCalls[0]?.options?.idempotencyKey).toBeUndefined()

        const created = await automations.createSchedule({
            name: 'Weekly Overdue',
            saved_view_id: null,
            state: { search: 'acme' },
            format: 'csv',
            columns: ['id', 'name'],
            cadence: { preset: 'weekly', hour: 9, minute: 0, day_of_week: 1 },
            timezone: 'UTC',
            channel: 'mail',
            recipients: ['self'],
        })

        expect(created).not.toBeNull()
        expect(automations.schedules.value).toHaveLength(1)
        expect(automations.scheduleQuota.value).toEqual({ used: 1, max: 5 })
        const createCall = transport.setCalls.find((c) => c.payload.operation === 'create_schedule')
        expect(createCall?.options?.idempotencyKey).toBeTruthy()

        const updated = await automations.updateSchedule(created!.id, {
            name: 'Weekly Overdue Updated',
            detached_from_view: true,
        })
        expect(updated?.name).toBe('Weekly Overdue Updated')
        expect(automations.schedules.value[0]?.name).toBe('Weekly Overdue Updated')

        const paused = await automations.toggleSchedule(created!.id, false)
        expect(paused?.is_enabled).toBe(false)
        expect(paused?.status).toBe('paused_user')

        const runNow = await automations.runScheduleNow(created!.id)
        expect(runNow).toMatchObject({ ok: true, queued: true })

        const deleted = await automations.deleteSchedule(created!.id)
        expect(deleted).toBe(true)
        expect(automations.schedules.value).toHaveLength(0)
        expect(automations.scheduleQuota.value).toEqual({ used: 0, max: 5 })

        wrapper.unmount()
    })

    it('fetches, creates, updates, toggles, tests, and deletes alerts cleanly', async () => {
        const { wrapper, transport, automations } = mountWithAutomations()

        const alerts = await automations.fetchAlerts()
        expect(alerts).toEqual([])
        expect(automations.alertQuota.value).toEqual({ used: 0, max: 10 })

        transport.enqueueSetResponse({
            ok: true,
            metric: 'row_count',
            current_value: 14,
            formatted_value: '14',
            would_trigger: true,
            requires_baseline: false,
        })
        const testRes = await automations.testAlert({
            saved_view_id: null,
            state: {},
            condition: {
                metric: 'row_count',
                operator: 'gt',
                threshold: 10,
                only_on_state_change: true,
                cooldown_minutes: 60,
            },
        })
        expect(testRes?.would_trigger).toBe(true)
        expect(automations.lastTestResult.value?.current_value).toBe(14)
        const testCall = transport.setCalls.find((c) => c.payload.operation === 'test_alert')
        expect(testCall?.options?.idempotencyKey).toBeUndefined()

        const created = await automations.createAlert({
            name: 'High Failure Count',
            saved_view_id: null,
            state: {},
            condition: {
                metric: 'row_count',
                operator: 'gt',
                threshold: 10,
                only_on_state_change: true,
                notify_on_recovery: true,
                cooldown_minutes: 60,
            },
            cadence: { preset: 'hourly', hour: null, minute: 15 },
            timezone: 'UTC',
            channel: 'mail',
            recipients: ['self'],
        })
        expect(created).not.toBeNull()
        expect(automations.alerts.value).toHaveLength(1)

        const updated = await automations.updateAlert(created!.id, {
            name: 'High Failure Count v2',
        })
        expect(updated?.name).toBe('High Failure Count v2')

        const paused = await automations.toggleAlert(created!.id, false)
        expect(paused?.is_enabled).toBe(false)

        const deleted = await automations.deleteAlert(created!.id)
        expect(deleted).toBe(true)
        expect(automations.alerts.value).toHaveLength(0)

        wrapper.unmount()
    })

    it('maps 422 TableHttpError validation payloads into fieldErrors and accepts standalone { endpoints, mutateSet }', async () => {
        const mutateSet = vi.fn().mockRejectedValueOnce(
            new TableHttpError({
                message: 'The given data was invalid.',
                status: 422,
                errors: {
                    name: ['The name field is required.'],
                    'cadence.day_of_month': ['Day of month must be between 1 and 28.'],
                },
            }),
        )

        const automations = useTableAutomations({
            endpoints: {
                page: null,
                get: '/tabula/test/data',
                set: '/tabula/test/set',
                action: null,
                action_modal: null,
                action_status: null,
                export: null,
                import_template: null,
                import_preview: null,
                import: null,
                filter_options: null,
                row_details: null,
                scoped: null,
            },
            mutateSet,
        })

        const created = await automations.createSchedule({
            name: '',
            state: {},
            format: 'csv',
            cadence: { preset: 'monthly', hour: 9, minute: 0, day_of_month: 28 },
            timezone: 'UTC',
            channel: 'mail',
        })

        expect(created).toBeNull()
        expect(automations.error.value).toBe('The given data was invalid.')
        expect(automations.fieldErrors.value).toEqual({
            name: ['The name field is required.'],
            'cadence.day_of_month': ['Day of month must be between 1 and 28.'],
        })

        mutateSet.mockRejectedValueOnce(
            new TableHttpError({
                message: 'Too many requests',
                status: 429,
            }),
        )
        const testRes = await automations.testAlert({
            state: {},
            condition: { metric: 'row_count', operator: 'gt', threshold: 5 },
        })
        expect(testRes).toBeNull()
        expect(automations.error.value).toBe('Too many requests')
        expect(automations.fieldErrors.value).toEqual({})
    })

    it('handles missing set endpoint and provides cadence/recipient helpers', async () => {
        const automations = useTableAutomations({
            endpoints: {
                page: null,
                get: '/tabula/test/data',
                set: null,
                action: null,
                action_modal: null,
                action_status: null,
                export: null,
                import_template: null,
                import_preview: null,
                import: null,
                filter_options: null,
                row_details: null,
                scoped: null,
            },
            mutateSet: vi.fn(),
        })

        const res = await automations.fetchSchedules()
        expect(res).toBeNull()
        expect(automations.error.value).toContain('set endpoint')

        expect(buildDefaultCadence(['hourly', 'daily']).preset).toBe('daily')
        expect(
            normalizeCadenceForSubmit(
                { preset: 'monthly', hour: 8, minute: 30, day_of_month: 31 },
                false,
            ),
        ).toEqual({
            preset: 'monthly',
            hour: 0,
            minute: 0,
            day_of_month: 28,
        })
        expect(
            normalizeCadenceForSubmit({ preset: 'hourly', hour: 9, minute: 15 }, true),
        ).toEqual({
            preset: 'hourly',
            hour: null,
            minute: 15,
        })
        expect(
            formatCadenceSummary({ preset: 'weekly', hour: 9, minute: 5, day_of_week: 1 }, 'UTC'),
        ).toBe('Mondays at 09:05 (UTC)')

        expect(
            validateRecipientsLocally(
                { key: 'mail', label: 'Email', target_mode: 'emails' },
                ['ops@ACME.com'],
                ['acme.com'],
                5,
            ),
        ).toEqual({ recipients: ['ops@ACME.com'], error: null })

        expect(
            validateRecipientsLocally(
                { key: 'mail', label: 'Email', target_mode: 'emails' },
                ['external@gmail.com'],
                ['acme.com'],
                5,
            ).error,
        ).toContain('not allowed')

        expect(
            validateRecipientsLocally(
                { key: 'notification', label: 'In-app', target_mode: 'users_or_emails' },
                ['user:42', 'ops@acme.com'],
                ['acme.com'],
                2,
            ),
        ).toEqual({ recipients: ['user:42', 'ops@acme.com'], error: null })

        expect(
            resolveEffectiveTargetMode(
                { key: 'notification', label: 'In-app', target_mode: 'users_or_emails' },
                false,
            ),
        ).toBe('self_only')
        expect(
            resolveEffectiveTargetMode(
                { key: 'notification', label: 'In-app', target_mode: 'users_or_emails' },
                true,
            ),
        ).toBe('users_or_emails')
        expect(parseRecipientDraftTokens('a@acme.com, , b@acme.com')).toEqual([
            'a@acme.com',
            'b@acme.com',
        ])
        expect(
            applyCadencePresetChange({ preset: 'daily', hour: 8, minute: 30 }, 'weekly'),
        ).toEqual({
            preset: 'weekly',
            hour: 8,
            minute: 30,
            day_of_week: 1,
            day_of_month: null,
        })
        expect(
            collectRemainingFieldErrors(
                { name: ['Required'], 'cadence.day_of_month': ['Max 28'] },
                ['name'],
            ),
        ).toEqual(['Max 28'])
    })
})

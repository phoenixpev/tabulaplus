import { type DOMWrapper, flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { computed, defineComponent, effectScope, h, shallowRef } from 'vue'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import TableAlertsModal from '../../resources/js/components/TableAlertsModal.vue'
import TableDuplicateClustersPanel from '../../resources/js/components/TableDuplicateClustersPanel.vue'
import TableHygieneDrawer from '../../resources/js/components/TableHygieneDrawer.vue'
import TableScheduleModal from '../../resources/js/components/TableScheduleModal.vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import {
    buildHygieneDuplicateDismissUrl,
    useTableHygiene,
} from '../../resources/js/composables/useTableHygiene'
import {
    createMockTransport,
    createTablePayload,
    TableHttpError,
} from '../../resources/js/testing'
import type { TableHttpClient, TableHttpRequest, TableHttpResponse } from '../../resources/js/types/transport'
import type {
    DuplicateClusterItem,
    HygieneIssueItem,
    TableHygieneListResponse,
    TableHygieneSummaryPayload,
} from '../../resources/js/types/hygiene'
import type { TableSchema } from '../../resources/js/types/schema'
import type { TableEndpoints, TableInitialPayload } from '../../resources/js/types/wire'
import type { MockTableTransport } from '../../resources/js/testing'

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

function mountAlertsModalHarness(payload: TableInitialPayload, transport: MockTableTransport) {
    const Harness = defineComponent({
        setup() {
            const table = useServerTable(payload, { transport, syncUrl: false })
            return () => h(TableAlertsModal, { table, open: true })
        },
    })
    return mount(Harness)
}

function mountScheduleModalHarness(payload: TableInitialPayload, transport: MockTableTransport) {
    const Harness = defineComponent({
        setup() {
            const table = useServerTable(payload, { transport, syncUrl: false })
            return () => h(TableScheduleModal, { table, open: true })
        },
    })
    return mount(Harness)
}

function makeSummary(
    overrides: Partial<TableHygieneSummaryPayload> = {},
): TableHygieneSummaryPayload {
    return {
        issues_count: 3,
        errors_count: 1,
        warnings_count: 1,
        info_count: 1,
        duplicate_clusters_count: 1,
        duplicate_rows_count: 2,
        scanned_rows: 120,
        truncated: false,
        last_scanned_at: '2026-12-23T18:00:00Z',
        stale: false,
        ...overrides,
    }
}

function makeIssues(): HygieneIssueItem[] {
    return [
        {
            row_key: 'tb1_row_1',
            row_version: 'v1',
            display_label: 'Acme Corp',
            rule_key: 'missing_email',
            rule_label: 'Missing email',
            severity: 'error',
            column: 'email',
            message: 'Contact email is required.',
            fix_action: null,
            fix_inline_column: 'email',
        },
        {
            row_key: 'tb1_row_2',
            row_version: 'v1',
            display_label: 'Beta LLC',
            rule_key: 'stale_status',
            rule_label: 'Stale status',
            severity: 'warning',
            column: 'status',
            message: 'Pending for over 7 days.',
            fix_action: 'mark_reviewed',
            fix_inline_column: null,
        },
        {
            row_key: 'tb1_row_3',
            row_version: 'v1',
            display_label: 'Gamma Inc',
            rule_key: 'note_hint',
            rule_label: 'Optional note',
            severity: 'info',
            column: 'notes',
            message: 'Consider adding onboarding notes.',
            fix_action: null,
            fix_inline_column: null,
        },
    ]
}

function makeCluster(overrides: Partial<DuplicateClusterItem> = {}): DuplicateClusterItem {
    return {
        cluster_key: 'a'.repeat(64),
        score: 0.94,
        matched_rules: [{ key: 'email_exact', label: 'Normalized email', score: 1 }],
        dismissed: false,
        dismissed_at: null,
        can_merge: true,
        merge_action_key: 'merge_records',
        members: [
            {
                _key: 'tb1_dup_a',
                _version: 'v1',
                display_label: 'Acme Corporation',
                preview: { email: 'ops@acme.test', city: 'Austin' },
            },
            {
                _key: 'tb1_dup_b',
                _version: 'v2',
                display_label: 'Acme Corp.',
                preview: { email: 'ops+billing@acme.test', city: 'Austin' },
            },
        ],
        ...overrides,
    }
}

function makeListResponse(
    overrides: Partial<TableHygieneListResponse> = {},
): TableHygieneListResponse {
    const issues = makeIssues()
    return {
        ok: true,
        summary: makeSummary(),
        rules: [
            {
                key: 'missing_email',
                label: 'Missing email',
                type: 'missing_required',
                severity: 'error',
                column: 'email',
                issue_count: 1,
            },
            {
                key: 'stale_status',
                label: 'Stale status',
                type: 'stale_status',
                severity: 'warning',
                column: 'status',
                issue_count: 1,
            },
            {
                key: 'note_hint',
                label: 'Optional note',
                type: 'custom',
                severity: 'info',
                column: 'notes',
                issue_count: 1,
            },
        ],
        issues: {
            data: issues,
            current_page: 1,
            per_page: 20,
            total: issues.length,
            has_more: false,
        },
        clusters: [makeCluster()],
        ...overrides,
    }
}

function makeHygieneSchema(overrides: Partial<TableSchema> = {}): TableSchema {
    const base = createTablePayload({
        schema: {
            name: 'customers',
            capabilities: {
                data_hygiene: true,
                duplicate_detection: true,
            },
        },
    })
    return {
        ...base.schema,
        hygiene: {
            enabled: true,
            duplicate_detection: true,
            show_row_badges: true,
            can_scan: true,
            can_dismiss_duplicates: true,
            merge_action_key: 'merge_records',
            max_cluster_size: 6,
            rules: [
                {
                    key: 'missing_email',
                    label: 'Missing email',
                    type: 'missing_required',
                    severity: 'error',
                    column: 'email',
                },
            ],
        },
        ...overrides,
    }
}

function makeHygieneEndpoints(overrides: Partial<TableEndpoints> = {}): TableEndpoints {
    return {
        page: '/tables/customers',
        get: '/tables/customers/data',
        set: '/tables/customers/set',
        action: '/tables/customers/action',
        action_modal: '/tables/customers/action-modal',
        action_status: '/tables/customers/action-status',
        export: '/tables/customers/export',
        import_template: null,
        import_preview: null,
        import: null,
        filter_options: null,
        row_details: null,
        scoped: null,
        hygiene: '/tables/customers/hygiene',
        hygiene_scan: '/tables/customers/hygiene/scan',
        hygiene_duplicate_dismiss: '/tables/customers/hygiene/duplicates/{clusterKey}/dismiss',
        ...overrides,
    }
}

function createFakeHttpClient(
    handler: (req: TableHttpRequest) => Promise<TableHttpResponse<unknown>> | TableHttpResponse<unknown>,
) {
    const calls: TableHttpRequest[] = []
    const client: TableHttpClient = {
        async request<TResponse>(input: TableHttpRequest): Promise<TableHttpResponse<TResponse>> {
            calls.push(input)
            return (await handler(input)) as TableHttpResponse<TResponse>
        },
    }
    return { client, calls }
}

function okResponse<T>(data: T, status = 200): TableHttpResponse<T> {
    return { status, headers: {}, data }
}

describe('Enterprise delivery channels UI (TableAlertsModal & TableScheduleModal)', () => {
    beforeEach(() => {
        window.history.replaceState(null, '', '/')
    })

    it('renders crisp badges, target labels, hints, and empty-targets notice in TableAlertsModal', async () => {
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                name: 'orders',
                capabilities: { table_alerts: true },
                alerts: {
                    metrics: [{ key: 'row_count', label: 'Row count', aggregate: 'count', column: null }],
                    operators: ['gt', 'lt'],
                    presets: ['hourly', 'daily'],
                    allow_delta_conditions: false,
                    allow_recovery_notification: false,
                    allow_team_recipients: false,
                    allowed_recipient_domains: [],
                    default_cooldown_minutes: 60,
                    min_cooldown_minutes: 15,
                    max_per_user: 10,
                    max_recipients: 3,
                    min_interval_minutes: 60,
                    channels: [
                        { key: 'mail', label: 'Email', target_mode: 'self_only' },
                        {
                            key: 'slack',
                            label: 'Slack',
                            target_mode: 'select_targets',
                            targets: [
                                { key: 'ops-alerts', label: '#ops-alerts' },
                                { key: 'rev-desk', label: '#rev-desk' },
                            ],
                        },
                        {
                            key: 'teams',
                            label: 'Microsoft Teams',
                            target_mode: 'select_targets',
                            targets: [],
                        },
                        {
                            key: 'webhook',
                            label: 'Webhook',
                            target_mode: 'select_targets',
                            targets: [{ key: 'erp-hook', label: 'ERP Signed Hook' }],
                        },
                        {
                            key: 'storage_drop',
                            label: 'Storage Drop',
                            target_mode: 'select_targets',
                            targets: [{ key: 's3-audit', label: 'Audit S3 Bucket' }],
                        },
                    ],
                    default_timezone: 'UTC',
                },
            },
        })

        transport.enqueueSetResponse({
            ok: true,
            alerts: [
                {
                    id: 'alert_slack_1',
                    name: 'Refund Spike',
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
                    cadence: { preset: 'hourly', hour: null, minute: 0 },
                    timezone: 'UTC',
                    channel: 'slack',
                    recipients: ['ops-alerts'],
                    is_enabled: true,
                    status: 'active',
                    paused_reason: null,
                    is_in_alert_state: false,
                    last_value: 2,
                    last_evaluated_at: null,
                    last_triggered_at: null,
                    next_run_at: null,
                    recent_runs: [],
                    created_at: '2026-12-23T00:00:00Z',
                    updated_at: '2026-12-23T00:00:00Z',
                },
                {
                    id: 'alert_drop_1',
                    name: 'Nightly Drop',
                    saved_view_id: null,
                    saved_view_name: null,
                    state: {},
                    condition: {
                        metric: 'row_count',
                        operator: 'gt',
                        threshold: 1,
                        only_on_state_change: true,
                        cooldown_minutes: 60,
                    },
                    cadence: { preset: 'daily', hour: 9, minute: 0 },
                    timezone: 'UTC',
                    channel: 'storage_drop',
                    recipients: ['s3-audit'],
                    is_enabled: true,
                    status: 'active',
                    paused_reason: null,
                    is_in_alert_state: false,
                    last_value: null,
                    last_evaluated_at: null,
                    last_triggered_at: null,
                    next_run_at: null,
                    recent_runs: [],
                    created_at: '2026-12-23T00:00:00Z',
                    updated_at: '2026-12-23T00:00:00Z',
                },
            ],
            quota: { used: 2, max: 10 },
        })

        const wrapper = mountAlertsModalHarness(payload, transport)
        await flushPromises()

        // List view shows crisp labels and resolved target labels
        const slackCard = wrapper.find('[data-tabula-alert-item="alert_slack_1"]')
        expect(slackCard.find('[data-tabula-alert-channel-badge="slack"]').text()).toBe('Slack')
        expect(slackCard.find('[data-tabula-alert-target-badge="#ops-alerts"]').exists()).toBe(true)

        const dropCard = wrapper.find('[data-tabula-alert-item="alert_drop_1"]')
        expect(dropCard.find('[data-tabula-alert-channel-badge="storage_drop"]').text()).toBe('Storage Drop')
        expect(dropCard.find('[data-tabula-alert-target-badge="Audit S3 Bucket"]').exists()).toBe(true)

        // Form: select_targets stays interactive even with allow_team_recipients: false
        await wrapper.find('[data-tabula-alerts-tab="form"]').trigger('click')
        await flushPromises()

        await findFieldByLabel(wrapper, '[data-tabula-alert-form]', 'Alert name').setValue(
            'Teams Spike',
        )
        await wrapper.find('[data-tabula-alert-channel]').setValue('teams')
        await flushPromises()

        expect(wrapper.find('[data-tabula-channel-hint="teams"]').text()).toContain('Teams')
        expect(wrapper.find('[data-tabula-empty-targets]').text()).toBe(
            'No delivery targets are configured for this channel.',
        )

        // Submit blocked when no targets exist
        await wrapper.find('[data-tabula-alert-form]').trigger('submit')
        await flushPromises()
        expect(wrapper.find('[data-tabula-alert-form] [role="alert"]').text()).toContain(
            'No delivery targets are configured for this channel.',
        )
        expect(transport.setCalls.some((c) => c.payload.operation === 'create_alert')).toBe(false)

        // Switch to webhook: clears error and shows target checkbox
        await wrapper.find('[data-tabula-alert-channel]').setValue('webhook')
        await flushPromises()
        expect(wrapper.find('[data-tabula-empty-targets]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-channel-hint="webhook"]').text()).toContain('HMAC-signed')

        // Submit blocked when zero targets checked
        await wrapper.find('[data-tabula-alert-form]').trigger('submit')
        await flushPromises()
        const webhookGroup = wrapper.find('[data-tabula-select-targets] [role="group"]')
        const webhookErrId = webhookGroup.attributes('aria-describedby')
        expect(webhookErrId).toBeTruthy()
        expect(wrapper.find(`[id="${webhookErrId}"]`).text()).toContain(
            'Please select at least one delivery target.',
        )
        expect(transport.setCalls.some((c) => c.payload.operation === 'create_alert')).toBe(false)

        // Checking target allows submission
        await wrapper.find('[data-tabula-target-option="erp-hook"]').setValue(true)
        await wrapper.find('[data-tabula-alert-form]').trigger('submit')
        await flushPromises()

        const createCall = transport.setCalls.find((c) => c.payload.operation === 'create_alert')
        expect(createCall).toBeDefined()
        if (createCall && createCall.payload.operation === 'create_alert') {
            expect(createCall.payload.channel).toBe('webhook')
            expect(createCall.payload.recipients).toEqual(['erp-hook'])
        }

        wrapper.unmount()
    })

    it('displays empty-targets notice and enterprise channel badges in TableScheduleModal', async () => {
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                name: 'exports',
                capabilities: { scheduled_reports: true },
                scheduled_reports: {
                    presets: ['daily'],
                    allow_custom_time: true,
                    allow_column_selection: false,
                    allow_team_recipients: false,
                    allow_run_now: false,
                    allowed_recipient_domains: [],
                    max_per_user: 5,
                    max_recipients: 3,
                    min_interval_minutes: 60,
                    formats: [{ key: 'csv', label: 'CSV' }],
                    channels: [
                        { key: 'mail', label: 'Email', target_mode: 'self_only' },
                        {
                            key: 'slack',
                            label: 'Slack',
                            target_mode: 'select_targets',
                            targets: [],
                        },
                        {
                            key: 'storage_drop',
                            label: 'Storage Drop',
                            target_mode: 'select_targets',
                            targets: [{ key: 's3-finance', label: 'Finance S3 Bucket' }],
                        },
                        {
                            key: 'teams',
                            label: 'Microsoft Teams',
                            target_mode: 'select_targets',
                            targets: [{ key: 'exec-team', label: 'Exec Channel' }],
                        },
                    ],
                    default_timezone: 'UTC',
                },
            },
        })

        transport.enqueueSetResponse({
            ok: true,
            schedules: [
                {
                    id: 'sched_teams_1',
                    name: 'Daily Exec Card',
                    saved_view_id: null,
                    saved_view_name: null,
                    state: {},
                    format: 'csv',
                    columns: [],
                    cadence: { preset: 'daily', hour: 9, minute: 0 },
                    timezone: 'UTC',
                    channel: 'teams',
                    recipients: ['exec-team'],
                    is_enabled: true,
                    status: 'active',
                    paused_reason: null,
                    last_run_at: null,
                    last_status: null,
                    last_error: null,
                    next_run_at: null,
                    created_at: '2026-12-23T00:00:00Z',
                    updated_at: '2026-12-23T00:00:00Z',
                },
            ],
            quota: { used: 1, max: 5 },
        })

        const wrapper = mountScheduleModalHarness(payload, transport)
        await flushPromises()

        const teamsCard = wrapper.find('[data-tabula-schedule-item="sched_teams_1"]')
        expect(teamsCard.find('[data-tabula-schedule-channel-badge="teams"]').text()).toBe(
            'Microsoft Teams',
        )
        expect(teamsCard.find('[data-tabula-schedule-target-badge="Exec Channel"]').exists()).toBe(true)

        await wrapper.find('[data-tabula-schedule-tab="form"]').trigger('click')
        await flushPromises()

        // Default mail self_only still works
        expect(wrapper.find('[data-tabula-recipients-self-only]').exists()).toBe(true)

        // Slack with empty targets shows empty-targets notice and blocks submit
        await findFieldByLabel(wrapper, '[data-tabula-schedule-form]', 'Schedule name').setValue(
            'Empty Slack Schedule',
        )
        await wrapper.find('[data-tabula-schedule-channel]').setValue('slack')
        await flushPromises()
        expect(wrapper.find('[data-tabula-empty-targets]').exists()).toBe(true)
        await wrapper.find('[data-tabula-schedule-form]').trigger('submit')
        await flushPromises()
        expect(wrapper.find('[data-tabula-schedule-form] [role="alert"]').text()).toContain(
            'No delivery targets are configured for this channel.',
        )
        expect(transport.setCalls.some((c) => c.payload.operation === 'create_schedule')).toBe(false)

        // Switch to storage_drop and submit valid target
        await wrapper.find('[data-tabula-schedule-channel]').setValue('storage_drop')
        await flushPromises()
        expect(wrapper.find('[data-tabula-channel-hint="storage_drop"]').text()).toContain(
            'allowlisted storage destinations',
        )
        await wrapper.find('[data-tabula-target-option="s3-finance"]').setValue(true)
        await wrapper.find('[data-tabula-schedule-form]').trigger('submit')
        await flushPromises()

        const createCall = transport.setCalls.find((c) => c.payload.operation === 'create_schedule')
        expect(createCall).toBeDefined()
        if (createCall && createCall.payload.operation === 'create_schedule') {
            expect(createCall.payload.channel).toBe('storage_drop')
            expect(createCall.payload.recipients).toEqual(['s3-finance'])
        }

        wrapper.unmount()
    })
})

describe('buildHygieneDuplicateDismissUrl', () => {
    it('supports templates, encoded placeholders, base URLs, query strings, and special characters', () => {
        expect(
            buildHygieneDuplicateDismissUrl(
                '/tables/orders/hygiene/duplicates/{clusterKey}/dismiss',
                'abc123',
            ),
        ).toBe('/tables/orders/hygiene/duplicates/abc123/dismiss')

        expect(
            buildHygieneDuplicateDismissUrl(
                '/tables/orders/hygiene/duplicates/%7BclusterKey%7D/dismiss?tenant=t1',
                'a/b',
            ),
        ).toBe('/tables/orders/hygiene/duplicates/a%2Fb/dismiss?tenant=t1')

        expect(
            buildHygieneDuplicateDismissUrl('/tables/orders/hygiene/duplicates?v=2', 'k9'),
        ).toBe('/tables/orders/hygiene/duplicates/k9/dismiss?v=2')

        expect(buildHygieneDuplicateDismissUrl('/tables/orders/hygiene', 'k9')).toBe(
            '/tables/orders/hygiene/duplicates/k9/dismiss',
        )

        expect(
            buildHygieneDuplicateDismissUrl('/tables/orders/hygiene/duplicates/dismiss', 'k9'),
        ).toBe('/tables/orders/hygiene/duplicates/k9/dismiss')

        expect(
            buildHygieneDuplicateDismissUrl(
                '/tables/orders/hygiene/duplicates/{clusterKey}/dismiss',
                '$&',
            ),
        ).toBe('/tables/orders/hygiene/duplicates/%24%26/dismiss')
    })
})

describe('useTableHygiene composable', () => {
    afterEach(() => {
        vi.useRealTimers()
    })

    it('fetches hygiene data with query params and supports post-merge refresh()', async () => {
        const { client, calls } = createFakeHttpClient(() => okResponse(makeListResponse()))
        const scope = effectScope()
        const hygiene = scope.run(() =>
            useTableHygiene({
                schema: computed(() => makeHygieneSchema()),
                endpoints: computed(() => makeHygieneEndpoints()),
                httpClient: client,
            }),
        )!

        await hygiene.fetchHygiene({
            tab: 'issues',
            severity: 'error',
            rule: 'missing_email',
            page: 2,
            per_page: 10,
        })

        expect(calls[0]?.method).toBe('GET')
        expect(calls[0]?.url).toContain('tab=issues')
        expect(calls[0]?.url).toContain('severity=error')
        expect(calls[0]?.url).toContain('rule=missing_email')
        expect(calls[0]?.url).toContain('page=2')
        expect(calls[0]?.url).toContain('per_page=10')
        expect(hygiene.issues.value).toHaveLength(3)
        expect(hygiene.clusters.value).toHaveLength(1)
        expect(hygiene.summary.value?.issues_count).toBe(3)

        await hygiene.refresh()
        expect(calls).toHaveLength(2)
        expect(calls[1]?.url).toContain('severity=error')
        expect(calls[1]?.url).toContain('page=2')

        scope.stop()
    })

    it('triggers queued scan with Idempotency-Key, polls with exponential backoff, and cleans up on dispose', async () => {
        vi.useFakeTimers()
        let pollCount = 0
        const { client, calls } = createFakeHttpClient((req) => {
            if (req.method === 'POST' && req.url === '/tables/customers/hygiene/scan') {
                return okResponse(
                    {
                        ok: true,
                        mode: 'queued',
                        scan_id: 'scan_01',
                        status_url: '/tables/customers/hygiene/scan/scan_01',
                    },
                    202,
                )
            }
            if (req.url === '/tables/customers/hygiene/scan/scan_01') {
                pollCount++
                if (pollCount === 1) {
                    return okResponse({
                        scan_id: 'scan_01',
                        status: 'running',
                        processed_rows: 40,
                        total_rows: 100,
                        summary: null,
                        error: null,
                    })
                }
                return okResponse({
                    scan_id: 'scan_01',
                    status: 'completed',
                    processed_rows: 100,
                    total_rows: 100,
                    summary: makeSummary({ issues_count: 5 }),
                    error: null,
                })
            }
            return okResponse(makeListResponse({ summary: makeSummary({ issues_count: 5 }) }))
        })

        const scope = effectScope()
        const hygiene = scope.run(() =>
            useTableHygiene({
                schema: computed(() => makeHygieneSchema()),
                endpoints: computed(() => makeHygieneEndpoints()),
                httpClient: client,
                initialPollDelayMs: 500,
                maxPollDelayMs: 4000,
                backoffFactor: 2,
            }),
        )!

        await hygiene.triggerScan('all')
        expect(calls[0]?.idempotencyKey).toBeTruthy()
        expect(calls[0]?.body).toEqual({ scope: 'all' })
        expect(hygiene.isScanning.value).toBe(true)

        // First poll fires at 500ms
        await vi.advanceTimersByTimeAsync(499)
        expect(pollCount).toBe(0)
        await vi.advanceTimersByTimeAsync(1)
        await flushPromises()
        expect(pollCount).toBe(1)
        expect(hygiene.scanProgress.value?.processedRows).toBe(40)
        expect(hygiene.scanProgress.value?.totalRows).toBe(100)

        // Second poll uses exponential backoff (1000ms)
        await vi.advanceTimersByTimeAsync(999)
        expect(pollCount).toBe(1)
        await vi.advanceTimersByTimeAsync(1)
        await flushPromises()
        expect(pollCount).toBe(2)
        expect(hygiene.isScanning.value).toBe(false)
        expect(hygiene.summary.value?.issues_count).toBe(5)
        expect(calls.some((c) => c.method === 'GET' && c.url.startsWith('/tables/customers/hygiene?')) || calls.some((c) => c.method === 'GET' && c.url === '/tables/customers/hygiene')).toBe(true)

        // Now start a second queued scan and verify scope.stop() cancels timers and aborts signals
        let capturedSignal: AbortSignal | undefined
        const abortClient: TableHttpClient = {
            async request<T>(input: TableHttpRequest): Promise<TableHttpResponse<T>> {
                if (input.method === 'POST') {
                    return okResponse({
                        ok: true,
                        mode: 'queued',
                        scan_id: 'scan_02',
                        status_url: '/tables/customers/hygiene/scan/scan_02',
                    }, 202) as TableHttpResponse<T>
                }
                capturedSignal = input.signal
                return await new Promise<TableHttpResponse<T>>(() => {
                    // hang until aborted
                })
            },
        }
        const scope2 = effectScope()
        const hygiene2 = scope2.run(() =>
            useTableHygiene({
                schema: computed(() => makeHygieneSchema()),
                endpoints: computed(() => makeHygieneEndpoints()),
                httpClient: abortClient,
                initialPollDelayMs: 500,
            }),
        )!

        await hygiene2.triggerScan('all')
        await vi.advanceTimersByTimeAsync(500)
        expect(capturedSignal?.aborted).toBe(false)
        scope2.stop()
        expect(capturedSignal?.aborted).toBe(true)

        scope.stop()
    })

    it('rejects cross-origin scan status_url and surfaces sync scan errors', async () => {
        const { client } = createFakeHttpClient((req) => {
            if (req.method === 'POST') {
                return okResponse(
                    {
                        ok: true,
                        mode: 'queued',
                        scan_id: 'scan_bad',
                        status_url: 'https://evil.example/leak-token',
                    },
                    202,
                )
            }
            throw new Error('Should never poll cross-origin URL')
        })

        const scope = effectScope()
        const hygiene = scope.run(() =>
            useTableHygiene({
                schema: computed(() => makeHygieneSchema()),
                endpoints: computed(() => makeHygieneEndpoints()),
                httpClient: client,
            }),
        )!

        await hygiene.triggerScan('all')
        expect(hygiene.isScanning.value).toBe(false)
        expect(hygiene.error.value).toBeTruthy()
        scope.stop()

        const errClient = createFakeHttpClient(() => {
            throw new TableHttpError({ message: 'Rate limit exceeded', status: 429 })
        })
        const scopeErr = effectScope()
        const hygieneErr = scopeErr.run(() =>
            useTableHygiene({
                schema: computed(() => makeHygieneSchema()),
                endpoints: computed(() => makeHygieneEndpoints()),
                httpClient: errClient.client,
            }),
        )!
        await hygieneErr.fetchHygiene()
        expect(hygieneErr.error.value).toBe('Rate limit exceeded')
        scopeErr.stop()
    })

    it('dismisses and restores duplicate clusters using buildHygieneDuplicateDismissUrl', async () => {
        const clusterKey = 'b'.repeat(64)
        const { client, calls } = createFakeHttpClient((req) => {
            if (req.method === 'GET') {
                return okResponse(makeListResponse({ clusters: [makeCluster({ cluster_key: clusterKey })] }))
            }
            if (req.method === 'POST') {
                return okResponse({
                    ok: true,
                    cluster_key: clusterKey,
                    dismissed: true,
                    dismissed_at: '2026-12-23T19:00:00Z',
                })
            }
            return okResponse({
                ok: true,
                cluster_key: clusterKey,
                dismissed: false,
            })
        })

        const scope = effectScope()
        const hygiene = scope.run(() =>
            useTableHygiene({
                schema: computed(() => makeHygieneSchema()),
                endpoints: computed(() => makeHygieneEndpoints()),
                httpClient: client,
            }),
        )!

        await hygiene.fetchHygiene({ tab: 'duplicates' })
        expect(hygiene.summary.value?.duplicate_clusters_count).toBe(1)

        const dismissed = await hygiene.dismissCluster(clusterKey, 'Distinct subsidiaries')
        expect(dismissed).toBe(true)
        expect(calls[1]?.url).toBe(`/tables/customers/hygiene/duplicates/${clusterKey}/dismiss`)
        expect(calls[1]?.method).toBe('POST')
        expect(calls[1]?.idempotencyKey).toBeTruthy()
        expect(calls[1]?.body).toEqual({ reason: 'Distinct subsidiaries' })
        expect(hygiene.clusters.value[0]?.dismissed).toBe(true)
        expect(hygiene.summary.value?.duplicate_clusters_count).toBe(0)

        const restored = await hygiene.restoreCluster(clusterKey)
        expect(restored).toBe(true)
        expect(calls[2]?.url).toBe(`/tables/customers/hygiene/duplicates/${clusterKey}/dismiss`)
        expect(calls[2]?.method).toBe('DELETE')
        expect(calls[2]?.idempotencyKey).toBeTruthy()
        expect(hygiene.clusters.value[0]?.dismissed).toBe(false)
        expect(hygiene.summary.value?.duplicate_clusters_count).toBe(1)

        scope.stop()
    })
})

describe('TableHygieneDrawer & TableDuplicateClustersPanel', () => {
    it('supports WAI-ARIA tabs with keyboard navigation, progressbar, truncation banner, severity badges, and fix emits', async () => {
        const schema = makeHygieneSchema({ dir: 'ltr' })
        const list = makeListResponse({ summary: makeSummary({ truncated: true, scanned_rows: 2000 }) })
        const { client, calls } = createFakeHttpClient(() => okResponse(list))

        const scope = effectScope()
        const hygiene = scope.run(() =>
            useTableHygiene({
                schema: computed(() => schema),
                endpoints: computed(() => makeHygieneEndpoints()),
                httpClient: client,
            }),
        )!

        await hygiene.openDrawer('issues')

        const wrapper = mount(TableHygieneDrawer, {
            props: { hygiene, schema },
            attachTo: document.body,
        })
        await flushPromises()

        // Dialog semantics & truncation notice
        expect(wrapper.find('[role="dialog"]').attributes('aria-modal')).toBe('true')
        expect(wrapper.find('[data-tabula-hygiene-truncated]').text()).toContain('2000')

        // Severity badges include icon + text
        expect(wrapper.find('[data-tabula-hygiene-severity-badge="error"]').text()).toBe('Error')
        expect(wrapper.find('[data-tabula-hygiene-severity-badge="warning"]').text()).toBe('Warning')
        expect(wrapper.find('[data-tabula-hygiene-severity-badge="info"]').text()).toBe('Info')

        // Fix triggers emit cleanly to parent
        await wrapper.find('[data-tabula-hygiene-fix-inline="tb1_row_1:email"]').trigger('click')
        expect(wrapper.emitted('fixInline')?.[0]?.[0]).toMatchObject({
            rowKey: 'tb1_row_1',
            column: 'email',
        })
        await wrapper.find('[data-tabula-hygiene-fix-action="tb1_row_2:mark_reviewed"]').trigger('click')
        expect(wrapper.emitted('fixAction')?.[0]?.[0]).toMatchObject({
            rowKey: 'tb1_row_2',
            actionKey: 'mark_reviewed',
        })

        // WAI-ARIA tab keyboard navigation (ArrowRight moves to Duplicates)
        const issuesTab = wrapper.find('[data-tabula-hygiene-tab="issues"]')
        const dupTab = wrapper.find('[data-tabula-hygiene-tab="duplicates"]')
        expect(issuesTab.attributes('aria-selected')).toBe('true')
        await issuesTab.trigger('keydown', { key: 'ArrowRight' })
        await flushPromises()
        expect(dupTab.attributes('aria-selected')).toBe('true')
        expect(document.activeElement).toBe(dupTab.element)

        // Review & Merge emits cluster tb1_ keys
        const clusterKey = list.clusters[0]!.cluster_key
        await wrapper.find(`[data-tabula-duplicate-merge="${clusterKey}"]`).trigger('click')
        expect(wrapper.emitted('reviewMerge')?.[0]?.[0]).toMatchObject({
            rowKeys: ['tb1_dup_a', 'tb1_dup_b'],
            mergeActionKey: 'merge_records',
        })

        // Dismiss calls POST endpoint
        await wrapper.find(`[data-tabula-duplicate-dismiss="${clusterKey}"]`).trigger('click')
        await flushPromises()
        expect(calls.some((c) => c.method === 'POST' && c.url.endsWith('/dismiss'))).toBe(true)

        // Escape closes drawer
        await wrapper.find('[data-tabula-hygiene-drawer]').trigger('keydown.escape')
        await flushPromises()
        expect(wrapper.emitted('close')).toHaveLength(1)
        expect(hygiene.isDrawerOpen.value).toBe(false)

        wrapper.unmount()
        scope.stop()
    })

    it('renders accessible determinate and indeterminate progressbars during scan', async () => {
        const schema = makeHygieneSchema()
        const isScanning = shallowRef(true)
        const scanProgress = shallowRef<{
            scanId: string
            status: 'queued' | 'running' | 'completed' | 'failed'
            processedRows: number
            totalRows: number
            error: string | null
        } | null>(null)

        const mockHygiene = {
            isEnabled: computed(() => true),
            isDrawerOpen: shallowRef(true),
            activeTab: shallowRef<'issues'>('issues'),
            summary: computed(() => null),
            rules: shallowRef([]),
            issues: shallowRef([]),
            issuesMeta: shallowRef(null),
            clusters: shallowRef([]),
            isLoading: shallowRef(false),
            isScanning,
            scanProgress,
            error: shallowRef(null),
            openDrawer: vi.fn(),
            closeDrawer: vi.fn(),
            fetchHygiene: vi.fn(),
            refresh: vi.fn(),
            triggerScan: vi.fn(),
            dismissCluster: vi.fn(),
            restoreCluster: vi.fn(),
            clearError: vi.fn(),
        }

        const wrapper = mount(TableHygieneDrawer, {
            props: { hygiene: mockHygiene, schema },
        })

        // Indeterminate: aria-valuenow omitted
        const bar = wrapper.find('[data-tabula-hygiene-progressbar]')
        expect(bar.attributes('role')).toBe('progressbar')
        expect(bar.attributes('aria-valuenow')).toBeUndefined()

        // Determinate: aria-valuenow and aria-valuemax set
        scanProgress.value = {
            scanId: 's1',
            status: 'running',
            processedRows: 250,
            totalRows: 1000,
            error: null,
        }
        await flushPromises()
        expect(bar.attributes('aria-valuenow')).toBe('250')
        expect(bar.attributes('aria-valuemax')).toBe('1000')
        expect(wrapper.find('[data-tabula-hygiene-progress-banner]').text()).toContain('25%')

        wrapper.unmount()
    })

    it('renders empty/dismissed/restore states in TableDuplicateClustersPanel', async () => {
        const schema = makeHygieneSchema()
        const emptyWrapper = mount(TableDuplicateClustersPanel, {
            props: { clusters: [], schema, canDismiss: true },
        })
        expect(emptyWrapper.find('[data-tabula-duplicates-empty]').exists()).toBe(true)
        emptyWrapper.unmount()

        const dismissedCluster = makeCluster({
            dismissed: true,
            dismissed_at: '2026-12-23T10:00:00Z',
        })
        const wrapper = mount(TableDuplicateClustersPanel, {
            props: {
                clusters: [dismissedCluster],
                schema,
                canDismiss: true,
                includeDismissed: true,
            },
        })
        expect(wrapper.find('[data-tabula-duplicate-dismissed-badge]').exists()).toBe(true)
        expect(wrapper.find(`[data-tabula-duplicate-merge="${dismissedCluster.cluster_key}"]`).exists()).toBe(false)

        await wrapper.find(`[data-tabula-duplicate-restore="${dismissedCluster.cluster_key}"]`).trigger('click')
        expect(wrapper.emitted('restore')?.[0]).toEqual([dismissedCluster.cluster_key])

        await wrapper.find('[data-tabula-duplicates-include-dismissed]').setValue(false)
        expect(wrapper.emitted('toggleIncludeDismissed')?.[0]).toEqual([false])

        wrapper.unmount()
    })

    it('inverts arrow navigation in RTL mode and handles scan error dismissal and sync scans', async () => {
        const schema = makeHygieneSchema({ dir: 'rtl' })
        const list = makeListResponse()
        const { client, calls } = createFakeHttpClient((req) => {
            if (req.method === 'POST' && req.url === '/tables/customers/hygiene/scan') {
                return okResponse({
                    ok: true,
                    mode: 'sync',
                    summary: makeSummary({ issues_count: 2 }),
                })
            }
            return okResponse(list)
        })

        const scope = effectScope()
        const hygiene = scope.run(() =>
            useTableHygiene({
                schema: computed(() => schema),
                endpoints: computed(() => makeHygieneEndpoints()),
                httpClient: client,
            }),
        )!

        await hygiene.openDrawer('issues')
        const wrapper = mount(TableHygieneDrawer, {
            props: { hygiene, schema },
            attachTo: document.body,
        })
        await flushPromises()

        const issuesTab = wrapper.find('[data-tabula-hygiene-tab="issues"]')
        const dupTab = wrapper.find('[data-tabula-hygiene-tab="duplicates"]')
        // In RTL, ArrowLeft advances from Issues to Duplicates
        await issuesTab.trigger('keydown', { key: 'ArrowLeft' })
        await flushPromises()
        expect(dupTab.attributes('aria-selected')).toBe('true')
        expect(document.activeElement).toBe(dupTab.element)

        // Trigger sync scan via button
        await wrapper.find('[data-tabula-hygiene-scan-btn]').trigger('click')
        await flushPromises()
        expect(calls.some((c) => c.method === 'POST' && c.url === '/tables/customers/hygiene/scan')).toBe(true)
        expect(hygiene.isScanning.value).toBe(false)

        // Resetting filters on reopen matches drawer UI
        await wrapper.find('[data-tabula-hygiene-tab="issues"]').trigger('click')
        await flushPromises()
        await wrapper.find('[data-tabula-hygiene-severity="error"]').trigger('click')
        await flushPromises()
        expect(calls.at(-1)?.url).toContain('severity=error')

        hygiene.closeDrawer()
        await flushPromises()
        await hygiene.openDrawer('issues')
        await flushPromises()
        expect(calls.at(-1)?.url).not.toContain('severity=error')
        expect(wrapper.find('[data-tabula-hygiene-severity="all"]').attributes('aria-pressed')).toBe('true')

        wrapper.unmount()
        scope.stop()
    })

    it('blocks dismiss/restore when can_dismiss_duplicates is false and keeps useTableHygiene headless', async () => {
        const schema = makeHygieneSchema({
            hygiene: {
                enabled: true,
                duplicate_detection: true,
                show_row_badges: true,
                can_scan: true,
                can_dismiss_duplicates: false,
                merge_action_key: null,
                max_cluster_size: 6,
                rules: [],
            },
        })
        const { client, calls } = createFakeHttpClient(() => okResponse(makeListResponse()))
        const scope = effectScope()
        const hygiene = scope.run(() =>
            useTableHygiene({
                schema: computed(() => schema),
                endpoints: computed(() => makeHygieneEndpoints()),
                httpClient: client,
            }),
        )!

        expect(await hygiene.dismissCluster('c'.repeat(64))).toBe(false)
        expect(await hygiene.restoreCluster('c'.repeat(64))).toBe(false)
        expect(calls).toHaveLength(0)
        scope.stop()
    })
})

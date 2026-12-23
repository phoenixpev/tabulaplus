import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import DataTable from '../../resources/js/components/DataTable.vue'
import {
    createColumnSchema,
    createMergeAction,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import type {
    DuplicateClusterItem,
    HygieneIssueItem,
    TableHygieneListResponse,
    TableHygieneSummaryPayload,
} from '../../resources/js/types/hygiene'
import type { TableHttpClient, TableHttpRequest, TableHttpResponse } from '../../resources/js/types/transport'
import type {
    ActionExecutionResponse,
    MergeRecordsPreviewResponse,
    TableInitialPayload,
    TableRow,
} from '../../resources/js/types/wire'

vi.mock('virtual:tabula-env', () => ({
    hasTanStackQuery: false,
    createTanStackQueryTransport: undefined,
}))

const CLUSTER_KEY = 'a'.repeat(64)

const mountedWrappers: Array<VueWrapper<any>> = []

function trackWrapper<T extends VueWrapper<any>>(wrapper: T): T {
    mountedWrappers.push(wrapper)
    return wrapper
}

async function settle(): Promise<void> {
    await vi.dynamicImportSettled()
    await flushPromises()
    await nextTick()
    await vi.dynamicImportSettled()
    await flushPromises()
}

function makeSummary(
    overrides: Partial<TableHygieneSummaryPayload> = {},
): TableHygieneSummaryPayload {
    return {
        issues_count: 2,
        errors_count: 1,
        warnings_count: 1,
        info_count: 0,
        duplicate_clusters_count: 1,
        duplicate_rows_count: 2,
        scanned_rows: 150,
        truncated: false,
        last_scanned_at: '2026-12-23T18:00:00Z',
        stale: false,
        ...overrides,
    }
}

function makeIssues(): HygieneIssueItem[] {
    return [
        {
            row_key: 'tb1_on_page',
            row_version: 'v1',
            display_label: 'On-page Acme',
            rule_key: 'missing_email',
            rule_label: 'Missing email',
            severity: 'error',
            column: 'email',
            message: 'Email address is required.',
            fix_action: null,
            fix_inline_column: 'email',
        },
        {
            row_key: 'tb1_off_page_99',
            row_version: 'v3',
            display_label: 'Off-page Gamma',
            rule_key: 'missing_email',
            rule_label: 'Missing email',
            severity: 'warning',
            column: 'email',
            message: 'Off-page row needs email.',
            fix_action: null,
            fix_inline_column: 'email',
        },
    ]
}

function makeCluster(overrides: Partial<DuplicateClusterItem> = {}): DuplicateClusterItem {
    return {
        cluster_key: CLUSTER_KEY,
        score: 0.96,
        matched_rules: [{ key: 'email_exact', label: 'Exact email', score: 1 }],
        dismissed: false,
        dismissed_at: null,
        can_merge: true,
        merge_action_key: 'merge_records',
        members: [
            {
                _key: 'tb1_off_1',
                _version: 'v7',
                display_label: 'Off-page Corp A',
                preview: { email: 'ops@acme.test' },
            },
            {
                _key: 'tb1_off_2',
                _version: 'v8',
                display_label: 'Off-page Corp B',
                preview: { email: 'ops@acme.test' },
            },
        ],
        ...overrides,
    }
}

function makeListResponse(
    overrides: Partial<TableHygieneListResponse> = {},
): TableHygieneListResponse {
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
                issue_count: 2,
            },
        ],
        issues: {
            data: makeIssues(),
            current_page: 1,
            per_page: 20,
            total: 2,
            has_more: false,
        },
        clusters: [makeCluster()],
        ...overrides,
    }
}

function okResponse<T>(data: T, status = 200): TableHttpResponse<T> {
    return { status, headers: {}, data }
}

function createFakeHttpClient(
    handler: (req: TableHttpRequest) => TableHttpResponse<any> | Promise<TableHttpResponse<any>>,
) {
    const calls: TableHttpRequest[] = []
    const client: TableHttpClient = {
        async request<T = unknown>(req: TableHttpRequest): Promise<TableHttpResponse<T>> {
            calls.push(req)
            return (await handler(req)) as TableHttpResponse<T>
        },
    }
    return { client, calls }
}

function makePayload(overrides?: {
    dataHygiene?: boolean
    duplicateDetection?: boolean
    canScan?: boolean
    canDismiss?: boolean
    showRowBadges?: boolean
    summary?: TableHygieneSummaryPayload | null
    rows?: TableRow[]
    includeMergeAction?: boolean
}): TableInitialPayload {
    const dataHygiene = overrides?.dataHygiene ?? true
    const duplicateDetection = overrides?.duplicateDetection ?? true
    const includeMerge = overrides?.includeMergeAction ?? true

    const payload = createTablePayload({
        schema: {
            name: 'customers',
            command_palette: true,
            capabilities: {
                data_hygiene: dataHygiene,
                duplicate_detection: duplicateDetection,
                record_merge: includeMerge,
                component_interactions: true,
            },
            bulk_actions: includeMerge ? [createMergeAction({ key: 'merge_records' })] : [],
        },
        columns: [
            createColumnSchema({ key: 'name', label: 'Customer', sortable: false }),
            createColumnSchema({
                key: 'email',
                label: 'Email',
                sortable: false,
                component: {
                    name: 'tabula:editable-text',
                    props: {},
                    interactions: [{ name: 'update' }],
                },
            }),
        ],
        rows: overrides?.rows ?? [
            createTableRow({
                _key: 'tb1_on_page',
                _version: 'v1',
                _interactions: { email: ['update'] },
                cells: { name: 'On-page Acme', email: '' },
                _hygiene: {
                    severity: 'error',
                    issue_count: 1,
                    issues: [
                        {
                            rule_key: 'missing_email',
                            label: 'Missing email',
                            severity: 'error',
                            column: 'email',
                            message: 'Email address is required.',
                            fix_action: null,
                            fix_inline_column: 'email',
                        },
                    ],
                },
            }),
            createTableRow({
                _key: 'tb1_dup_row',
                _version: 'v2',
                _interactions: { email: ['update'] },
                cells: { name: 'Dup Candidate', email: 'dup@acme.test' },
                _hygiene: {
                    severity: 'warning',
                    issue_count: 0,
                    duplicate_cluster_key: CLUSTER_KEY,
                    issues: [],
                },
            }),
        ],
        endpoints: {
            hygiene: '/tables/customers/hygiene',
            hygiene_scan: '/tables/customers/hygiene/scan',
            hygiene_duplicate_dismiss: '/tables/customers/hygiene/duplicates/{clusterKey}/dismiss',
            action_preview: '/tables/customers/action/preview',
            action: '/tables/customers/action',
        },
    })
    // createTablePayload() currently omits schema.hygiene and dynamic.hygiene forwarding; attach directly.
    payload.schema.hygiene =
        dataHygiene || duplicateDetection
            ? {
                  enabled: true,
                  duplicate_detection: duplicateDetection,
                  show_row_badges: overrides?.showRowBadges ?? true,
                  can_scan: overrides?.canScan ?? true,
                  can_dismiss_duplicates: overrides?.canDismiss ?? true,
                  merge_action_key: includeMerge ? 'merge_records' : null,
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
              }
            : null
    payload.dynamic.hygiene =
        overrides?.summary !== undefined ? overrides.summary : makeSummary()
    return payload
}

function makeMergePreviewResponse(): MergeRecordsPreviewResponse {
    return {
        ok: true,
        kind: 'record_merge',
        action: 'merge_records',
        merge_token: 'tb_mrg_hygiene_1',
        expires_at: '2026-12-23T20:00:00Z',
        recommended_master_key: 'tb1_off_1',
        master_key: 'tb1_off_1',
        duplicate_keys: ['tb1_off_2'],
        records: [
            {
                _key: 'tb1_off_1',
                _version: 'v7',
                display_label: 'Off-page Corp A',
                is_master: true,
                is_recommended_master: true,
                lock_holder: null,
            },
            {
                _key: 'tb1_off_2',
                _version: 'v8',
                display_label: 'Off-page Corp B',
                is_master: false,
                is_recommended_master: false,
                lock_holder: null,
            },
        ],
        fields: [
            {
                key: 'email',
                label: 'Email',
                strategy: 'pick',
                allow_custom_input: false,
                has_difference: false,
                values_by_row: {
                    tb1_off_1: { raw: 'ops@acme.test', display: 'ops@acme.test', is_empty: false },
                    tb1_off_2: { raw: 'ops@acme.test', display: 'ops@acme.test', is_empty: false },
                },
                resolved_value: 'ops@acme.test',
                resolved_display: 'ops@acme.test',
                selected_source: 'row',
                selected_row_key: 'tb1_off_1',
                validation_errors: [],
            },
        ],
        relation_impacts: [],
        disposition: {
            mode: 'soft_delete',
            summary: 'Duplicate records will be archived.',
        },
        conflicts: [],
        locks: [],
        requires_approval: false,
        approval_chain: null,
        danger_confirm: null,
        can_commit: true,
    }
}

describe('tableHygieneAndDuplicates (mounted DataTable)', () => {
    beforeEach(() => {
        window.history.replaceState(null, '', '/')
        document.body.innerHTML = ''
    })

    afterEach(() => {
        while (mountedWrappers.length > 0) {
            mountedWrappers.pop()?.unmount()
        }
        vi.useRealTimers()
        vi.restoreAllMocks()
    })

    it('hides hygiene toolbar trigger when disabled, hides count chips at 0, and displays counts when > 0', async () => {
        const disabled = trackWrapper(
            mount(DataTable, {
                props: {
                    initial: makePayload({ dataHygiene: false, duplicateDetection: false }),
                    transport: createMockTransport(),
                    options: { syncUrl: false, httpClient: createFakeHttpClient(() => okResponse(makeListResponse())).client },
                },
            }),
        )
        await settle()
        expect(disabled.find('[data-tabula-hygiene-trigger]').exists()).toBe(false)

        const zero = trackWrapper(
            mount(DataTable, {
                props: {
                    initial: makePayload({
                        summary: makeSummary({
                            issues_count: 0,
                            errors_count: 0,
                            warnings_count: 0,
                            info_count: 0,
                            duplicate_clusters_count: 0,
                            duplicate_rows_count: 0,
                        }),
                    }),
                    transport: createMockTransport(),
                    options: { syncUrl: false, httpClient: createFakeHttpClient(() => okResponse(makeListResponse())).client },
                },
            }),
        )
        await settle()
        expect(zero.find('[data-tabula-hygiene-trigger]').exists()).toBe(true)
        expect(zero.find('[data-tabula-hygiene-issues-count]').exists()).toBe(false)
        expect(zero.find('[data-tabula-hygiene-duplicates-count]').exists()).toBe(false)

        const positive = trackWrapper(
            mount(DataTable, {
                props: {
                    initial: makePayload({
                        summary: makeSummary({
                            issues_count: 4,
                            errors_count: 1,
                            duplicate_clusters_count: 2,
                        }),
                    }),
                    transport: createMockTransport(),
                    options: { syncUrl: false, httpClient: createFakeHttpClient(() => okResponse(makeListResponse())).client },
                },
            }),
        )
        await settle()
        const trigger = positive.find('[data-tabula-hygiene-trigger]')
        expect(trigger.find('[data-tabula-hygiene-issues-count]').text()).toContain('4 issues')
        expect(trigger.find('[data-tabula-hygiene-duplicates-count]').text()).toContain('2 duplicates')
        expect(trigger.attributes('aria-label')).toContain('4')
        expect(trigger.attributes('aria-label')).toContain('2')
    })

    it('opens TableHygieneDrawer from per-row _hygiene badges on issues or duplicates tab without triggering row-click', async () => {
        const { client, calls } = createFakeHttpClient(() => okResponse(makeListResponse()))
        const wrapper = trackWrapper(
            mount(DataTable, {
                props: {
                    initial: makePayload(),
                    transport: createMockTransport(),
                    options: { syncUrl: false, httpClient: client },
                },
                attachTo: document.body,
            }),
        )
        await settle()

        // Row with issue_count > 0 opens drawer on Issues tab
        const issueBadge = wrapper.find('[data-tabula-hygiene-badge="tb1_on_page"]')
        expect(issueBadge.exists()).toBe(true)
        expect(issueBadge.attributes('data-tabula-hygiene-severity')).toBe('error')

        await issueBadge.trigger('click')
        await settle()

        expect(wrapper.emitted('row-click')).toBeUndefined()
        expect(wrapper.find('[data-tabula-hygiene-drawer]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-hygiene-tab="issues"]').attributes('aria-selected')).toBe('true')
        expect(calls.at(-1)?.url).toContain('tab=issues')

        await wrapper.find('[data-tabula-hygiene-drawer-close]').trigger('click')
        await settle()

        // Row with only duplicate_cluster_key opens drawer on Duplicates tab
        const dupBadge = wrapper.find('[data-tabula-hygiene-badge="tb1_dup_row"]')
        expect(dupBadge.exists()).toBe(true)
        expect(dupBadge.attributes('data-tabula-hygiene-severity')).toBe('warning')

        await dupBadge.trigger('click')
        await settle()

        expect(wrapper.emitted('row-click')).toBeUndefined()
        expect(wrapper.find('[data-tabula-hygiene-tab="duplicates"]').attributes('aria-selected')).toBe('true')
        expect(calls.at(-1)?.url).toContain('tab=duplicates')
    })

    it('polls queued scan progress until completed and cleans up pending poll timers on unmount', async () => {
        vi.useFakeTimers()
        let pollStep = 0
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
            if (req.method === 'GET' && req.url === '/tables/customers/hygiene/scan/scan_01') {
                pollStep++
                if (pollStep === 1) {
                    return okResponse({
                        scan_id: 'scan_01',
                        status: 'running',
                        processed_rows: 50,
                        total_rows: 100,
                        summary: null,
                        error: null,
                    })
                }
                if (pollStep === 2) {
                    return okResponse({
                        scan_id: 'scan_01',
                        status: 'completed',
                        processed_rows: 100,
                        total_rows: 100,
                        summary: makeSummary({ issues_count: 1, duplicate_clusters_count: 0 }),
                        error: null,
                    })
                }
                return okResponse({
                    scan_id: 'scan_01',
                    status: 'running',
                    processed_rows: 10,
                    total_rows: 100,
                    summary: null,
                    error: null,
                })
            }
            return okResponse(makeListResponse())
        })

        const wrapper = trackWrapper(
            mount(DataTable, {
                props: {
                    initial: makePayload(),
                    transport: createMockTransport(),
                    options: { syncUrl: false, httpClient: client },
                },
                attachTo: document.body,
            }),
        )
        await settle()

        await wrapper.find('[data-tabula-hygiene-trigger]').trigger('click')
        await settle()

        await wrapper.find('[data-tabula-hygiene-scan-btn]').trigger('click')
        await settle()

        // Indeterminate right after 202 queued response
        const bar = wrapper.find('[data-tabula-hygiene-progressbar]')
        expect(bar.exists()).toBe(true)
        expect(bar.attributes('aria-valuenow')).toBeUndefined()

        // First poll -> running (50/100)
        await vi.advanceTimersByTimeAsync(500)
        await settle()
        expect(wrapper.find('[data-tabula-hygiene-progressbar]').attributes('aria-valuenow')).toBe('50')
        expect(wrapper.find('[data-tabula-hygiene-progressbar]').attributes('aria-valuemax')).toBe('100')

        // Second poll -> completed (100/100) -> refreshes hygiene list and clears banner
        await vi.advanceTimersByTimeAsync(1000)
        await settle()
        expect(wrapper.find('[data-tabula-hygiene-progress-banner]').exists()).toBe(false)
        expect(calls.filter((c) => c.method === 'GET' && c.url.startsWith('/tables/customers/hygiene?'))).toHaveLength(2)

        // Start a second queued scan and unmount before next poll fires -> timer MUST be cleaned up
        await wrapper.find('[data-tabula-hygiene-scan-btn]').trigger('click')
        await settle()
        const pollCountBeforeUnmount = calls.filter(
            (c) => c.url === '/tables/customers/hygiene/scan/scan_01',
        ).length

        wrapper.unmount()
        mountedWrappers.pop()
        await vi.advanceTimersByTimeAsync(30000)
        await flushPromises()

        const pollCountAfterUnmount = calls.filter(
            (c) => c.url === '/tables/customers/hygiene/scan/scan_01',
        ).length
        expect(pollCountAfterUnmount).toBe(pollCountBeforeUnmount)
    })

    it('dismisses and restores duplicate clusters via drawer and persists idempotency keys', async () => {
        const dismissedCluster = makeCluster({
            dismissed: true,
            dismissed_at: '2026-12-23T19:00:00Z',
        })
        const { client, calls } = createFakeHttpClient((req) => {
            if (req.method === 'POST' && req.url.endsWith('/dismiss')) {
                return okResponse({
                    ok: true,
                    cluster_key: CLUSTER_KEY,
                    dismissed: true,
                    dismissed_at: '2026-12-23T19:00:00Z',
                })
            }
            if (req.method === 'DELETE' && req.url.endsWith('/dismiss')) {
                return okResponse({ ok: true, cluster_key: CLUSTER_KEY, dismissed: false })
            }
            if (req.url.includes('include_dismissed=1')) {
                return okResponse(makeListResponse({ clusters: [dismissedCluster] }))
            }
            return okResponse(makeListResponse())
        })

        const wrapper = trackWrapper(
            mount(DataTable, {
                props: {
                    initial: makePayload(),
                    transport: createMockTransport(),
                    options: { syncUrl: false, httpClient: client },
                },
                attachTo: document.body,
            }),
        )
        await settle()

        await wrapper.find('[data-tabula-hygiene-trigger]').trigger('click')
        await settle()
        await wrapper.find('[data-tabula-hygiene-tab="duplicates"]').trigger('click')
        await settle()

        await wrapper.find(`[data-tabula-duplicate-dismiss="${CLUSTER_KEY}"]`).trigger('click')
        await settle()

        const dismissCall = calls.find((c) => c.method === 'POST' && c.url.endsWith('/dismiss'))
        expect(dismissCall).toBeDefined()
        expect(dismissCall?.url).toBe(`/tables/customers/hygiene/duplicates/${CLUSTER_KEY}/dismiss`)
        expect(dismissCall?.idempotencyKey).toBeTruthy()
        expect(wrapper.find('[data-tabula-duplicate-dismissed-badge]').exists()).toBe(true)
        expect(wrapper.find(`[data-tabula-duplicate-merge="${CLUSTER_KEY}"]`).exists()).toBe(false)

        // Toggle include_dismissed and restore
        await wrapper.find('[data-tabula-duplicates-include-dismissed]').setValue(true)
        await settle()
        expect(calls.some((c) => c.url.includes('include_dismissed=1'))).toBe(true)

        await wrapper.find(`[data-tabula-duplicate-restore="${CLUSTER_KEY}"]`).trigger('click')
        await settle()
        const restoreCall = calls.find((c) => c.method === 'DELETE' && c.url.endsWith('/dismiss'))
        expect(restoreCall).toBeDefined()
        expect(restoreCall?.idempotencyKey).toBeTruthy()
        expect(wrapper.find('[data-tabula-duplicate-dismissed-badge]').exists()).toBe(false)
        expect(wrapper.find(`[data-tabula-duplicate-merge="${CLUSTER_KEY}"]`).exists()).toBe(true)
    })

    it('hands off off-page duplicate cluster members as stub rows to TableRecordMergeModal and refreshes hygiene post-merge', async () => {
        const transport = createMockTransport({
            mergePreviewHandler: () => makeMergePreviewResponse(),
            actionHandler: (): ActionExecutionResponse => ({
                ok: true,
                status: 'success',
                message: 'Merged 2 records.',
                refresh: 'none',
                clear_selection: true,
                redirect: null,
                download: null,
                undo: null,
                row: null,
                meta: {},
            }),
        })
        const { client, calls } = createFakeHttpClient(() => okResponse(makeListResponse()))

        const wrapper = trackWrapper(
            mount(DataTable, {
                props: {
                    initial: makePayload(),
                    transport,
                    options: { syncUrl: false, httpClient: client },
                },
                attachTo: document.body,
            }),
        )
        await settle()

        await wrapper.find('[data-tabula-hygiene-trigger]').trigger('click')
        await settle()
        await wrapper.find('[data-tabula-hygiene-tab="duplicates"]').trigger('click')
        await settle()

        const hygieneGetsBeforeMerge = calls.filter(
            (c) => c.method === 'GET' && c.url.startsWith('/tables/customers/hygiene'),
        ).length

        await wrapper.find(`[data-tabula-duplicate-merge="${CLUSTER_KEY}"]`).trigger('click')
        await settle()

        // Drawer closes and TableRecordMergeModal opens using stub rows for off-page members
        expect(wrapper.find('[data-tabula-hygiene-drawer]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-merge-modal]').exists()).toBe(true)
        expect(transport.mergePreviewCalls).toHaveLength(1)
        expect(transport.mergePreviewCalls[0]?.payload.keys).toEqual(['tb1_off_1', 'tb1_off_2'])
        expect(transport.mergePreviewCalls[0]?.payload.row_versions).toEqual({
            tb1_off_1: 'v7',
            tb1_off_2: 'v8',
        })

        // Commit the merge -> modal closes and hygiene refreshes automatically
        const commitBtn = wrapper.find('[data-tabula-merge-commit]')
        expect(commitBtn.exists()).toBe(true)
        await commitBtn.trigger('click')
        await settle()

        expect(transport.actionCalls).toHaveLength(1)
        expect(wrapper.find('[data-tabula-merge-modal]').exists()).toBe(false)

        const hygieneGetsAfterMerge = calls.filter(
            (c) => c.method === 'GET' && c.url.startsWith('/tables/customers/hygiene'),
        ).length
        expect(hygieneGetsAfterMerge).toBeGreaterThan(hygieneGetsBeforeMerge)
    })

    it('handles @fix-inline by closing drawer and focusing on-page cell, or showing toast for off-page row', async () => {
        const { client } = createFakeHttpClient(() => okResponse(makeListResponse()))
        const wrapper = trackWrapper(
            mount(DataTable, {
                props: {
                    initial: makePayload(),
                    transport: createMockTransport(),
                    options: { syncUrl: false, httpClient: client },
                },
                attachTo: document.body,
            }),
        )
        await settle()

        // On-page @fix-inline closes drawer and focuses the target cell / control
        await wrapper.find('[data-tabula-hygiene-trigger]').trigger('click')
        await settle()
        await wrapper.find('[data-tabula-hygiene-fix-inline="tb1_on_page:email"]').trigger('click')
        await settle()

        expect(wrapper.find('[data-tabula-hygiene-drawer]').exists()).toBe(false)
        const targetCell = wrapper.find('tr[data-tabula-row="tb1_on_page"] td[data-tabula-cell="email"]')
        expect(targetCell.exists()).toBe(true)
        expect(targetCell.element.contains(document.activeElement)).toBe(true)

        // Off-page @fix-inline closes drawer and displays informative toast
        await wrapper.find('[data-tabula-hygiene-trigger]').trigger('click')
        await settle()
        await wrapper.find('[data-tabula-hygiene-fix-inline="tb1_off_page_99:email"]').trigger('click')
        await settle()

        expect(wrapper.find('[data-tabula-hygiene-drawer]').exists()).toBe(false)
        expect(wrapper.text()).toContain('Row is not on the current page.')
    })

    it('exposes Open Data Hygiene & Duplicates and Scan commands in TableCommandPalette respecting can_scan', async () => {
        const { client, calls } = createFakeHttpClient((req) => {
            if (req.method === 'POST' && req.url === '/tables/customers/hygiene/scan') {
                return okResponse({
                    ok: true,
                    mode: 'sync',
                    summary: makeSummary({ issues_count: 1 }),
                })
            }
            return okResponse(makeListResponse())
        })
        const wrapper = trackWrapper(
            mount(DataTable, {
                props: {
                    initial: makePayload({ canScan: true }),
                    transport: createMockTransport(),
                    options: { syncUrl: false, httpClient: client },
                },
                attachTo: document.body,
            }),
        )
        await settle()

        await wrapper.find('[data-tabula-command-palette-trigger]').trigger('click')
        await settle()
        expect(wrapper.find('[data-tabula-command-item="hygiene:open"]').text()).toContain(
            'Open Data Hygiene & Duplicates',
        )
        expect(wrapper.find('[data-tabula-command-item="hygiene:scan"]').text()).toContain(
            'Scan for duplicates & hygiene issues',
        )

        // Open command opens drawer
        await wrapper.find('[data-tabula-command-item="hygiene:open"]').trigger('click')
        await settle()
        expect(wrapper.find('[data-tabula-hygiene-drawer]').exists()).toBe(true)
        await wrapper.find('[data-tabula-hygiene-drawer-close]').trigger('click')
        await settle()

        // Scan command opens drawer and triggers POST /hygiene/scan
        await wrapper.find('[data-tabula-command-palette-trigger]').trigger('click')
        await settle()
        await wrapper.find('[data-tabula-command-item="hygiene:scan"]').trigger('click')
        await settle()
        expect(wrapper.find('[data-tabula-hygiene-drawer]').exists()).toBe(true)
        expect(calls.some((c) => c.method === 'POST' && c.url === '/tables/customers/hygiene/scan')).toBe(true)

        // When can_scan is false, scan command is hidden while open remains visible
        const noScanWrapper = trackWrapper(
            mount(DataTable, {
                props: {
                    initial: makePayload({ canScan: false }),
                    transport: createMockTransport(),
                    options: { syncUrl: false, httpClient: createFakeHttpClient(() => okResponse(makeListResponse())).client },
                },
            }),
        )
        await settle()
        await noScanWrapper.find('[data-tabula-command-palette-trigger]').trigger('click')
        await settle()
        expect(noScanWrapper.find('[data-tabula-command-item="hygiene:open"]').exists()).toBe(true)
        expect(noScanWrapper.find('[data-tabula-command-item="hygiene:scan"]').exists()).toBe(false)
    })
})

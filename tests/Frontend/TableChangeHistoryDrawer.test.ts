import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import DataTable from '../../resources/js/components/DataTable.vue'
import TableChangeHistoryDrawer from '../../resources/js/components/TableChangeHistoryDrawer.vue'
import { useServerTable } from '../../resources/js/index'
import {
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import { TableHttpError } from '../../resources/js/transports/types'
import type { TableChangeHistorySchema } from '../../resources/js/types/schema'
import type {
    TableHttpClient,
    TableHttpRequest,
    TableHttpResponse,
} from '../../resources/js/types/transport'
import type {
    ChangeHistoryEntryPayload,
    ChangeHistoryListResponse,
    ChangeHistoryRevertResponse,
    ChangeHistorySnapshotResponse,
    RowDetailPayload,
} from '../../resources/js/types/wire'
import { effectScope } from 'vue'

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

function makeHistoryConfig(overrides: Partial<TableChangeHistorySchema> = {}): TableChangeHistorySchema {
    return {
        enabled: true,
        per_page: 20,
        drawer_width: 'xl',
        point_in_time_diff: true,
        show_ip: false,
        show_user_agent: false,
        show_in_row_actions_menu: true,
        show_in_context_menu: true,
        can_revert_field: true,
        can_restore_version: true,
        require_revert_reason: true,
        revert_reason_min_length: 8,
        revert_uses_approval: true,
        tracked_columns: [
            { key: 'discount_bps', label: 'Discount', revertible: true, redacted: false },
            { key: 'tax_id', label: 'Tax ID', revertible: false, redacted: true },
        ],
        ...overrides,
    }
}

function makeEntry(overrides: Partial<ChangeHistoryEntryPayload> = {}): ChangeHistoryEntryPayload {
    return {
        id: '01JENTRY_01',
        event: 'inline_edit',
        occurred_at: '2026-12-09T14:22:10Z',
        actor: { id: '42', label: 'Sarah Chen' },
        reason: 'Enterprise Q4 volume adjustment',
        ticket_id: 'FIN-992',
        approval: {
            request_id: '01JAPP_01',
            chain_key: 'discount_approval',
            status: 'approved',
            external_reference_url: 'https://approvals.example.test/req/01JAPP_01',
        },
        changes: [
            {
                field: 'discount_bps',
                label: 'Discount',
                old_value: 500,
                new_value: 1500,
                old_display: '5.00%',
                new_display: '15.00%',
                redacted: false,
                redacted_label: null,
                revertible: true,
            },
            {
                field: 'tax_id',
                label: 'Tax ID',
                old_value: null,
                new_value: null,
                old_display: null,
                new_display: null,
                redacted: true,
                redacted_label: 'Changed (redacted)',
                revertible: false,
            },
        ],
        can_restore_snapshot: true,
        ...overrides,
    }
}

function makeListResponse(overrides: Partial<ChangeHistoryListResponse> = {}): ChangeHistoryListResponse {
    return {
        row_key: 'ord_1',
        version: 'v1',
        heading: 'Order #ORD-2041',
        entries: [makeEntry()],
        next_cursor: null,
        has_more: false,
        available_actors: [{ id: '42', label: 'Sarah Chen' }],
        available_events: ['inline_edit', 'created'],
        permissions: {
            can_revert_field: true,
            can_restore_version: true,
        },
        ...overrides,
    }
}

function makeSnapshotResponse(
    overrides: Partial<ChangeHistorySnapshotResponse> = {},
): ChangeHistorySnapshotResponse {
    return {
        row_key: 'ord_1',
        version: 'v1',
        target_entry_id: '01JENTRY_01',
        target_occurred_at: '2026-12-09T14:22:10Z',
        compare_entry_id: null,
        compare_occurred_at: '2026-12-09T14:35:00Z',
        truncated: false,
        walked_entries: 2,
        can_restore_snapshot: true,
        fields: [
            {
                field: 'discount_bps',
                label: 'Discount',
                snapshot_value: 500,
                snapshot_display: '5.00%',
                compare_value: 1500,
                compare_display: '15.00%',
                changed: true,
                redacted: false,
                redacted_label: null,
                revertible: true,
                reconstructed: true,
            },
            {
                field: 'status',
                label: 'Status',
                snapshot_value: 'open',
                snapshot_display: 'Open',
                compare_value: 'open',
                compare_display: 'Open',
                changed: false,
                redacted: false,
                redacted_label: null,
                revertible: true,
                reconstructed: true,
            },
            {
                field: 'tax_id',
                label: 'Tax ID',
                snapshot_value: null,
                snapshot_display: null,
                compare_value: null,
                compare_display: null,
                changed: true,
                redacted: true,
                redacted_label: 'Changed (redacted)',
                revertible: false,
                reconstructed: false,
            },
        ],
        ...overrides,
    }
}

function createRoutingHttpClient(
    responder: (req: TableHttpRequest) => Promise<TableHttpResponse<unknown>> | TableHttpResponse<unknown>,
) {
    const calls: TableHttpRequest[] = []
    const client: TableHttpClient = {
        async request<TResponse = unknown>(input: TableHttpRequest): Promise<TableHttpResponse<TResponse>> {
            calls.push(input)
            return (await responder(input)) as TableHttpResponse<TResponse>
        },
    }
    return { client, calls }
}

describe('TableChangeHistoryDrawer & TableChangeHistoryPanel', () => {
    beforeEach(() => {
        window.history.replaceState(null, '', '/')
    })

    it('renders entries, redacted lock pill without revert, approval badges with safe URL sanitization, XSS escaping, RTL classes, and ARIA dialog/live region', async () => {
        const unsafeEntry = makeEntry({
            id: '01JENTRY_XSS',
            actor: { id: '77', label: 'Mallory <script>alert(1)</script>' },
            reason: '<img src=x onerror=alert(1)>Suspicious edit',
            ticket_id: 'SEC-101',
            approval: {
                request_id: '01JAPP_UNSAFE',
                chain_key: 'sec_review',
                status: 'pending',
                external_reference_url: 'javascript:alert(1)',
            },
            changes: [
                {
                    field: 'discount_bps',
                    label: 'Discount',
                    old_value: '<svg onload=alert(1)>',
                    new_value: '<b>20%</b>',
                    old_display: '<img src=x onerror=alert(1)>',
                    new_display: '<script>evil()</script>',
                    redacted: false,
                    redacted_label: null,
                    revertible: true,
                },
            ],
        })

        const mockHttp = createRoutingHttpClient(() => ({
            status: 200,
            headers: {},
            data: makeListResponse({
                entries: [makeEntry(), unsafeEntry],
                has_more: true,
                next_cursor: 'cur_next',
            }),
        }))

        const payload = createTablePayload({
            schema: {
                dir: 'rtl',
                capabilities: { change_history: true },
                change_history: makeHistoryConfig(),
            },
            endpoints: {
                row_history: '/tabula/orders/row/{rowKey}/history',
                row_history_snapshot: '/tabula/orders/row/{rowKey}/history/snapshot',
                row_history_revert: '/tabula/orders/row/{rowKey}/history/revert',
            },
            columns: [createColumnSchema({ key: 'discount_bps', label: 'Discount' })],
            rows: [createTableRow({ _key: 'ord_1', _version: 'v1', cells: { discount_bps: 1500 } })],
        })

        const scope = effectScope()
        const table = scope.run(() =>
            useServerTable(payload, {
                transport: createMockTransport(),
                httpClient: mockHttp.client,
                syncUrl: false,
            }),
        )!

        const wrapper = mount(TableChangeHistoryDrawer, {
            props: { table },
        })

        await table.changeHistory.openDrawer('ord_1')
        await vi.dynamicImportSettled()
        await flushPromises()

        const drawer = wrapper.find('[data-tabula-history-drawer]')
        expect(drawer.exists()).toBe(true)

        // WCAG 2.2 AA dialog attributes & aria-live polite region
        const dialog = drawer.find('[role="dialog"]')
        expect(dialog.attributes('aria-modal')).toBe('true')
        expect(dialog.attributes('aria-labelledby')).toBeTruthy()
        expect(dialog.classes()).toContain('border-s')
        expect(drawer.find('[data-tabula-history-live]').attributes('aria-live')).toBe('polite')
        expect(drawer.find('[data-tabula-history-refresh]').attributes('aria-label')).toBe('Refresh')

        // Timeline uses RTL logical CSS utilities
        const list = drawer.find('ol[role="list"]')
        expect(list.classes()).toContain('border-s-2')
        expect(list.classes()).toContain('ps-4')

        // First entry: normal diff has revert button; redacted field has lock pill & NO revert button
        const firstEntry = drawer.find('[data-tabula-history-entry="01JENTRY_01"]')
        expect(firstEntry.exists()).toBe(true)
        expect(firstEntry.text()).toContain('Sarah Chen')
        expect(firstEntry.text()).toContain('5.00%')
        expect(firstEntry.text()).toContain('15.00%')
        expect(firstEntry.text()).toContain('FIN-992')
        expect(firstEntry.find('time').attributes('datetime')).toBe('2026-12-09T14:22:10Z')

        const redactedPill = firstEntry.find('[data-tabula-history-redacted="tax_id"]')
        expect(redactedPill.exists()).toBe(true)
        expect(redactedPill.text()).toContain('Changed (redacted)')
        expect(firstEntry.find('[data-tabula-history-revert-field="tax_id"]').exists()).toBe(false)
        expect(firstEntry.find('[data-tabula-history-revert-field="discount_bps"]').exists()).toBe(true)

        // Safe approval link renders <a> with noopener noreferrer; unsafe javascript: renders <span>
        const safeApprovalLink = firstEntry.find('a[data-tabula-history-approval-badge="01JAPP_01"]')
        expect(safeApprovalLink.exists()).toBe(true)
        expect(safeApprovalLink.attributes('href')).toBe('https://approvals.example.test/req/01JAPP_01')
        expect(safeApprovalLink.attributes('rel')).toBe('noopener noreferrer')

        const secondEntry = drawer.find('[data-tabula-history-entry="01JENTRY_XSS"]')
        expect(secondEntry.find('a[data-tabula-history-approval-badge="01JAPP_UNSAFE"]').exists()).toBe(
            false,
        )
        expect(secondEntry.find('span[data-tabula-history-approval-badge="01JAPP_UNSAFE"]').exists()).toBe(
            true,
        )

        // XSS safety: injected HTML tags stay escaped text, never parsed into DOM elements
        expect(drawer.element.querySelector('img')).toBeNull()
        expect(drawer.element.querySelector('script')).toBeNull()
        expect(secondEntry.text()).toContain('<img src=x onerror=alert(1)>')
        expect(secondEntry.text()).toContain('<script>evil()</script>')

        wrapper.unmount()
        scope.stop()
    })

    it('filters by column/actor/event, loads older pages with cursor, displays snapshot diffs, and disables restore when truncated', async () => {
        let snapshotTruncated = false
        const mockHttp = createRoutingHttpClient((req) => {
            if (req.url.includes('/history/snapshot')) {
                return {
                    status: 200,
                    headers: {},
                    data: makeSnapshotResponse({
                        truncated: snapshotTruncated,
                        walked_entries: snapshotTruncated ? 500 : 2,
                    }),
                }
            }
            if (req.url.includes('cursor=cur_next')) {
                return {
                    status: 200,
                    headers: {},
                    data: makeListResponse({
                        entries: [makeEntry({ id: '01JENTRY_OLDER', event: 'created' })],
                        has_more: false,
                        next_cursor: null,
                    }),
                }
            }
            return {
                status: 200,
                headers: {},
                data: makeListResponse({
                    has_more: true,
                    next_cursor: 'cur_next',
                }),
            }
        })

        const payload = createTablePayload({
            schema: {
                capabilities: { change_history: true },
                change_history: makeHistoryConfig(),
            },
            endpoints: {
                row_history: '/tabula/orders/row/{rowKey}/history',
                row_history_snapshot: '/tabula/orders/row/{rowKey}/history/snapshot',
                row_history_revert: '/tabula/orders/row/{rowKey}/history/revert',
            },
        })

        const scope = effectScope()
        const table = scope.run(() =>
            useServerTable(payload, {
                transport: createMockTransport(),
                httpClient: mockHttp.client,
                syncUrl: false,
            }),
        )!

        const wrapper = mount(TableChangeHistoryDrawer, { props: { table } })
        await table.changeHistory.openDrawer('ord_1')
        await vi.dynamicImportSettled()
        await flushPromises()

        // Filter dropdowns trigger exact query parameters
        await wrapper.find('[data-tabula-history-filter-column]').setValue('discount_bps')
        await flushPromises()
        expect(mockHttp.calls.at(-1)?.url).toContain('column=discount_bps')

        await wrapper.find('[data-tabula-history-filter-actor]').setValue('42')
        await flushPromises()
        expect(mockHttp.calls.at(-1)?.url).toContain('actor=42')

        await wrapper.find('[data-tabula-history-filter-event]').setValue('created')
        await flushPromises()
        expect(mockHttp.calls.at(-1)?.url).toContain('event=created')

        // Load more cursor appends older entries
        await wrapper.find('[data-tabula-history-load-more]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-history-entry="01JENTRY_OLDER"]').exists()).toBe(true)

        // Compare loads snapshot with changed-only default true, toggle reveals unchanged field
        await wrapper.find('[data-tabula-history-compare="01JENTRY_01"]').trigger('click')
        await flushPromises()

        const snapPanel = wrapper.find('[data-tabula-history-snapshot-diff]')
        expect(snapPanel.exists()).toBe(true)
        expect(snapPanel.find('[data-tabula-history-snapshot-field="discount_bps"]').exists()).toBe(true)
        expect(snapPanel.find('[data-tabula-history-snapshot-field="status"]').exists()).toBe(false)

        await snapPanel.find('[data-tabula-history-snapshot-changed-only]').setValue(false)
        expect(snapPanel.find('[data-tabula-history-snapshot-field="status"]').exists()).toBe(true)
        expect(
            (snapPanel.find('[data-tabula-history-snapshot-restore-btn]').element as HTMLButtonElement)
                .disabled,
        ).toBe(false)

        // Truncated snapshot displays warning and disables restore fail-closed
        snapshotTruncated = true
        await wrapper.find('[data-tabula-history-compare="01JENTRY_01"]').trigger('click')
        await flushPromises()

        expect(wrapper.find('[data-tabula-history-snapshot-truncated]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-history-snapshot-truncated]').text()).toContain('500')
        expect(
            (wrapper.find('[data-tabula-history-snapshot-restore-btn]').element as HTMLButtonElement)
                .disabled,
        ).toBe(true)
        expect(
            (wrapper.find('[data-tabula-history-restore-snapshot="01JENTRY_01"]').element as HTMLButtonElement)
                .disabled,
        ).toBe(true)

        wrapper.unmount()
        scope.stop()
    })

    it('enforces revert reason min length, shows approval notice, handles Escape layering, and surfaces 202/409 responses', async () => {
        let nextRevertOutcome: '202' | '409' = '202'
        const updatedRowV2 = createTableRow({
            _key: 'ord_1',
            _version: 'v2',
            cells: { discount_bps: 500 },
        })
        const conflictRowV3 = createTableRow({
            _key: 'ord_1',
            _version: 'v3',
            cells: { discount_bps: 2200 },
        })

        const mockHttp = createRoutingHttpClient((req) => {
            if (req.method === 'POST' && req.url.endsWith('/history/revert')) {
                if (nextRevertOutcome === '409') {
                    throw new TableHttpError({
                        message: 'Stale row version detected.',
                        status: 409,
                        code: 'version_conflict',
                        data: { code: 'version_conflict', row: conflictRowV3 },
                    })
                }
                return {
                    status: 202,
                    headers: {},
                    data: {
                        status: 'pending_approval',
                        message: 'Revert queued for approval.',
                        approval_request_id: '01JAPP_REV',
                        approval_chain_key: 'discount_approval',
                        row: updatedRowV2,
                    } satisfies ChangeHistoryRevertResponse,
                }
            }
            return {
                status: 200,
                headers: {},
                data: makeListResponse({ version: nextRevertOutcome === '409' ? 'v3' : 'v1' }),
            }
        })

        const payload = createTablePayload({
            schema: {
                capabilities: { change_history: true },
                change_history: makeHistoryConfig({
                    require_revert_reason: true,
                    revert_reason_min_length: 8,
                    revert_uses_approval: true,
                }),
            },
            endpoints: {
                row_history: '/tabula/orders/row/{rowKey}/history',
                row_history_revert: '/tabula/orders/row/{rowKey}/history/revert',
            },
            rows: [createTableRow({ _key: 'ord_1', _version: 'v1', cells: { discount_bps: 1500 } })],
        })

        const scope = effectScope()
        const table = scope.run(() =>
            useServerTable(payload, {
                transport: createMockTransport(),
                httpClient: mockHttp.client,
                syncUrl: false,
            }),
        )!

        const wrapper = mount(TableChangeHistoryDrawer, { props: { table } })
        await table.changeHistory.openDrawer('ord_1')
        await vi.dynamicImportSettled()
        await flushPromises()

        // Open confirm modal via field revert button
        await wrapper.find('[data-tabula-history-revert-field="discount_bps"]').trigger('click')
        const confirmDialog = wrapper.find('[data-tabula-history-confirm-dialog]')
        expect(confirmDialog.exists()).toBe(true)
        expect(confirmDialog.find('[data-tabula-history-approval-required]').exists()).toBe(true)

        const submitBtn = confirmDialog.find('[data-tabula-history-confirm-submit]')
        expect((submitBtn.element as HTMLButtonElement).disabled).toBe(true)

        // Too short reason keeps button disabled
        await confirmDialog.find('[data-tabula-history-reason-input]').setValue('short')
        expect((submitBtn.element as HTMLButtonElement).disabled).toBe(true)

        // Pressing Escape while confirm dialog is open closes ONLY the confirm dialog (drawer stays open)
        await confirmDialog.trigger('keydown', { key: 'Escape' })
        expect(wrapper.find('[data-tabula-history-confirm-dialog]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-history-drawer]').exists()).toBe(true)

        // Re-open, fill valid reason + ticket, and submit 202 approval response
        await wrapper.find('[data-tabula-history-revert-field="discount_bps"]').trigger('click')
        await wrapper.find('[data-tabula-history-reason-input]').setValue('Approved rollback to 5%')
        await wrapper.find('[data-tabula-history-ticket-input]').setValue('FIN-1001')
        await wrapper.find('[data-tabula-history-confirm-submit]').trigger('click')
        await flushPromises()

        const revertCall = mockHttp.calls.find((c) => c.method === 'POST')
        expect(revertCall?.idempotencyKey).toBeTruthy()
        expect(revertCall?.body).toEqual({
            entry_id: '01JENTRY_01',
            mode: 'field',
            field: 'discount_bps',
            target: 'before',
            version: 'v1',
            reason: 'Approved rollback to 5%',
            ticket_id: 'FIN-1001',
        })
        expect(wrapper.find('[data-tabula-history-confirm-dialog]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-history-notice]').text()).toContain('Revert queued for approval.')
        expect(wrapper.find('[data-tabula-history-live]').text()).toContain('Revert queued for approval.')

        // Trigger 409 Conflict on second attempt -> conflict banner displayed and drawer still open
        nextRevertOutcome = '409'
        await wrapper.find('[data-tabula-history-revert-field="discount_bps"]').trigger('click')
        await wrapper.find('[data-tabula-history-reason-input]').setValue('Second concurrent revert')
        await wrapper.find('[data-tabula-history-confirm-submit]').trigger('click')
        await flushPromises()

        expect(wrapper.find('[data-tabula-history-conflict-banner]').text()).toContain(
            'Stale row version detected.',
        )

        // Escape when confirm dialog is closed closes the outer drawer
        await wrapper.find('[data-tabula-history-drawer]').trigger('keydown', { key: 'Escape' })
        expect(wrapper.find('[data-tabula-history-drawer]').exists()).toBe(false)

        wrapper.unmount()
        scope.stop()
    })

    it('exposes row actions menu & context menu triggers cleanly, and lazily loads RowDetail::changeHistory() only when selected', async () => {
        const transport = createMockTransport()
        const mockHttp = createRoutingHttpClient((req) => {
            if (req.url.includes('/history')) {
                return {
                    status: 200,
                    headers: {},
                    data: makeListResponse({
                        entries: [makeEntry({ id: '01JENTRY_LAZY' })],
                    }),
                }
            }
            return { status: 200, headers: {}, data: {} }
        })

        // Queue RowDetail containing a 'tabs' section with Overview first and Change History second
        transport.enqueueRowDetailsResponse({
            row_key: 'ord_1',
            heading: 'Order #ORD-2041',
            sections: [
                {
                    key: 'tabs_main',
                    type: 'tabs',
                    data: {
                        tabs: [
                            {
                                key: 'overview',
                                label: 'Overview',
                                sections: [
                                    {
                                        key: 'kv',
                                        type: 'key_value',
                                        data: { Customer: 'Acme Corp' },
                                    },
                                ],
                            },
                            {
                                key: 'history',
                                label: 'Audit Trail',
                                sections: [
                                    {
                                        key: 'audit_panel',
                                        title: 'Audit Trail',
                                        type: 'change_history',
                                        data: {
                                            per_page: 15,
                                            show_point_in_time_diff: true,
                                            lazy: true,
                                        },
                                    },
                                ],
                            },
                        ],
                    },
                },
            ],
            actions: [],
        } satisfies RowDetailPayload)

        const payload = createTablePayload({
            schema: {
                capabilities: {
                    row_expanding: true,
                    context_menu: true,
                    change_history: true,
                },
                row_component: {
                    name: 'tabula:row-detail',
                    props: {},
                    interactions: [],
                    presentation: 'inline',
                    allow_multiple: false,
                    mode: 'lazy',
                },
                row_actions_menu: {
                    enabled: true,
                    label: 'Actions',
                    trigger_style: 'ellipsis',
                },
                change_history: makeHistoryConfig({
                    show_in_row_actions_menu: true,
                    show_in_context_menu: true,
                }),
            },
            endpoints: {
                row_details: '/tabula/orders/row/{rowKey}/details',
                row_history: '/tabula/orders/row/{rowKey}/history',
                row_history_snapshot: '/tabula/orders/row/{rowKey}/history/snapshot',
                row_history_revert: '/tabula/orders/row/{rowKey}/history/revert',
            },
            columns: [createColumnSchema({ key: 'discount_bps', label: 'Discount' })],
            rows: [createTableRow({ _key: 'ord_1', _version: 'v1', cells: { discount_bps: 1500 } })],
        })

        const wrapper = mount(DataTable, {
            props: {
                initial: payload,
                transport,
                options: { httpClient: mockHttp.client, syncUrl: false },
            },
        })

        await flushPromises()

        // 0 history fetches on initial mount!
        expect(mockHttp.calls.filter((c) => c.url.includes('/history'))).toHaveLength(0)

        // 1. Expand row -> Overview tab active -> still 0 /history requests!
        await wrapper.find('[data-tabula-expand-btn="ord_1"]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find('[data-tabula-expanded-row="ord_1"]').text()).toContain('Acme Corp')
        expect(mockHttp.calls.filter((c) => c.url.includes('/history'))).toHaveLength(0)

        // 2. Click Audit Trail tab -> lazy TableChangeHistoryPanel mounts & fetches per_page=15!
        await wrapper.find('[data-tabula-detail-tab="history"]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const historyCallsAfterTab = mockHttp.calls.filter((c) => c.url.includes('/history'))
        expect(historyCallsAfterTab).toHaveLength(1)
        expect(historyCallsAfterTab[0]?.url).toBe('/tabula/orders/row/ord_1/history?per_page=15')
        expect(wrapper.find('[data-tabula-history-entry="01JENTRY_LAZY"]').exists()).toBe(true)

        // 3. Row actions menu renders trigger even with row_actions: [] and opens history drawer
        await wrapper.find('[data-tabula-row-actions-menu="ord_1"]').trigger('click')
        const rowHistoryMenuBtn = wrapper.find('[data-tabula-row-history="true"]')
        expect(rowHistoryMenuBtn.exists()).toBe(true)

        await rowHistoryMenuBtn.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find('[data-tabula-history-drawer]').exists()).toBe(true)
        await wrapper.find('[data-tabula-history-drawer-close]').trigger('click')
        expect(wrapper.find('[data-tabula-history-drawer]').exists()).toBe(false)

        // 4. Context menu exposes "View history" and opens drawer on click
        await wrapper.find('[data-tabula-row="ord_1"]').trigger('contextmenu', {
            clientX: 40,
            clientY: 60,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        const ctxItem = wrapper.find('[data-tabula-context-item="change_history"]')
        expect(ctxItem.exists()).toBe(true)
        await ctxItem.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find('[data-tabula-history-drawer]').exists()).toBe(true)
        wrapper.unmount()

        // 5. Respects show_in_row_actions_menu: false & show_in_context_menu: false
        const hiddenPayload = createTablePayload({
            schema: {
                capabilities: {
                    context_menu: true,
                    change_history: true,
                },
                change_history: makeHistoryConfig({
                    show_in_row_actions_menu: false,
                    show_in_context_menu: false,
                }),
            },
            endpoints: {
                row_history: '/tabula/orders/row/{rowKey}/history',
            },
            columns: [createColumnSchema({ key: 'discount_bps', label: 'Discount' })],
            rows: [createTableRow({ _key: 'ord_1', cells: { discount_bps: 1500 } })],
        })
        const hiddenWrapper = mount(DataTable, {
            props: {
                initial: hiddenPayload,
                transport: createMockTransport(),
                options: { httpClient: mockHttp.client, syncUrl: false },
            },
        })
        await flushPromises()
        expect(hiddenWrapper.find('[data-tabula-row-history="true"]').exists()).toBe(false)
        await hiddenWrapper.find('[data-tabula-row="ord_1"]').trigger('contextmenu', {
            clientX: 40,
            clientY: 60,
        })
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(hiddenWrapper.find('[data-tabula-context-item="change_history"]').exists()).toBe(false)
        hiddenWrapper.unmount()
    })

    it('renders inline row history action on desktop grid without dropdown menu and on TableMobileCards', async () => {
        const mockHttp = createRoutingHttpClient(() => ({
            status: 200,
            headers: {},
            data: makeListResponse(),
        }))

        const inlinePayload = createTablePayload({
            schema: {
                capabilities: { change_history: true },
                change_history: makeHistoryConfig({ show_in_row_actions_menu: true }),
            },
            endpoints: {
                row_history: '/tabula/orders/row/{rowKey}/history',
            },
            columns: [createColumnSchema({ key: 'discount_bps', label: 'Discount' })],
            rows: [createTableRow({ _key: 'ord_1', cells: { discount_bps: 1500 } })],
        })

        const inlineWrapper = mount(DataTable, {
            props: {
                initial: inlinePayload,
                transport: createMockTransport(),
                options: { httpClient: mockHttp.client, syncUrl: false },
            },
        })
        await flushPromises()

        const inlineHistoryBtn = inlineWrapper.find('[data-tabula-row-history="true"]')
        expect(inlineHistoryBtn.exists()).toBe(true)
        await inlineHistoryBtn.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(inlineWrapper.find('[data-tabula-history-drawer]').exists()).toBe(true)
        inlineWrapper.unmount()

        // Mobile cards mode (`window.matchMedia` defaults to false in happy-dom unless mocked, Wait: check detailsTabsAndAdvanced!)
        const mobilePayload = createTablePayload({
            schema: {
                capabilities: { change_history: true },
                mobile_layout: { mode: 'cards', breakpoint: 'md' },
                change_history: makeHistoryConfig({ show_in_row_actions_menu: true }),
            },
            endpoints: {
                row_history: '/tabula/orders/row/{rowKey}/history',
            },
            columns: [createColumnSchema({ key: 'discount_bps', label: 'Discount' })],
            rows: [createTableRow({ _key: 'ord_1', cells: { discount_bps: 1500 } })],
        })

        const originalMatchMedia = window.matchMedia
        window.matchMedia = vi.fn().mockImplementation((query: string) => ({
            matches: true,
            media: query,
            onchange: null,
            addListener: vi.fn(),
            removeListener: vi.fn(),
            addEventListener: vi.fn(),
            removeEventListener: vi.fn(),
            dispatchEvent: vi.fn(),
        }))

        try {
            const mobileWrapper = mount(DataTable, {
                props: {
                    initial: mobilePayload,
                    transport: createMockTransport(),
                    options: { httpClient: mockHttp.client, syncUrl: false },
                },
            })
            await vi.dynamicImportSettled()
            await flushPromises()

            expect(mobileWrapper.find('[data-tabula-mobile-cards]').exists()).toBe(true)
            const mobileHistoryBtn = mobileWrapper.find('[data-tabula-row-history="true"]')
            expect(mobileHistoryBtn.exists()).toBe(true)
            await mobileHistoryBtn.trigger('click')
            await vi.dynamicImportSettled()
            await flushPromises()
            expect(mobileWrapper.find('[data-tabula-history-drawer]').exists()).toBe(true)
            mobileWrapper.unmount()
        } finally {
            window.matchMedia = originalMatchMedia
        }
    })

    it('reconstructs snapshot diff before confirming entry restore when diff is enabled, blocks truncated restores, and omits fields when diff is disabled', async () => {
        const createdEntry = makeEntry({
            id: '01JENTRY_CREATED',
            event: 'created',
            changes: [
                {
                    field: 'tax_id',
                    label: 'Tax ID',
                    old_value: null,
                    new_value: null,
                    old_display: null,
                    new_display: null,
                    redacted: true,
                    redacted_label: 'Changed (redacted)',
                    revertible: false,
                },
            ],
            can_restore_snapshot: true,
        })

        let snapshotTruncated = false
        const mockHttp = createRoutingHttpClient((req) => {
            if (req.url.includes('/history/snapshot')) {
                return {
                    status: 200,
                    headers: {},
                    data: makeSnapshotResponse({
                        target_entry_id: '01JENTRY_CREATED',
                        truncated: snapshotTruncated,
                        can_restore_snapshot: !snapshotTruncated,
                        walked_entries: snapshotTruncated ? 500 : 3,
                        fields: [
                            {
                                field: 'discount_bps',
                                label: 'Discount',
                                snapshot_value: 500,
                                snapshot_display: '5.00%',
                                compare_value: 1500,
                                compare_display: '15.00%',
                                changed: true,
                                redacted: false,
                                redacted_label: null,
                                revertible: true,
                                reconstructed: !snapshotTruncated,
                            },
                            {
                                field: 'status',
                                label: 'Status',
                                snapshot_value: 'open',
                                snapshot_display: 'Open',
                                compare_value: 'closed',
                                compare_display: 'Closed',
                                changed: true,
                                redacted: false,
                                redacted_label: null,
                                revertible: true,
                                reconstructed: !snapshotTruncated,
                            },
                        ],
                    }),
                }
            }
            if (req.method === 'POST' && req.url.endsWith('/history/revert')) {
                return {
                    status: 200,
                    headers: {},
                    data: {
                        status: 'reverted',
                        message: 'Restored row fields from selected revision.',
                        row: createTableRow({ _key: 'ord_1', _version: 'v2', cells: { discount_bps: 500 } }),
                        entry: makeEntry({ id: '01JENTRY_RESTORED', event: 'restore_snapshot' }),
                    } satisfies ChangeHistoryRevertResponse,
                }
            }
            return {
                status: 200,
                headers: {},
                data: makeListResponse({ entries: [createdEntry] }),
            }
        })

        // 1. With point_in_time_diff enabled: loads reconstructed snapshot diff (capturing later edits!)
        const diffPayload = createTablePayload({
            schema: {
                capabilities: { change_history: true },
                change_history: makeHistoryConfig({
                    point_in_time_diff: true,
                    require_revert_reason: false,
                    revert_uses_approval: false,
                }),
            },
            endpoints: {
                row_history: '/tabula/orders/row/{rowKey}/history',
                row_history_snapshot: '/tabula/orders/row/{rowKey}/history/snapshot',
                row_history_revert: '/tabula/orders/row/{rowKey}/history/revert',
            },
            rows: [createTableRow({ _key: 'ord_1', _version: 'v1', cells: { discount_bps: 1500 } })],
        })

        const scope1 = effectScope()
        const table1 = scope1.run(() =>
            useServerTable(diffPayload, {
                transport: createMockTransport(),
                httpClient: mockHttp.client,
                syncUrl: false,
            }),
        )!

        const wrapper1 = mount(TableChangeHistoryDrawer, { props: { table: table1 } })
        await table1.changeHistory.openDrawer('ord_1')
        await vi.dynamicImportSettled()
        await flushPromises()

        // Truncated snapshot prevents opening confirm dialog and disables entry restore button fail-closed
        snapshotTruncated = true
        await wrapper1.find('[data-tabula-history-restore-snapshot="01JENTRY_CREATED"]').trigger('click')
        await flushPromises()

        expect(wrapper1.find('[data-tabula-history-snapshot-truncated]').exists()).toBe(true)
        expect(wrapper1.find('[data-tabula-history-confirm-dialog]').exists()).toBe(false)
        expect(
            (
                wrapper1.find('[data-tabula-history-restore-snapshot="01JENTRY_CREATED"]')
                    .element as HTMLButtonElement
            ).disabled,
        ).toBe(true)

        // Reset activeSnapshot and try non-truncated reconstruction: opens confirm dialog with reconstructed fields
        table1.changeHistory.clearPointInTimeDiff()
        snapshotTruncated = false
        await flushPromises()

        await wrapper1.find('[data-tabula-history-restore-snapshot="01JENTRY_CREATED"]').trigger('click')
        await flushPromises()

        const confirm1 = wrapper1.find('[data-tabula-history-confirm-dialog]')
        expect(confirm1.exists()).toBe(true)
        const submit1 = confirm1.find('[data-tabula-history-confirm-submit]')
        expect((submit1.element as HTMLButtonElement).disabled).toBe(false)

        await submit1.trigger('click')
        await flushPromises()

        const revertReq1 = mockHttp.calls.filter((c) => c.method === 'POST').at(-1)
        expect(revertReq1?.body).toEqual({
            entry_id: '01JENTRY_CREATED',
            mode: 'snapshot',
            fields: ['discount_bps', 'status'],
            version: 'v1',
        })
        wrapper1.unmount()
        scope1.stop()

        // 2. With point_in_time_diff disabled: omits fields so backend restores all changed revertible fields
        mockHttp.calls.length = 0
        const noDiffPayload = createTablePayload({
            schema: {
                capabilities: { change_history: true },
                change_history: makeHistoryConfig({
                    point_in_time_diff: false,
                    require_revert_reason: false,
                    revert_uses_approval: false,
                }),
            },
            endpoints: {
                row_history: '/tabula/orders/row/{rowKey}/history',
                row_history_snapshot: null,
                row_history_revert: '/tabula/orders/row/{rowKey}/history/revert',
            },
            rows: [createTableRow({ _key: 'ord_1', _version: 'v1', cells: { discount_bps: 1500 } })],
        })

        const scope2 = effectScope()
        const table2 = scope2.run(() =>
            useServerTable(noDiffPayload, {
                transport: createMockTransport(),
                httpClient: mockHttp.client,
                syncUrl: false,
            }),
        )!

        const wrapper2 = mount(TableChangeHistoryDrawer, { props: { table: table2 } })
        await table2.changeHistory.openDrawer('ord_1')
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper2.find('[data-tabula-history-restore-snapshot="01JENTRY_CREATED"]').trigger('click')
        await flushPromises()

        const confirm2 = wrapper2.find('[data-tabula-history-confirm-dialog]')
        expect(confirm2.exists()).toBe(true)
        const submit2 = confirm2.find('[data-tabula-history-confirm-submit]')
        expect((submit2.element as HTMLButtonElement).disabled).toBe(false)

        await submit2.trigger('click')
        await flushPromises()

        const revertReq2 = mockHttp.calls.filter((c) => c.method === 'POST').at(-1)
        expect(revertReq2?.body).toEqual({
            entry_id: '01JENTRY_CREATED',
            mode: 'snapshot',
            version: 'v1',
        })
        wrapper2.unmount()
        scope2.stop()
    })

    it('keeps focus inside the open modal drawer when snapshot restore unmounts the trigger button', async () => {
        const mockHttp = createRoutingHttpClient((req) => {
            if (req.url.includes('/history/snapshot')) {
                return {
                    status: 200,
                    headers: {},
                    data: makeSnapshotResponse(),
                }
            }
            if (req.method === 'POST' && req.url.endsWith('/history/revert')) {
                return {
                    status: 200,
                    headers: {},
                    data: {
                        status: 'reverted',
                        message: 'Restored row fields from selected revision.',
                        row: createTableRow({ _key: 'ord_1', _version: 'v2', cells: { discount_bps: 500 } }),
                        entry: makeEntry({ id: '01JENTRY_REV_SNAP', event: 'restore_snapshot' }),
                    } satisfies ChangeHistoryRevertResponse,
                }
            }
            return {
                status: 200,
                headers: {},
                data: makeListResponse(),
            }
        })

        const payload = createTablePayload({
            schema: {
                capabilities: { change_history: true },
                change_history: makeHistoryConfig({
                    require_revert_reason: false,
                    revert_uses_approval: false,
                }),
            },
            endpoints: {
                row_history: '/tabula/orders/row/{rowKey}/history',
                row_history_snapshot: '/tabula/orders/row/{rowKey}/history/snapshot',
                row_history_revert: '/tabula/orders/row/{rowKey}/history/revert',
            },
            rows: [createTableRow({ _key: 'ord_1', _version: 'v1', cells: { discount_bps: 1500 } })],
        })

        const scope = effectScope()
        const table = scope.run(() =>
            useServerTable(payload, {
                transport: createMockTransport(),
                httpClient: mockHttp.client,
                syncUrl: false,
            }),
        )!

        const wrapper = mount(TableChangeHistoryDrawer, {
            props: { table },
            attachTo: document.body,
        })

        try {
            await table.changeHistory.openDrawer('ord_1')
            await vi.dynamicImportSettled()
            await flushPromises()

            // First check connected trigger keeps focus on Cancel/Escape
            const fieldRevertBtn = wrapper.find('[data-tabula-history-revert-field="discount_bps"]')
            ;(fieldRevertBtn.element as HTMLElement).focus()
            await fieldRevertBtn.trigger('click')
            await flushPromises()

            expect(wrapper.find('[data-tabula-history-confirm-dialog]').exists()).toBe(true)
            await wrapper.find('[data-tabula-history-confirm-dialog]').trigger('keydown', { key: 'Escape' })
            await flushPromises()
            expect(document.activeElement).toBe(fieldRevertBtn.element)

            // Now trigger snapshot restore from inside the snapshot diff section (which unmounts on 200 OK!)
            await wrapper.find('[data-tabula-history-compare="01JENTRY_01"]').trigger('click')
            await flushPromises()

            const snapshotRestoreBtn = wrapper.find('[data-tabula-history-snapshot-restore-btn]')
            ;(snapshotRestoreBtn.element as HTMLElement).focus()
            await snapshotRestoreBtn.trigger('click')
            await flushPromises()

            await wrapper.find('[data-tabula-history-confirm-submit]').trigger('click')
            await flushPromises()

            expect(wrapper.find('[data-tabula-history-confirm-dialog]').exists()).toBe(false)
            expect(wrapper.find('[data-tabula-history-snapshot-diff]').exists()).toBe(false)
            expect(wrapper.find('[data-tabula-history-drawer]').exists()).toBe(true)

            const drawerDialog = wrapper.find('[data-tabula-history-drawer] [role="dialog"]').element
            const panelEl = wrapper.find('[data-tabula-history-panel]').element
            expect(document.activeElement).not.toBe(document.body)
            expect(document.activeElement).not.toBeNull()
            expect((document.activeElement as Element).isConnected).toBe(true)
            expect(drawerDialog.contains(document.activeElement)).toBe(true)
            expect(panelEl.contains(document.activeElement)).toBe(true)
        } finally {
            wrapper.unmount()
            scope.stop()
        }
    })

    it('meets WCAG 2.2 AA target sizes, focus-visible styling, i18n labels, and distinguishing aria-labels across banners, retry, dialog close, and entry actions', async () => {
        let shouldFailInitialLoad = true
        let revertOutcome: '200' | '409' | '423' = '200'

        const entry1 = makeEntry({
            id: '01JENTRY_01',
            occurred_at: '2026-12-09T14:22:10Z',
            actor: { id: '42', label: 'Sarah Chen' },
        })
        const entry2 = makeEntry({
            id: '01JENTRY_02',
            occurred_at: '2026-12-08T10:15:00Z',
            actor: { id: '99', label: 'Jordan Lee' },
            changes: [
                {
                    field: 'discount_bps',
                    label: 'Discount',
                    old_value: 250,
                    new_value: 500,
                    old_display: '2.50%',
                    new_display: '5.00%',
                    redacted: false,
                    redacted_label: null,
                    revertible: true,
                },
            ],
        })
        const entry3NoActorLabel = makeEntry({
            id: '01JENTRY_03',
            occurred_at: '2026-12-07T08:00:00Z',
            actor: { id: '0', label: '' },
            changes: [
                {
                    field: 'discount_bps',
                    label: 'Discount',
                    old_value: 0,
                    new_value: 250,
                    old_display: '0.00%',
                    new_display: '2.50%',
                    redacted: false,
                    redacted_label: null,
                    revertible: true,
                },
            ],
        })

        const mockHttp = createRoutingHttpClient((req) => {
            if (req.method === 'GET' && req.url.includes('/history')) {
                if (shouldFailInitialLoad) {
                    throw new Error('History endpoint unavailable')
                }
                return {
                    status: 200,
                    headers: {},
                    data: makeListResponse({
                        entries: [entry1, entry2, entry3NoActorLabel],
                    }),
                }
            }
            if (req.method === 'POST' && req.url.endsWith('/history/revert')) {
                if (revertOutcome === '409') {
                    throw new TableHttpError({
                        message: 'Version conflict detected.',
                        status: 409,
                        code: 'version_conflict',
                        data: {
                            code: 'version_conflict',
                            row: createTableRow({ _key: 'ord_1', _version: 'v3', cells: { discount_bps: 1500 } }),
                        },
                    })
                }
                if (revertOutcome === '423') {
                    throw new TableHttpError({
                        message: 'Row is locked by another user.',
                        status: 423,
                        code: 'row_locked',
                        data: {
                            code: 'row_locked',
                            locked_by: {
                                user_id: 99,
                                name: 'Jordan Lee',
                                expires_at: '2026-12-09T15:00:00Z',
                            },
                        },
                    })
                }
                return {
                    status: 200,
                    headers: {},
                    data: {
                        status: 'reverted',
                        message: 'Discount reverted.',
                        row: createTableRow({ _key: 'ord_1', _version: 'v2', cells: { discount_bps: 500 } }),
                        entry: makeEntry({ id: '01JENTRY_REV', event: 'revert_field' }),
                    } satisfies ChangeHistoryRevertResponse,
                }
            }
            return { status: 200, headers: {}, data: makeListResponse() }
        })

        const payload = createTablePayload({
            schema: {
                capabilities: { change_history: true },
                change_history: makeHistoryConfig({
                    require_revert_reason: false,
                    revert_uses_approval: false,
                    point_in_time_diff: true,
                }),
                i18n: {
                    'errors.retry': 'Try again',
                },
            },
            endpoints: {
                row_history: '/tabula/orders/row/{rowKey}/history',
                row_history_snapshot: '/tabula/orders/row/{rowKey}/history/snapshot',
                row_history_revert: '/tabula/orders/row/{rowKey}/history/revert',
            },
            rows: [createTableRow({ _key: 'ord_1', _version: 'v1', cells: { discount_bps: 1500 } })],
        })

        const scope = effectScope()
        const table = scope.run(() =>
            useServerTable(payload, {
                transport: createMockTransport(),
                httpClient: mockHttp.client,
                syncUrl: false,
            }),
        )!

        const wrapper = mount(TableChangeHistoryDrawer, { props: { table } })

        // 1. Timeline error Retry button uses i18n t('errors.retry') and focus-visible outline classes
        await table.changeHistory.openDrawer('ord_1')
        await vi.dynamicImportSettled()
        await flushPromises()

        const alertBox = wrapper.find('[data-tabula-history-panel] [role="alert"]')
        expect(alertBox.exists()).toBe(true)
        const retryBtn = alertBox.find('button')
        expect(retryBtn.exists()).toBe(true)
        expect(retryBtn.text()).toBe('Try again')
        expect(retryBtn.classes()).toContain('focus-visible:outline-2')
        expect(retryBtn.classes()).toContain('focus-visible:outline-tabula-accent')

        // Click Retry -> loads timeline entries
        shouldFailInitialLoad = false
        await retryBtn.trigger('click')
        await flushPromises()

        // 2. Distinguishing aria-labels on per-field Revert, Compare with current, and Restore snapshot
        const revertBtns = wrapper.findAll('[data-tabula-history-revert-field="discount_bps"]')
        expect(revertBtns).toHaveLength(3)
        const revertLabels = revertBtns.map((btn) => btn.attributes('aria-label'))
        expect(revertLabels[0]).toMatch(/^Revert/)
        expect(revertLabels[0]).toContain('Discount')
        expect(revertLabels[0]).toContain('5.00%')
        expect(revertLabels[1]).toMatch(/^Revert/)
        expect(revertLabels[1]).toContain('2.50%')
        expect(new Set(revertLabels).size).toBe(3)

        const compareBtns = wrapper.findAll('[data-tabula-history-compare]')
        expect(compareBtns).toHaveLength(3)
        const compareLabels = compareBtns.map((btn) => btn.attributes('aria-label'))
        expect(compareLabels[0]).toMatch(/^Compare with current/)
        expect(compareLabels[0]).toContain('Sarah Chen')
        expect(compareLabels[1]).toMatch(/^Compare with current/)
        expect(compareLabels[1]).toContain('Jordan Lee')
        expect(compareLabels[2]).toMatch(/^Compare with current/)
        expect(compareLabels[2]).toContain('01JENTRY_03')
        expect(new Set(compareLabels).size).toBe(3)

        const restoreBtns = wrapper.findAll('[data-tabula-history-restore-snapshot]')
        expect(restoreBtns).toHaveLength(3)
        const restoreLabels = restoreBtns.map((btn) => btn.attributes('aria-label'))
        expect(restoreLabels[0]).toMatch(/^Restore snapshot/)
        expect(restoreLabels[0]).toContain('Sarah Chen')
        expect(restoreLabels[1]).toMatch(/^Restore snapshot/)
        expect(restoreLabels[1]).toContain('Jordan Lee')
        expect(restoreLabels[2]).toMatch(/^Restore snapshot/)
        expect(restoreLabels[2]).toContain('01JENTRY_03')
        expect(new Set(restoreLabels).size).toBe(3)

        // 3. Confirm dialog X button uses t('accessibility.close_modal') -> 'Close dialog'
        await revertBtns[0]!.trigger('click')
        const confirmDialog = wrapper.find('[data-tabula-history-confirm-dialog]')
        expect(confirmDialog.exists()).toBe(true)
        const confirmCloseBtn = confirmDialog.find('button[aria-label]')
        expect(confirmCloseBtn.attributes('aria-label')).toBe('Close dialog')

        // 4. Notice banner dismiss button (>= 28px target size & aria-label="Close")
        await wrapper.find('[data-tabula-history-confirm-submit]').trigger('click')
        await flushPromises()
        const noticeDismissBtn = wrapper.find('[data-tabula-history-notice] button')
        expect(noticeDismissBtn.exists()).toBe(true)
        expect(noticeDismissBtn.classes()).toContain('inline-flex')
        expect(noticeDismissBtn.classes()).toContain('min-h-7')
        expect(noticeDismissBtn.classes()).toContain('min-w-7')
        expect(noticeDismissBtn.attributes('aria-label')).toBe('Close')
        await noticeDismissBtn.trigger('click')
        expect(wrapper.find('[data-tabula-history-notice]').exists()).toBe(false)

        // 5. Conflict banner dismiss button (>= 28px target size & aria-label="Close")
        revertOutcome = '409'
        await wrapper.find('[data-tabula-history-revert-field="discount_bps"]').trigger('click')
        await wrapper.find('[data-tabula-history-confirm-submit]').trigger('click')
        await flushPromises()
        const conflictDismissBtn = wrapper.find('[data-tabula-history-conflict-banner] button')
        expect(conflictDismissBtn.exists()).toBe(true)
        expect(conflictDismissBtn.classes()).toContain('inline-flex')
        expect(conflictDismissBtn.classes()).toContain('min-h-7')
        expect(conflictDismissBtn.classes()).toContain('min-w-7')
        expect(conflictDismissBtn.attributes('aria-label')).toBe('Close')
        await conflictDismissBtn.trigger('click')
        expect(wrapper.find('[data-tabula-history-conflict-banner]').exists()).toBe(false)

        // 6. Locked banner dismiss button (>= 28px target size & aria-label="Close")
        revertOutcome = '423'
        await wrapper.find('[data-tabula-history-revert-field="discount_bps"]').trigger('click')
        await wrapper.find('[data-tabula-history-confirm-submit]').trigger('click')
        await flushPromises()
        const lockedDismissBtn = wrapper.find('[data-tabula-history-locked-banner] button')
        expect(lockedDismissBtn.exists()).toBe(true)
        expect(lockedDismissBtn.classes()).toContain('inline-flex')
        expect(lockedDismissBtn.classes()).toContain('min-h-7')
        expect(lockedDismissBtn.classes()).toContain('min-w-7')
        expect(lockedDismissBtn.attributes('aria-label')).toBe('Close')

        wrapper.unmount()
        scope.stop()
    })
})

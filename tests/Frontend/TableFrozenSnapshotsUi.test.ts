import { flushPromises, mount } from '@vue/test-utils'
import { nextTick } from 'vue'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import DataTable from '../../resources/js/components/DataTable.vue'
import {
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import type { TableFrozenSnapshotsSchema } from '../../resources/js/types/schema'
import type { TableHttpClient, TableHttpRequest, TableHttpResponse } from '../../resources/js/types/transport'
import type {
    FrozenSnapshotDiffResponse,
    FrozenSnapshotIntegrity,
    FrozenSnapshotSummary,
    FrozenSnapshotViewPayload,
} from '../../resources/js/types/wire'

vi.mock('virtual:tabula-env', () => ({
    hasTanStackQuery: false,
    createTanStackQueryTransport: undefined,
}))

interface MockHttpResult {
    status: number
    headers?: Headers | Record<string, string> | undefined
    data: unknown
}

function createMockHttpClient(
    responder: (config: TableHttpRequest) => Promise<MockHttpResult> | MockHttpResult,
) {
    const calls: TableHttpRequest[] = []
    const client: TableHttpClient = {
        async request<TResponse = unknown>(
            config: TableHttpRequest,
        ): Promise<TableHttpResponse<TResponse>> {
            calls.push(config)
            const res = await responder(config)
            return {
                status: res.status,
                headers: res.headers ?? {},
                data: res.data,
            } as TableHttpResponse<TResponse>
        },
    }
    return { client, calls }
}

function defaultFrozenConfig(
    overrides: Partial<TableFrozenSnapshotsSchema> = {},
): TableFrozenSnapshotsSchema {
    return {
        can_create: true,
        can_view: true,
        can_sign_off: true,
        can_delete: true,
        can_export: true,
        export_formats: ['csv', 'xlsx'],
        can_diff_live: true,
        require_period_label: true,
        require_attestation_note: true,
        sign_off_roles: ['controller', 'cfo'],
        required_sign_offs: 1,
        disallow_creator_sign_off: true,
        default_retention_days: 2555,
        is_permanently_locked: false,
        max_rows: 50000,
        ...overrides,
    }
}

function makeSnapshot(overrides: Partial<FrozenSnapshotSummary> = {}): FrozenSnapshotSummary {
    return {
        id: 'snap_1',
        table_name: 'ledger',
        period_label: 'Q3 2026 Close',
        description: 'Locked quarterly ledger',
        status: 'ready',
        frozen_at: '2026-09-30T23:59:59Z',
        row_count: 10,
        blob_size_bytes: 1024,
        compression: 'gzip',
        masked_mode: 'redacted',
        content_hash: '0123456789abcdef0123456789abcdef',
        signing_key_id: 'key_2026_01',
        signature_fingerprint: 'sig987654321',
        created_by_name: 'Alice Controller',
        required_sign_offs: 1,
        sign_offs: [],
        signed_off_at: null,
        is_permanently_locked: false,
        locked_until: null,
        is_locked: false,
        can_sign_off: true,
        can_delete: true,
        ...overrides,
    }
}

function makeArchiveViewPayload(
    snapshot: FrozenSnapshotSummary,
    integrity: FrozenSnapshotIntegrity = {
        status: 'verified',
        checked_at: '2026-10-01T00:05:00Z',
        reason: null,
    },
): FrozenSnapshotViewPayload {
    return {
        contract_version: 1,
        frozen_snapshot: snapshot,
        integrity,
        read_only: true,
        columns: [
            {
                key: 'invoice_no',
                label: 'Invoice #',
                component: 'tabula:text',
                align: 'left',
                sortable: true,
                masked: false,
            },
            {
                key: 'total',
                label: 'Total',
                component: 'tabula:number',
                align: 'right',
                sortable: true,
                masked: false,
            },
        ],
        data: [
            createTableRow({
                _key: 'frozen_r1',
                cells: { invoice_no: 'INV-FROZEN-100', total: 9500 },
            }),
        ],
        summaries: {},
        meta: {
            mode: 'offset',
            current_page: 1,
            per_page: 25,
            total: 1,
            total_is_estimate: false,
            total_capped: false,
            from: 1,
            to: 1,
            last_page: 1,
            next_cursor: null,
            prev_cursor: null,
            has_more: false,
            has_previous: false,
        },
    }
}

describe('FEAT-37 Frozen Snapshots UI & Lazy Modals', () => {
    beforeEach(() => {
        window.history.replaceState(null, '', '/')
    })

    afterEach(() => {
        vi.restoreAllMocks()
    })

    it('renders zero triggers, zero banners/modals, and zero HTTP calls when disabled', async () => {
        const transport = createMockTransport()
        const { client, calls } = createMockHttpClient(() => ({ status: 200, data: {} }))

        const payload = createTablePayload({
            schema: {
                name: 'ledger',
                capabilities: {
                    saved_views: true,
                    frozen_snapshots: false,
                },
            },
            endpoints: {
                frozen_snapshots: null,
            },
        })

        const wrapper = mount(DataTable, {
            props: {
                initial: payload,
                transport,
                options: { syncUrl: false, httpClient: client },
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find('[data-tabula-frozen-open]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-frozen-banner]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-frozen-modal]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-frozen-diff-modal]').exists()).toBe(false)
        expect(calls).toHaveLength(0)

        wrapper.unmount()
    })

    it('opens lazy modal, creates period close snapshot, enforces locked delete tooltip, escapes XSS, signs off, opens Archive Mode, exports, and opens live diff modal', async () => {
        const transport = createMockTransport()
        const lockedSnap = makeSnapshot({
            id: 'snap_locked',
            period_label: 'Q2 2026 Close <img src=x onerror="window.__xss=1">',
            status: 'signed_off',
            is_locked: true,
            is_permanently_locked: true,
            can_sign_off: false,
            can_delete: false,
            sign_offs: [
                {
                    id: 'so_q2',
                    signer_name: 'CFO <script>window.__xss_so=1</script>',
                    sign_off_role: 'cfo',
                    attestation_note: 'Approved',
                    signed_at: '2026-07-01T00:00:00Z',
                },
            ],
        })
        const unlockedSnap = makeSnapshot({
            id: 'snap_unlocked',
            period_label: 'Q3 2026 Draft',
            status: 'ready',
            is_locked: false,
            can_sign_off: true,
            can_delete: true,
        })

        let storeSnapshots: FrozenSnapshotSummary[] = [lockedSnap, unlockedSnap]
        let activeDiffFilter = 'all'

        if (typeof URL.createObjectURL !== 'function') {
            Object.defineProperty(URL, 'createObjectURL', {
                value: vi.fn(() => 'blob:mock-export'),
                configurable: true,
                writable: true,
            })
        }
        if (typeof URL.revokeObjectURL !== 'function') {
            Object.defineProperty(URL, 'revokeObjectURL', {
                value: vi.fn(),
                configurable: true,
                writable: true,
            })
        }
        const createObjectUrlSpy = vi.spyOn(URL, 'createObjectURL').mockReturnValue('blob:mock-export')
        vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => {})
        vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {})

        const { client, calls } = createMockHttpClient((config) => {
            if (config.method === 'GET' && config.url === '/tables/ledger/frozen-snapshots') {
                return {
                    status: 200,
                    data: {
                        data: storeSnapshots,
                        meta: { current_page: 1, per_page: 20, total: storeSnapshots.length, last_page: 1 },
                    },
                }
            }

            if (config.method === 'POST' && config.url === '/tables/ledger/frozen-snapshots') {
                const body = config.body as { period_label: string; description: string | null }
                const created = makeSnapshot({
                    id: 'snap_new',
                    period_label: body.period_label,
                    description: body.description,
                    status: 'ready',
                    can_sign_off: true,
                    can_delete: true,
                })
                storeSnapshots = [created, ...storeSnapshots]
                return {
                    status: 201,
                    data: {
                        snapshot: created,
                        integrity: { status: 'verified', checked_at: '2026-10-02T00:00:00Z', reason: null },
                    },
                }
            }

            if (config.method === 'POST' && config.url === '/tables/ledger/frozen-snapshots/snap_new/sign-off') {
                const body = config.body as { sign_off_role?: string; attestation_note?: string }
                const updated = makeSnapshot({
                    id: 'snap_new',
                    period_label: 'Oct 2026 Close',
                    status: 'signed_off',
                    can_sign_off: false,
                    sign_offs: [
                        {
                            id: 'so_new',
                            signer_name: 'Jane Controller',
                            sign_off_role: body.sign_off_role ?? null,
                            attestation_note: body.attestation_note ?? null,
                            signed_at: '2026-10-02T01:00:00Z',
                        },
                    ],
                })
                storeSnapshots = storeSnapshots.map((s) => (s.id === 'snap_new' ? updated : s))
                return {
                    status: 200,
                    data: {
                        snapshot: updated,
                        integrity: { status: 'verified', checked_at: '2026-10-02T01:00:00Z', reason: null },
                    },
                }
            }

            if (config.method === 'DELETE' && config.url === '/tables/ledger/frozen-snapshots/snap_unlocked') {
                storeSnapshots = storeSnapshots.filter((s) => s.id !== 'snap_unlocked')
                return { status: 200, data: { deleted: true, id: 'snap_unlocked' } }
            }

            if (config.method === 'GET' && config.url.startsWith('/tables/ledger/frozen-snapshots/snap_new/diff')) {
                const parsed = new URL(config.url, 'http://localhost')
                activeDiffFilter = parsed.searchParams.get('filter') ?? 'all'
                const diffPayload: FrozenSnapshotDiffResponse = {
                    snapshot_id: 'snap_new',
                    integrity: { status: 'verified', checked_at: '2026-10-02T01:05:00Z', reason: null },
                    frozen_row_count: 10,
                    live_row_count: 11,
                    added_count: 1,
                    removed_count: 0,
                    modified_count: 1,
                    unchanged_count: 9,
                    summary_deltas: {
                        total: [{ key: 'sum', label: 'Sum', frozen: 9500, live: 12000, delta: 2500, delta_percent: 26.3 }],
                    },
                    changes: [
                        {
                            type: 'modified',
                            row_ref: 'INV-100',
                            row_fp: 'fp_1',
                            frozen_cells: { total: 9500 },
                            live_cells: { total: 10500 },
                            changed_columns: [
                                { column: 'total', frozen: 9500, live: '<script>alert(1)</script>' },
                            ],
                        },
                        {
                            type: 'added',
                            row_ref: 'INV-101',
                            row_fp: 'fp_2',
                            frozen_cells: null,
                            live_cells: { invoice_no: 'INV-101', total: 1500 },
                            changed_columns: [],
                        },
                    ],
                    meta: {
                        mode: 'offset',
                        current_page: 1,
                        per_page: 25,
                        total: 2,
                        total_is_estimate: false,
                        total_capped: false,
                        from: 1,
                        to: 2,
                        last_page: 1,
                        next_cursor: null,
                        prev_cursor: null,
                        has_more: false,
                        has_previous: false,
                    },
                }
                return { status: 200, data: diffPayload }
            }

            if (config.method === 'GET' && config.url.startsWith('/tables/ledger/frozen-snapshots/snap_new')) {
                const target = storeSnapshots.find((s) => s.id === 'snap_new')!
                return { status: 200, data: makeArchiveViewPayload(target) }
            }

            if (config.method === 'POST' && config.url === '/tables/ledger/frozen-snapshots/snap_new/export') {
                return {
                    status: 200,
                    data: {
                        mode: 'download',
                        blob: new Blob(['csv'], { type: 'text/csv' }),
                        filename: 'snap_new.csv',
                    },
                }
            }

            return { status: 404, data: {} }
        })

        const payload = createTablePayload({
            schema: {
                name: 'ledger',
                capabilities: {
                    frozen_snapshots: true,
                    saved_views: false,
                },
            },
            columns: [
                createColumnSchema({ key: 'invoice_no', label: 'Invoice #', sortable: true }),
                createColumnSchema({ key: 'total', label: 'Total', sortable: true }),
            ],
            rows: [
                createTableRow({ _key: 'live_r1', cells: { invoice_no: 'INV-LIVE-1', total: 12000 } }),
            ],
            endpoints: {
                frozen_snapshots: '/tables/ledger/frozen-snapshots',
            },
        })
        payload.schema.frozen_snapshots = defaultFrozenConfig()

        const wrapper = mount(DataTable, {
            props: {
                initial: payload,
                transport,
                options: { syncUrl: false, httpClient: client },
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        // Views bar trigger exists; heavy modals do not
        const trigger = wrapper.find('[data-tabula-frozen-open]')
        expect(trigger.exists()).toBe(true)
        expect(wrapper.find('[data-tabula-frozen-modal]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-frozen-banner]').exists()).toBe(false)

        // Open Frozen Snapshots modal
        await trigger.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const modal = wrapper.find('[data-tabula-frozen-modal]')
        expect(modal.exists()).toBe(true)
        expect(modal.find('[role="dialog"]').attributes('aria-modal')).toBe('true')

        const archiveSearch = modal.find('[data-tabula-frozen-search]')
        const archiveSearchId = archiveSearch.attributes('id')
        expect(archiveSearchId).toBeTruthy()
        expect(archiveSearch.attributes('aria-label')).toBe('Search...')
        expect(modal.find(`label[for="${archiveSearchId}"]`).text()).toBe('Search...')

        const archiveStatusSelect = modal.find('[data-tabula-frozen-status-filter]')
        const archiveStatusId = archiveStatusSelect.attributes('id')
        expect(archiveStatusId).toBeTruthy()
        expect(archiveStatusSelect.attributes('aria-label')).toBe('Filter by status')
        expect(modal.find(`label[for="${archiveStatusId}"]`).text()).toBe('Filter by status')

        // XSS payload inside period_label / signer_name rendered strictly as text, not DOM elements
        expect(modal.find('img').exists()).toBe(false)
        expect(modal.find('script').exists()).toBe(false)
        expect(modal.text()).toContain('Q2 2026 Close <img src=x onerror="window.__xss=1">')

        // Locked snapshot has disabled Delete button with retention tooltip; unlocked snapshot Delete works
        const lockedDeleteBtn = modal.find('[data-tabula-frozen-delete="snap_locked"]')
        expect(lockedDeleteBtn.exists()).toBe(true)
        expect((lockedDeleteBtn.element as HTMLButtonElement).disabled).toBe(true)
        expect(lockedDeleteBtn.attributes('title')).toBe('Cannot delete while retention lock is active.')

        const unlockedDeleteBtn = modal.find('[data-tabula-frozen-delete="snap_unlocked"]')
        expect((unlockedDeleteBtn.element as HTMLButtonElement).disabled).toBe(false)
        await unlockedDeleteBtn.trigger('click')
        await flushPromises()
        expect(modal.find('[data-tabula-frozen-item="snap_unlocked"]').exists()).toBe(false)

        // Switch to Freeze Period tab & test client-side required period_label validation
        await modal.find('[data-tabula-frozen-tab="capture"]').trigger('click')
        await flushPromises()
        await modal.find('[data-tabula-frozen-capture-form]').trigger('submit')
        await flushPromises()
        expect(modal.find('[data-tabula-frozen-capture-error]').text()).toContain('Please enter a period label.')

        // Fill capture form and submit
        await modal.find('[data-tabula-frozen-period-label]').setValue('Oct 2026 Close')
        await modal.find('[data-tabula-frozen-description]').setValue('Month-end tie-out')
        await modal.find('[data-tabula-frozen-capture-form]').trigger('submit')
        await flushPromises()

        // Returns to list tab showing snap_new
        expect(modal.find('[data-tabula-frozen-item="snap_new"]').exists()).toBe(true)

        // Inline sign-off validation & submission
        await modal.find('[data-tabula-frozen-item-signoff="snap_new"]').trigger('click')
        await flushPromises()
        const signOffForm = modal.find('[data-tabula-frozen-signoff-form]')
        expect(signOffForm.exists()).toBe(true)

        await signOffForm.trigger('submit')
        await flushPromises()
        expect(signOffForm.text()).toContain('Please provide an attestation note.')

        await signOffForm.find('[data-tabula-frozen-signoff-role]').setValue('cfo')
        await signOffForm.find('[data-tabula-frozen-attestation-note]').setValue('Reconciled GL <script>bad()</script>')
        await signOffForm.trigger('submit')
        await flushPromises()

        expect(modal.find('[data-tabula-frozen-signoff-form]').exists()).toBe(false)
        expect(modal.find('[data-tabula-frozen-item="snap_new"] [data-tabula-frozen-status]').attributes('data-tabula-frozen-status')).toBe('signed_off')

        // Open Archive Mode from modal
        await modal.find('[data-tabula-frozen-open-archive="snap_new"]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find('[data-tabula-frozen-modal]').exists()).toBe(false)
        const banner = wrapper.find('[data-tabula-frozen-banner]')
        expect(banner.exists()).toBe(true)
        expect(banner.find('[data-tabula-frozen-integrity="verified"]').exists()).toBe(true)
        expect(wrapper.text()).toContain('INV-FROZEN-100')
        expect(wrapper.text()).not.toContain('INV-LIVE-1')

        // Export Frozen dropdown triggers POST export
        await banner.find('[data-tabula-frozen-export-btn]').trigger('click')
        await flushPromises()
        await banner.find('[data-tabula-frozen-export-format="csv"]').trigger('click')
        await flushPromises()
        expect(createObjectUrlSpy).toHaveBeenCalledTimes(1)
        expect(calls.some((c) => c.url === '/tables/ledger/frozen-snapshots/snap_new/export')).toBe(true)

        // Open Live Diff modal
        await banner.find('[data-tabula-frozen-diff-btn]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const diffModal = wrapper.find('[data-tabula-frozen-diff-modal]')
        expect(diffModal.exists()).toBe(true)
        expect(diffModal.find('[data-tabula-frozen-diff-summary-deltas]').exists()).toBe(true)
        expect(diffModal.find('[data-tabula-diff-count="added"]').text()).toBe('1')
        expect(diffModal.find('[data-tabula-diff-count="modified"]').text()).toBe('1')
        expect(diffModal.find('script').exists()).toBe(false)
        expect(diffModal.text()).toContain('<script>alert(1)</script>')

        await diffModal.find('[data-tabula-frozen-diff-filter="added"]').trigger('click')
        await flushPromises()
        expect(activeDiffFilter).toBe('added')
        expect(diffModal.find('[data-tabula-frozen-diff-row="INV-101"]').exists()).toBe(true)
        expect(diffModal.find('[data-tabula-frozen-diff-row="INV-100"]').exists()).toBe(false)

        await diffModal.find('[data-tabula-frozen-diff-close]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-frozen-diff-modal]').exists()).toBe(false)

        // Exit Archive Mode restores live grid cleanly
        await banner.find('[data-tabula-frozen-exit-btn]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-frozen-banner]').exists()).toBe(false)
        expect(wrapper.text()).toContain('INV-LIVE-1')

        wrapper.unmount()
    })

    it('renders tampered alert banner and disables sign-off, export, and diff actions when integrity is tampered or unverifiable', async () => {
        const transport = createMockTransport()
        const snap = makeSnapshot({ id: 'snap_bad', status: 'ready', can_sign_off: true })
        let currentStatus: 'tampered' | 'unverifiable' = 'tampered'

        const { client } = createMockHttpClient((config) => {
            if (config.method === 'GET' && config.url === '/tables/ledger/frozen-snapshots') {
                return {
                    status: 200,
                    data: {
                        data: [snap],
                        meta: { current_page: 1, per_page: 20, total: 1, last_page: 1 },
                    },
                }
            }
            if (config.method === 'GET' && config.url.startsWith('/tables/ledger/frozen-snapshots/snap_bad')) {
                return {
                    status: 200,
                    data: makeArchiveViewPayload(snap, {
                        status: currentStatus,
                        checked_at: '2026-10-03T00:00:00Z',
                        reason: currentStatus === 'tampered' ? 'Content digest mismatch' : 'Key retired',
                    }),
                }
            }
            return { status: 404, data: {} }
        })

        const payload = createTablePayload({
            schema: {
                name: 'ledger',
                capabilities: { frozen_snapshots: true },
            },
            columns: [createColumnSchema({ key: 'invoice_no', label: 'Invoice #' })],
            rows: [createTableRow({ _key: 'r1', cells: { invoice_no: 'LIVE' } })],
            endpoints: { frozen_snapshots: '/tables/ledger/frozen-snapshots' },
        })
        payload.schema.frozen_snapshots = defaultFrozenConfig()

        const wrapper = mount(DataTable, {
            props: {
                initial: payload,
                transport,
                options: { syncUrl: false, httpClient: client },
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-frozen-open]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-frozen-open-archive="snap_bad"]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const banner = wrapper.find('[data-tabula-frozen-banner]')
        const integrityBadge = banner.find('[data-tabula-frozen-integrity="tampered"]')
        expect(integrityBadge.exists()).toBe(true)
        expect(integrityBadge.attributes('role')).toBe('alert')
        expect(integrityBadge.text()).toContain('Content digest mismatch')

        expect((banner.find('[data-tabula-frozen-signoff-btn]').element as HTMLButtonElement).disabled).toBe(true)
        expect((banner.find('[data-tabula-frozen-export-btn]').element as HTMLButtonElement).disabled).toBe(true)
        expect((banner.find('[data-tabula-frozen-diff-btn]').element as HTMLButtonElement).disabled).toBe(true)
        expect((banner.find('[data-tabula-frozen-exit-btn]').element as HTMLButtonElement).disabled).toBe(false)

        // Verify unverifiable state as well
        currentStatus = 'unverifiable'
        await banner.find('[data-tabula-frozen-exit-btn]').trigger('click')
        await flushPromises()
        await wrapper.find('[data-tabula-frozen-open]').trigger('click')
        await flushPromises()
        await wrapper.find('[data-tabula-frozen-open-archive="snap_bad"]').trigger('click')
        await flushPromises()

        const unverifiableBadge = wrapper.find('[data-tabula-frozen-integrity="unverifiable"]')
        expect(unverifiableBadge.exists()).toBe(true)
        expect((wrapper.find('[data-tabula-frozen-export-btn]').element as HTMLButtonElement).disabled).toBe(true)

        wrapper.unmount()
    })

    it('opens directly to capture tab without fetching archives when can_view is false and can_create is true', async () => {
        const transport = createMockTransport()
        const { client, calls } = createMockHttpClient((config) => {
            if (config.method === 'POST' && config.url === '/tables/ledger/frozen-snapshots') {
                const body = config.body as { period_label: string; description: string | null }
                const created = makeSnapshot({
                    id: 'snap_blind',
                    period_label: body.period_label,
                    description: body.description,
                    status: 'ready',
                    can_sign_off: false,
                    can_delete: false,
                })
                return {
                    status: 201,
                    data: {
                        snapshot: created,
                        integrity: { status: 'verified', checked_at: '2026-11-01T00:00:00Z', reason: null },
                    },
                }
            }
            return { status: 403, data: { message: 'This action is unauthorized.' } }
        })

        const payload = createTablePayload({
            schema: {
                name: 'ledger',
                capabilities: {
                    frozen_snapshots: true,
                    saved_views: false,
                },
            },
            columns: [createColumnSchema({ key: 'invoice_no', label: 'Invoice #' })],
            rows: [createTableRow({ _key: 'r1', cells: { invoice_no: 'INV-1' } })],
            endpoints: {
                frozen_snapshots: '/tables/ledger/frozen-snapshots',
            },
        })
        payload.schema.frozen_snapshots = defaultFrozenConfig({
            can_create: true,
            can_view: false,
            can_sign_off: false,
            can_delete: false,
        })

        const wrapper = mount(DataTable, {
            props: {
                initial: payload,
                transport,
                options: { syncUrl: false, httpClient: client },
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-frozen-open]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const modal = wrapper.find('[data-tabula-frozen-modal]')
        expect(modal.exists()).toBe(true)
        expect(calls.filter((c) => c.method === 'GET')).toHaveLength(0)
        expect(modal.find('[data-tabula-frozen-error]').exists()).toBe(false)
        expect(modal.find('[data-tabula-frozen-tab="list"]').exists()).toBe(false)
        expect(modal.find('[data-tabula-frozen-search]').exists()).toBe(false)
        expect(modal.find('[data-tabula-frozen-tab="capture"]').attributes('aria-selected')).toBe('true')
        expect(modal.find('[data-tabula-frozen-capture-form]').exists()).toBe(true)

        await modal.find('[data-tabula-frozen-period-label]').setValue('Nov 2026 Close')
        await modal.find('[data-tabula-frozen-capture-form]').trigger('submit')
        await flushPromises()

        expect(calls.filter((c) => c.method === 'POST')).toHaveLength(1)
        expect(calls.filter((c) => c.method === 'GET')).toHaveLength(0)
        expect(modal.find('[data-tabula-frozen-error]').exists()).toBe(false)
        expect(modal.find('[data-tabula-frozen-capture-form]').exists()).toBe(true)
        expect(modal.find('[data-tabula-frozen-capture-progress]').text()).toContain(
            'Frozen snapshot captured and sealed.',
        )
        expect((modal.find('[data-tabula-frozen-period-label]').element as HTMLInputElement).value).toBe('')

        // Cancel on capture-only form closes the modal instead of switching to a hidden list tab
        await modal.find('[data-tabula-frozen-capture-form] button[type="button"]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-frozen-modal]').exists()).toBe(false)

        // Re-opening resets stale completion banner and still avoids GET /frozen-snapshots
        await wrapper.find('[data-tabula-frozen-open]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-frozen-capture-progress]').exists()).toBe(false)
        expect(calls.filter((c) => c.method === 'GET')).toHaveLength(0)

        wrapper.unmount()
    })

    it('hides Default, preset views, and saved views during Archive Mode while keeping frozen trigger visible and closing open view modal', async () => {
        const transport = createMockTransport()
        const snap = makeSnapshot({ id: 'snap_views', status: 'ready' })

        const { client } = createMockHttpClient((config) => {
            if (config.method === 'GET' && config.url === '/tables/ledger/frozen-snapshots') {
                return {
                    status: 200,
                    data: {
                        data: [snap],
                        meta: { current_page: 1, per_page: 20, total: 1, last_page: 1 },
                    },
                }
            }
            if (config.method === 'GET' && config.url.startsWith('/tables/ledger/frozen-snapshots/snap_views')) {
                return { status: 200, data: makeArchiveViewPayload(snap) }
            }
            return { status: 404, data: {} }
        })

        const baseViewState = {
            filters: {},
            search: '',
            sort: [],
            per_page: 25,
            tab: null,
            filter_presets: [],
            group_by: null,
            mode: 'table',
        }

        const payload = createTablePayload({
            schema: {
                name: 'ledger',
                capabilities: {
                    frozen_snapshots: true,
                    saved_views: true,
                },
            },
            columns: [createColumnSchema({ key: 'invoice_no', label: 'Invoice #' })],
            rows: [createTableRow({ _key: 'r1', cells: { invoice_no: 'INV-LIVE' } })],
            dynamic: {
                views: [
                    {
                        id: 'preset_open',
                        name: 'Open Ledger',
                        group: null,
                        is_preset: true,
                        is_shared: true,
                        is_locked: false,
                        is_pinned: false,
                        is_default: false,
                        can_edit: false,
                        state: baseViewState,
                    },
                    {
                        id: 'saved_my',
                        name: 'My Q3 View',
                        group: 'Finance',
                        is_preset: false,
                        is_shared: false,
                        is_locked: false,
                        is_pinned: false,
                        is_default: false,
                        can_edit: true,
                        state: baseViewState,
                    },
                ],
            },
            endpoints: {
                frozen_snapshots: '/tables/ledger/frozen-snapshots',
                set: '/tables/ledger/set',
            },
        })
        payload.schema.frozen_snapshots = defaultFrozenConfig()

        const wrapper = mount(DataTable, {
            props: {
                initial: payload,
                transport,
                options: { syncUrl: false, httpClient: client },
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        // Live mode shows Default, preset, and saved view controls
        expect(wrapper.find('[data-tabula-view-reset]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-view="preset_open"]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-view="saved_my"]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-view-edit="saved_my"]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-view-delete="saved_my"]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-frozen-open]').exists()).toBe(true)

        // Open Save View modal before entering Archive Mode
        await wrapper.find('[data-tabula-save-view-btn]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-views-modal]').exists()).toBe(true)

        // Open Frozen Snapshots modal and enter Archive Mode
        await wrapper.find('[data-tabula-frozen-open]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        await wrapper.find('[data-tabula-frozen-open-archive="snap_views"]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        // Views controls & open view modal must be hidden; frozen trigger stays visible and pressed
        expect(wrapper.find('[data-tabula-views-modal]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-view-reset]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-view="preset_open"]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-view="saved_my"]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-view-edit="saved_my"]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-view-delete="saved_my"]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-views-bar]').text()).not.toContain('Views:')

        const frozenTrigger = wrapper.find('[data-tabula-frozen-open]')
        expect(frozenTrigger.exists()).toBe(true)
        expect(frozenTrigger.attributes('aria-pressed')).toBe('true')

        // Exiting Archive Mode restores live views
        await wrapper.find('[data-tabula-frozen-exit-btn]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-view-reset]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-view="preset_open"]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-view="saved_my"]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-view-edit="saved_my"]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-view-delete="saved_my"]').exists()).toBe(true)

        wrapper.unmount()
    })

    it('supports WCAG 2.1.1 export menu keyboard navigation with Escape focus restoration and omits menu ARIA for single-format export', async () => {
        if (typeof URL.createObjectURL !== 'function') {
            Object.defineProperty(URL, 'createObjectURL', {
                value: vi.fn(() => 'blob:mock-export'),
                configurable: true,
                writable: true,
            })
        }
        if (typeof URL.revokeObjectURL !== 'function') {
            Object.defineProperty(URL, 'revokeObjectURL', {
                value: vi.fn(),
                configurable: true,
                writable: true,
            })
        }
        vi.spyOn(URL, 'createObjectURL').mockReturnValue('blob:mock-export')
        vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => {})
        vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {})

        const transport = createMockTransport()
        const snap = makeSnapshot({ id: 'snap_kbd', status: 'ready' })
        const { client, calls } = createMockHttpClient((config) => {
            if (config.method === 'GET' && config.url === '/tables/ledger/frozen-snapshots') {
                return {
                    status: 200,
                    data: {
                        data: [snap],
                        meta: { current_page: 1, per_page: 20, total: 1, last_page: 1 },
                    },
                }
            }
            if (config.method === 'GET' && config.url.startsWith('/tables/ledger/frozen-snapshots/snap_kbd')) {
                return { status: 200, data: makeArchiveViewPayload(snap) }
            }
            if (config.method === 'POST' && config.url === '/tables/ledger/frozen-snapshots/snap_kbd/export') {
                return {
                    status: 200,
                    data: {
                        mode: 'download',
                        blob: new Blob(['csv'], { type: 'text/csv' }),
                        filename: 'snap_kbd.csv',
                    },
                }
            }
            return { status: 404, data: {} }
        })

        // Part A: Multi-format menu keyboard navigation
        const multiPayload = createTablePayload({
            schema: {
                name: 'ledger',
                capabilities: { frozen_snapshots: true },
            },
            columns: [createColumnSchema({ key: 'invoice_no', label: 'Invoice #' })],
            rows: [createTableRow({ _key: 'r1', cells: { invoice_no: 'INV-1' } })],
            endpoints: { frozen_snapshots: '/tables/ledger/frozen-snapshots' },
        })
        multiPayload.schema.frozen_snapshots = defaultFrozenConfig({
            export_formats: ['csv', 'xlsx', 'pdf'],
        })

        const wrapper = mount(DataTable, {
            props: {
                initial: multiPayload,
                transport,
                options: { syncUrl: false, httpClient: client },
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-frozen-open]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        await wrapper.find('[data-tabula-frozen-open-archive="snap_kbd"]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const exportBtn = wrapper.find('[data-tabula-frozen-export-btn]')
        expect(exportBtn.attributes('aria-haspopup')).toBe('menu')
        expect(exportBtn.attributes('aria-expanded')).toBe('false')

        // ArrowDown opens menu and focuses first format item
        ;(exportBtn.element as HTMLButtonElement).focus()
        await exportBtn.trigger('keydown', { key: 'ArrowDown' })
        await nextTick()
        await flushPromises()

        expect(exportBtn.attributes('aria-expanded')).toBe('true')
        const menu = wrapper.find('[data-tabula-frozen-export-menu]')
        expect(menu.exists()).toBe(true)

        const csvBtn = menu.find('[data-tabula-frozen-export-format="csv"]')
        const xlsxBtn = menu.find('[data-tabula-frozen-export-format="xlsx"]')
        const pdfBtn = menu.find('[data-tabula-frozen-export-format="pdf"]')
        expect(document.activeElement).toBe(csvBtn.element)

        await menu.trigger('keydown', { key: 'ArrowDown' })
        expect(document.activeElement).toBe(xlsxBtn.element)

        await menu.trigger('keydown', { key: 'End' })
        expect(document.activeElement).toBe(pdfBtn.element)

        await menu.trigger('keydown', { key: 'Home' })
        expect(document.activeElement).toBe(csvBtn.element)

        await menu.trigger('keydown', { key: 'ArrowUp' })
        expect(document.activeElement).toBe(pdfBtn.element)

        // Escape closes menu and restores focus to trigger button
        await menu.trigger('keydown', { key: 'Escape' })
        await nextTick()
        expect(wrapper.find('[data-tabula-frozen-export-menu]').exists()).toBe(false)
        expect(exportBtn.attributes('aria-expanded')).toBe('false')
        expect(document.activeElement).toBe(exportBtn.element)

        // ArrowUp on closed trigger opens menu and focuses last format item
        await exportBtn.trigger('keydown', { key: 'ArrowUp' })
        await nextTick()
        await flushPromises()
        expect(
            document.activeElement,
        ).toBe(wrapper.find('[data-tabula-frozen-export-format="pdf"]').element)

        wrapper.unmount()

        // Part B: Single-format omits aria-haspopup/aria-expanded and does not open menu
        const singlePayload = createTablePayload({
            schema: {
                name: 'ledger',
                capabilities: { frozen_snapshots: true },
            },
            columns: [createColumnSchema({ key: 'invoice_no', label: 'Invoice #' })],
            rows: [createTableRow({ _key: 'r1', cells: { invoice_no: 'INV-1' } })],
            endpoints: { frozen_snapshots: '/tables/ledger/frozen-snapshots' },
        })
        singlePayload.schema.frozen_snapshots = defaultFrozenConfig({
            export_formats: ['csv'],
        })

        const singleWrapper = mount(DataTable, {
            props: {
                initial: singlePayload,
                transport,
                options: { syncUrl: false, httpClient: client },
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await singleWrapper.find('[data-tabula-frozen-open]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        await singleWrapper.find('[data-tabula-frozen-open-archive="snap_kbd"]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const singleBtn = singleWrapper.find('[data-tabula-frozen-export-btn]')
        expect(singleBtn.attributes('aria-haspopup')).toBeUndefined()
        expect(singleBtn.attributes('aria-expanded')).toBeUndefined()

        await singleBtn.trigger('keydown', { key: 'ArrowDown' })
        await nextTick()
        expect(singleWrapper.find('[data-tabula-frozen-export-menu]').exists()).toBe(false)

        await singleBtn.trigger('click')
        await flushPromises()
        expect(
            calls.some(
                (c) =>
                    c.method === 'POST' &&
                    c.url === '/tables/ledger/frozen-snapshots/snap_kbd/export' &&
                    (c.body as { format?: string })?.format === 'csv',
            ),
        ).toBe(true)

        singleWrapper.unmount()
    })
})

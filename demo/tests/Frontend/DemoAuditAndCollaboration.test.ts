import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent } from 'vue'
import { TabulaPlugin, type TableInitialPayload, type TableRow } from '@tabula'
import {
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '@tabula/testing'
import AuditAndCollaborationPage from '@/Pages/Demo/AuditAndCollaboration.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import {
    DEMO_THEME_PRESETS,
    type DemoAuditCollaborationTelemetry,
    type DemoPersonaRole,
    type DemoSharedPageProps,
    type TabulaCellRecord,
} from '@/types/demo'
import type { AuditAndCollaborationOrdersTableCells } from '@/types/tabula'

type AuditCells = TabulaCellRecord<AuditAndCollaborationOrdersTableCells>

const inertiaMocks = vi.hoisted(() => ({
    page: {
        url: '/demo/audit-and-collaboration',
        props: {
            appName: 'Tabula Showcase',
            demoPersona: {
                role: 'admin' as DemoPersonaRole,
                name: 'Admin User',
                email: 'admin@tabula.test',
            },
        } as DemoSharedPageProps,
    },
    reload: vi.fn(),
}))

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({
        name: 'InertiaHeadStub',
        props: {
            title: {
                type: String,
                default: '',
            },
        },
        setup() {
            return () => null
        },
    }),
    usePage: () => inertiaMocks.page,
    router: {
        post: vi.fn(),
        get: vi.fn(),
        replace: vi.fn(),
        push: vi.fn(),
        reload: inertiaMocks.reload,
        on: vi.fn(() => vi.fn()),
    },
}))

function makeAuditPayload(): TableInitialPayload<AuditCells> {
    return createTablePayload<AuditCells>({
        schema: {
            name: 'audit_collab_orders',
            inertia_prop: 'auditCollaborationTable',
            url_param_prefix: 'audit_collab',
            transport: 'tanstack-query',
            pagination_mode: 'offset',
            per_page_options: [10, 25, 50],
            default_per_page: 10,
            capabilities: {
                row_selection: true,
                row_expanding: true,
                change_history: true,
                frozen_snapshots: true,
                comments: true,
            },
        },
        columns: [
            createColumnSchema({ key: 'order_number', label: 'Order #', sortable: true }),
            createColumnSchema({ key: 'customer_name', label: 'Customer', sortable: true }),
            createColumnSchema({ key: 'tax_id', label: 'Customer Tax ID', sortable: false }),
            createColumnSchema({ key: 'status', label: 'Status', sortable: true }),
            createColumnSchema({ key: 'amount_cents', label: 'Amount', sortable: true }),
        ],
        data: [
            createTableRow<AuditCells>({
                _key: '101',
                cells: {
                    order_number: 'ORD-2026-3101',
                    customer_name: 'Ada Lovelace',
                    team_name: 'Core Platform',
                    status: 'processing',
                    tax_id: '••-•••4321',
                    category: 'software',
                    currency: 'USD',
                    amount_cents: 84000,
                    items_count: 2,
                    notes: 'Audit review active',
                    ordered_at: '2026-12-01T10:00:00Z',
                },
            }),
        ],
        endpoints: {
            page: '/demo/audit-and-collaboration',
            get: '/demo/audit-and-collaboration/data',
            set: '/demo/audit-and-collaboration/set',
            action: '/demo/audit-and-collaboration/action',
        },
    })
}

const SAMPLE_TELEMETRY: DemoAuditCollaborationTelemetry = {
    change_history_count: 14,
    recent_change_history: [
        {
            id: 'ch-1',
            subject_id: '101',
            event: 'updated',
            actor_label: 'Manager User',
            changed_fields: ['notes', 'tax_id'],
            changes: [
                {
                    field: 'notes',
                    column_label: 'Ops Notes',
                    redacted: false,
                    redacted_label: null,
                    old_value: 'Draft',
                    new_value: 'Audit review active',
                },
                {
                    field: 'tax_id',
                    column_label: 'Customer Tax ID',
                    redacted: true,
                    redacted_label: '[REDACTED]',
                    old_value: null,
                    new_value: null,
                },
            ],
            reason: 'Ops clarification',
            occurred_at: '2026-12-05T12:00:00Z',
        },
    ],
    frozen_snapshots: [
        {
            id: 'snap-1',
            period_label: '2026-Q4 Month-End Close',
            description: 'Signed Q4 checkpoint',
            status: 'signed_off',
            frozen_at: '2026-12-04T18:00:00Z',
            row_count: 42,
            blob_size_bytes: 18432,
            compression: 'gzip',
            masked_mode: 'redacted',
            signing_key_id: 'key-1',
            signature_fingerprint: 'a1b2c3d4e5f6g7h8',
            created_by_name: 'Manager User',
            required_sign_offs: 1,
            sign_offs: [
                {
                    id: 'so-1',
                    signer_name: 'Admin User',
                    sign_off_role: 'admin',
                    attestation_note: 'Verified Q4 ledger',
                    signed_at: '2026-12-04T19:00:00Z',
                },
            ],
            signed_off_at: '2026-12-04T19:00:00Z',
            is_permanently_locked: true,
        },
    ],
    pii_reveal_audits: [
        {
            id: 'pii-1',
            event_type: 'reveal',
            outcome: 'granted',
            column_key: 'tax_id',
            column_label: 'Customer Tax ID',
            actor_id: 'user:1',
            actor_identifier: 'admin@tabula.test',
            reason_code: 'tax_compliance',
            reason_note: 'Year-end VAT verification',
            ttl_seconds: 30,
            granted_at: '2026-12-05T14:00:00Z',
            expires_at: '2026-12-05T14:00:30Z',
            created_at: '2026-12-05T14:00:00Z',
        },
    ],
    comments_total: 9,
    comments_unresolved: 3,
    comment_mentions_count: 4,
}

function mountAuditPage(telemetry?: DemoAuditCollaborationTelemetry) {
    const queryClient = new QueryClient({
        defaultOptions: {
            queries: {
                staleTime: 30_000,
                retry: false,
                gcTime: Infinity,
                refetchOnWindowFocus: false,
            },
        },
    })

    return mount(AuditAndCollaborationPage, {
        props: {
            auditCollaborationTable: makeAuditPayload(),
            ...(telemetry !== undefined ? { auditCollaborationTelemetry: telemetry } : {}),
            transport: createMockTransport<TableRow<AuditCells>>(),
        },
        global: {
            plugins: [
                [VueQueryPlugin, { queryClient }],
                [TabulaPlugin, { themes: DEMO_THEME_PRESETS }],
            ],
        },
    })
}

describe('Demo/AuditAndCollaboration.vue', () => {
    beforeEach(() => {
        window.history.replaceState({}, '', '/demo/audit-and-collaboration')
        inertiaMocks.page.props = {
            appName: 'Tabula Showcase',
            demoPersona: {
                role: 'admin',
                name: 'Admin User',
                email: 'admin@tabula.test',
            },
        }
        inertiaMocks.reload.mockReset()
        inertiaMocks.reload.mockImplementation((options?: { onFinish?: () => void }) => {
            options?.onFinish?.()
        })
    })

    afterEach(() => {
        vi.restoreAllMocks()
    })

    it('renders feature checklist, persona capability matrix, live telemetry, and DataTable', async () => {
        const wrapper = mountAuditPage(SAMPLE_TELEMETRY)
        await flushPromises()

        try {
            expect(wrapper.text()).toContain('Audit Trail, Snapshots, Break-Glass PII & Collaboration')
            expect(wrapper.find('[data-tabula-table="audit_collab_orders"]').exists()).toBe(true)

            const checklist = wrapper.get('[data-testid="demo-feature-checklist"]')
            const toggle = checklist.get('[data-testid="demo-feature-checklist-toggle"]')
            expect(toggle.attributes('aria-expanded')).toBe('false')
            await toggle.trigger('click')
            const panel = checklist.get('[data-testid="demo-feature-checklist-panel"]')
            for (const group of DEMO_PAGE_FEATURES.auditAndCollaboration) {
                expect(panel.text()).toContain(group.category)
            }

            const banner = wrapper.get('[data-testid="audit-collab-persona-banner"]')
            expect(banner.text()).toContain('admin')
            expect(banner.text()).toContain('Break-Glass, Revert & Merge Enabled')
            for (const role of ['guest', 'viewer', 'manager', 'admin']) {
                expect(banner.find(`[data-persona-capability-row="${role}"]`).exists()).toBe(true)
            }

            const telemetry = wrapper.get('[data-testid="audit-collab-telemetry"]')
            expect(telemetry.get('[data-testid="change-history-count"]').text()).toBe('14')
            expect(telemetry.get('[data-testid="frozen-snapshots-count"]').text()).toBe('1')
            expect(telemetry.get('[data-testid="pii-audits-count"]').text()).toBe('1')
            expect(telemetry.get('[data-testid="comments-summary-count"]').text()).toBe('9')
            expect(telemetry.text()).toContain('3 unresolved · 4 mentions')

            const historyPanel = telemetry.get('[data-testid="change-history-panel"]')
            expect(historyPanel.text()).toContain('Ops clarification')
            expect(historyPanel.text()).toContain('[REDACTED]')

            const snapshotsPanel = telemetry.get('[data-testid="frozen-snapshots-panel"]')
            expect(snapshotsPanel.text()).toContain('2026-Q4 Month-End Close')
            expect(snapshotsPanel.text()).toContain('1/1')
            expect(snapshotsPanel.text()).toContain('locked')

            const piiPanel = telemetry.get('[data-testid="pii-reveal-audits-panel"]')
            expect(piiPanel.text()).toContain('tax_compliance')
            expect(piiPanel.text()).toContain('Year-end VAT verification')
            expect(piiPanel.text()).toContain('30s')

            await telemetry.get('[data-testid="refresh-audit-telemetry-btn"]').trigger('click')
            expect(inertiaMocks.reload).toHaveBeenCalledWith(
                expect.objectContaining({
                    only: ['auditCollaborationTelemetry'],
                }),
            )
        } finally {
            wrapper.unmount()
        }
    })

    it('renders persona guidance for guest/viewer/manager and safe empty states when telemetry is omitted', async () => {
        inertiaMocks.page.props.demoPersona = {
            role: 'viewer',
            name: 'Viewer User',
            email: 'viewer@tabula.test',
        }

        const wrapper = mountAuditPage()
        await flushPromises()

        try {
            const banner = wrapper.get('[data-testid="audit-collab-persona-banner"]')
            expect(banner.text()).toContain('viewer')
            expect(banner.text()).toContain('Read / Comment Scope')

            const telemetry = wrapper.get('[data-testid="audit-collab-telemetry"]')
            expect(telemetry.text()).toContain('No change history entries recorded yet.')
            expect(telemetry.text()).toContain('No frozen snapshots created yet.')
            expect(telemetry.text()).toContain('No break-glass PII reveal events logged yet.')
        } finally {
            wrapper.unmount()
        }
    })
})

import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent } from 'vue'
import { TabulaPlugin, type TableInitialPayload, type TableRow } from '@tabula'
import {
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '@tabula/testing'
import DemoAuditPage from '@/Pages/Demo/Audit.vue'
import DemoCollaborationPage from '@/Pages/Demo/Collaboration.vue'
import {
    DEMO_THEME_PRESETS,
    type DemoAuditTelemetry,
    type DemoCollaborationTelemetry,
    type DemoPersonaRole,
    type DemoSharedPageProps,
    type TabulaCellRecord,
} from '@/types/demo'
import type {
    AuditAndCollaborationOrdersTableCells,
    CollaborationOrdersTableCells,
} from '@/types/tabula'

type AuditCells = TabulaCellRecord<AuditAndCollaborationOrdersTableCells>
type CollaborationCells = TabulaCellRecord<CollaborationOrdersTableCells>

const inertiaMocks = vi.hoisted(() => ({
    page: {
        url: '/demo/audit',
        props: {
            appName: 'Tabula Showcase',
            demoPersona: {
                role: 'manager' as DemoPersonaRole,
                name: 'Manager User',
                email: 'manager@tabula.test',
            },
        } as DemoSharedPageProps,
    },
    reload: vi.fn(),
}))

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({
        name: 'InertiaHeadStub',
        props: { title: { type: String, default: '' } },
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
    },
}))

function createTestQueryClient(): QueryClient {
    return new QueryClient({
        defaultOptions: {
            queries: {
                staleTime: 30_000,
                retry: false,
                gcTime: Infinity,
                refetchOnWindowFocus: false,
            },
        },
    })
}

function makeAuditPayload(): TableInitialPayload<AuditCells> {
    return createTablePayload<AuditCells>({
        schema: {
            name: 'audit_orders',
            inertia_prop: 'auditTable',
            url_param_prefix: 'audit_orders',
            transport: 'tanstack-query',
            pagination_mode: 'offset',
            per_page_options: [10, 25],
            default_per_page: 10,
        },
        columns: [
            createColumnSchema({ key: 'order_number', label: 'Order #', sortable: true }),
            createColumnSchema({ key: 'customer_name', label: 'Customer', sortable: true }),
            createColumnSchema({ key: 'tax_id', label: 'Tax ID' }),
            createColumnSchema({ key: 'status', label: 'Status', sortable: true }),
        ],
        data: [
            createTableRow<AuditCells>({
                _key: '1',
                cells: {
                    order_number: 'ORD-7001',
                    customer_name: 'Ada Lovelace',
                    team_name: 'Core',
                    status: 'processing',
                    tax_id: '•••-••-4242',
                    category: 'electronics',
                    currency: 'USD',
                    amount_cents: 45000,
                    items_count: 2,
                    notes: 'Audit sample',
                    ordered_at: '2026-11-10T09:00:00Z',
                },
                meta: {},
            }),
        ],
        state: { page: 1, per_page: 10 },
        meta: {
            mode: 'offset',
            current_page: 1,
            per_page: 10,
            total: 1,
            last_page: 1,
            from: 1,
            to: 1,
            has_more: false,
            has_previous: false,
        },
        endpoints: {
            page: '/demo/audit',
            get: '/demo/audit/data',
            set: null,
            action: null,
        },
    })
}

function makeCollaborationPayload(): TableInitialPayload<CollaborationCells> {
    return createTablePayload<CollaborationCells>({
        schema: {
            name: 'collaboration_orders',
            inertia_prop: 'collaborationTable',
            url_param_prefix: 'collab',
            transport: 'tanstack-query',
            pagination_mode: 'offset',
            per_page_options: [10, 25],
            default_per_page: 10,
        },
        columns: [
            createColumnSchema({ key: 'order_number', label: 'Order #', sortable: true }),
            createColumnSchema({ key: 'customer_name', label: 'Customer', sortable: true }),
            createColumnSchema({ key: 'status', label: 'Status', sortable: true }),
            createColumnSchema({ key: 'notes', label: 'Notes' }),
        ],
        data: [
            createTableRow<CollaborationCells>({
                _key: '2',
                cells: {
                    order_number: 'ORD-7102',
                    customer_name: 'Grace Hopper',
                    team_name: 'Finance',
                    status: 'completed',
                    category: 'software',
                    currency: 'USD',
                    amount_cents: 12000,
                    items_count: 1,
                    notes: 'Follow-up @manager',
                    ordered_at: '2026-11-11T10:00:00Z',
                },
                meta: {},
            }),
        ],
        state: { page: 1, per_page: 10 },
        meta: {
            mode: 'offset',
            current_page: 1,
            per_page: 10,
            total: 1,
            last_page: 1,
            from: 1,
            to: 1,
            has_more: false,
            has_previous: false,
        },
        endpoints: {
            page: '/demo/collaboration',
            get: '/demo/collaboration/data',
            set: '/demo/collaboration/data',
            action: '/demo/collaboration/action',
        },
    })
}

describe('Demo/Audit.vue', () => {
    beforeEach(() => {
        window.history.replaceState({}, '', '/demo/audit')
        inertiaMocks.page.url = '/demo/audit'
        inertiaMocks.reload.mockReset()
    })

    it('renders audit_orders, audit telemetry panels without static persona capability matrix, and refreshes only auditTelemetry', async () => {
        const telemetry: DemoAuditTelemetry = {
            change_history_count: 3,
            recent_change_history: [
                {
                    id: 'chg-1',
                    subject_id: '1',
                    event: 'updated',
                    actor_label: 'Manager User',
                    changed_fields: ['status'],
                    changes: [
                        {
                            field: 'status',
                            column_label: 'Status',
                            redacted: false,
                            redacted_label: null,
                            old_value: 'pending',
                            new_value: 'processing',
                        },
                    ],
                    reason: 'Customer expedited',
                    occurred_at: '2026-11-14T10:00:00Z',
                },
            ],
            frozen_snapshots: [
                {
                    id: 'snap-1',
                    period_label: '2026-11 Close',
                    description: 'Month-end ledger lock',
                    status: 'frozen',
                    frozen_at: '2026-11-30T23:59:59Z',
                    row_count: 120,
                    blob_size_bytes: 2048,
                    compression: 'gzip',
                    masked_mode: 'masked',
                    signing_key_id: 'key-1',
                    signature_fingerprint: 'sha256:abc',
                    created_by_name: 'Admin User',
                    required_sign_offs: 2,
                    sign_offs: [],
                    signed_off_at: null,
                    is_permanently_locked: false,
                },
            ],
            pii_reveal_audits: [
                {
                    id: 'pii-1',
                    event_type: 'pii_reveal',
                    outcome: 'granted',
                    column_key: 'tax_id',
                    column_label: 'Tax ID',
                    actor_id: '1',
                    actor_identifier: 'manager@tabula.test',
                    reason_code: 'audit_review',
                    reason_note: 'Verification check',
                    ttl_seconds: 60,
                    granted_at: '2026-11-15T09:00:00Z',
                    expires_at: '2026-11-15T09:01:00Z',
                    created_at: '2026-11-15T09:00:00Z',
                },
            ],
        }

        const wrapper = mount(DemoAuditPage, {
            props: {
                auditTable: makeAuditPayload(),
                auditTelemetry: telemetry,
                transport: createMockTransport<TableRow<AuditCells>>(),
            },
            global: {
                plugins: [
                    [VueQueryPlugin, { queryClient: createTestQueryClient() }],
                    [TabulaPlugin, { themes: DEMO_THEME_PRESETS }],
                ],
            },
        })
        await flushPromises()

        expect(wrapper.find('[data-tabula-table="audit_orders"]').exists()).toBe(true)
        expect(wrapper.find('[data-testid="audit-persona-banner"]').exists()).toBe(true)
        expect(wrapper.findAll('[data-persona-capability-row]')).toHaveLength(0)

        expect(wrapper.get('[data-testid="change-history-count"]').text()).toContain('3')
        expect(wrapper.get('[data-testid="frozen-snapshots-count"]').text()).toContain('1')
        expect(wrapper.get('[data-testid="pii-audits-count"]').text()).toContain('1')
        expect(wrapper.get('[data-testid="change-history-panel"]').text()).toContain('Manager User')
        expect(wrapper.get('[data-testid="frozen-snapshots-panel"]').text()).toContain('2026-11 Close')
        expect(wrapper.get('[data-testid="pii-reveal-audits-panel"]').text()).toContain('tax_id')

        await wrapper.get('[data-testid="refresh-audit-telemetry-btn"]').trigger('click')
        expect(inertiaMocks.reload).toHaveBeenCalledWith(
            expect.objectContaining({
                only: ['auditTelemetry'],
            }),
        )

        wrapper.unmount()
    })

    it('renders clean empty states when audit telemetry lists are empty', async () => {
        const wrapper = mount(DemoAuditPage, {
            props: {
                auditTable: makeAuditPayload(),
                auditTelemetry: {
                    change_history_count: 0,
                    recent_change_history: [],
                    frozen_snapshots: [],
                    pii_reveal_audits: [],
                },
                transport: createMockTransport<TableRow<AuditCells>>(),
            },
            global: {
                plugins: [
                    [VueQueryPlugin, { queryClient: createTestQueryClient() }],
                    [TabulaPlugin, { themes: DEMO_THEME_PRESETS }],
                ],
            },
        })
        await flushPromises()

        expect(wrapper.get('[data-testid="change-history-panel"]').text()).toContain(
            'No change history records found.',
        )
        expect(wrapper.get('[data-testid="frozen-snapshots-panel"]').text()).toContain(
            'No frozen period snapshots captured yet.',
        )
        expect(wrapper.get('[data-testid="pii-reveal-audits-panel"]').text()).toContain(
            'No PII reveal audit events logged yet.',
        )

        wrapper.unmount()
    })
})

describe('Demo/Collaboration.vue', () => {
    beforeEach(() => {
        window.history.replaceState({}, '', '/demo/collaboration')
        inertiaMocks.page.url = '/demo/collaboration'
        inertiaMocks.reload.mockReset()
    })

    it('renders collaboration_orders and refreshes collaborationTelemetry only', async () => {
        const collaborationTelemetry: DemoCollaborationTelemetry = {
            comments_total: 8,
            comments_unresolved: 3,
            comment_mentions_count: 5,
        }

        const wrapper = mount(DemoCollaborationPage, {
            props: {
                collaborationTable: makeCollaborationPayload(),
                collaborationTelemetry,
                transport: createMockTransport<TableRow<CollaborationCells>>(),
            },
            global: {
                plugins: [
                    [VueQueryPlugin, { queryClient: createTestQueryClient() }],
                    [TabulaPlugin, { themes: DEMO_THEME_PRESETS }],
                ],
            },
        })
        await flushPromises()

        expect(wrapper.find('[data-tabula-table="collaboration_orders"]').exists()).toBe(true)
        expect(wrapper.find('[data-testid="collaboration-telemetry"]').exists()).toBe(true)
        expect(wrapper.get('[data-testid="comments-total"]').text()).toContain('8')
        expect(wrapper.get('[data-testid="comments-unresolved"]').text()).toContain('3')
        expect(wrapper.get('[data-testid="comment-mentions-count"]').text()).toContain('5')

        await wrapper.get('[data-testid="refresh-collaboration-telemetry-btn"]').trigger('click')
        expect(inertiaMocks.reload).toHaveBeenCalledWith(
            expect.objectContaining({
                only: ['collaborationTelemetry'],
            }),
        )

        wrapper.unmount()
    })
})

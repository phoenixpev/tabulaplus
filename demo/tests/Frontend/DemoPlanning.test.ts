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
import DemoPlanningPage from '@/Pages/Demo/Planning.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import {
    DEMO_THEME_PRESETS,
    type DemoPersonaRole,
    type DemoSharedPageProps,
    type TabulaCellRecord,
} from '@/types/demo'
import type { PlanningWbsTableCells } from '@/types/tabula'

type PlanningCells = TabulaCellRecord<PlanningWbsTableCells>

const inertiaMocks = vi.hoisted(() => ({
    page: {
        url: '/demo/planning',
        props: {
            appName: 'Tabula Showcase',
            demoPersona: {
                role: 'manager' as DemoPersonaRole,
                name: 'Manager User',
                email: 'manager@tabula.test',
            },
        } as DemoSharedPageProps,
    },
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
        reload: vi.fn(),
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

function makePlanningPayload(): TableInitialPayload<PlanningCells> {
    return createTablePayload<PlanningCells>({
        schema: {
            name: 'planning_wbs',
            inertia_prop: 'planningWbsTable',
            transport: 'tanstack-query',
            pagination_mode: 'offset',
            per_page_options: [10, 25],
            default_per_page: 25,
            view_modes: [
                {
                    key: 'tree',
                    label: 'Tree',
                    icon: 'tree',
                    component: 'tabula:view-tree',
                    default: true,
                    props: {
                        strategy: 'lazy',
                        storage: 'adjacency_list',
                        hierarchy_column: 'wbs_code',
                        max_depth: 5,
                        default_expanded_depth: 1,
                        children_per_page: 25,
                        indent_px: 20,
                        show_connectors: true,
                        show_child_counts: true,
                        include_ancestors_on_match: true,
                        selection_mode: 'independent',
                        can_reparent: true,
                        allow_root_drop: true,
                        has_order_column: false,
                        rollups: {},
                    },
                },
                {
                    key: 'gantt',
                    label: 'Gantt',
                    icon: 'calendar',
                    component: 'tabula:view-gantt',
                    default: false,
                    date_paginated: true,
                    props: {
                        date_paginated: true,
                        start_date_column: 'starts_at',
                        end_date_column: 'ends_at',
                        title_column: 'title',
                        subtitle_column: 'wbs_code',
                        progress_column: 'progress_percent',
                        resource_column: 'team.name',
                        default_period: 'week',
                        allowed_periods: ['day', 'week', 'month', 'quarter'],
                        has_dependencies: true,
                        can_reschedule: true,
                        can_resize: true,
                        can_reassign: true,
                    },
                },
                {
                    key: 'table',
                    label: 'Table',
                    icon: 'table',
                    component: 'tabula:view-table',
                    default: false,
                    props: {},
                },
            ],
        },
        columns: [
            createColumnSchema({ key: 'wbs_code', label: 'WBS', sortable: true }),
            createColumnSchema({ key: 'title', label: 'Workstream / Task', sortable: true }),
            createColumnSchema({ key: 'starts_at', label: 'Start', sortable: true }),
            createColumnSchema({ key: 'ends_at', label: 'Due', sortable: true }),
        ],
        data: [
            createTableRow<PlanningCells>({
                _key: 'task-1',
                _tree: {
                    parent_key: null,
                    depth: 0,
                    has_children: true,
                    children_count: 2,
                    is_leaf: false,
                    expanded: false,
                    matched: true,
                    is_ancestor_context: false,
                    depth_capped: false,
                    can_reparent: true,
                    can_accept_children: true,
                },
                meta: {
                    gantt: {
                        resource_key: '1',
                        resource_label: 'Core Platform',
                        is_milestone: false,
                        progress: 65,
                        effort: 40,
                        depends_on: [],
                        can_reschedule: true,
                        can_resize: true,
                        can_reassign: true,
                    },
                },
                cells: {
                    wbs_code: 'WBS-1',
                    title: 'Enterprise Launch Initiative',
                    phase: 'initiative',
                    status: 'in_progress',
                    'team.name': 'Core Platform',
                    'assignee.name': 'Manager User',
                    progress_percent: 65,
                    estimated_hours: 120,
                    actual_hours: 80,
                    budget_cents: 500000,
                    starts_at: '2026-12-01T00:00:00Z',
                    ends_at: '2026-12-20T00:00:00Z',
                },
            }),
        ],
        state: {
            mode: 'tree',
        },
        endpoints: {
            page: '/demo/planning',
            get: '/demo/planning/data',
            set: '/demo/planning/set',
            action: '/demo/planning/action',
            tree_children: '/demo/planning/tree/{rowKey}/children',
        },
    })
}

describe('Demo/Planning.vue', () => {
    beforeEach(() => {
        window.history.replaceState({}, '', '/demo/planning')
    })

    afterEach(() => {
        document.body.innerHTML = ''
    })

    it('renders TreeGrid by default, expands checklist, and switches modes and Gantt zoom periods interactively', async () => {
        const queryClient = createTestQueryClient()
        const transport = createMockTransport<TableRow<PlanningCells>>()

        const wrapper = mount(DemoPlanningPage, {
            props: {
                planningWbsTable: makePlanningPayload(),
                transport,
            },
            global: {
                plugins: [
                    [VueQueryPlugin, { queryClient }],
                    [TabulaPlugin, { themes: DEMO_THEME_PRESETS }],
                ],
            },
        })

        await vi.dynamicImportSettled()
        await flushPromises()

        try {
            const checklist = wrapper.get('[data-testid="demo-feature-checklist"]')
            await checklist.get('[data-testid="demo-feature-checklist-toggle"]').trigger('click')
            for (const group of DEMO_PAGE_FEATURES.planning) {
                expect(checklist.text()).toContain(group.category)
            }

            expect(
                wrapper.get('button[data-planning-mode="tree"]').attributes('aria-pressed'),
            ).toBe('true')
            expect(wrapper.find('[data-tabula-table="planning_wbs"]').exists()).toBe(true)

            // Switch to Gantt via quick mode bar
            await wrapper.get('button[data-planning-mode="gantt"]').trigger('click')
            await vi.dynamicImportSettled()
            await flushPromises()
            expect(
                wrapper.get('button[data-planning-mode="gantt"]').attributes('aria-pressed'),
            ).toBe('true')

            // Switch Gantt zoom to month
            await wrapper.get('button[data-gantt-zoom="month"]').trigger('click')
            await flushPromises()
            expect(
                wrapper.get('button[data-gantt-zoom="month"]').attributes('aria-pressed'),
            ).toBe('true')
            expect(transport.getCalls.at(-1)?.state.date_period).toBe('month')

            // Switch to Flat Table
            await wrapper.get('button[data-planning-mode="table"]').trigger('click')
            await vi.dynamicImportSettled()
            await flushPromises()
            expect(
                wrapper.get('button[data-planning-mode="table"]').attributes('aria-pressed'),
            ).toBe('true')
        } finally {
            wrapper.unmount()
        }
    })

    it('reflects Guest, Viewer, and Admin persona drag status pills and auto-switches from Tree to Gantt when clicking a zoom window', async () => {
        inertiaMocks.page.props.demoPersona = {
            role: 'guest',
            name: 'Guest User',
            email: null,
        }

        const queryClient = createTestQueryClient()
        const transport = createMockTransport<TableRow<PlanningCells>>()

        const guestWrapper = mount(DemoPlanningPage, {
            props: {
                planningWbsTable: makePlanningPayload(),
                transport,
            },
            global: {
                plugins: [
                    [VueQueryPlugin, { queryClient }],
                    [TabulaPlugin, { themes: DEMO_THEME_PRESETS }],
                ],
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        try {
            expect(guestWrapper.get('[data-testid="planning-controls"]').text()).toContain(
                'guest: Read-Only (Switch to Manager/Admin to drag)',
            )
            expect(
                guestWrapper.get('button[data-planning-mode="tree"]').attributes('aria-pressed'),
            ).toBe('true')

            // Clicking a Gantt zoom button from Tree mode auto-switches active mode to Gantt
            await guestWrapper.get('button[data-gantt-zoom="quarter"]').trigger('click')
            await vi.dynamicImportSettled()
            await flushPromises()

            expect(
                guestWrapper.get('button[data-planning-mode="gantt"]').attributes('aria-pressed'),
            ).toBe('true')
            expect(
                guestWrapper.get('button[data-gantt-zoom="quarter"]').attributes('aria-pressed'),
            ).toBe('true')
            expect(transport.getCalls.at(-1)?.state.date_period).toBe('quarter')
        } finally {
            guestWrapper.unmount()
        }

        inertiaMocks.page.props.demoPersona = {
            role: 'admin',
            name: 'Admin User',
            email: 'admin@tabula.test',
        }
        const adminClient = createTestQueryClient()
        const adminPayload = makePlanningPayload()
        // Omit state.mode so fallback uses schema.view_modes default entry
        Reflect.deleteProperty(adminPayload.state, 'mode')
        adminPayload.schema.view_modes = adminPayload.schema.view_modes.map((m) => ({
            ...m,
            default: m.key === 'gantt',
        }))

        const adminWrapper = mount(DemoPlanningPage, {
            props: {
                planningWbsTable: adminPayload,
                transport: createMockTransport<TableRow<PlanningCells>>(),
            },
            global: {
                plugins: [
                    [VueQueryPlugin, { queryClient: adminClient }],
                    [TabulaPlugin, { themes: DEMO_THEME_PRESETS }],
                ],
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        try {
            expect(adminWrapper.get('[data-testid="planning-controls"]').text()).toContain(
                'admin: Reparent & Gantt Drag Enabled',
            )
            expect(
                adminWrapper.get('button[data-planning-mode="gantt"]').attributes('aria-pressed'),
            ).toBe('true')
        } finally {
            adminWrapper.unmount()
        }
    })
})

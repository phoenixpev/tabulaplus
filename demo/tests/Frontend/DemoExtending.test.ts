import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { computed, defineComponent, nextTick, ref } from 'vue'
import {
    TabulaPlugin,
    type ActionSchema,
    type ComponentInteractionResponse,
    type TableInitialPayload,
    type TableRow,
    type UseServerTableReturn,
} from '@tabula'
import {
    createColumnSchema,
    createFilterSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '@tabula/testing'
import CompactLedgerView from '@/components/tabula/CompactLedgerView.vue'
import type { CompactLedgerViewProps } from '@/components/tabula/CompactLedgerView.vue'
import OrderMarginCell from '@/components/tabula/OrderMarginCell.vue'
import type { OrderMarginComponentProps } from '@/components/tabula/OrderMarginCell.vue'
import PriorityRatingCell from '@/components/tabula/PriorityRatingCell.vue'
import type { PriorityRatingComponentProps } from '@/components/tabula/PriorityRatingCell.vue'
import QuantityStepperCell from '@/components/tabula/QuantityStepperCell.vue'
import SlaCountdownCell from '@/components/tabula/SlaCountdownCell.vue'
import type { SlaCountdownComponentProps } from '@/components/tabula/SlaCountdownCell.vue'
import DemoExtendingPage from '@/Pages/Demo/Extending.vue'
import type { TabulaCellRecord } from '@/types/demo'
import type { ExtendingShowcaseTableCells } from '@/types/tabula'

type ExtendingCells = TabulaCellRecord<ExtendingShowcaseTableCells>

type InvokeMock = (
    interaction: string,
    payload?: Record<string, unknown>,
) => Promise<ComponentInteractionResponse<Record<string, unknown>>>

const inertiaMocks = vi.hoisted(() => ({
    post: vi.fn(),
    get: vi.fn(),
    replace: vi.fn(),
    push: vi.fn(),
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
    router: {
        post: inertiaMocks.post,
        get: inertiaMocks.get,
        replace: inertiaMocks.replace,
        push: inertiaMocks.push,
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

function mountSlaCountdown(
    componentProps: SlaCountdownComponentProps = {},
    value: string | null = '2026-12-01T10:00:00Z',
) {
    const column = createColumnSchema({
        key: 'sla_deadline',
        label: 'SLA Status',
        component: {
            name: 'demo:sla-countdown',
            props: { target_days: 3, warn_within_hours: 24 },
            interactions: [],
        },
    })

    const row = createTableRow({
        _key: '1',
        cells: { sla_deadline: value },
    })

    return mount(SlaCountdownCell, {
        props: {
            value,
            row,
            column,
            componentProps,
            allowedInteractions: [],
            isBusy: false,
            error: null,
            invoke: vi.fn<InvokeMock>(),
        },
    })
}

function mountOrderMargin(overrides: {
    value?: number | string | null
    componentProps?: OrderMarginComponentProps
} = {}) {
    const column = createColumnSchema({
        key: 'amount_cents',
        label: 'Amount & Margin',
        align: 'right',
        component: {
            name: 'demo:order-margin',
            props: { margin_percent: 28, highlight_above_cents: 50000 },
            interactions: [],
        },
    })

    const value = overrides.value !== undefined ? overrides.value : 100000
    const row = createTableRow({
        _key: '1',
        cells: { amount_cents: value },
    })

    return mount(OrderMarginCell, {
        props: {
            value,
            row,
            column,
            componentProps: overrides.componentProps ?? {},
            allowedInteractions: [],
            isBusy: false,
            error: null,
            invoke: vi.fn<InvokeMock>(),
        },
    })
}

function mountPriorityRating(overrides: {
    value?: number | null
    componentProps?: PriorityRatingComponentProps
    allowedInteractions?: readonly string[]
    isBusy?: boolean
    error?: string | null
    invoke?: InvokeMock
    attachTo?: HTMLElement
} = {}) {
    const invoke =
        overrides.invoke ??
        vi.fn<InvokeMock>().mockResolvedValue({
            ok: true,
            status: 'success',
            refresh: 'row',
            meta: {},
        })

    const column = createColumnSchema({
        key: 'priority_rating',
        label: 'Priority Rating',
        component: {
            name: 'demo:priority-rating',
            props: { max_stars: overrides.componentProps?.max_stars ?? 5 },
            interactions: [{ name: 'rate' }],
        },
    })

    const row = createTableRow({
        _key: '7',
        cells: { priority_rating: overrides.value ?? null },
    })

    const wrapper = mount(PriorityRatingCell, {
        ...(overrides.attachTo ? { attachTo: overrides.attachTo } : {}),
        props: {
            value: overrides.value !== undefined ? overrides.value : 3,
            row,
            column,
            componentProps: overrides.componentProps ?? { max_stars: 5 },
            allowedInteractions: overrides.allowedInteractions ?? ['rate'],
            isBusy: overrides.isBusy ?? false,
            error: overrides.error ?? null,
            invoke,
        },
    })

    return { wrapper, invoke }
}

function makeEscalateAction(): ActionSchema {
    return {
        key: 'escalate_order',
        label: 'Escalate Order',
        icon: 'flag',
        type: 'function',
        variant: 'primary',
        confirm: null,
        fields: [
            {
                name: 'reason',
                label: 'Escalation Reason',
                type: 'textarea',
                required: true,
            },
        ],
        route: null,
        frontend: null,
    }
}

function makeExtendingPayload(options: { includeActions?: boolean } = {}): TableInitialPayload<ExtendingCells> {
    const includeActions = options.includeActions ?? true
    const escalateAction = makeEscalateAction()

    const bulkAction: ActionSchema = {
        key: 'bulk_reassign_team',
        label: 'Reassign Team',
        icon: 'users',
        type: 'function',
        variant: 'secondary',
        confirm: null,
        fields: [
            {
                name: 'team_id',
                label: 'Target Team',
                type: 'select',
                required: true,
                options: [{ value: '1', label: 'Core Ops' }],
            },
        ],
        route: null,
        frontend: null,
    }

    return createTablePayload<ExtendingCells>({
        schema: {
            name: 'extending_showcase',
            inertia_prop: 'extendingTable',
            transport: 'tanstack-query',
            pagination_mode: 'offset',
            count_strategy: 'exact',
            per_page_options: [10, 25, 50],
            default_per_page: 10,
            default_sort: [{ column: 'ordered_at', direction: 'desc' }],
            capabilities: {
                row_selection: true,
                select_all_matching: true,
                component_interactions: true,
                clipboard_copy: true,
            },
            selection: {
                enabled: true,
                select_all_matching: true,
            },
            view_modes: [
                {
                    key: 'table',
                    label: 'Table',
                    icon: 'table',
                    component: 'table',
                    default: true,
                    props: {},
                },
                {
                    key: 'compact-ledger',
                    label: 'Compact Ledger',
                    icon: 'list',
                    component: 'demo:compact-ledger',
                    default: false,
                    props: {
                        highlight_breached: true,
                        show_margin: true,
                    },
                },
            ],
            row_actions: includeActions ? [escalateAction] : [],
            bulk_actions: includeActions ? [bulkAction] : [],
        },
        columns: [
            createColumnSchema({
                key: 'order_number',
                label: 'Order #',
                sortable: true,
                component: { name: 'tabula:code', props: { copyable: true }, interactions: [] },
            }),
            createColumnSchema({
                key: 'customer_name',
                label: 'Customer',
                sortable: true,
            }),
            createColumnSchema({
                key: 'team_name',
                label: 'Team',
            }),
            createColumnSchema({
                key: 'status',
                label: 'Status',
                sortable: true,
            }),
            createColumnSchema({
                key: 'sla_deadline',
                label: 'SLA Status',
                sortable: true,
                component: {
                    name: 'demo:sla-countdown',
                    props: { target_days: 3, warn_within_hours: 24 },
                    interactions: [],
                },
            }),
            createColumnSchema({
                key: 'amount_cents',
                label: 'Amount & Margin',
                align: 'right',
                sortable: true,
                component: {
                    name: 'demo:order-margin',
                    props: {
                        currency: 'USD',
                        in_cents: true,
                        margin_percent: 28,
                        highlight_above_cents: 50000,
                    },
                    interactions: [],
                },
            }),
            createColumnSchema({
                key: 'items_count',
                label: 'Qty Stepper',
                sortable: true,
                component: {
                    name: 'demo:quantity-stepper',
                    props: { min: 1, max: 999, decimals: 0 },
                    interactions: [{ name: 'decrement' }, { name: 'increment' }],
                },
            }),
            createColumnSchema({
                key: 'priority_rating',
                label: 'Priority Rating',
                sortable: true,
                component: {
                    name: 'demo:priority-rating',
                    props: { max_stars: 5 },
                    interactions: [{ name: 'rate' }],
                },
            }),
            createColumnSchema({
                key: 'ordered_at',
                label: 'Ordered',
                sortable: true,
                component: { name: 'tabula:date', props: { format: 'date' }, interactions: [] },
            }),
        ],
        filters: [
            createFilterSchema({
                key: 'sla_health',
                label: 'SLA Health',
                type: 'select',
                options: [
                    { value: 'breached', label: 'SLA Breached' },
                    { value: 'due_soon', label: 'Due Soon' },
                    { value: 'on_track', label: 'On Track' },
                    { value: 'shipped', label: 'Shipped' },
                ],
            }),
        ],
        data: [
            createTableRow<ExtendingCells>({
                _key: '101',
                _actions: includeActions ? ['escalate_order'] : [],
                _interactions: includeActions
                    ? {
                          items_count: ['decrement', 'increment'],
                          priority_rating: ['rate'],
                      }
                    : {},
                _component_props: {
                    sla_deadline: {
                        state: 'breached',
                        label: 'SLA Breached',
                        detail: 'Overdue by 1d 4h',
                    },
                    amount_cents: {
                        currency: 'USD',
                        margin_cents: 70000,
                        is_high_margin: true,
                    },
                },
                cells: {
                    order_number: 'ORD-8801',
                    customer_name: 'Grace Hopper',
                    team_name: 'Core Ops',
                    status: 'processing',
                    sla_deadline: '2026-12-01T10:00:00Z',
                    amount_cents: 250000,
                    items_count: 4,
                    priority_rating: 3,
                    ordered_at: '2026-12-01T10:00:00Z',
                },
            }),
        ],
        endpoints: {
            page: '/demo/extending',
            get: '/demo/extending/data',
            set: '/demo/extending/set',
            action: '/demo/extending/action',
        },
    })
}

describe('Extending Tabula frontend components & showcase', () => {
    afterEach(() => {
        document.body.innerHTML = ''
    })

    describe('SlaCountdownCell.vue', () => {
        it('renders all four semantic SLA states with data-sla-state, label, and detail', () => {
            const cases: Array<{
                state: 'shipped' | 'on_track' | 'due_soon' | 'breached'
                label: string
                detail: string
            }> = [
                { state: 'shipped', label: 'Shipped', detail: 'Dispatched in 14h' },
                { state: 'on_track', label: 'On Track', detail: 'Due Dec 8, 12:00 UTC' },
                { state: 'due_soon', label: 'Due Soon', detail: '6h remaining' },
                { state: 'breached', label: 'SLA Breached', detail: 'Overdue by 2d 3h' },
            ]

            for (const testCase of cases) {
                const wrapper = mountSlaCountdown(testCase)
                try {
                    expect(wrapper.attributes('data-sla-state')).toBe(testCase.state)
                    expect(wrapper.text()).toContain(testCase.label)
                    expect(wrapper.text()).toContain(testCase.detail)
                } finally {
                    wrapper.unmount()
                }
            }
        })

        it('applies sensible default labels and details when state, label, or detail are omitted', () => {
            const omittedWrapper = mountSlaCountdown({ target_days: 5 })
            try {
                expect(omittedWrapper.attributes('data-sla-state')).toBe('on_track')
                expect(omittedWrapper.text()).toContain('On Track')
                expect(omittedWrapper.text()).toContain('5d SLA target')
            } finally {
                omittedWrapper.unmount()
            }

            const dueSoonDefault = mountSlaCountdown({ state: 'due_soon', warn_within_hours: 12 })
            try {
                expect(dueSoonDefault.attributes('data-sla-state')).toBe('due_soon')
                expect(dueSoonDefault.text()).toContain('Due Soon')
                expect(dueSoonDefault.text()).toContain('Within 12h window')
            } finally {
                dueSoonDefault.unmount()
            }
        })
    })

    describe('OrderMarginCell.vue', () => {
        it('formats total amount, margin pill, and data-high-margin from PHP componentProps', () => {
            const highWrapper = mountOrderMargin({
                value: 250000,
                componentProps: {
                    currency: 'USD',
                    in_cents: true,
                    margin_percent: 28,
                    highlight_above_cents: 50000,
                    margin_cents: 70000,
                    is_high_margin: true,
                },
            })

            try {
                expect(highWrapper.attributes('data-high-margin')).toBe('true')
                expect(highWrapper.get('[data-margin-total]').text()).toBe('$2,500.00')
                expect(highWrapper.get('[data-margin-pill]').text()).toContain('$700.00')
                expect(highWrapper.get('[data-margin-pill]').text()).toContain('28%')
            } finally {
                highWrapper.unmount()
            }

            const lowWrapper = mountOrderMargin({
                value: 100000,
                componentProps: {
                    currency: 'EUR',
                    in_cents: true,
                    margin_percent: 28,
                    highlight_above_cents: 50000,
                    margin_cents: 28000,
                    is_high_margin: false,
                },
            })

            try {
                expect(lowWrapper.attributes('data-high-margin')).toBe('false')
                expect(lowWrapper.get('[data-margin-total]').text()).toContain('€1,000.00')
                expect(lowWrapper.get('[data-margin-pill]').text()).toContain('€280.00')
            } finally {
                lowWrapper.unmount()
            }
        })

        it('computes margin fallback from margin_percent when margin_cents is omitted and hides pill for null values', () => {
            const fallbackWrapper = mountOrderMargin({
                value: 200000,
                componentProps: {
                    currency: 'USD',
                    in_cents: true,
                },
            })

            try {
                // 28% of $2,000.00 = $560.00 (>= $500.00 default threshold)
                expect(fallbackWrapper.attributes('data-high-margin')).toBe('true')
                expect(fallbackWrapper.get('[data-margin-pill]').text()).toContain('$560.00')
            } finally {
                fallbackWrapper.unmount()
            }

            const nullWrapper = mountOrderMargin({
                value: null,
                componentProps: { empty_text: 'N/A' },
            })

            try {
                expect(nullWrapper.attributes('data-high-margin')).toBe('false')
                expect(nullWrapper.get('[data-margin-total]').text()).toBe('N/A')
                expect(nullWrapper.find('[data-margin-pill]').exists()).toBe(false)
            } finally {
                nullWrapper.unmount()
            }
        })
    })

    describe('PriorityRatingCell.vue', () => {
        it('renders accessible star buttons and invokes rate interaction on click', async () => {
            const { wrapper, invoke } = mountPriorityRating({ value: 2 })

            try {
                const group = wrapper.get('[role="group"]')
                expect(group.attributes('aria-label')).toBe('Priority rating for Priority Rating')
                expect(group.attributes('data-tabula-stop-row-click')).toBeDefined()

                const starButtons = wrapper.findAll('button[data-star]')
                expect(starButtons).toHaveLength(5)
                expect(starButtons[1]!.attributes('aria-pressed')).toBe('true')
                expect(starButtons[3]!.attributes('aria-pressed')).toBe('false')
                expect(starButtons[3]!.attributes('aria-label')).toBe('Rate 4 out of 5 stars')
                expect(wrapper.get('[data-rating-value]').text()).toBe('2/5')
                expect(wrapper.find('[data-rating-readonly]').exists()).toBe(false)

                await starButtons[3]!.trigger('click')
                await flushPromises()

                expect(invoke).toHaveBeenCalledTimes(1)
                expect(invoke).toHaveBeenCalledWith('rate', { rating: 4 })
            } finally {
                wrapper.unmount()
            }
        })

        it('renders read-only disabled state when rate is absent from allowedInteractions or isBusy is true', async () => {
            const readOnly = mountPriorityRating({
                value: 4,
                allowedInteractions: [],
            })

            try {
                expect(readOnly.wrapper.get('[data-rating-readonly]').text()).toBe('Read-only')
                const buttons = readOnly.wrapper.findAll('button[data-star]')
                for (const button of buttons) {
                    expect(button.attributes('disabled')).toBeDefined()
                }
                await buttons[0]!.trigger('click')
                await flushPromises()
                expect(readOnly.invoke).not.toHaveBeenCalled()
            } finally {
                readOnly.wrapper.unmount()
            }

            const busy = mountPriorityRating({
                value: 3,
                isBusy: true,
            })

            try {
                const star5 = busy.wrapper.get('button[data-star="5"]')
                expect(star5.attributes('disabled')).toBeDefined()
                await star5.trigger('click')
                await flushPromises()
                expect(busy.invoke).not.toHaveBeenCalled()
            } finally {
                busy.wrapper.unmount()
            }
        })

        it('supports keyboard ArrowRight, ArrowLeft, Home, End, and digit shortcuts and displays error alerts', async () => {
            const invoke = vi.fn<InvokeMock>().mockRejectedValue(new Error('Validation error'))
            const { wrapper } = mountPriorityRating({
                value: 1,
                error: 'Rating must be between 1 and 5.',
                invoke,
                attachTo: document.body,
            })

            try {
                expect(wrapper.get('[role="alert"]').text()).toBe('Rating must be between 1 and 5.')

                const star1 = wrapper.get('button[data-star="1"]')
                const star2 = wrapper.get('button[data-star="2"]')
                const star5 = wrapper.get('button[data-star="5"]')

                ;(star1.element as HTMLButtonElement).focus()
                await star1.trigger('keydown', { key: 'ArrowRight' })
                expect(document.activeElement).toBe(star2.element)

                await star2.trigger('keydown', { key: 'End' })
                expect(document.activeElement).toBe(star5.element)

                await star5.trigger('keydown', { key: 'Home' })
                expect(document.activeElement).toBe(star1.element)

                await star1.trigger('keydown', { key: '4' })
                await flushPromises()
                expect(invoke).toHaveBeenCalledWith('rate', { rating: 4 })
            } finally {
                wrapper.unmount()
            }
        })
    })

    describe('CompactLedgerView.vue', () => {
        function mountCompactLedger(overrides: {
            viewProps?: CompactLedgerViewProps
            rows?: TableRow<Record<string, unknown>>[]
            hasActiveFilters?: boolean
        } = {}) {
            const payload = makeExtendingPayload({ includeActions: true })
            const toggleRowSelection = vi.fn()
            const clearAllFilters = vi.fn()
            const triggerRowAction = vi.fn().mockResolvedValue(undefined)
            const hasFiltersRef = ref(overrides.hasActiveFilters ?? false)

            const tableStub = {
                hasActiveFilters: computed(() => hasFiltersRef.value),
                clearAllFilters,
                isRowSelected: (row: TableRow) => row._key === '101',
                isRowSelectable: () => true,
                getRowDisabledReason: () => null,
                toggleRowSelection,
                isRowLockedByOther: () => false,
            } as unknown as UseServerTableReturn<Record<string, unknown>>

            const rows =
                overrides.rows ??
                (payload.data as unknown as TableRow<Record<string, unknown>>[])

            const wrapper = mount(CompactLedgerView, {
                props: {
                    table: tableStub,
                    rows,
                    schema: payload.schema,
                    meta: payload.meta,
                    viewProps: overrides.viewProps ?? { highlight_breached: true, show_margin: true },
                    isFetching: false,
                    isPlaceholderData: false,
                    resolveCellComponent: () => SlaCountdownCell,
                    invokeCellInteraction: vi.fn(),
                    triggerRowAction,
                },
            })

            return { wrapper, toggleRowSelection, clearAllFilters, triggerRowAction }
        }

        it('renders breached SLA highlight, margin column, selection toggle, and inline row actions', async () => {
            const { wrapper, toggleRowSelection, triggerRowAction } = mountCompactLedger()

            try {
                expect(wrapper.attributes('data-tabula-view')).toBe('compact-ledger')
                const rowEl = wrapper.get('[data-tabula-row="101"]')
                expect(rowEl.attributes('data-sla-breached')).toBe('true')
                expect(rowEl.text()).toContain('ORD-8801')
                expect(rowEl.text()).toContain('Grace Hopper')
                expect(rowEl.text()).toContain('Core Ops')
                expect(rowEl.text()).toContain('SLA Breached')
                expect(rowEl.text()).toContain('$2,500.00')
                expect(rowEl.get('[data-ledger-margin]').text()).toContain('$700.00')
                expect(rowEl.text()).toContain('3/5')

                const checkbox = rowEl.get('input[type="checkbox"]')
                await checkbox.trigger('change')
                expect(toggleRowSelection).toHaveBeenCalledTimes(1)

                const escalateBtn = rowEl.get('button[data-tabula-action="escalate_order"]')
                await escalateBtn.trigger('click')
                expect(triggerRowAction).toHaveBeenCalledTimes(1)
                expect(triggerRowAction).toHaveBeenCalledWith(
                    expect.objectContaining({ key: 'escalate_order' }),
                    expect.objectContaining({ _key: '101' }),
                )
            } finally {
                wrapper.unmount()
            }
        })

        it('respects highlight_breached=false, show_margin=false, and renders empty state with Clear filters', async () => {
            const toggled = mountCompactLedger({
                viewProps: { highlight_breached: false, show_margin: false },
            })
            try {
                expect(toggled.wrapper.get('[data-tabula-row="101"]').attributes('data-sla-breached')).toBe(
                    'false',
                )
                expect(toggled.wrapper.find('[data-ledger-margin]').exists()).toBe(false)
            } finally {
                toggled.wrapper.unmount()
            }

            const empty = mountCompactLedger({
                rows: [],
                hasActiveFilters: true,
            })
            try {
                const emptyState = empty.wrapper.get('[data-tabula-empty]')
                const clearBtn = emptyState.get('button')
                await clearBtn.trigger('click')
                expect(empty.clearAllFilters).toHaveBeenCalledTimes(1)
            } finally {
                empty.wrapper.unmount()
            }
        })
    })

    describe('Demo/Extending.vue', () => {
        function mountExtendingPage(options: { includeActions?: boolean } = {}) {
            const queryClient = createTestQueryClient()
            const transport = createMockTransport<TableRow<ExtendingCells>>()

            return mount(DemoExtendingPage, {
                props: {
                    extendingTable: makeExtendingPayload(options),
                    transport,
                },
                global: {
                    plugins: [
                        [VueQueryPlugin, { queryClient }],
                        [
                            TabulaPlugin,
                            {
                                components: {
                                    'demo:sla-countdown': SlaCountdownCell,
                                    'demo:order-margin': OrderMarginCell,
                                    'demo:priority-rating': PriorityRatingCell,
                                    'demo:quantity-stepper': QuantityStepperCell,
                                },
                                views: {
                                    'demo:compact-ledger': CompactLedgerView,
                                },
                            },
                        ],
                    ],
                },
            })
        }

        it('renders DataTable with custom cell components, persona guidance, and Compact Ledger view mode', async () => {
            window.history.replaceState({}, '', '/demo/extending')
            const wrapper = mountExtendingPage({ includeActions: true })

            try {
                await flushPromises()

                const callout = wrapper.get('[data-testid="extending-persona-callout"]')
                expect(callout.text()).toContain('Interactive Mode (Admin / Manager)')
                expect(callout.text()).toContain('PriorityRatingCell')
                expect(callout.text()).toContain('EscalateOrderAction')

                const table = wrapper.get('[data-tabula-table="extending_showcase"]')
                expect(table.get('[data-sla-state="breached"]').text()).toContain('SLA Breached')
                expect(table.get('[data-high-margin="true"]').text()).toContain('$700.00')
                expect(table.get('[data-rating-value]').text()).toBe('3/5')
                expect(table.get('[data-stepper-value]').text()).toBe('4')

                const ledgerModeBtn = table.findAll('button').find((btn) =>
                    btn.text().includes('Compact Ledger'),
                )
                expect(ledgerModeBtn).toBeDefined()
                await ledgerModeBtn!.trigger('click')
                await flushPromises()

                const ledgerView = table.get('[data-tabula-view="compact-ledger"]')
                expect(ledgerView.get('[data-tabula-row="101"]').attributes('data-sla-breached')).toBe(
                    'true',
                )
            } finally {
                wrapper.unmount()
            }

            const readOnlyWrapper = mountExtendingPage({ includeActions: false })
            try {
                await flushPromises()
                expect(readOnlyWrapper.get('[data-testid="extending-persona-callout"]').text()).toContain(
                    'Read-Only Mode (Viewer / Guest)',
                )
            } finally {
                readOnlyWrapper.unmount()
            }
        })

        it('switches all 6 Extension Blueprints (PHP + Vue) tabs via click and keyboard navigation', async () => {
            const wrapper = mountExtendingPage({ includeActions: true })

            try {
                await flushPromises()

                const blueprints = wrapper.get('[data-testid="extension-blueprints"]')
                expect(blueprints.text()).toContain('Extension Blueprints (PHP + Vue)')

                const initialPanel = blueprints.get('[role="tabpanel"]')
                expect(initialPanel.attributes('tabindex')).toBe('0')
                expect(initialPanel.classes()).not.toContain('focus:outline-none')
                expect(initialPanel.classes()).toContain('focus-visible:outline-2')
                expect(initialPanel.classes()).toContain('focus-visible:-outline-offset-2')
                expect(initialPanel.classes()).toContain('focus-visible:outline-indigo-600')

                const tabKeys = ['base-table', 'columns', 'cells', 'filter', 'actions', 'views'] as const
                const expectedMarkers: Record<(typeof tabKeys)[number], string> = {
                    'base-table': 'app/Tables/AbstractDemoOrderTable.php',
                    columns: 'app/Tables/Columns/OrderMarginColumn.php',
                    cells: 'app/Tables/Components/PriorityRatingCell.php',
                    filter: 'app/Tables/Filters/SlaHealthFilter.php',
                    actions: 'app/Tables/Actions/BulkReassignTeamAction.php',
                    views: 'app/Tables/Views/CompactLedgerView.php',
                }

                for (const key of tabKeys) {
                    const tabBtn = blueprints.get(`button[role="tab"][data-blueprint-tab="${key}"]`)
                    await tabBtn.trigger('click')
                    await nextTick()

                    expect(tabBtn.attributes('aria-selected')).toBe('true')
                    const panel = blueprints.get('[role="tabpanel"]')
                    expect(panel.attributes('aria-labelledby')).toBe(`blueprint-tab-${key}`)
                    expect(panel.text()).toContain(expectedMarkers[key])
                }

                const firstTab = blueprints.get('button[role="tab"][data-blueprint-tab="base-table"]')
                await firstTab.trigger('click')
                await firstTab.trigger('keydown', { key: 'ArrowRight' })
                await nextTick()

                expect(
                    blueprints
                        .get('button[role="tab"][data-blueprint-tab="columns"]')
                        .attributes('aria-selected'),
                ).toBe('true')
                expect(blueprints.get('[role="tabpanel"]').text()).toContain(
                    'app/Tables/Columns/SlaDeadlineColumn.php',
                )

                await blueprints
                    .get('button[role="tab"][data-blueprint-tab="columns"]')
                    .trigger('keydown', { key: 'End' })
                await nextTick()
                expect(
                    blueprints
                        .get('button[role="tab"][data-blueprint-tab="views"]')
                        .attributes('aria-selected'),
                ).toBe('true')
            } finally {
                wrapper.unmount()
            }
        })
    })
})

import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, nextTick } from 'vue'
import {
    TabulaPlugin,
    useTabulaContext,
    type FilterLayout,
    type TableHttpClient,
    type TableHttpRequest,
    type TableHttpResponse,
    type TableInitialPayload,
    type TableRow,
} from '@tabula'
import {
    createColumnSchema,
    createFilterSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '@tabula/testing'
import BrandedOrderCell from '@/components/tabula/BrandedOrderCell.vue'
import ComposedTableShell from '@/components/tabula/ComposedTableShell.vue'
import ScopedPluginThemeProvider from '@/components/tabula/ScopedPluginThemeProvider.vue'
import DemoEjectingPage from '@/Pages/Demo/Ejecting.vue'
import DemoPluginCustomizationPage from '@/Pages/Demo/PluginCustomization.vue'
import DemoThemingPage from '@/Pages/Demo/Theming.vue'
import {
    DEMO_THEME_PRESETS,
    type DemoEjectionReference,
    type TabulaCellRecord,
} from '@/types/demo'
import type { ThemingShowcaseTableCells } from '@/types/tabula'

type ThemingCells = TabulaCellRecord<ThemingShowcaseTableCells>

const inertiaMocks = vi.hoisted(() => ({
    get: vi.fn(),
    replace: vi.fn(),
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
    Link: defineComponent({
        name: 'InertiaLinkStub',
        props: {
            href: {
                type: String,
                required: true,
            },
        },
        setup(props, { slots }) {
            return () => h('a', { href: props.href }, slots.default?.())
        },
    }),
    usePage: () => ({ url: '/demo/theming', props: {} }),
    router: {
        get: inertiaMocks.get,
        post: vi.fn(),
        replace: inertiaMocks.replace,
        push: vi.fn(),
        reload: vi.fn(),
        on: vi.fn(() => vi.fn()),
    },
}))

const SAMPLE_EJECTION_REF: DemoEjectionReference = {
    publishCommand: 'php artisan vendor:publish --tag=tabula-components',
    diffCommand: 'php artisan tabula:diff-components --stat',
    diffComponentExample: 'php artisan tabula:diff-components --component=TableToolbar.vue',
    defaultEjectedDir: 'resources/js/vendor/tabula/components',
    packageComponentsAlias: '@tabula/components/*',
    viteConfigSnippet: `import { defineConfig } from 'vite'
import tabula from './vendor/resurgencebird/tabulaplus/resources/js/vite-plugin.mjs'

export default defineConfig({
    plugins: [
        tabula({
            ejectedDir: 'resources/js/vendor/tabula/components',
        }),
    ],
})`,
    steps: [
        {
            step: 1,
            title: 'Publish package Vue components',
            command: 'php artisan vendor:publish --tag=tabula-components',
            description: 'Publish package Vue components locally.',
        },
        {
            step: 2,
            title: 'Resolve ejected overrides in Vite',
            command: "tabula({ ejectedDir: 'resources/js/vendor/tabula/components' })",
            description: 'Resolve overrides via Vite ejectedDir.',
        },
        {
            step: 3,
            title: 'Audit upstream diffs before upgrading',
            command: 'php artisan tabula:diff-components --stat',
            description: 'Compare ejected files with package upstream.',
        },
    ],
}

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

function makeThemingRows(): TableRow<ThemingCells>[] {
    return [
        createTableRow<ThemingCells>({
            _key: 'tb1_order_1',
            cells: {
                order_number: 'ORD-1001',
                customer_name: 'Ada Lovelace',
                status: 'processing',
                category: 'electronics',
                amount_cents: 125000,
                items_count: 3,
                is_priority: true,
                ordered_at: '2026-11-15T10:00:00Z',
            },
            meta: {
                currency: 'USD',
                customer_email: 'ada@analytical.example',
            },
        }),
        createTableRow<ThemingCells>({
            _key: 'tb1_order_2',
            cells: {
                order_number: 'ORD-1002',
                customer_name: 'Grace Hopper',
                status: 'completed',
                category: 'software',
                amount_cents: 45900,
                items_count: 1,
                is_priority: false,
                ordered_at: '2026-11-14T08:30:00Z',
            },
            meta: {
                currency: 'EUR',
                customer_email: 'grace@compiler.example',
            },
        }),
    ]
}

function makeThemingPayload(overrides?: {
    inertiaProp?: string
    urlPrefix?: string
    rows?: TableRow<ThemingCells>[]
}): TableInitialPayload<ThemingCells> {
    const rows = overrides?.rows ?? makeThemingRows()
    return createTablePayload<ThemingCells>({
        schema: {
            name: 'theming_showcase',
            inertia_prop: overrides?.inertiaProp ?? 'themingTable',
            url_param_prefix: overrides?.urlPrefix ?? 'theming',
            transport: 'tanstack-query',
            pagination_mode: 'offset',
            per_page_options: [6, 10, 25],
            default_per_page: 6,
            search: {
                placeholder: 'Search order #, customer, or category...',
                debounce_ms: 250,
                min_length: 1,
                max_length: 100,
            },
            row_component: {
                name: 'tabula:expandable-row',
                props: { mode: 'lazy', presentation: 'inline' },
                interactions: [],
            },
        },
        columns: [
            createColumnSchema({
                key: 'order_number',
                label: 'Order #',
                sortable: true,
                searchable: true,
                component: { name: 'tabula:code', props: { copyable: true }, interactions: [] },
            }),
            createColumnSchema({
                key: 'customer_name',
                label: 'Customer',
                sortable: true,
                searchable: true,
            }),
            createColumnSchema({
                key: 'status',
                label: 'Status',
                sortable: true,
                component: {
                    name: 'tabula:badge',
                    props: {
                        colors: {
                            pending: 'warning',
                            processing: 'info',
                            completed: 'success',
                            cancelled: 'danger',
                        },
                        labels: {
                            pending: 'Pending',
                            processing: 'Processing',
                            completed: 'Completed',
                            cancelled: 'Cancelled',
                        },
                    },
                    interactions: [],
                },
            }),
            createColumnSchema({
                key: 'category',
                label: 'Category',
                sortable: true,
                component: {
                    name: 'tabula:status-dot',
                    props: {
                        colors: {
                            electronics: 'info',
                            software: 'success',
                            furniture: 'warning',
                            services: 'neutral',
                        },
                        labels: {
                            electronics: 'Electronics',
                            software: 'Software',
                            furniture: 'Furniture',
                            services: 'Services',
                        },
                        pulse_values: ['electronics'],
                    },
                    interactions: [],
                },
            }),
            createColumnSchema({
                key: 'amount_cents',
                label: 'Amount',
                align: 'right',
                sortable: true,
                component: {
                    name: 'tabula:money',
                    props: { currency_column: 'currency', in_cents: true },
                    interactions: [],
                },
            }),
            createColumnSchema({
                key: 'items_count',
                label: 'Items',
                align: 'right',
                sortable: true,
                component: {
                    name: 'tabula:number',
                    props: { decimals: 0, suffix: ' pcs' },
                    interactions: [],
                },
            }),
            createColumnSchema({
                key: 'is_priority',
                label: 'Priority',
                sortable: true,
                component: {
                    name: 'tabula:boolean',
                    props: { true_label: 'VIP', false_label: 'Standard' },
                    interactions: [],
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
                key: 'status',
                label: 'Status',
                type: 'select',
                options: [
                    { value: 'pending', label: 'Pending' },
                    { value: 'processing', label: 'Processing' },
                    { value: 'completed', label: 'Completed' },
                    { value: 'cancelled', label: 'Cancelled' },
                ],
            }),
            createFilterSchema({
                key: 'category',
                label: 'Category',
                type: 'select',
                options: [
                    { value: 'electronics', label: 'Electronics' },
                    { value: 'software', label: 'Software' },
                    { value: 'furniture', label: 'Furniture' },
                    { value: 'services', label: 'Services' },
                ],
            }),
            createFilterSchema({
                key: 'is_priority',
                label: 'Priority',
                type: 'boolean',
            }),
        ],
        data: rows,
        meta: {
            mode: 'offset',
            current_page: 1,
            per_page: 6,
            total: 12,
            last_page: 2,
            from: 1,
            to: rows.length,
            has_more: true,
            has_previous: false,
        },
        endpoints: {
            page: '/demo/theming',
            get: '/demo/theming/table',
            set: null,
            action: null,
        },
    })
}

describe('BrandedOrderCell.vue', () => {
    it('composes StatusDotCell, BadgeCell, MoneyCell, and VIP tag from @tabula', () => {
        const rows = makeThemingRows()
        const categoryColumn = makeThemingPayload().schema.columns[3]!

        const wrapper = mount(BrandedOrderCell, {
            props: {
                value: rows[0]!.cells.category,
                row: rows[0]!,
                column: categoryColumn,
                componentProps: categoryColumn.component.props,
                allowedInteractions: [],
                isBusy: false,
                error: null,
                invoke: async () => ({ ok: true, status: 'success', refresh: 'none', meta: {} }),
            },
        })

        const cell = wrapper.get('[data-testid="branded-order-cell"]')
        expect(cell.text()).toContain('Electronics')
        expect(cell.text()).toContain('VIP')
        expect(cell.text()).toContain('Processing')
        expect(cell.text()).toContain('$1,250.00')
        wrapper.unmount()
    })

    it('uses row meta currency and omits VIP tag on non-priority rows', () => {
        const rows = makeThemingRows()
        const categoryColumn = makeThemingPayload().schema.columns[3]!

        const wrapper = mount(BrandedOrderCell, {
            props: {
                value: rows[1]!.cells.category,
                row: rows[1]!,
                column: categoryColumn,
                componentProps: categoryColumn.component.props,
                allowedInteractions: [],
                isBusy: false,
                error: null,
                invoke: async () => ({ ok: true, status: 'success', refresh: 'none', meta: {} }),
            },
        })

        const cell = wrapper.get('[data-testid="branded-order-cell"]')
        expect(cell.text()).toContain('Software')
        expect(cell.text()).not.toContain('VIP')
        expect(cell.text()).toContain('Completed')
        expect(cell.text()).toContain('€459.00')
        wrapper.unmount()
    })
})

describe('ScopedPluginThemeProvider.vue', () => {
    it('overrides icons, formatters, and translator inside its subtree without mutating parent context', () => {
        const globalTranslator = vi.fn((key: string) => `GLOBAL:${key}`)
        const CustomSearch = defineComponent({
            name: 'CustomSearchIcon',
            setup() {
                return () => h('svg', { 'data-custom-search': 'true' })
            },
        })

        let parentSnapshot: ReturnType<typeof useTabulaContext> | undefined
        let childSnapshot: ReturnType<typeof useTabulaContext> | undefined

        const ContextReader = defineComponent({
            props: {
                slotName: { type: String, required: true },
            },
            setup(readerProps) {
                const ctx = useTabulaContext()
                if (readerProps.slotName === 'parent') {
                    parentSnapshot = ctx
                } else {
                    childSnapshot = ctx
                }
                return () => h('div', { 'data-reader': readerProps.slotName }, ctx.t?.('pagination.next') ?? 'none')
            },
        })

        const Host = defineComponent({
            components: { ScopedPluginThemeProvider, ContextReader },
            setup() {
                return () =>
                    h('div', [
                        h(ContextReader, { slotName: 'parent' }),
                        h(
                            ScopedPluginThemeProvider,
                            {
                                icons: { search: CustomSearch },
                                formatters: { money: () => 'CUSTOM-MONEY' },
                                t: (key: string) => `SCOPED:${key}`,
                            },
                            {
                                default: () => h(ContextReader, { slotName: 'child' }),
                            },
                        ),
                    ])
            },
        })

        const wrapper = mount(Host, {
            global: {
                plugins: [
                    [
                        TabulaPlugin,
                        {
                            t: globalTranslator,
                            themes: DEMO_THEME_PRESETS,
                        },
                    ],
                ],
            },
        })

        expect(wrapper.get('[data-reader="parent"]').text()).toBe('GLOBAL:pagination.next')
        expect(wrapper.get('[data-reader="child"]').text()).toBe('SCOPED:pagination.next')
        expect(parentSnapshot?.icons.search).toBeUndefined()
        expect(parentSnapshot?.formatters.money).toBeUndefined()
        expect(childSnapshot?.icons.search).toBeDefined()
        expect(childSnapshot?.formatters.money?.(100, 'USD', { locale: 'en', timezone: 'UTC', inCents: true })).toBe(
            'CUSTOM-MONEY',
        )

        wrapper.unmount()
    })
})

describe('ComposedTableShell.vue', () => {
    beforeEach(() => {
        window.history.replaceState({}, '', '/demo/theming')
    })

    it('renders KPI header, quick-status pills, collapsible filter drawer, TableGrid, pagination, and state inspector', async () => {
        const transport = createMockTransport<TableRow<ThemingCells>>({
            getHandler: (call) => {
                const base = makeThemingPayload({ urlPrefix: 'composed' })
                const rows = call.state.filters['status'] === 'completed'
                    ? [makeThemingRows()[1]!]
                    : makeThemingRows()
                return {
                    ...base,
                    schema: null,
                    data: rows,
                    state: call.state,
                    meta: {
                        mode: 'offset',
                        current_page: 1,
                        per_page: 6,
                        total: rows.length,
                        total_is_estimate: false,
                        total_capped: false,
                        last_page: 1,
                        from: rows.length > 0 ? 1 : null,
                        to: rows.length > 0 ? rows.length : null,
                        next_cursor: null,
                        prev_cursor: null,
                        has_more: false,
                        has_previous: false,
                    },
                }
            },
        })

        const wrapper = mount(ComposedTableShell, {
            props: {
                initial: {
                    ...makeThemingPayload({ urlPrefix: 'composed' }),
                    schema: {
                        ...makeThemingPayload({ urlPrefix: 'composed' }).schema,
                        name: 'theming_composed',
                    },
                },
                transport,
            },
            global: {
                plugins: [
                    [VueQueryPlugin, { queryClient: createTestQueryClient() }],
                    [TabulaPlugin, { themes: DEMO_THEME_PRESETS }],
                ],
            },
        })

        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.get('[data-testid="composed-kpi-total"]').text()).toContain('12')
        expect(wrapper.get('[data-testid="composed-kpi-revenue"]').text()).toContain('$1,709.00')
        expect(wrapper.get('[data-testid="composed-kpi-status"]').text()).toContain('All Statuses')
        expect(wrapper.get('[data-testid="composed-kpi-sync"]').text()).toContain('Synced')

        // Filter drawer starts open and Toolbar does not duplicate TableFilters
        expect(wrapper.find('[data-testid="composed-filter-drawer"]').exists()).toBe(true)
        expect(wrapper.findAll('#tabula-filter-theming_composed-status')).toHaveLength(1)

        // Toggle drawer closed then open
        const drawerToggle = wrapper.get('[data-testid="composed-toggle-filters-btn"]')
        expect(drawerToggle.attributes('aria-expanded')).toBe('true')
        await drawerToggle.trigger('click')
        expect(drawerToggle.attributes('aria-expanded')).toBe('false')
        expect(wrapper.find('[data-testid="composed-filter-drawer"]').exists()).toBe(false)
        await drawerToggle.trigger('click')
        expect(wrapper.find('[data-testid="composed-filter-drawer"]').exists()).toBe(true)

        // Quick-status pill filters via tableState.setFilter
        await wrapper.get('[data-composed-status-pill="completed"]').trigger('click')
        await flushPromises()

        expect(transport.getCalls.length).toBeGreaterThanOrEqual(1)
        const lastCall = transport.getCalls[transport.getCalls.length - 1]!
        expect(lastCall.state.filters['status']).toBe('completed')
        expect(wrapper.get('[data-tabula-filter-chips]').text()).toContain('Completed')
        expect(wrapper.get('[data-testid="composed-state-inspector"]').text()).toContain('"status": "completed"')

        wrapper.unmount()
    })

    it('retains theming_composed and composed prefix when mock transport returns a non-null server schema', async () => {
        inertiaMocks.replace.mockClear()

        const serverPayload = makeThemingPayload({ urlPrefix: 'theming' })
        const transport = createMockTransport<TableRow<ThemingCells>>({
            getHandler: (call) => ({
                ...serverPayload,
                schema_hash: 'server-theming-hash',
                schema: {
                    ...serverPayload.schema,
                    name: 'theming_showcase',
                    url_param_prefix: 'theming',
                },
                data: [makeThemingRows()[1]!],
                state: call.state,
            }),
        })

        const composedInitial = makeThemingPayload({ inertiaProp: 'composedTable', urlPrefix: 'composed' })
        const wrapper = mount(ComposedTableShell, {
            props: {
                initial: {
                    ...composedInitial,
                    schema_hash: 'composed-initial-hash',
                    schema: {
                        ...composedInitial.schema,
                        name: 'theming_composed',
                        url_param_prefix: 'composed',
                    },
                },
                transport,
            },
            global: {
                plugins: [
                    [VueQueryPlugin, { queryClient: createTestQueryClient() }],
                    [TabulaPlugin, { themes: DEMO_THEME_PRESETS }],
                ],
            },
        })

        await vi.dynamicImportSettled()
        await flushPromises()
        await wrapper.get('[data-composed-status-pill="completed"]').trigger('click')
        await flushPromises()
        await nextTick()

        expect(transport.getCalls.length).toBeGreaterThanOrEqual(1)
        const shell = wrapper.get('[data-testid="composed-table-shell"]')
        expect(shell.attributes('data-tabula-table')).toBe('theming_composed')
        expect(shell.text()).toContain('prefix: composed')
        expect(shell.text()).not.toContain('prefix: theming')
        expect(wrapper.findAll('#tabula-filter-theming_composed-status')).toHaveLength(1)
        expect(wrapper.find('#tabula-filter-theming_showcase-status').exists()).toBe(false)

        // Second interaction AFTER non-null server schema still syncs ?composed[...] URL params
        await wrapper.get('[data-composed-status-pill="pending"]').trigger('click')
        await flushPromises()
        await nextTick()

        expect(shell.attributes('data-tabula-table')).toBe('theming_composed')
        expect(shell.text()).toContain('prefix: composed')
        const lastReplaceArg = inertiaMocks.replace.mock.calls[inertiaMocks.replace.mock.calls.length - 1]?.[0] as
            | { url?: string }
            | undefined
        expect(decodeURIComponent(lastReplaceArg?.url ?? '')).toContain('composed[filters][status]=pending')
        expect(decodeURIComponent(lastReplaceArg?.url ?? '')).not.toContain('theming[')

        wrapper.unmount()
    })

    it('wraps TableHttpClient when transport prop is undefined so live GET refreshes preserve composed identity', async () => {
        inertiaMocks.replace.mockClear()

        const queryClient = createTestQueryClient()
        const requests: TableHttpRequest[] = []
        const serverPayload = makeThemingPayload({ urlPrefix: 'theming' })

        const mockHttpClient: TableHttpClient = {
            async request<TResponse = unknown>(input: TableHttpRequest): Promise<TableHttpResponse<TResponse>> {
                requests.push(input)
                const isFirstFetch = requests.length === 1
                const body = {
                    ...serverPayload,
                    schema_hash: 'server-theming-hash',
                    schema: isFirstFetch
                        ? {
                              ...serverPayload.schema,
                              name: 'theming_showcase',
                              url_param_prefix: 'theming',
                          }
                        : null,
                    data: [makeThemingRows()[1]!],
                }

                return {
                    status: 200,
                    headers: {},
                    data: body as TResponse,
                }
            },
        }

        const composedInitial = makeThemingPayload({ inertiaProp: 'composedTable', urlPrefix: 'composed' })
        const wrapper = mount(ComposedTableShell, {
            props: {
                initial: {
                    ...composedInitial,
                    schema_hash: 'composed-initial-hash',
                    schema: {
                        ...composedInitial.schema,
                        name: 'theming_composed',
                        url_param_prefix: 'composed',
                    },
                },
            },
            global: {
                plugins: [
                    [VueQueryPlugin, { queryClient }],
                    [TabulaPlugin, { httpClient: mockHttpClient, themes: DEMO_THEME_PRESETS }],
                ],
            },
        })

        await vi.dynamicImportSettled()
        await flushPromises()

        // First interaction: server returns non-null schema with name='theming_showcase', url_param_prefix='theming'
        await wrapper.get('[data-composed-status-pill="completed"]').trigger('click')
        await flushPromises()
        await nextTick()

        expect(requests).toHaveLength(1)
        expect(requests[0]!.headers?.['If-None-Match-Schema']).toBe('composed-initial-hash')

        const shell = wrapper.get('[data-testid="composed-table-shell"]')
        expect(shell.attributes('data-tabula-table')).toBe('theming_composed')
        expect(shell.text()).toContain('prefix: composed')
        expect(shell.text()).not.toContain('prefix: theming')

        // Second interaction: sends updated server schema_hash and receives schema: null, still preserving composed identity
        await wrapper.get('[data-composed-status-pill="pending"]').trigger('click')
        await flushPromises()
        await nextTick()

        expect(requests).toHaveLength(2)
        expect(requests[1]!.headers?.['If-None-Match-Schema']).toBe('server-theming-hash')
        expect(shell.attributes('data-tabula-table')).toBe('theming_composed')
        expect(shell.text()).toContain('prefix: composed')
        expect(wrapper.findAll('#tabula-filter-theming_composed-status')).toHaveLength(1)
        expect(wrapper.find('#tabula-filter-theming_showcase-status').exists()).toBe(false)

        const lastReplaceArg = inertiaMocks.replace.mock.calls[inertiaMocks.replace.mock.calls.length - 1]?.[0] as
            | { url?: string }
            | undefined
        expect(decodeURIComponent(lastReplaceArg?.url ?? '')).toContain('composed[filters][status]=pending')
        expect(decodeURIComponent(lastReplaceArg?.url ?? '')).not.toContain('theming[')

        const cachePrefixes = queryClient
            .getQueryCache()
            .getAll()
            .map((entry) => entry.queryKey[1])
        expect(cachePrefixes.length).toBeGreaterThanOrEqual(2)
        for (const prefix of cachePrefixes) {
            expect(prefix).toBe('composed')
        }

        wrapper.unmount()
    })
})

describe('Demo/Theming.vue, PluginCustomization.vue & Ejecting.vue', () => {
    beforeEach(() => {
        window.history.replaceState({}, '', '/demo/theming')
        inertiaMocks.get.mockReset()
    })

    afterEach(() => {
        vi.restoreAllMocks()
    })

    function mountThemingPage(filterLayout: FilterLayout = 'toolbar') {
        const primaryTransport = createMockTransport<TableRow<ThemingCells>>()

        const wrapper = mount(DemoThemingPage, {
            props: {
                themingTable: makeThemingPayload({ inertiaProp: 'themingTable', urlPrefix: 'theming' }),
                filterLayout,
                transport: primaryTransport,
            },
            global: {
                plugins: [
                    [VueQueryPlugin, { queryClient: createTestQueryClient() }],
                    [TabulaPlugin, { themes: DEMO_THEME_PRESETS }],
                ],
            },
        })

        return { wrapper, primaryTransport }
    }

    it('updates all 8 CSS tokens, presets, dark mode, FilterLayout, DEMO_THEME_PRESETS, :ui overrides, scoped slots, and BrandedOrderCell live', async () => {
        const originalClipboard = Object.getOwnPropertyDescriptor(navigator, 'clipboard')
        const writeText = vi.fn().mockResolvedValue(undefined)
        Object.defineProperty(navigator, 'clipboard', {
            configurable: true,
            value: { writeText },
        })

        const { wrapper } = mountThemingPage()
        await flushPromises()

        try {
            const preview = wrapper.get('[data-testid="theme-lab-preview"]')
            expect(preview.classes()).not.toContain('dark')
            expect(preview.attributes('style')).toContain('--color-tabula-surface: #ffffff')
            expect(preview.attributes('style')).toContain('--radius-tabula: 0.5rem')

            // Scoped slots
            expect(wrapper.get('[data-testid="theming-slot-toolbar-actions"]').text()).toContain('#toolbar-actions')
            expect(wrapper.get('[data-testid="theming-slot-header-amount"]').text()).toContain('#header')
            const cellSlot = wrapper.get('[data-testid="theming-slot-cell-order-number"]')
            expect(cellSlot.text()).toContain('ORD-1001')
            expect(cellSlot.text()).toContain('ada@analytical.example')

            // Built-in StatusDotCell rendered by default; BrandedOrderCell absent
            expect(wrapper.find('[data-testid="branded-order-cell"]').exists()).toBe(false)

            // Toggle BrandedOrderCell local :components registration
            await wrapper.get('[data-testid="toggle-branded-cell-btn"]').trigger('click')
            await flushPromises()
            const brandedCells = wrapper.findAll('[data-testid="branded-order-cell"]')
            expect(brandedCells.length).toBeGreaterThanOrEqual(2)
            expect(brandedCells[0]!.text()).toContain('ORD-1001')
            expect(brandedCells[0]!.text()).toContain('VIP')
            expect(brandedCells[0]!.text()).toContain('Processing')
            expect(brandedCells[0]!.text()).toContain('$1,250.00')
            expect(wrapper.text()).toContain('Electronics')

            // FilterLayout switcher calls router.get('/demo/theming', { filter_layout: ... })
            await wrapper.get('[data-filter-layout="sidebar"]').trigger('click')
            expect(inertiaMocks.get).toHaveBeenCalledWith(
                '/demo/theming',
                { filter_layout: 'sidebar' },
                expect.objectContaining({ preserveScroll: true }),
            )

            // Apply Emerald preset
            await wrapper.get('[data-token-preset="emerald"]').trigger('click')
            expect(preview.attributes('style')).toContain('--color-tabula-accent: #059669')
            expect(preview.attributes('style')).toContain('--radius-tabula: 0.75rem')
            expect(wrapper.get('[data-testid="theme-css-snippet"]').text()).toContain('--color-tabula-accent: #059669;')

            // Individual token input updates style and snippet
            await wrapper.get('[data-token-input="--color-tabula-danger"]').setValue('#991b1b')
            expect(preview.attributes('style')).toContain('--color-tabula-danger: #991b1b')
            await wrapper.get('[data-token-input="--radius-tabula"]').setValue('1rem')
            expect(preview.attributes('style')).toContain('--radius-tabula: 1rem')
            expect(wrapper.get('[data-testid="theme-css-snippet"]').text()).toContain('--radius-tabula: 1rem;')

            // Copy CSS button
            await wrapper.get('[data-testid="copy-theme-css-btn"]').trigger('click')
            await flushPromises()
            expect(writeText).toHaveBeenCalledWith(expect.stringContaining('@theme {'))
            expect(writeText).toHaveBeenCalledWith(expect.stringContaining('--radius-tabula: 1rem;'))

            // Dark mode toggle
            await wrapper.get('[data-testid="theme-lab-dark-toggle"]').trigger('click')
            expect(preview.classes()).toContain('dark')

            // DEMO_THEME_PRESETS + :ui override
            await wrapper.get('[data-theme-preset="bordered"]').trigger('click')
            expect(preview.get('[data-tabula-table="theming_showcase"]').attributes('data-tabula-theme')).toBe(
                'bordered',
            )
            await wrapper.get('[data-testid="toggle-ui-override"]').trigger('click')
            expect(preview.get('[data-tabula-table="theming_showcase"]').classes()).toContain('shadow-md')

            // #empty scoped slot preview
            await wrapper.get('[data-testid="preview-empty-slot-btn"]').trigger('click')
            await flushPromises()
            expect(wrapper.get('[data-testid="theming-slot-empty"]').text()).toContain('#empty scoped slot')
            await wrapper.get('[data-testid="theming-slot-empty-reset"]').trigger('click')
            await flushPromises()
            expect(wrapper.find('[data-testid="theming-slot-empty"]').exists()).toBe(false)
        } finally {
            if (originalClipboard) {
                Object.defineProperty(navigator, 'clipboard', originalClipboard)
            } else {
                Reflect.deleteProperty(navigator, 'clipboard')
            }
            wrapper.unmount()
        }
    })

    it('demonstrates scoped TabulaPlugin overrides on PluginCustomization.vue without mutating Theming.vue', async () => {
        const pluginWrapper = mount(DemoPluginCustomizationPage, {
            props: {
                themingTable: makeThemingPayload({ inertiaProp: 'themingTable', urlPrefix: 'plugin' }),
                transport: createMockTransport<TableRow<ThemingCells>>(),
            },
            global: {
                plugins: [
                    [VueQueryPlugin, { queryClient: createTestQueryClient() }],
                    [TabulaPlugin, { themes: DEMO_THEME_PRESETS }],
                ],
            },
        })
        const { wrapper: themingWrapper } = mountThemingPage()
        await vi.dynamicImportSettled()
        await flushPromises()

        const pluginSection = pluginWrapper.get('[data-testid="plugin-preview-container"]')
        const themeLabSection = themingWrapper.get('[data-testid="theme-lab-preview"]')

        try {
            // Enable custom icons, ISO suffix money formatter, and Operations Console i18n pack
            await pluginWrapper.get('[data-plugin-icons="custom"]').trigger('click')
            await pluginWrapper.get('[data-plugin-money="iso-suffix"]').trigger('click')
            await pluginWrapper.get('[data-plugin-i18n="ops"]').trigger('click')
            await nextTick()
            await flushPromises()

            expect(pluginSection.find('[data-tabula-custom-icon="search"]').exists()).toBe(true)
            expect(themeLabSection.find('[data-tabula-custom-icon="search"]').exists()).toBe(false)

            expect(pluginSection.text()).toContain('1,250.00 USD')
            expect(pluginSection.text()).toContain('Showing 1–2 of 12 records')
            expect(pluginSection.get('input[type="search"]').attributes('placeholder')).toBe(
                'Find orders by #, customer, or category...',
            )

            // Theming.vue remains unaffected (non-mutating global plugin)
            expect(themeLabSection.text()).toContain('$1,250.00')
            expect(themeLabSection.text()).toContain('Showing 1 to 2 of 12 results')

            // Switch to French-inspired i18n pack
            await pluginWrapper.get('[data-plugin-i18n="fr"]').trigger('click')
            await nextTick()
            await flushPromises()
            expect(pluginSection.text()).toContain('Affichage 1–2 sur 12 résultats')
            expect(pluginWrapper.findAll('#tabula-filter-theming_plugin_preview-status')).toHaveLength(1)
        } finally {
            pluginWrapper.unmount()
            themingWrapper.unmount()
        }
    })

    it('renders composed primitives, @tabula exports catalog, and ejection reference on Ejecting.vue', async () => {
        const wrapper = mount(DemoEjectingPage, {
            props: {
                composedTable: makeThemingPayload({ inertiaProp: 'composedTable', urlPrefix: 'composed' }),
                ejectionReference: SAMPLE_EJECTION_REF,
                composedTransport: createMockTransport<TableRow<ThemingCells>>(),
            },
            global: {
                plugins: [
                    [VueQueryPlugin, { queryClient: createTestQueryClient() }],
                    [TabulaPlugin, { themes: DEMO_THEME_PRESETS }],
                ],
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        try {
            expect(wrapper.find('[data-testid="composed-table-shell"]').exists()).toBe(true)
            expect(wrapper.findAll('#tabula-filter-theming_composed-status')).toHaveLength(1)

            const exportCatalog = wrapper.get('[data-testid="tabula-exports-catalog"]')
            for (const groupKey of [
                'core-layout',
                'overlays-modals',
                'cells',
                'lazy-views',
                'headless-composables',
            ]) {
                expect(exportCatalog.find(`[data-export-group="${groupKey}"]`).exists()).toBe(true)
            }

            const ejectionPanel = wrapper.get('[data-testid="ejection-reference-panel"]')
            expect(ejectionPanel.text()).toContain('php artisan vendor:publish --tag=tabula-components')
            expect(ejectionPanel.text()).toContain('php artisan tabula:diff-components --stat')
            expect(ejectionPanel.text()).toContain("ejectedDir: 'resources/js/vendor/tabula/components'")
        } finally {
            wrapper.unmount()
        }
    })
})

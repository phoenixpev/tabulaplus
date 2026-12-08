import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent } from 'vue'
import {
    TabulaPlugin,
    type ActionSchema,
    type SortClause,
    type TableDebugTelemetry,
    type TableInitialPayload,
    type TablePrefillPayload,
    type TableRow,
} from '@tabula'
import {
    createColumnSchema,
    createFilterSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '@tabula/testing'
import DemoPrefillPage from '@/Pages/Demo/Prefill.vue'
import type { DemoPrefillPreset, TabulaCellRecord } from '@/types/demo'
import type { PrefillShowcaseTableCells } from '@/types/tabula'

type PrefillCells = TabulaCellRecord<PrefillShowcaseTableCells>

interface InertiaGetOptions {
    preserveScroll?: boolean
    onStart?: () => void
    onFinish?: () => void
}

const inertiaMocks = vi.hoisted(() => ({
    get: vi.fn<(url: string, data?: Record<string, unknown>, options?: InertiaGetOptions) => void>(),
    post: vi.fn(),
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
        get: inertiaMocks.get,
        post: inertiaMocks.post,
        replace: inertiaMocks.replace,
        push: inertiaMocks.push,
        reload: inertiaMocks.reload,
    },
}))

function makeBulkAction(key: string, label: string): ActionSchema {
    return {
        key,
        label,
        icon: null,
        type: 'function',
        variant: 'secondary',
        confirm: null,
        fields: [],
        route: null,
        frontend: null,
        modal: null,
    }
}

function makeOrderRow(
    key: string,
    overrides: {
        cells?: Partial<PrefillCells>
        selectable?: boolean
        cohortStatus?: string
    } = {},
): TableRow<PrefillCells> {
    const status = overrides.cells?.status ?? 'pending'
    return createTableRow<PrefillCells>({
        _key: key,
        _version: `v-${key}`,
        _selectable: overrides.selectable ?? status !== 'cancelled',
        _selection_cohort: { status: overrides.cohortStatus ?? status ?? 'pending' },
        _bulk_actions: ['mark_processing'],
        _interactions: {
            customer_name: ['update'],
            status: ['update'],
            is_priority: ['toggle'],
            notes: ['update'],
        },
        _component_props: {
            amount_cents: {
                currency: 'USD',
                in_cents: true,
            },
        },
        cells: {
            order_number: `ORD-${key}`,
            customer_name: `Customer ${key}`,
            status,
            category: 'software',
            amount_cents: 42000,
            is_priority: false,
            notes: 'Original note',
            ordered_at: '2026-12-04T12:00:00Z',
            ...overrides.cells,
        },
    })
}

function makePrefillPayload(overrides: {
    rows?: TableRow<PrefillCells>[]
    prefill?: TablePrefillPayload | null
    tab?: string
    search?: string
    filters?: Record<string, string | boolean | null>
    sort?: SortClause[]
    debug?: TableDebugTelemetry | null
    total?: number
} = {}): TableInitialPayload<PrefillCells> {
    const rows = overrides.rows ?? [
        makeOrderRow('tb1_row_1', {
            cells: {
                order_number: 'ORD-0001',
                customer_name: 'Atlas Corp',
                status: 'pending',
                amount_cents: 42000,
                is_priority: false,
                notes: 'Standard dispatch',
            },
        }),
        makeOrderRow('tb1_row_2', {
            cells: {
                order_number: 'ORD-0002',
                customer_name: 'Beacon LLC',
                status: 'pending',
                amount_cents: 25000,
                is_priority: false,
                notes: 'Awaiting review',
            },
        }),
        makeOrderRow('tb1_row_3', {
            cells: {
                order_number: 'ORD-0003',
                customer_name: 'Cancelled Co',
                status: 'cancelled',
                amount_cents: 10000,
            },
            selectable: false,
        }),
    ]

    return createTablePayload<PrefillCells>({
        schema: {
            name: 'prefill_showcase',
            inertia_prop: 'prefillTable',
            transport: 'tanstack-query',
            pagination_mode: 'offset',
            per_page_options: [10, 25, 50],
            default_per_page: 10,
            default_sort: [{ column: 'ordered_at', direction: 'desc' }],
            capabilities: {
                multi_sort: true,
                max_sort_columns: 3,
                row_selection: true,
                select_all_matching: true,
                selection_summaries: true,
                batch_cell_editing: true,
                component_interactions: true,
            },
            selection: {
                enabled: true,
                select_all_matching: true,
                summaries: ['amount_cents'],
                match_columns: ['status'],
                match_reason: 'Selected orders must share the same status.',
            },
            tabs: [
                { key: 'all', label: 'All Orders', badge_tone: 'neutral', defaults: null },
                { key: 'pending', label: 'Pending', badge_tone: 'warning', defaults: null },
                { key: 'processing', label: 'Processing', badge_tone: 'info', defaults: null },
                { key: 'completed', label: 'Completed', badge_tone: 'success', defaults: null },
            ],
            quick_create: {
                position: 'bottom',
                trigger_label: 'Quick add order',
                fields: [
                    { name: 'customer_name', label: 'Customer Name', type: 'text', required: true },
                    { name: 'customer_email', label: 'Customer Email', type: 'text', required: true },
                    {
                        name: 'status',
                        label: 'Status',
                        type: 'select',
                        default: 'pending',
                        required: true,
                        options: [
                            { value: 'pending', label: 'Pending' },
                            { value: 'processing', label: 'Processing' },
                            { value: 'completed', label: 'Completed' },
                            { value: 'cancelled', label: 'Cancelled' },
                        ],
                    },
                    {
                        name: 'category',
                        label: 'Category',
                        type: 'select',
                        default: 'software',
                        required: true,
                        options: [
                            { value: 'electronics', label: 'Electronics' },
                            { value: 'software', label: 'Software' },
                            { value: 'furniture', label: 'Furniture' },
                            { value: 'services', label: 'Services' },
                        ],
                    },
                    { name: 'amount_cents', label: 'Amount (cents)', type: 'number', default: 15000, required: true },
                    { name: 'is_priority', label: 'VIP Priority', type: 'checkbox', default: false },
                ],
            },
            bulk_actions: [makeBulkAction('mark_processing', 'Mark Processing')],
        },
        columns: [
            createColumnSchema({ key: 'order_number', label: 'Order #', sortable: true, searchable: true }),
            createColumnSchema({
                key: 'customer_name',
                label: 'Customer',
                sortable: true,
                searchable: true,
                component: {
                    name: 'tabula:editable-text',
                    props: { placeholder: 'Customer name' },
                    interactions: [{ name: 'update' }],
                },
            }),
            createColumnSchema({
                key: 'status',
                label: 'Status',
                sortable: true,
                component: {
                    name: 'tabula:select',
                    props: {
                        options: [
                            { value: 'pending', label: 'Pending' },
                            { value: 'processing', label: 'Processing' },
                            { value: 'completed', label: 'Completed' },
                            { value: 'cancelled', label: 'Cancelled' },
                        ],
                    },
                    interactions: [{ name: 'update' }],
                },
            }),
            createColumnSchema({ key: 'category', label: 'Category', sortable: true }),
            createColumnSchema({
                key: 'amount_cents',
                label: 'Amount',
                sortable: true,
                align: 'right',
                component: {
                    name: 'tabula:money',
                    props: { in_cents: true, currency: 'USD' },
                    interactions: [],
                },
            }),
            createColumnSchema({
                key: 'is_priority',
                label: 'Priority',
                component: {
                    name: 'tabula:toggle',
                    props: { on_label: 'VIP', off_label: 'Standard' },
                    interactions: [{ name: 'toggle' }],
                },
            }),
            createColumnSchema({
                key: 'notes',
                label: 'Notes',
                component: {
                    name: 'tabula:editable-text',
                    props: { nullable: true, placeholder: 'Add note...' },
                    interactions: [{ name: 'update' }],
                },
            }),
            createColumnSchema({ key: 'ordered_at', label: 'Ordered', sortable: true }),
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
                ],
            }),
            createFilterSchema({
                key: 'category',
                label: 'Category',
                type: 'select',
                options: [
                    { value: 'software', label: 'Software' },
                    { value: 'electronics', label: 'Electronics' },
                ],
            }),
        ],
        data: rows,
        summaries: {
            amount_cents: [{ key: 'sum', label: 'Sum Amount', value: 67000, scope: 'filtered' }],
        },
        state: {
            page: 1,
            per_page: 10,
            tab: overrides.tab ?? 'pending',
            search: overrides.search ?? '',
            filters: overrides.filters ?? { status: 'pending', category: null },
            sort: overrides.sort ?? [{ column: 'amount_cents', direction: 'desc' }],
        },
        dynamic: {
            prefill: overrides.prefill !== undefined ? overrides.prefill : null,
        },
        meta: {
            mode: 'offset',
            current_page: 1,
            per_page: 10,
            total: overrides.total ?? rows.length,
            last_page: 1,
        },
        endpoints: {
            page: '/demo/prefill',
            get: '/demo/prefill/data',
            set: '/demo/prefill/set',
            action: '/demo/prefill/action',
        },
        debug: overrides.debug ?? { query_count: 3, duration_ms: 4.2 },
    })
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

describe('Demo/Prefill.vue', () => {
    beforeEach(() => {
        window.history.replaceState({}, '', '/demo/prefill')
        inertiaMocks.get.mockReset()
        inertiaMocks.get.mockImplementation((_url, _data, options) => {
            options?.onStart?.()
            options?.onFinish?.()
        })
    })

    it('renders TableBulkBar, pre-filled TableQuickCreateRow, TableBatchEditBar, and status strip on initial mount for preset=all', async () => {
        const queryClient = createTestQueryClient()
        const transport = createMockTransport<TableRow<PrefillCells>>()
        const payload = makePrefillPayload({
            tab: 'pending',
            filters: { status: 'pending', category: null },
            sort: [{ column: 'amount_cents', direction: 'desc' }],
            prefill: {
                rows_prefilled: false,
                selected_keys: ['tb1_row_1', 'tb1_row_2'],
                selection_cohort: { status: 'pending' },
                quick_create: {
                    customer_name: 'Prefilled Acme Corp',
                    customer_email: 'ops@acme.test',
                    status: 'pending',
                    category: 'software',
                    amount_cents: 25000,
                    is_priority: true,
                },
                draft_edits: [
                    {
                        row_key: 'tb1_row_1',
                        column: 'notes',
                        interaction: 'update',
                        value: 'Prefilled review: priority dispatch requested.',
                    },
                    {
                        row_key: 'tb1_row_2',
                        column: 'is_priority',
                        interaction: 'toggle',
                        value: true,
                    },
                ],
            },
        })

        const wrapper = mount(DemoPrefillPage, {
            props: {
                prefillTable: payload,
                preset: 'all',
                transport,
            },
            global: {
                plugins: [[VueQueryPlugin, { queryClient }], TabulaPlugin],
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        // 1. Pre-selected TableBulkBar visible immediately on mount with totals
        const bulkBar = wrapper.get('[data-tabula-bulk-bar]')
        expect(bulkBar.text()).toContain('2 selected')
        const totals = bulkBar.get('[data-tabula-selection-totals]')
        expect(totals.text()).toContain('$670.00')

        // 2. Pre-filled TableQuickCreateRow populated on mount
        const qcForm = wrapper.get('[data-tabula-quick-create]')
        expect((qcForm.get('#tabula-qc-prefill_showcase-customer_name').element as HTMLInputElement).value).toBe(
            'Prefilled Acme Corp',
        )
        expect((qcForm.get('#tabula-qc-prefill_showcase-customer_email').element as HTMLInputElement).value).toBe(
            'ops@acme.test',
        )
        expect((qcForm.get('#tabula-qc-prefill_showcase-status').element as HTMLSelectElement).value).toBe(
            'pending',
        )
        expect((qcForm.get('#tabula-qc-prefill_showcase-category').element as HTMLSelectElement).value).toBe(
            'software',
        )
        expect((qcForm.get('#tabula-qc-prefill_showcase-amount_cents').element as HTMLInputElement).value).toBe(
            '25000',
        )
        expect((qcForm.get('#tabula-qc-prefill_showcase-is_priority').element as HTMLInputElement).checked).toBe(
            true,
        )

        // 3. Pre-staged TableBatchEditBar & dirty cell markers visible immediately on mount
        const batchBar = wrapper.get('[data-tabula-batch-bar]')
        expect(batchBar.get('[data-tabula-batch-count]').text()).toContain('2 unsaved changes')
        expect(wrapper.findAll('[data-tabula-cell-dirty="true"]')).toHaveLength(2)
        expect(
            wrapper.find('[data-tabula-row="tb1_row_1"] [data-tabula-cell-dirty="true"]').exists(),
        ).toBe(true)
        expect(
            wrapper.find('[data-tabula-row="tb1_row_2"] [data-tabula-cell-dirty="true"]').exists(),
        ).toBe(true)
        expect(wrapper.get('[data-tabula-row="tb1_row_1"]').text()).toContain(
            'Prefilled review: priority dispatch requested.',
        )

        // 4. Status strip reflects all hydrated prefill metadata & query state
        const statusStrip = wrapper.get('[data-testid="prefill-status-strip"]')
        expect(statusStrip.text()).toContain('false')
        expect(statusStrip.text()).toContain('2 selected')
        expect(statusStrip.text()).toContain('cohort status=pending')
        expect(statusStrip.text()).toContain('customer_name')
        expect(statusStrip.text()).toContain('customer_email')
        expect(statusStrip.text()).toContain('amount_cents')
        expect(statusStrip.text()).toContain('is_priority')
        expect(statusStrip.text()).toContain('2 staged')
        expect(statusStrip.text()).toContain('pending')
        expect(statusStrip.text()).toContain('status=pending')
        expect(statusStrip.text()).toContain('amount_cents:desc')

        await flushPromises()
        wrapper.unmount()
    })

    it('renders all 5 preset switcher pills and navigates via router.get while clearing query cache', async () => {
        const queryClient = createTestQueryClient()
        const removeQueriesSpy = vi.spyOn(queryClient, 'removeQueries')
        const payload = makePrefillPayload()

        const wrapper = mount(DemoPrefillPage, {
            props: {
                prefillTable: payload,
                preset: 'all',
                transport: createMockTransport<TableRow<PrefillCells>>(),
            },
            global: {
                plugins: [[VueQueryPlugin, { queryClient }], TabulaPlugin],
            },
        })
        await flushPromises()

        const presetGroup = wrapper.get('[role="group"][aria-label="Pre-fill preset modes"]')
        const expectedButtons: Array<[DemoPrefillPreset, string]> = [
            ['all', 'All Combined'],
            ['query', 'Query State Only'],
            ['rows', 'Pre-Loaded Rows (0 SQL)'],
            ['selection', 'Pre-Selected Cohort'],
            ['drafts', 'Quick-Create + Draft Edits'],
        ]

        expect(presetGroup.findAll('button')).toHaveLength(5)
        for (const [presetKey, label] of expectedButtons) {
            const btn = presetGroup.get(`button[data-preset="${presetKey}"]`)
            expect(btn.text()).toBe(label)
            expect(btn.attributes('aria-pressed')).toBe(presetKey === 'all' ? 'true' : 'false')
        }

        // Clicking active preset does not trigger redundant navigation
        await presetGroup.get('button[data-preset="all"]').trigger('click')
        expect(inertiaMocks.get).not.toHaveBeenCalled()

        // Clicking another preset clears cached endpoint queries and navigates via Inertia
        await presetGroup.get('button[data-preset="rows"]').trigger('click')
        expect(removeQueriesSpy).toHaveBeenCalledWith({
            queryKey: ['/demo/prefill/data'],
        })
        expect(inertiaMocks.get).toHaveBeenCalledWith(
            '/demo/prefill',
            { preset: 'rows' },
            expect.objectContaining({
                preserveScroll: true,
                onStart: expect.any(Function),
                onFinish: expect.any(Function),
            }),
        )

        wrapper.unmount()
    })

    it('reports rows_prefilled=true with query_count=0 on preset=rows and skips initial transport fetch', async () => {
        const queryClient = createTestQueryClient()
        const transport = createMockTransport<TableRow<PrefillCells>>()
        const payload = makePrefillPayload({
            tab: 'all',
            filters: { status: null, category: null },
            sort: [{ column: 'ordered_at', direction: 'desc' }],
            debug: { query_count: 0, duration_ms: 0.4 },
            total: 5,
            prefill: {
                rows_prefilled: true,
                selected_keys: [],
                selection_cohort: null,
                quick_create: {},
                draft_edits: [],
            },
        })

        const wrapper = mount(DemoPrefillPage, {
            props: {
                prefillTable: payload,
                preset: 'rows',
                transport,
            },
            global: {
                plugins: [[VueQueryPlugin, { queryClient }], TabulaPlugin],
            },
        })
        await flushPromises()

        expect(transport.getCalls).toHaveLength(0)

        const statusStrip = wrapper.get('[data-testid="prefill-status-strip"]')
        expect(statusStrip.text()).toContain('true')
        expect(statusStrip.text()).toContain('query_count=0')
        expect(statusStrip.text()).toContain('0 selected')
        expect(statusStrip.text()).toContain('0 staged')
        expect(wrapper.find('[data-tabula-bulk-bar]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-batch-bar]').exists()).toBe(false)

        wrapper.unmount()
    })

    it('reports dynamic.prefill=null and multi-sort/search/filters on preset=query, and works without VueQueryPlugin', async () => {
        const payload = makePrefillPayload({
            tab: 'processing',
            search: 'ORD-2026',
            filters: { status: 'processing', category: 'software' },
            sort: [
                { column: 'amount_cents', direction: 'desc' },
                { column: 'ordered_at', direction: 'asc' },
            ],
            prefill: null,
        })

        const wrapper = mount(DemoPrefillPage, {
            props: {
                prefillTable: payload,
                preset: 'query',
                transport: createMockTransport<TableRow<PrefillCells>>(),
            },
            global: {
                plugins: [TabulaPlugin],
            },
        })
        await flushPromises()

        const statusStrip = wrapper.get('[data-testid="prefill-status-strip"]')
        expect(statusStrip.text()).toContain('dynamic.prefill: null')
        expect(statusStrip.text()).toContain('processing')
        expect(statusStrip.text()).toContain('ORD-2026')
        expect(statusStrip.text()).toContain('status=processing')
        expect(statusStrip.text()).toContain('category=software')
        expect(statusStrip.text()).toContain('amount_cents:desc')
        expect(statusStrip.text()).toContain('ordered_at:asc')

        await wrapper.get('button[data-preset="drafts"]').trigger('click')
        expect(inertiaMocks.get).toHaveBeenCalledWith(
            '/demo/prefill',
            { preset: 'drafts' },
            expect.objectContaining({
                preserveScroll: true,
            }),
        )

        // Changing preset prop cleanly remounts DataTable via :key="props.preset"
        await wrapper.setProps({
            preset: 'selection',
            prefillTable: makePrefillPayload({
                tab: 'all',
                filters: { status: null, category: null },
                prefill: {
                    rows_prefilled: false,
                    selected_keys: ['tb1_row_1', 'tb1_row_2'],
                    selection_cohort: { status: 'pending' },
                    quick_create: {},
                    draft_edits: [],
                },
            }),
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        const bulkBar = wrapper.get('[data-tabula-bulk-bar]')
        expect(bulkBar.text()).toContain('2 selected')
        expect(bulkBar.get('[data-tabula-selection-totals]').text()).toContain('$670.00')

        wrapper.unmount()
    })
})

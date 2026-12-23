import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, ref, shallowRef } from 'vue'
import DataTable from '../../resources/js/components/DataTable.vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import { builtInViewModes } from '../../resources/js/registry/viewModeRegistry'
import {
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import type { UseServerTableReturn } from '../../resources/js/types/components'
import type { PivotViewModeProps } from '../../resources/js/types/schema'
import type { TableQueryState } from '../../resources/js/types/state'
import type { PivotPayload, TableInitialPayload } from '../../resources/js/types/wire'
import {
    buildNormalizedPivotViewOptions,
    buildPivotDrillThrough,
    buildPivotHeaderRows,
    flattenPivotRows,
    formatPivotCellValue,
} from '../../resources/js/utils/pivot'
import {
    formatQueryString,
    parseUrlQueryState,
    serializeUrlQueryParams,
} from '../../resources/js/utils/urlQueryState'
import TablePivotView from '../../resources/js/views/TablePivotView.vue'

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

function makePivotViewProps(overrides?: Partial<PivotViewModeProps>): PivotViewModeProps {
    return {
        dimensions: [
            {
                key: 'region',
                label: 'Region',
                axes: ['row', 'col'],
                drill_through: { filter_key: 'region', filter_type: 'select' },
            },
            {
                key: 'tier',
                label: 'Tier',
                axes: ['row', 'col'],
                drill_through: { filter_key: 'tier', filter_type: 'multi_select' },
            },
            {
                key: 'year',
                label: 'Year',
                axes: ['col'],
                date_bucket: 'year',
                drill_through: {
                    filter_key: 'created_at',
                    filter_type: 'date_range',
                    date_bucket: 'year',
                },
            },
            {
                key: 'quarter',
                label: 'Quarter',
                axes: ['col'],
                date_bucket: 'quarter',
                drill_through: {
                    filter_key: 'created_at',
                    filter_type: 'date_range',
                    date_bucket: 'quarter',
                },
            },
            {
                key: 'is_paid',
                label: 'Paid',
                axes: ['row', 'col'],
                drill_through: { filter_key: 'is_paid', filter_type: 'boolean' },
            },
        ],
        measures: [
            {
                key: 'revenue',
                label: 'Revenue',
                aggregate: 'sum',
                format: 'money',
                currency: 'USD',
                in_cents: true,
            },
            {
                key: 'orders',
                label: 'Orders',
                aggregate: 'count',
                format: 'number',
            },
            {
                key: 'avg_deal',
                label: 'Avg Deal',
                aggregate: 'avg',
                format: 'money',
                currency: 'USD',
                in_cents: true,
            },
        ],
        default_rows: ['region', 'tier'],
        default_cols: ['year', 'quarter'],
        default_measures: ['revenue', 'orders'],
        allowed_calculations: ['value', 'pct_row', 'pct_col', 'pct_grand_total'],
        default_calculation: 'value',
        show_row_totals: true,
        show_col_totals: true,
        show_grand_total: true,
        allow_drill_through: true,
        max_row_dimensions: 3,
        max_col_dimensions: 2,
        max_measures: 2,
        max_rows: 200,
        max_columns: 50,
        max_cells: 10000,
        ...(overrides ?? {}),
    }
}

function makeNestedPivotPayload(overrides?: Partial<PivotPayload>): PivotPayload {
    return {
        active_rows: ['region', 'tier'],
        active_cols: ['year', 'quarter'],
        active_measures: ['revenue', 'orders'],
        calculation: 'value',
        sort_by: null,
        sort_dir: 'asc',
        measures: [
            {
                key: 'revenue',
                label: 'Revenue',
                aggregate: 'sum',
                format: 'money',
                currency: 'USD',
                in_cents: true,
            },
            {
                key: 'orders',
                label: 'Orders',
                aggregate: 'count',
                format: 'number',
            },
        ],
        column_headers: [
            {
                key: '2026',
                path: '2026',
                path_keys: ['2026'],
                label: '2026',
                depth: 0,
                dimension_key: 'year',
                col_span: 2,
                children: [
                    {
                        key: '2026-Q1',
                        path: '2026/2026-Q1',
                        path_keys: ['2026', '2026-Q1'],
                        label: 'Q1',
                        depth: 1,
                        dimension_key: 'quarter',
                        col_span: 1,
                    },
                    {
                        key: '2026-Q2',
                        path: '2026/2026-Q2',
                        path_keys: ['2026', '2026-Q2'],
                        label: 'Q2',
                        depth: 1,
                        dimension_key: 'quarter',
                        col_span: 1,
                    },
                ],
            },
        ],
        leaf_columns: [
            { path: '2026/2026-Q1', path_keys: ['2026', '2026-Q1'], label: 'Q1' },
            { path: '2026/2026-Q2', path_keys: ['2026', '2026-Q2'], label: 'Q2' },
        ],
        rows: [
            {
                key: 'EMEA',
                path: 'EMEA',
                path_keys: ['EMEA'],
                label: 'EMEA',
                depth: 0,
                dimension_key: 'region',
                row_count: 3,
                cells: {
                    '2026/2026-Q1': {
                        revenue: { value: 10000, display_value: 10000, count: 1 },
                        orders: { value: 1, display_value: 1, count: 1 },
                    },
                    '2026/2026-Q2': {
                        revenue: { value: 20000, display_value: 20000, count: 2 },
                        orders: { value: 2, display_value: 2, count: 2 },
                    },
                },
                totals: {
                    revenue: { value: 30000, display_value: 30000, count: 3 },
                    orders: { value: 3, display_value: 3, count: 3 },
                },
                children: [
                    {
                        key: 'enterprise',
                        path: 'EMEA/enterprise',
                        path_keys: ['EMEA', 'enterprise'],
                        label: 'Enterprise',
                        depth: 1,
                        dimension_key: 'tier',
                        row_count: 2,
                        cells: {
                            '2026/2026-Q1': {
                                revenue: { value: 10000, display_value: 10000, count: 1 },
                                orders: { value: 1, display_value: 1, count: 1 },
                            },
                            '2026/2026-Q2': {
                                revenue: { value: 15000, display_value: 15000, count: 1 },
                                orders: { value: 1, display_value: 1, count: 1 },
                            },
                        },
                        totals: {
                            revenue: { value: 25000, display_value: 25000, count: 2 },
                            orders: { value: 2, display_value: 2, count: 2 },
                        },
                    },
                    {
                        key: '',
                        path: 'EMEA/__null__',
                        path_keys: ['EMEA', ''],
                        label: 'Unassigned',
                        depth: 1,
                        dimension_key: 'tier',
                        row_count: 1,
                        cells: {
                            '2026/2026-Q1': {
                                revenue: { value: 0, display_value: 0, count: 0 },
                                orders: { value: 0, display_value: 0, count: 0 },
                            },
                            '2026/2026-Q2': {
                                revenue: { value: 5000, display_value: 5000, count: 1 },
                                orders: { value: 1, display_value: 1, count: 1 },
                            },
                        },
                        totals: {
                            revenue: { value: 5000, display_value: 5000, count: 1 },
                            orders: { value: 1, display_value: 1, count: 1 },
                        },
                    },
                ],
            },
        ],
        column_totals: {
            '2026/2026-Q1': {
                revenue: { value: 10000, display_value: 10000, count: 1 },
                orders: { value: 1, display_value: 1, count: 1 },
            },
            '2026/2026-Q2': {
                revenue: { value: 20000, display_value: 20000, count: 2 },
                orders: { value: 2, display_value: 2, count: 2 },
            },
        },
        grand_total: {
            revenue: { value: 30000, display_value: 30000, count: 3 },
            orders: { value: 3, display_value: 3, count: 3 },
        },
        matched_rows: 3,
        truncated_rows: false,
        truncated_columns: false,
        truncated_cells: false,
        ...(overrides ?? {}),
    }
}

function makePivotTableStub(options?: {
    isError?: boolean | undefined
    errorMessage?: string | undefined
    filters?: TableQueryState['filters'] | undefined
    pivot?: PivotPayload | null | undefined
}) {
    const retry = vi.fn()
    const clearAllFilters = vi.fn()
    const isError = shallowRef(options?.isError ?? false)
    const error = shallowRef<{ message: string } | null>(
        options?.isError ? { message: options.errorMessage ?? 'Pivot failed' } : null,
    )
    const hasActiveFilters = shallowRef(Object.keys(options?.filters ?? {}).length > 0)
    const queryState = ref<TableQueryState>({
        ...createTablePayload().state,
        filters: options?.filters ?? {},
    })

    const table = {
        isError,
        error,
        hasActiveFilters,
        queryState,
        retry,
        clearAllFilters,
        pivot: shallowRef(options?.pivot ?? null),
    } as unknown as UseServerTableReturn

    return { table, retry, clearAllFilters }
}

function mountPivotView(params: {
    pivot: PivotPayload | null
    viewProps?: PivotViewModeProps
    viewOptions?: Record<string, string | number | boolean | readonly string[] | null>
    isFetching?: boolean
    isPlaceholderData?: boolean
    isError?: boolean
    errorMessage?: string
    filters?: TableQueryState['filters']
}) {
    const payload = createTablePayload({
        schema: {
            name: 'revenue_pivot',
            locale: 'en-US',
            capabilities: { pivot_view: true },
        },
    })
    const stub = makePivotTableStub({
        isError: params.isError,
        errorMessage: params.errorMessage,
        filters: params.filters,
        pivot: params.pivot,
    })

    const wrapper = mount(TablePivotView, {
        props: {
            table: stub.table,
            rows: [],
            schema: payload.schema,
            meta: payload.meta,
            viewProps: params.viewProps ?? makePivotViewProps(),
            viewOptions: params.viewOptions,
            pivot: params.pivot,
            isFetching: params.isFetching ?? false,
            isPlaceholderData: params.isPlaceholderData ?? false,
            resolveCellComponent: () => null,
            invokeCellInteraction: vi.fn(),
            triggerRowAction: vi.fn(),
        },
    })

    return { wrapper, ...stub }
}

describe('PivotView (F5b)', () => {
    beforeEach(() => {
        window.history.replaceState(null, '', '/')
    })

    describe('pure pivot utilities', () => {
        it('computes nested header colSpan/rowSpan accurately for uneven trees', () => {
            const rows = buildPivotHeaderRows([
                {
                    key: '2026',
                    path: '2026',
                    path_keys: ['2026'],
                    label: '2026',
                    depth: 0,
                    dimension_key: 'year',
                    col_span: 2,
                    children: [
                        {
                            key: '2026-Q1',
                            path: '2026/2026-Q1',
                            path_keys: ['2026', '2026-Q1'],
                            label: 'Q1',
                            depth: 1,
                            dimension_key: 'quarter',
                            col_span: 1,
                        },
                        {
                            key: '2026-Q2',
                            path: '2026/2026-Q2',
                            path_keys: ['2026', '2026-Q2'],
                            label: 'Q2',
                            depth: 1,
                            dimension_key: 'quarter',
                            col_span: 1,
                        },
                    ],
                },
                {
                    key: '2025',
                    path: '2025',
                    path_keys: ['2025'],
                    label: '2025',
                    depth: 0,
                    dimension_key: 'year',
                    col_span: 1,
                },
            ])

            expect(rows).toHaveLength(2)
            expect(rows[0]).toMatchObject([
                { node: { key: '2026' }, colSpan: 2, rowSpan: 1 },
                { node: { key: '2025' }, colSpan: 1, rowSpan: 2 },
            ])
            expect(rows[1]).toMatchObject([
                { node: { key: '2026-Q1' }, colSpan: 1, rowSpan: 1 },
                { node: { key: '2026-Q2' }, colSpan: 1, rowSpan: 1 },
            ])
        })

        it('flattens pivot rows respecting collapsed ancestor paths', () => {
            const pivot = makeNestedPivotPayload()
            const expanded = flattenPivotRows(pivot.rows, new Set())
            expect(expanded.map((entry) => entry.node.path)).toEqual([
                'EMEA',
                'EMEA/enterprise',
                'EMEA/__null__',
            ])

            const collapsed = flattenPivotRows(pivot.rows, new Set(['EMEA']))
            expect(collapsed.map((entry) => entry.node.path)).toEqual(['EMEA'])
            expect(collapsed[0]?.isCollapsed).toBe(true)
        })

        it('formats percentage, null/zero-denominator, and segregated multi-currency pivot cells', () => {
            const moneyMeasure = makePivotViewProps().measures[0]!
            expect(
                formatPivotCellValue(
                    { value: 12500, display_value: 12500 },
                    moneyMeasure,
                    'value',
                    'en-US',
                ),
            ).toBe('$125.00')
            expect(
                formatPivotCellValue(
                    { value: 10000, display_value: 33.33 },
                    moneyMeasure,
                    'pct_row',
                    'en-US',
                ),
            ).toBe('33.33%')
            expect(
                formatPivotCellValue(
                    { value: 0, display_value: null },
                    moneyMeasure,
                    'pct_grand_total',
                    'en-US',
                ),
            ).toBe('—')
            expect(
                formatPivotCellValue(
                    { value: { USD: 10000, EUR: 5000 }, display_value: null },
                    moneyMeasure,
                    'value',
                    'en-US',
                ),
            ).toBe('$100.00 · €50.00')
        })

        it('builds drill-through filters and fails closed on Unassigned segments or disabled drill-through', () => {
            const viewProps = makePivotViewProps()
            const pivot = makeNestedPivotPayload()
            const row = pivot.rows[0]!.children![0]!
            const col = pivot.leaf_columns[1]!

            const drill = buildPivotDrillThrough(
                row,
                col,
                pivot.active_rows,
                pivot.active_cols,
                viewProps.dimensions,
                true,
                { owner: 'alice' },
            )
            expect(drill).not.toBeNull()
            expect(drill?.filters).toEqual({
                region: 'EMEA',
                tier: ['enterprise'],
                created_at: { from: '2026-04-01', to: '2026-06-30' },
            })
            expect(drill?.queryParams).toEqual({
                mode: 'table',
                page: '1',
                'filters[owner]': 'alice',
                'filters[region]': 'EMEA',
                'filters[tier][]': ['enterprise'],
                'filters[created_at][from]': '2026-04-01',
                'filters[created_at][to]': '2026-06-30',
            })

            // Unassigned segment fails closed
            const unassignedRow = pivot.rows[0]!.children![1]!
            expect(
                buildPivotDrillThrough(
                    unassignedRow,
                    col,
                    pivot.active_rows,
                    pivot.active_cols,
                    viewProps.dimensions,
                    true,
                ),
            ).toBeNull()

            // Disabled drill-through fails closed
            expect(
                buildPivotDrillThrough(
                    row,
                    col,
                    pivot.active_rows,
                    pivot.active_cols,
                    viewProps.dimensions,
                    false,
                ),
            ).toBeNull()
        })

        it('normalizes pivot view_options keeping rows and cols strictly disjoint and at least one measure', () => {
            const viewProps = makePivotViewProps()
            const next = buildNormalizedPivotViewOptions(
                {
                    rows: ['region'],
                    cols: ['tier', 'quarter'],
                    measures: ['revenue'],
                    calc: 'value',
                },
                viewProps,
                { rows: ['region', 'tier'], measures: [] },
            )
            expect(next['rows']).toEqual(['region', 'tier'])
            expect(next['cols']).toEqual(['quarter']) // 'tier' dropped from cols
            expect(next['measures']).toEqual(['revenue']) // fallback prevents empty measures
        })
    })

    describe('TablePivotView component', () => {
        it('renders nested colSpan/rowSpan headers, collapsible row tree, totals, and grand total', async () => {
            const { wrapper } = mountPivotView({ pivot: makeNestedPivotPayload() })

            // Corner header spans 2 column header rows + 1 measure sub-header row = 3
            const cornerTh = wrapper.find('thead tr:first-child th:first-child')
            expect(cornerTh.attributes('rowspan')).toBe('3')

            // Year 2026 spans 2 leaf cols * 2 measures = 4 columns
            const yearTh = wrapper.find('thead tr:first-child th:nth-child(2)')
            expect(yearTh.attributes('colspan')).toBe('4')
            expect(yearTh.attributes('scope')).toBe('colgroup')
            expect(yearTh.text()).toContain('2026')

            // Totals
            expect(wrapper.find('[data-tabula-pivot-row-total="EMEA|revenue"]').text()).toBe('$300.00')
            expect(wrapper.find('[data-tabula-pivot-col-total="2026/2026-Q2|revenue"]').text()).toBe('$200.00')
            expect(wrapper.find('[data-tabula-pivot-grand-total="revenue"]').text()).toBe('$300.00')
            expect(wrapper.find('[data-tabula-pivot-grand-total="orders"]').text()).toBe('3')

            // Collapse EMEA row tree
            expect(wrapper.find('[data-tabula-pivot-row="EMEA/enterprise"]').exists()).toBe(true)
            await wrapper.find('[data-tabula-pivot-toggle="EMEA"]').trigger('click')
            expect(wrapper.find('[data-tabula-pivot-toggle="EMEA"]').attributes('aria-expanded')).toBe('false')
            expect(wrapper.find('[data-tabula-pivot-row="EMEA/enterprise"]').exists()).toBe(false)
            expect(wrapper.find('[data-tabula-pivot-row="EMEA/__null__"]').exists()).toBe(false)

            // Re-expand EMEA
            await wrapper.find('[data-tabula-pivot-toggle="EMEA"]').trigger('click')
            expect(wrapper.find('[data-tabula-pivot-row="EMEA/enterprise"]').exists()).toBe(true)
        })

        it('renders percentage calculations including em-dash for null denominator', () => {
            const pivot = makeNestedPivotPayload({
                calculation: 'pct_row',
                rows: [
                    {
                        key: 'EMEA',
                        path: 'EMEA',
                        path_keys: ['EMEA'],
                        label: 'EMEA',
                        depth: 0,
                        dimension_key: 'region',
                        row_count: 2,
                        cells: {
                            '2026/2026-Q1': {
                                revenue: { value: 10000, display_value: 25, count: 1 },
                                orders: { value: 1, display_value: null, count: 0 },
                            },
                            '2026/2026-Q2': {
                                revenue: { value: 30000, display_value: 75, count: 1 },
                                orders: { value: 1, display_value: 100, count: 1 },
                            },
                        },
                        totals: {
                            revenue: { value: 40000, display_value: 100, count: 2 },
                            orders: { value: 2, display_value: 100, count: 2 },
                        },
                    },
                ],
            })

            const { wrapper } = mountPivotView({
                pivot,
                viewOptions: { calc: 'pct_row' },
            })

            expect(wrapper.find('[data-tabula-pivot-cell="EMEA|2026/2026-Q1|revenue"]').text()).toBe('25.00%')
            expect(wrapper.find('[data-tabula-pivot-cell="EMEA|2026/2026-Q2|revenue"]').text()).toBe('75.00%')
            expect(wrapper.find('[data-tabula-pivot-row-total="EMEA|revenue"]').text()).toBe('100.00%')
            // Zero-count cell renders non-clickable em-dash
            expect(wrapper.find('tbody tr td:nth-of-type(2)').text()).toBe('—')
        })

        it('renders truncation, error, unsupported datasource, empty, initial loading, and refetching states', async () => {
            // Truncation banner
            const truncated = mountPivotView({
                pivot: makeNestedPivotPayload({
                    truncated_rows: true,
                    truncated_columns: true,
                    truncated_cells: true,
                }),
            })
            const banner = truncated.wrapper.find('[data-tabula-pivot-truncated]')
            expect(banner.exists()).toBe(true)
            expect(banner.attributes('role')).toBe('status')
            expect(banner.text()).toContain('Pivot rows truncated')
            expect(banner.text()).toContain('Pivot columns truncated')
            expect(banner.text()).toContain('Pivot cells truncated')

            // Error state
            const errored = mountPivotView({
                pivot: null,
                isError: true,
                errorMessage: 'Database timeout',
            })
            expect(errored.wrapper.find('[data-tabula-pivot-error]').text()).toContain('Database timeout')
            await errored.wrapper.find('[data-tabula-pivot-error] button').trigger('click')
            expect(errored.retry).toHaveBeenCalledTimes(1)

            // Unsupported datasource state
            const unsupported = mountPivotView({
                pivot: makeNestedPivotPayload({
                    unsupported_reason: 'unsupported_datasource',
                }),
            })
            expect(unsupported.wrapper.find('[data-tabula-pivot-unsupported]').exists()).toBe(true)

            // Empty state (unfiltered shows pivot.empty copy)
            const emptyUnfiltered = mountPivotView({
                pivot: makeNestedPivotPayload({ matched_rows: 0, rows: [] }),
                filters: {},
            })
            expect(emptyUnfiltered.wrapper.find('[data-tabula-pivot-empty]').exists()).toBe(true)
            expect(emptyUnfiltered.wrapper.find('[data-tabula-pivot-empty]').text()).toContain(
                'No data matches the current pivot configuration.',
            )

            // Empty state (filtered shows Clear filters button and clears on click)
            const emptyFiltered = mountPivotView({
                pivot: makeNestedPivotPayload({ matched_rows: 0, rows: [] }),
                filters: { region: 'ANTARCTICA' },
            })
            expect(emptyFiltered.wrapper.find('[data-tabula-pivot-empty]').text()).toContain(
                'No matching records',
            )
            await emptyFiltered.wrapper.find('[data-tabula-pivot-empty] button').trigger('click')
            expect(emptyFiltered.clearAllFilters).toHaveBeenCalledTimes(1)

            // Initial loading skeleton
            const loading = mountPivotView({ pivot: null, isFetching: true })
            expect(loading.wrapper.find('[data-tabula-pivot-skeleton]').exists()).toBe(true)
            expect(loading.wrapper.find('[data-tabula-pivot-skeleton]').attributes('aria-busy')).toBe('true')

            // Refetching dims matrix
            const refetching = mountPivotView({
                pivot: makeNestedPivotPayload(),
                isFetching: true,
                isPlaceholderData: true,
            })
            const region = refetching.wrapper.find('[role="region"]')
            expect(region.attributes('aria-busy')).toBe('true')
            expect(region.classes()).toContain('opacity-60')
        })

        it('emits update:view-options from axis, measure, and calc controls and drill-through on cell click', async () => {
            const { wrapper } = mountPivotView({
                pivot: makeNestedPivotPayload(),
                viewOptions: {
                    rows: ['region', 'tier'],
                    cols: ['year', 'quarter'],
                    measures: ['revenue'],
                    calc: 'value',
                },
            })

            // Move row dim 'tier' up
            await wrapper.find('[data-tabula-pivot-row-dim="tier"] button[aria-label="Move Tier up"]').trigger('click')
            expect(wrapper.emitted('update:view-options')?.[0]).toEqual([
                {
                    rows: ['tier', 'region'],
                    cols: ['year', 'quarter'],
                    measures: ['revenue'],
                    calc: 'value',
                },
            ])

            // Remove column dim 'quarter'
            await wrapper.find('[data-tabula-pivot-col-dim="quarter"] button[aria-label="Remove column dimension Quarter"]').trigger('click')
            expect(wrapper.emitted('update:view-options')?.[1]).toEqual([
                {
                    rows: ['region', 'tier'],
                    cols: ['year'],
                    measures: ['revenue'],
                    calc: 'value',
                },
            ])

            // Add measure 'orders'
            await wrapper.find('[data-tabula-pivot-measure="orders"]').trigger('click')
            expect(wrapper.emitted('update:view-options')?.[2]).toEqual([
                {
                    rows: ['region', 'tier'],
                    cols: ['year', 'quarter'],
                    measures: ['revenue', 'orders'],
                    calc: 'value',
                },
            ])

            // Change calculation to pct_col
            await wrapper.find('[data-tabula-pivot-calc]').setValue('pct_col')
            expect(wrapper.emitted('update:view-options')?.[3]).toEqual([
                {
                    rows: ['region', 'tier'],
                    cols: ['year', 'quarter'],
                    measures: ['revenue'],
                    calc: 'pct_col',
                },
            ])

            // Click drillable cell
            await wrapper.find('[data-tabula-pivot-cell="EMEA/enterprise|2026/2026-Q2|revenue"]').trigger('click')
            expect(wrapper.emitted('drill-through')?.[0]).toEqual([
                {
                    filters: {
                        region: 'EMEA',
                        tier: ['enterprise'],
                        created_at: { from: '2026-04-01', to: '2026-06-30' },
                    },
                    queryParams: {
                        mode: 'table',
                        page: '1',
                        'filters[region]': 'EMEA',
                        'filters[tier][]': ['enterprise'],
                        'filters[created_at][from]': '2026-04-01',
                        'filters[created_at][to]': '2026-06-30',
                    },
                    rowKeys: ['EMEA', 'enterprise'],
                    colKeys: ['2026', '2026-Q2'],
                    measureKey: 'revenue',
                },
            ])

            // Unassigned row cell is a plain non-interactive span (no button role / no aria-disabled)
            expect(wrapper.find('[data-tabula-pivot-cell="EMEA/__null__|2026/2026-Q2|revenue"]').exists()).toBe(false)
            const unassignedRow = wrapper.find('[data-tabula-pivot-row="EMEA/__null__"]')
            expect(unassignedRow.find('td button').exists()).toBe(false)
            expect(unassignedRow.find('[aria-disabled]').exists()).toBe(false)
            expect(unassignedRow.find('td span').exists()).toBe(true)
        })
    })

    describe('useServerTable & DataTable pivot integration', () => {
        it('commits setViewOptions and drillThroughPivotCell each as a single transport GET request', async () => {
            const transport = createMockTransport()
            const pivotData = makeNestedPivotPayload()
            const initial: TableInitialPayload = {
                ...createTablePayload({
                    schema: {
                        name: 'orders_pivot_srv',
                        capabilities: { pivot_view: true },
                        view_modes: [
                            {
                                key: 'table',
                                label: 'Table',
                                icon: 'columns',
                                component: 'tabula:view-table',
                                default: false,
                                props: {},
                            },
                            {
                                key: 'pivot',
                                label: 'Pivot',
                                icon: 'pivot',
                                component: 'tabula:view-pivot',
                                default: true,
                                props: makePivotViewProps() as unknown as Record<string, unknown>,
                            },
                        ],
                    },
                    state: {
                        mode: 'pivot',
                        page: 3,
                        view_options: {
                            rows: ['region'],
                            cols: ['year'],
                            measures: ['revenue'],
                            calc: 'value',
                        },
                    },
                }),
                pivot: pivotData,
            }

            const scope = effectScope()
            let table!: UseServerTableReturn
            scope.run(() => {
                table = useServerTable(initial, {
                    transport,
                    builtInViewModes,
                    syncUrl: false,
                })
            })

            try {
                expect(table.pivot.value).toEqual(pivotData)

                table.setViewOptions({
                    rows: ['region', 'tier'],
                    cols: ['year', 'quarter'],
                    measures: ['revenue', 'orders'],
                    calc: 'pct_row',
                })
                await flushPromises()

                expect(transport.getCalls).toHaveLength(1)
                expect(transport.getCalls[0]?.state.page).toBe(1)
                expect(transport.getCalls[0]?.state.view_options).toEqual({
                    calc: 'pct_row',
                    cols: ['year', 'quarter'],
                    measures: ['revenue', 'orders'],
                    rows: ['region', 'tier'],
                })
                expect(transport.getCalls[0]?.include).toContain('pivot')

                // Calling setViewOptions with logically identical options does NOT refetch
                table.setViewOptions({
                    rows: ['region', 'tier'],
                    cols: ['year', 'quarter'],
                    measures: ['revenue', 'orders'],
                    calc: 'pct_row',
                })
                await flushPromises()
                expect(transport.getCalls).toHaveLength(1)

                // drillThroughPivotCell commits mode='table' + composed filters in a single GET
                table.drillThroughPivotCell({
                    filters: {
                        region: 'EMEA',
                        tier: ['enterprise'],
                    },
                    queryParams: {},
                    rowKeys: ['EMEA', 'enterprise'],
                    colKeys: ['2026', '2026-Q2'],
                    measureKey: 'revenue',
                })
                await flushPromises()

                expect(transport.getCalls).toHaveLength(2)
                expect(transport.getCalls[1]?.state.mode).toBe('table')
                expect(transport.getCalls[1]?.state.page).toBe(1)
                expect(transport.getCalls[1]?.state.filters).toEqual({
                    region: 'EMEA',
                    tier: ['enterprise'],
                })
            } finally {
                scope.stop()
            }
        })

        it('mounts lazy TablePivotView inside DataTable and handles drill-through back to table mode', async () => {
            const transport = createMockTransport()
            const pivotData = makeNestedPivotPayload()
            const initial: TableInitialPayload = {
                ...createTablePayload({
                    schema: {
                        name: 'orders_dt_pivot',
                        capabilities: { pivot_view: true },
                        view_modes: [
                            {
                                key: 'table',
                                label: 'Table',
                                icon: 'columns',
                                component: 'tabula:view-table',
                                default: false,
                                props: {},
                            },
                            {
                                key: 'pivot',
                                label: 'Pivot',
                                icon: 'pivot',
                                component: 'tabula:view-pivot',
                                default: true,
                                props: makePivotViewProps() as unknown as Record<string, unknown>,
                            },
                        ],
                    },
                    columns: [createColumnSchema({ key: 'region', label: 'Region' })],
                    rows: [createTableRow({ _key: 'r1', cells: { region: 'EMEA' } })],
                    state: { mode: 'pivot' },
                }),
                pivot: pivotData,
            }

            const wrapper = mount(DataTable, {
                props: { initial, transport, options: { syncUrl: false } },
            })
            await vi.dynamicImportSettled()
            await flushPromises()

            expect(wrapper.find('[data-tabula-pivot-view]').exists()).toBe(true)

            await wrapper.find('[data-tabula-pivot-cell="EMEA/enterprise|2026/2026-Q1|revenue"]').trigger('click')
            await vi.dynamicImportSettled()
            await flushPromises()

            expect(transport.getCalls).toHaveLength(1)
            expect(transport.getCalls[0]?.state.mode).toBe('table')
            expect(transport.getCalls[0]?.state.filters).toEqual({
                region: 'EMEA',
                tier: ['enterprise'],
                created_at: { from: '2026-01-01', to: '2026-03-31' },
            })
        })
    })

    describe('urlQueryState array view_options round-trip', () => {
        it('serializes and parses array view_options, numeric indices, and strips prototype-pollution keys', () => {
            const payload = createTablePayload({
                schema: {
                    name: 'pivot_url',
                    capabilities: { pivot_view: true },
                    view_modes: [
                        {
                            key: 'table',
                            label: 'Table',
                            icon: 'columns',
                            component: 'tabula:view-table',
                            default: true,
                            props: {},
                        },
                        {
                            key: 'pivot',
                            label: 'Pivot',
                            icon: 'pivot',
                            component: 'tabula:view-pivot',
                            default: false,
                            props: {},
                        },
                    ],
                },
            })

            const queryState: TableQueryState = {
                ...payload.state,
                mode: 'pivot',
                view_options: {
                    rows: ['region', 'tier'],
                    cols: ['quarter'],
                    measures: ['revenue', 'orders'],
                    calc: 'pct_row',
                },
            }

            const params = serializeUrlQueryParams(queryState, payload.schema)
            const qs = formatQueryString(params)
            expect(qs).toContain('mode=pivot')
            expect(qs).toContain('view_options[rows][]=region')
            expect(qs).toContain('view_options[rows][]=tier')
            expect(qs).toContain('view_options[cols][]=quarter')
            expect(qs).toContain('view_options[measures][]=revenue')
            expect(qs).toContain('view_options[measures][]=orders')
            expect(qs).toContain('view_options[calc]=pct_row')

            const parsed = parseUrlQueryState(`?${qs}`, payload.schema, payload.state)
            expect(parsed.mode).toBe('pivot')
            expect(parsed.view_options).toEqual({
                rows: ['region', 'tier'],
                cols: ['quarter'],
                measures: ['revenue', 'orders'],
                calc: 'pct_row',
            })

            // Indexed bracket array syntax + prototype pollution keys stripped
            const indexed = parseUrlQueryState(
                '?mode=pivot&view_options[rows][0]=region&view_options[rows][1]=tier&view_options[__proto__]=evil&view_options[constructor]=bad',
                payload.schema,
                payload.state,
            )
            expect(indexed.view_options).toEqual({ rows: ['region', 'tier'] })
            expect(Object.hasOwn(indexed.view_options ?? {}, '__proto__')).toBe(false)
            expect(Object.hasOwn(indexed.view_options ?? {}, 'constructor')).toBe(false)
        })
    })
})

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { computed, effectScope, ref, shallowRef } from 'vue'
import TableChartRenderer from '../../resources/js/components/TableChartRenderer.vue'
import TableChartStrip from '../../resources/js/components/TableChartStrip.vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import {
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import type { UseServerTableReturn } from '../../resources/js/types/components'
import type { FilterValue } from '../../resources/js/types/state'
import type { TableHttpClient } from '../../resources/js/types/transport'
import type { TableChartPoint, TableChartSeries } from '../../resources/js/types/wire'
import {
    OTHER_BUCKET_KEY,
    buildClearChartCrossFilterPatch,
    dateBucketKeyToRange,
    isChartPointActive,
    isChartPointInteractive,
    resolveActiveChartCompositeKeys,
    resolveChartPointFilterPatch,
    resolveCompositeChartPointFilterPatch,
    toChartCompositeKey,
} from '../../resources/js/utils/chartCrossFilter'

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

function makeStatusSeries(overrides?: Partial<TableChartSeries>): TableChartSeries & {
    points: TableChartPoint[]
} {
    const points: TableChartPoint[] = [
        { key: 'paid', label: 'Paid', value: 12 },
        { key: 'pending', label: 'Pending', value: 5 },
        { key: '', label: 'Unassigned', value: 2 },
        { key: OTHER_BUCKET_KEY, label: 'Other', value: 4 },
    ]
    return {
        key: 'by_status',
        label: 'Orders by Status',
        type: 'bar',
        meta: {
            cross_filter: {
                enabled: true,
                filter_key: 'status',
                filter_type: 'multi_select',
            },
        },
        ...(overrides ?? {}),
        points: overrides?.points ?? points,
    }
}

function makeChartStripTableStub(params: {
    series: Record<string, TableChartSeries>
    filters?: Record<string, FilterValue>
    isArchiveMode?: boolean
}) {
    const filtersRef = shallowRef<Record<string, FilterValue>>(params.filters ?? {})
    const toggleChartCrossFilter = vi.fn()
    const clearChartCrossFilter = vi.fn()

    const payload = createTablePayload({
        schema: {
            name: 'charts_strip_test',
            charts_enabled: true,
            capabilities: { chart_cross_filter: true },
        },
        charts: params.series,
    })

    const table = {
        schema: ref(payload.schema),
        charts: computed(() => params.series),
        composedCharts: shallowRef([]),
        isChartsExpanded: shallowRef(true),
        isFetching: shallowRef(false),
        frozenSnapshots: {
            isArchiveMode: computed(() => params.isArchiveMode ?? false),
        },
        toggleCharts: vi.fn(),
        toggleChartCrossFilter,
        clearChartCrossFilter,
        getActiveChartBucketKeys: vi.fn((s: TableChartSeries) => {
            const cf = s.meta?.cross_filter
            if (!cf) return []
            const active = filtersRef.value[cf.filter_key]
            if (Array.isArray(active)) return active.map(String)
            if (typeof active === 'string') return [active]
            return []
        }),
        isChartCrossFilterActive: vi.fn((s: TableChartSeries) => {
            const cf = s.meta?.cross_filter
            if (!cf) return false
            const val = filtersRef.value[cf.filter_key]
            return Array.isArray(val) ? val.length > 0 : val !== undefined && val !== null && val !== ''
        }),
        updateComposedChartType: vi.fn(),
        removeComposedChart: vi.fn(),
    } as unknown as UseServerTableReturn

    return { table, toggleChartCrossFilter, clearChartCrossFilter, filtersRef }
}

describe('Click-to-Cross-Filter Charts (F6)', () => {
    beforeEach(() => {
        window.history.replaceState(null, '', '/')
    })

    describe('dateBucketKeyToRange', () => {
        it('handles day, ISO week (cross-year & week-53), month (leap year), quarter, and year', () => {
            // Day
            expect(dateBucketKeyToRange('2026-03-15', 'day')).toEqual({
                from: '2026-03-15',
                to: '2026-03-15',
            })
            expect(dateBucketKeyToRange('2026-02-29', 'day')).toBeNull()
            expect(dateBucketKeyToRange('2026-13-01', 'day')).toBeNull()

            // ISO Week: cross-year week 1 of 2026 starts Mon 2025-12-29
            expect(dateBucketKeyToRange('2026-W01', 'week')).toEqual({
                from: '2025-12-29',
                to: '2026-01-04',
            })
            // Valid ISO week 53 years
            expect(dateBucketKeyToRange('2026-W53', 'week')).toEqual({
                from: '2026-12-28',
                to: '2027-01-03',
            })
            expect(dateBucketKeyToRange('2020-W53', 'week')).toEqual({
                from: '2020-12-28',
                to: '2021-01-03',
            })
            // Invalid ISO week 53 & out-of-range
            expect(dateBucketKeyToRange('2025-W53', 'week')).toBeNull()
            expect(dateBucketKeyToRange('2026-W54', 'week')).toBeNull()

            // Month (leap vs non-leap)
            expect(dateBucketKeyToRange('2024-02', 'month')).toEqual({
                from: '2024-02-01',
                to: '2024-02-29',
            })
            expect(dateBucketKeyToRange('2026-02', 'month')).toEqual({
                from: '2026-02-01',
                to: '2026-02-28',
            })
            expect(dateBucketKeyToRange('2026-04', 'month')).toEqual({
                from: '2026-04-01',
                to: '2026-04-30',
            })

            // Quarter
            expect(dateBucketKeyToRange('2024-Q1', 'quarter')).toEqual({
                from: '2024-01-01',
                to: '2024-03-31',
            })
            expect(dateBucketKeyToRange('2026-Q4', 'quarter')).toEqual({
                from: '2026-10-01',
                to: '2026-12-31',
            })

            // Year
            expect(dateBucketKeyToRange('2026', 'year')).toEqual({
                from: '2026-01-01',
                to: '2026-12-31',
            })

            // Malformed / empty
            expect(dateBucketKeyToRange('', 'month')).toBeNull()
            expect(dateBucketKeyToRange('not-a-date', 'quarter')).toBeNull()
        })
    })

    describe('fail-closed rules, MultiSelectFilter toggle (Decision #2), and composite multi-series', () => {
        it('fails closed on missing cross_filter, __tabula_other__, empty/null keys, undefined key, and unresolved transforms', () => {
            const noMetaPoint: TableChartPoint = { key: 'paid', label: 'Paid', value: 1 }
            const noMeta: TableChartSeries = {
                key: 's1',
                label: 'No Meta',
                type: 'bar',
                points: [noMetaPoint],
            }
            expect(isChartPointInteractive(noMeta, noMetaPoint)).toBe(false)
            expect(resolveChartPointFilterPatch(noMeta, noMetaPoint, {})).toBeNull()

            const statusSeries = makeStatusSeries()
            expect(isChartPointInteractive(statusSeries, { key: OTHER_BUCKET_KEY, label: 'Other', value: 4 })).toBe(false)
            expect(isChartPointInteractive(statusSeries, { key: '', label: 'Unassigned', value: 2 })).toBe(false)
            expect(isChartPointInteractive(statusSeries, { label: 'Missing Key', value: 3 })).toBe(false)
            expect(isChartPointInteractive(statusSeries, { key: 'paid', label: 'Paid', value: 12 })).toBe(true)

            // Transform without explicit filter_value fails closed; with filter_value works even on empty key
            const noValuePoint: TableChartPoint = { key: 'raw', label: 'No Value', value: 1 }
            const explicitUnassignedPoint: TableChartPoint = {
                key: '',
                label: 'Explicit Unassigned',
                value: 2,
                filter_value: 'none',
            }
            const transformSeries: TableChartSeries = {
                key: 't1',
                label: 'Transformed',
                type: 'bar',
                points: [noValuePoint, explicitUnassignedPoint],
                meta: {
                    cross_filter: {
                        enabled: true,
                        filter_key: 'bucket',
                        filter_type: 'select',
                        has_transform: true,
                    },
                },
            }
            expect(isChartPointInteractive(transformSeries, noValuePoint)).toBe(false)
            expect(isChartPointInteractive(transformSeries, explicitUnassignedPoint)).toBe(true)
            expect(resolveChartPointFilterPatch(transformSeries, explicitUnassignedPoint, {})).toEqual({
                bucket: 'none',
            })
        })

        it('toggles MultiSelectFilter array membership on plain click (Decision #2)', () => {
            const series = makeStatusSeries()
            const paid = series.points[0]!
            const pending = series.points[1]!

            expect(resolveChartPointFilterPatch(series, paid, {})).toEqual({
                status: ['paid'],
            })
            expect(resolveChartPointFilterPatch(series, pending, { status: ['paid'] })).toEqual({
                status: ['paid', 'pending'],
            })
            expect(
                resolveChartPointFilterPatch(series, paid, { status: ['paid', 'pending'] }),
            ).toEqual({
                status: ['pending'],
            })
            expect(resolveChartPointFilterPatch(series, pending, { status: ['pending'] })).toEqual({
                status: undefined,
            })
        })

        it('supports scalar select, boolean, and date_range toggle on/off', () => {
            const emeaPoint: TableChartPoint = { key: 'EMEA', label: 'EMEA', value: 10 }
            const selectSeries: TableChartSeries = {
                key: 's_sel',
                label: 'Region',
                type: 'bar',
                points: [emeaPoint],
                meta: {
                    cross_filter: { enabled: true, filter_key: 'region', filter_type: 'select' },
                },
            }
            expect(resolveChartPointFilterPatch(selectSeries, emeaPoint, {})).toEqual({
                region: 'EMEA',
            })
            expect(
                resolveChartPointFilterPatch(selectSeries, emeaPoint, {
                    region: 'EMEA',
                }),
            ).toEqual({ region: undefined })

            const boolPoint: TableChartPoint = { key: '1', label: 'Yes', value: 4 }
            const boolSeries: TableChartSeries = {
                key: 's_bool',
                label: 'Active',
                type: 'donut',
                points: [boolPoint],
                meta: {
                    cross_filter: { enabled: true, filter_key: 'active', filter_type: 'boolean' },
                },
            }
            expect(resolveChartPointFilterPatch(boolSeries, boolPoint, {})).toEqual({
                active: true,
            })
            expect(
                resolveChartPointFilterPatch(boolSeries, boolPoint, { active: true }),
            ).toEqual({ active: undefined })

            const datePoint: TableChartPoint = { key: '2024-02', label: 'Feb 2024', value: 9 }
            const dateSeries: TableChartSeries = {
                key: 's_date',
                label: 'By Month',
                type: 'line',
                points: [datePoint],
                meta: {
                    cross_filter: {
                        enabled: true,
                        filter_key: 'created_at',
                        filter_type: 'date_range',
                        date_bucket: 'month',
                    },
                },
            }
            const range = { from: '2024-02-01', to: '2024-02-29' }
            expect(resolveChartPointFilterPatch(dateSeries, datePoint, {})).toEqual({
                created_at: range,
            })
            expect(
                resolveChartPointFilterPatch(dateSeries, datePoint, {
                    created_at: range,
                }),
            ).toEqual({ created_at: undefined })
        })

        it('computes composite multi-series filter patch and clear patch atomically', () => {
            const q1Point: TableChartPoint = { key: '2026-Q1', label: 'Q1', value: 100 }
            const emeaSeries: TableChartSeries = {
                key: 'emea',
                label: 'EMEA',
                type: 'bar',
                points: [q1Point],
                meta: {
                    cross_filter: {
                        enabled: true,
                        filter_key: 'created_at',
                        filter_type: 'date_range',
                        date_bucket: 'quarter',
                    },
                    series_cross_filter: {
                        enabled: true,
                        filter_key: 'region',
                        filter_type: 'select',
                        series_value: 'EMEA',
                    },
                },
            }
            const apacSeries: TableChartSeries = {
                ...emeaSeries,
                key: 'apac',
                label: 'APAC',
                meta: {
                    ...emeaSeries.meta,
                    series_cross_filter: {
                        enabled: true,
                        filter_key: 'region',
                        filter_type: 'select',
                        series_value: 'APAC',
                    },
                },
            }

            const patch = resolveCompositeChartPointFilterPatch(emeaSeries, q1Point, {})
            expect(patch).toEqual({
                created_at: { from: '2026-01-01', to: '2026-03-31' },
                region: 'EMEA',
            })

            const activeFilters: Record<string, FilterValue> = {
                created_at: { from: '2026-01-01', to: '2026-03-31' },
                region: 'EMEA',
            }
            expect(isChartPointActive(emeaSeries, q1Point, activeFilters)).toBe(true)
            expect(isChartPointActive(apacSeries, q1Point, activeFilters)).toBe(false)
            expect(resolveActiveChartCompositeKeys([emeaSeries, apacSeries], activeFilters)).toEqual([
                toChartCompositeKey('emea', '2026-Q1'),
            ])

            // Clicking the active composite point toggles both keys off
            expect(
                resolveCompositeChartPointFilterPatch(emeaSeries, q1Point, activeFilters),
            ).toEqual({
                created_at: undefined,
                region: undefined,
            })

            expect(buildClearChartCrossFilterPatch([emeaSeries, apacSeries])).toEqual({
                created_at: undefined,
                region: undefined,
            })
        })
    })

    describe('TableChartRenderer SVG keyboard, ARIA, highlight/dimming & multi-series', () => {
        it('supports Enter/Space, role=button, aria-pressed, dims inactive bars, and ignores __tabula_other__/empty', async () => {
            const series = makeStatusSeries()
            const wrapper = mount(TableChartRenderer, {
                props: {
                    series,
                    interactive: true,
                    activeKeys: ['paid'],
                },
            })

            const paidBar = wrapper.find('rect[data-tabula-chart-point-key="paid"]')
            const pendingBar = wrapper.find('rect[data-tabula-chart-point-key="pending"]')
            const nullBar = wrapper.find(`rect[data-tabula-chart-point-key=""]`)
            const otherBar = wrapper.find(`rect[data-tabula-chart-point-key="${OTHER_BUCKET_KEY}"]`)

            expect(paidBar.attributes('role')).toBe('button')
            expect(paidBar.attributes('tabindex')).toBe('0')
            expect(paidBar.attributes('aria-pressed')).toBe('true')
            expect(paidBar.attributes('opacity')).toBe('1')
            expect(paidBar.attributes('data-tabula-chart-active')).toBe('true')

            expect(wrapper.find('svg[data-tabula-chart-svg="bar"]').attributes('role')).toBe('group')
            expect(pendingBar.attributes('role')).toBe('button')
            expect(pendingBar.attributes('aria-pressed')).toBe('false')
            expect(pendingBar.attributes('opacity')).toBe('0.72')

            // Empty & __tabula_other__ are non-interactive
            expect(nullBar.attributes('role')).toBeUndefined()
            expect(nullBar.attributes('tabindex')).toBeUndefined()
            expect(otherBar.attributes('role')).toBeUndefined()
            expect(otherBar.attributes('tabindex')).toBeUndefined()

            await otherBar.trigger('click')
            await nullBar.trigger('keydown', { key: 'Enter' })
            expect(wrapper.emitted('selectPoint')).toBeUndefined()

            // Enter & Space emit selectPoint with preventDefault
            const enterEvent = new KeyboardEvent('keydown', { key: 'Enter', cancelable: true })
            paidBar.element.dispatchEvent(enterEvent)
            expect(enterEvent.defaultPrevented).toBe(true)

            const spaceEvent = new KeyboardEvent('keydown', { key: ' ', cancelable: true })
            pendingBar.element.dispatchEvent(spaceEvent)
            expect(spaceEvent.defaultPrevented).toBe(true)

            expect(wrapper.emitted('selectPoint')).toHaveLength(2)
            expect(wrapper.emitted('selectPoint')?.[0]?.[0]).toMatchObject({
                seriesKey: 'by_status',
                point: { key: 'paid' },
            })
            expect(wrapper.emitted('selectPoint')?.[1]?.[0]).toMatchObject({
                seriesKey: 'by_status',
                point: { key: 'pending' },
            })
        })

        it('highlights only matching composite bar in multi-series grouped bar chart and supports donut keyboard', async () => {
            const sA: TableChartSeries = {
                key: 'emea',
                label: 'EMEA',
                type: 'bar',
                points: [{ key: 'Q1', label: 'Q1', value: 10 }],
                meta: {
                    cross_filter: { enabled: true, filter_key: 'quarter', filter_type: 'select' },
                    series_cross_filter: {
                        enabled: true,
                        filter_key: 'region',
                        filter_type: 'select',
                        series_value: 'EMEA',
                    },
                },
            }
            const sB: TableChartSeries = {
                ...sA,
                key: 'apac',
                label: 'APAC',
                meta: {
                    cross_filter: { enabled: true, filter_key: 'quarter', filter_type: 'select' },
                    series_cross_filter: {
                        enabled: true,
                        filter_key: 'region',
                        filter_type: 'select',
                        series_value: 'APAC',
                    },
                },
            }

            const multiWrapper = mount(TableChartRenderer, {
                props: {
                    multiSeries: [sA, sB],
                    chartType: 'bar',
                    interactive: true,
                    activeCompositeKeys: [toChartCompositeKey('emea', 'Q1')],
                },
            })

            const emeaBar = multiWrapper.find(
                'rect[data-tabula-chart-series-key="emea"][data-tabula-chart-point-key="Q1"]',
            )
            const apacBar = multiWrapper.find(
                'rect[data-tabula-chart-series-key="apac"][data-tabula-chart-point-key="Q1"]',
            )
            expect(multiWrapper.find('svg[data-tabula-chart-svg="bar"]').attributes('role')).toBe('group')
            expect(emeaBar.attributes('aria-pressed')).toBe('true')
            expect(emeaBar.attributes('opacity')).toBe('1')
            expect(apacBar.attributes('aria-pressed')).toBe('false')
            expect(apacBar.attributes('opacity')).toBe('0.72')

            await apacBar.trigger('click')
            expect(multiWrapper.emitted('selectPoint')?.[0]?.[0]).toMatchObject({
                seriesKey: 'apac',
                point: { key: 'Q1' },
            })

            // Donut slice + legend button interactivity
            const donutWrapper = mount(TableChartRenderer, {
                props: {
                    series: makeStatusSeries({ type: 'donut' }),
                    interactive: true,
                    activeKeys: ['paid'],
                },
            })
            expect(donutWrapper.find('svg[data-tabula-chart-svg="donut"]').attributes('role')).toBe('group')
            const slice = donutWrapper.find('circle[data-tabula-chart-point-key="paid"]')
            expect(slice.attributes('role')).toBe('button')
            expect(slice.attributes('aria-pressed')).toBe('true')
            const legendBtn = donutWrapper.find('button[data-tabula-chart-legend-key="pending"]')
            expect(legendBtn.attributes('aria-pressed')).toBe('false')
            await legendBtn.trigger('click')
            expect(donutWrapper.emitted('selectPoint')?.[0]?.[0]).toMatchObject({
                point: { key: 'pending' },
            })
        })
    })

    describe('TableChartStrip clear-filter chip & frozen archive mode disabling', () => {
        it('renders per-card clear-filter chip when active and clears on click', async () => {
            const statusSeries = makeStatusSeries()
            const { table, clearChartCrossFilter, toggleChartCrossFilter } = makeChartStripTableStub({
                series: { by_status: statusSeries },
                filters: { status: ['paid'] },
                isArchiveMode: false,
            })

            const wrapper = mount(TableChartStrip, { props: { table } })
            const clearBtn = wrapper.find('[data-tabula-chart-clear-filter="by_status"]')
            expect(clearBtn.exists()).toBe(true)
            await clearBtn.trigger('click')
            expect(clearChartCrossFilter).toHaveBeenCalledWith(statusSeries)

            await wrapper.find('rect[data-tabula-chart-point-key="pending"]').trigger('click')
            expect(toggleChartCrossFilter).toHaveBeenCalledWith(
                statusSeries,
                expect.objectContaining({ key: 'pending' }),
            )
        })

        it('disables interactivity and hides clear-filter chip in frozen archive mode', async () => {
            const statusSeries = makeStatusSeries()
            const { table, toggleChartCrossFilter } = makeChartStripTableStub({
                series: { by_status: statusSeries },
                filters: { status: ['paid'] },
                isArchiveMode: true,
            })

            const wrapper = mount(TableChartStrip, { props: { table } })
            expect(wrapper.find('[data-tabula-chart-clear-filter="by_status"]').exists()).toBe(false)
            const bar = wrapper.find('rect[data-tabula-chart-point-key="paid"]')
            expect(bar.attributes('role')).toBeUndefined()
            expect(bar.attributes('tabindex')).toBeUndefined()
            await bar.trigger('click')
            expect(toggleChartCrossFilter).not.toHaveBeenCalled()
        })

        it('guards useServerTable cross-filter helpers in frozen archive mode and commits atomically live', async () => {
            const transport = createMockTransport()
            const statusSeries = makeStatusSeries()
            const archivePayload = createTablePayload({
                schema: { name: 'orders_archive' },
                rows: [createTableRow({ _key: 'a1', cells: { status: 'paid' } })],
            })
            const httpClient: TableHttpClient = {
                request: vi.fn(async () => ({
                    status: 200,
                    headers: new Headers(),
                    data: {
                        snapshot: {
                            id: 'snap_1',
                            period_label: 'Q1 Archive',
                            status: 'ready',
                            row_count: 1,
                            is_locked: true,
                            is_permanently_locked: false,
                            can_sign_off: false,
                            can_delete: false,
                            created_at: '2026-04-01T00:00:00Z',
                            sign_offs: [],
                            query_state: { filters: { status: ['paid'] } },
                        },
                        data: archivePayload.data,
                        meta: archivePayload.meta,
                        schema: archivePayload.schema,
                    },
                })),
            } as unknown as TableHttpClient

            const initial = createTablePayload({
                schema: {
                    name: 'orders_cf_live',
                    charts_enabled: true,
                    capabilities: {
                        chart_cross_filter: true,
                        frozen_snapshots: true,
                    },
                    frozen_snapshots: {
                        can_create: false,
                        can_view: true,
                        can_sign_off: false,
                        can_delete: false,
                        can_export: false,
                        export_formats: [],
                        can_diff_live: false,
                        require_period_label: true,
                        require_attestation_note: false,
                        sign_off_roles: [],
                        required_sign_offs: 1,
                        disallow_creator_sign_off: false,
                        default_retention_days: null,
                        is_permanently_locked: false,
                        max_rows: 1000,
                    },
                },
                charts: { by_status: statusSeries },
                endpoints: { frozen_snapshots: '/tables/orders/frozen-snapshots' },
            })

            const scope = effectScope()
            let table!: UseServerTableReturn
            scope.run(() => {
                table = useServerTable(initial, {
                    transport,
                    httpClient,
                    syncUrl: false,
                })
            })

            try {
                // Live click commits once
                table.toggleChartCrossFilter(statusSeries, statusSeries.points[0]!)
                await flushPromises()
                expect(transport.getCalls).toHaveLength(1)
                expect(transport.getCalls[0]?.state.filters).toEqual({ status: ['paid'] })
                expect(table.isChartCrossFilterActive(statusSeries)).toBe(true)
                expect(table.getActiveChartBucketKeys(statusSeries)).toEqual(['paid'])

                // Enter frozen archive mode
                await table.frozenSnapshots!.openSnapshot('snap_1')
                await flushPromises()
                expect(table.frozenSnapshots!.isArchiveMode.value).toBe(true)

                expect(table.isChartCrossFilterActive(statusSeries)).toBe(false)
                expect(table.getActiveChartBucketKeys(statusSeries)).toEqual([])
                table.toggleChartCrossFilter(statusSeries, statusSeries.points[1]!)
                table.clearChartCrossFilter(statusSeries)
                await flushPromises()
                expect(transport.getCalls).toHaveLength(1)
            } finally {
                scope.stop()
            }
        })
    })
})

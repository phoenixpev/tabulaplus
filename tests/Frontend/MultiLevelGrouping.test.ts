import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { computed, ref, shallowRef } from 'vue'
import DataTable from '../../resources/js/components/DataTable.vue'
import TableGroupByControl from '../../resources/js/components/TableGroupByControl.vue'
import {
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import type { UseServerTableReturn } from '../../resources/js/types/components'
import type { TableQueryState } from '../../resources/js/types/state'
import type { TableGroupItem, TableRow } from '../../resources/js/types/wire'
import {
    doesRowMatchGroup,
    encodeGroupPath,
    flattenGroupTree,
} from '../../resources/js/utils/grouping'
import {
    formatQueryString,
    parseUrlQueryState,
    serializeUrlQueryParams,
} from '../../resources/js/utils/urlQueryState'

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

function makeMockGroupControlTable(overrides: {
    groupBy?: string | null
    levels?: readonly string[]
    maxGroupLevels?: number
    multiLevel?: boolean
    options?: Array<{ key: string; label: string }>
}) {
    const groupByRef = shallowRef<string | null>(overrides.groupBy ?? null)
    const levelsRef = shallowRef<readonly string[]>(
        overrides.levels ??
            (overrides.groupBy ? overrides.groupBy.split(',').filter(Boolean) : []),
    )
    const setGroupBy = vi.fn((next: string | readonly string[] | null) => {
        if (next === null) {
            groupByRef.value = null
            levelsRef.value = []
            return
        }
        const arr = typeof next === 'string' ? next.split(',').filter(Boolean) : [...next]
        groupByRef.value = arr.length > 0 ? arr.join(',') : null
        levelsRef.value = arr
    })
    const addGroupByLevel = vi.fn((key: string) => {
        const next = [...levelsRef.value, key]
        levelsRef.value = next
        groupByRef.value = next.join(',')
    })
    const removeGroupByLevel = vi.fn((key: string) => {
        const next = levelsRef.value.filter((entry) => entry !== key)
        levelsRef.value = next
        groupByRef.value = next.length > 0 ? next.join(',') : null
    })
    const reorderGroupByLevels = vi.fn((next: string[]) => {
        levelsRef.value = [...next]
        groupByRef.value = next.length > 0 ? next.join(',') : null
    })

    const basePayload = createTablePayload({
        schema: {
            name: 'orders_group_ctrl',
            capabilities: {
                multi_level_grouping: overrides.multiLevel ?? true,
            },
            group_by_options: overrides.options ?? [
                { key: 'region', label: 'Region' },
                { key: 'status', label: 'Status' },
                { key: 'tier', label: 'Tier' },
                { key: 'owner', label: 'Owner' },
            ],
        },
    })
    basePayload.schema.max_group_levels = overrides.maxGroupLevels ?? 3

    const table = {
        schema: ref(basePayload.schema),
        groupBy: computed(() => groupByRef.value),
        groupByLevels: computed(() => levelsRef.value),
        setGroupBy,
        addGroupByLevel,
        removeGroupByLevel,
        reorderGroupByLevels,
    } as unknown as UseServerTableReturn

    return {
        table,
        setGroupBy,
        addGroupByLevel,
        removeGroupByLevel,
        reorderGroupByLevels,
        groupByRef,
        levelsRef,
    }
}

describe('Multi-Level Row Grouping (F5a)', () => {
    beforeEach(() => {
        window.history.replaceState(null, '', '/')
    })

    describe('encodeGroupPath', () => {
        it('encodes plain segments, empty/null sentinel, and RFC-3986 special characters without collisions', () => {
            expect(encodeGroupPath(['EMEA', 'paid'])).toBe('EMEA/paid')
            expect(encodeGroupPath(['US', ''])).toBe('US/__null__')
            expect(encodeGroupPath(['US', ''])).not.toBe(encodeGroupPath(['US']))
            expect(encodeGroupPath(['A/B', '100% done', "o'reilly (vip)*!"])).toBe(
                'A%2FB/100%25%20done/o%27reilly%20%28vip%29%2A%21',
            )
            expect(encodeGroupPath([])).toBe('')
        })
    })

    describe('flattenGroupTree', () => {
        it('flattens single-level groups preserving BC path and collapse semantics', () => {
            const groups: TableGroupItem[] = [
                { key: 'paid', label: 'Paid', count: 3 },
                { key: 'pending', label: 'Pending', count: 2 },
            ]

            const expanded = flattenGroupTree(groups)
            expect(expanded).toHaveLength(2)
            expect(expanded[0]).toMatchObject({
                depth: 0,
                path: 'paid',
                pathKeys: ['paid'],
                isLeaf: true,
                isCollapsed: false,
            })

            const collapsed = flattenGroupTree(groups, new Set(['paid']))
            expect(collapsed[0]?.isCollapsed).toBe(true)
            expect(collapsed[1]?.isCollapsed).toBe(false)
        })

        it('flattens 3-level trees and hides descendants of collapsed ancestors', () => {
            const tree: TableGroupItem[] = [
                {
                    key: 'EMEA',
                    label: 'EMEA',
                    count: 5,
                    depth: 0,
                    path: 'EMEA',
                    path_keys: ['EMEA'],
                    children: [
                        {
                            key: 'paid',
                            label: 'Paid',
                            count: 3,
                            depth: 1,
                            path: 'EMEA/paid',
                            path_keys: ['EMEA', 'paid'],
                            children: [
                                {
                                    key: 'enterprise',
                                    label: 'Enterprise',
                                    count: 2,
                                    depth: 2,
                                    path: 'EMEA/paid/enterprise',
                                    path_keys: ['EMEA', 'paid', 'enterprise'],
                                },
                                {
                                    key: '',
                                    label: 'Unassigned',
                                    count: 1,
                                    depth: 2,
                                    path: 'EMEA/paid/__null__',
                                    path_keys: ['EMEA', 'paid', ''],
                                },
                            ],
                        },
                        {
                            key: 'pending',
                            label: 'Pending',
                            count: 2,
                            depth: 1,
                            path: 'EMEA/pending',
                            path_keys: ['EMEA', 'pending'],
                        },
                    ],
                },
            ]

            const all = flattenGroupTree(tree)
            expect(all.map((node) => node.path)).toEqual([
                'EMEA',
                'EMEA/paid',
                'EMEA/paid/enterprise',
                'EMEA/paid/__null__',
                'EMEA/pending',
            ])
            expect(all.map((node) => node.isLeaf)).toEqual([false, false, true, true, true])

            // Collapsing depth-1 hides its depth-2 leaves only
            const midCollapsed = flattenGroupTree(tree, new Set(['EMEA/paid']))
            expect(midCollapsed.map((node) => node.path)).toEqual([
                'EMEA',
                'EMEA/paid',
                'EMEA/pending',
            ])
            expect(midCollapsed[1]?.isCollapsed).toBe(true)

            // Collapsing depth-0 hides all descendants while preserving inner collapse entry
            const collapsedSet = new Set(['EMEA', 'EMEA/paid'])
            const rootCollapsed = flattenGroupTree(tree, collapsedSet)
            expect(rootCollapsed.map((node) => node.path)).toEqual(['EMEA'])
            expect(collapsedSet.has('EMEA/paid')).toBe(true)
        })
    })

    describe('doesRowMatchGroup (_group_path matching)', () => {
        it('matches exact leaf _group_path and ancestor prefix without partial-segment collisions', () => {
            const row = createTableRow({
                _key: 'r1',
                cells: { region: 'EMEA', status: 'paid' },
                meta: { _group_path: 'EMEA/paid/enterprise' },
            })

            const ancestor: TableGroupItem = {
                key: 'EMEA',
                label: 'EMEA',
                count: 1,
                path: 'EMEA',
            }
            const mid: TableGroupItem = {
                key: 'paid',
                label: 'Paid',
                count: 1,
                path: 'EMEA/paid',
            }
            const siblingPrefix: TableGroupItem = {
                key: 'pa',
                label: 'PA',
                count: 1,
                path: 'EMEA/pa',
            }
            const leaf: TableGroupItem = {
                key: 'enterprise',
                label: 'Enterprise',
                count: 1,
                path: 'EMEA/paid/enterprise',
            }
            const other: TableGroupItem = {
                key: 'starter',
                label: 'Starter',
                count: 1,
                path: 'EMEA/paid/starter',
            }

            expect(doesRowMatchGroup(row, ancestor, 'region')).toBe(true)
            expect(doesRowMatchGroup(row, mid, 'status')).toBe(true)
            expect(doesRowMatchGroup(row, leaf, 'tier')).toBe(true)
            expect(doesRowMatchGroup(row, siblingPrefix, 'status')).toBe(false)
            expect(doesRowMatchGroup(row, other, 'tier')).toBe(false)
        })

        it('matches __null__ segment paths and preserves legacy single-level matching', () => {
            const nullPathRow: TableRow = createTableRow({
                _key: 'r-null',
                cells: { region: 'US', status: null },
                meta: { _group_path: 'US/__null__' },
            })
            expect(
                doesRowMatchGroup(
                    nullPathRow,
                    { key: '', label: 'Unassigned', count: 1, path: 'US/__null__' },
                    'status',
                ),
            ).toBe(true)
            expect(
                doesRowMatchGroup(
                    nullPathRow,
                    { key: 'paid', label: 'Paid', count: 1, path: 'US/paid' },
                    'status',
                ),
            ).toBe(false)

            const legacyMetaRow = createTableRow({
                _key: 'r-meta',
                cells: { status: 'ignored' },
                meta: { _group_key: 'archived' },
            })
            expect(
                doesRowMatchGroup(
                    legacyMetaRow,
                    { key: 'archived', label: 'Archived', count: 1 },
                    'status',
                ),
            ).toBe(true)

            const dateRow = createTableRow({
                _key: 'r-date',
                cells: { created_at: '2026-01-15T12:00:00Z' },
                meta: {},
            })
            expect(
                doesRowMatchGroup(dateRow, { key: '2026-01', label: 'Jan 2026', count: 1 }, 'created_at'),
            ).toBe(true)
            expect(
                doesRowMatchGroup(
                    createTableRow({ _key: 'r-bad-date', cells: { created_at: '2026-010' }, meta: {} }),
                    { key: '2026-01', label: 'Jan 2026', count: 1 },
                    'created_at',
                ),
            ).toBe(false)
        })
    })

    describe('TableGrid single-level BC, 2/3-level collapsible headers, collapse cascade & truncation banner', () => {
        it('preserves single-level data-tabula-group-header backwards compatibility', async () => {
            const transport = createMockTransport()
            const payload = createTablePayload({
                schema: {
                    name: 'orders_single_group',
                    group_by_options: [{ key: 'status', label: 'Status' }],
                },
                columns: [
                    createColumnSchema({ key: 'order_no', label: 'Order #' }),
                    createColumnSchema({ key: 'status', label: 'Status' }),
                    createColumnSchema({ key: 'amount', label: 'Amount' }),
                ],
                rows: [
                    createTableRow({
                        _key: 'r1',
                        cells: { order_no: 'ORD-1', status: 'paid', amount: 100 },
                    }),
                    createTableRow({
                        _key: 'r2',
                        cells: { order_no: 'ORD-2', status: 'pending', amount: 250 },
                    }),
                ],
                groups: [
                    {
                        key: 'paid',
                        label: 'Paid',
                        count: 1,
                        summaries: {
                            amount: [{ key: 'sum', label: 'Sum', scope: 'page', value: 100 }],
                        },
                    },
                    {
                        key: 'pending',
                        label: 'Pending',
                        count: 1,
                        summaries: {
                            amount: [{ key: 'sum', label: 'Sum', scope: 'page', value: 250 }],
                        },
                    },
                ],
                state: { group_by: 'status' },
            })

            const wrapper = mount(DataTable, {
                props: { initial: payload, transport, options: { syncUrl: false } },
            })
            await flushPromises()

            expect(wrapper.find('[data-tabula-group-header="paid"]').exists()).toBe(true)
            expect(wrapper.find('[data-tabula-group-header="pending"]').exists()).toBe(true)
            expect(wrapper.find('[data-tabula-group-header="paid"]').attributes('data-tabula-group-depth')).toBe('0')
            expect(wrapper.find('[data-tabula-group-subtotal="amount"]').text()).toContain('100')
            expect(wrapper.find('[data-tabula-row="r1"]').exists()).toBe(true)
            expect(wrapper.find('[data-tabula-groups-truncated]').exists()).toBe(false)

            // Toggle collapse on single-level group
            await wrapper.find('[data-tabula-group-toggle="paid"]').trigger('click')
            expect(wrapper.find('[data-tabula-group-toggle="paid"]').attributes('aria-expanded')).toBe('false')
            expect(wrapper.find('[data-tabula-row="r1"]').exists()).toBe(false)
            expect(wrapper.find('[data-tabula-row="r2"]').exists()).toBe(true)
        })

        it('renders 3-level nested group headers with cascade collapse preserving inner state and truncation banner', async () => {
            const transport = createMockTransport()
            const payload = createTablePayload({
                schema: {
                    name: 'orders_multi_group',
                    capabilities: { multi_level_grouping: true },
                    group_by_options: [
                        { key: 'region', label: 'Region' },
                        { key: 'status', label: 'Status' },
                        { key: 'tier', label: 'Tier' },
                    ],
                },
                columns: [
                    createColumnSchema({ key: 'order_no', label: 'Order #' }),
                    createColumnSchema({ key: 'region', label: 'Region' }),
                    createColumnSchema({ key: 'status', label: 'Status' }),
                    createColumnSchema({ key: 'tier', label: 'Tier' }),
                ],
                rows: [
                    createTableRow({
                        _key: 'r1',
                        cells: { order_no: 'ORD-1', region: 'EMEA', status: 'paid', tier: 'enterprise' },
                        meta: { _group_path: 'EMEA/paid/enterprise' },
                    }),
                    createTableRow({
                        _key: 'r2',
                        cells: { order_no: 'ORD-2', region: 'EMEA', status: 'paid', tier: null },
                        meta: { _group_path: 'EMEA/paid/__null__' },
                    }),
                    createTableRow({
                        _key: 'r3',
                        cells: { order_no: 'ORD-3', region: 'APAC', status: 'open', tier: 'starter' },
                        meta: { _group_path: 'APAC/open/starter' },
                    }),
                ],
                groups: [
                    {
                        key: 'EMEA',
                        label: 'EMEA',
                        count: 2,
                        depth: 0,
                        path: 'EMEA',
                        path_keys: ['EMEA'],
                        group_by_key: 'region',
                        children: [
                            {
                                key: 'paid',
                                label: 'Paid',
                                count: 2,
                                depth: 1,
                                path: 'EMEA/paid',
                                path_keys: ['EMEA', 'paid'],
                                group_by_key: 'status',
                                children: [
                                    {
                                        key: 'enterprise',
                                        label: 'Enterprise',
                                        count: 1,
                                        depth: 2,
                                        path: 'EMEA/paid/enterprise',
                                        path_keys: ['EMEA', 'paid', 'enterprise'],
                                        group_by_key: 'tier',
                                    },
                                    {
                                        key: '',
                                        label: 'Unassigned',
                                        count: 1,
                                        depth: 2,
                                        path: 'EMEA/paid/__null__',
                                        path_keys: ['EMEA', 'paid', ''],
                                        group_by_key: 'tier',
                                    },
                                ],
                            },
                        ],
                    },
                    {
                        key: 'APAC',
                        label: 'APAC',
                        count: 1,
                        depth: 0,
                        path: 'APAC',
                        path_keys: ['APAC'],
                        group_by_key: 'region',
                        children: [
                            {
                                key: 'open',
                                label: 'Open',
                                count: 1,
                                depth: 1,
                                path: 'APAC/open',
                                path_keys: ['APAC', 'open'],
                                group_by_key: 'status',
                                children: [
                                    {
                                        key: 'starter',
                                        label: 'Starter',
                                        count: 1,
                                        depth: 2,
                                        path: 'APAC/open/starter',
                                        path_keys: ['APAC', 'open', 'starter'],
                                        group_by_key: 'tier',
                                    },
                                ],
                            },
                        ],
                    },
                ],
                state: {
                    group_by: 'region,status,tier',
                },
            })
            payload.schema.max_group_levels = 3
            payload.state.group_by_levels = ['region', 'status', 'tier']
            payload.meta.groups_truncated = true

            const wrapper = mount(DataTable, {
                props: { initial: payload, transport, options: { syncUrl: false } },
            })
            await flushPromises()

            // Verify all 3 levels rendered with depth / toggle aria-label / indentation
            const rootHeader = wrapper.find('[data-tabula-group-path="EMEA"]')
            const midHeader = wrapper.find('[data-tabula-group-path="EMEA/paid"]')
            const leafHeader = wrapper.find('[data-tabula-group-path="EMEA/paid/enterprise"]')
            const nullLeafHeader = wrapper.find('[data-tabula-group-path="EMEA/paid/__null__"]')

            expect(rootHeader.attributes('data-tabula-group-depth')).toBe('0')
            expect(rootHeader.attributes('aria-level')).toBeUndefined()
            expect(midHeader.attributes('data-tabula-group-depth')).toBe('1')
            expect(midHeader.attributes('aria-level')).toBeUndefined()
            expect(
                midHeader.find('[data-tabula-group-toggle="paid"]').attributes('aria-label'),
            ).toContain('level 2')
            expect(leafHeader.attributes('data-tabula-group-depth')).toBe('2')
            expect(leafHeader.attributes('aria-level')).toBeUndefined()
            expect(
                leafHeader.find('[data-tabula-group-toggle="enterprise"]').attributes('aria-label'),
            ).toContain('level 3')
            expect(nullLeafHeader.exists()).toBe(true)

            expect(wrapper.find('[data-tabula-row="r1"]').exists()).toBe(true)
            expect(wrapper.find('[data-tabula-row="r2"]').exists()).toBe(true)
            expect(wrapper.find('[data-tabula-row="r3"]').exists()).toBe(true)

            // Truncation banner renders with leaf group count (3 leaves: enterprise, __null__, starter)
            const truncated = wrapper.find('[data-tabula-groups-truncated]')
            expect(truncated.exists()).toBe(true)
            expect(truncated.attributes('role')).toBeUndefined()
            const truncatedStatus = truncated.find('[role="status"]')
            expect(truncatedStatus.exists()).toBe(true)
            expect(truncatedStatus.text()).toContain('Showing first 3 groups')

            // Collapse depth-1 (EMEA/paid) -> hides depth-2 leaves and r1/r2, keeps APAC
            await midHeader.find('[data-tabula-group-toggle="paid"]').trigger('click')
            expect(wrapper.find('[data-tabula-group-path="EMEA/paid/enterprise"]').exists()).toBe(false)
            expect(wrapper.find('[data-tabula-group-path="EMEA/paid/__null__"]').exists()).toBe(false)
            expect(wrapper.find('[data-tabula-row="r1"]').exists()).toBe(false)
            expect(wrapper.find('[data-tabula-row="r2"]').exists()).toBe(false)
            expect(wrapper.find('[data-tabula-row="r3"]').exists()).toBe(true)

            // Collapse depth-0 (EMEA) -> hides EMEA/paid as well
            await rootHeader.find('[data-tabula-group-toggle="EMEA"]').trigger('click')
            expect(wrapper.find('[data-tabula-group-path="EMEA/paid"]').exists()).toBe(false)

            // Re-expand depth-0 (EMEA) -> EMEA/paid reappears STILL collapsed (inner state preserved)
            await wrapper.find('[data-tabula-group-path="EMEA"] [data-tabula-group-toggle="EMEA"]').trigger('click')
            const restoredMid = wrapper.find('[data-tabula-group-path="EMEA/paid"]')
            expect(restoredMid.exists()).toBe(true)
            expect(restoredMid.find('[data-tabula-group-toggle="paid"]').attributes('aria-expanded')).toBe('false')
            expect(wrapper.find('[data-tabula-group-path="EMEA/paid/enterprise"]').exists()).toBe(false)
        })
    })

    describe('TableGroupByControl', () => {
        it('preserves data-tabula-group-by select and supports add, reorder, remove, max hint, and clear', async () => {
            const {
                table,
                addGroupByLevel,
                removeGroupByLevel,
                reorderGroupByLevels,
                setGroupBy,
            } = makeMockGroupControlTable({
                groupBy: 'region',
                maxGroupLevels: 3,
            })

            const wrapper = mount(TableGroupByControl, {
                props: { table },
            })

            const primarySelect = wrapper.find('[data-tabula-group-by]')
            expect(primarySelect.exists()).toBe(true)
            expect((primarySelect.element as HTMLSelectElement).value).toBe('region')

            // Add 2nd level: status
            await wrapper.find('[data-tabula-group-by-add]').trigger('click')
            await flushPromises()
            const levelSelect = wrapper.find('[data-tabula-group-by-level-select]')
            expect(levelSelect.exists()).toBe(true)
            await levelSelect.setValue('status')
            expect(addGroupByLevel).toHaveBeenCalledWith('status')
            expect(wrapper.emitted('update:group-by')?.[0]).toEqual([['region', 'status']])

            // Add 3rd level: tier (reaches max_group_levels=3)
            await wrapper.find('[data-tabula-group-by-add]').trigger('click')
            await flushPromises()
            await wrapper.find('[data-tabula-group-by-level-select]').setValue('tier')
            expect(addGroupByLevel).toHaveBeenCalledWith('tier')
            expect(wrapper.find('[data-tabula-group-by-add]').exists()).toBe(false)
            expect(wrapper.find('[data-tabula-group-by-max-hint]').text()).toContain('Maximum of 3')

            // Reorder: move depth-1 ('status') up to index 0
            await wrapper.find('[data-tabula-group-by-move-up="1"]').trigger('click')
            expect(reorderGroupByLevels).toHaveBeenCalledWith(['status', 'region', 'tier'])
            expect(wrapper.emitted('update:group-by')?.at(-1)).toEqual([['status', 'region', 'tier']])

            // Reorder: move index 0 ('status') down to index 1
            await wrapper.find('[data-tabula-group-by-move-down="0"]').trigger('click')
            expect(reorderGroupByLevels).toHaveBeenLastCalledWith(['region', 'status', 'tier'])

            // Remove middle level ('status')
            await wrapper.find('[data-tabula-group-by-remove="status"]').trigger('click')
            expect(removeGroupByLevel).toHaveBeenCalledWith('status')
            expect(wrapper.emitted('update:group-by')?.at(-1)).toEqual([['region', 'tier']])

            // Clear primary select
            await wrapper.find('[data-tabula-group-by]').setValue('')
            expect(setGroupBy).toHaveBeenCalledWith(null)
            expect(wrapper.emitted('update:group-by')?.at(-1)).toEqual([[]])
        })

        it('hides add-level button when max_group_levels is 1 and enforces max_group_levels=2', async () => {
            const { table } = makeMockGroupControlTable({
                groupBy: 'region',
                maxGroupLevels: 1,
                multiLevel: false,
            })

            const wrapper = mount(TableGroupByControl, {
                props: { table },
            })

            expect(wrapper.find('[data-tabula-group-by]').exists()).toBe(true)
            expect(wrapper.find('[data-tabula-group-by-add]').exists()).toBe(false)
            expect(wrapper.find('[data-tabula-group-by-max-hint]').exists()).toBe(false)

            const capped = makeMockGroupControlTable({
                groupBy: 'region',
                maxGroupLevels: 2,
                multiLevel: true,
            })
            const cappedWrapper = mount(TableGroupByControl, {
                props: { table: capped.table },
            })
            await cappedWrapper.find('[data-tabula-group-by-add]').trigger('click')
            await flushPromises()
            await cappedWrapper.find('[data-tabula-group-by-level-select]').setValue('status')
            expect(cappedWrapper.find('[data-tabula-group-by-add]').exists()).toBe(false)
            expect(cappedWrapper.find('[data-tabula-group-by-max-hint]').text()).toContain('Maximum of 2')
        })
    })

    describe('urlQueryState round-trip', () => {
        it('parses both ?group_by=a,b and ?group_by[]=a&group_by[]=b and serializes canonically', () => {
            const payload = createTablePayload({
                schema: {
                    name: 'orders_url_group',
                    capabilities: { multi_level_grouping: true },
                    group_by_options: [
                        { key: 'region', label: 'Region' },
                        { key: 'status', label: 'Status' },
                    ],
                },
            })
            payload.schema.max_group_levels = 3
            const baseState: TableQueryState = payload.state

            const fromCsv = parseUrlQueryState('?group_by=region,status&keep=1', payload.schema, baseState)
            expect(fromCsv.group_by).toBe('region,status')
            expect(fromCsv.group_by_levels).toEqual(['region', 'status'])

            const fromArray = parseUrlQueryState(
                '?group_by[]=region&group_by[]=status',
                payload.schema,
                baseState,
            )
            expect(fromArray.group_by).toBe('region,status')
            expect(fromArray.group_by_levels).toEqual(['region', 'status'])

            const serialized = serializeUrlQueryParams(fromArray, payload.schema, '?keep=1&group_by=old')
            expect(formatQueryString(serialized)).toBe('keep=1&group_by=region%2Cstatus')

            const dedupedSingle = parseUrlQueryState('?group_by=status,status', payload.schema, baseState)
            expect(dedupedSingle.group_by).toBe('status')
            expect(dedupedSingle.group_by_levels).toBeUndefined()
        })

        it('round-trips prefixed table multi-level group_by params', () => {
            const payload = createTablePayload({
                schema: {
                    name: 'orders_prefixed',
                    url_param_prefix: 'orders',
                    capabilities: { multi_level_grouping: true },
                },
            })
            payload.schema.max_group_levels = 3

            const parsed = parseUrlQueryState(
                '?orders[group_by][]=region&orders[group_by][]=tier&other=hello',
                payload.schema,
                payload.state,
            )
            expect(parsed.group_by).toBe('region,tier')
            expect(parsed.group_by_levels).toEqual(['region', 'tier'])

            const serialized = serializeUrlQueryParams(parsed, payload.schema, '?other=hello')
            expect(formatQueryString(serialized)).toBe('other=hello&orders[group_by]=region%2Ctier')
        })
    })
})

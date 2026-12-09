import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { h, nextTick } from 'vue'
import DataTable from '../../resources/js/components/DataTable.vue'
import {
    createColumnSchema,
    createFilterSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
    TableHttpError,
} from '../../resources/js/testing'
import { buildTreeChildrenUrl } from '../../resources/js/transports/types'
import {
    TREE_NODE_MIME,
    computeKnownSubtreeHeight,
    createDwellExpander,
    isNodeDescendant,
    resolveDropPosition,
    validateTreeDrop,
} from '../../resources/js/utils/treeDnd'
import {
    collectLoadedDescendants,
    computeTreeCheckboxState,
    hasUnloadedChildrenHint,
    toggleTreeRowSelection,
} from '../../resources/js/utils/treeSelection'
import type { TableHttpClient, TableHttpRequest, TableHttpResponse } from '../../resources/js/types/transport'
import type { UseServerTableReturn } from '../../resources/js/types/components'
import type { ActionSchema, TreeGridViewProps } from '../../resources/js/types/schema'
import type { TableRow, TreeChildrenResponse, TreeRowMeta } from '../../resources/js/types/wire'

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

function makeTreeMeta(overrides: Partial<TreeRowMeta> = {}): TreeRowMeta {
    return {
        parent_key: null,
        depth: 0,
        has_children: false,
        children_count: 0,
        is_leaf: true,
        expanded: false,
        matched: false,
        is_ancestor_context: false,
        depth_capped: false,
        can_reparent: true,
        can_accept_children: true,
        ...overrides,
    }
}

function makeTreeViewProps(overrides: Partial<TreeGridViewProps> = {}): Partial<TreeGridViewProps> {
    return {
        strategy: 'lazy',
        storage: 'adjacency_list',
        hierarchy_column: 'name',
        max_depth: 5,
        default_expanded_depth: 0,
        children_per_page: 2,
        indent_px: 24,
        show_connectors: true,
        show_child_counts: true,
        include_ancestors_on_match: true,
        selection_mode: 'independent',
        can_reparent: false,
        allow_root_drop: true,
        has_order_column: false,
        rollups: {},
        ...overrides,
    }
}

function httpOk<T>(data: T): TableHttpResponse<T> {
    return { status: 200, headers: {}, data }
}

interface MockHttpCall {
    request: TableHttpRequest
}

function createScriptedHttpClient(): {
    client: TableHttpClient
    calls: MockHttpCall[]
    enqueue: <T>(
        handler: (req: TableHttpRequest) => Promise<TableHttpResponse<T>> | TableHttpResponse<T>,
    ) => void
} {
    const calls: MockHttpCall[] = []
    const queue: Array<(req: TableHttpRequest) => Promise<TableHttpResponse<unknown>> | TableHttpResponse<unknown>> = []

    const client: TableHttpClient = {
        async request<T>(req: TableHttpRequest): Promise<TableHttpResponse<T>> {
            calls.push({ request: req })
            const next = queue.shift()
            if (!next) {
                throw new Error(`Unexpected httpClient request: ${req.method} ${req.url}`)
            }
            const res = await next(req)
            return res as TableHttpResponse<T>
        },
    }

    return {
        client,
        calls,
        enqueue(handler) {
            queue.push(handler as (req: TableHttpRequest) => Promise<TableHttpResponse<unknown>>)
        },
    }
}

function makeDataTransferStub(): {
    dataTransfer: DataTransfer
    bag: Map<string, string>
} {
    const bag = new Map<string, string>()
    const dataTransfer = {
        effectAllowed: 'all',
        dropEffect: 'none',
        get types(): readonly string[] {
            return Array.from(bag.keys())
        },
        setData(format: string, data: string): void {
            bag.set(format, data)
        },
        getData(format: string): string {
            return bag.get(format) ?? ''
        },
    } as unknown as DataTransfer
    return { dataTransfer, bag }
}

describe('FEAT-05: Hierarchical Tree-Grid View (TableTreeGridView, useTreeGrid, treeSelection, treeDnd)', () => {
    beforeEach(() => {
        window.history.replaceState(null, '', '/')
    })

    afterEach(() => {
        vi.useRealTimers()
    })

    describe('Pure utilities (treeSelection, treeDnd, buildTreeChildrenUrl)', () => {
        it('collects loaded descendants safely even with cycles and computes cascade/indeterminate states', () => {
            const p1 = createTableRow({
                _key: 'p1',
                _tree: makeTreeMeta({ has_children: true, children_count: 3, is_leaf: false }),
                cells: { name: 'Parent' },
            })
            const c1 = createTableRow({
                _key: 'c1',
                _tree: makeTreeMeta({ parent_key: 'p1', depth: 1, has_children: true, is_leaf: false }),
                cells: { name: 'Child 1' },
            })
            const gc1 = createTableRow({
                _key: 'gc1',
                _tree: makeTreeMeta({ parent_key: 'c1', depth: 2 }),
                cells: { name: 'Grandchild 1' },
            })
            const c2Locked = createTableRow({
                _key: 'c2',
                _selectable: false,
                _tree: makeTreeMeta({ parent_key: 'p1', depth: 1 }),
                cells: { name: 'Child Locked' },
            })

            const childrenByParent = new Map<string, readonly TableRow[]>([
                ['p1', [c1, c2Locked]],
                ['c1', [gc1, p1]], // intentionally cyclic edge back to p1
            ])

            const collected = collectLoadedDescendants('p1', childrenByParent).map((r) => r._key)
            expect(collected).toEqual(['c1', 'gc1', 'c2'])

            const selected = new Set<string>(['c1'])
            const indeterminateState = computeTreeCheckboxState({
                row: p1,
                isRowSelected: (r) => selected.has(r._key),
                isRowSelectable: (r) => r._selectable !== false,
                childrenByParent,
                selectionMode: 'cascade_descendants',
            })
            expect(indeterminateState).toEqual({
                checked: false,
                indeterminate: true,
                ariaChecked: 'mixed',
            })

            const batched: Array<{ keys: string[]; checked: boolean }> = []
            toggleTreeRowSelection({
                row: p1,
                selectionMode: 'cascade_descendants',
                isRowSelected: (r) => selected.has(r._key),
                isRowSelectable: (r) => r._selectable !== false,
                childrenByParent,
                toggleRowSelection: vi.fn(),
                setRowsSelection: (rows, checked) => {
                    batched.push({ keys: rows.map((r) => r._key), checked })
                },
            })
            // Skips _selectable: false when checking
            expect(batched).toEqual([{ keys: ['p1', 'c1', 'gc1'], checked: true }])

            expect(hasUnloadedChildrenHint(p1, 2, 'cascade_descendants')).toBe(true)
            expect(hasUnloadedChildrenHint(p1, 3, 'cascade_descendants')).toBe(false)
            expect(hasUnloadedChildrenHint(p1, 0, 'independent')).toBe(false)
        })

        it('validates 3-zone DnD positions, cycle detection, depth limits, disallowed targets, and dwell timer', () => {
            expect(
                resolveDropPosition({
                    clientY: 10,
                    rowRect: { top: 0, height: 100 },
                    hasOrderColumn: true,
                }),
            ).toBe('before')
            expect(
                resolveDropPosition({
                    clientY: 50,
                    rowRect: { top: 0, height: 100 },
                    hasOrderColumn: true,
                }),
            ).toBe('inside')
            expect(
                resolveDropPosition({
                    clientY: 90,
                    rowRect: { top: 0, height: 100 },
                    hasOrderColumn: true,
                }),
            ).toBe('after')
            expect(
                resolveDropPosition({
                    clientY: 10,
                    rowRect: { top: 0, height: 100 },
                    hasOrderColumn: false,
                }),
            ).toBe('inside')

            const rootA = createTableRow({
                _key: 'A',
                _tree: makeTreeMeta({ depth: 0, has_children: true, is_leaf: false }),
                cells: { name: 'Root A' },
            })
            const childB = createTableRow({
                _key: 'B',
                _tree: makeTreeMeta({
                    parent_key: 'A',
                    depth: 1,
                    ancestor_keys: ['A'],
                }),
                cells: { name: 'Child B' },
            })
            const deepParent = createTableRow({
                _key: 'D',
                _tree: makeTreeMeta({ depth: 2, has_children: true, is_leaf: false }),
                cells: { name: 'Deep D' },
            })
            const leafNoAccept = createTableRow({
                _key: 'L',
                _tree: makeTreeMeta({ depth: 0, can_accept_children: false }),
                cells: { name: 'Locked Leaf' },
            })

            const rowsByKey = new Map<string, TableRow>([
                ['A', rootA],
                ['B', childB],
                ['D', deepParent],
                ['L', leafNoAccept],
            ])
            const childrenByParent = new Map<string, readonly TableRow[]>([['A', [childB]]])

            expect(isNodeDescendant('B', 'A', rowsByKey)).toBe(true)
            expect(isNodeDescendant('D', 'A', rowsByKey)).toBe(false)
            expect(computeKnownSubtreeHeight('A', childrenByParent)).toBe(1)

            expect(
                validateTreeDrop({
                    sourceKey: 'A',
                    targetKey: 'A',
                    position: 'inside',
                    rowsByKey,
                    childrenByParent,
                    maxDepth: 5,
                    allowRootDrop: true,
                    canReparent: true,
                }).reason,
            ).toBe('self')

            expect(
                validateTreeDrop({
                    sourceKey: 'A',
                    targetKey: 'B',
                    position: 'inside',
                    rowsByKey,
                    childrenByParent,
                    maxDepth: 5,
                    allowRootDrop: true,
                    canReparent: true,
                }).reason,
            ).toBe('cycle')

            expect(
                validateTreeDrop({
                    sourceKey: 'B',
                    targetKey: 'L',
                    position: 'inside',
                    rowsByKey,
                    childrenByParent,
                    maxDepth: 5,
                    allowRootDrop: true,
                    canReparent: true,
                }).reason,
            ).toBe('disallowed_target')

            expect(
                validateTreeDrop({
                    sourceKey: 'B',
                    targetKey: null,
                    position: 'inside',
                    rowsByKey,
                    childrenByParent,
                    maxDepth: 5,
                    allowRootDrop: false,
                    canReparent: true,
                }).reason,
            ).toBe('root_disallowed')

            // deepParent.depth (2) + 1 + subtreeHeight(A=1) = 4 > maxDepth(3)
            expect(
                validateTreeDrop({
                    sourceKey: 'A',
                    targetKey: 'D',
                    position: 'inside',
                    rowsByKey,
                    childrenByParent,
                    maxDepth: 3,
                    allowRootDrop: true,
                    canReparent: true,
                }).reason,
            ).toBe('max_depth')

            // Dwell timer tests
            vi.useFakeTimers()
            const expanded: string[] = []
            const dwell = createDwellExpander(600, (key) => expanded.push(key))
            dwell.schedule('A')
            vi.advanceTimersByTime(599)
            expect(expanded).toEqual([])
            dwell.cancel()
            vi.advanceTimersByTime(500)
            expect(expanded).toEqual([])
            dwell.schedule('B')
            vi.advanceTimersByTime(600)
            expect(expanded).toEqual(['B'])
        })

        it('builds scoped and parameterized tree_children URLs cleanly', () => {
            const payload = createTablePayload({
                state: {
                    sort: [{ column: 'name', direction: 'desc' }],
                    search: 'alpha',
                    tab: 'open',
                    filter_presets: ['recent'],
                    filters: { status: 'active' },
                    timezone: 'America/New_York',
                },
            })
            const url = buildTreeChildrenUrl(
                '/orders/scoped/tb_sc_1/tree/{rowKey}/children',
                'tb1_parent/key',
                payload.state,
                { page: 2, perPage: 25, unfiltered: true },
            )
            expect(url).toContain('/orders/scoped/tb_sc_1/tree/tb1_parent%2Fkey/children?')
            const parsed = new URL(`http://localhost${url}`)
            expect(parsed.searchParams.get('page')).toBe('2')
            expect(parsed.searchParams.get('per_page')).toBe('25')
            expect(parsed.searchParams.get('unfiltered')).toBe('1')
            expect(parsed.searchParams.get('search')).toBe('alpha')
            expect(parsed.searchParams.get('tab')).toBe('open')
            expect(parsed.searchParams.get('timezone')).toBe('America/New_York')
            expect(parsed.searchParams.get('sort[0][column]')).toBe('name')
            expect(parsed.searchParams.get('sort[0][direction]')).toBe('desc')
            expect(parsed.searchParams.get('filter_presets[]')).toBe('recent')
        })
    })

    describe('Lazy server expansion, pagination, retry, caching, and abort on query change', () => {
        it('expands parents lazily with concurrency deduplication, pagination, error retry, and cache reuse', async () => {
            const transport = createMockTransport()
            const http = createScriptedHttpClient()

            let resolveP1!: (res: TableHttpResponse<TreeChildrenResponse>) => void
            http.enqueue<TreeChildrenResponse>(
                () =>
                    new Promise<TableHttpResponse<TreeChildrenResponse>>((resolve) => {
                        resolveP1 = resolve
                    }),
            )

            const payload = createTablePayload({
                schema: {
                    name: 'accounts_tree',
                    view_modes: [
                        {
                            key: 'tree',
                            label: 'Tree',
                            icon: 'listTree',
                            component: 'tabula:view-tree',
                            default: true,
                            props: makeTreeViewProps({ children_per_page: 2 }),
                        },
                    ],
                },
                columns: [
                    createColumnSchema({ key: 'name', label: 'Account', sortable: true }),
                    createColumnSchema({ key: 'code', label: 'Code' }),
                ],
                rows: [
                    createTableRow({
                        _key: 'p1',
                        _tree: makeTreeMeta({
                            has_children: true,
                            children_count: 3,
                            is_leaf: false,
                        }),
                        cells: { name: 'Engineering', code: 'ENG' },
                    }),
                    createTableRow({
                        _key: 'p2',
                        _tree: makeTreeMeta({ is_leaf: true, has_children: false }),
                        cells: { name: 'Legal', code: 'LEG' },
                    }),
                ],
                endpoints: {
                    tree_children: '/accounts/tree/{rowKey}/children',
                },
                state: {
                    mode: 'tree',
                    sort: [{ column: 'name', direction: 'asc' }],
                    tab: 'all',
                },
            })

            const wrapper = mount(DataTable, {
                props: {
                    initial: payload,
                    transport,
                    options: { syncUrl: false, httpClient: http.client },
                },
            })
            await vi.dynamicImportSettled()
            await flushPromises()

            const grid = wrapper.find('table[role="treegrid"][data-tabula-tree-grid]')
            expect(grid.exists()).toBe(true)

            // Leaf node omits aria-expanded & toggle button; parent node shows count badge
            const p1Row = wrapper.find('tr[data-tabula-tree-row="p1"]')
            const p2Row = wrapper.find('tr[data-tabula-tree-row="p2"]')
            expect(p1Row.attributes('aria-level')).toBe('1')
            expect(p1Row.attributes('aria-posinset')).toBe('1')
            expect(p1Row.attributes('aria-setsize')).toBe('2')
            expect(p1Row.attributes('aria-expanded')).toBe('false')
            expect(p1Row.find('[data-tabula-tree-child-count]').text()).toBe('3')
            expect(p2Row.attributes('data-tabula-tree-leaf')).toBe('true')
            expect(p2Row.attributes('aria-expanded')).toBeUndefined()
            expect(wrapper.find('[data-tabula-tree-toggle="p2"]').exists()).toBe(false)

            // Expand p1 shows loading row & fires parameterized GET request
            const p1Toggle = wrapper.find('[data-tabula-tree-toggle="p1"]')
            await p1Toggle.trigger('click')
            expect(wrapper.find('[data-tabula-tree-loading-children="p1"]').exists()).toBe(true)
            expect(http.calls).toHaveLength(1)
            const firstUrl = new URL(`http://localhost${http.calls[0]!.request.url}`)
            expect(firstUrl.pathname).toBe('/accounts/tree/p1/children')
            expect(firstUrl.searchParams.get('page')).toBe('1')
            expect(firstUrl.searchParams.get('per_page')).toBe('2')
            expect(firstUrl.searchParams.get('sort[0][column]')).toBe('name')
            expect(firstUrl.searchParams.get('tab')).toBe('all')

            resolveP1(
                httpOk({
                    parent_key: 'p1',
                    depth: 1,
                    data: [
                        createTableRow({
                            _key: 'c1',
                            _tree: makeTreeMeta({
                                parent_key: 'p1',
                                depth: 1,
                                has_children: true,
                                children_count: 1,
                                is_leaf: false,
                                ancestor_keys: ['p1'],
                            }),
                            cells: { name: 'Platform', code: 'ENG-PLAT' },
                        }),
                        createTableRow({
                            _key: 'c2',
                            _tree: makeTreeMeta({
                                parent_key: 'p1',
                                depth: 1,
                                ancestor_keys: ['p1'],
                            }),
                            cells: { name: 'Security', code: 'ENG-SEC' },
                        }),
                    ],
                    meta: { current_page: 1, per_page: 2, total: 3, has_more: true },
                }),
            )
            await flushPromises()

            expect(wrapper.find('[data-tabula-tree-loading-children="p1"]').exists()).toBe(false)
            const c1Row = wrapper.find('tr[data-tabula-tree-row="c1"]')
            expect(c1Row.attributes('data-tabula-tree-depth')).toBe('1')
            expect(c1Row.attributes('aria-level')).toBe('2')
            expect(c1Row.attributes('aria-posinset')).toBe('1')
            expect(c1Row.attributes('aria-setsize')).toBe('2')
            expect(c1Row.find('[data-tabula-tree-connector]').exists()).toBe(true)
            const indentWrapper = c1Row.find('[data-tabula-cell="name"] > div')
            expect(indentWrapper.attributes('style')).toContain('padding-inline-start')
            expect(indentWrapper.attributes('style')).toContain('--tabula-tree-depth: 1')

            // Concurrent double-click on load_more deduplicates to single GET page=2 request
            const loadMoreRow = wrapper.find('[data-tabula-tree-load-more="p1"]')
            expect(loadMoreRow.exists()).toBe(true)
            let resolvePage2!: (res: TableHttpResponse<TreeChildrenResponse>) => void
            http.enqueue<TreeChildrenResponse>(
                () =>
                    new Promise<TableHttpResponse<TreeChildrenResponse>>((resolve) => {
                        resolvePage2 = resolve
                    }),
            )

            await loadMoreRow.trigger('click')
            await loadMoreRow.trigger('click')
            expect(http.calls).toHaveLength(2)
            expect(new URL(`http://localhost${http.calls[1]!.request.url}`).searchParams.get('page')).toBe('2')

            resolvePage2(
                httpOk({
                    parent_key: 'p1',
                    depth: 1,
                    data: [
                        createTableRow({
                            _key: 'c3',
                            _tree: makeTreeMeta({
                                parent_key: 'p1',
                                depth: 1,
                                ancestor_keys: ['p1'],
                            }),
                            cells: { name: 'Infra', code: 'ENG-INF' },
                        }),
                    ],
                    meta: { current_page: 2, per_page: 2, total: 3, has_more: false },
                }),
            )
            await flushPromises()
            expect(wrapper.find('tr[data-tabula-tree-row="c3"]').exists()).toBe(true)
            expect(wrapper.find('[data-tabula-tree-load-more="p1"]').exists()).toBe(false)

            // Collapse and re-expand p1 -> uses cached bucket without hitting httpClient again
            const callsBeforeCollapse = http.calls.length
            await wrapper.find('[data-tabula-tree-toggle="p1"]').trigger('click')
            expect(wrapper.find('tr[data-tabula-tree-row="c1"]').exists()).toBe(false)
            await wrapper.find('[data-tabula-tree-toggle="p1"]').trigger('click')
            expect(wrapper.find('tr[data-tabula-tree-row="c1"]').exists()).toBe(true)
            expect(http.calls.length).toBe(callsBeforeCollapse)

            // Expand c1 fails -> error row + retry recovers
            http.enqueue(() => Promise.reject(new Error('Failed loading grandchildren')))
            await wrapper.find('[data-tabula-tree-toggle="c1"]').trigger('click')
            await flushPromises()
            expect(wrapper.find('[data-tabula-tree-children-error="c1"]').text()).toContain(
                'Failed loading grandchildren',
            )

            http.enqueue(() =>
                httpOk({
                    parent_key: 'c1',
                    depth: 2,
                    data: [
                        createTableRow({
                            _key: 'gc1',
                            _tree: makeTreeMeta({
                                parent_key: 'c1',
                                depth: 2,
                                ancestor_keys: ['p1', 'c1'],
                            }),
                            cells: { name: 'Core API', code: 'CORE' },
                        }),
                    ],
                    meta: { current_page: 1, per_page: 2, total: 1, has_more: false },
                }),
            )
            await wrapper.find('[data-tabula-tree-retry-children="c1"]').trigger('click')
            await flushPromises()
            const gc1Row = wrapper.find('tr[data-tabula-tree-row="gc1"]')
            expect(gc1Row.exists()).toBe(true)
            expect(gc1Row.attributes('aria-level')).toBe('3')
        })

        it('aborts in-flight child request and clears stale buckets when query filter/sort changes', async () => {
            const transport = createMockTransport()
            const http = createScriptedHttpClient()

            let capturedSignal: AbortSignal | undefined
            http.enqueue<TreeChildrenResponse>(
                (req) =>
                    new Promise<TableHttpResponse<TreeChildrenResponse>>(() => {
                        capturedSignal = req.signal
                    }),
            )

            const payload = createTablePayload({
                schema: {
                    name: 'abort_tree',
                    view_modes: [
                        {
                            key: 'tree',
                            label: 'Tree',
                            icon: 'listTree',
                            component: 'tabula:view-tree',
                            default: true,
                            props: makeTreeViewProps(),
                        },
                    ],
                },
                columns: [createColumnSchema({ key: 'name', label: 'Name', sortable: true })],
                rows: [
                    createTableRow({
                        _key: 'root_1',
                        _tree: makeTreeMeta({ has_children: true, is_leaf: false }),
                        cells: { name: 'Root One' },
                    }),
                ],
                endpoints: { tree_children: '/tree/{rowKey}/children' },
                state: { mode: 'tree' },
            })

            const wrapper = mount(DataTable, {
                props: {
                    initial: payload,
                    transport,
                    options: { syncUrl: false, httpClient: http.client },
                },
            })
            await vi.dynamicImportSettled()
            await flushPromises()

            await wrapper.find('[data-tabula-tree-toggle="root_1"]').trigger('click')
            expect(capturedSignal?.aborted).toBe(false)

            transport.enqueueGetResponse({
                ...payload,
                schema: null,
                data: [
                    createTableRow({
                        _key: 'root_1',
                        _tree: makeTreeMeta({
                            has_children: true,
                            is_leaf: false,
                            expanded: true,
                            is_ancestor_context: true,
                        }),
                        cells: { name: 'Root One' },
                    }),
                    createTableRow({
                        _key: 'match_1',
                        _tree: makeTreeMeta({
                            parent_key: 'root_1',
                            depth: 1,
                            matched: true,
                            ancestor_keys: ['root_1'],
                        }),
                        cells: { name: 'Matched Child' },
                    }),
                ],
            })

            await wrapper.find('thead th button').trigger('click')
            await flushPromises()

            expect(capturedSignal?.aborted).toBe(true)
            expect(
                wrapper.find('tr[data-tabula-tree-row="root_1"]').attributes('data-tabula-tree-ancestor-context'),
            ).toBe('true')
            expect(
                wrapper.find('tr[data-tabula-tree-row="match_1"]').attributes('data-tabula-tree-matched'),
            ).toBe('true')
        })
    })

    describe('Eager mode, truncation notice, depth cap, keyboard treegrid & RTL + ExpandableRow', () => {
        it('renders eager DFS tree, truncation warning, depth-capped disable, keyboard nav in LTR/RTL, and inline ExpandableRow placement', async () => {
            const transport = createMockTransport()
            const baseEagerRows = [
                createTableRow({
                    _key: 'r1',
                    _tree: makeTreeMeta({
                        depth: 0,
                        has_children: true,
                        is_leaf: false,
                        expanded: false,
                    }),
                    cells: { name: 'Root 1' },
                }),
                createTableRow({
                    _key: 'r1_c1',
                    _tree: makeTreeMeta({
                        parent_key: 'r1',
                        depth: 1,
                        has_children: true,
                        is_leaf: false,
                        expanded: false,
                        depth_capped: true,
                        ancestor_keys: ['r1'],
                    }),
                    cells: { name: 'Capped Child' },
                }),
                createTableRow({
                    _key: 'r2',
                    _tree: makeTreeMeta({
                        depth: 0,
                        has_children: false,
                        is_leaf: true,
                    }),
                    cells: { name: 'Root 2' },
                }),
            ]

            const payload = createTablePayload({
                schema: {
                    name: 'eager_tree',
                    capabilities: {
                        keyboard_navigation: true,
                        row_expanding: true,
                        row_selection: true,
                    },
                    row_component: {
                        name: 'tabula:row-detail',
                        props: {},
                        interactions: [],
                        presentation: 'inline',
                        mode: 'eager',
                    },
                    view_modes: [
                        {
                            key: 'tree',
                            label: 'Tree',
                            icon: 'listTree',
                            component: 'tabula:view-tree',
                            default: true,
                            props: makeTreeViewProps({
                                strategy: 'eager',
                                max_depth: 5,
                            }),
                        },
                    ],
                },
                columns: [createColumnSchema({ key: 'name', label: 'Node' })],
                rows: baseEagerRows,
                meta: {
                    mode: 'none',
                    total: 3,
                    tree: {
                        strategy: 'eager',
                        max_depth: 5,
                        truncated: true,
                        total_nodes: 12000,
                    },
                },
                state: { mode: 'tree' },
            })

            const wrapper = mount(DataTable, {
                props: { initial: payload, transport, options: { syncUrl: false } },
                slots: {
                    'row-detail': ({ row }) =>
                        h('div', { 'data-custom-tree-detail': row._key }, `Detail:${row.cells['name']}`),
                },
            })
            await vi.dynamicImportSettled()
            await flushPromises()

            expect(wrapper.find('[data-tabula-tree-truncated]').exists()).toBe(true)

            const tableEl = wrapper.find('table[data-tabula-tree-grid]')
            // Focus r1 via Home key
            await tableEl.trigger('keydown', { key: 'Home' })
            expect(wrapper.find('tr[data-tabula-tree-row="r1"]').attributes('tabindex')).toBe('0')

            // ArrowRight expands r1 in LTR
            await tableEl.trigger('keydown', { key: 'ArrowRight' })
            await flushPromises()
            expect(wrapper.find('tr[data-tabula-tree-row="r1_c1"]').exists()).toBe(true)
            // Capped child r1_c1 has no active expand toggle (or disabled if marked hasChildren)
            expect(wrapper.find('[data-tabula-tree-toggle="r1_c1"]').exists()).toBe(false)

            // ArrowRight again moves focus into first child r1_c1
            await tableEl.trigger('keydown', { key: 'ArrowRight' })
            expect(wrapper.find('tr[data-tabula-tree-row="r1_c1"]').attributes('tabindex')).toBe('0')

            // ArrowLeft moves focus from r1_c1 back to parent r1
            await tableEl.trigger('keydown', { key: 'ArrowLeft' })
            expect(wrapper.find('tr[data-tabula-tree-row="r1"]').attributes('tabindex')).toBe('0')

            // Enter toggles inline ExpandableRow detail BELOW r1 and ABOVE r1_c1
            await tableEl.trigger('keydown', { key: 'Enter' })
            await vi.dynamicImportSettled()
            await flushPromises()

            const bodyTrKeys = wrapper
                .findAll('tbody tr')
                .map((tr) => tr.attributes('data-tabula-tree-row') ?? tr.attributes('data-tabula-detail-row'))
            expect(bodyTrKeys).toEqual(['r1', 'r1', 'r1_c1', 'r2'])
            expect(wrapper.find('[data-custom-tree-detail="r1"]').text()).toBe('Detail:Root 1')

            // Space selects focused row r1
            await tableEl.trigger('keydown', { key: ' ' })
            expect(wrapper.find('tr[data-tabula-tree-row="r1"]').attributes('aria-selected')).toBe('true')

            // ArrowLeft collapses r1; * expands all siblings at depth 0
            await tableEl.trigger('keydown', { key: 'ArrowLeft' })
            expect(wrapper.find('tr[data-tabula-tree-row="r1_c1"]').exists()).toBe(false)
            await tableEl.trigger('keydown', { key: '*' })
            expect(wrapper.find('tr[data-tabula-tree-row="r1_c1"]').exists()).toBe(true)

            // End + j/k navigation
            await tableEl.trigger('keydown', { key: 'End' })
            expect(wrapper.find('tr[data-tabula-tree-row="r2"]').attributes('tabindex')).toBe('0')
            await tableEl.trigger('keydown', { key: 'k' })
            expect(wrapper.find('tr[data-tabula-tree-row="r1_c1"]').attributes('tabindex')).toBe('0')

            wrapper.unmount()

            // RTL mirroring: ArrowLeft expands & descends, ArrowRight collapses
            const rtlPayload = createTablePayload({
                ...payload,
                schema: {
                    ...payload.schema,
                    dir: 'rtl',
                },
            })
            const rtlWrapper = mount(DataTable, {
                props: { initial: rtlPayload, transport, options: { syncUrl: false } },
            })
            await vi.dynamicImportSettled()
            await flushPromises()

            const rtlTable = rtlWrapper.find('table[data-tabula-tree-grid]')
            await rtlTable.trigger('keydown', { key: 'Home' })
            await rtlTable.trigger('keydown', { key: 'ArrowLeft' })
            expect(rtlWrapper.find('tr[data-tabula-tree-row="r1_c1"]').exists()).toBe(true)
            await rtlTable.trigger('keydown', { key: 'ArrowRight' })
            expect(rtlWrapper.find('tr[data-tabula-tree-row="r1_c1"]').exists()).toBe(false)
        })
    })

    describe('Parent rollups, editable lazy child rows, and affected_rows propagation', () => {
        it('renders rollups on parents only, preserves editable cell editing, and patches lazy children + parent rollups from POST /set', async () => {
            const transport = createMockTransport()
            const http = createScriptedHttpClient()

            http.enqueue(() =>
                httpOk({
                    parent_key: 'dept_1',
                    depth: 1,
                    data: [
                        createTableRow({
                            _key: 'team_1',
                            _version: 'v7',
                            _tree: makeTreeMeta({
                                parent_key: 'dept_1',
                                depth: 1,
                                ancestor_keys: ['dept_1'],
                            }),
                            _interactions: { budget: ['update'] },
                            cells: { name: 'API Team', budget: 5000 },
                        }),
                    ],
                    meta: { current_page: 1, per_page: 50, total: 1, has_more: false },
                }),
            )

            const payload = createTablePayload({
                schema: {
                    name: 'rollup_tree',
                    capabilities: { component_interactions: true },
                    view_modes: [
                        {
                            key: 'tree',
                            label: 'Tree',
                            icon: 'listTree',
                            component: 'tabula:view-tree',
                            default: true,
                            props: makeTreeViewProps({
                                rollups: {
                                    budget: {
                                        key: 'budget',
                                        aggregate: 'sum',
                                        scope: 'self_and_descendants',
                                        label: 'Subtree Sum',
                                    },
                                },
                            }),
                        },
                    ],
                },
                columns: [
                    createColumnSchema({ key: 'name', label: 'Department' }),
                    createColumnSchema({
                        key: 'budget',
                        label: 'Budget',
                        component: {
                            name: 'tabula:money',
                            props: { currency: 'USD', in_cents: true },
                            interactions: [],
                        },
                    }),
                ],
                rows: [
                    createTableRow({
                        _key: 'dept_1',
                        _tree: makeTreeMeta({
                            has_children: true,
                            children_count: 1,
                            is_leaf: false,
                            rollups: {
                                budget: {
                                    value: 15000,
                                    formatted: '$150.00',
                                    aggregate: 'sum',
                                    label: 'Subtree Sum',
                                    scope: 'self_and_descendants',
                                },
                            },
                        }),
                        cells: { name: 'Engineering', budget: 10000 },
                    }),
                    createTableRow({
                        _key: 'dept_leaf',
                        _tree: makeTreeMeta({
                            has_children: false,
                            is_leaf: true,
                            // Even if metadata were present, leaf rows must not render parent rollups
                            rollups: {
                                budget: {
                                    value: 99900,
                                    aggregate: 'sum',
                                    scope: 'descendants_only',
                                },
                            },
                        }),
                        cells: { name: 'Ops Leaf', budget: 9900 },
                    }),
                ],
                endpoints: { tree_children: '/departments/tree/{rowKey}/children' },
                state: { mode: 'tree' },
            })

            let invokeTeamBudget!: (
                interaction: string,
                payload?: Record<string, unknown>,
            ) => Promise<unknown>

            const wrapper = mount(DataTable, {
                props: {
                    initial: payload,
                    transport,
                    options: { syncUrl: false, httpClient: http.client },
                },
                slots: {
                    'cell-budget': ({ row, invoke }) => {
                        if (row._key === 'team_1') {
                            invokeTeamBudget = invoke
                        }
                        return h(
                            'span',
                            { 'data-custom-budget': row._key },
                            `Own:${String(row.cells['budget'])}`,
                        )
                    },
                },
            })
            await vi.dynamicImportSettled()
            await flushPromises()

            // Parent without cell slot override still shows rollup; when #cell-budget slot is active,
            // cell renders Own value alongside compact rollup badge!
            const parentRollup = wrapper.find(
                'tr[data-tabula-tree-row="dept_1"] [data-tabula-tree-rollup="true"]',
            )
            expect(parentRollup.exists()).toBe(true)
            expect(parentRollup.attributes('data-tabula-tree-rollup-aggregate')).toBe('sum')
            expect(parentRollup.text()).toContain('$150.00')
            expect(parentRollup.attributes('title')).toContain('$100.00')

            // Leaf row does not render rollup
            expect(
                wrapper.find('tr[data-tabula-tree-row="dept_leaf"] [data-tabula-tree-rollup="true"]').exists(),
            ).toBe(false)

            // Expand dept_1 to load lazy child team_1
            await wrapper.find('[data-tabula-tree-toggle="dept_1"]').trigger('click')
            await flushPromises()

            expect(wrapper.find('[data-custom-budget="team_1"]').text()).toBe('Own:5000')

            // Trigger cell interaction on lazy-loaded child team_1 -> updates child + parent rollup via affected_rows
            transport.enqueueSetResponse({
                ok: true,
                status: 'success',
                refresh: 'row',
                row: createTableRow({
                    _key: 'team_1',
                    _version: 'v8',
                    _tree: makeTreeMeta({
                        parent_key: 'dept_1',
                        depth: 1,
                        ancestor_keys: ['dept_1'],
                    }),
                    _interactions: { budget: ['update'] },
                    cells: { name: 'API Team', budget: 8000 },
                }),
                affected_rows: [
                    createTableRow({
                        _key: 'dept_1',
                        _tree: makeTreeMeta({
                            has_children: true,
                            children_count: 1,
                            is_leaf: false,
                            rollups: {
                                budget: {
                                    value: 18000,
                                    formatted: '$180.00',
                                    aggregate: 'sum',
                                    label: 'Subtree Sum',
                                    scope: 'self_and_descendants',
                                },
                            },
                        }),
                        cells: { name: 'Engineering', budget: 10000 },
                    }),
                ],
                meta: {},
            })

            await invokeTeamBudget('update', { value: 8000 })
            await flushPromises()

            // Verify component_interaction request payload kept exact shape + _version resolved via findExternalRow!
            expect(transport.setCalls[0]?.payload).toEqual({
                operation: 'component_interaction',
                row_key: 'team_1',
                column: 'budget',
                interaction: 'update',
                version: 'v7',
                payload: { value: 8000 },
            })
            expect(wrapper.find('[data-custom-budget="team_1"]').text()).toBe('Own:8000')
            expect(
                wrapper.find('tr[data-tabula-tree-row="dept_1"] [data-tabula-tree-rollup="true"]').text(),
            ).toContain('$180.00')
        })

        it('commits batch_component_interaction on editable lazy child cells and applies affected_rows rollups', async () => {
            const transport = createMockTransport()
            const http = createScriptedHttpClient()

            http.enqueue(() =>
                httpOk({
                    parent_key: 'dept_1',
                    depth: 1,
                    data: [
                        createTableRow({
                            _key: 'team_1',
                            _version: 'v3',
                            _tree: makeTreeMeta({
                                parent_key: 'dept_1',
                                depth: 1,
                                ancestor_keys: ['dept_1'],
                            }),
                            _interactions: { name: ['update'] },
                            cells: { name: 'API Team', budget: 5000 },
                        }),
                    ],
                    meta: { current_page: 1, per_page: 50, total: 1, has_more: false },
                }),
            )

            const payload = createTablePayload({
                schema: {
                    name: 'batch_tree',
                    capabilities: {
                        component_interactions: true,
                        batch_cell_editing: true,
                    },
                    view_modes: [
                        {
                            key: 'tree',
                            label: 'Tree',
                            icon: 'listTree',
                            component: 'tabula:view-tree',
                            default: true,
                            props: makeTreeViewProps({
                                rollups: {
                                    budget: {
                                        key: 'budget',
                                        aggregate: 'sum',
                                        scope: 'self_and_descendants',
                                        label: 'Subtree Sum',
                                    },
                                },
                            }),
                        },
                    ],
                },
                columns: [
                    createColumnSchema({
                        key: 'name',
                        label: 'Department',
                        component: {
                            name: 'tabula:editable-text',
                            props: {},
                            interactions: [{ name: 'update' }],
                        },
                    }),
                    createColumnSchema({
                        key: 'budget',
                        label: 'Budget',
                        component: {
                            name: 'tabula:money',
                            props: { currency: 'USD', in_cents: true },
                            interactions: [],
                        },
                    }),
                ],
                rows: [
                    createTableRow({
                        _key: 'dept_1',
                        _tree: makeTreeMeta({
                            has_children: true,
                            children_count: 1,
                            is_leaf: false,
                            rollups: {
                                budget: {
                                    value: 15000,
                                    formatted: '$150.00',
                                    aggregate: 'sum',
                                    label: 'Subtree Sum',
                                    scope: 'self_and_descendants',
                                },
                            },
                        }),
                        cells: { name: 'Engineering', budget: 10000 },
                    }),
                ],
                endpoints: { tree_children: '/departments/tree/{rowKey}/children' },
                state: { mode: 'tree' },
            })

            const wrapper = mount(DataTable, {
                props: {
                    initial: payload,
                    transport,
                    options: { syncUrl: false, httpClient: http.client },
                },
            })
            await vi.dynamicImportSettled()
            await flushPromises()

            await wrapper.find('[data-tabula-tree-toggle="dept_1"]').trigger('click')
            await flushPromises()

            // Enter batch edit mode and edit lazy child team_1's name cell
            await wrapper.find('[data-tabula-batch-toggle]').trigger('click')
            await vi.dynamicImportSettled()
            await flushPromises()
            const childCell = wrapper.find('tr[data-tabula-tree-row="team_1"] [data-tabula-cell="name"]')
            await childCell.find('[data-tabula-editable-trigger]').trigger('click')
            const editInput = childCell.find('input[type="text"]')
            await editInput.setValue('Core Platform Team')
            await editInput.trigger('keydown', { key: 'Enter' })
            await flushPromises()

            transport.enqueueSetResponse({
                ok: true,
                count: 1,
                updated_rows: [
                    createTableRow({
                        _key: 'team_1',
                        _version: 'v4',
                        _tree: makeTreeMeta({
                            parent_key: 'dept_1',
                            depth: 1,
                            ancestor_keys: ['dept_1'],
                        }),
                        _interactions: { name: ['update'] },
                        cells: { name: 'Core Platform Team', budget: 5000 },
                    }),
                ],
                affected_rows: [
                    createTableRow({
                        _key: 'dept_1',
                        _tree: makeTreeMeta({
                            has_children: true,
                            children_count: 1,
                            is_leaf: false,
                            rollups: {
                                budget: {
                                    value: 25000,
                                    formatted: '$250.00',
                                    aggregate: 'sum',
                                    label: 'Subtree Sum',
                                    scope: 'self_and_descendants',
                                },
                            },
                        }),
                        cells: { name: 'Engineering', budget: 10000 },
                    }),
                ],
            })

            await wrapper.find('[data-tabula-batch-save]').trigger('click')
            await flushPromises()

            // Verify batch_component_interaction payload keeps strict original shape & sends version
            expect(transport.setCalls[0]?.payload).toEqual({
                operation: 'batch_component_interaction',
                changes: [
                    {
                        row_key: 'team_1',
                        column: 'name',
                        interaction: 'update',
                        payload: { value: 'Core Platform Team' },
                        version: 'v3',
                    },
                ],
            })
            expect(
                wrapper.find('tr[data-tabula-tree-row="team_1"] [data-tabula-cell="name"]').text(),
            ).toContain('Core Platform Team')
            expect(
                wrapper.find('tr[data-tabula-tree-row="dept_1"] [data-tabula-tree-rollup="true"]').text(),
            ).toContain('$250.00')
        })
    })

    describe('Cascade selection & drag-and-drop / keyboard reparenting', () => {
        it('supports cascade_descendants selection with indeterminate state & unloaded-children hint', async () => {
            const transport = createMockTransport()
            const payload = createTablePayload({
                schema: {
                    name: 'cascade_select_tree',
                    capabilities: { row_selection: true },
                    selection: { enabled: true },
                    view_modes: [
                        {
                            key: 'tree',
                            label: 'Tree',
                            icon: 'listTree',
                            component: 'tabula:view-tree',
                            default: true,
                            props: makeTreeViewProps({
                                strategy: 'eager',
                                selection_mode: 'cascade_descendants',
                            }),
                        },
                    ],
                },
                columns: [createColumnSchema({ key: 'name', label: 'Name' })],
                rows: [
                    createTableRow({
                        _key: 'p1',
                        _tree: makeTreeMeta({
                            has_children: true,
                            children_count: 2,
                            is_leaf: false,
                            expanded: true,
                        }),
                        cells: { name: 'Parent 1' },
                    }),
                    createTableRow({
                        _key: 'c1',
                        _tree: makeTreeMeta({ parent_key: 'p1', depth: 1, ancestor_keys: ['p1'] }),
                        cells: { name: 'Child 1' },
                    }),
                    createTableRow({
                        _key: 'c2',
                        _tree: makeTreeMeta({ parent_key: 'p1', depth: 1, ancestor_keys: ['p1'] }),
                        cells: { name: 'Child 2' },
                    }),
                    createTableRow({
                        _key: 'collapsed_lazy',
                        _tree: makeTreeMeta({
                            has_children: true,
                            children_count: 5,
                            is_leaf: false,
                            expanded: false,
                        }),
                        cells: { name: 'Unloaded Parent' },
                    }),
                ],
                state: { mode: 'tree' },
            })

            const wrapper = mount(DataTable, {
                props: { initial: payload, transport, options: { syncUrl: false } },
            })
            await vi.dynamicImportSettled()
            await flushPromises()

            const p1Checkbox = wrapper.find(
                'tr[data-tabula-tree-row="p1"] [data-tabula-select-cell] input[type="checkbox"]',
            )
            const c1Checkbox = wrapper.find(
                'tr[data-tabula-tree-row="c1"] [data-tabula-select-cell] input[type="checkbox"]',
            )
            const collapsedCheckbox = wrapper.find(
                'tr[data-tabula-tree-row="collapsed_lazy"] [data-tabula-select-cell] input[type="checkbox"]',
            )

            // Collapsed parent without loaded children exposes unloaded-children hint
            expect(collapsedCheckbox.attributes('aria-description')).toContain('Expand')

            // Check p1 -> selects p1, c1, c2
            await p1Checkbox.setValue(true)
            await flushPromises()
            expect(wrapper.find('tr[data-tabula-tree-row="c1"]').attributes('aria-selected')).toBe('true')
            expect(wrapper.find('tr[data-tabula-tree-row="c2"]').attributes('aria-selected')).toBe('true')
            expect(p1Checkbox.attributes('aria-checked')).toBe('true')

            // Uncheck c1 -> p1 becomes mixed / indeterminate
            await c1Checkbox.setValue(false)
            await flushPromises()
            expect(p1Checkbox.attributes('aria-checked')).toBe('mixed')
            expect((p1Checkbox.element as HTMLInputElement).indeterminate).toBe(true)

            // Uncheck p1 -> deselects all remaining descendants
            await p1Checkbox.setValue(false)
            await flushPromises()
            expect(wrapper.find('tr[data-tabula-tree-row="c2"]').attributes('aria-selected')).toBe('false')
        })

        it('performs drag-and-drop reparenting with invalid target feedback, 600ms dwell expand, root promotion, keyboard fallback, and 422 rollback', async () => {
            const transport = createMockTransport()
            const http = createScriptedHttpClient()

            http.enqueue(() =>
                httpOk({
                    parent_key: 'p2',
                    depth: 1,
                    data: [
                        createTableRow({
                            _key: 'p2_child',
                            _tree: makeTreeMeta({ parent_key: 'p2', depth: 1, ancestor_keys: ['p2'] }),
                            cells: { name: 'Existing P2 Child' },
                        }),
                    ],
                    meta: { current_page: 1, per_page: 50, total: 1, has_more: false },
                }),
            )

            const payload = createTablePayload({
                schema: {
                    name: 'reparent_tree',
                    capabilities: { keyboard_navigation: true },
                    view_modes: [
                        {
                            key: 'tree',
                            label: 'Tree',
                            icon: 'listTree',
                            component: 'tabula:view-tree',
                            default: true,
                            props: makeTreeViewProps({
                                strategy: 'lazy',
                                can_reparent: true,
                                allow_root_drop: true,
                                has_order_column: true,
                            }),
                        },
                    ],
                },
                columns: [
                    createColumnSchema({ key: 'name', label: 'Name', pinnable: true, default_pin: 'left' }),
                    createColumnSchema({ key: 'code', label: 'Code' }),
                ],
                rows: [
                    createTableRow({
                        _key: 'p1',
                        _version: 'ver_p1',
                        _tree: makeTreeMeta({
                            has_children: true,
                            children_count: 1,
                            is_leaf: false,
                            expanded: true,
                        }),
                        cells: { name: 'Parent 1', code: 'P1' },
                    }),
                    createTableRow({
                        _key: 'c1',
                        _version: 'ver_c1',
                        _tree: makeTreeMeta({
                            parent_key: 'p1',
                            depth: 1,
                            ancestor_keys: ['p1'],
                        }),
                        cells: { name: 'Child 1', code: 'C1' },
                    }),
                    createTableRow({
                        _key: 'p2',
                        _tree: makeTreeMeta({
                            has_children: true,
                            children_count: 1,
                            is_leaf: false,
                            expanded: false,
                        }),
                        cells: { name: 'Parent 2', code: 'P2' },
                    }),
                ],
                endpoints: { tree_children: '/nodes/tree/{rowKey}/children' },
                state: { mode: 'tree' },
            })

            const wrapper = mount(DataTable, {
                props: {
                    initial: payload,
                    transport,
                    options: { syncUrl: false, httpClient: http.client },
                },
            })
            await vi.dynamicImportSettled()
            await flushPromises()

            // Verify pinned column attribute
            expect(
                wrapper.find('th[data-tabula-col-header="name"]').attributes('data-tabula-pin-edge'),
            ).toBe('start')

            vi.useFakeTimers()

            // Start dragging p1 -> reveals root dropzone
            const { dataTransfer } = makeDataTransferStub()
            const dragHandle = wrapper.find('[data-tabula-tree-drag-handle="p1"]')
            expect(dragHandle.exists()).toBe(true)
            await dragHandle.trigger('dragstart', { dataTransfer })
            expect(dataTransfer.getData(TREE_NODE_MIME)).toBe('p1')
            expect(wrapper.find('[data-tabula-tree-root-dropzone]').exists()).toBe(true)

            // Dragging p1 over its own child c1 marks invalid drop target
            const c1Tr = wrapper.find('tr[data-tabula-tree-row="c1"]')
            ;(c1Tr.element as HTMLElement).getBoundingClientRect = () =>
                ({ top: 0, height: 100 } as DOMRect)
            await c1Tr.trigger('dragover', { dataTransfer, clientY: 50 })
            expect(c1Tr.attributes('data-tabula-tree-drop-invalid')).toBe('true')

            // Dragging p1 inside collapsed p2 for 600ms auto-expands p2!
            const p2Tr = wrapper.find('tr[data-tabula-tree-row="p2"]')
            ;(p2Tr.element as HTMLElement).getBoundingClientRect = () =>
                ({ top: 100, height: 100 } as DOMRect)
            await p2Tr.trigger('dragover', { dataTransfer, clientY: 150 })
            expect(p2Tr.attributes('data-tabula-tree-drop-invalid')).toBeUndefined()
            expect(p2Tr.attributes('data-tabula-tree-drop-position')).toBe('inside')

            vi.advanceTimersByTime(600)
            await flushPromises()
            expect(wrapper.find('tr[data-tabula-tree-row="p2_child"]').exists()).toBe(true)

            // 1. Server 422 rejection keeps tree intact & displays reparent error alert
            transport.enqueueSetResponse(
                new TableHttpError({
                    message: 'Cannot move into descendant.',
                    status: 422,
                    code: 'tree_cycle_detected',
                    errors: {},
                }),
            )
            await p2Tr.trigger('drop', { dataTransfer, clientY: 150 })
            await flushPromises()
            expect(wrapper.find('[data-tabula-tree-reparent-error]').text()).toContain(
                'Cannot move into descendant.',
            )

            // Dismiss error alert
            await wrapper.find('[data-tabula-tree-reparent-error] button').trigger('click')
            expect(wrapper.find('[data-tabula-tree-reparent-error]').exists()).toBe(false)

            // 2. Successful reparent of p1 inside p2 with undo token & affected_rows
            vi.useRealTimers()
            const dt2 = makeDataTransferStub()
            await wrapper.find('[data-tabula-tree-drag-handle="p1"]').trigger('dragstart', {
                dataTransfer: dt2.dataTransfer,
            })

            transport.enqueueSetResponse({
                ok: true,
                status: 'success',
                message: 'Row moved.',
                refresh: 'none',
                row: createTableRow({
                    _key: 'p1',
                    _version: 'ver_p1_2',
                    _tree: makeTreeMeta({
                        parent_key: 'p2',
                        depth: 1,
                        has_children: true,
                        children_count: 1,
                        is_leaf: false,
                        expanded: true,
                        ancestor_keys: ['p2'],
                    }),
                    cells: { name: 'Parent 1', code: 'P1' },
                }),
                affected_rows: [
                    createTableRow({
                        _key: 'p2',
                        _tree: makeTreeMeta({
                            has_children: true,
                            children_count: 2,
                            is_leaf: false,
                            expanded: true,
                        }),
                        cells: { name: 'Parent 2', code: 'P2' },
                    }),
                ],
                undo: {
                    token: 'undo_reparent_1',
                    label: 'Move undone',
                    expires_in_seconds: 30,
                },
                meta: {},
            })

            await p2Tr.trigger('drop', { dataTransfer: dt2.dataTransfer, clientY: 150 })
            await flushPromises()

            expect(transport.setCalls.at(-1)?.payload).toEqual({
                operation: 'reparent_row',
                row_key: 'p1',
                target_parent_key: 'p2',
                position: 'inside',
                sibling_key: null,
                version: 'ver_p1',
            })
            expect(wrapper.find('tr[data-tabula-tree-row="p1"]').attributes('aria-level')).toBe('2')

            // 3. Root dropzone reparents c1 to root via root dropzone
            const dt3 = makeDataTransferStub()
            await wrapper.find('[data-tabula-tree-drag-handle="c1"]').trigger('dragstart', {
                dataTransfer: dt3.dataTransfer,
            })
            transport.enqueueSetResponse({
                ok: true,
                status: 'success',
                message: 'Moved to root.',
                refresh: 'none',
                row: createTableRow({
                    _key: 'c1',
                    _version: 'ver_c1_2',
                    _tree: makeTreeMeta({ parent_key: null, depth: 0 }),
                    cells: { name: 'Child 1', code: 'C1' },
                }),
                affected_rows: [],
                undo: null,
                meta: {},
            })
            await wrapper.find('[data-tabula-tree-root-dropzone]').trigger('drop', {
                dataTransfer: dt3.dataTransfer,
            })
            await flushPromises()
            expect(wrapper.find('tr[data-tabula-tree-row="c1"]').attributes('aria-level')).toBe('1')

            // 4. Keyboard/accessible Move Dialog fallback moves c1 inside p2
            await wrapper.find('[data-tabula-tree-move-btn="c1"]').trigger('click')
            const dialog = wrapper.find('[data-tabula-tree-move-dialog]')
            expect(dialog.exists()).toBe(true)
            await dialog.find('select[data-tabula-tree-move-select]').setValue('p2')
            transport.enqueueSetResponse({
                ok: true,
                status: 'success',
                message: 'Moved via dialog.',
                refresh: 'none',
                row: createTableRow({
                    _key: 'c1',
                    _version: 'ver_c1_3',
                    _tree: makeTreeMeta({ parent_key: 'p2', depth: 1, ancestor_keys: ['p2'] }),
                    cells: { name: 'Child 1', code: 'C1' },
                }),
                affected_rows: [],
                undo: null,
                meta: {},
            })
            await dialog.find('[data-tabula-tree-move-confirm]').trigger('click')
            await flushPromises()
            expect(transport.setCalls.at(-1)?.payload).toMatchObject({
                operation: 'reparent_row',
                row_key: 'c1',
                target_parent_key: 'p2',
            })

            // 5. Alt+ArrowUp reorders siblings cleanly
            const c1FocusTr = wrapper.find('tr[data-tabula-tree-row="c1"]')
            await c1FocusTr.trigger('focus')
            transport.enqueueSetResponse({
                ok: true,
                status: 'success',
                message: 'Reordered.',
                refresh: 'none',
                row: createTableRow({
                    _key: 'c1',
                    _version: 'ver_c1_4',
                    _tree: makeTreeMeta({ parent_key: 'p2', depth: 1, ancestor_keys: ['p2'] }),
                    cells: { name: 'Child 1', code: 'C1' },
                }),
                affected_rows: [],
                undo: null,
                meta: {},
            })
            await wrapper.find('table[data-tabula-tree-grid]').trigger('keydown', {
                key: 'ArrowUp',
                altKey: true,
            })
            await flushPromises()
            expect(transport.setCalls.at(-1)?.payload).toMatchObject({
                operation: 'reparent_row',
                row_key: 'c1',
                target_parent_key: 'p2',
                position: 'before',
                sibling_key: 'p1',
            })
        })
    })

    describe('Virtualization, row locking, and slot/event forwarding through DataTableContent', () => {
        it('virtualizes flattened visibleNodes, shows lock badges on locked nodes, and forwards custom slots & row-click', async () => {
            const transport = createMockTransport()
            const rows: TableRow[] = Array.from({ length: 40 }, (_, idx) =>
                createTableRow({
                    _key: `v_${idx}`,
                    ...(idx === 0
                        ? {
                              _locked_by: {
                                  user_id: 'other_user',
                                  name: 'Jane',
                                  expires_at: '2099-01-01T00:00:00Z',
                              },
                          }
                        : {}),
                    _tree: makeTreeMeta({
                        depth: 0,
                        has_children: idx === 1,
                        children_count: idx === 1 ? 1 : 0,
                        is_leaf: idx !== 1,
                        expanded: false,
                    }),
                    cells: { name: `Node ${idx}` },
                }),
            )
            // Add nested child under v_1
            rows.splice(
                2,
                0,
                createTableRow({
                    _key: 'v_1_child',
                    _tree: makeTreeMeta({ parent_key: 'v_1', depth: 1, ancestor_keys: ['v_1'] }),
                    cells: { name: 'Child of Node 1' },
                }),
            )

            const payload = createTablePayload({
                schema: {
                    name: 'virtual_tree',
                    pagination_mode: 'none',
                    max_height: '320px',
                    lock_config: {
                        block_other_editors: true,
                        ttl_seconds: 60,
                        heartbeat_seconds: 20,
                    },
                    virtualization: {
                        enabled: true,
                        chunk_size: 20,
                        row_height: 40,
                    },
                    view_modes: [
                        {
                            key: 'tree',
                            label: 'Tree',
                            icon: 'listTree',
                            component: 'tabula:view-tree',
                            default: true,
                            props: makeTreeViewProps({
                                strategy: 'eager',
                                can_reparent: true,
                            }),
                        },
                    ],
                },
                columns: [createColumnSchema({ key: 'name', label: 'Node' })],
                rows,
                summaries: {
                    name: [{ key: 'count', label: 'Count', value: 41, scope: 'filtered' }],
                },
                state: { mode: 'tree' },
            })

            const wrapper = mount(DataTable, {
                props: {
                    initial: payload,
                    transport,
                    options: { syncUrl: false },
                },
                slots: {
                    'header-name': () => h('span', { 'data-slot-hdr': '1' }, 'Custom Header'),
                    'cell-name': ({ row }) => h('span', { 'data-slot-cell': row._key }, String(row.cells['name'])),
                    'summary-name': ({ summaries }) =>
                        h('span', { 'data-slot-sum': '1' }, `Sum:${summaries[0]?.value}`),
                },
            })
            await vi.dynamicImportSettled()
            await flushPromises()

            expect(wrapper.find('[data-slot-hdr="1"]').text()).toBe('Custom Header')
            expect(wrapper.find('[data-slot-sum="1"]').text()).toBe('Sum:41')

            // Row v_0 is locked by another editor: badge rendered & drag handle omitted
            expect(wrapper.find('[data-tabula-row-lock="v_0"]').text()).toContain('Jane')
            expect(wrapper.find('tr[data-tabula-tree-row="v_0"]').attributes('data-tabula-row-locked')).toBe('true')
            expect(wrapper.find('[data-tabula-tree-drag-handle="v_0"]').exists()).toBe(false)
            expect(wrapper.find('[data-tabula-tree-drag-handle="v_1"]').exists()).toBe(true)

            // Virtualization renders subset of rows + bottom spacer
            expect(wrapper.find('[data-tabula-virtual-spacer="bottom"]').exists()).toBe(true)
            const initialRenderedCount = wrapper.findAll('tr[data-tabula-tree-row]').length
            expect(initialRenderedCount).toBeLessThan(40)

            // Expand v_1 -> inserts v_1_child reactively
            await wrapper.find('[data-tabula-tree-toggle="v_1"]').trigger('click')
            await flushPromises()
            expect(wrapper.find('tr[data-tabula-tree-row="v_1_child"]').exists()).toBe(true)

            // Row click event forwards cleanly through DataTableContent
            await wrapper.find('tr[data-tabula-tree-row="v_1"]').trigger('click')
            expect(wrapper.emitted('row-click')).toHaveLength(1)
        })
    })

    describe('Accessibility, keyboard isolation, focus management, and lazy child parity (Review Blockers)', () => {
        function makeRowAction(overrides: Partial<ActionSchema> & { key: string; label: string }): ActionSchema {
            return {
                type: 'function',
                icon: null,
                variant: 'secondary',
                confirm: null,
                fields: [],
                route: null,
                frontend: null,
                modal: null,
                ...overrides,
            } as ActionSchema
        }

        it('keeps row-action menus and group dropdowns keyboard-isolated, accessible, and disabled on locked rows', async () => {
            const transport = createMockTransport()
            const actions: ActionSchema[] = [
                makeRowAction({
                    key: 'edit',
                    label: 'Edit Item',
                    icon: 'pencil',
                    icon_only: true,
                }),
                {
                    type: 'group',
                    key: 'more_group',
                    label: 'Row Options',
                    icon: null,
                    variant: 'secondary',
                    confirm: null,
                    fields: [],
                    trigger_style: 'button',
                    actions: [
                        makeRowAction({ key: 'archive', label: 'Archive', variant: 'danger' }),
                        makeRowAction({ key: 'duplicate', label: 'Duplicate' }),
                    ],
                },
            ]

            const rows = [
                createTableRow({
                    _key: 'r1',
                    _tree: makeTreeMeta({ depth: 0 }),
                    cells: { name: 'Unlocked Row' },
                }),
                createTableRow({
                    _key: 'r2',
                    _locked_by: {
                        user_id: 'other',
                        name: 'Alice',
                        expires_at: '2099-01-01T00:00:00Z',
                    },
                    _tree: makeTreeMeta({ depth: 0 }),
                    cells: { name: 'Locked Row' },
                }),
            ]

            // 1. Standalone actions + group dropdowns
            const groupPayload = createTablePayload({
                schema: {
                    name: 'tree_group_actions',
                    capabilities: { keyboard_navigation: true },
                    lock_config: {
                        block_other_editors: true,
                        ttl_seconds: 60,
                        heartbeat_seconds: 20,
                    },
                    row_actions: actions,
                    view_modes: [
                        {
                            key: 'tree',
                            label: 'Tree',
                            icon: 'listTree',
                            component: 'tabula:view-tree',
                            default: true,
                            props: makeTreeViewProps(),
                        },
                    ],
                },
                columns: [createColumnSchema({ key: 'name', label: 'Name', sortable: true })],
                rows,
                state: { mode: 'tree' },
            })

            const groupWrapper = mount(DataTable, {
                attachTo: document.body,
                props: { initial: groupPayload, transport, options: { syncUrl: false } },
            })
            await vi.dynamicImportSettled()
            await flushPromises()

            // Single icon_only action has aria-label, title, sr-only span, and lock disablement
            const r1SingleBtn = groupWrapper.find('tr[data-tabula-tree-row="r1"] [data-tabula-action="edit"]')
            expect(r1SingleBtn.attributes('aria-label')).toBe('Edit Item')
            expect(r1SingleBtn.attributes('title')).toBe('Edit Item')
            expect(r1SingleBtn.find('span.sr-only').text()).toBe('Edit Item')
            expect((r1SingleBtn.element as HTMLButtonElement).disabled).toBe(false)

            const r2SingleBtn = groupWrapper.find('tr[data-tabula-tree-row="r2"] [data-tabula-action="edit"]')
            expect((r2SingleBtn.element as HTMLButtonElement).disabled).toBe(true)

            // Group trigger renders button label, aria-label, and lock disablement
            const r1GroupTrigger = groupWrapper.find(
                'tr[data-tabula-tree-row="r1"] [data-tabula-action="more_group"]',
            )
            expect(r1GroupTrigger.attributes('aria-label')).toBe('Row Options')
            expect(r1GroupTrigger.text()).toContain('Row Options')
            expect((r1GroupTrigger.element as HTMLButtonElement).disabled).toBe(false)

            const r2GroupTrigger = groupWrapper.find(
                'tr[data-tabula-tree-row="r2"] [data-tabula-action="more_group"]',
            )
            expect((r2GroupTrigger.element as HTMLButtonElement).disabled).toBe(true)

            // ArrowDown on group trigger opens menu & moves focus inside without table stealing focus
            await groupWrapper.find('tr[data-tabula-tree-row="r1"]').trigger('focus')
            ;(r1GroupTrigger.element as HTMLElement).focus()
            await r1GroupTrigger.trigger('keydown', { key: 'ArrowDown' })
            await nextTick()
            await flushPromises()

            const archiveItem = groupWrapper.find('[role="menu"] [data-tabula-action="archive"]')
            const dupItem = groupWrapper.find('[role="menu"] [data-tabula-action="duplicate"]')
            expect(archiveItem.exists()).toBe(true)
            expect(document.activeElement).toBe(archiveItem.element)
            expect(groupWrapper.find('tr[data-tabula-tree-row="r2"]').attributes('tabindex')).toBe('-1')

            // ArrowDown & ArrowRight inside menu keep focus inside menu
            await archiveItem.trigger('keydown', { key: 'ArrowDown' })
            expect(document.activeElement).toBe(dupItem.element)
            await dupItem.trigger('keydown', { key: 'ArrowRight' })
            expect(document.activeElement).toBe(dupItem.element)

            // Escape closes menu and returns focus to trigger
            await dupItem.trigger('keydown', { key: 'Escape' })
            await nextTick()
            expect(groupWrapper.find('[role="menu"]').exists()).toBe(false)
            expect(document.activeElement).toBe(r1GroupTrigger.element)

            // ArrowDown inside thead sort button does not steal focus onto a row
            const sortBtn = groupWrapper.find('thead th button')
            ;(sortBtn.element as HTMLElement).focus()
            await sortBtn.trigger('keydown', { key: 'ArrowDown' })
            expect(document.activeElement).toBe(sortBtn.element)

            groupWrapper.unmount()

            // 2. Consolidated row_actions_menu
            const menuPayload = createTablePayload({
                schema: {
                    name: 'tree_row_menu',
                    capabilities: { keyboard_navigation: true },
                    lock_config: {
                        block_other_editors: true,
                        ttl_seconds: 60,
                        heartbeat_seconds: 20,
                    },
                    row_actions: actions,
                    row_actions_menu: { enabled: true, trigger_style: 'ellipsis', label: 'Actions Menu' },
                    view_modes: [
                        {
                            key: 'tree',
                            label: 'Tree',
                            icon: 'listTree',
                            component: 'tabula:view-tree',
                            default: true,
                            props: makeTreeViewProps(),
                        },
                    ],
                },
                columns: [createColumnSchema({ key: 'name', label: 'Name' })],
                rows,
                state: { mode: 'tree' },
            })

            const menuWrapper = mount(DataTable, {
                attachTo: document.body,
                props: { initial: menuPayload, transport, options: { syncUrl: false } },
            })
            await vi.dynamicImportSettled()
            await flushPromises()

            const r1MenuTrigger = menuWrapper.find('[data-tabula-row-actions-menu="r1"]')
            const r2MenuTrigger = menuWrapper.find('[data-tabula-row-actions-menu="r2"]')
            expect(r1MenuTrigger.attributes('aria-label')).toBe('Actions Menu')
            expect(r1MenuTrigger.find('span.sr-only').text()).toBe('Actions Menu')
            expect((r2MenuTrigger.element as HTMLButtonElement).disabled).toBe(true)

            ;(r1MenuTrigger.element as HTMLElement).focus()
            await r1MenuTrigger.trigger('keydown', { key: 'ArrowDown' })
            await nextTick()
            await flushPromises()

            const firstMenuItem = menuWrapper.find('[role="menu"] [data-tabula-action="edit"]')
            const lastMenuItem = menuWrapper.find('[role="menu"] [data-tabula-action="duplicate"]')
            expect(document.activeElement).toBe(firstMenuItem.element)
            await firstMenuItem.trigger('keydown', { key: 'End' })
            expect(document.activeElement).toBe(lastMenuItem.element)
            expect(menuWrapper.find('tr[data-tabula-tree-row="r2"]').attributes('tabindex')).toBe('-1')

            menuWrapper.unmount()
        })

        it('moves DOM focus from outer DataTable section into tree rows and scrolls virtualized tree on End/Home', async () => {
            const transport = createMockTransport()
            const rows: TableRow[] = Array.from({ length: 40 }, (_, idx) =>
                createTableRow({
                    _key: `v_${idx}`,
                    _tree: makeTreeMeta({ depth: 0 }),
                    cells: { name: `Item ${idx}` },
                }),
            )

            const payload = createTablePayload({
                schema: {
                    name: 'virtual_kb_tree',
                    pagination_mode: 'none',
                    max_height: '320px',
                    capabilities: { keyboard_navigation: true },
                    virtualization: {
                        enabled: true,
                        chunk_size: 20,
                        row_height: 40,
                    },
                    view_modes: [
                        {
                            key: 'tree',
                            label: 'Tree',
                            icon: 'listTree',
                            component: 'tabula:view-tree',
                            default: true,
                            props: makeTreeViewProps({ strategy: 'eager' }),
                        },
                    ],
                },
                columns: [createColumnSchema({ key: 'name', label: 'Node' })],
                rows,
                state: { mode: 'tree' },
            })

            const wrapper = mount(DataTable, {
                attachTo: document.body,
                props: { initial: payload, transport, options: { syncUrl: false } },
            })
            await vi.dynamicImportSettled()
            await flushPromises()

            // Focus outer <section tabindex="-1"> and press ArrowDown -> moves DOM focus into row v_0
            const section = wrapper.find('section[data-tabula-table]')
            ;(section.element as HTMLElement).focus()
            await section.trigger('keydown', { key: 'ArrowDown' })
            await nextTick()
            await flushPromises()
            expect(document.activeElement).toBe(wrapper.find('tr[data-tabula-tree-row="v_0"]').element)

            // Press End -> scrolls virtual container and moves DOM focus to last row v_39
            const tableEl = wrapper.find('table[data-tabula-tree-grid]')
            await tableEl.trigger('keydown', { key: 'End' })
            await nextTick()
            await flushPromises()

            const scrollContainer = wrapper.find('[data-tabula-scroll-container]').element as HTMLDivElement
            expect(scrollContainer.scrollTop).toBeGreaterThan(0)
            const lastRowEl = wrapper.find('tr[data-tabula-tree-row="v_39"]')
            expect(lastRowEl.exists()).toBe(true)
            expect(document.activeElement).toBe(lastRowEl.element)

            // Press Home -> scrolls back to 0 and focuses v_0
            await tableEl.trigger('keydown', { key: 'Home' })
            await nextTick()
            await flushPromises()
            expect(scrollContainer.scrollTop).toBe(0)
            expect(document.activeElement).toBe(wrapper.find('tr[data-tabula-tree-row="v_0"]').element)

            wrapper.unmount()
        })

        it('traps focus, wires aria-labelledby and select label, and restores focus on close in the Move dialog', async () => {
            const transport = createMockTransport()
            const payload = createTablePayload({
                schema: {
                    name: 'move_dialog_a11y',
                    view_modes: [
                        {
                            key: 'tree',
                            label: 'Tree',
                            icon: 'listTree',
                            component: 'tabula:view-tree',
                            default: true,
                            props: makeTreeViewProps({
                                strategy: 'eager',
                                can_reparent: true,
                                allow_root_drop: true,
                            }),
                        },
                    ],
                },
                columns: [createColumnSchema({ key: 'name', label: 'Name' })],
                rows: [
                    createTableRow({
                        _key: 'p1',
                        _tree: makeTreeMeta({ has_children: true, is_leaf: false, expanded: true }),
                        cells: { name: 'Parent 1' },
                    }),
                    createTableRow({
                        _key: 'c1',
                        _tree: makeTreeMeta({ parent_key: 'p1', depth: 1, ancestor_keys: ['p1'] }),
                        cells: { name: 'Child 1' },
                    }),
                ],
                state: { mode: 'tree' },
            })

            const wrapper = mount(DataTable, {
                attachTo: document.body,
                props: { initial: payload, transport, options: { syncUrl: false } },
            })
            await vi.dynamicImportSettled()
            await flushPromises()

            const moveBtn = wrapper.find('[data-tabula-tree-move-btn="c1"]')
            ;(moveBtn.element as HTMLElement).focus()
            await moveBtn.trigger('click')
            await nextTick()
            await flushPromises()

            const dialog = wrapper.find('[data-tabula-tree-move-dialog]')
            expect(dialog.attributes('role')).toBe('dialog')
            expect(dialog.attributes('aria-modal')).toBe('true')
            const labelledBy = dialog.attributes('aria-labelledby')
            expect(labelledBy).toBeTruthy()
            expect(dialog.find(`h3#${labelledBy}`).exists()).toBe(true)

            const select = dialog.find('select[data-tabula-tree-move-select]')
            const selectId = select.attributes('id')
            expect(selectId).toBeTruthy()
            expect(dialog.find(`label[for="${selectId}"]`).exists()).toBe(true)
            expect(select.attributes('aria-label')).toBeTruthy()

            // Initial focus moves inside dialog onto the select control
            expect(document.activeElement).toBe(select.element)

            // Shift+Tab from first focusable wraps to last button (Confirm)
            const confirmBtn = dialog.find('[data-tabula-tree-move-confirm]')
            document.dispatchEvent(
                new KeyboardEvent('keydown', { key: 'Tab', shiftKey: true, bubbles: true, cancelable: true }),
            )
            expect(document.activeElement).toBe(confirmBtn.element)

            // Tab from last focusable wraps back to select
            document.dispatchEvent(
                new KeyboardEvent('keydown', { key: 'Tab', bubbles: true, cancelable: true }),
            )
            expect(document.activeElement).toBe(select.element)

            // Escape closes dialog and restores focus to trigger button
            document.dispatchEvent(
                new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }),
            )
            await nextTick()
            await flushPromises()
            expect(wrapper.find('[data-tabula-tree-move-dialog]').exists()).toBe(false)
            expect(document.activeElement).toBe(moveBtn.element)

            wrapper.unmount()
        })

        it('supports lazy child lock badges, batch edit revert & _version fallback, and row-detail staleness via findExternalRow', async () => {
            const transport = createMockTransport()
            const http = createScriptedHttpClient()

            http.enqueue(() =>
                httpOk({
                    parent_key: 'dept_1',
                    depth: 1,
                    data: [
                        createTableRow({
                            _key: 'team_locked',
                            _version: 'v5',
                            _locked_by: {
                                user_id: 'user_2',
                                name: 'Bob',
                                expires_at: '2099-01-01T00:00:00Z',
                            },
                            _tree: makeTreeMeta({
                                parent_key: 'dept_1',
                                depth: 1,
                                ancestor_keys: ['dept_1'],
                            }),
                            _interactions: { name: ['update'] },
                            cells: { name: 'Locked Team' },
                        }),
                        createTableRow({
                            _key: 'team_edit',
                            _version: 'v9',
                            _tree: makeTreeMeta({
                                parent_key: 'dept_1',
                                depth: 1,
                                ancestor_keys: ['dept_1'],
                            }),
                            _interactions: { name: ['update'] },
                            cells: { name: 'Mobile Team' },
                        }),
                    ],
                    meta: { current_page: 1, per_page: 50, total: 2, has_more: false },
                }),
            )

            transport.enqueueRowDetailsResponse({
                row_key: 'team_edit',
                version: 'v1', // Stale relative to team_edit._version === 'v9'
                heading: 'Stale',
                sections: [],
                actions: [],
            })
            transport.enqueueRowDetailsResponse({
                row_key: 'team_edit',
                version: 'v9',
                heading: 'Fresh Detail',
                sections: [],
                actions: [],
            })

            const payload = createTablePayload({
                schema: {
                    name: 'lazy_parity_tree',
                    capabilities: {
                        component_interactions: true,
                        batch_cell_editing: true,
                        row_expanding: true,
                    },
                    lock_config: {
                        block_other_editors: true,
                        ttl_seconds: 60,
                        heartbeat_seconds: 20,
                    },
                    row_component: {
                        name: 'tabula:row-detail',
                        props: {},
                        interactions: [],
                        presentation: 'inline',
                        mode: 'lazy',
                    },
                    view_modes: [
                        {
                            key: 'tree',
                            label: 'Tree',
                            icon: 'listTree',
                            component: 'tabula:view-tree',
                            default: true,
                            props: makeTreeViewProps(),
                        },
                    ],
                },
                columns: [
                    createColumnSchema({
                        key: 'name',
                        label: 'Department',
                        component: {
                            name: 'tabula:editable-text',
                            props: {},
                            interactions: [{ name: 'update' }],
                        },
                    }),
                ],
                rows: [
                    createTableRow({
                        _key: 'dept_1',
                        _tree: makeTreeMeta({
                            has_children: true,
                            children_count: 2,
                            is_leaf: false,
                        }),
                        cells: { name: 'Engineering' },
                    }),
                ],
                endpoints: {
                    tree_children: '/departments/tree/{rowKey}/children',
                    row_details: '/departments/row/{rowKey}/details',
                },
                state: { mode: 'tree' },
            })

            let capturedTable!: UseServerTableReturn

            const wrapper = mount(DataTable, {
                props: {
                    initial: payload,
                    transport,
                    options: { syncUrl: false, httpClient: http.client },
                },
                slots: {
                    'header-name': ({ table }) => {
                        capturedTable = table
                        return h('span', 'Department')
                    },
                    'row-detail': ({ detail }) =>
                        h('div', { 'data-lazy-detail': '1' }, detail?.heading ?? 'none'),
                },
            })
            await vi.dynamicImportSettled()
            await flushPromises()

            // Expand dept_1 -> renders lazy children
            await wrapper.find('[data-tabula-tree-toggle="dept_1"]').trigger('click')
            await flushPromises()

            // Lock badge renders on lazy child team_locked via findExternalRow in useRowLocking
            expect(capturedTable.getRowLock('team_locked')).toEqual({
                user_id: 'user_2',
                name: 'Bob',
                expires_at: '2099-01-01T00:00:00Z',
            })
            expect(wrapper.find('[data-tabula-row-lock="team_locked"]').text()).toContain('Bob')
            expect(
                wrapper.find('tr[data-tabula-tree-row="team_locked"]').attributes('data-tabula-row-locked'),
            ).toBe('true')

            // stageCellChange without explicit version resolves _version & originalValue via findExternalRow
            capturedTable.stageCellChange('team_edit', 'name', 'Direct Edit')
            expect(capturedTable.dirtyCells.value.get('team_edit:name')).toMatchObject({
                originalValue: 'Mobile Team',
                version: 'v9',
            })
            capturedTable.stageCellChange('team_edit', 'name', 'Mobile Team')
            expect(capturedTable.hasUnsavedChanges.value).toBe(false)

            // Batch edit UI on lazy child team_edit -> stage change then revert back to 'Mobile Team' clears dirty state
            await wrapper.find('[data-tabula-batch-toggle]').trigger('click')
            await vi.dynamicImportSettled()
            await flushPromises()

            const teamEditCell = wrapper.find('tr[data-tabula-tree-row="team_edit"] [data-tabula-cell="name"]')
            await teamEditCell.find('[data-tabula-editable-trigger]').trigger('click')
            const input = teamEditCell.find('input[type="text"]')
            await input.setValue('Mobile Team Renamed')
            await input.trigger('keydown', { key: 'Enter' })
            await flushPromises()
            expect(wrapper.find('[data-tabula-batch-save]').exists()).toBe(true)

            // Revert back to original value 'Mobile Team' -> dirty change clears completely
            await teamEditCell.find('[data-tabula-editable-trigger]').trigger('click')
            const revertInput = teamEditCell.find('input[type="text"]')
            await revertInput.setValue('Mobile Team')
            await revertInput.trigger('keydown', { key: 'Enter' })
            await flushPromises()
            expect(wrapper.find('[data-tabula-batch-save]').exists()).toBe(false)

            // Lazy child row detail staleness check detects cached 'v1' !== 'v9' and force-refetches fresh detail
            await wrapper.find('tr[data-tabula-tree-row="team_edit"] [data-tabula-expand-btn="team_edit"]').trigger('click')
            await vi.dynamicImportSettled()
            await flushPromises()
            expect(transport.rowDetailsCalls).toHaveLength(2)
            expect(wrapper.find('[data-lazy-detail="1"]').text()).toBe('Fresh Detail')

            wrapper.unmount()
        })
    })

    describe('FEAT-05 Review Blockers 3-6 Regressions', () => {
        it('Blocker 3: synchronizes descendant _tree.depth, _tree.depth_capped, and _tree.ancestor_keys after reparenting in eager and lazy modes', async () => {
            // 1. Eager mode: moving r1 -> inside r2_child (depth 2) updates c1/gc1 depth, depth_capped, and ancestor_keys,
            //    and moving r1 back to root restores c1/gc1 depth, clears depth_capped, and clears stale ancestor_keys for DnD.
            const eagerTransport = createMockTransport()
            const eagerPayload = createTablePayload({
                schema: {
                    name: 'blocker3_eager',
                    view_modes: [
                        {
                            key: 'tree',
                            label: 'Tree',
                            icon: 'listTree',
                            component: 'tabula:view-tree',
                            default: true,
                            props: makeTreeViewProps({
                                strategy: 'eager',
                                max_depth: 4,
                                can_reparent: true,
                                allow_root_drop: true,
                            }),
                        },
                    ],
                },
                columns: [createColumnSchema({ key: 'name', label: 'Name' })],
                rows: [
                    createTableRow({
                        _key: 'r1',
                        _version: 'v1',
                        _tree: makeTreeMeta({
                            depth: 0,
                            has_children: true,
                            children_count: 1,
                            is_leaf: false,
                            expanded: true,
                            ancestor_keys: [],
                        }),
                        cells: { name: 'Root 1' },
                    }),
                    createTableRow({
                        _key: 'c1',
                        _tree: makeTreeMeta({
                            parent_key: 'r1',
                            depth: 1,
                            has_children: true,
                            children_count: 1,
                            is_leaf: false,
                            expanded: true,
                            ancestor_keys: ['r1'],
                        }),
                        cells: { name: 'Child 1' },
                    }),
                    createTableRow({
                        _key: 'gc1',
                        _tree: makeTreeMeta({
                            parent_key: 'c1',
                            depth: 2,
                            has_children: true,
                            children_count: 1,
                            is_leaf: false,
                            depth_capped: false,
                            ancestor_keys: ['r1', 'c1'],
                        }),
                        cells: { name: 'Grandchild 1' },
                    }),
                    createTableRow({
                        _key: 'r2',
                        _tree: makeTreeMeta({
                            depth: 0,
                            has_children: true,
                            children_count: 1,
                            is_leaf: false,
                            expanded: true,
                            ancestor_keys: [],
                        }),
                        cells: { name: 'Root 2' },
                    }),
                    createTableRow({
                        _key: 'r2_child',
                        _tree: makeTreeMeta({
                            parent_key: 'r2',
                            depth: 1,
                            has_children: false,
                            is_leaf: true,
                            ancestor_keys: ['r2'],
                        }),
                        cells: { name: 'Root 2 Child' },
                    }),
                ],
                state: { mode: 'tree' },
            })

            const eagerWrapper = mount(DataTable, {
                props: { initial: eagerPayload, transport: eagerTransport, options: { syncUrl: false } },
            })
            await vi.dynamicImportSettled()
            await flushPromises()

            expect(eagerWrapper.find('tr[data-tabula-tree-row="c1"]').attributes('aria-level')).toBe('2')
            expect(eagerWrapper.find('tr[data-tabula-tree-row="gc1"]').attributes('aria-level')).toBe('3')
            expect(eagerWrapper.find('[data-tabula-tree-toggle="gc1"]').exists()).toBe(true)

            // Move r1 inside r2_child (so r1=depth 2, c1=depth 3, gc1=depth 4 === max_depth -> depth_capped: true)
            // Note: server returns ONLY r1 in response (no affected_rows for c1/gc1).
            const dtMoveDeep = makeDataTransferStub()
            await eagerWrapper.find('[data-tabula-tree-drag-handle="r1"]').trigger('dragstart', {
                dataTransfer: dtMoveDeep.dataTransfer,
            })
            const r2ChildTr = eagerWrapper.find('tr[data-tabula-tree-row="r2_child"]')
            ;(r2ChildTr.element as HTMLElement).getBoundingClientRect = () =>
                ({ top: 0, height: 100 }) as DOMRect
            eagerTransport.enqueueSetResponse({
                ok: true,
                status: 'success',
                refresh: 'none',
                row: createTableRow({
                    _key: 'r1',
                    _version: 'v2',
                    _tree: makeTreeMeta({
                        parent_key: 'r2_child',
                        depth: 2,
                        has_children: true,
                        children_count: 1,
                        is_leaf: false,
                        expanded: true,
                        ancestor_keys: ['r2', 'r2_child'],
                    }),
                    cells: { name: 'Root 1' },
                }),
                affected_rows: [],
                meta: {},
            })
            await r2ChildTr.trigger('drop', { dataTransfer: dtMoveDeep.dataTransfer, clientY: 50 })
            await flushPromises()

            const c1AfterDeep = eagerWrapper.find('tr[data-tabula-tree-row="c1"]')
            const gc1AfterDeep = eagerWrapper.find('tr[data-tabula-tree-row="gc1"]')
            expect(c1AfterDeep.attributes('aria-level')).toBe('4')
            expect(c1AfterDeep.attributes('data-tabula-tree-depth')).toBe('3')
            expect(c1AfterDeep.find('[data-tabula-cell="name"] > div').attributes('style')).toContain(
                '--tabula-tree-depth: 3',
            )
            expect(gc1AfterDeep.attributes('aria-level')).toBe('5')
            expect(gc1AfterDeep.attributes('data-tabula-tree-depth')).toBe('4')
            expect(gc1AfterDeep.find('[data-tabula-cell="name"] > div').attributes('style')).toContain(
                '--tabula-tree-depth: 4',
            )
            // gc1 is now depth_capped (depth 4 >= max_depth 4), so its expand toggle is hidden
            expect(eagerWrapper.find('[data-tabula-tree-toggle="gc1"]').exists()).toBe(false)

            // Dragging r2 onto gc1 must now be flagged invalid ('cycle') via updated gc1._tree.ancestor_keys
            const dtCycleCheck = makeDataTransferStub()
            await eagerWrapper.find('[data-tabula-tree-drag-handle="r2"]').trigger('dragstart', {
                dataTransfer: dtCycleCheck.dataTransfer,
            })
            ;(gc1AfterDeep.element as HTMLElement).getBoundingClientRect = () =>
                ({ top: 0, height: 100 }) as DOMRect
            await gc1AfterDeep.trigger('dragover', { dataTransfer: dtCycleCheck.dataTransfer, clientY: 50 })
            expect(gc1AfterDeep.attributes('data-tabula-tree-drop-invalid')).toBe('true')
            await eagerWrapper.find('[data-tabula-tree-drag-handle="r2"]').trigger('dragend')

            // Move r1 back to root -> c1 depth returns to 1, gc1 returns to depth 2 (uncapped!),
            // and c1/gc1 ancestor_keys no longer contain r2.
            const dtMoveRoot = makeDataTransferStub()
            await eagerWrapper.find('[data-tabula-tree-drag-handle="r1"]').trigger('dragstart', {
                dataTransfer: dtMoveRoot.dataTransfer,
            })
            eagerTransport.enqueueSetResponse({
                ok: true,
                status: 'success',
                refresh: 'none',
                row: createTableRow({
                    _key: 'r1',
                    _version: 'v3',
                    _tree: makeTreeMeta({
                        parent_key: null,
                        depth: 0,
                        has_children: true,
                        children_count: 1,
                        is_leaf: false,
                        expanded: true,
                        ancestor_keys: [],
                    }),
                    cells: { name: 'Root 1' },
                }),
                affected_rows: [],
                meta: {},
            })
            await eagerWrapper.find('[data-tabula-tree-root-dropzone]').trigger('drop', {
                dataTransfer: dtMoveRoot.dataTransfer,
            })
            await flushPromises()

            const c1AfterRoot = eagerWrapper.find('tr[data-tabula-tree-row="c1"]')
            const gc1AfterRoot = eagerWrapper.find('tr[data-tabula-tree-row="gc1"]')
            expect(c1AfterRoot.attributes('aria-level')).toBe('2')
            expect(c1AfterRoot.find('[data-tabula-cell="name"] > div').attributes('style')).toContain(
                '--tabula-tree-depth: 1',
            )
            expect(gc1AfterRoot.attributes('aria-level')).toBe('3')
            expect(gc1AfterRoot.find('[data-tabula-cell="name"] > div').attributes('style')).toContain(
                '--tabula-tree-depth: 2',
            )
            expect(eagerWrapper.find('[data-tabula-tree-toggle="gc1"]').exists()).toBe(true)

            // Dragging r2 onto gc1 is now valid (stale 'r2' ancestor_key was cleared)
            const dtValidCheck = makeDataTransferStub()
            await eagerWrapper.find('[data-tabula-tree-drag-handle="r2"]').trigger('dragstart', {
                dataTransfer: dtValidCheck.dataTransfer,
            })
            ;(gc1AfterRoot.element as HTMLElement).getBoundingClientRect = () =>
                ({ top: 0, height: 100 }) as DOMRect
            await gc1AfterRoot.trigger('dragover', { dataTransfer: dtValidCheck.dataTransfer, clientY: 50 })
            expect(gc1AfterRoot.attributes('data-tabula-tree-drop-invalid')).toBeUndefined()
            eagerWrapper.unmount()

            // 2. Lazy mode: loaded descendants inside childBuckets update depth & ancestor_keys too
            const lazyTransport = createMockTransport()
            const lazyHttp = createScriptedHttpClient()
            lazyHttp.enqueue(() =>
                httpOk({
                    parent_key: 'p1',
                    depth: 1,
                    data: [
                        createTableRow({
                            _key: 'lc1',
                            _tree: makeTreeMeta({
                                parent_key: 'p1',
                                depth: 1,
                                has_children: true,
                                children_count: 1,
                                is_leaf: false,
                                ancestor_keys: ['p1'],
                            }),
                            cells: { name: 'Lazy Child' },
                        }),
                    ],
                    meta: { current_page: 1, per_page: 50, total: 1, has_more: false },
                }),
            )
            lazyHttp.enqueue(() =>
                httpOk({
                    parent_key: 'lc1',
                    depth: 2,
                    data: [
                        createTableRow({
                            _key: 'lgc1',
                            _tree: makeTreeMeta({
                                parent_key: 'lc1',
                                depth: 2,
                                ancestor_keys: ['p1', 'lc1'],
                            }),
                            cells: { name: 'Lazy Grandchild' },
                        }),
                    ],
                    meta: { current_page: 1, per_page: 50, total: 1, has_more: false },
                }),
            )
            lazyHttp.enqueue(() =>
                httpOk({
                    parent_key: 'p2',
                    depth: 1,
                    data: [],
                    meta: { current_page: 1, per_page: 50, total: 0, has_more: false },
                }),
            )

            const lazyPayload = createTablePayload({
                schema: {
                    name: 'blocker3_lazy',
                    view_modes: [
                        {
                            key: 'tree',
                            label: 'Tree',
                            icon: 'listTree',
                            component: 'tabula:view-tree',
                            default: true,
                            props: makeTreeViewProps({
                                strategy: 'lazy',
                                max_depth: 5,
                                can_reparent: true,
                                allow_root_drop: true,
                            }),
                        },
                    ],
                },
                columns: [createColumnSchema({ key: 'name', label: 'Name' })],
                rows: [
                    createTableRow({
                        _key: 'p1',
                        _version: 'lp1',
                        _tree: makeTreeMeta({
                            depth: 0,
                            has_children: true,
                            children_count: 1,
                            is_leaf: false,
                            ancestor_keys: [],
                        }),
                        cells: { name: 'Parent 1' },
                    }),
                    createTableRow({
                        _key: 'p2',
                        _tree: makeTreeMeta({
                            depth: 0,
                            has_children: true,
                            children_count: 0,
                            is_leaf: false,
                            ancestor_keys: [],
                        }),
                        cells: { name: 'Parent 2' },
                    }),
                ],
                endpoints: { tree_children: '/lazy/tree/{rowKey}/children' },
                state: { mode: 'tree' },
            })

            const lazyWrapper = mount(DataTable, {
                props: {
                    initial: lazyPayload,
                    transport: lazyTransport,
                    options: { syncUrl: false, httpClient: lazyHttp.client },
                },
            })
            await vi.dynamicImportSettled()
            await flushPromises()

            await lazyWrapper.find('[data-tabula-tree-toggle="p1"]').trigger('click')
            await flushPromises()
            await lazyWrapper.find('[data-tabula-tree-toggle="lc1"]').trigger('click')
            await flushPromises()
            await lazyWrapper.find('[data-tabula-tree-toggle="p2"]').trigger('click')
            await flushPromises()

            const dtLazy = makeDataTransferStub()
            await lazyWrapper.find('[data-tabula-tree-drag-handle="p1"]').trigger('dragstart', {
                dataTransfer: dtLazy.dataTransfer,
            })
            const p2Tr = lazyWrapper.find('tr[data-tabula-tree-row="p2"]')
            ;(p2Tr.element as HTMLElement).getBoundingClientRect = () =>
                ({ top: 0, height: 100 }) as DOMRect
            lazyTransport.enqueueSetResponse({
                ok: true,
                status: 'success',
                refresh: 'none',
                row: createTableRow({
                    _key: 'p1',
                    _version: 'lp1_2',
                    _tree: makeTreeMeta({
                        parent_key: 'p2',
                        depth: 1,
                        has_children: true,
                        children_count: 1,
                        is_leaf: false,
                        expanded: true,
                        ancestor_keys: ['p2'],
                    }),
                    cells: { name: 'Parent 1' },
                }),
                affected_rows: [],
                meta: {},
            })
            await p2Tr.trigger('drop', { dataTransfer: dtLazy.dataTransfer, clientY: 50 })
            await flushPromises()

            expect(lazyWrapper.find('tr[data-tabula-tree-row="lc1"]').attributes('aria-level')).toBe('3')
            expect(
                lazyWrapper.find('tr[data-tabula-tree-row="lc1"] [data-tabula-cell="name"] > div').attributes('style'),
            ).toContain('--tabula-tree-depth: 2')
            const lgc1Tr = lazyWrapper.find('tr[data-tabula-tree-row="lgc1"]')
            expect(lgc1Tr.attributes('aria-level')).toBe('4')
            expect(lgc1Tr.find('[data-tabula-cell="name"] > div').attributes('style')).toContain(
                '--tabula-tree-depth: 3',
            )

            // Dragging p2 onto lazy grandchild lgc1 is detected as a cycle via updated ancestor_keys
            const dtLazyCycle = makeDataTransferStub()
            await lazyWrapper.find('[data-tabula-tree-drag-handle="p2"]').trigger('dragstart', {
                dataTransfer: dtLazyCycle.dataTransfer,
            })
            ;(lgc1Tr.element as HTMLElement).getBoundingClientRect = () =>
                ({ top: 0, height: 100 }) as DOMRect
            await lgc1Tr.trigger('dragover', { dataTransfer: dtLazyCycle.dataTransfer, clientY: 50 })
            expect(lgc1Tr.attributes('data-tabula-tree-drop-invalid')).toBe('true')
            lazyWrapper.unmount()
        })

        it('Blocker 4: cascades lazy bucket re-fetches for depth >= 1 branches on table refresh and refresh:table reparenting', async () => {
            const transport = createMockTransport()
            const http = createScriptedHttpClient()

            const makeRootR1 = (label = 'Root 1') =>
                createTableRow({
                    _key: 'r1',
                    _tree: makeTreeMeta({
                        depth: 0,
                        has_children: true,
                        children_count: 1,
                        is_leaf: false,
                    }),
                    cells: { name: label },
                })
            const makeRootR2 = (hasChildren = false) =>
                createTableRow({
                    _key: 'r2',
                    _version: 'r2_v1',
                    _tree: makeTreeMeta({
                        depth: 0,
                        has_children: hasChildren,
                        children_count: hasChildren ? 1 : 0,
                        is_leaf: !hasChildren,
                    }),
                    cells: { name: 'Root 2' },
                })
            const makeChildC1 = (label = 'Child 1', hasChildren = true) =>
                createTableRow({
                    _key: 'c1',
                    _tree: makeTreeMeta({
                        parent_key: 'r1',
                        depth: 1,
                        has_children: hasChildren,
                        children_count: hasChildren ? 1 : 0,
                        is_leaf: !hasChildren,
                        ancestor_keys: ['r1'],
                    }),
                    cells: { name: label },
                })
            const makeGrandchildGc1 = (label = 'Grandchild 1') =>
                createTableRow({
                    _key: 'gc1',
                    _tree: makeTreeMeta({
                        parent_key: 'c1',
                        depth: 2,
                        ancestor_keys: ['r1', 'c1'],
                    }),
                    cells: { name: label },
                })

            // Initial expand r1 -> c1, then expand c1 -> gc1
            http.enqueue(() =>
                httpOk({
                    parent_key: 'r1',
                    depth: 1,
                    data: [makeChildC1('Child 1')],
                    meta: { current_page: 1, per_page: 50, total: 1, has_more: false },
                }),
            )
            http.enqueue(() =>
                httpOk({
                    parent_key: 'c1',
                    depth: 2,
                    data: [makeGrandchildGc1('Grandchild 1')],
                    meta: { current_page: 1, per_page: 50, total: 1, has_more: false },
                }),
            )

            const payload = createTablePayload({
                schema: {
                    name: 'blocker4_lazy_refresh',
                    view_modes: [
                        {
                            key: 'tree',
                            label: 'Tree',
                            icon: 'listTree',
                            component: 'tabula:view-tree',
                            default: true,
                            props: makeTreeViewProps({
                                strategy: 'lazy',
                                can_reparent: true,
                                allow_root_drop: true,
                            }),
                        },
                    ],
                },
                columns: [createColumnSchema({ key: 'name', label: 'Name' })],
                rows: [makeRootR1(), makeRootR2(false)],
                endpoints: { tree_children: '/tree/{rowKey}/children' },
                state: { mode: 'tree' },
            })

            const wrapper = mount(DataTable, {
                props: {
                    initial: payload,
                    transport,
                    options: { syncUrl: false, httpClient: http.client },
                },
            })
            await vi.dynamicImportSettled()
            await flushPromises()

            await wrapper.find('[data-tabula-tree-toggle="r1"]').trigger('click')
            await flushPromises()
            await wrapper.find('[data-tabula-tree-toggle="c1"]').trigger('click')
            await flushPromises()
            expect(wrapper.find('tr[data-tabula-tree-row="gc1"]').text()).toContain('Grandchild 1')

            // (a) Table refresh preserves depth >= 1 open branches via snapshot + cascade
            transport.enqueueGetResponse({
                ...payload,
                schema: null,
                data: [makeRootR1('Root 1 Refreshed'), makeRootR2(false)],
            })
            http.enqueue(() =>
                httpOk({
                    parent_key: 'r1',
                    depth: 1,
                    data: [makeChildC1('Child 1 Refreshed')],
                    meta: { current_page: 1, per_page: 50, total: 1, has_more: false },
                }),
            )
            http.enqueue(() =>
                httpOk({
                    parent_key: 'c1',
                    depth: 2,
                    data: [makeGrandchildGc1('Grandchild 1 Refreshed')],
                    meta: { current_page: 1, per_page: 50, total: 1, has_more: false },
                }),
            )

            await transport.refresh()
            await flushPromises()

            expect(wrapper.find('tr[data-tabula-tree-row="r1"]').text()).toContain('Root 1 Refreshed')
            expect(wrapper.find('tr[data-tabula-tree-row="c1"]').text()).toContain('Child 1 Refreshed')
            expect(wrapper.find('tr[data-tabula-tree-row="gc1"]').text()).toContain(
                'Grandchild 1 Refreshed',
            )

            // (b) reparentRow returning refresh: 'table' in lazy mode keeps existing open branches
            //     AND loads the newly expanded targetParentKey (even when targetParentKey is at depth >= 1)
            const r3Row = createTableRow({
                _key: 'r3',
                _version: 'r3_v1',
                _tree: makeTreeMeta({ depth: 0, ancestor_keys: [] }),
                cells: { name: 'Moved Root 3' },
            })
            const gc1Target = wrapper.find('tr[data-tabula-tree-row="gc1"]')
            ;(gc1Target.element as HTMLElement).getBoundingClientRect = () =>
                ({ top: 0, height: 100 }) as DOMRect

            // Reparent r2 inside gc1 (depth 2) via refresh: 'table'
            const dtReparent = makeDataTransferStub()
            await wrapper.find('[data-tabula-tree-drag-handle="r2"]').trigger('dragstart', {
                dataTransfer: dtReparent.dataTransfer,
            })
            transport.enqueueSetResponse({
                ok: true,
                status: 'success',
                refresh: 'table',
                meta: {},
            })
            transport.enqueueGetResponse({
                ...payload,
                schema: null,
                data: [makeRootR1('Root 1 After Reparent'), r3Row],
            })
            http.enqueue(() =>
                httpOk({
                    parent_key: 'r1',
                    depth: 1,
                    data: [makeChildC1('Child 1 After Reparent')],
                    meta: { current_page: 1, per_page: 50, total: 1, has_more: false },
                }),
            )
            http.enqueue(() =>
                httpOk({
                    parent_key: 'c1',
                    depth: 2,
                    data: [
                        createTableRow({
                            _key: 'gc1',
                            _tree: makeTreeMeta({
                                parent_key: 'c1',
                                depth: 2,
                                has_children: true,
                                children_count: 1,
                                is_leaf: false,
                                ancestor_keys: ['r1', 'c1'],
                            }),
                            cells: { name: 'Grandchild 1 After Reparent' },
                        }),
                    ],
                    meta: { current_page: 1, per_page: 50, total: 1, has_more: false },
                }),
            )
            http.enqueue(() =>
                httpOk({
                    parent_key: 'gc1',
                    depth: 3,
                    data: [
                        createTableRow({
                            _key: 'r2',
                            _tree: makeTreeMeta({
                                parent_key: 'gc1',
                                depth: 3,
                                ancestor_keys: ['r1', 'c1', 'gc1'],
                            }),
                            cells: { name: 'Root 2 Moved Under GC1' },
                        }),
                    ],
                    meta: { current_page: 1, per_page: 50, total: 1, has_more: false },
                }),
            )

            await gc1Target.trigger('drop', { dataTransfer: dtReparent.dataTransfer, clientY: 50 })
            await flushPromises()

            const r2MovedTr = wrapper.find('tr[data-tabula-tree-row="r2"]')
            expect(r2MovedTr.exists()).toBe(true)
            expect(r2MovedTr.attributes('aria-level')).toBe('4')
            expect(r2MovedTr.text()).toContain('Root 2 Moved Under GC1')
            wrapper.unmount()
        })

        it('Blocker 5: selects and deselects both root and lazy-loaded child rows via header Select All in independent mode', async () => {
            const transport = createMockTransport()
            const http = createScriptedHttpClient()

            http.enqueue(() =>
                httpOk({
                    parent_key: 'p1',
                    depth: 1,
                    data: [
                        createTableRow({
                            _key: 'c1',
                            _tree: makeTreeMeta({ parent_key: 'p1', depth: 1, ancestor_keys: ['p1'] }),
                            cells: { name: 'Lazy Child 1' },
                        }),
                        createTableRow({
                            _key: 'c2',
                            _tree: makeTreeMeta({ parent_key: 'p1', depth: 1, ancestor_keys: ['p1'] }),
                            cells: { name: 'Lazy Child 2' },
                        }),
                    ],
                    meta: { current_page: 1, per_page: 50, total: 2, has_more: false },
                }),
            )

            const payload = createTablePayload({
                schema: {
                    name: 'blocker5_independent_select_all',
                    capabilities: { row_selection: true },
                    selection: { enabled: true },
                    view_modes: [
                        {
                            key: 'tree',
                            label: 'Tree',
                            icon: 'listTree',
                            component: 'tabula:view-tree',
                            default: true,
                            props: makeTreeViewProps({
                                strategy: 'lazy',
                                selection_mode: 'independent',
                            }),
                        },
                    ],
                },
                columns: [createColumnSchema({ key: 'name', label: 'Name' })],
                rows: [
                    createTableRow({
                        _key: 'p1',
                        _tree: makeTreeMeta({
                            has_children: true,
                            children_count: 2,
                            is_leaf: false,
                        }),
                        cells: { name: 'Parent 1' },
                    }),
                    createTableRow({
                        _key: 'p2',
                        _tree: makeTreeMeta({ is_leaf: true, has_children: false }),
                        cells: { name: 'Parent 2' },
                    }),
                ],
                endpoints: { tree_children: '/tree/{rowKey}/children' },
                state: { mode: 'tree' },
            })

            const wrapper = mount(DataTable, {
                props: {
                    initial: payload,
                    transport,
                    options: { syncUrl: false, httpClient: http.client },
                },
            })
            await vi.dynamicImportSettled()
            await flushPromises()

            await wrapper.find('[data-tabula-tree-toggle="p1"]').trigger('click')
            await flushPromises()

            const selectAllInput = wrapper.find('[data-tabula-select-all-page]')
            await selectAllInput.setValue(true)
            await flushPromises()

            expect(wrapper.find('tr[data-tabula-tree-row="p1"]').attributes('aria-selected')).toBe('true')
            expect(wrapper.find('tr[data-tabula-tree-row="p2"]').attributes('aria-selected')).toBe('true')
            expect(wrapper.find('tr[data-tabula-tree-row="c1"]').attributes('aria-selected')).toBe('true')
            expect(wrapper.find('tr[data-tabula-tree-row="c2"]').attributes('aria-selected')).toBe('true')
            expect((selectAllInput.element as HTMLInputElement).checked).toBe(true)
            expect((selectAllInput.element as HTMLInputElement).indeterminate).toBe(false)

            // Deselect one lazy child -> header checkbox becomes indeterminate (checked=false, indeterminate=true)
            const c1Checkbox = wrapper.find(
                'tr[data-tabula-tree-row="c1"] [data-tabula-select-cell] input[type="checkbox"]',
            )
            await c1Checkbox.setValue(false)
            await flushPromises()
            expect((selectAllInput.element as HTMLInputElement).checked).toBe(false)
            expect((selectAllInput.element as HTMLInputElement).indeterminate).toBe(true)

            // Clicking indeterminate Select All checks all remaining loaded rows -> then unchecking clears all
            await selectAllInput.setValue(true)
            await flushPromises()
            expect(wrapper.find('tr[data-tabula-tree-row="c1"]').attributes('aria-selected')).toBe('true')
            expect((selectAllInput.element as HTMLInputElement).checked).toBe(true)
            expect((selectAllInput.element as HTMLInputElement).indeterminate).toBe(false)

            await selectAllInput.setValue(false)
            await flushPromises()
            expect(wrapper.find('tr[data-tabula-tree-row="p1"]').attributes('aria-selected')).toBe('false')
            expect(wrapper.find('tr[data-tabula-tree-row="p2"]').attributes('aria-selected')).toBe('false')
            expect(wrapper.find('tr[data-tabula-tree-row="c1"]').attributes('aria-selected')).toBe('false')
            expect(wrapper.find('tr[data-tabula-tree-row="c2"]').attributes('aria-selected')).toBe('false')
            expect((selectAllInput.element as HTMLInputElement).checked).toBe(false)
            expect((selectAllInput.element as HTMLInputElement).indeterminate).toBe(false)
            wrapper.unmount()
        })

        it('Blocker 6: enforces WCAG 2.5.7 / 2.5.8 / 2.1.1 and WAI-ARIA treegrid semantics across scroll container, move buttons, drag handle, headers, details, summaries, and empty state', async () => {
            const transport = createMockTransport()
            const scrollablePayload = createTablePayload({
                schema: {
                    name: 'blocker6_a11y_full',
                    max_height: '320px',
                    filter_layout: 'header_row',
                    filters: [
                        createFilterSchema({ key: 'name', label: 'Name Filter', type: 'text' }),
                        createFilterSchema({ key: 'status', label: 'Status Filter', type: 'text' }),
                    ],
                    capabilities: {
                        row_selection: true,
                        row_expanding: true,
                    },
                    selection: { enabled: true },
                    row_component: {
                        name: 'tabula:row-detail',
                        props: {},
                        interactions: [],
                        presentation: 'inline',
                        mode: 'eager',
                    },
                    row_actions: [
                        {
                            type: 'function',
                            key: 'inspect',
                            label: 'Inspect',
                            icon: null,
                            variant: 'secondary',
                            confirm: null,
                            fields: [],
                            route: null,
                            frontend: null,
                            modal: null,
                        } as ActionSchema,
                    ],
                    view_modes: [
                        {
                            key: 'tree',
                            label: 'Tree',
                            icon: 'listTree',
                            component: 'tabula:view-tree',
                            default: true,
                            props: makeTreeViewProps({
                                strategy: 'eager',
                                can_reparent: true,
                                has_order_column: true,
                            }),
                        },
                    ],
                },
                columns: [createColumnSchema({ key: 'name', label: 'Name' })],
                rows: [
                    createTableRow({
                        _key: 'n1',
                        _tree: makeTreeMeta({ depth: 0 }),
                        cells: { name: 'Node 1' },
                    }),
                ],
                summaries: {
                    name: [{ key: 'count', label: 'Total', value: 1, scope: 'filtered' }],
                },
                state: { mode: 'tree' },
            })

            const wrapper = mount(DataTable, {
                props: { initial: scrollablePayload, transport, options: { syncUrl: false } },
                slots: {
                    'row-detail': ({ row }) => h('div', { 'data-detail-body': row._key }, 'Details'),
                },
            })
            await vi.dynamicImportSettled()
            await flushPromises()

            // Scroll container region & keyboard focusability when max_height is set
            const scrollContainer = wrapper.find('[data-tabula-scroll-container]')
            expect(scrollContainer.attributes('tabindex')).toBe('0')
            expect(scrollContainer.attributes('role')).toBe('region')
            expect(scrollContainer.attributes('aria-label')).toBe('Data table')

            // Drag handle has aria-hidden="true", title, and no invalid aria-label
            const dragHandle = wrapper.find('[data-tabula-tree-drag-handle="n1"]')
            expect(dragHandle.attributes('aria-hidden')).toBe('true')
            expect(dragHandle.attributes('aria-label')).toBeUndefined()
            expect(dragHandle.attributes('title')).toBe('Drag to move row n1')

            // Move / reorder buttons are visible (no sr-only) with min-h-6 min-w-6 target sizing
            const moveBtn = wrapper.find('[data-tabula-tree-move-btn="n1"]')
            const moveUpBtn = wrapper.find('[data-tabula-tree-move-up="n1"]')
            const moveDownBtn = wrapper.find('[data-tabula-tree-move-down="n1"]')
            for (const btn of [moveBtn, moveUpBtn, moveDownBtn]) {
                expect(btn.classes()).not.toContain('sr-only')
                expect(btn.classes()).not.toContain('focus:not-sr-only')
                expect(btn.classes()).toContain('min-h-6')
                expect(btn.classes()).toContain('min-w-6')
            }
            expect(moveUpBtn.attributes('title')).toBe(moveUpBtn.attributes('aria-label'))
            expect(moveDownBtn.attributes('title')).toBe(moveDownBtn.attributes('aria-label'))
            expect(moveUpBtn.find('svg, [aria-hidden="true"]').attributes('aria-hidden')).toBe('true')
            expect(moveDownBtn.find('svg, [aria-hidden="true"]').attributes('aria-hidden')).toBe('true')

            // Filter header <th> cells all expose role="columnheader"
            const filterHeaderThs = wrapper.findAll('tr[data-tabula-filter-header-row] th')
            expect(filterHeaderThs).toHaveLength(4)
            for (const th of filterHeaderThs) {
                expect(th.attributes('role')).toBe('columnheader')
            }
            const unmappedTh = wrapper.find('tr[data-tabula-unmapped-header-filters] th')
            expect(unmappedTh.exists()).toBe(true)
            expect(unmappedTh.attributes('role')).toBe('columnheader')

            // Inline detail row & cell expose role="row" and role="gridcell"
            await wrapper.find('[data-tabula-expand-btn="n1"]').trigger('click')
            await vi.dynamicImportSettled()
            await flushPromises()
            const detailTr = wrapper.find('tr[data-tabula-detail-row="n1"]')
            expect(detailTr.attributes('role')).toBe('row')
            expect(detailTr.find('td').attributes('role')).toBe('gridcell')

            // Summary footer cells all expose role="gridcell"
            const summaryTds = wrapper.findAll('tfoot tr td')
            expect(summaryTds).toHaveLength(4)
            for (const td of summaryTds) {
                expect(td.attributes('role')).toBe('gridcell')
            }
            wrapper.unmount()

            // Non-scrollable empty state: scrollContainer omits tabindex/role/aria-label,
            // and empty state row/cell expose role="row" and role="gridcell".
            const emptyPayload = createTablePayload({
                schema: {
                    name: 'blocker6_empty',
                    max_height: null,
                    view_modes: [
                        {
                            key: 'tree',
                            label: 'Tree',
                            icon: 'listTree',
                            component: 'tabula:view-tree',
                            default: true,
                            props: makeTreeViewProps({ strategy: 'lazy' }),
                        },
                    ],
                },
                columns: [createColumnSchema({ key: 'name', label: 'Name' })],
                rows: [],
                state: { mode: 'tree' },
            })

            const emptyWrapper = mount(DataTable, {
                props: { initial: emptyPayload, transport, options: { syncUrl: false } },
            })
            await vi.dynamicImportSettled()
            await flushPromises()

            const emptyScroll = emptyWrapper.find('[data-tabula-scroll-container]')
            expect(emptyScroll.attributes('tabindex')).toBeUndefined()
            expect(emptyScroll.attributes('role')).toBeUndefined()
            expect(emptyScroll.attributes('aria-label')).toBeUndefined()

            const emptyTd = emptyWrapper.find('td[data-tabula-empty]')
            expect(emptyTd.attributes('role')).toBe('gridcell')
            expect(emptyTd.element.closest('tr')?.getAttribute('role')).toBe('row')
            emptyWrapper.unmount()
        })
    })
})

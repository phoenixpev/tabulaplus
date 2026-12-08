import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, nextTick, ref, type EffectScope } from 'vue'
import DataTable from '../../resources/js/components/DataTable.vue'
import TableGrid from '../../resources/js/components/TableGrid.vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import {
    createColumnSchema,
    createFilterSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import type { ActionSchema } from '../../resources/js/types/schema'
import type { TableRefreshPayload } from '../../resources/js/types/wire'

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

function makeLeafAction(key: string, label: string): Extract<ActionSchema, { type: 'function' }> {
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

function makeGroupAction(
    key: string,
    label: string,
    actions: ActionSchema[],
): Extract<ActionSchema, { type: 'group' }> {
    return {
        key,
        label,
        icon: null,
        type: 'group',
        variant: 'secondary',
        confirm: null,
        fields: [],
        actions,
    }
}

function createDeferred<T>() {
    let resolve!: (value: T | PromiseLike<T>) => void
    let reject!: (reason?: unknown) => void
    const promise = new Promise<T>((res, rej) => {
        resolve = res
        reject = rej
    })
    return { promise, resolve, reject }
}

interface MockIntersectionObserverRecord {
    callback: IntersectionObserverCallback
    options: IntersectionObserverInit | undefined
    observed: Element[]
    disconnected: boolean
    trigger: (isIntersecting: boolean) => void
}

function installMockIntersectionObserver() {
    const instances: MockIntersectionObserverRecord[] = []

    class MockIntersectionObserver implements IntersectionObserver {
        readonly root: Element | Document | null
        readonly rootMargin: string
        readonly scrollMargin: string = '0px'
        readonly thresholds: ReadonlyArray<number>
        private readonly record: MockIntersectionObserverRecord

        constructor(callback: IntersectionObserverCallback, options?: IntersectionObserverInit) {
            this.root = options?.root ?? null
            this.rootMargin = options?.rootMargin ?? '0px'
            const rawThreshold = options?.threshold ?? 0
            this.thresholds = Array.isArray(rawThreshold) ? rawThreshold : [rawThreshold]
            const record: MockIntersectionObserverRecord = {
                callback,
                options,
                observed: [],
                disconnected: false,
                trigger: (isIntersecting: boolean) => {
                    const target = record.observed[0]
                    if (!target || record.disconnected) {
                        return
                    }
                    const entry = {
                        isIntersecting,
                        target,
                        intersectionRatio: isIntersecting ? 1 : 0,
                        time: Date.now(),
                        boundingClientRect: target.getBoundingClientRect(),
                        intersectionRect: target.getBoundingClientRect(),
                        rootBounds: null,
                    } as IntersectionObserverEntry
                    callback([entry], this)
                },
            }
            this.record = record
            instances.push(record)
        }

        observe(target: Element): void {
            this.record.observed.push(target)
        }

        unobserve(target: Element): void {
            const idx = this.record.observed.indexOf(target)
            if (idx >= 0) {
                this.record.observed.splice(idx, 1)
            }
        }

        disconnect(): void {
            this.record.disconnected = true
        }

        takeRecords(): IntersectionObserverEntry[] {
            return []
        }
    }

    vi.stubGlobal('IntersectionObserver', MockIntersectionObserver)
    return instances
}

interface MockResizeObserverRecord {
    callback: ResizeObserverCallback
    observed: Element[]
    disconnected: boolean
    trigger: () => void
}

function installMockResizeObserver() {
    const instances: MockResizeObserverRecord[] = []

    class MockResizeObserver implements ResizeObserver {
        private readonly record: MockResizeObserverRecord

        constructor(callback: ResizeObserverCallback) {
            const record: MockResizeObserverRecord = {
                callback,
                observed: [],
                disconnected: false,
                trigger: () => {
                    if (record.disconnected) {
                        return
                    }
                    callback([], this)
                },
            }
            this.record = record
            instances.push(record)
        }

        observe(target: Element): void {
            this.record.observed.push(target)
        }

        unobserve(target: Element): void {
            const idx = this.record.observed.indexOf(target)
            if (idx >= 0) {
                this.record.observed.splice(idx, 1)
            }
        }

        disconnect(): void {
            this.record.disconnected = true
        }
    }

    vi.stubGlobal('ResizeObserver', MockResizeObserver)
    return instances
}

function getPxClasses(classes: readonly string[]): string[] {
    return classes.filter((cls) => /^px-/.test(cls))
}

describe('Table Layout, Zero-Jump Skeletons, Infinite Scroll, Multi-Pinning, Bounded Height & Top Scrollbar', () => {
    beforeEach(() => {
        window.history.replaceState(null, '', '/')
        localStorage.clear()
        sessionStorage.clear()
        document.body.innerHTML = ''
    })

    afterEach(() => {
        vi.restoreAllMocks()
        vi.unstubAllGlobals()
    })

    it('renders full-layout TableSkeleton with configurable rows/columns/maxHeight and zero-shift TableGrid inline skeletons during fetches and loadMore', async () => {
        const defaultSkeleton = mount(DataTable, {
            props: { initial: undefined },
        })
        expect(defaultSkeleton.find('[data-tabula-skeleton-toolbar]').exists()).toBe(true)
        expect(defaultSkeleton.find('[data-tabula-skeleton-header]').exists()).toBe(true)
        expect(defaultSkeleton.find('[data-tabula-skeleton-pagination]').exists()).toBe(true)
        expect(defaultSkeleton.findAll('[data-tabula-skeleton-row]')).toHaveLength(10)
        expect(defaultSkeleton.find('[data-tabula-skeleton-row]').findAll('td')).toHaveLength(5)
        defaultSkeleton.unmount()

        const customSkeleton = mount(DataTable, {
            props: {
                initial: undefined,
                skeletonRows: 6,
                skeletonColumns: 4,
                maxHeight: 360,
            },
        })
        expect(customSkeleton.findAll('[data-tabula-skeleton-row]')).toHaveLength(6)
        expect(customSkeleton.find('[data-tabula-skeleton-row]').findAll('td')).toHaveLength(4)
        const skMaxHeightEl = customSkeleton.find('[data-tabula-max-height="360px"]')
        expect(skMaxHeightEl.exists()).toBe(true)
        expect((skMaxHeightEl.element as HTMLElement).style.maxHeight).toBe('360px')
        expect((skMaxHeightEl.element as HTMLElement).style.overflowY).toBe('auto')
        const pulseBars = customSkeleton
            .findAll('[data-tabula-skeleton-row] td > div')
            .map((el) => el.classes().find((cls) => cls.startsWith('w-')))
        expect(pulseBars).toContain('w-3/4')
        expect(pulseBars).toContain('w-2/3')
        expect(pulseBars).toContain('w-1/2')
        const allSkeletonPulseEls = customSkeleton.findAll('.animate-pulse')
        expect(allSkeletonPulseEls.length).toBeGreaterThan(0)
        for (const el of allSkeletonPulseEls) {
            expect(el.classes()).toContain('motion-reduce:animate-none')
        }
        customSkeleton.unmount()

        // Unsafe maxHeight on skeleton is ignored cleanly
        const unsafeSkeleton = mount(DataTable, {
            props: {
                initial: undefined,
                maxHeight: '100px; background: url(bad)',
            },
        })
        expect(unsafeSkeleton.find('[data-tabula-max-height]').exists()).toBe(false)
        unsafeSkeleton.unmount()

        // 1) Empty fetch -> renders 5..15 full inline skeleton rows (never empty state)
        const emptyFetchTransport = createMockTransport()
        const emptyDeferred = createDeferred<TableRefreshPayload>()
        emptyFetchTransport.setGetHandler(() => emptyDeferred.promise)

        const emptyInitial = createTablePayload({
            schema: {
                name: 'empty_fetch_table',
                default_per_page: 25,
                per_page_options: [10, 25],
                capabilities: { row_selection: true, search: true },
                row_actions: [makeLeafAction('edit', 'Edit')],
            },
            columns: [
                createColumnSchema({ key: 'id', label: 'ID', default_pin: 'left' }),
                createColumnSchema({ key: 'name', label: 'Name' }),
            ],
            rows: [],
            meta: {
                mode: 'offset',
                current_page: 1,
                per_page: 25,
                total: 0,
                last_page: 1,
                from: null,
                to: null,
            },
        })

        const emptyWrapper = mount(DataTable, {
            props: { initial: emptyInitial, transport: emptyFetchTransport, options: { syncUrl: false } },
        })
        expect(emptyWrapper.findAll('[data-tabula-skeleton-row]')).toHaveLength(0)

        await emptyWrapper.find('[data-tabula-toolbar] input[type="search"]').setValue('alice')
        await new Promise((resolve) => setTimeout(resolve, 300))
        await nextTick()

        // 25 clamped to 15 inline skeleton rows
        const emptySkRows = emptyWrapper.findAll('[data-tabula-skeleton-row]')
        expect(emptySkRows).toHaveLength(15)
        expect(emptySkRows[0]!.attributes('aria-hidden')).toBe('true')
        for (const pulseEl of emptySkRows[0]!.findAll('.animate-pulse')) {
            expect(pulseEl.classes()).toContain('motion-reduce:animate-none')
        }
        expect(emptyWrapper.text()).not.toContain('No records found')
        // Each skeleton row mirrors selection + 2 data cols + row_actions = 4 cells with pinning offsets
        const firstSkTds = emptySkRows[0]!.findAll('td')
        expect(firstSkTds).toHaveLength(4)
        expect((firstSkTds[0]!.element as HTMLElement).style.insetInlineStart).toBe('0px')
        expect((firstSkTds[1]!.element as HTMLElement).style.insetInlineStart).toBe('40px')
        expect(firstSkTds[1]!.attributes('data-tabula-pin-edge')).toBe('start')

        emptyDeferred.resolve({
            ...emptyInitial,
            schema: null,
            data: [createTableRow({ _key: '1', cells: { id: 1, name: 'Alice' } })],
            meta: {
                mode: 'offset',
                current_page: 1,
                per_page: 25,
                total: 1,
                total_is_estimate: false,
                total_capped: false,
                last_page: 1,
                from: 1,
                to: 1,
                next_cursor: null,
                prev_cursor: null,
                has_more: false,
                has_previous: false,
            },
        })
        await flushPromises()
        expect(emptyWrapper.findAll('[data-tabula-skeleton-row]')).toHaveLength(0)
        expect(emptyWrapper.findAll('[data-tabula-row]')).toHaveLength(1)
        emptyWrapper.unmount()

        // 2) Refetch with existing rows -> preserves rows + density px-* + adds opacity-0 & [data-tabula-cell-skeleton]
        const refetchTransport = createMockTransport()
        const refetchDeferred = createDeferred<TableRefreshPayload>()
        refetchTransport.setGetHandler(() => refetchDeferred.promise)

        const nonEmptyInitial = createTablePayload({
            schema: { name: 'refetch_table', default_density: 'comfortable' },
            columns: [
                createColumnSchema({ key: 'id', label: 'ID', sortable: true }),
                createColumnSchema({ key: 'name', label: 'Name', sortable: true }),
            ],
            rows: [
                createTableRow({ _key: 'r1', cells: { id: 1, name: 'Alice' } }),
                createTableRow({ _key: 'r2', cells: { id: 2, name: 'Bob' } }),
            ],
            meta: {
                mode: 'offset',
                current_page: 1,
                per_page: 10,
                total: 20,
                last_page: 2,
                has_more: true,
            },
        })

        const refetchWrapper = mount(DataTable, {
            props: { initial: nonEmptyInitial, transport: refetchTransport, options: { syncUrl: false } },
        })
        await refetchWrapper.find('button[aria-label="Next"]').trigger('click')
        await nextTick()

        const tbody = refetchWrapper.find('tbody')
        expect(tbody.attributes('data-tabula-loading-rows')).toBe('true')
        expect(tbody.attributes('aria-busy')).toBe('true')

        const renderedRows = refetchWrapper.findAll('tr[data-tabula-row]')
        expect(renderedRows).toHaveLength(2)
        expect(renderedRows[0]!.attributes('data-tabula-loading-rows')).toBe('true')

        const firstDataTd = renderedRows[0]!.find('[data-tabula-cell="id"]')
        expect(getPxClasses(firstDataTd.classes())).toEqual(['px-4'])
        const cellSkeleton = firstDataTd.find('[data-tabula-cell-skeleton]')
        expect(cellSkeleton.exists()).toBe(true)
        expect(cellSkeleton.classes()).toContain('motion-reduce:animate-none')
        const hiddenContent = firstDataTd.find('.opacity-0')
        expect(hiddenContent.exists()).toBe(true)
        expect(hiddenContent.attributes('inert')).toBeDefined()
        expect(hiddenContent.attributes('aria-hidden')).toBe('true')

        refetchDeferred.resolve({
            ...nonEmptyInitial,
            schema: null,
            data: [createTableRow({ _key: 'r3', cells: { id: 3, name: 'Carol' } })],
            state: { ...nonEmptyInitial.state, page: 2 },
            meta: {
                mode: 'offset',
                current_page: 2,
                per_page: 10,
                total: 20,
                total_is_estimate: false,
                total_capped: false,
                last_page: 2,
                from: 11,
                to: 11,
                next_cursor: null,
                prev_cursor: null,
                has_more: false,
                has_previous: true,
            },
        })
        await flushPromises()
        expect(refetchWrapper.find('tbody').attributes('data-tabula-loading-rows')).toBeUndefined()
        expect(refetchWrapper.find('[data-tabula-cell-skeleton]').exists()).toBe(false)
        const restoredContent = refetchWrapper.find(
            'tr[data-tabula-row] [data-tabula-cell="id"] .flex.min-w-0.flex-1',
        )
        expect(restoredContent.attributes('inert')).toBeUndefined()
        expect(restoredContent.attributes('aria-hidden')).toBeUndefined()
        refetchWrapper.unmount()

        // 3) isLoadingMore -> appends 4 [data-tabula-load-more-skeleton] rows without obscuring existing rows
        const appendTransport = createMockTransport()
        const appendDeferred = createDeferred<TableRefreshPayload>()
        appendTransport.setGetHandler(() => appendDeferred.promise)

        const loadMoreInitial = createTablePayload({
            schema: { name: 'append_table', pagination_mode: 'load_more' },
            rows: [createTableRow({ _key: 'a1', cells: { id: 1, name: 'One' } })],
            meta: {
                mode: 'load_more',
                per_page: 10,
                total: null,
                next_cursor: 'cursor-2',
                prev_cursor: null,
                has_more: true,
                has_previous: false,
            },
        })

        const appendWrapper = mount(DataTable, {
            props: { initial: loadMoreInitial, transport: appendTransport, options: { syncUrl: false } },
        })
        await appendWrapper.find('[data-tabula-load-more="true"]').trigger('click')
        await nextTick()

        expect(appendWrapper.findAll('tr[data-tabula-row]')).toHaveLength(1)
        const appendSkRows = appendWrapper.findAll('tr[data-tabula-load-more-skeleton]')
        expect(appendSkRows).toHaveLength(4)
        expect(appendSkRows[0]!.attributes('aria-hidden')).toBe('true')
        for (const pulseEl of appendSkRows[0]!.findAll('.animate-pulse')) {
            expect(pulseEl.classes()).toContain('motion-reduce:animate-none')
        }
        expect(appendWrapper.find('tbody').attributes('data-tabula-loading-rows')).toBeUndefined()

        appendDeferred.resolve({
            ...loadMoreInitial,
            schema: null,
            data: [createTableRow({ _key: 'a2', cells: { id: 2, name: 'Two' } })],
            state: { ...loadMoreInitial.state, cursor: 'cursor-2' },
            meta: {
                mode: 'load_more',
                per_page: 10,
                total: null,
                next_cursor: null,
                prev_cursor: 'cursor-1',
                has_more: false,
                has_previous: true,
            },
        })
        await flushPromises()
        expect(appendWrapper.findAll('tr[data-tabula-load-more-skeleton]')).toHaveLength(0)
        expect(appendWrapper.findAll('tr[data-tabula-row]')).toHaveLength(2)
        appendWrapper.unmount()
    })

    it('triggers IntersectionObserver infinite scroll for load_more + auto_load_on_scroll with scrollContainer root when bounded, while preserving Load more button fallback', async () => {
        const observers = installMockIntersectionObserver()

        // Unbounded infinite scroll (root = null)
        const transport = createMockTransport()
        const initialUnbounded = createTablePayload({
            schema: {
                name: 'infinite_unbounded',
                pagination_mode: 'load_more',
                auto_load_on_scroll: true,
                max_height: null,
            },
            rows: [createTableRow({ _key: 'u1', cells: { id: 1, name: 'Row 1' } })],
            meta: {
                mode: 'load_more',
                per_page: 10,
                total: null,
                next_cursor: 'c2',
                prev_cursor: null,
                has_more: true,
                has_previous: false,
            },
        })

        transport.enqueueGetResponse({
            ...initialUnbounded,
            schema: null,
            data: [createTableRow({ _key: 'u2', cells: { id: 2, name: 'Row 2' } })],
            state: { ...initialUnbounded.state, cursor: 'c2' },
            meta: {
                mode: 'load_more',
                per_page: 10,
                total: null,
                next_cursor: null,
                prev_cursor: 'c1',
                has_more: false,
                has_previous: true,
            },
        })

        const unboundedWrapper = mount(DataTable, {
            props: { initial: initialUnbounded, transport, options: { syncUrl: false } },
        })
        await flushPromises()

        const sentinel = unboundedWrapper.find('[data-tabula-infinite-sentinel]')
        expect(sentinel.exists()).toBe(true)
        expect(
            unboundedWrapper.find('[data-tabula-scroll-container] [data-tabula-infinite-sentinel]').exists(),
        ).toBe(false)
        expect(unboundedWrapper.find('[data-tabula-load-more="true"]').exists()).toBe(true)

        expect(observers).toHaveLength(1)
        const unboundedObs = observers[0]!
        expect(unboundedObs.options?.root).toBeNull()
        expect(unboundedObs.options?.rootMargin).toBe('200px 0px')
        expect(unboundedObs.options?.threshold).toBe(0)
        expect(unboundedObs.observed).toEqual([sentinel.element])

        unboundedObs.trigger(false)
        await flushPromises()
        expect(transport.getCalls).toHaveLength(0)

        unboundedObs.trigger(true)
        await flushPromises()
        expect(transport.getCalls).toHaveLength(1)
        expect(transport.getCalls[0]!.state.cursor).toBe('c2')
        expect(unboundedWrapper.findAll('tr[data-tabula-row]')).toHaveLength(2)

        unboundedWrapper.unmount()
        expect(unboundedObs.disconnected).toBe(true)

        // Bounded infinite scroll (root = scrollContainerEl inside TableGrid)
        const boundedTransport = createMockTransport()
        const initialBounded = createTablePayload({
            schema: {
                name: 'infinite_bounded',
                pagination_mode: 'load_more',
                auto_load_on_scroll: true,
                max_height: '400px',
            },
            rows: [createTableRow({ _key: 'b1', cells: { id: 1, name: 'Bounded 1' } })],
            meta: {
                mode: 'load_more',
                per_page: 10,
                total: null,
                next_cursor: 'bc2',
                prev_cursor: null,
                has_more: true,
                has_previous: false,
            },
        })
        boundedTransport.enqueueGetResponse({
            ...initialBounded,
            schema: null,
            data: [createTableRow({ _key: 'b2', cells: { id: 2, name: 'Bounded 2' } })],
            state: { ...initialBounded.state, cursor: 'bc2' },
            meta: {
                mode: 'load_more',
                per_page: 10,
                total: null,
                next_cursor: null,
                prev_cursor: 'bc1',
                has_more: false,
                has_previous: true,
            },
        })

        const boundedWrapper = mount(DataTable, {
            props: { initial: initialBounded, transport: boundedTransport, options: { syncUrl: false } },
        })
        await flushPromises()

        const scrollContainer = boundedWrapper.find('[data-tabula-scroll-container]')
        const boundedSentinel = scrollContainer.find('[data-tabula-infinite-sentinel]')
        expect(boundedSentinel.exists()).toBe(true)
        expect(boundedSentinel.classes()).toContain('sticky')
        expect(boundedSentinel.classes()).toContain('start-0')

        expect(observers).toHaveLength(2)
        const boundedObs = observers[1]!
        expect(boundedObs.options?.root).toBe(scrollContainer.element)
        expect(boundedObs.options?.rootMargin).toBe('200px 0px')
        expect(boundedObs.observed).toEqual([boundedSentinel.element])

        boundedObs.trigger(true)
        await flushPromises()
        expect(boundedTransport.getCalls).toHaveLength(1)
        expect(boundedWrapper.findAll('tr[data-tabula-row]')).toHaveLength(2)
        boundedWrapper.unmount()

        // Disabled when auto_load_on_scroll is false
        const disabledWrapper = mount(DataTable, {
            props: {
                initial: createTablePayload({
                    schema: {
                        name: 'no_infinite',
                        pagination_mode: 'load_more',
                        auto_load_on_scroll: false,
                    },
                }),
                transport: createMockTransport(),
                options: { syncUrl: false },
            },
        })
        await flushPromises()
        expect(disabledWrapper.find('[data-tabula-infinite-sentinel]').exists()).toBe(false)
        expect(observers).toHaveLength(2)
        disabledWrapper.unmount()
    })

    it('computes cumulative non-overlapping insetInlineStart/insetInlineEnd offsets for multi-column pinning across header, filter row, body, and tfoot, and updates customizer L1/L2 & R1/R2 badges and order', async () => {
        const resizeObservers = installMockResizeObserver()
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                name: 'multi_pin_table',
                filter_layout: 'header_row',
                capabilities: {
                    row_selection: true,
                    row_expanding: true,
                    column_pinning: true,
                    column_ordering: true,
                },
                row_actions: [makeLeafAction('view', 'View')],
            },
            columns: [
                createColumnSchema({ key: 'id', label: 'ID', width: '80px', pinnable: true }),
                createColumnSchema({ key: 'code', label: 'Code', width: '120px', pinnable: true }),
                createColumnSchema({ key: 'name', label: 'Name', width: '200px', pinnable: true }),
                createColumnSchema({ key: 'status', label: 'Status', width: '110px', pinnable: true }),
                createColumnSchema({ key: 'total', label: 'Total', width: '140px', pinnable: true }),
            ],
            filters: [
                createFilterSchema({
                    key: 'id',
                    label: 'ID',
                    type: 'select',
                    options: [{ value: '1', label: '1' }],
                }),
                createFilterSchema({ key: 'status', label: 'Status', type: 'boolean' }),
            ],
            rows: [
                createTableRow({
                    _key: 'p1',
                    cells: { id: 1, code: 'ORD-1', name: 'Widget', status: 'open', total: 500 },
                }),
            ],
            summaries: {
                id: [{ key: 'count', label: 'Count', value: 1, scope: 'filtered' }],
                total: [{ key: 'sum', label: 'Sum', value: 500, scope: 'filtered' }],
            },
            dynamic: {
                preferences: {
                    columns: {
                        visible: ['id', 'code', 'name', 'status', 'total'],
                        order: ['id', 'code', 'name', 'status', 'total'],
                        pinned: {
                            left: ['id', 'code'],
                            right: ['status', 'total'],
                        },
                    },
                },
            },
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        // Main header <th> cells: [selection(40), expanding(40), id(80), code(120), name(200), status(110), total(140), rowActions(96)]
        const mainHeaderRow = wrapper.find('thead tr')
        const selTh = mainHeaderRow.find('th[data-tabula-pin-util="selection"]')
        const expTh = mainHeaderRow.find('th[data-tabula-pin-util="expanding"]')
        const idTh = mainHeaderRow.find('th[data-tabula-col-header="id"]')
        const codeTh = mainHeaderRow.find('th[data-tabula-col-header="code"]')
        const nameTh = mainHeaderRow.find('th[data-tabula-col-header="name"]')
        const statusTh = mainHeaderRow.find('th[data-tabula-col-header="status"]')
        const totalTh = mainHeaderRow.find('th[data-tabula-col-header="total"]')
        const actionsTh = mainHeaderRow.find('th[data-tabula-pin-util="rowActions"]')

        expect((selTh.element as HTMLElement).style.insetInlineStart).toBe('0px')
        expect((expTh.element as HTMLElement).style.insetInlineStart).toBe('40px')
        expect((idTh.element as HTMLElement).style.insetInlineStart).toBe('80px')
        expect(idTh.attributes('data-tabula-pin-edge')).toBeUndefined()
        expect((codeTh.element as HTMLElement).style.insetInlineStart).toBe('160px')
        expect(codeTh.attributes('data-tabula-pin-edge')).toBe('start')
        expect((nameTh.element as HTMLElement).style.insetInlineStart).toBe('')
        expect((nameTh.element as HTMLElement).style.insetInlineEnd).toBe('')

        expect((actionsTh.element as HTMLElement).style.insetInlineEnd).toBe('0px')
        expect((totalTh.element as HTMLElement).style.insetInlineEnd).toBe('96px')
        expect(totalTh.attributes('data-tabula-pin-edge')).toBeUndefined()
        expect((statusTh.element as HTMLElement).style.insetInlineEnd).toBe('236px')
        expect(statusTh.attributes('data-tabula-pin-edge')).toBe('end')

        // Header filter row matches exact offsets & visual pinned column order
        const filterThs = wrapper.find('[data-tabula-filter-header-row]').findAll('th')
        expect(filterThs).toHaveLength(8)
        expect((filterThs[0]!.element as HTMLElement).style.insetInlineStart).toBe('0px')
        expect((filterThs[1]!.element as HTMLElement).style.insetInlineStart).toBe('40px')
        expect((filterThs[2]!.element as HTMLElement).style.insetInlineStart).toBe('80px')
        expect((filterThs[3]!.element as HTMLElement).style.insetInlineStart).toBe('160px')
        expect(filterThs[3]!.attributes('data-tabula-pin-edge')).toBe('start')
        expect((filterThs[5]!.element as HTMLElement).style.insetInlineEnd).toBe('236px')
        expect(filterThs[5]!.attributes('data-tabula-pin-edge')).toBe('end')
        expect((filterThs[6]!.element as HTMLElement).style.insetInlineEnd).toBe('96px')
        expect((filterThs[7]!.element as HTMLElement).style.insetInlineEnd).toBe('0px')

        // Body row cells match exact offsets
        const bodyRow = wrapper.find('tr[data-tabula-row="p1"]')
        expect((bodyRow.find('[data-tabula-select-cell]').element as HTMLElement).style.insetInlineStart).toBe('0px')
        expect((bodyRow.find('[data-tabula-expand-cell]').element as HTMLElement).style.insetInlineStart).toBe('40px')
        expect((bodyRow.find('[data-tabula-cell="id"]').element as HTMLElement).style.insetInlineStart).toBe('80px')
        expect((bodyRow.find('[data-tabula-cell="code"]').element as HTMLElement).style.insetInlineStart).toBe('160px')
        expect(bodyRow.find('[data-tabula-cell="code"]').attributes('data-tabula-pin-edge')).toBe('start')
        expect((bodyRow.find('[data-tabula-cell="status"]').element as HTMLElement).style.insetInlineEnd).toBe('236px')
        expect(bodyRow.find('[data-tabula-cell="status"]').attributes('data-tabula-pin-edge')).toBe('end')
        expect((bodyRow.find('[data-tabula-cell="total"]').element as HTMLElement).style.insetInlineEnd).toBe('96px')
        expect((bodyRow.find('[data-tabula-row-actions]').element as HTMLElement).style.insetInlineEnd).toBe('0px')

        // Footer summary cells match exact offsets and unbounded non-minimal keeps bg-tabula-surface-subtle/80
        const tfoot = wrapper.find('[data-tabula-tfoot]')
        expect(tfoot.classes()).toContain('bg-tabula-surface-subtle/80')
        expect(tfoot.classes()).not.toContain('bg-tabula-surface-subtle')
        const tfootTds = tfoot.findAll('td')
        expect(tfootTds).toHaveLength(8)
        expect((tfootTds[2]!.element as HTMLElement).style.insetInlineStart).toBe('80px')
        expect((tfootTds[3]!.element as HTMLElement).style.insetInlineStart).toBe('160px')
        expect(tfootTds[3]!.attributes('data-tabula-pin-edge')).toBe('start')
        expect((tfootTds[5]!.element as HTMLElement).style.insetInlineEnd).toBe('236px')
        expect(tfootTds[5]!.attributes('data-tabula-pin-edge')).toBe('end')
        expect((tfootTds[6]!.element as HTMLElement).style.insetInlineEnd).toBe('96px')

        // ResizeObserver rendered width measurements override fallback widths cleanly
        vi.spyOn(selTh.element, 'getBoundingClientRect').mockReturnValue({ width: 44 } as DOMRect)
        vi.spyOn(expTh.element, 'getBoundingClientRect').mockReturnValue({ width: 46 } as DOMRect)
        vi.spyOn(idTh.element, 'getBoundingClientRect').mockReturnValue({ width: 95 } as DOMRect)
        vi.spyOn(totalTh.element, 'getBoundingClientRect').mockReturnValue({ width: 155 } as DOMRect)
        vi.spyOn(actionsTh.element, 'getBoundingClientRect').mockReturnValue({ width: 110 } as DOMRect)
        resizeObservers.forEach((ro) => ro.trigger())
        await nextTick()

        expect((expTh.element as HTMLElement).style.insetInlineStart).toBe('44px')
        expect((idTh.element as HTMLElement).style.insetInlineStart).toBe('90px')
        expect((codeTh.element as HTMLElement).style.insetInlineStart).toBe('185px')
        expect((totalTh.element as HTMLElement).style.insetInlineEnd).toBe('110px')
        expect((statusTh.element as HTMLElement).style.insetInlineEnd).toBe('265px')

        // Column customizer displays L1/L2 & R1/R2 badges, accessible labels/sizing, and swaps pinned order on moveColumn
        await wrapper.find('[data-tabula-column-customizer-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        const pinLeftIdBtn = wrapper.find('[data-tabula-col-pin-left="id"]')
        const pinRightStatusBtn = wrapper.find('[data-tabula-col-pin-right="status"]')
        expect(pinLeftIdBtn.text().trim()).toBe('L1')
        expect(pinLeftIdBtn.attributes('aria-label')).toBe('Pin left: ID')
        expect(pinLeftIdBtn.classes()).toContain('min-w-7')
        expect(pinLeftIdBtn.classes()).toContain('justify-center')
        expect(wrapper.find('[data-tabula-col-pin-left="code"]').text().trim()).toBe('L2')
        expect(wrapper.find('[data-tabula-col-pin-left="name"]').text().trim()).toBe('L')
        expect(pinRightStatusBtn.text().trim()).toBe('R1')
        expect(pinRightStatusBtn.attributes('aria-label')).toBe('Pin right: Status')
        expect(pinRightStatusBtn.classes()).toContain('min-w-7')
        expect(pinRightStatusBtn.classes()).toContain('justify-center')
        expect(wrapper.find('[data-tabula-col-pin-right="total"]').text().trim()).toBe('R2')

        // Swap 'id' down with 'code' -> 'code' becomes L1, 'id' becomes L2 and edge!
        await wrapper.find('[data-tabula-col-down="id"]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-col-pin-left="code"]').text().trim()).toBe('L1')
        expect(wrapper.find('[data-tabula-col-pin-left="id"]').text().trim()).toBe('L2')
        expect(wrapper.find('th[data-tabula-col-header="id"]').attributes('data-tabula-pin-edge')).toBe('start')
        expect(wrapper.find('th[data-tabula-col-header="code"]').attributes('data-tabula-pin-edge')).toBeUndefined()

        // Unpin one left column -> remaining single pinned column shows 'L' without index
        await wrapper.find('[data-tabula-col-pin-left="id"]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-col-pin-left="code"]').text().trim()).toBe('L')

        // Swap right-pinned 'status' down with 'total' -> 'total' becomes R1, 'status' becomes R2
        await wrapper.find('[data-tabula-col-down="status"]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-col-pin-right="total"]').text().trim()).toBe('R1')
        expect(wrapper.find('[data-tabula-col-pin-right="status"]').text().trim()).toBe('R2')

        wrapper.unmount()
    })

    it('applies bounded max_height with overflowY auto, sticky thead/tfoot, and does not duplicate data-tabula-table', async () => {
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                name: 'bounded_orders',
                max_height: '420px',
            },
            columns: [
                createColumnSchema({ key: 'id', label: 'ID' }),
                createColumnSchema({ key: 'amount', label: 'Amount' }),
            ],
            rows: [createTableRow({ _key: 'b1', cells: { id: 1, amount: 100 } })],
            summaries: {
                amount: [{ key: 'sum', label: 'Total', value: 100, scope: 'filtered' }],
            },
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })
        await flushPromises()

        // data-tabula-table belongs exclusively to the root <section>
        expect(wrapper.findAll('[data-tabula-table]')).toHaveLength(1)
        const scrollContainer = wrapper.find('[data-tabula-scroll-container]')
        expect(scrollContainer.exists()).toBe(true)
        expect(scrollContainer.attributes('data-tabula-max-height')).toBe('420px')
        expect(scrollContainer.attributes('data-tabula-table')).toBeUndefined()
        expect((scrollContainer.element as HTMLElement).style.maxHeight).toBe('420px')
        expect((scrollContainer.element as HTMLElement).style.overflowY).toBe('auto')

        const thead = wrapper.find('thead')
        expect(thead.classes()).toContain('sticky')
        expect(thead.classes()).toContain('top-0')
        expect(thead.classes()).toContain('z-20')

        const tfoot = wrapper.find('[data-tabula-tfoot]')
        expect(tfoot.classes()).toContain('sticky')
        expect(tfoot.classes()).toContain('bottom-0')
        expect(tfoot.classes()).toContain('z-20')
        expect(tfoot.classes()).toContain('bg-tabula-surface-subtle')
        expect(tfoot.classes()).not.toContain('bg-tabula-surface-subtle/80')

        wrapper.unmount()

        // Frontend maxHeight prop override (number -> px) overrides schema.max_height
        const overrideWrapper = mount(DataTable, {
            props: {
                initial: payload,
                transport: createMockTransport(),
                maxHeight: 300,
                options: { syncUrl: false },
            },
        })
        await flushPromises()
        const overrideScroll = overrideWrapper.find('[data-tabula-scroll-container]')
        expect(overrideScroll.attributes('data-tabula-max-height')).toBe('300px')
        expect((overrideScroll.element as HTMLElement).style.maxHeight).toBe('300px')
        overrideWrapper.unmount()

        // Minimal theme gets opaque header/footer background when max_height is bounded
        const minimalBoundedPayload = createTablePayload({
            schema: {
                name: 'minimal_bounded',
                theme: 'minimal',
                max_height: '320px',
            },
            columns: [createColumnSchema({ key: 'amount', label: 'Amount' })],
            rows: [createTableRow({ _key: 'm1', cells: { amount: 50 } })],
            summaries: {
                amount: [{ key: 'sum', label: 'Total', value: 50, scope: 'filtered' }],
            },
        })
        const minimalWrapper = mount(DataTable, {
            props: {
                initial: minimalBoundedPayload,
                transport: createMockTransport(),
                options: { syncUrl: false },
            },
        })
        await flushPromises()
        expect(minimalWrapper.find('thead').classes()).toContain('sticky')
        expect(minimalWrapper.find('thead').classes()).toContain('bg-tabula-surface')
        expect(minimalWrapper.find('[data-tabula-tfoot]').classes()).toContain('sticky')
        expect(minimalWrapper.find('[data-tabula-tfoot]').classes()).toContain('bg-tabula-surface')
        minimalWrapper.unmount()
    })

    it('renders synced top_scrollbar directly inside thead beneath headers on overflow and syncs scrollLeft bidirectionally without ping-pong', async () => {
        const resizeObservers = installMockResizeObserver()
        const transport = createMockTransport()
        const payload = createTablePayload({
            schema: {
                name: 'top_scrollbar_table',
                top_scrollbar: true,
                max_height: '380px',
            },
            columns: [
                createColumnSchema({ key: 'id', label: 'ID', width: '150px' }),
                createColumnSchema({ key: 'name', label: 'Name', width: '350px' }),
                createColumnSchema({ key: 'notes', label: 'Notes', width: '400px' }),
            ],
            rows: [createTableRow({ _key: 's1', cells: { id: 1, name: 'Alpha', notes: 'Wide row' } })],
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })
        await flushPromises()

        // Without horizontal overflow (clientWidth === 0 in happy-dom), top scrollbar row is hidden
        expect(wrapper.find('[data-tabula-top-scrollbar-row]').exists()).toBe(false)

        const scrollContainer = wrapper.find('[data-tabula-scroll-container]')
        const tableEl = wrapper.find('table')
        Object.defineProperty(scrollContainer.element, 'clientWidth', { value: 400, configurable: true })
        Object.defineProperty(scrollContainer.element, 'scrollWidth', { value: 900, configurable: true })
        Object.defineProperty(tableEl.element, 'scrollWidth', { value: 900, configurable: true })

        resizeObservers.forEach((ro) => ro.trigger())
        await nextTick()

        const theadRows = wrapper.findAll('thead > tr')
        expect(theadRows).toHaveLength(2)
        // Must sit as the FINAL <tr> inside <thead>, directly beneath the main header row
        expect(theadRows[1]!.attributes('data-tabula-top-scrollbar-row')).toBeDefined()

        const topScrollbar = wrapper.find('[data-tabula-top-scrollbar]')
        expect(topScrollbar.exists()).toBe(true)
        expect(topScrollbar.attributes('aria-hidden')).toBe('true')
        expect(topScrollbar.attributes('tabindex')).toBe('-1')
        const spacer = topScrollbar.find('div')
        expect((spacer.element as HTMLElement).style.width).toBe('900px')
        expect((topScrollbar.element.parentElement as HTMLElement).style.width).toBe('400px')

        // Top scrollbar -> scroll container sync
        ;(topScrollbar.element as HTMLElement).scrollLeft = 220
        await topScrollbar.trigger('scroll')
        expect((scrollContainer.element as HTMLElement).scrollLeft).toBe(220)

        // Browser echo scroll event at 220 on container does not ping-pong or overwrite
        await scrollContainer.trigger('scroll')
        expect((topScrollbar.element as HTMLElement).scrollLeft).toBe(220)

        // Scroll container -> top scrollbar sync
        ;(scrollContainer.element as HTMLElement).scrollLeft = 95
        await scrollContainer.trigger('scroll')
        expect((topScrollbar.element as HTMLElement).scrollLeft).toBe(95)

        wrapper.unmount()

        // Frontend topScrollbar=false prop overrides schema.top_scrollbar=true
        const disabledOverrideWrapper = mount(DataTable, {
            props: {
                initial: payload,
                transport: createMockTransport(),
                topScrollbar: false,
                options: { syncUrl: false },
            },
        })
        await flushPromises()
        const disScroll = disabledOverrideWrapper.find('[data-tabula-scroll-container]')
        const disTable = disabledOverrideWrapper.find('table')
        Object.defineProperty(disScroll.element, 'clientWidth', { value: 400, configurable: true })
        Object.defineProperty(disScroll.element, 'scrollWidth', { value: 900, configurable: true })
        Object.defineProperty(disTable.element, 'scrollWidth', { value: 900, configurable: true })
        resizeObservers.forEach((ro) => ro.trigger())
        await nextTick()
        expect(disabledOverrideWrapper.find('[data-tabula-top-scrollbar-row]').exists()).toBe(false)
        disabledOverrideWrapper.unmount()
    })

    it('elevates end-pinned row-actions cell to z-30 when its row menu or action group menu opens and restores z-10 on close', async () => {
        const rows = [
            createTableRow({ _key: 'r0', cells: { id: 1, status: 'open' } }),
            createTableRow({ _key: 'r1', cells: { id: 2, status: 'closed' } }),
        ]
        const columns = [
            createColumnSchema({ key: 'id', label: 'ID', width: '80px', pinnable: true }),
            createColumnSchema({
                key: 'status',
                label: 'Status',
                width: '120px',
                pinnable: true,
                default_pin: 'right',
            }),
        ]

        // 1) row_actions_menu.enabled = true
        const menuWrapper = mount(DataTable, {
            props: {
                initial: createTablePayload({
                    schema: {
                        name: 'end_pinned_menu',
                        capabilities: { column_pinning: true },
                        row_actions_menu: { enabled: true, trigger_style: 'ellipsis' },
                        row_actions: [makeLeafAction('edit', 'Edit')],
                    },
                    columns,
                    rows,
                }),
                transport: createMockTransport(),
                options: { syncUrl: false },
            },
        })
        await flushPromises()

        const menuRow0Cell = () => menuWrapper.find('tr[data-tabula-row="r0"] td[data-tabula-row-actions]')
        const menuRow1Cell = () => menuWrapper.find('tr[data-tabula-row="r1"] td[data-tabula-row-actions]')

        expect(menuRow0Cell().classes()).toContain('sticky')
        expect(menuRow0Cell().classes()).toContain('z-10')
        expect(menuRow0Cell().classes()).not.toContain('z-30')
        expect(menuRow1Cell().classes()).toContain('z-10')

        await menuRow0Cell().find('[data-tabula-row-actions-menu="r0"]').trigger('click')
        await nextTick()
        expect(menuRow0Cell().classes()).toContain('z-30')
        expect(menuRow0Cell().classes()).not.toContain('z-10')
        expect(menuRow1Cell().classes()).toContain('z-10')
        expect(menuRow1Cell().classes()).not.toContain('z-30')

        // Switching to Row 1 restores Row 0 to z-10 and elevates Row 1 to z-30
        await menuRow1Cell().find('[data-tabula-row-actions-menu="r1"]').trigger('click')
        await nextTick()
        expect(menuRow0Cell().classes()).toContain('z-10')
        expect(menuRow0Cell().classes()).not.toContain('z-30')
        expect(menuRow1Cell().classes()).toContain('z-30')
        expect(menuRow1Cell().classes()).not.toContain('z-10')

        // Closing Row 1's menu restores z-10
        await menuRow1Cell().find('[data-tabula-row-actions-menu="r1"]').trigger('click')
        await nextTick()
        expect(menuRow1Cell().classes()).toContain('z-10')
        expect(menuRow1Cell().classes()).not.toContain('z-30')
        menuWrapper.unmount()

        // 2) action.type === 'group' row action
        const groupWrapper = mount(DataTable, {
            props: {
                initial: createTablePayload({
                    schema: {
                        name: 'end_pinned_group',
                        capabilities: { column_pinning: true },
                        row_actions: [
                            makeGroupAction('more', 'More', [makeLeafAction('archive', 'Archive')]),
                        ],
                    },
                    columns,
                    rows,
                }),
                transport: createMockTransport(),
                options: { syncUrl: false },
            },
        })
        await flushPromises()

        const groupRow0Cell = () => groupWrapper.find('tr[data-tabula-row="r0"] td[data-tabula-row-actions]')
        const groupRow1Cell = () => groupWrapper.find('tr[data-tabula-row="r1"] td[data-tabula-row-actions]')

        expect(groupRow0Cell().classes()).toContain('z-10')
        expect(groupRow1Cell().classes()).toContain('z-10')

        await groupRow0Cell().find('[data-tabula-action="more"]').trigger('click')
        await nextTick()
        expect(groupRow0Cell().classes()).toContain('z-30')
        expect(groupRow0Cell().classes()).not.toContain('z-10')
        expect(groupRow1Cell().classes()).toContain('z-10')
        expect(groupRow1Cell().classes()).not.toContain('z-30')

        await groupRow0Cell().find('[data-tabula-action="more"]').trigger('click')
        await nextTick()
        expect(groupRow0Cell().classes()).toContain('z-10')
        expect(groupRow0Cell().classes()).not.toContain('z-30')
        groupWrapper.unmount()
    })

    it('honors column min_width when width is unset and preserves leaf & utility widths across refetch, load_more, and initial-empty skeletons', async () => {
        const resizeObservers = installMockResizeObserver()
        const scopes: EffectScope[] = []
        const makeScopedTable = (...args: Parameters<typeof useServerTable>) => {
            const scope = effectScope()
            scopes.push(scope)
            let table!: ReturnType<typeof useServerTable>
            scope.run(() => {
                table = useServerTable(...args)
            })
            return table
        }

        try {
            // 1) schema.min_width without schema.width applies minWidth on header & body cells
            const minWidthPayload = createTablePayload({
                schema: { name: 'min_width_only' },
                columns: [
                    createColumnSchema({ key: 'id', label: 'ID', width: null, min_width: '140px' }),
                    createColumnSchema({
                        key: 'name',
                        label: 'Name',
                        width: '220px',
                        min_width: '160px',
                    }),
                    createColumnSchema({ key: 'notes', label: 'Notes', width: null, min_width: null }),
                ],
                rows: [
                    createTableRow({
                        _key: 'r1',
                        cells: { id: 1, name: 'Alpha', notes: 'Note' },
                    }),
                ],
            })
            const minTable = makeScopedTable(minWidthPayload, {
                transport: createMockTransport(),
                syncUrl: false,
            })
            const minWrapper = mount(TableGrid, { props: { table: minTable } })
            await nextTick()

            const idThEl = minWrapper.find('th[data-tabula-col-header="id"]').element as HTMLElement
            const idTdEl = minWrapper.find('td[data-tabula-cell="id"]').element as HTMLElement
            const nameThEl = minWrapper.find('th[data-tabula-col-header="name"]').element as HTMLElement
            const notesThEl = minWrapper.find('th[data-tabula-col-header="notes"]').element as HTMLElement

            expect(idThEl.style.width).toBe('')
            expect(idThEl.style.minWidth).toBe('140px')
            expect(idTdEl.style.width).toBe('')
            expect(idTdEl.style.minWidth).toBe('140px')
            expect(nameThEl.style.width).toBe('220px')
            expect(nameThEl.style.minWidth).toBe('160px')
            expect(notesThEl.style.width).toBe('')
            expect(notesThEl.style.minWidth).toBe('')
            minWrapper.unmount()

            // 2) Preserves leaf & utility widths across refetch, empty-fetch skeletons, and loadMore skeletons,
            //    while honoring explicit columnSizing & layout-change clears
            let mockColWidths: Record<string, number> = {
                region_name: 200.4,
                notes: 160.2,
            }
            let mockUtilWidths: Record<string, number> = {
                reorder: 78.2,
                rowPinning: 36,
                selection: 40,
                expanding: 38.4,
                rowActions: 291.3,
            }
            vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(function (
                this: HTMLElement,
            ) {
                const colKey = this.getAttribute('data-tabula-col-header')
                if (colKey && mockColWidths[colKey] !== undefined) {
                    return { width: mockColWidths[colKey], height: 40 } as DOMRect
                }
                const utilKey = this.getAttribute('data-tabula-pin-util')
                if (utilKey && mockUtilWidths[utilKey] !== undefined) {
                    return { width: mockUtilWidths[utilKey], height: 40 } as DOMRect
                }
                return { width: 0, height: 0 } as DOMRect
            })

            const transport = createMockTransport()
            let nextDeferred: ReturnType<typeof createDeferred<TableRefreshPayload>> | null = null
            transport.setGetHandler(() => {
                nextDeferred = createDeferred<TableRefreshPayload>()
                return nextDeferred.promise
            })

            const initialPayload = createTablePayload({
                schema: {
                    name: 'preserve_widths_table',
                    pagination_mode: 'load_more',
                    capabilities: {
                        reorderable: true,
                        row_pinning: true,
                        row_selection: true,
                        row_expanding: true,
                        column_resizing: true,
                        column_visibility: true,
                        density_toggle: true,
                    },
                    row_actions: [makeLeafAction('approve', 'Approve'), makeLeafAction('reject', 'Reject')],
                },
                filters: [
                    createFilterSchema({
                        key: 'region',
                        label: 'Region',
                        type: 'select',
                        options: [
                            { value: 'north', label: 'North' },
                            { value: 'apac', label: 'APAC' },
                            { value: 'check', label: 'Check' },
                        ],
                    }),
                ],
                columns: [
                    createColumnSchema({
                        key: 'region_name',
                        label: 'Region',
                        width: null,
                        min_width: '120px',
                        toggleable: true,
                    }),
                    createColumnSchema({
                        key: 'notes',
                        label: 'Notes',
                        width: null,
                        min_width: null,
                        toggleable: true,
                    }),
                ],
                rows: [
                    createTableRow({
                        _key: 'row-1',
                        cells: { region_name: 'North America', notes: 'Long text' },
                    }),
                ],
                meta: {
                    mode: 'load_more',
                    per_page: 10,
                    total: null,
                    next_cursor: 'c2',
                    prev_cursor: null,
                    has_more: true,
                    has_previous: false,
                },
            })

            const initialSource = ref(initialPayload)
            const table = makeScopedTable(() => initialSource.value, { transport, syncUrl: false })
            const wrapper = mount(TableGrid, { props: { table } })
            await flushPromises()
            await nextTick()

            const scrollEl = wrapper.find('[data-tabula-scroll-container]').element as HTMLElement
            let mockedClientWidth = 1000
            Object.defineProperty(scrollEl, 'clientWidth', {
                configurable: true,
                get: () => mockedClientWidth,
            })

            resizeObservers.forEach((ro) => ro.trigger())
            await nextTick()

            // Loaded stable state does NOT lock inline width in non-virtual mode
            const regionTh = () =>
                wrapper.find('th[data-tabula-col-header="region_name"]').element as HTMLElement
            const actionsTh = () =>
                wrapper.find('th[data-tabula-pin-util="rowActions"]').element as HTMLElement
            expect(regionTh().style.width).toBe('')
            expect(regionTh().style.minWidth).toBe('120px')

            // Refetch while rows exist -> locks to Math.ceil(w) and ignores collapsed measurements mid-refetch
            mockColWidths = { region_name: 109, notes: 80 }
            mockUtilWidths = {
                reorder: 50,
                rowPinning: 24,
                selection: 40,
                expanding: 24,
                rowActions: 88,
            }
            table.setFilter('region', 'north')
            await nextTick()

            expect(wrapper.find('tbody').attributes('data-tabula-loading-rows')).toBe('true')
            expect(regionTh().style.width).toBe('201px')
            expect(regionTh().style.minWidth).toBe('201px')
            expect(actionsTh().style.width).toBe('292px')
            expect(actionsTh().style.minWidth).toBe('292px')
            expect((wrapper.find('th[data-tabula-pin-util="reorder"]').element as HTMLElement).style.width).toBe('79px')
            expect((wrapper.find('th[data-tabula-pin-util="expanding"]').element as HTMLElement).style.width).toBe('39px')
            const firstBodyTd = wrapper.find('tr[data-tabula-row="row-1"] td[data-tabula-cell="region_name"]')
                .element as HTMLElement
            const firstActionsTd = wrapper.find('tr[data-tabula-row="row-1"] td[data-tabula-row-actions]')
                .element as HTMLElement
            expect(firstBodyTd.style.width).toBe('201px')
            expect(firstActionsTd.style.width).toBe('292px')

            // Even if ResizeObserver fires mid-refetch, locked widths are NOT overwritten and NOT cleared on container resize
            mockedClientWidth = 700
            resizeObservers.forEach((ro) => ro.trigger())
            await nextTick()
            expect(regionTh().style.width).toBe('201px')
            expect(actionsTh().style.width).toBe('292px')
            mockedClientWidth = 1000

            // Resolve refetch with empty rows -> transitions to empty state, then subsequent fetch uses empty-sk-* with preserved widths
            nextDeferred!.resolve({
                ...initialPayload,
                schema: null,
                data: [],
                meta: {
                    mode: 'load_more',
                    per_page: 10,
                    total: null,
                    next_cursor: null,
                    prev_cursor: null,
                    has_more: false,
                    has_previous: false,
                },
            })
            await flushPromises()
            await nextTick()
            expect(wrapper.findAll('tr[data-tabula-row]')).toHaveLength(0)

            // Trigger new fetch while empty (isInitialEmptyFetching) -> empty-sk-* skeleton cells keep 79/36/40/39/201/161/292px
            table.clearFilter('region')
            await nextTick()
            const emptySkRow = wrapper.find('tr[data-tabula-skeleton-row]')
            expect(emptySkRow.exists()).toBe(true)
            const emptySkTds = emptySkRow.findAll('td')
            expect(emptySkTds).toHaveLength(7)
            expect((emptySkTds[0]!.element as HTMLElement).style.width).toBe('79px')
            expect((emptySkTds[1]!.element as HTMLElement).style.width).toBe('36px')
            expect((emptySkTds[2]!.element as HTMLElement).style.width).toBe('40px')
            expect((emptySkTds[3]!.element as HTMLElement).style.width).toBe('39px')
            expect((emptySkTds[4]!.element as HTMLElement).style.width).toBe('201px')
            expect((emptySkTds[5]!.element as HTMLElement).style.width).toBe('161px')
            expect((emptySkTds[6]!.element as HTMLElement).style.width).toBe('292px')

            // Resolve with a row whose loaded widths are narrower (180px, 240px)
            mockColWidths = { region_name: 180, notes: 140 }
            mockUtilWidths = {
                reorder: 70,
                rowPinning: 36,
                selection: 40,
                expanding: 36,
                rowActions: 240,
            }
            nextDeferred!.resolve({
                ...initialPayload,
                schema: null,
                data: [
                    createTableRow({
                        _key: 'row-2',
                        cells: { region_name: 'EU', notes: 'Short' },
                    }),
                ],
                meta: {
                    mode: 'load_more',
                    per_page: 10,
                    total: null,
                    next_cursor: 'c3',
                    prev_cursor: null,
                    has_more: true,
                    has_previous: false,
                },
            })
            await flushPromises()
            await nextTick()

            // Non-virtualized stable state updates locked widths to latest loaded widths (180px, 240px)
            // Verify via loadMore -> append-sk-* rows hold 180px & 240px
            void table.loadMore()
            await nextTick()
            const appendSkRow = wrapper.find('tr[data-tabula-load-more-skeleton]')
            expect(appendSkRow.exists()).toBe(true)
            const appendSkTds = appendSkRow.findAll('td')
            expect((appendSkTds[4]!.element as HTMLElement).style.width).toBe('180px')
            expect((appendSkTds[6]!.element as HTMLElement).style.width).toBe('240px')

            nextDeferred!.resolve({
                ...initialPayload,
                schema: null,
                data: [
                    createTableRow({
                        _key: 'row-3',
                        cells: { region_name: 'APAC', notes: 'More' },
                    }),
                ],
                meta: {
                    mode: 'load_more',
                    per_page: 10,
                    total: null,
                    next_cursor: null,
                    prev_cursor: 'c2',
                    has_more: false,
                    has_previous: true,
                },
            })
            await flushPromises()
            await nextTick()

            // Explicit user columnSizing takes precedence & allows shrinking even during loading
            table.columnSizing.value = { region_name: 95 }
            await nextTick()
            expect(regionTh().style.width).toBe('95px')
            table.setFilter('region', 'apac')
            await nextTick()
            expect(regionTh().style.width).toBe('95px')
            expect((wrapper.find('th[data-tabula-col-header="notes"]').element as HTMLElement).style.width).toBe('140px')
            nextDeferred!.resolve({
                ...initialPayload,
                schema: null,
                data: [
                    createTableRow({
                        _key: 'row-4',
                        cells: { region_name: 'APAC', notes: 'Updated' },
                    }),
                ],
                meta: {
                    mode: 'load_more',
                    per_page: 10,
                    total: null,
                    next_cursor: null,
                    prev_cursor: null,
                    has_more: false,
                    has_previous: false,
                },
            })
            await flushPromises()
            table.columnSizing.value = {}
            await nextTick()

            // Changing density / wrapMode / visible columns clears locks so next load re-measures cleanly
            table.setDensity('compact')
            await nextTick()
            expect(regionTh().style.width).toBe('')
            mockColWidths = { region_name: 155, notes: 120 }
            resizeObservers.forEach((ro) => ro.trigger())
            await nextTick()

            table.setWrapMode('wrap')
            await nextTick()
            mockColWidths = { region_name: 165, notes: 125 }
            resizeObservers.forEach((ro) => ro.trigger())
            await nextTick()

            table.setColumnVisible('notes', false)
            await nextTick()
            table.setColumnVisible('notes', true)
            await nextTick()

            // Container clientWidth change > 1px on stable rows resets locked widths and re-measures on nextTick
            // Also verify locked width < schema.min_width (120px) is clamped up to 120px when schemaMinPx > locked
            mockColWidths = { region_name: 105, notes: 112 }
            mockedClientWidth = 760
            resizeObservers.forEach((ro) => ro.trigger())
            await nextTick()
            await nextTick()

            // Trigger filter refetch to observe locked width clamped to schema.min_width (120px)
            expect(regionTh().style.width).toBe('')
            table.setFilter('region', 'check')
            await nextTick()
            expect(regionTh().style.width).toBe('120px')
            expect((wrapper.find('th[data-tabula-col-header="notes"]').element as HTMLElement).style.width).toBe('112px')

            nextDeferred!.resolve({
                ...initialPayload,
                schema: null,
                data: [createTableRow({ _key: 'row-5', cells: { region_name: 'Done', notes: 'Ok' } })],
                meta: {
                    mode: 'load_more',
                    per_page: 10,
                    total: null,
                    next_cursor: null,
                    prev_cursor: null,
                    has_more: false,
                    has_previous: false,
                },
            })
            await flushPromises()

            // Schema name / schema_version change also clears locks
            initialSource.value = {
                ...initialPayload,
                schema: { ...initialPayload.schema, schema_version: 2 },
            }
            await flushPromises()
            await nextTick()
            expect(regionTh().style.width).toBe('')

            wrapper.unmount()
        } finally {
            while (scopes.length > 0) {
                scopes.pop()?.stop()
            }
        }
    })

    it('renders table with border-separate border-spacing-0, cell-level borders across thead/tbody/tfoot, and opaque pinned cells without border-collapse', async () => {
        const payload = createTablePayload({
            schema: {
                name: 'border_separate_pin_table',
                filter_layout: 'header_row',
                top_scrollbar: true,
                capabilities: {
                    row_selection: true,
                    column_pinning: true,
                },
                column_groups: [
                    { key: 'identity', label: 'Identity', columns: ['id', 'code'] },
                ],
                row_actions: [makeLeafAction('open', 'Open')],
            },
            columns: [
                createColumnSchema({ key: 'id', label: 'ID', width: '70px', default_pin: 'left' }),
                createColumnSchema({ key: 'code', label: 'Code', width: '110px', default_pin: 'left' }),
                createColumnSchema({ key: 'name', label: 'Name', width: '200px' }),
                createColumnSchema({ key: 'status', label: 'Status', width: '110px', default_pin: 'right' }),
            ],
            filters: [
                createFilterSchema({
                    key: 'id',
                    label: 'ID',
                    type: 'select',
                    options: [{ value: '1', label: '1' }],
                }),
                createFilterSchema({ key: 'unmapped_flag', label: 'Flag', type: 'boolean' }),
            ],
            rows: [
                createTableRow({ _key: 'r1', cells: { id: 1, code: 'A1', name: 'Alpha', status: 'open' } }),
                createTableRow({ _key: 'r2', cells: { id: 2, code: 'B2', name: 'Beta', status: 'closed' } }),
            ],
            summaries: {
                id: [{ key: 'count', label: 'Count', value: 2, scope: 'filtered' }],
            },
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport: createMockTransport(), options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        const tableEl = wrapper.find('table')
        expect(tableEl.classes()).toContain('border-separate')
        expect(tableEl.classes()).toContain('border-spacing-0')
        expect(tableEl.classes()).not.toContain('border-collapse')

        const thead = wrapper.find('thead')
        expect(thead.classes()).not.toContain('border-b')

        // Grouped header <th> and bottom-most header row <th>s have border-b border-tabula-border
        const headerRows = wrapper.findAll('thead > tr')
        const groupHeaderTh = headerRows[0]!.find('th[data-tabula-column-group="identity"]')
        expect(groupHeaderTh.classes()).toContain('border-b')
        expect(groupHeaderTh.classes()).toContain('border-tabula-border')
        // Utility th with rowspan="2" has border-b
        expect(headerRows[0]!.find('th[data-tabula-pin-util="selection"]').classes()).toContain('border-b')
        expect(headerRows[0]!.find('th[data-tabula-pin-util="rowActions"]').classes()).toContain('border-b')

        // Bottom-most column header row has border-b on every <th>
        for (const th of headerRows[1]!.findAll('th')) {
            expect(th.classes()).toContain('border-b')
            expect(th.classes()).toContain('border-tabula-border')
        }

        // Filter header row and extra filter row move border from <tr> (no border-t) onto <th>s (border-b)
        const filterRow = wrapper.find('tr[data-tabula-filter-header-row]')
        expect(filterRow.classes()).not.toContain('border-t')
        for (const th of filterRow.findAll('th')) {
            expect(th.classes()).toContain('border-b')
            expect(th.classes()).toContain('border-tabula-border')
        }
        const extraFilterRow = wrapper.find('tr[data-tabula-filter-header-extra]')
        expect(extraFilterRow.classes()).not.toContain('border-t')
        expect(extraFilterRow.find('th').classes()).toContain('border-b')
        expect(extraFilterRow.find('th').classes()).toContain('border-tabula-border')

        // Tbody uses cell-level borders instead of divide-y
        const tbody = wrapper.find('tbody')
        expect(tbody.classes()).not.toContain('divide-y')
        expect(tbody.classes()).toContain(
            '[&>tr:not(:last-child):not([data-tabula-virtual-spacer])>td]:border-b',
        )
        expect(tbody.classes()).toContain(
            '[&>tr:not(:last-child):not([data-tabula-virtual-spacer])>td]:border-tabula-border',
        )

        // Pinned cells carry opaque surfaces and sticky edge borders
        const row1 = wrapper.find('tr[data-tabula-row="r1"]')
        for (const startSelector of ['[data-tabula-select-cell]', '[data-tabula-cell="id"]', '[data-tabula-cell="code"]']) {
            const cell = row1.find(startSelector)
            expect(cell.classes()).toContain('sticky')
            expect(cell.classes()).toContain('bg-tabula-surface')
            expect(cell.classes()).toContain('border-e')
            expect(cell.classes()).toContain('border-tabula-border')
        }
        for (const endSelector of ['[data-tabula-cell="status"]', '[data-tabula-row-actions]']) {
            const cell = row1.find(endSelector)
            expect(cell.classes()).toContain('sticky')
            expect(cell.classes()).toContain('bg-tabula-surface')
            expect(cell.classes()).toContain('border-s')
            expect(cell.classes()).toContain('border-tabula-border')
        }

        // Tfoot moves border-t-2 onto first row's <td> cells
        const tfoot = wrapper.find('[data-tabula-tfoot]')
        expect(tfoot.classes()).not.toContain('border-t-2')
        expect(tfoot.classes()).toContain('[&>tr:first-child>td]:border-t-2')
        expect(tfoot.classes()).toContain('[&>tr:first-child>td]:border-tabula-border')
        wrapper.unmount()

        // Group header rows move border-b off <tr> onto their <th>/<td> cells
        const groupedPayload = createTablePayload({
            schema: {
                name: 'grouped_borders_table',
                group_by_options: [{ key: 'status', label: 'Status' }],
                capabilities: { row_selection: true },
                row_actions: [makeLeafAction('open', 'Open')],
            },
            columns: [
                createColumnSchema({ key: 'name', label: 'Name' }),
                createColumnSchema({ key: 'status', label: 'Status' }),
            ],
            rows: [createTableRow({ _key: 'g1', cells: { name: 'Alpha', status: 'pending' } })],
            groups: [{ key: 'pending', label: 'Pending', count: 1 }],
            state: { group_by: 'status' },
        })
        const groupedWrapper = mount(DataTable, {
            props: { initial: groupedPayload, transport: createMockTransport(), options: { syncUrl: false } },
        })
        await flushPromises()
        const groupHdr = groupedWrapper.find('tr[data-tabula-group-header="pending"]')
        expect(groupHdr.classes()).not.toContain('border-b')
        for (const cell of groupHdr.findAll('th, td')) {
            expect(cell.classes()).toContain('border-b')
            expect(cell.classes()).toContain('border-tabula-border')
        }
        groupedWrapper.unmount()
    })
})

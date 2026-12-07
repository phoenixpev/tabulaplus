import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import DataTable from '../../resources/js/components/DataTable.vue'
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
})
